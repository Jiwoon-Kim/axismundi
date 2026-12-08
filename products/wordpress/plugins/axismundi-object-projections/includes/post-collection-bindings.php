<?php
/** Stable collection identity for projections backed by wp_posts. */

defined( 'ABSPATH' ) || exit;

final class Axismundi_OP_Post_Collection_Bindings {
	private const SCHEMA = 'ax_op_post_collection_bindings_schema';
	private static array $deleting = array();

	private static function table() : string {
		global $wpdb;
		return $wpdb->prefix . 'ax_op_post_objects';
	}

	public static function install() : bool {
		if ( '1' === get_option( self::SCHEMA ) ) { return true; }
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = self::table();
		$collate = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$table} (
			post_id bigint(20) unsigned NOT NULL,
			post_type varchar(20) NOT NULL,
			object_uri text NOT NULL,
			object_uri_hash char(64) NOT NULL,
			deleted_at datetime DEFAULT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (post_id),
			UNIQUE KEY object_uri_hash (object_uri_hash)
		) ENGINE=InnoDB {$collate}" );
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
		if ( array_diff( array( 'post_id', 'post_type', 'object_uri', 'object_uri_hash', 'created_at', 'deleted_at' ), $columns )
			|| 'object_uri_hash' !== $wpdb->get_var( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name=%s AND Non_unique=0', $table, 'object_uri_hash' ), 2 ) ) {
			return false;
		}
		update_option( self::SCHEMA, '1', false );
		return true;
	}

	private static function find( int $id = 0, string $uri = '' ) : ?array {
		if ( '1' !== get_option( self::SCHEMA ) ) { return null; }
		global $wpdb;
		$row = $id
			? $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE post_id=%d', self::table(), $id ), ARRAY_A )
			: $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE object_uri_hash=%s', self::table(), hash( 'sha256', $uri ) ), ARRAY_A );
		return $row && ( $id || hash_equals( $row['object_uri'], $uri ) ) ? $row : null;
	}

	private static function uri( WP_Post $post ) : ?string {
		return match ( $post->post_type ) {
			'post' => axismundi_op_post_object_uri( $post ),
			'attachment' => axismundi_op_core_attachment_uri( $post ),
			default => null,
		};
	}

	private static function visible( WP_Post $post ) : bool {
		return match ( $post->post_type ) {
			'post' => axismundi_op_post_article_supports( $post ) && axismundi_op_post_article_publicly_readable( $post ),
			'attachment' => axismundi_op_core_attachment_supports( $post ) && axismundi_op_core_attachment_visible( $post ),
			default => false,
		};
	}

	private static function matches( array $row, WP_Post $post, string $uri ) : bool {
		return $row['post_type'] === $post->post_type && hash_equals( $row['object_uri'], $uri )
			&& hash_equals( $uri, (string) self::uri( $post ) );
	}

	private static function conflict() : WP_Error {
		return new WP_Error( 'ax_op_post_collection_identity', 'The post does not match its collection binding.', array( 'status' => 409 ) );
	}

	/** Registry documentation and AP reads share the same binding lifecycle. */
	public static function describe( int $id, string $uri = '' ) {
		$row = self::find( $id, $uri );
		if ( ! $row ) { return null; }
		$post = get_post( (int) $row['post_id'] );
		$matches = $post instanceof WP_Post && self::matches( $row, $post, $row['object_uri'] );
		$visible = ! $row['deleted_at'] && $post instanceof WP_Post && self::visible( $post );
		if ( $visible && ! $matches ) { return self::conflict(); }
		$status = $row['deleted_at'] ? 'tombstone' : ( $visible ? 'active' : 'closed' );
		$authority = ! $row['deleted_at'] && $matches
			? ( 'attachment' === $post->post_type ? axismundi_op_attachment_actor_uri( $post ) : axismundi_op_post_actor_uri( $post ) ) : '';
		return array( 'id' => (int) $row['post_id'], 'uri' => $row['object_uri'], 'status' => $status, 'authority' => $authority, 'deleted_at' => $row['deleted_at'] );
	}

