<?php
/** Run via wp eval-file. No persistent options, cron events, or HTTP calls. */
defined( 'WP_CLI' ) && WP_CLI || exit( 1 );

$events = array();
$capture = static function ( $pre, $event ) use ( &$events ) {
	$events[] = $event;
	return true;
};
add_filter( 'pre_option_axismundi_activitypub_bridge_delivery_paused', '__return_true' );
add_filter( 'pre_schedule_event', $capture, 10, 2 );
try {
	axismundi_activitypub_bridge_process_delivery( 123, 4 );
	$retry = axismundi_activitypub_bridge_retry_failed_delivery( 123 );
	if ( 1 !== count( $events ) || AXISMUNDI_ACTIVITYPUB_BRIDGE_DELIVERY_HOOK !== $events[0]->hook
		|| array( 123, 4 ) !== $events[0]->args || ! is_wp_error( $retry )
		|| 'ax_bridge_delivery_paused' !== $retry->get_error_code() ) {
		throw new RuntimeException( 'Paused delivery must defer the same attempt and block manual retries.' );
	}
	echo "PASS: paused worker defers the same attempt and blocks manual retry\n";
} finally {
	remove_filter( 'pre_schedule_event', $capture, 10 );
	remove_filter( 'pre_option_axismundi_activitypub_bridge_delivery_paused', '__return_true' );
}
