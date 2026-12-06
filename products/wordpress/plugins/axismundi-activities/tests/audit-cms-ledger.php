<?php
/** Dev-only: wp eval-file wp-content/plugins/axismundi-activities/tests/audit-cms-ledger.php <admin-user-id> <remote-identity-id>. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }
global $wpdb;

$actor = axismundi_actors_get_for_user( (int) ( $args[0] ?? 0 ) );
$remote_actor = axismundi_actors_get_by_identity( (int) ( $args[1] ?? 0 ) );
wp_set_current_user( (int) ( $args[0] ?? 0 ) );
if ( ! $actor || ! current_user_can( 'manage_options' ) || ! $remote_actor || $remote_actor->is_local() ) { throw new RuntimeException( 'Supply an administrator with an authorized Actor and a cached remote Actor identity.' ); }
$check = static function ( $ok, $label ) {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	echo "PASS: $label\n";
};
$base = '/' . AXISMUNDI_AP_ID_NAMESPACE;
$route = $base . '/actors/' . $actor->get_uuid() . '/outbox';
$token = wp_generate_uuid4();
$activities = array();
$objects = array();
$read = static function ( $route, $params = array() ) {
	$request = new WP_REST_Request( 'GET', $route );
	$request->set_query_params( $params );
	return rest_do_request( $request );
};
// Audit local delivery only, even if this fixture Actor has remote followers.
add_filter( 'pre_http_request', static fn() => new WP_Error( 'audit_network_disabled', 'External HTTP is disabled during the audit.' ) );
try {
	$invalid = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE uuid IS NULL OR origin IS NULL OR NOT ((origin='local' AND local_uuid <=> uuid) OR (origin='remote' AND local_uuid IS NULL))", axismundi_act_activities_table() ) );
	$check( '0' === (string) $invalid, 'All Activity rows satisfy the origin and UUID invariant' );
	$check( 404 === $read( $base . '/activities' )->get_status(), 'Context-free ledger root is still 404' );
	$followers = axismundi_op_actor_followers_url( $actor );
	$check( '' !== $followers, 'Actor advertises a Followers collection' );
	foreach ( array( $actor->get_uri(), 'https://www.w3.org/ns/activitystreams#Public', $followers ) as $i => $recipient ) {
		$post = static function () use ( $route, $actor, $recipient, $token, $i ) {
			$request = new WP_REST_Request( 'POST', $route );
			$request->set_header( 'Content-Type', 'application/ld+json; profile="https://www.w3.org/ns/activitystreams"' );
			$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
			$request->set_header( 'Idempotency-Key', $token . '-' . $i );
			$request->set_body( wp_json_encode( array(
				'@context' => 'https://www.w3.org/ns/activitystreams',
				'type' => 'Create', 'actor' => $actor->get_uri(), 'to' => array( $recipient ),
				'bcc' => 0 === $i ? array( $recipient ) : array(),
				'object' => array( 'type' => 'Note', 'content' => 'CMS ledger audit ' . $token ),
			) ) );
			return rest_do_request( $request );
		};
		$result = $post();
		$check( 201 === $result->get_status(), 'C2S Create ' . $i . ': ' . wp_json_encode( $result->get_status() === 201 ? array() : $result->get_data() ) );
		$uri = $result->get_headers()['Location'];
		$activities[] = $uri;
		$objects[] = $result->get_data()['object'];
		$activity = axismundi_act_get( $uri );
		$again = $post();
		$check( $uri === ( $again->get_headers()['Location'] ?? '' ), 'Idempotent Outbox retry ' . $i );
		$receipts = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE activity_id=%d AND actor_identity_id=%d', axismundi_act_inbox_table(), $activity->get_id(), $actor->get_identity_id() ) );
		$check( ( 0 === $i ? 1 : 0 ) === (int) $receipts, 'Self Inbox receipt count ' . $i . ': ' . $receipts );
		$row = $read( $base . '/activities', array( 'context' => 'edit', 'actor' => $actor->get_uuid(), 'collection' => 'outbox', 'origin' => 'local', 'object' => end( $objects ) ) );
		$check( 200 === $row->get_status() && array( $uri ) === array_column( $row->get_data(), 'id' ), 'One local ledger row in Outbox ' . $i );
		if ( 0 === $i ) {
			$uuid = $row->get_data()[0]['uuid'];
			$private_uuid = $uuid;
			$detail = $read( $base . '/activities/' . $uuid, array( 'context' => 'edit' ) );
			$check( 200 === $detail->get_status() && $uri === $detail->get_data()['id'], 'CMS detail uses the ledger UUID' );
			$inbox = $read( $base . '/activities', array( 'context' => 'edit', 'actor' => $actor->get_uuid(), 'collection' => 'inbox', 'origin' => 'local', 'object' => end( $objects ) ) );
			$check( 200 === $inbox->get_status() && array( $uuid ) === array_column( $inbox->get_data(), 'uuid' ), 'Local Inbox and Outbox refer to the same ledger row' );
			$summary = $inbox->get_data()[0];
			$check( array( 'outbox' => 1, 'inbox' => 1 ) === $summary['collection_counts']
				&& array( 'outbox', 'inbox' ) === array_column( $summary['collections'], 'kind' )
				&& array( $actor->get_uuid() ) === array_unique( array_column( $summary['collections'], 'actor' ) )
				&& ! array_key_exists( 'payload', $summary ), 'Actor-scoped list includes only that Actor two memberships and no payload' );
			$check( array( $actor->get_uri() ) === $detail->get_data()['audience']['bcc'], 'Administrator sees top-level blind addresses' );
		}
	}
	$remote = $remote_actor->get_uri() . '/audit-activities/' . $token;
	$remote_object = $remote_actor->get_uri() . '/audit-objects/' . $token;
	$activities[] = $remote;
	$record = axismundi_act_record_activity( array(
		'id' => $remote, 'type' => 'Create', 'actor' => $remote_actor->get_uri(),
		'object' => array( 'id' => $remote_object, 'type' => 'Note', 'bcc' => 'https://example.test/blind' ),
		'to' => array( $actor->get_uri() ),
	), 'inbound', array( $actor->get_identity_id() ), 'actor' );
	$check( $record instanceof Axismundi_Activity && null === $record->get_local_uuid(), 'Inbound record has no local AP UUID: ' . ( is_wp_error( $record ) ? $record->get_error_code() : '' ) );
	$remote_inbox = $read( $base . '/activities', array( 'context' => 'edit', 'actor' => $actor->get_uuid(), 'collection' => 'inbox', 'origin' => 'remote', 'object' => $remote_object ) );
	$check( 200 === $remote_inbox->get_status() && array( $remote ) === array_column( $remote_inbox->get_data(), 'id' ), 'Remote origin and local Inbox membership are independent' );
	$remote_uuid = $remote_inbox->get_data()[0]['uuid'];
	$check( wp_is_uuid( $remote_uuid, 4 ) && 404 === $read( $base . '/activities/' . $remote_uuid )->get_status(), 'Remote ledger UUID is valid but never serves an AP document' );
	$remote_detail = $read( $base . '/activities/' . $remote_uuid, array( 'context' => 'edit' ) );
	$check( 200 === $remote_detail->get_status() && $remote === $remote_detail->get_data()['id']
		&& ! isset( $remote_detail->get_data()['_links']['alternate'] )
		&& 'https://example.test/blind' === ( $remote_detail->get_data()['payload']['object']['bcc'] ?? null ), 'Administrator sees the unmodified remote snapshot, without a local AP alternate' );
	$large_object = $remote_object . '/large';
	for ( $i = 0; $i < 25; ++$i ) {
		$id = $remote . '/large/' . $i;
		$activities[] = $id;
		$record = axismundi_act_record_activity( array(
			'id' => $id, 'type' => 'Create', 'actor' => $remote_actor->get_uri(),
			'object' => array( 'id' => $large_object, 'type' => 'Note', 'content' => str_repeat( 'x', AXISMUNDI_ACT_PAYLOAD_MAX - 1024 ) ),
			'to' => array( $actor->get_uri() ),
		), 'inbound', array( $actor->get_identity_id() ), 'actor' );
		$check( $record instanceof Axismundi_Activity && strlen( wp_json_encode( $record->get_payload() ) ) > AXISMUNDI_ACT_PAYLOAD_MAX - 1024, 'Large fixture stored: ' . $i );
	}
	$large = $read( $base . '/activities', array( 'context' => 'edit', 'object' => $large_object, 'per_page' => 25 ) );
	$bytes = strlen( wp_json_encode( $large->get_data() ) );
	$check( 200 === $large->get_status() && 25 === count( $large->get_data() )
		&& $bytes < 64 * 1024, '25 large rows produce a small list response: ' . $bytes . ' bytes' );
	foreach ( $large->get_data() as $summary ) {
		if ( array_key_exists( 'payload', $summary ) || array_key_exists( 'collections', $summary ) || array( 'outbox' => 0, 'inbox' => 1 ) !== $summary['collection_counts'] ) {
			throw new RuntimeException( 'Unscoped list must include only collection counts.' );
		}
	}
	$large_detail = $read( $base . '/activities/' . $large->get_data()[0]['uuid'], array( 'context' => 'edit' ) );
	$check( 200 === $large_detail->get_status() && AXISMUNDI_ACT_PAYLOAD_MAX - 1024 === strlen( $large_detail->get_data()['payload']['object']['content'] ?? '' ), 'Detail retains the full large content' );
	$without_admin = static function ( $caps ) {
		unset( $caps['manage_options'] );
		return $caps;
	};
	add_filter( 'user_has_cap', $without_admin );
	$check( ! current_user_can( 'manage_options' ) && axismundi_actors_can_act_as( $actor, get_current_user_id() ), 'Actor authority without administrator access' );
	$check( 200 === $read( $base . '/activities/' . $private_uuid, array( 'context' => 'edit' ) )->get_status()
		&& 200 === $read( $base . '/activities/' . $remote_uuid, array( 'context' => 'edit' ) )->get_status(), 'Actor authority grants private Outbox and Inbox reads' );
	$own = $read( $base . '/activities/' . $private_uuid, array( 'context' => 'edit' ) )->get_data();
	$inbox = $read( $base . '/activities/' . $remote_uuid, array( 'context' => 'edit' ) )->get_data();
	$check( array( $actor->get_uri() ) === ( $own['audience']['bcc'] ?? null ) && isset( $own['payload']['bcc'] ), 'Non-admin sender sees own blind recipients' );
	$check( ! isset( $inbox['audience']['bcc'] ) && ! isset( $inbox['payload']['object']['bcc'] ), 'Inbox receipt does not grant blind recipient disclosure' );
	remove_filter( 'user_has_cap', $without_admin );
	wp_set_current_user( 0 );
	$view = $read( $base . '/activities', array( 'context' => 'view', 'object' => $objects[0] ) );
	$check( 200 === $view->get_status() && array() === $view->get_data(), 'Anonymous view does not disclose the private self-addressed row' );
	$public = $read( $base . '/activities', array( 'context' => 'view', 'object' => $objects[1] ) );
	$check( 200 === $public->get_status() && array( $activities[1] ) === array_column( $public->get_data(), 'id' ), 'Anonymous view includes the public Outbox row' );
	$public_uuid = $public->get_data()[0]['uuid'];
	$ap = $read( $base . '/activities/' . $public_uuid );
	$check( 200 === $ap->get_status() && $ap->get_data() === axismundi_op_read_activity_jsonld( $activities[1] ), 'Context-free local response is the original AP snapshot' );
	$deny = static fn( $payload, $candidate ) => $activities[1] === $candidate->get_uri() ? null : $payload;
	add_filter( 'axismundi_act_public_outbox_payload', $deny, 999, 2 );
	$filtered = $read( $base . '/activities', array( 'context' => 'view', 'object' => $objects[1] ) );
	$check( 200 === $filtered->get_status() && array() === $filtered->get_data()
		&& 0 === (int) $filtered->get_headers()['X-WP-Total']
		&& 404 === $read( $base . '/activities/' . $public_uuid, array( 'context' => 'view' ) )->get_status(), 'Outbox exclusion hides an addressed-public row before counting and in detail' );
	remove_filter( 'axismundi_act_public_outbox_payload', $deny, 999 );
	$check( 403 === $read( $base . '/activities', array( 'context' => 'view', 'actor' => $actor->get_uuid(), 'collection' => 'inbox' ) )->get_status(), 'Anonymous Inbox selector cannot read private receipts' );
	$check( 404 === $read( $base . '/activities/' . $remote_uuid, array( 'context' => 'view' ) )->get_status(), 'Anonymous detail cannot probe a private remote record' );
} finally {
	foreach ( $activities as $uri ) {
		$activity = axismundi_act_get( $uri );
		if ( $activity ) { $wpdb->delete( axismundi_act_inbox_table(), array( 'activity_id' => $activity->get_id() ) ); }
		$wpdb->delete( axismundi_act_activities_table(), array( 'activity_uri' => $uri ) );
	}
	foreach ( $objects as $uri ) {
		foreach ( array( axismundi_op_local_objects_table() => 'object_uri', axismundi_op_objects_table() => 'canonical_uri', axismundi_op_object_relations_table() => 'source_object_uri', axismundi_op_object_mentions_table() => 'source_object_uri', axismundi_op_tag_references_table() => 'source_uri', axismundi_op_term_usage_table() => 'source_uri', axismundi_op_thread_edges_table() => 'child_uri' ) as $table => $column ) {
			$wpdb->delete( $table, array( $column => $uri ) );
		}
		$wpdb->delete( axismundi_op_object_index_table(), array( 'object_uri_hash' => hash( 'sha256', $uri ) ) );
	}
}
