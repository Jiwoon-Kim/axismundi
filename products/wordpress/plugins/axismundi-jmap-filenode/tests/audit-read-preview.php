<?php
/** wp eval-file as the web server user. No persistent opt-in or grants. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }
require_once dirname( __DIR__ ) . '/axismundi-jmap-filenode.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
use Axismundi\Jmap\{FileNode, MethodError, Server, CoreConfiguration};
use const Axismundi\Jmap\{CORE, FileNode\CAPABILITY};
global $wpdb;
$count = 0;
$check = static function ( bool $ok, string $name ) use ( &$count ): void {
	if ( ! $ok ) { throw new RuntimeException( $name ); }
	++$count;
	echo "PASS $name\n";
};
$off = static fn() => '0';
$on = static fn() => '1';
add_filter( 'pre_option_ax_jmap_filenode_preview', $off );
$registry = \Axismundi\Jmap\core_registry();
FileNode\register( $registry );
$check( ! $registry->supports( CAPABILITY ), 'No opt-in means no registration' );
remove_filter( 'pre_option_ax_jmap_filenode_preview', $off );
add_filter( 'pre_option_ax_jmap_filenode_preview', $on );
// WordPress reads WP_ENVIRONMENT_TYPE before any options and offers no filter.
$check( FileNode\preview_enabled(), 'Local explicit opt-in enables the preview' );
$check( ! FileNode\preview_allowed( 'staging', true ) && ! FileNode\preview_allowed( 'production', true ), 'Neither staging nor production can opt into the preview' );
FileNode\maybe_install();
$registry = \Axismundi\Jmap\core_registry();
FileNode\register( $registry );
$check( $registry->supports( CAPABILITY ) && $registry->method( 'FileNode/set' ) && $registry->method( 'FileNode/copy' ), 'Read and write method surface registered' );
$server = new Server( $registry, new CoreConfiguration() );
$old = get_current_user_id();
$users = array(); $actor_id = 0;
$attachments = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='attachment'" );
try {
	foreach ( array( 'owner', 'reader', 'other' ) as $role ) {
		$id = wp_insert_user( array( 'user_login' => 'filenode-' . $role . '-' . wp_generate_password( 10, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
		if ( ! is_int( $id ) ) { throw new RuntimeException( 'Cannot create User fixture.' ); }
		$users[] = $id;
	}
	wp_set_current_user( $users[0] );
	$actor = axismundi_actors_create_local( array( 'actor_author' => $users[0] ) );
	if ( ! $actor instanceof Axismundi_Actor ) { throw new RuntimeException( 'Cannot create Account fixture.' ); }
	$actor_id = $actor->get_identity_id();
	$account = \Axismundi\Jmap\account_id_for_actor( (int) $actor_id );
	$call = static function ( string $method, array $args = array() ) use ( $server, $account ): object {
		return $server->execute_json( wp_json_encode( array( 'using' => array( CORE, CAPABILITY ),
			'methodCalls' => array( array( 'FileNode/' . $method, (object) ( $args + array( 'accountId' => $account ) ), 'a' ) ) ) ) )->methodResponses[0][1];
	};
	$write = static fn( string $id, ?array $row ) => FileNode\write_node( $account, $id, $row );
	$dir = static fn( string $name, ?string $parent = null ) => array( '@type' => 'Directory', 'name' => $name, 'parentId' => $parent );
	$file = static fn( string $name, string $parent, int $size ) => array( '@type' => 'File', 'name' => $name, 'parentId' => $parent,
		'size' => $size, 'blobId' => 'b' . str_repeat( 'a', 64 ) );
	$write( 'n1', $dir( 'Zulu' ) );
	$write( 'n2', $dir( 'Alpha' ) );
	$write( 'n3', $dir( 'reports', 'n1' ) );
	$write( 'n4', $file( 'a.txt', 'n3', 2 ) );
	$write( 'n5', $file( 'a.txt', 'n2', 9 ) );
	$quiet = $wpdb->suppress_errors( true );
	try {
		$rejected = false;
		try { $write( 'duplicate-root', $dir( 'Zulu' ) ); } catch ( RuntimeException $e ) { $rejected = true; }
		$check( $rejected, 'Top-level sibling names are unique' );
	} finally { $wpdb->suppress_errors( $quiet ); }
	$rejected = false;
	try { $write( 'nfc', $dir( "e\xcc\x81" ) ); } catch ( InvalidArgumentException $e ) { $rejected = true; }
	$check( $rejected, 'Decomposed name is rejected instead of silently normalized' );
	$get = $call( 'get', array( 'ids' => array( 'n4', 'missing' ), 'fetchParents' => true, 'properties' => array( 'name', 'size' ) ) );
	$check( array( 'n4', 'n3', 'n1' ) === array_column( $get->list, 'id' ) && array( 'missing' ) === $get->notFound, 'Fetch ancestors once and report missing IDs' );
	$check( 'File' === $get->list[0]->{'@type'} && 2 === $get->list[0]->size && ! property_exists( $get->list[1], 'size' ), 'Node type and ID always appear; inapplicable fields are absent' );
	$check( array( 'n3' ) === $call( 'query', array( 'filter' => array( 'parentId' => 'n1' ), 'depth' => 1 ) )->ids
		&& array() === $call( 'query', array( 'filter' => array( 'parentId' => 'n3' ), 'depth' => 1 ) )->ids, 'Depth is absolute even with a parent filter' );
	$check( 'invalidArguments' === $call( 'query', array( 'filter' => array( 'parentId' => null ) ) )->type
		&& array( 'n1', 'n2' ) === $call( 'query', array( 'filter' => array( 'isTopLevel' => true ) ) )->ids, 'Root filtering uses isTopLevel, not a null parent ID' );
	$expected = array( 'id' => array( 'n1','n2','n3','n4','n5' ), 'name' => array( 'n4','n5','n2','n3','n1' ),
		'tree' => array( 'n2','n5','n1','n3','n4' ), 'nodeType' => array( 'n1','n2','n3','n4','n5' ), 'size' => array( 'n1','n2','n3','n4','n5' ) );
	foreach ( $expected as $key => $order ) {
		$check( $order === $call( 'query', array( 'sort' => array( array( 'property' => $key ) ) ) )->ids, 'Sort ' . $key );
	}
	$q = $call( 'query', array( 'position' => 1, 'limit' => 2 ) );
	$check( array( 'n2','n3' ) === $q->ids && ! isset( $q->total ) && 5 === $call( 'query', array( 'calculateTotal' => true ) )->total, 'Pagination and opt-in total' );
	$write( 'n4', array( 'name' => 'renamed.txt' ) );
	$write( 'n5', null );
	$write( 'n6', $dir( 'New' ) );
	$changes = $call( 'changes', array( 'sinceState' => $get->state ) );
	$check( array( 'n6' ) === $changes->created && array( 'n4' ) === $changes->updated && array( 'n5' ) === $changes->destroyed, 'Change log returns create, update and delete' );
	$diff = $call( 'queryChanges', array( 'sinceQueryState' => $q->queryState ) );
	$check( array( 'n5' ) === $diff->removed && 'n6' === $diff->added[0]->id && 4 === $diff->added[0]->index, 'Query delta refers to the full result, not the requested page' );
	$check( 'cannotCalculateChanges' === $call( 'queryChanges', array( 'sinceQueryState' => 'qunknown' ) )->type, 'Unknown query history fails explicitly' );
	$wpdb->update( FileNode\table( 'state' ), array( 'modseq' => FileNode\HISTORY + 50 ), array( 'account_id' => $account ) );
	$check( 'cannotCalculateChanges' === $call( 'changes', array( 'sinceState' => $get->state ) )->type, 'Pruned change history cannot be reconstructed' );
	$wpdb->insert( \Axismundi\Jmap\delegates_table(), array( 'account_id' => $actor_id, 'user_id' => $users[1], 'rights' => 'read' ) );
	wp_set_current_user( $users[1] );
	$rights = $call( 'get', array( 'ids' => array( 'n1' ) ) )->list[0]->myRights;
	$caps = $server->accounts()->accounts->{$account}->accountCapabilities;
	$check( $rights->mayRead && ! $rights->mayAddChildren && ! $caps->{CAPABILITY}->mayCreateTopLevelFileNode
		&& count( $call( 'query' )->ids ) === 5, 'Read delegate can query without FileNode write rights' );
	wp_set_current_user( $users[2] );
	$check( ! isset( $server->accounts()->accounts->{$account} ) && 'accountNotFound' === $call( 'query' )->type, 'Outsider cannot see or query the Account' );
	$check( $attachments === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type='attachment'" ), 'No Media Library attachments created' );
} finally {
	if ( $actor_id ) {
		foreach ( array( 'nodes', 'state', 'changes', 'shares' ) as $table ) { $wpdb->delete( FileNode\table( $table ), array( 'account_id' => \Axismundi\Jmap\account_id_for_actor( (int) $actor_id ) ) ); }
		axismundi_actors_set_status( $actor_id, 'tombstone' );
	}
	wp_set_current_user( $old );
	foreach ( $users as $id ) { wp_delete_user( $id ); }
	remove_filter( 'pre_option_ax_jmap_filenode_preview', $on );
}
echo "PASS $count FileNode checks\n";
