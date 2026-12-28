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
use axismundi_client_core::oauth::{self, Redirect};
use serde::Serialize;
use url::Url;

use crate::connection::{Active, Connected, Connection, LoginPlan, Persist};

/// How long the app waits for the person to finish in the browser.
const WAIT: Duration = Duration::from_secs(10 * 60);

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

/// The page the browser shows once the redirect has been read.
fn page(title: &str, message: &str) -> String {
    let escape = |text: &str| text.replace('&', "&amp;").replace('<', "&lt;").replace('>', "&gt;");
    format!(
        "<!DOCTYPE html><html lang=\"en\"><meta charset=\"utf-8\"><title>{0}</title>\
         <body style=\"font-family:system-ui,sans-serif;max-width:32rem;margin:4rem auto;padding:0 1rem\">\
         <h1>{0}</h1><p>{1}</p></body></html>",
        escape(title), escape(message),
    )
}

fn respond(mut stream: TcpStream, status: &str, body: &str) {
    let _ = write!(
        stream,
        "HTTP/1.1 {status}\r\nContent-Type: text/html; charset=utf-8\r\nContent-Length: {}\r\nCache-Control: no-store\r\nConnection: close\r\n\r\n{body}",
        body.len(),
    );
}

/// The query of a `GET /callback?…` request line, or None for any other request.
fn callback_query(request_line: &str) -> Option<&str> {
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
                    Redirect::Code(_) => ("Approval received", "Return to Axismundi to see the result. You can close this tab."),
                    Redirect::Denied { .. } => ("Not signed in", "Authorization was declined. You can close this tab."),
                };
                respond(stream, "200 OK", &page(title, message));
                return Ok(redirect);
            }
            // A stray or forged redirect does not end the wait: the real one may still come.
            Err(_) => respond(stream, "400 Bad Request", &page("Not this sign-in", "This link does not belong to the sign-in Axismundi is waiting for.")),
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

/// The client registered on this instance earlier, if the server still knows it; otherwise a new
/// registration, kept for next time. Kept in the credential store: it holds the client secret.
fn client_for(vault: &dyn crate::saved::Secrets, instance: &Instance) -> Result<oauth::ClientId, String> {
    let key = app_key(&instance.base);
    if let Some(client) = vault.get(&key).ok().flatten().and_then(|stored| serde_json::from_str::<oauth::ClientId>(&stored).ok()) {
        match mastodon::client_known(instance, &client) {
            Ok(true) => return Ok(client),
            Ok(false) => {}
            Err(error) => return Err(crate::connection::failure("Mastodon", &error)),
        }
    }
    let client = mastodon::register(instance).map_err(|error| crate::connection::failure("Mastodon app registration", &error))?;
    // Not kept is not fatal: the next sign-in registers again.
    let _ = serde_json::to_string(&client).map(|stored| vault.put(&key, &stored));
    Ok(client)
}

