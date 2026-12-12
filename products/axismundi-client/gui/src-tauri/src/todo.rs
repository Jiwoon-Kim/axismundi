//! Native commands for the RFC example Todo capability (`urn:com.example:jmap:todo`).
//!
//! Online only: nothing is cached, and the screen says so. Rights come from the server's
//! `myRights`; the server still decides every write and its per-item answer is returned as is.
use axismundi_client_core::jmap::{Session, todo};
use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::connection::{Active, Connection};

#[derive(Debug, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct Rights {
    may_read: bool,
    may_write: bool,
    may_admin: bool,
}

#[derive(Debug, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct TodoListRow {
    id: String,
    name: String,
    is_subscribed: bool,
    my_rights: Rights,
    /// How many Principals the list is shared with; null when the user may not see the map.
    shared_with: Option<usize>,
}

#[derive(Debug, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct TodoRow {
    id: String,
    todo_list_id: String,
    title: String,
    done: bool,
    sub_todo_ids: Vec<String>,
}

#[derive(Debug, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct Snapshot {
    account_id: String,
    lists: Vec<TodoListRow>,
    todos: Vec<TodoRow>,
    list_state: String,
    todo_state: String,
}

fn flag(value: &Value, key: &str) -> bool {
    value[key].as_bool().unwrap_or(false)
}

fn list_row(list: &Value) -> Option<TodoListRow> {
    Some(TodoListRow {
        id: list["id"].as_str()?.to_owned(),
        name: list["name"].as_str().unwrap_or_default().to_owned(),
        is_subscribed: flag(list, "isSubscribed"),
        my_rights: Rights {
            may_read: flag(&list["myRights"], "mayRead"),
            may_write: flag(&list["myRights"], "mayWrite"),
            may_admin: flag(&list["myRights"], "mayAdmin"),
        },
        shared_with: list["shareWith"].as_object().map(|map| map.len()),
    })
}

fn todo_row(item: &Value) -> Option<TodoRow> {
    Some(TodoRow {
        id: item["id"].as_str()?.to_owned(),
        todo_list_id: item["todoListId"].as_str()?.to_owned(),
        title: item["title"].as_str().unwrap_or_default().to_owned(),
        done: item["keywords"]["done"].as_bool().unwrap_or(false),
        sub_todo_ids: item["subTodoIds"].as_array().into_iter().flatten()
            .filter_map(|id| id.as_str().map(str::to_owned)).collect(),
    })
}

fn snapshot(account: &str, raw: todo::Snapshot) -> Snapshot {
    Snapshot {
        account_id: account.to_owned(),
        lists: raw.lists.iter().filter_map(list_row).collect(),
        todos: raw.todos.iter().filter_map(todo_row).collect(),
        list_state: raw.list_state,
        todo_state: raw.todo_state,
    }
}

/// What the GUI may ask for. It names an intent; the JMAP request is built in core.
#[derive(Deserialize)]
#[serde(tag = "kind", rename_all = "camelCase", rename_all_fields = "camelCase")]
pub(crate) enum Change {
    CreateList { name: String },
    RenameList { id: String, name: String },
    DestroyList { id: String },
    CreateTodo { list_id: String, title: String },
    CreateSubTodo { list_id: String, parent_id: String, title: String },
    RenameTodo { id: String, title: String },
    SetDone { id: String, done: bool },
    DestroyTodo { id: String },
}

impl From<Change> for todo::Change {
    fn from(change: Change) -> Self {
        match change {
            Change::CreateList { name } => todo::Change::CreateList { name },
            Change::RenameList { id, name } => todo::Change::RenameList { id, name },
            Change::DestroyList { id } => todo::Change::DestroyList { id },
            Change::CreateTodo { list_id, title } => todo::Change::CreateTodo { list_id, title },
            Change::CreateSubTodo { list_id, parent_id, title } => todo::Change::CreateSubTodo { list_id, parent_id, title },
            Change::RenameTodo { id, title } => todo::Change::RenameTodo { id, title },
            Change::SetDone { id, done } => todo::Change::SetDone { id, done },
            Change::DestroyTodo { id } => todo::Change::DestroyTodo { id },
        }
    }
}

