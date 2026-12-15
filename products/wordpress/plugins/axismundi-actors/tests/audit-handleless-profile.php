<?php
/** wp eval-file as UID 33:33; set AX_JMAP_HTTP_ORIGIN=http://wordpress for Apache route checks. */
defined( 'ABSPATH' ) || exit( 1 );
if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) { exit( 1 ); }
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once WP_PLUGIN_DIR . '/axismundi-actors/includes/admin.php';
$passed = $failed = 0;
$check = static function ( bool $ok, string $label ) use ( &$passed, &$failed ): void {
	if ( $ok ) { ++$passed; } else { ++$failed; }
	echo ( $ok ? 'PASS ' : 'FAIL ' ) . $label . "\n";
};
$host = axismundi_actors_webfinger_authority();
$origin = getenv( 'AX_JMAP_HTTP_ORIGIN' );
$get_status = static function ( string $url ) use ( $host, $origin ): int {
	$parts = wp_parse_url( $url );
	$result = wp_remote_get( rtrim( $origin, '/' ) . $parts['path'] . ( empty( $parts['query'] ) ? '' : '?' . $parts['query'] ),
		array( 'headers' => array( 'Host' => $host ), 'timeout' => 20, 'redirection' => 0 ) );
	return (int) wp_remote_retrieve_response_code( $result );
};
$suffix = strtolower( wp_generate_password( 10, false ) );
$user = wp_insert_user( array( 'user_login' => 'profile_' . $suffix, 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
if ( ! is_int( $user ) ) { throw new RuntimeException( 'Could not create audit user.' ); }
$original = get_current_user_id();
$ids = array();
try {
	wp_set_current_user( $user );
	foreach ( array( 'Person', 'Group' ) as $type ) {
		$name = 'Handleless audit ' . $type;
		$actor = axismundi_actors_create_local( array( 'actor_type' => $type, 'actor_author' => $user, 'display_name' => $name ) );
		if ( ! $actor instanceof Axismundi_Actor ) { throw new RuntimeException( 'Could not create ' . $type ); }
		$id = $actor->get_identity_id();
		$ids[] = $id;
		$slug = strtolower( $type ) . '_' . $suffix;
		$path = ( 'Group' === $type ? '/group/@' : '/@' ) . $slug;
		$resource = 'acct:' . $slug . '@' . $host;
		$wf = add_query_arg( 'resource', rawurlencode( $resource ), home_url( '/.well-known/webfinger' ) );
		$before = axismundi_op_actor_transform( $actor );
		$check( '' === $actor->get_profile_url() && null === axismundi_actors_resolve_request_actor( '', $slug, $type )
			&& is_wp_error( axismundi_actors_webfinger_descriptor( $resource ) ), "$type starts with no HTML or WebFinger address" );
		$check( $actor->get_uri() === $before['id'] && ! empty( $before['inbox'] ) && ! empty( $before['outbox'] )
			&& ! array_key_exists( 'url', $before ) && ! array_key_exists( 'preferredUsername', $before ), "$type JSON-LD omits slug fields but keeps ID, inbox and outbox" );
		ob_start();
		try { axismundi_actors_render_management( $actor, $user ); }
		finally { $html = ob_get_clean(); }
		$check( ! str_contains( $html, 'View public profile' ), "$type admin omits the profile link without an address" );
		$subject = axismundi_actors_block_subject_from_actor( $actor );
		$check( null === $subject['url'] && '' === $subject['handle'], "$type profile blocks have no destination or phantom handle" );
		$account = \Axismundi\Jmap\account_id_for_actor( (int) $id );
		$check( $name === ( \Axismundi\Jmap\server()->accounts()->accounts->{$account}->name ?? null ), "$type JMAP Account uses its display name" );
		if ( $origin ) {
			$check( 404 === $get_status( home_url( $path ) ) && 404 === $get_status( $wf ), "$type unpublished slug returns HTTP 404" );
		}
		$saved = axismundi_actors_register_handle( $id, $slug );
		$actor = axismundi_actors_get_by_identity( $id );
		$after = axismundi_op_actor_transform( $actor );
		$check( true === $saved && home_url( $path ) === $actor->get_profile_url()
			&& $slug === ( $after['preferredUsername'] ?? null ) && $actor->get_profile_url() === ( $after['url'] ?? null )
			&& $before['id'] === $after['id'] && $before['inbox'] === $after['inbox'] && $before['outbox'] === $after['outbox']
			&& is_array( axismundi_actors_webfinger_descriptor( $resource ) ), "$type registration adds discoverability without changing endpoints" );
		if ( $origin ) {
			$check( 200 === $get_status( home_url( $path ) ) && 200 === $get_status( $wf ), "$type registered slug returns HTTP 200" );
		}
		$addresses = axismundi_actors_get_addresses( $id );
		$check( is_wp_error( axismundi_actors_register_handle( $id, '' ) ) && $slug === axismundi_actors_get_by_identity( $id )->get_preferred_username()
			&& $addresses === axismundi_actors_get_addresses( $id ), "$type rejects blank save without releasing the address" );
	}
} finally {
	foreach ( $ids as $id ) { axismundi_actors_set_status( $id, 'tombstone' ); }
	wp_set_current_user( $original );
	wp_delete_user( $user );
}
echo "PASS: $passed; FAIL: $failed\n";
if ( $failed ) { exit( 1 ); }