/// Starts the browser sign-in and waits for it to finish. Without `saved_key` it signs in to the
/// discovered Mastodon API as a new connection. With it, it signs the saved connection in again:
/// the approved account must be that connection's, and its token is replaced. `management` asks
/// for `admin:read` as well (Connections › Access); otherwise only `read`. Scope is fixed when the
/// grant is approved, so adding it is a new approval, not a refresh.
#[tauri::command]
pub async fn mastodon_sign_in<R: tauri::Runtime>(
    remember_sign_in: Option<bool>,
    saved_key: Option<String>,
    management: Option<bool>,
    app: tauri::AppHandle<R>,
    state: tauri::State<'_, Connection>,
) -> Result<Connected, String> {
    let scopes = if management.unwrap_or(false) { mastodon::ADMIN_SCOPES } else { mastodon::DEFAULT_SCOPES };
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
    let release = |state: &Connection| {
        if let Ok(mut guard) = state.lock() {
            if guard.oauth_cancel.as_ref().is_some_and(|current| Arc::ptr_eq(current, &cancel)) {
                guard.oauth_cancel = None;
            }
        }
    };
    let opener = app.clone();
    let waiting = Arc::clone(&cancel);
    let result = tauri::async_runtime::spawn_blocking(move || -> Result<(Secret, Connected, Active), String> {
        let base = Url::parse(&base).map_err(|error| error.to_string())?;
        let instance = mastodon::probe(&base).map_err(|error| crate::connection::failure("Mastodon", &error))?;
        let client = client_for(&crate::saved::Vault::platform(), &instance)?;
        let token = authorize(&instance, &client, scopes, |url| {
            use tauri_plugin_opener::OpenerExt as _;
            opener.opener().open_url(url, None::<&str>).map_err(|error| format!("Could not open the browser: {error}"))
        }, &waiting)?;
        let secret = Secret { client, token, base: instance.base.clone() };
        let client = mastodon::Client::new(secret.clone(), instance).map_err(|error| crate::connection::failure("Mastodon", &error))?;
        let (connected, active) = active(client)?;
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
    let mut connected = match finished {
        Ok(connected) => connected,
        Err(error) => {
            release(&state);
            // The grant was made in the browser but nothing keeps it: end it on the server, unless
            // the server handed back the token the kept connection still uses.
            let same = previous_secret.as_ref().is_some_and(|previous| previous.token.access_token == secret.token.access_token);
            if !same {
                let secret = secret.clone();
                std::thread::spawn(move || revoke_secret(secret));
            }
            return Err(error);
        }
    };
    connected.errors.extend(cannot_save.map(String::from));
    // The replaced grant is ended, unless the server handed the same token back (Mastodon reuses a
    // live token for the same scopes: revoking it would end the new connection too).
    if let Some(previous) = previous_secret.filter(|previous| previous.token.access_token != secret.token.access_token) {
        std::thread::spawn(move || revoke_secret(previous));
    }
    Ok(connected)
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
    crate::connection::finish_sign_in(state, epoch, active, connected, None, Some((dir, saved.key)), &vault)
}

#[cfg(test)]
mod tests {
    use super::*;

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
    /// `mastodon_routes` as the GUI reads it: the shape and both marks, on a slice of the catalogue
    /// (the whole of it is core's committed file, checked by its generator).
    #[test]
    fn mastodon_routes_fixture_matches_the_ipc_contract() {
        let mut catalogue = mastodon_routes();
        let mut kept: Vec<_> = catalogue.routes.iter().filter(|route| route.in_app).take(2).cloned().collect();
        kept.extend(catalogue.routes.iter().filter(|route| !route.in_app && route.path.starts_with("/api/v1/admin/")).take(1).cloned());
        kept.extend(catalogue.routes.iter().filter(|route| route.method.contains('|')).take(1).cloned());
        catalogue.routes = kept;
        let actual = serde_json::to_value(&catalogue).unwrap();
        if std::env::var_os("AXISMUNDI_UPDATE_FIXTURES").is_some() {
            std::fs::write(concat!(env!("CARGO_MANIFEST_DIR"), "/../src/app/mastodon/mastodon-routes.fixture.json"),
                serde_json::to_string_pretty(&actual).unwrap() + "\n").unwrap();
        }
        let fixture: serde_json::Value = serde_json::from_str(include_str!("../../src/app/mastodon/mastodon-routes.fixture.json")).unwrap();
        assert_eq!(fixture, actual);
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
        let connected = |acct: &str, role: Option<mastodon::Role>, scopes: &[&str]| {
            let me = Me {
                id: "1".into(), acct: acct.into(), handle: format!("@{acct}@localhost:18891"), display_name: String::new(),
                url: Some(format!("https://localhost:18891/@{acct}")), avatar: None, role,
                granted_scopes: scopes.iter().map(|scope| (*scope).to_owned()).collect(),
            };
            let summary = Summary { instance: instance.clone(), me, verified_against: mastodon::VERIFIED_AGAINST, minimum_supported: mastodon::MINIMUM_SUPPORTED };
            serde_json::to_value(Connected::mastodon(acct.into(), instance.base.clone(), summary, serde_json::json!({"acct": acct}))).unwrap()
        };
        let role = |id: &str, name: &str, bits: &str| mastodon::Role {
            id: id.into(), name: name.into(), permissions: bits.into(), permission_names: mastodon::permission_names(bits),
        };
        // Measured on Mastodon 5.0.4: the default Moderator role, and a user with no role (id -99).
        let actual = serde_json::json!({
            "moderator": connected("moderator", Some(role("1", "Moderator", "1115420")), &["read"]),
            "alice": connected("alice", Some(role("-99", "", "65536")), &["read"]),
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
