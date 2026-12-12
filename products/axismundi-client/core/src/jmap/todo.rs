//! The Todo data type from the RFC 8620 and RFC 9670 examples (`urn:com.example:jmap:todo`).
//!
//! NON-STANDARD: this is the specifications' example capability, served literally by the
//! Axismundi WordPress JMAP plugin. It is not JMAP Tasks. Nothing beyond the example's
//! properties is read or written here, so a server implementing the same example interoperates.
use serde::Serialize;
use serde_json::{Map, Value, json};

use super::{CORE_CAPABILITY, Invocation, Session};
use crate::{Error, http::Client};

pub const CAPABILITY: &str = "urn:com.example:jmap:todo";

/// Every list and todo the account lets this user read, with the states they were read at.
#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Snapshot {
    pub lists: Vec<Value>,
    pub todos: Vec<Value>,
    pub list_state: String,
    pub todo_state: String,
}

/// One write the user asked for. The client builds no JMAP; the GUI names an intent.
#[derive(Debug)]
pub enum Change {
    CreateList { name: String },
    RenameList { id: String, name: String },
    DestroyList { id: String },
    CreateTodo { list_id: String, title: String },
    CreateSubTodo { list_id: String, parent_id: String, title: String },
    RenameTodo { id: String, title: String },
    SetDone { id: String, done: bool },
    DestroyTodo { id: String },
}

/// The server's answer for that one item: per-item refusals (RFC 8620 §5.3) are not failures
/// of the call, so they come back as data the screen shows, not as an error.
#[derive(Debug, PartialEq, Serialize)]
#[serde(tag = "kind", rename_all = "camelCase", rename_all_fields = "camelCase")]
pub enum Outcome {
    Applied { id: String },
    Rejected { id: String, error_type: String, description: Option<String> },
}

const ITEM: &str = "item";

impl Change {
    fn method(&self) -> &'static str {
        match self {
            Change::CreateList { .. } | Change::RenameList { .. } | Change::DestroyList { .. } => "TodoList/set",
            _ => "Todo/set",
        }
    }

    fn arguments(&self, account: &str) -> Value {
        let mut args = Map::new();
        args.insert("accountId".into(), json!(account));
        let (key, value) = match self {
            Change::CreateList { name } => ("create", json!({ ITEM: { "name": name } })),
            Change::CreateTodo { list_id, title } => {
                ("create", json!({ ITEM: { "todoListId": list_id, "title": title } }))
            }
            Change::CreateSubTodo { list_id, title, .. } => {
                ("create", json!({ ITEM: { "todoListId": list_id, "title": title } }))
            }
            Change::RenameList { id, name } => ("update", json!({ id: { "name": name } })),
            Change::RenameTodo { id, title } => ("update", json!({ id: { "title": title } })),
            // A patch on one keyword leaves the others alone; null removes it (RFC 8620 §5.3).
            Change::SetDone { id, done } => {
                ("update", json!({ id: { "keywords/done": if *done { json!(true) } else { Value::Null } } }))
            }
            Change::DestroyList { id } | Change::DestroyTodo { id } => ("destroy", json!([id])),
        };
        args.insert(key.into(), value);
        Value::Object(args)
    }
}

fn answer<'a>(batch: &'a super::Batch, call: &str, name: &str) -> Result<&'a Invocation, Error> {
    let invocation = batch
        .method_responses
        .iter()
        .find(|i| i.call_id == call)
        .ok_or_else(|| Error::Shape(format!("missing response for {name}")))?;
    if invocation.is_error() {
        let kind = invocation.error_type().unwrap_or("serverFail");
        let description = invocation.arguments.get("description").and_then(Value::as_str);
        return Err(Error::Shape(match description {
            Some(text) => format!("{name}: {kind} ({text})"),
            None => format!("{name}: {kind}"),
        }));
    }
    if invocation.name != name {
        return Err(Error::Shape(format!("{call}: expected {name}, got {}", invocation.name)));
    }
    Ok(invocation)
}

fn list_of(invocation: &Invocation) -> Result<(Vec<Value>, String), Error> {
    let list = invocation.arguments["list"]
        .as_array()
        .cloned()
        .ok_or_else(|| Error::Shape(format!("{} has no list", invocation.name)))?;
    let state = invocation.arguments["state"]
        .as_str()
        .ok_or_else(|| Error::Shape(format!("{} has no state", invocation.name)))?;
    Ok((list, state.to_owned()))
}

