//! Native commands for the JMAP FileNode account, independent of Mail and Contacts.
use std::sync::Arc;

use axismundi_client_core::jmap::{Session, blob, filenode, principals};
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};
use tauri::Manager;

use crate::{
    compose_files::{ComposeFiles, upload_picked},
    connection::{Active, Connection},
};

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn files_fixture_matches_the_ipc_contract() {
        use filenode::{Quotas, UploadResult};
        let mut fixture: Value =
            serde_json::from_str(include_str!("../../src/app/files/files.fixture.json")).unwrap();
        fixture.as_object_mut().unwrap().remove("preview");
        let node = json!({"@type":"File","id":"file","parentId":null,"name":"example.txt","blobId":"stored","size":8,"mediaType":"text/plain"});
        assert_eq!(
            fixture,
            json!({
                "listing": Listing { nodes: vec![node.clone()], position: 0, query_state: "q".into(), total: Some(1), limit: 200 },
                "copy": {
                    "copied": copy_result(&json!({"created":{"copy":{"id":"copy"}}})).unwrap(),
                    "exists": copy_result(&json!({"notCreated":{"copy":{"type":"alreadyExists","existingId":"file"}}})).unwrap(),
                },
                "upload": {
                    "saved": UploadResult::Saved {node},
                    "exists": UploadResult::Rejected {error: json!({"type":"alreadyExists","existingId":"file"}), uploaded: Some(filenode::UploadedFile {
                        account_id: "a".into(), parent_id: None, name: "example.txt".into(), blob_id: "uploaded".into(), media_type: "text/plain".into(), size: 8,
                    })},
                    "overQuota": UploadResult::Rejected {error: json!({"type":"overQuota"}), uploaded: None},
                    "unknown": UploadResult::Unknown {parent_id: None, name: "example.txt".into(), error: "No response".into()},
                    "needsRefresh": UploadResult::NeedsRefresh {id: "file".into(), error: "Could not confirm".into()},
                },
                "quota": {
                    "available": Quotas::Available {list: vec![json!({"id":"q","resourceType":"octets","scope":"account","used":8,"hardLimit":4096,"types":["FileNode","Email"]})]},
                    "notApplicable": Quotas::NotApplicable,
                    "failed": Quotas::Failed {error: "Could not load quotas".into()},
                },
                "usage": Usage {blob_id: "stored".into(), types: vec!["FileNode".into(),"Email".into()],
                    references: [("FileNode".into(), vec!["file".into()])].into()},
                "owners": [
                    Owner {account_id: "b".into(), principal_id: "Pa".into(), name: Some("admin@example.org".into())},
                    Owner {account_id: "c".into(), principal_id: "Pc".into(), name: None},
                ],
                "people": {
                    "found": people(principals::Search::Found {people: vec![
                        principals::Person {id: "Pme".into(), name: "me@example.org".into(), kind: "individual".into()},
                        principals::Person {id: "Pb".into(), name: "bob@example.org".into(), kind: "individual".into()},
                        principals::Person {id: "Pt".into(), name: "team@example.org".into(), kind: "other".into()},
                    ]}),
                    "refused": people(principals::Search::Refused),
                    "noDirectory": People::NoDirectory,
                },
            })
        );
    }

    #[test]
    fn copy_needs_an_explicit_per_item_result() {
        assert!(copy_result(&json!({"created": {}, "notCreated": {}})).is_err());
        assert!(copy_result(&json!({"created":{"copy":{"id":""}}})).is_err());
    }
}

pub(crate) fn context(
    state: &Connection,
    connection: u32,
    requested: Option<&str>,
) -> Result<(Arc<Active>, Session, String), String> {
    let active = state.current(connection)?;
    let session = active
        .files_session
        .clone()
        .ok_or("Files is not available on this connection.")?;
    let supported = session.accounts_with(filenode::CAPABILITY);
    let account = match requested {
        Some(id) => supported.into_iter().find(|candidate| *candidate == id),
        None => session
            .primary_account(filenode::CAPABILITY)
            .filter(|id| supported.contains(id))
            .or_else(|| {
                supported
                    .iter()
                    .copied()
                    .find(|id| session.accounts[*id].is_personal)
            })
            .or_else(|| supported.first().copied()),
    }
    .ok_or("No eligible FileNode account.")?
    .to_owned();
    Ok((active, session, account))
}

