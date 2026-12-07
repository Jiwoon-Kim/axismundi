//! Collection list projections, separate from the raw resource reader.
use serde::Serialize;
use serde_json::Value;
use std::time::{Duration, Instant};
use url::Url;

use super::{ResourceView, view::{LanguageChoice, resource_terms}};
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

    #[test]
    fn key_terms_say_what_each_key_means_without_dropping_any() {
        let terms = key_terms(&json!({
            "@context": ["https://www.w3.org/ns/activitystreams", {"ex": "https://example.test/ns#"}],
            "type": "Note", "content": "hi", "contentMap": {"en": "hi"}, "as:to": ["as:Public"],
            "https://example.test/ns#flag": true, "ex:color": "red", "mystery": 1, "odd:thing": 2,
        }));
        let by = |key: &str| terms.iter().find(|term| term.key == key).unwrap();
        assert_eq!(terms.len(), 9);
        assert_eq!(by("@context").status, "keyword");
        assert_eq!((by("content").status, by("content").iri.as_deref()), ("term", Some("https://www.w3.org/ns/activitystreams#content")));
        assert!(by("contentMap").language_map && by("contentMap").iri == by("content").iri);
        assert_eq!(by("as:to").iri.as_deref(), Some("https://www.w3.org/ns/activitystreams#to"));
        assert_eq!(by("https://example.test/ns#flag").status, "iri");
        // The inline prefix is an unknown context: not resolved, like any term outside the bundled contexts.
        assert_eq!((by("ex:color").status, by("mystery").status, by("odd:thing").status), ("undefined", "undefined", "undefined"));
    }
    use serde_json::json;

    #[test]
    fn item_keeps_authorship_addressing_and_tags_apart_from_attachments() {
        let view = serde_json::to_value(item(&json!({
            "@context": ["https://www.w3.org/ns/activitystreams", {"Hashtag": "as:Hashtag"}],
            "id": "https://a.example/notes/1", "type": "Note",
            "attributedTo": "https://a.example/users/alice",
            "inReplyTo": "https://b.example/notes/0",
            "updated": "2026-12-06T01:02:03Z",
            "url": ["https://a.example/@alice/1", {"type": "Link", "href": "https://a.example/notes/1.html", "mediaType": "text/html"}],
            "to": ["as:Public"], "cc": ["https://a.example/users/alice/followers"],
            "bto": ["https://c.example/users/private"], "bcc": ["https://c.example/users/hidden"],
            "replies": {"id": "https://a.example/notes/1/replies", "type": "Collection",
                "first": {"type": "CollectionPage", "items": []}},
            "likes": {"id": "https://a.example/notes/1/likes", "type": "Collection", "totalItems": 3},
            "shares": "https://a.example/notes/1/shares",
            "tag": [
                {"type": "Mention", "href": "https://b.example/users/bob", "name": "@bob@b.example"},
                {"type": "Hashtag", "href": "https://a.example/tags/cats", "name": "#cats"},
                {"type": "Emoji", "id": "https://a.example/emoji/1", "name": ":blob:",
                 "icon": {"type": "Image", "url": "https://a.example/emoji/blob.png"}}
            ],
            "attachment": [{"type": "Document", "mediaType": "image/png", "url": "https://a.example/m/1.png",
                "width": 640, "height": 480}]
        }), &[])).unwrap();
        assert_eq!(view["attributedTo"], json!(["https://a.example/users/alice"]));
        assert_eq!(view["inReplyTo"], json!(["https://b.example/notes/0"]));
        assert_eq!(view["updated"], "2026-12-06T01:02:03Z");
        assert_eq!(view["replies"], json!({"id": "https://a.example/notes/1/replies", "totalItems": null}));
        assert_eq!(view["likes"], json!({"id": "https://a.example/notes/1/likes", "totalItems": 3}));
        assert_eq!(view["shares"], json!({"id": "https://a.example/notes/1/shares", "totalItems": null}));
        assert_eq!(view["urls"], json!(["https://a.example/@alice/1", "https://a.example/notes/1.html"]));
        assert_eq!(view["to"], json!([PUBLIC]));
        assert_eq!(view["cc"], json!(["https://a.example/users/alice/followers"]));
        // The server removes bto/bcc for anyone not entitled to them (ActivityPub 6); what arrives is drawn.
        assert_eq!(view["bto"], json!(["https://c.example/users/private"]));
        assert_eq!(view["bcc"], json!(["https://c.example/users/hidden"]));
        let tags = view["tags"].as_array().unwrap();
        assert_eq!(tags.len(), 3);
        assert_eq!(tags[0]["types"], json!(["Mention"]));
        // `Emoji` is not in the pinned context: no type, so nothing renders it as custom emoji.
        assert_eq!(tags[2]["types"], json!([]));
        assert_eq!(tags[2]["icon"], "https://a.example/emoji/blob.png");
        // The attachment stays a media ref, and takes the attachment's own size onto its url.
        let attachment = &view["mediaRefs"][0];
        assert_eq!(attachment["role"], "attachment");
        assert_eq!(attachment["candidates"][0]["width"], 640);
        assert_eq!(attachment["candidates"][0]["height"], 480);
    }

    #[test]
    fn item_reads_authorship_and_tags_by_iri_not_by_key() {
        // The term table is pinned AS2 (context.rs): an inline alias stays opaque, it is not read as
        // authorship. Rendering aliases would need a JSON-LD processor; this reader is not one.
        let aliased = serde_json::to_value(item(&json!({
            "@context": ["https://www.w3.org/ns/activitystreams", {"author": "as:attributedTo"}],
            "id": "https://a.example/notes/2", "type": "Note", "author": "https://a.example/users/alice"
        }), &[])).unwrap();
        assert_eq!(aliased["attributedTo"], Value::Null);
        // A standard key rebound to another IRI makes the document unreadable as AS2, not misread.
        let foreign = serde_json::to_value(item(&json!({
            "@context": ["https://www.w3.org/ns/activitystreams",
                {"attributedTo": "https://other.example/ns#attributedTo", "tag": "https://other.example/ns#tag"}],
            "id": "https://a.example/notes/3", "type": "Note", "attributedTo": "https://a.example/users/alice",
            "tag": [{"type": "Mention", "href": "https://b.example/users/bob"}]
        }), &[])).unwrap();
        assert_eq!(foreign["attributedTo"], Value::Null);
        assert_eq!(foreign["tags"], json!([]));
    }

    #[test]
    fn embedded_members_read_new_fields_through_the_parent_context() {
        let page = json!({
            "@context": ["https://www.w3.org/ns/activitystreams", {"Hashtag": "as:Hashtag"}],
            "id": "https://a.example/liked?page=1", "type": "OrderedCollectionPage",
            "orderedItems": [{"id": "https://a.example/notes/4", "type": "Note", "attributedTo": "https://a.example/users/alice",
                "to": "as:Public", "tag": [{"type": "Hashtag", "href": "https://a.example/tags/cats", "name": "#cats"}]}]
        });
        let page = serde_json::to_value(collection_page(&page, false, &[]).unwrap()).unwrap();
        let view = &page["members"][0]["view"];
        assert_eq!(view["attributedTo"], json!(["https://a.example/users/alice"]));
        assert_eq!(view["to"], json!([PUBLIC]));
        // `Hashtag` is not defined by the pinned AS2 context: the tag keeps its href and name, no type.
        assert_eq!(view["tags"][0]["types"], json!([]));
        assert_eq!(view["tags"][0]["href"], "https://a.example/tags/cats");
    }

    #[test]
    fn an_item_context_adds_to_the_parent_context_instead_of_replacing_it() {
        let page = json!({
            "@context": ["https://www.w3.org/ns/activitystreams", {"@language": "ko"}],
            "id": "https://a.example/liked?page=1", "type": "OrderedCollectionPage",
            "orderedItems": [{"@context": {"Hashtag": "as:Hashtag"},
                "id": "https://a.example/notes/5", "type": "Note", "attributedTo": "https://a.example/users/alice",
                "to": "as:Public", "content": "hi", "tag": [{"type": "Mention", "href": "https://a.example/users/bob"}]}]
        });
        let page = serde_json::to_value(collection_page(&page, false, &[]).unwrap()).unwrap();
        let view = &page["members"][0]["view"];
        // `as:` and the AS2 terms come from the parent; the item's own context only extends it.
        assert_eq!(view["attributedTo"], json!(["https://a.example/users/alice"]));
        assert_eq!(view["to"], json!([PUBLIC]));
        assert_eq!(view["content"], "hi");
        assert_eq!(view["contentLang"], "ko");
        assert_eq!(view["tags"][0]["types"], json!(["Mention"]));

        // An item context that rebinds a protected term still makes the item unreadable as AS2.
        let page = json!({
            "@context": "https://www.w3.org/ns/activitystreams",
            "id": "https://a.example/liked?page=1", "type": "OrderedCollectionPage",
            "orderedItems": [{"@context": {"attributedTo": "https://other.example/ns#author"},
                "id": "https://a.example/notes/6", "type": "Note", "attributedTo": "https://a.example/users/alice"}]
        });
        let page = serde_json::to_value(collection_page(&page, false, &[]).unwrap()).unwrap();
        assert_ne!(page["members"][0]["view"]["attributedTo"], json!(["https://a.example/users/alice"]));
    }

    #[test]
    fn standard_type_properties_reach_the_list_view() {
        let ctx = "https://www.w3.org/ns/activitystreams";
        let event = serde_json::to_value(item(&json!({
            "@context": ctx, "id": "https://a.example/events/1", "type": "Event", "name": "Meetup",
            "startTime": "2026-12-20T10:00:00Z", "endTime": "2026-12-20T12:00:00+09:00",
            "location": [{"type": "Place", "name": "Hall", "latitude": 35.1, "longitude": 129.0},
                "https://a.example/places/2"]
        }), &[])).unwrap();
        assert_eq!(event["startTime"], "2026-12-20T10:00:00Z");
        assert_eq!(event["endTime"], "2026-12-20T12:00:00+09:00");
        assert_eq!(event["location"], json!([
            {"id": null, "types": ["Place"], "name": "Hall", "latitude": 35.1, "longitude": 129.0},
            {"id": "https://a.example/places/2", "types": [], "name": null, "latitude": null, "longitude": null}]));

        let question = serde_json::to_value(item(&json!({
            "@context": ctx, "id": "https://a.example/q/1", "type": "Question", "content": "Which?",
            "oneOf": [{"type": "Note", "name": "A", "replies": {"type": "Collection", "totalItems": 3}},
                {"type": "Note", "name": "B"}],
            "closed": "2026-12-01T00:00:00Z", "votersCount": 9
        }), &[])).unwrap();
        assert_eq!(question["oneOf"], json!([{"name": "A", "totalItems": 3}, {"name": "B", "totalItems": null}]));
        assert_eq!(question["anyOf"], json!([]));
        assert_eq!((question["closed"].clone(), question["closedAt"].clone()), (json!(true), json!("2026-12-01T00:00:00Z")));
        // An extension term is not read without its context.
        assert!(question.get("votersCount").is_none());
        let open = serde_json::to_value(item(&json!({"@context": ctx, "id": "https://a.example/q/2", "type": "Question",
            "anyOf": [{"type": "Note", "name": "X"}], "closed": false}), &[])).unwrap();
        assert_eq!(open["closed"], false);

        let place = serde_json::to_value(item(&json!({"@context": ctx, "id": "https://a.example/p/1", "type": "Place",
            "name": "Busan", "latitude": 35.18, "longitude": 129.08}), &[])).unwrap();
        assert_eq!((place["latitude"].clone(), place["longitude"].clone()), (json!(35.18), json!(129.08)));

        let video = serde_json::to_value(item(&json!({"@context": ctx, "id": "https://a.example/v/1", "type": "Video",
            "name": "Clip", "duration": "PT2M30S",
            "url": [{"type": "Link", "href": "https://cdn.example/v.mp4", "mediaType": "video/mp4", "width": 1280, "height": 720}]
        }), &[])).unwrap();
        assert_eq!(video["duration"], "PT2M30S");
        let url = video["mediaRefs"].as_array().unwrap().iter().find(|r| r["role"] == "url").unwrap();
        assert_eq!(url["candidates"][0]["href"], "https://cdn.example/v.mp4");
        assert_eq!(url["candidates"][0]["mediaType"], "video/mp4");

        // A bare `url` string takes the media Object's own mediaType and size; a Link's own values win.
        let image = serde_json::to_value(item(&json!({"@context": ctx, "id": "https://a.example/i/1", "type": "Image",
            "mediaType": "image/jpeg", "width": 800, "height": 600, "url": "https://cdn.example/p.jpg"}), &[])).unwrap();
        let candidate = &image["mediaRefs"].as_array().unwrap().iter().find(|r| r["role"] == "url").unwrap()["candidates"][0];
        assert_eq!((candidate["mediaType"].clone(), candidate["width"].clone()), (json!("image/jpeg"), json!(800)));
        let linked = serde_json::to_value(item(&json!({"@context": ctx, "id": "https://a.example/i/2", "type": "Image",
            "mediaType": "image/jpeg", "url": {"type": "Link", "href": "https://cdn.example/p.png", "mediaType": "image/png"}}), &[])).unwrap();
        assert_eq!(linked["mediaRefs"].as_array().unwrap().iter().find(|r| r["role"] == "url").unwrap()["candidates"][0]["mediaType"], "image/png");
        // A Note's mediaType is its content's: its url (a web page) inherits nothing.
        let note = serde_json::to_value(item(&json!({"@context": ctx, "id": "https://a.example/n/1", "type": "Note",
            "mediaType": "text/markdown", "content": "x", "url": "https://a.example/@a/1"}), &[])).unwrap();
        assert!(note["mediaRefs"].as_array().unwrap().iter().find(|r| r["role"] == "url").unwrap()["candidates"][0]["mediaType"].is_null());
    }

    #[test]
    fn standard_types_read_the_same_in_every_form() {
        for form in ["Event", "as:Event", "https://www.w3.org/ns/activitystreams#Event"] {
            let view = serde_json::to_value(item(&json!({"@context": "https://www.w3.org/ns/activitystreams",
                "id": "https://a.example/e/1", "type": form, "startTime": "2026-12-20T10:00:00Z"}), &[])).unwrap();
            assert_eq!(view["types"], json!(["Event"]), "{form}");
        }
        // An undefined term is dropped, never read by spelling; a full IRI of another vocabulary stays as given.
        let view = serde_json::to_value(item(&json!({"@context": "https://www.w3.org/ns/activitystreams",
            "id": "https://a.example/x/1", "type": ["https://example.test/ns#Thing", "Undefined", "Note"]}), &[])).unwrap();
        assert_eq!(view["types"], json!(["https://example.test/ns#Thing", "Note"]));
    }

    #[test]
    fn an_embedded_tombstone_keeps_its_deleted_time() {
        let view = serde_json::to_value(item(&json!({
            "@context": "https://www.w3.org/ns/activitystreams",
            "id": "https://a.example/notes/7", "type": "Tombstone", "formerType": "Note",
            "deleted": "2026-12-06T04:05:06Z"
        }), &[])).unwrap();
        assert_eq!(view["types"], json!(["Tombstone"]));
        assert_eq!(view["deleted"], "2026-12-06T04:05:06Z");
    }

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
    languages: super::view::Languages,
    published: Option<String>,
    media_refs: Vec<super::view::MediaRef>,
    types: Vec<String>,
    name_map: Option<Value>,
    summary_map: Option<Value>,
    url: Option<Value>,
    actor: Option<Vec<String>>,
    object: Option<ActivityObject>,
    attributed_to: Option<Vec<String>>,
    in_reply_to: Option<Vec<String>>,
    updated: Option<String>,
    /// A Tombstone's `deleted`; null on every other type.
    deleted: Option<String>,
    /// Addressing as given. `bto`/`bcc` are read too: a server strips them before delivery and for readers not
    /// entitled to them, so when they arrive (the author's own read, an authenticated owner view) they are shown.
    to: Vec<String>,
    cc: Vec<String>,
    bto: Vec<String>,
    bcc: Vec<String>,
    audience: Vec<String>,
    tags: Vec<TagView>,
    /// `url` as links (each an IRI or a Link's href, read through the context), in document order.
    urls: Vec<String>,
    replies: Option<CollectionRef>,
    likes: Option<CollectionRef>,
    shares: Option<CollectionRef>,
    /// Standard AS2 type-specific properties. Extension terms (`toot:votersCount`, `sensitive`) wait for their
    /// context to be supported; nothing here is read by spelling.
    start_time: Option<String>,
    end_time: Option<String>,
    /// An `xsd:duration` as given (`PT2M30S`); not parsed.
    duration: Option<String>,
    location: Vec<LocationView>,
    latitude: Option<f64>,
    longitude: Option<f64>,
    /// A Question's choices: `oneOf` (single) or `anyOf` (multiple). A choice's count is its `replies.totalItems`,
    /// the server's claim.
    one_of: Vec<ChoiceView>,
    any_of: Vec<ChoiceView>,
    /// `closed`: true when the Question says it closed (a time, `true`, or an Object); its time when it gave one.
    closed: bool,
    closed_at: Option<String>,
}

