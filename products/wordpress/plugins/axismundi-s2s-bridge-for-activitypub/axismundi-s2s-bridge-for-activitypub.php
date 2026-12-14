<?php
/**
 * Plugin Name:       Axismundi S2S Bridge for ActivityPub
 * Plugin URI:        https://github.com/Jiwoon-Kim/axismundi/tree/main/products/wordpress/plugins/axismundi-s2s-bridge-for-activitypub
 * Description:       Connects Axismundi's actors, objects, and activities to the ActivityPub plugin for server-to-server federation.
 * Version:           0.3.2-dev.1
 * Requires at least: 6.7
 * Requires PHP:      8.1
 * Requires Plugins:  activitypub, axismundi-actors, axismundi-object-projections, axismundi-activities
 * Author:            KIM JIWOON
 * Author URI:        https://designbusan.ai.kr
 * License:           GPL-3.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain:       axismundi-s2s-bridge-for-activitypub
 *
 * @package AxismundiActivityPubBridge
 *
 * Two directions, two owners, and they are not the same owner.
 *
 * Receiving: Actor-addressed Inbox routes use the official plugin's signature verifier.
 * Existing official routes remain compatibility receivers, handing verified traffic to the
 * same ledger. Official domain handlers are unhooked so one Activity is not stored twice.
 *
 * Sending: this plugin owns the queue and opens the connection, and the official plugin's
 * `http_request_args` filter signs it from the `key_id` and `private_key` passed with the
 * request. Those keys are that plugin's, read into memory per request; the queue never holds
 * key material.
 *
 * WordPress declares both the transport provider and the Axismundi domain dependencies.
 */

defined( 'ABSPATH' ) || exit;

const AXISMUNDI_ACTIVITYPUB_BRIDGE_VERSION = '0.3.2-dev.1';
const AXISMUNDI_ACTIVITYPUB_BRIDGE_REWRITE_VERSION = 1;
const AXISMUNDI_ACTIVITYPUB_BRIDGE_INBOX_RETRY_AFTER = 60;

const AXISMUNDI_ACTIVITYPUB_BRIDGE_CORE_MINIMUM = '0.3.1';

function axismundi_activitypub_bridge_runtime_enabled( bool $enable = false ) : bool {
	static $ready = false;
	if ( $enable ) { $ready = true; }
	return $ready;
}

function axismundi_activitypub_bridge_load_runtime() : void {
	static $started = false;
	if ( $started ) { return; }
	$started = true;
	$missing = array();
	foreach ( array(
		array( 'AXISMUNDI_ACTORS_VERSION', 'Axismundi Actors', 'axismundi_actors_get_by_uri' ),
		array( 'AXISMUNDI_OP_VERSION', 'Axismundi Object Projections', 'axismundi_op_transform_object' ),
		array( 'AXISMUNDI_ACTIVITIES_VERSION', 'Axismundi Activities', 'axismundi_act_record_activity' ),
	) as [ $version, $name, $api ] ) {
		$minimum = AXISMUNDI_ACTIVITYPUB_BRIDGE_CORE_MINIMUM;
		if ( ! defined( $version ) || version_compare( (string) constant( $version ), $minimum, '<' ) || ! function_exists( $api ) ) {
			$missing[] = $name . ' ' . $minimum;
		}
	}
	if ( ! defined( 'ACTIVITYPUB_PLUGIN_VERSION' ) ) { $missing[] = 'ActivityPub'; }
	if ( $missing ) {
		add_action( 'admin_notices', static function () use ( $missing ) : void {
			if ( ! current_user_can( 'activate_plugins' ) ) { return; }
			printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( sprintf(
				/* translators: 1: plugin version, 2: required plugin names and minimum versions. */
				__( 'Axismundi S2S Bridge %1$s is paused. Required active plugins (minimum versions where shown): %2$s.', 'axismundi-s2s-bridge-for-activitypub' ),
				AXISMUNDI_ACTIVITYPUB_BRIDGE_VERSION, implode( ', ', $missing )
			) ) );
		} );
		return;
	}
	axismundi_activitypub_bridge_runtime_enabled( true );
	require_once __DIR__ . '/includes/transport.php';
	require_once __DIR__ . '/includes/actor-inbox.php';
	require_once __DIR__ . '/includes/featured.php';
	require_once __DIR__ . '/includes/collection-controls.php';
	require_once __DIR__ . '/includes/moderators.php';
	require_once __DIR__ . '/includes/delivery.php';
	require_once __DIR__ . '/includes/composition.php';
	if ( is_admin() ) {
		require_once __DIR__ . '/includes/admin.php';
	}
	add_action( 'init', 'axismundi_activitypub_bridge_maybe_refresh_rewrites', 99 );
	add_filter( 'axismundi_op_post_lifecycle_owner', 'axismundi_activitypub_bridge_lifecycle_owner', 100 );
	add_filter( 'axismundi_op_standalone_router_enabled', 'axismundi_activitypub_bridge_projection_router', 100 );
	add_action( 'activitypub_inbox', 'axismundi_activitypub_bridge_actor_inbox', 10, 5 );
	add_action( 'activitypub_inbox_shared', 'axismundi_activitypub_bridge_shared_inbox', 10, 5 );
	add_filter( 'activitypub_skip_inbox_storage', 'axismundi_activitypub_bridge_skip_inbox_storage', 100, 2 );
	add_filter( 'activitypub_rest_inbox_array', 'axismundi_activitypub_bridge_official_inbox_response', 100, 2 );
	add_filter( 'rest_post_dispatch', 'axismundi_activitypub_bridge_inbox_post_response', 100, 3 );
	add_action( 'plugins_loaded', 'axismundi_activitypub_bridge_boot', 100 );
}
add_action( 'plugins_loaded', 'axismundi_activitypub_bridge_load_runtime', -70 );
if ( did_action( 'plugins_loaded' ) && ! doing_action( 'plugins_loaded' ) ) { axismundi_activitypub_bridge_load_runtime(); }

