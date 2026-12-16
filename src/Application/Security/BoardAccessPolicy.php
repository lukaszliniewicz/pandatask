<?php

namespace Pandatask\Application\Security;

use WP_Error;

final class BoardAccessPolicy {

    public function canReadBoard( $board_name, $user_id = null ) {
        $user_id = null === $user_id ? get_current_user_id() : (int) $user_id;

        if ( ! $user_id ) {
			return new WP_Error( 'rest_forbidden', __( 'Not logged in.', 'pandatask' ), array( 'status' => 401 ) );
        }

        if ( user_can( $user_id, 'manage_options' ) ) {
            return true;
        }

		$board_name = self::canonicalBoardName( $board_name );
		if ( null === $board_name ) {
			return self::invalidBoardName();
		}

        if ( preg_match( '/^group_(\d+)$/', $board_name, $matches ) ) {
            $group_id = intval( $matches[1] );

            if ( function_exists( 'groups_is_user_member' ) ) {
                if ( groups_is_user_member( $user_id, $group_id ) || user_can( $user_id, 'bp_moderate' ) ) {
                    return true;
                }
            }

			return new WP_Error( 'rest_forbidden', __( 'Not a group member.', 'pandatask' ), array( 'status' => 403 ) );
        }

        if ( preg_match( '/^user_(\d+)$/', $board_name, $matches ) ) {
            $owner_id = intval( $matches[1] );

            if ( $user_id === $owner_id ) {
                return true;
            }

			return new WP_Error( 'rest_forbidden', __( 'Private board.', 'pandatask' ), array( 'status' => 403 ) );
        }

        if ( user_can( $user_id, 'edit_posts' ) ) {
            return true;
        }

		return new WP_Error( 'rest_forbidden', __( 'Access denied.', 'pandatask' ), array( 'status' => 403 ) );
    }

    public function canWriteBoard( $board_name, $user_id = null ) {
        return $this->canReadBoard( $board_name, $user_id );
    }

    public function canManageBoard( $board_name, $user_id = null ) {
        $user_id = null === $user_id ? get_current_user_id() : (int) $user_id;

        if ( ! $user_id ) {
			return new WP_Error( 'rest_forbidden', __( 'Not logged in.', 'pandatask' ), array( 'status' => 401 ) );
        }

        if ( user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'bp_moderate' ) ) {
            return true;
        }

		$board_name = self::canonicalBoardName( $board_name );
		if ( null === $board_name ) {
			return self::invalidBoardName();
		}

        if ( preg_match( '/^group_(\d+)$/', $board_name, $matches ) ) {
            $group_id = (int) $matches[1];

            if (
                function_exists( 'groups_is_user_admin' )
                && ( groups_is_user_admin( $user_id, $group_id ) || groups_is_user_mod( $user_id, $group_id ) )
            ) {
                return true;
            }

			return new WP_Error( 'rest_forbidden', __( 'Group manager access required.', 'pandatask' ), array( 'status' => 403 ) );
        }

        if ( preg_match( '/^user_(\d+)$/', $board_name, $matches ) ) {
            return $user_id === (int) $matches[1]
                ? true
				: new WP_Error( 'rest_forbidden', __( 'Private board.', 'pandatask' ), array( 'status' => 403 ) );
        }

        return user_can( $user_id, 'edit_others_posts' )
            ? true
			: new WP_Error( 'rest_forbidden', __( 'Board manager access required.', 'pandatask' ), array( 'status' => 403 ) );
    }

    public function isUserAllowedOnBoard( $board_name, $candidate_user_id ) {
        $candidate_user_id = (int) $candidate_user_id;

        if ( $candidate_user_id <= 0 || ! get_userdata( $candidate_user_id ) ) {
            return false;
        }

		$board_name = self::canonicalBoardName( $board_name );
		if ( null === $board_name ) {
			return false;
		}

        if ( ! preg_match( '/^group_(\d+)$/', $board_name, $matches ) ) {
            return true;
        }

        $group_id = (int) $matches[1];

        return user_can( $candidate_user_id, 'manage_options' )
            || user_can( $candidate_user_id, 'bp_moderate' )
            || ( function_exists( 'groups_is_user_member' ) && groups_is_user_member( $candidate_user_id, $group_id ) );
    }

	/**
	 * The board name as the database compares it, or null when it is not a board name.
	 *
	 * Board columns use the site's case-insensitive collation, so `GROUP_12`
	 * and `group_12` are one board in SQL. Matching the group and personal
	 * patterns case-sensitively let `GROUP_12` fall through to the custom-board
	 * rule (`edit_posts`) while the query acted on group 12 (S2, 16 Dec 2026).
	 * Names are lower-cased before matching, and anything outside
	 * `[A-Za-z0-9_-]` (spaces, accents, other characters a collation may fold
	 * onto a real board) is refused.
	 *
	 * @param mixed $board_name Board name from a route, body or stored row.
	 * @return string|null Lower-case board name, or null.
	 */
	private static function canonicalBoardName( $board_name ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the class's camelCase API.
		if ( ! is_scalar( $board_name ) ) {
			return null;
		}
		$board_name = (string) $board_name;
		if ( '' === $board_name || ! preg_match( '/^[A-Za-z0-9_-]+$/D', $board_name ) ) {
			return null;
		}

		return strtolower( $board_name );
	}

	/**
	 * The refusal for a value that is not a board name.
	 *
	 * @return WP_Error
	 */
	private static function invalidBoardName() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Matches the class's camelCase API.
		return new WP_Error( 'rest_forbidden', __( 'Access denied.', 'pandatask' ), array( 'status' => 403 ) );
	}
}
