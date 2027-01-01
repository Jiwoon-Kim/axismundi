//! Misskey API sign-in with MiAuth through the system browser: the app opens `/miauth/{session}` on
//! the instance in the default browser and listens on a loopback port for the callback Misskey sends
//! the browser to once the person approves. Then it fetches the token with the session id. The
//! password is typed only into the server's page; the token is kept in the OS credential store.
//! See `docs/DESIGN-MISSKEY-CONNECTION.md`.

use std::io::{BufRead as _, BufReader};
use std::net::TcpListener;
use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::Arc;
use std::time::{Duration, Instant};

use axismundi_client_core::misskey_notes as notes;
use axismundi_client_core::misskey::{self, Instance, Me, Secret};
use serde::Serialize;
use url::Url;

use crate::connection::{Active, Connected, Connection, LoginPlan, Persist};
use crate::mastodon::{callback_query, page, respond, WAIT};

/// What the GUI shows for a Misskey API connection.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Summary {
    pub instance: Instance,
    pub me: Me,
    /// The Misskey release this client was checked against; shown beside the server's.
    pub verified_against: &'static str,
}

/// The session id a callback query names, when it is this sign-in's.
fn session_of<'a>(query: &'a str, expected: &str) -> Option<&'a str> {
    query.split('&').filter_map(|pair| pair.split_once('=')).find(|(key, _)| *key == "session")
        .map(|(_, value)| value).filter(|value| *value == expected)
}

/// Waits on the loopback listener for this session's callback, answering anything else with 404 or
/// 400. Stops when cancelled or after [`WAIT`]. The callback only says the person approved; the token
/// is fetched afterwards, so the page does not claim the sign-in worked.
fn wait_for_callback(listener: &TcpListener, session: &str, cancel: &AtomicBool) -> Result<(), String> {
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
        if session_of(query, session).is_some() {
            respond(stream, "200 OK", &page("Approval received", "The app is finishing the sign-in and shows the result there."));
            return Ok(());
        }
        // A stray or forged callback does not end the wait: the real one may still come.
        respond(stream, "400 Bad Request", &page("Not this sign-in", "This link does not belong to the sign-in the app is waiting for."));
    }
}

/// Opens the MiAuth page and waits for the callback, then fetches the token. Blocking. MiAuth has
/// no refusal callback: declining leaves the wait running until it is cancelled or times out.
fn authorize(instance: &Instance, permissions: &[&str], open: impl FnOnce(&str) -> Result<(), String>, cancel: &AtomicBool) -> Result<String, String> {
    // Bound before the browser opens, so the callback cannot arrive before anyone listens.
    let listener = TcpListener::bind(("127.0.0.1", 0)).map_err(|error| format!("Could not listen for the sign-in: {error}"))?;
    let port = listener.local_addr().map_err(|error| error.to_string())?.port();
    let authorization = misskey::authorize(instance, permissions, &format!("http://127.0.0.1:{port}/callback"))
        .map_err(|error| crate::connection::failure("Misskey", &error))?;
    open(authorization.url.as_str())?;
    wait_for_callback(&listener, &authorization.session, cancel)?;
    misskey::check(instance, &authorization.session)
        .map_err(|error| crate::connection::failure("Misskey", &error))?
        .ok_or_else(|| "Misskey did not hand out the token for this sign-in. Try again.".into())
}

fn probe(base: &str) -> Result<Instance, String> {
    let base = Url::parse(base).map_err(|error| error.to_string())?;
    let instance = misskey::probe(&base).map_err(|error| crate::connection::failure("Misskey", &error))?;
    if !instance.miauth {
        return Err("This Misskey API server does not offer MiAuth sign-in.".into());
    }
    Ok(instance)
}

/// Builds the connection for a signed-in client.
fn active(client: misskey::Client) -> Result<(Connected, Active), String> {
    let (me, document) = client.me().map_err(|error| crate::connection::failure("Misskey", &error))?;
    let instance = client.instance().clone();
    let summary = Summary { instance: instance.clone(), me: me.clone(), verified_against: misskey::VERIFIED_AGAINST };
    let connected = Connected::misskey(me.username.clone(), instance.base.clone(), summary, document);
    let active = Active::misskey((instance.base.clone(), me.username.clone(), crate::saved::MISSKEY_MIAUTH), client);
    Ok((connected, active))
}

