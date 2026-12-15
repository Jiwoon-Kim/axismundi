<?php
/** Bounded RFC 8620 EventSource over the authenticated REST transport. */
namespace Axismundi\Jmap\Http;

use Axismundi\Jmap\TodoPoc;
use function Axismundi\Jmap\server;

defined( 'ABSPATH' ) || exit;

const EVENT_SOURCE_OPTION = 'ax_jmap_event_source_enabled';

function event_source_options( array $query ) : ?array {
	$types = $query['types'] ?? null;
	$close = $query['closeafter'] ?? null;
	$ping = $query['ping'] ?? null;
	if ( ! is_string( $types ) || strlen( $types ) > 512
		|| ( '*' !== $types && ! preg_match( '/\A[A-Za-z][A-Za-z0-9]*(?:,[A-Za-z][A-Za-z0-9]*)*\z/D', $types ) )
		|| ! in_array( $close, array( 'state', 'no' ), true )
		|| ! is_string( $ping ) || ! preg_match( '/\A[0-9]{1,10}\z/D', $ping ) ) {
		return null;
	}
	return array( '*' === $types ? null : explode( ',', $types ), 'state' === $close, min( 300, (int) $ping ) );
}

/** Only publish tokens from the same per-user authorization and state readers as /get. */
function event_source_states( int $user, ?array $types ) : array {
	$states = array();
	$principals = null;
	foreach ( get_object_vars( server()->accounts()->accounts ) as $id => $account ) {
		$caps = $account->accountCapabilities;
		foreach ( array( 'Todo' => TodoPoc\CAPABILITY, 'TodoList' => TodoPoc\CAPABILITY, 'Principal' => \Axismundi\Jmap\Principals\CAPABILITY ) as $type => $capability ) {
			if ( ! isset( $caps->{$capability} ) || ( null !== $types && ! in_array( $type, $types, true ) ) ) { continue; }
			if ( 'Principal' === $type ) {
				$principals ??= \Axismundi\Jmap\Principals\objects( $user );
				$states[$id][$type] = \Axismundi\Jmap\Principals\state( $id, $user, $principals );
			} else {
				$states[$id][$type] = TodoPoc\state( $id, $type, $user );
			}
		}
	}
	ksort( $states, SORT_STRING );
	return $states;
}

function event_source_delta( array $before, array $current ) : array {
	$changed = array();
	foreach ( $current as $id => $states ) {
		foreach ( $states as $type => $token ) {
			if ( $token !== ( $before[$id][$type] ?? null ) ) { $changed[$id][$type] = $token; }
		}
	}
	return $changed;
}

/** Event IDs expose no account or state data and are scoped to the authenticated user. */
function event_source_id( int $user, array $states ) : string {
	return hash_hmac( 'sha256', $user . ':' . wp_json_encode( $states ), wp_salt( 'auth' ) );
}

function event_source( \WP_REST_Request $request ) {
	if ( ! apply_filters( 'axismundi_jmap_event_source_enabled', '1' === (string) get_option( EVENT_SOURCE_OPTION, '0' ) ) ) {
		return new \WP_REST_Response( null, 204 );
	}
	$options = event_source_options( $request->get_query_params() );
	if ( null === $options ) {
		return new \WP_Error( 'ax_jmap_event_source_options', 'Invalid EventSource parameters.', array( 'status' => 400 ) );
	}
	return new \WP_REST_Response( null, 200 );
}

add_action( 'rest_api_init', static function () : void {
	register_rest_route( REST_NAMESPACE, '/eventsource', array(
		'methods' => 'GET', 'permission_callback' => __NAMESPACE__ . '\\permission', 'callback' => __NAMESPACE__ . '\\event_source',
	) );
} );

function event_source_release_slots( array $slots ) : void {
	global $wpdb;
	foreach ( array_reverse( $slots ) as $slot ) {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $slot ) );
	}
}

function event_source_acquire_slots( int $user ) : array {
	global $wpdb;
	$prefix = 'ax-jmap-sse-' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->prefix ), 0, 24 );
	$limit = max( 1, min( 32, (int) apply_filters( 'axismundi_jmap_event_source_site_limit', 4 ) ) );
	$own = $prefix . ':u' . $user;
	if ( $user <= 0 || '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $own ) ) ) {
		return array();
	}
	$acquired = false;
	try {
		for ( $i = 0; $i < $limit; ++$i ) {
			$slot = $prefix . ':s' . $i;
			if ( '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $slot ) ) ) {
				$acquired = true;
				return array( $own, $slot );
			}
		}
		return array();
	} finally {
		if ( ! $acquired ) { event_source_release_slots( array( $own ) ); }
	}
}

function event_source_headers() : void {
	header( 'Content-Type: text/event-stream; charset=UTF-8' );
	header( 'X-Accel-Buffering: no' );
}

function event_source_retry() : void {
	event_source_headers();
	echo 'retry: ' . absint( wp_rand( 5000, 15000 ) ) . "\n\n";
}

add_filter( 'rest_pre_serve_request', static function ( $served, $response, $request ) {
	if ( $served || '/' . REST_NAMESPACE . '/eventsource' !== $request->get_route()
		|| 'GET' !== $request->get_method() || 200 !== $response->get_status() ) {
		return $served;
	}
	$user = get_current_user_id();
	$slots = array();
	$started = false;
	$previous_abort = ignore_user_abort( true );
	try {
		$slots = event_source_acquire_slots( $user );
		if ( ! $slots ) {
			// Sample saturation logs without adding another database operation.
			if ( 1 === wp_rand( 1, 128 ) ) { error_log( 'JMAP EventSource slots are busy.' ); }
			event_source_retry();
			return true;
		}
		[ $types, $close, $ping ] = event_source_options( $request->get_query_params() );
		$current = event_source_states( $user, $types );
		$last_id = $request->get_header( 'Last-Event-ID' );
		$seen = hash_equals( event_source_id( $user, $current ), (string) $last_id ) ? $current : array();
		event_source_headers();
		// The type and event ID below are fixed tokens; payloads are single JSON lines.
		echo "retry: 3000\n\n";
		$started = true;
		wp_ob_end_flush_all();
		flush();
		$deadline = microtime( true ) + 12;
		$last_event = microtime( true );
		while ( ! connection_aborted() && microtime( true ) < $deadline ) {
			$changed = event_source_delta( $seen, $current );
			if ( $changed ) {
				echo 'id: ' . esc_html( event_source_id( $user, $current ) ) . "\nevent: state\ndata: ";
				echo wp_json_encode( array( '@type' => 'StateChange', 'changed' => $changed ) ) . "\n\n";
				flush();
				if ( $close ) { break; }
				$last_event = microtime( true );
			} elseif ( $ping && microtime( true ) - $last_event >= $ping ) {
				echo "event: ping\ndata: " . wp_json_encode( array( 'interval' => $ping ) ) . "\n\n";
				flush();
				$last_event = microtime( true );
			}
			$seen = $current;
			sleep( 1 );
			if ( connection_aborted() || microtime( true ) >= $deadline ) { break; }
			$current = event_source_states( $user, $types );
		}
	} catch ( \Throwable $error ) {
		error_log( 'JMAP EventSource failed: ' . get_class( $error ) );
		if ( ! $started && ! headers_sent() ) { event_source_retry(); }
	} finally {
		event_source_release_slots( $slots );
		ignore_user_abort( $previous_abort );
	}
	return true;
}, 10, 3 );
