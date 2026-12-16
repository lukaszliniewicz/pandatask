<?php

namespace Pandatask\Application\Board;

use Pandatask\Infrastructure\Persistence\BoardRepository;
use WP_Error;

final class BoardService {

    private $repository;

    public function __construct( $repository = null ) {
        $this->repository = $repository ?: new BoardRepository();
    }

	public function getUserWritableBoards( $user_id, $options = array() ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,Squiz.Commenting.FunctionComment.Missing -- Preserve the established camelCase service API.
		if ( ! $user_id ) {
			return array();
		}

		$scope = isset( $options['scope'] ) ? sanitize_key( $options['scope'] ) : 'mine';
		if ( 'all' === $scope && ! user_can( $user_id, 'manage_options' ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Only administrators can list all boards.', 'pandatask' ), array( 'status' => 403 ) );
		}

		$boards = $this->getCachedUserWritableBoards( $user_id );
		if ( 'all' === $scope ) {
			$boards = $this->mergeAllBoards( $boards );
		}

		$boards = $this->enrichWritableBoards( $boards );
		$boards = $this->sortWritableBoards( $boards, $user_id );

		$search = isset( $options['search'] ) ? trim( (string) $options['search'] ) : '';
		if ( '' !== $search ) {
			$boards = array_values(
				array_filter(
					$boards,
					static function ( $board ) use ( $search ) {
						return false !== stripos( $board->display_name, $search );
					}
				)
			);
		}

		$limit = isset( $options['limit'] ) ? (int) $options['limit'] : 0;
		if ( $limit > 0 ) {
			$boards = array_slice( $boards, 0, $limit );
		}

		return $boards;
	}

	/**
	 * Read the boards a member can write to, cached without display names
	 * so a group rename is reflected as soon as its name cache is cleared.
	 *
	 * @param int $user_id User ID.
	 * @return array
	 */
	private function getCachedUserWritableBoards( $user_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		$transient_key = 'pandat69_writable_boards_v2_' . $user_id;
		$cached        = get_transient( $transient_key );

		if ( false !== $cached ) {
			return $cached;
		}

		$boards = $this->repository->findWritableBoardsForUser( $user_id );
		set_transient( $transient_key, $boards, HOUR_IN_SECONDS );

		return $boards;
	}

	/**
	 * Merge every known board into a member list, keeping each board once.
	 *
	 * @param array $boards Boards the member can write to.
	 * @return array
	 */
	private function mergeAllBoards( $boards ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		$by_id = array();
		foreach ( (array) $boards as $board ) {
			if ( isset( $board->id ) ) {
				$by_id[ $board->id ] = $board;
			}
		}
		foreach ( (array) $this->getAllBoardNames() as $board ) {
			if ( ! isset( $board->id ) || isset( $by_id[ $board->id ] ) ) {
				continue;
			}
			$by_id[ $board->id ] = $board;
		}
		return array_values( $by_id );
	}

	/**
	 * Resolve the display name and kind for each board.
	 *
	 * @param array $boards Raw boards from the repository.
	 * @return array Enriched boards with display_name and kind set.
	 */
	private function enrichWritableBoards( $boards ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		$enriched = array();
		foreach ( (array) $boards as $board ) {
			if ( is_array( $board ) ) {
				$board = (object) $board;
			}
			if ( ! is_object( $board ) || ! isset( $board->id ) ) {
				continue;
			}
			$board_id                     = (string) $board->id;
			$enriched_board               = clone $board;
			$display_name                 = $this->getBoardDisplayName( $board_id );
			$enriched_board->display_name = $display_name;
			$enriched_board->name         = $display_name;
			$enriched_board->kind         = $this->boardKind( $board_id );
			$enriched[]                   = $enriched_board;
		}
		return $enriched;
	}

	/**
	 * Classify a board from its name.
	 *
	 * @param string $board_id Board name.
	 * @return string
	 */
	private function boardKind( $board_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		if ( preg_match( '/^user_\d+$/', $board_id ) ) {
			return 'personal';
		}
		if ( preg_match( '/^group_\d+$/', $board_id ) ) {
			return 'group';
		}
		return 'other';
	}

	/**
	 * Sort boards with the member personal board first, then groups by
	 * name, then other personal boards and other boards by name.
	 *
	 * @param array $boards Enriched boards.
	 * @param int   $user_id User ID.
	 * @return array
	 */
	private function sortWritableBoards( $boards, $user_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		$own_personal_id = 'user_' . (int) $user_id;
		usort(
			$boards,
			static function ( $left, $right ) use ( $own_personal_id ) {
				$left_rank  = self::writableBoardRank( $left, $own_personal_id );
				$right_rank = self::writableBoardRank( $right, $own_personal_id );
				if ( $left_rank !== $right_rank ) {
					return $left_rank < $right_rank ? -1 : 1;
				}
				$name_comparison = strcasecmp( $left->display_name, $right->display_name );
				if ( 0 !== $name_comparison ) {
					return $name_comparison;
				}
				return strcasecmp( $left->id, $right->id );
			}
		);
		return $boards;
	}

	/**
	 * Rank a board for destination ordering.
	 *
	 * @param object $board Enriched board.
	 * @param string $own_personal_id The member personal board name.
	 * @return int
	 */
	private static function writableBoardRank( $board, $own_personal_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		if ( $board->id === $own_personal_id ) {
			return 0;
		}
		if ( isset( $board->kind ) && 'group' === $board->kind ) {
			return 1;
		}
		if ( isset( $board->kind ) && 'personal' === $board->kind ) {
			return 2;
		}
		return 3;
	}

	public function getAllBoardNames() {
		$transient_key = 'pandat69_all_board_names_v3';
		$cached        = get_transient( $transient_key );

		if ( false !== $cached ) {
			return $cached;
		}

		// The repository names are viewer-neutral and unescaped, so the
		// site-wide cache never carries one member's "My tasks" to the
		// next reader. Callers that need the viewer's own wording apply
		// getBoardDisplayName() per request after reading the cache.
		$boards = $this->repository->findAllBoardNames();

		set_transient( $transient_key, $boards, HOUR_IN_SECONDS );

		return $boards;
	}

	public function getBoardDisplayName( $board_name, $group_id = 0 ) {
		if ( preg_match( '/^group_(\d+)$/', $board_name, $matches ) ) {
			$group_id = $group_id > 0 ? $group_id : intval( $matches[1] );

			return $this->getGroupBoardDisplayName( $group_id );
		}

		if ( preg_match( '/^user_(\d+)$/', $board_name, $matches ) ) {
			return $this->getUserBoardDisplayName( intval( $matches[1] ) );
		}

		return ucwords( str_replace( '_', ' ', $board_name ) );
	}

	public function clearGroupBoardNameCache( $group_id ) {
		if ( $group_id > 0 ) {
			delete_transient( 'pandat69_board_display_name_group_' . $group_id );
			delete_transient( 'pandat69_board_display_name_group_v2_' . $group_id );
		}
	}

	/**
	 * Resolve a group board display name, with a neutral fallback for a
	 * group that no longer exists.
	 *
	 * @param int $group_id Group ID.
	 * @return string
	 */
	private function getGroupBoardDisplayName( $group_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		if ( $group_id <= 0 ) {
			return __( 'Deleted group', 'pandatask' );
		}

		$transient_key = 'pandat69_board_display_name_group_v2_' . $group_id;
		$cached        = get_transient( $transient_key );

		if ( false !== $cached ) {
			return $cached;
		}

		$group_name = $this->repository->findGroupName( $group_id );

		if ( '' !== $group_name ) {
			// Cache the plain name; escaping happens once, at output.
			$display_name = $group_name;
			set_transient( $transient_key, $display_name, DAY_IN_SECONDS );

			return $display_name;
		}

		return __( 'Deleted group', 'pandatask' );
	}

	private function getUserBoardDisplayName( $user_id ) {
		if ( is_user_logged_in() && $user_id === get_current_user_id() ) {
			return __( 'My tasks', 'pandatask' );
		}

		$display_name = $this->repository->findUserDisplayName( $user_id );

		if ( '' !== $display_name ) {
			// translators: %s is the user's display name. e.g. "John Doe's Tasks"
			return sprintf( __( '%s\'s tasks', 'pandatask' ), $display_name );
		}

		return __( 'Former member', 'pandatask' );
	}
}
