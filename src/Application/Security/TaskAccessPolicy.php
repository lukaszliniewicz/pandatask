<?php

namespace Pandatask\Application\Security;

use Pandatask\Application\Task\TaskAuthorizationReadService;
use Pandatask\Application\Task\TaskAuthorizationReader;
use WP_Error;

require_once __DIR__ . '/GroupBoardAccess.php';

final class TaskAccessPolicy {

	/**
	 * Reader used to load canonical records for task authorization.
	 *
	 * @var TaskAuthorizationReader
	 */
	private $task_reader;

    private $board_access_policy;

    private $inbox_access_policy;

    public function __construct( $task_service = null, $board_access_policy = null, $inbox_access_policy = null ) {
		$this->task_reader         = $task_service ? $task_service : new TaskAuthorizationReadService();
        $this->board_access_policy = $board_access_policy ?: new BoardAccessPolicy();
        $this->inbox_access_policy = $inbox_access_policy ?: new InboxAccessPolicy();
    }

    public function canReadTask( $task_id, $user_id = null ) {
        $user_id = $this->normalizeUserId( $user_id );

        if ( $user_id <= 0 ) {
            return $this->notLoggedInError();
        }

		$task = $this->task_reader->getTaskForAuthorization( (int) $task_id );

        if ( ! $task ) {
            return new WP_Error( 'rest_task_not_found', __( 'Task not found.', 'pandatask' ), array( 'status' => 404 ) );
        }

		if ( $this->isTaskParticipant( $task, $user_id ) && $this->participantShortcutReachesBoard( $task, $user_id ) ) {
			return true;
		}

        if ( $this->canTriageInboxTask( $task, $user_id ) ) {
            return true;
        }

        return $this->board_access_policy->canReadBoard( $task->board_name, $user_id );
    }

    public function canUpdateTask( $task_id, $user_id = null ) {
        $user_id = $this->normalizeUserId( $user_id );

        if ( $user_id <= 0 ) {
            return $this->notLoggedInError();
        }

		$task = $this->task_reader->getTaskForAuthorization( (int) $task_id );

        if ( ! $task ) {
            return new WP_Error( 'rest_task_not_found', __( 'Task not found.', 'pandatask' ), array( 'status' => 404 ) );
        }

		return $this->canUpdateLoadedTask( $task, $user_id );
    }

	/**
	 * Decide update access from an already loaded task row.
	 *
	 * List reads hydrate every field this rule reads (board name,
	 * creator, assigned and supervisor ids and inbox state), so a list
	 * can decorate can_edit without a query per row. Passing
	 * $board_can_manage lets the caller reuse one board-manager
	 * decision per board for the whole request.
	 *
	 * @param object|null $task Loaded task row.
	 * @param int|null    $user_id User ID, or null for the current user.
	 * @param bool|null   $board_can_manage Cached board-manager decision, or null to ask the board policy.
	 * @return bool|WP_Error
	 */
	public function canUpdateLoadedTask( $task, $user_id = null, $board_can_manage = null ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase policy API.
		$user_id = $this->normalizeUserId( $user_id );

		if ( $user_id <= 0 ) {
			return $this->notLoggedInError();
		}

		if ( ! $task ) {
			return new WP_Error( 'rest_task_not_found', __( 'Task not found.', 'pandatask' ), array( 'status' => 404 ) );
		}

		if (
			user_can( $user_id, 'manage_options' )
			|| ( $this->isTaskParticipant( $task, $user_id ) && $this->participantShortcutReachesBoard( $task, $user_id ) )
			|| $this->canTriageInboxTask( $task, $user_id )
		) {
			return true;
		}

		return $this->board_manage_decision( $task, $user_id, $board_can_manage );
	}

    public function canDeleteTask( $task_id, $user_id = null ) {
        $user_id = $this->normalizeUserId( $user_id );

        if ( $user_id <= 0 ) {
            return $this->notLoggedInError();
        }

		$task = $this->task_reader->getTaskForAuthorization( (int) $task_id );

        if ( ! $task ) {
            return new WP_Error( 'rest_task_not_found', __( 'Task not found.', 'pandatask' ), array( 'status' => 404 ) );
        }

		return $this->canDeleteLoadedTask( $task, $user_id );
    }

	/**
	 * Decide delete access from an already loaded task row.
	 *
	 * Deletion is narrower than update: creators, supervisors, board
	 * managers and administrators may delete, while a plain assignee
	 * may not. See canUpdateLoadedTask() for the cached board-manager
	 * decision.
	 *
	 * @param object|null $task Loaded task row.
	 * @param int|null    $user_id User ID, or null for the current user.
	 * @param bool|null   $board_can_manage Cached board-manager decision, or null to ask the board policy.
	 * @return bool|WP_Error
	 */
	public function canDeleteLoadedTask( $task, $user_id = null, $board_can_manage = null ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase policy API.
		$user_id = $this->normalizeUserId( $user_id );

		if ( $user_id <= 0 ) {
			return $this->notLoggedInError();
		}

		if ( ! $task ) {
			return new WP_Error( 'rest_task_not_found', __( 'Task not found.', 'pandatask' ), array( 'status' => 404 ) );
		}

		if (
			user_can( $user_id, 'manage_options' )
			|| (
				( $this->isTaskCreator( $task, $user_id ) || $this->containsUserId( $task->supervisor_user_ids ?? array(), $user_id ) )
				&& $this->participantShortcutReachesBoard( $task, $user_id )
			)
		) {
			return true;
		}

		return $this->board_manage_decision( $task, $user_id, $board_can_manage );
	}

