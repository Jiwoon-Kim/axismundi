<?php
/** OP-owned current local Object bodies. No WP_Post, remote cache or history store. */
defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/local-object-members.php';

function axismundi_op_local_objects_table() : string {
	global $wpdb;
	return $wpdb->prefix . 'ax_local_objects';
}

function axismundi_op_install_local_objects() : bool {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$table = axismundi_op_local_objects_table();
	$charset = $wpdb->get_charset_collate();
	$columns = $wpdb->get_col( $wpdb->prepare( 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table ) );
	if ( in_array( 'attributed_to_uri', $columns, true ) && ! in_array( 'authority_uri', $columns, true ) ) {
		if ( false === $wpdb->query( $wpdb->prepare( 'ALTER TABLE %i CHANGE attributed_to_uri authority_uri text NOT NULL, CHANGE attributed_to_uri_hash authority_uri_hash char(64) NOT NULL', $table ) ) ) { return false; }
	}
	dbDelta( "CREATE TABLE {$table} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		local_uuid char(36) NOT NULL,
		object_uri text NOT NULL,
		object_uri_hash char(64) NOT NULL,
		object_type varchar(64) NOT NULL,
		object_status varchar(12) NOT NULL DEFAULT 'active',
		authority_uri text NOT NULL,
		authority_uri_hash char(64) NOT NULL,
		document_json longtext NOT NULL,
		document_hash char(64) NOT NULL,
		version bigint(20) unsigned NOT NULL DEFAULT 1,
		publicly_readable tinyint(1) NOT NULL DEFAULT 0,
		published_at datetime NOT NULL,
		created_at datetime NOT NULL,
		updated_at datetime NOT NULL,
		deleted_at datetime DEFAULT NULL,
		PRIMARY KEY  (id),
		UNIQUE KEY local_uuid (local_uuid),
		UNIQUE KEY object_uri_hash (object_uri_hash),
		KEY author_status (authority_uri_hash,object_status,id)
	) ENGINE=InnoDB {$charset};" );
	$columns = $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
	$engine = $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s', $table ) );
	$keys = $wpdb->get_results( "SHOW INDEX FROM {$table}", ARRAY_A );
	$unique = array();
	foreach ( $keys ?? array() as $key ) { if ( 0 === (int) $key['Non_unique'] ) { $unique[ $key['Key_name'] ][] = $key['Column_name']; } }
	$valid = is_array( $columns ) && ! array_diff( array( 'id', 'local_uuid', 'object_uri', 'object_uri_hash', 'object_type', 'object_status', 'authority_uri', 'authority_uri_hash', 'document_json', 'document_hash', 'version', 'publicly_readable', 'published_at', 'created_at', 'updated_at', 'deleted_at' ), $columns ) && 'InnoDB' === $engine
		&& array( 'id' ) === ( $unique['PRIMARY'] ?? array() ) && array( 'local_uuid' ) === ( $unique['local_uuid'] ?? array() ) && array( 'object_uri_hash' ) === ( $unique['object_uri_hash'] ?? array() );
	if ( $valid ) { $valid = Axismundi_OP_Local_Members::install( $charset ); }
	if ( $valid ) { update_option( 'ax_op_local_objects_schema', '2', false ); }
	return $valid;
}
// Audience backfill resolves legacy collection URLs; WordPress rewrite is ready at init.
add_action( 'init', static function () : void {
	global $wpdb;
	if ( '2' === get_option( 'ax_op_local_objects_schema', '' ) ) { return; }
	$lock = 'ax_op_local_objects_' . md5( DB_NAME . ':' . axismundi_op_local_objects_table() );
	if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) { return; }
	try {
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'ax_op_local_objects_schema', 'options' );
		if ( '2' !== get_option( 'ax_op_local_objects_schema', '' ) ) { axismundi_op_install_local_objects(); }
	} finally {
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
	}
}, 1 );

