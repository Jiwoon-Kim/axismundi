mod compose_files;
mod contacts;
mod connection;
mod files;
mod files_preview;
mod mail;
mod mail_push;
mod radio;
mod saved;
mod mastodon;
mod misskey;
mod stalwart;
mod todo;
mod wordpress;
use tauri::Manager;

/// The application's wiring, kept apart from `run` so a test can build the same
/// thing against a mock runtime. A test that registered its own handler would
/// only prove the command compiles; this proves the command this app actually
/// exposes is reachable.
pub fn configure<R: tauri::Runtime>(builder: tauri::Builder<R>) -> tauri::Builder<R> {
    builder
        .plugin(tauri_plugin_opener::init())
        .manage(connection::Connection::default())
        .manage(radio::Radio::default())
        // A reload never runs the page's own cleanup, so a radio session left by the previous page would keep its
        // APRS-IS connection open with nobody listening. A new document in the main webview starts with none.
        // Router navigation (pushState) loads no document, so moving between routes does not reach this hook.
        .on_page_load(|webview, payload| {
            if webview.label() == "main" && payload.event() == tauri::webview::PageLoadEvent::Started {
                use tauri::Manager;
                webview.state::<radio::Radio>().stop_all();
            }
        })
        .manage(mail::OpenedAttachments::default())
        .manage(compose_files::ComposeFiles::default())
        .manage(files_preview::Previews::default())
        .register_uri_scheme_protocol(files_preview::SCHEME, files_preview::serve)
        // A native file drop is the other trusted source of attachment files: register them here
        // and hand the webview handles, never paths.
        .on_window_event(|window, event| {
            use tauri::Emitter;
            if let tauri::WindowEvent::DragDrop(drag) = event {
                // Where the OS drag is, in CSS pixels, so a screen can aim it at what is under the
                // pointer. Sent before the files, which arrive in the same order.
                let scale = window.scale_factor().unwrap_or(1.0);
                let at = |kind: &str, position: &tauri::PhysicalPosition<f64>| {
                    serde_json::json!({"kind": kind, "x": position.x / scale, "y": position.y / scale})
                };
                match drag {
                    tauri::DragDropEvent::Over { position } => {
                        let _ = window.emit("native-drag", at("over", position));
                    }
                    tauri::DragDropEvent::Leave => {
                        let _ = window.emit("native-drag", serde_json::json!({"kind": "leave"}));
                    }
                    tauri::DragDropEvent::Drop { paths, position } => {
                        let _ = window.emit("native-drag", at("drop", position));
                        let views = window.state::<compose_files::ComposeFiles>().register(paths.clone());
                        if !views.is_empty() {
                            let _ = window.emit("compose-files-dropped", views);
                        }
                    }
                    _ => {}
                }
            }
        })
        .invoke_handler(tauri::generate_handler![
            radio::radio_regions, radio::radio_start, radio::radio_stop, radio::radio_set_filter,
            files::files_list,
            files::files_get,
            files::files_mutate,
            files::files_copy,
            files::files_upload,
            files::files_save_uploaded,
            files::files_download,
            files::files_quotas,
            files::files_changes,
            files::files_subfolders,
            files::files_usage,
            files::files_owners,
            files::files_people,
            files::files_principals,
            files_preview::files_preview,
            wordpress::wp_me,
            wordpress::wp_rest_namespace,
            wordpress::wp_types,
            wordpress::wp_featured_media,
            wordpress::wp_post_authors,
            wordpress::wp_posts_list,
            wordpress::wp_users_list,
            wordpress::wp_user_get,
            wordpress::ax_actors_list,
            wordpress::ax_activities_list,
            wordpress::ax_local_objects_list,
            wordpress::ax_local_object_get,
            wordpress::ax_remote_objects_list,
            wordpress::ax_remote_object_get,
            wordpress::ax_activity_get,
            wordpress::ax_collections_list,
            wordpress::ax_actor_get,
            wordpress::ax_actor_import,
            wordpress::wp_users_role_totals,
            wordpress::wp_comments_list,
            wordpress::wp_comments_totals,
            wordpress::wp_comment_get,
            wordpress::wp_posts_embeds,
            wordpress::wp_post_get,
            wordpress::wp_taxonomies,
            wordpress::wp_terms_list,
            wordpress::wp_terms_lookup,
            wordpress::wp_statuses,
            wordpress::wp_media_list,
            wordpress::wp_media_get,
            wordpress::wp_media_upload,
            contacts::contacts_books,
            todo::todo_snapshot,
            todo::todo_change,
            mastodon::mastodon_sign_in,
            misskey::misskey_sign_in,
            misskey::misskey_access_catalogue,
            misskey::misskey_documents,
            misskey::misskey_routes,
            misskey::misskey_api_document,
            misskey::misskey_home,
            misskey::misskey_note,
            misskey::misskey_conversation,
            misskey::misskey_children,
            misskey::misskey_renotes,
            misskey::misskey_emojis,
            misskey::misskey_react,
            misskey::misskey_unreact,
            mastodon::mastodon_sign_in_cancel,
            mastodon::mastodon_routes,
            mastodon::mastodon_documents,
            mastodon::mastodon_admin_accounts,
            mastodon::mastodon_admin_account,
            mastodon::mastodon_admin_reports,
            mastodon::mastodon_admin_report,
            mastodon::mastodon_home,
            mastodon::mastodon_notifications,
            mastodon::mastodon_notifications_unread,
            mastodon::mastodon_notifications_mark_read,
            mastodon::mastodon_notification_policy,
            mastodon::mastodon_account_follows,
            mastodon::mastodon_relationships,
            mastodon::mastodon_follow,
            mastodon::mastodon_saved,
            mastodon::mastodon_hashtag,
            mastodon::mastodon_tag,
            mastodon::mastodon_tag_follow,
            mastodon::mastodon_followed_tags,
            mastodon::mastodon_unfollow,
            mastodon::mastodon_favourite,
            mastodon::mastodon_reblog,
            mastodon::mastodon_compose_setup,
            mastodon::mastodon_custom_emojis,
            mastodon::mastodon_post_status,
            mastodon::mastodon_notification_requests_merged,
            mastodon::mastodon_set_notification_policy,
            mastodon::mastodon_notification_requests,
            mastodon::mastodon_notification_request,
            mastodon::mastodon_decide_notification_requests,
            mastodon::mastodon_request_notifications,
            mastodon::mastodon_thread,
            mastodon::mastodon_reading,
            mastodon::mastodon_account,
            mastodon::mastodon_account_statuses,
            stalwart::stalwart_overview,
            stalwart::stalwart_page,
            contacts::contacts_card,
            contacts::contacts_sync,
            contacts::contacts_query,
            contacts::contacts_create,
            contacts::contacts_update,
            connection::discover_server,
            connection::connect_server,
            connection::jmap_session_refresh,
            connection::disconnect_server,
            connection::disconnect_all,
            connection::saved_connections,
            connection::restore_connection,
            connection::forget_connection,
            connection::actor_document,
            connection::proxy_document,
            connection::collection_resource,
            // Developer samples: not compiled into release builds.
            #[cfg(debug_assertions)]
            connection::local_collection_fixture,
            #[cfg(debug_assertions)]
            connection::local_object_cards_fixture,
            connection::list_ap_drafts,
            connection::save_ap_draft,
            connection::read_ap_draft,
            connection::read_ap_image,
            connection::outbox_page,
            connection::ap_collection_page,
            connection::ap_draft_terms,
            connection::ap_localize,
            connection::ap_resolve_identities,
            connection::ap_like_state,
            connection::ap_like,
            connection::ap_resolve_objects,
            connection::preview_ap_draft,
            connection::ap_draft_submission,
            connection::submit_ap_draft,
            connection::object_by_id,
            mail::mail_sync,
            mail::mail_more,
            mail::mail_search,
            mail::mail_view,
            mail::mail_read,
            mail::mail_part_bytes,
            mail::mail_attachment_export,
            mail::mail_identities,
            mail::mail_compose_source,
            mail::mail_compose_save,
            mail::mail_compose_discard,
            compose_files::mail_attachment_pick,
            compose_files::mail_attachment_upload,
            compose_files::mail_attachment_release,
            compose_files::mail_attachment_limit,
            mail::mail_thread,
            mail::mail_set_keywords,
            mail::mail_move,
            mail::mail_write_mailbox,
            mail::mail_check,
            mail_push::mail_watch,
        ])
}

