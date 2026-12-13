<?php
/** Wire-level blob byte ranges and encodings, independent of storage and Accounts. */
namespace Axismundi\Jmap\BlobExt;

defined( 'ABSPATH' ) || exit;

const DIGESTS = array( 'sha-256' => 'sha256' );

/** RFC 9404 sections 4.1 and 4.2; blobext-04 sections 3 and 5. */
function byte_range( string $bytes, ?int $offset, ?int $length, bool $strict ) : array {
	$start = $offset ?? 0;
	if ( $start < 0 || ( null !== $length && $length < 0 ) ) {
		throw new \InvalidArgumentException( 'Blob ranges must be unsigned.' );
	}
	$size = strlen( $bytes );
	$remaining = max( 0, $size - $start );
	$truncated = $start > $size || ( null !== $length && $length > $remaining );
	if ( $strict && $truncated ) {
		throw new \InvalidArgumentException( 'The source range extends beyond the blob.' );
	}
	return array( substr( $bytes, min( $start, $size ), min( $length ?? $remaining, $remaining ) ), $truncated );
}

function inline_bytes( string $property, string $value ) : string {
	if ( 'data:asText' === $property && valid_utf8( $value ) ) { return $value; }
	if ( 'data:asBase64' === $property ) {
		$decoded = base64_decode( $value, true );
		// PHP's strict decoder still accepts whitespace and missing padding.
		if ( false !== $decoded && base64_encode( $decoded ) === $value ) { return $decoded; }
	}
	throw new \InvalidArgumentException( 'Invalid inline blob data.' );
}

function valid_utf8( string $bytes ) : bool {
	return 1 === preg_match( '//u', $bytes );
}

function digest( string $bytes, string $algorithm ) : string {
	if ( ! isset( DIGESTS[ $algorithm ] ) ) {
		throw new \InvalidArgumentException( 'Unsupported blob digest.' );
	}
	return base64_encode( hash( DIGESTS[ $algorithm ], $bytes, true ) );
}

/** The resolver returns exactly the requested range and rejects inaccessible or short sources. */
function compose_bytes( array $sources, callable $resolve, int $max_sources, int $max_bytes ) : string {
	if ( ! array_is_list( $sources ) || count( $sources ) > $max_sources ) {
		throw new \InvalidArgumentException( 'Invalid number of blob sources.' );
	}
	$bytes = '';
	foreach ( $sources as $source ) {
		if ( ! $source instanceof \stdClass ) { throw new \InvalidArgumentException( 'Invalid blob source.' ); }
		$keys = array_intersect( array( 'data:asText', 'data:asBase64', 'blobId' ), array_keys( get_object_vars( $source ) ) );
		$key = reset( $keys );
		if ( 1 !== count( $keys ) || ! is_string( $source->{$key} ) ) { throw new \InvalidArgumentException( 'Choose one blob source.' ); }
		if ( 'blobId' === $key ) {
			$offset = $source->offset ?? null;
			$length = $source->length ?? null;
			if ( ( null !== $offset && ( ! is_int( $offset ) || $offset < 0 ) ) || ( null !== $length && ( ! is_int( $length ) || $length < 0 ) ) ) {
				throw new \InvalidArgumentException( 'Invalid source range.' );
			}
			$part = $resolve( $source->blobId, $offset ?? 0, $length );
		} else {
			if ( isset( $source->offset ) || isset( $source->length ) ) { throw new \InvalidArgumentException( 'Only a blob reference accepts a range.' ); }
			$part = inline_bytes( $key, $source->{$key} );
		}
		if ( strlen( $part ) > $max_bytes - strlen( $bytes ) ) { throw new \LengthException( 'The assembled blob is too large.' ); }
		$bytes .= $part;
	}
	return $bytes;
}

/** The caller validates requested properties and authorizes the blob before reading. */
function describe_bytes( string $id, string $bytes, array $properties, ?int $offset, ?int $length ) : \stdClass {
	[ $slice, $truncated ] = byte_range( $bytes, $offset, $length, false );
	return describe_range( $id, $slice, strlen( $bytes ), $truncated, $properties );
}

/** Describe a selected range without fetching the rest of its blob. */
function describe_range( string $id, string $slice, int $size, bool $truncated, array $properties ) : \stdClass {
	$text = valid_utf8( $slice );
	$result = (object) array( 'id' => $id );
	foreach ( $properties as $property ) {
		switch ( $property ) {
			case 'id':
				break;
			case 'size':
				$result->size = $size;
				break;
			case 'data':
				$result->{ $text ? 'data:asText' : 'data:asBase64' } = $text ? $slice : base64_encode( $slice );
				break;
			case 'data:asText':
				$result->{'data:asText'} = $text ? $slice : null;
				if ( ! $text ) { $result->isEncodingProblem = true; }
				break;
			case 'data:asBase64':
				$result->{'data:asBase64'} = base64_encode( $slice );
				break;
			default:
				if ( ! str_starts_with( $property, 'digest:' ) ) { throw new \InvalidArgumentException( 'Unknown blob property.' ); }
				$result->{$property} = digest( $slice, substr( $property, 7 ) );
		}
	}
	if ( $truncated ) { $result->isTruncated = true; }
	return $result;
}
