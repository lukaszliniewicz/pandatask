<?php
/**
 * Independent notes REST registration.
 *
 * @package Pandatask
 */

namespace Pandatask\Http\Rest\V1;

use Pandatask\Domain\Note\NoteSourceGroup;
use WP_REST_Request;
use WP_REST_Response;

/** Registers fixed note routes; domain services enforce audience and versions. */
final class NoteRouteRegistrar {

	/**
	 * Domain-backed callbacks.
	 *
	 * @var NoteRouteHandler
	 */
	private NoteRouteHandler $handler;
	/**
	 * Authentication callback.
	 *
	 * @var PermissionChecker
	 */
	private PermissionChecker $permissions;

	/**
	 * Initialize fixed route dependencies.
	 *
	 * @param NoteRouteHandler|null  $handler     Note callbacks.
	 * @param PermissionChecker|null $permissions Authentication checks.
	 */
	public function __construct( ?NoteRouteHandler $handler = null, ?PermissionChecker $permissions = null ) {
		$this->handler     = $handler ?? new NoteRouteHandler();
		$this->permissions = $permissions ?? new PermissionChecker();
	}

	/** Register the independent notes API. */
	public function register(): void {
		$id    = array(
			'type'    => 'integer',
			'minimum' => 1,
			'maximum' => 9007199254740991,
		);
		$paths = array(
			'/notes'                        => array(
				'GET'  => 'list_notes',
				'POST' => 'capture',
			),
			'/notes/groups'                 => array( 'GET' => 'list_groups' ),
			'/notes/(?P<id>\d+)'            => array(
				'GET'    => 'get_note',
				'PATCH'  => 'update_note',
				'DELETE' => 'purge',
			),
			'/notes/(?P<id>\d+)/actions'    => array( 'POST' => 'create_action' ),
			'/notes/(?P<id>\d+)/export'     => array( 'GET' => 'export_snapshot' ),
			'/notes/(?P<id>\d+)/references' => array( 'POST' => 'link' ),
			'/notes/(?P<id>\d+)/references/(?P<target_type>project|task|note)/(?P<target_id>\d+)' => array( 'DELETE' => 'unlink' ),
			'/notes/(?P<id>\d+)/publish'    => array( 'POST' => 'publish' ),
			'/notes/(?P<id>\d+)/revisions'  => array( 'GET' => 'history' ),
			'/notes/(?P<id>\d+)/revisions/(?P<version>\d+)' => array( 'GET' => 'revision' ),
			'/notes/(?P<id>\d+)/revisions/(?P<version>\d+)/restore' => array( 'POST' => 'restore_revision' ),
			'/notes/(?P<id>\d+)/source'     => array( 'POST' => 'move_to_source' ),
			'/notes/(?P<id>\d+)/trash'      => array( 'POST' => 'trash' ),
			'/notes/(?P<id>\d+)/restore'    => array( 'POST' => 'restore' ),
		);
		foreach ( $paths as $path => $methods ) {
			$endpoints = array();
			foreach ( $methods as $method => $callback ) {
				$args = array();
				$list = 'GET' === $method && in_array( $path, array( '/notes', '/notes/groups' ), true );
				if ( $list ) {
					$args = array(
						'scope'       => array(
							'type' => 'string',
							'enum' => array( 'visible', 'private', 'board' ),
						),
						'state'       => array(
							'type' => 'string',
							'enum' => array( 'active', 'trash', 'all' ),
						),
						'board_name'  => array(
							'type'    => 'string',
							'pattern' => '^[a-z0-9][a-z0-9_-]{0,190}$',
						),
						'search'      => array(
							'type'      => 'string',
							'maxLength' => 200,
						),
						'category_id' => $id,
						'target_id'   => $id,
						'target_type' => array(
							'type' => 'string',
							'enum' => array( 'project', 'task', 'note' ),
						),
						'unfiled'     => array( 'type' => 'boolean' ),
						'source_key'  => array(
							'type'    => 'string',
							'pattern' => NoteSourceGroup::KEY_PATTERN,
						),
						'sort'        => array(
							'type' => 'string',
							'enum' => array( 'updated', 'newest', 'oldest', 'reading' ),
						),
					);
				}
				if ( $list || ( 'GET' === $method && str_ends_with( $path, '/revisions' ) ) ) {
					$args['page']     = $id;
					$args['per_page'] = array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
					);
				}
				foreach ( array( 'id', 'version', 'target_id' ) as $parameter ) {
					if ( str_contains( $path, '(?P<' . $parameter . '>' ) ) {
						$args[ $parameter ] = $id;
					}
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
		add_filter( 'rest_post_dispatch', array( $this, 'no_store' ), 10, 3 );
	}

	/**
	 * Apply private headers to success and error responses for note routes.
	 *
	 * @param mixed           $response Dispatched response.
	 * @param mixed           $server   REST server.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 */
	public function no_store( $response, $server, WP_REST_Request $request ) {
		if ( preg_match( '#^/pandatask/v1/notes(?:/|$)#', $request->get_route() ) && $response instanceof WP_REST_Response ) {
			$response->header( 'Cache-Control', 'private, no-store' );
			$response->header( 'Pragma', 'no-cache' );
		}
		return $response;
	}
}
