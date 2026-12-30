//! ActivityPub: dereferencing Actor and ActivityStreams documents. Where these functions settle
//! (a submodule, and its name) is left open until the client grows Inbox/Outbox and C2S.
use serde_json::Value;

use crate::{
    Error,
    http::{Client, Credentials},
};

mod context;
mod images;
pub use images::{read_full_public_image, read_public_image};
pub mod actor_cache;
pub mod likes;
pub mod drafts;
pub mod submission;
mod proxy;
mod view;
pub mod reader;
pub use proxy::ProxyDocument;
pub use view::{LanguageChoice, Languages, ResourceView};
pub mod pre_fep;

impl Client {
    /// Read an Actor in the Session's credential scope, never at another origin.
    pub fn session_actor_document(&self, session_url: &str, actor_id: &str) -> Result<Value, Error> {
        let session = crate::http::checked_http_url(session_url)?;
        let actor = crate::http::checked_http_url(actor_id)?;
        if actor.origin() != session.origin() {
            return Err(Error::Shape("Actor ID is outside the approved AP Session origin".into()));
        }
        let document = self.activitypub_document(actor_id)?;
        if document["id"].as_str() != Some(actor_id) {
            return Err(Error::Shape("Actor document ID does not match the requested URI".into()));
        }
        Ok(document)
    }

    pub fn activitypub_document(&self, url: &str) -> Result<Value, Error> {
        let (body, _) = self.get_with_accept(
            url,
            r#"application/ld+json; profile="https://www.w3.org/ns/activitystreams", application/activity+json"#,
        )?;
        serde_json::from_str(&body).map_err(|error| Error::Shape(format!("ActivityPub: {error}")))
    }

    /// Public dereference: never attach the connection's credentials.
    pub fn public_actor_document(url: &str) -> Result<Value, Error> {
        Self::public_as2_document(url)
    }

    pub fn public_as2_document(url: &str) -> Result<Value, Error> {
        let client = Self::without_redirects(Credentials { user: String::new(), secret: String::new() });
        let response = client.agent.get(url)
            .header("Accept", r#"application/ld+json; profile="https://www.w3.org/ns/activitystreams", application/activity+json"#)
            .call().map_err(|error| Error::Transport(error.to_string()))?;
        let body = Self::read(response)?;
        serde_json::from_str(&body).map_err(|error| Error::Shape(format!("AS2 document: {error}")))
    }
}

#[cfg(test)]
mod tests {
    use crate::http::Client;

    #[test]
    fn public_actor_get_sends_as2_accept_without_credentials() {
        use std::{io::{BufRead, BufReader, Write}, net::TcpListener, thread, time::Duration};
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let address = format!("http://{}/actors/fixture", listener.local_addr().unwrap());
        let expected = address.clone();
        let server = thread::spawn(move || {
            let (mut stream, _) = listener.accept().unwrap();
            stream.set_read_timeout(Some(Duration::from_secs(5))).unwrap();
            let mut accept = false;
            for line in BufReader::new(&mut stream).lines() {
                let line = line.unwrap().to_ascii_lowercase();
                if line.is_empty() { break; }
                assert!(!line.starts_with("authorization:") && !line.starts_with("cookie:"));
                if line.starts_with("accept:") { accept = line.contains("application/ld+json"); }
            }
            assert!(accept);
            let body = serde_json::json!({"id": expected, "type": "Person"}).to_string();
            write!(stream, "HTTP/1.1 200 OK\r\nContent-Type: application/activity+json\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{}", body.len(), body).unwrap();
        });
        assert_eq!(Client::public_actor_document(&address).unwrap()["id"], address);
        server.join().unwrap();
    }
}
