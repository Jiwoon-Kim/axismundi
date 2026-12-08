//! WordPress REST: the signed-in user (`users/me`) that a WordPress connection is checked against.
use serde::{Deserialize, Serialize};
use serde_json::Value;
use std::collections::{BTreeMap, BTreeSet};
use std::io::Read;
use ureq::{Body, http::Response};
use url::Url;

use crate::http::{Client, checked_http_url};

mod actors;
pub use actors::{ActorDetail, ActorImport, ActorPage, ActorQuery};
mod activities;
pub use activities::{ActivityDetail, ActivityPage, ActivityQuery};
mod collections;
pub use collections::{CollectionPage, CollectionQuery};
mod objects;
pub use objects::{LocalObjectQuery, ObjectDetail, ObjectPage, RemoteObjectQuery};

impl Client {
    /// Read and validate the discovered WordPress users/me response.
    pub fn wordpress_user_document(&self, user_url: &str) -> Result<Value, WpError> {
        let address = checked_http_url(user_url)
            .map_err(|_| WpError::new("invalid_url", "Invalid WordPress URL.", None))?;
        let value = read_document(self.wp_get(&address)?)?;
        if value.get("name").and_then(Value::as_str).is_none() {
            return Err(WpError::new(
                "invalid_response",
                "WordPress user has no name.",
                None,
            ));
        }
        Ok(value)
    }

    pub fn wordpress_user(&self, user_url: &str) -> Result<String, WpError> {
        self.wordpress_user_document(user_url)
            .map(|value| value["name"].as_str().unwrap_or_default().to_owned())
    }
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct WpError {
    pub code: String,
    pub message: String,
    pub status: Option<u16>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub wp_status: Option<u16>,
}

impl WpError {
    fn new(code: &str, message: &str, status: Option<u16>) -> Self {
        Self {
            code: code.into(),
            message: message.into(),
            status,
            wp_status: None,
        }
    }
}

#[derive(Default, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct MediaQuery {
    pub context: Option<String>,
    pub fields: Option<String>,
    pub search: Option<String>,
    pub orderby: Option<String>,
    pub order: Option<String>,
    pub media_type: Option<String>,
    pub mime_type: Option<String>,
    pub author: Option<u64>,
    pub parent: Option<u64>,
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct MediaPage {
    pub items: Vec<Value>,
    pub total: u64,
    pub total_pages: u64,
    pub page: u32,
    pub per_page: u32,
}

pub type WpPage = MediaPage;

#[derive(Default, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct UserQuery {
    pub search: Option<String>,
    pub roles: Option<Vec<String>>,
    pub orderby: Option<UserOrderBy>,
    pub order: Option<UserOrder>,
}

#[derive(Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum UserOrderBy {
    Name,
    RegisteredDate,
    Id,
}

#[derive(Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum UserOrder {
    Asc,
    Desc,
}

impl UserOrder {
    fn as_str(self) -> &'static str {
        match self {
            Self::Asc => "asc",
            Self::Desc => "desc",
        }
    }
}

#[derive(Debug, Serialize)]
pub struct UserRoleTotal {
    pub role: String,
    pub total: u64,
}

#[derive(Default, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct CommentQuery {
    pub post: Option<u64>,
    pub parent: Option<Vec<u64>>,
    pub status: Option<String>,
    pub search: Option<String>,
    pub author: Option<Vec<u64>>,
    pub order: Option<UserOrder>,
}

#[derive(Default, Deserialize)]
#[serde(deny_unknown_fields)]
pub struct CommentTotalQuery {
    pub post: Option<u64>,
    pub author: Option<Vec<u64>>,
}

#[derive(Debug, Serialize)]
pub struct CommentStatusTotal {
    pub status: String,
    pub total: u64,
}

#[derive(Default)]
pub(crate) struct ListEditAccess(std::sync::Mutex<(u64, bool)>);

impl ListEditAccess {
    // Refresh advances the epoch so a late refusal cannot overwrite the new decision.
    fn epoch(&self, fresh: bool) -> Option<u64> {
        let mut state = self.0.lock().unwrap_or_else(|poison| poison.into_inner());
        if fresh {
            *state = (state.0.wrapping_add(1), false);
        }
        (!state.1).then_some(state.0)
    }

    fn refuse(&self, epoch: u64) {
        let mut state = self.0.lock().unwrap_or_else(|poison| poison.into_inner());
        if state.0 == epoch {
            state.1 = true;
        }
    }

    fn read<T>(
        &self,
        fresh: bool,
        read: impl Fn(bool) -> Result<T, WpError>,
    ) -> Result<T, WpError> {
        if let Some(epoch) = self.epoch(fresh) {
            match read(true) {
                Err(error) if error.code == "rest_forbidden_context" => self.refuse(epoch),
                result => return result,
            }
        }
        read(false)
    }
}

fn comment_fields(edit: bool) -> &'static str {
    if edit {
        "id,post,parent,author,author_name,date_gmt,content,status,type,author_avatar_urls,_links,_embedded,author_ip,author_user_agent"
    } else {
        "id,post,parent,author,author_name,date_gmt,content,status,type,author_avatar_urls,_links,_embedded"
    }
}

fn comment_rendered_only(comment: &mut Value) {
    // WordPress does not populate this field when only content.rendered is requested.
    if let Some(content) = comment.get_mut("content").and_then(Value::as_object_mut) {
        content.remove("raw");
    }
}

pub struct PostEmbedIds(Vec<u64>);

impl PostEmbedIds {
    pub fn new(mut ids: Vec<u64>) -> Result<Self, WpError> {
        ids.sort_unstable();
        ids.dedup();
        if ids.is_empty() || ids.len() > 100 || ids.contains(&0) {
            return Err(WpError::new(
                "invalid_post_ids",
                "Expected between 1 and 100 positive post IDs.",
                None,
            ));
        }
        Ok(Self(ids))
    }
}

pub struct TermLookupIds(Vec<u64>);

impl TermLookupIds {
    pub fn new(mut ids: Vec<u64>) -> Result<Self, WpError> {
        ids.sort_unstable();
        ids.dedup();
        if ids.len() > 100 || ids.contains(&0) {
            return Err(WpError::new(
                "invalid_term_ids",
                "Expected at most 100 positive term IDs.",
                None,
            ));
        }
        Ok(Self(ids))
    }

    pub fn is_empty(&self) -> bool {
        self.0.is_empty()
    }
}

#[derive(Clone, Debug, Deserialize, Serialize)]
pub struct WpType {
    pub slug: String,
    pub name: String,
    pub rest_namespace: String,
    pub rest_base: String,
    pub taxonomies: Vec<String>,
    pub hierarchical: bool,
}

pub fn check_post_type(slug: &str) -> Result<(), WpError> {
    if matches!(slug, "post" | "jetpack-portfolio") {
        Ok(())
    } else {
        Err(WpError::new(
            "unsupported_type",
            "This post type is not supported.",
            None,
        ))
    }
}

impl WpType {
    fn collection_url(&self, me: &Url, index: &Url) -> Result<Url, WpError> {
        check_post_type(&self.slug)?;
        if self.rest_base.contains('/') {
            return Err(WpError::new(
                "local_request",
                "Invalid WordPress post type route.",
                None,
            ));
        }
        namespace_url(
            me,
            index.as_str(),
            &format!("{}/{}", self.rest_namespace, self.rest_base),
        )
    }
}

#[derive(Default, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct PostQuery {
    pub context: Option<String>,
    pub fields: Option<String>,
    pub search: Option<String>,
    pub orderby: Option<String>,
    pub order: Option<String>,
    #[serde(default)]
    pub status: Vec<String>,
    pub author: Option<u64>,
    #[serde(default)]
    pub author_exclude: Vec<u64>,
    #[serde(default)]
    pub terms: BTreeMap<String, Vec<u64>>,
    pub sticky: Option<bool>,
}

impl PostQuery {
    pub fn normalize_term_ids(&mut self) -> Result<(), WpError> {
        for ids in self.terms.values_mut() {
            ids.sort_unstable();
            ids.dedup();
            if ids.len() > 100 || ids.contains(&0) {
                return Err(WpError::new(
                    "invalid_term_ids",
                    "Expected at most 100 positive IDs per taxonomy.",
                    None,
                ));
            }
        }
        Ok(())
    }

    fn append_terms(
        &self,
        url: &mut Url,
        post_type: &WpType,
        taxonomies: &Value,
    ) -> Result<(), WpError> {
        const RESERVED: &[&str] = &[
            "after",
            "author",
            "author_exclude",
            "before",
            "context",
            "exclude",
            "format",
            "include",
            "modified_after",
            "modified_before",
            "offset",
            "order",
            "orderby",
            "page",
            "parent",
            "parent_exclude",
            "per_page",
            "search",
            "search_columns",
            "slug",
            "status",
            "sticky",
            "tax_relation",
            "_fields",
            "_embed",
            "_envelope",
            "_method",
            "_jsonp",
            "_locale",
        ];
        let mut used = BTreeSet::new();
        for (slug, ids) in &self.terms {
            let entry = &taxonomies[slug];
            let base = entry["rest_base"].as_str().filter(|base| {
                !base.is_empty()
                    && !base.starts_with('_')
                    && !base.ends_with("_exclude")
                    && base
                        .bytes()
                        .all(|c| c.is_ascii_alphanumeric() || matches!(c, b'_' | b'-'))
                    && !RESERVED.contains(base)
                    && used.insert(*base)
            });
            let Some(base) = base.filter(|_| {
                post_type.taxonomies.contains(slug)
                    && entry["slug"].as_str() == Some(slug.as_str())
                    && entry["rest_namespace"].as_str() == Some("wp/v2")
            }) else {
                return Err(WpError::new(
                    "unsupported_taxonomy",
                    "This post type does not support the requested taxonomy filter.",
                    None,
                ));
            };
            if let Some(ids) = csv(ids.clone()) {
                url.query_pairs_mut().append_pair(base, &ids);
            }
        }
        Ok(())
    }
}

#[derive(Default, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct TermQuery {
    pub search: Option<String>,
    pub fields: Option<String>,
    pub orderby: Option<String>,
    pub order: Option<String>,
    pub parent: Option<u64>,
    pub hide_empty: Option<bool>,
}

#[derive(Debug, Serialize)]
#[serde(
    tag = "kind",
    rename_all = "camelCase",
    rename_all_fields = "camelCase"
)]
pub enum Upload {
    Ready {
        item: Value,
        #[serde(skip_serializing_if = "std::ops::Not::not")]
        recovered: bool,
    },
    Failed {
        #[serde(flatten)]
        error: WpError,
    },
    Unknown {
        #[serde(skip_serializing_if = "Option::is_none")]
        status: Option<u16>,
        #[serde(skip_serializing_if = "Option::is_none")]
        attachment_id: Option<u64>,
    },
    Unconfirmed {
        attachment_id: u64,
        error: WpError,
    },
}

fn endpoint(me: &Url, route: &str) -> Url {
    me.join(&format!("../{route}"))
        .expect("relative WordPress route")
}

fn named_reference(value: &Value, term: bool) -> Option<Value> {
    let id = positive_id(value)?;
    let name = value["name"].as_str()?;
    let mut result = serde_json::json!({ "id": id, "name": name });
    if let Some(link) = value["link"].as_str() {
        result["link"] = link.into();
    }
    if term {
        result["taxonomy"] = value["taxonomy"].as_str()?.into();
    }
    Some(result)
}

