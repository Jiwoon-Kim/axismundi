<?php
/**
 * Dev-only: the web Like API and the C2S outbox are one write path for a plain Like.
 *
 * Each surface must answer with the other's effective Like or Undo instead of recording a second one,
 * and the web path must wait on the same per-Actor lock the outbox holds while it checks and inserts.
 *
 *   wp eval-file wp-content/plugins/axismundi-activities/tests/audit-like-surfaces.php
 */
defined( 'ABSPATH' ) || exit( 1 );
global $wpdb;
$checks = 0;
$assert = static function ( bool $ok, string $label ) use ( &$checks ) : void {
	if ( ! $ok ) { throw new RuntimeException( $label ); }
	++$checks;
};
$actor = null;
$user = 0;
foreach ( $wpdb->get_results( 'SELECT m.identity_id,m.principal_id FROM ' . axismundi_actors_managers_table() . " m INNER JOIN {$wpdb->users} u ON u.ID=m.principal_id WHERE m.principal_kind='wp_user'", ARRAY_A ) as $row ) {
	$candidate = axismundi_actors_get_by_identity( (int) $row['identity_id'] );
	if ( $candidate instanceof Axismundi_Actor && true === axismundi_act_outbox_authorize( (int) $row['principal_id'], $candidate ) ) {
		$actor = $candidate;
		$user = (int) $row['principal_id'];
		break;
	}
}
if ( ! $actor instanceof Axismundi_Actor ) { throw new RuntimeException( 'A local Actor with a live operator is required.' ); }
$uris = array();
$keep = static function ( $value ) use ( &$uris ) {
	if ( ! $value instanceof Axismundi_Activity ) {
		throw new RuntimeException( 'Fixture step failed: ' . ( is_wp_error( $value ) ? $value->get_error_code() : gettype( $value ) ) );
	}
	$uris[] = $value->get_uri();
	return $value;
};
$active_likes = static function ( string $object ) use ( $wpdb, $actor ) : int {
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE activity_type='Like' AND reaction_key IS NULL AND effective_status='active' AND actor_uri=%s AND object_uri=%s", axismundi_act_activities_table(), $actor->get_uri(), $object ) );
};
$undos_of = static function ( string $like ) use ( $wpdb ) : int {
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE activity_type='Undo' AND object_uri=%s", axismundi_act_activities_table(), $like ) );
};
$other = null;
try {
	$run = wp_generate_uuid4();
	$base = 'https://example.test/like-surfaces/' . $run;
	$c2s = static function ( array $payload, string $key = '' ) use ( $user, $actor, $run ) {
		$replayed = false;
		$result = axismundi_act_submit_outbox( $user, $actor, $payload + array( 'actor' => $actor->get_uri() ), '' === $key ? '' : $key . ':' . $run, $replayed );
		return array( $result, $replayed );
	};

	// Web first, then a C2S client: the client gets the web Like as 200 + Location.
	$object = $base . '/web-first';
	$web = $keep( axismundi_act_like_object( $actor, $object ) );
	list( $from_c2s, $replayed ) = $c2s( array( 'type' => 'Like', 'object' => $object ), 'device-b' );
	$assert( $from_c2s instanceof Axismundi_Activity && $from_c2s->get_uri() === $web->get_uri() && $replayed && 1 === $active_likes( $object ),
		'C2S Like after a web Like answers with the web Like' );
	// The web undoes it; a late C2S Undo of the same Like converges on the web Undo.
	$web_undo = $keep( axismundi_act_unlike_object( $actor, $object ) );
	list( $late, $replayed ) = $c2s( array( 'type' => 'Undo', 'object' => $web->get_uri() ), 'device-b-undo' );
	$assert( $late instanceof Axismundi_Activity && $late->get_uri() === $web_undo->get_uri() && $replayed && 1 === $undos_of( $web->get_uri() ),
		'C2S Undo after a web Undo answers with the web Undo' );
	// Device B lost the answer to its Like, which reused the web Like; the Like has since been undone. Retrying
	// under the same key returns the Like it was answered with, never a new Like.
	list( $retry, $replayed ) = $c2s( array( 'type' => 'Like', 'object' => $object ), 'device-b' );
	$assert( $retry instanceof Axismundi_Activity && $retry->get_uri() === $web->get_uri() && $replayed && 0 === $active_likes( $object ),
		'A key answered with an existing Like replays that Like after it is undone elsewhere' );
	list( $reused, ) = $c2s( array( 'type' => 'Like', 'object' => $object . '/other' ), 'device-b' );
	$assert( is_wp_error( $reused ) && 409 === ( $reused->get_error_data()['status'] ?? null ),
		'A key answered with an existing Like stays bound to that input' );

	// C2S first, then the web button: the web gets the C2S Like, then converges on the C2S Undo.
	$object = $base . '/c2s-first';
	list( $like, ) = $c2s( array( 'type' => 'Like', 'object' => $object ), 'device-a' );
	$keep( $like );
	$web = axismundi_act_like_object( $actor, $object );
	$assert( $web instanceof Axismundi_Activity && $web->get_uri() === $like->get_uri() && 1 === $active_likes( $object ),
		'Web Like after a C2S Like answers with the C2S Like' );
	list( $undo, ) = $c2s( array( 'type' => 'Undo', 'object' => $like->get_uri() ), 'device-a-undo' );
	$keep( $undo );
	$web_undo = axismundi_act_unlike_object( $actor, $object );
	$assert( $web_undo instanceof Axismundi_Activity && $web_undo->get_uri() === $undo->get_uri() && 1 === $undos_of( $like->get_uri() ),
		'Web Undo after a C2S Undo answers with the C2S Undo' );

	// Lock participation: while another connection holds the Actor's outbox lock, the web path waits and gives up
	// instead of checking and inserting beside it. GET_LOCK waits 10 seconds before the web call returns.
	$key = 'ax-submission-' . substr( hash( 'sha256', wp_json_encode( array( DB_NAME, $wpdb->prefix, 'axismundi-activities', 'outbox', (string) $actor->get_identity_id() ) ) ), 0, 48 );
	$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$assert( '1' === (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $key ) ), 'A second connection takes the Actor outbox lock' );
	$object = $base . '/locked';
	$blocked = axismundi_act_like_object( $actor, $object );
	$assert( is_wp_error( $blocked ) && 0 === $active_likes( $object ), 'The web Like waits on the outbox lock and records nothing while another surface holds it' );
	$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
	$keep( axismundi_act_like_object( $actor, $object ) );
	$assert( 1 === $active_likes( $object ), 'After the lock is released the web Like records once' );
	echo "PASS: {$checks} checks; web Like API and C2S outbox share one ledger judgment and one lock\n";
} finally {
	if ( $other instanceof wpdb ) { $other->close(); }
	foreach ( $uris as $uri ) {
		$activity = axismundi_act_get( $uri );
		if ( $activity instanceof Axismundi_Activity ) { $wpdb->delete( axismundi_act_inbox_table(), array( 'activity_id' => $activity->get_id() ) ); }
		$wpdb->delete( axismundi_act_activities_table(), array( 'activity_uri' => $uri ) );
		$wpdb->delete( axismundi_act_c2s_receipts_table(), array( 'activity_uri' => $uri ) );
	}
}
