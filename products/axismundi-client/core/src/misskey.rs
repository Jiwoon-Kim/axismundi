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

/// What a new connection asks for: reading the account, which `i` and the timelines need
/// (`kind: 'read:account'`). Writing (reactions, notes) is asked when that feature is added.
pub const DEFAULT_PERMISSIONS: &[&str] = &["read:account"];

/// The endpoints this app calls, so Connections can mark them in the server's list.
pub const USED_ENDPOINTS: &[&str] = &["meta", "i", "endpoints", "i/revoke-token"];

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

/// The consent page for a new MiAuth session. Misskey sends the browser to `callback` with
/// `?session=` once the person approves; the session id is this sign-in's state.
pub fn authorize(instance: &Instance, permissions: &[&str], callback: &str) -> Result<Authorization, Error> {
    let session = uuid()?;
    let mut url = Url::parse(&format!("{}/miauth/{session}", instance.base)).map_err(|error| Error::Shape(error.to_string()))?;
    url.query_pairs_mut()
        .append_pair("name", CLIENT_NAME)
        .append_pair("callback", callback)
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
    /// The permissions asked when the token was made. MiAuth's page lists them and offers no way to
    /// drop one, so this is what the token carries; `/api/i` does not say.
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
    /// The permissions this connection's token was made with.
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

impl Client {
    pub fn new(secret: Secret, instance: Instance) -> Self {
        Self { agent: agent(), secret, instance }
    }

    pub fn instance(&self) -> &Instance { &self.instance }
    pub fn secret(&self) -> &Secret { &self.secret }

    fn call(&self, path: &str, body: &Value) -> Result<Value, Error> {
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

#[cfg(test)]
mod tests {
    use super::*;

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
    fn the_consent_page_names_the_app_the_callback_and_the_permissions() {
        let auth = authorize(&instance(), &["read:account", "write:reactions"], "http://127.0.0.1:5555/callback").unwrap();
        assert_eq!(auth.url.path(), format!("/miauth/{}", auth.session));
        let query: std::collections::HashMap<_, _> = auth.url.query_pairs().into_owned().collect();
        assert_eq!(query["name"], CLIENT_NAME);
        assert_eq!(query["callback"], "http://127.0.0.1:5555/callback");
        assert_eq!(query["permission"], "read:account,write:reactions");
        assert_eq!(auth.session.len(), 36);
        assert_eq!(&auth.session[14..15], "4", "a version 4 UUID");
        assert_ne!(auth.session, authorize(&instance(), &[], "x").unwrap().session);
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
    fn routes_are_sorted_and_mark_what_this_app_calls() {
        let routes = routes_from(&json!(["notes/create", "i", "meta", "admin/roles/list"])).unwrap();
        assert_eq!(routes.iter().map(|route| route.name.as_str()).collect::<Vec<_>>(), ["admin/roles/list", "i", "meta", "notes/create"]);
        assert_eq!(routes.iter().filter(|route| route.used).map(|route| route.name.as_str()).collect::<Vec<_>>(), ["i", "meta"]);
        assert!(routes_from(&json!({"not": "a list"})).is_err());
    }
}
