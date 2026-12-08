use axismundi_client_core::wordpress::{
    ActivityDetail, ActivityPage, ActivityQuery, CollectionPage, CollectionQuery,
    ActorDetail, ActorImport, ActorPage, ActorQuery, LocalObjectQuery, ObjectDetail, ObjectPage, RemoteObjectQuery,
    CommentQuery, CommentStatusTotal, CommentTotalQuery, MediaPage, MediaQuery, NamespaceIndex, PostEmbedIds, PostEmbeds, PostQuery,
    TermLookupIds, TermQuery, Upload, UserQuery, UserRoleTotal, WpError, WpPage, WpType, check_post_type,
};
use serde::Serialize;
use serde_json::Value;
use std::sync::Arc;
use tauri::State;

use crate::{compose_files::ComposeFiles, connection::Connection};

static UPLOADS: tokio::sync::Semaphore = tokio::sync::Semaphore::const_new(4);

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub(crate) struct Me {
    user: Option<Value>,
    upload_files: Option<bool>,
    edit_posts: Option<bool>,
    publish_posts: Option<bool>,
    error: Option<WpError>,
}

impl Me {
    fn from_result(result: Result<Value, WpError>) -> Self {
        match result {
            Ok(user) => Self {
                // Missing allcaps entries do not rule out runtime grants or multisite privileges.
                upload_files: user["capabilities"]["upload_files"].as_bool(),
                edit_posts: user["capabilities"]["edit_posts"].as_bool(),
                publish_posts: user["capabilities"]["publish_posts"].as_bool(),
                user: Some(user),
                error: None,
            },
            Err(error) => Self {
                user: None,
                upload_files: None,
                edit_posts: None,
                publish_posts: None,
                error: Some(error),
            },
        }
    }
}

fn local_error(message: impl Into<String>) -> WpError {
    WpError {
        code: "local_request".into(),
        message: message.into(),
        status: None,
        wp_status: None,
    }
}

async fn run<T: Send + 'static>(
    state: &Connection,
    connection_id: u32,
    request: impl FnOnce(&crate::connection::Active, &url::Url) -> Result<T, WpError> + Send + 'static,
) -> Result<T, WpError> {
    let active = state.current(connection_id).map_err(local_error)?;
    let result = tauri::async_runtime::spawn_blocking(move || {
        let me = active
            .wordpress_me
            .as_ref()
            .ok_or_else(|| local_error("WordPress is not available on this connection."))?;
        request(&active, me)
    })
    .await
    .map_err(|_| local_error("The WordPress request did not complete."))?;
    state.current(connection_id).map_err(local_error)?;
    result
}

#[tauri::command]
pub(crate) async fn wp_rest_namespace(
    state: State<'_, Connection>,
    connection_id: u32,
    namespace: String,
) -> Result<NamespaceIndex, WpError> {
    run(&state, connection_id, move |active, me| {
        let index = active
            .wordpress_namespace_index(&namespace)
            .map_err(local_error)?;
        active.client.wp_rest_namespace(me, index, &namespace)
    })
    .await
}

#[tauri::command]
pub(crate) async fn wp_me(state: State<'_, Connection>, connection_id: u32) -> Result<Me, WpError> {
    run(&state, connection_id, |active, me| {
        Ok(Me::from_result(active.client.wp_me(me)))
    })
    .await
}

#[tauri::command]
pub(crate) async fn wp_users_list(
    state: State<'_, Connection>,
    connection_id: u32,
    page: u32,
    per_page: u32,
    query: Option<UserQuery>,
    fresh: Option<bool>,
) -> Result<WpPage, WpError> {
    run(&state, connection_id, move |active, me| {
        active.client.wp_users_list(me, page, per_page, query.unwrap_or_default(), fresh.unwrap_or(false))
    })
    .await
}

#[tauri::command]
pub(crate) async fn wp_user_get(
    state: State<'_, Connection>,
    connection_id: u32,
    id: u64,
) -> Result<Value, WpError> {
    run(&state, connection_id, move |active, me| active.client.wp_user_get(me, id)).await
}

#[tauri::command]
pub(crate) async fn ax_local_objects_list(
    state: State<'_, Connection>, connection_id: u32, page: u32, per_page: u32,
    query: Option<LocalObjectQuery>, fresh: Option<bool>,
) -> Result<ObjectPage, WpError> {
    // The read-only list always requests fresh view data.
    let _ = fresh;
    run(&state, connection_id, move |active, me| {
        let index = active.wordpress_namespace_index("axismundi/activitypub").map_err(local_error)?;
        active.client.ax_local_objects_list(me, index, page, per_page, query.unwrap_or_default())
    }).await
}

