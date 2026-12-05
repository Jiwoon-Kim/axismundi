//! NON-STANDARD: the multi-Actor C2S Session our Pre-FEP proposes ("ActivityPub C2S Session
//! Discovery"). Discovering its URL (`/.well-known/activitypub`) stays in `discovery`, with the
//! other probes.
use serde::{Deserialize, Serialize};
use serde_json::Value;
use std::collections::BTreeMap;

use crate::{
    Error,
    activitypub::context::{self, Terms},
    http::Client,
};

pub(crate) const SESSION_CONTEXT: &str = include_str!(concat!(
    env!("CARGO_MANIFEST_DIR"),
    "/../../../schemas/activitypub/session/1.jsonld"
));
const SESSION_VOCAB: &str = "https://jiwoon-kim.github.io/axismundi/schemas/activitypub/session#";
const AS_NAME: &str = "https://www.w3.org/ns/activitystreams#name";

#[derive(Clone, Debug, Deserialize, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ActingActor {
    pub id: String,
    pub name: String,
    pub is_personal: bool,
    pub is_read_only: bool,
}

#[derive(Debug)]
pub struct ActingSession {
    pub actors: Vec<ActingActor>,
    pub capabilities: Option<Value>,
    pub primary_accounts: BTreeMap<String, String>,
    pub username: String,
    pub state: String,
}

#[derive(Debug)]
pub enum SessionRead {
    Supported {
        session: ActingSession,
        document: Value,
    },
    UnsupportedContext {
        document: Value,
    },
}

fn compact_session_member<'a>(terms: &Terms, value: &'a Value, term: &str) -> Option<&'a Value> {
    terms.member(value, &format!("{SESSION_VOCAB}{term}"))
}

pub fn advertises_item_properties(document: &Value) -> bool {
    matches!(parse_session(document.clone(), context::by_iri),
        Ok(SessionRead::Supported { session, .. }) if session.capabilities
            .as_ref()
            .and_then(|caps| caps.get(super::super::reader::ITEM_PROPERTIES_CAPABILITY))
            .is_some_and(Value::is_object))
}

fn parse_session(
    document: Value,
    lookup: impl Fn(&str) -> Option<&'static str>,
) -> Result<SessionRead, Error> {
    let Some(terms) = Terms::from_context(&document["@context"], lookup) else {
        return Ok(SessionRead::UnsupportedContext { document });
    };
    let bad = |field| Error::Shape(format!("AP Session: missing, ambiguous or invalid {field}"));
    let accounts = compact_session_member(&terms, &document, "accounts")
        .and_then(Value::as_object)
        .ok_or_else(|| bad("accounts"))?;
    if accounts
        .values()
        .any(|account| account.get("@context").is_some())
    {
        return Ok(SessionRead::UnsupportedContext { document });
    }
    let actors = accounts
        .iter()
        .map(|(id, account)| {
            let name = terms
                .member(account, AS_NAME)
                .and_then(Value::as_str)
                .ok_or_else(|| bad("account name"))?;
            let flag = |name| {
                compact_session_member(&terms, account, name)
                    .and_then(Value::as_bool)
                    .ok_or_else(|| bad(name))
            };
            Ok(ActingActor {
                id: id.clone(),
                name: name.into(),
                is_personal: flag("isPersonal")?,
                is_read_only: flag("isReadOnly")?,
            })
        })
        .collect::<Result<Vec<_>, Error>>()?;
    let required_text = |name| {
        compact_session_member(&terms, &document, name)
            .and_then(Value::as_str)
            .map(str::to_owned)
            .ok_or_else(|| bad(name))
    };
    let primary_accounts: BTreeMap<String, String> = serde_json::from_value(
        compact_session_member(&terms, &document, "primaryAccounts")
            .cloned()
            .ok_or_else(|| bad("primaryAccounts"))?,
    )
    .map_err(|_| bad("primaryAccounts"))?;
    let session = ActingSession {
        actors,
        primary_accounts,
        capabilities: compact_session_member(&terms, &document, "capabilities").cloned(),
        username: required_text("username")?,
        state: required_text("state")?,
    };
    Ok(SessionRead::Supported { session, document })
}