/** Whether a row from the local Object store has been deleted. */
function axismundi_op_local_object_is_deleted( array $row ) : bool {
	return 'tombstone' === ( $row['object_status'] ?? null );
}

function axismundi_op_local_object_uri( string $uuid ) : string {
	return axismundi_ap_rest_url( '/objects/' . strtolower( $uuid ) );
}

function axismundi_op_get_local_object( string $uri ) : ?array {
	global $wpdb;
	if ( '2' !== get_option( 'ax_op_local_objects_schema', '' ) ) { return null; }
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE object_uri_hash=%s AND object_uri=%s', axismundi_op_local_objects_table(), hash( 'sha256', $uri ), $uri ), ARRAY_A );
	if ( ! is_array( $row ) ) { return null; }
	$row['document'] = json_decode( $row['document_json'], true );
	return $row;
}

// This is an existing product authoring policy, not an AS2/OWL cardinality requirement.
axismundi_op_register_normative_requirement( 'local-note-attribution', array(
	'subject' => 'Note.attributedTo',
	'level' => 'LOCAL_POLICY',
	'conformance_class' => 'c2s-local-note',
	'source' => 'docs/VOCABULARY-SEMANTICS.md#local-note-attribution',
	'kind' => 'input-validation',
	'provenance' => 'product:object-projections',
	'enforced_by' => array(
		'validator' => 'includes/local-objects.php::axismundi_op_prepare_local_note',
		'audit' => 'axismundi-activities/tests/audit-c2s-create-note.php',
		'error_code' => 'ax_op_local_author',
	),
) );

/**
 * Properties of a local Note the server owns.
 *
 * A client never authors these; the store assigns them. They are stripped from a Create and
 * named back from a rejected Update, so a composer can tell a server-owned property from one
 * it merely misspelled. The list belongs to this projection, not to the vocabulary: another
 * transformer derives different properties from its own source.
 *
 * @return string[]
 */
function axismundi_op_local_note_server_set() : array {
	return array( 'id', 'url', 'published', 'updated', 'deleted', 'formerType', '@context' );
}

/** Recognising a property does not grant permission to write it. */
function axismundi_op_local_property_known( string $field ) : bool {
	if ( in_array( $field, array( 'id', 'type', '@context', 'sensitive' ), true ) ) { return true; }
	$term = preg_replace( '/^(content|name|summary)Map$/D', '$1', $field );
	return null !== axismundi_op_vocabulary_property( $term );
}

/** Validate before allocation; preserve structured values instead of selecting their first member. */
function axismundi_op_prepare_local_note( array $input, Axismundi_Actor $actor, int $user_id = 0 ) {
	return axismundi_op_prepare_local_document( $input, $actor, array( 'Note' ) );
}

/** Implemented storage types, independent of which properties the vocabulary recognises. */
function axismundi_op_local_update_types() : array {
	return array( 'Note', 'Video', 'Tombstone' );
}

function axismundi_op_local_addressing_properties() : array {
	return array( 'to', 'cc', 'bto', 'bcc', 'audience' );
}

function axismundi_op_local_editable_properties( string $type, bool $draft = false ) : array {
	if ( ! in_array( $type, axismundi_op_local_update_types(), true ) ) { return array(); }
	$fields = array( 'content', 'contentMap', 'name', 'nameMap', 'summary', 'summaryMap', 'sensitive' );
	return $draft ? array_merge( $fields, axismundi_op_local_addressing_properties() ) : $fields;
}

function axismundi_op_local_property_class( string $type, string $field, bool $draft = false ) : string {
	if ( in_array( $field, axismundi_op_local_note_server_set(), true ) ) { return 'server_set'; }
	if ( in_array( $field, axismundi_op_local_editable_properties( $type, $draft ), true ) ) { return 'editable'; }
	return axismundi_op_local_property_known( $field ) ? 'not_updatable' : 'unsupported_property';
}

