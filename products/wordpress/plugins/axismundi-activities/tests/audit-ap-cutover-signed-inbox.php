<?php
/** wp eval-file: exercise the real upstream verifier without a remote network. */
defined( 'WP_CLI' ) && WP_CLI || exit( 1 );
if ( 'ax_ap_rehearsal' !== DB_NAME || 'local' !== wp_get_environment_type()
	|| ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL || ! get_option( 'ax_ap_cutover_migrated' ) ) {
	throw new RuntimeException( 'Requires the converted isolated rehearsal database.' );
}
$recipient = axismundi_actors_get_by_handle( 'rehearsalperson' );
$url = axismundi_activitypub_bridge_actor_inbox_url( $recipient );
parse_str( wp_parse_url( $url, PHP_URL_QUERY ) ?? '', $query );
$route = $query['rest_route'] ?? substr( wp_parse_url( $url, PHP_URL_PATH ), strlen( '/' . rest_get_url_prefix() ) );
if ( ! str_starts_with( $route, '/' . AXISMUNDI_AP_ID_NAMESPACE . '/collections/' ) ) {
	throw new RuntimeException( 'Expected a collection UUID inbox.' );
}
$remote = 'https://example.com/ap-cutover/probe/' . wp_generate_uuid4();
$id = $remote . '/follow';
$body = wp_json_encode( array( 'id' => $id, 'type' => 'Follow', 'actor' => $remote, 'object' => $recipient->get_uri() ) );
$rsa = openssl_pkey_new( array( 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA ) );
openssl_pkey_export( $rsa, $private );
$public = openssl_pkey_get_details( $rsa )['key'];
$kid = $remote . '#rehearsal-key';
$document = array( 'id' => $remote, 'type' => 'Person', 'inbox' => $remote . '/inbox', 'outbox' => $remote . '/outbox',
	'publicKey' => array( 'id' => $kid, 'owner' => $remote, 'publicKeyPem' => $public ) );
$sender = axismundi_actors_upsert_remote( array( 'uri' => $remote, 'actor_type' => 'Person',
	'payload' => $document, 'endpoints' => array( 'inbox' => $document['inbox'], 'outbox' => $document['outbox'] ) ) );
if ( is_wp_error( $sender ) ) { throw new RuntimeException( $sender->get_error_code() ); }
$lookup = static fn ( $value, $uri ) => $uri === $kid ? $document : $value;
add_filter( 'activitypub_pre_http_get_remote_object', $lookup, 10, 2 );
try {
	$request = new WP_REST_Request( 'POST', $route );
	$request->set_header( 'Content-Type', 'application/activity+json' );
	$request->set_header( 'Host', Activitypub\get_authority( home_url() ) );
	$request->set_body( $body );
	$unsigned = rest_do_request( clone $request )->get_status();
	$signed = ( new Activitypub\Signature\Http_Signature_Draft() )->sign( array(
		'method' => 'POST', 'body' => $body, 'key_id' => $kid, 'private_key' => $private,
		'headers' => array( 'Date' => gmdate( 'D, d M Y H:i:s' ) . ' GMT' ),
	), $url );
	foreach ( $signed['headers'] as $header => $value ) { $request->set_header( $header, $value ); }
	$result = rest_do_request( $request );
	$activity = axismundi_act_get( $id );
	printf( "unsigned=%d signed=%d recorded=%s\n", $unsigned, $result->get_status(), $activity ? 'yes' : 'no' );
	if ( 401 !== $unsigned || 202 !== $result->get_status() || ! $activity ) {
		throw new RuntimeException( (string) ( $result->get_data()['message'] ?? 'Inbox check failed.' ) );
	}
} finally {
	remove_filter( 'activitypub_pre_http_get_remote_object', $lookup, 10 );
}
