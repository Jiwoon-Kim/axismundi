<?php
/**
 * Axismundi transport projection and official ActivityPub delivery adapter.
 *
 * @package AxismundiActivityPubBridge
 */

defined( 'ABSPATH' ) || exit;

/** Actor-owned Inbox; the upstream shared endpoint remains a separate delivery optimization. */
function axismundi_activitypub_bridge_inbox_url( Axismundi_Actor $actor ) : string {
	return axismundi_activitypub_bridge_actor_inbox_url( $actor );
}

/** Bridge-owned shared Inbox transport endpoint. */
function axismundi_activitypub_bridge_shared_inbox_url() : string {
	return axismundi_op_shared_inbox_url();
}

/** Non-secret descriptor for resolving one local Actor's signing key on demand. */
function axismundi_activitypub_bridge_sender( Axismundi_Actor $actor ) : array {
	return array(
		'actor_uri' => $actor->get_uri(),
		'key_id'    => $actor->get_uri() . '#main-key',
	);
}

/** Resolve the official plugin's public key without changing Actor ownership. */
function axismundi_activitypub_bridge_public_key( Axismundi_Actor $actor ) : string {
	$key = '';
	$binding = function_exists( 'axismundi_actors_transport_binding' ) ? axismundi_actors_transport_binding( $actor ) : null;
	if ( 'actor' === ( $binding['kind'] ?? '' ) ) {
		$key = ( axismundi_actors_signing_key_snapshot( $actor ) ?? array() )['public_key_pem'] ?? '';
	} elseif ( null !== $binding && class_exists( 'Activitypub\\Collection\\Actors' ) ) {
		$user_id = $binding['user_id'];
		if ( 'upstream_user' === $binding['kind'] ) {
			$key = Activitypub\Collection\Actors::get_public_key( $user_id );
		} elseif ( class_exists( 'Activitypub\\Application' ) ) {
			$key = Activitypub\Application::get_public_key();
		} else {
			$key = Activitypub\Collection\Actors::get_public_key( 0 );
		}
	}
	$key = is_string( $key ) ? $key : '';
	/**
	 * Observe or withhold one Actor's projected signing key.
	 *
	 * Returning an empty string forces the fail-closed transport contract, so
	 * operations and regression fixtures can exercise a keyless Actor window.
	 */
	return (string) apply_filters( 'axismundi_activitypub_bridge_actor_public_key', $key, $actor );
}

/** Resolve the official plugin's private key without changing Actor ownership. */
function axismundi_activitypub_bridge_private_key( Axismundi_Actor $actor ) : string {
	$binding = function_exists( 'axismundi_actors_transport_binding' ) ? axismundi_actors_transport_binding( $actor ) : null;
	if ( 'actor' === ( $binding['kind'] ?? '' ) ) {
		return ( axismundi_actors_signing_key_snapshot( $actor ) ?? array() )['private_key'] ?? '';
	}
	if ( null === $binding || ! class_exists( 'Activitypub\\Collection\\Actors' ) ) {
		return '';
	}
	$user_id = $binding['user_id'];
	if ( 'upstream_user' === $binding['kind'] ) {
		$key = Activitypub\Collection\Actors::get_private_key( $user_id );
	} elseif ( class_exists( 'Activitypub\\Application' ) ) {
		$key = Activitypub\Application::get_private_key();
	} else {
		$key = Activitypub\Collection\Actors::get_private_key( 0 );
	}
	return is_string( $key ) ? $key : '';
}

/**
 * Advertise the shared Inbox POST transport.
 *
 * Which addresses exist is a transport fact; whether an Actor may be advertised at all is
 * the identity registry's decision, and it withholds the whole bundle when no key can be
 * projected.
 *
 * @param array<string,string> $endpoints Endpoints resolved so far.
 * @param Axismundi_Actor      $actor     Local Actor.
 * @return array<string,string>
 */
