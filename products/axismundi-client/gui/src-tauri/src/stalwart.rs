//! Native commands for Stalwart's management extension (`urn:stalwart:jmap`), read-only.
//!
//! Online only, JMAP only. Which sections a user sees is the server's answer per method
//! (`forbidden` or not), not a guess from the Session: Stalwart advertises the capability to
//! every user. Secrets never cross into the GUI: credentials are not even requested.
use std::collections::BTreeMap;

use axismundi_client_core::jmap::{Session, stalwart::{self, Object, Section}};
use serde::Serialize;
use serde_json::Value;

use crate::connection::{Active, Connection};

#[derive(Debug, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct SettingsRow {
    description: Option<String>,
    locale: Option<String>,
    time_zone: Option<String>,
    encryption_at_rest: Option<String>,
}

/// Inherit, Merge or Replace, and the permissions the Account itself turns on or off.
#[derive(Debug, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct Permissions {
    mode: Option<String>,
    enabled: Vec<String>,
    disabled: Vec<String>,
}

#[derive(Debug, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct AccountRow {
    id: String,
    name: String,
    email_address: Option<String>,
    /// `User` or `Group`.
    kind: Option<String>,
    description: Option<String>,
    /// `Default`, `Admin`, `Custom`… as Stalwart names it.
    role_kind: Option<String>,
    role_ids: Vec<String>,
    permissions: Permissions,
    /// Quota name to limit, as the server returned it; numbers only.
    quotas: BTreeMap<String, u64>,
    used_disk_quota: Option<u64>,
    member_group_ids: Vec<String>,
    aliases: Vec<String>,
    created_at: Option<String>,
    locale: Option<String>,
}

#[derive(Debug, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct RoleRow {
    id: String,
    description: String,
    role_ids: Vec<String>,
    enabled_permissions: Vec<String>,
    disabled_permissions: Vec<String>,
}

#[derive(Debug, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct Rows<T> {
    items: Vec<T>,
    position: u64,
    total: Option<u64>,
    more: bool,
}

/// One more page of a list, for `stalwart_page`.
#[derive(Debug, PartialEq, Serialize)]
#[serde(untagged)]
pub(crate) enum Page {
    Accounts(Rows<AccountRow>),
    Roles(Rows<RoleRow>),
}

#[derive(Debug, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct Overview {
    account_id: String,
    settings: Section<SettingsRow>,
    accounts: Section<Rows<AccountRow>>,
    roles: Section<Rows<RoleRow>>,
}

fn text(value: &Value, key: &str) -> Option<String> {
    value[key].as_str().map(str::to_owned)
}

/// Stalwart writes sets as `{id: true}` maps.
fn set(value: &Value) -> Vec<String> {
    value.as_object().into_iter().flatten().filter(|(_, on)| on.as_bool() == Some(true)).map(|(id, _)| id.clone()).collect()
}

fn settings_row(value: Value) -> SettingsRow {
    SettingsRow {
        description: text(&value, "description"),
        locale: text(&value, "locale"),
        time_zone: text(&value, "timeZone"),
        encryption_at_rest: text(&value["encryptionAtRest"], "@type"),
    }
}

fn account_row(value: &Value) -> Option<AccountRow> {
    Some(AccountRow {
        id: value["id"].as_str()?.to_owned(),
        name: text(value, "name").unwrap_or_default(),
        email_address: text(value, "emailAddress"),
        kind: text(value, "@type"),
        description: text(value, "description"),
        role_kind: text(&value["roles"], "@type"),
        role_ids: set(&value["roles"]["roleIds"]),
        permissions: Permissions {
            mode: text(&value["permissions"], "@type"),
            enabled: set(&value["permissions"]["enabledPermissions"]),
            disabled: set(&value["permissions"]["disabledPermissions"]),
        },
        quotas: value["quotas"].as_object().into_iter().flatten()
            .filter_map(|(name, limit)| Some((name.clone(), limit.as_u64()?))).collect(),
        used_disk_quota: value["usedDiskQuota"].as_u64(),
        member_group_ids: set(&value["memberGroupIds"]),
        aliases: value["aliases"].as_object().into_iter().flatten()
            .filter_map(|(_, alias)| alias["name"].as_str().map(str::to_owned)).collect(),
        created_at: text(value, "createdAt"),
        locale: text(value, "locale"),
    })
}

fn role_row(value: &Value) -> Option<RoleRow> {
    Some(RoleRow {
        id: value["id"].as_str()?.to_owned(),
        description: text(value, "description").unwrap_or_default(),
        role_ids: set(&value["roleIds"]),
        enabled_permissions: set(&value["enabledPermissions"]),
        disabled_permissions: set(&value["disabledPermissions"]),
    })
}

fn section<A, B>(section: Section<A>, map: impl FnOnce(A) -> B) -> Section<B> {
    match section {
        Section::Allowed(value) => Section::Allowed(map(value)),
        Section::Forbidden => Section::Forbidden,
        Section::Failed { error } => Section::Failed { error },
    }
}

fn rows<T>(listing: stalwart::Listing, row: impl Fn(&Value) -> Option<T>) -> Rows<T> {
    Rows { items: listing.items.iter().filter_map(row).collect(), position: listing.position, total: listing.total, more: listing.more }
}

