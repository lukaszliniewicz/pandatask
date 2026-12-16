<?php

/**
 * Characterize public TaskRepository read hydration without WordPress or a database.
 *
 * Run with: php tests/task-repository-hydration.php
 */

namespace Pandatask\Infrastructure\Persistence {
	final class DatabaseContext {
		public static function getDbPrefix() {
			return 'wp_pandat69_';
		}
	}
}

namespace {
	if ( ! function_exists( 'absint' ) ) {
		function absint( $value ) {
			return abs( (int) $value );
		}
	}

	if ( ! function_exists( 'wp_list_pluck' ) ) {
		function wp_list_pluck( $list, $field ) {
			$values = array();

			foreach ( (array) $list as $item ) {
				if ( is_object( $item ) && isset( $item->{$field} ) ) {
					$values[] = $item->{$field};
				} elseif ( is_array( $item ) && array_key_exists( $field, $item ) ) {
					$values[] = $item[ $field ];
				}
			}

			return $values;
		}
	}

	if ( ! function_exists( 'cache_users' ) ) {
		function cache_users( $user_ids ) {
			$GLOBALS['task_repository_hydration_cache_batches'][] = array_values( $user_ids );
		}
	}

	if ( ! function_exists( 'get_userdata' ) ) {
		function get_userdata( $user_id ) {
			$user_id = (int) $user_id;
			$GLOBALS['task_repository_hydration_userdata_calls'][] = $user_id;

			return $GLOBALS['task_repository_hydration_users'][ $user_id ] ?? false;
		}
	}

	if ( ! function_exists( 'get_avatar_url' ) ) {
		function get_avatar_url( $user_id, $args = array() ) {
			$user_id = (int) $user_id;
			$GLOBALS['task_repository_hydration_avatar_calls'][] = array( $user_id, $args );

			return 'https://example.test/avatar/' . $user_id;
		}
	}

	final class TaskRepositoryHydrationWpdb {
		public $users = 'wp_users';
		public $query_log = array();

		private $expected_queries = array();
		private $result_rows = array();
		private $row_results = array();

		public function expect_read( $expected_queries, $result_rows = array(), $row_results = array() ) {
			$this->expected_queries = array_values( $expected_queries );
			$this->result_rows = $result_rows;
			$this->row_results = $row_results;
			$this->query_log = array();
		}

		public function pending_queries() {
			return $this->expected_queries;
		}

		public function prepare( $query, ...$args ) {
			$index = 0;

			return preg_replace_callback(
				'/%[ds]/',
				static function ( $match ) use ( $args, &$index ) {
					if ( ! array_key_exists( $index, $args ) ) {
						throw new \RuntimeException( 'The fake wpdb received too few prepare arguments.' );
					}

					$argument = $args[ $index++ ];

					return '%d' === $match[0]
						? (string) (int) $argument
						: "'" . addslashes( (string) $argument ) . "'";
				},
				$query
			);
		}

		public function get_results( $query ) {
			$query_type = $this->record_query( 'get_results', $query );

			return array_key_exists( $query_type, $this->result_rows ) ? $this->result_rows[ $query_type ] : array();
		}

		public function get_row( $query ) {
			$query_type = $this->record_query( 'get_row', $query );

			return $this->row_results[ $query_type ] ?? null;
		}

		private function record_query( $method, $query ) {
			$query_type = $this->classify_query( $query );
			$actual = $method . ':' . $query_type;
			$expected = array_shift( $this->expected_queries );
			$this->query_log[] = $actual;

			if ( $actual !== $expected ) {
				throw new \RuntimeException(
					'Unexpected wpdb query dispatch: expected ' . ( $expected ?? '(none)' ) . ', received ' . $actual . '.'
				);
			}

			return $query_type;
		}

		private function classify_query( $query ) {
			if ( false !== strpos( $query, 'r.predecessor_id IN' ) ) {
				return 'successor_relationships';
			}

			if ( false !== strpos( $query, 'FROM wp_pandat69_task_relationships r' ) ) {
				return 'relationships';
			}

			if ( false !== strpos( $query, 'FROM wp_pandat69_assignments' ) ) {
				return 'assignments';
			}

			if ( false !== strpos( $query, 'FROM wp_pandat69_tasks t' ) && false !== strpos( $query, 'WHERE t.follow_up_of_task_id' ) ) {
				return 'follow_ups';
			}

			if ( false !== strpos( $query, 'FROM wp_pandat69_tasks t' ) && false !== strpos( $query, 'WHERE t.id =' ) ) {
				return 'task_by_id';
			}

			return 'unexpected';
		}
	}

