<?php
/** WordPress administration view of registered collection identities. */
defined( 'ABSPATH' ) || exit;

final class Axismundi_Act_Collections_CMS {
	private const OBJECT_ROLES = array( 'replies', 'likes', 'shares' );
	private const ATTACHMENT_ACTION = 'axismundi_act_collection_attachment';

	private static function editable_actor( Axismundi_Actor $actor ) : bool {
		return $actor->is_local() && wp_is_uuid( $actor->get_uuid() )
			&& $actor->get_uri() === rest_url( AXISMUNDI_AP_ID_NAMESPACE . '/actors/' . $actor->get_uuid() )
			&& ! in_array( $actor->get_status(), array( 'disabled', 'tombstone' ), true );
	}

	private static function slot( Axismundi_Actor $actor, string $role ) : ?string {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SELECT collection_uuid FROM %i WHERE actor_identity_id=%d AND fixed_slot=%s',
			Axismundi_Act_Collections::table(), $actor->get_identity_id(), $role ) );
	}

	public static function save_attachment( Axismundi_Actor $actor, string $role, string $state, string $uuid = '' ) {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) { return self::error( 403, 'You cannot manage collection attachments.' ); }
		if ( ! Axismundi_Act_Collections::ready() ) { return self::error( 503, 'The collection registry is unavailable.' ); }
		$policy = function_exists( 'axismundi_actors_collection_attachment' ) ? axismundi_actors_collection_attachment( $actor, $role ) : null;
		if ( ! self::editable_actor( $actor ) || ! $policy || ! preg_match( '/^[a-z_]{1,24}$/D', $role )
			|| ! in_array( $state, array( 'off', 'unlisted', 'advertised' ), true )
			|| $policy['required'] || ( 'advertised' === $state && null === $policy['field'] )
			|| ( '' !== $uuid && ( 'off' === $state || ! wp_is_uuid( $uuid ) ) ) ) {
			return self::error( 400, 'Invalid collection attachment settings.' );
		}
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) { return self::error( 503, 'Collection settings could not be saved.' ); }
		$committed = false;
		try {
			$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT identity_id FROM %i WHERE identity_id=%d FOR UPDATE',
				axismundi_actors_actors_table(), $actor->get_identity_id() ) );
			$slot = self::slot( $actor, $role );
			if ( ! $locked || $wpdb->last_error ) { return self::error( 503, 'Collection settings could not be read.' ); }
			if ( $slot && ( 'off' === $state || '' !== $uuid ) ) {
				return self::error( 409, 'An issued collection cannot be removed or assigned a different UUID here.' );
			}
			if ( ! $slot && 'off' !== $state ) {
				$chosen = '' !== $uuid ? strtolower( $uuid ) : wp_generate_uuid4();
				// The unique indexes arbitrate races with other Actors and seed-on-read.
				$insert = $wpdb->query( $wpdb->prepare(
					'INSERT INTO %i (collection_uuid,actor_identity_id,kind,fixed_slot) VALUES (%s,%d,%s,%s) ON DUPLICATE KEY UPDATE id=id',
					Axismundi_Act_Collections::table(), $chosen, $actor->get_identity_id(), $role, $role
				) );
				if ( false === $insert ) { return self::error( 503, 'The collection UUID could not be issued.' ); }
				if ( 1 !== $insert ) { return self::error( 409, 'This UUID or collection slot is already in use.' ); }
			}
			if ( ! axismundi_actors_store_meta( $actor->get_identity_id(), 'collection:attachment:' . $role, $state )
				|| false === $wpdb->query( 'COMMIT' ) ) { return self::error( 503, 'Collection settings could not be saved.' ); }
			$committed = true;
			return true;
		} finally {
			if ( ! $committed ) { $wpdb->query( 'ROLLBACK' ); }
		}
	}

	public static function attachment_panel( Axismundi_Actor $actor ) : void {
		if ( ! current_user_can( 'manage_options' ) || ! self::editable_actor( $actor ) || ! Axismundi_Act_Collections::ready()
			|| ! function_exists( 'axismundi_actors_collection_roles' ) ) { return; }
		echo '<h2 id="ax-collection-attachments">Collections</h2>';
		if ( isset( $_GET['ax_collection_saved'] ) ) {
			echo '<div class="notice notice-success inline"><p>Collection settings saved.</p></div>';
		}
		echo '<table class="widefat striped"><thead><tr><th scope="col">Role</th><th scope="col">Collection UUID</th><th scope="col">Attachment</th></tr></thead><tbody>';
		foreach ( axismundi_actors_collection_roles() as $role => $definition ) {
			$policy = axismundi_actors_collection_attachment( $actor, $role );
			$slot = self::slot( $actor, $role );
			$state = ! $policy['attached'] ? 'off' : ( $policy['advertised'] ? 'advertised' : 'unlisted' );
			$labels = array( 'off' => 'Not attached', 'unlisted' => 'Attached, not advertised', 'advertised' => 'Advertised' );
			echo '<tr><th scope="row">' . esc_html( $role ) . '</th><td><code>' . esc_html( $slot ?? 'Not issued' ) . '</code></td><td>';
			if ( $definition['required'] ) {
				echo 'Required';
			} else {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				wp_nonce_field( self::ATTACHMENT_ACTION . ':' . $actor->get_uuid() . ':' . $role );
				echo '<input type="hidden" name="action" value="' . esc_attr( self::ATTACHMENT_ACTION ) . '">';
				echo '<input type="hidden" name="actor" value="' . esc_attr( $actor->get_uuid() ) . '">';
				echo '<input type="hidden" name="role" value="' . esc_attr( $role ) . '">';
				echo '<select name="state" aria-label="' . esc_attr( $role . ' attachment' ) . '">';
				foreach ( $labels as $value => $label ) {
					if ( 'off' === $value && $slot && 'off' !== $state ) { continue; }
					if ( 'advertised' === $value && null === $definition['field'] ) { continue; }
					echo '<option value="' . esc_attr( $value ) . '"' . selected( $state, $value, false ) . '>' . esc_html( $label ) . '</option>';
				}
				echo '</select> ';
				if ( ! $slot ) {
					echo '<input type="text" name="uuid" maxlength="36" placeholder="Optional UUID" aria-label="' . esc_attr( $role . ' UUID' ) . '"> ';
				}
				submit_button( 'Save', 'secondary', 'ax-collection-save-' . $role, false );
				echo '</form>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	public static function handle_attachment() : void {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'You cannot manage collection attachments.', '', array( 'response' => 403 ) ); }
		$post = static fn( string $key ): string => is_string( $_POST[ $key ] ?? null ) ? wp_unslash( $_POST[ $key ] ) : '';
		$actor_uuid = $post( 'actor' );
		$role = $post( 'role' );
		check_admin_referer( self::ATTACHMENT_ACTION . ':' . $actor_uuid . ':' . $role );
		$actor = wp_is_uuid( $actor_uuid ) ? axismundi_actors_get_by_uuid( $actor_uuid ) : null;
		if ( ! $actor ) { wp_die( 'Actor not found.', '', array( 'response' => 404 ) ); }
		$result = self::save_attachment( $actor, $role, $post( 'state' ), trim( $post( 'uuid' ) ) );
		if ( is_wp_error( $result ) ) {
			wp_die( esc_html( $result->get_error_message() ), '', array( 'response' => (int) ( $result->get_error_data()['status'] ?? 400 ), 'back_link' => true ) );
		}
		$url = wp_get_referer() ?: add_query_arg( 'identity_id', $actor->get_identity_id(), axismundi_actors_admin_url() );
		wp_safe_redirect( add_query_arg( 'ax_collection_saved', '1', $url ) . '#ax-collection-attachments' );
		exit;
	}

	private static function error( int $status, string $message ) : WP_Error {
		return new WP_Error( 'ax_collection_cms_' . $status, $message, array( 'status' => $status ) );
	}

	private static function scope( WP_REST_Request $request ) {
		if ( 'edit' !== ( $request->get_query_params()['context'] ?? null ) ) {
			return self::error( 400, 'Use context=edit.' );
		}
		if ( ! is_user_logged_in() ) { return self::error( 401, 'Sign in to read collection metadata.' ); }
		if ( function_exists( 'axismundi_op_proxy_viewer' ) && axismundi_op_proxy_viewer() ) {
			return self::error( 403, 'Collection metadata is not available through ActivityPub proxy reads.' );
		}
		if ( ! Axismundi_Act_Collections::ready() ) { return self::error( 503, 'The collection registry is unavailable.' ); }
		$admin = current_user_can( 'manage_options' );
		$actors = array();
		if ( ! $admin ) {
			foreach ( axismundi_actors_acting_actor_options( get_current_user_id() ) as $actor ) {
				if ( $actor->is_local() ) { $actors[ $actor->get_identity_id() ] = $actor->get_uri(); }
			}
		}
		return array( $admin, $actors );
	}

	private static function positive( $value ) : bool {
		return ( is_int( $value ) || is_string( $value ) ) && 1 === preg_match( '/^[1-9][0-9]{0,17}$/D', (string) $value );
	}

	private static function response( $body, array $headers = array() ) : WP_REST_Response {
		return new WP_REST_Response( $body, 200, $headers + array( 'Content-Type' => 'application/json', 'Cache-Control' => 'private, no-store' ) );
	}

	private static function post_source( int $id, string $uri = '' ) {
		return class_exists( 'Axismundi_OP_Post_Collection_Bindings' ) ? Axismundi_OP_Post_Collection_Bindings::describe( $id, $uri ) : null;
	}

	private static function can_read_source( array $scope, string $authority ) : bool {
		return $scope[0] || ( '' !== $authority && in_array( $authority, $scope[1], true ) );
	}

	/** Supply a Following membership predicate to the Actor directory, not an unscoped edit grant. */
	public static function actor_member_scope( $default, string $uuid, WP_REST_Request $request ) {
		$scope = self::scope( $request );
		if ( is_wp_error( $scope ) ) { return $scope; }
		$collection = Axismundi_Act_Collections::resolve( $uuid );
		if ( ! $collection ) { return self::error( 404, 'Collection not found.' ); }
		$actor = $collection['actor'] ?? null;
		if ( $actor instanceof Axismundi_Actor && ! self::can_read_source( $scope, $actor->get_uri() ) ) {
			return self::error( 404, 'Collection not found.' );
		}
		if ( 'following' !== ( $collection['role'] ?? null ) || ! $actor instanceof Axismundi_Actor ) {
			return self::error( 400, 'Only Following collections support Actor member queries.' );
		}
		if ( ! axismundi_act_relations_ready() ) { return self::error( 503, 'Following membership is unavailable.' ); }
		[ $where, $args ] = axismundi_act_accepted_follow_predicate( 'subject', $actor->get_uri(), 'f.' );
		return array(
			'sql' => "EXISTS (SELECT 1 FROM %i f WHERE {$where} AND f.object_actor_uri_hash=r.canonical_uri_hash AND BINARY f.object_actor_uri=BINARY r.canonical_uri)",
			'args' => array_merge( array( axismundi_act_relations_table() ), $args ),
		);
	}

	public static function listing( WP_REST_Request $request ) {
		global $wpdb;
		$scope = self::scope( $request );
		if ( is_wp_error( $scope ) ) { return $scope; }
		$q = $request->get_query_params();
		$role = $q['role'] ?? '';
		$page = $q['page'] ?? 1;
		$per_page = $q['per_page'] ?? 20;
		if ( array_diff( array_keys( $q ), array( 'rest_route', 'context', 'actor', 'post', 'object', 'role', 'page', 'per_page' ) )
			|| count( array_intersect_key( $q, array( 'actor' => true, 'post' => true, 'object' => true ) ) ) > 1
			|| ! is_string( $role ) || ( '' !== $role && ! preg_match( '/^[a-z_]{1,24}$/D', $role ) )
			|| ! self::positive( $page ) || ! self::positive( $per_page ) || (int) $per_page > 100 ) {
			return self::error( 400, 'Invalid collection filters or pagination.' );
		}
		$args = array( Axismundi_Act_Collections::table() );
		$object_scope = isset( $q['post'] ) || isset( $q['object'] );
		$source = null;
		if ( $object_scope ) {
			if ( isset( $q['post'] ) ) {
				if ( ! self::positive( $q['post'] ) ) { return self::error( 400, 'post must be a positive ID.' ); }
				$source = self::post_source( (int) $q['post'] );
			} else {
				$iri = $q['object'];
				if ( ! is_string( $iri ) || ! preg_match( '~^https?://[^\s]+$~iD', $iri ) || ! wp_parse_url( $iri, PHP_URL_HOST ) ) {
					return self::error( 400, 'object must be an absolute HTTP(S) IRI.' );
				}
				$source = axismundi_op_get_local_object( $iri );
				if ( $source && $source['object_uri'] !== $iri ) { $source = null; }
				$source ??= self::post_source( 0, $iri );
			}
			if ( is_wp_error( $source ) ) { return $scope[0] ? $source : self::error( 404, 'Collection owner not found.' ); }
			if ( ! $source || ! self::can_read_source( $scope, $source['authority_uri'] ?? $source['authority'] ) ) {
				return self::error( 404, 'Collection owner not found.' );
			}
			if ( isset( $source['local_uuid'] ) ) {
				$where = 'object_uuid=%s AND post_id IS NULL';
				$args[] = $source['local_uuid'];
			} else {
				$where = 'post_id=%d AND object_uuid IS NULL';
				$args[] = $source['id'];
			}
		} else {
			if ( in_array( $role, self::OBJECT_ROLES, true ) ) { return self::error( 400, 'This role requires a post or object owner.' ); }
			$where = 'object_uuid IS NULL AND post_id IS NULL';
			if ( isset( $q['actor'] ) ) {
				if ( ! is_string( $q['actor'] ) || ! wp_is_uuid( $q['actor'] ) ) { return self::error( 400, 'actor must be a UUID.' ); }
				$actor = axismundi_actors_get_by_uuid( $q['actor'] );
				if ( ! $actor || ! $actor->is_local() || ! self::can_read_source( $scope, $actor->get_uri() ) ) {
					return self::error( 404, 'Collection owner not found.' );
				}
				$where .= ' AND actor_identity_id=%d';
				$args[] = $actor->get_identity_id();
			} elseif ( ! $scope[0] ) {
				$ids = array_keys( $scope[1] );
				$where .= $ids ? ' AND actor_identity_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')' : ' AND 0=1';
				array_push( $args, ...$ids );
			}
		}
		if ( '' !== $role ) {
			$where .= $object_scope ? ' AND kind=%s' : ' AND fixed_slot=%s';
			$args[] = $role;
		}
		if ( ! $object_scope ) {
			return self::actor_page( $where, $args, (int) $page, (int) $per_page );
		}
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE $where", $args ) );
		if ( '' !== $wpdb->last_error ) { return self::error( 503, 'The collection registry could not be read.' ); }
		$pages = (int) ceil( $total / (int) $per_page );
		if ( (int) $page > max( 1, $pages ) ) { return self::error( 400, 'Invalid collection page.' ); }
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM %i WHERE $where ORDER BY id ASC LIMIT %d OFFSET %d",
			array_merge( $args, array( (int) $per_page, ( (int) $page - 1 ) * (int) $per_page ) )
		), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) { return self::error( 503, 'The collection registry could not be read.' ); }
		$items = array();
		foreach ( $rows as $row ) { $items[] = self::item( $row, $source ); }
		return self::response( $items, array( 'X-WP-Total' => $total, 'X-WP-TotalPages' => $pages ) );
	}

	/** Filter fixed slots before pagination, including legacy slots pending cleanup. */
	private static function actor_page( string $where, array $args, int $page, int $per_page ) {
		global $wpdb;
		$total = $cursor = 0;
		$offset = ( $page - 1 ) * $per_page;
		$items = array();
		do {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE ($where) AND id>%d ORDER BY id LIMIT 256",
				array_merge( $args, array( $cursor ) ) ), ARRAY_A );
			if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) { return self::error( 503, 'The collection registry could not be read.' ); }
			foreach ( $rows as $row ) {
				$cursor = (int) $row['id'];
				if ( (int) $row['actor_identity_id'] > 0 && null !== $row['fixed_slot'] ) {
					$actor = axismundi_actors_get_by_identity( (int) $row['actor_identity_id'] );
					if ( ! $actor || ! Axismundi_Act_Collections::actor_role_attached( $actor, $row['fixed_slot'] ) ) { continue; }
				}
				if ( $total++ >= $offset && count( $items ) < $per_page ) { $items[] = self::item( $row, null ); }
			}
		} while ( 256 === count( $rows ) );
		$pages = (int) ceil( $total / $per_page );
		if ( $page > max( 1, $pages ) ) { return self::error( 400, 'Invalid collection page.' ); }
		return self::response( $items, array( 'X-WP-Total' => $total, 'X-WP-TotalPages' => $pages ) );
	}

	public static function detail( WP_REST_Request $request ) {
		global $wpdb;
		$scope = self::scope( $request );
		if ( is_wp_error( $scope ) ) { return $scope; }
		$uuid = strtolower( (string) ( $request->get_url_params()['uuid'] ?? '' ) );
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE collection_uuid=%s', Axismundi_Act_Collections::table(), $uuid ), ARRAY_A );
		if ( '' !== $wpdb->last_error ) { return self::error( 503, 'The collection registry could not be read.' ); }
		if ( ! $row ) { return self::error( 404, 'Collection not found.' ); }
		$source = self::source( $row );
		if ( is_wp_error( $source ) ) { return $scope[0] ? $source : self::error( 404, 'Collection not found.' ); }
		if ( $source instanceof Axismundi_Actor && null !== $row['fixed_slot']
			&& ! Axismundi_Act_Collections::actor_role_attached( $source, $row['fixed_slot'] ) ) {
			return self::error( 404, 'Collection not found.' );
		}
		if ( ! $scope[0] ) {
			$allowed = $source instanceof Axismundi_Actor
				? isset( $scope[1][ $source->get_identity_id() ] )
				: is_array( $source ) && self::can_read_source( $scope, $source['authority_uri'] ?? $source['authority'] ?? '' );
			if ( ! $allowed ) { return self::error( 404, 'Collection not found.' ); }
		}
		$item = self::item( $row, $source );
		$contract = self::contract( $item['role'] );
		if ( $contract ) {
			$item['contract'] = $contract['id'];
			$item['membership_source'] = $contract['membership_source'];
			$item['ordering'] = $contract['ordering'];
		}
		return self::response( $item );
	}

	private static function source( array $row ) {
		if ( isset( $row['post_id'] ) ) { return self::post_source( (int) $row['post_id'] ); }
		if ( isset( $row['object_uuid'] ) ) { return axismundi_op_get_local_object( axismundi_op_local_object_uri( $row['object_uuid'] ) ); }
		return (int) $row['actor_identity_id'] > 0 ? axismundi_actors_get_by_identity( (int) $row['actor_identity_id'] ) : null;
	}

	private static function contract( ?string $role ) : ?array {
		if ( null === $role ) { return null; }
		$id = 'replies' === $role ? 'replies' : 'ap-' . str_replace( '_', '-', $role );
		$contract = axismundi_op_collection_contract( $id );
		return $contract ? array( 'id' => $id ) + $contract : null;
	}

	private static function item( array $row, $source ) : array {
		$source ??= self::source( $row );
		$uuid = $row['collection_uuid'];
		$id = axismundi_ap_rest_url( '/collections/' . $uuid );
		$status = 'closed';
		$advertised = null;
		$role = $row['fixed_slot'];
		if ( isset( $row['post_id'] ) ) {
			$role = $row['kind'];
			$owner = array( 'type' => 'post', 'id' => is_array( $source ) ? $source['uri'] : null, 'post_id' => (int) $row['post_id'] );
			$status = is_array( $source ) ? $source['status'] : 'closed';
			if ( 'active' === $status ) { $advertised = $role; }
		} elseif ( isset( $row['object_uuid'] ) ) {
			$role = $row['kind'];
			$owner = array( 'type' => 'object', 'id' => axismundi_op_local_object_uri( $row['object_uuid'] ), 'uuid' => $row['object_uuid'] );
			if ( is_array( $source ) ) {
				$status = axismundi_op_local_object_is_deleted( $source ) ? 'tombstone' : ( 'active' === $source['object_status'] ? 'active' : 'closed' );
				if ( 'active' === $status && ! empty( $source['publicly_readable'] ) && is_array( $source['document'] ) ) {
					$doc = Axismundi_Act_Collections::without_seeding( static fn() => axismundi_op_transform_local_body( new Axismundi_OP_Local_Source( $source ) ) );
					if ( $id === ( $doc[ $role ] ?? null ) ) { $advertised = $role; }
				}
			}
		} elseif ( 0 === (int) $row['actor_identity_id'] ) {
			$owner = array( 'type' => 'site' );
			if ( 'shared_inbox' === $role ) {
				$status = axismundi_op_shared_inbox_public() ? 'active' : 'closed';
				if ( function_exists( 'axismundi_activitypub_bridge_actor_inbox_available' ) && axismundi_activitypub_bridge_actor_inbox_available() ) {
					$advertised = 'endpoints.sharedInbox';
				}
			}
		} else {
			$actor = $source instanceof Axismundi_Actor && $source->is_local() ? $source : null;
			$owner = array( 'type' => 'actor', 'id' => $actor ? $actor->get_uri() : null, 'uuid' => $actor ? $actor->get_uuid() : null );
			if ( $actor ) {
				$status = 'tombstone' === $actor->get_status() ? 'tombstone' : ( axismundi_op_actor_visible( $actor ) ? 'active' : 'closed' );
				if ( 'active' === $status && null !== $role ) {
					$field = function_exists( 'axismundi_actors_collection_roles' )
						? ( axismundi_actors_collection_roles()[ $role ]['field'] ?? null )
						: ( 'moderators' === $role ? 'attributedTo' : $role );
					$doc = Axismundi_Act_Collections::without_seeding( static fn() => axismundi_op_actor_transform( $actor ) );
					if ( null !== $field && $id === ( $doc[ $field ] ?? null ) ) { $advertised = $field; }
				}
			}
		}
		$item = array( 'uuid' => $uuid, 'id' => $id, 'role' => $role, 'owner' => $owner, 'advertised_as' => $advertised, 'status' => $status );
		$contract = self::contract( $role );
		if ( 'active' === $status && 'exact' === ( $contract['total_capability'] ?? null ) ) {
			$request = new WP_REST_Request( 'GET', '/' . AXISMUNDI_AP_ID_NAMESPACE . '/collections/' . $uuid );
			$request->set_url_params( array( 'uuid' => $uuid ) );
			$projected = Axismundi_Act_Collections::without_seeding( static fn() => Axismundi_Act_Collections::read( $request ) );
			if ( ! is_wp_error( $projected ) ) {
				$root = rest_ensure_response( $projected );
				$total = $root->get_data()['totalItems'] ?? null;
				if ( ! $root->is_error() && is_int( $total ) && $total >= 0 ) { $item['total_items'] = $total; }
			}
		}
		return $item;
	}
}

add_filter( 'axismundi_actors_cms_actor_scope', array( Axismundi_Act_Collections_CMS::class, 'actor_member_scope' ), 10, 3 );
add_action( 'axismundi_actors_collection_admin_panel', array( Axismundi_Act_Collections_CMS::class, 'attachment_panel' ) );
add_action( 'admin_post_axismundi_act_collection_attachment', array( Axismundi_Act_Collections_CMS::class, 'handle_attachment' ) );
