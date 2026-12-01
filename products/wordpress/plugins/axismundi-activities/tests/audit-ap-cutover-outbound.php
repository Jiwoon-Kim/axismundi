<?php
/** Run only on the converted rehearsal DB; the HTTP transport is intercepted. */
defined( 'WP_CLI' ) && WP_CLI || exit( 1 );
if ( 'ax_ap_rehearsal' !== DB_NAME || 'local' !== wp_get_environment_type()
	|| ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL || ! get_option( 'ax_ap_cutover_migrated' )
	|| ! defined( 'DISABLE_WP_CRON' ) || ! DISABLE_WP_CRON
	|| '1' !== (string) get_option( 'axismundi_activitypub_bridge_delivery_paused', '0' ) ) {
	throw new RuntimeException( 'Requires the paused, converted rehearsal DB.' );
}
$actor = axismundi_actors_get_by_handle( 'rehearsalperson' );
$target = 'https://example.com/ap-cutover/rehearsal-inbox';
$sender = axismundi_activitypub_bridge_sender( $actor );
$key = axismundi_activitypub_bridge_public_key( $actor );
$payload = array( 'id' => axismundi_act_local_uri( wp_generate_uuid4() ), 'type' => 'Follow',
	'actor' => $actor->get_uri(), 'object' => 'https://example.com/ap-cutover/actor' );
$delivery = axismundi_activitypub_bridge_enqueue_delivery( $payload, $sender, array( $target ), false );
if ( is_wp_error( $delivery ) ) { throw new RuntimeException( $delivery->get_error_code() ); }
$verified = false;
$peer = static function ( $value, array $args, string $url ) use ( $target, $sender, $key, &$verified ) {
	if ( $url !== $target ) { return new WP_Error( 'ax_rehearsal_http', 'Unexpected HTTP request.' ); }
	$headers = array_change_key_case( $args['headers'] );
	preg_match_all( '/([A-Za-z]+)="([^"]*)"/', $headers['signature'] ?? '', $m );
	$signature = array_combine( $m[1], $m[2] );
	$lines = array();
	foreach ( explode( ' ', $signature['headers'] ?? '' ) as $header ) {
		$value = '(request-target)' === $header ? 'post ' . wp_parse_url( $url, PHP_URL_PATH ) : ( $headers[ $header ] ?? null );
		if ( 'host' === $header && null === $value ) { $value = wp_parse_url( $url, PHP_URL_HOST ); }
		if ( ! is_string( $value ) ) { return new WP_Error( 'ax_rehearsal_signature_header', 'Signed header is absent.' ); }
		$lines[] = $header . ': ' . $value;
	}
	$raw = base64_decode( $signature['signature'] ?? '', true );
	$verified = ( $signature['keyId'] ?? '' ) === $sender['key_id'] && is_string( $raw )
		&& 1 === openssl_verify( implode( "\n", $lines ), $raw, $key, OPENSSL_ALGO_SHA256 );
	return array( 'response' => array( 'code' => $verified ? 202 : 401 ), 'body' => '', 'headers' => array() );
};
add_filter( 'pre_http_request', $peer, 99, 3 );
$draft = static fn () => '0';
add_filter( 'pre_option_activitypub_rfc9421_signature', $draft );
$ok = false;
try {
	delete_option( 'axismundi_activitypub_bridge_delivery_paused' );
	axismundi_activitypub_bridge_process_delivery( $delivery );
	$job = axismundi_activitypub_bridge_get_delivery( $delivery );
	$ok = $verified && 'delivered' === ( $job->status ?? '' );
	if ( ! $ok ) { throw new RuntimeException( 'Outgoing rehearsal signature or delivery failed.' ); }
	echo "PASS: resumed worker signed with the new Actor key and mock peer accepted\n";
} finally {
	remove_filter( 'pre_http_request', $peer, 99 );
	remove_filter( 'pre_option_activitypub_rfc9421_signature', $draft );
	if ( ! $ok ) { update_option( 'axismundi_activitypub_bridge_delivery_paused', '1', false ); }
}
