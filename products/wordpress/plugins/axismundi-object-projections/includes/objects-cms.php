<?php
/** Read-only WordPress projections of the local and remote Object stores. */
defined( 'ABSPATH' ) || exit;

final class Axismundi_OP_Objects_CMS {
	public static function install_remote_keys() : bool {
		global $wpdb;
		$table = axismundi_op_remote_objects_table();
		$index = $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name='uuid'", $table ), ARRAY_A );
		if ( array( 'uuid' ) !== array_column( $index ?? array(), 'Column_name' ) || 0 !== (int) $index[0]['Non_unique'] ) { return false; }
		$after = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT r.id, o.uuid FROM %i r LEFT JOIN %i o
				ON o.canonical_uri_hash=r.object_uri_hash AND BINARY o.canonical_uri=BINARY r.object_uri AND o.origin='remote'
				WHERE r.uuid IS NULL AND r.id>%d ORDER BY r.id LIMIT 200", $table, axismundi_op_objects_table(), $after ), ARRAY_A );
			if ( ! is_array( $rows ) || $wpdb->last_error ) { return false; }
			foreach ( $rows as $row ) {
				$after = (int) $row['id'];
				$uuid = $row['uuid'] ?? wp_generate_uuid4();
				if ( false === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET uuid=%s WHERE id=%d AND uuid IS NULL', $table, $uuid, $after ) ) ) { return false; }
			}
		} while ( count( $rows ) === 200 );
		return '0' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE uuid IS NULL', $table ) );
	}

	private static function error( string $code, string $message, int $status ) : WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	private static function forbidden() : WP_Error {
		return self::error( 'rest_forbidden_context', 'You cannot read these Objects in edit context.', rest_authorization_required_code() );
	}

	private static function scope( WP_REST_Request $request, bool $remote ) {
		$context = $request->get_query_params()['context'] ?? null;
		if ( ! in_array( $context, array( 'view', 'edit' ), true ) ) {
			return self::error( 'ax_objects_context', 'Use context=view or context=edit.', 400 );
		}
		$admin = current_user_can( 'manage_options' );
		if ( $remote && ! $admin ) {
			return self::error( 'rest_forbidden', 'You cannot read the remote Object cache.', rest_authorization_required_code() );
		}
		$ready = $remote ? AXISMUNDI_OP_DB_VERSION === (string) get_option( AXISMUNDI_OP_DB_VERSION_OPTION )
			: '2' === (string) get_option( 'ax_op_local_objects_schema' );
		if ( ! $ready ) { return self::error( 'ax_objects_unavailable', 'The Object store is unavailable.', 503 ); }
		$actors = $admin ? array() : axismundi_actors_acting_actor_options( get_current_user_id() );
		return array( $context, $admin, $actors );
	}

	private static function table( bool $remote ) : string {
		return $remote ? axismundi_op_remote_objects_table() : axismundi_op_local_objects_table();
	}

	private static function allowed( string $context, bool $admin, array $actors, array &$args ) : string {
		if ( $admin ) { return '1=1'; }
		if ( 'view' === $context ) { return Axismundi_OP_Local_Members::visible( $actors, $args ); }
		$clauses = array( '0=1' );
		foreach ( $actors as $actor ) {
			$uri = $actor->get_uri();
			$clauses[] = '(o.authority_uri_hash=%s AND BINARY o.authority_uri=BINARY %s)';
			array_push( $args, hash( 'sha256', $uri ), $uri );
		}
		return '(' . implode( ' OR ', $clauses ) . ')';
	}

