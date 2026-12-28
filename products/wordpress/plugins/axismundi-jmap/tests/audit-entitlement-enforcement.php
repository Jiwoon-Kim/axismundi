<?php
/**
 * The Account role ceiling is enforced on every live path once the role store is installed:
 * Session advertising, method dispatch (per verb a /set call carries) and the upload/download routes.
 * Needs the FileNode plugin. wp eval-file as UID 33:33 (blob temp files). Disposable user, Actor and bytes;
 * each denial is an Account override that is removed again, so the fixture ends as it started.
 */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }
require_once ABSPATH . 'wp-admin/includes/user.php';
use Axismundi\Jmap\Blobs;
use Axismundi\Jmap\FileNode;
use const Axismundi\Jmap\{CORE, BlobExt\BLOB};
use function Axismundi\Jmap\{account_id_for_actor, account_permissions_table, accounts_table, entitlement_ready, runtime_registry, server};

if ( ! entitlement_ready() ) { throw new RuntimeException( 'Install the role store first (migrate_entitlement_store()).' ); }
if ( ! defined( 'Axismundi\\Jmap\\FileNode\\CAPABILITY' ) ) { throw new RuntimeException( 'The FileNode plugin is required.' ); }
$filenode = FileNode\CAPABILITY;
global $wpdb;
$count = 0;
$check = static function ( bool $ok, string $label ) use ( &$count ) : void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	++$count;
	echo "PASS $label\n";
};
$initial = get_current_user_id();
$user = $actor_id = $other = $other_actor = null;
$blobs = array();
$dir = Blobs\private_temp_dir();
if ( is_wp_error( $dir ) ) { throw new RuntimeException( $dir->get_error_message() ); }
$options = array( 'ax_jmap_blob_backend' => 'fs', 'ax_jmap_blob_root' => $dir . '/entitlement-enforcement-' . wp_generate_uuid4() );
$filters = array();
foreach ( $options as $key => $value ) {
	$filters[ $key ] = static fn() => $value;
	add_filter( 'pre_option_' . $key, $filters[ $key ] );
}
$call = static function ( string $method, string $account, array $args = array() ) use ( $filenode ) {
	$request = array( 'using' => array( CORE, BLOB, $filenode ), 'methodCalls' => array( array( $method, (object) ( $args + array( 'accountId' => $account ) ), 'c' ) ) );
	$response = \Axismundi\Jmap\execute_json( json_encode( $request, JSON_THROW_ON_ERROR ) )->methodResponses[0];
	return 'error' === $response[0] ? (object) array( 'error' => $response[1]->type ) : $response[1];
};
$route = static function ( string $method, string $path, string $body = '' ) : int {
	$request = new WP_REST_Request( $method, '/' . \Axismundi\Jmap\Http\REST_NAMESPACE . $path );
	$request->set_query_params( array( 'name' => 'f.txt', 'type' => 'text/plain', '_wpnonce' => wp_create_nonce( 'wp_rest' ) ) );
	if ( '' !== $body ) { $request->set_body( $body ); $request->set_header( 'Content-Type', 'text/plain' ); }
	$response = rest_do_request( $request );
	$streams = $GLOBALS['ax_jmap_blob_streams'] ?? null;
	if ( $streams instanceof WeakMap && isset( $streams[ $response ] ) ) {
		if ( $streams[ $response ]['temporary'] && is_file( $streams[ $response ]['file'] ) ) { wp_delete_file( $streams[ $response ]['file'] ); }
		unset( $streams[ $response ] );
	}
	return $response->get_status();
};
$deny = static function ( array $permissions ) use ( &$actor_id, $wpdb ) : void {
	$wpdb->update( accounts_table(), array( 'permissions_mode' => 'merge' ), array( 'actor_id' => $actor_id ) );
	foreach ( $permissions as $permission ) {
		$wpdb->replace( account_permissions_table(), array( 'account_id' => $actor_id, 'permission' => $permission, 'effect' => 'deny' ) );
	}
	// Every ceiling write announces itself (the contract of account_ceiling_changed()).
	\Axismundi\Jmap\account_ceiling_changed( $actor_id );
};
$restore = static function () use ( &$actor_id, $wpdb ) : void {
	$wpdb->delete( account_permissions_table(), array( 'account_id' => $actor_id ) );
	$wpdb->update( accounts_table(), array( 'permissions_mode' => 'inherit' ), array( 'actor_id' => $actor_id ) );
	\Axismundi\Jmap\account_ceiling_changed( $actor_id );
};
$caps = static function ( string $account ) use ( &$user ) : array {
	$session = ( new \Axismundi\Jmap\SessionProjector( runtime_registry() ) )->accounts( $user )->accounts;
	return isset( $session->{$account} ) ? array_keys( get_object_vars( $session->{$account}->accountCapabilities ) ) : array();
};
$all_filenode = array_keys( array_filter( runtime_registry()->permission_catalog(), static fn( $e ) => in_array( $filenode, $e['capabilities'], true ) ) );
$filenode_writes = array_keys( array_filter( runtime_registry()->permission_catalog(), static fn( $e ) => $e['mutates'] && in_array( $filenode, $e['capabilities'], true ) ) );

