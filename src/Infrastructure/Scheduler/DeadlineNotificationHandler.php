<?php

namespace Pandatask\Infrastructure\Scheduler;

use Pandatask\Application\Security\TaskAccessPolicy;
use Pandatask\Infrastructure\Notifications\BuddyPressNotifier;
use Pandatask\Infrastructure\Notifications\EmailNotifier;
use Pandatask\Infrastructure\Persistence\DeadlineNotificationRepository;

final class DeadlineNotificationHandler {

    public static function init() {
        if ( ! wp_next_scheduled( 'pandat69_check_deadlines' ) ) {
            wp_schedule_event( time(), 'daily', 'pandat69_check_deadlines' );
        }

        add_action( 'pandat69_check_deadlines', array( __CLASS__, 'checkApproachingDeadlines' ) );
        add_action( 'pandat69_check_deadlines', array( __CLASS__, 'checkMissedDeadlines' ) );
    }

    /**
     * Backward-compatible entry point retained for existing cron callbacks.
     */
    public static function check_approaching_deadlines() {
        return self::checkApproachingDeadlines();
    }

    public static function checkApproachingDeadlines() {
		$repository = new DeadlineNotificationRepository();
		$tasks = $repository->findApproaching( wp_date( 'Y-m-d' ) );
		$recipient_map = $repository->findRecipientMap( wp_list_pluck( $tasks, 'id' ), array( 'assignee' ) );
		$stats = array( 'tasks' => count( $tasks ), 'recipients' => 0, 'email_failures' => 0, 'mark_failures' => 0 );

		$task_access_policy = new TaskAccessPolicy();

		foreach ( $tasks as $task ) {
			$state             = self::deadline_state( 'approaching', $task->id, $task->deadline );
			$has_pending_email = false;

			foreach ( $recipient_map[ (int) $task->id ] ?? array() as $user_id ) {
				if ( true !== $task_access_policy->canReadTask( (int) $task->id, (int) $user_id ) ) {
					continue;
				}
				if ( ! get_userdata( $user_id ) ) {
					continue;
				}

				if ( ! in_array( (int) $user_id, $state['emailed_user_ids'], true ) ) {
					$stats['recipients']++;

					if ( EmailNotifier::send_deadline_notification( $task->id, $user_id, $task ) ) {
						$state['emailed_user_ids'][] = (int) $user_id;
						self::save_deadline_state( 'approaching', $task->id, $state );
					} else {
						$stats['email_failures']++;
						$has_pending_email = true;
					}
				}

				if ( ! in_array( (int) $user_id, $state['bp_user_ids'], true ) && BuddyPressNotifier::add_deadline_notification( $task->id, $user_id ) ) {
					$state['bp_user_ids'][] = (int) $user_id;
					self::save_deadline_state( 'approaching', $task->id, $state );
				}
			}

			if ( ! $has_pending_email ) {
				if ( $repository->markApproachingSent( $task->id, $task->deadline ) ) {
					self::clear_deadline_state( 'approaching', $task->id );
				} else {
					++$stats['mark_failures'];
				}
				continue;
			}

			if ( self::record_failed_attempt( 'approaching', $task->id, $state ) < 3 ) {
				continue;
			}

			if ( $repository->markApproachingSent( $task->id, $task->deadline ) ) {
				self::clear_deadline_state( 'approaching', $task->id );
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Required one-time diagnostic after three failed attempts; contains only the task id.
				error_log( 'Pandatask: deadline notification for task ' . (int) $task->id . ' failed after three attempts and was marked sent.' );
			} else {
				++$stats['mark_failures'];
			}
		}

		return $stats;
    }

    /**
     * Backward-compatible entry point retained for existing cron callbacks.
     */
    public static function check_missed_deadlines() {
        return self::checkMissedDeadlines();
    }

