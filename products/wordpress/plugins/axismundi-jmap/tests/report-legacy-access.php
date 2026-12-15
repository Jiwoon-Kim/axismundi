<?php
/** Read-only wp-env report of legacy workspace candidates absent after JMAP cutover. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! in_array( wp_get_environment_type(), array( 'local', 'development', 'staging' ), true ) ) { exit( 1 ); }
if ( ! \Axismundi\Jmap\access_ready() ) { throw new RuntimeException( 'JMAP access schema is not ready.' ); }
$losses = array();
foreach ( get_users( array( 'fields' => 'ID' ) ) as $user_id ) {
	$user_id = (int) $user_id;
	foreach ( axismundi_actors_workspace_options( $user_id ) as $actor ) {
		$account = \Axismundi\Jmap\account_id_for_actor( (int) $actor->get_identity_id() );
		if ( ! \Axismundi\Jmap\account_actor( $account ) || \Axismundi\Jmap\account_access( $actor, $user_id ) ) { continue; }
		$losses[] = array( 'user' => $user_id, 'account' => $account );
	}
}
echo wp_json_encode( $losses, JSON_THROW_ON_ERROR ) . PHP_EOL;
