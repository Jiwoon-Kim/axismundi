<?php
/** RFC 8620 method patterns on the RFC 9670 sharing example, not a task standard. */
namespace Axismundi\Jmap\TodoPoc;

defined( 'ABSPATH' ) || exit;

use Axismundi\Jmap\{Context, MethodError};
use function Axismundi\Jmap\{copy_json, valid_id};

const CAPABILITY = 'urn:com.example:jmap:todo';
const PRINCIPALS = 'urn:ietf:params:jmap:principals';
const PRINCIPAL_OWNER = 'urn:ietf:params:jmap:principals:owner';

function state( string $account, string $type, int $user, ?int $revision = null ) : string {
	$body = ( null === $revision ? read_clock( $account ) : $revision ) . '.' . read_acl_revision( $account );
	$scope = $account . ':' . $type . ':' . $user . ':' . (int) operator( $account, $user );
	if ( ! operator( $account, $user ) ) {
		// A delegated Account can lose a member without a write to this Account's ACL.
		$visible = array();
		foreach ( visible_lists( $account, $user ) as $list ) { $visible[ $list['id'] ] = rights( $list, $user ); }
		ksort( $visible, SORT_STRING );
		$scope .= ':' . wp_json_encode( $visible );
	}
	return $body . '.' . substr( hash_hmac( 'sha256', $scope . ':' . $body, wp_salt( 'auth' ) ), 0, 32 );
}

function since_revision( mixed $token, string $account, string $type, int $user ) : int {
	if ( ! is_string( $token ) ) { throw new MethodError( 'invalidArguments' ); }
	if ( ! preg_match( '/\A(0|[1-9][0-9]*)\.[0-9]+\.[a-f0-9]{32}\z/D', $token, $m )
		|| (int) $m[1] > read_clock( $account ) || ! hash_equals( state( $account, $type, $user, (int) $m[1] ), $token ) ) {
		throw new MethodError( 'cannotCalculateChanges' );
	}
	return (int) $m[1];
}

function select_properties( \stdClass $object, mixed $properties ) : \stdClass {
	if ( null === $properties ) { return $object; }
	if ( ! is_array( $properties ) || ! array_is_list( $properties ) ) { throw new MethodError( 'invalidArguments' ); }
	$result = (object) array( 'id' => $object->id );
	foreach ( $properties as $key ) {
		if ( ! is_string( $key ) || ! property_exists( $object, $key ) ) { throw new MethodError( 'invalidArguments' ); }
		$result->{$key} = $object->{$key};
	}
	return $result;
}

function subscribed( string $id, int $user, string $account ) : bool {
	global $wpdb;
	$value = $wpdb->get_var( $wpdb->prepare( 'SELECT subscribed FROM %i WHERE list_id=%s AND user_id=%d', table( 'subscriptions' ), $id, $user ) );
	check_db();
	return null === $value ? operator( $account, $user ) : (bool) $value;
}

function list_object( array $row, int $user ) : \stdClass {
	$rights = rights( $row, $user );
	$shares = null;
	if ( $rights->mayAdmin ) {
		$stored = json_decode( $row['shares_json'], false, 32, JSON_THROW_ON_ERROR );
		if ( $stored instanceof \stdClass ) {
			$visible = array_filter( get_object_vars( $stored ), static fn( $id ) => null !== get_principal_row( (string) $id ), ARRAY_FILTER_USE_KEY );
			$shares = $visible ? (object) $visible : null;
		}
	}
	return (object) array( 'id' => $row['id'], 'name' => $row['name'],
		'isSubscribed' => subscribed( $row['id'], $user, $row['account_id'] ), 'myRights' => $rights,
		'shareWith' => $shares );
}

function todo_object( array $row ) : \stdClass {
	return (object) array( 'id' => $row['id'], 'todoListId' => $row['list_id'], 'title' => $row['title'],
		'keywords' => json_decode( $row['keywords_json'], false, 32, JSON_THROW_ON_ERROR ),
		'subTodoIds' => sub_todo_ids( $row ) );
}

function sub_todo_ids( array $row ) : ?array {
	return json_decode( $row['sub_todo_ids_json'] ?? 'null', true, 32, JSON_THROW_ON_ERROR );
}

function list_todo_rows( string $account, string $list ) : array {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, sub_todo_ids_json FROM %i WHERE account_id=%s AND list_id=%s', table( 'todos' ), $account, $list ), ARRAY_A );
	check_db();
	return array_column( $rows, null, 'id' );
}

