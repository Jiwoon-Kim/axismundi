<?php
/** Session-authorized application reads. Never fetch remote sources. */
defined( 'ABSPATH' ) || exit;

/** Extract exact addressing identities, not Mention tags or display URLs. */
function axismundi_op_application_recipient_uris( $value ) : array {
	if ( $value instanceof stdClass ) { $value = get_object_vars( $value ); }
	if ( is_string( $value ) ) { return array( $value ); }
	if ( ! is_array( $value ) ) { return array(); }
	if ( isset( $value['id'] ) ) { return is_string( $value['id'] ) ? array( $value['id'] ) : array(); }
	$uris = array();
	foreach ( $value as $member ) {
		if ( $member instanceof stdClass ) { $member = get_object_vars( $member ); }
		if ( is_string( $member ) ) { $uris[] = $member; }
		elseif ( is_array( $member ) && is_string( $member['id'] ?? null ) ) { $uris[] = $member['id']; }
	}
	return array_values( array_unique( $uris ) );
}

/** A current Actor must be an author, an explicit recipient, or an accepted follower. */
function axismundi_op_application_actor_can_read( array $document, string $author_uri, Axismundi_Actor $viewer, bool $local = false ) : bool {
	$viewer_uri = $viewer->get_uri();
	if ( '' !== $author_uri && $author_uri === $viewer_uri ) { return true; }
	if ( $local && in_array( $viewer_uri, Axismundi_OP_Local_Members::attributions( $document['attributedTo'] ?? null ), true ) ) { return true; }
	$recipients = array();
	foreach ( $local ? axismundi_op_local_addressing_properties() : array( 'to', 'cc', 'bto', 'bcc' ) as $field ) {
		$recipients = array_merge( $recipients, axismundi_op_application_recipient_uris( $document[ $field ] ?? null ) );
	}
	if ( in_array( $viewer_uri, $recipients, true ) ) { return true; }
	$author = '' !== $author_uri ? axismundi_actors_get_by_uri( $author_uri ) : null;
	$followers = $author ? axismundi_actors_get_endpoint( $author, 'followers' ) : '';
	if ( '' === $followers || ! in_array( axismundi_actors_collection_target_uri( $followers ), array_map( 'axismundi_actors_collection_target_uri', $recipients ), true ) || ! function_exists( 'axismundi_act_get_relation' ) ) { return false; }
	$relation = axismundi_act_get_relation( 'follow', $viewer_uri, $author_uri );
	return is_array( $relation ) && 'accepted' === $relation['state'];
}

/** Select blind recipients from a readable document, based on its own authorship. */
function axismundi_op_application_blind_members( array $document, string $author_field, string $viewer_uri ) : array {
	if ( '' === $viewer_uri || ! in_array( $viewer_uri, axismundi_op_application_recipient_uris( $document[ $author_field ] ?? null ), true ) ) {
		return array();
	}
	return array_intersect_key( $document, array( 'bto' => true, 'bcc' => true ) );
}