    public static function checkMissedDeadlines() {
		$repository = new DeadlineNotificationRepository();
		$tasks = $repository->findMissed( wp_date( 'Y-m-d' ) );
		$recipient_map = $repository->findRecipientMap( wp_list_pluck( $tasks, 'id' ), array( 'assignee', 'supervisor' ) );
		$stats = array( 'tasks' => count( $tasks ), 'recipients' => 0, 'email_failures' => 0, 'mark_failures' => 0 );

		$task_access_policy = new TaskAccessPolicy();

		foreach ( $tasks as $task ) {
			$state             = self::deadline_state( 'missed', $task->id, $task->deadline );
			$has_pending_email = false;

			foreach ( $recipient_map[ (int) $task->id ] ?? array() as $user_id ) {
				if ( true !== $task_access_policy->canReadTask( (int) $task->id, (int) $user_id ) ) {
					continue;
				}
				if ( ! get_userdata( $user_id ) ) {
					continue;
				}

				if ( ! in_array( (int) $user_id, $state['emailed_user_ids'], true ) ) {
					$stats['recipients']++;

					if ( EmailNotifier::send_missed_deadline_notification( $task->id, $user_id, $task ) ) {
						$state['emailed_user_ids'][] = (int) $user_id;
						self::save_deadline_state( 'missed', $task->id, $state );
					} else {
						$stats['email_failures']++;
						$has_pending_email = true;
					}
				}
			}

			if ( ! $has_pending_email ) {
				if ( $repository->markMissedSent( $task->id, $task->deadline ) ) {
					self::clear_deadline_state( 'missed', $task->id );
				} else {
					++$stats['mark_failures'];
				}
				continue;
			}

			if ( self::record_failed_attempt( 'missed', $task->id, $state ) < 3 ) {
				continue;
			}

			if ( $repository->markMissedSent( $task->id, $task->deadline ) ) {
				self::clear_deadline_state( 'missed', $task->id );
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Required one-time diagnostic after three failed attempts; contains only the task id.
				error_log( 'Pandatask: deadline notification for task ' . (int) $task->id . ' failed after three attempts and was marked sent.' );
			} else {
				++$stats['mark_failures'];
			}
		}

		return $stats;
    }

	/**
	 * Build the reminder state option key for a task and kind.
	 *
	 * @param string     $kind    Reminder kind, approaching or missed.
	 * @param int|string $task_id Task ID.
	 * @return string Option key.
	 */
	private static function deadline_option_key( $kind, $task_id ) {
		return 'pandat69_deadline_' . $kind . '_' . (int) $task_id;
	}

	/**
	 * Load reminder state for a task deadline, starting fresh after a change.
	 *
	 * @param string     $kind     Reminder kind, approaching or missed.
	 * @param int|string $task_id  Task ID.
	 * @param string     $deadline Current task deadline in YYYY-MM-DD format.
	 * @return array{deadline:string,attempts:int,emailed_user_ids:array<int,int>,bp_user_ids:array<int,int>} Reminder state.
	 */
	private static function deadline_state( $kind, $task_id, $deadline ) {
		$state    = get_option( self::deadline_option_key( $kind, $task_id ), array() );
		$deadline = (string) $deadline;
		if ( ! is_array( $state ) || (string) ( $state['deadline'] ?? '' ) !== $deadline ) {
			return array(
				'deadline'         => $deadline,
				'attempts'         => 0,
				'emailed_user_ids' => array(),
				'bp_user_ids'      => array(),
			);
		}
		$emailed_user_ids = $state['emailed_user_ids'] ?? array();
		$emailed_user_ids = is_array( $emailed_user_ids ) ? array_map( 'intval', $emailed_user_ids ) : array();
		$bp_user_ids      = $state['bp_user_ids'] ?? array();
		$bp_user_ids      = is_array( $bp_user_ids ) ? array_map( 'intval', $bp_user_ids ) : array();
		return array(
			'deadline'         => $deadline,
			'attempts'         => (int) ( $state['attempts'] ?? 0 ),
			'emailed_user_ids' => $emailed_user_ids,
			'bp_user_ids'      => $bp_user_ids,
		);
	}

	/**
	 * Save reminder state for a task and kind without autoloading it.
	 *
	 * @param string     $kind    Reminder kind, approaching or missed.
	 * @param int|string $task_id Task ID.
	 * @param array      $state   Reminder state.
	 * @return void
	 */
	private static function save_deadline_state( $kind, $task_id, $state ) {
		update_option( self::deadline_option_key( $kind, $task_id ), $state, false );
	}

	/**
	 * Record one failed notification attempt for a task deadline.
	 *
	 * @param string     $kind    Reminder kind, approaching or missed.
	 * @param int|string $task_id Task ID.
	 * @param array      $state   Reminder state.
	 * @return int Attempt count including this failure.
	 */
	private static function record_failed_attempt( $kind, $task_id, $state ) {
		$state['attempts'] = (int) $state['attempts'] + 1;
		self::save_deadline_state( $kind, $task_id, $state );
		return $state['attempts'];
	}

	/**
	 * Delete reminder state once a task deadline is marked sent.
	 *
	 * @param string     $kind    Reminder kind, approaching or missed.
	 * @param int|string $task_id Task ID.
	 * @return void
	 */
	private static function clear_deadline_state( $kind, $task_id ) {
		delete_option( self::deadline_option_key( $kind, $task_id ) );
	}

    public static function deactivate() {
        wp_clear_scheduled_hook( 'pandat69_check_deadlines' );
    }
}
