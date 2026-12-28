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

/**
 * A personal Account has a Principal from the start, so others can share with it before its owner has
 * shared anything. Other Accounts get one when a sharing service needs it. Idempotent (setup_accounts()).
 */
add_action( 'axismundi_jmap_account_setup', static function ( int $actor_id ) : void {
	if ( ! ready() ) { return; }
	$account = \Axismundi\Jmap\account_id_for_actor( $actor_id );
	$actor = null === $account ? null : account_actor( $account );
	if ( ! $actor || ! \Axismundi\Jmap\account_is_authors_personal( $actor ) ) { return; }
	for_account( $account, true );
} );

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
 *   user (directly or through an access list).
 * - `related( int $user ) : string[]` — Principal ids the user has a sharing relation with through this
 *   service: owners of Accounts that share data with the user, and Principals the user's Accounts share
 *   data with. A closed directory lists only these (see visible()).
 */
function register_service( string $capability, callable $available, callable $describe, callable $accounts, ?callable $related = null ) : void {
	services()[ $capability ] = array( 'available' => $available, 'describe' => $describe, 'accounts' => $accounts, 'related' => $related );
}

/** Settings > General: whether every signed-in user may list and search the whole directory. Off by default. */
function directory_open() : bool {
	return '1' === (string) get_option( 'ax_jmap_principal_directory_open', '0' );
}

/**
 * Principal ids a closed directory lists for the user: those of the Accounts they use directly, and those
 * they have a sharing relation with. Anyone else is found only by asking for them by id, or by a query
 * whose name or text equals that Principal's whole name (query()). Knowing an id grants nothing: an
 * object's `accounts` and service entries still show only what the user can reach.
 */
function related( int $user ) : array {
	$ids = array();
	foreach ( array_keys( account_actors( $user ) ) as $account ) {
		$id = for_account( (string) $account );
		if ( null !== $id ) { $ids[ $id ] = true; }
	}
	foreach ( registered() as $service ) {
		if ( null === $service['related'] ) { continue; }
		foreach ( ( $service['related'] )( $user ) as $id ) { $ids[ (string) $id ] = true; }
	}
	return $ids;
}

/** The Principals the user sees without naming them: everyone when the directory is open. */
function visible( int $user ) : array {
	return directory_open() ? objects( $user ) : objects( $user, array_keys( related( $user ) ) );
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
/**
 * currentUserPrincipalId of one Account (RFC 9670 section 1.5.1): the Principal in that Account's directory
 * that stands for the user fetching it. On the user's own personal Account it is that Account's Principal,
 * so a user with two personal Accounts sees each one's own. Elsewhere (a delegated Account) it is the user's
 * personal Principal when there is exactly one; with several there is no single answer and it is null.
 * Which Account a client opens by default is primaryAccounts' business, not this.
 */
function current_user_principal( int $user, ?string $account = null ) : ?string {
	if ( ! ready() ) { return null; }
	if ( null !== $account ) {
		$actor = account_actor( $account );
		if ( $actor && \Axismundi\Jmap\account_is_personal( $actor, $user ) && live_account( $account ) ) { return for_account( $account ); }
	}
	$ids = array();
	foreach ( account_actors( $user ) as $account => $actor ) {
		if ( ! \Axismundi\Jmap\account_is_personal( $actor, $user ) || ! live_account( $account ) ) { continue; }
		$id = for_account( $account );
		if ( null !== $id ) { $ids[] = $id; }
	}
	// Never substitute a managed Account's owner or guess among personal identities.
	return 1 === count( $ids ) ? $ids[0] : null;
}

/**
 * Whether the user's Session shows the principals capability on this Account: the user reaches the Account
 * directly (owner or delegate) and some sharing service is available there. An Account only shared with the
 * user through an access list gets no principals methods: the owner's data is shared, not their directory.
 */
function carries_directory( string $account, int $user ) : bool {
	$actor = account_actor( $account );
	return ready() && $actor && null !== \Axismundi\Jmap\account_access( $actor, $user ) && available( $account, $user );
}

/**
 * principals:owner's accountIdForPrincipal (RFC 9670 section 1.5.2): an Account in the user's Session where
 * Principal/get answers for the owner's Principal. Get by id answers for any live Principal, so any Account
 * carrying the directory will do; the user's own personal Account comes first. Null: omit principals:owner.
 */
function directory_account( int $user ) : ?string {
	$fallback = null;
	foreach ( account_actors( $user ) as $account => $actor ) {
		if ( ! carries_directory( (string) $account, $user ) ) { continue; }
		if ( \Axismundi\Jmap\account_is_personal( $actor, $user ) ) { return (string) $account; }
		$fallback ??= (string) $account;
	}
	return $fallback;
}

/** principals:owner on every Account that holds a sharing service's data (RFC 9670 section 3). */
function decorate_account( \stdClass $object, \Axismundi_Actor $actor, int $user ) : \stdClass {
	$shared = false;
	foreach ( array_keys( registered() ) as $capability ) { $shared = $shared || isset( $object->accountCapabilities->{$capability} ); }
	if ( ! $shared || ! ready() ) { return $object; }
	$account = \Axismundi\Jmap\account_id_from_uuid( $actor->get_uuid() );
	$id = for_account( $account );
	$at = null === $id ? null : directory_account( $user );
	if ( null !== $at ) {
		$object->accountCapabilities->{OWNER} = (object) array( 'accountIdForPrincipal' => $at, 'principalId' => $id );
	}
	return $object;
}

/**
 * Live Accounts' Principals (all, or only `$ids`), each with what each service shares from it with the user.
 * A personal Account's Principal is `individual` (a JMAP fact: the Account belongs to one user), any other
 * `other`; the ActivityPub actor type is not consulted. `name` is the Account's label (acct, else the
 * display name); `email` stays null: the WordPress login address is never exposed.
 */
function objects( int $user, ?array $ids = null ) : array {
	global $wpdb;
	require_ready();
	if ( array() === $ids ) { return array(); }
	$rows = null === $ids
		? $wpdb->get_results( $wpdb->prepare( 'SELECT id,actor_id FROM %i ORDER BY id', table() ), ARRAY_A )
		: $wpdb->get_results( $wpdb->prepare( 'SELECT id,actor_id FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%s' ) ) . ') ORDER BY id', table(), ...array_values( $ids ) ), ARRAY_A );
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
		$personal = \Axismundi\Jmap\account_is_personal( $actor, (int) $actor->get_actor_author() );
		$result[] = (object) array( 'id' => $row['id'], 'type' => $personal ? 'individual' : 'other',
			'name' => \Axismundi\Jmap\account_label( $actor ), 'description' => null, 'email' => null, 'timeZone' => null,
			'capabilities' => $capabilities, 'accounts' => get_object_vars( $accounts ) ? $accounts : null );
	}
	return $result;
}

