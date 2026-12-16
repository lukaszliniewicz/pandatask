<?php
/**
 * Assignment and WordPress user projections for task read results.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Persistence;

/**
 * Attaches assignment projections with a cache limited to one collection.
 */
final class TaskAssignmentHydrator {

	/**
	 * Hydrate the supplied task objects from assignment query results.
	 *
	 * Unknown and null roles retain the repository's assignee interpretation.
	 * This boundary performs WordPress user lookups; repository SQL stays in the caller.
	 * Dates, creator fields and other task storage fields remain untouched.
	 *
	 * @param array<int,object> $tasks           Task objects to mutate.
	 * @param array<int,object> $assignment_rows Assignment query results in order.
	 * @return void
	 */
	public function hydrate_collection( array $tasks, array $assignment_rows ): void {
		$assignments_by_task = array();
		$all_user_ids        = array();

		foreach ( $assignment_rows as $assignment ) {
			$task_id                                    = (int) $assignment->task_id;
			$user_id                                    = (int) $assignment->user_id;
			$role                                       = 'supervisor' === $assignment->role ? 'supervisor' : 'assignee';
			$assignments_by_task[ $task_id ][ $role ][] = $user_id;
			$all_user_ids[]                             = $user_id;
		}

		$all_user_ids = array_values( array_unique( array_filter( $all_user_ids ) ) );

		if ( ! empty( $all_user_ids ) && function_exists( 'cache_users' ) ) {
			cache_users( $all_user_ids );
		}

		$hydrated_users = array();

		foreach ( $tasks as $task ) {
			$task->category_name                                    = $task->category_name ?? null;
			$task_assignments                                       = $assignments_by_task[ (int) $task->id ] ?? array();
			list( $task->assigned_users, $task->assigned_user_ids ) = $this->hydrate_users(
				$task_assignments['assignee'] ?? array(),
				$hydrated_users
			);
			list( $task->supervisor_users, $task->supervisor_user_ids ) = $this->hydrate_users(
				$task_assignments['supervisor'] ?? array(),
				$hydrated_users
			);
		}
	}

	/**
	 * Resolve distinct user IDs, omitting users WordPress cannot find.
	 *
	 * @param array<int,int>    $user_ids       User IDs in assignment order.
	 * @param array<int,object> $hydrated_users Users resolved in this collection.
	 * @return array{0: array<int,object>, 1: array<int,string>} Users and string IDs.
	 */
	private function hydrate_users( array $user_ids, array &$hydrated_users ): array {
		$raw_user_ids   = array_values( array_unique( array_filter( array_map( 'absint', $user_ids ) ) ) );
		$users          = array();
		$final_user_ids = array();

		foreach ( $raw_user_ids as $user_id ) {
			if ( isset( $hydrated_users[ $user_id ] ) ) {
				$users[]          = $hydrated_users[ $user_id ];
				$final_user_ids[] = (string) $user_id;
				continue;
			}

			$user_data = get_userdata( $user_id );

			if ( ! $user_data ) {
				continue;
			}

			$hydrated_user              = (object) array(
				'id'     => (string) $user_id,
				'name'   => $user_data->display_name,
				'avatar' => get_avatar_url(
					$user_id,
					array(
						'size'    => 24,
						'default' => 'mystery',
					)
				),
			);
			$hydrated_users[ $user_id ] = $hydrated_user;
			$users[]                    = $hydrated_user;
			$final_user_ids[]           = (string) $user_id;
		}

		return array( $users, $final_user_ids );
	}
}
