<?php
/**
 * Refuses Pandatask requests whose query or body contradicts a route segment.
 *
 * @package Pandatask
 */

namespace Pandatask\Http\Rest\V1;

use WP_Error;
use WP_REST_Request;

/**
 * WordPress reads a request parameter from the JSON body, the form body and
 * the query string before the URL, so `?id=7` on `/tasks/9` makes
 * `$request['id']` 7. Permission callbacks read the task id from the URL
 * (PermissionChecker); this guard makes sure every handler's
 * `$request['id']` and `$request['task_id']` is that same URL value, so a
 * permission check and its handler can never look at two different tasks.
 * A request that repeats a route segment with another value is refused
 * before its permission callback runs, as the Network's route policy does.
 *
 * Board names are lower-cased in the URL first: board columns compare
 * case-insensitively, so `GROUP_12` is group 12's board to the database and
 * must be to everything else (S2, 16 Dec 2026; BoardAccessPolicy matches
 * lower-case names too). A query or body `board_name` naming another board
 * is refused the same way; one naming the same board in another case is
 * lower-cased with it.
 */
final class RouteParameterGuard {

	private const GUARDED = array( 'id', 'task_id', 'board_name' );

	/**
	 * Whether the filter is registered.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/**
	 * Register the guard once.
	 *
	 * @return void
	 */
	public static function register() {
		if ( self::$registered ) {
			return;
		}

		self::$registered = true;
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'beforeCallbacks' ), 5, 3 );
	}

	/**
	 * Refuse a Pandatask request whose query or body names a route segment with another value.
	 *
	 * @param mixed           $response Earlier filter result.
	 * @param array           $handler  Matched route handler.
	 * @param WP_REST_Request $request  Current request.
	 * @return mixed The earlier result, or the refusal.
	 */
	public static function beforeCallbacks( $response, $handler, $request ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the class's camelCase API.
		unset( $handler );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		// WordPress matches routes without regard to case, so /PANDATASK/v1/
		// reaches the same handlers (Opus review, 16 Dec 2026).
		if ( 0 !== stripos( (string) $request->get_route(), '/pandatask/v1/' ) ) {
			return $response;
		}

		$url_params = (array) $request->get_url_params();
		if ( isset( $url_params['board_name'] ) && is_string( $url_params['board_name'] ) ) {
			$url_params['board_name'] = strtolower( $url_params['board_name'] );
			$request->set_url_params( $url_params );
		}

		$conflict = self::conflictingParameter( $request );
		if ( null === $conflict ) {
			// A body or query board_name that passed names the same board;
			// give handlers the lower-case name wherever they read it.
			// set_param() updates every source that holds the key.
			if ( isset( $url_params['board_name'] ) && is_string( $url_params['board_name'] ) ) {
				$request->set_param( 'board_name', $url_params['board_name'] );
			}
			return $response;
		}

		return new WP_Error(
			'pandatask_route_param_conflict',
			__( 'The request repeats a value from its address with a different value.', 'pandatask' ),
			array(
				'status' => 400,
				'param'  => $conflict,
			)
		);
	}

	/**
	 * The first guarded route segment that the query or body contradicts.
	 *
	 * @param WP_REST_Request $request Current request.
	 * @return string|null Parameter name, or null when nothing conflicts.
	 */
	public static function conflictingParameter( $request ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the class's camelCase API.
		// Parses a form-encoded PUT, PATCH or DELETE body, which WordPress
		// otherwise reads only when a handler first asks for a parameter.
		$request->get_params();
		$url_params = (array) $request->get_url_params();
		$sources    = array(
			(array) $request->get_query_params(),
			(array) $request->get_body_params(),
			(array) $request->get_json_params(),
		);

		foreach ( self::GUARDED as $name ) {
			if ( ! array_key_exists( $name, $url_params ) ) {
				continue;
			}
			$expected = self::comparable( $name, $url_params[ $name ] );
			foreach ( $sources as $source ) {
				if ( ! array_key_exists( $name, $source ) ) {
					continue;
				}
				$given = $source[ $name ];
				if ( ! is_scalar( $given ) || self::comparable( $name, $given ) !== $expected ) {
					return $name;
				}
			}
		}

		return null;
	}

	/**
	 * A parameter value as its route compares it (board names ignore case).
	 *
	 * @param string $name  Parameter name.
	 * @param mixed  $value Scalar value.
	 * @return string
	 */
	private static function comparable( $name, $value ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the class's camelCase API.
		$value = (string) $value;

		return 'board_name' === $name ? strtolower( $value ) : $value;
	}
}