	$GLOBALS['task_repository_hydration_cache_batches'] = array();
	$GLOBALS['task_repository_hydration_userdata_calls'] = array();
	$GLOBALS['task_repository_hydration_avatar_calls'] = array();
	$GLOBALS['task_repository_hydration_users'] = array();
	$GLOBALS['wpdb'] = new TaskRepositoryHydrationWpdb();

	require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/TaskAssignmentHydrator.php';
	require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/TaskRepository.php';

	$failures = array();
	$assert = static function ( $condition, $message ) use ( &$failures ) {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};
	$assert_same = static function ( $expected, $actual, $message ) use ( $assert ) {
		$assert( $expected === $actual, $message );
	};
	$assert_read = static function ( $expected_queries, $label ) use ( $assert_same ) {
		global $wpdb;

		$assert_same( $expected_queries, $wpdb->query_log, $label . ' must dispatch the expected query classes in order.' );
		$assert_same( array(), $wpdb->pending_queries(), $label . ' must consume every expected query.' );
	};
	$reset_user_calls = static function () {
		$GLOBALS['task_repository_hydration_cache_batches'] = array();
		$GLOBALS['task_repository_hydration_userdata_calls'] = array();
		$GLOBALS['task_repository_hydration_avatar_calls'] = array();
	};

	$repository = new \Pandatask\Infrastructure\Persistence\TaskRepository();
	$shared_metadata = (object) array( 'source' => 'fixture', 'retained' => true );
	$raw_null_fields = array(
		'start_date' => null,
		'deadline' => null,
		'completed_at' => null,
		'checklist_json' => null,
		'recurrence_series_id' => null,
		'recurrence_sequence' => null,
		'recurrence_scheduled_start' => null,
		'private_note' => null,
	);
	$first_task = (object) array_merge(
		array(
			'id' => '101',
			'name' => 'First follow-up',
			'board_name' => 'board-a',
			'follow_up_of_task_id' => '500',
			'creator_id' => null,
			'category_name' => 'Operations',
			'status' => 'pending',
			'archived' => '0',
			'created_at' => '2026-10-01 09:00:00',
			'custom_metadata' => $shared_metadata,
		),
		$raw_null_fields
	);
	$second_task = (object) array(
		'id' => '102',
		'name' => 'Second follow-up',
		'board_name' => 'board-a',
		'follow_up_of_task_id' => '500',
		'creator_id' => 44,
		'category_name' => 'Research',
		'status' => 'pending',
		'archived' => '0',
		'created_at' => '2026-10-01 10:00:00',
	);
	$third_task = (object) array_merge(
		array(
			'id' => '103',
			'name' => 'Unassigned follow-up',
			'board_name' => 'board-a',
			'follow_up_of_task_id' => '500',
			'creator_id' => null,
			'status' => 'pending',
			'archived' => '0',
			'created_at' => '2026-10-01 11:00:00',
		),
		$raw_null_fields
	);

	$GLOBALS['task_repository_hydration_users'] = array(
		7 => (object) array( 'ID' => 7, 'display_name' => 'Shared User' ),
		9 => (object) array( 'ID' => 9, 'display_name' => 'Nine User' ),
		12 => (object) array( 'ID' => 12, 'display_name' => 'Reviewer User' ),
		31 => (object) array( 'ID' => 31, 'display_name' => 'Unlabeled Role User' ),
	);