/// Read the outcome of the single item a Change named.
pub fn outcome(change: &Change, arguments: &Value) -> Result<Outcome, Error> {
    let (done, failed, id) = match change {
        Change::CreateList { .. } | Change::CreateTodo { .. } | Change::CreateSubTodo { .. } => ("created", "notCreated", ITEM.to_owned()),
        Change::DestroyList { id } | Change::DestroyTodo { id } => ("destroyed", "notDestroyed", id.clone()),
        Change::RenameList { id, .. } | Change::RenameTodo { id, .. } | Change::SetDone { id, .. } => {
            ("updated", "notUpdated", id.clone())
        }
    };
    if let Some(error) = arguments.get(failed).and_then(|map| map.get(&id)) {
        return Ok(Outcome::Rejected {
            id,
            error_type: error["type"].as_str().unwrap_or("serverFail").to_owned(),
            description: error["description"].as_str().map(str::to_owned),
        });
    }
    let applied = match done {
        "created" => arguments[done][&id]["id"].as_str().map(str::to_owned),
        "destroyed" => arguments[done]
            .as_array()
            .filter(|ids| ids.iter().any(|v| v.as_str() == Some(id.as_str())))
            .map(|_| id.clone()),
        _ => arguments[done].as_object().filter(|map| map.contains_key(&id)).map(|_| id.clone()),
    };
    applied
        .map(|id| Outcome::Applied { id })
        .ok_or_else(|| Error::Shape(format!("/set reported nothing for {id}")))
}

impl Client {
    /// TodoList/get and Todo/get for the whole account, in one request so both states match.
    pub fn todo_snapshot(&self, session: &Session, account: &str) -> Result<Snapshot, Error> {
        let batch = self.request(
            session,
            &[CORE_CAPABILITY, CAPABILITY],
            vec![
                ("TodoList/get", json!({ "accountId": account }), "lists"),
                ("Todo/get", json!({ "accountId": account }), "todos"),
            ],
        )?;
        let (lists, list_state) = list_of(answer(&batch, "lists", "TodoList/get")?)?;
        let (todos, todo_state) = list_of(answer(&batch, "todos", "Todo/get")?)?;
        Ok(Snapshot { lists, todos, list_state, todo_state })
    }

    pub fn todo_change(&self, session: &Session, account: &str, change: &Change) -> Result<Outcome, Error> {
        let method = change.method();
        let mut args = change.arguments(account);
        if let Change::CreateSubTodo { list_id, parent_id, .. } = change {
            let batch = self.request(session, &[CORE_CAPABILITY, CAPABILITY],
                vec![("Todo/get", json!({"accountId": account, "ids": [parent_id]}), "parent")])?;
            let (items, state) = list_of(answer(&batch, "parent", "Todo/get")?)?;
            let parent = items.iter().find(|todo| todo["id"].as_str() == Some(parent_id.as_str())
                && todo["todoListId"].as_str() == Some(list_id.as_str()))
                .ok_or_else(|| Error::Shape("Parent todo is unavailable".into()))?;
            let mut children = parent["subTodoIds"].as_array().cloned().unwrap_or_default();
            children.push(json!(format!("#{ITEM}")));
            args["ifInState"] = json!(state);
            args["update"] = json!({ parent_id: {"subTodoIds": children} });
        }
        let batch = self.request(
            session,
            &[CORE_CAPABILITY, CAPABILITY],
            vec![(method, args, "set")],
        )?;
        let response = &answer(&batch, "set", method)?.arguments;
        let result = outcome(change, response)?;
        if let Change::CreateSubTodo { parent_id, .. } = change {
            if matches!(result, Outcome::Applied { .. }) && !response["updated"].as_object().is_some_and(|map| map.contains_key(parent_id)) {
                return Err(Error::Shape("Todo was created, but the server did not link it to its parent".into()));
            }
        }
        Ok(result)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn done_is_a_keyword_patch_not_a_replacement() {
        let on = Change::SetDone { id: "t1".into(), done: true }.arguments("a1");
        assert_eq!(on, json!({"accountId": "a1", "update": {"t1": {"keywords/done": true}}}));
        let off = Change::SetDone { id: "t1".into(), done: false }.arguments("a1");
        assert_eq!(off["update"]["t1"]["keywords/done"], Value::Null);
    }

    #[test]
    fn per_item_refusal_is_an_outcome_not_an_error() {
        let change = Change::RenameList { id: "L2".into(), name: "x".into() };
        let refused = json!({"updated": {}, "notUpdated": {"L2": {"type": "forbidden"}}});
        assert_eq!(
            outcome(&change, &refused).unwrap(),
            Outcome::Rejected { id: "L2".into(), error_type: "forbidden".into(), description: None }
        );
        let applied = json!({"updated": {"L2": null}});
        assert_eq!(outcome(&change, &applied).unwrap(), Outcome::Applied { id: "L2".into() });
    }

    #[test]
    fn created_id_comes_from_the_server() {
        let change = Change::CreateTodo { list_id: "L1".into(), title: "t".into() };
        let created = json!({"created": {"item": {"id": "T9"}}});
        assert_eq!(outcome(&change, &created).unwrap(), Outcome::Applied { id: "T9".into() });
        assert!(outcome(&change, &json!({"created": {}})).is_err());
    }
}
