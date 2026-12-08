<?php
/**
 * Plugin Name:       Axismundi Activities
 * Plugin URI:        https://github.com/Jiwoon-Kim/axismundi/tree/main/products/wordpress/plugins/axismundi-activities
 * Description:       ActivityStreams activity ledger and social relationship state for Axismundi. Requires Axismundi Actors and the vocabulary contracts in Axismundi Object Projections. It owns no HTTP inbox, signatures, delivery queue, notifications, or Web Push, and makes no network request of its own.
 * Version:           0.3.1-dev.1
 * Requires at least: 6.7
 * Requires PHP:      8.1
 * Requires Plugins:  axismundi-actors, axismundi-object-projections
 * Author:            KIM JIWOON
 * Author URI:        https://designbusan.ai.kr
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       axismundi-activities
 *
 * @package AxismundiActivities
 *
 * Implemented: the immutable Activity ledger, social relation materialization, Follow and
 * Block, Like, Dislike, emoji reactions, Announce, Reply and votes with their Undos,
 * FEP-044f QuoteRequest decisions, local Object lifecycle recording, feed blocks,
 * public-safe collection queries, and a read-only administrator log.
 * Authenticated AP outbox POST currently supports Like and Undo(Like) only.
 *
 * There is no HTTP client here, no scheduled event, no signature, no delivery queue, and no
 * notification. The public REST routes are reads, plus one anonymous remote-follow endpoint
 * that asks Actors to resolve a handle a visitor typed and answers with the address of
 * their own server; it is rate limited and stores nothing. readme.txt says so publicly.
 *
 */

defined( 'ABSPATH' ) || exit;

const AXISMUNDI_ACTIVITIES_VERSION = '0.3.1-dev.1';

const AXISMUNDI_ACTIVITIES_RUNTIME_BOOT_PRIORITY = -80;
const AXISMUNDI_ACTIVITIES_ACTORS_MINIMUM = '0.3.0';
const AXISMUNDI_ACTIVITIES_OP_MINIMUM = '0.3.0';

/** Start after all version constants are loaded, but before ordinary plugin hooks. */
function axismundi_activities_load_runtime() : void {
	static $started = false;
	if ( $started ) { return; }
	$started = true;
	$missing = array();
	if ( ! defined( 'AXISMUNDI_ACTORS_VERSION' ) || version_compare( AXISMUNDI_ACTORS_VERSION, AXISMUNDI_ACTIVITIES_ACTORS_MINIMUM, '<' ) || ! function_exists( 'axismundi_actors_get_by_uri' ) ) {
		$missing[] = 'Axismundi Actors ' . AXISMUNDI_ACTIVITIES_ACTORS_MINIMUM;
	}
	if ( ! defined( 'AXISMUNDI_OP_VERSION' ) || version_compare( AXISMUNDI_OP_VERSION, AXISMUNDI_ACTIVITIES_OP_MINIMUM, '<' ) || ! function_exists( 'axismundi_op_transform_object' ) ) {
		$missing[] = 'Axismundi Object Projections ' . AXISMUNDI_ACTIVITIES_OP_MINIMUM;
	}
	if ( $missing ) {
		add_action( 'admin_notices', static function () use ( $missing ) : void {
			if ( ! current_user_can( 'activate_plugins' ) ) { return; }
			printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( sprintf(
				/* translators: 1: plugin version, 2: required plugin names and minimum versions. */
				__( 'Axismundi Activities %1$s is paused. Requires %2$s or newer.', 'axismundi-activities' ),
				AXISMUNDI_ACTIVITIES_VERSION, implode( ', ', $missing )
			) ) );
		} );
		return;
	}
	require_once __DIR__ . '/includes/repository.php';
	require_once __DIR__ . '/includes/cms-ledger.php';
	require_once __DIR__ . '/includes/vocabulary.php';
	require_once __DIR__ . '/includes/inbox.php';
	require_once __DIR__ . '/includes/shared-inbox.php';
	require_once __DIR__ . '/includes/questions.php';
	require_once __DIR__ . '/includes/audience.php';
	require_once __DIR__ . '/includes/object-lifecycle.php';
	require_once __DIR__ . '/includes/actor-lifecycle.php';
	require_once __DIR__ . '/includes/relations.php';
	require_once __DIR__ . '/includes/interaction-policy.php';
	require_once __DIR__ . '/includes/quote-authorizations.php';
	require_once __DIR__ . '/includes/quote-requests.php';
	require_once __DIR__ . '/includes/quote-outbound.php';
	require_once __DIR__ . '/includes/local-social.php';
	require_once __DIR__ . '/includes/follow-block.php';
	require_once __DIR__ . '/includes/votes.php';
	require_once __DIR__ . '/includes/reactions.php';
	require_once __DIR__ . '/includes/announces.php';
	require_once __DIR__ . '/includes/collection-contracts.php';
	require_once __DIR__ . '/includes/interaction-block.php';
	require_once __DIR__ . '/includes/like-block.php';
	// After like-block.php, whose shared object-resolution gate this reuses.
	require_once __DIR__ . '/includes/quote-block.php';
	// After like-block.php, which owns the shared object-resolution gate this reuses.
	require_once __DIR__ . '/includes/reaction-summary.php';
	require_once __DIR__ . '/includes/reaction-blocks.php';
	require_once __DIR__ . '/includes/announce-block.php';
	require_once __DIR__ . '/includes/reply-block.php';
	require_once __DIR__ . '/includes/actor-feed.php';
	require_once __DIR__ . '/includes/feed-patterns.php';
	require_once __DIR__ . '/includes/publish-command.php';
	require_once __DIR__ . '/includes/post-attribution.php';
	require_once __DIR__ . '/includes/editor-selection.php';
	require_once __DIR__ . '/includes/c2s.php';
	require_once __DIR__ . '/includes/c2s-outbox.php';
	require_once __DIR__ . '/includes/collections.php';
	require_once __DIR__ . '/includes/collections-cms.php';
	require_once __DIR__ . '/includes/c2s-session.php';
	require_once __DIR__ . '/includes/featured.php';
	require_once __DIR__ . '/includes/moderators.php';
	require_once __DIR__ . '/includes/community-migration.php';
	require_once __DIR__ . '/includes/community-posts.php';
	require_once __DIR__ . '/includes/community-replies.php';
	require_once __DIR__ . '/includes/c2s-local-object.php';
	require_once __DIR__ . '/includes/admin-workflows.php';
	require_once __DIR__ . '/includes/admin-community-migration.php';
	require_once __DIR__ . '/includes/post-lifecycle.php';
	require_once __DIR__ . '/includes/scheduled-publication.php';
	require_once __DIR__ . '/includes/local-social-ui.php';
	require_once __DIR__ . '/includes/admin-outbox.php';
	if ( is_admin() ) {
		require_once __DIR__ . '/includes/admin.php';
	}
}
add_action( 'plugins_loaded', 'axismundi_activities_load_runtime', AXISMUNDI_ACTIVITIES_RUNTIME_BOOT_PRIORITY );
// Plugin activation loads an entry point after plugins_loaded.
if ( did_action( 'plugins_loaded' ) && ! doing_action( 'plugins_loaded' ) ) { axismundi_activities_load_runtime(); }

/** Install the Activity ledger. */
function axismundi_activities_activate() : void {
	if ( function_exists( 'axismundi_act_install' ) ) { axismundi_act_install(); }
}
register_activation_hook( __FILE__, 'axismundi_activities_activate' );
