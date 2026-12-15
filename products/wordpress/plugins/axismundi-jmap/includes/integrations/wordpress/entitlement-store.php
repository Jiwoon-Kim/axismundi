<?php
/** Read the staged entitlement store. */
namespace Axismundi\Jmap;

defined( 'ABSPATH' ) || exit;

/** Denials from either layer remain authoritative, including in replace mode. */
function entitlement_allows( string $mode, ?string $inherited, ?string $override ) : bool {
	if ( 'deny' === $inherited || ! in_array( $mode, array( 'inherit', 'merge', 'replace' ), true ) ) { return false; }
	if ( 'inherit' === $mode ) { return 'allow' === $inherited; }
	if ( 'deny' === $override ) { return false; }
	return 'allow' === $override || ( 'merge' === $mode && 'allow' === $inherited );
}

/** Resolve the Account role, not the role of the requesting User. */
function entitlement_account_role( int $actor_id ) : ?array {
	global $wpdb;
	if ( '1' !== get_option( 'ax_jmap_entitlement_store_version' ) ) { return null; }
	$row = $wpdb->get_row( $wpdb->prepare(
		'SELECT j.role_slug,j.permissions_mode,a.actor_author FROM %i j JOIN %i a ON a.id=j.actor_id WHERE j.actor_id=%d',
		accounts_table(), axismundi_actors_actors_table(), $actor_id
	), ARRAY_A );
	if ( ! $row || $wpdb->last_error ) { return null; }
	if ( null === $row['role_slug'] ) {
		$owner = get_userdata( (int) $row['actor_author'] );
		foreach ( $owner ? $owner->roles : array() as $wp_role ) {
			$role = $wpdb->get_var( $wpdb->prepare(
				'SELECT role_slug FROM %i WHERE wp_role=%s', $wpdb->prefix . 'ax_jmap_wp_role_map', $wp_role
			) );
			if ( $wpdb->last_error ) { return null; }
			if ( null !== $role ) { $row['role_slug'] = $role; break; }
		}
	}
	return $row;
}

/** Account ceiling (A); the caller must still apply WP, direct grants and object ACLs. */
function entitlement_account_allows( int $actor_id, string $permission, Registry $registry ) : bool {
	global $wpdb;
	$registered = false;
	foreach ( $registry->legacy_permission_catalog() as $items ) {
		if ( in_array( $permission, $items, true ) ) { $registered = true; break; }
	}
	if ( ! $registered || ! ( $account = entitlement_account_role( $actor_id ) ) ) { return false; }
	$inherited = null;
	if ( null !== $account['role_slug'] ) {
		$inherited = $wpdb->get_var( $wpdb->prepare(
			'SELECT effect FROM %i WHERE role_slug=%s AND permission=%s',
			$wpdb->prefix . 'ax_jmap_account_role_permissions', $account['role_slug'], $permission
		) );
		if ( $wpdb->last_error ) { return false; }
	}
	$override = $wpdb->get_var( $wpdb->prepare(
		'SELECT effect FROM %i WHERE account_id=%d AND permission=%s',
		$wpdb->prefix . 'ax_jmap_account_permissions', $actor_id, $permission
	) );
	return ! $wpdb->last_error && entitlement_allows( $account['permissions_mode'], $inherited, $override );
}
