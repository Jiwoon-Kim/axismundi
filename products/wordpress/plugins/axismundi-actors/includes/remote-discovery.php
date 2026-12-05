<?php
/**
 * Safe remote Actor discovery: acct WebFinger -> ActivityStreams Actor -> remote
 * identity/actor snapshot. No instance cache, delivery, keys, or inbox behavior.
 *
 * @package AxismundiActors
 */

defined( 'ABSPATH' ) || exit;

const AXISMUNDI_ACTORS_REMOTE_MAX_BYTES = 1048576;

/** @param string $value Text. @param int $length Character limit. @return string */
function axismundi_actors_remote_limit_text( string $value, int $length ) : string {
	return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $length ) : substr( $value, 0, $length );
}

/**
 * Normalize a remote acct input.
 *
 * @param string $input `@user@host`, `user@host`, or `acct:user@host`.
 * @return array{acct:string,handle:string,authority:string}|WP_Error
 */
function axismundi_actors_normalize_remote_acct( string $input ) {
	$input = trim( $input );
	if ( str_starts_with( strtolower( $input ), 'acct:' ) ) {
		$input = substr( $input, 5 );
	}
	$input = ltrim( $input, '@' );
	$at    = strrpos( $input, '@' );
	if ( false === $at ) {
		return new WP_Error( 'ax_actors_remote_acct', __( 'Invalid remote acct address.', 'axismundi-actors' ) );
	}
	$handle    = trim( substr( $input, 0, $at ) );
	$authority = strtolower( rtrim( trim( substr( $input, $at + 1 ) ), '.' ) );
	if ( '' === $handle || '' === $authority || str_contains( $handle, '/' ) || str_contains( $authority, '/' ) || str_contains( $authority, '@' ) ) {
		return new WP_Error( 'ax_actors_remote_acct', __( 'Invalid remote acct address.', 'axismundi-actors' ) );
	}
	$probe = 'https://' . $authority . '/';
	if ( ! wp_http_validate_url( $probe ) || $authority === axismundi_actors_webfinger_authority() ) {
		return new WP_Error( 'ax_actors_remote_authority', __( 'Unsafe or local remote authority.', 'axismundi-actors' ) );
	}
	return array( 'acct' => $handle . '@' . $authority, 'handle' => $handle, 'authority' => $authority );
}

/**
 * Resolve the remote server's follow-intent template without creating an Actor.
 *
 * A visitor supplies their own acct address. We only read that server's bounded
 * WebFinger JRD, then return its Follow/FEP intent template. This deliberately
 * does not fetch, trust, or persist a remote Actor profile.
 *
 * @return string|WP_Error URL template containing the literal `{uri}` token.
 */
function axismundi_actors_remote_follow_template( string $acct ) {
	$parsed = axismundi_actors_normalize_remote_acct( $acct );
	if ( is_wp_error( $parsed ) ) {
		return $parsed;
	}

	$webfinger_url = add_query_arg( 'resource', 'acct:' . $parsed['acct'], 'https://' . $parsed['authority'] . '/.well-known/webfinger' );
	$jrd           = axismundi_actors_remote_get_json( $webfinger_url, array( 'application/jrd+json', 'application/json' ) );
	if ( is_wp_error( $jrd ) ) {
		return $jrd;
	}
	if ( strtolower( (string) ( $jrd['subject'] ?? '' ) ) !== 'acct:' . strtolower( $parsed['acct'] ) || ! isset( $jrd['links'] ) || ! is_array( $jrd['links'] ) ) {
		return new WP_Error( 'ax_actors_remote_webfinger', __( 'The WebFinger response did not match the requested acct address.', 'axismundi-actors' ) );
	}

	$template = '';
	foreach ( array( 'https://w3id.org/fep/3b86/follow', 'http://ostatus.org/schema/1.0/subscribe', 'https://w3id.org/fep/3b86/object' ) as $wanted_rel ) {
		foreach ( $jrd['links'] as $link ) {
			if ( is_array( $link ) && $wanted_rel === strtolower( (string) ( $link['rel'] ?? '' ) ) && is_string( $link['template'] ?? null ) ) {
				$template = trim( $link['template'] );
				break 2;
			}
		}
	}
	if ( '' === $template ) {
		$template = 'https://' . $parsed['authority'] . '/authorize_interaction?uri={uri}';
	}

	$probe = str_replace( '{uri}', rawurlencode( 'https://example.invalid/actor' ), $template );
	if ( ! str_contains( $template, '{uri}' ) || 'https' !== strtolower( (string) wp_parse_url( $probe, PHP_URL_SCHEME ) ) || ! wp_http_validate_url( $probe ) ) {
		return new WP_Error( 'ax_actors_remote_follow_template', __( 'The remote server did not provide a valid follow endpoint.', 'axismundi-actors' ) );
	}
	return $template;
}

