<?php
/** Account-scoped immutable C2S bytes; not attachments or a remote-media cache. */
namespace Axismundi\Jmap\Blobs;
defined( 'ABSPATH' ) || exit;

const SCHEMA_VERSION = '6';
const PROBE_VERSION = 3;
const ID_PATTERN = 'b[0-9a-f]{64}';

function new_blob_id( string $digest ) : string { return 'b' . $digest; }
function valid_blob_id( string $id ) : bool { return 1 === preg_match( '/\A' . ID_PATTERN . '\z/D', $id ); }
/** Allocation policy only; existing content is always read from its recorded path. */
function blob_shard( string $id ) : string {
	$digest = substr( $id, 1 );
	return substr( $digest, 0, 2 ) . ( 2 === (int) apply_filters( 'axismundi_jmap_blob_shard_depth', 1 ) ? '/' . substr( $digest, 2, 2 ) : '' );
}

function valid_storage_path( $path ) : bool {
	if ( ! is_string( $path ) || '' === $path || strlen( $path ) > 255 || str_contains( $path, '\\' ) || preg_match( '/[^A-Za-z0-9_\/.\-]/', $path ) ) { return false; }
	foreach ( explode( '/', $path ) as $part ) {
		if ( '' === $part || '.' === $part || '..' === $part ) { return false; }
	}
	return true;
}

/** Both staging and final allocation reject symlinked directory components. */
function ensure_directory( string $root, string $relative ) : bool {
	if ( ! valid_storage_path( $relative ) ) { return false; }
	$directory = $root . '/' . $relative;
	if ( ! wp_mkdir_p( $directory ) ) { return false; }
	$component = $root;
	foreach ( explode( '/', $relative ) as $part ) {
		$component .= '/' . $part;
		if ( is_link( $component ) ) { return false; }
	}
	$resolved = realpath( $directory );
	return $resolved && within( $resolved, $root );
}

function table() : string { global $wpdb; return $wpdb->prefix . 'ax_jmap_blobs'; }
function refs_table() : string { global $wpdb; return $wpdb->prefix . 'ax_jmap_blob_refs'; }
function uploads_table() : string { global $wpdb; return $wpdb->prefix . 'ax_jmap_blob_uploads'; }
function failure( string $message, int $status = 503, array $details = array() ) : \WP_Error {
	return new \WP_Error( 'ax_jmap_blob', $message, array( 'status' => $status ) + $details );
}

