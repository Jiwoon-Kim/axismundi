<?php
/**
 * SSH-only: wp eval-file ap-cutover.php rehearsal|live [apply confirm].
 * Install, pause Bridge, drain claims, then define the encryption constant.
 * Keep the site quiescent and back up its DB and config before applying.
 */
defined( 'WP_CLI' ) && WP_CLI || exit( 1 );
$target = $args[0] ?? '';
if ( ! in_array( $target, array( 'rehearsal', 'live' ), true ) ) {
	throw new RuntimeException( 'Specify rehearsal or live as the first argument.' );
}
if ( 'rehearsal' === $target && ( 'ax_ap_rehearsal' !== DB_NAME || 'local' !== wp_get_environment_type()
	|| ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL
	|| ! defined( 'DISABLE_WP_CRON' ) || ! DISABLE_WP_CRON ) ) {
	throw new RuntimeException( 'Rehearsal requires the isolated DB with external HTTP and cron disabled.' );
}
$completion = 'ax_ap_cutover_migrated';
if ( array( $target, 'apply', 'confirm' ) !== $args || get_option( $completion, false ) ) {
	if ( get_option( $completion, false ) ) { WP_CLI::log( 'Already migrated; inventory only.' ); }
	require __DIR__ . '/inspect-ap-cutover.php';
	return;
}
if ( ! defined( 'AXISMUNDI_ACTORS_KEY_ENCRYPTION_KEY' )
	|| 32 !== strlen( axismundi_actors_signing_encryption_key() )
	|| '1' !== (string) get_option( 'axismundi_activitypub_bridge_delivery_paused', '0' ) ) {
	throw new RuntimeException( 'Apply requires a paused worker, an explicit 32-byte key, and an unconverted DB.' );
}
parse_str( wp_parse_url( axismundi_ap_api_url( '/session' ), PHP_URL_QUERY ) ?? '', $rest_query );
if ( isset( $rest_query['rest_route'] ) ) {
	throw new RuntimeException( 'Pretty permalinks are required: the inbox verifier cannot reconstruct a rest_route signature target.' );
}

global $wpdb;
$run = static function ( string $sql ) use ( $wpdb ): int {
	$n = $wpdb->query( $sql );
	if ( false === $n ) { throw new RuntimeException( 'Cutover SQL failed.' ); }
	return (int) $n;
};
$table = axismundi_actors_actors_table();
$ledger = axismundi_act_activities_table();
$relations = axismundi_act_relations_table();
$prefix = $wpdb->prefix;
$actor_rows = $wpdb->get_results( $wpdb->prepare(
	"SELECT identity_id,uuid,canonical_uri,local_signing_key_id,transport_kind,status FROM %i WHERE origin='local' ORDER BY identity_id", $table
), ARRAY_A );
if ( ! $actor_rows || $wpdb->last_error ) { throw new RuntimeException( 'No readable local Actor inventory.' ); }
$map = array();
foreach ( $actor_rows as $row ) {
	$new = axismundi_ap_rest_url( '/actors/' . $row['uuid'] );
	if ( $row['canonical_uri'] !== home_url( '/actors/' . $row['uuid'] ) ) {
		throw new RuntimeException( 'Actor inventory contains an unexpected URI; no data was changed.' );
	}
	$map[ $row['canonical_uri'] ] = $new;
}
$keys = array();
foreach ( $actor_rows as $row ) {
	if ( in_array( $row['status'], array( 'tombstone', 'disabled' ), true ) ) { continue; }
	$pair = axismundi_actors_generate_signing_key();
	if ( is_wp_error( $pair ) ) { throw new RuntimeException( $pair->get_error_code() ); }
	$keys[ $row['identity_id'] ] = $pair;
}
$targets = array(
	'ax_cal_event_participation', 'ax_cal_acl', 'ax_cal_calendars', 'ax_cal_calendar_list_entries',
	'ax_cal_share_invitations', 'ax_contact_cards', 'ax_contact_profile_cards', 'ax_contact_actor_profiles',
	'ax_ntf_events', 'ax_ntf_mutes', 'ax_forum_entries', 'ax_forum_entry_distributions',
	'ax_media_relations', 'ax_actor_moderators', 'ax_actor_moderator_log', 'ax_object_relations', 'ax_object_mentions',
);
$replace_json = static function ( $value ) use ( &$replace_json, $map ) {
	if ( is_string( $value ) ) { return $map[ $value ] ?? $value; }
	if ( is_array( $value ) ) { return array_map( $replace_json, $value ); }
	if ( ! is_object( $value ) ) { return $value; }
	$result = new stdClass();
	foreach ( $value as $name => $child ) {
		$updated_name = $map[ $name ] ?? $name;
		if ( property_exists( $result, $updated_name ) ) { throw new RuntimeException( 'Actor JSON keys collide.' ); }
		$result->{$updated_name} = $replace_json( $child );
	}
	return $result;
};

