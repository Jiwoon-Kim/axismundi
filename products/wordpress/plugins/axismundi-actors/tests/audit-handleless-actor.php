<?php
/** Run with wp eval-file in local wp-env as UID 33:33. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once WP_PLUGIN_DIR . '/axismundi-actors/includes/admin.php';

$failed = 0;
$check = static function ( bool $ok, string $label ) use ( &$failed ): void {
	$failed += $ok ? 0 : 1;
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
};
$original = get_current_user_id();
$users = array();
try {
	for ( $i = 0; $i < 2; ++$i ) {
		$id = wp_insert_user( array(
			'user_login' => 'handleless_' . strtolower( wp_generate_password( 12, false ) ),
			'user_pass'  => wp_generate_password(),
			'role'       => 'subscriber',
		) );
		if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
		$users[] = $id;
	}
	[ $user, $peer ] = $users;
	$actor = axismundi_actors_get_for_user( $user );
	$target = axismundi_actors_get_for_user( $peer );
	$check( $actor && $target && 'Person' === $actor->get_type() && 'public' === $actor->get_status()
		&& '' === $actor->get_preferred_username() && '' === $target->get_preferred_username(), 'signup provisions public Persons without handles' );
	if ( ! $actor || ! $target ) { throw new RuntimeException( 'Missing signup Actor.' ); }
	wp_set_current_user( $user );
	$doc = axismundi_op_actor_transform( $actor );
	$check( ! empty( $doc['publicKey']['publicKeyPem'] ) && ! empty( $doc['inbox'] ) && ! empty( $doc['outbox'] )
		&& $actor->get_uri() === $doc['id'] && ! array_key_exists( 'preferredUsername', $doc ) && ! array_key_exists( 'url', $doc ),
		'JSON-LD exposes identity, endpoints and public key without a handle' );
	$replayed = false;
	$payload = array( 'type' => 'Follow', 'object' => $target->get_uri() );
	$follow = axismundi_act_submit_outbox( $user, $actor, $payload, '', $replayed );
	$relation = axismundi_act_get_relation( 'follow', $actor->get_uri(), $target->get_uri() );
	$check( $follow instanceof Axismundi_Activity && 'accepted' === ( $relation['state'] ?? null ), 'C2S Follow by URI reaches a handleless Person' );
	$again = axismundi_act_submit_outbox( $user, $actor, $payload, '', $replayed );
	$check( $replayed && $follow instanceof Axismundi_Activity && $again instanceof Axismundi_Activity
		&& $follow->get_uri() === $again->get_uri(), 'repeated Follow returns the same Activity' );
	$block = axismundi_act_submit_outbox( $user, $actor, array( 'type' => 'Block', 'object' => $target->get_uri() ), '', $replayed );
	$check( $block instanceof Axismundi_Activity && 'active' === ( axismundi_act_get_relation( 'block', $actor->get_uri(), $target->get_uri() )['state'] ?? null ),
		'C2S Block by URI reaches a handleless Person' );
	ob_start();
	try { axismundi_actors_render_management( $actor, $user ); }
	finally { $html = ob_get_clean(); }
	$check( str_contains( $html, 'Save handle' ) && ! str_contains( $html, 'View public profile' ), 'management renders before handle registration' );
	$check( is_wp_error( axismundi_actors_create_local( array( 'actor_type' => 'Group', 'status' => 'disabled', 'actor_author' => $user ) ) ),
		'disabled status is rejected at creation' );
} finally {
	wp_set_current_user( $original );
	foreach ( $users as $id ) { wp_delete_user( $id ); }
}
if ( $failed ) { exit( 1 ); }
