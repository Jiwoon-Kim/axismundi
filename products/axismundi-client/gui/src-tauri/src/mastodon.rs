//! Mastodon API sign-in through the system browser (RFC 8252): the app registers itself, opens the
//! server's authorization page in the default browser, and listens on a loopback port for the
//! redirect. The password is typed only into the server's page; this app keeps the client and the
//! access token in the OS credential store.
//!
//! A new connection asks for `read` only. Management access is added later by authorizing again
//! with more scopes and replacing the token (`docs/DESIGN-MASTODON-CONNECTION.md`).

use std::io::{BufRead as _, BufReader, Write as _};
use std::net::{TcpListener, TcpStream};
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::Arc;
use std::time::{Duration, Instant};

use axismundi_client_core::mastodon::{self, Instance, Me, Secret};
use axismundi_client_core::mastodon_accounts as accounts;
use axismundi_client_core::mastodon_admin as admin_api;
use axismundi_client_core::mastodon_compose as compose;
use axismundi_client_core::mastodon_notifications as notices;
use axismundi_client_core::mastodon_tags as tags;
use axismundi_client_core::mastodon_timeline as timeline;
use axismundi_client_core::oauth::{self, Redirect};
use serde::Serialize;
use url::Url;

use crate::connection::{Active, Connected, Connection, LoginPlan, Persist};

/// How long the app waits for the person to finish in the browser.
pub(crate) const WAIT: Duration = Duration::from_secs(10 * 60);

/// What the GUI shows for a Mastodon API connection.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Summary {
    pub instance: Instance,
    pub me: Me,
    /// The Mastodon version this client was checked against; shown beside the server's.
    pub verified_against: &'static str,
    /// The oldest Mastodon release this client supports.
    pub minimum_supported: &'static str,
}

/// The page the browser shows once the redirect has been read. It names the app and follows the
/// system's light or dark scheme. The `code` left in the address bar is spent and bound to this
/// sign-in's PKCE verifier, so it is not removed. No close button: a script may close only a
/// window it opened, and the system browser opened this one.
pub(crate) fn page(title: &str, message: &str) -> String {
    let escape = |text: &str| text.replace('&', "&amp;").replace('<', "&lt;").replace('>', "&gt;");
    format!(
        "<!DOCTYPE html><html lang=\"en\"><meta charset=\"utf-8\">\
         <meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">\
         <meta name=\"color-scheme\" content=\"light dark\"><title>{title} · {app}</title>\
         <style>\
         body{{margin:0;min-height:100vh;display:grid;place-items:center;font:16px/1.5 system-ui,sans-serif;\
         background:light-dark(#f7f9ff,#111418);color:light-dark(#181c20,#e1e2e8)}}\
         main{{max-width:28rem;margin:1.5rem;padding:1.5rem 2rem;border-radius:28px;\
         background:light-dark(#ebeef3,#1d2024)}}\
         .app{{margin:0;font-size:14px;font-weight:500;letter-spacing:.1px;color:light-dark(#42474e,#c2c7cf)}}\
         h1{{margin:.5rem 0 1rem;font-size:24px;line-height:32px;font-weight:400}}\
         p{{margin:0 0 .75rem}}.hint{{font-size:14px;color:light-dark(#42474e,#c2c7cf)}}\
         </style>\
         <main><p class=\"app\">{app}</p><h1>{title}</h1><p>{message}</p>\
         <p class=\"hint\">You can close this tab and return to {app}.</p></main></html>",
        title = escape(title), message = escape(message), app = escape(mastodon::CLIENT_NAME),
    )
}

pub(crate) fn respond(mut stream: TcpStream, status: &str, body: &str) {
    let _ = write!(
        stream,
        "HTTP/1.1 {status}\r\nContent-Type: text/html; charset=utf-8\r\nContent-Length: {}\r\nCache-Control: no-store\r\nConnection: close\r\n\r\n{body}",
        body.len(),
    );
}

/// The query of a `GET /callback?…` request line, or None for any other request.
pub(crate) fn callback_query(request_line: &str) -> Option<&str> {
    let mut parts = request_line.split(' ');
    if parts.next()? != "GET" { return None; }
    let target = parts.next()?;
    let (path, query) = target.split_once('?').unwrap_or((target, ""));
    (path == "/callback").then_some(query)
}

/// Waits on the loopback listener for this sign-in's redirect, answering other requests (a
/// favicon) with 404. Stops when cancelled or after [`WAIT`].
fn wait_for_redirect(listener: &TcpListener, pending: &oauth::Pending, cancel: &AtomicBool) -> Result<Redirect, String> {
    listener.set_nonblocking(true).map_err(|error| error.to_string())?;
    let started = Instant::now();
    loop {
        if cancel.load(Ordering::SeqCst) {
            return Err("Sign-in cancelled".into());
        }
        if started.elapsed() > WAIT {
            return Err("The browser sign-in timed out. Try again.".into());
        }
        let stream = match listener.accept() {
            Ok((stream, _)) => stream,
            Err(error) if error.kind() == std::io::ErrorKind::WouldBlock => {
                std::thread::sleep(Duration::from_millis(100));
                continue;
            }
            Err(error) => return Err(error.to_string()),
        };
        let _ = stream.set_nonblocking(false);
        let _ = stream.set_read_timeout(Some(Duration::from_secs(5)));
        let mut line = String::new();
        if BufReader::new(&stream).read_line(&mut line).is_err() {
            continue;
        }
        let Some(query) = callback_query(line.trim_end()) else {
            respond(stream, "404 Not Found", "");
            continue;
        };
        match pending.redirect(query) {
            Ok(redirect) => {
                // The token is not exchanged yet, so this page cannot say the sign-in worked.
                let (title, message) = match &redirect {
                    Redirect::Code(_) => ("Approval received", "The app is finishing the sign-in and shows the result there."),
                    Redirect::Denied { .. } => ("Not signed in", "Authorization was declined on the server."),
                };
                respond(stream, "200 OK", &page(title, message));
                return Ok(redirect);
            }
            // A stray or forged redirect does not end the wait: the real one may still come.
            Err(_) => respond(stream, "400 Bad Request", &page("Not this sign-in", "This link does not belong to the sign-in the app is waiting for.")),
        }
    }
}

/// Opens the authorization page and waits for the code, then exchanges it. Blocking.
fn authorize(
    instance: &Instance,
    client: &oauth::ClientId,
    scopes: &str,
    open: impl FnOnce(&str) -> Result<(), String>,
    cancel: &AtomicBool,
) -> Result<oauth::Token, String> {
    // Bound before the browser opens, so the redirect cannot arrive before anyone listens.
    let listener = TcpListener::bind(("127.0.0.1", 0)).map_err(|error| format!("Could not listen for the sign-in: {error}"))?;
    let port = listener.local_addr().map_err(|error| error.to_string())?.port();
    let pending = oauth::authorize(&instance.endpoints, client, &oauth::loopback_redirect(port), scopes)
        .map_err(|error| format!("Mastodon: {error}"))?;
    open(pending.url.as_str())?;
    match wait_for_redirect(&listener, &pending, cancel)? {
        Redirect::Code(code) => mastodon::exchange(instance, client, &pending, &code, scopes)
            .map_err(|error| crate::connection::failure("Mastodon token", &error)),
        Redirect::Denied { error, .. } if error == "access_denied" => Err("Authorization was declined in the browser.".into()),
        Redirect::Denied { error, .. } => Err(format!("Mastodon refused the sign-in: {error}")),
    }
}

