<?php
/** Operational C2S blob interface; site administration never overrides blob ACLs. */
namespace Axismundi\Jmap\Blobs\Admin;
use Axismundi\Jmap\Blobs;
defined( 'ABSPATH' ) || exit;

add_action( 'admin_menu', static function () : void {
	$hook = add_management_page( 'JMAP Blobs', 'JMAP Blobs', 'read', 'axismundi-jmap-blobs', __NAMESPACE__ . '\\page' );
	add_action( 'admin_enqueue_scripts', static function ( $screen ) use ( $hook ) : void {
		if ( $screen === $hook ) {
			$file = dirname( __DIR__, 3 ) . '/assets/blobs.css';
			wp_enqueue_style( 'ax-jmap-blobs', plugins_url( 'assets/blobs.css', dirname( __DIR__, 3 ) . '/axismundi-jmap.php' ), array(), filemtime( $file ) );
		}
	} );
} );

/** The manager has no original filename: supply an explicit name and the stored media type. */
function download_url( string $account, array $entry ) : string {
	$type = (string) $entry['content_type'];
	$extension = wp_get_default_extension_for_mime_type( strtolower( trim( explode( ';', $type )[0] ) ) );
	$extension = is_string( $extension ) && preg_match( '/\A[a-z0-9]+\z/iD', $extension ) ? $extension : 'bin';
	$name = $entry['blob_id'] . '.' . $extension;
	return add_query_arg( array( '_wpnonce' => wp_create_nonce( 'wp_rest' ), 'type' => $type ), rest_url( \Axismundi\Jmap\Http\REST_NAMESPACE . '/download/' . $account . '/' . $entry['blob_id'] . '/' . rawurlencode( $name ) ) );
}

/** S3 settings. The secret is write-only: it is never printed back, and empty keeps it. */
function s3_fields( ?array $s3 ) : void {
	$locked = 'constants' === Blobs\S3\source();
	$raw = Blobs\S3\raw();
	echo '<fieldset class="ax-jmap-s3"' . ( $locked ? ' disabled' : '' ) . '><legend>' . esc_html__( 'S3-compatible bucket (Cloudflare R2, Amazon S3, MinIO)', 'axismundi-jmap' ) . '</legend>';
	if ( $locked ) { echo '<p class="description">' . esc_html__( 'Configured with AXISMUNDI_JMAP_S3_* constants in wp-config.php; edit them there.', 'axismundi-jmap' ) . '</p>'; }
	$rows = array(
		'endpoint' => array( __( 'Endpoint', 'axismundi-jmap' ), 'https://<account>.r2.cloudflarestorage.com' ),
		'bucket' => array( __( 'Bucket', 'axismundi-jmap' ), '' ),
		'region' => array( __( 'Region', 'axismundi-jmap' ), 'auto' ),
		'prefix' => array( __( 'Key prefix', 'axismundi-jmap' ), 'axismundi-jmap-blob' ),
		'access_key_id' => array( __( 'Access key ID', 'axismundi-jmap' ), '' ),
	);
	foreach ( $rows as $field => [ $label, $placeholder ] ) {
		echo '<p><label for="s3-' . esc_attr( $field ) . '">' . esc_html( $label ) . '</label> <input class="regular-text" id="s3-' . esc_attr( $field ) . '" name="s3_' . esc_attr( $field ) . '" value="' . esc_attr( $raw[ $field ] ) . '" placeholder="' . esc_attr( $placeholder ) . '" autocomplete="off" spellcheck="false"></p>';
	}
	$saved = '' !== $raw['secret_access_key'];
	echo '<p><label for="s3-secret">' . esc_html__( 'Secret access key', 'axismundi-jmap' ) . '</label> <input class="regular-text" type="password" id="s3-secret" name="s3_secret_access_key" value="" autocomplete="new-password" placeholder="' . esc_attr( $saved ? __( 'Saved; leave empty to keep', 'axismundi-jmap' ) : '' ) . '"></p>';
	if ( ! $locked ) { echo '<p class="description">' . esc_html__( 'The secret is stored encrypted with this site\'s auth salt. Rotating the salts requires entering it again.', 'axismundi-jmap' ) . '</p>'; }
	echo '<p class="description">' . esc_html( null === $s3 ? __( 'Not configured.', 'axismundi-jmap' ) : sprintf( /* translators: %s: s3://host/bucket */ __( 'Configured: %s', 'axismundi-jmap' ), Blobs\S3\store_id( $s3 ) ) ) . '</p>';
	// Rows in a bucket the current settings do not name cannot be read until it is configured again.
	global $wpdb;
	$stores = $wpdb->get_results( $wpdb->prepare( "SELECT storage_root, COUNT(*) AS n FROM %i WHERE storage_backend='s3' GROUP BY storage_root", Blobs\table() ), ARRAY_A );
	foreach ( $stores ?: array() as $store ) {
		if ( null !== $s3 && Blobs\S3\store_id( $s3 ) === $store['storage_root'] ) { continue; }
		echo '<p class="notice notice-warning inline">' . esc_html( sprintf( /* translators: 1: blob count, 2: s3://host/bucket */ _n( '%1$d blob is stored in %2$s, which is not configured; it cannot be read until it is.', '%1$d blobs are stored in %2$s, which is not configured; they cannot be read until it is.', (int) $store['n'], 'axismundi-jmap' ), (int) $store['n'], $store['storage_root'] ) ) . '</p>';
	}
	echo '</fieldset>';
}

