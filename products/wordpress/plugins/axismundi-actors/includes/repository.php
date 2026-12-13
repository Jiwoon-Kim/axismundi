<?php
/**
 * Actor repository: one indexed body, normalized children and lazy detail evidence.
 * Historical identity/profile schema upgrades run before the schema-39 cutover.
 * Actor deletion remains a tombstone update, not a physical row removal.
 *
 * @package AxismundiActors
 */

defined( 'ABSPATH' ) || exit;

const AXISMUNDI_ACTORS_DB_VERSION = '40.0';

require_once __DIR__ . '/actor-body.php';
require_once __DIR__ . '/scope-retirement.php';
require_once __DIR__ . '/group-profile.php';

/** Historical table accessor; after cutover this is the Actor body itself. */
function axismundi_actors_identities_table() : string {
	global $wpdb;
	return '1' === get_option( 'ax_actors_body_version' ) ? axismundi_actors_actors_table() : $wpdb->prefix . 'ax_identities';
}

/** @return string actors table name. */
function axismundi_actors_actors_table() : string {
	global $wpdb;
	return $wpdb->prefix . 'ax_actors';
}

/** @return string multilingual actor text table name. */
function axismundi_actors_texts_table() : string {
	global $wpdb;
	return $wpdb->prefix . 'ax_actor_texts';
}

/** @return string Local Actor PropertyValue profile fields. */
function axismundi_actors_profile_fields_table() : string {
	global $wpdb;
	return $wpdb->prefix . 'ax_actor_profile_fields';
}

/** @return string actor address (handle / acct) ledger table name. */
function axismundi_actors_addresses_table() : string {
	global $wpdb;
	return $wpdb->prefix . 'ax_actor_addresses';
}

/** @return string remote instance (host / NodeInfo) ledger table name. */
function axismundi_actors_instances_table() : string {
	global $wpdb;
	return $wpdb->prefix . 'ax_instances';
}

/** @return string normalized actor endpoint table name. */
function axismundi_actors_endpoints_table() : string {
	global $wpdb;
	return $wpdb->prefix . 'ax_actor_endpoints';
}

/** @return string remote Actor avatar/header cache table name. */
function axismundi_actors_asset_cache_table() : string {
	global $wpdb;
	return $wpdb->prefix . 'ax_actor_asset_cache';
}

/** @return string Actor public-key keyring table name. */
function axismundi_actors_keys_table() : string {
	global $wpdb;
	return $wpdb->prefix . 'ax_actor_keys';
}

/** @return string remote Actor fetch-state (etag / backoff) table name. */
function axismundi_actors_fetch_state_table() : string {
	global $wpdb;
	return $wpdb->prefix . 'ax_actor_fetch_state';
}

/** @return string observed / verified identity-relation table name. */
function axismundi_actors_identity_relations_table() : string {
	global $wpdb;
	return $wpdb->prefix . 'ax_identity_relations';
}

/** @return string managed-actor manager relation table name. */
function axismundi_actors_managers_table() : string {
	global $wpdb;
	return $wpdb->prefix . 'ax_actor_managers';
}

/**
 * Hash of a host authority (the per-host key).
 *
 * @param string $host Host authority (host[:port]).
 * @return string sha-256 hex.
 */
function axismundi_actors_host_hash( string $host ) : string {
	return hash( 'sha256', strtolower( trim( $host ) ) );
}

/**
 * Namespace-scoped hash for an address. Local `local_handle` and `former_handle`
 * share the **`handle`** namespace, so a reserved former handle blocks a new handle
 * of the same string under `UNIQUE(address_hash)`. `acct:` addresses hash under their
 * own namespace and never collide with handles.
 *
 * @param string $type    Address type.
 * @param string $address Address value.
 * @return string sha-256 hex.
 */
function axismundi_actors_address_hash( string $type, string $address ) : string {
	$namespace = in_array( $type, array( 'local_handle', 'former_handle' ), true ) ? 'handle' : $type;
	return hash( 'sha256', $namespace . ':' . strtolower( trim( $address ) ) );
}

/**
 * Upgrade historical schemas, consolidate the body, and record verified success.
 *
 * @return void
 */
