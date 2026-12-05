<?php
/** Read-only dev audit of collection projections. */
defined( 'ABSPATH' ) || exit( 1 );

$actor = axismundi_actors_get_for_user( 1 );
if ( ! $actor || ! axismundi_op_actor_visible( $actor ) ) { throw new RuntimeException( 'A public local Actor for user 1 is required.' ); }
$id = $actor->get_uri();
$missing = 'https://example.invalid/uncached-member';
$page = array( 'id' => 'https://example.invalid/collection?page=1', 'type' => 'OrderedCollectionPage',
	'partOf' => 'https://example.invalid/collection', 'next' => 'https://example.invalid/collection?page=2',
	'totalItems' => 2, 'orderedItems' => array( $id, $missing ) );
$network = 0;
$watch = static function () use ( &$network ) {
	++$network;
	return new WP_Error( 'ax_audit_network', 'No HTTP is allowed during projection.' );
};
$previous_user = get_current_user_id();
$request = static function ( string $method, string $url, array $query = array(), array $form = array() ) : WP_REST_Response {
	$prefix = wp_parse_url( rest_url(), PHP_URL_PATH );
	$path = wp_parse_url( $url, PHP_URL_PATH );
	if ( ! is_string( $path ) || ! is_string( $prefix ) || ! str_starts_with( $path, $prefix ) ) {
		throw new RuntimeException( 'Expected a local REST URL.' );
	}
	$request = new WP_REST_Request( $method, '/' . substr( $path, strlen( $prefix ) ) );
	$request->set_query_params( $query );
	$request->set_body_params( $form );
	$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
	return rest_do_request( $request );
};
add_filter( 'pre_http_request', $watch );
try {
	$projected = axismundi_op_follow_item_projection( $page, 'name,icon,preferredUsername' );
	$member = $projected['orderedItems'][0] ?? null;
	if ( ! is_array( $member ) || $id !== ( $member['id'] ?? null ) || empty( $member['type'] )
		|| array_diff( array_keys( $member ), array( '@context', 'id', 'type', 'name', 'icon', 'preferredUsername' ) )
		|| $missing !== $projected['orderedItems'][1] || $page['id'] !== $projected['id'] || $page['partOf'] !== $projected['partOf']
		|| 2 !== $projected['totalItems'] || 2 !== count( $projected['orderedItems'] )
		|| ! str_contains( rawurldecode( $projected['next'] ), 'page=2&itemProperties=name,icon,preferredUsername' ) ) {
		throw new RuntimeException( 'Projection changed membership or navigation, or returned unexpected properties.' );
	}
	$error = axismundi_op_follow_item_projection( $page, 'noSuchAs2Term' );
	if ( ! is_wp_error( $error ) || 'ax_item_properties_unknown' !== $error->get_error_code() || 400 !== $error->get_error_data()['status'] ) {
		throw new RuntimeException( 'Unknown property was not rejected with 400.' );
	}
	wp_set_current_user( 1 );
	$unknown = array( 'itemProperties' => 'noSuchAs2Term' );
	$fields = array( 'itemProperties' => 'id,type' );
	$actor_raw = $request( 'GET', $id );
	$actor_query = $request( 'GET', $id, $unknown );
	$proxy = $actor_raw->get_data()['endpoints']['proxyUrl'] ?? '';
	$batch_url = rest_url( AXISMUNDI_AP_ID_NAMESPACE . '/objects' );
	$batch_args = array( 'ids' => $id, 'actor' => $id );
	foreach ( array(
		array( $actor_raw, $actor_query ),
		array( $request( 'GET', $batch_url, $batch_args ), $request( 'GET', $batch_url, $batch_args + $unknown ) ),
		array( $request( 'POST', $proxy, array(), array( 'id' => $id ) ), $request( 'POST', $proxy, $unknown, array( 'id' => $id ) + $fields ) ),
	) as list( $raw, $with_projection ) ) {
		if ( 200 !== $raw->get_status() || 200 !== $with_projection->get_status()
			|| wp_json_encode( $raw->get_data() ) !== wp_json_encode( $with_projection->get_data() ) ) {
			throw new RuntimeException( 'An unprojected resource reader changed its response.' );
		}
	}
	foreach ( array( 'following', 'followers' ) as $kind ) {
		$url = axismundi_op_actor_follow_collection_url( $actor, $kind );
		$r = $request( 'GET', $url );
		$bad = $request( 'GET', $url, $unknown );
		if ( 200 !== $r->get_status() || 400 !== $bad->get_status() || 'ax_item_properties_unknown' !== ( $bad->get_data()['code'] ?? null ) ) {
			throw new RuntimeException( 'The collection route did not enforce itemProperties.' );
		}
	}
	if ( $network ) { throw new RuntimeException( 'Projection attempted HTTP.' ); }
	echo "PASS: projection preserves membership and navigation; unknown terms rejected; zero HTTP requests.\n";
} finally {
	wp_set_current_user( $previous_user );
	remove_filter( 'pre_http_request', $watch );
}
