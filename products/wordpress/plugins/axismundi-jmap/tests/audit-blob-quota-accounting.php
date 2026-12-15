<?php
/** Account-local logical bytes, with no filesystem, S3, or HTTP operations. */
defined( 'ABSPATH' ) || exit( 1 );
if ( 'local' !== wp_get_environment_type() ) { throw new RuntimeException( 'Run on local wp-env only.' ); }

use Axismundi\Jmap\Blobs;

global $wpdb;
$checks = 0;
$check = static function ( bool $ok, string $label ) use ( &$checks ): void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	++$checks;
	echo "PASS $label\n";
};
$ids = array();
$a = random_int( 1000000000, 1500000000 );
$b = random_int( 1500000001, 2000000000 );
$check( 0 === Blobs\account_quota_bytes( $a ) && 0 === Blobs\account_quota_bytes( $b ), 'Unused Account keys start at zero bytes' );
$check( is_wp_error( Blobs\account_quota_bytes( 0 ) ), 'Unscoped references cannot be billed as an Account' );
$registry = \Axismundi\Jmap\runtime_registry();
$catalog = $registry->legacy_permission_catalog();
$blob2 = $catalog[ \Axismundi\Jmap\BlobExt\BLOB2 ] ?? array();
$check( in_array( 'jmapBlobReleaseUpload', $blob2, true ) && ! in_array( 'jmapBlobDestroy', $blob2, true ),
	'Blob/set destroy is catalogued as upload release, not as byte deletion' );
$now = gmdate( 'Y-m-d H:i:s' );
$past = gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS );
$future = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
$blob = static function ( int $size, int $pending = 0 ) use ( $wpdb, &$ids, $now ): string {
	$hash = hash( 'sha256', wp_generate_uuid4() );
	$id = 'b' . $hash;
	if ( 1 !== $wpdb->insert( Blobs\table(), array(
		'blob_id' => $id, 'content_hash' => $hash, 'size' => $size, 'content_type' => 'application/octet-stream',
		'storage_backend' => 'fs', 'storage_root' => '', 'pending' => $pending, 'created_at' => $now,
	) ) ) { throw new RuntimeException( 'Could not create blob metadata fixture.' ); }
	$ids[] = $id;
	return $id;
};
$upload = static function ( string $id, int $account, int $uploader, int $size, string $expires ) use ( $wpdb, $now ): void {
	if ( 1 !== $wpdb->insert( Blobs\uploads_table(), array(
		'blob_id' => $id, 'account_identity_id' => $account, 'uploader_user_id' => $uploader,
		'size' => $size, 'content_type' => 'application/octet-stream', 'created_at' => $now, 'expires_at' => $expires,
	) ) ) { throw new RuntimeException( 'Could not create upload binding fixture.' ); }
};
$ref = static function ( string $id, int $account, string $object ) use ( $wpdb ): void {
	if ( 1 !== $wpdb->insert( Blobs\refs_table(), array(
		'blob_id' => $id, 'account_identity_id' => $account, 'owner_kind' => 'QuotaAudit', 'owner_ref' => $object,
	) ) ) { throw new RuntimeException( 'Could not create reference fixture.' ); }
};
try {
	$referenced = $blob( 23 );
	$ref( $referenced, $a, 'a' );
	$ref( $referenced, $a, 'b' );
	$check( 23 === Blobs\account_quota_bytes( $a ), 'Reference-only bytes are billed once per Account' );
	$upload( $referenced, $a, 1, 23, $future );
	$upload( $referenced, $a, 2, 23, $future );
	$upload( $referenced, $b, 1, 23, $future );
	$check( 23 === Blobs\account_quota_bytes( $a ) && 23 === Blobs\account_quota_bytes( $b ),
		'Duplicate uploads and references do not double-charge within an Account or waive usage in another Account' );
	$active = $blob( 11 );
	$upload( $active, $a, 1, 11, $future );
	$expired = $blob( 5 );
	$upload( $expired, $a, 1, 5, $past );
	$pending = $blob( 7, 1 );
	$upload( $pending, $a, 1, 7, $future );
	$check( 34 === Blobs\account_quota_bytes( $a ), 'Active unreferenced uploads count; expired or pending bytes do not' );
	$ref( $expired, $a, 'pinned' );
	$check( 39 === Blobs\account_quota_bytes( $a ), 'A live reference keeps bytes billable after upload expiry' );

	$first = $blob( 10 );
	$second = $blob( 10 );
	$active_connection = $wpdb;
	$peer = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$peer->set_prefix( $wpdb->base_prefix );
	$peer->set_blog_id( get_current_blog_id() );
	$try_peer = static function () use ( $peer, $active_connection, $a, $second, $upload, $future ) {
		$GLOBALS['wpdb'] = $peer;
		try {
			return Blobs\with_account_quota_lock( $a, static function () use ( $a, $second, $upload, $future ) {
				$allowed = Blobs\account_quota_allows( $a, 49, 10 );
				if ( true === $allowed ) { $upload( $second, $a, 2, 10, $future ); }
				return $allowed;
			} );
		} finally { $GLOBALS['wpdb'] = $active_connection; }
	};
	try {
		$result = Blobs\with_account_quota_lock( $a, static function () use ( $a, $first, $upload, $future, $try_peer, $check ) {
			$check( true === Blobs\account_quota_allows( $a, 49, 10 )
				&& false === Blobs\account_quota_allows( $a, 49, 11 ), 'Exact remaining bytes are accepted and one more byte is rejected' );
			$busy = $try_peer();
			$check( is_wp_error( $busy ) && 429 === ( $busy->get_error_data()['status'] ?? null ),
				'A second connection to the same Account cannot check or bind while the first holds the lock' );
			$upload( $first, $a, 1, 10, $future );
			return true;
		} );
		$check( true === $result && false === $try_peer() && 49 === Blobs\account_quota_bytes( $a ),
			'The second connection sees the first binding on retry and cannot exceed the limit' );
	} finally { $peer->close(); }
} finally {
	foreach ( $ids as $id ) {
		foreach ( array( Blobs\refs_table(), Blobs\uploads_table(), Blobs\table() ) as $table ) {
			$wpdb->delete( $table, array( 'blob_id' => $id ) );
		}
	}
}
$check( 0 === Blobs\account_quota_bytes( $a ) && 0 === Blobs\account_quota_bytes( $b ), 'Only temporary rows were removed and fixture usage is back to zero' );
printf( "PASS: %d quota accounting checks\n", $checks );
