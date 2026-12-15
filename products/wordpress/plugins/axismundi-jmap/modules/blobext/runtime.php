<?php
/** RFC 9404 and draft-ietf-jmap-blobext-04 adapters over the same storage. */
namespace Axismundi\Jmap\BlobExt;

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/bytes.php';

use Axismundi\Jmap\{AccountCapability, Blobs, Context, MethodError, Registry};
use function Axismundi\Jmap\{account_access, account_actor, server, valid_id};

const BLOB = 'urn:ietf:params:jmap:blob';
const BLOB2 = 'urn:ietf:params:jmap:blob2';
const MAX_SOURCES = 64;

/** Resolver entries are [capability URI, callable(account, blob, user): Id[]]. */
function lookup_types() : array {
	return apply_filters( 'axismundi_jmap_blob_lookup_types', array() );
}

function register( Registry $registry ) : void {
	if ( Blobs\SCHEMA_VERSION !== get_option( 'ax_jmap_blob_version' ) || ! class_exists( '\finfo' ) ) { return; }
	foreach ( array( BLOB, BLOB2 ) as $capability ) { $registry->register_capability( $capability ); }
	// draft-ietf-jmap-blobext-04 section 2.1: the pair is a request-level unknownCapability.
	$registry->register_capability_conflict( BLOB, BLOB2 );
	foreach ( array( 'get' => 'get_blobs', 'lookup' => 'lookup_blobs', 'upload' => 'mutate_blobs' ) as $method => $handler ) {
		$registry->register_method( 'Blob/' . $method, BLOB, __NAMESPACE__ . '\\' . $handler, true );
	}
	$registry->register_method( 'Blob/set', BLOB2, __NAMESPACE__ . '\\mutate_blobs', true );
	$registry->register_method_variant( 'Blob/get', BLOB2 );
	$registry->register_method_variant( 'Blob/lookup', BLOB2 );
	foreach ( array( BLOB, BLOB2 ) as $capability ) {
		$registry->register_account_provider( $capability, new \stdClass(), static function ( $actor, int $user ) use ( $capability ) {
			$access = account_access( $actor, $user );
			if ( null === $access ) { return null; }
			$props = (object) array(
				'maxSizeBlobSet' => Blobs\max_size(), 'maxDataSources' => MAX_SOURCES,
				'supportedTypeNames' => array_keys( lookup_types() ), 'supportedDigestAlgorithms' => array_keys( DIGESTS ),
			);
			if ( BLOB2 === $capability ) {
				foreach ( array( 'ImageRead', 'ImageWrite', 'Archive', 'Extract', 'Compress', 'Decompress', 'Delta', 'Patch' ) as $type ) {
					$props->{'supported' . $type . 'Types'} = array();
				}
				foreach ( array( 'uploadUrl', 'chunkSize', 'maxConvertSize', 'maxArchiveEntries', 'maxImageDimension' ) as $key ) { $props->{$key} = null; }
			}
			return new AccountCapability( $props, 'write' === $access );
		}, BLOB2 === $capability ? 'blob2' : 'blob', null, null, false );
	}
}

function strings( $value ) : array {
	if ( ! is_array( $value ) || array_filter( $value, static fn( $item ) => ! is_string( $item ) ) ) { throw new MethodError( 'invalidArguments' ); }
	return $value;
}

function unsigned( $value ) : ?int {
	if ( null !== $value && ( ! is_int( $value ) || $value < 0 ) ) { throw new MethodError( 'invalidArguments' ); }
	return $value;
}

