//! Mastodon administration, read only: accounts and reports (docs/DESIGN-MASTODON-CONNECTION.md).
//!
//! Each call is one named route of the catalogue (`USED_ROUTES`). They need a token with
//! `admin:read` and a role that allows the area; the server answers 403 otherwise, and the caller
//! closes only that area. Nothing here acts on an account or a report.

use serde::Serialize;
use serde_json::Value;

use crate::Error;
use crate::mastodon::Client;

/// One page of a list, and the cursor of the next one when there is more.
#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Page<T> {
    pub items: Vec<T>,
    /// `max_id` for the next page.
    pub next: Option<String>,
}

/// An account as a list or a report names it.
#[derive(Clone, Debug, Default, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct AccountRef {
    pub id: String,
    pub acct: String,
    pub display_name: String,
    pub avatar: Option<String>,
}

/// `Admin::Account`: an account with what only moderators see.
#[derive(Clone, Debug, Default, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct AdminAccount {
    pub id: String,
    pub username: String,
    /// Null for a local account.
    pub domain: Option<String>,
    pub account: AccountRef,
    pub url: Option<String>,
    pub email: Option<String>,
    pub ip: Option<String>,
    pub locale: Option<String>,
    pub created_at: String,
    /// The role's name; none for the everyone role, which has an empty name.
    pub role: Option<String>,
    pub confirmed: bool,
    pub approved: bool,
    pub disabled: bool,
    pub silenced: bool,
    pub suspended: bool,
    pub sensitized: bool,
    pub statuses_count: u64,
    pub followers_count: u64,
    pub following_count: u64,
    /// The profile note as plain text.
    pub note: String,
    pub invite_request: Option<String>,
}

/// A reported post, as plain text.
#[derive(Clone, Debug, Default, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ReportedStatus {
    pub id: String,
    pub text: String,
    pub url: Option<String>,
    pub created_at: String,
    pub spoiler: String,
    pub media: usize,
}

/// `Admin::Report`.
#[derive(Clone, Debug, Default, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct AdminReport {
    pub id: String,
    /// spam, legal, violation, other, …
    pub category: String,
    pub comment: String,
    pub action_taken: bool,
    pub action_taken_at: Option<String>,
    pub forwarded: bool,
    pub created_at: String,
    pub updated_at: String,
    pub reporter: AccountRef,
    pub target: AccountRef,
    pub assigned: Option<AccountRef>,
    pub statuses: Vec<ReportedStatus>,
    /// The texts of the server rules the report cites.
    pub rules: Vec<String>,
}

/// Which accounts to list (`GET /api/v2/admin/accounts`).
#[derive(Clone, Debug, Default)]
pub struct AccountQuery {
    /// "local" or "remote"; anything else is left out.
    pub origin: Option<String>,
    /// "active", "pending", "disabled", "silenced" or "suspended"; anything else is left out.
    pub status: Option<String>,
    /// Matches the username.
    pub username: Option<String>,
    pub max_id: Option<String>,
}

const ORIGINS: &[&str] = &["local", "remote"];
const STATUSES: &[&str] = &["active", "pending", "disabled", "silenced", "suspended"];
const PAGE: &str = "40";

pub(crate) fn text(value: &Value, key: &str) -> String {
    value.get(key).and_then(Value::as_str).unwrap_or_default().to_owned()
}

pub(crate) fn some(value: &Value, key: &str) -> Option<String> {
    value.get(key).and_then(Value::as_str).filter(|text| !text.is_empty()).map(str::to_owned)
}

pub(crate) fn flag(value: &Value, key: &str) -> bool {
    value.get(key).and_then(Value::as_bool).unwrap_or(false)
}

pub(crate) fn count(value: &Value, key: &str) -> u64 {
    value.get(key).and_then(Value::as_u64).unwrap_or(0)
}

/// An id Mastodon issues: digits only, so it can sit in a path.
pub(crate) fn id(raw: &str) -> Result<&str, Error> {
    if !raw.is_empty() && raw.bytes().all(|byte| byte.is_ascii_digit()) {
        Ok(raw)
    } else {
        Err(Error::Shape("Mastodon ids are digits".into()))
    }
}

/// HTML from the server as plain text: paragraphs and line breaks kept, tags and markup dropped.
pub fn plain_text(html: &str) -> String {
    let marked = html.replace("<br>", "\n").replace("<br/>", "\n").replace("<br />", "\n").replace("</p>", "\n\n");
    let fragment = scraper::Html::parse_fragment(&marked);
    fragment.root_element().text().collect::<String>().trim().to_owned()
}

fn account_ref(value: &Value) -> AccountRef {
    AccountRef { id: text(value, "id"), acct: text(value, "acct"), display_name: text(value, "display_name"), avatar: some(value, "avatar") }
}

pub fn admin_account(value: &Value) -> AdminAccount {
    let account = value.get("account").cloned().unwrap_or(Value::Null);
    AdminAccount {
        id: text(value, "id"),
        username: text(value, "username"),
        domain: some(value, "domain"),
        account: account_ref(&account),
        url: some(&account, "url"),
        email: some(value, "email"),
        ip: some(value, "ip"),
        locale: some(value, "locale"),
        created_at: text(value, "created_at"),
        role: value.get("role").and_then(|role| some(role, "name")),
        confirmed: flag(value, "confirmed"),
        approved: flag(value, "approved"),
        disabled: flag(value, "disabled"),
        silenced: flag(value, "silenced"),
        suspended: flag(value, "suspended"),
        sensitized: flag(value, "sensitized"),
        statuses_count: count(&account, "statuses_count"),
        followers_count: count(&account, "followers_count"),
        following_count: count(&account, "following_count"),
        note: plain_text(&text(&account, "note")),
        invite_request: some(value, "invite_request"),
    }
}

