<?php
/** Activities owns collection identity; providers own reading and disclosure. */
defined( 'ABSPATH' ) || exit;

final class Axismundi_Act_Collections {
	private const SCHEMA_OPTION = 'ax_act_ap_collections_schema';
	private const SCHEMA_VERSION = '4';
	private const OBJECT_SLOTS = array( 'replies', 'likes', 'shares' );
	/** Legacy migration input only. */
	private const SHARED_INBOX_OPTION = 'ax_ap_shared_inbox_uuid';
	private static bool $seed_on_read = true;
	private const FIXED_COLLECTIONS = array(
		'inbox'      => 'axismundi_op_get_actor_inbox',
		'outbox'     => 'axismundi_op_get_actor_outbox',
		'followers'  => 'axismundi_op_get_actor_followers',
		'following'  => 'axismundi_op_get_actor_followers',
		'liked'      => 'axismundi_op_get_actor_liked',
		'sent'       => 'axismundi_op_get_actor_sent',
	);

	/** The approved cutover owns installation, seeding and marking this schema ready. */
	public static function registry_schema() : string {
		global $wpdb;
		$table = $wpdb->prefix . 'ax_ap_collections';
		$collate = $wpdb->get_charset_collate();
		return "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			collection_uuid char(36) NOT NULL,
			actor_identity_id bigint(20) unsigned NOT NULL,
			kind varchar(24) NOT NULL,
			fixed_slot varchar(24) DEFAULT NULL,
			object_uuid char(36) DEFAULT NULL,
			post_id bigint(20) unsigned DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY collection_uuid (collection_uuid),
			UNIQUE KEY actor_fixed_slot (actor_identity_id,fixed_slot),
			UNIQUE KEY object_kind (object_uuid,kind),
			UNIQUE KEY post_kind (post_id,kind)
		) ENGINE=InnoDB {$collate}";
	}

	/** The site's shared Inbox UUID, minted once. */
	public static function shared_inbox_uuid() : string {
		self::install();
		return self::ready() ? (string) self::site_slot_uuid() : '';
	}

	public static function table() : string {
		global $wpdb;
		return $wpdb->prefix . 'ax_ap_collections';
	}

	public static function ready() : bool {
		return self::SCHEMA_VERSION === get_option( self::SCHEMA_OPTION );
	}

	private static function site_slot_uuid() : ?string {
		global $wpdb;
		$id = $wpdb->get_var( $wpdb->prepare(
			"SELECT collection_uuid FROM %i WHERE actor_identity_id=0 AND fixed_slot='shared_inbox'
			 AND kind='inbox' AND post_id IS NULL AND object_uuid IS NULL", self::table()
		) );
		return is_string( $id ) && wp_is_uuid( $id ) ? $id : null;
	}

	/** CMS projection must not provision other slots as a side effect of a GET. */
	public static function without_seeding( callable $read ) {
		$previous = self::$seed_on_read;
		self::$seed_on_read = false;
		try { return $read(); }
		finally { self::$seed_on_read = $previous; }
	}

	public static function resolve( string $uuid ) : ?array {
		self::install();
		if ( self::SCHEMA_VERSION !== get_option( self::SCHEMA_OPTION ) ) { return null; }
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT actor_identity_id, object_uuid, post_id, kind, fixed_slot FROM %i WHERE collection_uuid=%s',
			$wpdb->prefix . 'ax_ap_collections', $uuid
		), ARRAY_A );
		if ( ! $row ) { return null; }
		if ( null !== $row['post_id'] ) {
			return array( 'post_id' => (int) $row['post_id'], 'kind' => $row['kind'] );
		}
		if ( null !== $row['object_uuid'] ) {
			return array( 'object_uuid' => $row['object_uuid'], 'kind' => $row['kind'] );
		}
		if ( 0 === (int) $row['actor_identity_id'] ) {
			return 'shared_inbox' === $row['fixed_slot'] && 'inbox' === $row['kind'] ? array( 'actor' => null, 'kind' => 'shared_inbox' ) : null;
		}
		$actor = axismundi_actors_get_by_identity( (int) $row['actor_identity_id'] );
		if ( ! $actor || ! $actor->is_local()
			|| axismundi_ap_rest_url( '/actors/' . $actor->get_uuid() ) !== $actor->get_uri() ) {
			return null;
		}
		if ( null !== $row['fixed_slot'] && ! self::actor_role_attached( $actor, $row['fixed_slot'] ) ) { return null; }
		return array( 'actor' => $actor, 'kind' => $row['kind'], 'role' => $row['fixed_slot'] );
	}

	public static function install() : void {
		if ( self::SCHEMA_VERSION === get_option( self::SCHEMA_OPTION ) ) { return; }
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( self::registry_schema() );
		$table = $wpdb->prefix . 'ax_ap_collections';
		$post_kind = $wpdb->get_results( $wpdb->prepare(
			'SHOW INDEX FROM %i WHERE Key_name=%s AND Non_unique=0', $table, 'post_kind'
		), ARRAY_A );
		if ( 'object_kind' === $wpdb->get_var( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name=%s', $table, 'object_kind' ), 2 )
			&& array( 1 => 'post_id', 2 => 'kind' ) == array_column( (array) $post_kind, 'Column_name', 'Seq_in_index' ) ) {
			$legacy = (string) get_option( self::SHARED_INBOX_OPTION, '' );
			if ( '' !== $legacy && ! wp_is_uuid( $legacy ) ) { return; }
			$existing = self::site_slot_uuid();
			if ( null === $existing ) {
				if ( false === $wpdb->query( $wpdb->prepare(
					"INSERT INTO %i (collection_uuid,actor_identity_id,kind,fixed_slot)
					 VALUES (%s,0,'inbox','shared_inbox') ON DUPLICATE KEY UPDATE id=id",
					self::table(), '' !== $legacy ? $legacy : wp_generate_uuid4()
				) ) ) { return; }
				$existing = self::site_slot_uuid();
			}
			if ( null === $existing || ( '' !== $legacy && $existing !== $legacy ) ) { return; }
			if ( '' !== $legacy ) { delete_option( self::SHARED_INBOX_OPTION ); }
			update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, false );
		}
	}

	/** Register a local Object slot without changing an existing collection ID. */
	public static function object_path( string $uuid, string $kind, bool $create = false ) : ?string {
		if ( ! wp_is_uuid( $uuid ) || ! in_array( $kind, self::OBJECT_SLOTS, true ) ) { return null; }
		if ( self::SCHEMA_VERSION !== get_option( self::SCHEMA_OPTION ) ) { return null; }
		global $wpdb;
		$table = $wpdb->prefix . 'ax_ap_collections';
		$lookup = $wpdb->prepare( 'SELECT collection_uuid FROM %i WHERE object_uuid=%s AND kind=%s', $table, $uuid, $kind );
		$id = $wpdb->get_var( $lookup );
		if ( self::$seed_on_read && $create && ! is_string( $id ) ) {
			$wpdb->query( $wpdb->prepare(
				'INSERT INTO %i (collection_uuid,actor_identity_id,object_uuid,kind)
				 VALUES (%s,0,%s,%s) ON DUPLICATE KEY UPDATE id=id',
				$table, wp_generate_uuid4(), $uuid, $kind
			) );
			$id = $wpdb->get_var( $lookup );
		}
		return is_string( $id ) ? '/collections/' . $id : null;
	}

	/** Register a WordPress post slot without assigning an Object UUID. */
	public static function post_path( int $post_id, string $kind, bool $create = true ) : ?string {
		if ( $post_id < 1 || ! in_array( $kind, array( 'likes', 'shares' ), true ) ) { return null; }
		self::install();
		if ( self::SCHEMA_VERSION !== get_option( self::SCHEMA_OPTION ) ) { return null; }
		global $wpdb;
		$table = $wpdb->prefix . 'ax_ap_collections';
		$lookup = $wpdb->prepare( 'SELECT collection_uuid FROM %i WHERE post_id=%d AND kind=%s', $table, $post_id, $kind );
		$id = $wpdb->get_var( $lookup );
		if ( self::$seed_on_read && $create && ! is_string( $id ) ) {
			$wpdb->query( $wpdb->prepare(
				'INSERT INTO %i (collection_uuid,actor_identity_id,post_id,kind) VALUES (%s,0,%d,%s) ON DUPLICATE KEY UPDATE id=id',
				$table, wp_generate_uuid4(), $post_id, $kind
			) );
			$id = $wpdb->get_var( $lookup );
		}
		return is_string( $id ) ? '/collections/' . $id : null;
	}

	/** @return Generator<array{activity:Axismundi_Activity,time:string}> Effective reactions in ledger order. */
	public static function object_reactions( string $uri, string $type ) : Generator {
		if ( ! in_array( $type, array( 'Like', 'Announce' ), true ) ) { return; }
		global $wpdb;
		$plain = 'Like' === $type ? 'AND reaction_key IS NULL' : '';
		$sort = 'COALESCE(published_at, received_at, created_at)';
		$after = '';
		while ( true ) {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT *, {$sort} AS reaction_sort_at FROM %i
				 WHERE activity_type=%s AND object_uri_hash=%s AND BINARY object_uri=BINARY %s
				 AND effective_status='active' {$plain} {$after}
				 ORDER BY reaction_sort_at DESC, id DESC LIMIT 100",
				axismundi_act_activities_table(), $type, hash( 'sha256', $uri ), $uri
			), ARRAY_A );
			if ( ! is_array( $rows ) ) { return; }
			foreach ( $rows as $row ) {
				yield array( 'activity' => axismundi_act_hydrate( $row ), 'time' => (string) $row['reaction_sort_at'] );
			}
			if ( count( $rows ) < 100 ) { return; }
			$last = end( $rows );
			$after = $wpdb->prepare( "AND ({$sort}, id) < (%s, %d)", $last['reaction_sort_at'], $last['id'] );
		}
	}

	/** Provision fixed collection IDs without changing any advertised URL. */
	public static function actor_role_attached( Axismundi_Actor $actor, string $role ) : bool {
		if ( ! function_exists( 'axismundi_actors_collection_attachment' ) ) { return true; }
		$attachment = axismundi_actors_collection_attachment( $actor, $role );
		// Providers from older integrations still opt in via the original provider filter.
		return null !== $attachment ? $attachment['attached'] : isset( apply_filters( 'axismundi_act_collection_read_providers', self::FIXED_COLLECTIONS )[ $role ] );
	}

	/** Identify a detached local target without minting an ID or granting access to it. */
	public static function detached_target( string $uri ) : bool {
		$prefix = rest_url( AXISMUNDI_AP_ID_NAMESPACE . '/' );
		if ( ! str_starts_with( $uri, $prefix ) ) { return false; }
		$path = substr( $uri, strlen( $prefix ) );
		if ( preg_match( '~^actors/([a-f0-9-]{36})/([a-z_]+)$~D', $path, $match ) ) {
			$actor = axismundi_actors_get_by_uuid( $match[1] );
			$role = $match[2];
			if ( ! isset( apply_filters( 'axismundi_act_collection_read_providers', self::FIXED_COLLECTIONS )[ $role ] ) ) { return false; }
		} elseif ( self::ready() && preg_match( '~^collections/([a-f0-9-]{36})$~D', $path, $match ) ) {
			global $wpdb;
			$row = $wpdb->get_row( $wpdb->prepare(
				'SELECT actor_identity_id, fixed_slot FROM %i WHERE collection_uuid=%s AND actor_identity_id>0 AND fixed_slot IS NOT NULL',
				self::table(), $match[1]
			), ARRAY_A );
			if ( ! $row ) { return false; }
			$actor = axismundi_actors_get_by_identity( (int) $row['actor_identity_id'] );
			$role = $row['fixed_slot'];
		} else {
			return false;
		}
		return $actor && $actor->is_local() && ! self::actor_role_attached( $actor, $role );
	}

	public static function seed_fixed( Axismundi_Actor $actor ) : bool {
		if ( ! $actor->is_local() || in_array( $actor->get_status(), array( 'disabled', 'tombstone' ), true ) ) { return true; }
		global $wpdb;
		$kinds = array_keys( apply_filters( 'axismundi_act_collection_read_providers', self::FIXED_COLLECTIONS ) );
		foreach ( $kinds as $kind ) {
			if ( ! is_string( $kind ) || ! preg_match( '/^[a-z_]{1,24}$/D', $kind ) || 'folder' === $kind ) { continue; }
			if ( ! self::actor_role_attached( $actor, $kind ) ) { continue; }
			if ( false === $wpdb->query( $wpdb->prepare(
				'INSERT INTO %i (collection_uuid,actor_identity_id,kind,fixed_slot)
				 VALUES (%s,%d,%s,%s) ON DUPLICATE KEY UPDATE id=id',
				$wpdb->prefix . 'ax_ap_collections', wp_generate_uuid4(), $actor->get_identity_id(), $kind, $kind
			) ) ) { return false; }
		}
		return true;
	}

	/** Resolve only an advertised fixed slot for an Actor already in the new ID space. */
	public static function fixed_path( string $path ) : string {
		if ( '/inbox' === $path ) {
			// The advertised sharedInbox. The old /inbox route stays registered as an alias.
			$uuid = self::shared_inbox_uuid();
			return '' !== $uuid ? '/collections/' . $uuid : $path;
		}
		if ( ! preg_match( '~^/actors/([a-f0-9-]{36})/([a-z_]+)$~D', $path, $match ) ) { return $path; }
		$actor = axismundi_actors_get_by_uuid( $match[1] );
		if ( ! $actor || ! self::actor_role_attached( $actor, $match[2] ) ) { return $path; }
		self::install();
		if ( self::SCHEMA_VERSION !== get_option( self::SCHEMA_OPTION ) ) { return $path; }
		global $wpdb;
		$uuid = $wpdb->get_var( $wpdb->prepare(
			"SELECT c.collection_uuid FROM %i c JOIN %i a ON a.identity_id=c.actor_identity_id
			 WHERE c.actor_identity_id>0 AND a.uuid=%s AND a.origin='local' AND BINARY a.canonical_uri=BINARY %s AND c.fixed_slot=%s",
			$wpdb->prefix . 'ax_ap_collections', axismundi_actors_actors_table(), $match[1],
			rest_url( AXISMUNDI_AP_ID_NAMESPACE . '/actors/' . $match[1] ), $match[2]
		) );
		if ( ! $uuid && self::$seed_on_read ) {
			$providers = apply_filters( 'axismundi_act_collection_read_providers', self::FIXED_COLLECTIONS );
			if ( ! $actor || ! $actor->is_local() || ! isset( $providers[ $match[2] ] )
				|| $actor->get_uri() !== rest_url( AXISMUNDI_AP_ID_NAMESPACE . '/actors/' . $match[1] )
				|| ! self::seed_fixed( $actor ) ) { return $path; }
			$uuid = $wpdb->get_var( $wpdb->prepare(
				'SELECT collection_uuid FROM %i WHERE actor_identity_id=%d AND fixed_slot=%s',
				$wpdb->prefix . 'ax_ap_collections', $actor->get_identity_id(), $match[2]
			) );
		}
		return is_string( $uuid ) && '' !== $uuid ? '/collections/' . $uuid : $path;
	}

	public static function read( WP_REST_Request $request ) {
		if ( array_key_exists( 'context', $request->get_query_params() ) ) {
			return Axismundi_Act_Collections_CMS::detail( $request );
		}
		$uuid = strtolower( (string) $request->get_url_params()['uuid'] );
		$row = self::resolve( $uuid );
		if ( ! $row ) { return self::missing(); }
		if ( isset( $row['post_id'] ) ) {
			return apply_filters( 'axismundi_act_post_collection_read', self::missing(), $request, $row['post_id'], $row['kind'] );
		}
		if ( isset( $row['object_uuid'] ) ) {
			return apply_filters( 'axismundi_act_object_collection_read', self::missing(), $request, $row['object_uuid'], $row['kind'] );
		}
		if ( 'shared_inbox' === $row['kind'] ) {
			// The provider builds the public projection and its own ids; nothing is per-Actor here.
			$forward = new WP_REST_Request( 'GET', $request->get_route() );
			$forward->set_query_params( array_intersect_key( $request->get_query_params(), array_fill_keys( array( 'page', 'cursor' ), true ) ) );
			return apply_filters( 'axismundi_act_collection_shared_inbox_read', self::missing(), $forward );
		}
		$actor = $row['actor'];
		$kind = $row['kind'];
		$providers = apply_filters( 'axismundi_act_collection_read_providers', self::FIXED_COLLECTIONS );
		$callback = $providers[ $kind ] ?? null;
		if ( ! is_callable( $callback ) ) { return self::missing(); }
		$forward = new WP_REST_Request( 'GET', $request->get_route() );
		$query_keys = array( 'page', 'cursor', 'type', 'activity_type', 'object_type', 'audience', 'in_reply_to' );
		if ( in_array( $kind, array( 'following', 'followers' ), true ) ) {
			$query_keys[] = 'itemProperties';
		}
		$forward->set_query_params( array_intersect_key( $request->get_query_params(), array_fill_keys( $query_keys, true ) ) );
		$forward->set_url_params( array( 'uuid' => $actor->get_uuid(), 'collection' => $kind ) );
		// Providers keep authority over the membership and its disclosure policy.
		$result = $callback( $forward );
		if ( is_wp_error( $result ) ) { return $result; }
		$response = rest_ensure_response( $result );
		if ( $response->is_error() ) { return $response; }
		$data = $response->get_data();
		if ( ! is_array( $data ) ) { return self::missing(); }
		$root = axismundi_ap_rest_url( '/collections/' . $uuid );
		foreach ( array( 'id', 'partOf', 'first', 'next', 'prev', 'last' ) as $member ) {
			if ( ! is_string( $data[ $member ] ?? null ) ) { continue; }
			$query = array();
			wp_parse_str( (string) wp_parse_url( $data[ $member ], PHP_URL_QUERY ), $query );
			unset( $query['rest_route'] );
			$data[ $member ] = $query ? add_query_arg( $query, $root ) : $root;
		}
		$response->set_data( $data );
		$response->header( 'Cache-Control', 'private, no-store' );
		$response->set_headers( array_filter( $response->get_headers(), static fn ( string $name ): bool =>
			0 !== strcasecmp( 'Link', $name ), ARRAY_FILTER_USE_KEY ) );
		if ( ! empty( $data['next'] ) ) { $response->link_header( 'next', $data['next'] ); }
		return $response;
	}

	public static function post_permission( WP_REST_Request $request ) {
		$collection = self::resolve( strtolower( (string) ( $request->get_url_params()['uuid'] ?? '' ) ) );
		switch ( $collection['kind'] ?? '' ) {
			case 'outbox':
				return axismundi_act_outbox_permission( $request );
			case 'inbox':
				return apply_filters( 'axismundi_act_collection_inbox_permission', self::missing(), $request );
			case 'shared_inbox':
				return apply_filters( 'axismundi_act_collection_shared_inbox_permission', self::missing(), $request );
			default:
				return self::missing();
		}
	}

	public static function post( WP_REST_Request $request ) {
		$collection = self::resolve( strtolower( (string) ( $request->get_url_params()['uuid'] ?? '' ) ) );
		switch ( $collection['kind'] ?? '' ) {
			case 'outbox':
				return axismundi_act_post_actor_outbox( $request );
			case 'inbox':
				return apply_filters( 'axismundi_act_collection_inbox_post', self::missing(), $request );
			case 'shared_inbox':
				return apply_filters( 'axismundi_act_collection_shared_inbox_post', self::missing(), $request );
			default:
				return self::missing();
		}
	}

	private static function missing() : WP_Error {
		return new WP_Error( 'ax_ap_resource_not_found', 'ActivityPub collection not found.', array( 'status' => 404 ) );
	}
}