impl Client {
    /// Axismundi's authenticated AP discovery projection.
    pub fn acting_actors(&self, session_url: &str) -> Result<Vec<ActingActor>, Error> {
        match self.read_acting_session(session_url)? {
            SessionRead::Supported { session, .. } => Ok(session.actors),
            SessionRead::UnsupportedContext { .. } => Err(Error::Shape(
                "AP Session: unsupported context version".into(),
            )),
        }
    }

    /// Compatibility projection for consumers that only display Actor IDs and the raw document.
    pub fn acting_session(&self, session_url: &str) -> Result<(Vec<ActingActor>, Value), Error> {
        match self.read_acting_session(session_url)? {
            SessionRead::Supported { session, document } => Ok((session.actors, document)),
            SessionRead::UnsupportedContext { document } => Ok((Vec::new(), document)),
        }
    }

    pub fn read_acting_session(&self, session_url: &str) -> Result<SessionRead, Error> {
        let (body, _) = self.get_with_accept(
            session_url,
            r#"application/ld+json; profile="https://www.w3.org/ns/activitystreams", application/json"#,
        )?;
        let document = serde_json::from_str::<Value>(&body)
            .map_err(|error| Error::Shape(format!("AP Session: {error}")))?;
        parse_session(document, context::by_iri)
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::http::Credentials;
    use std::{
        io::{BufRead, BufReader, Write},
        net::{TcpListener, TcpStream},
        thread,
        time::Duration,
    };
    const V1: &str = "https://jiwoon-kim.github.io/axismundi/schemas/activitypub/session/1.jsonld";
    const V2_FIXTURE: &str = "https://example.test/session/2.jsonld";
    const V2_TABLE: &str = r#"{"@context":{
        "s":"https://jiwoon-kim.github.io/axismundi/schemas/activitypub/session#",
        "as":"https://www.w3.org/ns/activitystreams#",
        "operators":{"@id":"s:accounts","@container":"@id"},
        "preferred":{"@id":"s:primaryAccounts","@container":"@index","@type":"@id"},
        "features":"s:capabilities","login":"s:username","checkpoint":"s:state",
        "label":"as:name","personal":"s:isPersonal","readOnly":"s:isReadOnly"
    }}"#;

    fn send_json(stream: &mut TcpStream, path: &str, content_type: &str, body: Value) {
        stream
            .set_read_timeout(Some(Duration::from_secs(5)))
            .unwrap();
        let mut lines = BufReader::new(&mut *stream).lines();
        assert_eq!(
            lines.next().unwrap().unwrap(),
            format!("GET {path} HTTP/1.1")
        );
        let headers: Vec<_> = lines
            .map(Result::unwrap)
            .take_while(|line| !line.is_empty())
            .collect();
        assert!(headers.iter().any(|line| {
            line.to_ascii_lowercase()
                .starts_with("authorization: basic ")
        }));
        let body = body.to_string();
        write!(stream, "HTTP/1.1 200 OK\r\nContent-Type: {content_type}\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}", body.len()).unwrap();
    }

    #[test]
    fn authenticated_session_preserves_extensions_and_binds_actor_identity() {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let base = format!("http://{}", listener.local_addr().unwrap());
        let id = format!("{base}/actors/one");
        let actor_id = id.clone();
        let server = thread::spawn(move || {
            let session = serde_json::json!({
                "@context": V1,
                "accounts": { (actor_id.clone()): {
                    "name": "Alice", "isPersonal": true, "isReadOnly": false, "extension": 7
                }},
                "primaryAccounts": {"urn:test": actor_id.clone()},
                "username": "alice", "state": "one", "extension": {"keep": true}
            });
            send_json(
                &mut listener.accept().unwrap().0,
                "/session",
                "application/ld+json",
                session,
            );
            send_json(
                &mut listener.accept().unwrap().0,
                "/actors/one",
                "application/activity+json",
                serde_json::json!({"id": actor_id, "type": "Person", "preferredUsername": "same"}),
            );
            send_json(
                &mut listener.accept().unwrap().0,
                "/actors/one",
                "application/activity+json",
                serde_json::json!({"id": "https://other.test/actors/one", "type": "Person"}),
            );
            send_json(
                &mut listener.accept().unwrap().0,
                "/session",
                "application/json",
                serde_json::json!({"@context": V1, "accounts": {}, "primaryAccounts": {}, "username": "alice", "state": "two"}),
            );
        });
        let client = Client::new(Credentials {
            user: "alice".into(),
            secret: "secret".into(),
        });
        let session = format!("{base}/session");
        let (actors, raw) = client.acting_session(&session).unwrap();
        assert_eq!(actors[0].id, id);
        assert_eq!(actors[0].name, "Alice");
        assert!(actors[0].is_personal && !actors[0].is_read_only);
        assert_eq!(raw["accounts"][&id]["extension"], 7);
        assert_eq!(raw["extension"]["keep"], true);
        assert!(
            client
                .session_actor_document(&session, "https://other.test/actor")
                .is_err()
        );
        assert_eq!(
            client.session_actor_document(&session, &id).unwrap()["id"],
            id
        );
        assert!(client.session_actor_document(&session, &id).is_err());
        assert!(client.acting_session(&session).unwrap().0.is_empty());
        server.join().unwrap();
    }

    #[test]
    fn different_terms_resolve_to_the_same_session_iris() {
        let id = "https://example.test/actors/alice";
        let v1 = serde_json::json!({
            "@context": V1, "username": "alice", "state": "one", "capabilities": {},
            "accounts": {(id): {"name":"Alice", "isPersonal":true, "isReadOnly":false}},
            "primaryAccounts": {"urn:test": id}
        });
        let v2 = serde_json::json!({
            "@context": ["https://www.w3.org/ns/activitystreams", V2_FIXTURE],
            "login": "alice", "checkpoint": "one", "features": {},
            "operators": {(id): {"label":"Alice", "personal":true, "readOnly":false}},
            "preferred": {"urn:test": id}
        });
        let SessionRead::Supported { session: first, .. } =
            parse_session(v1, context::by_iri).unwrap()
        else {
            panic!("expected supported v1");
        };
        let SessionRead::Supported {
            session: second,
            document,
        } = parse_session(v2.clone(), |iri| {
            if iri == V2_FIXTURE {
                Some(V2_TABLE)
            } else {
                context::by_iri(iri)
            }
        })
        .unwrap()
        else {
            panic!("expected test v2");
        };
        assert_eq!(document, v2);
        assert_eq!(
            serde_json::to_value(first.actors).unwrap(),
            serde_json::to_value(second.actors).unwrap()
        );
        assert_eq!(first.username, second.username);
        assert_eq!(first.state, second.state);
        assert_eq!(first.primary_accounts, second.primary_accounts);
        assert_eq!(first.capabilities, second.capabilities);
    }

    #[test]
    fn unsupported_context_preserves_the_document_without_a_network_fetch() {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let base = format!("http://{}", listener.local_addr().unwrap());
        let document = serde_json::json!({"@context": [V1, format!("{base}/unbundled.jsonld")],
            "accounts": {}, "primaryAccounts": {}, "username": "alice", "state": "one"});
        let sent = document.clone();
        let server = thread::spawn(move || {
            send_json(
                &mut listener.accept().unwrap().0,
                "/session",
                "application/ld+json",
                sent,
            );
            listener
        });
        let client = Client::new(Credentials {
            user: "alice".into(),
            secret: "secret".into(),
        });
        assert!(
            matches!(client.read_acting_session(&format!("{base}/session")).unwrap(),
            SessionRead::UnsupportedContext { document: raw } if raw == document)
        );
        let listener = server.join().unwrap();
        listener.set_nonblocking(true).unwrap();
        assert_eq!(
            listener.accept().unwrap_err().kind(),
            std::io::ErrorKind::WouldBlock
        );
    }
}
