<?php
/** Account-policy-gated liked representation; membership belongs to Activities. */
defined( 'ABSPATH' ) || exit;

function axismundi_op_actor_liked_url( Axismundi_Actor $actor ) : string {
	return axismundi_ap_rest_url( '/actors/' . rawurlencode( $actor->get_uuid() ) . '/liked' );
}

/** A Liked preview is not a standalone Object response. */
function axismundi_op_liked_preview( array $document ) : array {
	if ( 'Tombstone' === ( $document['type'] ?? null ) ) {
		return array_intersect_key( $document, array_flip( array( 'id', 'type', 'formerType', 'deleted' ) ) );
	}
	$preview = array_intersect_key( $document, array_flip( array(
		'id', 'type', 'attributedTo', 'name', 'nameMap', 'summary', 'summaryMap', 'content', 'contentMap',
		'mediaType', 'published', 'updated', 'url', 'sensitive', 'inReplyTo', 'attachment', 'icon', 'image', 'tag',
		'replies', 'likes', 'shares',
	) ) );
	if ( 'Article' === ( $document['type'] ?? null ) ) {
		unset( $preview['content'], $preview['contentMap'], $preview['attachment'] );
	}
	foreach ( array( 'content' => 8192, 'summary' => 2048 ) as $field => $limit ) {
		$group = array_intersect_key( $preview, array_flip( array( $field, $field . 'Map' ) ) );
		if ( ! $group ) { continue; }
		$bytes = wp_json_encode( $group, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $bytes ) || strlen( $bytes ) > $limit ) { unset( $preview[ $field ], $preview[ $field . 'Map' ] ); }
	}
	if ( isset( $preview['attachment'] ) ) {
		$keys = array_flip( array( 'type', 'mediaType', 'url', 'name', 'width', 'height', 'blurhash', 'focalPoint', 'sensitive' ) );
		$values = is_array( $preview['attachment'] ) && array_is_list( $preview['attachment'] )
			? $preview['attachment'] : array( $preview['attachment'] );
		$attachments = array();
		foreach ( array_slice( $values, 0, 4 ) as $value ) {
			if ( $value instanceof stdClass ) { $value = get_object_vars( $value ); }
			$fields = is_array( $value ) ? array_intersect_key( $value, $keys ) : array();
			if ( $fields ) { $attachments[] = $fields; }
		}
		if ( $attachments ) { $preview['attachment'] = $attachments; } else { unset( $preview['attachment'] ); }
	}
	return axismundi_op_read_document_addresses( $preview );
}

function axismundi_op_liked_default_members( array $collection, ?Axismundi_Actor $viewer ) : array {
	$remaining = 512 * 1024;
	foreach ( $collection['orderedItems'] ?? array() as $index => $uri ) {
		if ( ! is_string( $uri ) ) { continue; }
		$document = axismundi_op_read_application_object_uri( $uri, $viewer, true );
		if ( ! is_array( $document ) || $uri !== ( $document['id'] ?? null ) || empty( $document['type'] ) ) { continue; }
		unset( $document['replies'], $document['likes'], $document['shares'] );
		if ( 'Tombstone' !== $document['type'] && axismundi_op_get_local_object( $uri ) ) {
			foreach ( array( 'replies', 'likes', 'shares' ) as $kind ) {
				$link = Axismundi_OP_Local_Object_Collections::url( $uri, $kind );
				if ( null !== $link ) { $document[ $kind ] = $link; }
			}
		}
		$preview = axismundi_op_liked_preview( $document );
		$bytes = wp_json_encode( $preview, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $bytes ) ) { continue; }
		if ( strlen( $bytes ) > $remaining ) { break; }
		$remaining -= strlen( $bytes );
		$collection['orderedItems'][ $index ] = $preview;
	}
	return $collection;
}

function axismundi_op_get_actor_liked( WP_REST_Request $request ) {
	$actor = axismundi_actors_get_by_uuid( (string) $request->get_url_params()['uuid'] );
	if ( ! $actor instanceof Axismundi_Actor || ! $actor->is_local() || ! axismundi_op_actor_visible( $actor )
		|| ! function_exists( 'axismundi_act_get_liked_collection_page' )
		|| ( function_exists( 'axismundi_actors_collection_attachment' ) && empty( axismundi_actors_collection_attachment( $actor, 'liked' )['attached'] ) ) ) {
		return new WP_Error( 'ax_op_liked_not_found', 'The liked collection was not found.', array( 'status' => 404 ) );
	}
	$url = axismundi_op_actor_liked_url( $actor );
	$access = axismundi_act_get_liked_collection_page( $actor->get_uri(), PHP_INT_MAX, 1 );
	if ( is_wp_error( $access ) ) { return $access; }
	$page = 1 === (int) $request['page'];
	$metadata = array( 'id' => $url, 'type' => 'OrderedCollection', 'attributedTo' => $actor->get_uri() );
	$membership = array();
	if ( $page ) {
		$before = isset( $request['before'] ) ? (int) $request['before'] : PHP_INT_MAX;
		$membership = axismundi_act_get_liked_collection_page( $actor->get_uri(), $before );
		if ( is_wp_error( $membership ) ) { return $membership; }
		$metadata['id'] = add_query_arg( 'page', 1, $url );
		if ( $before < PHP_INT_MAX ) { $metadata['id'] = add_query_arg( 'before', $before, $metadata['id'] ); }
		$metadata['type'] = 'OrderedCollectionPage';
		$metadata['partOf'] = $url;
		if ( null !== $membership['next'] ) {
			$metadata['next'] = add_query_arg( array( 'page' => 1, 'before' => $membership['next'] ), $url );
		}
	} else {
		$metadata['first'] = add_query_arg( 'page', 1, $url );
	}
	$document = axismundi_op_assemble_collection( 'ap-liked', $metadata, $membership, 'public', false );
	if ( is_wp_error( $document ) ) { return $document; }
	$document = axismundi_op_liked_default_members( $document, axismundi_op_proxy_viewer() );
	$document = array_merge( array( '@context' => axismundi_op_jsonld_context( $document ) ), $document );
	return new WP_REST_Response( $document, 200, array( 'Content-Type' => 'application/activity+json', 'Cache-Control' => 'no-store' ) );
}

function axismundi_op_register_actor_liked_route() : void {
	if ( ! function_exists( 'axismundi_act_get_liked_collection_page' ) ) { return; }
	axismundi_op_register_activitypub_read_route( '/actors/(?P<uuid>[0-9a-f-]{36})/liked', array(
		'methods' => WP_REST_Server::READABLE, 'callback' => 'axismundi_op_get_actor_liked', 'permission_callback' => '__return_true',
		'args' => array( 'page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 1 ), 'before' => array( 'type' => 'integer', 'minimum' => 1 ) ),
	) );
}
add_action( 'rest_api_init', 'axismundi_op_register_actor_liked_route' );
