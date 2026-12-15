<?php
/** Explicit Todo PoC provisioning and JMAP-owned Principal discovery. */
namespace Axismundi\Jmap\TodoPoc;

defined( 'ABSPATH' ) || exit;

use Axismundi\Jmap\{AccountCapability, Context, MethodError, Registry};
use function Axismundi\Jmap\{account_actor, account_actors, account_policy, copy_json, runtime_registry, server, set_account_policy};

/** Capability availability is policy AND resource access, not an Actor manager grant. */
function grant( string $account, int $user ) : ?AccountCapability {
	if ( '2' !== get_option( 'ax_jmap_todo_poc_version' ) || ! live_account( $account ) || ! user_can( $user, 'read' ) ) { return null; }
	global $wpdb;
	$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT account_id FROM %i WHERE account_id=%s', table( 'accounts' ), $account ) );
	if ( null === $exists ) { return null; }
	if ( operator( $account, $user ) ) { return new AccountCapability( new \stdClass(), true ); }
	$lists = visible_lists( $account, $user );
	if ( ! $lists && ! \Axismundi\Jmap\resolve_account_actor( $account, $user ) ) { return null; }
	$writable = false;
	foreach ( $lists as $row ) { $r = rights( $row, $user ); $writable = $writable || $r->mayWrite || $r->mayAdmin; }
	// isSubscribed is a per-user preference even on read-only content.
	return new AccountCapability( new \stdClass(), $writable );
}

function available( string $account, int $user ) : bool {
	$actor = account_actor( $account );
	$policy = $actor ? account_policy( $actor->get_identity_id(), CAPABILITY ) : null;
	return $policy && $policy->enabled && null !== grant( $account, $user );
}

function shared_accounts( int $user, bool $subscribed_only ) : array {
	if ( '2' !== get_option( 'ax_jmap_todo_poc_version' ) ) { return array(); }
	global $wpdb;
	$accounts = $wpdb->get_col( $wpdb->prepare( 'SELECT account_id FROM %i ORDER BY account_id', table( 'accounts' ) ) );
	$result = array();
	foreach ( $accounts as $account ) {
		if ( ! available( $account, $user ) ) { continue; }
		if ( operator( $account, $user ) ) {
			// The system Account's capability-based owner need not have an Actors grant row.
			if ( null === \Axismundi\Jmap\resolve_account_actor( $account, $user ) ) { $result[] = $account; }
			continue;
		}
		foreach ( visible_lists( $account, $user ) as $list ) {
			if ( ! $subscribed_only || subscribed( $list['id'], $user, $account ) ) { $result[] = $account; break; }
		}
	}
	return $result;
}

/** This is an explicit administrator operation, not a read-side entitlement repair. */
function enable_account( string $account ) {
	if ( ! current_user_can( 'manage_options' ) || ! live_account( $account ) ) { return new \WP_Error( 'ax_jmap_poc_forbidden', 'Site administration and a live Account are required.' ); }
	try {
		install();
		provision_todo_account( $account );
		$id = account_actor( $account )->get_identity_id();
		foreach ( array( CAPABILITY, PRINCIPALS ) as $uri ) {
			$result = set_account_policy( $id, $uri, true, new \stdClass(), runtime_registry() );
			if ( true !== $result ) { return $result; }
		}
		return true;
	} catch ( \Throwable $error ) { return new \WP_Error( 'ax_jmap_poc_storage', 'Todo provisioning failed.' ); }
}

function account_options( ?int $user = null ) : array {
	$user ??= get_current_user_id();
	$result = array();
	$actors = account_actors( $user );
	foreach ( shared_accounts( $user, false ) as $account ) { $actors[ $account ] = account_actor( $account ); }
	foreach ( $actors as $id => $actor ) {
		if ( ! live_account( $id ) ) { continue; }
		$result[] = array( 'id' => $id, 'name' => $actor->get_display_name(), 'canEnable' => user_can( $user, 'manage_options' ), 'canCreate' => operator( $id, $user ), 'enabled' => available( $id, $user ) );
	}
	return $result;
}

function directory_account( int $user ) : ?string {
	foreach ( account_options( $user ) as $option ) { if ( $option['enabled'] ) { return $option['id']; } }
	return null;
}

