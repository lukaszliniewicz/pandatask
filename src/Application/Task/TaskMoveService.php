<?php

namespace Pandatask\Application\Task;

use Pandatask\Application\Security\BoardAccessPolicy;
use Pandatask\Application\Security\TaskAccessPolicy;
use Pandatask\Infrastructure\Persistence\CategoryRepository;
use Pandatask\Infrastructure\Persistence\ProjectRepository;
use Pandatask\Infrastructure\Persistence\TaskRecurrenceRepository;
use Pandatask\Infrastructure\Persistence\TaskRepository;
use WP_Error;

/**
 * Owns cross-board task movement so UI, REST and agents share one explicit
 * compatibility policy instead of recreating tasks or guessing which fields survive.
 */
final class TaskMoveService {

    private $task_service;
    private $task_repository;
    private $mutation_service;
    private $task_access_policy;
    private $board_access_policy;
    private $project_repository;
    private $category_repository;
    private $status_service;
	/**
	 * Recurrence repository.
	 *
	 * @var TaskRecurrenceRepository
	 */
	private $recurrence_repository;

	/**
	 * Construct with task, move and recurrence collaborators.
	 *
	 * @param object|null $task_service Task service.
	 * @param object|null $task_repository Task repository.
	 * @param object|null $mutation_service Mutation service.
	 * @param object|null $task_access_policy Task access policy.
	 * @param object|null $board_access_policy Board access policy.
	 * @param object|null $project_repository Project repository.
	 * @param object|null $category_repository Category repository.
	 * @param object|null $status_service Status service.
	 * @param object|null $recurrence_repository Recurrence repository.
	 */
	public function __construct( $task_service = null, $task_repository = null, $mutation_service = null, $task_access_policy = null, $board_access_policy = null, $project_repository = null, $category_repository = null, $status_service = null, $recurrence_repository = null ) {
        $this->task_service = $task_service ?: new TaskService();
        $this->task_repository = $task_repository ?: new TaskRepository();
        $this->mutation_service = $mutation_service ?: new TaskMutationService();
        $this->board_access_policy = $board_access_policy ?: new BoardAccessPolicy();
        $this->task_access_policy = $task_access_policy ?: new TaskAccessPolicy( $this->task_service, $this->board_access_policy );
        $this->project_repository = $project_repository ?: new ProjectRepository();
        $this->category_repository = $category_repository ?: new CategoryRepository();
        $this->status_service = $status_service ?: new TaskStatusService();

		$this->recurrence_repository = $recurrence_repository;
    }

	public function preview( $task_id, $destination_board, array $input, $actor_id ) {
		return $this->buildPlan( $task_id, $destination_board, $input, $actor_id, true );
	}

    public function move( $task_id, $destination_board, array $input, $actor_id ) {
        $plan = $this->buildPlan( $task_id, $destination_board, $input, $actor_id );
        if ( is_wp_error( $plan ) ) {
            return $plan;
        }
        if ( empty( $plan['can_move'] ) ) {
            return new WP_Error(
                'pandatask_move_incompatible',
                __( 'The task has board-scoped values that are incompatible with the destination. Review the move preview or use reset_incompatible.', 'pandatask' ),
                array( 'status' => 409, 'plan' => $plan )
            );
        }

        $reason = sanitize_textarea_field( $input['change_comment'] ?? '' );
        $result = $this->mutation_service->updateTask(
            (int) $task_id,
            $plan['update'],
            $reason ?: __( 'Task moved between boards.', 'pandatask' ),
            (int) $actor_id
        );
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        if ( true !== $result ) {
            return new WP_Error( 'pandatask_move_failed', __( 'The task could not be moved.', 'pandatask' ), array( 'status' => 500 ) );
        }

        return array(
            'plan' => $plan,
            'task' => $this->task_service->getTask( (int) $task_id ),
        );
    }