function install() : void {
	if ( '2' !== get_option( 'ax_jmap_db_version' ) || SCHEMA_VERSION === get_option( 'ax_jmap_blob_version' ) ) { return; }
	if ( ! lock( 'schema' ) ) { return; }
	try {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$blobs = table(); $refs = refs_table(); $uploads = uploads_table(); $charset = $wpdb->get_charset_collate();
	// dbDelta cannot replace an existing primary key.
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $refs ) ) ) === $refs ) {
		$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$refs}" );
		if ( ! in_array( 'account_identity_id', $columns, true ) && false === $wpdb->query( "ALTER TABLE {$refs} ADD account_identity_id bigint(20) unsigned NOT NULL DEFAULT 0" ) ) { return; }
		$primary = $wpdb->get_results( "SHOW INDEX FROM {$refs} WHERE Key_name='PRIMARY'", ARRAY_A );
		if ( ! in_array( 'account_identity_id', array_column( $primary ?: array(), 'Column_name' ), true ) && false === $wpdb->query( "ALTER TABLE {$refs} DROP PRIMARY KEY, ADD PRIMARY KEY (blob_id,account_identity_id,owner_kind,owner_ref)" ) ) { return; }
	}
	dbDelta( "CREATE TABLE {$blobs} (
		blob_id varchar(65) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		content_hash char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		size bigint(20) unsigned NOT NULL,
		content_type varchar(255) NOT NULL,
		storage_backend varchar(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'fs',
		storage_root text NOT NULL,
		storage_path varchar(255) NOT NULL DEFAULT '',
		pending tinyint(1) unsigned NOT NULL DEFAULT 0,
		created_at datetime NOT NULL,
		PRIMARY KEY  (blob_id)
	) ENGINE=InnoDB {$charset};
	CREATE TABLE {$refs} (
		blob_id varchar(65) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		account_identity_id bigint(20) unsigned NOT NULL DEFAULT 0,
		owner_kind varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		owner_ref varchar(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		PRIMARY KEY  (blob_id,account_identity_id,owner_kind,owner_ref)
	) ENGINE=InnoDB {$charset};
	CREATE TABLE {$uploads} (
		blob_id varchar(65) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		account_identity_id bigint(20) unsigned NOT NULL,
		uploader_user_id bigint(20) unsigned NOT NULL,
		size bigint(20) unsigned NOT NULL,
		content_type varchar(255) NOT NULL,
		created_at datetime NOT NULL,
		expires_at datetime NOT NULL,
		PRIMARY KEY  (blob_id,account_identity_id,uploader_user_id),
		KEY account_uploader (account_identity_id,uploader_user_id),
		KEY expires_at (expires_at)
	) ENGINE=InnoDB {$charset};" );
	if ( $wpdb->last_error ) { return; }
	foreach ( array( $blobs, $refs, $uploads ) as $table ) {
		$type = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i WHERE Field=%s', $table, 'blob_id' ), ARRAY_A );
		if ( $wpdb->last_error || 'varchar(65)' !== strtolower( (string) ( $type['Type'] ?? '' ) ) ) { return; }
	}
	$primary = $wpdb->get_results( "SHOW INDEX FROM {$refs} WHERE Key_name='PRIMARY'", ARRAY_A );
	if ( ! in_array( 'account_identity_id', array_column( $primary ?: array(), 'Column_name' ), true ) && false === $wpdb->query( "ALTER TABLE {$refs} DROP PRIMARY KEY, ADD PRIMARY KEY (blob_id,account_identity_id,owner_kind,owner_ref)" ) ) { return; }
	$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$blobs}" );
	// Rows written before schema 5 are filesystem rows; the column default records that.
	if ( $wpdb->last_error || array_diff( array( 'storage_backend', 'pending' ), $columns ) ) { return; }
	// Finish copying development ownership before removing its obsolete columns.
	if ( in_array( 'account_identity_id', $columns, true ) && in_array( 'uploader_user_id', $columns, true ) && in_array( 'expires_at', $columns, true ) ) {
		if ( false === $wpdb->query( "INSERT IGNORE INTO {$uploads} (blob_id,account_identity_id,uploader_user_id,size,content_type,created_at,expires_at) SELECT blob_id,account_identity_id,uploader_user_id,size,content_type,created_at,expires_at FROM {$blobs} WHERE account_identity_id>0 AND uploader_user_id>0" ) ) { return; }
		if ( false === $wpdb->query( "UPDATE {$refs} r INNER JOIN {$blobs} b ON b.blob_id=r.blob_id SET r.account_identity_id=b.account_identity_id WHERE r.account_identity_id=0 AND b.account_identity_id>0" ) ) { return; }
	}
	// Record the old layout once, without moving files or retaining public legacy routes.
	do {
		$rows = $wpdb->get_results( "SELECT * FROM {$blobs} WHERE storage_path='' LIMIT 100", ARRAY_A );
		if ( $wpdb->last_error ) { return; }
		foreach ( $rows as $entry ) {
			$id = $entry['blob_id'];
			if ( valid_blob_id( $id ) ) { $relative = substr( $id, 1, 2 ) . '/' . $id; }
			elseif ( preg_match( '/\A[a-f0-9]{64}\z/D', $id ) ) { $relative = 'a' . (int) ( $entry['account_identity_id'] ?? 0 ) . '/' . substr( $id, 0, 2 ) . '/' . $id; }
			elseif ( preg_match( '/\Ab[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D', $id ) ) { $relative = 'a' . (int) ( $entry['account_identity_id'] ?? 0 ) . '/' . substr( $id, 1, 2 ) . '/' . $id; }
			else { return; }
			if ( ! valid_storage_path( $relative ) || false === $wpdb->update( $blobs, array( 'storage_path' => $relative ), array( 'blob_id' => $id ) ) ) { return; }
		}
	} while ( count( $rows ) === 100 );
	foreach ( array( 'account_identity_id', 'uploader_user_id', 'expires_at' ) as $column ) {
		if ( in_array( $column, $columns, true ) && false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN %i', $blobs, $column ) ) ) { return; }
	}
	delete_option( 'ax_jmap_blob_verified' );
	update_option( 'ax_jmap_blob_version', SCHEMA_VERSION, false );
	} finally { unlock( 'schema' ); }
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\install', 30 );

function within( string $path, string $parent ) : bool {
	$path = untrailingslashit( wp_normalize_path( $path ) );
	$parent = untrailingslashit( wp_normalize_path( $parent ) );
	return $path === $parent || str_starts_with( $path, $parent . '/' );
}

/** Blob paths are local to this process, not a WordPress update transport. */
function local_filesystem() : \WP_Filesystem_Direct {
	static $filesystem;
	if ( null === $filesystem ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$filesystem = new \WP_Filesystem_Direct( null );
	}
	return $filesystem;
}

/**
 * A temporary directory that is not under anything the web server may serve. Plaintext copies
 * pass through here on upload and download, so get_temp_dir() is not enough: it honours
 * WP_TEMP_DIR and can fall back to WP_CONTENT_DIR, which is public on hosts like WordPress.com.
 * Returns a failure, before any byte is written, when no such directory exists.
 */
function private_temp_dir() {
	$uploads = wp_upload_dir( null, false );
	$public = array_filter( array( ABSPATH, WP_CONTENT_DIR, $uploads['basedir'] ?? '', $_SERVER['DOCUMENT_ROOT'] ?? '' ) );
	// Hosts can name another private directory; every candidate still has to pass the checks below.
	$candidates = (array) apply_filters( 'axismundi_jmap_blob_temp_candidates', array( sys_get_temp_dir(), (string) ini_get( 'upload_tmp_dir' ) ) );
	foreach ( array_unique( array_filter( $candidates, 'is_string' ) ) as $candidate ) {
		$base = realpath( $candidate );
		if ( ! $base || ! is_dir( $base ) || ! local_filesystem()->is_writable( $base ) ) { continue; }
		$base = wp_normalize_path( $base );
		foreach ( $public as $parent ) {
			$parent = wp_normalize_path( realpath( $parent ) ?: $parent );
			if ( within( $base, $parent ) || within( $parent, $base ) ) { continue 2; }
		}
		$directory = $base . '/axismundi-jmap';
		// Create with 0700 rather than creating with default permissions and chmod afterward.
		if ( is_link( $directory ) || ( ! is_dir( $directory ) && ! mkdir( $directory, 0700 ) ) || ! local_filesystem()->is_writable( $directory ) ) { continue; }
		$resolved = realpath( $directory );
		if ( $resolved && within( $resolved, $base ) ) { return wp_normalize_path( $resolved ); }
	}
	return failure( 'No private temporary directory is available outside the web root.' );
}

/** An empty temporary file in private_temp_dir(). The caller deletes it. */
function private_temp_file( string $prefix ) {
	$directory = private_temp_dir();
	if ( is_wp_error( $directory ) ) { return $directory; }
	$file = tempnam( $directory, $prefix );
	if ( ! $file || ! within( wp_normalize_path( (string) realpath( $file ) ), $directory ) ) { return failure( 'Temporary storage is unavailable.' ); }
	return $file;
}

/**
 * Where new blobs are written. Existing rows are always read from the backend and root they
 * recorded, so changing this moves nothing and strands nothing.
 */
function backend() : string { return 's3' === get_option( 'ax_jmap_blob_backend', 'fs' ) ? 's3' : 'fs'; }

/** Custom roots must be outside the actual public document root, content and uploads. */
/**
 * Where new blobs go. The arguments describe a candidate (wp-admin probes one before saving it);
 * omitted, the saved settings are used.
 */
function location( ?string $backend = null, ?string $root = null, ?array $s3 = null ) {
	if ( 's3' === ( $backend ?? backend() ) ) {
		$config = $s3 ?? S3\config();
		if ( null === $config ) { return failure( 'S3-compatible storage is selected but its configuration constants are missing or invalid.' ); }
		return array( 'backend' => 's3', 'root' => S3\store_id( $config ), 'public' => false, 'url' => null, 's3' => $config );
	}
	$uploads = wp_upload_dir( null, false );
	if ( ! empty( $uploads['error'] ) ) { return failure( 'Uploads configuration is unavailable.' ); }
	$configured = trim( null !== $root ? $root : (string) get_option( 'ax_jmap_blob_root', '' ) );
	$path = '' === $configured ? $uploads['basedir'] . '/axismundi-jmap/blobs' : $configured;
	if ( ! path_is_absolute( $path ) || str_contains( $path, '://' ) || ! wp_mkdir_p( $path ) || ! realpath( $path ) || ! local_filesystem()->is_writable( $path ) ) { return failure( 'Storage root must be a writable absolute local directory.' ); }
	$root = wp_normalize_path( realpath( $path ) );
	$default = wp_normalize_path( realpath( $uploads['basedir'] ) ?: $uploads['basedir'] ) . '/axismundi-jmap/blobs';
	$public = '' === $configured || $root === $default;
	if ( ! $public ) {
		foreach ( array( ABSPATH, WP_CONTENT_DIR, $uploads['basedir'], $_SERVER['DOCUMENT_ROOT'] ?? ABSPATH ) as $parent ) {
			if ( $parent && ( within( $root, realpath( $parent ) ?: $parent ) || within( realpath( $parent ) ?: $parent, $root ) ) ) { return failure( 'Custom roots must be outside, and not contain, the public web root and uploads.' ); }
		}
	}
	return array( 'backend' => 'fs', 'root' => $root, 'public' => $public, 'url' => $public ? $uploads['baseurl'] . '/axismundi-jmap/blobs' : null );
}

function guard( string $root ) : bool {
	$rules = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n";
	$files = array( '.htaccess' => $rules, 'web.config' => '<?xml version="1.0"?><configuration><system.webServer><security><authorization><remove users="*" roles="" verbs=""/><add accessType="Deny" users="*"/></authorization></security></system.webServer></configuration>', 'index.php' => "<?php\n// Silence is golden.\n" );
	foreach ( $files as $name => $body ) {
		$file = $root . '/' . $name;
		if ( is_link( $file ) ) { return false; }
		if ( is_readable( $file ) && file_get_contents( $file ) === $body ) { continue; }
		if ( ( file_exists( $file ) && ! local_filesystem()->is_writable( $file ) ) || ! local_filesystem()->is_writable( $root ) || strlen( $body ) !== file_put_contents( $file, $body, LOCK_EX ) ) { return false; }
	}
	return true;
}

/** Match directory entries, not incidental two-character substrings in an error page. */
function exposes_directory_entries( string $body, string $id ) : bool {
	if ( str_contains( $body, $id ) ) { return true; }
	$names = array( 'staging', explode( '/', blob_shard( $id ) )[0] );
	$html = new \WP_HTML_Tag_Processor( $body );
	while ( $html->next_tag( 'A' ) ) {
		$href = $html->get_attribute( 'href' );
		if ( ! is_string( $href ) ) { continue; }
		$path = wp_parse_url( $href, PHP_URL_PATH );
		if ( is_string( $path ) && in_array( basename( rtrim( rawurldecode( $path ), '/' ) ), $names, true ) ) { return true; }
	}
	foreach ( preg_split( '/\r\n|\r|\n/', trim( wp_strip_all_tags( $body ) ) ) as $line ) {
		if ( in_array( rtrim( trim( $line ), '/' ), $names, true ) ) { return true; }
	}
	return false;
}

/**
 * Probe an S3-compatible configuration without making it current: write a canary, read it back
 * signed, and require an unsigned GET of the same S3 API URL to be refused without the bytes.
 *
 * This proves only that the S3 API refuses unsigned reads. A bucket can still be public through
 * another hostname (R2's r2.dev subdomain or a custom domain), which this cannot see; the mode
 * name says exactly what was checked.
 */
function verify_s3( array $config ) {
	$temp = private_temp_file( 'jmap-s3-probe' );
	if ( is_wp_error( $temp ) ) { return $temp; }
	$bytes = random_bytes( 128 );
	$key = S3\object_key( $config, 'probe/' . new_blob_id( hash( 'sha256', $bytes ) ) );
	try {
		if ( 128 !== file_put_contents( $temp, $bytes ) ) { return failure( 'Probe file could not be written.' ); }
		if ( ! S3\put_file( $config, $key, $temp, hash( 'sha256', $bytes ) ) ) { return failure( 'S3-compatible storage refused a signed write.' ); }
		file_put_contents( $temp, '' );
		if ( ! S3\get_to_file( $config, $key, $temp ) || file_get_contents( $temp ) !== $bytes ) { return failure( 'S3-compatible storage did not return the written bytes.' ); }
		$anonymous = S3\anonymous_status( $config, $key, $bytes );
		if ( false === $anonymous ) { return failure( 'The S3 API serves the bytes without a signature.' ); }
		if ( is_wp_error( $anonymous ) || ! in_array( $anonymous, array( 400, 401, 403, 404 ), true ) ) { return failure( 'Unsigned S3 API access denial could not be established.' ); }
		return array( 'root' => S3\store_id( $config ), 'checked_at' => time(), 'mode' => 's3-api-unsigned-denied', 'http' => array( $anonymous ) );
	} finally {
		S3\delete( $config, $key );
		if ( is_file( $temp ) ) { wp_delete_file( $temp ); }
	}
}

/** A short-lived operational check, not a guarantee against future host/CDN changes. */
function verify_storage( ?string $backend = null, ?string $root = null, ?array $s3 = null ) {
	// A candidate (any argument given) is only probed: the active record belongs to the saved
	// settings, and the caller records the result when, and only if, it saves the candidate.
	$candidate = null !== $backend || null !== $root || null !== $s3;
	if ( ! $candidate ) { delete_option( 'ax_jmap_blob_verified' ); }
	$place = location( $backend, $root, $s3 );
	if ( is_wp_error( $place ) ) { return $place; }
	if ( $place['public'] && ! guard( $place['root'] ) ) { return failure( 'Storage guards could not be written.' ); }
	if ( 's3' === $place['backend'] ) {
		$result = verify_s3( $place['s3'] );
		if ( is_wp_error( $result ) ) { return $result; }
	} elseif ( ! $place['public'] ) {
		$result = array( 'root' => $place['root'], 'checked_at' => time(), 'mode' => 'outside-web-root' );
	} else {
		$bytes = random_bytes( 128 );
		$id = new_blob_id( hash( 'sha256', $bytes ) );
		$directory = $place['root'] . '/' . blob_shard( $id );
		if ( ! ensure_directory( $place['root'], blob_shard( $id ) ) ) { return failure( 'Probe directory is unavailable.' ); }
		$path = $directory . '/' . $id;
		if ( 128 !== file_put_contents( $path, $bytes, LOCK_EX ) ) { return failure( 'Probe file could not be written.' ); }
		$codes = array();
		try {
			foreach ( array( false, true, 'root' ) as $probe ) {
				$url = 'root' === $probe ? trailingslashit( $place['url'] ) : $place['url'] . '/' . blob_shard( $id ) . '/' . $id;
				$args = array( 'timeout' => 15, 'redirection' => 5, 'limit_response_size' => 1048576, 'cookies' => array(), 'headers' => array( 'Cache-Control' => 'no-cache' ) );
				if ( true === $probe ) { $args['headers']['Range'] = 'bytes=0-15'; }
				// Deployment adapters may route a loopback through an internal origin; never bypass the byte/status checks.
				$request = apply_filters( 'axismundi_jmap_blob_probe_request', array( 'url' => $url, 'args' => $args ) );
				if ( ! is_array( $request ) || ! is_string( $request['url'] ?? null ) || ! is_array( $request['args'] ?? null ) ) { return failure( 'Invalid storage probe routing.' ); }
				$request['args']['cookies'] = array();
				foreach ( array_keys( $request['args']['headers'] ?? array() ) as $header ) {
					if ( in_array( strtolower( $header ), array( 'cookie', 'authorization' ), true ) ) { unset( $request['args']['headers'][$header] ); }
				}
				$response = wp_remote_get( $request['url'], $request['args'] );
				if ( is_wp_error( $response ) ) { return failure( 'Storage verification could not reach the static URL.' ); }
				$body = wp_remote_retrieve_body( $response );
				$code = wp_remote_retrieve_response_code( $response );
				if ( str_contains( $body, substr( $bytes, 0, 16 ) ) || str_contains( $body, $bytes ) ) { return failure( 'Storage exposes private bytes through a static URL.' ); }
				if ( 'root' === $probe && exposes_directory_entries( $body, $id ) ) { return failure( 'Storage exposes directory entries through its root URL.' ); }
				if ( ! in_array( $code, array( 401, 403, 404, 410 ), true ) ) { return failure( 'Static access denial could not be established.' ); }
				$codes[] = $code;
			}
			$result = array( 'root' => $place['root'], 'checked_at' => time(), 'mode' => 'static-denied', 'http' => $codes );
		} finally { wp_delete_file( $path ); }
	}
	$result['layout'] = blob_shard( 'b' . str_repeat( '0', 64 ) );
	$result['probe_version'] = PROBE_VERSION;
	if ( ! $candidate ) { update_option( 'ax_jmap_blob_verified', $result, false ); }
	return $result;
}

function verification_matches( array $place, $verified ) : bool {
	return is_array( $verified ) && ( $verified['probe_version'] ?? 0 ) === PROBE_VERSION
		&& ( $verified['root'] ?? '' ) === $place['root']
		&& ( $verified['layout'] ?? '' ) === blob_shard( 'b' . str_repeat( '0', 64 ) )
		&& (int) ( $verified['checked_at'] ?? 0 ) > 0;
}

function verification_fresh( array $place, $verified ) : bool {
	return verification_matches( $place, $verified ) && (int) $verified['checked_at'] >= time() - 600;
}

function ready() {
	if ( SCHEMA_VERSION !== get_option( 'ax_jmap_blob_version' ) ) { return failure( 'Blob tables are unavailable.' ); }
	$place = location();
	if ( is_wp_error( $place ) ) { return $place; }
	if ( $place['public'] && ! guard( $place['root'] ) ) { delete_option( 'ax_jmap_blob_verified' ); return failure( 'Storage guards are unavailable.' ); }
	$verified = get_option( 'ax_jmap_blob_verified', array() );
	if ( ! verification_fresh( $place, $verified ) ) {
		delete_option( 'ax_jmap_blob_verified' );
		$verified = verify_storage();
		if ( is_wp_error( $verified ) ) { return $verified; }
	}
	return $place;
}

function actor( string $account, bool $write = false, ?int $user_id = null ) {
	$actor = \Axismundi\Jmap\account_actor( $account );
	$rights = $actor ? \Axismundi\Jmap\account_access( $actor, $user_id ?? get_current_user_id() ) : null;
	if ( null === $rights || ( $write && 'write' !== $rights ) ) { return failure( 'Account is unavailable or read-only.', 403 ); }
	return $actor;
}

function project_account( $account, $actor, $user ) {
	// Core blob upload is not publication and does not require a public profile or locked handle.
	// The role ceiling must also allow uploads, or the Account would read as writable for nothing it can do.
	if ( 'write' === \Axismundi\Jmap\account_access( $actor, $user ) && ( ! \Axismundi\Jmap\entitlement_ready()
		|| \Axismundi\Jmap\user_account_allows( (int) $user, $actor, 'jmapBlobUpload', \Axismundi\Jmap\runtime_registry() ) ) ) {
		$account->isReadOnly = false;
	}
	return $account;
}
add_filter( 'axismundi_jmap_account_projection', __NAMESPACE__ . '\\project_account', 10, 3 );

function default_max_size() : int { return min( 10485760, (int) wp_max_upload_size() ); }

/** WordPress upload policy plus explicitly configured JMAP extension/MIME pairs. */
function extra_upload_mimes() : array {
	$option = get_option( 'ax_jmap_blob_extra_mimes', array() );
	if ( ! is_array( $option ) ) { return array(); }
	return array_filter( $option, static fn( $mime, $extension ): bool =>
		is_string( $extension ) && 1 === preg_match( '/\A[a-z0-9]{1,16}\z/D', $extension )
		&& is_string( $mime ) && 1 === preg_match( '~\A[a-z0-9!#$&^_.+-]+/[a-z0-9!#$&^_.+-]+\z~D', $mime ),
		ARRAY_FILTER_USE_BOTH );
}

function allowed_upload_mimes( int $user_id ) : array {
	return get_allowed_mime_types( $user_id ) + extra_upload_mimes();
}

/** Core checks its own MIME list again even when given an explicit list. */
function with_upload_mimes( callable $check ) {
	$extra = extra_upload_mimes();
	if ( ! $extra ) { return $check(); }
	$extend = static fn( array $mimes ): array => $mimes + $extra;
	add_filter( 'upload_mimes', $extend, PHP_INT_MAX );
	try { return $check(); }
	finally { remove_filter( 'upload_mimes', $extend, PHP_INT_MAX ); }
}

function upload_extension( string $type, int $user_id ) : ?string {
	$base_type = strtolower( trim( explode( ';', $type, 2 )[0] ) );
	foreach ( allowed_upload_mimes( $user_id ) as $extensions => $mime ) {
		if ( $mime === $base_type ) {
			$extension = explode( '|', $extensions, 2 )[0];
			if ( preg_match( '/\A[a-z0-9]+\z/iD', $extension ) ) { return $extension; }
		}
	}
	return null;
}

/** Filename-free input trusts the detector, not the client's media type hint. */
function detect_allowed_blob_mime( string $bytes, int $user_id ) : ?string {
	if ( ! class_exists( '\finfo' ) ) { return null; }
	$mime = ( new \finfo( FILEINFO_MIME_TYPE ) )->buffer( $bytes );
	if ( 'application/octet-stream' === $mime && ! in_array( $mime, extra_upload_mimes(), true ) ) { return null; }
	return is_string( $mime ) && in_array( $mime, allowed_upload_mimes( $user_id ), true ) ? $mime : null;
}

function max_size() : int { return \Axismundi\Jmap\server()->core_properties()->maxSizeUpload; }
add_filter( 'axismundi_jmap_core_configuration', static function ( $config ) {
	$config->maxSizeUpload = min( $config->maxSizeUpload ?? default_max_size(), default_max_size() );
	$config->maxConcurrentUpload = min( $config->maxConcurrentUpload ?? 1, 1 );
	// Merge defaults because CoreConfiguration otherwise treats this as a complete configuration.
	return (object) array_merge( (array) ( new \Axismundi\Jmap\CoreConfiguration() )->properties(), (array) $config );
}, PHP_INT_MAX );

function lock( string $key ) : bool {
	global $wpdb;
	return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', 'axblob:' . substr( hash( 'sha256', $wpdb->prefix . $key ), 0, 48 ) ) );
}
function unlock( string $key ) : void {
	global $wpdb;
	$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'axblob:' . substr( hash( 'sha256', $wpdb->prefix . $key ), 0, 48 ) ) );
}

