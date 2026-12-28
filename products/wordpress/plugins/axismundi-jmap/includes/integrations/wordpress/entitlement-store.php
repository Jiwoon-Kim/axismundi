<?php
/**
 * Account role store: what an Account allows, before who may act on it.
 *
 * JMAP core owns these tables and shares none of them with Actors or Activities. A role holds
 * jmap* data permissions only; sign-in, administration and delegation live elsewhere. An Account
 * may carry several roles; a deny in any role wins over an allow in another, and the Account
 * override is applied on top (DESIGN-ACCOUNT-ENTITLEMENTS.md §5.0a, §5.0b).
 *
 * Once installed (entitlement_ready()), the Session projector, method dispatch and the blob routes judge
 * by this store. Until then they keep the legacy rule; the store is installed by
 * maybe_upgrade_entitlements(), never on a read path's own initiative.
 */
namespace Axismundi\Jmap;

defined( 'ABSPATH' ) || exit;

const ENTITLEMENT_VERSION = '1';
/** One built-in role per Actor type. The Account kind follows the Actor type and never changes. */
const BUILTIN_ROLES = array( 'person', 'group', 'organization', 'application', 'service' );

function roles_table() : string { global $wpdb; return $wpdb->prefix . 'ax_jmap_roles'; }
function role_permissions_table() : string { global $wpdb; return $wpdb->prefix . 'ax_jmap_role_permissions'; }
function account_roles_table() : string { global $wpdb; return $wpdb->prefix . 'ax_jmap_account_roles'; }
function account_permissions_table() : string { global $wpdb; return $wpdb->prefix . 'ax_jmap_account_permissions'; }
function account_quotas_table() : string { global $wpdb; return $wpdb->prefix . 'ax_jmap_account_quotas'; }

function entitlement_ready() : bool {
	return ENTITLEMENT_VERSION === get_option( 'ax_jmap_entitlement_store_version' );
}

/** The default role a new Account of this Actor type receives, or null for an unknown type. */
function default_role_for_actor_type( string $type ) : ?string {
	$slug = strtolower( $type );
	return in_array( $slug, BUILTIN_ROLES, true ) ? $slug : null;
}

/**
 * Seed permissions of a built-in role. `person` and `group` allow every registered permission that no policy
 * switch gates for them; Stalwart's
 * Group differs from User only in sign-in means, which are not Account permissions here. `organization`,
 * `application` and `service` start empty on purpose: nothing is allowed until an administrator opens it.
 * Todo is on for person and behind its policy switch for group (PERSON_DEFAULT_CAPABILITIES).
 */
function builtin_role_permissions( string $slug, Registry $registry ) : array {
	if ( ! in_array( $slug, array( 'person', 'group' ), true ) ) { return array(); }
	// Policy-backed capabilities stay closed until their switch opens them; Todo is one on a Group.
	$opt_in = policy_capabilities_for_role( $slug, $registry );
	$allowed = array();
	foreach ( $registry->permission_catalog() as $permission => $entry ) {
		if ( array_diff( $entry['capabilities'], $opt_in ) ) { $allowed[] = $permission; }
	}
	sort( $allowed );
	return $allowed;
}

/**
 * Attach the built-in role of each Account's Actor type. Call only for Accounts that were just created:
 * an existing Account with no roles may have been emptied by an administrator on purpose.
 */
