<?php
/** JMAP-owned Account configuration; Actors owns identity, lifetime and access. */
namespace Axismundi\Jmap;
defined( 'ABSPATH' ) || exit;

function accounts_table() : string { global $wpdb; return $wpdb->prefix . 'ax_jmap_accounts'; }
function policies_table() : string { global $wpdb; return $wpdb->prefix . 'ax_jmap_account_capabilities'; }
function delegates_table() : string { global $wpdb; return $wpdb->prefix . 'ax_jmap_account_delegates'; }
function access_ready() : bool { return '2' === get_option( 'ax_jmap_db_version' ) && '1' === get_option( 'ax_jmap_access_version' ); }

function install_delegates() : void {
	if ( access_ready() || '2' !== get_option( 'ax_jmap_db_version' ) ) { return; }
	global $wpdb;
	$table = delegates_table();
	$parent = accounts_table();
	$charset = $wpdb->get_charset_collate();
	if ( false !== $wpdb->query( "CREATE TABLE IF NOT EXISTS {$table} (
		account_id bigint(20) unsigned NOT NULL,
		user_id bigint(20) unsigned NOT NULL,
		rights varchar(5) NOT NULL,
		PRIMARY KEY (account_id,user_id),
		KEY user_accounts (user_id,account_id),
		FOREIGN KEY (account_id) REFERENCES {$parent}(actor_id) ON DELETE CASCADE
	) ENGINE=InnoDB {$charset}" ) ) { update_option( 'ax_jmap_access_version', '1', false ); }
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\install_delegates', 21 );

function delete_user_delegations( int $user_id ) : void {
	if ( ! access_ready() ) { return; }
	global $wpdb;
	$wpdb->delete( delegates_table(), array( 'user_id' => $user_id ), array( '%d' ) );
}
add_action( 'delete_user', __NAMESPACE__ . '\\delete_user_delegations' );

/** Read-only site inventory; not the authenticated Session's accessible Account list. */
function admin_account_inventory( int $page = 1, int $per_page = 50 ) : array {
	if ( ! current_user_can( 'manage_options' ) ) { throw new \RuntimeException( 'Account inventory requires site administration.' ); }
	if ( '2' !== get_option( 'ax_jmap_db_version' ) ) { return array( 'items' => array(), 'total' => 0 ); }
	global $wpdb;
	$per_page = max( 1, min( 100, $per_page ) );
	$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', accounts_table() ) );
	$items = $wpdb->get_results( $wpdb->prepare( 'SELECT actor_id,revision,updated_at FROM %i ORDER BY actor_id LIMIT %d OFFSET %d', accounts_table(), $per_page, ( max( 1, $page ) - 1 ) * $per_page ), ARRAY_A );
	if ( $wpdb->last_error ) { throw new \RuntimeException( 'Account inventory unavailable.' ); }
	return array( 'items' => $items, 'total' => $total );
}

function install_account_store() : bool {
	if ( '1' !== get_option( 'ax_actors_body_version' ) || ! function_exists( 'axismundi_actors_actors_table' ) ) { return false; }
	$version = get_option( 'ax_jmap_db_version' );
	if ( '1' === $version ) { return migrate_account_ids(); }
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$accounts = accounts_table();
	$policies = policies_table();
	$actors = axismundi_actors_actors_table();
	$charset = $wpdb->get_charset_collate();
	dbDelta( "CREATE TABLE {$accounts} (
		actor_id bigint(20) unsigned NOT NULL,
		revision bigint(20) unsigned NOT NULL DEFAULT 1,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (actor_id)
	) ENGINE=InnoDB {$charset};
	CREATE TABLE {$policies} (
		account_id bigint(20) unsigned NOT NULL,
		capability_uri varchar(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
		enabled tinyint(1) NOT NULL DEFAULT 0,
		limits_json longtext NOT NULL,
		updated_by bigint(20) unsigned NOT NULL,
		updated_at datetime NOT NULL,
		PRIMARY KEY  (account_id, capability_uri)
	) ENGINE=InnoDB {$charset};" );
	foreach ( array( array( $accounts, 'actor_id', $actors, 'id' ), array( $policies, 'account_id', $accounts, 'actor_id' ) ) as [ $table, $column, $parent, $key ] ) {
		$fk = $wpdb->get_var( $wpdb->prepare( 'SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s AND COLUMN_NAME=%s AND REFERENCED_TABLE_NAME=%s', $table, $column, $parent ) );
		if ( $wpdb->last_error ) { return false; }
		if ( null === $fk && false === $wpdb->query( "ALTER TABLE {$table} ADD FOREIGN KEY ({$column}) REFERENCES {$parent}({$key}) ON DELETE CASCADE" ) ) { return false; }
	}
	// Activation/recovery writes configuration, never new Actors or access grants.
	$missing = $wpdb->get_col( "SELECT a.id FROM {$actors} a LEFT JOIN {$accounts} j ON j.actor_id=a.id WHERE a.origin='local' AND j.actor_id IS NULL" );
	if ( $wpdb->last_error ) { return false; }
	if ( false === $wpdb->query( "INSERT INTO {$accounts} (actor_id,revision,updated_at) SELECT id,1,UTC_TIMESTAMP() FROM {$actors} WHERE origin='local' ON DUPLICATE KEY UPDATE actor_id=VALUES(actor_id)" ) ) { return false; }
	// Recovered Accounts are new Accounts: they get their default role like any other (§5.0b).
	if ( $missing && ! assign_default_roles( array_map( 'intval', $missing ) ) ) { return false; }
	if ( $missing ) { setup_accounts( array_map( 'intval', $missing ) ); }
	if ( '2' === $version ) { return true; }
	update_option( 'ax_jmap_db_version', '1', false );
	return migrate_account_ids();
}

function maybe_install_account_store() : void {
	if ( '2' !== get_option( 'ax_jmap_db_version' ) ) { install_account_store(); }
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\maybe_install_account_store', 20 );

function provision_account( \Axismundi_Actor $actor ) : bool {
	if ( ! $actor->is_local() || '2' !== get_option( 'ax_jmap_db_version' ) ) { return false; }
	global $wpdb;
	$inserted = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (actor_id,revision,updated_at) VALUES (%d,1,UTC_TIMESTAMP())', accounts_table(), $actor->get_identity_id() ) );
	if ( false === $inserted ) { return false; }
	// Only a newly created Account receives the default role. Re-provisioning an existing Account must
	// not restore roles an administrator removed on purpose (§5.0b).
	if ( 1 !== $inserted ) { return true; }
	if ( ! assign_default_roles( array( $actor->get_identity_id() ) ) ) { return false; }
	setup_accounts( array( $actor->get_identity_id() ) );
	return true;
}

/**
 * Let modules set up what an Account starts with (a Principal, a Todo store). Runs for a newly created
 * Account and once for every existing one after the upgrade (maybe_upgrade_entitlements()), so listeners
 * must be idempotent and must check their own readiness. A failure is logged, never thrown into Actor creation.
 */
function setup_accounts( array $actor_ids ) : void {
	foreach ( $actor_ids as $actor_id ) {
		try { do_action( 'axismundi_jmap_account_setup', (int) $actor_id ); }
		catch ( \Throwable $error ) { error_log( 'JMAP Account setup failed: ' . get_class( $error ) ); }
	}
}
add_action( 'axismundi_actors_local_actor_created', __NAMESPACE__ . '\\provision_account' );

/** Absence is denial. This function neither provisions nor repairs on a read. */
function account_policy( int $actor_id, string $capability ) : ?\stdClass {
	if ( '2' !== get_option( 'ax_jmap_db_version' ) ) { return null; }
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT enabled,limits_json FROM %i WHERE account_id=%d AND capability_uri=%s', policies_table(), $actor_id, $capability ), ARRAY_A );
	if ( $wpdb->last_error ) { throw new \RuntimeException( 'Account policy storage is unavailable.' ); }
	if ( ! $row ) { return null; }
	$limits = json_decode( $row['limits_json'], false, 32, JSON_THROW_ON_ERROR );
	if ( ! $limits instanceof \stdClass ) { throw new \LogicException( 'Invalid stored Account policy.' ); }
	return (object) array( 'enabled' => 1 === (int) $row['enabled'], 'limits' => $limits );
}

/** Administrative entitlement is not a grant to operate the Actor. */
function set_account_policy( int $actor_id, string $capability, bool $enabled, \stdClass $limits, Registry $registry, ?int $expected_revision = null ) {
	if ( get_current_user_id() <= 0 || ! current_user_can( 'manage_options' ) ) { return new \WP_Error( 'ax_jmap_policy_forbidden', 'Administrative authority is required.' ); }
	$actor = axismundi_actors_get_by_identity( $actor_id );
	if ( ! $actor instanceof \Axismundi_Actor || ! $actor->is_local() || 'tombstone' === $actor->get_status() ) { return new \WP_Error( 'ax_jmap_policy_account', 'A live local Account is required.' ); }
	if ( CORE === $capability || ! $registry->validate_policy( $capability, $limits ) ) { return new \WP_Error( 'ax_jmap_policy_invalid', 'Unsupported capability or invalid limits.' ); }
	if ( '2' !== get_option( 'ax_jmap_db_version' ) ) { return new \WP_Error( 'ax_jmap_policy_storage', 'Account storage is unavailable.' ); }
	global $wpdb;
	if ( false === $wpdb->query( 'START TRANSACTION' ) ) { return new \WP_Error( 'ax_jmap_policy_storage', 'Could not start policy update.' ); }
	try {
		$state = $wpdb->get_row( $wpdb->prepare( 'SELECT origin,status FROM %i WHERE id=%d FOR UPDATE', axismundi_actors_actors_table(), $actor_id ), ARRAY_A );
		if ( ! $state || 'local' !== $state['origin'] || 'tombstone' === $state['status'] || ! provision_account( $actor ) ) { throw new \RuntimeException( 'Account is unavailable.' ); }
		$revision = $wpdb->get_var( $wpdb->prepare( 'SELECT revision FROM %i WHERE actor_id=%d FOR UPDATE', accounts_table(), $actor_id ) );
		if ( null === $revision || $wpdb->last_error ) { throw new \RuntimeException( 'Could not lock Account configuration.' ); }
		if ( null !== $expected_revision && $expected_revision !== (int) $revision ) { $wpdb->query( 'ROLLBACK' ); return new \WP_Error( 'ax_jmap_policy_stale', 'Account configuration changed.' ); }
		$json = json_encode( $limits, JSON_THROW_ON_ERROR );
		$ok = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (account_id,capability_uri,enabled,limits_json,updated_by,updated_at) VALUES (%d,%s,%d,%s,%d,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),limits_json=VALUES(limits_json),updated_by=VALUES(updated_by),updated_at=VALUES(updated_at)', policies_table(), $actor_id, $capability, (int) $enabled, $json, get_current_user_id() ) );
		if ( false === $ok || false === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET revision=revision+1,updated_at=UTC_TIMESTAMP() WHERE actor_id=%d', accounts_table(), $actor_id ) ) ) { throw new \RuntimeException( 'Could not store Account configuration.' ); }
		// With the role store installed the Account ceiling decides whether the capability is there at all,
		// so enabling opens its permissions as allow overrides and disabling withdraws them, in the same
		// transaction. The policy row keeps the limits until quota moves to the Account.
		$permissions = array_keys( array_filter( $registry->permission_catalog(), static fn( $entry ) => in_array( $capability, $entry['capabilities'], true ) ) );
		if ( ! ( $enabled ? allow_account_permissions( $actor_id, $permissions ) : withdraw_account_permissions( $actor_id, $permissions ) ) ) { throw new \RuntimeException( 'Could not store Account permissions.' ); }
		if ( false === $wpdb->query( 'COMMIT' ) ) { throw new \RuntimeException( 'Could not commit Account configuration.' ); }
		return true;
	} catch ( \Throwable $error ) {
		$wpdb->query( 'ROLLBACK' );
		return new \WP_Error( 'ax_jmap_policy_storage', 'Account policy update failed.' );
	}
}
