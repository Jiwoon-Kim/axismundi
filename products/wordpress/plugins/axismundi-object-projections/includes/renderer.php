<?php
/**
 * Phase 1 — the renderer.
 *
 * A transformer produces a plain associative array; the renderer is the **single owner**
 * of validation, HTML sanitization, and the JSON-LD `@context`. It guarantees the four
 * required members (`id`, `type`, `attributedTo`, `url`), that the emitted `id` equals
 * the transformer's declared object URI (a transformer cannot mint a mismatched id), and
 * that no caller-supplied `@context` leaks through. It distinguishes three outcomes:
 * no transformer, a transformer error, and a not-public source — never conflating them.
 *
 * @package AxismundiObjectProjections
 */

defined( 'ABSPATH' ) || exit;

/**
 * The ActivityStreams 2.0 context this renderer owns. Extensions may be added through
 * the `axismundi_op_jsonld_context` filter — never by a transformer's return value.
 *
 * @param array<string,mixed>|null $object Object being finalized, when available.
 * @return array<int,mixed>|string
 */
function axismundi_op_jsonld_context( ?array $object = null ) {
	$context = axismundi_op_vocabulary_context( $object );
	/**
	 * Filter the JSON-LD `@context` entries.
	 *
	 * @since 0.0.1
	 * @param array<int,mixed>        $context Context IRIs / inline maps.
	 * @param array<string,mixed>|null $object Object being finalized, when available.
	 */
	$context = (array) apply_filters( 'axismundi_op_jsonld_context', $context, $object );
	return 1 === count( $context ) ? $context[0] : array_values( $context );
}

/**
 * Members whose values are HTML and must be sanitized before emission.
 *
 * @return array<int,string>
 */
function axismundi_op_html_members() : array {
	return array( 'content', 'summary' );
}

/**
 * Put known top-level Object members in the order humans read them.
 *
 * This deliberately does not recurse. Link-valued members and embedded Objects have
 * their own model contracts; this boundary only owns an emitted Object document. Any
 * extension member not named here stays present and retains its transformer-provided
 * relative order at the tail.
 *
 * @param array<string,mixed> $object Object document, including renderer-owned context.
 * @return array<string,mixed>
 */
function axismundi_op_order_object_members( array $object ) : array {
	$canonical_members = array(
		'@context',
		'id',
		'type',
		'formerType',
		'attributedTo',
		'name',
		'nameMap',
		'summary',
		'summaryMap',
		'content',
		'contentMap',
		'sensitive',
		'mediaType',
		'url',
		'width',
		'height',
		'duration',
		'icon',
		'image',
		'attachment',
		'preview',
		'inReplyTo',
		'context',
		'tag',
		'location',
		'published',
		'updated',
		'startTime',
		'endTime',
		'deleted',
		'to',
		'bto',
		'cc',
		'bcc',
		'audience',
		'replies',
		'likes',
		'shares',
		'usedIn',
		// Emitted as a full IRI rather than a compacted term, deliberately, so that a peer
		// which does not compact the context term still finds the property. Naming it here
		// in the form actually emitted keeps this list honest: `emojiReactions` on its own
		// would position a key nothing produces and leave the real one in the tail.
		'http://fedibird.com/ns#emojiReactions',
	);

	$ordered = array();
	foreach ( $canonical_members as $member ) {
		if ( array_key_exists( $member, $object ) ) {
			$ordered[ $member ] = $object[ $member ];
		}
	}
	foreach ( $object as $member => $value ) {
		if ( ! array_key_exists( $member, $ordered ) ) {
			$ordered[ $member ] = $value;
		}
	}
	return $ordered;
}

/** Sanitize one BCP-47 language map while preserving only scalar values. */
function axismundi_op_clean_language_map( $map, bool $html ) : array {
	if ( ! is_array( $map ) ) {
		return array();
	}
	$clean = array();
	foreach ( $map as $language => $value ) {
		if ( ! is_string( $language ) || ! is_scalar( $value ) ) {
			continue;
		}
		$clean[ $language ] = $html
			? axismundi_op_clean_html( (string) $value )
			: sanitize_text_field( wp_strip_all_tags( (string) $value ) );
	}
	return $clean;
}