/** Explicit private reads are local-only; legacy browser readers retain their selection. */
function axismundi_op_read_application_object( int $id, ?Axismundi_Actor $viewer = null ) {
	$explicit = null !== $viewer;
	$public = axismundi_op_read_object_jsonld( $id );
	if ( is_wp_error( $public ) ? 'ax_op_object_read_not_found' !== $public->get_error_code() : ! $explicit ) { return $public; }
	$object = axismundi_op_get_object_by_identity( $id );
	if ( ! $object || ! in_array( $object['status'], array( 'public', 'tombstone' ), true ) ) { return $public; }
	$uri = $object['canonical_uri'];
	// Source ownership must match the index; a URI alone does not grant disclosure.
	$local = 'axismundi-object-projections' === $object['source_owner'] && 'local-object' === $object['source_kind'];
	$blind = array();
	if ( $local ) {
		$row = axismundi_op_get_local_object( $uri );
		if ( ! $row || (int) $row['id'] !== (int) $object['source_ref'] ) { return $public; }
		$document = $row['document'];
		$public_tombstone = axismundi_op_local_object_is_deleted( $row ) && ! empty( $row['publicly_readable'] );
		if ( $viewer && $row['authority_uri'] === $viewer->get_uri() && axismundi_actors_can_act_as( $viewer, get_current_user_id() ) ) {
			$blind = array_intersect_key( $document, array( 'bto' => true, 'bcc' => true ) );
		}
		if ( ! is_wp_error( $public ) ) {
			return axismundi_op_read_document_addresses( $public + $blind, (bool) $blind );
		}
	} elseif ( null === $viewer && 'remote' === $object['origin'] && 'axismundi-object-projections' === $object['source_owner'] && 'remote-object-cache' === $object['source_kind'] ) {
		$source = axismundi_op_load_registered_remote_source( $object, $object );
		if ( ! $source ) { return $public; }
		$row = $source->get_row();
		if ( 'active' !== $row['object_status'] ) { return $public; }
		$document = $row['payload'] ?? array();
		$public_tombstone = false;
	} else {
		// Unpublished Core posts remain unavailable; Actor selection is not edit_post.
		return $public;
	}
	if ( ! $public_tombstone ) {
		if ( ! is_user_logged_in() ) { return $public; }
		if ( null === $viewer ) {
			$selection = axismundi_actors_resolve_account_selection( get_current_user_id(), null, '', false, true );
			if ( is_wp_error( $selection ) ) {
				return new WP_Error( 'ax_op_actor_selection_required', 'Choose an available Account to read this Object.', array( 'status' => 403 ) );
			}
			$viewer = $selection['actor'];
		} elseif ( ! axismundi_actors_can_act_as( $viewer, get_current_user_id() ) ) {
			return $public;
		}
		$basis = $local && axismundi_op_local_object_is_deleted( $row ) ? Axismundi_OP_Local_Members::addressing( (int) $row['id'] ) : $document;
		if ( ! axismundi_op_application_actor_can_read( $basis, (string) ( $row[ $local ? 'authority_uri' : 'attributed_to_uri' ] ?? '' ), $viewer, $local ) ) { return $public; }
	}
	if ( $local ) {
		if ( 'active' !== $row['object_status'] && ! axismundi_op_local_object_is_deleted( $row ) ) { return $public; }
		$document = $row['document'];
	} else {
		$document = axismundi_op_read_remote_jsonld_source( $source, $object, $object )['document'];
	}
	if ( ( $document['id'] ?? '' ) !== $uri || ( $document['type'] ?? '' ) !== $object['as2_type'] ) {
		return new WP_Error( 'ax_op_object_read_mismatch', 'The source contradicts its registered identity or type.', array( 'status' => 409 ) );
	}
	return axismundi_op_read_document_addresses( $document, (bool) $blind );
}

