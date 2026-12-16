<?php

namespace Pandatask\Http\Rest\V1;

final class ProjectFlowLayoutRouteRegistrar {

    private $namespace;
    private $permissions;
    private $handler;

    public function __construct( $namespace = 'pandatask/v1', $permissions = null, $handler = null ) {
        $this->namespace   = $namespace;
        $this->permissions = $permissions ?: new PermissionChecker();
        $this->handler     = $handler ?: new ProjectFlowLayoutRouteHandler();
    }

    public function register() {
        register_rest_route(
            $this->namespace,
            '/projects/(?P<id>\d+)/flow-layout',
            array(
                array(
                    'methods'             => 'GET',
                    'callback'            => array( $this->handler, 'get_layout' ),
                    'permission_callback' => array( $this->permissions, 'check_project_permission' ),
                ),
                array(
                    'methods'             => 'POST',
                    'callback'            => array( $this->handler, 'save_layout' ),
                    'permission_callback' => array( $this->permissions, 'check_project_manage_permission' ),
                ),
            )
        );
    }
}