/**
 * Fetch one bounded HTTPS JSON document.
 *
 * @param string                    $url           URL.
 * @param string[]                  $content_types Allowed media types, without parameters.
 * @param array<string,string>|null $meta          Out-param filled with the response
 *                                                 ETag / Last-Modified validators on success.
 * @return array<string,mixed>|WP_Error
 */
function axismundi_actors_remote_get_json( string $url, array $content_types, ?array &$meta = null, bool $actor_document = false, ?Axismundi_Actor $signer = null ) {
	$meta = array();
	if ( 'https' !== strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) || ! wp_http_validate_url( $url ) ) {
		return new WP_Error( 'ax_actors_remote_url', __( 'Unsafe remote URL.', 'axismundi-actors' ) );
	}
	$args = array(
		'timeout'             => 10,
		'redirection'         => 0,
		'limit_response_size' => AXISMUNDI_ACTORS_REMOTE_MAX_BYTES,
		'headers'             => array( 'Accept' => implode( ', ', $content_types ) ),
		'user-agent'          => 'Axismundi Actors/' . AXISMUNDI_ACTORS_VERSION . '; ' . home_url( '/' ),
	);
	if ( $actor_document ) {
		$args = apply_filters( 'axismundi_actors_remote_actor_request_args', $args, $signer, $url );
	}
	$signed = $actor_document && ! empty( $args['key_id'] );
	$response = wp_safe_remote_get( $url, $args );
	if ( is_wp_error( $response ) ) {
		return $response;
	}
	$status = wp_remote_retrieve_response_code( $response );
	if ( $actor_document && in_array( $status, array( 401, 403 ), true ) ) {
		$message = $signed
			? __( 'The remote server refused access for the signing Actor.', 'axismundi-actors' )
			: __( 'The remote server may require a signed request. No signing key was available for this request.', 'axismundi-actors' );
		return new WP_Error( 'ax_actors_remote_authorization', $message, array( 'status' => $status ) );
	}
	if ( 200 !== $status ) {
		return new WP_Error( 'ax_actors_remote_status', __( 'The remote server returned an unexpected status.', 'axismundi-actors' ) );
	}
	$content_type = strtolower( trim( explode( ';', (string) wp_remote_retrieve_header( $response, 'content-type' ) )[0] ) );
	if ( ! in_array( $content_type, $content_types, true ) ) {
		return new WP_Error( 'ax_actors_remote_content_type', __( 'The remote server returned an unsupported content type.', 'axismundi-actors' ) );
	}
	$body = (string) wp_remote_retrieve_body( $response );
	if ( '' === $body || strlen( $body ) >= AXISMUNDI_ACTORS_REMOTE_MAX_BYTES ) {
		return new WP_Error( 'ax_actors_remote_size', __( 'The remote response was empty or too large.', 'axismundi-actors' ) );
	}
	try {
		$data = json_decode( $body, true, 64, JSON_THROW_ON_ERROR );
	} catch ( JsonException $error ) {
		return new WP_Error( 'ax_actors_remote_json', __( 'The remote response was not valid JSON.', 'axismundi-actors' ) );
	}
	if ( ! is_array( $data ) ) {
		return new WP_Error( 'ax_actors_remote_json', __( 'The remote response was not a JSON object.', 'axismundi-actors' ) );
	}
	$meta = array(
		'etag'          => (string) wp_remote_retrieve_header( $response, 'etag' ),
		'last_modified' => (string) wp_remote_retrieve_header( $response, 'last-modified' ),
	);
	if ( $signed ) { $meta['signed'] = true; }
	return $data;
}

