<?php
/**
 * Remote WebFinger/Actor discovery regression. All HTTP is intercepted; no fixture
 * request leaves wp-env. Dev-only and dist-excluded.
 *
 * @package AxismundiActors
 */

defined( 'ABSPATH' ) || exit( 1 );

require_once dirname( __DIR__ ) . '/includes/repository.php';
require_once dirname( __DIR__ ) . '/includes/webfinger.php';
require_once dirname( __DIR__ ) . '/includes/remote-discovery.php';

global $wpdb;
$ax_remote_results = array();
$ax_remote_ids     = array();
$ax_remote_name    = 'Remote Alice';
$ax_remote_requests = array();
$ax_remote_signing = array();
$ax_remote_hook = static function ( array $args, ?Axismundi_Actor $signer, string $url ) use ( &$ax_remote_signing ) : array {
	$ax_remote_signing[] = array( $url, $signer ? $signer->get_uri() : null, $args['key_id'] ?? null );
	return $args;
};

/** @param array $results Accumulator. @param string $label Contract. @param bool $condition Holds. */
function ax_remote_assert( array &$results, string $label, bool $condition ) : void {
	$results[] = $condition;
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI test output.
	printf( "[%s] %s\n", $condition ? 'PASS' : 'FAIL', $label );
}

/** @return array<string,mixed> HTTP response fixture. */
function ax_remote_response( string $type, string $body, int $code = 200 ) : array {
	return array(
		'headers'  => array( 'content-type' => $type ),
		'body'     => $body,
		'response' => array( 'code' => $code, 'message' => 'Fixture' ),
		'cookies'  => array(),
		'filename' => null,
	);
}

$ax_remote_http = static function ( $preempt, array $args, string $url ) use ( &$ax_remote_name, &$ax_remote_requests ) {
	$headers = array_change_key_case( (array) $args['headers'], CASE_LOWER );
	$ax_remote_requests[$url] = array( $args['key_id'] ?? null, isset( $headers['signature'] ) || isset( $headers['signature-input'] ), ! empty( $headers['date'] ) );
	if ( in_array( $url, array( 'https://example.com/featured-audit', 'https://example.com/moderators-audit' ), true ) ) {
		return ax_remote_response( 'application/activity+json', wp_json_encode( array( 'id' => $url, 'type' => 'OrderedCollection', 'orderedItems' => array() ) ) );
	}
	if ( 'https://example.com/actor-denied' === $url ) {
		return ax_remote_response( 'application/activity+json', '{}', 401 );
	}
	if ( str_starts_with( $url, 'https://example.com/.well-known/webfinger' ) ) {
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$acct = (string) ( $query['resource'] ?? '' );
		if ( 'acct:remote_alice@example.com' === $acct ) {
			return ax_remote_response(
				'application/jrd+json',
				wp_json_encode( array( 'subject' => $acct, 'links' => array( array( 'rel' => 'self', 'type' => 'application/activity+json', 'href' => 'https://example.com/users/alice' ), array( 'rel' => 'http://ostatus.org/schema/1.0/subscribe', 'template' => 'https://example.com/authorize_interaction?uri={uri}' ) ) ) )
			);
		}
		if ( 'acct:id_mismatch@example.com' === $acct ) {
			return ax_remote_response(
				'application/jrd+json',
				wp_json_encode( array( 'subject' => $acct, 'links' => array( array( 'rel' => 'self', 'type' => 'application/activity+json', 'href' => 'https://example.com/users/mismatch' ) ) ) )
			);
		}
	}
	if ( 'https://example.com/users/alice' === $url ) {
		return ax_remote_response(
			'application/activity+json',
			wp_json_encode(
				array(
					'@context'          => 'https://www.w3.org/ns/activitystreams',
					'id'                => $url,
					'type'              => 'Person',
					'preferredUsername' => 'alice-example',
					'name'              => $ax_remote_name,
					'summary'           => '<p>Hello remote world.</p>',
					'url'               => 'https://example.com/@alice',
					'inbox'             => 'https://example.com/users/alice/inbox',
					'outbox'            => 'https://example.com/users/alice/outbox',
					'followers'         => 'https://example.com/users/alice/followers',
					'following'         => 'https://example.com/users/alice/following',
					'featured'          => 'https://example.com/users/alice/featured',
					'endpoints'         => array( 'sharedInbox' => 'https://example.com/inbox/shared' ),
					'icon'              => array( 'type' => 'Image', 'url' => 'https://example.com/alice.png' ),
				)
			)
		);
	}
	if ( 'https://example.com/users/mismatch' === $url ) {
		return ax_remote_response(
			'application/activity+json',
			wp_json_encode( array( 'id' => 'https://evil.example/users/substitute', 'type' => 'Person', 'preferredUsername' => 'mallory', 'inbox' => 'https://evil.example/inbox', 'outbox' => 'https://evil.example/outbox' ) )
		);
	}
	if ( 'https://example.com/category/2/general-discussion' === $url ) {
		return ax_remote_response(
			'application/activity+json',
			wp_json_encode(
				array(
					'@context'          => 'https://www.w3.org/ns/activitystreams',
					'id'                => 'https://example.com/category/2',
					'type'              => 'Group',
					'preferredUsername' => 'general',
					'name'              => 'General Discussion',
					'url'               => $url,
					'inbox'             => 'https://example.com/category/2/inbox',
					'outbox'            => 'https://example.com/category/2/outbox',
				)
			)
		);
	}
	if ( 'https://example.com/bad-type' === $url ) {
		return ax_remote_response( 'text/html', '{}' );
	}
	if ( 'https://example.com/too-large' === $url ) {
		return ax_remote_response( 'application/json', str_repeat( 'x', AXISMUNDI_ACTORS_REMOTE_MAX_BYTES ) );
	}
	if ( 'https://example.com/redirect' === $url ) {
		return ax_remote_response( 'application/json', '{}', 302 );
	}
	return new WP_Error( 'ax_remote_unexpected_http', 'Unexpected fixture URL: ' . $url );
};

