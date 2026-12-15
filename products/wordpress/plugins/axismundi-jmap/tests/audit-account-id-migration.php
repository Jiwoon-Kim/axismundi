<?php
/** Exercise a real v1 migration in disposable, isolated InnoDB tables. */
defined( 'ABSPATH' ) || exit( 1 );
if ( 'local' !== wp_get_environment_type() || is_multisite() ) { exit( 1 ); }

global $wpdb;
$original = array( $wpdb->prefix, $wpdb->options, $wpdb->usermeta );
$prefix = 'axjmap_audit_' . bin2hex( random_bytes( 5 ) ) . '_';
$created = array();
$previous_errors = $wpdb->suppress_errors( true );
$query = static function ( $sql ) use ( $wpdb ) {
	$result = $wpdb->query( $sql );
	if ( false === $result ) { throw new RuntimeException( $wpdb->last_error ); }
	return $result;
};
$assert = static function ( bool $ok, string $label ) {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	echo "PASS $label\n";
};
$make = static function ( $table, $definition ) use ( $query, $wpdb, &$created ) {
	$query( $wpdb->prepare( 'CREATE TABLE %i', $table ) . " ($definition) ENGINE=InnoDB" );
	$created[] = $table;
};
try {
	$wpdb->prefix = $prefix;
	$wpdb->options = $prefix . 'options';
	$wpdb->usermeta = $prefix . 'usermeta';
	$actors = axismundi_actors_actors_table();
	$todo = $prefix . 'ax_jmap_poc_accounts';
	$lists = $prefix . 'ax_jmap_poc_lists';
	$nodes = $prefix . 'ax_jmap_filenode_nodes';
	$uuid = '01234567-89ab-4def-8923-456789abcdef';
	$id = 'a0123456789ab4def8923456789abcdef';
	$make( $actors, 'id bigint PRIMARY KEY, uuid char(36), origin varchar(16)' );
	$make( $wpdb->options, 'option_name varchar(191) PRIMARY KEY, option_value longtext' );
	$make( $wpdb->usermeta, 'umeta_id bigint AUTO_INCREMENT PRIMARY KEY, user_id bigint, meta_key varchar(191), meta_value longtext' );
	$make( $todo, 'account_id varchar(64) PRIMARY KEY, actor_id bigint' );
	$make( $lists, $wpdb->prepare( 'id bigint PRIMARY KEY, account_id varchar(64), FOREIGN KEY (account_id) REFERENCES %i (account_id)', $todo ) );
	$make( $nodes, 'id bigint, account_id varchar(65), PRIMARY KEY (id,account_id)' );
	$query( $wpdb->prepare( "INSERT INTO %i VALUES (17,%s,'local')", $actors, $uuid ) );
	$query( $wpdb->prepare( "INSERT INTO %i VALUES ('ax_jmap_db_version','1')", $wpdb->options ) );
	$query( $wpdb->prepare( "INSERT INTO %i VALUES (NULL,3,%s,'a17')", $wpdb->usermeta, 'ax_jmap_primary_' . str_repeat( 'a', 64 ) ) );
	$query( $wpdb->prepare( "INSERT INTO %i VALUES ('a17',17)", $todo ) );
	$query( $wpdb->prepare( "INSERT INTO %i VALUES (3,'a17')", $lists ) );
	$query( $wpdb->prepare( "INSERT INTO %i VALUES (1,'a17'),(1,%s),(2,'a404')", $nodes, $id ) );
	$read = static fn( $table, $col ) => $wpdb->get_col( $wpdb->prepare( 'SELECT %i FROM %i ORDER BY %i', $col, $table, $col ) );
	$assert( ! \Axismundi\Jmap\migrate_account_ids()
		&& array( '1' ) === $read( $wpdb->options, 'option_value' )
		&& array( 'a17' ) === $read( $todo, 'account_id' ) && array( 'a17' ) === $read( $lists, 'account_id' ),
		'FileNode collision rolls back previously rewritten Todo parent and child IDs' );
	$query( $wpdb->prepare( 'DELETE FROM %i WHERE id=1 AND account_id=%s', $nodes, $id ) );
	$assert( \Axismundi\Jmap\migrate_account_ids() && array( '2' ) === $read( $wpdb->options, 'option_value' )
		&& array( $id ) === $read( $todo, 'account_id' ) && array( '17' ) === $read( $todo, 'actor_id' )
		&& array( $id ) === $read( $lists, 'account_id' ) && array( $id ) === $read( $wpdb->usermeta, 'meta_value' )
		&& array( $id, 'orphan-a404' ) === $read( $nodes, 'account_id' ),
		'migration preserves Actor binding and rewrites Todo, FileNode and the primary preference' );
	$assert( \Axismundi\Jmap\migrate_account_ids() && '1' === (string) $wpdb->get_var( 'SELECT @@SESSION.foreign_key_checks' ),
		'completed migration replays and restores foreign-key checks' );
} finally {
	foreach ( array_reverse( $created ) as $table ) { $wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $table ) ); }
	[ $wpdb->prefix, $wpdb->options, $wpdb->usermeta ] = $original;
	$wpdb->suppress_errors( $previous_errors );
}