/**
 * Validate a document this slice authors.
 *
 * The category test is the general rule, and the registry holds it as data rather than as a
 * list here: `category: object` already excludes the activity, actor, collection and link
 * categories, which is the same boundary FEP-c3ab states in prose as "neither an actor type,
 * nor a `Collection` or `CollectionPage`, nor a `Link`".
 *
 * It generalises only to the content commands. Three places legitimately take an activity as
 * the object, so "an activity's object is never an activity subtype" is false as a global
 * rule: `Undo`, which is how ActivityPub withdraws one; `Accept` and `Reject`, whose object is
 * a `Follow` -- sent by a Person as much as by a Group, so not a Group special case; and a
 * Group's forwarding `Announce`, which is the Group-specific one. All four are
 * `category: activity` in the snapshot.
 *
 * `Question` is the known exception waiting to happen: the snapshot records it as
 * `category: activity` with `IntransitiveActivity` as its parent, because that is where AS2
 * puts it, while we author it as content. When this slice authors Questions the rule becomes
 * "category object, or an activity-category type this slice authors as content" -- an explicit
 * exception list, not a loosened category test.
 */
function axismundi_op_prepare_local_document( array $input, Axismundi_Actor $actor, array $types ) {
	$type = $input['type'] ?? null;
	if ( ! is_string( $type ) || ! in_array( $type, $types, true ) || 'object' !== ( axismundi_op_vocabulary_type( $type )['category'] ?? null ) ) {
		return new WP_Error( 'ax_op_local_type', 'This authoring operation does not support that Object type.', array( 'status' => 422 ) );
	}
	$attributions = Axismundi_OP_Local_Members::attributions( $input['attributedTo'] ?? $actor->get_uri() );
	if ( ! in_array( $actor->get_uri(), $attributions, true ) || ( array_key_exists( 'attributedTo', $input ) && null === $input['attributedTo'] ) ) {
		return new WP_Error( 'ax_op_local_author', 'Object attribution must include the outbox Actor.', array( 'status' => 403 ) );
	}
	foreach ( axismundi_op_local_note_server_set() as $owned ) { unset( $input[ $owned ] ); }
	$input['attributedTo'] = count( $attributions ) === 1 ? $actor->get_uri() : $attributions;
	if ( isset( $input['sensitive'] ) && ! is_bool( $input['sensitive'] ) ) { return new WP_Error( 'ax_op_local_sensitive', 'Sensitive must be a boolean.', array( 'status' => 400 ) ); }
	foreach ( array( 'content', 'summary', 'name' ) as $field ) {
		$clean = 'name' === $field ? 'sanitize_text_field' : 'axismundi_op_clean_html';
		if ( isset( $input[ $field ] ) ) {
			if ( ! is_string( $input[ $field ] ) ) { return new WP_Error( 'ax_op_local_text', 'Natural-language scalars must be strings.', array( 'status' => 400 ) ); }
			$input[ $field ] = $clean( $input[ $field ] );
		}
		if ( isset( $input[ $field . 'Map' ] ) ) {
			if ( ! is_array( $input[ $field . 'Map' ] ) || array_is_list( $input[ $field . 'Map' ] ) ) { return new WP_Error( 'ax_op_local_map', 'Language maps must be keyed objects.', array( 'status' => 400 ) ); }
			foreach ( $input[ $field . 'Map' ] as $language => $text ) {
				if ( ! is_string( $text ) || ! preg_match( '/^[a-zA-Z]{2,8}(?:-[a-zA-Z0-9]{1,8})*$/D', (string) $language ) ) { return new WP_Error( 'ax_op_local_map', 'Invalid language map entry.', array( 'status' => 400 ) ); }
				$input[ $field . 'Map' ][ $language ] = $clean( $text );
			}
		}
	}
	foreach ( array( 'to', 'cc', 'bto', 'bcc', 'audience', 'inReplyTo', 'context' ) as $field ) {
		if ( ! isset( $input[ $field ] ) ) { continue; }
		$members = axismundi_as2_normalize_members( $input[ $field ] );
		if ( ! $members && ! axismundi_as2_members_explicitly_empty( $input[ $field ] ) ) { return new WP_Error( 'ax_op_local_reference', 'Malformed Object references.', array( 'status' => 400 ) ); }
	}
	if ( isset( $input['tag'] ) && ( ! is_array( $input['tag'] ) || ! array_is_list( $input['tag'] ) ) ) { return new WP_Error( 'ax_op_local_tags', 'Tags must be a list of descriptors.', array( 'status' => 400 ) ); }
	// Local attachments are shared site resources; reuse is not permission to edit them.
	if ( isset( $input['attachment'] ) && ( ! is_array( $input['attachment'] ) || ! array_is_list( $input['attachment'] ) ) ) { return new WP_Error( 'ax_op_local_attachments', 'Attachments must be descriptor lists.', array( 'status' => 400 ) ); }
	foreach ( $input['attachment'] ?? array() as $position => $attachment ) {
		if ( ! is_array( $attachment ) || ! is_string( $attachment['url'] ?? null ) || '' === ( $url = axismundi_op_media_reference_url( $attachment['url'] ) ) ) { return new WP_Error( 'ax_op_local_attachment', 'Attachments require an explicit HTTP(S) descriptor URL.', array( 'status' => 400 ) ); }
		if ( axismundi_op_media_url_is_object( $url ) ) { return new WP_Error( 'ax_op_attachment_publication', 'An Object document URL is not a media file URL. Use the media file URL, Announce, quote (FEP-044f), or inReplyTo instead.', array( 'status' => 422 ) ); }
		$input['attachment'][ $position ]['url'] = $url;
	}
	if ( strlen( wp_json_encode( $input ) ?: '' ) > 900000 ) { return new WP_Error( 'ax_op_local_size', 'Object exceeds the local body limit.', array( 'status' => 413 ) ); }
	return $input;
}