/// A `location` entry: a reference, or an embedded Place-like node with its name and coordinates.
#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct LocationView {
    id: Option<String>,
    types: Vec<String>,
    name: Option<String>,
    latitude: Option<f64>,
    longitude: Option<f64>,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ChoiceView {
    name: Option<String>,
    total_items: Option<u64>,
}

/// A node's types read through its context: AS2 types by short name whatever form they came in (`Event`,
/// `as:Event`, the full IRI), other types by expanded IRI. An undefined term is dropped, so no reader can interpret a
/// type by spelling.
fn node_types(terms: &super::context::Terms, document: &Value) -> Vec<String> {
    terms.member(document, "@type").map(values).unwrap_or(&[]).iter()
        .filter_map(Value::as_str)
        .filter_map(|kind| {
            let iri = terms.expand(kind);
            match iri.strip_prefix(AS2) {
                Some(short) => Some(short.to_owned()),
                None => url::Url::parse(&iri).is_ok().then_some(iri),
            }
        })
        .collect()
}

fn location_view(value: &Value, parent: &Value) -> Option<LocationView> {
    if !value.is_object() {
        return http_id(value).map(|id| LocationView { id: Some(id), types: vec![], name: None, latitude: None, longitude: None });
    }
    let document = scoped_document(value, parent);
    let terms = terms(&document)?;
    let get = |name: &str| terms.member(&document, &format!("{AS2}{name}"));
    Some(LocationView {
        id: target_id(value, parent),
        types: node_types(&terms, &document),
        name: get("name").and_then(Value::as_str).map(str::to_owned),
        latitude: get("latitude").and_then(Value::as_f64),
        longitude: get("longitude").and_then(Value::as_f64),
    })
}