function axismundi_activitypub_bridge_local_endpoints( array $endpoints, Axismundi_Actor $actor ) : array {
	if ( ! axismundi_activitypub_bridge_actor_inbox_available() || 'public' !== $actor->get_status() ) {
		return $endpoints;
	}
	$endpoints['shared_inbox'] = axismundi_activitypub_bridge_shared_inbox_url();
	return $endpoints;
}
add_filter( 'axismundi_actors_local_endpoints', 'axismundi_activitypub_bridge_local_endpoints', 10, 2 );

/**
 * Supply the signing key descriptor the official plugin holds for one local Actor.
 *
 * The private half never leaves that store; this is the half remote servers verify with.
 *
 * @param array|null      $key   Descriptor resolved so far.
 * @param Axismundi_Actor $actor Local Actor.
 * @return array|null
 */
function axismundi_activitypub_bridge_local_public_key( $key, Axismundi_Actor $actor ) {
	if ( ! axismundi_activitypub_bridge_ready() || 'public' !== $actor->get_status() ) {
		return $key;
	}
	$binding = axismundi_actors_transport_binding( $actor );
	if ( ! in_array( $binding['kind'] ?? null, array( 'upstream_user', 'upstream_application' ), true ) ) {
		return $key;
	}
	$pem = axismundi_activitypub_bridge_public_key( $actor );
	if ( '' === $pem ) {
		return $key;
	}
	$sender = axismundi_activitypub_bridge_sender( $actor );
	return array(
		'id'           => (string) $sender['key_id'],
		'owner'        => $actor->get_uri(),
		'publicKeyPem' => $pem,
	);
}
add_filter( 'axismundi_actors_local_public_key', 'axismundi_activitypub_bridge_local_public_key', 10, 2 );

/**
 * Supply Axismundi local Actors through the official WebFinger controller.
 *
 * The late priority intentionally follows the official pseudo-user resolver. A
 * resource outside the Axismundi namespace is returned untouched so official
 * and third-party Actor providers retain ownership of their own handles.
 *
 * @param mixed  $data     Existing WebFinger result.
 * @param string $resource Requested resource.
 * @return mixed
 */
function axismundi_activitypub_bridge_webfinger_data( $data, string $resource ) {
	if ( ! axismundi_activitypub_bridge_ready() || ! function_exists( 'axismundi_actors_webfinger_descriptor' ) ) {
		return $data;
	}
	$descriptor = axismundi_actors_webfinger_descriptor( $resource );
	return is_wp_error( $descriptor ) ? $data : $descriptor;
}
add_filter( 'webfinger_data', 'axismundi_activitypub_bridge_webfinger_data', 100, 2 );

/** Resolve one cached remote Actor's best Inbox endpoint. */
function axismundi_activitypub_bridge_remote_inbox( string $actor_uri ) : string {
	$actor = axismundi_actors_get_by_uri( $actor_uri );
	if ( ! $actor instanceof Axismundi_Actor || $actor->is_local() || 'tombstone' === $actor->get_status() ) {
		return '';
	}
	$shared = axismundi_actors_get_endpoint( $actor, 'shared_inbox' );
	return '' !== $shared ? $shared : axismundi_actors_get_endpoint( $actor, 'inbox' );
}

/** Whether an address is the ActivityStreams Public special collection. */
function axismundi_activitypub_bridge_is_public_address( string $uri ) : bool {
	return in_array(
		trim( $uri ),
		array( 'https://www.w3.org/ns/activitystreams#Public', 'as:Public' ),
		true
	);
}

/** Whether one candidate is deliberately excluded before Actor resolution. */
function axismundi_activitypub_bridge_excludes_delivery_candidate( Axismundi_Activity $activity, string $candidate ) : bool {
	$candidate = trim( $candidate );
	return '' === $candidate || axismundi_activitypub_bridge_is_public_address( $candidate )
		|| ( $candidate === $activity->get_actor_uri() && ! $activity->explicitly_addresses( $candidate ) );
}

