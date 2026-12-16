<?php

namespace Pandatask\Infrastructure\Persistence;

final class BoardRepository {

    public function findWritableBoardsForUser( $user_id ) {
        $boards   = array();
        $boards[] = (object) array(
            'id'   => 'user_' . $user_id,
            'name' => __( 'My tasks', 'pandatask' ),
        );

        if ( function_exists( 'groups_get_groups' ) ) {
            $bp_groups = groups_get_groups(
                array(
                    'user_id'     => $user_id,
                    'per_page'    => 999,
                    'show_hidden' => true,
                )
            );

            if ( ! empty( $bp_groups['groups'] ) ) {
                foreach ( $bp_groups['groups'] as $group ) {
                    $tasks_enabled = function_exists( 'groups_get_groupmeta' ) ? groups_get_groupmeta( $group->id, 'pandat69_tasks_enabled', true ) : '';

                    if ( '0' === (string) $tasks_enabled ) {
                        continue;
                    }

                    $board_id = 'group_' . $group->id;
                    $boards[] = (object) array(
                        'id'   => $board_id,
						'name' => $group->name,
                    );
                }
            }
        }

        return $boards;
    }

	public function findAllBoardNames() {
		global $wpdb;

		$tasks_table = DatabaseContext::getDbPrefix() . 'tasks';
		$boards      = array();

		$bp_group_names = array();
		if ( function_exists( 'groups_get_groups' ) ) {
			$bp_groups = groups_get_groups( array( 'per_page' => 999 ) );

			if ( ! empty( $bp_groups['groups'] ) ) {
				foreach ( $bp_groups['groups'] as $group ) {
					if ( isset( $group->id ) && isset( $group->name ) && '' !== (string) $group->name ) {
						$bp_group_names[ (int) $group->id ] = (string) $group->name;
					}
				}
			}
		}

		$task_boards = $wpdb->get_results(
			"SELECT DISTINCT board_name as id, board_name as name
             FROM {$tasks_table}"
		);

		foreach ( (array) $task_boards as $board ) {
			$board->name          = $this->resolve_board_name( (string) $board->id, $bp_group_names );
			$board->display_name  = $board->name;
			$boards[ $board->id ] = $board;
		}

		foreach ( $bp_group_names as $group_id => $group_name ) {
			$board_id = 'group_' . $group_id;
			if ( ! isset( $boards[ $board_id ] ) ) {
				$boards[ $board_id ] = (object) array(
					'id'           => $board_id,
					'name'         => $group_name,
					'display_name' => $group_name,
				);
			}
		}

		uasort(
			$boards,
			static function ( $left, $right ) {
				return strcasecmp( $left->name, $right->name );
			}
		);

		return array_values( $boards );
	}

	/**
	 * Resolve the member-facing name for one board.
	 *
	 * The board slug stays the identifier in data and API fields; only
	 * this display name is resolved. A group board shows the BuddyPress
	 * group name and a personal board shows its owner's name, with a
	 * neutral fallback instead of an id when the group or user no
	 * longer exists.
	 *
	 * @param string            $board_id Board slug such as group_12 or user_8.
	 * @param array<int,string> $bp_group_names BuddyPress group names by group id.
	 * @return string
	 */
	private function resolve_board_name( $board_id, $bp_group_names = array() ) {
		if ( preg_match( '/^group_(\d+)$/', $board_id, $matches ) ) {
			$group_id = (int) $matches[1];

			if ( isset( $bp_group_names[ $group_id ] ) && '' !== $bp_group_names[ $group_id ] ) {
				return $bp_group_names[ $group_id ];
			}

			$group_name = $this->findGroupName( $group_id );

			return '' !== $group_name ? $group_name : __( 'Deleted group', 'pandatask' );
		}

		if ( preg_match( '/^user_(\d+)$/', $board_id, $matches ) ) {
			$display_name = $this->findUserDisplayName( (int) $matches[1] );

			if ( '' !== $display_name ) {
				/* translators: %s is the user's display name, for example "John Doe's tasks". */
				return sprintf( __( '%s\'s tasks', 'pandatask' ), $display_name );
			}

			return __( 'Former member', 'pandatask' );
		}

		return ucwords( str_replace( '_', ' ', $board_id ) );
	}

    public function findGroupName( $group_id ) {
        if ( $group_id <= 0 || ! function_exists( 'groups_get_group' ) ) {
            return '';
        }

        $group = groups_get_group( $group_id );

        if ( empty( $group->name ) ) {
            return '';
        }

        return $group->name;
    }

    public function findUserDisplayName( $user_id ) {
        $user = get_userdata( $user_id );

        return $user ? $user->display_name : '';
    }
}
