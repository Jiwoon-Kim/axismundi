<?php
/** Limited AP C2S submission adapter. Ledger admission is deliberately broader. */
defined( 'ABSPATH' ) || exit;

/** Authenticate a WP transport without accepting an unverified Authorization header. */
function axismundi_act_c2s_transport_permission( WP_REST_Request $request ) {
	if ( get_current_user_id() <= 0 ) {
		return new WP_Error( 'ax_c2s_authentication', 'Authentication is required.', array( 'status' => 401 ) );
	}
	if ( ! rest_get_authenticated_app_password()
		&& ! wp_verify_nonce( sanitize_text_field( (string) $request->get_header( 'X-WP-Nonce' ) ), 'wp_rest' ) ) {
		return new WP_Error( 'ax_c2s_nonce', 'Cookie authentication requires a REST nonce.', array( 'status' => 403 ) );
	}
	return true;
}

function axismundi_act_outbox_route_actor( WP_REST_Request $request ) : ?Axismundi_Actor {
	$uuid = strtolower( (string) ( $request->get_url_params()['uuid'] ?? '' ) );
	if ( str_starts_with( $request->get_route(), '/' . AXISMUNDI_AP_ID_NAMESPACE . '/collections/' ) ) {
		$collection = Axismundi_Act_Collections::resolve( $uuid );
		return 'outbox' === ( $collection['kind'] ?? '' ) ? $collection['actor'] : null;
	}
	return axismundi_actors_get_by_uuid( $uuid );
}

function axismundi_act_outbox_permission( WP_REST_Request $request ) {
	$permission = axismundi_act_c2s_transport_permission( $request );
	if ( true !== $permission ) { return $permission; }
	$actor = axismundi_act_outbox_route_actor( $request );
	return axismundi_act_outbox_authorize( get_current_user_id(), $actor );
}

/** Revalidate the principal at the service boundary, independently of browser selection. */
function axismundi_act_outbox_authorize( int $user_id, $actor ) {
	if ( $user_id <= 0 || ! $actor instanceof Axismundi_Actor || ! $actor->is_local()
		|| ! axismundi_actors_can_act_as( $actor, $user_id ) ) {
		return new WP_Error( 'ax_c2s_forbidden', 'The principal cannot operate this outbox.', array( 'status' => 403 ) );
	}
	return 'public' === $actor->get_status()
		? true : new WP_Error( 'ax_c2s_actor', 'The local Actor must be public.', array( 'status' => 403 ) );
}

/** Read one C2S reference without inspecting embedded metadata or lists. */
function axismundi_act_c2s_reference_iri( $value ) : string {
	if ( is_array( $value ) && ! array_is_list( $value ) ) {
		// A Link's own id names the Link, not its target (AS2 Core 4.2), so href comes first for Links.
		$value = in_array( $value['type'] ?? null, array( 'Link', 'https://www.w3.org/ns/activitystreams#Link' ), true ) || ! array_key_exists( 'id', $value )
			? ( $value['href'] ?? null ) : $value['id'];
	}
	// Preserve the supplied identity. Validation must not silently turn it into a different IRI.
	return is_string( $value ) && '' !== axismundi_act_uri( $value ) ? $value : '';
}

/** Compare request intent, not server-generated identity or timestamps. */
function axismundi_act_outbox_same_intent( array $stored, array $submitted ) : bool {
	unset( $stored['id'], $submitted['id'] );
	if ( isset( $stored['target'] ) && is_string( $stored['target'] ) ) { $stored['target'] = axismundi_actors_collection_target_uri( $stored['target'] ); }
	if ( isset( $submitted['target'] ) && is_string( $submitted['target'] ) ) { $submitted['target'] = axismundi_actors_collection_target_uri( $submitted['target'] ); }
	if ( ! isset( $submitted['published'] ) ) { unset( $stored['published'], $submitted['published'] ); }
	$canonical = static function ( $value ) use ( &$canonical ) {
		if ( is_array( $value ) ) {
			if ( ! array_is_list( $value ) ) { ksort( $value ); }
			$value = array_map( $canonical, $value );
		}
		return $value;
	};
	return wp_json_encode( $canonical( $stored ) ) === wp_json_encode( $canonical( $submitted ) );
}