function validate_sub_todos( mixed $input, string $id, string $account, string $list, Context $context, array $created ) : ?array {
	if ( null === $input ) { return null; }
	$invalid = static fn() => new MethodError( 'invalidProperties', 'subTodoIds', array( 'subTodoIds' ) );
	if ( ! is_array( $input ) || ! array_is_list( $input ) ) { throw $invalid(); }
	$rows = list_todo_rows( $account, $list );
	$children = array();
	foreach ( $input as $ref ) {
		$child = is_string( $ref ) ? ( $created[ $ref ] ?? $context->resolve_id( $ref ) ) : null;
		if ( null === $child || ! isset( $rows[ $child ] ) || in_array( $child, $children, true ) ) { throw $invalid(); }
		$children[] = $child;
	}
	$pending = $children;
	$seen = array();
	while ( $pending ) {
		$child = array_pop( $pending );
		if ( $child === $id ) { throw $invalid(); }
		if ( isset( $seen[ $child ] ) || ! isset( $rows[ $child ] ) ) { continue; }
		$seen[ $child ] = true;
		foreach ( sub_todo_ids( $rows[ $child ] ) ?? array() as $next ) { $pending[] = $next; }
	}
	return $children;
}

function unlink_sub_todo( string $account, string $list, string $id ) : void {
	global $wpdb;
	foreach ( list_todo_rows( $account, $list ) as $parent ) {
		$ids = sub_todo_ids( $parent ) ?? array();
		if ( ! in_array( $id, $ids, true ) ) { continue; }
		$revision = read_clock( $account ) + 1;
		$remaining = array_values( array_diff( $ids, array( $id ) ) );
		if ( false === $wpdb->update( table( 'todos' ), array( 'sub_todo_ids_json' => wp_json_encode( $remaining ), 'revision' => $revision ), array( 'id' => $parent['id'], 'account_id' => $account ) ) ) {
			throw new \RuntimeException( 'Subtodo unlink failed.' );
		}
		record_change( $account, 'Todo', $parent['id'], 'update' );
	}
}

function visible_objects( string $account, string $type, int $user ) : array {
	global $wpdb;
	$lists = visible_lists( $account, $user );
	if ( 'TodoList' === $type ) { return array_map( static fn( $r ) => list_object( $r, $user ), $lists ); }
	$allowed = array_column( $lists, 'id' );
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE account_id=%s ORDER BY id', table( 'todos' ), $account ), ARRAY_A );
	check_db();
	return array_map( __NAMESPACE__ . '\\todo_object', array_values( array_filter( $rows, static fn( $r ) => in_array( $r['list_id'], $allowed, true ) ) ) );
}

function get_objects( \stdClass $args, Context $context, string $type ) : \stdClass {
	$fields = 'Todo' === $type ? array( 'id', 'title', 'keywords', 'todoListId', 'subTodoIds' )
		: array( 'id', 'name', 'isSubscribed', 'myRights', 'shareWith' );
	$properties = $args->properties ?? null;
	if ( null !== $properties ) {
		if ( ! is_array( $properties ) || ! array_is_list( $properties ) ) { throw new MethodError( 'invalidArguments' ); }
		foreach ( $properties as $field ) { if ( ! in_array( $field, $fields, true ) ) { throw new MethodError( 'invalidArguments' ); } }
	}
	$objects = visible_objects( $args->accountId, $type, $context->user_id );
	$indexed = array();
	foreach ( $objects as $object ) { $indexed[ $object->id ] = $object; }
	$ids = $args->ids ?? array_keys( $indexed );
	if ( ! is_array( $ids ) || ! array_is_list( $ids ) ) { throw new MethodError( 'invalidArguments' ); }
	$list = $missing = array();
	foreach ( $ids as $id ) {
		if ( ! valid_id( $id ) ) { throw new MethodError( 'invalidArguments' ); }
		if ( isset( $indexed[ $id ] ) ) { $list[] = select_properties( $indexed[ $id ], $args->properties ?? null ); }
		else { $missing[] = $id; }
	}
	return (object) array( 'accountId' => $args->accountId, 'state' => state( $args->accountId, $type, $context->user_id ), 'list' => $list, 'notFound' => $missing );
}

/** The returned snapshot and its token must describe the same committed data. */
function read_method( \stdClass $args, Context $context, string $type, bool $delta = false ) : \stdClass {
	begin( $args->accountId );
	try {
		\Axismundi\Jmap\server()->authorize( $args->accountId, CAPABILITY );
		$result = $delta ? changes( $args, $context, $type ) : get_objects( $args, $context, $type );
		commit();
		return $result;
	} catch ( \Throwable $error ) { rollback(); throw $error; }
}

