<?php
/** The public Shared Inbox is an ordered view over the original repositories. */
defined( 'ABSPATH' ) || exit;

final class Axismundi_Act_Shared_Inbox {
	private const READY = 'ax_act_shared_inbox_backfilled';
	private static array $pending = array();

	public static function table() : string {
		global $wpdb;
		return $wpdb->prefix . 'ax_ap_shared_feed';
	}

	public static function install() : bool {
		global $wpdb;
		$table = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$table} (
			seq bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			source_kind varchar(12) NOT NULL,
			source_key varchar(64) NOT NULL,
			PRIMARY KEY  (seq),
			UNIQUE KEY source_identity (source_kind,source_key)
		) ENGINE=InnoDB {$charset};" );
		$unique = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name=%s AND Non_unique=0', $table, 'source_identity' ), ARRAY_A );
		return array( 1 => 'source_kind', 2 => 'source_key' ) == array_column( (array) $unique, 'Column_name', 'Seq_in_index' );
	}

	public static function ready() : bool {
		return '1' === get_option( self::READY );
	}

	/** The historical ordering is a one-time convention, not reconstructed timestamps. */
	public static function backfill() : void {
		if ( self::ready() || AXISMUNDI_ACT_DB_VERSION !== (string) get_option( AXISMUNDI_ACT_DB_VERSION_OPTION )
			|| ! function_exists( 'axismundi_op_remote_objects_table' ) || ! function_exists( 'axismundi_op_local_objects_table' ) ) { return; }
		global $wpdb;
		$lock = 'ax_shared_feed_' . md5( DB_NAME . ':' . self::table() );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) ) ) { return; }
		try {
			// Another worker may have completed while this request was waiting.
			wp_cache_delete( self::READY, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			if ( self::ready() || false === $wpdb->query( 'START TRANSACTION' ) ) { return; }
			$statements = array(
				$wpdb->prepare(
					"SELECT 'wp', p.ID FROM %i p
					 WHERE p.post_type IN ('post','attachment') AND p.post_status <> 'auto-draft'
					 AND NOT (p.post_type='attachment' AND p.post_status='private' AND EXISTS (
					   SELECT 1 FROM %i m WHERE m.post_id=p.ID AND m.meta_key='_wp_attachment_context' AND m.meta_value='upgrader'
					 )) ORDER BY p.ID",
					$wpdb->posts, $wpdb->postmeta
				),
				$wpdb->prepare( "SELECT 'local', local_uuid FROM %i ORDER BY id", axismundi_op_local_objects_table() ),
				$wpdb->prepare( "SELECT 'activity', id FROM %i ORDER BY id", axismundi_act_activities_table() ),
				$wpdb->prepare( "SELECT 'remote', object_uri_hash FROM %i ORDER BY id", axismundi_op_remote_objects_table() ),
			);
			$insert = $wpdb->prepare( 'INSERT INTO %i (source_kind,source_key) ', self::table() );
			foreach ( $statements as $statement ) {
				if ( false === $wpdb->query( $insert . $statement . ' ON DUPLICATE KEY UPDATE seq=seq' ) ) {
					$wpdb->query( 'ROLLBACK' );
					return;
				}
			}
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				$wpdb->query( 'ROLLBACK' );
				return;
			}
			update_option( self::READY, '1', false );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	public static function record( string $kind, string $key ) : void {
		if ( '' === $key ) { return; }
		if ( ! self::ready() ) {
			self::$pending[] = array( $kind, $key );
			return;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			'INSERT INTO %i (source_kind,source_key) VALUES (%s,%s) ON DUPLICATE KEY UPDATE seq=seq',
			self::table(), $kind, $key
		) );
	}

	public static function flush_pending() : void {
		if ( ! self::$pending ) { return; }
		self::backfill();
		if ( ! self::ready() ) { return; }
		foreach ( self::$pending as [ $kind, $key ] ) { self::record( $kind, $key ); }
		self::$pending = array();
	}

	private static function eligible_post( WP_Post $post ) : bool {
		return in_array( $post->post_type, array( 'post', 'attachment' ), true ) && 'auto-draft' !== $post->post_status
			&& ! ( 'attachment' === $post->post_type && 'private' === $post->post_status
				&& 'upgrader' === get_post_meta( $post->ID, '_wp_attachment_context', true ) );
	}

	public static function record_post( int $id, WP_Post $post ) : void {
		if ( self::eligible_post( $post ) ) { self::record( 'wp', (string) $id ); }
	}

	public static function record_attachment( int $id ) : void {
		$post = get_post( $id );
		if ( $post instanceof WP_Post ) { self::record_post( $id, $post ); }
	}

	private static function member( array $entry ) : ?array {
		global $wpdb;
		$key = $entry['source_key'];
		switch ( $entry['source_kind'] ) {
			case 'wp':
				$post = get_post( (int) $key );
				if ( ! $post instanceof WP_Post || ! self::eligible_post( $post ) ) { return null; }
				$visible = 'post' === $post->post_type ? axismundi_op_post_article_publicly_readable( $post ) : axismundi_op_core_attachment_visible( $post );
				if ( ! $visible ) { return null; }
				$doc = axismundi_op_transform_object( $post );
				if ( is_array( $doc ) && 'attachment' === $post->post_type && ! isset( $doc['to'] ) && ! isset( $doc['cc'] ) ) {
					$doc['to'] = array( 'https://www.w3.org/ns/activitystreams#Public' );
				}
				break;
			case 'local':
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE local_uuid=%s', axismundi_op_local_objects_table(), $key ), ARRAY_A );
				if ( ! $row || empty( $row['publicly_readable'] ) || 'active' !== $row['object_status'] || ! empty( $row['deleted_at'] ) ) { return null; }
				$basis = json_decode( $row['document_json'], true );
				if ( ! is_array( $basis ) || ! axismundi_op_local_document_public( $basis ) ) { return null; }
				$row['document'] = $basis;
				$doc = axismundi_op_transform_local_body( new Axismundi_OP_Local_Source( $row ) );
				break;
			case 'activity':
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id=%d', axismundi_act_activities_table(), (int) $key ), ARRAY_A );
				if ( ! $row ) { return null; }
				$activity = axismundi_act_hydrate( $row );
				return axismundi_act_audience_is_public( $activity->get_audience() ) ? axismundi_act_collection_payload( $activity->get_payload(), false ) : null;
			case 'remote':
				$row = axismundi_op_get_remote_object_by_hash( $key );
				if ( ! $row || 'active' !== $row['object_status'] ) { return null; }
				$doc = $row['payload'];
				break;
			default:
				return null;
		}
		return is_array( $doc ) && axismundi_op_local_document_public( $doc ) ? axismundi_act_omit_blind_addresses( $doc ) : null;
	}

	private static function first_upper() {
		global $wpdb;
		if ( ! self::ready() ) { return self::unavailable(); }
		$max = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(seq) FROM %i', self::table() ) );
		return '' === $wpdb->last_error ? (int) $max + 1 : self::unavailable();
	}

	public static function first() {
		$upper = self::first_upper();
		return is_wp_error( $upper ) ? $upper : self::cursor_at( 20, $upper );
	}

	private static function page_id( int $upper, int $lower ) : string {
		$range = "s$upper-$lower";
		return $range . '-' . substr( hash_hmac( 'sha256', self::table() . ':' . $range, wp_salt( 'nonce' ) ), 0, 32 );
	}

	public static function page( int $limit, string $cursor ) {
		if ( ! self::ready() ) { return self::unavailable(); }
		$fixed = false;
		$lower = 1;
		if ( '' === $cursor ) {
			$upper = self::first_upper();
			if ( is_wp_error( $upper ) ) { return $upper; }
			$cursor = 's' . $upper;
		}
		if ( preg_match( '/\As([1-9][0-9]{0,17})(?:-([1-9][0-9]{0,17})-[0-9a-f]{32})?\z/', $cursor, $match ) ) {
			$upper = (int) $match[1];
			$fixed = isset( $match[2] );
			$lower = $fixed ? (int) $match[2] : 1;
			if ( $lower > $upper || ( $fixed && ! hash_equals( self::page_id( $upper, $lower ), $cursor ) ) ) { return self::bad_cursor(); }
		} else {
			return self::bad_cursor();
		}
		$limit = max( 1, min( 50, $limit ) );
		$page = self::scan_page( $limit, $upper, $lower, $fixed );
		if ( is_wp_error( $page ) ) { return $page; }
		$next = $page['has_more'] ? self::cursor_at( $limit, $page['lower'] ) : '';
		if ( is_wp_error( $next ) ) { return $next; }
		return array( 'items' => $page['items'], 'has_more' => $page['has_more'], 'next_cursor' => $next, 'page_cursor' => self::page_id( $upper, $page['lower'] ) );
	}

	/** Resolve one page boundary without recursively looking ahead to its next page. */
	private static function cursor_at( int $limit, int $upper ) {
		$page = self::scan_page( $limit, $upper );
		return is_wp_error( $page ) ? $page : self::page_id( $upper, $page['lower'] );
	}

	private static function scan_page( int $limit, int $upper, int $lower = 1, bool $fixed = false ) {
		global $wpdb;
		$scan = $upper;
		$items = array();
		$scanned = 0;
		do {
			$rows = $wpdb->get_results( $wpdb->prepare(
				'SELECT seq,source_kind,source_key FROM %i WHERE seq < %d AND seq >= %d ORDER BY seq DESC LIMIT 100',
				self::table(), $scan, $lower
			), ARRAY_A );
			if ( null === $rows || '' !== $wpdb->last_error ) { return self::unavailable(); }
			foreach ( $rows as $row ) {
				$member = self::member( $row );
				if ( ! $fixed && null !== $member && count( $items ) >= $limit ) {
					$lower = $scan;
					break 2;
				}
				$scan = (int) $row['seq'];
				if ( null !== $member ) { $items[] = $member; }
				// Bound work even in an almost entirely private archive.
				if ( ! $fixed && 1000 === ++$scanned && $scan > 1 ) {
					$lower = $scan;
					break 2;
				}
			}
		} while ( 100 === count( $rows ) );
		return array( 'items' => $items, 'has_more' => $lower > 1, 'lower' => $lower );
	}

	private static function unavailable() : WP_Error {
		return new WP_Error( 'ax_act_inbox_read', 'The shared Inbox could not be read.', array( 'status' => 503 ) );
	}

	private static function bad_cursor() : WP_Error {
		return new WP_Error( 'ax_act_inbox_cursor', 'Invalid shared Inbox cursor.', array( 'status' => 400 ) );
	}
}

add_action( 'init', array( Axismundi_Act_Shared_Inbox::class, 'backfill' ), 1 );
add_action( 'shutdown', array( Axismundi_Act_Shared_Inbox::class, 'flush_pending' ) );
add_action( 'wp_after_insert_post', array( Axismundi_Act_Shared_Inbox::class, 'record_post' ), 10, 2 );
add_action( 'add_attachment', array( Axismundi_Act_Shared_Inbox::class, 'record_attachment' ) );
add_action( 'axismundi_act_activity_recorded', static fn( Axismundi_Activity $activity ) => Axismundi_Act_Shared_Inbox::record( 'activity', (string) $activity->get_id() ), 5 );
add_action( 'axismundi_op_local_object_stored', static fn( array $row ) => Axismundi_Act_Shared_Inbox::record( 'local', $row['local_uuid'] ) );
add_action( 'axismundi_op_remote_object_stored', static fn( array $row ) => Axismundi_Act_Shared_Inbox::record( 'remote', $row['object_uri_hash'] ) );
