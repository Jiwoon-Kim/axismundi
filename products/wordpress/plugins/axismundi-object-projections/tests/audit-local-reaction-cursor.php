<?php
/** wp-env audit: Undo the last member of a page, then follow the original next link. */
defined( 'ABSPATH' ) || exit( 1 );

global $wpdb;
$uri = $wpdb->get_var( $wpdb->prepare(
	"SELECT object_uri FROM %i WHERE object_status='active' AND publicly_readable=1 ORDER BY id DESC LIMIT 1",
	axismundi_op_local_objects_table()
) );
$object = is_string( $uri ) ? axismundi_op_get_local_object( $uri ) : null;
if ( ! $object ) { WP_CLI::error( 'An existing public C2S Object is required.' ); }

$read_page = static function ( string $kind, array $query ) use ( $object ) : array {
	$path = Axismundi_Act_Collections::object_path( $object['local_uuid'], $kind );
	if ( ! $path ) { throw new RuntimeException( 'Collection UUID is missing.' ); }
	$request = new WP_REST_Request( 'GET', '/' . AXISMUNDI_AP_ID_NAMESPACE . $path );
	$request->set_query_params( $query );
	$response = rest_do_request( $request );
	if ( 200 !== $response->get_status() ) {
		throw new RuntimeException( "{$kind} page returned HTTP {$response->get_status()}." );
	}
	return $response->get_data();
};
$table = axismundi_act_activities_table();
$prefix = 'https://reaction-cursor.example/' . wp_generate_uuid4();
$public = array( 'https://www.w3.org/ns/activitystreams#Public' );
$insert = static function ( string $id, string $verb, string $actor, string $target ) use ( $wpdb, $table, $public ) : void {
	$time = '9998-01-01 00:00:00';
	$payload = wp_json_encode( array( 'id' => $id, 'type' => $verb, 'actor' => $actor, 'object' => $target, 'to' => $public ) );
	if ( false === $wpdb->insert( $table, array(
		'uuid' => wp_generate_uuid4(),
		'activity_uri' => $id, 'activity_uri_hash' => hash( 'sha256', $id ), 'activity_type' => $verb,
		'actor_uri' => $actor, 'actor_uri_hash' => hash( 'sha256', $actor ),
		'object_uri' => $target, 'object_uri_hash' => hash( 'sha256', $target ),
		'direction' => 'inbound', 'origin' => 'remote', 'has_public_audience' => 1,
		'audience_json' => wp_json_encode( array( 'to' => $public ) ),
		'payload_json' => $payload, 'payload_hash' => hash( 'sha256', $payload ),
		'published_at' => $time, 'created_at' => $time, 'updated_at' => $time,
	) ) ) { throw new RuntimeException( 'Could not insert an audit Activity.' ); }
};

// Resolve the collection UUIDs before starting the transaction; fixture rows never leave it.
foreach ( array( 'likes', 'shares' ) as $kind ) {
	if ( ! Axismundi_Act_Collections::object_path( $object['local_uuid'], $kind, true ) ) {
		WP_CLI::error( "Could not provision {$kind}." );
	}
}
if ( false === $wpdb->query( 'START TRANSACTION' ) ) { WP_CLI::error( 'Could not start audit transaction.' ); }
$error = null;
try {
	foreach ( array( 'likes' => 'Like', 'shares' => 'Announce' ) as $kind => $verb ) {
		for ( $i = 1; $i <= 52; ++$i ) {
			$insert( "{$prefix}/{$kind}/{$i}", $verb, "{$prefix}/actors/{$i}", $uri );
		}
		$first = $read_page( $kind, array( 'page' => 1 ) );
		if ( "{$prefix}/{$kind}/3" !== ( $first['orderedItems'][49]['id'] ?? null ) || empty( $first['next'] ) ) {
			throw new RuntimeException( "{$kind} did not return the expected 50-item first page." );
		}
		wp_parse_str( (string) wp_parse_url( $first['next'], PHP_URL_QUERY ), $next );
		$insert( "{$prefix}/{$kind}/undo", 'Undo', "{$prefix}/actors/3", "{$prefix}/{$kind}/3" );
		if ( ! axismundi_act_recompute_effectiveness( "{$prefix}/{$kind}/3" ) ) {
			throw new RuntimeException( "Could not undo the boundary {$verb}." );
		}
		$page = $read_page( $kind, $next );
		$expected = array( "{$prefix}/{$kind}/2", "{$prefix}/{$kind}/1" );
		$actual = array_column( $page['orderedItems'], 'id' );
		if ( $expected !== array_slice( $actual, 0, 2 ) || $first['totalItems'] - 1 !== $page['totalItems'] ) {
			throw new RuntimeException( "{$kind} lost its position or counted the undone Activity." );
		}
		WP_CLI::log( "[PASS] {$kind} continues after Undo removes the page boundary." );
	}
} catch ( Throwable $failure ) {
	$error = $failure->getMessage();
} finally {
	$wpdb->query( 'ROLLBACK' );
}
if ( null !== $error ) { WP_CLI::error( $error ); }
WP_CLI::success( 'Reaction cursors survive Undo.' );