function decorate_account( \stdClass $object, \Axismundi_Actor $actor, int $user ) : \stdClass {
	if ( ! isset( $object->accountCapabilities->{CAPABILITY} ) ) { return $object; }
	$account = \Axismundi\Jmap\account_id_from_uuid( $actor->get_uuid() );
	$id = principal_for_account( $account );
	if ( null !== $id ) {
		$object->accountCapabilities->{PRINCIPAL_OWNER} = (object) array( 'accountIdForPrincipal' => directory_account( $user ) ?? $account, 'principalId' => $id );
	}
	return $object;
}

/** This PoC directory only includes explicitly provisioned, live Accounts. */
function current_user_principal( int $user ) : ?string {
	$ids = array();
	foreach ( account_actors( $user ) as $account => $actor ) {
		if ( ! \Axismundi\Jmap\account_is_personal( $actor, $user ) || ! live_account( $account ) ) { continue; }
		$id = principal_for_account( $account );
		if ( null !== $id ) { $ids[] = $id; }
	}
	// Never substitute a managed Account's owner or guess among personal identities.
	return 1 === count( $ids ) ? $ids[0] : null;
}

function principal_objects( int $user ) : array {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id,actor_id FROM %i WHERE actor_id IS NOT NULL ORDER BY id', table( 'principals' ) ), ARRAY_A );
	check_db();
	$result = array();
	foreach ( $rows as $row ) {
		$id = \Axismundi\Jmap\account_id_for_actor( (int) $row['actor_id'] );
		$actor = $id ? account_actor( $id ) : null;
		if ( ! $actor || ! live_account( $id ) ) { continue; }
		$accounts = new \stdClass();
		if ( available( $id, $user ) ) {
			$accounts->{$id} = ( new \Axismundi\Jmap\SessionProjector( runtime_registry() ) )->authorize( $id, $user, CAPABILITY, false );
		}
		$ids = array_keys( get_object_vars( $accounts ) );
		$result[] = (object) array( 'id' => $row['id'], 'type' => 'other',
			'name' => \Axismundi\Jmap\account_label( $actor ), 'description' => null, 'email' => null, 'timeZone' => null,
			'capabilities' => (object) array( CAPABILITY => (object) array( 'accountId' => $ids[0] ?? null, 'mayShareWith' => true ) ),
			'accounts' => $ids ? $accounts : null );
	}
	return $result;
}

function principal_state( string $account, int $user, ?array $objects = null ) : string {
	return hash_hmac( 'sha256', $account . ':' . $user . ':' . wp_json_encode( $objects ?? principal_objects( $user ) ), wp_salt( 'auth' ) );
}

function principal_get( \stdClass $args, Context $context ) : \stdClass {
	$objects = principal_objects( $context->user_id );
	$indexed = array();
	foreach ( $objects as $o ) { $indexed[ $o->id ] = $o; }
	$ids = $args->ids ?? array_keys( $indexed );
	if ( ! is_array( $ids ) || ! array_is_list( $ids ) ) { throw new MethodError( 'invalidArguments' ); }
	$list = $missing = array();
	foreach ( $ids as $id ) {
		if ( ! \Axismundi\Jmap\valid_id( $id ) ) { throw new MethodError( 'invalidArguments' ); }
		if ( isset( $indexed[ $id ] ) ) { $list[] = select_properties( $indexed[ $id ], $args->properties ?? null ); } else { $missing[] = $id; }
	}
	return (object) array( 'accountId' => $args->accountId, 'state' => principal_state( $args->accountId, $context->user_id, $objects ), 'list' => $list, 'notFound' => $missing );
}

