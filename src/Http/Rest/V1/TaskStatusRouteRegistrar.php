<?php

namespace Pandatask\Http\Rest\V1;

use Pandatask\Application\Security\BoardAccessPolicy;
use Pandatask\Application\Task\TaskStatusService;
use Pandatask\Http\Rest\V1\Support\RequestHelper;
use WP_Error;
use WP_REST_Response;
use WP_REST_Server;

/** Registers the board status registry API with read/manage policy isolation. */
final class TaskStatusRouteRegistrar {

    private $namespace;
    private $status_service;
    private $board_access_policy;

    public function __construct( $namespace = 'pandatask/v1', $status_service = null, $board_access_policy = null ) {
        $this->namespace = $namespace;
        $this->status_service = $status_service ?: new TaskStatusService();
        $this->board_access_policy = $board_access_policy ?: new BoardAccessPolicy();
    }

    public function register() {
        register_rest_route(
            $this->namespace,
            '/boards/(?P<board_name>[\\w-]+)/statuses',
            array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array( $this, 'get_statuses' ),
                    'permission_callback' => array( $this, 'check_read_permission' ),
                    'args'                => array( 'board_name' => $this->boardArgument() ),
                ),
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array( $this, 'create_status' ),
                    'permission_callback' => array( $this, 'check_manage_permission' ),
                    'args'                => array_merge(
                        array( 'board_name' => $this->boardArgument() ),
                        array(
                            'label' => array(
                                'description' => __( 'Display label for the new status.', 'pandatask' ),
                                'type' => 'string',
                                'required' => true,
                                'minLength' => 1,
                                'maxLength' => 80,
                            ),
                            'color' => array(
                                'description' => __( 'Six-digit hexadecimal status colour.', 'pandatask' ),
                                'type' => 'string',
                                'required' => true,
                                'pattern' => '^#[0-9a-fA-F]{6}$',
                            ),
                        )
                    ),
                ),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'reorder_statuses' ),
					'permission_callback' => array( $this, 'check_manage_permission' ),
					'args'                => array_merge(
						array( 'board_name' => $this->boardArgument() ),
						array(
							'order' => array(
								'description' => __( 'Every status key exactly once, in the new order.', 'pandatask' ),
								'type'        => 'array',
								'required'    => true,
								'items'       => array( 'type' => 'string' ),
							),
						)
					),
				),
            )
        );

        register_rest_route(
            $this->namespace,
            '/boards/(?P<board_name>[\\w-]+)/statuses/(?P<key>[a-z0-9][a-z0-9-]{0,19})',
            array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array( $this, 'update_status' ),
                    'permission_callback' => array( $this, 'check_manage_permission' ),
                    'args'                => array_merge(
                        array(
                            'board_name' => $this->boardArgument(),
                            'key' => array(
                                'description' => __( 'Status key.', 'pandatask' ),
                                'type' => 'string',
                                'required' => true,
                            ),
                        ),
                        array(
                            'expected_version' => array(
                                'description' => __( 'Version read before editing the status.', 'pandatask' ),
                                'type' => 'integer',
                                'required' => true,
                                'minimum' => 0,
                            ),
                            'label' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 80 ),
                            'color' => array( 'type' => 'string', 'pattern' => '^#[0-9a-fA-F]{6}$' ),
                            'is_active' => array( 'type' => 'boolean' ),
                        )
                    ),
                ),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_status' ),
					'permission_callback' => array( $this, 'check_manage_permission' ),
					'args'                => array(
						'board_name' => $this->boardArgument(),
						'key'        => array(
							'description' => __( 'Status key.', 'pandatask' ),
							'type'        => 'string',
							'required'    => true,
						),
					),
				),
			)
		);
	}

    public function check_read_permission( $request ) {
        return $this->board_access_policy->canReadBoard( sanitize_key( $request['board_name'] ), get_current_user_id() );
    }

    public function check_manage_permission( $request ) {
        return $this->board_access_policy->canManageBoard( sanitize_key( $request['board_name'] ), get_current_user_id() );
    }

    public function get_statuses( $request ) {
        $board_name = sanitize_key( $request['board_name'] );
        $manage = $this->board_access_policy->canManageBoard( $board_name, get_current_user_id() );

        return new WP_REST_Response(
            array(
                'statuses' => $this->status_service->getStatusesWithTaskCounts( $board_name ),
                'can_manage' => true === $manage,
            ),
            200
        );
    }

    public function create_status( $request ) {
        $board_name = sanitize_key( $request['board_name'] );
        $data = RequestHelper::bodyParams( $request );
        $data['label'] = $data['label'] ?? $request['label'] ?? '';
        $data['color'] = $data['color'] ?? $request['color'] ?? '';
        $status = $this->status_service->createStatus( $board_name, $data );

        return is_wp_error( $status ) ? $status : new WP_REST_Response( array( 'status' => $status ), 201 );
    }

    public function update_status( $request ) {
        $board_name = sanitize_key( $request['board_name'] );
        $status_key = sanitize_key( $request['key'] );
        $data = RequestHelper::bodyParams( $request );
        foreach ( array( 'expected_version', 'label', 'color', 'is_active' ) as $field ) {
            if ( ! array_key_exists( $field, $data ) && isset( $request[ $field ] ) ) {
                $data[ $field ] = $request[ $field ];
            }
        }
        $status = $this->status_service->updateStatus( $board_name, $status_key, $data );

        return is_wp_error( $status ) ? $status : new WP_REST_Response( array( 'status' => $status ), 200 );
    }

	/**
	 * Store a new status order for a board.
	 *
	 * @param \WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function reorder_statuses( $request ) {
		$board_name = sanitize_key( $request['board_name'] );
		$data       = RequestHelper::bodyParams( $request );
		$order      = $data['order'] ?? ( isset( $request['order'] ) ? $request['order'] : null );
		$statuses   = $this->status_service->reorderStatuses( $board_name, $order );

		return is_wp_error( $statuses ) ? $statuses : new WP_REST_Response( array( 'statuses' => $statuses ), 200 );
	}

	/**
	 * Delete an unused custom status from a board.
	 *
	 * @param \WP_REST_Request $request Current request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_status( $request ) {
		$board_name = sanitize_key( $request['board_name'] );
		$status_key = sanitize_key( $request['key'] );
		$deleted    = $this->status_service->deleteStatus( $board_name, $status_key );

		$response = array(
			'message' => __( 'Status deleted', 'pandatask' ),
			'key'     => $status_key,
		);
		return is_wp_error( $deleted ) ? $deleted : new WP_REST_Response( $response, 200 );
	}

    private function boardArgument() {
        return array(
            'description' => __( 'Board name.', 'pandatask' ),
            'type' => 'string',
            'required' => true,
            'sanitize_callback' => 'sanitize_key',
        );
    }
}
