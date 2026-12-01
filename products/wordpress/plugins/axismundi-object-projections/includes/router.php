<?php
/**
 * Standalone HTTP content negotiation on existing WordPress object URLs.
 *
 * @package AxismundiObjectProjections
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether this plugin may own content negotiation for the current request.
 *
 * The official ActivityPub plugin already negotiates the same canonical URLs. Its
 * presence therefore disables this standalone router, while keeping registry and
 * renderer APIs available to a future compatibility adapter.
 *
 * @return bool
 */
function axismundi_op_standalone_router_enabled() : bool {
	$enabled = ! defined( 'ACTIVITYPUB_PLUGIN_VERSION' );
	/**
	 * Filter standalone negotiation ownership.
	 *
	 * @since 0.0.2
	 * @param bool $enabled Whether this plugin may negotiate canonical URLs.
	 */
	return (bool) apply_filters( 'axismundi_op_standalone_router_enabled', $enabled );
}

/**
 * Parse one Accept header for a precise ActivityStreams representation.
 *
 * Bare application/json and unprofiled application/ld+json are intentionally not
 * accepted, preventing API clients from unexpectedly receiving ActivityStreams.
 *
 * @param string $accept Raw Accept header.
 * @return bool
 */
function axismundi_op_accepts_activitystreams( string $accept ) : bool {
	foreach ( explode( ',', strtolower( $accept ) ) as $range ) {
		$range = trim( $range );
		if ( '' === $range || preg_match( '/(?:^|;)\s*q\s*=\s*0(?:\.0*)?\s*(?:;|$)/', $range ) ) {
			continue;
		}
		if ( 1 === preg_match( '/^application\/activity\+json(?:\s*;|$)/', $range ) ) {
			return true;
		}
		if ( 1 === preg_match( '/^application\/ld\+json(?:\s*;|$)/', $range )
			&& false !== strpos( $range, 'profile="https://www.w3.org/ns/activitystreams"' ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Whether an explicit browser-friendly representation selector is present.
 *
 * Like the official ActivityPub plugin, the parameter's presence is the signal; its
 * value is not part of object identity and is intentionally ignored.
 *
 * @return bool
 */
function axismundi_op_explicit_activitypub_requested() : bool {
	return isset( $_GET['activitypub'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only public representation selector.
}

/**
 * Whether the current request asks for ActivityStreams JSON-LD.
 *
 * @return bool
 */
function axismundi_op_is_negotiated_request() : bool {
	if ( ! axismundi_op_standalone_router_enabled() || is_admin() || wp_doing_ajax() || wp_is_serving_rest_request() || is_feed() ) {
		return false;
	}
	$method = strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) );
	if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
		return false;
	}
	if ( axismundi_op_explicit_activitypub_requested() ) {
		return true;
	}
	$accept = sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT'] ?? '' ) );
	return axismundi_op_accepts_activitystreams( $accept );
}

/**
 * Resolve the current WordPress source without changing query state.
 *
 * @return mixed|null
 */
function axismundi_op_current_source() {
	$source = null;
	if ( function_exists( 'axismundi_actors_profile_actor' ) ) {
		$actor = axismundi_actors_profile_actor();
		if ( $actor instanceof Axismundi_Actor ) {
			if ( $actor->is_local() && '' !== (string) get_query_var( 'ax_actor' ) ) {
				return new WP_Error( 'ax_op_not_found', 'Actor identity not found.', array( 'status' => 404 ) );
			}
			$source = $actor;
		}
	}
	if ( null === $source ) {
		$queried = get_queried_object();
		$source  = $queried instanceof WP_Post || ( $queried instanceof WP_Term && AXISMUNDI_OP_HASHTAG_TAXONOMY === $queried->taxonomy ) ? $queried : null;
	}
	/**
	 * Let a product resolve an explicitly claimed namespace after Core resolution.
	 *
	 * Resolvers must preserve a non-null source unless the current request explicitly
	 * names their owned namespace. This exception is needed because WordPress may
	 * ignore an unregistered product query and resolve a static front-page WP_Post.
	 * A claimed malformed or unknown identity returns `ax_op_not_found` instead of
	 * leaking through to that homepage source.
	 *
	 * @since 0.0.30
	 * @param mixed|null $source Actor, queried Post, or null.
	 */
	return apply_filters( 'axismundi_op_current_source', $source );
}

/**
 * Merge one token into a comma-separated response header.
 *
 * @param string $current Existing value.
 * @param string $token   Token to add.
 * @return string
 */
function axismundi_op_merge_header_token( string $current, string $token ) : string {
	$tokens = array_filter( array_map( 'trim', explode( ',', $current ) ) );
	$lower  = array_map( 'strtolower', $tokens );
	if ( ! in_array( strtolower( $token ), $lower, true ) ) {
		$tokens[] = $token;
	}
	return implode( ', ', $tokens );
}

/**
 * Emit a negotiated error without exposing private source details.
 *
 * @param int $status HTTP status.
 * @return void
 */
function axismundi_op_emit_error( int $status ) : void {
	status_header( $status );
	header( 'Content-Type: application/activity+json; charset=' . get_option( 'blog_charset' ) );
	header( 'Vary: Accept', false );
	header( 'X-Content-Type-Options: nosniff' );
	if ( 'HEAD' !== strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) ) {
		echo wp_json_encode( array( 'error' => 404 === $status ? 'not_found' : 'projection_failed' ), JSON_HEX_TAG | JSON_HEX_AMP ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON body, not markup: served as application/activity+json with nosniff, and JSON_HEX_TAG|JSON_HEX_AMP leaves no <, > or & in it.
	}
	exit;
}

/** HTTP status for one successfully finalized object representation. */
function axismundi_op_object_http_status( array $object ) : int {
	return 'Tombstone' === (string) ( $object['type'] ?? '' ) ? 410 : 200;
}

/**
 * Serve the negotiated representation before core canonical redirects run.
 *
 * @return void
 */
function axismundi_op_template_redirect() : void {
	if ( ! axismundi_op_is_negotiated_request() ) {
		return;
	}
	$source = axismundi_op_current_source();
	if ( is_wp_error( $source ) ) {
		axismundi_op_emit_error( 'ax_op_not_found' === $source->get_error_code() ? 404 : 500 );
	}
	if ( null === $source ) {
		return;
	}
	if ( $source instanceof WP_Post && function_exists( 'axismundi_op_post_article_supports' ) && axismundi_op_post_article_supports( $source ) && ! axismundi_op_post_article_publicly_readable( $source ) ) {
		axismundi_op_emit_error( 404 );
	}

	$collection = axismundi_op_transform_collection( $source );
	$object     = is_array( $collection ) ? $collection : axismundi_op_transform_object( $source );
	if ( is_wp_error( $object ) ) {
		if ( 'ax_op_no_transformer' === $object->get_error_code() ) {
			return;
		}
		axismundi_op_emit_error( 'ax_op_not_public' === $object->get_error_code() ? 404 : 500 );
	}

	$status = axismundi_op_object_http_status( $object );
	status_header( $status );
	header( 'Content-Type: application/activity+json; charset=' . get_option( 'blog_charset' ) );
	header( 'Vary: Accept', false );
	if ( 410 === $status ) {
		header( 'Cache-Control: no-store' );
	}
	header( 'Access-Control-Allow-Origin: *' );
	header( 'Access-Control-Allow-Methods: GET, HEAD' );
	header( 'X-Content-Type-Options: nosniff' );
	$html_url = axismundi_op_object_html_url( $object );
	if ( '' !== $html_url ) {
		header( 'Link: <' . esc_url_raw( $html_url ) . '>; rel="alternate"; type="text/html"', false );
	}
	if ( 'HEAD' !== strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) ) ) {
		echo wp_json_encode( $object, JSON_HEX_TAG | JSON_HEX_AMP ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON body, not markup: served as application/activity+json with nosniff, and JSON_HEX_TAG|JSON_HEX_AMP leaves no <, > or & in it.
	}
	exit;
}
add_action( 'template_redirect', 'axismundi_op_template_redirect', 1 );

/**
 * Add alternate discovery and cache variation to a public HTML object response.
 *
 * @param array<string,string> $headers Response headers.
 * @return array<string,string>
 */
function axismundi_op_html_headers( array $headers ) : array {
	if ( ! axismundi_op_standalone_router_enabled() || axismundi_op_is_negotiated_request() ) {
		return $headers;
	}
	$source = axismundi_op_current_source();
	if ( null === $source || is_wp_error( $source ) ) {
		return $headers;
	}
	if ( $source instanceof WP_Post && function_exists( 'axismundi_op_post_article_supports' ) && axismundi_op_post_article_supports( $source ) && ! axismundi_op_post_article_publicly_readable( $source ) ) {
		return $headers;
	}
	$transformer = axismundi_op_resolve_collection_transformer( $source ) ?? axismundi_op_resolve_object_transformer( $source );
	if ( null === $transformer ) {
		return $headers;
	}
	try {
		if ( null !== $transformer['visible'] && true !== call_user_func( $transformer['visible'], $source ) ) {
			return $headers;
		}
		$id = (string) call_user_func( $transformer['uri'], $source );
	} catch ( Throwable $error ) {
		return $headers;
	}
	if ( '' === $id ) {
		return $headers;
	}
	$headers['Vary'] = axismundi_op_merge_header_token( (string) ( $headers['Vary'] ?? '' ), 'Accept' );
	$link            = '<' . esc_url_raw( $id ) . '>; rel="alternate"; type="application/activity+json"';
	$headers['Link'] = isset( $headers['Link'] ) && '' !== $headers['Link'] ? $headers['Link'] . ', ' . $link : $link;
	return $headers;
}
add_filter( 'wp_headers', 'axismundi_op_html_headers' );

/**
 * Print HTML discovery metadata for public projected objects.
 *
 * @return void
 */
function axismundi_op_html_alternate_link() : void {
	$source = axismundi_op_current_source();
	if ( null === $source || is_wp_error( $source ) || ! axismundi_op_standalone_router_enabled() ) {
		return;
	}
	if ( $source instanceof WP_Post && function_exists( 'axismundi_op_post_article_supports' ) && axismundi_op_post_article_supports( $source ) && ! axismundi_op_post_article_publicly_readable( $source ) ) {
		return;
	}
	$transformer = axismundi_op_resolve_collection_transformer( $source ) ?? axismundi_op_resolve_object_transformer( $source );
	if ( null === $transformer ) {
		return;
	}
	try {
		if ( null !== $transformer['visible'] && true !== call_user_func( $transformer['visible'], $source ) ) {
			return;
		}
		$id = (string) call_user_func( $transformer['uri'], $source );
	} catch ( Throwable $error ) {
		return;
	}
	if ( '' !== $id ) {
		printf( "\n<link rel=\"alternate\" type=\"application/activity+json\" href=\"%s\" />\n", esc_url( $id ) );
	}
}
add_action( 'wp_head', 'axismundi_op_html_alternate_link' );
