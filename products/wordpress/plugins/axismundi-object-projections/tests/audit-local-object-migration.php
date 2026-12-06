<?php
/** Isolated local schema migration; never opens the live Object tables for writing. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }
global $wpdb;
$prefix = $wpdb->prefix;
$scratch = 'ax_migration_' . bin2hex( random_bytes( 6 ) ) . '_';
$force_legacy = static fn() => '1';
$check = static function ( bool $ok, string $label ) : void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	echo "PASS: $label\n";
};
$source = axismundi_op_local_objects_table();
$wpdb->prefix = $scratch;
$table = axismundi_op_local_objects_table();
add_filter( 'pre_option_ax_op_local_objects_schema', $force_legacy );
// Allow the schema installer to exercise its version gate without changing the real option.
$no_option_write = static fn( $value, $old_value ) => $old_value;
add_filter( 'pre_update_option_ax_op_local_objects_schema', $no_option_write, 10, 2 );
try {
	$check( false !== $wpdb->query( $wpdb->prepare( 'CREATE TABLE %i LIKE %i', $table, $source ) ), 'Isolated schema created' );
	$check( false !== $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE authority_uri attributed_to_uri text NOT NULL, CHANGE authority_uri_hash attributed_to_uri_hash char(64) NOT NULL', $table ) ), 'Legacy columns recreated in isolated schema' );
	$a = 'https://migration.example/actors/a';
	$b = 'https://migration.example/actors/b';
	$doc = array( 'id' => 'https://migration.example/objects/note', 'type' => 'Note', 'attributedTo' => array( $b, $a ), 'bcc' => array( $b ) );
	$json = wp_json_encode( $doc );
	$uuid = wp_generate_uuid4();
	$now = current_time( 'mysql', true );
	$check( 1 === $wpdb->insert( $table, array( 'local_uuid' => $uuid, 'object_uri' => $doc['id'], 'object_uri_hash' => hash( 'sha256', $doc['id'] ),
		'object_type' => 'Note', 'attributed_to_uri' => $a, 'attributed_to_uri_hash' => hash( 'sha256', $a ),
		'document_json' => $json, 'document_hash' => hash( 'sha256', $json ), 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now ) ), 'Legacy row with a joint-attribution document inserted' );
	$id = (int) $wpdb->insert_id;
	for ( $i = 0; $i < 2; ++$i ) {
		$check( axismundi_op_install_local_objects(), "Schema upgrade succeeds on pass $i" );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT authority_uri, document_json FROM %i WHERE id=%d', $table, $id ), ARRAY_A );
		$members = Axismundi_OP_Local_Members::addressing( $id );
		sort( $members['attributedTo'] );
		$check( $a === $row['authority_uri'] && $json === $row['document_json'] && array( $a, $b ) === $members['attributedTo']
			&& array( $b ) === $members['bcc'], "Authority, exact document and joint attribution survive pass $i" );
	}
} finally {
	foreach ( array( Axismundi_OP_Local_Members::table( true ), Axismundi_OP_Local_Members::table(), $table ) as $owned ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $owned ) );
	}
	remove_filter( 'pre_option_ax_op_local_objects_schema', $force_legacy );
	remove_filter( 'pre_update_option_ax_op_local_objects_schema', $no_option_write, 10 );
	$wpdb->prefix = $prefix;
}
