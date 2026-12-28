<?php
/**
 * Compare the legacy judgement with the Account role store, side by side, without logging anyone's
 * activity. Read-only; run after migrate_entitlement_store() on a local fixture:
 *
 *   wp eval-file tests/audit-entitlement-parity.php
 *
 * Level 1 (ceiling): for every Account and registered permission, the legacy capability policy and
 * entitlement_account_allows() must agree exactly. A role that allows more would widen access once the
 * Session advertises from the role; one that allows less would take access away.
 * Level 2 (users): for every User who reaches an Account, directly or only through an object share,
 * the legacy decision for each permission -- method dispatch through the Session projector,
 * upload/download through the blob HTTP paths -- must equal user_account_allows(), the judgement the
 * live paths will switch to. Both directions fail: an access lost, and an access widened (for example a
 * read-only delegate who could write). The share layer itself is unchanged by the transition, so a
 * share-only decision equals the legacy one by construction; only its ceiling is compared.
 *
 * Once the live paths use the role store, the projector side of level 2 is itself switched, so level 2
 * becomes a consistency check between the projector and user_account_allows(). The independent
 * before/after evidence is then tests/entitlement-session-fingerprints.php run with the store paused
 * (ax_jmap_entitlement_store_version not '1') and installed: the two outputs must be identical.
 */
defined( 'ABSPATH' ) || exit( 1 );
if ( 'local' !== wp_get_environment_type() ) { throw new RuntimeException( 'Run the parity audit only on a local fixture.' ); }

use Axismundi\Jmap\MethodError;
use Axismundi\Jmap\SessionProjector;
use function Axismundi\Jmap\account_actor;
use function Axismundi\Jmap\account_actors;
use function Axismundi\Jmap\account_id_from_uuid;
use function Axismundi\Jmap\accounts_table;
use function Axismundi\Jmap\entitlement_account_allows;
use function Axismundi\Jmap\entitlement_ready;
use function Axismundi\Jmap\legacy_allowed_permissions;
use function Axismundi\Jmap\runtime_registry;
use function Axismundi\Jmap\user_account_allows;
use const Axismundi\Jmap\CORE;

if ( ! entitlement_ready() ) { throw new RuntimeException( 'Run migrate_entitlement_store() first.' ); }
$registry = runtime_registry();
$catalog = $registry->permission_catalog();
global $wpdb;

$ceiling = array( 'checked' => 0, 'role_narrower' => array(), 'role_wider' => array() );
foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT actor_id FROM %i ORDER BY actor_id', accounts_table() ) ) as $actor_id ) {
	$legacy = legacy_allowed_permissions( (int) $actor_id, $registry );
	foreach ( $catalog as $permission => $_ ) {
		++$ceiling['checked'];
		$old = isset( $legacy[ $permission ] );
		$new = entitlement_account_allows( (int) $actor_id, $permission, $registry );
		if ( $old && ! $new ) { $ceiling['role_narrower'][] = "$actor_id:$permission"; }
		if ( $new && ! $old ) { $ceiling['role_wider'][] = "$actor_id:$permission"; }
	}
}

$users = array( 'users' => 0, 'share_only_accounts' => 0, 'decisions' => 0, 'lost' => array(), 'widened' => array() );
$projector = new SessionProjector( $registry );
$previous = get_current_user_id();
try {
	foreach ( get_users( array( 'fields' => 'ID', 'capability' => 'read' ) ) as $user_id ) {
		$user_id = (int) $user_id;
		wp_set_current_user( $user_id );
		$direct = array_keys( account_actors( $user_id ) );
		$visible = array_keys( get_object_vars( $projector->accounts( $user_id )->accounts ) );
		// Reached only through an object share (no Account access of their own).
		$shared = array_fill_keys( array_diff( $visible, $direct ), true );
		$reachable = array_unique( array_merge( $direct, $visible ) );
		if ( ! $reachable ) { continue; }
		++$users['users'];
		$users['share_only_accounts'] += count( $shared );
		foreach ( $reachable as $account_id ) {
			$actor = account_actor( $account_id );
			if ( ! $actor ) { continue; }
			$dispatch = static function ( array $entry ) use ( $projector, $account_id, $user_id ) : bool {
				foreach ( $entry['capabilities'] as $uri ) {
					try { $projector->authorize( $account_id, $user_id, $uri, $entry['writes'] ); return true; }
					catch ( MethodError $error ) { continue; }
				}
				return false;
			};
			// Download through a share reads referenced content via the backend's ACL (Blobs\row()).
			$share_grant = static function ( string $permission, array $entry ) use ( $shared, $account_id, $dispatch ) : bool {
				if ( ! isset( $shared[ $account_id ] ) ) { return false; }
				return 'jmapBlobDownload' === $permission ? true : ( ! in_array( CORE, $entry['capabilities'], true ) && $dispatch( $entry ) );
			};
			foreach ( $catalog as $permission => $entry ) {
				if ( in_array( CORE, $entry['capabilities'], true ) ) {
					// Upload and download are HTTP routes outside method dispatch.
					$legacy = ! is_wp_error( \Axismundi\Jmap\Blobs\actor( $account_id, $entry['writes'], $user_id ) )
						|| ( 'jmapBlobDownload' === $permission && isset( $shared[ $account_id ] ) );
				} else {
					$legacy = $dispatch( $entry );
				}
				$new = user_account_allows( $user_id, $actor, $permission, $registry, $share_grant );
				++$users['decisions'];
				if ( $legacy && ! $new ) { $users['lost'][] = "$user_id:$account_id:$permission"; }
				if ( $new && ! $legacy ) { $users['widened'][] = "$user_id:$account_id:$permission"; }
			}
		}
	}
} finally {
	wp_set_current_user( $previous );
}

$report = array( 'ceiling' => $ceiling, 'users' => $users );
echo wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), "\n";
$failed = $ceiling['role_narrower'] || $ceiling['role_wider'] || $users['lost'] || $users['widened'];
echo ( $failed ? 'FAIL' : 'PASS' ) . ": {$ceiling['checked']} ceiling checks, {$users['decisions']} user decisions across {$users['users']} users\n";
if ( $failed ) { exit( 1 ); }
