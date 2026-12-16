<?php

namespace Pandatask\Infrastructure\Persistence;

use Pandatask\Application\Security\GroupBoardAccess;

require_once __DIR__ . '/../../Application/Security/GroupBoardAccess.php';

final class ReportRepository {

    public function findReportData( $board_name, $start_date, $end_date ) {
        global $wpdb;

        $prefix            = DatabaseContext::getDbPrefix();
        $tasks_table       = $prefix . 'tasks';
        $occurrences_table = $prefix . 'task_work_occurrences';
        $assignments_table = $prefix . 'assignments';
        $resolutions_table = $prefix . 'task_time_resolutions';
        $users_table       = $wpdb->users;
        $today             = current_time( 'Y-m-d' );
        $site_timezone     = wp_timezone();
        $utc_timezone      = new \DateTimeZone( 'UTC' );
        $range_start_utc   = ( new \DateTimeImmutable( $start_date . ' 00:00:00', $site_timezone ) )->setTimezone( $utc_timezone )->format( 'Y-m-d H:i:s' );
        $range_end_utc     = ( new \DateTimeImmutable( $end_date . ' 00:00:00', $site_timezone ) )->modify( '+1 day' )->setTimezone( $utc_timezone )->format( 'Y-m-d H:i:s' );

		$list_limit = 500;

		// Custom-table report aggregates; table identifiers come from the internal database prefix and every value is bound.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$tasks_added_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$tasks_table} t
				 WHERE t.board_name = %s AND t.created_at >= %s AND t.created_at < %s",
				$board_name,
				$range_start_utc,
				$range_end_utc
			)
		);

        $tasks_added = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT t.id, t.name, t.created_at
                 FROM {$tasks_table} t
                 WHERE t.board_name = %s AND t.created_at >= %s AND t.created_at < %s
				 ORDER BY t.created_at DESC, t.id DESC
				 LIMIT %d",
				$board_name,
				$range_start_utc,
				$range_end_utc,
				$list_limit
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		// Custom-table report aggregates; table identifiers come from the internal database prefix and every value is bound.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$tasks_completed_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$occurrences_table} occurrence
				 WHERE occurrence.board_name_snapshot = %s
				   AND occurrence.state = 'completed'
				   AND occurrence.completed_at IS NOT NULL
				   AND occurrence.completed_at >= %s
				   AND occurrence.completed_at < %s",
                $board_name,
                $range_start_utc,
                $range_end_utc
            )
        );

        $tasks_completed = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT occurrence.task_id AS id,
                        occurrence.id AS occurrence_id,
                        occurrence.task_name_snapshot AS name,
                        occurrence.completed_at
                 FROM {$occurrences_table} occurrence
                 WHERE occurrence.board_name_snapshot = %s
                   AND occurrence.state = 'completed'
                   AND occurrence.completed_at IS NOT NULL
                   AND occurrence.completed_at >= %s
                   AND occurrence.completed_at < %s
				 ORDER BY occurrence.completed_at DESC, occurrence.id DESC
				 LIMIT %d",
                $board_name,
                $range_start_utc,
				$range_end_utc,
				$list_limit
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		// Custom-table report aggregates; table identifiers come from the internal database prefix and every value is bound.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$missed_deadlines_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$tasks_table} t
				 WHERE t.board_name = %s AND t.deadline IS NOT NULL AND t.deadline < %s AND t.status != 'done' AND archived = 0 AND t.deadline BETWEEN %s AND %s",
				$board_name,
				$today,
				$start_date,
				$end_date
            )
        );

        $missed_deadlines = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT t.id, t.name, t.deadline, DATEDIFF(%s, t.deadline) as days_overdue
                 FROM {$tasks_table} t
                 WHERE t.board_name = %s AND t.deadline IS NOT NULL AND t.deadline < %s AND t.status != 'done' AND archived = 0 AND t.deadline BETWEEN %s AND %s
				 ORDER BY t.deadline ASC, t.id ASC
				 LIMIT %d",
                $today,
                $board_name,
                $today,
                $start_date,
				$end_date,
				$list_limit
            )
        );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

        $tasks_per_person = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT u.display_name, COUNT(t.id) as task_count
                 FROM {$assignments_table} a
                 JOIN {$users_table} u ON a.user_id = u.ID
                 JOIN {$tasks_table} t ON a.task_id = t.id
                 WHERE t.board_name = %s AND t.status != 'done' AND t.archived = 0 AND a.role = 'assignee'
                 GROUP BY u.ID, u.display_name
                 ORDER BY task_count DESC, u.display_name ASC",
                $board_name
            )
        );

        $this->hydrateAssignedUserNames(
            array_merge( (array) $tasks_added, (array) $tasks_completed, (array) $missed_deadlines )
        );

        return array(
            'tasks_added'      => $tasks_added,
            'tasks_completed'  => $tasks_completed,
            'missed_deadlines' => $missed_deadlines,
            'tasks_per_person' => $tasks_per_person,
			'totals'           => array(
				'tasks_added'      => $tasks_added_count,
				'tasks_completed'  => $tasks_completed_count,
				'missed_deadlines' => $missed_deadlines_count,
			),
        );
    }

	/**
	 * Personal task report for a user board.
	 *
	 * Group-board tasks, including completed occurrences and historical
	 * resolutions, are included only for group boards the user can still
	 * read (D24, P04-05).
	 *
	 * @param int               $user_id User ID.
	 * @param string            $start_date Start date (Y-m-d).
	 * @param string            $end_date End date (Y-m-d).
	 * @param array<int,string> $readable_group_boards Readable group board names.
	 * @return array<string,mixed>
	 */
	public function findUserReportData( $user_id, $start_date, $end_date, $readable_group_boards = array() ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing camelCase repository API.
		global $wpdb;

		$prefix            = DatabaseContext::getDbPrefix();
		$tasks_table       = $prefix . 'tasks';
		$occurrences_table = $prefix . 'task_work_occurrences';
		$assignments_table = $prefix . 'assignments';
		$resolutions_table = $prefix . 'task_time_resolutions';
		$users_table       = $wpdb->users;
		$today             = current_time( 'Y-m-d' );
		$site_timezone     = wp_timezone();
		$utc_timezone      = new \DateTimeZone( 'UTC' );
		$range_start_utc   = ( new \DateTimeImmutable( $start_date . ' 00:00:00', $site_timezone ) )->setTimezone( $utc_timezone )->format( 'Y-m-d H:i:s' );
		$range_end_utc     = ( new \DateTimeImmutable( $end_date . ' 00:00:00', $site_timezone ) )->modify( '+1 day' )->setTimezone( $utc_timezone )->format( 'Y-m-d H:i:s' );

		$readable_group_boards = array_values(
			array_unique(
				array_filter(
					array_map( 'sanitize_key', (array) $readable_group_boards ),
					static function ( $board_name ) {
						return 1 === preg_match( '/^group_[0-9]+$/', (string) $board_name );
					}
				)
			)
		);

		$group_board_placeholders = empty( $readable_group_boards ) ? '' : implode( ', ', array_fill( 0, count( $readable_group_boards ), '%s' ) );

		$task_board_parts = array( "SUBSTR(LOWER(t.board_name), 1, 6) <> 'group_'" );
		$occurrence_parts = array( "SUBSTR(LOWER(occurrence.board_name_snapshot), 1, 6) <> 'group_'" );
		if ( ! empty( $readable_group_boards ) ) {
			$task_board_parts[] = "t.board_name IN ({$group_board_placeholders})";
			$occurrence_parts[] = "occurrence.board_name_snapshot IN ({$group_board_placeholders})";
		}
		$task_deleted = GroupBoardAccess::deleted_group_board_sql( 't.board_name' );
		if ( '' !== $task_deleted ) {
			$task_board_parts[] = $task_deleted;
		}
		$occurrence_deleted = GroupBoardAccess::deleted_group_board_sql( 'occurrence.board_name_snapshot' );
		if ( '' !== $occurrence_deleted ) {
			$occurrence_parts[] = $occurrence_deleted;
		}
		$task_board_gate       = '(' . implode( ' OR ', $task_board_parts ) . ')';
		$occurrence_board_gate = '(' . implode( ' OR ', $occurrence_parts ) . ')';

		$scope = "({$task_board_gate} AND (t.creator_id = %d OR EXISTS (SELECT 1 FROM {$assignments_table} mine WHERE mine.task_id = t.id AND mine.user_id = %d)))";

		$scope_params = array_merge( $readable_group_boards, array( (int) $user_id, (int) $user_id ) );

		$completed_scope = "({$occurrence_board_gate} AND (
					occurrence.creator_id_snapshot = %d
					OR EXISTS (
						SELECT 1 FROM {$assignments_table} mine
						WHERE mine.task_id = occurrence.task_id AND mine.user_id = %d
					)
					OR EXISTS (
						SELECT 1 FROM {$resolutions_table} historical_resolution
						WHERE historical_resolution.occurrence_id = occurrence.id
						  AND historical_resolution.user_id = %d
					)
				 ))";

		$completed_params = array_merge( $readable_group_boards, array( (int) $user_id, (int) $user_id, (int) $user_id ) );

		$list_limit = 500;

		// Custom-table report aggregates; table identifiers come from the internal database prefix and every value is bound.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$tasks_added_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$tasks_table} t
				 WHERE {$scope} AND t.created_at >= %s AND t.created_at < %s",
				...array_merge( $scope_params, array( $range_start_utc, $range_end_utc ) )
			)
		);

        $tasks_added = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT t.id, t.name, t.created_at FROM {$tasks_table} t
                 WHERE {$scope} AND t.created_at >= %s AND t.created_at < %s
				 ORDER BY t.created_at DESC, t.id DESC
				 LIMIT %d",
				...array_merge( $scope_params, array( $range_start_utc, $range_end_utc, $list_limit ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		// Custom-table report aggregates; table identifiers come from the internal database prefix and every value is bound.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$tasks_completed_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$occurrences_table} occurrence
				 WHERE {$completed_scope}
				   AND occurrence.state = 'completed'
				   AND occurrence.completed_at IS NOT NULL
				   AND occurrence.completed_at >= %s
				   AND occurrence.completed_at < %s",
				...array_merge( $completed_params, array( $range_start_utc, $range_end_utc ) )
            )
        );
		$tasks_completed       = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT occurrence.task_id AS id,
                        occurrence.id AS occurrence_id,
                        occurrence.task_name_snapshot AS name,
                        occurrence.completed_at
                 FROM {$occurrences_table} occurrence
                 WHERE {$completed_scope}
                   AND occurrence.state = 'completed'
                   AND occurrence.completed_at IS NOT NULL
                   AND occurrence.completed_at >= %s
                   AND occurrence.completed_at < %s
				 ORDER BY occurrence.completed_at DESC, occurrence.id DESC
				 LIMIT %d",
				...array_merge( $completed_params, array( $range_start_utc, $range_end_utc, $list_limit ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		// Custom-table report aggregates; table identifiers come from the internal database prefix and every value is bound.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$missed_deadlines_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$tasks_table} t
				 WHERE {$scope} AND t.deadline IS NOT NULL AND t.deadline < %s AND t.status != 'done' AND t.archived = 0 AND t.deadline BETWEEN %s AND %s",
				...array_merge( $scope_params, array( $today, $start_date, $end_date ) )
            )
        );
		$missed_deadlines       = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT t.id, t.name, t.deadline, DATEDIFF(%s, t.deadline) as days_overdue FROM {$tasks_table} t
                 WHERE {$scope} AND t.deadline IS NOT NULL AND t.deadline < %s AND t.status != 'done' AND t.archived = 0 AND t.deadline BETWEEN %s AND %s
				 ORDER BY t.deadline ASC, t.id ASC
				 LIMIT %d",
				...array_merge( array( $today ), $scope_params, array( $today, $start_date, $end_date, $list_limit ) )
            )
        );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
        $open_count = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(DISTINCT t.id) FROM {$tasks_table} t
                 WHERE {$scope} AND t.status != 'done' AND t.archived = 0",
				...$scope_params
            )
        );
        $display_name = (string) $wpdb->get_var( $wpdb->prepare( "SELECT display_name FROM {$users_table} WHERE ID = %d", (int) $user_id ) );
        $tasks_per_person = array( (object) array( 'display_name' => $display_name, 'task_count' => $open_count ) );

        $this->hydrateAssignedUserNames( array_merge( (array) $tasks_added, (array) $tasks_completed, (array) $missed_deadlines ) );

        return array(
            'tasks_added'      => $tasks_added,
            'tasks_completed'  => $tasks_completed,
            'missed_deadlines' => $missed_deadlines,
            'tasks_per_person' => $tasks_per_person,
			'totals'           => array(
				'tasks_added'      => $tasks_added_count,
				'tasks_completed'  => $tasks_completed_count,
				'missed_deadlines' => $missed_deadlines_count,
			),
        );
    }

    private function hydrateAssignedUserNames( array $tasks ) {
        global $wpdb;

        $task_ids = array_values( array_unique( array_filter( array_map( 'absint', wp_list_pluck( $tasks, 'id' ) ) ) ) );

        if ( empty( $task_ids ) ) {
            return;
        }

        $assignments = DatabaseContext::getDbPrefix() . 'assignments';
        $users = $wpdb->users;
        $task_ids_sql = implode( ',', $task_ids );
        $rows = $wpdb->get_results(
            "SELECT assignment.task_id, user_record.display_name
             FROM {$assignments} assignment
             INNER JOIN {$users} user_record ON user_record.ID = assignment.user_id
             WHERE assignment.task_id IN ({$task_ids_sql})
               AND assignment.role = 'assignee'
             ORDER BY assignment.task_id ASC, user_record.display_name ASC, assignment.user_id ASC"
        );
        $names = array();

        foreach ( $rows as $row ) {
            $names[ (int) $row->task_id ][] = $row->display_name;
        }

        foreach ( $tasks as $task ) {
            $task->assigned_user_names = implode( ', ', array_values( array_unique( $names[ (int) $task->id ] ?? array() ) ) );
        }
    }
}