/** Read one bounded page of accepted followers for transport expansion. */
function axismundi_activitypub_bridge_follower_page( string $actor_uri, int $page ) : array {
	$page_data = function_exists( 'axismundi_act_get_follow_collection_page' )
		? axismundi_act_get_follow_collection_page( 'object', $actor_uri, $page, 100 )
		: array( 'items' => array(), 'total' => 0, 'has_more' => false );
	/**
	 * Observe one source page while transport expands a followers address.
	 *
	 * The reader remains Activities-owned; this seam supports operational
	 * measurement without allowing a transport cap to silently truncate it.
	 */
	return (array) apply_filters( 'axismundi_activitypub_bridge_follower_page', $page_data, $actor_uri, $page );
}

/** Expand every accepted follower page; a follower collection is never a delivery cap. */
function axismundi_activitypub_bridge_follower_candidates( string $actor_uri ) : array {
	$candidates = array();
	for ( $page = 1; ; ++$page ) {
		$page_data = axismundi_activitypub_bridge_follower_page( $actor_uri, $page );
		$items     = is_array( $page_data['items'] ?? null ) ? $page_data['items'] : array();
		$candidates = array_merge( $candidates, $items );
		if ( empty( $page_data['has_more'] ) ) {
			break;
		}
	}
	return array_values( array_unique( array_map( 'strval', $candidates ) ) );
}

/** Whether an Activity is a direct submission or follow-up to a known Group. */
function axismundi_activitypub_bridge_is_direct_group_submission( Axismundi_Activity $activity ) : bool {
	if ( ! in_array( $activity->get_type(), array( 'Create', 'Update', 'Delete' ), true ) ) {
		return false;
	}
	$payload = $activity->get_payload();
	$object  = $payload['object'] ?? null;
	if ( in_array( $activity->get_type(), array( 'Update', 'Delete' ), true ) && is_string( $object ) ) { $object = array( 'audience' => $payload['audience'] ?? '' ); }
	if ( ! is_array( $object ) ) {
		return false;
	}
	$group_uri = axismundi_act_member_uri( $object['audience'] ?? '' );
	$recipients = array_merge( (array) ( $activity->get_audience()['to'] ?? array() ), (array) ( $activity->get_audience()['cc'] ?? array() ) );
	if ( '' === $group_uri || ! in_array( $group_uri, $recipients, true ) ) {
		return false;
	}
	$group = axismundi_actors_get_by_uri( $group_uri );
	// An unavailable Group must not turn a direct submission into personal follower fan-out.
	return $group instanceof Axismundi_Actor && 'Group' === $group->get_type();
}