/** Submit to the limited C2S surface; referenced Create reports replay separately. */
function axismundi_act_submit_outbox( int $user_id, Axismundi_Actor $actor, array $payload, string $retry_key = '', bool &$replayed = false ) {
	$replayed = false;
	$allowed = axismundi_act_outbox_authorize( $user_id, $actor );
	if ( is_wp_error( $allowed ) ) { return $allowed; }
	$type = $payload['type'] ?? null;
	if ( is_string( $type ) && in_array( axismundi_act_type( $type ), array( 'Follow', 'Block' ), true ) ) {
		return axismundi_act_submit_actor_relation( $user_id, $actor, $payload, $replayed );
	}
	if ( 'Create' === $type && is_string( $payload['object'] ?? null ) ) {
		return axismundi_act_submit_referenced_create( $user_id, $actor, $payload, $replayed );
	}
	if ( 'Create' === $type && is_array( $payload['object'] ?? null ) && 'Question' === ( $payload['object']['type'] ?? null ) ) {
		return axismundi_act_submit_question( $user_id, $actor, $payload, $retry_key );
	}
	if ( in_array( $type, array( 'Add', 'Remove', 'https://www.w3.org/ns/activitystreams#Add', 'https://www.w3.org/ns/activitystreams#Remove' ), true ) ) {
		$target = $payload['target'] ?? null;
		if ( is_string( $target ) && Axismundi_Act_Collections::detached_target( axismundi_actors_collection_target_uri( $target ) ) ) {
			return new WP_Error( 'ax_c2s_collection_missing', 'Collection not found.', array( 'status' => 404 ) );
		}
		$group = is_string( $target ) ? axismundi_actors_moderators_group_for_uri( $target ) : null;
		if ( $group ) { $payload['type'] = axismundi_act_type( $type ); return axismundi_act_submit_moderators( $user_id, $actor, $group, $payload, $retry_key ); }
		return axismundi_act_submit_featured( $user_id, $actor, $payload, $retry_key );
	}
	if ( in_array( $type, axismundi_act_local_create_types(), true ) || in_array( $type, array( 'Create', 'Update', 'Delete' ), true ) ) {
		return axismundi_act_submit_local_object( $user_id, $actor, $payload, $retry_key, $replayed );
	}
	$reaction_actor = axismundi_act_validate_reaction_actor( $actor );
	if ( is_wp_error( $reaction_actor ) ) { return new WP_Error( 'ax_c2s_actor', $reaction_actor->get_error_message(), array( 'status' => 403 ) ); }
	if ( ! is_string( $type ) || ! in_array( $type, array( 'Like', 'Undo', 'https://www.w3.org/ns/activitystreams#Like', 'https://www.w3.org/ns/activitystreams#Undo' ), true ) ) {
		return new WP_Error( 'ax_c2s_not_implemented', 'This Activity type is not supported by this outbox.', array( 'status' => 422 ) );
	}
	$type = axismundi_act_type( $type );
	$actor_iri = axismundi_act_c2s_reference_iri( $payload['actor'] ?? null );
	if ( ! hash_equals( $actor->get_uri(), $actor_iri ) ) {
		return new WP_Error( 'ax_c2s_actor_mismatch', 'The submitted actor must match the outbox Actor.', array( 'status' => 403 ) );
	}
	$object_iri = axismundi_act_c2s_reference_iri( $payload['object'] ?? null );
	if ( '' === $object_iri || isset( $payload['content'] ) ) {
		return new WP_Error( 'ax_c2s_object', 'This slice requires a URI object and a plain Like or Undo.', array( 'status' => 400 ) );
	}
	if ( '' !== $retry_key && ! preg_match( '/^[\x21-\x7e]{1,128}$/D', $retry_key ) ) {
		return new WP_Error( 'ax_c2s_retry_key', 'Idempotency-Key must contain 1 to 128 printable ASCII characters.', array( 'status' => 400 ) );
	}
	unset( $payload['id'] ); // AP C2S never adopts a client-supplied Activity identity.
	$payload['type'] = $type;
	$payload['actor'] = $actor_iri;
	$payload['object'] = $object_iri;
	return axismundi_act_actor_outbox_lock( $actor, static function () use ( $user_id, $actor, $payload, $type, $retry_key, &$replayed ) {
		global $wpdb;
		$allowed = axismundi_act_outbox_authorize( $user_id, $actor );
		if ( is_wp_error( $allowed ) ) { return $allowed; }
		$source = '' === $retry_key ? '' : 'ap-c2s:' . $actor->get_identity_id() . ':' . $user_id . ':' . hash( 'sha256', $retry_key );
		if ( '' !== $source ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE actor_uri_hash=%s AND (source_event_key=%s OR source_event_key LIKE %s)', axismundi_act_activities_table(), hash( 'sha256', $actor->get_uri() ), $source, $wpdb->esc_like( $source . ':' ) . '%' ), ARRAY_A );
			if ( is_array( $row ) ) {
				$old = axismundi_act_hydrate( $row );
				if ( ! axismundi_act_outbox_same_intent( $old->get_payload(), $payload ) ) {
					return new WP_Error( 'ax_c2s_retry_conflict', 'Idempotency-Key already identifies different input.', array( 'status' => 409 ) );
				}
				$replayed = true;
				return $old;
			}
			// The key may have been answered with an Activity recorded by another submission (below).
			$receipt = $wpdb->get_row( $wpdb->prepare( 'SELECT activity_uri, intent_json FROM %i WHERE source_hash=%s', axismundi_act_c2s_receipts_table(), hash( 'sha256', $source ) ), ARRAY_A );
			if ( '' !== $wpdb->last_error ) {
				return new WP_Error( 'ax_c2s_history', 'The Actor\'s Activity history is unavailable.', array( 'status' => 503 ) );
			}
			if ( is_array( $receipt ) ) {
				if ( ! axismundi_act_outbox_same_intent( (array) json_decode( (string) $receipt['intent_json'], true ), $payload ) ) {
					return new WP_Error( 'ax_c2s_retry_conflict', 'Idempotency-Key already identifies different input.', array( 'status' => 409 ) );
				}
				$answered = axismundi_act_get( (string) $receipt['activity_uri'] );
				if ( ! $answered instanceof Axismundi_Activity ) {
					return new WP_Error( 'ax_c2s_history', 'The Activity this key answered with is unavailable.', array( 'status' => 503 ) );
				}
				$replayed = true;
				return $answered;
			}
		}
		if ( 'Undo' === $type ) {
			$target = axismundi_act_get( $payload['object'] );
			if ( ! $target instanceof Axismundi_Activity || 'Like' !== $target->get_type() || isset( $target->get_payload()['content'] )
				|| ! hash_equals( $actor->get_uri(), $target->get_actor_uri() ) ) {
				return new WP_Error( 'ax_c2s_undo_target', 'Undo must identify a Like authored by this Actor.', array( 'status' => 403 ) );
			}
		}
		// One effective plain Like per Actor and Object, and one effective Undo per Like, whichever device or
		// surface sent it: a second submission answers with the recorded Activity and is neither stored nor
		// delivered again. Matching on the Undo's object (the Like IRI) means a late Undo of an earlier Like
		// never reaches a newer one. The submission lock above makes the check and the insert one step.
		$existing = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM %i WHERE actor_uri_hash=%s AND actor_uri=%s AND activity_type=%s AND direction='outbound'
			AND object_uri_hash=%s AND object_uri=%s AND effective_status='active' AND reaction_key IS NULL ORDER BY id ASC LIMIT 1",
			axismundi_act_activities_table(), hash( 'sha256', $actor->get_uri() ), $actor->get_uri(), $type,
			hash( 'sha256', $payload['object'] ), $payload['object']
		), ARRAY_A );
		if ( '' !== $wpdb->last_error ) {
			return new WP_Error( 'ax_c2s_history', 'The Actor\'s Activity history is unavailable.', array( 'status' => 503 ) );
		}
		if ( is_array( $existing ) ) {
			// Remember what this key was answered with, so a retry after the Like is undone elsewhere returns
			// this same Activity instead of recording a new Like, and the key stays bound to this input.
			if ( '' !== $source && false === $wpdb->insert( axismundi_act_c2s_receipts_table(), array(
				'source_hash'  => hash( 'sha256', $source ),
				'activity_uri' => (string) $existing['activity_uri'],
				'intent_json'  => wp_json_encode( $payload ),
				'created_at'   => current_time( 'mysql', true ),
			) ) ) {
				return new WP_Error( 'ax_c2s_history', 'The submission could not be remembered for retries.', array( 'status' => 503 ) );
			}
			$replayed = true;
			return axismundi_act_hydrate( $existing );
		}
		return axismundi_act_record_source_activity( $payload, 'outbound', $source );
	} );
}