function page() : void {
	if ( ! current_user_can( 'read' ) ) { return; }
	$accounts = \Axismundi\Jmap\account_actors( get_current_user_id() );
	$selected = isset( $_GET['account'] ) && is_string( $_GET['account'] ) ? sanitize_text_field( wp_unslash( $_GET['account'] ) ) : '';
	$page = isset( $_GET['blob_page'] ) && is_string( $_GET['blob_page'] ) ? max( 1, min( 100000, absint( wp_unslash( $_GET['blob_page'] ) ) ) ) : 1;
	$notice = get_transient( 'ax_jmap_blob_notice_' . get_current_user_id() );
	delete_transient( 'ax_jmap_blob_notice_' . get_current_user_id() );
	echo '<div class="wrap" id="ax-jmap-blobs"><h1>' . esc_html__( 'JMAP Blobs', 'axismundi-jmap' ) . '</h1>';
	if ( is_string( $notice ) ) { echo '<div class="notice notice-info"><p>' . esc_html( $notice ) . '</p></div>'; }
	$verified = get_option( 'ax_jmap_blob_verified', array() );
	$place = Blobs\location();
	$valid = ! is_wp_error( $place ) && ( $verified['probe_version'] ?? 0 ) === Blobs\PROBE_VERSION && ( $verified['root'] ?? '' ) === $place['root'] && ( $verified['layout'] ?? '' ) === Blobs\blob_shard( 'b' . str_repeat( '0', 64 ) ) && ( $verified['checked_at'] ?? 0 ) >= time() - 600;
	echo '<p><strong>' . esc_html( $valid ? __( 'Storage verified', 'axismundi-jmap' ) : __( 'Storage unverified; verification required', 'axismundi-jmap' ) ) . '</strong></p>';
	// Say exactly what the S3 probe covered: the S3 API endpoint only. A bucket can also be public
	// through another hostname (R2's r2.dev subdomain, a custom domain), which this cannot see.
	if ( $valid && 's3-api-unsigned-denied' === ( $verified['mode'] ?? '' ) ) {
		echo '<p>' . esc_html__( 'Checked: the S3 API refuses unsigned reads. Not checked: public access through another hostname (for R2, the r2.dev subdomain and custom domains). Confirm those are off in the provider dashboard.', 'axismundi-jmap' ) . '</p>';
	}
	if ( ! is_wp_error( $place ) && current_user_can( 'manage_options' ) ) { echo '<p><code>' . esc_html( $place['root'] ) . '</code></p>'; }
	if ( current_user_can( 'manage_options' ) ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'ax_jmap_blob_admin' );
		$s3 = Blobs\S3\config();
		echo '<input type="hidden" name="action" value="ax_jmap_blob_admin"><input type="hidden" name="command" value="settings">';
		echo '<p><label for="blob-backend">' . esc_html__( 'Store new blobs in', 'axismundi-jmap' ) . '</label> <select id="blob-backend" name="backend">';
		echo '<option value="fs" ' . selected( Blobs\backend(), 'fs', false ) . '>' . esc_html__( 'Filesystem (private storage root)', 'axismundi-jmap' ) . '</option>';
		echo '<option value="s3" ' . selected( Blobs\backend(), 's3', false ) . '>' . esc_html__( 'S3-compatible bucket', 'axismundi-jmap' ) . '</option></select></p>';
		echo '<p class="description">' . esc_html__( 'Changing this moves nothing: existing blobs stay where they were written and are read from there.', 'axismundi-jmap' ) . '</p>';
		s3_fields( $s3 );
		echo '<label for="blob-root">' . esc_html__( 'Private storage root', 'axismundi-jmap' ) . '</label> <input class="large-text" id="blob-root" name="root" value="' . esc_attr( (string) get_option( 'ax_jmap_blob_root', '' ) ) . '">';
		submit_button( __( 'Save and Verify Storage', 'axismundi-jmap' ) );
		echo '</form>';
	} elseif ( ! $valid ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'ax_jmap_blob_admin' );
		echo '<input type="hidden" name="action" value="ax_jmap_blob_admin"><input type="hidden" name="command" value="verify">';
		submit_button( __( 'Verify Storage', 'axismundi-jmap' ) );
		echo '</form>';
	}
	echo '<form method="get"><input type="hidden" name="page" value="axismundi-jmap-blobs"><label for="blob-account">' . esc_html__( 'Account', 'axismundi-jmap' ) . '</label> <select id="blob-account" name="account"><option value="">' . esc_html__( 'Select Account', 'axismundi-jmap' ) . '</option>';
	foreach ( $accounts as $id => $actor ) { echo '<option value="' . esc_attr( $id ) . '" ' . selected( $selected, $id, false ) . '>' . esc_html( $actor->get_display_name() . ' (' . $id . ')' ) . '</option>'; }
	echo '</select> ';
	submit_button( __( 'Open', 'axismundi-jmap' ), 'secondary', 'submit', false );
	echo '</form>';
	if ( ! isset( $accounts[$selected] ) ) { echo '</div>'; return; }
	echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
	wp_nonce_field( 'ax_jmap_blob_admin' );
	echo '<input type="hidden" name="action" value="ax_jmap_blob_admin"><input type="hidden" name="command" value="upload"><input type="hidden" name="account" value="' . esc_attr( $selected ) . '"><input type="file" name="blob" required aria-label="' . esc_attr__( 'File', 'axismundi-jmap' ) . '">';
	submit_button( __( 'Upload', 'axismundi-jmap' ), 'primary', 'submit', false, $valid ? array() : array( 'disabled' => 'disabled' ) );
	echo '</form><table class="widefat striped"><thead><tr><th>blobId</th><th>' . esc_html__( 'Type', 'axismundi-jmap' ) . '</th><th>' . esc_html__( 'Size', 'axismundi-jmap' ) . '</th><th>' . esc_html__( 'Actions', 'axismundi-jmap' ) . '</th></tr></thead><tbody>';
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE account_identity_id=%d AND uploader_user_id=%d ORDER BY created_at DESC,blob_id DESC LIMIT 51 OFFSET %d', Blobs\uploads_table(), $accounts[$selected]->get_identity_id(), get_current_user_id(), ( $page - 1 ) * 50 ), ARRAY_A );
	foreach ( array_slice( $rows ?: array(), 0, 50 ) as $entry ) {
		// Referenced bytes need their referencing object's ACL, even in the upload history.
		if ( is_wp_error( Blobs\row( $selected, $entry['blob_id'] ) ) ) { continue; }
		$url = download_url( $selected, $entry );
		echo '<tr><td class="blob-id"><code>' . esc_html( $entry['blob_id'] ) . '</code></td><td>' . esc_html( $entry['content_type'] ) . '</td><td>' . esc_html( size_format( (int) $entry['size'] ) ) . '</td><td><a href="' . esc_url( $url ) . '">' . esc_html__( 'Download', 'axismundi-jmap' ) . '</a><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'ax_jmap_blob_admin' );
		echo '<input type="hidden" name="action" value="ax_jmap_blob_admin"><input type="hidden" name="command" value="delete"><input type="hidden" name="account" value="' . esc_attr( $selected ) . '"><input type="hidden" name="blob_id" value="' . esc_attr( $entry['blob_id'] ) . '">';
		submit_button( __( 'Delete', 'axismundi-jmap' ), 'delete', 'submit', false );
		echo '</form></td></tr>';
	}
	echo '</tbody></table><div class="tablenav"><div class="tablenav-pages">';
	foreach ( array( $page - 1 => __( 'Previous', 'axismundi-jmap' ), $page + 1 => __( 'Next', 'axismundi-jmap' ) ) as $target => $label ) {
		if ( $target < 1 || ( $target > $page && count( $rows ?: array() ) <= 50 ) ) { continue; }
		echo '<a class="button" href="' . esc_url( add_query_arg( array( 'page' => 'axismundi-jmap-blobs', 'account' => $selected, 'blob_page' => $target ), admin_url( 'tools.php' ) ) ) . '">' . esc_html( $label ) . '</a> ';
	}
	echo '</div></div></div>';
}