/** Read one exact URI for the authenticated Object batch without a registry lookup. */
function axismundi_op_read_application_object_uri( string $uri, ?Axismundi_Actor $viewer, bool $local_only = false ) {
	$row = axismundi_op_get_local_object( $uri );
	if ( $row ) {
		$document = $row['document'];
		$deleted = axismundi_op_local_object_is_deleted( $row );
		$type = $deleted ? 'Tombstone' : $row['object_type'];
		if ( ! is_array( $document ) || ( $document['id'] ?? null ) !== $uri || ( $document['type'] ?? null ) !== $type ) {
			return new WP_Error( 'ax_op_object_read_mismatch', 'The source contradicts its stored identity or type.', array( 'status' => 409 ) );
		}
		$may_act = $viewer && axismundi_actors_can_act_as( $viewer, get_current_user_id() );
		$authority = $may_act && $row['authority_uri'] === $viewer->get_uri();
		if ( ! empty( $row['publicly_readable'] ) ) {
			$public = axismundi_op_read_document_addresses( $document );
			return $authority
				? axismundi_op_read_document_addresses( $public + array_intersect_key( $document, array( 'bto' => true, 'bcc' => true ) ), true )
				: $public;
		}
		$basis = $deleted ? Axismundi_OP_Local_Members::addressing( (int) $row['id'] ) : $document;
		if ( ! $may_act || ! axismundi_op_application_actor_can_read( $basis, $row['authority_uri'], $viewer, true ) ) { return null; }
		return axismundi_op_read_document_addresses( $document, $authority );
	}
	$query = wp_parse_url( $uri, PHP_URL_QUERY );
	if ( is_string( $query ) ) {
		parse_str( $query, $parts );
		foreach ( array( 'p', 'page_id', 'attachment_id' ) as $key ) {
			if ( ! isset( $parts[ $key ] ) || ! is_string( $parts[ $key ] ) || ! ctype_digit( $parts[ $key ] ) ) { continue; }
			$post = get_post( (int) $parts[ $key ] );
			$profile = $post instanceof WP_Post ? axismundi_op_local_object_profile( $post ) : null;
			if ( ! $profile || $uri !== ( $profile['uri'] ?? null ) ) { continue; }
			$result = axismundi_op_read_local_jsonld_source( $post, array(), array() );
			if ( is_wp_error( $result ) ) { return 404 === ( $result->get_error_data()['status'] ?? null ) ? null : $result; }
			$document = $result['document'] ?? null;
			return is_array( $document ) && $uri === ( $document['id'] ?? null ) && $profile['type'] === ( $document['type'] ?? null )
				? axismundi_op_read_document_addresses( $document )
				: new WP_Error( 'ax_op_object_read_mismatch', 'The source contradicts its profile identity or type.', array( 'status' => 409 ) );
		}
	}
	if ( $local_only ) { return null; }
	$row = axismundi_op_get_remote_object( $uri, false );
	if ( $row && $uri === $row['object_uri'] && axismundi_op_cached_object_publicly_viewable( $row ) ) {
		$source = new Axismundi_Op_Remote_Source( $row );
		$document = axismundi_op_read_remote_jsonld_source( $source, array(), array() )['document'];
		$type = 'tombstone' === $row['object_status'] ? 'Tombstone' : $row['object_type'];
		return is_array( $document ) && $uri === ( $document['id'] ?? null ) && $type === ( $document['type'] ?? null )
			? axismundi_op_read_document_addresses( $document )
			: new WP_Error( 'ax_op_object_read_mismatch', 'The cached source contradicts its identity or type.', array( 'status' => 409 ) );
	}
	// Extension-owned identities (for example Note permalinks) still need their resolver
	// migrated before the registry can be retired.
	$object = axismundi_op_get_object_by_uri( $uri );
	if ( ! $object || in_array( $object['source_owner'], array( 'wordpress-core', 'axismundi-object-projections' ), true ) ) { return null; }
	$result = axismundi_op_read_application_object( (int) $object['id'], $viewer );
	return is_wp_error( $result ) && 404 === ( $result->get_error_data()['status'] ?? null ) ? null : $result;
}

/** Authenticate application reads before resolving any protected identities. */
function axismundi_op_application_read_user( WP_REST_Request $request ) {
	$user = get_current_user_id();
	if ( ! $user ) {
		return new WP_Error( 'ax_op_read_auth', 'Authentication is required.', array( 'status' => 401 ) );
	}
	if ( ! rest_get_authenticated_app_password() && ! wp_verify_nonce( (string) $request->get_header( 'X-WP-Nonce' ), 'wp_rest' ) ) {
		return new WP_Error( 'ax_op_read_auth', 'Cookie authentication requires a REST nonce.', array( 'status' => 403 ) );
	}
	return $user;
}

/** Resolve exactly the requested local Actor, never the browser selection. */
function axismundi_op_application_explicit_actor( WP_REST_Request $request ) {
	$user = axismundi_op_application_read_user( $request );
	if ( is_wp_error( $user ) ) { return $user; }
	$uri = $request->get_query_params()['actor'] ?? null;
	if ( ! is_string( $uri ) || '' === $uri ) {
		return new WP_Error( 'ax_op_read_actor_required', 'Specify the canonical Actor URI in the actor query parameter.', array( 'status' => 400 ) );
	}
	$actor = axismundi_actors_get_by_uri( $uri );
	if ( ! $actor instanceof Axismundi_Actor || ! $actor->is_local() || $actor->get_uri() !== $uri
		|| ! axismundi_actors_can_act_as( $actor, $user ) ) {
		return new WP_Error( 'ax_op_read_actor_forbidden', 'The principal cannot use this Actor.', array( 'status' => 403 ) );
	}
	return $actor;
}