/** Whether an IRI names this site (same origin as home_url), so it is never fetched remotely. */
function axismundi_act_c2s_iri_is_local( string $iri ) : bool {
	$home = wp_parse_url( home_url( '/' ) );
	$iri  = wp_parse_url( $iri );
	if ( ! is_array( $home ) || ! is_array( $iri ) ) { return false; }
	$origin = static fn( array $u ) : string => strtolower( ( $u['host'] ?? '' ) . ':' . ( $u['port'] ?? '' ) );
	return '' !== ( $iri['host'] ?? '' ) && $origin( $home ) === $origin( $iri );
}

/** Follow and Block use canonical Actor IRIs and the same relation writers as CMS. */
function axismundi_act_submit_actor_relation( int $user_id, Axismundi_Actor $actor, array $payload, bool &$replayed ) {
	if ( axismundi_act_c2s_reference_iri( $payload['actor'] ?? $actor->get_uri() ) !== $actor->get_uri() ) {
		return new WP_Error( 'ax_c2s_actor_mismatch', 'The submitted actor must match the outbox Actor.', array( 'status' => 403 ) );
	}
	$target_uri = axismundi_act_c2s_reference_iri( $payload['object'] ?? null );
	$target = '' !== $target_uri ? axismundi_actors_get_by_uri( $target_uri ) : null;
	// An unknown remote IRI is dereferenced (and cached) like any other Actor
	// document; delivery then uses its `inbox`. Remote visibility is not ours to
	// judge, so only local targets are held to the local `public` status.
	if ( ! $target && '' !== $target_uri && ! axismundi_act_c2s_iri_is_local( $target_uri ) ) {
		$target = axismundi_actors_discover_remote_actor_uri( $target_uri, '', '', $actor );
		if ( is_wp_error( $target ) ) {
			return new WP_Error( 'ax_c2s_actor_target', $target->get_error_message(), array( 'status' => 422 ) );
		}
	}
	if ( ! $target || ( $target->is_local() && 'public' !== $target->get_status() ) ) {
		return new WP_Error( 'ax_c2s_actor_target', 'The object must be an Actor IRI.', array( 'status' => 404 ) );
	}
	$kind = strtolower( axismundi_act_type( $payload['type'] ) );
	return axismundi_act_actor_outbox_lock( $actor, static function () use ( $user_id, $actor, $target, $kind, &$replayed ) {
		$fresh = axismundi_actors_get_by_identity( $actor->get_identity_id() );
		$allowed = axismundi_act_outbox_authorize( $user_id, $fresh );
		if ( is_wp_error( $allowed ) ) { return $allowed; }
		$before = axismundi_act_get_relation( $kind, $fresh->get_uri(), $target->get_uri() );
		$result = 'follow' === $kind ? axismundi_act_follow_actor( $fresh, $target ) : axismundi_act_block_actor( $fresh, $target );
		if ( is_wp_error( $result ) ) { return $result; }
		$uri = $result['initiating_activity_uri'] ?? '';
		$activity = '' !== $uri ? axismundi_act_get( $uri ) : null;
		if ( ! $activity ) { return new WP_Error( 'ax_c2s_relation_activity', 'The relation has no local Activity.', array( 'status' => 409 ) ); }
		$replayed = ( $before['initiating_activity_uri'] ?? null ) === $uri;
		return $activity;
	} );
}

