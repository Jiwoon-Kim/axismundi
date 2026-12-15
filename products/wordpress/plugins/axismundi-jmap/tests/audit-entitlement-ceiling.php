<?php
/** No database writes: exercise role and Account overlay precedence. */
defined( 'ABSPATH' ) || exit;

use function Axismundi\Jmap\entitlement_allows;

$cases = array(
	array( 'inherit', 'allow', null, true ),
	array( 'inherit', null, 'allow', false ),
	array( 'merge', null, 'allow', true ),
	array( 'merge', 'allow', 'deny', false ),
	array( 'merge', 'deny', 'allow', false ),
	array( 'replace', 'allow', null, false ),
	array( 'replace', null, 'allow', true ),
	array( 'replace', 'deny', 'allow', false ),
	array( 'unknown', 'allow', 'allow', false ),
);
foreach ( $cases as list( $mode, $role, $override, $expected ) ) {
	if ( $expected !== entitlement_allows( $mode, $role, $override ) ) {
		throw new RuntimeException( 'Account ceiling precedence failed: ' . wp_json_encode( array( $mode, $role, $override ) ) );
	}
}
echo 'PASS: ' . count( $cases ) . " Account ceiling checks\n";