#[tauri::command]
pub(crate) async fn ax_local_object_get(
    state: State<'_, Connection>, connection_id: u32, uuid: String,
) -> Result<ObjectDetail, WpError> {
    run(&state, connection_id, move |active, me| {
        let index = active.wordpress_namespace_index("axismundi/activitypub").map_err(local_error)?;
        active.client.ax_local_object_get(me, index, &uuid)
    }).await
}

#[tauri::command]
pub(crate) async fn ax_remote_objects_list(
    state: State<'_, Connection>, connection_id: u32, page: u32, per_page: u32,
    query: Option<RemoteObjectQuery>, fresh: Option<bool>,
) -> Result<ObjectPage, WpError> {
    // The admin-only remote list has no fallback or cached permission decision.
    let _ = fresh;
    run(&state, connection_id, move |active, me| {
        let index = active.wordpress_namespace_index("axismundi/activitypub/v1").map_err(local_error)?;
        active.client.ax_remote_objects_list(me, index, page, per_page, query.unwrap_or_default())
    }).await
}

#[tauri::command]
pub(crate) async fn ax_remote_object_get(
    state: State<'_, Connection>, connection_id: u32, uuid: String,
) -> Result<ObjectDetail, WpError> {
    run(&state, connection_id, move |active, me| {
        let index = active.wordpress_namespace_index("axismundi/activitypub/v1").map_err(local_error)?;
        active.client.ax_remote_object_get(me, index, &uuid)
    }).await
}

#[tauri::command]
pub(crate) async fn ax_activities_list(
    state: State<'_, Connection>, connection_id: u32, page: u32, per_page: u32,
    query: Option<ActivityQuery>, fresh: Option<bool>,
) -> Result<ActivityPage, WpError> {
    run(&state, connection_id, move |active, me| {
        let index = active.wordpress_namespace_index("axismundi/activitypub").map_err(local_error)?;
        active.client.ax_activities_list(me, index, page, per_page, query.unwrap_or_default(), fresh.unwrap_or(false))
    }).await
}

#[tauri::command]
pub(crate) async fn ax_collections_list(
    state: State<'_, Connection>, connection_id: u32, page: u32, per_page: u32,
    query: Option<CollectionQuery>,
) -> Result<CollectionPage, WpError> {
    run(&state, connection_id, move |active, me| {
        let index = active.wordpress_namespace_index("axismundi/activitypub").map_err(local_error)?;
        active.client.ax_collections_list(me, index, page, per_page, query.unwrap_or_default())
    }).await
}

#[tauri::command]
pub(crate) async fn ax_activity_get(
    state: State<'_, Connection>, connection_id: u32, uuid: String,
) -> Result<ActivityDetail, WpError> {
    run(&state, connection_id, move |active, me| {
        let index = active.wordpress_namespace_index("axismundi/activitypub").map_err(local_error)?;
        active.client.ax_activity_get(me, index, &uuid)
    }).await
}

#[tauri::command]
pub(crate) async fn ax_actors_list(
    state: State<'_, Connection>, connection_id: u32, page: u32, per_page: u32,
    query: Option<ActorQuery>, fresh: Option<bool>,
) -> Result<ActorPage, WpError> {
    run(&state, connection_id, move |active, me| {
        let index = active.wordpress_namespace_index("axismundi/activitypub").map_err(local_error)?;
        active.client.ax_actors_list(me, index, page, per_page, query.unwrap_or_default(), fresh.unwrap_or(false))
    }).await
}

#[tauri::command]
pub(crate) async fn ax_actor_get(
    state: State<'_, Connection>, connection_id: u32, uuid: String,
) -> Result<ActorDetail, WpError> {
    run(&state, connection_id, move |active, me| {
        let index = active.wordpress_namespace_index("axismundi/activitypub").map_err(local_error)?;
        active.client.ax_actor_get(me, index, &uuid)
    }).await
}

#[tauri::command]
pub(crate) async fn ax_actor_import(
    state: State<'_, Connection>, connection_id: u32, resource: String,
) -> Result<ActorImport, WpError> {
    run(&state, connection_id, move |active, me| {
        let index = active.wordpress_namespace_index("axismundi/activitypub").map_err(local_error)?;
        active.client.ax_actor_import(me, index, &resource)
    }).await
}

#[tauri::command]
pub(crate) async fn wp_users_role_totals(
    state: State<'_, Connection>,
    connection_id: u32,
    roles: Vec<String>,
) -> Result<Vec<UserRoleTotal>, WpError> {
    run(&state, connection_id, move |active, me| active.client.wp_users_role_totals(me, roles)).await
}

