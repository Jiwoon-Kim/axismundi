//! Collection list projections, separate from the raw resource reader.
use serde::Serialize;
use serde_json::Value;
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
            origin["members"][5]["view"]["object"]["content"],
            "Embedded"
        );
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
    actor: Option<Value>,
    object: Option<Value>,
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
    let terms = terms(document);
    let member = |name: &str| {
        terms
            .as_ref()?
            .member(document, &format!("{AS2}{name}"))
            .cloned()
    };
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
        url: member("url"),
        actor: member("actor"),
        object: member("object"),
    }
}

fn reference(value: &Value) -> Option<String> {
    value
        .as_str()
        .or_else(|| value["id"].as_str())
        .map(str::to_owned)
}

fn member(value: &Value, parent: &Value, partial: bool, locales: &[&str]) -> Option<MemberView> {
    if value.is_string()
        || value
            .as_object()
            .is_some_and(|obj| obj.keys().all(|key| key == "id" || key == "@id"))
    {
        return Some(MemberView::Reference {
            id: value["@id"]
                .as_str()
                .map(str::to_owned)
                .or_else(|| reference(value))?,
        });
    }
    if !value.is_object() {
        return None;
    }
    let mut document = value.clone();
    if document.get("@context").is_none()
        && let Some(context) = parent.get("@context")
    {
        document["@context"] = context.clone();
    }
    let view = item(&document, locales);
    if view.types.iter().any(|kind| {
        matches!(
            kind.as_str(),
            "Link" | "as:Link" | "https://www.w3.org/ns/activitystreams#Link"
        )
    }) {
        let terms = terms(&document)?;
        let href = terms
            .member(&document, &format!("{AS2}href"))?
            .as_str()?
            .to_owned();
        return Some(MemberView::Link {
            href,
            name: view.name,
            media_type: terms
                .member(&document, &format!("{AS2}mediaType"))
                .and_then(Value::as_str)
                .map(str::to_owned),
        });
    }
    Some(MemberView::Embedded {
        partial,
        view: Box::new(view),
    })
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
            .map(values)
            .unwrap_or(&[])
            .iter()
            .filter_map(|value| member(value, document, partial, locales))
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

impl Client {
    pub fn read_collection_projection(&self, url: &Url, canonical: &Url) -> Result<Value, Error> {
        let response = self
            .agent
            .get(url.as_str())
            .header("Accept", "application/activity+json")
            .header("Authorization", self.authorization())
            .call()
            .map_err(|error| Error::Transport(error.to_string()))?;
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
