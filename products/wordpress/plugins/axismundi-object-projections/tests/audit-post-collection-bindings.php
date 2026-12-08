<?php
/** Dev-only: wp eval-file this file <acting-user-id> <cached-remote-actor-id>. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }

global $wpdb;
$user = (int) ( $args[0] ?? 0 );
$viewer = array_values( axismundi_actors_acting_actor_options( $user ) )[0] ?? null;
$remote = axismundi_actors_get_by_identity( (int) ( $args[1] ?? 0 ) );
if ( ! $viewer || ! $remote || $remote->is_local() ) { throw new RuntimeException( 'Supply an acting user and a cached remote Actor.' ); }
$assert = static function ( bool $ok, string $label ) : void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	echo "PASS: $label\n";
};
$read = static function ( string $path, array $query = array() ) {
	$request = new WP_REST_Request( 'GET', '/' . AXISMUNDI_AP_ID_NAMESPACE . $path );
	$request->set_query_params( $query );
	return rest_do_request( $request );
};
$block = static fn() => new WP_Error( 'audit_no_http', 'No HTTP during this audit.' );
add_filter( 'pre_http_request', $block, PHP_INT_MAX );

foreach ( array( 'post', 'attachment' ) as $type ) {
	$public = 'post' === $type ? 'publish' : 'inherit';
	$id = wp_insert_post( array(
		'post_type' => $type, 'post_status' => $public, 'post_author' => $user,
		'post_title' => 'Collection binding audit', 'post_content' => 'Audit fixture',
		'post_mime_type' => 'attachment' === $type ? 'image/jpeg' : '',
	) );
	$activity_uri = $remote->get_uri() . '/audit-' . wp_generate_uuid4();
	try {
		if ( 'attachment' === $type ) { update_post_meta( $id, '_wp_attached_file', 'probe/collection-binding.jpg' ); }
		$doc = axismundi_op_transform_object( get_post( $id ) );
		$assert( is_array( $doc ) && ! empty( $doc['likes'] ) && ! empty( $doc['shares'] ), "$type advertises both collections" );
		$paths = array();
		foreach ( array( 'likes', 'shares' ) as $kind ) {
			$paths[ $kind ] = '/collections/' . basename( $doc[ $kind ] );
			$root = $read( $paths[ $kind ] );
			$alias = $read( '/objects/' . $kind, array( 'object' => $doc['id'] ) );
			$assert( 200 === $root->get_status() && $doc[ $kind ] === $root->get_data()['id']
				&& $root->get_data() === $alias->get_data(), "$type $kind canonical and alias agree" );
		}
		wp_set_current_user( $user );
		$proxy = new WP_REST_Request( 'POST', '/' . AXISMUNDI_AP_API_NAMESPACE . '/proxy/' . $viewer->get_uuid() );
		$proxy->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
		$proxy->set_header( 'Content-Type', 'application/x-www-form-urlencoded' );
		$proxy->set_body_params( array( 'id' => $doc['likes'] ) );
		$proxied = rest_do_request( $proxy );
		$assert( 200 === $proxied->get_status(), "$type canonical likes reads through proxy (HTTP " . $proxied->get_status() . ')' );
		wp_set_current_user( 0 );

		// Fail the actual row deletion after the pre-delete action has captured the binding.
		$fail_delete = static function ( string $sql ) use ( $wpdb ) : string {
			return str_starts_with( $sql, "DELETE FROM `{$wpdb->posts}` WHERE" ) ? $sql . ' AND 1=0' : $sql;
		};
		add_filter( 'query', $fail_delete );
		try {
			$assert( false === wp_delete_post( $id, true ), "$type deletion fails at the database" );
		} finally {
			remove_filter( 'query', $fail_delete );
		}
		if ( 'attachment' === $type ) { update_post_meta( $id, '_wp_attached_file', 'probe/collection-binding.jpg' ); }
		$assert( 200 === $read( $paths['likes'] )->get_status(), "$type failed deletion does not create a Tombstone" );
		$assert( is_wp_error( Axismundi_OP_Post_Collection_Bindings::bind( get_post( $id ), $doc['id'] . '&different=1' ) ), "$type rejects a conflicting URI" );

		wp_update_post( array( 'ID' => $id, 'post_status' => 'trash' ) );
		foreach ( $paths as $kind => $path ) {
			$assert( 404 === $read( $path )->get_status() && 404 === $read( '/objects/' . $kind, array( 'object' => $doc['id'] ) )->get_status(), "$type trash closes $kind on both routes" );
		}
		$inbox = new WP_REST_Request( 'POST', '/inbox' );
		$inbox->set_url_params( array( 'uuid' => $viewer->get_uuid() ) );
		$inbox->set_header( 'Content-Type', 'application/json' );
		$inbox->set_body( wp_json_encode( array(
			'id' => $activity_uri, 'type' => 'Like', 'actor' => $remote->get_uri(), 'object' => $doc['id'],
			'to' => array( 'https://www.w3.org/ns/activitystreams#Public', $viewer->get_uri() ),
		) ) );
		$receipt = axismundi_activitypub_bridge_receive_actor_inbox( $inbox );
		$assert( $receipt instanceof WP_REST_Response && 202 === $receipt->get_status(), "$type receives an inbound Like while trashed" );

		wp_update_post( array( 'ID' => $id, 'post_status' => $public ) );
		$restored = axismundi_op_transform_object( get_post( $id ) );
		$assert( $doc['likes'] === $restored['likes'] && $doc['shares'] === $restored['shares'], "$type restores both UUIDs" );
		$page = $read( $paths['likes'], array( 'page' => 1 ) )->get_data();
		$assert( 1 === $page['totalItems'] && $activity_uri === $page['orderedItems'][0]['id'], "$type restored likes includes the inbound Activity" );
		$assert( (bool) wp_delete_post( $id, true ) && ! get_post( $id ), "$type is permanently deleted" );
		foreach ( $paths as $kind => $path ) {
			$tomb = $read( $path );
			$alias = $read( '/objects/' . $kind, array( 'object' => $doc['id'] ) );
			$body = $tomb->get_data();
			$assert( 410 === $tomb->get_status() && 410 === $alias->get_status() && $body === $alias->get_data()
				&& 'Tombstone' === $body['type'] && 'OrderedCollection' === $body['formerType'] && ! empty( $body['deleted'] )
				&& ! isset( $body['totalItems'] ), "$type $kind Tombstone on both routes" );
		}
		$assert( null === axismundi_op_resolve_source_by_uri( $doc['id'] ), "$type Object URI no longer resolves" );
	} finally {
		wp_delete_post( $id, true );
		$hash = hash( 'sha256', $activity_uri );
		$activity_id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE activity_uri_hash=%s', axismundi_act_activities_table(), $hash ) );
		if ( $activity_id ) {
			$wpdb->delete( axismundi_act_inbox_table(), array( 'activity_id' => $activity_id ) );
			$wpdb->delete( axismundi_act_activities_table(), array( 'id' => $activity_id ) );
		}
		$wpdb->delete( $wpdb->prefix . 'ax_ap_collections', array( 'post_id' => $id ) );
		$wpdb->delete( $wpdb->prefix . 'ax_op_post_objects', array( 'post_id' => $id ) );
	}
}