/** Compile and validate the entire filter even if the visible result is empty. */
function todo_query_filter( mixed $filter, int $depth = 0 ) : \Closure {
	if ( null === $filter && 0 === $depth ) { return static fn() => true; }
	if ( ! $filter instanceof \stdClass || $depth > 16 ) { throw new MethodError( 'invalidArguments' ); }
	if ( property_exists( $filter, 'operator' ) || property_exists( $filter, 'conditions' ) ) {
		$operator = $filter->operator ?? null;
		if ( ! in_array( $operator, array( 'AND', 'OR', 'NOT' ), true )
			|| ! is_array( $filter->conditions ?? null ) || ! array_is_list( $filter->conditions )
			|| ! $filter->conditions || array_diff( array_keys( get_object_vars( $filter ) ), array( 'operator', 'conditions' ) ) ) {
			throw new MethodError( 'invalidArguments' );
		}
		$conditions = array_map( static fn( $item ) => todo_query_filter( $item, $depth + 1 ), $filter->conditions );
		return static function ( \stdClass $todo ) use ( $conditions, $operator ): bool {
			foreach ( $conditions as $condition ) {
				$matches = $condition( $todo );
				if ( 'AND' === $operator && ! $matches ) { return false; }
				if ( 'OR' !== $operator && 'AND' !== $operator && $matches ) { return false; }
				if ( 'OR' === $operator && $matches ) { return true; }
			}
			return 'OR' !== $operator;
		};
	}
	if ( array_diff( array_keys( get_object_vars( $filter ) ), array( 'hasKeyword' ) ) ) {
		throw new MethodError( 'unsupportedFilter' );
	}
	if ( ! property_exists( $filter, 'hasKeyword' ) ) { return static fn() => true; }
	if ( ! is_string( $filter->hasKeyword ) ) { throw new MethodError( 'invalidArguments' ); }
	return static fn( \stdClass $todo ): bool => true === ( $todo->keywords->{$filter->hasKeyword} ?? false );
}

function todo_query( \stdClass $args, Context $context ) : \stdClass {
	return todo_query_result( $args, $context, false );
}

function todo_query_result( \stdClass $args, Context $context, bool $delta ) : \stdClass {
	$account = $args->accountId;
	$match = todo_query_filter( $args->filter ?? null );
	$sort = $args->sort ?? array();
	$position = property_exists( $args, 'position' ) ? $args->position : 0;
	$offset = property_exists( $args, 'anchorOffset' ) ? $args->anchorOffset : 0;
	$anchor = $args->anchor ?? null;
	$limit = $args->limit ?? null;
	$total_requested = property_exists( $args, 'calculateTotal' ) ? $args->calculateTotal : false;
	if ( $delta && ( ! is_string( $args->sinceQueryState ?? null )
		|| ( isset( $args->maxChanges ) && ( ! is_int( $args->maxChanges ) || $args->maxChanges < 0 ) )
		|| ( isset( $args->upToId ) && ! valid_id( $args->upToId ) ) ) ) { throw new MethodError( 'invalidArguments' ); }
	if ( ! is_array( $sort ) || ! array_is_list( $sort ) || ! is_int( $position ) || ! is_int( $offset )
		|| ( null !== $anchor && ! valid_id( $anchor ) ) || ( null !== $limit && ( ! is_int( $limit ) || $limit < 0 ) )
		|| ! is_bool( $total_requested ) ) { throw new MethodError( 'invalidArguments' ); }
	foreach ( $sort as $comparator ) {
		if ( ! $comparator instanceof \stdClass || ! is_string( $comparator->property ?? null )
			|| ( property_exists( $comparator, 'isAscending' ) && ! is_bool( $comparator->isAscending ) )
			|| ( isset( $comparator->collation ) && ! is_string( $comparator->collation ) ) ) {
			throw new MethodError( 'invalidArguments' );
		}
		if ( 'title' !== $comparator->property || isset( $comparator->collation ) ) { throw new MethodError( 'unsupportedSort' ); }
	}
	begin( $account );
	try {
		\Axismundi\Jmap\server()->authorize( $account, CAPABILITY );
		$objects = array_filter( visible_objects( $account, 'Todo', $context->user_id ), $match );
		usort( $objects, static function ( \stdClass $a, \stdClass $b ) use ( $sort ): int {
			foreach ( $sort as $comparator ) {
				$order = strcmp( $a->title, $b->title );
				if ( 0 !== $order ) { return ( $comparator->isAscending ?? true ) ? $order : -$order; }
			}
			return strcmp( $a->id, $b->id );
		} );
		$ids = array_column( $objects, 'id' );
		$total = count( $ids );
		if ( null !== $anchor ) {
			$index = array_search( $anchor, $ids, true );
			if ( false === $index ) { throw new MethodError( 'anchorNotFound' ); }
			$position = max( 0, min( PHP_INT_MAX - $index, $offset ) + $index );
		} elseif ( $position < 0 ) {
			$position = max( 0, $total + $position );
		}
		// Keep a bounded history of visible results only, scoped to the authenticated user.
		$scope = hash( 'sha256', wp_json_encode( canonical_query_value( array( $account, $context->user_id, $args->filter ?? null, $sort ) ) ) );
		$signatures = array();
		foreach ( $objects as $todo ) {
			$keywords = (array) $todo->keywords;
			ksort( $keywords, SORT_STRING );
			$signatures[ $todo->id ] = hash( 'sha256', wp_json_encode( array( $sort ? $todo->title : null, isset( $args->filter ) ? $keywords : null ) ) );
		}
		$token = hash_hmac( 'sha256', wp_json_encode( array( $scope, $signatures ) ), wp_salt( 'auth' ) );
		$cache_key = todo_query_cache_key( $account, $context->user_id );
		$history = get_transient( $cache_key );
		$history = is_array( $history ) ? $history : array();
		if ( $delta ) {
			$old = $history[ $args->sinceQueryState ] ?? null;
			if ( $total > 500 || ! is_array( $old ) || $old['scope'] !== $scope ) { throw new MethodError( 'cannotCalculateChanges' ); }
			$result = todo_query_delta( $args, $old['rows'], $signatures, $token );
		} else {
			$result = (object) array( 'accountId' => $account, 'queryState' => $token, 'canCalculateChanges' => $total <= 500,
				'position' => $position, 'ids' => array_slice( $ids, $position, $limit ) );
		}
		if ( $total_requested ) { $result->total = $total; }
		commit();
		if ( $total <= 500 ) {
			unset( $history[ $token ] );
			$history[ $token ] = array( 'scope' => $scope, 'rows' => $signatures );
			set_transient( $cache_key, array_slice( $history, -8, null, true ), HOUR_IN_SECONDS );
		}
		return $result;
	} catch ( \Throwable $error ) { rollback(); throw $error; }
}

