<?php
/**
 * Read-only dry run for the entitlement transition (DESIGN-ACCOUNT-ENTITLEMENTS §5.0, §11-10).
 *
 * Measures what each user can reach today through the JMAP Session, then proposes the explicit
 * state that would preserve it: one `person` role per authored Account, a per-category `jmap`
 * override where today's exposure exceeds that role, and one default storage allotment per user.
 * It writes nothing. Run with `wp eval-file`.
 */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }
if ( ! \Axismundi\Jmap\access_ready() ) { throw new RuntimeException( 'JMAP access schema is not ready.' ); }

global $wpdb;
$actors_table = axismundi_actors_actors_table();
$system_id = (int) get_option( 'ax_actors_system_actor_id', 0 );
$catalog = \Axismundi\Jmap\runtime_registry()->legacy_permission_catalog();
$todo = 'urn:com.example:jmap:todo';

// The proposed `person` role: every registered permission except Todo, which existing installs opted into per Account.
$person = array();
foreach ( $catalog as $uri => $names ) {
	if ( $todo !== $uri ) { $person = array_merge( $person, $names ); }
}
$person = array_values( array_unique( $person ) );

// 1. Today's exposure, measured per user through the real Session projection.
$session_route = '/' . \Axismundi\Jmap\Http\REST_NAMESPACE . \Axismundi\Jmap\Http\SESSION_ROUTE;
$previous_user = get_current_user_id();
$exposure = array(); // account id => user id => {caps, readOnly, personal}
$users = array_map( 'intval', get_users( array( 'fields' => 'ID' ) ) );
foreach ( $users as $user_id ) {
	wp_set_current_user( $user_id );
	$request = new WP_REST_Request( 'GET', $session_route );
	$request->set_header( 'X-WP-Nonce', wp_create_nonce( 'wp_rest' ) );
	$response = rest_do_request( $request );
	if ( 200 !== $response->get_status() ) { continue; }
	$session = json_decode( wp_json_encode( $response->get_data() ), true );
	foreach ( (array) ( $session['accounts'] ?? array() ) as $account_id => $account ) {
		$exposure[ $account_id ][ $user_id ] = array(
			'caps' => array_keys( (array) $account['accountCapabilities'] ),
			'readOnly' => (bool) $account['isReadOnly'],
			'personal' => (bool) $account['isPersonal'],
		);
	}
}
wp_set_current_user( $previous_user );

// 2. Every local JMAP Account, with its author and today's Todo policy.
$rows = $wpdb->get_results( $wpdb->prepare(
	'SELECT j.actor_id, a.actor_type, a.actor_author, a.transport_user_id, a.status, a.preferred_username
	 FROM %i j JOIN %i a ON a.id = j.actor_id ORDER BY j.actor_id',
	\Axismundi\Jmap\accounts_table(), $actors_table
), ARRAY_A );
if ( $wpdb->last_error ) { throw new RuntimeException( $wpdb->last_error ); }