/// Builds the connection for a signed-in client.
fn active(client: mastodon::Client) -> Result<(Connected, Active), String> {
    let (me, document) = client.me().map_err(|error| crate::connection::failure("Mastodon", &error))?;
    let instance = client.instance().clone();
    let summary = Summary { instance: instance.clone(), me: me.clone(), verified_against: mastodon::VERIFIED_AGAINST, minimum_supported: mastodon::MINIMUM_SUPPORTED };
    let connected = Connected::mastodon(me.acct.clone(), instance.base.clone(), summary, document);
    let active = Active::mastodon((instance.base.clone(), me.acct.clone(), crate::saved::MASTODON_OAUTH), client);
    Ok((connected, active))
}

/// Where the client registered on an origin is kept, so signing in again reuses it.
fn app_key(origin: &str) -> String {
    format!("mastodon-app:{origin}")
}

/// A registration as kept: the client, and the scopes it was registered for. One kept before they
/// were recorded does not read as this, and is registered again.
#[derive(serde::Serialize, serde::Deserialize)]
struct StoredApp {
    client: oauth::ClientId,
    scopes: String,
    /// The name the server shows for it; one kept before this was recorded is registered again.
    #[serde(default)]
    name: String,
}

/// The client registered on this instance earlier, if it was registered under this app's current name and
/// scopes and the server still knows it; otherwise a new registration, kept for next time. Kept in
/// the credential store: it holds the client secret. A connection made with an older registration
/// keeps working: its token stays valid under the client that issued it.
fn client_for(vault: &dyn crate::saved::Secrets, instance: &Instance) -> Result<oauth::ClientId, String> {
    let key = app_key(&instance.base);
    let stored = vault.get(&key).ok().flatten().and_then(|stored| serde_json::from_str::<StoredApp>(&stored).ok())
        .filter(|app| app.scopes == mastodon::REGISTERED_SCOPES && app.name == mastodon::CLIENT_NAME);
    if let Some(StoredApp { client, .. }) = stored {
        match mastodon::client_known(instance, &client) {
            Ok(true) => return Ok(client),
            Ok(false) => {}
            Err(error) => return Err(crate::connection::failure("Mastodon", &error)),
        }
    }
    let client = mastodon::register(instance).map_err(|error| crate::connection::failure("Mastodon app registration", &error))?;
    // Not kept is not fatal: the next sign-in registers again.
    let app = StoredApp { client, scopes: mastodon::REGISTERED_SCOPES.to_owned(), name: mastodon::CLIENT_NAME.to_owned() };
    let _ = serde_json::to_string(&app).map(|stored| vault.put(&key, &stored));
    let client = app.client;
    Ok(client)
}

/// Starts the browser sign-in and waits for it to finish. Without `saved_key` it signs in to the
/// discovered Mastodon API as a new connection. With it, it signs the saved connection in again:
/// the approved account must be that connection's, and its token is replaced. `scopes` are what the
/// person picked in Connections › Access (checked by `mastodon::scope_request`); without them only
/// `read`. Scope is fixed when the grant is approved, so changing it is a new approval, not a refresh.
#[tauri::command]
pub async fn mastodon_sign_in<R: tauri::Runtime>(
    remember_sign_in: Option<bool>,
    saved_key: Option<String>,
    scopes: Option<Vec<String>>,
    app: tauri::AppHandle<R>,
    state: tauri::State<'_, Connection>,
) -> Result<Connected, String> {
    let data_dir = crate::connection::data_dir(&app);
    let saved = match &saved_key {
        Some(key) => {
            let dir = data_dir.as_ref().ok_or("No app data folder")?;
            let entry = crate::saved::list(dir)?.into_iter()
                .find(|item| &item.key == key && item.auth == crate::saved::MASTODON_OAUTH)
                .ok_or("This saved connection no longer exists")?;
            entry.restorable()?;
            Some(entry)
        }
        None => None,
    };
    let scopes = scopes_to_ask(scopes.as_deref(), saved.as_ref().map(|entry| entry.scopes.as_deref()))
        .map_err(|error| crate::connection::failure("Mastodon", &error))?;
    let cancel = Arc::new(AtomicBool::new(false));
    let (base, epoch, previous_secret) = {
        let mut guard = state.lock()?;
        // The live connection this sign-in would replace, so its old grant can be ended afterwards.
        let previous_secret = saved_key.as_ref().and_then(|key| guard.connections.values()
            .find(|active| active.saved.as_ref() == Some(key))
            .and_then(|active| active.mastodon.as_ref().map(|client| client.secret().clone())));
        let base = match &saved {
            Some(entry) => entry.plan.mastodon.clone().ok_or("This saved connection has no Mastodon API address")?,
            None => guard.plan.as_ref().and_then(|plan| plan.mastodon.clone()).ok_or("Discover the Mastodon API before signing in")?,
        };
        if let Some(previous) = guard.oauth_cancel.replace(Arc::clone(&cancel)) {
            previous.store(true, Ordering::SeqCst); // one browser sign-in at a time
        }
        (base, guard.epoch, previous_secret)
    };
    let previous_secret = previous_for(previous_secret, saved_key.as_deref(), &crate::saved::Vault::platform());
    let release = |state: &Connection| {
        if let Ok(mut guard) = state.lock() {
            if guard.oauth_cancel.as_ref().is_some_and(|current| Arc::ptr_eq(current, &cancel)) {
                guard.oauth_cancel = None;
            }
        }
    };
    let opener = app.clone();
    let waiting = Arc::clone(&cancel);
    let kept = previous_secret.clone();
    let result = tauri::async_runtime::spawn_blocking(move || -> Result<(Secret, Connected, Active), String> {
        let base = Url::parse(&base).map_err(|error| error.to_string())?;
        let instance = mastodon::probe(&base).map_err(|error| crate::connection::failure("Mastodon", &error))?;
        let client = client_for(&crate::saved::Vault::platform(), &instance)?;
        let token = authorize(&instance, &client, &scopes, |url| {
            use tauri_plugin_opener::OpenerExt as _;
            opener.opener().open_url(url, None::<&str>).map_err(|error| format!("Could not open the browser: {error}"))
        }, &waiting)?;
        let secret = Secret { client, token, base: instance.base.clone() };
        let (connected, active) = checked(secret.clone(), kept.as_ref(), |secret| {
            let client = mastodon::Client::new(secret, instance).map_err(|error| crate::connection::failure("Mastodon", &error))?;
            active(client)
        }, |secret| { std::thread::spawn(move || revoke_secret(secret)); })?;
        Ok((secret, connected, active))
    }).await.map_err(|_| "Sign-in did not complete".to_string()).and_then(|inner| inner);
    let (secret, connected, active) = match result {
        Ok(done) => done,
        Err(error) => { release(&state); return Err(error); }
    };
    let stored = serde_json::to_string(&secret).map_err(|error| error.to_string())?;
    let mut cannot_save = None;
    let (persist, still_saved) = match (&saved, &data_dir) {
        (Some(entry), Some(dir)) => {
            if connected.username != entry.username {
                release(&state);
                let secret = secret.clone();
                std::thread::spawn(move || revoke_secret(secret));
                return Err(format!("You approved as {}, but this connection is {}. Sign in to the browser as {} and try again.",
                    connected.username, entry.username, entry.username));
            }
            (Some(Persist { dir: dir.clone(), entry: entry.clone(), secret: stored }), Some((dir.clone(), entry.key.clone())))
        }
        (Some(_), None) => unreachable!("a saved entry was read from the data folder"),
        (None, _) => match (remember_sign_in.unwrap_or(true), &data_dir) {
            (false, _) => (None, None),
            (true, None) => { cannot_save = Some("Not saved on this device: no app data folder."); (None, None) }
            (true, Some(dir)) => (Some(Persist {
                dir: dir.clone(),
                entry: crate::saved::Saved {
                    key: crate::saved::key_for(Some(dir), &secret.base, &connected.username, crate::saved::MASTODON_OAUTH),
                    username: connected.username.clone(),
                    server: secret.base.clone(),
                    auth: crate::saved::MASTODON_OAUTH.into(),
                    plan: LoginPlan { mastodon: Some(secret.base.clone()), ..LoginPlan::default() },
                    forget_failed: false,
                    scopes: None,
                },
                secret: stored,
            }), None),
        },
    };
    let vault = crate::saved::Vault::platform();
    // Checked under the lock that admits the connection: a sign-in cancelled or superseded after its
    // redirect arrived (during the token exchange) must not add or save anything.
    // A saved connection's new token must be saved before it replaces the old one, which is revoked.
    let finished = crate::connection::finish_sign_in_if(&state, epoch, active, connected, persist, still_saved, &vault, saved.is_some(), |guard| {
        let current = guard.oauth_cancel.as_ref().is_some_and(|current| Arc::ptr_eq(current, &cancel));
        if !current || cancel.load(Ordering::SeqCst) {
            return Err("Sign-in cancelled".into());
        }
        guard.oauth_cancel = None;
        Ok(())
    });
    if finished.is_err() {
        release(&state);
    }
    let mut connected = settle(finished, secret, previous_secret, |secret| { std::thread::spawn(move || revoke_secret(secret)); })?;
    connected.errors.extend(cannot_save.map(String::from));
    if let Some(dir) = &data_dir { record_scopes(dir, &mut connected); }
    Ok(connected)
}

