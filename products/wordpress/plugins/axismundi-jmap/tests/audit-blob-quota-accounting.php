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
} finally {
	foreach ( $ids as $id ) {
		foreach ( array( Blobs\refs_table(), Blobs\uploads_table(), Blobs\table() ) as $table ) {
			$wpdb->delete( $table, array( 'blob_id' => $id ) );
		}
	}
}
$check( 0 === Blobs\account_quota_bytes( $a ) && 0 === Blobs\account_quota_bytes( $b ), 'Only temporary rows were removed and fixture usage is back to zero' );
printf( "PASS: %d quota accounting checks\n", $checks );
