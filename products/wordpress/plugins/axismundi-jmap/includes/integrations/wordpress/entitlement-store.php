<?php
/**
 * Account role store: what an Account allows, before who may act on it.
 *
 * JMAP core owns these tables and shares none of them with Actors or Activities. A role holds
 * jmap* data permissions only; sign-in, administration and delegation live elsewhere. An Account
 * may carry several roles; a deny in any role wins over an allow in another, and the Account
 * override is applied on top (DESIGN-ACCOUNT-ENTITLEMENTS.md §5.0a, §5.0b).
 *
 * Not yet consulted by the live Session projector or method dispatch: the parity audit compares
 * this judgement with the legacy one first.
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
 * Seed permissions of a built-in role. `person` and `group` allow every registered permission except
 * those of opt-in (policy) capabilities; Stalwart's Group differs from User only in sign-in means,
 * which are not Account permissions here. `organization`, `application` and `service` start empty on
 * purpose: nothing is allowed until an administrator opens it.
 */
function builtin_role_permissions( string $slug, Registry $registry ) : array {
	if ( ! in_array( $slug, array( 'person', 'group' ), true ) ) { return array(); }
	$opt_in = array_fill_keys( $registry->policy_capabilities(), true );
	$allowed = array();
	foreach ( $registry->permission_catalog() as $permission => $entry ) {
		if ( array_diff( $entry['capabilities'], array_keys( $opt_in ) ) ) { $allowed[] = $permission; }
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

/** Denials from either layer remain authoritative, including in replace mode. */
function entitlement_allows( string $mode, ?string $inherited, ?string $override ) : bool {
	if ( 'deny' === $inherited || ! in_array( $mode, array( 'inherit', 'merge', 'replace' ), true ) ) { return false; }
	if ( 'inherit' === $mode ) { return 'allow' === $inherited; }
	if ( 'deny' === $override ) { return false; }
	return 'allow' === $override || ( 'merge' === $mode && 'allow' === $inherited );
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