register_activation_hook( __FILE__, static function () : void {
	if ( axismundi_activitypub_bridge_runtime_enabled() ) { axismundi_activitypub_bridge_install_delivery_table(); }
} );

/** Rebuild rewrite rules after dormant ownership callbacks have been applied. */
function axismundi_activitypub_bridge_maybe_refresh_rewrites() : void {
	if ( ! axismundi_activitypub_bridge_ready()
		|| AXISMUNDI_ACTIVITYPUB_BRIDGE_REWRITE_VERSION === (int) get_option( 'axismundi_activitypub_bridge_rewrite_version', 0 )
	) {
		return;
	}

	flush_rewrite_rules( false );
	update_option( 'axismundi_activitypub_bridge_rewrite_version', AXISMUNDI_ACTIVITYPUB_BRIDGE_REWRITE_VERSION, false );
}

/** Let the official plugin rebuild its routes on the request after deactivation. */
function axismundi_activitypub_bridge_deactivate() : void {
	delete_option( 'axismundi_activitypub_bridge_rewrite_version' );
	delete_option( 'rewrite_rules' );
}
register_deactivation_hook( __FILE__, 'axismundi_activitypub_bridge_deactivate' );

/**
 * Whether Axismundi owns the public representation of Actors and Objects here.
 *
 * Once the compatible runtime has loaded, representation depends on Actors and Object
 * Projections. Transport additionally checks that the Activity ledger schema is ready.
 */
function axismundi_activitypub_bridge_representation_ready() : bool {
	return axismundi_activitypub_bridge_runtime_enabled()
		&& defined( 'ACTIVITYPUB_PLUGIN_VERSION' )
		&& defined( 'AXISMUNDI_ACTORS_VERSION' )
		&& defined( 'AXISMUNDI_OP_VERSION' )
		&& function_exists( 'axismundi_actors_get_by_uri' )
		&& function_exists( 'axismundi_op_transform_object' );
}

/**
 * Whether every runtime surface this bridge needs to move traffic is available.
 *
 * Transport additionally needs the ledger: an Inbox Activity is recorded before anything
 * is derived from it, and an outbound delivery is queued from a committed Activity.
 */
function axismundi_activitypub_bridge_ready() : bool {
	return axismundi_activitypub_bridge_representation_ready()
		&& defined( 'AXISMUNDI_ACTIVITIES_VERSION' )
		&& function_exists( 'axismundi_actors_transport_binding' )
		&& function_exists( 'axismundi_actors_signing_key_snapshot' )
		&& function_exists( 'axismundi_actors_get_transport_actor_for_user' )
		&& function_exists( 'axismundi_act_actor_blocks' )
		&& function_exists( 'axismundi_act_record_activity' );
}

