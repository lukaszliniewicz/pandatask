<?php

namespace Pandatask\Http\Rest\V1;

use Pandatask\Application\Project\ProjectFlowLayoutService;
use WP_Error;
use WP_REST_Response;

final class ProjectFlowLayoutRouteHandler {

    private $service;

    public function __construct( $service = null ) {
        $this->service = $service ?: new ProjectFlowLayoutService();
    }

    public function get_layout( $request ) {
        $result = $this->service->getLayout( (int) $request['id'], get_current_user_id() );

        return is_wp_error( $result ) ? $result : $this->response( $result );
    }

    public function save_layout( $request ) {
        if ( method_exists( $request, 'get_body' ) && strlen( (string) $request->get_body() ) > 2097152 ) {
            return new WP_Error(
                'pandatask_invalid_flow_layout',
                __( 'The flow layout payload is invalid.', 'pandatask' ),
                array( 'status' => 400 )
            );
        }
        $body = $request->get_json_params();
        $body = is_array( $body ) ? $body : array();
        $result = $this->service->saveLayout( (int) $request['id'], $body, get_current_user_id() );

        return is_wp_error( $result ) ? $result : $this->response( $result );
    }

    private function response( $data ) {
        $response = new WP_REST_Response( $data, 200 );
        $response->header( 'Cache-Control', 'private, no-store' );

        return $response;
    }
}