function get_blobs( \stdClass $args, Context $context ) : \stdClass {
	$ids = strings( $args->ids ?? null );
	$offset = unsigned( $args->offset ?? null );
	$length = unsigned( $args->length ?? null );
	$modern = in_array( BLOB2, $context->using, true );
	if ( $modern && ( null !== $offset || null !== $length ) && ! isset( $args->properties ) ) { throw new MethodError( 'invalidArguments' ); }
	$properties = strings( $args->properties ?? array( 'data', 'size' ) );
	$chunks = strings( $args->dataSourceProperties ?? array( 'blobId', 'offset', 'length' ) );
	$digest_names = array_map( static fn( string $key ) => 'digest:' . $key, array_keys( DIGESTS ) );
	$allowed = array_merge( array( 'id', 'data', 'data:asText', 'data:asBase64', 'size' ), $digest_names, $modern ? array( 'imageData', 'chunks' ) : array() );
	if ( array_diff( $properties, $allowed ) || ( $modern && array_diff( $chunks, array_merge( array( 'blobId', 'offset', 'length', 'size', 'position' ), $digest_names ) ) ) ) {
		throw new MethodError( 'invalidArguments' );
	}
	$response = (object) array( 'accountId' => $args->accountId, 'list' => array(), 'notFound' => array() );
	$used = 0;
	$limit = server()->core_properties()->maxSizeRequest;
	$byte_props = array_diff( $properties, array( 'id', 'size', 'imageData', 'chunks' ) );
	foreach ( $ids as $input ) {
		$id = $context->resolve_id( $input );
		$row = null === $id ? null : Blobs\row( $args->accountId, $id );
		if ( ! is_array( $row ) ) { $response->notFound[] = $id ?? $input; continue; }
		$size = (int) $row['size'];
		$remaining = max( 0, $size - ( $offset ?? 0 ) );
		$truncated = ( $offset ?? 0 ) > $size || ( null !== $length && $length > $remaining );
		$bytes = '';
		if ( $byte_props ) {
			$part = Blobs\read_range( $args->accountId, $id, $offset ?? 0, $length );
			if ( is_wp_error( $part ) ) { throw new MethodError( 'serverFail' ); }
			$bytes = $part['bytes'];
		}
		$item = describe_range( $id, $bytes, $size, $truncated, array_values( array_diff( $properties, array( 'chunks', 'imageData' ) ) ) );
		if ( $modern && in_array( 'data', $properties, true ) && ! valid_utf8( $bytes ) ) { $item->isEncodingProblem = true; }
		if ( in_array( 'imageData', $properties, true ) ) { $item->imageData = null; }
		if ( in_array( 'chunks', $properties, true ) ) {
			$chunk = array( 'blobId' => $id, 'offset' => 0, 'length' => $size, 'size' => $size, 'position' => 0, 'digest:sha-256' => base64_encode( hex2bin( $row['content_hash'] ) ) );
			$item->chunks = array( (object) array_intersect_key( $chunk, array_flip( $chunks ) ) );
		}
		$used += strlen( json_encode( $item, JSON_THROW_ON_ERROR ) );
		if ( $used > $limit ) { throw new MethodError( 'requestTooLarge' ); }
		$response->list[] = $item;
	}
	return $response;
}

function lookup_blobs( \stdClass $args, Context $context ) : \stdClass {
	$types = lookup_types();
	$requested = strings( $args->typeNames ?? null );
	$ids = strings( $args->ids ?? null );
	if ( count( $ids ) > server()->core_properties()->maxObjectsInGet ) { throw new MethodError( 'requestTooLarge' ); }
	foreach ( $requested as $type ) {
		if ( ! isset( $types[$type] ) || ! in_array( $types[$type][0], $context->using, true ) ) { throw new MethodError( 'unknownDataType' ); }
	}
	$list = array();
	foreach ( $ids as $input ) {
		$id = $context->resolve_id( $input );
		$visible = $requested && null !== $id && ! is_wp_error( Blobs\row( $args->accountId, $id ) );
		$matched = new \stdClass();
		foreach ( $requested as $type ) { $matched->{$type} = $visible ? ( $types[$type][1] )( $args->accountId, $id, $context->user_id ) : array(); }
		$list[] = (object) array( 'id' => $id ?? $input, 'matchedIds' => $matched );
	}
	return (object) array( 'accountId' => $args->accountId, 'list' => $list );
}

function store_bytes( string $account, int $user, string $bytes ) {
	$owner = Blobs\actor( $account, true, $user );
	if ( is_wp_error( $owner ) ) { return $owner; }
	if ( Blobs\max_size() < 1 || server()->core_properties()->maxConcurrentUpload < 1 ) { return Blobs\failure( 'Blob creation is disabled.' ); }
	$mime = Blobs\detect_allowed_blob_mime( $bytes, $user );
	if ( null === $mime ) { return Blobs\failure( 'Assembled blob media type is not allowed.', 415 ); }
	$place = Blobs\ready();
	if ( is_wp_error( $place ) ) { return $place; }
	$key = 'upload:' . $user;
	if ( ! Blobs\lock( $key ) ) { return Blobs\failure( 'Upload is busy.', 429 ); }
	$file = null;
	try {
		$file = Blobs\private_temp_file( 'jmap-compose' );
		if ( is_wp_error( $file ) ) { return $file; }
		if ( strlen( $bytes ) !== file_put_contents( $file, $bytes, LOCK_EX ) ) { return Blobs\failure( 'Blob staging failed.' ); }
		$check = apply_filters( 'axismundi_jmap_check_assembled_blob', true, $file, $mime, $account, $user );
		if ( true !== $check ) { return Blobs\failure( 'Composed blob was rejected.', 415 ); }
		return Blobs\store_staged( $account, $owner->get_identity_id(), $user, $place, $file, strlen( $bytes ), $mime, hash( 'sha256', $bytes ) );
	} finally {
		if ( is_string( $file ) && is_file( $file ) ) { wp_delete_file( $file ); }
		Blobs\unlock( $key );
	}
}

