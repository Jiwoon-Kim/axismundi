<?php
/**
 * Activity-backed Object likes collection projection.
 *
 * @package AxismundiObjectProjections
 */

defined( 'ABSPATH' ) || exit;

/** Read-only source for one publicly projectable object's likes collection. */
final class Axismundi_OP_Object_Likes {
	/** @param mixed $source Local object source. */
	public function __construct( private string $object_uri, private $source ) {}
	public function get_object_uri() : string { return $this->object_uri; }
	/** @return mixed */
	public function get_source() { return $this->source; }
}

/** Read-only source for one publicly projectable object's FEP-c0e0 reactions. */
final class Axismundi_OP_Object_Emoji_Reactions {
	/** @param mixed $source Local object source. */
	public function __construct( private string $object_uri, private $source ) {}
	public function get_object_uri() : string { return $this->object_uri; }
	/** @return mixed */
	public function get_source() { return $this->source; }
}

/** Read-only source for one publicly projectable object's shares collection. */
final class Axismundi_OP_Object_Shares {
	/** @param mixed $source Local object source. */
	public function __construct( private string $object_uri, private $source ) {}
	public function get_object_uri() : string { return $this->object_uri; }
	/** @return mixed */
	public function get_source() { return $this->source; }
}

/** Stable representation URI for an Object's likes collection. */
function axismundi_op_object_likes_url( string $object_uri ) : string {
	return Axismundi_OP_Local_Object_Collections::url( $object_uri, 'likes' )
		?? add_query_arg( 'object', $object_uri, axismundi_ap_rest_url( '/objects/likes' ) );
}

/** Stable representation URI for an Object's FEP-c0e0 emoji reaction collection. */
function axismundi_op_object_emoji_reactions_url( string $object_uri ) : string {
	return add_query_arg( 'object', $object_uri, axismundi_ap_rest_url( '/objects/emoji-reactions' ) );
}

/** Stable representation URI for an Object's shares collection. */
function axismundi_op_object_shares_url( string $object_uri ) : string {
	return Axismundi_OP_Local_Object_Collections::url( $object_uri, 'shares' )
		?? add_query_arg( 'object', $object_uri, axismundi_ap_rest_url( '/objects/shares' ) );
}

/** Attach the likes collection URI to a projected local object. */
function axismundi_op_add_likes_property( array $object ) : array {
	if ( function_exists( 'axismundi_act_get_like_count' ) && ! empty( $object['id'] ) ) {
		$object['likes'] = axismundi_op_object_likes_url( (string) $object['id'] );
	}
	if ( function_exists( 'axismundi_act_get_effective_reactions' ) && ! empty( $object['id'] ) ) {
		// FEP-c0e0 assigns this property the Fedibird IRI. Keep the full key so this
		// document remains valid even for peers that do not compact that context term.
		//
		// `http`, not `https`, because in JSON-LD the IRI *is* the property name and the two
		// spell different terms. The FEP writes it this way, as do the sibling namespaces it
		// uses -- `http://litepub.social/ns#`, `http://joinmastodon.org/ns#` -- so `https`
		// here would publish a property no peer is looking for.
		$object['http://fedibird.com/ns#emojiReactions'] = axismundi_op_object_emoji_reactions_url( (string) $object['id'] );
	}
	if ( function_exists( 'axismundi_act_get_announce_count' ) && ! empty( $object['id'] ) ) {
		$object['shares'] = axismundi_op_object_shares_url( (string) $object['id'] );
	}
	return $object;
}
function axismundi_op_add_post_reaction_collections( array $object, WP_Post $post ) {
	if ( ! method_exists( 'Axismundi_Act_Collections', 'post_path' ) ) {
		return axismundi_op_add_likes_property( $object );
	}
	$binding = Axismundi_OP_Post_Collection_Bindings::bind( $post, (string) ( $object['id'] ?? '' ) );
	if ( is_wp_error( $binding ) ) { return $binding; }
	if ( ! $binding ) { return $object; }
	foreach ( array( 'likes', 'shares' ) as $kind ) {
		$path = Axismundi_Act_Collections::post_path( (int) $post->ID, $kind );
		if ( null === $path ) {
			return new WP_Error( 'ax_op_post_collection_storage', 'The collection could not be registered.', array( 'status' => 503 ) );
		}
		$object[ $kind ] = axismundi_ap_rest_url( $path );
	}
	if ( function_exists( 'axismundi_act_get_effective_reactions' ) ) {
		$object['http://fedibird.com/ns#emojiReactions'] = axismundi_op_object_emoji_reactions_url( $binding['object_uri'] );
	}
	return $object;
}
add_filter( 'axismundi_op_post_article', 'axismundi_op_add_post_reaction_collections', PHP_INT_MAX, 2 );
add_filter( 'axismundi_op_core_attachment', 'axismundi_op_add_post_reaction_collections', PHP_INT_MAX, 2 );
add_filter( 'axismundi_op_media_attachment', 'axismundi_op_add_likes_property' );