$accounts = array();
$authored = array(); // user id => account ids
foreach ( $rows as $row ) {
	$id = (int) $row['actor_id'];
	$account_id = \Axismundi\Jmap\account_id_for_actor( $id );
	$author = null === $row['actor_author'] ? null : (int) $row['actor_author'];
	$policy = \Axismundi\Jmap\account_policy( $id, $todo );
	$entry = array(
		'actor' => $id,
		'account' => $account_id,
		'type' => $row['actor_type'],
		'status' => $row['status'],
		'handle' => $row['preferred_username'],
		'author' => $author,
		'todoEnabled' => (bool) ( $policy && $policy->enabled ),
		'usedBytes' => is_wp_error( $bytes = \Axismundi\Jmap\Blobs\account_quota_bytes( $id ) ) ? null : $bytes,
		'exposedTo' => $exposure[ $account_id ] ?? array(),
	);
	if ( $id === $system_id ) {
		$entry['proposedRole'] = null;
		$entry['note'] = 'system Actor: manage_options branch stays as is';
	} elseif ( in_array( $row['status'], array( 'tombstone', 'disabled' ), true ) || ( null !== $author && ! get_userdata( $author ) ) ) {
		// Retired identities: unreachable today, so they take no role, allotment or override.
		$entry['proposedRole'] = null;
		$entry['note'] = 'retired: ' . $row['status'] . ( null !== $author && ! get_userdata( $author ) ? ', author deleted' : '' );
	} elseif ( null === $author ) {
		$entry['proposedRole'] = null;
		$entry['note'] = 'no author: nobody holds it personally; reachable only through delegation';
	} else {
		$entry['proposedRole'] = 'person';
		$authored[ $author ][] = $id;
	}
	// Today's exposure beyond the proposed role becomes an explicit jmap-category allow, so nothing shrinks.
	$entry['proposedJmapOverride'] = $entry['todoEnabled'] && null !== $entry['proposedRole']
		? array( 'mode' => 'merge', 'allow' => $catalog[ $todo ] ?? array() ) : array( 'mode' => 'inherit' );
	$accounts[ $id ] = $entry;
}

// 3. One default storage allotment per user: the signup Actor if they author it, else their oldest authored Account.
$allotments = array();
$additional = array();
foreach ( $authored as $user_id => $ids ) {
	$transport = axismundi_actors_get_transport_actor_for_user( $user_id );
	$pick = $transport && in_array( $transport->get_identity_id(), $ids, true ) ? $transport->get_identity_id() : min( $ids );
	$allotments[ $user_id ] = array( 'account' => $pick, 'rule' => $transport && $pick === $transport->get_identity_id() ? 'signup Actor' : 'oldest authored', 'authored' => $ids );
	foreach ( $ids as $id ) {
		if ( $id === $pick ) { continue; }
		// An additional Account the transition would close for new blob bytes unless grandfathered.
		$additional[] = array( 'user' => $user_id, 'actor' => $id, 'type' => $accounts[ $id ]['type'], 'usedBytes' => $accounts[ $id ]['usedBytes'],
			'canUploadToday' => ! empty( array_filter( $accounts[ $id ]['exposedTo'], static fn( $e ) => ! $e['readOnly'] ) ) );
	}
}

// 4. Users who can sign in but own no Actor: the off-signup path (§10).
$without_actor = array();
foreach ( $users as $user_id ) {
	if ( user_can( $user_id, 'read' ) && empty( $authored[ $user_id ] ) ) { $without_actor[] = $user_id; }
}

echo wp_json_encode( array(
	'personRolePermissions' => count( $person ),
	'accounts' => count( $accounts ),
	'byProposedRole' => array_count_values( array_map( static fn( $a ) => $a['proposedRole'] ?? 'none', $accounts ) ),
	'todoOverrides' => array_values( array_map( static fn( $a ) => $a['actor'], array_filter( $accounts, static fn( $a ) => 'merge' === $a['proposedJmapOverride']['mode'] ) ) ),
	'retired' => count( array_filter( $accounts, static fn( $a ) => str_starts_with( $a['note'] ?? '', 'retired' ) ) ),
	'noAuthor' => array_values( array_map( static fn( $a ) => array( 'actor' => $a['actor'], 'type' => $a['type'], 'handle' => $a['handle'], 'status' => $a['status'], 'exposedTo' => array_keys( $a['exposedTo'] ) ), array_filter( $accounts, static fn( $a ) => str_starts_with( $a['note'] ?? '', 'no author' ) ) ) ),
	'usersWithSeveralAuthored' => array_filter( $allotments, static fn( $a ) => count( $a['authored'] ) > 1 ),
	'additionalAccounts' => $additional,
	'lossesIfGrandfathered' => array(),
	'lossesIfAdditionalClosed' => array_values( array_filter( $additional, static fn( $a ) => $a['canUploadToday'] ) ),
	'usersWithoutActor' => $without_actor,
), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . PHP_EOL;