function axismundi_actors_upgrade_actor_author() : bool {
	global $wpdb;
	if ( AXISMUNDI_ACTORS_DB_VERSION === (string) get_option( 'ax_actors_db_version', '' ) ) { return true; }
	$table = axismundi_actors_actors_table();
	$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
	if ( $wpdb->last_error || ! in_array( 'personal_owner_user_id', $columns, true ) ) { return false; }
	if ( ! in_array( 'actor_author', $columns, true ) && false === $wpdb->query( $wpdb->prepare(
		'ALTER TABLE %i ADD COLUMN actor_author bigint(20) unsigned DEFAULT NULL, ADD KEY actor_author (actor_author)', $table
	) ) ) { return false; }
	$index = $wpdb->get_var( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name='actor_author' AND Column_name='actor_author'", $table ) );
	if ( ! $index || $wpdb->last_error ) { return false; }
	return false !== $wpdb->query( $wpdb->prepare(
		'UPDATE %i SET actor_author=personal_owner_user_id WHERE actor_author IS NULL AND personal_owner_user_id IS NOT NULL', $table
	) );
}

function axismundi_actors_install() : void {
	global $wpdb;
	if ( axismundi_actors_body_installed() ) {
		if ( axismundi_actors_finish_body_migration() && axismundi_actors_upgrade_actor_author() ) { update_option( 'ax_actors_db_version', AXISMUNDI_ACTORS_DB_VERSION, false ); }
		return;
	}
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$charset = $wpdb->get_charset_collate();
	$identities = axismundi_actors_identities_table();
	$actors     = axismundi_actors_actors_table();
	$texts      = axismundi_actors_texts_table();
	$profile_fields = axismundi_actors_profile_fields_table();
	// Named here and nowhere else: the only thing left to do with this table is get rid of it.
	$person_names   = $wpdb->prefix . 'ax_actor_person_names';
	$alternate_names = axismundi_actors_alternate_names_table();
	$profile         = $wpdb->prefix . 'ax_actor_profile';
	$anniversaries   = $wpdb->prefix . 'ax_actor_anniversaries';

	dbDelta(
		"CREATE TABLE {$identities} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			uuid char(36) NOT NULL,
			canonical_uri text NOT NULL,
			canonical_uri_hash char(64) NOT NULL,
			object_kind varchar(20) NOT NULL,
			origin varchar(10) NOT NULL,
			status varchar(12) NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY canonical_uri_hash (canonical_uri_hash),
			KEY kind_origin_status (object_kind, origin, status)
		) ENGINE=InnoDB {$charset};"
	);

	if ( ! axismundi_actors_prepare_account_cardinality() ) { return; }
	dbDelta(
		"CREATE TABLE {$actors} (
			identity_id bigint(20) unsigned NOT NULL,
			actor_type varchar(16) NOT NULL,
			preferred_username varchar(191) DEFAULT NULL,
			local_handle_key varchar(191) DEFAULT NULL,
			handle_locked_at datetime DEFAULT NULL,
			local_user_id bigint(20) unsigned DEFAULT NULL,
			transport_kind varchar(24) DEFAULT NULL,
			transport_user_id bigint(20) unsigned DEFAULT NULL,
			local_signing_key_id bigint(20) unsigned DEFAULT NULL,
			personal_owner_user_id bigint(20) unsigned DEFAULT NULL,
			display_name varchar(191) DEFAULT NULL,
			summary text DEFAULT NULL,
			profile_url text DEFAULT NULL,
			payload_json longtext DEFAULT NULL,
			avatar_attachment_id bigint(20) unsigned DEFAULT NULL,
			header_attachment_id bigint(20) unsigned DEFAULT NULL,
			default_language varchar(35) DEFAULT NULL,
			published_at datetime DEFAULT NULL,
			manually_approves_followers tinyint(1) DEFAULT NULL,
			discoverable tinyint(1) DEFAULT NULL,
			indexable tinyint(1) DEFAULT NULL,
			follow_collections_visibility varchar(16) DEFAULT NULL,
			followers_total bigint(20) unsigned DEFAULT NULL,
			following_total bigint(20) unsigned DEFAULT NULL,
			follow_counts_fetched_at datetime DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (identity_id),
			UNIQUE KEY local_handle_key (local_handle_key),
			KEY local_user_lookup (local_user_id),
			KEY personal_owner_user_id (personal_owner_user_id),
			UNIQUE KEY legacy_transport_user (transport_user_id),
			KEY preferred_username (preferred_username)
		) ENGINE=InnoDB {$charset};"
	);

	dbDelta(
		"CREATE TABLE {$texts} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			identity_id bigint(20) unsigned NOT NULL,
			field_name varchar(16) NOT NULL,
			language_tag varchar(35) NOT NULL,
			value longtext NOT NULL,
			media_type varchar(64) DEFAULT NULL,
			source varchar(32) NOT NULL default '',
			source_tag varchar(35) NOT NULL default '',
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY identity_field_language (identity_id, field_name, language_tag),
			KEY identity_language (identity_id, language_tag)
		) ENGINE=InnoDB {$charset};"
	);

	/*
	 * The per-language structured name table is gone rather than kept empty. It held the parts of a
	 * person's name once, before the base profile and then before the contact card; nothing has read
	 * it since, and a table of `first_name` and `honorific_prefix` columns sitting in the schema is
	 * the kind of thing somebody finds in a year and has to work out from scratch.
	 */
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed internal identifier.
	$wpdb->query( $wpdb->prepare( "DROP TABLE IF EXISTS %i", $person_names ) );

	/* Structured names and pronunciations are authored only on the Contacts self Card. */
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed retired internal table.
	$wpdb->query( $wpdb->prepare( "DROP TABLE IF EXISTS %i", $profile ) );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema migration of a retired cache marker.
	$actor_columns_before = (array) $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $actors ) );
	if ( in_array( 'person_name_edited_at', $actor_columns_before, true ) ) {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed retired column.
		$wpdb->query( $wpdb->prepare( "ALTER TABLE %i DROP COLUMN person_name_edited_at", $actors ) );
	}

	/*
	 * Anniversaries belong to the contact Card.  Actors used to keep a parallel JSContact collection,
	 * which made profile and address-book facts compete. This retired store is intentionally
	 * discarded rather than migrated: a future Contacts anniversaries UI is the sole authoring path.
	 */
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed retired internal table.
	$wpdb->query( $wpdb->prepare( "DROP TABLE IF EXISTS %i", $anniversaries ) );
	/*
	 * The other names a person goes by, which are not the same question as the same name written in
	 * another script -- that is a localization of one name and lives in the table above. A nickname, a
	 * former name, a birth name are each a different name, and telling them apart is what decides
	 * whether one may be published: only a nickname has a standard home in a contact document, and a
	 * previous name of a real person is not something to discover in a public file afterwards.
	 *
	 * The language is optional. "Jay" belongs to no language in particular, while a nickname written in
	 * Hangul does, and an empty tag says the former rather than guessing.
	 */
	dbDelta(
		"CREATE TABLE {$alternate_names} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			identity_id bigint(20) unsigned NOT NULL,
			language_tag varchar(35) NOT NULL default '',
			name_kind varchar(32) NOT NULL,
			value varchar(191) NOT NULL,
			position smallint(5) unsigned NOT NULL default 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY identity_kind_position (identity_id, name_kind, position),
			KEY identity_id (identity_id)
		) ENGINE=InnoDB {$charset};"
	);

	dbDelta(
		"CREATE TABLE {$profile_fields} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			identity_id bigint(20) unsigned NOT NULL,
			field_name varchar(191) NOT NULL,
			field_value text NOT NULL,
			position smallint(5) unsigned NOT NULL,
			verification_status varchar(16) NOT NULL DEFAULT 'unverified',
			verified_at datetime DEFAULT NULL,
			checked_at datetime DEFAULT NULL,
			verification_error varchar(64) DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY identity_position (identity_id, position),
			KEY identity_id (identity_id)
		) ENGINE=InnoDB {$charset};"
	);

	$addresses = axismundi_actors_addresses_table();
	// An acct is unique per Actor kind: a Person and a Group may share one handle on a host.
	// Keep this outside the SQL literal; dbDelta() parses every line as a column or index rule.
	dbDelta(
		"CREATE TABLE {$addresses} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			identity_id bigint(20) unsigned NOT NULL,
			address_type varchar(16) NOT NULL,
			address varchar(191) NOT NULL,
			address_hash char(64) NOT NULL,
			actor_kind varchar(16) NOT NULL DEFAULT '',
			status varchar(12) NOT NULL,
			verified_at datetime DEFAULT NULL,
			created_at datetime NOT NULL,
			retired_at datetime DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY address_kind (address_hash, actor_kind),
			KEY identity_status (identity_id, status)
		) ENGINE=InnoDB {$charset};"
	);

	$instances = axismundi_actors_instances_table();
	dbDelta(
		"CREATE TABLE {$instances} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			host varchar(191) NOT NULL,
			host_hash char(64) NOT NULL,
			base_uri text NOT NULL,
			software_name varchar(64) DEFAULT NULL,
			software_version varchar(64) DEFAULT NULL,
			nodeinfo_schema varchar(191) DEFAULT NULL,
			name varchar(191) DEFAULT NULL,
			description text DEFAULT NULL,
			icon_uri text DEFAULT NULL,
			open_registrations tinyint(1) DEFAULT NULL,
			fetched_at datetime DEFAULT NULL,
			fetch_status varchar(12) DEFAULT NULL,
			payload_json longtext DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY host_hash (host_hash)
		) ENGINE=InnoDB {$charset};"
	);

	$endpoints = axismundi_actors_endpoints_table();
	dbDelta(
		"CREATE TABLE {$endpoints} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			identity_id bigint(20) unsigned NOT NULL,
			endpoint_type varchar(24) NOT NULL,
			endpoint_uri text NOT NULL,
			endpoint_uri_hash char(64) NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY identity_endpoint (identity_id, endpoint_type),
			KEY endpoint_uri_hash (endpoint_uri_hash)
		) ENGINE=InnoDB {$charset};"
	);

	$asset_cache = axismundi_actors_asset_cache_table();
	dbDelta(
		"CREATE TABLE {$asset_cache} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			identity_id bigint(20) unsigned NOT NULL,
			asset_role varchar(12) NOT NULL,
			source_uri text NOT NULL,
			source_uri_hash char(64) NOT NULL,
			content_hash char(64) DEFAULT NULL,
			source_etag varchar(191) DEFAULT NULL,
			source_last_modified varchar(191) DEFAULT NULL,
			source_mime_type varchar(64) DEFAULT NULL,
			source_width int(10) unsigned DEFAULT NULL,
			source_height int(10) unsigned DEFAULT NULL,
			source_byte_size bigint(20) unsigned DEFAULT NULL,
			variants_json longtext DEFAULT NULL,
			processor_version int(10) unsigned NOT NULL DEFAULT 1,
			fetch_status varchar(12) NOT NULL,
			fetched_at datetime DEFAULT NULL,
			expires_at datetime DEFAULT NULL,
			next_refresh_at datetime DEFAULT NULL,
			last_accessed_at datetime DEFAULT NULL,
			failure_count int(10) unsigned NOT NULL DEFAULT 0,
			last_error_code varchar(64) DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY identity_asset (identity_id, asset_role),
			KEY source_uri_hash (source_uri_hash),
			KEY content_processor (content_hash, processor_version),
			KEY refresh_status (next_refresh_at, fetch_status),
			KEY last_accessed_at (last_accessed_at)
		) ENGINE=InnoDB {$charset};"
	);

	$keys = axismundi_actors_keys_table();
	dbDelta(
		"CREATE TABLE {$keys} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			identity_id bigint(20) unsigned NOT NULL,
			key_uri text NOT NULL,
			key_uri_hash char(64) NOT NULL,
			key_type varchar(32) NOT NULL DEFAULT 'public',
			public_key_pem text DEFAULT NULL,
			fingerprint char(64) DEFAULT NULL,
			private_key_ref varchar(191) DEFAULT NULL,
			status varchar(12) NOT NULL DEFAULT 'active',
			valid_from datetime DEFAULT NULL,
			valid_until datetime DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY key_uri_hash (key_uri_hash),
			KEY identity_status (identity_id, status)
		) ENGINE=InnoDB {$charset};"
	);

	$fetch_state = axismundi_actors_fetch_state_table();
	dbDelta(
		"CREATE TABLE {$fetch_state} (
			identity_id bigint(20) unsigned NOT NULL,
			payload_hash char(64) DEFAULT NULL,
			etag varchar(191) DEFAULT NULL,
			last_modified varchar(191) DEFAULT NULL,
			fetched_at datetime DEFAULT NULL,
			last_success_at datetime DEFAULT NULL,
			next_refresh_at datetime DEFAULT NULL,
			failure_count int(10) unsigned NOT NULL DEFAULT 0,
			last_error_code varchar(64) DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (identity_id),
			KEY next_refresh_at (next_refresh_at)
		) ENGINE=InnoDB {$charset};"
	);

	$identity_relations = axismundi_actors_identity_relations_table();
	dbDelta(
		"CREATE TABLE {$identity_relations} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			identity_id bigint(20) unsigned NOT NULL,
			relation_type varchar(20) NOT NULL,
			target_uri text NOT NULL,
			target_uri_hash char(64) NOT NULL,
			verification_state varchar(12) NOT NULL DEFAULT 'observed',
			verified_at datetime DEFAULT NULL,
			first_observed_at datetime NOT NULL,
			last_observed_at datetime NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY identity_relation (identity_id, relation_type, target_uri_hash),
			KEY target_uri_hash (target_uri_hash),
			KEY verification_state (verification_state)
		) ENGINE=InnoDB {$charset};"
	);

	// DB v13 (DATA-MODEL §9.6.1): managed-actor authority. Who may operate a managed
	// Group / Service / Organization actor -- NOT follow, membership, or moderation
	// (those live in the Activity / social store). Active relations only: revoke is a
	// row delete, so an authority read is a plain existence/role check. The composite
	// primary key makes one (Account, typed principal) pair unique on its own.
	// DB v33 reuses this relation for personal Account access as well; the legacy
	// managed APIs retain their managed-only target semantics.
	$managers = axismundi_actors_managers_table();
	// Retain user_role for legacy user-leading queries; legacy_user is Account-leading.
	delete_option( 'ax_actors_principal_schema_version' );
	if ( ! axismundi_actors_upgrade_principal_relations( $managers ) ) {
		return;
	}
	dbDelta(
		"CREATE TABLE {$managers} (
			identity_id bigint(20) unsigned NOT NULL,
			principal_kind varchar(16) NOT NULL DEFAULT 'wp_user',
			principal_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned DEFAULT NULL,
			role varchar(8) NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (identity_id, principal_kind, principal_id),
			UNIQUE KEY legacy_user (identity_id, user_id),
			KEY principal_role (principal_kind, principal_id, role),
			KEY user_role (user_id, role)
		) ENGINE=InnoDB {$charset};"
	);

	// Remote snapshot + endpoint + key refresh spans these tables. Make the storage
	// engine contract explicit so START TRANSACTION is not merely decorative on an
	// older installation created under a different server default.
	$transactional_engines = true;
	foreach ( array( $identities, $actors, $addresses, $endpoints, $keys, $identity_relations, $profile_fields, $managers ) as $transactional_table ) {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed custom table name, schema inspection.
		$engine = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $transactional_table ) );
		if ( 'InnoDB' !== $engine ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off custom-table engine upgrade.
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ENGINE=InnoDB", $transactional_table ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- verify the one-off engine upgrade.
			$engine = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $transactional_table ) );
		}
		$transactional_engines = $transactional_engines && 'InnoDB' === $engine;
	}

	// dbDelta reliably ADDs columns but does NOT relax an existing NOT NULL to
	// nullable, so do that explicitly (idempotent — a no-op on a fresh install where
	// CREATE TABLE already made it nullable). Handle-less actors need a NULL handle.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off schema upgrade on a custom table.
	$wpdb->query( $wpdb->prepare( "ALTER TABLE %i MODIFY preferred_username varchar(191) DEFAULT NULL", $actors ) );

	// Backfill: any local actor that already carries a handle key predates the
	// immutability contract, so lock it (a handle key means it was assigned).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off upgrade backfill on a custom table.
	$wpdb->query( $wpdb->prepare( "UPDATE %i SET handle_locked_at = updated_at WHERE local_handle_key IS NOT NULL AND handle_locked_at IS NULL", $actors ) );

	// Existing local actors receive the site language as their scalar/map default,
	// but no translated text rows are synthesized from WP_User or site data.
	$site_language = function_exists( 'axismundi_actors_normalize_language_tag' )
		? axismundi_actors_normalize_language_tag( get_locale() )
		: str_replace( '_', '-', (string) get_locale() );
	if ( '' !== $site_language ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off schema upgrade backfill on a custom table.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET default_language = %s WHERE default_language IS NULL AND personal_owner_user_id IS NOT NULL", $actors, $site_language ) );
	}

	// Backfill: every local actor that already has a handle gets a `primary`
	// `local_handle` address row (the routing ledger). Idempotent — keyed on the
	// namespaced address hash.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off backfill on a custom table.
	$handled = (array) $wpdb->get_results( $wpdb->prepare( "SELECT identity_id, local_handle_key FROM %i WHERE local_handle_key IS NOT NULL", $actors ), ARRAY_A );
	foreach ( $handled as $row ) {
		axismundi_actors_record_handle_address( (int) $row['identity_id'], (string) $row['local_handle_key'], 'primary' );
	}

	// DB v7: copy legacy inbox/outbox columns and the richer payload snapshot into
	// the endpoint ledger. Drop the old columns only after every non-empty legacy
	// value can be read back from the new table. This makes the destructive part
	// fail closed and retryable.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema migration inspection.
	$legacy_columns = (array) $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $actors ) );
	$has_inbox      = in_array( 'inbox_uri', $legacy_columns, true );
	$has_outbox     = in_array( 'outbox_uri', $legacy_columns, true );
	$migrated       = true;
	if ( $has_inbox || $has_outbox ) {
		/*
		 * A column list cannot be a single %i -- the identifier would be
		 * backtick-quoted whole, commas included. One %i per column instead,
		 * with the run generated from the count so the two stay in step.
		 */
		$columns = array( 'identity_id', 'payload_json' );
		if ( $has_inbox ) {
			$columns[] = 'inbox_uri';
		}
		if ( $has_outbox ) {
			$columns[] = 'outbox_uri';
		}
		$select = implode( ', ', array_fill( 0, count( $columns ), '%i' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- generated %i run; every identifier is prepared.
		$legacy_rows = (array) $wpdb->get_results(
			$wpdb->prepare( "SELECT {$select} FROM %i", ...array_merge( $columns, array( $actors ) ) ),
			ARRAY_A
		);
		foreach ( $legacy_rows as $row ) {
			$payload = json_decode( (string) ( $row['payload_json'] ?? '' ), true );
			$map     = axismundi_actors_extract_endpoints_from_payload(
				is_array( $payload ) ? $payload : array(),
				array(
					'inbox'  => (string) ( $row['inbox_uri'] ?? '' ),
					'outbox' => (string) ( $row['outbox_uri'] ?? '' ),
				)
			);
			if ( ! axismundi_actors_write_endpoints( (int) $row['identity_id'], $map ) ) {
				$migrated = false;
				break;
			}
		}

		if ( $migrated ) {
			foreach ( $legacy_rows as $row ) {
				foreach ( array( 'inbox' => 'inbox_uri', 'outbox' => 'outbox_uri' ) as $type => $column ) {
					if ( ! array_key_exists( $column, $row ) || '' === trim( (string) $row[ $column ] ) ) {
						continue;
					}
					if ( trim( (string) $row[ $column ] ) !== axismundi_actors_get_endpoint( (int) $row['identity_id'], $type ) ) {
						$migrated = false;
						break 2;
					}
				}
			}
		}

		if ( $migrated ) {
			if ( $has_inbox ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- verified one-off schema migration.
				$migrated = false !== $wpdb->query( $wpdb->prepare( "ALTER TABLE %i DROP COLUMN inbox_uri", $actors ) );
			}
			if ( $migrated && $has_outbox ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- verified one-off schema migration.
				$migrated = false !== $wpdb->query( $wpdb->prepare( "ALTER TABLE %i DROP COLUMN outbox_uri", $actors ) );
			}
		}
	}

	// DB v10b: preserve identity claims already present in cached remote payloads.
	// The extractor lives in remote-discovery.php during normal plugin loads; repository-
	// only fixtures may install an empty schema without it.
	$relations_migrated = true;
	if ( function_exists( 'axismundi_actors_extract_identity_relations_from_payload' ) ) {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off custom-table backfill.
		$remote_rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT a.identity_id, a.payload_json, i.canonical_uri FROM %i a INNER JOIN %i i ON i.id = a.identity_id WHERE i.origin = 'remote' AND a.payload_json IS NOT NULL", $actors, $identities ), ARRAY_A );
		foreach ( $remote_rows as $row ) {
			$payload = json_decode( (string) $row['payload_json'], true );
			if ( ! is_array( $payload ) ) {
				continue;
			}
			$relations = axismundi_actors_extract_identity_relations_from_payload( $payload, (string) $row['canonical_uri'] );
			if ( ! axismundi_actors_write_identity_relations( (int) $row['identity_id'], $relations, (string) $row['canonical_uri'] ) ) {
				$relations_migrated = false;
				break;
			}
		}
	}

	// Only record the schema version once the new columns/tables/indexes actually
	// exist, so a failed upgrade retries next load rather than being marked done.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	$columns      = (array) $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $actors ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	$text_columns = (array) $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $texts ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	$text_indexes = (array) $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'identity_field_language'", $texts ) );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	$profile_field_indexes = (array) $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'identity_position'", $profile_fields ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	$profile_field_columns = (array) $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $profile_fields ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	/*
	 * Replace the global acct uniqueness with per-kind uniqueness.
	 *
	 * `dbDelta()` adds the column but will not drop an existing UNIQUE key, so the index swap is
	 * explicit. The backfill runs first: rows written before this migration carry no kind, and
	 * an index built over an empty kind would collapse every one of them onto a single slot.
	 */
	$address_columns = (array) $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $addresses ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	if ( in_array( 'actor_kind', $address_columns, true ) ) {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time backfill on a custom table.
		$wpdb->query( $wpdb->prepare( "UPDATE %i ad INNER JOIN %i ac ON ac.identity_id = ad.identity_id SET ad.actor_kind = ac.actor_type WHERE ad.actor_kind = ''", $addresses, $actors ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
		$legacy_unique = (array) $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'address_hash'", $addresses ) );
		if ( ! empty( $legacy_unique ) ) {
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i DROP INDEX address_hash", $addresses ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time index swap.
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
		$kind_unique = (array) $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'address_kind'", $addresses ) );
		if ( empty( $kind_unique ) ) {
			$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD UNIQUE KEY address_kind (address_hash, actor_kind)", $addresses ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time index swap.
		}
	}
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	$address_indexes = (array) $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'address_kind'", $addresses ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	$instance_indexes = (array) $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'host_hash'", $instances ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	$endpoint_identity_indexes = (array) $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'identity_endpoint'", $endpoints ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	$endpoint_hash_indexes = (array) $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'endpoint_uri_hash'", $endpoints ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	$asset_identity_indexes = (array) $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'identity_asset'", $asset_cache ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	$asset_content_indexes = (array) $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'content_processor'", $asset_cache ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	$asset_refresh_indexes = (array) $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'refresh_status'", $asset_cache ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	$key_uri_indexes = (array) $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'key_uri_hash'", $keys ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	$identity_relation_indexes = (array) $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'identity_relation'", $identity_relations ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	$fetch_state_columns = (array) $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $fetch_state ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- final legacy-column check.
	$final_actor_columns = (array) $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $actors ) );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	$manager_columns = (array) $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $managers ) );
	/*
	 * The name columns and the other-names table are checked like every other addition here: a
	 * migration that half-applied and still stamped the version is a site that reports itself current
	 * while the editor writing to those columns fails on every save.
	 */
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check.
	$person_names_dropped = $person_names !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $person_names ) );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	$alternate_name_columns = (array) $wpdb->get_col( $wpdb->prepare( "SHOW COLUMNS FROM %i", $alternate_names ) );
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema self-check on a custom table.
	$alternate_name_indexes = (array) $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'identity_kind_position'", $alternate_names ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- verify the additive account lookup index.
	$personal_owner_indexes = (array) $wpdb->get_col( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'personal_owner_user_id'", $actors ) );
	/*
	 * The old Profile languages screen stored one Person name as localized text. Promote that historical
	 * value once into `first_name`: rendering must not write data, and repeating this migration would
	 * resurrect a structured name a person deliberately removed later.
	 */
	if (
		in_array( 'avatar_attachment_id', $columns, true )
		&& in_array( 'header_attachment_id', $columns, true )
		&& in_array( 'default_language', $columns, true )
		&& in_array( 'published_at', $columns, true )
		&& in_array( 'manually_approves_followers', $columns, true )
		&& in_array( 'discoverable', $columns, true )
		&& in_array( 'indexable', $columns, true )
		&& in_array( 'follow_collections_visibility', $columns, true )
		&& in_array( 'followers_total', $columns, true )
		&& in_array( 'following_total', $columns, true )
		&& in_array( 'follow_counts_fetched_at', $columns, true )
		&& in_array( 'language_tag', $text_columns, true )
		&& in_array( 'value', $text_columns, true )
		&& ! empty( $text_indexes )
		&& ! empty( $profile_field_indexes )
		&& in_array( 'verification_status', $profile_field_columns, true )
		&& in_array( 'verified_at', $profile_field_columns, true )
		&& in_array( 'checked_at', $profile_field_columns, true )
		&& in_array( 'verification_error', $profile_field_columns, true )
		&& ! empty( $address_indexes )
		&& ! empty( $instance_indexes )
		&& ! empty( $endpoint_identity_indexes )
		&& ! empty( $endpoint_hash_indexes )
		&& ! empty( $asset_identity_indexes )
		&& ! empty( $asset_content_indexes )
		&& ! empty( $asset_refresh_indexes )
		&& ! empty( $key_uri_indexes )
		&& ! empty( $identity_relation_indexes )
		&& in_array( 'payload_hash', $fetch_state_columns, true )
		&& in_array( 'next_refresh_at', $fetch_state_columns, true )
		&& ! in_array( 'inbox_uri', $final_actor_columns, true )
		&& ! in_array( 'outbox_uri', $final_actor_columns, true )
		&& in_array( 'role', $manager_columns, true )
		&& in_array( 'user_id', $manager_columns, true )
		&& $transactional_engines
		&& $migrated
		&& $relations_migrated
		&& ! in_array( 'person_name_edited_at', $final_actor_columns, true )
		&& $profile !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $profile ) )
		&& $person_names_dropped
		&& $anniversaries !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $anniversaries ) )
		&& in_array( 'name_kind', $alternate_name_columns, true )
		&& in_array( 'value', $alternate_name_columns, true )
		&& ! empty( $alternate_name_indexes )
		&& in_array( 'personal_owner_user_id', $columns, true )
		&& ! empty( $personal_owner_indexes )
		&& axismundi_actors_principal_relation_schema_valid( $managers )
		&& axismundi_actors_migrate_transport_bindings()
		&& axismundi_actors_upgrade_account_cardinality( $actors )
		&& axismundi_actors_install_signing_keys()
		&& axismundi_actors_migrate_deletion_cleanup()
	) {
		update_option( 'ax_actors_principal_schema_version', AXISMUNDI_ACTORS_PRINCIPAL_SCHEMA_VERSION, false );
		if ( axismundi_actors_migrate_account_access() ) {
			if ( axismundi_actors_migrate_body() && axismundi_actors_upgrade_actor_author() ) { update_option( 'ax_actors_db_version', AXISMUNDI_ACTORS_DB_VERSION, false ); }
		}
	}
}