/**
 * Keep automatic post lifecycle publication in the Axismundi Activity ledger.
 */
function axismundi_activitypub_bridge_lifecycle_owner( string $owner ) : string {
	return axismundi_activitypub_bridge_ready() ? 'axismundi' : $owner;
}

/** Let Object Projections own canonical-URL content negotiation. */
function axismundi_activitypub_bridge_projection_router( bool $enabled ) : bool {
	return axismundi_activitypub_bridge_representation_ready() ? true : $enabled;
}

/** Collect URI members from one ActivityStreams scalar, object, or list. */
function axismundi_activitypub_bridge_member_uris( $value ) : array {
	if ( is_scalar( $value ) ) {
		$uri = function_exists( 'axismundi_act_uri' ) ? axismundi_act_uri( $value ) : '';
		return '' === $uri ? array() : array( $uri );
	}
	if ( ! is_array( $value ) ) {
		return array();
	}
	if ( ! array_is_list( $value ) ) {
		return axismundi_activitypub_bridge_member_uris( $value['id'] ?? $value['href'] ?? '' );
	}
	$uris = array();
	foreach ( $value as $member ) {
		$uris = array_merge( $uris, axismundi_activitypub_bridge_member_uris( $member ) );
	}
	return array_values( array_unique( $uris ) );
}

/** Resolve a public local Actor, including one of its conventional collection URIs. */
function axismundi_activitypub_bridge_local_actor( string $uri ) : ?Axismundi_Actor {
	$candidates = array( $uri );
	foreach ( array( '/followers', '/following', '/inbox', '/outbox' ) as $suffix ) {
		if ( str_ends_with( rtrim( $uri, '/' ), $suffix ) ) {
			$candidates[] = substr( rtrim( $uri, '/' ), 0, -strlen( $suffix ) );
		}
	}
	foreach ( array_unique( $candidates ) as $candidate ) {
		$actor = axismundi_actors_get_by_uri( $candidate );
		if ( $actor instanceof Axismundi_Actor && $actor->is_local() && 'public' === $actor->get_status() ) {
			return $actor;
		}
	}
	return null;
}

/** Resolve the owning local Actor when a URI identifies a projected WP object. */
function axismundi_activitypub_bridge_object_actor( string $uri ) : ?Axismundi_Actor {
	$home_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
	$uri_host  = strtolower( (string) wp_parse_url( $uri, PHP_URL_HOST ) );
	if ( '' === $home_host || $home_host !== $uri_host ) {
		return null;
	}

	// Products own their stable Object URI shapes. Asking the projection resolver
	// first covers Notes (`?ax_note=`) as well as the default Post projection.
	$source = function_exists( 'axismundi_op_resolve_source_by_uri' ) ? axismundi_op_resolve_source_by_uri( $uri ) : null;
	if ( null === $source ) {
		parse_str( (string) wp_parse_url( $uri, PHP_URL_QUERY ), $query );
		$post_id = (int) ( $query['p'] ?? $query['attachment_id'] ?? 0 );
		$source  = $post_id > 0 ? get_post( $post_id ) : null;
	}
	if ( null === $source ) {
		return null;
	}
	$object = axismundi_op_transform_object( $source );
	if ( is_wp_error( $object ) || ! hash_equals( (string) ( $object['id'] ?? '' ), $uri ) ) {
		return null;
	}
	foreach ( axismundi_activitypub_bridge_member_uris( $object['attributedTo'] ?? '' ) as $actor_uri ) {
		$actor = axismundi_activitypub_bridge_local_actor( $actor_uri );
		if ( $actor ) {
			return $actor;
		}
	}
	return null;
}

