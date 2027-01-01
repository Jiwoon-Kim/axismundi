//! Misskey API: Misskey's own RPC-style HTTP API (`POST /api/<endpoint>` with a JSON body). It is not
//! ActivityPub C2S and not the Mastodon API; its entities are plain JSON with server-local ids.
//!
//! Sign-in is MiAuth, Misskey's own flow: the app opens `/miauth/{session}` on the instance, the person
//! approves the listed permissions there, and the app fetches the token with
//! `POST /api/miauth/{session}/check`. Nothing is registered per server. Misskey's OAuth follows
//! IndieAuth, whose `client_id` is an HTTPS page the server fetches; a desktop app has none to offer.
//! See `docs/DESIGN-MISSKEY-CONNECTION.md`.
//!
//! "Misskey API" names the interface found, not the software: forks answer it too, and `/api/meta`
//! says which version answered.

use std::fmt;
use std::time::Duration;

use serde::{Deserialize, Serialize};
use serde_json::{json, Value};
use url::Url;

use crate::Error;

/// The Misskey release this client's requests and readings were checked against.
pub const VERIFIED_AGAINST: &str = "2026.12.1";

/// The name shown on the MiAuth consent page and in the account's list of access tokens. The same as
/// the Mastodon registration's, and the Microsoft Store listing's.
pub const CLIENT_NAME: &str = crate::mastodon::CLIENT_NAME;

/// Adding and removing reactions (`notes/reactions/create` and `delete`).
pub const WRITE_REACTIONS: &str = "write:reactions";

/// Every non-administration permission some endpoint of Misskey 2026.12.1 requires, reads first.
/// Permissions are separate names, but the person approves what they mean to do, as Mastodon's `read`
/// and `write` scopes group them: reading everything an account can, and writing everything it can,
/// features this app does not have yet included, so a new feature does not send them back to the
/// browser. Left out: names no endpoint requires (`read:messaging`/`write:messaging`, marked deprecated
/// in misskey-js consts.ts; `read:user-groups`/`write:user-groups`; `read:reactions`), and
/// `read:admin:*`/`write:admin:*`, which an ordinary account cannot use.
pub const READ_PERMISSIONS: &[&str] = &["read:account", "read:blocks", "read:channels", "read:chat", "read:clip-favorite",
    "read:drive", "read:favorites", "read:federation", "read:flash", "read:flash-likes", "read:following", "read:gallery",
    "read:gallery-likes", "read:invite-codes", "read:mutes", "read:notifications", "read:page-likes", "read:pages"];
pub const WRITE_PERMISSIONS: &[&str] = &["write:account", "write:blocks", "write:channels", "write:chat", "write:clip-favorite",
    "write:drive", "write:favorites", "write:flash", "write:flash-likes", "write:following", "write:gallery",
    "write:gallery-likes", "write:invite-codes", "write:mutes", "write:notes", "write:notifications", "write:page-likes",
    "write:pages", WRITE_REACTIONS, "write:report-abuse", "write:votes"];

/// What a new connection asks for: every read and every write ([`READ_PERMISSIONS`], [`WRITE_PERMISSIONS`]).
pub const DEFAULT_PERMISSIONS: &[&str] = &[
    "read:account", "read:blocks", "read:channels", "read:chat", "read:clip-favorite", "read:drive", "read:favorites",
    "read:federation", "read:flash", "read:flash-likes", "read:following", "read:gallery", "read:gallery-likes",
    "read:invite-codes", "read:mutes", "read:notifications", "read:page-likes", "read:pages",
    "write:account", "write:blocks", "write:channels", "write:chat", "write:clip-favorite", "write:drive", "write:favorites",
    "write:flash", "write:flash-likes", "write:following", "write:gallery", "write:gallery-likes", "write:invite-codes",
    "write:mutes", "write:notes", "write:notifications", "write:page-likes", "write:pages", WRITE_REACTIONS,
    "write:report-abuse", "write:votes"];

