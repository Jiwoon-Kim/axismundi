<?php
/** Run with wp eval-file; no persistent data is written. */
defined( 'ABSPATH' ) || exit( 1 );
require_once dirname( __DIR__ ) . '/modules/blobext/bytes.php';

use function Axismundi\Jmap\BlobExt\{byte_range, compose_bytes, describe_bytes, inline_bytes};

$check = static function ( bool $ok, string $label ) : void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	echo "PASS: $label\n";
};
$invalid = static function ( callable $call ) : bool {
	try { $call(); } catch ( InvalidArgumentException $e ) { return true; }
	return false;
};

$check( array( 'bc', false ) === byte_range( 'abcd', 1, 2, true ), 'Exact source range' );
$check( array( '', false ) === byte_range( 'abc', 3, 0, true ), 'Empty range at EOF' );
$check( $invalid( static fn() => byte_range( 'abc', 2, PHP_INT_MAX, true ) ), 'Strict range rejects overflow past EOF' );
$check( array( '', true ) === byte_range( 'abc', PHP_INT_MAX, null, false ), 'Read past EOF is empty and truncated' );
$check( $invalid( static fn() => inline_bytes( 'data:asText', "\xff" ) ), 'Inline text rejects malformed UTF-8' );
$check( $invalid( static fn() => inline_bytes( 'data:asBase64', "YQ==\n" ) ), 'Inline base64 rejects whitespace' );
$check( "\xff" === inline_bytes( 'data:asBase64', '/w==' ), 'Inline base64 preserves arbitrary octets' );
$value = describe_bytes( 'b1', "\xc3\xa9x", array( 'size', 'data', 'data:asText', 'digest:sha-256' ), 1, 1 );
$check( 3 === $value->size && 'qQ==' === $value->{'data:asBase64'} && null === $value->{'data:asText'}
	&& true === $value->isEncodingProblem && ! isset( $value->isTruncated ), 'A range can split a UTF-8 character; size stays whole-blob' );
$check( base64_encode( hash( 'sha256', "\xa9", true ) ) === $value->{'digest:sha-256'}, 'Digest covers the range, not the full blob' );
$sources = array( (object) array( 'data:asText' => 'a' ), (object) array( 'blobId' => 'fixture', 'offset' => 1, 'length' => 2 ),
	(object) array( 'data:asBase64' => 'ZA==' ) );
$resolve = static fn( string $id, int $offset, ?int $length ) : string => 'fixture' === $id && 1 === $offset && 2 === $length
	? 'bc' : throw new RuntimeException( 'Unexpected blob range' );
$check( 'abcd' === compose_bytes( $sources, $resolve, 64, 4 ), 'Composition concatenates inline and resolved ranges in order' );
$check( $invalid( static fn() => compose_bytes( $sources, $resolve, 2, 4 ) ), 'Composition enforces source count' );
try {
	compose_bytes( $sources, $resolve, 64, 3 );
	throw new RuntimeException( 'Byte ceiling was not enforced.' );
} catch ( LengthException $e ) {
	echo "PASS: Composition enforces the assembled byte ceiling\n";
}
