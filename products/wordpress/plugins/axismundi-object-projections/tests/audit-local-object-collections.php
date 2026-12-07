<?php
/** Verify the canonical and legacy reads for an existing public C2S Object. */
defined( 'ABSPATH' ) || exit( 1 );

global $wpdb;
$uri = $args[0] ?? $wpdb->get_var( $wpdb->prepare(
	"SELECT o.object_uri FROM %i o WHERE o.object_status='active' AND o.publicly_readable=1
	 ORDER BY EXISTS(SELECT 1 FROM %i a WHERE a.object_uri_hash=o.object_uri_hash
	 AND a.activity_type='Like' AND a.reaction_key IS NULL AND a.effective_status='active') DESC, o.id DESC LIMIT 1",
	axismundi_op_local_objects_table(), axismundi_act_activities_table()
) );
$row = is_string( $uri ) ? axismundi_op_get_local_object( $uri ) : null;
if ( ! $row ) { WP_CLI::error( 'Provide an existing public local Object URI.' ); }
$document = axismundi_op_transform_local_body( new Axismundi_OP_Local_Source( $row ) );
$actor = axismundi_actors_get_by_uri( $row['authority_uri'] );
$collection_route = '/' . AXISMUNDI_AP_ID_NAMESPACE . '/collections/';
foreach ( array( 'replies', 'likes', 'shares' ) as $kind ) {
	$root = $document[ $kind ] ?? '';
	$path = Axismundi_Act_Collections::object_path( $row['local_uuid'], $kind );
	if ( ! $path || axismundi_ap_rest_url( $path ) !== $root ) { WP_CLI::error( "Invalid {$kind} UUID." ); }
	$uuid = basename( $path );
	$canonical = rest_do_request( new WP_REST_Request( 'GET', $collection_route . $uuid ) );
	$alias = new WP_REST_Request( 'GET', '/' . AXISMUNDI_AP_ID_NAMESPACE . '/objects/' . $kind );
	$alias->set_query_params( array( 'object' => $uri ) );
	$legacy = rest_do_request( $alias );
	if ( 200 !== $canonical->get_status() || 200 !== $legacy->get_status() ||
		$root !== ( $canonical->get_data()['id'] ?? null ) ||
		$root !== ( $legacy->get_data()['id'] ?? null ) ) {
		WP_CLI::error( "Canonical or legacy {$kind} read failed." );
	}
	if ( $actor instanceof Axismundi_Actor && $actor->is_local() ) {
		list( $status, $data ) = axismundi_op_proxy_dispatch( $collection_route . $uuid, array(), $actor );
		if ( 200 !== $status || $root !== ( $data['id'] ?? null ) ) { WP_CLI::error( "Proxy dispatch of {$kind} failed." ); }
	}
	if ( isset( $canonical->get_data()['first'] ) ) {
		$page = new WP_REST_Request( 'GET', $collection_route . $uuid );
		$page->set_query_params( array( 'page' => 1 ) );
		$response = rest_do_request( $page );
		if ( 200 !== $response->get_status() || $root !== ( $response->get_data()['partOf'] ?? null ) ) {
			WP_CLI::error( "Invalid {$kind} page." );
		}
		if ( 'replies' !== $kind ) {
			foreach ( $response->get_data()['orderedItems'] ?? array() as $member ) {
				if ( ( $member['object'] ?? null ) !== $uri || empty( $member['actor'] ) ||
					array_key_exists( 'bto', $member ) || array_key_exists( 'bcc', $member ) ) {
					WP_CLI::error( "Invalid public {$kind} member." );
				}
			}
		}
	}
	WP_CLI::log( "[PASS] {$kind} canonical and legacy reads" );
}
$preview = axismundi_op_liked_default_members( array( 'orderedItems' => array( $uri ) ), null )['orderedItems'][0];
foreach ( array( 'replies', 'likes', 'shares' ) as $kind ) {
	if ( ( $preview[ $kind ] ?? null ) !== $document[ $kind ] ) { WP_CLI::error( "Missing {$kind} in Liked preview." ); }
}
WP_CLI::success( 'Liked preview uses canonical collection IDs.' );
