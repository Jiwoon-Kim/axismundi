<?php
/**
 * S3-compatible object storage for private JMAP blob bytes (Amazon S3, Cloudflare R2, MinIO).
 *
 * Only the bytes move. Blob ids, Account and uploader access, references and expiry stay in
 * the WordPress tables, and every read still passes the JMAP download permission check: the
 * bucket is private and no object URL is ever handed to a client.
 *
 * Configuration comes from Tools > JMAP Blobs, or from constants in wp-config.php. When
 * AXISMUNDI_JMAP_S3_ENDPOINT is defined the constants are the whole configuration and the
 * settings form is locked:
 *
 *   AXISMUNDI_JMAP_S3_ENDPOINT           https://<account>.r2.cloudflarestorage.com
 *   AXISMUNDI_JMAP_S3_BUCKET             bucket name (path-style addressing)
 *   AXISMUNDI_JMAP_S3_ACCESS_KEY_ID
 *   AXISMUNDI_JMAP_S3_SECRET_ACCESS_KEY
 *   AXISMUNDI_JMAP_S3_REGION             optional, default "auto" (R2); e.g. "us-east-1"
 *   AXISMUNDI_JMAP_S3_PREFIX             optional object key prefix, default "axismundi-jmap"
 *
 * Requests are signed with AWS Signature Version 4 by hand; no SDK is bundled.
 */
namespace Axismundi\Jmap\Blobs\S3;
defined( 'ABSPATH' ) || exit;

const EMPTY_PAYLOAD = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

const OPTION = 'ax_jmap_blob_s3';
const FIELDS = array( 'endpoint', 'bucket', 'access_key_id', 'secret_access_key', 'region', 'prefix' );

/** Constants win as a whole set, so a half-defined wp-config never mixes with saved settings. */
function source() : string { return defined( 'AXISMUNDI_JMAP_S3_ENDPOINT' ) ? 'constants' : 'settings'; }

/**
 * Settings saved from wp-admin keep the secret sealed with a key derived from this site's auth
 * salt, so a database dump alone does not carry a usable credential. Rotating the salts makes
 * the saved secret unreadable; storage then fails closed until the secret is entered again.
 */
function seal_key() : string {
	return sodium_crypto_generichash( wp_salt( 'auth' ) . '|axismundi-jmap-s3', '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
}
function seal( string $plain ) : string {
	$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
	return base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, seal_key() ) );
}
function unseal( string $sealed ) : ?string {
	$raw = base64_decode( $sealed, true );
	if ( ! is_string( $raw ) || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) { return null; }
	$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), seal_key() );
	return is_string( $plain ) ? $plain : null;
}

/** Raw field values from whichever source is active; the secret is plain text here. */
function raw( bool $fresh = false ) : array {
	if ( 'constants' === source() ) {
		$read = static fn( string $name ) => defined( $name ) && is_string( constant( $name ) ) ? trim( constant( $name ) ) : '';
		return array( 'endpoint' => $read( 'AXISMUNDI_JMAP_S3_ENDPOINT' ), 'bucket' => $read( 'AXISMUNDI_JMAP_S3_BUCKET' ), 'access_key_id' => $read( 'AXISMUNDI_JMAP_S3_ACCESS_KEY_ID' ), 'secret_access_key' => $read( 'AXISMUNDI_JMAP_S3_SECRET_ACCESS_KEY' ), 'region' => $read( 'AXISMUNDI_JMAP_S3_REGION' ), 'prefix' => $read( 'AXISMUNDI_JMAP_S3_PREFIX' ) );
	}
	if ( $fresh ) {
		// Straight from the table: another request may have saved since this one cached the option.
		global $wpdb;
		$saved = maybe_unserialize( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, OPTION ) ) );
	} else {
		$saved = get_option( OPTION, array() );
	}
	$saved = is_array( $saved ) ? $saved : array();
	$raw = array();
	foreach ( FIELDS as $field ) { $raw[ $field ] = is_string( $saved[ $field ] ?? null ) ? $saved[ $field ] : ''; }
	$raw['secret_access_key'] = '' === $raw['secret_access_key'] ? '' : (string) unseal( $raw['secret_access_key'] );
	return $raw;
}

/**
 * Validate wp-admin input in memory. Nothing is written: the caller probes the result and only
 * then calls commit(), so no other request ever sees an unverified bucket or key. An empty
 * secret keeps the saved one. Returns array( 'config' => ..., 'stored' => ... ) or a WP_Error.
 */
