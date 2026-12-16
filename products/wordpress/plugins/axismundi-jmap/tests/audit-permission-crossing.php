<?php
/**
 * Permission crossing baseline (DESIGN-ACCOUNT-ENTITLEMENTS.md §14).
 *
 * Dev-only. Needs real HTTP for the C2S outbox: run inside wp-env with
 * AX_C2S_HTTP_ORIGIN=http://wordpress.
 *
 * Two kinds of failure, kept apart on purpose:
 *   - Fixture errors throw and abort: a user, Actor, cookie or provisioning step that does not
 *     work. A baseline that fails here proves nothing about permissions.
 *   - Existing behavior is a regression check. Known gaps are reported separately as
 *     [BASELINE][contract] or [BASELINE][permission] until the new store is available.
 *
 * Expected on the code before the entitlement slice (known-positive baseline). The failures are
 * not all bugs in today's code; keep the two meanings apart when reading the result:
 *   [contract]   set_account_access / save_account_role / set_account_role are missing.
 *   A5 is already a regression: a managers editor can publish, not access JMAP.
 *   Use legacy direct delegation for existing G behavior until the new storage exists.
 *   Per-operation denies, Replace and role inheritance require the new storage.
 * Acceptance after implementation includes, at once: A7 changes L1 only and leaves L2 in storage,
 * and A8 succeeds over JMAP while its C2S POST is refused.
 * Checks that must already pass: A5 outbox POST 201, A8 outbox POST 403, L1 written and L2
 * untouched in storage, the sanity checks.
 */
defined( 'ABSPATH' ) || exit( 1 );
if ( 'local' !== wp_get_environment_type() ) { throw new RuntimeException( 'Run this audit only in local wp-env.' ); }
require_once ABSPATH . 'wp-admin/includes/user.php';
use const Axismundi\Jmap\CORE;
use const Axismundi\Jmap\TodoPoc\{CAPABILITY, PRINCIPALS};
use function Axismundi\Jmap\TodoPoc\{execute, enable_account, install, table, principal_for_account};
use function Axismundi\Jmap\server;

global $wpdb;
$checks = 0;
$failed = array();
$regressions = array();
/** Fixture step: throws, because a broken fixture is not a permission result. */
$require = static function ( bool $ok, string $label ) : void {
	if ( ! $ok ) { throw new RuntimeException( 'Fixture error: ' . $label ); }
};
$check = static function ( bool $ok, string $label, string $kind = 'regression' ) use ( &$checks, &$failed, &$regressions ) : void {
	++$checks;
	if ( $ok ) { printf( "[PASS] %s\n", $label ); return; }
	$failed[] = $label;
	$required = in_array( $kind, array( 'regression', 'fixture' ), true ) || function_exists( 'Axismundi\\Jmap\\set_account_access' );
	if ( $required ) { $regressions[] = $label; }
	printf( "[%s][%s] %s\n", $required ? 'FAIL' : 'BASELINE', $kind, $label );
};

/*
 * The storage contract the implementation must provide (§5.3). Names are part of the brief;
 * change them here and in the brief together.
 */
$contract = array(
	'save_account_role'     => 'Axismundi\\Jmap\\save_account_role',     // ( slug, label, allow[], deny[] ) : true|WP_Error
	'delete_account_role'   => 'Axismundi\\Jmap\\delete_account_role',   // ( slug ) : true|WP_Error
	'set_account_role'      => 'Axismundi\\Jmap\\set_account_role',      // ( account_id, ?slug ) : true|WP_Error
	'set_account_access'    => 'Axismundi\\Jmap\\set_account_access',    // ( account_id, user_id, relation, preset, mode, allow[], deny[] ) : true|WP_Error
	'delete_account_access' => 'Axismundi\\Jmap\\delete_account_access', // ( account_id, user_id ) : true|WP_Error
);
$has = static fn( string $name ) : bool => function_exists( $contract[ $name ] );
$todo_permissions = array( 'jmapTodoListGet', 'jmapTodoListChanges', 'jmapTodoListCreate', 'jmapTodoListUpdate', 'jmapTodoListDestroy',
	'jmapTodoGet', 'jmapTodoChanges', 'jmapTodoQuery', 'jmapTodoQueryChanges', 'jmapTodoCreate', 'jmapTodoUpdate', 'jmapTodoDestroy', 'jmapBlobUpload', 'jmapBlobDownload' );