/// Administration, in misskey-js consts.ts's order: every `read:admin:*`/`write:admin:*` the MiAuth consent
/// page can grant. Never a default: Access offers it to an administrator or moderator, one by one.
/// **NON-STANDARD (Misskey's)**: 2026.12.1's endpoints also require four the consent page drops because
/// misskey-js does not list them (`read:admin:system-webhook`, `write:admin:system-webhook`,
/// `read:admin:abuse-report:notification-recipient`, `write:…`); no MiAuth token can carry them.
pub const ADMIN_PERMISSIONS: &[&str] = &[
    "read:admin:abuse-user-reports", "write:admin:delete-account", "write:admin:delete-all-files-of-a-user",
    "read:admin:index-stats", "read:admin:table-stats", "read:admin:user-ips", "read:admin:meta",
    "write:admin:reset-password", "write:admin:resolve-abuse-user-report", "write:admin:send-email",
    "read:admin:server-info", "read:admin:show-moderation-log", "read:admin:show-user", "write:admin:suspend-user",
    "write:admin:unset-mfa", "write:admin:unset-user-avatar", "write:admin:unset-user-banner",
    "write:admin:unsuspend-user", "write:admin:meta", "write:admin:user-note", "write:admin:roles",
    "read:admin:roles", "write:admin:relays", "read:admin:relays", "write:admin:invite-codes",
    "read:admin:invite-codes", "write:admin:announcements", "read:admin:announcements",
    "write:admin:avatar-decorations", "read:admin:avatar-decorations", "write:admin:federation",
    "write:admin:account", "read:admin:account", "write:admin:emoji", "read:admin:emoji", "write:admin:queue",
    "read:admin:queue", "write:admin:promo", "write:admin:drive", "read:admin:drive", "write:admin:ad",
    "read:admin:ad",
];

/// The one permission every connection keeps: `i`, which restoring and the timelines' `kind` need.
pub const REQUIRED_PERMISSION: &str = "read:account";

/// A permission this app may ask for. A sign-in never asks for anything else.
pub fn is_askable(permission: &str) -> bool {
    DEFAULT_PERMISSIONS.contains(&permission) || ADMIN_PERMISSIONS.contains(&permission)
}

/// What a sign-in asks for. `chosen` (Access's Change access): that list, exactly, so a permission can be
/// dropped as well as added. Otherwise a new connection asks for the defaults and signing in again for
/// what the connection last had: a list changed in Access is not put back to the defaults. Always with
/// [`REQUIRED_PERMISSION`], never with a name this app does not ask for (refused, not dropped), in
/// DEFAULT_PERMISSIONS then ADMIN_PERMISSIONS order, so the same approval reads the same.
///
/// There is no read-only choice: the limit would be the token's, not the account's, and one more
/// approval lifts it. What Access leaves out is the person's own choice, and kept.
pub fn permissions_to_ask(previous: Option<&[String]>, chosen: Option<&[String]>) -> Result<Vec<String>, String> {
    if let Some(unknown) = chosen.into_iter().flatten().find(|p| !is_askable(p)) {
        return Err(format!("This app does not ask for {unknown}."));
    }
    let list: Option<&[String]> = chosen.or(previous);
    let wanted = |p: &str| p == REQUIRED_PERMISSION || match list {
        Some(list) => list.iter().any(|q| q == p),
        None => DEFAULT_PERMISSIONS.contains(&p),
    };
    Ok(DEFAULT_PERMISSIONS.iter().chain(ADMIN_PERMISSIONS).filter(|p| wanted(p)).map(|p| (*p).to_owned()).collect())
}

/// The endpoints this app calls, so Connections can mark them in the server's list.
pub const USED_ENDPOINTS: &[&str] = &["meta", "i", "endpoints", "i/revoke-token", "notes/timeline", "notes/show", "notes/conversation", "notes/children", "emojis", "notes/reactions/create", "notes/reactions/delete"];

/// What discovery found at `/api/meta`.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Instance {
    /// The origin, with no trailing slash.
    pub base: String,
    /// The instance name, when the administrator set one.
    pub name: Option<String>,
    pub version: String,
    /// `features.miauth`: whether this server offers MiAuth sign-in.
    pub miauth: bool,
}

fn agent() -> ureq::Agent {
    ureq::Agent::config_builder()
        .http_status_as_error(false)
        .tls_config(crate::http::platform_tls())
        .max_redirects(0)
        .timeout_global(Some(Duration::from_secs(30)))
        .user_agent("axismundi-client/0.1")
        .build()
        .into()
}

