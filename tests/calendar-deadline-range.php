<?php

namespace Pandatask\Infrastructure\Persistence {
	final class DatabaseContext {
		public static function getDbPrefix() {
			return 'wp_pandat69_';
		}

		public static function getUserCacheVersion( $user_id ) {
			$GLOBALS['calendar_deadline_version_calls'][] = $user_id;
			return 7;
		}
	}
}

namespace {
	if ( ! function_exists( '__' ) ) {
		function __( $text, $domain = null ) {
			unset( $domain );
			return $text;
		}
	}
	if ( ! function_exists( 'absint' ) ) {
		function absint( $value ) {
			return abs( (int) $value );
		}
	}
	if ( ! function_exists( 'sanitize_key' ) ) {
		function sanitize_key( $value ) {
			return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) );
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
	if ( ! function_exists( 'groups_get_groups' ) ) {
		function groups_get_groups( $args = array() ) {
			$user_id = (int) ( $args['user_id'] ?? 0 );
			$groups  = ( 7 === $user_id || 0 === $user_id ) ? array( (object) array( 'id' => 10, 'name' => 'Group 10' ) ) : array();
			return array( 'groups' => $groups, 'total' => count( $groups ) );
		}
	}
	if ( ! function_exists( 'cache_users' ) ) {
		function cache_users( $user_ids ) {
			$GLOBALS['calendar_deadline_cached_users'][] = array_values( $user_ids );
		}
	}
	if ( ! function_exists( 'get_userdata' ) ) {
		function get_userdata( $user_id ) {
			return (object) array( 'ID' => (int) $user_id, 'display_name' => 'User ' . (int) $user_id );
		}
	}
	if ( ! function_exists( 'get_avatar_url' ) ) {
		function get_avatar_url( $user_id, $args = array() ) {
			unset( $args );
			return 'https://example.test/avatar/' . (int) $user_id;
		}
	}
	if ( ! function_exists( 'get_current_user_id' ) ) {
		function get_current_user_id() {
			return 7;
		}
	}
	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $value ) {
			return $value instanceof \WP_Error;
		}
	}
	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error {}
	}
	if ( ! function_exists( 'add_query_arg' ) ) {
		function add_query_arg( $key, $value, $url ) {
			return (string) $url . ( false === strpos( (string) $url, '?' ) ? '?' : '&' ) . rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
		}
	}
	if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
		define( 'HOUR_IN_SECONDS', 3600 );
	}

	$GLOBALS['calendar_deadline_transients'] = array();
	$GLOBALS['calendar_deadline_cache_writes'] = array();
	$GLOBALS['calendar_deadline_version_calls'] = array();
	$GLOBALS['calendar_deadline_cached_users'] = array();
	if ( ! function_exists( 'get_transient' ) ) {
		function get_transient( $key ) {
			if ( 0 === strpos( (string) $key, 'pandat69_board_url_' ) ) {
				return 'https://example.test/tasks';
			}
			return array_key_exists( $key, $GLOBALS['calendar_deadline_transients'] ) ? $GLOBALS['calendar_deadline_transients'][ $key ] : false;
		}
	}
	if ( ! function_exists( 'set_transient' ) ) {
		function set_transient( $key, $value, $expiration ) {
			$GLOBALS['calendar_deadline_transients'][ $key ] = $value;
			$GLOBALS['calendar_deadline_cache_writes'][] = array( 'key' => $key, 'expiration' => $expiration );
			return true;
		}
	}

	final class CalendarDeadlineRangeWpdb {
		public $users = 'wp_users';
		public $query_log = array();
		public $main_result_ids = array();
		public $relationship_task_ids = array();
		public $successor_task_ids = array();
		public $assignment_task_ids = array();
		public $main_query_count = 0;

		private $tasks;
		private $assignments;

		public function __construct( $tasks, $assignments ) {
			$this->tasks = $tasks;
			$this->assignments = $assignments;
		}

		public function reset_observations() {
			$this->query_log = array();
			$this->main_result_ids = array();
			$this->relationship_task_ids = array();
			$this->successor_task_ids = array();
			$this->assignment_task_ids = array();
			$this->main_query_count = 0;
		}

		public function prepare( $query, ...$args ) {
			$index = 0;
			return preg_replace_callback(
				'/%([ds])/',
				static function ( $matches ) use ( $args, &$index ) {
					if ( ! array_key_exists( $index, $args ) ) {
						throw new \RuntimeException( 'The fake wpdb received too few prepare arguments.' );
					}
					$value = $args[ $index++ ];
					if ( 'd' === $matches[1] ) {
						return (string) (int) $value;
					}
					return "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), (string) $value ) . "'";
				},
				$query
			);
		}

		public function esc_like( $value ) {
			return $value;
		}

		public function get_results( $query ) {
			if ( false !== strpos( $query, 'SELECT t.*, c.name as category_name' ) ) {
				$this->main_query_count++;
				$this->query_log[] = array( 'kind' => 'main', 'sql' => $query );
				$rows = $this->select_actor_tasks( $query );
				$this->main_result_ids[] = $this->task_ids( $rows );
				return $rows;
			}

			if ( false !== strpos( $query, 'r.predecessor_id IN' ) ) {
				$ids = $this->query_task_ids( $query, '/WHERE r\.predecessor_id IN \(([^)]+)\)/' );
				$this->successor_task_ids[] = $ids;
				$this->query_log[] = array( 'kind' => 'successor_relationships', 'sql' => $query );
				return array();
			}

			if ( false !== strpos( $query, 'FROM wp_pandat69_task_relationships r' ) ) {
				$ids = $this->query_task_ids( $query, '/WHERE r\.task_id IN \(([^)]+)\)/' );
				$this->relationship_task_ids[] = $ids;
				$this->query_log[] = array( 'kind' => 'relationships', 'sql' => $query );
				return array();
			}

			if ( false !== strpos( $query, 'FROM wp_pandat69_assignments' ) ) {
				$ids = $this->query_task_ids( $query, '/WHERE task_id IN \(([^)]+)\)/' );
				$this->assignment_task_ids[] = $ids;
				$this->query_log[] = array( 'kind' => 'assignments', 'sql' => $query );
				return array_values( array_filter( $this->assignments, static function ( $assignment ) use ( $ids ) {
					return in_array( (int) $assignment->task_id, $ids, true );
				} ) );
			}

			throw new \RuntimeException( 'The fake wpdb received an unexpected result query: ' . $query );
		}

		private function select_actor_tasks( $query ) {
			if ( ! preg_match( '/user_assignment\.user_id = ([0-9]+)/', $query, $actor_match ) ) {
				throw new \RuntimeException( 'The main task query omitted its actor assignment predicate.' );
			}
			$actor_id = (int) $actor_match[1];
			$range = null;
			if ( preg_match( "/t\.deadline >= '([0-9]{4}-[0-9]{2}-[0-9]{2})' AND t\.deadline < '([0-9]{4}-[0-9]{2}-[0-9]{2})'/", $query, $range_match ) ) {
				$range = array( 'from' => $range_match[1], 'to' => $range_match[2] );
			}

			$rows = array();
			foreach ( $this->tasks as $task ) {
				$task_id = (int) $task->id;
				$has_actor_assignment = false;
				foreach ( $this->assignments as $assignment ) {
					if ( $task_id === (int) $assignment->task_id && $actor_id === (int) $assignment->user_id ) {
						$has_actor_assignment = true;
						break;
					}
				}
				if ( ! $has_actor_assignment && $actor_id !== (int) ( $task->creator_id ?? 0 ) ) {
					continue;
				}
				if ( (int) $task->archived !== 0 || ( null !== ( $task->inbox_state ?? null ) && 'done' !== $task->status ) ) {
					continue;
				}
				if ( false !== strpos( $query, "t.status IN ('pending', 'in-progress')" ) && ! in_array( $task->status, array( 'pending', 'in-progress' ), true ) ) {
					continue;
				}
				if ( false !== strpos( $query, 't.is_recurring = 0 AND t.recurrence_series_id IS NULL' ) && ( 0 !== (int) $task->is_recurring || null !== $task->recurrence_series_id ) ) {
					continue;
				}
				if ( null !== $range && ( null === $task->deadline || $task->deadline < $range['from'] || $task->deadline >= $range['to'] ) ) {
					continue;
				}
				$rows[] = clone $task;
			}

			usort( $rows, static function ( $left, $right ) {
				if ( null === $left->deadline ) {
					return null === $right->deadline ? ( (int) $left->id <=> (int) $right->id ) : -1;
				}
				if ( null === $right->deadline ) {
					return 1;
				}
				return ( $left->deadline <=> $right->deadline ) ?: ( (int) $left->id <=> (int) $right->id );
			} );

			return $rows;
		}

		private function task_ids( $tasks ) {
			return array_values( array_map( static function ( $task ) { return (int) $task->id; }, $tasks ) );
		}

		private function query_task_ids( $query, $pattern ) {
			if ( ! preg_match( $pattern, $query, $matches ) ) {
				throw new \RuntimeException( 'A hydration query omitted its task ID scope.' );
			}
			return array_values( array_map( 'intval', explode( ',', $matches[1] ) ) );
		}
	}

	final class CalendarDeadlineRangeSpyRepository {
		public $calls = array();
		public function findForUserAcrossBoards( ...$arguments ) {
			$this->calls[] = $arguments;
			return array();
		}
	}

	require_once dirname( __DIR__ ) . '/src/Domain/Task/TaskChecklist.php';
	require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/TaskAssignmentHydrator.php';
	require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/TaskRepository.php';
	require_once dirname( __DIR__ ) . '/src/Application/Task/TaskAuthorizationReader.php';
	require_once dirname( __DIR__ ) . '/src/Infrastructure/Notifications/TaskBoardUrlResolver.php';
	require_once dirname( __DIR__ ) . '/src/Infrastructure/Media/ProtectedAttachmentService.php';
	require_once dirname( __DIR__ ) . '/src/Application/Task/TaskService.php';

	$failures = array();
	$assert = static function ( $condition, $message ) use ( &$failures ) {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};
	$assert_same = static function ( $expected, $actual, $message ) use ( $assert ) {
		$assert( $expected === $actual, $message . ' Expected ' . var_export( $expected, true ) . ', received ' . var_export( $actual, true ) . '.' );
	};

	$make_task = static function ( $id, $deadline, $creator_id, $status = 'pending', $archived = 0, $inbox_state = null, $is_recurring = 0, $recurrence_series_id = null ) {
		return (object) array(
			'id'                    => $id,
			'name'                  => 'Task ' . $id,
			'board_name'            => 'group_10',
			'description'           => '',
			'creator_id'            => $creator_id,
			'deadline'              => $deadline,
			'status'                => $status,
			'archived'              => $archived,
			'inbox_state'           => $inbox_state,
			'is_recurring'          => $is_recurring,
			'recurrence_series_id'  => $recurrence_series_id,
			'checklist_json'        => '[]',
			'attachment_type'       => '',
			'project_id'            => null,
			'parent_task_id'        => null,
		);
	};
	$tasks = array(
		$make_task( 101, '2026-10-01', 90 ), // Actor is a supervisor; the lower bound is inclusive.
		$make_task( 102, '2026-10-05', 7 ), // Task creator remains in the actor scope.
		$make_task( 103, '2026-10-09', 90 ), // Actor is an assignee.
		$make_task( 104, '2026-10-10', 7 ), // Upper bound is exclusive.
		$make_task( 105, '2026-09-30', 90 ), // Before the requested window.
		$make_task( 106, null, 7 ), // Undated tasks remain eligible only without a range.
		$make_task( 107, '2026-10-03', 90 ), // Board membership alone is not actor participation.
		$make_task( 108, '2026-10-03', 90, 'pending', 1 ),
		$make_task( 109, '2026-10-03', 90, 'pending', 0, 'open' ),
		$make_task( 110, '2026-10-03', 90, 'pending', 0, null, 1, 501 ),
		$make_task( 111, '2026-10-03', 90, 'done' ),
	);
	$assignments = array(
		(object) array( 'task_id' => 101, 'user_id' => 7, 'role' => 'supervisor' ),
		(object) array( 'task_id' => 102, 'user_id' => 8, 'role' => 'assignee' ),
		(object) array( 'task_id' => 103, 'user_id' => 7, 'role' => 'assignee' ),
		(object) array( 'task_id' => 104, 'user_id' => 8, 'role' => 'assignee' ),
		(object) array( 'task_id' => 105, 'user_id' => 7, 'role' => 'supervisor' ),
		(object) array( 'task_id' => 106, 'user_id' => 8, 'role' => 'assignee' ),
		(object) array( 'task_id' => 107, 'user_id' => 44, 'role' => 'assignee' ),
		(object) array( 'task_id' => 108, 'user_id' => 7, 'role' => 'supervisor' ),
		(object) array( 'task_id' => 109, 'user_id' => 7, 'role' => 'supervisor' ),
		(object) array( 'task_id' => 110, 'user_id' => 7, 'role' => 'supervisor' ),
		(object) array( 'task_id' => 111, 'user_id' => 7, 'role' => 'supervisor' ),
	);
	$wpdb = new CalendarDeadlineRangeWpdb( $tasks, $assignments );
	$GLOBALS['wpdb'] = $wpdb;

	$repository = new \Pandatask\Infrastructure\Persistence\TaskRepository();
	$range = array( 'to' => '2026-10-10', 'from' => '2026-10-01' );
	$ranged_tasks = $repository->findForUserAcrossBoards( 7, '', 'deadline', 'ASC', 'pending_in-progress', 0, null, false, false, 0, 0, null, $range );
	$ranged_ids = array_map( static function ( $task ) { return (int) $task->id; }, $ranged_tasks );
	$assert_same( array( 101, 102, 103 ), $ranged_ids, 'The range must include its start, exclude its end and omit undated/out-of-scope tasks.' );
	$range_sql = $wpdb->query_log[0]['sql'] ?? '';
	$assert( false !== strpos( $range_sql, "t.deadline >= '2026-10-01' AND t.deadline < '2026-10-10'" ), 'The inclusive/exclusive date bounds must be prepared into the main task query.' );
	$assert( false !== strpos( $range_sql, 'user_assignment.user_id = 7' ) && false !== strpos( $range_sql, 'OR t.creator_id = 7' ), 'The across-board query must retain direct assignment and task creator scope.' );
	$assert( false === strpos( $range_sql, 'user_assignment.role' ), 'Actor assignment eligibility must remain role-independent, including supervisors.' );
	$assert( false !== strpos( $range_sql, 'AND t.archived = 0' ) && false !== strpos( $range_sql, "AND (t.inbox_state IS NULL OR t.status = 'done')" ), 'The across-board query must retain archive exclusion and only include completed inbox items.' );
	$assert( false !== strpos( $range_sql, "t.status IN ('pending', 'in-progress')" ) && false !== strpos( $range_sql, 't.is_recurring = 0 AND t.recurrence_series_id IS NULL' ), 'The calendar query filters must retain status and recurrence constraints.' );
	$assert_same( array( 101, 102, 103 ), $wpdb->main_result_ids[0] ?? null, 'The database result entering repository hydration must already be range-filtered.' );
	$assert_same( array( 'main', 'relationships', 'successor_relationships', 'assignments' ), array_column( array_slice( $wpdb->query_log, 0, 4 ), 'kind' ), 'The prepared deadline range must run before dependency and assignment hydration.' );
	$assert_same( array( 101, 102, 103 ), $wpdb->relationship_task_ids[0] ?? null, 'Dependency hydration must receive only tasks inside the requested range.' );
	$assert_same( array( 101, 102, 103 ), $wpdb->assignment_task_ids[0] ?? null, 'Assignment hydration must receive only tasks inside the requested range.' );
	$assert_same( 3, count( $ranged_tasks ), 'Hydrated result count must equal the rows selected by the range query.' );

	$wpdb->reset_observations();
	$legacy_tasks = $repository->findForUserAcrossBoards( 7, '', 'deadline', 'ASC', 'pending_in-progress', 0, null, false, false, 0, 0, null );
	$legacy_ids = array_map( static function ( $task ) { return (int) $task->id; }, $legacy_tasks );
	$assert_same( array( 106, 105, 101, 102, 103, 104 ), $legacy_ids, 'Omitting the range must retain the old unbounded deadline behavior, including undated tasks.' );
	$assert( false === strpos( $wpdb->query_log[0]['sql'] ?? '', 't.deadline >=' ), 'The legacy query must not gain a deadline predicate.' );
	$wpdb->reset_observations();
	$null_range_tasks = $repository->findForUserAcrossBoards( 7, '', 'deadline', 'ASC', 'pending_in-progress', 0, null, false, false, 0, 0, null, null );
	$assert_same( $legacy_ids, array_map( static function ( $task ) { return (int) $task->id; }, $null_range_tasks ), 'An explicit null range must preserve the legacy result set.' );
	$assert( false === strpos( $wpdb->query_log[0]['sql'] ?? '', 't.deadline >=' ), 'An explicit null range must preserve the legacy SQL.' );

	$wpdb->reset_observations();
	$invalid_repository_calls = array(
		array( 'not-an-actor', array( 'from' => '2026-10-01', 'to' => '2026-10-10' ) ),
		array( 0, array( 'from' => '2026-10-01', 'to' => '2026-10-10' ) ),
		array( '999999999999999999999999999', array( 'from' => '2026-10-01', 'to' => '2026-10-10' ) ),
		array( 7, array( 'from' => '2026-02-30', 'to' => '2026-03-10' ) ),
		array( 7, array( 'from' => '2026-2-03', 'to' => '2026-03-10' ) ),
		array( 7, array( 'from' => 20261001, 'to' => '2026-10-10' ) ),
		array( 7, array( 'from' => '2026-10-10', 'to' => '2026-10-10' ) ),
		array( 7, array( 'from' => '2026-10-11', 'to' => '2026-10-10' ) ),
		array( 7, array( 'from' => '2026-10-01', 'to' => '2026-10-10', 'extra' => true ) ),
	);
	foreach ( $invalid_repository_calls as $invalid_call ) {
		$invalid_result = $repository->findForUserAcrossBoards( $invalid_call[0], '', 'deadline', 'ASC', 'pending_in-progress', 0, null, false, false, 0, 0, null, $invalid_call[1] );
		$assert_same( array(), $invalid_result, 'Invalid actor IDs and malformed or non-increasing ranges must return an empty result.' );
	}
	$assert_same( array(), $wpdb->query_log, 'Invalid actor IDs and ranges must be rejected before any repository query.' );

	$board_service = new class {
		public function getBoardDisplayName( $board_name ) {
			return 'Board ' . $board_name;
		}
	};
	$status_service = new class {
		public function getStatuses( $board_name ) {
			unset( $board_name );
			return array( array( 'key' => 'pending' ), array( 'key' => 'in-progress' ) );
		}
	};
	$make_service = static function ( $service_repository ) use ( $board_service, $status_service ) {
		return new \Pandatask\Application\Task\TaskService(
			$service_repository,
			$board_service,
			new \stdClass(),
			new \stdClass(),
			new class() {
				public function canManageBoard() { return false; }
				public function canReadBoard( $board_name, $user_id = null ) { unset( $board_name, $user_id ); return true; }
			},
			new class() {
				public function canUpdateLoadedTask() { return false; }
				public function canDeleteLoadedTask() { return false; }
			},
			$status_service
		);
	};

	$GLOBALS['calendar_deadline_transients'] = array();
	$GLOBALS['calendar_deadline_cache_writes'] = array();
	$spy_repository = new CalendarDeadlineRangeSpyRepository();
	$spy_service = $make_service( $spy_repository );
	$calendar_result = $spy_service->getCalendarTasksForUser( 7, '2026-10-01', '2026-10-10' );
	$assert_same( array(), $calendar_result, 'The argument-capture fixture returns an empty task collection.' );
	$assert_same(
		array( 7, '', 'deadline', 'ASC', 'pending_in-progress', 0, null, false, false, 0, 0, null, array( 'from' => '2026-10-01', 'to' => '2026-10-10' ), null, null, array( 'group_10' ) ),
		$spy_repository->calls[0] ?? null,
		'Calendar reads must use the established across-board argument set plus the validated range and readable group scope.'
	);

	$spy_repository->calls = array();
	$GLOBALS['calendar_deadline_transients'] = array();
	$legacy_spy_service = $make_service( $spy_repository );
	$legacy_spy_service->getTasksForUserAcrossBoards( 7, '', 'deadline', 'ASC', 'pending_in-progress', 0, null, false, false, 0, 0, null );
	$assert_same( 16, count( $spy_repository->calls[0] ?? array() ), 'The null/default service path must pass explicit optional slots and the readable group scope.' );
	$legacy_call_count = count( $spy_repository->calls );
	$legacy_spy_service->getTasksForUserAcrossBoards( 7, '', 'deadline', 'ASC', 'pending_in-progress', 0, null, false, false, 0, 0, null, null );
	$assert_same( $legacy_call_count, count( $spy_repository->calls ), 'An explicit null range must share the original service cache entry.' );
	$GLOBALS['calendar_deadline_transients'] = array();
	$legacy_spy_service->getTasksForUserAcrossBoards( 7, '', 'deadline', 'ASC', 'pending_in-progress', 0, null, false, false, 0, 0, null, null );
	$assert_same( 16, count( $spy_repository->calls[1] ?? array() ), 'An explicit null range must retain the service-to-repository argument count on a cache miss.' );

	$spy_repository->calls = array();
	$GLOBALS['calendar_deadline_transients'] = array();
	$version_call_count = count( $GLOBALS['calendar_deadline_version_calls'] );
	$validation_service = $make_service( $spy_repository );
	$assert_same( array(), $validation_service->getCalendarTasksForUser( 'not-an-actor', '2026-10-01', '2026-10-10' ), 'Calendar reads must reject a nonnumeric actor.' );
	$assert_same( array(), $validation_service->getCalendarTasksForUser( 7, '2026-02-30', '2026-03-10' ), 'Calendar reads must reject impossible dates.' );
	$assert_same( array(), $validation_service->getTasksForUserAcrossBoards( 7, '', 'deadline', 'ASC', 'pending_in-progress', 0, null, false, false, 0, 0, null, array( 'from' => '2026-10-10', 'to' => '2026-10-01' ) ), 'The ranged service method must reject inverted dates.' );
	$assert_same( array(), $validation_service->getTasksForUserAcrossBoards( 'actor-x', '', 'deadline', 'ASC', 'pending_in-progress', 0, null, false, false, 0, 0, null, array( 'from' => '2026-10-01', 'to' => '2026-10-10' ) ), 'The ranged service method must reject nonnumeric actor IDs.' );
	$assert_same( array(), $spy_repository->calls, 'Invalid calendar inputs must not reach the repository.' );
	$assert_same( $version_call_count, count( $GLOBALS['calendar_deadline_version_calls'] ), 'Invalid calendar inputs must be rejected before cache-version lookup.' );

	$GLOBALS['calendar_deadline_transients'] = array();
	$GLOBALS['calendar_deadline_cache_writes'] = array();
	$wpdb->reset_observations();
	$actual_service = $make_service( $repository );
	$first_calendar_tasks = $actual_service->getCalendarTasksForUser( 7, '2026-10-01', '2026-10-10' );
	$first_calendar_ids = array_map( static function ( $task ) { return (int) $task->id; }, $first_calendar_tasks );
	$assert_same( array( 101, 102, 103 ), $first_calendar_ids, 'The service calendar read must return the in-range creator and assignment tasks.' );
	$assert_same( 1, $wpdb->main_query_count, 'The first calendar read must issue one main query.' );
	$assert_same( array( 101, 102, 103 ), $wpdb->relationship_task_ids[1] ?? null, 'Viewer decoration must receive only the range-filtered repository results.' );
	$service_cache_keys = array_values( array_filter( array_keys( $GLOBALS['calendar_deadline_transients'] ), static function ( $key ) { return 0 === strpos( $key, 'pandat69_user_tasks_' ); } ) );
	$assert_same( 1, count( $service_cache_keys ), 'The first calendar range must produce one argument-keyed canonical task cache entry.' );
	$canonical_cache = $GLOBALS['calendar_deadline_transients'][ $service_cache_keys[0] ] ?? array();
	$assert( ! empty( $first_calendar_tasks ) && property_exists( $first_calendar_tasks[0], 'board_display_name' ), 'Returned service tasks must receive viewer decoration.' );
	$assert( ! empty( $canonical_cache ) && ! property_exists( $canonical_cache[0], 'board_display_name' ), 'The task transient must store canonical repository rows before viewer decoration.' );
	$assert( ! empty( $canonical_cache ) && $canonical_cache[0] !== $first_calendar_tasks[0], 'Viewer decoration must operate on clones rather than cached canonical objects.' );

	$second_calendar_tasks = $actual_service->getCalendarTasksForUser( 7, '2026-10-01', '2026-10-10' );
	$assert_same( 1, $wpdb->main_query_count, 'A repeated identical calendar range must hit the task cache.' );
	$assert( $first_calendar_tasks[0] !== $second_calendar_tasks[0], 'A cache hit must decorate a fresh response clone.' );
	$assert_same( 1, count( $GLOBALS['calendar_deadline_cache_writes'] ), 'A cache hit must not write a second canonical task entry.' );

	$actual_service->getTasksForUserAcrossBoards( 7, '', 'deadline', 'ASC', 'pending_in-progress', 0, null, false, false, 0, 0, null, array( 'to' => '2026-10-10', 'from' => '2026-10-01' ) );
	$assert_same( 1, $wpdb->main_query_count, 'Equivalent normalized ranges must share one cache entry regardless of input key order.' );

	$other_calendar_tasks = $actual_service->getCalendarTasksForUser( 7, '2026-10-02', '2026-10-10' );
	$other_calendar_ids = array_map( static function ( $task ) { return (int) $task->id; }, $other_calendar_tasks );
	$assert_same( array( 102, 103 ), $other_calendar_ids, 'A different lower bound must produce its own filtered task result.' );
	$assert_same( 2, $wpdb->main_query_count, 'A distinct range must miss the cache and execute another main query.' );
	$service_cache_keys = array_values( array_filter( array_keys( $GLOBALS['calendar_deadline_transients'] ), static function ( $key ) { return 0 === strpos( $key, 'pandat69_user_tasks_' ); } ) );
	$assert_same( 2, count( $service_cache_keys ), 'Distinct normalized ranges must occupy distinct cache keys.' );

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "Calendar deadline range tests passed.\n";
}