/// A debug build never uses the released app's identifier: the identifier names the data folders (app data,
/// WebView2) and, through `saved::use_identifier`, the credential service. So `tauri dev` and a Store install
/// can run side by side on one Windows account without sharing files or secrets. A build that already has its
/// own identifier (the development installer) is left alone.
#[cfg(any(debug_assertions, test))]
fn separate_from_release(config: &mut tauri::Config) {
    if config.identifier != saved::RELEASE_IDENTIFIER { return; }
    config.identifier = format!("{}.development", saved::RELEASE_IDENTIFIER);
    for window in &mut config.app.windows {
        window.title = format!("{} - Development", window.title);
    }
}

#[cfg(target_os = "android")]
#[jni::jni_mangle("org.axismundi.client.MainActivity")]
pub fn initTlsVerifier<'local>(
    mut env: jni::EnvUnowned<'local>,
    _activity: jni::objects::JObject<'local>,
    context: jni::objects::JObject<'local>,
) {
    env.with_env(|env| rustls_platform_verifier::android::init_with_env(env, context))
        .resolve::<jni::errors::ThrowRuntimeExAndDefault>();
}

#[cfg_attr(mobile, tauri::mobile_entry_point)]
pub fn run() {
    let mut context = tauri::generate_context!();
    #[cfg(debug_assertions)]
    separate_from_release(context.config_mut());
    saved::use_identifier(&context.config().identifier);
    configure(tauri::Builder::default())
        .build(context)
        .expect("error while building tauri application")
        .run(|app, event| {
            if matches!(event, tauri::RunEvent::Exit) {
                let _ = app.state::<connection::Connection>().watch_mail(app.clone(), None);
            }
        });
}

