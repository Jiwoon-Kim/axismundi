<?php
/** Write methods for draft-ietf-jmap-filenode-22 sections 3.4 and 3.5. */
namespace Axismundi\Jmap\FileNode;
defined( 'ABSPATH' ) || exit;

use Axismundi\Jmap\{Blobs, Context, MethodError};
use function Axismundi\Jmap\{account_access, account_actor, valid_id};

function item_error( string $type, array $extra = array() ) : array {
	return array( 'type' => $type ) + $extra;
}

function mutation( string $account, ?string $expected, callable $work, ?string $source = null ) : array {
	$owner = account_actor( $account );
	if ( null === $owner ) { throw new MethodError( 'accountNotFound' ); }
	$result = Blobs\with_account_quota_lock(
		$owner->get_identity_id(),
		static fn() => mutation_locked( $account, $expected, $work, $source )
	);
	if ( is_wp_error( $result ) ) { throw new MethodError( 'serverFail' ); }
	return $result;
}

function mutation_locked( string $account, ?string $expected, callable $work, ?string $source ) : array {
	global $wpdb;
	$locks = array();
	checked( $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' ) );
	checked( $wpdb->query( 'START TRANSACTION' ) );
	try {
		$accounts = array_unique( array( $account, $source ?? $account ) );
		sort( $accounts, SORT_STRING );
		// Serialize both trees for a cross-Account copy, always in the same order.
		foreach ( $accounts as $key ) {
			checked( $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (account_id,modseq) VALUES (%s,0)', table( 'state' ), $key ) ) );
			checked( $wpdb->get_var( $wpdb->prepare( 'SELECT modseq FROM %i WHERE account_id=%s FOR UPDATE', table( 'state' ), $key ) ) );
		}
		$old = 's' . clock( $account );
		if ( null !== $expected && $expected !== $old ) { throw new MethodError( 'stateMismatch' ); }
		$hold = static function ( string $id ) use ( &$locks ) : void {
			if ( ! isset( $locks[$id] ) ) {
				if ( ! Blobs\lock( $id ) ) { throw new \RuntimeException( 'Blob is busy.' ); }
				$locks[$id] = true;
			}
		};
		$result = $work( $hold );
		$new = 's' . clock( $account );
		checked( $wpdb->query( 'COMMIT' ) );
		return array( $old, $new, $result );
	} finally {
		$wpdb->query( 'ROLLBACK' );
		foreach ( array_keys( $locks ) as $id ) { Blobs\unlock( $id ); }
	}
}

function options( object $args ) : array {
	$exists = $args->onExists ?? null;
	$recursive = $args->onDestroyRemoveChildren ?? false;
	$insensitive = $args->compareCaseInsensitively ?? false;
	if ( ! in_array( $exists, array( null, 'rename', 'replace' ), true ) || ! is_bool( $recursive ) || ! is_bool( $insensitive ) ) {
		throw new MethodError( 'invalidArguments' );
	}
	return array( $exists, $recursive, $insensitive );
}

function binding( string $account, string $blob, string $id, bool $add, callable $hold, ?string $source = null ) : void {
	$hold( $blob );
	$result = $add && null !== $source && $source !== $account
		? Blobs\copy_binding( $source, $account, $blob, 'FileNode', $id )
		: Blobs\reference( $account, $blob, 'FileNode', $id, $add );
	if ( true !== $result ) { throw new \RuntimeException( 'FileNode Blob binding failed.' ); }
}

function branch( array $tree, string $id ) : array {
	$rows = array();
	$queue = array( $id => 0 );
	$children = array();
	foreach ( $tree as $row ) { $children[$row['parent_id']][] = $row['id']; }
	while ( $queue ) {
		$key = array_key_first( $queue );
		$rows[$key] = $queue[$key];
		unset( $queue[$key] );
		foreach ( $children[$key] ?? array() as $child ) {
			if ( isset( $rows[$child] ) ) { throw new \RuntimeException( 'Invalid FileNode tree.' ); }
			$queue[$child] = $rows[$key] + 1;
		}
	}
	return $rows;
}

function remove_branch( string $account, array $tree, string $id, bool $recursive, callable $hold, array &$destroyed ) : ?array {
	if ( ! isset( $tree[$id] ) ) { return item_error( 'notFound' ); }
	$rows = branch( $tree, $id );
	if ( $error = removal_error( $tree, $rows, $recursive ) ) { return $error; }
	foreach ( array_reverse( array_keys( $rows ) ) as $key ) {
		$key = (string) $key;
		write_node_locked( $account, $key, null );
		if ( $tree[$key]['blob_id'] ) { binding( $account, $tree[$key]['blob_id'], $key, false, $hold ); }
		$destroyed[] = $key;
	}
	return null;
}

function removal_error( array $tree, array $rows, bool $recursive ) : ?array {
	foreach ( $rows as $key => $_ ) {
		if ( null !== $tree[$key]['role'] ) { return item_error( 'forbidden' ); }
	}
	return count( $rows ) > 1 && ! $recursive ? item_error( 'nodeHasChildren' ) : null;
}

/**
 * A Directory's new access list from a create or update: the whole `shareWith`, or `shareWith/{principalId}`
 * patches over the current one. Returns the list, or an item error. Policy (section 3.1.2 lets a server
 * refuse any shareWith change with "forbidden"): this server grants mayRead only, and only to the Principal
 * of a personal Account, until writable shares and group membership are defined.
 */
function requested_shares( string $account, array $current, array $input ) : array {
	$owner = \Axismundi\Jmap\Principals\for_account( $account );
	$list = array_key_exists( 'shareWith', $input ) ? array() : $current;
	$entries = array();
	if ( array_key_exists( 'shareWith', $input ) ) {
		if ( null !== $input['shareWith'] && ! is_object( $input['shareWith'] ) && ! is_array( $input['shareWith'] ) ) { return item_error( 'invalidProperties', array( 'properties' => array( 'shareWith' ) ) ); }
		foreach ( (array) ( $input['shareWith'] ?? array() ) as $principal => $rights ) { $entries[ (string) $principal ] = array( 'shareWith', $rights ); }
	}
	foreach ( $input as $key => $rights ) {
		if ( str_starts_with( (string) $key, 'shareWith/' ) ) { $entries[ substr( (string) $key, 10 ) ] = array( (string) $key, $rights ); }
	}
	foreach ( $entries as $principal => [ $property, $rights ] ) {
		if ( '' === $principal || str_contains( $principal, '/' ) || ! \Axismundi\Jmap\valid_id( $principal ) ) { return item_error( 'invalidProperties', array( 'properties' => array( $property ) ) ); }
		if ( null === $rights ) { unset( $list[$principal] ); continue; }
		if ( ! is_object( $rights ) && ! is_array( $rights ) ) { return item_error( 'invalidProperties', array( 'properties' => array( $property ) ) ); }
		$normal = View::all( false );
		foreach ( (array) $rights as $name => $value ) {
			if ( ! in_array( $name, RIGHTS, true ) || ! is_bool( $value ) ) { return item_error( 'invalidProperties', array( 'properties' => array( $property ) ) ); }
			$normal[$name] = $value;
		}
		// The Principal that owns the Account MUST NOT be in the set.
		if ( $principal === $owner ) { return item_error( 'invalidProperties', array( 'properties' => array( $property ), 'description' => 'The Account owner cannot be in shareWith.' ) ); }
		if ( ! in_array( true, $normal, true ) ) { unset( $list[$principal] ); continue; }
		if ( null === shareable_principal( $principal ) ) { return item_error( 'forbidden', array( 'description' => 'Shares go to the Principal of a personal Account.' ) ); }
		if ( array_diff_key( array_filter( $normal ), array( 'mayRead' => true ) ) ) { return item_error( 'forbidden', array( 'description' => 'This server shares read access only.' ) ); }
		$list[$principal] = $normal;
	}
	ksort( $list, SORT_STRING );
	return array( 'shares' => $list );
}

function save_item( string $account, string $id, array $input, Context $context, array $options, callable $hold, array &$destroyed, ?string $source = null, array $times = array(), array $protected = array() ) : array {
	$tree = nodes( $account );
	$old = $tree[$id] ?? null;
	$type = $input['@type'] ?? $old['node_type'] ?? null;
	$allowed = array_merge( array( '@type', 'name', 'parentId' ), match ( $type ) {
		'File' => array( 'blobId', 'mediaType', 'executable' ),
		'SymLink' => array( 'target' ),
		'Directory' => array( 'shareWith' ),
		default => array(),
	} );
	$share_with = null;
	$sharing = array_filter( array_keys( $input ), static fn( $key ) : bool => 'shareWith' === $key || str_starts_with( (string) $key, 'shareWith/' ) );
	$bad = array_diff( array_keys( $input ), $allowed, 'Directory' === $type ? $sharing : array() );
	if ( $sharing && 'Directory' === $type ) {
		$requested = requested_shares( $account, $old ? ( shares_of( $account )[$id] ?? array() ) : array(), $input );
		if ( isset( $requested['type'] ) ) { return $requested; }
		$share_with = $requested['shares'];
	}
	$input = array_diff_key( $input, array_flip( $sharing ) );
	if ( ! in_array( $type, TYPES, true ) || ( array_key_exists( '@type', $input ) && $input['@type'] !== $type )
		|| ( $old && $type !== $old['node_type'] ) ) { $bad[] = '@type'; }
	$name = $input['name'] ?? ( array_key_exists( 'name', $input ) ? null : ( $old['name'] ?? null ) );
	if ( ! is_string( $name ) || '' === $name || strlen( $name ) > MAX_NAME || in_array( $name, array( '.', '..' ), true )
		|| preg_match( '~[/\x00]~', $name ) || ! \Normalizer::isNormalized( $name, \Normalizer::FORM_C ) ) { $bad[] = 'name'; }
	$parent = $old['parent_id'] ?? '';
	if ( array_key_exists( 'parentId', $input ) ) {
		$parent = null === $input['parentId'] ? '' : ( is_string( $input['parentId'] ) ? $context->resolve_id( $input['parentId'] ) : null );
	}
	$descendants = branch( $tree, $id );
	if ( null === $parent || ( '' !== $parent && ( 'Directory' !== ( $tree[$parent]['node_type'] ?? null )
		|| isset( $descendants[$parent] ) || count( ancestors( $tree[$parent], $tree ) ) + 1 + max( $descendants ) > MAX_DEPTH ) ) ) { $bad[] = 'parentId'; }
	if ( isset( $input['mediaType'] ) && ( ! is_string( $input['mediaType'] ) || strlen( $input['mediaType'] ) > 255
		|| ! preg_match( '~\A[\w!#$&^.+-]+/[\w!#$&^.+-]+\z~D', $input['mediaType'] ) ) ) { $bad[] = 'mediaType'; }
	if ( isset( $input['executable'] ) && ! is_bool( $input['executable'] ) ) { $bad[] = 'executable'; }
	if ( 'SymLink' === $type && ( ! $old || array_key_exists( 'target', $input ) ) ) {
		$target = $input['target'] ?? null;
		if ( ! is_array( $target ) || ! $target || array_filter( $target, static fn( $part ) => ! is_string( $part ) || str_contains( $part, '/' ) || str_contains( $part, "\0" ) ) ) {
			$bad[] = 'target';
		} else { $input['target'] = wp_json_encode( $target ); }
	}
	if ( $bad ) { return item_error( 'invalidProperties', array( 'properties' => array_values( array_unique( $bad ) ) ) ); }
	if ( isset( $old['role'] ) && ( $name !== $old['name'] || $parent !== $old['parent_id'] ) ) { return item_error( 'forbidden' ); }

	$blob = $old['blob_id'] ?? null;
	if ( 'File' === $type && ( ! $old || array_key_exists( 'blobId', $input ) ) ) {
		$requested = $input['blobId'] ?? null;
		if ( ! is_string( $requested ) ) { return item_error( 'invalidProperties', array( 'properties' => array( 'blobId' ) ) ); }
		$blob = $context->resolve_id( $requested );
		if ( $blob && Blobs\valid_blob_id( $blob ) ) { $hold( $blob ); }
		$entry = $blob ? Blobs\row( $source ?? $account, $blob ) : null;
		if ( ! is_array( $entry ) ) { return item_error( 'blobNotFound', array( 'notFound' => array( $blob ?? $requested ) ) ); }
		$input['blobId'] = $blob;
		$input['size'] = (int) $entry['size'];
	}

	list( $exists, $recursive, $insensitive ) = $options;
	$collides = static function ( string $name ) use ( $tree, $id, $parent, $insensitive ) : array {
		$matches = array();
		foreach ( $tree as $row ) {
			if ( $row['id'] !== $id && $row['parent_id'] === $parent && ( $insensitive
				? mb_convert_case( $row['name'], MB_CASE_FOLD, 'UTF-8' ) === mb_convert_case( $name, MB_CASE_FOLD, 'UTF-8' )
				: $row['name'] === $name ) ) { $matches[] = $row['id']; }
		}
		return $matches;
	};
	$replacement = null;
	if ( $matches = $collides( $name ) ) {
		$collision = $matches[0];
		if ( 'rename' === $exists ) {
			$dot = strrpos( $name, '.' );
			$ext = $dot ? substr( $name, $dot ) : '';
			$stem = $dot ? substr( $name, 0, $dot ) : $name;
			for ( $i = 2; ; ++$i ) {
				$suffix = " ($i)";
				$tail = $suffix . mb_strcut( $ext, 0, MAX_NAME - strlen( $suffix ), 'UTF-8' );
				$name = mb_strcut( $stem, 0, MAX_NAME - strlen( $tail ), 'UTF-8' ) . $tail;
				if ( ! $collides( $name ) ) { break; }
			}
		} elseif ( 'replace' === $exists ) {
			if ( count( $matches ) > 1 ) { return item_error( 'alreadyExists', array( 'existingId' => $collision ) ); }
			if ( isset( $protected[$collision] ) || isset( $descendants[$collision] ) ) { return item_error( 'invalidProperties', array( 'properties' => array( 'name' ) ) ); }
			if ( isset( $options[3][$collision] ) ) { return item_error( 'alreadyExists', array( 'existingId' => $collision ) ); }
			if ( $error = removal_error( $tree, branch( $tree, $collision ), $recursive ) ) { return $error; }
			// Replacing destroys the existing node, which dispatch cannot see in the request: check it here.
			$owner = account_actor( $account );
			if ( ! $owner || ! ceiling_allows( $owner, 'jmapFileNodeDestroy' ) ) { return item_error( 'forbidden' ); }
			$replacement = $collision;
		} else { return item_error( 'alreadyExists', array( 'existingId' => $collision ) ); }
	}
	$input['@type'] = $type;
	$input['name'] = $name;
	$input['parentId'] = $parent;
	if ( 'File' === $type ) {
		if ( ! $old || array_key_exists( 'mediaType', $input ) ) { $input['mediaType'] ??= 'application/octet-stream'; }
		if ( array_key_exists( 'executable', $input ) ) { $input['executable'] ??= false; }
	}
	if ( $blob && $blob !== ( $old['blob_id'] ?? null ) ) { binding( $account, $blob, $id, true, $hold, $source ); }
	if ( null !== $replacement ) { remove_branch( $account, $tree, $replacement, $recursive, $hold, $destroyed ); }
	write_node_locked( $account, $id, $input + $times, $share_with );
	if ( ! empty( $old['blob_id'] ) && $blob !== $old['blob_id'] ) { binding( $account, $old['blob_id'], $id, false, $hold ); }
	$after = nodes( $account );
	$fields = $old ? array( 'name', 'modified', 'changed', 'size' ) : array( 'name', 'created', 'modified', 'changed', 'size', 'mediaType', 'executable' );
	return (array) wire_node( $after[$id], View::owner( $after, shares_of( $account ) ), $fields );
}

function writable( string $account, Context $context ) : void {
	$actor = account_actor( $account );
	if ( ! $actor || 'write' !== account_access( $actor, $context->user_id ) ) { throw new MethodError( 'forbidden' ); }
}

function state_arg( object $args, string $name ) : ?string {
	$value = $args->{$name} ?? null;
	if ( null !== $value && ! is_string( $value ) ) { throw new MethodError( 'invalidArguments' ); }
	return $value;
}

function new_node_id() : string {
	return 'n' . str_replace( '-', '', wp_generate_uuid4() );
}

function set_nodes( object $args, Context $context ) : object {
	$account = $args->accountId;
	writable( $account, $context );
	$options = options( $args );
	$create = $args->create ?? new \stdClass();
	$update = $args->update ?? new \stdClass();
	$destroy = $args->destroy ?? array();
	if ( ! is_object( $create ) || ! is_object( $update ) || ! is_array( $destroy ) || array_filter( $destroy, static fn( $id ) => ! is_string( $id ) ) ) {
		throw new MethodError( 'invalidArguments' );
	}
	foreach ( $create as $key => $_ ) {
		if ( ! valid_id( (string) $key ) ) { throw new MethodError( 'invalidArguments' ); }
	}
	$local = new Context( $context->user_id, $context->created_ids(), null, $context->using );
	foreach ( $update as $key => $patch ) {
		if ( is_object( $patch ) && ( property_exists( $patch, 'name' ) || property_exists( $patch, 'parentId' ) ) ) {
			$options[3][$local->resolve_id( (string) $key ) ?? $key] = true;
		}
	}
	list( $old, $new, $result ) = mutation( $account, state_arg( $args, 'ifInState' ), static function ( callable $hold ) use ( $account, $create, $update, $destroy, $local, $options ) {
		$out = array_fill_keys( array( 'created', 'updated', 'destroyed', 'notCreated', 'notUpdated', 'notDestroyed' ), array() );
		$pending = (array) $create;
		while ( $pending ) {
			$progress = false;
			foreach ( $pending as $key => $data ) {
				$id = new_node_id();
				$parent = $data->parentId ?? null;
				if ( is_string( $parent ) && str_starts_with( $parent, '#' ) && isset( $pending[substr( $parent, 1 )] ) ) { continue; }
				$entry = is_object( $data ) ? save_item( $account, $id, (array) $data, $local, $options, $hold, $out['destroyed'] ) : item_error( 'invalidProperties' );
				if ( ! isset( $entry['type'] ) ) { $local->record_created_id( (string) $key, $id ); }
				$out[isset( $entry['type'] ) ? 'notCreated' : 'created'][$key] = $entry;
				unset( $pending[$key] );
				$progress = true;
			}
			if ( ! $progress ) {
				foreach ( $pending as $key => $_ ) { $out['notCreated'][$key] = item_error( 'invalidProperties', array( 'properties' => array( 'parentId' ) ) ); }
				break;
			}
		}
		foreach ( $update as $key => $data ) {
			$id = $local->resolve_id( (string) $key );
			$entry = $id && isset( nodes( $account )[$id] )
				? ( is_object( $data ) ? save_item( $account, $id, (array) $data, $local, $options, $hold, $out['destroyed'] ) : item_error( 'invalidProperties' ) )
				: item_error( 'notFound' );
			$out[isset( $entry['type'] ) ? 'notUpdated' : 'updated'][$key] = $entry;
		}
		foreach ( $destroy as $key ) {
			$id = $local->resolve_id( $key );
			if ( $id && in_array( $id, $out['destroyed'], true ) ) { continue; }
			$error = $id ? remove_branch( $account, nodes( $account ), $id, $options[1], $hold, $out['destroyed'] ) : item_error( 'notFound' );
			if ( $error ) { $out['notDestroyed'][$key] = $error; }
		}
		return $out;
	} );
	foreach ( $result['created'] as $key => $entry ) { $context->record_created_id( (string) $key, $entry['id'] ); }
	return format_write_result( array( 'accountId' => $account, 'oldState' => $old, 'newState' => $new ), $result );
}

function format_write_result( array $base, array $result ) : object {
	foreach ( $result as $key => $entries ) { $base[$key] = ! $entries ? null : ( 'destroyed' === $key ? $entries : (object) $entries ); }
	return (object) $base;
}

function copy_nodes( object $args, Context $context ) : object {
	global $wpdb;
	$account = $args->accountId;
	$source = $args->fromAccountId ?? null;
	if ( ! valid_id( $source ) || ! is_object( $args->create ?? null ) || ! is_bool( $args->onSuccessDestroyOriginal ?? false ) ) {
		throw new MethodError( 'invalidArguments' );
	}
	$source_actor = account_actor( $source );
	if ( ! $source_actor || ! account_access( $source_actor, $context->user_id ) ) { throw new MethodError( 'fromAccountNotFound' ); }
	writable( $account, $context );
	$options = options( $args );
	$source_state = state_arg( $args, 'ifFromInState' );
	$destroy_state = state_arg( $args, 'destroyFromIfInState' );
	foreach ( $args->create as $key => $_ ) {
		if ( ! valid_id( (string) $key ) ) { throw new MethodError( 'invalidArguments' ); }
	}
	$local = new Context( $context->user_id, $context->created_ids(), null, $context->using );
	list( , , $result ) = mutation( $account, state_arg( $args, 'ifInState' ), static function ( callable $hold ) use ( $wpdb, $account, $source, $source_state, $args, $local, $options ) {
		if ( null !== $source_state && $source_state !== 's' . clock( $source ) ) { throw new MethodError( 'stateMismatch' ); }
		$originals = nodes( $source );
		$out = array( 'created' => array(), 'notCreated' => array(), 'destroyed' => array() );
		$remove = array();
		foreach ( $args->create as $key => $patch ) {
			$id = is_object( $patch ) && is_string( $patch->id ?? null ) ? $local->resolve_id( $patch->id ) : null;
			if ( ! $id || ! isset( $originals[$id] ) ) { $out['notCreated'][$key] = item_error( 'notFound' ); continue; }
			if ( property_exists( $patch, '@type' ) && $patch->{'@type'} !== $originals[$id]['node_type'] ) {
				$out['notCreated'][$key] = item_error( 'invalidProperties', array( 'properties' => array( '@type' ) ) );
				continue;
			}
			$branch = branch( $originals, $id );
			$parent = $patch->parentId ?? null;
			$parent_id = is_string( $parent ) ? $local->resolve_id( $parent ) : null;
			if ( $account === $source && isset( $branch[$parent_id] ) ) {
				$out['notCreated'][$key] = item_error( 'invalidProperties', array( 'properties' => array( 'parentId' ) ) );
				continue;
			}
			$protected = $account === $source ? array( $id => true ) + ancestors( $originals[$id], $originals ) : array();
			checked( $wpdb->query( 'SAVEPOINT filenode_copy_item' ) );
			$destroyed = $map = array();
			foreach ( $branch as $original => $_ ) {
				$row = $originals[$original];
				$data = array( '@type' => $row['node_type'], 'name' => $row['name'], 'parentId' => $map[$row['parent_id']] ?? null );
				if ( 'File' === $row['node_type'] ) { $data += array( 'blobId' => $row['blob_id'], 'mediaType' => $row['media_type'], 'executable' => (bool) $row['executable'] ); }
				if ( 'SymLink' === $row['node_type'] ) { $data['target'] = json_decode( $row['target'], true ); }
				if ( (string) $original === $id ) { $data = array_diff_key( (array) $patch, array( 'id' => true ) ) + $data; }
				$new_id = new_node_id();
				$entry = save_item( $account, $new_id, $data, $local, $options, $hold, $destroyed, $source,
					array_intersect_key( $row, array_flip( array( 'created', 'modified', 'accessed' ) ) ), $protected );
				if ( isset( $entry['type'] ) ) { break; }
				$map[$original] = $new_id;
				if ( (string) $original === $id ) { $root = $entry; }
			}
			if ( isset( $entry['type'] ) ) {
				checked( $wpdb->query( 'ROLLBACK TO SAVEPOINT filenode_copy_item' ) );
				$out['notCreated'][$key] = $entry;
			} else {
				$out['created'][$key] = $root;
				$out['destroyed'] = array_merge( $out['destroyed'], $destroyed );
				$remove[] = $id;
				$local->record_created_id( (string) $key, $root['id'] );
			}
			checked( $wpdb->query( 'RELEASE SAVEPOINT filenode_copy_item' ) );
		}
		return array( $out, $remove );
	}, $source );
	list( $out, $remove ) = $result;
	foreach ( $out['created'] as $key => $entry ) { $context->record_created_id( (string) $key, $entry['id'] ); }
	if ( $remove && ( $args->onSuccessDestroyOriginal ?? false ) ) {
		$context->schedule_copy_destroy( 'FileNode', (object) array( 'accountId' => $source, 'destroy' => array_values( array_unique( $remove ) ),
			'ifInState' => $destroy_state, 'onDestroyRemoveChildren' => true ) );
	}
	return format_write_result( array( 'accountId' => $account, 'fromAccountId' => $source ), $out );
}

function lookup_nodes( string $account, string $blob, int $user ) : array {
	global $wpdb;
	if ( ! account_actor( $account ) ) { return array(); }
	$view = View::of( $account, $user );
	if ( 'none' === $view->mode ) { return array(); }
	$ids = checked( $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE account_id=%s AND blob_id=%s ORDER BY id', table( 'nodes' ), $account, $blob ) ) );
	return array_values( array_filter( $ids, static fn( $id ) : bool => $view->may_read( (string) $id ) ) );
}

function readable_reference( bool $allowed, array $ref, string $account, int $user ) : bool {
	if ( $allowed || 'FileNode' !== $ref['owner_kind'] || ! preview_ready() ) { return $allowed; }
	if ( ! is_string( $ref['blob_id'] ?? null ) || ! account_actor( $account ) ) { return false; }
	// The node must still hold the requested content, judged with the rights of the same moment: otherwise a
	// share made after a content change could open the bytes the node held before it.
	[ $tree, $shares ] = tree_and_shares( $account );
	$id = (string) $ref['owner_ref'];
	if ( ! isset( $tree[$id] ) || $ref['blob_id'] !== $tree[$id]['blob_id'] ) { return false; }
	// A share recipient reads a File's bytes through mayRead on it (its parent's rights).
	return View::of( $account, $user, $tree, $shares )->may_read( $id );
}