/** Explicit ActivityStreams fetch; discovery requests never enter the signing filter. */
function axismundi_actors_get_remote_actor_document( string $url, ?Axismundi_Actor $signer = null, ?array &$meta = null ) {
	return axismundi_actors_remote_get_json( $url, array( 'application/activity+json', 'application/ld+json', 'application/json' ), $meta, true, $signer );
}

/**
 * Extract a usable profile URL from an ActivityStreams `url` value.
 *
 * @param mixed  $value ActivityStreams url value.
 * @param string $fallback Canonical Actor id.
 * @return string
 */
function axismundi_actors_remote_profile_url( $value, string $fallback ) : string {
	$candidates = is_array( $value ) && array_is_list( $value ) ? $value : array( $value );
	foreach ( $candidates as $candidate ) {
		$url = is_string( $candidate ) ? $candidate : ( is_array( $candidate ) ? (string) ( $candidate['href'] ?? '' ) : '' );
		if ( in_array( strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ), array( 'http', 'https' ), true ) ) {
			return esc_url_raw( $url );
		}
	}
	return $fallback;
}

/**
 * Validate and normalize an ActivityStreams Actor document.
 *
 * @param array<string,mixed> $payload       Decoded Actor JSON.
 * @param string              $expected_uri  WebFinger self URI or direct fetch URI.
 * @param string              $profile_alias Direct human profile URL, if one was supplied.
 * @return array<string,mixed>|WP_Error
 */
function axismundi_actors_normalize_remote_actor_payload( array $payload, string $expected_uri, string $profile_alias = '' ) {
	$uri  = (string) ( $payload['id'] ?? '' );
	$type = (string) ( $payload['type'] ?? '' );
	$matches_expected = $uri === $expected_uri;
	$matches_alias    = '' !== $profile_alias && isset( $payload['url'] ) && is_string( $payload['url'] ) && $profile_alias === $payload['url'];
	if ( ( ! $matches_expected && ! $matches_alias ) || 'https' !== strtolower( (string) wp_parse_url( $uri, PHP_URL_SCHEME ) ) || ! wp_http_validate_url( $uri ) ) {
		return new WP_Error( 'ax_actors_remote_identity', __( 'The remote Actor identity did not match WebFinger.', 'axismundi-actors' ) );
	}
	if ( ! in_array( $type, array( 'Person', 'Organization', 'Application', 'Service', 'Group' ), true ) ) {
		return new WP_Error( 'ax_actors_remote_type', __( 'Unsupported remote Actor type.', 'axismundi-actors' ) );
	}
	$inbox  = esc_url_raw( (string) ( $payload['inbox'] ?? '' ) );
	$outbox = esc_url_raw( (string) ( $payload['outbox'] ?? '' ) );
	if ( 'https' !== strtolower( (string) wp_parse_url( $inbox, PHP_URL_SCHEME ) ) || ! wp_http_validate_url( $inbox ) || 'https' !== strtolower( (string) wp_parse_url( $outbox, PHP_URL_SCHEME ) ) || ! wp_http_validate_url( $outbox ) ) {
		return new WP_Error( 'ax_actors_remote_endpoints', __( 'The remote Actor has invalid inbox or outbox endpoints.', 'axismundi-actors' ) );
	}
	$username = is_string( $payload['preferredUsername'] ?? null ) ? sanitize_text_field( $payload['preferredUsername'] ) : '';
	$endpoints = axismundi_actors_extract_endpoints_from_payload( $payload );
	if ( empty( $endpoints['inbox'] ) || empty( $endpoints['outbox'] ) ) {
		return new WP_Error( 'ax_actors_remote_endpoints', __( 'The remote Actor has invalid inbox or outbox endpoints.', 'axismundi-actors' ) );
	}
	return array_merge(
		array(
			'uri'                => $uri,
			'actor_type'         => $type,
			'preferred_username' => axismundi_actors_remote_limit_text( $username, 191 ),
			'display_name'       => axismundi_actors_remote_limit_text( sanitize_text_field( wp_strip_all_tags( (string) ( $payload['name'] ?? '' ) ) ), 191 ),
			'summary'            => wp_kses_post( (string) ( $payload['summary'] ?? '' ) ),
			'profile_url'        => axismundi_actors_remote_profile_url( $payload['url'] ?? null, $uri ),
			'endpoints'          => $endpoints,
			'payload'            => $payload,
		),
		axismundi_actors_extract_policy_from_payload( $payload ),
		array(
			'keys'      => axismundi_actors_extract_keys_from_payload( $payload, $uri ),
			'relations' => axismundi_actors_extract_identity_relations_from_payload( $payload, $uri ),
		)
	);
}

