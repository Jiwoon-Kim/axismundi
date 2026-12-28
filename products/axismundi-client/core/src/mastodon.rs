//! Mastodon API: the client interface Mastodon defines and other servers also implement (forks,
//! and some ActivityPub servers and WordPress plugins). It is not ActivityPub C2S: it serves its
//! own JSON entities with server-local ids, over OAuth 2.0 Bearer tokens.
//!
//! "Mastodon API" names the interface found, not the software: `/api/v2/instance` says which
//! server and version answered. The route catalogue and the version this client was checked
//! against are separate facts (see `docs/DESIGN-MASTODON-CONNECTION.md`).

use std::fmt;
use std::time::Duration;

use serde::{Deserialize, Serialize};
use serde_json::Value;
use url::Url;

use crate::oauth::{ClientId, Endpoints, Token};
use crate::Error;

/// The version of Mastodon this client's requests and readings were checked against.
pub const VERIFIED_AGAINST: &str = "5.0.4";

/// The oldest Mastodon release this client supports. Older servers can still sign in when they
/// offer what sign-in needs (OAuth metadata came in 4.3.0), but nothing is promised for them: Mastodon
/// is a compatible client target here, not the reference ActivityPub behaviour.
pub const MINIMUM_SUPPORTED: &str = "5.0.4";

/// Scopes the app registers for. A sign-in may ask for any subset, so adding management later
/// re-authorizes the same client instead of registering again.
pub const REGISTERED_SCOPES: &str = "read admin:read";

/// What a new connection asks for: reading only.
pub const DEFAULT_SCOPES: &str = "read";

/// What "add management access" asks for later. A server grants `admin:read` to any account and
/// refuses admin reads (403) to one whose role lacks the permission, so the role and the server's
/// answers decide what management shows, not this scope alone.
pub const ADMIN_SCOPES: &str = "read admin:read";

/// The client name the server shows on its consent page and in Authorized applications.
pub const CLIENT_NAME: &str = "Axismundi";

/// What discovery found at `/api/v2/instance` and the OAuth metadata.
#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Instance {
    /// The origin the person entered, which every request and token stays on.
    pub base: String,
    pub domain: String,
    pub title: String,
    pub version: String,
    /// `api_versions.mastodon`, the API compatibility level (absent before Mastodon 4.3).
    pub api_version: Option<u64>,
    pub endpoints: Endpoints,
}

/// `role.permissions` bit names, from Mastodon 5.0.4 `app/models/user_role.rb` `FLAGS`.
pub const PERMISSIONS: [&str; 23] = [
    "administrator",
    "view_devops",
    "view_audit_log",
    "view_dashboard",
    "manage_reports",
    "manage_federation",
    "manage_settings",
    "manage_blocks",
    "manage_taxonomies",
    "manage_appeals",
    "manage_users",
    "manage_invites",
    "manage_rules",
    "manage_announcements",
    "manage_custom_emojis",
    "manage_webhooks",
    "invite_users",
    "manage_roles",
    "manage_user_access",
    "delete_user_data",
    "view_feeds",
    "invite_bypass_approval",
    "manage_email_subscriptions",
];