	/** Same predicate for the overview label and its filter. */
	private static function audience_sql( array &$args ) : string {
		array_push( $args, Axismundi_OP_Local_Members::table( true ), axismundi_actors_actors_table(), axismundi_actors_endpoints_table(),
			rest_url( 'axismundi/v1/actors/' ), rest_url( AXISMUNDI_AP_ID_NAMESPACE . '/actors/' ) );
		return "CASE WHEN o.publicly_readable=1 THEN 'public' WHEN EXISTS (
			SELECT 1 FROM %i m JOIN %i a ON a.id=a.identity_id AND a.canonical_uri_hash=o.authority_uri_hash AND BINARY a.canonical_uri=BINARY o.authority_uri
			JOIN %i e ON e.identity_id=a.id AND e.endpoint_type='followers' WHERE m.local_object_id=o.id AND
			(BINARY m.recipient_uri=BINARY e.endpoint_uri OR (BINARY e.endpoint_uri=BINARY CONCAT(%s,a.uuid,'/followers')
			AND BINARY m.recipient_uri=BINARY CONCAT(%s,a.uuid,'/followers')))) THEN 'followers' ELSE 'direct' END";
	}

	public static function listing( WP_REST_Request $request, bool $remote ) {
		global $wpdb;
		$scope = self::scope( $request, $remote );
		if ( is_wp_error( $scope ) ) { return $scope; }
		list( $context, $admin, $actors ) = $scope;
		$q = $request->get_query_params();
		$bad = self::error( 'ax_objects_list_arguments', 'Invalid Object filters or pagination.', 400 );
		$keys = array_merge( array( 'rest_route', 'context', 'page', 'per_page', 'type', 'attributedTo' ), $remote ? array( 'search', 'host', 'state' ) : array( 'status', 'audience' ) );
		if ( array_diff( array_keys( $q ), $keys ) || array_filter( $q, static fn( $v ) => ! is_string( $v ) && ! is_int( $v ) ) ) { return $bad; }
		$page = filter_var( $q['page'] ?? 1, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => intdiv( PHP_INT_MAX, 100 ) ) ) );
		$limit = filter_var( $q['per_page'] ?? 20, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => 100 ) ) );
		if ( ! $page || ! $limit ) { return $bad; }
		if ( 'edit' === $context && ! $admin && ! $actors ) { return self::forbidden(); }
		$args = array( self::table( $remote ) );
		$where = self::allowed( $context, $admin, $actors, $args );
		if ( isset( $q['type'] ) ) {
			$types = explode( ',', (string) $q['type'], 11 );
			if ( count( $types ) > 10 || array_diff( $types, array_keys( axismundi_op_vocabulary_types() ) ) ) { return $bad; }
			$where .= ' AND o.object_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')';
			array_push( $args, ...$types );
		}
		if ( isset( $q['attributedTo'] ) ) {
			$uri = (string) $q['attributedTo'];
			if ( ! preg_match( '~^https?://[^\s]+$~iD', $uri ) || ! wp_parse_url( $uri, PHP_URL_HOST ) ) { return $bad; }
			if ( $remote ) {
				$where .= ' AND o.attributed_to_uri_hash=%s AND BINARY o.attributed_to_uri=BINARY %s';
			} else {
				$where .= ' AND EXISTS (SELECT 1 FROM %i m WHERE m.local_object_id=o.id AND m.actor_uri_hash=%s AND BINARY m.actor_uri=BINARY %s)';
				$args[] = Axismundi_OP_Local_Members::table();
			}
			array_push( $args, hash( 'sha256', $uri ), $uri );
		}
		if ( $remote ) {
			$state = $q['state'] ?? 'any';
			if ( ! in_array( $state, array( 'fresh', 'stale', 'failed', 'any' ), true ) ) { return $bad; }
			if ( 'failed' === $state ) { $where .= ' AND o.failure_count>0'; }
			if ( 'fresh' === $state || 'stale' === $state ) {
				$where .= ' AND o.failure_count=0 AND ' . ( 'stale' === $state ? 'COALESCE(o.next_refresh_at,o.expires_at)<=%s' : '(COALESCE(o.next_refresh_at,o.expires_at)>%s OR COALESCE(o.next_refresh_at,o.expires_at) IS NULL)' );
				$args[] = current_time( 'mysql', true );
			}
			if ( isset( $q['search'] ) ) {
				if ( strlen( (string) $q['search'] ) > 200 ) { return $bad; }
				$search = '%' . $wpdb->esc_like( (string) $q['search'] ) . '%';
				$where .= ' AND (o.name LIKE %s OR o.summary LIKE %s OR o.object_uri LIKE %s)';
				array_push( $args, $search, $search, $search );
			}
			if ( isset( $q['host'] ) ) {
				$host = strtolower( (string) $q['host'] );
				if ( ! preg_match( '/^[a-z0-9.-]+$/D', $host ) ) { return $bad; }
				$where .= ' AND LOWER(o.object_uri) REGEXP %s';
				$args[] = '^https?://' . preg_quote( $host ) . '(:[0-9]+)?([/?#]|$)';
			}
		} else {
			$status = $q['status'] ?? 'active';
			if ( ! in_array( $status, array( 'active', 'deleted', 'any' ), true ) ) { return $bad; }
			if ( 'any' !== $status ) { $where .= ' AND o.object_status=%s'; $args[] = 'deleted' === $status ? 'tombstone' : 'active'; }
			if ( isset( $q['audience'] ) ) {
				if ( ! in_array( $q['audience'], array( 'public', 'followers', 'direct' ), true ) ) { return $bad; }
				$where .= ' AND (' . self::audience_sql( $args ) . ')=%s';
				$args[] = $q['audience'];
			}
		}
		$total = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i o WHERE {$where}", $args ) );
		if ( null === $total || $wpdb->last_error ) { return self::unavailable(); }
		$parts = array();
		$select = $remote ? 'o.*' : 'o.*, ' . self::audience_sql( $parts ) . ' AS cms_audience';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT {$select} FROM %i o WHERE {$where} ORDER BY o.id DESC LIMIT %d OFFSET %d", array_merge( $parts, $args, array( $limit, ( $page - 1 ) * $limit ) ) ), ARRAY_A );
		if ( ! is_array( $rows ) || $wpdb->last_error ) { return self::unavailable(); }
		return self::response( array_map( static fn( $row ) => self::item( $row, $remote, $context, false ), $rows ), array(
			'X-WP-Total' => (int) $total, 'X-WP-TotalPages' => (int) ceil( (int) $total / $limit ),
		) );
	}

	public static function detail( WP_REST_Request $request, bool $remote ) {
		global $wpdb;
		$scope = self::scope( $request, $remote );
		if ( is_wp_error( $scope ) ) { return $scope; }
		list( $context, $admin, $actors ) = $scope;
		$uuid = $request->get_url_params()['uuid'] ?? '';
		if ( ! wp_is_uuid( $uuid, 4 ) ) { return self::error( 'ax_objects_uuid', 'Invalid Object UUID.', 400 ); }
		$column = $remote ? 'uuid' : 'local_uuid';
		$parts = array();
		$select = $remote ? 'o.*' : 'o.*, ' . self::audience_sql( $parts ) . ' AS cms_audience';
		$args = array( self::table( $remote ), strtolower( $uuid ) );
		$where = self::allowed( 'view', $admin, $actors, $args );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT {$select} FROM %i o WHERE o.{$column}=%s AND {$where}", array_merge( $parts, $args ) ), ARRAY_A );
		if ( $wpdb->last_error ) { return self::unavailable(); }
		if ( ! $row ) { return self::error( 'ax_objects_not_found', 'Object not found.', 404 ); }
		if ( 'edit' === $context && ! $admin && ! in_array( $row['authority_uri'], array_map( static fn( $actor ) => $actor->get_uri(), $actors ), true ) ) {
			return self::forbidden();
		}
		return self::response( self::item( $row, $remote, $context, true ) );
	}

	private static function unavailable() : WP_Error {
		return self::error( 'ax_objects_read', 'Could not read the Object store.', 503 );
	}

	private static function response( array $document, array $headers = array() ) : WP_REST_Response {
		return new WP_REST_Response( $document, 200, $headers + array( 'Cache-Control' => 'private, no-store', 'Vary' => 'Accept, Authorization, Cookie, X-WP-Nonce' ) );
	}

	private static function actor( string $uri ) : ?array {
		if ( '' === $uri ) { return null; }
		$actor = axismundi_actors_get_by_uri( $uri );
		if ( ! $actor || ! axismundi_actors_is_public_profile( $actor ) ) { return array( 'id' => $uri ); }
		return array_filter( array( 'id' => $uri, 'uuid' => $actor->get_uuid(), 'name' => $actor->get_display_name( false ),
			'preferred_username' => $actor->get_preferred_username(), 'icon' => $actor->get_icon_uri() ) );
	}

	private static function date( $value ) : ?string {
		$time = is_string( $value ) && '' !== $value ? strtotime( $value . ' UTC' ) : false;
		return false === $time ? null : gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}

	private static function media( array $doc ) : ?array {
		if ( ! in_array( $doc['type'] ?? null, array( 'Video', 'Audio', 'Image', 'Document' ), true ) ) { return null; }
		$url = axismundi_op_application_recipient_uris( $doc['url'] ?? null )[0] ?? null;
		if ( ! $url ) {
			$link = $doc['url'] ?? null;
			if ( is_array( $link ) && array_is_list( $link ) ) { $link = reset( $link ); }
			$url = is_array( $link ) && is_string( $link['href'] ?? null ) ? $link['href'] : null;
		}
		if ( ! is_string( $url ) || ! preg_match( '~^https?://~i', $url ) ) { return null; }
		return array( 'url' => $url, 'media_type' => is_string( $doc['mediaType'] ?? null ) ? $doc['mediaType'] : null,
			'width' => is_numeric( $doc['width'] ?? null ) ? (int) $doc['width'] : null, 'height' => is_numeric( $doc['height'] ?? null ) ? (int) $doc['height'] : null,
			'duration' => is_string( $doc['duration'] ?? null ) ? $doc['duration'] : null );
	}

	private static function item( array $row, bool $remote, string $context, bool $detail ) : array {
		global $wpdb;
		$doc = json_decode( $row[ $remote ? 'payload_json' : 'document_json' ], true ) ?: array();
		$name = axismundi_op_remote_natural_language_value( $doc, 'name' );
		$summary = axismundi_op_remote_natural_language_value( $doc, 'summary' );
		if ( ! $detail ) {
			$name = trim( wp_html_excerpt( $name, 200, '' ) );
			$summary = trim( wp_html_excerpt( $summary, 300, '' ) );
		}
		$content = trim( wp_strip_all_tags( axismundi_op_remote_natural_language_value( $doc, 'content' ) ) );
		$item = array( 'uuid' => $row[ $remote ? 'uuid' : 'local_uuid' ], 'id' => $row['object_uri'], 'origin' => $remote ? 'remote' : 'local',
			'type' => $row['object_type'], 'status' => ! $remote && axismundi_op_local_object_is_deleted( $row ) ? 'deleted' : $row['object_status'],
			'name' => '' === $name ? null : $name, 'summary' => '' === $summary ? null : $summary,
			'excerpt' => '' === $content ? null : wp_html_excerpt( $content, 200, '' ), 'media' => self::media( $doc ), 'published' => self::date( $row['published_at'] ) );
		if ( $remote ) {
			$item += array( 'attributed_to' => self::actor( (string) $row['attributed_to_uri'] ), 'sensitive' => (bool) $row['is_sensitive'],
				'updated' => self::date( $row['remote_updated_at'] ), 'url' => $row['human_url'], 'host' => wp_parse_url( $row['object_uri'], PHP_URL_HOST ) );
			if ( 'edit' === $context ) {
				$cache = array_intersect_key( $row, array_flip( array( 'last_error_code', 'etag', 'last_modified' ) ) );
				$cache['failure_count'] = (int) $row['failure_count'];
				foreach ( array( 'fetched_at', 'last_success_at', 'next_refresh_at', 'expires_at', 'last_accessed_at' ) as $key ) { $cache[ $key ] = self::date( $row[ $key ] ); }
				$item += array( 'cache' => $cache, 'in_reply_to' => $row['in_reply_to_uri'] );
			}
		} else {
			$uris = $wpdb->get_col( $wpdb->prepare( 'SELECT actor_uri FROM %i WHERE local_object_id=%d ORDER BY actor_uri_hash', Axismundi_OP_Local_Members::table(), $row['id'] ) );
			$item += array( 'public' => (bool) $row['publicly_readable'], 'authority' => self::actor( $row['authority_uri'] ),
				'attributed_to' => array_map( array( self::class, 'actor' ), $uris ), 'audience' => $row['cms_audience'], 'link' => null );
			if ( 'edit' === $context ) {
				$counts = array( 'create' => 0, 'update' => 0, 'delete' => 0 );
				if ( function_exists( 'axismundi_act_activities_table' ) ) {
					$grouped = $wpdb->get_results( $wpdb->prepare( "SELECT activity_type, COUNT(*) AS n FROM %i WHERE direction='outbound' AND object_uri_hash=%s AND BINARY object_uri=BINARY %s AND activity_type IN ('Create','Update','Delete') GROUP BY activity_type", axismundi_act_activities_table(), $row['object_uri_hash'], $row['object_uri'] ), ARRAY_A );
					foreach ( $grouped as $count ) { $counts[ strtolower( $count['activity_type'] ) ] = (int) $count['n']; }
				}
				$item += array( 'activity_counts' => $counts, 'version' => (int) $row['version'], 'deleted_at' => self::date( $row['deleted_at'] ) );
			}
		}
		if ( 'edit' === $context ) {
			$item += array( 'created_at' => self::date( $row['created_at'] ), 'updated_at' => self::date( $row['updated_at'] ) );
			if ( $detail ) { $item['document'] = json_decode( $row[ $remote ? 'payload_json' : 'document_json' ] ); }
		}
		return $item;
	}
}

add_action( 'rest_api_init', static function () : void {
	foreach ( array( '/remote-objects' => false, '/remote-objects/(?P<uuid>[0-9a-f-]{36})' => true ) as $path => $detail ) {
		register_rest_route( AXISMUNDI_AP_API_NAMESPACE, $path, array(
			'methods' => WP_REST_Server::READABLE,
			'permission_callback' => '__return_true',
			'callback' => $detail ? static fn( $request ) => Axismundi_OP_Objects_CMS::detail( $request, true )
				: static fn( $request ) => Axismundi_OP_Objects_CMS::listing( $request, true ),
		) );
	}
} );
