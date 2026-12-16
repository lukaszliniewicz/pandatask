<?php

namespace Pandatask\Application\Task;

use DateTimeImmutable;
use Exception;
use Throwable;
use Pandatask\Application\Security\TaskAccessPolicy;
use Pandatask\Infrastructure\Notifications\EmailNotifier;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\TaskChangeBufferRepository;
use Pandatask\Infrastructure\Persistence\TaskRepository;

/**
 * Persists debounce records with the task mutation, then creates one durable
 * history entry after the quiet period.
 */
final class TaskHistoryBufferService {

    private const QUIET_SECONDS = 300;

    private $repository;

    private $history_service;

    private $task_repository;

	/**
	 * Task read policy used to filter update notification recipients.
	 *
	 * @var TaskAccessPolicy|null
	 */
	private $task_access_policy;

	/**
	 * Construct the buffer service.
	 *
	 * @param object|null           $repository         Buffer repository.
	 * @param object|null           $history_service    History service.
	 * @param object|null           $task_repository    Task repository.
	 * @param TaskAccessPolicy|null $task_access_policy Task read policy.
	 */
	public function __construct( $repository = null, $history_service = null, $task_repository = null, $task_access_policy = null ) {
		$this->repository         = null !== $repository ? $repository : new TaskChangeBufferRepository();
		$this->history_service    = null !== $history_service ? $history_service : new HistoryService();
		$this->task_repository    = null !== $task_repository ? $task_repository : new TaskRepository();
		$this->task_access_policy = $task_access_policy;
	}

    /**
     * Must be called inside the same database transaction as the task change.
     *
     * @param array<array<mixed>> $changes Change records.
     */
    public function buffer( $task_id, $actor_id, array $changes, $comment ): bool {
        if ( $actor_id <= 0 || ( empty( $changes ) && '' === trim( (string) $comment ) ) ) {
            return true;
        }

        $deliver_after = gmdate( 'Y-m-d H:i:s', time() + self::QUIET_SECONDS );

        return $this->repository->append( $task_id, $actor_id, $changes, trim( (string) $comment ), $deliver_after );
    }

    public function schedule( $task_id, $actor_id ) {
		if ( $actor_id <= 0 ) {
			return;
		}

		$this->scheduleProcessing( time() + self::QUIET_SECONDS, $task_id, $actor_id );
	}

	/**
	 * Schedule a near-term retry for a buffer group that failed to process.
	 *
	 * @param int $task_id  Task identifier.
	 * @param int $actor_id Actor identifier.
	 */
	public function scheduleRetry( $task_id, $actor_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		$this->scheduleProcessing( time() + MINUTE_IN_SECONDS, $task_id, $actor_id );
	}

	/**
	 * Schedule buffered processing, replacing any event already queued for
	 * the same task and actor.
	 *
	 * @param int $timestamp Unix timestamp for the event.
	 * @param int $task_id   Task identifier.
	 * @param int $actor_id  Actor identifier.
	 */
	private function scheduleProcessing( $timestamp, $task_id, $actor_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		$args = array( (int) $task_id, (int) $actor_id );
		wp_clear_scheduled_hook( 'pandatask_process_buffered_changes', $args );
		wp_schedule_single_event( $timestamp, 'pandatask_process_buffered_changes', $args );
	}

