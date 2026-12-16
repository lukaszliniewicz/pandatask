<?php

namespace Pandatask\Application\Task;

use Pandatask\Application\Security\TaskPrivateNoteAccessPolicy;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\TaskCommandRepository;
use Pandatask\Infrastructure\Persistence\TaskPrivateNoteRepository;
use WP_Error;

/**
 * Owns private-note validation, transactions, versioning, and response shape.
 */
final class TaskPrivateNoteService {

    private const MAX_CONTENT_CHARACTERS = 100000;

    private $repository;

    private $policy;

    private $task_commands;

    public function __construct( $repository = null, $policy = null, $task_commands = null ) {
        $this->repository    = $repository ?: new TaskPrivateNoteRepository();
        $this->policy        = $policy ?: new TaskPrivateNoteAccessPolicy();
        $this->task_commands = $task_commands ?: new TaskCommandRepository();
    }

    /**
     * Read a private note for an actor.
     *
     * @return array|WP_Error
     */
    public function getNote( $task_id, $actor_id = null ) {
        $task_id  = (int) $task_id;
        $actor_id = null === $actor_id ? get_current_user_id() : (int) $actor_id;
        $task     = $this->taskForAuthorization( $task_id );
        $note     = $this->repository->findNoteByTaskId( $task_id );

        if ( $this->noteOwnerMismatch( $note, $task ) ) {
            // A corrupted or stale owner must never expose its body. Treat it
            // as absent for the creator and as inaccessible to everyone else.
            $note = null;
        }

        $permission = $this->policy->checkReadPermission( $task_id, $actor_id, $note );

        if ( true !== $permission ) {
            return $this->withNoStore( $permission );
        }

        if ( ! $task ) {
            return $this->forbidden();
        }

        $can_edit = $this->policy->checkUpdatePermission( $task_id, $actor_id, $note );

        return $this->buildEnvelope( $task, $note, true === $can_edit );
    }

    /**
     * Permission callback support for the REST registrar. These methods load
     * the note only after locating the task and always return the same
     * forbidden error for inaccessible or missing records.
     */
    public function checkReadPermission( $task_id, $actor_id = null ) {
        $task_id  = (int) $task_id;
        $actor_id = null === $actor_id ? get_current_user_id() : (int) $actor_id;
        $task     = $this->taskForAuthorization( $task_id );
        $note     = $this->repository->findNoteByTaskId( $task_id );

        if ( $this->noteOwnerMismatch( $note, $task ) ) {
            $note = null;
        }

        return $this->withNoStore( $this->policy->checkReadPermission( $task_id, $actor_id, $note ) );
    }

    public function checkUpdatePermission( $task_id, $actor_id = null ) {
        $actor_id = null === $actor_id ? get_current_user_id() : (int) $actor_id;

        return $this->withNoStore( $this->policy->checkUpdatePermission( (int) $task_id, $actor_id, null ) );
    }