function todo_query_changes( \stdClass $args, Context $context ) : \stdClass {
	return todo_query_result( $args, $context, true );
}

function todo_query_cache_key( string $account, int $user ) : string {
	return 'ax_jmap_todo_q_' . hash_hmac( 'sha256', wp_json_encode( array( $account, $user ) ), wp_salt( 'auth' ) );
}

function canonical_query_value( mixed $value ) : mixed {
	if ( $value instanceof \stdClass ) {
		$properties = get_object_vars( $value );
		ksort( $properties, SORT_STRING );
		return (object) array_map( __NAMESPACE__ . '\\canonical_query_value', $properties );
	}
	return is_array( $value ) ? array_map( __NAMESPACE__ . '\\canonical_query_value', $value ) : $value;
}

function todo_query_delta( \stdClass $args, array $old, array $current, string $token ) : \stdClass {
	$removed = array();
	$added = array();
	$old_limit = isset( $args->upToId ) ? array_search( $args->upToId, array_keys( $old ), true ) : false;
	$new_limit = isset( $args->upToId ) ? array_search( $args->upToId, array_keys( $current ), true ) : false;
	foreach ( array_keys( $old ) as $index => $id ) {
		if ( ( $old[ $id ] !== ( $current[ $id ] ?? null ) ) && ( false === $old_limit || $index <= $old_limit ) ) { $removed[] = $id; }
	}
	foreach ( array_keys( $current ) as $index => $id ) {
		if ( ( $current[ $id ] !== ( $old[ $id ] ?? null ) ) && ( false === $new_limit || $index <= $new_limit ) ) {
			$added[] = (object) array( 'id' => $id, 'index' => $index );
		}
	}
	if ( isset( $args->maxChanges ) && count( $removed ) + count( $added ) > $args->maxChanges ) { throw new MethodError( 'tooManyChanges' ); }
	return (object) array( 'accountId' => $args->accountId, 'oldQueryState' => $args->sinceQueryState, 'newQueryState' => $token, 'removed' => $removed, 'added' => $added );
}

/** Return only complete change sets; clients can refetch when ACLs changed. */
function changes( \stdClass $args, Context $context, string $type ) : \stdClass {
	global $wpdb;
	$account = $args->accountId;
	$since = since_revision( $args->sinceState ?? null, $account, $type, $context->user_id );
	$now = read_clock( $account );
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE account_id=%s AND type=%s AND revision>%d AND revision<=%d ORDER BY revision', table( 'changes' ), $account, $type, $since, $now ), ARRAY_A );
	check_db();
	$aggregate = array();
	foreach ( $rows as $row ) {
		$id = $row['object_id'];
		if ( ! isset( $aggregate[ $id ] ) ) { $aggregate[ $id ] = array( 'first' => $row['operation'], 'last' => $row['operation'] ); }
		$aggregate[ $id ]['last'] = $row['operation'];
	}
	$visible = array_column( visible_objects( $account, $type, $context->user_id ), 'id' );
	$result = (object) array( 'accountId' => $account, 'oldState' => $args->sinceState, 'newState' => state( $account, $type, $context->user_id, $now ), 'hasMoreChanges' => false, 'created' => array(), 'updated' => array(), 'destroyed' => array() );
	foreach ( $aggregate as $id => $event ) {
		if ( 'create' === $event['first'] && 'destroy' === $event['last'] ) { continue; }
		// Destruction IDs are safe only for operators: a reader may never have seen the object.
		if ( 'destroy' === $event['last'] ) {
			if ( ! operator( $account, $context->user_id ) ) { throw new MethodError( 'cannotCalculateChanges' ); }
			$result->destroyed[] = $id;
		} elseif ( in_array( $id, $visible, true ) ) {
			$key = 'create' === $event['first'] ? 'created' : 'updated';
			$result->{$key}[] = $id;
		}
	}
	if ( isset( $args->maxChanges ) && ( ! is_int( $args->maxChanges ) || $args->maxChanges < 1 ) ) { throw new MethodError( 'invalidArguments' ); }
	if ( isset( $args->maxChanges ) && count( $result->created ) + count( $result->updated ) + count( $result->destroyed ) > $args->maxChanges ) { throw new MethodError( 'tooManyChanges' ); }
	return $result;
}

