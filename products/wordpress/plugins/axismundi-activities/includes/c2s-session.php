<?php
/** Axismundi's authenticated discovery of local ActivityPub submission endpoints. */
defined( 'ABSPATH' ) || exit;

const AXISMUNDI_AP_SESSION_CONTEXT = 'https://jiwoon-kim.github.io/axismundi/schemas/activitypub/session/1.jsonld';
const AXISMUNDI_AP_SESSION_CAPABILITY = 'https://jiwoon-kim.github.io/axismundi/schemas/activitypub/session#core';

/** The same outbox grants authorize both Session representations. */
function axismundi_act_c2s_session_actors() {
	$user_id = get_current_user_id();
	if ( $user_id <= 0 ) {
		return new WP_Error( 'ax_c2s_authentication', 'Authentication is required.', array( 'status' => 401 ) );
	}
	if ( ! function_exists( 'axismundi_actors_account_access_ready' ) || ! axismundi_actors_account_access_ready() ) {
		return new WP_Error( 'ax_c2s_session_unavailable', 'Actor discovery is unavailable.', array( 'status' => 503 ) );
	}
	$actors = array();
	foreach ( axismundi_actors_workspace_options( $user_id ) as $actor ) {
		if ( true !== axismundi_act_outbox_authorize( $user_id, $actor ) ) {
			continue;
		}
		$actors[] = $actor;
	}
	return $actors;
}

/** In-process projection for the old client, independent of browser selection. */
function axismundi_act_c2s_session() {
	$actors = axismundi_act_c2s_session_actors();
	return is_wp_error( $actors ) ? $actors : array(
		'actors' => array_map( static fn ( Axismundi_Actor $actor ) => array( 'id' => $actor->get_uri() ), $actors ),
	);
}

function axismundi_act_c2s_session_v1() {
	$actors = axismundi_act_c2s_session_actors();
	if ( is_wp_error( $actors ) ) { return $actors; }
	$user = wp_get_current_user();
	$core = AXISMUNDI_AP_SESSION_CAPABILITY;
	$accounts = array();
	foreach ( $actors as $actor ) {
		$uri = $actor->get_uri();
		if ( $uri !== axismundi_ap_rest_url( '/actors/' . $actor->get_uuid() ) ) { continue; }
		$accounts[ $uri ] = array(
			'name'                => $actor->get_display_name(),
			'isPersonal'          => $user->ID === $actor->get_personal_owner_user_id(),
			'isReadOnly'          => false,
			'accountCapabilities' => (object) array( $core => (object) array() ),
		);
	}
	ksort( $accounts, SORT_STRING );
	$primary = array_key_first( $accounts );
	foreach ( $accounts as $uri => $account ) {
		if ( $account['isPersonal'] ) {
			$primary = $uri;
			break;
		}
	}
	$document = array(
		'@context'        => AXISMUNDI_AP_SESSION_CONTEXT,
		'type'            => 'Session',
		'capabilities'    => (object) array( $core => (object) array() ),
		'accounts'        => (object) $accounts,
		'primaryAccounts' => (object) ( null === $primary ? array() : array( $core => $primary ) ),
		'username'        => $user->user_login,
	);
	// NON-STANDARD: explicit opt-in to collection member projections.
	if ( function_exists( 'axismundi_op_follow_item_projection' ) ) {
		$document['capabilities']->{'https://jiwoon-kim.github.io/axismundi/schemas/activitypub/session#collectionItemProperties'} = (object) array( 'maxProperties' => 24 );
	}
	$document['state'] = hash( 'sha256', wp_json_encode( $document ) );
	return new WP_REST_Response( $document, 200, array(
		'Content-Type'  => 'application/ld+json',
		'Cache-Control' => 'private, no-store',
	) );
}

add_action( 'rest_api_init', static function () : void {
	register_rest_route( AXISMUNDI_AP_API_NAMESPACE, '/session', array(
		'methods'             => WP_REST_Server::READABLE,
		'permission_callback' => 'axismundi_act_c2s_transport_permission',
		'callback'            => 'axismundi_act_c2s_session_v1',
	) );
	register_rest_route( 'axismundi/v1', '/users/me', array(
		'methods'             => WP_REST_Server::READABLE,
		'permission_callback' => 'axismundi_act_c2s_transport_permission',
		'callback'            => static function () {
			$session = axismundi_act_c2s_session();
			if ( is_wp_error( $session ) ) {
				return $session;
			}
			return new WP_REST_Response(
				array(
					'@context' => array(
						'https://www.w3.org/ns/activitystreams',
						array(
							'c2s'             => 'https://github.com/Jiwoon-Kim/axismundi#c2s-',
							'actors'          => array( '@id' => 'c2s:actors', '@container' => '@set' ),
						),
					),
					'type'     => 'c2s:Session',
					'url'      => rest_url( 'axismundi/v1/users/me' ),
					'actors'   => $session['actors'],
				),
				200,
				array(
					'Content-Type'  => 'application/ld+json; profile="https://www.w3.org/ns/activitystreams"',
					'Cache-Control' => 'private, no-store',
				)
			);
		},
	) );
} );

/** Match the discovery URL before a rewrite or REST dispatch can consume it. */
add_action( 'parse_request', static function () : void {
	$path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
	$expected = wp_parse_url( home_url( '/.well-known/activitypub' ), PHP_URL_PATH );
	if ( ! is_string( $path ) || untrailingslashit( $path ) !== $expected ) { return; }
	$method = strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) );
	nocache_headers();
	if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
		status_header( 405 );
		header( 'Allow: GET, HEAD' );
		exit;
	}
	wp_safe_redirect( axismundi_ap_api_url( '/session' ), 307 );
	exit;
}, 0 );
