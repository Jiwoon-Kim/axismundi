<?php
/** Authenticated JMAP Session and API. */
namespace Axismundi\Jmap\Http;
defined( 'ABSPATH' ) || exit;

/**
 * Every JMAP transport URL lives under this one namespace: its root is apiUrl, and Session,
 * upload, download and EventSource live beneath it. The Session route reserves
 * the edit context for a future WordPress management representation.
 */
const REST_NAMESPACE = 'axismundi/jmap/v1';
const SESSION_ROUTE = '/users/session';

function permission( \WP_REST_Request $request ) {
	// A request with no authenticated principal is told to authenticate (401), not that it is
	// refused (403): a client that followed SRV and /.well-known/jmap here must read this as a
	// prompt to sign in, and a 403 says credentials would not help.
	// NON-STANDARD: RFC 9110 requires WWW-Authenticate on a 401. WordPress core sends none on any
	// REST route, and a Basic challenge would make a browser raise its own login dialog for the
	// site's same-origin requests, so this follows core and leaves the header out.
	if ( ! is_user_logged_in() ) {
		return new \WP_Error( 'ax_jmap_unauthenticated', 'Authentication required.', array( 'status' => 401 ) );
	}
	$nonce = sanitize_text_field( (string) $request->get_header( 'X-WP-Nonce' ) );
	$query = $request->get_query_params();
	// Core accepts a query nonce for ordinary authenticated browser download links.
	if ( '' === $nonce && isset( $query['_wpnonce'] ) && is_string( $query['_wpnonce'] ) ) {
		$nonce = sanitize_text_field( $query['_wpnonce'] );
	}
	if ( ! current_user_can( 'read' ) || ( ! rest_get_authenticated_app_password()
		&& ! wp_verify_nonce( $nonce, 'wp_rest' ) ) ) {
		// Authenticated, but by a cookie without a REST nonce or without the read capability.
		return new \WP_Error( 'ax_jmap_forbidden', 'This request is not permitted.', array( 'status' => 403 ) );
	}
	return true;
}

function dispatch( \WP_REST_Request $request ) {
	try { return rest_ensure_response( \Axismundi\Jmap\server()->execute( $request->get_body(), session_transport() ) ); }
	catch ( \Axismundi\Jmap\RequestError $error ) {
		return new \WP_REST_Response( $error->problem(), $error->status, array( 'Content-Type' => 'application/problem+json' ) );
	}
	catch ( \Throwable $error ) {
		error_log( 'JMAP REST server failure: ' . get_class( $error ) );
		return new \WP_Error( 'ax_jmap_server_failed', 'Server failed.', array( 'status' => 500 ) );
	}
}

function session_transport() : \stdClass {
	$base = rest_url( REST_NAMESPACE . '/' );
	$query_separator = str_contains( $base, '?' ) ? '&' : '?';
	return (object) array(
		'apiUrl' => untrailingslashit( $base ),
		'uploadUrl' => $base . 'upload/{accountId}',
		'downloadUrl' => $base . 'download/{accountId}/{blobId}' . $query_separator . 'name={name}&type={type}',
		'eventSourceUrl' => $base . 'eventsource?types={types}&closeafter={closeafter}&ping={ping}',
	);
}

function session( \WP_REST_Request $request ) {
	$context = $request->get_query_params()['context'] ?? 'view';
	if ( 'edit' === $context ) {
		return new \WP_Error( 'rest_forbidden_context', 'Edit context is not available.', array( 'status' => 403 ) );
	}
	if ( 'view' !== $context ) {
		return new \WP_Error( 'rest_invalid_param', 'Invalid Session context.', array( 'status' => 400 ) );
	}
	try { return new \WP_REST_Response( \Axismundi\Jmap\server()->session( session_transport() ) ); }
	catch ( \Throwable $error ) {
		error_log( 'JMAP Session unavailable: ' . get_class( $error ) );
		return new \WP_Error( 'ax_jmap_session_unavailable', 'Session configuration is unavailable; HTTPS is required outside local development.', array( 'status' => 503 ) );
	}
}