pub fn admin_report(value: &Value) -> AdminReport {
    let target = |key: &str| value.get(key).filter(|value| !value.is_null()).map(|value| account_ref(value.get("account").unwrap_or(value)));
    let list = |key: &str| value.get(key).and_then(Value::as_array).cloned().unwrap_or_default();
    AdminReport {
        id: text(value, "id"),
        category: text(value, "category"),
        comment: text(value, "comment"),
        action_taken: flag(value, "action_taken"),
        action_taken_at: some(value, "action_taken_at"),
        forwarded: flag(value, "forwarded"),
        created_at: text(value, "created_at"),
        updated_at: text(value, "updated_at"),
        reporter: target("account").unwrap_or_default(),
        target: target("target_account").unwrap_or_default(),
        assigned: target("assigned_account"),
        statuses: list("statuses").iter().map(|status| ReportedStatus {
            id: text(status, "id"),
            text: plain_text(&text(status, "content")),
            url: some(status, "url"),
            created_at: text(status, "created_at"),
            spoiler: text(status, "spoiler_text"),
            media: status.get("media_attachments").and_then(Value::as_array).map_or(0, Vec::len),
        }).collect(),
        rules: list("rules").iter().map(|rule| text(rule, "text")).collect(),
    }
}

fn items<T>(value: Value, each: fn(&Value) -> T) -> Result<Vec<T>, Error> {
    value.as_array().map(|list| list.iter().map(each).collect()).ok_or_else(|| Error::Shape("expected a list".into()))
}

/// `GET /api/v2/admin/accounts`.
pub fn accounts(client: &Client, query: &AccountQuery) -> Result<Page<AdminAccount>, Error> {
    let mut pairs = vec![("limit", PAGE.to_owned())];
    let pick = |value: &Option<String>, allowed: &[&str]| value.clone().filter(|value| allowed.contains(&value.as_str()));
    if let Some(origin) = pick(&query.origin, ORIGINS) { pairs.push(("origin", origin)); }
    if let Some(status) = pick(&query.status, STATUSES) { pairs.push(("status", status)); }
    if let Some(username) = query.username.as_ref().map(|name| name.trim()).filter(|name| !name.is_empty()) {
        pairs.push(("username", username.to_owned()));
    }
    if let Some(max_id) = &query.max_id { pairs.push(("max_id", id(max_id)?.to_owned())); }
    let (value, next) = client.get_list("/api/v2/admin/accounts", &pairs)?;
    Ok(Page { items: items(value, admin_account)?, next })
}

/// `GET /api/v1/admin/accounts/:id`.
pub fn account(client: &Client, account_id: &str) -> Result<AdminAccount, Error> {
    Ok(admin_account(&client.get(&format!("/api/v1/admin/accounts/{}", id(account_id)?))?))
}

/// `GET /api/v1/admin/reports`: unresolved ones, or resolved ones with `resolved`.
pub fn reports(client: &Client, resolved: bool, max_id: Option<&str>) -> Result<Page<AdminReport>, Error> {
    let mut pairs = vec![("limit", PAGE.to_owned()), ("resolved", resolved.to_string())];
    if let Some(max_id) = max_id { pairs.push(("max_id", id(max_id)?.to_owned())); }
    let (value, next) = client.get_list("/api/v1/admin/reports", &pairs)?;
    Ok(Page { items: items(value, admin_report)?, next })
}

/// `GET /api/v1/admin/reports/:id`.
pub fn report(client: &Client, report_id: &str) -> Result<AdminReport, Error> {
    Ok(admin_report(&client.get(&format!("/api/v1/admin/reports/{}", id(report_id)?))?))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn html_becomes_text_with_its_breaks() {
        assert_eq!(plain_text("<p>One <a href=\"x\">link</a></p><p>Two<br>three &amp; four</p>"), "One link\n\nTwo\nthree & four");
    }

    #[test]
    fn a_path_id_is_digits_only() {
        assert!(id("117864380924659930").is_ok());
        for bad in ["", "1/../2", "12a", "1?x=2"] { assert!(id(bad).is_err(), "{bad}"); }
    }

    #[test]
    fn a_report_reads_its_accounts_and_posts() {
        let value: Value = serde_json::from_str(r#"{"id":"1","action_taken":false,"category":"other","comment":"c","forwarded":false,
            "created_at":"2026-12-28T17:52:03.492Z","updated_at":"2026-12-28T17:52:03.492Z",
            "account":{"id":"9","username":"alice","account":{"id":"9","acct":"alice","display_name":"Alice","avatar":"https://m.test/a.png"}},
            "target_account":{"id":"8","username":"moderator","account":{"id":"8","acct":"moderator","display_name":""}},
            "assigned_account":null,"statuses":[{"id":"5","content":"<p>post</p>","url":"https://m.test/@moderator/5","created_at":"x","spoiler_text":"","media_attachments":[{}]}],
            "rules":[{"id":"1","text":"Be kind"}]}"#).unwrap();
        let report = admin_report(&value);
        assert_eq!((report.reporter.acct.as_str(), report.target.acct.as_str()), ("alice", "moderator"));
        assert_eq!(report.reporter.display_name, "Alice");
        assert!(report.assigned.is_none());
        assert_eq!((report.statuses[0].text.as_str(), report.statuses[0].media), ("post", 1));
        assert_eq!(report.rules, vec!["Be kind"]);
    }
}
