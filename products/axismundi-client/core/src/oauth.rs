//! OAuth 2.0 authorization code with PKCE for a native app (RFC 6749 §4.1, RFC 7636, RFC 8252).
//!
//! Only the parts that are the same for every server live here: the PKCE pair, the authorization
//! request, reading the redirect, and the token exchange. How a client is registered and which
//! scopes it asks for belong to the platform adapter (`mastodon`). Opening the browser and
//! listening on the loopback redirect belong to the app, not to this crate.
//!
//! The password is typed only into the server's own page in the system browser; this module never
//! sees it (RFC 8252 §8.12).

use std::fmt;

use base64::Engine as _;
use ring::rand::SecureRandom as _;
use serde_json::Value;
use url::Url;

use crate::Error;

/// The redirect a native client registers once: a loopback IP literal with no port. RFC 8252 §7.3
/// lets the port vary per request, so each sign-in listens on whatever port the OS gives it.
/// `localhost` is not used: servers that match loopback redirects without the port (Doorkeeper,
/// which Mastodon uses) only do so for an IP literal.
pub const LOOPBACK_REDIRECT: &str = "http://127.0.0.1/callback";

/// The redirect for one sign-in: [`LOOPBACK_REDIRECT`] with the port the app is listening on.
pub fn loopback_redirect(port: u16) -> String {
    format!("http://127.0.0.1:{port}/callback")
}

/// Server endpoints from RFC 8414 metadata (`/.well-known/oauth-authorization-server`).
#[derive(Clone, Debug, PartialEq, Eq, serde::Serialize, serde::Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Endpoints {
    pub authorization: String,
    pub token: String,
    pub revocation: Option<String>,
    /// Whether the server listed `S256` in `code_challenge_methods_supported`.
    pub pkce_s256: bool,
    pub scopes_supported: Vec<String>,
}

impl Endpoints {
    /// Reads RFC 8414 metadata. Every endpoint must be on the server's own origin: a token or code
    /// is never sent to a host the user did not choose.
    pub fn from_metadata(origin: &Url, metadata: &Value) -> Result<Self, Error> {
        let endpoint = |key: &str| -> Result<Option<String>, Error> {
            let Some(value) = metadata.get(key).and_then(Value::as_str) else { return Ok(None) };
            let url = Url::parse(value).map_err(|_| Error::Shape(format!("{key} is not a URL")))?;
            if url.origin() != origin.origin() {
                return Err(Error::Shape(format!("{key} is on another origin")));
            }
            Ok(Some(url.into()))
        };
        let strings = |key: &str| -> Vec<String> {
            metadata.get(key).and_then(Value::as_array).into_iter().flatten()
                .filter_map(Value::as_str).map(str::to_owned).collect()
        };
        Ok(Self {
            authorization: endpoint("authorization_endpoint")?.ok_or_else(|| Error::Shape("no authorization_endpoint".into()))?,
            token: endpoint("token_endpoint")?.ok_or_else(|| Error::Shape("no token_endpoint".into()))?,
            revocation: endpoint("revocation_endpoint")?,
            pkce_s256: strings("code_challenge_methods_supported").iter().any(|method| method == "S256"),
            scopes_supported: strings("scopes_supported"),
        })
    }
}

/// A registered client. The secret is confidential in name only for a native app, but it is still
/// kept out of logs.
#[derive(Clone, PartialEq, Eq, serde::Serialize, serde::Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct ClientId {
    pub id: String,
    pub secret: Option<String>,
}

impl fmt::Debug for ClientId {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("ClientId").field("id", &self.id).field("secret", &self.secret.as_ref().map(|_| "<redacted>")).finish()
    }
}

/// One authorization request in flight: what was sent, and what the redirect must match.
pub struct Pending {
    pub url: Url,
    pub redirect_uri: String,
    state: String,
    verifier: String,
}

impl fmt::Debug for Pending {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Pending").field("url", &self.url.as_str()).field("redirect_uri", &self.redirect_uri).finish_non_exhaustive()
    }
}

fn random_token(bytes: usize) -> Result<String, Error> {
    let mut buffer = vec![0u8; bytes];
    ring::rand::SystemRandom::new()
        .fill(&mut buffer)
        .map_err(|_| Error::Transport("no secure random source".into()))?;
    Ok(base64::engine::general_purpose::URL_SAFE_NO_PAD.encode(buffer))
}

