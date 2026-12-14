<?php
/** Local wp-env only: mutable Actor slugs and a read-only WebFinger lookup. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }
require_once ABSPATH . 'wp-admin/includes/user.php';
global $wpdb;
$ids = array();
$pass = $fail = 0;
$check = static function ( bool $ok, string $message ) use ( &$pass, &$fail ) : void {
	if ( $ok ) { ++$pass; } else { ++$fail; }
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $message . "\n";
};
$host = axismundi_actors_webfinger_authority();
$first = 'slug_' . strtolower( wp_generate_password( 9, false ) );
$next = $first . '_next';
$lookup = static fn( string $handle ) => axismundi_actors_webfinger_descriptor( 'acct:' . $handle . '@' . $host );
$create = static function ( array $args = array() ) use ( &$ids ) : int {
	$actor = axismundi_actors_create_local( $args + array( 'name' => 'Slug audit' ) );
	if ( ! $actor instanceof Axismundi_Actor ) { throw new RuntimeException( 'Cannot create Actor fixture.' ); }
	$ids[] = $actor->get_identity_id();
	return $actor->get_identity_id();
};
$rows = static fn( int $id ) => axismundi_actors_get_addresses( $id );
$initial_user = get_current_user_id();
$user_id = null;
try {
	$user_id = wp_insert_user( array( 'user_login' => $first, 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	if ( is_wp_error( $user_id ) ) { throw new RuntimeException( $user_id->get_error_message() ); }
	$a = $create( array( 'actor_author' => $user_id, 'status' => 'disabled' ) );
	axismundi_actors_set_status( $a, 'public' );
	$check( ! array_filter( $rows( $a ), static fn( $row ) => 'acct' === $row['address_type'] ), 'Publishing a handleless Actor writes no acct' );
	$check( is_wp_error( $lookup( '' ) ) && ! axismundi_actors_record_verified_acct_address( $a, '@' . $first . '.test' ), 'Empty acct user is neither resolvable nor writable' );
	$check( true === axismundi_actors_register_handle( $a, $first ) && is_array( $lookup( $first ) ), 'Initial slug resolves' );
	$before = $rows( $a );
	sleep( 1 );
	$lookup( $first );
	$check( $before === $rows( $a ), 'WebFinger lookup does not write the address ledger' );
	$check( true === axismundi_actors_register_handle( $a, $next ) && is_wp_error( $lookup( $first ) ) && is_array( $lookup( $next ) ), 'Renaming releases the old WebFinger slug' );
	$actor = axismundi_actors_get_by_identity( $a );
	$check( $next . '@' . $host === axismundi_actors_primary_acct_address( $actor ), 'Primary acct follows the new slug' );
	if ( function_exists( '\Axismundi\Jmap\server' ) ) {
		wp_set_current_user( $user_id );
		try {
			$session = \Axismundi\Jmap\server()->accounts();
			$check( $next . '@' . $host === ( $session->accounts->{'a' . $a}->name ?? '' ), 'JMAP Session Account name follows the new slug' );
		} finally { wp_set_current_user( $initial_user ); }
	}
	$b = $create();
	$check( true === axismundi_actors_register_handle( $b, $first ), 'Another Actor can immediately reuse the old slug' );
	axismundi_actors_set_status( $a, 'tombstone' );
	$check( null === $wpdb->get_var( $wpdb->prepare( 'SELECT preferred_username FROM %i WHERE identity_id=%d', axismundi_actors_actors_table(), $a ) ), 'Tombstone stores no preferredUsername' );
	$gone = rest_do_request( new WP_REST_Request( 'GET', '/' . AXISMUNDI_AP_ID_NAMESPACE . '/actors/' . $actor->get_uuid() ) );
	$check( in_array( $gone->get_status(), array( 404, 410 ), true ) && ! array_key_exists( 'preferredUsername', (array) $gone->get_data() ),
		'Deleted Actor is not served with a preferredUsername' );
	$check( true === axismundi_actors_register_handle( $b, $next ), 'Another Actor can reuse a deleted slug' );
	$addresses = axismundi_actors_addresses_table();
	$wpdb->delete( $addresses, array( 'identity_id' => $b, 'address_type' => 'acct' ) );
	$old_acct = $next . '@previous.example.test';
	$check( axismundi_actors_record_local_acct_address( $b, $old_acct ), 'Seed a former authority with no current acct row' );
	$remote_uri = 'https://example.com/actors/' . $first;
	$remote = axismundi_actors_upsert_remote( array( 'uri' => $remote_uri, 'actor_type' => 'Person',
		'preferred_username' => $first, 'payload' => array( 'id' => $remote_uri, 'type' => 'Person' ),
		'endpoints' => array( 'inbox' => $remote_uri . '/inbox', 'outbox' => $remote_uri . '/outbox' ) ) );
	if ( ! $remote instanceof Axismundi_Actor ) { throw new RuntimeException( 'Cannot create remote Actor fixture.' ); }
	$remote_id = $remote->get_identity_id();
	$ids[] = $remote_id;
	$check( axismundi_actors_record_verified_acct_address( $remote_id, $first . '@example.com' ), 'Seed a verified remote acct' );
	$remote_before = $rows( $remote_id );
	$legacy = array( 'identity_id' => $b, 'status' => 'reserved', 'address_type' => 'former_handle',
		'address' => $first, 'address_hash' => axismundi_actors_address_hash( 'local_handle', $first ), 'created_at' => current_time( 'mysql', true ) );
	$injected = false !== $wpdb->insert( axismundi_actors_addresses_table(), $legacy );
	$injected = $injected && false !== $wpdb->insert( axismundi_actors_addresses_table(), array_merge( $legacy, array(
		'status' => 'primary', 'address_type' => 'acct', 'address' => '@' . $first . '.test',
		'address_hash' => axismundi_actors_address_hash( 'acct', '@' . $first . '.test' ),
	) ) );
	$check( $injected && 0 === axismundi_actors_handle_owner( $first ), 'Legacy reservation never counts as an active claim' );
	$wpdb->update( axismundi_actors_actors_table(), array( 'preferred_username' => $first ), array( 'identity_id' => $a ) );
	$migrated = axismundi_actors_migrate_handle_slugs();
	$after = $rows( $b );
	$check( $migrated && $next . '@' . $host === axismundi_actors_primary_acct_address( axismundi_actors_get_by_identity( $b ) ),
		'Upgrade restores a missing acct at the current authority' );
	$check( ! in_array( $old_acct, array_column( $after, 'address' ), true ), 'Upgrade removes the old local authority' );
	$check( $remote_before === $rows( $remote_id ), 'Upgrade preserves remote acct rows' );
	$check( $migrated && axismundi_actors_migrate_handle_slugs() && $after === $rows( $b )
		&& ! array_filter( $after, static fn( $row ) => 'former_handle' === $row['address_type'] || str_starts_with( $row['address'], '@' ) )
		&& null === $wpdb->get_var( $wpdb->prepare( 'SELECT preferred_username FROM %i WHERE identity_id=%d', axismundi_actors_actors_table(), $a ) ),
		'Migration removes legacy addresses and clears old tombstone slugs on repeat runs' );
} finally {
	foreach ( $ids as $id ) {
		axismundi_actors_set_status( $id, 'tombstone' );
		$wpdb->delete( axismundi_actors_addresses_table(), array( 'identity_id' => $id ) );
	}
	if ( is_int( $user_id ) ) { wp_delete_user( $user_id ); }
}
echo "PASS: $pass; FAIL: $fail\n";
if ( $fail ) { exit( 1 ); }
