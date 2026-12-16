<?php

namespace Pandatask\Infrastructure\Persistence;

final class TaskHistoryRepository {

    public function addEntry( $task_id, $user_id, $field_changed, $old_value = '', $new_value = '', $change_comment = '' ) {
        global $wpdb;

        $history_table = DatabaseContext::getDbPrefix() . 'task_history';

        return $wpdb->insert(
            $history_table,
            array(
                'task_id'         => $task_id,
                'user_id'         => $user_id,
                'field_changed'   => $field_changed,
                'old_value'       => $old_value,
                'new_value'       => $new_value,
                'change_comment'  => $change_comment,
                'changed_at'      => gmdate( 'Y-m-d H:i:s' ),
            ),
            array( '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
        );
    }

	/**
	 * Newest entries first, optionally only those older than $before_id.
	 *
	 * The caller asks for one more row than it needs so it can tell whether
	 * an older page exists without a second count query (I-20).
	 *
	 * @param int      $task_id   Task identifier.
	 * @param int      $limit     Maximum entries to return, plus one probe row.
	 * @param int|null $before_id Return only entries older than this entry id.
	 */
	public function getTaskHistory( $task_id, $limit = 50, $before_id = null ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
        global $wpdb;

        $history_table = DatabaseContext::getDbPrefix() . 'task_history';
        $users_table   = $wpdb->users;
		$limit         = max( 1, min( 101, (int) $limit ) );

		$where = 'WHERE h.task_id = %d';
		$args  = array( (int) $task_id );
		if ( null !== $before_id && (int) $before_id > 0 ) {
			$where .= ' AND h.id < %d';
			$args[] = (int) $before_id;
		}
		$args[] = $limit;

		// Order by the cursor key alone: paging continues by h.id, so
		// ordering by changed_at first can skip a row whose timestamp
		// order disagrees with its id order across a page boundary.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where holds only fixed %d placeholders; every value is bound by prepare().
		$sql = "SELECT h.*, COALESCE(u.display_name, 'System or deleted user') as user_name
                 FROM {$history_table} h
                 LEFT JOIN {$users_table} u ON h.user_id = u.ID
                 {$where}
                 ORDER BY h.id DESC
                 LIMIT %d";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Paged history read; every value is bound by prepare() and the query is not cacheable across pages.
		return $wpdb->get_results( $wpdb->prepare( $sql, $args ) );
    }
}
