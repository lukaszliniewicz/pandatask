<?php
/**
 * Checked SQL for task, comment, work, private-note, history and board-event
 * privacy operations (O-07).
 *
 * Export rule: a person's record is every task they created or are assigned
 * to, their comments, their work entries, their private working notes, their
 * history entries and board events they acted in.
 *
 * Erasure rule: what is only theirs is removed (private working notes and
 * their audit rows, their assignment rows, their comment text with the row
 * kept empty, and their own work entries that no allocation or time
 * resolution depends on). What other people's records need is kept and
 * anonymised to user 0 (shown as "Former member"): created-by on shared
 * tasks, history and board-event attribution, retained work entries, and
 * work-occurrence creator snapshots.
 *
 * Account-deletion rule (D17 and D19, see retire_batch()): the lighter
 * path. What only they had or what gave them access is removed (private
 * working notes and their audit rows, assignments and project
 * assignments, inbox delegations either way, their work-suggestion
 * decisions and work-log group shares). Comment text, work entries with
 * their notes, time resolutions and shared-task attribution stay,
 * attributed to user 0 or NULL instead. The member's personal-board
 * tasks are deleted first through the ordinary task-deletion path by
 * PersonalBoardRetirementService, so rows tied to those tasks go with
 * them while their work records survive. Full erasure above stays the
 * administrator's erasure-request path and is unchanged.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Persistence;

use RuntimeException;

/** Fixed table names, checked reads and writes, caller-owned batches. */
final class TaskPrivacyRepository {

	/**
	 * Count exportable rows of one kind for a user.
	 *
	 * @param string $kind Record kind.
	 * @param int    $user_id User.
	 * @return int Row count.
	 * @throws RuntimeException On an unknown kind or failed read.
	 */
	public function export_count( string $kind, int $user_id ): int {
		$sql  = $this->export_sql( $kind, true );
		$rows = $this->rows( $sql, $this->export_args( $kind, $user_id ) );
		if ( ! isset( $rows[0]['total'] ) || ! is_numeric( $rows[0]['total'] ) ) {
			throw new RuntimeException( 'Task privacy query failed.' );
		}
		return (int) $rows[0]['total'];
	}

	/**
	 * Read one export page of one kind for a user.
	 *
	 * @param string $kind Record kind.
	 * @param int    $user_id User.
	 * @param int    $offset Zero-based offset.
	 * @param int    $limit Batch size.
	 * @return array Rows.
	 * @throws RuntimeException On an unknown kind or failed read.
	 */
	public function export_page( string $kind, int $user_id, int $offset, int $limit ): array {
		$args   = $this->export_args( $kind, $user_id );
		$args[] = max( 0, $limit );
		$args[] = max( 0, $offset );
		return $this->rows( $this->export_sql( $kind, false ), $args );
	}

	/**
	 * List one bounded page of root tasks on a personal board for account
	 * deletion, oldest first. A root is a task with no parent on the same
	 * board. The caller re-reads from the start after each batch because
	 * processed trees leave the board (deleted) or move to their
	 * creators' boards; excluded roots stay out of the page for the rest
	 * of the caller's run.
	 *
	 * @param string $board_name Personal board such as `user_7`.
	 * @param int    $limit Batch size.
	 * @param array  $exclude_ids Root task IDs to skip this run.
	 * @return array Rows with id, creator_id, name and parent_task_id.
	 * @throws RuntimeException On a failed read.
	 */
	public function personal_root_page( string $board_name, int $limit, array $exclude_ids = array() ): array {
		$tasks = $this->table( 'tasks' );
		$sql   = "SELECT t.id, t.creator_id, t.name, t.parent_task_id FROM $tasks t WHERE t.board_name = %s AND (t.parent_task_id IS NULL OR t.parent_task_id NOT IN (SELECT id FROM $tasks WHERE board_name = %s))";
		$args  = array( $board_name, $board_name );
		$ids   = array_values( array_filter( array_map( 'intval', $exclude_ids ) ) );
		if ( ! empty( $ids ) ) {
			$sql .= ' AND t.id NOT IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$args = array_merge( $args, $ids );
		}
		$sql   .= ' ORDER BY t.id LIMIT %d';
		$args[] = max( 0, $limit );
		return $this->rows( $sql, $args );
	}