/** SQL participant only: caller owns the transaction, schema and post-commit effects. */
function axismundi_op_write_local_object( array $document, string $uuid, ?string $authority = null ) {
	global $wpdb;
	$uri = axismundi_op_local_object_uri( $uuid );
	$now = current_time( 'mysql', true );
	$json = wp_json_encode( $document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	$authority ??= is_string( $document['attributedTo'] ?? null ) ? $document['attributedTo'] : '';
	if ( ! in_array( $authority, Axismundi_OP_Local_Members::attributions( $document['attributedTo'] ?? null ), true ) ) {
		return new WP_Error( 'ax_op_local_author', 'Object attribution must include its authority.', array( 'status' => 403 ) );
	}
	if ( ! is_string( $json ) || ( $document['id'] ?? '' ) !== $uri ) { return new WP_Error( 'ax_op_local_document', 'Invalid allocated Object document.' ); }
	$ok = $wpdb->insert( axismundi_op_local_objects_table(), array(
		'local_uuid' => $uuid, 'object_uri' => $uri, 'object_uri_hash' => hash( 'sha256', $uri ), 'object_type' => $document['type'],
		'authority_uri' => $authority, 'authority_uri_hash' => hash( 'sha256', $authority ),
		'document_json' => $json, 'document_hash' => hash( 'sha256', $json ), 'publicly_readable' => (int) axismundi_op_local_document_public( $document ),
		'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
	) );
	if ( false === $ok ) { return new WP_Error( 'ax_op_local_write', 'Local Object insert failed.' ); }
	$row = axismundi_op_get_local_object( $uri );
	if ( ! $row || ! Axismundi_OP_Local_Members::write( (int) $row['id'], $authority, $document ) ) { return new WP_Error( 'ax_op_local_members', 'Local Object members could not be stored.' ); }
	if ( axismundi_op_activities_registry_compatible() ) {
		foreach ( array( 'replies', 'likes', 'shares' ) as $kind ) {
			if ( null === Axismundi_Act_Collections::object_path( $uuid, $kind, true ) ) {
				return new WP_Error( 'ax_op_local_collections', 'Local Object collections could not be registered.' );
			}
		}
	}
	$index = axismundi_op_register_object( array( 'canonical_uri' => $uri, 'origin' => 'local', 'source_owner' => 'axismundi-object-projections', 'source_kind' => 'local-object', 'source_ref' => (int) $row['id'], 'as2_type' => $document['type'], 'attributed_to_uri' => $authority ) );
	if ( is_wp_error( $index ) ) { return $index; }
	if ( ! axismundi_op_project_local_object( $row ) ) { return new WP_Error( 'ax_op_local_projection', 'Local Object projection failed.' ); }
	do_action( 'axismundi_op_local_object_stored', $row );
	return $row;
}

/** Replace the current body inside the caller's transaction. */
function axismundi_op_update_local_object( array $row, array $document ) {
	global $wpdb;
	if ( ! in_array( $row['authority_uri'], Axismundi_OP_Local_Members::attributions( $document['attributedTo'] ?? null ), true ) ) {
		return new WP_Error( 'ax_op_local_author', 'Object attribution must include its authority.', array( 'status' => 403 ) );
	}
	$json = wp_json_encode( $document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	if ( ! is_string( $json ) || strlen( $json ) > 900000 ) { return new WP_Error( 'ax_op_local_size', 'Object exceeds the local body limit.', array( 'status' => 413 ) ); }
	$row['publicly_readable'] = (int) axismundi_op_local_document_public( $document );
	$updated = $wpdb->update( axismundi_op_local_objects_table(), array(
		'document_json' => $json,
		'document_hash' => hash( 'sha256', $json ),
		'publicly_readable' => $row['publicly_readable'],
		'version' => (int) $row['version'] + 1,
		'updated_at' => current_time( 'mysql', true ),
	), array( 'id' => $row['id'], 'version' => $row['version'], 'object_status' => 'active' ) );
	if ( false === $updated ) { return new WP_Error( 'ax_op_local_write', 'Local Object update failed.', array( 'status' => 500 ) ); }
	if ( 1 !== $updated ) { return new WP_Error( 'ax_op_local_version', 'Object version changed.', array( 'status' => 409 ) ); }
	if ( ! Axismundi_OP_Local_Members::write( (int) $row['id'], $row['authority_uri'], $document ) ) { return new WP_Error( 'ax_op_local_members', 'Local Object members could not be stored.' ); }
	$row['document'] = $document;
	return axismundi_op_project_local_object( $row ) ? true : new WP_Error( 'ax_op_local_projection', 'Local Object projection failed.', array( 'status' => 500 ) );
}

function axismundi_op_local_document_public( array $document ) : bool {
	if ( function_exists( 'axismundi_act_audience' ) ) {
		return axismundi_act_audience_is_public( axismundi_act_audience( $document ) );
	}
	foreach ( array( 'to', 'cc' ) as $field ) {
		$uris = array_column( axismundi_as2_normalize_members( $document[ $field ] ?? null ), 'uri' );
		if ( array_intersect( $uris, array( 'https://www.w3.org/ns/activitystreams#Public', 'as:Public' ) ) ) { return true; }
	}
	return false;
}

/** All mandatory projections participate in the caller's transaction. */
function axismundi_op_project_local_object( array $row ) : bool {
	global $wpdb;
	$document = $row['document'];
	$uri = $row['object_uri'];
	$active = 'active' === $row['object_status'];
	$mentions = array();
	foreach ( $document['tag'] ?? array() as $tag ) {
		if ( is_array( $tag ) && 'Mention' === ( $tag['type'] ?? '' ) && is_string( $tag['href'] ?? null ) ) { $mentions[] = $tag['href']; }
	}
	if ( ! axismundi_op_replace_in_reply_to_relations( $uri, $active ? ( $document['inReplyTo'] ?? array() ) : array(), true, 'c2s', false )
		|| ! axismundi_op_replace_object_mentions( $uri, array( 'explicit' => $mentions ), false )
		|| ! axismundi_op_index_quote_relations( array( 'object_uri' => $uri, 'attributed_to_uri' => $row['authority_uri'], 'payload' => $document, '_relation_observation_complete' => true ), false ) ) { return false; }
	if ( ! $active ) {
		foreach ( array( axismundi_op_tag_references_table(), axismundi_op_term_usage_table() ) as $table ) {
			if ( false === $wpdb->delete( $table, array( 'source_uri' => $uri, 'source_uri_hash' => hash( 'sha256', $uri ) ) ) ) { return false; }
		}
	}
	$tags = $active ? axismundi_op_replace_tag_references( $uri, $document['tag'] ?? array(), array( 'provider' => 'c2s', 'role' => 'content', 'complete' => true, 'feed_sort_at' => $row['published_at'] ), false ) : true;
	if ( is_wp_error( $tags ) ) { return false; }
	if ( function_exists( 'axismundi_media_relations_replace' ) ) {
		if ( ( new ReflectionFunction( 'axismundi_media_relations_replace' ) )->getNumberOfParameters() < 5 ) { return false; }
		$media = array();
		foreach ( $document['attachment'] ?? array() as $position => $descriptor ) {
			$media[] = array( 'predicate' => 'as:attachment', 'role' => 'content', 'object_uri' => $descriptor['url'], 'object_attachment_id' => axismundi_op_local_attachment_id( $descriptor['url'] ), 'source_key' => $row['local_uuid'] . ':' . $position );
		}
		$written = axismundi_media_relations_replace( array( 'uri' => $uri, 'type' => 'local_object' ), 'ax-op-local', $media, 'usage', false );
		if ( is_wp_error( $written ) ) { return false; }
	}
	$parent = $active ? ( axismundi_op_primary_in_reply_to_relation( $uri ) ?? '' ) : '';
	if ( $active && ! axismundi_op_record_thread_edge( $uri, $parent ) ) { return false; }
	return axismundi_op_write_object_listing_projection( $uri, array( 'payload' => $document, 'object_status' => $row['object_status'], 'listing_source' => 'local', 'listing_publicly_listable' => $active && ! empty( $row['publicly_readable'] ), 'listing_attributed_to_uri' => $row['authority_uri'], 'listing_is_reply' => ! empty( $document['inReplyTo'] ) ) );
}

/** Tombstone current body using CAS, never rewrite Activity history or delete shared binaries. */
function axismundi_op_tombstone_local_object( array $row, string $actor_uri ) {
	global $wpdb;
	if ( ! hash_equals( $row['authority_uri'], $actor_uri ) ) { return new WP_Error( 'ax_op_local_delete_actor', 'Only the Object authority may delete this Object.', array( 'status' => 403 ) ); }
	if ( axismundi_op_local_object_is_deleted( $row ) ) { return true; }
	$now = current_time( 'mysql', true );
	$document = array( 'id' => $row['object_uri'], 'type' => 'Tombstone', 'formerType' => $row['object_type'], 'deleted' => gmdate( 'c', strtotime( $now . ' UTC' ) ) );
	$document['updated'] = $document['deleted'];
	if ( is_string( $row['document']['published'] ?? null ) ) {
		$document['published'] = $row['document']['published'];
	}
	$json = wp_json_encode( $document );
	$done = $wpdb->update( axismundi_op_local_objects_table(), array( 'object_status' => 'tombstone', 'document_json' => $json, 'document_hash' => hash( 'sha256', $json ), 'version' => (int) $row['version'] + 1, 'updated_at' => $now, 'deleted_at' => $now ), array( 'id' => $row['id'], 'version' => $row['version'], 'object_status' => 'active' ) );
	if ( 1 !== $done ) { return new WP_Error( 'ax_op_local_version', 'Object version changed.', array( 'status' => 409 ) ); }
	$updated = axismundi_op_get_local_object( $row['object_uri'] );
	$index = axismundi_op_register_object( array( 'canonical_uri' => $row['object_uri'], 'origin' => 'local', 'source_owner' => 'axismundi-object-projections', 'source_kind' => 'local-object', 'source_ref' => (int) $row['id'], 'as2_type' => 'Tombstone', 'attributed_to_uri' => $row['authority_uri'] ) );
	if ( is_wp_error( $index ) ) { return $index; }
	return axismundi_op_project_local_object( $updated ) ? true : new WP_Error( 'ax_op_local_delete_projection', 'Tombstone projection failed.' );
}

final class Axismundi_OP_Local_Source {
	public function __construct( public array $row ) {}
}

function axismundi_op_resolve_local_body( $source, string $uri ) {
	if ( null !== $source ) { return $source; }
	$row = axismundi_op_get_local_object( $uri );
	return $row ? new Axismundi_OP_Local_Source( $row ) : null;
}
add_filter( 'axismundi_op_resolve_source_by_uri', 'axismundi_op_resolve_local_body', 5, 2 );

function axismundi_op_register_local_body_readers() : void {
	axismundi_op_register_object_transformer( 'local-body', array(
		'supports' => static fn( $source ) : bool => $source instanceof Axismundi_OP_Local_Source,
		'object_uri' => static fn( $source ) : string => $source->row['object_uri'],
		'transform' => 'axismundi_op_transform_local_body',
		'visible' => static fn( $source ) : bool => ! empty( $source->row['publicly_readable'] ), 'local' => true, 'priority' => 5,
	) );
}
add_action( 'axismundi_op_register_transformers', 'axismundi_op_register_local_body_readers' );

/** Collection URLs are server projections, never client-supplied membership authority. */
function axismundi_op_transform_local_body( Axismundi_OP_Local_Source $source ) : array {
	$document = $source->row['document'];
	unset( $document['bto'], $document['bcc'], $document['replies'], $document['likes'], $document['shares'], $document['http://fedibird.com/ns#emojiReactions'] );
	if ( 'active' !== $source->row['object_status'] ) { return $document; }
	$document = axismundi_op_add_replies_property( $document );
	return function_exists( 'axismundi_op_add_likes_property' ) ? axismundi_op_add_likes_property( $document ) : $document;
}

function axismundi_op_local_body_view( $source ) : ?array {
	if ( ! $source instanceof Axismundi_OP_Local_Source ) { return null; }
	$row = $source->row;
	$payload = $row['document'];
	unset( $payload['bto'], $payload['bcc'] );
	// Reuse the established document-to-view normalization, not the remote cache storage.
	$row['payload'] = $payload;
	$row['attributed_to_uri'] = $row['authority_uri'];
	$row['is_sensitive'] = ! empty( $payload['sensitive'] );
	$row['remote_updated_at'] = $row['updated_at'];
	$row['name'] = ''; $row['content'] = ''; $row['summary'] = '';
	return axismundi_op_remote_source_view_model( new Axismundi_Op_Remote_Source( $row ) );
}
add_action( 'init', static function () : void {
	axismundi_op_register_object_source_reader( 'local-body', array(
		'supports' => static fn( $source ) : bool => $source instanceof Axismundi_OP_Local_Source, 'read' => 'axismundi_op_local_body_view',
		'bindings' => array( array( 'owner' => 'axismundi-object-projections', 'kind' => 'local-object' ) ),
		'load' => static function ( $object ) {
			$row = axismundi_op_get_local_object( $object['canonical_uri'] );
			return $row && (int) $row['id'] === (int) $object['source_ref'] ? new Axismundi_OP_Local_Source( $row ) : null;
		},
		'document' => 'axismundi_op_read_local_jsonld_source', 'priority' => 5,
	) );
} );
