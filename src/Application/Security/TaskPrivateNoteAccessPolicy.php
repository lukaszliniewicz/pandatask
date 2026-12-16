<?php

namespace Pandatask\Application\Security;

use Pandatask\Application\Task\TaskService;
use Pandatask\Infrastructure\Persistence\TaskRepository;
use WP_Error;

/**
 * Centralizes access decisions for task private notes.
 *
 * A task's ordinary read permission is necessary, but it is never sufficient
 * for a private note. The creator owns the note; other users need a current
 * task role whose corresponding audience flag is enabled.
 */
final class TaskPrivateNoteAccessPolicy {

    private $task_access_policy;

    private $task_service;

    private $task_repository;

    public function __construct( $task_access_policy = null, $task_service = null, $task_repository = null ) {
        $this->task_service       = $task_service ?: new TaskService();
        $this->task_access_policy = $task_access_policy ?: new TaskAccessPolicy( $this->task_service );
        $this->task_repository    = $task_repository ?: new TaskRepository();
    }

    /**
     * Return whether an actor may read the note, or a uniform forbidden error.
     *
     * @param int         $task_id Task ID.
     * @param int|null    $actor_id Actor ID.
     * @param object|null $note Existing note row, when already loaded.
     * @return true|WP_Error
     */
    public function checkReadPermission( $task_id, $actor_id = null, $note = null ) {
        return $this->checkPermission( $task_id, $actor_id, $note, false );
    }

    /**
     * Return whether an actor may replace the note, or a uniform forbidden error.
     *
     * @param int         $task_id Task ID.
     * @param int|null    $actor_id Actor ID.
     * @param object|null $note Existing note row, when already loaded.
     * @return true|WP_Error
     */
    public function checkUpdatePermission( $task_id, $actor_id = null, $note = null ) {
        return $this->checkPermission( $task_id, $actor_id, $note, true );
    }

    /**
     * Expose the fresh authorization projection for the note service.
     *
     * @param int $task_id Task ID.
     * @return object|null
     */
    public function taskForAuthorization( $task_id ) {
        return $this->task_repository->findAccessRecordById( (int) $task_id );
    }

    private function checkPermission( $task_id, $actor_id, $note, $for_update ) {
        $actor_id = null === $actor_id ? get_current_user_id() : (int) $actor_id;
        $task_id  = (int) $task_id;

        if ( $actor_id <= 0 ) {
            return $this->forbidden();
        }

        $task = $this->taskForAuthorization( $task_id );

        if ( ! $task || ! $this->validOwner( $task ) ) {
            return $this->forbidden();
        }

        $task_read = $this->task_access_policy->canReadTask( $task_id, $actor_id );

        if ( true !== $task_read ) {
            return $this->forbidden();
        }

        if ( $this->isCreator( $task, $actor_id ) ) {
            return true;
        }

        if ( $for_update ) {
            // Shared readers, including admins or editors who happen to be
            // assigned, can never replace another user's private note.
            return $this->forbidden();
        }

        if ( ! $note || ! $this->noteBelongsToTaskOwner( $note, $task ) ) {
            return $this->forbidden();
        }

        if ( ! empty( $note->share_with_assignees ) && $this->containsUserId( $task->assigned_user_ids ?? array(), $actor_id ) ) {
            return true;
        }

        if ( ! empty( $note->share_with_supervisors ) && $this->containsUserId( $task->supervisor_user_ids ?? array(), $actor_id ) ) {
            return true;
        }

        return $this->forbidden();
    }

    private function validOwner( $task ) {
        return isset( $task->creator_id ) && (int) $task->creator_id > 0;
    }

    private function isCreator( $task, $actor_id ) {
        return (int) $task->creator_id === (int) $actor_id;
    }

    private function noteBelongsToTaskOwner( $note, $task ) {
        return isset( $note->owner_user_id ) && (int) $note->owner_user_id === (int) $task->creator_id;
    }

    private function containsUserId( $user_ids, $actor_id ) {
        return in_array( (int) $actor_id, array_map( 'intval', (array) $user_ids ), true );
    }

    private function forbidden() {
        return new WP_Error(
            'pandatask_private_note_forbidden',
            __( 'You do not have access to this working note.', 'pandatask' ),
            array(
                'status'  => 403,
                'headers' => array( 'Cache-Control' => 'private, no-store' ),
            )
        );
    }
}
