<?php
/**
 * Protected image routes and binary response delivery.
 *
 * @package Pandatask
 */

namespace Pandatask\Http\Rest\V1;

use Pandatask\Infrastructure\Media\NoteAssetStream;
use WP_REST_Request;
use WP_REST_Response;

/** Registers authenticated image endpoints beneath the owning note. */
final class NoteAssetRouteRegistrar {
	/**
	 * Construct route dependencies.
	 *
	 * @param ?NoteAssetRouteHandler $handler Image callbacks.
	 * @param ?PermissionChecker     $permissions Authentication checks.
	 */
	public function __construct( private ?NoteAssetRouteHandler $handler = null, private ?PermissionChecker $permissions = null ) {
		$this->handler     = $handler ?? new NoteAssetRouteHandler();
		$this->permissions = $permissions ?? new PermissionChecker();
	}

	/** Register fixed protected image routes. */
	public function register(): void {
		$id = array(
			'type'    => 'integer',
			'minimum' => 1,
			'maximum' => 9007199254740991,
		);
		foreach ( array(
			'/notes/(?P<id>\d+)/assets'                   => array( 'POST' => 'add' ),
			'/notes/(?P<id>\d+)/assets/(?P<asset_id>\d+)' => array(
				'GET'    => 'get',
				'DELETE' => 'remove',
				'PATCH'  => 'update_metadata',
			),
			'/notes/(?P<id>\d+)/assets/(?P<asset_id>\d+)/content' => array( 'GET,HEAD' => 'content' ),
		) as $path => $methods ) {
			$endpoints = array();
			foreach ( $methods as $method => $callback ) {
				$args = array( 'id' => $id );
				if ( str_contains( $path, '(?P<asset_id>' ) ) {
					$args['asset_id'] = $id;
				}
				if ( 'get' === $callback ) {
					$args['include_content'] = array( 'type' => 'boolean' );
				}
				$endpoints[] = array(
					'methods'             => $method,
					'callback'            => array( $this->handler, $callback ),
					'permission_callback' => array( $this->permissions, 'check_user_logged_in_permission' ),
					'args'                => $args,
				);
			}
			register_rest_route( 'pandatask/v1', $path, $endpoints );
		}
		add_filter( 'rest_pre_serve_request', array( $this, 'serve_content' ), 10, 4 );
	}

	/**
	 * Deliver validated image bytes instead of JSON encoding binary content.
	 *
	 * @param bool             $served Whether another callback served it.
	 * @param WP_REST_Response $response Dispatched response.
	 * @param WP_REST_Request  $request Request route and method.
	 * @param mixed            $server REST server.
	 * @return bool Whether the response was served.
	 */
	public function serve_content( bool $served, WP_REST_Response $response, WP_REST_Request $request, $server ): bool {
		unset( $server );
		if ( $served || ! preg_match( '#^/pandatask/v1/notes/\d+/assets/\d+/content$#D', $request->get_route() ) || ! in_array( $response->get_status(), array( 200, 206 ), true ) || ! $response->get_data() instanceof NoteAssetStream ) {
			return $served;
		}
		$response->get_data()->deliver( 'HEAD' === $request->get_method() );
		return true;
	}
}