async fn run<T: Send + 'static>(
    state: &Connection,
    connection: u32,
    account: Option<&str>,
    work: impl FnOnce(&Active, &Session, &str) -> Result<T, String> + Send + 'static,
) -> Result<T, String> {
    let (active, session, account) = context(state, connection, account)?;
    let original = Arc::clone(&active);
    let value = tauri::async_runtime::spawn_blocking(move || work(&active, &session, &account))
        .await
        .map_err(|_| "Files command did not complete.")?;
    if !Arc::ptr_eq(&original, &state.current(connection)?) {
        return Err("JMAP Session changed during the Files request.".into());
    }
    value
}

fn error(value: axismundi_client_core::Error) -> String {
    value.to_string()
}

#[derive(Deserialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct Sort {
    property: String,
    is_ascending: bool,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct Listing {
    nodes: Vec<Value>,
    position: u64,
    query_state: String,
    total: Option<u64>,
    /// The page size this page was read with: the server's `limit` when it lowered the request
    /// (RFC 8620 §5.5), else the request clamped to maxObjectsInGet. A page shorter than this ends
    /// the folder, which is how the GUI knows when the server does not count `total`.
    limit: u64,
}

#[tauri::command]
pub(crate) async fn files_list(
    state: tauri::State<'_, Connection>,
    connection_id: u32,
    account_id: Option<String>,
    parent_id: Option<String>,
    sort: Vec<Sort>,
    position: u64,
    limit: u64,
) -> Result<Listing, String> {
    run(
        &state,
        connection_id,
        account_id.as_deref(),
        move |a, s, id| {
            let sort = sort
                .iter()
                .map(|sort| filenode::Comparator {
                    property: &sort.property,
                    is_ascending: sort.is_ascending,
                })
                .collect::<Vec<_>>();
            let max =
                s.capabilities[axismundi_client_core::jmap::CORE_CAPABILITY]["maxObjectsInGet"]
                    .as_u64()
                    .unwrap_or(100)
                    .clamp(1, 500);
            let asked = limit.clamp(1, max);
            let page = filenode::query(
                &a.client,
                s,
                id,
                parent_id.as_deref(),
                &sort,
                position,
                asked,
            )
            .map_err(error)?;
            let ids = page["ids"]
                .as_array()
                .ok_or("FileNode/query omitted ids.")?
                .iter()
                .map(|id| id.as_str().ok_or("Invalid FileNode id."))
                .collect::<Result<Vec<_>, _>>()?;
            let mut nodes = Vec::new();
            if !ids.is_empty() {
                let answer = filenode::get(&a.client, s, id, &ids, false).map_err(error)?;
                let list = answer["list"]
                    .as_array()
                    .ok_or("FileNode/get omitted the list.")?;
                for id in ids {
                    nodes.push(
                        list.iter()
                            .find(|node| node["id"] == id)
                            .ok_or("Files changed during listing. Retry.")?
                            .clone(),
                    );
                }
            }
            Ok(Listing {
                nodes,
                position: page["position"]
                    .as_u64()
                    .ok_or("FileNode/query omitted position.")?,
                query_state: page["queryState"]
                    .as_str()
                    .ok_or("FileNode/query omitted queryState.")?
                    .into(),
                total: page["total"].as_u64(),
                limit: page["limit"].as_u64().unwrap_or(asked).min(asked),
            })
        },
    )
    .await
}

#[tauri::command]
pub(crate) async fn files_get(
    state: tauri::State<'_, Connection>,
    connection_id: u32,
    account_id: Option<String>,
    node_id: String,
    fetch_parents: bool,
) -> Result<Value, String> {
    run(
        &state,
        connection_id,
        account_id.as_deref(),
        move |a, s, id| filenode::get(&a.client, s, id, &[&node_id], fetch_parents).map_err(error),
    )
    .await
}

