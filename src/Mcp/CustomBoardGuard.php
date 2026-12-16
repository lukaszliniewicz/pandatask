<?php
/**
 * Custom-board guard for the MCP create tools.
 *
 * @package Pandatask
 */

namespace Pandatask\Mcp;

/**
 * Refuses to bring a custom-named board into existence by accident (E-16, R-04, D6(c)).
 *
 * A board named neither group_<id> nor user_<id> exists from its first task. A create
 * on such a board needs allow_custom_board: true only while the board has no tasks;
 * creates on a custom board that already has tasks, archived ones included, pass.
 */
final class CustomBoardGuard {
	/**
	 * Check one tool input and return it without the allow_custom_board flag.
	 *
	 * @param RestClient          $client Authenticated REST client of the calling actor.
	 * @param array<string,mixed> $input  Normalized tool input.
	 * @return array<string,mixed> Input to continue with.
	 * @throws ApiException When the board would be created without the flag.
	 */
	public static function check( RestClient $client, array $input ): array {
		$board_name = (string) ( $input['board_name'] ?? '' );
		$allowed    = $input['allow_custom_board'] ?? false;
		unset( $input['allow_custom_board'] );

		if ( '' === $board_name || preg_match( '/^(group|user)_\d+$/', $board_name ) ) {
			return $input;
		}
		if ( true === $allowed || 1 === $allowed ) {
			return $input;
		}
		if ( self::board_has_tasks( $client, $board_name ) ) {
			return $input;
		}

		throw new ApiException(
			/* phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Plain-text API exception message, not HTML output. */
			__( 'This board has no tasks yet and its name is neither a group board nor a personal board. Pass allow_custom_board: true to create it.', 'pandatask' ),
			422,
			'pandatask_custom_board_not_allowed'
		);
	}

	/**
	 * Whether the board holds at least one task, open or archived.
	 *
	 * @param RestClient $client     Authenticated REST client.
	 * @param string     $board_name Board name.
	 * @return bool
	 */
	private static function board_has_tasks( RestClient $client, string $board_name ): bool {
		foreach ( array( 0, 1 ) as $archived ) {
			$response = $client->request(
				array(
					'path'  => '/boards/' . rawurlencode( $board_name ) . '/tasks',
					'query' => array(
						'status_filter'     => 'all',
						'archived'          => $archived,
						'include_templates' => 'true',
						'fields'            => 'id',
						'limit'             => 1,
					),
				)
			);
			if ( is_array( $response ) && ! empty( $response['tasks'] ) && is_array( $response['tasks'] ) ) {
				return true;
			}
		}
		return false;
	}
}