function assign_default_roles( array $actor_ids ) : bool {
	if ( ! entitlement_ready() || ! $actor_ids ) { return true; }
	global $wpdb;
	foreach ( $actor_ids as $actor_id ) {
		$type = $wpdb->get_var( $wpdb->prepare( 'SELECT actor_type FROM %i WHERE id=%d', axismundi_actors_actors_table(), $actor_id ) );
		if ( $wpdb->last_error ) { return false; }
		$role = null === $type ? null : default_role_for_actor_type( $type );
		if ( null !== $role && false === $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (account_id,role_slug) VALUES (%d,%s)', account_roles_table(), $actor_id, $role ) ) ) { return false; }
	}
	return true;
}

/**
 * One permission inside the Account layer (DESIGN-ACCOUNT-ENTITLEMENTS.md §5.3):
 * inherit uses the roles only; merge adds the Account's allows to the roles' and removes both layers'
 * denials; replace leaves the roles out and uses the Account's own allows minus its own denials.
 * Nothing here reaches past the Account: the WordPress gate, delegation and object ACLs still apply.
 */
function entitlement_allows( string $mode, ?string $inherited, ?string $override ) : bool {
	if ( 'inherit' === $mode ) { return 'allow' === $inherited; }
	if ( 'merge' === $mode ) {
		if ( 'deny' === $inherited || 'deny' === $override ) { return false; }
		return 'allow' === $override || 'allow' === $inherited;
	}
	if ( 'replace' === $mode ) { return 'allow' === $override; }
	return false;
}

/** Roles attached to the Account, in slug order. */
function account_role_slugs( int $actor_id ) : array {
	global $wpdb;
	$slugs = $wpdb->get_col( $wpdb->prepare( 'SELECT role_slug FROM %i WHERE account_id=%d ORDER BY role_slug', account_roles_table(), $actor_id ) );
	if ( $wpdb->last_error ) { throw new \RuntimeException( 'Account role storage is unavailable.' ); }
	return $slugs;
}

/** Union of the Account's roles for one permission: 'deny' if any role denies, 'allow' if any allows. */
function inherited_effect( int $actor_id, string $permission ) : ?string {
	global $wpdb;
	$effects = $wpdb->get_col( $wpdb->prepare(
		'SELECT p.effect FROM %i r JOIN %i p ON p.role_slug=r.role_slug WHERE r.account_id=%d AND p.permission=%s',
		account_roles_table(), role_permissions_table(), $actor_id, $permission
	) );
	if ( $wpdb->last_error ) { throw new \RuntimeException( 'Role permission storage is unavailable.' ); }
	if ( in_array( 'deny', $effects, true ) ) { return 'deny'; }
	return in_array( 'allow', $effects, true ) ? 'allow' : null;
}

/**
 * Account ceiling (A). The caller must still apply the WordPress gate, delegation and object ACLs:
 * a permission allowed here grants nothing to any particular User.
 */
function entitlement_account_allows( int $actor_id, string $permission, Registry $registry ) : bool {
	if ( ! entitlement_ready() || ! isset( $registry->permission_catalog()[ $permission ] ) ) { return false; }
	global $wpdb;
	$mode = $wpdb->get_var( $wpdb->prepare( 'SELECT permissions_mode FROM %i WHERE actor_id=%d', accounts_table(), $actor_id ) );
	if ( null === $mode || $wpdb->last_error ) { return false; }
	$override = $wpdb->get_var( $wpdb->prepare(
		'SELECT effect FROM %i WHERE account_id=%d AND permission=%s', account_permissions_table(), $actor_id, $permission
	) );
	if ( $wpdb->last_error ) { return false; }
	return entitlement_allows( $mode, inherited_effect( $actor_id, $permission ), $override );
}

/**
 * Per-User judgement the live paths will switch to: the Account ceiling first, then who may act.
 * Direct access (personal, delegate, site administrator on the system Account) comes from
 * account_access(); a read-only delegate never writes, whatever the role allows. A User reaching the
 * Account only through an object share is decided by $share_grant, the unchanged object-ACL layer.
 */
function user_account_allows( int $user_id, \Axismundi_Actor $actor, string $permission, Registry $registry, ?callable $share_grant = null ) : bool {
	$entry = $registry->permission_catalog()[ $permission ] ?? null;
	if ( null === $entry || ! entitlement_account_allows( $actor->get_identity_id(), $permission, $registry ) ) { return false; }
	$rights = account_access( $actor, $user_id );
	if ( null !== $rights ) { return ! $entry['writes'] || 'write' === $rights; }
	return null !== $share_grant && true === $share_grant( $permission, $entry );
}

/** Every permission the Account ceiling allows, in three queries (Session projection reads many). */
function account_allowed_permissions( int $actor_id, Registry $registry ) : array {
	if ( ! entitlement_ready() ) { return array(); }
	global $wpdb;
	$mode = $wpdb->get_var( $wpdb->prepare( 'SELECT permissions_mode FROM %i WHERE actor_id=%d', accounts_table(), $actor_id ) );
	if ( null === $mode || $wpdb->last_error ) { return array(); }
	$overrides = $wpdb->get_results( $wpdb->prepare( 'SELECT permission,effect FROM %i WHERE account_id=%d', account_permissions_table(), $actor_id ), OBJECT_K );
	$roles = $wpdb->get_results( $wpdb->prepare(
		'SELECT p.permission,p.effect FROM %i r JOIN %i p ON p.role_slug=r.role_slug WHERE r.account_id=%d',
		account_roles_table(), role_permissions_table(), $actor_id
	) );
	if ( $wpdb->last_error ) { throw new \RuntimeException( 'Account role storage is unavailable.' ); }
	$inherited = array();
	foreach ( $roles as $row ) {
		if ( 'deny' === ( $inherited[ $row->permission ] ?? null ) ) { continue; }
		$inherited[ $row->permission ] = $row->effect;
	}
	$allowed = array();
	foreach ( $registry->permission_catalog() as $permission => $_ ) {
		if ( entitlement_allows( $mode, $inherited[ $permission ] ?? null, $overrides[ $permission ]->effect ?? null ) ) { $allowed[ $permission ] = true; }
	}
	return $allowed;
}

/**
 * Whether the Account ceiling opens a capability at all ($writes: one of its permissions that mutates).
 * Before the store is installed this is the legacy rule (requires_policy()).
 */
function account_capability_allowed( int $actor_id, string $uri, Registry $registry, bool $writes = false, ?array $allowed = null ) : bool {
	if ( ! entitlement_ready() ) {
		if ( ! requires_policy( $uri, $registry, $actor_id ) ) { return true; }
		$policy = account_policy( $actor_id, $uri );
		return null !== $policy && $policy->enabled;
	}
	$allowed ??= account_allowed_permissions( $actor_id, $registry );
	foreach ( $registry->permission_catalog() as $permission => $entry ) {
		if ( isset( $allowed[ $permission ] ) && in_array( $uri, $entry['capabilities'], true ) && ( ! $writes || $entry['mutates'] ) ) { return true; }
	}
	return false;
}

/**
 * The capability toggle writes its choice as overrides marked source='policy': allow when switched on, deny
 * when switched off (a role may already allow it, as person does for Todo). An administrator's own override
 * for the same permission (source='admin') is left as it is. An 'inherit' Account becomes 'merge' so the
 * overrides count; under merge a deny in a role still wins.
 */
function set_policy_permissions( int $actor_id, array $permissions, string $effect ) : bool {
	if ( ! entitlement_ready() ) { return true; }
	global $wpdb;
	if ( false === $wpdb->query( $wpdb->prepare( "UPDATE %i SET permissions_mode='merge' WHERE actor_id=%d AND permissions_mode='inherit'", accounts_table(), $actor_id ) ) ) { return false; }
	foreach ( $permissions as $permission ) {
		if ( false === $wpdb->query( $wpdb->prepare(
			"INSERT INTO %i (account_id,permission,effect,source) VALUES (%d,%s,%s,'policy') ON DUPLICATE KEY UPDATE effect=IF(source='policy',VALUES(effect),effect)",
			account_permissions_table(), $actor_id, $permission, $effect
		) ) ) { return false; }
	}
	account_ceiling_changed( $actor_id );
	return true;
}

function allow_account_permissions( int $actor_id, array $permissions ) : bool { return set_policy_permissions( $actor_id, $permissions, 'allow' ); }

function withdraw_account_permissions( int $actor_id, array $permissions ) : bool { return set_policy_permissions( $actor_id, $permissions, 'deny' ); }

/**
 * Announce that an Account's ceiling changed. Rights a data type reports (myRights, shareWith) follow the
 * ceiling, so a type's earlier states no longer describe what the client would now see. Every write to roles,
 * role permissions, overrides or permissions_mode must call this, in the same transaction, for each Account
 * it affects. Types listen on 'axismundi_jmap_account_ceiling_changed'.
 */
function account_ceiling_changed( int $actor_id ) : void {
	do_action( 'axismundi_jmap_account_ceiling_changed', $actor_id );
}
