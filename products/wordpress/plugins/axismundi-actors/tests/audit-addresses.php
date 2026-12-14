<?php
/**
 * Actor address ledger (current handle routing) regression.
 * Dev-only; dist-excluded.
 *
 * @package AxismundiActors
 */

defined( 'ABSPATH' ) || exit( 1 );

require_once dirname( __DIR__ ) . '/includes/repository.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once __DIR__ . '/legacy-install-fixtures.php';

global $wpdb;
$ax_addr_results = array();
$ax_addr_ids     = array();
$ax_addr_users   = array();

/**
 * @param array  $results Accumulator.
 * @param string $label Contract.
 * @param bool   $cond Holds.
 * @return void
 */
function ax_addr_assert( array &$results, string $label, bool $cond ) : void {
	$results[] = $cond;
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI test output.
	printf( "[%s] %s\n", $cond ? 'PASS' : 'FAIL', $label );
}

try {
	axismundi_actors_install();
	$addresses = axismundi_actors_addresses_table();

	// Schema gate.
	$cols    = (array) $wpdb->get_col( "SHOW COLUMNS FROM {$addresses}" ); // phpcs:ignore WordPress.DB
	/*
	 * Uniqueness is per kind of Actor, not global. A Person and a Group may hold the same acct
	 * on one host -- Lemmy allows exactly that -- and under a global unique key the second one
	 * cached was refused its address entirely and became unreachable by handle.
	 */
	$indexes = (array) $wpdb->get_results( "SHOW INDEX FROM {$addresses} WHERE Key_name = 'address_kind'", ARRAY_A ); // phpcs:ignore WordPress.DB
	$columns_in_key = array_column( $indexes, 'Column_name' );
	$legacy_global  = (array) $wpdb->get_col( "SHOW INDEX FROM {$addresses} WHERE Key_name = 'address_hash'" ); // phpcs:ignore WordPress.DB
	ax_addr_assert(
		$ax_addr_results,
		'the address ledger keys acct uniqueness on the Actor kind, not on the address alone',
		in_array( 'address_hash', $cols, true )
			&& in_array( 'actor_kind', $cols, true )
			&& array( 'address_hash', 'actor_kind' ) === $columns_in_key
			&& empty( $legacy_global )
			&& (float) get_option( 'ax_actors_db_version' ) >= 15
	);

	// register_handle writes a primary local_handle address the ledger can resolve.
	$u1 = (int) wp_insert_user( array( 'user_login' => 'ax_addr_alice', 'user_pass' => wp_generate_password(), 'role' => 'author' ) );
	$ax_addr_users[] = $u1;
	$a1 = axismundi_actors_ensure_for_user( $u1 );
	$ax_addr_ids[] = $a1->get_identity_id();
	axismundi_actors_register_handle( $a1->get_identity_id(), 'addr_alice' );
	$rows = axismundi_actors_get_addresses( $a1->get_identity_id() );
	$primary_handles = array_values( array_filter( $rows, static fn( array $row ) : bool => 'local_handle' === $row['address_type'] && 'primary' === $row['status'] ) );
	ax_addr_assert( $ax_addr_results, 'register_handle records a primary local_handle address', $a1->get_identity_id() === axismundi_actors_handle_owner( 'addr_alice' ) && 1 === count( $primary_handles ) && 'addr_alice' === $primary_handles[0]['address'] );

	// Backfill: an actor created with a handle but no address row gets one on install.
	$backfilled = axismundi_actors_audit_legacy_install(
		static function () : int {
			global $wpdb;
			$id = axismundi_actors_audit_legacy_actor( 'local', home_url( '/actors/' . wp_generate_uuid4() ), 'addr_seed' );
			// Exercise the address/body upgrade from after the required scope retirement.
			if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN actor_scope', axismundi_actors_actors_table() ) ) ) {
				throw new RuntimeException( 'Could not prepare the post-scope legacy fixture.' );
			}
			return $id;
		},
		static function ( int $id ) : bool {
			$handles = array_values( array_filter( axismundi_actors_get_addresses( $id ), static fn( array $row ) : bool => 'local_handle' === $row['address_type'] && 'primary' === $row['status'] ) );
			return axismundi_actors_body_installed() && '1' === get_option( 'ax_actors_body_version' ) && $id === axismundi_actors_handle_owner( 'addr_seed' ) && 1 === count( $handles ) && 'addr_seed' === $handles[0]['address'];
		}
	);
	ax_addr_assert( $ax_addr_results, 'install() backfills a primary address for a pre-existing handle', $backfilled );

	// Renaming releases the former slug.
	$u2 = (int) wp_insert_user( array( 'user_login' => 'ax_addr_bob', 'user_pass' => wp_generate_password(), 'role' => 'author' ) );
	$ax_addr_users[] = $u2;
	$a2 = axismundi_actors_ensure_for_user( $u2 );
	$ax_addr_ids[] = $a2->get_identity_id();
	$renamed = axismundi_actors_register_handle( $a1->get_identity_id(), 'addr_new' );
	$reused  = axismundi_actors_register_handle( $a2->get_identity_id(), 'addr_alice' );
	ax_addr_assert( $ax_addr_results, 'another Actor can claim a released slug', true === $renamed && true === $reused && $a2->get_identity_id() === axismundi_actors_handle_owner( 'addr_alice' ) );

	// The acct: namespace never collides with the handle namespace.
	$acct_hash = axismundi_actors_address_hash( 'acct', 'ns_test' );
	$wpdb->insert( $addresses, array( 'identity_id' => $a1->get_identity_id(), 'address_type' => 'acct', 'address' => 'ns_test', 'address_hash' => $acct_hash, 'status' => 'primary', 'created_at' => current_time( 'mysql', true ) ) ); // phpcs:ignore WordPress.DB
	$u3 = (int) wp_insert_user( array( 'user_login' => 'ax_addr_carol', 'user_pass' => wp_generate_password(), 'role' => 'author' ) );
	$ax_addr_users[] = $u3;
	$a3 = axismundi_actors_ensure_for_user( $u3 );
	$ax_addr_ids[] = $a3->get_identity_id();
	$handle_free = axismundi_actors_register_handle( $a3->get_identity_id(), 'ns_test' );
	ax_addr_assert( $ax_addr_results, 'an acct address does not reserve the same string as a handle', 0 === axismundi_actors_handle_owner( 'ns_test_zzz' ) && true === $handle_free && $a3->get_identity_id() === axismundi_actors_handle_owner( 'ns_test' ) );

} finally {
	foreach ( array_unique( $ax_addr_ids ) as $iid ) {
		$wpdb->delete( axismundi_actors_addresses_table(), array( 'identity_id' => (int) $iid ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixture cleanup.
		$wpdb->delete( axismundi_actors_actors_table(), array( 'identity_id' => (int) $iid ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixture cleanup.
		$wpdb->delete( axismundi_actors_identities_table(), array( 'id' => (int) $iid ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixture cleanup.
	}
	foreach ( $ax_addr_users as $u ) {
		if ( get_userdata( $u ) ) {
			wp_delete_user( $u );
		}
	}
}

$ax_addr_failures = count( array_filter( $ax_addr_results, static fn( bool $r ) : bool => ! $r ) );
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI test output.
printf( "\n== %d checks, %d failed ==\n", count( $ax_addr_results ), $ax_addr_failures );

if ( class_exists( 'WP_CLI' ) ) {
	WP_CLI::halt( $ax_addr_failures > 0 ? 1 : 0 );
}
exit( $ax_addr_failures > 0 ? 1 : 0 );
