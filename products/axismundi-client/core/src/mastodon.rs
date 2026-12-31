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

/// Scopes the app registers for: the most any sign-in of this app may ask, not what it is granted.
/// These are what Axismundi uses or has decided to: reading, writing (posting comes next), push,
/// and administration reads. Doorkeeper refuses a sign-in that asks for a scope the app did not
/// register, word for word (`ScopeChecker`: `read` registered does not let `read:statuses` be
/// asked), so the finer scopes cannot be asked; Connections › Access shows them for reference. A
/// client registered with another list is registered again once (see the Tauri side's
/// `client_for`), so change this list only in a release that needs it.
pub const REGISTERED_SCOPES: &str = "read write push admin:read";

/// What a new connection asks for, as Mastodon's own client guide does. `admin:read` is not asked
/// here: Connections › Access adds it when the account manages the server. A server grants it to any
/// account and refuses admin reads (403) to a role without the permission.
pub const DEFAULT_SCOPES: &str = "read write push";

/// The client name the server shows on its consent page and in Authorized applications.
/// "Axismundi" alone names the WordPress server software (its NodeInfo); the client is listed in
/// the Microsoft Store under this name.
pub const CLIENT_NAME: &str = "Axismundi Client";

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

/// The `max_id` of a `Link` header's `rel="next"` target (RFC 8288), as Mastodon pages lists.
fn next_max_id(link: &str) -> Option<String> {
    link.split(',').find(|part| part.split(';').skip(1).any(|param| param.trim().trim_start_matches("rel=").trim_matches('"') == "next"))
        .and_then(|part| part.trim().split(';').next())
        .and_then(|target| Url::parse(target.trim().trim_start_matches('<').trim_end_matches('>')).ok())
        .and_then(|url| url.query_pairs().find(|(key, _)| key == "max_id").map(|(_, value)| value.into_owned()))
        .filter(|id| !id.is_empty() && id.bytes().all(|byte| byte.is_ascii_digit()))
}

/// The scope string to ask for when the person picked `chosen` in Connections › Access: only
/// registered scopes, `read` always (the connection reads the account and its own grant with it),
/// in the registered order, and a finer scope left out when the broader one that covers it is asked
/// (`read` covers `read:*`, `admin:read` covers `admin:read:*`).
pub fn scope_request(chosen: &[String]) -> Result<String, Error> {
    let registered: Vec<&str> = REGISTERED_SCOPES.split_whitespace().collect();
    if let Some(unknown) = chosen.iter().find(|scope| !registered.contains(&scope.as_str())) {
        return Err(Error::Shape(format!("{unknown} is not a scope this app can ask for")));
    }
    let wanted = |scope: &str| scope == "read" || chosen.iter().any(|picked| picked == scope);
    let covered = |scope: &str| ["read", "admin:read"].iter().any(|parent| scope.starts_with(&format!("{parent}:")) && wanted(parent));
    Ok(registered.into_iter().filter(|scope| wanted(scope) && !covered(scope)).collect::<Vec<_>>().join(" "))
}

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
    // Administration, read only (crate::mastodon_admin).
    ("GET", "/api/v2/admin/accounts"),
    ("GET", "/api/v1/admin/accounts/:id"),
    ("GET", "/api/v1/admin/reports"),
    ("GET", "/api/v1/admin/reports/:id"),
    // Reading (crate::mastodon_timeline).
    ("GET", "/api/v1/timelines/home"),
    ("GET", "/api/v1/statuses/:id"),
    ("GET", "/api/v1/statuses/:status_id/context"),
    ("GET", "/api/v1/preferences"),
    ("GET", "/api/v1/accounts/:id"),
    ("GET", "/api/v1/accounts/:account_id/statuses"),
    ("GET", "/api/v1/bookmarks"),
    ("GET", "/api/v1/favourites"),
    ("GET", "/api/v1/timelines/tag/:id"),
    // Acting on a status (crate::mastodon_timeline).
    ("POST", "/api/v1/statuses/:status_id/favourite"),
    ("POST", "/api/v1/statuses/:status_id/unfavourite"),
    ("POST", "/api/v1/statuses/:status_id/reblog"),
    ("POST", "/api/v1/statuses/:status_id/unreblog"),
    // Writing (crate::mastodon_compose).
    ("POST", "/api/v1/statuses"),
    ("GET", "/api/v1/instance/languages"),
    ("GET", "/api/v1/custom_emojis"),
    // Accounts and following (crate::mastodon_accounts).
    ("GET", "/api/v1/accounts/:account_id/followers"),
    ("GET", "/api/v1/accounts/:account_id/following"),
    ("GET", "/api/v1/accounts/relationships"),
    ("POST", "/api/v1/accounts/:id/follow"),
    ("POST", "/api/v1/accounts/:id/unfollow"),
    // Hashtags (crate::mastodon_tags).
    ("GET", "/api/v1/tags/:id"),
    ("POST", "/api/v1/tags/:id/follow"),
    ("POST", "/api/v1/tags/:id/unfollow"),
    ("GET", "/api/v1/followed_tags"),
    // Notifications (crate::mastodon_notifications).
    ("GET", "/api/v2/notifications"),
    ("GET", "/api/v2/notifications/unread_count"),
    ("GET", "/api/v1/markers"),
    ("POST", "/api/v1/markers"),
    ("GET", "/api/v2/notifications/policy"),
    ("PUT", "/api/v2/notifications/policy"),
    ("GET", "/api/v1/notifications/requests"),
    ("GET", "/api/v1/notifications/requests/:id"),
    ("GET", "/api/v1/notifications/requests/merged"),
    ("POST", "/api/v1/notifications/requests/:id/accept"),
    ("POST", "/api/v1/notifications/requests/:id/dismiss"),
    ("POST", "/api/v1/notifications/requests/accept"),
    ("POST", "/api/v1/notifications/requests/dismiss"),
    ("GET", "/api/v1/notifications"),
];