function axismundi_op_application_actor_document( Axismundi_Actor $actor ) {
	$uri = $actor->get_uri();
	$document = axismundi_op_actor_transform( $actor );
	return axismundi_op_finalize_object( $document, $uri, true );
}

function axismundi_op_application_read_ids( WP_REST_Request $request ) {
	$value = $request->get_query_params()['ids'] ?? null;
	if ( ! is_string( $value ) || strlen( $value ) > 6000 ) {
		return new WP_Error( 'ax_op_read_invalid_ids', 'Supply a comma-separated ids parameter of at most 6000 bytes.', array( 'status' => 400 ) );
	}
	$ids = explode( ',', $value, 21 );
	if ( count( $ids ) > 20 ) {
		return new WP_Error( 'ax_op_read_invalid_ids', 'Request at most 20 IDs.', array( 'status' => 400 ) );
	}
	foreach ( $ids as $uri ) {
		if ( ! preg_match( '~^[a-z][a-z0-9+.-]*:[^\x00-\x20\x7f]+$~iD', $uri ) ) {
			return new WP_Error( 'ax_op_read_invalid_ids', 'Each ID must be a nonempty absolute URI.', array( 'status' => 400 ) );
		}
	}
	return array_unique( $ids );
}

function axismundi_op_application_id_collection( WP_REST_Request $request, string $resource, Closure $read ) {
	$ids = axismundi_op_application_read_ids( $request );
	if ( is_wp_error( $ids ) ) { return $ids; }
	$items = array();
	foreach ( $ids as $uri ) {
		$item = $read( $uri );
		if ( is_wp_error( $item ) ) { return $item; }
		if ( is_array( $item ) ) { $items[] = $item; }
	}
	return axismundi_op_application_collection_response( $resource, $items );
}

function axismundi_op_application_collection_response( string $resource, array $items, ?string $next = null ) : WP_REST_Response {
	$document = array(
		'@context'     => 'https://www.w3.org/ns/activitystreams',
		'type'         => 'OrderedCollection',
		'url'          => axismundi_ap_rest_url( '/' . $resource ),
		'orderedItems' => $items,
	);
	if ( null !== $next ) { $document['next'] = $next; }
	return new WP_REST_Response(
		$document,
		200,
		axismundi_op_application_read_headers() + array( 'Content-Type' => 'application/activity+json' )
	);
}