/// `POST {base}/api/{path}` with a JSON body, as every Misskey endpoint takes. The token goes in the
/// `Authorization` header (the OpenAPI document's `bearerAuth`), not in the body's `i`.
fn post(agent: &ureq::Agent, base: &str, path: &str, body: &Value, bearer: Option<&str>) -> Result<Value, Error> {
    let url = format!("{base}/api/{path}");
    let mut request = agent.post(&url).header("Accept", "application/json");
    if let Some(token) = bearer {
        request = request.header("Authorization", &format!("Bearer {token}"));
    }
    let response = request.header("Content-Type", "application/json").send(body.to_string())
        .map_err(|error| Error::Transport(error.to_string()))?;
    let text = crate::http::Client::read(response)?;
    if text.is_empty() {
        return Ok(Value::Null); // 204 from endpoints without a response body
    }
    serde_json::from_str(&text).map_err(|error| Error::Shape(error.to_string()))
}

fn get(agent: &ureq::Agent, url: &str) -> Result<Value, Error> {
    let response = agent.get(url).header("Accept", "application/json").call().map_err(|error| Error::Transport(error.to_string()))?;
    let text = crate::http::Client::read(response)?;
    serde_json::from_str(&text).map_err(|error| Error::Shape(error.to_string()))
}

fn origin(base: &Url) -> String {
    base.origin().ascii_serialization()
}

/// Reads `/api/meta` at `base` (an origin), which is public. A response without a version string is
/// not the Misskey API.
pub fn probe(base: &Url) -> Result<Instance, Error> {
    let meta = post(&agent(), &origin(base), "meta", &json!({}), None)?;
    instance_from(base, &meta)
}

fn instance_from(base: &Url, meta: &Value) -> Result<Instance, Error> {
    let version = meta.get("version").and_then(Value::as_str)
        .ok_or_else(|| Error::Shape("/api/meta has no version".into()))?;
    Ok(Instance {
        base: origin(base),
        name: meta.get("name").and_then(Value::as_str).filter(|name| !name.is_empty()).map(str::to_owned),
        version: version.to_owned(),
        miauth: meta.pointer("/features/miauth").and_then(Value::as_bool).unwrap_or(false),
    })
}

/// One MiAuth sign-in: the session id the app made up, and the page to open.
#[derive(Clone, Debug)]
pub struct Authorization {
    pub session: String,
    pub url: Url,
}

/// The consent page for a new MiAuth session; the session id is this sign-in's state. There is no
/// `callback` (MiAuth's is optional): the app asks [`check`] until the person approves. A loopback
/// callback in the page's address made misskey.io's front end refuse the page's own scripts and
/// styles (their requests carry it as Referer), so the page never loaded.
pub fn authorize(instance: &Instance, permissions: &[&str]) -> Result<Authorization, Error> {
    let session = uuid()?;
    let mut url = Url::parse(&format!("{}/miauth/{session}", instance.base)).map_err(|error| Error::Shape(error.to_string()))?;
    url.query_pairs_mut()
        .append_pair("name", CLIENT_NAME)
        .append_pair("permission", &permissions.join(","));
    Ok(Authorization { session, url })
}

/// A random version 4 UUID, as the MiAuth guide asks for the session id.
fn uuid() -> Result<String, Error> {
    use ring::rand::SecureRandom as _;
    let mut bytes = [0u8; 16];
    ring::rand::SystemRandom::new().fill(&mut bytes).map_err(|_| Error::Transport("no secure random source".into()))?;
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    let hex: String = bytes.iter().map(|byte| format!("{byte:02x}")).collect();
    Ok(format!("{}-{}-{}-{}-{}", &hex[0..8], &hex[8..12], &hex[12..16], &hex[16..20], &hex[20..32]))
}

