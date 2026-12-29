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
}
