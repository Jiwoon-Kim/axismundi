<?php
/** Prepare the entitlement store without switching the live Session projector. */
namespace Axismundi\Jmap;

defined( 'ABSPATH' ) || exit;

/**
 * Read legacy configuration into the new store. Call during a coordinated
 * cutover with writers stopped. Until then the legacy store stays authoritative.
 */
function migrate_entitlement_store() : array {
	global $wpdb;
	if ( ! access_ready() ) { throw new \RuntimeException( 'Legacy Account storage is not ready.' ); }
	$prefix = $wpdb->prefix . 'ax_jmap_';
	$roles = $prefix . 'account_roles';
	$role_permissions = $prefix . 'account_role_permissions';
	$permissions = $prefix . 'account_permissions';
	$role_quotas = $prefix . 'role_quotas';
	$account_quotas = $prefix . 'account_quotas';
	$access = $prefix . 'account_access';
	$access_permissions = $prefix . 'access_permissions';
	$role_map = $prefix . 'wp_role_map';
	$version_key = 'ax_jmap_entitlement_store_version';
	$lock = 'ax-jmap-entitlements:' . substr( hash( 'sha256', DB_NAME . ':' . $prefix ), 0, 32 );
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
		if ( '1' === $version ) { return array( 'already_migrated' => true ); }
		if ( null !== $version ) { throw new \RuntimeException( 'Unknown entitlement store version.' ); }

		$accounts = accounts_table();
		$write( $wpdb->query( $wpdb->prepare( 'CREATE TABLE IF NOT EXISTS %i (
			slug varchar(191) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
			label varchar(191) CHARACTER SET utf8mb4 NOT NULL, updated_by bigint unsigned NULL, updated_at datetime NOT NULL
		) ENGINE=InnoDB DEFAULT CHARACTER SET ascii COLLATE ascii_bin', $roles ) ) );
		$write( $wpdb->query( $wpdb->prepare( "CREATE TABLE IF NOT EXISTS %i (
			role_slug varchar(191) NOT NULL, permission varchar(191) NOT NULL, effect enum('allow','deny') NOT NULL,
			PRIMARY KEY (role_slug,permission), FOREIGN KEY (role_slug) REFERENCES %i(slug) ON DELETE CASCADE
		) ENGINE=InnoDB DEFAULT CHARACTER SET ascii COLLATE ascii_bin", $role_permissions, $roles ) ) );
		$write( $wpdb->query( $wpdb->prepare( "CREATE TABLE IF NOT EXISTS %i (
			account_id bigint unsigned NOT NULL, permission varchar(191) NOT NULL, effect enum('allow','deny') NOT NULL,
			PRIMARY KEY (account_id,permission), FOREIGN KEY (account_id) REFERENCES %i(actor_id) ON DELETE CASCADE
		) ENGINE=InnoDB DEFAULT CHARACTER SET ascii COLLATE ascii_bin", $permissions, $accounts ) ) );
		$write( $wpdb->query( $wpdb->prepare( 'CREATE TABLE IF NOT EXISTS %i (
			role_slug varchar(191) NOT NULL, quota_key varchar(191) NOT NULL, value bigint unsigned NOT NULL,
			PRIMARY KEY (role_slug,quota_key), FOREIGN KEY (role_slug) REFERENCES %i(slug) ON DELETE CASCADE
		) ENGINE=InnoDB DEFAULT CHARACTER SET ascii COLLATE ascii_bin', $role_quotas, $roles ) ) );
		$write( $wpdb->query( $wpdb->prepare( 'CREATE TABLE IF NOT EXISTS %i (
			account_id bigint unsigned NOT NULL, quota_key varchar(191) NOT NULL, value bigint unsigned NOT NULL,
			PRIMARY KEY (account_id,quota_key), FOREIGN KEY (account_id) REFERENCES %i(actor_id) ON DELETE CASCADE
		) ENGINE=InnoDB DEFAULT CHARACTER SET ascii COLLATE ascii_bin', $account_quotas, $accounts ) ) );
		$write( $wpdb->query( $wpdb->prepare( "CREATE TABLE IF NOT EXISTS %i (
			account_id bigint unsigned NOT NULL, user_id bigint unsigned NOT NULL, relation enum('personal','delegate') NOT NULL,
			preset enum('read','write','admin') NOT NULL, permissions_mode enum('inherit','merge','replace') NOT NULL DEFAULT 'inherit',
			granted_by bigint unsigned NULL, PRIMARY KEY (account_id,user_id), KEY user_accounts (user_id,account_id),
			FOREIGN KEY (account_id) REFERENCES %i(actor_id) ON DELETE CASCADE
		) ENGINE=InnoDB DEFAULT CHARACTER SET ascii COLLATE ascii_bin", $access, $accounts ) ) );
		$write( $wpdb->query( $wpdb->prepare( "CREATE TABLE IF NOT EXISTS %i (
			account_id bigint unsigned NOT NULL, user_id bigint unsigned NOT NULL, permission varchar(191) NOT NULL,
			effect enum('allow','deny') NOT NULL, PRIMARY KEY (account_id,user_id,permission),
			FOREIGN KEY (account_id,user_id) REFERENCES %i(account_id,user_id) ON DELETE CASCADE
		) ENGINE=InnoDB DEFAULT CHARACTER SET ascii COLLATE ascii_bin", $access_permissions, $access ) ) );
		$write( $wpdb->query( $wpdb->prepare( 'CREATE TABLE IF NOT EXISTS %i (
			wp_role varchar(191) PRIMARY KEY, role_slug varchar(191) NOT NULL,
			FOREIGN KEY (role_slug) REFERENCES %i(slug) ON DELETE CASCADE
		) ENGINE=InnoDB DEFAULT CHARACTER SET ascii COLLATE ascii_bin', $role_map, $roles ) ) );
		foreach ( array( $roles, $role_permissions, $permissions, $role_quotas, $account_quotas, $access, $access_permissions, $role_map, $accounts, $wpdb->options ) as $table ) {
			if ( 'InnoDB' !== $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table ) ) ) {
				throw new \RuntimeException( 'Entitlement migration requires transactional tables.' );
			}
		}
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $accounts ) );
		if ( $wpdb->last_error ) { throw new \RuntimeException( 'Cannot inspect the Account schema.' ); }
		if ( ! in_array( 'role_slug', $columns, true ) ) {
			$write( $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN role_slug varchar(191) CHARACTER SET ascii COLLATE ascii_bin NULL', $accounts ) ) );
		}
		if ( ! in_array( 'permissions_mode', $columns, true ) ) {
			$write( $wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN permissions_mode enum('inherit','merge','replace') NOT NULL DEFAULT 'inherit'", $accounts ) ) );
		}

		$registry = runtime_registry();
		$catalog = $registry->legacy_permission_catalog();
		$providers = $registry->account_providers();
		$base = array();
		foreach ( $catalog as $uri => $items ) {
			// Todo and its Principal directory were opt-in on existing sites.
			if ( in_array( $uri, array( TodoPoc\CAPABILITY, TodoPoc\PRINCIPALS ), true ) ) { continue; }
			foreach ( $items as $permission ) {
				if ( ! str_ends_with( strtolower( $permission ), 'share' ) ) { $base[ $permission ] = true; }
			}
		}
		$write( $wpdb->query( 'START TRANSACTION' ) );
		$transaction = true;
		$write( $wpdb->insert( $roles, array( 'slug' => 'user', 'label' => 'User', 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) ) );
		foreach ( $base as $permission => $_ ) {
			$write( $wpdb->insert( $role_permissions, array( 'role_slug' => 'user', 'permission' => $permission, 'effect' => 'allow' ) ) );
		}
		$role_count = 0;
		foreach ( wp_roles()->roles as $slug => $role ) {
			if ( empty( $role['capabilities']['read'] ) ) { continue; }
			$role_count += $write( $wpdb->insert( $role_map, array( 'wp_role' => $slug, 'role_slug' => 'user' ) ) );
		}
		// Non-personal Accounts do not have a WordPress role to inherit.
		$write( $wpdb->query( $wpdb->prepare(
			'UPDATE %i j JOIN %i a ON a.id=j.actor_id SET j.role_slug=%s WHERE COALESCE(a.actor_author,0)=0 OR a.id=%d',
			$accounts, axismundi_actors_actors_table(), 'user', (int) get_option( 'ax_actors_system_actor_id' )
		) ) );

		$legacy = $wpdb->get_results( $wpdb->prepare( 'SELECT account_id,capability_uri,enabled,limits_json FROM %i ORDER BY account_id,capability_uri', policies_table() ), ARRAY_A );
		if ( $wpdb->last_error ) { throw new \RuntimeException( 'Cannot read legacy capability policy.' ); }
		$by_account = array();
		foreach ( $legacy as $row ) {
			$uri = $row['capability_uri'];
			if ( ! isset( $providers[ $uri ], $catalog[ $uri ] ) ) {
				throw new \RuntimeException( 'A legacy policy has no registered capability provider or operation.' );
			}
			$by_account[ $row['account_id'] ][ $uri ] = $row;
		}
		$actors = $wpdb->get_col( $wpdb->prepare( 'SELECT actor_id FROM %i ORDER BY actor_id', $accounts ) );
		if ( $wpdb->last_error ) { throw new \RuntimeException( 'Cannot read legacy Accounts.' ); }
		$overrides = $quotas = 0;
		foreach ( $actors as $actor_id ) {
			$allowed = array_fill_keys( $catalog[ CORE ], true );
			$limits = array();
			foreach ( $providers as $uri => $provider ) {
				$row = $by_account[ $actor_id ][ $uri ] ?? null;
				if ( $provider['requires_policy'] && 1 !== (int) ( $row['enabled'] ?? 0 ) ) { continue; }
				foreach ( $catalog[ $uri ] as $permission ) {
					if ( 'fileNodeShare' !== $permission ) { $allowed[ $permission ] = true; }
				}
				if ( ! $provider['requires_policy'] ) { continue; }
				$decoded = json_decode( $row['limits_json'], false, 32, JSON_THROW_ON_ERROR );
				if ( ! $decoded instanceof \stdClass ) { throw new \RuntimeException( 'Invalid legacy quota object.' ); }
				foreach ( $decoded as $key => $value ) {
					if ( ! is_int( $value ) || $value < 0 || ( isset( $limits[ $key ] ) && $limits[ $key ] !== $value ) ) {
						throw new \RuntimeException( 'A legacy quota cannot be mapped without changing its meaning.' );
					}
					$limits[ $key ] = $value;
				}
			}
			$delta = array_fill_keys( array_keys( array_diff_key( $base, $allowed ) ), 'deny' )
				+ array_fill_keys( array_keys( array_diff_key( $allowed, $base ) ), 'allow' );
			foreach ( $delta as $permission => $effect ) {
				$overrides += $write( $wpdb->insert( $permissions, array( 'account_id' => $actor_id, 'permission' => $permission, 'effect' => $effect ) ) );
			}
			if ( $delta ) {
				$write( $wpdb->update( $accounts, array( 'permissions_mode' => 'merge' ), array( 'actor_id' => $actor_id ) ) );
			}
			foreach ( $limits as $key => $value ) {
				$quotas += $write( $wpdb->insert( $account_quotas, array( 'account_id' => $actor_id, 'quota_key' => $key, 'value' => $value ) ) );
			}
		}
		$delegates = $write( $wpdb->query( $wpdb->prepare(
			"INSERT INTO %i (account_id,user_id,relation,preset) SELECT account_id,user_id,'delegate',rights FROM %i",
			$access, delegates_table()
		) ) );
		$write( $wpdb->insert( $wpdb->options, array( 'option_name' => $version_key, 'option_value' => '1', 'autoload' => 'no' ) ) );
		$write( $wpdb->query( 'COMMIT' ) );
		$transaction = false;
		wp_cache_delete( $version_key, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return array( 'accounts' => count( $actors ), 'roles_mapped' => $role_count, 'overrides' => $overrides, 'quotas' => $quotas, 'delegates' => $delegates );
	} finally {
		if ( $transaction ) { $wpdb->query( 'ROLLBACK' ); }
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}
