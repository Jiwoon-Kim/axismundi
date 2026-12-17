<?php
/**
 * Install the Account role store and carry existing Accounts into it without changing what they allow.
 *
 * Each Account receives the built-in role of its Actor type. Wherever the legacy capability policy
 * allowed more or less than that role, the difference is written as an explicit Account override,
 * so an administrator can see it and remove it. The rule that extra Accounts get no default storage
 * is a separate, visible step; this migration does not slip it in (DESIGN-ACCOUNT-ENTITLEMENTS.md §10).
 *
 * Delegation (who may act on an Account) stays in the legacy delegates table for now.
 */
namespace Axismundi\Jmap;

defined( 'ABSPATH' ) || exit;

/** Permissions the legacy policy allows on one Account: Core, every non-policy capability, enabled policies. */
function legacy_allowed_permissions( int $actor_id, Registry $registry ) : array {
	$catalog = $registry->legacy_permission_catalog();
	$opt_in = array_fill_keys( $registry->policy_capabilities(), true );
	$allowed = array_fill_keys( $catalog[ CORE ] ?? array(), true );
	foreach ( $registry->account_providers() as $uri => $_ ) {
		if ( isset( $opt_in[ $uri ] ) ) {
			$policy = account_policy( $actor_id, $uri );
			if ( ! $policy || ! $policy->enabled ) { continue; }
		}
		foreach ( $catalog[ $uri ] ?? array() as $permission ) { $allowed[ $permission ] = true; }
	}
	return $allowed;
}

