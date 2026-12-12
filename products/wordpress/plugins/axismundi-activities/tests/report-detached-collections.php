<?php
/** Local-only dry run: wp eval-file this file. No collection is removed. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) || ! Axismundi_Act_Collections::ready() ) { exit( 1 ); }

global $wpdb;
$rows = $wpdb->get_results( $wpdb->prepare(
	'SELECT actor_identity_id, fixed_slot, collection_uuid FROM %i WHERE actor_identity_id>0 AND fixed_slot IS NOT NULL ORDER BY id',
	Axismundi_Act_Collections::table()
), ARRAY_A );
if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) { throw new RuntimeException( 'Cannot read the collection registry.' ); }
$entries = array();
foreach ( $rows as $row ) {
	$id = (int) $row['actor_identity_id'];
	$actor = axismundi_actors_get_by_identity( $id );
	$role = $row['fixed_slot'];
	if ( ! $actor || ! $actor->is_local() || Axismundi_Act_Collections::actor_role_attached( $actor, $role ) ) { continue; }
	$tables = match ( $role ) {
		'moderators' => array(
			'members' => array( axismundi_actors_moderators_table(), 'group_id' ),
			'state' => array( axismundi_actors_moderators_state_table(), 'group_id' ),
			'log' => array( axismundi_actors_moderators_log_table(), 'group_id' ),
		),
		'featured' => array(
			'members' => array( axismundi_actors_featured_table(), 'actor_id' ),
			'state' => array( axismundi_actors_featured_state_table(), 'actor_id' ),
		),
		default => array(),
	};
	$evidence = array();
	foreach ( $tables as $label => [ $table, $column ] ) {
		$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE %i=%d', $table, $column, $id ) );
		if ( null === $count || '' !== $wpdb->last_error ) { throw new RuntimeException( 'Cannot read membership evidence.' ); }
		$evidence[ $label ] = (int) $count;
	}
	$entries[] = array( 'actor' => $actor->get_uuid(), 'type' => $actor->get_type(), 'role' => $role,
		'uuid' => $row['collection_uuid'], 'evidence' => $evidence, 'review_required' => true );
}
echo wp_json_encode( $entries, JSON_PRETTY_PRINT ) . "\n";