/** Resolve every local Actor targeted by one verified Activity. */
function axismundi_activitypub_bridge_inbox_targets( array $activity, array $recipient_user_ids, bool $allow_mention_targets = false ) : array {
	$targets = array();
	foreach ( $recipient_user_ids as $user_id ) {
		$actor = axismundi_actors_get_transport_actor_for_user( (int) $user_id );
		if ( $actor instanceof Axismundi_Actor && $actor->is_local() && 'public' === $actor->get_status() ) {
			$targets[ $actor->get_uri() ] = $actor;
		}
	}

	$candidates = array();
	foreach ( array( 'to', 'cc', 'bto', 'bcc', 'audience' ) as $field ) {
		$candidates = array_merge( $candidates, axismundi_activitypub_bridge_member_uris( $activity[ $field ] ?? array() ) );
	}
	$object = is_array( $activity['object'] ?? null ) ? $activity['object'] : array();
	foreach ( array( 'actor', 'attributedTo', 'to', 'cc', 'audience' ) as $field ) {
		$candidates = array_merge( $candidates, axismundi_activitypub_bridge_member_uris( $object[ $field ] ?? array() ) );
	}
	if ( $allow_mention_targets ) {
		$tags = $object['tag'] ?? array();
		$tags = is_array( $tags ) && array_is_list( $tags ) ? $tags : array( $tags );
		foreach ( $tags as $tag ) {
			if ( is_array( $tag ) && 'Mention' === (string) ( $tag['type'] ?? '' ) ) {
				$candidates = array_merge( $candidates, axismundi_activitypub_bridge_member_uris( $tag['href'] ?? $tag['id'] ?? '' ) );
			}
		}
	}
	if ( in_array( (string) ( $activity['type'] ?? '' ), array( 'Follow', 'Block' ), true ) ) {
		$candidates = array_merge( $candidates, axismundi_activitypub_bridge_member_uris( $activity['object'] ?? '' ) );
	}
	foreach ( array_unique( $candidates ) as $candidate ) {
		$actor = axismundi_activitypub_bridge_local_actor( $candidate );
		if ( $actor ) {
			$targets[ $actor->get_uri() ] = $actor;
		}
	}

	$object_uri   = function_exists( 'axismundi_act_member_uri' ) ? axismundi_act_member_uri( $activity['object'] ?? '' ) : '';
	$object_actor = '' === $object_uri ? null : axismundi_activitypub_bridge_object_actor( $object_uri );
	if ( $object_actor ) {
		$targets[ $object_actor->get_uri() ] = $object_actor;
	}
	return array_values( $targets );
}

/**
 * Record one signature-verified Inbox Activity into Axismundi repositories.
 *
 * @param array           $activity Activity payload.
 * @param int[]           $recipient_user_ids Official route recipients, if known.
 * @param bool            $allow_mention_targets Trust Mention href only after the official shared Inbox has verified the request.
 * @return Axismundi_Activity|WP_Error
 */