/**
 * Read-only compact Actor body. Raw JSON evidence is deliberately not hydrated.
 */
final class Axismundi_Actor {

	/** @var array<string,mixed> Joined identity + actor row. */
	private array $row;

	/** @param array<string,mixed> $row Joined row. */
	private function __construct( array $row ) {
		$this->row = $row;
	}

	/**
	 * @param array<string,mixed> $row Joined identity + actor row.
	 * @return self
	 */
	public static function from_row( array $row ) : self {
		return new self( $row );
	}

	public function get_identity_id() : int {
		return (int) $this->row['id'];
	}

	public function get_uuid() : string {
		return (string) $this->row['uuid'];
	}

	public function get_host() : string {
		return (string) ( $this->row['host'] ?? '' );
	}

	public function get_icon_uri() : string {
		if ( axismundi_actors_is_system_actor( $this ) ) { return (string) get_site_icon_url( 512 ); }
		return (string) ( $this->row['icon_uri'] ?? '' );
	}

	public function get_image_uri() : string {
		return (string) ( $this->row['image_uri'] ?? '' );
	}

	public function get_uri() : string {
		return (string) $this->row['canonical_uri'];
	}

	public function get_preferred_username() : string {
		return (string) ( $this->row['preferred_username'] ?? '' );
	}

	public function is_handle_locked() : bool {
		return ! empty( $this->row['handle_locked_at'] );
	}

	public function get_avatar_attachment_id() : int {
		if ( axismundi_actors_is_system_actor( $this ) ) { return (int) get_option( 'site_icon', 0 ); }
		return (int) ( $this->row['avatar_attachment_id'] ?? 0 );
	}

	public function get_header_attachment_id() : int {
		return (int) ( $this->row['header_attachment_id'] ?? 0 );
	}

	public function get_default_language() : string {
		$language = (string) ( $this->row['default_language'] ?? '' );
		return function_exists( 'axismundi_actors_normalize_language_tag' )
			? axismundi_actors_normalize_language_tag( $language )
			: $language;
	}

	/** @return string ISO/mysql published datetime, or '' if unreported. */
	public function get_published_at() : string {
		return (string) ( $this->row['published_at'] ?? '' );
	}

	/**
	 * A DB v8 policy axis as a tri-state: null (unreported) vs true/false.
	 *
	 * @param string $axis manually_approves_followers | discoverable | indexable.
	 * @return bool|null
	 */
	public function get_policy_flag( string $axis ) : ?bool {
		if ( ! array_key_exists( $axis, $this->row ) || null === $this->row[ $axis ] ) {
			return null;
		}
		return (bool) (int) $this->row[ $axis ];
	}

	/**
	 * Two vocabularies share this column, and `is_local()` decides which one applies.
	 *
	 * For a LOCAL Actor it is our own disclosure policy: `public`, `count-only`, or
	 * `private`, with `null` meaning "never set" and reading as `public`
	 * ({@see axismundi_actors_follow_collections_policy()}).
	 *
	 * For a REMOTE Actor it is whatever that server reported about itself --
	 * `public|followers|private` per {@see axismundi_actors_normalize_policy_fields()} --
	 * and `null` means unreported, not permitted. Never route a local decision through a
	 * remote value or the reverse; the strings overlap but the meanings do not.
	 *
	 * @return string|null
	 */
	public function get_follow_collections_visibility() : ?string {
		$value = $this->row['follow_collections_visibility'] ?? null;
		return null !== $value && '' !== $value ? (string) $value : null;
	}

	/**
	 * Cached `totalItems` from a remote Actor's own Follow collection.
	 *
	 * Null is "we do not know" -- never fetched, unreachable, or a server that omits the
	 * count -- and callers must render that as absence rather than as zero. A remote
	 * account with hidden counts and one with 0 followers are different claims.
	 *
	 * @param string $kind followers|following.
	 * @return int|null
	 */
	public function get_remote_follow_total( string $kind ) : ?int {
		$column = 'following' === $kind ? 'following_total' : 'followers_total';
		$value  = $this->row[ $column ] ?? null;
		return null === $value || '' === $value ? null : max( 0, (int) $value );
	}

	/** @return string UTC datetime of the last Follow-count fetch, '' if never. */
	public function get_follow_counts_fetched_at() : string {
		return (string) ( $this->row['follow_counts_fetched_at'] ?? '' );
	}

	public function get_profile_url() : string {
		if ( $this->is_local() ) {
			$handle = $this->get_preferred_username();
			if ( '' === $handle ) {
				return ''; // A handle-less (not-yet-registered) local actor has no /@ alias.
			}
			/*
			 * A Group is addressed under its own namespace, because a handle does not identify an
			 * Actor across the fediverse: a Person and a Community may share one on the same host.
			 * Keeping both in `/@handle` would mean two Actors competing for one address, which is
			 * decided by whichever was cached first — an answer that differs from site to site.
			 */
			$prefix = 'Group' === $this->get_type() ? '/group/@' : '/@';
			if ( ! get_option( 'permalink_structure' ) ) {
				$query = array( 'ax_actor_handle' => $handle );
				if ( 'Group' === $this->get_type() ) {
					$query['ax_actor_kind'] = 'Group';
				}
				return add_query_arg( $query, home_url( '/' ) );
			}
			return home_url( $prefix . rawurlencode( $handle ) );
		}
		return (string) ( $this->row['profile_url'] ?? '' );
	}

	/** Legacy single-Actor WP compatibility link; transport provenance and Account access are separate. */
	public function get_local_user_id() : ?int {
		return null !== $this->row['local_user_id'] ? (int) $this->row['local_user_id'] : null;
	}

	/** Personal attribution, not a manager's owner role or an upstream WP-user binding. */
	public function get_actor_author() : ?int {
		$value = $this->row['actor_author'] ?? null;
		return null === $value ? null : (int) $value;
	}

	/** Temporary source for legacy operating and routing policy, not current attribution. */
	public function get_legacy_personal_owner() : ?int {
		$value = (int) ( $this->row['personal_owner_user_id'] ?? 0 );
		return $value > 0 ? $value : null;
	}

	public function get_type() : string {
		return (string) $this->row['actor_type'];
	}

	public function get_scope() : ?string {
		// Deprecated presentation adapter; authorization must never consume this label.
		if ( ! $this->is_local() ) { return null; }
		return $this->get_legacy_personal_owner() ? 'user' : ( $this->has_principals() ? 'managed' : null );
	}

	public function get_status() : string {
		return (string) $this->row['status'];
	}

	public function is_local() : bool {
		return 'local' === (string) $this->row['origin'];
	}

	/** A managed actor (Group/Service/Organization) administered via wp_ax_actor_managers, not a WP user. */
	public function is_managed() : bool {
		// Retired Note clients still consume this display label; never authorize with it.
		return $this->is_local()
			&& null === $this->get_legacy_personal_owner() && $this->has_principals();
	}

	/** Relationship existence, not proof of the requesting principal's authority. */
	public function has_principals() : bool {
		if ( ! $this->is_local() ) { return false; }
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE identity_id = %d LIMIT 1', axismundi_actors_managers_table(), $this->get_identity_id() ) );
	}

	public function get_display_name( bool $allow_fallback = true ) : string {
		if ( axismundi_actors_is_system_actor( $this ) ) {
			return (string) get_bloginfo( 'name' );
		}
		/*
		 * What this Actor is called, when it has been given a name of its own.
		 *
		 * The column is written by exactly two things: a local Actor's profile being saved, and a remote
		 * Actor being fetched. So a stored value is always somebody's decision about this Actor, and it
		 * has to win over the WordPress account underneath -- reading the account live would mean
		 * editing a byline silently renames a federated identity, which is the boundary this whole
		 * model exists to draw.
		 */
		$stored = trim( (string) ( $this->row['display_name'] ?? '' ) );
		if ( '' !== $stored ) {
			return $stored;
		}
		if ( ! $allow_fallback ) {
			return '';
		}
		// Nobody has named it yet, so the account still answers -- as a fallback, not as a source.
		$uid = $this->get_local_user_id();
		if ( $this->is_local() && $uid ) {
			$name = (string) get_the_author_meta( 'display_name', $uid );
			return '' !== $name ? $name : (string) get_the_author_meta( 'user_login', $uid );
		}
		return $this->get_preferred_username();
	}
}

/**
 * Whether a string is a valid LOCAL actor handle. The rule is stricter than
 * ActivityPub `preferredUsername` (which has no character rule) on purpose: local
 * handles must survive naive `@\w+` mention parsers on other servers. So lowercase
 * letters, digits, and underscores only (never hyphens or dots — `@kim-jiwoon`
 * would be split to `@kim`), 1–30 chars, no leading/trailing underscore. See
 * docs/DATA-MODEL.md §6 (mention-interop policy).
 *
 * @param string $key Candidate handle.
 * @return bool
 */
function axismundi_actors_is_valid_handle( string $key ) : bool {
	return 1 === preg_match( '/^[a-z0-9](?:[a-z0-9_]{0,28}[a-z0-9])?$/', $key );
}

/**
 * Turn arbitrary text into a *suggested* handle (candidate stage only). Lowercase,
 * fold hyphens/dots/spaces/other to underscore, collapse and trim underscores, cap
 * at 30. Returns '' if nothing valid remains. This transform never runs at final
 * registration — the handle is immutable, so `register_handle()` validates without
 * silently changing what the user confirmed.
 *
 * @param string $raw Raw input.
 * @return string
 */
function axismundi_actors_suggest_handle( string $raw ) : string {
	$key = strtolower( remove_accents( $raw ) );
	$key = (string) preg_replace( '/[^a-z0-9_]+/', '_', $key );
	$key = (string) preg_replace( '/_+/', '_', $key );
	$key = trim( $key, '_' );
	$key = trim( substr( $key, 0, 30 ), '_' );
	return axismundi_actors_is_valid_handle( $key ) ? $key : '';
}

/**
 * Handles that would shadow routing or a reserved actor.
 *
 * @param string $key Normalized handle.
 * @return bool
 */
function axismundi_actors_is_reserved_handle( string $key ) : bool {
	$reserved = array( 'actors', 'ap', 'author', 'media', 'notes', 'feed', 'admin', 'login', 'wp', 'wp_admin', 'wp_json', 'wp_login' );
	return in_array( $key, $reserved, true );
}

/**
 * A local handle key not already taken (or reserved), suffixing on collision with an
 * underscore (never a hyphen — see the handle rule).
 *
 * @param string $base Desired handle.
 * @return string
 */
function axismundi_actors_unique_local_handle( string $base ) : string {
	$key = axismundi_actors_suggest_handle( $base );
	if ( '' === $key || axismundi_actors_is_reserved_handle( $key ) ) {
		$key = 'actor';
	}
	$candidate = $key;
	$i         = 2;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table existence probe.
	while ( axismundi_actors_get_by_handle( $candidate ) || axismundi_actors_handle_owner( $candidate ) ) {
		$candidate = substr( $key, 0, 27 ) . '_' . $i;
		++$i;
	}
	return $candidate;
}

/**
 * Create a local actor (identity + actor rows) in one transaction. Remote actors
 * are a later phase; this path always sets origin=local and a local_handle_key.
 *
 * @param array<string,mixed> $args actor_type, personal_owner_user_id, preferred_username, local_user_id.
 * @return Axismundi_Actor|WP_Error
 */
function axismundi_actors_create_local( array $args ) {
	if ( array_key_exists( 'actor_scope', $args ) ) {
		return new WP_Error( 'ax_actors_scope_retired', 'Actor scope is retired; specify ownership and principal relations explicitly.' );
	}
	if ( '1' !== get_option( 'ax_actors_body_version' ) ) { return new WP_Error( 'ax_actors_body_pending', 'The Actor body migration must finish before creation.' ); }
	global $wpdb;
	if ( AXISMUNDI_ACTORS_DB_VERSION !== (string) get_option( 'ax_actors_db_version', '' ) ) {
		return new WP_Error( 'ax_actors_schema_pending', 'Account schema migration must complete before creation.' );
	}
	$type  = (string) ( $args['actor_type'] ?? 'Person' );
	$profile_check = axismundi_actors_validate_group_profile( $type, $args );
	if ( is_wp_error( $profile_check ) ) { return $profile_check; }
	$status = (string) ( $args['status'] ?? 'public' );
	if ( ! in_array( $status, array( 'public', 'disabled' ), true ) ) {
		return new WP_Error( 'ax_actors_actor_status', __( 'New Actors must be public or disabled.', 'axismundi-actors' ) );
	}
	$uid   = isset( $args['local_user_id'] ) ? (int) $args['local_user_id'] : null;
	$route_user = $uid > 0 && ! axismundi_actors_get_transport_actor_for_user( $uid ) ? $uid : null;
	$author = $args['actor_author'] ?? $args['personal_owner_user_id'] ?? null;
	$personal_owner = null !== $author ? (int) $author : null;
	if ( null !== $personal_owner && ( $personal_owner <= 0 || ! get_userdata( $personal_owner ) ) ) {
		return new WP_Error( 'ax_actors_account_owner', __( 'A personal account requires a valid user.', 'axismundi-actors' ) );
	}
	$initial_owner = isset( $args['initial_owner_user_id'] ) ? (int) $args['initial_owner_user_id'] : $personal_owner;
	if ( null !== $initial_owner && ( $initial_owner <= 0 || ! get_userdata( $initial_owner )
		|| ( null !== $personal_owner && $initial_owner !== $personal_owner ) ) ) {
		return new WP_Error( 'ax_actors_account_owner', __( 'The initial operating owner is invalid.', 'axismundi-actors' ) );
	}

	$uuid   = wp_generate_uuid4();
	$uri    = axismundi_ap_rest_url( '/actors/' . $uuid );
	$hash   = hash( 'sha256', $uri );
	$now    = current_time( 'mysql', true );
	/*
	 * A personally owned Account starts in the language its owner selected for WordPress. This is a seed,
	 * not a live binding: changing the dashboard language later does not rewrite an Actor's published
	 * primary profile language. Accounts without a personal owner start at the site locale.
	 */
	$locale_user = $personal_owner ?? $uid;
	$locale = $locale_user > 0 ? get_user_locale( $locale_user ) : get_locale();
	$language = function_exists( 'axismundi_actors_normalize_language_tag' )
		? axismundi_actors_normalize_language_tag( $locale )
		: str_replace( '_', '-', (string) $locale );

	// A handle is OPTIONAL at creation. When one is given (e.g. the site actor
	// seed) it is uniquified, stored as the alias == routing key, and locked. A
	// user Person is created handle-less; the handle is registered once, later, at
	// account activation and is then immutable (docs/DATA-MODEL §6, PHASES 2.1).
	$provided = trim( (string) ( $args['preferred_username'] ?? '' ) );
	if ( '' !== $provided ) {
		$handle_key   = axismundi_actors_unique_local_handle( $provided );
		$username     = $handle_key;
		$handle_locked = $now;
	} else {
		$handle_key    = null;
		$username      = null;
		$handle_locked = null;
	}

	$signing_pair = axismundi_actors_generate_signing_key();
	if ( is_wp_error( $signing_pair ) ) { return $signing_pair; }
	if ( false === $wpdb->query( 'START TRANSACTION' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- account creation must not run without its transaction.
		return new WP_Error( 'ax_actors_account_transaction', __( 'Could not start account creation.', 'axismundi-actors' ) );
	}

	$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		axismundi_actors_identities_table(),
		array(
			'uuid'               => $uuid,
			'canonical_uri'      => $uri,
			'canonical_uri_hash' => $hash,
			'actor_type'         => $type,
			'origin'             => 'local',
			'status'             => $status,
			'created_at'         => $now,
			'updated_at'         => $now,
		),
		array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
	);
	if ( false === $ok ) {
		$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return new WP_Error( 'ax_actors_identity_insert', __( 'Could not create the identity.', 'axismundi-actors' ) );
	}
	$identity_id = (int) $wpdb->insert_id;

	$ok = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		axismundi_actors_actors_table(),
		array(
			'identity_id'        => $identity_id,
			'actor_type'         => $type,
			'preferred_username' => $username,
			'local_handle_key'   => $handle_key,
			'handle_locked_at'   => $handle_locked,
			'local_user_id'      => $uid,
			'transport_kind'     => 'actor',
			'transport_user_id'  => $route_user,
			'personal_owner_user_id' => $personal_owner,
			'actor_author' => $personal_owner,
			'display_name'       => isset( $args['display_name'] ) ? sanitize_text_field( (string) $args['display_name'] ) : null,
			'default_language'   => '' !== $language ? $language : null,
			'host'               => axismundi_actors_body_summary( $uri )['host'],
			'created_at'         => $now,
			'updated_at'         => $now,
		),
		array( 'id' => $identity_id )
	);
	if ( false === $ok ) {
		$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return new WP_Error( 'ax_actors_actor_insert', __( 'Could not create the actor.', 'axismundi-actors' ) );
	}

	if ( array_key_exists( 'federation_profile', $args ) && false === $wpdb->insert(
		axismundi_actors_meta_table(),
		array( 'actor_id' => $identity_id, 'meta_key' => 'policy:federation_profile', 'meta_value' => $args['federation_profile'] )
	) ) {
		$wpdb->query( 'ROLLBACK' );
		return new WP_Error( 'ax_actors_profile_write', 'Could not store the Group federation profile.' );
	}
	if ( null !== $initial_owner && is_wp_error( axismundi_actors_seed_account_owner( $identity_id, $initial_owner ) ) ) {
		$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- account and initial access are atomic.
		return new WP_Error( 'ax_actors_account_access', __( 'Could not create the personal account access relation.', 'axismundi-actors' ) );
	}
	if ( ! axismundi_actors_store_signing_key( $identity_id, $signing_pair ) ) {
		$wpdb->query( 'ROLLBACK' );
		return new WP_Error( 'ax_actors_account_key', 'Could not store the Account signing key.' );
	}
	if ( false === $wpdb->query( 'COMMIT' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- commit account identity and access together.
		$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- failed commit cleanup.
		return new WP_Error( 'ax_actors_account_commit', __( 'Could not commit the account identity.', 'axismundi-actors' ) );
	}
	$actor = axismundi_actors_get_by_uuid( $uuid );
	if ( $actor instanceof Axismundi_Actor ) { do_action( 'axismundi_actors_local_actor_created', $actor ); }
	/*
	 * A handle locked here is as registered as one locked by `register_handle()`, and anything that
	 * reserves an address from a handle -- a Calendar, a feed -- has to hear about both. A managed
	 * Group is created with its handle already set, so listening only to the other path would have
	 * meant Person actors got those addresses and Organizations silently did not.
	 */
	if ( '' !== (string) $handle_key && $actor instanceof Axismundi_Actor ) {
		do_action( 'axismundi_actors_handle_registered', $actor->get_identity_id(), (string) $handle_key );
	}
	return $actor;
}

