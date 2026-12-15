<?php
/**
 * RFC 9670 Principals: one directory of Account Principals that every sharing service uses.
 *
 * A Principal stands for a JMAP Account (one row per Actor identity, id "P" + UUID, never reissued).
 * Services whose data can be shared with Principals (Todo, FileNode) register here; the directory,
 * Principal/get and Principal/changes, currentUserPrincipalId and principals:owner are the same for all
 * of them. Group membership is not decided here (DESIGN-ACCOUNT-ENTITLEMENTS.md section 4.1).
 *
 * @package AxismundiJmap
 */
namespace Axismundi\Jmap\Principals;

defined( 'ABSPATH' ) || exit;

use Axismundi\Jmap\{AccountCapability, Context, MethodError, Registry};
use function Axismundi\Jmap\{account_actor, account_actors, runtime_registry};

const CAPABILITY = 'urn:ietf:params:jmap:principals';
const OWNER = 'urn:ietf:params:jmap:principals:owner';
const VERSION = '1';

function table() : string {
	global $wpdb;
	return $wpdb->prefix . 'ax_jmap_principals';
}

/** The Todo proof of concept's table, where Account Principals lived before this module. */
function legacy_table() : string {
	global $wpdb;
	return $wpdb->prefix . 'ax_jmap_poc_principals';
}

function ready() : bool { return VERSION === get_option( 'ax_jmap_principals_version' ); }

/**
 * Until the directory is installed it is not advertised, and a direct call fails as temporarily
 * unavailable: an empty list or notFound would tell clients that existing Principals are gone.
 */
function require_ready() : void {
	if ( ! ready() ) { throw new MethodError( 'serverUnavailable', 'The Principal directory is not ready.' ); }
}

function check_db() : void {
	global $wpdb;
	if ( $wpdb->last_error ) { throw new \RuntimeException( 'Principal storage operation failed.' ); }
}

/**
 * Schema, and the one-time copy of the Account Principals the Todo proof of concept issued, with their
 * ids unchanged: clients and stored shareWith maps already hold them. Rows keyed by user (a design the
 * project discarded) are not copied. The directory is marked ready only after every old
 * (Actor, Principal id) pair is found unchanged; on failure it stays unready and the next load retries.
 * Old copies of the plugin must not be writing while this runs (docs/DEPLOY.md). Never from a read path.
 */
function install() : void {
	global $wpdb;
	// Requests that load during the cutover would otherwise migrate side by side; the later one would find
	// the version already written, see update_option() report no change, and answer unready.
	if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 30)', lock_name() ) ) ) {
		throw new \RuntimeException( 'Another Principal migration is still running.' );
	}
	try {
		wp_cache_delete( 'ax_jmap_principals_version', 'options' );
		if ( ready() ) { return; }
		migrate();
	} finally {
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', lock_name() ) );
	}
}

function lock_name() : string {
	global $wpdb;
	return $wpdb->prefix . 'ax_jmap_principals_install';
}

