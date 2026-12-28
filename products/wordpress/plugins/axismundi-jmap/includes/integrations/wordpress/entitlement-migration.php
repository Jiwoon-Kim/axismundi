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

/**
 * Capabilities on by default for person Accounts only. The Todo example was opt-in for every Account up to
 * 0.1.2; from 0.1.3 person Accounts have it, existing ones included, and every other Account (a Group)
 * keeps the old rule: an enabled policy row. It goes, with its tables, when JMAP Tasks replaces it.
 */
const PERSON_DEFAULT_CAPABILITIES = array( 'urn:com.example:jmap:todo' );

/** Capabilities that need an enabled policy row on an Account whose built-in role is $role. */
function policy_capabilities_for_role( ?string $role, Registry $registry ) : array {
	$policy = $registry->policy_capabilities();
	return 'person' === $role ? $policy : array_values( array_unique( array_merge( $policy, PERSON_DEFAULT_CAPABILITIES ) ) );
}

/** The built-in role an Account's Actor type maps to (person, group, ...), or null. */
function account_default_role( int $actor_id ) : ?string {
	$actor = function_exists( 'axismundi_actors_get_by_identity' ) ? axismundi_actors_get_by_identity( $actor_id ) : null;
	return $actor instanceof \Axismundi_Actor ? default_role_for_actor_type( $actor->get_type() ) : null;
}

/** Whether this Account needs an enabled policy row for the capability (the judgement before the role store). */
function requires_policy( string $uri, Registry $registry, int $actor_id ) : bool {
	return in_array( $uri, policy_capabilities_for_role( account_default_role( $actor_id ), $registry ), true );
}

/** Permissions the legacy policy allows on one Account: Core, every non-policy capability, enabled policies. */
function legacy_allowed_permissions( int $actor_id, Registry $registry ) : array {
	$catalog = $registry->legacy_permission_catalog();
	$opt_in = array_fill_keys( policy_capabilities_for_role( account_default_role( $actor_id ), $registry ), true );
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
		// "policy" rows are the ones the capability toggle (set_account_policy) owns; it never touches "admin" rows.
		$write( $wpdb->query( $wpdb->prepare( "CREATE TABLE IF NOT EXISTS %i (
			account_id bigint unsigned NOT NULL, permission varchar(191) NOT NULL, effect enum('allow','deny') NOT NULL,
			source enum('admin','policy') NOT NULL DEFAULT 'admin',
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
				// A Group's Todo switched on is the switch's own allow, so it can still turn it off; any other
				// difference is the administrator's to see and remove.
				$source = 'allow' === $effect && in_array( $permission, $switch_permissions ??= switch_permissions( $registry ), true ) ? 'policy' : 'admin';
				$write( $wpdb->insert( $overrides_table, array( 'account_id' => $actor_id, 'permission' => $permission, 'effect' => $effect, 'source' => $source ) ) );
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

/** Permissions carried only by capabilities a policy switch can open on some Account. */
function switch_permissions( Registry $registry ) : array {
	$switchable = policy_capabilities_for_role( null, $registry );
	return array_keys( array_filter( $registry->permission_catalog(), static fn( $entry ) => ! array_diff( $entry['capabilities'], $switchable ) ) );
}

/** Permissions the built-in roles have already been offered once (see seed_new_permissions()). */
const KNOWN_PERMISSIONS_OPTION = 'ax_jmap_entitlement_known_permissions';

/**
 * A permission seen for the first time (a module installed after the cutover, such as FileNode) is added
 * once to the built-in roles that allow everything, so a site does not need a role editor before the new
 * module works. A permission already known is never put back: an administrator who removed it from a role
 * keeps that choice. Accounts in replace mode do not gain it; that is what replace means.
 */
function seed_new_permissions( Registry $registry ) : void {
	if ( ! entitlement_ready() ) { return; }
	$catalog = array_keys( $registry->permission_catalog() );
	$known = get_option( KNOWN_PERMISSIONS_OPTION );
	if ( ! is_array( $known ) ) {
		// No record (a store migrated before this list existed): take today's catalog as known, add nothing.
		update_option( KNOWN_PERMISSIONS_OPTION, $catalog, false );
		return;
	}
	$new = array_values( array_diff( $catalog, $known ) );
	if ( ! $new ) { return; }
	global $wpdb;
	foreach ( array( 'person', 'group' ) as $slug ) {
		foreach ( array_intersect( $new, builtin_role_permissions( $slug, $registry ) ) as $permission ) {
			if ( false === $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (role_slug,permission,effect) SELECT slug,%s,'allow' FROM %i WHERE slug=%s AND builtin=1", role_permissions_table(), $permission, roles_table(), $slug ) ) ) {
				throw new \RuntimeException( 'Could not seed new permissions.' );
			}
		}
	}
	update_option( KNOWN_PERMISSIONS_OPTION, array_values( array_unique( array_merge( $known, $new ) ) ), false );
}

/**
 * The cutover and the one-time Account setup. Runs on admin requests (activating or upgrading the plugin is
 * one), never on a JMAP or front-end read path: it builds and freezes the registry, and a migration under
 * client traffic would contend for its lock. Until it has run, the legacy judgement applies unchanged.
 * 1. the role store (migrate_entitlement_store(), which keeps every existing Account's judgement);
 * 2. permissions new since then (seed_new_permissions());
 * 3. once the Principal directory and the Todo store are ready, setup_accounts() for every existing
 *    Account, so Accounts created before this version get what a new Account gets (a Principal).
 * Each step is idempotent and logs instead of failing the request. Sites managed only through WP-CLI can
 * run `wp eval 'Axismundi\Jmap\maybe_upgrade_entitlements();'`.
 */
function maybe_upgrade_entitlements() : void {
	if ( ! access_ready() ) { return; }
	try {
		$registry = runtime_registry();
		if ( ! entitlement_ready() ) {
			$result = migrate_entitlement_store();
			wp_cache_delete( 'ax_jmap_entitlement_store_version', 'options' );
			if ( empty( $result['already_migrated'] ) ) { update_option( KNOWN_PERMISSIONS_OPTION, array_keys( $registry->permission_catalog() ), false ); }
		}
		seed_new_permissions( $registry );
	} catch ( \Throwable $error ) {
		error_log( 'JMAP entitlement upgrade deferred: ' . $error->getMessage() );
		return;
	}
	if ( '1' === get_option( 'ax_jmap_account_setup_version' ) || ! Principals\ready() || '2' !== get_option( 'ax_jmap_todo_poc_version' ) ) { return; }
	global $wpdb;
	$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT actor_id FROM %i ORDER BY actor_id', accounts_table() ) );
	if ( $wpdb->last_error ) { return; }
	setup_accounts( array_map( 'intval', $ids ) );
	update_option( 'ax_jmap_account_setup_version', '1', false );
}
add_action( 'admin_init', __NAMESPACE__ . '\\maybe_upgrade_entitlements' );
