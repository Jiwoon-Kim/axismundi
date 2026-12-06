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
} finally {
	$wpdb->query( 'ROLLBACK' );
	wp_set_current_user( $before );
}