/// The names of the bits set in a `role.permissions` string. Unknown bits are kept as `bit N`
/// rather than dropped, so a newer server's permission is not silently lost.
pub fn permission_names(bits: &str) -> Vec<String> {
    let Ok(bits) = bits.parse::<u64>() else { return Vec::new() };
    (0..64).filter(|bit| bits & (1 << bit) != 0)
        .map(|bit| PERMISSIONS.get(bit).map_or_else(|| format!("bit {bit}"), |name| (*name).to_owned()))
        .collect()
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

fn get_json(agent: &ureq::Agent, url: &str, bearer: Option<&str>) -> Result<Value, Error> {
    let mut request = agent.get(url).header("Accept", "application/json");
    if let Some(token) = bearer {
        request = request.header("Authorization", &format!("Bearer {token}"));
    }
    let response = request.call().map_err(|error| Error::Transport(error.to_string()))?;
    let body = crate::http::Client::read(response)?;
    serde_json::from_str(&body).map_err(|error| Error::Shape(error.to_string()))
}

/// Reads `/api/v2/instance` and the OAuth metadata at `base` (an origin). Both are public.
pub fn probe(base: &Url) -> Result<Instance, Error> {
    let agent = agent();
    let instance = get_json(&agent, base.join("/api/v2/instance").expect("origin URL").as_str(), None)?;
    let version = instance.get("version").and_then(Value::as_str)
        .ok_or_else(|| Error::Shape("/api/v2/instance has no version".into()))?;
    let metadata = get_json(&agent, base.join("/.well-known/oauth-authorization-server").expect("origin URL").as_str(), None)?;
    Ok(Instance {
        base: base.origin().ascii_serialization(),
        domain: instance.get("domain").and_then(Value::as_str).unwrap_or_default().into(),
        title: instance.get("title").and_then(Value::as_str).unwrap_or_default().into(),
        version: version.into(),
        api_version: instance.pointer("/api_versions/mastodon").and_then(Value::as_u64),
        endpoints: Endpoints::from_metadata(base, &metadata)?,
    })
}

/// Registers this app for one sign-in's redirect (`POST /api/v1/apps`). This is Mastodon's own
/// registration, not RFC 7591. The loopback redirect is registered without a port.
pub fn register(instance: &Instance) -> Result<ClientId, Error> {
    let url = format!("{}/api/v1/apps", instance.base);
    let form = [
        ("client_name".to_owned(), CLIENT_NAME.to_owned()),
        ("redirect_uris".to_owned(), crate::oauth::LOOPBACK_REDIRECT.to_owned()),
        ("scopes".to_owned(), REGISTERED_SCOPES.to_owned()),
    ];
    let body = crate::oauth::post_form(&agent(), &url, &form, None)?;
    let id = body.get("client_id").and_then(Value::as_str).ok_or_else(|| Error::Shape("no client_id".into()))?;
    Ok(ClientId { id: id.into(), secret: body.get("client_secret").and_then(Value::as_str).map(str::to_owned) })
}

/// Whether a client registered earlier is still known to the server, by asking for an app token
/// (RFC 6749 §4.4). A server can delete an app; signing in with a deleted one would leave the
/// person on an error page in the browser, so the app registers again instead.
pub fn client_known(instance: &Instance, client: &ClientId) -> Result<bool, Error> {
    let mut form = vec![
        ("grant_type".to_owned(), "client_credentials".to_owned()),
        ("client_id".to_owned(), client.id.clone()),
        ("scope".to_owned(), "read".to_owned()),
    ];
    if let Some(secret) = &client.secret {
        form.push(("client_secret".into(), secret.clone()));
    }
    match crate::oauth::post_form(&agent(), &instance.endpoints.token, &form, None) {
        Ok(body) => {
            // The app token only answered the question; it is not kept, so it is revoked at once.
            if let (Some(endpoint), Some(token)) = (&instance.endpoints.revocation, body.get("access_token").and_then(Value::as_str)) {
                let mut revoke = vec![("client_id".to_owned(), client.id.clone()), ("token".to_owned(), token.to_owned())];
                if let Some(secret) = &client.secret {
                    revoke.push(("client_secret".into(), secret.clone()));
                }
                let _ = crate::oauth::post_form(&agent(), endpoint, &revoke, None);
            }
            Ok(true)
        }
        Err(error) if refuses_client(&error) => Ok(false),
        // Anything else (no client_credentials grant, a scope it will not give an app, a server
        // error) says nothing about the client: it is reused, so a passing failure never adds a
        // registration. A transport failure ends the sign-in, which could not continue anyway.
        Err(Error::Status { .. } | Error::Problem { .. }) => Ok(true),
        Err(error) => Err(error),
    }
}

/// Only the server saying it does not know the client (RFC 6749 §5.2 `invalid_client`) means
/// registering again.
fn refuses_client(error: &Error) -> bool {
    match error {
        Error::Status { status: 400 | 401, body } => serde_json::from_str::<Value>(body).ok()
            .and_then(|body| body.get("error").and_then(Value::as_str).map(|code| code == "invalid_client"))
            .unwrap_or(false),
        _ => false,
    }
}

/// The Mastodon API route catalogue: every route under `/api`, `/oauth`, `/.well-known` and
/// `/nodeinfo` of one Mastodon release, generated from its Rails routes by
/// `scripts/mastodon-routes.ps1` (which also checks it). One version only, the latest verified one.
const CATALOGUE: &str = include_str!("../data/mastodon-routes.json");

/// The routes this app calls, spelled as in the catalogue. A test keeps every one of them in it.
pub const USED_ROUTES: &[(&str, &str)] = &[
    ("GET", "/.well-known/oauth-authorization-server"),
    ("GET", "/api/v2/instance"),
    ("POST", "/api/v1/apps"),
    ("GET", "/oauth/authorize"),
    ("POST", "/oauth/token"),
    ("POST", "/oauth/revoke"),
    ("GET", "/oauth/token/info"),
    ("GET", "/api/v1/accounts/verify_credentials"),
];

/// The catalogue, each route marked with whether this app calls it.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Catalogue {
    pub software: String,
    pub version: String,
    pub routes: Vec<CatalogueRoute>,
}