/// Starts the MiAuth sign-in and waits for it to finish. Without `saved_key` it signs in to the
/// discovered Misskey API as a new connection. With it, it signs the saved connection in again: the
/// approved account must be that connection's, and its token is replaced.
/// What Access offers (misskey_access_catalogue): the permission every connection keeps, the defaults
/// (general) and administration, as this app asks for them.
#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct AccessCatalogue {
    pub required: &'static str,
    pub general: &'static [&'static str],
    pub admin: &'static [&'static str],
}

#[tauri::command]
pub fn misskey_access_catalogue() -> AccessCatalogue {
    AccessCatalogue { required: misskey::REQUIRED_PERMISSION, general: misskey::DEFAULT_PERMISSIONS, admin: misskey::ADMIN_PERMISSIONS }
}

#[tauri::command]
pub async fn misskey_sign_in<R: tauri::Runtime>(
    remember_sign_in: Option<bool>,
    saved_key: Option<String>,
    permissions: Option<Vec<String>>,
    app: tauri::AppHandle<R>,
    state: tauri::State<'_, Connection>,
) -> Result<Connected, String> {
    let data_dir = crate::connection::data_dir(&app);
    let saved = match &saved_key {
        Some(key) => {
            let dir = data_dir.as_ref().ok_or("No app data folder")?;
            let entry = crate::saved::list(dir)?.into_iter()
                .find(|item| &item.key == key && item.auth == crate::saved::MISSKEY_MIAUTH)
                .ok_or("This saved connection no longer exists")?;
            entry.restorable()?;
            Some(entry)
        }
        None => None,
    };
    if permissions.is_some() && saved.is_none() {
        return Err("Only a saved connection can change its access.".into());
    }
    let cancel = Arc::new(AtomicBool::new(false));
    let (base, epoch, previous_secret) = {
        let mut guard = state.lock()?;
        let previous_secret = saved_key.as_ref().and_then(|key| guard.connections.values()
            .find(|active| active.saved.as_ref() == Some(key))
            .and_then(|active| active.misskey.as_ref().map(|client| client.secret().clone())));
        let base = match &saved {
            Some(entry) => entry.plan.misskey.clone().ok_or("This saved connection has no Misskey API address")?,
            None => guard.plan.as_ref().and_then(|plan| plan.misskey.clone()).ok_or("Discover the Misskey API before signing in")?,
        };
        if let Some(previous) = guard.oauth_cancel.replace(Arc::clone(&cancel)) {
            previous.store(true, Ordering::SeqCst); // one browser sign-in at a time
        }
        (base, guard.epoch, previous_secret)
    };
    // A saved connection that did not restore (its server was down, say) has no live client, but its
    // stored token may still be valid: it is the one the new token replaces, so it is revoked too.
    let previous_secret = previous_for(previous_secret, saved_key.as_deref(), &crate::saved::Vault::platform());
    // A new connection asks for the defaults; signing in again for what it last had; Change access
    // (`permissions`) for exactly its list.
    let permissions = misskey::permissions_to_ask(previous_secret.as_ref().map(|secret| secret.permissions.as_slice()),
        permissions.as_deref())?;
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
        let instance = probe(&base)?;
        let asked: Vec<&str> = permissions.iter().map(String::as_str).collect();
        let token = authorize(&instance, &asked, |url| {
            use tauri_plugin_opener::OpenerExt as _;
            opener.opener().open_url(url, None::<&str>).map_err(|error| format!("Could not open the browser: {error}"))
        }, &waiting)?;
        let secret = Secret { base: instance.base.clone(), token, permissions };
        let (connected, active) = checked(secret.clone(), |secret| active(misskey::Client::new(secret, instance)), revoke_in_background)?;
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
                revoke_in_background(secret.clone());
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
                    key: crate::saved::key_for(Some(dir), &secret.base, &connected.username, crate::saved::MISSKEY_MIAUTH),
                    username: connected.username.clone(),
                    server: secret.base.clone(),
                    auth: crate::saved::MISSKEY_MIAUTH.into(),
                    plan: LoginPlan { misskey: Some(secret.base.clone()), ..LoginPlan::default() },
                    forget_failed: false,
                    scopes: None,
                },
                secret: stored,
            }), None),
        },
    };
    let vault = crate::saved::Vault::platform();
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
    let mut connected = settle(finished, secret, previous_secret, revoke_in_background)?;
    connected.errors.extend(cannot_save.map(String::from));
    Ok(connected)
}