/// Fetches the session's token (`POST /api/miauth/{session}/check`). The server hands it out once:
/// `ok: false` means not approved yet, already fetched, or no such session.
pub fn check(instance: &Instance, session: &str) -> Result<Option<String>, Error> {
    let answer = post(&agent(), &instance.base, &format!("miauth/{session}/check"), &json!({}), None)?;
    if answer.get("ok").and_then(Value::as_bool) != Some(true) {
        return Ok(None);
    }
    answer.get("token").and_then(Value::as_str).map(|token| Some(token.to_owned()))
        .ok_or_else(|| Error::Shape("MiAuth check has no token".into()))
}

/// What is kept in the OS credential store: the origin and the access token.
#[derive(Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Secret {
    pub base: String,
    pub token: String,
    /// The permissions asked when the token was made. MiAuth's page offers no way to drop one, but it
    /// keeps only the names its own Misskey version knows (`miauth.vue`), and neither `/api/i` nor
    /// anything a third-party token may call (`i/apps` is `secure`) reports the token's list: so this is
    /// what was asked, which on the version checked against is what the token carries.
    #[serde(default)]
    pub permissions: Vec<String>,
}

impl fmt::Debug for Secret {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Secret").field("base", &self.base).finish_non_exhaustive()
    }
}

/// The signed-in account, from `/api/i`. `is_admin` and `is_moderator` are flags on the account;
/// `roles` are the roles assigned to it; `policies` is what applies to it after the base policy and
/// its roles are combined. They are separate facts: an administrator with no role has the base
/// policies.
#[derive(Clone, Debug, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Me {
    pub id: String,
    pub username: String,
    /// `@username@host`, with the instance's host.
    pub handle: String,
    pub name: Option<String>,
    pub avatar_url: Option<String>,
    pub is_admin: bool,
    pub is_moderator: bool,
    pub roles: Vec<Role>,
    pub policies: Value,
    /// The permissions asked when this connection's token was made (see `Secret::permissions`).
    pub permissions: Vec<String>,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Role {
    pub id: String,
    pub name: String,
    pub color: Option<String>,
    pub is_administrator: bool,
    pub is_moderator: bool,
}

pub fn me_from(account: &Value, instance: &Instance, permissions: Vec<String>) -> Result<Me, Error> {
    let text = |key: &str| account.get(key).and_then(Value::as_str).map(str::to_owned);
    let id = text("id").ok_or_else(|| Error::Shape("/api/i has no id".into()))?;
    let username = text("username").ok_or_else(|| Error::Shape("/api/i has no username".into()))?;
    let host = Url::parse(&instance.base).ok().and_then(|url| url.host_str().map(str::to_owned)).unwrap_or_default();
    let port = Url::parse(&instance.base).ok().and_then(|url| url.port()).map(|port| format!(":{port}")).unwrap_or_default();
    let roles = account.get("roles").and_then(Value::as_array).map(|roles| roles.iter().filter_map(|role| Some(Role {
        id: role.get("id")?.as_str()?.to_owned(),
        name: role.get("name")?.as_str()?.to_owned(),
        color: role.get("color").and_then(Value::as_str).map(str::to_owned),
        is_administrator: role.get("isAdministrator").and_then(Value::as_bool).unwrap_or(false),
        is_moderator: role.get("isModerator").and_then(Value::as_bool).unwrap_or(false),
    })).collect()).unwrap_or_default();
    Ok(Me {
        handle: format!("@{username}@{host}{port}"),
        id,
        username,
        name: text("name"),
        avatar_url: text("avatarUrl"),
        is_admin: account.get("isAdmin").and_then(Value::as_bool).unwrap_or(false),
        is_moderator: account.get("isModerator").and_then(Value::as_bool).unwrap_or(false),
        roles,
        policies: account.get("policies").cloned().unwrap_or(Value::Null),
        permissions,
    })
}

/// A signed-in Misskey API client. Every request stays on the instance's origin.
pub struct Client {
    agent: ureq::Agent,
    secret: Secret,
    instance: Instance,
}

impl fmt::Debug for Client {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("misskey::Client").field("base", &self.secret.base).finish_non_exhaustive()
    }
}

/// The server's endpoint list beside this app's use of it. `callable` is only what this app has
/// seen: an endpoint it called with this token and that answered. Everything else is unknown: being
/// listed, or the account being an administrator, does not mean the token may call it.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Route {
    pub name: String,
    pub used: bool,
}