$role_slug = 'ax-audit-crossing-' . strtolower( wp_generate_password( 6, false, false ) );

$initial_user = get_current_user_id();
$cookies = $_COOKIE;
$users = array();
$identities = array();
$actor_uris = array();
$accounts = array();
$http_origin = getenv( 'AX_C2S_HTTP_ORIGIN' );
$host = wp_parse_url( home_url(), PHP_URL_HOST );
$port = wp_parse_url( home_url(), PHP_URL_PORT );
$host .= $port ? ':' . $port : '';

/** Logged-in cookie and REST nonce for one user, built the way a browser session gets them. */
$auth_for = static function ( int $user ) : array {
	wp_set_current_user( $user );
	$expires = time() + 3600;
	$token = WP_Session_Tokens::get_instance( $user )->create( $expires );
	$cookie = wp_generate_auth_cookie( $user, $expires, 'logged_in', $token );
	$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
	return array( 'Cookie' => LOGGED_IN_COOKIE . '=' . $cookie, 'X-WP-Nonce' => wp_create_nonce( 'wp_rest' ) );
};
/** @return array{0:int,1:string} HTTP status and the WP_Error code, so a refusal shows its reason. */
$post_outbox = static function ( Axismundi_Actor $actor, array $auth, string $key ) use ( &$http_origin, $host ) : array {
	$body = array( 'type' => 'Like', 'actor' => $actor->get_uri(), 'object' => 'https://example.test/crossing/' . wp_generate_uuid4(),
		'to' => array( 'https://www.w3.org/ns/activitystreams#Public' ) );
	$result = wp_remote_request( rtrim( $http_origin, '/' ) . '/wp-json/axismundi/activitypub/actors/' . $actor->get_uuid() . '/outbox', array(
		'method' => 'POST', 'timeout' => 30, 'redirection' => 0,
		'headers' => array_merge( array( 'Host' => $host, 'Content-Type' => 'application/activity+json', 'Idempotency-Key' => $key ), $auth ),
		'body' => wp_json_encode( $body ),
	) );
	if ( is_wp_error( $result ) ) { throw new RuntimeException( 'Fixture error: outbox HTTP failed: ' . $result->get_error_message() ); }
	$body = json_decode( wp_remote_retrieve_body( $result ), true );
	return array( (int) wp_remote_retrieve_response_code( $result ), (string) ( $body['code'] ?? '' ) );
};
$call = static function ( string $method, array $args ) : stdClass {
	$response = execute( json_encode( (object) array( 'using' => array( CORE, CAPABILITY, PRINCIPALS ),
		'methodCalls' => array( array( $method, (object) $args, 'x' ) ) ), JSON_THROW_ON_ERROR ) );
	$result = $response->methodResponses[0] ?? null;
	if ( ! is_array( $result ) || 'x' !== $result[2] ) { throw new RuntimeException( 'Fixture error: JMAP envelope lost the call' ); }
	return (object) array( 'name' => $result[0], 'args' => $result[1] );
};
$list_name = static function ( string $id ) use ( $wpdb ) : ?string {
	return $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM %i WHERE id=%s', table( 'lists' ), $id ) );
};
$new_user = static function ( string $role ) use ( &$users, $require ) : int {
	$id = wp_insert_user( array( 'user_login' => 'axcross' . strtolower( wp_generate_password( 10, false, false ) ), 'user_pass' => wp_generate_password( 32 ), 'role' => $role ) );
	$require( is_int( $id ), 'user created' );
	$users[] = $id;
	return $id;
};
/** Public, handled Actors so the C2S outbox can only refuse on authorization. */
$publish = static function ( Axismundi_Actor $actor ) use ( &$identities, &$actor_uris, $require ) : Axismundi_Actor {
	$id = $actor->get_identity_id();
	$identities[] = $id;
	$actor_uris[] = $actor->get_uri();
	$require( ! is_wp_error( axismundi_actors_register_handle( $id, 'axcross' . strtolower( wp_generate_password( 8, false, false ) ) ) ), 'handle registered' );
	axismundi_actors_set_status( $id, 'public' );
	$fresh = axismundi_actors_get_by_identity( $id );
	$require( $fresh instanceof Axismundi_Actor && 'public' === $fresh->get_status(), 'Actor public' );
	return $fresh;
};

