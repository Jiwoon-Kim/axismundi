//! Writing a status on a Mastodon API server, as Mastodon 5.0.4 web's composer does
//! (`app/javascript/mastodon/actions/compose.js` `submitCompose`): text, content warning, visibility, language and
//! the status it replies to. Media, polls and quotes are not written yet.

use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::Error;
use crate::mastodon::Client;
use crate::mastodon_admin::id;
use crate::mastodon_timeline::{Status, status};

/// What the composer needs from the server before writing: the length limit and how it counts, and the languages a
/// post can be tagged with.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Setup {
    /// `configuration.statuses.max_characters` (Mastodon's own default is 500).
    pub max_characters: u64,
    /// `configuration.statuses.characters_reserved_per_url`: what one link counts for (23).
    pub characters_reserved_per_url: u64,
    pub languages: Vec<Language>,
}

/// One entry of `GET /api/v1/instance/languages`: an ISO 639 code and its English name.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Language {
    pub code: String,
    pub name: String,
}

/// `GET /api/v2/instance` (its configuration) and `GET /api/v1/instance/languages`.
pub fn setup(client: &Client) -> Result<Setup, Error> {
    let instance = client.get("/api/v2/instance")?;
    let languages = client.get("/api/v1/instance/languages")?;
    Ok(setup_from(&instance, &languages))
}

pub fn setup_from(instance: &Value, languages: &Value) -> Setup {
    let statuses = instance.pointer("/configuration/statuses");
    let number = |key: &str, fallback: u64| statuses.and_then(|value| value.get(key)).and_then(Value::as_u64)
        .filter(|value| *value > 0).unwrap_or(fallback);
    Setup {
        max_characters: number("max_characters", 500),
        characters_reserved_per_url: number("characters_reserved_per_url", 23),
        languages: languages.as_array().map(|list| list.iter().filter_map(|entry| {
            let code = entry.get("code").and_then(Value::as_str).filter(|code| !code.is_empty())?;
            let name = entry.get("name").and_then(Value::as_str).unwrap_or(code);
            Some(Language { code: code.to_owned(), name: name.to_owned() })
        }).collect()).unwrap_or_default(),
    }
}

/// A new status as the composer has it.
#[derive(Clone, Debug, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "camelCase")]
pub struct NewStatus {
    pub status: String,
    /// The content warning; empty for none.
    pub spoiler_text: String,
    pub visibility: String,
    pub language: Option<String>,
    pub in_reply_to_id: Option<String>,
}

/// `POST /api/v1/statuses` with Mastodon web's `Idempotency-Key`, so that a write sent again (a retry after a lost
/// answer) makes no second post. The answer is the new status.
pub fn post(client: &Client, new: &NewStatus, idempotency_key: &str) -> Result<Status, Error> {
    let body = body(new)?;
    if idempotency_key.is_empty() || idempotency_key.len() > 64 || !idempotency_key.chars().all(|c| c.is_ascii_alphanumeric() || c == '-') {
        return Err(Error::Shape("the idempotency key must be up to 64 letters, digits and dashes".into()));
    }
    let value = client.send_with("POST", "/api/v1/statuses", &body, &[("Idempotency-Key", idempotency_key)])?;
    if value.get("id").and_then(Value::as_str).is_none_or(str::is_empty) {
        return Err(Error::Shape("expected a status".into()));
    }
    Ok(status(&value))
}

/// The request body, as Mastodon web sends it: a content warning also marks the post sensitive (its
/// `sensitive = compose.sensitive || compose.spoiler`; with no media, only the warning can).
fn body(new: &NewStatus) -> Result<Value, Error> {
    if !matches!(new.visibility.as_str(), "public" | "unlisted" | "private" | "direct") {
        return Err(Error::Shape(format!("{} is not a visibility", new.visibility)));
    }
    if new.status.trim().is_empty() && new.spoiler_text.trim().is_empty() {
        return Err(Error::Shape("a post needs text".into()));
    }
    let in_reply_to_id = new.in_reply_to_id.as_deref().map(id).transpose()?;
    let language = new.language.as_deref().filter(|code| !code.is_empty());
    if language.is_some_and(|code| code.len() > 16 || !code.chars().all(|c| c.is_ascii_alphanumeric() || c == '-')) {
        return Err(Error::Shape("not a language code".into()));
    }
    Ok(serde_json::json!({
        "status": new.status,
        "spoiler_text": new.spoiler_text,
        "sensitive": !new.spoiler_text.is_empty(),
        "visibility": new.visibility,
        "language": language,
        "in_reply_to_id": in_reply_to_id,
    }))
}

#[cfg(test)]
mod tests {
    use super::*;

    fn new(status: &str, spoiler: &str, visibility: &str) -> NewStatus {
        NewStatus { status: status.into(), spoiler_text: spoiler.into(), visibility: visibility.into(),
            language: Some("ko".into()), in_reply_to_id: None }
    }

    #[test]
    fn the_body_is_mastodon_webs_and_a_warning_marks_it_sensitive() {
        let plain = body(&new("hello", "", "public")).unwrap();
        assert_eq!(plain, serde_json::json!({"status": "hello", "spoiler_text": "", "sensitive": false,
            "visibility": "public", "language": "ko", "in_reply_to_id": null}));
        let warned = body(&NewStatus { in_reply_to_id: Some("109".into()), ..new("hello", "spoilers", "private") }).unwrap();
        assert_eq!(warned["sensitive"], true);
        assert_eq!(warned["in_reply_to_id"], "109");
        assert_eq!(body(&new("", "only a warning", "unlisted")).unwrap()["status"], "");
    }

    #[test]
    fn a_body_refuses_what_mastodon_would_not_take() {
        assert!(body(&new("hi", "", "everyone")).is_err());
        assert!(body(&new("  ", "", "public")).is_err());
        assert!(body(&NewStatus { in_reply_to_id: Some("../x".into()), ..new("hi", "", "public") }).is_err());
        assert!(body(&NewStatus { language: Some("k o".into()), ..new("hi", "", "public") }).is_err());
        assert_eq!(body(&NewStatus { language: Some(String::new()), ..new("hi", "", "public") }).unwrap()["language"], Value::Null);
    }

    #[test]
    fn the_setup_reads_the_limits_and_falls_back_to_mastodons() {
        let instance = serde_json::json!({"configuration": {"statuses": {"max_characters": 1000, "characters_reserved_per_url": 23}}});
        let languages = serde_json::json!([{"code": "ko", "name": "Korean"}, {"code": "", "name": "?"}, {"code": "en"}]);
        let setup = setup_from(&instance, &languages);
        assert_eq!(setup.max_characters, 1000);
        assert_eq!(setup.languages, vec![Language { code: "ko".into(), name: "Korean".into() },
            Language { code: "en".into(), name: "en".into() }]);
        let bare = setup_from(&serde_json::json!({}), &serde_json::json!({}));
        assert_eq!((bare.max_characters, bare.characters_reserved_per_url, bare.languages.len()), (500, 23, 0));
    }
}