function register( Registry $registry ) : void {
	foreach ( array( CAPABILITY, PRINCIPALS, PRINCIPAL_OWNER ) as $uri ) { $registry->register_capability( $uri ); }
	foreach ( array( 'Todo', 'TodoList' ) as $type ) {
		$registry->register_type( $type, CAPABILITY, 'https://jmap.io/spec/rfc9670/#section-4.1' );
		$registry->register_method( $type . '/get', CAPABILITY, static fn( $a, $c ) => read_method( $a, $c, $type ), true );
		$registry->register_method( $type . '/set', CAPABILITY, static fn( $a, $c ) => set_objects( $a, $c, $type ), true );
		$registry->register_method( $type . '/changes', CAPABILITY, static fn( $a, $c ) => read_method( $a, $c, $type, true ), true );
	}
	$registry->register_method( 'Todo/query', CAPABILITY, __NAMESPACE__ . '\\todo_query', true );
	$registry->register_method( 'Todo/queryChanges', CAPABILITY, __NAMESPACE__ . '\\todo_query_changes', true );
	$registry->register_method( 'Todo/copy', CAPABILITY, __NAMESPACE__ . '\\todo_copy', true, true );
	$registry->register_type( 'Principal', PRINCIPALS, 'https://jmap.io/spec/rfc9670/#section-2' );
	$registry->register_method( 'Principal/get', PRINCIPALS, __NAMESPACE__ . '\\principal_get', true );
	$registry->register_method( 'Principal/changes', PRINCIPALS, static function ( $a, $c ) {
		$current = principal_state( $a->accountId, $c->user_id );
		if ( ! is_string( $a->sinceState ?? null ) ) { throw new MethodError( 'invalidArguments' ); }
		if ( ! hash_equals( $current, $a->sinceState ) ) { throw new MethodError( 'cannotCalculateChanges' ); }
		return (object) array( 'accountId' => $a->accountId, 'oldState' => $current, 'newState' => $current, 'hasMoreChanges' => false, 'created' => array(), 'updated' => array(), 'destroyed' => array() );
	}, true );
	$registry->register_account_provider( CAPABILITY, new \stdClass(), static fn( $actor, $user ) => grant( \Axismundi\Jmap\account_id_from_uuid( $actor->get_uuid() ), $user ), 'todo_poc', null, __NAMESPACE__ . '\\shared_accounts' );
	$registry->register_account_provider( PRINCIPALS, new \stdClass(), static fn( $actor, $user ) => available( \Axismundi\Jmap\account_id_from_uuid( $actor->get_uuid() ), $user )
		? new AccountCapability( (object) array( 'currentUserPrincipalId' => current_user_principal( $user ) ), false ) : null, 'principals_poc' );
}

/** Admin transport exercises the same registry, engine and live Account resolver. */
function execute( string $json ) : \stdClass {
	return \Axismundi\Jmap\execute_json( $json );
}

function retire_principal( int $actor, string $status ) : void {
	if ( 'tombstone' !== $status || '2' !== get_option( 'ax_jmap_todo_poc_version' ) ) { return; }
	global $wpdb;
	$id = \Axismundi\Jmap\account_id_for_actor( $actor );
	$principal = $id ? principal_for_account( $id ) : null;
	if ( null !== $principal ) {
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT account_id FROM %i', table( 'accounts' ) ) ) as $account ) {
			begin( $account );
			try {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE account_id=%s', table( 'lists' ), $account ), ARRAY_A );
				foreach ( $rows as $row ) {
					$shares = json_decode( $row['shares_json'], false, 32, JSON_THROW_ON_ERROR );
					if ( ! $shares instanceof \stdClass || ! property_exists( $shares, $principal ) ) { continue; }
					unset( $shares->{$principal} );
					if ( false === $wpdb->update( table( 'lists' ), array( 'shares_json' => wp_json_encode( get_object_vars( $shares ) ? $shares : null ) ), array( 'id' => $row['id'] ) ) ) { throw new \RuntimeException( 'Share cleanup failed.' ); }
					record_change( $account, 'TodoList', $row['id'], 'update' );
					bump_acl_revision( $account );
				}
				commit();
			} catch ( \Throwable $error ) { rollback(); throw $error; }
		}
	}
}

add_action( 'axismundi_jmap_register', __NAMESPACE__ . '\\register' );
add_filter( 'axismundi_jmap_account_projection', __NAMESPACE__ . '\\decorate_account', 10, 3 );
add_action( 'axismundi_actors_status_changed', __NAMESPACE__ . '\\retire_principal', 10, 2 );
add_action( 'deleted_user', static function ( int $user ): void {
	if ( '2' !== get_option( 'ax_jmap_todo_poc_version' ) ) { return; }
	global $wpdb;
	$wpdb->delete( table( 'subscriptions' ), array( 'user_id' => $user ) );
} );