function axismundi_activitypub_bridge_record_inbox( array $activity, array $recipient_user_ids = array(), bool $allow_mention_targets = false, ?Axismundi_Actor $route_actor = null, ?array $receipt_targets = null, string $received_via = '' ) {
	if ( ! axismundi_activitypub_bridge_ready() ) {
		return new WP_Error( 'ax_bridge_inbox_not_ready', __( 'The Axismundi Inbox repositories are unavailable.', 'axismundi-s2s-bridge-for-activitypub' ) );
	}
	if ( null !== $route_actor && ( ! $route_actor->is_local() || 'public' !== $route_actor->get_status() ) ) {
		return new WP_Error( 'ax_bridge_inbox_no_target', 'The route recipient is unavailable.' );
	}
	if ( null === $route_actor && empty( $receipt_targets ) && empty( axismundi_activitypub_bridge_inbox_targets( $activity, $recipient_user_ids, $allow_mention_targets ) ) ) {
		return new WP_Error( 'ax_bridge_inbox_no_target', __( 'No public local Actor target could be resolved.', 'axismundi-s2s-bridge-for-activitypub' ) );
	}

	$actor_uri = function_exists( 'axismundi_act_member_uri' ) ? axismundi_act_member_uri( $activity['actor'] ?? '' ) : '';
	$actor     = '' === $actor_uri ? null : axismundi_actors_get_by_uri( $actor_uri );
	if ( ! $actor instanceof Axismundi_Actor && '' !== $actor_uri && function_exists( 'axismundi_actors_discover_remote_actor_uri' ) ) {
		$actor = axismundi_actors_discover_remote_actor_uri( $actor_uri );
	}
	if ( ! $actor instanceof Axismundi_Actor || $actor->is_local() ) {
		return new WP_Error( 'ax_bridge_inbox_actor', __( 'The remote Actor could not be resolved.', 'axismundi-s2s-bridge-for-activitypub' ) );
	}
	if ( function_exists( 'axismundi_actors_ensure_remote_instance_cached' ) ) {
		axismundi_actors_ensure_remote_instance_cached( $actor );
	}

	$targets = $receipt_targets ?? ( null === $route_actor
		? axismundi_activitypub_bridge_receipt_targets( $activity, $recipient_user_ids )
		: array( $route_actor->get_identity_id() => $route_actor ) );
	$admitted = array();
	foreach ( $targets as $id => $recipient ) {
		$permitted = axismundi_activitypub_bridge_inbox_permitted( $activity, $recipient );
		if ( is_wp_error( $permitted ) ) {
			return $permitted;
		}
		if ( $permitted ) {
			$admitted[ $id ] = $recipient;
		}
	}
	if ( $targets && ! $admitted ) {
		return new WP_Error( 'ax_bridge_inbox_blocked', 'This delivery is not permitted.' );
	}

	$object      = is_array( $activity['object'] ?? null ) ? $activity['object'] : array();
	if ( 'Announce' === ( $activity['type'] ?? '' ) && in_array( $object['type'] ?? '', array( 'Add', 'Remove', 'Move' ), true ) ) {
		return axismundi_activitypub_bridge_receive_collection_control( $activity, $actor, array_keys( $admitted ), $received_via );
	}
	if ( in_array( $activity['type'] ?? '', array( 'Add', 'Remove' ), true ) && 'Person' === $actor->get_type() ) {
		$control_group = axismundi_actors_get_by_uri( axismundi_act_member_uri( $activity['audience'] ?? '' ) );
		if ( ! $control_group ) { $control_group = apply_filters( 'axismundi_activitypub_bridge_local_collection_group', null, axismundi_act_member_uri( $activity['target'] ?? '' ) ); }
		if ( $control_group instanceof Axismundi_Actor && 'Group' === $control_group->get_type() && ( ! $control_group->is_local() || axismundi_activitypub_bridge_group_advertises_collection( $control_group, axismundi_act_member_uri( $activity['target'] ?? '' ) ) ) ) {
			return axismundi_activitypub_bridge_receive_collection_control( $activity, $actor, array_keys( $admitted ), $received_via );
		}
	}
	if ( in_array( $activity['type'] ?? '', array( 'Add', 'Remove' ), true ) && function_exists( 'axismundi_actors_featured_uri' )
		&& ( ! isset( $activity['id'] ) || axismundi_actors_featured_uri( $actor ) === axismundi_act_member_uri( $activity['target'] ?? '' ) ) ) {
		if ( isset( $activity['id'] ) ) {
			$stored = axismundi_act_record_activity( $activity, 'inbound', array_keys( $admitted ), $received_via );
			if ( is_wp_error( $stored ) ) { return $stored; }
		}
		return axismundi_activitypub_bridge_receive_featured( $activity, $actor );
	}
	$object_type = (string) ( $object['type'] ?? '' );
	if ( 'Update' === (string) ( $activity['type'] ?? '' )
		&& in_array( $object_type, array( 'Person', 'Organization', 'Application', 'Service', 'Group' ), true )
	) {
		if ( ! function_exists( 'axismundi_actors_apply_remote_actor_update' ) ) {
			return new WP_Error( 'ax_bridge_actor_update_unavailable', __( 'The remote Actor update repository is unavailable.', 'axismundi-s2s-bridge-for-activitypub' ) );
		}
		$updated = axismundi_actors_apply_remote_actor_update( $object, $actor_uri );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
	}

	$result = axismundi_act_record_activity( $activity, 'inbound', array_keys( $admitted ), $received_via );
	if ( $result instanceof Axismundi_Activity && 'Create' === $result->get_type() ) {
		foreach ( $admitted as $recipient ) {
			if ( 'Group' !== $recipient->get_type() || '' === axismundi_actors_group_profile( $recipient ) ) { continue; }
			$entry = empty( $object['inReplyTo'] ) ? axismundi_act_admit_community_root( $result, $recipient ) : axismundi_act_admit_community_reply( $result, $recipient );
			if ( is_wp_error( $entry ) ) { return $entry; }
		}
	}
	return $result;
}

