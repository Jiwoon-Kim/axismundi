<?php
/**
 * Personal read sharing (draft-ietf-jmap-filenode-22 sections 3.1.2 and 6). wp eval-file as UID 33:33.
 * A shares one Directory with B's Principal; C is a stranger. Checks the access-list policy, B's Session,
 * what B can discover and read, and that FileNode/changes and /queryChanges follow new files, moves, a
 * revoke and a destroy for B without telling B about anything else. Disposable users, Actors and bytes.
 */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }
require_once ABSPATH . 'wp-admin/includes/user.php';
use Axismundi\Jmap\{Blobs, FileNode};
use Axismundi\Jmap\Principals as P;
use const Axismundi\Jmap\{CORE, BlobExt\BLOB, FileNode\CAPABILITY};
global $wpdb;
$count = 0;
$check = static function ( bool $ok, string $label ) use ( &$count ): void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	++$count;
	echo "PASS $label\n";
};
$initial = get_current_user_id();
$users = $actors = $blobs = array();
$dir = Blobs\private_temp_dir();
if ( is_wp_error( $dir ) ) { throw new RuntimeException( $dir->get_error_message() ); }
$options = array( 'ax_jmap_blob_backend' => 'fs', 'ax_jmap_blob_root' => $dir . '/filenode-share-' . wp_generate_uuid4() );
$filters = array();
foreach ( $options as $key => $value ) {
	$filters[$key] = static fn() => $value;
	add_filter( 'pre_option_' . $key, $filters[$key] );
}
$as = static function ( int $user, string $method, string $account, array $args = array() ) {
	wp_set_current_user( $user );
	$request = array( 'using' => array( CORE, BLOB, CAPABILITY ), 'methodCalls' => array( array( $method, (object) ( $args + array( 'accountId' => $account ) ), 'c' ) ) );
	$response = \Axismundi\Jmap\execute_json( json_encode( $request, JSON_THROW_ON_ERROR ) )->methodResponses[0];
	return 'error' === $response[0] ? (object) array( 'error' => $response[1]->type ) : $response[1];
};
$ids = static fn( $list ) => array_map( static fn( $o ) => $o->id, $list );
$same = static function ( array $a, array $b ) : bool { sort( $a ); sort( $b ); return $a === $b; };
$folder = static fn( string $name, ?string $parent = null ) => array( '@type' => 'Directory', 'name' => $name, 'parentId' => $parent );
$file = static fn( string $name, string $blob, ?string $parent = null ) => array( '@type' => 'File', 'name' => $name, 'blobId' => $blob, 'parentId' => $parent );
$read = array( 'mayRead' => true, 'mayAddChildren' => false, 'mayRename' => false, 'mayDelete' => false, 'mayModifyContent' => false, 'mayShare' => false );
// The real download route, as a signed-in user (the route permission needs a REST nonce or app password).
$download = static function ( int $user, string $account, string $blob ) : int {
	wp_set_current_user( $user );
	$request = new WP_REST_Request( 'GET', '/' . \Axismundi\Jmap\Http\REST_NAMESPACE . '/download/' . $account . '/' . $blob );
	$request->set_query_params( array( 'name' => 'f.txt', 'type' => 'text/plain', '_wpnonce' => wp_create_nonce( 'wp_rest' ) ) );
	$response = rest_do_request( $request );
	$streams = $GLOBALS['ax_jmap_blob_streams'] ?? null;
	if ( $streams instanceof WeakMap && isset( $streams[$response] ) ) {
		if ( $streams[$response]['temporary'] && is_file( $streams[$response]['file'] ) ) { wp_delete_file( $streams[$response]['file'] ); }
		unset( $streams[$response] );
	}
	return $response->get_status();
};
$session = static function ( int $user ) {
	wp_set_current_user( $user );
	return ( new \Axismundi\Jmap\SessionProjector( \Axismundi\Jmap\runtime_registry() ) )->accounts( $user )->accounts;
};
try {
	FileNode\maybe_install();
	$check( P\ready() && FileNode\preview_ready(), 'Principal directory and FileNode schema 3 are ready' );
	foreach ( array( 'owner', 'recipient', 'stranger' ) as $label ) {
		$user = wp_insert_user( array( 'user_login' => 'fnshare' . $label . wp_generate_password( 8, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
		if ( ! is_int( $user ) ) { throw new RuntimeException( 'User fixture failed.' ); }
		$users[] = $user;
		wp_set_current_user( $user );
		$actor = axismundi_actors_get_for_user( $user ) ?: axismundi_actors_create_local( array( 'actor_author' => $user ) );
		if ( ! $actor instanceof Axismundi_Actor ) { throw new RuntimeException( 'Actor fixture failed.' ); }
		$actors[] = $actor->get_identity_id();
	}
	[ $ua, $ub, $uc ] = $users;
	[ $a, $b, $c ] = array_map( static fn( $id ) => \Axismundi\Jmap\account_id_for_actor( (int) $id ), $actors );
	[ $pa, $pb, $pc ] = array_map( static fn( $account ) => P\for_account( $account, true ), array( $a, $b, $c ) );
	$check( is_string( $pa ) && is_string( $pb ) && is_string( $pc ), 'Each personal Account has a Principal' );
	$check( array( $pb ) === FileNode\user_principals( $ub ), 'B stands for one Principal in access lists' );

	// A's tree: Home/{Shared/{Inner/deep.txt, s.txt}, Private/p.txt}, top.txt
	$upload = $as( $ua, 'Blob/upload', $a, array( 'create' => (object) array( 'b' => array( 'data' => array( array( 'data:asText' => 'share audit ' . wp_generate_uuid4() ) ) ) ) ) );
	$blob = $upload->created->b->id;
	$blobs[] = $blob;
	$made = $as( $ua, 'FileNode/set', $a, array( 'create' => (object) array(
		'home' => $folder( 'Home' ), 'shared' => $folder( 'Shared', '#home' ), 'inner' => $folder( 'Inner', '#shared' ),
		'deep' => $file( 'deep.txt', $blob, '#inner' ), 's' => $file( 's.txt', $blob, '#shared' ),
		'private' => $folder( 'Private', '#home' ), 'p' => $file( 'p.txt', $blob, '#private' ), 'top' => $file( 'top.txt', $blob ),
	) ) );
	$n = array_map( static fn( $o ) => $o->id, (array) $made->created );
	$check( 8 === count( $n ), 'Fixture tree created' );
	$edit = static fn( string $id, array $patch ) => array( 'update' => (object) array( $id => (object) $patch ) );

	// Policy and validation of the access list.
	$check( 'forbidden' === ( $as( $ua, 'FileNode/set', $a, $edit( $n['shared'], array( 'shareWith' => array( $pb => array( 'mayRead' => true, 'mayAddChildren' => true ) ) ) ) )->notUpdated->{$n['shared']}->type ?? null ),
		'Granting more than mayRead is refused as policy (forbidden)' );
	$check( 'invalidProperties' === ( $as( $ua, 'FileNode/set', $a, $edit( $n['shared'], array( 'shareWith' => array( $pa => $read ) ) ) )->notUpdated->{$n['shared']}->type ?? null ),
		'The Account owner\'s Principal cannot be in shareWith' );
	$check( 'invalidProperties' === ( $as( $ua, 'FileNode/set', $a, $edit( $n['s'], array( 'shareWith' => array( $pb => $read ) ) ) )->notUpdated->{$n['s']}->type ?? null ),
		'A File has no shareWith' );
	$check( 'invalidProperties' === ( $as( $ua, 'FileNode/set', $a, $edit( $n['shared'], array( 'shareWith' => array( $pb => array( 'mayRead' => 'yes' ) ) ) ) )->notUpdated->{$n['shared']}->type ?? null ),
		'Rights must be booleans' );
	$check( isset( $as( $uc, 'FileNode/get', $a, array( 'ids' => null ) )->error ), 'Before sharing, C and B cannot use A\'s Account' );

	$b_state = 's' . FileNode\clock( $a );
	$shared = $as( $ua, 'FileNode/set', $a, $edit( $n['shared'], array( 'shareWith/' . $pb => $read ) ) );
	$check( isset( $shared->updated->{$n['shared']} ), 'A shares Shared with B (patch syntax)' );
	$owner_view = $as( $ua, 'FileNode/get', $a, array( 'ids' => array( $n['shared'] ) ) )->list[0];
	$check( isset( $owner_view->shareWith->{$pb} ) && true === $owner_view->shareWith->{$pb}->mayRead && false === $owner_view->shareWith->{$pb}->mayShare,
		'The owner sees the access list' );

	// B's Session.
	$accounts = $session( $ub );
	$caps = $accounts->{$a}->accountCapabilities ?? null;
	$check( isset( $caps->{CAPABILITY} ) && false === $accounts->{$a}->isPersonal && true === $accounts->{$a}->isReadOnly
		&& false === $caps->{CAPABILITY}->mayCreateTopLevelFileNode, 'B\'s Session lists A\'s Account: shared, read-only, no top-level create' );
	$check( ! isset( $session( $uc )->{$a} ), 'C\'s Session does not list A\'s Account' );

	// What B discovers.
	$visible = array( $n['home'], $n['shared'], $n['inner'], $n['deep'], $n['s'] );
	$got = $as( $ub, 'FileNode/get', $a, array( 'ids' => null ) );
	$check( $same( $ids( $got->list ), $visible ), 'B discovers the shared subtree and the path to it, nothing else' );
	$by = array_column( array_map( 'get_object_vars', $got->list ), null, 'id' );
	$home = $by[$n['home']];
	$check( 'Home' === $home['name'] && null === $home['created'] && null === $home['changed'] && null === $home['role'] && null === $home['shareWith']
		&& ! in_array( true, (array) $home['myRights'], true ), 'Home is only a path for B: name kept, other properties null, no rights' );
	$check( true === $by[$n['shared']]['myRights']->mayRead && false === $by[$n['shared']]['myRights']->mayShare && null === $by[$n['shared']]['shareWith']
		&& null !== $by[$n['shared']]['created'], 'Shared is readable for B, without its access list (no mayShare)' );
	$check( true === $by[$n['inner']]['myRights']->mayRead && $blob === $by[$n['deep']]['blobId'], 'Rights are inherited down the tree' );
	$missing = $as( $ub, 'FileNode/get', $a, array( 'ids' => array( $n['private'], $n['p'], $n['top'] ) ) );
	$check( ! $missing->list && $same( $missing->notFound, array( $n['private'], $n['p'], $n['top'] ) ), 'Private, its file and a top-level file are notFound for B' );
	$query = $as( $ub, 'FileNode/query', $a, array( 'filter' => array( 'parentId' => $n['home'] ) ) );
	$check( array( $n['shared'] ) === $query->ids, 'Querying Home\'s children returns only the discoverable child' );
	$check( $same( $as( $ub, 'FileNode/query', $a )->ids, $visible ), 'An unfiltered query returns the same set as get' );
	$check( FileNode\readable_reference( false, array( 'owner_kind' => 'FileNode', 'owner_ref' => $n['s'], 'blob_id' => $blob ), $a, $ub )
		&& ! FileNode\readable_reference( false, array( 'owner_kind' => 'FileNode', 'owner_ref' => $n['p'], 'blob_id' => $blob ), $a, $ub )
		&& ! FileNode\readable_reference( false, array( 'owner_kind' => 'FileNode', 'owner_ref' => $n['s'], 'blob_id' => $blob ), $a, $uc ),
		'Blob bytes: B reads s.txt, not p.txt; C reads neither' );
	$check( 200 === $download( $ub, $a, $blob ) && 404 === $download( $uc, $a, $blob ), 'The download route serves the shared file to B, not to C' );
	// The fixture's files share one blob, so the refusal above is per user. Content held only by a file in
	// Private must also be refused to B over HTTP, even though B reaches the same Account through Shared.
	$secret = $as( $ua, 'Blob/upload', $a, array( 'create' => (object) array( 'b' => array( 'data' => array( array( 'data:asText' => 'private only ' . wp_generate_uuid4() ) ) ) ) ) )->created->b->id;
	$blobs[] = $secret;
	$hidden = $as( $ua, 'FileNode/set', $a, array( 'create' => (object) array( 'h' => $file( 'hidden.txt', $secret, $n['private'] ) ) ) )->created->h->id ?? null;
	$check( is_string( $hidden ) && 404 === $download( $ub, $a, $secret ) && 200 === $download( $ua, $a, $secret ),
		'The download route refuses B a blob held only in Private; A still downloads it' );
	$as( $ua, 'FileNode/set', $a, array( 'destroy' => array( $hidden ) ) );
	// The reference check asks whether the node still holds the requested content, not only whether it has one.
	$other_bytes = $as( $ua, 'Blob/upload', $a, array( 'create' => (object) array( 'b' => array( 'data' => array( array( 'data:asText' => 'replacement ' . wp_generate_uuid4() ) ) ) ) ) )->created->b->id;
	$blobs[] = $other_bytes;
	$ref = static fn( string $id, string $content ) => array( 'owner_kind' => 'FileNode', 'owner_ref' => $id, 'blob_id' => $content );
	$check( ! FileNode\readable_reference( false, $ref( $n['s'], $other_bytes ), $a, $ub ) && ! FileNode\readable_reference( false, array( 'owner_kind' => 'FileNode', 'owner_ref' => $n['s'] ), $a, $ub ),
		'A readable node does not open content it does not hold, nor a check without a blob id' );
	$check( isset( $as( $ua, 'FileNode/set', $a, $edit( $n['s'], array( 'blobId' => $other_bytes ) ) )->updated->{$n['s']} ), 'A replaces the content of s.txt' );
	$check( ! FileNode\readable_reference( false, $ref( $n['s'], $blob ), $a, $ub ) && FileNode\readable_reference( false, $ref( $n['s'], $other_bytes ), $a, $ub ),
		'After the replacement the node opens the new content only' );
	$as( $ua, 'FileNode/set', $a, $edit( $n['s'], array( 'blobId' => $blob ) ) );
	$check( 'accountReadOnly' === ( $as( $ub, 'FileNode/set', $a, array( 'create' => (object) array( 'x' => $folder( 'X', $n['shared'] ) ) ) )->error ?? null )
		|| 'forbidden' === ( $as( $ub, 'FileNode/set', $a, array( 'create' => (object) array( 'x' => $folder( 'X', $n['shared'] ) ) ) )->error ?? null ), 'B cannot write' );

	// Changes since before the share: the whole path and subtree appear.
	$first = $as( $ub, 'FileNode/changes', $a, array( 'sinceState' => $b_state ) );
	$check( $same( array_merge( $first->created, $first->updated ), $visible ) && ! $first->destroyed, 'Sharing reports the newly visible nodes to B' );
	$since = $first->newState;
	$q_args = array( 'filter' => array( 'ancestorId' => $n['home'] ) );
	$q_state = $as( $ub, 'FileNode/query', $a, $q_args )->queryState;

	// New files: one in the shared folder, one in Private.
	$news = $as( $ua, 'FileNode/set', $a, array( 'create' => (object) array( 'new' => $file( 'new.txt', $blob, $n['shared'] ), 'x' => $file( 'x.txt', $blob, $n['private'] ) ) ) );
	$new = $news->created->new->id; $x = $news->created->x->id;
	$step = $as( $ub, 'FileNode/changes', $a, array( 'sinceState' => $since ) );
	$check( array( $new ) === $step->created && ! $step->updated && ! $step->destroyed, 'B is told of the new shared file only, not of x.txt in Private' );
	$owner_step = $as( $ua, 'FileNode/changes', $a, array( 'sinceState' => $since ) );
	$check( $same( $owner_step->created, array( $new, $x ) ), 'The owner is told of both' );
	$since = $step->newState;

	// Moving Inner into Private takes it and its file out of B's view.
	$as( $ua, 'FileNode/set', $a, $edit( $n['inner'], array( 'parentId' => $n['private'] ) ) );
	$step = $as( $ub, 'FileNode/changes', $a, array( 'sinceState' => $since ) );
	$check( $same( $step->destroyed, array( $n['inner'], $n['deep'] ) ) && ! $step->created, 'Moving a subtree out of the share reports it destroyed for B' );
	$since = $step->newState;
	$qc = $as( $ub, 'FileNode/queryChanges', $a, $q_args + array( 'sinceQueryState' => $q_state ) );
	$check( $same( $qc->removed, array( $n['inner'], $n['deep'] ) ) && array( $new ) === array_map( static fn( $o ) => $o->id, $qc->added ), 'queryChanges removes the moved nodes and adds the new file for B' );

	// A second, top-level share keeps the Account in B's Session while the first is revoked.
	$other = $as( $ua, 'FileNode/set', $a, array( 'create' => (object) array( 'o' => $folder( 'Other' ) + array( 'shareWith' => array( $pb => $read ) ) ) ) )->created->o->id ?? null;
	$check( is_string( $other ), 'A creates a top-level Directory already shared with B' );
	$step = $as( $ub, 'FileNode/changes', $a, array( 'sinceState' => $since ) );
	$check( array( $other ) === $step->created && ! $step->destroyed, 'B is told of the new shared Directory' );
	$since = $step->newState;
	$as( $ua, 'FileNode/set', $a, $edit( $n['shared'], array( 'shareWith' => null ) ) );
	$step = $as( $ub, 'FileNode/changes', $a, array( 'sinceState' => $since ) );
	$check( $same( $step->destroyed, array( $n['home'], $n['shared'], $n['s'], $new ) ) && ! $step->created && ! $step->updated, 'Revoking one share reports everything B saw only through it as destroyed' );
	$check( $same( $ids( $as( $ub, 'FileNode/get', $a, array( 'ids' => null ) )->list ), array( $other ) ), 'B still discovers the other share' );
	$since = $step->newState;
	// Revoking the last share removes the Account from B's Session (RFC 8620: the client drops its data).
	$as( $ua, 'FileNode/set', $a, $edit( $other, array( 'shareWith/' . $pb => null ) ) );
	$check( ! isset( $session( $ub )->{$a} ), 'After the last revoke B\'s Session no longer lists A\'s Account' );
	$check( isset( $as( $ub, 'FileNode/get', $a, array( 'ids' => null ) )->error ), 'After the revoke B cannot use the Account' );
	$check( ! FileNode\readable_reference( false, array( 'owner_kind' => 'FileNode', 'owner_ref' => $n['s'], 'blob_id' => $blob ), $a, $ub ), 'After the revoke B cannot read the bytes' );
	$check( 404 === $download( $ub, $a, $blob ) && 200 === $download( $ua, $a, $blob ), 'After the revoke the download route refuses B; A still downloads' );

	// Destroying a shared Directory: share Private, then remove it with everything in it.
	// Other is shared again so the Account stays in B's Session after Private is gone.
	$both = $as( $ua, 'FileNode/set', $a, array( 'update' => (object) array( $n['private'] => (object) array( 'shareWith' => array( $pb => $read ) ), $other => (object) array( 'shareWith' => array( $pb => $read ) ) ) ) );
	$check( isset( $both->updated->{$n['private']}, $both->updated->{$other} ), 'A shares Private and Other with B' );
	$step = $as( $ub, 'FileNode/changes', $a, array( 'sinceState' => $since ) );
	$since = $step->newState;
	$inside = array( $n['private'], $n['inner'], $n['deep'], $n['p'], $x );
	$check( $same( $ids( $as( $ub, 'FileNode/get', $a, array( 'ids' => null ) )->list ), array_merge( $inside, array( $n['home'], $other ) ) ), 'B now discovers Private, what moved into it, and Other' );
	$gone = $as( $ua, 'FileNode/set', $a, array( 'destroy' => array( $n['private'] ), 'onDestroyRemoveChildren' => true ) );
	$check( in_array( $n['private'], $gone->destroyed ?? array(), true ), 'A destroys Private and its contents' );
	$step = $as( $ub, 'FileNode/changes', $a, array( 'sinceState' => $since ) );
	$check( $same( $step->destroyed, array_merge( $inside, array( $n['home'] ) ) ) && ! $step->created && ! $step->updated, 'Destroying the shared Directory reports it, its contents and the path as destroyed for B' );
	$check( 0 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE account_id=%s AND directory_id=%s', FileNode\table( 'shares' ), $a, $n['private'] ) ), 'No access list outlives its Directory' );
	$check( $same( $as( $uc, 'FileNode/changes', $a, array( 'sinceState' => $b_state ) )->destroyed ?? array( 'error' ), array( 'error' ) ) || isset( $as( $uc, 'FileNode/changes', $a, array( 'sinceState' => $b_state ) )->error ),
		'C never had access to the Account\'s change log' );

	// A path Directory holding a share and a private file: moving it never names the file to B.
	$since = $step->newState;
	$made = $as( $ua, 'FileNode/set', $a, array( 'create' => (object) array(
		'pp' => $folder( 'P' ), 'dd' => $folder( 'D', '#pp' ) + array( 'shareWith' => array( $pb => $read ) ), 'xx' => $file( 'x2.txt', $blob, '#pp' ), 'qq' => $folder( 'Q' ),
	) ) );
	[ $pp, $dd, $xx, $qq ] = array( $made->created->pp->id, $made->created->dd->id, $made->created->xx->id, $made->created->qq->id );
	$step = $as( $ub, 'FileNode/changes', $a, array( 'sinceState' => $since ) );
	$check( $same( $step->created, array( $pp, $dd ) ) && ! $step->updated && ! $step->destroyed, 'B is told of the share and its path, not of x2.txt or Q' );
	$since = $step->newState;
	$as( $ua, 'FileNode/set', $a, $edit( $pp, array( 'parentId' => $qq ) ) );
	$step = $as( $ub, 'FileNode/changes', $a, array( 'sinceState' => $since ) );
	$all = array_merge( $step->created, $step->updated, $step->destroyed );
	$check( ! in_array( $xx, $all, true ) && array( $qq ) === $step->created && in_array( $pp, $step->updated, true ) && ! $step->destroyed,
		'Moving the path Directory: Q appears as the new path, P is updated, x2.txt is never named' );
	$since = $step->newState;

	// Two changes read at once: D moves out of P, then P is removed. B saw P and Q as its path, so both are gone.
	$as( $ua, 'FileNode/set', $a, $edit( $dd, array( 'parentId' => null ) ) );
	$as( $ua, 'FileNode/set', $a, array( 'destroy' => array( $pp ), 'onDestroyRemoveChildren' => true ) );
	$step = $as( $ub, 'FileNode/changes', $a, array( 'sinceState' => $since ) );
	$check( $same( $step->destroyed, array( $pp, $qq ) ) && array( $dd ) === $step->updated && ! $step->created, 'Read together, a path removed after its share moved away is still reported destroyed' );
	$check( ! in_array( $xx, array_merge( $step->created, $step->updated, $step->destroyed ), true ), 'x2.txt is not named when it is destroyed either' );
	$since = $step->newState;
	$step = $as( $ub, 'FileNode/changes', $a, array( 'sinceState' => $since, 'maxChanges' => 1 ) );
	$check( ! $step->created && ! $step->updated && ! $step->destroyed, 'Nothing new for B' );

	// Rows written before schema 4 carry no per-Principal record: a recipient cannot calculate across them.
	$wpdb->update( FileNode\table( 'state' ), array( 'share_floor' => FileNode\clock( $a ) ), array( 'account_id' => $a ) );
	$check( 'cannotCalculateChanges' === ( $as( $ub, 'FileNode/changes', $a, array( 'sinceState' => $b_state ) )->error ?? null )
		&& isset( $as( $ua, 'FileNode/changes', $a, array( 'sinceState' => $b_state ) )->created ), 'A recipient state older than the migration must resync; the owner\'s does not' );
	$check( isset( $as( $ub, 'FileNode/changes', $a, array( 'sinceState' => 's' . FileNode\clock( $a ) ) )->created ), 'A recipient state from the migration point onward works' );

	// A role Directory seen only as a path does not reveal its role through query filters.
	FileNode\write_node( $a, 'nbin' . substr( md5( $a ), 0, 8 ), $folder( 'Bin' ) + array( 'role' => 'trash' ) );
	$bin = 'nbin' . substr( md5( $a ), 0, 8 );
	$check( isset( $as( $ua, 'FileNode/set', $a, array( 'create' => (object) array( 't' => $folder( 'T', $bin ) + array( 'shareWith' => array( $pb => $read ) ) ) ) )->created->t ), 'A shares a folder inside a role Directory' );
	$check( null === $as( $ub, 'FileNode/get', $a, array( 'ids' => array( $bin ) ) )->list[0]->role, 'get hides the role of the path Directory' );
	$check( ! in_array( $bin, $as( $ub, 'FileNode/query', $a, array( 'filter' => array( 'role' => 'trash' ) ) )->ids, true )
		&& ! in_array( $bin, $as( $ub, 'FileNode/query', $a, array( 'filter' => array( 'hasAnyRole' => true ) ) )->ids, true )
		&& in_array( $bin, $as( $ub, 'FileNode/query', $a, array( 'filter' => array( 'hasAnyRole' => false ) ) )->ids, true ), 'query filters see the same null role' );
	$check( in_array( $bin, $as( $ua, 'FileNode/query', $a, array( 'filter' => array( 'role' => 'trash' ) ) )->ids, true ), 'The owner still finds it by role' );
} finally {
	try {
		foreach ( $actors as $id ) {
			$account = \Axismundi\Jmap\account_id_for_actor( (int) $id );
			foreach ( array( 'nodes', 'state', 'changes', 'shares' ) as $table ) { $wpdb->delete( FileNode\table( $table ), array( 'account_id' => $account ) ); }
			$wpdb->delete( Blobs\refs_table(), array( 'account_identity_id' => $id, 'owner_kind' => 'FileNode' ) );
			$wpdb->delete( P\table(), array( 'actor_id' => $id ) );
			axismundi_actors_set_status( $id, 'tombstone' );
		}
		foreach ( $blobs as $blob ) {
			$wpdb->update( Blobs\uploads_table(), array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'blob_id' => $blob ) );
		}
		if ( $blobs ) { Blobs\expire(); }
		wp_set_current_user( $initial );
		foreach ( $users as $user ) { wp_delete_user( $user ); }
	} finally {
		foreach ( $filters as $key => $filter ) { remove_filter( 'pre_option_' . $key, $filter ); }
	}
}
echo "PASS $count FileNode share checks\n";
