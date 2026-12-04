<?php
/** Dev-only audit: wp eval-file wp-content/plugins/axismundi-activities/tests/audit-c2s-embedded-references.php <user-id>. */
defined( 'ABSPATH' ) || exit( 1 );
global $wpdb;

if ( 'local' !== wp_get_environment_type() && 'development' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Use a local development instance.' );
}
$user = (int) ( $args[0] ?? 0 );
$actor = axismundi_actors_get_for_user( $user );
if ( ! $actor instanceof Axismundi_Actor || true !== axismundi_act_outbox_authorize( $user, $actor ) ) {
	throw new RuntimeException( 'Supply a user with an existing authorized Actor.' );
}
$check = static function ( bool $ok, string $label ) : void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	echo "PASS: $label\n";
};
$previous_user = get_current_user_id();
$activity_uris = array();
$object_uri = '';
$actor_uri = $actor->get_uri();
$embedded = array( 'type' => 'Person', 'id' => $actor_uri, 'inbox' => 'https://example.test/ignored' );
$token = wp_generate_uuid4();
$route = '/' . AXISMUNDI_AP_ID_NAMESPACE . '/actors/' . $actor->get_uuid() . '/outbox';
$post = static function ( array $payload, int $expected, string $key = '' ) use ( $route, &$activity_uris ) : WP_REST_Response {
	$request = new WP_REST_Request( 'POST', $route );
	$request->set_header( 'Content-Type', 'application/ld+json; profile="https://www.w3.org/ns/activitystreams"' );
	$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
	if ( '' !== $key ) { $request->set_header( 'Idempotency-Key', $key ); }
	$request->set_body( wp_json_encode( array_merge( array( '@context' => 'https://www.w3.org/ns/activitystreams' ), $payload ) ) );
	$response = rest_do_request( $request );
	$uri = $response->get_headers()['Location'] ?? '';
	if ( '' !== $uri ) { $activity_uris[$uri] = true; }
	if ( $expected !== $response->get_status() ) {
		throw new RuntimeException( sprintf( '%s: expected %s, got %s %s', $payload['type'], $expected, $response->get_status(), wp_json_encode( $response->get_data() ) ) );
	}
	return $response;
};
try {
	wp_set_current_user( $user );
	$create = array( 'type' => 'Create', 'actor' => $embedded, 'object' => array( 'type' => 'Note', 'content' => 'C2S reference audit ' . $token ) );
	$created = $post( $create, 201, $token . '-note' );
	$object_uri = $created->get_data()['object'] ?? '';
	$activity = axismundi_act_get( $created->get_headers()['Location'] );
	$check( $activity instanceof Axismundi_Activity && $actor_uri === ( $activity->get_payload()['actor'] ?? null )
		&& '' !== $object_uri, 'Embedded actor creates a Note and only its IRI is stored' );
	$again = $post( array_replace( $create, array( 'actor' => $actor_uri ) ), 200, $token . '-note' );
	$check( $created->get_headers()['Location'] === $again->get_headers()['Location'], 'String and embedded actor share Create replay' );
	$post( array_replace( $create, array( 'actor' => array( 'id' => 'https://example.test/other', 'href' => $actor_uri ) ) ), 403 );
	$post( array_replace( $create, array( 'actor' => array( $actor_uri ) ) ), 403 );
	$check( true, 'A different embedded actor and a list of actors are rejected' );
	$reference = $post( array_replace( $create, array( 'object' => 'https://example.test/missing/' . $token ) ), 404 );
	$check( 'ax_c2s_reference_source' === ( $reference->get_data()['code'] ?? '' ), 'Referenced Create accepts the embedded actor but still requires an existing local source' );

	$like = array( 'type' => 'Like', 'actor' => $actor_uri, 'object' => array( 'type' => 'Note', 'id' => $object_uri ) );
	$post( array_replace( $like, array( 'object' => array( $object_uri ) ) ), 400 );
	$post( array_replace( $like, array( 'object' => array( 'id' => '', 'href' => $object_uri ) ) ), 400 );
	$inserted = $post( $like, 201, $token . '-like' );
	$like_uri = $inserted->get_headers()['Location'];
	$record = axismundi_act_get( $like_uri );
	$check( $record instanceof Axismundi_Activity && $object_uri === ( $record->get_payload()['object'] ?? null ), 'Like embeds resolve to a stored object IRI' );
	$retry = $post( array_replace( $like, array( 'actor' => $embedded, 'object' => $object_uri ) ), 201, $token . '-like' );
	$check( $like_uri === $retry->get_headers()['Location'], 'Like replay preserves the original Location across forms' );
	$undo = array( 'type' => 'Undo', 'actor' => $embedded, 'object' => array( 'type' => 'Like', 'id' => $like_uri ) );
	$undone = $post( $undo, 201 );
	$undo_record = axismundi_act_get( $undone->get_headers()['Location'] );
	$check( $undo_record instanceof Axismundi_Activity && $like_uri === ( $undo_record->get_payload()['object'] ?? null ), 'Embedded Undo target is stored as the Like IRI' );
	$link_like = $post( array_replace( $like, array( 'object' => array( 'type' => 'Link', 'id' => $object_uri . '#link', 'href' => $object_uri ) ) ), 201 );
	$link_record = axismundi_act_get( $link_like->get_headers()['Location'] );
	$check( $link_record instanceof Axismundi_Activity && $object_uri === ( $link_record->get_payload()['object'] ?? null ), 'Link href, not the Link id, resolves to the stored object IRI' );
	$post( array_replace( $undo, array( 'actor' => $actor_uri, 'object' => $link_like->get_headers()['Location'] ) ), 201 );
	$check( true, 'String Undo still succeeds' );
} finally {
	wp_set_current_user( $previous_user );
	foreach ( array_reverse( array_keys( $activity_uris ) ) as $uri ) {
		$row = axismundi_act_get( $uri );
		if ( $row instanceof Axismundi_Activity ) { $wpdb->delete( axismundi_act_inbox_table(), array( 'activity_id' => $row->get_id() ) ); }
		$wpdb->delete( axismundi_act_activities_table(), array( 'activity_uri' => $uri ) );
	}
	if ( '' !== $object_uri ) {
		foreach ( array( axismundi_op_local_objects_table() => 'object_uri', axismundi_op_objects_table() => 'canonical_uri', axismundi_op_object_relations_table() => 'source_object_uri', axismundi_op_object_mentions_table() => 'source_object_uri', axismundi_op_tag_references_table() => 'source_uri', axismundi_op_term_usage_table() => 'source_uri', axismundi_op_thread_edges_table() => 'child_uri' ) as $table => $column ) {
			$wpdb->delete( $table, array( $column => $object_uri ) );
		}
		$wpdb->delete( axismundi_op_object_index_table(), array( 'object_uri_hash' => hash( 'sha256', $object_uri ) ) );
	}
}