/// The token a sign-in replaces: the live connection's, or, when the saved connection did not restore
/// (its server was down, say), the one still in the credential store, which may well be valid.
pub(crate) fn previous_for(live: Option<Secret>, saved_key: Option<&str>, secrets: &dyn crate::saved::Secrets) -> Option<Secret> {
    live.or_else(|| saved_key
        .and_then(|key| secrets.get(key).ok().flatten())
        .and_then(|stored| serde_json::from_str::<Secret>(&stored).ok()))
}

fn same_token(a: &Secret, b: Option<&Secret>) -> bool {
    b.is_some_and(|b| a.token.access_token == b.token.access_token)
}

/// Reads the account with a token the server has just issued. If it cannot be read, the token is
/// revoked, unless it is the one the kept connection uses: Doorkeeper hands back a live token for the
/// same scopes, and revoking it would end that connection too.
pub(crate) fn checked<T>(secret: Secret, kept: Option<&Secret>, check: impl FnOnce(Secret) -> Result<T, String>, revoke: impl FnOnce(Secret)) -> Result<T, String> {
    match check(secret.clone()) {
        Ok(done) => Ok(done),
        Err(error) => {
            if !same_token(&secret, kept) { revoke(secret); }
            Err(error)
        }
    }
}

/// Ends the grant nothing keeps, once the sign-in is decided: refused (cancelled, signed out, or a
/// re-authorization whose new token could not be saved), the new token goes and the previous one
/// stays; admitted, the previous one goes. Either way a token equal to the other is left alone, for
/// the same reason as in [`checked`].
pub(crate) fn settle(finished: Result<Connected, String>, new: Secret, previous: Option<Secret>, mut revoke: impl FnMut(Secret)) -> Result<Connected, String> {
    let same = same_token(&new, previous.as_ref());
    match finished {
        Err(error) => {
            if !same { revoke(new); }
            Err(error)
        }
        Ok(connected) => {
            if let Some(previous) = previous.filter(|_| !same) { revoke(previous); }
            Ok(connected)
        }
    }
}

/// What a browser sign-in asks for: the scopes picked in Connections › Access; else, signing a saved
/// connection in again (`saved` is `Some`), the scopes it was granted last (those this app still
/// registers), so a re-approval neither drops management nor asks again for what was taken away —
/// and only `read` for one saved before its scopes were recorded, whose grant is not known; else a
/// new connection's defaults.
fn scopes_to_ask(chosen: Option<&[String]>, saved: Option<Option<&str>>) -> Result<String, axismundi_client_core::Error> {
    if let Some(chosen) = chosen {
        return mastodon::scope_request(chosen);
    }
    match saved {
        Some(None) => Ok("read".to_owned()),
        Some(Some(stored)) => {
            let registered: Vec<&str> = mastodon::REGISTERED_SCOPES.split_whitespace().collect();
            let kept: Vec<String> = stored.split_whitespace().filter(|scope| registered.contains(scope)).map(str::to_owned).collect();
            mastodon::scope_request(&kept)
        }
        None => Ok(mastodon::DEFAULT_SCOPES.to_owned()),
    }
}

/// Keeps a saved connection's granted scopes in its entry, for signing it in again later. Not kept
/// is said on the connection: the next browser sign-in would ask for the defaults.
fn record_scopes(dir: &std::path::Path, connected: &mut Connected) {
    let (Some(key), Some(summary)) = (connected.saved_key.clone(), connected.mastodon.as_ref()) else { return };
    let scopes = summary.me.granted_scopes.join(" ");
    if let Err(reason) = crate::saved::set_scopes(dir, &key, &scopes) {
        connected.errors.push(format!("The granted scopes were not recorded on this device: {reason}."));
    }
}

/// The Mastodon API route catalogue (one verified release), each route marked when this app calls it.
#[tauri::command]
pub fn mastodon_routes() -> mastodon::Catalogue {
    mastodon::catalogue()
}

