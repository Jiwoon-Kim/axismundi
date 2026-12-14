<?php
/** Local deletion cleanup; identity and public key history survive. @package AxismundiActors */
defined( 'ABSPATH' ) || exit;

/** Caller owns the transaction and has locked the Actor and identity. */
function axismundi_actors_cleanup_deleted_actor( int $id ) : bool {
	global $wpdb;
	if ( $id > 0 && $id === (int) get_option( 'ax_actors_system_actor_id', 0 ) ) { return false; }
	$now = current_time( 'mysql', true );
	return false !== $wpdb->query( $wpdb->prepare(
		'UPDATE %i SET secret_box = NULL, retired_at = COALESCE(retired_at, %s) WHERE identity_id = %d',
		axismundi_actors_signing_keys_table(), $now, $id
	) ) && false !== $wpdb->update( axismundi_actors_actors_table(), array( 'preferred_username' => null, 'local_handle_key' => null, 'handle_locked_at' => null ), array( 'identity_id' => $id ) )
		&& false !== $wpdb->query( $wpdb->prepare(
			"DELETE FROM %i WHERE identity_id = %d AND address_type IN ('acct','local_handle','former_handle')",
			axismundi_actors_addresses_table(), $id
		) );
}

/** Local slug cleanup only: remote discovery addresses retain their existing semantics. */
function axismundi_actors_migrate_handle_slugs() : bool {
	global $wpdb;
	if ( false === $wpdb->query( 'START TRANSACTION' ) ) { return false; }
	$ok = false;
	try {
		$ok = false !== $wpdb->query( $wpdb->prepare(
			"UPDATE %i a INNER JOIN %i i ON i.id = a.identity_id
			 SET a.preferred_username = NULL, a.local_handle_key = NULL, a.handle_locked_at = NULL
			 WHERE i.origin = 'local' AND i.status = 'tombstone'",
			axismundi_actors_actors_table(), axismundi_actors_identities_table()
		) ) && false !== $wpdb->query( $wpdb->prepare(
			"DELETE ad FROM %i ad INNER JOIN %i i ON i.id = ad.identity_id WHERE i.origin = 'local' AND (
			 (ad.address_type = 'acct' AND ad.address LIKE %s) OR ad.address_type = 'former_handle'
			 OR (ad.address_type = 'local_handle' AND ad.status IN ('reserved', 'redirect'))
			 OR (i.status = 'tombstone' AND ad.address_type IN ('acct', 'local_handle')) )",
			axismundi_actors_addresses_table(), axismundi_actors_identities_table(), '@%'
		) ) && axismundi_actors_backfill_local_acct_addresses() && false !== $wpdb->query( 'COMMIT' );
		return $ok;
	} finally {
		if ( ! $ok ) { $wpdb->query( 'ROLLBACK' ); }
	}
}

/** Caller owns the migration transaction. WebFinger reads never repair these rows. */
function axismundi_actors_backfill_local_acct_addresses() : bool {
	if ( ! axismundi_actors_webfinger_enabled() ) { return true; }
	global $wpdb;
	$authority = axismundi_actors_webfinger_authority();
	$addresses = axismundi_actors_addresses_table();
	$actors = $wpdb->get_results( $wpdb->prepare(
		"SELECT a.identity_id, a.actor_type, a.preferred_username FROM %i a INNER JOIN %i i ON i.id = a.identity_id
		 WHERE i.origin = 'local' AND i.status <> 'tombstone' AND a.preferred_username <> '' ORDER BY a.identity_id FOR UPDATE",
		axismundi_actors_actors_table(), axismundi_actors_identities_table()
	), ARRAY_A );
	if ( $wpdb->last_error || ! is_array( $actors ) ) { return false; }
	foreach ( $actors as $actor ) {
		$id = (int) $actor['identity_id'];
		$handle = strtolower( $actor['preferred_username'] );
		if ( ! axismundi_actors_is_valid_handle( $handle ) ) { continue; }
		$acct = $handle . '@' . $authority;
		$current = $wpdb->get_var( $wpdb->prepare(
			"SELECT id FROM %i WHERE identity_id = %d AND address_type = 'acct' AND BINARY address = %s
			 AND actor_kind = %s AND status = 'primary' AND verified_at IS NOT NULL LIMIT 1",
			$addresses, $id, $acct, $actor['actor_type']
		) );
		if ( $wpdb->last_error || ( ! $current && ! axismundi_actors_sync_local_acct_address( $id, $handle ) ) ) { return false; }
		if ( false === $wpdb->query( $wpdb->prepare(
			"DELETE FROM %i WHERE identity_id = %d AND address_type = 'acct' AND BINARY address <> %s",
			$addresses, $id, $acct
		) ) ) { return false; }
	}
	return true;
}

/** Replay-safe upgrade. Keep the nullable UNIQUE index; dead rows release their value. */
function axismundi_actors_migrate_deletion_cleanup() : bool {
	global $wpdb;
	if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
		return false;
	}
	$committed = false;
	try {
		$keys = $wpdb->query( $wpdb->prepare(
			"UPDATE %i k LEFT JOIN %i i ON i.id = k.identity_id LEFT JOIN %i a ON a.identity_id = k.identity_id
			 SET k.secret_box = NULL, k.retired_at = COALESCE(k.retired_at, %s)
			 WHERE i.id IS NULL OR a.identity_id IS NULL OR i.status = 'tombstone'",
			axismundi_actors_signing_keys_table(), axismundi_actors_identities_table(), axismundi_actors_actors_table(), current_time( 'mysql', true )
		) );
		$handles = $wpdb->query( $wpdb->prepare(
			"UPDATE %i a INNER JOIN %i i ON i.id = a.identity_id SET a.local_handle_key = NULL
			 WHERE i.origin = 'local' AND i.status = 'tombstone'",
			axismundi_actors_actors_table(), axismundi_actors_identities_table()
		) );
		$addresses = $wpdb->query( $wpdb->prepare(
			"DELETE ad FROM %i ad INNER JOIN %i i ON i.id = ad.identity_id
			 WHERE i.origin = 'local' AND i.status = 'tombstone' AND ad.address_type IN ('acct','local_handle','former_handle')",
			axismundi_actors_addresses_table(), axismundi_actors_identities_table()
		) );
		if ( false === $keys || false === $handles || false === $addresses || false === $wpdb->query( 'COMMIT' ) ) {
			return false;
		}
		$committed = true;
	} finally {
		if ( ! $committed ) {
			$wpdb->query( 'ROLLBACK' );
		}
	}
	return true;
}
