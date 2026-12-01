<?php
/** Run with wp eval-file against the isolated ax_ap_rehearsal database. */
defined( 'WP_CLI' ) && WP_CLI || exit( 1 );
if ( 'ax_ap_rehearsal' !== DB_NAME || 'local' !== wp_get_environment_type()
	|| ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL
	|| ! defined( 'DISABLE_WP_CRON' ) || ! DISABLE_WP_CRON
	|| defined( 'AXISMUNDI_ACTORS_KEY_ENCRYPTION_KEY' ) ) {
	throw new RuntimeException( 'Use the isolated rehearsal database with networking and cron disabled and the legacy salt key.' );
}

global $wpdb;
$require = static function ( $value, string $label ) {
	if ( is_wp_error( $value ) ) {
		throw new RuntimeException( $label . ': ' . $value->get_error_code() . ': ' . $value->get_error_message() );
	}
	if ( false === $value || null === $value ) { throw new RuntimeException( $label ); }
	return $value;
};
$user = get_user_by( 'login', 'ax-rehearsal-admin' );
if ( ! $user ) { throw new RuntimeException( 'Missing rehearsal owner.' ); }
wp_set_current_user( $user->ID );
$system = $require( axismundi_actors_ensure_system_actor(), 'Provision system Actor' );
$person = axismundi_actors_get_by_handle( 'rehearsalperson' ) ?: $require( axismundi_actors_create_local( array(
	'actor_type' => 'Person', 'preferred_username' => 'rehearsalperson', 'personal_owner_user_id' => $user->ID,
	'local_user_id' => $user->ID,
) ), 'Create Person' );
$group = axismundi_actors_get_by_handle( 'rehearsalgroup' ) ?: $require( axismundi_actors_create_managed_actor( array(
	'owner_user_id' => $user->ID, 'preferred_username' => 'rehearsalgroup',
) ), 'Create managed Group' );
$site_id = (int) $wpdb->get_var( $wpdb->prepare(
	"SELECT identity_id FROM %i WHERE origin='local' AND local_handle_key=%s",
	axismundi_actors_actors_table(), 'rehearsalretired'
) );
$site = ( $site_id ? axismundi_actors_get_by_identity( $site_id ) : null ) ?: $require( axismundi_actors_create_local( array(
	'actor_type' => 'Application', 'preferred_username' => 'rehearsalretired', 'status' => 'disabled',
) ), 'Create retired site Actor' );

// Normal creation issues its own key. Only the isolated fixture rewinds the binding.
foreach ( array( array( $person, 'upstream_user', $user->ID ), array( $group, 'upstream_application', null ), array( $site, 'upstream_application', null ) ) as [ $actor, $kind, $uid ] ) {
	$id = $actor->get_identity_id();
	$binding = array( 'transport_kind' => $kind, 'transport_user_id' => $uid, 'local_signing_key_id' => null );
	if ( $id === $site->get_identity_id() ) { $binding['status'] = 'tombstone'; }
	$require( $wpdb->update( axismundi_actors_actors_table(), $binding, array( 'identity_id' => $id ) ), 'Restore legacy transport binding' );
	$require( $wpdb->delete( axismundi_actors_signing_keys_table(), array( 'identity_id' => $id ) ), 'Remove generated fixture-only key' );
}
foreach ( array( $system, $person, $group, $site ) as $actor ) {
	$require( \Axismundi\Jmap\provision_account( $actor ), 'Provision JMAP account' );
}
$calendar = $require( axismundi_cal_ensure_primary_calendar( $person->get_uri() ), 'Create primary calendar' );
$calendar_id = is_array( $calendar ) ? (int) $calendar['id'] : (int) $calendar;
$require( axismundi_cal_acl_grant( $calendar_id, $group->get_uri(), 'reader' ), 'Share calendar with Group' );

$public = 'https://www.w3.org/ns/activitystreams#Public';
$note = $require( axismundi_act_submit_local_object( $user->ID, $person, array(
	'type' => 'Note', 'content' => 'AP cutover rehearsal Note', 'to' => array( $public ),
), 'ap-cutover-seed-note' ), 'Create Note' );
$post = get_page_by_path( 'ap-cutover-rehearsal-post', OBJECT, 'post' );
if ( ! $post ) {
	$require( wp_insert_post( array(
		'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'ap-cutover-rehearsal-post',
		'post_title' => 'AP cutover rehearsal Post', 'post_content' => 'This belongs only to the isolated rehearsal.',
		'post_author' => $user->ID,
	), true ), 'Create core post fixture' );
}
$require( axismundi_act_import_follow_snapshot( $person->get_uri(), $group->get_uri(), 'accepted', 'ap-cutover-seed:local-follow' ), 'Seed local Follow' );

$remote_uri = 'https://example.com/ap-cutover/actor';
$remote_inbox = $remote_uri . '/inbox';
$remote_doc = array( 'id' => $remote_uri, 'type' => 'Person', 'preferredUsername' => 'apcutoverremote',
	'inbox' => $remote_inbox, 'outbox' => $remote_uri . '/outbox' );