/// The catalogue, each route marked with whether this app calls it.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Catalogue {
    pub software: String,
    pub version: String,
    pub routes: Vec<CatalogueRoute>,
    pub scopes: Vec<CatalogueScope>,
}

/// A scope the server knows, with the description its authorization page shows.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct CatalogueScope {
    pub name: String,
    pub description: String,
    /// Registered by this app, so a sign-in can ask for it.
    pub requestable: bool,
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
    let registered: Vec<&str> = REGISTERED_SCOPES.split_whitespace().collect();
    let scopes = document.get("scopes").and_then(Value::as_array).map(Vec::as_slice).unwrap_or_default().iter().map(|scope| {
        let name = text(scope, "name");
        CatalogueScope { requestable: registered.contains(&name.as_str()), description: text(scope, "description"), name }
    }).collect();
    Catalogue { software: text(&document, "software"), version: text(&document, "version"), routes, scopes }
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
    pub created_at: Option<String>,
    /// The profile's bio, as text (Mastodon sends HTML).
    pub note: String,
    /// Follow requests are approved by hand.
    pub locked: bool,
    pub bot: bool,
    pub statuses_count: u64,
    pub followers_count: u64,
    pub following_count: u64,
    pub fields: Vec<ProfileField>,
    /// The account's own posting defaults (`source`, only in verify_credentials).
    pub privacy: Option<String>,
    pub sensitive: bool,
    pub language: Option<String>,
}

/// One profile metadata row; `value` as text. `verified_at` is set when the linked page links back.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ProfileField {
    pub name: String,
    pub value: String,
    pub verified_at: Option<String>,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Role {
    pub id: String,
    pub name: String,
    pub permissions: String,
    pub permission_names: Vec<String>,
}