    /**
     * @return bool True when the group was processed or did not exist.
     */
    public function process( $task_id, $actor_id ): bool {
        if ( ! DatabaseContext::beginTransaction() ) {
            return false;
        }

        $rows = array();
        $legacy_transient_key = 'pandat69_buffered_changes_' . (int) $task_id . '_' . (int) $actor_id;
        $legacy_data = null;

        try {
            $rows = $this->repository->findGroupForUpdate( $task_id, $actor_id );

            if ( empty( $rows ) ) {
                $legacy_data = get_transient( $legacy_transient_key );

                if ( ! is_array( $legacy_data ) ) {
                    DatabaseContext::commit();

                    return true;
                }
            } else {
                $latest_delivery = max( wp_list_pluck( $rows, 'deliver_after' ) );
                $latest_timestamp = ( new DateTimeImmutable( $latest_delivery . ' UTC' ) )->getTimestamp();

                if ( $latest_timestamp > time() ) {
                    DatabaseContext::commit();
					$this->scheduleProcessing( $latest_timestamp, $task_id, $actor_id );

                    return true;
                }
            }

            $task = $this->task_repository->findById( $task_id );

            if ( ! $task ) {
                if ( ! empty( $rows ) && ! $this->repository->deleteIds( wp_list_pluck( $rows, 'id' ) ) ) {
                    throw new Exception( 'Failed to discard buffers for a deleted task.' );
                }

                if ( ! DatabaseContext::commit() ) {
                    throw new Exception( 'Failed to commit deleted-task buffer cleanup.' );
                }

                if ( is_array( $legacy_data ) ) {
                    delete_transient( $legacy_transient_key );
                }

                return true;
            }

            list( $changes, $comment ) = $this->decodeRecords( $rows, $legacy_data );
            $log_changes = $this->aggregateChanges( $changes );

            if (
                ( ! empty( $log_changes ) || '' !== $comment )
                && ! $this->history_service->addEntry(
                    $task_id,
                    $actor_id,
                    'task_updated_multiple',
                    '',
                    wp_json_encode( $log_changes ),
                    $comment
                )
            ) {
                throw new Exception( 'Failed to persist buffered task history.' );
            }

            if ( ! empty( $rows ) && ! $this->repository->deleteIds( wp_list_pluck( $rows, 'id' ) ) ) {
                throw new Exception( 'Failed to remove persisted task buffers.' );
            }

            if ( ! DatabaseContext::commit() ) {
                throw new Exception( 'Failed to commit buffered task history.' );
            }
        } catch ( Throwable $exception ) {
            DatabaseContext::rollback();

            return false;
        }

        if ( is_array( $legacy_data ) ) {
            delete_transient( $legacy_transient_key );
        }

        $this->notifyParticipants( $task, $actor_id, $log_changes, $comment );

        return true;
    }

    public function recoverDue( $limit = 100 ): int {
        $processed = 0;

        foreach ( $this->repository->findDueGroups( $limit ) as $group ) {
            if ( $this->process( (int) $group->task_id, (int) $group->actor_id ) ) {
                $processed++;
            }
        }

        return $processed;
    }

    /**
     * @return array{0:array<array<mixed>>,1:string}
     */
    private function decodeRecords( array $rows, $legacy_data ): array {
        $changes = array();
        $comments = array();

        foreach ( $rows as $row ) {
            $decoded = json_decode( (string) $row->changes, true );

            if ( is_array( $decoded ) ) {
                $changes = array_merge( $changes, $decoded );
            }

            if ( '' !== trim( (string) $row->change_comment ) ) {
                $comments[] = trim( (string) $row->change_comment );
            }
        }

        if ( is_array( $legacy_data ) ) {
            $changes = array_merge( $changes, (array) ( $legacy_data['changes'] ?? array() ) );

            if ( '' !== trim( (string) ( $legacy_data['comment'] ?? '' ) ) ) {
                $comments[] = trim( (string) $legacy_data['comment'] );
            }
        }

        return array( $changes, implode( "\n\n", array_values( array_unique( $comments ) ) ) );
    }

    /**
     * Preserve the first old value and final new value for scalar fields.
     *
     * @param array<array<mixed>> $changes Change records.
     * @return array<string,array<mixed>>
     */
    private function aggregateChanges( array $changes ): array {
        $grouped = array();

        foreach ( $changes as $change ) {
            if ( empty( $change['field'] ) ) {
                continue;
            }

            $grouped[ $change['field'] ][] = $change;
        }

        $result = array();

        foreach ( $grouped as $field => $field_changes ) {
			if ( 'checklist' === $field ) {
				// Each save carries the full checklist before and after it.
				// A burst of ticks aggregates to the first "before" and the
				// last "after" (I-20), with a count summary of the net effect
				// so readers do not have to diff two lists themselves. A
				// burst that ends where it started leaves no entry at all.
				$first_from = reset( $field_changes )['from'] ?? '';
				$last_to    = end( $field_changes )['to'] ?? '';
				$summary    = $this->summarise_checklist( $first_from, $last_to );
				if ( null !== $summary ) {
					$result['checklist'] = array(
						'from'    => $first_from,
						'to'      => $last_to,
						'summary' => $summary,
					);
				}
				continue;
			}

            if ( false !== strpos( $field, '_added' ) || false !== strpos( $field, '_removed' ) ) {
                $value_key = false !== strpos( $field, '_added' ) ? 'to' : 'from';
                $result[ $field ] = array(
                    'values' => array_values( array_unique( wp_list_pluck( $field_changes, $value_key ) ) ),
                );
                continue;
            }

            $first = reset( $field_changes );
            $last = end( $field_changes );
            $result[ $field ] = array(
                'from' => $first['from'] ?? '',
                'to'   => $last['to'] ?? '',
            );
        }

        return $result;
    }

