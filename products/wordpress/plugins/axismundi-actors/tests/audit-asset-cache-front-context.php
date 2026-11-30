<?php
/**
 * Runs the asset cache audit outside WP-CLI, the way cron and front-end requests load
 * WordPress: wp-load.php only, with Actors as the sole active plugin.
 *
 * WP-CLI preloads wp-admin/includes/file.php, and so does Create Block Theme in wp-env,
 * which hid a fatal "Call to undefined function wp_tempnam()" that production hit on
 * 2026-11-05. This runner refuses to report a pass unless that context is reproduced.
 *
 * Usage, from the WordPress root inside the container (not through `wp eval-file`):
 *   php wp-content/plugins/axismundi-actors/tests/audit-asset-cache-front-context.php
 *
 * @package AxismundiActors
 */

if ( defined( 'ABSPATH' ) ) {
	fwrite( STDERR, "Run this file with plain php, not wp eval-file: WP-CLI preloads the admin includes.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	exit( 1 );
}

// Pre-populated hooks are converted by WP_Hook::build_preinitialized_hooks() during load.
$GLOBALS['wp_filter']['option_active_plugins'][10][] = array(
	'function'      => static fn() => array( 'axismundi-actors/axismundi-actors.php' ),
	'accepted_args' => 1,
);

require dirname( __DIR__, 4 ) . '/wp-load.php';

// Known-positive check: the context this runner exists for must hold, or it proves nothing.
if ( function_exists( 'wp_tempnam' ) ) {
	echo "[FAIL] front context reproduced: wp-admin/includes/file.php was already loaded\n";
	exit( 1 );
}
echo "[PASS] front context reproduced: wp-admin/includes/file.php is not loaded\n";

require __DIR__ . '/audit-asset-cache.php';
