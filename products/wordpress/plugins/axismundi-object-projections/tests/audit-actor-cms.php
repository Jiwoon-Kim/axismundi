<?php
/** Development audit for the explicit CMS representation and Actor import. */
defined( 'ABSPATH' ) || exit( 1 );

global $wpdb;
$previous_user = get_current_user_id();
$admin = (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 0 );
$route = '/axismundi/activitypub/actors';
$send = static function ( string $method, string $path, array $query = array(), ?string $resource = null ) : WP_REST_Response {
	$request = new WP_REST_Request( $method, $path );
	$request->set_query_params( $query );
	if ( null !== $resource ) {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( array( 'resource' => $resource ) ) );
	}
	return rest_do_request( $request );
};
$checks = 0;
$assert = static function ( bool $pass, string $label ) use ( &$checks ) : void {
	if ( ! $pass ) { throw new RuntimeException( 'FAIL: ' . $label ); }
	++$checks;
	echo "PASS: {$label}\n";
};
$uri = 'https://example.com/actor-cms-audit/' . wp_generate_uuid4();
$name = 'Actor CMS audit';
$instance_before = axismundi_actors_get_instance( 'example.com' );
$mock = static function ( $preempt, $args, $url ) use ( $uri, &$name ) {
	if ( $uri !== $url ) { return new WP_Error( 'audit_no_network', 'Only the fixture Actor is available.' ); }
	return array(
		'headers' => array( 'content-type' => 'application/activity+json' ),
		'response' => array( 'code' => 200 ),
		'body' => wp_json_encode( array(
			'@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $uri, 'type' => 'Person', 'name' => $name,
			'inbox' => $uri . '/inbox', 'outbox' => $uri . '/outbox',
		) ),
	);
};
try {
	wp_set_current_user( $admin );
	$assert( current_user_can( 'manage_options' ), 'A local WordPress administrator is available' );
	$request = new WP_REST_Request( 'GET', $route );
	$baseline = axismundi_op_application_actor_collection( $request );
	$plain = rest_do_request( $request );
	$assert( $baseline instanceof WP_REST_Response && $baseline->get_headers() === $plain->get_headers()
		&& wp_json_encode( $baseline->get_data() ) === wp_json_encode( $plain->get_data() ), 'No-context Actor directory body and headers match the legacy AP builder' );
	$local = $send( 'GET', $route, array( 'context' => 'view', 'origin' => 'local', 'per_page' => 1 ) );
	$local_row = $local->get_data()[0] ?? array();
	$assert( 200 === $local->get_status() && ! empty( $local_row['uuid'] )
		&& ( $local->get_headers()['X-WP-Total'] ?? 0 ) === ( $local->get_headers()['X-WP-TotalPages'] ?? null ), 'CMS array is paginated with WordPress count headers' );
	$actor = axismundi_actors_get_by_uuid( $local_row['uuid'] );
	$baseline = Axismundi_OP_Staged_AP_Resources::response( axismundi_op_application_actor_document( $actor ) );
	$plain = $send( 'GET', $route . '/' . $local_row['uuid'] );
	$assert( $baseline->get_headers() === $plain->get_headers() && wp_json_encode( $baseline->get_data() ) === wp_json_encode( $plain->get_data() ), 'No-context local detail body and headers match the legacy AP builder' );
	$assert( 400 === $send( 'GET', $route, array( 'context' => 'view', 'cursor' => '1' ) )->get_status()
		&& 400 === $send( 'GET', $route, array( 'context' => 'edit', 'ids' => $actor->get_uri() ) )->get_status(), 'CMS mode rejects legacy selectors' );
	add_filter( 'pre_http_request', $mock, 10, 3 );
	$local_import = $send( 'POST', $route, array(), $actor->get_uri() );
	$assert( 200 === $local_import->get_status() && $actor->get_uuid() === $local_import->get_data()['uuid'], 'Import of a local Actor returns its existing row' );
	$created = $send( 'POST', $route, array(), $uri );
	$row = $created->get_data();
	$assert( 201 === $created->get_status() && $uri === ( $row['id'] ?? null )
		&& ! empty( $row['identity_id'] ) && ! empty( $created->get_headers()['Location'] ), 'New remote import returns 201 and its ledger Location' );
	$detail = $route . '/' . $row['uuid'];
	$name = 'Actor CMS refreshed';
	$again = $send( 'POST', $route, array(), $uri );
	$assert( 200 === $again->get_status() && $row['uuid'] === $again->get_data()['uuid'] && $row['id'] === $again->get_data()['id']
		&& $row['identity_id'] === $again->get_data()['identity_id'] && $name === $again->get_data()['name'], 'Refresh keeps UUID, IRI and row while updating the snapshot' );
	$assert( 404 === $send( 'GET', $detail )->get_status() && 200 === $send( 'GET', $detail, array( 'context' => 'view' ) )->get_status(), 'Remote UUID is a CMS row, not an AP document' );
	$found = $send( 'GET', $route, array( 'context' => 'view', 'origin' => 'remote', 'type' => 'Person', 'search' => $name ) );
	$assert( 1 === ( $found->get_headers()['X-WP-Total'] ?? null ) && $uri === $found->get_data()[0]['id'], 'Search, origin and type use the same result set and count' );
	$wpdb->update( axismundi_actors_actors_table(), array( 'status' => 'disabled' ), array( 'id' => $row['identity_id'] ) );
	$assert( 404 === $send( 'GET', $detail, array( 'context' => 'view' ) )->get_status() && 200 === $send( 'GET', $detail, array( 'context' => 'edit' ) )->get_status(), 'Disabled rows are edit-only' );
	wp_set_current_user( 0 );
	$denied = $send( 'GET', $route, array( 'context' => 'edit' ) );
	$assert( 401 === $denied->get_status() && 'rest_forbidden_context' === $denied->get_data()['code']
		&& 401 === $send( 'POST', $route, array(), $uri )->get_status(), 'Anonymous edit and import are denied by WordPress' );
} finally {
	remove_filter( 'pre_http_request', $mock, 10 );
	if ( $fixture = axismundi_actors_get_by_uri( $uri ) ) {
		$id = $fixture->get_identity_id();
		foreach ( array( axismundi_actors_addresses_table(), axismundi_actors_endpoints_table(), axismundi_actors_fetch_state_table(), axismundi_actors_keys_table(), axismundi_actors_asset_cache_table() ) as $table ) {
			$wpdb->delete( $table, array( 'identity_id' => $id ) );
		}
		$wpdb->delete( axismundi_actors_meta_table(), array( 'actor_id' => $id ) );
		$wpdb->delete( axismundi_actors_actors_table(), array( 'id' => $id ) );
	}
	if ( ! $instance_before ) {
		$wpdb->delete( axismundi_actors_instances_table(), array( 'host_hash' => axismundi_actors_host_hash( 'example.com' ) ) );
	}
	wp_set_current_user( $previous_user );
}
echo "PASS: {$checks} checks\n";