/// One endpoint as the server's OpenAPI document (`/api.json`) describes it. These are what the server
/// documents, not what this token may do: role requirements (administrator, moderator, a role policy)
/// are checked on the server and are not in the document.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ApiEndpoint {
    pub name: String,
    /// The permission (`kind`) the endpoint requires of an app token, when it documents one.
    pub permission: Option<String>,
    /// Whether it requires a signed-in caller (the operation lists `bearerAuth` security).
    pub credential: bool,
    /// "Internal Endpoint": for Misskey's own web client session only.
    pub internal: bool,
}

/// `/api.json`: the server's version and its endpoints, sorted by name.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ApiDocument {
    pub version: Option<String>,
    pub endpoints: Vec<ApiEndpoint>,
}

/// NON-STANDARD: OpenAPI has no field for a per-operation permission, and Misskey states it only in
/// the generated description text (`**Permission**: *read:account*`, and `**Internal Endpoint**`),
/// written by `server/api/openapi/gen-spec.ts`. That text is read here as the server's statement;
/// an operation whose text does not match is shown with no permission rather than guessed.
pub fn api_document_from(document: &Value) -> Result<ApiDocument, Error> {
    let paths = document.get("paths").and_then(Value::as_object)
        .ok_or_else(|| Error::Shape("/api.json has no paths".into()))?;
    let mut endpoints: Vec<ApiEndpoint> = paths.iter().filter_map(|(path, operations)| {
        // Every endpoint takes POST; some also allow GET with the same meta.
        let operation = operations.get("post").or_else(|| operations.get("get"))?;
        let description = operation.get("description").and_then(Value::as_str).unwrap_or_default();
        let permission = description.split("**Permission**: *").nth(1)
            .and_then(|rest| rest.split('*').next()).filter(|kind| !kind.is_empty()).map(str::to_owned);
        Some(ApiEndpoint {
            name: path.trim_start_matches('/').to_owned(),
            permission,
            credential: operation.get("security").and_then(Value::as_array).is_some_and(|security| !security.is_empty()),
            internal: description.contains("**Internal Endpoint**"),
        })
    }).collect();
    endpoints.sort_by(|a, b| a.name.cmp(&b.name));
    Ok(ApiDocument { version: document.pointer("/info/version").and_then(Value::as_str).map(str::to_owned), endpoints })
}

impl Client {
    pub fn new(secret: Secret, instance: Instance) -> Self {
        Self { agent: agent(), secret, instance }
    }

    pub fn instance(&self) -> &Instance { &self.instance }
    pub fn secret(&self) -> &Secret { &self.secret }

    pub(crate) fn call(&self, path: &str, body: &Value) -> Result<Value, Error> {
        post(&self.agent, &self.secret.base, path, body, Some(&self.secret.token))
    }

    /// The account the token belongs to, and `/api/i` as the server sent it.
    pub fn me(&self) -> Result<(Me, Value), Error> {
        let document = self.call("i", &json!({}))?;
        let me = me_from(&document, &self.instance, self.secret.permissions.clone())?;
        Ok((me, document))
    }

    /// `/api/meta` and `/api/i`, fetched now, for Connections.
    pub fn documents(&self) -> Result<Value, Error> {
        let meta = post(&self.agent, &self.secret.base, "meta", &json!({}), None)?;
        let me = self.call("i", &json!({}))?;
        Ok(json!({"meta": meta, "i": me}))
    }

    /// `/api/endpoints`: the endpoint names this server has, each marked when this app calls it.
    pub fn routes(&self) -> Result<Vec<Route>, Error> {
        let names = post(&self.agent, &self.secret.base, "endpoints", &json!({}), None)?;
        routes_from(&names)
    }

    /// `/api.json`, the server's OpenAPI document (public, about 1.3 MB on 2026.12.1), read as endpoints.
    pub fn api_document(&self) -> Result<ApiDocument, Error> {
        api_document_from(&get(&self.agent, &format!("{}/api.json", self.secret.base))?)
    }

    /// Ends this token on the server (`i/revoke-token` with the token itself).
    pub fn revoke(&self) -> Result<(), Error> {
        self.call("i/revoke-token", &json!({"token": self.secret.token})).map(|_| ())
    }
}