/// RFC 7636 §4.2: `BASE64URL(SHA256(verifier))`.
pub fn challenge(verifier: &str) -> String {
    let digest = ring::digest::digest(&ring::digest::SHA256, verifier.as_bytes());
    base64::engine::general_purpose::URL_SAFE_NO_PAD.encode(digest.as_ref())
}

/// Builds the authorization request. PKCE is required: a server that does not list S256 is
/// refused rather than signed in to without it.
pub fn authorize(endpoints: &Endpoints, client: &ClientId, redirect_uri: &str, scopes: &str) -> Result<Pending, Error> {
    if !endpoints.pkce_s256 {
        return Err(Error::Shape("the server does not support PKCE (S256)".into()));
    }
    // 32 random bytes → a 43-character verifier, the RFC 7636 minimum length.
    let verifier = random_token(32)?;
    let state = random_token(16)?;
    let mut url = Url::parse(&endpoints.authorization).map_err(|_| Error::Shape("authorization_endpoint is not a URL".into()))?;
    url.query_pairs_mut()
        .append_pair("response_type", "code")
        .append_pair("client_id", &client.id)
        .append_pair("redirect_uri", redirect_uri)
        .append_pair("scope", scopes)
        .append_pair("state", &state)
        .append_pair("code_challenge", &challenge(&verifier))
        .append_pair("code_challenge_method", "S256");
    Ok(Pending { url, redirect_uri: redirect_uri.into(), state, verifier })
}

/// What came back on the redirect.
#[derive(Debug, PartialEq, Eq)]
pub enum Redirect {
    Code(String),
    /// RFC 6749 §4.1.2.1, e.g. `access_denied` when the person pressed Deny.
    Denied { error: String, description: Option<String> },
}

impl Pending {
    /// Reads the redirect's query. A wrong or missing `state` is refused (RFC 6749 §10.12).
    pub fn redirect(&self, query: &str) -> Result<Redirect, Error> {
        let pairs: Vec<(String, String)> = url::form_urlencoded::parse(query.as_bytes()).into_owned().collect();
        let get = |key: &str| pairs.iter().find(|(name, _)| name == key).map(|(_, value)| value.clone());
        if get("state").as_deref() != Some(self.state.as_str()) {
            return Err(Error::Shape("the redirect's state does not match this sign-in".into()));
        }
        if let Some(error) = get("error") {
            return Ok(Redirect::Denied { error, description: get("error_description") });
        }
        get("code").filter(|code| !code.is_empty()).map(Redirect::Code)
            .ok_or_else(|| Error::Shape("the redirect carries neither a code nor an error".into()))
    }

    /// The token request's form body (RFC 6749 §4.1.3 with RFC 7636 §4.5).
    pub fn token_form(&self, client: &ClientId, code: &str) -> Vec<(String, String)> {
        let mut form = vec![
            ("grant_type".into(), "authorization_code".into()),
            ("code".into(), code.into()),
            ("redirect_uri".into(), self.redirect_uri.clone()),
            ("client_id".into(), client.id.clone()),
            ("code_verifier".into(), self.verifier.clone()),
        ];
        if let Some(secret) = &client.secret {
            form.push(("client_secret".into(), secret.clone()));
        }
        form
    }
}

/// An access token and the scopes the server says it granted, which may be fewer than requested.
#[derive(Clone, PartialEq, Eq, serde::Serialize, serde::Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct Token {
    pub access_token: String,
    pub scopes: Vec<String>,
}

impl fmt::Debug for Token {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.debug_struct("Token").field("access_token", &"<redacted>").field("scopes", &self.scopes).finish()
    }
}

impl Token {
    /// Reads a token response (RFC 6749 §5.1). Only Bearer tokens are accepted.
    pub fn from_response(body: &Value, requested: &str) -> Result<Self, Error> {
        let access_token = body.get("access_token").and_then(Value::as_str).filter(|token| !token.is_empty())
            .ok_or_else(|| Error::Shape("no access_token".into()))?;
        if !body.get("token_type").and_then(Value::as_str).is_some_and(|kind| kind.eq_ignore_ascii_case("bearer")) {
            return Err(Error::Shape("token_type is not Bearer".into()));
        }
        // §5.1: scope is omitted when it is identical to the request.
        let scope = body.get("scope").and_then(Value::as_str).unwrap_or(requested);
        Ok(Self { access_token: access_token.into(), scopes: scope.split_whitespace().map(str::to_owned).collect() })
    }
}

