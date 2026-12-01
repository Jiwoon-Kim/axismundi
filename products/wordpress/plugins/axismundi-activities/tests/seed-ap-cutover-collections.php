<?php
/** Standalone wp eval-file rehearsal. Does not enable new resource IDs. */
defined( 'WP_CLI' ) && WP_CLI || exit( 1 );
if ( 'ax_ap_rehearsal' !== DB_NAME || 'local' !== wp_get_environment_type()
	|| get_option( 'ax_ap_cutover_migrated' ) ) {
	throw new RuntimeException( 'Collection seeding requires the isolated pre-cutover rehearsal database.' );
}
global $wpdb;
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
dbDelta( Axismundi_Act_Collections::registry_schema() );
$actors = $wpdb->get_col( $wpdb->prepare(
	"SELECT identity_id FROM %i WHERE origin='local' AND status NOT IN ('disabled','tombstone')",
	axismundi_actors_actors_table()
) );
foreach ( $actors as $id ) {
	$actor = axismundi_actors_get_by_identity( (int) $id );
	if ( ! $actor || ! Axismundi_Act_Collections::seed_fixed( $actor ) ) {
		throw new RuntimeException( 'Could not seed the fixed collections.' );
	}
}
$rows = $wpdb->get_results( $wpdb->prepare(
	'SELECT collection_uuid, actor_identity_id, fixed_slot FROM %i ORDER BY actor_identity_id, fixed_slot',
	$wpdb->prefix . 'ax_ap_collections'
), ARRAY_A );
echo wp_json_encode( $rows ) . PHP_EOL;