	$wpdb = $GLOBALS['wpdb'];
	$wpdb->expect_read(
		array( 'get_results:follow_ups', 'get_results:relationships', 'get_results:successor_relationships', 'get_results:assignments' ),
		array(
			'follow_ups' => array( $first_task, $second_task, $third_task ),
			'relationships' => array(
				(object) array( 'task_id' => '101', 'id' => '901', 'name' => 'Earlier task', 'status' => 'pending', 'archived' => '0' ),
				(object) array( 'task_id' => '102', 'id' => '902', 'name' => 'Finished task', 'status' => 'done', 'archived' => '0' ),
			),
			'assignments' => array(
				(object) array( 'task_id' => '101', 'user_id' => '31', 'role' => null ),
				(object) array( 'task_id' => '101', 'user_id' => '-9', 'role' => 'assignee' ),
				(object) array( 'task_id' => '101', 'user_id' => '0', 'role' => 'assignee' ),
				(object) array( 'task_id' => '101', 'user_id' => '7', 'role' => 'assignee' ),
				(object) array( 'task_id' => '101', 'user_id' => '9', 'role' => 'assignee' ),
				(object) array( 'task_id' => '101', 'user_id' => '12', 'role' => 'reviewer' ),
				(object) array( 'task_id' => '101', 'user_id' => '7', 'role' => 'supervisor' ),
				(object) array( 'task_id' => '101', 'user_id' => '999', 'role' => 'supervisor' ),
				(object) array( 'task_id' => '102', 'user_id' => '7', 'role' => 'assignee' ),
				(object) array( 'task_id' => '102', 'user_id' => '7', 'role' => 'supervisor' ),
			),
		)
	);
	$reset_user_calls();
	$follow_ups = $repository->findFollowUps( 500 );

	$assert_read(
		array( 'get_results:follow_ups', 'get_results:relationships', 'get_results:successor_relationships', 'get_results:assignments' ),
		'Nonempty findFollowUps'
	);
	$assert_same( array( $first_task, $second_task, $third_task ), $follow_ups, 'findFollowUps must preserve task object identity and result order.' );
	$assert_same( array( 901 ), $first_task->predecessor_ids, 'The first task must receive its dependency ID projection.' );
	$assert_same( 1, $first_task->blocking_predecessor_count, 'The first task must retain its active dependency projection.' );
	$assert_same( true, $first_task->is_blocked, 'An active predecessor must mark the first task blocked.' );
	$assert_same( array( 902 ), $second_task->predecessor_ids, 'The second task must receive its dependency ID projection.' );
	$assert_same( 0, $second_task->blocking_predecessor_count, 'A completed predecessor must not block the second task.' );
	$assert_same( false, $second_task->is_blocked, 'A completed predecessor must leave the second task unblocked.' );
	$assert_same( array(), $third_task->predecessors, 'A task without dependencies must receive an empty predecessor projection.' );
	$assert_same( array(), $third_task->predecessor_ids, 'A task without dependencies must receive empty predecessor IDs.' );
	$assert_same( 0, $third_task->blocking_predecessor_count, 'A task without dependencies must have no blockers.' );
	$assert_same( false, $third_task->is_blocked, 'A task without dependencies must be unblocked.' );
	$assert_same( 'Operations', $first_task->category_name, 'A populated category projection must be preserved.' );
	$assert_same( 'Research', $second_task->category_name, 'A second populated category projection must be preserved.' );
	$assert_same( null, $third_task->category_name, 'An absent category projection must become null.' );
	$assert_same( null, $first_task->creator_id, 'findFollowUps must preserve a null creator ID.' );
	$assert_same( $shared_metadata, $first_task->custom_metadata, 'Hydration must preserve unrelated task fields and their object identity.' );
	foreach ( array_keys( $raw_null_fields ) as $field ) {
		$assert_same( null, $first_task->{$field}, 'findFollowUps must preserve raw null field ' . $field . '.' );
		$assert_same( null, $third_task->{$field}, 'findFollowUps must preserve raw null field ' . $field . ' on every task.' );
	}

