<?php
/** RFC 8620 section 6.3 and internal cross-Account reference binding. */
namespace Axismundi\Jmap\Blobs;
defined( 'ABSPATH' ) || exit;

use Axismundi\Jmap\{Context, MethodError, Registry};
use const Axismundi\Jmap\CORE;
use function Axismundi\Jmap\valid_id;

/** A null kind/ref pair creates a temporary upload; a non-null pair pins a destination object. */
function copy_binding( string $source, string $destination, string $id, ?string $kind = null, ?string $ref = null ) {
	if ( ( null === $kind ) !== ( null === $ref ) || ( null !== $kind
		&& ( ! preg_match( '/\A[A-Za-z][A-Za-z0-9_-]{0,63}\z/D', $kind ) || '' === $ref || strlen( $ref ) > 191 || preg_match( '/[^\x20-\x7e]/', $ref ) ) ) ) {
		return failure( 'Invalid destination reference.', 400 );
	}
	if ( ! valid_blob_id( $id ) ) { return failure( 'Blob not found.', 404 ); }
	$owner = actor( $destination, true );
	if ( is_wp_error( $owner ) ) { return $owner; }
	return with_account_quota_lock(
		$owner->get_identity_id(),
		static fn() => copy_binding_locked( $source, $destination, $id, $kind, $ref )
	);
}

function copy_binding_locked( string $source, string $destination, string $id, ?string $kind, ?string $ref ) {
	if ( ! lock( $id ) ) { return failure( 'Blob is busy.', 409 ); }
	try {
		global $wpdb;
		$owner = actor( $destination, true );
		if ( is_wp_error( $owner ) ) { return $owner; }
		$entry = row( $source, $id );
		if ( is_wp_error( $entry ) ) { return $entry; }
		$account = $owner->get_identity_id();
		if ( null !== $kind ) {
			$ok = $wpdb->query( $wpdb->prepare(
				'INSERT INTO %i (blob_id,account_identity_id,owner_kind,owner_ref) VALUES (%s,%d,%s,%s) ON DUPLICATE KEY UPDATE owner_ref=owner_ref',
				refs_table(), $id, $account, $kind, $ref
			) );
		} else {
			// Keep existing destination object ACLs authoritative over downloads.
			$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE account_identity_id=%d AND blob_id=%s', refs_table(), $account, $id ) );
			if ( null === $count || $wpdb->last_error ) { return failure( 'Destination references could not be checked.' ); }
			if ( (int) $count && is_wp_error( row( $destination, $id ) ) ) { return failure( 'Destination blob is not available to this user.', 403 ); }
			$ok = $wpdb->query( $wpdb->prepare(
				'INSERT INTO %i (blob_id,account_identity_id,uploader_user_id,size,content_type,created_at,expires_at)
				VALUES (%s,%d,%d,%d,%s,UTC_TIMESTAMP(),UTC_TIMESTAMP()+INTERVAL 1 DAY)
				ON DUPLICATE KEY UPDATE expires_at=VALUES(expires_at),content_type=VALUES(content_type)',
				uploads_table(), $id, $account, get_current_user_id(), (int) $entry['size'], $entry['content_type']
			) );
		}
		return false === $ok ? failure( 'Destination blob binding could not be saved.' ) : true;
	} finally { unlock( $id ); }
}

function copy_method( \stdClass $args, Context $context ) : \stdClass {
	$source = $args->fromAccountId ?? null;
	$destination = $args->accountId ?? null;
	if ( ! valid_id( $source ) || ! valid_id( $destination ) || ! is_array( $args->blobIds ?? null ) ) { throw new MethodError( 'invalidArguments' ); }
	$ids = array();
	foreach ( $args->blobIds as $input ) {
		if ( ! is_string( $input ) || ! valid_id( ltrim( $input, '#' ) ) ) { throw new MethodError( 'invalidArguments' ); }
		$ids[$input] = $context->resolve_id( $input );
	}
	if ( is_wp_error( actor( $source, false, $context->user_id ) ) ) { throw new MethodError( 'fromAccountNotFound' ); }
	// Blob/copy is not Account-bound, so dispatch applies no role ceiling: copying reads the source like a
	// download and stores into the destination like an upload.
	if ( \Axismundi\Jmap\entitlement_ready() ) {
		$registry = \Axismundi\Jmap\runtime_registry();
		$from = \Axismundi\Jmap\account_actor( $source );
		$to = \Axismundi\Jmap\account_actor( $destination );
		if ( ! $from || ! $to || ! \Axismundi\Jmap\user_account_allows( $context->user_id, $from, 'jmapBlobDownload', $registry )
			|| ! \Axismundi\Jmap\user_account_allows( $context->user_id, $to, 'jmapBlobUpload', $registry ) ) {
			throw new MethodError( 'forbidden', 'The Account does not allow this copy.' );
		}
	}
	$copied = new \stdClass();
	$errors = new \stdClass();
	foreach ( $ids as $input => $id ) {
		$result = null === $id ? failure( 'Blob not found.', 404 ) : copy_binding( $source, $destination, $id );
		if ( true === $result ) { $copied->{$id} = $id; }
		else {
			$status = $result->get_error_data()['status'] ?? 503;
			$errors->{$id ?? $input} = (object) array( 'type' => 404 === $status ? 'notFound' : 'forbidden' );
		}
	}
	return (object) array( 'fromAccountId' => $source, 'accountId' => $destination,
		'copied' => (array) $copied ? $copied : null, 'notCopied' => (array) $errors ? $errors : null );
}

add_action( 'axismundi_jmap_register', static function ( Registry $registry ) : void {
	if ( SCHEMA_VERSION === get_option( 'ax_jmap_blob_version' ) ) {
		$registry->register_method( 'Blob/copy', CORE, __NAMESPACE__ . '\\copy_method' );
	}
} );