/// Posts a form and reads JSON, without following redirects: a token endpoint that redirects is
/// not followed with a code in hand.
pub fn post_form(agent: &ureq::Agent, url: &str, form: &[(String, String)], bearer: Option<&str>) -> Result<Value, Error> {
    let mut request = agent.post(url).header("Accept", "application/json");
    if let Some(token) = bearer {
        request = request.header("Authorization", &format!("Bearer {token}"));
    }
    let response = request
        .send_form(form.iter().map(|(name, value)| (name.as_str(), value.as_str())))
        .map_err(|error| Error::Transport(error.to_string()))?;
    let body = crate::http::Client::read(response)?;
    serde_json::from_str(&body).map_err(|error| Error::Shape(error.to_string()))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn endpoints() -> Endpoints {
        Endpoints::from_metadata(&Url::parse("https://social.test").unwrap(), &serde_json::json!({
            "authorization_endpoint": "https://social.test/oauth/authorize",
            "token_endpoint": "https://social.test/oauth/token",
            "revocation_endpoint": "https://social.test/oauth/revoke",
            "code_challenge_methods_supported": ["S256"],
            "scopes_supported": ["read", "admin:read"],
        })).unwrap()
    }

    #[test]
    fn the_rfc_7636_example_challenge() {
        // RFC 7636 Appendix B.
        assert_eq!(challenge("dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk"), "E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM");
    }

    #[test]
    fn endpoints_on_another_origin_are_refused() {
        let error = Endpoints::from_metadata(&Url::parse("https://social.test").unwrap(), &serde_json::json!({
            "authorization_endpoint": "https://social.test/oauth/authorize",
            "token_endpoint": "https://elsewhere.test/oauth/token",
            "code_challenge_methods_supported": ["S256"],
        })).unwrap_err();
        assert!(error.to_string().contains("token_endpoint"));
    }

    #[test]
    fn a_server_without_s256_is_not_signed_in_to() {
        let mut plain = endpoints();
        plain.pkce_s256 = false;
        let client = ClientId { id: "id".into(), secret: None };
        assert!(authorize(&plain, &client, &loopback_redirect(5000), "read").is_err());
    }

    #[test]
    fn the_redirect_must_carry_this_sign_ins_state() {
        let client = ClientId { id: "id".into(), secret: Some("s".into()) };
        let pending = authorize(&endpoints(), &client, &loopback_redirect(5000), "read admin:read").unwrap();
        let query: std::collections::HashMap<_, _> = pending.url.query_pairs().into_owned().collect();
        assert_eq!(query["redirect_uri"], "http://127.0.0.1:5000/callback");
        assert_eq!(query["code_challenge_method"], "S256");
        assert_eq!(query["code_challenge"], challenge(&pending.verifier));
        assert_eq!(query["scope"], "read admin:read");
        let state = &query["state"];
        assert_eq!(pending.redirect(&format!("code=abc&state={state}")).unwrap(), Redirect::Code("abc".into()));
        assert!(pending.redirect("code=abc&state=forged").is_err());
        assert!(pending.redirect("code=abc").is_err());
        assert_eq!(
            pending.redirect(&format!("error=access_denied&state={state}")).unwrap(),
            Redirect::Denied { error: "access_denied".into(), description: None },
        );
        let form = pending.token_form(&client, "abc");
        assert!(form.contains(&("code_verifier".into(), pending.verifier.clone())));
        assert!(form.contains(&("redirect_uri".into(), "http://127.0.0.1:5000/callback".into())));
    }

    #[test]
    fn granted_scopes_come_from_the_response_and_default_to_the_request() {
        let token = Token::from_response(&serde_json::json!({"access_token": "t", "token_type": "Bearer", "scope": "read"}), "read admin:read").unwrap();
        assert_eq!(token.scopes, ["read"]);
        let same = Token::from_response(&serde_json::json!({"access_token": "t", "token_type": "bearer"}), "read admin:read").unwrap();
        assert_eq!(same.scopes, ["read", "admin:read"]);
        assert!(Token::from_response(&serde_json::json!({"access_token": "t", "token_type": "mac"}), "read").is_err());
        assert!(!format!("{token:?}").contains("\"t\""));
    }
}
