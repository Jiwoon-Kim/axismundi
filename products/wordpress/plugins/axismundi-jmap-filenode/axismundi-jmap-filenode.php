<?php
/**
 * Plugin Name: Axismundi JMAP FileNode
 * Description: JMAP FileNode (draft-ietf-jmap-filenode-22) for Axismundi JMAP: folders and files over the JMAP blob store.
 * Version: 0.1.0
 * Requires at least: 6.7
 * Requires PHP: 8.1
 * Requires Plugins: axismundi-jmap
 * Author: Ji-woon Kim
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: axismundi-jmap-filenode
 */
namespace Axismundi\Jmap\FileNode;
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/store.php';
require_once __DIR__ . '/includes/access.php';
require_once __DIR__ . '/includes/methods.php';
require_once __DIR__ . '/includes/writes.php';

// Activating the plugin is the opt-in: there is no environment gate and no separate switch.
// The capability URI is the IETF draft's (draft-ietf-jmap-filenode); the readme names the revision.
function dependencies_ready() : bool {
	return class_exists( '\Normalizer' ) && class_exists( '\Axismundi\Jmap\Registry' )
		&& defined( '\Axismundi\Jmap\Blobs\SCHEMA_VERSION' )
		&& \Axismundi\Jmap\Blobs\SCHEMA_VERSION === get_option( 'ax_jmap_blob_version' )
		&& function_exists( '\Axismundi\Jmap\account_access' ) && \Axismundi\Jmap\access_ready()
		&& function_exists( '\Axismundi\Jmap\Principals\register_service' );
}

function preview_ready() : bool {
	return dependencies_ready() && SCHEMA === get_option( 'ax_jmap_filenode_schema' );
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
		// Someone with no direct access sees the Account when an access list in it grants them anything.
		if ( null === $rights && ! View::of( \Axismundi\Jmap\account_id_from_uuid( $actor->get_uuid() ), $user )->granted ) { return null; }
		return new \Axismundi\Jmap\AccountCapability( (object) array(
			'maxFileNodeDepth' => MAX_DEPTH, 'maxSizeFileNodeName' => MAX_NAME,
			'forbiddenNameChars' => null, 'supportedNodeTypes' => TYPES, 'fileNodeQuerySortOptions' => SORTS,
			'mayCreateTopLevelFileNode' => 'write' === $rights && ceiling_allows( $actor, 'jmapFileNodeCreate' ), 'caseInsensitiveNames' => false,
			'webTrashUrl' => null, 'webUrlTemplate' => null, 'webWriteUrlTemplate' => null,
		), 'write' === $rights );
	}, 'filenode', null, __NAMESPACE__ . '\\shared_accounts' );
	// Access lists name Principals (RFC 9670): the directory lists whom to share with. The draft defines no
	// FileNode properties on a Principal, so its entry under this capability is empty.
	\Axismundi\Jmap\Principals\register_service( CAPABILITY,
		static fn( string $account, int $user ) : bool => ( ( $actor = \Axismundi\Jmap\account_actor( $account ) ) && null !== \Axismundi\Jmap\account_access( $actor, $user ) )
			|| in_array( $account, shared_accounts( $user ), true ),
		static fn( string $account, int $user, bool $available ) : \stdClass => new \stdClass(),
		static fn( int $user ) : array => array_map( 'strval', array_keys( \Axismundi\Jmap\account_actors( $user ) ) ),
		__NAMESPACE__ . '\\related_principals' );
	// Access lists are keyed by Principal id: until the directory is ready no recipient can be resolved.
	add_filter( 'axismundi_jmap_capability_ready', static fn( bool $ready, string $uri ) : bool => $ready && ( CAPABILITY !== $uri || \Axismundi\Jmap\Principals\ready() ), 10, 2 );
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\\maybe_install', 35 );
add_action( 'axismundi_jmap_register', __NAMESPACE__ . '\\register' );
add_filter( 'axismundi_jmap_blob_reference_readable', __NAMESPACE__ . '\\readable_reference', 10, 4 );
add_filter( 'axismundi_jmap_blob_lookup_types', static function ( array $types ) : array {
	if ( preview_ready() ) { $types['FileNode'] = array( CAPABILITY, __NAMESPACE__ . '\\lookup_nodes' ); }
	return $types;
} );