fn overview(account: &str, raw: stalwart::Overview) -> Overview {
    Overview {
        account_id: account.to_owned(),
        settings: section(raw.settings, settings_row),
        accounts: section(raw.accounts, |listing| rows(listing, account_row)),
        roles: section(raw.roles, |listing| rows(listing, role_row)),
    }
}

async fn run<T: Send + 'static>(
    state: tauri::State<'_, Connection>,
    connection_id: u32,
    work: impl FnOnce(&Active, &Session, &str) -> Result<T, String> + Send + 'static,
) -> Result<T, String> {
    let active = state.current(connection_id)?;
    let original = std::sync::Arc::clone(&active);
    let session = active.stalwart_session.clone().ok_or("Stalwart management is not available on this connection.")?;
    // The same choice the connection summary showed the GUI; decided in core, never here.
    let account = stalwart::management_account(&session).ok_or("No Account for Stalwart management.")?.to_owned();
    let value = tauri::async_runtime::spawn_blocking(move || work(&active, &session, &account))
        .await
        .map_err(|_| "Stalwart command did not complete.")?;
    if !std::sync::Arc::ptr_eq(&original, &state.current(connection_id)?) {
        return Err("JMAP Session changed during the Stalwart request.".into());
    }
    value
}

#[tauri::command]
pub(crate) async fn stalwart_overview(state: tauri::State<'_, Connection>, connection_id: u32) -> Result<Overview, String> {
    run(state, connection_id, |active, session, account| {
        active.client.stalwart_overview(session, account).map(|raw| overview(account, raw)).map_err(|e| e.to_string())
    })
    .await
}

#[tauri::command]
pub(crate) async fn stalwart_page(
    state: tauri::State<'_, Connection>,
    connection_id: u32,
    object: Object,
    position: u64,
) -> Result<Section<Page>, String> {
    run(state, connection_id, move |active, session, account| {
        let raw = active.client.stalwart_page(session, account, object, position).map_err(|e| e.to_string())?;
        Ok(match object {
            Object::Account => section(raw, |listing| Page::Accounts(rows(listing, account_row))),
            Object::Role => section(raw, |listing| Page::Roles(rows(listing, role_row))),
        })
    })
    .await
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    // Shapes measured on the local Stalwart (2026-12-28), trimmed. The admin sees all three
    // sections; the second overview is alice's, refused both management lists.
    #[test]
    fn stalwart_fixture_matches_the_ipc_contract() {
        let admin = stalwart::Overview {
            settings: Section::Allowed(json!({"id": "singleton", "description": "System administrator", "locale": "ko-KR",
                "timeZone": null, "encryptionAtRest": {"@type": "Disabled"}})),
            accounts: Section::Allowed(stalwart::Listing {
                items: vec![
                    json!({"id": "c", "name": "alice", "@type": "User", "emailAddress": "alice@example.org",
                        "description": "Axismundi local mail interop Alice", "createdAt": "2026-11-19T09:48:08Z",
                        "memberGroupIds": {"d": true}, "roles": {"@type": "Custom", "roleIds": {"b": true, "c": true}},
                        "permissions": {"@type": "Inherit"}, "quotas": {}, "usedDiskQuota": 28208703, "locale": "en-US",
                        "aliases": {"0": {"enable": true, "name": "alice.work", "domainId": "b", "description": null}}}),
                    json!({"id": "d", "name": "team", "@type": "Group", "emailAddress": "team@example.org",
                        "roles": {"@type": "Default"}, "permissions": {"@type": "Merge",
                        "enabledPermissions": {"emailSend": true}, "disabledPermissions": {"emailReceive": true}},
                        "quotas": {"maxDiskQuota": 1073741824}, "usedDiskQuota": 861}),
                ],
                position: 0,
                total: Some(3),
                more: true,
            }),
            roles: Section::Allowed(stalwart::Listing {
                items: vec![json!({"id": "b", "description": "User", "roleIds": {},
                    "enabledPermissions": {"authenticate": true, "emailSend": true}, "disabledPermissions": {}})],
                position: 0,
                total: Some(4),
                more: true,
            }),
        };
        let alice = stalwart::Overview {
            settings: Section::Allowed(json!({"id": "singleton", "locale": "en-US", "encryptionAtRest": {"@type": "Disabled"}})),
            accounts: Section::Forbidden,
            roles: Section::Forbidden,
        };
        let fixture: Value = serde_json::from_str(include_str!("../../src/app/stalwart/stalwart.fixture.json")).unwrap();
        let page = section(stalwart::Section::Allowed(stalwart::Listing {
            items: vec![json!({"id": "c", "description": "Group", "roleIds": {"b": true}, "enabledPermissions": {}})],
            position: 1, total: Some(4), more: true,
        }), |listing| Page::Roles(rows(listing, role_row)));
        let actual = json!({"admin": overview("b", admin), "alice": overview("c", alice), "rolePage": page});
        if std::env::var_os("AXISMUNDI_UPDATE_FIXTURES").is_some() {
            std::fs::write(concat!(env!("CARGO_MANIFEST_DIR"), "/../src/app/stalwart/stalwart.fixture.json"),
                serde_json::to_string_pretty(&actual).unwrap() + "\n").unwrap();
            return;
        }
        assert_eq!(fixture, actual);
    }
}
