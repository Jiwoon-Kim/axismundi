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
	return $actor && \Axismundi\Jmap\account_capability_allowed( $actor->get_identity_id(), CAPABILITY, runtime_registry() ) && null !== grant( $account, $user );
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
		if ( ! \Axismundi\Jmap\Principals\ready() ) { \Axismundi\Jmap\Principals\install(); }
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

// The Principal directory is shared (modules/rfc9670); these names stay for existing callers.
function current_user_principal( int $user, ?string $account = null ) : ?string { return \Axismundi\Jmap\Principals\current_user_principal( $user, $account ); }
function principal_objects( int $user ) : array { return \Axismundi\Jmap\Principals\objects( $user ); }
function principal_state( string $account, int $user, ?array $objects = null ) : string { return \Axismundi\Jmap\Principals\state( $account, $user, $objects ); }

/** Todo's entry in a Principal's capabilities (RFC 9670 section 4.1). */
function describe_principal( string $account, int $user, bool $available ) : \stdClass {
	return (object) array( 'accountId' => $available ? $account : null, 'mayShareWith' => true );
}

function register( Registry $registry ) : void {
	$registry->register_capability( CAPABILITY );
	// Todo shares are keyed by Principal id: until the directory is ready nobody's rights can be decided.
	add_filter( 'axismundi_jmap_capability_ready', static fn( bool $ready, string $uri ) : bool => $ready && ( CAPABILITY !== $uri || \Axismundi\Jmap\Principals\ready() ), 10, 2 );
	foreach ( array( 'Todo', 'TodoList' ) as $type ) {
		$registry->register_type( $type, CAPABILITY, 'https://jmap.io/spec/rfc9670/#section-4.1' );
		$registry->register_method( $type . '/get', CAPABILITY, static fn( $a, $c ) => read_method( $a, $c, $type ), true );
		$registry->register_method( $type . '/set', CAPABILITY, static fn( $a, $c ) => set_objects( $a, $c, $type ), true );
		$registry->register_method( $type . '/changes', CAPABILITY, static fn( $a, $c ) => read_method( $a, $c, $type, true ), true );
	}
	$registry->register_method( 'Todo/query', CAPABILITY, __NAMESPACE__ . '\\todo_query', true );
	$registry->register_method( 'Todo/queryChanges', CAPABILITY, __NAMESPACE__ . '\\todo_query_changes', true );
	$registry->register_method( 'Todo/copy', CAPABILITY, __NAMESPACE__ . '\\todo_copy', true, true );
	$registry->register_account_provider( CAPABILITY, new \stdClass(), static fn( $actor, $user ) => grant( \Axismundi\Jmap\account_id_from_uuid( $actor->get_uuid() ), $user ), 'todo_poc', null, __NAMESPACE__ . '\\shared_accounts' );
	// Todo data can be shared with Principals: the shared directory lists it (modules/rfc9670).
	\Axismundi\Jmap\Principals\register_service( CAPABILITY, __NAMESPACE__ . '\\available', __NAMESPACE__ . '\\describe_principal',
		static fn( int $user ) : array => array_column( array_filter( account_options( $user ), static fn( $o ) => $o['enabled'] ), 'id' ),
		__NAMESPACE__ . '\\related_principals' );
}

/** Owners of Accounts whose lists are shared with the user, and Principals the user's Accounts share lists with. */
function related_principals( int $user ) : array {
	if ( '2' !== get_option( 'ax_jmap_todo_poc_version' ) ) { return array(); }
	$ids = array();
	foreach ( shared_accounts( $user, false ) as $account ) {
		$id = \Axismundi\Jmap\Principals\for_account( (string) $account );
		if ( null !== $id ) { $ids[] = $id; }
	}
	global $wpdb;
	// Outgoing: only the user's own personal Account (see FileNode related_principals()).
	foreach ( account_actors( $user ) as $account => $actor ) {
		if ( ! \Axismundi\Jmap\account_is_personal( $actor, $user ) ) { continue; }
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT shares_json FROM %i WHERE account_id=%s', table( 'lists' ), (string) $account ) ) as $json ) {
			$shares = json_decode( (string) $json, true );
			if ( is_array( $shares ) ) { $ids = array_merge( $ids, array_map( 'strval', array_keys( array_filter( $shares, static fn( $r ) => is_array( $r ) && in_array( true, $r, true ) ) ) ) ); }
		}
	}
	return $ids;
}

/** Admin transport exercises the same registry, engine and live Account resolver. */
function execute( string $json ) : \stdClass {
	return \Axismundi\Jmap\execute_json( $json );
}

function retire_principal( int $actor, string $status ) : void {
	if ( 'tombstone' !== $status || '2' !== get_option( 'ax_jmap_todo_poc_version' ) ) { return; }
	// Never fail an Actor's status change over this cleanup; until the directory is ready it has no rows.
	if ( ! \Axismundi\Jmap\Principals\ready() ) { error_log( 'JMAP Todo share cleanup skipped: Principal directory not ready.' ); return; }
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
add_action( 'axismundi_actors_status_changed', __NAMESPACE__ . '\\retire_principal', 10, 2 );
add_action( 'deleted_user', static function ( int $user ): void {
	if ( '2' !== get_option( 'ax_jmap_todo_poc_version' ) ) { return; }
	global $wpdb;
	$wpdb->delete( table( 'subscriptions' ), array( 'user_id' => $user ) );
} );