#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct CatalogueRoute {
    /// An HTTP method, or several joined with `|` when one route takes them all.
    pub method: String,
    pub path: String,
    /// Rails `controller#action`; empty for a redirect.
    pub action: String,
    pub in_app: bool,
}

pub fn catalogue() -> Catalogue {
    let document: Value = serde_json::from_str(CATALOGUE).expect("the committed catalogue is JSON");
    let text = |value: &Value, key: &str| value.get(key).and_then(Value::as_str).unwrap_or_default().to_owned();
    let routes = document.get("routes").and_then(Value::as_array).map(Vec::as_slice).unwrap_or_default().iter().map(|route| {
        let (method, path) = (text(route, "method"), text(route, "path"));
        let in_app = USED_ROUTES.iter().any(|(m, p)| *p == path && method.split('|').any(|one| one == *m));
        CatalogueRoute { method, path, action: text(route, "action"), in_app }
    }).collect();
    Catalogue { software: text(&document, "software"), version: text(&document, "version"), routes }
}

/// Exchanges the code for a token on the instance's token endpoint.
pub fn exchange(instance: &Instance, client: &ClientId, pending: &crate::oauth::Pending, code: &str, scopes: &str) -> Result<Token, Error> {
    let body = crate::oauth::post_form(&agent(), &instance.endpoints.token, &pending.token_form(client, code), None)?;
    Token::from_response(&body, scopes)
}

/// What a saved Mastodon connection keeps in the credential store: the origin, the registered
/// client and the token, which is enough to call the API and to revoke the token on sign-out.
/// The instance description is read again when the connection is restored, so the stored value
/// stays small (Windows Credential Manager holds at most 2560 bytes) and the version is current.
/// Never logged.
#[derive(Clone, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Secret {
    pub client: ClientId,
    pub token: Token,
    pub base: String,
}

impl fmt::Debug for Secret {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Secret").field("base", &self.base).finish_non_exhaustive()
    }
}

/// A signed-in Mastodon API client. Every request stays on the instance's origin.
pub struct Client {
    agent: ureq::Agent,
    secret: Secret,
    instance: Instance,
}

impl fmt::Debug for Client {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("mastodon::Client").field("base", &self.secret.base).finish_non_exhaustive()
    }
}

