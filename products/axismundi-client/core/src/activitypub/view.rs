use serde::Serialize;
use serde_json::Value;

use super::context::{Terms, by_iri};

#[derive(Serialize)]
pub struct ResourceView {
    pub id: String,
    pub name: Option<String>,
    pub summary: Option<String>,
    pub content: Option<String>,
    pub collections: Vec<(&'static str, String)>,
    pub first: Option<String>,
    pub next: Option<String>,
    pub items: Vec<String>,
    pub object: Option<String>,
    pub media: Vec<String>,
    pub images: Vec<RemoteImage>,
}

#[derive(Serialize)]
pub struct RemoteImage {
    pub url: String,
}

fn has_type(value: &Value, kind: &str) -> bool {
    let values = value
        .as_array()
        .map(Vec::as_slice)
        .unwrap_or_else(|| std::slice::from_ref(value));
    values.iter().any(|value| {
        value.as_str().is_some_and(|name| {
            name == kind
                || name.strip_prefix("as:") == Some(kind)
                || name.strip_prefix("https://www.w3.org/ns/activitystreams#") == Some(kind)
        })
    })
}

fn reference(value: &Value) -> Option<String> {
    let id = value
        .as_str()
        .or_else(|| value.get("id")?.as_str())
        .or_else(|| value.get("href")?.as_str())?;
    let url = url::Url::parse(id).ok()?;
    (matches!(url.scheme(), "http" | "https")
        && url.username().is_empty()
        && url.password().is_none())
    .then(|| id.to_owned())
}

fn references(value: &Value) -> Vec<String> {
    value
        .as_array()
        .map(Vec::as_slice)
        .unwrap_or_else(|| std::slice::from_ref(value))
        .iter()
        .filter_map(reference)
        .collect()
}

impl ResourceView {
    pub fn from_document(document: &Value, id: String) -> Self {
        const AS2: &str = "https://www.w3.org/ns/activitystreams";
        let context = &document["@context"];
        let entries = context
            .as_array()
            .map(Vec::as_slice)
            .unwrap_or_else(|| std::slice::from_ref(context));
        // The server's known extension contexts remain opaque. Never resolve their members.
        let protected = [
            "id",
            "href",
            "type",
            "name",
            "summary",
            "content",
            "inbox",
            "outbox",
            "liked",
            "first",
            "next",
            "items",
            "orderedItems",
            "object",
            "icon",
            "image",
            "attachment",
            "url",
            "as",
        ];
        let safe = entries.iter().all(|entry| match entry {
            Value::String(iri) => {
                by_iri(iri) == by_iri(AS2)
                    || matches!(
                        iri.as_str(),
                        "https://w3id.org/security/v1" | "https://purl.archive.org/miscellany/1"
                    )
            }
            Value::Object(map) => map
                .keys()
                .all(|key| !key.starts_with('@') && !protected.contains(&key.as_str())),
            _ => false,
        });
        let terms = (safe
            && entries.iter().any(|entry| {
                entry
                    .as_str()
                    .is_some_and(|iri| by_iri(iri).is_some() && by_iri(iri) == by_iri(AS2))
            }))
        .then(|| Terms::from_context(&Value::String(AS2.into()), by_iri))
        .flatten();
        let member = |key: &str| {
            let iri = if key == "inbox" {
                "http://www.w3.org/ns/ldp#inbox".into()
            } else {
                format!("{AS2}#{key}")
            };
            terms.as_ref()?.member(document, &iri)
        };
        let text = |key| member(key).and_then(Value::as_str).map(str::to_owned);
        let link = |key| member(key).and_then(reference);
        let types = terms
            .as_ref()
            .and_then(|terms| terms.member(document, "@type"));
        let actor = types.is_some_and(|types| {
            ["Person", "Group", "Organization", "Application", "Service"]
                .iter()
                .any(|kind| has_type(types, kind))
        });
        let note = types.is_some_and(|types| has_type(types, "Note"));
        let candidate = if actor {
            member("icon")
        } else if note {
            member("attachment")
        } else {
            None
        };
        let mut images = std::collections::BTreeSet::new();
        if let Some(value) = candidate {
            let entries = value
                .as_array()
                .map(Vec::as_slice)
                .unwrap_or_else(|| std::slice::from_ref(value));
            for entry in entries {
                if entry.get("@context").is_some() || (!actor && !has_type(&entry["type"], "Image"))
                {
                    continue;
                }
                for url in entry.get("url").map(references).unwrap_or_else(|| {
                    if actor && entry.is_string() {
                        references(entry)
                    } else {
                        Vec::new()
                    }
                }) {
                    if url::Url::parse(&url).is_ok_and(|parsed| parsed.scheme() == "https") {
                        images.insert(url);
                    }
                }
            }
        }
        let media = ["icon", "image", "attachment", "url"]
            .into_iter()
            .filter_map(member)
            .flat_map(|value| {
                value
                    .as_array()
                    .map(Vec::as_slice)
                    .unwrap_or_else(|| std::slice::from_ref(value))
                    .iter()
                    .flat_map(|entry| {
                        entry
                            .get("url")
                            .map(references)
                            .unwrap_or_else(|| references(entry))
                    })
            })
            .collect();
        Self {
            id,
            name: text("name"),
            summary: text("summary"),
            content: text("content"),
            collections: ["inbox", "outbox", "liked"]
                .into_iter()
                .filter_map(|kind| link(kind).map(|address| (kind, address)))
                .collect(),
            first: link("first"),
            next: link("next"),
            items: member("orderedItems")
                .or_else(|| member("items"))
                .map(references)
                .unwrap_or_default(),
            object: link("object"),
            media,
            images: images.into_iter().map(|url| RemoteImage { url }).collect(),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn image_projection_limits_roles_and_ignores_unregistered_sensitive_fields() {
        let note = json!({
            "@context":"https://www.w3.org/ns/activitystreams", "type":"Note",
            "attachment":[
                {"type":"Image","url":"https://example.test/image","sensitive":true},
                {"type":"Image","url":"http://localhost/image"},
                {"type":"Video","url":"https://example.test/movie"}
            ],
            "image":{"type":"Image","url":"https://example.test/banner"}
        });
        let view = ResourceView::from_document(&note, "urn:test:note".into());
        assert_eq!(view.images.len(), 1);
        assert_eq!(view.images[0].url, "https://example.test/image");
        assert_eq!(
            serde_json::to_value(&view.images).unwrap(),
            json!([{"url":"https://example.test/image"}])
        );
        let actor = json!({"@context":"https://www.w3.org/ns/activitystreams","type":"Person",
            "sensitive":true,"icon":{"type":"Image","url":"https://example.test/avatar"}});
        let view = ResourceView::from_document(&actor, "urn:test:actor".into());
        assert_eq!(view.images.len(), 1);
        assert_eq!(view.images[0].url, "https://example.test/avatar");
    }

    #[test]
    fn actor_collections_include_the_ldp_inbox() {
        let actor = json!({
            "@context": "https://www.w3.org/ns/activitystreams",
            "inbox": "https://example.test/inbox",
            "outbox": "https://example.test/outbox"
        });
        let view = ResourceView::from_document(&actor, "https://example.test/actor".into());
        assert_eq!(
            view.collections,
            vec![
                ("inbox", "https://example.test/inbox".into()),
                ("outbox", "https://example.test/outbox".into()),
            ]
        );
    }
}