/** Compare JSON values without depending on object member order or scalar coercion. */
function patch_values_equal( mixed $left, mixed $right ) : bool {
	if ( $left instanceof \stdClass && $right instanceof \stdClass ) {
		$a = get_object_vars( $left );
		$b = get_object_vars( $right );
		if ( count( $a ) !== count( $b ) ) { return false; }
		foreach ( $a as $key => $value ) {
			if ( ! array_key_exists( $key, $b ) || ! patch_values_equal( $value, $b[ $key ] ) ) { return false; }
		}
		return true;
	}
	if ( is_array( $left ) && is_array( $right ) ) {
		if ( array_keys( $left ) !== array_keys( $right ) ) { return false; }
		foreach ( $left as $key => $value ) { if ( ! patch_values_equal( $value, $right[ $key ] ) ) { return false; } }
		return true;
	}
	return $left === $right;
}

/** Server-set echoes are compared against the immutable pre-patch object. */
function patch( \stdClass $old, \stdClass $updates, array $allowed, array $server_set = array() ) : \stdClass {
	$before = copy_json( $old );
	$old = copy_json( $old );
	$keys = array_keys( get_object_vars( $updates ) );
	foreach ( $keys as $path ) {
		foreach ( $keys as $other ) { if ( $other !== $path && str_starts_with( $other, $path . '/' ) ) { throw new MethodError( 'invalidPatch' ); } }
		if ( preg_match( '/~(?![01])/', $path ) ) { throw new MethodError( 'invalidPatch' ); }
		$parts = array_map( static fn( $s ) => str_replace( array( '~1', '~0' ), array( '/', '~' ), $s ), explode( '/', $path ) );
		if ( ! in_array( $parts[0], $allowed, true ) ) {
			$current = $before;
			$exists = in_array( $parts[0], $server_set, true );
			foreach ( $parts as $part ) {
				if ( ! $current instanceof \stdClass || ! property_exists( $current, $part ) ) { $exists = false; break; }
				$current = $current->{$part};
			}
			if ( $exists && patch_values_equal( $current, $updates->{$path} ) ) { continue; }
			throw new MethodError( 'invalidProperties', $path, array( $path ) );
		}
		$target = $old;
		$last = array_pop( $parts );
		foreach ( $parts as $part ) {
			if ( ! ( $target->{$part} ?? null ) instanceof \stdClass ) { throw new MethodError( 'invalidPatch' ); }
			$target = $target->{$part};
		}
		if ( null === $updates->{$path} && count( explode( '/', $path ) ) > 1 ) { unset( $target->{$last} ); }
		else { $target->{$last} = copy_json( $updates->{$path} ); }
	}
	return $old;
}

function validate_shares( mixed $shares, string $account ) : void {
	if ( null === $shares ) { return; }
	if ( ! $shares instanceof \stdClass ) { throw new MethodError( 'invalidProperties', 'shareWith' ); }
	foreach ( $shares as $id => $grant ) {
		$row = get_principal_row( (string) $id );
		$target = $row ? \Axismundi\Jmap\account_id_for_actor( (int) $row['actor_id'] ) : null;
		if ( null === $target || ! live_account( $target ) || (string) $id === principal_for_account( $account )
			|| ! $grant instanceof \stdClass || array_diff( array_keys( get_object_vars( $grant ) ), array( 'mayRead', 'mayWrite', 'mayAdmin' ) ) ) { throw new MethodError( 'invalidProperties', 'shareWith' ); }
		foreach ( array( 'mayRead', 'mayWrite', 'mayAdmin' ) as $key ) { if ( ! is_bool( $grant->{$key} ?? null ) ) { throw new MethodError( 'invalidProperties', 'shareWith' ); } }
	}
}

