<?php
/**
 * Plugin Name:       Axismundi Object Projections
 * Plugin URI:        https://github.com/Jiwoon-Kim/axismundi/tree/main/products/wordpress/plugins/axismundi-object-projections
 * Description:       Projects WordPress objects, Actors, and collections into ActivityStreams JSON-LD through a transformer registry and a single renderer. Requires Axismundi Actors. It owns representation and public read routes, not Activity state, Inbox writes, signatures, or delivery.
 * Version:           0.3.2-dev.1
 * Requires at least: 6.7
 * Requires PHP:      8.1
 * Requires Plugins:  axismundi-actors
 * Author:            KIM JIWOON
 * Author URI:        https://designbusan.ai.kr
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       axismundi-object-projections
 *
 * @package AxismundiObjectProjections
 *
 * Local object projection plus the URI-keyed remote observation repository are
 * implemented. Public representation routes include collections and noindex cached Object
 * views, but there is deliberately no Activity store, Inbox write handling, signature
 * handling, or delivery.
 *
 * Outbound requests are reads and there are two kinds: one an administrator asks for, from
 * Tools > Remote Objects, and one an inbound public Announce triggers for the single URI it
 * names. Neither fans out, and neither downloads media. readme.txt says so publicly.
 */

defined( 'ABSPATH' ) || exit;

const AXISMUNDI_OP_VERSION = '0.3.2-dev.1';

const AXISMUNDI_OP_RUNTIME_BOOT_PRIORITY = -90;
const AXISMUNDI_OP_ACTORS_MINIMUM = '0.3.1';
const AXISMUNDI_OP_ACTIVITIES_REGISTRY_MINIMUM = '0.3.0';

/** Only the registered collection projection requires the newer ledger. */
function axismundi_op_activities_registry_compatible() : bool {
	return defined( 'AXISMUNDI_ACTIVITIES_VERSION' )
		&& version_compare( AXISMUNDI_ACTIVITIES_VERSION, AXISMUNDI_OP_ACTIVITIES_REGISTRY_MINIMUM, '>=' )
		&& class_exists( 'Axismundi_Act_Collections' );
}

add_action( 'admin_notices', static function () : void {
	if ( ! current_user_can( 'activate_plugins' ) || ! function_exists( 'axismundi_op_transform_object' )
		|| ! defined( 'AXISMUNDI_ACTIVITIES_VERSION' ) || axismundi_op_activities_registry_compatible() ) { return; }
	printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( sprintf(
		/* translators: 1: plugin version, 2: required Activities version. */
		__( 'Axismundi Object Projections %1$s: registered collection features require Axismundi Activities %2$s or newer.', 'axismundi-object-projections' ),
		AXISMUNDI_OP_VERSION, AXISMUNDI_OP_ACTIVITIES_REGISTRY_MINIMUM
	) ) );
} );