add_filter( 'pre_http_request', $block_external = static function ( $pre, $args, $url ) use ( &$http_origin ) {
	return 0 === strpos( $url, rtrim( (string) $http_origin, '/' ) . '/' ) ? $pre : new WP_Error( 'audit_no_http', 'External HTTP blocked: ' . $url );
}, 10, 3 );

try {
	$require( is_string( $http_origin ) && 'http://wordpress' === rtrim( $http_origin, '/' ), 'AX_C2S_HTTP_ORIGIN must be http://wordpress' );
	install();
	foreach ( $contract as $name => $function ) { $check( $has( $name ), "Storage contract {$function}() exists (§5.3)", 'contract' ); }

	$admin = $new_user( 'administrator' );
	$u1 = $new_user( 'author' );
	$u2 = $new_user( 'subscriber' );
	$u3 = $new_user( 'editor' );
	$u4 = $new_user( 'author' );
	$u5 = $new_user( 'subscriber' ); // owner of A7 and the Group fixtures

	$personal = array();
	foreach ( array( $admin, $u1, $u2, $u3, $u4, $u5 ) as $user ) {
		$actor = axismundi_actors_ensure_for_user( $user );
		$require( $actor instanceof Axismundi_Actor, 'personal Actor created' );
		$personal[ $user ] = $publish( $actor );
	}
	/*
	 * Managed, non-personal Person Actors. Not Group: the outbox only lets a Person Like
	 * (axismundi_act_validate_reaction_actor), and that type rule is not what this audit asks.
	 * Permission must not depend on the Actor type (§5 L1), so a managed Person is the same case.
	 */
	$group = static function ( string $label ) use ( $u5, $publish, $require ) : Axismundi_Actor {
		$actor = axismundi_actors_create_local( array( 'actor_type' => 'Person', 'initial_owner_user_id' => $u5, 'display_name' => $label ) );
		$require( $actor instanceof Axismundi_Actor, 'managed Actor created' );
		return $publish( $actor );
	};
	$a5 = $group( 'Crossing A5' );
	$a8 = $group( 'Crossing A8' );
	$a2 = $publish( axismundi_actors_create_local( array( 'actor_type' => 'Group', 'initial_owner_user_id' => $u5, 'display_name' => 'Crossing A2' ) ) );
	$a3 = $publish( axismundi_actors_create_local( array( 'actor_type' => 'Group', 'initial_owner_user_id' => $u5, 'display_name' => 'Crossing A3' ) ) );
	$account = static fn( Axismundi_Actor $actor ) : string => \Axismundi\Jmap\account_id_for_actor( $actor->get_identity_id() );
	$aa1 = $account( $personal[ $u1 ] );
	$id2 = $account( $a2 );
	$id3 = $account( $a3 );
	$id4 = $account( $personal[ $u3 ] );
	$id6 = $account( $personal[ $u2 ] );
	$aa7 = $account( $personal[ $u5 ] ); // A7 is u5's personal Account
	$id5 = $account( $a5 );
	$id8 = $account( $a8 );
	$accounts = array( $aa1, $id2, $id3, $id4, $id5, $id6, $aa7, $id8, $account( $personal[ $u4 ] ) );

	// This control restores the legacy rows directly, before the new store is installed.
	if ( ! $has( 'set_account_access' ) ) {
		$capture = static function ( array $subjects ) : array {
			$variable = 'AX_JMAP_COMPAT_USER_IDS';
			$old = getenv( $variable );
			putenv( $variable . '=' . implode( ',', $subjects ) );
			ob_start();
			try {
				( static function () { require __DIR__ . '/entitlement-session-fingerprints.php'; } )();
				return json_decode( ob_get_contents(), true, 32, JSON_THROW_ON_ERROR );
			} finally {
				ob_end_clean();
				putenv( false === $old ? $variable : $variable . '=' . $old );
			}
		};
		$subjects = array( $u1, $u2, $u3 );
		$before = $capture( $subjects );
		$require( array_keys( $before ) === $subjects, 'fingerprint tool captures exactly the requested users' );
		wp_set_current_user( $admin );
		$require( true === enable_account( $aa1 ), 'known-positive: enable Todo on the temporary author Account' );
		$after_enable = $capture( $subjects );
		$check( array_keys( array_diff_assoc( $before, $after_enable ) ) === array( $u1 )
			&& array_keys( $after_enable ) === $subjects, 'Known positive: enabling Todo changes only the author Session fingerprint' );
		$owner_id = $personal[ $u1 ]->get_identity_id();
		$require( 2 === $wpdb->delete( \Axismundi\Jmap\policies_table(), array( 'account_id' => $owner_id ) )
			&& 1 === $wpdb->delete( table( 'accounts' ), array( 'account_id' => $aa1 ) )
			&& 1 === $wpdb->delete( table( 'principals' ), array( 'actor_id' => $owner_id ) ), 'known-positive: restore the unprovisioned fixture Account' );
		$check( $before === $capture( $subjects ), 'Known positive: restoring the Account restores every Session fingerprint' );
	}

	wp_set_current_user( $admin );
	foreach ( array( $aa1, $id2, $id3, $id4, $aa7, $id5, $id8 ) as $id ) { $require( true === enable_account( $id ), "Todo enabled on {$id}" ); }
	$require( true === axismundi_actors_set_principal_role( $a5->get_identity_id(), 'wp_user', $u1, 'editor' ), 'u1 is a managers editor of A5' );
	if ( $has( 'save_account_role' ) ) {
		$require( true === call_user_func( $contract['save_account_role'], $role_slug, 'Crossing audit', $todo_permissions, array() ), 'role saved' );
	}
	if ( $has( 'set_account_role' ) ) {
		foreach ( array( $aa7, $id8 ) as $id ) { $require( true === call_user_func( $contract['set_account_role'], $id, $role_slug ), "role set on {$id}" ); }
	}
	$grant = static function ( string $id, int $user, string $rights, string $mode = 'inherit', array $allow = array(), array $deny = array() ) use ( $has, $contract, $wpdb, $require ) {
		if ( $has( 'set_account_access' ) ) {
			$result = call_user_func( $contract['set_account_access'], $id, $user, 'delegate', $rights, $mode, $allow, $deny );
			$require( true === $result, "Grant for {$id} ({$rights}) saved" );
			return;
		}
		$require( 1 === $wpdb->insert( \Axismundi\Jmap\delegates_table(), array(
			'account_id' => \Axismundi\Jmap\account_actor( $id )->get_identity_id(), 'user_id' => $user, 'rights' => $rights,
		) ), "Legacy grant for {$id} ({$rights}) saved" );
	};
	$grant( $id2, $u1, 'write', 'inherit', array(), array( 'jmapTodoListDestroy' ) );
	$grant( $id2, $u2, 'read' );
	$grant( $id3, $u1, 'read', 'replace', array( 'jmapTodoListGet', 'jmapFileNodeShare' ) );
	$grant( $aa7, $u1, 'read' );
	$grant( $id8, $u4, 'write' );

	$visible = static function ( int $user, string $id ) : ?stdClass {
		wp_set_current_user( $user );
		return server()->accounts()->accounts->{$id} ?? null;
	};
	$check( false === $visible( $u1, $aa1 )?->isReadOnly, 'A1: author can write their own Account' );
	$check( false === $visible( $u1, $id2 )?->isReadOnly && true === $visible( $u2, $id2 )?->isReadOnly,
		'A2: the same Account is writable for u1 and read-only for u2' );
	$check( null === $visible( $admin, $id2 ), 'A2: site administration alone does not grant Account access' );
	$check( true === $visible( $u1, $id3 )?->isReadOnly, 'A3: read delegation is visible but not writable' );
	$a6 = $visible( $u2, $id6 );
	$check( true === $a6?->isPersonal && ! isset( $a6->accountCapabilities->{CAPABILITY} ),
		'A6: subscriber keeps their personal Account without enabling Todo' );

	wp_set_current_user( $u1 );
	$list2 = $call( 'TodoList/set', array( 'accountId' => $id2, 'create' => (object) array(
		'n' => (object) array( 'name' => 'Destroy deny fixture' ),
	) ) )->args->created->n->id ?? null;
	$require( is_string( $list2 ), 'A2 writer creates a disposable list' );
	$destroy = $call( 'TodoList/set', array( 'accountId' => $id2, 'destroy' => array( $list2 ) ) )->args;
	$check( 'forbidden' === ( $destroy->notDestroyed->{$list2}->type ?? null ) && 'Destroy deny fixture' === $list_name( $list2 ),
		'A2: per-user Destroy deny blocks deletion without widening the read delegate', 'permission' );

	// Sanity: authentication and the owner paths work, so later refusals are decisions.
	$auth1 = $auth_for( $u1 );
	$require( 201 === $post_outbox( $personal[ $u1 ], $auth1, 'sanity-' . wp_generate_uuid4() )[0], 'u1 can POST to its own outbox (cookie auth works)' );
	wp_set_current_user( $u5 );
	$p1 = principal_for_account( $aa1 );
	$require( is_string( $p1 ), 'u1 personal Account has a Principal' );
	wp_set_current_user( $u3 );
	$shared = $call( 'TodoList/set', array( 'accountId' => $id4, 'create' => (object) array(
		's' => (object) array( 'name' => 'Shared A4', 'shareWith' => (object) array( $p1 => (object) array( 'mayRead' => true, 'mayWrite' => false, 'mayAdmin' => false ) ) ),
		'p' => (object) array( 'name' => 'Private A4' ),
	) ) )->args;
	$require( isset( $shared->created->s->id, $shared->created->p->id ), 'A4 owner created shared and private lists' );
	$a4 = $visible( $u1, $id4 );
	$read_a4 = $call( 'TodoList/get', array( 'accountId' => $id4, 'ids' => array( $shared->created->s->id, $shared->created->p->id ) ) )->args;
	$check( false === $a4?->isPersonal && true === $a4?->isReadOnly,
		'A4: unsubscribed shared Account appears in Session as non-personal and read-only' );
	// principals:owner may name whose data it is (RFC 9670 section 1.5.2); it grants no methods.
	$check( array( CAPABILITY ) === array_values( array_diff( array_keys( get_object_vars( $a4->accountCapabilities ?? new stdClass() ) ), array( \Axismundi\Jmap\Principals\OWNER ) ) )
		&& null === \Axismundi\Jmap\resolve_account_actor( $id4, $u1 ), 'A4: only the shared capability (and its owner) is advertised and no direct grant is created' );
	$check( array( $shared->created->s->id ) === array_column( $read_a4->list ?? array(), 'id' )
		&& array( $shared->created->p->id ) === ( $read_a4->notFound ?? null ), 'A4: /get reads only the shared list' );
	wp_set_current_user( $u5 );
	$made = $call( 'TodoList/set', array( 'accountId' => $aa7, 'create' => (object) array(
		'l1' => (object) array( 'name' => 'L1', 'shareWith' => (object) array( $p1 => (object) array( 'mayRead' => true, 'mayWrite' => true, 'mayAdmin' => false ) ) ),
		'l2' => (object) array( 'name' => 'L2' ),
	) ) )->args;
	$l1 = $made->created->l1->id ?? null;
	$l2 = $made->created->l2->id ?? null;
	$require( is_string( $l1 ) && is_string( $l2 ), 'A7 owner created L1 (shared to u1, mayWrite) and L2' );

	// ---- A5: C2S only. Publishing works, JMAP must not see the Account.
	$auth1 = $auth_for( $u1 );
	$posted = $post_outbox( $a5, $auth1, 'a5-' . wp_generate_uuid4() );
	$check( 201 === $posted[0], 'A5: managers editor can POST to the managed outbox (C2S kept), got ' . implode( ' ', $posted ), 'regression' );
	wp_set_current_user( $u1 );
	$check( axismundi_actors_can_act_as( $a5, $u1 ), 'A5: can_act_as() stays true for the managers editor', 'regression' );
	$check( ! property_exists( server()->accounts()->accounts, $id5 ), 'A5: managed Account is absent from u1 JMAP Session (no G)', 'regression' );
	$check( null === \Axismundi\Jmap\resolve_account_actor( $id5, $u1 ), 'A5: engine does not resolve the Account for u1', 'regression' );
	$check( 'accountNotFound' === ( $call( 'TodoList/set', array( 'accountId' => $id5 ) )->args->type ?? null ),
		'A5: JMAP method rejects the managed Account as accountNotFound', 'regression' );
	$check( is_wp_error( \Axismundi\Jmap\Blobs\actor( $id5, true ) ), 'A5: blob upload authorization refuses u1 on the managed Account', 'regression' );

	// ---- A7: G read and S write on the same Account.
	wp_set_current_user( $u1 );
	$set = $call( 'TodoList/set', array( 'accountId' => $aa7, 'update' => (object) array(
		$l1 => (object) array( 'name' => 'L1 by u1' ),
		$l2 => (object) array( 'name' => 'L2 by u1' ),
	) ) )->args;
	$check( property_exists( $set->updated ?? new stdClass(), $l1 ), 'A7: the shared list L1 is updated in the mixed /set' );
	$check( 'forbidden' === ( $set->notUpdated->{$l2}->type ?? null ),
		'A7: L2 is refused per item as forbidden (readable via G, not writable), got ' . wp_json_encode( $set->notUpdated->{$l2} ?? $set->type ?? null ) );
	$check( 'L1 by u1' === $list_name( $l1 ), 'A7: storage holds the new L1 name' );
	$check( 'L2' === $list_name( $l2 ), 'A7: storage leaves L2 unchanged' );

	wp_set_current_user( $u5 );
	$revoke = $call( 'TodoList/set', array( 'accountId' => $aa7, 'update' => (object) array( $l1 => (object) array( 'shareWith' => null ) ) ) )->args;
	$require( property_exists( $revoke->updated ?? new stdClass(), $l1 ), 'A7 owner revoked the L1 share' );
	wp_set_current_user( $u1 );
	$after = $call( 'TodoList/set', array( 'accountId' => $aa7, 'update' => (object) array( $l1 => (object) array( 'name' => 'L1 after revoke' ) ) ) )->args;
	$check( 'forbidden' === ( $after->notUpdated->{$l1}->type ?? null ),
		'A7: after revocation L1 write is forbidden (G read remains), got ' . wp_json_encode( $after->notUpdated->{$l1} ?? $after->type ?? null ) );
	$check( 'L1 by u1' === $list_name( $l1 ), 'A7: storage keeps L1 unchanged after revocation' );
	$read = $call( 'TodoList/get', array( 'accountId' => $aa7, 'ids' => array( $l1, $l2 ) ) )->args;
	$ids = isset( $read->list ) ? array_column( array_map( 'get_object_vars', $read->list ), 'id' ) : array();
	sort( $ids );
	$want = array( $l1, $l2 );
	sort( $want );
	$check( $want === $ids, 'A7: G read still returns L1 and L2 after the share is gone, got ' . wp_json_encode( $read->type ?? $ids ) );
	$check( property_exists( server()->accounts()->accounts, $aa7 ), 'A7: Account stays in u1 Session through G after S is revoked' );

	// ---- A8: JMAP only. JMAP writes work, C2S must refuse.
	wp_set_current_user( $u4 );
	$check( ! axismundi_actors_can_act_as( $a8, $u4 ), 'A8: can_act_as() is false without a managers row', 'regression' );
	$auth4 = $auth_for( $u4 );
	$posted = $post_outbox( $a8, $auth4, 'a8-' . wp_generate_uuid4() );
	$check( array( 403, 'ax_c2s_forbidden' ) === $posted, 'A8: outbox POST is refused by authorization (403 ax_c2s_forbidden), got ' . implode( ' ', $posted ), 'regression' );
	wp_set_current_user( $u4 );
	$check( property_exists( server()->accounts()->accounts, $id8 ), 'A8: managed Account is in u4 Session through G' );
	$created = $call( 'TodoList/set', array( 'accountId' => $id8, 'create' => (object) array( 'n' => (object) array( 'name' => 'A8 list' ) ) ) )->args;
	$new = $created->created->n->id ?? null;
	$check( is_string( $new ) && 'A8 list' === $list_name( $new ), 'A8: JMAP /set create succeeds and is stored, got ' . wp_json_encode( $created->type ?? $created->notCreated ?? null ) );
	$check( ! is_wp_error( \Axismundi\Jmap\Blobs\actor( $id8, true ) ), 'A8: blob upload authorization admits u4 through G write' );
} finally {
	remove_filter( 'pre_http_request', $block_external, 10 );
	$_COOKIE = $cookies;
	wp_set_current_user( $initial_user );
	foreach ( $accounts as $id ) {
		foreach ( $users as $user ) { if ( $has( 'delete_account_access' ) ) { call_user_func( $contract['delete_account_access'], $id, $user ); } }
		if ( $has( 'set_account_role' ) ) { call_user_func( $contract['set_account_role'], $id, null ); }
	}
	if ( $has( 'delete_account_role' ) ) { call_user_func( $contract['delete_account_role'], $role_slug ); }
	foreach ( $actor_uris as $uri ) {
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE actor_uri=%s', axismundi_act_activities_table(), $uri ) ) as $row ) {
			$wpdb->delete( axismundi_act_inbox_table(), array( 'activity_id' => $row ) );
		}
		$wpdb->delete( axismundi_act_activities_table(), array( 'actor_uri' => $uri ) );
	}
	foreach ( $identities as $id ) {
		$account_id = \Axismundi\Jmap\account_id_for_actor( $id );
		foreach ( array( 'todos', 'lists', 'changes', 'accounts' ) as $suffix ) { $wpdb->delete( table( $suffix ), array( 'account_id' => $account_id ) ); }
		$wpdb->delete( table( 'principals' ), array( 'actor_id' => $id ) );
		$wpdb->delete( \Axismundi\Jmap\policies_table(), array( 'account_id' => $id ) );
		$wpdb->delete( \Axismundi\Jmap\accounts_table(), array( 'actor_id' => $id ) );
		$wpdb->delete( axismundi_actors_meta_table(), array( 'actor_id' => $id ) );
		$wpdb->delete( Axismundi_Act_Collections::table(), array( 'actor_identity_id' => $id ) );
		foreach ( array( axismundi_actors_managers_table(), axismundi_actors_signing_keys_table(), axismundi_actors_keys_table(), axismundi_actors_endpoints_table(), axismundi_actors_addresses_table(), axismundi_actors_texts_table(), axismundi_actors_fetch_state_table(), axismundi_actors_asset_cache_table(), axismundi_actors_identity_relations_table() ) as $name ) {
			$wpdb->delete( $name, array( 'identity_id' => $id ) );
		}
		$wpdb->delete( axismundi_actors_actors_table(), array( 'id' => $id ) );
		$wpdb->delete( axismundi_actors_identities_table(), array( 'id' => $id ) );
	}
	foreach ( $users as $user ) { wp_delete_user( $user ); }
}
$left = 0;
foreach ( $users as $user ) { $left += get_userdata( $user ) ? 1 : 0; }
foreach ( $identities as $id ) { $left += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE id=%d', axismundi_actors_actors_table(), $id ) ); }
$check( 0 === $left, 'Cleanup: no fixture user or Actor remains', 'fixture' );
printf( "Entitlements: %d checks, %d known baseline gaps\n", $checks, count( $failed ) - count( $regressions ) );
if ( $regressions ) {
	throw new RuntimeException( 'Unexpected entitlement audit failures: ' . implode( '; ', $regressions ) );
}
printf( "PASS: %d entitlement regression checks\n", $checks - count( $failed ) );
