<?php
/**
 * C2S Note lifecycle -> Bridge delivery composition regression (dev-only).
 *
 * @package AxismundiActivityPubBridge
 */

defined( 'ABSPATH' ) || exit( 1 );

global $wpdb;
$ax_bnd_results      = array();
$ax_bnd_user_ids     = array();
$ax_bnd_identity_ids = array();
require_once dirname( __DIR__, 2 ) . '/axismundi-object-projections/tests/local-note-fixtures.php';
$ax_bnd_object_uris  = array();
$ax_bnd_activity_uris = array();
$ax_bnd_previous_user = get_current_user_id();
$GLOBALS['ax_bnd_http'] = 0;

/** @param bool[] $results Results. */
function ax_bnd_assert( array &$results, string $label, bool $condition ) : void {
	$results[] = $condition;
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI fixture output.
	printf( "[%s] %s\n", $condition ? 'PASS' : 'FAIL', $label );
}

/** Prove enqueue composition performs no network request. */
function ax_bnd_http( $preempt ) {
	++$GLOBALS['ax_bnd_http'];
	return new WP_Error( 'audit_no_network', 'Unexpected network access in enqueue audit.' );
}

try {
	add_filter( 'pre_http_request', 'ax_bnd_http' );
	$login = 'ax_bnd_' . strtolower( wp_generate_password( 8, false, false ) );
	$uid   = (int) wp_insert_user( array( 'user_login' => $login, 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	$ax_bnd_user_ids[] = $uid;
	$local = axismundi_actors_ensure_for_user( $uid );
	if ( $local instanceof Axismundi_Actor ) {
		$ax_bnd_identity_ids[] = $local->get_identity_id();
		axismundi_actors_register_handle( $local->get_identity_id(), $login );
		axismundi_actors_set_status( $local->get_identity_id(), 'public' );
		axismundi_actors_set_default_language( $local->get_identity_id(), 'en' );
		$local = axismundi_actors_get_by_uri( $local->get_uri() );
	}
	wp_set_current_user( $uid );

	$remote_uri = 'https://example.com/users/' . wp_generate_uuid4();
	$remote     = axismundi_actors_upsert_remote(
		array(
			'uri'                => $remote_uri,
			'actor_type'         => 'Person',
			'preferred_username' => 'note_peer',
			'display_name'       => 'Note Peer',
			'profile_url'        => $remote_uri,
			'endpoints'          => array( 'inbox' => 'https://example.com/note-inbox', 'outbox' => 'https://example.com/note-outbox' ),
			'payload'            => array( 'id' => $remote_uri, 'type' => 'Person', 'preferredUsername' => 'note_peer' ),
		)
	);
	if ( $remote instanceof Axismundi_Actor ) {
		$ax_bnd_identity_ids[] = $remote->get_identity_id();
	}

	$create = axismundi_act_submit_outbox( $uid, $local, array(
		'type' => 'Note', 'contentMap' => array( 'en' => '<p>Direct Note one.</p>' ), 'to' => array( $remote_uri ),
	) );
	if ( is_wp_error( $create ) ) { throw new RuntimeException( $create->get_error_message() ); }
	$object_uri = $create->get_object_uri();
	$ax_bnd_object_uris[] = $object_uri;
	if ( $create instanceof Axismundi_Activity ) {
		$ax_bnd_activity_uris[] = $create->get_uri();
	}
	$create_job = $create instanceof Axismundi_Activity ? axismundi_activitypub_bridge_get_delivery( axismundi_activitypub_bridge_find_delivery( $create->get_uri() ) ) : null;
	$create_payload = is_object( $create_job ) ? json_decode( (string) $create_job->payload_json, true ) : array();
	$create_inboxes = is_object( $create_job ) ? json_decode( (string) $create_job->inboxes_json, true ) : array();
	if ( ! is_object( $create_job ) ) {
		printf( "[INFO] Create recipients=%d, resolved inboxes=%d\n",
			count( $create->get_audience()['to'] ?? array() ), count( axismundi_activitypub_bridge_activity_inboxes( $create ) ) );
	}
	ax_bnd_assert(
		$ax_bnd_results,
		'a directly addressed Note Create queues its Object URI to the exact remote inbox',
		$create instanceof Axismundi_Activity
		&& 'Create' === $create->get_type()
		&& is_object( $create_job )
		&& array( 'https://example.com/note-inbox' ) === $create_inboxes
		&& $remote_uri === ( $create_payload['to'][0] ?? '' )
		&& $object_uri === ( $create_payload['object'] ?? '' )
	);

	$update = axismundi_act_submit_outbox( $uid, $local, array( 'type' => 'Update', 'actor' => $local->get_uri(), 'object' => array(
		'id' => $object_uri, 'contentMap' => array( 'en' => '<p>Direct Note two.</p>' ),
	) ) );
	if ( $update instanceof Axismundi_Activity ) {
		$ax_bnd_activity_uris[] = $update->get_uri();
	}
	$update_job = $update instanceof Axismundi_Activity ? axismundi_activitypub_bridge_get_delivery( axismundi_activitypub_bridge_find_delivery( $update->get_uri() ) ) : null;
	$update_payload = is_object( $update_job ) ? json_decode( (string) $update_job->payload_json, true ) : array();
	$edited = axismundi_op_get_local_object( $object_uri );
	ax_bnd_assert( $ax_bnd_results, 'a Note edit queues an Update for the same URI and updates its contentMap', $update instanceof Axismundi_Activity && 'Update' === $update->get_type() && is_object( $update_job ) && $object_uri === ( $update_payload['object'] ?? '' ) && str_contains( (string) ( $edited['document']['contentMap']['en'] ?? '' ), 'Direct Note two.' ) );

	$delete = axismundi_act_submit_outbox( $uid, $local, array( 'type' => 'Delete', 'actor' => $local->get_uri(), 'object' => $object_uri ) );
	if ( $delete instanceof Axismundi_Activity ) {
		$ax_bnd_activity_uris[] = $delete->get_uri();
	}
	$delete_job = $delete instanceof Axismundi_Activity ? axismundi_activitypub_bridge_get_delivery( axismundi_activitypub_bridge_find_delivery( $delete->get_uri() ) ) : null;
	$delete_payload = is_object( $delete_job ) ? json_decode( (string) $delete_job->payload_json, true ) : array();
	ax_bnd_assert( $ax_bnd_results, 'withdrawal queues one addressed privacy-minimal Delete without embedding the Note', $delete instanceof Axismundi_Activity && 'Delete' === $delete->get_type() && is_object( $delete_job ) && $object_uri === ( $delete_payload['object'] ?? '' ) && ! is_array( $delete_payload['object'] ?? null ) && $remote_uri === ( $delete_payload['to'][0] ?? '' ) );
	ax_bnd_assert( $ax_bnd_results, 'Note lifecycle composition only enqueues and performs no HTTP request', 0 === $GLOBALS['ax_bnd_http'] );
} finally {
	remove_filter( 'pre_http_request', 'ax_bnd_http' );
	foreach ( array_unique( $ax_bnd_activity_uris ) as $activity_uri ) {
		$wpdb->delete( axismundi_activitypub_bridge_delivery_table(), array( 'activity_uri_hash' => hash( 'sha256', $activity_uri ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	foreach ( array_unique( $ax_bnd_object_uris ) as $object_uri ) {
		$wpdb->delete( axismundi_act_activities_table(), array( 'object_uri_hash' => hash( 'sha256', $object_uri ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	ax_op_audit_remove_local_notes( $ax_bnd_object_uris );
	foreach ( array_unique( $ax_bnd_identity_ids ) as $identity_id ) {
		foreach ( array( axismundi_actors_texts_table(), axismundi_actors_addresses_table(), axismundi_actors_endpoints_table(), axismundi_actors_asset_cache_table(), axismundi_actors_keys_table(), axismundi_actors_fetch_state_table() ) as $table ) {
			$wpdb->delete( $table, array( 'identity_id' => (int) $identity_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$wpdb->delete( axismundi_actors_actors_table(), array( 'identity_id' => (int) $identity_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( axismundi_actors_identities_table(), array( 'id' => (int) $identity_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	if ( $ax_bnd_user_ids ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		foreach ( array_unique( $ax_bnd_user_ids ) as $uid ) {
			if ( get_userdata( (int) $uid ) ) {
				wp_delete_user( (int) $uid );
			}
	}
	}
	wp_set_current_user( $ax_bnd_previous_user );
}

$ax_bnd_failures = count( array_filter( $ax_bnd_results, static fn( bool $result ) : bool => ! $result ) );
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI fixture output.
printf( "\n== %d checks, %d failed ==\n", count( $ax_bnd_results ), $ax_bnd_failures );
if ( class_exists( 'WP_CLI' ) ) {
	WP_CLI::halt( $ax_bnd_failures > 0 ? 1 : 0 );
}
exit( $ax_bnd_failures > 0 ? 1 : 0 );
