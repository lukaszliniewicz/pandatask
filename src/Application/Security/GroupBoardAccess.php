<?php
/**
 * BuddyPress group-membership facts shared by policies and SQL scopes.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Security;

/**
 * Derives group board readability from live BuddyPress membership.
 *
 * A deleted group board is recognised separately so participant shortcuts
 * can survive group deletion (D24).
 */
final class GroupBoardAccess {

	/**
	 * Numeric group id for a group board name, or zero for other boards.
	 *
	 * @param mixed $board_name Board name.
	 * @return int
	 */
	public static function group_id_from_board( $board_name ) {
		if ( ! is_scalar( $board_name ) ) {
			return 0;
		}

		return 1 === preg_match( '/^group_([0-9]+)$/iD', (string) $board_name, $matches ) ? (int) $matches[1] : 0;
	}

	/**
	 * Whether BuddyPress still has the group, or false when it cannot be tested.
	 *
	 * @param int $group_id Group id.
	 * @return bool
	 */
	public static function group_exists( $group_id ) {
		$group_id = (int) $group_id;
		if ( $group_id <= 0 || ! function_exists( 'groups_get_group' ) ) {
			return false;
		}

		$group = groups_get_group( $group_id );
		return ! empty( $group->id );
	}

	/**
	 * Whether a group board belongs to a group BuddyPress no longer has.
	 *
	 * Without BuddyPress group lookup we fail closed and report false, so an
	 * unavailable integration cannot be mistaken for a deleted group.
	 *
	 * @param mixed $board_name Board name.
	 * @return bool
	 */
	public static function group_is_deleted( $board_name ) {
		$group_id = self::group_id_from_board( $board_name );
		if ( $group_id <= 0 || ! function_exists( 'groups_get_group' ) ) {
			return false;
		}

		return ! self::group_exists( $group_id );
	}

	/**
	 * Whether the user's capabilities reach every group board.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	public static function user_can_read_all_group_boards( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 || ! function_exists( 'user_can' ) ) {
			return false;
		}

		// BuddyPress registers bp_moderate.
		return user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'bp_moderate' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- BuddyPress registers bp_moderate.
	}

	/**
	 * Live BuddyPress group ids for a user's confirmed unbanned memberships.
	 *
	 * @param int $user_id User id.
	 * @return array<int,int>
	 */
	public static function membership_group_ids( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return array();
		}

		if ( function_exists( 'groups_get_groups' ) ) {
			return self::group_ids_from_result(
				groups_get_groups(
					array(
						'user_id'     => $user_id,
						'show_hidden' => true,
						'per_page'    => -1,
					)
				)
			);
		}

		if ( function_exists( 'groups_get_user_groups' ) ) {
			return self::group_ids_from_result( groups_get_user_groups( $user_id, 0, 0 ) );
		}

		return array();
	}

	/**
	 * All existing BuddyPress group ids.
	 *
	 * @return array<int,int>
	 */
	public static function all_group_ids() {
		if ( ! function_exists( 'groups_get_groups' ) ) {
			return array();
		}

		return self::group_ids_from_result(
			groups_get_groups(
				array(
					'show_hidden' => true,
					'per_page'    => -1,
				)
			)
		);
	}

	/**
	 * Group board names readable by a user from live BuddyPress membership.
	 *
	 * @param int $user_id User id.
	 * @return array<int,string>
	 */
	public static function readable_group_board_names( $user_id ) {
		$group_ids = self::user_can_read_all_group_boards( $user_id )
			? self::all_group_ids()
			: self::membership_group_ids( $user_id );

		$boards = array();
		foreach ( $group_ids as $group_id ) {
			$boards[] = 'group_' . $group_id;
		}

		return array_values( array_unique( $boards ) );
	}

	/**
	 * Stable hash of the user's current membership set and group-wide capabilities.
	 *
	 * @param int $user_id User id.
	 * @return string
	 */
	public static function membership_set_hash( $user_id ) {
		$user_id    = (int) $user_id;
		$group_ids  = self::membership_group_ids( $user_id );
		$all_access = self::user_can_read_all_group_boards( $user_id );

		return md5( implode( ',', $group_ids ) . ':' . ( $all_access ? '1' : '0' ) );
	}

	/**
	 * SQL predicate matching a group board whose group no longer exists.
	 *
	 * Empty when BuddyPress group table details are unavailable, so callers
	 * do not query a table that may not exist.
	 *
	 * @param string $column Fully qualified board_name column.
	 * @return string
	 */
	public static function deleted_group_board_sql( $column ) {
		$table = self::groups_table_name();
		if ( '' === $table ) {
			return '';
		}

		$column = (string) preg_replace( '/[^A-Za-z0-9_.]/', '', (string) $column );
		if ( '' === $column ) {
			return '';
		}

		return "(SUBSTR(LOWER({$column}), 1, 6) = 'group_' AND NOT EXISTS (SELECT 1 FROM {$table} bp_group WHERE bp_group.id = CAST(SUBSTRING(LOWER({$column}), 7) AS UNSIGNED)))";
	}

	/**
	 * BuddyPress groups table name, when the groups component is available.
	 *
	 * @return string
	 */
	private static function groups_table_name() {
		if ( ! function_exists( 'buddypress' ) ) {
			return '';
		}

		$bp = buddypress();
		if ( empty( $bp->groups->table_name ) ) {
			return '';
		}

		return (string) $bp->groups->table_name;
	}

	/**
	 * Normalize a BuddyPress groups or group-ids result into sorted integers.
	 *
	 * @param mixed $result BuddyPress result.
	 * @return array<int,int>
	 */
	private static function group_ids_from_result( $result ) {
		$items = array();
		if ( is_array( $result ) && isset( $result['groups'] ) ) {
			$items = (array) $result['groups'];
		} elseif ( is_array( $result ) ) {
			$items = $result;
		}

		$ids = array();
		foreach ( $items as $item ) {
			if ( is_object( $item ) && isset( $item->id ) ) {
				$id = (int) $item->id;
			} elseif ( is_array( $item ) && isset( $item['id'] ) ) {
				$id = (int) $item['id'];
			} else {
				$id = (int) $item;
			}
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}

		$ids = array_values( $ids );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}
}
