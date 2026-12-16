<?php

namespace Pandatask\Bootstrap;

use Pandatask\Application\Task\TaskHistoryBufferService;
use Pandatask\Application\Task\TaskMutationService;
use Pandatask\Http\Rest\V1\IdempotencyMiddleware;
use Pandatask\Infrastructure\Scheduler\DeadlineNotificationHandler;

final class CronRegistrar {

    private $task_mutation_service;

	/**
	 * Buffered-changes scheduler, created on the first failed run.
	 *
	 * @var TaskHistoryBufferService|null
	 */
	private $history_buffer_service;

	/**
	 * Create the cron registrar.
	 *
	 * @param TaskMutationService|null      $task_mutation_service  Task mutation service.
	 * @param TaskHistoryBufferService|null $history_buffer_service Buffer service.
	 */
	public function __construct( $task_mutation_service = null, $history_buffer_service = null ) {
		$this->task_mutation_service  = null !== $task_mutation_service ? $task_mutation_service : new TaskMutationService();
		$this->history_buffer_service = $history_buffer_service;
    }

    public function register() {
        add_action( 'init', array( $this, 'registerSchedulers' ) );
        add_action( 'init', array( $this, 'initializeDeadlineNotifications' ) );
		add_action( 'pandat69_daily_task_start_check', array( $this, 'runDailyTaskStartCheck' ), 10, 1 );
        add_action( 'pandat69_check_recurring_tasks', array( $this, 'runRecurringTaskCheck' ) );
        add_action( 'pandatask_process_buffered_changes', array( $this, 'processBufferedChanges' ), 10, 2 );
        add_action( 'pandatask_recover_change_buffers', array( $this, 'recoverBufferedChanges' ) );
        add_action( 'pandatask_cleanup_idempotency_locks', array( $this, 'cleanupIdempotencyLocks' ) );
    }

    public function registerSchedulers() {
        if ( ! wp_next_scheduled( 'pandat69_daily_task_start_check' ) ) {
            wp_schedule_event( time(), 'daily', 'pandat69_daily_task_start_check' );
        }

        if ( ! wp_next_scheduled( 'pandat69_check_recurring_tasks' ) ) {
            wp_schedule_event( time(), 'daily', 'pandat69_check_recurring_tasks' );
        }

        if ( ! wp_next_scheduled( 'pandatask_recover_change_buffers' ) ) {
            wp_schedule_event( time(), 'hourly', 'pandatask_recover_change_buffers' );
        }

        if ( ! wp_next_scheduled( 'pandatask_cleanup_idempotency_locks' ) ) {
            wp_schedule_event( time(), 'hourly', 'pandatask_cleanup_idempotency_locks' );
        }
    }

    public function initializeDeadlineNotifications() {
        DeadlineNotificationHandler::init();
    }

	public function runDailyTaskStartCheck( $after_id = 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid,Squiz.Commenting.FunctionComment.Missing -- Preserve the existing camelCase API without a docblock.
		$result = $this->task_mutation_service->checkTasksToStart( (int) $after_id );

		if ( is_array( $result ) && ! empty( $result['has_more'] ) ) {
			wp_schedule_single_event( time(), 'pandat69_daily_task_start_check', array( (int) ( $result['next_after_id'] ?? 0 ) ) );
		}
    }

    public function runRecurringTaskCheck() {
        $this->task_mutation_service->rollOverCompletedRecurringTasks();
    }

    public function processBufferedChanges( $task_id, $user_id ) {
        if ( ! $this->task_mutation_service->processBufferedChanges( $task_id, $user_id ) ) {
			if ( null === $this->history_buffer_service ) {
				$this->history_buffer_service = new TaskHistoryBufferService();
			}
			$this->history_buffer_service->scheduleRetry( $task_id, $user_id );
        }
    }

    public function recoverBufferedChanges() {
        $this->task_mutation_service->recoverBufferedChanges();
    }

    public function cleanupIdempotencyLocks() {
        IdempotencyMiddleware::cleanupExpiredLocks();
    }
}