#[derive(Deserialize)]
#[serde(
    tag = "kind",
    rename_all = "camelCase",
    rename_all_fields = "camelCase"
)]
pub(crate) enum Mutation {
    CreateFolder {
        parent_id: Option<String>,
        name: String,
    },
    Rename {
        node_id: String,
        name: String,
    },
    Move {
        node_id: String,
        parent_id: Option<String>,
    },
    Destroy {
        node_id: String,
        remove_children: bool,
    },
    /// Grants or withdraws read access for one Principal: a patch of `shareWith/{id}` (RFC 8620 §5.3),
    /// so other entries on the access list stay as they are.
    Share {
        node_id: String,
        principal_id: String,
        read: bool,
    },
}

#[tauri::command]
pub(crate) async fn files_mutate(
    state: tauri::State<'_, Connection>,
    connection_id: u32,
    account_id: Option<String>,
    mutation: Mutation,
) -> Result<Value, String> {
    let arguments = match mutation {
        Mutation::CreateFolder { parent_id, name } => {
            json!({"create":{"folder":{"@type":"Directory","name":name,"parentId":parent_id}}})
        }
        Mutation::Rename { node_id, name } => json!({"update":{(node_id):{"name":name}}}),
        Mutation::Move { node_id, parent_id } => {
            json!({"update":{(node_id):{"parentId":parent_id}}})
        }
        Mutation::Destroy {
            node_id,
            remove_children,
        } => json!({"destroy":[node_id],"onDestroyRemoveChildren":remove_children}),
        Mutation::Share { node_id, principal_id, read } => {
            let rights = if read { json!({"mayRead": true}) } else { Value::Null };
            json!({"update":{(node_id):{(format!("shareWith/{principal_id}")): rights}}})
        }
    };
    run(
        &state,
        connection_id,
        account_id.as_deref(),
        move |a, s, id| filenode::set(&a.client, s, id, arguments).map_err(error),
    )
    .await
}

/// Whose data an Account holds, from its principals:owner (RFC 9670 §1.5.2). `name` is null when the
/// owner's Principal could not be read; the screen then falls back to the Account's name.
#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct Owner {
    account_id: String,
    principal_id: String,
    name: Option<String>,
}

fn owners(client: &axismundi_client_core::http::Client, session: &Session) -> Vec<Owner> {
    let mut by_directory: std::collections::BTreeMap<String, Vec<(String, String)>> = Default::default();
    for account in session.accounts_with(filenode::CAPABILITY) {
        if let Some((principal, at)) = principals::owner(session, account) {
            by_directory.entry(at).or_default().push((account.into(), principal));
        }
    }
    let mut result = Vec::new();
    for (at, list) in by_directory {
        let ids: Vec<&str> = list.iter().map(|(_, principal)| principal.as_str()).collect();
        let found = principals::get(client, session, &at, &ids).unwrap_or_default();
        for (account_id, principal_id) in list {
            let name = found.iter().find(|p| p.id == principal_id).map(|p| p.name.clone());
            result.push(Owner { account_id, principal_id, name });
        }
    }
    result
}

#[tauri::command]
pub(crate) async fn files_owners(state: tauri::State<'_, Connection>, connection_id: u32) -> Result<Vec<Owner>, String> {
    run(&state, connection_id, None, move |a, s, _| Ok(owners(&a.client, s))).await
}

/// People a folder can be shared with, for a search in the share dialog.
#[derive(Debug, Serialize)]
#[serde(tag = "kind", rename_all = "camelCase")]
pub(crate) enum People {
    /// No Account in the Session carries the Principal directory.
    NoDirectory,
    /// The server does not let this user search its directory.
    Refused,
    /// Individuals only: shares go to people's personal Accounts.
    Found { people: Vec<principals::Person> },
}

fn people(search: principals::Search) -> People {
    match search {
        principals::Search::Refused => People::Refused,
        principals::Search::Found { people } => {
            People::Found { people: people.into_iter().filter(|p| p.kind == "individual").collect() }
        }
    }
}

