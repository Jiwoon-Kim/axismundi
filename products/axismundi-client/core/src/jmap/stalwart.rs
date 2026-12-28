//! Stalwart's management objects over JMAP (`urn:stalwart:jmap`): read-only, first slice.
//!
//! NON-STANDARD: `urn:stalwart:jmap` and its `x:` methods are Stalwart's vendor extension, not an
//! IETF specification. Only JMAP is used: Stalwart's own HTTP API (`/api/*`) is a separate
//! protocol and is not called here, so this module needs nothing beyond the JMAP Session.
//!
//! Stalwart advertises the capability to every user, because it also carries per-user objects
//! such as `x:AccountSettings`. What a user may manage is not in the Session: each method answers
//! `forbidden` when the user's permissions do not cover it. So every section is read and carries
//! its own answer; a refusal is a state the screen shows, not a failure.
//!
//! Requests follow the Session's `maxCallsInRequest` and `maxObjectsInGet` (RFC 8620 §2): when the
//! calls do not fit one request, a `/get` is sent after its `/query` with the ids it returned
//! instead of a back-reference.
use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

use super::{Batch, CORE_CAPABILITY, Session};
use crate::{Error, http::Client};

pub const CAPABILITY: &str = "urn:stalwart:jmap";

/// Rows per page: a local bound under the server's `maxObjectsInGet`, never above it.
pub const PAGE_SIZE: u64 = 100;

/// Properties read from `x:Account`. `credentials` is never requested: even masked, secrets stay
/// on the server.
const ACCOUNT_PROPERTIES: &[&str] = &[
    "name", "emailAddress", "@type", "description", "roles", "permissions", "quotas",
    "usedDiskQuota", "memberGroupIds", "aliases", "createdAt", "locale", "timeZone",
];
const ROLE_PROPERTIES: &[&str] = &["description", "roleIds", "enabledPermissions", "disabledPermissions"];

/// A management object with a list screen.
#[derive(Clone, Copy, Debug, Deserialize, PartialEq)]
#[serde(rename_all = "camelCase")]
pub enum Object {
    Account,
    Role,
}

impl Object {
    fn name(self) -> &'static str {
        match self {
            Object::Account => "Account",
            Object::Role => "Role",
        }
    }

    fn properties(self) -> &'static [&'static str] {
        match self {
            Object::Account => ACCOUNT_PROPERTIES,
            Object::Role => ROLE_PROPERTIES,
        }
    }

    fn query(self) -> String { format!("x:{}/query", self.name()) }
    fn get(self) -> String { format!("x:{}/get", self.name()) }
    fn query_id(self) -> String { format!("{}Query", self.name()) }
    fn get_id(self) -> String { format!("{}Get", self.name()) }
}

/// One section's answer. `Forbidden` is the server saying this user may not use it.
#[derive(Debug, PartialEq, Serialize)]
#[serde(tag = "kind", rename_all = "camelCase", rename_all_fields = "camelCase")]
pub enum Section<T> {
    Allowed(T),
    Forbidden,
    Failed { error: String },
}

/// One page of a management list, where it starts, and whether more follow.
#[derive(Debug, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Listing {
    pub items: Vec<Value>,
    pub position: u64,
    /// Null when the server did not calculate it.
    pub total: Option<u64>,
    /// Another page exists, or may: without a total a full page cannot be called the end.
    pub more: bool,
}

#[derive(Debug, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct Overview {
    /// The signed-in user's own `x:AccountSettings` singleton.
    pub settings: Section<Value>,
    pub accounts: Section<Listing>,
    pub roles: Section<Listing>,
}

/// The Account management calls go through, decided here once for the GUI and the commands: the
/// server's primary for the capability, else the user's only personal Account offering it. Never a
/// shared Account picked at random: `x:AccountSettings` there would be someone else's settings.
pub fn management_account(session: &Session) -> Option<&str> {
    let offering = session.accounts_with(CAPABILITY);
    if let Some(primary) = session.primary_account(CAPABILITY).filter(|id| offering.contains(id)) {
        return Some(primary);
    }
    let mut personal = offering.into_iter().filter(|id| session.accounts[*id].is_personal);
    match (personal.next(), personal.next()) {
        (Some(only), None) => Some(only),
        _ => None,
    }
}

