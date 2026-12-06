//! Collection list projections, separate from the raw resource reader.
use serde::Serialize;
use serde_json::Value;
use std::time::{Duration, Instant};
use url::Url;

use super::{ResourceView, view::resource_terms};
use crate::{
    Error,
    http::{Client, checked_http_url},
};

pub const ITEM_PROPERTIES_CAPABILITY: &str =
    "https://jiwoon-kim.github.io/axismundi/schemas/activitypub/session#collectionItemProperties";
const AS2: &str = "https://www.w3.org/ns/activitystreams#";

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn projection_reads_are_spaced_and_serialized() {
        use std::io::{BufRead, BufReader, Write};
        use std::net::TcpListener;
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        let origin = format!("http://{}", listener.local_addr().unwrap());
        let canonical = Url::parse(&format!("{origin}/collections/one?page=1")).unwrap();
        let body = json!({"id": canonical.as_str(), "type": "OrderedCollectionPage"}).to_string();
        let server = std::thread::spawn(move || {
            let mut arrivals = Vec::new();
            for _ in 0..3 {
                let (mut socket, _) = listener.accept().unwrap();
                let mut reader = BufReader::new(&mut socket);
                loop {
                    let mut line = String::new();
                    assert_ne!(reader.read_line(&mut line).unwrap(), 0);
                    if line.trim().is_empty() { break; }
                }
                arrivals.push(Instant::now());
                write!(socket, "HTTP/1.1 200 OK\r\nContent-Length: {}\r\nConnection: close\r\n\r\n{body}", body.len()).unwrap();
            }
            arrivals
        });
        let client = Client::new(crate::http::Credentials { user: "test".into(), secret: "test".into() });
        let target = Url::parse(&format!("{canonical}&itemProperties=name")).unwrap();
        client.read_collection_projection(&target, &canonical).unwrap();
        // Two at once still reach the server one after the other, each spaced from the last.
        std::thread::scope(|scope| {
            for _ in 0..2 {
                scope.spawn(|| client.read_collection_projection(&target, &canonical).unwrap());
            }
        });
        let arrivals = server.join().unwrap();
        for pair in arrivals.windows(2) {
            assert!(pair[1] - pair[0] >= PROJECTION_SPACING, "{:?}", pair[1] - pair[0]);
        }
    }

    #[test]
    fn collection_members_keep_form_order_and_distinct_actor_ids() {
        let page = json!({
            "@context": "https://www.w3.org/ns/activitystreams",
            "id":"https://example.test/page", "type":"OrderedCollectionPage",
            "partOf":"https://example.test/root", "next":"https://example.test/page?cursor=2",
            "orderedItems":[
                "https://example.test/unknown",
                {"id":"https://example.test/a","type":"Person","preferredUsername":"same"},
                {"id":"https://example.test/b","type":"Person","preferredUsername":"same","nameMap":{"ko":"Name"}},
                {"id":"https://example.test/link-id","type":"Link","href":"https://example.test/target"},
                {"id":"https://example.test/folder","type":"Collection"},
                {"id":"https://example.test/create","type":"Create","object":{"id":"https://example.test/note","type":"Note","content":"Embedded"}}
            ]
        });
        let projected =
            serde_json::to_value(collection_page(&page, true, &["ko"]).unwrap()).unwrap();
        assert!(projected["totalItems"].is_null());
        assert_eq!(projected["next"], page["next"]);
        assert_eq!(projected["members"][0]["form"], "reference");
        assert_eq!(
            projected["members"][1]["view"]["id"],
            "https://example.test/a"
        );
        assert_eq!(
            projected["members"][2]["view"]["id"],
            "https://example.test/b"
        );
        assert_eq!(projected["members"][2]["view"]["name"], "Name");
        assert_eq!(
            projected["members"][3]["href"],
            "https://example.test/target"
        );
        assert_eq!(
            projected["members"][4]["view"]["types"],
            json!(["Collection"])
        );
        assert_eq!(projected["members"][5]["partial"], true);
        let origin = serde_json::to_value(collection_page(&page, false, &[]).unwrap()).unwrap();
        assert_eq!(origin["members"][5]["partial"], false);
        assert_eq!(
            origin["members"][5]["view"]["object"]["view"]["content"],
            "Embedded"
        );
    }

    #[test]
    fn activity_feed_members_preserve_snapshots_and_unreadable_rows_in_order() {
        let page = json!({
            "id": "https://example.test/page", "type": "OrderedCollectionPage",
            "orderedItems": [
                {"type":"Create","actor":{"id":"https://example.test/actor"},
                    "published":"2026-12-05T01:00:00Z","object":"https://example.test/note#part"},
                {"@context":["https://www.w3.org/ns/activitystreams",{"toot":"https://example.test/ns#"}],
                    "type":"Announce","object":{"type":"Note","id":"https://example.test/note","content":"old"}},
                {"type":"Update","object":{"type":"Note","content":"as received"}},
                {"type":"Delete","object":[{"type":"Link","id":"https://example.test/link","href":"https://example.test/note"}]},
                {"@context":{"id":"https://example.test/unknown"},"type":"Create","object":"https://example.test/private"},
                {"type":"Create"}
            ]
        });
        let result = serde_json::to_value(collection_page(&page, false, &[]).unwrap()).unwrap();
        let rows = result["members"].as_array().unwrap();
        assert_eq!(rows.len(), 6);
        assert_eq!(rows[0]["view"]["published"], "2026-12-05T01:00:00Z");
        assert_eq!(
            rows[0]["view"]["actor"],
            json!(["https://example.test/actor"])
        );
        assert_eq!(
            rows[0]["view"]["object"],
            json!({"form":"reference","id":"https://example.test/note#part"})
        );
        assert_eq!(rows[1]["view"]["object"]["identified"], true);
        assert_eq!(rows[2]["view"]["object"]["identified"], false);
        assert_eq!(rows[2]["view"]["object"]["view"]["content"], "as received");
        assert_eq!(
            rows[3]["view"]["object"]["items"][0]["id"],
            "https://example.test/note"
        );
        assert_eq!(rows[4], json!({"form":"unreadable"}));
        assert!(rows[5]["view"]["object"].is_null());
    }

    #[test]
    fn projection_is_opt_in_local_and_preserves_page_selection() {
        let session = "https://example.test/wp-json/axismundi/activitypub/v1/session";
        let page = "https://example.test/wp-json/axismundi/activitypub/collections/11111111-1111-1111-1111-111111111111?page=2&itemProperties=icon";
        let fields = ["name".into(), "image".into()];
        let (request, canonical) = projected_url(session, true, page, Some(&fields)).unwrap();
        assert_eq!(request.query(), Some("page=2&itemProperties=name%2Cimage"));
        assert_eq!(canonical.query(), Some("page=2"));
        assert!(projected_url(session, false, page, Some(&fields)).is_none());
        assert!(
            projected_url(
                session,
                true,
                &page.replace("example.test", "remote.test"),
                Some(&fields)
            )
            .is_none()
        );
        assert!(
            projected_url(
                session,
                true,
                &page.replace("/collections/", "/actors/"),
                Some(&fields)
            )
            .is_none()
        );
    }
}