/** Resolve an exact public local projection source from its canonical object URI. */
function axismundi_op_local_source_from_object_uri( string $object_uri ) {
	$parts = wp_parse_url( $object_uri );
	if ( ! is_array( $parts ) ) {
		return null;
	}
	$home = wp_parse_url( home_url( '/' ) );
	if ( ! is_array( $home ) || strtolower( (string) ( $parts['host'] ?? '' ) ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
		return null;
	}
	$query = array();
	if ( isset( $parts['query'] ) ) {
		parse_str( (string) $parts['query'], $query );
	}
	$post_id = isset( $query['p'] ) ? absint( $query['p'] ) : ( isset( $query['attachment_id'] ) ? absint( $query['attachment_id'] ) : url_to_postid( $object_uri ) );
	$source  = $post_id > 0 ? get_post( $post_id ) : null;
	if ( ! $source instanceof WP_Post ) {
		return null;
	}
	$projected = axismundi_op_transform_object( $source );
	return is_array( $projected ) && isset( $projected['id'] ) && hash_equals( (string) $projected['id'], $object_uri ) ? $source : null;
}

/** Public visibility gate for an Object likes collection. */
function axismundi_op_object_likes_visible( Axismundi_OP_Object_Likes $source ) : bool {
	return function_exists( 'axismundi_act_get_like_count' )
		&& ! is_wp_error( axismundi_op_transform_object( $source->get_source() ) );
}

/** Public visibility gate for an Object emoji-reaction collection. */
function axismundi_op_object_emoji_reactions_visible( Axismundi_OP_Object_Emoji_Reactions $source ) : bool {
	return function_exists( 'axismundi_act_get_effective_reactions' )
		&& ! is_wp_error( axismundi_op_transform_object( $source->get_source() ) );
}

/** Project a count-only collection without disclosing liker identities. */
function axismundi_op_object_likes_transform( Axismundi_OP_Object_Likes $source ) {
	$object = axismundi_op_transform_object( $source->get_source() );
	if ( is_wp_error( $object ) ) {
		return $object;
	}
	return axismundi_op_assemble_collection( 'ap-likes', array(
		'id'           => axismundi_op_object_likes_url( $source->get_object_uri() ),
		'type'         => 'OrderedCollection',
		'attributedTo' => $object['attributedTo'] ?? '',
	), array( 'total' => axismundi_op_read_collection_contract( 'ap-likes', $source->get_object_uri() ) ), 'public', true );
}

/** Project FEP-c0e0's public collection without fabricating a count-only substitute. */
function axismundi_op_object_emoji_reactions_transform( Axismundi_OP_Object_Emoji_Reactions $source ) : array {
	$object = axismundi_op_transform_object( $source->get_source() );
	if ( is_wp_error( $object ) ) {
		return $object;
	}
	/*
	 * No `as:Public` gate here, deliberately. FEP-c0e0's own examples address a reaction to
	 * the sender's followers and the object's author and nothing else, so requiring public
	 * addressing would empty this collection for exactly the implementations it exists to
	 * interoperate with. Publishing it is the point: the FEP says this URL "MUST resolve to
	 * a collection containing `Like` (with `content`) and `EmojiReact` activities".
	 *
	 * `bto`/`bcc` are the exception and are removed. A blind-copy list is addressed to
	 * people the other recipients are not meant to know about; forwarding it verbatim would
	 * disclose them to everyone who reads the collection.
	 */
	$items = array_map(
		static function ( Axismundi_Activity $activity ) : array {
			$payload = $activity->get_payload();
			unset( $payload['bto'], $payload['bcc'] );
			return $payload;
		},
		axismundi_act_get_effective_reactions( $source->get_object_uri() )
	);
	return array(
		'id'           => axismundi_op_object_emoji_reactions_url( $source->get_object_uri() ),
		'type'         => 'OrderedCollection',
		'attributedTo' => $object['attributedTo'] ?? '',
		// The ledger's true count, not the size of this bounded page.
		'totalItems'   => axismundi_act_get_reaction_activity_count( $source->get_object_uri() ),
		'orderedItems' => $items,
	);
}

/** Project a count-only shares collection without disclosing announcing Actors. */
function axismundi_op_object_shares_transform( Axismundi_OP_Object_Shares $source ) {
	$object = axismundi_op_transform_object( $source->get_source() );
	if ( is_wp_error( $object ) ) {
		return $object;
	}
	return axismundi_op_assemble_collection( 'ap-shares', array(
		'id'           => axismundi_op_object_shares_url( $source->get_object_uri() ),
		// Kept aligned with Axismundi's existing likes collection; Mastodon uses Collection.
		'type'         => 'OrderedCollection',
		'attributedTo' => $object['attributedTo'] ?? '',
	), array( 'total' => axismundi_op_read_collection_contract( 'ap-shares', $source->get_object_uri() ) ), 'public', true );
}

/** Register the collection transformer. */
function axismundi_op_register_reaction_transformer() : void {
	if ( ! function_exists( 'axismundi_act_get_like_count' ) && ! function_exists( 'axismundi_act_get_announce_count' ) ) {
		return;
	}
	if ( function_exists( 'axismundi_act_get_like_count' ) ) {
		axismundi_op_register_collection_transformer(
			'axismundi-object-likes',
			array(
				'supports'       => static fn( $source ) : bool => $source instanceof Axismundi_OP_Object_Likes,
				'collection_uri' => static fn( Axismundi_OP_Object_Likes $source ) : string => axismundi_op_object_likes_url( $source->get_object_uri() ),
				'transform'      => 'axismundi_op_object_likes_transform',
				'visible'        => 'axismundi_op_object_likes_visible',
				'priority'       => 5,
			)
		);
	}
	if ( function_exists( 'axismundi_act_get_effective_reactions' ) ) {
		axismundi_op_register_collection_transformer(
			'axismundi-object-emoji-reactions',
			array(
				'supports'       => static fn( $source ) : bool => $source instanceof Axismundi_OP_Object_Emoji_Reactions,
				'collection_uri' => static fn( Axismundi_OP_Object_Emoji_Reactions $source ) : string => axismundi_op_object_emoji_reactions_url( $source->get_object_uri() ),
				'transform'      => 'axismundi_op_object_emoji_reactions_transform',
				'visible'        => 'axismundi_op_object_emoji_reactions_visible',
				'priority'       => 5,
			)
		);
	}
	if ( function_exists( 'axismundi_act_get_announce_count' ) ) {
		axismundi_op_register_collection_transformer(
			'axismundi-object-shares',
			array(
				'supports'       => static fn( $source ) : bool => $source instanceof Axismundi_OP_Object_Shares,
				'collection_uri' => static fn( Axismundi_OP_Object_Shares $source ) : string => axismundi_op_object_shares_url( $source->get_object_uri() ),
				'transform'      => 'axismundi_op_object_shares_transform',
				'visible'        => static fn( Axismundi_OP_Object_Shares $source ) : bool => function_exists( 'axismundi_act_get_announce_count' ) && ! is_wp_error( axismundi_op_transform_object( $source->get_source() ) ),
				'priority'       => 5,
			)
		);
	}
}
add_action( 'axismundi_op_register_transformers', 'axismundi_op_register_reaction_transformer' );

/**
 * Register the public Object interaction-collection routes.
 *
 * All three live here rather than beside their transformers because a REST route only exists if it
 * is registered on `rest_api_init`. The transformer action is fired lazily and memoized on first
 * projection use, which in a REST request is after routing has already been decided — a route
 * registered from there is never dispatchable, and WordPress says so through `_doing_it_wrong`
 * only when `WP_DEBUG` is on.
 *
 * @return void
 */
function axismundi_op_register_object_collection_routes() : void {
	if ( function_exists( 'axismundi_act_get_effective_reactions' ) ) {
		axismundi_op_register_activitypub_read_route(
			'/objects/emoji-reactions',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'axismundi_op_get_object_emoji_reactions',
				'permission_callback' => '__return_true',
				'args'                => array( 'object' => array( 'required' => true, 'type' => 'string', 'format' => 'uri' ) ),
			)
		);
	}
	if ( function_exists( 'axismundi_act_get_like_count' ) ) {
		axismundi_op_register_activitypub_read_route(
			'/objects/likes',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'axismundi_op_get_object_likes',
				'permission_callback' => '__return_true',
				'args'                => array( 'object' => array( 'required' => true, 'type' => 'string', 'format' => 'uri' ) ),
			)
		);
	}
	if ( function_exists( 'axismundi_act_get_announce_count' ) ) {
		axismundi_op_register_activitypub_read_route(
			'/objects/shares',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => 'axismundi_op_get_object_shares',
				'permission_callback' => '__return_true',
				'args'                => array( 'object' => array( 'required' => true, 'type' => 'string', 'format' => 'uri' ) ),
			)
		);
	}
}
add_action( 'rest_api_init', 'axismundi_op_register_object_collection_routes' );

