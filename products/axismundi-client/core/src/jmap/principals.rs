//! JMAP Sharing (RFC 9670): the Principal directory a sharing service picks recipients from, and
//! `principals:owner`, which names whose data an Account holds.
use serde::Serialize;
use serde_json::{Value, json};

use super::{CORE_CAPABILITY, Session};
use crate::{Error, http::Client};

pub const CAPABILITY: &str = "urn:ietf:params:jmap:principals";
pub const OWNER: &str = "urn:ietf:params:jmap:principals:owner";

/// A Principal as a person picker shows it (RFC 9670 §2): id, name and type only.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct Person {
    pub id: String,
    pub name: String,
    #[serde(rename = "type")]
    pub kind: String,
}

/// What a directory search found.
#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
#[serde(tag = "kind", rename_all = "camelCase")]
pub enum Search {
    Found { people: Vec<Person> },
    /// The server refuses Principal/query (RFC 9670 §2.4 lets it: Stalwart does unless
    /// allowDirectoryQueries is on). Nobody can be found by name; ids already known still resolve.
    Refused,
}

/// `principals:owner` of an Account (RFC 9670 §1.5.2): the owner's Principal id and the Account to read
/// it in. None when the entry is missing, malformed, or names an Account without the directory.
pub fn owner(session: &Session, account: &str) -> Option<(String, String)> {
    let entry = session.accounts.get(account)?.account_capabilities.get(OWNER)?;
    let id = entry["principalId"].as_str()?;
    let at = entry["accountIdForPrincipal"].as_str()?;
    session.accounts.get(at)?.account_capabilities.contains_key(CAPABILITY).then(|| (id.into(), at.into()))
}

/// The Account to search the directory in: the primary one, else a personal Account, else any.
pub fn directory_account(session: &Session) -> Option<&str> {
    let with = session.accounts_with(CAPABILITY);
    session
        .primary_account(CAPABILITY)
        .filter(|id| with.contains(id))
        .or_else(|| with.iter().copied().find(|id| session.accounts[*id].is_personal))
        .or_else(|| with.first().copied())
}

/// `currentUserPrincipalId` in that Account's principals capability (RFC 9670 §1.5.1).
pub fn current_user(session: &Session, account: &str) -> Option<String> {
    session.accounts.get(account)?.account_capabilities.get(CAPABILITY)?["currentUserPrincipalId"]
        .as_str()
        .map(Into::into)
}

fn check(session: &Session, account: &str) -> Result<(), Error> {
    session
        .accounts
        .get(account)
        .filter(|a| a.account_capabilities.contains_key(CAPABILITY))
        .map(|_| ())
        .ok_or_else(|| Error::Shape("account does not advertise JMAP Principals".into()))
}

fn people(answer: &Value, account: &str, order: Option<&[Value]>) -> Result<Vec<Person>, Error> {
    if answer["accountId"].as_str() != Some(account) {
        return Err(Error::Shape("Principal/get: account mismatch".into()));
    }
    let list = answer["list"].as_array().ok_or_else(|| Error::Shape("Principal/get omitted the list".into()))?;
    let read = |p: &Value| {
        Some(Person { id: p["id"].as_str()?.into(), name: p["name"].as_str()?.into(), kind: p["type"].as_str()?.into() })
    };
    Ok(match order {
        Some(ids) => ids.iter().filter_map(|id| list.iter().find(|p| &p["id"] == id).and_then(read)).collect(),
        None => list.iter().filter_map(read).collect(),
    })
}

/// Principal/get for known ids (RFC 9670 §2.1). Ids the server does not return are left out.
pub fn get(client: &Client, session: &Session, account: &str, ids: &[&str]) -> Result<Vec<Person>, Error> {
    check(session, account)?;
    if ids.is_empty() {
        return Ok(Vec::new());
    }
    let batch = client.request(
        session,
        &[CORE_CAPABILITY, CAPABILITY],
        vec![("Principal/get", json!({"accountId": account, "ids": ids, "properties": ["name", "type"]}), "p")],
    )?;
    people(&batch.response("p", "Principal/get")?.arguments, account, None)
}

/// Principal/query with a `text` filter, then Principal/get of the result in the same request
/// (RFC 9670 §2.4; RFC 8620 §3.7 back-reference), in the server's order.
pub fn search(client: &Client, session: &Session, account: &str, text: &str, limit: u64) -> Result<Search, Error> {
    check(session, account)?;
    let batch = client.request(
        session,
        &[CORE_CAPABILITY, CAPABILITY],
        vec![
            ("Principal/query", json!({"accountId": account, "filter": {"text": text}, "limit": limit}), "q"),
            (
                "Principal/get",
                json!({"accountId": account, "#ids": {"resultOf": "q", "name": "Principal/query", "path": "/ids"},
                       "properties": ["name", "type"]}),
                "g",
            ),
        ],
    )?;
    if batch.errors().iter().any(|e| e.call_id == "q" && e.arguments["type"] == "forbidden") {
        return Ok(Search::Refused);
    }
    let ids = batch.response("q", "Principal/query")?.arguments["ids"]
        .as_array()
        .cloned()
        .ok_or_else(|| Error::Shape("Principal/query omitted ids".into()))?;
    Ok(Search::Found { people: people(&batch.response("g", "Principal/get")?.arguments, account, Some(&ids))? })
}

#[cfg(test)]
mod tests {
    use super::*;

    fn session(accounts: Value, primary: Value) -> Session {
        serde_json::from_value(json!({"apiUrl": "https://x/api", "accounts": accounts, "primaryAccounts": primary})).unwrap()
    }

    #[test]
    fn owner_needs_an_account_that_carries_the_directory() {
        let s = session(
            json!({
                "me": {"isPersonal": true, "accountCapabilities": {CAPABILITY: {"currentUserPrincipalId": "Pme"}}},
                "shared": {"accountCapabilities": {OWNER: {"principalId": "Pa", "accountIdForPrincipal": "me"}}},
                "dangling": {"accountCapabilities": {OWNER: {"principalId": "Pa", "accountIdForPrincipal": "shared"}}},
            }),
            json!({}),
        );
        assert_eq!(owner(&s, "shared"), Some(("Pa".into(), "me".into())));
        assert_eq!(owner(&s, "dangling"), None);
        assert_eq!(owner(&s, "me"), None);
        assert_eq!(directory_account(&s), Some("me"));
        assert_eq!(current_user(&s, "me").as_deref(), Some("Pme"));
    }

    #[test]
    fn people_keep_the_query_order_and_skip_malformed_entries() {
        let answer = json!({"accountId": "a", "list": [
            {"id": "P2", "name": "Bob", "type": "individual"},
            {"id": "P1", "name": "Alice", "type": "individual"},
            {"id": "P3", "type": "individual"},
        ]});
        let order = [json!("P1"), json!("P2"), json!("P3")];
        let found = people(&answer, "a", Some(&order)).unwrap();
        assert_eq!(found.iter().map(|p| p.id.as_str()).collect::<Vec<_>>(), ["P1", "P2"]);
        assert!(people(&answer, "b", None).is_err());
    }
}