function save_object( string $account, string $type, ?string $id, \stdClass $values, Context $context, array $created = array() ) : \stdClass {
	global $wpdb;
	$user = $context->user_id;
	$create = null === $id;
	$id ??= ( 'TodoList' === $type ? 'L' : 'T' ) . str_replace( '-', '', wp_generate_uuid4() );
	if ( 'TodoList' === $type ) {
		$existing = $create ? null : list_row( $id, $account );
		if ( ! $create && ( ! $existing || ! rights( $existing, $user )->mayRead ) ) { throw new MethodError( 'notFound' ); }
		if ( $create && ! operator( $account, $user ) ) { throw new MethodError( 'forbidden' ); }
		$current_rights = $existing ? rights( $existing, $user ) : (object) array( 'mayRead' => true, 'mayWrite' => true, 'mayAdmin' => true );
		$old = $existing ? list_object( $existing, $user ) : (object) array( 'name' => '', 'shareWith' => null, 'isSubscribed' => true );
		$new = patch( copy_json( $old ), $values, array( 'name', 'shareWith', 'isSubscribed' ), $create ? array() : array( 'id', 'myRights' ) );
		// Echoing the caller's projection is not a request to change its hidden fields.
		if ( ( ! $current_rights->mayWrite && ! patch_values_equal( $old->name, $new->name ) ) || ( ! $current_rights->mayAdmin && ! patch_values_equal( $old->shareWith, $new->shareWith ) ) ) { throw new MethodError( 'forbidden' ); }
		if ( ! is_string( $new->name ) || '' === trim( $new->name ) || strlen( $new->name ) > 255 || ! is_bool( $new->isSubscribed ) ) { throw new MethodError( 'invalidProperties' ); }
		$edited_shares = ! patch_values_equal( $old->shareWith, $new->shareWith );
		if ( $create || $edited_shares ) { validate_shares( $new->shareWith, $account ); }
		$shares = wp_json_encode( $new->shareWith );
		// Echoing the visible share map must not erase hidden legacy grants.
		if ( $existing && ! $edited_shares ) { $shares = $existing['shares_json']; }
		if ( $existing && $edited_shares ) {
			$stored = json_decode( $existing['shares_json'], false, 32, JSON_THROW_ON_ERROR );
			$legacy = array_filter( (array) $stored, static fn( $id ) => null === get_principal_row( (string) $id ), ARRAY_FILTER_USE_KEY );
			if ( $legacy ) { $shares = wp_json_encode( (object) ( (array) $new->shareWith + $legacy ) ); }
		}
		$changed_shares = $existing && $shares !== $existing['shares_json'];
		$data = array( 'account_id' => $account, 'name' => $new->name, 'shares_json' => $shares, 'revision' => read_clock( $account ) + 1 );
		$ok = $create ? $wpdb->insert( table( 'lists' ), array_merge( array( 'id' => $id ), $data ) ) : $wpdb->update( table( 'lists' ), $data, array( 'id' => $id, 'account_id' => $account ) );
		if ( false === $ok ) { throw new \RuntimeException( 'TodoList write failed.' ); }
		if ( $create || $old->isSubscribed !== $new->isSubscribed ) {
			if ( false === $wpdb->replace( table( 'subscriptions' ), array( 'list_id' => $id, 'user_id' => $user, 'subscribed' => (int) $new->isSubscribed ) ) ) { throw new \RuntimeException( 'Subscription write failed.' ); }
			if ( ! $create ) { bump_acl_revision( $account ); }
		}
		if ( $changed_shares ) { bump_acl_revision( $account ); }
	} else {
		$row = $create ? null : $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE account_id=%s AND id=%s', table( 'todos' ), $account, $id ), ARRAY_A );
		$source = $row ? list_row( $row['list_id'], $account ) : null;
		if ( ! $create && ( ! $row || ! $source || ! rights( $source, $user )->mayRead ) ) { throw new MethodError( 'notFound' ); }
		if ( $source && ! rights( $source, $user )->mayWrite ) { throw new MethodError( 'forbidden' ); }
		$new = patch( $row ? todo_object( $row ) : (object) array( 'title' => '', 'keywords' => new \stdClass(), 'todoListId' => '', 'subTodoIds' => null ), $values, array( 'title', 'keywords', 'todoListId', 'subTodoIds' ), $create ? array() : array( 'id' ) );
		if ( ! is_string( $new->todoListId ) || ! is_string( $new->title ) || '' === trim( $new->title ) || strlen( $new->title ) > 10000 || ! $new->keywords instanceof \stdClass ) { throw new MethodError( 'invalidProperties' ); }
		$destination_id = $context->resolve_id( $new->todoListId );
		$destination = $destination_id ? list_row( $destination_id, $account ) : null;
		if ( ! $destination || ! rights( $destination, $user )->mayRead || ! rights( $destination, $user )->mayWrite ) { throw new MethodError( 'forbidden' ); }
		foreach ( $new->keywords as $key => $value ) { if ( true !== $value || '' === (string) $key ) { throw new MethodError( 'invalidProperties', 'keywords' ); } }
		$sub_todos = validate_sub_todos( $new->subTodoIds, $id, $account, $destination_id, $context, $created );
		if ( $row && $row['list_id'] !== $destination_id ) { unlink_sub_todo( $account, $row['list_id'], $id ); }
		$data = array( 'account_id' => $account, 'list_id' => $destination_id, 'title' => $new->title, 'keywords_json' => wp_json_encode( $new->keywords ),
			'sub_todo_ids_json' => null === $sub_todos ? null : wp_json_encode( $sub_todos ), 'revision' => read_clock( $account ) + 1 );
		$ok = $create ? $wpdb->insert( table( 'todos' ), array_merge( array( 'id' => $id ), $data ) ) : $wpdb->update( table( 'todos' ), $data, array( 'account_id' => $account, 'id' => $id ) );
		if ( false === $ok ) { throw new \RuntimeException( 'Todo write failed.' ); }
		if ( $row && $row['list_id'] !== $destination_id ) { bump_acl_revision( $account ); }
	}
	record_change( $account, $type, $id, $create ? 'create' : 'update' );
	return $create ? (object) array( 'id' => $id ) : new \stdClass();
}