/**
 * Resolve the HTML representation URL from a string or Link-valued `url`.
 *
 * An ordered FEP-1311 `url[]` deliberately lists media Links before the human page, so the
 * first href is a media file. Match on `mediaType` first, then accept a value that declares
 * no type. Never return a Link that declares a non-HTML type, nor the object's own `id`
 * (a JSON address some writers copy into `url`): the result is advertised as text/html.
 */
function axismundi_op_object_html_url( array $object ) : string {
	$id    = (string) ( $object['id'] ?? '' );
	$url   = $object['url'] ?? '';
	$links = is_string( $url ) || isset( $url['href'] ) ? array( $url ) : ( is_array( $url ) ? $url : array() );
	$href  = static fn ( $link ) : string => is_string( $link ) ? $link : ( is_array( $link ) && is_string( $link['href'] ?? null ) ? $link['href'] : '' );
	$type  = static fn ( $link ) : string => is_array( $link ) ? (string) ( $link['mediaType'] ?? '' ) : '';
	foreach ( array( 'text/html', '' ) as $wanted ) {
		foreach ( $links as $link ) {
			$candidate = $href( $link );
			if ( '' !== $candidate && $candidate !== $id && $wanted === $type( $link ) ) {
				return $candidate;
			}
		}
	}
	return '';
}

/**
 * Validate + finalize one transformer result into an emittable JSON-LD object.
 *
 * @param array<string,mixed> $object      Transformer output.
 * @param string              $expected_id The transformer's declared object URI.
 * @return array<string,mixed>|WP_Error
 */
function axismundi_op_finalize_object( array $object, string $expected_id, bool $local_source = false, ?bool $local_deleted = null ) {
	// Without local lifecycle facts, retain the existing minimal Tombstone policy.
	if ( false !== $local_deleted && 'Tombstone' === (string) ( $object['type'] ?? '' ) ) {
		if ( empty( $object['id'] ) || (string) $object['id'] !== $expected_id ) {
			return new WP_Error( 'ax_op_id_mismatch', __( 'A projected object id must equal its declared object URI.', 'axismundi-object-projections' ) );
		}
		$tombstone = array(
			'id'   => (string) $object['id'],
			'type' => 'Tombstone',
		);
		$members = true === $local_deleted ? array( 'formerType', 'published', 'updated', 'deleted' ) : array( 'formerType', 'deleted' );
		foreach ( $members as $member ) {
			if ( isset( $object[ $member ] ) && '' !== trim( (string) $object[ $member ] ) ) {
				$tombstone[ $member ] = sanitize_text_field( (string) $object[ $member ] );
			}
		}
		return axismundi_op_order_object_members( array_merge( array( '@context' => axismundi_op_jsonld_context( $tombstone ) ), $tombstone ) );
	}
	/*
	 * An Actor document is not attributed to anyone, and neither is a local Object that nobody
	 * has published yet -- readable, with no author, and with no Create, outbox entry or
	 * delivery. A remote payload with no author stays refused: we cannot tell an unpublished
	 * draft from a malformed or stripped one, and the conservative reading is the safe one.
	 */
	$actor_types = array( 'Application', 'Group', 'Organization', 'Person', 'Service' );
	$is_actor = in_array( (string) ( $object['type'] ?? '' ), $actor_types, true );
	if ( $is_actor ) {
		foreach ( array( 'url', 'preferredUsername' ) as $member ) {
			if ( isset( $object[ $member ] ) && '' === $object[ $member ] ) { unset( $object[ $member ] ); }
		}
	}
	$attributable = ! $local_source && ! in_array( (string) ( $object['type'] ?? '' ), $actor_types, true );
	// A local C2S Object has no separate (HTML) representation, so `url` is not required of it;
	// requiring it made the C2S writer copy the JSON id into `url` (removed 2026-12-04).
	// Remote payloads keep the Phase 1 members until that contract is revisited separately.
	$required     = $attributable
		? array( 'id', 'type', 'attributedTo', 'url' )
		: array( 'id', 'type' );
	foreach ( $required as $member ) {
		if ( ! isset( $object[ $member ] ) || '' === $object[ $member ] ) {
			return new WP_Error( 'ax_op_invalid_object', __( 'The projected value is missing a required member.', 'axismundi-object-projections' ) );
		}
	}
	if ( (string) $object['id'] !== $expected_id ) {
		return new WP_Error( 'ax_op_id_mismatch', __( 'A projected object id must equal its declared object URI.', 'axismundi-object-projections' ) );
	}
	// Name is plain text; content / summary use the dedicated federation allowlist.
	if ( isset( $object['name'] ) ) {
		$object['name'] = sanitize_text_field( wp_strip_all_tags( (string) $object['name'] ) );
	}
	foreach ( axismundi_op_html_members() as $member ) {
		if ( isset( $object[ $member ] ) ) {
			$object[ $member ] = axismundi_op_clean_html( (string) $object[ $member ] );
		}
	}
	foreach ( array( 'nameMap' => false, 'summaryMap' => true, 'contentMap' => true ) as $member => $html ) {
		if ( isset( $object[ $member ] ) ) {
			$object[ $member ] = axismundi_op_clean_language_map( $object[ $member ], $html );
		}
	}
	// A preview is an embedded fallback object, not an independently identified object.
	if ( isset( $object['preview'] ) && is_array( $object['preview'] ) ) {
		if ( isset( $object['preview']['name'] ) ) {
			$object['preview']['name'] = sanitize_text_field( wp_strip_all_tags( (string) $object['preview']['name'] ) );
		}
		foreach ( axismundi_op_html_members() as $member ) {
			if ( isset( $object['preview'][ $member ] ) ) {
				$object['preview'][ $member ] = axismundi_op_clean_html( (string) $object['preview'][ $member ] );
			}
		}
		foreach ( array( 'nameMap' => false, 'summaryMap' => true, 'contentMap' => true ) as $member => $html ) {
			if ( isset( $object['preview'][ $member ] ) ) {
				$object['preview'][ $member ] = axismundi_op_clean_language_map( $object['preview'][ $member ], $html );
			}
		}
		unset( $object['preview']['@context'] );
	}
	// The renderer is the sole owner of @context — drop any caller-supplied one, then
	// prepend the canonical context so it is deterministic and first.
	unset( $object['@context'] );
	return axismundi_op_order_object_members( array_merge( array( '@context' => axismundi_op_jsonld_context( $object ) ), $object ) );
}