#[tauri::command]
pub(crate) async fn files_people(
    state: tauri::State<'_, Connection>,
    connection_id: u32,
    text: String,
) -> Result<People, String> {
    run(&state, connection_id, None, move |a, s, _| {
        let Some(at) = principals::directory_account(s) else { return Ok(People::NoDirectory) };
        Ok(people(principals::search(&a.client, s, at, text.trim(), 20).map_err(error)?))
    })
    .await
}

/// Names for Principal ids already on an access list; ids the directory does not return are left out.
#[tauri::command]
pub(crate) async fn files_principals(
    state: tauri::State<'_, Connection>,
    connection_id: u32,
    ids: Vec<String>,
) -> Result<Vec<principals::Person>, String> {
    run(&state, connection_id, None, move |a, s, _| {
        let Some(at) = principals::directory_account(s) else { return Ok(Vec::new()) };
        let ids: Vec<&str> = ids.iter().map(String::as_str).collect();
        principals::get(&a.client, s, at, &ids).map_err(error)
    })
    .await
}

#[derive(Clone, Copy, Deserialize)]
#[serde(rename_all = "camelCase")]
pub(crate) enum Collision {
    Rename,
    Replace,
}

impl From<Collision> for filenode::OnExists {
    fn from(policy: Collision) -> Self {
        match policy {
            Collision::Rename => Self::Rename,
            Collision::Replace => Self::Replace,
        }
    }
}

#[derive(Serialize)]
#[serde(tag = "kind", rename_all = "camelCase")]
pub(crate) enum CopyResult {
    Copied { id: String },
    Rejected { error: Value },
}

fn copy_result(answer: &Value) -> Result<CopyResult, String> {
    match (answer["created"]["copy"]["id"].as_str(), answer["notCreated"]["copy"].as_object()) {
        (Some(id), None) if !id.is_empty() => Ok(CopyResult::Copied { id: id.into() }),
        (None, Some(error)) => Ok(CopyResult::Rejected { error: Value::Object(error.clone()) }),
        _ => Err("The server did not confirm the copy. Check the destination before retrying.".into()),
    }
}

#[tauri::command]
pub(crate) async fn files_copy(
    state: tauri::State<'_, Connection>,
    connection_id: u32,
    from_account_id: String,
    account_id: String,
    node_id: String,
    parent_id: Option<String>,
    on_exists: Option<Collision>,
) -> Result<CopyResult, String> {
    run(&state, connection_id, Some(&account_id), move |active, session, destination| {
        if session.accounts[destination].is_read_only {
            return Err("This account is read only.".into());
        }
        let answer = filenode::copy(&active.client, session, &from_account_id, destination,
            &node_id, parent_id.as_deref(), on_exists.map(Into::into)).map_err(error)?;
        copy_result(&answer)
    }).await
}

#[tauri::command]
pub(crate) async fn files_save_uploaded(
    state: tauri::State<'_, Connection>,
    connection_id: u32,
    uploaded: filenode::UploadedFile,
    on_exists: Collision,
) -> Result<filenode::UploadResult, String> {
    let (active, session, account) = context(&state, connection_id, Some(&uploaded.account_id))?;
    if session.accounts[&account].is_read_only {
        return Err("This account is read only.".into());
    }
    let result = tauri::async_runtime::spawn_blocking(move || {
        uploaded
            .save(&active.client, &session, on_exists.into())
            .map_err(error)
    })
    .await
    .map_err(|_| "FileNode save did not complete.")?;
    state.current(connection_id)?;
    result
}

#[tauri::command]
pub(crate) async fn files_upload(
    state: tauri::State<'_, Connection>,
    files: tauri::State<'_, ComposeFiles>,
    connection_id: u32,
    account_id: Option<String>,
    handle: String,
    parent_id: Option<String>,
    on_exists: Option<Collision>,
) -> Result<filenode::UploadResult, String> {
    let (active, session, account) = context(&state, connection_id, account_id.as_deref())?;
    if session.accounts[&account].is_read_only {
        return Err("This account is read only.".into());
    }
    let upload = upload_picked(
        &files,
        active.clone(),
        session.clone(),
        account.clone(),
        handle,
        |name| filenode::validate_name(&session, &account, name).map_err(error),
    )
    .await?;
    state.current(connection_id)?;
    let on_exists = on_exists.map(Into::into);
    let result = tauri::async_runtime::spawn_blocking(move || {
        filenode::create_file(
            &active.client,
            &session,
            &account,
            parent_id.as_deref(),
            &upload.name,
            &upload.media_type,
            &upload.blob_id,
            upload.size,
            on_exists,
        )
        .map_err(error)
    })
    .await
    .map_err(|_| "FileNode save did not complete.")?;
    state.current(connection_id)?;
    result
}

