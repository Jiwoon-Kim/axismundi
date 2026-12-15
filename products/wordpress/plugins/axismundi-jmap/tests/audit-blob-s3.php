<?php
/**
 * S3-compatible blob backend against a real bucket (Cloudflare R2, Amazon S3 or MinIO).
 *
 * Needs S3 settings (Settings > Media, JMAP blob storage) or the AXISMUNDI_JMAP_S3_* constants; refuses to run without them rather than passing.
 * Writes only under the configured key prefix and removes every object it creates.
 *
 *   docker exec --user 33:33 -e AX_JMAP_HTTP_ORIGIN=http://wordpress <cli> wp eval-file \
 *     wp-content/plugins/axismundi-jmap/tests/audit-blob-s3.php
 */
defined( 'ABSPATH' ) || exit( 1 );
use Axismundi\Jmap\Blobs;
use Axismundi\Jmap\Blobs\S3;
require_once ABSPATH . 'wp-admin/includes/user.php';
$checks = 0;
$assert = static function ( $ok, string $label ) use ( &$checks ) : void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	++$checks; echo "PASS $label\n";
};
$config = S3\config();
if ( null === $config ) { throw new RuntimeException( 'S3-compatible storage is not configured (Settings > Media or AXISMUNDI_JMAP_S3_* constants); nothing was tested.' ); }
$origin = rtrim( getenv( 'AX_JMAP_HTTP_ORIGIN' ) ?: home_url(), '/' );
$home = wp_parse_url( home_url() );
$host = $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
$http = static function ( string $method, string $path, array $headers = array(), string $body = '' ) use ( $origin, $host ) {
	return wp_remote_request( $origin . $path, array( 'method' => $method, 'timeout' => 60, 'redirection' => 0, 'headers' => array_merge( array( 'Host' => $host ), $headers ), 'body' => $body ) );
};
$route_probe = static function ( $request ) use ( $origin, $host ) {
	$request['url'] = $origin . wp_parse_url( $request['url'], PHP_URL_PATH );
	$request['args']['headers']['Host'] = $host;
	return $request;
};
$initial = get_current_user_id(); $user = 0; $admin = 0; $actor = null; $ids = array(); $temps = array();
$saved = array( 'ax_jmap_blob_backend' => get_option( 'ax_jmap_blob_backend', null ), 'ax_jmap_blob_root' => get_option( 'ax_jmap_blob_root', null ), 'ax_jmap_blob_verified' => get_option( 'ax_jmap_blob_verified', null ), S3\OPTION => get_option( S3\OPTION, null ) );
$temp = static function ( string $bytes ) use ( &$temps ) : string { $file = wp_tempnam( 'blob-s3-audit' ); file_put_contents( $file, $bytes ); $temps[] = $file; return $file; };
try {
	add_filter( 'axismundi_jmap_blob_probe_request', $route_probe );
	update_option( 'ax_jmap_blob_backend', 's3', false );
	delete_option( 'ax_jmap_blob_verified' );
	$place = Blobs\location();
	$assert( is_array( $place ) && 's3' === $place['backend'] && Blobs\S3\store_id( $config ) === $place['root'] && ! str_contains( $place['root'], $config['key_id'] ), 'Location names the bucket, never the credentials' );

	// Known-positive: a bucket that answers an unsigned GET with the bytes must fail verification.
	$last_put = null;
	$public_bucket = static function ( $pre, $args, $url ) use ( &$last_put, $config ) {
		if ( ! str_starts_with( $url, $config['endpoint'] . '/' ) ) { return $pre; }
		$signed = isset( $args['headers']['Authorization'] );
		if ( $signed && 'PUT' === $args['method'] ) { $last_put = $args['body']; return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ) ); }
		if ( $signed && 'GET' === $args['method'] && ! empty( $args['filename'] ) ) { file_put_contents( $args['filename'], (string) $last_put ); return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 200, 'message' => 'OK' ) ); }
		if ( ! $signed ) { return array( 'headers' => array(), 'body' => (string) $last_put, 'response' => array( 'code' => 200, 'message' => 'OK' ) ); }
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 204, 'message' => 'No Content' ) );
	};
	add_filter( 'pre_http_request', $public_bucket, 10, 3 );
	$assert( is_wp_error( Blobs\verify_storage() ) && ! get_option( 'ax_jmap_blob_verified' ), 'A bucket serving unsigned reads fails verification' );
	remove_filter( 'pre_http_request', $public_bucket, 10 );

	$verified = Blobs\verify_storage();
	if ( is_wp_error( $verified ) ) { echo 'VERIFY ERROR: ' . $verified->get_error_message() . "\n"; }
	$assert( is_array( $verified ) && 's3-api-unsigned-denied' === $verified['mode'], 'Real bucket: signed write and read succeed, unsigned S3 API read is refused (' . implode( ',', $verified['http'] ?? array() ) . ')' );
	$assert( null === S3\head_size( $config, S3\object_key( $config, 'probe/' ) ), 'Probe leaves no object behind at its prefix root' );

	$user = wp_insert_user( array( 'user_login' => 'blobs3' . bin2hex( random_bytes( 5 ) ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	$assert( is_int( $user ), 'Temporary user created' );
	wp_set_current_user( $user );
	$actor = axismundi_actors_create_local( array( 'actor_type' => 'Person', 'personal_owner_user_id' => $user, 'initial_owner_user_id' => $user, 'display_name' => 'Blob S3 fixture' ) );
	$assert( $actor instanceof Axismundi_Actor, 'Person Account fixture created' );
	$account = \Axismundi\Jmap\account_id_for_actor( (int) $actor->get_identity_id() );

	$bytes = "JMAP S3 fixture\n" . bin2hex( random_bytes( 32 ) );
	$staging_before = glob( wp_upload_dir()['basedir'] . '/axismundi-jmap/blobs/staging/*' ) ?: array();
	$entry = Blobs\store( $account, array( 'name' => 'original.txt', 'type' => 'text/plain', 'tmp_name' => $temp( $bytes ), 'size' => strlen( $bytes ), 'error' => UPLOAD_ERR_OK ) );
	if ( is_wp_error( $entry ) ) { echo 'UPLOAD ERROR: ' . $entry->get_error_message() . "\n"; }
	$assert( is_array( $entry ) && 'b' . hash( 'sha256', $bytes ) === $entry['blobId'], 'Upload to S3 keeps the content-addressed blobId' );
	$id = $entry['blobId']; $ids[] = $id;
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE blob_id=%s', Blobs\table(), $id ), ARRAY_A );
	$key = S3\object_key( $config, Blobs\blob_shard( $id ) . '/' . $id );
	$assert( 's3' === $row['storage_backend'] && $place['root'] === $row['storage_root'] && $key === $row['storage_path'], 'Row records backend, bucket identity and object key' );
	// The default prefix names what the bucket holds (blob bytes); it is not a capability name.
	if ( 'settings' === S3\source() && '' === trim( (string) ( get_option( S3\OPTION, array() )['prefix'] ?? '' ) ) ) { $assert( str_starts_with( $row['storage_path'], 'axismundi-jmap-blob/' ), 'An unset prefix stores objects under axismundi-jmap-blob/' ); }
	$assert( strlen( $bytes ) === S3\head_size( $config, $key ), 'Object exists with the uploaded length' );
	// The upload lock must be free once store() returns, or the same user's next upload gets 429.
	$assert( null === $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', 'axblob:' . substr( hash( 'sha256', $wpdb->prefix . 'upload:' . $user ), 0, 48 ) ) ), 'The upload lock is released after an S3 upload' );
	$assert( ! is_file( wp_upload_dir()['basedir'] . '/axismundi-jmap/blobs/' . Blobs\blob_shard( $id ) . '/' . $id ), 'No copy is written under uploads' );
	$assert( ( glob( wp_upload_dir()['basedir'] . '/axismundi-jmap/blobs/staging/*' ) ?: array() ) === $staging_before, 'Staging never touches uploads' );
	$unsigned = S3\anonymous_status( $config, $key, $bytes );
	$assert( is_int( $unsigned ) && in_array( $unsigned, array( 400, 401, 403, 404 ), true ), 'The stored object refuses an unsigned GET (' . ( is_int( $unsigned ) ? $unsigned : 'leak' ) . ')' );

	$again = Blobs\store( $account, array( 'name' => 'again.txt', 'type' => 'text/plain', 'tmp_name' => $temp( $bytes ), 'size' => strlen( $bytes ), 'error' => UPLOAD_ERR_OK ) );
	$assert( is_array( $again ) && $id === $again['blobId'] && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE blob_id=%s', Blobs\table(), $id ) ), 'Same bytes deduplicate to one row and one object' );

	$local = Blobs\materialize( $row );
	$assert( is_array( $local ) && $local['temporary'] && file_get_contents( $local['file'] ) === $bytes, 'Materialize fetches and verifies the bytes into a temporary file' );
	wp_delete_file( $local['file'] );

	$expires = time() + 600;
	$token = WP_Session_Tokens::get_instance( $user )->create( $expires );
	$cookie = wp_generate_auth_cookie( $user, $expires, 'logged_in', $token );
	$_COOKIE[LOGGED_IN_COOKIE] = $cookie;
	$auth = array( 'Cookie' => LOGGED_IN_COOKIE . '=' . $cookie, 'X-WP-Nonce' => wp_create_nonce( 'wp_rest' ) );
	$base = '/wp-json/' . \Axismundi\Jmap\Http\REST_NAMESPACE;
	$download = $http( 'GET', $base . '/download/' . $account . '/' . $id . '/fixture.txt?type=text%2Fplain', $auth );
	$assert( ! is_wp_error( $download ) && 200 === wp_remote_retrieve_response_code( $download ) && wp_remote_retrieve_body( $download ) === $bytes, 'Authenticated JMAP download serves the S3 bytes over real HTTP' );
	$anonymous = $http( 'GET', $base . '/download/' . $account . '/' . $id . '/fixture.txt' );
	$assert( 401 === wp_remote_retrieve_response_code( $anonymous ) && ! str_contains( wp_remote_retrieve_body( $anonymous ), $bytes ), 'Anonymous JMAP download is refused' );

	$upload = $http( 'POST', $base . '/upload/' . $account, array_merge( $auth, array( 'Content-Type' => 'text/plain' ) ), $bytes . 'http' );
	$uploaded = json_decode( wp_remote_retrieve_body( $upload ), true );
	if ( 201 !== wp_remote_retrieve_response_code( $upload ) ) { echo 'UPLOAD HTTP ' . wp_remote_retrieve_response_code( $upload ) . ': ' . wp_remote_retrieve_body( $upload ) . "\n"; }
	$assert( 201 === wp_remote_retrieve_response_code( $upload ) && ( $uploaded['blobId'] ?? '' ) === 'b' . hash( 'sha256', $bytes . 'http' ), 'Raw HTTP upload lands in S3' );
	$ids[] = $uploaded['blobId'];

	// A row is read only from the bucket it recorded.
	$moved = $row; $moved['storage_root'] = 's3://elsewhere.invalid/' . $config['bucket'];
	$assert( is_wp_error( Blobs\materialize( $moved ) ), 'A row from another bucket is unavailable, not looked up here' );
	$assert( is_wp_error( Blobs\path( $row ) ), 'Filesystem path resolution refuses an S3 row' );

	// Mixed backends: switching moves nothing; both kinds stay readable.
	update_option( 'ax_jmap_blob_backend', 'fs', false );
	update_option( 'ax_jmap_blob_root', '', false );
	delete_option( 'ax_jmap_blob_verified' );
	$fs_bytes = "JMAP filesystem fixture\n" . bin2hex( random_bytes( 32 ) );
	$fs_entry = Blobs\store( $account, array( 'name' => 'fs.txt', 'type' => 'text/plain', 'tmp_name' => $temp( $fs_bytes ), 'size' => strlen( $fs_bytes ), 'error' => UPLOAD_ERR_OK ) );
	if ( is_wp_error( $fs_entry ) ) { echo 'FS UPLOAD ERROR: ' . $fs_entry->get_error_message() . "\n"; }
	$assert( is_array( $fs_entry ), 'After switching back, new uploads go to the filesystem' );
	$ids[] = $fs_entry['blobId'];
	$fs_row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE blob_id=%s', Blobs\table(), $fs_entry['blobId'] ), ARRAY_A );
	$assert( 'fs' === $fs_row['storage_backend'], 'Filesystem row records its backend' );
	foreach ( array( array( $id, $bytes ), array( $fs_entry['blobId'], $fs_bytes ) ) as [ $blob, $expected ] ) {
		$r = $http( 'GET', $base . '/download/' . $account . '/' . $blob . '/x.txt?type=text%2Fplain', $auth );
		$assert( wp_remote_retrieve_body( $r ) === $expected, 'Mixed store download: ' . $wpdb->get_var( $wpdb->prepare( 'SELECT storage_backend FROM %i WHERE blob_id=%s', Blobs\table(), $blob ) ) );
	}

	// Plaintext copies pass through the temporary directory on upload and download; it must never be web-served.
	$private = Blobs\private_temp_dir();
	$assert( is_string( $private ) && ! Blobs\within( $private, wp_normalize_path( ABSPATH ) ) && ! Blobs\within( $private, wp_normalize_path( WP_CONTENT_DIR ) ), 'Temporary copies live outside ABSPATH and wp-content (' . ( is_string( $private ) ? $private : 'none' ) . ')' );
	$public_only = static fn() => array( WP_CONTENT_DIR, ABSPATH );
	// Verify S3 first, so the refusal below is the staging step and not the storage probe.
	update_option( 'ax_jmap_blob_backend', 's3', false ); delete_option( 'ax_jmap_blob_verified' );
	$assert( is_array( Blobs\verify_storage() ), 'S3 re-verified before the temporary directory checks' );
	add_filter( 'axismundi_jmap_blob_temp_candidates', $public_only );
	try {
		$assert( is_wp_error( Blobs\private_temp_dir() ), 'A temporary directory under the web root is refused (known positive)' );
		$public_bytes = "public temp refusal\n" . bin2hex( random_bytes( 16 ) );
		$refused = Blobs\store( $account, array( 'name' => 'p.txt', 'type' => 'text/plain', 'tmp_name' => $temp( $public_bytes ), 'size' => strlen( $public_bytes ), 'error' => UPLOAD_ERR_OK ) );
		$assert( is_wp_error( $refused ) && ! file_exists( WP_CONTENT_DIR . '/axismundi-jmap' ), 'S3 upload fails before writing when only public temporary directories exist' );
		$materialized = Blobs\materialize( $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE blob_id=%s', Blobs\table(), $id ), ARRAY_A ) );
		$assert( is_wp_error( $materialized ), 'S3 download fails before writing when only public temporary directories exist' );
	} finally {
		remove_filter( 'axismundi_jmap_blob_temp_candidates', $public_only );
		update_option( 'ax_jmap_blob_backend', 'fs', false ); delete_option( 'ax_jmap_blob_verified' );
	}

	if ( 'settings' === S3\source() ) {
		$admin = wp_insert_user( array( 'user_login' => 'blobs3admin' . bin2hex( random_bytes( 4 ) ), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		$submit = static function ( array $fields ) use ( $config ) : string {
			$_POST = array_merge( array( 'action' => 'ax_jmap_blob_admin', 'command' => 'settings', 'backend' => Blobs\backend(), 'root' => (string) get_option( 'ax_jmap_blob_root', '' ), 's3_endpoint' => $config['endpoint'], 's3_bucket' => $config['bucket'], 's3_region' => $config['region'], 's3_prefix' => $config['prefix'], 's3_access_key_id' => $config['key_id'], 's3_secret_access_key' => '' ), $fields, array( '_wpnonce' => wp_create_nonce( 'ax_jmap_blob_admin' ) ) );
			$stop = static function () { throw new DomainException( 'redirect' ); };
			add_filter( 'wp_redirect', $stop );
			try { Blobs\Admin\action(); } catch ( DomainException $e ) { unset( $e ); } finally { remove_filter( 'wp_redirect', $stop ); $_POST = array(); }
			$notice = (string) get_transient( 'ax_jmap_blob_notice_' . get_current_user_id() );
			delete_transient( 'ax_jmap_blob_notice_' . get_current_user_id() );
			return $notice;
		};
		$before = array( get_option( S3\OPTION ), Blobs\backend(), get_option( 'ax_jmap_blob_root', '' ) );
		$unchanged = static fn() => array( get_option( S3\OPTION ), Blobs\backend(), get_option( 'ax_jmap_blob_root', '' ) ) === $before;

		$notice = $submit( array( 'backend' => 'fs', 's3_bucket' => $config['bucket'] . '-elsewhere' ) );
		$assert( str_contains( $notice, 'unreadable' ) && $unchanged(), 'Moving settings off a bucket that holds blobs is refused and nothing changes' );

		$seen = array();
		$fail_probe = static function ( $pre, $args, $url ) use ( &$seen ) {
			if ( 'PUT' !== ( $args['method'] ?? '' ) || ! str_contains( $url, '/probe/' ) ) { return $pre; }
			// What every other request would see while the candidate is being probed.
			$seen[] = array( S3\raw( true )['access_key_id'], get_option( 'ax_jmap_blob_backend' ) );
			return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 403, 'message' => 'Forbidden' ), 'cookies' => array(), 'filename' => null );
		};
		add_filter( 'pre_http_request', $fail_probe, 10, 3 );
		try { $notice = $submit( array( 'backend' => 'fs', 's3_access_key_id' => 'AKIDREJECTED', 's3_secret_access_key' => 'rejected-secret' ) ); } finally { remove_filter( 'pre_http_request', $fail_probe, 10 ); }
		$assert( str_contains( $notice, 'refused a signed write' ) && $unchanged(), 'Choosing Filesystem with S3 credentials that fail their probe keeps the previous credentials' );
		$assert( array( array( $config['key_id'], $before[1] ) ) === $seen, 'While a candidate is probed, the database still holds only the previous key and backend' );

		$assert( is_array( Blobs\verify_storage() ), 'Active storage verified before the failing saves' );
		$record = get_option( 'ax_jmap_blob_verified' );
		$notice = $submit( array( 'backend' => 'fs', 'root' => '/nonexistent/axismundi-jmap-audit' ) );
		$assert( '' !== $notice && 'Completed.' !== $notice && $unchanged(), 'A Filesystem verification failure changes neither backend, root nor S3 settings' );
		$assert( get_option( 'ax_jmap_blob_verified' ) === $record, 'A failed candidate probe leaves the active verification record alone' );

		// The bucket guard must fail closed: an unanswered query is not "no blobs elsewhere".
		$break_guard = static fn( $sql ) => str_contains( $sql, 'GROUP BY storage_root' ) ? 'SELECT storage_root FROM ax_jmap_no_such_table' : $sql;
		add_filter( 'query', $break_guard );
		$suppressed = $wpdb->suppress_errors( true );
		try { $notice = $submit( array( 'backend' => 'fs', 's3_bucket' => $config['bucket'] . '-elsewhere' ) ); } finally { remove_filter( 'query', $break_guard ); $wpdb->suppress_errors( $suppressed ); }
		$assert( str_contains( $notice, 'could not be checked' ) && $unchanged() && get_option( 'ax_jmap_blob_verified' ) === $record, 'A failed bucket-guard query refuses the change and keeps every setting' );


		// Rotated salts: the saved secret no longer opens, so only the rows can say which store is in use.
		$rotated = static fn( $salt, $scheme ) => 'auth' === $scheme ? 'rotated-' . $salt : $salt;
		add_filter( 'salt', $rotated, 10, 2 );
		try {
			$assert( null === S3\config(), 'After a salt change the saved secret no longer opens (fixture)' );
			$notice = $submit( array( 'backend' => 'fs', 's3_bucket' => $config['bucket'] . '-elsewhere', 's3_secret_access_key' => $config['secret'] ) );
			$assert( str_contains( $notice, 'unreadable' ) && $unchanged(), 'With an unreadable secret, moving to another bucket is still refused by the recorded rows' );
			$notice = $submit( array( 'backend' => 's3' ) );
			$assert( str_contains( $notice, 'enter it again' ) && $unchanged(), 'With an unreadable secret, an empty secret field asks for the key instead of dropping it' );
			$notice = $submit( array( 'backend' => 's3', 's3_secret_access_key' => $config['secret'] ) );
			$assert( 'Completed.' === $notice && null !== S3\config() && S3\store_id( S3\config() ) === S3\store_id( $config ), 'With an unreadable secret, re-entering the key for the same bucket is accepted' );
		} finally {
			remove_filter( 'salt', $rotated, 10 );
			update_option( S3\OPTION, $before[0], false );
			delete_option( 'ax_jmap_blob_verified' );
		}
		$assert( S3\store_id( S3\config() ) === S3\store_id( $config ), 'Original sealed settings restored after the salt fixture' );

		// The mirror image: settings change while an upload is in flight.
		wp_set_current_user( $user );
		update_option( 'ax_jmap_blob_backend', 's3', false ); delete_option( 'ax_jmap_blob_verified' );
		Blobs\verify_storage();
		$moved_bytes = "settings moved mid-upload\n" . bin2hex( random_bytes( 16 ) );
		$moved_id = Blobs\new_blob_id( hash( 'sha256', $moved_bytes ) );
		$elsewhere = $before[0]; $elsewhere['bucket'] = $config['bucket'] . '-elsewhere';
		$move_during_put = static function ( $pre, $args, $url ) use ( $moved_id, $elsewhere ) {
			if ( 'PUT' === ( $args['method'] ?? '' ) && str_contains( $url, $moved_id ) ) { update_option( S3\OPTION, $elsewhere, false ); }
			return $pre;
		};
		add_filter( 'pre_http_request', $move_during_put, 10, 3 );
		try {
			$moved = Blobs\store( $account, array( 'name' => 'm.txt', 'type' => 'text/plain', 'tmp_name' => $temp( $moved_bytes ), 'size' => strlen( $moved_bytes ), 'error' => UPLOAD_ERR_OK ) );
		} finally {
			remove_filter( 'pre_http_request', $move_during_put, 10 );
			update_option( S3\OPTION, $before[0], false );
		}
		$assert( is_wp_error( $moved ) && str_contains( $moved->get_error_message(), 'changed during the upload' ) && ! $wpdb->get_var( $wpdb->prepare( 'SELECT blob_id FROM %i WHERE blob_id=%s', Blobs\table(), $moved_id ) ), 'An upload that finishes after the settings moved records no row' );
		$assert( null === S3\head_size( $config, S3\object_key( $config, Blobs\blob_shard( $moved_id ) . '/' . $moved_id ) ), 'and removes the object it wrote' );
		update_option( 'ax_jmap_blob_backend', $before[1], false ); delete_option( 'ax_jmap_blob_verified' );
		wp_set_current_user( $admin );

		$notice = $submit( array( 'backend' => 's3' ) );
		$verified = get_option( 'ax_jmap_blob_verified' );
		$assert( 'Completed.' === $notice && 's3-api-unsigned-denied' === ( $verified['mode'] ?? '' ) && S3\store_id( S3\config() ) === S3\store_id( $config ), 'Saving unchanged S3 settings verifies and records only what the S3 API showed' );
		wp_set_current_user( $user );
	}

	$assert( true === Blobs\remove( $account, $id ), 'Removing the last binding succeeds' );
	$assert( null === S3\head_size( $config, $key ) && ! $wpdb->get_var( $wpdb->prepare( 'SELECT blob_id FROM %i WHERE blob_id=%s', Blobs\table(), $id ) ), 'Removal deletes the object and its row' );

	$expiring = $uploaded['blobId'];
	$expiring_key = $wpdb->get_var( $wpdb->prepare( 'SELECT storage_path FROM %i WHERE blob_id=%s', Blobs\table(), $expiring ) );
	$wpdb->update( Blobs\uploads_table(), array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'blob_id' => $expiring ) );
	Blobs\expire();
	$assert( null === S3\head_size( $config, $expiring_key ) && ! $wpdb->get_var( $wpdb->prepare( 'SELECT blob_id FROM %i WHERE blob_id=%s', Blobs\table(), $expiring ) ), 'Expiry sweeps an unreferenced S3 object' );
	echo "PASS: {$checks} S3 blob checks\n";
} finally {
	global $wpdb;
	// Remove what remains in either backend, while the S3 rows can still be resolved.
	foreach ( $ids as $blob ) {
		$wpdb->delete( Blobs\refs_table(), array( 'blob_id' => $blob ) );
		$wpdb->delete( Blobs\uploads_table(), array( 'blob_id' => $blob ) );
		$entry = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE blob_id=%s', Blobs\table(), $blob ), ARRAY_A );
		if ( $entry ) { Blobs\delete_unreferenced( $entry ); }
	}
	foreach ( $temps as $file ) { if ( is_file( $file ) ) { wp_delete_file( $file ); } }
	if ( $actor instanceof Axismundi_Actor ) {
		$aid = $actor->get_identity_id();
		foreach ( array( axismundi_actors_addresses_table(), axismundi_actors_managers_table(), axismundi_actors_signing_keys_table(), axismundi_actors_actors_table() ) as $table ) { $wpdb->delete( $table, array( 'identity_id' => $aid ) ); }
		$wpdb->delete( axismundi_actors_identities_table(), array( 'id' => $aid ) );
	}
	if ( is_int( $user ) && $user > 0 ) { wp_delete_user( $user ); }
	if ( is_int( $admin ) && $admin > 0 ) { wp_delete_user( $admin ); }
	remove_filter( 'axismundi_jmap_blob_probe_request', $route_probe );
	foreach ( $saved as $name => $value ) { if ( null === $value ) { delete_option( $name ); } else { update_option( $name, $value, false ); } }
	unset( $_COOKIE[LOGGED_IN_COOKIE] );
	wp_set_current_user( $initial );
}