/**
 * Apply a complete, signature-verified Update(Actor) document to an existing cache row.
 *
 * The caller owns signature verification. This repository gate deliberately accepts
 * no partial documents, creates no new identity, and records no verified acct address.
 *
 * @param array<string,mixed> $payload   Complete Actor object from Update.object.
 * @param string              $actor_uri Verified Activity actor URI.
 * @return Axismundi_Actor|WP_Error
 */
function axismundi_actors_apply_remote_actor_update( array $payload, string $actor_uri ) {
	$object_uri = (string) ( $payload['id'] ?? '' );
	if ( '' === $actor_uri || ! hash_equals( $actor_uri, $object_uri ) ) {
		return new WP_Error( 'ax_actors_update_actor_mismatch', __( 'The Actor Update did not match its Activity actor.', 'axismundi-actors' ) );
	}
	$existing = axismundi_actors_get_by_uri( $object_uri );
	if ( ! $existing instanceof Axismundi_Actor || $existing->is_local() ) {
		return new WP_Error( 'ax_actors_update_not_cached', __( 'Actor Updates may only refresh an existing remote Actor.', 'axismundi-actors' ) );
	}
	$record = axismundi_actors_normalize_remote_actor_payload( $payload, $object_uri );
	if ( is_wp_error( $record ) ) {
		return $record;
	}
	$updated = axismundi_actors_upsert_remote( $record );
	if ( is_wp_error( $updated ) ) {
		return $updated;
	}
	/** @param Axismundi_Actor $updated Complete remote Actor snapshot updated from a verified Activity. */
	do_action( 'axismundi_actors_remote_actor_updated', $updated );
	return $updated;
}

/**
 * Extract identity claims without verifying them. JSON-LD permits a string, object,
 * or list for both fields; repository validation performs the final URI gate.
 *
 * @param array<string,mixed> $payload Actor JSON.
 * @param string              $actor_uri Canonical Actor id.
 * @return array<int,array<string,string>>
 */
