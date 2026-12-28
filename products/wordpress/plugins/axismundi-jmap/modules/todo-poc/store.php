<?php
/** JMAP-owned Todo proof-of-concept persistence. @package AxismundiJmap */
namespace Axismundi\Jmap\TodoPoc;

defined( 'ABSPATH' ) || exit;

function table( string $suffix ) : string {
	global $wpdb;
	if ( ! in_array( $suffix, array( 'principals', 'lists', 'todos', 'subscriptions', 'accounts', 'changes' ), true ) ) {
		throw new \InvalidArgumentException( 'Unknown Todo store table.' );
	}
	// Account Principals moved to the shared directory (modules/rfc9670); the name stays for callers.
	if ( 'principals' === $suffix ) { return \Axismundi\Jmap\Principals\table(); }
	return $wpdb->prefix . 'ax_jmap_poc_' . $suffix;
}

/** Fail on database errors, including errors from read queries. */
function check_db() : void {
	global $wpdb;
	if ( $wpdb->last_error ) { throw new \RuntimeException( 'Todo storage operation failed.' ); }
}

function checked_write( int|bool $result ) : int {
	check_db();
	if ( false === $result ) { throw new \RuntimeException( 'Todo storage operation failed.' ); }
	return (int) $result;
}

/** Schema only: call explicitly, never from a read or bootstrap repair path. */
function install() : void {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$charset = $wpdb->get_charset_collate();
	$id = 'varchar(64) CHARACTER SET ascii COLLATE ascii_bin';
	$definitions = array(
		'accounts' => "account_id {$id} NOT NULL,
			actor_id bigint(20) unsigned DEFAULT NULL,
			revision bigint(20) unsigned NOT NULL DEFAULT 0,
			acl_revision bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (account_id),
			UNIQUE KEY actor_id (actor_id)",
		'lists' => "id {$id} NOT NULL,
			account_id {$id} NOT NULL,
			name varchar(255) NOT NULL,
			shares_json longtext NOT NULL,
			revision bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY account_list (account_id,id)",
		'todos' => "id {$id} NOT NULL,
			account_id {$id} NOT NULL,
			list_id {$id} NOT NULL,
			title text NOT NULL,
			keywords_json longtext NOT NULL,
			sub_todo_ids_json longtext NULL,
			revision bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY account_list (account_id,list_id)",
		'subscriptions' => "list_id {$id} NOT NULL,
			user_id bigint(20) unsigned NOT NULL,
			subscribed tinyint(1) NOT NULL DEFAULT 1,
			PRIMARY KEY  (list_id,user_id)",
		'changes' => "account_id {$id} NOT NULL,
			revision bigint(20) unsigned NOT NULL,
			type varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			object_id {$id} NOT NULL,
			operation varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			PRIMARY KEY  (account_id,revision)"
	);
	foreach ( $definitions as $suffix => $columns ) {
		$name = table( $suffix );
		dbDelta( "CREATE TABLE {$name} (\n{$columns}\n) ENGINE=InnoDB {$charset};" );
		check_db();
		$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $name ) );
		check_db();
		if ( 'InnoDB' !== $engine ) { throw new \RuntimeException( 'Todo storage requires InnoDB.' ); }
	}
	checked_write( $wpdb->query( $wpdb->prepare(
		"UPDATE %i t JOIN %i a ON t.account_id=CONCAT('a',REPLACE(LOWER(a.uuid),'-','')) SET t.actor_id=a.id WHERE t.actor_id IS NULL AND a.origin='local'",
		table( 'accounts' ), axismundi_actors_actors_table()
	) ) );
	$fk_name = 'ax_todo_' . substr( md5( table( 'accounts' ) . ':actor_id' ), 0, 24 );
	$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=%s AND CONSTRAINT_NAME=%s', table( 'accounts' ), $fk_name ) );
	check_db();
	if ( null === $exists ) { checked_write( $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (actor_id) REFERENCES %i (actor_id) ON DELETE CASCADE', table( 'accounts' ), $fk_name, \Axismundi\Jmap\accounts_table() ) ) ); }
	// dbDelta does not manage foreign keys; add them separately and idempotently.
	foreach ( array(
		array( 'lists', 'account_id', 'accounts', 'account_id' ),
		array( 'todos', 'account_id,list_id', 'lists', 'account_id,id' ),
		array( 'subscriptions', 'list_id', 'lists', 'id' ),
		array( 'changes', 'account_id', 'accounts', 'account_id' ),
	) as [ $child, $columns, $parent, $keys ] ) {
		$name = 'ax_todo_' . substr( md5( table( $child ) . ':' . $columns ), 0, 24 );
		$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=%s AND CONSTRAINT_NAME=%s AND CONSTRAINT_TYPE=%s', table( $child ), $name, 'FOREIGN KEY' ) );
		check_db();
		if ( null === $exists ) {
			if ( 'todos' === $child ) {
				checked_write( $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (account_id,list_id) REFERENCES %i (account_id,id) ON DELETE CASCADE', table( $child ), $name, table( $parent ) ) ) );
			} else {
				checked_write( $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD CONSTRAINT %i FOREIGN KEY (%i) REFERENCES %i (%i) ON DELETE CASCADE', table( $child ), $name, $columns, table( $parent ), $keys ) ) );
			}
		}
	}
	update_option( 'ax_jmap_todo_poc_version', '2', false );
	if ( '2' !== get_option( 'ax_jmap_todo_poc_version' ) ) { throw new \RuntimeException( 'Could not record Todo schema version.' ); }
}

// Installed with the plugin (a new site) or upgraded from schema 1. Todo is on for personal Accounts by
// default; Accounts that predate this keep their earlier state through the entitlement migration.
add_action( 'plugins_loaded', static function () : void {
	if ( '2' !== get_option( 'ax_jmap_db_version' ) || '2' === get_option( 'ax_jmap_todo_poc_version' ) ) { return; }
	try { install(); }
	catch ( \Throwable $error ) { error_log( 'JMAP Todo schema install failed: ' . get_class( $error ) ); }
}, 31 );

/** An Account whose ceiling allows Todo (by default every person Account) starts with a Todo store. */
add_action( 'axismundi_jmap_account_setup', static function ( int $actor_id ) : void {
	if ( '2' !== get_option( 'ax_jmap_todo_poc_version' ) || ! \Axismundi\Jmap\Principals\ready() ) { return; }
	$account = \Axismundi\Jmap\account_id_for_actor( $actor_id );
	$actor = null === $account ? null : \Axismundi\Jmap\account_actor( $account );
	if ( ! $actor || ! live_account( $account ) || ! \Axismundi\Jmap\account_capability_allowed( $actor_id, CAPABILITY, \Axismundi\Jmap\runtime_registry() ) ) { return; }
	provision_todo_account( $account );
}, 20 );

function live_account( string $account ) : bool {
	$actor = \Axismundi\Jmap\account_actor( $account );
	return $actor && $actor->is_local() && ! in_array( $actor->get_status(), array( 'disabled', 'tombstone' ), true );
}

function operator( string $account, int $user ) : bool {
	if ( $user <= 0 || ! live_account( $account ) ) { return false; }
	$actor = \Axismundi\Jmap\account_actor( $account );
	return 'write' === \Axismundi\Jmap\account_access( $actor, $user );
}

/** The shared directory's Principal for an Account (modules/rfc9670). */
function principal_for_account( string $account, bool $create = false ) : ?string {
	return \Axismundi\Jmap\Principals\for_account( $account, $create );
}

function get_principal_row( string $id ) : ?array {
	return \Axismundi\Jmap\Principals\row( $id );
}

/** Explicit provisioning; callers enforce Account capability policy separately. */
function provision_todo_account( string $account ) : void {
	global $wpdb;
	if ( ! live_account( $account ) ) { throw new \InvalidArgumentException( 'A live local Account is required.' ); }
	principal_for_account( $account, true );
	checked_write( $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (account_id,actor_id) VALUES (%s,%d) ON DUPLICATE KEY UPDATE account_id=account_id', table( 'accounts' ), $account, \Axismundi\Jmap\account_actor( $account )->get_identity_id() ) ) );
}

function list_row( string $id, string $account ) : ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id=%s AND account_id=%s', table( 'lists' ), $id, $account ), ARRAY_A );
	check_db();
	return $row ?: null;
}

/** Resource rights only; capability policy remains an independent, deny-by-default gate. */
function rights( array $list, int $user ) : \stdClass {
	$names = array( 'mayRead', 'mayWrite', 'mayAdmin' );
	$result = (object) array_fill_keys( $names, false );
	$account = (string) ( $list['account_id'] ?? '' );
	if ( $user <= 0 || ! user_can( $user, 'read' ) || ! live_account( $account ) ) { return $result; }
	if ( operator( $account, $user ) ) { return (object) array_fill_keys( $names, true ); }
	$result->mayRead = null !== \Axismundi\Jmap\resolve_account_actor( $account, $user );
	$shares = json_decode( (string) ( $list['shares_json'] ?? '{}' ), false, 32, JSON_THROW_ON_ERROR );
	if ( ! $shares instanceof \stdClass || ! get_object_vars( $shares ) ) { return $result; }
	// Session projection reaches here: until the Principal directory is ready, shared grants are withheld
	// (fail closed) rather than failing the whole Session.
	if ( ! \Axismundi\Jmap\Principals\ready() ) { return $result; }
	foreach ( $shares as $id => $grant ) {
		if ( ! $grant instanceof \stdClass || true !== ( $grant->mayRead ?? false ) ) { continue; }
		$principal = get_principal_row( (string) $id );
		$target = \Axismundi\Jmap\account_id_for_actor( (int) ( $principal['actor_id'] ?? 0 ) );
		if ( null === $target || ! live_account( $target ) || ! \Axismundi\Jmap\account_is_personal( \Axismundi\Jmap\account_actor( $target ), $user ) ) { continue; }
		foreach ( $names as $name ) { $result->{$name} = $result->{$name} || true === ( $grant->{$name} ?? false ); }
	}
	return $result;
}

function visible_lists( string $account, int $user ) : array {
	global $wpdb;
	if ( $user <= 0 || ! live_account( $account ) ) { return array(); }
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE account_id=%s ORDER BY id', table( 'lists' ), $account ), ARRAY_A );
	check_db();
	return array_values( array_filter( $rows, static fn( array $row ) : bool => rights( $row, $user )->mayRead ) );
}

/** No implicit provisioning. Caller must commit()/rollback(); nested transactions are unsupported. */
function begin( string $account, string ...$other_accounts ) : void {
	global $wpdb;
	$accounts = array_unique( array( $account, ...$other_accounts ) );
	// Opposite-direction copies must acquire both account locks in the same order.
	sort( $accounts, SORT_STRING );
	checked_write( $wpdb->query( 'START TRANSACTION' ) );
	try {
		foreach ( $accounts as $account ) {
			// Serialize capability-policy revocation with data access without reading Actors storage.
			$actor = \Axismundi\Jmap\account_actor( $account );
			if ( ! $actor ) { throw new \RuntimeException( 'JMAP Account is unavailable.' ); }
			$policy_lock = $wpdb->get_var( $wpdb->prepare( 'SELECT actor_id FROM %i WHERE actor_id=%d FOR UPDATE', \Axismundi\Jmap\accounts_table(), $actor->get_identity_id() ) );
			check_db();
			if ( null === $policy_lock ) { throw new \RuntimeException( 'JMAP Account is unavailable.' ); }
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT revision,acl_revision FROM %i WHERE account_id=%s FOR UPDATE', table( 'accounts' ), $account ), ARRAY_A );
			check_db();
			if ( ! $row ) { throw new \RuntimeException( 'Todo Account has not been enabled.' ); }
		}
	} catch ( \Throwable $error ) {
		rollback();
		throw $error;
	}
}

function commit() : void { global $wpdb; checked_write( $wpdb->query( 'COMMIT' ) ); }
function rollback() : void { global $wpdb; checked_write( $wpdb->query( 'ROLLBACK' ) ); }

function read_counter( string $account, string $column ) : int {
	global $wpdb;
	if ( ! in_array( $column, array( 'revision', 'acl_revision' ), true ) ) { throw new \InvalidArgumentException( 'Unknown clock.' ); }
	$value = $wpdb->get_var( $wpdb->prepare( 'SELECT %i FROM %i WHERE account_id=%s', $column, table( 'accounts' ), $account ) );
	check_db();
	return null === $value ? 0 : (int) $value;
}

function read_clock( string $account ) : int { return read_counter( $account, 'revision' ); }
function read_acl_revision( string $account ) : int { return read_counter( $account, 'acl_revision' ); }

/** Call inside begin(account), only for share-map or subscription changes. */
function bump_acl_revision( string $account ) : int {
	global $wpdb;
	if ( 1 !== checked_write( $wpdb->query( $wpdb->prepare( 'UPDATE %i SET acl_revision=acl_revision+1 WHERE account_id=%s', table( 'accounts' ), $account ) ) ) ) {
		throw new \RuntimeException( 'Todo Account clock is missing.' );
	}
	return read_acl_revision( $account );
}

/** Call inside begin(account); data writes and change logging share the transaction. */
function record_change( string $account, string $type, string $id, string $operation ) : int {
	global $wpdb;
	if ( '' === $type || strlen( $type ) > 64 || '' === $id || strlen( $id ) > 64 || ! in_array( $operation, array( 'create', 'update', 'destroy' ), true ) ) {
		throw new \InvalidArgumentException( 'Invalid Todo change.' );
	}
	if ( 1 !== checked_write( $wpdb->query( $wpdb->prepare( 'UPDATE %i SET revision=revision+1 WHERE account_id=%s', table( 'accounts' ), $account ) ) ) ) {
		throw new \RuntimeException( 'Todo Account clock is missing.' );
	}
	$revision = read_clock( $account );
	checked_write( $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (account_id,revision,type,object_id,operation) VALUES (%s,%d,%s,%s,%s)', table( 'changes' ), $account, $revision, $type, $id, $operation ) ) );
	return $revision;
}
