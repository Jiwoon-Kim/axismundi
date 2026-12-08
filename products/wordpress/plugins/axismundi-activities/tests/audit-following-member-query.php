<?php
/** Dev-only: wp eval-file this file <admin> <non-admin owner> <non-admin outsider> [mutant]. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }

global $wpdb;
[ $admin, $owner, $outsider ] = array_map( 'intval', array_pad( array_slice( $args, 0, 3 ), 3, 0 ) );
if ( ! user_can( $admin, 'manage_options' ) || ! $owner || ! $outsider || $owner === $outsider
	|| user_can( $owner, 'manage_options' ) || user_can( $outsider, 'manage_options' ) ) {
	throw new RuntimeException( 'Supply an administrator and two non-admin users.' );
}
$check = static function ( bool $ok, string $label ) : void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	echo "PASS: $label\n";
};
$read = static function ( string $path, array $query ) : WP_REST_Response {
	$request = new WP_REST_Request( 'GET', '/' . AXISMUNDI_AP_ID_NAMESPACE . $path );
	$request->set_query_params( $query );
	return rest_do_request( $request );
};
$previous = get_current_user_id();
$suffix = substr( md5( wp_generate_uuid4() ), 0, 12 );
$identities = array();
$http = 0;
$started = false;
$block = static function () use ( &$http ) {
	++$http;
	return new WP_Error( 'audit_http', 'Following directory must not fetch Actors.' );
};
try {
	wp_set_current_user( $owner );
	$local = axismundi_actors_create_local( array(
		'actor_type' => 'Person', 'initial_owner_user_id' => $owner,
		'display_name' => 'Following audit ' . $suffix,
	) );
	$check( $local instanceof Axismundi_Actor, 'Local owner fixture created' );
	$identities[] = $local->get_identity_id();
	axismundi_actors_register_handle( $local->get_identity_id(), 'axfollow' . $suffix );
	axismundi_actors_set_status( $local->get_identity_id(), 'public' );
	$local = axismundi_actors_get_by_identity( $local->get_identity_id() );
	$path = Axismundi_Act_Collections::fixed_path( '/actors/' . $local->get_uuid() . '/following' );
	$uuid = basename( $path );
	$check( wp_is_uuid( $uuid ), 'Following uses its registry UUID' );
	foreach ( array( 'z-person' => 'Person', 'b-group' => 'Group', 'a-group' => 'Group', 'b-person' => 'Person', 'a-absent' => 'Person', 'pending' => 'Person' ) as $member => $type ) {
		$uri = 'https://example.com/following-audit/' . $suffix . '/' . $member;
		$payload = array( 'id' => $uri, 'type' => $type, 'name' => "$member $suffix", 'preferredUsername' => $member . $suffix, 'inbox' => $uri . '/inbox', 'outbox' => $uri . '/outbox' );
		$record = axismundi_actors_normalize_remote_actor_payload( $payload, $uri );
		$actor = is_wp_error( $record ) ? $record : axismundi_actors_upsert_remote( $record );
		if ( ! $actor instanceof Axismundi_Actor ) { throw new RuntimeException( 'Remote Actor fixture failed.' ); }
		$identities[] = $actor->get_identity_id();
		$uris[ $member ] = $uri;
	}
	$started = false !== $wpdb->query( 'START TRANSACTION' );
	$check( $started, 'Begin disposable relation fixtures' );
	foreach ( $uris as $member => $uri ) {
		if ( 'a-absent' === $member ) { continue; }
		$relation = axismundi_act_write_relation( 'follow', $local->get_uri(), $uri, 'outbound', 'pending' === $member ? 'pending' : 'accepted', null, null );
		if ( is_wp_error( $relation ) ) { throw new RuntimeException( $relation->get_error_message() ); }
	}
	add_filter( 'pre_http_request', $block, PHP_INT_MAX );
	if ( 'mutant' === ( $args[3] ?? '' ) ) {
		add_filter( 'axismundi_actors_cms_actor_scope', static fn() => array( 'sql' => '1=1', 'args' => array() ), 20 );
	}
	$query = array( 'context' => 'edit', 'collection' => $uuid );
	$expected = array( $uris['b-person'], $uris['z-person'], $uris['a-group'], $uris['b-group'] );
	$ap = $read( $path, array( 'page' => 1 ) );
	$ap_ids = array_map( static fn( $member ) => is_string( $member ) ? $member : $member['id'], $ap->get_data()['orderedItems'] ?? array() );
	$whole = $read( '/actors', $query );
	$ids = array_column( $whole->get_data(), 'id' );
	$check( 200 === $whole->get_status() && 4 === (int) $whole->get_headers()['X-WP-Total']
		&& $expected === $ids && array() === array_diff( $ids, $ap_ids ) && count( $ap_ids ) === count( $ids ), 'Default order is type then name, with exactly the four AP Following members' );
	$check( ! array_key_exists( 'identity_id', $whole->get_data()[0] ), 'Membership access does not expose Actor administration fields' );
	$one = $read( '/actors', $query + array( 'per_page' => 2 ) );
	$two = $read( '/actors', $query + array( 'per_page' => 2, 'page' => 2 ) );
	$check( $expected === array_column( array_merge( $one->get_data(), $two->get_data() ), 'id' ), 'Two pages preserve the full result order' );
	$desc = $read( '/actors', $query + array( 'orderby' => 'type', 'order' => 'desc', 'type' => 'Person,Group', 'search' => $suffix, 'origin' => 'remote' ) );
	$check( array( $uris['z-person'], $uris['b-person'], $uris['b-group'], $uris['a-group'] ) === array_column( $desc->get_data(), 'id' ), 'Descending names do not reverse the type order or admit nonmembers' );
	$filtered = $read( '/actors', $query + array( 'type' => 'Person', 'search' => 'person', 'status' => 'public', 'orderby' => 'name', 'order' => 'asc' ) );
	$check( 2 === (int) $filtered->get_headers()['X-WP-Total'] && array_slice( $expected, 0, 2 ) === array_column( $filtered->get_data(), 'id' ), 'Filters and totals apply after membership' );
	$wpdb->update( axismundi_actors_actors_table(), array( 'status' => 'tombstone' ), array( 'canonical_uri' => $uris['z-person'] ) );
	$scoped = array_column( $read( '/actors', $query )->get_data(), null, 'id' );
	$dead = $scoped[ $uris['z-person'] ] ?? array();
	$check( 'tombstone' === ( $dead['status'] ?? null )
		&& ! array_intersect( array( 'identity_id', 'fetch', 'instance', 'local_user_id' ), array_keys( $dead ) ),
		'Non-admin sees member lifecycle status without Actor administration fields' );
	wp_set_current_user( $outsider );
	$check( 404 === $read( '/actors', $query )->get_status(), 'Another account cannot enumerate this Following' );
	wp_set_current_user( $admin );
	$check( 200 === $read( '/actors', $query )->get_status()
		&& 400 === $read( '/actors', array_replace( $query, array( 'collection' => Axismundi_Act_Collections::shared_inbox_uuid() ) ) )->get_status()
		&& 404 === $read( '/actors', array_replace( $query, array( 'collection' => wp_generate_uuid4() ) ) )->get_status()
		&& 400 === $read( '/actors', array_replace( $query, array( 'context' => 'view' ) ) )->get_status(), 'Admin access and unsupported role, missing UUID and view context are distinguished' );
	$check( 0 === $http, 'No external HTTP during any read' );
} finally {
	if ( $started ) { $wpdb->query( 'ROLLBACK' ); }
	foreach ( $identities as $identity ) {
		foreach ( array( axismundi_actors_managers_table(), axismundi_actors_texts_table(), axismundi_actors_addresses_table(), axismundi_actors_endpoints_table(), axismundi_actors_keys_table(), axismundi_actors_signing_keys_table(), axismundi_actors_fetch_state_table() ) as $table ) {
			$wpdb->delete( $table, array( 'identity_id' => $identity ) );
		}
		$wpdb->delete( Axismundi_Act_Collections::table(), array( 'actor_identity_id' => $identity ) );
		$wpdb->delete( axismundi_actors_meta_table(), array( 'actor_id' => $identity ) );
		$wpdb->delete( axismundi_actors_actors_table(), array( 'identity_id' => $identity ) );
		$wpdb->delete( axismundi_actors_identities_table(), array( 'id' => $identity ) );
	}
	remove_filter( 'pre_http_request', $block, PHP_INT_MAX );
	wp_set_current_user( $previous );
}