/// The signed-in account, as `verify_credentials` and `/oauth/token/info` describe it.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Me {
    pub id: String,
    /// `acct` is the bare username for a local account; the full handle adds the instance domain.
    pub acct: String,
    pub handle: String,
    pub display_name: String,
    pub url: Option<String>,
    pub avatar: Option<String>,
    pub role: Option<Role>,
    /// The scopes this token was granted, read back from the server rather than assumed.
    pub granted_scopes: Vec<String>,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Role {
    pub id: String,
    pub name: String,
    pub permissions: String,
    pub permission_names: Vec<String>,
}

impl Client {
    /// `instance` must be the one `secret` was issued by.
    pub fn new(secret: Secret, instance: Instance) -> Result<Self, Error> {
        if secret.base != instance.base {
            return Err(Error::Shape("the token belongs to another origin".into()));
        }
        Ok(Self { agent: agent(), secret, instance })
    }

    pub fn secret(&self) -> &Secret {
        &self.secret
    }

    pub fn instance(&self) -> &Instance {
        &self.instance
    }

    /// GET a path on the instance with the Bearer token.
    pub fn get(&self, path: &str) -> Result<Value, Error> {
        if !path.starts_with('/') || path.starts_with("//") {
            return Err(Error::Shape("Mastodon paths are absolute on the instance".into()));
        }
        get_json(&self.agent, &format!("{}{path}", self.secret.base), Some(&self.secret.token.access_token))
    }

    /// The signed-in account with its role, and the scopes the server says this token carries.
    /// The documents the connection page shows as they came: the instance, the account and the
    /// token's grant. Fixed paths only; this is not a general authenticated fetch.
    pub fn documents(&self) -> Result<Value, Error> {
        Ok(serde_json::json!({
            "/api/v2/instance": self.get("/api/v2/instance")?,
            "/api/v1/accounts/verify_credentials": self.get("/api/v1/accounts/verify_credentials")?,
            "/oauth/token/info": self.get("/oauth/token/info")?,
        }))
    }

    pub fn me(&self) -> Result<(Me, Value), Error> {
        let account = self.get("/api/v1/accounts/verify_credentials")?;
        let info = self.get("/oauth/token/info")?;
        let granted_scopes = info.get("scope").and_then(Value::as_array).map(|scopes| {
            scopes.iter().filter_map(Value::as_str).map(str::to_owned).collect()
        }).unwrap_or_else(|| self.secret.token.scopes.clone());
        let text = |key: &str| account.get(key).and_then(Value::as_str).map(str::to_owned);
        let acct = text("acct").ok_or_else(|| Error::Shape("verify_credentials has no acct".into()))?;
        let domain = &self.instance.domain;
        let handle = if acct.contains('@') || domain.is_empty() { format!("@{acct}") } else { format!("@{acct}@{domain}") };
        let role = account.get("role").filter(|role| role.is_object()).map(|role| {
            let permissions = role.get("permissions").and_then(Value::as_str).unwrap_or("0").to_owned();
            Role {
                id: role.get("id").and_then(Value::as_str).unwrap_or_default().into(),
                name: role.get("name").and_then(Value::as_str).unwrap_or_default().into(),
                permission_names: permission_names(&permissions),
                permissions,
            }
        });
        Ok((Me {
            id: text("id").ok_or_else(|| Error::Shape("verify_credentials has no id".into()))?,
            display_name: text("display_name").unwrap_or_default(),
            url: text("url"),
            avatar: text("avatar"),
            acct,
            handle,
            role,
            granted_scopes,
        }, account))
    }