$report = array();
// Schema DDL must not run inside the data transaction.
Axismundi_Act_Collections::install();
$run( 'START TRANSACTION' );
try {
	$closed = axismundi_activitypub_bridge_close_cutover_deliveries();
	if ( is_wp_error( $closed ) ) { throw new RuntimeException( $closed->get_error_code() ); }
	$report['deliveries_closed'] = $closed;
	$report['follow_deleted'] = $run( $wpdb->prepare(
		"DELETE r FROM %i r JOIN %i s ON s.canonical_uri_hash=r.subject_actor_uri_hash AND BINARY s.canonical_uri=BINARY r.subject_actor_uri
		 JOIN %i o ON o.canonical_uri_hash=r.object_actor_uri_hash AND BINARY o.canonical_uri=BINARY r.object_actor_uri
		 WHERE r.relation_type='follow' AND ((s.origin='local' AND o.origin='remote') OR (s.origin='remote' AND o.origin='local'))",
		$relations, $table, $table
	) );
	$report['inbox_receipts_deleted'] = $run( $wpdb->prepare(
		"DELETE i FROM %i i JOIN %i a ON a.id=i.activity_id WHERE a.direction='outbound' AND a.local_uuid IS NOT NULL",
		$prefix . 'ax_activity_inbox', $ledger
	) );
	$report['activities_deleted'] = $run( $wpdb->prepare(
		"DELETE FROM %i WHERE direction='outbound' AND local_uuid IS NOT NULL", $ledger
	) );
	$report['projections_deleted'] = $run( $wpdb->prepare(
		"DELETE FROM %i WHERE origin='local' AND source_owner='axismundi-object-projections' AND source_kind='local-object'",
		$prefix . 'ax_objects'
	) );
	$report['objects_deleted'] = $run( $wpdb->prepare( 'DELETE FROM %i', axismundi_op_local_objects_table() ) );
	foreach ( array_merge( $targets, array( 'ax_activity_relations' ) ) as $suffix ) {
		$target = $prefix . $suffix;
		$columns = $wpdb->get_col( $wpdb->prepare(
			'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $target
		) );
		foreach ( $columns as $col ) {
			if ( ! str_ends_with( $col, '_uri' ) ) { continue; }
			foreach ( $map as $old => $new ) {
				$n = in_array( $col . '_hash', $columns, true )
					? $run( $wpdb->prepare( 'UPDATE %i SET %i=%s,%i=%s WHERE BINARY %i=BINARY %s', $target, $col, $new, $col . '_hash', hash( 'sha256', $new ), $col, $old ) )
					: $run( $wpdb->prepare( 'UPDATE %i SET %i=%s WHERE BINARY %i=BINARY %s', $target, $col, $new, $col, $old ) );
				if ( $n ) { $report['uri_rewrites'][ $target . '.' . $col ] = ( $report['uri_rewrites'][ $target . '.' . $col ] ?? 0 ) + $n; }
			}
		}
	}
	$profiles = $prefix . 'ax_contact_profile_cards';
	$has_provenance = $wpdb->get_var( $wpdb->prepare(
		"SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND COLUMN_NAME='provenance_json'",
		$profiles
	) );
	if ( (int) $has_provenance > 0 ) {
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT provenance_json FROM %i WHERE provenance_json IS NOT NULL AND provenance_json<>''", $profiles ) ) as $json ) {
			$before = json_decode( $json, false, 512, JSON_THROW_ON_ERROR );
			$rewritten = $replace_json( $before );
			if ( wp_json_encode( $before ) !== wp_json_encode( $rewritten ) ) {
				$n = $run( $wpdb->prepare( 'UPDATE %i SET provenance_json=%s WHERE BINARY provenance_json=BINARY %s', $profiles, wp_json_encode( $rewritten ), $json ) );
				$report['uri_rewrites'][ $profiles . '.provenance_json' ] = ( $report['uri_rewrites'][ $profiles . '.provenance_json' ] ?? 0 ) + $n;
			}
		}
	}
	foreach ( $actor_rows as $row ) {
		$id = (int) $row['identity_id'];
		$new = $map[ $row['canonical_uri'] ];
		if ( 1 !== $run( $wpdb->prepare(
			"UPDATE %i SET canonical_uri=%s,canonical_uri_hash=%s WHERE identity_id=%d AND origin='local' AND BINARY canonical_uri=BINARY %s",
			$table, $new, hash( 'sha256', $new ), $id, $row['canonical_uri']
		) ) ) { throw new RuntimeException( 'Actor inventory changed during apply.' ); }
		if ( ! isset( $keys[ $id ] ) ) { continue; }
		$previous = $row['local_signing_key_id'] ? $wpdb->get_var( $wpdb->prepare(
			'SELECT fingerprint FROM %i WHERE id=%d AND identity_id=%d', axismundi_actors_signing_keys_table(), $row['local_signing_key_id'], $id
		) ) : null;
		if ( ! axismundi_actors_store_signing_key( $id, $keys[ $id ], $previous, $row['transport_kind'] ) ) {
			throw new RuntimeException( 'Could not store replacement signing key.' );
		}
		$actor = axismundi_actors_get_by_identity( $id );
		if ( ! $actor || ! Axismundi_Act_Collections::seed_fixed( $actor ) ) {
			throw new RuntimeException( 'Could not seed Actor collections.' );
		}
		$snapshot = $actor ? axismundi_actors_signing_key_snapshot( $actor ) : null;
		$challenge = 'isolated-cutover:' . $new;
		if ( ! $snapshot || $snapshot['fingerprint'] !== $keys[ $id ]['fingerprint']
			|| ! openssl_sign( $challenge, $signature, $snapshot['private_key'], OPENSSL_ALGO_SHA256 )
			|| 1 !== openssl_verify( $challenge, $signature, $snapshot['public_key_pem'], OPENSSL_ALGO_SHA256 ) ) {
			throw new RuntimeException( 'Replacement signing key failed verification.' );
		}
	}
	$report['actor_ids_rekeyed'] = count( $map );
	$report['keys_verified'] = count( $keys );
	if ( ! add_option( $completion, array( 'completed_at' => gmdate( 'c' ), 'counts' => $report ), '', false ) ) {
		throw new RuntimeException( 'Could not record the migration completion.' );
	}
	$run( 'COMMIT' );
	echo wp_json_encode( $report, JSON_PRETTY_PRINT ) . PHP_EOL;
} catch ( Throwable $error ) {
	$wpdb->query( 'ROLLBACK' );
	wp_cache_delete( $completion, 'options' );
	throw $error;
}