function axismundi_op_application_object_collection( WP_REST_Request $request ) {
	global $wpdb;
	$query = $request->get_query_params();
	if ( array_diff( array_keys( $query ), array( 'type', 'attributedTo', 'cursor', 'rest_route' ) ) ) {
		return new WP_Error( 'ax_op_object_list_arguments', 'Use type, attributedTo and cursor for the Object list.', array( 'status' => 400 ) );
	}
	$types = array();
	if ( array_key_exists( 'type', $query ) ) {
		$types = is_string( $query['type'] ) ? explode( ',', $query['type'], 21 ) : array( '' );
		if ( count( $types ) > 20 || array_diff( $types, array_keys( axismundi_op_vocabulary_types() ) ) ) {
			return new WP_Error( 'ax_op_object_list_type', 'Supply registered AS2 types with exact spelling.', array( 'status' => 400 ) );
		}
		$types = array_values( array_unique( $types ) );
	}
	$attributed = $query['attributedTo'] ?? null;
	if ( null !== $attributed && ( ! is_string( $attributed ) || ! preg_match( '~^[a-z][a-z0-9+.-]*:[^\x00-\x20\x7f]+$~iD', $attributed ) ) ) {
		return new WP_Error( 'ax_op_object_list_attribution', 'Supply one attributedTo URI.', array( 'status' => 400 ) );
	}
	$cursor = $query['cursor'] ?? null;
	if ( null !== $cursor && ( ! is_string( $cursor ) || ! ctype_digit( $cursor ) || (int) $cursor < 1 || (string) (int) $cursor !== $cursor ) ) {
		return new WP_Error( 'ax_op_object_list_cursor', 'Invalid Object collection cursor.', array( 'status' => 400 ) );
	}
	if ( '2' !== get_option( 'ax_op_local_objects_schema', '' ) ) { return new WP_Error( 'ax_op_object_list_unavailable', 'The local Object store is unavailable.', array( 'status' => 503 ) ); }
	$args = array( axismundi_op_local_objects_table() );
	$actors = function_exists( 'axismundi_actors_acting_actor_options' ) ? axismundi_actors_acting_actor_options( get_current_user_id() ) : array();
	$where = Axismundi_OP_Local_Members::visible( $actors, $args ) . " AND (o.object_status='active' OR (o.object_status='tombstone' AND o.publicly_readable=1))";
	if ( null !== $cursor ) { $where .= ' AND o.id<%d'; $args[] = (int) $cursor; }
	if ( null !== $attributed ) {
		$where .= ' AND EXISTS (SELECT 1 FROM %i m WHERE m.local_object_id=o.id AND m.actor_uri_hash=%s AND BINARY m.actor_uri=BINARY %s)';
		array_push( $args, Axismundi_OP_Local_Members::table(), hash( 'sha256', $attributed ), $attributed );
	}
	if ( $types ) {
		$where .= " AND (CASE WHEN o.object_status='tombstone' THEN 'Tombstone' ELSE o.object_type END) IN (" . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')';
		array_push( $args, ...$types );
	}
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT o.* FROM %i o WHERE {$where} ORDER BY o.id DESC LIMIT 21", $args ), ARRAY_A );
	if ( $wpdb->last_error ) { return new WP_Error( 'ax_op_object_list_failed', 'Could not query the local Object store.', array( 'status' => 500 ) ); }
	$items = array();
	foreach ( array_slice( $rows, 0, 20 ) as $row ) {
		$row['document'] = json_decode( $row['document_json'], true );
		if ( ! is_array( $row['document'] ) ) { return new WP_Error( 'ax_op_object_list_document', 'Could not read a local Object document.', array( 'status' => 500 ) ); }
		$items[] = axismundi_op_read_document_addresses( axismundi_op_transform_local_body( new Axismundi_OP_Local_Source( $row ) ) );
	}
	$next = count( $rows ) > 20 ? add_query_arg( array_map( 'rawurlencode', array_intersect_key( $query, array_flip( array( 'type', 'attributedTo' ) ) )
		+ array( 'cursor' => (string) $rows[19]['id'] ) ), axismundi_ap_rest_url( '/objects' ) ) : null;
	return axismundi_op_application_collection_response( 'objects', $items, $next );
}

function axismundi_op_application_read_headers() : array {
	return array( 'Cache-Control' => 'private, no-store', 'Vary' => 'Authorization, Cookie, X-WP-Nonce', 'X-Content-Type-Options' => 'nosniff' );
}