#[derive(Serialize)]
#[serde(tag = "form", rename_all = "camelCase")]
pub enum MemberView {
    Unreadable,
    Reference {
        id: String,
    },
    Link {
        href: String,
        name: Option<String>,
        #[serde(rename = "mediaType")]
        media_type: Option<String>,
    },
    Embedded {
        partial: bool,
        view: Box<ItemView>,
    },
}

#[derive(Serialize)]
#[serde(tag = "form", rename_all = "camelCase")]
pub enum ActivityObject {
    Reference {
        id: String,
    },
    Embedded {
        view: Box<ItemView>,
        identified: bool,
    },
    List {
        items: Vec<ActivityObject>,
    },
    Unreadable,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ItemView {
    id: String,
    name: Option<String>,
    name_lang: Option<String>,
    summary: Option<String>,
    summary_lang: Option<String>,
    preferred_username: Option<String>,
    content: Option<String>,
    content_lang: Option<String>,
    content_media_type: Option<String>,
    published: Option<String>,
    media_refs: Vec<super::view::MediaRef>,
    types: Vec<String>,
    name_map: Option<Value>,
    summary_map: Option<Value>,
    url: Option<Value>,
    actor: Option<Vec<String>>,
    object: Option<ActivityObject>,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct CollectionPage {
    id: String,
    members: Vec<MemberView>,
    first: Option<String>,
    next: Option<String>,
    prev: Option<String>,
    part_of: Option<String>,
    total_items: Option<u64>,
}

fn values(value: &Value) -> &[Value] {
    value
        .as_array()
        .map(Vec::as_slice)
        .unwrap_or_else(|| std::slice::from_ref(value))
}

fn terms(document: &Value) -> Option<super::context::Terms> {
    resource_terms(
        document
            .get("@context")
            .filter(|v| !v.is_null())
            .map(values)
            .unwrap_or(&[]),
    )
}

pub fn item(document: &Value, locales: &[&str]) -> ItemView {
    item_at_depth(document, locales, true)
}

fn item_at_depth(document: &Value, locales: &[&str], expand_object: bool) -> ItemView {
    let terms = terms(document);
    let member = |name: &str| terms.as_ref()?.member(document, &format!("{AS2}{name}"));
    let id = terms
        .as_ref()
        .and_then(|t| t.member(document, "@id"))
        .and_then(Value::as_str)
        .unwrap_or_default();
    let types = terms
        .as_ref()
        .and_then(|t| t.member(document, "@type"))
        .map(values)
        .unwrap_or(&[])
        .iter()
        .filter_map(Value::as_str)
        .map(str::to_owned)
        .collect();
    let map = |name: &str| {
        terms
            .as_ref()?
            .language_members(document, &format!("{AS2}{name}"))
            .1
            .cloned()
    };
    let resource = ResourceView::from_document_for_locales(document, id.into(), locales);
    ItemView {
        id: resource.id,
        name: resource.name,
        name_lang: resource.name_lang,
        summary: resource.summary,
        summary_lang: resource.summary_lang,
        preferred_username: resource.preferred_username,
        content: resource.content,
        content_lang: resource.content_lang,
        content_media_type: resource.content_media_type,
        published: resource.published,
        media_refs: resource.media_refs,
        types,
        name_map: map("name"),
        summary_map: map("summary"),
        url: member("url").cloned(),
        actor: member("actor").map(|actor| {
            values(actor)
                .iter()
                .filter_map(|value| target_id(value, document))
                .collect()
        }),
        object: member("object")
            .filter(|_| expand_object)
            .and_then(|object| {
                if let Some(list) = object.as_array() {
                    let items: Vec<_> = list
                        .iter()
                        .filter_map(|value| activity_object(value, document, locales))
                        .collect();
                    (!items.is_empty()).then_some(ActivityObject::List { items })
                } else {
                    activity_object(object, document, locales)
                }
            }),
    }
}

fn scoped_document(value: &Value, parent: &Value) -> Value {
    let mut document = value.clone();
    if document.get("@context").is_none()
        && let Some(context) = parent.get("@context")
    {
        document["@context"] = context.clone();
    }
    document
}

fn http_id(value: &Value) -> Option<String> {
    let id = value.as_str()?;
    let url = Url::parse(id).ok()?;
    (matches!(url.scheme(), "http" | "https")
        && url.host().is_some()
        && url.username().is_empty()
        && url.password().is_none()
        && id.len() <= 2048)
        .then(|| id.to_owned())
}

fn is_link(terms: &super::context::Terms, document: &Value) -> bool {
    terms
        .member(document, "@type")
        .map(values)
        .unwrap_or(&[])
        .iter()
        .any(|kind| {
            matches!(
                kind.as_str(),
                Some("Link" | "as:Link" | "https://www.w3.org/ns/activitystreams#Link")
            )
        })
}

fn target_id(value: &Value, parent: &Value) -> Option<String> {
    if !value.is_object() {
        return http_id(value);
    }
    let document = scoped_document(value, parent);
    let terms = terms(&document)?;
    let property = if is_link(&terms, &document) {
        "https://www.w3.org/ns/activitystreams#href"
    } else {
        "@id"
    };
    http_id(terms.member(&document, property)?)
}

fn activity_object(value: &Value, parent: &Value, locales: &[&str]) -> Option<ActivityObject> {
    if !value.is_object() {
        return http_id(value).map(|id| ActivityObject::Reference { id });
    }
    let document = scoped_document(value, parent);
    let Some(terms) = terms(&document) else {
        return Some(ActivityObject::Unreadable);
    };
    let link = is_link(&terms, &document);
    let id = target_id(value, parent);
    if link
        || value
            .as_object()?
            .keys()
            .all(|key| matches!(key.as_str(), "id" | "@id" | "@context"))
    {
        return Some(
            id.map_or(ActivityObject::Unreadable, |id| ActivityObject::Reference {
                id,
            }),
        );
    }
    let mut view = item_at_depth(&document, locales, false);
    let identified = id.is_some();
    view.id = id.unwrap_or_default();
    Some(ActivityObject::Embedded {
        view: Box::new(view),
        identified,
    })
}

fn reference(value: &Value) -> Option<String> {
    value
        .as_str()
        .or_else(|| value["id"].as_str())
        .map(str::to_owned)
}

fn member(value: &Value, parent: &Value, partial: bool, locales: &[&str]) -> MemberView {
    if value.is_string()
        || value
            .as_object()
            .is_some_and(|obj| obj.keys().all(|key| key == "id" || key == "@id"))
    {
        return value["@id"]
            .as_str()
            .map(str::to_owned)
            .or_else(|| reference(value))
            .filter(|id| !id.is_empty())
            .map_or(MemberView::Unreadable, |id| MemberView::Reference { id });
    }
    if !value.is_object() {
        return MemberView::Unreadable;
    }
    let document = scoped_document(value, parent);
    let Some(terms) = terms(&document) else {
        return MemberView::Unreadable;
    };
    let view = item(&document, locales);
    if is_link(&terms, &document) {
        let Some(href) = terms
            .member(&document, &format!("{AS2}href"))
            .and_then(http_id)
        else {
            return MemberView::Unreadable;
        };
        return MemberView::Link {
            href,
            name: view.name,
            media_type: terms
                .member(&document, &format!("{AS2}mediaType"))
                .and_then(Value::as_str)
                .map(str::to_owned),
        };
    }
    MemberView::Embedded {
        partial,
        view: Box::new(view),
    }
}

pub fn collection_page(
    document: &Value,
    partial: bool,
    locales: &[&str],
) -> Result<CollectionPage, Error> {
    let terms =
        terms(document).ok_or_else(|| Error::Shape("Unsupported collection context".into()))?;
    let get = |name: &str| terms.member(document, &format!("{AS2}{name}"));
    let nav = |name| get(name).and_then(reference);
    let id = terms
        .member(document, "@id")
        .and_then(Value::as_str)
        .ok_or_else(|| Error::Shape("Collection has no ID".into()))?;
    let kinds = terms.member(document, "@type").map(values).unwrap_or(&[]);
    if !kinds.iter().filter_map(Value::as_str).any(|kind| {
        matches!(
            kind.strip_prefix(AS2)
                .or_else(|| kind.strip_prefix("as:"))
                .unwrap_or(kind),
            "Collection" | "OrderedCollection" | "CollectionPage" | "OrderedCollectionPage"
        )
    }) {
        return Err(Error::Shape(
            "Expected an ActivityStreams Collection".into(),
        ));
    }
    Ok(CollectionPage {
        id: id.to_owned(),
        first: nav("first"),
        next: nav("next"),
        prev: nav("prev"),
        part_of: nav("partOf"),
        total_items: get("totalItems").and_then(Value::as_u64),
        members: get("orderedItems")
            .or_else(|| get("items"))
            .filter(|value| !value.is_null())
            .map(values)
            .unwrap_or(&[])
            .iter()
            .map(|value| member(value, document, partial, locales))
            .collect(),
    })
}

/// Return a credentialled GET target only for the approved, versionless local collections route.
pub fn projected_url(
    session: &str,
    advertised: bool,
    target: &str,
    properties: Option<&[String]>,
) -> Option<(Url, Url)> {
    if !advertised {
        return None;
    }
    let session = checked_http_url(session).ok()?;
    let mut url = checked_http_url(target).ok()?;
    let root = session.path().strip_suffix("/v1/session")?;
    let tail = url
        .path()
        .strip_prefix(root)?
        .strip_prefix("/collections/")?;
    if url.origin() != session.origin()
        || tail.len() != 36
        || !tail.bytes().all(|b| b.is_ascii_hexdigit() || b == b'-')
    {
        return None;
    }
    let pairs: Vec<_> = url.query_pairs().into_owned().collect();
    if pairs
        .iter()
        .any(|(key, _)| key != "itemProperties" && key != "page")
    {
        return None;
    }
    let previous = pairs
        .iter()
        .find(|(key, _)| key == "itemProperties")
        .map(|(_, value)| value.clone());
    let selection = properties.map(|fields| fields.join(",")).or(previous)?;
    if selection.is_empty() {
        return None;
    }
    url.set_query(None);
    for (key, value) in pairs.iter().filter(|(key, _)| key != "itemProperties") {
        url.query_pairs_mut().append_pair(key, value);
    }
    let canonical = url.clone();
    url.query_pairs_mut()
        .append_pair("itemProperties", &selection);
    Some((url, canonical))
}

/// Gap between direct collection projection reads (see `read_collection_projection`).
const PROJECTION_SPACING: Duration = Duration::from_millis(350);

impl Client {
    pub fn read_collection_projection(&self, url: &Url, canonical: &Url) -> Result<Value, Error> {
        // Measured 2026-12-06 on a WP.com Atomic host: an authenticated read sent right after (or
        // alongside) the previous one is refused with 429 in ~200 ms, before WordPress answers;
        // 300 ms apart, every read succeeded. So these reads go one at a time, spaced from the
        // previous one's end. Paced up front rather than retried, so a refusal stays visible.
        let mut last = self.ap_projection_last.lock().unwrap_or_else(|poisoned| poisoned.into_inner());
        if let Some(wait) = last.and_then(|at| PROJECTION_SPACING.checked_sub(at.elapsed())) {
            std::thread::sleep(wait);
        }
        let response = self
            .agent
            .get(url.as_str())
            .header("Accept", "application/activity+json")
            .header("Authorization", self.authorization())
            .call()
            .map_err(|error| Error::Transport(error.to_string()));
        *last = Some(Instant::now());
        drop(last);
        let response = response?;
        let status = response.status().as_u16();
        if !(200..300).contains(&status) {
            // Diagnostics while the cause of that refusal is unknown (root vs `first` page, which
            // layer answered). Headers only: never the Authorization header or the response body.
            let header = |name| response.headers().get(name).and_then(|value| value.to_str().ok());
            eprintln!(
                "collection projection: HTTP {status} direct GET {} page={} retry-after={:?} server={:?} x-ac={:?}",
                canonical.path(),
                canonical.query_pairs().any(|(key, _)| key == "page"),
                header("Retry-After"),
                header("Server"),
                header("X-ac"),
            );
        }
        let document: Value = serde_json::from_str(&Self::read(response)?)
            .map_err(|error| Error::Shape(error.to_string()))?;
        if document["id"].as_str() != Some(canonical.as_str()) {
            return Err(Error::Shape(
                "Collection ID does not match the requested URI".into(),
            ));
        }
        Ok(document)
    }
}
