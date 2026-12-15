<?php
/** One-time migration of stored public Account IDs. Internal Actor keys stay unchanged. */
namespace Axismundi\Jmap;

defined( 'ABSPATH' ) || exit;

function migrate_account_ids() : bool {
	global $wpdb;
	$version_key = 'ax_jmap_db_version';
	$legacy = '^a[1-9][0-9]*$';
	$canonical_uuid = '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$';
	$actors = axismundi_actors_actors_table();
	$tables = array_map( __NAMESPACE__ . '\\TodoPoc\\table', array( 'accounts', 'lists', 'todos', 'changes' ) );
	foreach ( array( 'nodes', 'state', 'changes', 'shares' ) as $suffix ) {
		$tables[] = $wpdb->prefix . 'ax_jmap_filenode_' . $suffix;
	}
	$query = static function ( $sql ) use ( $wpdb ) {
		$result = $wpdb->query( $sql );
		if ( false === $result ) { throw new \RuntimeException( 'Account ID migration query failed.' ); }
		return $result;
	};
	$foreign_keys = null;
	$users = array();
	try {
		$query( 'START TRANSACTION' );
		$query( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s FOR UPDATE', $wpdb->options, $version_key ) );
		$version = $wpdb->get_var( null );
		if ( '2' === $version ) {
			$query( 'COMMIT' );
			wp_cache_delete( $version_key, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			return true;
		}
		if ( '1' !== $version ) { throw new \RuntimeException( 'Unexpected Account schema version.' ); }
		// Rewrite both ends of Todo foreign keys in the same transaction. Each
		// existing key is mapped identically, without merging or dropping rows.
		$query( 'SELECT @@SESSION.foreign_key_checks' );
		$foreign_keys = (int) $wpdb->get_var( null );
		$query( 'SET SESSION foreign_key_checks=0' );
		foreach ( array_merge( $tables, array( $wpdb->usermeta, $wpdb->options ) ) as $table ) {
			$query( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table ) );
			$engine = $wpdb->get_var( null );
			if ( null === $engine && in_array( $table, $tables, true ) ) { continue; }
			if ( 'InnoDB' !== $engine ) { throw new \RuntimeException( 'Account ID migration requires InnoDB.' ); }
			if ( ! in_array( $table, $tables, true ) ) { continue; }
			$query( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE account_id REGEXP %s', $table, $legacy ) );
			$legacy_rows = (int) $wpdb->get_var( null );
			$updated = $query( $wpdb->prepare(
				"UPDATE %i t JOIN %i a ON t.account_id=CONCAT('a',a.id) SET t.account_id=CONCAT('a',REPLACE(LOWER(a.uuid),'-','')) WHERE a.origin='local' AND LOWER(a.uuid) REGEXP %s",
				$table, $actors, $canonical_uuid
			) );
			if ( $legacy_rows !== $updated && str_starts_with( $table, $wpdb->prefix . 'ax_jmap_filenode_' ) ) {
				// FileNode has no Actor FK. Keep deleted Actors' data detached
				// rather than assigning it to a future holder of the old row ID.
				$updated += $query( $wpdb->prepare(
					"UPDATE %i t LEFT JOIN %i a ON t.account_id=CONCAT('a',a.id) SET t.account_id=CONCAT('orphan-',t.account_id) WHERE t.account_id REGEXP %s AND a.id IS NULL",
					$table, $actors, $legacy
				) );
			}
			if ( $legacy_rows !== $updated ) { throw new \RuntimeException( 'A stored Account ID has no valid local Actor.' ); }
		}
		$meta_key = '^ax_jmap_primary_[0-9a-f]{64}$';
		$query( $wpdb->prepare( 'SELECT DISTINCT user_id FROM %i WHERE meta_key REGEXP %s AND meta_value REGEXP %s', $wpdb->usermeta, $meta_key, $legacy ) );
		$users = $wpdb->get_col( null );
		if ( is_multisite() ) {
			// Old preferences were network-global despite site-local numeric IDs.
			// Preserve them for other sites and copy each site's matching selections.
			$query( $wpdb->prepare(
				"INSERT INTO %i (user_id,meta_key,meta_value) SELECT m.user_id,CONCAT(%s,m.meta_key),CONCAT('a',REPLACE(LOWER(a.uuid),'-','')) FROM %i m JOIN %i a ON m.meta_value=CONCAT('a',a.id) LEFT JOIN %i n ON n.user_id=m.user_id AND n.meta_key=CONCAT(%s,m.meta_key) WHERE n.umeta_id IS NULL AND m.meta_key REGEXP %s AND a.origin='local' AND LOWER(a.uuid) REGEXP %s",
				$wpdb->usermeta, $wpdb->prefix, $wpdb->usermeta, $actors, $wpdb->usermeta, $wpdb->prefix, $meta_key, $canonical_uuid
			) );
		} else {
			$query( $wpdb->prepare(
				"UPDATE %i m LEFT JOIN %i a ON m.meta_value=CONCAT('a',a.id) AND a.origin='local' AND LOWER(a.uuid) REGEXP %s SET m.meta_value=COALESCE(CONCAT('a',REPLACE(LOWER(a.uuid),'-','')),'') WHERE m.meta_key REGEXP %s AND m.meta_value REGEXP %s",
				$wpdb->usermeta, $actors, $canonical_uuid, $meta_key, $legacy
			) );
		}
		$query( $wpdb->prepare( 'UPDATE %i SET option_value=%s WHERE option_name=%s', $wpdb->options, '2', $version_key ) );
		$query( 'COMMIT' );
	} catch ( \Throwable $error ) {
		$wpdb->query( 'ROLLBACK' );
		error_log( 'JMAP Account ID migration failed: ' . $error->getMessage() );
		return false;
	} finally {
		if ( null !== $foreign_keys ) { $wpdb->query( $wpdb->prepare( 'SET SESSION foreign_key_checks=%d', $foreign_keys ) ); }
	}
	wp_cache_delete( $version_key, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	foreach ( $users as $user ) { wp_cache_delete( (int) $user, 'user_meta' ); }
	return true;
}