	$assert_same( array( '31', '9', '7', '12' ), $first_task->assigned_user_ids, 'Assignee IDs must be positive, deduplicated strings after hydration; null and unknown roles map to assignee.' );
	$assert_same( array( '7' ), $first_task->supervisor_user_ids, 'Supervisor IDs must remain separate and omit nonexistent WordPress users.' );
	$assert_same( array( '7' ), $second_task->assigned_user_ids, 'A repeated user must remain an assignee on another task.' );
	$assert_same( array( '7' ), $second_task->supervisor_user_ids, 'A repeated user must remain a supervisor on another task.' );
	$assert_same( array(), $third_task->assigned_user_ids, 'A task without assignments must receive empty assignee IDs.' );
	$assert_same( array(), $third_task->supervisor_user_ids, 'A task without assignments must receive empty supervisor IDs.' );
	$assert_same( array(), $third_task->assigned_users, 'A task without assignments must receive an empty assignee projection.' );
	$assert_same( array(), $third_task->supervisor_users, 'A task without assignments must receive an empty supervisor projection.' );
	$assert_same( array( 31, -9, 7, 9, 12, 999 ), $GLOBALS['task_repository_hydration_cache_batches'][0] ?? null, 'cache_users must receive one first-seen, raw-ID-deduplicated batch for the collection.' );
	$assert_same( 1, count( $GLOBALS['task_repository_hydration_cache_batches'] ), 'cache_users must be called once for the collection.' );
	$assert_same( array( 31, 9, 7, 12, 999 ), $GLOBALS['task_repository_hydration_userdata_calls'], 'Each valid or missing user ID must be looked up at most once across tasks and roles.' );
	$assert_same( array( 31, 9, 7, 12 ), array_map( static function ( $call ) { return $call[0]; }, $GLOBALS['task_repository_hydration_avatar_calls'] ), 'Only existing users must receive one avatar lookup across tasks and roles.' );
	$assert_same( array( 'Unlabeled Role User', 'Nine User', 'Shared User', 'Reviewer User' ), array_map( static function ( $user ) { return $user->name; }, $first_task->assigned_users ), 'Hydrated assignees must expose their display names in assignment order.' );
	foreach ( $GLOBALS['task_repository_hydration_avatar_calls'] as $avatar_call ) {
		$assert_same( array( 'size' => 24, 'default' => 'mystery' ), $avatar_call[1], 'Avatar options must retain the established size and default.' );
	}
	$assert_same( '7', $first_task->assigned_users[2]->id, 'Hydrated user IDs must be strings.' );
	$assert_same( 'https://example.test/avatar/7', $first_task->assigned_users[2]->avatar, 'Hydrated users must expose the avatar URL.' );
	$assert_same( $first_task->assigned_users[2], $first_task->supervisor_users[0], 'A shared user projection must be reused within one collection.' );

	$changed_task = (object) array_merge(
		array(
			'id' => '101',
			'name' => 'Updated detail read',
			'board_name' => 'board-a',
			'creator_id' => null,
			'status' => 'pending',
			'archived' => '0',
		),
		$raw_null_fields
	);
	$GLOBALS['task_repository_hydration_users'][7]->display_name = 'Freshly Renamed User';
	$wpdb->expect_read(
		array( 'get_row:task_by_id', 'get_results:relationships', 'get_results:successor_relationships', 'get_results:assignments' ),
		array(
			'relationships' => array(
				(object) array( 'task_id' => '101', 'id' => '901', 'name' => 'Earlier task', 'status' => 'pending', 'archived' => '0' ),
			),
			'assignments' => array(
				(object) array( 'task_id' => '101', 'user_id' => '7', 'role' => 'assignee' ),
				(object) array( 'task_id' => '101', 'user_id' => '7', 'role' => 'supervisor' ),
			),
		),
		array( 'task_by_id' => $changed_task )
	);
	$reset_user_calls();
	$found_by_id = $repository->findById( 101 );

	$assert_read(
		array( 'get_row:task_by_id', 'get_results:relationships', 'get_results:successor_relationships', 'get_results:assignments' ),
		'findById'
	);
	$assert_same( $changed_task, $found_by_id, 'findById must preserve the returned task object identity.' );
	$assert_same( 0, $found_by_id->creator_id, 'findById must retain its current null creator-to-zero behavior.' );
	$assert_same( null, $found_by_id->category_name, 'findById must project an absent category as null.' );
	$assert_same( array( '7' ), $found_by_id->assigned_user_ids, 'findById must expose string assignee IDs.' );
	$assert_same( array( '7' ), $found_by_id->supervisor_user_ids, 'findById must expose string supervisor IDs.' );
	$assert_same( 'Freshly Renamed User', $found_by_id->assigned_users[0]->name, 'A later read on the same repository must load the changed display name.' );
	$assert_same( array( 7 ), $GLOBALS['task_repository_hydration_userdata_calls'], 'A later read must perform a fresh user lookup rather than retain the previous collection cache.' );
	$assert_same( array( 7 ), array_map( static function ( $call ) { return $call[0]; }, $GLOBALS['task_repository_hydration_avatar_calls'] ), 'A later read must perform one fresh avatar lookup.' );
	$assert_same( array( array( 7 ) ), $GLOBALS['task_repository_hydration_cache_batches'], 'findById must batch its assignment IDs once.' );
	foreach ( array_keys( $raw_null_fields ) as $field ) {
		$assert_same( null, $found_by_id->{$field}, 'findById must preserve raw null field ' . $field . '.' );
	}