#[tauri::command]
pub(crate) async fn wp_comments_list(
    state: State<'_, Connection>,
    connection_id: u32,
    page: u32,
    per_page: u32,
    query: Option<CommentQuery>,
    fresh: Option<bool>,
) -> Result<WpPage, WpError> {
    run(&state, connection_id, move |active, me| {
        active.client.wp_comments_list(me, page, per_page, query.unwrap_or_default(), fresh.unwrap_or(false))
    }).await
}

#[tauri::command]
pub(crate) async fn wp_comments_totals(
    state: State<'_, Connection>,
    connection_id: u32,
    statuses: Vec<String>,
    query: Option<CommentTotalQuery>,
) -> Result<Vec<CommentStatusTotal>, WpError> {
    run(&state, connection_id, move |active, me| {
        active.client.wp_comments_totals(me, statuses, query.unwrap_or_default())
    }).await
}

#[tauri::command]
pub(crate) async fn wp_comment_get(
    state: State<'_, Connection>,
    connection_id: u32,
    id: u64,
) -> Result<Value, WpError> {
    run(&state, connection_id, move |active, me| active.client.wp_comment_get(me, id)).await
}

#[tauri::command]
pub(crate) async fn wp_media_list(
    state: State<'_, Connection>,
    connection_id: u32,
    page: u32,
    per_page: u32,
    query: Option<MediaQuery>,
) -> Result<MediaPage, WpError> {
    run(&state, connection_id, move |active, me| {
        active
            .client
            .wp_media_list(me, page, per_page, query.unwrap_or_default())
    })
    .await
}

#[tauri::command]
pub(crate) async fn wp_types(
    state: State<'_, Connection>,
    connection_id: u32,
) -> Result<Vec<WpType>, WpError> {
    run(&state, connection_id, |active, me| {
        Ok(types(active, me)?.as_ref().clone())
    })
    .await
}

fn types(active: &crate::connection::Active, me: &url::Url) -> Result<Arc<Vec<WpType>>, WpError> {
    let mut cache = active
        .wordpress_types
        .lock()
        .map_err(|_| local_error("WordPress post types are unavailable."))?;
    if let Some(types) = cache.as_ref() {
        return Ok(Arc::clone(types));
    }
    let types = Arc::new(active.client.wp_types(me)?);
    *cache = Some(Arc::clone(&types));
    Ok(types)
}

fn with_post_type<T>(
    active: &crate::connection::Active,
    me: &url::Url,
    slug: &str,
    request: impl FnOnce(&WpType, &url::Url) -> Result<T, WpError>,
) -> Result<T, WpError> {
    let types = types(active, me)?;
    let post_type = types
        .iter()
        .find(|entry| entry.slug == slug)
        .ok_or_else(|| WpError {
            code: "unadvertised_type".into(),
            ..local_error("This connection did not advertise that WordPress post type.")
        })?;
    let index = active
        .wordpress_type_index(me, &post_type.rest_namespace)
        .map_err(local_error)?;
    request(post_type, &index)
}

#[tauri::command]
pub(crate) async fn wp_featured_media(
    state: State<'_, Connection>,
    connection_id: u32,
    ids: Vec<u64>,
) -> Result<Vec<Value>, WpError> {
    run(&state, connection_id, move |active, me| {
        active.client.wp_featured_media(me, ids)
    })
    .await
}

#[tauri::command]
pub(crate) async fn wp_post_authors(
    state: State<'_, Connection>,
    connection_id: u32,
    ids: Vec<u64>,
) -> Result<Vec<Value>, WpError> {
    run(&state, connection_id, move |active, me| {
        active.client.wp_post_authors(me, ids)
    })
    .await
}