/**
 * Validate and finalize one Activity payload for transport.
 *
 * Activities owns the immutable domain payload; this renderer remains the sole owner of
 * JSON-LD context assembly. Activity documents require actor rather than the object
 * projection members attributedTo/url.
 *
 * @param array<string,mixed> $activity    Activity payload.
 * @param string              $expected_id Ledger Activity URI.
 * @param bool                $preserve_announced_activity Whether transport verified an inbound original.
 * @return array<string,mixed>|WP_Error
 */
function axismundi_op_finalize_activity( array $activity, string $expected_id, bool $preserve_announced_activity = false ) {
	foreach ( array( 'id', 'type', 'actor' ) as $member ) {
		if ( ! isset( $activity[ $member ] ) || '' === $activity[ $member ] ) {
			return new WP_Error( 'ax_op_invalid_activity', __( 'The Activity is missing a required member.', 'axismundi-object-projections' ) );
		}
	}
	if ( (string) $activity['id'] !== $expected_id ) {
		return new WP_Error( 'ax_op_id_mismatch', __( 'An Activity id must equal its ledger URI.', 'axismundi-object-projections' ) );
	}
	/*
	 * Strip our own blind addressing after recipient resolution. A verified
	 * inbound original inside an Announce is not our addressing: its origin
	 * owns that cleanup, and FEP-1b12 requires preserving the forwarded document.
	 */
	unset( $activity['bto'], $activity['bcc'] );
	$preserve_object = $preserve_announced_activity && 'Announce' === $activity['type'];
	if ( ! $preserve_object && isset( $activity['object'] ) && is_array( $activity['object'] ) ) {
		unset( $activity['object']['bto'], $activity['object']['bcc'] );
	}
	unset( $activity['@context'] );
	return array_merge( array( '@context' => axismundi_op_jsonld_context( $activity ) ), $activity );
}

/**
 * Project one WordPress source into an ActivityStreams object.
 *
 * @param mixed $source Source (e.g. WP_Post).
 * @return array<string,mixed>|WP_Error `ax_op_no_transformer` when nothing supports the
 *                                      source, `ax_op_not_public` when a visibility gate
 *                                      denies it, or the transformer's own WP_Error.
 */
function axismundi_op_transform_object( $source ) {
	$transformer = axismundi_op_resolve_object_transformer( $source );
	if ( null === $transformer ) {
		return new WP_Error( 'ax_op_no_transformer', __( 'No transformer supports this source.', 'axismundi-object-projections' ) );
	}
	return axismundi_op_run_transformer( $transformer, $source );
}

