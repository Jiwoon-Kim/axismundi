<?php
/** wp eval-file as UID 33:33. Disposable local Accounts and private bytes. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }
require_once dirname( __DIR__ ) . '/axismundi-jmap-filenode.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
use Axismundi\Jmap\{Blobs, BlobExt, FileNode};
use const Axismundi\Jmap\{CORE, BlobExt\BLOB, FileNode\CAPABILITY};
global $wpdb;
$count = 0;
$check = static function ( bool $ok, string $label ) use ( &$count ): void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	++$count;
	echo "PASS $label\n";
};
$owner = get_current_user_id();
$users = $actors = $blobs = array();
$dir = Blobs\private_temp_dir();
if ( is_wp_error( $dir ) ) { throw new RuntimeException( $dir->get_error_message() ); }
$options = array( 'ax_jmap_blob_backend' => 'fs', 'ax_jmap_blob_root' => $dir . '/filenode-' . wp_generate_uuid4(),
	'ax_jmap_filenode_preview' => '1' );
$storage_keys = array( 'ax_jmap_blob_backend', 'ax_jmap_blob_root', 'ax_jmap_blob_verified' );
$storage_options = static fn() => array_map( static fn( $key ) => get_option( $key, null ), $storage_keys );
$original_storage = $storage_options();
$filters = array();
foreach ( $options as $key => $value ) {
	$filters[$key] = static fn() => $value;
	add_filter( 'pre_option_' . $key, $filters[$key] );
}
$send = static function ( array ...$calls ) : array {
	$request = array( 'using' => array( CORE, BLOB, CAPABILITY ), 'methodCalls' => array() );
	foreach ( $calls as $i => [ $method, $args ] ) { $request['methodCalls'][] = array( $method, (object) $args, (string) $i ); }
	return \Axismundi\Jmap\execute_json( json_encode( $request, JSON_THROW_ON_ERROR ) )->methodResponses;
};
$call = static fn( string $method, string $account, array $args = array() ) => $send( array( $method, $args + array( 'accountId' => $account ) ) )[0][1];
$folder = static fn( string $name, ?string $parent = null ) => array( '@type' => 'Directory', 'name' => $name, 'parentId' => $parent );
$file = static fn( string $name, string $blob, ?string $parent = null ) => array( '@type' => 'File', 'name' => $name, 'blobId' => $blob, 'parentId' => $parent );
$ref_count = static fn( int $identity, string $blob ) => (int) $wpdb->get_var( $wpdb->prepare(
	'SELECT COUNT(*) FROM %i WHERE account_identity_id=%d AND blob_id=%s AND owner_kind=%s', Blobs\refs_table(), $identity, $blob, 'FileNode'
) );
try {
	FileNode\maybe_install();
	foreach ( array( 'source', 'target', 'outside' ) as $label ) {
		$user = wp_insert_user( array( 'user_login' => $label . wp_generate_password( 10, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
		if ( ! is_int( $user ) ) { throw new RuntimeException( 'User fixture failed.' ); }
		$users[] = $user;
		wp_set_current_user( $user );
		$actor = axismundi_actors_create_local( array( 'actor_author' => $user ) );
		if ( ! $actor instanceof Axismundi_Actor ) { throw new RuntimeException( 'Actor fixture failed.' ); }
		$actors[] = $actor->get_identity_id();
	}
	list( $a, $b, $c ) = array_map( static fn( $id ) => \Axismundi\Jmap\account_id_for_actor( (int) $id ), $actors );
	wp_set_current_user( $users[0] );
	$bytes = 'FileNode preview audit ' . wp_generate_uuid4();
	$before = $call( 'FileNode/query', $a );
	$wire = $send(
		array( 'Blob/upload', array( 'accountId' => $a, 'create' => (object) array( 'blob' => array( 'data' => array( array( 'data:asText' => $bytes ) ) ) ) ) ),
		array( 'FileNode/set', array( 'accountId' => $a, 'ifInState' => 's0', 'create' => (object) array( 'file' => $file( 'a.txt', '#blob', '#dir' ), 'dir' => $folder( 'Parent' ) ) ) )
	);
	$blob = $wire[0][1]->created->blob->id ?? null;
	if ( $blob ) { $blobs[] = $blob; }
	$created = $wire[1][1];
	$check( isset( $created->created->file->id, $created->created->dir->id ) && $blob, 'Blob and forward parent creation IDs: ' . wp_json_encode( $created ) );
	$id = $created->created->file->id; $parent = $created->created->dir->id;
	$get = $call( 'FileNode/get', $a, array( 'ids' => array( $id ) ) );
	$check( $blob === $get->list[0]->blobId && strlen( $bytes ) === $get->list[0]->size && $parent === $get->list[0]->parentId
		&& 'application/octet-stream' === $get->list[0]->mediaType && $bytes === Blobs\read_range( $a, $blob )['bytes'], 'Node get and download agree with uploaded bytes' );
	$verified = get_option( 'ax_jmap_blob_verified' );
	$verified['checked_at'] = time() - 601;
	$stale = static fn() => $verified;
	add_filter( 'pre_option_ax_jmap_blob_verified', $stale );
	ob_start();
	try { Blobs\Admin\storage_status(); }
	finally {
		$status = ob_get_clean();
		remove_filter( 'pre_option_ax_jmap_blob_verified', $stale );
	}
	$check( str_contains( $status, 'Last verified:' ) && str_contains( $status, 'checked again on next use' )
		&& ! Blobs\verification_fresh( Blobs\location(), $verified ), 'Expired verification is shown as history without bypassing revalidation' );
	$check( 'stateMismatch' === $call( 'FileNode/set', $a, array( 'ifInState' => 's0' ) )->type, 'Stale state cannot write' );
	$duplicate = array( 'create' => (object) array( 'test' => $file( 'a.txt', $blob, $parent ) ) );
	$exists = $call( 'FileNode/set', $a, $duplicate );
	$check( 'alreadyExists' === $exists->notCreated->test->type && $id === $exists->notCreated->test->existingId, 'Duplicate returns existingId' );
	$renamed = $call( 'FileNode/set', $a, $duplicate + array( 'onExists' => 'rename' ) );
	$check( 'a (2).txt' === $renamed->created->test->name && 2 === $ref_count( $actors[0], $blob ), 'Rename preserves extension and pins shared content twice' );
	$check( 'invalidProperties' === $call( 'FileNode/set', $a, array( 'create' => (object) array( 'bad' => $folder( 'bad/name' ) ) ) )->notCreated->bad->type
		&& 'invalidProperties' === $call( 'FileNode/set', $a, array( 'create' => (object) array( 'long' => $folder( str_repeat( 'a', 256 ) ) ) ) )->notCreated->long->type, 'Invalid characters and lengths rejected' );
	$child = $call( 'FileNode/set', $a, array( 'create' => (object) array( 'child' => $folder( 'Child', $parent ) ) ) )->created->child->id;
	$edit = static fn( $key, $data ) => array( 'update' => (object) array( $key => $data ) );
	$check( 'invalidProperties' === $call( 'FileNode/set', $a, $edit( $parent, array( 'parentId' => $child ) ) )->notUpdated->{$parent}->type
		&& 'invalidProperties' === $call( 'FileNode/set', $a, $edit( $id, array( '@type' => 'Directory' ) ) )->notUpdated->{$id}->type, 'Cycles and type changes rejected' );
	$check( 'moved.txt' === $call( 'FileNode/set', $a, $edit( $id, array( 'parentId' => $child, 'name' => 'moved.txt' ) ) )->updated->{$id}->name, 'File can move and rename' );
	$deep = array(); $last = null;
	for ( $i = 0; $i <= FileNode\MAX_DEPTH + 1; ++$i ) { $deep['d' . $i] = $folder( 'Depth', $last ); $last = '#d' . $i; }
	$over = 'd' . ( FileNode\MAX_DEPTH + 1 );
	$check( 'invalidProperties' === $call( 'FileNode/set', $a, array( 'create' => (object) $deep ) )->notCreated->{$over}->type, 'Maximum depth enforced' );
	FileNode\write_node( $a, 'special', $folder( 'Special' ) + array( 'role' => 'trash' ) );
	$check( 'forbidden' === $call( 'FileNode/set', $a, $edit( 'special', array( 'name' => 'Other' ) ) )->notUpdated->special->type
		&& 'forbidden' === $call( 'FileNode/set', $a, array( 'destroy' => array( 'special' ) ) )->notDestroyed->special->type, 'Role Directory cannot be renamed or deleted' );
	$copy = static fn( string $from, string $key, string $name ) => array( 'fromAccountId' => $from, 'create' => (object) array( 'copy' => array( 'id' => $key, 'name' => $name ) ) );
	$same = $call( 'FileNode/copy', $a, $copy( $a, $id, 'same.txt' ) );
	$check( isset( $same->created->copy->id ) && 3 === $ref_count( $actors[0], $blob ), 'Same Account copy creates a distinct node and reference' );
	$wpdb->insert( \Axismundi\Jmap\delegates_table(), array( 'account_id' => $actors[1], 'user_id' => $users[0], 'rights' => 'read' ) );
	$check( 'forbidden' === $call( 'FileNode/copy', $b, $copy( $a, $id, 'denied.txt' ) )->type, 'Read destination cannot copy' );
	$wpdb->update( \Axismundi\Jmap\delegates_table(), array( 'rights' => 'write' ), array( 'account_id' => $actors[1], 'user_id' => $users[0] ) );
	$failed_at = false;
	$fail = static function ( string $sql ) use ( &$failed_at, $ref_count, $actors, $blob ) : string {
		if ( str_starts_with( $sql, 'INSERT INTO `' . FileNode\table( 'nodes' ) . '`' ) && str_contains( $sql, 'failure-sentinel.txt' ) ) {
			$failed_at = 1 === $ref_count( $actors[1], $blob );
			return 'SELECT * FROM filenode_audit_nonexistent_table';
		}
		return $sql;
	};
	add_filter( 'query', $fail );
	$quiet = $wpdb->suppress_errors( true );
	try { $failure = $call( 'FileNode/copy', $b, $copy( $a, $id, 'failure-sentinel.txt' ) ); }
	finally {
		remove_filter( 'query', $fail );
		$wpdb->suppress_errors( $quiet );
	}
	$check( isset( $failure->type ) && $failed_at && 0 === $ref_count( $actors[1], $blob ) && ! FileNode\nodes( $b ) && 0 === FileNode\clock( $b ), 'Injected node write failure rolls back the new reference, node and state' );
	$cross = $call( 'FileNode/copy', $b, $copy( $a, $parent, 'Across' ) );
	$check( isset( $cross->created->copy->id ) && 2 === $ref_count( $actors[1], $blob ) && $bytes === Blobs\read_range( $b, $blob )['bytes']
		&& 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE account_identity_id=%d', Blobs\uploads_table(), $actors[1] ) ), 'Cross-Account subtree copy pins the same bytes without temporary uploads' );
	$check( isset( $call( 'FileNode/changes', $a, array( 'sinceState' => 's0' ) )->created[0] )
		&& isset( $call( 'FileNode/queryChanges', $a, array( 'sinceQueryState' => $before->queryState ) )->added[0] ), 'Writes feed changes and queryChanges' );
	$move = $send( array( 'FileNode/copy', $copy( $a, $same->created->copy->id, 'Transferred' ) + array( 'accountId' => $b, 'onSuccessDestroyOriginal' => true ) ) );
	$check( isset( $move[0][1]->created->copy->id ) && $move[1][1]->destroyed === array( $same->created->copy->id ), 'Successful copy schedules ordinary source destruction' );
	wp_set_current_user( $users[1] );
	$check( 'fromAccountNotFound' === $call( 'FileNode/copy', $b, $copy( $a, $id, 'inaccessible.txt' ) )->type, 'Source outside Session cannot be copied' );
	$wpdb->insert( \Axismundi\Jmap\delegates_table(), array( 'account_id' => $actors[0], 'user_id' => $users[1], 'rights' => 'read' ) );
	$lookup = $call( 'Blob/lookup', $a, array( 'typeNames' => array( 'FileNode' ), 'ids' => array( $blob ) ) );
	$check( count( $lookup->list[0]->matchedIds->FileNode ) === 2 && isset( $call( 'FileNode/get', $a, array( 'ids' => array( $id ) ) )->list[0] )
		&& 'forbidden' === $call( 'FileNode/set', $a )->type && 'forbidden' === $call( 'FileNode/copy', $a, $copy( $a, $id, 'no.txt' ) )->type, 'Read delegate can get and look up, not set or copy into the Account' );
	wp_set_current_user( $users[2] );
	$check( 'accountNotFound' === $call( 'Blob/lookup', $a, array( 'typeNames' => array( 'FileNode' ), 'ids' => array( $blob ) ) )->type, 'Outsider cannot look up FileNode references' );
	wp_set_current_user( $users[0] );
	$check( 'nodeHasChildren' === $call( 'FileNode/set', $a, array( 'destroy' => array( $parent ) ) )->notDestroyed->{$parent}->type, 'Nonrecursive deletion refuses children' );
	$deleted = $call( 'FileNode/set', $a, array( 'destroy' => array( $parent ), 'onDestroyRemoveChildren' => true ) );
	$check( 4 === count( $deleted->destroyed ) && 0 === $ref_count( $actors[0], $blob ) && is_array( Blobs\row( $a, $blob ) )
		&& 3 === $ref_count( $actors[1], $blob ), 'Recursive deletion releases references and keeps the upload grace period and foreign references' );
	$transferred = $move[0][1]->created->copy->id;
	$replaced = $call( 'FileNode/set', $b, array( 'onExists' => 'replace',
		'create' => (object) array( 'new' => $file( 'Transferred', $blob ) ) ) );
	$check( isset( $replaced->created->new->id ) && array( $transferred ) === $replaced->destroyed
		&& 3 === $ref_count( $actors[1], $blob ), 'Replacement reports destroyed node and retains same-content references' );
	$new_bytes = 'Replacement bytes ' . wp_generate_uuid4();
	$uploaded = $call( 'Blob/upload', $b, array( 'create' => (object) array( 'new' => array( 'data' => array( array( 'data:asText' => $new_bytes ) ) ) ) ) );
	$new_blob = $uploaded->created->new->id;
	$blobs[] = $new_blob;
	$node = $replaced->created->new->id;
	$changed = $call( 'FileNode/set', $b, $edit( $node, array( 'blobId' => $new_blob, 'mediaType' => 'text/plain', 'executable' => true ) ) );
	$get = $call( 'FileNode/get', $b, array( 'ids' => array( $node ) ) )->list[0];
	$check( isset( $changed->updated->{$node} ) && $new_blob === $get->blobId && 'text/plain' === $get->mediaType && $get->executable
		&& 2 === $ref_count( $actors[1], $blob ) && 1 === $ref_count( $actors[1], $new_blob ), 'Blob and metadata replacement swaps the reference' );
} finally {
	try {
		foreach ( $actors as $id ) {
			foreach ( array( 'nodes', 'state', 'changes', 'shares' ) as $table ) { $wpdb->delete( FileNode\table( $table ), array( 'account_id' => \Axismundi\Jmap\account_id_for_actor( (int) $id ) ) ); }
			$wpdb->delete( Blobs\refs_table(), array( 'account_identity_id' => $id, 'owner_kind' => 'FileNode' ) );
			axismundi_actors_set_status( $id, 'tombstone' );
		}
		foreach ( $blobs as $blob ) {
			$wpdb->update( Blobs\uploads_table(), array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'blob_id' => $blob ) );
		}
		if ( $blobs ) { Blobs\expire(); }
		wp_set_current_user( $owner );
		foreach ( $users as $user ) { wp_delete_user( $user ); }
	} finally {
		foreach ( $filters as $key => $filter ) { remove_filter( 'pre_option_' . $key, $filter ); }
		foreach ( $storage_keys as $index => $key ) {
			$value = $original_storage[$index];
			if ( null === $value ) { delete_option( $key ); }
			else { update_option( $key, $value, false ); }
		}
	}
}
$check( $original_storage === $storage_options(), 'Backend, root and verification record restored after the audit' );
echo "PASS $count FileNode write checks\n";
