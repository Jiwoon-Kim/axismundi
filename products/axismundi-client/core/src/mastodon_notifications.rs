//! The signed-in account's notifications, read as Mastodon web reads them (5.0.4 `notifications_v2`):
//! `GET /api/v2/notifications`, grouped by the server, filtered by the server.
//!
//! The response lists groups and, beside them, the accounts and statuses the groups name by id. Each group here
//! carries its own copies, so the GUI never joins. Types this app does not know are kept as they came (`kind`) and
//! shown by name: the server may add types before this file learns them.

use serde::{Deserialize, Serialize};
use serde_json::Value;
use std::collections::HashMap;

use crate::Error;
use crate::mastodon::Client;
use crate::mastodon_admin::{count, id, some, text};
use crate::mastodon_timeline::{Author, Status, author, status};

/// Mastodon web's quick filter, without its advanced mode.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum NotificationFilter {
    All,
    Mentions,
}

/// Every type Mastodon 5.0.4 knows (`allNotificationTypes`). "Mentions" excludes all of them but mentions and quotes.
const TYPES: [&str; 16] = [
    "follow", "follow_request", "favourite", "reblog", "mention", "quote", "poll", "status", "update",
    "admin.sign_up", "admin.report", "moderation_warning", "severed_relationships", "annual_report",
    "added_to_collection", "collection_update",
];

/// What the server folds into one group: likes and boosts of a post, and follows (Mastodon web's `group.follow`
/// setting is on by default).
const GROUPED: [&str; 3] = ["favourite", "reblog", "follow"];

/// One row of the list: a single notification, or several of one type the server folded together.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct NotificationGroup {
    /// The server's `group_key`, stable for a group across pages.
    pub key: String,
    /// The Mastodon type as given (`mention`, `favourite`, `admin.report`, ...).
    pub kind: String,
    /// How many notifications the group folds; the label says "and N others" from this, not from `accounts`.
    pub count: u64,
    /// Up to the server's sample (8 at most in Mastodon web), newest first. The first is who the label names.
    pub accounts: Vec<Author>,
    pub status: Option<Status>,
    /// `latest_page_notification_at`.
    pub at: Option<String>,
    /// `page_max_id`: the newest notification of the group on this page.
    pub page_max_id: Option<String>,
    pub report: Option<ReportNote>,
    /// `moderation_warning.action` (`none`, `disable`, `mark_statuses_as_sensitive`, ...).
    pub warning_action: Option<String>,
    pub severance: Option<Severance>,
    /// `annual_report.year`.
    pub annual_year: Option<String>,
    /// `collection.name`, for `added_to_collection` and `collection_update`.
    pub collection_name: Option<String>,
}

/// What an `admin.report` notification says about the report.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ReportNote {
    pub id: String,
    pub target: Author,
    /// `other`, `spam`, `legal`, `violation`.
    pub category: String,
    pub status_count: u64,
}

/// A `severed_relationships` event: follows that ended because of a block or a suspension.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Severance {
    /// `account_suspension`, `domain_block`, `user_domain_block`.
    pub kind: String,
    pub target_name: String,
    pub followers_count: u64,
    pub following_count: u64,
}

/// A page of groups and the cursor below it.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct NotificationPage {
    pub items: Vec<NotificationGroup>,
    /// `max_id` for the next page.
    pub next: Option<String>,
}

