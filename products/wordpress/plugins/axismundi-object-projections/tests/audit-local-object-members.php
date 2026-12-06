<?php
/** wp eval-file wp-content/plugins/axismundi-object-projections/tests/audit-local-object-members.php <A user> <B user> <C user> */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }
global $wpdb;
$users = array_map( 'intval', $args );
$actors = array_map( static function ( $user ) {
	$options = axismundi_actors_acting_actor_options( $user );
	return reset( $options );
}, $users );
if ( 3 !== count( $actors ) || in_array( false, $actors, true ) ) { throw new RuntimeException( 'Supply three users with separate acting Actors.' ); }
list( $authority, $author, $recipient ) = array_map( static fn( $actor ) => $actor->get_uri(), $actors );
$check = static function ( bool $ok, string $label ) : void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	echo "PASS: {$label}\n";
};
$uuid = wp_generate_uuid4();
$uri = axismundi_op_local_object_uri( $uuid );
$doc = array( 'id' => $uri, 'type' => 'Note', 'attributedTo' => array( $author, $authority ), 'bcc' => array( $recipient ), 'content' => 'Local Object members audit' );
$list = static function ( int $user, array $filter = array() ) {
	wp_set_current_user( $user );
	$request = new WP_REST_Request( 'GET', '/' . AXISMUNDI_AP_ID_NAMESPACE . '/objects' );
	$request->set_query_params( $filter );
	return rest_do_request( $request );
};
$item = static function ( WP_REST_Response $response ) use ( $uri ) {
	foreach ( $response->get_data()['orderedItems'] ?? array() as $entry ) {
		if ( $uri === $entry['id'] ) { return $entry; }
	}
	return null;
};
$compare_batch = static function ( int $user, Axismundi_Actor $viewer, array $ids, string $label ) use ( $check ) {
	wp_set_current_user( $user );
	$request = new WP_REST_Request( 'GET', '/' . AXISMUNDI_AP_ID_NAMESPACE . '/objects' );
	$request->set_query_params( array( 'ids' => implode( ',', $ids ), 'actor' => $viewer->get_uri() ) );
	$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
	$legacy = axismundi_op_application_id_collection( $request, 'objects', static function ( string $id ) use ( $viewer ) {
		$object = axismundi_op_get_object_by_uri( $id );
		if ( ! $object ) { return null; }
		$result = axismundi_op_read_application_object( (int) $object['id'], $viewer );
		return is_wp_error( $result ) && 404 === ( $result->get_error_data()['status'] ?? null ) ? null : $result;
	} );
	$direct = rest_do_request( $request );
	$check( 200 === $direct->get_status() && $legacy->get_status() === $direct->get_status() &&
		wp_json_encode( $legacy->get_data() ) === wp_json_encode( $direct->get_data() ), $label );
	return $direct->get_data()['orderedItems'];
};
$before = get_current_user_id();
$wpdb->query( 'START TRANSACTION' );
try {
	$prepared = axismundi_op_prepare_local_document( $doc, $actors[0], array( 'Note' ) );
	$check( is_array( $prepared ) && $doc['attributedTo'] === $prepared['attributedTo'], 'Create normalization accepts an attribution array that includes its authority' );
	$check( is_wp_error( axismundi_op_prepare_local_document( array_replace( $doc, array( 'attributedTo' => array( $author ) ) ), $actors[0], array( 'Note' ) ) ), 'Create normalization rejects a missing authority' );
	$row = axismundi_op_write_local_object( $doc, $uuid, $authority );
	$check( is_array( $row ) && $authority === $row['authority_uri'], 'First coauthor is not the write authority' );
	$by = array( 'attributedTo' => $author );
	$check( null === $item( $list( 0, $by ) ), 'Anonymous attribution filter grants no private access' );
	$check( null !== $item( $list( $users[1], $by ) ), 'Coauthor can list the private Object by attribution' );
	$addressed = $item( $list( $users[2], $by ) );
	$check( $addressed && ! isset( $addressed['bcc'] ), 'Blind recipient can list the Object without seeing bcc' );
	$check( 400 === $list( $users[1], array( 'actor' => $author ) )->get_status(), 'Legacy actor parameter is rejected on listings' );
	$check( is_wp_error( axismundi_op_tombstone_local_object( $row, $author ) ), 'Coauthor cannot delete the Object' );
	$rest = axismundi_op_get_object_by_uri( $uri );
	wp_set_current_user( $users[2] );
	$recipient_read = axismundi_op_read_application_object( (int) $rest['id'], $actors[2] );
	$check( is_array( $recipient_read ) && ! isset( $recipient_read['bcc'] ), 'Recipient can read the private Object by ID without seeing bcc' );
	wp_set_current_user( $users[1] );
	$coauthor_read = axismundi_op_read_application_object( (int) $rest['id'], $actors[1] );
	$check( is_array( $coauthor_read ) && ! isset( $coauthor_read['bcc'] ), 'Coauthor can read the private Object by ID without seeing bcc' );
	wp_set_current_user( $users[0] );
	$owner_read = axismundi_op_read_application_object( (int) $rest['id'], $actors[0] );
	$proxy_read = axismundi_op_proxy_read_local_object( $uri, $uuid, $actors[0] );
	$check( $doc['bcc'] === ( $owner_read['bcc'] ?? null ) && $doc['bcc'] === ( $proxy_read['bcc'] ?? null ), 'Authority can read its own bcc by ID and through proxy' );
	$cms_detail = static function ( int $user, string $path, string $context ) {
		wp_set_current_user( $user );
		$request = new WP_REST_Request( 'GET', $path );
		$request->set_query_params( array( 'context' => $context ) );
		return rest_do_request( $request );
	};
	$cms_path = '/' . AXISMUNDI_AP_ID_NAMESPACE . '/objects/' . $uuid;
	$check( 404 === $cms_detail( 0, $cms_path, 'view' )->get_status(), 'CMS anonymous detail does not reveal private objects' );
	$reader = $cms_detail( $users[2], $cms_path, 'view' );
	$check( 200 === $reader->get_status() && ! isset( $reader->get_data()['document'] ), 'CMS recipient can read view but not the original document' );
	$check( 403 === $cms_detail( $users[2], $cms_path, 'edit' )->get_status(), 'CMS recipient cannot read edit' );
	$owner = $cms_detail( $users[0], $cms_path, 'edit' );
	$check( 200 === $owner->get_status() && $doc['bcc'] === ( $owner->get_data()['document']->bcc ?? null ), 'CMS authority can read the original document and bcc' );
	$cms_list = $list( $users[0], array( 'context' => 'edit', 'attributedTo' => $author, 'audience' => 'direct' ) );
	$check( 200 === $cms_list->get_status() && array( $uri ) === array_column( $cms_list->get_data(), 'id' )
		&& 1 === (int) $cms_list->get_headers()['X-WP-Total'] && ! isset( $cms_list->get_data()[0]['document'] ), 'CMS edit list filters by coauthor and audience without returning the original document' );
	$compare_batch( $users[0], $actors[0], array( $uri ), 'Private authority batch JSON matches registry bytes' );
	$compare_batch( $users[2], $actors[2], array( $uri ), 'Private recipient batch JSON matches registry bytes' );
	unset( $doc['bcc'] );
	$check( true === axismundi_op_update_local_object( $row, $doc ), 'Update replaces the audience' );
	$check( null === $item( $list( $users[2], $by ) )
		&& is_wp_error( axismundi_op_read_application_object( (int) $rest['id'], $actors[2] ) ), 'Removed recipient loses list and ID access immediately' );
	$check( null !== $item( $list( $users[1], $by ) ), 'Remaining coauthor keeps access' );
	$followers = axismundi_op_actor_followers_url( $actors[0] );
	$endpoints = axismundi_actors_get_endpoints( $actors[0] );
	$endpoints['followers'] = $followers;
	$check( axismundi_actors_write_endpoints( $actors[0]->get_identity_id(), $endpoints ), 'Follower endpoint available' );
	$doc['to'] = array( $followers );
	$check( true === axismundi_op_update_local_object( axismundi_op_get_local_object( $uri ), $doc ), 'Update addresses the followers collection' );
	axismundi_act_write_relation( 'follow', $recipient, $authority, 'outbound', 'pending', null, null );
	$check( null === $item( $list( $users[2], $by ) ), 'Pending follower cannot list the Object' );
	axismundi_act_write_relation( 'follow', $recipient, $authority, 'outbound', 'accepted', null, null );
	$check( null !== $item( $list( $users[2], $by ) ), 'Accepted follower can list the addressed Object' );
	$public = 'https://www.w3.org/ns/activitystreams#Public';
	$public_uuid = wp_generate_uuid4();
	$public_uri = axismundi_op_local_object_uri( $public_uuid );
	$public_doc = array( 'id' => $public_uri, 'type' => 'Note', 'bcc' => array( $recipient ), 'to' => array( $public ), 'attributedTo' => $authority, 'content' => 'Public fixture' );
	$public_row = axismundi_op_write_local_object( $public_doc, $public_uuid );
	$check( is_array( $public_row ), 'Public local Object stored' );
	$remote = 'https://object-batch.example/' . wp_generate_uuid4() . '?one=1&two=2';
	$check( ! is_wp_error( axismundi_op_store_remote_object( array( 'id' => $remote, 'type' => 'Article', 'to' => array( $public ), 'content' => '<p>Raw</p>' ) ) ), 'Exact query-bearing remote Object stored' );
	$remote_private = $remote . '&private=1';
	$remote_deleted = $remote . '&deleted=1';
	$check( is_array( axismundi_op_store_remote_object( array( 'id' => $remote_private, 'type' => 'Article', 'to' => array( $authority ), 'content' => 'Restricted cache' ) ) )
		&& is_array( axismundi_op_store_remote_object( array( 'id' => $remote_deleted, 'type' => 'Tombstone' ) ) ), 'Private and deleted remote comparison fixtures stored' );
	$remote_row = axismundi_op_get_remote_object( $remote );
	$remote_path = '/' . AXISMUNDI_AP_API_NAMESPACE . '/remote-objects';
	$check( wp_is_uuid( $remote_row['uuid'], 4 ) && axismundi_op_get_object_by_uri( $remote )['uuid'] === $remote_row['uuid'], 'Remote cache uses its stable UUID' );
	$check( 403 === $cms_detail( $users[2], $remote_path, 'view' )->get_status(), 'Remote cache CMS denies non-admin reads' );
	$remote_detail = $cms_detail( $users[0], $remote_path . '/' . $remote_row['uuid'], 'edit' );
	$check( 200 === $remote_detail->get_status() && $remote === $remote_detail->get_data()['document']->id, 'Remote cache edit detail returns the stored document by UUID' );
	$request = new WP_REST_Request( 'GET', $remote_path );
	$request->set_query_params( array( 'context' => 'edit', 'host' => 'object-batch.example', 'search' => $remote, 'state' => 'fresh' ) );
	$recent = rest_do_request( $request );
	$check( 200 === $recent->get_status() && in_array( $remote, array_column( $recent->get_data(), 'id' ), true )
		&& ! array_filter( $recent->get_data(), static fn( $row ) => isset( $row['document'] ) ), 'Remote cache list filters by host, search and state without documents' );
	$wpdb->update( axismundi_op_remote_objects_table(), array( 'next_refresh_at' => current_time( 'mysql', true ) ), array( 'id' => $remote_row['id'] ) );
	$request->set_query_params( array( 'context' => 'edit', 'host' => 'object-batch.example', 'state' => 'stale' ) );
	$check( in_array( $remote, array_column( rest_do_request( $request )->get_data(), 'id' ), true ), 'A cache row due now is stale' );
	$wpdb->update( axismundi_op_remote_objects_table(), array( 'failure_count' => 1 ), array( 'id' => $remote_row['id'] ) );
	$check( ! in_array( $remote, array_column( rest_do_request( $request )->get_data(), 'id' ), true ), 'Failed state takes precedence over stale' );
	$request->set_query_params( array( 'context' => 'edit', 'host' => 'object-batch.example', 'state' => 'failed' ) );
	$check( in_array( $remote, array_column( rest_do_request( $request )->get_data(), 'id' ), true ), 'Failed filter includes the same row' );
	$wpdb->insert( $wpdb->posts, array( 'post_type' => 'post', 'post_status' => 'publish', 'post_author' => $users[0], 'post_title' => 'Object batch audit', 'post_content' => 'Core fixture', 'post_date' => current_time( 'mysql' ), 'post_date_gmt' => current_time( 'mysql', true ) ) );
	$post = get_post( (int) $wpdb->insert_id );
	$registered = axismundi_op_register_local_post_object( $post );
	$check( is_array( $registered ), 'Core post registered for comparison' );
	$post_uri = axismundi_op_post_object_uri( $post );
	$items = $compare_batch( $users[0], $actors[0], array( $post_uri, $public_uri, $remote, $public_uri, 'https://object-batch.example/missing' ), 'Core post, public local and remote batch JSON matches registry bytes' );
	$check( array( $post_uri, $public_uri, $remote ) === array_column( $items, 'id' ), 'Batch keeps URI order, deduplicates and skips unknown IDs' );
	$items = $compare_batch( $users[0], $actors[0], array( $remote_private, $remote_deleted ), 'Private and deleted remote batch JSON matches registry bytes' );
	$check( array( $remote_deleted ) === array_column( $items, 'id' ) && 'Tombstone' === $items[0]['type'], 'Batch omits private remote cache and preserves its public Tombstone shape' );
	$canonical = new WP_REST_Request( 'GET', '/' . AXISMUNDI_AP_ID_NAMESPACE . '/objects/' . $public_uuid );
	$check( 200 === rest_do_request( $canonical )->get_status(), 'Canonical local Object GET returns 200' );
	$check( true === axismundi_op_tombstone_local_object( $public_row, $authority ), 'Public local Object deleted' );
	$check( 410 === rest_do_request( $canonical )->get_status(), 'Canonical deleted local Object GET returns 410' );
	$compare_batch( $users[0], $actors[0], array( $public_uri ), 'Tombstone batch JSON matches registry bytes' );
} finally {
	$wpdb->query( 'ROLLBACK' );
	wp_set_current_user( $before );
}