	$unassigned_task = (object) array(
		'id' => '104',
		'name' => 'No assignments',
		'board_name' => 'board-a',
		'creator_id' => 55,
		'status' => 'pending',
		'archived' => '0',
	);
	$wpdb->expect_read(
		array( 'get_results:follow_ups', 'get_results:relationships', 'get_results:successor_relationships', 'get_results:assignments' ),
		array(
			'follow_ups' => array( $unassigned_task ),
			'relationships' => array(),
			'assignments' => array(),
		)
	);
	$reset_user_calls();
	$unassigned_results = $repository->findFollowUps( 501 );
	$assert_read(
		array( 'get_results:follow_ups', 'get_results:relationships', 'get_results:successor_relationships', 'get_results:assignments' ),
		'findFollowUps with no assignments'
	);
	$assert_same( array( $unassigned_task ), $unassigned_results, 'A task with no assignments must still be returned.' );
	$assert_same( array(), $unassigned_task->assigned_users, 'A task with no assignments must have an empty assignee projection.' );
	$assert_same( array(), $unassigned_task->assigned_user_ids, 'A task with no assignments must have empty assignee IDs.' );
	$assert_same( array(), $unassigned_task->supervisor_users, 'A task with no assignments must have an empty supervisor projection.' );
	$assert_same( array(), $unassigned_task->supervisor_user_ids, 'A task with no assignments must have empty supervisor IDs.' );
	$assert_same( array(), $GLOBALS['task_repository_hydration_cache_batches'], 'cache_users must not run when the collection has no assignments.' );
	$assert_same( array(), $GLOBALS['task_repository_hydration_userdata_calls'], 'No user lookups must run when the collection has no assignments.' );
	$assert_same( array(), $GLOBALS['task_repository_hydration_avatar_calls'], 'No avatar lookups must run when the collection has no assignments.' );

	$wpdb->expect_read(
		array( 'get_results:follow_ups', 'get_results:relationships', 'get_results:successor_relationships', 'get_results:assignments' ),
		array( 'follow_ups' => array( $unassigned_task ), 'relationships' => array(), 'assignments' => null )
	);
	$reset_user_calls();
	$null_assignment_results = $repository->findFollowUps( 501 );
	$assert_read( array( 'get_results:follow_ups', 'get_results:relationships', 'get_results:successor_relationships', 'get_results:assignments' ), 'Null assignment query result' );
	$assert_same( array( $unassigned_task ), $null_assignment_results, 'Null assignment results must not lose the task collection.' );
	$assert_same( array(), $unassigned_task->assigned_user_ids, 'Null assignment results must retain empty assignment projections.' );
	$assert_same( array(), $GLOBALS['task_repository_hydration_userdata_calls'], 'Null assignment results must not look up users.' );

	$wpdb->expect_read(
		array( 'get_results:follow_ups' ),
		array( 'follow_ups' => array() )
	);
	$reset_user_calls();
	$empty_results = $repository->findFollowUps( 502 );
	$assert_read( array( 'get_results:follow_ups' ), 'Empty findFollowUps' );
	$assert_same( array(), $empty_results, 'An empty task collection must be returned unchanged.' );
	$assert_same( array(), $GLOBALS['task_repository_hydration_cache_batches'], 'An empty task collection must not call cache_users.' );
	$assert_same( array(), $GLOBALS['task_repository_hydration_userdata_calls'], 'An empty task collection must not look up users.' );
	$assert_same( array(), $GLOBALS['task_repository_hydration_avatar_calls'], 'An empty task collection must not look up avatars.' );

	$wpdb->expect_read( array() );
	$unexpected_query_rejected = false;
	try {
		$wpdb->get_results( 'SELECT 1' );
	} catch ( \RuntimeException $exception ) {
		$unexpected_query_rejected = false !== strpos( $exception->getMessage(), 'Unexpected wpdb query dispatch' );
	}
	$assert( $unexpected_query_rejected, 'The fake wpdb must reject uncontracted query classes.' );

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "Task repository hydration tests passed.\n";
}