/** Both admin multipart and raw HTTP upload call this service with a local temporary file. */
function store( string $account, array $file, bool $http_upload = false ) {
	$owner = actor( $account, true );
	if ( ! is_wp_error( $owner ) && \Axismundi\Jmap\entitlement_ready()
		&& ! \Axismundi\Jmap\user_account_allows( get_current_user_id(), $owner, 'jmapBlobUpload', \Axismundi\Jmap\runtime_registry() ) ) {
		return failure( 'The Account does not allow uploads.', 403 );
	}
	if ( is_wp_error( $owner ) ) { return $owner; }
	if ( max_size() < 1 || \Axismundi\Jmap\server()->core_properties()->maxConcurrentUpload < 1 ) { return failure( 'Uploads are disabled by Core configuration.' ); }
	if ( ! is_string( $file['name'] ?? null ) || ! is_string( $file['type'] ?? null ) ) { return failure( 'Invalid upload metadata.', 400 ); }
	$size = is_string( $file['tmp_name'] ?? null ) && is_file( $file['tmp_name'] ) ? filesize( $file['tmp_name'] ) : false;
	if ( false === $size || $size > max_size() || UPLOAD_ERR_OK !== ( $file['error'] ?? UPLOAD_ERR_OK ) ) { return failure( 'Upload is too large or incomplete.', 413 ); }
	$place = ready();
	if ( is_wp_error( $place ) ) { return $place; }
	$key = 'upload:' . get_current_user_id();
	if ( ! lock( $key ) ) { return failure( 'Another upload is in progress.', 429 ); }
	$staged = null;
	try {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$original_hash = hash_file( 'sha256', $file['tmp_name'] );
		$mimes = allowed_upload_mimes( get_current_user_id() );
		$checked = with_upload_mimes( static fn() => wp_check_filetype_and_ext( $file['tmp_name'], $file['name'], $mimes ) );
		// Administrators with unfiltered_upload must not bypass the blob store's Core file policy.
		if ( ! $checked['ext'] || ! $checked['type'] ) { return failure( 'Core upload validation rejected this file.', 415 ); }
		// Always validate and stage the complete upload before checking for a dedup hit.
		$temporary_id = 'stage-' . wp_generate_uuid4();
		if ( 's3' === $place['backend'] ) {
			// Never stage under uploads or any other public tree: on hosts that pick S3 those are
			// statically served. The private temporary directory only has to outlive this request.
			$stage_root = private_temp_dir();
			if ( is_wp_error( $stage_root ) ) { return $stage_root; }
			if ( ! ensure_directory( $stage_root, 'staging' ) ) { return failure( 'Temporary staging is unavailable.' ); }
			$directory = $stage_root . '/staging';
		} else {
			$stage_root = $place['root'];
			$directory = $place['root'] . '/staging';
			if ( ! ensure_directory( $place['root'], 'staging' ) ) { return failure( 'Blob directory is unavailable.' ); }
		}
		$filter = static fn( $dirs ) => array_merge( $dirs, array( 'path' => $directory, 'basedir' => $stage_root, 'subdir' => '', 'url' => '', 'baseurl' => '', 'error' => false ) );
		add_filter( 'upload_dir', $filter, 999 );
		try {
			$overrides = array( 'test_form' => false, 'test_size' => false, 'mimes' => $mimes, 'unique_filename_callback' => static fn( $dir, $name, $ext ) => $temporary_id . $ext );
			$accepted = with_upload_mimes( static fn() => $http_upload ? wp_handle_upload( $file, $overrides ) : wp_handle_sideload( $file, $overrides ) );
		} finally { remove_filter( 'upload_dir', $filter, 999 ); }
		if ( ! is_array( $accepted ) || isset( $accepted['error'] ) ) { return failure( 'Core upload validation rejected this file.', 415 ); }
		$staged = $accepted['file'];
		$digest = hash_file( 'sha256', $staged );
		if ( ! is_string( $original_hash ) || ! is_string( $digest ) || ! hash_equals( $original_hash, $digest ) || filesize( $staged ) !== $size ) { return failure( 'Upload processing changed the blob bytes.', 500 ); }
		$type = (string) ( $file['type'] ?? $accepted['type'] );
		if ( strlen( $type ) > 255 || preg_match( '/[\x00-\x1f\x7f]/', $type ) || ! preg_match( '~\A[a-zA-Z0-9!#$&^_.+-]+/[a-zA-Z0-9!#$&^_.+-]+(?:;[^\r\n]*)?\z~D', $type ) ) { return failure( 'Invalid media type.', 400 ); }
		return store_staged( $account, $owner->get_identity_id(), get_current_user_id(), $place, $staged, $size, $type, $digest );
	} finally {
		if ( $staged && is_file( $staged ) ) { wp_delete_file( $staged ); }
		unlock( $key );
	}
}