/** Verify draft consistency hints rather than trusting client-supplied metadata. */
function verify_data( \stdClass $input, string $bytes, int $size, ?int $position = null ) : void {
	foreach ( get_object_vars( $input ) as $key => $value ) {
		if ( 'size' === $key && null !== $value && $size !== $value ) { throw new \InvalidArgumentException(); }
		if ( 'position' === $key && null !== $value && $position !== $value ) { throw new \InvalidArgumentException(); }
		if ( str_starts_with( $key, 'digest:' ) ) {
			$wanted = digest( $bytes, substr( $key, 7 ) );
			if ( null !== $value && ( ! is_string( $value ) || ! hash_equals( $wanted, $value ) ) ) { throw new \InvalidArgumentException(); }
		}
	}
}

function mutate_blobs( \stdClass $args, Context $context ) : \stdClass {
	$modern = in_array( BLOB2, $context->using, true );
	$account = $args->accountId;
	$actor = account_actor( $account );
	if ( ! $actor || 'write' !== account_access( $actor, $context->user_id ) ) { throw new MethodError( 'forbidden' ); }
	if ( isset( $args->ifInState ) || ( ! $modern && ( isset( $args->update ) || isset( $args->destroy ) ) ) ) { throw new MethodError( 'invalidArguments' ); }
	$destroy = strings( $args->destroy ?? array() );
	$create = get_object_vars( $args->create ?? new \stdClass() );
	$created = new \stdClass(); $errors = new \stdClass(); $visiting = array();
	$invalid = static fn( string $field ) => (object) array( 'type' => 'invalidProperties', 'properties' => array( $field ) );
	$visit = static function ( string $key ) use ( &$visit, &$visiting, $create, $created, $errors, $context, $account, $modern, $invalid ): void {
		if ( isset( $created->{$key} ) || isset( $errors->{$key} ) ) { return; }
		if ( isset( $visiting[$key] ) ) {
			foreach ( array_slice( array_keys( $visiting ), $visiting[$key] ) as $member ) { $errors->{$member} = $invalid( 'data' ); }
			return;
		}
		$visiting[$key] = count( $visiting );
		$blob = $create[$key];
		$missing = array();
		try {
			if ( ! valid_id( $key ) || ! $blob instanceof \stdClass || ! is_array( $blob->data ?? null ) || ( isset( $blob->type ) && ! is_string( $blob->type ) )
				|| ( isset( $blob->noPersist ) && ! is_bool( $blob->noPersist ) ) ) { throw new \InvalidArgumentException(); }
			if ( count( $blob->data ) > MAX_SOURCES ) { throw new \LengthException(); }
			if ( $modern ) {
				foreach ( $blob->data as $source ) {
					$ref = $source->blobId ?? null;
					if ( is_string( $ref ) && str_starts_with( $ref, '#' ) && array_key_exists( substr( $ref, 1 ), $create ) ) { $visit( substr( $ref, 1 ) ); }
				}
			}
			if ( isset( $errors->{$key} ) ) { return; }
			$bytes = '';
			foreach ( $blob->data as $source ) {
				$size = null;
				$part = compose_bytes( array( $source ), static function ( string $ref, int $offset, ?int $length ) use ( $context, $account, &$missing, &$size ): string {
					$id = $context->resolve_id( $ref );
					$part = null === $id ? null : Blobs\read_range( $account, $id, $offset, $length, true );
					if ( null === $part || ( is_wp_error( $part ) && 404 === ( $part->get_error_data()['status'] ?? 0 ) ) ) {
						$missing[] = $id ?? $ref;
						return '';
					}
					if ( is_wp_error( $part ) ) { throw new \InvalidArgumentException(); }
					$size = $part['size'];
					return $part['bytes'];
				}, MAX_SOURCES, Blobs\max_size() - strlen( $bytes ) );
				if ( $modern && ! $missing ) { verify_data( $source, $part, $size ?? strlen( $part ), strlen( $bytes ) ); }
				$bytes .= $part;
			}
			if ( $missing ) {
				$errors->{$key} = $modern ? (object) array( 'type' => 'blobNotFound', 'notFound' => array_values( array_unique( $missing ) ) ) : $invalid( 'data' );
				return;
			}
			if ( $modern ) { verify_data( $blob, $bytes, strlen( $bytes ) ); }
			$result = store_bytes( $account, $context->user_id, $bytes );
			if ( is_wp_error( $result ) ) {
				$status = $result->get_error_data()['status'] ?? 500;
				$errors->{$key} = 415 === $status ? $invalid( 'data' ) : (object) array( 'type' => 'forbidden' );
				return;
			}
			$object = (object) array( 'id' => $result['blobId'], 'type' => $result['type'], 'size' => $result['size'] );
			if ( $modern ) { $object->expires = gmdate( 'Y-m-d\TH:i:s\Z', time() + DAY_IN_SECONDS ); }
			$created->{$key} = $object;
			$context->record_created_id( $key, $object->id );
		} catch ( \LengthException $e ) {
			$errors->{$key} = (object) array( 'type' => 'tooLarge' );
		} catch ( \InvalidArgumentException $e ) {
			$errors->{$key} = $invalid( 'data' );
		} finally {
			unset( $visiting[$key] );
		}
	};
	foreach ( array_keys( $create ) as $key ) { $visit( (string) $key ); }
	$response = (object) array( 'accountId' => $account, 'created' => (array) $created ? $created : null, 'notCreated' => (array) $errors ? $errors : null );
	if ( ! $modern ) { return $response; }
	$response->oldState = $response->newState = null;
	foreach ( array( 'updated', 'notUpdated', 'destroyed', 'notDestroyed' ) as $key ) { $response->{$key} = null; }
	foreach ( (array) ( $args->update ?? array() ) as $raw => $patch ) {
		$id = $context->resolve_id( (string) $raw );
		$entry = $id ? Blobs\row( $account, $id ) : null;
		$result = ! is_array( $entry ) ? null : touch_blob( $account, $id, $patch );
		if ( is_string( $result ) ) {
			$response->updated ??= new \stdClass();
			$response->updated->{$id} = (object) array( 'expires' => $result );
		} else {
			$response->notUpdated ??= new \stdClass();
			$response->notUpdated->{$raw} = null === $result ? (object) array( 'type' => 'notFound' ) : $invalid( 'expires' );
		}
	}
	foreach ( $destroy as $raw ) {
		$id = $context->resolve_id( $raw );
		$result = $id ? Blobs\remove( $account, $id ) : null;
		if ( true === $result ) { $response->destroyed[] = $id; }
		else {
			$status = is_wp_error( $result ) ? ( $result->get_error_data()['status'] ?? 500 ) : 404;
			$response->notDestroyed ??= new \stdClass();
			$response->notDestroyed->{$raw} = (object) array( 'type' => is_wp_error( $result ) && ! empty( $result->get_error_data()['referenced'] )
				? 'blobHasReference' : ( 404 === $status ? 'notFound' : 'forbidden' ) );
		}
	}
	return $response;
}

/** The site applies its own bounded lifetime rather than the requested timestamp. */
function touch_blob( string $account, string $id, $patch ) {
	if ( ! $patch instanceof \stdClass || array_diff( array_keys( get_object_vars( $patch ) ), array( 'expires' ) )
		|| ( isset( $patch->expires ) && ( ! is_string( $patch->expires ) || ! preg_match( '/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/D', $patch->expires ) ) ) ) { return false; }
	if ( ! Blobs\lock( $id ) ) { return false; }
	try {
		global $wpdb;
		$entry = Blobs\row( $account, $id );
		if ( ! is_array( $entry ) ) { return null; }
		$expires = time() + DAY_IN_SECONDS;
		$changed = $wpdb->update( Blobs\uploads_table(), array( 'expires_at' => gmdate( 'Y-m-d H:i:s', $expires ) ),
			array( 'blob_id' => $id, 'account_identity_id' => (int) $entry['access_account_id'], 'uploader_user_id' => get_current_user_id() ) );
		return false === $changed || ! isset( $entry['uploader_user_id'] ) ? false : gmdate( 'Y-m-d\TH:i:s\Z', $expires );
	} finally { Blobs\unlock( $id ); }
}