function authorize_copy_source( string $account, Context $context ) : void {
	try {
		$context->authorize( $account, CAPABILITY, false );
	} catch ( MethodError $error ) {
		$type = $error->arguments()->type;
		throw new MethodError( match ( $type ) {
			'accountNotFound' => 'fromAccountNotFound',
			'accountNotSupportedByMethod' => 'fromAccountNotSupportedByMethod',
			default => $type,
		} );
	}
}

function todo_copy( \stdClass $args, Context $context ) : \stdClass {
	global $wpdb;
	$from = $args->fromAccountId ?? null;
	$to = $args->accountId;
	$destroy = property_exists( $args, 'onSuccessDestroyOriginal' ) ? $args->onSuccessDestroyOriginal : false;
	if ( ! valid_id( $from ) || ! is_bool( $destroy ) ) { throw new MethodError( 'invalidArguments' ); }
	foreach ( array( 'ifFromInState', 'ifInState', 'destroyFromIfInState' ) as $field ) {
		if ( isset( $args->{$field} ) && ! is_string( $args->{$field} ) ) { throw new MethodError( 'invalidArguments' ); }
	}
	authorize_copy_source( $from, $context );
	$created = new \stdClass();
	$failed = new \stdClass();
	$originals = array();
	begin( $to, $from );
	try {
		authorize_copy_source( $from, $context );
		$context->authorize( $to, CAPABILITY, true );
		if ( ( isset( $args->ifFromInState ) && $args->ifFromInState !== state( $from, 'Todo', $context->user_id ) )
			|| ( isset( $args->ifInState ) && $args->ifInState !== state( $to, 'Todo', $context->user_id ) ) ) {
			throw new MethodError( 'stateMismatch' );
		}
		$visible = array_column( visible_objects( $from, 'Todo', $context->user_id ), null, 'id' );
		foreach ( $args->create as $key => $input ) {
			$key = (string) $key;
			checked_write( $wpdb->query( 'SAVEPOINT todo_copy_item' ) );
			try {
				if ( ! valid_id( $key ) || ! $input instanceof \stdClass || ! is_string( $input->id ?? null ) ) {
					throw new MethodError( 'invalidProperties' );
				}
				$id = $context->resolve_id( $input->id );
				if ( null === $id || ! isset( $visible[ $id ] ) ) { throw new MethodError( 'notFound' ); }
				$values = get_object_vars( $input );
				unset( $values['id'] );
				$source = get_object_vars( $visible[ $id ] );
				unset( $source['id'] );
				// Omitted properties inherit from the source, but its list is not a destination.
				if ( $from !== $to ) { unset( $source['todoListId'] ); }
				if ( $from !== $to || ( isset( $values['todoListId'] ) && $values['todoListId'] !== ( $source['todoListId'] ?? null ) ) ) {
					unset( $source['subTodoIds'] );
				}
				$created->{$key} = save_object( $to, 'Todo', null, (object) ( $values + $source ), $context );
				$originals[ $id ] = $id;
			} catch ( MethodError $error ) {
				checked_write( $wpdb->query( 'ROLLBACK TO SAVEPOINT todo_copy_item' ) );
				$failed->{$key} = $error->arguments();
			}
		}
		commit();
	} catch ( \Throwable $error ) { rollback(); throw $error; }
	foreach ( $created as $key => $object ) { $context->record_created_id( (string) $key, $object->id ); }
	if ( $destroy && $originals ) {
		$context->schedule_copy_destroy( 'Todo', (object) array( 'accountId' => $from,
			'ifInState' => $args->destroyFromIfInState ?? null, 'destroy' => array_values( $originals ) ) );
	}
	if ( $originals ) { notify_commit( $to, $context->user_id ); }
	return (object) array( 'fromAccountId' => $from, 'accountId' => $to,
		'created' => get_object_vars( $created ) ? $created : null, 'notCreated' => get_object_vars( $failed ) ? $failed : null );
}