/** Shared commit path; caller must authorize, stage, validate, and hold its upload lock. */
function store_staged( string $account, int $owner, int $user, array $place, string $staged, int $size, string $type, string $digest ) {
	return with_account_quota_lock(
		$owner,
		static fn() => store_staged_locked( $account, $owner, $user, $place, $staged, $size, $type, $digest )
	);
}

function store_staged_locked( string $account, int $owner, int $user, array $place, string $staged, int $size, string $type, string $digest ) {
	global $wpdb;
	$id = new_blob_id( $digest );
	if ( ! lock( $id ) ) { return failure( 'Blob is busy.', 409 ); }
	try {
		$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE blob_id=%s', table(), $id ), ARRAY_A );
		if ( $wpdb->last_error ) { return failure( 'Blob metadata is unavailable.' ); }
		if ( $existing && ! empty( $existing['pending'] ) ) {
			// Pending content is not a dedup hit. Remove it before re-allocating.
			$cleaned = collect_content( $existing );
			if ( is_wp_error( $cleaned ) ) { return $cleaned; }
			if ( $wpdb->get_var( $wpdb->prepare( 'SELECT blob_id FROM %i WHERE blob_id=%s', table(), $id ) ) || $wpdb->last_error ) {
				return failure( 'Pending blob still has bindings.' );
			}
			$existing = null;
		}
		if ( $existing ) {
			if ( (int) $existing['size'] !== $size || ! hash_equals( $digest, (string) $existing['content_hash'] ) ) { return failure( 'Stored blob integrity check failed.' ); }
			if ( 's3' === ( $existing['storage_backend'] ?? 'fs' ) ) {
				// A full re-hash would download the object; its presence and length must still hold.
				$config = remote_config( $existing );
				if ( is_wp_error( $config ) || S3\head_size( $config, $existing['storage_path'] ) !== $size ) { return failure( 'Stored blob integrity check failed.' ); }
			} else {
				$existing_path = path( $existing );
				if ( is_wp_error( $existing_path ) || ! hash_equals( $digest, (string) hash_file( 'sha256', $existing_path ) ) ) { return failure( 'Stored blob integrity check failed.' ); }
			}
		} else {
			$remote = 's3' === $place['backend'];
			$relative = blob_shard( $id ) . '/' . $id;
			$path = $remote ? S3\object_key( $place['s3'], $relative ) : $relative;
			if ( ! valid_storage_path( $path ) || ( ! $remote && ! ensure_directory( $place['root'], dirname( $path ) ) ) ) {
				return failure( 'Blob directory is unavailable.' );
			}
			$target = $place['root'] . '/' . $path;
			if ( ! $remote && ( file_exists( $target ) || is_link( $target ) ) ) { return failure( 'Immutable blob could not be stored.' ); }
			if ( $remote && ! store_lock() ) { return failure( 'Storage settings are being changed; try again.' ); }
			try {
				if ( $remote && S3\fresh_store_id() !== $place['root'] ) { return failure( 'Storage settings changed during upload.' ); }
				$ok = $wpdb->insert( table(), array( 'blob_id' => $id, 'content_hash' => $digest, 'size' => $size,
					'content_type' => 'application/octet-stream', 'storage_backend' => $place['backend'], 'storage_root' => $place['root'],
					'storage_path' => $path, 'pending' => 1, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
				if ( false === $ok ) { return failure( 'Blob metadata could not be stored.' ); }
			} finally { if ( $remote ) { store_unlock(); } }
			if ( ! ( $remote ? S3\put_file( $place['s3'], $path, $staged, $digest ) : rename( $staged, $target ) ) ) {
				return failure( 'Immutable blob could not be stored.' );
			}
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) { return failure( 'Could not start blob confirmation.' ); }
		$committed = false;
		try {
			$ok = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (blob_id,account_identity_id,uploader_user_id,size,content_type,created_at,expires_at) VALUES (%s,%d,%d,%d,%s,%s,%s) ON DUPLICATE KEY UPDATE expires_at=VALUES(expires_at),content_type=VALUES(content_type)', uploads_table(), $id, $owner, $user, $size, $type, gmdate( 'Y-m-d H:i:s' ), gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) );
			if ( false === $ok || ( ! $existing && 1 !== $wpdb->update( table(), array( 'pending' => 0 ), array( 'blob_id' => $id, 'pending' => 1 ) ) ) ) {
				return failure( 'Upload ownership could not be stored.' );
			}
			$committed = false !== $wpdb->query( 'COMMIT' );
			if ( ! $committed ) { return failure( 'Blob confirmation failed.' ); }
		} finally { if ( ! $committed ) { $wpdb->query( 'ROLLBACK' ); } }
		return array( 'accountId' => $account, 'blobId' => $id, 'type' => $type, 'size' => $size );
	} finally { unlock( $id ); }
}

function row( string $account, string $id ) {
	$owner = \Axismundi\Jmap\account_actor( $account );
	if ( ! $owner || ! valid_blob_id( $id ) ) { return failure( 'Blob not found.', 404 ); }
	// A user without access to the Account itself (a share recipient) can reach only referenced content,
	// and only where the referencing backend grants it below; their own pending uploads need direct access.
	$direct = ! is_wp_error( actor( $account ) );
	global $wpdb;
	$row = $direct ? $wpdb->get_row( $wpdb->prepare( 'SELECT b.*,u.account_identity_id AS access_account_id,u.uploader_user_id,u.expires_at,u.content_type FROM %i b INNER JOIN %i u ON u.blob_id=b.blob_id WHERE b.blob_id=%s AND u.account_identity_id=%d AND u.uploader_user_id=%d', table(), uploads_table(), $id, $owner->get_identity_id(), get_current_user_id() ), ARRAY_A ) : null;
	// Referenced content may be readable without a personal upload, but never without an Account binding.
	if ( ! $row && ! $wpdb->last_error ) {
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT b.*,r.account_identity_id AS access_account_id FROM %i b INNER JOIN %i r ON r.blob_id=b.blob_id WHERE b.blob_id=%s AND r.account_identity_id=%d LIMIT 1', table(), refs_table(), $id, $owner->get_identity_id() ), ARRAY_A );
	}
	if ( ! $row || ! empty( $row['pending'] ) || $wpdb->last_error ) { return failure( 'Blob not found.', 404 ); }
	$refs = $wpdb->get_results( $wpdb->prepare( 'SELECT owner_kind,owner_ref FROM %i WHERE blob_id=%s AND account_identity_id=%d', refs_table(), $id, $owner->get_identity_id() ), ARRAY_A );
	if ( $wpdb->last_error ) { return failure( 'Reference storage is unavailable.' ); }
	if ( ! $refs ) {
		if ( (int) ( $row['uploader_user_id'] ?? 0 ) !== get_current_user_id() || ( $row['expires_at'] ?? '' ) <= gmdate( 'Y-m-d H:i:s' ) ) { return failure( 'Blob not found.', 404 ); }
	} else {
		// A referencing backend must explicitly grant object read access. Account membership is insufficient.
		$allowed = false;
		// The backend gets the requested blob id too: it must check that its object still holds this content.
		foreach ( $refs as $ref ) { $allowed = $allowed || true === apply_filters( 'axismundi_jmap_blob_reference_readable', false, $ref + array( 'blob_id' => $id ), $account, get_current_user_id() ); }
		if ( ! $allowed ) { return failure( 'Blob not found.', 404 ); }
	}
	return $row;
}

/**
 * Configuration for a row written to S3-compatible storage. The current constants must name the
 * same endpoint and bucket the row recorded; otherwise the bytes are unavailable rather than
 * looked up in a different bucket.
 */
/** Serialises recording an S3 row against changing which store the settings name. Short: no network inside. */
function store_lock() : bool {
	global $wpdb;
	return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', 'axblob:' . substr( hash( 'sha256', $wpdb->prefix . 's3-store' ), 0, 48 ) ) );
}

function store_unlock() : void {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'axblob:' . substr( hash( 'sha256', $wpdb->prefix . 's3-store' ), 0, 48 ) ) );
}

