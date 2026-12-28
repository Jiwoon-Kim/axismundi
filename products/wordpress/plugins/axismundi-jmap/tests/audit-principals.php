<?php
/**
 * The shared Principal directory's cutover, over real HTTP: a failed migration leaves it unready, the
 * Session then advertises nothing about Principals, Principal/get and /changes answer serverUnavailable
 * (not notFound or accountNotSupportedByMethod), and once the cause is gone the next load migrates and
 * every existing id answers again. The same holds for a user who reaches an Account only through a Todo
 * share (no delegation): no accountNotFound or notFound while unready, the shared list back after.
 * Uses the site's Todo-provisioned Accounts (run audit-todo-poc.php first) and its old Todo Principal
 * table. Run with wp eval-file and AX_JMAP_HTTP_ORIGIN=http://wordpress.
 */
defined( 'ABSPATH' ) || exit( 1 );
use Axismundi\Jmap\Principals as P;

global $wpdb;
$checks = 0;
$assert = static function ( bool $ok, string $label ) use ( &$checks ) : void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	++$checks; echo "PASS $label\n";
};
$origin = rtrim( getenv( 'AX_JMAP_HTTP_ORIGIN' ) ?: home_url(), '/' );
$host = wp_parse_url( home_url(), PHP_URL_HOST ) . ( wp_parse_url( home_url(), PHP_URL_PORT ) ? ':' . wp_parse_url( home_url(), PHP_URL_PORT ) : '' );
$base = '/wp-json/axismundi/jmap/v1';
$ids = static fn() => $wpdb->get_results( $wpdb->prepare( 'SELECT id,actor_id FROM %i ORDER BY id', P\table() ), ARRAY_A );
$stored_version = static fn() => $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, 'ax_jmap_principals_version' ) );