#[tauri::command]
pub(crate) async fn wp_posts_list(
    state: State<'_, Connection>,
    connection_id: u32,
    r#type: String,
    page: u32,
    per_page: u32,
    query: Option<PostQuery>,
) -> Result<WpPage, WpError> {
    check_post_type(&r#type)?;
    let mut query = query.unwrap_or_default();
    query.normalize_term_ids()?;
    run(&state, connection_id, move |active, me| {
        let discovered = if query.terms.is_empty() {
            None
        } else {
            let cached = active.wordpress_taxonomies.lock()
                .map_err(|_| local_error("WordPress taxonomies are unavailable."))?
                .get(&r#type).cloned();
            Some(cached.filter(|data| query.terms.keys().all(|slug| data.get(slug).is_some()))
                .ok_or_else(|| WpError {
                    code: "unsupported_taxonomy".into(),
                    ..local_error("This connection has not discovered the requested taxonomy for this post type.")
                })?)
        };
        with_post_type(active, me, &r#type, |post_type, index| {
            active.client.wp_posts_list(
                me,
                index,
                post_type,
                page,
                per_page,
                query,
                discovered.as_deref().unwrap_or(&Value::Null),
            )
        })
    })
    .await
}

#[tauri::command]
pub(crate) async fn wp_posts_embeds(
    state: State<'_, Connection>,
    connection_id: u32,
    r#type: String,
    ids: Vec<u64>,
    status: Option<Vec<String>>,
) -> Result<Vec<PostEmbeds>, WpError> {
    check_post_type(&r#type)?;
    let ids = PostEmbedIds::new(ids)?;
    run(&state, connection_id, move |active, me| {
        with_post_type(active, me, &r#type, |post_type, index| {
            active
                .client
                .wp_posts_embeds(me, index, post_type, ids, status.unwrap_or_default())
        })
    })
    .await
}

#[tauri::command]
pub(crate) async fn wp_post_get(
    state: State<'_, Connection>,
    connection_id: u32,
    r#type: String,
    id: u64,
) -> Result<Value, WpError> {
    check_post_type(&r#type)?;
    run(&state, connection_id, move |active, me| {
        with_post_type(active, me, &r#type, |post_type, index| {
            active.client.wp_post_get(me, index, post_type, id)
        })
    })
    .await
}

fn taxonomies(
    active: &crate::connection::Active,
    me: &url::Url,
    slug: &str,
) -> Result<Arc<Value>, WpError> {
    if check_post_type(slug).is_err() {
        return active.client.wp_taxonomies(me, slug).map(Arc::new);
    }
    let mut cache = active
        .wordpress_taxonomies
        .lock()
        .map_err(|_| local_error("WordPress taxonomies are unavailable."))?;
    if let Some(cached) = cache.get(slug) {
        return Ok(Arc::clone(cached));
    }
    let data = Arc::new(active.client.wp_taxonomies(me, slug)?);
    if data.is_object() || data.as_array().is_some_and(Vec::is_empty) {
        cache.insert(slug.into(), Arc::clone(&data));
    }
    Ok(data)
}

#[tauri::command]
pub(crate) async fn wp_taxonomies(
    state: State<'_, Connection>,
    connection_id: u32,
    r#type: Option<String>,
) -> Result<Value, WpError> {
    run(&state, connection_id, move |active, me| {
        Ok(taxonomies(active, me, r#type.as_deref().unwrap_or("post"))?
            .as_ref()
            .clone())
    })
    .await
}

#[tauri::command]
pub(crate) async fn wp_terms_lookup(
    state: State<'_, Connection>,
    connection_id: u32,
    r#type: String,
    taxonomy: String,
    ids: Vec<u64>,
) -> Result<Vec<Value>, WpError> {
    check_post_type(&r#type)?;
    let ids = TermLookupIds::new(ids)?;
    run(&state, connection_id, move |active, me| {
        if ids.is_empty() {
            return Ok(Vec::new());
        }
        let discovered = taxonomies(active, me, &r#type)?;
        let (entry, index) = term_route(active, me, &discovered, &taxonomy)?;
        active.client.wp_terms_lookup(me, &index, entry, ids)
    })
    .await
}

fn term_route<'a>(
    active: &crate::connection::Active,
    me: &url::Url,
    discovered: &'a Value,
    slug: &str,
) -> Result<(&'a Value, url::Url), WpError> {
    let entry = discovered
        .get(slug)
        .filter(|entry| entry["slug"].as_str() == Some(slug))
        .ok_or_else(|| WpError {
            code: "unknown_taxonomy".into(),
            ..local_error("WordPress did not advertise this taxonomy for the post type.")
        })?;
    let namespace = entry["rest_namespace"]
        .as_str()
        .ok_or_else(|| local_error("WordPress did not advertise a namespace for this taxonomy."))?;
    let index = active
        .wordpress_type_index(me, namespace)
        .map_err(local_error)?;
    Ok((entry, index))
}

#[tauri::command]
pub(crate) async fn wp_terms_list(
    state: State<'_, Connection>,
    connection_id: u32,
    r#type: String,
    taxonomy: String,
    page: u32,
    per_page: u32,
    query: Option<TermQuery>,
) -> Result<WpPage, WpError> {
    check_post_type(&r#type)?;
    run(&state, connection_id, move |active, me| {
        let discovered = active
            .wordpress_taxonomies
            .lock()
            .map_err(|_| local_error("WordPress taxonomies are unavailable."))?
            .get(&r#type)
            .cloned();
        let (entry, index) = term_route(
            active,
            me,
            discovered.as_deref().unwrap_or(&Value::Null),
            &taxonomy,
        )?;
        active
            .client
            .wp_terms_list(me, &index, entry, page, per_page, query.unwrap_or_default())
    })
    .await
}

#[tauri::command]
pub(crate) async fn wp_statuses(
    state: State<'_, Connection>,
    connection_id: u32,
) -> Result<Value, WpError> {
    run(&state, connection_id, move |active, me| {
        active.client.wp_statuses(me)
    })
    .await
}

#[tauri::command]
pub(crate) async fn wp_media_get(
    state: State<'_, Connection>,
    connection_id: u32,
    id: u64,
) -> Result<Value, WpError> {
    run(&state, connection_id, move |active, me| {
        active.client.wp_media_get(me, id, false)
    })
    .await
}

#[tauri::command]
pub(crate) async fn wp_media_upload(
    state: State<'_, Connection>,
    files: State<'_, ComposeFiles>,
    connection_id: u32,
    handle: String,
) -> Result<Upload, WpError> {
    let _permit = UPLOADS
        .acquire()
        .await
        .map_err(|_| local_error("Uploads are unavailable."))?;
    let (path, name, size, mime) = files.get(&handle).map_err(local_error)?;
    run(&state, connection_id, move |active, me| {
        let result = (|| {
            let file =
                std::fs::File::open(path).map_err(|_| local_error("Could not read the file."))?;
            if file
                .metadata()
                .map_err(|_| local_error("Could not read file information."))?
                .len()
                != size
            {
                return Err(local_error(
                    "The file changed after it was picked. Pick it again.",
                ));
            }
            Ok(active.client.wp_media_upload(me, &name, &mime, size, file))
        })();
        Ok(result.unwrap_or_else(|error| Upload::Failed { error }))
    })
    .await
}

#[cfg(test)]
mod tests {
    use super::*;
    use serde_json::json;

    #[test]
    fn media_fixture_matches_ipc() {
        let fixture: Value = serde_json::from_str(include_str!(
            "../../src/app/wordpress/media/media.fixture.json"
        ))
        .unwrap();
        let unavailable = WpError {
            code: "transport".into(),
            message: "Could not reach WordPress.".into(),
            status: None,
            wp_status: None,
        };
        for (key, permission) in [("allowed", true), ("denied", false)] {
            let user = json!({"id":7,"name":"Editor","capabilities":{"upload_files":permission}});
            assert_eq!(fixture["me"][key], json!(Me::from_result(Ok(user))));
        }
        assert_eq!(
            fixture["me"]["unknown"],
            json!(Me::from_result(Err(WpError {
                code: unavailable.code.clone(),
                message: unavailable.message.clone(),
                status: None,
                wp_status: None,
            })))
        );
        assert!(Me::from_result(Ok(json!({"id":7}))).upload_files.is_none());
        assert_eq!(
            fixture["list"],
            json!(MediaPage {
                items: vec![json!({"id":42})],
                total: 1,
                total_pages: 1,
                page: 1,
                per_page: 25
            })
        );
        assert_eq!(
            fixture["upload"],
            json!({
                "ready": Upload::Ready { item: json!({"id":42}), recovered: false },
                "failed": Upload::Failed { error: WpError {
                    code: "rest_cannot_create".into(), message: "Upload denied.".into(),
                    status: Some(403), wp_status: Some(403),
                }},
                "unknown": Upload::Unknown { status: Some(504), attachment_id: None },
                "unconfirmed": Upload::Unconfirmed { attachment_id: 42, error: unavailable },
            })
        );
        assert_eq!(
            fixture["recoveredUpload"],
            json!(Upload::Ready {
                item: json!({"id":42}),
                recovered: true
            })
        );
    }

    #[test]
    fn posts_fixture_matches_ipc() {
        let fixture: Value = serde_json::from_str(include_str!(
            "../../src/app/wordpress/posts/posts.fixture.json"
        ))
        .unwrap();
        assert_eq!(
            fixture["me"],
            json!(Me::from_result(Ok(fixture["me"]["user"].clone())))
        );
        for key in ["list", "terms"] {
            let page = WpPage {
                items: fixture[key]["items"].as_array().unwrap().clone(),
                total: 1,
                total_pages: 1,
                page: 1,
                per_page: 25,
            };
            assert_eq!(fixture[key], json!(page));
        }
    }
}
