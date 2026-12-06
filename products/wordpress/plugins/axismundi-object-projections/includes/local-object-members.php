<?php
/** Exact Actor attribution and addressing indexes for the local Object store. */
defined( 'ABSPATH' ) || exit;

final class Axismundi_OP_Local_Members {
	public static function table( bool $audience = false ) : string {
		global $wpdb;
		return $wpdb->prefix . ( $audience ? 'ax_local_object_audience' : 'ax_local_object_attributions' );
	}

	public static function attributions( $value ) : array {
		$values = is_array( $value ) && array_is_list( $value ) ? $value : array( $value );
		$uris = array();
		foreach ( $values as $uri ) {
			if ( is_array( $uri ) ) { $uri = $uri['id'] ?? null; }
			if ( ! is_string( $uri ) || ! preg_match( '~^https?://[^\s]+$~iD', $uri ) || ! wp_parse_url( $uri, PHP_URL_HOST ) ) { return array(); }
			$uris[] = $uri;
		}
		return array_values( array_unique( $uris ) );
	}

	public static function install( string $charset ) : bool {
		global $wpdb;
		$attributions = self::table();
		$audience = self::table( true );
		dbDelta( "CREATE TABLE {$attributions} (
			local_object_id bigint(20) unsigned NOT NULL,
			actor_uri text NOT NULL,
			actor_uri_hash char(64) NOT NULL,
			PRIMARY KEY  (local_object_id,actor_uri_hash),
			KEY actor_uri_hash (actor_uri_hash)
		) ENGINE=InnoDB {$charset};" );
		dbDelta( "CREATE TABLE {$audience} (
			local_object_id bigint(20) unsigned NOT NULL,
			field varchar(8) NOT NULL,
			recipient_uri text NOT NULL,
			recipient_uri_hash char(64) NOT NULL,
			PRIMARY KEY  (local_object_id,field,recipient_uri_hash),
			KEY recipient_uri_hash (recipient_uri_hash)
		) ENGINE=InnoDB {$charset};" );
		foreach ( array( $attributions, $audience ) as $table ) {
			if ( 'InnoDB' !== $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table ) ) ) { return false; }
		}
		if ( '2' === get_option( 'ax_op_local_objects_schema', '' ) ) { return true; }
		$cursor = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, authority_uri, document_json, object_status FROM %i WHERE id>%d ORDER BY id LIMIT 100', axismundi_op_local_objects_table(), $cursor ), ARRAY_A );
			if ( ! is_array( $rows ) || $wpdb->last_error ) { return false; }
			foreach ( $rows as $row ) {
				$cursor = (int) $row['id'];
				$document = json_decode( $row['document_json'], true );
				if ( ! is_array( $document ) ) { return false; }
				if ( axismundi_op_local_object_is_deleted( $row ) ) {
					// A Tombstone body cannot recreate an already indexed last audience.
					$retained = self::addressing( $cursor );
					if ( in_array( $row['authority_uri'], $retained['attributedTo'], true ) ) { continue; }
					$document['attributedTo'] ??= $row['authority_uri'];
				}
				if ( false === $wpdb->query( 'START TRANSACTION' ) ) { return false; }
				if ( ! self::write( $cursor, $row['authority_uri'], $document ) || false === $wpdb->query( 'COMMIT' ) ) {
					$wpdb->query( 'ROLLBACK' );
					return false;
				}
			}
		} while ( count( $rows ) === 100 );
		return true;
	}

	public static function write( int $id, string $authority, array $document ) : bool {
		global $wpdb;
		$actors = self::attributions( $document['attributedTo'] ?? null );
		if ( ! in_array( $authority, $actors, true ) ) { return false; }
		$attributions = self::table();
		$audience = self::table( true );
		foreach ( array( $attributions, $audience ) as $table ) {
			if ( false === $wpdb->delete( $table, array( 'local_object_id' => $id ) ) ) { return false; }
		}
		foreach ( $actors as $uri ) {
			if ( false === $wpdb->insert( $attributions, array( 'local_object_id' => $id, 'actor_uri' => $uri, 'actor_uri_hash' => hash( 'sha256', $uri ) ) ) ) { return false; }
		}
		foreach ( array( 'to', 'cc', 'bto', 'bcc', 'audience' ) as $field ) {
			foreach ( array_unique( array_map( 'axismundi_actors_collection_target_uri', axismundi_op_application_recipient_uris( $document[ $field ] ?? null ) ) ) as $uri ) {
				if ( false === $wpdb->insert( $audience, array( 'local_object_id' => $id, 'field' => $field, 'recipient_uri' => $uri, 'recipient_uri_hash' => hash( 'sha256', $uri ) ) ) ) { return false; }
			}
		}
		return true;
	}

	/** A deleted document has no addressing; its last authorized audience remains indexed. */
	public static function addressing( int $id ) : array {
		global $wpdb;
		$document = array( 'attributedTo' => $wpdb->get_col( $wpdb->prepare( 'SELECT actor_uri FROM %i WHERE local_object_id=%d', self::table(), $id ) ) );
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT field, recipient_uri FROM %i WHERE local_object_id=%d', self::table( true ), $id ), ARRAY_A ) as $row ) {
			$document[ $row['field'] ][] = $row['recipient_uri'];
		}
		return $document;
	}

	/** SQL predicate for alias o, over the authenticated user's acting Actors. */
	public static function visible( array $actors, array &$args ) : string {
		$actors = array_values( array_filter( $actors, static fn( $actor ) => $actor->is_local() ) );
		if ( ! $actors ) { return 'o.publicly_readable=1'; }
		$uris = array_map( static fn( $actor ) => $actor->get_uri(), $actors );
		$clauses = array( 'o.publicly_readable=1' );
		foreach ( array( false, true ) as $audience ) {
			$field = $audience ? 'recipient_uri' : 'actor_uri';
			$args[] = self::table( $audience );
			foreach ( $uris as $uri ) { array_push( $args, hash( 'sha256', $uri ), $uri ); }
			$conditions = implode( ' OR ', array_fill( 0, count( $uris ), "(m.{$field}_hash=%s AND BINARY m.{$field}=BINARY %s)" ) );
			$clauses[] = "EXISTS (SELECT 1 FROM %i m WHERE m.local_object_id=o.id AND ({$conditions}))";
		}
		if ( function_exists( 'axismundi_act_relations_ready' ) && axismundi_act_relations_ready() ) {
			$args[] = self::table( true );
			$args[] = axismundi_actors_actors_table();
			$args[] = axismundi_actors_endpoints_table();
			$args[] = axismundi_act_relations_table();
			$subjects = implode( ' OR ', array_fill( 0, count( $uris ), '(r.subject_actor_uri_hash=%s AND BINARY r.subject_actor_uri=BINARY %s)' ) );
			foreach ( $uris as $uri ) { array_push( $args, hash( 'sha256', $uri ), $uri ); }
			$legacy = rest_url( 'axismundi/v1/actors/' );
			$canonical = rest_url( AXISMUNDI_AP_ID_NAMESPACE . '/actors/' );
			array_splice( $args, count( $args ) - 2 * count( $uris ), 0, array( $legacy, $canonical ) );
			$clauses[] = "EXISTS (SELECT 1 FROM %i m JOIN %i a ON a.canonical_uri_hash=o.authority_uri_hash AND BINARY a.canonical_uri=BINARY o.authority_uri AND a.id=a.identity_id
				JOIN %i e ON e.identity_id=a.id AND e.endpoint_type='followers'
				JOIN %i r ON r.object_actor_uri_hash=o.authority_uri_hash AND BINARY r.object_actor_uri=BINARY o.authority_uri
				WHERE m.local_object_id=o.id AND (BINARY m.recipient_uri=BINARY e.endpoint_uri
					OR (BINARY e.endpoint_uri=BINARY CONCAT(%s,a.uuid,'/followers') AND BINARY m.recipient_uri=BINARY CONCAT(%s,a.uuid,'/followers')))
					AND r.relation_type='follow' AND r.state='accepted' AND ({$subjects}))";
		}
		return '(' . implode( ' OR ', $clauses ) . ')';
	}
}
