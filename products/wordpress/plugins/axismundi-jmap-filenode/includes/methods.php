<?php
/** Read methods for draft-ietf-jmap-filenode-22 sections 3.2, 3.3, 3.6 and 3.7. */
namespace Axismundi\Jmap\FileNode;
defined( 'ABSPATH' ) || exit;
use Axismundi\Jmap\{Context, MethodError};

const SORTS = array( 'id', 'name', 'tree', 'nodeType', 'size' );

function ancestors( array $row, array $tree ) : array {
	$parents = array();
	for ( $id = $row['parent_id']; '' !== $id; $id = $tree[$id]['parent_id'] ) {
		if ( ! isset( $tree[$id] ) || isset( $parents[$id] ) || count( $parents ) >= MAX_DEPTH ) { throw new \RuntimeException( 'Invalid FileNode tree.' ); }
		$parents[$id] = $tree[$id];
	}
	return $parents;
}

/**
 * The wire form of a node for this user. Without mayRead, a discoverable node keeps only id, @type, name, parentId,
 * myRights, isSubscribed and shareWith; every other property of its type is null (section 6).
 */
function wire_node( array $row, View $view, ?array $properties ) : object {
	$id = (string) $row['id'];
	$read = $view->may_read( $id );
	$data = array( 'id' => $id, '@type' => $row['node_type'], 'name' => $row['name'], 'parentId' => $row['parent_id'] ?: null );
	foreach ( array( 'created', 'modified', 'accessed', 'changed' ) as $key ) { $data[$key] = $read ? $row[$key] : null; }
	switch ( $row['node_type'] ) {
		case 'File':
			$data += $read ? array( 'blobId' => $row['blob_id'], 'size' => (int) $row['size'],
				'mediaType' => $row['media_type'] ?? 'application/octet-stream', 'executable' => (bool) $row['executable'] )
				: array( 'blobId' => null, 'size' => null, 'mediaType' => null, 'executable' => null );
			break;
		case 'SymLink':
			$data['target'] = $read ? json_decode( (string) $row['target'] ) : null;
			break;
		case 'Directory':
			$data += array( 'role' => $read ? $row['role'] : null, 'isSubscribed' => true, 'shareWith' => $view->share_with( $id ),
				'myRights' => (object) $view->reported_rights( $id ) );
			break;
	}
	return (object) ( null === $properties ? $data : array_intersect_key( $data, array_flip( array_merge( $properties, array( 'id', '@type' ) ) ) ) );
}

function get_nodes( object $args, Context $context ) : object {
	$ids = $args->ids ?? null;
	$properties = $args->properties ?? null;
	$fetch = $args->fetchParents ?? false;
	if ( ( null !== $ids && ! is_array( $ids ) ) || ( null !== $properties && ( ! is_array( $properties ) || array_filter( $properties, static fn( $p ) => ! is_string( $p ) ) ) )
		|| ! is_bool( $fetch ) ) { throw new MethodError( 'invalidArguments' ); }
	$account = $args->accountId;
	return snapshot( static function () use ( $account, $context, $ids, $properties, $fetch ) {
		$view = View::of( $account, $context->user_id );
		$tree = $view->tree;
		$found = $missing = $parents = array();
		foreach ( $ids ?? array_keys( $tree ) as $input ) {
			if ( ! is_string( $input ) && ! is_int( $input ) ) { throw new MethodError( 'invalidArguments' ); }
			$id = $context->resolve_id( (string) $input );
			if ( null === $id || ! $view->discoverable( $id ) ) {
				if ( null !== $ids ) { $missing[] = $id ?? (string) $input; }
				continue;
			}
			$found[$id] = $tree[$id];
			// Every ancestor of a discoverable node is discoverable: it is on the path to it.
			if ( $fetch ) { $parents += ancestors( $tree[$id], $tree ); }
		}
		$list = array();
		foreach ( $found + $parents as $row ) { $list[] = wire_node( $row, $view, $properties ); }
		return (object) array( 'accountId' => $account, 'state' => 's' . clock( $account ), 'list' => $list, 'notFound' => array_values( array_unique( $missing ) ) );
	} );
}