function axismundi_act_c2s_receipts_table() : string {
	global $wpdb;
	return $wpdb->prefix . 'ax_c2s_receipts';
}

/**
 * Idempotency-Keys answered with an Activity some other submission recorded (an effective Like or Undo that
 * already existed). A key that recorded its own Activity is found through that Activity's source_event_key.
 */
function axismundi_act_install_c2s_receipts() : bool {
	global $wpdb;
	$table = axismundi_act_c2s_receipts_table();
	dbDelta( "CREATE TABLE {$table} (
		source_hash char(64) NOT NULL,
		activity_uri text NOT NULL,
		intent_json longtext NOT NULL,
		created_at datetime NOT NULL,
		PRIMARY KEY  (source_hash)
	) ENGINE=InnoDB {$wpdb->get_charset_collate()};" );
	$columns = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
	return ! array_diff( array( 'source_hash', 'activity_uri', 'intent_json', 'created_at' ), $columns );
}

/** Publish an existing source without letting the request change its identity or audience. */
function axismundi_act_submit_referenced_create( int $user_id, Axismundi_Actor $actor, array $payload, bool &$replayed ) {
	if ( ! hash_equals( $actor->get_uri(), axismundi_act_c2s_reference_iri( $payload['actor'] ?? null ) ) ) {
		return new WP_Error( 'ax_c2s_actor_mismatch', 'The submitted actor must match the outbox Actor.', array( 'status' => 403 ) );
	}
	foreach ( array( 'to', 'cc', 'bto', 'bcc', 'audience' ) as $field ) {
		if ( array_key_exists( $field, $payload ) ) {
			return new WP_Error( 'ax_c2s_reference_addressing', 'A referenced Object uses its existing audience settings.', array( 'status' => 400 ) );
		}
	}
	$uri = $payload['object'];
	$post = function_exists( 'axismundi_op_resolve_source_by_uri' ) ? axismundi_op_resolve_source_by_uri( $uri ) : null;
	if ( ! $post instanceof WP_Post || 'post' !== $post->post_type || ! hash_equals( axismundi_op_post_object_uri( $post ), $uri ) ) {
		return new WP_Error( 'ax_c2s_reference_source', 'The URI does not identify a supported local source.', array( 'status' => 404 ) );
	}
	if ( ! user_can( $user_id, 'edit_post', $post->ID ) ) {
		return new WP_Error( 'ax_act_c2s_capability', 'This account may not act on that post.', array( 'status' => 403 ) );
	}
	if ( ! axismundi_act_post_lifecycle_applies( $post ) || ! axismundi_op_post_article_visible( $post ) ) {
		return new WP_Error( 'ax_c2s_reference_projection', 'This post is not available for publication.', array( 'status' => 422 ) );
	}
	if ( ! axismundi_op_attribution_lock( $post->ID ) ) {
		return new WP_Error( 'ax_c2s_reference_busy', 'Publication or attribution is in progress. Retry the request.', array( 'status' => 409 ) );
	}
	try {
		$deleted = axismundi_act_has_outbound_delete( $uri );
		$first = axismundi_act_first_outbound_create_row( $uri );
		if ( true === $deleted ) {
			return new WP_Error( 'ax_act_object_deleted', 'A deleted Object URI cannot be created again.', array( 'status' => 409 ) );
		}
		if ( null === $deleted || null === $first ) {
			return new WP_Error( 'ax_act_object_history', 'The Object publication history is unavailable.', array( 'status' => 503 ) );
		}
		if ( $first ) {
			if ( ! hash_equals( $first['actor_uri'], $actor->get_uri() ) ) {
				return new WP_Error( 'ax_act_c2s_attribution', 'This object was created by another Actor.', array( 'status' => 403 ) );
			}
			$replayed = true;
			return axismundi_act_hydrate( $first );
		}
		// Only a new ledger insertion fires this hook, even if another adapter wins the Create race.
		$recorded = null;
		$observe = static function ( Axismundi_Activity $activity ) use ( $uri, &$recorded ): void {
			if ( 'Create' === $activity->get_type() && 'outbound' === $activity->get_direction() && $uri === $activity->get_object_uri() ) {
				$recorded = $activity->get_uri();
			}
		};
		add_action( 'axismundi_act_activity_recorded', $observe );
		try {
			wp_cache_delete( $post->ID, 'posts' );
			$result = axismundi_act_submit_c2s( $user_id, $actor->get_identity_id(), axismundi_act_post_command( $post, 'Create' ), array( 'surface' => 'outbox-reference' ) );
		} finally {
			remove_action( 'axismundi_act_activity_recorded', $observe );
		}
		if ( is_wp_error( $result ) ) {
			$code = $result->get_error_code();
			$status = 'ax_act_c2s_attribution' === $code ? 403 : ( in_array( $code, array( 'ax_act_c2s_stale', 'ax_act_object_deleted' ), true ) ? 409 : 422 );
			$result->add_data( array( 'status' => $status ), $code );
			return $result;
		}
		if ( $result instanceof Axismundi_Activity && $recorded === $result->get_uri() ) {
			return $result;
		}
		// The shared command can return the latest lifecycle event on a concurrent replay.
		$first = axismundi_act_first_outbound_create_row( $uri );
		if ( $first && hash_equals( $first['actor_uri'], $actor->get_uri() ) && false === axismundi_act_has_outbound_delete( $uri ) ) {
			$replayed = true;
			return axismundi_act_hydrate( $first );
		}
		return new WP_Error( 'ax_c2s_reference_conflict', 'No matching Create could be recorded.', array( 'status' => 409 ) );
	} finally {
		axismundi_op_attribution_lock( $post->ID, true );
	}
}