#[derive(Clone, Copy, Debug)]
struct Limits {
    calls: usize,
    page: u64,
}

fn limits(session: &Session) -> Result<Limits, Error> {
    let read = |name: &str| {
        session.capabilities.get(CORE_CAPABILITY).and_then(|core| core[name].as_u64()).filter(|n| *n > 0)
            .ok_or_else(|| Error::Shape(format!("Session has no valid {name}")))
    };
    Ok(Limits { calls: usize::try_from(read("maxCallsInRequest")?).unwrap_or(usize::MAX), page: read("maxObjectsInGet")?.min(PAGE_SIZE) })
}

type Call = (String, Value, String);

fn query_call(account: &str, object: Object, position: u64, page: u64) -> Call {
    (object.query(), json!({"accountId": account, "position": position, "limit": page, "calculateTotal": true}), object.query_id())
}

fn get_call(account: &str, object: Object, ids: Option<Value>) -> Call {
    let mut args = json!({"accountId": account, "properties": object.properties()});
    match ids {
        Some(ids) => args["ids"] = ids,
        None => args["#ids"] = json!({"resultOf": object.query_id(), "name": object.query(), "path": "/ids"}),
    }
    (object.get(), args, object.get_id())
}

fn find<'a>(batch: &'a Batch, call: &str) -> Option<&'a super::Invocation> {
    batch.method_responses.iter().find(|i| i.call_id == call)
}

fn refused<T>(batch: &Batch, call: &str, name: &str) -> Option<Section<T>> {
    let Some(invocation) = find(batch, call) else {
        return Some(Section::Failed { error: format!("missing response for {name}") });
    };
    if !invocation.is_error() {
        return (invocation.name != name)
            .then(|| Section::Failed { error: format!("expected {name}, got {}", invocation.name) });
    }
    Some(match invocation.error_type() {
        Some("forbidden") => Section::Forbidden,
        kind => {
            let kind = kind.unwrap_or("serverFail");
            match invocation.arguments.get("description").and_then(Value::as_str) {
                Some(text) => Section::Failed { error: format!("{name}: {kind} ({text})") },
                None => Section::Failed { error: format!("{name}: {kind}") },
            }
        }
    })
}

/// A `/query` and its `/get`. The query decides the section: when it is refused, the `/get` fails
/// as a consequence (or is never sent) and says nothing new.
fn listing(batch: &Batch, object: Object, position: u64, page: u64) -> Section<Listing> {
    if let Some(section) = refused(batch, &object.query_id(), &object.query()) {
        return section;
    }
    if let Some(section) = refused(batch, &object.get_id(), &object.get()) {
        return section;
    }
    let query = &find(batch, &object.query_id()).expect("checked").arguments;
    let Some(items) = find(batch, &object.get_id()).expect("checked").arguments["list"].as_array().cloned() else {
        return Section::Failed { error: format!("{} has no list", object.get()) };
    };
    let returned = query["ids"].as_array().map_or(0, Vec::len) as u64;
    let position = query["position"].as_u64().unwrap_or(position);
    let total = query["total"].as_u64();
    Section::Allowed(Listing {
        more: total.map_or(returned >= page, |total| position + returned < total),
        items,
        position,
        total,
    })
}

impl Client {
    /// Send the calls in as few requests as `maxCallsInRequest` allows, answers in one Batch.
    fn stalwart_send(&self, session: &Session, calls: &[Call], limits: Limits) -> Result<Batch, Error> {
        let mut batch = Batch { method_responses: Vec::new(), session_state: None };
        for chunk in calls.chunks(limits.calls) {
            let part = self.request(
                session,
                &[CORE_CAPABILITY, CAPABILITY],
                chunk.iter().map(|(name, args, id)| (name.as_str(), args.clone(), id.as_str())).collect(),
            )?;
            batch.session_state = part.session_state;
            batch.method_responses.extend(part.method_responses);
        }
        Ok(batch)
    }