/**
 * S3 stores that hold rows but are not $store_id, with their row counts. Judged from what the rows
 * record, not from the saved credentials, so it still protects them when the secret cannot be read.
 */
function s3_stores_except( string $store_id ) {
	global $wpdb;
	$found = array();
	$wpdb->last_error = '';
	$stores = $wpdb->get_results( $wpdb->prepare( 'SELECT storage_root, COUNT(*) AS n FROM %i WHERE storage_backend = %s AND storage_root <> %s GROUP BY storage_root', table(), 's3', $store_id ), ARRAY_A );
	// An unanswered question is not "no rows": callers allow a bucket change only on a real empty answer.
	if ( ! is_array( $stores ) || '' !== $wpdb->last_error ) { return failure( 'Stored blobs could not be checked; the storage settings were not changed.' ); }
	foreach ( $stores as $store ) {
		$found[ $store['storage_root'] ] = (int) $store['n'];
	}
	return $found;
}

function remote_config( array $row ) {
	$config = S3\config();
	if ( 's3' !== ( $row['storage_backend'] ?? '' ) || null === $config || ! hash_equals( S3\store_id( $config ), (string) ( $row['storage_root'] ?? '' ) )
		|| ! valid_storage_path( $row['storage_path'] ?? null ) || basename( (string) $row['storage_path'] ) !== ( $row['blob_id'] ?? null ) ) {
		return failure( 'Blob bytes are unavailable.', 404 );
	}
	return $config;
}

