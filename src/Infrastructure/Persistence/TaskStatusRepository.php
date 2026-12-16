<?php

namespace Pandatask\Infrastructure\Persistence;

/**
 * Persistence adapter for board-scoped task status overrides and custom rows.
 *
 * The built-in statuses are supplied by TaskStatusService when no row exists;
 * this repository therefore stores only explicit board changes and custom keys.
 */
final class TaskStatusRepository {

    public function findForBoard( $board_name ) {
        global $wpdb;

        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return array();
        }

        $table = DatabaseContext::getDbPrefix() . 'task_statuses';
        $rows  = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT board_name, status_key, label, color, is_active, sort_order, version
                 FROM {$table}
                 WHERE board_name = %s
                 ORDER BY sort_order ASC, id ASC",
                sanitize_key( $board_name )
            )
        );

        return is_array( $rows ) ? $rows : array();
    }

    public function find( $board_name, $status_key ) {
        global $wpdb;

        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return null;
        }

        $table = DatabaseContext::getDbPrefix() . 'task_statuses';

        return $wpdb->get_row(
            $wpdb->prepare(
                "SELECT board_name, status_key, label, color, is_active, sort_order, version
                 FROM {$table}
                 WHERE board_name = %s AND status_key = %s
                 LIMIT 1",
                sanitize_key( $board_name ),
                sanitize_key( $status_key )
            )
        );
    }

    public function insert( $board_name, $status_key, $label, $color, $is_active = 1, $version = 1, $sort_order = 0 ) {
        global $wpdb;

        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return false;
        }

        $table = DatabaseContext::getDbPrefix() . 'task_statuses';

        return false !== $wpdb->insert(
            $table,
            array(
                'board_name' => sanitize_key( $board_name ),
                'status_key' => sanitize_key( $status_key ),
                'label'      => (string) $label,
                'color'      => (string) $color,
                'is_active'  => $is_active ? 1 : 0,
				'sort_order' => max( 0, (int) $sort_order ),
                'version'    => max( 1, (int) $version ),
            ),
			array( '%s', '%s', '%s', '%s', '%d', '%d', '%d' )
        );
    }

    /**
     * Update a row only when its version is still the expected version.
     *
     * @return int|false Number of changed rows, zero for a compare-and-set miss.
     */
    public function update( $board_name, $status_key, array $data, $expected_version ) {
        global $wpdb;

        if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
            return false;
        }

        $table = DatabaseContext::getDbPrefix() . 'task_statuses';
        $update = array();
        $format = array();

        foreach ( array( 'label', 'color' ) as $field ) {
            if ( array_key_exists( $field, $data ) ) {
                $update[ $field ] = (string) $data[ $field ];
                $format[] = '%s';
            }
        }
        if ( array_key_exists( 'is_active', $data ) ) {
            $update['is_active'] = $data['is_active'] ? 1 : 0;
            $format[] = '%d';
		}
		if ( array_key_exists( 'sort_order', $data ) ) {
			$update['sort_order'] = max( 0, (int) $data['sort_order'] );
			$format[]             = '%d';
		}

        $update['version'] = (int) $expected_version + 1;
        $format[] = '%d';

        return $wpdb->update(
            $table,
            $update,
            array(
                'board_name' => sanitize_key( $board_name ),
                'status_key' => sanitize_key( $status_key ),
                'version'    => (int) $expected_version,
            ),
            $format,
            array( '%s', '%s', '%d' )
        );
    }

	/**
	 * Delete one status row from a board.
	 *
	 * @param string $board_name Board name.
	 * @param string $status_key Status key.
	 * @return bool True when the delete statement ran.
	 */
	public function delete( $board_name, $status_key ) {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return false;
		}

		$table = DatabaseContext::getDbPrefix() . 'task_statuses';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed plugin table; the board and status key are sanitized parameters.
		return false !== $wpdb->delete(
			$table,
			array(
				'board_name' => sanitize_key( $board_name ),
				'status_key' => sanitize_key( $status_key ),
			),
			array( '%s', '%s' )
		);
	}

	/**
	 * Begin a transaction for a multi-row status reorder.
	 *
	 * @return bool True when the transaction started.
	 */
	public function begin_transaction() {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed transaction statement with no table or value interpolation.
		return false !== $wpdb->query( 'START TRANSACTION' );
	}

	/**
	 * Commit a transaction begun by begin_transaction().
	 *
	 * @return bool True when the commit ran.
	 */
	public function commit_transaction() {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed transaction statement with no table or value interpolation.
		return false !== $wpdb->query( 'COMMIT' );
	}

	/**
	 * Roll back a transaction begun by begin_transaction().
	 *
	 * @return bool True when the rollback ran.
	 */
	public function rollback_transaction() {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed transaction statement with no table or value interpolation.
		return false !== $wpdb->query( 'ROLLBACK' );
	}

	/**
	 * Task counts per status key on one board, including archived tasks.
	 *
	 * @param string $board_name Board name.
	 * @return array<string,int>
	 */
	public function taskCountsForBoard( $board_name ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing camelCase repository API.
		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return array();
		}

		$tasks = DatabaseContext::getDbPrefix() . 'tasks';
		$sql   = "SELECT status AS status_key, COUNT(*) AS task_count FROM {$tasks} WHERE board_name = %s GROUP BY status"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed plugin table name; the board name is prepared below.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Counts must reflect current tasks; the board name is prepared.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, sanitize_key( $board_name ) ) );

		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$key = sanitize_key( $row->status_key ?? '' );
			if ( '' !== $key ) {
				$counts[ $key ] = (int) ( $row->task_count ?? 0 );
			}
		}

		return $counts;
	}
}
