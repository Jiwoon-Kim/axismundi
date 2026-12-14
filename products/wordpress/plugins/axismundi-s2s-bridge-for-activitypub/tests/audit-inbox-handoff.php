<?php
/**
 * Existing Inbox action composition regression (dev-only; dist-excluded).
 *
 * @package AxismundiActivityPubBridge
 */

defined( 'ABSPATH' ) || exit( 1 );

global $wpdb;
$ax_bridge_inbox_results   = array();
$ax_bridge_inbox_user      = 0;
$ax_bridge_inbox_actor_ids = array();
$ax_bridge_inbox_host      = 'example.com';
$ax_bridge_instance_before = axismundi_actors_get_instance( $ax_bridge_inbox_host );
$ax_bridge_schedule_before = wp_next_scheduled( 'axismundi_actors_cache_remote_instance', array( $ax_bridge_inbox_host ) );
$ax_bridge_inbox_activity  = 'https://example.com/activities/' . wp_generate_uuid4();
$ax_bridge_actor_activity  = 'https://example.com/activities/' . wp_generate_uuid4();
$ax_bridge_mention_activity = 'https://example.com/activities/' . wp_generate_uuid4();
$ax_bridge_mention_object = 'https://example.com/notes/' . wp_generate_uuid4();
$ax_bridge_reaction_activity = 'https://example.com/activities/' . wp_generate_uuid4();
$ax_bridge_reaction_shortcode_key = 'bridge_reaction_' . strtolower( wp_generate_password( 8, false, false ) );
$ax_bridge_reaction_shortcode = ':' . $ax_bridge_reaction_shortcode_key . ':';
$ax_bridge_reaction_emoji_id = 0;
$ax_bridge_fallback_activity = '';
$ax_bridge_accept_activity = '';
$ax_bridge_update_activity = 'https://example.com/activities/' . wp_generate_uuid4();
$ax_bridge_quote_activity  = 'https://example.com/activities/' . wp_generate_uuid4();
$ax_bridge_quote_create    = '';
$ax_bridge_quote_decision  = '';
$ax_bridge_quote_delete    = '';
$ax_bridge_quote_auth      = '';
$ax_bridge_quote_post      = 0;
$ax_bridge_note_post       = 0;
$ax_bridge_diagnostics_before = get_option( 'axismundi_activitypub_bridge_inbox_diagnostics', null );
$ax_bridge_inbox_current_user = get_current_user_id();
$ax_bridge_site_blocks_before = get_option( 'activitypub_site_blocked_domains', null );

/** @param bool[] $results Results. */
function ax_bridge_inbox_assert( array &$results, string $label, bool $condition ) : void {
	$results[] = $condition;
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI test output.
	printf( "[%s] %s\n", $condition ? 'PASS' : 'FAIL', $label );
}

/** Keep fixture Post publication from producing an unrelated Create Activity. */
function ax_bridge_inbox_fixture_lifecycle_owner() : string {
	return 'fixture';
}

/** Allow the fixture to exercise the official GET route after its permission callback. */
function ax_bridge_inbox_fixture_oauth_read( $result, WP_REST_Request $request, $scope ) {
	unset( $request, $scope );
	return null === $result ? true : $result;
}

