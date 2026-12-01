<?php
/** Run with wp eval-file. Inventory only: this script has no apply mode. */
defined( 'WP_CLI' ) && WP_CLI || exit( 1 );

global $wpdb;
$prefix = $wpdb->prefix;
$query  = static function ( string $sql ) use ( $wpdb ) {
	$rows = $wpdb->get_results( $sql, ARRAY_A );
	if ( '' !== $wpdb->last_error ) { throw new RuntimeException( $wpdb->last_error ); }
	return $rows;
};
$columns = static function ( string $table ) use ( $wpdb, $query ) : array {
	return $query( $wpdb->prepare(
		'SELECT COLUMN_NAME, DATA_TYPE, COLUMN_KEY FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s ORDER BY ORDINAL_POSITION',
		$table
	) );
};
$count = static function ( string $sql ) use ( $query ) : int {
	return (int) $query( $sql )[0]['n'];
};
$matches_uri = static function ( $value, array $actors ) use ( &$matches_uri ) : bool {
	if ( is_string( $value ) ) { return isset( $actors[ $value ] ); }
	if ( ! is_array( $value ) ) { return false; }
	foreach ( $value as $key => $child ) {
		if ( isset( $actors[ $key ] ) || $matches_uri( $child, $actors ) ) { return true; }
	}
	return false;
};

