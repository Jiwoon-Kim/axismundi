<?php
/** Server-owned Note fixtures for projection audits, without outbound delivery. */
defined( 'ABSPATH' ) || exit( 1 );

function ax_op_audit_local_note( array &$uris, int $author_id, string $content, string $parent = '', bool $public = true ) : array {
	$author = axismundi_actors_get_for_user( $author_id );
	if ( ! $author ) { throw new RuntimeException( 'Fixture author has no Person.' ); }
	$uuid = wp_generate_uuid4();
	$uri  = axismundi_op_local_object_uri( $uuid );
	$uris[] = $uri;
	$doc = array(
		'id' => $uri, 'type' => 'Note', 'attributedTo' => $author->get_uri(), 'content' => $content,
		'to' => array( $public ? 'https://www.w3.org/ns/activitystreams#Public' : axismundi_actors_get_endpoint( $author, 'followers' ) ),
	);
	if ( '' !== $parent ) { $doc['inReplyTo'] = $parent; }
	$row = axismundi_op_write_local_object( $doc, $uuid );
	if ( is_wp_error( $row ) ) { throw new RuntimeException( $row->get_error_message() ); }
	return $row;
}

function ax_op_audit_remove_local_notes( array $uris ) : void {
	global $wpdb;
	foreach ( array_unique( $uris ) as $uri ) {
		$row = axismundi_op_get_local_object( $uri );
		if ( $row ) {
			foreach ( array( Axismundi_OP_Local_Members::table(), Axismundi_OP_Local_Members::table( true ) ) as $table ) {
				$wpdb->delete( $table, array( 'local_object_id' => (int) $row['id'] ) );
			}
			$wpdb->delete( Axismundi_Act_Collections::table(), array( 'object_uuid' => $row['local_uuid'] ) );
		}
		foreach ( array(
			axismundi_op_local_objects_table() => 'object_uri',
			axismundi_op_objects_table() => 'canonical_uri',
			axismundi_op_object_relations_table() => 'source_object_uri',
			axismundi_op_object_mentions_table() => 'source_object_uri',
			axismundi_op_tag_references_table() => 'source_uri',
			axismundi_op_term_usage_table() => 'source_uri',
			axismundi_op_thread_edges_table() => 'child_uri',
		) as $table => $column ) {
			$wpdb->delete( $table, array( $column => $uri ) );
		}
		$wpdb->delete( axismundi_op_object_index_table(), array( 'object_uri_hash' => hash( 'sha256', $uri ) ) );
	}
}