function changes( object $args, Context $context ) : object {
	$account = $args->accountId;
	$since = $args->sinceState ?? null;
	$max = $args->maxChanges ?? HISTORY;
	if ( ! is_string( $since ) || ! is_int( $max ) || $max < 1 ) { throw new MethodError( 'invalidArguments' ); }
	return snapshot( static function () use ( $account, $since, $max, $context ) {
		global $wpdb;
		$current = clock( $account );
		if ( ! preg_match( '/\As(0|[1-9][0-9]{0,17})\z/D', $since, $m )
			|| (int) $m[1] > $current || (int) $m[1] < $current - HISTORY ) { throw new MethodError( 'cannotCalculateChanges' ); }
		$start = (int) $m[1];
		// Below rights_floor the Account's role ceiling (which narrows myRights and shareWith) was different:
		// everyone resyncs. Below share_floor (the schema 4 migration) only share recipients do.
		$floors = $wpdb->get_row( $wpdb->prepare( 'SELECT share_floor, rights_floor FROM %i WHERE account_id=%s', table( 'state' ), $account ), ARRAY_A );
		if ( $start < (int) ( $floors['rights_floor'] ?? 0 ) ) { throw new MethodError( 'cannotCalculateChanges' ); }
		$floor = (int) ( $floors['share_floor'] ?? 0 );
		$view = View::of( $account, $context->user_id );
		$everything = $view->sees_everything();
		$rows = checked( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE account_id=%s AND modseq>%d ORDER BY modseq LIMIT %d',
			table( 'changes' ), $account, $start, $everything ? min( $max, HISTORY ) : HISTORY ), ARRAY_A ) );
		$latest = $start;
		if ( $everything ) {
			$ops = array();
			foreach ( $rows as $row ) {
				$id = (string) $row['node_id'];
				if ( 'created' === ( $ops[$id] ?? '' ) ) {
					if ( 'destroyed' === $row['operation'] ) { unset( $ops[$id] ); }
				} else { $ops[$id] = $row['operation']; }
				$latest = (int) $row['modseq'];
			}
		} else {
			if ( $start < $floor ) { throw new MethodError( 'cannotCalculateChanges' ); }
			// A share recipient: each row says how its nodes looked to each Principal just before and after it.
			// The user sees the union of their Principals, so a node's state for them is the bitwise OR.
			$mine = array_fill_keys( $view->principals(), true );
			$first = $last = array();
			foreach ( $rows as $row ) {
				$node = (string) $row['node_id'];
				$seen = array();
				foreach ( array_intersect_key( (array) json_decode( (string) $row['audience'], true ), $mine ) as $nodes ) {
					foreach ( (array) $nodes as $id => $pair ) {
						$seen[$id] = array( ( $seen[$id][0] ?? 0 ) | (int) $pair[0], ( $seen[$id][1] ?? 0 ) | (int) $pair[1] );
					}
				}
				// Report the node itself when they can see it, and any other node whose visibility or rights changed.
				$seen = array_filter( $seen, static fn( array $pair, $id ) : bool => (string) $id === $node || $pair[0] !== $pair[1], ARRAY_FILTER_USE_BOTH );
				$from = $first;
				$to = $last;
				foreach ( $seen as $id => $pair ) {
					$from[$id] ??= $pair[0];
					$to[$id] = $pair[1];
				}
				if ( count( $to ) > $max ) {
					if ( $latest > $start ) { break; }
					throw new MethodError( 'cannotCalculateChanges' );
				}
				$first = $from;
				$last = $to;
				$latest = (int) $row['modseq'];
			}
			$ops = array();
			foreach ( $last as $id => $now ) {
				$then = $first[$id];
				if ( $then || $now ) { $ops[$id] = ! $then ? 'created' : ( ! $now ? 'destroyed' : 'updated' ); }
			}
		}
		$result = (object) array( 'accountId' => $account, 'oldState' => $since, 'newState' => 's' . $latest,
			'hasMoreChanges' => $latest < $current, 'created' => array(), 'updated' => array(), 'destroyed' => array() );
		foreach ( $ops as $id => $op ) { $result->{$op}[] = (string) $id; }
		return $result;
	} );
}