    /// Revokes the token (RFC 7009) so signing out also ends the server's grant. Best effort.
    pub fn revoke(&self) -> Result<(), Error> {
        let Some(endpoint) = &self.instance.endpoints.revocation else { return Ok(()) };
        let mut form = vec![
            ("client_id".to_owned(), self.secret.client.id.clone()),
            ("token".to_owned(), self.secret.token.access_token.clone()),
        ];
        if let Some(secret) = &self.secret.client.secret {
            form.push(("client_secret".into(), secret.clone()));
        }
        crate::oauth::post_form(&self.agent, endpoint, &form, None).map(|_| ())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn permission_bits_read_as_their_mastodon_names() {
        // Measured on Mastodon 5.0.4: the default Moderator role.
        assert_eq!(
            permission_names("1115420"),
            ["view_audit_log", "view_dashboard", "manage_reports", "manage_taxonomies", "manage_users", "invite_users", "view_feeds"],
        );
        assert_eq!(permission_names("8388607").len(), PERMISSIONS.len());
        assert_eq!(permission_names("65536"), ["invite_users"]);
        assert_eq!(permission_names(&(1u64 << 30).to_string()), ["bit 30"]);
        assert!(permission_names("not a number").is_empty());
    }

    #[test]
    fn every_route_this_app_calls_is_in_the_catalogue() {
        let catalogue = catalogue();
        assert_eq!(catalogue.version, VERIFIED_AGAINST, "the catalogue is the verified release");
        for (method, path) in USED_ROUTES {
            assert!(catalogue.routes.iter().any(|route| route.path == *path && route.method.split('|').any(|m| m == *method) && route.in_app),
                "{method} {path} is not in the catalogue");
        }
        assert_eq!(catalogue.routes.iter().filter(|route| route.in_app).count(), USED_ROUTES.len());
    }

    #[test]
    fn only_invalid_client_registers_again() {
        let status = |status, body: &str| Error::Status { status, body: body.into() };
        assert!(refuses_client(&status(401, r#"{"error":"invalid_client","error_description":"unknown client"}"#)));
        assert!(refuses_client(&status(400, r#"{"error":"invalid_client"}"#)));
        assert!(!refuses_client(&status(400, r#"{"error":"unsupported_grant_type"}"#)));
        assert!(!refuses_client(&status(400, r#"{"error":"invalid_scope"}"#)));
        assert!(!refuses_client(&status(401, "<html>proxy login</html>")));
        assert!(!refuses_client(&status(503, r#"{"error":"invalid_client"}"#)));
        assert!(!refuses_client(&Error::Transport("timeout".into())));
    }

    #[test]
    fn a_secret_never_prints_its_token() {
        let secret = Secret {
            client: ClientId { id: "client".into(), secret: Some("client-secret".into()) },
            token: Token { access_token: "access-token".into(), scopes: vec!["read".into()] },
            base: "https://social.test".into(),
        };
        let instance = Instance {
            base: "https://social.test".into(), domain: "social.test".into(), title: String::new(),
            version: "5.0.4".into(), api_version: Some(12),
            endpoints: Endpoints { authorization: String::new(), token: String::new(), revocation: None, pkce_s256: true, scopes_supported: vec![] },
        };
        let stored = serde_json::to_string(&secret).unwrap();
        assert!(stored.len() < 1280, "fits the Windows credential limit: {}", stored.len());
        let printed = format!("{secret:?} {:?}", Client::new(secret.clone(), instance.clone()).unwrap());
        let other = Instance { base: "https://other.test".into(), ..instance };
        assert!(Client::new(secret, other).is_err());
        assert!(!printed.contains("access-token") && !printed.contains("client-secret"));
    }

    /// `AXISMUNDI_MASTODON_TEST_BASE=https://localhost:18891 cargo test --lib -- --ignored mastodon::tests::live`
    #[test]
    #[ignore]
    fn live_probe_finds_the_instance_and_pkce() {
        let base = std::env::var("AXISMUNDI_MASTODON_TEST_BASE").expect("AXISMUNDI_MASTODON_TEST_BASE");
        let instance = probe(&Url::parse(&base).unwrap()).unwrap();
        assert!(instance.endpoints.pkce_s256);
        assert!(instance.endpoints.scopes_supported.iter().any(|scope| scope == "admin:read"));
        assert!(!instance.version.is_empty());
        eprintln!("{} {} api {:?}", instance.domain, instance.version, instance.api_version);
    }
}