/**
 * Hydrate one Actor from its indexed body; accept historical SQL aliases.
 *
 * @param string $where   Prepared WHERE (without the keyword).
 * @param mixed  ...$args  Prepare args.
 * @return Axismundi_Actor|null
 */
function axismundi_actors_query_one( string $where, ...$args ) : ?Axismundi_Actor {
	global $wpdb;
	$actors     = axismundi_actors_actors_table();
	if ( '1' !== get_option( 'ax_actors_body_version' ) ) {
		$identities = axismundi_actors_identities_table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT i.*,a.* FROM %i i INNER JOIN %i a ON a.identity_id=i.id WHERE {$where} LIMIT 1", $identities, $actors, ...$args ), ARRAY_A );
		return $row ? Axismundi_Actor::from_row( $row ) : null;
	}
	// Clauses are caller-fixed SQL; URI/ID values remain prepared arguments.
	$where = preg_replace( '/\b(?:i|a)\./', 'r.', $where );
	$sql = "SELECT r.* FROM %i r WHERE r.identity_id=r.id AND ({$where}) LIMIT 1";
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- caller-fixed clause; the tables and every argument are prepared.
	$row = $wpdb->get_row( $wpdb->prepare( $sql, $actors, ...$args ), ARRAY_A );
	return $row ? Axismundi_Actor::from_row( $row ) : null;
}

/**
 * Reduce a web address to the form two spellings of the same page share.
 *
 * Lowercased scheme and host, a default port dropped, one trailing slash gone -- and the query
 * kept, because a plain-permalink profile lives entirely in its query string.
 *
 * This is a comparison form and not a canonical one: it says whether two addresses are the same
 * address, and nothing about which of them anybody should be handed.
 *
 * @param string $url Candidate address.
 * @return string Empty when the candidate is not an absolute web address.
 */
function axismundi_actors_normalize_web_url( string $url ) : string {
	$parts  = wp_parse_url( $url );
	$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
	$host   = strtolower( (string) ( $parts['host'] ?? '' ) );
	if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host ) {
		return '';
	}
	$port      = isset( $parts['port'] ) ? (int) $parts['port'] : 0;
	$authority = $host . ( $port > 0 && ! ( ( 'http' === $scheme && 80 === $port ) || ( 'https' === $scheme && 443 === $port ) ) ? ':' . $port : '' );
	$path      = '/' . ltrim( (string) ( $parts['path'] ?? '' ), '/' );
	if ( '/' !== $path ) {
		$path = untrailingslashit( $path );
	}
	return $scheme . '://' . $authority . $path . ( isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '' );
}

/**
 * Resolve one Actor from the human-readable profile address it is reached at.
 *
 * The page somebody opens, which is a different string from the Actor's canonical id and often the
 * only one they ever see: `https://mastodon.social/@alice` rather than the id underneath it. A
 * caller holding an address a person wrote down has this and not the id.
 *
 * A lookup and only a lookup. Nothing here discovers, fetches, or refreshes a cache: an address
 * arriving from outside must never be able to make this server go knocking, and an Actor this site
 * has not already cached simply is not here.
 *
 * Locally the profile address is derived from the handle rather than stored, so a local address is
 * read for the handle it contains and the Actor found is then asked for its own address back. That
 * confirmation is what makes the answer safe: whatever this reads out of a URL, only an Actor that
 * answers with the same address is returned.
 *
 * Two Actors matching means no answer, on the same ground as an acct shared by a Person and a
 * Group: `first cached` is not an identity, and differs from site to site.
 *
 * @param string $url Profile address.
 * @return Axismundi_Actor|null
 */
function axismundi_actors_get_by_profile_url( string $url ) : ?Axismundi_Actor {
	$wanted = axismundi_actors_normalize_web_url( $url );
	if ( '' === $wanted ) {
		return null;
	}
	static $memo = array();
	if ( array_key_exists( $wanted, $memo ) ) {
		return $memo[ $wanted ];
	}
	$found = axismundi_actors_local_actor_at_url( $wanted ) ?? axismundi_actors_remote_actor_at_url( $wanted );
	/*
	 * Whatever route found it, the Actor has to agree that this is where it lives. A handle read out
	 * of a path is a guess until the Actor says the same thing back.
	 */
	if ( $found instanceof Axismundi_Actor && $wanted !== axismundi_actors_normalize_web_url( $found->get_profile_url() ) ) {
		$found = null;
	}
	$memo[ $wanted ] = $found;
	return $found;
}

/**
 * The local Actor a profile address on this site names, by the handle the address carries.
 *
 * @param string $wanted Normalized address.
 * @return Axismundi_Actor|null
 */
function axismundi_actors_local_actor_at_url( string $wanted ) : ?Axismundi_Actor {
	$here = (string) wp_parse_url( axismundi_actors_normalize_web_url( home_url( '/' ) ), PHP_URL_HOST );
	if ( '' === $here || strtolower( (string) wp_parse_url( $wanted, PHP_URL_HOST ) ) !== strtolower( $here ) ) {
		return null;
	}
	// Pretty: `/@handle`, or `/group/@handle` where a Group keeps its own namespace.
	$path   = rawurldecode( (string) wp_parse_url( $wanted, PHP_URL_PATH ) );
	$handle = '';
	if ( 1 === preg_match( '#(?:^|/)(?:group/)?@([^/]+)$#', $path, $matched ) ) {
		$handle = $matched[1];
	} else {
		// Plain permalinks put the whole profile in the query string.
		$query = array();
		wp_parse_str( (string) wp_parse_url( $wanted, PHP_URL_QUERY ), $query );
		$handle = (string) ( $query['ax_actor_handle'] ?? '' );
	}
	return '' !== $handle ? axismundi_actors_get_by_handle( $handle ) : null;
}

/**
 * The cached remote Actor whose stored profile address is this one.
 *
 * Matched as stored rather than by a scan of near-misses: a cached address written in some other
 * spelling is a miss here, and a miss costs a caller the answer it hoped for -- never somebody
 * else's Actor, which is the only outcome worth avoiding.
 *
 * @param string $wanted Normalized address.
 * @return Axismundi_Actor|null
 */
function axismundi_actors_remote_actor_at_url( string $wanted ) : ?Axismundi_Actor {
	global $wpdb;
	$identities = axismundi_actors_identities_table();
	$actors     = axismundi_actors_actors_table();
	$variants   = array_values( array_unique( array( $wanted, $wanted . '/' ) ) );
	$slots      = implode( ', ', array_fill( 0, count( $variants ), '%s' ) );
	$ids        = (array) $wpdb->get_col(
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table names are ours; every value is prepared and the placeholders are generated from a counted array.
		$wpdb->prepare(
			/*
			 * `$slots` stays interpolated: it is a generated run of "%s, %s"
			 * sized to the variant list, neither a value nor an identifier, so
			 * no placeholder can carry it. It is built from a count, never from
			 * input. The tables are %i and every value is prepared.
			 */
			"SELECT DISTINCT i.id FROM %i i INNER JOIN %i a ON a.identity_id = i.id WHERE i.origin = %s AND a.profile_url IN ({$slots}) LIMIT 2",
			$identities,
			$actors,
			'remote',
			...$variants
		)
	);
	return 1 === count( $ids ) ? axismundi_actors_get_by_identity( (int) $ids[0] ) : null;
}

/**
 * @param string $uuid Identity UUID.
 * @return Axismundi_Actor|null
 */
function axismundi_actors_get_by_uuid( string $uuid ) : ?Axismundi_Actor {
	return axismundi_actors_query_one( 'i.uuid = %s', $uuid );
}

/**
 * @param string $uri Canonical URI.
 * @return Axismundi_Actor|null
 */
function axismundi_actors_get_by_uri( string $uri ) : ?Axismundi_Actor {
	$uri = trim( $uri );
	return '' !== $uri
		? axismundi_actors_query_one( 'i.canonical_uri_hash = %s AND i.canonical_uri = %s', hash( 'sha256', $uri ), $uri )
		: null;
}

/**
 * Resolve cached Actors and their delivery endpoints in two bounded reads.
 *
 * This is deliberately an Actors read API: callers need the Actor's local,
 * status, and endpoint facts together, but must not reach into identity or
 * endpoint tables themselves. Exact URI/hash pairs preserve the single-Actor
 * lookup's collision check while avoiding one query per delivery candidate.
 *
 * @param string[] $uris Canonical Actor URIs.
 * @return array<string,array{actor:Axismundi_Actor,endpoints:array<string,string>}>
 */
function axismundi_actors_get_delivery_endpoints( array $uris ) : array {
	global $wpdb;
	$uris = array_values( array_unique( array_filter( array_map( static fn( $uri ) : string => trim( (string) $uri ), $uris ) ) ) );
	if ( empty( $uris ) ) {
		return array();
	}

	$actors     = axismundi_actors_actors_table();
	$conditions = array();
	$args       = array( $actors );
	foreach ( $uris as $uri ) {
		$conditions[] = '(i.canonical_uri_hash = %s AND i.canonical_uri = %s)';
		$args[]       = hash( 'sha256', $uri );
		$args[]       = $uri;
	}
	$sql = 'SELECT i.* FROM %i i WHERE ' . implode( ' OR ', $conditions );
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- generated predicates carry only prepared URI/hash pairs; table names are bound.
	$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );
	if ( empty( $rows ) ) {
		return array();
	}

	$resolved     = array();
	$identity_ids = array();
	foreach ( $rows as $row ) {
		$actor = Axismundi_Actor::from_row( $row );
		$resolved[ $actor->get_uri() ] = array( 'actor' => $actor, 'endpoints' => array() );
		$identity_ids[]                 = $actor->get_identity_id();
	}
	$identity_ids = array_values( array_unique( $identity_ids ) );
	$slots        = implode( ', ', array_fill( 0, count( $identity_ids ), '%d' ) );
	$endpoints    = axismundi_actors_endpoints_table();
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- generated placeholders derive only from the bounded identity-id count; table and values are prepared.
	$endpoint_rows = (array) $wpdb->get_results(
		$wpdb->prepare(
			"SELECT identity_id, endpoint_type, endpoint_uri FROM %i WHERE identity_id IN ({$slots}) AND endpoint_type IN (%s, %s)",
			...array_merge( array( $endpoints ), $identity_ids, array( 'inbox', 'shared_inbox' ) )
		),
		ARRAY_A
	);
	$uri_by_identity = array();
	foreach ( $resolved as $uri => $entry ) {
		$uri_by_identity[ $entry['actor']->get_identity_id() ] = $uri;
	}
	foreach ( $endpoint_rows as $row ) {
		$uri = $uri_by_identity[ (int) $row['identity_id'] ] ?? '';
		if ( '' !== $uri ) {
			$resolved[ $uri ]['endpoints'][ (string) $row['endpoint_type'] ] = (string) $row['endpoint_uri'];
		}
	}
	return $resolved;
}

/**
 * Resolve one local actor by its mutable human handle.
 *
 * Remote preferred usernames are intentionally excluded: they are not locally
 * unique and remain addressable only by their canonical remote URI.
 *
 * @param string $handle Human handle.
 * @return Axismundi_Actor|null
 */
function axismundi_actors_get_by_handle( string $handle ) : ?Axismundi_Actor {
	$key = strtolower( trim( $handle ) );
	return '' !== $key
		? axismundi_actors_query_one( 'a.local_handle_key = %s AND i.origin = %s AND i.status <> %s', $key, 'local', 'tombstone' )
		: null;
}

/**
 * Resolve one cached remote Actor by an exact, previously WebFinger-verified acct.
 *
 * This is deliberately a lookup only: a public profile route must never use an
 * incoming URL to trigger remote discovery or network I/O.
 *
 * @param string $acct Bare or `@`-prefixed acct address.
 * @return Axismundi_Actor|null
 */