fn routes_from(names: &Value) -> Result<Vec<Route>, Error> {
    let names = names.as_array().ok_or_else(|| Error::Shape("/api/endpoints is not a list".into()))?;
    let mut routes: Vec<Route> = names.iter().filter_map(Value::as_str)
        .map(|name| Route { name: name.to_owned(), used: USED_ENDPOINTS.contains(&name) })
        .collect();
    routes.sort_by(|a, b| a.name.cmp(&b.name));
    Ok(routes)
}

/// Operations as Misskey 2026.12.1's `/api.json` serves them (descriptions verbatim), for tests here
/// and the Tauri side's IPC fixture.
#[doc(hidden)]
pub fn api_sample() -> Value {
    tests_support::api_sample()
}

#[doc(hidden)]
mod tests_support {
    use serde_json::{json, Value};
    pub fn api_sample() -> Value {
        let op = |description: &str, secure: bool| {
            let mut operation = json!({"description": description});
            if secure { operation["security"] = json!([{"bearerAuth": []}]); }
            operation
        };
        json!({"openapi": "3.1.0", "info": {"version": "2026.12.1"}, "paths": {
            "/notes/create": {"post": op("No description provided.\n\n**Credential required**: *Yes* / **Permission**: *write:notes*", true)},
            "/i": {"post": op("No description provided.\n\n**Credential required**: *Yes* / **Permission**: *read:account*", true)},
            "/notes/show": {"post": op("No description provided.\n\n**Credential required**: *No*", false)},
            "/clips/show": {"post": op("No description provided.\n\n**Credential required**: *No* / **Permission**: *read:account*", false)},
            "/auth/accept": {"post": op("No description provided.\n\n**Internal Endpoint**: This endpoint is an API for the misskey mainframe and is not intended for use by third parties.\n**Credential required**: *Yes*", true)},
            "/export-custom-emojis": {"post": op("No description provided.\n\n**Credential required**: *Yes*", true)},
            "/admin/roles/list": {"post": op("No description provided.\n\n**Credential required**: *Yes* / **Permission**: *read:admin:roles*", true)},
            "/charts/notes": {"get": op("No description provided.\n\n**Credential required**: *No*", false),
                              "post": op("No description provided.\n\n**Credential required**: *No*", false)},
        }})
    }
}

/// Why the server refused a call, from the `error.code` Misskey sends (`ApiCallService.ts`). Each asks for a
/// different answer: only `Permission` is about the token's list, and even then approving the same list again
/// need not help (the approval page drops names its version does not know).
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Refusal {
    /// `PERMISSION_DENIED`: the token does not hold the endpoint's `kind`.
    Permission,
    /// `ROLE_PERMISSION_DENIED`: the account's roles do not allow it; no approval changes that.
    Role,
    /// `YOUR_ACCOUNT_SUSPENDED`.
    Suspended,
    /// `RATE_LIMIT_EXCEEDED`.
    RateLimited,
}

