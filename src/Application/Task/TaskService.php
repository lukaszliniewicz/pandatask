<?php

namespace Pandatask\Application\Task;

use Pandatask\Application\Board\BoardService;
use Pandatask\Application\Comment\CommentService;
use Pandatask\Application\Security\BoardAccessPolicy;
use Pandatask\Application\Security\GroupBoardAccess;
use Pandatask\Application\Security\TaskAccessPolicy;
use Pandatask\Domain\Task\TaskChecklist;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Media\ProtectedAttachmentService;
use Pandatask\Infrastructure\Notifications\TaskBoardUrlResolver;
use Pandatask\Infrastructure\Persistence\TaskRepository;
use WP_Error;

require_once __DIR__ . '/../Security/GroupBoardAccess.php';

/**
 * Coordinates task reads and viewer-specific projections.
 *
 * @package Pandatask
 */
final class TaskService implements TaskAuthorizationReader {

    private $repository;

    private $board_service;

    private $comment_service;

    private $mutation_service;

    private $board_access_policy;

    private $task_access_policy;

    private $status_service;

    /** @var array<string,array<string,array>|null> */
    private $status_definition_cache = array();

    /** @var array<int,object|null>|null */
    private $authorization_records;

    public function __construct( $repository = null, $board_service = null, $comment_service = null, $mutation_service = null, $board_access_policy = null, $task_access_policy = null, $status_service = null ) {
        $this->repository       = $repository ?: new TaskRepository();
        $this->board_service    = $board_service ?: new BoardService();
        $this->comment_service  = $comment_service ?: new CommentService();
        $this->mutation_service = $mutation_service ?: new TaskMutationService();
        $this->board_access_policy = $board_access_policy ?: new BoardAccessPolicy();
        $this->task_access_policy = $task_access_policy;
        $this->status_service      = $status_service ?: new TaskStatusService();
        $this->authorization_records = null;
    }

    public function isTaskBlocked( $task_id ) {
        return $this->repository->isBlocked( $task_id );
    }

    public function createTask( $data ) {
        return $this->mutation_service->createTask( $data );
    }

    public function updateTask( $task_id, $data, $change_comment = '', $actor_id = null ) {
        $actor_id = null === $actor_id ? get_current_user_id() : (int) $actor_id;

        return $this->mutation_service->updateTask( $task_id, $data, $change_comment, $actor_id );
    }

    public function completeTask( $task_id, array $completion, $change_comment = '', $actor_id = null ) {
        $actor_id = null === $actor_id ? get_current_user_id() : (int) $actor_id;

        return $this->mutation_service->completeTask( $task_id, $completion, $change_comment, $actor_id );
    }

    public function reopenTask( $task_id, $status, $reason, $actor_id = null ) {
        $actor_id = null === $actor_id ? get_current_user_id() : (int) $actor_id;
        $status = sanitize_key( $status );
        $reason = sanitize_textarea_field( $reason );

        $task = $this->getTaskForAuthorization( (int) $task_id );
        if ( ! $task ) {
            return new \WP_Error( 'rest_task_not_found', __( 'Task not found.', 'pandatask' ), array( 'status' => 404 ) );
        }
        $definition = $this->status_service->getDefinition( $task->board_name, $status );
        if ( ! $definition || ! $definition['is_active'] || 'done' === $status ) {
            return new \WP_Error( 'rest_invalid_param', __( 'A reopened task must use an active non-done status on its board.', 'pandatask' ), array( 'status' => 422 ) );
        }
        if ( '' === $reason ) {
            return new \WP_Error( 'pandatask_reopen_reason_required', __( 'Explain why the completed task is being reopened.', 'pandatask' ), array( 'status' => 422 ) );
        }

        return $this->mutation_service->updateTask(
            (int) $task_id,
            array( 'status' => $status ),
            $reason,
            $actor_id,
            null,
            'reopen'
        );
    }

    public function deleteTask( $task_id, $delete_scope = null ) {
        return $this->mutation_service->deleteTask( (int) $task_id, $delete_scope );
    }

	/**
	 * Delete one task as the system during account deletion (D19).
	 *
	 * @param int $task_id Task to delete.
	 * @return bool|WP_Error Result of the mutation service deletion.
	 */
	public function deleteTaskForAccountDeletion( $task_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		return $this->mutation_service->deleteTaskForAccountDeletion( (int) $task_id );
	}