$assert( P\ready(), 'The directory is installed' );
$before = $ids();
$assert( count( $before ) > 0, 'The site has Account Principals to check' );
$has_legacy = null !== $wpdb->get_var( $wpdb->prepare( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', P\legacy_table() ) );
$assert( $has_legacy, 'The old Todo Principal table is there to migrate from' );

// A user whose Session carries the principals capability today.
$user = 0; $account = null;
foreach ( $before as $row ) {
	$id = \Axismundi\Jmap\account_id_for_actor( (int) $row['actor_id'] );
	$owner = $id ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT actor_author FROM %i WHERE id=%d', axismundi_actors_actors_table(), $row['actor_id'] ) ) : 0;
	if ( ! $owner || ! get_userdata( $owner ) ) { continue; }
	wp_set_current_user( $owner );
	if ( isset( ( new \Axismundi\Jmap\SessionProjector( \Axismundi\Jmap\runtime_registry() ) )->accounts( $owner )->accounts->{$id}->accountCapabilities->{P\CAPABILITY} ) ) { $user = $owner; $account = $id; break; }
}
$assert( $user > 0, 'Found an Account that advertises the principals capability' );

$apps = array();
$client = static function ( int $who ) use ( &$apps, $assert, $origin, $host, $base ) : array {
	$app = WP_Application_Passwords::create_new_application_password( $who, array( 'name' => 'Disposable Principal cutover fixture' ) );
	$assert( is_array( $app ), 'Temporary Application Password created' );
	$apps[] = array( $who, $app[1]['uuid'] );
	$auth = array( 'Authorization' => 'Basic ' . base64_encode( get_userdata( $who )->user_login . ':' . $app[0] ), 'Host' => $host, 'Content-Type' => 'application/json' );
	$http = static function ( string $method, string $path, string $body = '' ) use ( $origin, $auth ) : array {
		$r = wp_remote_request( $origin . $path, array( 'method' => $method, 'redirection' => 0, 'timeout' => 60, 'headers' => $auth, 'body' => $body ) );
		if ( is_wp_error( $r ) ) { throw new RuntimeException( $r->get_error_message() ); }
		return array( wp_remote_retrieve_response_code( $r ), json_decode( wp_remote_retrieve_body( $r ) ) );
	};
	$session = static fn() => $http( 'GET', $base . '/users/session' );
	$call = static function ( string $method, \stdClass $args, string $using = P\CAPABILITY ) use ( $http, $base ) : \stdClass {
		[ $code, $body ] = $http( 'POST', $base, wp_json_encode( array( 'using' => array( 'urn:ietf:params:jmap:core', $using ), 'methodCalls' => array( array( $method, $args, 'c' ) ) ) ) );
		if ( 200 !== $code || ! isset( $body->methodResponses[0] ) ) { throw new RuntimeException( "$method HTTP $code" ); }
		return (object) array( 'name' => $body->methodResponses[0][0], 'args' => $body->methodResponses[0][1] );
	};
	return array( $session, $call );
};
$todo = \Axismundi\Jmap\TodoPoc\CAPABILITY;
$users = $actors = array(); $list = null;

try {
	[ $session, $call ] = $client( $user );
	// A shared-only recipient: B's own personal Account, and A's list shared to B's Principal; no delegation.
	foreach ( array( 'subscriber', 'subscriber', 'administrator' ) as $role ) {
		$id = wp_insert_user( array( 'user_login' => 'axprin' . wp_generate_password( 10, false, false ), 'user_pass' => wp_generate_password(), 'role' => $role ) );
		$assert( ! is_wp_error( $id ), 'Fixture user created' );
		$users[] = (int) $id;
	}
	[ $ua, $ub, $admin ] = $users;
	foreach ( array( $ua, $ub ) as $who ) {
		$actor = axismundi_actors_get_for_user( $who ) ?: axismundi_actors_create_local( array( 'actor_type' => 'Person', 'initial_owner_user_id' => $who, 'personal_owner_user_id' => $who, 'display_name' => 'Principal audit' ) );
		$assert( $actor instanceof Axismundi_Actor, 'Fixture Actor' );
		$actors[] = $actor->get_identity_id();
	}
	[ $aa, $ab ] = array_map( static fn( $id ) => \Axismundi\Jmap\account_id_for_actor( (int) $id ), $actors );
	wp_set_current_user( $admin );
	$assert( true === \Axismundi\Jmap\TodoPoc\enable_account( $aa ) && true === \Axismundi\Jmap\TodoPoc\enable_account( $ab ), 'Todo enabled for both fixture Accounts' );
	$pb = P\for_account( $ab, true );
	wp_set_current_user( $ua );
	$made = \Axismundi\Jmap\TodoPoc\execute( wp_json_encode( array( 'using' => array( 'urn:ietf:params:jmap:core', $todo, P\CAPABILITY ), 'methodCalls' => array( array( 'TodoList/set', array( 'accountId' => $aa, 'create' => array( 'l' => array( 'name' => 'Shared to B', 'shareWith' => array( $pb => array( 'mayRead' => true, 'mayWrite' => false, 'mayAdmin' => false ) ) ) ) ), 'c' ) ) ) ) );
	$list = $made->methodResponses[0][1]->created->l->id ?? null;
	$assert( is_string( $list ), 'A shares a list with B\'s Principal' );
	$assert( null === \Axismundi\Jmap\resolve_account_actor( $aa, $ub ), 'B has no delegation to A\'s Account' );
	[ $b_session, $b_call ] = $client( $ub );
	[ $code, $doc ] = $b_session();
	$assert( 200 === $code && isset( $doc->accounts->{$aa}->accountCapabilities->{$todo} ), 'Ready: B sees A\'s Account through the share' );
	$got = $b_call( 'TodoList/get', (object) array( 'accountId' => $aa, 'ids' => array( $list ) ), $todo );
	$assert( 'TodoList/get' === $got->name && 1 === count( $got->args->list ?? array() ), 'Ready: B reads the shared list' );

	[ $code, $doc ] = $session();
	$assert( 200 === $code && isset( $doc->capabilities->{P\CAPABILITY} ) && isset( $doc->accounts->{$account}->accountCapabilities->{P\CAPABILITY} ), 'Ready: the Session advertises principals at both levels' );
	$state = $call( 'Principal/get', (object) array( 'accountId' => $account, 'ids' => null ) )->args->state;

	// Make the migration fail: an old row whose id differs from the one already carried over for its Actor.
	$victim = $wpdb->get_row( $wpdb->prepare( 'SELECT l.id,l.actor_id FROM %i l JOIN %i p ON p.id=l.id ORDER BY l.id LIMIT 1', P\legacy_table(), P\table() ), ARRAY_A );
	$assert( is_array( $victim ), 'An old row to disturb' );
	$wpdb->update( P\legacy_table(), array( 'id' => 'Paudit-cutover-mismatch' ), array( 'id' => $victim['id'] ) );
	update_option( 'ax_jmap_principals_version', '0', false );
	try {
		[ $code, $doc ] = $session(); // This request's load retries the migration, which must fail.
		$assert( '0' === $stored_version(), 'A migration whose (Actor, id) pairs do not match leaves the directory unready' );
		$caps = $doc->accounts->{$account}->accountCapabilities ?? new stdClass();
		$assert( 200 === $code && ! isset( $doc->capabilities->{P\CAPABILITY} ) && ! isset( $caps->{P\CAPABILITY} ) && ! isset( $caps->{P\OWNER} ),
			'Unready: the Session answers 200 and advertises principals nowhere, nor principals:owner' );
		$get = $call( 'Principal/get', (object) array( 'accountId' => $account, 'ids' => array( $before[0]['id'] ) ) );
		$assert( 'error' === $get->name && 'serverUnavailable' === ( $get->args->type ?? '' ), 'Unready: Principal/get from a client holding the old Session is serverUnavailable (got ' . ( $get->args->type ?? $get->name ) . ')' );
		$changes = $call( 'Principal/changes', (object) array( 'accountId' => $account, 'sinceState' => $state ) );
		$assert( 'error' === $changes->name && 'serverUnavailable' === ( $changes->args->type ?? '' ), 'Unready: Principal/changes is serverUnavailable (got ' . ( $changes->args->type ?? $changes->name ) . ')' );
		[ $code, $doc ] = $b_session();
		$assert( 200 === $code && ! isset( $doc->capabilities->{$todo} ) && ! isset( $doc->accounts->{$aa}->accountCapabilities->{$todo} ),
			'Unready: B\'s Session answers 200 and advertises Todo for neither the server nor A\'s Account' );
		foreach ( array( array( 'TodoList/get', (object) array( 'accountId' => $aa, 'ids' => array( $list ) ) ), array( 'Todo/query', (object) array( 'accountId' => $aa ) ) ) as [ $method, $args ] ) {
			$r = $b_call( $method, $args, $todo );
			$assert( 'error' === $r->name && 'serverUnavailable' === ( $r->args->type ?? '' ), "Unready: B's $method on A's Account is serverUnavailable, not accountNotFound or notFound (got " . ( $r->args->type ?? $r->name ) . ')' );
		}
	} finally {
		$wpdb->update( P\legacy_table(), array( 'id' => $victim['id'] ), array( 'id' => 'Paudit-cutover-mismatch' ) );
	}
	// The cause is gone: the next load retries and succeeds.
	[ $code, $doc ] = $session();
	$assert( '1' === $stored_version(), 'Retried: the next load migrates and marks the directory ready' );
	wp_cache_delete( 'ax_jmap_principals_version', 'options' ); // This process still holds the '0' it wrote.
	$assert( 200 === $code && isset( $doc->capabilities->{P\CAPABILITY} ) && isset( $doc->accounts->{$account}->accountCapabilities->{P\CAPABILITY} ), 'Retried: the Session advertises principals again' );
	$kept = array_map( 'json_encode', $ids() );
	$assert( array() === array_diff( array_map( 'json_encode', $before ), $kept ), 'Retried: every Actor keeps its id' );
	$get = $call( 'Principal/get', (object) array( 'accountId' => $account, 'ids' => array_column( $before, 'id' ) ) );
	$listed = array_map( static fn( $o ) => $o->id, $get->args->list ?? array() );
	$assert( 'Principal/get' === $get->name && count( $listed ) > 0 && array() === array_diff( $listed, array_column( $before, 'id' ) ), 'Retried: existing ids answer again' );
	$got = $b_call( 'TodoList/get', (object) array( 'accountId' => $aa, 'ids' => array( $list ) ), $todo );
	$assert( 'TodoList/get' === $got->name && 1 === count( $got->args->list ?? array() ) && true === $got->args->list[0]->myRights->mayRead, 'Retried: B reads the shared list again' );
} finally {
	if ( '1' !== $stored_version() ) { P\install(); }
	foreach ( $apps as [ $who, $uuid ] ) { WP_Application_Passwords::delete_application_password( $who, $uuid ); }
	$t = static fn( string $suffix ) => \Axismundi\Jmap\TodoPoc\table( $suffix );
	foreach ( $actors as $id ) {
		$account = \Axismundi\Jmap\account_id_for_actor( (int) $id );
		if ( $list ) { $wpdb->delete( $t( 'subscriptions' ), array( 'list_id' => $list ) ); }
		foreach ( array( 'todos', 'lists', 'changes', 'accounts' ) as $suffix ) { $wpdb->delete( $t( $suffix ), array( 'account_id' => $account ) ); }
		$wpdb->delete( P\table(), array( 'actor_id' => $id ) );
		$wpdb->delete( \Axismundi\Jmap\policies_table(), array( 'account_id' => $id ) );
		$wpdb->delete( \Axismundi\Jmap\accounts_table(), array( 'actor_id' => $id ) );
		foreach ( array( axismundi_actors_managers_table(), axismundi_actors_signing_keys_table(), axismundi_actors_keys_table(), axismundi_actors_endpoints_table(), axismundi_actors_addresses_table(), axismundi_actors_texts_table(), axismundi_actors_fetch_state_table(), axismundi_actors_asset_cache_table(), axismundi_actors_identity_relations_table() ) as $name ) { $wpdb->delete( $name, array( 'identity_id' => $id ) ); }
		$wpdb->delete( axismundi_actors_actors_table(), array( 'id' => $id ) );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $users as $who ) { wp_delete_user( $who ); }
	// Every personal Account gets a Principal at creation, the fixture users' signup Actors included.
	foreach ( $users as $who ) {
		$wpdb->query( $wpdb->prepare( 'DELETE p FROM %i p JOIN %i a ON a.id=p.actor_id WHERE a.actor_author=%d', P\table(), axismundi_actors_actors_table(), $who ) );
	}
}
$assert( $before === $ids(), 'Afterwards the directory holds exactly the Principals it started with' );
echo "PASS: {$checks} Principal directory checks\n";