/** A digest of what the user sees without naming anyone (visible()). */
function state( string $account, int $user, ?array $objects = null ) : string {
	return hash_hmac( 'sha256', $account . ':' . $user . ':' . wp_json_encode( $objects ?? visible( $user ) ), wp_salt( 'auth' ) );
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

/** `ids: null` lists what the user sees (visible()); named ids answer for any live Principal. */
function get( \stdClass $args, Context $context ) : \stdClass {
	$visible = visible( $context->user_id );
	$ids = $args->ids ?? null;
	if ( null !== $ids && ( ! is_array( $ids ) || ! array_is_list( $ids ) ) ) { throw new MethodError( 'invalidArguments' ); }
	foreach ( (array) $ids as $id ) { if ( ! \Axismundi\Jmap\valid_id( $id ) ) { throw new MethodError( 'invalidArguments' ); } }
	$found = null === $ids ? $visible : objects( $context->user_id, array_values( array_unique( $ids ) ) );
	$indexed = array();
	foreach ( $found as $o ) { $indexed[ $o->id ] = $o; }
	$list = $missing = array();
	foreach ( $ids ?? array_keys( $indexed ) as $id ) {
		if ( isset( $indexed[ $id ] ) ) { $list[] = select_properties( $indexed[ $id ], $args->properties ?? null ); } else { $missing[] = $id; }
	}
	return (object) array( 'accountId' => $args->accountId, 'state' => state( $args->accountId, $context->user_id, $visible ), 'list' => $list, 'notFound' => array_values( array_unique( $missing ) ) );
}

/** FilterCondition (RFC 9670 section 2.4): every given property must match; "contains" is a substring. */
function filter_match( \stdClass $o, $filter ) : bool {
	if ( null === $filter ) { return true; }
	if ( ! $filter instanceof \stdClass ) { throw new MethodError( 'invalidArguments' ); }
	if ( isset( $filter->operator ) ) {
		if ( ! in_array( $filter->operator, array( 'AND', 'OR', 'NOT' ), true ) || ! is_array( $filter->conditions ?? null ) ) { throw new MethodError( 'unsupportedFilter' ); }
		$results = array_map( static fn( $c ) => filter_match( $o, $c ), $filter->conditions );
		return match ( $filter->operator ) { 'AND' => ! in_array( false, $results, true ), 'OR' => in_array( true, $results, true ), 'NOT' => ! in_array( true, $results, true ) };
	}
	$contains = static fn( ?string $value, string $needle ) : bool => null !== $value && false !== mb_stripos( $value, $needle );
	foreach ( get_object_vars( $filter ) as $key => $value ) {
		$ok = match ( $key ) {
			'accountIds' => is_array( $value ) ? (bool) array_intersect( array_map( 'strval', $value ), array_keys( (array) ( $o->accounts ?? array() ) ) ) : throw new MethodError( 'invalidArguments' ),
			'email' => is_string( $value ) ? $contains( $o->email, $value ) : throw new MethodError( 'invalidArguments' ),
			'name' => is_string( $value ) ? $contains( $o->name, $value ) : throw new MethodError( 'invalidArguments' ),
			'text' => is_string( $value ) ? $contains( $o->name, $value ) || $contains( $o->email, $value ) || $contains( $o->description, $value ) : throw new MethodError( 'invalidArguments' ),
			'type', 'timeZone' => is_string( $value ) ? $o->{$key} === $value : throw new MethodError( 'invalidArguments' ),
			default => throw new MethodError( 'unsupportedFilter' ),
		};
		if ( ! $ok ) { return false; }
	}
	return true;
}

/** The `name` and `text` values anywhere in a filter, lowercased: the whole names a closed query may reach. */
function named_in( $filter ) : array {
	if ( ! $filter instanceof \stdClass ) { return array(); }
	$names = array();
	foreach ( (array) ( $filter->conditions ?? array() ) as $condition ) { $names = array_merge( $names, named_in( $condition ) ); }
	foreach ( array( 'name', 'text' ) as $key ) { if ( is_string( $filter->{$key} ?? null ) && '' !== $filter->{$key} ) { $names[] = mb_strtolower( $filter->{$key} ); } }
	return $names;
}

/**
 * Principal/query (RFC 9670 section 2.4). An open directory searches everyone. A closed one searches what
 * the user sees (visible()) plus any personal Account's Principal whose whole name (case-insensitively)
 * is a `name` or `text` value of the filter: someone who knows the name can find that person, and nobody
 * can list the site. Finding someone is not sharing with them: that is a separate /set by the client.
 */
function query( \stdClass $args, Context $context ) : \stdClass {
	$filter = $args->filter ?? null;
	$sort = $args->sort ?? array();
	$position = $args->position ?? 0;
	$limit = $args->limit ?? null;
	if ( ! is_array( $sort ) || ! is_int( $position ) || ! is_int( $args->anchorOffset ?? 0 ) || ( null !== $limit && ( ! is_int( $limit ) || $limit < 0 ) ) || ! is_bool( $args->calculateTotal ?? false ) ) { throw new MethodError( 'invalidArguments' ); }
	foreach ( $sort as $by ) {
		if ( ! $by instanceof \stdClass || ! in_array( $by->property ?? null, array( 'name', 'type' ), true ) || ! is_bool( $by->isAscending ?? true ) ) { throw new MethodError( 'unsupportedSort' ); }
	}
	$visible = visible( $context->user_id );
	$pool = array();
	foreach ( $visible as $o ) { $pool[ $o->id ] = $o; }
	$names = named_in( $filter );
	if ( $names && ! directory_open() ) {
		foreach ( objects( $context->user_id ) as $o ) {
			if ( 'individual' === $o->type && in_array( mb_strtolower( $o->name ), $names, true ) ) { $pool[ $o->id ] ??= $o; }
		}
	}
	$matched = array_values( array_filter( $pool, static fn( $o ) => filter_match( $o, $filter ) ) );
	usort( $matched, static function ( $a, $b ) use ( $sort ) : int {
		foreach ( $sort as $by ) {
			$order = strcasecmp( (string) $a->{$by->property}, (string) $b->{$by->property} );
			if ( $order ) { return ( $by->isAscending ?? true ) ? $order : -$order; }
		}
		return strcmp( $a->id, $b->id );
	} );
	$ids = array_column( $matched, 'id' );
	$total = count( $ids );
	if ( isset( $args->anchor ) ) {
		$at = array_search( $args->anchor, $ids, true );
		if ( false === $at ) { throw new MethodError( 'anchorNotFound' ); }
		$position = max( 0, $at + ( $args->anchorOffset ?? 0 ) );
	} elseif ( $position < 0 ) { $position = max( 0, $total + $position ); }
	$page = array_slice( $ids, $position, $limit );
	$result = (object) array( 'accountId' => $args->accountId, // The result, not only the scope: a whole-name match outside the scope can come and go (a rename).
		'queryState' => hash( 'sha256', state( $args->accountId, $context->user_id, $visible ) . wp_json_encode( array_map( static fn( $o ) => array( $o->id, $o->name, $o->type ), $matched ) ) ),
		'canCalculateChanges' => false, 'position' => min( $position, $total ), 'ids' => $page );
	if ( $args->calculateTotal ?? false ) { $result->total = $total; }
	if ( null !== $limit && count( $page ) < count( array_slice( $ids, $position ) ) ) { $result->limit = $limit; }
	return $result;
}

/**
 * Principal/set (RFC 9670 section 2.3): Principals follow their Accounts, and a name taken from the Account
 * is not edited here (section 6.1: renames enable spoofing). Every change is refused with "forbidden".
 */
function set( \stdClass $args, Context $context ) : \stdClass {
	$state = state( $args->accountId, $context->user_id );
	if ( isset( $args->ifInState ) && ( ! is_string( $args->ifInState ) || ! hash_equals( $state, $args->ifInState ) ) ) { throw new MethodError( 'stateMismatch' ); }
	$refuse = static function ( $keys ) : ?\stdClass {
		$out = new \stdClass();
		foreach ( $keys as $key ) { $out->{$key} = (object) array( 'type' => 'forbidden', 'description' => 'Principals follow their Accounts and are not changed through JMAP here.' ); }
		return get_object_vars( $out ) ? $out : null;
	};
	foreach ( array( 'create', 'update' ) as $key ) { if ( isset( $args->{$key} ) && ! $args->{$key} instanceof \stdClass ) { throw new MethodError( 'invalidArguments' ); } }
	if ( isset( $args->destroy ) && ! is_array( $args->destroy ) ) { throw new MethodError( 'invalidArguments' ); }
	return (object) array( 'accountId' => $args->accountId, 'oldState' => $state, 'newState' => $state,
		'created' => null, 'updated' => null, 'destroyed' => null,
		'notCreated' => $refuse( array_keys( get_object_vars( $args->create ?? new \stdClass() ) ) ),
		'notUpdated' => $refuse( array_keys( get_object_vars( $args->update ?? new \stdClass() ) ) ),
		'notDestroyed' => $refuse( array_map( 'strval', $args->destroy ?? array() ) ) );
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
	$registry->register_method( 'Principal/query', CAPABILITY, __NAMESPACE__ . '\\query', true );
	$registry->register_method( 'Principal/set', CAPABILITY, __NAMESPACE__ . '\\set', true );
	// No Account policy of its own: the directory is there wherever a sharing service is (available()), since
	// choosing whom to share with is part of using that service (DESIGN-ACCOUNT-ENTITLEMENTS.md section 5.2c).
	$registry->register_account_provider( CAPABILITY, new \stdClass(), static fn( $actor, $user ) => carries_directory( \Axismundi\Jmap\account_id_from_uuid( $actor->get_uuid() ), $user )
		? new AccountCapability( (object) array( 'currentUserPrincipalId' => current_user_principal( $user, \Axismundi\Jmap\account_id_from_uuid( $actor->get_uuid() ) ) ), false ) : null, 'principals' );
}

add_action( 'axismundi_jmap_register', __NAMESPACE__ . '\\register' );
// Unready: the Session leaves principals out, and calls answer serverUnavailable.
add_filter( 'axismundi_jmap_capability_ready', static fn( bool $ready, string $uri ) : bool => $ready && ( CAPABILITY !== $uri || ready() ), 10, 2 );
add_filter( 'axismundi_jmap_account_projection', __NAMESPACE__ . '\\decorate_account', 10, 3 );
add_filter( 'axismundi_jmap_shared_account_keeps', static fn( array $keep ) : array => $keep + array( OWNER => true ) );

// Settings > General, beside Membership: who may browse the people of this site when sharing.
add_action( 'admin_init', static function () : void {
	register_setting( 'general', 'ax_jmap_principal_directory_open', array(
		'type' => 'boolean', 'default' => false, 'show_in_rest' => false,
		'sanitize_callback' => static fn( $value ) : string => empty( $value ) ? '0' : '1',
	) );
	add_settings_field( 'ax_jmap_principal_directory_open', __( 'Sharing directory', 'axismundi-jmap' ), static function () : void {
		echo '<label><input type="checkbox" name="ax_jmap_principal_directory_open" value="1"' . checked( directory_open(), true, false ) . '> '
			. esc_html__( 'Let signed-in users list and search everyone on this site when sharing', 'axismundi-jmap' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'When off, people see only those they already share with, and find anyone else by typing their whole name or acct (user@host). Email addresses are never shown.', 'axismundi-jmap' ) . '</p>';
	}, 'general' );
} );