/// The instance, account and token-grant documents of one Mastodon API connection, fetched now.
#[tauri::command]
pub async fn mastodon_documents(connection_id: u32, state: tauri::State<'_, Connection>) -> Result<serde_json::Value, String> {
    let client = {
        let guard = state.lock()?;
        guard.connections.get(&connection_id).and_then(|active| active.mastodon.clone())
            .ok_or("This connection has no Mastodon API sign-in")?
    };
    tauri::async_runtime::spawn_blocking(move || client.documents())
        .await.map_err(|_| "The request did not complete".to_string())?
        .map_err(|error| crate::connection::failure("Mastodon", &error))
}

/// A failed administration request: the HTTP status when the server answered, so the page can
/// close only the area a 403 refuses. The body is never sent on.
#[derive(Debug, Serialize)]
pub struct AdminError {
    pub status: Option<u16>,
    pub message: String,
}

impl From<String> for AdminError {
    fn from(message: String) -> Self {
        AdminError { status: None, message }
    }
}

async fn run_admin<T: Send + 'static>(
    state: &Connection,
    connection_id: u32,
    call: impl FnOnce(&mastodon::Client) -> Result<T, axismundi_client_core::Error> + Send + 'static,
) -> Result<T, AdminError> {
    let client = {
        let guard = state.lock().map_err(AdminError::from)?;
        guard.connections.get(&connection_id).and_then(|active| active.mastodon.clone())
            .ok_or_else(|| AdminError::from("This connection has no Mastodon API sign-in".to_string()))?
    };
    tauri::async_runtime::spawn_blocking(move || call(&client))
        .await.map_err(|_| AdminError::from("The request did not complete".to_string()))?
        .map_err(|error| AdminError {
            status: match &error {
                axismundi_client_core::Error::Status { status, .. } | axismundi_client_core::Error::Problem { status, .. } => Some(*status),
                _ => None,
            },
            message: crate::connection::failure("Mastodon", &error),
        })
}

/// Accounts, as moderators see them (`GET /api/v2/admin/accounts`).
#[tauri::command]
pub async fn mastodon_admin_accounts(
    connection_id: u32,
    origin: Option<String>,
    status: Option<String>,
    username: Option<String>,
    max_id: Option<String>,
    state: tauri::State<'_, Connection>,
) -> Result<admin_api::Page<admin_api::AdminAccount>, AdminError> {
    let query = admin_api::AccountQuery { origin, status, username, max_id };
    run_admin(&state, connection_id, move |client| admin_api::accounts(client, &query)).await
}

#[tauri::command]
pub async fn mastodon_admin_account(connection_id: u32, id: String, state: tauri::State<'_, Connection>) -> Result<admin_api::AdminAccount, AdminError> {
    run_admin(&state, connection_id, move |client| admin_api::account(client, &id)).await
}

/// Reports, unresolved or resolved (`GET /api/v1/admin/reports`).
#[tauri::command]
pub async fn mastodon_admin_reports(
    connection_id: u32,
    resolved: bool,
    max_id: Option<String>,
    state: tauri::State<'_, Connection>,
) -> Result<admin_api::Page<admin_api::AdminReport>, AdminError> {
    run_admin(&state, connection_id, move |client| admin_api::reports(client, resolved, max_id.as_deref())).await
}

#[tauri::command]
pub async fn mastodon_admin_report(connection_id: u32, id: String, state: tauri::State<'_, Connection>) -> Result<admin_api::AdminReport, AdminError> {
    run_admin(&state, connection_id, move |client| admin_api::report(client, &id)).await
}

/// One page of the home timeline, newest first; `max_id` continues below the last page.
/// The unread count and the read marker it was counted from.
#[derive(serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Unread {
    pub count: u64,
    pub marker: Option<String>,
}

#[tauri::command]
pub async fn mastodon_notifications_unread(connection_id: u32, state: tauri::State<'_, Connection>) -> Result<Unread, AdminError> {
    run_admin(&state, connection_id, |client| Ok(Unread { marker: notices::read_marker(client)?, count: notices::unread_count(client)? })).await
}

/// "Mark all as read": the account's read marker moves to `last_read_id`.
#[tauri::command]
pub async fn mastodon_notifications_mark_read(connection_id: u32, last_read_id: String, state: tauri::State<'_, Connection>) -> Result<Option<String>, AdminError> {
    run_admin(&state, connection_id, move |client| notices::mark_read(client, &last_read_id)).await
}

#[tauri::command]
pub async fn mastodon_notification_policy(connection_id: u32, state: tauri::State<'_, Connection>) -> Result<notices::Policy, AdminError> {
    run_admin(&state, connection_id, notices::policy).await
}

#[tauri::command]
pub async fn mastodon_notification_requests_merged(connection_id: u32, state: tauri::State<'_, Connection>) -> Result<bool, AdminError> {
    run_admin(&state, connection_id, notices::requests_merged).await
}

#[tauri::command]
pub async fn mastodon_set_notification_policy(connection_id: u32, field: notices::PolicyField, value: String,
    state: tauri::State<'_, Connection>) -> Result<notices::Policy, AdminError> {
    run_admin(&state, connection_id, move |client| notices::set_policy(client, field, &value)).await
}

#[tauri::command]
pub async fn mastodon_notification_requests(connection_id: u32, max_id: Option<String>, state: tauri::State<'_, Connection>) -> Result<notices::RequestPage, AdminError> {
    run_admin(&state, connection_id, move |client| notices::requests(client, max_id.as_deref())).await
}

#[tauri::command]
pub async fn mastodon_notification_request(connection_id: u32, id: String, state: tauri::State<'_, Connection>) -> Result<notices::NotificationRequest, AdminError> {
    run_admin(&state, connection_id, move |client| notices::request(client, &id)).await
}

#[tauri::command]
pub async fn mastodon_decide_notification_requests(connection_id: u32, ids: Vec<String>, accept: bool, state: tauri::State<'_, Connection>) -> Result<(), AdminError> {
    run_admin(&state, connection_id, move |client| notices::decide_requests(client, &ids, accept)).await
}

/// The notifications one filtered sender sent.
#[tauri::command]
pub async fn mastodon_request_notifications(connection_id: u32, account_id: String, max_id: Option<String>,
    state: tauri::State<'_, Connection>) -> Result<notices::NotificationPage, AdminError> {
    run_admin(&state, connection_id, move |client| notices::request_notifications(client, &account_id, max_id.as_deref())).await
}

/// The signed-in account's notifications, grouped and filtered by the server as Mastodon web asks.
#[tauri::command]
pub async fn mastodon_notifications(connection_id: u32, filter: notices::NotificationFilter, max_id: Option<String>,
    state: tauri::State<'_, Connection>) -> Result<notices::NotificationPage, AdminError> {
    run_admin(&state, connection_id, move |client| notices::notifications(client, filter, max_id.as_deref())).await
}

#[tauri::command]
pub async fn mastodon_home(connection_id: u32, max_id: Option<String>, state: tauri::State<'_, Connection>) -> Result<timeline::HomePage, AdminError> {
    run_admin(&state, connection_id, move |client| timeline::home(client, max_id.as_deref())).await
}

