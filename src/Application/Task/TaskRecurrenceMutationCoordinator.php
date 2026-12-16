<?php
/**
 * Coordinates recurrence-service calls at task mutation boundaries.
 *
 * @package Pandatask\Application\Task
 */

namespace Pandatask\Application\Task;

use WP_Error;

/** Select recurrence operations at the task mutation boundary. */
final class TaskRecurrenceMutationCoordinator {

	/**
	 * A recurrence service or duck-typed test double, resolved only when needed.
	 *
	 * @var object|null
	 */
	private $recurrence_service;

	/**
	 * Calculator forwarded to a lazily created recurrence service.
	 *
	 * @var object|null
	 */
	private $recurrence_calculator;

	/**
	 * Create a recurrence mutation coordinator.
	 *
	 * @param object|null $recurrence_service Optional recurrence service or test double.
	 * @param object|null $recurrence_calculator Optional recurrence date calculator.
	 */
	public function __construct( $recurrence_service = null, $recurrence_calculator = null ) {
		$this->recurrence_service    = $recurrence_service;
		$this->recurrence_calculator = $recurrence_calculator;
	}

	/**
	 * Attach a newly created recurring task while its caller-owned transaction is open.
	 *
	 * @param int   $task_id       Created task ID.
	 * @param int   $actor_id      Actor performing the mutation.
	 * @param mixed $is_recurring Whether recurrence is enabled for the created task.
	 * @return void
	 */
	public function attach_created_task( $task_id, $actor_id, $is_recurring ) {
		if ( $is_recurring ) {
			$this->get_service()->attachTask( $task_id, $actor_id );
		}
	}

	/**
	 * Lock a recurring series inside the caller-owned task transaction.
	 *
	 * @param int               $task_id                  Task whose series is being changed.
	 * @param object|null|false $current_task             Current task record, if found.
	 * @param string            $scope                    Requested recurrence scope.
	 * @param mixed             $expected_series_version Expected series version, when supplied.
	 * @param int               $actor_id                 Actor performing the mutation.
	 * @return object|WP_Error|null Series record or error for a recurring task; null for an ordinary task.
	 */
	public function lock_for_update( $task_id, $current_task, $scope, $expected_series_version, $actor_id ) {
		if ( ! empty( $current_task->recurrence_series_id ) ) {
			return $this->get_service()->lockForUpdate( $task_id, $scope, $expected_series_version, $actor_id );
		}

		return null;
	}

	/**
	 * Sync future series defaults after task fields and assignments are written, before commit.
	 *
	 * @param int               $task_id          Updated task ID.
	 * @param object|null|false $series           Locked series record, if the task belongs to one.
	 * @param string            $scope            Requested recurrence scope.
	 * @param int               $actor_id         Actor performing the mutation.
	 * @param bool              $schedule_changed Whether recurrence scheduling inputs changed.
	 * @param array             $data             Validated update data.
	 * @return void
	 */
	public function sync_updated_task( $task_id, $series, $scope, $actor_id, $schedule_changed, array $data ) {
		if ( $series && 'future' === $scope ) {
			$this->get_service()->syncTemplate( $task_id, $series, $actor_id, $schedule_changed, $data['is_recurring'] ?? null );
		} elseif ( ! $series && ! empty( $data['is_recurring'] ) ) {
			$this->get_service()->attachTask( $task_id, $actor_id );
		}
	}

	/**
	 * Advance a recurring task after its completion transaction and event dispatch.
	 *
	 * @param int               $task_id       Completed task ID.
	 * @param int               $actor_id      Actor performing the mutation.
	 * @param bool              $is_completing Whether this mutation transitions the task to completed.
	 * @param object|null|false $updated_task  Updated task record, if found.
	 * @return void
	 */
	public function advance_completed_task( $task_id, $actor_id, $is_completing, $updated_task ) {
		if ( $is_completing && ! empty( $updated_task->recurrence_series_id ) ) {
			$this->get_service()->advance( $task_id, $actor_id );
		}
	}

	/**
	 * Delete or skip a recurrence occurrence through the service's serialized advance path.
	 *
	 * A system actor (account deletion) passes actor 0 with $system_actor
	 * so the service skips its interactive permission check; ordinary
	 * callers keep the exact five-argument advance call.
	 *
	 * @param int         $task_id      Task occurrence ID.
	 * @param int         $actor_id     Actor performing the mutation.
	 * @param string|null $scope        Requested recurring deletion scope.
	 * @param bool        $system_actor Whether this is a trusted system deletion.
	 * @return true|WP_Error True on a non-error service result, or the original service error.
	 */
	public function delete_occurrence( $task_id, $actor_id, $scope, $system_actor = false ) {
		$skip   = ! in_array( $scope, array( 'following', 'future' ), true );
		$stop   = in_array( $scope, array( 'following', 'future', 'all', 'series' ), true );
		$result = $system_actor
			? $this->get_service()->advance( $task_id, $actor_id, true, $skip, $stop, true )
			: $this->get_service()->advance( $task_id, $actor_id, true, $skip, $stop );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return true;
	}

	/**
	 * Process recurrence series that are due.
	 *
	 * @return array Due recurrence result statistics.
	 */
	public function run_due() {
		return $this->get_service()->runDue();
	}

	/**
	 * Resolve the recurrence service, preserving injected duck-typed test doubles.
	 *
	 * @return object Recurrence service.
	 */
	private function get_service() {
		if ( ! $this->recurrence_service ) {
			$this->recurrence_service = new TaskRecurrenceService( null, null, null, null, null, null, null, null, $this->recurrence_calculator );
		}

		return $this->recurrence_service;
	}
}
