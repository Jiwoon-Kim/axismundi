<?php
/**
 * Phase 4a — actor activation & profile management (admin surfaces).
 *
 * Surfaces: a read-only summary panel on profile.php / user-edit; an Actor status
 * column on users.php; and Accounts screens holding the activation wizard,
 * profiles, remote lookup and managed-Actor administration.
 * Activation is a **dedicated nonce'd POST action** (never mixed into the
 * profile.php save), so registering the immutable handle and flipping visibility is
 * one explicit, capability-checked act. No forced login redirect. Avatar / header /
 * translations are Phase 4b/4d — shown here only as notices, never saved.
 *
 * @package AxismundiActors
 */

defined( 'ABSPATH' ) || exit;

/**
 * May the viewer edit this Actor? A direct grant relaxes the site capability
 * requirement from manage_options to read; attribution alone grants nothing.
 *
 * @param Axismundi_Actor $actor   Actor.
 * @param int|null        $viewer  Viewer; defaults to current user.
 * @return bool
 */
function axismundi_actors_can_manage( Axismundi_Actor $actor, ?int $viewer = null ) : bool {
	$viewer = null === $viewer ? get_current_user_id() : $viewer;
	if ( $viewer <= 0 || ! get_userdata( $viewer ) || ! $actor->is_local() || 'tombstone' === $actor->get_status() || ! axismundi_actors_account_access_ready() ) {
		return false;
	}
	// Profile recovery is allowed while disabled; acting/signing remain unavailable.
	global $wpdb;
	$role = (string) $wpdb->get_var( $wpdb->prepare( "SELECT role FROM %i WHERE identity_id = %d AND principal_kind = 'wp_user' AND principal_id = %d", axismundi_actors_managers_table(), $actor->get_identity_id(), $viewer ) );
	return user_can( $viewer, axismundi_actors_principal_role_rank( $role ) > 0 ? 'read' : 'manage_options' );
}

/**
 * Sanitize a posted list of profile-link URLs.
 *
 * Extracted so the audit can call the expression the handler actually runs. It
 * was written inline first and the regression test re-typed an equivalent one
 * beside it; within a single commit the two had diverged, and the test went on
 * passing while testing nothing that shipped.
 *
 * `esc_url_raw()` is not array-safe -- given one it reaches `ltrim()` and throws
 * -- so `profile_field_url[0][]=` would be a fatal on a form any browser can
 * send. Dropping non-scalars first means it only ever sees strings, and
 * `array_filter()` preserves keys, so a dropped element leaves a hole rather
 * than shifting the rest out of step with the names the caller reads by
 * position.
 *
 * Not `sanitize_text_field()`, which is array-safe and looks like the obvious
 * partner to the names beside it: it strips percent encoding, so
 * `https://example.test/%ED%95%9C` becomes `https://example.test/` and every
 * non-ASCII path breaks silently.
 *
 * @param array<int|string,mixed> $values Unslashed posted values.
 * @return array<int|string,string>
 */
function axismundi_actors_sanitize_url_list( array $values ) : array {
	return array_map( 'esc_url_raw', array_map( 'trim', array_filter( $values, 'is_scalar' ) ) );
}

/**
 * Authorize first, then create -- the only place that does both.
 *
 * Creating an actor is a write, so it must not happen until the caller is known
 * to be allowed. A nonce does not establish that: any logged-in user can mint a
 * nonce for any action string, so `check_admin_referer()` proves the request
 * came from this user's own session and nothing about whether they may act on
 * the target. That is the whole distinction, and having it in two places is how
 * it came to be applied in one of them: the render path was fixed while the
 * activation POST kept creating before checking, leaving an empty actor row for
 * an arbitrary user behind a 403.
 *
 * Returns the existing actor, a newly created one, or a WP_Error the caller
 * turns into whatever refusal fits its surface.
 *
 * @param int $user_id Owner.
 * @return Axismundi_Actor|WP_Error
 */
function axismundi_actors_authorize_user_actor( int $user_id ) {
	// E: legacy User activation API. The Account-scoped profile screen never calls it.
	$refused = new WP_Error( 'ax_actors_cannot_manage', __( 'You cannot manage this actor profile.', 'axismundi-actors' ) );

	if ( $user_id <= 0 ) {
		return $refused;
	}

	$actor = axismundi_actors_get_for_user( $user_id );

	if ( $actor instanceof Axismundi_Actor ) {
		return axismundi_actors_can_manage( $actor ) ? $actor : $refused;
	}

	if ( ! axismundi_actors_can_manage_user_actor( $user_id ) ) {
		return $refused;
	}

	return axismundi_actors_ensure_for_user( $user_id );
}

/**
 * Whether a viewer could manage the user-scope actor belonging to a user.
 *
 * The same rule `axismundi_actors_can_manage()` applies to a Person actor, but
 * expressed against the user rather than the actor object, so it can be asked
 * BEFORE the actor exists. The management screen needs exactly that: it must
 * decide whether to show the activation wizard without creating anything, and
 * the actor is created later by the nonce-checked POST the wizard submits.
 *
 * @param int      $user_id Owner.
 * @param int|null $viewer  Viewer; defaults to current user.
 * @return bool
 */
function axismundi_actors_can_manage_user_actor( int $user_id, ?int $viewer = null ) : bool {
	$viewer = null === $viewer ? get_current_user_id() : $viewer;
	if ( $viewer <= 0 || $user_id <= 0 || ! get_userdata( $viewer ) || ! get_userdata( $user_id ) ) {
		return false;
	}
	$actor = axismundi_actors_get_for_user( $user_id );
	if ( $actor instanceof Axismundi_Actor ) {
		return axismundi_actors_can_manage( $actor, $viewer );
	}
	if ( user_can( $viewer, 'manage_options' ) ) {
		return true;
	}
	return $user_id === $viewer && user_can( $viewer, 'read' );
}

/** @return string The Actor Profile admin screen URL, optionally for a user. */
function axismundi_actors_admin_url( int $user_id = 0 ) : string {
	$args = array( 'page' => 'axismundi-actor-profile' );
	if ( $user_id > 0 ) {
		$args['user_id'] = $user_id;
	}
	return add_query_arg( $args, admin_url( 'admin.php' ) );
}

/** @return string Remote Actor lookup/cache screen URL. */
function axismundi_actors_remote_admin_url() : string {
	return axismundi_actors_account_admin_url( 'axismundi-remote-actors' );
}

/**
 * @return string Managed actor administration URL, optionally selecting one actor.
 *
 * One screen for every managed actor. A Group and an Organization differ in what they mean on the
 * wire, not in how they are administered: both are actors nobody logs in as, both are run through
 * the manager relation, and both publish under a handle of their own.
 */
function axismundi_actors_managed_actors_admin_url( int $identity_id = 0 ) : string {
	$args = array( 'page' => 'axismundi-managed-actors' );
	if ( $identity_id > 0 ) {
		$args['group_id'] = $identity_id;
	}
	return add_query_arg( $args, admin_url( 'admin.php' ) );
}

/** @return string Identity-pinned profile URL, independent of legacy classifications. */
function axismundi_actors_management_back_url( Axismundi_Actor $actor ) : string {
	return add_query_arg( 'identity_id', $actor->get_identity_id(), axismundi_actors_admin_url() );
}

/**
 * Human status label for an actor (or a not-activated user).
 *
 * @param Axismundi_Actor|null $actor Actor.
 * @return string
 */
function axismundi_actors_status_label( ?Axismundi_Actor $actor ) : string {
	if ( ! $actor instanceof Axismundi_Actor || ! $actor->is_handle_locked() ) {
		return __( 'Not activated', 'axismundi-actors' );
	}
	switch ( $actor->get_status() ) {
		case 'public':
			return __( 'Public', 'axismundi-actors' );
		case 'tombstone':
			return __( 'Tombstone', 'axismundi-actors' );
		case 'disabled':
			return __( 'Disabled', 'axismundi-actors' );
		default:
			return __( 'Disabled', 'axismundi-actors' );
	}
}

/* -------------------------------------------------------------------------- *
 * profile.php / user-edit summary panel (read-only; links to the screen).
 * -------------------------------------------------------------------------- */

/**
 * @param WP_User $user Edited user.
 * @return void
 */
function axismundi_actors_profile_panel( WP_User $user ) : void {
	if ( ! current_user_can( 'edit_user', $user->ID ) ) { return; }
	echo '<h2>' . esc_html__( 'Account Session', 'axismundi-actors' ) . '</h2>';
	echo '<h3>' . esc_html__( 'Connected Actors', 'axismundi-actors' ) . '</h3>';
	$accounts = axismundi_actors_accounts_for_user( (int) $user->ID );
	if ( ! $accounts ) {
		echo '<p>' . esc_html__( 'No connected Actors.', 'axismundi-actors' ) . '</p>';
	} else {
		echo '<ul>';
		foreach ( $accounts as $actor ) {
			$role = axismundi_actors_account_role( $actor->get_identity_id(), (int) $user->ID );
			echo '<li><strong>' . esc_html( $actor->get_display_name() ) . '</strong> <code>' . esc_html( $actor->get_uri() ) . '</code>';
			if ( $role ) { echo ' &middot; ' . esc_html( $role ); }
			echo '</li>';
		}
		echo '</ul>';
	}
	if ( (int) $user->ID === get_current_user_id() ) {
		echo '<p><a href="' . esc_url( axismundi_actors_account_admin_url( 'axismundi-managed-actors' ) ) . '">' . esc_html__( 'Managed actors', 'axismundi-actors' ) . '</a></p>';
	}
	if ( has_action( 'axismundi_actors_account_session_panel' ) ) {
		do_action( 'axismundi_actors_account_session_panel', (int) $user->ID );
	}
}
add_action( 'show_user_profile', 'axismundi_actors_profile_panel' );
add_action( 'edit_user_profile', 'axismundi_actors_profile_panel' );

/* -------------------------------------------------------------------------- *
 * Dedicated Accounts > Actor Profile screen (wizard + management).
 * -------------------------------------------------------------------------- */

/** @return void */
function axismundi_actors_register_admin_pages() : void {
	$profile_hook = add_submenu_page(
		axismundi_actors_menu_slug(),
		__( 'Actor Profile', 'axismundi-actors' ), __( 'Actor Profile', 'axismundi-actors' ),
		'read', 'axismundi-actor-profile', 'axismundi_actors_render_admin_page'
	);
	if ( $profile_hook ) {
		add_action( 'load-' . $profile_hook, static function () : void {
			global $title;
			$title = __( 'Actor Profile', 'axismundi-actors' );
		} );
	}
	add_submenu_page(
		axismundi_actors_menu_slug(),
		__( 'Remote Actors', 'axismundi-actors' ),
		__( 'Remote Actors', 'axismundi-actors' ),
		'manage_options',
		'axismundi-remote-actors',
		'axismundi_actors_render_remote_admin_page'
	);
	add_submenu_page(
		axismundi_actors_menu_slug(),
		__( 'Managed actors', 'axismundi-actors' ),
		__( 'Managed actors', 'axismundi-actors' ),
		'read',
		'axismundi-managed-actors',
		'axismundi_actors_render_managed_actors_page'
	);
}
add_action( 'admin_menu', 'axismundi_actors_register_admin_pages', 6 );