/// The token a sign-in replaces: the live connection's, or, when the saved connection did not restore
/// (its server was down, say), the one still in the credential store, which may well be valid.
pub(crate) fn previous_for(live: Option<Secret>, saved_key: Option<&str>, secrets: &dyn crate::saved::Secrets) -> Option<Secret> {
    live.or_else(|| saved_key
        .and_then(|key| secrets.get(key).ok().flatten())
        .and_then(|stored| serde_json::from_str::<Secret>(&stored).ok()))
}

/// Reads the account with a token MiAuth has just issued. The token exists on the server from the
/// moment it was handed out, so if the account cannot be read it is revoked, and only that token.
pub(crate) fn checked<T>(secret: Secret, check: impl FnOnce(Secret) -> Result<T, String>, revoke: impl FnOnce(Secret)) -> Result<T, String> {
    match check(secret.clone()) {
        Ok(done) => Ok(done),
        Err(error) => { revoke(secret); Err(error) }
    }
}

/// Ends the token nothing keeps, once the sign-in is decided: refused (cancelled, signed out, or a
/// re-authorization whose new token could not be saved), the new token goes and the previous one
/// stays; admitted, the previous one goes. MiAuth makes a new token every time, but the check on
/// equal tokens keeps a replay from revoking the token just saved.
pub(crate) fn settle(finished: Result<Connected, String>, new: Secret, previous: Option<Secret>, mut revoke: impl FnMut(Secret)) -> Result<Connected, String> {
    match finished {
        Err(error) => { revoke(new); Err(error) }
        Ok(connected) => {
            if let Some(previous) = previous.filter(|previous| previous.token != new.token) {
                revoke(previous);
            }
            Ok(connected)
        }
    }
}

/// `/api/meta` and `/api/i` of one Misskey API connection, fetched now.
#[tauri::command]
pub async fn misskey_documents(connection_id: u32, state: tauri::State<'_, Connection>) -> Result<serde_json::Value, String> {
    let client = client_of(&state, connection_id)?;
    tauri::async_runtime::spawn_blocking(move || client.documents())
        .await.map_err(|_| "The request did not complete".to_string())?
        .map_err(|error| crate::connection::failure("Misskey", &error))
}

/// The endpoint names this server lists (`/api/endpoints`), each marked when this app calls it.
#[tauri::command]
pub async fn misskey_routes(connection_id: u32, state: tauri::State<'_, Connection>) -> Result<Vec<misskey::Route>, String> {
    let client = client_of(&state, connection_id)?;
    tauri::async_runtime::spawn_blocking(move || client.routes())
        .await.map_err(|_| "The request did not complete".to_string())?
        .map_err(|error| crate::connection::failure("Misskey", &error))
}

/// Runs a reading call of the connection's client off the async runtime.
async fn read<T: Send + 'static>(state: &Connection, connection_id: u32,
    call: impl FnOnce(&misskey::Client) -> Result<T, axismundi_client_core::Error> + Send + 'static) -> Result<T, String> {
    let client = client_of(state, connection_id)?;
    tauri::async_runtime::spawn_blocking(move || call(&client))
        .await.map_err(|_| "The request did not complete".to_string())?
        .map_err(|error| crate::connection::failure("Misskey", &error))
}

/// The home timeline (`notes/timeline`), newest first; `until_id` continues below the last note.
#[tauri::command]
pub async fn misskey_home(connection_id: u32, until_id: Option<String>, state: tauri::State<'_, Connection>) -> Result<Vec<notes::Note>, String> {
    read(&state, connection_id, move |client| notes::home(client, until_id.as_deref())).await
}

/// One note (`notes/show`).
#[tauri::command]
pub async fn misskey_note(connection_id: u32, note_id: String, state: tauri::State<'_, Connection>) -> Result<notes::Note, String> {
    read(&state, connection_id, move |client| notes::show(client, &note_id)).await
}

/// The notes `note_id` answers (`notes/conversation`), the nearest first.
#[tauri::command]
pub async fn misskey_conversation(connection_id: u32, note_id: String, state: tauri::State<'_, Connection>) -> Result<Vec<notes::Note>, String> {
    read(&state, connection_id, move |client| notes::conversation(client, &note_id)).await
}

