<?php

namespace Pandatask\Infrastructure\Persistence;

require_once __DIR__ . '/../../Application/Security/GroupBoardAccess.php';

use Pandatask\Application\Security\GroupBoardAccess;
use Pandatask\Domain\Task\TaskGraph;

final class TaskRepository {

    public function isBlocked( $task_id ) {
        global $wpdb;

        $rel_table   = DatabaseContext::getDbPrefix() . 'task_relationships';
        $tasks_table = DatabaseContext::getDbPrefix() . 'tasks';
        $count       = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*)
                 FROM {$rel_table} r
                 JOIN {$tasks_table} t ON r.predecessor_id = t.id
                 WHERE r.task_id = %d AND t.status != 'done' AND t.archived = 0",
                $task_id
            )
        );

        return $count > 0;
    }

	public function findForBoard( $board_name, $search = '', $sort_by = 'name', $sort_order = 'ASC', $status_filter = '', $date_filter = '', $start_date = '', $end_date = '', $archived = 0, $project_filter = null, $include_templates = true, $task_type_filter = '', $user_id = null, $limit = 0, $offset = 0, $inbox_filter = null, $assignee_id = null, $cursor = null, $overlap_range = null ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,Squiz.Commenting.FunctionComment.Missing -- Preserve the existing camelCase repository API without a docblock.
        global $wpdb;

        $prefix            = DatabaseContext::getDbPrefix();
        $tasks_table       = $prefix . 'tasks';
        $assignments_table = $prefix . 'assignments';
        $users_table       = $wpdb->users;
        $categories_table  = $prefix . 'categories';
        $projects_table    = $prefix . 'projects';
        $sql_select        = "SELECT t.*, c.name as category_name, p.name as project_name,
             parent.name as parent_task_name,
             parent.status as parent_task_status,
             follow_source.name as follow_up_of_task_name
             FROM {$tasks_table} t
             LEFT JOIN {$categories_table} c ON t.category_id = c.id AND c.board_name = t.board_name
             LEFT JOIN {$projects_table} p ON t.project_id = p.id AND p.board_name = t.board_name
             LEFT JOIN {$tasks_table} parent ON t.parent_task_id = parent.id
             LEFT JOIN {$tasks_table} follow_source ON t.follow_up_of_task_id = follow_source.id";
        $sql_where         = ' WHERE t.board_name = %s AND t.archived = %d';
        $params            = array( $board_name, $archived );

        if ( ! empty( $user_id ) ) {
            $sql_where .= " AND EXISTS (SELECT 1 FROM {$assignments_table} a_user WHERE a_user.task_id = t.id AND a_user.user_id = %d)";
            $params[]   = $user_id;
        }

        if ( null !== $assignee_id ) {
            $sql_where .= " AND EXISTS (
                SELECT 1 FROM {$assignments_table} assignee_filter
                WHERE assignee_filter.task_id = t.id
                  AND assignee_filter.user_id = %d
                  AND (assignee_filter.role = 'assignee' OR assignee_filter.role IS NULL)
            )";
            $params[] = (int) $assignee_id;
        }

        if ( ! $include_templates ) {
            $sql_where .= ' AND t.is_recurring = 0 AND t.recurrence_series_id IS NULL';
        }

        if ( ! empty( $task_type_filter ) ) {
            $sql_where .= ' AND t.task_type = %s';
            $params[]   = $task_type_filter;
        }

        if ( null !== $inbox_filter ) {
            if ( 'any' === $inbox_filter ) {
                $sql_where .= ' AND t.inbox_state IS NOT NULL';
            } elseif ( 'none' === $inbox_filter ) {
                $sql_where .= ' AND t.inbox_state IS NULL';
            } else {
                $sql_where .= ' AND t.inbox_state = %s';
                $params[] = sanitize_key( $inbox_filter );
            }
        }

        if ( ! empty( $search ) ) {
            $search_term = '%' . $wpdb->esc_like( $search ) . '%';
            $sql_where  .= " AND (
                t.name LIKE %s
                OR t.description LIKE %s
                OR EXISTS (
                    SELECT 1
                    FROM {$assignments_table} search_assignment
                    INNER JOIN {$users_table} search_user ON search_user.ID = search_assignment.user_id
                    WHERE search_assignment.task_id = t.id
                      AND search_user.display_name LIKE %s
                )
            )";
            $params[]    = $search_term;
            $params[]    = $search_term;
            $params[]    = $search_term;
        }

        if ( ! empty( $status_filter ) ) {
            if ( 'pending_in-progress' === $status_filter ) {
                $sql_where .= " AND t.status IN ('pending', 'in-progress')";
            } elseif ( 'open' === $status_filter ) {
                $sql_where .= " AND t.status <> 'done'";
            } elseif ( in_array( $status_filter, array( 'missed_deadline', 'missed-deadline' ), true ) ) {
                $sql_where .= " AND t.status <> 'done' AND t.deadline IS NOT NULL AND t.deadline < %s";
                $params[]   = wp_date( 'Y-m-d' );
            } else {
                $sql_where .= ' AND t.status = %s';
                $params[]   = $status_filter;
            }
        }

        if ( null !== $project_filter ) {
            if ( is_numeric( $project_filter ) && $project_filter > 0 ) {
                $sql_where .= ' AND t.project_id = %d';
                $params[]   = $project_filter;
            } elseif ( 'none' === $project_filter ) {
                $sql_where .= ' AND (t.project_id IS NULL OR t.project_id = 0)';
            }
        }

        if ( 'range' === $date_filter && ! empty( $start_date ) && ! empty( $end_date ) ) {
            $sql_where .= ' AND (t.deadline BETWEEN %s AND %s)';
            $params[]   = $start_date;
            $params[]   = $end_date;
        }

		$overlap_clause = $this->build_task_overlap_clause( $overlap_range );
		if ( null !== $overlap_clause ) {
			$sql_where .= $overlap_clause['sql'];
			$params     = array_merge( $params, $overlap_clause['params'] );
		}

		$cursor_clause = $this->build_task_cursor_clause( $sort_by, $sort_order, $cursor );
		if ( null !== $cursor_clause ) {
			$sql_where .= ' AND (' . $cursor_clause['where'] . ')';
			$params     = array_merge( $params, $cursor_clause['params'] );
		}

        $sql_group_order      = '';
        $allowed_sort_columns = array( 'name', 'priority', 'deadline', 'status', 'assigned_user_names', 'category_name', 'project_name', 'created_at' );

        if ( in_array( $sort_by, $allowed_sort_columns, true ) ) {
            $order = 'DESC' === strtoupper( $sort_order ) ? 'DESC' : 'ASC';

            if ( 'assigned_user_names' === $sort_by ) {
                $sql_group_order .= " ORDER BY (
                    SELECT MIN(sort_user.display_name)
                    FROM {$assignments_table} sort_assignment
                    INNER JOIN {$users_table} sort_user ON sort_user.ID = sort_assignment.user_id
                    WHERE sort_assignment.task_id = t.id
                      AND (sort_assignment.role = 'assignee' OR sort_assignment.role IS NULL)
                ) {$order}, t.id {$order}";
            } elseif ( 'category_name' === $sort_by ) {
                $sql_group_order .= " ORDER BY c.name {$order}, t.id {$order}";
            } elseif ( 'project_name' === $sort_by ) {
                $sql_group_order .= " ORDER BY (p.name IS NULL OR p.name = '') ASC, p.name {$order}, t.name ASC, t.id ASC";
            } else {
                $sql_group_order .= " ORDER BY t.{$sort_by} {$order}, t.id {$order}";
            }
        } else {
            $sql_group_order .= ' ORDER BY t.name ASC, t.id ASC';
        }

		if ( null !== $cursor_clause ) {
			$sql_group_order = ' ORDER BY ' . $cursor_clause['order'];
			if ( $limit > 0 ) {
				$sql_group_order .= ' LIMIT %d';
				$params[]         = min( 501, max( 1, (int) $limit ) );
			}
		} elseif ( $limit > 0 ) {
            $sql_group_order .= ' LIMIT %d OFFSET %d';
            $params[]         = min( 501, max( 1, (int) $limit ) );
            $params[]         = max( 0, (int) $offset );
        }

        $results = $wpdb->get_results( $wpdb->prepare( $sql_select . $sql_where . $sql_group_order, ...$params ) );

        $this->hydrateTaskCollection( $results );

        return $results;
    }

    public function findById( $task_id ) {
        global $wpdb;

        $prefix            = DatabaseContext::getDbPrefix();
        $tasks_table       = $prefix . 'tasks';
        $categories_table  = $prefix . 'categories';
        $projects_table    = $prefix . 'projects';
        $users_table       = $wpdb->users;
        $sql               = $wpdb->prepare(
            "SELECT t.*, c.name as category_name, p.name as project_name,
             parent.name as parent_task_name,
             follow_source.name as follow_up_of_task_name,
             creator.display_name as creator_name
             FROM {$tasks_table} t
             LEFT JOIN {$categories_table} c ON t.category_id = c.id AND c.board_name = t.board_name
             LEFT JOIN {$projects_table} p ON t.project_id = p.id AND p.board_name = t.board_name
             LEFT JOIN {$tasks_table} parent ON t.parent_task_id = parent.id
             LEFT JOIN {$tasks_table} follow_source ON t.follow_up_of_task_id = follow_source.id
             LEFT JOIN {$users_table} creator ON t.creator_id = creator.ID
             WHERE t.id = %d",
            $task_id
        );
        $task              = $wpdb->get_row( $sql );

        if ( ! $task ) {
            return $task;
        }

        $task->creator_id = isset( $task->creator_id ) ? (int) $task->creator_id : 0;
        $this->hydrateTaskCollection( array( $task ) );

        return $task;
    }

	/**
	 * Return the open subtasks of one task for the completion dialog (I-09).
	 *
	 * Open means not done and not archived. Only the id, name and status
	 * the dialog links by are read; readability for the viewer is the
	 * caller's check (TaskService), as with predecessors.
	 *
	 * @param int $task_id Parent task identifier.
	 * @return array<int,array{id:int,name:string,status:string}>
	 */
	public function findOpenSubtasks( $task_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing camelCase repository API.
		global $wpdb;

		$tasks_table = DatabaseContext::getDbPrefix() . 'tasks';
		$rows        = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom-table lookup with one bound value; a fresh read is the point.
			$wpdb->prepare(
				"SELECT id, name, status FROM {$tasks_table} WHERE parent_task_id = %d AND status <> 'done' AND archived = 0 ORDER BY name ASC, id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table identifier comes from the internal database prefix; the task id is bound.
				(int) $task_id
			)
		);

		$subtasks = array();
		foreach ( (array) $rows as $row ) {
			$subtasks[] = array(
				'id'     => (int) $row->id,
				'name'   => (string) $row->name,
				'status' => sanitize_key( (string) $row->status ),
			);
		}

		return $subtasks;
	}

    /** Return active follow-up tasks that were causally created from the source task. */
    public function findFollowUps( $task_id ) {
        global $wpdb;

        $prefix = DatabaseContext::getDbPrefix();
        $tasks_table = $prefix . 'tasks';
        $categories_table = $prefix . 'categories';
        $projects_table = $prefix . 'projects';
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT t.*, c.name as category_name, p.name as project_name,
                 parent.name as parent_task_name,
                 follow_source.name as follow_up_of_task_name
                 FROM {$tasks_table} t
                 LEFT JOIN {$categories_table} c ON t.category_id = c.id AND c.board_name = t.board_name
                 LEFT JOIN {$projects_table} p ON t.project_id = p.id AND p.board_name = t.board_name
                 LEFT JOIN {$tasks_table} parent ON t.parent_task_id = parent.id
                 LEFT JOIN {$tasks_table} follow_source ON t.follow_up_of_task_id = follow_source.id
                 WHERE t.follow_up_of_task_id = %d AND t.archived = 0
                 ORDER BY t.created_at ASC, t.id ASC",
                (int) $task_id
            )
        );

        $this->hydrateTaskCollection( $rows );

        return $rows;
    }

    public function findInboxForOwner( $owner_user_id, $search = '', $status_filter = '', $limit = 100, $offset = 0 ) {
        return $this->findForBoard(
            'user_' . (int) $owner_user_id,
            $search,
            'created_at',
            'DESC',
            $status_filter,
            '',
            '',
            '',
            0,
            null,
            false,
            '',
            null,
            $limit,
            $offset,
            'any'
        );
    }

    public function findHierarchyRecordById( $task_id ) {
        global $wpdb;

        $tasks_table = DatabaseContext::getDbPrefix() . 'tasks';
        $record = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT id, board_name, project_id, parent_task_id
                 FROM {$tasks_table}
                 WHERE id = %d",
                $task_id
            )
        );

        if ( $record ) {
            $record->id = (int) $record->id;
            $record->project_id = $record->project_id ? (int) $record->project_id : null;
            $record->parent_task_id = $record->parent_task_id ? (int) $record->parent_task_id : null;
        }

        return $record;
    }

    public function findDescendantProjectRecords( $task_id, $board_name ) {
        global $wpdb;

        $tasks_table = DatabaseContext::getDbPrefix() . 'tasks';
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, parent_task_id, project_id
                 FROM {$tasks_table}
                 WHERE board_name = %s
                 AND parent_task_id IS NOT NULL",
                $board_name
            )
        );
        $children_by_parent = array();

        foreach ( $rows as $row ) {
            $parent_id = (int) $row->parent_task_id;
            $row->id = (int) $row->id;
            $row->parent_task_id = $parent_id;
            $row->project_id = $row->project_id ? (int) $row->project_id : null;
            $children_by_parent[ $parent_id ][] = $row;
        }

        $descendants = array();
        $queue = array( (int) $task_id );
        $visited = array( (int) $task_id => true );

        for ( $index = 0; $index < count( $queue ); $index++ ) {
            $parent_id = $queue[ $index ];

            foreach ( $children_by_parent[ $parent_id ] ?? array() as $child ) {
                if ( isset( $visited[ $child->id ] ) ) {
                    continue;
                }

                $visited[ $child->id ] = true;
                $descendants[] = $child;
                $queue[] = $child->id;
            }
        }

        return $descendants;
    }

    public function findAccessRecordById( $task_id ) {
        global $wpdb;

        $prefix = DatabaseContext::getDbPrefix();
        $tasks_table = $prefix . 'tasks';
        $assignments_table = $prefix . 'assignments';
        $task = $wpdb->get_row(
            $wpdb->prepare(
				"SELECT t.id, t.name, t.board_name, t.creator_id, t.inbox_state, t.follow_up_of_task_id, t.status, t.updated_at
                 FROM {$tasks_table} t
                 WHERE t.id = %d",
                $task_id
            )
        );

        if ( ! $task ) {
            return null;
        }

        $assignment_rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT user_id, role
                 FROM {$assignments_table}
                 WHERE task_id = %d
                 ORDER BY user_id ASC",
                $task_id
            )
        );
        $task->assigned_user_ids = array();
        $task->supervisor_user_ids = array();

        foreach ( $assignment_rows as $assignment ) {
            if ( 'supervisor' === $assignment->role ) {
                $task->supervisor_user_ids[] = (int) $assignment->user_id;
            } else {
                $task->assigned_user_ids[] = (int) $assignment->user_id;
            }
        }

        $task->creator_id = null === $task->creator_id ? null : (int) $task->creator_id;

        return $task;
    }

    public function findIdByName( $board_name, $task_name ) {
        global $wpdb;

        $tasks_table = DatabaseContext::getDbPrefix() . 'tasks';
        $task_id     = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$tasks_table} WHERE board_name = %s AND name = %s AND archived = 0 LIMIT 1",
                $board_name,
                $task_name
            )
        );

        return $task_id ? (int) $task_id : null;
    }

    public function existsOnBoard( $task_id, $board_name ) {
        global $wpdb;

        $tasks_table = DatabaseContext::getDbPrefix() . 'tasks';
        $count       = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$tasks_table} WHERE id = %d AND board_name = %s",
                $task_id,
                $board_name
            )
        );

        return $count > 0;
    }

    public function wouldCreateParentCycle( $task_id, $parent_task_id, $board_name = '' ) {
        if ( ! $board_name ) {
            $parent = $this->findHierarchyRecordById( $parent_task_id );
            $board_name = $parent ? $parent->board_name : '';
        }

        if ( ! $board_name ) {
            return false;
        }

        return TaskGraph::wouldCreateCycle(
            $this->findParentGraphForBoard( $board_name ),
            (int) $task_id,
            (int) $parent_task_id
        );
    }

    public function wouldCreateDependencyCycle( $task_id, $predecessor_id, $board_name = '', $proposed_predecessors = null ) {
        // Dependencies are allowed to cross board boundaries.  Keep the
        // board argument for callers that still provide it, but never use it
        // to narrow the canonical dependency graph.
        $graph = $this->findDependencyGraph();

        if ( is_array( $proposed_predecessors ) ) {
            $graph[ (int) $task_id ] = array_values( array_unique( array_map( 'intval', $proposed_predecessors ) ) );
        }

        return TaskGraph::wouldCreateCycle(
            $graph,
            (int) $task_id,
            (int) $predecessor_id
        );
    }

    /**
     * Return the canonical dependency graph across every board.
     *
     * Orphan and self edges are not valid graph edges.  The repair routine
     * removes them from storage, while this query keeps a concurrent invalid
     * row from making an otherwise valid update appear cyclic.
     *
     * @return array<int,array<int,int>>
     */
    public function findDependencyGraph() {
        global $wpdb;

        $prefix              = DatabaseContext::getDbPrefix();
        $tasks_table         = $prefix . 'tasks';
        $relationships_table = $prefix . 'task_relationships';
        $rows = $wpdb->get_results(
            "SELECT relationship.task_id, relationship.predecessor_id
             FROM {$relationships_table} relationship
             INNER JOIN {$tasks_table} task ON task.id = relationship.task_id
             INNER JOIN {$tasks_table} predecessor ON predecessor.id = relationship.predecessor_id
             WHERE relationship.task_id <> relationship.predecessor_id"
        );
        $graph = array();

        foreach ( $rows as $row ) {
            $graph[ (int) $row->task_id ][] = (int) $row->predecessor_id;
        }

        return $graph;
    }

    public function findParentGraphForBoard( $board_name ) {
        global $wpdb;

        $tasks_table = DatabaseContext::getDbPrefix() . 'tasks';
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, parent_task_id
                 FROM {$tasks_table}
                 WHERE board_name = %s
                   AND parent_task_id IS NOT NULL",
                $board_name
            )
        );
        $graph = array();

        foreach ( $rows as $row ) {
            $graph[ (int) $row->id ][] = (int) $row->parent_task_id;
        }

        return $graph;
    }

    public function findDependencyGraphForBoard( $board_name ) {
        global $wpdb;

        $prefix              = DatabaseContext::getDbPrefix();
        $tasks_table         = $prefix . 'tasks';
        $relationships_table = $prefix . 'task_relationships';
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT relationship.task_id, relationship.predecessor_id
                 FROM {$relationships_table} relationship
                 INNER JOIN {$tasks_table} task ON task.id = relationship.task_id
                 INNER JOIN {$tasks_table} predecessor ON predecessor.id = relationship.predecessor_id
                 WHERE task.board_name = %s
                   AND predecessor.board_name = task.board_name",
                $board_name
            )
        );
        $graph = array();

        foreach ( $rows as $row ) {
            $graph[ (int) $row->task_id ][] = (int) $row->predecessor_id;
        }

        return $graph;
    }

    public function findBoardTaskRecordsByIds( $board_name, $task_ids ) {
        global $wpdb;

        $task_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $task_ids ) ) ) );

        if ( empty( $task_ids ) ) {
            return array();
        }

		$tasks_table  = DatabaseContext::getDbPrefix() . 'tasks';
        $placeholders = implode( ', ', array_fill( 0, count( $task_ids ), '%d' ) );
        $params = array_merge( array( $board_name ), $task_ids );
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, board_name, status, archived, project_id, parent_task_id
                 FROM {$tasks_table}
                 WHERE board_name = %s
                   AND id IN ({$placeholders})",
                ...$params
            )
        );
        $records = array();

        foreach ( $rows as $row ) {
            $row->id = (int) $row->id;
            $row->archived = (int) $row->archived;
            $row->project_id = $row->project_id ? (int) $row->project_id : null;
            $row->parent_task_id = $row->parent_task_id ? (int) $row->parent_task_id : null;
            $records[ $row->id ] = $row;
        }

        return $records;
    }

    /**
     * Look up task records by canonical ID without imposing a board scope.
     * Parent/category/project validation deliberately continues to use the
     * board-scoped lookup above; dependency validation uses this method.
     *
     * @param array<int,mixed> $task_ids
     * @return array<int,object>
     */
    public function findTaskRecordsByIds( $task_ids ) {
        global $wpdb;

        $task_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $task_ids ) ) ) );

        if ( empty( $task_ids ) ) {
            return array();
        }

        $tasks_table = DatabaseContext::getDbPrefix() . 'tasks';
        $placeholders = implode( ', ', array_fill( 0, count( $task_ids ), '%d' ) );
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, board_name, status, archived, project_id, parent_task_id
                 FROM {$tasks_table}
                 WHERE id IN ({$placeholders})",
                ...$task_ids
            )
        );
        $records = array();

        foreach ( $rows as $row ) {
            $row->id = (int) $row->id;
            $row->archived = (int) $row->archived;
            $row->project_id = $row->project_id ? (int) $row->project_id : null;
            $row->parent_task_id = $row->parent_task_id ? (int) $row->parent_task_id : null;
            $records[ $row->id ] = $row;
        }

        return $records;
    }

    /**
     * Batch-load the access fields used by TaskAccessPolicy.
     *
     * This lets REST task decoration evaluate the canonical policy without a
     * query per predecessor while preserving direct participation access on
     * private boards.
     *
     * @param array<int,mixed> $task_ids
     * @return array<int,object>
     */
    public function findAccessRecordsByIds( $task_ids ) {
        global $wpdb;

        $task_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $task_ids ) ) ) );

        if ( empty( $task_ids ) ) {
            return array();
        }

        $prefix            = DatabaseContext::getDbPrefix();
		$tasks_table       = $prefix . 'tasks';
        $assignments_table = $prefix . 'assignments';
        $placeholders      = implode( ', ', array_fill( 0, count( $task_ids ), '%d' ) );
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT t.id, t.board_name, t.creator_id, t.inbox_state, t.follow_up_of_task_id, t.status
                 FROM {$tasks_table} t
                 WHERE t.id IN ({$placeholders})",
                ...$task_ids
            )
        );
        $records = array();

        foreach ( $task_ids as $task_id ) {
            $records[ (int) $task_id ] = null;
        }
        foreach ( $rows as $row ) {
            $row->id = (int) $row->id;
            $row->creator_id = null === $row->creator_id ? null : (int) $row->creator_id;
            $row->assigned_user_ids = array();
            $row->supervisor_user_ids = array();
            $records[ $row->id ] = $row;
        }

        $assignment_rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT task_id, user_id, role
                 FROM {$assignments_table}
                 WHERE task_id IN ({$placeholders})
                 ORDER BY task_id ASC, user_id ASC",
                ...$task_ids
            )
        );

        foreach ( $assignment_rows as $assignment ) {
            $task_id = (int) $assignment->task_id;
            if ( ! isset( $records[ $task_id ] ) || ! is_object( $records[ $task_id ] ) ) {
                continue;
            }
            if ( 'supervisor' === $assignment->role ) {
                $records[ $task_id ]->supervisor_user_ids[] = (int) $assignment->user_id;
            } else {
                $records[ $task_id ]->assigned_user_ids[] = (int) $assignment->user_id;
            }
        }

        return $records;
    }

    public function findIncompletePredecessorIds( $predecessor_ids ) {
        global $wpdb;

        $predecessor_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $predecessor_ids ) ) ) );

        if ( empty( $predecessor_ids ) ) {
            return array();
        }

        $tasks_table = DatabaseContext::getDbPrefix() . 'tasks';
        $placeholders = implode( ', ', array_fill( 0, count( $predecessor_ids ), '%d' ) );
        $results = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT id
                 FROM {$tasks_table}
                 WHERE id IN ({$placeholders})
                   AND archived = 0
                   AND status <> 'done'",
                ...$predecessor_ids
            )
        );

        return array_values( array_map( 'intval', $results ) );
    }

    public function findParticipantUserIdsForBoard( $board_name ) {
        global $wpdb;

        $prefix            = DatabaseContext::getDbPrefix();
        $tasks_table       = $prefix . 'tasks';
        $assignments_table = $prefix . 'assignments';
        $results = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT assignment.user_id
                 FROM {$assignments_table} assignment
                 INNER JOIN {$tasks_table} task ON task.id = assignment.task_id
                 WHERE task.board_name = %s
                 UNION
                 SELECT task.creator_id
                 FROM {$tasks_table} task
                 WHERE task.board_name = %s
                   AND task.creator_id IS NOT NULL",
                $board_name,
                $board_name
            )
        );

        return array_values( array_unique( array_filter( array_map( 'absint', $results ) ) ) );
    }

	/**
	 * Find tasks matching the user's across-board query.
	 *
	 * @param mixed $user_id Actor whose task access is evaluated.
	 * @param mixed $search Search term.
	 * @param mixed $sort_by Sort field.
	 * @param mixed $sort_order Sort direction.
	 * @param mixed $status_filter Status filter.
	 * @param mixed $archived Archive filter.
	 * @param mixed $project_filter Project filter.
	 * @param mixed $private_only Whether to restrict results to private tasks.
	 * @param mixed $include_templates Whether to include template tasks.
	 * @param mixed $limit Maximum number of tasks to return.
	 * @param mixed $offset Number of matching tasks to skip.
	 * @param mixed $assignee_id Optional assignee filter.
	 * @param mixed $deadline_range Optional half-open deadline range.
	 * @param mixed $cursor Optional decoded cursor paging shape.
	 * @param mixed $overlap_range Optional from/to date overlap range.
	 * @param mixed $readable_group_boards Readable group board names, or null when unrestricted.
	 * @return array
	 */
	public function findForUserAcrossBoards( $user_id, $search = '', $sort_by = 'name', $sort_order = 'ASC', $status_filter = '', $archived = 0, $project_filter = null, $private_only = false, $include_templates = true, $limit = 0, $offset = 0, $assignee_id = null, $deadline_range = null, $cursor = null, $overlap_range = null, $readable_group_boards = null ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve this existing public repository API.
		$normalized_deadline_range = null;
		if ( null !== $deadline_range ) {
			$normalized_deadline_range = self::normalize_deadline_range( $deadline_range );
			if ( false === $normalized_deadline_range || ! self::is_valid_deadline_range_actor( $user_id ) ) {
				return array();
			}
		}

        global $wpdb;

        $prefix            = DatabaseContext::getDbPrefix();
        $tasks_table       = $prefix . 'tasks';
        $assignments_table = $prefix . 'assignments';
        $categories_table  = $prefix . 'categories';
        $projects_table    = $prefix . 'projects';
        $sql               = $wpdb->prepare(
            "SELECT t.*, c.name as category_name, p.name as project_name,
             parent.name as parent_task_name,
             parent.status as parent_task_status
             FROM {$tasks_table} t
             LEFT JOIN {$categories_table} c ON t.category_id = c.id AND c.board_name = t.board_name
             LEFT JOIN {$projects_table} p ON t.project_id = p.id AND p.board_name = t.board_name
             LEFT JOIN {$tasks_table} parent ON t.parent_task_id = parent.id
             WHERE (
                 EXISTS (
                     SELECT 1
                     FROM {$assignments_table} user_assignment
                     WHERE user_assignment.task_id = t.id
                       AND user_assignment.user_id = %d
                 )
                 OR t.creator_id = %d
             )
             AND t.archived = %d",
            $user_id,
            $user_id,
            $archived
        );

		// Inbox is a separate personal workflow surface. Items remain normal tasks,
		// but open ones do not duplicate themselves in the ordinary actionable Tasks
		// view. Completed inbox items stay findable. Custom statuses keep tasks open;
		// only the done key completes work.
		$sql .= " AND (t.inbox_state IS NULL OR t.status = 'done')";

		if ( null !== $readable_group_boards ) {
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

			$group_allowed = "SUBSTR(LOWER(t.board_name), 1, 6) <> 'group_'";
			$deleted_group = GroupBoardAccess::deleted_group_board_sql( 't.board_name' );
			if ( '' !== $deleted_group ) {
				$group_allowed = "({$group_allowed} OR {$deleted_group})";
			}
			if ( ! empty( $readable_group_boards ) ) {
				$group_allowed .= ' OR t.board_name IN (' . implode( ', ', array_fill( 0, count( $readable_group_boards ), '%s' ) ) . ')';
				$sql           .= $wpdb->prepare( ' AND (' . $group_allowed . ')', ...$readable_group_boards ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Predicate is built from fixed SQL and bound board names.
			} else {
				$sql .= ' AND (' . $group_allowed . ')';
			}
		}

        if ( null !== $assignee_id ) {
            $sql .= $wpdb->prepare(
                " AND EXISTS (
                    SELECT 1 FROM {$assignments_table} assignee_filter
                    WHERE assignee_filter.task_id = t.id
                      AND assignee_filter.user_id = %d
                      AND (assignee_filter.role = 'assignee' OR assignee_filter.role IS NULL)
                )",
                (int) $assignee_id
            );
        }

        if ( ! $include_templates ) {
            $sql .= ' AND t.is_recurring = 0 AND t.recurrence_series_id IS NULL';
        }

        if ( $private_only ) {
            $sql .= $wpdb->prepare( ' AND t.board_name = %s', 'user_' . $user_id );
        }

        if ( ! empty( $search ) ) {
            $search_term = '%' . $wpdb->esc_like( $search ) . '%';
            $sql        .= $wpdb->prepare( ' AND (t.name LIKE %s OR t.description LIKE %s)', $search_term, $search_term );
        }

        if ( ! empty( $status_filter ) ) {
            if ( 'pending_in-progress' === $status_filter ) {
                $sql .= " AND t.status IN ('pending', 'in-progress')";
            } elseif ( 'open' === $status_filter ) {
                $sql .= " AND t.status <> 'done'";
            } elseif ( in_array( $status_filter, array( 'missed_deadline', 'missed-deadline' ), true ) ) {
                $sql .= $wpdb->prepare( " AND t.status <> 'done' AND t.deadline IS NOT NULL AND t.deadline < %s", wp_date( 'Y-m-d' ) );
            } else {
                $sql .= $wpdb->prepare( ' AND t.status = %s', $status_filter );
            }
        }

        if ( null !== $project_filter ) {
            if ( is_numeric( $project_filter ) && $project_filter > 0 ) {
                $sql .= $wpdb->prepare( ' AND t.project_id = %d', $project_filter );
            } elseif ( 'none' === $project_filter ) {
                $sql .= ' AND (t.project_id IS NULL OR t.project_id = 0)';
            }
        }

		if ( null !== $normalized_deadline_range ) {
			$sql .= $wpdb->prepare( ' AND t.deadline >= %s AND t.deadline < %s', $normalized_deadline_range['from'], $normalized_deadline_range['to'] );
		}

		$overlap_clause = $this->build_task_overlap_clause( $overlap_range );
		if ( null !== $overlap_clause ) {
			$sql .= $wpdb->prepare( $overlap_clause['sql'], ...$overlap_clause['params'] ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Clause is built from a fixed whitelist; every value is bound.
		}

		$cursor_clause = $this->build_task_cursor_clause( $sort_by, $sort_order, $cursor );
		if ( null !== $cursor_clause ) {
			$sql .= $wpdb->prepare( ' AND (' . $cursor_clause['where'] . ')', ...$cursor_clause['params'] ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Clause is built from a fixed whitelist; every value is bound.
		}

        $allowed_sort_columns = array( 'name', 'priority', 'deadline', 'status', 'project_name', 'created_at' );

		if ( null !== $cursor_clause ) {
			$sql .= ' ORDER BY ' . $cursor_clause['order'];
			if ( $limit > 0 ) {
				$sql .= $wpdb->prepare( ' LIMIT %d', min( 501, max( 1, (int) $limit ) ) );
			}
		} elseif ( in_array( $sort_by, $allowed_sort_columns, true ) ) {
            $order = 'DESC' === strtoupper( $sort_order ) ? 'DESC' : 'ASC';
            if ( 'project_name' === $sort_by ) {
                $sql .= " ORDER BY (p.name IS NULL OR p.name = '') ASC, p.name {$order}, t.name ASC, t.id ASC";
            } else {
                $sql .= " ORDER BY t.{$sort_by} {$order}, t.id {$order}";
            }
        } else {
            $sql .= ' ORDER BY t.name ASC, t.id ASC';
        }

		if ( null === $cursor_clause && $limit > 0 ) {
            $sql .= $wpdb->prepare( ' LIMIT %d OFFSET %d', min( 501, max( 1, (int) $limit ) ), max( 0, (int) $offset ) );
        }

        $results = $wpdb->get_results( $sql );

        $this->hydrateTaskCollection( $results );

        foreach ( $results as $task ) {
            $task->creator_id = $task->creator_id ? (int) $task->creator_id : 0;
        }

        return $results;
    }

	/**
	 * Open active tasks assigned to one person on a board, capped for a notice.
	 *
	 * @param string $board_name Board name.
	 * @param int    $user_id    Assignee user ID.
	 * @param int    $limit      Maximum rows.
	 * @return array<int,object>
	 */
	public function findOpenAssignedTasksOnBoard( $board_name, $user_id, $limit = 20 ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing camelCase repository API.
		global $wpdb;
		$prefix            = DatabaseContext::getDbPrefix();
		$tasks_table       = $prefix . 'tasks';
		$assignments_table = $prefix . 'assignments';
		$limit             = max( 1, min( 100, (int) $limit ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom-table lookup with a bounded read and bound values.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id, t.name
				 FROM {$tasks_table} t
				 INNER JOIN {$assignments_table} a ON a.task_id = t.id
				 WHERE t.board_name = %s
				   AND a.user_id = %d
				   AND (a.role = 'assignee' OR a.role IS NULL)
				   AND t.status <> 'done'
				   AND t.archived = 0
				 GROUP BY t.id, t.name
				 ORDER BY t.name ASC, t.id ASC
				 LIMIT %d",
				(string) $board_name,
				(int) $user_id,
				$limit
			)
		);
		// phpcs:enable
		return array_values( array_filter( (array) $rows, 'is_object' ) );
	}

	/**
	 * Count all open active tasks assigned to one person on a board.
	 *
	 * @param string $board_name Board name.
	 * @param int    $user_id    Assignee user ID.
	 * @return int
	 */
	public function countOpenAssignedTasksOnBoard( $board_name, $user_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing camelCase repository API.
		global $wpdb;
		$prefix            = DatabaseContext::getDbPrefix();
		$tasks_table       = $prefix . 'tasks';
		$assignments_table = $prefix . 'assignments';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom-table count with bound values.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT t.id)
				 FROM {$tasks_table} t
				 INNER JOIN {$assignments_table} a ON a.task_id = t.id
				 WHERE t.board_name = %s
				   AND a.user_id = %d
				   AND (a.role = 'assignee' OR a.role IS NULL)
				   AND t.status <> 'done'
				   AND t.archived = 0",
				(string) $board_name,
				(int) $user_id
			)
		);
		// phpcs:enable
		return $count;
	}

	/**
	 * Normalize and strictly validate a calendar deadline window.
	 *
	 * @param mixed $deadline_range Candidate half-open range.
	 * @return array{from:string,to:string}|false
	 */
	private static function normalize_deadline_range( $deadline_range ) {
		if ( ! is_array( $deadline_range ) || 2 !== count( $deadline_range ) || ! array_key_exists( 'from', $deadline_range ) || ! array_key_exists( 'to', $deadline_range ) ) {
			return false;
		}

		$from = $deadline_range['from'];
		$to   = $deadline_range['to'];
		if ( ! is_string( $from ) || ! is_string( $to ) || ! self::is_calendar_date( $from ) || ! self::is_calendar_date( $to ) || $from >= $to ) {
			return false;
		}

		return array(
			'from' => $from,
			'to'   => $to,
		);
	}

	/**
	 * Check a canonical YYYY-MM-DD date without accepting parser normalization.
	 *
	 * @param mixed $date Candidate date.
	 * @return bool
	 */
	private static function is_calendar_date( $date ) {
		if ( ! is_string( $date ) || ! preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date ) ) {
			return false;
		}

		return checkdate( (int) substr( $date, 5, 2 ), (int) substr( $date, 8, 2 ), (int) substr( $date, 0, 4 ) );
	}

	/**
	 * Check that a ranged query has a positive integer actor ID.
	 *
	 * @param mixed $user_id Candidate actor ID.
	 * @return bool
	 */
	private static function is_valid_deadline_range_actor( $user_id ) {
		if ( is_int( $user_id ) ) {
			return $user_id > 0;
		}

		if ( ! is_string( $user_id ) || 1 !== preg_match( '/\A[0-9]+\z/', $user_id ) ) {
			return false;
		}

		$normalized_user_id = ltrim( $user_id, '0' );
		if ( '' === $normalized_user_id ) {
			return false;
		}

		$maximum_user_id = (string) PHP_INT_MAX;
		return strlen( $normalized_user_id ) < strlen( $maximum_user_id )
			|| ( strlen( $normalized_user_id ) === strlen( $maximum_user_id ) && strcmp( $normalized_user_id, $maximum_user_id ) <= 0 );
	}

    /**
     * Find tasks readable through either an approved board or direct participation.
     * A null board list is an administrator query and intentionally has no access
     * predicate; an empty list still permits only direct participation.
	 *
	 * @param mixed $user_id Actor whose tasks are listed.
	 * @param mixed $readable_board_names Approved board names, or null for administrators.
	 * @param mixed $search Search term.
	 * @param mixed $sort_by Sort field.
	 * @param mixed $sort_order Sort direction.
	 * @param mixed $status_filter Status filter.
	 * @param mixed $archived Archive filter.
	 * @param mixed $project_filter Project filter.
	 * @param mixed $include_templates Whether to include template tasks.
	 * @param mixed $task_type_filter Task type filter.
	 * @param mixed $assigned_to_me Whether to restrict to tasks assigned to the actor.
	 * @param mixed $limit Maximum tasks to return.
	 * @param mixed $offset Number of tasks to skip.
	 * @param mixed $assignee_id Optional assignee filter.
	 * @param mixed $cursor Optional decoded cursor paging shape.
	 * @param mixed $overlap_range Optional from/to date overlap range.
     */
	public function findVisibleForUser( $user_id, $readable_board_names, $search = '', $sort_by = 'name', $sort_order = 'ASC', $status_filter = '', $archived = null, $project_filter = null, $include_templates = true, $task_type_filter = '', $assigned_to_me = false, $limit = 0, $offset = 0, $assignee_id = null, $cursor = null, $overlap_range = null ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,Squiz.Commenting.FunctionComment.Missing -- Preserve the existing camelCase repository API without a docblock.
        global $wpdb;

        $prefix            = DatabaseContext::getDbPrefix();
        $tasks_table       = $prefix . 'tasks';
        $assignments_table = $prefix . 'assignments';
        $users_table       = $wpdb->users;
        $categories_table  = $prefix . 'categories';
        $projects_table    = $prefix . 'projects';
        $sql_select        = "SELECT t.*, c.name as category_name, p.name as project_name,
             parent.name as parent_task_name,
             parent.status as parent_task_status,
             follow_source.name as follow_up_of_task_name
             FROM {$tasks_table} t
             LEFT JOIN {$categories_table} c ON t.category_id = c.id AND c.board_name = t.board_name
             LEFT JOIN {$projects_table} p ON t.project_id = p.id AND p.board_name = t.board_name
             LEFT JOIN {$tasks_table} parent ON t.parent_task_id = parent.id
             LEFT JOIN {$tasks_table} follow_source ON t.follow_up_of_task_id = follow_source.id";
        $sql_where         = ' WHERE 1 = 1';
        $params            = array();
        $user_id           = (int) $user_id;

        if ( null !== $archived ) {
            $sql_where .= ' AND t.archived = %d';
            $params[] = (int) $archived;
        }

        if ( null !== $readable_board_names ) {
            $readable_board_names = array_values( array_unique( array_filter( array_map( 'sanitize_key', (array) $readable_board_names ) ) ) );
			// Direct participation shortcuts apply to group boards only while
			// the board is readable, except tasks on a deleted group's board
			// where the shortcut survives (D24, P04-05).
			$participation_board = "SUBSTR(LOWER(t.board_name), 1, 6) <> 'group_'";
			$deleted_group       = GroupBoardAccess::deleted_group_board_sql( 't.board_name' );
			if ( '' !== $deleted_group ) {
				$participation_board = "({$participation_board} OR {$deleted_group})";
			}
			$visibility_clauses = array(
				"((t.creator_id = %d OR EXISTS (SELECT 1 FROM {$assignments_table} visibility_assignment WHERE visibility_assignment.task_id = t.id AND visibility_assignment.user_id = %d)) AND {$participation_board})",
			);

			$visibility_params = array( $user_id, $user_id );

            if ( ! empty( $readable_board_names ) ) {
                $visibility_clauses[] = 't.board_name IN (' . implode( ', ', array_fill( 0, count( $readable_board_names ), '%s' ) ) . ')';
                $visibility_params = array_merge( $visibility_params, $readable_board_names );
            }

            $sql_where .= ' AND (' . implode( ' OR ', $visibility_clauses ) . ')';
            $params = array_merge( $params, $visibility_params );
        }

        if ( $assigned_to_me ) {
            $sql_where .= " AND EXISTS (
                SELECT 1 FROM {$assignments_table} assigned_to_actor
                WHERE assigned_to_actor.task_id = t.id
                  AND assigned_to_actor.user_id = %d
                  AND (assigned_to_actor.role = 'assignee' OR assigned_to_actor.role IS NULL)
            )";
            $params[] = $user_id;
        }

        if ( null !== $assignee_id ) {
            $sql_where .= " AND EXISTS (
                SELECT 1 FROM {$assignments_table} assignee_filter
                WHERE assignee_filter.task_id = t.id
                  AND assignee_filter.user_id = %d
                  AND (assignee_filter.role = 'assignee' OR assignee_filter.role IS NULL)
            )";
            $params[] = (int) $assignee_id;
        }

        if ( ! $include_templates ) {
            $sql_where .= ' AND t.is_recurring = 0 AND t.recurrence_series_id IS NULL';
        }

        if ( ! empty( $task_type_filter ) ) {
            $sql_where .= ' AND t.task_type = %s';
            $params[] = $task_type_filter;
        }

        if ( ! empty( $search ) ) {
            $search_term = '%' . $wpdb->esc_like( $search ) . '%';
            $sql_where .= " AND (
                t.name LIKE %s
                OR t.description LIKE %s
                OR EXISTS (
                    SELECT 1
                    FROM {$assignments_table} search_assignment
                    INNER JOIN {$users_table} search_user ON search_user.ID = search_assignment.user_id
                    WHERE search_assignment.task_id = t.id
                      AND search_user.display_name LIKE %s
                )
            )";
            $params[] = $search_term;
            $params[] = $search_term;
            $params[] = $search_term;
        }

        if ( ! empty( $status_filter ) ) {
            if ( 'pending_in-progress' === $status_filter ) {
                $sql_where .= " AND t.status IN ('pending', 'in-progress')";
            } elseif ( 'open' === $status_filter ) {
                $sql_where .= " AND t.status <> 'done'";
            } elseif ( in_array( $status_filter, array( 'missed_deadline', 'missed-deadline' ), true ) ) {
                $sql_where .= " AND t.status <> 'done' AND t.deadline IS NOT NULL AND t.deadline < %s";
                $params[] = wp_date( 'Y-m-d' );
            } else {
                $sql_where .= ' AND t.status = %s';
                $params[] = $status_filter;
            }
        }

        if ( null !== $project_filter ) {
            if ( is_numeric( $project_filter ) && $project_filter > 0 ) {
                $sql_where .= ' AND t.project_id = %d';
                $params[] = $project_filter;
            } elseif ( 'none' === $project_filter ) {
                $sql_where .= ' AND (t.project_id IS NULL OR t.project_id = 0)';
            }
        }

		$overlap_clause = $this->build_task_overlap_clause( $overlap_range );
		if ( null !== $overlap_clause ) {
			$sql_where .= $overlap_clause['sql'];
			$params     = array_merge( $params, $overlap_clause['params'] );
		}

		$cursor_clause = $this->build_task_cursor_clause( $sort_by, $sort_order, $cursor );
		if ( null !== $cursor_clause ) {
			$sql_where .= ' AND (' . $cursor_clause['where'] . ')';
			$params     = array_merge( $params, $cursor_clause['params'] );
		}

        $allowed_sort_columns = array( 'name', 'priority', 'deadline', 'status', 'assigned_user_names', 'category_name', 'project_name', 'created_at' );

		if ( null !== $cursor_clause ) {
			$sql_order = ' ORDER BY ' . $cursor_clause['order'];
			if ( $limit > 0 ) {
				$sql_order .= ' LIMIT %d';
				$params[]   = min( 501, max( 1, (int) $limit ) );
			}
		} elseif ( in_array( $sort_by, $allowed_sort_columns, true ) ) {
            $order = 'DESC' === strtoupper( $sort_order ) ? 'DESC' : 'ASC';

            if ( 'assigned_user_names' === $sort_by ) {
                $sql_order = " ORDER BY (
                    SELECT MIN(sort_user.display_name)
                    FROM {$assignments_table} sort_assignment
                    INNER JOIN {$users_table} sort_user ON sort_user.ID = sort_assignment.user_id
                    WHERE sort_assignment.task_id = t.id
                      AND (sort_assignment.role = 'assignee' OR sort_assignment.role IS NULL)
                ) {$order}, t.id {$order}";
            } elseif ( 'category_name' === $sort_by ) {
                $sql_order = " ORDER BY c.name {$order}, t.id {$order}";
            } elseif ( 'project_name' === $sort_by ) {
                $sql_order = " ORDER BY (p.name IS NULL OR p.name = '') ASC, p.name {$order}, t.name ASC, t.id ASC";
            } else {
                $sql_order = " ORDER BY t.{$sort_by} {$order}, t.id {$order}";
            }
        } else {
            $sql_order = ' ORDER BY t.name ASC, t.id ASC';
        }

		if ( null === $cursor_clause && $limit > 0 ) {
            $sql_order .= ' LIMIT %d OFFSET %d';
            $params[] = min( 501, max( 1, (int) $limit ) );
            $params[] = max( 0, (int) $offset );
        }

        $results = $wpdb->get_results( $wpdb->prepare( $sql_select . $sql_where . $sql_order, ...$params ) );
        $this->hydrateTaskCollection( $results );

        foreach ( $results as $task ) {
            $task->creator_id = $task->creator_id ? (int) $task->creator_id : 0;
        }

        return $results;
    }

	public function findPotentialParentTasks( $board_name, $current_task_id = 0, $search = '', $limit = 0, $include_task_id = 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,Squiz.Commenting.FunctionComment.Missing -- Preserve the existing camelCase repository API without a docblock.
		$excluded_ids = array();
		if ( (int) $current_task_id > 0 ) {
			$excluded_ids = $this->excludedDescendantIds( (int) $current_task_id, $this->findParentGraphForBoard( $board_name ) );
		}

		return $this->searchPotentialParentTasks( $board_name, (string) $search, $excluded_ids, (int) $limit, (int) $include_task_id );
	}

	/**
	 * Search eligible parent tasks on the server in bounded chunks.
	 *
	 * @param string         $board_name Board scope.
	 * @param string         $search Name fragment, or empty for every eligible task.
	 * @param array<int,int> $excluded_task_ids Current task and its descendants.
	 * @param int            $limit Maximum rows to return, or 0 for every match.
	 * @param int            $include_task_id Task to prepend when eligible, for example the selected parent.
	 * @return array<int,object>
	 */
	public function searchPotentialParentTasks( $board_name, $search = '', $excluded_task_ids = array(), $limit = 0, $include_task_id = 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing camelCase repository API.
		global $wpdb;

		$tasks_table = DatabaseContext::getDbPrefix() . 'tasks';
		$excluded    = array();
		foreach ( (array) $excluded_task_ids as $excluded_id ) {
			$excluded_id = (int) $excluded_id;
			if ( $excluded_id > 0 ) {
				$excluded[ $excluded_id ] = true;
			}
		}
		$limit   = max( 0, (int) $limit );
		$chunk   = $limit > 0 ? max( 20, min( 100, $limit ) ) : 500;
		$results = array();
		$offset  = 0;

		while ( true ) {
			$sql    = "SELECT id, name, status, parent_task_id FROM {$tasks_table} WHERE board_name = %s AND archived = 0";
			$params = array( $board_name );
			if ( '' !== (string) $search ) {
				$sql     .= ' AND name LIKE %s';
				$params[] = '%' . $wpdb->esc_like( (string) $search ) . '%';
			}
			$sql     .= ' ORDER BY name ASC, id ASC LIMIT %d OFFSET %d';
			$params[] = $chunk;
			$params[] = $offset;
			$rows     = $wpdb->get_results( $wpdb->prepare( $sql, ...$params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Table identifier comes from the internal database prefix; every value is bound.
			if ( empty( $rows ) ) {
				break;
			}
			foreach ( $rows as $row ) {
				if ( isset( $excluded[ (int) $row->id ] ) ) {
					continue;
				}
				$results[] = $row;
				if ( $limit > 0 && count( $results ) >= $limit ) {
					break 2;
				}
			}
			if ( count( $rows ) < $chunk ) {
				break;
			}
			$offset += $chunk;
        }

		$include_task_id = (int) $include_task_id;
		if ( $include_task_id > 0 && ! isset( $excluded[ $include_task_id ] ) ) {
			$already_present = false;
			foreach ( $results as $row ) {
				if ( (int) $row->id === $include_task_id ) {
					$already_present = true;
					break;
				}
			}
			if ( ! $already_present ) {
				$included = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom-table lookup with bound values.
					$wpdb->prepare(
						"SELECT id, name, status, parent_task_id FROM {$tasks_table} WHERE id = %d AND board_name = %s AND archived = 0", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table identifier comes from the internal database prefix; every value is bound.
						$include_task_id,
						$board_name
					)
				);
				if ( $included ) {
					array_unshift( $results, $included );
				}
			}
		}

		return $results;
	}

	/**
	 * Return a task and its descendant IDs from a parent-to-children graph.
	 *
	 * @param int                       $current_task_id Root task to exclude.
	 * @param array<int,array<int,int>> $graph Parent ID to child IDs.
	 * @return array<int,int>
	 */
	public function excludedDescendantIds( $current_task_id, $graph = array() ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Match the camelCase repository API.
		$excluded = array( (int) $current_task_id => true );
		$queue    = array( (int) $current_task_id );

		for ( $index = 0; isset( $queue[ $index ] ); $index++ ) {
			foreach ( $graph[ $queue[ $index ] ] ?? array() as $child_id ) {
				$child_id = (int) $child_id;
				if ( $child_id <= 0 || isset( $excluded[ $child_id ] ) ) {
					continue;
				}
				$excluded[ $child_id ] = true;
				$queue[]               = $child_id;
            }
        }

		return array_map( 'intval', array_keys( $excluded ) );
	}

	/**
	 * Build a validated half-open task overlap range clause.
	 *
	 * @param mixed $overlap_range Array with from and to YYYY-MM-DD dates, or null.
	 * @return array{sql:string,params:array<int,string>}|null
	 */
	private function build_task_overlap_clause( $overlap_range ) {
		if ( ! is_array( $overlap_range ) || ! isset( $overlap_range['from'], $overlap_range['to'] ) ) {
			return null;
		}
		$from = (string) $overlap_range['from'];
		$to   = (string) $overlap_range['to'];
		if ( ! self::is_calendar_date( $from ) || ! self::is_calendar_date( $to ) || $from > $to ) {
			return null;
		}

		return array(
			'sql'    => ' AND (t.start_date IS NOT NULL OR t.deadline IS NOT NULL) AND COALESCE(t.start_date, t.deadline) <= %s AND COALESCE(t.deadline, t.start_date) >= %s',
			'params' => array( $to, $from ),
		);
	}

	/**
	 * Build a keyset (cursor) clause for the simple and derived task sorts.
	 *
	 * The cursor is the decoded handler shape: array with s (sort field),
	 * o (ASC or DESC), k (sort key values, null for SQL NULL), and id.
	 *
	 * @param string $sort_by Requested sort field.
	 * @param string $sort_order Requested direction.
	 * @param mixed  $cursor Decoded cursor, or null for offset paging.
	 * @return array{where:string,params:array<int,mixed>,order:string}|null
	 */
	private function build_task_cursor_clause( $sort_by, $sort_order, $cursor ) {
		if ( ! is_array( $cursor ) || ! isset( $cursor['s'], $cursor['o'], $cursor['k'], $cursor['id'] ) ) {
			return null;
		}
		if ( (string) $cursor['s'] !== (string) $sort_by || strtoupper( (string) $cursor['o'] ) !== ( 'DESC' === strtoupper( (string) $sort_order ) ? 'DESC' : 'ASC' ) ) {
			return null;
		}
		$direction = 'DESC' === strtoupper( (string) $sort_order ) ? 'DESC' : 'ASC';
		$id        = (int) $cursor['id'];
		$keys      = $cursor['k'];
		if ( $id <= 0 || ! is_array( $keys ) ) {
			return null;
		}

		$prefix            = DatabaseContext::getDbPrefix();
		$assignments_table = $prefix . 'assignments';
		global $wpdb;
		$users_table = $wpdb->users;

		switch ( (string) $sort_by ) {
			case 'name':
				if ( 1 !== count( $keys ) ) {
					return null;
                }
				$specs = array(
					array( "COALESCE(t.name, '')", $direction, null === $keys[0] ? '' : (string) $keys[0], '%s' ),
					array( 't.id', $direction, $id, '%d' ),
				);
				break;
			case 'status':
				if ( 1 !== count( $keys ) ) {
					return null;
				}
				$specs = array(
					array( "COALESCE(t.status, '')", $direction, null === $keys[0] ? '' : (string) $keys[0], '%s' ),
					array( 't.id', $direction, $id, '%d' ),
				);
				break;
			case 'priority':
				if ( 1 !== count( $keys ) ) {
					return null;
				}
				$specs = array(
					array( 'COALESCE(t.priority, 0)', $direction, null === $keys[0] ? 0 : (int) $keys[0], '%d' ),
					array( 't.id', $direction, $id, '%d' ),
				);
				break;
			case 'deadline':
				if ( 1 !== count( $keys ) ) {
					return null;
				}
				$specs = array(
					array( "COALESCE(t.deadline, '0000-00-00')", $direction, null === $keys[0] ? '0000-00-00' : (string) $keys[0], '%s' ),
					array( 't.id', $direction, $id, '%d' ),
				);
				break;
			case 'created_at':
				if ( 1 !== count( $keys ) ) {
					return null;
				}
				$specs = array(
					array( "COALESCE(t.created_at, '0000-00-00 00:00:00')", $direction, null === $keys[0] ? '0000-00-00 00:00:00' : (string) $keys[0], '%s' ),
					array( 't.id', $direction, $id, '%d' ),
				);
				break;
			case 'category_name':
				if ( 1 !== count( $keys ) ) {
					return null;
				}
				$specs = array(
					array( "COALESCE(c.name, '')", $direction, null === $keys[0] ? '' : (string) $keys[0], '%s' ),
					array( 't.id', $direction, $id, '%d' ),
				);
				break;
			case 'assigned_user_names':
				if ( 1 !== count( $keys ) ) {
					return null;
				}
				$assigned_expr = "(SELECT MIN(sort_user.display_name) FROM {$assignments_table} sort_assignment INNER JOIN {$users_table} sort_user ON sort_user.ID = sort_assignment.user_id WHERE sort_assignment.task_id = t.id AND (sort_assignment.role = 'assignee' OR sort_assignment.role IS NULL))";
				$specs         = array(
					array( "COALESCE({$assigned_expr}, '')", $direction, null === $keys[0] ? '' : (string) $keys[0], '%s' ),
					array( 't.id', $direction, $id, '%d' ),
				);
				break;
			case 'project_name':
				if ( 2 !== count( $keys ) ) {
					return null;
				}
				$project_key = null === $keys[0] ? '' : (string) $keys[0];
				$specs       = array(
					array( "(p.name IS NULL OR p.name = '')", 'ASC', '' === $project_key ? 1 : 0, '%d' ),
					array( "COALESCE(p.name, '')", $direction, $project_key, '%s' ),
					array( "COALESCE(t.name, '')", 'ASC', null === $keys[1] ? '' : (string) $keys[1], '%s' ),
					array( 't.id', 'ASC', $id, '%d' ),
				);
				break;
			default:
				return null;
		}

		$where_parts = array();
		$params      = array();
		$count       = count( $specs );
		for ( $i = 0; $i < $count; $i++ ) {
			$part = array();
			for ( $j = 0; $j < $i; $j++ ) {
				$part[]   = $specs[ $j ][0] . ' = ' . $specs[ $j ][3];
				$params[] = $specs[ $j ][2];
            }
			$operator      = 'DESC' === $specs[ $i ][1] ? '<' : '>';
			$part[]        = $specs[ $i ][0] . ' ' . $operator . ' ' . $specs[ $i ][3];
			$params[]      = $specs[ $i ][2];
			$where_parts[] = implode( ' AND ', $part );
        }

		$order_parts = array();
		foreach ( $specs as $spec ) {
			$order_parts[] = $spec[0] . ' ' . $spec[1];
		}

		return array(
			'where'  => implode( ' OR ', $where_parts ),
			'params' => $params,
			'order'  => implode( ', ', $order_parts ),
		);
    }

    private function hydrateTaskCollection( $tasks ) {
        global $wpdb;

        if ( empty( $tasks ) ) {
            return;
        }

        $this->refreshDependencies( $tasks );

        $task_ids = array_values( array_filter( array_map( 'absint', wp_list_pluck( $tasks, 'id' ) ) ) );

        if ( empty( $task_ids ) ) {
            return;
        }

        $task_ids_sql = implode( ',', $task_ids );
        $prefix = DatabaseContext::getDbPrefix();
        $assignments_table = $prefix . 'assignments';

        $assignment_rows = $wpdb->get_results(
            "SELECT task_id, user_id, role
             FROM {$assignments_table}
             WHERE task_id IN ({$task_ids_sql})
             ORDER BY task_id ASC, role ASC, user_id ASC"
        );
		( new TaskAssignmentHydrator() )->hydrate_collection( $tasks, (array) $assignment_rows );
    }

    /**
     * Refresh dependency projections on a collection of task objects.
     *
     * This intentionally mutates only the supplied objects.  TaskService uses
     * it on response clones so transient task caches retain their canonical
     * task objects while dependency status and edges stay current.
     *
     * @param array<int,object> $tasks Task objects to refresh.
     * @return array<int,object> The supplied task objects.
     */
    public function refreshDependencies( array $tasks ) {
        global $wpdb;

        $task_ids = array();

        foreach ( $tasks as $task ) {
            $task_id = absint( $task->id ?? 0 );
            if ( $task_id > 0 ) {
                $task_ids[] = $task_id;
            }

            $task->predecessors                = array();
            $task->predecessor_ids             = array();
			$task->successors                 = array();
			$task->successor_ids              = array();
            $task->blocking_predecessor_count = 0;
            $task->is_blocked                  = false;
			$task->provisional_start_date     = null;
			$task->provisional_deadline       = null;
        }

        $task_ids = array_values( array_unique( $task_ids ) );

        if ( empty( $task_ids ) ) {
            return $tasks;
        }

        $task_ids_sql = implode( ',', $task_ids );
        $prefix        = DatabaseContext::getDbPrefix();
        $tasks_table   = $prefix . 'tasks';
        $rel_table     = $prefix . 'task_relationships';
        $relationship_rows = $wpdb->get_results(
			"SELECT r.task_id, t.id, t.name, t.status, t.archived, t.deadline
             FROM {$rel_table} r
             INNER JOIN {$tasks_table} t ON r.predecessor_id = t.id
             WHERE r.task_id IN ({$task_ids_sql})
             ORDER BY r.task_id ASC, r.id ASC"
        );
        $relationships_by_task = array();

        foreach ( $relationship_rows as $relationship ) {
            $relationships_by_task[ (int) $relationship->task_id ][] = $relationship;
        }

		// The reverse edges: tasks waiting on each of these tasks. The
		// detail view lists them beside the tasks this one waits on.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Pandatask table names from the site prefix and an IN list of absint task ids, as in the predecessor query above.
		$successor_rows = $wpdb->get_results(
			"SELECT r.predecessor_id, t.id, t.name, t.status, t.archived
			 FROM {$rel_table} r
			 INNER JOIN {$tasks_table} t ON r.task_id = t.id
			 WHERE r.predecessor_id IN ({$task_ids_sql})
			 ORDER BY r.predecessor_id ASC, r.id ASC"
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$successors_by_predecessor = array();

		foreach ( (array) $successor_rows as $successor_row ) {
			$successors_by_predecessor[ (int) $successor_row->predecessor_id ][] = (object) array(
				'id'       => (int) $successor_row->id,
				'name'     => $successor_row->name,
				'status'   => $successor_row->status,
				'archived' => (int) $successor_row->archived,
			);
		}

        foreach ( $tasks as $task ) {
			$successor_is_blocking = 'done' !== (string) ( $task->status ?? '' ) && empty( $task->archived );
			$blocking_count        = 0;
			$latest_deadline       = null;
			$predecessors          = array();

            foreach ( $relationships_by_task[ (int) $task->id ] ?? array() as $relationship ) {
                $is_blocking = $successor_is_blocking
                    && 'done' !== (string) ( $relationship->status ?? '' )
                    && empty( $relationship->archived );

                $predecessor = (object) array(
                    'id'         => (int) $relationship->id,
                    'name'       => $relationship->name,
                    'status'     => $relationship->status,
                    'archived'   => (int) $relationship->archived,
                    'is_blocking' => $is_blocking,
                );
                $predecessors[] = $predecessor;

                if ( $is_blocking ) {
                    $blocking_count++;
					$predecessor_deadline = isset( $relationship->deadline ) ? substr( (string) $relationship->deadline, 0, 10 ) : '';
					if ( self::is_calendar_date( $predecessor_deadline ) && ( null === $latest_deadline || $predecessor_deadline > $latest_deadline ) ) {
						$latest_deadline = $predecessor_deadline;
					}
                }
            }

            $task->predecessors                = $predecessors;
            $task->predecessor_ids             = array_map( 'intval', wp_list_pluck( $predecessors, 'id' ) );
			$task->successors                 = $successors_by_predecessor[ (int) $task->id ] ?? array();
			$task->successor_ids              = array_map( 'intval', wp_list_pluck( $task->successors, 'id' ) );
            $task->blocking_predecessor_count = $blocking_count;
            $task->is_blocked                  = $blocking_count > 0;

			$own_start_date   = isset( $task->start_date ) ? trim( (string) $task->start_date ) : '';
			$own_deadline     = isset( $task->deadline ) ? trim( (string) $task->deadline ) : '';
			$has_own_start    = '' !== $own_start_date && '0000-00-00' !== $own_start_date;
			$has_own_deadline = '' !== $own_deadline && '0000-00-00' !== $own_deadline;

			if ( $blocking_count > 0 && ! $has_own_start && null !== $latest_deadline ) {
				$task->provisional_start_date = $latest_deadline;
				$duration_days                = (int) ( $task->deadline_days_after_start ?? 0 );

				if ( ! $has_own_deadline && $duration_days > 0 ) {
					try {
						$task->provisional_deadline = ( new \DateTimeImmutable( $latest_deadline ) )->add( new \DateInterval( 'P' . $duration_days . 'D' ) )->format( 'Y-m-d' );
					} catch ( \Exception $exception ) {
						unset( $exception );
						$task->provisional_deadline = null;
					}
				}
			}
        }

        return $tasks;
    }
}
