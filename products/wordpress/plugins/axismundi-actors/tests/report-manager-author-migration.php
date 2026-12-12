<?php
/** Dev-only, read-only preview of retiring Actor managers. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }
if ( AXISMUNDI_ACTORS_DB_VERSION !== (string) get_option( 'ax_actors_db_version' ) ) {
	throw new RuntimeException( 'Upgrade the Actors schema before previewing manager retirement.' );
}

global $wpdb;
$rows = $wpdb->get_results( $wpdb->prepare(
	"SELECT a.identity_id, a.uuid, a.actor_type, a.actor_author,
		m.principal_kind, m.principal_id, m.role, m.created_at, u.ID AS wp_user_exists
	FROM %i a JOIN %i i ON i.id=a.identity_id JOIN %i m ON m.identity_id=a.identity_id
	LEFT JOIN %i u ON m.principal_kind='wp_user' AND u.ID=m.principal_id
	WHERE i.origin='local'
	ORDER BY a.identity_id, m.created_at, m.principal_id",
	axismundi_actors_actors_table(), axismundi_actors_identities_table(),
	axismundi_actors_managers_table(), $wpdb->users
), ARRAY_A );
if ( ! is_array( $rows ) || $wpdb->last_error ) { throw new RuntimeException( 'Cannot read the manager inventory.' ); }

$report = array_fill_keys( array( 'proposed_authors', 'multiple_owners', 'no_wp_owner', 'current_c2s_losses', 'other_retired_grants' ), array() );
$groups = array();
foreach ( $rows as $row ) { $groups[ (int) $row['identity_id'] ][] = $row; }
$system = (int) get_option( 'ax_actors_system_actor_id' );
foreach ( $groups as $id => $grants ) {
	$first = $grants[0];
	$identity = array( 'actor' => $id, 'uuid' => $first['uuid'], 'type' => $first['actor_type'] );
	$owners = array_values( array_filter( $grants, static fn( array $grant ): bool => 'owner' === $grant['role'] && ! empty( $grant['wp_user_exists'] ) ) );
	$wp_owners = array_map( 'intval', array_column( $owners, 'principal_id' ) );
	$author = (int) $first['actor_author'];
	$chosen = $author ?: ( $id !== $system ? ( $wp_owners[0] ?? 0 ) : 0 );
	if ( ! $author && $chosen ) { $report['proposed_authors'][] = $identity + array( 'user' => $chosen, 'owner_count' => count( $wp_owners ) ); }
	if ( ! $author && $id !== $system && ! $wp_owners ) { $report['no_wp_owner'][] = $identity; }
	if ( count( $wp_owners ) > 1 ) { $report['multiple_owners'][] = $identity + array( 'users' => $wp_owners, 'author_after' => $chosen ?: null ); }
	$actor = axismundi_actors_get_by_identity( $id );
	foreach ( $grants as $grant ) {
		$principal = (int) $grant['principal_id'];
		if ( 'wp_user' === $grant['principal_kind'] && $principal === $chosen && $id !== $system && ! empty( $grant['wp_user_exists'] ) ) { continue; }
		$entry = $identity + array( 'kind' => $grant['principal_kind'], 'principal' => $principal, 'role' => $grant['role'] );
		$loses_c2s = ! empty( $grant['wp_user_exists'] ) && $actor && axismundi_actors_can_act_as( $actor, $principal );
		$report[ $loses_c2s ? 'current_c2s_losses' : 'other_retired_grants' ][] = $entry;
	}
}
echo wp_json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . PHP_EOL;
