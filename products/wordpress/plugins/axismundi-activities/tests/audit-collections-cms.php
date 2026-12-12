<?php
/** Dev-only: wp eval-file this file <admin> <acting-nonadmin> [legacy-shared-uuid]. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }

global $wpdb;
$admin = (int) ( $args[0] ?? 0 );
$user = (int) ( $args[1] ?? 0 );
$actor = array_values( axismundi_actors_acting_actor_options( $user ) )[0] ?? null;
if ( ! user_can( $admin, 'manage_options' ) || ! $actor || user_can( $user, 'manage_options' ) ) {
	throw new RuntimeException( 'Supply an admin and a non-admin with an acting Actor.' );
}
$check = static function ( bool $ok, string $label ) : void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	echo "PASS: $label\n";
};
$read = static function ( string $path, array $query = array() ) : WP_REST_Response {
	$request = new WP_REST_Request( 'GET', '/' . AXISMUNDI_AP_ID_NAMESPACE . $path );
	$request->set_query_params( $query );
	return rest_do_request( $request );
};
$edit = array( 'context' => 'edit' );
$shared = Axismundi_Act_Collections::shared_inbox_uuid();
$path = '/collections/' . $shared;
$table = Axismundi_Act_Collections::table();
$post = 0;
$custom = wp_generate_uuid4();
$local_uuid = wp_generate_uuid4();
$local_uri = axismundi_op_local_object_uri( $local_uuid );
$local = null;
$old_user = get_current_user_id();
$block = static fn() => new WP_Error( 'audit_no_http', 'No external HTTP in this audit.' );
$fixture_lifecycle = static fn( string $owner, WP_Post $candidate ) : string =>
	'Collections CMS fixture' === $candidate->post_title ? 'none' : $owner;
add_filter( 'pre_http_request', $block, PHP_INT_MAX );
add_filter( 'axismundi_op_post_lifecycle_owner', $fixture_lifecycle, PHP_INT_MAX, 2 );
try {
	Axismundi_Act_Collections::install();
	$check( wp_is_uuid( $shared ) && $shared === ( $args[2] ?? $shared )
		&& false === get_option( 'ax_ap_shared_inbox_uuid' )
		&& 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE actor_identity_id=0 AND fixed_slot='shared_inbox' AND kind='inbox'", $table ) ), 'Shared Inbox reuses its UUID in one site slot and removes the option' );
	$before = $read( $path );
	$alias = $read( '/inbox' );
	$check( 200 === $before->get_status() && $before->get_data() === $alias->get_data(), 'Canonical Shared Inbox and the alias return the same AP root' );
	parse_str( wp_parse_url( $before->get_data()['first'], PHP_URL_QUERY ), $first_query );
	$check( $read( $path, $first_query )->get_data() === $read( '/inbox', $first_query )->get_data(), 'Canonical and alias return the same AP page' );
	$check( 400 === $read( '/collections' )->get_status() && 400 === $read( '/collections', array( 'context' => 'view' ) )->get_status(), 'List supports edit context only' );
	wp_set_current_user( 0 );
	$check( 401 === $read( $path, $edit )->get_status() && 200 === $read( $path )->get_status(), 'Anonymous CMS access is denied without changing AP access' );

	wp_set_current_user( $admin );
	$root = $read( '/collections', $edit + array( 'per_page' => 2 ) );
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT actor_identity_id,fixed_slot FROM %i WHERE post_id IS NULL AND object_uuid IS NULL', $table ), ARRAY_A );
	$total = count( array_filter( $rows, static function ( array $row ): bool {
		if ( 0 === (int) $row['actor_identity_id'] || null === $row['fixed_slot'] ) { return true; }
		$owner = axismundi_actors_get_by_identity( (int) $row['actor_identity_id'] );
		return $owner && Axismundi_Act_Collections::actor_role_attached( $owner, $row['fixed_slot'] );
	} ) );
	$check( 200 === $root->get_status() && $total === (int) $root->get_headers()['X-WP-Total']
		&& (int) ceil( $total / 2 ) === (int) $root->get_headers()['X-WP-TotalPages']
		&& 2 === count( $root->get_data() ), 'Admin default list paginates site and Actor rows only' );
	$site = $read( $path, $edit )->get_data();
	$check( 'shared_inbox' === $site['role'] && 'site' === $site['owner']['type']
		&& 'ap-shared-inbox' === $site['contract'] && ! array_key_exists( 'total_items', $site ), 'Site metadata exposes role and contract without an invented total' );
	$check( 400 === $read( '/collections', $edit + array( 'role' => 'likes' ) )->get_status(), 'Object role needs an owner scope' );

	$post = wp_insert_post( array( 'post_title' => 'Collections CMS fixture', 'post_status' => 'draft', 'post_author' => $user ) );
	update_post_meta( $post, '_ax_op_attributed_to', $actor->get_uri() );
	wp_update_post( array( 'ID' => $post, 'post_status' => 'publish' ) );
	$doc = axismundi_op_transform_object( get_post( $post ) );
	$check( is_array( $doc ) && isset( $doc['likes'], $doc['shares'] ), 'Published fixture exposes registered reaction roles' );
	$likes_path = '/collections/' . basename( $doc['likes'] );
	$post_query = $edit + array( 'post' => $post );
	$post_list = $read( '/collections', $post_query )->get_data();
	$check( array( 'likes', 'shares' ) === array_column( $post_list, 'role' )
		&& $post_list === $read( '/collections', $edit + array( 'object' => $doc['id'] ) )->get_data()
		&& 'likes' === $post_list[0]['advertised_as'] && 'active' === $post_list[0]['status'],
		'Post owner can be selected by ID or exact IRI' );
	$local = axismundi_op_write_local_object( array(
		'id' => $local_uri, 'type' => 'Note', 'attributedTo' => $actor->get_uri(),
		'to' => array( 'https://www.w3.org/ns/activitystreams#Public' ), 'content' => 'Collections CMS fixture',
	), $local_uuid );
	$check( is_array( $local ) && array( 'replies', 'likes', 'shares' ) === array_column(
		$read( '/collections', $edit + array( 'object' => $local_uri ) )->get_data(), 'role'
	), 'A local Object IRI lists its own registered roles' );

	$check( Axismundi_Act_Collections::seed_fixed( $actor ), 'Site slot does not interfere with Actor slot seeding' );
	if ( ! axismundi_actors_is_community( $actor ) && null === axismundi_actors_get_meta( $actor->get_identity_id(), 'collection:attachment:moderators' ) ) {
		$detached_path = '/actors/' . $actor->get_uuid() . '/moderators';
		$check( $detached_path === Axismundi_Act_Collections::fixed_path( $detached_path )
			&& 404 === $read( $detached_path )->get_status()
			&& array() === $read( '/collections', $edit + array( 'actor' => $actor->get_uuid(), 'role' => 'moderators' ) )->get_data(),
			'Unattached moderator role does not acquire an address and is omitted from CMS' );
		$legacy = $wpdb->get_var( $wpdb->prepare( 'SELECT collection_uuid FROM %i WHERE actor_identity_id=%d AND fixed_slot=%s', $table, $actor->get_identity_id(), 'moderators' ) );
		if ( $legacy ) {
			$check( 404 === $read( '/collections/' . $legacy )->get_status()
				&& 404 === $read( '/collections/' . $legacy, $edit )->get_status()
				&& Axismundi_Act_Collections::detached_target( rest_url( AXISMUNDI_AP_ID_NAMESPACE . '/collections/' . $legacy ) ),
				'Legacy UUID is hidden by AP and CMS and detected as detached by the outbox' );
		} elseif ( 'public' === $actor->get_status() ) {
			$id = $actor->get_identity_id();
			$slot_where = array( 'actor_identity_id' => $id, 'fixed_slot' => 'moderators' );
			$key_where = array( 'actor_id' => $id, 'meta_key' => 'collection:attachment:moderators' );
			$save = array( Axismundi_Act_Collections_CMS::class, 'save_attachment' );
			try {
				$check( 409 === $save( $actor, 'moderators', 'unlisted', $shared )->get_error_data()['status']
					&& null === axismundi_actors_get_meta( $id, $key_where['meta_key'] ), 'Occupied UUID is refused without saving policy' );
				wp_set_current_user( $user );
				$check( 403 === $save( $actor, 'moderators', 'unlisted' )->get_error_data()['status'], 'Actor operator cannot change attachment' );
				wp_set_current_user( $admin );
				$before = axismundi_actors_can_act_as( $actor, $user );
				$check( true === $save( $actor, 'moderators', 'unlisted' ), 'Attachment automatically issues a UUID' );
				$fresh = basename( Axismundi_Act_Collections::fixed_path( $detached_path ) );
				$check( wp_is_uuid( $fresh ) && 200 === $read( '/collections/' . $fresh )->get_status()
					&& 200 === $read( $detached_path )->get_status()
					&& $before === axismundi_actors_can_act_as( $actor, $user )
					&& is_wp_error( axismundi_actors_read_moderators( $actor ) ), 'New slot is readable without granting C2S or moderator authority' );
				$check( 409 === $save( $actor, 'moderators', 'off' )->get_error_data()['status'], 'An issued slot cannot be removed by the CMS' );
				// Simulate a previously forgotten UUID using only the slot minted by this audit.
				$wpdb->delete( $table, $slot_where + array( 'collection_uuid' => $fresh ) );
				$wpdb->delete( axismundi_actors_meta_table(), $key_where );
				$check( true === $save( $actor, 'moderators', 'unlisted', $fresh )
					&& '/collections/' . $fresh === Axismundi_Act_Collections::fixed_path( $detached_path ), 'An unused prior UUID can be reissued explicitly' );
				foreach ( array( 'inbox', 'outbox' ) as $required ) {
					$check( 400 === $save( $actor, $required, 'off' )->get_error_data()['status'], 'Cannot turn off ' . $required );
				}
			} finally {
				if ( isset( $fresh ) && wp_is_uuid( $fresh ) ) { $wpdb->delete( $table, $slot_where + array( 'collection_uuid' => $fresh ) ); }
				$wpdb->delete( axismundi_actors_meta_table(), $key_where );
				wp_set_current_user( $admin );
			}
		}
	}
	$wpdb->insert( $table, array( 'collection_uuid' => $custom, 'actor_identity_id' => $actor->get_identity_id(), 'kind' => 'fixture' ) );
	wp_set_current_user( $user );
	$mine = $read( '/collections', $edit + array( 'actor' => $actor->get_uuid(), 'per_page' => 100 ) )->get_data();
	$check( in_array( $custom, array_column( $mine, 'uuid' ), true )
		&& null === $read( '/collections/' . $custom, $edit )->get_data()['role']
		&& 404 === $read( $path, $edit )->get_status()
		&& 200 === $read( $likes_path, $edit )->get_status(), 'Non-admin sees own Actor and post, including a nullable role, but not site metadata' );
	$other_user = (int) ( $args[3] ?? 0 );
	if ( $other_user && ! user_can( $other_user, 'manage_options' ) ) {
		wp_set_current_user( $other_user );
		$check( 404 === $read( $likes_path, $edit )->get_status() && 404 === $read( '/collections', $post_query )->get_status()
			&& 404 === $read( '/collections', $edit + array( 'object' => $local_uri ) )->get_status(),
			'Another account cannot enumerate or read the owner metadata' );
	}
	wp_set_current_user( $admin );
	wp_update_post( array( 'ID' => $post, 'post_status' => 'trash' ) );
	$closed = $read( $likes_path, $edit )->get_data();
	$check( 'closed' === $closed['status'] && null === $closed['advertised_as']
		&& 404 === $read( $likes_path )->get_status(), 'Trash closes CMS and AP views without changing the UUID' );
	$check( (bool) wp_delete_post( $post, true ), 'Fixture post was permanently deleted' );
	$deleted = $read( $likes_path, $edit )->get_data();
	$check( 'tombstone' === $deleted['status'] && null === $deleted['advertised_as']
		&& 410 === $read( $likes_path )->get_status(), 'Permanent delete preserves CMS metadata and AP Tombstone' );
} finally {
	if ( $post ) {
		wp_delete_post( $post, true );
		$wpdb->delete( $table, array( 'post_id' => $post ) );
		$wpdb->delete( $wpdb->prefix . 'ax_op_post_objects', array( 'post_id' => $post ) );
		$wpdb->delete( Axismundi_Act_Shared_Inbox::table(), array( 'source_kind' => 'wp', 'source_key' => (string) $post ) );
	}
	$wpdb->delete( $table, array( 'collection_uuid' => $custom ) );
	if ( is_array( $local ) ) {
		axismundi_op_delete_object_listing_projection( $local_uri );
		$wpdb->delete( Axismundi_OP_Local_Members::table(), array( 'local_object_id' => $local['id'] ) );
		$wpdb->delete( Axismundi_OP_Local_Members::table( true ), array( 'local_object_id' => $local['id'] ) );
		$wpdb->delete( axismundi_op_local_objects_table(), array( 'local_uuid' => $local_uuid ) );
		$wpdb->delete( $table, array( 'object_uuid' => $local_uuid ) );
		$wpdb->delete( Axismundi_Act_Shared_Inbox::table(), array( 'source_kind' => 'local', 'source_key' => $local_uuid ) );
	}
	remove_filter( 'axismundi_op_post_lifecycle_owner', $fixture_lifecycle, PHP_INT_MAX );
	remove_filter( 'pre_http_request', $block, PHP_INT_MAX );
	wp_set_current_user( $old_user );
}
