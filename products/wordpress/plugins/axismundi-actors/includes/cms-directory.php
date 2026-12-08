<?php
/** WordPress management views of the Actor ledger. */
defined( 'ABSPATH' ) || exit;

final class Axismundi_Actors_CMS {
	private const TYPES = array( 'Person', 'Group', 'Organization', 'Service', 'Application' );
	private static function context( array $query, bool $has_scope = false ) {
		$context = $query['context'] ?? null;
		if ( ! in_array( $context, array( 'view', 'edit' ), true ) ) {
			return new WP_Error( 'ax_actor_context', 'Use context=view or context=edit.', array( 'status' => 400 ) );
		}
		if ( 'edit' === $context && ! $has_scope && ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'rest_forbidden_context', 'You cannot read the Actor ledger in edit context.', array( 'status' => rest_authorization_required_code() ) );
		}
		return $context;
	}

	private static function response( $body, int $status = 200, array $headers = array() ) : WP_REST_Response {
		return new WP_REST_Response( $body, $status, $headers + array(
			'Content-Type' => 'application/json',
			'Cache-Control' => 'private, no-store',
			'Vary' => 'Accept',
		) );
	}

	private static function date( $value ) : ?string {
		$time = empty( $value ) || '0000-00-00 00:00:00' === $value ? false : strtotime( $value . ' UTC' );
		return false === $time ? null : gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}

	private static function detail_url( Axismundi_Actor $actor, string $context ) : string {
		return add_query_arg( 'context', $context, axismundi_ap_rest_url( '/actors/' . $actor->get_uuid() ) );
	}

	private static function item( array $row, string $context ) : array {
		$actor = Axismundi_Actor::from_row( $row );
		$local = $actor->is_local();
		$id = $actor->get_identity_id();
		$string = static fn( $value ) => '' === (string) $value ? null : (string) $value;
		$web = static fn( $value ) => is_string( $value ) && '' !== axismundi_actors_normalize_web_url( $value ) ? $value : null;
		$links = array( 'self' => array( array( 'href' => self::detail_url( $actor, $context ) ) ) );
		if ( $local && axismundi_actors_is_public_profile( $actor ) ) {
			$links['alternate'] = array( array( 'href' => $actor->get_uri(), 'type' => 'application/activity+json' ) );
		}
		$item = array(
			'uuid' => $actor->get_uuid(), 'id' => $actor->get_uri(), 'origin' => $local ? 'local' : 'remote',
			'type' => $actor->get_type(), 'preferred_username' => $string( $actor->get_preferred_username() ),
			'name' => $string( $actor->get_display_name( false ) ), 'summary' => $string( $row['summary'] ?? null ),
			'icon' => $web( $local && $actor->get_avatar_attachment_id() ? wp_get_attachment_image_url( $actor->get_avatar_attachment_id(), 'medium' ) : $actor->get_icon_uri() ),
			'image' => $web( $local && $actor->get_header_attachment_id() ? wp_get_attachment_image_url( $actor->get_header_attachment_id(), 'large' ) : $actor->get_image_uri() ),
			'url' => $web( $actor->get_profile_url() ),
			'inbox' => $web( $local ? ( axismundi_actors_local_endpoints( $actor )['inbox'] ?? null ) : axismundi_actors_get_endpoint( $actor, 'inbox' ) ),
			'handle' => $string( axismundi_actors_primary_acct_address( $actor ) ),
			'followers_total' => $actor->get_remote_follow_total( 'followers' ),
			'following_total' => $actor->get_remote_follow_total( 'following' ),
			'published' => self::date( $actor->get_published_at() ),
			'link' => axismundi_actors_profile_hub_url( $actor ), '_links' => $links,
		);
		if ( 'edit' === $context ) {
			$fetch = $local ? null : axismundi_actors_get_fetch_state( $id );
			$instance = $local ? null : axismundi_actors_get_instance( $actor->get_host() );
			$item += array(
				'identity_id' => $id, 'status' => $actor->get_status(),
				'created_at' => self::date( $row['created_at'] ), 'updated_at' => self::date( $row['updated_at'] ),
				'local_user_id' => $actor->get_local_user_id(), 'personal_owner_user_id' => $actor->get_personal_owner_user_id(),
				'discoverable' => $actor->get_policy_flag( 'discoverable' ), 'indexable' => $actor->get_policy_flag( 'indexable' ),
				'manually_approves_followers' => $actor->get_policy_flag( 'manually_approves_followers' ),
				'fetch' => $fetch ? array(
					'fetched_at' => self::date( $fetch['fetched_at'] ?? null ),
					'last_success_at' => self::date( $fetch['last_success_at'] ?? null ),
					'next_refresh_at' => self::date( $fetch['next_refresh_at'] ?? null ),
					'failure_count' => (int) ( $fetch['failure_count'] ?? 0 ),
					'last_error_code' => $string( $fetch['last_error_code'] ?? null ),
				) : null,
				'instance' => $local ? null : array(
					'host' => $actor->get_host(),
					'software_name' => $string( $instance['software_name'] ?? null ),
					'software_version' => $string( $instance['software_version'] ?? null ),
				),
			);
		}
		return $item;
	}

	public static function listing( WP_REST_Request $request ) {
		global $wpdb;
		$query = $request->get_query_params();
		$bad = new WP_Error( 'ax_actor_list_arguments', 'Invalid Actor ledger filters or pagination.', array( 'status' => 400 ) );
		$scope = null;
		if ( array_key_exists( 'collection', $query ) ) {
			if ( 'edit' !== ( $query['context'] ?? null ) || ! is_string( $query['collection'] ) || ! wp_is_uuid( $query['collection'] ) ) { return $bad; }
			// Providers return a trusted prepared-SQL fragment over alias r and its bound values.
			$scope = apply_filters( 'axismundi_actors_cms_actor_scope', null, strtolower( $query['collection'] ), $request );
			if ( is_wp_error( $scope ) ) { return $scope; }
			if ( ! is_array( $scope ) || ! is_string( $scope['sql'] ?? null ) || '' === $scope['sql'] || ! is_array( $scope['args'] ?? null ) ) { return $bad; }
		}
		$context = self::context( $query, null !== $scope );
		if ( is_wp_error( $context ) ) { return $context; }
		if ( array_diff( array_keys( $query ), array( 'context', 'page', 'per_page', 'search', 'origin', 'type', 'status', 'orderby', 'order', 'rest_route', 'collection' ) ) ) { return $bad; }
		$page = filter_var( $query['page'] ?? 1, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => intdiv( PHP_INT_MAX, 100 ) ) ) );
		$limit = filter_var( $query['per_page'] ?? 20, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => 100 ) ) );
		$origin = $query['origin'] ?? '';
		$status = $query['status'] ?? '';
		$search = $query['search'] ?? '';
		$sort = $query['orderby'] ?? ( $scope ? 'type' : 'updated' );
		$order = $query['order'] ?? ( 'type' === $sort ? 'asc' : 'desc' );
		$sorts = array( 'updated' => 'r.updated_at', 'name' => 'r.display_name', 'id' => 'r.id', 'type' => 'r.actor_type' );
		$known_types = self::TYPES;
		$types = ! isset( $query['type'] ) ? array() : ( is_string( $query['type'] ) ? explode( ',', $query['type'], 6 ) : array( '' ) );
		if ( false === $page || false === $limit || ! is_string( $search ) || strlen( $search ) > 2048
			|| ! in_array( $origin, array( '', 'local', 'remote' ), true )
			|| ! in_array( $status, array( '', 'public', 'disabled', 'tombstone', 'any' ), true )
			|| ( 'view' === $context && array_key_exists( 'status', $query ) )
			|| ! is_string( $sort ) || ! isset( $sorts[ $sort ] ) || ! in_array( $order, array( 'asc', 'desc' ), true )
			|| count( $types ) > 5 || array_diff( $types, $known_types ) ) { return $bad; }
		$where = 'r.id=r.identity_id';
		$args = array( axismundi_actors_actors_table() );
		if ( $scope ) {
			$where .= ' AND (' . $scope['sql'] . ')';
			array_push( $args, ...$scope['args'] );
		}
		if ( 'view' === $context ) {
			$where .= " AND r.status='public' AND r.canonical_uri<>''";
		} elseif ( '' === $status && ! $scope ) {
			$where .= " AND r.status IN ('public','disabled')";
		} elseif ( '' !== $status && 'any' !== $status ) {
			$where .= ' AND r.status=%s';
			$args[] = $status;
		}
		if ( '' !== $origin ) { $where .= ' AND r.origin=%s'; $args[] = $origin; }
		if ( $types ) {
			$where .= ' AND r.actor_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')';
			array_push( $args, ...$types );
		}
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			$where .= " AND (r.preferred_username LIKE %s OR r.display_name LIKE %s OR r.canonical_uri LIKE %s OR EXISTS (SELECT 1 FROM %i ad WHERE ad.identity_id=r.id AND ad.address_type='acct' AND ad.address LIKE %s))";
			array_push( $args, $like, $like, $like, axismundi_actors_addresses_table(), $like );
		}
		$failed = new WP_Error( 'ax_actor_ledger_read', 'Could not read the Actor ledger.', array( 'status' => 503 ) );
		$total = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i r WHERE {$where}", $args ) );
		if ( null === $total || $wpdb->last_error ) { return $failed; }
		$direction = strtoupper( $order );
		$column = $sorts[ $sort ];
		$ordering = "$column $direction, r.id $direction";
		if ( 'type' === $sort ) {
			$cases = array();
			foreach ( $known_types as $rank => $type ) { $cases[] = $wpdb->prepare( 'WHEN %s THEN %d', $type, $rank ); }
			$ordering = 'CASE r.actor_type ' . implode( ' ', $cases ) . " ELSE " . count( $known_types ) . " END ASC, r.display_name $direction, r.id ASC";
		}
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT r.* FROM %i r WHERE {$where} ORDER BY {$ordering} LIMIT %d OFFSET %d",
			array_merge( $args, array( $limit, ( $page - 1 ) * $limit ) )
		), ARRAY_A );
		if ( $wpdb->last_error ) { return $failed; }
		// Following grants membership visibility, not administrative diagnostics about other Actors.
		$scoped_view = $scope && ! current_user_can( 'manage_options' );
		$items = array_map( static function ( $row ) use ( $context, $scoped_view ) {
			return $scoped_view ? self::item( $row, 'view' ) + array( 'status' => $row['status'] ) : self::item( $row, $context );
		}, $rows );
		return self::response( $items, 200, array(
			'X-WP-Total' => (int) $total, 'X-WP-TotalPages' => (int) ceil( (int) $total / $limit ),
		) );
	}

	public static function read( WP_REST_Request $request ) {
		$context = self::context( $request->get_query_params() );
		if ( is_wp_error( $context ) ) { return $context; }
		$row = self::row( strtolower( $request->get_url_params()['uuid'] ) );
		if ( ! $row || ( 'view' === $context && ! axismundi_actors_is_public_profile( Axismundi_Actor::from_row( $row ) ) ) ) {
			return new WP_Error( 'ax_ap_resource_not_found', 'Actor not found.', array( 'status' => 404 ) );
		}
		return self::response( self::item( $row, $context ) );
	}

	private static function row( string $uuid ) : ?array {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id=identity_id AND uuid=%s', axismundi_actors_actors_table(), $uuid ), ARRAY_A );
	}

	public static function import( WP_REST_Request $request ) {
		$resource = $request->get_json_params()['resource'] ?? null;
		$created = false;
		$actor = axismundi_actors_import_ledger_actor( is_string( $resource ) ? $resource : '', $created );
		if ( is_wp_error( $actor ) ) { return $actor; }
		$row = self::row( $actor->get_uuid() );
		if ( ! $row ) { return new WP_Error( 'ax_actor_ledger_read', 'Could not read the imported Actor.', array( 'status' => 503 ) ); }
		return self::response( self::item( $row, 'edit' ), $created ? 201 : 200, array( 'Location' => self::detail_url( $actor, 'edit' ) ) );
	}
}