	public function getTasks( $board_name, $search = '', $sort_by = 'name', $sort_order = 'ASC', $status_filter = '', $date_filter = '', $start_date = '', $end_date = '', $archived = 0, $project_filter = null, $include_templates = true, $task_type_filter = '', $user_id = null, $limit = 0, $offset = 0, $inbox_filter = null, $assignee_id = null, $cursor = null, $overlap_range = null ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,Squiz.Commenting.FunctionComment.Missing -- Preserve the existing camelCase service API without a docblock.
		$version     = DatabaseContext::getBoardCacheVersion( $board_name, 'tasks' );
		$cache_args  = func_get_args();
		$cache_count = count( $cache_args );
		for ( $cache_index = $cache_count - 1; $cache_index >= 17 && null === $cache_args[ $cache_index ]; $cache_index-- ) {
			unset( $cache_args[ $cache_index ] );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Preserve the existing argument-keyed transient format.
		$args_key      = md5( serialize( $cache_args ) );
        $transient_key = "pandat69_tasks_{$board_name}_{$version}_{$args_key}";
        $cached_tasks  = get_transient( $transient_key );

        if ( false !== $cached_tasks ) {
            return $this->decorateWorkspaceTasksForViewer( $cached_tasks );
        }

		$repository_args = array( $board_name, $search, $sort_by, $sort_order, $status_filter, $date_filter, $start_date, $end_date, $archived, $project_filter, $include_templates, $task_type_filter, $user_id, $limit, $offset, $inbox_filter, $assignee_id );
		if ( null !== $cursor || null !== $overlap_range ) {
			$repository_args[] = $cursor;
			if ( null !== $overlap_range ) {
				$repository_args[] = $overlap_range;
			}
		}
		$tasks = $this->repository->findForBoard( ...$repository_args );
        set_transient( $transient_key, $tasks, HOUR_IN_SECONDS );

        return $this->decorateWorkspaceTasksForViewer( $tasks );
    }

    public function getTask( $task_id ) {
        $transient_key = DatabaseContext::getTaskCacheKey( $task_id );
        $cached_task   = get_transient( $transient_key );

        if ( false !== $cached_task ) {
            return $this->decorateTaskForViewer( $cached_task );
        }

        $task = $this->repository->findById( $task_id );

        if ( ! $task ) {
            return $task;
        }

        $task->description        = $task->description ?? '';

        set_transient( $transient_key, $task, 12 * HOUR_IN_SECONDS );

        return $this->decorateTaskForViewer( $task );
    }

	/**
	 * Open work still attached to a task, for the completion dialog (I-09).
	 *
	 * Completing stays permissive: this only describes what is open so
	 * the dialog can list it. Subtasks the viewer cannot read are left
	 * out of both the list and the count, as predecessors are, so no
	 * unreadable name leaks. The route permission callback has already
	 * required read access to the task itself.
	 *
	 * @param int      $task_id Task identifier.
	 * @param int|null $viewer_id Viewer identifier, or null for the current user.
	 * @return array<string,mixed>|WP_Error
	 */
	public function getCompletionOpenWork( $task_id, $viewer_id = null ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing camelCase service API.
		$task_id = (int) $task_id;
		if ( $task_id <= 0 ) {
			return new WP_Error(
				'rest_invalid_param',
				__( 'Task id must be a positive integer.', 'pandatask' ),
				array(
					'status' => 422,
					'param'  => 'id',
				)
			);
		}

		$task = $this->repository->findById( $task_id );
		if ( ! $task ) {
			return new WP_Error(
				'rest_task_not_found',
				__( 'Task not found.', 'pandatask' ),
				array( 'status' => 404 )
			);
		}

		try {
			$fields = TaskChecklist::fields( $task );
		} catch ( \Throwable $exception ) {
			unset( $exception );
			return new WP_Error(
				'pandatask_completion_open_work_storage_error',
				__( 'The stored task checklist is invalid.', 'pandatask' ),
				array( 'status' => 500 )
			);
		}

		$unchecked = array();
		foreach ( (array) ( $fields['checklist'] ?? array() ) as $item ) {
			if ( empty( $item['checked'] ) ) {
				$unchecked[] = array(
					'id'   => (string) $item['id'],
					'text' => (string) $item['text'],
				);
			}
		}

		$viewer_id     = null === $viewer_id ? get_current_user_id() : (int) $viewer_id;
		$subtask_rows  = method_exists( $this->repository, 'findOpenSubtasks' )
			? $this->repository->findOpenSubtasks( $task_id )
			: array();
		$open_subtasks = $this->visibleCompletionSubtasks( (array) $subtask_rows, $viewer_id );

		return array(
			'open_subtasks'             => $open_subtasks,
			'open_subtask_count'        => count( $open_subtasks ),
			'unchecked_checklist_items' => $unchecked,
			'unchecked_checklist_count' => count( $unchecked ),
		);
	}

	/**
	 * Keep only the open subtasks the viewer can read.
	 *
	 * Authorization records are loaded in one batch and temporarily
	 * served through getTaskForAuthorization(), as
	 * decoratePredecessorsForViewer() does, so the policy keeps its
	 * complete semantics without a query per subtask.
	 *
	 * @param array<int,mixed> $subtask_rows Rows with id, name and status.
	 * @param int              $viewer_id Viewer identifier.
	 * @return array<int,array{id:int,name:string,status:string}>
	 */
	private function visibleCompletionSubtasks( $subtask_rows, $viewer_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the existing camelCase service API.
		$subtasks = array();
		foreach ( $subtask_rows as $row ) {
			$row_object = is_object( $row ) ? $row : (object) $row;
			$subtask_id = (int) ( $row_object->id ?? 0 );
			if ( $subtask_id <= 0 ) {
				continue;
			}
			$subtasks[] = array(
				'id'     => $subtask_id,
				'name'   => (string) ( $row_object->name ?? '' ),
				'status' => sanitize_key( (string) ( $row_object->status ?? '' ) ),
			);
		}
		if ( empty( $subtasks ) ) {
			return array();
		}

		$records = array();
		foreach ( $subtasks as $subtask ) {
			$records[ $subtask['id'] ] = null;
		}
		if ( method_exists( $this->repository, 'findAccessRecordsByIds' ) ) {
			foreach ( (array) $this->repository->findAccessRecordsByIds( array_keys( $records ) ) as $record_id => $record ) {
				$resolved_id = is_object( $record ) ? (int) ( $record->id ?? 0 ) : (int) $record_id;
				if ( $resolved_id > 0 ) {
					$records[ $resolved_id ] = $record;
				}
			}
		} else {
			foreach ( array_keys( $records ) as $subtask_id ) {
				$records[ $subtask_id ] = $this->repository->findAccessRecordById( $subtask_id );
			}
		}

		$previous_records            = $this->authorization_records;
		$this->authorization_records = $records;
		try {
			$visible = array();
			foreach ( $subtasks as $subtask ) {
				if ( '' === $subtask['name'] ) {
					continue;
				}
				if ( true === $this->getTaskAccessPolicy()->canReadTask( $subtask['id'], (int) $viewer_id ) ) {
					$visible[] = $subtask;
				}
			}
			return $visible;
		} finally {
			$this->authorization_records = $previous_records;
		}
	}

    public function getFollowUps( $task_id ) {
        return $this->decorateWorkspaceTasksForViewer( $this->repository->findFollowUps( (int) $task_id ) );
    }

    public function getInboxTasks( $owner_user_id, $search = '', $status_filter = '', $limit = 100, $offset = 0 ) {
        $tasks = $this->repository->findInboxForOwner( (int) $owner_user_id, $search, $status_filter, $limit, $offset );
        return $this->decorateWorkspaceTasksForViewer( $tasks );
    }

    public function getTaskByName( $board_name, $task_name ) {
        return $this->repository->findIdByName( $board_name, $task_name );
    }

    public function getTaskForAuthorization( $task_id ) {
        $task_id = (int) $task_id;
        if ( is_array( $this->authorization_records ) && array_key_exists( $task_id, $this->authorization_records ) ) {
            return $this->authorization_records[ $task_id ];
        }

        return $this->repository->findAccessRecordById( $task_id );
    }

    public function getTaskHierarchyRecord( $task_id ) {
        return $this->repository->findHierarchyRecordById( (int) $task_id );
    }

    public function isTaskOnBoard( $task_id, $board_name ) {
        return $this->repository->existsOnBoard( $task_id, $board_name );
    }

    public function wouldCreateParentCycle( $task_id, $parent_task_id ) {
        return $this->repository->wouldCreateParentCycle( (int) $task_id, (int) $parent_task_id );
    }

    public function wouldCreateDependencyCycle( $task_id, $predecessor_id ) {
        return $this->repository->wouldCreateDependencyCycle( (int) $task_id, (int) $predecessor_id );
    }

	/**
	 * Fetch tasks that match the user's across-board query.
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
	 * @return array
	 */
	public function getTasksForUserAcrossBoards( $user_id, $search = '', $sort_by = 'name', $sort_order = 'ASC', $status_filter = '', $archived = 0, $project_filter = null, $private_only = false, $include_templates = true, $limit = 0, $offset = 0, $assignee_id = null, $deadline_range = null, $cursor = null, $overlap_range = null ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve this existing public service API.
		$normalized_deadline_range = null;
		if ( null !== $deadline_range ) {
			$normalized_deadline_range = self::normalize_deadline_range( $deadline_range );
			if ( false === $normalized_deadline_range || ! self::is_valid_deadline_range_actor( $user_id ) ) {
				return array();
			}
		}

		$version         = DatabaseContext::getUserCacheVersion( $user_id );
		$membership_hash = GroupBoardAccess::membership_set_hash( $user_id );
		$cache_args      = func_get_args();
		if ( count( $cache_args ) > 12 && null !== $normalized_deadline_range ) {
			$cache_args[12] = $normalized_deadline_range;
		}
		$cache_count = count( $cache_args );
		for ( $cache_index = $cache_count - 1; $cache_index >= 12 && null === $cache_args[ $cache_index ]; $cache_index-- ) {
			unset( $cache_args[ $cache_index ] );
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Preserve the existing argument-keyed transient format.
		$args_key      = md5( serialize( $cache_args ) );
		$transient_key = "pandat69_user_tasks_{$user_id}_{$version}_{$membership_hash}_{$args_key}";
		$cached_tasks  = get_transient( $transient_key );

		if ( false !== $cached_tasks ) {
			return $this->decorateWorkspaceTasksForViewer( $cached_tasks );
		}

		$readable_group_boards = GroupBoardAccess::user_can_read_all_group_boards( $user_id )
			? null
			: GroupBoardAccess::readable_group_board_names( $user_id );

		$repository_args = array( $user_id, $search, $sort_by, $sort_order, $status_filter, $archived, $project_filter, $private_only, $include_templates, $limit, $offset, $assignee_id, $normalized_deadline_range, $cursor, $overlap_range, $readable_group_boards );
		$tasks           = $this->repository->findForUserAcrossBoards( ...$repository_args );
		set_transient( $transient_key, $tasks, HOUR_IN_SECONDS );

		return $this->decorateWorkspaceTasksForViewer( $tasks );
	}

	/**
	 * Fetch the current user's tasks in a half-open calendar deadline window.
	 *
	 * @param mixed  $user_id   Actor whose existing across-board task scope applies.
	 * @param string $from_date Inclusive lower deadline bound.
	 * @param string $to_date   Exclusive upper deadline bound.
	 * @return array
	 */
	public function getCalendarTasksForUser( $user_id, $from_date, $to_date ) {
		$deadline_range = self::normalize_deadline_range(
			array(
				'from' => $from_date,
				'to'   => $to_date,
			)
		);
		if ( false === $deadline_range || ! self::is_valid_deadline_range_actor( $user_id ) ) {
			return array();
		}

		return $this->getTasksForUserAcrossBoards(
			$user_id,
			'',
			'deadline',
			'ASC',
			'pending_in-progress',
			0,
			null,
			false,
			false,
			0,
			0,
			null,
			$deadline_range
		);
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
     * Return the tasks an actor may read across every board, including tasks where
     * they participate directly even when the board is otherwise private.
     *
     * This deliberately does not cache the collection: group membership and other
     * board permissions can change independently of task/user cache versions.
	 *
	 * @param mixed $user_id Actor whose tasks are listed.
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
	public function getVisibleTasksForUser( $user_id, $search = '', $sort_by = 'name', $sort_order = 'ASC', $status_filter = '', $archived = null, $project_filter = null, $include_templates = true, $task_type_filter = '', $assigned_to_me = false, $limit = 0, $offset = 0, $assignee_id = null, $cursor = null, $overlap_range = null ) {
        $user_id = (int) $user_id;
        $readable_board_names = null;

        if ( ! user_can( $user_id, 'manage_options' ) ) {
            $readable_board_names = array();

            foreach ( (array) $this->board_service->getAllBoardNames() as $board ) {
                $board_name = sanitize_key( is_object( $board ) ? ( $board->id ?? '' ) : $board );

				if ( '' === $board_name || GroupBoardAccess::group_id_from_board( $board_name ) > 0 ) {
					continue;
				}

				if ( true === $this->board_access_policy->canReadBoard( $board_name, $user_id ) ) {
					$readable_board_names[] = $board_name;
				}
            }

			foreach ( GroupBoardAccess::readable_group_board_names( $user_id ) as $group_board ) {
				$readable_board_names[] = $group_board;
			}

            $readable_board_names = array_values( array_unique( $readable_board_names ) );
        }

        $tasks = $this->repository->findVisibleForUser(
            $user_id,
            $readable_board_names,
            $search,
            $sort_by,
            $sort_order,
            $status_filter,
            $archived,
            $project_filter,
            $include_templates,
            $task_type_filter,
            $assigned_to_me,
            $limit,
            $offset,
			$assignee_id,
			$cursor,
			$overlap_range
        );

        return $this->decorateWorkspaceTasksForViewer( $tasks );
    }

	public function getPotentialParentTasks( $board_name, $current_task_id = 0, $search = '', $limit = 0, $include_task_id = 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,Squiz.Commenting.FunctionComment.Missing -- Preserve the existing camelCase service API without a docblock.
		$current_task_id = (int) $current_task_id;
		$excluded_ids    = array();

		if ( $current_task_id > 0 ) {
			$version       = DatabaseContext::getBoardCacheVersion( $board_name, 'parent_tasks' );
			$transient_key = "pandat69_parent_graph_{$board_name}_{$version}";
			$graph         = get_transient( $transient_key );

			if ( false === $graph ) {
				$graph = method_exists( $this->repository, 'findParentGraphForBoard' )
					? $this->repository->findParentGraphForBoard( $board_name )
					: array();
				set_transient( $transient_key, $graph, 12 * HOUR_IN_SECONDS );
			}

			if ( is_array( $graph ) && method_exists( $this->repository, 'excludedDescendantIds' ) ) {
				$excluded_ids = $this->repository->excludedDescendantIds( $current_task_id, $graph );
			} elseif ( is_array( $graph ) ) {
				$excluded = array( $current_task_id => true );
				$queue    = array( $current_task_id );
				for ( $index = 0; isset( $queue[ $index ] ); $index++ ) {
					foreach ( $graph[ $queue[ $index ] ] ?? array() as $child_id ) {
						$child_id = (int) $child_id;
						if ( $child_id > 0 && ! isset( $excluded[ $child_id ] ) ) {
							$excluded[ $child_id ] = true;
							$queue[]               = $child_id;
						}
					}
				}
				$excluded_ids = array_map( 'intval', array_keys( $excluded ) );
			}
        }

		if ( method_exists( $this->repository, 'searchPotentialParentTasks' ) ) {
			return $this->repository->searchPotentialParentTasks( $board_name, (string) $search, $excluded_ids, (int) $limit, (int) $include_task_id );
		}

		return $this->repository->findPotentialParentTasks( $board_name, $current_task_id, (string) $search, (int) $limit, (int) $include_task_id );
    }

    private function decorateTaskForViewer( $canonical_task ) {
        $task = clone $canonical_task;
        if ( method_exists( $this->repository, 'refreshDependencies' ) ) {
            $this->repository->refreshDependencies( array( $task ) );
        }
		$this->decoratePredecessorsForViewer( array( $task ), get_current_user_id() );
		$this->decorateGroupMembershipForViewer( $task );
		$this->decorateChecklistForViewer( $task, true );
        $task->board_display_name = $this->board_service->getBoardDisplayName( $task->board_name );
        $task->frontend_url = TaskBoardUrlResolver::resolve( $task->board_name ?? '', (int) ( $task->id ?? 0 ) );
        $task->comments = $this->comment_service->getComments( $task->id, $task );
        $task->history = array();
        $task->description = $task->description ?? '';
        $this->protectFollowUpSourceForViewer( $task, get_current_user_id() );

        return ProtectedAttachmentService::prepareTask( $task );
    }

    private function decorateWorkspaceTasksForViewer( $canonical_tasks ) {
        $tasks = $this->cloneTasks( $canonical_tasks );
        if ( method_exists( $this->repository, 'refreshDependencies' ) ) {
            $this->repository->refreshDependencies( $tasks );
        }
        $this->decoratePredecessorsForViewer( $tasks, get_current_user_id() );
		$display_names      = array();
		$board_manage_cache = array();

        foreach ( $tasks as $task ) {
            if ( ! isset( $display_names[ $task->board_name ] ) ) {
                $display_names[ $task->board_name ] = $this->board_service->getBoardDisplayName( $task->board_name );
            }

            $task->board_display_name = $display_names[ $task->board_name ];
            $task->frontend_url = TaskBoardUrlResolver::resolve( $task->board_name ?? '', (int) ( $task->id ?? 0 ) );
			$this->decorateGroupMembershipForViewer( $task );
            $this->decorateChecklistForViewer( $task, false );
			$this->decorateTaskEditabilityForViewer( $task, get_current_user_id(), $board_manage_cache );
        }

		$this->protect_follow_up_sources_for_viewer( $tasks, get_current_user_id() );

        return ProtectedAttachmentService::prepareTasks( $tasks );
    }

    /**
     * Add canonical checklist fields to a response clone and discard the raw
     * storage column before any response leaves the service.
     */
    private function decorateChecklistForViewer( $task, $include_editability ) {
        if ( ! is_object( $task ) ) {
            return;
        }

        $fields = TaskChecklist::fields( $task );
        unset( $task->checklist_json );
        foreach ( $fields as $field => $value ) {
            $task->{$field} = $value;
        }
        $this->decorateStatusDefinitionForViewer( $task );
        if ( $include_editability ) {
			$board_manage_cache = array();
			$this->decorateTaskEditabilityForViewer( $task, get_current_user_id(), $board_manage_cache );
			$task->can_edit_checklist = true === ( $task->can_edit ?? false );
			$task->can_manage_roles   = true === $this->getTaskAccessPolicy()->canManageTaskRoles( (int) $task->id, get_current_user_id() );
        }
    }

	/**
	 * Add can_edit and can_delete for the viewer from the loaded row.
	 *
	 * Repository list reads hydrate creator, assigned and supervisor
	 * ids beside the task columns, which is every field the loaded
	 * policy rules read, so no authorization query runs per row. The
	 * board-manager decision is cached once per board for the whole
	 * collection.
	 *
	 * @param object             $task Task row being decorated.
	 * @param int                $viewer_id Viewer whose access applies.
	 * @param array<string,bool> $board_manage_cache Board-manager decisions by board name.
	 * @return void
	 */
	private function decorateTaskEditabilityForViewer( $task, $viewer_id, &$board_manage_cache ) {
		$policy     = $this->getTaskAccessPolicy();
		$viewer_id  = (int) $viewer_id;
		$board_name = (string) ( $task->board_name ?? '' );

		if ( ! array_key_exists( $board_name, $board_manage_cache ) ) {
			$board_manage_cache[ $board_name ] = true === $this->board_access_policy->canManageBoard( $board_name, $viewer_id );
		}

		$task->can_edit   = true === $policy->canUpdateLoadedTask( $task, $viewer_id, $board_manage_cache[ $board_name ] );
		$task->can_delete = true === $policy->canDeleteLoadedTask( $task, $viewer_id, $board_manage_cache[ $board_name ] );
	}

	/**
	 * Mark assigned and supervising users who are no longer group members.
	 *
	 * Derived at read time from current membership on cloned user
	 * projections, so cached task rows refresh and people who left before
	 * this release are covered too (D24, P04-05).
	 *
	 * @param object $task Task response clone.
	 * @return void
	 */
	private function decorateGroupMembershipForViewer( $task ) {
		$board_name = (string) ( $task->board_name ?? '' );
		$group_id   = preg_match( '/^group_(\d+)$/i', $board_name, $matches ) ? (int) $matches[1] : 0;
		foreach ( array( 'assigned_users', 'supervisor_users' ) as $property ) {
			if ( ! isset( $task->{$property} ) || ! is_array( $task->{$property} ) ) {
				continue;
			}
			$users = array();
			foreach ( $task->{$property} as $user ) {
				if ( ! is_object( $user ) ) {
					$users[] = $user;
					continue;
				}
				$copy = clone $user;

				$user_id = (int) ( $copy->id ?? 0 );

				$copy->left_group = $group_id > 0
					&& $user_id > 0
					&& function_exists( 'groups_is_user_member' )
					&& ! groups_is_user_member( $user_id, $group_id );
				$users[]          = $copy;
			}
			$task->{$property} = $users;
		}
	}

    private function decorateStatusDefinitionForViewer( $task ) {
        $board_name = sanitize_key( $task->board_name ?? '' );
        $status_key = sanitize_key( $task->status ?? '' );
        if ( '' === $board_name || '' === $status_key ) {
            $task->status_definition = null;
            return;
        }

        if ( ! array_key_exists( $board_name, $this->status_definition_cache ) ) {
            $this->status_definition_cache[ $board_name ] = array();
            foreach ( $this->status_service->getStatuses( $board_name ) as $definition ) {
                $this->status_definition_cache[ $board_name ][ $definition['key'] ] = $definition;
            }
        }

        $task->status_definition = $this->status_definition_cache[ $board_name ][ $status_key ] ?? null;
    }


	/**
	 * Batch follow-up source access lookups for one collection.
	 *
	 * @param array<int,object> $tasks      Tasks to protect.
	 * @param int               $viewer_id  Viewer whose read access applies.
	 */
	private function protect_follow_up_sources_for_viewer( array $tasks, $viewer_id ) {
		$source_ids = array();
		foreach ( $tasks as $task ) {
			$source_id = (int) ( $task->follow_up_of_task_id ?? 0 );
			if ( $source_id > 0 ) {
				$source_ids[] = $source_id;
			}
		}
		$source_ids = array_values( array_unique( $source_ids ) );
		if ( empty( $source_ids ) ) {
			return;
		}

		$records = array();
		foreach ( $source_ids as $source_id ) {
			$records[ $source_id ] = null;
		}
		if ( method_exists( $this->repository, 'findAccessRecordsByIds' ) ) {
			foreach ( (array) $this->repository->findAccessRecordsByIds( $source_ids ) as $record_id => $record ) {
				$resolved_id = is_object( $record ) && isset( $record->id ) ? (int) $record->id : (int) $record_id;
				if ( $resolved_id > 0 ) {
					$records[ $resolved_id ] = $record;
				}
			}
		} else {
			foreach ( $source_ids as $source_id ) {
				$records[ $source_id ] = $this->repository->findAccessRecordById( $source_id );
			}
		}

		$previous_records            = $this->authorization_records;
		$this->authorization_records = $records;
		try {
			foreach ( $tasks as $task ) {
				$this->protectFollowUpSourceForViewer( $task, $viewer_id );
			}
		} finally {
			$this->authorization_records = $previous_records;
		}
	}

    /** Keep cross-board causal lineage without exposing unreadable source details. */
    private function protectFollowUpSourceForViewer( $task, $viewer_id ) {
        $source_id = (int) ( $task->follow_up_of_task_id ?? 0 );
        if ( $source_id <= 0 ) {
            return;
        }

		$source                            = $this->getTaskForAuthorization( $source_id );
        $can_read = $source && $this->canViewerReadTaskRecord( $source, (int) $viewer_id );
        $task->follow_up_source_restricted = ! $can_read;

        if ( ! $can_read ) {
            $task->follow_up_of_task_name = null;
        }
    }

    private function canViewerReadTaskRecord( $task, $viewer_id ) {
        if ( ! is_object( $task ) || (int) ( $task->id ?? 0 ) <= 0 ) {
            return false;
        }

        return true === $this->getTaskAccessPolicy()->canReadTask( (int) $task->id, (int) $viewer_id );
    }

    /**
	 * Redact predecessor details using the canonical task-read policy.
     *
     * The authorization records are loaded in one batch for a collection and
     * temporarily served through getTaskForAuthorization(), so TaskAccessPolicy
     * retains its complete direct-participation and board/Inbox semantics
     * without an N+1 query pattern. Only cloned response objects are changed.
     *
     * @param array<int,object> $tasks
     * @param int               $viewer_id
     */
    private function decoratePredecessorsForViewer( array $tasks, $viewer_id ) {
        $predecessor_ids = array();

        foreach ( $tasks as $task ) {
            foreach ( (array) ( $task->predecessors ?? array() ) as $predecessor ) {
                $predecessor_id = is_object( $predecessor ) ? (int) ( $predecessor->id ?? 0 ) : 0;
                if ( $predecessor_id > 0 ) {
                    $predecessor_ids[] = $predecessor_id;
                }
            }
			// Successors (tasks waiting on this one) get the same
			// read filtering, with their ids in the same batch.
			foreach ( (array) ( $task->successors ?? array() ) as $successor ) {
				$successor_id = is_object( $successor ) ? (int) ( $successor->id ?? 0 ) : 0;
				if ( $successor_id > 0 ) {
					$predecessor_ids[] = $successor_id;
				}
			}
        }

        $predecessor_ids = array_values( array_unique( $predecessor_ids ) );
        $records = array();

        foreach ( $predecessor_ids as $predecessor_id ) {
            $records[ $predecessor_id ] = null;
        }

        if ( ! empty( $predecessor_ids ) ) {
            if ( method_exists( $this->repository, 'findAccessRecordsByIds' ) ) {
                foreach ( (array) $this->repository->findAccessRecordsByIds( $predecessor_ids ) as $record_id => $record ) {
                    $resolved_id = is_object( $record ) && isset( $record->id ) ? (int) $record->id : (int) $record_id;
                    if ( $resolved_id > 0 ) {
                        $records[ $resolved_id ] = $record;
                    }
                }
            } else {
                foreach ( $predecessor_ids as $predecessor_id ) {
                    $records[ $predecessor_id ] = $this->repository->findAccessRecordById( $predecessor_id );
                }
            }
        }

        $this->authorization_records = $records;

        try {
            foreach ( $tasks as $task ) {
                $visible_predecessors = array();
                $visible_ids = array();
                $restricted_count = 0;
                $restricted_blocking_count = 0;

                foreach ( (array) ( $task->predecessors ?? array() ) as $predecessor ) {
                    $predecessor_id = is_object( $predecessor ) ? (int) ( $predecessor->id ?? 0 ) : 0;
                    $is_blocking = is_object( $predecessor ) && ! empty( $predecessor->is_blocking );
                    $can_read = $predecessor_id > 0
                        && true === $this->getTaskAccessPolicy()->canReadTask( $predecessor_id, (int) $viewer_id );

                    if ( $can_read ) {
                        $visible_predecessor = clone $predecessor;
                        $this->decorateChecklistForViewer( $visible_predecessor, false );
                        $visible_predecessors[] = $visible_predecessor;
                        $visible_ids[] = $predecessor_id;
                    } else {
                        $restricted_count++;
                        if ( $is_blocking ) {
                            $restricted_blocking_count++;
                        }
                    }
                }

                $task->predecessors = $visible_predecessors;
                $task->predecessor_ids = $visible_ids;
                $task->restricted_predecessor_count = $restricted_count;
                $task->restricted_blocking_predecessor_count = $restricted_blocking_count;

				$visible_successors    = array();
				$visible_successor_ids = array();

				foreach ( (array) ( $task->successors ?? array() ) as $successor ) {
					$successor_id       = is_object( $successor ) ? (int) ( $successor->id ?? 0 ) : 0;
					$can_read_successor = $successor_id > 0
						&& true === $this->getTaskAccessPolicy()->canReadTask( $successor_id, (int) $viewer_id );

					if ( $can_read_successor ) {
						$visible_successors[]    = clone $successor;
						$visible_successor_ids[] = $successor_id;
					}
				}

				$task->successors    = $visible_successors;
				$task->successor_ids = $visible_successor_ids;

				if ( $restricted_blocking_count > 0 ) {
					// Provisional dates derive from blocking predecessor
					// deadlines, which this viewer cannot all read.
					$task->provisional_start_date = null;
					$task->provisional_deadline   = null;
				} else {
					if ( ! property_exists( $task, 'provisional_start_date' ) ) {
						$task->provisional_start_date = null;
					}
					if ( ! property_exists( $task, 'provisional_deadline' ) ) {
						$task->provisional_deadline = null;
					}
				}
            }
        } finally {
            $this->authorization_records = null;
        }
    }

    private function getTaskAccessPolicy() {
        if ( ! $this->task_access_policy ) {
            $this->task_access_policy = new TaskAccessPolicy( $this, $this->board_access_policy );
        }

        return $this->task_access_policy;
    }

    private function cloneTasks( $tasks ) {
        return array_map(
            static function ( $task ) {
                return is_object( $task ) ? clone $task : $task;
            },
            (array) $tasks
        );
    }
}