/** Start after all version constants are loaded, but before ordinary plugin hooks. */
function axismundi_op_load_runtime() : void {
	static $started = false;
	if ( $started ) { return; }
	$started = true;
	$missing = array();
	if ( ! defined( 'AXISMUNDI_ACTORS_VERSION' ) || version_compare( AXISMUNDI_ACTORS_VERSION, AXISMUNDI_OP_ACTORS_MINIMUM, '<' ) || ! function_exists( 'axismundi_actors_get_by_uri' ) ) {
		$missing[] = 'Axismundi Actors ' . AXISMUNDI_OP_ACTORS_MINIMUM;
	}
	if ( $missing ) {
		add_action( 'admin_notices', static function () use ( $missing ) : void {
			if ( ! current_user_can( 'activate_plugins' ) ) { return; }
			printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( sprintf(
				/* translators: 1: plugin version, 2: required plugin names and minimum versions. */
				__( 'Axismundi Object Projections %1$s is paused. Requires %2$s or newer.', 'axismundi-object-projections' ),
				AXISMUNDI_OP_VERSION, implode( ', ', $missing )
			) ) );
		} );
		return;
	}
	require_once __DIR__ . '/includes/hashtags.php';
	require_once __DIR__ . '/includes/tag-references.php';
	require_once __DIR__ . '/includes/term-members.php';
	require_once __DIR__ . '/includes/object-relations.php';
	require_once __DIR__ . '/includes/object-registry.php';
	require_once __DIR__ . '/includes/remote-objects.php';
	require_once __DIR__ . '/includes/mentions.php';
	require_once __DIR__ . '/includes/thread-edges.php';
	require_once __DIR__ . '/includes/quote-context.php';
	require_once __DIR__ . '/includes/list-preview.php';
	require_once __DIR__ . '/includes/reply-context.php';
	require_once __DIR__ . '/includes/replies-collection.php';
	require_once __DIR__ . '/includes/replies-block.php';
	require_once __DIR__ . '/includes/leases.php';
	require_once __DIR__ . '/includes/remote-fetch.php';
	require_once __DIR__ . '/includes/inbox-observations.php';
	require_once __DIR__ . '/includes/reply-parent-acquisition.php';
	require_once __DIR__ . '/includes/remote-collections.php';
	require_once __DIR__ . '/includes/registry.php';
	require_once __DIR__ . '/includes/collection-registry.php';
	require_once __DIR__ . '/includes/sanitize.php';
	require_once __DIR__ . '/includes/vocabulary-context-registry.php';
	require_once __DIR__ . '/includes/vocabulary-declarations.php';
	require_once __DIR__ . '/includes/renderer.php';
	require_once __DIR__ . '/includes/object-view-model.php';
	require_once __DIR__ . '/includes/object-assembly.php';
	require_once __DIR__ . '/includes/object-read-api.php';
	require_once __DIR__ . '/includes/application-object-read.php';
	require_once __DIR__ . '/includes/objects-cms.php';
	require_once __DIR__ . '/includes/integrations/article-list.php';
	require_once __DIR__ . '/includes/object-blocks.php';
	require_once __DIR__ . '/includes/object-view-route.php';
	require_once __DIR__ . '/includes/hashtag-archive.php';
	require_once __DIR__ . '/includes/question-view.php';
	require_once __DIR__ . '/includes/post-settings.php';
	require_once __DIR__ . '/includes/post-attribution.php';
	require_once __DIR__ . '/includes/post-article.php';
	require_once __DIR__ . '/includes/quote-authorizations.php';
	require_once __DIR__ . '/includes/lifecycle.php';
	require_once __DIR__ . '/includes/activitypub-routes.php';
	require_once __DIR__ . '/includes/versionless-resources.php';
	require_once __DIR__ . '/includes/integrations/actors.php';
	require_once __DIR__ . '/includes/integrations/inbox.php';
	require_once __DIR__ . '/includes/integrations/featured.php';
	require_once __DIR__ . '/includes/integrations/moderators.php';
	require_once __DIR__ . '/includes/integrations/liked.php';
	require_once __DIR__ . '/includes/integrations/retired-media-folders.php';
	require_once __DIR__ . '/includes/integrations/reactions.php';
	require_once __DIR__ . '/includes/post-collection-bindings.php';
	require_once __DIR__ . '/includes/integrations/activities.php';
	require_once __DIR__ . '/includes/router.php';
	require_once __DIR__ . '/includes/activity-read-route.php';
	require_once __DIR__ . '/includes/local-media.php';
	require_once __DIR__ . '/includes/local-objects.php';
	require_once __DIR__ . '/includes/activitystreams-api.php';
	require_once __DIR__ . '/includes/proxy.php';
	if ( is_admin() ) {
		require_once __DIR__ . '/includes/admin.php';
		require_once __DIR__ . '/includes/admin-publishing-filters.php';
	}
}
add_action( 'plugins_loaded', 'axismundi_op_load_runtime', AXISMUNDI_OP_RUNTIME_BOOT_PRIORITY );
// Plugin activation loads an entry point after plugins_loaded.
if ( did_action( 'plugins_loaded' ) && ! doing_action( 'plugins_loaded' ) ) { axismundi_op_load_runtime(); }

/** Install the remote-object observation and lease schema. */
function axismundi_op_activate() : void {
	if ( ! function_exists( 'axismundi_op_install' ) ) { return; }
	axismundi_op_install();
	axismundi_op_register_hashtag_taxonomy();
	flush_rewrite_rules( false );
	if ( ! wp_next_scheduled( 'axismundi_op_remote_objects_daily' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'axismundi_op_remote_objects_daily' );
	}
}
register_activation_hook( __FILE__, 'axismundi_op_activate' );

/** Ensure upgrades from pre-cache releases receive the maintenance event. */
function axismundi_op_ensure_maintenance_schedule() : void {
	if ( ! function_exists( 'axismundi_op_install' ) ) { return; }
	if ( ! wp_next_scheduled( 'axismundi_op_remote_objects_daily' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'axismundi_op_remote_objects_daily' );
	}
}
add_action( 'admin_init', 'axismundi_op_ensure_maintenance_schedule' );

/** Remove only this plugin's scheduled maintenance event. */
function axismundi_op_deactivate() : void {
	wp_clear_scheduled_hook( 'axismundi_op_remote_objects_daily' );
	wp_clear_scheduled_hook( 'axismundi_op_discover_remote_actor' );
	wp_clear_scheduled_hook( 'axismundi_op_fetch_announced_object' );
	wp_clear_scheduled_hook( 'axismundi_op_fetch_reply_parent' );
}
register_deactivation_hook( __FILE__, 'axismundi_op_deactivate' );