/** Public registry directory, not the requesting principal's Account inventory. */
function axismundi_op_application_actor_collection( WP_REST_Request $request ) {
	global $wpdb;
	$query = $request->get_query_params();
	if ( array_diff( array_keys( $query ), array( 'type', 'origin', 'cursor', 'rest_route' ) ) ) {
		return new WP_Error( 'ax_op_actor_list_arguments', 'Use type, origin and cursor for the Actor directory, or ids for an authenticated lookup.', array( 'status' => 400 ) );
	}
	$origin = $query['origin'] ?? 'local';
	if ( ! is_string( $origin ) || ! in_array( $origin, array( 'local', 'remote' ), true ) ) {
		return new WP_Error( 'ax_op_actor_list_origin', 'Origin must be local or remote.', array( 'status' => 400 ) );
	}
	$types = array();
	if ( isset( $query['type'] ) ) {
		$types = is_string( $query['type'] ) ? explode( ',', $query['type'], 6 ) : array( '' );
		if ( array_diff( $types, array( 'Person', 'Group', 'Organization', 'Service', 'Application' ) ) ) {
			return new WP_Error( 'ax_op_actor_list_type', 'Use exact Actor type names: Person, Group, Organization, Service, Application.', array( 'status' => 400 ) );
		}
		$types = array_values( array_unique( $types ) );
	}
	$cursor = $query['cursor'] ?? null;
	if ( null !== $cursor && ( ! is_string( $cursor ) || ! ctype_digit( $cursor ) || (int) $cursor < 1 || (string) (int) $cursor !== $cursor ) ) {
		return new WP_Error( 'ax_op_actor_list_cursor', 'Invalid Actor directory cursor.', array( 'status' => 400 ) );
	}
	$where = "origin=%s AND status='public'";
	$args = array( axismundi_actors_actors_table(), $origin );
	if ( $types ) {
		$where .= ' AND actor_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')';
		array_push( $args, ...$types );
	}
	if ( null !== $cursor ) { $where .= ' AND id < %d'; $args[] = (int) $cursor; }
	$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE {$where} ORDER BY id DESC LIMIT 21", $args ) );
	if ( $wpdb->last_error ) { return new WP_Error( 'ax_op_actor_list_failed', 'Actor directory query failed.', array( 'status' => 500 ) ); }
	$items = array();
	foreach ( array_slice( $ids, 0, 20 ) as $id ) {
		$actor = axismundi_actors_get_by_identity( (int) $id );
		if ( ! $actor || ! axismundi_actors_is_public_profile( $actor ) || $actor->is_local() !== ( 'local' === $origin )
			|| ( $types && ! in_array( $actor->get_type(), $types, true ) ) ) { continue; }
		$document = $actor->is_local() ? axismundi_op_application_actor_document( $actor )
			: json_decode( (string) axismundi_actors_get_meta( (int) $id, 'remote_payload' ) );
		if ( $document instanceof stdClass ) { $document = get_object_vars( $document ); }
		if ( ! is_array( $document ) || ( $document['id'] ?? null ) !== $actor->get_uri() ) { continue; }
		$items[] = $document;
	}
	$next = count( $ids ) > 20 ? add_query_arg( array_map( 'rawurlencode', array_intersect_key( $query, array_flip( array( 'type', 'origin' ) ) )
		+ array( 'cursor' => (string) $ids[19] ) ), axismundi_ap_rest_url( '/actors' ) ) : null;
	return axismundi_op_application_collection_response( 'actors', $items, $next );
}