/** HTTP adapter: permission uses URL parameters, never JSON-shadowed route parameters. */
function axismundi_act_post_actor_outbox( WP_REST_Request $request ) {
	$permission = axismundi_act_outbox_permission( $request );
	if ( is_wp_error( $permission ) ) { return $permission; }
	if ( strlen( $request->get_body() ) > 1024 * 1024 ) {
		return new WP_Error( 'ax_c2s_size', 'Activity exceeds the submission size limit.', array( 'status' => 413 ) );
	}
	$content_type = $request->get_content_type();
	if ( ! in_array( $content_type['value'] ?? '', array( 'application/activity+json', 'application/ld+json', 'application/json' ), true ) ) {
		return new WP_Error( 'ax_c2s_media_type', 'An ActivityStreams JSON document is required.', array( 'status' => 415 ) );
	}
	$payload = $request->get_json_params();
	if ( ! is_array( $payload ) || array_is_list( $payload ) ) {
		return new WP_Error( 'ax_c2s_document', 'An Activity document is required.', array( 'status' => 400 ) );
	}
	$actor = axismundi_act_outbox_route_actor( $request );
	if ( ! $actor instanceof Axismundi_Actor ) {
		return new WP_Error( 'ax_c2s_forbidden', 'The outbox Actor is unavailable.', array( 'status' => 403 ) );
	}
	$replayed = false;
	$activity = axismundi_act_submit_outbox( get_current_user_id(), $actor, $payload, (string) $request->get_header( 'Idempotency-Key' ), $replayed );
	if ( is_wp_error( $activity ) ) { return $activity; }
	$object_uri = in_array( $activity->get_type(), array( 'Create', 'Update' ), true ) ? axismundi_act_member_uri( $activity->get_payload()['object'] ?? null ) : '';
	return new WP_REST_Response( '' !== $object_uri ? array( 'object' => $object_uri ) : null, $replayed ? 200 : 201, array( 'Location' => $activity->get_uri(), 'Cache-Control' => 'no-store' ) );
}