	/**
	 * Count root tasks remaining on a personal board, excluding skipped roots.
	 *
	 * @param string $board_name Personal board such as `user_7`.
	 * @param array  $exclude_ids Root task IDs to skip this run.
	 * @return int Remaining root count.
	 * @throws RuntimeException On a failed read.
	 */
	public function personal_root_count( string $board_name, array $exclude_ids = array() ): int {
		$tasks = $this->table( 'tasks' );
		$sql   = "SELECT COUNT(*) AS total FROM $tasks t WHERE t.board_name = %s AND (t.parent_task_id IS NULL OR t.parent_task_id NOT IN (SELECT id FROM $tasks WHERE board_name = %s))";
		$args  = array( $board_name, $board_name );
		$ids   = array_values( array_filter( array_map( 'intval', $exclude_ids ) ) );
		if ( ! empty( $ids ) ) {
			$sql .= ' AND t.id NOT IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$args = array_merge( $args, $ids );
		}
		$rows = $this->rows( $sql, $args );
		if ( ! isset( $rows[0]['total'] ) || ! is_numeric( $rows[0]['total'] ) ) {
			throw new RuntimeException( 'Task privacy query failed.' );
		}
		return (int) $rows[0]['total'];
	}

	/**
	 * List direct children of one task on a personal board, oldest first.
	 *
	 * @param string $board_name Personal board such as `user_7`.
	 * @param int    $parent_id Parent task ID.
	 * @return array Rows with id, creator_id, name and parent_task_id.
	 * @throws RuntimeException On a failed read.
	 */
	public function personal_child_tasks( string $board_name, int $parent_id ): array {
		$sql = 'SELECT id, creator_id, name, parent_task_id FROM ' . $this->table( 'tasks' ) . ' WHERE board_name = %s AND parent_task_id = %d ORDER BY id';
		return $this->rows( $sql, array( $board_name, $parent_id ) );
	}

	/**
	 * Delete one bounded batch of inbox delegations involving a user.
	 *
	 * Runs before personal-board processing so no delegate can capture
	 * into the board while it is being emptied.
	 *
	 * @param int $user_id Deleted user.
	 * @param int $limit Batch size.
	 * @return int Affected rows.
	 * @throws RuntimeException On a failed write.
	 */
	public function delete_delegate_rows( int $user_id, int $limit ): int {
		return $this->execute(
			'DELETE FROM ' . $this->table( 'inbox_delegates' ) . ' WHERE (owner_user_id = %d OR user_id = %d) LIMIT %d',
			array( $user_id, $user_id, max( 0, $limit ) )
		);
	}