try {
	add_filter( 'pre_http_request', $ax_remote_http, 10, 3 );
	add_filter( 'axismundi_actors_remote_actor_request_args', $ax_remote_hook, 20, 3 );

	$unsafe_local = axismundi_actors_normalize_remote_acct( 'alice@127.0.0.1' );
	$unsafe_http  = axismundi_actors_remote_get_json( 'http://example.com/actor', array( 'application/json' ) );
	ax_remote_assert( $ax_remote_results, 'private/local authorities and non-HTTPS URLs are rejected before fetch', is_wp_error( $unsafe_local ) && is_wp_error( $unsafe_http ) );
	$template = axismundi_actors_remote_follow_template( '@remote_alice@example.com' );
	ax_remote_assert( $ax_remote_results, 'remote follow reads a verified WebFinger subscribe template without creating an Actor snapshot', is_string( $template ) && 'https://example.com/authorize_interaction?uri={uri}' === $template && null === axismundi_actors_get_by_uri( 'https://example.com/users/alice' ) );

	$actor = axismundi_actors_discover_remote_actor( '@remote_alice@example.com' );
	$actor_url = 'https://example.com/users/alice';
	ax_remote_assert( $ax_remote_results, 'unsigned discovery invokes the signing hook only for the Actor, without producing a signature', array( array( $actor_url, null, null ) ) === $ax_remote_signing && array( null, false ) === array_slice( $ax_remote_requests[$actor_url] ?? array(), 0, 2 ) );
	ax_remote_assert( $ax_remote_results, 'WebFinger discovers and persists one remote Person', $actor instanceof Axismundi_Actor && ! $actor->is_local() && null === $actor->get_scope() && 'Person' === $actor->get_type() && 'https://example.com/users/alice' === $actor->get_uri() );
	if ( $actor instanceof Axismundi_Actor ) {
		$ax_remote_ids[] = $actor->get_identity_id();
	}

	$rows = $actor instanceof Axismundi_Actor ? axismundi_actors_get_addresses( $actor->get_identity_id() ) : array();
	$acct_rows = array_values( array_filter( $rows, static fn( array $row ) : bool => 'acct' === $row['address_type'] ) );
	ax_remote_assert( $ax_remote_results, 'the requested acct is recorded only after successful Actor validation', 1 === count( $acct_rows ) && 'remote_alice@example.com' === $acct_rows[0]['address'] && ! empty( $acct_rows[0]['verified_at'] ) );
	/*
	 * An acct names an Actor only together with a kind: a Person and a Group may share one on a
	 * host, so an untyped lookup would have to guess, and "whichever was cached first" differs
	 * from site to site. It answers with nothing instead.
	 */
	$by_acct = axismundi_actors_get_by_remote_acct( '@remote_alice@example.com', 'Person' );
	ax_remote_assert(
		$ax_remote_results,
		'a cached remote Actor resolves by its exact verified acct and kind, and never by acct alone',
		$actor instanceof Axismundi_Actor
			&& $by_acct instanceof Axismundi_Actor
			&& $actor->get_identity_id() === $by_acct->get_identity_id()
			&& null === axismundi_actors_get_by_remote_acct( '@remote_alice@other.example', 'Person' )
			// The same acct asked for as the wrong kind is a different question with no answer.
			&& null === axismundi_actors_get_by_remote_acct( '@remote_alice@example.com', 'Group' )
			&& null === axismundi_actors_get_by_remote_acct( '@remote_alice@example.com' )
	);

	$stored = $actor instanceof Axismundi_Actor ? axismundi_actors_get_by_uri( $actor->get_uri() ) : null;
	ax_remote_assert( $ax_remote_results, 'remote snapshot fields are normalized while bounded detail remains available', $stored instanceof Axismundi_Actor && 'alice-example' === $stored->get_preferred_username() && 'Remote Alice' === $stored->get_display_name() && str_contains( (string) axismundi_actors_get_meta( $stored->get_identity_id(), 'remote_payload' ), 'alice.png' ) );
	$stored_endpoints = $stored instanceof Axismundi_Actor ? axismundi_actors_get_endpoints( $stored ) : array();
	ax_remote_assert( $ax_remote_results, 'Actor payload discovery captures collection and sharedInbox endpoint roles', 6 === count( $stored_endpoints ) && 'https://example.com/inbox/shared' === ( $stored_endpoints['shared_inbox'] ?? '' ) );

	$first_id       = $actor instanceof Axismundi_Actor ? $actor->get_identity_id() : 0;
	$ax_remote_name = 'Remote Alice Updated';
	$refreshed      = axismundi_actors_discover_remote_actor( 'acct:remote_alice@example.com' );
	ax_remote_assert( $ax_remote_results, 'rediscovery refreshes the same identity instead of duplicating it', $refreshed instanceof Axismundi_Actor && $first_id === $refreshed->get_identity_id() && 'Remote Alice Updated' === $refreshed->get_display_name() );
	if ( function_exists( 'axismundi_activitypub_bridge_proxy_request_args' ) ) {
		require_once dirname( __DIR__ ) . '/includes/admin.php';
		$user = get_current_user_id();
		$admin = (int) ( get_users( array( 'role' => 'administrator', 'fields' => 'ID', 'number' => 1 ) )[0] ?? 0 );
		wp_set_current_user( $admin );
		try {
			$signer = axismundi_actors_remote_admin_signer();
			$ax_remote_signing = array();
			$signed = $signer ? axismundi_actors_discover_remote_actor( 'acct:remote_alice@example.com', $signer ) : null;
			$key_id = $signer ? $signer->get_uri() . '#main-key' : '';
			ax_remote_assert( $ax_remote_results, 'Bridge signs only the Actor GET with the selected acting Actor key and a Date header', $signer && array( array( $actor_url, $signer->get_uri(), $key_id ) ) === $ax_remote_signing && array( $key_id, true, true ) === ( $ax_remote_requests[$actor_url] ?? null ) );
			ax_remote_assert( $ax_remote_results, 'signed Actor documents refresh the existing shared cache identity', $signed instanceof Axismundi_Actor && $first_id === $signed->get_identity_id() );
		} finally {
			wp_set_current_user( $user );
		}
	}
	$ax_remote_signing = array();
	$featured = axismundi_actors_fetch_featured_snapshot( $actor, 'https://example.com/featured-audit' );
	$moderators = axismundi_actors_fetch_moderators_snapshot( 'https://example.com/moderators-audit' );
	ax_remote_assert( $ax_remote_results, 'featured and moderators never call the Actor signing hook', array() === $featured && array() === $moderators && array() === $ax_remote_signing );
	$denied = axismundi_actors_discover_remote_actor_uri( 'https://example.com/actor-denied' );
	ax_remote_assert( $ax_remote_results, 'unsigned Actor authorization failures preserve the status and explain the missing signature', is_wp_error( $denied ) && 'ax_actors_remote_authorization' === $denied->get_error_code() && 401 === ( $denied->get_error_data()['status'] ?? null ) );
	$from_profile = axismundi_actors_discover_remote_input( 'https://example.com/@remote_alice' );
	$from_id      = axismundi_actors_discover_remote_input( 'https://example.com/users/alice' );
	ax_remote_assert( $ax_remote_results, 'admin input accepts /@handle profile aliases through WebFinger and exact canonical Actor URLs', $from_profile instanceof Axismundi_Actor && $from_id instanceof Axismundi_Actor && $first_id === $from_profile->get_identity_id() && $first_id === $from_id->get_identity_id() );
	$from_group_profile = axismundi_actors_discover_remote_input( 'https://example.com/category/2/general-discussion' );
	if ( $from_group_profile instanceof Axismundi_Actor ) {
		$ax_remote_ids[] = $from_group_profile->get_identity_id();
	}
	ax_remote_assert( $ax_remote_results, 'a direct human Group URL may resolve to a different immutable id only when the Actor echoes that exact URL', $from_group_profile instanceof Axismundi_Actor && 'Group' === $from_group_profile->get_type() && 'https://example.com/category/2' === $from_group_profile->get_uri() && 'https://example.com/category/2/general-discussion' === $from_group_profile->get_profile_url() );

	$update_payload = array(
		'id'                => 'https://example.com/users/alice',
		'type'              => 'Person',
		'preferredUsername' => 'alice-example',
		'name'              => 'Alice from verified Update',
		'summary'           => '<p>Updated profile.</p>',
		'url'               => 'https://example.com/@alice',
		'inbox'             => 'https://example.com/users/alice/inbox',
		'outbox'            => 'https://example.com/users/alice/outbox',
	);
	$updated_from_activity = axismundi_actors_apply_remote_actor_update( $update_payload, 'https://example.com/users/alice' );
	$unknown_update = $update_payload;
	$unknown_update['id'] = 'https://example.com/users/unknown';
	$unknown_result = axismundi_actors_apply_remote_actor_update( $unknown_update, 'https://example.com/users/unknown' );
	$partial_result = axismundi_actors_apply_remote_actor_update( array( 'id' => 'https://example.com/users/alice', 'type' => 'Person', 'preferredUsername' => 'alice-example' ), 'https://example.com/users/alice' );
	$after_partial  = axismundi_actors_get_by_uri( 'https://example.com/users/alice' );
	ax_remote_assert( $ax_remote_results, 'a complete verified Update refreshes only the existing canonical Actor identity', $updated_from_activity instanceof Axismundi_Actor && $first_id === $updated_from_activity->get_identity_id() && 'Alice from verified Update' === $updated_from_activity->get_display_name() );
	ax_remote_assert( $ax_remote_results, 'Update cannot create an unknown Actor or apply a partial document', is_wp_error( $unknown_result ) && 'ax_actors_update_not_cached' === $unknown_result->get_error_code() && null === axismundi_actors_get_by_uri( 'https://example.com/users/unknown' ) && is_wp_error( $partial_result ) && 'ax_actors_remote_endpoints' === $partial_result->get_error_code() && $after_partial instanceof Axismundi_Actor && 'Alice from verified Update' === $after_partial->get_display_name() );

	$mismatch = axismundi_actors_discover_remote_actor( 'id_mismatch@example.com' );
	ax_remote_assert( $ax_remote_results, 'an Actor id that differs from the WebFinger self URI is rejected', is_wp_error( $mismatch ) && 'ax_actors_remote_identity' === $mismatch->get_error_code() && null === axismundi_actors_get_by_uri( 'https://evil.example/users/substitute' ) );

	$wrong_type = axismundi_actors_remote_get_json( 'https://example.com/bad-type', array( 'application/json' ) );
	$too_large  = axismundi_actors_remote_get_json( 'https://example.com/too-large', array( 'application/json' ) );
	$redirect   = axismundi_actors_remote_get_json( 'https://example.com/redirect', array( 'application/json' ) );
	ax_remote_assert( $ax_remote_results, 'content type, one-megabyte limit, and redirect denial are enforced', is_wp_error( $wrong_type ) && 'ax_actors_remote_content_type' === $wrong_type->get_error_code() && is_wp_error( $too_large ) && 'ax_actors_remote_size' === $too_large->get_error_code() && is_wp_error( $redirect ) && 'ax_actors_remote_status' === $redirect->get_error_code() );

	if ( $updated_from_activity instanceof Axismundi_Actor ) {
		axismundi_actors_set_status( $updated_from_activity->get_identity_id(), 'tombstone' );
		$tombstoned = axismundi_actors_discover_remote_actor( 'remote_alice@example.com' );
		ax_remote_assert( $ax_remote_results, 'rediscovery never resurrects a tombstoned remote identity', is_wp_error( $tombstoned ) && 'ax_actors_remote_conflict' === $tombstoned->get_error_code() );
	}
} finally {
	remove_filter( 'pre_http_request', $ax_remote_http, 10 );
	foreach ( array_unique( $ax_remote_ids ) as $identity_id ) {
		$wpdb->delete( axismundi_actors_addresses_table(), array( 'identity_id' => (int) $identity_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixture cleanup.
		$wpdb->delete( axismundi_actors_endpoints_table(), array( 'identity_id' => (int) $identity_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixture cleanup.
		$wpdb->delete( axismundi_actors_actors_table(), array( 'identity_id' => (int) $identity_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixture cleanup.
		$wpdb->delete( axismundi_actors_identities_table(), array( 'id' => (int) $identity_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixture cleanup.
	}
	$wpdb->delete( axismundi_actors_instances_table(), array( 'host_hash' => axismundi_actors_host_hash( 'example.com' ) ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixture cleanup.
}

$ax_remote_failures = count( array_filter( $ax_remote_results, static fn( bool $result ) : bool => ! $result ) );
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI test output.
printf( "\n== %d checks, %d failed ==\n", count( $ax_remote_results ), $ax_remote_failures );
if ( class_exists( 'WP_CLI' ) ) {
	WP_CLI::halt( $ax_remote_failures > 0 ? 1 : 0 );
}
exit( $ax_remote_failures > 0 ? 1 : 0 );
