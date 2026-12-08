<?php
/** Dev-only: wp eval-file this file <acting-user-id>. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }

global $wpdb;
$user = (int) ( $args[0] ?? 0 );
$viewer = array_values( axismundi_actors_acting_actor_options( $user ) )[0] ?? null;
if ( ! $viewer ) { throw new RuntimeException( 'Supply an acting user.' ); }

Axismundi_Act_Collections::install();
Axismundi_OP_Post_Collection_Bindings::install();
$previous = get_current_user_id();
wp_set_current_user( $user );
$block = static fn() => new WP_Error( 'audit_no_http', 'No network during the attachment proxy audit.' );
add_filter( 'pre_http_request', $block, PHP_INT_MAX );
$check = static function ( string $iri, int $expected, string $label ) use ( $viewer ) : void {
	$request = new WP_REST_Request( 'POST', '/' . AXISMUNDI_AP_API_NAMESPACE . '/proxy/' . $viewer->get_uuid() );
	$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
	$request->set_header( 'Content-Type', 'application/x-www-form-urlencoded' );
	$request->set_body_params( array( 'id' => $iri ) );
	$response = rest_do_request( $request );
	$data = $response->get_data();
	$correct = 200 === $expected
		? $data instanceof Axismundi_Op_Proxy_Body && $iri === ( json_decode( $data->bytes, true )['id'] ?? null )
		: 'ax_op_proxy_refused' === ( $data['code'] ?? null );
	if ( $expected !== $response->get_status() || ! $correct ) {
		throw new RuntimeException( "$label: expected HTTP $expected, got " . $response->get_status() );
	}
	echo "PASS: $label\n";
};

$wpdb->query( 'START TRANSACTION' );
try {
	$parent = wp_insert_post( array( 'post_title' => 'Attachment proxy parent', 'post_status' => 'publish', 'post_author' => $user ) );
	$id = wp_insert_attachment( array(
		'post_title' => 'Attachment proxy fixture', 'post_status' => 'inherit',
		'post_mime_type' => 'image/jpeg', 'post_parent' => $parent, 'post_author' => $user,
	) );
	update_post_meta( $id, '_wp_attached_file', 'probe/attachment-proxy.jpg' );
	$iri = axismundi_op_core_attachment_uri( get_post( $id ) );
	$check( axismundi_op_post_object_uri( get_post( $parent ) ), 200, 'Public parent still reads as a post' );
	$check( $iri, 200, 'Canonical public attachment' );
	$check( $iri . '&extra=1', 404, 'Noncanonical attachment query' );
	$check( $iri . '#media', 404, 'Attachment IRI with fragment' );
	$check( add_query_arg( 'attachment_id', $parent, home_url( '/' ) ), 404, 'Post cannot be read as attachment' );
	wp_update_post( array( 'ID' => $parent, 'post_status' => 'private' ) );
	$check( $iri, 404, 'Inherited attachment under private parent' );
	wp_update_post( array( 'ID' => $parent, 'post_status' => 'publish' ) );
	wp_update_post( array( 'ID' => $id, 'post_status' => 'private' ) );
	$check( $iri, 404, 'Explicitly private attachment' );
	wp_update_post( array( 'ID' => $id, 'post_status' => 'inherit' ) );
	$check( $iri, 200, 'Restored public attachment' );
	wp_delete_attachment( $id, true );
	$check( $iri, 404, 'Permanently deleted attachment' );
} finally {
	$wpdb->query( 'ROLLBACK' );
	remove_filter( 'pre_http_request', $block, PHP_INT_MAX );
	wp_set_current_user( $previous );
}