    /**
     * Replace a note using an expected version compare-and-set.
     *
     * The payload is intentionally accepted as an untyped value so this
     * service remains the validation boundary for non-REST callers as well.
     *
     * @return array|WP_Error
     */
    public function updateNote( $task_id, $data, $actor_id = null ) {
        $task_id  = (int) $task_id;
        $actor_id = null === $actor_id ? get_current_user_id() : (int) $actor_id;
        $validated = $this->validatePayload( $data );

        if ( is_wp_error( $validated ) ) {
            return $this->withNoStore( $validated );
        }

        if ( ! DatabaseContext::beginTransaction() ) {
            return $this->error( 'pandatask_private_note_update_failed', __( 'The working note could not be saved.', 'pandatask' ), 500 );
        }

        try {
            // All note writes and hard task deletes acquire this same task row
            // lock first. This prevents an orphan note/audit race.
            $locked_task = $this->lockTaskForUpdate( $task_id );

            if ( null === $locked_task ) {
                DatabaseContext::rollback();
                return $this->forbidden();
            }

            // Re-read authorization after the lock. Assignments and creator
            // ownership are therefore checked against the current database
            // state, never against a client capability flag or old response.
            $task = $this->taskForAuthorization( $task_id );
            $permission = $this->policy->checkUpdatePermission( $task_id, $actor_id, null );

            if ( true !== $permission ) {
                DatabaseContext::rollback();
                return $this->withNoStore( $permission );
            }

            if ( ! $task || ! isset( $task->creator_id ) || (int) $task->creator_id <= 0 ) {
                DatabaseContext::rollback();
                return $this->forbidden();
            }

            $note = $this->repository->findNoteByTaskId( $task_id );

            if ( $this->noteOwnerMismatch( $note, $task ) ) {
                // Never repair ownership implicitly. The only safe write is to
                // reject a conflicting row without exposing its contents.
                DatabaseContext::rollback();
                return $this->forbidden();
            }

            $current_version = $note ? (int) $note->version : 0;

            if ( $validated['expected_version'] !== $current_version ) {
                DatabaseContext::rollback();

                // Keep the conflict payload limited to version/status. The
                // route's rest_post_dispatch filter supplies no-store on the
                // final HTTP response without adding transport data here.
                return new WP_Error(
                    'pandatask_private_note_conflict',
                    __( 'The working note changed. Reload it before saving.', 'pandatask' ),
                    array(
                        'status'  => 409,
                        'version' => $current_version,
                    )
                );
            }

            $old_content = $note ? (string) $note->content : '';
            $old_assignees = $note ? ! empty( $note->share_with_assignees ) : false;
            $old_supervisors = $note ? ! empty( $note->share_with_supervisors ) : false;
            $content_changed = $old_content !== $validated['content'];
            $audience_changed = $old_assignees !== $validated['share_with_assignees'] || $old_supervisors !== $validated['share_with_supervisors'];

            if ( ! $content_changed && ! $audience_changed ) {
                if ( ! DatabaseContext::commit() ) {
                    throw new \RuntimeException( 'The working note transaction could not be committed.' );
                }

                return $this->getNote( $task_id, $actor_id );
            }

            $new_version = $current_version + 1;
            $now         = gmdate( 'Y-m-d H:i:s' );

            if ( $note ) {
                $saved = $this->repository->updateNote(
                    $task_id,
                    $validated['content'],
                    $validated['share_with_assignees'],
                    $validated['share_with_supervisors'],
                    $new_version,
                    $now
                );
            } else {
                $saved = $this->repository->insertNote(
                    $task_id,
                    (int) $task->creator_id,
                    $validated['content'],
                    $validated['share_with_assignees'],
                    $validated['share_with_supervisors'],
                    $new_version,
                    $now,
                    $now
                );
            }

            if ( ! $saved ) {
                throw new \RuntimeException( 'The working note could not be persisted.' );
            }

            $event = $note ? 'updated' : 'created';

            if ( ! $this->repository->insertAudit(
                $task_id,
                $actor_id,
                $new_version,
                $event,
                $content_changed,
                $old_assignees,
                $validated['share_with_assignees'],
                $old_supervisors,
                $validated['share_with_supervisors'],
                $now
            ) ) {
                throw new \RuntimeException( 'The working note audit could not be persisted.' );
            }

            if ( ! DatabaseContext::commit() ) {
                throw new \RuntimeException( 'The working note transaction could not be committed.' );
            }
        } catch ( \Throwable $exception ) {
            DatabaseContext::rollback();

            return $this->error( 'pandatask_private_note_update_failed', __( 'The working note could not be saved.', 'pandatask' ), 500 );
        }

        return $this->getNote( $task_id, $actor_id );
    }

