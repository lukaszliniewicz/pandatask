<?php

namespace Pandatask\Infrastructure\Persistence;

final class CategoryRepository {

    public function findForBoard( $board_name ) {
        global $wpdb;

        $categories_table = DatabaseContext::getDbPrefix() . 'categories';

        return $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, name, board_name FROM {$categories_table} WHERE board_name = %s ORDER BY name ASC",
                $board_name
            )
        );
    }

    public function findByIdOnBoard( $category_id, $board_name ) {
        global $wpdb;

        $categories_table = DatabaseContext::getDbPrefix() . 'categories';

        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT id, name, board_name FROM {$categories_table} WHERE id = %d AND board_name = %s",
                (int) $category_id,
                sanitize_key( $board_name )
            )
        );
    }

    /** @phpstan-impure */
    public function existsWithNameOnBoard( $board_name, $category_name, $exclude_category_id = 0 ) {
        global $wpdb;

        $categories_table = DatabaseContext::getDbPrefix() . 'categories';
        $sql               = "SELECT COUNT(*) FROM {$categories_table} WHERE board_name = %s AND LOWER(name) = LOWER(%s)";
        $params            = array( sanitize_key( $board_name ), $this->normalizeName( $category_name ) );

        if ( $exclude_category_id > 0 ) {
            $sql    .= ' AND id <> %d';
            $params[] = (int) $exclude_category_id;
        }

        return (int) $wpdb->get_var( $wpdb->prepare( $sql, ...$params ) ) > 0;
    }

    public function create( $board_name, $category_name ) {
        global $wpdb;

        $categories_table = DatabaseContext::getDbPrefix() . 'categories';
        $name             = $this->normalizeName( $category_name );

        if ( '' === $name || $this->nameLength( $name ) > 80 ) {
            return false;
        }

        $data = array(
            'board_name' => sanitize_key( $board_name ),
            'name'       => $name,
        );

        if ( $this->existsWithNameOnBoard( $data['board_name'], $data['name'] ) ) {
            return false;
        }

        $result = $wpdb->insert( $categories_table, $data, array( '%s', '%s' ) );

        if ( $result ) {
            return $wpdb->insert_id;
        }

        return false;
    }

    public function updateName( $category_id, $board_name, $category_name ) {
        global $wpdb;

        $name = $this->normalizeName( $category_name );

        if ( '' === $name || $this->nameLength( $name ) > 80 ) {
            return false;
        }

        $category = $this->findByIdOnBoard( $category_id, $board_name );

        if ( ! $category || $this->existsWithNameOnBoard( $board_name, $name, $category_id ) ) {
            return false;
        }

        $result = $wpdb->update(
            DatabaseContext::getDbPrefix() . 'categories',
            array( 'name' => $name ),
            array(
                'id'         => (int) $category_id,
                'board_name' => sanitize_key( $board_name ),
            ),
            array( '%s' ),
            array( '%d', '%s' )
        );

        return false !== $result;
    }

    public function seedSuggested( $board_name, array $names ) {
        $created = 0;

        foreach ( $names as $name ) {
            if ( $this->existsWithNameOnBoard( $board_name, $name ) ) {
                continue;
            }

            if ( $this->create( $board_name, $name ) ) {
                $created++;
                continue;
            }

            // A concurrent seed may have won the insert after our first
            // existence check. Treat that race as already satisfied; any
            // other failed insert must be surfaced to the caller.
            if ( ! $this->existsWithNameOnBoard( $board_name, $name ) ) {
                return array(
                    'created_count' => $created,
                    'failed_name'   => $name,
                );
            }
        }

        return array(
            'created_count' => $created,
            'failed_name'   => null,
        );
    }

    public function findTaskIdsForCategory( $category_id, $board_name ) {
        global $wpdb;

        $tasks_table = DatabaseContext::getDbPrefix() . 'tasks';

        return array_map(
            'intval',
            $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT id FROM {$tasks_table} WHERE category_id = %d AND board_name = %s",
                    (int) $category_id,
                    sanitize_key( $board_name )
                )
            )
        );
    }

	/**
	 * Delete a category and clear current task/note assignments atomically.
	 *
	 * @param int    $category_id Category identifier.
	 * @param string $board_name  Owning board.
	 * @return bool
	 */
	public function delete( $category_id, $board_name ) {
		global $wpdb;

		$prefix           = DatabaseContext::getDbPrefix();
		$categories_table = $prefix . 'categories';
		$tasks_table      = $prefix . 'tasks';

		// Notes assigning categories use this same lock before their transaction.
		if ( ! DatabaseContext::acquireProjectHierarchyLock() ) {
			return false;
		}
		$transaction_open = false;
		try {
			if ( ! DatabaseContext::beginTransaction() ) {
				return false;
			}
			$transaction_open   = true;
			$task_update_result = $wpdb->update(
				$tasks_table,
				array( 'category_id' => null ),
				array(
					'category_id' => $category_id,
					'board_name'  => $board_name,
				),
				array( '%s' ),
				array( '%d', '%s' )
			);
			if ( false === $task_update_result || ! ( new NoteRepository() )->clear_category( (int) $category_id, (string) $board_name, get_current_user_id() ) ) {
				return false;
			}
			$result = $wpdb->delete(
				$categories_table,
				array(
					'id'         => $category_id,
					'board_name' => $board_name,
				),
				array( '%d', '%s' )
			);
			if ( false === $result || ! DatabaseContext::commit() ) {
				return false;
			}
			$transaction_open = false;
			return true;
		} finally {
			if ( $transaction_open ) {
				DatabaseContext::rollback();
			}
			DatabaseContext::releaseProjectHierarchyLock();
		}
	}

    public function existsOnBoard( $category_id, $board_name ) {
        global $wpdb;

        $categories_table = DatabaseContext::getDbPrefix() . 'categories';
        $count            = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$categories_table} WHERE id = %d AND board_name = %s",
                $category_id,
                $board_name
            )
        );

        return $count > 0;
    }

    private function normalizeName( $category_name ) {
        return trim( sanitize_text_field( (string) $category_name ) );
    }

    private function nameLength( $name ) {
        return function_exists( 'mb_strlen' ) ? mb_strlen( $name ) : strlen( $name );
    }
}