function candidate( array $input ) {
	if ( 'constants' === source() ) { return new \WP_Error( 'ax_jmap_s3_locked', 'S3-compatible storage is configured in wp-config.php.' ); }
	$next = array();
	foreach ( FIELDS as $field ) { $next[ $field ] = trim( (string) ( $input[ $field ] ?? '' ) ); }
	if ( '' === $next['secret_access_key'] ) {
		$saved = get_option( OPTION, array() );
		$next['secret_access_key'] = raw()['secret_access_key'];
		// A sealed secret that no longer opens (rotated salts) must be typed again, not silently dropped.
		if ( '' === $next['secret_access_key'] && is_array( $saved ) && '' !== (string) ( $saved['secret_access_key'] ?? '' ) ) {
			return new \WP_Error( 'ax_jmap_s3_unreadable', 'The saved secret can no longer be read (the site salts changed); enter it again.' );
		}
	}
	$config = build( $next );
	if ( null === $config ) { return new \WP_Error( 'ax_jmap_s3_invalid', 'Endpoint, bucket, access key ID and secret are required; the endpoint must be https.' ); }
	$stored = $next;
	$stored['secret_access_key'] = seal( $next['secret_access_key'] );
	return array( 'config' => $config, 'stored' => $stored );
}

/** Save a candidate that has already been verified. */
function commit( array $candidate ) : void { update_option( OPTION, $candidate['stored'], false ); }

/** Validate and save without probing. Prefer candidate() + probe + commit(). */
function save_settings( array $input ) {
	$next = candidate( $input );
	if ( is_wp_error( $next ) ) { return $next; }
	commit( $next );
	return $next['config'];
}

/** The store new S3 rows would be recorded under right now, read past any cache. */
function fresh_store_id() : ?string {
	$config = build( raw( true ) );
	return $config ? store_id( $config ) : null;
}

function forget_settings() : void { delete_option( OPTION ); }

/** Complete configuration from the active source, or null when it is missing or malformed. */
function config() : ?array { return build( raw() ); }

function build( array $raw ) : ?array {
	$endpoint = untrailingslashit( trim( (string) ( $raw['endpoint'] ?? '' ) ) );
	$bucket = trim( (string) ( $raw['bucket'] ?? '' ) );
	$key_id = trim( (string) ( $raw['access_key_id'] ?? '' ) );
	$secret = trim( (string) ( $raw['secret_access_key'] ?? '' ) );
	$region = trim( (string) ( $raw['region'] ?? '' ) ) ?: 'auto';
	$prefix = trim( trim( (string) ( $raw['prefix'] ?? '' ) ) ?: 'axismundi-jmap-blob', '/' );
	if ( '' === $endpoint || '' === $bucket || '' === $key_id || '' === $secret ) { return null; }
	$parts = wp_parse_url( $endpoint );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) || isset( $parts['user'] ) || '' !== trim( $parts['path'] ?? '', '/' ) ) { return null; }
	$scheme = strtolower( $parts['scheme'] ?? '' );
	// Plain HTTP only for a local S3-compatible server in development; credentials and private
	// bytes never cross the network unencrypted otherwise.
	$local = in_array( strtolower( $parts['host'] ), array( 'localhost', '127.0.0.1', '::1' ), true ) || str_ends_with( strtolower( $parts['host'] ), '.localhost' ) || true === apply_filters( 'axismundi_jmap_s3_allow_http_host', false, $parts['host'] );
	if ( 'https' !== $scheme && ! ( 'http' === $scheme && $local ) ) { return null; }
	if ( ! preg_match( '/\A[a-z0-9][a-z0-9.\-]{1,61}[a-z0-9]\z/D', $bucket ) || ! preg_match( '/\A[a-z0-9\-]{1,32}\z/D', $region ) || ! preg_match( '/\A[A-Za-z0-9_\-\/]{0,64}\z/D', $prefix ) ) { return null; }
	$host = strtolower( $parts['host'] ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );
	return array( 'endpoint' => $scheme . '://' . $host, 'host' => $host, 'bucket' => $bucket, 'key_id' => $key_id, 'secret' => $secret, 'region' => $region, 'prefix' => $prefix );
}

/**
 * The identity recorded on each content row. It names the bucket, never the credentials, so a
 * row written to one bucket is never read from another after the constants change.
 */
function store_id( array $config ) : string { return 's3://' . $config['host'] . '/' . $config['bucket']; }

function object_key( array $config, string $relative ) : string { return ( '' === $config['prefix'] ? '' : $config['prefix'] . '/' ) . $relative; }

function object_url( array $config, string $key ) : string {
	return $config['endpoint'] . canonical_uri( $config, $key );
}

function canonical_uri( array $config, string $key ) : string {
	return '/' . rawurlencode( $config['bucket'] ) . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $key ) ) );
}