async fn run<T: Send + 'static>(
    state: tauri::State<'_, Connection>,
    connection_id: u32,
    account_id: String,
    work: impl FnOnce(&Active, &Session, &str) -> Result<T, String> + Send + 'static,
) -> Result<T, String> {
    let active = state.current(connection_id)?;
    let original = std::sync::Arc::clone(&active);
    let session = active.todo_session.clone().ok_or("Todo is not available on this connection.")?;
    // Only an Account the Session says offers Todo; the GUI never names an arbitrary one.
    if !session.accounts_with(todo::CAPABILITY).contains(&account_id.as_str()) {
        return Err("That Account does not offer Todo.".into());
    }
    let value = tauri::async_runtime::spawn_blocking(move || work(&active, &session, &account_id))
        .await
        .map_err(|_| "Todo command did not complete.")?;
    if !std::sync::Arc::ptr_eq(&original, &state.current(connection_id)?) {
        return Err("JMAP Session changed during the Todo request.".into());
    }
    value
}

#[tauri::command]
pub(crate) async fn todo_snapshot(
    state: tauri::State<'_, Connection>,
    connection_id: u32,
    account_id: String,
) -> Result<Snapshot, String> {
    run(state, connection_id, account_id, |active, session, account| {
        let raw = active.client.todo_snapshot(session, account).map_err(|e| e.to_string())?;
        Ok(snapshot(account, raw))
    })
    .await
}

#[tauri::command]
pub(crate) async fn todo_change(
    state: tauri::State<'_, Connection>,
    connection_id: u32,
    account_id: String,
    change: Change,
) -> Result<todo::Outcome, String> {
    let change = todo::Change::from(change);
    run(state, connection_id, account_id, move |active, session, account| {
        active.client.todo_change(session, account, &change).map_err(|e| e.to_string())
    })
    .await
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn todo_fixture_matches_the_ipc_contract() {
        let raw = todo::Snapshot {
            lists: vec![
                json!({"id":"L1","name":"Mine","isSubscribed":true,
                       "myRights":{"mayRead":true,"mayWrite":true,"mayAdmin":true},
                       "shareWith":{"P2":{"mayRead":true,"mayWrite":false,"mayAdmin":false}}}),
                json!({"id":"L2","name":"Shared to me","isSubscribed":false,
                       "myRights":{"mayRead":true,"mayWrite":false,"mayAdmin":false},"shareWith":null}),
            ],
            todos: vec![
                json!({"id":"T1","todoListId":"L1","title":"Open","keywords":{},"subTodoIds":["T3"]}),
                json!({"id":"T3","todoListId":"L1","title":"Child","keywords":{}}),
                json!({"id":"T2","todoListId":"L2","title":"Finished","keywords":{"done":true}}),
            ],
            list_state: "ls".into(),
            todo_state: "ts".into(),
        };
        let fixture: Value = serde_json::from_str(include_str!("../../src/app/todo/todo.fixture.json")).unwrap();
        assert_eq!(
            fixture,
            json!({
                "snapshot": snapshot("a1", raw),
                "outcome": {
                    "applied": todo::Outcome::Applied {id: "T1".into()},
                    "rejected": todo::Outcome::Rejected {id: "L2".into(), error_type: "forbidden".into(), description: None},
                },
            })
        );
    }

    #[test]
    fn gui_intents_deserialize_from_their_camel_case_names() {
        let change: Change = serde_json::from_value(json!({"kind":"setDone","id":"T1","done":true})).unwrap();
        assert!(matches!(todo::Change::from(change), todo::Change::SetDone { done: true, .. }));
        let change: Change = serde_json::from_value(json!({"kind":"createTodo","listId":"L1","title":"x"})).unwrap();
        assert!(matches!(todo::Change::from(change), todo::Change::CreateTodo { .. }));
    }
}
