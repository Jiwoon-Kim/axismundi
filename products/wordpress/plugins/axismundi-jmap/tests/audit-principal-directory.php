<?php
/**
 * Principal directory scope (RFC 9670 sections 2.1, 2.3, 2.4). wp eval-file as UID 33:33 with the FileNode
 * plugin active. Three disposable users with personal Accounts: A, B, C. Checks that a closed directory lists
 * only the user's own and related Principals, that a whole-name query or a named id still reaches anyone,
 * that knowing an id exposes no Account, that an open directory lists everyone, and that Principal/set
 * refuses every change.
 */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }
require_once ABSPATH . 'wp-admin/includes/user.php';
use Axismundi\Jmap\Principals as P;
use const Axismundi\Jmap\CORE;
global $wpdb;
$count = 0;
$check = static function ( bool $ok, string $label ) use ( &$count ) : void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	++$count;
	echo "PASS $label\n";
};
$initial = get_current_user_id();
$users = $actors = array();
$option = get_option( 'ax_jmap_principal_directory_open', null );
$fn = \Axismundi\Jmap\FileNode\CAPABILITY;
$call = static function ( int $user, string $method, string $account, array $args = array() ) use ( $fn ) {
	wp_set_current_user( $user );
	$request = array( 'using' => array( CORE, P\CAPABILITY, $fn ), 'methodCalls' => array( array( $method, (object) ( $args + array( 'accountId' => $account ) ), 'c' ) ) );
	$response = \Axismundi\Jmap\execute_json( json_encode( $request, JSON_THROW_ON_ERROR ) )->methodResponses[0];
	return 'error' === $response[0] ? (object) array( 'error' => $response[1]->type ) : $response[1];
};
$same = static function ( array $a, array $b ) : bool { sort( $a ); sort( $b ); return $a === $b; };
$listed = static fn( $r ) => array_map( static fn( $o ) => $o->id, $r->list ?? array() );
try {
	delete_option( 'ax_jmap_principal_directory_open' );
	$check( P\ready() && ! P\directory_open(), 'The directory is closed by default' );
	foreach ( array( 'a', 'b', 'c' ) as $label ) {
		$user = wp_insert_user( array( 'user_login' => 'axpdir' . $label . wp_generate_password( 6, false ), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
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

	// Closed: each user lists only themselves.
	$check( array( $pa ) === $listed( $call( $ua, 'Principal/get', $a, array( 'ids' => null ) ) ), 'Closed: A lists only their own Principal' );
	$named = $call( $ua, 'Principal/get', $a, array( 'ids' => array( $pb, 'Pnot-a-principal' ) ) );
	$b_obj = $named->list[0] ?? null;
	$check( $b_obj && $pb === $b_obj->id && 'individual' === $b_obj->type && is_string( $b_obj->name ) && '' !== $b_obj->name
		&& array( 'Pnot-a-principal' ) === $named->notFound, 'A named id answers for any live Principal: individual, with a name' );
	$check( property_exists( $b_obj, 'accounts' ) && null === $b_obj->email && null === $b_obj->accounts, 'Knowing an id exposes no email and no Account of B' );
	$check( null === ( $b_obj->capabilities->{'urn:ietf:params:jmap:todo'}->accountId ?? null ), 'Service entries name no Account A cannot reach' );
	$b_name = $b_obj->name;
	$self = $call( $ua, 'Principal/get', $a, array( 'ids' => array( $pa ) ) )->list[0];
	$check( isset( $self->accounts->{$a} ) && null === $self->email, 'A\'s own Principal lists A\'s Account, still without email' );

	// Closed query: whole name reaches anyone, a fragment reaches nobody outside.
	$part = substr( $b_name, -5 ); // B's own random tail: not part of A's or C's name
	$check( array() === $call( $ua, 'Principal/query', $a, array( 'filter' => array( 'text' => $part ) ) )->ids, 'Closed: a fragment of B\'s name finds nothing' );
	$check( array( $pb ) === $call( $ua, 'Principal/query', $a, array( 'filter' => array( 'name' => $b_name ) ) )->ids
		&& array( $pb ) === $call( $ua, 'Principal/query', $a, array( 'filter' => array( 'text' => strtoupper( $b_name ) ) ) )->ids,
		'Closed: B\'s whole name finds B, case-insensitively, by name or text' );
	$check( array() === $call( $ua, 'Principal/query', $a, array( 'filter' => array( 'email' => '@' ) ) )->ids, 'Email search matches nothing: no Principal has an email' );
	$check( 'unsupportedFilter' === ( $call( $ua, 'Principal/query', $a, array( 'filter' => array( 'nickname' => 'x' ) ) )->error ?? null )
		&& 'unsupportedSort' === ( $call( $ua, 'Principal/query', $a, array( 'sort' => array( array( 'property' => 'email' ) ) ) )->error ?? null ), 'Unknown filters and sorts are refused' );

	// A shares a folder with B: they become related, in both directions. C stays outside.
	$state = $call( $ua, 'Principal/get', $a, array( 'ids' => null ) )->state;
	$dir = $call( $ua, 'FileNode/set', $a, array( 'create' => (object) array( 'd' => array( '@type' => 'Directory', 'name' => 'For B', 'parentId' => null, 'shareWith' => array( $pb => array( 'mayRead' => true ) ) ) ) ) );
	$check( isset( $dir->created->d->id ), 'A shares a folder with B' );
	$check( $same( $listed( $call( $ua, 'Principal/get', $a, array( 'ids' => null ) ) ), array( $pa, $pb ) ), 'A now lists B, whom A shares with' );
	$check( $state !== $call( $ua, 'Principal/get', $a, array( 'ids' => null ) )->state, 'The directory state moves when A\'s relations change' );
	$check( $same( $listed( $call( $ub, 'Principal/get', $b, array( 'ids' => null ) ) ), array( $pa, $pb ) ), 'B now lists A, who shares with B' );
	$a_name = $self->name;
	$check( array( $pa ) === $call( $ub, 'Principal/query', $b, array( 'filter' => array( 'text' => substr( $a_name, -5 ) ) ) )->ids
		|| in_array( $pa, $call( $ub, 'Principal/query', $b, array( 'filter' => array( 'text' => substr( $a_name, -5 ) ) ) )->ids, true ), 'B finds A by a fragment: they are related' );
	$check( array( $pc ) === $listed( $call( $uc, 'Principal/get', $c, array( 'ids' => null ) ) ), 'C still lists only themselves' );
	$owner = $call( $ub, 'Principal/get', $b, array( 'ids' => array( $pa ) ) )->list[0];
	$check( isset( $owner->accounts->{$a} ) && ! isset( $owner->accounts->{$b} ), 'B sees the Account A shares with them on A\'s Principal, and nothing else' );
	$both = $call( $ua, 'Principal/query', $a, array( 'filter' => array( 'name' => $b_name ) ) );
	$none = $call( $ua, 'Principal/query', $a, array( 'filter' => array( 'name' => $b_name . '-x' ) ) );
	$check( $both->queryState !== $none->queryState, 'queryState follows the result, not only the visible scope' );
	$check( 'invalidArguments' === ( $call( $ua, 'Principal/query', $a, array( 'anchor' => $pa, 'anchorOffset' => '1' ) )->error ?? null ), 'A string anchorOffset is invalidArguments' );
	// A delegates read access to C, and also shares a folder with B: C must not be related to B through A.
	$granted = $wpdb->insert( \Axismundi\Jmap\delegates_table(), array( 'account_id' => (int) $actors[0], 'user_id' => $uc, 'rights' => 'read' ) );
	$check( 1 === $granted && isset( \Axismundi\Jmap\account_actors( $uc )[ $a ] ), 'A delegates read access to C' );
	$check( ! in_array( $pb, $listed( $call( $uc, 'Principal/get', $c, array( 'ids' => null ) ) ), true ), 'C, A\'s delegate, is not related to B whom A shares with' );
	$wpdb->delete( \Axismundi\Jmap\delegates_table(), array( 'account_id' => (int) $actors[0], 'user_id' => $uc ) );

	// principals:owner (RFC 9670 section 1.5.2) on the Account A shares with B.
	$session = static fn( int $user ) => wp_set_current_user( $user ) ? ( new \Axismundi\Jmap\SessionProjector( \Axismundi\Jmap\runtime_registry() ) )->accounts( $user )->accounts : null;
	$shared = $session( $ub )->{$a} ?? null;
	$owner_cap = $shared->accountCapabilities->{P\OWNER} ?? null;
	$check( $shared && isset( $shared->accountCapabilities->{$fn} ) && $owner_cap && $pa === $owner_cap->principalId && $b === $owner_cap->accountIdForPrincipal,
		'B\'s Session: A\'s shared Account names A\'s Principal as owner, to be read in B\'s own Account' );
	$check( ! isset( $shared->accountCapabilities->{P\CAPABILITY} ) && isset( $session( $ub )->{$b}->accountCapabilities->{P\CAPABILITY} ),
		'The shared Account carries no principals methods; B\'s own Account does' );
	$check( 'accountNotSupportedByMethod' === ( $call( $ub, 'Principal/get', $a, array( 'ids' => null ) )->error ?? null ), 'Principal/get on the shared Account is refused' );
	$read = $call( $ub, 'Principal/get', $owner_cap->accountIdForPrincipal, array( 'ids' => array( $owner_cap->principalId ) ) );
	$check( $pa === ( $read->list[0]->id ?? null ) && $a_name === $read->list[0]->name, 'B reads the owner\'s Principal with the two ids from the Session' );
	$mine = $session( $ua )->{$a}->accountCapabilities->{P\OWNER} ?? null;
	$check( $mine && $pa === $mine->principalId && $a === $mine->accountIdForPrincipal, 'A\'s own Account names A as owner' );
	$revoke = $call( $ua, 'FileNode/set', $a, array( 'update' => (object) array( $dir->created->d->id => array( 'shareWith' => null ) ) ) );
	$check( isset( $revoke->updated ) && ! isset( $session( $ub )->{$a} ), 'Revoking the last share drops A\'s Account, and its owner entry, from B\'s Session' );

	// Open: everyone lists and searches the site.
	update_option( 'ax_jmap_principal_directory_open', '1', false );
	$all = $listed( $call( $uc, 'Principal/get', $c, array( 'ids' => null ) ) );
	$check( P\directory_open() && ! array_diff( array( $pa, $pb, $pc ), $all ), 'Open: C lists everyone' );
	$check( in_array( $pb, $call( $uc, 'Principal/query', $c, array( 'filter' => array( 'text' => $part ) ) )->ids, true ), 'Open: a fragment finds B' );
	$seen = $call( $uc, 'Principal/get', $c, array( 'ids' => array( $pb ) ) )->list[0] ?? null;
	$check( $seen && property_exists( $seen, 'accounts' ) && null === $seen->accounts, 'Open: listing B still exposes no Account of B to C' );
	$page = $call( $uc, 'Principal/query', $c, array( 'sort' => array( array( 'property' => 'name' ) ), 'limit' => 1, 'calculateTotal' => true ) );
	$check( 1 === count( $page->ids ) && $page->total >= 3 && 0 === $page->position, 'Open: query pages with limit and total' );
	update_option( 'ax_jmap_principal_directory_open', '0', false );

	// Principal/set refuses every change.
	$set = $call( $ua, 'Principal/set', $a, array( 'create' => (object) array( 'n' => array( 'name' => 'x' ) ), 'update' => (object) array( $pa => array( 'name' => 'Spoof' ) ), 'destroy' => array( $pb ) ) );
	$check( 'forbidden' === ( $set->notCreated->n->type ?? null ) && 'forbidden' === ( $set->notUpdated->{$pa}->type ?? null )
		&& 'forbidden' === ( $set->notDestroyed->{$pb}->type ?? null ) && null === $set->updated, 'Principal/set refuses create, update and destroy' );
	$check( $self->name === $call( $ua, 'Principal/get', $a, array( 'ids' => array( $pa ) ) )->list[0]->name, 'A\'s name is unchanged' );
	$check( 'stateMismatch' === ( $call( $ua, 'Principal/set', $a, array( 'ifInState' => 'stale' ) )->error ?? null ), 'Principal/set checks ifInState' );
} finally {
	try {
		foreach ( $actors as $id ) {
			$account = \Axismundi\Jmap\account_id_for_actor( (int) $id );
			foreach ( array( 'nodes', 'state', 'changes', 'shares' ) as $t ) { $wpdb->delete( \Axismundi\Jmap\FileNode\table( $t ), array( 'account_id' => $account ) ); }
			$wpdb->delete( P\table(), array( 'actor_id' => $id ) );
			$wpdb->delete( \Axismundi\Jmap\delegates_table(), array( 'account_id' => (int) $id ) );
			axismundi_actors_set_status( $id, 'tombstone' );
		}
		wp_set_current_user( $initial );
		foreach ( $users as $user ) { wp_delete_user( $user ); }
	} finally {
		if ( null === $option ) { delete_option( 'ax_jmap_principal_directory_open' ); } else { update_option( 'ax_jmap_principal_directory_open', $option, false ); }
	}
}
echo "PASS $count Principal directory scope checks\n";
