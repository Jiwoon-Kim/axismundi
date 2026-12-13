<?php
/**
 * Plugin Name: Axismundi JMAP FileNode
 * Description: Opt-in local read preview of JMAP FileNode.
 * Version: 0.1.0-dev
 * Requires at least: 6.7
 * Requires PHP: 8.1
 * Requires Plugins: axismundi-jmap
 * License: GPL-3.0-or-later
 */
namespace Axismundi\Jmap\FileNode;
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/store.php';
require_once __DIR__ . '/includes/methods.php';

function preview_enabled() : bool {
	return preview_allowed( wp_get_environment_type(),
		true === ( defined( 'AXISMUNDI_JMAP_FILENODE_PREVIEW' ) ? AXISMUNDI_JMAP_FILENODE_PREVIEW : '1' === get_option( 'ax_jmap_filenode_preview' ) ) );
}

function preview_allowed( string $environment, bool $opt_in ) : bool {
	return $opt_in && in_array( $environment, array( 'local', 'development' ), true );
}

function dependencies_ready() : bool {
	return preview_enabled() && class_exists( '\Normalizer' ) && class_exists( '\Axismundi\Jmap\Registry' )
		&& defined( '\Axismundi\Jmap\Blobs\SCHEMA_VERSION' )
		&& \Axismundi\Jmap\Blobs\SCHEMA_VERSION === get_option( 'ax_jmap_blob_version' )
		&& function_exists( '\Axismundi\Jmap\account_access' ) && \Axismundi\Jmap\access_ready();
}

function register( \Axismundi\Jmap\Registry $registry ) : void {
	if ( ! dependencies_ready() || '2' !== get_option( 'ax_jmap_filenode_schema' ) ) { return; }
	$registry->register_capability( CAPABILITY );
	$registry->register_type( 'FileNode', CAPABILITY, 'https://www.ietf.org/archive/id/draft-ietf-jmap-filenode-22.html#section-3' );
	foreach ( array( 'get' => 'get_nodes', 'changes' => 'changes', 'query' => 'query', 'queryChanges' => 'query_changes' ) as $method => $handler ) {
		$registry->register_method( 'FileNode/' . $method, CAPABILITY, __NAMESPACE__ . '\\' . $handler, true );
	}
	$registry->register_account_provider( CAPABILITY, new \stdClass(), static function ( $actor, int $user ) {
		$rights = \Axismundi\Jmap\account_access( $actor, $user );
		if ( null === $rights ) { return null; }
		return new \Axismundi\Jmap\AccountCapability( (object) array(
			'maxFileNodeDepth' => MAX_DEPTH, 'maxSizeFileNodeName' => MAX_NAME,
			'forbiddenNameChars' => null, 'supportedNodeTypes' => TYPES, 'fileNodeQuerySortOptions' => SORTS,
			'mayCreateTopLevelFileNode' => 'write' === $rights, 'caseInsensitiveNames' => false,
			'webTrashUrl' => null, 'webUrlTemplate' => null, 'webWriteUrlTemplate' => null,
		), 'write' === $rights );
	}, 'filenode', null, null, false );
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\maybe_install', 35 );
add_action( 'axismundi_jmap_register', __NAMESPACE__ . '\\register' );