	/**
	 * Move a task to its creator's own personal board during account
	 * deletion (D19): the board owner is gone, but the task is the
	 * creator's. Trusted internal entry only; incompatible board-scoped
	 * values are reset, and subtasks are left for the caller's remaining
	 * personal-board tasks to move or delete individually.
	 *
	 * @param int    $task_id Task to move.
	 * @param string $destination_board Creator's personal board.
	 * @return bool|WP_Error True on a committed move, or the failure.
	 */
	public function moveForAccountDeletion( $task_id, $destination_board ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		$task = $this->task_service->getTaskForAuthorization( (int) $task_id );
		if ( ! $task ) {
			return new WP_Error( 'rest_task_not_found', __( 'Task not found.', 'pandatask' ), array( 'status' => 404 ) );
		}
		$creator_id = (int) ( $task->creator_id ?? 0 );
		if ( $creator_id <= 0 ) {
			return new WP_Error( 'rest_invalid_param', __( 'A task creator is required.', 'pandatask' ), array( 'status' => 422 ) );
		}
		$plan = $this->buildPlan( (int) $task_id, $destination_board, array( 'mode' => 'reset_incompatible' ), $creator_id, false, true );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		if ( empty( $plan['can_move'] ) ) {
			return new WP_Error(
				'pandatask_move_incompatible',
				__( 'The task has board-scoped values that are incompatible with the destination.', 'pandatask' ),
				array(
					'status' => 409,
					'plan'   => $plan,
				)
			);
		}
		// A moved current recurring occurrence must move its series too:
		// future scope syncs the series board and template to the new
		// board, so the next occurrence is not spawned on the deleted
		// member's board. Past occurrences move alone; the series moves
		// with its current task.
		// The authorization record does not select recurrence_series_id,
		// so read the full task row for the series link.
		$series_id = (int) ( $task->recurrence_series_id ?? 0 );
		if ( 0 === $series_id && method_exists( $this->task_repository, 'findById' ) ) {
			$full_task = $this->task_repository->findById( (int) $task_id );
			$series_id = $full_task ? (int) ( $full_task->recurrence_series_id ?? 0 ) : 0;
		}
		if ( $series_id > 0 ) {
			$recurrence_repository = null !== $this->recurrence_repository ? $this->recurrence_repository : new TaskRecurrenceRepository();
			$series                = $recurrence_repository->findById( $series_id );
			if ( $series && (int) $series->current_task_id === (int) $task_id ) {
				$plan['update']['recurrence_scope']        = 'future';
				$plan['update']['expected_series_version'] = (int) $series->version;
			}
		}
		$result = $this->mutation_service->updateTask(
			(int) $task_id,
			$plan['update'],
			__( 'Task moved after its board owner account was deleted.', 'pandatask' ),
			$creator_id
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( true !== $result ) {
			return new WP_Error( 'pandatask_move_failed', __( 'The task could not be moved.', 'pandatask' ), array( 'status' => 500 ) );
		}
		return true;
	}

	private function buildPlan( $task_id, $destination_board, array $input, $actor_id, $for_preview = false, $system_actor = false ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,Squiz.Commenting.FunctionComment.Missing -- Preserve the established camelCase service API.
        $task_id = (int) $task_id;
        $actor_id = (int) $actor_id;
        $destination_board = sanitize_key( $destination_board );
        $task = $this->task_service->getTaskForAuthorization( $task_id );
        if ( ! $task ) {
            return new WP_Error( 'rest_task_not_found', __( 'Task not found.', 'pandatask' ), array( 'status' => 404 ) );
        }
        if ( '' === $destination_board ) {
            return new WP_Error( 'rest_invalid_param', __( 'A destination board is required.', 'pandatask' ), array( 'status' => 422 ) );
        }

		if ( ! $system_actor ) {
			$source_permission = $this->task_access_policy->canMoveTask( $task_id, $actor_id );
			if ( true !== $source_permission ) {
				return $source_permission;
			}
			$destination_permission = $this->board_access_policy->canWriteBoard( $destination_board, $actor_id );
			if ( true !== $destination_permission ) {
				if ( $for_preview ) {
					return $this->destinationRefusalPlan( $task, $destination_board, $input );
				}

				return $destination_permission;
			}
		}

        if ( $destination_board === $task->board_name ) {
			// Filing an inbox item on the board it already sits on (triage
			// in place) still applies the project and category chosen for
			// the destination and clears the inbox state, validated the
			// same way as on a cross-board move.
			$update             = array();
			$incompatibilities  = array();
			$inbox_cleared      = false;
			$has_classification = array_key_exists( 'project_id', $input ) || array_key_exists( 'category_id', $input );
			if ( array_key_exists( 'project_id', $input ) ) {
				$project_id = absint( $input['project_id'] );
				if ( $project_id > 0 && ! $this->project_repository->existsOnBoard( $project_id, $destination_board ) ) {
					$incompatibilities['project_id'] = array(
						'value'  => $project_id,
						'reason' => 'not_on_destination',
					);
				} else {
					$update['project_id'] = $project_id > 0 ? $project_id : null;
				}
			}
			if ( array_key_exists( 'category_id', $input ) ) {
				$category_id = absint( $input['category_id'] );
				if ( $category_id > 0 && ! $this->category_repository->existsOnBoard( $category_id, $destination_board ) ) {
					$incompatibilities['category_id'] = array(
						'value'  => $category_id,
						'reason' => 'not_on_destination',
					);
				} else {
					$update['category_id'] = $category_id > 0 ? $category_id : null;
				}
			}
			if ( $has_classification && empty( $incompatibilities ) && ! empty( $task->inbox_state ) ) {
				$update['inbox_state'] = null;
				$inbox_cleared         = true;
			}
			return array(
				'can_move'          => empty( $incompatibilities ),
				'noop'              => empty( $update ),
				'source_board'      => $task->board_name,
				'destination_board' => $destination_board,
				'mode'              => sanitize_key( $input['mode'] ?? 'strict' ),
				'incompatibilities' => self::decorateIncompatibilities( $incompatibilities, $incompatibilities ),
				'changes'           => array(
					'owner_added'   => false,
					'inbox_cleared' => $inbox_cleared,
				),
				'preserved'         => array( 'task_id', 'history', 'comments', 'attachments', 'work', 'follow_up_lineage' ),
				'update'            => $update,
			);
		}

        $mode = sanitize_key( $input['mode'] ?? 'strict' );
        if ( ! in_array( $mode, array( 'strict', 'reset_incompatible' ), true ) ) {
            return new WP_Error( 'rest_invalid_param', __( 'Move mode must be strict or reset_incompatible.', 'pandatask' ), array( 'status' => 422 ) );
        }

        $descendants = $this->task_repository->findDescendantProjectRecords( $task_id, $task->board_name );
        $incompatibilities = array();
        if ( ! empty( $descendants ) ) {
            $incompatibilities['subtasks'] = array(
                'reason' => 'has_descendants',
                'task_ids' => array_values( array_map( 'intval', wp_list_pluck( $descendants, 'id' ) ) ),
                'action' => 'move_or_detach_subtasks_first',
            );
        }

        $source_status = sanitize_key( $task->status ?? 'pending' );
        $destination_status = $this->status_service->getDefinition( $destination_board, $source_status );
        if ( ! $destination_status || ! $destination_status['is_active'] ) {
            $incompatibilities['status'] = array(
                'value'  => $source_status,
                'reason' => 'not_on_destination',
                'action' => 'reset_to_pending',
            );
        }

		$predecessors_explicit = array_key_exists( 'predecessors', $input );
        $fields = array(
            'project_id' => array_key_exists( 'project_id', $input ) ? absint( $input['project_id'] ) : absint( $task->project_id ?? 0 ),
            'category_id' => array_key_exists( 'category_id', $input ) ? absint( $input['category_id'] ) : absint( $task->category_id ?? 0 ),
            'parent_task_id' => array_key_exists( 'parent_task_id', $input ) ? absint( $input['parent_task_id'] ) : absint( $task->parent_task_id ?? 0 ),
			'predecessors' => $predecessors_explicit ? $this->ids( $input['predecessors'] ) : array(),
            'assigned_persons' => array_key_exists( 'assigned_persons', $input ) ? $this->ids( $input['assigned_persons'] ) : $this->ids( $task->assigned_user_ids ?? array() ),
            'supervisor_persons' => array_key_exists( 'supervisor_persons', $input ) ? $this->ids( $input['supervisor_persons'] ) : $this->ids( $task->supervisor_user_ids ?? array() ),
        );

        if ( $fields['project_id'] > 0 && ! $this->project_repository->existsOnBoard( $fields['project_id'], $destination_board ) ) {
            $incompatibilities['project_id'] = array( 'value' => $fields['project_id'], 'reason' => 'not_on_destination' );
        }
        if ( $fields['category_id'] > 0 && ! $this->category_repository->existsOnBoard( $fields['category_id'], $destination_board ) ) {
            $incompatibilities['category_id'] = array( 'value' => $fields['category_id'], 'reason' => 'not_on_destination' );
        }
        if ( $fields['parent_task_id'] > 0 && ! $this->task_repository->existsOnBoard( $fields['parent_task_id'], $destination_board ) ) {
            $incompatibilities['parent_task_id'] = array( 'value' => $fields['parent_task_id'], 'reason' => 'not_on_destination' );
        }

        foreach ( array( 'assigned_persons', 'supervisor_persons' ) as $role_field ) {
            $valid = array();
            foreach ( $fields[ $role_field ] as $user_id ) {
                if ( $this->board_access_policy->isUserAllowedOnBoard( $destination_board, $user_id ) ) {
                    $valid[] = $user_id;
                }
            }
            $invalid = array_values( array_diff( $fields[ $role_field ], $valid ) );
            if ( $invalid ) {
                $incompatibilities[ $role_field ] = array( 'values' => $invalid, 'reason' => 'user_not_allowed_on_destination' );
            }
            $fields[ 'valid_' . $role_field ] = $valid;
        }

        $update = array( 'board_name' => $destination_board );
        if ( 'reset_incompatible' === $mode ) {
            $update['status'] = isset( $incompatibilities['status'] ) ? 'pending' : $source_status;
            $update['project_id'] = isset( $incompatibilities['project_id'] ) ? null : ( $fields['project_id'] ?: null );
            $update['category_id'] = isset( $incompatibilities['category_id'] ) ? null : ( $fields['category_id'] ?: null );
            $update['parent_task_id'] = isset( $incompatibilities['parent_task_id'] ) ? null : ( $fields['parent_task_id'] ?: null );
			if ( $predecessors_explicit ) {
				$update['predecessors'] = $fields['predecessors'];
			}
            $update['assigned_persons'] = $fields['valid_assigned_persons'];
            $update['supervisor_persons'] = $fields['valid_supervisor_persons'];
        } else {
            $update['status'] = $source_status;
            $update['project_id'] = $fields['project_id'] ?: null;
            $update['category_id'] = $fields['category_id'] ?: null;
            $update['parent_task_id'] = $fields['parent_task_id'] ?: null;
			if ( $predecessors_explicit ) {
				$update['predecessors'] = $fields['predecessors'];
			}
            $update['assigned_persons'] = $fields['assigned_persons'];
            $update['supervisor_persons'] = $fields['supervisor_persons'];
        }

		// Side effects of any move, reported in the plan so the client can
		// say what changed and offer Undo only when nothing did (I-01).
		$owner_added = false;
        if ( preg_match( '/^user_(\d+)$/', $destination_board, $matches ) ) {
            $owner_id = (int) $matches[1];
            if ( $owner_id > 0 && ! in_array( $owner_id, $update['assigned_persons'], true ) ) {
                $update['assigned_persons'][] = $owner_id;
				$owner_added                  = true;
            }
        }

		$inbox_cleared = false;
        if ( ! empty( $task->inbox_state ) ) {
            $update['inbox_state'] = null;
			$inbox_cleared         = true;
        }

        $blocking = $incompatibilities;
		if ( $system_actor ) {
			// Subtasks stay on the source board for the caller to move or delete individually.
			unset( $blocking['subtasks'] );
		}
        if ( 'reset_incompatible' === $mode ) {
            unset(
                $blocking['project_id'],
                $blocking['category_id'],
                $blocking['parent_task_id'],
                $blocking['status'],
                $blocking['assigned_persons'],
                $blocking['supervisor_persons']
            );
        }

        return array(
            'can_move' => empty( $blocking ),
            'noop' => false,
            'source_board' => $task->board_name,
            'destination_board' => $destination_board,
            'mode' => $mode,
			'incompatibilities' => self::decorateIncompatibilities( $incompatibilities, $blocking ),
			'changes'           => array(
				'owner_added'   => $owner_added,
				'inbox_cleared' => $inbox_cleared,
			),
            'preserved' => array( 'task_id', 'history', 'comments', 'attachments', 'work', 'capture_provenance', 'follow_up_lineage' ),
            'update' => $update,
        );
    }

	/**
	 * Build the plan returned when the destination board refuses the actor.
	 *
	 * @param object $task Task being moved.
	 * @param string $destination_board Destination board name.
	 * @param array  $input Move input.
	 * @return array
	 */
	private function destinationRefusalPlan( $task, $destination_board, $input ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		return array(
			'can_move'          => false,
			'noop'              => false,
			'source_board'      => $task->board_name,
			'destination_board' => $destination_board,
			'mode'              => sanitize_key( $input['mode'] ?? 'strict' ),
			'reason'            => $this->destinationRefusalReason( $destination_board ),
			'incompatibilities' => array(),
			'changes'           => array(
				'owner_added'   => false,
				'inbox_cleared' => false,
			),
			'preserved'         => array( 'task_id', 'history', 'comments', 'attachments', 'work', 'capture_provenance', 'follow_up_lineage' ),
			'update'            => array(),
		);
	}

	/**
	 * Explain why a destination board is unavailable to the actor.
	 *
	 * @param string $destination_board Destination board name.
	 * @return string
	 */
	private function destinationRefusalReason( $destination_board ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		if ( preg_match( '/^user_\d+$/', (string) $destination_board ) ) {
			return __( 'This is another member\'s personal board, so you cannot move tasks to it.', 'pandatask' );
		}
		if ( preg_match( '/^group_\d+$/', (string) $destination_board ) ) {
			return __( 'You are not a member of this group, so you cannot move tasks to its board.', 'pandatask' );
		}
		return __( 'You do not have permission to move tasks to this board.', 'pandatask' );
	}

	/**
	 * Member-facing wording for every incompatibility field and code.
	 *
	 * @return array
	 */
	private static function incompatibilityMessages() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		return array(
			'subtasks'           => array(
				'code'    => 'has_descendants',
				'blocker' => __( 'This task has subtasks. Move or detach the subtasks first, then move this task.', 'pandatask' ),
				'note'    => __( 'This task has subtasks. Move or detach the subtasks first, then move this task.', 'pandatask' ),
			),
			'status'             => array(
				'code'    => 'not_on_destination',
				'blocker' => __( 'This status is not used on the destination board. Clear values that do not exist on the destination, or choose a different destination board.', 'pandatask' ),
				'note'    => __( 'This status is not used on the destination board, so it will be reset to Pending.', 'pandatask' ),
			),
			'project_id'         => array(
				'code'    => 'not_on_destination',
				'blocker' => __( 'The project this task belongs to is not on the destination board. Clear values that do not exist on the destination, or choose a different destination board.', 'pandatask' ),
				'note'    => __( 'The project this task belongs to is not on the destination board, so it will be removed when the task moves.', 'pandatask' ),
			),
			'category_id'        => array(
				'code'    => 'not_on_destination',
				'blocker' => __( 'The category assigned to this task is not on the destination board. Clear values that do not exist on the destination, or choose a different destination board.', 'pandatask' ),
				'note'    => __( 'The category assigned to this task is not on the destination board, so it will be removed when the task moves.', 'pandatask' ),
			),
			'parent_task_id'     => array(
				'code'    => 'not_on_destination',
				'blocker' => __( 'The parent task is not on the destination board. Clear values that do not exist on the destination, or choose a different destination board.', 'pandatask' ),
				'note'    => __( 'The parent task is not on the destination board, so this task will no longer have a parent when it moves.', 'pandatask' ),
			),
			'assigned_persons'   => array(
				'code'    => 'user_not_allowed_on_destination',
				'blocker' => __( 'One or more people assigned to this task cannot be assigned on the destination board. Clear values that do not exist on the destination, or choose a different destination board.', 'pandatask' ),
				'note'    => __( 'One or more people assigned to this task cannot be assigned on the destination board, so they will be removed when the task moves.', 'pandatask' ),
			),
			'supervisor_persons' => array(
				'code'    => 'user_not_allowed_on_destination',
				'blocker' => __( 'One or more supervisors of this task cannot supervise it on the destination board. Clear values that do not exist on the destination, or choose a different destination board.', 'pandatask' ),
				'note'    => __( 'One or more supervisors of this task cannot supervise it on the destination board, so they will be removed when the task moves.', 'pandatask' ),
			),
		);
	}

	/**
	 * Add the code, member message and severity to each incompatibility.
	 *
	 * @param array $incompatibilities Raw incompatibilities from the plan.
	 * @param array $blocking Incompatibilities that still block the move.
	 * @return array
	 */
	private static function decorateIncompatibilities( $incompatibilities, $blocking ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		$messages  = self::incompatibilityMessages();
		$decorated = array();
		foreach ( $incompatibilities as $field => $detail ) {
			$entry               = isset( $messages[ $field ] ) ? $messages[ $field ] : array();
			$severity            = isset( $blocking[ $field ] ) ? 'blocker' : 'note';
			$detail['code']      = isset( $detail['reason'] ) ? $detail['reason'] : ( isset( $entry['code'] ) ? $entry['code'] : '' );
			$detail['message']   = isset( $entry[ $severity ] ) ? $entry[ $severity ] : ( isset( $entry['blocker'] ) ? $entry['blocker'] : '' );
			$detail['severity']  = $severity;
			$decorated[ $field ] = $detail;
		}
		return $decorated;
	}

	private function ids( $values ) {
        return array_values( array_unique( array_filter( array_map( 'absint', (array) $values ) ) ) );
    }
}
