<?php
/** wp eval-file; private filesystem fixture and an in-memory S3 transport. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }
use Axismundi\Jmap\Blobs;
use Axismundi\Jmap\Blobs\S3;

global $wpdb;
require_once ABSPATH . 'wp-admin/includes/user.php';
$count = 0;
$check = static function ( bool $ok, string $label ) use ( &$count ): void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	++$count;
	echo "PASS $label\n";
};
$objects = $ids = array();
$mock = static function ( $pre, array $args, string $url ) use ( &$objects ) {
	if ( ! str_starts_with( $url, 'https://jmap-pending.example.test/' ) ) {
		return new WP_Error( 'unexpected_network', 'Offline fixture.' );
	}
	$status = 404;
	$headers = array();
	if ( 'PUT' === $args['method'] ) { $objects[$url] = $args['body']; $status = 200; }
	if ( 'HEAD' === $args['method'] && isset( $objects[$url] ) ) { $status = 200; $headers['content-length'] = (string) strlen( $objects[$url] ); }
	if ( 'DELETE' === $args['method'] ) { unset( $objects[$url] ); $status = 204; }
	return array( 'response' => array( 'code' => $status ), 'headers' => $headers, 'body' => '' );
};
$initial_user = get_current_user_id();
$old_s3 = get_option( S3\OPTION, null );
$user = 0; $owner = 0;
$root = Blobs\private_temp_dir();
if ( is_wp_error( $root ) ) { throw new RuntimeException( $root->get_error_message() ); }
$root .= '/pending-' . wp_generate_uuid4();
if ( ! wp_mkdir_p( $root ) ) { throw new RuntimeException( 'Cannot create fixture directory.' ); }
add_filter( 'pre_http_request', $mock, 10, 3 );
$query_row = static fn( string $id ) => $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE blob_id=%s', Blobs\table(), $id ), ARRAY_A );
try {
	$user = wp_insert_user( array( 'user_login' => 'jmapPending' . wp_generate_password( 8, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	$check( is_int( $user ), 'Create disposable user' );
	wp_set_current_user( $user );
	$actor = axismundi_actors_create_local( array( 'actor_author' => $user ) );
	$check( $actor instanceof Axismundi_Actor, 'Create disposable Account' );
	$owner = $actor->get_identity_id();
	$account = \Axismundi\Jmap\account_id_for_actor( (int) $owner );
	$config = S3\save_settings( array( 'endpoint' => 'https://jmap-pending.example.test', 'bucket' => 'fixture',
		'access_key_id' => 'fake', 'secret_access_key' => 'fixture-only' ) );
	$check( is_array( $config ), 'Install temporary mock S3 settings' );
	foreach ( array( 'fs', 's3' ) as $backend ) {
		$place = array( 'backend' => $backend, 'root' => 's3' === $backend ? S3\store_id( $config ) : $root, 's3' => $config );
		$store = static function ( string $bytes ) use ( $place, $account, $owner, $user, &$ids ) {
			$file = Blobs\private_temp_file( 'pending-audit' );
			if ( is_wp_error( $file ) ) { throw new RuntimeException( $file->get_error_message() ); }
			file_put_contents( $file, $bytes );
			$digest = hash( 'sha256', $bytes );
			$ids['b' . $digest] = true;
			try { return Blobs\store_staged( $account, $owner, $user, $place, $file, strlen( $bytes ), 'text/plain', $digest ); }
			finally { if ( is_file( $file ) ) { wp_delete_file( $file ); } }
		};
		$has_bytes = static function ( array $row ) use ( $backend, $config, &$objects ): bool {
			return 'fs' === $backend ? is_file( $row['storage_root'] . '/' . $row['storage_path'] )
				: isset( $objects[ S3\object_url( $config, $row['storage_path'] ) ] );
		};
		$bytes = 'Confirm failure ' . wp_generate_uuid4();
		$id = 'b' . hash( 'sha256', $bytes );
		$other = $store( 'Keep ' . wp_generate_uuid4() );
		$check( is_array( $other ), "$backend unrelated blob confirmed" );
		$fail = static fn( string $sql ): string => str_starts_with( $sql, 'UPDATE `' . Blobs\table() . '` SET `pending`' ) ? 'SELECT * FROM ax_pending_missing_fixture' : $sql;
		add_filter( 'query', $fail );
		$quiet = $wpdb->suppress_errors( true );
		try { $result = $store( $bytes ); }
		finally { remove_filter( 'query', $fail ); $wpdb->suppress_errors( $quiet ); }
		$pending = $query_row( $id );
		$check( is_wp_error( $result ) && 1 === (int) ( $pending['pending'] ?? 0 ) && $has_bytes( $pending ), "$backend stored bytes survive the injected confirmation failure" );
		$check( is_wp_error( Blobs\row( $account, $id ) ) && is_wp_error( Blobs\reference( $account, $id, 'Fixture', 'pending' ) ), "$backend pending blob is not readable or referenceable" );
		$download = new WP_REST_Request( 'GET' );
		$download->set_url_params( array( 'accountId' => $account, 'blobId' => $id, 'name' => 'fixture.txt' ) );
		$check( is_wp_error( Blobs\download( $download ) ) && is_wp_error( Blobs\read_range( $account, $id, 0, 1 ) ), "$backend pending blob is hidden from download and range reads" );
		$wpdb->update( Blobs\table(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ), array( 'blob_id' => $id ) );
		$worker = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$key = 'axblob:' . substr( hash( 'sha256', $wpdb->prefix . $id ), 0, 48 );
		$check( '1' === (string) $worker->get_var( $worker->prepare( 'SELECT GET_LOCK(%s,0)', $key ) ), "$backend separate collection worker holds the content lock" );
		try {
			$busy = $store( $bytes );
			$check( is_wp_error( $busy ) && 409 === $busy->get_error_data()['status'] && $has_bytes( $pending ), "$backend retry cannot race with collection" );
		} finally { $worker->get_var( $worker->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) ); }
		Blobs\expire();
		$check( null === $query_row( $id ) && ! $has_bytes( $pending ) && $has_bytes( $query_row( $other['blobId'] ) ), "$backend expiry removes only the orphan" );
		$republished = $store( $bytes );
		$check( is_array( $republished ) && $id === $republished['blobId'] && true === Blobs\reference( $account, $id, 'Fixture', 'retained' ), "$backend same-byte retry confirms and pins content" );
		$check( true === Blobs\delete_unreferenced( $pending, true ) && $has_bytes( $query_row( $id ) ), "$backend stale GC snapshot cannot remove newly confirmed content" );
	}
} finally {
	foreach ( array_keys( $ids ) as $id ) {
		$wpdb->delete( Blobs\refs_table(), array( 'blob_id' => $id ) );
		$wpdb->delete( Blobs\uploads_table(), array( 'blob_id' => $id ) );
		$row = $query_row( $id );
		if ( $row ) { Blobs\delete_unreferenced( $row ); }
	}
	remove_filter( 'pre_http_request', $mock, 10 );
	if ( null === $old_s3 ) { delete_option( S3\OPTION ); } else { update_option( S3\OPTION, $old_s3 ); }
	wp_set_current_user( $initial_user );
	if ( $owner ) { axismundi_actors_set_status( $owner, 'tombstone' ); }
	if ( is_int( $user ) && $user ) { wp_delete_user( $user ); }
	foreach ( glob( $root . '/*', GLOB_ONLYDIR ) ?: array() as $shard ) { @rmdir( $shard ); }
	@rmdir( $root );
}
echo "PASS $count pending recovery checks\n";