	/**
	 * Resolve the board-manager fallback, honouring a cached decision.
	 *
	 * @param object    $task Loaded task row.
	 * @param int       $user_id User ID.
	 * @param bool|null $board_can_manage Cached decision, or null to ask the board policy.
	 * @return bool|WP_Error
	 */
	private function board_manage_decision( $task, $user_id, $board_can_manage ) {
		if ( null !== $board_can_manage ) {
			return $board_can_manage
				? true
				: new WP_Error( 'rest_forbidden', __( 'Board manager access required.', 'pandatask' ), array( 'status' => 403 ) );
		}

		return $this->board_access_policy->canManageBoard( $task->board_name ?? '', $user_id );
	}

    /**
     * Assignment and supervisor changes are more privileged than ordinary task edits.
     *
     * Assignees may update their work, but must not be able to promote themselves to
     * supervisor and then gain delete authority.
     */
    public function canManageTaskRoles( $task_id, $user_id = null ) {
        $user_id = $this->normalizeUserId( $user_id );

        if ( $user_id <= 0 ) {
            return $this->notLoggedInError();
        }

		$task = $this->task_reader->getTaskForAuthorization( (int) $task_id );

        if ( ! $task ) {
            return new WP_Error( 'rest_task_not_found', __( 'Task not found.', 'pandatask' ), array( 'status' => 404 ) );
        }

		if (
			user_can( $user_id, 'manage_options' )
			|| (
				( $this->isTaskCreator( $task, $user_id ) || $this->containsUserId( $task->supervisor_user_ids ?? array(), $user_id ) )
				&& $this->participantShortcutReachesBoard( $task, $user_id )
			)
		) {
			return true;
		}

        return $this->board_access_policy->canManageBoard( $task->board_name, $user_id );
    }

    /**
     * Moving a task changes the board-level security boundary.
     */
    public function canMoveTask( $task_id, $user_id = null ) {
        $user_id = $this->normalizeUserId( $user_id );

        if ( $user_id <= 0 ) {
            return $this->notLoggedInError();
        }

		$task = $this->task_reader->getTaskForAuthorization( (int) $task_id );

        if ( ! $task ) {
            return new WP_Error( 'rest_task_not_found', __( 'Task not found.', 'pandatask' ), array( 'status' => 404 ) );
        }

        if ( user_can( $user_id, 'manage_options' ) || $this->canTriageInboxTask( $task, $user_id ) ) {
            return true;
        }

        return $this->board_access_policy->canManageBoard( $task->board_name, $user_id );
    }

    public function canAccessTask( $task_id, $user_id = null ) {
        return $this->canReadTask( $task_id, $user_id );
    }

    private function isTaskParticipant( $task, $user_id ) {
        return $this->containsUserId( $task->assigned_user_ids ?? array(), $user_id )
            || $this->containsUserId( $task->supervisor_user_ids ?? array(), $user_id )
            || $this->isTaskCreator( $task, $user_id );
    }

	/**
	 * Assignee, supervisor and creator shortcuts apply on a group board
	 * only while the board policy can still reach that board for the user
	 * (D24, P04-05). Personal and standard boards are unchanged.
	 *
	 * @param object $task Task authorization record.
	 * @param int    $user_id User ID.
	 * @return bool
	 */
	private function participantShortcutReachesBoard( $task, $user_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase policy API.
		$board_name = (string) ( $task->board_name ?? '' );
		if ( 0 === GroupBoardAccess::group_id_from_board( $board_name ) ) {
			return true;
		}

		if ( GroupBoardAccess::group_is_deleted( $board_name ) ) {
			return true;
		}

		return true === $this->board_access_policy->canReadBoard( $board_name, $user_id );
	}

    private function canTriageInboxTask( $task, $user_id ) {
        if ( $user_id <= 0 || empty( $task->inbox_state ) ) {
            return false;
        }

        $owner_user_id = InboxAccessPolicy::ownerFromBoardName( $task->board_name );
        if ( $owner_user_id <= 0 ) {
            return false;
        }

        return true === $this->inbox_access_policy->canTriageInbox( $owner_user_id, $user_id );
    }

    private function containsUserId( $user_ids, $user_id ) {
        if ( (int) $user_id <= 0 ) {
            return false;
        }

        return in_array( (int) $user_id, array_map( 'intval', (array) $user_ids ), true );
    }

    private function isTaskCreator( $task, $user_id ) {
        if ( $user_id <= 0 || ! isset( $task->creator_id ) ) {
            return false;
        }

        $creator_id = (int) $task->creator_id;

        return $creator_id > 0 && $creator_id === $user_id;
    }

    private function normalizeUserId( $user_id ) {
        return (int) ( null === $user_id ? get_current_user_id() : $user_id );
    }

    private function notLoggedInError() {
        return new WP_Error( 'rest_not_logged_in', __( 'You must be logged in.', 'pandatask' ), array( 'status' => 401 ) );
    }
}