/// The query Mastodon web sends: the grouped types always, and the exclusions the filter asks for. "All" excludes
/// follow requests, as Mastodon web's default settings hide them there (they have their own screen).
fn query(filter: NotificationFilter, max_id: Option<&str>) -> Result<Vec<(&'static str, String)>, Error> {
    let mut pairs: Vec<(&'static str, String)> = GROUPED.iter().map(|kind| ("grouped_types[]", (*kind).to_owned())).collect();
    let excluded: Vec<&str> = match filter {
        NotificationFilter::All => vec!["follow_request"],
        // NON-STANDARD in the query only: `quoted_update` is not in Mastodon web's type list, so its query lets those
        // through and its column then drops them (filterNotificationsByAllowedTypes keeps mentions and quotes). Here
        // the server leaves them out, so a page holds what is shown.
        NotificationFilter::Mentions => TYPES.iter().copied().filter(|kind| !matches!(*kind, "mention" | "quote"))
            .chain(["quoted_update"]).collect(),
    };
    pairs.extend(excluded.into_iter().map(|kind| ("exclude_types[]", kind.to_owned())));
    if let Some(max_id) = max_id { pairs.push(("max_id", id(max_id)?.to_owned())); }
    Ok(pairs)
}

/// `GET /api/v2/notifications`, newest first; `max_id` continues below the last page.
pub fn notifications(client: &Client, filter: NotificationFilter, max_id: Option<&str>) -> Result<NotificationPage, Error> {
    let (value, next) = client.get_list("/api/v2/notifications", &query(filter, max_id)?)?;
    Ok(NotificationPage { items: groups(&value)?, next })
}

/// The groups of a v2 response, each with the accounts and status it names.
pub fn groups(value: &Value) -> Result<Vec<NotificationGroup>, Error> {
    let list = |key: &str| value.get(key).and_then(Value::as_array).cloned().unwrap_or_default();
    let accounts: HashMap<String, Value> = list("accounts").into_iter().map(|account| (text(&account, "id"), account)).collect();
    let statuses: HashMap<String, Value> = list("statuses").into_iter().map(|status| (text(&status, "id"), status)).collect();
    let rows = value.get("notification_groups").and_then(Value::as_array)
        .ok_or_else(|| Error::Shape("expected notification_groups".into()))?;
    Ok(rows.iter().map(|row| group(row, &accounts, &statuses)).collect())
}

fn group(row: &Value, accounts: &HashMap<String, Value>, statuses: &HashMap<String, Value>) -> NotificationGroup {
    let sample = row.get("sample_account_ids").and_then(Value::as_array).map(|ids| {
        ids.iter().filter_map(Value::as_str).filter_map(|id| accounts.get(id)).map(author).collect()
    }).unwrap_or_default();
    let report = row.get("report").filter(|report| report.is_object()).map(|report| ReportNote {
        id: text(report, "id"),
        target: report.get("target_account").map(author).unwrap_or_default(),
        category: text(report, "category"),
        status_count: report.get("status_ids").and_then(Value::as_array).map_or(0, |ids| ids.len() as u64),
    });
    let severance = row.get("event").filter(|event| event.is_object()).map(|event| Severance {
        kind: text(event, "type"),
        target_name: text(event, "target_name"),
        followers_count: count(event, "followers_count"),
        following_count: count(event, "following_count"),
    });
    NotificationGroup {
        key: text(row, "group_key"),
        kind: text(row, "type"),
        count: count(row, "notifications_count").max(1),
        accounts: sample,
        status: some(row, "status_id").and_then(|id| statuses.get(&id)).map(status),
        at: some(row, "latest_page_notification_at"),
        page_max_id: some(row, "page_max_id"),
        report,
        warning_action: row.get("moderation_warning").and_then(|warning| some(warning, "action")),
        severance,
        annual_year: row.get("annual_report").and_then(|report| {
            report.get("year").and_then(|year| year.as_str().map(str::to_owned).or_else(|| year.as_u64().map(|y| y.to_string())))
        }),
        collection_name: row.get("collection").and_then(|collection| some(collection, "name")),
    }
}

/// How many groups are newer than the account's read marker, counted by the server as the All list groups them
/// (`GET /api/v2/notifications/unread_count`; the server caps it at 100 by default).
pub fn unread_count(client: &Client) -> Result<u64, Error> {
    let mut pairs: Vec<(&'static str, String)> = GROUPED.iter().map(|kind| ("grouped_types[]", (*kind).to_owned())).collect();
    pairs.push(("exclude_types[]", "follow_request".to_owned()));
    let (value, _) = client.get_list("/api/v2/notifications/unread_count", &pairs)?;
    Ok(count(&value, "count"))
}

/// The account's read marker for notifications (`GET /api/v1/markers`): the newest notification id it has read.
/// One per account, so every app signed in to it shares it.
pub fn read_marker(client: &Client) -> Result<Option<String>, Error> {
    let (value, _) = client.get_list("/api/v1/markers", &[("timeline[]", "notifications".to_owned())])?;
    Ok(value.get("notifications").and_then(|marker| some(marker, "last_read_id")))
}

/// Sets the read marker to `last_read_id` (`POST /api/v1/markers`), as Mastodon web's "Mark all as read", and returns
/// the marker the server now holds. The server takes the value as given, older or not (Api::V1::MarkersController
/// `update!`): keeping it moving forward is the caller's part, as Mastodon web sends only a newer id.
pub fn mark_read(client: &Client, last_read_id: &str) -> Result<Option<String>, Error> {
    let body = serde_json::json!({"notifications": {"last_read_id": id(last_read_id)?}});
    let value = client.send("POST", "/api/v1/markers", &body)?;
    Ok(value.get("notifications").and_then(|marker| some(marker, "last_read_id")))
}

/// The account's notification policy (`GET /api/v2/notifications/policy`): what happens to notifications from each
/// kind of sender, and how many wait in the filtered inbox.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Policy {
    /// `accept`, `filter` or `drop`, for each field Mastodon 5.0.4 has.
    pub for_not_following: String,
    pub for_not_followers: String,
    pub for_new_accounts: String,
    pub for_private_mentions: String,
    pub for_limited_accounts: String,
    pub for_bots: String,
    pub pending_requests_count: u64,
    pub pending_notifications_count: u64,
}

fn policy_from(value: &Value) -> Policy {
    let summary = value.get("summary").cloned().unwrap_or(Value::Null);
    Policy {
        for_not_following: text(value, "for_not_following"),
        for_not_followers: text(value, "for_not_followers"),
        for_new_accounts: text(value, "for_new_accounts"),
        for_private_mentions: text(value, "for_private_mentions"),
        for_limited_accounts: text(value, "for_limited_accounts"),
        for_bots: text(value, "for_bots"),
        pending_requests_count: count(&summary, "pending_requests_count"),
        pending_notifications_count: count(&summary, "pending_notifications_count"),
    }
}

pub fn policy(client: &Client) -> Result<Policy, Error> {
    Ok(policy_from(&client.get("/api/v2/notifications/policy")?))
}

/// One field of the policy, as the GUI names it.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum PolicyField { ForNotFollowing, ForNotFollowers, ForNewAccounts, ForPrivateMentions, ForLimitedAccounts, ForBots }

impl PolicyField {
    fn key(self) -> &'static str {
        match self {
            Self::ForNotFollowing => "for_not_following",
            Self::ForNotFollowers => "for_not_followers",
            Self::ForNewAccounts => "for_new_accounts",
            Self::ForPrivateMentions => "for_private_mentions",
            Self::ForLimitedAccounts => "for_limited_accounts",
            Self::ForBots => "for_bots",
        }
    }
}