final class Axismundi_OP_Local_Reaction_Collection {
	public static function read( WP_REST_Request $request, array $row, string $kind ) {
		$uri = $row['object_uri'];
		$viewer = axismundi_op_proxy_viewer();
		$parent = axismundi_op_read_application_object_uri( $uri, $viewer, true );
		$root = Axismundi_OP_Local_Object_Collections::url( $uri, $kind );
		if ( ! is_array( $parent ) || null === $root || 'Tombstone' === ( $parent['type'] ?? null ) ) {
			return new WP_Error( 'ax_ap_resource_not_found', 'ActivityPub collection not found.', array( 'status' => 404 ) );
		}
		return self::render( $request, $uri, $kind, $root, $viewer );
	}

	public static function render( WP_REST_Request $request, string $uri, string $kind, string $root, ?Axismundi_Actor $viewer ) {
		$type = 'likes' === $kind ? 'Like' : 'Announce';
		$page = ! empty( $request['page'] );
		$cursor = (string) $request['cursor'];
		$boundary = '' === $cursor ? null : axismundi_act_parse_feed_cursor( $cursor );
		if ( '' !== $cursor && ( ! $page || null === $boundary || $boundary['id'] < 1 ) ) {
			return new WP_Error( 'ax_op_reaction_cursor', 'Invalid collection cursor.', array( 'status' => 400 ) );
		}
		$seen = array();
		$items = array();
		$total = 0;
		$next_cursor = '';
		foreach ( Axismundi_Act_Collections::object_reactions( $uri, $type ) as [ 'activity' => $activity, 'time' => $time ] ) {
			$author = $activity->get_actor_uri();
			if ( isset( $seen[ $author ] ) ) { continue; }
			$document = $activity->get_payload();
			$own = $viewer && $viewer->get_uri() === $author;
			if ( ! axismundi_act_has_public_audience( $activity ) &&
				( ! $viewer || ! axismundi_op_application_actor_can_read( $document, $author, $viewer ) ) ) { continue; }
			$seen[ $author ] = true;
			++$total;
			if ( ! $page ) { continue; }
			// A cursor denotes a position even if the Activity at that position is no longer visible.
			if ( $boundary && array( $time, $activity->get_id() ) >= array( $boundary['time'], $boundary['id'] ) ) { continue; }
			if ( count( $items ) > 50 ) { continue; }
			$member = array( 'id' => $activity->get_uri(), 'type' => $type, 'actor' => $author, 'object' => $uri );
			if ( is_string( $document['published'] ?? null ) ) { $member['published'] = $document['published']; }
			if ( $own ) { $member += array_intersect_key( $document, array( 'bto' => true, 'bcc' => true ) ); }
			$items[] = $member;
			if ( 50 === count( $items ) ) { $next_cursor = $time . '@' . $activity->get_id(); }
		}
		// add_query_arg() does not encode values; the cursor's time has a space, and an IRI cannot.
		$id = $page ? add_query_arg( array_filter( array( 'page' => 1, 'cursor' => rawurlencode( $cursor ) ) ), $root ) : $root;
		$data = array(
			'@context' => 'https://www.w3.org/ns/activitystreams',
			'id' => $id,
			'type' => $page ? 'OrderedCollectionPage' : 'OrderedCollection',
			'totalItems' => $total,
		);
		if ( $page ) {
			$data['partOf'] = $root;
			$data['orderedItems'] = array_slice( $items, 0, 50 );
			if ( count( $items ) > 50 ) {
				$data['next'] = add_query_arg( array( 'page' => 1, 'cursor' => rawurlencode( $next_cursor ) ), $root );
			}
		} elseif ( $total > 0 ) {
			$data['first'] = add_query_arg( 'page', 1, $root );
		}
		$response = rest_ensure_response( $data );
		$response->header( 'Content-Type', 'application/activity+json; charset=' . get_option( 'blog_charset' ) );
		$response->header( 'Cache-Control', 'private, no-store' );
		return $response;
	}
}