	public static function bind( WP_Post $post, string $uri ) {
		if ( ! self::visible( $post ) || '' === $uri ) { return null; }
		if ( ! hash_equals( $uri, (string) self::uri( $post ) ) ) { return self::conflict(); }
		if ( ! self::install() ) {
			return new WP_Error( 'ax_op_post_collection_storage', 'Collection bindings are unavailable.', array( 'status' => 503 ) );
		}
		global $wpdb;
		$id = (int) $post->ID;
		if ( ! ( $row = self::find( $id ) ) ) {
			$wpdb->query( $wpdb->prepare(
				'INSERT INTO %i (post_id,post_type,object_uri,object_uri_hash,created_at) VALUES (%d,%s,%s,%s,%s) ON DUPLICATE KEY UPDATE post_id=post_id',
				self::table(), $id, $post->post_type, $uri, hash( 'sha256', $uri ), current_time( 'mysql', true )
			) );
			$row = self::find( $id );
			if ( ! $row && ! self::find( 0, $uri ) ) {
				return new WP_Error( 'ax_op_post_collection_storage', 'The collection binding could not be stored.', array( 'status' => 503 ) );
			}
		}
		return $row && ! $row['deleted_at'] && self::matches( $row, $post, $uri ) ? $row : self::conflict();
	}

	public static function deleting( int $post_id, WP_Post $post ) : void {
		unset( self::$deleting[ $post_id ] );
		$row = self::find( $post_id );
		if ( ! $row || $row['deleted_at'] || ! self::matches( $row, $post, $row['object_uri'] ) ) { return; }
		self::$deleting[ $post_id ] = $row['object_uri_hash'];
	}

	public static function deleted( int $post_id ) : void {
		$hash = self::$deleting[ $post_id ] ?? null;
		unset( self::$deleting[ $post_id ] );
		if ( null === $hash ) { return; }
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			'UPDATE %i SET deleted_at=%s WHERE post_id=%d AND object_uri_hash=%s AND deleted_at IS NULL',
			self::table(), current_time( 'mysql', true ), $post_id, $hash
		) );
	}

	public static function read( $missing, WP_REST_Request $request, int $id, string $kind ) {
		if ( ! axismundi_op_activities_registry_compatible() ) { return $missing; }
		$row = self::describe( $id );
		if ( is_wp_error( $row ) ) { return $row; }
		if ( ! $row || ! in_array( $kind, array( 'likes', 'shares' ), true ) ) { return $missing; }
		$path = Axismundi_Act_Collections::post_path( $id, $kind, false );
		if ( ! $path ) { return $missing; }
		$root = axismundi_ap_rest_url( $path );
		if ( $row['deleted_at'] ) {
			$response = new WP_REST_Response( array(
				'@context' => 'https://www.w3.org/ns/activitystreams',
				'id' => $root,
				'type' => 'Tombstone',
				'formerType' => 'OrderedCollection',
				'deleted' => str_replace( ' ', 'T', $row['deleted_at'] ) . 'Z',
			), 410 );
			$response->header( 'Content-Type', 'application/activity+json; charset=' . get_option( 'blog_charset' ) );
			$response->header( 'Cache-Control', 'private, no-store' );
			return $response;
		}
		if ( 'active' !== $row['status'] ) { return $missing; }
		return Axismundi_OP_Local_Reaction_Collection::render( $request, $row['uri'], $kind, $root, axismundi_op_proxy_viewer() );
	}

	public static function alias( WP_REST_Request $request, string $uri, string $kind ) {
		$row = self::find( 0, $uri );
		if ( ! $row ) {
			$post = axismundi_op_authoritative_source_from_object_uri( $uri );
			if ( ! $post instanceof WP_Post || null === self::uri( $post ) ) { return null; }
			$row = self::bind( $post, $uri );
			if ( is_wp_error( $row ) ) { return $row; }
		}
		$missing = new WP_Error( 'ax_ap_resource_not_found', 'ActivityPub collection not found.', array( 'status' => 404 ) );
		if ( ! $row ) { return $missing; }
		$id = (int) $row['post_id'];
		if ( ! $row['deleted_at'] ) { Axismundi_Act_Collections::post_path( $id, $kind ); }
		return self::read( $missing, $request, $id, $kind );
	}
}

add_action( 'before_delete_post', array( Axismundi_OP_Post_Collection_Bindings::class, 'deleting' ), 10, 2 );
add_action( 'delete_attachment', array( Axismundi_OP_Post_Collection_Bindings::class, 'deleting' ), 10, 2 );
add_action( 'deleted_post', array( Axismundi_OP_Post_Collection_Bindings::class, 'deleted' ) );
add_filter( 'axismundi_act_post_collection_read', array( Axismundi_OP_Post_Collection_Bindings::class, 'read' ), 10, 4 );
