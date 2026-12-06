<?php
/** The CMS view of the Activity ledger; protocol identities and memberships stay separate. */
defined( 'ABSPATH' ) || exit;

final class Axismundi_Act_CMS {
	public static function install_keys( string $table ) : bool {
		global $wpdb;
		$index = $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name='uuid'", $table ), ARRAY_A );
		if ( array( 'uuid' ) !== array_column( $index ?? array(), 'Column_name' ) || 0 !== (int) $index[0]['Non_unique'] ) { return false; }
		$cursor = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, local_uuid, direction, uuid FROM %i WHERE id>%d AND (uuid IS NULL OR origin IS NULL) ORDER BY id LIMIT 200', $table, $cursor ), ARRAY_A );
			if ( $wpdb->last_error || null === $rows ) { return false; }
			foreach ( $rows as $row ) {
				$cursor = (int) $row['id'];
				$local = 'outbound' === $row['direction'];
				if ( ! in_array( $row['direction'], array( 'outbound', 'inbound' ), true )
					|| ( $local ? ! wp_is_uuid( $row['local_uuid'], 4 ) : null !== $row['local_uuid'] ) ) { return false; }
				if ( false === $wpdb->query( $wpdb->prepare(
					'UPDATE %i SET uuid=%s, origin=%s WHERE id=%d AND (uuid IS NULL OR origin IS NULL)',
					$table, $local ? $row['local_uuid'] : ( $row['uuid'] ?? wp_generate_uuid4() ), $local ? 'local' : 'remote', $cursor
				) ) ) { return false; }
			}
		} while ( count( $rows ) === 200 );
		$bad = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE uuid IS NULL OR origin IS NULL OR NOT ((origin='local' AND direction='outbound' AND local_uuid <=> uuid) OR (origin='remote' AND direction='inbound' AND local_uuid IS NULL)) LIMIT 1", $table ) );
		if ( $wpdb->last_error || null !== $bad ) { return false; }
		foreach ( array( 'uuid' => 'char(36)', 'origin' => 'varchar(6)' ) as $column => $type ) {
			$schema = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i WHERE Field=%s', $table, $column ), ARRAY_A );
			if ( ! $schema || $wpdb->last_error ) { return false; }
			if ( 'YES' === $schema['Null'] && false === $wpdb->query( $wpdb->prepare( "ALTER TABLE %i MODIFY %i {$type} NOT NULL", $table, $column ) ) ) { return false; }
		}
		return true;
	}

	private static function error( string $code, string $message, int $status ) : WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}

	private static function forbidden() : WP_Error {
		return self::error( 'rest_forbidden_context', 'You cannot read these Activities in edit context.', rest_authorization_required_code() );
	}

	private static function request_context( WP_REST_Request $request ) {
		if ( AXISMUNDI_ACT_DB_VERSION !== get_option( AXISMUNDI_ACT_DB_VERSION_OPTION ) ) {
			return self::error( 'ax_activity_ledger_unavailable', 'The Activity ledger is unavailable.', 503 );
		}
		$context = $request->get_query_params()['context'] ?? null;
		return in_array( $context, array( 'view', 'edit' ), true ) ? $context
			: self::error( 'ax_activity_context', 'Use context=view or context=edit.', 400 );
	}

	private static function response( $body, array $headers = array() ) : WP_REST_Response {
		return new WP_REST_Response( $body, 200, $headers + array( 'Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store', 'Vary' => 'Accept' ) );
	}

	private static function scope() : array {
		$admin = current_user_can( 'manage_options' );
		$actors = $admin ? array() : axismundi_actors_acting_actor_options( get_current_user_id() );
		return array( $admin, array_filter( $actors, static fn( $actor ) => $actor->is_local() ) );
	}

	/** Prepared predicate for membership in the viewer's own collections. */
	private static function owned( array $actors, array &$args ) : string {
		if ( ! $actors ) { return '0=1'; }
		$strings = implode( ',', array_fill( 0, count( $actors ), '%s' ) );
		$ids = implode( ',', array_fill( 0, count( $actors ), '%d' ) );
		array_push( $args, ...array_map( static fn( $actor ) => $actor->get_uri(), $actors ) );
		$args[] = axismundi_act_inbox_table();
		array_push( $args, ...array_map( static fn( $actor ) => $actor->get_identity_id(), $actors ) );
		return "((a.origin='local' AND a.actor_uri IN ({$strings})) OR EXISTS (SELECT 1 FROM %i m WHERE m.activity_id=a.id AND m.actor_identity_id IN ({$ids})))";
	}

	private static function visibility( string $context, bool $admin, array $actors, array &$args ) : string {
		if ( $admin ) { return '1=1'; }
		$owned = self::owned( $actors, $args );
		if ( 'edit' === $context ) { return $owned; }
		$args[] = axismundi_actors_actors_table();
		return "({$owned} OR (a.origin='local' AND a.effective_status='active' AND a.has_public_audience=1 AND EXISTS (SELECT 1 FROM %i sender WHERE sender.id=sender.identity_id AND sender.canonical_uri_hash=a.actor_uri_hash AND sender.canonical_uri=a.actor_uri AND sender.origin='local' AND sender.status='public')))";
	}

	private static function date( $value ) : ?string {
		$time = empty( $value ) ? false : strtotime( $value . ' UTC' );
		return false === $time ? null : gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}

	private static function date_filter( $value ) : ?string {
		return is_string( $value ) && preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d(?::\d\d(?:\.\d+)?)?(?:Z|[+-]\d\d:\d\d)$/D', $value )
			? self::date( $value ) : null;
	}

	public static function listing( WP_REST_Request $request ) {
		global $wpdb;
		$context = self::request_context( $request );
		if ( is_wp_error( $context ) ) { return $context; }
		$q = $request->get_query_params();
		$bad = self::error( 'ax_activity_list_arguments', 'Invalid Activity ledger filters or pagination.', 400 );
		if ( array_diff( array_keys( $q ), array( 'context', 'page', 'per_page', 'order', 'actor', 'collection', 'origin', 'type', 'object', 'status', 'after', 'before', 'rest_route' ) ) ) { return $bad; }
		$page = filter_var( $q['page'] ?? 1, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => intdiv( PHP_INT_MAX, 100 ) ) ) );
		$limit = filter_var( $q['per_page'] ?? 20, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => 100 ) ) );
		$order = $q['order'] ?? 'desc';
		$status = $q['status'] ?? 'active';
		$origin = $q['origin'] ?? '';
		$kind = $q['collection'] ?? '';
		$types = isset( $q['type'] ) && is_string( $q['type'] ) ? explode( ',', $q['type'], 11 ) : array();
		$after = self::date_filter( $q['after'] ?? null );
		$before = self::date_filter( $q['before'] ?? null );
		if ( false === $page || false === $limit || ! in_array( $order, array( 'asc', 'desc' ), true )
			|| ! in_array( $status, array( 'active', 'undone', 'any' ), true ) || ! in_array( $origin, array( '', 'local', 'remote' ), true )
			|| ! in_array( $kind, array( '', 'inbox', 'outbox' ), true ) || ( '' !== $kind && ! isset( $q['actor'] ) )
			|| ( isset( $q['actor'] ) && ( ! is_string( $q['actor'] ) || ! wp_is_uuid( $q['actor'], 4 ) ) )
			|| ( isset( $q['type'] ) && ( ! $types || count( $types ) > 10 || array_filter( $types, static fn( $type ) => ! preg_match( '/^[A-Za-z][A-Za-z0-9]{0,31}$/D', $type ) ) ) )
			|| ( isset( $q['object'] ) && ( ! is_string( $q['object'] ) || '' === axismundi_act_uri( $q['object'] ) ) )
			|| ( isset( $q['after'] ) && ! $after ) || ( isset( $q['before'] ) && ! $before ) ) { return $bad; }
		list( $admin, $actors ) = self::scope();
		$selected = isset( $q['actor'] ) ? axismundi_actors_get_by_uuid( $q['actor'] ) : null;
		if ( isset( $q['actor'] ) && ( ! $selected || ! $selected->is_local() ) ) { return self::error( 'ax_activity_actor_not_found', 'Local Actor not found.', 404 ); }
		$can_selected = $selected && ( $admin || axismundi_actors_can_act_as( $selected, get_current_user_id() ) );
		if ( 'inbox' === $kind && ! $can_selected ) { return self::error( 'ax_activity_inbox_forbidden', 'You cannot read this Actor Inbox.', 403 ); }
		if ( 'edit' === $context && ! $admin && ( ! $actors || ( $selected && ! $can_selected ) ) ) { return self::forbidden(); }
		$args = array( axismundi_act_activities_table() );
		$where = self::visibility( $context, $admin, $actors, $args );
		if ( $selected ) {
			$parts = array();
			if ( 'inbox' !== $kind ) {
				$parts[] = "(a.origin='local' AND a.actor_uri_hash=%s AND a.actor_uri=%s)";
				array_push( $args, hash( 'sha256', $selected->get_uri() ), $selected->get_uri() );
				// Owning a receipt does not grant access to a different Actor's private outbox.
				if ( ! $can_selected ) {
					$parts[0] = '(' . $parts[0] . " AND a.has_public_audience=1 AND a.effective_status='active' AND %d=1)";
					$args[] = (int) axismundi_actors_is_public_profile( $selected );
				}
			}
			if ( 'outbox' !== $kind && $can_selected ) {
				$parts[] = 'EXISTS (SELECT 1 FROM %i m WHERE m.activity_id=a.id AND m.actor_identity_id=%d)';
				array_push( $args, axismundi_act_inbox_table(), $selected->get_identity_id() );
			}
			$where .= ' AND (' . implode( ' OR ', $parts ) . ')';
		}
		if ( '' !== $origin ) { $where .= ' AND a.origin=%s'; $args[] = $origin; }
		if ( 'any' !== $status ) { $where .= ' AND a.effective_status=%s'; $args[] = $status; }
		if ( $types ) {
			$where .= ' AND a.activity_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')';
			array_push( $args, ...$types );
		}
		if ( isset( $q['object'] ) ) {
			$object = axismundi_act_uri( $q['object'] );
			$where .= ' AND a.object_uri_hash=%s AND a.object_uri=%s';
			array_push( $args, hash( 'sha256', $object ), $object );
		}
		if ( $after ) { $where .= ' AND a.feed_sort_at>%s'; $args[] = $after; }
		if ( $before ) { $where .= ' AND a.feed_sort_at<%s'; $args[] = $before; }
		$failed = self::error( 'ax_activity_ledger_read', 'Could not read the Activity ledger.', 503 );
		$sort = strtoupper( $order );
		$skip = ( $page - 1 ) * $limit;
		if ( ! $admin && 'view' === $context ) {
			// Apply the public Outbox policy before counting or paging, not after.
			$total = 0;
			$rows = array();
			$own_args = array();
			$owned = self::owned( $actors, $own_args );
			$cursor = array();
			$op = 'asc' === $order ? '>' : '<';
			do {
				$position = $cursor ? " AND (a.feed_sort_at {$op} %s OR (a.feed_sort_at=%s AND a.id {$op} %d))" : '';
				$batch = $wpdb->get_results( $wpdb->prepare(
					"SELECT a.*, {$owned} AS cms_owned FROM %i a WHERE {$where}{$position} ORDER BY a.feed_sort_at {$sort},a.id {$sort} LIMIT 200",
					array_merge( $own_args, $args, $cursor )
				), ARRAY_A );
				if ( $wpdb->last_error || null === $batch ) { return $failed; }
				foreach ( $batch as $row ) {
					$cursor = array( $row['feed_sort_at'], $row['feed_sort_at'], $row['id'] );
					if ( ! $row['cms_owned'] && ! self::public_outbox_member( $row ) ) { continue; }
					if ( $total++ >= $skip && count( $rows ) < $limit ) { $rows[] = $row; }
				}
			} while ( count( $batch ) === 200 );
		} else {
			$total = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i a WHERE {$where}", $args ) );
			if ( null === $total || $wpdb->last_error ) { return $failed; }
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT a.* FROM %i a WHERE {$where} ORDER BY a.feed_sort_at {$sort},a.id {$sort} LIMIT %d OFFSET %d", array_merge( $args, array( $limit, $skip ) ) ), ARRAY_A );
		}
		if ( $wpdb->last_error ) { return $failed; }
		return self::response( array_map( static fn( $row ) => self::item( $row, $context, $admin, $actors, false, $selected ), $rows ), array(
			'X-WP-Total' => (int) $total, 'X-WP-TotalPages' => (int) ceil( (int) $total / $limit ),
		) );
	}

	private static function find( string $uuid, string $context, bool $admin, array $actors ) : ?array {
		global $wpdb;
		$args = array( axismundi_act_activities_table(), $uuid );
		$where = self::visibility( $context, $admin, $actors, $args );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT a.* FROM %i a WHERE a.uuid=%s AND ({$where})", $args ), ARRAY_A );
		if ( $row && ! $admin && 'view' === $context && ! self::public_outbox_member( $row ) && ! self::find( $uuid, 'edit', false, $actors ) ) {
			return null;
		}
		return $row;
	}

	private static function public_outbox_member( array $row ) : bool {
		$activity = axismundi_act_hydrate( $row );
		return is_array( apply_filters( 'axismundi_act_public_outbox_payload', axismundi_act_public_payload( $activity ), $activity ) );
	}

	public static function detail( WP_REST_Request $request ) {
		$context = self::request_context( $request );
		if ( is_wp_error( $context ) ) { return $context; }
		list( $admin, $actors ) = self::scope();
		if ( 'edit' === $context && ! $admin && ! $actors ) { return self::forbidden(); }
		$uuid = strtolower( $request->get_url_params()['uuid'] );
		$row = self::find( $uuid, $context, $admin, $actors );
		if ( ! $row ) {
			if ( 'edit' === $context && self::find( $uuid, 'view', $admin, $actors ) ) { return self::forbidden(); }
			return self::error( 'ax_ap_resource_not_found', 'Activity not found.', 404 );
		}
		return self::response( self::item( $row, $context, $admin, $actors, true ) );
	}

	private static function memberships( array $row, ?Axismundi_Actor $sender, string $context, bool $admin, array $actors, bool $detail, ?Axismundi_Actor $selected ) : array {
		global $wpdb;
		$owned = array();
		foreach ( $actors as $actor ) { $owned[ $actor->get_identity_id() ] = true; }
		$counts = array( 'outbox' => 0, 'inbox' => 0 );
		$collections = array();
		if ( 'local' === $row['origin'] && $sender && ( $admin || isset( $owned[ $sender->get_identity_id() ] )
			|| ( 'view' === $context && $row['has_public_audience'] && 'active' === $row['effective_status']
				&& axismundi_actors_is_public_profile( $sender ) && self::public_outbox_member( $row ) ) ) ) {
			$counts['outbox'] = 1;
			if ( $detail || ( $selected && $selected->get_identity_id() === $sender->get_identity_id() ) ) {
				$collections[] = array( 'actor' => $sender->get_uuid(), 'kind' => 'outbox' );
			}
		}
		if ( $admin || $owned ) {
			$args = array( axismundi_act_inbox_table(), axismundi_actors_actors_table(), $row['id'] );
			$from = 'FROM %i m JOIN %i a ON a.id=m.actor_identity_id AND a.identity_id=a.id WHERE m.activity_id=%d';
			if ( ! $admin ) {
				$from .= ' AND m.actor_identity_id IN (' . implode( ',', array_fill( 0, count( $owned ), '%d' ) ) . ')';
				array_push( $args, ...array_keys( $owned ) );
			}
			$counts['inbox'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$from}", $args ) );
			if ( $counts['inbox'] && ( $detail || $selected ) ) {
				if ( ! $detail ) {
					$from .= ' AND m.actor_identity_id=%d';
					$args[] = $selected->get_identity_id();
				}
				$args[] = $detail ? 20 - count( $collections ) : 1;
				$receipts = $wpdb->get_results( $wpdb->prepare( "SELECT a.uuid, m.received_via {$from} ORDER BY m.id LIMIT %d", $args ), ARRAY_A );
				foreach ( $receipts as $receipt ) {
					$entry = array( 'actor' => $receipt['uuid'], 'kind' => 'inbox' );
					if ( '' !== $receipt['received_via'] ) { $entry['received_via'] = $receipt['received_via']; }
					$collections[] = $entry;
				}
			}
		}
		$result = array( 'collection_counts' => $counts );
		if ( $detail || $selected ) { $result['collections'] = $collections; }
		return $result;
	}

	private static function item( array $row, string $context, bool $admin, array $actors, bool $detail, ?Axismundi_Actor $selected = null ) : array {
		$activity = axismundi_act_hydrate( $row );
		$payload = $activity->get_payload();
		$actor = axismundi_actors_get_by_uri( $activity->get_actor_uri() );
		$actor_ref = array( 'id' => $activity->get_actor_uri() );
		if ( $actor && ( $admin || axismundi_actors_is_public_profile( $actor ) ) ) {
			$actor_ref += array( 'uuid' => $actor->get_uuid(), 'origin' => $actor->is_local() ? 'local' : 'remote' );
			$icon = $actor->is_local() && $actor->get_avatar_attachment_id() ? wp_get_attachment_image_url( $actor->get_avatar_attachment_id(), 'medium' ) : $actor->get_icon_uri();
			foreach ( array( 'name' => $actor->get_display_name( false ), 'handle' => axismundi_actors_primary_acct_address( $actor ), 'icon' => $icon ) as $key => $value ) {
				if ( $value ) { $actor_ref[ $key ] = $value; }
			}
		}
		$self = axismundi_ap_rest_url( '/activities/' . $row['uuid'] );
		$links = array( 'self' => array( array( 'href' => add_query_arg( 'context', $context, $self ) ) ) );
		if ( 'local' === $row['origin'] ) { $links['alternate'] = array( array( 'href' => $activity->get_uri(), 'type' => 'application/activity+json' ) ); }
		$object = $activity->get_object_uri();
		$link = null;
		if ( $object && function_exists( 'axismundi_op_resolve_local_post_source_by_uri' ) ) {
			$post = axismundi_op_resolve_local_post_source_by_uri( null, $object );
			if ( $post instanceof WP_Post && is_post_publicly_viewable( $post ) && '' === $post->post_password ) {
				$link = get_permalink( $post ) ?: null;
			}
		}
		$item = array(
			'uuid' => $row['uuid'], 'id' => $activity->get_uri(), 'origin' => $row['origin'], 'type' => $activity->get_type(),
			'status' => $activity->get_effective_status(), 'public' => (bool) $row['has_public_audience'], 'actor' => $actor_ref,
			'object' => $object, 'object_type' => is_string( $payload['object']['type'] ?? null ) ? $payload['object']['type'] : null,
			'target' => $activity->get_target_uri(), 'instrument' => $activity->get_instrument_uri(), 'reaction' => $row['reaction_raw'],
			'published' => self::date( $row['published_at'] ), 'received' => self::date( $row['received_at'] ), 'link' => $link, '_links' => $links,
		);
		if ( ! $detail || 'edit' === $context ) {
			$item += self::memberships( $row, $actor, $context, $admin, $actors, $detail, $selected );
		}
		if ( $detail && 'edit' === $context ) {
			$show_blind = $admin || ( $actor && axismundi_actors_can_act_as( $actor, get_current_user_id() ) );
			$audience_fields = array( 'to', 'cc', 'audience' );
			$display_payload = $admin ? $payload : axismundi_act_omit_blind_addresses( $payload );
			if ( $show_blind ) {
				array_push( $audience_fields, 'bto', 'bcc' );
				$display_payload += array_intersect_key( $payload, array( 'bto' => true, 'bcc' => true ) );
			}
			$item += array(
				'audience' => array_intersect_key( $activity->get_audience(), array_flip( $audience_fields ) ),
				'payload' => $display_payload,
				'created_at' => self::date( $row['created_at'] ), 'updated_at' => self::date( $row['updated_at'] ),
			);
		}
		return $item;
	}
}