/// Changes one field (`PUT /api/v2/notifications/policy`, as Mastodon web sends it) and returns the policy now held.
pub fn set_policy(client: &Client, field: PolicyField, value: &str) -> Result<Policy, Error> {
    if !matches!(value, "accept" | "filter" | "drop") {
        return Err(Error::Shape("a policy is accept, filter or drop".into()));
    }
    let mut body = serde_json::Map::new();
    body.insert(field.key().to_owned(), Value::String(value.to_owned()));
    Ok(policy_from(&client.send("PUT", "/api/v2/notifications/policy", &Value::Object(body))?))
}

/// A sender whose notifications wait in the filtered inbox (`GET /api/v1/notifications/requests`).
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct NotificationRequest {
    pub id: String,
    pub account: Author,
    /// The sender is limited by a moderator (Mastodon's account `limited`), which is why it was filtered.
    pub limited: bool,
    pub count: u64,
    pub last_status: Option<Status>,
}

#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct RequestPage {
    pub items: Vec<NotificationRequest>,
    pub next: Option<String>,
}

/// Whether the notifications of accepted requests have joined the list (`GET /api/v1/notifications/requests/merged`).
/// The server merges them in a background job; this is false while one is still running for the account.
pub fn requests_merged(client: &Client) -> Result<bool, Error> {
    merged_from(&client.get("/api/v1/notifications/requests/merged")?)
}

fn merged_from(value: &Value) -> Result<bool, Error> {
    value.get("merged").and_then(Value::as_bool).ok_or_else(|| Error::Shape("expected merged".into()))
}