/// The notes answering `note_id` (`notes/children`): `deep` for a reply below the note in detail, which
/// Misskey web asks fewer of.
#[tauri::command]
pub async fn misskey_children(connection_id: u32, note_id: String, deep: Option<bool>, state: tauri::State<'_, Connection>) -> Result<Vec<notes::Note>, String> {
    let limit = if deep.unwrap_or(false) { notes::SUB_REPLIES } else { notes::REPLIES };
    read(&state, connection_id, move |client| notes::children(client, &note_id, limit)).await
}

/// This server's custom emoji (`emojis`), which local notes name by shortcode.
#[tauri::command]
pub async fn misskey_emojis(connection_id: u32, state: tauri::State<'_, Connection>) -> Result<Vec<notes::CustomEmoji>, String> {
    read(&state, connection_id, notes::emojis).await
}

/// Reacts to a note (`notes/reactions/create`). Refused here, before any request, when the connection's
/// token was not made with `write:reactions`: the person is asked to approve it first.
#[tauri::command]
pub async fn misskey_react(connection_id: u32, note_id: String, reaction: String, state: tauri::State<'_, Connection>) -> Result<(), WriteFailure> {
    write(&state, connection_id, misskey::WRITE_REACTIONS, move |client| notes::react(client, &note_id, &reaction)).await
}

/// Takes this account's reaction off a note (`notes/reactions/delete`), with the same check.
#[tauri::command]
pub async fn misskey_unreact(connection_id: u32, note_id: String, state: tauri::State<'_, Connection>) -> Result<(), WriteFailure> {
    write(&state, connection_id, misskey::WRITE_REACTIONS, move |client| notes::unreact(client, &note_id)).await
}

/// The server's `/api.json`, read as endpoints with their documented permission, login and internal
/// flag. Fetched when Connections asks, not at sign-in: it is about 1.3 MB.
#[tauri::command]
pub async fn misskey_api_document(connection_id: u32, state: tauri::State<'_, Connection>) -> Result<misskey::ApiDocument, String> {
    let client = client_of(&state, connection_id)?;
    tauri::async_runtime::spawn_blocking(move || client.api_document())
        .await.map_err(|_| "The request did not complete".to_string())?
        .map_err(|error| crate::connection::failure("Misskey", &error))
}

async fn write<T: Send + 'static>(state: &Connection, connection_id: u32, permission: &str,
    call: impl FnOnce(&misskey::Client) -> Result<T, axismundi_client_core::Error> + Send + 'static) -> Result<T, WriteFailure> {
    let client = client_of(state, connection_id).map_err(WriteFailure::failed)?;
    if !client.secret().permissions.iter().any(|granted| granted == permission) {
        return Err(WriteFailure::token(permission, format!("This connection did not ask for {permission}.")));
    }
    tauri::async_runtime::spawn_blocking(move || call(&client))
        .await.map_err(|_| WriteFailure::failed("The request did not complete".to_string()))?
        .map_err(|error| WriteFailure::from_error(&error, permission))
}

/// A write that did not happen, by what can answer it: only `token` is about the token's list, and the GUI points
/// to Access for it without promising that approving again helps (the approval page can drop a name its version
/// does not know). A role, a suspension or a rate limit is not a permission question.
#[derive(Debug, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct WriteFailure {
    /// `token`, `role`, `suspended`, `rateLimited` or `failed`.
    kind: &'static str,
    message: String,
    /// The permission the call needs, with `token`.
    #[serde(skip_serializing_if = "Option::is_none")]
    permission: Option<String>,
}

impl WriteFailure {
    fn failed(message: String) -> Self { Self { kind: "failed", message, permission: None } }
    fn token(permission: &str, message: String) -> Self { Self { kind: "token", message, permission: Some(permission.to_owned()) } }
    fn from_error(error: &axismundi_client_core::Error, permission: &str) -> Self {
        use misskey::Refusal;
        let plain = |kind, message: &str| Self { kind, message: message.to_owned(), permission: None };
        match misskey::refusal(error) {
            Some(Refusal::Permission) => Self::token(permission, format!("The current token does not have {permission}.")),
            Some(Refusal::Role) => plain("role", "This account's roles on the server do not allow this."),
            Some(Refusal::Suspended) => plain("suspended", "This account is suspended on the server."),
            Some(Refusal::RateLimited) => plain("rateLimited", "The server is limiting requests. Try again later."),
            None => Self::failed(crate::connection::failure("Misskey", error)),
        }
    }
}