/** Call explicitly (WP-CLI or a coordinated cutover), never on a read path. */
function migrate_entitlement_store() : array {
	global $wpdb;
	if ( ! access_ready() ) { throw new \RuntimeException( 'Legacy Account storage is not ready.' ); }
	$version_key = 'ax_jmap_entitlement_store_version';
	$lock = 'ax-jmap-entitlements:' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->prefix ), 0, 32 );
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
		throw new \RuntimeException( 'The entitlement migration is already running.' );
	}
	$write = static function ( $result ) : int {
		if ( false === $result ) { throw new \RuntimeException( 'Entitlement migration write failed.' ); }
		return (int) $result;
	};
	$transaction = false;
	try {
		$version = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name=%s', $wpdb->options, $version_key ) );
		if ( $wpdb->last_error ) { throw new \RuntimeException( 'Cannot read the entitlement store version.' ); }
		if ( ENTITLEMENT_VERSION === $version ) { return array( 'already_migrated' => true ); }
		if ( null !== $version ) { throw new \RuntimeException( 'Unknown entitlement store version.' ); }

		$accounts = accounts_table();
		$roles = roles_table();
		$role_permissions = role_permissions_table();
		$account_roles = account_roles_table();
		$overrides_table = account_permissions_table();
		$quotas_table = account_quotas_table();
		// DDL commits implicitly in MySQL, so tables are created before the data transaction.
		$write( $wpdb->query( $wpdb->prepare( 'CREATE TABLE IF NOT EXISTS %i (
			slug varchar(191) PRIMARY KEY, label varchar(191) CHARACTER SET utf8mb4 NOT NULL, builtin tinyint(1) NOT NULL DEFAULT 0,
			updated_by bigint unsigned NULL, updated_at datetime NOT NULL
		) ENGINE=InnoDB DEFAULT CHARACTER SET ascii COLLATE ascii_bin', $roles ) ) );
		$write( $wpdb->query( $wpdb->prepare( "CREATE TABLE IF NOT EXISTS %i (
			role_slug varchar(191) NOT NULL, permission varchar(191) NOT NULL, effect enum('allow','deny') NOT NULL,
			PRIMARY KEY (role_slug,permission), FOREIGN KEY (role_slug) REFERENCES %i(slug) ON DELETE CASCADE
		) ENGINE=InnoDB DEFAULT CHARACTER SET ascii COLLATE ascii_bin", $role_permissions, $roles ) ) );
		$write( $wpdb->query( $wpdb->prepare( 'CREATE TABLE IF NOT EXISTS %i (
			account_id bigint unsigned NOT NULL, role_slug varchar(191) NOT NULL, PRIMARY KEY (account_id,role_slug),
			FOREIGN KEY (account_id) REFERENCES %i(actor_id) ON DELETE CASCADE, FOREIGN KEY (role_slug) REFERENCES %i(slug) ON DELETE CASCADE
		) ENGINE=InnoDB DEFAULT CHARACTER SET ascii COLLATE ascii_bin', $account_roles, $accounts, $roles ) ) );
		$write( $wpdb->query( $wpdb->prepare( "CREATE TABLE IF NOT EXISTS %i (
			account_id bigint unsigned NOT NULL, permission varchar(191) NOT NULL, effect enum('allow','deny') NOT NULL,
			PRIMARY KEY (account_id,permission), FOREIGN KEY (account_id) REFERENCES %i(actor_id) ON DELETE CASCADE
		) ENGINE=InnoDB DEFAULT CHARACTER SET ascii COLLATE ascii_bin", $overrides_table, $accounts ) ) );
		$write( $wpdb->query( $wpdb->prepare( 'CREATE TABLE IF NOT EXISTS %i (
			account_id bigint unsigned NOT NULL, quota_key varchar(191) NOT NULL, value bigint unsigned NOT NULL,
			PRIMARY KEY (account_id,quota_key), FOREIGN KEY (account_id) REFERENCES %i(actor_id) ON DELETE CASCADE
		) ENGINE=InnoDB DEFAULT CHARACTER SET ascii COLLATE ascii_bin', $quotas_table, $accounts ) ) );
		foreach ( array( $roles, $role_permissions, $account_roles, $overrides_table, $quotas_table, $accounts, $wpdb->options ) as $table ) {
			if ( 'InnoDB' !== $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table ) ) ) {
				throw new \RuntimeException( 'Entitlement migration requires transactional tables.' );
			}
		}
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $accounts ) );
		if ( $wpdb->last_error ) { throw new \RuntimeException( 'Cannot inspect the Account schema.' ); }
		if ( ! in_array( 'permissions_mode', $columns, true ) ) {
			$write( $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN permissions_mode enum('inherit','merge','replace') NOT NULL DEFAULT 'inherit'", $accounts ) ) );
		}

		$registry = runtime_registry();
		$opt_in = array_fill_keys( $registry->policy_capabilities(), true );
		$write( $wpdb->query( 'START TRANSACTION' ) );
		$transaction = true;
		$seeded = array();
		foreach ( BUILTIN_ROLES as $slug ) {
			$write( $wpdb->insert( $roles, array( 'slug' => $slug, 'label' => ucfirst( $slug ), 'builtin' => 1, 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) ) );
			$seeded[ $slug ] = array_fill_keys( builtin_role_permissions( $slug, $registry ), true );
			foreach ( $seeded[ $slug ] as $permission => $_ ) {
				$write( $wpdb->insert( $role_permissions, array( 'role_slug' => $slug, 'permission' => $permission, 'effect' => 'allow' ) ) );
			}
		}

		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT j.actor_id,a.actor_type FROM %i j JOIN %i a ON a.id=j.actor_id ORDER BY j.actor_id', $accounts, axismundi_actors_actors_table()
		), ARRAY_A );
		if ( $wpdb->last_error ) { throw new \RuntimeException( 'Cannot read legacy Accounts.' ); }
		$counts = array( 'accounts' => count( $rows ), 'roles' => array(), 'overrides_allow' => 0, 'overrides_deny' => 0, 'merge_accounts' => 0, 'quotas' => 0 );
		foreach ( $rows as $row ) {
			$actor_id = (int) $row['actor_id'];
			$slug = default_role_for_actor_type( (string) $row['actor_type'] );
			$role = array();
			if ( null !== $slug ) {
				$write( $wpdb->insert( $account_roles, array( 'account_id' => $actor_id, 'role_slug' => $slug ) ) );
				$role = $seeded[ $slug ];
				$counts['roles'][ $slug ] = ( $counts['roles'][ $slug ] ?? 0 ) + 1;
			}
			$legacy = legacy_allowed_permissions( $actor_id, $registry );
			$delta = array_fill_keys( array_keys( array_diff_key( $legacy, $role ) ), 'allow' )
				+ array_fill_keys( array_keys( array_diff_key( $role, $legacy ) ), 'deny' );
			foreach ( $delta as $permission => $effect ) {
				$write( $wpdb->insert( $overrides_table, array( 'account_id' => $actor_id, 'permission' => $permission, 'effect' => $effect ) ) );
				++$counts[ 'overrides_' . $effect ];
			}
			if ( $delta ) {
				$write( $wpdb->update( $accounts, array( 'permissions_mode' => 'merge' ), array( 'actor_id' => $actor_id ) ) );
				++$counts['merge_accounts'];
			}
			$limits = array();
			foreach ( array_keys( $opt_in ) as $uri ) {
				$policy = account_policy( $actor_id, $uri );
				if ( ! $policy || ! $policy->enabled ) { continue; }
				foreach ( $policy->limits as $key => $value ) {
					if ( null === $value ) { continue; }
					if ( ! is_int( $value ) || $value < 0 || ( isset( $limits[ $key ] ) && $limits[ $key ] !== $value ) ) {
						throw new \RuntimeException( 'A legacy quota cannot be mapped without changing its meaning.' );
					}
					$limits[ $key ] = $value;
				}
			}
			foreach ( $limits as $key => $value ) {
				$counts['quotas'] += $write( $wpdb->insert( $quotas_table, array( 'account_id' => $actor_id, 'quota_key' => $key, 'value' => $value ) ) );
			}
		}
		$write( $wpdb->insert( $wpdb->options, array( 'option_name' => $version_key, 'option_value' => ENTITLEMENT_VERSION, 'autoload' => 'no' ) ) );
		$write( $wpdb->query( 'COMMIT' ) );
		$transaction = false;
		wp_cache_delete( $version_key, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return $counts;
	} finally {
		if ( $transaction ) { $wpdb->query( 'ROLLBACK' ); }
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}
