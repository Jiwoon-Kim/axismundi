<?php
/** wp eval-file: mock S3 transport only; never contacts a bucket. */
defined( 'ABSPATH' ) || exit( 1 );

use function Axismundi\Jmap\Blobs\S3\get_range;

$config = array( 'endpoint' => 'https://range.example.test', 'host' => 'range.example.test',
	'bucket' => 'fixture', 'region' => 'auto', 'key_id' => 'test', 'secret' => 'test' );
$cases = array(
	array( 206, 'bytes 2-4/8', 'cde', 'cde' ),
	array( 200, '', 'abcdefgh', null ),
	array( 206, 'bytes 3-5/8', 'def', null ),
	array( 206, 'bytes 2-4/8', 'cd', null ),
);
foreach ( $cases as [ $status, $range, $body, $expected ] ) {
	$mock = static function ( $pre, array $args, string $url ) use ( $status, $range, $body ) {
		if ( 'https://range.example.test/fixture/blob' !== $url || 'GET' !== $args['method']
			|| 'bytes=2-4' !== $args['headers']['Range'] || empty( $args['headers']['Authorization'] )
			|| 4 !== $args['limit_response_size'] || 0 !== $args['redirection'] ) {
			throw new RuntimeException( 'Unexpected range request.' );
		}
		return array( 'headers' => array( 'content-range' => $range ), 'response' => array( 'code' => $status ), 'body' => $body );
	};
	add_filter( 'pre_http_request', $mock, 10, 3 );
	try {
		if ( $expected !== get_range( $config, 'blob', 2, 3, 8 ) ) { throw new RuntimeException( 'Unexpected range result.' ); }
	} finally { remove_filter( 'pre_http_request', $mock, 10 ); }
}
echo "PASS: S3 uses a signed bounded GET and rejects full, mismatched or short responses.\n";