function action() : void {
	$input = static fn( $key ) => isset( $_POST[$key] ) && is_string( $_POST[$key] ) ? sanitize_text_field( wp_unslash( $_POST[$key] ) ) : '';
	if ( ! current_user_can( 'read' ) || ! wp_verify_nonce( $input( '_wpnonce' ), 'ax_jmap_blob_admin' ) ) { wp_die( esc_html__( 'Permission denied.', 'axismundi-jmap' ), '', array( 'response' => 403 ) ); }
	$account = $input( 'account' ); $command = $input( 'command' );
	$result = Blobs\failure( 'Unknown command.', 400 );
	if ( 'settings' === $command && current_user_can( 'manage_options' ) ) {
		// Everything is checked against the candidate in memory first; settings are written only after
		// it passes, under the lock S3 uploads take to record rows. No request ever sees an unverified
		// bucket, key, root or backend, and a failure changes nothing, so there is nothing to roll back.
		$backend = 's3' === $input( 'backend' ) ? 's3' : 'fs';
		$root = $input( 'root' );
		$candidate = null;
		$result = true;
		if ( 'settings' === Blobs\S3\source() && ( '' !== $input( 's3_endpoint' ) || '' !== $input( 's3_bucket' ) ) ) {
			$fields = array();
			foreach ( Blobs\S3\FIELDS as $field ) { $fields[ $field ] = $input( 's3_' . $field ); }
			// sanitize_text_field() would strip percent-octets; take the secret verbatim, minus control characters.
			$secret = isset( $_POST['s3_secret_access_key'] ) && is_string( $_POST['s3_secret_access_key'] ) ? trim( wp_unslash( $_POST['s3_secret_access_key'] ) ) : '';
			$fields['secret_access_key'] = preg_match( '/[\x00-\x1f\x7f]/', $secret ) ? '' : $secret;
			$candidate = Blobs\S3\candidate( $fields );
			if ( is_wp_error( $candidate ) ) { $result = $candidate; $candidate = null; }
		}
		// Rows record their store and are only read from it; judged from the rows, so this holds
		// even when the saved secret can no longer be decrypted.
		$stranded = static function () use ( &$candidate ) {
			if ( null === $candidate ) { return true; }
			$others = Blobs\s3_stores_except( Blobs\S3\store_id( $candidate['config'] ) );
			if ( is_wp_error( $others ) ) { return $others; }
			if ( ! $others ) { return true; }
			$list = implode( ', ', array_map( static fn( $store, $count ) => $count . ' in ' . $store, array_keys( $others ), $others ) );
			return new \WP_Error( 'ax_jmap_blob', sprintf( 'Blobs are stored elsewhere (%s); changing the endpoint or bucket would make them unreadable.', $list ) );
		};
		if ( ! is_wp_error( $result ) ) { $result = $stranded(); }
		// Saved S3 settings are what existing S3 rows are read with, so probe them even when new blobs go to the filesystem.
		if ( ! is_wp_error( $result ) && null !== $candidate && 'fs' === $backend ) { $probe = Blobs\verify_s3( $candidate['config'] ); if ( is_wp_error( $probe ) ) { $result = $probe; } }
		// Probed only; the active verification record stays with the saved settings until they change.
		$verified = is_wp_error( $result ) ? null : Blobs\verify_storage( $backend, $root, $candidate['config'] ?? null );
		if ( is_wp_error( $verified ) ) { $result = $verified; }
		if ( ! is_wp_error( $result ) ) {
			if ( ! Blobs\store_lock() ) {
				$result = new \WP_Error( 'ax_jmap_blob', 'Uploads are recording blobs; try again.' );
			} else {
				try {
					// Again under the lock: an upload may have recorded a row while the probe ran.
					$result = $stranded();
					if ( ! is_wp_error( $result ) ) {
						if ( null !== $candidate ) { Blobs\S3\commit( $candidate ); }
						update_option( 'ax_jmap_blob_root', $root, false );
						update_option( 'ax_jmap_blob_backend', $backend, false );
						// The record changes together with the settings it describes.
						update_option( 'ax_jmap_blob_verified', $verified, false );
					}
				} finally {
					Blobs\store_unlock();
				}
			}
		}
	} elseif ( 'verify' === $command ) { $result = Blobs\verify_storage();
	} elseif ( 'upload' === $command ) {
		$file = isset( $_FILES['blob'] ) && is_array( $_FILES['blob'] ) ? $_FILES['blob'] : array();
		if ( is_string( $file['tmp_name'] ?? null ) && is_string( $file['name'] ?? null ) && is_string( $file['type'] ?? null ) && is_int( $file['error'] ?? null ) ) {
			$file['name'] = sanitize_file_name( $file['name'] );
			$file['type'] = sanitize_mime_type( $file['type'] );
			$result = Blobs\store( $account, $file, true );
		}
	} elseif ( 'delete' === $command ) { $result = Blobs\remove( $account, $input( 'blob_id' ) ); }
	set_transient( 'ax_jmap_blob_notice_' . get_current_user_id(), is_wp_error( $result ) ? $result->get_error_message() : __( 'Completed.', 'axismundi-jmap' ), MINUTE_IN_SECONDS );
	wp_safe_redirect( add_query_arg( array( 'page' => 'axismundi-jmap-blobs', 'account' => $account ), admin_url( 'tools.php' ) ) );
	exit;
}
add_action( 'admin_post_ax_jmap_blob_admin', __NAMESPACE__ . '\\action' );