/**
 * A local file holding the row's verified bytes. For S3 rows it is a temporary copy the caller
 * must delete ('temporary' => true). Size and digest are checked for both backends before any
 * byte is served.
 */
function materialize( array $row ) {
	if ( 's3' === ( $row['storage_backend'] ?? 'fs' ) ) {
		$config = remote_config( $row );
		if ( is_wp_error( $config ) ) { return $config; }
		$file = private_temp_file( 'jmap-blob' );
		if ( is_wp_error( $file ) ) { return $file; }
		$temporary = true;
		if ( ! S3\get_to_file( $config, $row['storage_path'], $file ) ) { wp_delete_file( $file ); return failure( 'Blob bytes are unavailable.', 404 ); }
	} else {
		$file = path( $row );
		if ( is_wp_error( $file ) ) { return $file; }
		$temporary = false;
	}
	clearstatcache( true, $file );
	$digest = hash_file( 'sha256', $file );
	if ( (int) filesize( $file ) !== (int) $row['size'] || ! is_string( $digest ) || ! hash_equals( (string) $row['content_hash'], $digest ) ) {
		if ( $temporary ) { wp_delete_file( $file ); }
		return failure( 'Blob integrity check failed.', 500 );
	}
	return array( 'file' => $file, 'temporary' => $temporary );
}

