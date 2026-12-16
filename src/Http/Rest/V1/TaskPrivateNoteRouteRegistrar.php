<?php

namespace Pandatask\Http\Rest\V1;

use Pandatask\Application\Security\TaskPrivateNoteAccessPolicy;
use Pandatask\Application\Task\TaskPrivateNoteService;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Registers and serves the deliberately isolated private-note REST surface.
 */
final class TaskPrivateNoteRouteRegistrar {

    private $namespace;

    private $service;

    private $policy;

    private $no_store_filter_registered = false;

    public function __construct( $namespace = 'pandatask/v1', $service = null, $policy = null ) {
        $this->namespace = $namespace;
        $this->policy    = $policy ?: new TaskPrivateNoteAccessPolicy();
        $this->service   = $service ?: new TaskPrivateNoteService( null, $this->policy );
    }

    public function register() {
        if ( ! $this->no_store_filter_registered ) {
            add_filter( 'rest_post_dispatch', array( $this, 'ensure_no_store' ), 10, 3 );
            $this->no_store_filter_registered = true;
        }

        register_rest_route(
            $this->namespace,
            '/tasks/(?P<id>\d+)/private-note',
            array(
                array(
                    'methods'             => 'GET',
                    'callback'            => array( $this, 'get_note' ),
                    'permission_callback' => array( $this, 'check_read_permission' ),
                ),
                array(
                    'methods'             => array( 'POST', 'PATCH' ),
                    'callback'            => array( $this, 'update_note' ),
                    'permission_callback' => array( $this, 'check_update_permission' ),
                    'args'                => array(
                        'content' => array(
                            'description' => __( 'Sanitized rich working-note HTML.', 'pandatask' ),
                            'type'        => 'string',
                            'required'    => true,
                            'validate_callback' => static function ( $value ) { return is_string( $value ); },
                        ),
                        'share_with_assignees' => array(
                            'description' => __( 'Allow current task assignees to read the note.', 'pandatask' ),
                            'type'        => 'boolean',
                            'required'    => true,
                            'validate_callback' => static function ( $value ) { return is_bool( $value ); },
                        ),
                        'share_with_supervisors' => array(
                            'description' => __( 'Allow current task supervisors to read the note.', 'pandatask' ),
                            'type'        => 'boolean',
                            'required'    => true,
                            'validate_callback' => static function ( $value ) { return is_bool( $value ); },
                        ),
                        'expected_version' => array(
                            'description' => __( 'Note version read before editing.', 'pandatask' ),
                            'type'        => 'integer',
                            'minimum'     => 0,
                            'required'    => true,
                            'validate_callback' => static function ( $value ) { return is_int( $value ) && $value >= 0; },
                        ),
                    ),
                ),
            )
        );
    }

    public function get_note( $request ) {
        $result = $this->service->getNote( (int) $request['id'], get_current_user_id() );

        return is_wp_error( $result ) ? $result : $this->response( $result, 200 );
    }

    public function update_note( $request ) {
        $result = $this->service->updateNote(
            (int) $request['id'],
            $this->bodyParams( $request ),
            get_current_user_id()
        );

        return is_wp_error( $result ) ? $result : $this->response( $result, 200 );
    }

    public function check_read_permission( $request ) {
        return $this->service->checkReadPermission( (int) $request['id'], get_current_user_id() );
    }

    public function check_update_permission( $request ) {
        return $this->service->checkUpdatePermission( (int) $request['id'], get_current_user_id() );
    }

    /**
     * Permission callbacks can short-circuit before a handler creates a
     * response. Apply the privacy header to the final REST response as well.
     */
    public function ensure_no_store( $response, $server, $request ) {
        unset( $server );

        if ( ! $request instanceof WP_REST_Request || ! preg_match( '#^/pandatask/v1/tasks/\d+/private-note$#i', $request->get_route() ) ) {
            return $response;
        }

        if ( $response instanceof WP_REST_Response ) {
            $response->header( 'Cache-Control', 'private, no-store' );
        }

        return $response;
    }

    private function bodyParams( $request ) {
        $body = method_exists( $request, 'get_json_params' ) ? $request->get_json_params() : array();

        if ( is_array( $body ) ) {
            return $body;
        }

        $body = method_exists( $request, 'get_body_params' ) ? $request->get_body_params() : array();

        return is_array( $body ) ? $body : array();
    }

    private function response( $data, $status ) {
        $response = new WP_REST_Response( $data, $status );
        $response->header( 'Cache-Control', 'private, no-store' );

        return $response;
    }
}
