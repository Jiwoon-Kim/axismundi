<?php
/** Dev-only audit of the core projection boundary, with Media Library enabled or disabled. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }

global $wpdb;
Axismundi_Act_Collections::install();
Axismundi_OP_Post_Collection_Bindings::install();
$check = static function ( bool $ok, string $label ) : void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	echo "PASS: $label\n";
};
$old_migration = get_option( 'ax_op_attachment_sensitive_migrated' );
$old_media_mode = defined( 'AXISMUNDI_MEDIA_MODE_OPTION' ) ? get_option( AXISMUNDI_MEDIA_MODE_OPTION ) : false;
$wpdb->query( 'START TRANSACTION' );
try {
	$ids = array();
	foreach ( array( 'Migrated flag', 'Explicit false' ) as $title ) {
		$id = (int) wp_insert_attachment( array(
			'post_title' => $title, 'post_status' => 'inherit', 'post_mime_type' => 'image/jpeg',
		) );
		update_post_meta( $id, '_wp_attached_file', "probe/core-projection-$id.jpg" );
		update_post_meta( $id, '_ax_media_sensitive', '1' );
		$ids[] = $id;
	}
	update_post_meta( $ids[1], '_ax_op_sensitive', '0' );
	delete_option( 'ax_op_attachment_sensitive_migrated' );
	axismundi_op_migrate_attachment_sensitive();
	$first = axismundi_op_transform_object( get_post( $ids[0] ) );
	$second = axismundi_op_transform_object( get_post( $ids[1] ) );
	$check( true === ( $first['sensitive'] ?? null ) && ! isset( $second['sensitive'] )
		&& ! rest_sanitize_boolean( get_post_meta( $ids[1], '_ax_op_sensitive', true ) ), 'Migrate legacy sensitivity without overwriting explicit false' );
	if ( function_exists( 'axismundi_media_is_sensitive' ) ) {
		$check( axismundi_media_is_sensitive( $ids[0] ) && ! axismundi_media_is_sensitive( $ids[1] ), 'Media Library reads the same effective flag' );
		update_option( AXISMUNDI_MEDIA_MODE_OPTION, 'core' );
		$core = axismundi_op_transform_object( get_post( $ids[0] ) );
		update_option( AXISMUNDI_MEDIA_MODE_OPTION, 'independent' );
		$independent = axismundi_op_transform_object( get_post( $ids[0] ) );
		$check( $core === $independent && $first === $independent, 'Media Library modes return the same document and collection IRIs' );
		// The legacy Note plugin is intentionally inert; exercise its descriptor consumer directly.
		require_once dirname( __DIR__, 2 ) . '/axismundi-note/includes/attachments.php';
		$subject = (int) wp_insert_post( array( 'post_title' => 'Descriptor audit', 'post_status' => 'draft' ) );
		$result = axismundi_media_relations_replace(
			array( 'post_id' => $subject, 'type' => 'post' ), 'audit-descriptor',
			array( array( 'object_attachment_id' => $ids[0], 'predicate' => 'as:attachment', 'role' => 'content' ) ), 'usage', false
		);
		$check( ! is_wp_error( $result ) && array( axismundi_op_attachment_descriptor( $ids[0] ) )
			=== axismundi_note_attachment_descriptors( get_post( $subject ) )['attachments'], 'Legacy Note relations use OP core descriptors' );
	}
	$check( 'Image' === ( $first['type'] ?? null ) && ! isset( $first['usedIn'] )
		&& str_contains( $first['likes'] ?? '', '/collections/' )
		&& str_contains( $first['shares'] ?? '', '/collections/' ), 'Core Image exposes canonical reactions and no usedIn' );
	$request = new WP_REST_Request( 'GET', '/' . AXISMUNDI_AP_ID_NAMESPACE . '/media/' . $ids[0] . '/used-in' );
	$check( 404 === rest_do_request( $request )->get_status(), 'Legacy used-in route no longer exists' );
} finally {
	$wpdb->query( 'ROLLBACK' );
	wp_cache_delete( 'ax_op_attachment_sensitive_migrated', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	if ( false !== $old_migration ) { update_option( 'ax_op_attachment_sensitive_migrated', $old_migration, false ); }
	if ( defined( 'AXISMUNDI_MEDIA_MODE_OPTION' ) ) {
		wp_cache_delete( AXISMUNDI_MEDIA_MODE_OPTION, 'options' );
		if ( false !== $old_media_mode ) { update_option( AXISMUNDI_MEDIA_MODE_OPTION, $old_media_mode ); }
	}
}