function filter_match( ?object $filter, array $row, array $tree ) : bool {
	if ( null === $filter ) { return true; }
	if ( isset( $filter->operator ) ) {
		if ( ! in_array( $filter->operator, array( 'AND', 'OR', 'NOT' ), true ) || ! is_array( $filter->conditions ?? null ) ) { throw new MethodError( 'unsupportedFilter' ); }
		$matches = array();
		foreach ( $filter->conditions as $condition ) {
			if ( ! is_object( $condition ) ) { throw new MethodError( 'unsupportedFilter' ); }
			$matches[] = filter_match( $condition, $row, $tree );
		}
		return match ( $filter->operator ) { 'AND' => ! in_array( false, $matches, true ), 'OR' => in_array( true, $matches, true ), 'NOT' => ! in_array( true, $matches, true ) };
	}
	$ok = true;
	foreach ( $filter as $key => $value ) {
		$matches = match ( $key ) {
			'isTopLevel' => is_bool( $value ) && ( ! $value || '' === $row['parent_id'] ),
			// draft-ietf-jmap-filenode-22 section 3.6.1: parentId is an Id; use isTopLevel for roots.
			'parentId' => \Axismundi\Jmap\valid_id( $value ) ? $row['parent_id'] === $value : throw new MethodError( 'invalidArguments' ),
			'ancestorId' => is_string( $value ) && isset( ancestors( $row, $tree )[$value] ),
			'descendantId' => is_string( $value ) && isset( $tree[$value] ) && isset( ancestors( $tree[$value], $tree )[$row['id']] ),
			'nodeType' => is_string( $value ) && $row['node_type'] === $value,
			'role' => is_string( $value ) && $row['role'] === $value,
			'hasAnyRole' => is_bool( $value ) && $value === ( null !== $row['role'] ),
			default => throw new MethodError( 'unsupportedFilter' ),
		};
		$ok = $ok && $matches;
	}
	return $ok;
}

/** Filter and sort an Account-local bounded snapshot of the nodes this user can discover. */
function query_ids( object $args, Context $context ) : array {
	$view = View::of( $args->accountId, $context->user_id );
	$tree = array();
	foreach ( $view->tree as $id => $row ) {
		if ( ! $view->discoverable( (string) $id ) ) { continue; }
		// Filter and sort on what FileNode/get would show: a node seen only as a path has these null.
		if ( ! $view->may_read( (string) $id ) ) { $row = array_merge( $row, array( 'role' => null, 'size' => null ) ); }
		$tree[$id] = $row;
	}
	$filter = $args->filter ?? null;
	$depth = $args->depth ?? MAX_DEPTH;
	$sort = $args->sort ?? array( (object) array( 'property' => 'id' ) );
	if ( ( null !== $filter && ! is_object( $filter ) ) || ! is_int( $depth ) || $depth < 0
		|| ! is_array( $sort ) ) { throw new MethodError( 'invalidArguments' ); }
	filter_match( $filter, array( 'id' => '', 'parent_id' => '', 'node_type' => '', 'role' => null ), array() );
	foreach ( $sort as $by ) {
		if ( ! is_object( $by ) || ! in_array( $by->property ?? null, SORTS, true ) || ! is_bool( $by->isAscending ?? true )
			|| ( isset( $by->collation ) && ( ! in_array( $by->property, array( 'name', 'tree' ), true )
				|| ! in_array( $by->collation, array( 'i;ascii-casemap', 'i;octet' ), true ) ) ) ) { throw new MethodError( 'unsupportedSort' ); }
	}
	$keys = $selected = array();
	foreach ( $tree as $id => $row ) {
		$parents = ancestors( $row, $view->tree );
		if ( count( $parents ) > $depth || ! filter_match( $filter, $row, $tree ) ) { continue; }
		$selected[] = $row;
		$keys[$id] = array_reverse( array_values( $parents ) );
		$keys[$id][] = $row;
	}
	$kind = array( 'Directory' => 0, 'SymLink' => 1, 'File' => 2 );
	usort( $selected, static function ( array $a, array $b ) use ( $sort, $keys, $kind ): int {
		foreach ( $sort as $by ) {
			$name = 'i;octet' === ( $by->collation ?? '' ) ? 'strcmp' : 'strcasecmp';
			$order = match ( $by->property ) {
				'id' => strcmp( $a['id'], $b['id'] ),
				'name' => $name( $a['name'], $b['name'] ),
				'size' => (int) $a['size'] <=> (int) $b['size'],
				'nodeType' => $kind[$a['node_type']] <=> $kind[$b['node_type']],
				'tree' => compare_paths( $keys[$a['id']], $keys[$b['id']], $name ),
			};
			if ( $order ) { return ( $by->isAscending ?? true ) ? $order : -$order; }
		}
		return strcmp( $a['id'], $b['id'] );
	} );
	return array_column( $selected, 'id' );
}