fn choice_view(value: &Value, parent: &Value) -> Option<ChoiceView> {
    if !value.is_object() {
        return None;
    }
    let document = scoped_document(value, parent);
    let terms = terms(&document)?;
    let get = |name: &str| terms.member(&document, &format!("{AS2}{name}"));
    Some(ChoiceView {
        name: get("name").and_then(Value::as_str).map(str::to_owned),
        total_items: get("replies").and_then(|replies| collection_ref(replies, &document)).and_then(|r| r.total_items),
    })
}

/// A collection an Object points at (`replies`, `likes`, `shares`): its id, and its `totalItems`
/// when the Object embeds it. A count is the server's claim; the collection is read by id.
#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct CollectionRef {
    id: Option<String>,
    total_items: Option<u64>,
}

fn collection_ref(value: &Value, parent: &Value) -> Option<CollectionRef> {
    if !value.is_object() {
        return http_id(value).map(|id| CollectionRef { id: Some(id), total_items: None });
    }
    let document = scoped_document(value, parent);
    let terms = terms(&document)?;
    let id = terms.member(&document, "@id").and_then(http_id);
    let total_items = terms.member(&document, &format!("{AS2}totalItems")).and_then(Value::as_u64);
    (id.is_some() || total_items.is_some()).then_some(CollectionRef { id, total_items })
}