	/**
	 * Net checklist effect between the first buffered "before" list and the
	 * last "after" list, matched by item id.
	 *
	 * @param string $from_json JSON list before the burst.
	 * @param string $to_json   JSON list after the burst.
	 * @return array{checked:int,unchecked:int,added:int,removed:int,edited:int}|null
	 *         Null when the two lists are the same, so the burst records nothing.
	 */
	private function summarise_checklist( $from_json, $to_json ) {
		$from_items = json_decode( (string) $from_json, true );
		$to_items   = json_decode( (string) $to_json, true );

		if ( ! is_array( $from_items ) || ! is_array( $to_items ) ) {
			return null;
		}

		if ( $from_items == $to_items ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Decoded key order may differ between saves of the same list.
			return null;
		}

		$index_by_id = static function ( array $items ) {
			$by_id = array();
			foreach ( $items as $position => $item ) {
				if ( ! is_array( $item ) ) {
					continue;
				}
				$key           = ! empty( $item['id'] ) ? (string) $item['id'] : 'position-' . $position;
				$by_id[ $key ] = $item;
			}
			return $by_id;
		};

		$from_by_id = $index_by_id( $from_items );
		$to_by_id   = $index_by_id( $to_items );

		$summary = array(
			'checked'   => 0,
			'unchecked' => 0,
			'added'     => 0,
			'removed'   => 0,
			'edited'    => 0,
		);

		foreach ( $to_by_id as $key => $item ) {
			if ( ! isset( $from_by_id[ $key ] ) ) {
				++$summary['added'];
				continue;
			}
			$before = $from_by_id[ $key ];
			if ( empty( $before['checked'] ) && ! empty( $item['checked'] ) ) {
				++$summary['checked'];
			} elseif ( ! empty( $before['checked'] ) && empty( $item['checked'] ) ) {
				++$summary['unchecked'];
			}
			if ( ( $before['text'] ?? '' ) !== ( $item['text'] ?? '' ) ) {
				++$summary['edited'];
			}
		}

		foreach ( $from_by_id as $key => $item ) {
			unset( $item );
			if ( ! isset( $to_by_id[ $key ] ) ) {
				++$summary['removed'];
			}
		}

		return $summary;
	}

    private function notifyParticipants( $task, $actor_id, array $log_changes, $comment ) {
        if ( empty( $log_changes ) ) {
            return;
        }

		// Checklist-only bursts are audit history, not mail: ticking items
		// must not email every participant (I-20 review). A burst that mixes
		// checklist with other fields still mails once, and the aggregated
		// email carries the checklist summary line for the checklist part.
		if ( array( 'checklist' ) === array_keys( $log_changes ) ) {
			return;
		}

		$supervisor_ids = array_map( 'intval', (array) ( $task->supervisor_user_ids ?? array() ) );
		$assignee_ids   = array_map( 'intval', (array) ( $task->assigned_user_ids ?? array() ) );
		$creator_id     = (int) ( $task->creator_id ?? 0 );
		$recipients     = array_merge( $assignee_ids, $supervisor_ids, $creator_id > 0 ? array( $creator_id ) : array() );
		$recipients     = array_values( array_unique( array_diff( $recipients, array( (int) $actor_id ) ) ) );
		if ( ! empty( $recipients ) ) {
			$task_access_policy = null !== $this->task_access_policy ? $this->task_access_policy : new TaskAccessPolicy();
			$recipients         = array_values(
				array_filter(
					$recipients,
					static function ( $recipient_id ) use ( $task, $task_access_policy ) {
						return true === $task_access_policy->canReadTask( (int) $task->id, (int) $recipient_id );
					}
				)
			);
		}

		if ( ! empty( $recipients ) ) {
			EmailNotifier::send_aggregated_update_notification( $task->id, $recipients, $actor_id, $log_changes, $comment, $task );
		}
    }
}
