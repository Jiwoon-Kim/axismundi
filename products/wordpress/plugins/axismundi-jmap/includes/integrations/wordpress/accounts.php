<?php
/** Local Actor to Account identity binding. @package AxismundiJmap */

namespace Axismundi\Jmap;

defined( 'ABSPATH' ) || exit;

/** Stored Account identity only. Does not provision, select, or grant access. */
function account_actor( string $account_id ) : ?\Axismundi_Actor {
	if ( ! function_exists( 'axismundi_actors_get_by_uuid' ) || '2' !== get_option( 'ax_jmap_db_version' )
		|| ! preg_match( '/\Aa([0-9a-f]{8})([0-9a-f]{4})([0-9a-f]{4})([0-9a-f]{4})([0-9a-f]{12})\z/D', $account_id, $match ) ) { return null; }
	$actor = axismundi_actors_get_by_uuid( implode( '-', array_slice( $match, 1 ) ) );
	return $actor && $actor->is_local() && account_binding_exists( $actor->get_identity_id() ) ? $actor : null;
}

function account_id_for_actor( int $actor_id ) : ?string {
	if ( ! function_exists( 'axismundi_actors_get_by_identity' ) || '2' !== get_option( 'ax_jmap_db_version' ) ) { return null; }
	$actor = account_binding_exists( $actor_id ) ? axismundi_actors_get_by_identity( $actor_id ) : null;
	return $actor && $actor->is_local() ? account_id_from_uuid( $actor->get_uuid() ) : null;
}

function account_id_from_uuid( string $uuid ) : string {
	return 'a' . str_replace( '-', '', strtolower( $uuid ) );
}

function account_binding_exists( int $actor_id ) : bool {
	global $wpdb;
	return $actor_id > 0 && $actor_id === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT actor_id FROM %i WHERE actor_id=%d', accounts_table(), $actor_id ) );
}

/**
 * Human label for an Account or its Principal: the Actor's verified primary acct
 * address (`alice@example.com`, no `acct:` scheme), else its display name.
 *
 * RFC 8620 §2 gives an email address as the example Account name, so a full handle
 * fits the field, and clients see a label two Actors with the same display name do
 * not share. It stays a label: clients key on accountId and must not use it to pair
 * a JMAP Account with an ActivityPub Actor. The two are separate sessions that share
 * only authentication, so the Account exposes no link to the Actor at all.
 */
function account_label( \Axismundi_Actor $actor ) : string {
	$acct = function_exists( 'axismundi_actors_primary_acct_address' ) ? axismundi_actors_primary_acct_address( $actor ) : '';
	return '' !== $acct ? $acct : $actor->get_display_name();
}

function account_is_personal( \Axismundi_Actor $actor, int $user_id ) : bool {
	return $user_id > 0 && $actor->is_local() && $actor->get_actor_author() === $user_id
		&& $actor->get_identity_id() !== (int) get_option( 'ax_actors_system_actor_id' );
}

/** Whether the Account is personal to the User who made its Actor (no User needs to be signed in). */
function account_is_authors_personal( \Axismundi_Actor $actor ) : bool {
	return account_is_personal( $actor, (int) $actor->get_actor_author() );
}

/** Direct Account rights only. An object share does not grant access to Core blobs. */
function account_access( \Axismundi_Actor $actor, int $user_id ) : ?string {
	if ( ! access_ready() || $user_id <= 0 || ! user_can( $user_id, 'read' ) || ! $actor->is_local()
		|| in_array( $actor->get_status(), array( 'disabled', 'tombstone' ), true ) ) { return null; }
	$id = $actor->get_identity_id();
	if ( $id === (int) get_option( 'ax_actors_system_actor_id' ) ) {
		return user_can( $user_id, 'manage_options' ) ? 'write' : null;
	}
	if ( account_is_personal( $actor, $user_id ) ) { return 'write'; }
	global $wpdb;
	$rights = $wpdb->get_var( $wpdb->prepare( 'SELECT rights FROM %i WHERE account_id=%d AND user_id=%d', delegates_table(), $id, $user_id ) );
	return in_array( $rights, array( 'read', 'write' ), true ) ? $rights : null;
}

function resolve_account_actor( string $account_id, int $user_id ) : ?\Axismundi_Actor {
	$actor = account_actor( $account_id );
	return $actor && null !== account_access( $actor, $user_id ) ? $actor : null;
}

/** No handle-lock requirement: reading account data is not publishing an activity. */
function account_actors( int $user_id ) : array {
	if ( ! access_ready() || $user_id <= 0 || ! user_can( $user_id, 'read' ) ) {
		return array();
	}
	$result = array();
	global $wpdb;
	$ids = $wpdb->get_col( $wpdb->prepare(
		'SELECT a.actor_id FROM %i a JOIN %i i ON i.id=a.actor_id LEFT JOIN %i d ON d.account_id=a.actor_id AND d.user_id=%d
		WHERE i.actor_author=%d OR d.user_id IS NOT NULL OR a.actor_id=%d ORDER BY a.actor_id',
		accounts_table(), axismundi_actors_actors_table(), delegates_table(), $user_id, $user_id,
		(int) get_option( 'ax_actors_system_actor_id' )
	) );
	foreach ( $ids as $id ) {
		$actor = axismundi_actors_get_by_identity( (int) $id );
		if ( $actor && null !== account_access( $actor, $user_id ) ) {
			$result[ account_id_from_uuid( $actor->get_uuid() ) ] = $actor;
		}
	}
	return $result;
}

function primary_account( int $user_id, string $uri, \stdClass $accounts ) : ?string {
	$saved = get_user_meta( $user_id, primary_account_key( $uri ), true );
	if ( is_string( $saved ) && isset( $accounts->{$saved}->accountCapabilities->{$uri} ) ) { return $saved; }
	foreach ( $accounts as $id => $account ) {
		if ( $account->isPersonal && isset( $account->accountCapabilities->{$uri} ) ) { return $id; }
	}
	return null;
}

function primary_account_key( string $uri ) : string {
	global $wpdb;
	return ( is_multisite() ? $wpdb->prefix : '' ) . 'ax_jmap_primary_' . hash( 'sha256', $uri );
}

/** Called by the authenticated User's preference surface after validating candidates. */
function save_primary_account( int $user_id, string $uri, ?string $id, \stdClass $accounts ) : bool {
	if ( $user_id <= 0 || get_current_user_id() !== $user_id || ( null !== $id && ! isset( $accounts->{$id}->accountCapabilities->{$uri} ) ) ) { return false; }
	$key = primary_account_key( $uri );
	if ( null === $id ) { delete_user_meta( $user_id, $key ); return '' === get_user_meta( $user_id, $key, true ); }
	update_user_meta( $user_id, $key, $id );
	return $id === get_user_meta( $user_id, $key, true );
}