/// One `tag` entry. Kept apart from `attachment`: a tag names what the Object refers to
/// (Mention, Hashtag, Emoji, …), an attachment is content the Object carries.
#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct TagView {
    types: Vec<String>,
    name: Option<String>,
    href: Option<String>,
    id: Option<String>,
    /// An Emoji's image (its `icon.url`).
    icon: Option<String>,
}

const PUBLIC: &str = "https://www.w3.org/ns/activitystreams#Public";

/// An addressing value read through the document's context: an id, a Link's href, or a compact IRI or
/// term (`as:Public`, `Public`) expanded by the context, never by spelling.
fn address(value: &Value, parent: &Value, terms: Option<&super::context::Terms>) -> Option<String> {
    match (value.as_str(), terms) {
        (Some(text), Some(terms)) => http_id(&Value::String(terms.expand(text))),
        _ => target_id(value, parent),
    }
}

/// One `tag` entry, read through its scoped context like any embedded node: a key that only looks
/// like `href` but maps to another IRI is not read as one.
fn tag_view(value: &Value, parent: &Value) -> Option<TagView> {
    if !value.is_object() {
        return None;
    }
    let document = scoped_document(value, parent);
    let terms = terms(&document)?;
    let get = |name: &str| terms.member(&document, &format!("{AS2}{name}"));
    let id = |value: Option<&Value>| value.and_then(Value::as_str).and_then(|text| http_id(&Value::String(text.into())));
    let icon = get("icon").and_then(|icon| match icon {
        Value::String(_) => id(Some(icon)),
        _ => {
            let icon = scoped_document(icon, &document);
            let url = terms.member(&icon, &format!("{AS2}url"))?;
            id(Some(url)).or_else(|| target_id(url, &icon))
        }
    });
    Some(TagView {
        // An undefined term (Mastodon's `Emoji` and `Hashtag` without their context) is dropped; the tag stays a Link.
        types: node_types(&terms, &document),
        name: get("name").and_then(Value::as_str).map(str::to_owned),
        href: id(get("href")),
        id: id(terms.member(&document, "@id")),
        icon,
    })
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct CollectionPage {
    id: String,
    /// `collection` (Collection, OrderedCollection) or `page` (CollectionPage, OrderedCollectionPage), as the
    /// document's own type says through its context. A page type wins when both are present.
    kind: &'static str,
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

/// One top-level key of a document and what it means, for an editor that groups keys by meaning (never by name or
/// position). The editor never resolves a context itself: it asks here.
#[derive(Serialize, Debug, PartialEq)]
#[serde(rename_all = "camelCase")]
pub struct KeyTerm {
    pub key: String,
    /// `keyword` (`@context`, `@id`, ...), `term` (a pinned term or compact IRI), `iri` (an absolute IRI as written),
    /// or `undefined` (nothing the client knows defines it; JSON-LD processors drop it, but it is kept and editable).
    pub status: &'static str,
    pub iri: Option<String>,
    /// A `@language` container (`nameMap`): the same IRI as the plain term, a different shape.
    pub language_map: bool,
}

/// Every top-level key, by key (serde_json does not keep document order; the editor keeps its own). Only the client's bundled contexts define terms; an unknown context leaves
/// its terms `undefined` here, which is a rendering rule, not a reason to drop them.
pub fn key_terms(document: &Value) -> Vec<KeyTerm> {
    let terms = terms(document);
    document.as_object().into_iter().flatten().map(|(key, _)| {
        if key.starts_with('@') {
            return KeyTerm {key: key.clone(), status: "keyword", iri: None, language_map: false};
        }
        let iri = terms.as_ref().and_then(|terms| terms.resolve(key));
        let status = match &iri {
            None => "undefined",
            Some(iri) if iri == key => "iri",
            Some(_) => "term",
        };
        let language_map = terms.as_ref().is_some_and(|terms| terms.is_language_map(key));
        KeyTerm {key: key.clone(), status, iri, language_map}
    }).collect()
}

pub fn item(document: &Value, locales: &[&str]) -> ItemView {
    item_at_depth(document, locales, true, &LanguageChoice::Auto)
}

/// As `item`, with the reader's language choice applied to this document's own name, summary and content. Embedded
/// objects keep the Auto rule.
pub fn item_choosing(document: &Value, locales: &[&str], choice: &LanguageChoice) -> ItemView {
    item_at_depth(document, locales, true, choice)
}

fn item_at_depth(document: &Value, locales: &[&str], expand_object: bool, choice: &LanguageChoice) -> ItemView {
    let terms = terms(document);
    let member = |name: &str| terms.as_ref()?.member(document, &format!("{AS2}{name}"));
    let id = terms
        .as_ref()
        .and_then(|t| t.member(document, "@id"))
        .and_then(Value::as_str)
        .unwrap_or_default();
    let types = terms.as_ref().map(|terms| node_types(terms, document)).unwrap_or_default();
    let map = |name: &str| {
        terms
            .as_ref()?
            .language_members(document, &format!("{AS2}{name}"))
            .1
            .cloned()
    };
    let resource = ResourceView::from_document_choosing(document, id.into(), locales, choice);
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
        languages: resource.languages,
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
        attributed_to: member("attributedTo").map(|value| {
            values(value).iter().filter_map(|value| target_id(value, document)).collect()
        }),
        in_reply_to: member("inReplyTo").map(|value| {
            values(value).iter().filter_map(|value| target_id(value, document)).collect()
        }),
        updated: member("updated").and_then(Value::as_str).and_then(super::view::as2_date_time),
        deleted: member("deleted").and_then(Value::as_str).and_then(super::view::as2_date_time),
        to: member("to").map(values).unwrap_or(&[]).iter()
            .filter_map(|value| address(value, document, terms.as_ref())).collect(),
        cc: member("cc").map(values).unwrap_or(&[]).iter()
            .filter_map(|value| address(value, document, terms.as_ref())).collect(),
        bto: member("bto").map(values).unwrap_or(&[]).iter()
            .filter_map(|value| address(value, document, terms.as_ref())).collect(),
        bcc: member("bcc").map(values).unwrap_or(&[]).iter()
            .filter_map(|value| address(value, document, terms.as_ref())).collect(),
        audience: member("audience").map(values).unwrap_or(&[]).iter()
            .filter_map(|value| address(value, document, terms.as_ref())).collect(),
        tags: member("tag").map(values).unwrap_or(&[]).iter().filter_map(|tag| tag_view(tag, document)).collect(),
        urls: member("url").map(values).unwrap_or(&[]).iter().filter_map(|value| target_id(value, document)).collect(),
        replies: member("replies").and_then(|value| collection_ref(value, document)),
        likes: member("likes").and_then(|value| collection_ref(value, document)),
        shares: member("shares").and_then(|value| collection_ref(value, document)),
        start_time: member("startTime").and_then(Value::as_str).and_then(super::view::as2_date_time),
        end_time: member("endTime").and_then(Value::as_str).and_then(super::view::as2_date_time),
        duration: member("duration").and_then(Value::as_str).map(str::to_owned),
        location: member("location").map(values).unwrap_or(&[]).iter()
            .filter_map(|value| location_view(value, document)).collect(),
        latitude: member("latitude").and_then(Value::as_f64),
        longitude: member("longitude").and_then(Value::as_f64),
        one_of: member("oneOf").map(values).unwrap_or(&[]).iter().filter_map(|value| choice_view(value, document)).collect(),
        any_of: member("anyOf").map(values).unwrap_or(&[]).iter().filter_map(|value| choice_view(value, document)).collect(),
        closed: member("closed").is_some_and(|value| value.as_bool() != Some(false) && !value.is_null()),
        closed_at: member("closed").and_then(Value::as_str).and_then(super::view::as2_date_time),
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

/// An embedded node reads in its parent's active context; its own `@context`, if any, is processed after the parent's
/// (JSON-LD context processing is cumulative), so an item-level extension adds to AS2 instead of replacing it.
fn scoped_document(value: &Value, parent: &Value) -> Value {
    let mut document = value.clone();
    let Some(inherited) = parent.get("@context") else { return document };
    let mut context = context_entries(inherited);
    if let Some(own) = document.get("@context") {
        context.extend(context_entries(own));
    }
    document["@context"] = Value::Array(context);
    document
}

fn context_entries(context: &Value) -> Vec<Value> {
    match context {
        Value::Array(entries) => entries.clone(),
        other => vec![other.clone()],
    }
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
    let mut view = item_at_depth(&document, locales, false, &LanguageChoice::Auto);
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
    let names: Vec<&str> = kinds.iter().filter_map(Value::as_str)
        .map(|kind| kind.strip_prefix(AS2).or_else(|| kind.strip_prefix("as:")).unwrap_or(kind))
        .collect();
    let kind = if names.iter().any(|name| matches!(*name, "CollectionPage" | "OrderedCollectionPage")) {
        "page"
    } else if names.iter().any(|name| matches!(*name, "Collection" | "OrderedCollection")) {
        "collection"
    } else {
        return Err(Error::Shape(
            "Expected an ActivityStreams Collection".into(),
        ));
    };
    Ok(CollectionPage {
        id: id.to_owned(),
        kind,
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
