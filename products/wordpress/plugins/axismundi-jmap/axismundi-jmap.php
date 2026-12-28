<?php
/**
 * Plugin Name: Axismundi JMAP
 * Description: JMAP server core for WordPress: RFC 8620 sessions and requests, RFC 9404 private blob storage, and RFC 9670 Principals and sharing.
 * Version: 0.1.3
 * Requires at least: 6.7
 * Requires PHP: 8.1
 * Requires Plugins: axismundi-actors
 * Author: Ji-woon Kim
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: axismundi-jmap
 *
 * @package AxismundiJmap
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/integrations/wordpress/accounts.php';
require_once __DIR__ . '/includes/integrations/wordpress/account-store.php';
require_once __DIR__ . '/includes/integrations/wordpress/account-id-migration.php';
require_once __DIR__ . '/includes/integrations/wordpress/entitlement-migration.php';
require_once __DIR__ . '/includes/integrations/wordpress/entitlement-store.php';
require_once __DIR__ . '/includes/integrations/wordpress/runtime.php';
require_once __DIR__ . '/includes/integrations/wordpress/blob-s3.php';
require_once __DIR__ . '/includes/integrations/wordpress/blob-store.php';
require_once __DIR__ . '/includes/integrations/wordpress/blob-copy.php';
require_once __DIR__ . '/modules/blobext/runtime.php';
add_action( 'axismundi_jmap_register', '\\Axismundi\\Jmap\\BlobExt\\register' );
require_once __DIR__ . '/includes/integrations/wordpress/http.php';
require_once __DIR__ . '/includes/integrations/wordpress/blob-http.php';
require_once __DIR__ . '/includes/integrations/wordpress/blob-admin.php';
require_once __DIR__ . '/includes/integrations/wordpress/account-selection.php';
require_once __DIR__ . '/modules/rfc9670/principals.php';
require_once __DIR__ . '/modules/todo-poc/store.php';
require_once __DIR__ . '/modules/todo-poc/methods.php';
require_once __DIR__ . '/modules/todo-poc/runtime.php';
require_once __DIR__ . '/includes/integrations/wordpress/event-source.php';

register_activation_hook( __FILE__, '\\Axismundi\\Jmap\\install_account_store' );
register_deactivation_hook( __FILE__, static function () : void { wp_clear_scheduled_hook( 'axismundi_jmap_blob_expire' ); } );
