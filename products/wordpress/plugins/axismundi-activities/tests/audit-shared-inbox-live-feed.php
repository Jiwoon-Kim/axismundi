<?php
/** Dev-only: wp eval-file this file <post-author-id> <remote-actor-identity-id> [mutant]. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }

global $wpdb;
$user = (int) ( $args[0] ?? 0 );
$remote = axismundi_actors_get_by_identity( (int) ( $args[1] ?? 0 ) );
if ( ! $user || ! $remote || $remote->is_local() || ! Axismundi_Act_Shared_Inbox::ready() ) {
	throw new RuntimeException( 'Supply a post author and a cached remote Actor after backfill.' );
}
$check = static function ( bool $ok, string $label ) : void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	echo "PASS: $label\n";
};
$seq = static function ( string $kind, string $key ) use ( $wpdb ) : int {
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT seq FROM %i WHERE source_kind=%s AND source_key=%s', Axismundi_Act_Shared_Inbox::table(), $kind, $key ) );
};
$read = static function ( string $path, array $query = array() ) : WP_REST_Response {
	$request = new WP_REST_Request( 'GET', '/' . AXISMUNDI_AP_ID_NAMESPACE . $path );
	$request->set_query_params( $query );
	return rest_do_request( $request );
};
$public = 'https://www.w3.org/ns/activitystreams#Public';
$uuid = wp_generate_uuid4();
$remote_uri = untrailingslashit( $remote->get_uri() ) . '/feed-object-' . $uuid;
$activity_uri = untrailingslashit( $remote->get_uri() ) . '/feed-activity-' . $uuid;
$local_uri = axismundi_op_local_object_uri( $uuid );
$blind = $remote->get_uri() . '/blind';
$posts = array();
$activity = null;
$block_http = static fn() => new WP_Error( 'audit_no_http', 'The feed audit must not send HTTP.' );
add_filter( 'pre_http_request', $block_http, PHP_INT_MAX );
try {
	$post = wp_insert_post( array( 'post_title' => 'Shared feed audit', 'post_status' => 'draft', 'post_author' => $user ) );
	$posts[] = $post;
	$initial_post_seq = $seq( 'wp', (string) $post );
	$check( $initial_post_seq > 0, 'WP draft is sequenced before it is public' );
	$post_uri = axismundi_op_post_object_uri( get_post( $post ) );
	wp_update_post( array( 'ID' => $post, 'post_status' => 'publish' ) );
	$zip = wp_insert_attachment( array(
		'post_title' => 'Upgrader ZIP audit', 'post_status' => 'private', 'post_mime_type' => 'application/zip',
		'meta_input' => array( '_wp_attachment_context' => 'upgrader' ),
	) );
	$posts[] = $zip;
	$check( $zip > 0 && 0 === $seq( 'wp', (string) $zip ), 'Upgrader ZIP is excluded from sequencing' );
	$local = axismundi_op_write_local_object( array(
		'id' => $local_uri, 'type' => 'Note', 'attributedTo' => $remote->get_uri(),
		'to' => array( $public ), 'bcc' => array( $blind ), 'content' => 'Local fixture',
		'published' => '2077-01-01T00:00:00Z',
	), $uuid );
	$check( is_array( $local ), 'Local Object stored through OP' );
	$activity = axismundi_act_record_activity( array(
		'id' => $activity_uri, 'type' => 'Create', 'actor' => $remote->get_uri(),
		'object' => array( 'id' => $remote_uri, 'type' => 'Note', 'bto' => array( $blind ) ),
		'cc' => array( $public ), 'bcc' => array( $blind ), 'published' => '2077-01-01T00:00:00Z',
	), 'inbound' );
	$check( $activity instanceof Axismundi_Activity, 'Unlisted Activity recorded without an inbox receipt' );
	$payload = array(
		'id' => $remote_uri, 'type' => 'Note', 'attributedTo' => $remote->get_uri(),
		'cc' => array( $public ), 'bto' => array( $blind ), 'published' => '1996-01-01T00:00:00Z',
	);
	$first_remote = axismundi_op_store_remote_object( $payload );
	$remote_hash = hash( 'sha256', $remote_uri );
	$remote_seq = $seq( 'remote', $remote_hash );
	$check( is_array( $first_remote ) && $remote_seq > 0, 'Direct remote cache store sequences by URI hash' );
	$first = axismundi_act_get_shared_inbox_page( 20 );
	$ids = array_column( $first['items'], 'id' );
	$fixture_ids = array( $remote_uri, $activity_uri, $local_uri, $post_uri );
	$check( $fixture_ids === array_values( array_intersect( $ids, $fixture_ids ) ), 'Four sources appear newest first despite published dates' );
	$check( ! str_contains( wp_json_encode( $first['items'] ), $blind ), 'Blind recipients are omitted' );
	wp_update_post( array( 'ID' => $post, 'post_date' => '1999-01-01 00:00:00', 'post_date_gmt' => '1999-01-01 00:00:00' ) );
	$check( $initial_post_seq === $seq( 'wp', (string) $post ), 'Editing wp_posts dates does not resequence' );

	$canonical = Axismundi_Act_Collections::fixed_path( '/inbox' );
	$query = array( 'page' => 1, 'cursor' => $first['page_cursor'] );
	$a = $read( $canonical, $query );
	$b = $read( '/inbox', $query );
	$check( 200 === $a->get_status() && $a->get_data() === $b->get_data()
		&& axismundi_ap_rest_url( $canonical ) === ( $a->get_data()['partOf'] ?? null )
		&& in_array( $local_uri, array_column( $a->get_data()['orderedItems'] ?? array(), 'id' ), true ), 'Canonical and alias embed the same mixed page at the canonical IRI' );
	wp_update_post( array( 'ID' => $post, 'post_status' => 'private' ) );
	$check( axismundi_op_add_lease( $remote_uri, 'collection', $activity_uri ), 'Install a retention lease for the cached object' );
	$wpdb->update( axismundi_op_remote_objects_table(), array( 'expires_at' => '2000-01-01 00:00:00' ), array( 'id' => $first_remote['id'] ) );
	$hidden = array_column( axismundi_act_get_shared_inbox_page( 20, $first['page_cursor'] )['items'], 'id' );
	$check( in_array( $remote_uri, $hidden, true ) && ! in_array( $post_uri, $hidden, true ), 'A fixed page hides a private post but keeps an expired leased cache entry' );
	axismundi_op_release_lease( $remote_uri, 'collection', $activity_uri );
	axismundi_op_delete_remote_object( $remote_uri );
	$removed = array_column( axismundi_act_get_shared_inbox_page( 20, $first['page_cursor'] )['items'], 'id' );
	$check( ! in_array( $remote_uri, $removed, true ), 'Removing the cache row hides the object from the same page' );
	if ( 'mutant' === ( $args[2] ?? '' ) ) {
		$wpdb->delete( Axismundi_Act_Shared_Inbox::table(), array( 'source_kind' => 'remote', 'source_key' => $remote_hash ) );
	}
	$refetched = axismundi_op_store_remote_object( $payload );
	wp_update_post( array( 'ID' => $post, 'post_status' => 'publish' ) );
	$check( is_array( $refetched ) && $first_remote['id'] !== $refetched['id'] && $remote_seq === $seq( 'remote', $remote_hash ), 'Refetched URI keeps its original sequence despite a new cache row' );
	$again = array_column( axismundi_act_get_shared_inbox_page( 20, $first['page_cursor'] )['items'], 'id' );
	$check( $ids === $again, 'Republished and refetched entries return to the same page positions' );

	$top = axismundi_act_get_shared_inbox_page( 1 );
	$next = axismundi_act_get_shared_inbox_page( 1, $top['next_cursor'] );
	$check( $remote_uri === $top['items'][0]['id'] && $activity_uri === $next['items'][0]['id'], 'Sequence cursor visits adjacent entries without duplication' );
	$check( 400 === $read( $canonical, array( 'cursor' => 's10-2-' . str_repeat( '0', 32 ) ) )->get_status(), 'Forged bounded page IDs fail closed' );

	for ( $i = 0; $i < 41; ++$i ) {
		$fixture = wp_insert_post( array( 'post_title' => 'Shared inbox pagination audit', 'post_status' => 'publish', 'post_author' => $user ), true );
		if ( is_wp_error( $fixture ) ) { throw new RuntimeException( $fixture->get_error_message() ); }
		$posts[] = $fixture;
	}
	$root = $read( $canonical )->get_data();
	$link = $root['first'] ?? '';
	$seen = array();
	for ( $i = 1; $i <= 3; ++$i ) {
		parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $query );
		$response = $read( $canonical, $query );
		$data = $response->get_data();
		$check( 200 === $response->get_status() && '' !== $link && $link === ( $data['id'] ?? null )
			&& 1 === preg_match( '/\\As[0-9]+-[0-9]+-[0-9a-f]{32}\\z/', $query['cursor'] ?? '' ), "Advertised page $i has its canonical ID" );
		$page_ids = array_column( $data['orderedItems'], 'id' );
		$check( $page_ids && ( 3 === $i || 20 === count( $page_ids ) ) && ! array_intersect( $seen, $page_ids ), "Advertised page $i has distinct members" );
		if ( 1 === $i ) {
			$legacy = $read( $canonical, array( 'page' => 1, 'cursor' => explode( '-', $query['cursor'], 2 )[0] ) );
			$check( 200 === $legacy->get_status() && $data === $legacy->get_data(), 'Legacy short cursor still resolves to the same canonical page' );
		}
		$seen = array_merge( $seen, $page_ids );
		$link = $data['next'] ?? '';
	}
} finally {
	foreach ( $posts as $post ) {
		wp_delete_post( $post, true );
		$wpdb->delete( Axismundi_Act_Shared_Inbox::table(), array( 'source_kind' => 'wp', 'source_key' => (string) $post ) );
		$wpdb->delete( $wpdb->prefix . 'ax_op_post_objects', array( 'post_id' => $post ) );
		$wpdb->delete( $wpdb->prefix . 'ax_ap_collections', array( 'post_id' => $post ) );
	}
	axismundi_op_release_lease( $remote_uri, 'collection', $activity_uri );
	axismundi_op_delete_remote_object( $remote_uri );
	axismundi_op_delete_object_listing_projection( $local_uri );
	$wpdb->delete( axismundi_op_local_objects_table(), array( 'local_uuid' => $uuid ) );
	$wpdb->delete( $wpdb->prefix . 'ax_ap_collections', array( 'object_uuid' => $uuid ) );
	$wpdb->delete( Axismundi_Act_Shared_Inbox::table(), array( 'source_kind' => 'local', 'source_key' => $uuid ) );
	$wpdb->delete( Axismundi_Act_Shared_Inbox::table(), array( 'source_kind' => 'remote', 'source_key' => hash( 'sha256', $remote_uri ) ) );
	if ( $activity instanceof Axismundi_Activity ) {
		$wpdb->delete( axismundi_act_activities_table(), array( 'id' => $activity->get_id() ) );
		$wpdb->delete( Axismundi_Act_Shared_Inbox::table(), array( 'source_kind' => 'activity', 'source_key' => (string) $activity->get_id() ) );
	}
	remove_filter( 'pre_http_request', $block_http, PHP_INT_MAX );
}