function axismundi_actors_extract_identity_relations_from_payload( array $payload, string $actor_uri ) : array {
	$out = array();
	foreach ( array( 'alsoKnownAs' => 'also_known_as', 'movedTo' => 'moved_to' ) as $field => $type ) {
		if ( ! array_key_exists( $field, $payload ) ) {
			continue;
		}
		$value = $payload[ $field ];
		$items = is_array( $value ) && array_is_list( $value ) ? $value : array( $value );
		foreach ( $items as $item ) {
			$target = is_array( $item ) ? (string) ( $item['id'] ?? '' ) : (string) $item;
			$normalized = axismundi_actors_normalize_identity_relation(
				array( 'relation_type' => $type, 'target_uri' => $target ),
				$actor_uri
			);
			if ( null !== $normalized ) {
				$out[ $type . ':' . $normalized['target_uri_hash'] ] = array(
					'relation_type' => $type,
					'target_uri'    => $normalized['target_uri'],
				);
			}
		}
	}
	return array_values( $out );
}

/**
 * Extract declared public keys from an Actor payload. Handles the single `publicKey`
 * object and a `publicKey` / `assertionMethod` array; only keeps keys whose owner (when
 * present) is this Actor, so a payload cannot smuggle a key attributed to someone else.
 *
 * @param array<string,mixed> $payload Actor JSON.
 * @param string              $actor_uri Canonical Actor id.
 * @return array<int,array<string,string>>
 */
function axismundi_actors_extract_keys_from_payload( array $payload, string $actor_uri ) : array {
	$candidates = array();
	foreach ( array( 'publicKey', 'assertionMethod' ) as $field ) {
		if ( ! isset( $payload[ $field ] ) ) {
			continue;
		}
		$value = $payload[ $field ];
		// A single key object vs. a list of them.
		if ( isset( $value['id'] ) || isset( $value['publicKeyPem'] ) ) {
			$candidates[] = $value;
		} elseif ( is_array( $value ) ) {
			foreach ( $value as $entry ) {
				if ( is_array( $entry ) ) {
					$candidates[] = $entry;
				}
			}
		}
	}
	$keys = array();
	foreach ( $candidates as $entry ) {
		$pem = (string) ( $entry['publicKeyPem'] ?? '' );
		$id  = (string) ( $entry['id'] ?? '' );
		$owner = (string) ( $entry['owner'] ?? $entry['controller'] ?? '' );
		if ( '' === $pem || '' === $id || ( '' !== $owner && $owner !== $actor_uri ) ) {
			continue;
		}
		$keys[ $id ] = array(
			'key_uri'        => $id,
			'key_type'       => (string) ( $entry['type'] ?? 'public' ),
			'public_key_pem' => $pem,
		);
	}
	return array_values( $keys );
}

/**
 * Map an Actor JSON payload to the DB v8 policy axes, preserving the
 * unreported (absent key) → NULL distinction from an explicit false. Only keys the
 * remote actually declared are returned, so a refresh never fabricates a `false`.
 *
 * @param array<string,mixed> $payload Actor JSON.
 * @return array<string,mixed>
 */
function axismundi_actors_extract_policy_from_payload( array $payload ) : array {
	$record = array();
	if ( isset( $payload['published'] ) && is_string( $payload['published'] ) ) {
		$ts = strtotime( $payload['published'] );
		if ( false !== $ts ) {
			$record['published_at'] = gmdate( 'Y-m-d H:i:s', $ts );
		}
	}
	// ActivityStreams / Mastodon actor flags; only pass through declared booleans.
	$map = array(
		'manually_approves_followers' => 'manuallyApprovesFollowers',
		'discoverable'                => 'discoverable',
		'indexable'                   => 'indexable',
	);
	foreach ( $map as $column => $key ) {
		if ( array_key_exists( $key, $payload ) && is_bool( $payload[ $key ] ) ) {
			$record[ $column ] = $payload[ $key ];
		}
	}
	return $record;
}

/**
 * Fetch, validate, and persist one canonical Actor URI.
 *
 * @param string $self          Expected canonical ActivityStreams Actor URI.
 * @param string $verified_acct Optional already-verified bare acct address.
 * @param string $profile_alias Optional direct human URL that the Actor document must echo in `url`.
 * @return Axismundi_Actor|WP_Error
 */