pub fn requests(client: &Client, max_id: Option<&str>) -> Result<RequestPage, Error> {
    let mut pairs = Vec::new();
    if let Some(max_id) = max_id { pairs.push(("max_id", id(max_id)?.to_owned())); }
    let (value, next) = client.get_list("/api/v1/notifications/requests", &pairs)?;
    let rows = value.as_array().ok_or_else(|| Error::Shape("expected a list".into()))?;
    Ok(RequestPage { items: rows.iter().map(request_from).collect(), next })
}

fn request_from(value: &Value) -> NotificationRequest {
    NotificationRequest {
        id: text(value, "id"),
        account: value.get("account").map(author).unwrap_or_default(),
        limited: value.get("account").and_then(|account| account.get("limited")).and_then(Value::as_bool).unwrap_or(false),
        // A string in Mastodon's serializer (it may be capped as "99+"), a number elsewhere.
        count: value.get("notifications_count").and_then(|n| n.as_u64().or_else(|| n.as_str().and_then(|s| s.trim_end_matches('+').parse().ok()))).unwrap_or(0),
        last_status: value.get("last_status").filter(|status| status.is_object()).map(status),
    }
}

/// One request, as Mastodon web reads it when its page opens (`GET /api/v1/notifications/requests/:id`).
pub fn request(client: &Client, request_id: &str) -> Result<NotificationRequest, Error> {
    Ok(request_from(&client.get(&format!("/api/v1/notifications/requests/{}", id(request_id)?))?))
}

/// Accepts or dismisses requests, as Mastodon web: one by its own path, several by the batch path.
pub fn decide_requests(client: &Client, ids: &[String], accept: bool) -> Result<(), Error> {
    let verb = if accept { "accept" } else { "dismiss" };
    match ids {
        [] => Ok(()),
        [one] => client.send("POST", &format!("/api/v1/notifications/requests/{}/{verb}", id(one)?), &serde_json::json!({})).map(|_| ()),
        many => {
            for one in many { id(one)?; }
            client.send("POST", &format!("/api/v1/notifications/requests/{verb}"), &serde_json::json!({"id": many})).map(|_| ())
        }
    }
}

/// The notifications a filtered sender sent, as Mastodon web reads them for one request
/// (`GET /api/v1/notifications?account_id=`, ungrouped). Each becomes a group of one.
pub fn request_notifications(client: &Client, account_id: &str, max_id: Option<&str>) -> Result<NotificationPage, Error> {
    let mut pairs = vec![("account_id", id(account_id)?.to_owned())];
    if let Some(max_id) = max_id { pairs.push(("max_id", id(max_id)?.to_owned())); }
    let (value, next) = client.get_list("/api/v1/notifications", &pairs)?;
    let rows = value.as_array().ok_or_else(|| Error::Shape("expected a list".into()))?;
    Ok(NotificationPage { items: rows.iter().map(ungrouped).collect(), next })
}

