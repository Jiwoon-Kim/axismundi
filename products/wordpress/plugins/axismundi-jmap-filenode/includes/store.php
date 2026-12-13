<?php
namespace Axismundi\Jmap\FileNode;
defined( 'ABSPATH' ) || exit;

const CAPABILITY = 'urn:ietf:params:jmap:filenode';
const TYPES = array( 'Directory', 'File', 'SymLink' );
const MAX_DEPTH = 32;
const MAX_NAME = 255;
const MAX_SCAN = 5000;
const HISTORY = 2048;

function table( string $name ) : string {
	global $wpdb;
	return $wpdb->prefix . 'ax_jmap_filenode_' . $name;
}

function maybe_install() : void {
	if ( ! dependencies_ready() || '2' === get_option( 'ax_jmap_filenode_schema' ) ) { return; }
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$nodes = table( 'nodes' ); $state = table( 'state' ); $changes = table( 'changes' ); $shares = table( 'shares' );
	$charset = $wpdb->get_charset_collate();
	dbDelta( "CREATE TABLE {$nodes} (
		account_id varchar(65) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		id varchar(65) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		parent_id varchar(65) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
		name varbinary(255) NOT NULL,
		node_type varchar(16) NOT NULL,
		blob_id varchar(65) DEFAULT NULL,
		size bigint unsigned DEFAULT NULL,
		media_type varchar(255) DEFAULT NULL,
		executable tinyint unsigned NOT NULL DEFAULT 0,
		target text DEFAULT NULL,
		role varchar(32) DEFAULT NULL,
		created varchar(35) NOT NULL,
		modified varchar(35) NOT NULL,
		accessed varchar(35) DEFAULT NULL,
		changed varchar(35) NOT NULL,
		PRIMARY KEY  (account_id,id),
		UNIQUE KEY siblings (account_id,parent_id,name)
	) ENGINE=InnoDB {$charset};
	CREATE TABLE {$state} (
		account_id varchar(65) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		modseq bigint unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY  (account_id)
	) ENGINE=InnoDB {$charset};
	CREATE TABLE {$changes} (
		account_id varchar(65) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		modseq bigint unsigned NOT NULL,
		node_id varchar(65) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		operation varchar(12) NOT NULL,
		PRIMARY KEY  (account_id,modseq)
	) ENGINE=InnoDB {$charset};
	CREATE TABLE {$shares} (
		account_id varchar(65) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		directory_id varchar(65) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		principal_id varchar(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		rights_json text NOT NULL,
		PRIMARY KEY  (account_id,directory_id,principal_id)
	) ENGINE=InnoDB {$charset};" );
	foreach ( array( $nodes, $state, $changes, $shares ) as $table ) {
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { return; }
	}
	$operation = $wpdb->get_row( $wpdb->prepare( "SHOW COLUMNS FROM %i WHERE Field='operation'", $changes ), ARRAY_A );
	if ( 'varchar(12)' === ( $operation['Type'] ?? null ) ) { update_option( 'ax_jmap_filenode_schema', '2', false ); }
}

function checked( $result ) {
	global $wpdb;
	if ( false === $result || $wpdb->last_error ) { throw new \RuntimeException( 'FileNode storage unavailable: ' . $wpdb->last_error ); }
	return $result;
}

function clock( string $account ) : int {
	global $wpdb;
	return (int) checked( $wpdb->get_var( $wpdb->prepare( 'SELECT modseq FROM %i WHERE account_id=%s', table( 'state' ), $account ) ) );
}

/** Read a coherent InnoDB snapshot without changing the Account clock. */
function snapshot( callable $read ) {
	global $wpdb;
	checked( $wpdb->query( 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY' ) );
	try { return $read(); } finally { $wpdb->query( 'ROLLBACK' ); }
}

function nodes( string $account ) : array {
	global $wpdb;
	$rows = checked( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE account_id=%s ORDER BY id LIMIT %d', table( 'nodes' ), $account, MAX_SCAN + 1 ), ARRAY_A ) );
	if ( count( $rows ) > MAX_SCAN ) { throw new \Axismundi\Jmap\MethodError( 'requestTooLarge' ); }
	return array_column( $rows, null, 'id' );
}

/** Caller owns the transaction and keeps content locks through commit. */
function write_node_locked( string $account, string $id, ?array $input ) : void {
	global $wpdb;
	if ( ! \Axismundi\Jmap\valid_id( $id ) || ! \Axismundi\Jmap\account_actor( $account ) ) { throw new \InvalidArgumentException( 'Invalid node identity.' ); }
	checked( $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (account_id,modseq) VALUES (%s,0)', table( 'state' ), $account ) ) );
	$seq = (int) checked( $wpdb->get_var( $wpdb->prepare( 'SELECT modseq FROM %i WHERE account_id=%s FOR UPDATE', table( 'state' ), $account ) ) ) + 1;
	$tree = nodes( $account );
	$old = $tree[$id] ?? null;
	$where = array( 'account_id' => $account, 'id' => $id );
	if ( null === $input ) {
		if ( ! $old || in_array( $id, array_column( $tree, 'parent_id' ), true ) ) { throw new \InvalidArgumentException( 'Not an existing leaf.' ); }
		checked( $wpdb->delete( table( 'nodes' ), $where ) );
	} else {
		$type = $input['@type'] ?? $old['node_type'] ?? null;
		$name = $input['name'] ?? $old['name'] ?? null;
		$parent = array_key_exists( 'parentId', $input ) ? ( $input['parentId'] ?? '' ) : ( $old['parent_id'] ?? '' );
		if ( ! in_array( $type, TYPES, true ) || ( $old && $old['node_type'] !== $type ) || ! is_string( $name )
			|| '' === $name || strlen( $name ) > MAX_NAME || in_array( $name, array( '.', '..' ), true )
			|| preg_match( '~[/\x00]~', $name ) || ! \Normalizer::isNormalized( $name, \Normalizer::FORM_C ) ) { throw new \InvalidArgumentException( 'Invalid node name or type.' ); }
		$depth = 0;
		for ( $cursor = $parent; '' !== $cursor; $cursor = $tree[$cursor]['parent_id'] ) {
			if ( $id === $cursor || 'Directory' !== ( $tree[$cursor]['node_type'] ?? null ) || ++$depth > MAX_DEPTH ) {
				throw new \InvalidArgumentException( 'Invalid parent or excessive depth.' );
			}
		}
		$now = gmdate( 'Y-m-d\TH:i:s\Z' );
		$row = array( 'parent_id' => $parent, 'node_type' => $type, 'name' => $name, 'changed' => $now,
			'created' => $input['created'] ?? $old['created'] ?? $now, 'modified' => $input['modified'] ?? $now,
			'accessed' => $input['accessed'] ?? $old['accessed'] ?? null );
		foreach ( array( 'blobId' => 'blob_id', 'size' => 'size', 'mediaType' => 'media_type', 'executable' => 'executable', 'target' => 'target', 'role' => 'role' ) as $field => $column ) {
			if ( array_key_exists( $field, $input ) ) { $row[$column] = $input[$field]; }
		}
		checked( $old ? $wpdb->update( table( 'nodes' ), $row, $where ) : $wpdb->insert( table( 'nodes' ), $where + $row ) );
	}
	checked( $wpdb->update( table( 'state' ), array( 'modseq' => $seq ), array( 'account_id' => $account ) ) );
	checked( $wpdb->insert( table( 'changes' ), array( 'account_id' => $account, 'modseq' => $seq, 'node_id' => $id, 'operation' => null === $input ? 'destroyed' : ( $old ? 'updated' : 'created' ) ) ) );
	checked( $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE account_id=%s AND modseq<=%d', table( 'changes' ), $account, max( 0, $seq - HISTORY ) ) ) );
}

/** Internal fixture writer; protocol writes also maintain Blob bindings. */
function write_node( string $account, string $id, ?array $input ) : void {
	global $wpdb;
	checked( $wpdb->query( 'START TRANSACTION' ) );
	try {
		write_node_locked( $account, $id, $input );
		checked( $wpdb->query( 'COMMIT' ) );
	} catch ( \Throwable $e ) {
		$wpdb->query( 'ROLLBACK' );
		throw $e;
	}
}