#[cfg(test)]
mod tests {
    use tauri::test::{mock_context, noop_assets};

    #[test]
    fn a_debug_build_moves_off_the_released_identifier_only() {
        let mut config: tauri::Config = serde_json::from_str(include_str!("../tauri.conf.json")).unwrap();
        assert_eq!(config.identifier, crate::saved::RELEASE_IDENTIFIER, "tauri.conf.json is the release identity");
        super::separate_from_release(&mut config);
        assert_eq!(config.identifier, "org.axismundi.client.development");
        assert_eq!(config.app.windows[0].title, "Axismundi Client - Development");

        let mut installer: tauri::Config =
            serde_json::from_str(include_str!("../../../build/windows/tauri.development.conf.json")).unwrap();
        let before = installer.identifier.clone();
        super::separate_from_release(&mut installer);
        assert_eq!(installer.identifier, before);
    }

    /// A request reaches the real Rust command without opening a network socket.
    #[test]
    fn the_registered_command_answers_an_ipc_request() {
        let app = super::configure(tauri::test::mock_builder())
            .build(mock_context(noop_assets()))
            .expect("the app builds against the mock runtime");
        let webview = tauri::WebviewWindowBuilder::new(&app, "main", Default::default())
            .build()
            .expect("the mock webview builds");

        let response = tauri::test::get_ipc_response(
            &webview,
            tauri::webview::InvokeRequest {
                cmd: "discover_server".into(),
                callback: tauri::ipc::CallbackFn(0),
                error: tauri::ipc::CallbackFn(1),
                url: "http://tauri.localhost".parse().unwrap(),
                body: serde_json::json!({ "input": "ftp://example.test/" }).into(),
                headers: Default::default(),
                invoke_key: tauri::test::INVOKE_KEY.to_string(),
            },
        );

        assert_eq!(
            response.unwrap_err(),
            "discovery requires HTTP(S) URLs without embedded credentials or fragments"
        );
    }

    /// A command the app does not register must not answer, or the test above
    /// would pass against any handler at all.
    #[test]
    fn an_unregistered_command_is_refused() {
        let app = super::configure(tauri::test::mock_builder())
            .build(mock_context(noop_assets()))
            .expect("the app builds against the mock runtime");
        let webview = tauri::WebviewWindowBuilder::new(&app, "main", Default::default())
            .build()
            .expect("the mock webview builds");

        let response = tauri::test::get_ipc_response(
            &webview,
            tauri::webview::InvokeRequest {
                cmd: "not_a_command".into(),
                callback: tauri::ipc::CallbackFn(0),
                error: tauri::ipc::CallbackFn(1),
                url: "http://tauri.localhost".parse().unwrap(),
                body: serde_json::json!({}).into(),
                headers: Default::default(),
                invoke_key: tauri::test::INVOKE_KEY.to_string(),
            },
        );

        assert!(response.is_err());
    }
}
