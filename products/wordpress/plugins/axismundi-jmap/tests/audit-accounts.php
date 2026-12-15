<?php
/** Run with wp eval-file in a disposable development site. @package AxismundiJmap */

defined( 'ABSPATH' ) || exit( 1 );

require_once dirname( __DIR__ ) . '/axismundi-jmap.php';

use function Axismundi\Jmap\account_actors;
use function Axismundi\Jmap\resolve_account_actor;

if ( ! function_exists( 'axismundi_actors_create_managed_actor' ) ) {
	throw new RuntimeException( 'Actors must be active.' );
}

$users = array();
$managed = null;
$person = null;
$initial_user = get_current_user_id();
$checks = 0;
$assert = static function ( bool $condition, string $label ) use ( &$checks ) : void {
	++$checks;
	if ( ! $condition ) {
		throw new RuntimeException( $label );
	}
};

try {
	foreach ( array( 'author', 'administrator' ) as $role ) {
		$id = wp_insert_user( array( 'user_login' => 'axjmap' . strtolower( wp_generate_password( 12, false, false ) ), 'user_pass' => wp_generate_password(), 'role' => $role ) );
		if ( is_wp_error( $id ) ) {
			throw new RuntimeException( $id->get_error_message() );
		}
		$users[] = (int) $id;
	}
	$person = axismundi_actors_ensure_for_user( $users[0] );
	if ( ! $person instanceof Axismundi_Actor ) {
		throw new RuntimeException( 'Person fixture failed.' );
	}
	$personal_id = \Axismundi\Jmap\account_id_for_actor( (int) $person->get_identity_id() );
	$assert( null !== resolve_account_actor( $personal_id, $users[0] ), 'Own Person is an Account' );
	$assert( ! $person->is_handle_locked() && axismundi_actors_can_act_as( $person, $users[0] ), 'Handleless public Person keeps data and publication access' );
	$assert( isset( axismundi_actors_workspace_options( $users[0] )[ $person->get_identity_id() ] ), 'Actors independently lists the workspace' );
	$acting = array_map( static fn( $actor ) => $actor->get_identity_id(), axismundi_actors_acting_actor_options( $users[0] ) );
	$assert( in_array( $person->get_identity_id(), $acting, true ), 'Handleless public workspace can publish' );
	$assert( null === resolve_account_actor( $personal_id, $users[1] ), 'Admin cannot read another personal Account' );
	$managed = axismundi_actors_create_managed_actor( array( 'owner_user_id' => $users[0], 'actor_type' => 'Organization', 'preferred_username' => 'axjmap' . strtolower( wp_generate_password( 10, false, false ) ), 'status' => 'public' ) );
	if ( is_wp_error( $managed ) ) {
		throw new RuntimeException( $managed->get_error_message() );
	}
	$account_id = \Axismundi\Jmap\account_id_for_actor( (int) $managed->get_identity_id() );
	global $wpdb;
	$delegate = static fn( int $user ) => array( 'account_id' => $managed->get_identity_id(), 'user_id' => $user );
	$assert( null === resolve_account_actor( $account_id, $users[0] ), 'Actor management does not implicitly grant JMAP access' );
	$assert( 1 === $wpdb->insert( \Axismundi\Jmap\delegates_table(), $delegate( $users[0] ) + array( 'rights' => 'write' ) ), 'Owner receives an explicit JMAP delegation' );
	$assert( null !== resolve_account_actor( $account_id, $users[0] ), 'Owner can resolve delegated Account' );
	$assert( null === resolve_account_actor( $account_id, $users[1] ), 'No implicit admin override' );
	$assert( isset( account_actors( $users[0] )[ $personal_id ], account_actors( $users[0] )[ $account_id ] ), 'Lists personal and managed Accounts' );
	$result = axismundi_actors_add_manager( $managed->get_identity_id(), $users[1], 'editor' );
	if ( is_wp_error( $result ) ) {
		throw new RuntimeException( $result->get_error_message() );
	}
	$assert( null === resolve_account_actor( $account_id, $users[1] ), 'Actor editor role alone does not grant JMAP access' );
	$assert( 1 === $wpdb->insert( \Axismundi\Jmap\delegates_table(), $delegate( $users[1] ) + array( 'rights' => 'read' ) ), 'Editor receives an explicit JMAP delegation' );
	$assert( null !== resolve_account_actor( $account_id, $users[1] ), 'JMAP delegate can resolve Account identity' );
	$result = axismundi_actors_remove_manager( $managed->get_identity_id(), $users[1] );
	if ( is_wp_error( $result ) ) {
		throw new RuntimeException( $result->get_error_message() );
	}
	$assert( 1 === $wpdb->delete( \Axismundi\Jmap\delegates_table(), $delegate( $users[1] ) ), 'JMAP delegation removed' );
	$assert( null === resolve_account_actor( $account_id, $users[1] ), 'Revocation takes effect immediately' );
	$assert( ! isset( account_actors( $users[1] )[ $account_id ] ), 'Revoked Account disappears from list' );
	axismundi_actors_set_status( $managed->get_identity_id(), 'disabled' );
	$assert( null === resolve_account_actor( $account_id, $users[0] ) && ! isset( account_actors( $users[0] )[ $account_id ] ), 'Disabled workspace disappears from resolve and list' );
	axismundi_actors_set_status( $managed->get_identity_id(), 'public' );
	$assert( null !== resolve_account_actor( $account_id, $users[0] ), 'Restored workspace becomes accessible' );
	axismundi_actors_register_handle( $person->get_identity_id(), 'axjmap' . strtolower( wp_generate_password( 10, false, false ) ) );
	$person = axismundi_actors_get_by_identity( $person->get_identity_id() );
	$assert( axismundi_actors_can_act_as( $person, $users[0] )
		&& $personal_id === \Axismundi\Jmap\account_id_for_actor( $person->get_identity_id() ), 'Handle registration does not change Account identity or publishing rights' );
	$choice = axismundi_actors_set_acting_actor( $users[0], $managed->get_identity_id() );
	$assert( true === $choice, 'Existing publishing selector still works' );
	$assert( $managed->get_identity_id() === axismundi_actors_acting_actor( $users[0] )->get_identity_id(), 'Selection persists' );
	$assert( null !== resolve_account_actor( $personal_id, $users[0] ), 'Explicit Account access does not depend on selected Actor' );
	foreach ( array( 'a0', 'a01', 'a-1', $account_id . 'x', 'a99999999999999999999999999999999' ) as $invalid ) {
		$assert( null === resolve_account_actor( $invalid, $users[0] ), 'Malformed Account ID rejected' );
	}
	$assert( null === resolve_account_actor( $account_id, 0 ) && array() === account_actors( 0 ), 'Anonymous caller rejected' );
	printf( "PASS: %d Account checks\n", $checks );
} finally {
	wp_set_current_user( $initial_user );
	// Remove only identities created by this fixture, then the temporary WP users.
	$fixtures = array_merge( array( $managed ), array_map( 'axismundi_actors_get_for_user', $users ) );
	foreach ( $fixtures as $fixture ) {
		if ( ! $fixture instanceof Axismundi_Actor ) { continue; }
		global $wpdb;
		$id = $fixture->get_identity_id();
		foreach ( array( axismundi_actors_managers_table(), axismundi_actors_signing_keys_table(), axismundi_actors_keys_table(), axismundi_actors_endpoints_table(), axismundi_actors_addresses_table(), axismundi_actors_texts_table(), axismundi_actors_fetch_state_table(), axismundi_actors_asset_cache_table(), axismundi_actors_identity_relations_table() ) as $table ) { $wpdb->delete( $table, array( 'identity_id' => $id ) ); }
		$wpdb->delete( axismundi_actors_actors_table(), array( 'id' => $id ) );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $users as $id ) {
		wp_delete_user( $id );
	}
}