/// A v1 notification, which carries its account and status itself, as a group of one.
pub fn ungrouped(row: &Value) -> NotificationGroup {
    let mut accounts = HashMap::new();
    let mut statuses = HashMap::new();
    if let Some(account) = row.get("account") { accounts.insert(text(account, "id"), account.clone()); }
    if let Some(status) = row.get("status").filter(|status| status.is_object()) { statuses.insert(text(status, "id"), status.clone()); }
    let mut shaped = row.clone();
    if let Some(object) = shaped.as_object_mut() {
        let key = format!("ungrouped-{}", text(row, "id"));
        object.insert("group_key".into(), Value::String(key));
        object.insert("notifications_count".into(), Value::from(1));
        object.insert("sample_account_ids".into(), serde_json::json!([row.get("account").map(|a| text(a, "id")).unwrap_or_default()]));
        if let Some(status) = row.get("status").filter(|status| status.is_object()) { object.insert("status_id".into(), Value::String(text(status, "id"))); }
        object.insert("latest_page_notification_at".into(), row.get("created_at").cloned().unwrap_or(Value::Null));
        object.insert("page_max_id".into(), row.get("id").cloned().unwrap_or(Value::Null));
    }
    group(&shaped, &accounts, &statuses)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn sample() -> Value {
        serde_json::from_str(include_str!("../data/samples/mastodon-notifications.json")).unwrap()
    }

    #[test]
    fn the_filters_send_what_mastodon_web_sends() {
        let all = query(NotificationFilter::All, None).unwrap();
        let grouped: Vec<_> = all.iter().filter(|(key, _)| *key == "grouped_types[]").map(|(_, v)| v.as_str()).collect();
        assert_eq!(grouped, ["favourite", "reblog", "follow"]);
        let excluded = |pairs: &[(&str, String)]| pairs.iter().filter(|(key, _)| *key == "exclude_types[]").map(|(_, v)| v.clone()).collect::<Vec<_>>();
        assert_eq!(excluded(&all), ["follow_request"]);
        let mentions = query(NotificationFilter::Mentions, Some("123")).unwrap();
        let left: Vec<_> = TYPES.iter().filter(|kind| !excluded(&mentions).contains(&kind.to_string())).collect();
        assert_eq!(left, [&"mention", &"quote"]);
        assert!(excluded(&mentions).contains(&"quoted_update".to_owned()));
        assert!(mentions.contains(&("max_id", "123".to_owned())));
        assert!(query(NotificationFilter::All, Some("12a")).is_err());
    }

    #[test]
    fn groups_carry_their_accounts_and_status() {
        let rows = groups(&sample()).unwrap();
        let liked = rows.iter().find(|row| row.kind == "favourite").unwrap();
        assert_eq!(liked.count, 3);
        assert_eq!(liked.accounts.iter().map(|a| a.id.as_str()).collect::<Vec<_>>(), ["2", "3"]);
        assert_eq!(liked.status.as_ref().unwrap().id, "100");
        let mention = rows.iter().find(|row| row.kind == "mention").unwrap();
        assert_eq!(mention.count, 1);
        assert_eq!(mention.status.as_ref().unwrap().id, "101");
        let follow = rows.iter().find(|row| row.kind == "follow").unwrap();
        assert!(follow.status.is_none());
        let report = rows.iter().find(|row| row.kind == "admin.report").unwrap().report.as_ref().unwrap();
        assert_eq!((report.target.acct.as_str(), report.category.as_str(), report.status_count), ("spammer@elsewhere.example", "spam", 2));
        // A type this file does not know stays, by its name.
        assert!(rows.iter().any(|row| row.kind == "something_new"));
    }

    #[test]
    fn merged_reads_the_flag_and_refuses_another_shape() {
        assert!(merged_from(&serde_json::json!({"merged": true})).unwrap());
        assert!(!merged_from(&serde_json::json!({"merged": false})).unwrap());
        assert!(merged_from(&serde_json::json!({})).is_err());
    }

    #[test]
    fn a_v1_notification_becomes_a_group_of_one() {
        let row = serde_json::json!({"id": "77", "type": "mention", "created_at": "2026-12-29T11:00:00.000Z",
            "account": sample()["accounts"][1], "status": sample()["statuses"][1]});
        let group = ungrouped(&row);
        assert_eq!((group.key.as_str(), group.count, group.page_max_id.as_deref()), ("ungrouped-77", 1, Some("77")));
        assert_eq!(group.accounts[0].id, "2");
        assert_eq!(group.status.unwrap().id, "101");
    }

    #[test]
    fn a_request_reads_a_capped_count_and_a_policy_its_summary() {
        let request = request_from(&serde_json::json!({"id": "5", "notifications_count": "99+", "account": sample()["accounts"][2]}));
        assert_eq!((request.id.as_str(), request.count, request.account.acct.as_str()), ("5", 99, "bo@elsewhere.example"));
        assert!(!request.limited);
        let mut account = sample()["accounts"][2].clone();
        account["limited"] = Value::Bool(true);
        assert!(request_from(&serde_json::json!({"id": "6", "notifications_count": "1", "account": account})).limited);
        let policy = policy_from(&serde_json::json!({"for_not_following": "accept", "for_bots": "filter",
            "summary": {"pending_requests_count": 1, "pending_notifications_count": 3}}));
        assert_eq!((policy.for_bots.as_str(), policy.pending_requests_count, policy.pending_notifications_count), ("filter", 1, 3));
    }
}