function axismundi_actors_discover_remote_actor_uri( string $self, string $verified_acct = '', string $profile_alias = '', ?Axismundi_Actor $signer = null, ?bool &$created = null ) {
	if ( 'https' !== strtolower( (string) wp_parse_url( $self, PHP_URL_SCHEME ) ) || ! wp_http_validate_url( $self ) ) {
		return new WP_Error( 'ax_actors_remote_self', __( 'Unsafe ActivityStreams Actor URL.', 'axismundi-actors' ) );
	}
	$meta    = array();
	$payload = axismundi_actors_get_remote_actor_document( $self, $signer, $meta );
	if ( is_wp_error( $payload ) ) {
		return $payload;
	}
	$record = axismundi_actors_normalize_remote_actor_payload( $payload, $self, $profile_alias );
	if ( is_wp_error( $record ) ) {
		return $record;
	}
	$actor = axismundi_actors_upsert_remote( $record, $created );
	if ( is_wp_error( $actor ) ) {
		return $actor;
	}
	if ( '' !== $verified_acct && ! axismundi_actors_record_verified_acct_address( $actor->get_identity_id(), $verified_acct ) ) {
		return new WP_Error( 'ax_actors_remote_address', __( 'Could not record the verified remote acct address.', 'axismundi-actors' ) );
	}
	// Bookkeeping for a future background refresher (best-effort, non-fatal).
	axismundi_actors_record_fetch_success(
		$actor->get_identity_id(),
		array(
			'payload_hash'  => hash( 'sha256', (string) wp_json_encode( $payload ) ),
			'etag'          => (string) ( $meta['etag'] ?? '' ),
			'last_modified' => (string) ( $meta['last_modified'] ?? '' ),
		)
	);
	/**
	 * A remote actor was discovered and persisted. The instance ledger caches its
	 * host's NodeInfo from here.
	 *
	 * @param Axismundi_Actor $actor Discovered remote actor.
	 */
	do_action( 'axismundi_actors_remote_actor_discovered', $actor );
	return $actor;
}

/**
 * Discover and persist one remote Actor from an acct address.
 *
 * @param string $acct Remote acct input.
 * @return Axismundi_Actor|WP_Error
 */
function axismundi_actors_discover_remote_actor( string $acct, ?Axismundi_Actor $signer = null, ?bool &$created = null ) {
	$parsed = axismundi_actors_normalize_remote_acct( $acct );
	if ( is_wp_error( $parsed ) ) {
		return $parsed;
	}
	$webfinger_url = add_query_arg( 'resource', 'acct:' . $parsed['acct'], 'https://' . $parsed['authority'] . '/.well-known/webfinger' );
	$jrd = axismundi_actors_remote_get_json( $webfinger_url, array( 'application/jrd+json', 'application/json' ) );
	if ( is_wp_error( $jrd ) ) {
		return $jrd;
	}
	if ( strtolower( (string) ( $jrd['subject'] ?? '' ) ) !== 'acct:' . strtolower( $parsed['acct'] ) || ! isset( $jrd['links'] ) || ! is_array( $jrd['links'] ) ) {
		return new WP_Error( 'ax_actors_remote_webfinger', __( 'The WebFinger response did not match the requested acct address.', 'axismundi-actors' ) );
	}
	$self = '';
	foreach ( $jrd['links'] as $link ) {
		if ( ! is_array( $link ) || 'self' !== (string) ( $link['rel'] ?? '' ) ) {
			continue;
		}
		$type = strtolower( trim( explode( ';', (string) ( $link['type'] ?? '' ) )[0] ) );
		if ( in_array( $type, array( 'application/activity+json', 'application/ld+json' ), true ) ) {
			$self = (string) ( $link['href'] ?? '' );
			break;
		}
	}
	return axismundi_actors_discover_remote_actor_uri( $self, $parsed['acct'], '', $signer, $created );
}