pub(crate) fn file_node(active: &Active, session: &Session, account: &str, id: &str) -> Result<Value, String> {
    let answer = filenode::get(&active.client, session, account, &[id], false).map_err(error)?;
    answer["list"]
        .as_array()
        .and_then(|nodes| {
            nodes
                .iter()
                .find(|node| node["id"] == id && node["@type"] == "File")
        })
        .cloned()
        .ok_or_else(|| "File not found.".into())
}

#[cfg(desktop)]
#[tauri::command]
pub(crate) async fn files_download<R: tauri::Runtime>(
    app: tauri::AppHandle<R>,
    state: tauri::State<'_, Connection>,
    connection_id: u32,
    account_id: Option<String>,
    node_id: String,
) -> Result<bool, String> {
    let (_, _, selected_account) = context(&state, connection_id, account_id.as_deref())?;
    let account_id = Some(selected_account);
    let id = node_id.clone();
    let file = run(
        &state,
        connection_id,
        account_id.as_deref(),
        move |a, s, account| file_node(a, s, account, &id),
    )
    .await?;
    let name = crate::mail::attachment_name(file["name"].as_str().unwrap_or("file"));
    let parent = app.get_webview_window("main");
    let path = tauri::async_runtime::spawn_blocking(move || {
        let dialog = rfd::FileDialog::new().set_file_name(name);
        match parent {
            Some(window) => dialog.set_parent(&window).save_file(),
            None => dialog.save_file(),
        }
    })
    .await
    .map_err(|_| "Save dialog did not complete.")?;
    let Some(path) = path else {
        return Ok(false);
    };
    let directory = path
        .parent()
        .filter(|parent| !parent.as_os_str().is_empty())
        .ok_or("Save destination has no parent directory.")?
        .to_path_buf();
    let staged = run(
        &state,
        connection_id,
        account_id.as_deref(),
        move |a, s, account| {
            let file = file_node(a, s, account, &node_id)?;
            let blob = file["blobId"]
                .as_str()
                .ok_or("File has no stored blobId.")?;
            let size = file["size"].as_u64().ok_or("File has no valid size.")?;
            let mut staged =
                tempfile::NamedTempFile::new_in(directory).map_err(|e| e.to_string())?;
            a.client
                .download_to(
                    s,
                    account,
                    blob,
                    file["mediaType"]
                        .as_str()
                        .unwrap_or("application/octet-stream"),
                    file["name"].as_str().unwrap_or("file"),
                    size,
                    staged.as_file_mut(),
                )
                .map_err(error)?;
            staged.as_file().sync_all().map_err(|e| e.to_string())?;
            Ok(staged)
        },
    )
    .await?;
    tauri::async_runtime::spawn_blocking(move || staged.persist(path))
        .await
        .map_err(|_| "Save did not complete.")?
        .map_err(|e| e.to_string())?;
    Ok(true)
}

#[cfg(mobile)]
#[tauri::command]
pub(crate) fn files_download() -> Result<bool, String> {
    Err("Saving files is not supported on mobile yet.".into())
}

#[tauri::command]
pub(crate) async fn files_quotas(
    state: tauri::State<'_, Connection>,
    connection_id: u32,
    account_id: Option<String>,
) -> Result<filenode::Quotas, String> {
    run(&state, connection_id, account_id.as_deref(), |a, s, id| {
        Ok(filenode::quotas(&a.client, s, id))
    })
    .await
}

/// Whether the Account's files changed since a state, for polling sync.
#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct Changes {
    /// The state to ask from next time; `None` when the server could not say what changed.
    state: Option<String>,
    changed: bool,
}