/** Derive explicit remote Inbox recipients from one outbound Activity. */
function axismundi_activitypub_bridge_activity_inboxes( Axismundi_Activity $activity, bool $deliver_local = false ) : array {
	$candidates = array();
	foreach ( $activity->get_audience() as $members ) {
		$candidates = array_merge( $candidates, $members );
	}
	if ( in_array( $activity->get_type(), array( 'Follow', 'Block' ), true ) && $activity->get_object_uri() ) {
		$candidates[] = $activity->get_object_uri();
	}
	if ( 'Undo' === $activity->get_type() && $activity->get_object_uri() ) {
		$block = axismundi_act_get( $activity->get_object_uri() );
		if ( $block instanceof Axismundi_Activity && 'Block' === $block->get_type()
			&& $block->get_actor_uri() === $activity->get_actor_uri() && $block->get_object_uri() ) {
			$candidates[] = $block->get_object_uri();
		}
	}
	$actor         = axismundi_actors_get_by_uri( $activity->get_actor_uri() );
	$followers_uri = $actor instanceof Axismundi_Actor && $actor->is_local() && function_exists( 'axismundi_op_actor_followers_url' )
		? axismundi_op_actor_followers_url( $actor )
		: '';
	$addresses_followers = in_array( 'https://www.w3.org/ns/activitystreams#Public', $candidates, true )
		|| in_array( 'as:Public', $candidates, true )
		|| ( '' !== $followers_uri && in_array( $followers_uri, array_map( 'axismundi_actors_collection_target_uri', $candidates ), true ) );
	/*
	 * A Group submission carries Public for strict threadiverse object
	 * validation, but remains a direct inbox delivery. Its Group decides whether
	 * and how to redistribute it; the author's followers must not receive it.
	 */
	if ( $addresses_followers && ! axismundi_activitypub_bridge_is_direct_group_submission( $activity ) ) {
		$candidates = array_merge( $candidates, axismundi_activitypub_bridge_follower_candidates( $activity->get_actor_uri() ) );
	}
	if ( axismundi_activitypub_bridge_is_direct_group_submission( $activity ) ) {
		// Preserve cc on the wire, but only the Community redistributes a direct submission.
		$payload = $activity->get_payload();
		$object = is_array( $payload['object'] ?? null ) ? $payload['object'] : array();
		$candidates = array( axismundi_act_member_uri( $object['audience'] ?? $payload['audience'] ?? '' ) );
	}
	$candidates = array_values(
		array_filter(
			array_unique( array_map( 'strval', $candidates ) ),
			static fn( string $candidate ) : bool => ! axismundi_activitypub_bridge_excludes_delivery_candidate( $activity, $candidate )
		)
	);
	$inboxes = array();
	/*
	 * Followers may be arbitrarily numerous. Resolve cached Actors and their
	 * endpoint rows in bounded batches rather than issuing two or three reads
	 * for every recipient in the publication request.
	 */
	foreach ( array_chunk( $candidates, 100 ) as $batch ) {
		$resolved = axismundi_actors_get_delivery_endpoints( $batch );
		foreach ( $batch as $actor_uri ) {
			$entry = $resolved[ $actor_uri ] ?? null;
			$actor = is_array( $entry ) ? ( $entry['actor'] ?? null ) : null;
			if ( $actor instanceof Axismundi_Actor && $actor->is_local() ) {
				if ( $deliver_local ) {
					$result = axismundi_activitypub_bridge_receive_local_activity( $activity->get_uri(), $actor->get_identity_id() );
					if ( is_wp_error( $result ) ) {
						axismundi_activitypub_bridge_record_inbox_diagnostic( 'local', $activity->get_payload(), $result );
					}
				}
				continue;
			}
			$endpoints = is_array( $entry ) ? (array) ( $entry['endpoints'] ?? array() ) : array();
			$inbox     = $actor instanceof Axismundi_Actor && 'tombstone' !== $actor->get_status()
				? (string) ( $endpoints['shared_inbox'] ?? $endpoints['inbox'] ?? '' )
				: '';
			if ( '' !== $inbox ) {
				$inboxes[] = $inbox;
				continue;
			}
			/**
			 * A candidate was not deliberately excluded and did not resolve to a
			 * deliverable remote Actor. Remote Collection dereferencing is not
			 * implemented yet; expose the gap instead of dropping it silently.
			 */
			do_action( 'axismundi_activitypub_bridge_unresolved_delivery_candidate', $actor_uri, $activity );
		}
	}
	return array_values( array_unique( $inboxes ) );
}