/**
 * Project one WordPress source into an ActivityStreams collection.
 *
 * @param mixed $source Source.
 * @return array<string,mixed>|WP_Error
 */
function axismundi_op_transform_collection( $source ) {
	$transformer = axismundi_op_resolve_collection_transformer( $source );
	if ( null === $transformer ) {
		return new WP_Error( 'ax_op_no_transformer', __( 'No transformer supports this source.', 'axismundi-object-projections' ) );
	}
	return axismundi_op_run_collection_transformer( $transformer, $source );
}

/**
 * Run one collection transformer with collection-specific minimum members.
 *
 * A collection is not necessarily owned by an Actor. Hashtag archives, for
 * example, deliberately mirror Mastodon's anonymous OrderedCollection surface.
 *
 * @param array<string,mixed> $transformer Normalized collection transformer.
 * @param mixed               $source      Source.
 * @return array<string,mixed>|WP_Error
 */
function axismundi_op_run_collection_transformer( array $transformer, $source ) {
	try {
		if ( null !== $transformer['visible'] && true !== call_user_func( $transformer['visible'], $source ) ) {
			return new WP_Error( 'ax_op_not_public', __( 'This source is not publicly projectable.', 'axismundi-object-projections' ) );
		}
		$expected_id = (string) call_user_func( $transformer['uri'], $source );
		if ( '' === $expected_id ) {
			return new WP_Error( 'ax_op_no_uri', __( 'The transformer produced no collection URI.', 'axismundi-object-projections' ) );
		}
		$result = call_user_func( $transformer['transform'], $source );
	} catch ( Throwable $error ) {
		return new WP_Error( 'ax_op_transform_threw', __( 'The transformer raised an error.', 'axismundi-object-projections' ) );
	}
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	if ( ! is_array( $result ) ) {
		return new WP_Error( 'ax_op_transform_result', __( 'A transformer must return an array or WP_Error.', 'axismundi-object-projections' ) );
	}
	foreach ( array( 'id', 'type' ) as $member ) {
		if ( ! isset( $result[ $member ] ) || '' === $result[ $member ] ) {
			return new WP_Error( 'ax_op_invalid_collection', __( 'The projected collection is missing a required member.', 'axismundi-object-projections' ) );
		}
	}
	if ( (string) $result['id'] !== $expected_id || ! in_array( (string) $result['type'], array( 'Collection', 'CollectionPage', 'OrderedCollection', 'OrderedCollectionPage' ), true ) ) {
		return new WP_Error( 'ax_op_invalid_collection', __( 'The projected collection is invalid.', 'axismundi-object-projections' ) );
	}
	unset( $result['@context'] );
	return array_merge( array( '@context' => axismundi_op_jsonld_context( $result ) ), $result );
}

/**
 * Run one resolved transformer: visibility gate → declared URI → transform → finalize.
 * Callback exceptions become a WP_Error rather than a fatal.
 *
 * @param array<string,mixed> $transformer Resolved definition.
 * @param mixed               $source      Source.
 * @return array<string,mixed>|WP_Error
 */
function axismundi_op_run_transformer( array $transformer, $source ) {
	try {
		if ( null !== $transformer['visible'] && true !== call_user_func( $transformer['visible'], $source ) ) {
			return new WP_Error( 'ax_op_not_public', __( 'This source is not publicly projectable.', 'axismundi-object-projections' ) );
		}
		$expected_id = (string) call_user_func( $transformer['uri'], $source );
		if ( '' === $expected_id ) {
			return new WP_Error( 'ax_op_no_uri', __( 'The transformer produced no object URI.', 'axismundi-object-projections' ) );
		}
		$result = call_user_func( $transformer['transform'], $source );
	} catch ( \Throwable $error ) {
		return new WP_Error( 'ax_op_transform_threw', __( 'The transformer raised an error.', 'axismundi-object-projections' ) );
	}
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	if ( ! is_array( $result ) ) {
		return new WP_Error( 'ax_op_transform_result', __( 'A transformer must return an array or WP_Error.', 'axismundi-object-projections' ) );
	}
	$local_deleted = $source instanceof Axismundi_OP_Local_Source ? axismundi_op_local_object_is_deleted( $source->row ) : null;
	return axismundi_op_finalize_object( $result, $expected_id, ! empty( $transformer['local'] ), $local_deleted );
}