function axismundi_actors_get_by_remote_acct( string $acct, string $kind = '' ) : ?Axismundi_Actor {
	$acct = strtolower( ltrim( trim( $acct ), '@' ) );
	if ( '' === $acct || ! str_contains( $acct, '@' ) ) {
		return null;
	}
	$addresses = axismundi_actors_addresses_table();
	$hash      = axismundi_actors_address_hash( 'acct', $acct );
	/*
	 * An acct alone no longer identifies an Actor: a Person and a Group may share one. A caller
	 * that knows which it wants says so; a caller that does not gets nothing rather than
	 * whichever row the database happened to return first, because "first" here means "cached
	 * first", which differs from site to site and is not an answer.
	 */
	if ( '' === $kind ) {
		return null;
	}
	return axismundi_actors_query_one(
		'i.origin = %s AND EXISTS (SELECT 1 FROM %i ad WHERE ad.identity_id = i.id AND ad.address_type = %s AND ad.address_hash = %s AND ad.actor_kind = %s AND ad.status = %s)',
		'remote',
		$addresses,
		'acct',
		$hash,
		$kind,
		'primary'
	);
}

/**
 * Every cached remote Actor holding one acct, whatever their kind.
 *
 * For the callers that genuinely have to disambiguate — a routing layer deciding which surface a
 * handle belongs to, an admin screen showing what a host has sent us.
 *
 * @param string $acct Bare or `@`-prefixed acct address.
 * @return Axismundi_Actor[]
 */
function axismundi_actors_get_all_by_remote_acct( string $acct ) : array {
	$acct = strtolower( ltrim( trim( $acct ), '@' ) );
	if ( '' === $acct || ! str_contains( $acct, '@' ) ) {
		return array();
	}
	$found = array();
	foreach ( axismundi_actors_kinds() as $kind ) {
		$actor = axismundi_actors_get_by_remote_acct( $acct, $kind );
		if ( $actor instanceof Axismundi_Actor ) {
			$found[] = $actor;
		}
	}
	return $found;
}

/** The Actor types this site stores addresses for. */
function axismundi_actors_kinds() : array {
	return array( 'Person', 'Group', 'Organization', 'Application', 'Service' );
}

/**
 * Resolve only the legacy single-Actor binding. Use account/workspace APIs for all accessible identities.
 *
 * @param int $user_id WP user ID.
 * @return Axismundi_Actor|null
 */
function axismundi_actors_get_for_user( int $user_id ) : ?Axismundi_Actor {
	return axismundi_actors_get_transport_actor_for_user( $user_id );
}

/**
 * Recent cached remote actors for administration.
 *
 * @param int    $limit  Maximum rows.
 * @param int    $offset Result offset.
 * @param string $search Optional username, display name, or canonical URI search.
 * @return Axismundi_Actor[]
 */
function axismundi_actors_get_remote_actors( int $limit = 50, int $offset = 0, string $search = '' ) : array {
	global $wpdb;
	$limit      = max( 1, min( 200, $limit ) );
	$offset     = max( 0, $offset );
	$search     = trim( $search );
	$identities = axismundi_actors_identities_table();
	$actors     = axismundi_actors_actors_table();
	$addresses  = axismundi_actors_addresses_table();
	if ( '' !== $search ) {
		$like = '%' . $wpdb->esc_like( ltrim( $search, '@' ) ) . '%';
		$sql  = $wpdb->prepare(
			"SELECT i.*, a.* FROM %i i INNER JOIN %i a ON a.identity_id = i.id WHERE i.origin = 'remote' AND (a.preferred_username LIKE %s OR a.display_name LIKE %s OR i.canonical_uri LIKE %s OR EXISTS (SELECT 1 FROM %i ad WHERE ad.identity_id = i.id AND ad.address LIKE %s)) ORDER BY i.updated_at DESC LIMIT %d OFFSET %d",
			$identities,
			$actors,
			$like,
			$like,
			$like,
			$addresses,
			$like,
			$limit,
			$offset
		);
	} else {
		$sql = $wpdb->prepare( "SELECT i.*, a.* FROM %i i INNER JOIN %i a ON a.identity_id = i.id WHERE i.origin = 'remote' ORDER BY i.updated_at DESC LIMIT %d OFFSET %d", $identities, $actors, $limit, $offset );
	}
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed custom table names; values, limit, and offset prepared above.
	$rows = (array) $wpdb->get_results( $sql, ARRAY_A );
	return array_map( static fn( array $row ) : Axismundi_Actor => Axismundi_Actor::from_row( $row ), $rows );
}

/** Count cached remote Actors for administration pagination. */
function axismundi_actors_count_remote_actors( string $search = '' ) : int {
	global $wpdb;
	$search     = trim( $search );
	$identities = axismundi_actors_identities_table();
	$actors     = axismundi_actors_actors_table();
	$addresses  = axismundi_actors_addresses_table();
	if ( '' !== $search ) {
		$like = '%' . $wpdb->esc_like( ltrim( $search, '@' ) ) . '%';
		$sql  = $wpdb->prepare(
			"SELECT COUNT(*) FROM %i i INNER JOIN %i a ON a.identity_id = i.id WHERE i.origin = 'remote' AND (a.preferred_username LIKE %s OR a.display_name LIKE %s OR i.canonical_uri LIKE %s OR EXISTS (SELECT 1 FROM %i ad WHERE ad.identity_id = i.id AND ad.address LIKE %s))",
			$identities,
			$actors,
			$like,
			$like,
			$like,
			$addresses,
			$like
		);
	} else {
		$sql = $wpdb->prepare( 'SELECT COUNT(*) FROM %i i INNER JOIN %i a ON a.identity_id = i.id WHERE i.origin = %s', $identities, $actors, 'remote' );
	}
	// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- both branches are prepared above.
	return (int) $wpdb->get_var( $sql );
}

/**
 * Decoded bounded payload snapshot for an actor.
 *
 * @param int $identity_id Identity id.
 * @return array<string,mixed>
 */
function axismundi_actors_get_remote_payload( int $identity_id ) : array {
	$json = axismundi_actors_get_meta( $identity_id, 'remote_payload' ) ?? '';
	$data = json_decode( $json, true );
	return is_array( $data ) ? $data : array();
}

/** @return string[] Supported normalized endpoint roles. */
function axismundi_actors_endpoint_types() : array {
	return array( 'inbox', 'outbox', 'followers', 'following', 'featured', 'shared_inbox' );
}

/**
 * Normalize one stored endpoint URI. Persistence requires HTTPS and a host, but
 * does not perform DNS resolution; network fetches retain the stricter SSRF gate.
 *
 * @param mixed $value Candidate URI.
 * @return string Empty when invalid.
 */
function axismundi_actors_normalize_endpoint_uri( $value ) : string {
	$url = esc_url_raw( is_string( $value ) ? trim( $value ) : '' );
	return 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) )
		&& '' !== (string) wp_parse_url( $url, PHP_URL_HOST ) ? $url : '';
}

/**
 * Extract normalized endpoint roles from an ActivityStreams Actor payload.
 * Payload values win; fallback values exist only for the DB v6 inbox/outbox
 * migration. Invalid optional endpoints are omitted.
 *
 * @param array<string,mixed> $payload  Actor JSON snapshot.
 * @param array<string,mixed> $fallback Legacy endpoint values.
 * @return array<string,string>
 */
function axismundi_actors_extract_endpoints_from_payload( array $payload, array $fallback = array() ) : array {
	$values = array(
		'inbox'       => '' !== trim( (string) ( $fallback['inbox'] ?? '' ) ) ? $fallback['inbox'] : ( $payload['inbox'] ?? '' ),
		'outbox'      => '' !== trim( (string) ( $fallback['outbox'] ?? '' ) ) ? $fallback['outbox'] : ( $payload['outbox'] ?? '' ),
		'followers'   => $payload['followers'] ?? '',
		'following'   => $payload['following'] ?? '',
		'featured'    => $payload['featured'] ?? '',
		'shared_inbox' => is_array( $payload['endpoints'] ?? null ) ? ( $payload['endpoints']['sharedInbox'] ?? '' ) : '',
	);
	$normalized = array();
	foreach ( $values as $type => $value ) {
		$url = axismundi_actors_normalize_endpoint_uri( $value );
		if ( '' !== $url ) {
			$normalized[ $type ] = $url;
		}
	}
	return $normalized;
}

/**
 * Validate a complete endpoint replacement before any existing row is removed.
 *
 * @param array<string,mixed> $endpoints Endpoint map.
 * @return array<string,string>|WP_Error
 */
function axismundi_actors_validate_endpoints( array $endpoints ) {
	$normalized = array();
	foreach ( $endpoints as $type => $value ) {
		if ( ! in_array( $type, axismundi_actors_endpoint_types(), true ) ) {
			return new WP_Error( 'ax_actors_endpoint_type', __( 'Unknown Actor endpoint type.', 'axismundi-actors' ) );
		}
		$url = axismundi_actors_normalize_endpoint_uri( $value );
		if ( '' === $url ) {
			return new WP_Error( 'ax_actors_endpoint_uri', __( 'Invalid Actor endpoint URI.', 'axismundi-actors' ) );
		}
		$normalized[ $type ] = $url;
	}
	return $normalized;
}

/**
 * Exact endpoint writer used inside an existing transaction or schema migration.
 * Callers must pass an already-normalized map.
 *
 * @param int                  $identity_id Identity id.
 * @param array<string,string> $endpoints   Normalized endpoint map.
 * @return bool
 */
function axismundi_actors_write_endpoints( int $identity_id, array $endpoints ) : bool {
	global $wpdb;
	if ( $identity_id <= 0 ) {
		return false;
	}
	$table = axismundi_actors_endpoints_table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- exact replacement in a custom relation table.
	if ( false === $wpdb->delete( $table, array( 'identity_id' => $identity_id ), array( '%d' ) ) ) {
		return false;
	}
	$now = current_time( 'mysql', true );
	foreach ( $endpoints as $type => $uri ) {
		$done = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom endpoint ledger.
			$table,
			array(
				'identity_id'       => $identity_id,
				'endpoint_type'     => $type,
				'endpoint_uri'      => $uri,
				'endpoint_uri_hash' => hash( 'sha256', $uri ),
				'updated_at'        => $now,
			),
			array( '%d', '%s', '%s', '%s', '%s' )
		);
		if ( false === $done ) {
			return false;
		}
	}
	return true;
}

/**
 * Atomically replace all endpoint roles for an Actor.
 *
 * @param int                  $identity_id Identity id.
 * @param array<string,mixed>  $endpoints   Endpoint map.
 * @return true|WP_Error
 */
function axismundi_actors_replace_endpoints( int $identity_id, array $endpoints ) {
	global $wpdb;
	if ( ! axismundi_actors_get_by_identity( $identity_id ) ) {
		return new WP_Error( 'ax_actors_endpoint_actor', __( 'No such Actor.', 'axismundi-actors' ) );
	}
	$normalized = axismundi_actors_validate_endpoints( $endpoints );
	if ( is_wp_error( $normalized ) ) {
		return $normalized;
	}
	$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	if ( ! axismundi_actors_write_endpoints( $identity_id, $normalized ) ) {
		$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return new WP_Error( 'ax_actors_endpoint_save', __( 'Could not save Actor endpoints.', 'axismundi-actors' ) );
	}
	$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	return true;
}

/**
 * @param int|Axismundi_Actor $actor Actor or identity id.
 * @return array<string,string>
 */
function axismundi_actors_get_endpoints( $actor ) : array {
	global $wpdb;
	$identity_id = $actor instanceof Axismundi_Actor ? $actor->get_identity_id() : (int) $actor;
	if ( $identity_id <= 0 ) {
		return array();
	}
	$table = axismundi_actors_endpoints_table();
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed custom table name.
	$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT endpoint_type, endpoint_uri FROM %i WHERE identity_id = %d", $table, $identity_id ), ARRAY_A );
	$map  = array();
	foreach ( $rows as $row ) {
		$map[ (string) $row['endpoint_type'] ] = (string) $row['endpoint_uri'];
	}
	return $map;
}

/**
 * @param int|Axismundi_Actor $actor Actor or identity id.
 * @param string              $type  Endpoint role.
 * @return string
 */
function axismundi_actors_get_endpoint( $actor, string $type ) : string {
	$endpoints = axismundi_actors_get_endpoints( $actor );
	return (string) ( $endpoints[ $type ] ?? '' );
}

/**
 * Shape check for a PEM public-key block (structure only, not a crypto validation).
 *
 * @param string $pem Candidate PEM.
 * @return bool
 */
function axismundi_actors_is_public_key_pem( string $pem ) : bool {
	return (bool) preg_match( '/-----BEGIN (?:RSA )?PUBLIC KEY-----.+-----END (?:RSA )?PUBLIC KEY-----/s', $pem );
}

/**
 * Normalize one incoming key descriptor; returns null when unusable.
 *
 * @param array<string,mixed> $key {key_uri, key_type?, public_key_pem}.
 * @return array<string,string>|null
 */
function axismundi_actors_normalize_key_descriptor( array $key ) : ?array {
	$uri = trim( (string) ( $key['key_uri'] ?? '' ) );
	$pem = trim( (string) ( $key['public_key_pem'] ?? '' ) );
	if ( '' === $uri || 'https' !== strtolower( (string) wp_parse_url( $uri, PHP_URL_SCHEME ) ) || ! wp_http_validate_url( $uri ) || ! axismundi_actors_is_public_key_pem( $pem ) ) {
		return null;
	}
	return array(
		'key_uri'        => $uri,
		'key_uri_hash'   => hash( 'sha256', $uri ),
		'key_type'       => substr( (string) ( $key['key_type'] ?? 'public' ), 0, 32 ),
		'public_key_pem' => $pem,
		'fingerprint'    => hash( 'sha256', $pem ),
	);
}

/**
 * Replace the active key set for an identity. Declared keys are upserted (keyed on
 * key_uri_hash) as `active`; previously-active keys absent from the declared set are
 * marked `retired` — never deleted, so the keyring is a rotation/revocation history.
 * An empty declared set is a no-op (a partial fetch must not wipe a known key).
 *
 * @param int                        $identity_id Owner.
 * @param array<int,array<string,mixed>> $keys    Declared key descriptors.
 * @return bool
 */
function axismundi_actors_write_keys( int $identity_id, array $keys ) : bool {
	global $wpdb;
	$table = axismundi_actors_keys_table();
	$now   = current_time( 'mysql', true );
	$seen  = array();
	foreach ( $keys as $raw ) {
		$key = axismundi_actors_normalize_key_descriptor( is_array( $raw ) ? $raw : array() );
		if ( null === $key ) {
			continue;
		}
		$seen[] = $key['key_uri_hash'];
		$exists = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE key_uri_hash = %s", $table, $key['key_uri_hash'] ) ); // phpcs:ignore WordPress.DB
		if ( $exists > 0 ) {
			$done = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom keyring table.
				$table,
				array( 'identity_id' => $identity_id, 'key_type' => $key['key_type'], 'public_key_pem' => $key['public_key_pem'], 'fingerprint' => $key['fingerprint'], 'status' => 'active', 'updated_at' => $now ),
				array( 'id' => $exists )
			);
		} else {
			$done = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom keyring table.
				$table,
				array( 'identity_id' => $identity_id, 'key_uri' => $key['key_uri'], 'key_uri_hash' => $key['key_uri_hash'], 'key_type' => $key['key_type'], 'public_key_pem' => $key['public_key_pem'], 'fingerprint' => $key['fingerprint'], 'status' => 'active', 'created_at' => $now, 'updated_at' => $now )
			);
		}
		if ( false === $done ) {
			return false;
		}
	}
	if ( empty( $seen ) ) {
		return true;
	}
	$placeholders = implode( ',', array_fill( 0, count( $seen ), '%s' ) );
	$params       = array_merge( array( $now, $identity_id ), $seen );
	/*
	 * `$placeholders` stays interpolated on purpose: it is a generated run of
	 * "%s,%s,..." sized to the IN list, not a value and not an identifier, so
	 * neither %s nor %i can carry it. It is built from a count and never from
	 * input. The table is %i and the values are prepared as before.
	 */
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- generated %s run; every value is prepared.
	$retired = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'retired', updated_at = %s WHERE identity_id = %d AND status = 'active' AND key_uri_hash NOT IN ({$placeholders})", array_merge( array( $table ), $params ) ) );
	return false !== $retired;
}

