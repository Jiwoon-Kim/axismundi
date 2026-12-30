//! Lists of accounts as Mastodon web shows them: who follows an account and whom it follows, with the signed-in
//! account's relationship to each one read alongside.

use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::Error;
use crate::mastodon::Client;
use crate::mastodon_admin::{count, flag, id, some};
use crate::mastodon_timeline::{Author, author};

/// One row of an account list: what Mastodon web's `AccountListItem` shows besides the name (followers, posts, last
/// active, the first verified link).
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ListedAccount {
    pub account: Author,
    pub statuses_count: u64,
    /// A date (`YYYY-MM-DD`), as the server gives it; None when the account has not posted.
    pub last_status_at: Option<String>,
    /// The value (HTML, a link) of the first profile field the server verified.
    pub verified: Option<String>,
}

#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct AccountPage {
    pub items: Vec<ListedAccount>,
    /// `max_id` of the page below, from the Link header; None at the end.
    pub next: Option<String>,
}

/// Which list of an account.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum Follows {
    Followers,
    Following,
}

/// The signed-in account's relationship to another (`GET /api/v1/accounts/relationships`, and what follow and
/// unfollow answer): the part the lists and the follow button read.
#[derive(Clone, Debug, Default, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Relationship {
    pub id: String,
    pub following: bool,
    pub requested: bool,
    pub followed_by: bool,
    pub blocked_by: bool,
    pub blocking: bool,
    pub muting: bool,
}

/// `GET /api/v1/accounts/:id/followers` or `.../following`, newest first; `max_id` continues below the last page.
pub fn follows(client: &Client, account_id: &str, which: Follows, max_id: Option<&str>) -> Result<AccountPage, Error> {
    let list = match which { Follows::Followers => "followers", Follows::Following => "following" };
    let mut pairs = Vec::new();
    if let Some(max_id) = max_id { pairs.push(("max_id", id(max_id)?.to_owned())); }
    let (value, next) = client.get_list(&format!("/api/v1/accounts/{}/{list}", id(account_id)?), &pairs)?;
    let rows = value.as_array().ok_or_else(|| Error::Shape("expected a list".into()))?;
    Ok(AccountPage { items: rows.iter().map(listed).collect(), next })
}

/// Relationships to these accounts, in one request. An empty list asks nothing.
pub fn relationships(client: &Client, ids: &[String]) -> Result<Vec<Relationship>, Error> {
    if ids.is_empty() { return Ok(Vec::new()); }
    let pairs = ids.iter().map(|raw| id(raw).map(|digits| ("id[]", digits.to_owned()))).collect::<Result<Vec<_>, _>>()?;
    let (value, _) = client.get_list("/api/v1/accounts/relationships", &pairs)?;
    let rows = value.as_array().ok_or_else(|| Error::Shape("expected a list".into()))?;
    Ok(rows.iter().map(relationship).collect())
}

/// `POST /api/v1/accounts/:id/follow`: follows the account, or asks to when it is locked. The server's answer is
/// the relationship as it now is (`requested` for a locked or remote account until it accepts).
pub fn follow(client: &Client, account_id: &str) -> Result<Relationship, Error> {
    answered(client.send("POST", &format!("/api/v1/accounts/{}/follow", id(account_id)?), &serde_json::json!({}))?)
}

/// `POST /api/v1/accounts/:id/unfollow`: stops following, or withdraws a request not yet accepted.
pub fn unfollow(client: &Client, account_id: &str) -> Result<Relationship, Error> {
    answered(client.send("POST", &format!("/api/v1/accounts/{}/unfollow", id(account_id)?), &serde_json::json!({}))?)
}

/// A write's answer is a Relationship; anything else is not taken for one.
fn answered(value: Value) -> Result<Relationship, Error> {
    if value.get("id").and_then(Value::as_str).is_none_or(str::is_empty) {
        return Err(Error::Shape("expected a relationship".into()));
    }
    Ok(relationship(&value))
}

pub fn listed(value: &Value) -> ListedAccount {
    ListedAccount {
        account: author(value),
        statuses_count: count(value, "statuses_count"),
        last_status_at: some(value, "last_status_at"),
        verified: value.get("fields").and_then(Value::as_array)
            .and_then(|fields| fields.iter().find(|field| some(field, "verified_at").is_some()))
            .and_then(|field| some(field, "value")),
    }
}

fn relationship(value: &Value) -> Relationship {
    Relationship {
        id: value.get("id").and_then(Value::as_str).unwrap_or_default().to_owned(),
        following: flag(value, "following"),
        requested: flag(value, "requested"),
        followed_by: flag(value, "followed_by"),
        blocked_by: flag(value, "blocked_by"),
        blocking: flag(value, "blocking"),
        muting: flag(value, "muting"),
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn a_listed_account_keeps_its_counts_and_first_verified_link() {
        let row = listed(&json!({
            "id": "7", "acct": "bob@example.org", "username": "bob", "display_name": "Bob",
            "followers_count": 5936, "statuses_count": 12, "last_status_at": "2026-12-28",
            "fields": [
                {"name": "Site", "value": "<a href=\"https://a.example\">a.example</a>", "verified_at": null},
                {"name": "Blog", "value": "<a href=\"https://b.example\">b.example</a>", "verified_at": "2026-01-01T00:00:00.000Z"},
            ],
        }));
        assert_eq!(row.account.followers_count, 5936);
        assert_eq!(row.statuses_count, 12);
        assert_eq!(row.last_status_at.as_deref(), Some("2026-12-28"));
        assert!(row.verified.unwrap().contains("b.example"));
        let quiet = listed(&json!({"id": "8", "acct": "c", "username": "c", "display_name": "", "last_status_at": null}));
        assert_eq!(quiet.last_status_at, None);
        assert_eq!(quiet.verified, None);
    }

    #[test]
    fn a_relationship_reads_the_flags_the_lists_use() {
        let read = relationship(&json!({"id": "7", "following": true, "followed_by": false, "requested": false, "blocked_by": true}));
        assert!(read.following && read.blocked_by && !read.followed_by && !read.requested);
        assert!(!read.blocking && !read.muting);
    }

    #[test]
    fn a_write_answers_a_relationship_or_is_refused() {
        let read = answered(json!({"id": "7", "following": false, "requested": true})).unwrap();
        assert!(read.requested && !read.following);
        assert!(answered(json!({})).is_err());
        assert!(answered(json!({"error": "Record not found"})).is_err());
    }
}