/** Queue transport after an outbound Axismundi Activity commits. */
function axismundi_activitypub_bridge_queue_outbound( Axismundi_Activity $activity ) : void {
	if ( ! axismundi_activitypub_bridge_ready() || 'outbound' !== $activity->get_direction() ) {
		return;
	}
	$actor = axismundi_actors_get_by_uri( $activity->get_actor_uri() );
	if ( ! $actor instanceof Axismundi_Actor || ! $actor->is_local() || 'public' !== $actor->get_status() ) {
		return;
	}
	$inboxes = axismundi_activitypub_bridge_activity_inboxes( $activity, true );
	if ( empty( $inboxes ) ) {
		return;
	}
	$document = $activity->get_payload();
	$embedded = $document['object'] ?? null;
	$original = 'Announce' === $activity->get_type() && is_array( $embedded ) && is_string( $embedded['id'] ?? null )
		? axismundi_act_get( $embedded['id'] )
		: null;
	$preserve_original = $original instanceof Axismundi_Activity
		&& 'inbound' === $original->get_direction()
		&& $original->get_payload() === $embedded;
	$payload = function_exists( 'axismundi_op_finalize_activity' )
		? axismundi_op_finalize_activity( $document, $activity->get_uri(), $preserve_original )
		: new WP_Error( 'ax_bridge_activity_renderer', __( 'The Activity JSON-LD renderer is unavailable.', 'axismundi-s2s-bridge-for-activitypub' ) );
	if ( is_wp_error( $payload ) ) {
		return;
	}
	axismundi_activitypub_bridge_enqueue_delivery( $payload, axismundi_activitypub_bridge_sender( $actor ), $inboxes );
}
add_action( 'axismundi_act_activity_recorded', 'axismundi_activitypub_bridge_queue_outbound' );
// Do not let the core fallback bypass the Bridge's moderation and fan-out.
add_filter( 'axismundi_act_local_receipts_delegated', static fn( bool $delegated ): bool => $delegated || axismundi_activitypub_bridge_ready() );

/**
 * Declare ActivityPub in this site's NodeInfo document once it can actually speak it.
 *
 * The document belongs to Axismundi Actors, which knows who lives here and how much they
 * post. Whether the host federates is not something the identity registry can know: it is
 * a transport fact, so the plugin that moves traffic states it. An empty `protocols` list
 * reads as "this host does not federate", which is the correct answer while this bridge is
 * unavailable and the wrong one once it is.
 *
 * Gated on the transport claim, not the representation claim, because publishing readable
 * documents is not the same as being able to send and receive.
 *
 * @param string[] $protocols Declared protocols.
 * @return string[]
 */
function axismundi_activitypub_bridge_nodeinfo_protocols( array $protocols ) : array {
	if ( ! axismundi_activitypub_bridge_ready() || in_array( 'activitypub', $protocols, true ) ) {
		return $protocols;
	}
	$protocols[] = 'activitypub';
	return $protocols;
}
add_filter( 'axismundi_actors_nodeinfo_protocols', 'axismundi_activitypub_bridge_nodeinfo_protocols' );

/**
 * Sign a proxyUrl GET as the Actor the client named.
 *
 * Object Projections owns the read and never sees the key. The same pair checks as
 * delivery apply: no signature while the public half cannot be projected or the pair
 * no longer matches. An unsigned GET is still a correct read of a public document.
 *
 * @param array           $args  wp_safe_remote_get() arguments.
 * @param Axismundi_Actor $actor Viewing Actor.
 * @return array
 */
function axismundi_activitypub_bridge_proxy_request_args( array $args, $actor ) : array {
	if ( ! $actor instanceof Axismundi_Actor || ! $actor->is_local() || 'public' !== $actor->get_status() ) {
		return $args;
	}
	$public_key = axismundi_activitypub_bridge_public_key( $actor );
	$key        = axismundi_activitypub_bridge_private_key( $actor );
	$private    = '' !== $public_key && '' !== $key ? openssl_pkey_get_private( $key ) : false;
	$details    = false !== $private ? openssl_pkey_get_details( $private ) : false;
	if ( ! is_array( $details ) || ! hash_equals( hash( 'sha256', trim( $public_key ) ), hash( 'sha256', trim( (string) $details['key'] ) ) ) ) {
		return $args;
	}
	$args['key_id']      = axismundi_activitypub_bridge_sender( $actor )['key_id'];
	$args['private_key'] = $key;
	$args['headers']['Date'] ??= gmdate( 'D, d M Y H:i:s T' );
	return $args;
}
add_filter( 'axismundi_op_proxy_request_args', 'axismundi_activitypub_bridge_proxy_request_args', 10, 2 );
add_filter( 'axismundi_actors_remote_actor_request_args', 'axismundi_activitypub_bridge_proxy_request_args', 10, 2 );
