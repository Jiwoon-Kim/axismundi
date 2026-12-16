<?php
/** Development-only migration and ownership audit: wp eval-file. @package AxismundiActors */

defined( 'ABSPATH' ) || exit( 1 );

$users = array();
$fixtures = array();
$checks = 0;
$previous_user = get_current_user_id();
$fail_migration = null;
$assert = static function ( bool $condition, string $label ) use ( &$checks ) : void {
	++$checks;
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
};

try {
	global $wpdb;
	$assert( AXISMUNDI_ACTORS_DB_VERSION === get_option( 'ax_actors_db_version' ) && axismundi_actors_account_access_ready(), 'Verified schema and migration complete' );
	foreach ( array( 'author', 'author' ) as $role ) {
		$id = wp_insert_user( array( 'user_login' => 'axown' . strtolower( wp_generate_password( 12, false, false ) ), 'user_pass' => wp_generate_password(), 'role' => $role ) );
		if ( is_wp_error( $id ) ) {
			throw new RuntimeException( $id->get_error_message() );
		}
		$users[] = (int) $id;
	}
	$legacy = axismundi_actors_ensure_for_user( $users[0] );
	if ( ! $legacy instanceof Axismundi_Actor ) {
		throw new RuntimeException( 'Legacy fixture failed.' );
	}
	$fixtures[] = $legacy->get_identity_id();
	$legacy_id = $legacy->get_identity_id();
	$legacy_uri = $legacy->get_uri();
	$legacy_uuid = $legacy->get_uuid();
	$assert( $users[0] === $legacy->get_local_user_id() && $users[0] === $legacy->get_actor_author(), 'Legacy compatibility and personal attribution both present' );
	$assert( 'owner' === axismundi_actors_account_role( $legacy_id, $users[0] ), 'Creation seeds owner atomically' );
	$assert( axismundi_actors_account_is_personal( $legacy, $users[0] ), 'Personal ownership recognized' );
	$assert( is_wp_error( axismundi_actors_remove_manager( $legacy_id, $users[0] ) ), 'Legacy removal cannot detach personal ownership' );

	// Low-level storage fixture only: additional-account UI and lifecycle are the next slice.
	$second = axismundi_actors_create_local( array( 'actor_type' => 'Person', 'personal_owner_user_id' => $users[0], 'status' => 'public' ) );
	if ( ! $second instanceof Axismundi_Actor ) {
		throw new RuntimeException( 'Second personal fixture failed.' );
	}
	$fixtures[] = $second->get_identity_id();
	$assert( null === $second->get_local_user_id(), 'No duplicate upstream WP-user binding' );
	$assert( 2 === count( axismundi_actors_personal_accounts_for_user( $users[0] ) ), 'One User has two personal Accounts' );
	$assert( 2 === count( axismundi_actors_workspace_options( $users[0] ) ), 'Both personal Accounts are discoverable' );
	$assert( $legacy_id === axismundi_actors_get_for_user( $users[0] )->get_identity_id(), 'Legacy getter remains pinned, not first accessible Account' );
	$assert( axismundi_actors_managed_actor_can_manage( $legacy_id, $users[0] ) && 2 === count( axismundi_actors_list_manageable_actors( $users[0] ) ), 'Compatibility management APIs follow principal grants, not scope labels' );
	$assert( ! $second->is_handle_locked() && axismundi_actors_can_act_as( $second, $users[0] ), 'An optional discovery handle does not gate operation of a public Actor' );

	$organization = axismundi_actors_create_managed_actor( array( 'owner_user_id' => $users[0], 'actor_type' => 'Organization', 'status' => 'public' ) );
	if ( ! $organization instanceof Axismundi_Actor ) {
		throw new RuntimeException( 'Organization fixture failed.' );
	}
	$fixtures[] = $organization->get_identity_id();
	// The creator is the author, as with post_author, so the Organization is theirs; its type does not change that.
	$assert( $users[0] === $organization->get_actor_author() && axismundi_actors_account_is_personal( $organization, $users[0] )
		&& ! axismundi_actors_account_is_personal( $organization, $users[1] ), 'The creating user authors an Organization, and only they hold it personally' );
	$assert( 3 === count( axismundi_actors_workspace_options( $users[0] ) ), 'Personal and organization Accounts share one access model' );
	$added = axismundi_actors_write_manager_row( $second->get_identity_id(), $users[1], 'editor' );
	$assert( ! is_wp_error( $added ) && null !== axismundi_actors_resolve_workspace( $second->get_identity_id(), $users[1] ), 'Explicit personal delegation is readable by common kernel' );
	$assert( ! axismundi_actors_account_is_personal( $second, $users[1] ), 'Delegation does not transfer personal ownership' );
	$wpdb->delete( axismundi_actors_managers_table(), array( 'identity_id' => $second->get_identity_id(), 'user_id' => $users[1] ) );
	$assert( null === axismundi_actors_resolve_workspace( $second->get_identity_id(), $users[1] ), 'Personal delegation revocation takes effect' );

	// Simulate a pre-upgrade personal identity while keeping its canonical identifiers.
	$wpdb->delete( axismundi_actors_managers_table(), array( 'identity_id' => $legacy_id, 'user_id' => $users[0] ) );
	delete_option( 'ax_actors_account_access_version' );
	$assert( array() === axismundi_actors_workspace_options( $users[0] ), 'Incomplete migration fails closed' );
	$fail_migration = static function ( string $sql ) : string {
		return str_contains( $sql, 'INSERT INTO' ) && str_contains( $sql, "'owner', UTC_TIMESTAMP()" )
			? 'SELECT * FROM axismundi_test_missing_ownership_table' : $sql;
	};
	add_filter( 'query', $fail_migration );
	$prior_errors = $wpdb->suppress_errors( true );
	try {
		$failed = axismundi_actors_migrate_account_access();
	} finally {
		remove_filter( 'query', $fail_migration );
		$fail_migration = null;
		$wpdb->suppress_errors( $prior_errors );
	}
	$assert( ! $failed && ! axismundi_actors_account_access_ready(), 'SQL failure does not mark migration complete' );
	$assert( $users[0] === axismundi_actors_get_by_identity( $legacy_id )->get_actor_author(), 'Failed access repair preserves explicit personal attribution' );
	$assert( axismundi_actors_migrate_account_access(), 'Migration resumes successfully' );
	$after = axismundi_actors_get_by_identity( $legacy_id );
	$assert( $legacy_uri === $after->get_uri() && $legacy_uuid === $after->get_uuid() && $legacy_id === $after->get_identity_id(), 'Identity, UUID and URI preserved' );
	$assert( 'owner' === axismundi_actors_account_role( $legacy_id, $users[0] ), 'Legacy ownership backfilled' );
	$assert( axismundi_actors_migrate_account_access() && 3 === count( axismundi_actors_workspace_options( $users[0] ) ), 'Repeated migration is stable' );
	$assert( $users[0] === axismundi_actors_get_by_identity( $organization->get_identity_id() )->get_actor_author()
		&& $users[0] === axismundi_actors_get_by_identity( $second->get_identity_id() )->get_actor_author(),
		'Migration keeps the creating author and never infers one from a managed role' );
	$wpdb->update( axismundi_actors_managers_table(), array( 'role' => 'editor' ), array( 'identity_id' => $legacy_id, 'user_id' => $users[0] ) );
	delete_option( 'ax_actors_account_access_version' );
	$assert( ! axismundi_actors_migrate_account_access(), 'Conflicting personal-owner role blocks completion' );
	$stored_role = $wpdb->get_var( $wpdb->prepare( 'SELECT role FROM %i WHERE identity_id = %d AND user_id = %d', axismundi_actors_managers_table(), $legacy_id, $users[0] ) );
	$assert( 'editor' === $stored_role, 'Migration never silently promotes an existing role' );
	$wpdb->update( axismundi_actors_managers_table(), array( 'role' => 'owner' ), array( 'identity_id' => $legacy_id, 'user_id' => $users[0] ) );
	$assert( axismundi_actors_migrate_account_access(), 'Explicit conflict repair permits completion' );

	wp_set_current_user( $users[0] );
	$assert( is_wp_error( axismundi_actors_update_author( $organization->get_identity_id(), $users[1] ) ), 'Operating owner cannot use the administrator author editor' );
	$admin = wp_insert_user( array( 'user_login' => 'axown' . strtolower( wp_generate_password( 12, false, false ) ), 'user_pass' => wp_generate_password(), 'role' => 'administrator' ) );
	if ( is_wp_error( $admin ) ) { throw new RuntimeException( $admin->get_error_message() ); }
	$users[] = (int) $admin;
	wp_set_current_user( $admin );
	$organization_id = $organization->get_identity_id();
	$assert( true === axismundi_actors_update_author( $organization_id, $users[1] ), 'Administrator can assign an author to an Organization' );
	$assigned = axismundi_actors_get_by_identity( $organization_id );
	$assert( $users[1] === $assigned->get_actor_author() && $assigned->is_managed() === $organization->is_managed(), 'Attribution changes without reclassifying the Actor' );
	$assert( axismundi_actors_can_act_as( $assigned, $users[0] ) && ! axismundi_actors_can_act_as( $assigned, $users[1] ), 'Attribution alone does not move legacy C2S authority' );
	$assert( true === axismundi_actors_update_author( $organization_id, null )
		&& null === axismundi_actors_get_by_identity( $organization_id )->get_actor_author(), 'Administrator can clear author attribution' );
	wp_set_current_user( $previous_user );

	$before_count = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . axismundi_actors_identities_table() );
	$fail_migration = static function ( string $sql ) : string {
		return str_contains( $sql, 'INSERT INTO' ) && str_contains( $sql, 'ax_actor_managers' )
			? 'SELECT * FROM axismundi_test_missing_access_table' : $sql;
	};
	add_filter( 'query', $fail_migration );
	$prior_errors = $wpdb->suppress_errors( true );
	try {
		$failed_account = axismundi_actors_create_local( array( 'actor_type' => 'Person', 'personal_owner_user_id' => $users[0] ) );
	} finally {
		remove_filter( 'query', $fail_migration );
		$fail_migration = null;
		$wpdb->suppress_errors( $prior_errors );
	}
	$assert( is_wp_error( $failed_account ) && 'ax_actors_account_access' === $failed_account->get_error_code(), 'Owner write failure rejects creation' );
	$assert( $before_count === (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . axismundi_actors_identities_table() ), 'Failed owner write leaves no identity behind' );
	printf( "PASS: %d ownership checks\n", $checks );
} finally {
	wp_set_current_user( $previous_user );
	if ( null !== $fail_migration ) {
		remove_filter( 'query', $fail_migration );
	}
	if ( ! axismundi_actors_account_access_ready() ) {
		axismundi_actors_migrate_account_access();
	}
	// Delete only newly-created fixtures before deleting temporary users.
	foreach ( array_reverse( $fixtures ) as $id ) {
		$wpdb->delete( axismundi_actors_managers_table(), array( 'identity_id' => $id ) );
		$wpdb->delete( axismundi_actors_actors_table(), array( 'identity_id' => $id ) );
		$wpdb->delete( axismundi_actors_identities_table(), array( 'id' => $id ) );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $users as $id ) {
		wp_delete_user( $id );
	}
}