/** Render the managed actor creation and profile-management surface. */
function axismundi_actors_render_managed_actors_page() : void {
	if ( ! current_user_can( 'read' ) ) {
		wp_die( esc_html__( 'You cannot manage actors.', 'axismundi-actors' ), '', array( 'response' => 403 ) );
	}
	$user_id = get_current_user_id();
	$is_site_admin = current_user_can( 'manage_options' );
	$managed_actors = array_values( array_filter( axismundi_actors_accounts_for_principal( 'wp_user', $user_id ),
			static fn( Axismundi_Actor $actor ) : bool => $actor->has_principals()
		) );
	$all_groups       = $is_site_admin ? axismundi_actors_list_all_managed_actors() : array();
	$selected_id = isset( $_GET['group_id'] ) ? absint( $_GET['group_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only selection.
	$selected = $selected_id > 0 ? axismundi_actors_get_by_identity( $selected_id ) : null;
	$selected_is_manager = $selected instanceof Axismundi_Actor && axismundi_actors_can_manage( $selected, $user_id );
	if ( ! $selected instanceof Axismundi_Actor || ! $selected->has_principals() || ( ! $is_site_admin && ! $selected_is_manager ) ) {
		$selected = null;
	}
	$selected_is_manager = $selected instanceof Axismundi_Actor && axismundi_actors_can_manage( $selected, $user_id );
	$is_selected_public = $selected instanceof Axismundi_Actor && axismundi_actors_is_public_profile( $selected );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Managed actors', 'axismundi-actors' ); ?></h1>
		<?php axismundi_actors_admin_notice(); ?>
		<?php if ( $selected instanceof Axismundi_Actor ) : ?>
			<p><a href="<?php echo esc_url( axismundi_actors_managed_actors_admin_url() ); ?>">&larr; <?php esc_html_e( 'All managed actors', 'axismundi-actors' ); ?></a></p>
			<h2><?php echo esc_html( $selected->get_display_name() ?: '@' . $selected->get_preferred_username() ); ?></h2>
			<table class="form-table" role="presentation">
				<tr><th scope="row"><?php esc_html_e( 'Handle', 'axismundi-actors' ); ?></th><td><code>@<?php echo esc_html( $selected->get_preferred_username() ); ?></code></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Identity URI', 'axismundi-actors' ); ?></th><td><code><?php echo esc_html( $selected->get_uri() ); ?></code></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Status', 'axismundi-actors' ); ?></th><td><strong><?php echo esc_html( axismundi_actors_status_label( $selected ) ); ?></strong><?php if ( axismundi_actors_is_public_profile( $selected ) && '' !== $selected->get_profile_url() ) : ?> · <a href="<?php echo esc_url( $selected->get_profile_url() ); ?>"><?php esc_html_e( 'View public profile', 'axismundi-actors' ); ?></a><?php endif; ?></td></tr>
			</table>
			<?php if ( ! $selected_is_manager && $is_site_admin ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="axismundi_actors_claim_managed_group"><input type="hidden" name="identity_id" value="<?php echo esc_attr( (string) $selected->get_identity_id() ); ?>">
					<?php wp_nonce_field( 'ax_actors_claim_managed_group_' . $selected->get_identity_id() ); ?>
					<?php submit_button( __( 'Register myself as manager', 'axismundi-actors' ), 'secondary' ); ?>
				</form>
			<?php elseif ( $selected_is_manager ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="axismundi_actors_set_managed_group_visibility">
				<input type="hidden" name="identity_id" value="<?php echo esc_attr( (string) $selected->get_identity_id() ); ?>">
				<?php wp_nonce_field( 'ax_actors_managed_visibility_' . $selected->get_identity_id() ); ?>
				<input type="hidden" name="status" value="<?php echo $is_selected_public ? 'disabled' : 'public'; ?>">
				<?php submit_button( $is_selected_public ? __( 'Disable Actor', 'axismundi-actors' ) : __( 'Enable Actor', 'axismundi-actors' ), 'secondary' ); ?>
			</form>
			<?php axismundi_actors_media_form( $selected ); ?>
			<?php axismundi_actors_text_form( $selected ); ?>
			<?php axismundi_actors_profile_fields_form( $selected ); ?>
			<?php axismundi_actors_managers_form( $selected ); ?>
			<?php do_action( 'axismundi_actors_managed_group_admin_sections', $selected ); ?>
			<?php do_action( 'axismundi_actors_collection_admin_panel', $selected ); ?>
			<?php do_action( 'axismundi_actors_author_panel', $selected ); ?>
			<?php endif; ?>
		<?php else : ?>
			<?php if ( current_user_can( 'edit_posts' ) ) : ?>
			<h2><?php esc_html_e( 'Create a managed actor', 'axismundi-actors' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="axismundi_actors_create_managed_actor">
				<?php wp_nonce_field( 'ax_actors_create_managed_group' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Kind', 'axismundi-actors' ); ?></th>
						<td>
							<?php
							/*
							 * Permanent, because the handle and the identity are. What a peer has cached as an
							 * Organization does not quietly become a Group, and the three mean different things
							 * on the wire: a Group has members and carries their posts, an Organization is a
							 * single entity that is not a person, and a Service publishes on a system's behalf.
							 */
							foreach (
								array(
									'Organization' => __( 'Organization — a company, institution, department, or association', 'axismundi-actors' ),
									'Group'        => __( 'Group — a community whose members post to it', 'axismundi-actors' ),
									'Service'      => __( 'Service — an automated publisher, such as a data feed', 'axismundi-actors' ),
								) as $ax_kind => $ax_kind_label
							) :
								?>
								<label style="display:block;margin-bottom:.35em">
									<input type="radio" name="actor_type" value="<?php echo esc_attr( $ax_kind ); ?>"<?php checked( 'Organization', $ax_kind ); ?>>
									<?php echo esc_html( $ax_kind_label ); ?>
								</label>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'Cannot be changed later, because peers cache what this actor is.', 'axismundi-actors' ); ?></p>
						</td>
					</tr>
					<?php axismundi_actors_render_group_profile_field(); ?>
					<tr><th scope="row"><label for="ax-managed-group-handle"><?php esc_html_e( 'Handle', 'axismundi-actors' ); ?></label></th><td><input id="ax-managed-group-handle" name="handle" type="text" class="regular-text"><?php axismundi_actors_handle_domain_suffix(); ?><?php axismundi_actors_handle_check_button(); ?><p class="description"><?php esc_html_e( 'Optional WebFinger slug. Lowercase letters, numbers, and underscores only.', 'axismundi-actors' ); ?></p></td></tr>
					<tr><th scope="row"><label for="ax-managed-group-name"><?php esc_html_e( 'Name', 'axismundi-actors' ); ?></label></th><td><input id="ax-managed-group-name" name="name" type="text" class="regular-text" required></td></tr>
					<tr><th scope="row"><label for="ax-managed-group-summary"><?php esc_html_e( 'Summary', 'axismundi-actors' ); ?></label></th><td><textarea id="ax-managed-group-summary" name="summary" rows="4" class="large-text"></textarea></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Visibility', 'axismundi-actors' ); ?></th><td><label><input type="radio" name="visibility" value="public" checked> <?php esc_html_e( 'Public', 'axismundi-actors' ); ?></label><br><label><input type="radio" name="visibility" value="disabled"> <?php esc_html_e( 'Disabled', 'axismundi-actors' ); ?></label></td></tr>
				</table>
				<?php submit_button( __( 'Create actor', 'axismundi-actors' ) ); ?>
			</form>
			<?php endif; ?>
			<h2><?php esc_html_e( 'My managed accounts', 'axismundi-actors' ); ?></h2>
			<?php if ( empty( $managed_actors ) ) : ?>
				<p class="description"><?php esc_html_e( 'No managed accounts.', 'axismundi-actors' ); ?></p>
			<?php else : ?>
				<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Name', 'axismundi-actors' ); ?></th><th><?php esc_html_e( 'Handle', 'axismundi-actors' ); ?></th><th><?php esc_html_e( 'Status', 'axismundi-actors' ); ?></th></tr></thead><tbody>
				<?php foreach ( $managed_actors as $group ) : ?><tr><td><a href="<?php echo esc_url( axismundi_actors_managed_actors_admin_url( $group->get_identity_id() ) ); ?>"><?php echo esc_html( $group->get_display_name() ?: __( 'Untitled Group', 'axismundi-actors' ) ); ?></a></td><td><code>@<?php echo esc_html( $group->get_preferred_username() ); ?></code></td><td><?php echo esc_html( axismundi_actors_status_label( $group ) ); ?></td></tr><?php endforeach; ?>
				</tbody></table>
			<?php endif; ?>
			<?php if ( $is_site_admin && ! empty( $all_groups ) ) : ?>
				<h2><?php esc_html_e( 'All local managed actors', 'axismundi-actors' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Site-administrator recovery list. Register yourself as manager from a Group record before changing it.', 'axismundi-actors' ); ?></p>
				<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Name', 'axismundi-actors' ); ?></th><th><?php esc_html_e( 'Handle', 'axismundi-actors' ); ?></th><th><?php esc_html_e( 'Status', 'axismundi-actors' ); ?></th></tr></thead><tbody>
				<?php foreach ( $all_groups as $group ) : ?><tr><td><a href="<?php echo esc_url( axismundi_actors_managed_actors_admin_url( $group->get_identity_id() ) ); ?>"><?php echo esc_html( $group->get_display_name() ?: __( 'Untitled Group', 'axismundi-actors' ) ); ?></a></td><td><code>@<?php echo esc_html( $group->get_preferred_username() ); ?></code></td><td><?php echo esc_html( axismundi_actors_status_label( $group ) ); ?></td></tr><?php endforeach; ?>
				</tbody></table>
			<?php endif; ?>
		<?php endif; ?>
	</div>
	<?php
}

/**
 * Remote Actor lookup and cache inspector. Network writes happen only through the
 * nonce-protected POST action below; this renderer is read-only.
 *
 * @return void
 */
function axismundi_actors_render_remote_admin_page() : void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You cannot inspect remote Actors.', 'axismundi-actors' ), '', array( 'response' => 403 ) );
	}
	$selected_id  = isset( $_GET['actor_id'] ) ? absint( $_GET['actor_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only selection.
	$selected     = $selected_id > 0 ? axismundi_actors_get_by_identity( $selected_id ) : null;
	$actor_search = isset( $_GET['ax_actor_search'] ) ? sanitize_text_field( wp_unslash( $_GET['ax_actor_search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only search.
	$actor_page   = isset( $_GET['ax_actor_page'] ) ? max( 1, absint( $_GET['ax_actor_page'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination.
	$actor_total  = axismundi_actors_count_remote_actors( $actor_search );
	$actor_pages  = max( 1, (int) ceil( $actor_total / 50 ) );
	$actor_page   = min( $actor_page, $actor_pages );
	$remote_actors = axismundi_actors_get_remote_actors( 50, ( $actor_page - 1 ) * 50, $actor_search );
	/* translators: %s: number of cached remote Actors. */
	$actor_count_label = sprintf( _n( '%s item', '%s items', $actor_total, 'axismundi-actors' ), number_format_i18n( $actor_total ) );
	if ( $selected instanceof Axismundi_Actor && $selected->is_local() ) {
		$selected = null;
	}
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Remote Actors', 'axismundi-actors' ); ?></h1>
		<?php axismundi_actors_remote_admin_notice(); ?>
		<p><?php esc_html_e( 'Resolve an acct address, a /@handle profile URL, or a canonical ActivityStreams Actor URL. A successful lookup ensures the Actor and instance caches exist.', 'axismundi-actors' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="axismundi_actors_discover_remote">
			<?php wp_nonce_field( 'ax_actors_discover_remote' ); ?>
			<p class="search-box">
				<label class="screen-reader-text" for="ax-remote-actor-input"><?php esc_html_e( 'Remote Actor address', 'axismundi-actors' ); ?></label>
				<input id="ax-remote-actor-input" type="search" name="remote_actor" class="regular-text" placeholder="@user@example.social or https://example.social/@user" required>
				<?php submit_button( __( 'Fetch Actor', 'axismundi-actors' ), 'primary', 'submit', false ); ?>
			</p>
		</form>

		<?php if ( $selected instanceof Axismundi_Actor ) : ?>
			<?php axismundi_actors_render_remote_actor_detail( $selected ); ?>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Cached remote Actors', 'axismundi-actors' ); ?></h2>
		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="axismundi-remote-actors">
			<label class="screen-reader-text" for="ax-remote-actor-search"><?php esc_html_e( 'Search cached remote Actors', 'axismundi-actors' ); ?></label>
			<input id="ax-remote-actor-search" type="search" name="ax_actor_search" value="<?php echo esc_attr( $actor_search ); ?>" placeholder="<?php esc_attr_e( 'Handle, name, or Actor URI', 'axismundi-actors' ); ?>">
			<?php submit_button( __( 'Search cached Actors', 'axismundi-actors' ), 'secondary', 'submit', false ); ?>
			<span class="displaying-num"><?php echo esc_html( $actor_count_label ); ?></span>
		</form>
		<?php axismundi_actors_render_remote_actor_table( $remote_actors ); ?>
		<?php if ( $actor_pages > 1 ) : ?>
			<div class="tablenav"><div class="tablenav-pages">
				<?php
				echo wp_kses_post(
					paginate_links(
						array(
							'base'      => add_query_arg( array( 'ax_actor_page' => '%#%', 'ax_actor_search' => $actor_search ), axismundi_actors_remote_admin_url() ),
							'format'    => '',
							'current'   => $actor_page,
							'total'     => $actor_pages,
							'prev_text' => __( '&laquo; Previous', 'axismundi-actors' ),
							'next_text' => __( 'Next &raquo;', 'axismundi-actors' ),
						)
					)
				);
				?>
			</div></div>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Cached instances', 'axismundi-actors' ); ?></h2>
		<?php axismundi_actors_render_instance_table( axismundi_actors_get_instances() ); ?>

		<h2><?php esc_html_e( 'Remote image cache', 'axismundi-actors' ); ?></h2>
		<p><?php esc_html_e( 'Preview or purge all cached remote avatar/header mappings. Physical files are removed only when no Actor still references their content hash.', 'axismundi-actors' ); ?></p>
		<?php
		$ax_asset_due       = axismundi_actors_asset_due_count();
		$ax_asset_scheduled = wp_next_scheduled( 'axismundi_actors_process_asset_batch' );
		$ax_asset_worker_status = sprintf(
			/* translators: 1: number of due image-cache rows, 2: scheduled UTC time or not scheduled. */
			__( 'Worker status: %1$s due; next run %2$s.', 'axismundi-actors' ),
			number_format_i18n( $ax_asset_due ),
			false === $ax_asset_scheduled ? __( 'not scheduled', 'axismundi-actors' ) : gmdate( 'Y-m-d H:i:s', $ax_asset_scheduled ) . ' UTC'
		);
		?>
		<p><strong><?php echo esc_html( $ax_asset_worker_status ); ?></strong></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="axismundi_actors_asset_settings">
			<?php wp_nonce_field( 'ax_actors_asset_settings' ); ?>
			<label><input type="checkbox" name="webp_enabled" value="1" <?php checked( axismundi_actors_asset_webp_enabled() ); ?>> <?php esc_html_e( 'Generate WebP candidates when they are smaller than JPEG/PNG', 'axismundi-actors' ); ?></label>
			<p class="description"><?php esc_html_e( 'Disabled by default to reduce image-processing cost. Changing this queues an asynchronous cache rebuild.', 'axismundi-actors' ); ?></p>
			<?php submit_button( __( 'Save image settings', 'axismundi-actors' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php axismundi_actors_render_asset_cache_action( 'inspect', 'all', '', __( 'Preview full cache purge', 'axismundi-actors' ) ); ?>
		<?php axismundi_actors_render_asset_cache_action( 'purge', 'all', '', __( 'Purge full image cache', 'axismundi-actors' ), true ); ?>
	</div>
	<?php
}

/** Remote lookup-specific success/error notice. */
function axismundi_actors_remote_admin_notice() : void {
	if ( isset( $_GET['ax_actor_done'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only status flag.
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Remote Actor and instance cache updated.', 'axismundi-actors' ) . '</p></div>';
	}
	if ( isset( $_GET['ax_actor_error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- escaped display-only message.
		echo '<div class="notice notice-error"><p>' . esc_html( rawurldecode( sanitize_text_field( wp_unslash( $_GET['ax_actor_error'] ) ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}
	if ( isset( $_GET['ax_asset_rows'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only operation result.
		$rows = absint( $_GET['ax_asset_rows'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$dirs = isset( $_GET['ax_asset_dirs'] ) ? absint( $_GET['ax_asset_dirs'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		/* translators: 1: number of cache mappings, 2: number of content directories. */
		echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( sprintf( __( 'Remote image cache operation: %1$d mapping(s), %2$d content directorie(s).', 'axismundi-actors' ), $rows, $dirs ) ) . '</p></div>';
	}
}

/**
 * @param string $operation refresh|inspect|purge.
 * @param string $scope actor|instance|all.
 * @param string $value Identity id or host.
 * @param string $label Button label.
 * @param bool   $destructive Whether to require browser confirmation.
 */
function axismundi_actors_render_asset_cache_action( string $operation, string $scope, string $value, string $label, bool $destructive = false ) : void {
	$confirm = $destructive ? "return window.confirm('" . esc_js( __( 'Purge this remote image cache scope?', 'axismundi-actors' ) ) . "');" : '';
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin:8px 8px 8px 0;">
		<input type="hidden" name="action" value="axismundi_actors_asset_cache">
		<input type="hidden" name="operation" value="<?php echo esc_attr( $operation ); ?>">
		<input type="hidden" name="scope" value="<?php echo esc_attr( $scope ); ?>">
		<input type="hidden" name="scope_value" value="<?php echo esc_attr( $value ); ?>">
		<?php wp_nonce_field( 'ax_actors_asset_cache' ); ?>
		<button type="submit" class="button<?php echo $destructive ? ' button-link-delete' : ''; ?>"<?php echo '' !== $confirm ? ' onclick="' . esc_attr( $confirm ) . '"' : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- complete attribute is escaped. ?>><?php echo esc_html( $label ); ?></button>
	</form>
	<?php
}

/**
 * Human label for a tri-state policy flag: unreported (NULL) is shown distinctly from
 * an explicit yes/no so an admin can tell "the remote never declared it" from "off".
 *
 * @param bool|null $flag Policy value.
 * @return string
 */
function axismundi_actors_policy_flag_label( ?bool $flag ) : string {
	if ( null === $flag ) {
		return __( 'not reported', 'axismundi-actors' );
	}
	return $flag ? __( 'yes', 'axismundi-actors' ) : __( 'no', 'axismundi-actors' );
}

/**
 * Refresh input that re-verifies a cached remote Actor's human acct address.
 *
 * A canonical Actor URI can refresh its payload, but it cannot prove the
 * WebFinger acct address that owns the profile hub. Prefer that profile URL
 * when the address was never recorded, so a refresh repairs older cache rows
 * and makes their `/@name@host` alias routable.
 *
 * @param Axismundi_Actor $actor Cached remote Actor.
 * @return string Acct, profile URL, or canonical URI.
 */
function axismundi_actors_remote_refresh_input( Axismundi_Actor $actor ) : string {
	$acct = axismundi_actors_primary_acct_address( $actor );
	if ( '' !== $acct ) {
		return '@' . $acct;
	}
	$profile_url = $actor->get_profile_url();
	return '' !== $profile_url ? $profile_url : $actor->get_uri();
}

/** @param Axismundi_Actor $actor Remote actor. @return void */
function axismundi_actors_render_remote_actor_detail( Axismundi_Actor $actor ) : void {
	$payload   = axismundi_actors_get_remote_payload( $actor->get_identity_id() );
	$endpoints = axismundi_actors_get_endpoints( $actor );
	$host      = axismundi_actors_webfinger_authority_from_url( $actor->get_uri() );
	$instance  = '' !== $host ? axismundi_actors_get_instance( $host ) : null;
	$addresses = array_values( array_filter( axismundi_actors_get_addresses( $actor->get_identity_id() ), static fn( array $row ) : bool => 'acct' === $row['address_type'] ) );
	$assets    = axismundi_actors_asset_scope_rows( 'actor', (string) $actor->get_identity_id() );
	$relations = axismundi_actors_get_identity_relations( $actor->get_identity_id() );
	?>
	<hr>
	<h2><?php echo esc_html( $actor->get_display_name() ?: $actor->get_preferred_username() ); ?></h2>
	<table class="widefat striped" role="presentation">
		<tbody>
			<tr><th><?php esc_html_e( 'Actor URI', 'axismundi-actors' ); ?></th><td><a href="<?php echo esc_url( $actor->get_uri() ); ?>" rel="noreferrer noopener" target="_blank"><code><?php echo esc_html( $actor->get_uri() ); ?></code></a></td></tr>
			<tr><th><?php esc_html_e( 'Type', 'axismundi-actors' ); ?></th><td><?php echo esc_html( $actor->get_type() ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Preferred username', 'axismundi-actors' ); ?></th><td><?php echo esc_html( $actor->get_preferred_username() ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Verified addresses', 'axismundi-actors' ); ?></th><td><?php echo esc_html( implode( ', ', array_column( $addresses, 'address' ) ) ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Endpoints', 'axismundi-actors' ); ?></th><td><?php foreach ( $endpoints as $type => $uri ) : ?><div><strong><?php echo esc_html( $type ); ?></strong>: <code><?php echo esc_html( $uri ); ?></code></div><?php endforeach; ?></td></tr>
			<tr><th><?php esc_html_e( 'Instance', 'axismundi-actors' ); ?></th><td><?php echo esc_html( $instance ? trim( (string) ( $instance['software_name'] ?? '' ) . ' ' . (string) ( $instance['software_version'] ?? '' ) ) : $host ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Manually approves followers', 'axismundi-actors' ); ?></th><td><?php echo esc_html( axismundi_actors_policy_flag_label( $actor->get_policy_flag( 'manually_approves_followers' ) ) ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Discoverable', 'axismundi-actors' ); ?></th><td><?php echo esc_html( axismundi_actors_policy_flag_label( $actor->get_policy_flag( 'discoverable' ) ) ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Indexable', 'axismundi-actors' ); ?></th><td><?php echo esc_html( axismundi_actors_policy_flag_label( $actor->get_policy_flag( 'indexable' ) ) ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Follow collections', 'axismundi-actors' ); ?></th><td><?php echo esc_html( $actor->get_follow_collections_visibility() ?? esc_html__( 'not reported', 'axismundi-actors' ) ); ?></td></tr>
			<tr><th><?php esc_html_e( 'Published', 'axismundi-actors' ); ?></th><td><?php echo esc_html( '' !== $actor->get_published_at() ? $actor->get_published_at() : esc_html__( 'not reported', 'axismundi-actors' ) ); ?></td></tr>
			<?php
			$ax_keys      = axismundi_actors_get_keys( $actor->get_identity_id(), 'active' );
			$ax_fetch     = axismundi_actors_get_fetch_state( $actor->get_identity_id() );
			$ax_key_label = empty( $ax_keys )
				? esc_html__( 'none captured', 'axismundi-actors' )
				: sprintf(
					/* translators: 1: key URI, 2: fingerprint prefix. */
					__( '%1$s (fp %2$s…)', 'axismundi-actors' ),
					(string) $ax_keys[0]['key_uri'],
					substr( (string) $ax_keys[0]['fingerprint'], 0, 12 )
				);
			?>
			<tr><th><?php esc_html_e( 'Public key', 'axismundi-actors' ); ?></th><td><code><?php echo esc_html( $ax_key_label ); ?></code></td></tr>
			<tr><th><?php esc_html_e( 'Identity relations', 'axismundi-actors' ); ?></th><td>
				<?php if ( empty( $relations ) ) : ?>
					<?php esc_html_e( 'none reported', 'axismundi-actors' ); ?>
				<?php else : ?>
					<?php foreach ( $relations as $relation ) : ?>
						<div><strong><?php echo esc_html( (string) $relation['relation_type'] ); ?></strong>: <code><?php echo esc_html( (string) $relation['target_uri'] ); ?></code> (<?php echo esc_html( (string) $relation['verification_state'] ); ?>)</div>
					<?php endforeach; ?>
				<?php endif; ?>
			</td></tr>
			<tr><th><?php esc_html_e( 'Last fetched', 'axismundi-actors' ); ?></th><td><?php echo esc_html( $ax_fetch && ! empty( $ax_fetch['fetched_at'] ) ? (string) $ax_fetch['fetched_at'] : esc_html__( 'never', 'axismundi-actors' ) ); ?></td></tr>
		</tbody>
	</table>
	<h3><?php esc_html_e( 'Avatar and header cache', 'axismundi-actors' ); ?></h3>
	<p><a class="button" href="<?php echo esc_url( axismundi_actors_profile_hub_url( $actor ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View cached profile', 'axismundi-actors' ); ?></a></p>
	<?php do_action( 'axismundi_actors_remote_actor_actions', $actor ); ?>
	<?php if ( empty( $assets ) ) : ?>
		<p><?php esc_html_e( 'No remote image sources were reported.', 'axismundi-actors' ); ?></p>
	<?php else : ?>
		<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Role', 'axismundi-actors' ); ?></th><th><?php esc_html_e( 'Status', 'axismundi-actors' ); ?></th><th><?php esc_html_e( 'Source', 'axismundi-actors' ); ?></th><th><?php esc_html_e( 'Next refresh', 'axismundi-actors' ); ?></th></tr></thead><tbody>
		<?php foreach ( $assets as $asset ) : ?>
			<tr><td><?php echo esc_html( (string) $asset['asset_role'] ); ?></td><td><?php echo esc_html( (string) $asset['fetch_status'] ); ?></td><td><code><?php echo esc_html( (string) $asset['source_uri'] ); ?></code></td><td><?php echo esc_html( (string) $asset['next_refresh_at'] ); ?></td></tr>
		<?php endforeach; ?>
		</tbody></table>
	<?php endif; ?>
	<?php axismundi_actors_render_asset_cache_action( 'refresh', 'actor', (string) $actor->get_identity_id(), __( 'Refresh cached images', 'axismundi-actors' ) ); ?>
	<?php axismundi_actors_render_asset_cache_action( 'inspect', 'actor', (string) $actor->get_identity_id(), __( 'Preview Actor cache purge', 'axismundi-actors' ) ); ?>
	<?php axismundi_actors_render_asset_cache_action( 'purge', 'actor', (string) $actor->get_identity_id(), __( 'Purge Actor image cache', 'axismundi-actors' ), true ); ?>
	<?php if ( '' !== $host ) : ?>
		<?php axismundi_actors_render_asset_cache_action( 'inspect', 'instance', $host, __( 'Preview instance cache purge', 'axismundi-actors' ) ); ?>
		<?php axismundi_actors_render_asset_cache_action( 'purge', 'instance', $host, __( 'Purge instance image cache', 'axismundi-actors' ), true ); ?>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="axismundi_actors_discover_remote">
		<input type="hidden" name="remote_actor" value="<?php echo esc_attr( axismundi_actors_remote_refresh_input( $actor ) ); ?>">
		<?php wp_nonce_field( 'ax_actors_discover_remote' ); ?>
		<?php submit_button( __( 'Refresh cached Actor', 'axismundi-actors' ), 'secondary', 'submit', false ); ?>
	</form>
	<details>
		<summary><?php esc_html_e( 'Raw Actor JSON', 'axismundi-actors' ); ?></summary>
		<textarea class="large-text code" rows="18" readonly><?php echo esc_textarea( (string) wp_json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ); ?></textarea>
	</details>
	<?php
}

/** @param Axismundi_Actor[] $actors Remote actors. @return void */
function axismundi_actors_render_remote_actor_table( array $actors ) : void {
	if ( empty( $actors ) ) {
		echo '<p>' . esc_html__( 'No remote Actors cached.', 'axismundi-actors' ) . '</p>';
		return;
	}
	echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Actor', 'axismundi-actors' ) . '</th><th>' . esc_html__( 'Type', 'axismundi-actors' ) . '</th><th>' . esc_html__( 'Host', 'axismundi-actors' ) . '</th><th>' . esc_html__( 'Status', 'axismundi-actors' ) . '</th></tr></thead><tbody>';
	foreach ( $actors as $actor ) {
		$url = add_query_arg( 'actor_id', $actor->get_identity_id(), axismundi_actors_remote_admin_url() );
		echo '<tr><td><a href="' . esc_url( $url ) . '">' . esc_html( $actor->get_display_name() ?: $actor->get_preferred_username() ) . '</a><br><code>' . esc_html( $actor->get_uri() ) . '</code></td><td>' . esc_html( $actor->get_type() ) . '</td><td>' . esc_html( axismundi_actors_webfinger_authority_from_url( $actor->get_uri() ) ) . '</td><td>' . esc_html( $actor->get_status() ) . '</td></tr>';
	}
	echo '</tbody></table>';
}

/** @param array<int,array<string,mixed>> $instances Cached instances. @return void */
function axismundi_actors_render_instance_table( array $instances ) : void {
	if ( empty( $instances ) ) {
		echo '<p>' . esc_html__( 'No remote instances cached.', 'axismundi-actors' ) . '</p>';
		return;
	}
	$has_emoji = function_exists( 'axismundi_emoji_count_authority' );
	echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Host', 'axismundi-actors' ) . '</th><th>' . esc_html__( 'Software', 'axismundi-actors' ) . '</th><th>' . esc_html__( 'Registrations', 'axismundi-actors' ) . '</th><th>' . esc_html__( 'Fetched', 'axismundi-actors' ) . '</th><th>' . esc_html__( 'Status', 'axismundi-actors' ) . '</th>' . ( $has_emoji ? '<th>' . esc_html__( 'Emojis', 'axismundi-actors' ) . '</th>' : '' ) . '</tr></thead><tbody>';
	foreach ( $instances as $instance ) {
		$registrations = null === $instance['open_registrations'] ? '—' : ( (int) $instance['open_registrations'] ? __( 'Open', 'axismundi-actors' ) : __( 'Closed', 'axismundi-actors' ) );
		$host          = (string) $instance['host'];
		$emoji         = $has_emoji ? axismundi_emoji_count_authority( $host ) : 0;
		$emoji_cell    = $has_emoji ? ( 0 === $emoji ? '—' : '<a href="' . esc_url( add_query_arg( 'authority', $host, admin_url( 'admin.php?page=axismundi-emoji' ) ) ) . '">' . esc_html( number_format_i18n( $emoji ) ) . '</a>' ) : '';
		echo '<tr id="ax-instance-' . esc_attr( substr( hash( 'sha256', $host ), 0, 12 ) ) . '"><td><code>' . esc_html( $host ) . '</code></td><td>' . esc_html( trim( (string) $instance['software_name'] . ' ' . (string) $instance['software_version'] ) ) . '</td><td>' . esc_html( $registrations ) . '</td><td>' . esc_html( (string) $instance['fetched_at'] ) . '</td><td>' . esc_html( (string) $instance['fetch_status'] ) . '</td>' . ( $has_emoji ? '<td>' . $emoji_cell . '</td>' : '' ) . '</tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- constructed escaped HTML.
	}
	echo '</tbody></table>';
}

/**
 * The target user for the management screen: `user_id` (needs edit_user) or self.
 *
 * @return int
 */
function axismundi_actors_admin_target_user() : int {
	$requested = isset( $_GET['user_id'] ) ? absint( $_GET['user_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen routing.
	if ( $requested > 0 && current_user_can( 'edit_user', $requested ) ) {
		return $requested;
	}
	return get_current_user_id();
}

/** GET follows the selected Account; submitted forms pin an identity and recheck live authority. */
function axismundi_actors_admin_profile_actor( ?int $identity_id = null ) {
	if ( null === $identity_id ) {
		$result = axismundi_actors_current_workspace_result();
		if ( is_wp_error( $result ) ) { return $result; }
		$actor = $result['actor'];
	} else {
		$actor = axismundi_actors_get_by_identity( $identity_id );
	}
	return $actor instanceof Axismundi_Actor && axismundi_actors_can_manage( $actor ) ? $actor
		: new WP_Error( 'ax_actors_cannot_manage', __( 'You cannot manage this Account profile.', 'axismundi-actors' ) );
}

/** @return void */
/**
 * Render the management screen.
 *
 * Reads only. This used to call `axismundi_actors_ensure_for_user()`, which
 * creates an actor when none exists -- a database write reachable by GET, and
 * with `user_id` coming off the query string, one an administrator could be
 * made to perform for an arbitrary user by following a link. The capability
 * check did not prevent that: it decides who is *able* to act, and CSRF is
 * about making someone able act without meaning to.
 *
 * Nothing is created here now. The wizard never used the actor object, only the
 * user id, so an absent actor is simply the un-activated state, and creation
 * happens in the activation POST, which carries a nonce.
 *
 * @return void
 */
function axismundi_actors_render_admin_page() : void {
	$id = isset( $_GET['identity_id'] ) ? absint( $_GET['identity_id'] ) : null;
	$actor = axismundi_actors_admin_profile_actor( $id );
	echo '<div class="wrap">';
	echo '<h1>' . esc_html__( 'Actor Profile', 'axismundi-actors' ) . '</h1>';
	if ( is_wp_error( $actor ) ) {
		echo '<div class="notice notice-warning"><p>' . esc_html( $actor->get_error_message() ) . '</p></div></div>';
		return;
	}
	axismundi_actors_admin_notice();
	if ( $actor instanceof Axismundi_Actor && $actor->is_handle_locked() ) {
		axismundi_actors_render_management( $actor, get_current_user_id() );
	} else {
		axismundi_actors_render_wizard( get_current_user_id(), $actor );
	}
	if ( $actor instanceof Axismundi_Actor ) {
		do_action( 'axismundi_actors_author_panel', $actor );
		do_action( 'axismundi_actors_collection_admin_panel', $actor );
	}
	echo '</div>';
}

/** @return void */
function axismundi_actors_admin_notice() : void {
	if ( isset( $_GET['ax_actor_done'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only status flag.
		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Actor profile updated.', 'axismundi-actors' ) . '</p></div>';
	}
	if ( isset( $_GET['ax_actor_error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- escaped display-only message.
		echo '<div class="notice notice-error"><p>' . esc_html( rawurldecode( sanitize_text_field( wp_unslash( $_GET['ax_actor_error'] ) ) ) ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}
}

/**
 * Warn before plain permalinks strand already-issued Actor identity URLs.
 *
 * `/@handle` and `/actors/{uuid}` are deliberately independent of the chosen
 * pretty permalink structure. Plain permalinks are different: Apache does not
 * pass either path to WordPress, while immutable Actor IDs may already have
 * been published through WebFinger and ActivityPub.
 *
 * @return void
 */
function axismundi_actors_plain_permalink_notice() : void {
	if ( ! current_user_can( 'manage_options' ) || '' !== (string) get_option( 'permalink_structure', '' ) ) {
		return;
	}
	$screen = get_current_screen();
	if ( ! $screen || 'options-permalink' !== $screen->id ) {
		return;
	}
	global $wpdb;
	$identities = axismundi_actors_identities_table();
	$issued     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $identities ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bundled custom table, a settings-screen warning, and no user input.
	if ( $issued <= 0 ) {
		return;
	}
	printf(
		'<div class="notice notice-warning"><p>%s</p></div>',
		esc_html__( 'Axismundi Actor profiles require a non-plain permalink structure. Changing this site to Plain would make already-issued /@handle and /actors/{uuid} URLs unreachable.', 'axismundi-actors' )
	);
}
add_action( 'admin_notices', 'axismundi_actors_plain_permalink_notice' );

/**
 * @param Axismundi_Actor $actor   Handle-less actor.
 * @param int             $user_id Target user.
 * @return void
 */
function axismundi_actors_render_wizard( int $user_id, ?Axismundi_Actor $actor = null ) : void {
	$candidates = axismundi_actors_handle_candidates( $user_id );
	$default    = $candidates[0] ?? '';
	?>
	<h2><?php esc_html_e( 'Activate actor profile', 'axismundi-actors' ); ?></h2>
	<p><?php esc_html_e( 'Choose a WebFinger slug. You can change it without changing the Actor ID.', 'axismundi-actors' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="axismundi_actors_activate">
		<input type="hidden" name="identity_id" value="<?php echo esc_attr( (string) ( $actor ? $actor->get_identity_id() : 0 ) ); ?>">
		<?php wp_nonce_field( 'ax_actors_activate_' . ( $actor ? $actor->get_identity_id() : 0 ) ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="ax-actor-handle"><?php esc_html_e( 'Actor handle', 'axismundi-actors' ); ?></label></th>
				<td>
					<input name="handle" id="ax-actor-handle" type="text" class="regular-text" value="<?php echo esc_attr( $default ); ?>" required><?php axismundi_actors_handle_domain_suffix(); ?>
					<?php axismundi_actors_handle_check_button(); ?>
					<?php if ( $candidates ) : ?>
						<p class="description"><?php esc_html_e( 'Suggestions:', 'axismundi-actors' ); ?> <?php echo esc_html( implode( ', ', $candidates ) ); ?></p>
					<?php endif; ?>
					<p class="description"><?php esc_html_e( 'Lowercase letters, numbers, and underscores (no leading or trailing underscore), up to 30 characters.', 'axismundi-actors' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Visibility', 'axismundi-actors' ); ?></th>
				<td>
					<label><input type="radio" name="visibility" value="public" checked> <?php esc_html_e( 'Public — anyone can see the profile', 'axismundi-actors' ); ?></label><br>
					<label><input type="radio" name="visibility" value="disabled"> <?php esc_html_e( 'Disabled', 'axismundi-actors' ); ?></label>
				</td>
			</tr>
		</table>
		<?php submit_button( __( 'Activate actor profile', 'axismundi-actors' ) ); ?>
	</form>
	<p class="description"><?php esc_html_e( 'Avatar, header image, and profile translations can be set after activation.', 'axismundi-actors' ); ?></p>
	<?php
}

/**
 * @param Axismundi_Actor $actor   Activated actor.
 * @param int             $user_id Target user.
 * @return void
 */
function axismundi_actors_render_management( Axismundi_Actor $actor, int $user_id ) : void {
	$is_public = axismundi_actors_is_public_profile( $actor );
	?>
	<table class="form-table" role="presentation">
		<tr><th scope="row"><label for="ax-actor-edit-handle"><?php esc_html_e( 'Handle', 'axismundi-actors' ); ?></label></th><td>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="axismundi_actors_activate">
				<input type="hidden" name="identity_id" value="<?php echo esc_attr( (string) $actor->get_identity_id() ); ?>">
				<?php wp_nonce_field( 'ax_actors_activate_' . $actor->get_identity_id() ); ?>
				<input id="ax-actor-edit-handle" name="handle" value="<?php echo esc_attr( $actor->get_preferred_username() ); ?>" required><?php axismundi_actors_handle_domain_suffix(); ?>
				<?php axismundi_actors_handle_check_button(); ?>
				<?php submit_button( __( 'Save handle', 'axismundi-actors' ), 'secondary', 'submit', false ); ?>
			</form>
			<?php $ax_webfinger = axismundi_actors_webfinger_url( $actor ); ?>
			<?php if ( '' !== $ax_webfinger ) : ?>
				<p class="description"><?php esc_html_e( 'WebFinger:', 'axismundi-actors' ); ?> <a href="<?php echo esc_url( $ax_webfinger ); ?>"><code><?php echo esc_html( $ax_webfinger ); ?></code></a></p>
			<?php endif; ?>
		</td></tr>
		<tr><th scope="row"><?php esc_html_e( 'Identity URI', 'axismundi-actors' ); ?></th><td><code><?php echo esc_html( $actor->get_uri() ); ?></code></td></tr>
		<tr><th scope="row"><?php esc_html_e( 'Status', 'axismundi-actors' ); ?></th><td><strong><?php echo esc_html( axismundi_actors_status_label( $actor ) ); ?></strong>
		<?php if ( $is_public && '' !== $actor->get_profile_url() ) : ?> · <a href="<?php echo esc_url( $actor->get_profile_url() ); ?>"><?php esc_html_e( 'View public profile', 'axismundi-actors' ); ?></a><?php endif; ?></td></tr>
	</table>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="axismundi_actors_set_visibility">
		<input type="hidden" name="identity_id" value="<?php echo esc_attr( (string) $actor->get_identity_id() ); ?>">
		<?php wp_nonce_field( 'ax_actors_visibility_' . $actor->get_identity_id() ); ?>
		<?php if ( $is_public ) : ?>
			<input type="hidden" name="status" value="disabled">
			<?php submit_button( __( 'Disable Actor', 'axismundi-actors' ), 'secondary' ); ?>
		<?php else : ?>
			<input type="hidden" name="status" value="public">
			<?php submit_button( __( 'Enable Actor', 'axismundi-actors' ) ); ?>
		<?php endif; ?>
	</form>
	<?php axismundi_actors_media_form( $actor ); ?>
	<?php axismundi_actors_text_form( $actor ); ?>
	<?php axismundi_actors_profile_fields_form( $actor ); ?>
	<?php axismundi_actors_follow_collections_form( $actor ); ?>
	<?php axismundi_actors_liked_form( $actor ); ?>
	<?php
}

/* -------------------------------------------------------------------------- *
 * Avatar / header media pickers (core Media modal; assets on these screens only).
 * -------------------------------------------------------------------------- */

/**
 * Enqueue the Media modal + picker script only on the actor screens.
 *
 * @param string $hook Current admin page hook suffix.
 * @return void
 */
function axismundi_actors_enqueue_media_picker( string $hook ) : void {
	if ( ! in_array( $hook, array( get_plugin_page_hookname( 'axismundi-actor-profile', axismundi_actors_menu_slug() ), get_plugin_page_hookname( 'axismundi-managed-actors', axismundi_actors_menu_slug() ) ), true ) ) {
		return;
	}
	wp_enqueue_media();
	$base = dirname( __DIR__ ) . '/axismundi-actors.php';
	$js   = dirname( __DIR__ ) . '/assets/actor-media.js';
	wp_enqueue_script(
		'axismundi-actors-media',
		plugins_url( 'assets/actor-media.js', $base ),
		array( 'jquery' ),
		file_exists( $js ) ? (string) filemtime( $js ) : false,
		true
	);
	$fields_js  = dirname( __DIR__ ) . '/assets/actor-profile-fields.js';
	$fields_css = dirname( __DIR__ ) . '/assets/actor-profile-fields.css';
	wp_enqueue_script(
		'axismundi-actors-profile-fields',
		plugins_url( 'assets/actor-profile-fields.js', $base ),
		array(),
		file_exists( $fields_js ) ? (string) filemtime( $fields_js ) : false,
		true
	);
	wp_enqueue_style(
		'axismundi-actors-profile-fields',
		plugins_url( 'assets/actor-profile-fields.css', $base ),
		array(),
		file_exists( $fields_css ) ? (string) filemtime( $fields_css ) : false
	);
}
add_action( 'admin_enqueue_scripts', 'axismundi_actors_enqueue_media_picker' );

/**
 * One avatar/header picker field (preview + hidden id + select/remove buttons).
 *
 * @param string $role          avatar | header.
 * @param int    $attachment_id Current attachment id (0 = none).
 * @return void
 */
function axismundi_actors_media_field( string $role, int $attachment_id ) : void {
	?>
	<div class="ax-actor-media-field" data-role="<?php echo esc_attr( $role ); ?>">
		<div class="ax-actor-media-preview">
			<?php
			if ( $attachment_id > 0 ) {
				echo wp_get_attachment_image( $attachment_id, 'thumbnail', false, array( 'style' => 'max-width:150px;height:auto;' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core-generated image markup.
			}
			?>
		</div>
		<input type="hidden" name="<?php echo esc_attr( $role ); ?>_attachment_id" value="<?php echo esc_attr( (string) $attachment_id ); ?>">
		<button type="button" class="button ax-actor-media-select"><?php esc_html_e( 'Select image', 'axismundi-actors' ); ?></button>
		<button type="button" class="button-link ax-actor-media-remove"><?php esc_html_e( 'Remove', 'axismundi-actors' ); ?></button>
	</div>
	<?php
}

/**
 * The avatar + header form for one actor (Person management or site settings).
 *
 * @param Axismundi_Actor $actor Actor.
 * @return void
 */
function axismundi_actors_media_form( Axismundi_Actor $actor ) : void {
	?>
	<h2><?php esc_html_e( 'Avatar & header', 'axismundi-actors' ); ?></h2>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="axismundi_actors_set_media">
		<input type="hidden" name="identity_id" value="<?php echo esc_attr( (string) $actor->get_identity_id() ); ?>">
		<?php wp_nonce_field( 'ax_actors_media_' . $actor->get_identity_id() ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Avatar', 'axismundi-actors' ); ?></th>
				<td><?php axismundi_actors_media_field( 'avatar', $actor->get_avatar_attachment_id() ); ?><p class="description"><?php esc_html_e( 'Square Actor profile image, independent of your WordPress User avatar.', 'axismundi-actors' ); ?></p></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Header image', 'axismundi-actors' ); ?></th>
				<td><?php axismundi_actors_media_field( 'header', $actor->get_header_attachment_id() ); ?><p class="description"><?php esc_html_e( 'Wide cover image. Not shown when empty.', 'axismundi-actors' ); ?></p></td>
			</tr>
		</table>
		<?php submit_button( __( 'Save images', 'axismundi-actors' ) ); ?>
	</form>
	<?php
}

/**
 * Language currently selected for editing on an Actor admin screen.
 *
 * @param Axismundi_Actor $actor Actor.
 * @return string
 */
function axismundi_actors_admin_text_language( Axismundi_Actor $actor ) : string {
	$requested = isset( $_GET['ax_actor_lang'] ) ? sanitize_text_field( wp_unslash( $_GET['ax_actor_lang'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only language selector.
	$language  = axismundi_actors_normalize_language_tag( $requested );
	return '' !== $language ? $language : ( $actor->get_default_language() ?: axismundi_actors_site_language() );
}

/**
 * Render explicit multilingual Actor text editing. Empty fields remain live WP
 * fallbacks and do not create rows.
 *
 * @param Axismundi_Actor $actor Actor.
 * @return void
 */
function axismundi_actors_text_form( Axismundi_Actor $actor ) : void {
	$map       = axismundi_actors_get_text_map( $actor->get_identity_id() );
	$primary   = axismundi_actors_serialization_language( $actor );
	$language  = axismundi_actors_admin_text_language( $actor );
	$secondary = array_values(
		array_unique(
			array_filter(
				array_merge( array_keys( $map ), array( $language ) ),
				static function ( $candidate ) use ( $primary ) : bool {
					return is_string( $candidate ) && '' !== $candidate && $candidate !== $primary;
				}
			)
		)
	);
	$languages = array_merge( array( $primary ), $secondary );
	$language_options = axismundi_actors_profile_language_options( $languages );
	$back      = axismundi_actors_management_back_url( $actor );
	$add_url   = remove_query_arg( 'ax_actor_lang', $back );
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- choosing what to show, not writing.
	$adding_translation = isset( $_GET['ax_actor_add_language'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['ax_actor_add_language'] ) );
	?>
	<h2><?php esc_html_e( 'Profile languages', 'axismundi-actors' ); ?></h2>
	<p class="description"><?php esc_html_e( 'Translations are optional. Empty fields continue to use the live WordPress profile or site value.', 'axismundi-actors' ); ?></p>
	<p>
		<?php foreach ( $languages as $candidate ) : ?>
			<a class="button <?php echo $candidate === $language ? 'button-primary' : ''; ?>" href="<?php echo esc_url( add_query_arg( 'ax_actor_lang', $candidate, $back ) ); ?>">
				<?php echo $candidate === $primary ? esc_html__( 'primary', 'axismundi-actors' ) . ' &middot; ' : ''; ?><?php echo esc_html( $candidate ); ?>
			</a>
		<?php endforeach; ?>
	</p>
	<p class="description">
		<?php esc_html_e( 'The primary language is what other servers get when they ask for no language in particular. Every other language is the same profile written out again.', 'axismundi-actors' ); ?>
	</p>
	<p><a class="button" href="<?php echo esc_url( add_query_arg( 'ax_actor_add_language', '1', $add_url ) ); ?>"><?php esc_html_e( 'Add translated profile', 'axismundi-actors' ); ?></a></p>
	<?php if ( $adding_translation ) : ?>
		<form method="get" action="<?php echo esc_url( $add_url ); ?>">
			<label for="ax-actor-add-language"><?php esc_html_e( 'Profile language', 'axismundi-actors' ); ?></label>
			<input id="ax-actor-add-language" name="ax_actor_lang" list="ax-actor-language-options" class="regular-text" placeholder="en-US" required>
			<datalist id="ax-actor-language-options">
				<?php foreach ( $language_options as $tag => $label ) : ?>
					<option value="<?php echo esc_attr( $tag ); ?>"><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</datalist>
			<?php submit_button( __( 'Open translated profile', 'axismundi-actors' ), 'secondary', 'submit', false ); ?>
		</form>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="axismundi_actors_set_texts">
		<input type="hidden" name="identity_id" value="<?php echo esc_attr( (string) $actor->get_identity_id() ); ?>">
		<input type="hidden" name="language_tag" value="<?php echo esc_attr( $language ); ?>">
		<?php wp_nonce_field( 'ax_actors_texts_' . $actor->get_identity_id() ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="ax-actor-primary-language"><?php esc_html_e( 'Profile language', 'axismundi-actors' ); ?></label></th>
				<td>
					<select id="ax-actor-primary-language" name="profile_language">
						<?php foreach ( $language_options as $tag => $label ) : ?>
							<option value="<?php echo esc_attr( $tag ); ?>" <?php selected( $language, $tag ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description">
						<?php esc_html_e( 'This is the language key this profile is filed under: changing it re-files the same name and summary, and never overwrites another language that is already written.', 'axismundi-actors' ); ?>
					</p>
					<?php if ( $language !== $primary ) : ?>
						<p><button type="submit" class="button button-secondary" name="make_primary" value="1"><?php esc_html_e( 'Set this profile as primary', 'axismundi-actors' ); ?></button></p>
						<p class="description">
							<?php
							printf(
								/* translators: %s: BCP 47 tag of the current primary language. */
								esc_html__( 'A separate decision. Re-filing a profile changes which language it is written in; making it primary changes what peers get when they ask for no language in particular, and moves the name details away from %s.', 'axismundi-actors' ),
								esc_html( $primary )
							);
							?>
						</p>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="ax-actor-name"><?php esc_html_e( 'Name', 'axismundi-actors' ); ?></label></th>
				<td>
					<input id="ax-actor-name" name="name" value="<?php echo esc_attr( (string) ( $map[ $language ]['name'] ?? '' ) ); ?>" class="regular-text">
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="ax-actor-summary"><?php esc_html_e( 'Summary', 'axismundi-actors' ); ?></label></th>
				<td><textarea id="ax-actor-summary" name="summary" rows="4" class="large-text"><?php echo esc_textarea( $map[ $language ]['summary'] ?? '' ); ?></textarea></td>
			</tr>
		</table>
		<?php submit_button( __( 'Save profile language', 'axismundi-actors' ) ); ?>
	</form>
	<?php
}

/** Render local Actor links as ActivityStreams PropertyValue attachments. */
function axismundi_actors_profile_fields_form( Axismundi_Actor $actor ) : void {
	$fields = axismundi_actors_get_profile_fields( $actor->get_identity_id() );
	while ( count( $fields ) < 3 ) {
		$fields[] = array( 'name' => '', 'url' => '' );
	}
	?>
	<h2><?php esc_html_e( 'Profile links', 'axismundi-actors' ); ?></h2>
	<p class="description"><?php esc_html_e( 'These are published as ActivityStreams PropertyValue attachments. Use them for verified or reciprocal profile links.', 'axismundi-actors' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="axismundi_actors_set_profile_fields">
		<input type="hidden" name="identity_id" value="<?php echo esc_attr( (string) $actor->get_identity_id() ); ?>">
		<?php wp_nonce_field( 'ax_actors_profile_fields_' . $actor->get_identity_id() ); ?>
		<table class="widefat striped ax-actor-profile-fields" data-max-fields="8" data-label="<?php echo esc_attr__( 'Profile link', 'axismundi-actors' ); ?>" style="max-width: 900px">
			<thead><tr><th class="ax-actor-profile-fields__order"><span class="screen-reader-text"><?php esc_html_e( 'Order', 'axismundi-actors' ); ?></span></th><th><?php esc_html_e( 'Label', 'axismundi-actors' ); ?></th><th><?php esc_html_e( 'Web address', 'axismundi-actors' ); ?></th><th><?php esc_html_e( 'Verification', 'axismundi-actors' ); ?></th><th><span class="screen-reader-text"><?php esc_html_e( 'Remove', 'axismundi-actors' ); ?></span></th></tr></thead>
			<tbody class="ax-actor-profile-fields__rows">
			<?php foreach ( $fields as $field ) : ?>
				<tr class="ax-actor-profile-fields__row" draggable="true">
					<td class="ax-actor-profile-fields__order">
						<button type="button" class="button-link ax-actor-profile-fields__drag" aria-label="<?php esc_attr_e( 'Drag to reorder', 'axismundi-actors' ); ?>"><span class="dashicons dashicons-menu"></span></button>
						<button type="button" class="button-link ax-actor-profile-fields__move-up" aria-label="<?php esc_attr_e( 'Move up', 'axismundi-actors' ); ?>">&#8593;</button>
						<button type="button" class="button-link ax-actor-profile-fields__move-down" aria-label="<?php esc_attr_e( 'Move down', 'axismundi-actors' ); ?>">&#8595;</button>
					</td>
					<td><input class="regular-text" name="profile_field_name[]" value="<?php echo esc_attr( (string) $field['name'] ); ?>" maxlength="191"></td>
					<td><input class="large-text" type="url" name="profile_field_url[]" value="<?php echo esc_attr( (string) $field['url'] ); ?>" placeholder="https://example.com/"></td>
					<td class="ax-actor-profile-fields__verification">
						<?php if ( ! empty( $field['id'] ) ) : ?>
							<?php if ( 'verified' === ( $field['verification_status'] ?? '' ) ) : ?>
								<span class="ax-actor-profile-fields__verified" aria-label="<?php esc_attr_e( 'Verified reciprocal link', 'axismundi-actors' ); ?>">&#10003; <?php esc_html_e( 'Verified', 'axismundi-actors' ); ?></span>
							<?php elseif ( 'failed' === ( $field['verification_status'] ?? '' ) ) : ?>
								<span class="ax-actor-profile-fields__failed"><?php esc_html_e( 'Not verified', 'axismundi-actors' ); ?></span>
							<?php else : ?>
								<span><?php esc_html_e( 'Not checked', 'axismundi-actors' ); ?></span>
							<?php endif; ?>
							<button type="submit" class="button-link ax-actor-profile-fields__verify" name="verify_profile_field_url" value="<?php echo esc_attr( (string) $field['url'] ); ?>"><?php esc_html_e( 'Verify', 'axismundi-actors' ); ?></button>
						<?php endif; ?>
					</td>
					<td><button type="button" class="button-link-delete ax-actor-profile-fields__remove" aria-label="<?php esc_attr_e( 'Remove profile link', 'axismundi-actors' ); ?>">&times;</button></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p><button type="button" class="button ax-actor-profile-fields__add"><span class="dashicons dashicons-plus-alt2"></span> <?php esc_html_e( 'Add link', 'axismundi-actors' ); ?></button></p>
		<?php submit_button( __( 'Save profile links', 'axismundi-actors' ) ); ?>
	</form>
	<?php
}

/** Default-public disclosure toggle for local follower/following lists. */
function axismundi_actors_follow_collections_form( Axismundi_Actor $actor ) : void {
	if ( ! $actor->is_local() ) {
		return;
	}
	$current = axismundi_actors_follow_collections_policy( $actor );
	$choices = array(
		'public'     => __( 'Show counts and lists', 'axismundi-actors' ),
		'count-only' => __( 'Show counts only, hide the lists', 'axismundi-actors' ),
		'private'    => __( 'Hide counts and lists', 'axismundi-actors' ),
	);
	?>
	<h2><?php esc_html_e( 'Follower and following lists', 'axismundi-actors' ); ?></h2>
	<p class="description"><?php esc_html_e( 'How many accounts follow you and who they are can be disclosed separately. This applies to profile pages and to ActivityPub collections alike.', 'axismundi-actors' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="axismundi_actors_set_follow_collections_visibility">
		<input type="hidden" name="identity_id" value="<?php echo esc_attr( (string) $actor->get_identity_id() ); ?>">
		<?php wp_nonce_field( 'ax_actors_follow_collections_' . $actor->get_identity_id() ); ?>
		<?php foreach ( $choices as $value => $label ) : ?>
			<p><label><input type="radio" name="visibility" value="<?php echo esc_attr( $value ); ?>" <?php checked( $current, $value ); ?>> <?php echo esc_html( $label ); ?></label></p>
		<?php endforeach; ?>
		<?php submit_button( __( 'Save follow list visibility', 'axismundi-actors' ), 'secondary', 'submit', false ); ?>
	</form>
	<?php
}

/** Explicit consent concerns URI membership, not permission to fetch member content. */
function axismundi_actors_liked_form( Axismundi_Actor $actor ) : void {
	if ( ! $actor->is_local() ) { return; }
	?>
	<h2><?php esc_html_e( 'Liked collection', 'axismundi-actors' ); ?></h2>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="axismundi_actors_set_liked_visibility">
		<input type="hidden" name="identity_id" value="<?php echo esc_attr( (string) $actor->get_identity_id() ); ?>">
		<?php wp_nonce_field( 'ax_actors_liked_' . $actor->get_identity_id() ); ?>
		<p><label><input type="checkbox" name="visibility" value="public" <?php checked( 'public', axismundi_actors_liked_visibility( $actor ) ); ?>> <?php esc_html_e( 'Publish my liked collection', 'axismundi-actors' ); ?></label></p>
		<p class="description"><?php esc_html_e( 'Publishing reveals which objects this Account liked, including private-addressed Likes. It does not grant access to those objects.', 'axismundi-actors' ); ?></p>
		<?php submit_button( __( 'Save liked visibility', 'axismundi-actors' ), 'secondary', 'submit', false ); ?>
	</form>
	<?php
}

function axismundi_actors_handle_set_liked_visibility() : void {
	$id = isset( $_POST['identity_id'] ) ? absint( $_POST['identity_id'] ) : 0;
	check_admin_referer( 'ax_actors_liked_' . $id );
	$actor = axismundi_actors_get_by_identity( $id );
	if ( ! $actor instanceof Axismundi_Actor || ! axismundi_actors_can_manage( $actor ) ) {
		wp_die( esc_html__( 'You cannot manage this actor profile.', 'axismundi-actors' ), '', array( 'response' => 403 ) );
	}
	$value = isset( $_POST['visibility'] ) ? sanitize_key( wp_unslash( $_POST['visibility'] ) ) : 'private';
	$result = axismundi_actors_set_liked_visibility( $actor, $value, get_current_user_id() );
	axismundi_actors_redirect_result( axismundi_actors_management_back_url( $actor ), $result );
}
add_action( 'admin_post_axismundi_actors_set_liked_visibility', 'axismundi_actors_handle_set_liked_visibility' );

/* -------------------------------------------------------------------------- *
 * Dedicated POST actions (nonce + capability; never the profile.php save).
 * -------------------------------------------------------------------------- */

/**
 * Redirect back to a screen with a success or error flag.
 *
 * @param string          $url    Base URL.
 * @param true|WP_Error   $result Outcome.
 * @return void
 */
function axismundi_actors_redirect_result( string $url, $result ) : void {
	$args = is_wp_error( $result )
		? array( 'ax_actor_error' => rawurlencode( $result->get_error_message() ) )
		: array( 'ax_actor_done' => 1 );
	wp_safe_redirect( add_query_arg( $args, $url ) );
	exit;
}

/** @return void */
function axismundi_actors_handle_activate() : void {
	$id = isset( $_POST['identity_id'] ) ? absint( $_POST['identity_id'] ) : 0;
	check_admin_referer( 'ax_actors_activate_' . $id );
	$actor = axismundi_actors_admin_profile_actor( $id );
	if ( is_wp_error( $actor ) ) {
		wp_die( esc_html__( 'You cannot manage this actor profile.', 'axismundi-actors' ), '', array( 'response' => 403 ) );
	}
	$back = add_query_arg( 'identity_id', $actor->get_identity_id(), axismundi_actors_admin_url() );
	$handle = isset( $_POST['handle'] ) ? sanitize_text_field( wp_unslash( $_POST['handle'] ) ) : '';
	$result = axismundi_actors_register_handle( $actor->get_identity_id(), $handle );
	if ( ! is_wp_error( $result ) && ! $actor->is_handle_locked() ) {
		$visibility = isset( $_POST['visibility'] ) && 'public' === $_POST['visibility'] ? 'public' : 'disabled';
		axismundi_actors_set_status( $actor->get_identity_id(), $visibility );
	}
	axismundi_actors_redirect_result( $back, $result );
}
add_action( 'admin_post_axismundi_actors_activate', 'axismundi_actors_handle_activate' );

/** The local acct domain after a handle field, when this site serves WebFinger. */
function axismundi_actors_handle_domain_suffix() : void {
	if ( axismundi_actors_webfinger_enabled() ) {
		echo '<span class="ax-handle-domain">@' . esc_html( axismundi_actors_webfinger_authority() ) . '</span> ';
	}
}

/**
 * The WebFinger lookup URL for an Actor's current acct address, or '' when the Actor has none
 * (no handle, or this site serves no WebFinger).
 */
function axismundi_actors_webfinger_url( Axismundi_Actor $actor ) : string {
	$acct = axismundi_actors_primary_acct_address( $actor );
	if ( '' === $acct || ! axismundi_actors_webfinger_enabled() ) { return ''; }
	return add_query_arg( 'resource', rawurlencode( 'acct:' . $acct ), home_url( '/.well-known/webfinger' ) );
}

function axismundi_actors_handle_check_button() : void {
	echo '<button type="button" class="button" data-ax-check-handle="' . esc_attr( wp_create_nonce( 'ax_actors_check_handle' ) ) . '">'
		. esc_html__( 'Check availability', 'axismundi-actors' ) . '</button> <span role="status"></span>';
	add_action( 'admin_footer', 'axismundi_actors_handle_check_script' );
}

function axismundi_actors_handle_check_script() : void {
	?>
	<script>
	document.querySelectorAll("[data-ax-check-handle]").forEach(button => {
		const field = button.form.elements.namedItem("handle"), status = button.nextElementSibling;
		field.addEventListener("input", () => { status.textContent = ""; });
		button.addEventListener("click", async () => {
			const handle = field.value;
			// The Actor being edited, when there is one: its own slug is not "in use".
			const identity = button.form.elements.namedItem("identity_id")?.value ?? "0";
			const params = new URLSearchParams({action:"ax_actors_check_handle", nonce:button.dataset.axCheckHandle, handle, identity_id:identity});
			button.disabled = true;
			try {
				const result = await fetch(ajaxurl, {method:"POST", body:params}).then(response => response.json());
				if (field.value === handle) status.textContent = result.data.message;
			} catch {
				if (field.value === handle) status.textContent = <?php echo wp_json_encode( __( 'Could not check availability.', 'axismundi-actors' ) ); ?>;
			} finally { button.disabled = false; }
		});
	});
	</script>
	<?php
}

add_action( 'wp_ajax_ax_actors_check_handle', static function () : void {
	check_ajax_referer( 'ax_actors_check_handle', 'nonce' );
	if ( ! current_user_can( 'read' ) ) { wp_send_json_error( array( 'message' => __( 'Permission denied.', 'axismundi-actors' ) ), 403 ); }
	$handle = isset( $_POST['handle'] ) && is_string( $_POST['handle'] ) ? strtolower( trim( wp_unslash( $_POST['handle'] ) ) ) : '';
	if ( ! axismundi_actors_is_valid_handle( $handle ) || axismundi_actors_is_reserved_handle( $handle ) ) {
		wp_send_json_error( array( 'message' => __( 'Invalid or reserved handle.', 'axismundi-actors' ) ) );
	}
	$identity_id = isset( $_POST['identity_id'] ) ? absint( wp_unslash( $_POST['identity_id'] ) ) : 0;
	$holder      = axismundi_actors_get_by_handle( $handle );
	$editing     = $identity_id > 0 ? axismundi_actors_get_by_identity( $identity_id ) : null;
	if ( $editing instanceof Axismundi_Actor && axismundi_actors_can_manage( $editing )
		&& ( $holder ? $holder->get_identity_id() : axismundi_actors_handle_owner( $handle ) ) === $identity_id ) {
		wp_send_json_success( array( 'message' => __( 'This is the current handle.', 'axismundi-actors' ) ) );
	}
	$jrd = axismundi_actors_webfinger_descriptor( 'acct:' . $handle . '@' . axismundi_actors_webfinger_authority() );
	// A hidden Actor can still own a local slug. Saving also rechecks the UNIQUE index.
	if ( ! is_wp_error( $jrd ) || axismundi_actors_get_by_handle( $handle ) || axismundi_actors_handle_owner( $handle ) ) {
		wp_send_json_error( array( 'message' => __( 'That handle is already in use.', 'axismundi-actors' ) ) );
	}
	wp_send_json_success( array( 'message' => __( 'Handle is available.', 'axismundi-actors' ) ) );
} );

/** Fetch and cache a remote Actor using the authorized acting Actor, when available. */
function axismundi_actors_handle_discover_remote() : void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You cannot fetch remote Actors.', 'axismundi-actors' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'ax_actors_discover_remote' );
	$input  = isset( $_POST['remote_actor'] ) ? sanitize_text_field( wp_unslash( $_POST['remote_actor'] ) ) : '';
	$created = false;
	$result = axismundi_actors_import_ledger_actor( $input, $created );
	$back   = axismundi_actors_remote_admin_url();
	if ( is_wp_error( $result ) ) {
		wp_safe_redirect( add_query_arg( 'ax_actor_error', rawurlencode( $result->get_error_message() ), $back ) );
		exit;
	}
	wp_safe_redirect( add_query_arg( array( 'ax_actor_done' => 1, 'actor_id' => $result->get_identity_id() ), $back ) );
	exit;
}
add_action( 'admin_post_axismundi_actors_discover_remote', 'axismundi_actors_handle_discover_remote' );

/** Inspect, refresh, or purge a bounded remote image-cache scope. */
function axismundi_actors_handle_asset_cache() : void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You cannot manage the remote image cache.', 'axismundi-actors' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'ax_actors_asset_cache' );
	$operation = isset( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
	$scope     = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : '';
	$value     = isset( $_POST['scope_value'] ) ? sanitize_text_field( wp_unslash( $_POST['scope_value'] ) ) : '';
	$back      = axismundi_actors_remote_admin_url();
	if ( 'actor' === $scope && absint( $value ) > 0 ) {
		$back = add_query_arg( 'actor_id', absint( $value ), $back );
	}
	if ( ! in_array( $scope, array( 'actor', 'instance', 'all' ), true ) || ! in_array( $operation, array( 'refresh', 'inspect', 'purge' ), true ) || ( 'refresh' === $operation && 'actor' !== $scope ) ) {
		wp_safe_redirect( add_query_arg( 'ax_actor_error', rawurlencode( __( 'Invalid remote image cache operation.', 'axismundi-actors' ) ), $back ) );
		exit;
	}
	if ( 'refresh' === $operation ) {
		$result = array( 'rows' => axismundi_actors_refresh_asset_cache( absint( $value ) ), 'directories' => 0 );
	} else {
		$result = axismundi_actors_purge_asset_cache( $scope, $value, 'inspect' === $operation );
	}
	wp_safe_redirect(
		add_query_arg(
			array(
				'ax_asset_rows' => (int) $result['rows'],
				'ax_asset_dirs' => (int) $result['directories'],
			),
			$back
		)
	);
	exit;
}
add_action( 'admin_post_axismundi_actors_asset_cache', 'axismundi_actors_handle_asset_cache' );

/** Save the optional remote image conversion policy. */
function axismundi_actors_handle_asset_settings() : void {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You cannot manage the remote image cache.', 'axismundi-actors' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'ax_actors_asset_settings' );
	$updated = axismundi_actors_set_asset_webp_enabled( ! empty( $_POST['webp_enabled'] ) );
	wp_safe_redirect( add_query_arg( 'ax_asset_rows', $updated, axismundi_actors_remote_admin_url() ) );
	exit;
}
add_action( 'admin_post_axismundi_actors_asset_settings', 'axismundi_actors_handle_asset_settings' );

/** Notify representation and transport plugins after a durable local profile edit. */
function axismundi_actors_profile_updated( int $identity_id ) : void {
	$actor = axismundi_actors_get_by_identity( $identity_id );
	if ( $actor instanceof Axismundi_Actor && $actor->is_local() ) {
		/**
		 * Actors owns the durable profile state, not its Activity representation or delivery.
		 * Consumers record only a public, changed representation and may safely ignore this.
		 *
		 * @param Axismundi_Actor $actor Fresh local Actor after a successful edit.
		 */
		do_action( 'axismundi_actors_local_actor_profile_updated', $actor );
	}
}

/** @return void */
function axismundi_actors_handle_set_visibility() : void {
	$id = isset( $_POST['identity_id'] ) ? absint( $_POST['identity_id'] ) : 0;
	check_admin_referer( 'ax_actors_visibility_' . $id );
	$actor = axismundi_actors_admin_profile_actor( $id );
	if ( is_wp_error( $actor ) ) {
		wp_die( esc_html__( 'You cannot manage this actor profile.', 'axismundi-actors' ), '', array( 'response' => 403 ) );
	}
	$status = isset( $_POST['status'] ) && 'public' === $_POST['status'] ? 'public' : 'disabled';
	$ok     = axismundi_actors_set_status( $actor->get_identity_id(), $status );
	if ( $ok ) {
		axismundi_actors_profile_updated( $actor->get_identity_id() );
	}
	axismundi_actors_redirect_result( add_query_arg( 'identity_id', $actor->get_identity_id(), axismundi_actors_admin_url() ), $ok ? true : new WP_Error( 'ax_actors_status', __( 'Could not update visibility.', 'axismundi-actors' ) ) );
}
add_action( 'admin_post_axismundi_actors_set_visibility', 'axismundi_actors_handle_set_visibility' );

/** Create a managed Group owned by the current user. */
function axismundi_actors_handle_create_managed_actor() : void {
	if ( ! current_user_can( 'edit_posts' ) ) {
		wp_die( esc_html__( 'You cannot create managed actors.', 'axismundi-actors' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'ax_actors_create_managed_group' );
	$handle = isset( $_POST['handle'] ) ? sanitize_text_field( wp_unslash( $_POST['handle'] ) ) : '';
	$name = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
	$summary = isset( $_POST['summary'] ) ? wp_kses_post( wp_unslash( $_POST['summary'] ) ) : '';
	$status = isset( $_POST['visibility'] ) && 'disabled' === $_POST['visibility'] ? 'disabled' : 'public';
	/*
	 * Validated by the model rather than trusted from the form, and defaulting to `Group` so that
	 * anything still posting the older shape keeps creating what it always did -- a missing field must
	 * not silently start producing a different kind of actor.
	 */
	$type = isset( $_POST['actor_type'] ) ? sanitize_text_field( wp_unslash( $_POST['actor_type'] ) ) : 'Group';
	$profile_args = isset( $_POST['federation_profile'] ) ? array( 'federation_profile' => sanitize_text_field( wp_unslash( $_POST['federation_profile'] ) ) ) : array();
	if ( 'Group' === $type && ! $profile_args ) { axismundi_actors_redirect_result( axismundi_actors_managed_actors_admin_url(), new WP_Error( 'ax_actors_profile_required', 'Choose a Group federation profile.' ) ); }
	$actor = axismundi_actors_create_managed_actor(
		array(
			...$profile_args,
			'owner_user_id'      => get_current_user_id(),
			'preferred_username' => $handle,
			'exact_handle'       => true,
			'actor_type'         => $type,
			'status'             => $status,
		)
	);
	$back = axismundi_actors_managed_actors_admin_url();
	if ( is_wp_error( $actor ) ) {
		axismundi_actors_redirect_result( $back, $actor );
	}
	$language = axismundi_actors_site_language();
	$results = array(
		axismundi_actors_set_text( $actor->get_identity_id(), 'name', $language, $name ),
		axismundi_actors_set_text( $actor->get_identity_id(), 'summary', $language, $summary ),
		axismundi_actors_set_default_language( $actor->get_identity_id(), $language ),
	);
	foreach ( $results as $result ) {
		if ( is_wp_error( $result ) ) {
			axismundi_actors_redirect_result( $back, $result );
		}
	}
	axismundi_actors_profile_updated( $actor->get_identity_id() );
	axismundi_actors_redirect_result( axismundi_actors_managed_actors_admin_url( $actor->get_identity_id() ), true );
}
add_action( 'admin_post_axismundi_actors_create_managed_actor', 'axismundi_actors_handle_create_managed_actor' );

/** Change a managed Group's public lifecycle state through its manager relation. */
function axismundi_actors_handle_set_managed_group_visibility() : void {
	$identity_id = isset( $_POST['identity_id'] ) ? absint( $_POST['identity_id'] ) : 0;
	check_admin_referer( 'ax_actors_managed_visibility_' . $identity_id );
	$actor = axismundi_actors_get_by_identity( $identity_id );
	if ( ! $actor instanceof Axismundi_Actor || ! $actor->has_principals() || ! axismundi_actors_can_manage( $actor ) ) {
		wp_die( esc_html__( 'You cannot manage this Group.', 'axismundi-actors' ), '', array( 'response' => 403 ) );
	}
	$status = isset( $_POST['status'] ) && 'disabled' === $_POST['status'] ? 'disabled' : 'public';
	$ok = axismundi_actors_set_status( $identity_id, $status );
	if ( $ok ) {
		axismundi_actors_profile_updated( $identity_id );
	}
	axismundi_actors_redirect_result( axismundi_actors_managed_actors_admin_url( $identity_id ), $ok ? true : new WP_Error( 'ax_actors_status', __( 'Could not update visibility.', 'axismundi-actors' ) ) );
}
add_action( 'admin_post_axismundi_actors_set_managed_group_visibility', 'axismundi_actors_handle_set_managed_group_visibility' );

/** Explicit site-administrator recovery registration for one managed Group. */
function axismundi_actors_handle_claim_managed_group() : void {
	$identity_id = isset( $_POST['identity_id'] ) ? absint( $_POST['identity_id'] ) : 0;
	check_admin_referer( 'ax_actors_claim_managed_group_' . $identity_id );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You cannot claim this Group.', 'axismundi-actors' ), '', array( 'response' => 403 ) );
	}
	axismundi_actors_redirect_result( axismundi_actors_managed_actors_admin_url( $identity_id ), axismundi_actors_claim_managed_group( $identity_id, get_current_user_id() ) );
}
add_action( 'admin_post_axismundi_actors_claim_managed_group', 'axismundi_actors_handle_claim_managed_group' );

/** @return void */
function axismundi_actors_handle_set_media() : void {
	$identity_id = isset( $_POST['identity_id'] ) ? absint( $_POST['identity_id'] ) : 0;
	check_admin_referer( 'ax_actors_media_' . $identity_id );
	$actor = axismundi_actors_get_by_identity( $identity_id );
	if ( ! $actor instanceof Axismundi_Actor || ! axismundi_actors_can_manage( $actor ) ) {
		wp_die( esc_html__( 'You cannot manage this actor profile.', 'axismundi-actors' ), '', array( 'response' => 403 ) );
	}
	$result = true;
	foreach ( array( 'avatar', 'header' ) as $role ) {
		$attachment_id = isset( $_POST[ $role . '_attachment_id' ] ) ? absint( $_POST[ $role . '_attachment_id' ] ) : 0;
		$outcome       = axismundi_actors_set_profile_media( $actor, $role, $attachment_id );
		if ( is_wp_error( $outcome ) && ! is_wp_error( $result ) ) {
			$result = $outcome;
		}
	}
	if ( ! is_wp_error( $result ) ) {
		axismundi_actors_profile_updated( $identity_id );
	}
	$back = axismundi_actors_management_back_url( $actor );
	axismundi_actors_redirect_result( $back, $result );
}
add_action( 'admin_post_axismundi_actors_set_media', 'axismundi_actors_handle_set_media' );

/** @return void */
function axismundi_actors_handle_set_texts() : void {
	$identity_id = isset( $_POST['identity_id'] ) ? absint( $_POST['identity_id'] ) : 0;
	check_admin_referer( 'ax_actors_texts_' . $identity_id );
	$actor = axismundi_actors_get_by_identity( $identity_id );
	if ( ! $actor instanceof Axismundi_Actor || ! axismundi_actors_can_manage( $actor ) ) {
		wp_die( esc_html__( 'You cannot manage this actor profile.', 'axismundi-actors' ), '', array( 'response' => 403 ) );
	}
	$source_language  = isset( $_POST['language_tag'] ) ? sanitize_text_field( wp_unslash( $_POST['language_tag'] ) ) : '';
	$profile_language = isset( $_POST['profile_language'] ) ? sanitize_text_field( wp_unslash( $_POST['profile_language'] ) ) : $source_language;
	$source_language  = axismundi_actors_normalize_language_tag( $source_language );
	$language         = $source_language;
	$target_language  = axismundi_actors_normalize_language_tag( $profile_language );
	$result           = true;
	if ( '' === $language || '' === $target_language ) {
		$result = new WP_Error( 'ax_actors_text_language', __( 'Enter a valid profile language.', 'axismundi-actors' ) );
	}
	$current_primary = axismundi_actors_serialization_language( $actor );
	if ( ! is_wp_error( $result ) && $target_language !== $language ) {
		$result = axismundi_actors_rename_text_language( $identity_id, $language, $target_language );
		if ( ! is_wp_error( $result ) && $language === $current_primary ) {
			$result = axismundi_actors_set_default_language( $identity_id, $target_language );
		}
		if ( ! is_wp_error( $result ) ) {
			$language = $target_language;
		}
	}
	$values = array(
		'summary' => isset( $_POST['summary'] ) ? wp_kses_post( wp_unslash( $_POST['summary'] ) ) : '',
		// Always what was typed. Nothing assembles this string any more, so nothing can be overwritten
		// by a set of parts that published themselves a moment ago.
		'name'    => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
	);
	if ( ! is_wp_error( $result ) ) {
		foreach ( $values as $field => $value ) {
			$outcome = axismundi_actors_set_text( $identity_id, $field, $language, $value );
			if ( is_wp_error( $outcome ) && ! is_wp_error( $result ) ) {
				$result = $outcome;
			}
		}
	}
	if ( ! is_wp_error( $result ) && ! empty( $_POST['make_primary'] ) ) {
		$result = axismundi_actors_make_profile_primary( $identity_id, $language );
	}
	if ( ! is_wp_error( $result ) ) {
		axismundi_actors_profile_updated( $identity_id );
	}
	$back = axismundi_actors_management_back_url( $actor );
	$normalized = axismundi_actors_normalize_language_tag( $language );
	if ( '' !== $normalized ) {
		$back = add_query_arg( 'ax_actor_lang', $normalized, $back );
	}
	axismundi_actors_redirect_result( $back, $result );
}
add_action( 'admin_post_axismundi_actors_set_texts', 'axismundi_actors_handle_set_texts' );

/** @return void */
function axismundi_actors_handle_set_profile_fields() : void {
	$identity_id = isset( $_POST['identity_id'] ) ? absint( $_POST['identity_id'] ) : 0;
	check_admin_referer( 'ax_actors_profile_fields_' . $identity_id );
	$actor = axismundi_actors_get_by_identity( $identity_id );
	if ( ! $actor instanceof Axismundi_Actor || ! axismundi_actors_can_manage( $actor ) ) {
		wp_die( esc_html__( 'You cannot manage this actor profile.', 'axismundi-actors' ), '', array( 'response' => 403 ) );
	}
	/*
	 * Sanitize where the input is read.
	 *
	 * axismundi_actors_normalize_profile_fields() already applies exactly these
	 * two functions and then validates the scheme and host, so nothing unsafe
	 * was ever stored. It is still wrong to read $_POST without sanitizing at
	 * the boundary: that is where a reader checks, and the normaliser's own
	 * pass has to stay regardless because other callers reach it directly.
	 */
	$names = isset( $_POST['profile_field_name'] ) && is_array( $_POST['profile_field_name'] )
		? array_map( 'sanitize_text_field', wp_unslash( $_POST['profile_field_name'] ) )
		: array();
	$urls  = isset( $_POST['profile_field_url'] ) && is_array( $_POST['profile_field_url'] )
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by axismundi_actors_sanitize_url_list(), which the scanner cannot follow; every arrangement it does recognise is either a fatal or a data loss, both recorded there.
		? axismundi_actors_sanitize_url_list( wp_unslash( $_POST['profile_field_url'] ) )
		: array();

	$fields = array();
	foreach ( array_values( $names ) as $position => $name ) {
		$fields[] = array(
			'name' => is_scalar( $name ) ? (string) $name : '',
			'url'  => isset( $urls[ $position ] ) && is_scalar( $urls[ $position ] ) ? (string) $urls[ $position ] : '',
		);
	}

	$result = axismundi_actors_save_profile_fields( $actor, $fields );
	$saved  = ! is_wp_error( $result );

	/*
	 * Sanitized in the same expression as the read, which is the shape a reader
	 * and a scanner can both confirm at a glance. sanitize_text_field() returns
	 * '' for an array, so a form posting one under this name yields no URL
	 * rather than a string cast, and esc_url_raw() then decides what survives.
	 */
	$verify_url = esc_url_raw( trim( sanitize_text_field( wp_unslash( $_POST['verify_profile_field_url'] ?? '' ) ) ) );

	if ( $saved && '' !== $verify_url ) {
		$result = axismundi_actors_verify_profile_field( $actor, $verify_url );
	}
	if ( $saved ) {
		axismundi_actors_profile_updated( $identity_id );
	}
	$back = axismundi_actors_management_back_url( $actor );
	axismundi_actors_redirect_result( $back, $result );
}
add_action( 'admin_post_axismundi_actors_set_profile_fields', 'axismundi_actors_handle_set_profile_fields' );

/** @return void */
function axismundi_actors_handle_set_follow_collections_visibility() : void {
	$identity_id = isset( $_POST['identity_id'] ) ? absint( $_POST['identity_id'] ) : 0;
	check_admin_referer( 'ax_actors_follow_collections_' . $identity_id );
	$actor = axismundi_actors_get_by_identity( $identity_id );
	if ( ! $actor instanceof Axismundi_Actor || ! axismundi_actors_can_manage( $actor ) ) {
		wp_die( esc_html__( 'You cannot manage this actor profile.', 'axismundi-actors' ), '', array( 'response' => 403 ) );
	}
	$visibility = isset( $_POST['visibility'] ) ? sanitize_key( wp_unslash( $_POST['visibility'] ) ) : '';
	$visibility = in_array( $visibility, array( 'public', 'count-only', 'private' ), true ) ? $visibility : 'public';
	$result     = axismundi_actors_set_follow_collections_visibility( $actor, $visibility );
	$back = axismundi_actors_management_back_url( $actor );
	axismundi_actors_redirect_result( $back, $result );
}
add_action( 'admin_post_axismundi_actors_set_follow_collections_visibility', 'axismundi_actors_handle_set_follow_collections_visibility' );

/**
 * Who runs one managed actor.
 *
 * Nobody logs in as an Organization. Everyone who publishes as it signs in with their own account
 * and holds a role here, which is what keeps an action attributable to a person afterwards -- a
 * shared password would make "who posted this" unanswerable, and revoking one person's access would
 * mean changing everybody's.
 *
 * Delegating needs `manager`. An `editor` may publish as the actor but not decide who else can,
 * because the authority to add people is what turns a role into a way of keeping it.
 *
 * @param Axismundi_Actor $actor Managed actor.
 * @return void
 */
function axismundi_actors_managers_form( Axismundi_Actor $actor ) : void {
	if ( ! $actor->has_principals() ) {
		return;
	}
	$identity_id  = $actor->get_identity_id();
	$can_delegate = axismundi_actors_principal_can_manage( $identity_id, 'wp_user', get_current_user_id(), 'manager' );
	// This unchanged login form edits WP User grants only, not Account or remote subjects.
	$managers     = array_filter( axismundi_actors_account_principals( $identity_id ), static fn( array $row ) : bool => 'wp_user' === $row['principal_kind'] );
	$roles        = array_keys( axismundi_actors_principal_roles() );
	$owner_count  = axismundi_actors_principal_owner_count( $identity_id, 'wp_user' );
	?>
	<h2><?php esc_html_e( 'Managers', 'axismundi-actors' ); ?></h2>
	<p class="description"><?php esc_html_e( 'Everyone here signs in with their own account and publishes as this actor. Nobody shares a password.', 'axismundi-actors' ); ?></p>
	<table class="widefat striped">
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Who', 'axismundi-actors' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Role', 'axismundi-actors' ); ?></th>
				<?php if ( $can_delegate ) : ?><th scope="col"><?php esc_html_e( 'Change', 'axismundi-actors' ); ?></th><?php endif; ?>
			</tr>
		</thead>
		<tbody>
		<?php foreach ( $managers as $ax_manager ) : ?>
			<?php
			$ax_user = get_userdata( (int) $ax_manager['principal_id'] );
			$ax_role = (string) $ax_manager['role'];
			// The one row the form does not offer to change: an actor with no owner has nobody left who
			// could appoint one, so the model refuses it and the screen does not pretend otherwise.
			$ax_last_owner = 'owner' === $ax_role && 1 === $owner_count;
			?>
			<tr>
				<td>
					<?php
					echo esc_html(
						$ax_user instanceof WP_User
							? $ax_user->display_name . ' (' . $ax_user->user_login . ')'
							/* translators: %d: user ID of an account that no longer exists. */
							: sprintf( __( 'Deleted account #%d', 'axismundi-actors' ), (int) $ax_manager['principal_id'] )
					);
					?>
				</td>
				<td><?php echo esc_html( $ax_role ); ?></td>
				<?php if ( $can_delegate ) : ?>
				<td>
					<?php if ( $ax_last_owner ) : ?>
						<span class="description"><?php esc_html_e( 'The last owner stays.', 'axismundi-actors' ); ?></span>
					<?php else : ?>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
							<?php wp_nonce_field( 'ax_actors_managers_' . $identity_id ); ?>
							<input type="hidden" name="action" value="axismundi_actors_save_manager">
							<input type="hidden" name="identity_id" value="<?php echo esc_attr( (string) $identity_id ); ?>">
							<input type="hidden" name="user_id" value="<?php echo esc_attr( (string) (int) $ax_manager['principal_id'] ); ?>">
							<select name="role">
								<?php foreach ( $roles as $ax_role_option ) : ?>
									<option value="<?php echo esc_attr( $ax_role_option ); ?>"<?php selected( $ax_role_option, $ax_role ); ?>><?php echo esc_html( $ax_role_option ); ?></option>
								<?php endforeach; ?>
							</select>
							<button type="submit" class="button"><?php esc_html_e( 'Save', 'axismundi-actors' ); ?></button>
						</form>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline">
							<?php wp_nonce_field( 'ax_actors_managers_' . $identity_id ); ?>
							<input type="hidden" name="action" value="axismundi_actors_remove_manager">
							<input type="hidden" name="identity_id" value="<?php echo esc_attr( (string) $identity_id ); ?>">
							<input type="hidden" name="user_id" value="<?php echo esc_attr( (string) (int) $ax_manager['principal_id'] ); ?>">
							<button type="submit" class="button button-link-delete"><?php esc_html_e( 'Remove', 'axismundi-actors' ); ?></button>
						</form>
					<?php endif; ?>
				</td>
				<?php endif; ?>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<?php if ( $can_delegate ) : ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'ax_actors_managers_' . $identity_id ); ?>
			<input type="hidden" name="action" value="axismundi_actors_save_manager">
			<input type="hidden" name="identity_id" value="<?php echo esc_attr( (string) $identity_id ); ?>">
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="ax-manager-login-<?php echo esc_attr( (string) $identity_id ); ?>"><?php esc_html_e( 'Add a manager', 'axismundi-actors' ); ?></label></th>
					<td>
						<input id="ax-manager-login-<?php echo esc_attr( (string) $identity_id ); ?>" name="user_login" type="text" class="regular-text" required>
						<select name="role">
							<?php foreach ( $roles as $ax_role_option ) : ?>
								<option value="<?php echo esc_attr( $ax_role_option ); ?>"<?php selected( 'editor', $ax_role_option ); ?>><?php echo esc_html( $ax_role_option ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Username or email address of an existing account on this site.', 'axismundi-actors' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Add manager', 'axismundi-actors' ), 'secondary' ); ?>
		</form>
	<?php endif; ?>
	<?php
}

/**
 * Grant one manager role, or change one.
 *
 * The authority is re-established from the relation and not taken from the form that drew the
 * button. The screen only renders these controls for a manager, but a POST can arrive from anywhere,
 * and this is the door rather than the decoration on it.
 *
 * @return void
 */
function axismundi_actors_handle_save_manager() : void {
	$identity_id = isset( $_POST['identity_id'] ) ? absint( $_POST['identity_id'] ) : 0;
	check_admin_referer( 'ax_actors_managers_' . $identity_id );
	$actor = axismundi_actors_get_by_identity( $identity_id );
	if ( ! $actor instanceof Axismundi_Actor || ! $actor->has_principals() || ! axismundi_actors_principal_can_manage( $identity_id, 'wp_user', get_current_user_id(), 'manager' ) ) {
		wp_die( esc_html__( 'You cannot change who manages this actor.', 'axismundi-actors' ), '', array( 'response' => 403 ) );
	}
	$back    = axismundi_actors_managed_actors_admin_url( $identity_id );
	$role    = isset( $_POST['role'] ) ? sanitize_key( wp_unslash( $_POST['role'] ) ) : '';
	$login   = isset( $_POST['user_login'] ) ? sanitize_text_field( wp_unslash( $_POST['user_login'] ) ) : '';
	$user_id = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
	if ( $user_id <= 0 && '' !== $login ) {
		$found = get_user_by( 'login', $login );
		if ( ! $found instanceof WP_User ) {
			$found = get_user_by( 'email', $login );
		}
		$user_id = $found instanceof WP_User ? (int) $found->ID : 0;
	}
	if ( $user_id <= 0 ) {
		axismundi_actors_redirect_result( $back, new WP_Error( 'ax_actors_manager_user', __( 'No account on this site matches that name.', 'axismundi-actors' ) ) );
	}
	axismundi_actors_redirect_result( $back, axismundi_actors_set_principal_role( $identity_id, 'wp_user', $user_id, $role ) );
}
add_action( 'admin_post_axismundi_actors_save_manager', 'axismundi_actors_handle_save_manager' );

/**
 * Revoke one manager.
 *
 * @return void
 */
function axismundi_actors_handle_remove_manager() : void {
	$identity_id = isset( $_POST['identity_id'] ) ? absint( $_POST['identity_id'] ) : 0;
	check_admin_referer( 'ax_actors_managers_' . $identity_id );
	$actor = axismundi_actors_get_by_identity( $identity_id );
	if ( ! $actor instanceof Axismundi_Actor || ! $actor->has_principals() || ! axismundi_actors_principal_can_manage( $identity_id, 'wp_user', get_current_user_id(), 'manager' ) ) {
		wp_die( esc_html__( 'You cannot change who manages this actor.', 'axismundi-actors' ), '', array( 'response' => 403 ) );
	}
	$back    = axismundi_actors_managed_actors_admin_url( $identity_id );
	$user_id = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
	axismundi_actors_redirect_result( $back, axismundi_actors_set_principal_role( $identity_id, 'wp_user', $user_id, null ) );
}
add_action( 'admin_post_axismundi_actors_remove_manager', 'axismundi_actors_handle_remove_manager' );