    private function validatePayload( $data ) {
        if ( ! is_array( $data ) ) {
            return $this->invalidPayload();
        }

        $allowed = array( 'content', 'share_with_assignees', 'share_with_supervisors', 'expected_version' );

        foreach ( array_keys( $data ) as $key ) {
            if ( ! is_string( $key ) || ! in_array( $key, $allowed, true ) ) {
				return $this->invalidPayload( __( 'The working note payload contains an unknown field.', 'pandatask' ) );
            }
        }

        foreach ( $allowed as $key ) {
            if ( ! array_key_exists( $key, $data ) ) {
				return $this->invalidPayload( __( 'The working note payload is missing a required field.', 'pandatask' ) );
            }
        }

        if ( ! is_string( $data['content'] ) ) {
			return $this->invalidPayload( sprintf( /* translators: %s: field name. */ __( '%s must be a string.', 'pandatask' ), 'content' ), 'content' );
        }

        if ( $this->unicodeLength( $data['content'] ) > self::MAX_CONTENT_CHARACTERS ) {
			return $this->invalidPayload( sprintf( /* translators: %d: maximum number of characters. */ __( 'content exceeds the %d character limit.', 'pandatask' ), self::MAX_CONTENT_CHARACTERS ), 'content' );
        }

        foreach ( array( 'share_with_assignees', 'share_with_supervisors' ) as $key ) {
            if ( ! is_bool( $data[ $key ] ) ) {
				return $this->invalidPayload( sprintf( /* translators: %s: field name. */ __( '%s must be a boolean.', 'pandatask' ), $key ), $key );
            }
        }

        if ( ! is_int( $data['expected_version'] ) || $data['expected_version'] < 0 ) {
				return $this->invalidPayload( sprintf( /* translators: %s: field name. */ __( '%s must be a non-negative integer.', 'pandatask' ), 'expected_version' ), 'expected_version' );
        }

        return array(
            'content'                 => TaskDescriptionService::sanitize( $data['content'] ),
            'share_with_assignees'    => $data['share_with_assignees'],
            'share_with_supervisors'  => $data['share_with_supervisors'],
            'expected_version'        => $data['expected_version'],
        );
    }

    private function lockTaskForUpdate( $task_id ) {
        return $this->task_commands->lockTaskForUpdate( $task_id );
    }

    private function taskForAuthorization( $task_id ) {
        return $this->policy->taskForAuthorization( $task_id );
    }

    private function noteOwnerMismatch( $note, $task ) {
        return $note && ( ! $task || ! isset( $task->creator_id ) || (int) $task->creator_id <= 0 || (int) $note->owner_user_id !== (int) $task->creator_id );
    }

    private function buildEnvelope( $task, $note, $can_edit ) {
        $content = $note ? (string) $note->content : '';
        $history = $note ? $this->repository->findAuditByTaskId( (int) $task->id, 50 ) : array();

        return array(
            'private_note' => array(
                'task_id'                 => (int) $task->id,
                'owner_user_id'           => (int) $task->creator_id,
                'content'                 => $content,
                'content_rendered'        => TaskDescriptionService::render( $content ),
                'share_with_assignees'    => $note ? (bool) $note->share_with_assignees : false,
                'share_with_supervisors'  => $note ? (bool) $note->share_with_supervisors : false,
                'version'                 => $note ? (int) $note->version : 0,
                'created_at'              => $note ? $note->created_at : null,
                'updated_at'              => $note ? $note->updated_at : null,
            ),
            'can_edit' => (bool) $can_edit,
            'history'  => $history,
        );
    }

    private function unicodeLength( $value ) {
        if ( function_exists( 'mb_strlen' ) ) {
            return (int) mb_strlen( $value, 'UTF-8' );
        }

        preg_match_all( '/./us', $value, $matches );

        return count( $matches[0] );
    }

    private function invalidPayload( $message = null, $param = null ) {
        return $this->error(
            'rest_invalid_param',
            $message ?: __( 'The working note payload is invalid.', 'pandatask' ),
            400,
            $param ? array( 'param' => $param ) : array()
        );
    }

    private function forbidden() {
        return $this->error( 'pandatask_private_note_forbidden', __( 'You do not have access to this working note.', 'pandatask' ), 403 );
    }

    private function error( $code, $message, $status, $data = array() ) {
        $data = array_merge( array( 'status' => (int) $status ), $data );
        $data['headers'] = array( 'Cache-Control' => 'private, no-store' );

        return new WP_Error( $code, $message, $data );
    }

    private function withNoStore( $error ) {
        if ( true === $error ) {
            return true;
        }

        if ( ! is_wp_error( $error ) ) {
            return $this->forbidden();
        }

        $data = $error->get_error_data();
        $data = is_array( $data ) ? $data : array();
        $data['headers'] = array( 'Cache-Control' => 'private, no-store' );

        return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
    }
}
