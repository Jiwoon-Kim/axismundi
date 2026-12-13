<?php
/** Run with wp eval-file. Option overrides are request-local. */
defined( 'ABSPATH' ) || exit( 1 );

use function Axismundi\Jmap\Blobs\{allowed_upload_mimes, detect_allowed_blob_mime};

$user = get_current_user_id();
$check = static function ( bool $ok, string $label ) : void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	echo "PASS: $label\n";
};
$extra = static fn() => array();
add_filter( 'pre_option_ax_jmap_blob_extra_mimes', $extra );
try {
	$check( get_allowed_mime_types( $user ) === allowed_upload_mimes( $user ), 'Default allowlist matches WordPress' );
	$check( 'text/plain' === detect_allowed_blob_mime( "JMAP text fixture.\n", $user ), 'Filename-free text passes content detection' );
	$check( null === detect_allowed_blob_mime( "\x00\xff\x04\xf0", $user ), 'Opaque bytes fail closed by default' );
} finally {
	remove_filter( 'pre_option_ax_jmap_blob_extra_mimes', $extra );
}
$core = get_allowed_mime_types( $user );
$extra = static fn() => array( 'bin' => 'application/octet-stream', 'vcf' => 'text/vcard', 'not|valid' => 'text/plain' );
add_filter( 'pre_option_ax_jmap_blob_extra_mimes', $extra );
try {
	$check( ! isset( allowed_upload_mimes( $user )['not|valid'] ), 'Malformed extra extension is ignored' );
	$check( 'vcf' === \Axismundi\Jmap\Blobs\upload_extension( 'text/vcard', $user ) && $core === get_allowed_mime_types( $user ), 'JMAP extension lookup leaves the WordPress media list unchanged' );
	$check( 'application/octet-stream' === detect_allowed_blob_mime( "\x00\xff\x04\xf0", $user ), 'Explicit extra MIME allows opaque bytes' );
	$file = wp_tempnam( 'jmap-vcard-audit' );
	if ( ! $file ) { throw new RuntimeException( 'Cannot create the vCard fixture.' ); }
	try {
		file_put_contents( $file, "BEGIN:VCARD\r\nVERSION:3.0\r\nFN:Blob audit\r\nEND:VCARD\r\n" );
		$probe = static fn() => wp_check_filetype_and_ext( $file, 'x.vcf' );
		$check( 'vcf' === \Axismundi\Jmap\Blobs\with_upload_mimes( $probe )['ext'], 'Core accepts vCard inside JMAP scope' );
		$check( false === $probe()['ext'], 'Core rejects vCard later in the same request' );
		$injected = new RuntimeException( 'Injected MIME check failure' );
		try {
			\Axismundi\Jmap\Blobs\with_upload_mimes( static fn() => throw $injected );
			throw new LogicException( 'Expected the injected failure.' );
		} catch ( RuntimeException $caught ) {
			if ( $caught !== $injected ) { throw $caught; }
		}
		$check( $core === get_allowed_mime_types( $user ) && false === $probe()['ext'], 'An exception leaves no JMAP MIME filter behind' );
	} finally { wp_delete_file( $file ); }
} finally {
	remove_filter( 'pre_option_ax_jmap_blob_extra_mimes', $extra );
}