/** A separate application surface; the public AP and registry read routes stay unchanged. */
add_action( 'rest_api_init', static function () : void {
	register_rest_route( AXISMUNDI_AP_ID_NAMESPACE, '/actors', array( array(
		'methods' => WP_REST_Server::READABLE,
		'permission_callback' => '__return_true',
		'callback' => static function ( WP_REST_Request $request ) {
			if ( array_key_exists( 'context', $request->get_query_params() ) ) {
				return class_exists( 'Axismundi_Actors_CMS' ) ? Axismundi_Actors_CMS::listing( $request )
					: new WP_Error( 'ax_actor_ledger_unavailable', 'The Actor ledger is unavailable.', array( 'status' => 501 ) );
			}
			if ( ! array_key_exists( 'ids', $request->get_query_params() ) ) {
				return axismundi_op_application_actor_collection( $request );
			}
			if ( array_intersect_key( $request->get_query_params(), array_flip( array( 'type', 'origin', 'cursor' ) ) ) ) {
				return new WP_Error( 'ax_op_actor_list_arguments', 'Use ids or directory filters, not both.', array( 'status' => 400 ) );
			}
			$user = axismundi_op_application_read_user( $request );
			if ( is_wp_error( $user ) ) { return $user; }
			return axismundi_op_application_id_collection( $request, 'actors', static function ( string $uri ) use ( $user ) {
				$actor = axismundi_actors_get_by_uri( $uri );
				// Workspace access permits reading one's draft profile, not submitting an Activity.
				return $actor instanceof Axismundi_Actor && $actor->is_local() && $actor->get_uri() === $uri
					&& axismundi_actors_can_access_workspace( $actor, $user )
					? axismundi_op_application_actor_document( $actor ) : null;
			} );
		},
	), array(
		'methods' => WP_REST_Server::CREATABLE,
		'permission_callback' => static fn() => current_user_can( 'manage_options' )
			? true : new WP_Error( 'ax_actors_import_forbidden', 'You cannot import Actors.', array( 'status' => rest_authorization_required_code() ) ),
		'callback' => static fn( WP_REST_Request $request ) => class_exists( 'Axismundi_Actors_CMS' )
			? Axismundi_Actors_CMS::import( $request ) : new WP_Error( 'ax_actor_ledger_unavailable', 'The Actor ledger is unavailable.', array( 'status' => 501 ) ),
	) ) );
	register_rest_route( AXISMUNDI_AP_ID_NAMESPACE, '/objects', array(
		'methods' => WP_REST_Server::READABLE,
		'permission_callback' => '__return_true',
		'callback' => static function ( WP_REST_Request $request ) {
			$query = $request->get_query_params();
			if ( array_key_exists( 'context', $query ) ) {
				return Axismundi_OP_Objects_CMS::listing( $request, false );
			}
			if ( ! array_key_exists( 'ids', $query ) ) {
				if ( array_key_exists( 'id', $query ) || array_key_exists( 'object', $query ) ) {
					return new WP_Error( 'ax_op_read_invalid_ids', 'Use ids to look up Object URIs.', array( 'status' => 400 ) );
				}
				return axismundi_op_application_object_collection( $request );
			}
			if ( array_intersect_key( $query, array_flip( array( 'type', 'attributedTo', 'cursor' ) ) ) ) {
				return new WP_Error( 'ax_op_object_list_arguments', 'Use ids or collection filters, not both.', array( 'status' => 400 ) );
			}
			$viewer = axismundi_op_application_explicit_actor( $request );
			if ( is_wp_error( $viewer ) ) { return $viewer; }
			return axismundi_op_application_id_collection( $request, 'objects', static fn( string $uri ) => axismundi_op_read_application_object_uri( $uri, $viewer ) );
		},
	) );
	register_rest_route( 'axismundi/v1', '/objects/(?P<id>[1-9][0-9]*)', array(
		'methods' => WP_REST_Server::READABLE,
		'permission_callback' => '__return_true',
		'callback' => static function ( WP_REST_Request $request ) {
			$id = (int) $request['id'];
			$viewer = array_key_exists( 'actor', $request->get_query_params() ) ? axismundi_op_application_explicit_actor( $request ) : null;
			return axismundi_op_application_object_response( $id, $viewer );
		},
	) );
} );

function axismundi_op_application_object_response( int $id, $viewer ) : WP_REST_Response {
	$result = is_wp_error( $viewer ) ? $viewer : axismundi_op_read_application_object( $id, $viewer );
	$status = 200;
	if ( is_array( $result ) ) {
		$object = axismundi_op_get_object_by_identity( $id );
		if ( 'axismundi-object-projections' === ( $object['source_owner'] ?? null ) && 'local-object' === ( $object['source_kind'] ?? null ) ) {
			$row = axismundi_op_get_local_object( $object['canonical_uri'] );
			$status = ( $row && axismundi_op_local_object_is_deleted( $row ) ) ? 410 : 200;
		} elseif ( 'Tombstone' === ( $result['type'] ?? '' ) ) {
			$status = 410;
		}
	}
	if ( is_wp_error( $result ) ) {
		$status = (int) ( $result->get_error_data()['status'] ?? 500 );
		$result = array( 'code' => $result->get_error_code(), 'message' => $result->get_error_message() );
	}
	return new WP_REST_Response( $result, $status, axismundi_op_application_read_headers() );
}