try {
	FileNode\maybe_install();
	$user = wp_insert_user( array( 'user_login' => 'entenforce' . wp_generate_password( 8, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	if ( ! is_int( $user ) ) { throw new RuntimeException( 'User fixture failed.' ); }
	wp_set_current_user( $user );
	$actor = axismundi_actors_get_for_user( $user ) ?: axismundi_actors_create_local( array( 'actor_author' => $user ) );
	$actor_id = $actor->get_identity_id();
	$account = account_id_for_actor( $actor_id );
	$check( array( 'person' ) === \Axismundi\Jmap\account_role_slugs( $actor_id ), 'A new Person Account carries the person role' );
	$check( in_array( $filenode, $caps( $account ), true ), 'Session advertises FileNode under the person role' );

	$blob = $call( 'Blob/upload', $account, array( 'create' => (object) array( 'b' => array( 'data' => array( array( 'data:asText' => 'enforce ' . wp_generate_uuid4() ) ) ) ) ) )->created->b->id ?? null;
	$check( is_string( $blob ), 'Blob/upload works under the person role' );
	$blobs[] = $blob;
	$made = $call( 'FileNode/set', $account, array( 'create' => (object) array( 'f' => array( '@type' => 'File', 'name' => 'a.txt', 'blobId' => $blob ) ) ) );
	$node = $made->created->f->id ?? null;
	$check( is_string( $node ), 'FileNode/set create works under the person role' );

	// Per verb: denying create leaves update open.
	$deny( array( 'jmapFileNodeCreate' ) );
	$refused = $call( 'FileNode/set', $account, array( 'create' => (object) array( 'g' => array( '@type' => 'File', 'name' => 'b.txt', 'blobId' => $blob ) ) ) );
	$check( 'forbidden' === ( $refused->error ?? null ), 'Denying jmapFileNodeCreate refuses a create with forbidden' );
	$renamed = $call( 'FileNode/set', $account, array( 'update' => (object) array( $node => array( 'name' => 'renamed.txt' ) ) ) );
	$check( isset( $renamed->updated->{$node} ), 'The same Account still updates (only create was denied)' );
	$restore();

	// Every FileNode write denied: the capability stays, read-only.
	$deny( $filenode_writes );
	$check( in_array( $filenode, $caps( $account ), true ), 'Without FileNode writes the capability is still advertised' );
	// FileNode/set does not require a writable Account at dispatch (its handler checks object ACLs), so the
	// refusal comes from the per-verb ceiling, not from accountReadOnly.
	$check( 'forbidden' === ( $call( 'FileNode/set', $account, array( 'update' => (object) array( $node => array( 'name' => 'x.txt' ) ) ) )->error ?? null ),
		'Without FileNode writes an update is forbidden' );
	$check( isset( $call( 'FileNode/get', $account, array( 'ids' => array( $node ) ) )->list ), 'Without FileNode writes FileNode/get still works' );
	$restore();

	// Every FileNode permission denied: the capability disappears.
	$deny( $all_filenode );
	$check( ! in_array( $filenode, $caps( $account ), true ), 'Without any FileNode permission the Session drops FileNode' );
	$check( 'accountNotSupportedByMethod' === ( $call( 'FileNode/get', $account, array( 'ids' => null ) )->error ?? null ),
		'Without any FileNode permission FileNode/get is accountNotSupportedByMethod' );
	$restore();

	// The HTTP routes.
	$check( 201 === $route( 'POST', '/upload/' . $account, 'http upload ' . wp_generate_uuid4() ), 'The upload route works under the person role' );
	$deny( array( 'jmapBlobUpload' ) );
	$check( 403 === $route( 'POST', '/upload/' . $account, 'refused ' . wp_generate_uuid4() ), 'Denying jmapBlobUpload refuses the upload route' );
	$check( 'forbidden' === ( $call( 'Blob/upload', $account, array( 'create' => (object) array( 'b' => array( 'data' => array( array( 'data:asText' => 'x' ) ) ) ) ) )->error ?? null ),
		'Denying jmapBlobUpload refuses Blob/upload' );
	$restore();
	$check( 200 === $route( 'GET', '/download/' . $account . '/' . $blob ), 'The download route works under the person role' );
	$deny( array( 'jmapBlobDownload' ) );
	$check( 404 === $route( 'GET', '/download/' . $account . '/' . $blob ), 'Denying jmapBlobDownload refuses the download route as not found' );
	$restore();
	$check( 200 === $route( 'GET', '/download/' . $account . '/' . $blob ), 'Removing the override restores the download' );

	// Blob/copy is not Account-bound: its handler applies the ceiling of both Accounts.
	$copy = static fn() => $call( 'Blob/copy', $account, array( 'fromAccountId' => $account, 'blobIds' => array( $blob ) ) );
	$check( isset( $copy()->copied->{$blob} ), 'Blob/copy works under the person role' );
	$deny( array( 'jmapBlobUpload' ) );
	$check( 'forbidden' === ( $copy()->error ?? null ), 'Denying jmapBlobUpload refuses Blob/copy into the Account' );
	$restore();
	$deny( array( 'jmapBlobDownload' ) );
	$check( 'forbidden' === ( $copy()->error ?? null ), 'Denying jmapBlobDownload refuses Blob/copy out of the Account' );
	$restore();

	// Sharing needs fileNodeShare through every write that carries an access list.
	$dir = $call( 'FileNode/set', $account, array( 'create' => (object) array( 'd' => array( '@type' => 'Directory', 'name' => 'shared' ) ) ) )->created->d->id ?? null;
	$check( is_string( $dir ), 'A Directory is created for the share checks' );
	$deny( array( 'fileNodeShare' ) );
	$check( 'forbidden' === ( $call( 'FileNode/set', $account, array( 'update' => (object) array( $dir => array( 'shareWith' => null ) ) ) )->error ?? null ),
		'Denying fileNodeShare refuses a FileNode/set that touches shareWith' );
	$check( 'forbidden' === ( $call( 'FileNode/copy', $account, array( 'fromAccountId' => $account,
		'create' => (object) array( 'k' => array( 'id' => $dir, 'name' => 'copy', 'shareWith' => null ) ) ) )->error ?? null ),
		'Denying fileNodeShare refuses a FileNode/copy that sets shareWith on the copy' );
	$plain = $call( 'FileNode/copy', $account, array( 'fromAccountId' => $account, 'create' => (object) array( 'k' => array( 'id' => $dir, 'name' => 'copy2' ) ) ) );
	$check( isset( $plain->created->k ), 'A FileNode/copy without shareWith still works' );

	// What the Session and myRights report under the same denials.
	$rights = static fn() => $call( 'FileNode/get', $account, array( 'ids' => array( $dir ), 'properties' => array( 'myRights' ) ) )->list[0]->myRights ?? null;
	$check( false === ( $rights()->mayShare ?? null ) && true === ( $rights()->mayAddChildren ?? null ), 'With fileNodeShare denied myRights.mayShare is false, other rights stay' );
	$restore();
	$deny( array( 'jmapFileNodeGet' ) );
	$rights_by_query = $call( 'FileNode/query', $account, array( 'filter' => array( 'hasAnyRole' => false ) ) )->ids ?? null;
	$check( is_array( $rights_by_query ), 'FileNode/query runs with only get denied' );
	$check( 'forbidden' === ( $call( 'FileNode/get', $account, array( 'ids' => array( $dir ) ) )->error ?? null ), 'With jmapFileNodeGet denied FileNode/get is forbidden' );
	$check( in_array( $dir, (array) $rights_by_query, true ), 'A method denial does not narrow object reads: query still matches the Directory' );
	$restore();
	$deny( array( 'fileNodeShare' ) );
	$restore();
	$check( true === ( $rights()->mayShare ?? null ), 'Without the denial the owner has mayShare' );
	$deny( array( 'jmapFileNodeCreate' ) );
	$session = ( new \Axismundi\Jmap\SessionProjector( runtime_registry() ) )->accounts( $user )->accounts->{$account};
	$check( false === $session->accountCapabilities->{$filenode}->mayCreateTopLevelFileNode, 'With jmapFileNodeCreate denied mayCreateTopLevelFileNode is false' );
	$check( false === ( $rights()->mayAddChildren ?? null ), 'With jmapFileNodeCreate denied myRights.mayAddChildren is false' );
	$restore();
	$writes = array_keys( array_filter( runtime_registry()->permission_catalog(), static fn( $e ) => $e['mutates'] ) );
	$deny( $writes );
	$check( true === server()->session( \Axismundi\Jmap\Http\session_transport() )->accounts->{$account}->isReadOnly,
		'With every mutating permission denied the Account is isReadOnly, the blob filter included' );
	$restore();
	$check( false === server()->session( \Axismundi\Jmap\Http\session_transport() )->accounts->{$account}->isReadOnly, 'Without the denials the Account is writable again' );

	// onExists "replace" destroys the node it replaces: that needs the destroy permission too.
	$made = $call( 'FileNode/set', $account, array( 'create' => (object) array( 'r' => array( '@type' => 'File', 'name' => 'clash.txt', 'blobId' => $blob ) ) ) );
	$clash = $made->created->r->id ?? null;
	$check( is_string( $clash ), 'A file to replace is created' );
	$deny( array( 'jmapFileNodeDestroy' ) );
	$replaced = $call( 'FileNode/set', $account, array( 'onExists' => 'replace', 'create' => (object) array( 'r2' => array( '@type' => 'File', 'name' => 'clash.txt', 'blobId' => $blob ) ) ) );
	$check( 'forbidden' === ( $replaced->notCreated->r2->type ?? null ) && 1 === count( $call( 'FileNode/get', $account, array( 'ids' => array( $clash ) ) )->list ?? array() ),
		'With jmapFileNodeDestroy denied onExists "replace" is forbidden and the existing node stays' );
	$restore();
	$replaced = $call( 'FileNode/set', $account, array( 'onExists' => 'replace', 'create' => (object) array( 'r2' => array( '@type' => 'File', 'name' => 'clash.txt', 'blobId' => $blob ) ) ) );
	$check( isset( $replaced->created->r2 ) && in_array( $clash, (array) ( $replaced->destroyed ?? array() ), true ), 'Without the denial "replace" destroys and creates' );

	// shareWith follows the same effective mayShare as myRights.
	$other = wp_insert_user( array( 'user_login' => 'entenforceb' . wp_generate_password( 8, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	if ( ! is_int( $other ) ) { throw new RuntimeException( 'Second user fixture failed.' ); }
	$other_actor = axismundi_actors_create_local( array( 'actor_author' => $other ) )->get_identity_id();
	$pb = \Axismundi\Jmap\Principals\for_account( account_id_for_actor( $other_actor ), true );
	$check( is_string( $pb ), 'The second user has a Principal' );
	$read = array( 'mayRead' => true, 'mayAddChildren' => false, 'mayRename' => false, 'mayDelete' => false, 'mayModifyContent' => false, 'mayShare' => false );
	$check( isset( $call( 'FileNode/set', $account, array( 'update' => (object) array( $dir => array( 'shareWith' => array( $pb => $read ) ) ) ) )->updated ), 'The owner shares the Directory' );
	$list = static fn() => $call( 'FileNode/get', $account, array( 'ids' => array( $dir ), 'properties' => array( 'shareWith', 'myRights' ) ) )->list[0] ?? null;
	$check( isset( $list()->shareWith->{$pb} ), 'The owner sees the access list' );
	$before = $call( 'FileNode/get', $account, array( 'ids' => array() ) )->state;
	$deny( array( 'fileNodeShare' ) );
	$check( false === $list()->myRights->mayShare && null === $list()->shareWith, 'With fileNodeShare denied shareWith is null, as myRights.mayShare is false' );

	// A ceiling change moves the state, and earlier states cannot calculate changes.
	$after = $call( 'FileNode/get', $account, array( 'ids' => array() ) )->state;
	$check( $after !== $before, 'A ceiling change moves the FileNode state' );
	$check( 'cannotCalculateChanges' === ( $call( 'FileNode/changes', $account, array( 'sinceState' => $before ) )->error ?? null ), 'The state before the ceiling change must resync' );
	$check( isset( $call( 'FileNode/changes', $account, array( 'sinceState' => $after ) )->created ), 'The state after it calculates changes' );
	$restore();
	$check( 'cannotCalculateChanges' === ( $call( 'FileNode/changes', $account, array( 'sinceState' => $after ) )->error ?? null ), 'Lifting the denial is a ceiling change too' );
	$check( isset( $list()->shareWith->{$pb} ), 'Without the denial the access list is back' );

	// The capability toggle owns only its own overrides (source "policy").
	if ( defined( 'Axismundi\\Jmap\\TodoPoc\\CAPABILITY' ) ) {
		$todo = \Axismundi\Jmap\TodoPoc\CAPABILITY;
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		wp_set_current_user( (int) $admins[0] );
		$wpdb->update( accounts_table(), array( 'permissions_mode' => 'merge' ), array( 'actor_id' => $actor_id ) );
		$wpdb->insert( account_permissions_table(), array( 'account_id' => $actor_id, 'permission' => 'jmapTodoListDestroy', 'effect' => 'deny', 'source' => 'admin' ) );
		$wpdb->insert( account_permissions_table(), array( 'account_id' => $actor_id, 'permission' => 'jmapTodoListGet', 'effect' => 'allow', 'source' => 'admin' ) );
		$row = static fn( string $p ) => $wpdb->get_row( $wpdb->prepare( 'SELECT effect,source FROM %i WHERE account_id=%d AND permission=%s', account_permissions_table(), $actor_id, $p ), ARRAY_A );
		// The real toggle path, not the audit's own helpers: the ceiling rows and the FileNode state move together.
		wp_set_current_user( $user );
		$state_before = $call( 'FileNode/get', $account, array( 'ids' => array() ) )->state;
		wp_set_current_user( (int) $admins[0] );
		$check( true === \Axismundi\Jmap\TodoPoc\enable_account( $account ), 'An administrator enables Todo' );
		wp_set_current_user( $user );
		$check( $state_before !== $call( 'FileNode/get', $account, array( 'ids' => array() ) )->state
			&& 'cannotCalculateChanges' === ( $call( 'FileNode/changes', $account, array( 'sinceState' => $state_before ) )->error ?? null ),
			'set_account_policy() announces the ceiling change: the FileNode state moves and the earlier state resyncs' );
		wp_set_current_user( (int) $admins[0] );
		$check( array( 'effect' => 'deny', 'source' => 'admin' ) === $row( 'jmapTodoListDestroy' ), 'Enabling keeps an administrator deny' );
		$check( array( 'effect' => 'allow', 'source' => 'policy' ) === $row( 'jmapTodoListCreate' ), 'Enabling opens the other Todo permissions as policy rows' );
		wp_set_current_user( $user );
		$todo_call = static function ( array $args ) use ( $account, $todo ) {
			$request = array( 'using' => array( CORE, $todo ), 'methodCalls' => array( array( 'TodoList/set', (object) ( $args + array( 'accountId' => $account ) ), 'c' ) ) );
			$response = \Axismundi\Jmap\execute_json( json_encode( $request, JSON_THROW_ON_ERROR ) )->methodResponses[0];
			return 'error' === $response[0] ? (object) array( 'error' => $response[1]->type ) : $response[1];
		};
		$wpdb->replace( account_permissions_table(), array( 'account_id' => $actor_id, 'permission' => 'jmapTodoListShare', 'effect' => 'deny', 'source' => 'admin' ) );
		$check( 'forbidden' === ( $todo_call( array( 'create' => (object) array( 'l' => array( 'name' => 'L', 'shareWith' => new stdClass() ) ) ) )->error ?? null ),
			'Denying jmapTodoListShare refuses a TodoList/set that sets shareWith' );
		$check( isset( $todo_call( array( 'create' => (object) array( 'l' => array( 'name' => 'L' ) ) ) )->created->l ), 'A TodoList/set without shareWith still works' );
		wp_set_current_user( (int) $admins[0] );
		$check( true === \Axismundi\Jmap\set_account_policy( $actor_id, $todo, false, new stdClass(), runtime_registry() ), 'An administrator disables Todo' );
		// The switch writes its own deny (a role may allow Todo by default); the administrator's rows stay.
		$check( array( 'effect' => 'deny', 'source' => 'policy' ) === $row( 'jmapTodoListCreate' ) && array( 'effect' => 'allow', 'source' => 'admin' ) === $row( 'jmapTodoListGet' )
			&& array( 'effect' => 'deny', 'source' => 'admin' ) === $row( 'jmapTodoListDestroy' ), 'Disabling turns only the policy rows into denials' );
		wp_set_current_user( $user );
		$restore();
	}
} finally {
	try {
		if ( $actor_id ) {
			$restore();
			foreach ( array( 'nodes', 'state', 'changes', 'shares' ) as $table ) { $wpdb->delete( FileNode\table( $table ), array( 'account_id' => $account ?? '' ) ); }
			$wpdb->delete( Blobs\refs_table(), array( 'account_identity_id' => $actor_id, 'owner_kind' => 'FileNode' ) );
			if ( defined( 'Axismundi\\Jmap\\TodoPoc\\CAPABILITY' ) && '2' === get_option( 'ax_jmap_todo_poc_version' ) ) {
				if ( is_int( $user ) ) { $wpdb->delete( \Axismundi\Jmap\TodoPoc\table( 'subscriptions' ), array( 'user_id' => $user ) ); }
				foreach ( array( 'todos', 'lists', 'changes', 'accounts' ) as $suffix ) {
					$wpdb->delete( \Axismundi\Jmap\TodoPoc\table( $suffix ), array( 'account_id' => $account ?? '' ) );
				}
				$wpdb->delete( \Axismundi\Jmap\policies_table(), array( 'account_id' => $actor_id ) );
			}
			axismundi_actors_set_status( $actor_id, 'tombstone' );
		}
		$pending = $wpdb->get_col( $wpdb->prepare( 'SELECT blob_id FROM %i WHERE account_identity_id=%d', Blobs\uploads_table(), (int) $actor_id ) );
		foreach ( array_unique( array_merge( $blobs, $pending ) ) as $id ) {
			$wpdb->update( Blobs\uploads_table(), array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'blob_id' => $id ) );
		}
		Blobs\expire();
		if ( $other_actor ) {
			$wpdb->delete( \Axismundi\Jmap\Principals\table(), array( 'actor_id' => $other_actor ) );
			axismundi_actors_set_status( $other_actor, 'tombstone' );
		}
		if ( $actor_id ) { $wpdb->delete( \Axismundi\Jmap\Principals\table(), array( 'actor_id' => $actor_id ) ); }
		wp_set_current_user( $initial );
		if ( is_int( $user ) ) { wp_delete_user( $user ); }
		if ( is_int( $other ) ) { wp_delete_user( $other ); }
	} finally {
		foreach ( $filters as $key => $filter ) { remove_filter( 'pre_option_' . $key, $filter ); }
	}
}
echo "PASS $count entitlement enforcement checks\n";