$require( axismundi_actors_upsert_remote( array(
	'uri' => $remote_uri, 'actor_type' => 'Person', 'preferred_username' => 'apcutoverremote',
	'payload' => $remote_doc, 'endpoints' => array( 'inbox' => $remote_inbox, 'outbox' => $remote_doc['outbox'] ),
) ), 'Seed remote Actor' );
$inbound_id = 'https://example.com/ap-cutover/follow';
$require( axismundi_act_record_source_activity( array(
	'id' => $inbound_id, 'type' => 'Follow', 'actor' => $remote_uri, 'object' => $person->get_uri(),
	'to' => array( $person->get_uri() ),
), 'inbound', '', array( $person->get_identity_id() ), null, 'actor' ), 'Seed inbound Follow' );
$require( axismundi_act_import_follow_snapshot( $remote_uri, $person->get_uri(), 'accepted', 'ap-cutover-seed:remote-follower' ), 'Seed remote follower' );
$require( axismundi_act_import_follow_snapshot( $person->get_uri(), $remote_uri, 'accepted', 'ap-cutover-seed:following-remote' ), 'Seed following remote Actor' );
$outbound_follow = $require( axismundi_act_record_source_activity( array(
	'type' => 'Follow', 'actor' => $person->get_uri(), 'object' => $remote_uri,
), 'outbound', 'ap-cutover-seed:outbound-follow' ), 'Seed outbound Follow' );
$note_uri = $note->get_object_uri();
$like = $require( axismundi_act_submit_outbox( $user->ID, $person, array(
	'type' => 'Like', 'actor' => $person->get_uri(), 'object' => $note_uri,
), 'ap-cutover-seed-like' ), 'Create Like' );
$require( axismundi_act_submit_outbox( $user->ID, $person, array(
	'type' => 'Undo', 'actor' => $person->get_uri(), 'object' => $like->get_uri(),
), 'ap-cutover-seed-undo' ), 'Undo Like' );
$require( axismundi_act_record_source_activity( array(
	'type' => 'Announce', 'actor' => $group->get_uri(), 'object' => $note_uri, 'to' => array( $public ),
), 'outbound', 'ap-cutover-seed:announce' ), 'Seed Announce' );
axismundi_ntf_register_kind( 'axismundi-activities/rehearsal', array( 'category' => 'social', 'urgency' => 'quiet' ) );
$require( axismundi_ntf_record_event( array(
	'kind' => 'axismundi-activities/rehearsal', 'recipient_actor_uri' => $group->get_uri(),
	'actor_uri' => $person->get_uri(),
), $outbound_follow ), 'Create rehearsal notification' );

$legacy = get_page_by_path( 'ap-cutover-legacy-follow', OBJECT, 'ap_actor' );
$legacy_id = $legacy ? $legacy->ID : $require( wp_insert_post( array(
	'post_type' => 'ap_actor', 'post_status' => 'publish', 'post_name' => 'ap-cutover-legacy-follow',
	'post_title' => 'AP cutover legacy remote Actor', 'guid' => $remote_uri,
	'post_content' => wp_slash( wp_json_encode( $remote_doc ) ),
), true ), 'Seed official Actor cache' );
update_post_meta( $legacy_id, '_activitypub_followed_by', $user->ID );
update_post_meta( $legacy_id, '_activitypub_following', $user->ID );
$delivery = $require( axismundi_activitypub_bridge_enqueue_delivery(
	$note->get_payload(), axismundi_activitypub_bridge_sender( $person ), array( $remote_inbox ), false
), 'Seed queued old-ID delivery' );
$failed_delivery = $require( axismundi_activitypub_bridge_enqueue_delivery(
	$outbound_follow->get_payload(), axismundi_activitypub_bridge_sender( $person ), array( $remote_inbox ), false
), 'Seed failed old-ID delivery' );
$require( $wpdb->update( axismundi_activitypub_bridge_delivery_table(), array(
	'status' => 'failed', 'last_error' => 'Rehearsal fixture: prior remote delivery failed.',
), array( 'id' => $failed_delivery, 'status' => 'queued' ) ), 'Set failed fixture outcome' );

$snapshot = axismundi_actors_signing_key_snapshot( $system );
$challenge = 'axismundi-ap-cutover-rehearsal';
if ( ! $snapshot || ! openssl_sign( $challenge, $signature, $snapshot['private_key'], OPENSSL_ALGO_SHA256 )
	|| 1 !== openssl_verify( $challenge, $signature, $snapshot['public_key_pem'], OPENSSL_ALGO_SHA256 ) ) {
	throw new RuntimeException( 'System key did not decrypt and verify with the existing salts.' );
}
$rows = $wpdb->get_results( $wpdb->prepare(
	"SELECT actor_type,status,transport_kind,COUNT(*) AS n FROM %i WHERE origin='local' GROUP BY actor_type,status,transport_kind",
	axismundi_actors_actors_table()
), ARRAY_A );
echo wp_json_encode( array( 'database' => DB_NAME, 'actors' => $rows, 'calendar_id' => $calendar_id,
	'note_activity' => $note->get_uri(), 'legacy_post' => $legacy_id, 'delivery_id' => $delivery, 'failed_delivery_id' => $failed_delivery,
), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL;
