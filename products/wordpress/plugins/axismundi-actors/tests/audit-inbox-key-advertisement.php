<?php
/** Run in local wp-env, with and without --skip-plugins=axismundi-s2s-bridge-for-activitypub. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }
require_once ABSPATH . 'wp-admin/includes/user.php';
global $wpdb;
$original = get_current_user_id();
$users = array();
$activity = null;
$uris = array();
$check = static function ( bool $ok, string $label ): void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	echo "PASS $label\n";
};
try {
	for ( $i = 0; $i < 2; ++$i ) {
		$user = wp_insert_user( array( 'user_login' => 'ax_inbox_' . strtolower( wp_generate_password( 12, false ) ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
		if ( is_wp_error( $user ) ) { throw new RuntimeException( $user->get_error_message() ); }
		$users[] = $user;
	}
	[ $user, $peer ] = $users;
	$author = axismundi_actors_get_for_user( $user );
	$target = axismundi_actors_get_for_user( $peer );
	$check( $author && $target && '' === $author->get_preferred_username(), 'signup supplies a handleless Actor' );
	$document = axismundi_op_actor_transform( $author );
	$check( axismundi_op_actor_inbox_url( $author ) === ( $document['inbox'] ?? null ) && ! empty( $document['outbox'] ), 'core advertises Inbox and Outbox' );
	$check( $author->get_uri() . '#main-key' === ( $document['publicKey']['id'] ?? null )
		&& hash( 'sha256', trim( $document['publicKey']['publicKeyPem'] ) ) === axismundi_actors_signing_key_snapshot( $author )['fingerprint'], 'document uses the Actors signing key' );
	if ( function_exists( 'axismundi_activitypub_bridge_actor_inbox_available' ) && axismundi_activitypub_bridge_actor_inbox_available() ) {
		remove_filter( 'axismundi_actors_local_endpoints', 'axismundi_activitypub_bridge_local_endpoints' );
		remove_filter( 'axismundi_actors_local_public_key', 'axismundi_activitypub_bridge_local_public_key' );
		try { $core = axismundi_op_actor_transform( $author ); }
		finally {
			add_filter( 'axismundi_actors_local_endpoints', 'axismundi_activitypub_bridge_local_endpoints', 10, 2 );
			add_filter( 'axismundi_actors_local_public_key', 'axismundi_activitypub_bridge_local_public_key', 10, 2 );
		}
		$check( $core['inbox'] === $document['inbox'] && $core['publicKey'] === $document['publicKey']
			&& isset( $document['endpoints']['sharedInbox'] ) && ! isset( $core['endpoints']['sharedInbox'] ), 'Bridge only adds sharedInbox to core advertisement' );
		$check( axismundi_activitypub_bridge_sender( $author )['key_id'] === $document['publicKey']['id'], 'S2S sender and Actor document share the key ID' );
	} else {
		$check( ! isset( $document['endpoints']['sharedInbox'] ), 'no sharedInbox without Bridge' );
	}
	wp_set_current_user( $user );
	$activity = axismundi_act_submit_outbox( $user, $author, array( 'type' => 'Note', 'content' => '<p>Local inbox fixture.</p>', 'to' => array( $target->get_uri() ) ) );
	if ( ! $activity instanceof Axismundi_Activity ) { throw new RuntimeException( is_wp_error( $activity ) ? $activity->get_error_message() : 'C2S did not return an Activity.' ); }
	$uris[] = $activity->get_object_uri();
	wp_set_current_user( $peer );
	$request = new WP_REST_Request( 'GET', '/' . AXISMUNDI_AP_ID_NAMESPACE . '/actors/' . $target->get_uuid() . '/inbox' );
	$request->set_query_params( array( 'page' => 1 ) );
	$response = rest_do_request( $request );
	$data = $response->get_data();
	$items = array_map( static fn( $item ) => is_array( $item ) ? ( $item['id'] ?? '' ) : $item, $data['orderedItems'] ?? array() );
	$check( 200 === $response->get_status() && in_array( $activity->get_uri(), $items, true ), 'C2S activity is readable in the local recipient Inbox' );
} finally {
	wp_set_current_user( $original );
	if ( $activity instanceof Axismundi_Activity ) {
		$wpdb->delete( axismundi_act_inbox_table(), array( 'activity_id' => $activity->get_id() ) );
		$wpdb->delete( axismundi_act_activities_table(), array( 'id' => $activity->get_id() ) );
	}
	require_once WP_PLUGIN_DIR . '/axismundi-object-projections/tests/local-note-fixtures.php';
	ax_op_audit_remove_local_notes( $uris );
	foreach ( $users as $user ) { wp_delete_user( $user ); }
}