/** Serve one public local Object likes collection. */
function axismundi_op_get_object_likes( WP_REST_Request $request ) {
	$uri    = trim( (string) $request['object'] );
	if ( class_exists( 'Axismundi_Act_Collections' ) && ( $row = axismundi_op_get_local_object( $uri ) ) ) {
		return Axismundi_OP_Local_Reaction_Collection::read( $request, $row, 'likes' );
	}
	if ( method_exists( 'Axismundi_Act_Collections', 'post_path' ) && null !== ( $alias = Axismundi_OP_Post_Collection_Bindings::alias( $request, $uri, 'likes' ) ) ) {
		return $alias;
	}
	$source = axismundi_op_authoritative_source_from_object_uri( $uri );
	if ( null === $source ) {
		return new WP_Error( 'ax_op_likes_not_found', __( 'The Object likes collection was not found.', 'axismundi-object-projections' ), array( 'status' => 404 ) );
	}
	$collection = axismundi_op_transform_collection( new Axismundi_OP_Object_Likes( $uri, $source ) );
	if ( is_wp_error( $collection ) ) {
		return $collection;
	}
	$response = rest_ensure_response( $collection );
	$response->header( 'Content-Type', 'application/activity+json; charset=' . get_option( 'blog_charset' ) );
	$response->header( 'Cache-Control', 'public, max-age=60' );
	return $response;
}