/** Store one bounded, content-free Inbox outcome for administrator diagnostics. */
function axismundi_activitypub_bridge_record_inbox_diagnostic( string $route, array $activity, $result ) : void {
	$activity_uri = function_exists( 'axismundi_act_member_uri' ) ? axismundi_act_member_uri( $activity['id'] ?? '' ) : '';
	$outcome      = $result instanceof Axismundi_Activity || ( is_array( $result ) && ( isset( $result['featured_receipt'] ) || isset( $result['collection_control_receipt'] ) ) ) ? 'recorded' : ( is_wp_error( $result ) ? 'unclaimed' : 'unknown' );
	$entries      = get_option( 'axismundi_activitypub_bridge_inbox_diagnostics', array() );
	$entries      = is_array( $entries ) ? $entries : array();
	array_unshift(
		$entries,
		array(
			'time'             => current_time( 'mysql', true ),
			'route'            => sanitize_key( $route ),
			'activity_type'    => sanitize_key( (string) ( $activity['type'] ?? '' ) ),
			'activity_id_hash' => '' !== $activity_uri ? hash( 'sha256', $activity_uri ) : hash( 'sha256', (string) wp_json_encode( $activity ) ),
			'outcome'          => $outcome,
			'code'             => is_wp_error( $result ) ? sanitize_key( $result->get_error_code() ) : '',
		)
	);
	update_option( 'axismundi_activitypub_bridge_inbox_diagnostics', array_slice( $entries, 0, 50 ), false );
}

/** Read the bounded Inbox diagnostic ring buffer. */
function axismundi_activitypub_bridge_inbox_diagnostics() : array {
	$entries = get_option( 'axismundi_activitypub_bridge_inbox_diagnostics', array() );
	return is_array( $entries ) ? $entries : array();
}

/** Build a request-local key for one Inbox Activity. */
function axismundi_activitypub_bridge_inbox_claim_key( array $activity ) : string {
	$activity_uri = function_exists( 'axismundi_act_member_uri' ) ? axismundi_act_member_uri( $activity['id'] ?? '' ) : '';
	return '' !== $activity_uri ? hash( 'sha256', $activity_uri ) : hash( 'sha256', (string) wp_json_encode( $activity ) );
}

/** Mark or inspect successful Axismundi ownership during the current request. */
function axismundi_activitypub_bridge_inbox_claimed( array $activity, bool $claim = false ) : bool {
	static $claimed = array();
	$key = axismundi_activitypub_bridge_inbox_claim_key( $activity );
	if ( $claim ) {
		$claimed[ $key ] = true;
	}
	return isset( $claimed[ $key ] );
}

/** Record the Bridge's request-local Inbox handling outcome for response correction. */
function axismundi_activitypub_bridge_inbox_outcome( array $activity, $result = null ) : string {
	static $outcomes = array();
	$key = axismundi_activitypub_bridge_inbox_claim_key( $activity );
	if ( null !== $result ) {
		if ( is_wp_error( $result ) ) {
			$outcomes[ $key ] = $result->get_error_code();
		} else {
			unset( $outcomes[ $key ] );
		}
	}
	return (string) ( $outcomes[ $key ] ?? '' );
}

/**
 * Consume the per-Actor Inbox action after the official permission callback.
 *
 * The shared controller also fires this deprecated per-recipient action. Ignore
 * that context because `activitypub_inbox_shared` records the Activity once.
 *
 * @param array  $activity Activity payload.
 * @param int    $user_id Recipient WordPress user id.
 * @param string $type Activity type.
 * @param mixed  $object Parsed official Activity object.
 * @param string $context Inbox context.
 */