function destroy_object( string $account, string $type, string $id, int $user ) : void {
	global $wpdb;
	if ( 'TodoList' === $type ) {
		$row = list_row( $id, $account );
		if ( ! $row || ! rights( $row, $user )->mayRead ) { throw new MethodError( 'notFound' ); }
		if ( ! rights( $row, $user )->mayAdmin ) { throw new MethodError( 'forbidden' ); }
		$children = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE account_id=%s AND list_id=%s', table( 'todos' ), $account, $id ) );
		foreach ( $children as $child ) { record_change( $account, 'Todo', $child, 'destroy' ); }
		$target = table( 'lists' );
	} else {
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE account_id=%s AND id=%s', table( 'todos' ), $account, $id ), ARRAY_A );
		$list = $row ? list_row( $row['list_id'], $account ) : null;
		if ( ! $list || ! rights( $list, $user )->mayRead ) { throw new MethodError( 'notFound' ); }
		if ( ! rights( $list, $user )->mayWrite ) { throw new MethodError( 'forbidden' ); }
		unlink_sub_todo( $account, $row['list_id'], $id );
		$target = table( 'todos' );
	}
	if ( false === $wpdb->delete( $target, array( 'id' => $id, 'account_id' => $account ) ) ) { throw new \RuntimeException( 'Destroy failed.' ); }
	record_change( $account, $type, $id, 'destroy' );
}

function order_todo_creates( \stdClass $entries ) : array {
	$ordered = array();
	$visiting = array();
	$visit = static function ( string $key ) use ( &$visit, &$ordered, &$visiting, $entries ): void {
		if ( isset( $visiting[ $key ] ) || array_key_exists( $key, $ordered ) ) { return; }
		$visiting[ $key ] = true;
		$input = $entries->{$key};
		foreach ( is_array( $input->subTodoIds ?? null ) ? $input->subTodoIds : array() as $id ) {
			if ( is_string( $id ) && str_starts_with( $id, '#' ) && property_exists( $entries, substr( $id, 1 ) ) ) {
				$visit( substr( $id, 1 ) );
			}
		}
		$ordered[ $key ] = $input;
	};
	foreach ( $entries as $key => $_ ) { $visit( (string) $key ); }
	return $ordered;
}

function set_objects( \stdClass $args, Context $context, string $type ) : \stdClass {
	$account = $args->accountId;
	$result = (object) array( 'accountId' => $account, 'oldState' => null, 'newState' => null,
		'created' => new \stdClass(), 'updated' => new \stdClass(), 'destroyed' => array(),
		'notCreated' => new \stdClass(), 'notUpdated' => new \stdClass(), 'notDestroyed' => new \stdClass() );
	$created = array();
	begin( $account );
	try {
		// Recheck live capability and ACLs after acquiring the Account write lock.
		\Axismundi\Jmap\server()->authorize( $account, CAPABILITY );
		$result->oldState = state( $account, $type, $context->user_id );
		if ( isset( $args->ifInState ) && $args->ifInState !== $result->oldState ) { throw new MethodError( 'stateMismatch' ); }
		foreach ( array( 'create', 'update', 'destroy' ) as $operation ) {
			$entries = $args->{$operation} ?? ( 'destroy' === $operation ? array() : new \stdClass() );
			if ( 'Todo' === $type && 'create' === $operation ) { $entries = order_todo_creates( $entries ); }
			foreach ( $entries as $key => $value ) {
				$id = 'destroy' === $operation ? $value : (string) $key;
				$bucket = array( 'create' => 'notCreated', 'update' => 'notUpdated', 'destroy' => 'notDestroyed' )[ $operation ];
				global $wpdb;
				$wpdb->query( 'SAVEPOINT todo_object' );
				try {
					if ( ! valid_id( $id ) || ( 'destroy' !== $operation && ! $value instanceof \stdClass ) ) { throw new MethodError( 'invalidProperties' ); }
					if ( 'destroy' === $operation ) { destroy_object( $account, $type, $id, $context->user_id ); $result->destroyed[] = $id; }
					else {
						$references = array_combine( array_map( static fn( $key ) => '#' . $key, array_keys( $created ) ), array_values( $created ) );
						$saved = save_object( $account, $type, 'create' === $operation ? null : $id, $value, $context, $references );
						$success = 'create' === $operation ? 'created' : 'updated';
						$result->{$success}->{$id} = 'create' === $operation ? $saved : null;
						if ( 'create' === $operation ) { $created[ $id ] = $saved->id; }
					}
				} catch ( MethodError $error ) {
					$wpdb->query( 'ROLLBACK TO SAVEPOINT todo_object' );
					$result->{$bucket}->{is_string( $id ) ? $id : 'invalid'} = $error->arguments();
				}
			}
		}
		$result->newState = state( $account, $type, $context->user_id );
		commit();
	} catch ( \Throwable $error ) { rollback(); throw $error; }
	foreach ( $created as $creation => $id ) { $context->record_created_id( $creation, $id ); }
	notify_commit( $account, $context->user_id );
	return $result;
}

function notify_commit( string $account, int $user ) : void {
	// Optional transports consume committed state; no Notifications/PWA dependency.
	try {
		do_action( 'axismundi_jmap_todo_poc_committed', $account, (object) array( 'TodoList' => state( $account, 'TodoList', $user ), 'Todo' => state( $account, 'Todo', $user ) ), $user );
	} catch ( \Throwable $observer_error ) { error_log( 'JMAP Todo observer failed: ' . get_class( $observer_error ) ); }
}