function compare_paths( array $a, array $b, callable $compare ) : int {
	for ( $i = 0; $i < min( count( $a ), count( $b ) ); ++$i ) {
		$order = $compare( $a[$i]['name'], $b[$i]['name'] ) ?: strcmp( $a[$i]['id'], $b[$i]['id'] );
		if ( $order ) { return $order; }
	}
	return count( $a ) <=> count( $b );
}

function query_scope( object $args, Context $context ) : string {
	return hash( 'sha256', serialize( array( $args->accountId, $context->user_id, $args->filter ?? null, $args->sort ?? null, $args->depth ?? null ) ) );
}

function remember( string $scope, array $ids ) : string {
	$state = 'q' . hash( 'sha256', serialize( array( $scope, $ids ) ) );
	// Keep bounded recent snapshots per exact query signature. No wire token is trusted as data.
	$key = 'axjfn_' . $scope;
	$history = (array) get_transient( $key );
	unset( $history[$state] );
	$history[$state] = $ids;
	set_transient( $key, array_slice( $history, -4, null, true ), HOUR_IN_SECONDS );
	return $state;
}

function query( object $args, Context $context ) : object {
	$ids = snapshot( static fn() => query_ids( $args, $context ) );
	$total = count( $ids );
	$position = $args->position ?? 0;
	$limit = $args->limit ?? $total;
	$offset = $args->anchorOffset ?? 0;
	$calculate = $args->calculateTotal ?? false;
	if ( ! is_int( $position ) || ! is_int( $limit ) || $limit < 0 || ! is_int( $offset ) || ! is_bool( $calculate ) ) { throw new MethodError( 'invalidArguments' ); }
	if ( isset( $args->anchor ) ) {
		if ( ! is_string( $args->anchor ) ) { throw new MethodError( 'invalidArguments' ); }
		$anchor = array_search( $context->resolve_id( $args->anchor ), $ids, true );
		if ( false === $anchor ) { throw new MethodError( 'anchorNotFound' ); }
		$position = (int) max( 0, min( $total, $anchor + $offset ) );
	} elseif ( $position < 0 ) { $position = max( 0, $total + $position ); }
	$position = min( $position, $total );
	$result = (object) array( 'accountId' => $args->accountId, 'queryState' => remember( query_scope( $args, $context ), $ids ),
		'canCalculateChanges' => true, 'position' => $position, 'ids' => array_slice( $ids, $position, $limit ) );
	if ( $calculate ) { $result->total = $total; }
	return $result;
}

function query_changes( object $args, Context $context ) : object {
	$scope = query_scope( $args, $context );
	$since = $args->sinceQueryState ?? null;
	$max = $args->maxChanges ?? null;
	$calculate = $args->calculateTotal ?? false;
	if ( ! is_string( $since ) || ( null !== $max && ( ! is_int( $max ) || $max < 1 ) ) || ! is_bool( $calculate ) ) { throw new MethodError( 'invalidArguments' ); }
	$previous = ( (array) get_transient( 'axjfn_' . $scope ) )[$since] ?? null;
	if ( ! is_array( $previous ) ) { throw new MethodError( 'cannotCalculateChanges' ); }
	$ids = snapshot( static fn() => query_ids( $args, $context ) );
	$old_positions = array_flip( $previous );
	$new_positions = array_flip( $ids );
	$stable = array();
	$last = -1;
	foreach ( $ids as $id ) {
		if ( isset( $old_positions[$id] ) && $old_positions[$id] > $last ) { $stable[$id] = true; $last = $old_positions[$id]; }
	}
	$removed = array_values( array_filter( $previous, static fn( $id ) => ! isset( $stable[$id] ) ) );
	$added = array();
	foreach ( $ids as $id ) { if ( ! isset( $stable[$id] ) ) { $added[] = (object) array( 'id' => $id, 'index' => $new_positions[$id] ); } }
	if ( null !== $max && count( $removed ) + count( $added ) > $max ) { throw new MethodError( 'tooManyChanges' ); }
	$result = (object) array( 'accountId' => $args->accountId, 'oldQueryState' => $since, 'newQueryState' => remember( $scope, $ids ),
		'removed' => $removed, 'added' => $added );
	if ( $calculate ) { $result->total = count( $ids ); }
	return $result;
}
