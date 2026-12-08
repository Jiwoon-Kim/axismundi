<?php
/**
 * C2S proxyUrl: read one ActivityStreams id as a named local Actor.
 *
 * Contract: axismundi-activities/docs/BRIEF-REMOTE-OBJECT-FETCH.md, "0.2.1 개정".
 * The proxy relays a document; the client owns its presentation. A remote document is
 * sent back byte for byte, never wrapped, sanitized or re-encoded. Nothing is stored:
 * no object cache, no ledger row, no collection page. This plugin never reads a
 * private key; a transport plugin may sign the outgoing GET through a filter.
 */
defined( 'ABSPATH' ) || exit;

/** Origin bytes the REST server must send as they are. */
final class Axismundi_Op_Proxy_Body {
	public function __construct( public readonly string $bytes ) {}
}

/**
 * The Actor a proxied local read is performed as, for the duration of that read.
 *
 * Collection providers that gate disclosure on the reading Actor (for example `liked`)
 * consult this instead of guessing from the WordPress principal, who may operate several
 * Actors. Outside a proxied read it is null.
 */
function axismundi_op_proxy_viewer( ?Axismundi_Actor $set = null, bool $clear = false ) : ?Axismundi_Actor {
	static $viewer = null;
	if ( $clear ) {
		$viewer = null;
	} elseif ( null !== $set ) {
		$viewer = $set;
	}
	return $viewer;
}

/** One proxy endpoint per Actor: the path names whose authority the read uses. */
function axismundi_op_proxy_url( Axismundi_Actor $actor ) : string {
	return axismundi_ap_api_url( '/proxy/' . $actor->get_uuid() );
}

function axismundi_op_proxy_error( string $code, string $message, int $status, array $data = array() ) : WP_Error {
	return new WP_Error( $code, $message, array_merge( $data, array( 'status' => $status ) ) );
}

/** Authenticate the principal, then require it may act as the Actor in the path. */
function axismundi_op_proxy_actor( WP_REST_Request $request ) {
	$user = axismundi_op_application_read_user( $request );
	if ( is_wp_error( $user ) ) {
		return $user;
	}
	$actor = axismundi_actors_get_by_uuid( strtolower( (string) ( $request->get_url_params()['uuid'] ?? '' ) ) );
	if ( ! $actor instanceof Axismundi_Actor || ! $actor->is_local() || ! axismundi_actors_can_act_as( $actor, $user ) ) {
		return axismundi_op_proxy_error( 'ax_op_proxy_actor_forbidden', 'The principal cannot use this Actor.', 403 );
	}
	return $actor;
}

function axismundi_op_proxy_permission( WP_REST_Request $request ) {
	$actor = axismundi_op_proxy_actor( $request );
	return is_wp_error( $actor ) ? $actor : true;
}

/**
 * Ids on this site's own host are answered locally and never over the network.
 *
 * Returns the path below the ActivityPub namespace, '' for another id on this host
 * (for example an Article's `?p=` id), or null for a remote id.
 */
function axismundi_op_proxy_local_path( string $id ) : ?string {
	$base = trailingslashit( axismundi_ap_rest_url( '' ) );
	if ( str_starts_with( $id, $base ) ) {
		return substr( $id, strlen( $base ) );
	}
	$home = wp_parse_url( home_url( '/' ) );
	$url  = wp_parse_url( $id );
	$same = is_array( $home ) && is_array( $url )
		&& strtolower( (string) ( $home['host'] ?? '' ) ) === strtolower( (string) ( $url['host'] ?? '' ) );
	return $same ? '' : null;
}

/**
 * An ActivityStreams document, not merely JSON with the right id: it names a type, and it
 * either references the AS2 context or arrived as application/activity+json, where AS2
 * Core says the normative context applies. Extension types are not restricted.
 */
