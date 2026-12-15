<?php
/** Read-only before/after evidence for the entitlement migration. Run explicitly, not as an audit suite entry. */
defined( 'ABSPATH' ) || exit( 1 );
if ( 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Capture Session fingerprints only on a local migration fixture.' );
}

use function Axismundi\Jmap\Http\session_transport;
use function Axismundi\Jmap\server;

$raw_users = getenv( 'AX_JMAP_COMPAT_USER_IDS' );
if ( ! is_string( $raw_users ) || ! preg_match( '/\A[1-9][0-9]*(?:,[1-9][0-9]*){0,15}\z/D', $raw_users ) ) {
	throw new RuntimeException( 'Set AX_JMAP_COMPAT_USER_IDS to a comma-separated list of 1 to 16 fixture user IDs.' );
}
$subjects = array_unique( explode( ',', $raw_users ) );
$previous = get_current_user_id();
$fingerprints = array();
try {
	foreach ( $subjects as $subject ) {
		$id = (int) $subject;
		if ( (string) $id !== $subject || ! get_userdata( $id ) || ! user_can( $id, 'read' ) ) {
			throw new RuntimeException( 'Session fingerprint subject is not a readable fixture user.' );
		}
		wp_set_current_user( $id );
		$session = server()->session( session_transport() );
		// Match the ordinary REST JSON encoding; do not reorder keys or drop state.
		$bytes = wp_json_encode( $session );
		if ( false === $bytes ) { throw new RuntimeException( 'Could not encode the Session.' ); }
		$fingerprints[ $subject ] = hash( 'sha256', $bytes );
	}
} finally {
	wp_set_current_user( $previous );
}

echo json_encode( (object) $fingerprints, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT ) . "\n";
