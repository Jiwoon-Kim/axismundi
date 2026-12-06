<?php
/** Dev-only: wp eval-file this file <owner-user-id> <peer-user-id> <remote-actor-identity-id>. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }
global $wpdb;
$user = (int) ( $args[0] ?? 0 );
$peer_user = (int) ( $args[1] ?? 0 );
$owner = array_values( axismundi_actors_acting_actor_options( $user ) )[0] ?? null;
$peer = array_values( axismundi_actors_acting_actor_options( $peer_user ) )[0] ?? null;
$remote = axismundi_actors_get_by_identity( (int) ( $args[2] ?? 0 ) );
if ( ! $owner || ! $peer || ! $remote || $remote->is_local() ) { throw new RuntimeException( 'Supply two acting users and a cached remote Actor.' ); }
$assert = static function ( bool $ok, string $message ) {
	if ( ! $ok ) { throw new RuntimeException( $message ); }
	echo "PASS: $message\n";
};
$id = static fn( $item ) => is_array( $item ) ? $item['id'] : $item;
$previous = get_current_user_id();
$http = 0;
$block = static function () use ( &$http ) { ++$http; return new WP_Error( 'no_http', 'No HTTP during audit.' ); };
add_filter( 'pre_http_request', $block, PHP_INT_MAX );
$wpdb->query( 'START TRANSACTION' );
try {
	wp_set_current_user( $user );
	$follow = array( 'id' => 'https://audit.example/collection?page=1', 'type' => 'OrderedCollectionPage',
		'next' => 'https://audit.example/collection?page=2', 'totalItems' => 2,
		'orderedItems' => array( $peer->get_uri(), $remote->get_uri() ) );
	$projected = axismundi_op_follow_default_members( $follow );
	$assert( is_array( $projected['orderedItems'][0] ) && $remote->get_uri() === $projected['orderedItems'][1]
		&& ! array_diff( array_keys( $projected['orderedItems'][0] ), array( 'id', 'type', 'name', 'nameMap', 'preferredUsername', 'icon', 'image' ) )
		&& $follow['orderedItems'] === array_map( $id, $projected['orderedItems'] )
		&& $follow['next'] === $projected['next'] && $follow['totalItems'] === $projected['totalItems'], 'Follow projection embeds only the public local Actor and preserves IDs and navigation' );
	foreach ( array( 'following', 'followers' ) as $kind ) {
		foreach ( array( $peer, $remote ) as $member ) {
			$from = 'following' === $kind ? $owner : $member;
			$to = 'following' === $kind ? $member : $owner;
			axismundi_act_write_relation( 'follow', $from->get_uri(), $to->get_uri(), $from->is_local() ? 'outbound' : 'inbound', 'accepted', null, null );
		}
		$path = 'actors/' . $owner->get_uuid() . '/' . $kind;
		$url = axismundi_op_actor_follow_collection_url( $owner, $kind, 1 );
		$req = new WP_REST_Request( 'GET', '/' . AXISMUNDI_AP_ID_NAMESPACE . '/' . $path );
		$req->set_query_params( array( 'page' => '1' ) );
		wp_set_current_user( 0 );
		$anonymous = rest_do_request( $req );
		wp_set_current_user( $user );
		$authorized = rest_do_request( $req );
		list( $code, $proxied ) = axismundi_op_proxy_dispatch( $req->get_route(), array( 'page' => '1' ), $owner );
		$rows = $anonymous->get_data()['orderedItems'] ?? array();
		$by_id = array_combine( array_map( $id, $rows ), $rows );
		$assert( 200 === $anonymous->get_status() && 200 === $authorized->get_status() && 200 === $code
			&& $anonymous->get_data() === $authorized->get_data() && $anonymous->get_data() === $proxied
			&& is_array( $by_id[ $peer->get_uri() ] ?? null ) && $remote->get_uri() === ( $by_id[ $remote->get_uri() ] ?? null ), "{$kind} matches for direct and proxy reads" );
		$response = axismundi_op_proxy_local( $url, $path . '?page=1', $owner );
		$assert( $response instanceof WP_REST_Response && 200 === $response->get_status(), "{$kind} Actor alias is reachable via local proxy" );
	}
	$public = 'https://www.w3.org/ns/activitystreams#Public';
	$make = static function ( array $fields ) use ( $owner ) {
		$uuid = wp_generate_uuid4();
		$uri = axismundi_op_local_object_uri( $uuid );
		$row = axismundi_op_write_local_object( $fields + array( 'id' => $uri, 'type' => 'Note', 'attributedTo' => $owner->get_uri() ), $uuid );
		if ( is_wp_error( $row ) ) { throw new RuntimeException( $row->get_error_message() ); }
		return $row;
	};
	$article = $make( array( 'type' => 'Article', 'to' => array( $public ), 'summary' => '<p>Summary</p>',
		'content' => '<p>Full</p>', 'contentMap' => array( 'en' => '<p>Full</p>' ), 'attachment' => array( array( 'type' => 'Image' ) ) ) );
	$private = $make( array( 'to' => array( $peer->get_uri() ), 'bcc' => array( $owner->get_uri() ), 'content' => 'Addressed body' ) );
	$long = $make( array( 'to' => array( $public ), 'content' => str_repeat( 'x', 8300 ), 'summary' => str_repeat( 'x', 2100 ),
		'attachment' => array_fill( 0, 5, array( 'type' => 'Image', 'url' => 'https://audit.example/media.png', 'content' => 'Not a preview field' ) ) ) );
	$deleted = $make( array( 'to' => array( $public ) ) );
	$assert( true === axismundi_op_tombstone_local_object( $deleted, $owner->get_uri() ), 'Public Tombstone fixture created' );
	$remote_id = $wpdb->get_var( $wpdb->prepare( "SELECT object_uri FROM %i WHERE object_status='active' LIMIT 1", axismundi_op_remote_objects_table() ) );
	$assert( is_string( $remote_id ) && '' !== $remote_id, 'Cached remote Object available for the URI-only check' );
	$members = array( $article['object_uri'], $private['object_uri'], $long['object_uri'], $deleted['object_uri'], $remote_id );
	foreach ( array_reverse( $members ) as $uri ) {
		$row = axismundi_act_normalize( array( 'actor' => $owner->get_uri(), 'type' => 'Like', 'object' => $uri ) );
		$now = current_time( 'mysql', true );
		$assert( is_array( $row ) && 1 === $wpdb->insert( axismundi_act_activities_table(), $row + array( 'created_at' => $now, 'updated_at' => $now, 'feed_sort_at' => $now ) ), 'Like fixture stored' );
	}
	$route = '/' . AXISMUNDI_AP_ID_NAMESPACE . '/actors/' . $owner->get_uuid() . '/liked';
	$read = static function () use ( $route ) {
		$request = new WP_REST_Request( 'GET', $route );
		$request->set_query_params( array( 'page' => '1' ) );
		return rest_do_request( $request );
	};
	$assert( true === axismundi_actors_set_liked_visibility( $owner, 'private', $user ), 'Private Liked fixture' );
	$assert( 403 === $read()->get_status(), 'Plain GET does not expose private Liked membership' );
	list( $status ) = axismundi_op_proxy_dispatch( $route, array( 'page' => '1' ), $owner );
	$assert( 200 === $status, 'The owner may still read private Liked through proxy' );
	$assert( true === axismundi_actors_set_liked_visibility( $owner, 'public', $user ), 'Public Liked fixture' );
	wp_set_current_user( 0 );
	$data = $read()->get_data();
	$rows = array_slice( $data['orderedItems'] ?? array(), 0, count( $members ) );
	$assert( $members === array_map( $id, $rows ) && $rows[1] === $members[1] && $rows[4] === $remote_id, 'Public Liked preserves URI order and does not inline unreadable or remote members' );
	$assert( '<p>Summary</p>' === $rows[0]['summary'] && ! array_intersect( array( 'content', 'contentMap', 'attachment' ), array_keys( $rows[0] ) ), 'Article previews include summary but never body or attachments' );
	$assert( ! isset( $rows[2]['content'], $rows[2]['summary'] ) && count( $rows[2]['attachment'] ) === 4
		&& ! array_key_exists( 'content', $rows[2]['attachment'][0] ), 'Oversized fields are omitted; attachments are bounded and filtered' );
	$assert( 'Tombstone' === $rows[3]['type'] && ! array_diff( array_keys( $rows[3] ), array( 'id', 'type', 'formerType', 'deleted' ) ), 'Tombstone preview is minimal' );
	wp_set_current_user( $peer_user );
	list( $status, $proxied ) = axismundi_op_proxy_dispatch( $route, array( 'page' => '1' ), $peer );
	$assert( 200 === $status && 'Addressed body' === ( $proxied['orderedItems'][1]['content'] ?? '' )
		&& ! array_key_exists( 'bcc', $proxied['orderedItems'][1] ), 'Proxy viewer may read its addressed Object preview without blind recipients' );
	$path = 'actors/' . $owner->get_uuid() . '/liked?page=1';
	$proxy = axismundi_op_proxy_local( add_query_arg( 'page', 1, axismundi_op_actor_liked_url( $owner ) ), $path, $peer );
	$assert( $proxy instanceof WP_REST_Response && 200 === $proxy->get_status(), 'Liked is reachable through local proxy routing' );
	$big = $make( array( 'to' => array( $public ), 'name' => str_repeat( 'x', 300000 ) ) );
	$budget_ids = array( $big['object_uri'], $big['object_uri'], $article['object_uri'] );
	$budget = axismundi_op_liked_default_members( array( 'orderedItems' => $budget_ids, 'next' => 'unchanged' ), null );
	$assert( is_array( $budget['orderedItems'][0] ) && $budget_ids[1] === $budget['orderedItems'][1]
		&& $budget_ids[2] === $budget['orderedItems'][2] && $budget_ids === array_map( $id, $budget['orderedItems'] )
		&& 'unchanged' === $budget['next'], 'Byte budget leaves the remaining members and cursor unchanged' );
	$assert( strlen( axismundi_op_read_application_object_uri( $long['object_uri'], null )['content'] ) === 8300, 'Standalone read retains the original content' );
	$assert( 0 === $http, 'Collection projection and proxy-local reads performed no external HTTP' );
} finally {
	$wpdb->query( 'ROLLBACK' );
	wp_set_current_user( $previous );
	remove_filter( 'pre_http_request', $block, PHP_INT_MAX );
}