function axismundi_op_proxy_is_as2( $document, bool $as2_media ) : bool {
	if ( ! is_array( $document ) || array_is_list( $document ) ) {
		return false;
	}
	$types = (array) ( $document['type'] ?? array() );
	if ( ! $types || array_filter( $types, static fn ( $type ) : bool => ! is_string( $type ) || '' === $type ) ) {
		return false;
	}
	foreach ( (array) ( $document['@context'] ?? array() ) as $context ) {
		if ( is_string( $context ) && in_array( rtrim( $context, '#' ), array( 'https://www.w3.org/ns/activitystreams', 'http://www.w3.org/ns/activitystreams' ), true ) ) {
			return true;
		}
	}
	return $as2_media;
}

/** @return 'resource'|'tombstone'|'refusal'|'invalid' */
function axismundi_op_proxy_classify( int $status, $document, string $id, bool $as2_media = true ) : string {
	$valid = axismundi_op_proxy_is_as2( $document, $as2_media ) && ( $document['id'] ?? null ) === $id;
	if ( $status >= 200 && $status < 300 ) {
		return $valid ? 'resource' : 'invalid';
	}
	if ( 410 === $status && $valid && in_array( 'Tombstone', (array) ( $document['type'] ?? array() ), true ) ) {
		return 'tombstone';
	}
	return in_array( $status, array( 401, 403, 404, 410 ), true ) ? 'refusal' : 'invalid';
}

function axismundi_op_proxy_document( string $bytes, int $status ) : WP_REST_Response {
	$response = new WP_REST_Response( new Axismundi_Op_Proxy_Body( $bytes ), $status );
	$response->header( 'Content-Type', 'application/activity+json' );
	$response->header( 'Cache-Control', 'private, no-store' );
	return $response;
}

/** Turn a validated status and document into the proxy's answer. */
function axismundi_op_proxy_answer( int $status, $document, string $bytes, string $id, string $source, bool $as2_media = true ) {
	switch ( axismundi_op_proxy_classify( $status, $document, $id, $as2_media ) ) {
		case 'resource':
		case 'tombstone':
			return axismundi_op_proxy_document( $bytes, $status );
		case 'refusal':
			// The answer to whoever asked, not a copy of something older.
			return axismundi_op_proxy_error( 'ax_op_proxy_refused', 'The ' . $source . ' did not provide this resource.', $status, array( 'origin_status' => $status ) );
		default:
			return axismundi_op_proxy_error( 'ax_op_proxy_invalid', 'The ' . $source . ' response is not this ActivityStreams resource.', 502, array( 'origin_status' => $status ) );
	}
}

/** Encode a locally assembled document once; a local answer has no origin bytes to keep. */
function axismundi_op_proxy_local_answer( int $status, $document, string $id ) {
	if ( is_array( $document ) && ! isset( $document['@context'] ) ) {
		$document = array( '@context' => 'https://www.w3.org/ns/activitystreams' ) + $document;
	}
	$bytes = is_array( $document ) ? (string) wp_json_encode( $document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) : '';
	return axismundi_op_proxy_answer( $status, $document, $bytes, $id, 'local server' );
}

function axismundi_op_proxy_status_of( $document ) : int {
	if ( is_wp_error( $document ) ) {
		return (int) ( $document->get_error_data()['status'] ?? 404 );
	}
	return in_array( 'Tombstone', (array) ( $document['type'] ?? array() ), true ) ? 410 : 200;
}

/**
 * A local Activity the viewer may read: the public snapshot, or for an author or an
 * addressed Actor the ledger record. Anyone else gets the same answer as a missing one.
 */
