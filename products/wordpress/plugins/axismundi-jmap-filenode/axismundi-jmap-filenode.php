<?php
/**
 * Plugin Name: Axismundi JMAP FileNode
 * Description: JMAP FileNode (draft-ietf-jmap-filenode-22) for Axismundi JMAP: folders and files over the JMAP blob store.
 * Version: 0.1.0-dev.1
 * Requires at least: 6.7
 * Requires PHP: 8.1
 * Requires Plugins: axismundi-jmap
 * License: GPL-3.0-or-later
 */
namespace Axismundi\Jmap\FileNode;
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/store.php';
require_once __DIR__ . '/includes/methods.php';
require_once __DIR__ . '/includes/writes.php';

// Activating the plugin is the opt-in: there is no environment gate and no separate switch.
// The capability URI is the IETF draft's (draft-ietf-jmap-filenode); the readme names the revision.
function dependencies_ready() : bool {
	return class_exists( '\Normalizer' ) && class_exists( '\Axismundi\Jmap\Registry' )
		&& defined( '\Axismundi\Jmap\Blobs\SCHEMA_VERSION' )
		&& \Axismundi\Jmap\Blobs\SCHEMA_VERSION === get_option( 'ax_jmap_blob_version' )
		&& function_exists( '\Axismundi\Jmap\account_access' ) && \Axismundi\Jmap\access_ready();
}

function preview_ready() : bool {
	return dependencies_ready() && '2' === get_option( 'ax_jmap_filenode_schema' );
}

function register( \Axismundi\Jmap\Registry $registry ) : void {
	if ( ! preview_ready() ) { return; }
	$registry->register_capability( CAPABILITY );
	$registry->register_type( 'FileNode', CAPABILITY, 'https://www.ietf.org/archive/id/draft-ietf-jmap-filenode-22.html#section-3' );
	foreach ( array( 'get' => 'get_nodes', 'changes' => 'changes', 'query' => 'query', 'queryChanges' => 'query_changes',
		'set' => 'set_nodes', 'copy' => 'copy_nodes' ) as $method => $handler ) {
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
add_filter( 'axismundi_jmap_blob_reference_readable', __NAMESPACE__ . '\\readable_reference', 10, 4 );
add_filter( 'axismundi_jmap_blob_lookup_types', static function ( array $types ) : array {
	if ( preview_ready() ) { $types['FileNode'] = array( CAPABILITY, __NAMESPACE__ . '\\lookup_nodes' ); }
	return $types;
} );