function axismundi_act_register_c2s_outbox() : void {
	foreach ( array( AXISMUNDI_AP_ID_NAMESPACE, 'axismundi/v1' ) as $namespace ) {
		register_rest_route( $namespace, '/actors/(?P<uuid>[0-9a-f-]{36})/outbox', array(
			'methods' => WP_REST_Server::CREATABLE, 'callback' => 'axismundi_act_post_actor_outbox',
			'permission_callback' => 'axismundi_act_outbox_permission',
		) );
	}
}
add_action( 'rest_api_init', 'axismundi_act_register_c2s_outbox' );

/** Collection disclosure is separate from member content access and Activity audience. */
function axismundi_act_get_liked_collection_page( string $actor_uri, int $before = PHP_INT_MAX, int $limit = 50 ) {
	global $wpdb;
	$actor = axismundi_actors_get_by_uri( $actor_uri );
	// A proxied read names the Actor it is made as; that Actor may read its own liked.
	$viewer = function_exists( 'axismundi_op_proxy_viewer' ) ? axismundi_op_proxy_viewer() : null;
	$owner  = $actor instanceof Axismundi_Actor && $viewer instanceof Axismundi_Actor
		&& $viewer->get_uri() === $actor->get_uri() && axismundi_actors_can_act_as( $viewer, get_current_user_id() );
	if ( ! $actor instanceof Axismundi_Actor || ! $actor->is_local()
		|| ( 'public' !== axismundi_actors_liked_visibility( $actor ) && ! $owner ) ) {
		return new WP_Error( 'ax_c2s_liked_private', 'This liked collection is private.', array( 'status' => 403 ) );
	}
	$limit = max( 1, min( 50, $limit ) );
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT object_uri, MAX(id) AS page_id FROM %i WHERE actor_uri_hash=%s AND actor_uri=%s
		AND activity_type='Like' AND reaction_key IS NULL AND effective_status='active'
		AND direction = 'outbound' AND object_uri IS NOT NULL
		GROUP BY object_uri_hash,object_uri HAVING MAX(id)<%d ORDER BY page_id DESC LIMIT %d",
		axismundi_act_activities_table(), hash( 'sha256', $actor_uri ), $actor_uri, $before, $limit + 1
	), ARRAY_A );
	if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
		return new WP_Error( 'ax_c2s_liked_read', 'Liked membership is unavailable.', array( 'status' => 503 ) );
	}
	$more = count( $rows ) > $limit;
	$rows = array_slice( $rows, 0, $limit );
	return array( 'items' => array_column( $rows, 'object_uri' ), 'next' => $more ? (int) end( $rows )['page_id'] : null );
}