function axismundi_op_proxy_read_local_activity( string $id, Axismundi_Actor $viewer ) {
	$public = axismundi_op_read_activity_jsonld( $id );
	if ( ! is_wp_error( $public ) ) {
		return $public;
	}
	$missing = axismundi_op_proxy_error( 'ax_op_proxy_refused', 'The local server did not provide this resource.', 404 );
	if ( ! function_exists( 'axismundi_act_get' ) ) {
		return $missing;
	}
	$activity = axismundi_act_get( $id );
	if ( ! $activity instanceof Axismundi_Activity || null === $activity->get_local_uuid() || $activity->get_uri() !== $id ) {
		return $missing;
	}
	$payload = $activity->get_payload();
	$author  = $activity->get_actor_uri();
	if ( ! is_array( $payload ) || ! axismundi_op_application_actor_can_read( $payload, $author, $viewer ) ) {
		return $missing;
	}
	// Embedded documents never show blind recipients; the sender alone sees its own top level.
	return axismundi_op_read_document_addresses( $payload, $viewer->get_uri() === $author );
}

/**
 * A C2S local Object from its own store, as `objects/{uuid}` answers it, widened only
 * for an author or an addressed viewer. A deleted Object becomes its Tombstone (410)
 * for the same readers; anyone else gets the answer a missing Object gets.
 */
function axismundi_op_proxy_read_local_object( string $id, string $uuid, Axismundi_Actor $viewer ) {
	$missing = axismundi_op_proxy_error( 'ax_op_proxy_refused', 'The local server did not provide this resource.', 404 );
	$row     = axismundi_op_get_local_object( $id );
	if ( ! $row || strtolower( $uuid ) !== (string) $row['local_uuid'] ) {
		return $missing;
	}
	$deleted = axismundi_op_local_object_is_deleted( $row );
	$basis = (array) $row['document'];
	if ( $deleted ) { $basis = Axismundi_OP_Local_Members::addressing( (int) $row['id'] ); }
	if ( ! empty( $row['publicly_readable'] ) ) {
		// The same public projection `objects/{uuid}` serves.
		$document = axismundi_op_transform_object( new Axismundi_OP_Local_Source( $row ) );
	} elseif ( axismundi_op_application_actor_can_read( $basis, $row['authority_uri'], $viewer, true )
		&& ( 'active' === ( $row['object_status'] ?? '' ) || $deleted ) ) {
		// The public projection refuses a private source; the stored document is the record.
		$document = (array) $row['document'];
	} else {
		return $missing;
	}
	if ( ! is_array( $document ) ) {
		return $missing;
	}
	if ( $deleted ) {
		return $document;
	}
	$blind = $row['authority_uri'] === $viewer->get_uri()
		? array_intersect_key( $basis, array( 'bto' => true, 'bcc' => true ) ) : array();
	return axismundi_op_read_document_addresses( $document + $blind, (bool) $blind );
}

/** A WordPress post by its `?p=` id, exactly as content negotiation serves it: public only. */
function axismundi_op_proxy_read_post( string $id ) {
	$missing = axismundi_op_proxy_error( 'ax_op_proxy_refused', 'The local server did not provide this resource.', 404 );
	$query   = array();
	wp_parse_str( (string) wp_parse_url( $id, PHP_URL_QUERY ), $query );
	$home_path = untrailingslashit( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ) );
	if ( array( 'p' ) !== array_keys( $query ) || ! ctype_digit( (string) $query['p'] )
		|| untrailingslashit( (string) wp_parse_url( $id, PHP_URL_PATH ) ) !== $home_path ) {
		return $missing;
	}
	$post = get_post( (int) $query['p'] );
	if ( ! $post instanceof WP_Post || ! function_exists( 'axismundi_op_post_article_supports' )
		|| ! axismundi_op_post_article_supports( $post ) || ! axismundi_op_post_article_publicly_readable( $post ) ) {
		return $missing;
	}
	$document = axismundi_op_transform_object( $post );
	return is_array( $document ) ? $document : $missing;
}

