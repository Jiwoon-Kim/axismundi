<?php
/** EventSource state, ACL projection and real HTTP framing in local wp-env. */
defined( 'ABSPATH' ) || exit( 1 );
if ( 'local' !== wp_get_environment_type() ) { exit( 1 ); }
require_once ABSPATH . 'wp-admin/includes/user.php';

use Axismundi\Jmap\TodoPoc;
use function Axismundi\Jmap\Http\{event_source_states, event_source_delta, event_source_acquire_slots, event_source_release_slots};

global $wpdb;
$users = array();
$actors = array();
$original = get_current_user_id();
$check = static function ( bool $ok, string $label ): void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	echo "PASS $label\n";
};
try {
	$accounts = array();
	foreach ( array( 'administrator', 'subscriber', 'subscriber' ) as $role ) {
		$user = wp_insert_user( array( 'user_login' => 'axsse' . bin2hex( random_bytes( 5 ) ), 'user_pass' => wp_generate_password(), 'role' => $role ) );
		if ( is_wp_error( $user ) ) { throw new RuntimeException( $user->get_error_message() ); }
		$users[] = $user;
		$id = axismundi_actors_get_for_user( $user )->get_identity_id();
		$actors[] = $id;
		$accounts[] = \Axismundi\Jmap\account_id_for_actor( (int) $id );
	}
	[ $admin, $owner, $peer ] = $users;
	[ , $account, $other ] = $accounts;
	wp_set_current_user( $admin );
	$check( true === TodoPoc\enable_account( $account ) && true === TodoPoc\enable_account( $other ), 'two independent Todo Accounts provisioned' );
	wp_set_current_user( $owner );
	$before = event_source_states( $owner, array( 'TodoList' ) );
	$check( isset( $before[$account]['TodoList'] ) && ! isset( $before[$other], $before[$account]['Todo'] ), 'snapshot excludes inaccessible Accounts and unrequested types' );
	$wire = wp_json_encode( array( 'using' => array( \Axismundi\Jmap\CORE, TodoPoc\CAPABILITY ), 'methodCalls' => array(
		array( 'TodoList/set', array( 'accountId' => $account, 'create' => array( 'sse' => array( 'name' => 'SSE audit' ) ) ), 'c' ),
		array( 'TodoList/get', array( 'accountId' => $account ), 'g' ),
	) ) );
	$response = \Axismundi\Jmap\server()->execute( $wire, \Axismundi\Jmap\Http\session_transport() );
	$after = event_source_states( $owner, array( 'TodoList' ) );
	$check( $after === event_source_delta( $before, $after ) && $after[$account]['TodoList'] === ( $response->methodResponses[1][1]->state ?? '' ), 'committed change emits the new TodoList/get state' );

	$origin = rtrim( getenv( 'AX_JMAP_HTTP_ORIGIN' ) ?: home_url(), '/' );
	$host = wp_parse_url( home_url(), PHP_URL_HOST );
	$port = wp_parse_url( home_url(), PHP_URL_PORT );
	$host .= $port ? ':' . $port : '';
	$expires = time() + 600;
	$token = WP_Session_Tokens::get_instance( $owner )->create( $expires );
	$cookie = wp_generate_auth_cookie( $owner, $expires, 'logged_in', $token );
	$_COOKIE[LOGGED_IN_COOKIE] = $cookie;
	$path = wp_parse_url( rest_url( \Axismundi\Jmap\Http\REST_NAMESPACE . '/eventsource' ), PHP_URL_PATH ) . '?types=TodoList&closeafter=state&ping=0';
	$headers = array(
		'Host' => $host, 'Cookie' => LOGGED_IN_COOKIE . '=' . $cookie, 'X-WP-Nonce' => wp_create_nonce( 'wp_rest' ),
	);
	$get = static fn() => wp_remote_get( $origin . $path, array( 'timeout' => 20, 'redirection' => 0, 'headers' => $headers ) );
	$busy = static fn( $r ) => 503 === wp_remote_retrieve_response_code( $r ) && '5' === wp_remote_retrieve_header( $r, 'retry-after' );
	$held = event_source_acquire_slots( $owner );
	try {
		$check( 2 === count( $held ) && $busy( $get() ), 'second stream for the same user gets 503 and Retry-After' );
	} finally { event_source_release_slots( $held ); }
	$held = event_source_acquire_slots( $peer );
	try {
		$check( 2 === count( $held ) && 200 === wp_remote_retrieve_response_code( $get() ), 'different users can stream concurrently' );
		// Occupy the remaining site slots on this DB connection while HTTP uses another.
		$site_slots = array();
		try {
			for ( $i = 1; $i < 4; ++$i ) {
				$slot = preg_replace( '/[0-9]+$/', (string) $i, $held[1] );
				$check( '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $slot ) ), 'site slot ' . $i . ' occupied' );
				$site_slots[] = $slot;
			}
			$check( $busy( $get() ), 'site limit gets 503 and Retry-After' );
		} finally { event_source_release_slots( $site_slots ); }
		$check( 200 === wp_remote_retrieve_response_code( $get() ), 'freed site slot and rejected user slot can be acquired again' );
	} finally { event_source_release_slots( $held ); }
	$r = wp_remote_get( $origin . $path, array( 'timeout' => 20, 'redirection' => 0, 'headers' => $headers ) );
	if ( is_wp_error( $r ) ) { throw new RuntimeException( $r->get_error_message() ); }
	$body = wp_remote_retrieve_body( $r );
	preg_match( '/^event: state\ndata: (.*)$/m', $body, $match );
	preg_match( '/^id: ([a-f0-9]{64})$/m', $body, $event_id );
	$state = json_decode( $match[1] ?? '', true );
	$check( 200 === wp_remote_retrieve_response_code( $r ) && str_starts_with( (string) wp_remote_retrieve_header( $r, 'content-type' ), 'text/event-stream' )
		&& ! empty( $event_id[1] ) && 'StateChange' === ( $state['@type'] ?? null )
		&& $after === ( $state['changed'] ?? null ) && 1 === substr_count( $body, 'event: state' ) && ! str_contains( $body, 'event: ping' ),
		'authenticated HTTP stream sends one filtered StateChange and closes' );
	$denied = wp_remote_get( $origin . $path, array( 'timeout' => 20, 'headers' => array( 'Host' => $host ) ) );
	$check( 401 === wp_remote_retrieve_response_code( $denied ) && ! str_contains( wp_remote_retrieve_body( $denied ), 'event: state' ), 'anonymous stream request exposes no state' );
	$headers['Last-Event-ID'] = $event_id[1];
	$idle = wp_remote_get( $origin . str_replace( 'closeafter=state&ping=0', 'closeafter=no&ping=1', $path ),
		array( 'timeout' => 22, 'redirection' => 0, 'headers' => $headers ) );
	$body = wp_remote_retrieve_body( $idle );
	$check( 200 === wp_remote_retrieve_response_code( $idle ) && str_contains( $body, "event: ping\ndata: {\"interval\":1}" )
		&& ! str_contains( $body, 'event: state' ) && ! str_contains( $body, 'id:' ), 'unchanged reconnect has only pings, with no new event ID' );
} finally {
	global $wpdb;
	wp_set_current_user( $original );
	foreach ( $actors as $id ) {
		$wpdb->delete( TodoPoc\table( 'principals' ), array( 'actor_id' => $id ) );
		foreach ( array( axismundi_actors_managers_table(), axismundi_actors_signing_keys_table(), axismundi_actors_addresses_table(), axismundi_actors_endpoints_table(), axismundi_actors_texts_table(), axismundi_actors_actors_table() ) as $table ) {
			$wpdb->delete( $table, array( 'identity_id' => $id ) );
		}
		$wpdb->delete( axismundi_actors_identities_table(), array( 'id' => $id ) );
	}
	foreach ( $users as $user ) { wp_delete_user( $user ); }
}