/// The refusal in a failed call's body, when the server said which.
pub fn refusal(error: &Error) -> Option<Refusal> {
    let Error::Status { body, .. } = error else { return None };
    let code = serde_json::from_str::<Value>(body).ok()?.pointer("/error/code")?.as_str()?.to_owned();
    match code.as_str() {
        "PERMISSION_DENIED" => Some(Refusal::Permission),
        "ROLE_PERMISSION_DENIED" => Some(Refusal::Role),
        "YOUR_ACCOUNT_SUSPENDED" => Some(Refusal::Suspended),
        "RATE_LIMIT_EXCEEDED" => Some(Refusal::RateLimited),
        _ => None,
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_refusal_is_read_from_the_error_code_misskey_sends() {
        let status = |code: &str| Error::Status { status: 403,
            body: json!({"error": {"message": "…", "code": code, "id": "x", "kind": "permission"}}).to_string() };
        assert_eq!(refusal(&status("PERMISSION_DENIED")), Some(Refusal::Permission));
        assert_eq!(refusal(&status("ROLE_PERMISSION_DENIED")), Some(Refusal::Role));
        assert_eq!(refusal(&status("YOUR_ACCOUNT_SUSPENDED")), Some(Refusal::Suspended));
        assert_eq!(refusal(&status("RATE_LIMIT_EXCEEDED")), Some(Refusal::RateLimited));
        assert_eq!(refusal(&status("NO_SUCH_NOTE")), None);
        assert_eq!(refusal(&Error::Status { status: 502, body: "<html>".into() }), None);
        assert_eq!(refusal(&Error::Transport("down".into())), None);
    }

    fn instance() -> Instance {
        Instance { base: "https://localhost:18892".into(), name: None, version: "2026.12.1".into(), miauth: true }
    }

    #[test]
    fn meta_without_a_version_is_not_the_misskey_api() {
        let base = Url::parse("https://misskey.test/").unwrap();
        assert!(instance_from(&base, &json!({"title": "x"})).is_err());
        let found = instance_from(&base, &json!({"version": "2026.12.1", "name": "", "features": {"miauth": true}})).unwrap();
        assert_eq!(found, Instance { base: "https://misskey.test".into(), name: None, version: "2026.12.1".into(), miauth: true });
    }

    #[test]
    fn a_sign_in_asks_for_the_defaults_then_keeps_what_access_chose() {
        let strings = |list: &[&str]| list.iter().map(|p| (*p).to_owned()).collect::<Vec<_>>();
        let all = strings(DEFAULT_PERMISSIONS);
        assert_eq!(permissions_to_ask(None, None).unwrap(), all, "a new connection: every read and write");
        let chosen = strings(&["write:reactions", "read:admin:drive", "read:account"]);
        let ordered = strings(&["read:account", "write:reactions", "read:admin:drive"]);
        assert_eq!(permissions_to_ask(Some(&all), Some(&chosen)).unwrap(), ordered, "Access: exactly the list, in order");
        assert_eq!(permissions_to_ask(Some(&ordered), None).unwrap(), ordered, "signing in again keeps it, not the defaults");
        assert_eq!(permissions_to_ask(Some(&all), Some(&strings(&["write:notes"]))).unwrap(), strings(&["read:account", "write:notes"]),
            "read:account is always kept");
        assert_eq!(permissions_to_ask(Some(&strings(&["write:messaging", "read:account"])), None).unwrap(), strings(&["read:account"]),
            "a stored permission this app no longer asks for is not carried over");
        assert!(permissions_to_ask(None, Some(&strings(&["read:admin:system-webhook"]))).is_err(), "nor asked for when chosen");
    }

    #[test]
    fn administration_is_misskey_js_list_and_never_a_default() {
        assert_eq!(ADMIN_PERMISSIONS.len(), 42, "misskey-js 2026.12.1 consts.ts");
        assert!(ADMIN_PERMISSIONS.iter().all(|p| p.contains(":admin:") && !DEFAULT_PERMISSIONS.contains(p)));
        assert!(!ADMIN_PERMISSIONS.contains(&"read:admin:system-webhook"));
        // Access shows each group as Read beside Write by prefix: every name must fall in one column.
        let reads = ADMIN_PERMISSIONS.iter().filter(|p| p.starts_with("read:")).count();
        let writes = ADMIN_PERMISSIONS.iter().filter(|p| p.starts_with("write:")).count();
        assert_eq!(reads + writes, ADMIN_PERMISSIONS.len());
        assert!(READ_PERMISSIONS.iter().all(|p| p.starts_with("read:")) && WRITE_PERMISSIONS.iter().all(|p| p.starts_with("write:")));
    }

    /// The defaults are the reads then the writes, each once, none deprecated or for administration.
    #[test]
    fn the_defaults_are_every_read_and_write_an_account_can_use() {
        let joined: Vec<&str> = READ_PERMISSIONS.iter().chain(WRITE_PERMISSIONS).copied().collect();
        assert_eq!(DEFAULT_PERMISSIONS, joined.as_slice());
        assert_eq!((READ_PERMISSIONS.len(), WRITE_PERMISSIONS.len()), (18, 21), "measured on 2026.12.1's /api.json");
        let mut unique = joined.clone();
        unique.sort();
        unique.dedup();
        assert_eq!(unique.len(), joined.len());
        for p in joined {
            assert!(!p.contains(":admin") && !p.ends_with(":messaging") && !p.ends_with(":user-groups") && p != "read:reactions", "{p}");
        }
    }

    #[test]
    fn the_consent_page_names_the_app_and_the_permissions_and_no_callback() {
        let auth = authorize(&instance(), &["read:account", "write:reactions"]).unwrap();
        assert_eq!(auth.url.path(), format!("/miauth/{}", auth.session));
        let query: std::collections::HashMap<_, _> = auth.url.query_pairs().into_owned().collect();
        assert_eq!(query["name"], CLIENT_NAME);
        assert!(!query.contains_key("callback"), "a loopback callback gets the page refused on misskey.io");
        assert_eq!(query["permission"], "read:account,write:reactions");
        assert_eq!(auth.session.len(), 36);
        assert_eq!(&auth.session[14..15], "4", "a version 4 UUID");
        assert_ne!(auth.session, authorize(&instance(), &[]).unwrap().session);
    }

    #[test]
    fn the_account_keeps_flags_roles_and_policies_apart() {
        let account = json!({"id": "a1", "username": "admin", "name": null, "isAdmin": true, "isModerator": true,
            "roles": [], "policies": {"canPublicNote": true}});
        let me = me_from(&account, &instance(), vec!["read:account".into()]).unwrap();
        assert_eq!(me.handle, "@admin@localhost:18892");
        assert!(me.is_admin && me.roles.is_empty(), "an administrator with no role");
        assert_eq!(me.policies, json!({"canPublicNote": true}));
        assert_eq!(me.permissions, vec!["read:account"]);
    }

    #[test]
    fn the_api_document_reads_permission_login_and_internal_apart() {
        let document = api_document_from(&api_sample()).unwrap();
        assert_eq!(document.version.as_deref(), Some("2026.12.1"));
        let find = |name: &str| document.endpoints.iter().find(|e| e.name == name).unwrap().clone();
        assert_eq!(find("notes/create"), ApiEndpoint { name: "notes/create".into(), permission: Some("write:notes".into()), credential: true, internal: false });
        assert_eq!(find("notes/show").permission, None);
        assert!(!find("notes/show").credential);
        assert_eq!(find("clips/show").permission.as_deref(), Some("read:account"), "a permission without login");
        assert!(find("auth/accept").internal && find("auth/accept").credential && find("auth/accept").permission.is_none());
        assert!(find("export-custom-emojis").credential && find("export-custom-emojis").permission.is_none());
        assert_eq!(document.endpoints.first().unwrap().name, "admin/roles/list", "sorted");
        assert!(api_document_from(&json!({})).is_err());
    }

    /// Reads a saved `/api.json` (`AXISMUNDI_MISSKEY_API_JSON=<path>`), to check the reading against a
    /// whole real document. Measured on 2026.12.1: 437 endpoints, 298 with a permission, 51 internal.
    #[test]
    #[ignore = "needs a saved /api.json"]
    fn a_saved_api_document_reads_whole() {
        let path = std::env::var("AXISMUNDI_MISSKEY_API_JSON").expect("AXISMUNDI_MISSKEY_API_JSON");
        let document = api_document_from(&serde_json::from_str(&std::fs::read_to_string(path).unwrap()).unwrap()).unwrap();
        let count = |f: fn(&ApiEndpoint) -> bool| document.endpoints.iter().filter(|e| f(e)).count();
        println!("endpoints {} permission {} internal {} login-no-permission {} open {}", document.endpoints.len(),
            count(|e| e.permission.is_some()), count(|e| e.internal),
            count(|e| e.credential && e.permission.is_none()), count(|e| !e.credential && e.permission.is_none()));
    }

    #[test]
    fn routes_are_sorted_and_mark_what_this_app_calls() {
        let routes = routes_from(&json!(["notes/create", "i", "meta", "admin/roles/list"])).unwrap();
        assert_eq!(routes.iter().map(|route| route.name.as_str()).collect::<Vec<_>>(), ["admin/roles/list", "i", "meta", "notes/create"]);
        assert_eq!(routes.iter().filter(|route| route.used).map(|route| route.name.as_str()).collect::<Vec<_>>(), ["i", "meta"]);
        assert!(routes_from(&json!({"not": "a list"})).is_err());
    }
}
