<?php
namespace Axismundi\Jmap\FileNode;
defined( 'ABSPATH' ) || exit;

const CAPABILITY = 'urn:ietf:params:jmap:filenode';
const TYPES = array( 'Directory', 'File', 'SymLink' );
const MAX_DEPTH = 32;
const MAX_NAME = 255;
const MAX_SCAN = 5000;
const HISTORY = 2048;
const SCHEMA = '5';
const RIGHTS = array( 'mayRead', 'mayAddChildren', 'mayRename', 'mayDelete', 'mayModifyContent', 'mayShare' );

function table( string $name ) : string {
	global $wpdb;
	return $wpdb->prefix . 'ax_jmap_filenode_' . $name;
}

function maybe_install() : void {
	$previous = get_option( 'ax_jmap_filenode_schema' );
	if ( ! dependencies_ready() || SCHEMA === $previous ) { return; }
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
		share_floor bigint unsigned NOT NULL DEFAULT 0,
		rights_floor bigint unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY  (account_id)
	) ENGINE=InnoDB {$charset};
	CREATE TABLE {$changes} (
		account_id varchar(65) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		modseq bigint unsigned NOT NULL,
		node_id varchar(65) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		operation varchar(12) NOT NULL,
		audience mediumtext DEFAULT NULL,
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
	$columns = array_column( (array) $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $changes ), ARRAY_A ), 'Type', 'Field' );
	$state_columns = array_column( (array) $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $state ), ARRAY_A ), 'Type', 'Field' );
	if ( 'varchar(12)' === ( $columns['operation'] ?? null ) && 'mediumtext' === ( $columns['audience'] ?? null ) && isset( $state_columns['share_floor'], $state_columns['rights_floor'] ) ) {
		// Change rows written before schema 4 do not record what share recipients could see, so a recipient
		// cannot calculate changes across them: their state must start at or after this point. Schema 5 only
		// adds rights_floor, so an upgrade from 4 keeps the floor it has.
		if ( '4' !== $previous && false === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET share_floor=modseq', $state ) ) ) { return; }
		update_option( 'ax_jmap_filenode_schema', SCHEMA, false );
	}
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

/** Directory id => Principal id => rights (each of RIGHTS as a bool), for one Account. */
function shares_of( string $account ) : array {
	global $wpdb;
	$result = array();
	foreach ( checked( $wpdb->get_results( $wpdb->prepare( 'SELECT directory_id,principal_id,rights_json FROM %i WHERE account_id=%s', table( 'shares' ), $account ), ARRAY_A ) ) as $row ) {
		$result[ (string) $row['directory_id'] ][ (string) $row['principal_id'] ] = stored_rights( (string) $row['rights_json'] );
	}
	return $result;
}

function stored_rights( string $json ) : array {
	$stored = json_decode( $json, true );
	$rights = array();
	foreach ( RIGHTS as $name ) { $rights[$name] = is_array( $stored ) && true === ( $stored[$name] ?? false ); }
	return $rights;
}

/**
 * The tree (id, parent_id, node_type, blob_id) and the access lists read by one statement, so both come
 * from the same moment without opening a transaction: callers may already be inside one.
 */
function tree_and_shares( string $account ) : array {
	global $wpdb;
	$rows = checked( $wpdb->get_results( $wpdb->prepare(
		'SELECT %s AS k,id AS a,parent_id AS b,node_type AS c,blob_id AS d FROM %i WHERE account_id=%s
		UNION ALL SELECT %s,directory_id,principal_id,rights_json,NULL FROM %i WHERE account_id=%s',
		'n', table( 'nodes' ), $account, 's', table( 'shares' ), $account ), ARRAY_A ) );
	$tree = $shares = array();
	foreach ( $rows as $row ) {
		if ( 'n' === $row['k'] ) {
			$tree[ (string) $row['a'] ] = array( 'id' => (string) $row['a'], 'parent_id' => (string) $row['b'], 'node_type' => (string) $row['c'], 'blob_id' => $row['d'] );
		} else { $shares[ (string) $row['a'] ][ (string) $row['b'] ] = stored_rights( (string) $row['c'] ); }
	}
	if ( count( $tree ) > MAX_SCAN ) { throw new \Axismundi\Jmap\MethodError( 'requestTooLarge' ); }
	return array( $tree, $shares );
}

/** The node and its ancestors, nearest first; an id no longer in the tree contributes nothing. */
function lineage( ?string $id, array $tree ) : array {
	$ids = array();
	for ( $cursor = $id; null !== $cursor && '' !== $cursor && isset( $tree[$cursor] ) && count( $ids ) <= MAX_DEPTH; $cursor = (string) $tree[$cursor]['parent_id'] ) {
		$ids[] = $cursor;
	}
	return $ids;
}

/** The node and everything beneath it. */
function subtree( string $id, array $tree ) : array {
	$children = array();
	foreach ( $tree as $row ) { $children[ (string) $row['parent_id'] ][] = (string) $row['id']; }
	$ids = array();
	for ( $queue = array( $id ); $queue; ) {
		$key = array_shift( $queue );
		if ( isset( $ids[$key] ) || ! isset( $tree[$key] ) ) { continue; }
		$ids[$key] = true;
		foreach ( $children[$key] ?? array() as $child ) { $queue[] = $child; }
	}
	return array_keys( $ids );
}

/**
 * Caller owns the transaction and keeps content locks through commit. `$share_with`, for a Directory, is its
 * complete new access list (Principal id => rights); null leaves the list as it is.
 *
 * Each change row records, for every Principal that can discover any node it touches, how each of those
 * nodes looked to that Principal just before and just after the change: 0 when not discoverable, otherwise
 * VISIBLE plus the bits of its rights (see visibility()). The touched nodes are the node, its subtree and
 * its paths before and after. A share recipient's FileNode/changes reads only these records, never the
 * current tree, so it can tell what they could see at any state in the window and never names a node
 * they never saw (draft-ietf-jmap-filenode-22 section 6).
 */
/** A node not discoverable is 0; otherwise this bit is set, with bit i for RIGHTS[i]. */
const VISIBLE = 64;

function visibility( View $view, string $id ) : int {
	if ( ! $view->discoverable( $id ) ) { return 0; }
	$bits = VISIBLE;
	foreach ( RIGHTS as $i => $name ) { if ( $view->rights( $id )[$name] ) { $bits |= 1 << $i; } }
	return $bits;
}

/**
 * Principal => [node id => [before, after]] for every node of the change whose visibility to that Principal
 * is not 0 on at least one side. `$later` and `$after` are the access lists and tree once the change is made.
 */
function audience( string $id, array $tree, array $shares, array $after, array $later ) : array {
	$nodes = array_unique( array_merge( lineage( $id, $tree ), lineage( $id, $after ), subtree( $id, $tree ) ) );
	$principals = array();
	foreach ( array( $shares, $later ) as $lists ) {
		foreach ( $lists as $entries ) {
			foreach ( $entries as $principal => $rights ) { if ( in_array( true, $rights, true ) ) { $principals[ (string) $principal ] = true; } }
		}
	}
	$result = array();
	foreach ( array_keys( $principals ) as $principal ) {
		$then = View::through( $tree, $shares, array( (string) $principal ) );
		$now = View::through( $after, $later, array( (string) $principal ) );
		foreach ( $nodes as $node ) {
			$pair = array( visibility( $then, $node ), visibility( $now, $node ) );
			if ( $pair[0] || $pair[1] ) { $result[ (string) $principal ][$node] = $pair; }
		}
	}
	ksort( $result, SORT_STRING );
	return $result;
}

function write_node_locked( string $account, string $id, ?array $input, ?array $share_with = null ) : void {
	global $wpdb;
	if ( ! \Axismundi\Jmap\valid_id( $id ) || ! \Axismundi\Jmap\account_actor( $account ) ) { throw new \InvalidArgumentException( 'Invalid node identity.' ); }
	checked( $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (account_id,modseq) VALUES (%s,0)', table( 'state' ), $account ) ) );
	$seq = (int) checked( $wpdb->get_var( $wpdb->prepare( 'SELECT modseq FROM %i WHERE account_id=%s FOR UPDATE', table( 'state' ), $account ) ) ) + 1;
	$tree = nodes( $account );
	$shares = shares_of( $account );
	$old = $tree[$id] ?? null;
	$where = array( 'account_id' => $account, 'id' => $id );
	$old_parent = $old ? (string) $old['parent_id'] : null;
	$new_parent = null === $input ? $old_parent : ( array_key_exists( 'parentId', $input ) ? (string) ( $input['parentId'] ?? '' ) : ( $old_parent ?? '' ) );
	$before = $shares[$id] ?? array();
	$edited = array();
	if ( null !== $share_with ) {
		foreach ( array_unique( array_merge( array_keys( $before ), array_keys( $share_with ) ) ) as $principal ) {
			if ( ( $before[$principal] ?? null ) !== ( $share_with[$principal] ?? null ) ) { $edited[] = (string) $principal; }
		}
	}
	$later = $shares;
	if ( null === $input ) { unset( $later[$id] ); } elseif ( null !== $share_with ) { $later[$id] = $share_with; }
	if ( null === $input ) {
		if ( ! $old || in_array( $id, array_column( $tree, 'parent_id' ), true ) ) { throw new \InvalidArgumentException( 'Not an existing leaf.' ); }
		$audience = audience( $id, $tree, $shares, array_diff_key( $tree, array( $id => true ) ), $later );
		checked( $wpdb->delete( table( 'nodes' ), $where ) );
		if ( $before ) { checked( $wpdb->delete( table( 'shares' ), array( 'account_id' => $account, 'directory_id' => $id ) ) ); }
	} else {
		$type = $input['@type'] ?? $old['node_type'] ?? null;
		$name = $input['name'] ?? $old['name'] ?? null;
		$parent = $new_parent;
		if ( ! in_array( $type, TYPES, true ) || ( $old && $old['node_type'] !== $type ) || ! is_string( $name )
			|| '' === $name || strlen( $name ) > MAX_NAME || in_array( $name, array( '.', '..' ), true )
			|| preg_match( '~[/\x00]~', $name ) || ! \Normalizer::isNormalized( $name, \Normalizer::FORM_C ) ) { throw new \InvalidArgumentException( 'Invalid node name or type.' ); }
		if ( $edited && 'Directory' !== $type ) { throw new \InvalidArgumentException( 'Only a Directory has an access list.' ); }
		$depth = 0;
		for ( $cursor = $parent; '' !== $cursor; $cursor = $tree[$cursor]['parent_id'] ) {
			if ( $id === $cursor || 'Directory' !== ( $tree[$cursor]['node_type'] ?? null ) || ++$depth > MAX_DEPTH ) {
				throw new \InvalidArgumentException( 'Invalid parent or excessive depth.' );
			}
		}
		$audience = audience( $id, $tree, $shares, array( $id => array( 'id' => $id, 'parent_id' => $parent, 'node_type' => $type ) + ( $old ?? array() ) ) + $tree, $later );
		$now = gmdate( 'Y-m-d\TH:i:s\Z' );
		$row = array( 'parent_id' => $parent, 'node_type' => $type, 'name' => $name, 'changed' => $now,
			'created' => $input['created'] ?? $old['created'] ?? $now, 'modified' => $input['modified'] ?? $now,
			'accessed' => $input['accessed'] ?? $old['accessed'] ?? null );
		foreach ( array( 'blobId' => 'blob_id', 'size' => 'size', 'mediaType' => 'media_type', 'executable' => 'executable', 'target' => 'target', 'role' => 'role' ) as $field => $column ) {
			if ( array_key_exists( $field, $input ) ) { $row[$column] = $input[$field]; }
		}
		checked( $old ? $wpdb->update( table( 'nodes' ), $row, $where ) : $wpdb->insert( table( 'nodes' ), $where + $row ) );
		if ( $edited ) {
			checked( $wpdb->delete( table( 'shares' ), array( 'account_id' => $account, 'directory_id' => $id ) ) );
			foreach ( $share_with as $principal => $rights ) {
				checked( $wpdb->insert( table( 'shares' ), array( 'account_id' => $account, 'directory_id' => $id, 'principal_id' => (string) $principal, 'rights_json' => wp_json_encode( $rights ) ) ) );
			}
		}
	}
	checked( $wpdb->update( table( 'state' ), array( 'modseq' => $seq ), array( 'account_id' => $account ) ) );
	checked( $wpdb->insert( table( 'changes' ), array( 'account_id' => $account, 'modseq' => $seq, 'node_id' => $id,
		'operation' => null === $input ? 'destroyed' : ( $old ? 'updated' : 'created' ), 'audience' => $audience ? wp_json_encode( $audience ) : null ) ) );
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

/**
 * The Account's role ceiling changed, so the myRights and shareWith every user was shown may be stale. The
 * history does not record rights per ceiling, so the clock moves and every earlier state must resync.
 */
function ceiling_changed( int $actor_id ) : void {
	if ( ! preview_ready() ) { return; }
	global $wpdb;
	$account = \Axismundi\Jmap\account_id_for_actor( $actor_id );
	// MySQL assigns left to right: rights_floor receives the new modseq.
	checked( $wpdb->query( $wpdb->prepare( 'UPDATE %i SET modseq=modseq+1, rights_floor=modseq WHERE account_id=%s', table( 'state' ), $account ) ) );
}
add_action( 'axismundi_jmap_account_ceiling_changed', __NAMESPACE__ . '\\ceiling_changed' );
