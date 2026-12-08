<?php
/** Versionless resource routes. Existing identities are never inferred or rewritten here. */
defined( 'ABSPATH' ) || exit;

final class Axismundi_OP_Staged_AP_Resources {
	public static function missing() : WP_Error {
		return new WP_Error( 'ax_ap_resource_not_found', 'ActivityPub resource not found.', array( 'status' => 404 ) );
	}

	public static function response( $document, int $status = 200 ) {
		return is_wp_error( $document ) ? $document : new WP_REST_Response( $document, $status, array(
			'Content-Type'  => 'application/activity+json',
			'Cache-Control' => 'private, no-store',
		) );
	}

	public static function read( WP_REST_Request $request ) {
		$params = $request->get_url_params();
		$uuid   = strtolower( $params['uuid'] );
		$kind   = $params['resource'];
		$uri    = axismundi_ap_rest_url( '/' . $kind . '/' . $uuid );
		switch ( $kind ) {
			case 'actors':
				if ( array_key_exists( 'context', $request->get_query_params() ) ) {
					return class_exists( 'Axismundi_Actors_CMS' ) ? Axismundi_Actors_CMS::read( $request )
						: new WP_Error( 'ax_actor_ledger_unavailable', 'The Actor ledger is unavailable.', array( 'status' => 501 ) );
				}
				$actor = axismundi_actors_get_by_uuid( $uuid );
				if ( ! $actor || ! $actor->is_local() || $uri !== $actor->get_uri() || ! axismundi_op_actor_visible( $actor ) ) { return self::missing(); }
				return self::response( axismundi_op_application_actor_document( $actor ) );
			case 'activities':
				if ( array_key_exists( 'context', $request->get_query_params() ) ) {
					return class_exists( 'Axismundi_Act_CMS' ) ? Axismundi_Act_CMS::detail( $request )
						: new WP_Error( 'ax_activity_ledger_unavailable', 'The Activity ledger is unavailable.', array( 'status' => 501 ) );
				}
				$activity = function_exists( 'axismundi_act_get' ) ? axismundi_act_get( $uri ) : null;
				if ( ! $activity || $uuid !== $activity->get_local_uuid() ) { return self::missing(); }
				return self::response( axismundi_op_read_activity_jsonld( $uri ) );
			case 'objects':
				if ( array_key_exists( 'context', $request->get_query_params() ) ) {
					return Axismundi_OP_Objects_CMS::detail( $request, false );
				}
				$row = axismundi_op_get_local_object( $uri );
				if ( ! $row || $uuid !== $row['local_uuid'] || empty( $row['publicly_readable'] ) ) { return self::missing(); }
				$status = axismundi_op_local_object_is_deleted( $row ) ? 410 : 200;
				return self::response( axismundi_op_transform_object( new Axismundi_OP_Local_Source( $row ) ), $status );
		}
		return self::missing();
	}
}

add_action( 'rest_api_init', static function () : void {
	register_rest_route( AXISMUNDI_AP_ID_NAMESPACE, '/activities', array(
		'methods' => WP_REST_Server::READABLE,
		'permission_callback' => '__return_true',
		'callback' => static function ( WP_REST_Request $request ) {
			if ( ! array_key_exists( 'context', $request->get_query_params() ) ) {
				return new WP_Error( 'rest_no_route', __( 'No route was found matching the URL and request method.', 'axismundi-object-projections' ), array( 'status' => 404 ) );
			}
			return class_exists( 'Axismundi_Act_CMS' ) ? Axismundi_Act_CMS::listing( $request )
				: new WP_Error( 'ax_activity_ledger_unavailable', 'The Activity ledger is unavailable.', array( 'status' => 501 ) );
		},
	) );
	register_rest_route( AXISMUNDI_AP_ID_NAMESPACE,
		'/(?P<resource>actors|activities|objects)/(?P<uuid>[0-9a-f-]{36})', array(
			'methods'             => WP_REST_Server::READABLE,
			'permission_callback' => '__return_true',
			'callback'            => array( Axismundi_OP_Staged_AP_Resources::class, 'read' ),
			'args'                => array(
				'uuid'   => array( 'type' => 'string', 'format' => 'uuid', 'required' => true ),
				'page'   => array( 'type' => 'integer', 'minimum' => 1 ),
				'cursor' => array( 'type' => 'string', 'default' => '' ),
				'type' => array( 'type' => 'string' ),
				'activity_type' => array( 'type' => 'string' ),
				'object_type' => array( 'type' => 'string' ),
				'audience' => array( 'type' => 'string' ),
				'in_reply_to' => array( 'type' => 'string' ),
			),
		)
	);
} );