add_filter( 'axismundi_ap_resource_path', array( Axismundi_Act_Collections::class, 'fixed_path' ) );
add_filter( 'axismundi_actors_moderators_collection_owner', static function ( ?Axismundi_Actor $owner, string $uri ) : ?Axismundi_Actor {
	if ( $owner || ! preg_match( '~/collections/([a-f0-9-]{36})$~D', $uri, $matches )
		|| $uri !== rest_url( AXISMUNDI_AP_ID_NAMESPACE . '/collections/' . $matches[1] ) ) { return $owner; }
	$slot = Axismundi_Act_Collections::resolve( $matches[1] );
	return 'moderators' === ( $slot['role'] ?? null ) ? $slot['actor'] : null;
}, 10, 2 );
add_action( 'init', array( Axismundi_Act_Collections::class, 'install' ), 5 );

add_action( 'rest_api_init', static function () : void {
	register_rest_route( AXISMUNDI_AP_ID_NAMESPACE, '/collections', array(
		'methods' => WP_REST_Server::READABLE,
		'permission_callback' => '__return_true',
		'callback' => array( Axismundi_Act_Collections_CMS::class, 'listing' ),
	) );
	register_rest_route( AXISMUNDI_AP_ID_NAMESPACE, '/collections/(?P<uuid>[a-f0-9-]{36})', array( array(
		'methods' => WP_REST_Server::READABLE,
		'permission_callback' => '__return_true',
		'callback' => array( Axismundi_Act_Collections::class, 'read' ),
		'args' => array(
			'uuid' => array( 'type' => 'string', 'format' => 'uuid', 'required' => true ),
			'page' => array( 'type' => 'integer', 'minimum' => 1 ),
			'cursor' => array( 'type' => 'string', 'default' => '' ),
		),
	), array(
		'methods' => WP_REST_Server::CREATABLE,
		'callback' => array( Axismundi_Act_Collections::class, 'post' ),
		'permission_callback' => array( Axismundi_Act_Collections::class, 'post_permission' ),
		'args' => array( 'uuid' => array( 'type' => 'string', 'format' => 'uuid', 'required' => true ) ),
	) ) );
} );