/// Without `since_state`, reads the current FileNode state (RFC 8620 §5.1 `/get` with no ids) as a
/// baseline. With it, asks `FileNode/changes` (§5.2) and reports only whether anything changed: the
/// screen re-reads its folder rather than patching it. `cannotCalculateChanges` counts as changed.
/// Whether each folder (empty id: the top level) holds a subfolder; `null` where the server could not say.
#[tauri::command]
pub(crate) async fn files_subfolders(
    state: tauri::State<'_, Connection>,
    connection_id: u32,
    account_id: Option<String>,
    parent_ids: Vec<String>,
) -> Result<Vec<Option<bool>>, String> {
    run(
        &state,
        connection_id,
        account_id.as_deref(),
        move |a, s, id| {
            let parents: Vec<&str> = parent_ids.iter().map(String::as_str).collect();
            filenode::has_subfolders(&a.client, s, id, &parents).map_err(error)
        },
    )
    .await
}

#[tauri::command]
pub(crate) async fn files_changes(
    state: tauri::State<'_, Connection>,
    connection_id: u32,
    account_id: Option<String>,
    since_state: Option<String>,
) -> Result<Changes, String> {
    run(
        &state,
        connection_id,
        account_id.as_deref(),
        move |a, s, id| {
            let Some(since) = since_state else {
                let answer = filenode::get(&a.client, s, id, &[], false).map_err(error)?;
                let current = answer["state"]
                    .as_str()
                    .ok_or("FileNode/get omitted state.")?;
                return Ok(Changes {
                    state: Some(current.into()),
                    changed: false,
                });
            };
            match filenode::changes(&a.client, s, id, &since) {
                Ok(answer) => {
                    let empty = |key: &str| answer[key].as_array().is_some_and(|list| list.is_empty());
                    let changed = !(empty("created") && empty("updated") && empty("destroyed"))
                        || answer["hasMoreChanges"] == true;
                    let next = answer["newState"]
                        .as_str()
                        .ok_or("FileNode/changes omitted newState.")?;
                    Ok(Changes {
                        state: Some(next.into()),
                        changed,
                    })
                }
                Err(failure) => {
                    let message = error(failure);
                    if message.contains("\"cannotCalculateChanges\"") {
                        Ok(Changes {
                            state: None,
                            changed: true,
                        })
                    } else {
                        Err(message)
                    }
                }
            }
        },
    )
    .await
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct Usage {
    blob_id: String,
    types: Vec<String>,
    references: std::collections::BTreeMap<String, Vec<String>>,
}

#[tauri::command]
pub(crate) async fn files_usage(
    state: tauri::State<'_, Connection>,
    connection_id: u32,
    account_id: Option<String>,
    node_id: String,
) -> Result<Usage, String> {
    run(
        &state,
        connection_id,
        account_id.as_deref(),
        move |a, s, id| {
            let file = file_node(a, s, id, &node_id)?;
            let blob_id = file["blobId"]
                .as_str()
                .ok_or("File has no stored blobId.")?;
            let advertised = s.accounts[id]
                .account_capabilities
                .get(blob::CAPABILITY)
                .and_then(|cap| cap["supportedTypeNames"].as_array())
                .ok_or("Blob lookup is unavailable.")?;
            let types = ["FileNode", "Email"]
                .into_iter()
                .filter(|kind| advertised.iter().any(|name| name == *kind))
                .filter(|kind| {
                    *kind != "Email"
                        || s.accounts[id]
                            .account_capabilities
                            .contains_key(axismundi_client_core::jmap::mail::CAPABILITY)
                })
                .collect::<Vec<_>>();
            if types.is_empty() {
                return Err("No supported file usage lookup types.".into());
            }
            let mut found = a
                .client
                .blob_lookup(s, id, &types, &[blob_id])
                .map_err(error)?;
            Ok(Usage {
                blob_id: blob_id.into(),
                types: types.into_iter().map(str::to_owned).collect(),
                references: found.remove(blob_id).unwrap_or_default(),
            })
        },
    )
    .await
}