/** Serve one public local Object's FEP-c0e0 emoji reaction collection. */
function axismundi_op_get_object_emoji_reactions( WP_REST_Request $request ) {
	$uri    = trim( (string) $request['object'] );
	$source = axismundi_op_authoritative_source_from_object_uri( $uri );
	if ( null === $source ) {
		return new WP_Error( 'ax_op_emoji_reactions_not_found', __( 'The Object emoji reaction collection was not found.', 'axismundi-object-projections' ), array( 'status' => 404 ) );
	}
	$collection = axismundi_op_transform_collection( new Axismundi_OP_Object_Emoji_Reactions( $uri, $source ) );
	if ( is_wp_error( $collection ) ) {
		return $collection;
	}
	$response = rest_ensure_response( $collection );
	$response->header( 'Content-Type', 'application/activity+json; charset=' . get_option( 'blog_charset' ) );
	$response->header( 'Cache-Control', 'public, max-age=60' );
	return $response;
}

/** Serve one public local Object shares collection. */
function axismundi_op_get_object_shares( WP_REST_Request $request ) {
	$uri    = trim( (string) $request['object'] );
	if ( class_exists( 'Axismundi_Act_Collections' ) && ( $row = axismundi_op_get_local_object( $uri ) ) ) {
		return Axismundi_OP_Local_Reaction_Collection::read( $request, $row, 'shares' );
	}
	if ( method_exists( 'Axismundi_Act_Collections', 'post_path' ) && null !== ( $alias = Axismundi_OP_Post_Collection_Bindings::alias( $request, $uri, 'shares' ) ) ) {
		return $alias;
	}
	$source = axismundi_op_authoritative_source_from_object_uri( $uri );
	if ( null === $source ) {
		return new WP_Error( 'ax_op_shares_not_found', __( 'The Object shares collection was not found.', 'axismundi-object-projections' ), array( 'status' => 404 ) );
	}
	$collection = axismundi_op_transform_collection( new Axismundi_OP_Object_Shares( $uri, $source ) );
	if ( is_wp_error( $collection ) ) {
		return $collection;
	}
	$response = rest_ensure_response( $collection );
	$response->header( 'Content-Type', 'application/activity+json; charset=' . get_option( 'blog_charset' ) );
	$response->header( 'Cache-Control', 'public, max-age=60' );
	return $response;
}

