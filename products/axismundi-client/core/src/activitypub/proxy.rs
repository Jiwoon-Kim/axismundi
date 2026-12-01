use serde::Serialize;
use serde_json::Value;

use crate::{
    Error,
    http::{Client, checked_http_url},
};

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ProxyDocument {
    pub status: u16,
    pub tombstone: bool,
    pub raw: String,
    pub document: Value,
}

impl Client {
    /// Read one resource via the selected Actor's advertised proxy, without following redirects.
    pub fn proxy_document(
        &self,
        session_url: &str,
        actor: &Value,
        target_id: &str,
    ) -> Result<ProxyDocument, Error> {
        let session = checked_http_url(session_url)?;
        let endpoint = actor["endpoints"]["proxyUrl"]
            .as_str()
            .ok_or_else(|| Error::Shape("Actor does not advertise a proxyUrl".into()))?;
        let proxy = checked_http_url(endpoint)?;
        if proxy.origin() != session.origin() {
            return Err(Error::Shape(
                "proxyUrl is outside the approved AP Session origin".into(),
            ));
        }
        let target = url::Url::parse(target_id)
            .map_err(|_| Error::Shape("Invalid ActivityStreams ID".into()))?;
        if !matches!(target.scheme(), "http" | "https")
            || target.host().is_none()
            || !target.username().is_empty()
            || target.password().is_some()
            || target_id.len() > 2048
        {
            return Err(Error::Shape("Invalid ActivityStreams ID".into()));
        }
        let form = url::form_urlencoded::Serializer::new(String::new())
            .append_pair("id", target_id)
            .finish();
        let mut response = self
            .agent
            .post(proxy.as_str())
            .header("Authorization", self.authorization())
            .header("Accept", "application/activity+json, application/ld+json")
            .header("Content-Type", "application/x-www-form-urlencoded")
            .send(form)
            .map_err(|error| Error::Transport(error.to_string()))?;
        let status = response.status().as_u16();
        let raw = response
            .body_mut()
            .with_config()
            .limit(2 * 1024 * 1024)
            .read_to_string()
            .map_err(|error| Error::Transport(format!("reading proxy body: {error}")))?;
        parse_response(status, raw, target_id)
    }
}

fn parse_response(status: u16, raw: String, id: &str) -> Result<ProxyDocument, Error> {
    let document = serde_json::from_str::<Value>(&raw).ok();
    let matched = document
        .as_ref()
        .filter(|doc| doc["id"].as_str() == Some(id));
    let tombstone = matched.and_then(|doc| doc.get("type")).is_some_and(|kind| {
        let matches = |value: &Value| {
            matches!(
                value.as_str(),
                Some("Tombstone" | "https://www.w3.org/ns/activitystreams#Tombstone")
            )
        };
        matches(kind)
            || kind
                .as_array()
                .is_some_and(|types| types.iter().any(matches))
    });
    if !(200..300).contains(&status) && !(status == 410 && tombstone) {
        return Err(Error::Status { status, body: raw });
    }
    let document = matched
        .cloned()
        .ok_or_else(|| Error::Shape("Proxy response ID does not match the requested URI".into()))?;
    Ok(ProxyDocument {
        status,
        tombstone,
        raw,
        document,
    })
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::http::Credentials;
    use serde_json::json;

    #[test]
    fn posts_to_advertised_endpoint_and_does_not_follow_redirect() {
        use std::io::{BufRead, BufReader, Read, Write};
        use std::net::TcpListener;
        use std::time::Duration;

        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let origin = format!("http://{}", listener.local_addr().unwrap());
        let actor = json!({"endpoints":{"proxyUrl":format!("{origin}/advertised?slot=1")}});
        let server = std::thread::spawn(move || {
            let (mut socket, _) = listener.accept().unwrap();
            socket
                .set_read_timeout(Some(Duration::from_secs(5)))
                .unwrap();
            let mut reader = BufReader::new(&mut socket);
            let mut line = String::new();
            reader.read_line(&mut line).unwrap();
            assert_eq!(line.trim_end(), "POST /advertised?slot=1 HTTP/1.1");
            let mut length = 0;
            let mut authorized = false;
            loop {
                line.clear();
                assert_ne!(reader.read_line(&mut line).unwrap(), 0);
                let header = line.trim_end().to_ascii_lowercase();
                if header.is_empty() {
                    break;
                }
                if let Some(value) = header.strip_prefix("content-length:") {
                    length = value.trim().parse().unwrap();
                }
                authorized |= header.starts_with("authorization: basic ");
            }
            let mut body = vec![0; length];
            reader.read_exact(&mut body).unwrap();
            assert!(authorized);
            assert_eq!(
                body,
                b"id=https%3A%2F%2Fexample.test%2Factor%3Fx%3D1%26y%3D2"
            );
            socket.write_all(b"HTTP/1.1 307 Temporary Redirect\r\nLocation: /unexpected\r\nContent-Length: 0\r\nConnection: close\r\n\r\n").unwrap();
        });
        let client = Client::new(Credentials {
            user: "test".into(),
            secret: "test".into(),
        });
        let result = client.proxy_document(
            &format!("{origin}/session"),
            &actor,
            "https://example.test/actor?x=1&y=2",
        );
        server.join().unwrap();
        assert!(matches!(result, Err(Error::Status { status: 307, .. })));
    }

    #[test]
    fn status_and_identity_control_document_disclosure() {
        let id = "https://example.test/object";
        let raw = format!(" {{\"id\":\"{id}\", \"type\":[\"Tombstone\"]}}\n");
        let deleted = parse_response(410, raw.clone(), id).unwrap();
        assert!(deleted.tombstone);
        assert_eq!(deleted.raw, raw);
        assert!(matches!(
            parse_response(403, raw.clone(), id),
            Err(Error::Status { status: 403, .. })
        ));
        assert!(matches!(
            parse_response(410, raw.clone(), "https://example.test/other"),
            Err(Error::Status { status: 410, .. })
        ));
        assert!(matches!(
            parse_response(200, raw, "https://example.test/other"),
            Err(Error::Shape(_))
        ));
    }

    #[test]
    fn rejects_cross_origin_proxy_before_network() {
        let client = Client::new(Credentials {
            user: "test".into(),
            secret: "test".into(),
        });
        let actor = json!({"endpoints":{"proxyUrl":"http://127.0.0.1:2/proxy"}});
        assert!(matches!(
            client.proxy_document(
                "http://127.0.0.1:1/session",
                &actor,
                "https://example.test/actor"
            ),
            Err(Error::Shape(_))
        ));
    }
}