/// The signed-in account as `verify_credentials` returns it, with the token's granted scopes.
pub fn me_from(account: &Value, granted_scopes: Vec<String>, domain: &str) -> Result<Me, Error> {
    let text = |key: &str| account.get(key).and_then(Value::as_str).map(str::to_owned);
    let count = |key: &str| account.get(key).and_then(Value::as_u64).unwrap_or(0);
    let flag = |value: Option<&Value>| value.and_then(Value::as_bool).unwrap_or(false);
    let source = account.get("source");
    let acct = text("acct").ok_or_else(|| Error::Shape("verify_credentials has no acct".into()))?;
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
    Ok(Me {
        id: text("id").ok_or_else(|| Error::Shape("verify_credentials has no id".into()))?,
        display_name: text("display_name").unwrap_or_default(),
        url: text("url"),
        avatar: text("avatar"),
        acct,
        handle,
        role,
        granted_scopes,
        created_at: text("created_at"),
        note: crate::mastodon_admin::plain_text(account.get("note").and_then(Value::as_str).unwrap_or_default()),
        locked: flag(account.get("locked")),
        bot: flag(account.get("bot")),
        statuses_count: count("statuses_count"),
        followers_count: count("followers_count"),
        following_count: count("following_count"),
        fields: account.get("fields").and_then(Value::as_array).map(|fields| fields.iter().map(|field| ProfileField {
            name: field.get("name").and_then(Value::as_str).unwrap_or_default().to_owned(),
            value: crate::mastodon_admin::plain_text(field.get("value").and_then(Value::as_str).unwrap_or_default()),
            verified_at: field.get("verified_at").and_then(Value::as_str).map(str::to_owned),
        }).collect()).unwrap_or_default(),
        privacy: source.and_then(|source| source.get("privacy")).and_then(Value::as_str).map(str::to_owned),
        sensitive: flag(source.and_then(|source| source.get("sensitive"))),
        language: source.and_then(|source| source.get("language")).and_then(Value::as_str).map(str::to_owned),
    })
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

    /// A list endpoint at `path` with `query`, and the `max_id` its `Link: rel="next"` points to.
    /// Only the cursor is taken from the link: the next page is asked for on the same path, so a
    /// link to another place is never followed.
    pub(crate) fn get_list(&self, path: &str, query: &[(&str, String)]) -> Result<(Value, Option<String>), Error> {
        self.get_list_status(path, query).map(|(value, next, _)| (value, next))
    }

    /// As `get_list`, with the HTTP status: the home timeline answers 206 while the server rebuilds it.
    pub(crate) fn get_list_status(&self, path: &str, query: &[(&str, String)]) -> Result<(Value, Option<String>, u16), Error> {
        if !path.starts_with('/') || path.starts_with("//") {
            return Err(Error::Shape("Mastodon paths are absolute on the instance".into()));
        }
        let mut url = Url::parse(&format!("{}{path}", self.secret.base)).map_err(|error| Error::Shape(error.to_string()))?;
        url.query_pairs_mut().extend_pairs(query.iter().map(|(key, value)| (*key, value.as_str())));
        let response = self.agent.get(url.as_str()).header("Accept", "application/json")
            .header("Authorization", &format!("Bearer {}", self.secret.token.access_token))
            .call().map_err(|error| Error::Transport(error.to_string()))?;
        let next = response.headers().get("link").and_then(|value| value.to_str().ok()).and_then(next_max_id);
        let status = response.status().as_u16();
        let body = crate::http::Client::read(response)?;
        let value = serde_json::from_str(&body).map_err(|error| Error::Shape(error.to_string()))?;
        Ok((value, next, status))
    }

    /// A JSON write on the instance with the Bearer token (`POST` or `PUT`), and the JSON it answers (`{}` for an
    /// empty body). Only named operations in this crate call it: the GUI is never given a generic write.
    pub(crate) fn send(&self, method: &str, path: &str, body: &Value) -> Result<Value, Error> {
        self.send_with(method, path, body, &[])
    }

    /// As `send`, with more request headers (a new status's `Idempotency-Key`).
    pub(crate) fn send_with(&self, method: &str, path: &str, body: &Value, headers: &[(&str, &str)]) -> Result<Value, Error> {
        if !path.starts_with('/') || path.starts_with("//") {
            return Err(Error::Shape("Mastodon paths are absolute on the instance".into()));
        }
        let url = format!("{}{path}", self.secret.base);
        let bearer = format!("Bearer {}", self.secret.token.access_token);
        let text = serde_json::to_string(body).map_err(|error| Error::Shape(error.to_string()))?;
        let request = match method {
            "POST" => self.agent.post(&url),
            "PUT" => self.agent.put(&url),
            _ => return Err(Error::Shape("only POST and PUT are sent".into())),
        };
        let mut request = request.header("Accept", "application/json").header("Content-Type", "application/json")
            .header("Authorization", &bearer);
        for (name, value) in headers { request = request.header(*name, *value); }
        let response = request.send(text.as_bytes()).map_err(|error| Error::Transport(error.to_string()))?;
        let body = crate::http::Client::read(response)?;
        if body.trim().is_empty() { return Ok(Value::Object(Default::default())); }
        serde_json::from_str(&body).map_err(|error| Error::Shape(error.to_string()))
    }

    /// The documents the connection page shows as they came: the instance, the account and the
    /// token's grant. Fixed paths only; this is not a general authenticated fetch.
    pub fn documents(&self) -> Result<Value, Error> {
        Ok(serde_json::json!({
            "/api/v2/instance": self.get("/api/v2/instance")?,
            "/api/v1/accounts/verify_credentials": self.get("/api/v1/accounts/verify_credentials")?,
            "/oauth/token/info": self.get("/oauth/token/info")?,
        }))
    }

    /// The signed-in account with its role, and the scopes the server says this token carries.
    pub fn me(&self) -> Result<(Me, Value), Error> {
        let account = self.get("/api/v1/accounts/verify_credentials")?;
        let info = self.get("/oauth/token/info")?;
        let granted_scopes = info.get("scope").and_then(Value::as_array).map(|scopes| {
            scopes.iter().filter_map(Value::as_str).map(str::to_owned).collect()
        }).unwrap_or_else(|| self.secret.token.scopes.clone());
        Ok((me_from(&account, granted_scopes, &self.instance.domain)?, account))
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
    fn every_registered_scope_is_one_the_server_knows() {
        let catalogue = catalogue();
        for scope in REGISTERED_SCOPES.split_whitespace() {
            assert!(catalogue.scopes.iter().any(|known| known.name == scope && known.requestable), "{scope}");
        }
        assert!(!catalogue.scopes.iter().any(|scope| scope.name.starts_with("admin:write") && scope.requestable), "no administration writes");
        assert!(DEFAULT_SCOPES.split_whitespace().all(|one| REGISTERED_SCOPES.split_whitespace().any(|known| known == one)));
        assert!(!DEFAULT_SCOPES.contains("admin"), "a new connection does not ask for administration");
    }

    #[test]
    fn a_scope_request_keeps_read_and_drops_what_a_parent_covers() {
        let ask = |chosen: &[&str]| scope_request(&chosen.iter().map(|scope| scope.to_string()).collect::<Vec<_>>());
        assert_eq!(ask(&[]).unwrap(), "read");
        assert_eq!(ask(&["admin:read", "write"]).unwrap(), "read write admin:read", "in registered order");
        assert!(ask(&["read:statuses"]).is_err(), "a finer scope was not registered");
        assert!(ask(&["admin:read:reports"]).is_err());
        assert!(ask(&["read read:statuses"]).is_err(), "one scope per entry");
    }

    #[test]
    fn the_next_cursor_comes_from_rel_next_only() {
        let link = r#"<https://m.test/api/v2/admin/accounts?limit=2&max_id=117864380422270054>; rel="next", <https://m.test/api/v2/admin/accounts?limit=2&min_id=1179>; rel="prev""#;
        assert_eq!(next_max_id(link).as_deref(), Some("117864380422270054"));
        assert_eq!(next_max_id(r#"<https://m.test/x?min_id=5>; rel="prev""#), None);
        assert_eq!(next_max_id(r#"<https://m.test/x?max_id=../a>; rel="next""#), None, "a cursor is digits");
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