fn client_of(state: &Connection, connection_id: u32) -> Result<Arc<misskey::Client>, String> {
    let guard = state.lock()?;
    guard.connections.get(&connection_id).and_then(|active| active.misskey.clone())
        .ok_or_else(|| "This connection has no Misskey API sign-in".to_string())
}

fn revoke_in_background(secret: Secret) {
    std::thread::spawn(move || {
        let Ok(base) = Url::parse(&secret.base) else { return };
        if let Ok(instance) = misskey::probe(&base) {
            let _ = misskey::Client::new(secret, instance).revoke();
        }
    });
}

/// Revokes the token in a stored secret, in the background, when the secret is a Misskey API one.
/// A Mastodon secret (with an OAuth `client`) or a password does not read as one.
pub(crate) fn revoke_stored(stored: &str) {
    if let Ok(secret) = serde_json::from_str::<Secret>(stored) {
        revoke_in_background(secret);
    }
}

/// Signs a saved Misskey API connection in with its stored token. A revoked or missing token answers
/// "Sign-in required": the person approves in the browser again.
pub(crate) async fn restore(state: &Connection, saved: crate::saved::Saved, dir: std::path::PathBuf) -> Result<Connected, String> {
    let vault = crate::saved::Vault::platform();
    let stored = crate::saved::Secrets::get(&vault, &saved.key)?.ok_or("Sign-in required")?;
    let secret: Secret = serde_json::from_str(&stored).map_err(|_| "Sign-in required")?;
    if Some(secret.base.as_str()) != saved.plan.misskey.as_deref() {
        return Err("Sign-in required".into());
    }
    let epoch = {
        let guard = state.lock()?;
        let login = (secret.base.clone(), saved.username.clone(), crate::saved::MISSKEY_MIAUTH);
        let still_saved = Some((dir.clone(), saved.key.clone()));
        if let Some(active) = guard.connections.values().find(|active| active.login == login) {
            return crate::connection::already_connected(active, still_saved.as_ref());
        }
        guard.epoch
    };
    let (connected, active) = tauri::async_runtime::spawn_blocking(move || {
        let instance = probe(&secret.base)?;
        active(misskey::Client::new(secret, instance))
    })
        .await
        .map_err(|_| "Sign-in did not complete".to_string())?
        .map_err(|error| if error.contains("HTTP 401") || error.contains("HTTP 403") { "Sign-in required".to_string() } else { error })?;
    if connected.username != saved.username {
        return Err("The stored token belongs to another account. Sign in again.".into());
    }
    crate::connection::finish_sign_in(state, epoch, active, connected, None, Some((dir, saved.key)), &vault)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn only_this_sign_ins_session_is_accepted() {
        assert_eq!(session_of("session=abc", "abc"), Some("abc"));
        assert_eq!(session_of("x=1&session=abc", "abc"), Some("abc"));
        assert_eq!(session_of("session=other", "abc"), None);
        assert_eq!(session_of("", "abc"), None);
    }

    #[test]
    fn a_mastodon_secret_does_not_read_as_a_misskey_one() {
        let mastodon = r#"{"client":{"id":"c","secret":null},"token":{"accessToken":"t"},"base":"https://m.test"}"#;
        assert!(serde_json::from_str::<Secret>(mastodon).is_err());
        let misskey = r#"{"base":"https://k.test","token":"t","permissions":["read:account"]}"#;
        assert!(serde_json::from_str::<Secret>(misskey).is_ok());
    }

    /// A fake browser: follows the consent URL's callback to the loopback listener with the session
    /// it was given, as Misskey's page does after the person approves.
    #[test]
    fn the_callback_with_this_session_reaches_the_token_fetch() {
        let instance = Instance { base: "http://127.0.0.1:9".into(), name: None, version: "2026.12.1".into(), miauth: true };
        let cancel = AtomicBool::new(false);
        let result = authorize(&instance, &["read:account"], |url| {
            let url = Url::parse(url).unwrap();
            let query: std::collections::HashMap<_, _> = url.query_pairs().into_owned().collect();
            let session = url.path().rsplit('/').next().unwrap().to_owned();
            let mut callback = Url::parse(&query["callback"]).unwrap();
            std::thread::spawn(move || {
                use std::io::{Read as _, Write as _};
                let stray = std::net::TcpStream::connect(callback.socket_addrs(|| None).unwrap()[0]).unwrap();
                let mut stray = stray;
                let _ = write!(stray, "GET /callback?session=forged HTTP/1.1\r\n\r\n");
                let mut answer = String::new();
                let _ = stray.read_to_string(&mut answer);
                assert!(answer.starts_with("HTTP/1.1 400"));
                callback.query_pairs_mut().append_pair("session", &session);
                let mut real = std::net::TcpStream::connect(callback.socket_addrs(|| None).unwrap()[0]).unwrap();
                let _ = write!(real, "GET {}?{} HTTP/1.1\r\n\r\n", callback.path(), callback.query().unwrap());
            });
            Ok(())
        }, &cancel);
        // Nothing listens on the instance's port: the callback was accepted and the fetch then failed.
        let error = result.unwrap_err();
        assert!(error.starts_with("Misskey"), "{error}");
    }

    /// A mock server that answers every request with 500, as `/api/i` might during an outage: the
    /// account cannot be read, so the token MiAuth just issued is revoked, and nothing else is.
    #[test]
    fn a_token_whose_account_cannot_be_read_is_revoked() {
        let server = TcpListener::bind(("127.0.0.1", 0)).unwrap();
        let base = format!("http://{}", server.local_addr().unwrap());
        std::thread::spawn(move || {
            for stream in server.incoming().take(1) {
                use std::io::{Read as _, Write as _};
                let mut stream = stream.unwrap();
                let mut buffer = [0u8; 4096];
                let _ = stream.read(&mut buffer);
                assert!(String::from_utf8_lossy(&buffer).starts_with("POST /api/i HTTP/1.1"));
                let body = r#"{"error":{"message":"Internal error"}}"#;
                let _ = write!(stream, "HTTP/1.1 500 Internal Server Error\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}", body.len());
            }
        });
        let instance = Instance { base: base.clone(), name: None, version: "2026.12.1".into(), miauth: true };
        let secret = Secret { base, token: "new".into(), permissions: vec!["read:account".into()] };
        let mut revoked = vec![];
        let result = checked(secret, |secret| active(misskey::Client::new(secret, instance)), |secret| revoked.push(secret.token));
        assert!(result.is_err());
        assert_eq!(revoked, ["new"]);

        let mut revoked = vec![];
        let ok = checked(Secret { base: String::new(), token: "fine".into(), permissions: vec![] }, |_| Ok(()), |secret| revoked.push(secret.token));
        assert!(ok.is_ok() && revoked.is_empty(), "a token whose account was read is kept");
    }

    /// What `misskey_react` and `misskey_unreact` reject with, one of each kind, for the GUI's spec.
    #[test]
    fn misskey_write_failures_fixture_matches_the_ipc_contract() {
        use axismundi_client_core::Error;
        let refused = |code: &str| Error::Status { status: 403, body: serde_json::json!({"error": {"code": code}}).to_string() };
        let failures = [
            WriteFailure::token(misskey::WRITE_REACTIONS, format!("This connection did not ask for {}.", misskey::WRITE_REACTIONS)),
            WriteFailure::from_error(&refused("PERMISSION_DENIED"), misskey::WRITE_REACTIONS),
            WriteFailure::from_error(&refused("ROLE_PERMISSION_DENIED"), misskey::WRITE_REACTIONS),
            WriteFailure::from_error(&refused("YOUR_ACCOUNT_SUSPENDED"), misskey::WRITE_REACTIONS),
            WriteFailure::from_error(&Error::Status { status: 429, body: serde_json::json!({"error": {"code": "RATE_LIMIT_EXCEEDED"}}).to_string() }, misskey::WRITE_REACTIONS),
            WriteFailure::from_error(&refused("NO_SUCH_NOTE"), misskey::WRITE_REACTIONS),
        ];
        let kinds: Vec<&str> = failures.iter().map(|f| f.kind).collect();
        assert_eq!(kinds, ["token", "token", "role", "suspended", "rateLimited", "failed"]);
        assert!(failures.iter().all(|f| f.permission.is_some() == (f.kind == "token")));
        let actual = serde_json::to_string_pretty(&failures).unwrap() + "\n";
        let path = std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("../src/app/misskey/misskey-write-failures.fixture.json");
        if std::env::var_os("AXISMUNDI_UPDATE_FIXTURES").is_some() { std::fs::write(&path, &actual).unwrap(); }
        assert_eq!(std::fs::read_to_string(&path).unwrap().replace("\r\n", "\n"), actual);
    }

    /// `misskey_api_document`'s shape, from operations as 2026.12.1 serves them.
    #[test]
    fn misskey_timeline_fixture_matches_the_ipc_contract() {
        let notes: Vec<notes::Note> = serde_json::from_value(notes::tests_support::timeline_sample()).unwrap();
        let actual = serde_json::to_string_pretty(&notes).unwrap() + "\n";
        let path = std::path::Path::new(env!("CARGO_MANIFEST_DIR")).join("../src/app/misskey/misskey-timeline.fixture.json");
        if std::env::var_os("AXISMUNDI_UPDATE_FIXTURES").is_some() { std::fs::write(&path, &actual).unwrap(); }
        assert_eq!(std::fs::read_to_string(&path).unwrap().replace("\r\n", "\n"), actual);
    }

    #[test]
    fn misskey_api_fixture_matches_the_ipc_contract() {
        let actual = serde_json::to_value(misskey::api_document_from(&misskey::api_sample()).unwrap()).unwrap();
        if std::env::var_os("AXISMUNDI_UPDATE_FIXTURES").is_some() {
            std::fs::write(concat!(env!("CARGO_MANIFEST_DIR"), "/../src/app/misskey/misskey-api.fixture.json"),
                serde_json::to_string_pretty(&actual).unwrap() + "\n").unwrap();
            return;
        }
        let fixture: serde_json::Value = serde_json::from_str(include_str!("../../src/app/misskey/misskey-api.fixture.json")).unwrap();
        assert_eq!(fixture, actual);
    }

    /// The shape the GUI reads (`misskey-model.ts`), from `/api/i` as Misskey 2026.12.1 sent it for an
    /// administrator and a user, neither with a role. Policies are a subset of the 39 keys measured.
    #[test]
    fn misskey_fixture_matches_the_ipc_contract() {
        let instance = Instance { base: "https://localhost:18892".into(), name: None, version: "2026.12.1".into(), miauth: true };
        let policies = serde_json::json!({"gtlAvailable": true, "ltlAvailable": true, "canPublicNote": true, "mentionLimit": 20, "canInvite": false, "inviteLimit": 0});
        // The administrator's connection has the defaults; alice's was changed in Access to two permissions.
        let connected = |id: &str, username: &str, admin: bool| {
            let account = serde_json::json!({"id": id, "username": username, "name": null, "avatarUrl": null,
                "isAdmin": admin, "isModerator": admin, "roles": [], "policies": policies});
            let permissions = if admin { misskey::DEFAULT_PERMISSIONS } else { &["read:account", misskey::WRITE_REACTIONS][..] };
            let me = misskey::me_from(&account, &instance, permissions.iter().map(|p| (*p).to_owned()).collect()).unwrap();
            let summary = Summary { instance: instance.clone(), me, verified_against: misskey::VERIFIED_AGAINST };
            serde_json::to_value(Connected::misskey(username.into(), instance.base.clone(), summary, serde_json::json!({"username": username}))).unwrap()
        };
        let actual = serde_json::json!({
            "admin": connected("avgdsjlxe82k0003", "admin", true),
            "alice": connected("avgdsli8e82k0004", "alice", false),
        });
        if std::env::var_os("AXISMUNDI_UPDATE_FIXTURES").is_some() {
            std::fs::write(concat!(env!("CARGO_MANIFEST_DIR"), "/../src/app/misskey/misskey.fixture.json"),
                serde_json::to_string_pretty(&actual).unwrap() + "\n").unwrap();
            return;
        }
        let fixture: serde_json::Value = serde_json::from_str(include_str!("../../src/app/misskey/misskey.fixture.json")).unwrap();
        assert_eq!(fixture, actual);
    }
}