	/**
	 * Erase or anonymise one bounded batch for a user.
	 *
	 * Every statement only touches rows still attributable to the user, so
	 * repeated calls always take the first remaining rows.
	 *
	 * @param int $user_id Erased user.
	 * @param int $limit Per-table batch size.
	 * @return array{removed: int, retained: int, done: bool} Batch result.
	 * @throws RuntimeException On any failed write.
	 */
	public function erase_batch( int $user_id, int $limit = 20 ): array {
		$work        = $this->table( 'work_entries' );
		$allocations = $this->table( 'work_allocations' );
		$resolutions = $this->table( 'task_time_resolutions' );
		$retained_in = "EXISTS (SELECT 1 FROM $allocations wa WHERE wa.work_entry_id = $work.id) OR EXISTS (SELECT 1 FROM $resolutions tr WHERE tr.residual_entry_id = $work.id)";

		$removed_statements    = array(
			// Deletable only when no allocation or resolution depends on the entry.
			array( "DELETE FROM $work WHERE user_id = %d AND NOT ($retained_in) LIMIT %d", array( $user_id, $limit ) ),
			array( 'DELETE FROM ' . $this->table( 'task_private_notes' ) . ' WHERE owner_user_id = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'DELETE FROM ' . $this->table( 'task_private_note_audit' ) . ' WHERE actor_id = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'DELETE FROM ' . $this->table( 'assignments' ) . ' WHERE user_id = %d LIMIT %d', array( $user_id, $limit ) ),
		);
		$anonymised_statements = array(
			// Retained because a report depends on the entry: keep the row, drop free text and attribution.
			array( "UPDATE $work SET user_id = 0, created_by = 0, notes = NULL WHERE user_id = %d AND ($retained_in) LIMIT %d", array( $user_id, $limit ) ),
			array( "UPDATE $work SET created_by = 0 WHERE created_by = %d AND user_id <> %d LIMIT %d", array( $user_id, $user_id, $limit ) ),
			array( 'UPDATE ' . $this->table( 'comments' ) . " SET comment_text = '', user_id = 0 WHERE user_id = %d LIMIT %d", array( $user_id, $limit ) ),
			array( 'UPDATE ' . $this->table( 'tasks' ) . ' SET creator_id = NULL WHERE creator_id = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'UPDATE ' . $this->table( 'task_work_occurrences' ) . ' SET creator_id_snapshot = NULL WHERE creator_id_snapshot = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'UPDATE ' . $this->table( 'task_history' ) . ' SET user_id = 0 WHERE user_id = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'UPDATE ' . $this->table( 'board_events' ) . ' SET actor_id = 0 WHERE actor_id = %d LIMIT %d', array( $user_id, $limit ) ),
		);

		$removed  = 0;
		$retained = 0;
		$done     = true;
		foreach ( $removed_statements as $statement ) {
			$affected = $this->execute( $statement[0], $statement[1] );
			$removed += $affected;
			$done     = $done && $affected < $limit;
		}
		foreach ( $anonymised_statements as $statement ) {
			$affected  = $this->execute( $statement[0], $statement[1] );
			$retained += $affected;
			$done      = $done && $affected < $limit;
		}
		return array(
			'removed'  => $removed,
			'retained' => $retained,
			'done'     => $done,
		);
	}

	/**
	 * Retire one bounded batch for a deleted account (D17).
	 *
	 * Same return shape and batching contract as erase_batch(): every
	 * statement only touches rows still attributable to the user (personal
	 * board rows aside, see below), so repeated calls always take the
	 * first remaining rows and a second run changes nothing.
	 *
	 * Deleted: private working notes and their audit rows, task and
	 * project assignments, inbox delegation rows either way round, their
	 * work-suggestion decisions, and their work-log group
	 * shares. Shares are deleted rather than kept as user 0 because group
	 * work reports only show owners with a valid grant, and a grant needs
	 * a group member with a positive user ID (WorkLogShareAccessPolicy::
	 * hasValidGrant() and isMember()); user 0 could never be shown.
	 *
	 * Kept, attributed to user 0 or NULL: comment text, work entries with
	 * their notes (user_id and created_by separately, so another person's
	 * attribution on the row survives), time resolutions, task creator,
	 * work-occurrence creator snapshots, task history, change buffers,
	 * board events, the work audit log, project-task references and
	 * project flow layouts. Anonymising time resolutions to user 0 can
	 * collide with the unique (occurrence_id, user_id, revision) key when
	 * an earlier former member already holds that row: a colliding row
	 * keeps the deleted user's ID by design and is left wholly untouched,
	 * so no work record is lost and no batch can fail on a duplicate key.
	 * Colliding rows are excluded from the update, so they never count
	 * towards the batch size and the loop still terminates.
	 *
	 * The member's personal-board tasks (`user_<id>`, including their
	 * Inbox) are deleted before this batch runs by
	 * PersonalBoardRetirementService through the ordinary task-deletion
	 * path, so their comments, history, private notes and assignments go
	 * with them and no statement here needs a personal-board guard. Work
	 * entries logged against those tasks are kept: the deletion path
	 * tombstones their occurrences and leaves allocations with their
	 * snapshots in place, and the entries are anonymised here like every
	 * other work entry.
	 *
	 * @param int $user_id Deleted user.
	 * @param int $limit Per-table batch size.
	 * @return array{removed: int, retained: int, done: bool} Batch result.
	 * @throws RuntimeException On any failed write.
	 */
	public function retire_batch( int $user_id, int $limit = 20 ): array {
		if ( $user_id <= 0 ) {
			return array(
				'removed'  => 0,
				'retained' => 0,
				'done'     => true,
			);
		}
		$resolutions           = $this->table( 'task_time_resolutions' );
		$removed_statements    = array(
			array( 'DELETE FROM ' . $this->table( 'task_private_notes' ) . ' WHERE owner_user_id = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'DELETE FROM ' . $this->table( 'task_private_note_audit' ) . ' WHERE actor_id = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'DELETE FROM ' . $this->table( 'assignments' ) . ' WHERE user_id = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'DELETE FROM ' . $this->table( 'project_assignments' ) . ' WHERE user_id = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'DELETE FROM ' . $this->table( 'work_suggestion_decisions' ) . ' WHERE user_id = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'DELETE FROM ' . $this->table( 'work_log_group_shares' ) . ' WHERE user_id = %d LIMIT %d', array( $user_id, $limit ) ),
		);
		$anonymised_statements = array(
			// Work entries stay with their notes; user_id and created_by are anonymised separately.
			array( 'UPDATE ' . $this->table( 'work_entries' ) . ' SET user_id = 0 WHERE user_id = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'UPDATE ' . $this->table( 'work_entries' ) . ' SET created_by = 0 WHERE created_by = %d LIMIT %d', array( $user_id, $limit ) ),
			array( "UPDATE $resolutions SET user_id = 0 WHERE id IN (SELECT id FROM (SELECT r.id AS id FROM $resolutions r WHERE r.user_id = %d AND NOT EXISTS (SELECT 1 FROM $resolutions z WHERE z.user_id = 0 AND z.occurrence_id = r.occurrence_id AND z.revision = r.revision)) ready) LIMIT %d", array( $user_id, $limit ) ),
			array( "UPDATE $resolutions SET resolved_by = 0 WHERE id IN (SELECT id FROM (SELECT r.id AS id FROM $resolutions r WHERE r.resolved_by = %d AND NOT EXISTS (SELECT 1 FROM $resolutions z WHERE z.user_id = 0 AND z.occurrence_id = r.occurrence_id AND z.revision = r.revision AND r.user_id = %d)) ready) LIMIT %d", array( $user_id, $user_id, $limit ) ),
			array( 'UPDATE ' . $this->table( 'comments' ) . ' SET user_id = 0 WHERE user_id = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'UPDATE ' . $this->table( 'tasks' ) . ' SET creator_id = NULL WHERE creator_id = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'UPDATE ' . $this->table( 'task_work_occurrences' ) . ' SET creator_id_snapshot = NULL WHERE creator_id_snapshot = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'UPDATE ' . $this->table( 'task_history' ) . ' SET user_id = 0 WHERE user_id = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'UPDATE ' . $this->table( 'task_change_buffers' ) . ' SET actor_id = 0 WHERE actor_id = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'UPDATE ' . $this->table( 'board_events' ) . ' SET actor_id = 0 WHERE actor_id = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'UPDATE ' . $this->table( 'work_audit_log' ) . ' SET actor_id = 0 WHERE actor_id = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'UPDATE ' . $this->table( 'project_task_references' ) . ' SET created_by = 0 WHERE created_by = %d LIMIT %d', array( $user_id, $limit ) ),
			array( 'UPDATE ' . $this->table( 'project_flow_layouts' ) . ' SET updated_by = 0 WHERE updated_by = %d LIMIT %d', array( $user_id, $limit ) ),
		);

		$removed  = 0;
		$retained = 0;
		$done     = true;
		foreach ( $removed_statements as $statement ) {
			$affected = $this->execute( $statement[0], $statement[1] );
			$removed += $affected;
			$done     = $done && $affected < $limit;
		}
		foreach ( $anonymised_statements as $statement ) {
			$affected  = $this->execute( $statement[0], $statement[1] );
			$retained += $affected;
			$done      = $done && $affected < $limit;
		}
		return array(
			'removed'  => $removed,
			'retained' => $retained,
			'done'     => $done,
		);
	}

	/**
	 * Export SQL for one kind. The tasks branch matches created-by and any
	 * assignment role; every other kind matches its owner or actor column.
	 *
	 * @param string $kind Record kind.
	 * @param bool   $count Whether to select a count.
	 * @return string SQL template.
	 * @throws RuntimeException On an unknown kind.
	 */
	private function export_sql( string $kind, bool $count ): string {
		$tasks       = $this->table( 'tasks' );
		$assignments = $this->table( 'assignments' );
		$select      = $count ? 'COUNT(*) AS total' : '*';
		switch ( $kind ) {
			case 'tasks':
				$where  = "t.creator_id = %d OR EXISTS (SELECT 1 FROM $assignments a WHERE a.task_id = t.id AND a.user_id = %d)";
				$select = $count ? 'COUNT(*) AS total' : 't.*';
				$from   = "$tasks t";
				$order  = ' ORDER BY t.id';
				break;
			case 'comments':
				$where = 'user_id = %d';
				$from  = $this->table( 'comments' );
				$order = ' ORDER BY id';
				break;
			case 'private_notes':
				$where = 'owner_user_id = %d';
				$from  = $this->table( 'task_private_notes' );
				$order = ' ORDER BY task_id';
				break;
			case 'work_entries':
				$where = 'user_id = %d OR created_by = %d';
				$from  = $this->table( 'work_entries' );
				$order = ' ORDER BY id';
				break;
			case 'history':
				$where = 'user_id = %d';
				$from  = $this->table( 'task_history' );
				$order = ' ORDER BY id';
				break;
			case 'board_events':
				$where = 'actor_id = %d';
				$from  = $this->table( 'board_events' );
				$order = ' ORDER BY id';
				break;
			default:
				throw new RuntimeException( 'Unknown task privacy export kind.' );
		}
		$sql = "SELECT $select FROM $from WHERE $where";
		if ( ! $count ) {
			$sql .= $order . ' LIMIT %d OFFSET %d';
		}
		return $sql;
	}

	/**
	 * Bound arguments for one export kind.
	 *
	 * @param string $kind Record kind.
	 * @param int    $user_id User.
	 * @return array Arguments in placeholder order.
	 */
	private function export_args( string $kind, int $user_id ): array {
		switch ( $kind ) {
			case 'tasks':
			case 'work_entries':
				return array( $user_id, $user_id );
			default:
				return array( $user_id );
		}
	}

	/**
	 * Resolve a fixed internal table suffix.
	 *
	 * @param string $suffix Internal table suffix.
	 * @return string Identifier.
	 */
	private function table( string $suffix ): string {
		return DatabaseContext::getDbPrefix() . $suffix;
	}

	/**
	 * Execute a checked read from fixed internal SQL templates.
	 *
	 * @param string $sql Internal SQL template.
	 * @param array  $args Bound values.
	 * @return array Rows.
	 * @throws RuntimeException On any failed read.
	 */
	private function rows( string $sql, array $args ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Only private fixed-table templates reach this checked reader; every value is bound here.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		if ( ! is_array( $rows ) || NoteRepository::query_failed() ) {
			throw new RuntimeException( 'Task privacy query failed.' );
		}
		return $rows;
	}

	/**
	 * Execute a checked write from fixed internal SQL templates.
	 *
	 * @param string $sql Internal SQL template.
	 * @param array  $args Bound values.
	 * @return int Affected rows.
	 * @throws RuntimeException On any failed write.
	 */
	private function execute( string $sql, array $args ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Only private fixed-table templates reach this checked writer; every value is bound here.
		$affected = $wpdb->query( $wpdb->prepare( $sql, $args ) );
		if ( false === $affected || NoteRepository::query_failed() ) {
			throw new RuntimeException( 'Task privacy query failed.' );
		}
		return (int) $affected;
	}
}
