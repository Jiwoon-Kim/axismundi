<?php
/**
 * Plugin Name:       Axismundi Actors
 * Plugin URI:        https://github.com/Jiwoon-Kim/axismundi/tree/main/products/wordpress/plugins/axismundi-actors
 * Description:       Identity registry and Actor-owned Person featured membership for Axismundi. Gives each local and cached remote actor one immutable identity URI and one human profile hub. Content bodies and Activity history remain with their owning plugins.
 * Version:           0.3.2-dev.1
 * Requires at least: 6.7
 * Requires PHP:      8.1
 * Author:            KIM JIWOON
 * Author URI:        https://designbusan.ai.kr
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       axismundi-actors
 *
 * @package AxismundiActors
 *
 * Implemented: the local repository, profile routing, the projection registry,
 * administration, profile media, multilingual presentation, and the remote side of
 * identity -- WebFinger and NodeInfo discovery, a cache of remote actors, and cached
 * copies of their avatars and headers.
 *
 * Not here: activity delivery. Nothing in this plugin sends anything to anybody; it
 * reads. A local system Application is provisioned separately from the retired
 * experimental site Actor; mail and instance transport roles are not wired yet.
 */

defined( 'ABSPATH' ) || exit;

const AXISMUNDI_ACTORS_VERSION = '0.3.2-dev.1';
const AXISMUNDI_ACTORS_FEATURED_OP_MINIMUM = '0.3.0';

function axismundi_actors_featured_op_compatible() : bool {
	return defined( 'AXISMUNDI_OP_VERSION' )
		&& version_compare( AXISMUNDI_OP_VERSION, AXISMUNDI_ACTORS_FEATURED_OP_MINIMUM, '>=' )
		&& function_exists( 'axismundi_op_read_object_jsonld' );
}

add_action( 'admin_notices', static function () : void {
	if ( ! current_user_can( 'activate_plugins' ) || ! defined( 'AXISMUNDI_OP_VERSION' ) || axismundi_actors_featured_op_compatible() ) { return; }
	printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( sprintf(
		/* translators: 1: plugin version, 2: required Object Projections version. */
		__( 'Axismundi Actors %1$s: Featured Object resolution requires Axismundi Object Projections %2$s or newer.', 'axismundi-actors' ),
		AXISMUNDI_ACTORS_VERSION, AXISMUNDI_ACTORS_FEATURED_OP_MINIMUM
	) ) );
} );

require_once __DIR__ . '/includes/activitystreams-uri.php';
require_once __DIR__ . '/includes/repository.php';
require_once __DIR__ . '/includes/vocabulary.php';
require_once __DIR__ . '/includes/transport-binding.php';
require_once __DIR__ . '/includes/signing-keys.php';
require_once __DIR__ . '/includes/deletion.php';
require_once __DIR__ . '/includes/managed-groups.php';
require_once __DIR__ . '/includes/principals.php';
require_once __DIR__ . '/includes/account-access.php';
require_once __DIR__ . '/includes/workspaces.php';
require_once __DIR__ . '/includes/identity-registry.php';
require_once __DIR__ . '/includes/texts.php';
require_once __DIR__ . '/includes/person-name.php';
require_once __DIR__ . '/includes/jscontact.php';
require_once __DIR__ . '/includes/profile-fields.php';
require_once __DIR__ . '/includes/follow-vocabulary.php';
require_once __DIR__ . '/includes/routing.php';
require_once __DIR__ . '/includes/acting-actor.php';
require_once __DIR__ . '/includes/account-operations.php';
require_once __DIR__ . '/includes/account-selection.php';
require_once __DIR__ . '/includes/integrations/wordpress/account-selection.php';
require_once __DIR__ . '/includes/local-endpoints.php';
require_once __DIR__ . '/includes/featured.php';
require_once __DIR__ . '/includes/group-inventory.php';
require_once __DIR__ . '/includes/moderators.php';
require_once __DIR__ . '/includes/community-migration.php';
require_once __DIR__ . '/includes/community-posts.php';
require_once __DIR__ . '/includes/system-actor.php';
require_once __DIR__ . '/includes/admin-navigation.php';
require_once __DIR__ . '/includes/admin-account-directory.php';
require_once __DIR__ . '/includes/storage-debug.php';
require_once __DIR__ . '/includes/webfinger.php';
require_once __DIR__ . '/includes/nodeinfo.php';
require_once __DIR__ . '/includes/remote-discovery.php';
require_once __DIR__ . '/includes/cms-directory.php';
require_once __DIR__ . '/includes/instances.php';
require_once __DIR__ . '/includes/asset-cache.php';
require_once __DIR__ . '/includes/follow-counts.php';
require_once __DIR__ . '/includes/projections.php';
require_once __DIR__ . '/includes/avatar.php';
require_once __DIR__ . '/includes/mention-search.php';
if ( is_admin() ) {
	require_once __DIR__ . '/includes/admin.php';
}

/**
 * Activation: install the schema, then seed (always the system Actor; the site-owner
 * Person only when the activating user is a valid admin). Idempotent.
 *
 * @return void
 */
function axismundi_actors_activate() : void {
	axismundi_actors_install();
	axismundi_actors_seed();
	axismundi_actors_register_rewrite_rules();
	flush_rewrite_rules( false );
}
register_activation_hook( __FILE__, 'axismundi_actors_activate' );

/** @return void */
function axismundi_actors_deactivate() : void {
	axismundi_actors_remove_rewrite_rules();
	wp_unschedule_hook( 'axismundi_actors_sync_featured' );
	wp_unschedule_hook( 'axismundi_actors_sync_moderators' );
	wp_clear_scheduled_hook( 'axismundi_actors_process_asset_batch' );
	wp_clear_scheduled_hook( 'axismundi_actors_asset_backfill_batch' );
	wp_clear_scheduled_hook( 'axismundi_actors_cache_remote_instance' );
	wp_clear_scheduled_hook( 'axismundi_actors_follow_counts_cron' );
	flush_rewrite_rules( false );
}
register_deactivation_hook( __FILE__, 'axismundi_actors_deactivate' );

/**
 * Run dbDelta when the stored schema version lags the code (upgrades without a
 * reactivation).
 *
 * @return void
 */
function axismundi_actors_maybe_upgrade() : void {
	if ( (string) get_option( 'ax_actors_db_version', '' ) !== AXISMUNDI_ACTORS_DB_VERSION ) {
		axismundi_actors_install();
	}
}
add_action( 'plugins_loaded', 'axismundi_actors_maybe_upgrade' );

// Phase 4+ admin integration is wired here.