/**
 * @param int    $identity_id Owner.
 * @param string $status      Optional status filter (active|retired|revoked).
 * @return array<int,array<string,mixed>>
 */
function axismundi_actors_get_keys( int $identity_id, string $status = '' ) : array {
	global $wpdb;
	$table = axismundi_actors_keys_table();
	if ( '' !== $status ) {
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE identity_id = %d AND status = %s ORDER BY updated_at DESC", $table, $identity_id, $status ), ARRAY_A ); // phpcs:ignore WordPress.DB
	} else {
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE identity_id = %d ORDER BY status ASC, updated_at DESC", $table, $identity_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
	}
	return is_array( $rows ) ? $rows : array();
}

/**
 * Record a successful remote fetch (best-effort bookkeeping): payload hash, HTTP
 * validators, and a one-day refresh horizon; clears the failure/backoff state.
 *
 * @param int                 $identity_id Actor.
 * @param array<string,mixed> $state       {payload_hash?, etag?, last_modified?}.
 * @return void
 */
function axismundi_actors_record_fetch_success( int $identity_id, array $state ) : void {
	global $wpdb;
	$table  = axismundi_actors_fetch_state_table();
	$now    = current_time( 'mysql', true );
	$fields = array(
		'payload_hash'    => isset( $state['payload_hash'] ) ? (string) $state['payload_hash'] : null,
		'etag'            => isset( $state['etag'] ) ? substr( (string) $state['etag'], 0, 191 ) : null,
		'last_modified'   => isset( $state['last_modified'] ) ? substr( (string) $state['last_modified'], 0, 191 ) : null,
		'fetched_at'      => $now,
		'last_success_at' => $now,
		'failure_count'   => 0,
		'last_error_code' => null,
		'next_refresh_at' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
		'updated_at'      => $now,
	);
	axismundi_actors_upsert_fetch_state( $identity_id, $fields );
}

/**
 * Record a failed remote fetch: increment the failure count and push the next refresh
 * out with a capped exponential backoff, without discarding the last good snapshot.
 *
 * @param int    $identity_id Actor.
 * @param string $error_code  WP_Error code.
 * @return void
 */
function axismundi_actors_record_fetch_failure( int $identity_id, string $error_code ) : void {
	global $wpdb;
	$table   = axismundi_actors_fetch_state_table();
	$now     = current_time( 'mysql', true );
	$current = (int) $wpdb->get_var( $wpdb->prepare( "SELECT failure_count FROM %i WHERE identity_id = %d", $table, $identity_id ) ); // phpcs:ignore WordPress.DB
	$count   = $current + 1;
	$backoff = min( DAY_IN_SECONDS * 7, HOUR_IN_SECONDS * ( 2 ** min( $count, 8 ) ) );
	axismundi_actors_upsert_fetch_state(
		$identity_id,
		array(
			'fetched_at'      => $now,
			'failure_count'   => $count,
			'last_error_code' => substr( $error_code, 0, 64 ),
			'next_refresh_at' => gmdate( 'Y-m-d H:i:s', time() + $backoff ),
			'updated_at'      => $now,
		)
	);
}

/**
 * Insert-or-update one fetch-state row.
 *
 * @param int                 $identity_id Actor.
 * @param array<string,mixed> $fields      Columns to write.
 * @return void
 */
function axismundi_actors_upsert_fetch_state( int $identity_id, array $fields ) : void {
	global $wpdb;
	$table    = axismundi_actors_fetch_state_table();
	$now      = current_time( 'mysql', true );
	$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT identity_id FROM %i WHERE identity_id = %d", $table, $identity_id ) ); // phpcs:ignore WordPress.DB
	if ( $existing > 0 ) {
		$wpdb->update( $table, $fields, array( 'identity_id' => $identity_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom fetch-state table.
		return;
	}
	$fields['identity_id'] = $identity_id;
	$fields['created_at']  = $now;
	if ( ! isset( $fields['failure_count'] ) ) {
		$fields['failure_count'] = 0;
	}
	$wpdb->insert( $table, $fields ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom fetch-state table.
}

/**
 * @param int $identity_id Actor.
 * @return array<string,mixed>|null
 */
function axismundi_actors_get_fetch_state( int $identity_id ) : ?array {
	global $wpdb;
	$table = axismundi_actors_fetch_state_table();
	$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE identity_id = %d", $table, $identity_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
	return is_array( $row ) ? $row : null;
}

/**
 * Normalize one inbound identity relation without assigning trust to it.
 *
 * @param array<string,mixed> $relation Relation descriptor.
 * @param string              $source_uri Source Actor URI; self-relations are ignored.
 * @return array<string,string>|null
 */
function axismundi_actors_normalize_identity_relation( array $relation, string $source_uri = '' ) : ?array {
	$type   = (string) ( $relation['relation_type'] ?? '' );
	$target = trim( (string) ( $relation['target_uri'] ?? '' ) );
	if (
		! in_array( $type, array( 'also_known_as', 'moved_to' ), true )
		|| '' === $target
		|| $target === $source_uri
		|| 'https' !== strtolower( (string) wp_parse_url( $target, PHP_URL_SCHEME ) )
		|| ! wp_http_validate_url( $target )
	) {
		return null;
	}
	return array(
		'relation_type'  => $type,
		'target_uri'     => $target,
		'target_uri_hash' => hash( 'sha256', $target ),
	);
}

/**
 * Record relations observed in an Actor payload. This is append/update-only:
 * omission in a later or partial payload does not erase evidence, and an inbound
 * refresh never downgrades a verified/rejected decision back to observed.
 *
 * @param int                        $identity_id Actor identity.
 * @param array<int,array<string,mixed>> $relations Declared relations.
 * @param string                     $source_uri Canonical source Actor URI.
 * @return bool
 */
function axismundi_actors_write_identity_relations( int $identity_id, array $relations, string $source_uri = '' ) : bool {
	global $wpdb;
	$table = axismundi_actors_identity_relations_table();
	$now   = current_time( 'mysql', true );
	foreach ( $relations as $raw ) {
		$relation = axismundi_actors_normalize_identity_relation( is_array( $raw ) ? $raw : array(), $source_uri );
		if ( null === $relation ) {
			continue;
		}
		$id = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom relation ledger.
			$wpdb->prepare(
				"SELECT id FROM %i WHERE identity_id = %d AND relation_type = %s AND target_uri_hash = %s", $table,
				$identity_id,
				$relation['relation_type'],
				$relation['target_uri_hash']
			)
		);
		if ( $id > 0 ) {
			$done = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- refresh observation timestamps without changing trust.
				$table,
				array( 'target_uri' => $relation['target_uri'], 'last_observed_at' => $now, 'updated_at' => $now ),
				array( 'id' => $id ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);
		} else {
			$done = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom relation ledger.
				$table,
				array(
					'identity_id'       => $identity_id,
					'relation_type'     => $relation['relation_type'],
					'target_uri'        => $relation['target_uri'],
					'target_uri_hash'   => $relation['target_uri_hash'],
					'verification_state' => 'observed',
					'first_observed_at' => $now,
					'last_observed_at'  => $now,
					'created_at'        => $now,
					'updated_at'        => $now,
				),
				array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
			);
		}
		if ( false === $done ) {
			return false;
		}
	}
	return true;
}

/**
 * @param int    $identity_id Actor identity.
 * @param string $relation_type Optional type filter.
 * @return array<int,array<string,mixed>>
 */
function axismundi_actors_get_identity_relations( int $identity_id, string $relation_type = '' ) : array {
	global $wpdb;
	$table = axismundi_actors_identity_relations_table();
	if ( in_array( $relation_type, array( 'also_known_as', 'moved_to' ), true ) ) {
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE identity_id = %d AND relation_type = %s ORDER BY id ASC", $table, $identity_id, $relation_type ), ARRAY_A ); // phpcs:ignore WordPress.DB
	}
	return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE identity_id = %d ORDER BY id ASC", $table, $identity_id ), ARRAY_A ); // phpcs:ignore WordPress.DB
}

/**
 * Promote or reject an already-observed relation. Federation owns the verification
 * procedure and calls this repository seam only after completing it.
 *
 * @param int    $identity_id Actor identity.
 * @param string $relation_type Relation type.
 * @param string $target_uri Target URI.
 * @param string $state verified|rejected.
 * @return bool
 */
function axismundi_actors_set_identity_relation_verification( int $identity_id, string $relation_type, string $target_uri, string $state ) : bool {
	global $wpdb;
	if ( ! in_array( $relation_type, array( 'also_known_as', 'moved_to' ), true ) || ! in_array( $state, array( 'verified', 'rejected' ), true ) ) {
		return false;
	}
	$table = axismundi_actors_identity_relations_table();
	$now   = current_time( 'mysql', true );
	$done  = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- explicit trust transition in custom relation ledger.
		$table,
		array( 'verification_state' => $state, 'verified_at' => 'verified' === $state ? $now : null, 'updated_at' => $now ),
		array( 'identity_id' => $identity_id, 'relation_type' => $relation_type, 'target_uri_hash' => hash( 'sha256', trim( $target_uri ) ) ),
		null,
		array( '%d', '%s', '%s' )
	);
	return false !== $done && $done > 0;
}

/**
 * Normalize the DB v8 policy axes from a record, preserving the NULL / true / false
 * distinction. A key that is absent or explicitly null stays NULL ("unreported"),
 * never coerced to 0 — an undeclared follower policy is not the same as "off".
 *
 * @param array<string,mixed> $record Remote/local actor fields.
 * @return array<string,int|string|null> Column => value (nullable).
 */
function axismundi_actors_normalize_policy_fields( array $record ) : array {
	$out       = array();
	$published = isset( $record['published_at'] ) ? trim( (string) $record['published_at'] ) : '';
	$out['published_at'] = '' !== $published ? $published : null;
	foreach ( array( 'manually_approves_followers', 'discoverable', 'indexable' ) as $key ) {
		$out[ $key ] = ( ! array_key_exists( $key, $record ) || null === $record[ $key ] ) ? null : (int) (bool) $record[ $key ];
	}
	$visibility = isset( $record['follow_collections_visibility'] ) ? (string) $record['follow_collections_visibility'] : '';
	$out['follow_collections_visibility'] = in_array( $visibility, array( 'public', 'followers', 'private' ), true ) ? $visibility : null;
	return $out;
}

/**
 * Insert or refresh a normalized remote Actor snapshot. HTTP discovery and JSON
 * validation happen outside this repository; this function owns only persistence.
 *
 * @param array<string,mixed> $record Normalized remote Actor fields.
 * @return Axismundi_Actor|WP_Error
 */
function axismundi_actors_upsert_remote( array $record, ?bool &$created = null ) {
	$created = false;
	if ( '1' !== get_option( 'ax_actors_body_version' ) ) { return new WP_Error( 'ax_actors_body_pending', 'The Actor body migration must finish before discovery.' ); }
	global $wpdb;
	$uri  = trim( (string) ( $record['uri'] ?? '' ) );
	$type = (string) ( $record['actor_type'] ?? '' );
	if ( 'https' !== strtolower( (string) wp_parse_url( $uri, PHP_URL_SCHEME ) ) || ! wp_http_validate_url( $uri ) || ! in_array( $type, array( 'Person', 'Organization', 'Application', 'Service', 'Group' ), true ) ) {
		return new WP_Error( 'ax_actors_remote_record', __( 'Invalid remote Actor record.', 'axismundi-actors' ) );
	}
	$payload = $record['payload'] ?? null;
	if ( ! is_array( $payload ) ) {
		return new WP_Error( 'ax_actors_remote_payload', __( 'Invalid remote Actor payload.', 'axismundi-actors' ) );
	}
	$endpoints = axismundi_actors_validate_endpoints( is_array( $record['endpoints'] ?? null ) ? $record['endpoints'] : array() );
	if ( is_wp_error( $endpoints ) || empty( $endpoints['inbox'] ) || empty( $endpoints['outbox'] ) ) {
		return new WP_Error( 'ax_actors_remote_endpoints', __( 'The remote Actor requires valid inbox and outbox endpoints.', 'axismundi-actors' ) );
	}
	$keys         = is_array( $record['keys'] ?? null ) ? $record['keys'] : array();
	$relations    = is_array( $record['relations'] ?? null ) ? $record['relations'] : array();
	$payload_json = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	if ( false === $payload_json ) {
		return new WP_Error( 'ax_actors_remote_payload', __( 'Could not encode the remote Actor payload.', 'axismundi-actors' ) );
	}
	$now      = current_time( 'mysql', true );
	$existing = axismundi_actors_get_by_uri( $uri );
	$fields   = array(
		'actor_type'         => $type,
		'preferred_username' => (string) ( $record['preferred_username'] ?? '' ),
		'local_handle_key'   => null,
		'handle_locked_at'   => null,
		'local_user_id'      => null,
		'display_name'       => (string) ( $record['display_name'] ?? '' ),
		'summary'            => (string) ( $record['summary'] ?? '' ),
		'profile_url'        => (string) ( $record['profile_url'] ?? '' ),
		'updated_at'         => $now,
	);
	// Policy axes (DB v8): an undeclared value stays NULL, distinct from an explicit
	// false — never conflate "the remote did not report this" with "off".
	$fields = array_merge( $fields, axismundi_actors_normalize_policy_fields( $record ), axismundi_actors_body_summary( $uri, $payload ) );
	if ( $existing ) {
		if ( $existing->is_local() || 'tombstone' === $existing->get_status() ) {
			return new WP_Error( 'ax_actors_remote_conflict', __( 'That identity cannot be refreshed as a remote Actor.', 'axismundi-actors' ) );
		}
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$done = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom actor snapshot table.
			axismundi_actors_actors_table(),
			$fields,
			array( 'identity_id' => $existing->get_identity_id() ),
			null,
			array( '%d' )
		);
		if ( false === $done ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return new WP_Error( 'ax_actors_remote_update', __( 'Could not refresh the remote Actor.', 'axismundi-actors' ) );
		}
		if ( ! axismundi_actors_store_meta( $existing->get_identity_id(), 'remote_payload', $payload_json ) || ! axismundi_actors_write_endpoints( $existing->get_identity_id(), $endpoints ) ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return new WP_Error( 'ax_actors_remote_endpoints', __( 'Could not refresh the remote Actor endpoints.', 'axismundi-actors' ) );
		}
		if ( ! axismundi_actors_write_keys( $existing->get_identity_id(), $keys ) ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return new WP_Error( 'ax_actors_remote_keys', __( 'Could not refresh the remote Actor keys.', 'axismundi-actors' ) );
		}
		if ( ! axismundi_actors_write_identity_relations( $existing->get_identity_id(), $relations, $uri ) ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return new WP_Error( 'ax_actors_remote_relations', __( 'Could not refresh the remote Actor identity relations.', 'axismundi-actors' ) );
		}
		$identity_updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom identity table.
			axismundi_actors_identities_table(),
			array( 'updated_at' => $now ),
			array( 'id' => $existing->get_identity_id() ),
			array( '%s' ),
			array( '%d' )
		);
		if ( false === $identity_updated ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return new WP_Error( 'ax_actors_remote_identity', __( 'Could not refresh the remote identity.', 'axismundi-actors' ) );
		}
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return axismundi_actors_get_by_uri( $uri );
	}

	$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom identity table.
		axismundi_actors_identities_table(),
		array(
			'uuid'               => wp_generate_uuid4(),
			'canonical_uri'      => $uri,
			'canonical_uri_hash' => hash( 'sha256', $uri ),
			'actor_type'         => $type,
			'origin'             => 'remote',
			'status'             => 'public',
			'created_at'         => $now,
			'updated_at'         => $now,
		),
		array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
	);
	if ( false === $inserted ) {
		$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return new WP_Error( 'ax_actors_remote_identity', __( 'Could not create the remote identity.', 'axismundi-actors' ) );
	}
	$identity_id          = (int) $wpdb->insert_id;
	$fields['identity_id'] = $identity_id;
	$fields['created_at']  = $now;
	$inserted = $wpdb->update( axismundi_actors_actors_table(), $fields, array( 'id' => $identity_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom actor snapshot table.
	if ( false === $inserted ) {
		$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return new WP_Error( 'ax_actors_remote_actor', __( 'Could not create the remote Actor.', 'axismundi-actors' ) );
	}
	if ( ! axismundi_actors_store_meta( $identity_id, 'remote_payload', $payload_json ) || ! axismundi_actors_write_endpoints( $identity_id, $endpoints ) ) {
		$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return new WP_Error( 'ax_actors_remote_endpoints', __( 'Could not save the remote Actor endpoints.', 'axismundi-actors' ) );
	}
	if ( ! axismundi_actors_write_keys( $identity_id, $keys ) ) {
		$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return new WP_Error( 'ax_actors_remote_keys', __( 'Could not save the remote Actor keys.', 'axismundi-actors' ) );
	}
	if ( ! axismundi_actors_write_identity_relations( $identity_id, $relations, $uri ) ) {
		$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return new WP_Error( 'ax_actors_remote_relations', __( 'Could not save the remote Actor identity relations.', 'axismundi-actors' ) );
	}
	$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$created = true;
	return axismundi_actors_get_by_uri( $uri );
}

/**
 * @param int $identity_id Identity/actor key.
 * @return Axismundi_Actor|null
 */
function axismundi_actors_get_by_identity( int $identity_id ) : ?Axismundi_Actor {
	return $identity_id > 0 ? axismundi_actors_query_one( 'i.id = %d', $identity_id ) : null;
}

/**
 * Set (attachment id) or clear (0) an actor's avatar or header image. The shared
 * gate for both admin surfaces: it must be an image attachment the viewer may edit,
 * and the `axismundi_actors_can_use_profile_media` filter must allow it (the seam
 * for a future Media Library private/sensitive policy). Clearing only nulls the
 * reference — the attachment file is never deleted.
 *
 * @param Axismundi_Actor $actor         Target actor.
 * @param string          $role          avatar | header.
 * @param int             $attachment_id Attachment id, or 0 to clear.
 * @param int|null        $viewer        Acting user; defaults to current.
 * @return true|WP_Error
 */
function axismundi_actors_set_profile_media( Axismundi_Actor $actor, string $role, int $attachment_id, ?int $viewer = null ) {
	global $wpdb;
	if ( ! in_array( $role, array( 'avatar', 'header' ), true ) ) {
		return new WP_Error( 'ax_actors_media_role', __( 'Unknown media role.', 'axismundi-actors' ) );
	}
	$column = 'avatar' === $role ? 'avatar_attachment_id' : 'header_attachment_id';
	$viewer = null === $viewer ? get_current_user_id() : $viewer;
	$value  = null;
	if ( $attachment_id > 0 ) {
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return new WP_Error( 'ax_actors_media_attachment', __( 'That is not an attachment.', 'axismundi-actors' ) );
		}
		if ( 0 !== strpos( (string) get_post_mime_type( $attachment_id ), 'image/' ) ) {
			return new WP_Error( 'ax_actors_media_image', __( 'The avatar and header must be images.', 'axismundi-actors' ) );
		}
		if ( ! user_can( $viewer, 'edit_post', $attachment_id ) ) {
			return new WP_Error( 'ax_actors_media_cap', __( 'You cannot use that image.', 'axismundi-actors' ) );
		}
		/**
		 * Allow or deny an attachment as an actor avatar / header. A future Media
		 * Library integration can deny private or sensitive media here.
		 *
		 * @param bool            $allowed       Whether it may be used.
		 * @param int             $attachment_id Attachment id.
		 * @param Axismundi_Actor $actor         Target actor.
		 * @param string          $role          avatar | header.
		 */
		if ( ! (bool) apply_filters( 'axismundi_actors_can_use_profile_media', true, $attachment_id, $actor, $role ) ) {
			return new WP_Error( 'ax_actors_media_denied', __( 'That image cannot be used here.', 'axismundi-actors' ) );
		}
		$value = $attachment_id;
	}
	$done = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		axismundi_actors_actors_table(),
		array( $column => $value, 'updated_at' => current_time( 'mysql', true ) ),
		array( 'identity_id' => $actor->get_identity_id() ),
		array( '%d', '%s' ),
		array( '%d' )
	);
	return false === $done ? new WP_Error( 'ax_actors_media_save', __( 'Could not save the image.', 'axismundi-actors' ) ) : true;
}