/** Back-compat name for the remote cache's public-listing predicate. */
function axismundi_op_remote_object_is_announceable( array $row ) : bool {
	return axismundi_op_remote_object_is_publicly_listable( $row );
}

/** Supply the fail-closed Announce visibility decision owned by the object layer. */
function axismundi_op_can_announce_object( $allowed, Axismundi_Actor $actor, string $object_uri ) {
	$source = axismundi_op_local_source_from_object_uri( $object_uri );
	if ( null !== $source ) {
		return true;
	}
	$row = function_exists( 'axismundi_op_get_remote_object' ) ? axismundi_op_get_remote_object( $object_uri, false ) : null;
	return is_array( $row ) && axismundi_op_remote_object_is_announceable( $row )
		? true
		: $allowed;
}
add_filter( 'axismundi_act_can_announce_object', 'axismundi_op_can_announce_object', 10, 3 );

/** Resolve an announceable object's canonical URI and author without network access. */
function axismundi_op_resolve_announce_target( $target, string $object_uri ) {
	$source = axismundi_op_local_source_from_object_uri( $object_uri );
	if ( null !== $source ) {
		$object = axismundi_op_transform_object( $source );
		if ( is_array( $object ) && ! empty( $object['attributedTo'] ) ) {
			return array( 'object_uri' => $object_uri, 'recipient_uri' => axismundi_act_object_publisher_uri( $object ), 'recipient_uris' => axismundi_act_attribution_uris( $object['attributedTo'] ), 'source' => $source );
		}
	}
	$row = function_exists( 'axismundi_op_get_remote_object' ) ? axismundi_op_get_remote_object( $object_uri, false ) : null;
	if ( is_array( $row ) && axismundi_op_remote_object_is_announceable( $row ) ) {
		return array( 'object_uri' => $object_uri, 'recipient_uri' => axismundi_act_object_publisher_uri( $row['payload'] ?? array() ), 'recipient_uris' => axismundi_act_attribution_uris( $row['payload']['attributedTo'] ?? $row['attributed_to_uri'] ), 'source' => $row );
	}
	return $target;
}
add_filter( 'axismundi_act_resolve_announce_target', 'axismundi_op_resolve_announce_target', 10, 2 );
