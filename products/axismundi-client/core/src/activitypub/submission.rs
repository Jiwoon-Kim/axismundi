use serde::{Deserialize, Serialize};
use serde_json::Value;

use crate::http::{Client, checked_http_url};

#[derive(Debug, Clone, Serialize, Deserialize, PartialEq)]
#[serde(tag = "state", rename_all = "camelCase")]
pub enum Submission {
    Draft,
    Submitting,
    Accepted { location: Option<String> },
    Unknown,
    Failed { status: u16 },
}

/// What the outbox accepts from this client: a Note, a Create(Note), a plain Like of one Object by URI (no
/// `content`, so not an emoji reaction), or an Undo naming one Activity by URI (the Like button's Unlike). Anything
/// else stays a draft.
pub fn outbox_submission(raw: &str) -> bool {
    serde_json::from_str::<Value>(raw).is_ok_and(|value| {
        let note = |value: &Value| value["type"] == "Note";
        let by_uri = |kind: &str| value["type"] == kind && value["object"].is_string() && value.get("content").is_none();
        note(&value) || value["type"] == "Create" && note(&value["object"]) || by_uri("Like") || by_uri("Undo")
    })
}

impl Client {
    pub fn submit_note(
        &self,
        session: &str,
        outbox: &str,
        key: &str,
        raw: &str,
    ) -> Result<Submission, crate::Error> {
        let session = checked_http_url(session)?;
        let endpoint = checked_http_url(outbox)?;
        if endpoint.origin() != session.origin() || !outbox_submission(raw) {
            return Err(crate::Error::Shape(
                "Invalid outbox submission or outbox origin".into(),
            ));
        }
        let response = match self
            .agent
            .post(endpoint.as_str())
            .header("Authorization", self.authorization())
            .header(
                "Content-Type",
                "application/ld+json; profile=\"https://www.w3.org/ns/activitystreams\"",
            )
            .header("Idempotency-Key", key)
            .send(raw)
        {
            Ok(response) => response,
            Err(_) => return Ok(Submission::Unknown),
        };
        let status = response.status().as_u16();
        Ok(match status {
            200..=299 => Submission::Accepted {
                location: response
                    .headers()
                    .get("Location")
                    .and_then(|value| value.to_str().ok())
                    .and_then(|value| accepted_location(&endpoint, value)),
            },
            400..=499 if !matches!(status, 408 | 409 | 425 | 429) => Submission::Failed { status },
            _ => Submission::Unknown,
        })
    }
}

fn accepted_location(outbox: &url::Url, value: &str) -> Option<String> {
    if value.trim().is_empty() { return None; }
    let resolved = match url::Url::parse(value) {
        Ok(_) => value.to_owned(),
        Err(url::ParseError::RelativeUrlWithoutBase) => outbox.join(value).ok()?.to_string(),
        Err(_) => return None,
    };
    let address = checked_http_url(&resolved).ok()?;
    (address.origin() == outbox.origin()).then_some(resolved)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::http::Credentials;
    use std::{
        io::{BufRead, BufReader, Read, Write},
        net::TcpListener,
    };

    #[test]
    fn the_outbox_gate_admits_notes_and_plain_likes_only() {
        assert!(outbox_submission(r#"{"type":"Note","content":"x"}"#));
        assert!(outbox_submission(r#"{"type":"Create","object":{"type":"Note"}}"#));
        assert!(outbox_submission(r#"{"type":"Like","object":"https://a.example/notes/1"}"#));
        assert!(!outbox_submission(r#"{"type":"Like","object":"https://a.example/notes/1","content":":blob:"}"#));
        assert!(!outbox_submission(r#"{"type":"Like","object":{"id":"https://a.example/notes/1"}}"#));
        assert!(!outbox_submission(r#"{"type":"Announce","object":"https://a.example/notes/1"}"#));
        assert!(outbox_submission(r#"{"type":"Undo","object":"https://a.example/activities/9"}"#));
        assert!(!outbox_submission(r#"{"type":"Undo","object":{"type":"Like","object":"https://a.example/notes/1"}}"#));
    }

    #[test]
    fn submission_posts_exact_bytes_and_keeps_a_valid_location() {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let origin = format!("http://{}", listener.local_addr().unwrap());
        let location = format!("{origin}/activities/1");
        let expected = location.clone();
        let raw = r#"{"type":"Create","actor":{"type":"Person","id":"https://example.test/a"},"object":{"type":"Note","content":"example"}}"#;
        let server = std::thread::spawn(move || {
            let (mut socket, _) = listener.accept().unwrap();
            socket
                .set_read_timeout(Some(std::time::Duration::from_secs(5)))
                .unwrap();
            let mut reader = BufReader::new(&mut socket);
            let mut headers = String::new();
            loop {
                let mut line = String::new();
                assert_ne!(reader.read_line(&mut line).unwrap(), 0);
                if line == "\r\n" {
                    break;
                }
                headers.push_str(&line.to_ascii_lowercase());
            }
            assert!(headers.starts_with("post /advertised-outbox "));
            assert!(headers.contains("idempotency-key: urn:uuid:example"));
            assert!(headers.contains("content-type: application/ld+json; profile=\"https://www.w3.org/ns/activitystreams\""));
            let mut body = vec![0; raw.len()];
            reader.read_exact(&mut body).unwrap();
            assert_eq!(body, raw.as_bytes());
            write!(
                socket,
                "HTTP/1.1 201 Created\r\nLocation: {location}\r\nContent-Length: 0\r\n\r\n"
            )
            .unwrap();
        });
        let client = Client::new(Credentials {
            user: "test".into(),
            secret: "test".into(),
        });
        let result = client
            .submit_note(
                &format!("{origin}/session"),
                &format!("{origin}/advertised-outbox"),
                "urn:uuid:example",
                raw,
            )
            .unwrap();
        assert_eq!(
            result,
            Submission::Accepted {
                location: Some(expected)
            }
        );
        server.join().unwrap();
    }
}
    #[test]
    fn location_uses_outbox_as_base_and_keeps_the_origin_boundary() {
        let outbox = checked_http_url("https://example.test/ap/actor/outbox").unwrap();
        assert_eq!(accepted_location(&outbox, "../activities/1").as_deref(), Some("https://example.test/ap/activities/1"));
        assert_eq!(accepted_location(&outbox, "https://EXAMPLE.test:443/ap/1").as_deref(), Some("https://EXAMPLE.test:443/ap/1"));
        for bad in ["//other.test/ap/1", "http://example.test/ap/1", "https://user@example.test/ap/1", "#fragment", ""] {
            assert_eq!(accepted_location(&outbox, bad), None);
        }
    }