if ( false === $wpdb->query( 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY' ) ) {
	throw new RuntimeException( 'Could not open a read-only database snapshot.' );
}
try {
	$actor_table = $prefix . 'ax_actors';
	$acts_table  = $prefix . 'ax_activities';
	$objects     = $prefix . 'ax_local_objects';
	$local_rows  = $query( $wpdb->prepare(
		"SELECT identity_id, canonical_uri FROM %i WHERE origin='local'", $actor_table
	) );
	$actor_uris = array_fill_keys( array_column( $local_rows, 'canonical_uri' ), true );
	parse_str( wp_parse_url( axismundi_ap_api_url( '/session' ), PHP_URL_QUERY ) ?? '', $rest_query );
	$report = array(
		'blog_id' => get_current_blog_id(),
		'prefix'  => $prefix,
		'blockers' => isset( $rest_query['rest_route'] )
			? array( 'Pretty permalinks are required for inbox signature verification; REST URLs use rest_route.' ) : array(),
		'delete_candidates' => array(
			$acts_table => $count( $wpdb->prepare( "SELECT COUNT(*) n FROM %i WHERE direction='outbound' AND local_uuid IS NOT NULL", $acts_table ) ),
			$objects => $count( $wpdb->prepare( 'SELECT COUNT(*) n FROM %i', $objects ) ),
			$prefix . 'ax_objects' => $count( $wpdb->prepare(
				"SELECT COUNT(*) n FROM %i WHERE origin='local' AND source_owner='axismundi-object-projections' AND source_kind='local-object'",
				$prefix . 'ax_objects'
			) ),
		),
		'remote_follow_candidates' => $count( $wpdb->prepare(
			"SELECT COUNT(*) n FROM %i r
			 JOIN %i s ON s.canonical_uri_hash=r.subject_actor_uri_hash AND BINARY s.canonical_uri=BINARY r.subject_actor_uri
			 JOIN %i o ON o.canonical_uri_hash=r.object_actor_uri_hash AND BINARY o.canonical_uri=BINARY r.object_actor_uri
			 WHERE r.relation_type='follow' AND ((s.origin='local' AND o.origin='remote') OR (s.origin='remote' AND o.origin='local'))",
			$prefix . 'ax_activity_relations', $actor_table, $actor_table
		) ),
		'actor_rekey_candidates' => array(
			$actor_table . '.canonical_uri' => count( $local_rows ),
			$prefix . 'ax_actor_endpoints.endpoint_uri' => $count( $wpdb->prepare(
				"SELECT COUNT(*) n FROM %i e JOIN %i a ON a.identity_id=e.identity_id WHERE a.origin='local'",
				$prefix . 'ax_actor_endpoints', $actor_table
			) ),
		),
		'additional_references_review_only' => array(),
		'preserved' => array(
			'wp_posts_rows_selected' => 0,
			'attachments_selected'   => 0,
			'upload_media_records'   => $columns( $prefix . 'ax_op_media_uploads' )
				? $count( $wpdb->prepare( 'SELECT COUNT(*) n FROM %i', $prefix . 'ax_op_media_uploads' ) ) : null,
		),
	);
	$report['follow_relationships_by_origin'] = $query( $wpdb->prepare(
		"SELECT COALESCE(s.origin, 'unresolved') AS subject_origin, COALESCE(o.origin, 'unresolved') AS object_origin,
		 COUNT(*) AS rows_count FROM %i r
		 LEFT JOIN %i s ON s.canonical_uri_hash=r.subject_actor_uri_hash AND BINARY s.canonical_uri=BINARY r.subject_actor_uri
		 LEFT JOIN %i o ON o.canonical_uri_hash=r.object_actor_uri_hash AND BINARY o.canonical_uri=BINARY r.object_actor_uri
		 WHERE r.relation_type='follow' GROUP BY s.origin, o.origin ORDER BY s.origin, o.origin",
		$prefix . 'ax_activity_relations', $actor_table, $actor_table
	) );
	$report['signing_key_candidates'] = $query( $wpdb->prepare(
		"SELECT CASE WHEN k.id IS NULL THEN 'first_issue' ELSE 'reissue' END AS operation, COUNT(*) AS rows_count
		 FROM %i a LEFT JOIN %i k ON k.id=a.local_signing_key_id AND k.identity_id=a.identity_id AND k.retired_at IS NULL
		 WHERE a.origin='local' AND a.status NOT IN ('tombstone','disabled')
		 GROUP BY operation ORDER BY operation",
		$actor_table, $prefix . 'ax_actor_signing_keys'
	) );
	if ( function_exists( 'axismundi_activitypub_bridge_delivery_table' ) ) {
		$report['old_actor_delivery_candidates'] = $query( $wpdb->prepare(
			"SELECT d.status, CASE WHEN d.status='failed' THEN 'preserve_no_retry' ELSE 'close' END AS disposition,
			 COUNT(*) AS rows_count, COUNT(d.lock_token) AS claimed
			 FROM %i d JOIN %i a ON a.canonical_uri_hash=d.actor_uri_hash AND BINARY a.canonical_uri=BINARY d.actor_uri
			 WHERE a.origin='local' AND d.status IN ('queued','retrying','failed') AND d.undo_status <> 'canceled'
			 GROUP BY d.status ORDER BY d.status",
			axismundi_activitypub_bridge_delivery_table(), $actor_table
		) );
	}
	$report['wp_env_follow_cutover_candidates'] = array(
		'delete_unresolved' => 0,
		'delete_local_remote' => $report['remote_follow_candidates'],
		'retain_and_rekey_both_actors' => 0,
	);
	foreach ( $report['follow_relationships_by_origin'] as $group ) {
		if ( 'unresolved' === $group['subject_origin'] || 'unresolved' === $group['object_origin'] ) {
			$report['wp_env_follow_cutover_candidates']['delete_unresolved'] += (int) $group['rows_count'];
		} elseif ( 'local' === $group['subject_origin'] && 'local' === $group['object_origin'] ) {
			$report['wp_env_follow_cutover_candidates']['retain_and_rekey_both_actors'] += (int) $group['rows_count'];
		}
	}
	$describe_uri = static function ( string $uri ): string {
		$parts = wp_parse_url( $uri ) ?: array();
		$path = $parts['path'] ?? '';
		parse_str( $parts['query'] ?? '', $params );
		$form = isset( $params['ax_actor'] ) ? '?ax_actor='
			: ( preg_match( '~/actors/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}/?$~iD', $path ) ? '/actors/{uuid}'
				: ( preg_match( '~^/@[^/]+/?$~D', $path ) ? '/@handle' : 'other' ) );
		return ( $parts['host'] ?? '(no host)' ) . ':' . ( $parts['port'] ?? '(default)' ) . ' ' . $form;
	};
	$report['site_home'] = home_url();
	$report['local_actor_uri_groups'] = array_count_values( array_map( $describe_uri, array_keys( $actor_uris ) ) );
	$report['unresolved_follow_uri_groups'] = array();
	$report['unresolved_follow_exact_local_matches'] = array( 'subject' => 0, 'object' => 0 );
	foreach ( $query( $wpdb->prepare(
		"SELECT r.subject_actor_uri, r.object_actor_uri FROM %i r
		 LEFT JOIN %i s ON s.canonical_uri_hash=r.subject_actor_uri_hash AND BINARY s.canonical_uri=BINARY r.subject_actor_uri
		 LEFT JOIN %i o ON o.canonical_uri_hash=r.object_actor_uri_hash AND BINARY o.canonical_uri=BINARY r.object_actor_uri
		 WHERE r.relation_type='follow' AND (s.identity_id IS NULL OR o.identity_id IS NULL)",
		$prefix . 'ax_activity_relations', $actor_table, $actor_table
	) ) as $row ) {
		$pair = $describe_uri( $row['subject_actor_uri'] ) . ' -> ' . $describe_uri( $row['object_actor_uri'] );
		$report['unresolved_follow_uri_groups'][ $pair ] = ( $report['unresolved_follow_uri_groups'][ $pair ] ?? 0 ) + 1;
		foreach ( array( 'subject', 'object' ) as $side ) {
			if ( isset( $actor_uris[ $row[ $side . '_actor_uri' ] ] ) ) {
				++$report['unresolved_follow_exact_local_matches'][ $side ];
			}
		}
	}
	$report['additional_references_review_only'][ $prefix . 'ax_activity_inbox.activity_id' ] = $count( $wpdb->prepare(
		"SELECT COUNT(*) n FROM %i i JOIN %i a ON a.id=i.activity_id WHERE a.direction='outbound' AND a.local_uuid IS NOT NULL",
		$prefix . 'ax_activity_inbox', $acts_table
	) );
	$mutable = array(
		'ax_cal_event_participation', 'ax_cal_acl', 'ax_cal_calendars', 'ax_cal_calendar_list_entries',
		'ax_cal_share_invitations', 'ax_contact_cards', 'ax_contact_profile_cards', 'ax_contact_actor_profiles',
		'ax_ntf_events', 'ax_ntf_mutes', 'ax_forum_entries', 'ax_forum_entry_distributions',
		'ax_media_relations',
	);
	$review = array(
		'ax_activities', 'ax_activity_relations', 'ax_activity_pending', 'ax_activity_submission',
		'ax_objects', 'ax_local_objects', 'ax_object_relations', 'ax_object_mentions', 'ax_thread_edges',
		'ax_remote_objects', 'ax_actor_moderators', 'ax_actor_moderator_log',
	);
	foreach ( array_merge( $mutable, $review ) as $suffix ) {
		$table = $prefix . $suffix;
		$bucket = in_array( $suffix, $mutable, true ) ? 'actor_rekey_candidates' : 'additional_references_review_only';
		$definitions = $columns( $table );
		$primary = array_column( array_filter( $definitions, static fn ( array $column ): bool => 'PRI' === $column['COLUMN_KEY'] ), 'COLUMN_NAME' );
		$order_by = $primary ? $wpdb->prepare( 'ORDER BY ' . implode( ',', array_fill( 0, count( $primary ), '%i' ) ), $primary ) : '';
		foreach ( $definitions as $definition ) {
			$col = $definition['COLUMN_NAME'];
			$key = $table . '.' . $col;
			if ( preg_match( '/_uri$/D', $col ) ) {
				$report[ $bucket ][ $key ] = $count( $wpdb->prepare(
					"SELECT COUNT(*) n FROM %i t JOIN %i a ON a.canonical_uri_hash=SHA2(t.%i, 256)
					 AND BINARY a.canonical_uri=BINARY t.%i WHERE a.origin='local'",
					$table, $actor_table, $col, $col
				) );
			} elseif ( 'json' === $definition['DATA_TYPE'] || preg_match( '/_json$/D', $col ) ) {
				$hits = $invalid = 0;
				$is_activity_payload = $acts_table === $table && 'payload_json' === $col;
				$split = array( 'local_to_delete' => 0, 'inbound_to_preserve' => 0, 'other_to_review' => 0 );
				$classification = $is_activity_payload ? ', direction, local_uuid' : '';
				for ( $offset = 0; ; $offset += 500 ) {
					$rows = $query( $wpdb->prepare( "SELECT %i AS document{$classification} FROM %i WHERE %i IS NOT NULL AND %i <> '' {$order_by} LIMIT 500 OFFSET %d",
						$col, $table, $col, $col, $offset ) );
					foreach ( $rows as $row ) {
						$value = json_decode( $row['document'], true );
						if ( JSON_ERROR_NONE !== json_last_error() ) { ++$invalid; continue; }
						if ( $matches_uri( $value, $actor_uris ) ) {
							++$hits;
							if ( $is_activity_payload ) {
								$group = 'outbound' === $row['direction'] && null !== $row['local_uuid'] ? 'local_to_delete'
									: ( 'inbound' === $row['direction'] ? 'inbound_to_preserve' : 'other_to_review' );
								++$split[ $group ];
							}
						}
					}
					if ( count( $rows ) < 500 ) { break; }
				}
				$report[ $bucket ][ $key ] = array( 'rows' => $hits, 'invalid_json' => $invalid );
				if ( $is_activity_payload ) { $report['activity_payload_matches'] = $split; }
			}
		}
	}
	echo wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
} finally {
	$wpdb->query( 'ROLLBACK' );
}