function axismundi_activitypub_bridge_actor_inbox( array $activity, $user_id, string $type, $object, string $context ) : void {
	unset( $type, $object );
	if ( 'inbox' === $context ) {
		$recorded = axismundi_activitypub_bridge_record_inbox( $activity, array( (int) $user_id ), false, null, null, 'actor' );
		axismundi_activitypub_bridge_inbox_outcome( $activity, $recorded );
		axismundi_activitypub_bridge_record_inbox_diagnostic( 'actor', $activity, $recorded );
		if ( $recorded instanceof Axismundi_Activity || ( is_array( $recorded ) && ( isset( $recorded['featured_receipt'] ) || isset( $recorded['collection_control_receipt'] ) ) ) ) {
			axismundi_activitypub_bridge_inbox_claimed( $activity, true );
		}
	}
}

/** Consume the shared Inbox action once for all resolved recipients. */
function axismundi_activitypub_bridge_shared_inbox( array $activity, array $user_ids, string $type, $object, string $context ) : void {
	unset( $type, $object, $context );
	$recorded = axismundi_activitypub_bridge_record_inbox( $activity, array_map( 'intval', $user_ids ), true, null, null, 'shared' );
	axismundi_activitypub_bridge_inbox_outcome( $activity, $recorded );
	axismundi_activitypub_bridge_record_inbox_diagnostic( 'shared', $activity, $recorded );
	if ( $recorded instanceof Axismundi_Activity || ( is_array( $recorded ) && ( isset( $recorded['featured_receipt'] ) || isset( $recorded['collection_control_receipt'] ) ) ) ) {
		axismundi_activitypub_bridge_inbox_claimed( $activity, true );
	}
}

/** Keep the official Inbox CPT dormant while Axismundi owns Inbox state. */
function axismundi_activitypub_bridge_skip_inbox_storage( bool $skip, array $activity ) : bool {
	unset( $activity );
	return axismundi_activitypub_bridge_ready() ? true : $skip;
}

/**
 * Remove official Inbox CPT membership claims once the Bridge owns inbound state.
 *
 * The official actor Inbox route remains the S2S transport surface, including its
 * POST handler and signature verification. Its GET implementation reads an Inbox
 * CPT the Bridge deliberately never uses. Keep that legacy root membership-free;
 * the canonical UUID-addressed Inbox serves the authorized receipt collection.
 *
 * @param array           $response Official Inbox collection document.
 * @param WP_REST_Request $request  REST request.
 * @return array
 */
function axismundi_activitypub_bridge_official_inbox_response( array $response, WP_REST_Request $request ) : array {
	if ( ! axismundi_activitypub_bridge_ready() ) {
		return $response;
	}

	unset( $request );
	$response = array_intersect_key( $response, array_flip( array( '@context', 'id', 'generator', 'actor' ) ) );
	$response['type'] = 'OrderedCollection';
	return $response;
}

/** Replace the official unconditional 202 only when our own repositories are unavailable. */
function axismundi_activitypub_bridge_inbox_post_response( $response, WP_REST_Server $server, WP_REST_Request $request ) {
	unset( $server );
	if ( 'POST' !== $request->get_method()
		|| ! preg_match( '#^/activitypub/1\.0/(?:inbox|(?:users|actors)/-?\d+/inbox)$#', $request->get_route() )
	) {
		return $response;
	}

	$activity = $request->get_json_params();
	if ( ! is_array( $activity ) || ! in_array( axismundi_activitypub_bridge_inbox_outcome( $activity ), array( 'ax_act_schema', 'ax_act_write', 'ax_act_inbox_write' ), true ) ) {
		return $response;
	}

	$response = rest_ensure_response( $response );
	$response->set_data(
		array(
			'type'   => 'about:blank',
			'title'  => 'Service Unavailable',
			'status' => 503,
			'detail' => 'The receiving server is temporarily unable to record this activity.',
		)
	);
	$response->set_status( 503 );
	$response->header( 'Content-Type', 'application/activity+json; charset=' . get_option( 'blog_charset' ) );
	$response->header( 'Retry-After', (string) AXISMUNDI_ACTIVITYPUB_BRIDGE_INBOX_RETRY_AFTER );
	return $response;
}

/** Announce a ready, behavior-free compatibility boundary to future adapters. */
function axismundi_activitypub_bridge_boot() : void {
	if ( axismundi_activitypub_bridge_ready() ) {
		/** @param string $version Bridge version. */
		do_action( 'axismundi_activitypub_bridge_ready', AXISMUNDI_ACTIVITYPUB_BRIDGE_VERSION );
	}
}