/// The signed-in account's bookmarks or favourites, a page at a time.
#[tauri::command]
pub async fn mastodon_saved(connection_id: u32, which: timeline::Saved, max_id: Option<String>, state: tauri::State<'_, Connection>)
    -> Result<admin_api::Page<timeline::Status>, AdminError> {
    run_admin(&state, connection_id, move |client| timeline::saved(client, which, max_id.as_deref())).await
}

/// The posts with a hashtag, a page at a time.
#[tauri::command]
pub async fn mastodon_hashtag(connection_id: u32, name: String, max_id: Option<String>, state: tauri::State<'_, Connection>)
    -> Result<admin_api::Page<timeline::Status>, AdminError> {
    run_admin(&state, connection_id, move |client| timeline::hashtag(client, &name, max_id.as_deref())).await
}

/// A status opened from a timeline: the status itself, read again, and the thread around it.
#[derive(serde::Serialize)]
pub struct Thread {
    pub status: timeline::Status,
    pub context: timeline::Context,
}

#[tauri::command]
pub async fn mastodon_thread(connection_id: u32, id: String, state: tauri::State<'_, Connection>) -> Result<Thread, AdminError> {
    run_admin(&state, connection_id, move |client| Ok(Thread { status: timeline::one(client, &id)?, context: timeline::context(client, &id)? })).await
}

/// Who follows an account, or whom it follows: one page, `max_id` from the page before.
#[tauri::command]
pub async fn mastodon_account_follows(connection_id: u32, id: String, which: accounts::Follows, max_id: Option<String>,
    state: tauri::State<'_, Connection>) -> Result<accounts::AccountPage, AdminError> {
    run_admin(&state, connection_id, move |client| accounts::follows(client, &id, which, max_id.as_deref())).await
}

/// The signed-in account's relationships to these accounts, in one request.
#[tauri::command]
pub async fn mastodon_relationships(connection_id: u32, ids: Vec<String>, state: tauri::State<'_, Connection>)
    -> Result<Vec<accounts::Relationship>, AdminError> {
    run_admin(&state, connection_id, move |client| accounts::relationships(client, &ids)).await
}

/// A hashtag and whether the signed-in account follows it.
#[tauri::command]
pub async fn mastodon_tag(connection_id: u32, name: String, state: tauri::State<'_, Connection>) -> Result<tags::Hashtag, AdminError> {
    run_admin(&state, connection_id, move |client| tags::tag(client, &name)).await
}

/// Follows or unfollows a hashtag; answers the tag as the server now has it.
#[tauri::command]
pub async fn mastodon_tag_follow(connection_id: u32, name: String, follow: bool, state: tauri::State<'_, Connection>)
    -> Result<tags::Hashtag, AdminError> {
    run_admin(&state, connection_id, move |client| tags::follow(client, &name, follow)).await
}

/// The hashtags the signed-in account follows, a page at a time.
#[tauri::command]
pub async fn mastodon_followed_tags(connection_id: u32, max_id: Option<String>, state: tauri::State<'_, Connection>)
    -> Result<admin_api::Page<tags::Hashtag>, AdminError> {
    run_admin(&state, connection_id, move |client| tags::followed(client, max_id.as_deref())).await
}

/// Likes the status (`on`) or takes the like back; answers the status as the server now has it.
#[tauri::command]
pub async fn mastodon_favourite(connection_id: u32, id: String, on: bool, state: tauri::State<'_, Connection>)
    -> Result<timeline::Status, AdminError> {
    run_admin(&state, connection_id, move |client| timeline::favourite(client, &id, on)).await
}

/// Boosts the status (`on`, with its own visibility) or takes the boost back; answers the status as it now is.
#[tauri::command]
pub async fn mastodon_reblog(connection_id: u32, id: String, on: bool, visibility: Option<String>, state: tauri::State<'_, Connection>)
    -> Result<timeline::Status, AdminError> {
    run_admin(&state, connection_id, move |client| timeline::reblog(client, &id, on, visibility.as_deref())).await
}

/// The server's length limit, how a link counts, and the languages a post can carry, for the composer.
#[tauri::command]
pub async fn mastodon_compose_setup(connection_id: u32, state: tauri::State<'_, Connection>) -> Result<compose::Setup, AdminError> {
    run_admin(&state, connection_id, compose::setup).await
}

/// The server's custom emoji for the composer's picker.
#[tauri::command]
pub async fn mastodon_custom_emojis(connection_id: u32, state: tauri::State<'_, Connection>)
    -> Result<Vec<compose::CustomEmoji>, AdminError> {
    run_admin(&state, connection_id, compose::custom_emojis).await
}

/// Writes a new status; `idempotency_key` stays the same when the same post is sent again. Answers the new status.
#[tauri::command]
pub async fn mastodon_post_status(connection_id: u32, status: compose::NewStatus, idempotency_key: String,
    state: tauri::State<'_, Connection>) -> Result<timeline::Status, AdminError> {
    run_admin(&state, connection_id, move |client| compose::post(client, &status, &idempotency_key)).await
}

/// Follows the account (or asks to, when it is locked); answers the relationship as the server now has it.
#[tauri::command]
pub async fn mastodon_follow(connection_id: u32, id: String, state: tauri::State<'_, Connection>)
    -> Result<accounts::Relationship, AdminError> {
    run_admin(&state, connection_id, move |client| accounts::follow(client, &id)).await
}

/// Unfollows the account, or withdraws a request it has not accepted; answers the relationship as it now is.
#[tauri::command]
pub async fn mastodon_unfollow(connection_id: u32, id: String, state: tauri::State<'_, Connection>)
    -> Result<accounts::Relationship, AdminError> {
    run_admin(&state, connection_id, move |client| accounts::unfollow(client, &id)).await
}

/// A profile, the signed-in account's or anyone's.
#[tauri::command]
pub async fn mastodon_account(connection_id: u32, id: String, state: tauri::State<'_, Connection>) -> Result<timeline::Profile, AdminError> {
    run_admin(&state, connection_id, move |client| timeline::account(client, &id)).await
}

/// One page of a profile's list. The first page of Activity (whatever its switches) carries the pinned posts in `pinned`; they are extra, so a
/// failure to read them leaves the page as it is and says so in `pinned_error`.
#[derive(serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ProfilePage {
    pub pinned: Vec<timeline::Status>,
    pub pinned_error: Option<String>,
    pub items: Vec<timeline::Status>,
    pub next: Option<String>,
}

#[tauri::command]
pub async fn mastodon_account_statuses(
    connection_id: u32,
    id: String,
    tab: timeline::ProfileTab,
    filter: timeline::ProfileFilter,
    max_id: Option<String>,
    state: tauri::State<'_, Connection>,
) -> Result<ProfilePage, AdminError> {
    run_admin(&state, connection_id, move |client| {
        let page = timeline::account_statuses(client, &id, tab, filter, max_id.as_deref())?;
        let (pinned, pinned_error) = if tab == timeline::ProfileTab::Activity && max_id.is_none() {
            match timeline::pinned(client, &id) {
                Ok(pinned) => (pinned, None),
                Err(error) => (Vec::new(), Some(error.to_string())),
            }
        } else {
            (Vec::new(), None)
        };
        Ok(ProfilePage { pinned, pinned_error, items: page.items, next: page.next })
    }).await
}

/// The account's own choice of what starts open: content warnings and sensitive media.
#[tauri::command]
pub async fn mastodon_reading(connection_id: u32, state: tauri::State<'_, Connection>) -> Result<timeline::Reading, AdminError> {
    run_admin(&state, connection_id, timeline::reading).await
}

/// Stops the browser sign-in that is waiting, if any.
#[tauri::command]
pub fn mastodon_sign_in_cancel(state: tauri::State<'_, Connection>) -> Result<(), String> {
    if let Some(cancel) = state.lock()?.oauth_cancel.take() {
        cancel.store(true, Ordering::SeqCst);
    }
    Ok(())
}

/// Revokes a token on its server, reading the revocation endpoint from the instance first.
fn revoke_secret(secret: Secret) {
    let Ok(base) = Url::parse(&secret.base) else { return };
    if let Ok(instance) = mastodon::probe(&base) {
        if let Ok(client) = mastodon::Client::new(secret, instance) {
            let _ = client.revoke();
        }
    }
}

/// Revokes the token in a stored secret, in the background, when the secret is a Mastodon API
/// one. Anything else (a password) is left alone.
pub(crate) fn revoke_stored(stored: &str) {
    if let Ok(secret) = serde_json::from_str::<Secret>(stored) {
        std::thread::spawn(move || revoke_secret(secret));
    }
}

/// Signs a saved Mastodon API connection in with its stored token. A revoked or missing token
/// answers "Sign-in required": the person signs in through the browser again.
pub(crate) async fn restore(state: &Connection, saved: crate::saved::Saved, dir: std::path::PathBuf) -> Result<Connected, String> {
    let vault = crate::saved::Vault::platform();
    let stored = crate::saved::Secrets::get(&vault, &saved.key)?.ok_or("Sign-in required")?;
    let secret: Secret = serde_json::from_str(&stored).map_err(|_| "Sign-in required")?;
    if Some(secret.base.as_str()) != saved.plan.mastodon.as_deref() {
        return Err("Sign-in required".into());
    }
    let epoch = {
        let guard = state.lock()?;
        let login = (secret.base.clone(), saved.username.clone(), crate::saved::MASTODON_OAUTH);
        let still_saved = Some((dir.clone(), saved.key.clone()));
        if let Some(active) = guard.connections.values().find(|active| active.login == login) {
            return crate::connection::already_connected(active, still_saved.as_ref());
        }
        guard.epoch
    };
    let (connected, active) = tauri::async_runtime::spawn_blocking(move || {
        let base = Url::parse(&secret.base).map_err(|error| error.to_string())?;
        let instance = mastodon::probe(&base).map_err(|error| crate::connection::failure("Mastodon", &error))?;
        active(mastodon::Client::new(secret, instance).map_err(|error| crate::connection::failure("Mastodon", &error))?)
    })
        .await
        .map_err(|_| "Sign-in did not complete".to_string())?
        .map_err(|error| if error.contains("HTTP 401") { "Sign-in required".to_string() } else { error })?;
    if connected.username != saved.username {
        return Err("The stored token belongs to another account. Sign in again.".into());
    }
    let mut connected = crate::connection::finish_sign_in(state, epoch, active, connected, None, Some((dir.clone(), saved.key)), &vault)?;
    record_scopes(&dir, &mut connected);
    Ok(connected)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_saved_connection_is_signed_in_again_with_the_scopes_it_had() {
        let picked = vec!["write".to_owned()];
        assert_eq!(scopes_to_ask(Some(&picked), Some(Some("read admin:read"))).unwrap(), "read write", "a pick wins");
        assert_eq!(scopes_to_ask(None, Some(Some("read admin:read"))).unwrap(), "read admin:read", "management is kept");
        assert_eq!(scopes_to_ask(None, Some(Some("read"))).unwrap(), "read", "write taken away is not asked again");
        assert_eq!(scopes_to_ask(None, Some(Some("read admin:read:reports"))).unwrap(), "read", "a scope no longer registered is dropped");
        assert_eq!(scopes_to_ask(None, Some(None)).unwrap(), "read", "saved before scopes were recorded: nothing more than read");
        assert_eq!(scopes_to_ask(None, None).unwrap(), mastodon::DEFAULT_SCOPES, "a new connection");
    }

    #[test]
    fn only_the_callback_path_is_read() {
        assert_eq!(callback_query("GET /callback?code=a&state=b HTTP/1.1"), Some("code=a&state=b"));
        assert_eq!(callback_query("GET /callback HTTP/1.1"), Some(""));
        assert_eq!(callback_query("GET /favicon.ico HTTP/1.1"), None);
        assert_eq!(callback_query("POST /callback?code=a HTTP/1.1"), None);
    }

    #[test]
    fn the_browser_page_escapes_what_it_shows() {
        assert!(page("<b>", "a & b").contains("&lt;b&gt;") && page("t", "a & b").contains("a &amp; b"));
    }

    /// A fake browser: follows the authorization URL's redirect_uri to the loopback listener with
    /// the state it was given, as the server would after the person approves.
    #[test]
    fn a_redirect_with_this_sign_ins_state_reaches_the_token_exchange() {
        let endpoints = oauth::Endpoints {
            authorization: "https://social.test/oauth/authorize".into(),
            token: "http://127.0.0.1:9/oauth/token".into(), // nothing listens: the exchange fails after the code
            revocation: None, pkce_s256: true, scopes_supported: vec![],
        };
        let instance = Instance { base: "https://social.test".into(), domain: "social.test".into(), title: String::new(), version: "5.0.4".into(), api_version: Some(12), endpoints };
        let client = oauth::ClientId { id: "client".into(), secret: None };
        let cancel = AtomicBool::new(false);
        let result = authorize(&instance, &client, "read", |url| {
            let url = Url::parse(url).unwrap();
            let query: std::collections::HashMap<_, _> = url.query_pairs().into_owned().collect();
            let redirect = Url::parse(&query["redirect_uri"]).unwrap();
            let (port, state) = (redirect.port().unwrap(), query["state"].clone());
            std::thread::spawn(move || {
                // A stray request first, then a forged one, then the real redirect.
                for target in ["/favicon.ico".to_owned(), "/callback?code=x&state=forged".into(), format!("/callback?code=x&state={state}")] {
                    let mut stream = TcpStream::connect(("127.0.0.1", port)).unwrap();
                    write!(stream, "GET {target} HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n").unwrap();
                    let mut answer = String::new();
                    let _ = std::io::Read::read_to_string(&mut stream, &mut answer);
                }
            });
            Ok(())
        }, &cancel);
        // The code was accepted and the exchange was attempted against the (dead) token endpoint.
        assert_eq!(result.unwrap_err(), "Mastodon token: request failed.");
    }

    #[test]
    fn cancelling_stops_the_wait() {
        let instance = Instance {
            base: "https://social.test".into(), domain: String::new(), title: String::new(), version: String::new(), api_version: None,
            endpoints: oauth::Endpoints { authorization: "https://social.test/oauth/authorize".into(), token: String::new(), revocation: None, pkce_s256: true, scopes_supported: vec![] },
        };
        let cancel = AtomicBool::new(true);
        let result = authorize(&instance, &oauth::ClientId { id: "c".into(), secret: None }, "read", |_| Ok(()), &cancel);
        assert_eq!(result.unwrap_err(), "Sign-in cancelled");
    }

    /// The IPC shape of a Mastodon API connection, read by `mastodon-model.spec.ts`.
/// The administration commands as the GUI reads them, from responses shaped as local Mastodon
    /// 5.0.4 sent them (an account list page, a report, and the 403 a role without access gets).
    #[test]
    fn mastodon_admin_fixture_matches_the_ipc_contract() {
        let account: serde_json::Value = serde_json::from_str(r#"{"id":"117864380924659930","username":"alice","domain":null,
            "created_at":"2026-12-28T14:22:06.560Z","email":"alice@example.org","ip":null,"confirmed":true,"suspended":false,
            "silenced":false,"sensitized":false,"disabled":false,"approved":true,"locale":null,"invite_request":null,"ips":[],
            "account":{"id":"117864380924659930","username":"alice","acct":"alice","display_name":"","note":"",
              "url":"https://localhost:18891/@alice","avatar":"https://localhost:18891/avatars/original/missing.png",
              "followers_count":0,"following_count":0,"statuses_count":0},
            "role":{"id":"-99","name":"","permissions":"65536"}}"#).unwrap();
        let report: serde_json::Value = serde_json::from_str(r#"{"id":"1","action_taken":false,"action_taken_at":null,"category":"other",
            "comment":"Axismundi admin test report","forwarded":false,"created_at":"2026-12-28T17:52:03.492Z","updated_at":"2026-12-28T17:52:03.492Z",
            "account":{"id":"117864380924659930","username":"alice","account":{"id":"117864380924659930","acct":"alice","display_name":"","avatar":"https://localhost:18891/avatars/original/missing.png"}},
            "target_account":{"id":"117864380422270054","username":"moderator","account":{"id":"117864380422270054","acct":"moderator","display_name":"","avatar":"https://localhost:18891/avatars/original/missing.png"}},
            "assigned_account":null,"action_taken_by_account":null,
            "statuses":[{"id":"117865206445419103","content":"<p>Axismundi admin test post</p>","url":"https://localhost:18891/@moderator/117865206445419103",
              "created_at":"2026-12-28T17:52:03.000Z","spoiler_text":"","media_attachments":[]}],"rules":[]}"#).unwrap();
        let actual = serde_json::json!({
            "accounts": admin_api::Page { items: vec![admin_api::admin_account(&account)], next: Some("117864380422270054".into()) },
            "report": admin_api::admin_report(&report),
            "forbidden": AdminError { status: Some(403), message: "Mastodon: HTTP 403.".into() },
        });
        if std::env::var_os("AXISMUNDI_UPDATE_FIXTURES").is_some() {
            std::fs::write(concat!(env!("CARGO_MANIFEST_DIR"), "/../src/app/mastodon/mastodon-admin.fixture.json"),
                serde_json::to_string_pretty(&actual).unwrap() + "\n").unwrap();
        }
        let fixture: serde_json::Value = serde_json::from_str(include_str!("../../src/app/mastodon/mastodon-admin.fixture.json")).unwrap();
        assert_eq!(fixture, actual);
    }

        /// `mastodon_routes` as the GUI reads it: the shape and both marks, on a slice of the catalogue
    /// (the whole of it is core's committed file, checked by its generator).
    /// `mastodon_home` and `mastodon_thread` as the GUI reads them, from core's sample boost.
    #[test]
    fn mastodon_timeline_fixture_matches_the_ipc_contract() {
        let row: serde_json::Value = serde_json::from_str(include_str!("../../../core/data/samples/mastodon-home-boost.json")).unwrap();
        let boosted = row["reblog"].clone();
        let home = timeline::HomePage { items: vec![timeline::status(&row)], next: Some("199".into()), partial: false };
        let thread = Thread { status: timeline::status(&boosted), context: timeline::Context { ancestors: vec![], descendants: vec![] } };
        let reading = timeline::Reading { expand_media: "default".into(), expand_spoilers: false };
        let account: serde_json::Value = serde_json::from_str(include_str!("../../../core/data/samples/mastodon-account.json")).unwrap();
        let profile = timeline::profile(&account);
        let profile_page = ProfilePage { pinned: vec![timeline::status(&boosted)], pinned_error: None, items: vec![], next: None };
        let notified: serde_json::Value = serde_json::from_str(include_str!("../../../core/data/samples/mastodon-notifications.json")).unwrap();
        let notifications = notices::NotificationPage {
            items: notices::groups(&notified).unwrap(), next: Some("41".into()) };
        let saved = admin_api::Page { items: vec![timeline::status(&row)], next: Some("77".into()) };
        let hashtag = admin_api::Page { items: vec![timeline::status(&row)], next: Some("88".into()) };
        let tag = tags::hashtag(&serde_json::json!({"id": "7", "name": "WordPress", "url": "https://example.org/tags/wordpress",
            "history": [], "following": true}));
        let followed_tags = admin_api::Page { items: vec![tag.clone()], next: Some("12".into()) };
        let setup = compose::setup_from(&serde_json::json!({"configuration": {"statuses": {"max_characters": 500,
            "characters_reserved_per_url": 23}}}), &serde_json::json!([{"code": "ko", "name": "Korean"}]));
        let custom_emojis = compose::custom_emojis_from(&serde_json::json!([{"shortcode": "blobcat",
            "url": "https://files.example.org/blobcat.gif", "static_url": "https://files.example.org/blobcat.png",
            "visible_in_picker": true, "category": "Blobs"}]));
        let actual = serde_json::json!({"composeSetup": setup, "customEmojis": custom_emojis, "home": home, "saved": saved, "hashtag": hashtag, "tag": tag, "followedTags": followed_tags, "thread": thread, "reading": reading, "profile": profile, "profilePage": profile_page,
            "notifications": notifications,
            "requests": notices::RequestPage { items: vec![notices::NotificationRequest {
                id: "5".into(), account: timeline::author(&notified["accounts"][2]), limited: false, count: 2, last_status: None }], next: None },
            "unread": Unread { count: 3, marker: Some("44".into()) },
            "follows": accounts::AccountPage { items: vec![accounts::listed(&account)], next: Some("9".into()) },
            "relationships": vec![accounts::Relationship { id: profile.id.clone(), following: true, requested: false, followed_by: true,
                blocked_by: false, blocking: false, muting: false }],
            "policy": notices::Policy { for_not_following: "accept".into(), for_not_followers: "accept".into(), for_new_accounts: "accept".into(),
                for_private_mentions: "filter".into(), for_limited_accounts: "filter".into(), for_bots: "accept".into(),
                pending_requests_count: 1, pending_notifications_count: 2 }});
        if std::env::var_os("AXISMUNDI_UPDATE_FIXTURES").is_some() {
            std::fs::write(concat!(env!("CARGO_MANIFEST_DIR"), "/../src/app/mastodon/mastodon-timeline.fixture.json"),
                serde_json::to_string_pretty(&actual).unwrap() + "\n").unwrap();
        }
        let fixture: serde_json::Value = serde_json::from_str(include_str!("../../src/app/mastodon/mastodon-timeline.fixture.json")).unwrap();
        assert_eq!(fixture, actual);
    }

    #[test]
    fn mastodon_routes_fixture_matches_the_ipc_contract() {
        let mut catalogue = mastodon_routes();
        let mut kept: Vec<_> = catalogue.routes.iter().filter(|route| route.in_app).take(2).cloned().collect();
        kept.extend(catalogue.routes.iter().filter(|route| !route.in_app && route.path.starts_with("/api/v1/admin/")).take(1).cloned());
        kept.extend(catalogue.routes.iter().filter(|route| route.method.contains('|')).take(1).cloned());
        catalogue.routes = kept;
        catalogue.scopes.retain(|scope| ["read", "profile", "read:statuses", "write", "write:statuses", "push", "admin:read", "admin:read:reports"].contains(&scope.name.as_str()));
        let actual = serde_json::to_value(&catalogue).unwrap();
        if std::env::var_os("AXISMUNDI_UPDATE_FIXTURES").is_some() {
            std::fs::write(concat!(env!("CARGO_MANIFEST_DIR"), "/../src/app/mastodon/mastodon-routes.fixture.json"),
                serde_json::to_string_pretty(&actual).unwrap() + "\n").unwrap();
        }
        let fixture: serde_json::Value = serde_json::from_str(include_str!("../../src/app/mastodon/mastodon-routes.fixture.json")).unwrap();
        assert_eq!(fixture, actual);
    }

    fn test_secret(base: &str, token: &str) -> Secret {
        Secret { client: oauth::ClientId { id: "c".into(), secret: None }, token: oauth::Token { access_token: token.into(), scopes: vec!["read".into()] }, base: base.into() }
    }

    /// A mock server that answers every request with 500, as verify_credentials might during an
    /// outage: the new token is revoked, unless the server handed back the kept connection's token.
    #[test]
    fn a_mastodon_token_whose_account_cannot_be_read_is_revoked_unless_kept() {
        let server = TcpListener::bind(("127.0.0.1", 0)).unwrap();
        let base = format!("http://{}", server.local_addr().unwrap());
        std::thread::spawn(move || {
            for stream in server.incoming().take(2) {
                use std::io::Read as _;
                let mut stream = stream.unwrap();
                let mut buffer = [0u8; 4096];
                let _ = stream.read(&mut buffer);
                assert!(String::from_utf8_lossy(&buffer).starts_with("GET /api/v1/accounts/verify_credentials"));
                let body = r#"{"error":"Internal error"}"#;
                let _ = write!(stream, "HTTP/1.1 500 Internal Server Error\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}", body.len());
            }
        });
        let instance = Instance {
            base: base.clone(), domain: "m.test".into(), title: String::new(), version: "5.0.4".into(), api_version: Some(12),
            endpoints: oauth::Endpoints { authorization: format!("{base}/oauth/authorize"), token: format!("{base}/oauth/token"),
                revocation: Some(format!("{base}/oauth/revoke")), pkce_s256: true, scopes_supported: vec!["read".into()] },
        };
        let read = |secret: Secret| active(mastodon::Client::new(secret, instance.clone()).unwrap());
        let mut revoked = vec![];
        assert!(checked(test_secret(&base, "new"), Some(&test_secret(&base, "old")), read, |s| revoked.push(s.token.access_token)).is_err());
        assert_eq!(revoked, ["new"]);
        let mut revoked = vec![];
        assert!(checked(test_secret(&base, "same"), Some(&test_secret(&base, "same")), read, |s| revoked.push(s.token.access_token)).is_err());
        assert!(revoked.is_empty(), "the kept connection's token is not revoked");
    }

    #[test]
    fn mastodon_fixture_matches_the_ipc_contract() {
        let instance = Instance {
            base: "https://localhost:18891".into(), domain: "localhost:18891".into(), title: "Mastodon".into(),
            version: "5.0.4".into(), api_version: Some(12),
            endpoints: oauth::Endpoints {
                authorization: "https://localhost:18891/oauth/authorize".into(), token: "https://localhost:18891/oauth/token".into(),
                revocation: Some("https://localhost:18891/oauth/revoke".into()), pkce_s256: true,
                scopes_supported: vec!["read".into(), "admin:read".into()],
            },
        };
        // verify_credentials as Mastodon 5.0.4 answers it, cut to what the summary reads.
        let connected = |acct: &str, role: serde_json::Value, scopes: &[&str]| {
            let account = serde_json::json!({
                "id": "1", "acct": acct, "display_name": "", "url": format!("https://localhost:18891/@{acct}"), "avatar": null,
                "created_at": "2026-12-27T00:00:00.000Z", "note": "<p>Test <a href=\"https://localhost:18891/tags/axismundi\">#axismundi</a></p>",
                "locked": false, "bot": false, "statuses_count": 1, "followers_count": 0, "following_count": 2,
                "fields": [{"name": "Site", "value": "<a href=\"https://example.org\" rel=\"me\">example.org</a>", "verified_at": null}],
                "source": {"privacy": "public", "sensitive": false, "language": "en"},
                "role": role,
            });
            let me = mastodon::me_from(&account, scopes.iter().map(|scope| (*scope).to_owned()).collect(), "localhost:18891").unwrap();
            let summary = Summary { instance: instance.clone(), me, verified_against: mastodon::VERIFIED_AGAINST, minimum_supported: mastodon::MINIMUM_SUPPORTED };
            serde_json::to_value(Connected::mastodon(acct.into(), instance.base.clone(), summary, serde_json::json!({"acct": acct}))).unwrap()
        };
        let role = |id: &str, name: &str, bits: &str| serde_json::json!({"id": id, "name": name, "permissions": bits});
        // Measured on Mastodon 5.0.4: the default Moderator role, and a user with no role (id -99).
        let actual = serde_json::json!({
            "moderator": connected("moderator", role("1", "Moderator", "1115420"), &["read"]),
            "alice": connected("alice", role("-99", "", "65536"), &["read"]),
        });
        if std::env::var_os("AXISMUNDI_UPDATE_FIXTURES").is_some() {
            std::fs::write(concat!(env!("CARGO_MANIFEST_DIR"), "/../src/app/mastodon/mastodon.fixture.json"),
                serde_json::to_string_pretty(&actual).unwrap() + "\n").unwrap();
            return;
        }
        let fixture: serde_json::Value = serde_json::from_str(include_str!("../../src/app/mastodon/mastodon.fixture.json")).unwrap();
        assert_eq!(fixture, actual);
    }
}
