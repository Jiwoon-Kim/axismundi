<?php
/** Dev-only: wp eval-file wp-content/plugins/axismundi-object-projections/tests/audit-objects-cms-list-bounds.php <admin> <reader>. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }
global $wpdb;
$previous = get_current_user_id();
$admin = (int) ( $args[0] ?? 0 );
$reader = (int) ( $args[1] ?? 0 );
$authority = array_values( axismundi_actors_acting_actor_options( $admin ) )[0] ?? null;
$recipient = array_values( axismundi_actors_acting_actor_options( $reader ) )[0] ?? null;
$check = static function ( bool $ok, string $label ) : void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	echo "PASS: $label\n";
};
if ( ! $authority || ! $recipient || ! user_can( $admin, 'manage_options' ) || user_can( $reader, 'manage_options' )
	|| axismundi_actors_can_act_as( $authority, $reader ) ) { throw new RuntimeException( 'Supply an admin and a non-admin with separate acting Actors.' ); }
$public = 'https://www.w3.org/ns/activitystreams#Public';
$tag = wp_generate_uuid4();
$coauthor = 'https://cms-list.example/actors/' . $tag;
$summary = '<p>' . str_repeat( 's', 800000 ) . '</p>';
$name = '<b>' . str_repeat( 'n', 1000 ) . '</b>';
$request = static function ( int $user, string $route, array $filters ) : WP_REST_Response {
	wp_set_current_user( $user );
	$wp_request = new WP_REST_Request( 'GET', $route );
	$wp_request->set_query_params( $filters );
	return rest_do_request( $wp_request );
};
$bounded = static function ( WP_REST_Response $response, string $label ) use ( $check ) {
	$rows = $response->get_data();
	$bytes = strlen( wp_json_encode( $rows ) );
	$check( 200 === $response->get_status() && $bytes < 8 * 1024 * 1024 && 20 === count( $rows ), "$label: $bytes bytes for 20 rows" );
	foreach ( $rows as $row ) {
		if ( strlen( $row['name'] ) !== 200 || strlen( $row['summary'] ) !== 300
			|| str_contains( $row['name'] . $row['summary'], '<' ) || array_key_exists( 'document', $row ) ) {
			throw new RuntimeException( 'List previews must be bounded plain text without original document.' );
		}
	}
};
$deny = static fn() => new WP_Error( 'audit_no_http', 'No external HTTP during this audit.' );
add_filter( 'pre_http_request', $deny );
$check( false !== $wpdb->query( 'START TRANSACTION' ), 'Local fixture transaction started' );
try {
	$uris = array();
	for ( $i = 0; $i < 20; ++$i ) {
		$uuid = wp_generate_uuid4();
		$uri = axismundi_op_local_object_uri( $uuid );
		$uris[] = $uri;
		$row = axismundi_op_write_local_object( array(
			'id' => $uri, 'type' => 'Note', 'attributedTo' => array( $authority->get_uri(), $coauthor ),
			'to' => array( 0 === $i ? $recipient->get_uri() : $public ), 'name' => $name, 'summary' => $summary,
		), $uuid, $authority->get_uri() );
		if ( ! is_array( $row ) ) { throw new RuntimeException( $row->get_error_message() ); }
	}
	$route = '/' . AXISMUNDI_AP_ID_NAMESPACE . '/objects';
	$response = $request( $reader, $route, array( 'context' => 'view', 'attributedTo' => $coauthor, 'per_page' => '100' ) );
	$bounded( $response, 'Local Objects view' );
	$check( array_reverse( $uris ) === array_column( $response->get_data(), 'id' ), 'Non-admin sees other authority public objects and the object addressed to their Actor' );
	$visible = $request( $reader, $route, array( 'context' => 'view', 'attributedTo' => $authority->get_uri(), 'per_page' => '100' ) );
	$check( 200 === $visible->get_status() && in_array( $uris[0], array_column( $visible->get_data(), 'id' ), true ), 'Filtering by the other authority retains visible objects' );
	$own_only = $request( $reader, $route, array( 'context' => 'edit', 'attributedTo' => $coauthor ) );
	$check( 200 === $own_only->get_status() && array() === $own_only->get_data(), 'The existing edit list stays authority-only' );
	$detail = $request( $admin, $route . '/' . $uuid, array( 'context' => 'edit' ) );
	$check( 200 === $detail->get_status() && $summary === $detail->get_data()['document']->summary, 'Local detail keeps the complete original summary' );
} finally {
	$wpdb->query( 'ROLLBACK' );
	wp_set_current_user( $previous );
	remove_filter( 'pre_http_request', $deny );
}

// Fixture writes bypass the remote recorder because that recorder owns a separate transaction.
$check( false !== $wpdb->query( 'START TRANSACTION' ), 'Remote fixture transaction started' );
try {
	$uuid = '';
	for ( $i = 0; $i < 20; ++$i ) {
		$uuid = wp_generate_uuid4();
		$uri = 'https://cms-list.example/objects/' . $tag . '/' . $i;
		$doc = array( 'id' => $uri, 'type' => 'Note', 'attributedTo' => $coauthor, 'to' => array( $public ), 'name' => $name, 'summary' => $summary );
		$json = wp_json_encode( $doc );
		$now = current_time( 'mysql', true );
		$ok = $wpdb->insert( axismundi_op_remote_objects_table(), array(
			'uuid' => $uuid, 'object_uri' => $uri, 'object_uri_hash' => hash( 'sha256', $uri ), 'object_type' => 'Note',
			'attributed_to_uri' => $coauthor, 'attributed_to_uri_hash' => hash( 'sha256', $coauthor ),
			'payload_json' => $json, 'payload_hash' => hash( 'sha256', $json ), 'created_at' => $now, 'updated_at' => $now,
		) );
		if ( 1 !== $ok ) { throw new RuntimeException( 'Could not insert remote list fixture.' ); }
	}
	$route = '/' . AXISMUNDI_AP_API_NAMESPACE . '/remote-objects';
	$bounded( $request( $admin, $route, array( 'context' => 'edit', 'attributedTo' => $coauthor, 'per_page' => '100' ) ), 'Remote Objects edit list' );
	$detail = $request( $admin, $route . '/' . $uuid, array( 'context' => 'edit' ) );
	$check( 200 === $detail->get_status() && $summary === $detail->get_data()['document']->summary, 'Remote detail keeps the complete original summary' );
} finally {
	$wpdb->query( 'ROLLBACK' );
	wp_set_current_user( $previous );
}