/** AWS Signature Version 4 headers for a request with no query string. */
function sign( array $config, string $method, string $key, string $payload_hash, ?int $now = null ) : array {
	$now = $now ?? time();
	$amz_date = gmdate( 'Ymd\THis\Z', $now );
	$date = gmdate( 'Ymd', $now );
	$canonical_headers = 'host:' . $config['host'] . "\n" . 'x-amz-content-sha256:' . $payload_hash . "\n" . 'x-amz-date:' . $amz_date . "\n";
	$signed = 'host;x-amz-content-sha256;x-amz-date';
	$canonical = implode( "\n", array( $method, canonical_uri( $config, $key ), '', $canonical_headers, $signed, $payload_hash ) );
	$scope = $date . '/' . $config['region'] . '/s3/aws4_request';
	$to_sign = implode( "\n", array( 'AWS4-HMAC-SHA256', $amz_date, $scope, hash( 'sha256', $canonical ) ) );
	$signing_key = 'AWS4' . $config['secret'];
	foreach ( array( $date, $config['region'], 's3', 'aws4_request' ) as $part ) { $signing_key = hash_hmac( 'sha256', $part, $signing_key, true ); }
	return array(
		'Host' => $config['host'],
		'x-amz-content-sha256' => $payload_hash,
		'x-amz-date' => $amz_date,
		'Authorization' => 'AWS4-HMAC-SHA256 Credential=' . $config['key_id'] . '/' . $scope . ', SignedHeaders=' . $signed . ', Signature=' . hash_hmac( 'sha256', $to_sign, $signing_key ),
	);
}

/** One signed request. Never follows redirects: a redirect would replay a signature elsewhere. */
function request( array $config, string $method, string $key, array $args = array(), string $payload_hash = EMPTY_PAYLOAD ) {
	$args = array_merge( array( 'timeout' => 30, 'redirection' => 0 ), $args, array( 'method' => $method ) );
	$args['headers'] = array_merge( $args['headers'] ?? array(), sign( $config, $method, $key, $payload_hash ) );
	return wp_remote_request( object_url( $config, $key ), $args );
}

/** Store immutable bytes. The payload hash is the blob digest the caller already verified. */
function put_file( array $config, string $key, string $file, string $digest ) : bool {
	$body = file_get_contents( $file );
	if ( ! is_string( $body ) || ! hash_equals( $digest, hash( 'sha256', $body ) ) ) { return false; }
	$response = request( $config, 'PUT', $key, array( 'body' => $body, 'headers' => array( 'Content-Type' => 'application/octet-stream' ) ), $digest );
	return ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response );
}

/** Size of a stored object, or null when it is absent or unreadable. */
function head_size( array $config, string $key ) : ?int {
	$response = request( $config, 'HEAD', $key );
	if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) { return null; }
	$length = wp_remote_retrieve_header( $response, 'content-length' );
	return is_numeric( $length ) ? (int) $length : null;
}

/** Stream an object into a local file. The caller verifies size and digest before serving it. */
function get_to_file( array $config, string $key, string $file ) : bool {
	$response = request( $config, 'GET', $key, array( 'stream' => true, 'filename' => $file, 'timeout' => 60 ) );
	return ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response );
}

/** Fetch a validated, non-empty half-open interval from an immutable object. */
function get_range( array $config, string $key, int $offset, int $length, int $size ) : ?string {
	if ( $offset < 0 || $length < 1 || $offset > $size || $length > $size - $offset ) { return null; }
	$last = $offset + $length - 1;
	$response = request( $config, 'GET', $key, array(
		'headers' => array( 'Range' => "bytes={$offset}-{$last}", 'Accept-Encoding' => 'identity' ),
		'limit_response_size' => $length + 1,
		'decompress' => false,
	) );
	if ( is_wp_error( $response ) || 206 !== wp_remote_retrieve_response_code( $response )
		|| "bytes {$offset}-{$last}/{$size}" !== wp_remote_retrieve_header( $response, 'content-range' ) ) { return null; }
	$bytes = wp_remote_retrieve_body( $response );
	return strlen( $bytes ) === $length ? $bytes : null;
}

/** Absent objects count as deleted, so a retry after a partial failure converges. */
function delete( array $config, string $key ) : bool {
	$response = request( $config, 'DELETE', $key );
	return ! is_wp_error( $response ) && in_array( wp_remote_retrieve_response_code( $response ), array( 200, 204, 404 ), true );
}

/** Unsigned GET of the same object URL: a private bucket must refuse it. */
function anonymous_status( array $config, string $key, string $bytes ) {
	$response = wp_remote_get( object_url( $config, $key ), array( 'timeout' => 15, 'redirection' => 0, 'limit_response_size' => 1048576, 'cookies' => array() ) );
	if ( is_wp_error( $response ) ) { return $response; }
	if ( str_contains( wp_remote_retrieve_body( $response ), $bytes ) ) { return false; }
	return wp_remote_retrieve_response_code( $response );
}