/** Authorized byte range for Blob methods. The full length is separate from the returned bytes. */
function read_range( string $account, string $id, int $offset = 0, ?int $length = null, bool $strict = false ) {
	$entry = row( $account, $id );
	if ( is_wp_error( $entry ) ) { return $entry; }
	if ( $offset < 0 || ( null !== $length && $length < 0 ) ) { return failure( 'Invalid blob range.', 400 ); }
	$size = (int) $entry['size'];
	$remaining = max( 0, $size - $offset );
	$truncated = $offset > $size || ( null !== $length && $length > $remaining );
	if ( $strict && $truncated ) { return failure( 'Blob range exceeds the source.', 400 ); }
	$count = min( $length ?? $remaining, $remaining );
	$bytes = '';
	if ( $count && 's3' === ( $entry['storage_backend'] ?? 'fs' ) && $count < $size ) {
		$config = remote_config( $entry );
		if ( is_wp_error( $config ) ) { return $config; }
		$bytes = S3\get_range( $config, $entry['storage_path'], $offset, $count, $size );
	} elseif ( $count ) {
		$source = materialize( $entry );
		if ( is_wp_error( $source ) ) { return $source; }
		try { $bytes = file_get_contents( $source['file'], false, null, $offset, $count ); }
		finally { if ( $source['temporary'] ) { wp_delete_file( $source['file'] ); } }
	}
	if ( ! is_string( $bytes ) || strlen( $bytes ) !== $count ) { return failure( 'Blob range is unavailable.', 500 ); }
	return array( 'bytes' => $bytes, 'size' => $size, 'truncated' => $truncated );
}

/** Filesystem rows only. */
function path( array $row, bool $allow_missing = false ) {
	if ( 'fs' !== ( $row['storage_backend'] ?? 'fs' ) ) { return failure( 'Blob bytes are unavailable.', 404 ); }
	$relative = $row['storage_path'] ?? null;
	$root = $row['storage_root'] ?? null;
	if ( ! valid_storage_path( $relative ) || basename( $relative ) !== ( $row['blob_id'] ?? null ) || ! is_string( $root ) || ! path_is_absolute( $root ) || str_contains( $root, '://' ) ) { return failure( 'Blob bytes are unavailable.', 404 ); }
	$resolved_root = realpath( $root );
	if ( ! $resolved_root ) { return failure( 'Blob bytes are unavailable.', 404 ); }
	$file = $root;
	// Reject symlinks in every relative component, not only the final file.
	foreach ( explode( '/', $relative ) as $part ) {
		$file .= '/' . $part;
		if ( is_link( $file ) ) { return failure( 'Blob bytes are unavailable.', 404 ); }
	}
	$resolved = realpath( $file );
	if ( $allow_missing && ! file_exists( $file ) && within( $file, $resolved_root ) ) { return $file; }
	if ( ! $resolved || ! within( $resolved, $resolved_root ) || ! is_file( $resolved ) || ! is_readable( $resolved ) ) { return failure( 'Blob bytes are unavailable.', 404 ); }
	return $resolved;
}

/** Trusted object repositories call this while committing/removing their own reference. */
function reference( string $account, string $id, string $kind, string $ref, bool $add = true ) {
	$owner = actor( $account, true );
	if ( is_wp_error( $owner ) || ! valid_blob_id( $id ) || ! preg_match( '/\A[A-Za-z][A-Za-z0-9_-]{0,63}\z/D', $kind ) || '' === $ref || strlen( $ref ) > 191 || preg_match( '/[^\x20-\x7e]/', $ref ) ) { return failure( 'Invalid blob reference.', 400 ); }
	if ( ! lock( $id ) ) { return failure( 'Blob is busy.', 409 ); }
	try {
		global $wpdb;
		if ( $add && is_wp_error( row( $account, $id ) ) ) { return failure( 'Blob is not readable.', 404 ); }
		if ( $add ) { $ok = $wpdb->replace( refs_table(), array( 'blob_id' => $id, 'account_identity_id' => $owner->get_identity_id(), 'owner_kind' => $kind, 'owner_ref' => $ref ) ); }
		else {
			$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT blob_id FROM %i WHERE blob_id=%s AND account_identity_id=%d AND owner_kind=%s AND owner_ref=%s', refs_table(), $id, $owner->get_identity_id(), $kind, $ref ) );
			if ( ! $exists ) { return failure( 'Blob not found.', 404 ); }
			// Renew first: a failed renewal must not turn a pinned blob into immediately expired bytes.
			if ( false === $wpdb->update( uploads_table(), array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ), array( 'blob_id' => $id, 'account_identity_id' => $owner->get_identity_id() ) ) ) { return failure( 'Reference grace period could not be renewed.' ); }
			$ok = $wpdb->delete( refs_table(), array( 'blob_id' => $id, 'account_identity_id' => $owner->get_identity_id(), 'owner_kind' => $kind, 'owner_ref' => $ref ) );
		}
		return false !== $ok ? true : failure( 'Reference could not be stored.' );
	} finally { unlock( $id ); }
}