/**
 * Admin-friendly discovery input: acct, `/@handle` profile URL, or canonical URI.
 * Profile aliases are resolved back through WebFinger rather than trusted as ids.
 *
 * @param string $input User input.
 * @return Axismundi_Actor|WP_Error
 */
function axismundi_actors_discover_remote_input( string $input, ?Axismundi_Actor $signer = null, ?bool &$created = null ) {
	$input = trim( $input );
	if ( 'https' !== strtolower( (string) wp_parse_url( $input, PHP_URL_SCHEME ) ) ) {
		return axismundi_actors_discover_remote_actor( $input, $signer, $created );
	}
	$host = axismundi_actors_webfinger_authority_from_url( $input );
	$path = trim( (string) wp_parse_url( $input, PHP_URL_PATH ), '/' );
	if ( '' !== $host && str_starts_with( $path, '@' ) && ! str_contains( $path, '/' ) ) {
		return axismundi_actors_discover_remote_actor( rawurldecode( substr( $path, 1 ) ) . '@' . $host, $signer, $created );
	}
	// A direct profile URL may negotiate an Actor document whose immutable `id` is
	// different (for example, a NodeBB category Group). It is an alias only when the
	// document itself echoes this exact scalar `url`; the canonical `id` remains the
	// identity key we persist and publish.
	return axismundi_actors_discover_remote_actor_uri( $input, '', $input, $signer, $created );
}

function axismundi_actors_remote_admin_signer() : ?Axismundi_Actor {
	$user = get_current_user_id();
	$signer = $user > 0 && ! wp_doing_cron() ? axismundi_actors_acting_actor( $user ) : null;
	return $signer && axismundi_actors_can_act_as( $signer, $user ) ? $signer : null;
}

/** Shared by wp-admin and the CMS import route, never by directory reads. */
function axismundi_actors_import_ledger_actor( string $input, bool &$created ) {
	$created = false;
	if ( ! current_user_can( 'manage_options' ) ) {
		return new WP_Error( 'ax_actors_import_forbidden', 'You cannot import Actors.', array( 'status' => rest_authorization_required_code() ) );
	}
	$input = trim( $input );
	if ( '' === $input || strlen( $input ) > 2048 ) {
		return new WP_Error( 'ax_actors_remote_input', 'Enter an Actor address of at most 2048 bytes.', array( 'status' => 400 ) );
	}
	$local = axismundi_actors_get_by_uri( $input ) ?: axismundi_actors_get_by_profile_url( $input );
	if ( $local && $local->is_local() ) { return $local; }
	$acct = axismundi_actors_parse_local_acct_resource( 'acct:' . ltrim( preg_replace( '/^acct:/i', '', $input ), '@' ) );
	if ( ! is_wp_error( $acct ) ) {
		$local = axismundi_actors_get_by_handle( $acct['handle'] );
		return $local ? $local : new WP_Error( 'ax_actors_webfinger_not_found', 'No such local Actor.', array( 'status' => 404 ) );
	}
	$actor = axismundi_actors_discover_remote_input( $input, axismundi_actors_remote_admin_signer(), $created );
	if ( is_wp_error( $actor ) ) {
		$code = $actor->get_error_code();
		$data = $actor->get_error_data();
		if ( ! is_array( $data ) || ! isset( $data['status'] ) ) {
			$status = in_array( $code, array( 'ax_actors_remote_acct', 'ax_actors_remote_authority', 'ax_actors_remote_self', 'ax_actors_remote_url' ), true ) ? 400
				: ( 'ax_actors_remote_conflict' === $code ? 409 : 502 );
			$actor->add_data( array( 'status' => $status ) + ( is_array( $data ) ? $data : array() ), $code );
		}
		return $actor;
	}
	$host = axismundi_actors_webfinger_authority_from_url( $actor->get_uri() );
	if ( '' !== $host && null === axismundi_actors_get_instance( $host ) ) {
		axismundi_actors_discover_remote_instance( $host );
	}
	return $actor;
}