function migrate() : void {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$name = table();
	dbDelta( "CREATE TABLE {$name} (
id varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
actor_id bigint(20) unsigned NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY actor_id (actor_id)
) ENGINE=InnoDB {$wpdb->get_charset_collate()};" );
	check_db();
	$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $name ) );
	check_db();
	if ( 'InnoDB' !== $engine ) { throw new \RuntimeException( 'Principal storage requires InnoDB.' ); }
	$legacy = legacy_table();
	$has_legacy = null !== $wpdb->get_var( $wpdb->prepare( 'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $legacy ) );
	check_db();
	if ( $has_legacy ) {
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (id,actor_id) SELECT id,actor_id FROM %i WHERE actor_id IS NOT NULL ON DUPLICATE KEY UPDATE id=%i.id', $name, $legacy, $name ) );
		check_db();
		// Every legacy Account Principal must now exist under the same id for the same Actor.
		$missing = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i l LEFT JOIN %i p ON p.id=l.id AND p.actor_id=l.actor_id WHERE l.actor_id IS NOT NULL AND p.id IS NULL', $legacy, $name ) );
		check_db();
		if ( $missing ) { throw new \RuntimeException( 'Principal ids could not be carried over unchanged.' ); }
	}
	update_option( 'ax_jmap_principals_version', VERSION, false );
	wp_cache_delete( 'ax_jmap_principals_version', 'options' );
	if ( ! ready() ) { throw new \RuntimeException( 'Could not record Principal schema version.' ); }
}

add_action( 'plugins_loaded', static function () : void {
	if ( ready() || '2' !== get_option( 'ax_jmap_db_version' ) ) { return; }
	try { install(); }
	catch ( \Throwable $error ) { error_log( 'JMAP Principal schema upgrade failed: ' . get_class( $error ) ); }
}, 30 );

function live_account( string $account ) : bool {
	$actor = account_actor( $account );
	return $actor && $actor->is_local() && ! in_array( $actor->get_status(), array( 'disabled', 'tombstone' ), true );
}

/** The Principal id of an Account; `$create` issues one for a live Account that has none. */
function for_account( string $account, bool $create = false ) : ?string {
	global $wpdb;
	require_ready();
	$actor = account_actor( $account );
	if ( ! $actor || ( $create && ! live_account( $account ) ) ) { return null; }
	$value = $actor->get_identity_id();
	$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE actor_id=%d', table(), $value ) );
	check_db();
	if ( null !== $id || ! $create ) { return $id; }
	// A concurrent provisioner may win the unique mapping; keep its opaque id.
	$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (id,actor_id) VALUES (%s,%d) ON DUPLICATE KEY UPDATE id=id', table(), 'P' . wp_generate_uuid4(), $value ) );
	check_db();
	return for_account( $account );
}

function row( string $id ) : ?array {
	global $wpdb;
	require_ready();
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id,actor_id FROM %i WHERE id=%s', table(), $id ), ARRAY_A );
	check_db();
	return $row ?: null;
}

/**
 * A service whose data can be shared with Principals.
 *
 * - `available( string $account, int $user ) : bool` — the service's data in that Account is reachable
 *   by the user; the Account then also carries the principals capability.
 * - `describe( string $account, int $user, bool $available ) : stdClass` — the service's entry in a
 *   Principal's `capabilities` for the Principal of that Account.
 * - `accounts( int $user ) : string[]` — the Accounts, in order, where the service is available to the
 *   user; the first one answers principals:owner's accountIdForPrincipal.
 */
function register_service( string $capability, callable $available, callable $describe, callable $accounts ) : void {
	services()[ $capability ] = array( 'available' => $available, 'describe' => $describe, 'accounts' => $accounts );
}

function &services() : array {
	static $services = array();
	return $services;
}

/** Services register while the registry is built, which happens on first use: readers build it first. */
function registered() : array {
	runtime_registry();
	return services();
}

function available( string $account, int $user ) : bool {
	foreach ( registered() as $service ) { if ( ( $service['available'] )( $account, $user ) ) { return true; } }
	return false;
}

/** The Principal of the user's one personal Account; none when there is no such Account or more than one. */
function current_user_principal( int $user ) : ?string {
	if ( ! ready() ) { return null; }
	$ids = array();
	foreach ( account_actors( $user ) as $account => $actor ) {
		if ( ! \Axismundi\Jmap\account_is_personal( $actor, $user ) || ! live_account( $account ) ) { continue; }
		$id = for_account( $account );
		if ( null !== $id ) { $ids[] = $id; }
	}
	// Never substitute a managed Account's owner or guess among personal identities.
	return 1 === count( $ids ) ? $ids[0] : null;
}

function directory_account( int $user ) : ?string {
	foreach ( registered() as $service ) {
		foreach ( ( $service['accounts'] )( $user ) as $account ) { return $account; }
	}
	return null;
}

/** principals:owner on every Account that holds a sharing service's data (RFC 9670 section 3). */
function decorate_account( \stdClass $object, \Axismundi_Actor $actor, int $user ) : \stdClass {
	$shared = false;
	foreach ( array_keys( registered() ) as $capability ) { $shared = $shared || isset( $object->accountCapabilities->{$capability} ); }
	if ( ! $shared || ! ready() ) { return $object; }
	$account = \Axismundi\Jmap\account_id_from_uuid( $actor->get_uuid() );
	$id = for_account( $account );
	if ( null !== $id ) {
		$object->accountCapabilities->{OWNER} = (object) array( 'accountIdForPrincipal' => directory_account( $user ) ?? $account, 'principalId' => $id );
	}
	return $object;
}

/** The directory: every live Account's Principal, with what each service shares from it with the user. */
function objects( int $user ) : array {
	global $wpdb;
	require_ready();
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id,actor_id FROM %i ORDER BY id', table() ), ARRAY_A );
	check_db();
	$result = array();
	foreach ( $rows as $row ) {
		$id = \Axismundi\Jmap\account_id_for_actor( (int) $row['actor_id'] );
		$actor = $id ? account_actor( $id ) : null;
		if ( ! $actor || ! live_account( $id ) ) { continue; }
		$accounts = new \stdClass();
		$capabilities = new \stdClass();
		foreach ( registered() as $capability => $service ) {
			$open = ( $service['available'] )( $id, $user );
			if ( $open && ! isset( $accounts->{$id} ) ) {
				$accounts->{$id} = ( new \Axismundi\Jmap\SessionProjector( runtime_registry() ) )->authorize( $id, $user, $capability, false );
			}
			$capabilities->{$capability} = ( $service['describe'] )( $id, $user, $open );
		}
		$result[] = (object) array( 'id' => $row['id'], 'type' => 'other',
			'name' => \Axismundi\Jmap\account_label( $actor ), 'description' => null, 'email' => null, 'timeZone' => null,
			'capabilities' => $capabilities, 'accounts' => get_object_vars( $accounts ) ? $accounts : null );
	}
	return $result;
}

function state( string $account, int $user, ?array $objects = null ) : string {
	return hash_hmac( 'sha256', $account . ':' . $user . ':' . wp_json_encode( $objects ?? objects( $user ) ), wp_salt( 'auth' ) );
}

function select_properties( \stdClass $object, mixed $properties ) : \stdClass {
	if ( null === $properties ) { return $object; }
	if ( ! is_array( $properties ) || ! array_is_list( $properties ) ) { throw new MethodError( 'invalidArguments' ); }
	$result = (object) array( 'id' => $object->id );
	foreach ( $properties as $key ) {
		if ( ! is_string( $key ) || ! property_exists( $object, $key ) ) { throw new MethodError( 'invalidArguments' ); }
		$result->{$key} = $object->{$key};
	}
	return $result;
}

function get( \stdClass $args, Context $context ) : \stdClass {
	$objects = objects( $context->user_id );
	$indexed = array();
	foreach ( $objects as $o ) { $indexed[ $o->id ] = $o; }
	$ids = $args->ids ?? array_keys( $indexed );
	if ( ! is_array( $ids ) || ! array_is_list( $ids ) ) { throw new MethodError( 'invalidArguments' ); }
	$list = $missing = array();
	foreach ( $ids as $id ) {
		if ( ! \Axismundi\Jmap\valid_id( $id ) ) { throw new MethodError( 'invalidArguments' ); }
		if ( isset( $indexed[ $id ] ) ) { $list[] = select_properties( $indexed[ $id ], $args->properties ?? null ); } else { $missing[] = $id; }
	}
	return (object) array( 'accountId' => $args->accountId, 'state' => state( $args->accountId, $context->user_id, $objects ), 'list' => $list, 'notFound' => $missing );
}

/** The directory's state is a digest, so any change answers cannotCalculateChanges (RFC 8620 section 5.2). */
function changes( \stdClass $args, Context $context ) : \stdClass {
	$current = state( $args->accountId, $context->user_id );
	if ( ! is_string( $args->sinceState ?? null ) ) { throw new MethodError( 'invalidArguments' ); }
	if ( ! hash_equals( $current, $args->sinceState ) ) { throw new MethodError( 'cannotCalculateChanges' ); }
	return (object) array( 'accountId' => $args->accountId, 'oldState' => $current, 'newState' => $current, 'hasMoreChanges' => false, 'created' => array(), 'updated' => array(), 'destroyed' => array() );
}

function register( Registry $registry ) : void {
	foreach ( array( CAPABILITY, OWNER ) as $uri ) { $registry->register_capability( $uri ); }
	$registry->register_type( 'Principal', CAPABILITY, 'https://jmap.io/spec/rfc9670/#section-2' );
	$registry->register_method( 'Principal/get', CAPABILITY, __NAMESPACE__ . '\\get', true );
	$registry->register_method( 'Principal/changes', CAPABILITY, __NAMESPACE__ . '\\changes', true );
	$registry->register_account_provider( CAPABILITY, new \stdClass(), static fn( $actor, $user ) => ready() && available( \Axismundi\Jmap\account_id_from_uuid( $actor->get_uuid() ), $user )
		? new AccountCapability( (object) array( 'currentUserPrincipalId' => current_user_principal( $user ) ), false ) : null, 'principals' );
}

add_action( 'axismundi_jmap_register', __NAMESPACE__ . '\\register' );
// Unready: the Session leaves principals out, and calls answer serverUnavailable.
add_filter( 'axismundi_jmap_capability_ready', static fn( bool $ready, string $uri ) : bool => $ready && ( CAPABILITY !== $uri || ready() ), 10, 2 );
add_filter( 'axismundi_jmap_account_projection', __NAMESPACE__ . '\\decorate_account', 10, 3 );