/** An attachment's Object IRI, not its HTML permalink or file URL. */
function axismundi_op_proxy_read_attachment( string $id, array $query ) {
	$missing = axismundi_op_proxy_error( 'ax_op_proxy_refused', 'The local server did not provide this resource.', 404 );
	$key = $query['attachment_id'] ?? null;
	if ( array( 'attachment_id' ) !== array_keys( $query ) || ! is_string( $key ) || ! ctype_digit( $key ) || (int) $key < 1 ) {
		return $missing;
	}
	$attachment = get_post( (int) $key );
	if ( ! axismundi_op_core_attachment_supports( $attachment ) || $id !== axismundi_op_core_attachment_uri( $attachment )
		|| ! axismundi_op_core_attachment_visible( $attachment ) ) {
		return $missing;
	}
	$document = axismundi_op_transform_object( $attachment );
	return is_array( $document ) && $id === ( $document['id'] ?? null ) ? $document : $missing;
}

/** Dispatch a local GET to the id's own route with the viewer in scope. */
function axismundi_op_proxy_dispatch( string $route, array $query, Axismundi_Actor $viewer ) : array {
	$request = new WP_REST_Request( 'GET', $route );
	$request->set_query_params( $query );
	axismundi_op_proxy_viewer( $viewer );
	try {
		$response = rest_do_request( $request );
	} finally {
		axismundi_op_proxy_viewer( null, true );
	}
	return array( $response->get_status(), $response->is_error() ? null : $response->get_data() );
}

function axismundi_op_proxy_local( string $id, string $path, Axismundi_Actor $viewer ) {
	$route = '/' . AXISMUNDI_AP_ID_NAMESPACE . '/' . (string) strtok( $path, '?' );
	$query = array();
	wp_parse_str( (string) wp_parse_url( $id, PHP_URL_QUERY ), $query );
	// Each id space keeps its own reader, as a direct GET of that id would; the unified
	// Object index is not consulted, so an id is never missed because it was not indexed.
	if ( '' === $path ) {
		$document = array_key_exists( 'attachment_id', $query )
			? axismundi_op_proxy_read_attachment( $id, $query )
			: axismundi_op_proxy_read_post( $id );
		return axismundi_op_proxy_local_answer( axismundi_op_proxy_status_of( $document ), is_wp_error( $document ) ? null : $document, $id );
	}
	if ( preg_match( '#^objects/([0-9a-f-]{36})$#', $path, $match ) ) {
		$document = axismundi_op_proxy_read_local_object( $id, $match[1], $viewer );
		return axismundi_op_proxy_local_answer( axismundi_op_proxy_status_of( $document ), is_wp_error( $document ) ? null : $document, $id );
	}
	if ( preg_match( '#^activities/[0-9a-f-]{36}$#', $path ) ) {
		$document = axismundi_op_proxy_read_local_activity( $id, $viewer );
		return axismundi_op_proxy_local_answer( axismundi_op_proxy_status_of( $document ), is_wp_error( $document ) ? null : $document, $id );
	}
	if ( preg_match( '#^(?:(?:actors|collections)/[0-9a-f-]{36}|actors/[0-9a-f-]{36}/(?:liked|following|followers))(\?.*)?$#', $path ) ) {
		list( $status, $document ) = axismundi_op_proxy_dispatch( $route, $query, $viewer );
		return axismundi_op_proxy_local_answer( $status, $document, $id );
	}
	return axismundi_op_proxy_answer( 404, null, '', $id, 'local server' );
}