function legacy_session_redirect( \WP_REST_Request $request ) : \WP_REST_Response {
	$query = $request->get_query_params();
	unset( $query['rest_route'] ); // Keep the canonical route on plain permalink sites.
	$location = rest_url( REST_NAMESPACE . SESSION_ROUTE );
	if ( $query ) {
		$location .= ( str_contains( $location, '?' ) ? '&' : '?' ) . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
	}
	return new \WP_REST_Response( null, 308, array( 'Location' => $location ) );
}

// WordPress validates JSON parameters before the route callback can reject the envelope.
add_filter( 'rest_pre_dispatch', function ( $result, $server, $request ) {
	if ( null !== $result || 'POST' !== $request->get_method()
		|| '/' . REST_NAMESPACE !== $request->get_route() ) {
		return $result;
	}
	try { json_decode( $request->get_body(), false, 512, JSON_THROW_ON_ERROR ); }
	catch ( \JsonException $error ) {
		$allowed = permission( $request );
		if ( true !== $allowed ) { return $allowed; }
		$problem = new \Axismundi\Jmap\RequestError( 'notJSON', 400, 'Request is not valid JSON.' );
		return new \WP_REST_Response( $problem->problem(), $problem->status, array( 'Content-Type' => 'application/problem+json' ) );
	}
	return $result;
}, 10, 3 );

add_filter( 'rest_post_dispatch', function ( $response, $server, $request ) {
	if ( preg_match( '#^/' . preg_quote( REST_NAMESPACE, '#' ) . '(?:/|$)#i', $request->get_route() ) ) {
		$response = rest_ensure_response( $response );
		$response->header( 'Cache-Control', 'private, no-store' );
		$response->header( 'Vary', 'Authorization, Cookie' );
	}
	return $response;
}, 10, 3 );

add_action( 'rest_api_init', function () {
	$session = array( 'methods' => 'GET', 'permission_callback' => __NAMESPACE__ . '\\permission', 'callback' => __NAMESPACE__ . '\\session' );
	register_rest_route( REST_NAMESPACE, SESSION_ROUTE, $session );
	register_rest_route( REST_NAMESPACE, '/session', array(
		'methods' => 'GET,HEAD', 'permission_callback' => '__return_true', 'callback' => __NAMESPACE__ . '\\legacy_session_redirect',
	) );
	/*
	 * The method batch is the namespace path itself, because JMAP advertises a single apiUrl.
	 * Core has the same shape: /batch/v1 is a namespace root that accepts a POST envelope of
	 * requests and answers with an envelope of responses. Unlike batch/v1, this root also keeps
	 * core's GET namespace index; RFC 8620 defines no GET on apiUrl, so the two do not collide.
	 * register_rest_route() cannot express a root route: it builds the full route as
	 * '/' . $namespace . '/' . trim( $route, '/' ), so an empty route still yields a trailing
	 * slash and POST would land on /axismundi/jmap/v1/ instead. Registering on the server merges
	 * our POST handler onto the same route key core uses for its GET namespace index, so
	 * discovery keeps working on the same path. Measured, not assumed: see audit-http-transport.
	 */
	rest_get_server()->register_route( REST_NAMESPACE, '/' . REST_NAMESPACE, array(
		array(
			'methods' => 'POST',
			'permission_callback' => __NAMESPACE__ . '\\permission',
			'callback' => __NAMESPACE__ . '\\dispatch',
		),
	) );
} );

/** Exact discovery-path interception works without a rewrite flush or protocol URL relocation. */
add_action( 'parse_request', function ( \WP $wp ) : void {
	$path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
	$expected = wp_parse_url( home_url( '/.well-known/jmap' ), PHP_URL_PATH );
	if ( ! is_string( $path ) || untrailingslashit( $path ) !== $expected ) { return; }
	$method = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) );
	nocache_headers();
	if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
		status_header( 405 ); header( 'Allow: GET, HEAD' ); exit;
	}
	wp_safe_redirect( rest_url( REST_NAMESPACE . SESSION_ROUTE ), 302 );
	exit;

}, 0 );
