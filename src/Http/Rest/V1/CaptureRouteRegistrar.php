<?php
/**
 * Authenticated desktop capture protocol routes.
 *
 * @package Pandatask
 */

namespace Pandatask\Http\Rest\V1;

use WP_REST_Request;
use WP_REST_Response;

/** Fixed route vocabulary, independent from ordinary Note capture. */
final class CaptureRouteRegistrar {
	/**
	 * Construct.
	 *
	 * @param CaptureRouteHandler|null $handler Callbacks.
	 * @param PermissionChecker|null   $permissions Authentication.
	 */
	public function __construct( private ?CaptureRouteHandler $handler = null, private ?PermissionChecker $permissions = null ) {
		$this->handler     = $handler ?? new CaptureRouteHandler();
		$this->permissions = $permissions ?? new PermissionChecker();
	}

	/** Register the frozen version-one protocol. */
	public function register(): void {
		$uuid   = '[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}';
		$base   = '/captures/(?P<capture_id>' . $uuid . ')';
		$routes = array(
			'/capture-capabilities' => array( 'GET', 'capabilities' ),
			'/captures'             => array( 'POST', 'submit' ),
			$base                   => array( 'GET', 'get' ),
			$base . '/assets/(?P<asset_id>' . $uuid . ')/chunks/(?P<index>\d+)' => array( 'PUT', 'chunk' ),
			$base . '/commit'       => array( 'POST', 'commit' ),
		);
		foreach ( $routes as $path => $operation ) {
			register_rest_route(
				'pandatask/v1',
				$path,
				array(
					'methods'             => $operation[0],
					'callback'            => array( $this->handler, $operation[1] ),
					'permission_callback' => array( $this->permissions, 'check_user_logged_in_permission' ),
				)
			);
		}
		add_filter( 'rest_post_dispatch', array( $this, 'no_store' ), 10, 3 );
	}

	/**
	 * Apply private headers to protocol errors as well as successful receipts.
	 *
	 * @param mixed           $response Response.
	 * @param mixed           $server Server.
	 * @param WP_REST_Request $request Request.
	 * @return mixed Response.
	 */
	public function no_store( $response, $server, WP_REST_Request $request ) {
		if ( preg_match( '#^/pandatask/v1/(?:captures(?:/|$)|capture-capabilities$)#', $request->get_route() ) && $response instanceof WP_REST_Response ) {
			$response->header( 'Cache-Control', 'private, no-store' );
			$response->header( 'Pragma', 'no-cache' );
		}
		return $response;
	}
}