/** GET a remote id once, optionally signed by a transport plugin, and relay what came back. */
function axismundi_op_proxy_remote( string $id, Axismundi_Actor $viewer ) {
	if ( 'https' !== strtolower( (string) wp_parse_url( $id, PHP_URL_SCHEME ) ) || ! wp_http_validate_url( $id ) ) {
		return axismundi_op_proxy_error( 'ax_op_proxy_blocked', 'Only public https ActivityStreams ids can be fetched.', 400 );
	}
	$args = array(
		'headers'             => array(
			'Accept' => 'application/activity+json, application/ld+json; profile="https://www.w3.org/ns/activitystreams"',
			'Date'   => gmdate( 'D, d M Y H:i:s T' ),
		),
		'timeout'             => 10,
		'redirection'         => 0,
		'limit_response_size' => MB_IN_BYTES,
		'reject_unsafe_urls'  => true,
	);
	/**
	 * Let a transport plugin sign the GET as the viewing Actor.
	 *
	 * This plugin does not read private keys. Without a signer the GET is anonymous,
	 * which is still correct for public documents.
	 *
	 * @param array           $args   wp_safe_remote_get() arguments.
	 * @param Axismundi_Actor $viewer Actor the read is performed as.
	 * @param string          $id     Requested id.
	 */
	$args     = (array) apply_filters( 'axismundi_op_proxy_request_args', $args, $viewer, $id );
	$response = wp_safe_remote_get( $id, $args );
	if ( is_wp_error( $response ) ) {
		$timeout = false !== stripos( $response->get_error_message(), 'timed out' );
		return axismundi_op_proxy_error( $timeout ? 'ax_op_proxy_timeout' : 'ax_op_proxy_unreachable', 'The origin server could not be reached.', $timeout ? 504 : 502 );
	}
	$status = (int) wp_remote_retrieve_response_code( $response );
	if ( 429 === $status ) {
		$reply = rest_convert_error_to_response( axismundi_op_proxy_error( 'ax_op_proxy_rate_limited', 'The origin server rate limited this request.', 429 ) );
		$retry = wp_remote_retrieve_header( $response, 'retry-after' );
		if ( is_string( $retry ) && preg_match( '/\A[\x20-\x7e]{1,128}\z/D', $retry ) ) {
			$reply->header( 'Retry-After', $retry );
		}
		$reply->header( 'Cache-Control', 'private, no-store' );
		return $reply;
	}
	$bytes  = (string) wp_remote_retrieve_body( $response );
	$media  = strtolower( trim( explode( ';', (string) wp_remote_retrieve_header( $response, 'content-type' ) )[0] ) );
	$as2    = 'application/activity+json' === $media
		|| ( 'application/ld+json' === $media && false !== stripos( (string) wp_remote_retrieve_header( $response, 'content-type' ), 'https://www.w3.org/ns/activitystreams' ) );
	return axismundi_op_proxy_answer( $status, json_decode( $bytes, true ), $bytes, $id, 'origin server', $as2 );
}

function axismundi_op_proxy_handle( WP_REST_Request $request ) {
	$viewer = axismundi_op_proxy_actor( $request );
	if ( is_wp_error( $viewer ) ) {
		return $viewer;
	}
	$id = $request->get_body_params()['id'] ?? null;
	if ( ! is_string( $id ) || '' === $id || strlen( $id ) > 2048 || ! wp_parse_url( $id, PHP_URL_HOST ) ) {
		return axismundi_op_proxy_error( 'ax_op_proxy_id', 'Send one absolute ActivityStreams id in the id form field.', 400 );
	}
	$path = axismundi_op_proxy_local_path( $id );
	return null === $path ? axismundi_op_proxy_remote( $id, $viewer ) : axismundi_op_proxy_local( $id, $path, $viewer );
}

add_action( 'rest_api_init', static function () : void {
	register_rest_route( AXISMUNDI_AP_API_NAMESPACE, '/proxy/(?P<uuid>[0-9a-f-]{36})', array(
		'methods'             => WP_REST_Server::CREATABLE,
		'callback'            => 'axismundi_op_proxy_handle',
		'permission_callback' => 'axismundi_op_proxy_permission',
	) );
} );

/** Send a relayed document as received instead of letting the REST server re-encode it. */
add_filter( 'rest_pre_serve_request', static function ( $served, $result ) {
	if ( $served || ! $result instanceof WP_HTTP_Response || ! $result->get_data() instanceof Axismundi_Op_Proxy_Body ) {
		return $served;
	}
	echo $result->get_data()->bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- verbatim AS2 bytes, served as application/activity+json.
	return true;
}, 10, 2 );
