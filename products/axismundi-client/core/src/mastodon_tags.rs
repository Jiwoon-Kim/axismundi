//! Hashtags as Mastodon web's hashtag menu, column header and "Followed Hashtags" read them: the tag itself with
//! whether the signed-in account follows it, following and unfollowing, and the list of followed tags.

use serde::Serialize;
use serde_json::Value;

use crate::Error;
use crate::mastodon::Client;
use crate::mastodon_admin::{Page, flag, id, text};
use crate::mastodon_timeline::tag_segment;

/// `REST::TagSerializer`: `name` is the tag's display name, `following` the signed-in account's.
#[derive(Clone, Debug, Serialize, PartialEq, Eq)]
#[serde(rename_all = "camelCase")]
pub struct Hashtag {
    pub id: String,
    pub name: String,
    pub url: String,
    pub following: bool,
}

pub fn hashtag(value: &Value) -> Hashtag {
    Hashtag { id: text(value, "id"), name: text(value, "name"), url: text(value, "url"), following: flag(value, "following") }
}

/// A write's answer and a read's are a Tag; anything else is not taken for one.
fn answered(value: Value) -> Result<Hashtag, Error> {
    if value.get("name").and_then(Value::as_str).is_none_or(str::is_empty) {
        return Err(Error::Shape("expected a hashtag".into()));
    }
    Ok(hashtag(&value))
}

/// `GET /api/v1/tags/:name`. The server answers 404 for a name it has never seen.
pub fn tag(client: &Client, name: &str) -> Result<Hashtag, Error> {
    answered(client.get(&format!("/api/v1/tags/{}", tag_segment(name)?))?)
}

/// `POST /api/v1/tags/:name/follow` or `/unfollow`, answered with the tag as it now stands.
pub fn follow(client: &Client, name: &str, follow: bool) -> Result<Hashtag, Error> {
    let action = if follow { "follow" } else { "unfollow" };
    answered(client.send("POST", &format!("/api/v1/tags/{}/{action}", tag_segment(name)?), &serde_json::json!({}))?)
}

/// `GET /api/v1/followed_tags`, the most recently followed first. The Link cursor is the follow's own id.
pub fn followed(client: &Client, max_id: Option<&str>) -> Result<Page<Hashtag>, Error> {
    let mut pairs = Vec::new();
    if let Some(max_id) = max_id { pairs.push(("max_id", id(max_id)?.to_owned())); }
    let (value, next) = client.get_list("/api/v1/followed_tags", &pairs)?;
    let rows = value.as_array().ok_or_else(|| Error::Shape("expected a list".into()))?;
    Ok(Page { items: rows.iter().map(hashtag).collect(), next })
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_tag_reads_its_display_name_and_following() {
        let value = serde_json::json!({"id": "7", "name": "WordPress", "url": "https://mastodon.social/tags/wordpress",
            "history": [], "following": true, "featuring": false});
        assert_eq!(answered(value).unwrap(), Hashtag { id: "7".into(), name: "WordPress".into(),
            url: "https://mastodon.social/tags/wordpress".into(), following: true });
        assert!(answered(serde_json::json!({"error": "Record not found"})).is_err(), "an error body is no tag");
    }
}