try {
	// The bridge assertion needs a missing instance row. Preserve shared fixture state and
	// restore it in `finally`; the remote Actor repository intentionally accepts only hosts
	// that pass WordPress's public-network URL validation, so an invented hostname is not a
	// valid isolation mechanism here.
	wp_clear_scheduled_hook( 'axismundi_actors_cache_remote_instance', array( $ax_bridge_inbox_host ) );
	$wpdb->delete( axismundi_actors_instances_table(), array( 'host_hash' => hash( 'sha256', $ax_bridge_inbox_host ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixture setup; exact row is restored in finally.

	$login = 'ax_bridge_' . strtolower( wp_generate_password( 8, false, false ) );
	$ax_bridge_inbox_user = (int) wp_insert_user(
		array(
			'user_login' => $login,
			'user_pass'  => wp_generate_password(),
			'role'       => 'author',
		)
	);
	$local = axismundi_actors_ensure_for_user( $ax_bridge_inbox_user );
	if ( $local instanceof Axismundi_Actor ) {
		$ax_bridge_inbox_actor_ids[] = $local->get_identity_id();
		axismundi_actors_register_handle( $local->get_identity_id(), $login );
		axismundi_actors_set_status( $local->get_identity_id(), 'public' );
		$local = axismundi_actors_get_for_user( $ax_bridge_inbox_user );
	}

	$remote_uri = 'https://' . $ax_bridge_inbox_host . '/users/' . wp_generate_uuid4();
	$remote     = axismundi_actors_upsert_remote(
		array(
			'uri'                => $remote_uri,
			'actor_type'         => 'Person',
			'preferred_username' => 'bridge_remote',
			'display_name'       => 'Bridge Remote',
			'profile_url'        => $remote_uri,
			'endpoints'          => array(
				'inbox'  => $remote_uri . '/inbox',
				'outbox' => $remote_uri . '/outbox',
			),
			'payload'            => array( 'id' => $remote_uri, 'type' => 'Person', 'preferredUsername' => 'bridge_remote' ),
		)
	);
	if ( $remote instanceof Axismundi_Actor ) {
		$ax_bridge_inbox_actor_ids[] = $remote->get_identity_id();
	}
	// Remote discovery has its own first-fill hook. Remove that event so this fixture proves
	// the verified Follow handoff independently schedules a missing host rather than merely
	// observing work queued by fixture setup.
	wp_clear_scheduled_hook( 'axismundi_actors_cache_remote_instance', array( $ax_bridge_inbox_host ) );
	$wpdb->delete( axismundi_actors_instances_table(), array( 'host_hash' => hash( 'sha256', $ax_bridge_inbox_host ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- restore shared state in finally after exercising the missing-host path.

	$payload = array(
		'id'     => $ax_bridge_inbox_activity,
		'type'   => 'Follow',
		'actor'  => $remote_uri,
		'object' => $local instanceof Axismundi_Actor ? $local->get_uri() : '',
		'to'     => $local instanceof Axismundi_Actor ? array( $local->get_uri() ) : array(),
	);
	$request = new WP_REST_Request( 'POST', '/activitypub/1.0/inbox' );
	$request->set_header( 'Content-Type', 'application/activity+json' );
	$request->set_body( wp_json_encode( $payload ) );
	$response = ( new Activitypub\Rest\Inbox_Controller() )->create_item( $request );
	$stored   = axismundi_act_get( $ax_bridge_inbox_activity );
	$relation = $local instanceof Axismundi_Actor ? axismundi_act_get_relation( 'follow', $remote_uri, $local->get_uri() ) : null;
	$ax_bridge_accept_activity = is_array( $relation ) ? (string) ( $relation['state_activity_uri'] ?? '' ) : '';
	$accept = '' !== $ax_bridge_accept_activity ? axismundi_act_get( $ax_bridge_accept_activity ) : null;
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'the shared Inbox action composition returns 202', $response instanceof WP_REST_Response && 202 === $response->get_status() );
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'the shared Inbox records the full Activity exactly once in the Axismundi ledger', $stored instanceof Axismundi_Activity && 'inbound' === $stored->get_direction() && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . axismundi_act_activities_table() . ' WHERE activity_uri = %s', $ax_bridge_inbox_activity ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- assert the handoff keeps one ledger record rather than an official CPT row.
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'a claimed inbound Activity never creates an official Inbox CPT row', 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_content LIKE %s", 'ap_inbox', '%' . $wpdb->esc_like( $ax_bridge_inbox_activity ) . '%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the official CPT is outside the product's storage model.

	/*
	 * The official controller owns authentication and transport. The test bypasses its
	 * OAuth permission seam only to inspect the exact GET document after that gate.
	 * It first removes our response filter to prove the dormant CPT would otherwise
	 * assert an empty membership, then restores it and checks the advertised route.
	 */
	add_filter( 'activitypub_oauth_check_permission', 'ax_bridge_inbox_fixture_oauth_read', 100, 3 );
	wp_set_current_user( $ax_bridge_inbox_user );
	$inbox_get_request = new WP_REST_Request( 'GET', '/activitypub/1.0/actors/' . $ax_bridge_inbox_user . '/inbox' );
	$inbox_get_request->set_param( 'user_id', $ax_bridge_inbox_user );
	remove_filter( 'activitypub_rest_inbox_array', 'axismundi_activitypub_bridge_official_inbox_response', 100 );
	$inbox_before_response = rest_do_request( $inbox_get_request );
	add_filter( 'activitypub_rest_inbox_array', 'axismundi_activitypub_bridge_official_inbox_response', 100, 2 );
	$inbox_after_response = rest_do_request( $inbox_get_request );
	$inbox_before = $inbox_before_response instanceof WP_REST_Response ? $inbox_before_response->get_data() : array();
	$inbox_after  = $inbox_after_response instanceof WP_REST_Response ? $inbox_after_response->get_data() : array();
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'without the Bridge response filter, the official Inbox GET falsely asserts an empty CPT-backed membership despite an inbound ledger Activity', $stored instanceof Axismundi_Activity && $inbox_before_response instanceof WP_REST_Response && 200 === $inbox_before_response->get_status() && array_key_exists( 'totalItems', $inbox_before ) && array_key_exists( 'orderedItems', $inbox_before ) && array_key_exists( 'eventStream', $inbox_before ) && 0 === (int) $inbox_before['totalItems'] && array() === $inbox_before['orderedItems'] );
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'the advertised official Inbox GET publishes only the membership-free root contract', $inbox_after_response instanceof WP_REST_Response && 200 === $inbox_after_response->get_status() && array( '@context', 'id', 'generator', 'actor', 'type' ) === array_keys( $inbox_after ) && wp_json_encode( $inbox_before['@context'] ?? null ) === wp_json_encode( $inbox_after['@context'] ?? null ) && (string) ( $inbox_before['id'] ?? '' ) === (string) ( $inbox_after['id'] ?? '' ) && 'OrderedCollection' === (string) ( $inbox_after['type'] ?? '' ) && (string) ( $inbox_before['generator'] ?? '' ) === (string) ( $inbox_after['generator'] ?? '' ) );
	$inbox_allowlist = axismundi_activitypub_bridge_official_inbox_response(
		array(
			'@context'     => 'https://www.w3.org/ns/activitystreams',
			'id'           => 'https://example.com/not-canonical',
			'generator'    => 'https://example.com/generator',
			'actor'        => 'https://example.com/actor',
			'type'         => 'OrderedCollectionPage',
			'totalItems'   => 1,
			'orderedItems' => array( 'https://example.com/activity' ),
			'first'        => 'https://example.com/first',
			'last'         => 'https://example.com/last',
			'next'         => 'https://example.com/next',
			'prev'         => 'https://example.com/prev',
			'partOf'       => 'https://example.com/collection',
			'eventStream'  => 'https://example.com/stream',
		),
		$inbox_get_request
	);
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'the Inbox response allowlist strips pagination and membership keys even if an upstream response supplies them', array( '@context', 'id', 'generator', 'actor', 'type' ) === array_keys( $inbox_allowlist ) && 'https://example.com/not-canonical' === $inbox_allowlist['id'] && 'OrderedCollection' === $inbox_allowlist['type'] );
	$inbox_sparse_allowlist = axismundi_activitypub_bridge_official_inbox_response(
		array(
			'@context' => 'https://www.w3.org/ns/activitystreams',
			'id'       => 'https://example.com/inbox',
		),
		$inbox_get_request
	);
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'the Inbox response allowlist omits absent optional identity fields instead of publishing empty strings', array( '@context', 'id', 'type' ) === array_keys( $inbox_sparse_allowlist ) && ! array_key_exists( 'generator', $inbox_sparse_allowlist ) && ! array_key_exists( 'actor', $inbox_sparse_allowlist ) );
	remove_filter( 'activitypub_oauth_check_permission', 'ax_bridge_inbox_fixture_oauth_read', 100 );
	wp_set_current_user( $ax_bridge_inbox_current_user );
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'the inbound Follow auto-accepts through an outbound Activity when approval is not required', is_array( $relation ) && 'accepted' === (string) $relation['state'] && 'inbound' === (string) $relation['direction'] && $accept instanceof Axismundi_Activity && 'outbound' === $accept->get_direction() );
	$instance_fill = wp_next_scheduled( 'axismundi_actors_cache_remote_instance', array( $ax_bridge_inbox_host ) );
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'verified Follow traffic queues one missing instance-cache fill without refreshing the Actor snapshot', false !== $instance_fill && null === axismundi_actors_get_instance( $ax_bridge_inbox_host ) );

	$update_payload = array(
		'id'     => $ax_bridge_update_activity,
		'type'   => 'Update',
		'actor'  => $remote_uri,
		'to'     => array( $local->get_uri() ),
		'object' => array(
			'id'                => $remote_uri,
			'type'              => 'Person',
			'preferredUsername' => 'bridge_remote',
			'name'              => 'Bridge Remote Updated',
			'url'               => $remote_uri,
			'inbox'             => $remote_uri . '/inbox',
			'outbox'            => $remote_uri . '/outbox',
		),
	);
	$update_request = new WP_REST_Request( 'POST', '/activitypub/1.0/inbox' );
	$update_request->set_header( 'Content-Type', 'application/activity+json' );
	$update_request->set_body( wp_json_encode( $update_payload ) );
	$update_response = ( new Activitypub\Rest\Inbox_Controller() )->create_item( $update_request );
	$updated_remote  = axismundi_actors_get_by_uri( $remote_uri );
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'a verified complete Update(Actor) refreshes the existing cache row and records the Activity', $update_response instanceof WP_REST_Response && 202 === $update_response->get_status() && $updated_remote instanceof Axismundi_Actor && 'Bridge Remote Updated' === $updated_remote->get_display_name() && axismundi_act_get( $ax_bridge_update_activity ) instanceof Axismundi_Activity );

	add_filter( 'axismundi_op_post_lifecycle_owner', 'ax_bridge_inbox_fixture_lifecycle_owner', 100 );
	$ax_bridge_quote_post = (int) wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'draft', 'post_author' => $ax_bridge_inbox_user, 'post_title' => 'Quote target', 'post_content' => '<p>Quoted.</p>' ) );
	if ( $ax_bridge_quote_post > 0 && $local instanceof Axismundi_Actor ) {
		$assignment = axismundi_op_set_post_attribution( $ax_bridge_quote_post, $local->get_uri(), $ax_bridge_inbox_user );
		if ( is_wp_error( $assignment ) ) { throw new RuntimeException( $assignment->get_error_message() ); }
		wp_update_post( array( 'ID' => $ax_bridge_quote_post, 'post_status' => 'publish' ) );
	}
	remove_filter( 'axismundi_op_post_lifecycle_owner', 'ax_bridge_inbox_fixture_lifecycle_owner', 100 );
	$quoted_uri = $ax_bridge_quote_post > 0 ? add_query_arg( 'p', $ax_bridge_quote_post, home_url( '/' ) ) : '';
	update_post_meta( $ax_bridge_quote_post, AXISMUNDI_OP_POST_QUOTE_POLICY_META, 'anyone' );
	/*
	 * A quoted Object needs an author before anyone can approve quoting it, and attribution
	 * is read from the ledger rather than from `post_author`. The fixture suppresses the
	 * lifecycle owner while inserting, so no Create exists and the target resolves as
	 * unattributed -- correct behaviour, and not the subject of this audit. Record the
	 * publication the fixture skipped, so the QuoteRequest meets a published Object.
	 */
	$quote_create = $local instanceof Axismundi_Actor
		? axismundi_act_record_activity(
			array(
				'type'   => 'Create',
				'actor'  => $local->get_uri(),
				'object' => $quoted_uri,
				'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			),
			'outbound'
		)
		: null;
	if ( $quote_create instanceof Axismundi_Activity ) { $ax_bridge_quote_create = $quote_create->get_uri(); }
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'the quoted Object carries the attribution its recorded publication gave it', $quote_create instanceof Axismundi_Activity && $local instanceof Axismundi_Actor && $local->get_uri() === axismundi_act_get_object_attribution( $quoted_uri ) );
	$quote_payload = array(
		'id'         => $ax_bridge_quote_activity,
		'type'       => 'QuoteRequest',
		'actor'      => $remote_uri,
		'object'     => $quoted_uri,
		'instrument' => array( 'id' => $remote_uri . '/statuses/quote', 'type' => 'Note', 'attributedTo' => $remote_uri, 'quote' => $quoted_uri ),
		'to'         => array( $local->get_uri() ),
	);
	$quote_request = new WP_REST_Request( 'POST', '/activitypub/1.0/inbox' );
	$quote_request->set_header( 'Content-Type', 'application/activity+json' );
	$quote_request->set_body( wp_json_encode( $quote_payload ) );
	$quote_response = ( new Activitypub\Rest\Inbox_Controller() )->create_item( $quote_request );
	$quote_stored   = axismundi_act_get( $ax_bridge_quote_activity );
	$quote_decision = $quote_stored instanceof Axismundi_Activity ? axismundi_act_get_quote_request_decision( $quote_stored->get_uri() ) : null;
	$quote_decision_payload = $quote_decision instanceof Axismundi_Activity ? $quote_decision->get_payload() : array();
	$ax_bridge_quote_decision = $quote_decision instanceof Axismundi_Activity ? $quote_decision->get_uri() : '';
	$ax_bridge_quote_auth = (string) ( $quote_decision_payload['result'] ?? '' );
	$quote_authorization = '' !== $ax_bridge_quote_auth ? axismundi_act_get_quote_authorization( $ax_bridge_quote_auth ) : null;
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'a verified QuoteRequest composes through the generic Inbox into one Activities-owned Accept and authorization', $quote_response instanceof WP_REST_Response && 202 === $quote_response->get_status() && $quote_stored instanceof Axismundi_Activity && $quote_decision instanceof Axismundi_Activity && 'Accept' === $quote_decision->get_type() && 'outbound' === $quote_decision->get_direction() && is_array( $quote_authorization ) && 'active' === $quote_authorization['status'] );

	add_filter( 'axismundi_op_post_lifecycle_owner', 'ax_bridge_inbox_fixture_lifecycle_owner', 100 );
	$ax_bridge_note_post = (int) wp_insert_post( array( 'post_status' => 'draft', 'post_author' => $ax_bridge_inbox_user, 'post_title' => 'Reaction target', 'post_content' => '<p>React here.</p>' ) );
	if ( $ax_bridge_note_post > 0 && $local instanceof Axismundi_Actor ) {
		$assignment = axismundi_op_set_post_attribution( $ax_bridge_note_post, $local->get_uri(), $ax_bridge_inbox_user );
		if ( is_wp_error( $assignment ) ) { throw new RuntimeException( $assignment->get_error_message() ); }
		wp_update_post( array( 'ID' => $ax_bridge_note_post, 'post_status' => 'publish' ) );
	}
	remove_filter( 'axismundi_op_post_lifecycle_owner', 'ax_bridge_inbox_fixture_lifecycle_owner', 100 );
	$reaction_post = get_post( $ax_bridge_note_post );
	$note_uri      = $reaction_post instanceof WP_Post ? axismundi_op_post_object_uri( $reaction_post ) : '';

	/*
	 * Misskey uses Like plus both `content` and `_misskey_reaction`, rather than a
	 * compact EmojiReact. Exercise the official shared Inbox controller because the
	 * bridge must still derive the local recipient from the object when the activity's
	 * direct audience is incomplete.
	 */
	$reaction_payload = array(
		'id'                 => $ax_bridge_reaction_activity,
		'type'               => 'Like',
		'actor'              => $remote_uri,
		'object'             => $note_uri,
		'content'            => $ax_bridge_reaction_shortcode,
		'_misskey_reaction'  => $ax_bridge_reaction_shortcode,
		'tag'                => array(
			array(
				'id'   => 'https://example.com/emojis/' . $ax_bridge_reaction_shortcode_key,
				'type' => 'Emoji',
				'name' => $ax_bridge_reaction_shortcode,
				'icon' => array( 'type' => 'Image', 'url' => 'https://example.com/media/' . $ax_bridge_reaction_shortcode_key . '.png', 'mediaType' => 'image/png' ),
			)
		),
	);
	$reaction_request = new WP_REST_Request( 'POST', '/activitypub/1.0/inbox' );
	$reaction_request->set_header( 'Content-Type', 'application/activity+json' );
	$reaction_request->set_body( wp_json_encode( $reaction_payload ) );
	$reaction_response = ( new Activitypub\Rest\Inbox_Controller() )->create_item( $reaction_request );
	$reaction_stored   = axismundi_act_get( $ax_bridge_reaction_activity );
	$reaction_row      = $wpdb->get_row( $wpdb->prepare( 'SELECT direction, reaction_key FROM ' . axismundi_act_activities_table() . ' WHERE activity_uri = %s', $ax_bridge_reaction_activity ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- assert the repository column that owns reaction identity.
	$reaction_emoji = function_exists( 'axismundi_emoji_get' ) ? axismundi_emoji_get( $ax_bridge_inbox_host, $ax_bridge_reaction_shortcode_key ) : null;
	$ax_bridge_reaction_emoji_id = is_array( $reaction_emoji ) ? (int) ( $reaction_emoji['id'] ?? 0 ) : 0;
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'a Misskey Like with matching content and _misskey_reaction resolves a local Note target and reaches the ledger as a custom reaction', '' !== $note_uri && $local instanceof Axismundi_Actor && $local->get_uri() === ( axismundi_activitypub_bridge_object_actor( $note_uri )?->get_uri() ?? '' ) && $reaction_response instanceof WP_REST_Response && 202 === $reaction_response->get_status() && $reaction_stored instanceof Axismundi_Activity && is_array( $reaction_row ) && 'inbound' === (string) $reaction_row['direction'] && 'custom:' . $ax_bridge_inbox_host . ':' . $ax_bridge_reaction_shortcode_key === (string) $reaction_row['reaction_key'] );
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'an inbound first-party reaction observes its declared emoji with the authority policy while retaining it against the reacted Object', is_array( $reaction_emoji ) && 'remote' === (string) $reaction_emoji['scope'] && 0 < $ax_bridge_reaction_emoji_id && null !== $reaction_emoji['verified_at'] && 'unverified' !== (string) $reaction_emoji['review_reason'] && 'https://example.com/media/' . $ax_bridge_reaction_shortcode_key . '.png' === (string) $reaction_emoji['source_url'] && 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . axismundi_emoji_references_table() . ' WHERE emoji_id = %d AND subject_kind = %s AND subject_uri_hash = %s', $ax_bridge_reaction_emoji_id, 'object', hash( 'sha256', $note_uri ) ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- verify provenance and reference lifetimes independently through the Inbox.
	$quote_revoked = '' !== $ax_bridge_quote_auth ? axismundi_act_revoke_quote_authorization( $ax_bridge_quote_auth, 'fixture' ) : null;
	$quote_deletes = '' !== $ax_bridge_quote_auth ? array_values( array_filter( axismundi_act_get_by_object( $ax_bridge_quote_auth, 50 ), static fn( Axismundi_Activity $item ) : bool => 'Delete' === $item->get_type() && 'outbound' === $item->get_direction() ) ) : array();
	$ax_bridge_quote_delete = isset( $quote_deletes[0] ) ? $quote_deletes[0]->get_uri() : '';
	$quote_delete_delivery  = '' !== $ax_bridge_quote_delete ? axismundi_activitypub_bridge_find_delivery( $ax_bridge_quote_delete ) : 0;
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'revoking that stamp records one privacy-minimal Delete and composes it into the Bridge delivery queue', is_array( $quote_revoked ) && 'revoked' === $quote_revoked['status'] && 1 === count( $quote_deletes ) && $quote_delete_delivery > 0 );

	$actor_payload       = $payload;
	$actor_payload['id'] = $ax_bridge_actor_activity;
	$actor_request       = new WP_REST_Request( 'POST', '/activitypub/1.0/actors/' . $ax_bridge_inbox_user . '/inbox' );
	$actor_request->set_param( 'user_id', $ax_bridge_inbox_user );
	$actor_request->set_param( 'type', 'Follow' );
	$actor_request->set_header( 'Content-Type', 'application/activity+json' );
	$actor_request->set_body( wp_json_encode( $actor_payload ) );
	$actor_response = ( new Activitypub\Rest\Actors_Inbox_Controller() )->create_item( $actor_request );
	$actor_stored   = axismundi_act_get( $ax_bridge_actor_activity );
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'the per-Actor Inbox action composition returns 202', $actor_response instanceof WP_REST_Response && 202 === $actor_response->get_status() );
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'the per-Actor Inbox records the Activity through the same URI-keyed ledger', $actor_stored instanceof Axismundi_Activity && 'inbound' === $actor_stored->get_direction() );
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'official Inbox persistence remains dormant for both controller paths', 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND (post_content LIKE %s OR post_content LIKE %s)", 'ap_inbox', '%' . $wpdb->esc_like( $ax_bridge_inbox_activity ) . '%', '%' . $wpdb->esc_like( $ax_bridge_actor_activity ) . '%' ) ) ); // phpcs:ignore WordPress.DB

	$replay = ( new Activitypub\Rest\Inbox_Controller() )->create_item( $request );
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'an identical delivery replay is idempotently acknowledged', $replay instanceof WP_REST_Response && 202 === $replay->get_status() && $stored->get_id() === axismundi_act_get( $ax_bridge_inbox_activity )->get_id() );

	$mention_payload = array(
		'id'     => $ax_bridge_mention_activity,
		'type'   => 'Create',
		'actor'  => $remote_uri,
		'to'     => array( 'https://www.w3.org/ns/activitystreams#Public' ),
		'object' => array(
		'id'      => $ax_bridge_mention_object,
			'type'    => 'Note',
			'attributedTo' => $remote_uri,
			'to'      => array( 'https://www.w3.org/ns/activitystreams#Public' ),
			'tag'     => array( array( 'type' => 'Mention', 'href' => $local->get_uri(), 'name' => '@fixture@example.test' ) ),
			'content' => '<p>Private content is not copied into diagnostics.</p>',
		),
	);
	$mention_request = new WP_REST_Request( 'POST', '/activitypub/1.0/inbox' );
	$mention_request->set_header( 'Content-Type', 'application/activity+json' );
	$mention_request->set_body( wp_json_encode( $mention_payload ) );
	$mention_response = ( new Activitypub\Rest\Inbox_Controller() )->create_item( $mention_request );
	$mention_stored   = axismundi_act_get( $ax_bridge_mention_activity );
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'a verified shared-Inbox Mention href can supplement an otherwise absent local audience target', $mention_response instanceof WP_REST_Response && 202 === $mention_response->get_status() && $mention_stored instanceof Axismundi_Activity );
	$mention_object = axismundi_op_get_remote_object( $ax_bridge_mention_object );
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'a verified inbound Create caches its complete self-consistent embedded Object without a second network fetch', is_array( $mention_object ) && $remote_uri === $mention_object['attributed_to_uri'] && false !== strpos( (string) $mention_object['content'], 'Private content' ) );

	$untargeted                  = $payload;
	$ax_bridge_fallback_activity = 'https://example.com/activities/' . wp_generate_uuid4();
	$untargeted['id']            = $ax_bridge_fallback_activity;
	$untargeted['actor']         = $remote_uri;
	$untargeted['object']        = $remote_uri . '/unclaimed';
	$untargeted['to']            = array( 'https://www.w3.org/ns/activitystreams#Public' );
	$untargeted_request = new WP_REST_Request( 'POST', '/activitypub/1.0/inbox' );
	$untargeted_request->set_header( 'Content-Type', 'application/activity+json' );
	$untargeted_request->set_body( wp_json_encode( $untargeted ) );
	$untargeted_response = ( new Activitypub\Rest\Inbox_Controller() )->create_item( $untargeted_request );
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'an Activity with no local target is acknowledged without creating an official Inbox CPT row', $untargeted_response instanceof WP_REST_Response && 202 === $untargeted_response->get_status() && true === apply_filters( 'activitypub_skip_inbox_storage', false, $untargeted ) && null === axismundi_act_get( $untargeted['id'] ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_content LIKE %s", 'ap_inbox', '%' . $wpdb->esc_like( $ax_bridge_fallback_activity ) . '%' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- no-target traffic is not a product Inbox member or an official fallback row.
	$untargeted_dispatched = apply_filters( 'rest_post_dispatch', $untargeted_response, rest_get_server(), $untargeted_request );
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'a no-target Inbox POST keeps the official acknowledgement unchanged', $untargeted_dispatched instanceof WP_REST_Response && $untargeted_response instanceof WP_REST_Response && 202 === $untargeted_dispatched->get_status() && wp_json_encode( $untargeted_response->get_data() ) === wp_json_encode( $untargeted_dispatched->get_data() ) );

	$schema_unavailable = $untargeted;
	$schema_unavailable['id'] = 'https://example.com/activities/' . wp_generate_uuid4();
	$schema_unavailable_request = new WP_REST_Request( 'POST', '/activitypub/1.0/inbox' );
	$schema_unavailable_request->set_header( 'Content-Type', 'application/activity+json' );
	$schema_unavailable_request->set_body( wp_json_encode( $schema_unavailable ) );
	axismundi_activitypub_bridge_inbox_outcome( $schema_unavailable, new WP_Error( 'ax_act_schema' ) );
	$schema_unavailable_response = apply_filters(
		'rest_post_dispatch',
		new WP_REST_Response( array( 'title' => 'Approval Required', 'status' => '202' ), 202 ),
		rest_get_server(),
		$schema_unavailable_request
	);
	$schema_unavailable_headers = $schema_unavailable_response instanceof WP_REST_Response ? $schema_unavailable_response->get_headers() : array();
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'an Activity ledger schema failure turns the official POST acknowledgement into a retryable 503', $schema_unavailable_response instanceof WP_REST_Response && 503 === $schema_unavailable_response->get_status() && 'about:blank' === (string) ( $schema_unavailable_response->get_data()['type'] ?? '' ) && 'Service Unavailable' === (string) ( $schema_unavailable_response->get_data()['title'] ?? '' ) && ! str_contains( (string) wp_json_encode( $schema_unavailable_response->get_data() ), 'Approval Required' ) && (string) AXISMUNDI_ACTIVITYPUB_BRIDGE_INBOX_RETRY_AFTER === (string) ( $schema_unavailable_headers['Retry-After'] ?? '' ) && str_starts_with( (string) ( $schema_unavailable_headers['Content-Type'] ?? '' ), 'application/activity+json' ) );
	$not_ready = $untargeted;
	$not_ready['id'] = 'https://example.com/activities/' . wp_generate_uuid4();
	$not_ready_request = new WP_REST_Request( 'POST', '/activitypub/1.0/inbox' );
	$not_ready_request->set_body( wp_json_encode( $not_ready ) );
	axismundi_activitypub_bridge_inbox_outcome( $not_ready, new WP_Error( 'ax_bridge_inbox_not_ready' ) );
	$not_ready_original = new WP_REST_Response( array( 'title' => 'Approval Required', 'status' => '202' ), 202 );
	$not_ready_response = apply_filters( 'rest_post_dispatch', $not_ready_original, rest_get_server(), $not_ready_request );
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'a Bridge-not-ready outcome leaves the official CPT fallback acknowledgement untouched', $not_ready_response instanceof WP_REST_Response && 202 === $not_ready_response->get_status() && wp_json_encode( $not_ready_original->get_data() ) === wp_json_encode( $not_ready_response->get_data() ) );

	$moderated = $untargeted;
	$moderated['id'] = 'https://example.com/activities/' . wp_generate_uuid4();
	update_option( 'activitypub_site_blocked_domains', array( $ax_bridge_inbox_host ), false );
	$moderated_request = new WP_REST_Request( 'POST', '/activitypub/1.0/inbox' );
	$moderated_request->set_header( 'Content-Type', 'application/activity+json' );
	$moderated_request->set_body( wp_json_encode( $moderated ) );
	$moderated_response = ( new Activitypub\Rest\Inbox_Controller() )->create_item( $moderated_request );
	$moderated_dispatched = apply_filters( 'rest_post_dispatch', $moderated_response, rest_get_server(), $moderated_request );
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'a moderation-blocked Inbox POST response is left untouched because no Bridge failure outcome exists', $moderated_response instanceof WP_REST_Response && $moderated_dispatched instanceof WP_REST_Response && 202 === $moderated_dispatched->get_status() && wp_json_encode( $moderated_response->get_data() ) === wp_json_encode( $moderated_dispatched->get_data() ) && '' === axismundi_activitypub_bridge_inbox_outcome( $moderated ) );
	$diagnostics = axismundi_activitypub_bridge_inbox_diagnostics();
	$diagnostic_json = wp_json_encode( $diagnostics );
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'bounded diagnostics distinguish recorded and unclaimed Inbox outcomes without copying payload content', count( $diagnostics ) <= 50 && str_contains( $diagnostic_json, 'recorded' ) && str_contains( $diagnostic_json, 'unclaimed' ) && ! str_contains( $diagnostic_json, 'Private content' ) );
} finally {
	remove_filter( 'axismundi_op_post_lifecycle_owner', 'ax_bridge_inbox_fixture_lifecycle_owner', 100 );
	$wpdb->delete( axismundi_act_relations_table(), array( 'initiating_activity_uri' => $ax_bridge_inbox_activity ) ); // phpcs:ignore WordPress.DB
	$wpdb->delete( axismundi_act_relations_table(), array( 'initiating_activity_uri' => $ax_bridge_actor_activity ) ); // phpcs:ignore WordPress.DB
	$wpdb->delete( axismundi_act_activities_table(), array( 'activity_uri' => $ax_bridge_inbox_activity ) ); // phpcs:ignore WordPress.DB
	$wpdb->delete( axismundi_act_activities_table(), array( 'activity_uri' => $ax_bridge_actor_activity ) ); // phpcs:ignore WordPress.DB
	$wpdb->delete( axismundi_act_activities_table(), array( 'activity_uri' => $ax_bridge_mention_activity ) ); // phpcs:ignore WordPress.DB
	$wpdb->delete( axismundi_op_remote_objects_table(), array( 'object_uri' => $ax_bridge_mention_object ) ); // phpcs:ignore WordPress.DB
	$wpdb->delete( axismundi_act_activities_table(), array( 'activity_uri' => $ax_bridge_update_activity ) ); // phpcs:ignore WordPress.DB
	$wpdb->delete( axismundi_act_activities_table(), array( 'activity_uri' => $ax_bridge_quote_activity ) ); // phpcs:ignore WordPress.DB
	$wpdb->delete( axismundi_act_activities_table(), array( 'activity_uri' => $ax_bridge_quote_create ) ); // phpcs:ignore WordPress.DB
	$wpdb->delete( axismundi_act_activities_table(), array( 'activity_uri' => $ax_bridge_reaction_activity ) ); // phpcs:ignore WordPress.DB
	if ( $ax_bridge_reaction_emoji_id > 0 && function_exists( 'axismundi_emoji_references_table' ) && function_exists( 'axismundi_emoji_table' ) ) {
		$wpdb->delete( axismundi_emoji_references_table(), array( 'emoji_id' => $ax_bridge_reaction_emoji_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- remove fixture-owned reference.
		$wpdb->delete( axismundi_emoji_table(), array( 'id' => $ax_bridge_reaction_emoji_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- remove fixture-owned remote emoji.
	}
	if ( '' !== $ax_bridge_quote_decision ) {
		$wpdb->delete( axismundi_act_activities_table(), array( 'activity_uri' => $ax_bridge_quote_decision ) ); // phpcs:ignore WordPress.DB
		$delivery_id = axismundi_activitypub_bridge_find_delivery( $ax_bridge_quote_decision );
		if ( $delivery_id > 0 ) {
			for ( $attempt = 1; $attempt <= 10; ++$attempt ) {
				wp_clear_scheduled_hook( AXISMUNDI_ACTIVITYPUB_BRIDGE_DELIVERY_HOOK, array( $delivery_id, $attempt ) );
			}
			$wpdb->delete( axismundi_activitypub_bridge_delivery_table(), array( 'id' => $delivery_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB
		}
	}
	if ( '' !== $ax_bridge_quote_delete ) {
		$wpdb->delete( axismundi_act_activities_table(), array( 'activity_uri' => $ax_bridge_quote_delete ) ); // phpcs:ignore WordPress.DB
		$delivery_id = axismundi_activitypub_bridge_find_delivery( $ax_bridge_quote_delete );
		if ( $delivery_id > 0 ) {
			for ( $attempt = 1; $attempt <= 10; ++$attempt ) {
				wp_clear_scheduled_hook( AXISMUNDI_ACTIVITYPUB_BRIDGE_DELIVERY_HOOK, array( $delivery_id, $attempt ) );
			}
			$wpdb->delete( axismundi_activitypub_bridge_delivery_table(), array( 'id' => $delivery_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB
		}
	}
	if ( '' !== $ax_bridge_quote_auth ) {
		$wpdb->delete( axismundi_act_quote_authorizations_table(), array( 'authorization_uri_hash' => hash( 'sha256', $ax_bridge_quote_auth ) ) ); // phpcs:ignore WordPress.DB
	}
	if ( $ax_bridge_quote_post > 0 ) {
		wp_delete_post( $ax_bridge_quote_post, true );
	}
	if ( $ax_bridge_note_post > 0 ) {
		wp_delete_post( $ax_bridge_note_post, true );
	}
	wp_clear_scheduled_hook( 'axismundi_actors_cache_remote_instance', array( $ax_bridge_inbox_host ) );
	$wpdb->delete( axismundi_actors_instances_table(), array( 'host_hash' => hash( 'sha256', $ax_bridge_inbox_host ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- remove fixture state before restoring the saved row.
	if ( is_array( $ax_bridge_instance_before ) ) {
		$wpdb->replace( axismundi_actors_instances_table(), $ax_bridge_instance_before ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- restore the exact row, including identity and timestamps, captured before fixture setup.
	}
	if ( false !== $ax_bridge_schedule_before ) {
		wp_schedule_single_event( max( time() + 1, (int) $ax_bridge_schedule_before ), 'axismundi_actors_cache_remote_instance', array( $ax_bridge_inbox_host ) );
	}
	ax_bridge_inbox_assert( $ax_bridge_inbox_results, 'the fixture restores the pre-existing instance cache row after exercising the missing-host path', $ax_bridge_instance_before === axismundi_actors_get_instance( $ax_bridge_inbox_host ) );
	if ( '' !== $ax_bridge_accept_activity ) {
		$wpdb->delete( axismundi_act_activities_table(), array( 'activity_uri' => $ax_bridge_accept_activity ) ); // phpcs:ignore WordPress.DB
		$delivery_id = axismundi_activitypub_bridge_find_delivery( $ax_bridge_accept_activity );
		if ( $delivery_id > 0 ) {
			for ( $attempt = 1; $attempt <= 10; ++$attempt ) {
				wp_clear_scheduled_hook( AXISMUNDI_ACTIVITYPUB_BRIDGE_DELIVERY_HOOK, array( $delivery_id, $attempt ) );
			}
			$wpdb->delete( axismundi_activitypub_bridge_delivery_table(), array( 'id' => $delivery_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB
		}
		$spools = get_posts( array( 'post_type' => 'ap_outbox', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids', 'meta_key' => '_activitypub_external_activity_uri', 'meta_value' => $ax_bridge_accept_activity ) ); // phpcs:ignore WordPress.DB.SlowDBQuery
		foreach ( $spools as $spool_id ) {
			wp_delete_post( (int) $spool_id, true );
		}
	}
	if ( '' !== $ax_bridge_fallback_activity ) {
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->posts} WHERE post_type = %s AND post_content LIKE %s", 'ap_inbox', '%' . $wpdb->esc_like( $ax_bridge_fallback_activity ) . '%' ) ); // phpcs:ignore WordPress.DB
	}
	foreach ( array_unique( $ax_bridge_inbox_actor_ids ) as $identity_id ) {
		foreach ( array( axismundi_actors_texts_table(), axismundi_actors_addresses_table(), axismundi_actors_endpoints_table(), axismundi_actors_asset_cache_table(), axismundi_actors_keys_table(), axismundi_actors_fetch_state_table() ) as $table ) {
			$wpdb->delete( $table, array( 'identity_id' => (int) $identity_id ) ); // phpcs:ignore WordPress.DB
		}
		$wpdb->delete( axismundi_actors_actors_table(), array( 'identity_id' => (int) $identity_id ) ); // phpcs:ignore WordPress.DB
		$wpdb->delete( axismundi_actors_identities_table(), array( 'id' => (int) $identity_id ) ); // phpcs:ignore WordPress.DB
	}
	if ( $ax_bridge_inbox_user > 0 && get_userdata( $ax_bridge_inbox_user ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $ax_bridge_inbox_user );
	}
	if ( null === $ax_bridge_diagnostics_before ) {
		delete_option( 'axismundi_activitypub_bridge_inbox_diagnostics' );
	} else {
		update_option( 'axismundi_activitypub_bridge_inbox_diagnostics', $ax_bridge_diagnostics_before, false );
	}
	if ( null === $ax_bridge_site_blocks_before ) {
		delete_option( 'activitypub_site_blocked_domains' );
	} else {
		update_option( 'activitypub_site_blocked_domains', $ax_bridge_site_blocks_before, false );
	}
}

$ax_bridge_inbox_failures = count( array_filter( $ax_bridge_inbox_results, static fn( bool $result ) : bool => ! $result ) );
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI test output.
printf( "\n== %d checks, %d failed ==\n", count( $ax_bridge_inbox_results ), $ax_bridge_inbox_failures );
if ( class_exists( 'WP_CLI' ) ) {
	WP_CLI::halt( $ax_bridge_inbox_failures > 0 ? 1 : 0 );
}
exit( $ax_bridge_inbox_failures > 0 ? 1 : 0 );