    /// `lead` calls, then a page of each object. Back-references when everything fits one
    /// request; otherwise the queries first and each `/get` with the ids its query returned.
    fn stalwart_read(&self, session: &Session, account: &str, lead: Vec<Call>, objects: &[(Object, u64)], limits: Limits) -> Result<Batch, Error> {
        let mut calls = lead;
        if calls.len() + 2 * objects.len() <= limits.calls {
            for (object, position) in objects {
                calls.push(query_call(account, *object, *position, limits.page));
                calls.push(get_call(account, *object, None));
            }
            return self.stalwart_send(session, &calls, limits);
        }
        calls.extend(objects.iter().map(|(object, position)| query_call(account, *object, *position, limits.page)));
        let mut batch = self.stalwart_send(session, &calls, limits)?;
        let gets: Vec<Call> = objects.iter().filter_map(|(object, _)| {
            let query = find(&batch, &object.query_id()).filter(|i| i.name == object.query())?;
            Some(get_call(account, *object, Some(query.arguments["ids"].clone())))
        }).collect();
        let rest = self.stalwart_send(session, &gets, limits)?;
        batch.method_responses.extend(rest.method_responses);
        Ok(batch)
    }

    /// The user's settings and the first page of Accounts and Roles, each with its own answer.
    pub fn stalwart_overview(&self, session: &Session, account: &str) -> Result<Overview, Error> {
        let limits = limits(session)?;
        let settings = ("x:AccountSettings/get".to_owned(), json!({"accountId": account}), "settings".to_owned());
        let batch = self.stalwart_read(session, account, vec![settings], &[(Object::Account, 0), (Object::Role, 0)], limits)?;
        Ok(overview(&batch, limits.page))
    }

    /// Another page of one list.
    pub fn stalwart_page(&self, session: &Session, account: &str, object: Object, position: u64) -> Result<Section<Listing>, Error> {
        let limits = limits(session)?;
        let batch = self.stalwart_read(session, account, Vec::new(), &[(object, position)], limits)?;
        Ok(listing(&batch, object, position, limits.page))
    }
}

