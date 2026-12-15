<?php
/** wp eval-file as the web server user; private filesystem and disposable Accounts. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }
require_once dirname( __DIR__ ) . '/modules/blobext/runtime.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
use Axismundi\Jmap\{Blobs, BlobExt, RequestError};
use const Axismundi\Jmap\{CORE, BlobExt\BLOB, BlobExt\BLOB2};
use function Axismundi\Jmap\{execute_json, server, delegates_table};
global $wpdb;

$count = 0;
$check = static function ( bool $ok, string $label ) use ( &$count ): void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	++$count; echo "PASS $label\n";
};
$initial = get_current_user_id();
$options = array( 'ax_jmap_blob_backend', 'ax_jmap_blob_root', 'ax_jmap_blob_verified' );
$old = array();
foreach ( $options as $key ) { $old[$key] = get_option( $key, null ); }
$root = Blobs\private_temp_dir();
if ( is_wp_error( $root ) ) { throw new RuntimeException( $root->get_error_message() ); }
$root .= '/methods-' . wp_generate_uuid4();
$users = $ids = array(); $owner = $copy_owner = 0;
try {
	update_option( 'ax_jmap_blob_backend', 'fs', false );
	update_option( 'ax_jmap_blob_root', $root, false );
	foreach ( array( 'writer', 'reader' ) as $label ) {
		$user = wp_insert_user( array( 'user_login' => $label . wp_generate_password( 9, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
		if ( ! is_int( $user ) ) { throw new RuntimeException( 'Cannot create user.' ); }
		$users[] = $user;
	}
	wp_set_current_user( $users[0] );
	$actor = axismundi_actors_create_local( array( 'actor_author' => $users[0] ) );
	$check( $actor instanceof Axismundi_Actor, 'Authored Account fixture created' );
	$owner = $actor->get_identity_id();
	$account = \Axismundi\Jmap\account_id_for_actor( (int) $owner );
	$send = static function ( $using, ...$calls ) use ( $account ) {
		$wire = array();
		foreach ( $calls as $i => [ $name, $args ] ) { $wire[] = array( 'Blob/' . $name, (object) ( $args + array( 'accountId' => $account ) ), (string) $i ); }
		return execute_json( json_encode( array( 'using' => array_merge( array( CORE ), (array) $using ), 'methodCalls' => $wire ), JSON_THROW_ON_ERROR ) )->methodResponses;
	};
	$text = 'JMAP range ' . wp_generate_uuid4();
	$result = $send( BLOB, array( 'upload', array( 'create' => (object) array( 'source' => array( 'data' => array( array( 'data:asText' => $text ) ) ) ) ) ),
		array( 'get', array( 'ids' => array( '#source' ), 'offset' => 5, 'length' => 5, 'properties' => array( 'data:asText', 'digest:sha-256', 'size' ) ) ) );
	$blob = $result[0][1]->created->source ?? null;
	$check( isset( $blob->id ), 'RFC 9404 upload creates a blob: ' . wp_json_encode( $result[0][1] ) );
	$ids[] = $blob->id;
	$item = $result[1][1]->list[0] ?? new stdClass();
	$check( 'range' === ( $item->{'data:asText'} ?? null ) && strlen( $text ) === ( $item->size ?? null )
		&& BlobExt\digest( 'range', 'sha-256' ) === ( $item->{'digest:sha-256'} ?? null ), 'RFC get resolves creation ID and reports ranged data and digest' );
	$copy_actor = axismundi_actors_create_local( array( 'actor_author' => $users[1] ) );
	$check( $copy_actor instanceof Axismundi_Actor, 'Create independent Blob/copy destination' );
	$copy_owner = $copy_actor->get_identity_id();
	$destination = \Axismundi\Jmap\account_id_for_actor( (int) $copy_owner );
	$wpdb->insert( delegates_table(), array( 'account_id' => $copy_owner, 'user_id' => $users[0], 'rights' => 'read' ) );
	$copy = static function ( string $from, string $to, string $id ): object {
		return execute_json( wp_json_encode( array( 'using' => array( CORE ), 'methodCalls' => array(
			array( 'Blob/copy', (object) array( 'fromAccountId' => $from, 'accountId' => $to, 'blobIds' => array( $id ) ), 'a' ),
		) ) ) )->methodResponses[0][1];
	};
	$check( 'forbidden' === $copy( $account, $destination, $blob->id )->notCopied->{$blob->id}->type, 'Read-only destination cannot copy' );
	$check( is_wp_error( Blobs\row( $destination, $blob->id ) ), 'Content address alone grants no destination access' );
	$wpdb->update( delegates_table(), array( 'rights' => 'write' ), array( 'account_id' => $copy_owner, 'user_id' => $users[0] ) );
	$check( true === Blobs\copy_binding( $account, $destination, $blob->id, 'Audit', 'copy' )
		&& is_wp_error( Blobs\row( $destination, $blob->id ) ), 'Reference-only copy creates no general upload access' );
	$check( true === Blobs\reference( $destination, $blob->id, 'Audit', 'copy', false ), 'Caller can roll back destination reference' );
	$result_copy = $copy( $account, $destination, $blob->id );
	$check( $blob->id === $result_copy->copied->{$blob->id} && $text === Blobs\read_range( $destination, $blob->id )['bytes'], 'Core Blob/copy reuses the ID and grants a readable upload' );
	$wpdb->update( Blobs\uploads_table(), array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 120 ) ), array( 'account_identity_id' => $copy_owner, 'blob_id' => $blob->id ) );
	Blobs\expire();
	$check( is_wp_error( Blobs\row( $destination, $blob->id ) ) && is_array( Blobs\row( $account, $blob->id ) ), 'Destination expiry preserves the source upload' );
	wp_set_current_user( $users[1] );
	$check( 'fromAccountNotFound' === $copy( $account, $destination, $blob->id )->type, 'Inaccessible source Account cannot be probed by Blob/copy' );
	wp_set_current_user( $users[0] );
	$modern = $send( BLOB2, array( 'set', array( 'create' => (object) array(
		'reordered' => array( 'data' => array( array( 'blobId' => '#later', 'offset' => 0, 'length' => 5 ), array( 'data:asText' => ' range' ) ) ),
		'later' => array( 'data' => array( array( 'data:asText' => 'later ' . wp_generate_uuid4() ) ) ),
		'cycle1' => array( 'data' => array( array( 'blobId' => '#cycle2' ) ) ),
		'cycle2' => array( 'data' => array( array( 'blobId' => '#cycle1' ) ) ),
		'opaque' => array( 'data' => array( array( 'data:asBase64' => base64_encode( "\0\xff\x04\xf0" ) ) ) ),
		'digest' => array( 'data' => array( array( 'data:asText' => 'nope' ) ), 'digest:sha-256' => 'mismatch' ),
	) ) ) )[0][1];
	foreach ( (array) ( $modern->created ?? array() ) as $blob2 ) { $ids[] = $blob2->id; }
	$check( isset( $modern->created->reordered->expires, $modern->created->later->id ), 'Blob/set follows forward dependencies and returns expiry' );
	$check( 'invalidProperties' === $modern->notCreated->cycle1->type && 'invalidProperties' === $modern->notCreated->cycle2->type, 'Every cycle member is rejected' );
	$check( 'invalidProperties' === $modern->notCreated->opaque->type && 'invalidProperties' === $modern->notCreated->digest->type, 'Opaque MIME and mismatched digest fail closed' );
	$free_id = $modern->created->reordered->id;
	$freed = $send( BLOB2, array( 'set', array( 'destroy' => array( $free_id ) ) ) )[0][1];
	$check( array( $free_id ) === $freed->destroyed && is_wp_error( Blobs\row( $account, $free_id ) ), 'Blob/set destroys an unreferenced upload' );
	$touch = $send( BLOB2, array( 'set', array( 'update' => (object) array( $blob->id => (object) array( 'expires' => '2028-01-01T00:00:00Z' ) ) ) ) )[0][1];
	$check( isset( $touch->updated->{$blob->id}->expires ), 'Blob/set touch reports the applied expiry' );
	$check( true === Blobs\reference( $account, $blob->id, 'Audit', 'fixture' ), 'Pin the created blob' );
	$readable = static fn() => true;
	add_filter( 'axismundi_jmap_blob_reference_readable', $readable );
	try {
		$destroy = $send( BLOB2, array( 'set', array( 'destroy' => array( $blob->id ) ) ) )[0][1];
		$check( 'blobHasReference' === ( $destroy->notDestroyed->{$blob->id}->type ?? null ), 'Blob/set cannot destroy referenced data' );
		$wpdb->insert( delegates_table(), array( 'account_id' => $owner, 'user_id' => $users[1], 'rights' => 'read' ) );
		wp_set_current_user( $users[1] );
		$read = $send( BLOB2, array( 'get', array( 'ids' => array( $blob->id ) ) ), array( 'set', array() ) );
		$upload = $send( BLOB, array( 'upload', array() ) );
		$check( $text === ( $read[0][1]->list[0]->{'data:asText'} ?? null ) && 'forbidden' === $read[1][1]->type
			&& 'forbidden' === $upload[0][1]->type, 'Read delegation can get visible data but not upload or set' );
	} finally { remove_filter( 'axismundi_jmap_blob_reference_readable', $readable ); }
	$unknown = $send( BLOB, array( 'lookup', array( 'typeNames' => array( 'UnregisteredAuditType' ), 'ids' => array( $blob->id ) ) ) );
	$check( 'unknownDataType' === $unknown[0][1]->type, 'Lookup rejects an unregistered type' );
	try { $send( array( BLOB, BLOB2 ), array( 'get', array( 'ids' => array( $blob->id ) ) ) ); throw new RuntimeException( 'Both URNs were accepted.' ); }
	catch ( RequestError $error ) { $check( 'unknownCapability' === $error->type, 'Mutually exclusive capabilities reject the whole request' ); }
	$caps = server()->accounts()->accounts->{$account}->accountCapabilities;
	$session = server()->session( (object) array( 'apiUrl' => 'https://example.test/jmap',
		'uploadUrl' => 'https://example.test/upload/{accountId}', 'downloadUrl' => 'https://example.test/{accountId}/{blobId}/{name}?type={type}',
		'eventSourceUrl' => 'https://example.test/events?types={types}&closeafter={closeafter}&ping={ping}' ) );
	$check( '{}' === wp_json_encode( $session->capabilities->{BLOB} ) && '{}' === wp_json_encode( $session->capabilities->{BLOB2} ), 'Production Session advertises both registered Blob URNs' );
	$check( array_keys( BlobExt\DIGESTS ) === $caps->{BLOB}->supportedDigestAlgorithms
		&& array_keys( BlobExt\lookup_types() ) === $caps->{BLOB2}->supportedTypeNames, 'Session advertises only registered digests and lookup types' );
} finally {
	foreach ( $ids as $id ) {
		$wpdb->delete( Blobs\refs_table(), array( 'blob_id' => $id ) );
		$wpdb->delete( Blobs\uploads_table(), array( 'blob_id' => $id ) );
		Blobs\delete_unreferenced( array( 'blob_id' => $id ) );
	}
	foreach ( $old as $key => $value ) {
		if ( null === $value ) { delete_option( $key ); } else { update_option( $key, $value ); }
	}
	wp_set_current_user( $initial );
	if ( $owner ) { axismundi_actors_set_status( $owner, 'tombstone' ); }
	if ( $copy_owner ) { axismundi_actors_set_status( $copy_owner, 'tombstone' ); }
	foreach ( $users as $user ) { wp_delete_user( $user ); }
	foreach ( glob( $root . '/*', GLOB_ONLYDIR ) ?: array() as $shard ) { @rmdir( $shard ); }
	@rmdir( $root );
}
echo "PASS $count Blob method checks\n";