/**
 * Release avatar / header references to a deleted attachment (logical cleanup; the
 * attachment itself is deleted by core, not here).
 *
 * @param int $post_id Deleted attachment id.
 * @return void
 */
function axismundi_actors_clear_deleted_attachment( int $post_id ) : void {
	global $wpdb;
	$actors = axismundi_actors_actors_table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
	$wpdb->query( $wpdb->prepare( "UPDATE %i SET avatar_attachment_id = NULL WHERE avatar_attachment_id = %d", $actors, $post_id ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
	$wpdb->query( $wpdb->prepare( "UPDATE %i SET header_attachment_id = NULL WHERE header_attachment_id = %d", $actors, $post_id ) );
}
add_action( 'delete_attachment', 'axismundi_actors_clear_deleted_attachment' );

/** Site-wide transport inventory, independent of WP Users and operating principal grants. */
function axismundi_actors_list_local_actors( string $status = '' ) : array {
	global $wpdb;
	$sql = $wpdb->prepare( "SELECT a.identity_id FROM %i a INNER JOIN %i i ON i.id = a.identity_id WHERE i.origin = 'local'",
		axismundi_actors_actors_table(), axismundi_actors_identities_table() );
	if ( '' !== $status ) { $sql .= $wpdb->prepare( ' AND i.status = %s', $status ); }
	$sql .= ' ORDER BY a.identity_id ASC';
	$actors = array();
	foreach ( (array) $wpdb->get_col( $sql ) as $id ) {
		$actor = axismundi_actors_get_by_identity( (int) $id );
		if ( $actor instanceof Axismundi_Actor ) { $actors[ (int) $id ] = $actor; }
	}
	return $actors;
}

/**
 * Return the user's local Person actor, creating a public, **handle-less** one
 * if absent. The handle is not assigned here: it is registered once, later, when
 * the user activates their actor account (axismundi_actors_register_handle), and is
 * immutable thereafter. A handle-less actor is still a valid identity /
 * membership key.
 *
 * @param int $user_id WP user ID.
 * @return Axismundi_Actor|WP_Error
 */
function axismundi_actors_ensure_for_user( int $user_id ) {
	// D: legacy User-bound identity creation, never the current Account resolver.
	$existing = axismundi_actors_get_for_user( $user_id );
	if ( $existing ) {
		return $existing;
	}
	$user = get_userdata( $user_id );
	if ( ! $user ) {
		return new WP_Error( 'ax_actors_no_user', __( 'No such user.', 'axismundi-actors' ) );
	}
	return axismundi_actors_create_local(
		array(
			'actor_type'    => 'Person',
			'actor_author' => $user_id,
			'local_user_id' => $user_id,
			'status'        => 'public',
		)
	);
}

/**
 * Suggested handles for the activation UI. Never `user_login` (it may be an email
 * or a login identifier); `user_nicename` and the nickname are the safe candidates.
 *
 * @param int $user_id WP user ID.
 * @return string[] Normalized, de-duplicated candidate handles.
 */
function axismundi_actors_handle_candidates( int $user_id ) : array {
	$user = get_userdata( $user_id );
	if ( ! $user ) {
		return array();
	}
	$out = array();
	foreach ( array( $user->user_nicename, get_user_meta( $user_id, 'nickname', true ) ) as $raw ) {
		$key = axismundi_actors_suggest_handle( (string) $raw );
		if ( '' !== $key && ! axismundi_actors_is_reserved_handle( $key ) && ! in_array( $key, $out, true ) ) {
			$out[] = $key;
		}
	}
	return $out;
}

/**
 * Register a local actor's handle **once**, at account activation. The handle is
 * then immutable: a second call on a locked actor is refused. This is deliberately
 * NOT a rename API — an exceptional change is a future admin recovery + alias/Move
 * concern (docs/DATA-MODEL §6, SECURITY §3).
 *
 * @param int    $identity_id Identity/actor key.
 * @param string $handle      Desired handle.
 * @return true|WP_Error
 */
/**
 * The identity that owns a local handle string in the address ledger — as its
 * `primary`, `reserved` (a retired handle held for the same actor), or `redirect`
 * address — or 0. Claims last only while the identity is not tombstoned.
 *
 * @param string $handle_key Normalized handle.
 * @return int Identity id, or 0.
 */
function axismundi_actors_handle_owner( string $handle_key ) : int {
	global $wpdb;
	$addresses = axismundi_actors_addresses_table();
	$hash      = axismundi_actors_address_hash( 'local_handle', $handle_key );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT ad.identity_id FROM %i ad INNER JOIN %i i ON i.id = ad.identity_id WHERE ad.address_hash = %s AND ad.status IN ('primary','reserved','redirect') AND i.status <> 'tombstone' LIMIT 1", $addresses, axismundi_actors_identities_table(), $hash ) );
}

/**
 * Upsert an actor's local handle address row (routing ledger).
 *
 * @param int    $identity_id Identity id.
 * @param string $handle_key  Normalized handle.
 * @param string $status      primary | reserved | redirect | alias.
 * @return void
 */
function axismundi_actors_record_handle_address( int $identity_id, string $handle_key, string $status = 'primary' ) : void {
	global $wpdb;
	if ( 'tombstone' === $wpdb->get_var( $wpdb->prepare( 'SELECT status FROM %i WHERE id = %d', axismundi_actors_identities_table(), $identity_id ) ) ) {
		return;
	}
	$addresses = axismundi_actors_addresses_table();
	$hash      = axismundi_actors_address_hash( 'local_handle', $handle_key );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
	$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE address_hash = %s", $addresses, $hash ) );
	$type     = 'primary' === $status ? 'local_handle' : 'former_handle';
	if ( $existing > 0 ) {
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$addresses,
			array( 'address_type' => $type, 'status' => $status, 'retired_at' => 'primary' === $status ? null : current_time( 'mysql', true ) ),
			array( 'id' => $existing ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
		return;
	}
	$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$addresses,
		array(
			'identity_id'  => $identity_id,
			'address_type' => $type,
			'address'      => $handle_key,
			'address_hash' => $hash,
			'status'       => $status,
			'created_at'   => current_time( 'mysql', true ),
			'retired_at'   => 'primary' === $status ? null : current_time( 'mysql', true ),
		),
		array( '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
	);
}

/**
 * Reserve a (former) handle to a live actor — the
 * infrastructure for a future site-actor rename / admin recovery. Fails if the handle
 * belongs to a different actor.
 *
 * @param int    $identity_id Identity id.
 * @param string $handle      Handle to reserve.
 * @return true|WP_Error
 */
function axismundi_actors_reserve_former_handle( int $identity_id, string $handle ) {
	$key = strtolower( trim( $handle ) );
	if ( ! axismundi_actors_is_valid_handle( $key ) ) {
		return new WP_Error( 'ax_actors_handle', __( 'Invalid handle.', 'axismundi-actors' ) );
	}
	$owner = axismundi_actors_handle_owner( $key );
	if ( $owner > 0 && $owner !== $identity_id ) {
		return new WP_Error( 'ax_actors_handle_reserved', __( 'That handle belongs to another actor.', 'axismundi-actors' ) );
	}
	axismundi_actors_record_handle_address( $identity_id, $key, 'reserved' );
	return true;
}

/**
 * An identity's address ledger rows.
 *
 * @param int $identity_id Identity id.
 * @return array<int,array<string,mixed>>
 */
function axismundi_actors_get_addresses( int $identity_id ) : array {
	global $wpdb;
	$addresses = axismundi_actors_addresses_table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
	return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE identity_id = %d", $addresses, $identity_id ), ARRAY_A );
}

/** @return string Primary verified acct address, or ''. */
function axismundi_actors_primary_acct_address( Axismundi_Actor $actor ) : string {
	foreach ( axismundi_actors_get_addresses( $actor->get_identity_id() ) as $address ) {
		if ( 'acct' === (string) ( $address['address_type'] ?? '' ) && 'primary' === (string) ( $address['status'] ?? '' ) ) {
			$acct = strtolower( trim( (string) ( $address['address'] ?? '' ) ) );
			if ( preg_match( '~\A[^@\s/?#:\\x00-\\x1f]+@[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::[0-9]{1,5})?\z~iD', $acct ) ) {
				return $acct;
			}
		}
	}
	return '';
}

/**
 * Record the locally authoritative acct address for an actor. The local server
 * controls this address, so it is verified at write time; remote acct addresses
 * remain a later HTTPS WebFinger-discovery concern.
 *
 * @param int    $identity_id Identity id.
 * @param string $acct        Bare acct address (`handle@example.test`).
 * @return bool
 */
function axismundi_actors_record_verified_acct_address( int $identity_id, string $acct ) : bool {
	global $wpdb;
	$acct = strtolower( trim( $acct ) );
	if ( $identity_id <= 0 || '' === $acct ) {
		return false;
	}
	$addresses = axismundi_actors_addresses_table();
	$actors    = axismundi_actors_actors_table();
	$hash      = axismundi_actors_address_hash( 'acct', $acct );
	$now       = current_time( 'mysql', true );
	/*
	 * The address belongs to an acct *and a kind of Actor*. A Person and a Group on the same
	 * host may legitimately share a handle, and the row is scoped so each can own its own.
	 */
	$kind = (string) $wpdb->get_var( $wpdb->prepare( "SELECT actor_type FROM %i WHERE identity_id = %d", $actors, $identity_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom actor ledger.
	if ( '' === $kind ) {
		return false;
	}
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom address ledger.
	$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE address_hash = %s AND actor_kind = %s", $addresses, $hash, $kind ) );
	if ( $existing > 0 ) {
		$owner = (int) $wpdb->get_var( $wpdb->prepare( "SELECT identity_id FROM %i WHERE id = %d", $addresses, $existing ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom address ledger.
		// Two Actors of the same kind claiming one acct is still a genuine conflict, and the
		// first verified owner keeps it.
		if ( $owner !== $identity_id ) {
			return false;
		}
		$done = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$addresses,
			array( 'address_type' => 'acct', 'address' => $acct, 'actor_kind' => $kind, 'status' => 'primary', 'verified_at' => $now, 'retired_at' => null ),
			array( 'id' => $existing ),
			array( '%s', '%s', '%s', '%s', '%s', '%s' ),
			array( '%d' )
		);
		return false !== $done;
	}
	$done = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$addresses,
		array(
			'identity_id'  => $identity_id,
			'address_type' => 'acct',
			'address'      => $acct,
			'address_hash' => $hash,
			'actor_kind'   => $kind,
			'status'       => 'primary',
			'verified_at'  => $now,
			'created_at'   => $now,
		),
		array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
	);
	return false !== $done;
}

/**
 * Record a locally authoritative acct address.
 *
 * @param int    $identity_id Identity id.
 * @param string $acct        Bare acct address.
 * @return bool
 */
function axismundi_actors_record_local_acct_address( int $identity_id, string $acct ) : bool {
	$actor = axismundi_actors_get_by_identity( $identity_id );
	if ( ! $actor || ! $actor->is_local() || 'tombstone' === $actor->get_status() ) {
		return false;
	}
	return axismundi_actors_record_verified_acct_address( $identity_id, $acct );
}

function axismundi_actors_register_handle( int $identity_id, string $handle ) {
	global $wpdb;
	if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
		return new WP_Error( 'ax_actors_handle_transaction', 'Could not start handle registration.' );
	}
	$committed = false;
	try {
		// Serialize registration with tombstoning so a stale request cannot reclaim a dead handle.
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT identity_id FROM %i WHERE identity_id = %d FOR UPDATE', axismundi_actors_actors_table(), $identity_id ) );
		$wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', axismundi_actors_identities_table(), $identity_id ) );
		if ( ! $locked ) {
			return new WP_Error( 'ax_actors_handle_identity', 'A live local Actor is required.' );
		}
		$result = axismundi_actors_register_handle_locked( $identity_id, $handle );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			return new WP_Error( 'ax_actors_handle_commit', 'Could not commit handle registration.' );
		}
		$committed = true;
	} finally {
		if ( ! $committed ) {
			$wpdb->query( 'ROLLBACK' );
		}
	}
	do_action( 'axismundi_actors_handle_registered', $identity_id, strtolower( trim( $handle ) ) );
	return true;
}

/** Caller holds the Actor/identity locks and owns the transaction. */
function axismundi_actors_register_handle_locked( int $identity_id, string $handle ) {
	global $wpdb;
	$actor = axismundi_actors_get_by_identity( $identity_id );
	if ( ! $actor || ! $actor->is_local() || 'tombstone' === $actor->get_status() ) {
		return new WP_Error( 'ax_actors_handle_identity', 'A live local Actor is required.' );
	}
	$actors = axismundi_actors_actors_table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
	$locked = $wpdb->get_var( $wpdb->prepare( "SELECT handle_locked_at FROM %i WHERE identity_id = %d", $actors, $identity_id ) );
	if ( ! empty( $locked ) ) {
		return new WP_Error( 'ax_actors_handle_locked', __( 'This handle is already set and cannot be changed.', 'axismundi-actors' ) );
	}
	// Case-fold only; every other character must already conform (no silent rewrite
	// of an immutable handle).
	$key = strtolower( trim( $handle ) );
	if ( ! axismundi_actors_is_valid_handle( $key ) ) {
		return new WP_Error( 'ax_actors_handle', __( 'Handles use lowercase letters, numbers, and underscores, 1–30 characters, with no leading or trailing underscore.', 'axismundi-actors' ) );
	}
	if ( axismundi_actors_is_reserved_handle( $key ) ) {
		return new WP_Error( 'ax_actors_handle_reserved', __( 'That handle is reserved.', 'axismundi-actors' ) );
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
	$taken = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE local_handle_key = %s AND identity_id <> %d", $actors, $key, $identity_id ) );
	if ( $taken > 0 ) {
		return new WP_Error( 'ax_actors_handle_taken', __( 'That handle is already in use.', 'axismundi-actors' ) );
	}
	// Live identity claims remain exclusive; tombstones release their claims.
	$owner = axismundi_actors_handle_owner( $key );
	if ( $owner > 0 && $owner !== $identity_id ) {
		return new WP_Error( 'ax_actors_handle_reserved', __( 'That handle is reserved to another actor.', 'axismundi-actors' ) );
	}
	$now  = current_time( 'mysql', true );
	$done = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$actors,
		array( 'preferred_username' => $key, 'local_handle_key' => $key, 'handle_locked_at' => $now, 'updated_at' => $now ),
		array( 'identity_id' => $identity_id ),
		array( '%s', '%s', '%s', '%s' ),
		array( '%d' )
	);
	if ( false === $done ) {
		return new WP_Error( 'ax_actors_handle_update', __( 'Could not register the handle.', 'axismundi-actors' ) );
	}
	axismundi_actors_record_handle_address( $identity_id, $key, 'primary' );
	return true;
}

/**
 * A cached remote instance row by host, or null.
 *
 * @param string $host Host authority.
 * @return array<string,mixed>|null
 */
function axismundi_actors_get_instance( string $host ) : ?array {
	global $wpdb;
	$instances = axismundi_actors_instances_table();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE host_hash = %s", $instances, axismundi_actors_host_hash( $host ) ), ARRAY_A );
	return $row ?: null;
}

/**
 * Recent cached remote instances for administration.
 *
 * @param int $limit Maximum rows.
 * @return array<int,array<string,mixed>>
 */
function axismundi_actors_get_instances( int $limit = 50 ) : array {
	global $wpdb;
	$limit     = max( 1, min( 200, $limit ) );
	$instances = axismundi_actors_instances_table();
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed custom table name; numeric limit is prepared.
	return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i ORDER BY updated_at DESC LIMIT %d", $instances, $limit ), ARRAY_A );
}

/**
 * Upsert a remote instance row keyed on host_hash. `$fields` may include
 * software_name / software_version / nodeinfo_schema / name / description / icon_uri
 * / open_registrations / fetch_status. Always stamps `fetched_at` / `updated_at`.
 *
 * @param string              $host   Host authority.
 * @param array<string,mixed> $fields Instance fields.
 * @return void
 */
function axismundi_actors_upsert_instance( string $host, array $fields ) : void {
	global $wpdb;
	$instances = axismundi_actors_instances_table();
	$hash      = axismundi_actors_host_hash( $host );
	$now       = current_time( 'mysql', true );
	$allowed   = array( 'software_name', 'software_version', 'nodeinfo_schema', 'name', 'description', 'icon_uri', 'open_registrations', 'fetch_status', 'payload_json' );
	$data      = array_intersect_key( $fields, array_flip( $allowed ) );
	$data['fetched_at'] = $now;
	$data['updated_at'] = $now;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
	$existing = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE host_hash = %s", $instances, $hash ) );
	if ( $existing > 0 ) {
		$wpdb->update( $instances, $data, array( 'id' => $existing ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return;
	}
	$data['host']       = strtolower( trim( $host ) );
	$data['host_hash']  = $hash;
	$data['base_uri']   = 'https://' . strtolower( trim( $host ) ) . '/';
	$data['created_at'] = $now;
	$wpdb->insert( $instances, $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
}

/**
 * Set an identity's status (public|disabled|tombstone). Source visibility is separate.
 *
 * @param int    $identity_id Identity key.
 * @param string $status      New status.
 * @param string|null $expected_status Optional compare-and-swap precondition.
 * @return bool
 */
function axismundi_actors_set_status( int $identity_id, string $status, ?string $expected_status = null ) : bool {
	global $wpdb;
	if ( 'tombstone' === $status && $identity_id > 0 && $identity_id === (int) get_option( 'ax_actors_system_actor_id', 0 ) ) {
		return false;
	}
	if ( ! in_array( $status, array( 'public', 'disabled', 'tombstone' ), true ) ) {
		return false;
	}
	if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
		return false;
	}
	$committed = false;
	try {
		// Match rotation's lock order; identity-only objects have no Actor row.
		$wpdb->get_var( $wpdb->prepare( 'SELECT identity_id FROM %i WHERE identity_id = %d FOR UPDATE', axismundi_actors_actors_table(), $identity_id ) );
		$previous = $wpdb->get_row( $wpdb->prepare( 'SELECT status, origin FROM %i WHERE id = %d FOR UPDATE', axismundi_actors_identities_table(), $identity_id ), ARRAY_A );
		if ( ! is_array( $previous ) || ( null !== $expected_status && $previous['status'] !== $expected_status ) || ( 'tombstone' === $previous['status'] && 'tombstone' !== $status ) ) {
			return false;
		}
		$done = $wpdb->update(
			axismundi_actors_identities_table(),
			array( 'status' => $status, 'updated_at' => current_time( 'mysql', true ) ),
			array( 'id' => $identity_id )
		);
		if ( false === $done || ( 'tombstone' === $status && 'local' === $previous['origin'] && ! axismundi_actors_cleanup_deleted_actor( $identity_id ) )
			|| false === $wpdb->query( 'COMMIT' ) ) {
			return false;
		}
		$committed = true;
	} finally {
		if ( ! $committed ) {
			$wpdb->query( 'ROLLBACK' );
		}
	}
	do_action( 'axismundi_actors_status_changed', $identity_id, $status );
	return true;
}

/**
 * Set a local actor's ActivityStreams type. Person/user actors keep `Person`.
 *
 * @param int    $identity_id Identity key.
 * @param string $type        Person | Organization | Application | Service | Group.
 * @return bool
 */
function axismundi_actors_set_actor_type( int $identity_id, string $type ) : bool {
	global $wpdb;
	if ( ! in_array( $type, array( 'Person', 'Organization', 'Application', 'Service', 'Group' ), true ) ) {
		return false;
	}
	$done = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		axismundi_actors_actors_table(),
		array( 'actor_type' => $type, 'updated_at' => current_time( 'mysql', true ) ),
		array( 'identity_id' => $identity_id ),
		array( '%s', '%s' ),
		array( '%d' )
	);
	return false !== $done;
}

/**
 * Set one policy axis for a local Actor through the Actors-owned repository.
 * Domain plugins may consume this API but must not write the Actor table directly.
 *
 * @param Axismundi_Actor $actor  Local Actor.
 * @param string          $axis   Supported policy axis.
 * @param bool|null       $value  Explicit value, or null to return to unreported/default.
 * @param int|null        $viewer Acting user id; defaults to the current user.
 * @return bool|WP_Error
 */
function axismundi_actors_set_local_policy( Axismundi_Actor $actor, string $axis, ?bool $value, ?int $viewer = null ) {
	global $wpdb;
	if ( ! $actor->is_local() || ! in_array( $axis, array( 'manually_approves_followers', 'discoverable', 'indexable' ), true ) ) {
		return new WP_Error( 'ax_actors_policy_axis', __( 'That local Actor policy cannot be changed.', 'axismundi-actors' ) );
	}
	$viewer = null === $viewer ? get_current_user_id() : $viewer;
	$owner  = $actor->get_local_user_id();
	if ( $viewer <= 0 || ( ! user_can( $viewer, 'manage_options' ) && ( $viewer !== $owner || ! user_can( $viewer, 'edit_posts' ) ) ) ) {
		return new WP_Error( 'ax_actors_policy_permission', __( 'You cannot change that Actor policy.', 'axismundi-actors' ) );
	}
	$done = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Actors repository owns this custom table.
		axismundi_actors_actors_table(),
		array( $axis => null === $value ? null : ( $value ? 1 : 0 ), 'updated_at' => current_time( 'mysql', true ) ),
		array( 'identity_id' => $actor->get_identity_id() ),
		array( '%d', '%s' ),
		array( '%d' )
	);
	return false === $done
		? new WP_Error( 'ax_actors_policy_write', __( 'The Actor policy could not be saved.', 'axismundi-actors' ) )
		: true;
}

/**
 * Set whether a local Actor's Follow collections may disclose their contents.
 *
 * The collection URI remains a stable address regardless of this policy; this
 * value controls dereference-time disclosure only.
 *
 * `count-only` is a local-only value: it discloses how many without disclosing who.
 * `followers` is accepted for backward compatibility with rows written before the
 * three-level policy existed and is read as `count-only`
 * ({@see axismundi_actors_follow_collections_policy()}).
 *
 * @param Axismundi_Actor $actor      Local Actor.
 * @param string|null     $visibility public|count-only|private (or legacy `followers`), null to clear.
 * @param int|null        $viewer     Acting user id; defaults to the current user.
 * @return bool|WP_Error
 */
function axismundi_actors_set_follow_collections_visibility( Axismundi_Actor $actor, ?string $visibility, ?int $viewer = null ) {
	global $wpdb;
	if ( ! $actor->is_local() || ( null !== $visibility && ! in_array( $visibility, array( 'public', 'count-only', 'followers', 'private' ), true ) ) ) {
		return new WP_Error( 'ax_actors_follow_collections_visibility', __( 'That Follow collection visibility is invalid.', 'axismundi-actors' ) );
	}
	$viewer = null === $viewer ? get_current_user_id() : $viewer;
	$owner  = $actor->get_local_user_id();
	if ( $viewer <= 0 || ( ! user_can( $viewer, 'manage_options' ) && ( $viewer !== $owner || ! user_can( $viewer, 'edit_posts' ) ) ) ) {
		return new WP_Error( 'ax_actors_policy_permission', __( 'You cannot change that Actor policy.', 'axismundi-actors' ) );
	}
	$done = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Actors repository owns this custom table.
		axismundi_actors_actors_table(),
		array( 'follow_collections_visibility' => $visibility, 'updated_at' => current_time( 'mysql', true ) ),
		array( 'identity_id' => $actor->get_identity_id() ),
		array( '%s', '%s' ),
		array( '%d' )
	);
	return false === $done
		? new WP_Error( 'ax_actors_policy_write', __( 'The Actor policy could not be saved.', 'axismundi-actors' ) )
		: true;
}

/**
 * Record what a remote server says its own Follow collections contain.
 *
 * This is an observation, not a policy: the numbers belong to the other server and we
 * only cache what it published. Passing null for a side stores "unknown" rather than
 * zero, so a server that hides or omits its counts never reads back as an empty
 * account. The timestamp is written either way -- knowing that a fetch happened and
 * came back empty-handed is what stops a refresh loop from retrying every request.
 *
 * @param int      $identity_id Remote identity.
 * @param int|null $followers   totalItems from the followers collection, or null.
 * @param int|null $following   totalItems from the following collection, or null.
 * @return bool
 */
function axismundi_actors_set_remote_follow_totals( int $identity_id, ?int $followers, ?int $following ) : bool {
	global $wpdb;
	if ( $identity_id <= 0 ) {
		return false;
	}
	$now  = current_time( 'mysql', true );
	$done = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Actors repository owns this custom table.
		axismundi_actors_actors_table(),
		array(
			'followers_total'          => null === $followers ? null : max( 0, $followers ),
			'following_total'          => null === $following ? null : max( 0, $following ),
			'follow_counts_fetched_at' => $now,
			'updated_at'               => $now,
		),
		array( 'identity_id' => $identity_id ),
		array( '%d', '%d', '%s', '%s' ),
		array( '%d' )
	);
	return false !== $done;
}

/**
 * Idempotently seed the system Application, and — only when the activating
 * user is a valid administrator — the site-owner Person actor. Never depends on a
 * specific account existing (docs/SPEC.md §4).
 *
 * @return void
 */
function axismundi_actors_seed() : void {
	axismundi_actors_maybe_seed_system_actor();
	$uid = get_current_user_id();
	if ( $uid > 0 && user_can( $uid, 'manage_options' ) ) {
		axismundi_actors_ensure_for_user( $uid );
	}
}

/**
 * On user deletion, tombstone personally attributed identities, not operated Accounts.
 * Never delete the actor
 * (federation identity and back-references must survive).
 *
 * @param int $user_id Deleted user ID.
 * @return void
 */
function axismundi_actors_tombstone_for_user( int $user_id ) : void {
	global $wpdb;
	if ( $user_id <= 0 ) {
		return;
	}
	// Operating an Account is not personal attribution. Only legacy Persons lacking
	// explicit attribution use the compatibility link as a lifecycle fallback.
	$ids = $wpdb->get_col( $wpdb->prepare(
		"SELECT a.identity_id FROM %i a INNER JOIN %i i ON i.id = a.identity_id
		 WHERE i.origin = 'local' AND
		 (a.personal_owner_user_id = %d OR (a.personal_owner_user_id IS NULL AND a.actor_type = 'Person' AND a.local_user_id = %d))",
		axismundi_actors_actors_table(), axismundi_actors_identities_table(), $user_id, $user_id
	) );
	foreach ( $ids as $id ) {
		axismundi_actors_set_status( (int) $id, 'tombstone' );
	}
}
add_action( 'deleted_user', 'axismundi_actors_tombstone_for_user' );