function remove( string $account, string $id ) {
	$entry = row( $account, $id );
	if ( is_wp_error( $entry ) ) { return $entry; }
	if ( is_wp_error( actor( $account, true ) ) ) { return failure( 'Deletion is not permitted.', 403 ); }
	if ( ! lock( $id ) ) { return failure( 'Blob is busy.', 409 ); }
	try {
		global $wpdb;
		$entry = row( $account, $id );
		if ( is_wp_error( $entry ) ) { return $entry; }
		$refs = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE blob_id=%s AND account_identity_id=%d', refs_table(), $id, $entry['access_account_id'] ) );
		if ( $wpdb->last_error || null === $refs ) { return failure( 'Reference storage is unavailable.' ); }
		if ( (int) $refs ) { return failure( 'Referenced blobs cannot be deleted here.', 409, array( 'referenced' => true ) ); }
		if ( (int) ( $entry['uploader_user_id'] ?? 0 ) !== get_current_user_id() ) { return failure( 'Deletion is not permitted.', 403 ); }
		if ( false === $wpdb->delete( uploads_table(), array( 'blob_id' => $id, 'account_identity_id' => $entry['access_account_id'], 'uploader_user_id' => get_current_user_id() ) ) ) { return failure( 'Upload could not be removed.' ); }
		return collect_content( $entry );
	} finally { unlock( $id ); }
}

/** Caller holds the content lock; other uploaders and all Accounts retain their bytes. */
function collect_content( array $entry ) {
	global $wpdb;
	$id = $entry['blob_id'];
	foreach ( array( refs_table(), uploads_table() ) as $table ) {
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE blob_id=%s', $table, $id ) );
		if ( $wpdb->last_error || null === $count ) { return failure( 'Blob bindings could not be checked.' ); }
		if ( (int) $count ) { return true; }
	}
	if ( 's3' === ( $entry['storage_backend'] ?? 'fs' ) ) {
		$config = remote_config( $entry );
		// Keep the row while its bucket is unreachable or unconfigured, so the object can still be found.
		if ( is_wp_error( $config ) ) { return $config; }
		if ( ! S3\delete( $config, $entry['storage_path'] ) ) { return failure( 'Blob object could not be removed.' ); }
		return false !== $wpdb->delete( table(), array( 'blob_id' => $id ) ) ? true : failure( 'Blob row could not be removed.' );
	}
	$file = path( $entry, ! empty( $entry['pending'] ) );
	if ( ! is_wp_error( $file ) ) {
		wp_delete_file( $file );
		clearstatcache( true, $file );
		if ( is_file( $file ) ) { return failure( 'Blob file could not be removed.' ); }
	} else {
		// Do not erase evidence of a broken path or unreadable existing file.
		return $file;
	}
	return false !== $wpdb->delete( table(), array( 'blob_id' => $id ) ) ? true : failure( 'Blob row could not be removed.' );
}

function delete_unreferenced( array $entry, bool $expired_only = false ) {
	$id = $entry['blob_id'];
	if ( ! lock( $id ) ) { return failure( 'Blob is busy.', 409 ); }
	try {
		global $wpdb;
		$entry = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE blob_id=%s', table(), $id ), ARRAY_A );
		if ( $wpdb->last_error ) { return failure( 'Blob metadata is unavailable.' ); }
		if ( ! $entry ) { return true; }
		if ( $expired_only ) {
			$ok = $wpdb->query( $wpdb->prepare( 'DELETE u FROM %i u WHERE u.blob_id=%s AND u.expires_at<UTC_TIMESTAMP() AND NOT EXISTS (SELECT 1 FROM %i r WHERE r.blob_id=u.blob_id AND r.account_identity_id=u.account_identity_id)', uploads_table(), $id, refs_table() ) );
			if ( false === $ok ) { return failure( 'Expired uploads could not be removed.' ); }
			if ( strtotime( $entry['created_at'] . ' UTC' ) >= time() - DAY_IN_SECONDS && ! $ok ) { return true; }
		}
		return collect_content( $entry );
	} finally { unlock( $id ); }
}

function expire() : void {
	if ( SCHEMA_VERSION !== get_option( 'ax_jmap_blob_version' ) ) { return; }
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT b.* FROM %i b WHERE EXISTS (SELECT 1 FROM %i u WHERE u.blob_id=b.blob_id AND u.expires_at<UTC_TIMESTAMP() AND NOT EXISTS (SELECT 1 FROM %i r WHERE r.blob_id=u.blob_id AND r.account_identity_id=u.account_identity_id)) OR (b.created_at<UTC_TIMESTAMP()-INTERVAL 1 DAY AND NOT EXISTS (SELECT 1 FROM %i u WHERE u.blob_id=b.blob_id) AND NOT EXISTS (SELECT 1 FROM %i r WHERE r.blob_id=b.blob_id)) LIMIT 100', table(), uploads_table(), refs_table(), uploads_table(), refs_table() ), ARRAY_A );
	foreach ( $rows ?: array() as $entry ) { delete_unreferenced( $entry, true ); }
}

/** Authorized Account usage uses the same bytes as quota enforcement. */
function usage( string $account ) {
	$owner = actor( $account );
	return is_wp_error( $owner ) ? $owner : account_quota_bytes( $owner->get_identity_id() );
}

/**
 * Internal Account usage for quota enforcement. Callers authorize the Account
 * or destination object separately; this must not open an Account read path.
 */
function account_quota_bytes( int $actor_id ) : int|\WP_Error {
	if ( $actor_id <= 0 || SCHEMA_VERSION !== get_option( 'ax_jmap_blob_version' ) ) {
		return failure( 'Quota usage is unavailable.' );
	}
	global $wpdb;
	$bytes = $wpdb->get_var( $wpdb->prepare(
		'SELECT COALESCE(SUM(b.size),0) FROM %i b INNER JOIN (
			SELECT blob_id FROM %i WHERE account_identity_id=%d AND expires_at>=UTC_TIMESTAMP()
			UNION
			SELECT blob_id FROM %i WHERE account_identity_id=%d
		) billed ON billed.blob_id=b.blob_id WHERE b.pending=0',
		table(), uploads_table(), $actor_id, refs_table(), $actor_id
	) );
	$value = filter_var( $bytes, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
	return $wpdb->last_error || null === $bytes || false === $value
		? failure( 'Quota usage is unavailable.' ) : $value;
}

/** Keep the quota decision and destination binding commit in one critical section. */
function with_account_quota_lock( int $actor_id, callable $work ) {
	if ( $actor_id <= 0 ) { return failure( 'Quota usage is unavailable.' ); }
	$key = 'quota-account:' . $actor_id;
	if ( ! lock( $key ) ) { return failure( 'Account storage is busy.', 429 ); }
	try { return $work(); }
	finally { unlock( $key ); }
}

/** Caller holds the Account quota lock and computes the incremental logical bytes. */
function account_quota_allows( int $actor_id, int $limit, int $increase ) : bool|\WP_Error {
	if ( $limit < 0 || $increase < 0 ) { return failure( 'Invalid quota calculation.' ); }
	$used = account_quota_bytes( $actor_id );
	return is_wp_error( $used ) ? $used : $used <= $limit - $increase;
}

add_action( 'axismundi_jmap_blob_expire', __NAMESPACE__ . '\\expire' );
add_action( 'init', static function () : void {
	if ( ! wp_next_scheduled( 'axismundi_jmap_blob_expire' ) ) { wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'axismundi_jmap_blob_expire' ); }
} );