fn overview(batch: &Batch, page: u64) -> Overview {
    let settings = refused(batch, "settings", "x:AccountSettings/get").unwrap_or_else(|| {
        let args = &find(batch, "settings").expect("checked").arguments;
        match args["list"].as_array().and_then(|list| list.first()) {
            Some(singleton) => Section::Allowed(singleton.clone()),
            None => Section::Failed { error: "x:AccountSettings/get returned no singleton".into() },
        }
    });
    Overview {
        settings,
        accounts: listing(batch, Object::Account, 0, page),
        roles: listing(batch, Object::Role, 0, page),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn batch(responses: Value) -> Batch {
        let method_responses = responses.as_array().unwrap().iter().map(|row| super::super::Invocation {
            name: row[0].as_str().unwrap().into(),
            arguments: row[1].clone(),
            call_id: row[2].as_str().unwrap().into(),
        }).collect();
        Batch { method_responses, session_state: Some("s".into()) }
    }

    fn session(base: &str, core: Value, accounts: Value, primary: Value) -> Session {
        serde_json::from_value(json!({
            "apiUrl": format!("{base}/jmap"),
            "capabilities": {CORE_CAPABILITY: core, CAPABILITY: {}},
            "accounts": accounts,
            "primaryAccounts": primary,
        })).unwrap()
    }

    #[test]
    fn credentials_are_never_requested() {
        assert!(!ACCOUNT_PROPERTIES.contains(&"credentials"));
        let get = get_call("b", Object::Account, None);
        assert!(!get.1["properties"].as_array().unwrap().contains(&json!("credentials")));
        assert_eq!(get.1["#ids"]["resultOf"], "AccountQuery");
    }

    #[test]
    fn the_management_account_is_never_a_shared_one_picked_at_random() {
        let offers = json!({CAPABILITY: {}});
        let accounts = json!({
            "c": {"isPersonal": true, "accountCapabilities": offers},
            "b": {"isPersonal": false, "accountCapabilities": offers},
            "x": {"isPersonal": true, "accountCapabilities": {}},
        });
        let s = session("http://h", json!({}), accounts.clone(), json!({CAPABILITY: "b"}));
        assert_eq!(management_account(&s), Some("b"), "the server's own choice");
        let s = session("http://h", json!({}), accounts.clone(), json!({}));
        assert_eq!(management_account(&s), Some("c"), "the only personal Account offering it");
        let s = session("http://h", json!({}), json!({"b": accounts["b"]}), json!({}));
        assert_eq!(management_account(&s), None, "only a shared Account: no guess");
        let s = session("http://h", json!({}), accounts, json!({CAPABILITY: "x"}));
        assert_eq!(management_account(&s), Some("c"), "a primary that does not offer it is ignored");
    }

    // Measured 2026-12-28 on the local Stalwart: alice reads her settings, and both management
    // queries answer forbidden; the back-referencing gets then fail too.
    #[test]
    fn a_refused_query_is_a_forbidden_section_not_a_failure() {
        let forbidden = json!({"type": "forbidden", "description": "You are not authorized to perform this action"});
        let result = overview(&batch(json!([
            ["x:AccountSettings/get", {"accountId": "c", "list": [{"id": "singleton", "locale": "en-US"}], "notFound": []}, "settings"],
            ["error", forbidden, "AccountQuery"],
            ["error", {"type": "invalidResultReference"}, "AccountGet"],
            ["error", forbidden, "RoleQuery"],
        ])), 100);
        assert_eq!(result.settings, Section::Allowed(json!({"id": "singleton", "locale": "en-US"})));
        assert_eq!(result.accounts, Section::Forbidden);
        assert_eq!(result.roles, Section::Forbidden, "a /get that was never sent is not looked at");
    }

    #[test]
    fn a_cut_list_is_never_presented_as_the_whole() {
        let result = overview(&batch(json!([
            ["x:AccountSettings/get", {"list": [{"id": "singleton"}]}, "settings"],
            ["x:Account/query", {"ids": ["d", "c", "b"], "position": 0, "total": 3}, "AccountQuery"],
            ["x:Account/get", {"list": [{"id": "d"}, {"id": "c"}, {"id": "b"}]}, "AccountGet"],
            ["x:Role/query", {"ids": ["e", "d"], "position": 0, "total": 9}, "RoleQuery"],
            ["x:Role/get", {"list": [{"id": "e"}, {"id": "d"}]}, "RoleGet"],
        ])), 2);
        let Section::Allowed(accounts) = result.accounts else { panic!("accounts") };
        assert!(!accounts.more, "3 of 3");
        let Section::Allowed(roles) = result.roles else { panic!("roles") };
        assert!(roles.more, "2 of 9");
        // No total: a full page may have more behind it, a short one does not.
        let page = |ids: Value| listing(&batch(json!([
            ["x:Role/query", {"ids": ids, "position": 4}, "RoleQuery"],
            ["x:Role/get", {"list": []}, "RoleGet"],
        ])), Object::Role, 4, 2);
        assert!(matches!(page(json!(["a", "b"])), Section::Allowed(Listing { more: true, total: None, position: 4, .. })));
        assert!(matches!(page(json!(["a"])), Section::Allowed(Listing { more: false, .. })));
    }

    type Seen = std::thread::JoinHandle<Vec<Value>>;

    /// Answers one JSON reply per connection and keeps each request body.
    fn serve(replies: Vec<Value>) -> (String, Seen) {
        use std::io::{BufRead, BufReader, Read, Write};
        let listener = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
        let base = format!("http://{}", listener.local_addr().unwrap());
        let server = std::thread::spawn(move || {
            replies.into_iter().map(|reply| {
                let (mut stream, _) = listener.accept().unwrap();
                let mut reader = BufReader::new(&mut stream);
                let mut length = 0;
                loop {
                    let mut line = String::new();
                    reader.read_line(&mut line).unwrap();
                    if line == "\r\n" || line.is_empty() { break; }
                    if let Some(v) = line.to_ascii_lowercase().strip_prefix("content-length:") { length = v.trim().parse().unwrap(); }
                }
                let mut body = vec![0; length];
                reader.read_exact(&mut body).unwrap();
                let reply = reply.to_string();
                write!(stream, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{reply}", reply.len()).unwrap();
                serde_json::from_slice(&body).unwrap()
            }).collect()
        });
        (base, server)
    }

    #[test]
    fn requests_follow_the_session_limits() {
        let answer = |name: &str, args: Value, id: &str| json!({"methodResponses": [[name, args, id]], "sessionState": "s"});
        let (base, server) = serve(vec![
            answer("x:AccountSettings/get", json!({"list": [{"id": "singleton"}]}), "settings"),
            answer("x:Account/query", json!({"ids": ["d", "c"], "position": 0, "total": 3}), "AccountQuery"),
            answer("error", json!({"type": "forbidden"}), "RoleQuery"),
            answer("x:Account/get", json!({"list": [{"id": "d"}, {"id": "c"}]}), "AccountGet"),
        ]);
        let accounts = json!({"c": {"isPersonal": true, "accountCapabilities": {CAPABILITY: {}}}});
        let s = session(&base, json!({"maxCallsInRequest": 1, "maxObjectsInGet": 2}), accounts, json!({}));
        let client = Client::new(crate::http::Credentials { user: "u".into(), secret: "test-only".into() });
        let result = client.stalwart_overview(&s, "c").unwrap();
        let seen = server.join().unwrap();
        assert!(seen.iter().all(|body| body["methodCalls"].as_array().unwrap().len() == 1), "one call per request");
        assert_eq!(seen[1]["methodCalls"][0][1]["limit"], 2, "page within maxObjectsInGet");
        assert_eq!(seen[1]["methodCalls"][0][1]["calculateTotal"], true);
        assert_eq!(seen[3]["methodCalls"][0][1]["ids"], json!(["d", "c"]), "ids passed, not a back-reference");
        assert_eq!(seen.len(), 4, "no /get for the refused Role query");
        assert!(matches!(result.accounts, Section::Allowed(Listing { more: true, total: Some(3), .. })));
        assert_eq!(result.roles, Section::Forbidden);
    }

    fn live(user: &str, variable: &str) -> Result<(Client, Session, String), Box<dyn std::error::Error>> {
        let client = Client::without_redirects(crate::http::Credentials { user: user.into(), secret: std::env::var(variable)? });
        let session = client.session("https://localhost:18881/jmap/session")?;
        let account = management_account(&session).ok_or("no management Account")?.to_owned();
        Ok((client, session, account))
    }

    #[test]
    #[ignore = "requires the local Stalwart interop instance"]
    fn stalwart_admin_and_user_see_different_sections() -> Result<(), Box<dyn std::error::Error>> {
        let (client, session, account) = live("admin@example.org", "AXISMUNDI_FILES_TEST_PASSWORD")?;
        let admin = client.stalwart_overview(&session, &account)?;
        assert!(matches!(admin.settings, Section::Allowed(_)));
        let Section::Allowed(accounts) = admin.accounts else { panic!("admin accounts: {:?}", admin.accounts) };
        assert!(accounts.items.iter().all(|account| account.get("credentials").is_none()));
        assert_eq!(accounts.total, Some(accounts.items.len() as u64), "calculateTotal is honoured");
        // The second page starts where the first did not reach.
        let Section::Allowed(rest) = client.stalwart_page(&session, &account, Object::Role, 1)? else { panic!("roles page") };
        assert_eq!(rest.position, 1);
        let (client, session, account) = live("alice@example.org", "AXISMUNDI_ALICE_TEST_PASSWORD")?;
        let alice = client.stalwart_overview(&session, &account)?;
        assert!(matches!(alice.settings, Section::Allowed(_)));
        assert_eq!((alice.accounts, alice.roles), (Section::Forbidden, Section::Forbidden));
        Ok(())
    }
}