fn retain_post_embeds(item: &mut Value) {
    let author = item["_embedded"]["author"]
        .get(0)
        .and_then(|value| named_reference(value, false));
    let terms: Vec<Vec<Value>> = item["_embedded"]["wp:term"]
        .as_array()
        .into_iter()
        .flatten()
        .filter_map(Value::as_array)
        .map(|group| {
            group
                .iter()
                .filter_map(|value| named_reference(value, true))
                .collect()
        })
        .collect();
    item["_embedded"] = serde_json::json!({ "author": [author], "wp:term": terms });
}

fn featured_reference(item: &Value) -> Option<Value> {
    let id = positive_id(item)?;
    let mut featured = serde_json::json!({ "id": id });
    if let Some(source_url) = item["source_url"].as_str() {
        featured["source_url"] = source_url.into();
    }
    if let Some(sizes) = item["media_details"].get("sizes") {
        featured["media_details"] = serde_json::json!({ "sizes": sizes });
    }
    Some(featured)
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct PostEmbeds {
    id: u64,
    author: Option<Value>,
    terms: Vec<Value>,
    featured_media: Option<Value>,
}

fn response_error(status: u16, document: Option<&Value>) -> WpError {
    let field = |key| {
        document
            .and_then(|value| value.get(key))
            .and_then(Value::as_str)
    };
    let mut error = WpError::new(
        field("code").unwrap_or("http_error"),
        field("message").unwrap_or("WordPress returned an HTTP error."),
        Some(status),
    );
    error.wp_status = document
        .and_then(|value| value["data"]["status"].as_u64())
        .and_then(|value| u16::try_from(value).ok());
    error
}

fn json_body(response: &mut Response<Body>) -> Option<Value> {
    let body = response
        .body_mut()
        .with_config()
        .limit(8 * 1024 * 1024)
        .read_to_vec()
        .ok()?;
    serde_json::from_slice(&body).ok()
}

fn read_document(mut response: Response<Body>) -> Result<Value, WpError> {
    let status = response.status();
    let document = json_body(&mut response);
    if !status.is_success() {
        return Err(response_error(status.as_u16(), document.as_ref()));
    }
    document.ok_or_else(|| {
        WpError::new(
            "invalid_response",
            "WordPress did not return valid JSON.",
            Some(status.as_u16()),
        )
    })
}

fn header_number(response: &Response<Body>, name: &str) -> Option<u64> {
    let value = response.headers().get(name)?.to_str().ok()?.trim();
    if value.is_empty() || !value.bytes().all(|byte| byte.is_ascii_digit()) {
        return None;
    }
    value.parse().ok()
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::http::Credentials;

    #[test]
    fn the_ledger_answers_only_this_actors_plain_like_of_this_object() {
        let me = "https://a.test/actors/me";
        let note = "https://b.test/notes/1";
        let item = |id: &str, actor: &str, reaction: Value| serde_json::json!({
            "id": id, "type": "Like", "status": "active", "object": note,
            "actor": { "id": actor }, "reaction": reaction,
        });
        let items = [
            item("https://a.test/activities/other", "https://a.test/actors/other", Value::Null),
            item("https://a.test/activities/emoji", me, "🔥".into()),
            item("https://a.test/activities/mine", me, Value::Null),
        ];
        assert_eq!(effective_like(&items, me, note).as_deref(), Some("https://a.test/activities/mine"));
        assert_eq!(effective_like(&items[..2], me, note), None);
        assert_eq!(effective_like(&items, me, "https://b.test/notes/2"), None);
    }

    #[test]
    fn like_state_is_asked_by_this_actors_server_uuid_or_not_at_all() {
        let namespace = Url::parse("https://a.test/wp-json/axismundi/activitypub").unwrap();
        let uuid = "313024ad-c8c1-45aa-9a44-a491c308b7d4";
        let mine = format!("https://a.test/wp-json/axismundi/activitypub/actors/{uuid}");
        assert_eq!(local_actor_uuid(&namespace, &mine).as_deref(), Some(uuid));
        for other in [
            format!("https://b.test/wp-json/axismundi/activitypub/actors/{uuid}"),
            format!("https://a.test/wp-json/axismundi/activitypub/actors/{uuid}/"),
            format!("https://a.test/wp-json/other/actors/{uuid}"),
            format!("https://a.test/wp-json/axismundi/activitypub/actors/{}", uuid.to_uppercase()),
            "https://a.test/wp-json/axismundi/activitypub/actors/me".to_string(),
            format!("https://a.test/wp-json/axismundi/activitypub/actors/{uuid}?x=1"),
        ] {
            assert_eq!(local_actor_uuid(&namespace, &other), None, "{other}");
        }

        let note = "https://b.test/notes/1";
        let failed = fixture_response(500, &serde_json::json!({"code":"db","message":"Failed.","data":{"status":500}}));
        let mut mine = String::new();
        let requests = exchange(&[&failed], |client, me| {
            let index = me.join("../../../").unwrap();
            mine = format!("{index}axismundi/activitypub/actors/{uuid}");
            let foreign = format!("https://elsewhere.test/wp-json/axismundi/activitypub/actors/{uuid}");
            // An id the site did not mint is not asked about at all, and so cannot be settled as "not liked".
            assert_eq!(client.wp_effective_like(me, index.as_str(), &foreign, note).unwrap_err().code, "unknown_actor_uuid");
            // A failed read is an error, not an empty answer.
            assert!(client.wp_effective_like(me, index.as_str(), &mine, note).is_err());
        });
        assert_eq!(requests.len(), 1, "only the minted id reaches the server");
        assert!(requests[0].0.contains(&format!("actor={uuid}")) && requests[0].0.contains("type=Like"), "{}", requests[0].0);
        assert!(!mine.is_empty());
    }
    use std::{
        io::{BufRead, BufReader, Write},
        net::TcpListener,
        thread,
        time::Duration,
    };

    #[test]
    fn object_stores_match_gui_fixtures() {
        let local: Value = serde_json::from_str(include_str!(
            "../../gui/src/app/wordpress/objects/local-objects.fixture.json"
        )).unwrap();
        let remote: Value = serde_json::from_str(include_str!(
            "../../gui/src/app/wordpress/objects/remote-objects.fixture.json"
        )).unwrap();
        let local_view = fixture_page(&local["listView"]);
        let local_list = fixture_page(&local["list"]);
        let local_detail = fixture_response(200, &local["get"]["object"]);
        let remote_edit = fixture_page(&remote["list"]);
        let remote_detail = fixture_response(200, &remote["get"]["object"]);
        let requests = exchange(&[&local_view, &local_list, &local_detail, &remote_edit, &remote_detail], |client, me| {
            let index = me.join("../../../").unwrap();
            let index = index.as_str();
            let per_page = |fixture: &Value| fixture["perPage"].as_u64().unwrap() as u32;
            let local_query = || LocalObjectQuery {
                attributed_to: Some("https://example.test/actors/a".into()),
                ..Default::default()
            };
            let view = client.ax_local_objects_list(me, index, 1, per_page(&local["listView"]), local_query()).unwrap();
            assert_eq!(serde_json::to_value(view).unwrap(), local["listView"]);
            let list = client.ax_local_objects_list(me, index, 1, per_page(&local["list"]), local_query()).unwrap();
            assert_eq!(serde_json::to_value(list).unwrap(), local["list"]);
            let uuid = local["get"]["object"]["uuid"].as_str().unwrap();
            assert_eq!(serde_json::to_value(client.ax_local_object_get(me, index, uuid).unwrap()).unwrap(), local["get"]);
            let query = RemoteObjectQuery { state: Some("stale".into()), ..Default::default() };
            let list = client.ax_remote_objects_list(me, index, 1, per_page(&remote["list"]), query).unwrap();
            assert_eq!(serde_json::to_value(list).unwrap(), remote["list"]);
            let uuid = remote["get"]["object"]["uuid"].as_str().unwrap();
            assert_eq!(serde_json::to_value(client.ax_remote_object_get(me, index, uuid).unwrap()).unwrap(), remote["get"]);
        });
        assert!(requests[0].0.contains("context=view"));
        assert!(requests[1].0.contains("context=view") && requests[1].0.contains("attributedTo="));
        assert!(requests[2].0.contains("context=edit"));
        assert!(requests[3].0.starts_with("GET /site/wp-json/axismundi/activitypub/v1/remote-objects?"));
        assert!(requests[3].0.contains("state=stale"));
    }

    #[test]
    fn activity_ledger_fixture_with_edit_fallback() {
        let fixture: Value = serde_json::from_str(include_str!(
            "../../gui/src/app/wordpress/activities/activities.fixture.json"
        )).unwrap();
        let denied = fixture_refusal("rest_forbidden_context");
        let view = fixture_page(&fixture["listView"]);
        let edit = fixture_page(&fixture["list"]);
        let unscoped = fixture_page(&fixture["listUnscoped"]);
        let detail = fixture_response(200, &fixture["get"]["activity"]);
        let page = fixture["list"]["perPage"].as_u64().unwrap() as u32;
        let requests = exchange(&[&denied, &view, &view, &detail, &edit, &unscoped], |client, me| {
            let root = me.join("../../../").unwrap();
            let list = |fresh, scoped: bool| {
                let query = ActivityQuery {
                    actor: scoped.then(|| "0b0c6f9e-1111-4a2b-9c3d-000000000001".into()),
                    ..Default::default()
                };
                serde_json::to_value(client.ax_activities_list(me, root.as_str(), 1, page, query, fresh).unwrap()).unwrap()
            };
            assert_eq!(list(false, false), fixture["listView"]);
            assert_eq!(list(false, false), fixture["listView"]);
            let uuid = fixture["get"]["activity"]["uuid"].as_str().unwrap();
            let get = client.ax_activity_get(me, root.as_str(), uuid).unwrap();
            assert_eq!(serde_json::to_value(get).unwrap(), fixture["get"]);
            assert_eq!(list(true, true), fixture["list"]);
            assert_eq!(list(false, false), fixture["listUnscoped"]);
        });
        assert!(requests[4].0.contains("actor=0b0c6f9e-1111-4a2b-9c3d-000000000001"));
        assert!(!requests[5].0.contains("actor="));
        assert!(requests[0].0.contains("context=edit"));
        assert!(requests[2].0.contains("context=view"));
        assert!(requests[3].0.contains("context=edit"));
        assert!(requests[4].0.contains("context=edit"));
    }

    #[test]
    fn collection_registry_fixture_is_edit_only() {
        let fixture: Value = serde_json::from_str(include_str!(
            "../../gui/src/app/wordpress/collections/collections.fixture.json"
        ))
        .unwrap();
        let list = fixture_page(&fixture["list"]);
        let post = fixture_page(&fixture["listPost"]);
        let broken = fixture_page(&serde_json::json!({"items":[{"uuid":"x","id":"","owner":{},"status":"gone"}],"total":1,"totalPages":1}));
        let requests = exchange(&[&list, &post, &broken], |client, me| {
            let root = me.join("../../../").unwrap();
            let index = root.as_str();
            let read = |query| serde_json::to_value(client.ax_collections_list(me, index, 1, 50, query).unwrap()).unwrap();
            assert_eq!(read(CollectionQuery::default()), fixture["list"]);
            assert_eq!(read(CollectionQuery { post: Some(11005), ..Default::default() }), fixture["listPost"]);
            let error = client.ax_collections_list(me, index, 1, 50, CollectionQuery::default()).unwrap_err();
            assert_eq!(error.code, "invalid_response");
        });
        assert!(requests[0].0.starts_with("GET /site/wp-json/axismundi/activitypub/collections?"));
        assert!(requests.iter().all(|(line, _)| line.contains("context=edit")));
        assert!(requests[1].0.contains("post=11005"));
    }

    #[test]
    fn actor_directory_fixture_with_edit_fallback_and_import() {
        let fixture: Value = serde_json::from_str(include_str!(
            "../../gui/src/app/wordpress/actors/actors.fixture.json"
        ))
        .unwrap();
        let denied = fixture_refusal("rest_forbidden_context");
        let view = fixture_page(&fixture["listView"]);
        let edit = fixture_page(&fixture["list"]);
        let detail = fixture_response(200, &fixture["get"]["actor"]);
        let created = fixture_response(201, &fixture["import"]["actor"]);
        let refreshed = fixture_response(200, &fixture["import"]["actor"]);
        let requests = exchange(
            &[
                &denied, &view, &view, &detail, &denied, &edit, &created, &refreshed,
            ],
            |client, me| {
                let root = me.join("../../../").unwrap();
                let index = root.as_str();
                let list = |fresh, query| {
                    serde_json::to_value(
                        client
                            .ax_actors_list(me, index, 1, 20, query, fresh)
                            .unwrap(),
                    )
                    .unwrap()
                };
                assert_eq!(
                    client
                        .ax_actor_get(me, index, "../actors")
                        .unwrap_err()
                        .code,
                    "invalid_actor_uuid"
                );
                assert_eq!(
                    client.ax_actor_import(me, index, "  ").unwrap_err().code,
                    "invalid_actor_resource"
                );
                assert!(
                    client
                        .ax_actor_import(
                            me,
                            "https://elsewhere.test/wp-json/",
                            "https://example.com/alice"
                        )
                        .is_err()
                );
                for _ in 0..2 {
                    assert_eq!(
                        list(
                            false,
                            ActorQuery {
                                origin: Some("remote".into()),
                                ..Default::default()
                            }
                        ),
                        fixture["listView"]
                    );
                }
                let uuid = fixture["get"]["actor"]["uuid"].as_str().unwrap();
                assert_eq!(
                    serde_json::to_value(client.ax_actor_get(me, index, uuid).unwrap()).unwrap(),
                    fixture["get"]
                );
                let query = ActorQuery {
                    status: Some("disabled".into()),
                    ..Default::default()
                };
                assert_eq!(
                    client
                        .ax_actors_list(me, index, 1, 20, query, false)
                        .unwrap_err()
                        .code,
                    "rest_forbidden_context"
                );
                assert_eq!(list(true, ActorQuery::default()), fixture["list"]);
                let resource = "@user@social.example";
                assert_eq!(
                    serde_json::to_value(client.ax_actor_import(me, index, resource).unwrap())
                        .unwrap(),
                    fixture["import"]
                );
                let refreshed =
                    serde_json::to_value(client.ax_actor_import(me, index, resource).unwrap())
                        .unwrap();
                assert_eq!(
                    refreshed,
                    serde_json::json!({"actor":fixture["import"]["actor"],"created":false})
                );
            },
        );
        for (i, (header, body)) in requests.iter().enumerate() {
            assert!(
                header.contains("/site/wp-json/axismundi/activitypub/actors"),
                "{header}"
            );
            if i >= 6 {
                assert!(header.starts_with("POST "), "{header}");
                assert_eq!(
                    serde_json::from_slice::<Value>(body).unwrap(),
                    serde_json::json!({"resource":"@user@social.example"})
                );
            } else {
                assert!(header.starts_with("GET ") && body.is_empty(), "{header}");
                assert_eq!(
                    header.contains("context=view"),
                    [1, 2].contains(&i),
                    "{header}"
                );
            }
        }
        assert!(requests[4].0.contains("status=disabled"));
    }

    #[test]
    fn actor_collection_scope_is_edit_only_and_never_falls_back_to_view() {
        let fixture: Value = serde_json::from_str(include_str!(
            "../../gui/src/app/wordpress/actors/actors.fixture.json"
        ))
        .unwrap();
        let denied = fixture_refusal("rest_forbidden_context");
        let edit = fixture_page(&fixture["list"]);
        let uuid = "20b584d1-ed5c-425f-b4eb-964d60bb6b9b";
        let requests = exchange(&[&edit, &denied], |client, me| {
            let root = me.join("../../../").unwrap();
            let index = root.as_str();
            let scoped = |collection: &str| ActorQuery {
                collection: Some(collection.into()),
                ..Default::default()
            };
            assert_eq!(
                client.ax_actors_list(me, index, 1, 20, scoped("../x"), false).unwrap_err().code,
                "invalid_actor_filters"
            );
            assert_eq!(
                serde_json::to_value(client.ax_actors_list(me, index, 1, 20, scoped(uuid), false).unwrap()).unwrap(),
                fixture["list"]
            );
            // A refusal is the answer: a member query never turns into the unscoped public view.
            assert_eq!(
                client.ax_actors_list(me, index, 1, 20, scoped(uuid), true).unwrap_err().code,
                "rest_forbidden_context"
            );
        });
        assert_eq!(requests.len(), 2);
        for (header, _) in &requests {
            assert!(header.contains(&format!("collection={uuid}")) && header.contains("context=edit"), "{header}");
        }
    }

    #[test]
    fn wordpress_namespace_matches_fixture_and_keeps_regex_routes() {
        let fixture: Value = serde_json::from_str(include_str!(
            "../../gui/src/app/settings/wordpress-namespace.fixture.json"
        ))
        .unwrap();
        let raw = fixture["raw"].as_str().unwrap().to_owned();
        let result = NamespaceIndex::from_document("wp/v2", 200, raw.clone()).unwrap();
        assert_eq!(serde_json::to_value(result).unwrap(), fixture);
        assert!(NamespaceIndex::from_document("different/v1", 200, raw).is_err());
    }

    #[test]
    fn wordpress_namespace_url_stays_on_the_discovered_installation() {
        let me = Url::parse("https://blog.test/site/wp-json/wp/v2/users/me").unwrap();
        let index = "https://blog.test/site/wp-json/";
        assert_eq!(
            namespace_url(&me, index, "wp/v2").unwrap().as_str(),
            "https://blog.test/site/wp-json/wp/v2"
        );
        for namespace in ["../wp/v2", "wp//v2", "wp/v2?x", "%2e%2e/wp", "/wp/v2"] {
            assert!(namespace_url(&me, index, namespace).is_err(), "{namespace}");
        }
        assert!(namespace_url(&me, "https://other.test/wp-json/", "wp/v2").is_err());
    }

    #[test]
    fn a_late_users_edit_refusal_does_not_undo_a_refresh() {
        exchange(&[], |client, _| {
            let access = &client.wp_users_edit_denied;
            let before = access.epoch(false).unwrap();
            let refreshed = access.epoch(true).unwrap();
            access.refuse(before);
            assert_eq!(
                access.epoch(false),
                Some(refreshed),
                "a refusal from before the refresh is ignored"
            );
            access.refuse(refreshed);
            assert_eq!(access.epoch(false), None);
            assert!(access.epoch(true).is_some(), "fresh asks edit again");
        });
    }

    fn exchange(responses: &[&str], request: impl FnOnce(&Client, &Url)) -> Vec<(String, Vec<u8>)> {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        listener.set_nonblocking(true).unwrap();
        let me = Url::parse(&format!(
            "http://{}/site/wp-json/wp/v2/users/me",
            listener.local_addr().unwrap()
        ))
        .unwrap();
        let responses: Vec<_> = responses
            .iter()
            .map(|response| response.to_string())
            .collect();
        let worker = thread::spawn(move || {
            let mut requests = Vec::new();
            for response in responses {
                let deadline = std::time::Instant::now() + Duration::from_secs(5);
                let mut stream = loop {
                    match listener.accept() {
                        Ok((stream, _)) => break stream,
                        Err(error)
                            if error.kind() == std::io::ErrorKind::WouldBlock
                                && std::time::Instant::now() < deadline =>
                        {
                            thread::sleep(Duration::from_millis(5))
                        }
                        Err(error) => panic!("Mock WordPress did not get a request: {error}"),
                    }
                };
                stream.set_nonblocking(false).unwrap();
                stream
                    .set_read_timeout(Some(Duration::from_secs(5)))
                    .unwrap();
                let mut reader = BufReader::new(&mut stream);
                let mut headers = String::new();
                loop {
                    let mut line = String::new();
                    assert_ne!(reader.read_line(&mut line).unwrap(), 0);
                    headers.push_str(&line);
                    if line == "\r\n" {
                        break;
                    }
                }
                let len = headers
                    .lines()
                    .find_map(|line| {
                        let (name, value) = line.split_once(':')?;
                        name.eq_ignore_ascii_case("content-length")
                            .then(|| value.trim().parse::<usize>().unwrap())
                    })
                    .unwrap_or(0);
                let mut body = vec![0; len];
                reader.read_exact(&mut body).unwrap();
                requests.push((headers, body));
                if let Some((head, body)) = response.split_once("\n\n") {
                    write!(
                        stream,
                        "{}\r\nConnection: close\r\nContent-Length: {}\r\n\r\n{}",
                        head.replace('\n', "\r\n"),
                        body.len(),
                        body
                    )
                    .unwrap();
                }
            }
            requests
        });
        request(
            &Client::without_redirects(Credentials {
                user: "editor".into(),
                secret: "test".into(),
            }),
            &me,
        );
        worker.join().unwrap()
    }

    #[test]
    fn users_fixture_matches_core_reads_and_wordpress_controls_access() {
        let fixture: Value = serde_json::from_str(include_str!(
            "../../gui/src/app/wordpress/users/users.fixture.json"
        ))
        .unwrap();
        let list = fixture_page(&fixture["list"]);
        let list_edit = fixture_page(&fixture["listEdit"]);
        let detail = fixture_response(200, &fixture["get"]);
        let detail_edit = fixture_response(200, &fixture["getEdit"]);
        let denied = fixture_refusal("rest_forbidden_context");
        let role_denied = fixture_refusal("rest_user_cannot_view");
        let requests = exchange(
            &[
                &denied,
                &list,
                &list,
                &detail_edit,
                &role_denied,
                &list_edit,
                &denied,
                &detail,
            ],
            |client, me| {
                assert_eq!(
                    client
                        .wp_users_list(me, 0, 25, UserQuery::default(), false)
                        .unwrap_err()
                        .code,
                    "invalid_page"
                );
                assert_eq!(
                    client
                        .wp_users_list(me, 1, 101, UserQuery::default(), false)
                        .unwrap_err()
                        .code,
                    "invalid_page"
                );
                assert_eq!(
                    client.wp_user_get(me, 0).unwrap_err().code,
                    "invalid_user_id"
                );
                let listing = |fresh| {
                    serde_json::to_value(
                        client
                            .wp_users_list(me, 1, 25, UserQuery::default(), fresh)
                            .unwrap(),
                    )
                    .unwrap()
                };
                assert_eq!(listing(false), fixture["list"]);
                assert_eq!(listing(false), fixture["list"]);
                assert_eq!(client.wp_user_get(me, 1).unwrap(), fixture["getEdit"]);
                let query = serde_json::from_value(serde_json::json!({
                "search":"Admin & editor","roles":["administrator","editor"],"orderby":"name","order":"asc"
            })).unwrap();
                let error = client.wp_users_list(me, 1, 25, query, true).unwrap_err();
                assert_eq!(error.code, "rest_user_cannot_view");
                assert_eq!(error.status, Some(403));
                assert_eq!(listing(true), fixture["listEdit"]);
                assert_eq!(client.wp_user_get(me, 1).unwrap(), fixture["get"]);
            },
        );
        for (index, (headers, body)) in requests.iter().enumerate() {
            let path = if [3, 6, 7].contains(&index) {
                "users/1?"
            } else {
                "users?"
            };
            assert!(
                headers.starts_with(&format!("GET /site/wp-json/wp/v2/{path}")),
                "{headers}"
            );
            assert_eq!(
                headers.contains("context=edit"),
                [0, 3, 4, 5, 6].contains(&index),
                "{headers}"
            );
            assert!(body.is_empty());
        }
        let request = requests[4].0.lines().next().unwrap();
        assert!(request.contains("search=Admin+%26+editor"), "{request}");
        assert!(
            request.contains("roles=administrator%2Ceditor"),
            "{request}"
        );
        assert!(request.contains("orderby=name&order=asc"), "{request}");
        assert!(!requests[5].0.contains("email"));
    }

    fn fixture_response(status: u16, body: &Value) -> String {
        format!("HTTP/1.1 {status} Fixture\nContent-Type: application/json\n\n{body}")
    }

    fn fixture_refusal(code: &str) -> String {
        fixture_response(
            403,
            &serde_json::json!({"code":code,"message":"Not allowed.","data":{"status":403}}),
        )
    }

    fn fixture_page(page: &Value) -> String {
        format!(
            "HTTP/1.1 200 OK\nX-WP-Total: {}\nX-WP-TotalPages: {}\n\n{}",
            page["total"], page["totalPages"], page["items"]
        )
    }

    #[test]
    fn role_totals_match_fixture_and_do_not_hide_errors() {
        let fixture: Value = serde_json::from_str(include_str!(
            "../../gui/src/app/wordpress/users/users.fixture.json"
        ))
        .unwrap();
        let totals = fixture["roleTotals"].as_array().unwrap();
        let responses: Vec<_> = totals.iter().map(|entry| {
            let total = entry["total"].as_u64().unwrap();
            fixture_page(&serde_json::json!({"total":total,"totalPages":total,"items":if total == 0 { vec![] } else { vec![serde_json::json!({"id":1})] }}))
        }).chain(std::iter::once(fixture_refusal("rest_user_cannot_view"))).collect();
        let roles = || {
            totals
                .iter()
                .map(|entry| entry["role"].as_str().unwrap().into())
                .collect()
        };
        let requests = exchange(
            &responses.iter().map(String::as_str).collect::<Vec<_>>(),
            |client, me| {
                assert_eq!(
                    client
                        .wp_users_role_totals(me, vec!["author".into(); 21])
                        .unwrap_err()
                        .code,
                    "invalid_roles"
                );
                assert_eq!(
                    serde_json::to_value(client.wp_users_role_totals(me, roles()).unwrap())
                        .unwrap(),
                    fixture["roleTotals"]
                );
                assert_eq!(
                    client.wp_users_role_totals(me, roles()).unwrap_err().code,
                    "rest_user_cannot_view"
                );
            },
        );
        for ((request, _), entry) in requests.iter().zip(totals) {
            assert!(
                request.contains(&format!(
                    "per_page=1&roles={}&context=edit&_fields=id",
                    entry["role"].as_str().unwrap()
                )),
                "{request}"
            );
        }
    }

    #[test]
    fn comments_fixture_keeps_guest_and_missing_parent_and_relays_status_error() {
        let fixture: Value = serde_json::from_str(include_str!(
            "../../gui/src/app/wordpress/comments/comments.fixture.json"
        ))
        .unwrap();
        let list = fixture_page(&fixture["list"]);
        let mut edit_list = fixture["list"].clone();
        edit_list["items"][1]["author_ip"] = "192.0.2.1".into();
        edit_list["items"][1]["author_user_agent"] = "Fixture".into();
        let mut edit_wire = edit_list.clone();
        edit_wire["items"][0]["content"]["raw"] = "First.".into();
        let edit = fixture_page(&edit_wire);
        let detail = fixture_response(200, &fixture["get"]);
        let context_denied = fixture_refusal("rest_forbidden_context");
        let denied = fixture_refusal("rest_forbidden_param");
        let requests = exchange(
            &[
                &context_denied,
                &list,
                &list,
                &context_denied,
                &detail,
                &denied,
                &edit,
            ],
            |client, me| {
                let query = serde_json::from_value(serde_json::json!({
                    "post":42,"parent":[0,11],"author":[1,0],"order":"asc","search":"first & reply"
                }))
                .unwrap();
                assert_eq!(
                    serde_json::to_value(
                        client.wp_comments_list(me, 1, 100, query, false).unwrap()
                    )
                    .unwrap(),
                    fixture["list"]
                );
                assert_eq!(
                    serde_json::to_value(
                        client
                            .wp_comments_list(me, 1, 100, CommentQuery::default(), false)
                            .unwrap()
                    )
                    .unwrap(),
                    fixture["list"]
                );
                assert_eq!(client.wp_comment_get(me, 11).unwrap(), fixture["get"]);
                assert_eq!(
                    client.wp_comment_get(me, 0).unwrap_err().code,
                    "invalid_comment_id"
                );
                let query = CommentQuery {
                    status: Some("hold".into()),
                    ..Default::default()
                };
                assert_eq!(
                    client
                        .wp_comments_list(me, 1, 25, query, false)
                        .unwrap_err()
                        .code,
                    "rest_forbidden_param"
                );
                assert_eq!(
                    serde_json::to_value(
                        client
                            .wp_comments_list(me, 1, 100, CommentQuery::default(), true)
                            .unwrap()
                    )
                    .unwrap(),
                    edit_list
                );
            },
        );
        assert!(requests[0].0.contains(
            "per_page=100&post=42&parent=0%2C11&search=first+%26+reply&author=1%2C0&order=asc"
        ));
        assert!(
            requests[3]
                .0
                .starts_with("GET /site/wp-json/wp/v2/comments/11?context=edit")
        );
        assert!(requests[5].0.contains("status=hold"));
        for (index, (request, _)) in requests.iter().enumerate() {
            let edit = [0, 3, 6].contains(&index);
            assert_eq!(request.contains("context=edit"), edit, "{request}");
            assert_eq!(request.contains("author_ip"), edit, "{request}");
            assert!(
                request.contains("_embed=up") && !request.contains("&type="),
                "{request}"
            );
            assert!(
                !request.contains("author_email") && !request.contains("author_url"),
                "{request}"
            );
        }
    }

    #[test]
    fn comment_totals_use_only_the_count_header_and_fail_as_a_batch() {
        let fixture: Value = serde_json::from_str(include_str!(
            "../../gui/src/app/wordpress/comments/comments.fixture.json"
        ))
        .unwrap();
        let entries = fixture["statusTotals"].as_array().unwrap();
        let statuses = || {
            entries
                .iter()
                .map(|entry| entry["status"].as_str().unwrap().into())
                .collect()
        };
        let responses: Vec<_> = entries
            .iter()
            .map(|entry| format!("HTTP/1.1 200 OK\nX-WP-Total: {}\n\n[]", entry["total"]))
            .chain([
                "HTTP/1.1 200 OK\nX-WP-Total: 1\n\n[]".into(),
                fixture_refusal("rest_forbidden_param"),
            ])
            .collect();
        let requests = exchange(
            &responses.iter().map(String::as_str).collect::<Vec<_>>(),
            |client, me| {
                let query = || CommentTotalQuery {
                    post: Some(42),
                    author: Some(vec![1, 2]),
                };
                assert_eq!(
                    client
                        .wp_comments_totals(me, vec!["hold".into(); 11], query())
                        .unwrap_err()
                        .code,
                    "invalid_comment_statuses"
                );
                assert_eq!(
                    client
                        .wp_comments_totals(me, vec!["pending".into()], query())
                        .unwrap_err()
                        .code,
                    "invalid_comment_statuses"
                );
                assert_eq!(
                    serde_json::to_value(
                        client.wp_comments_totals(me, statuses(), query()).unwrap()
                    )
                    .unwrap(),
                    fixture["statusTotals"]
                );
                assert_eq!(
                    client
                        .wp_comments_totals(me, statuses(), query())
                        .unwrap_err()
                        .code,
                    "rest_forbidden_param"
                );
            },
        );
        for ((request, _), entry) in requests.iter().zip(entries.iter().cycle()) {
            assert!(
                request.contains(&format!(
                    "status={}&per_page=1&_fields=id&post=42&author=1%2C2",
                    entry["status"].as_str().unwrap()
                )),
                "{request}"
            );
            assert!(
                !request.contains("context=")
                    && !request.contains("_embed")
                    && !request.contains("author_ip")
            );
        }
    }

    #[test]
    fn typed_reads_use_discovered_routes_and_validate_before_fetching() {
        let fixture: Value = serde_json::from_str(include_str!(
            "../../gui/src/app/wordpress/posts/posts.fixture.json"
        ))
        .unwrap();
        let types: std::collections::BTreeMap<&str, &Value> = fixture["types"]
            .as_array()
            .unwrap()
            .iter()
            .map(|entry| (entry["slug"].as_str().unwrap(), entry))
            .collect();
        let discovery = format!(
            "HTTP/1.1 200 OK\n\n{}",
            serde_json::to_string(&types).unwrap()
        );
        let page = |items: &Value| {
            format!("HTTP/1.1 200 OK\nX-WP-Total: 1\nX-WP-TotalPages: 1\n\n{items}")
        };
        let listing = page(&fixture["portfolioList"]["items"]);
        let mut wire_detail = fixture["portfolioGet"].clone();
        wire_detail["_embedded"]["author"][0]["avatar_urls"] =
            serde_json::json!({"96": "https://avatar.example/"});
        wire_detail["_embedded"]["wp:term"][0][0]["description"] = "Not needed".into();
        wire_detail["_embedded"]["other"] = serde_json::json!([{}]);
        let detail = format!("HTTP/1.1 200 OK\n\n{wire_detail}");
        let mut media_items = fixture["featuredMedia"].clone();
        media_items[0]["media_details"]["width"] = 960.into();
        let media = page(&media_items);
        let requests = exchange(&[&discovery, &listing, &detail, &media], |client, me| {
            let index = me.join("../../../").unwrap();
            let found = client.wp_types(me).unwrap();
            assert_eq!(serde_json::to_value(&found).unwrap(), fixture["types"]);
            let portfolio = &found[0];
            assert_eq!(
                check_post_type("page").unwrap_err().code,
                "unsupported_type"
            );
            assert_eq!(
                client
                    .wp_posts_list(
                        me,
                        &index,
                        portfolio,
                        1,
                        25,
                        PostQuery {
                            terms: BTreeMap::from([("category".into(), vec![1])]),
                            ..Default::default()
                        },
                        &fixture["taxonomies"],
                    )
                    .unwrap_err()
                    .code,
                "unsupported_taxonomy"
            );
            let mut foreign = portfolio.clone();
            foreign.rest_namespace = "https://other.example/wp/v2".into();
            assert_eq!(
                client
                    .wp_post_get(me, &index, &foreign, 6618)
                    .unwrap_err()
                    .code,
                "local_request"
            );
            let foreign_root = Url::parse("https://other.example/wp-json/").unwrap();
            assert_eq!(
                client
                    .wp_post_get(me, &foreign_root, portfolio, 6618)
                    .unwrap_err()
                    .code,
                "local_request"
            );
            assert_eq!(
                serde_json::to_value(
                    client
                        .wp_posts_list(
                            me,
                            &index,
                            portfolio,
                            1,
                            25,
                            PostQuery::default(),
                            &Value::Null
                        )
                        .unwrap()
                )
                .unwrap(),
                fixture["portfolioList"]
            );
            assert_eq!(
                client.wp_post_get(me, &index, portfolio, 6618).unwrap(),
                fixture["portfolioGet"]
            );
            assert!(client.wp_featured_media(me, vec![]).unwrap().is_empty());
            assert_eq!(
                client.wp_featured_media(me, vec![8, 8]).unwrap(),
                fixture["featuredMedia"].as_array().unwrap().clone()
            );
        });
        assert!(requests[0].0.starts_with("GET /site/wp-json/wp/v2/types "));
        assert!(
            requests[1]
                .0
                .starts_with("GET /site/wp-json/wp/v2/jetpack-portfolio?")
        );
        assert!(requests[2].0.starts_with(
            "GET /site/wp-json/wp/v2/jetpack-portfolio/6618?_embed=author%2Cwp%3Aterm "
        ));
        assert!(requests[3].0.starts_with("GET /site/wp-json/wp/v2/media?page=1&per_page=1&include=8&_fields=id%2Csource_url%2Cmedia_details "));
    }

    #[test]
    fn post_taxonomy_filters_use_discovered_safe_parameters() {
        let fixture: Value = serde_json::from_str(include_str!(
            "../../gui/src/app/wordpress/posts/posts.fixture.json"
        ))
        .unwrap();
        let requests = exchange(
            &["HTTP/1.1 200 OK\nX-WP-Total: 0\nX-WP-TotalPages: 0\n\n[]"],
            |client, me| {
                let index = me.join("../../../").unwrap();
                let post: WpType = serde_json::from_value(fixture["types"][1].clone()).unwrap();
                let mut tax = fixture["taxonomies"].clone();
                tax["axismundi_geo_area"] = serde_json::json!({
                    "slug":"axismundi_geo_area", "rest_namespace":"wp/v2", "rest_base":"axismundi_geo_area"
                });
                let query =
                    || serde_json::from_value::<PostQuery>(fixture["termFilter"].clone()).unwrap();
                for (base, namespace) in [
                    ("author", "wp/v2"),
                    ("post_tag[]", "wp/v2"),
                    ("categories", "wp/v2"),
                    ("geo", "plugin/v1"),
                ] {
                    let mut invalid = tax.clone();
                    invalid["axismundi_geo_area"]["rest_base"] = base.into();
                    invalid["axismundi_geo_area"]["rest_namespace"] = namespace.into();
                    assert_eq!(
                        client
                            .wp_posts_list(me, &index, &post, 1, 25, query(), &invalid)
                            .unwrap_err()
                            .code,
                        "unsupported_taxonomy"
                    );
                }
                for ids in [vec![0], (1..=101).collect()] {
                    let mut invalid = query();
                    invalid.terms.insert("category".into(), ids);
                    assert_eq!(
                        client
                            .wp_posts_list(me, &index, &post, 1, 25, invalid, &tax)
                            .unwrap_err()
                            .code,
                        "invalid_term_ids"
                    );
                }
                assert_eq!(
                    client
                        .wp_posts_list(me, &index, &post, 1, 25, query(), &tax)
                        .unwrap()
                        .total,
                    0
                );
            },
        );
        assert!(requests[0].0.starts_with("GET /site/wp-json/wp/v2/posts?axismundi_geo_area=5&categories=3%2C4&page=1&per_page=25&author=7 "));
    }

    #[test]
    fn term_lookup_uses_discovered_route_and_projects_requested_ids() {
        let fixture: Value = serde_json::from_str(include_str!(
            "../../gui/src/app/wordpress/posts/posts.fixture.json"
        ))
        .unwrap();
        assert!(
            matches!(TermLookupIds::new(vec![0]), Err(error) if error.code == "invalid_term_ids")
        );
        assert!(
            matches!(TermLookupIds::new((1..=101).collect()), Err(error) if error.code == "invalid_term_ids")
        );
        let requests = exchange(
            &[
                "HTTP/1.1 200 OK\n\n[{\"id\":3,\"name\":\"Bing\",\"slug\":\"bing\"},{\"id\":8,\"name\":\"Other\"}]",
            ],
            |client, me| {
                let index = me.join("../../../").unwrap();
                let mut taxonomy =
                    serde_json::json!({"rest_namespace":"wp/v2","rest_base":"../users"});
                assert_eq!(
                    client
                        .wp_terms_lookup(
                            me,
                            &index,
                            &taxonomy,
                            TermLookupIds::new(vec![3]).unwrap()
                        )
                        .unwrap_err()
                        .code,
                    "local_request"
                );
                taxonomy["rest_base"] = "jetpack-portfolio-type".into();
                let foreign = Url::parse("https://elsewhere.example/wp-json/").unwrap();
                assert_eq!(
                    client
                        .wp_terms_lookup(
                            me,
                            &foreign,
                            &taxonomy,
                            TermLookupIds::new(vec![3]).unwrap()
                        )
                        .unwrap_err()
                        .code,
                    "local_request"
                );
                assert_eq!(
                    serde_json::json!(
                        client
                            .wp_terms_lookup(
                                me,
                                &index,
                                &taxonomy,
                                TermLookupIds::new(vec![3, 3]).unwrap()
                            )
                            .unwrap()
                    ),
                    fixture["termLookup"]
                );
            },
        );
        assert!(requests[0].0.starts_with(
            "GET /site/wp-json/wp/v2/jetpack-portfolio-type?include=3&per_page=1&_fields=id%2Cname "
        ));
    }

    #[test]
    fn posts_embeds_projects_related_data_and_preserves_http_errors() {
        let fixture: Value = serde_json::from_str(include_str!(
            "../../gui/src/app/wordpress/posts/posts.fixture.json"
        ))
        .unwrap();
        let body = serde_json::json!([
            {"id":42,"_embedded":{
                "author":[{"id":7,"name":"Editor","link":"https://blog.example/","avatar_urls":{}}],
                "wp:term":[[{"id":3,"name":"Design &amp; Art","taxonomy":"category","description":"unused"}],[{"code":"rest_forbidden"}]],
                "wp:featuredmedia":[{"id":8,"source_url":"https://blog.example/example.jpg","media_details":{"sizes":{},"width":900}}]
            }},
            {"id":43,"_embedded":{"author":[{"code":"rest_forbidden"}],"wp:term":[[{"code":"rest_forbidden"}]],"wp:featuredmedia":[{"code":"rest_forbidden"}]}},
            {"id":44}
        ]);
        for invalid in [vec![], vec![0], (1..=101).collect()] {
            assert!(
                matches!(PostEmbedIds::new(invalid), Err(error) if error.code == "invalid_post_ids")
            );
        }
        let response = format!("HTTP/1.1 200 OK\n\n{body}");
        let requests = exchange(
            &[
                &response,
                "HTTP/1.1 429 Too Many Requests\n\n{\"code\":\"rate_limit\",\"message\":\"Slow down\"}",
            ],
            |client, me| {
                let index = me.join("../../../").unwrap();
                let post: WpType = serde_json::from_value(fixture["types"][1].clone()).unwrap();
                let rows = client
                    .wp_posts_embeds(
                        me,
                        &index,
                        &post,
                        PostEmbedIds::new(vec![43, 42, 42]).unwrap(),
                        vec!["draft".into(), "pending".into()],
                    )
                    .unwrap();
                assert_eq!(serde_json::to_value(rows).unwrap(), fixture["postEmbeds"]);
                let error = client
                    .wp_posts_embeds(
                        me,
                        &index,
                        &post,
                        PostEmbedIds::new(vec![42]).unwrap(),
                        vec![],
                    )
                    .unwrap_err();
                assert_eq!(
                    (error.status, error.code.as_str()),
                    (Some(429), "rate_limit")
                );
            },
        );
        assert!(requests[0].0.starts_with("GET /site/wp-json/wp/v2/posts?include=42%2C43&per_page=2&_embed=author%2Cwp%3Aterm%2Cwp%3Afeaturedmedia&_fields=id%2C_links%2C_embedded&status=draft%2Cpending "));
        assert!(!requests[1].0.lines().next().unwrap().contains("status="));
    }

    #[test]
    fn missing_post_author_does_not_hide_the_post() {
        let mut post = serde_json::json!({
            "id": 7, "content": {"rendered": "<p>Post</p>"},
            "_embedded": {"author": [{"code": "rest_user_invalid_id", "data": {"status": 404}}],
                          "wp:term": [[{"code": "rest_forbidden"}]]}
        });
        retain_post_embeds(&mut post);
        assert_eq!(post["content"]["rendered"], "<p>Post</p>");
        assert_eq!(
            post["_embedded"],
            serde_json::json!({"author": [null], "wp:term": [[]]})
        );
    }

    #[test]
    fn post_authors_are_requested_once_and_restricted_to_requested_names() {
        let fixture: Value = serde_json::from_str(include_str!(
            "../../gui/src/app/wordpress/posts/posts.fixture.json"
        ))
        .unwrap();
        let requests = exchange(
            &[
                "HTTP/1.1 200 OK\nX-WP-Total: 2\nX-WP-TotalPages: 1\n\n[{\"id\":7,\"name\":\"Editor\",\"extra\":true},{\"id\":8,\"name\":\"Other\"}]",
            ],
            |client, me| {
                assert!(client.wp_post_authors(me, vec![]).unwrap().is_empty());
                assert_eq!(
                    client.wp_post_authors(me, vec![0]).unwrap_err().code,
                    "invalid_author_ids"
                );
                assert_eq!(
                    serde_json::json!(client.wp_post_authors(me, vec![7, 7]).unwrap()),
                    fixture["authors"]
                );
            },
        );
        assert!(requests[0].0.starts_with(
            "GET /site/wp-json/wp/v2/users?page=1&per_page=1&include=7&_fields=id%2Cname "
        ));
    }

    #[test]
    fn posts_and_terms_use_read_only_collection_routes() {
        let fixture: Value = serde_json::from_str(include_str!(
            "../../gui/src/app/wordpress/posts/posts.fixture.json"
        ))
        .unwrap();
        let response = format!(
            "HTTP/1.1 200 OK\nX-WP-Total: 2\nX-WP-TotalPages: 1\n\n{}",
            fixture["hierarchicalTerms"]["items"]
        );
        let requests = exchange(
            &[
                "HTTP/1.1 400 Bad Request\n\n{\"code\":\"rest_forbidden_status\",\"message\":\"Denied\",\"data\":{\"status\":400}}",
                &response,
            ],
            |client, me| {
                let error = client
                    .posts_list(
                        endpoint(me, "posts"),
                        1,
                        25,
                        PostQuery {
                            status: vec!["publish".into(), "draft".into()],
                            ..Default::default()
                        },
                    )
                    .unwrap_err();
                assert_eq!(error.code, "rest_forbidden_status");
                let index = me.join("../../../").unwrap();
                let taxonomy = &fixture["hierarchicalTaxonomy"];
                let terms = client
                    .wp_terms_list(
                        me,
                        &index,
                        taxonomy,
                        1,
                        100,
                        TermQuery {
                            hide_empty: Some(true),
                            ..Default::default()
                        },
                    )
                    .unwrap();
                assert_eq!(
                    serde_json::to_value(terms).unwrap(),
                    fixture["hierarchicalTerms"]
                );
                let mut invalid = taxonomy.clone();
                invalid["rest_base"] = "users/me".into();
                assert_eq!(
                    client
                        .wp_terms_list(me, &index, &invalid, 1, 25, TermQuery::default())
                        .unwrap_err()
                        .code,
                    "local_request"
                );
            },
        );
        assert!(requests[0].0.starts_with(
            "GET /site/wp-json/wp/v2/posts?page=1&per_page=25&status=publish%2Cdraft "
        ));
        assert!(requests[1].0.starts_with(
            "GET /site/wp-json/wp/v2/jetpack-portfolio-type?page=1&per_page=100&_fields=id%2Cname%2Cparent%2Ccount&hide_empty=true "
        ));
    }

    #[test]
    fn list_uses_server_paging_and_structured_errors() {
        let requests = exchange(
            &[
                "HTTP/1.1 200 OK\nX-WP-Total: 53\nX-WP-TotalPages: 3\n\n[{\"id\":42,\"custom\":true}]",
                "HTTP/1.1 200 OK\nX-WP-Total: 0\nX-WP-TotalPages: invalid\n\n[]",
                "HTTP/1.1 400 Bad Request\n\n{\"code\":\"rest_post_invalid_page_number\",\"message\":\"Out of range\",\"data\":{\"status\":400}}",
            ],
            |client, me| {
                let page = client
                    .wp_media_list(
                        me,
                        2,
                        25,
                        MediaQuery {
                            search: Some("a & b".into()),
                            ..Default::default()
                        },
                    )
                    .unwrap();
                assert_eq!(
                    (page.total, page.total_pages, page.page, page.per_page),
                    (53, 3, 2, 25)
                );
                assert_eq!(page.items[0]["custom"], true);
                assert_eq!(
                    client
                        .wp_media_list(me, 1, 25, MediaQuery::default())
                        .unwrap_err()
                        .code,
                    "invalid_pagination"
                );
                let error = client
                    .wp_media_list(me, 5, 25, MediaQuery::default())
                    .unwrap_err();
                assert_eq!(error.code, "rest_post_invalid_page_number");
                assert_eq!((error.status, error.wp_status), (Some(400), Some(400)));
            },
        );
        assert!(
            requests[0]
                .0
                .starts_with("GET /site/wp-json/wp/v2/media?page=2&per_page=25&search=a+%26+b ")
        );
    }

    #[test]
    fn upload_sends_multipart_and_recovers_known_ids_without_resending() {
        let name = "\u{d55c}\u{ae00}.png";
        let requests = exchange(
            &[
                "HTTP/1.1 201 Created\n\n{\"id\":42}",
                "HTTP/1.1 200 OK\n\n{\"id\":42,\"mime_type\":\"image/png\"}",
                "HTTP/1.1 504 Gateway Timeout\nX-WP-Upload-Attachment-ID: 43\n\n",
                "HTTP/1.1 503 Service Unavailable\n\n",
                "HTTP/1.1 502 Bad Gateway\n\n",
                "HTTP/1.1 403 Forbidden\n\n{\"code\":\"rest_cannot_create\",\"message\":\"Denied\",\"data\":{\"status\":403}}",
                "",
            ],
            |client, me| {
                let upload = || client.wp_media_upload(me, name, "image/png", 3, &b"png"[..]);
                assert!(
                    matches!(upload(), Upload::Ready { item, recovered: false } if item["id"] == 42)
                );
                assert!(matches!(
                    upload(),
                    Upload::Unconfirmed {
                        attachment_id: 43,
                        ..
                    }
                ));
                assert!(matches!(
                    upload(),
                    Upload::Unknown {
                        status: Some(502),
                        attachment_id: None
                    }
                ));
                assert!(
                    matches!(upload(), Upload::Failed { error } if error.code == "rest_cannot_create")
                );
                assert!(matches!(
                    upload(),
                    Upload::Unknown {
                        status: None,
                        attachment_id: None
                    }
                ));
            },
        );
        assert!(requests[0].0.starts_with("POST /site/wp-json/wp/v2/media "));
        let body = String::from_utf8_lossy(&requests[0].1);
        assert!(body.contains(&format!("name=\"file\"; filename=\"{name}\"")));
        assert!(body.contains("\r\n\r\npng\r\n"));
        assert_eq!(body.matches("Content-Disposition:").count(), 1);
        for (index, id) in [(1, 42), (3, 43)] {
            assert!(
                requests[index]
                    .0
                    .starts_with(&format!("GET /site/wp-json/wp/v2/media/{id}?context=edit "))
            );
        }
    }
}

fn positive_id(value: &Value) -> Option<u64> {
    value.get("id")?.as_u64().filter(|id| *id > 0)
}

#[derive(Debug, Serialize)]
pub struct NamespaceIndex {
    pub namespace: String,
    pub routes: Vec<NamespaceRoute>,
    pub raw: String,
}

#[derive(Debug, Serialize)]
pub struct NamespaceRoute {
    pub path: String,
    pub methods: BTreeSet<String>,
    pub args: BTreeSet<String>,
}

/// A plain (no emoji `reaction`) effective Like by `actor` of `object` among ledger listing items.
/// The ledger UUID of a local Actor: its id is `<namespace>/actors/<uuid>` exactly, as the server mints it.
fn local_actor_uuid(namespace: &Url, actor: &str) -> Option<String> {
    let uuid = actor.rsplit_once('/')?.1;
    if !actors::actor_uuid(uuid) {
        return None;
    }
    let mut expected = namespace.clone();
    expected.path_segments_mut().ok()?.pop_if_empty().push("actors").push(uuid);
    (expected.as_str() == actor).then(|| uuid.to_string())
}

fn effective_like(items: &[Value], actor: &str, object: &str) -> Option<String> {
    items.iter()
        .find(|item| {
            item["type"] == "Like" && item["status"] == "active" && item["object"] == object
                && item["actor"]["id"] == actor && item["reaction"].is_null()
        })
        .and_then(|item| item["id"].as_str())
        .map(str::to_string)
}

fn namespace_url(me: &Url, index: &str, namespace: &str) -> Result<Url, WpError> {
    let invalid = || {
        WpError::new(
            "local_request",
            "Invalid WordPress namespace or discovery URL.",
            None,
        )
    };
    let mut url = checked_http_url(index).map_err(|_| invalid())?;
    if url.origin() != me.origin() || url.query().is_some() || !url.path().ends_with('/') {
        return Err(invalid());
    }
    let segments: Vec<_> = namespace.split('/').collect();
    if segments.iter().any(|segment| {
        segment.is_empty()
            || matches!(*segment, "." | "..")
            || !segment
                .bytes()
                .all(|c| c.is_ascii_alphanumeric() || matches!(c, b'.' | b'_' | b'-'))
    }) {
        return Err(invalid());
    }
    url.path_segments_mut()
        .map_err(|_| invalid())?
        .pop_if_empty()
        .extend(segments);
    Ok(url)
}

fn taxonomy_url(me: &Url, index: &Url, taxonomy: &Value) -> Result<Url, WpError> {
    let invalid = || WpError::new("local_request", "Invalid WordPress taxonomy route.", None);
    let namespace = taxonomy["rest_namespace"].as_str().ok_or_else(invalid)?;
    let base = taxonomy["rest_base"]
        .as_str()
        .filter(|base| !base.contains('/'))
        .ok_or_else(invalid)?;
    namespace_url(me, index.as_str(), &format!("{namespace}/{base}"))
}

impl NamespaceIndex {
    fn from_document(namespace: &str, status: u16, raw: String) -> Result<Self, WpError> {
        let document = serde_json::from_str::<Value>(&raw);
        if !(200..300).contains(&status) {
            return Err(response_error(status, document.as_ref().ok()));
        }
        let invalid = || {
            WpError::new(
                "invalid_response",
                "WordPress did not return the requested namespace index.",
                None,
            )
        };
        let document = document.map_err(|_| invalid())?;
        if document["namespace"].as_str() != Some(namespace) {
            return Err(invalid());
        }
        let mut routes = Vec::new();
        for (path, route) in document["routes"].as_object().ok_or_else(invalid)? {
            let mut methods = BTreeSet::new();
            let mut args = BTreeSet::new();
            for endpoint in route["endpoints"].as_array().into_iter().flatten() {
                methods.extend(
                    endpoint["methods"]
                        .as_array()
                        .into_iter()
                        .flatten()
                        .filter_map(Value::as_str)
                        .map(str::to_owned),
                );
                args.extend(
                    endpoint["args"]
                        .as_object()
                        .into_iter()
                        .flatten()
                        .map(|(name, _)| name.clone()),
                );
            }
            routes.push(NamespaceRoute {
                path: path.clone(),
                methods,
                args,
            });
        }
        Ok(Self {
            namespace: namespace.into(),
            routes,
            raw,
        })
    }
}

impl Client {
    pub fn wp_rest_namespace(
        &self,
        me: &Url,
        index: &str,
        namespace: &str,
    ) -> Result<NamespaceIndex, WpError> {
        let url = namespace_url(me, index, namespace)?;
        let mut response = self.wp_get(&url)?;
        let status = response.status().as_u16();
        let bytes = response
            .body_mut()
            .with_config()
            .limit(8 * 1024 * 1024)
            .read_to_vec();
        let raw = bytes
            .ok()
            .and_then(|bytes| String::from_utf8(bytes).ok())
            .ok_or_else(|| {
                if (200..300).contains(&status) {
                    WpError::new(
                        "invalid_response",
                        "Could not read the WordPress namespace response.",
                        Some(status),
                    )
                } else {
                    response_error(status, None)
                }
            })?;
        NamespaceIndex::from_document(namespace, status, raw)
    }

    /// The Activity IRI of `actor`'s effective plain Like of `object`, as this server's CMS Activity ledger records it
    /// (`axismundi/activitypub/activities?context=edit`), or `None` when it records no such Like. ActivityPub has no
    /// way to ask "is my Like, made on another device, still in effect, and which IRI undoes it"; the ledger answers
    /// it without walking the outbox. The listing is not filtered by Actor (that filter takes the Actor's server UUID,
    /// which this client does not derive from its IRI), so the answer is matched on `actor.id`.
    pub fn wp_effective_like(&self, me: &Url, index: &str, actor: &str, object: &str) -> Result<Option<String>, WpError> {
        let namespace = namespace_url(me, index, "axismundi/activitypub")?;
        // Narrow to this Actor on the server: other Actors' Likes of a popular Object must not push ours off the
        // page. An Actor id this site did not mint has no ledger UUID, and that is "not known", never "not liked".
        let uuid = local_actor_uuid(&namespace, actor).ok_or_else(|| {
            WpError::new("unknown_actor_uuid", "The Actor id is not one of this site's Actor URLs.", None)
        })?;
        let mut url = namespace;
        url.path_segments_mut()
            .map_err(|_| WpError::new("local_request", "Invalid WordPress namespace URL.", None))?
            .pop_if_empty()
            .push("activities");
        url.query_pairs_mut()
            .append_pair("context", "edit")
            .append_pair("actor", &uuid)
            .append_pair("origin", "local")
            .append_pair("type", "Like")
            .append_pair("status", "active")
            .append_pair("object", object)
            .append_pair("per_page", "100");
        let document = read_document(self.wp_get(&url)?)?;
        let items = document.as_array().ok_or_else(|| {
            WpError::new("invalid_response", "Invalid Activity ledger response.", None)
        })?;
        Ok(effective_like(items, actor, object))
    }

    fn wp_get(&self, address: &Url) -> Result<Response<Body>, WpError> {
        self.get_response(address.as_str(), "application/json")
            .map(|(response, _)| response)
            .map_err(|error| {
                let detail = match error {
                    crate::Error::Transport(detail) => detail,
                    other => other.to_string(),
                };
                WpError::new(
                    "transport",
                    &format!("Could not reach WordPress: {detail}"),
                    None,
                )
            })
    }

    pub fn wp_me(&self, me: &Url) -> Result<Value, WpError> {
        let mut address = me.clone();
        address
            .query_pairs_mut()
            .append_pair("context", "edit")
            .append_pair("_fields", "id,name,avatar_urls,roles,capabilities");
        read_document(self.wp_get(&address)?)
    }

    pub fn wp_types(&self, me: &Url) -> Result<Vec<WpType>, WpError> {
        let document = read_document(self.wp_get(&endpoint(me, "types"))?)?;
        let invalid = || {
            WpError::new(
                "invalid_response",
                "Invalid WordPress post types response.",
                None,
            )
        };
        let types = document.as_object().ok_or_else(invalid)?;
        types
            .iter()
            .map(|(slug, value)| {
                let entry: WpType = serde_json::from_value(value.clone()).map_err(|_| invalid())?;
                if entry.slug != *slug {
                    return Err(invalid());
                }
                Ok(entry)
            })
            .collect()
    }

    pub fn wp_featured_media(&self, me: &Url, mut ids: Vec<u64>) -> Result<Vec<Value>, WpError> {
        ids.sort_unstable();
        ids.dedup();
        if ids.is_empty() {
            return Ok(Vec::new());
        }
        if ids.len() > 100 || ids.contains(&0) {
            return Err(WpError::new(
                "invalid_media_ids",
                "Expected at most 100 positive attachment IDs.",
                None,
            ));
        }
        let count = ids.len() as u32;
        let page = self.collection(
            endpoint(me, "media"),
            1,
            count,
            [
                ("include", csv(ids.clone())),
                // Some WordPress installations omit the dynamic media_details field
                // altogether when asked for only media_details.sizes.
                ("_fields", Some("id,source_url,media_details".into())),
            ],
        )?;
        Ok(page
            .items
            .into_iter()
            .filter_map(|item| {
                let id = positive_id(&item)?;
                ids.binary_search(&id).ok()?;
                featured_reference(&item)
            })
            .collect())
    }

    pub fn wp_post_authors(&self, me: &Url, mut ids: Vec<u64>) -> Result<Vec<Value>, WpError> {
        ids.sort_unstable();
        ids.dedup();
        if ids.is_empty() {
            return Ok(Vec::new());
        }
        if ids.len() > 100 || ids.contains(&0) {
            return Err(WpError::new(
                "invalid_author_ids",
                "Expected at most 100 positive author IDs.",
                None,
            ));
        }
        let page = self.collection(
            endpoint(me, "users"),
            1,
            ids.len() as u32,
            [
                ("include", csv(ids.clone())),
                ("_fields", Some("id,name".into())),
            ],
        )?;
        Ok(page
            .items
            .into_iter()
            .filter_map(|item| {
                let id = positive_id(&item)?;
                ids.binary_search(&id).ok()?;
                Some(serde_json::json!({ "id": id, "name": item["name"].as_str()? }))
            })
            .collect())
    }

    pub fn wp_users_list(
        &self,
        me: &Url,
        page: u32,
        per_page: u32,
        query: UserQuery,
        fresh: bool,
    ) -> Result<WpPage, WpError> {
        let args = [
            ("search", query.search),
            ("roles", query.roles.and_then(csv)),
            (
                "orderby",
                query.orderby.map(|value| {
                    match value {
                        UserOrderBy::Name => "name",
                        UserOrderBy::RegisteredDate => "registered_date",
                        UserOrderBy::Id => "id",
                    }
                    .into()
                }),
            ),
            ("order", query.order.map(|value| value.as_str().into())),
        ];
        let read = |edit: bool| {
            let fields = if edit {
                "id,username,name,slug,roles,avatar_urls,link"
            } else {
                "id,name,slug,link,avatar_urls"
            };
            self.collection(
                endpoint(me, "users"),
                page,
                per_page,
                args.clone().into_iter().chain([
                    ("context", edit.then(|| "edit".into())),
                    ("_fields", Some(fields.into())),
                ]),
            )
        };
        self.wp_users_edit_denied.read(fresh, read)
    }

    pub fn wp_user_get(&self, me: &Url, id: u64) -> Result<Value, WpError> {
        if id == 0 {
            return Err(WpError::new(
                "invalid_user_id",
                "Expected a positive WordPress user ID.",
                None,
            ));
        }
        let read = |edit: bool| {
            let mut address = endpoint(me, &format!("users/{id}"));
            if edit {
                address.query_pairs_mut().append_pair("context", "edit");
            }
            address.query_pairs_mut().append_pair("_fields", if edit {
                "id,username,name,first_name,last_name,nickname,slug,email,url,description,link,locale,roles,capabilities,avatar_urls,_links"
            } else {
                "id,name,slug,description,url,link,avatar_urls,_links"
            });
            self.wp_read_item(&address, id, "user")
        };
        match read(true) {
            Err(error) if error.code == "rest_forbidden_context" => read(false),
            result => result,
        }
    }

    pub fn wp_users_role_totals(
        &self,
        me: &Url,
        roles: Vec<String>,
    ) -> Result<Vec<UserRoleTotal>, WpError> {
        if roles.len() > 20
            || roles
                .iter()
                .any(|role| role.trim().is_empty() || role.contains(','))
        {
            return Err(WpError::new(
                "invalid_roles",
                "Expected at most 20 individual WordPress roles.",
                None,
            ));
        }
        roles
            .into_iter()
            .map(|role| {
                let page = self.collection(
                    endpoint(me, "users"),
                    1,
                    1,
                    [
                        ("roles", Some(role.clone())),
                        ("context", Some("edit".into())),
                        ("_fields", Some("id".into())),
                    ],
                )?;
                Ok(UserRoleTotal {
                    role,
                    total: page.total,
                })
            })
            .collect()
    }

    pub fn wp_comments_list(
        &self,
        me: &Url,
        page: u32,
        per_page: u32,
        query: CommentQuery,
        fresh: bool,
    ) -> Result<WpPage, WpError> {
        let args = [
            ("post", query.post.map(|id| id.to_string())),
            ("parent", query.parent.and_then(csv)),
            ("status", query.status),
            ("search", query.search),
            ("author", query.author.and_then(csv)),
            ("order", query.order.map(|value| value.as_str().into())),
        ];
        self.wp_comments_edit_denied.read(fresh, |edit| {
            let mut result = self.collection(
                endpoint(me, "comments"),
                page,
                per_page,
                args.clone().into_iter().chain([
                    ("context", edit.then(|| "edit".into())),
                    ("_embed", Some("up".into())),
                    ("_fields", Some(comment_fields(edit).into())),
                ]),
            )?;
            result.items.iter_mut().for_each(comment_rendered_only);
            Ok(result)
        })
    }

    pub fn wp_comment_get(&self, me: &Url, id: u64) -> Result<Value, WpError> {
        if id == 0 {
            return Err(WpError::new(
                "invalid_comment_id",
                "Expected a positive WordPress comment ID.",
                None,
            ));
        }
        let read = |edit| {
            let mut address = endpoint(me, &format!("comments/{id}"));
            if edit {
                address.query_pairs_mut().append_pair("context", "edit");
            }
            address
                .query_pairs_mut()
                .append_pair("_embed", "up")
                .append_pair("_fields", comment_fields(edit));
            let mut item = self.wp_read_item(&address, id, "comment")?;
            comment_rendered_only(&mut item);
            Ok::<_, WpError>(item)
        };
        match read(true) {
            Err(error) if error.code == "rest_forbidden_context" => read(false),
            result => result,
        }
    }

    pub fn wp_comments_totals(
        &self,
        me: &Url,
        statuses: Vec<String>,
        query: CommentTotalQuery,
    ) -> Result<Vec<CommentStatusTotal>, WpError> {
        if statuses.len() > 10
            || statuses.iter().any(|status| {
                !matches!(
                    status.as_str(),
                    "all" | "hold" | "approve" | "spam" | "trash"
                )
            })
        {
            return Err(WpError::new(
                "invalid_comment_statuses",
                "Expected at most 10 WordPress comment statuses.",
                None,
            ));
        }
        let author = query.author.and_then(csv);
        statuses
            .into_iter()
            .map(|status| {
                let mut address = endpoint(me, "comments");
                {
                    let mut pairs = address.query_pairs_mut();
                    pairs
                        .append_pair("status", &status)
                        .append_pair("per_page", "1")
                        .append_pair("_fields", "id");
                    if let Some(post) = query.post {
                        pairs.append_pair("post", &post.to_string());
                    }
                    if let Some(author) = author.as_deref() {
                        pairs.append_pair("author", author);
                    }
                }
                let response = self.wp_get(&address)?;
                let total = header_number(&response, "x-wp-total");
                read_document(response)?;
                let total = total.ok_or_else(|| {
                    WpError::new(
                        "invalid_pagination",
                        "WordPress did not return a valid comment total.",
                        None,
                    )
                })?;
                Ok(CommentStatusTotal { status, total })
            })
            .collect()
    }

    fn wp_read_item(&self, address: &Url, id: u64, kind: &str) -> Result<Value, WpError> {
        let item = read_document(self.wp_get(address)?)?;
        if positive_id(&item) != Some(id) {
            return Err(WpError::new(
                "invalid_response",
                &format!("WordPress did not return the requested {kind}."),
                None,
            ));
        }
        Ok(item)
    }

    pub fn wp_media_list(
        &self,
        me: &Url,
        page: u32,
        per_page: u32,
        query: MediaQuery,
    ) -> Result<MediaPage, WpError> {
        if page == 0 || !(1..=100).contains(&per_page) {
            return Err(WpError::new(
                "invalid_page",
                "Invalid WordPress page or page size.",
                None,
            ));
        }
        let mut address = endpoint(me, "media");
        {
            let mut pairs = address.query_pairs_mut();
            pairs
                .append_pair("page", &page.to_string())
                .append_pair("per_page", &per_page.to_string());
            for (key, value) in [
                ("context", query.context),
                ("_fields", query.fields),
                ("search", query.search),
                ("orderby", query.orderby),
                ("order", query.order),
                ("media_type", query.media_type),
                ("mime_type", query.mime_type),
                ("author", query.author.map(|v| v.to_string())),
                ("parent", query.parent.map(|v| v.to_string())),
            ] {
                if let Some(value) = value {
                    pairs.append_pair(key, &value);
                }
            }
        }
        self.read_page(&address, page, per_page)
    }

    fn read_page(&self, address: &Url, page: u32, per_page: u32) -> Result<WpPage, WpError> {
        let response = self.wp_get(address)?;
        let total = header_number(&response, "x-wp-total");
        let total_pages = header_number(&response, "x-wp-totalpages");
        let mut document = read_document(response)?;
        let (Some(total), Some(total_pages)) = (total, total_pages) else {
            return Err(WpError::new(
                "invalid_pagination",
                "WordPress did not return valid pagination headers.",
                None,
            ));
        };
        let items = document.as_array_mut().map(std::mem::take).ok_or_else(|| {
            WpError::new("invalid_response", "WordPress did not return a list.", None)
        })?;
        Ok(MediaPage {
            items,
            total,
            total_pages,
            page,
            per_page,
        })
    }

    fn collection(
        &self,
        mut address: Url,
        page: u32,
        per_page: u32,
        args: impl IntoIterator<Item = (&'static str, Option<String>)>,
    ) -> Result<WpPage, WpError> {
        if page == 0 || !(1..=100).contains(&per_page) {
            return Err(WpError::new(
                "invalid_page",
                "Invalid WordPress page or page size.",
                None,
            ));
        }
        {
            let mut pairs = address.query_pairs_mut();
            pairs
                .append_pair("page", &page.to_string())
                .append_pair("per_page", &per_page.to_string());
            for (key, value) in args {
                if let Some(value) = value {
                    pairs.append_pair(key, &value);
                }
            }
        }
        self.read_page(&address, page, per_page)
    }

    pub fn wp_posts_list(
        &self,
        me: &Url,
        index: &Url,
        post_type: &WpType,
        page: u32,
        per_page: u32,
        mut query: PostQuery,
        taxonomies: &Value,
    ) -> Result<WpPage, WpError> {
        query.normalize_term_ids()?;
        let mut url = post_type.collection_url(me, index)?;
        query.append_terms(&mut url, post_type, taxonomies)?;
        self.posts_list(url, page, per_page, query)
    }

    fn posts_list(
        &self,
        address: Url,
        page: u32,
        per_page: u32,
        query: PostQuery,
    ) -> Result<WpPage, WpError> {
        self.collection(
            address,
            page,
            per_page,
            [
                ("context", query.context),
                ("_fields", query.fields),
                ("search", query.search),
                ("orderby", query.orderby),
                ("order", query.order),
                ("status", csv(query.status)),
                ("author", query.author.map(|v| v.to_string())),
                ("author_exclude", csv(query.author_exclude)),
                ("sticky", query.sticky.map(|v| v.to_string())),
            ],
        )
    }

    pub fn wp_post_get(
        &self,
        me: &Url,
        index: &Url,
        post_type: &WpType,
        id: u64,
    ) -> Result<Value, WpError> {
        if id == 0 {
            return Err(WpError::new(
                "invalid_post_id",
                "Expected a positive post ID.",
                None,
            ));
        }
        let mut url = post_type.collection_url(me, index)?;
        url.path_segments_mut()
            .expect("validated WordPress URL")
            .push(&id.to_string());
        url.query_pairs_mut()
            .append_pair("_embed", "author,wp:term");
        let mut item = read_document(self.wp_get(&url)?)?;
        if positive_id(&item) != Some(id) {
            return Err(WpError::new(
                "invalid_response",
                "WordPress did not return the requested post.",
                None,
            ));
        }
        retain_post_embeds(&mut item);
        Ok(item)
    }

    pub fn wp_posts_embeds(
        &self,
        me: &Url,
        index: &Url,
        post_type: &WpType,
        ids: PostEmbedIds,
        status: Vec<String>,
    ) -> Result<Vec<PostEmbeds>, WpError> {
        let ids = ids.0;
        let mut url = post_type.collection_url(me, index)?;
        url.query_pairs_mut()
            .append_pair("include", &csv(ids.clone()).expect("validated post IDs"))
            .append_pair("per_page", &ids.len().to_string())
            .append_pair("_embed", "author,wp:term,wp:featuredmedia")
            .append_pair("_fields", "id,_links,_embedded");
        if let Some(status) = csv(status) {
            url.query_pairs_mut().append_pair("status", &status);
        }
        let mut document = read_document(self.wp_get(&url)?)?;
        let items = document.as_array_mut().ok_or_else(|| {
            WpError::new(
                "invalid_response",
                "WordPress did not return a post list.",
                None,
            )
        })?;
        Ok(items
            .iter_mut()
            .filter_map(|item| {
                let id = positive_id(item)?;
                ids.binary_search(&id).ok()?;
                let featured_media = item["_embedded"]["wp:featuredmedia"]
                    .get(0)
                    .filter(|media| {
                        media["source_url"]
                            .as_str()
                            .is_some_and(|url| !url.is_empty())
                    })
                    .and_then(featured_reference);
                retain_post_embeds(item);
                let embeds = &mut item["_embedded"];
                let author = embeds["author"]
                    .get(0)
                    .filter(|author| !author.is_null())
                    .map(
                        |author| serde_json::json!({ "id": author["id"], "name": author["name"] }),
                    );
                let terms = embeds["wp:term"]
                    .as_array_mut()
                    .into_iter()
                    .flatten()
                    .filter_map(Value::as_array_mut)
                    .flat_map(std::mem::take)
                    .map(|mut term| {
                        term.as_object_mut().expect("projected term").remove("link");
                        term
                    })
                    .collect();
                Some(PostEmbeds {
                    id,
                    author,
                    terms,
                    featured_media,
                })
            })
            .collect())
    }

    pub fn wp_taxonomies(&self, me: &Url, post_type: &str) -> Result<Value, WpError> {
        let mut address = endpoint(me, "taxonomies");
        address.query_pairs_mut().append_pair("type", post_type);
        read_document(self.wp_get(&address)?)
    }

    pub fn wp_terms_lookup(
        &self,
        me: &Url,
        index: &Url,
        taxonomy: &Value,
        ids: TermLookupIds,
    ) -> Result<Vec<Value>, WpError> {
        let mut url = taxonomy_url(me, index, taxonomy)?;
        if ids.is_empty() {
            return Ok(Vec::new());
        }
        let ids = ids.0;
        url.query_pairs_mut()
            .append_pair("include", &csv(ids.clone()).expect("nonempty term IDs"))
            .append_pair("per_page", &ids.len().to_string())
            .append_pair("_fields", "id,name");
        let document = read_document(self.wp_get(&url)?)?;
        let items = document.as_array().ok_or_else(|| {
            WpError::new(
                "invalid_response",
                "WordPress did not return a term list.",
                None,
            )
        })?;
        Ok(items
            .iter()
            .filter_map(|item| {
                let id = positive_id(item)?;
                ids.binary_search(&id).ok()?;
                Some(serde_json::json!({ "id": id, "name": item["name"].as_str()? }))
            })
            .collect())
    }

    pub fn wp_statuses(&self, me: &Url) -> Result<Value, WpError> {
        let mut address = endpoint(me, "statuses");
        address.query_pairs_mut().append_pair("context", "edit");
        read_document(self.wp_get(&address)?)
    }

    pub fn wp_terms_list(
        &self,
        me: &Url,
        index: &Url,
        taxonomy: &Value,
        page: u32,
        per_page: u32,
        query: TermQuery,
    ) -> Result<WpPage, WpError> {
        self.collection(
            taxonomy_url(me, index, taxonomy)?,
            page,
            per_page,
            [
                (
                    "_fields",
                    Some(
                        query
                            .fields
                            .unwrap_or_else(|| "id,name,parent,count".into()),
                    ),
                ),
                ("search", query.search),
                ("orderby", query.orderby),
                ("order", query.order),
                ("parent", query.parent.map(|v| v.to_string())),
                ("hide_empty", query.hide_empty.map(|v| v.to_string())),
            ],
        )
    }

    pub fn wp_media_get(&self, me: &Url, id: u64, edit: bool) -> Result<Value, WpError> {
        let mut address = endpoint(me, &format!("media/{id}"));
        if edit {
            address.query_pairs_mut().append_pair("context", "edit");
        }
        let item = read_document(self.wp_get(&address)?)?;
        if id == 0 || positive_id(&item) != Some(id) {
            return Err(WpError::new(
                "invalid_response",
                "WordPress did not return the requested attachment.",
                None,
            ));
        }
        Ok(item)
    }

    pub fn wp_media_upload(
        &self,
        me: &Url,
        name: &str,
        mime: &str,
        size: u64,
        file: impl Read,
    ) -> Upload {
        use ring::rand::{SecureRandom, SystemRandom};
        let mut nonce = [0; 16];
        if SystemRandom::new().fill(&mut nonce).is_err() {
            return Upload::Failed {
                error: WpError::new("local_upload", "Could not prepare the upload.", None),
            };
        }
        let boundary = format!("axismundi-{}", u128::from_be_bytes(nonce));
        // Multipart headers must not be folded or extended by a picked file name.
        let name = name.replace(|ch: char| ch.is_control() || matches!(ch, '\\' | '"'), "_");
        let mime = if mime.bytes().any(|byte| byte.is_ascii_control()) {
            "application/octet-stream"
        } else {
            mime
        };
        let prefix = format!(
            "--{boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"{name}\"\r\nContent-Type: {mime}\r\n\r\n"
        );
        let suffix = format!("\r\n--{boundary}--\r\n");
        let Some(length) = size.checked_add((prefix.len() + suffix.len()) as u64) else {
            return Upload::Failed {
                error: WpError::new("local_upload", "Could not prepare the upload.", None),
            };
        };
        let mut body = prefix
            .as_bytes()
            .chain(file.take(size))
            .chain(suffix.as_bytes());
        let address = endpoint(me, "media");
        let Ok(mut response) = self
            .agent
            .post(address.as_str())
            .config()
            .timeout_global(None)
            .timeout_connect(Some(std::time::Duration::from_secs(15)))
            .timeout_send_body(Some(std::time::Duration::from_secs(300)))
            .timeout_recv_response(Some(std::time::Duration::from_secs(180)))
            .build()
            .header("Authorization", self.authorization())
            .header("Accept", "application/json")
            .header(
                "Content-Type",
                format!("multipart/form-data; boundary={boundary}"),
            )
            .header("Content-Length", length.to_string())
            .send(ureq::SendBody::from_reader(&mut body))
        else {
            return Upload::Unknown {
                status: None,
                attachment_id: None,
            };
        };
        let status = response.status();
        let hint = header_number(&response, "x-wp-upload-attachment-id").filter(|id| *id > 0);
        let document = json_body(&mut response);
        let id = if status.is_success() {
            document.as_ref().and_then(positive_id).or(hint)
        } else {
            hint
        };
        if let Some(attachment_id) = id {
            return match self.wp_media_get(me, attachment_id, true) {
                Ok(item) => Upload::Ready {
                    item,
                    recovered: !status.is_success(),
                },
                Err(error) => Upload::Unconfirmed {
                    attachment_id,
                    error,
                },
            };
        }
        if status.is_client_error() {
            return Upload::Failed {
                error: response_error(status.as_u16(), document.as_ref()),
            };
        }
        Upload::Unknown {
            status: Some(status.as_u16()),
            attachment_id: None,
        }
    }
}

fn csv<T: ToString>(values: Vec<T>) -> Option<String> {
    (!values.is_empty()).then(|| {
        values
            .iter()
            .map(ToString::to_string)
            .collect::<Vec<_>>()
            .join(",")
    })
}
