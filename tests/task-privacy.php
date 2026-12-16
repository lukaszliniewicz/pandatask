<?php
/**
 * Synthetic task and work privacy checks with two users sharing tasks.
 * No live database: the stub $wpdb pattern-matches the repository SQL.
 *
 * Run with: php tests/task-privacy.php
 */
declare(strict_types=1);

namespace {
	final class WP_Error {
		public function __construct( public string $code, public string $message = '', public array $data = array() ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): mixed { return $this->data; }
	}

	final class WP_User {
		public function __construct( public int $ID, public string $user_email = '' ) {}
	}

	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
	function __( string $value, string $domain = '' ): string { return $value; }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	function add_filter( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): void { $GLOBALS['task_privacy_hooks'][ $hook ] = $callback; }
	function add_action( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): void { $GLOBALS['task_privacy_hooks'][ $hook ] = array( $callback, $accepted_args ); }
	function do_action( string $hook, mixed ...$args ): void { $GLOBALS['task_privacy_signals'][] = array( $hook, $args ); }
	function get_user_by( string $field, string $value ): WP_User|false { return $GLOBALS['task_privacy_users'][ $value ] ?? false; }
	function get_userdata( int $user_id ): WP_User|false { return $GLOBALS['task_privacy_existing_users'][ $user_id ] ?? false; }
	function get_transient( string $key ) { return $GLOBALS['task_privacy_transients'][ $key ] ?? false; }
	function set_transient( string $key, $value, int $expiration = 0 ): bool { unset( $expiration ); $GLOBALS['task_privacy_transients'][ $key ] = $value; return true; }
	function delete_transient( string $key ): bool { unset( $GLOBALS['task_privacy_transients'][ $key ] ); return true; }
	function wp_next_scheduled( string $hook, array $args = array() ): int|false {
		foreach ( $GLOBALS['task_privacy_scheduled'] as $event ) {
			if ( $event['hook'] === $hook && $event['args'] === $args ) {
				return $event['timestamp'];
			}
		}
		return false;
	}
	function wp_schedule_single_event( int $timestamp, string $hook, array $args = array() ): bool {
		if ( false !== wp_next_scheduled( $hook, $args ) ) {
			return false;
		}
		$GLOBALS['task_privacy_scheduled'][] = array( 'timestamp' => $timestamp, 'hook' => $hook, 'args' => $args );
		return true;
	}

	define( 'ARRAY_A', 'ARRAY_A' );
	if ( ! defined( 'DAY_IN_SECONDS' ) ) { define( 'DAY_IN_SECONDS', 86400 ); }

	final class TaskPrivacyHarness {
		public static array $tasks = array();
		public static array $assignments = array();
		public static array $comments = array();
		public static array $private_notes = array();
		public static array $private_audit = array();
		public static array $work_entries = array();
		public static array $allocations = array();
		public static array $occurrences = array();
		public static array $history = array();
		public static array $board_events = array();
		public static array $project_assignments = array();
		public static array $project_references = array();
		public static array $project_layouts = array();
		public static array $change_buffers = array();
		public static array $resolutions = array();
		public static array $work_audit = array();
		public static array $suggestion_decisions = array();
		public static array $inbox_delegates = array();
		public static array $group_shares = array();
		public static array $relationships = array();
		public static array $projects = array();
		public static array $categories = array();
		public static array $statuses = array();
		public static array $deleted_tasks = array();
		public static array $moved_tasks = array();
		public static array $preserved_notes = array();
		public static array $deleted_task_files = array();
		public static array $structure_boards = array();

		public static function reset(): void {
			// Alice is user 7, Bob is user 9. They share task 1.
			self::$tasks = array(
				array( 'id' => 1, 'board_name' => 'team', 'name' => 'Shared task', 'creator_id' => 7, 'parent_task_id' => null ),
				array( 'id' => 2, 'board_name' => 'team', 'name' => 'Bob task with Alice', 'creator_id' => 9, 'parent_task_id' => null ),
				array( 'id' => 3, 'board_name' => 'team', 'name' => 'Bob only task', 'creator_id' => 9, 'parent_task_id' => null ),
				array( 'id' => 4, 'board_name' => 'user_7', 'name' => 'Alice solo task', 'creator_id' => 7, 'parent_task_id' => null ),
				array( 'id' => 5, 'board_name' => 'user_7', 'name' => 'Bob task on Alice board', 'creator_id' => 9, 'parent_task_id' => null ),
				array( 'id' => 6, 'board_name' => 'user_7', 'name' => 'Alice subtask', 'creator_id' => 7, 'parent_task_id' => 4 ),
				array( 'id' => 7, 'board_name' => 'team', 'name' => 'Bob waiting task', 'creator_id' => 9, 'parent_task_id' => null ),
				array( 'id' => 8, 'board_name' => 'user_7', 'name' => 'Bob tree root', 'creator_id' => 9, 'parent_task_id' => null ),
				array( 'id' => 9, 'board_name' => 'user_7', 'name' => 'Bob tree child', 'creator_id' => 9, 'parent_task_id' => 8 ),
				array( 'id' => 10, 'board_name' => 'user_7', 'name' => 'Alice child under Bob tree', 'creator_id' => 7, 'parent_task_id' => 8 ),
			);
			self::$assignments = array(
				array( 'id' => 1, 'task_id' => 1, 'user_id' => 7, 'role' => 'assignee' ),
				array( 'id' => 2, 'task_id' => 1, 'user_id' => 9, 'role' => 'assignee' ),
				array( 'id' => 3, 'task_id' => 2, 'user_id' => 7, 'role' => 'supervisor' ),
				array( 'id' => 4, 'task_id' => 3, 'user_id' => 9, 'role' => 'assignee' ),
				array( 'id' => 5, 'task_id' => 4, 'user_id' => 7, 'role' => 'assignee' ),
				array( 'id' => 6, 'task_id' => 5, 'user_id' => 9, 'role' => 'assignee' ),
				array( 'id' => 7, 'task_id' => 5, 'user_id' => 7, 'role' => 'supervisor' ),
			);
			self::$comments = array(
				array( 'id' => 1, 'task_id' => 1, 'user_id' => 7, 'comment_text' => 'Alice comment' ),
				array( 'id' => 2, 'task_id' => 1, 'user_id' => 9, 'comment_text' => 'Bob comment' ),
				array( 'id' => 3, 'task_id' => 4, 'user_id' => 7, 'comment_text' => 'Alice personal comment' ),
				array( 'id' => 4, 'task_id' => 4, 'user_id' => 9, 'comment_text' => 'Bob on Alice personal task' ),
				array( 'id' => 5, 'task_id' => 5, 'user_id' => 9, 'comment_text' => 'Bob on moved task' ),
			);
			for ( $i = 0; $i < 22; $i++ ) {
				self::$comments[] = array( 'id' => 100 + $i, 'task_id' => 2, 'user_id' => 7, 'comment_text' => 'Alice filler ' . $i );
			}
			self::$private_notes = array(
				array( 'task_id' => 1, 'owner_user_id' => 7, 'content' => 'Alice private note' ),
				array( 'task_id' => 2, 'owner_user_id' => 9, 'content' => 'Bob private note' ),
				array( 'task_id' => 4, 'owner_user_id' => 7, 'content' => 'Alice personal note' ),
				array( 'task_id' => 5, 'owner_user_id' => 9, 'content' => 'Bob note on moved task' ),
				array( 'task_id' => 6, 'owner_user_id' => 9, 'content' => 'Bob note on Alice subtask' ),
			);
			self::$private_audit = array(
				array( 'id' => 1, 'task_id' => 1, 'actor_id' => 7 ),
				array( 'id' => 2, 'task_id' => 1, 'actor_id' => 9 ),
				array( 'id' => 3, 'task_id' => 4, 'actor_id' => 7 ),
			);
			self::$work_entries = array(
				array( 'id' => 1, 'user_id' => 7, 'created_by' => 7, 'title' => 'Solo entry', 'notes' => 'alice only notes' ),
				array( 'id' => 2, 'user_id' => 7, 'created_by' => 9, 'title' => 'Shared entry', 'notes' => 'shared work notes' ),
				array( 'id' => 3, 'user_id' => 9, 'created_by' => 7, 'title' => 'Bob entry', 'notes' => 'bob entry notes' ),
				array( 'id' => 4, 'user_id' => 9, 'created_by' => 9, 'title' => 'Bob own entry', 'notes' => 'bob own notes' ),
				array( 'id' => 5, 'user_id' => 7, 'created_by' => 7, 'title' => 'Personal entry', 'notes' => 'personal entry notes' ),
			);
			self::$allocations = array(
				array( 'id' => 1, 'work_entry_id' => 2, 'occurrence_id' => 1, 'seconds' => 3600, 'board_name_snapshot' => 'team' ),
				array( 'id' => 2, 'work_entry_id' => 5, 'occurrence_id' => 3, 'seconds' => 600, 'board_name_snapshot' => 'user_7' ),
			);
			self::$occurrences = array(
				array( 'id' => 1, 'task_id' => 1, 'creator_id_snapshot' => 7 ),
				array( 'id' => 2, 'task_id' => 2, 'creator_id_snapshot' => 9 ),
				array( 'id' => 3, 'task_id' => 4, 'creator_id_snapshot' => 7 ),
			);
			self::$history = array(
				array( 'id' => 1, 'task_id' => 1, 'user_id' => 7, 'field_changed' => 'status' ),
				array( 'id' => 2, 'task_id' => 1, 'user_id' => 9, 'field_changed' => 'status' ),
				array( 'id' => 3, 'task_id' => 4, 'user_id' => 7, 'field_changed' => 'status' ),
			);
			self::$board_events = array(
				array( 'id' => 1, 'board_name' => 'team', 'task_id' => 1, 'actor_id' => 7, 'event_type' => 'created' ),
				array( 'id' => 2, 'board_name' => 'team', 'task_id' => 1, 'actor_id' => 9, 'event_type' => 'commented' ),
				array( 'id' => 3, 'board_name' => 'user_7', 'task_id' => 4, 'actor_id' => 7, 'event_type' => 'created' ),
			);
			self::$project_assignments = array(
				array( 'id' => 1, 'project_id' => 10, 'user_id' => 7, 'role' => 'assignee' ),
				array( 'id' => 2, 'project_id' => 10, 'user_id' => 9, 'role' => 'assignee' ),
			);
			self::$project_references = array(
				array( 'id' => 1, 'project_id' => 10, 'task_id' => 1, 'created_by' => 7 ),
				array( 'id' => 2, 'project_id' => 10, 'task_id' => 2, 'created_by' => 9 ),
			);
			self::$project_layouts = array(
				array( 'project_id' => 10, 'updated_by' => 7 ),
				array( 'project_id' => 11, 'updated_by' => 9 ),
			);
			self::$change_buffers = array(
				array( 'id' => 1, 'task_id' => 1, 'actor_id' => 7 ),
				array( 'id' => 2, 'task_id' => 1, 'actor_id' => 9 ),
				array( 'id' => 3, 'task_id' => 4, 'actor_id' => 7 ),
			);
			self::$resolutions = array(
				array( 'id' => 1, 'occurrence_id' => 1, 'user_id' => 7, 'revision' => 1, 'resolved_by' => 7, 'state' => 'unresolved' ),
				array( 'id' => 2, 'occurrence_id' => 1, 'user_id' => 0, 'revision' => 1, 'resolved_by' => 0, 'state' => 'unresolved' ),
				array( 'id' => 3, 'occurrence_id' => 2, 'user_id' => 7, 'revision' => 1, 'resolved_by' => 9, 'state' => 'unresolved' ),
				array( 'id' => 4, 'occurrence_id' => 2, 'user_id' => 9, 'revision' => 1, 'resolved_by' => 7, 'state' => 'unresolved' ),
				array( 'id' => 5, 'occurrence_id' => 3, 'user_id' => 7, 'revision' => 1, 'resolved_by' => 7, 'state' => 'unresolved' ),
			);
			self::$work_audit = array(
				array( 'id' => 1, 'entity_type' => 'work_entry', 'entity_id' => 2, 'actor_id' => 7 ),
				array( 'id' => 2, 'entity_type' => 'work_entry', 'entity_id' => 4, 'actor_id' => 9 ),
				array( 'id' => 3, 'entity_type' => 'work_entry', 'entity_id' => 1, 'actor_id' => 7 ),
				array( 'id' => 4, 'entity_type' => 'work_entry', 'entity_id' => 5, 'actor_id' => 7 ),
			);
			self::$suggestion_decisions = array(
				array( 'id' => 1, 'user_id' => 7, 'provider_key' => 'mail', 'external_key' => 'a1' ),
				array( 'id' => 2, 'user_id' => 9, 'provider_key' => 'mail', 'external_key' => 'b1' ),
			);
			self::$inbox_delegates = array(
				array( 'id' => 1, 'owner_user_id' => 7, 'user_id' => 9, 'role' => 'contributor' ),
				array( 'id' => 2, 'owner_user_id' => 9, 'user_id' => 7, 'role' => 'contributor' ),
				array( 'id' => 3, 'owner_user_id' => 9, 'user_id' => 11, 'role' => 'contributor' ),
			);
			self::$group_shares = array(
				array( 'id' => 1, 'user_id' => 7, 'group_id' => 20 ),
				array( 'id' => 2, 'user_id' => 7, 'group_id' => 21 ),
				array( 'id' => 3, 'user_id' => 9, 'group_id' => 20 ),
				array( 'id' => 4, 'user_id' => 0, 'group_id' => 21 ),
			);
			self::$relationships = array(
				array( 'id' => 1, 'task_id' => 7, 'predecessor_id' => 4 ),
				array( 'id' => 2, 'task_id' => 1, 'predecessor_id' => 2 ),
			);
			self::$projects = array(
				array( 'id' => 10, 'board_name' => 'team', 'parent_project_id' => null, 'name' => 'Team project' ),
				array( 'id' => 20, 'board_name' => 'user_7', 'parent_project_id' => null, 'name' => 'Alice personal project' ),
				array( 'id' => 21, 'board_name' => 'user_7', 'parent_project_id' => 20, 'name' => 'Alice child project' ),
			);
			self::$categories = array(
				array( 'id' => 1, 'board_name' => 'team', 'name' => 'Work' ),
				array( 'id' => 2, 'board_name' => 'user_7', 'name' => 'Personal stuff' ),
			);
			self::$statuses = array(
				array( 'board_name' => 'team', 'status_key' => 'pending', 'label' => 'Pending' ),
				array( 'board_name' => 'user_7', 'status_key' => 'reviewing', 'label' => 'Reviewing' ),
				array( 'board_name' => 'user_7', 'status_key' => 'pending', 'label' => 'Pending' ),
			);
			self::$deleted_tasks = array();
			self::$moved_tasks = array();
			self::$preserved_notes = array();
			self::$deleted_task_files = array();
			self::$structure_boards = array();
			$GLOBALS['wpdb']->last_error = '';
			$GLOBALS['wpdb']->throw_queries = false;
			$GLOBALS['task_privacy_signals'] = array();
			$GLOBALS['task_privacy_scheduled'] = array();
			$GLOBALS['task_privacy_existing_users'] = array( 9 => new WP_User( 9, 'bob@example.test' ) );
			$GLOBALS['task_privacy_transients'] = array();
		}

		public static function assigned( int $task_id, int $user_id ): bool {
			foreach ( self::$assignments as $row ) {
				if ( $row['task_id'] === $task_id && $row['user_id'] === $user_id ) {
					return true;
				}
			}
			return false;
		}

		public static function entryRetained( int $entry_id ): bool {
			foreach ( self::$allocations as $row ) {
				if ( $row['work_entry_id'] === $entry_id ) {
					return true;
				}
			}
			return false;
		}

		public static function boardForTask( int $task_id ): ?string {
			foreach ( self::$tasks as $row ) {
				if ( $row['id'] === $task_id ) {
					return (string) $row['board_name'];
				}
			}
			return null;
		}

		/** Board snapshots of every allocation of one work entry. */
		public static function allocationBoards( int $entry_id ): array {
			$boards = array();
			foreach ( self::$allocations as $row ) {
				if ( $row['work_entry_id'] === $entry_id && isset( $row['board_name_snapshot'] ) ) {
					$boards[] = (string) $row['board_name_snapshot'];
				}
			}
			return $boards;
		}

		public static function boardForOccurrence( int $occurrence_id ): ?string {
			foreach ( self::$occurrences as $row ) {
				if ( $row['id'] === $occurrence_id ) {
					return self::boardForTask( (int) $row['task_id'] );
				}
			}
			return null;
		}

		/** Whole harness state, for byte-identical and second-run checks. */
		public static function snapshot(): string {
			return serialize(
				array(
					self::$tasks,
					self::$assignments,
					self::$comments,
					self::$private_notes,
					self::$private_audit,
					self::$work_entries,
					self::$allocations,
					self::$occurrences,
					self::$history,
					self::$board_events,
					self::$project_assignments,
					self::$project_references,
					self::$project_layouts,
					self::$change_buffers,
					self::$resolutions,
					self::$work_audit,
					self::$suggestion_decisions,
					self::$inbox_delegates,
					self::$group_shares,
					self::$relationships,
					self::$projects,
					self::$categories,
					self::$statuses,
					self::$deleted_tasks,
					self::$moved_tasks,
					self::$preserved_notes,
					self::$deleted_task_files,
					self::$structure_boards,
				)
			);
		}

		/**
		 * Take the first $limit matching rows, like a LIMIT clause.
		 *
		 * @param array $rows Rows.
		 * @param int   $limit Limit.
		 * @return array First rows and count removed by the caller.
		 */
		public static function take( array $rows, int $limit ): array {
			return array_slice( $rows, 0, $limit );
		}
	}

	final class TaskPrivacyWpdb {
		public string $last_error = '';
		public string $prefix = 'wp_';
		public array $queries = array();
		public bool $throw_queries = false;

		public function prepare( string $sql, mixed ...$args ): string {
			$flat = count( $args ) === 1 && is_array( $args[0] ) ? $args[0] : $args;
			return (string) json_encode( array( $sql, $flat ) );
		}

		public function get_results( string $encoded, mixed $format = null ): ?array {
			[$sql, $a] = json_decode( $encoded, true );
			$this->queries[] = $sql;
			$this->last_error = '';
			$is_count = str_contains( $sql, 'COUNT(*)' );

			if ( str_contains( $sql, 'COUNT(*) AS total' ) && str_contains( $sql, 'parent_task_id IS NULL' ) ) {
				$board_tasks = array_values( array_filter( TaskPrivacyHarness::$tasks, static fn( $r ) => $r['board_name'] === $a[0] ) );
				$board_ids = array_column( $board_tasks, 'id' );
				$roots = array_values( array_filter( $board_tasks, static fn( $r ) => null === $r['parent_task_id'] || ! in_array( $r['parent_task_id'], $board_ids, true ) ) );
				$excluded = array_slice( $a, 2 );
				$roots = array_values( array_filter( $roots, static fn( $r ) => ! in_array( $r['id'], $excluded, true ) ) );
				return array( array( 'total' => count( $roots ) ) );
			}
			if ( str_contains( $sql, 'SELECT t.id, t.creator_id' ) ) {
				$board_tasks = array_values( array_filter( TaskPrivacyHarness::$tasks, static fn( $r ) => $r['board_name'] === $a[0] ) );
				$board_ids = array_column( $board_tasks, 'id' );
				$roots = array_values( array_filter( $board_tasks, static fn( $r ) => null === $r['parent_task_id'] || ! in_array( $r['parent_task_id'], $board_ids, true ) ) );
				$excluded = array_slice( $a, 2, -1 );
				$roots = array_values( array_filter( $roots, static fn( $r ) => ! in_array( $r['id'], $excluded, true ) ) );
				return array_slice( $roots, 0, (int) end( $a ) );
			}
			if ( str_contains( $sql, 'parent_task_id = %d' ) && str_contains( $sql, 'SELECT id, creator_id, name, parent_task_id FROM' ) ) {
				return array_values( array_filter( TaskPrivacyHarness::$tasks, static fn( $r ) => $r['board_name'] === $a[0] && $r['parent_task_id'] === $a[1] ) );
			}

			$filter = null;
			$table  = '';
			if ( str_contains( $sql, '_tasks t' ) || str_contains( $sql, 'FROM wp_pandat69_tasks' ) ) {
				$table  = 'tasks';
				$filter = static fn( $r ) => $r['creator_id'] === $a[0] || TaskPrivacyHarness::assigned( (int) $r['id'], (int) $a[0] );
			} elseif ( str_contains( $sql, '_comments' ) ) {
				$table  = 'comments';
				$filter = static fn( $r ) => $r['user_id'] === $a[0];
			} elseif ( str_contains( $sql, '_task_private_notes' ) ) {
				$table  = 'private_notes';
				$filter = static fn( $r ) => $r['owner_user_id'] === $a[0];
			} elseif ( str_contains( $sql, '_work_entries' ) ) {
				$table  = 'work_entries';
				$filter = static fn( $r ) => $r['user_id'] === $a[0] || $r['created_by'] === $a[0];
			} elseif ( str_contains( $sql, '_task_history' ) ) {
				$table  = 'history';
				$filter = static fn( $r ) => $r['user_id'] === $a[0];
			} elseif ( str_contains( $sql, '_board_events' ) ) {
				$table  = 'board_events';
				$filter = static fn( $r ) => $r['actor_id'] === $a[0];
			}
			if ( null === $filter ) {
				throw new RuntimeException( 'Unimplemented fixture read: ' . $sql );
			}
			$rows = array_values( array_filter( TaskPrivacyHarness::${$table}, $filter ) );
			if ( $is_count ) {
				return array( array( 'total' => count( $rows ) ) );
			}
			$limit  = (int) end( $a );
			$offset = (int) $a[ count( $a ) - 2 ];
			// export_page appends limit then offset, so the last two args are limit, offset.
			$limit  = (int) $a[ count( $a ) - 2 ];
			$offset = (int) end( $a );
			return array_slice( $rows, $offset, $limit );
		}

		public function query( string $encoded ): int|false {
			[$sql, $a] = json_decode( $encoded, true );
			$this->queries[] = $sql;
			$this->last_error = '';
			if ( $this->throw_queries ) {
				throw new RuntimeException( 'Synthetic storage failure.' );
			}
			$limit = (int) end( $a );

			// Retirement (D17) statements first: several share a table prefix with the erasure statements below.
			if ( str_contains( $sql, 'DELETE FROM wp_pandat69_project_assignments' ) ) {
				return self::deleteWhere( 'project_assignments', static fn( $r ) => $r['user_id'] === $a[0], $limit );
			}
			if ( str_contains( $sql, 'DELETE FROM wp_pandat69_inbox_delegates' ) ) {
				return self::deleteWhere( 'inbox_delegates', static fn( $r ) => $r['owner_user_id'] === $a[0] || $r['user_id'] === $a[0], $limit );
			}
			if ( str_contains( $sql, 'DELETE FROM wp_pandat69_work_suggestion_decisions' ) ) {
				return self::deleteWhere( 'suggestion_decisions', static fn( $r ) => $r['user_id'] === $a[0], $limit );
			}
			if ( str_contains( $sql, 'DELETE FROM wp_pandat69_work_log_group_shares' ) ) {
				return self::deleteWhere( 'group_shares', static fn( $r ) => $r['user_id'] === $a[0], $limit );
			}
			if ( str_contains( $sql, 'UPDATE wp_pandat69_work_entries SET user_id = 0 WHERE' ) ) {
				return self::updateWhere( 'work_entries', 'user_id', 0, $a[0], $limit );
			}
			if ( str_contains( $sql, 'UPDATE wp_pandat69_work_entries SET created_by = 0 WHERE' ) && ! str_contains( $sql, 'user_id <>' ) ) {
				return self::updateWhere( 'work_entries', 'created_by', 0, $a[0], $limit );
			}
			if ( str_contains( $sql, 'UPDATE wp_pandat69_task_time_resolutions SET user_id = 0' ) ) {
				$n = 0;
				foreach ( TaskPrivacyHarness::$resolutions as &$row ) {
					if ( $n >= $limit || $row['user_id'] !== $a[0] ) {
						continue;
					}
					$collides = false;
					foreach ( TaskPrivacyHarness::$resolutions as $other ) {
						if ( $other['id'] !== $row['id'] && 0 === $other['user_id'] && $other['occurrence_id'] === $row['occurrence_id'] && $other['revision'] === $row['revision'] ) {
							$collides = true;
							break;
						}
					}
					if ( ! $collides ) {
						$row['user_id'] = 0;
						$n++;
					}
				}
				unset( $row );
				return $n;
			}
			if ( str_contains( $sql, 'UPDATE wp_pandat69_task_time_resolutions SET resolved_by = 0' ) ) {
				$n = 0;
				foreach ( TaskPrivacyHarness::$resolutions as &$row ) {
					if ( $n >= $limit || $row['resolved_by'] !== $a[0] ) {
						continue;
					}
					$collides = false;
					foreach ( TaskPrivacyHarness::$resolutions as $other ) {
						if ( $row['user_id'] === $a[0] && $other['id'] !== $row['id'] && 0 === $other['user_id'] && $other['occurrence_id'] === $row['occurrence_id'] && $other['revision'] === $row['revision'] ) {
							$collides = true;
							break;
						}
					}
					if ( ! $collides ) {
						$row['resolved_by'] = 0;
						$n++;
					}
				}
				unset( $row );
				return $n;
			}
			if ( str_contains( $sql, 'UPDATE wp_pandat69_comments SET user_id = 0' ) ) {
				$n = 0;
				foreach ( TaskPrivacyHarness::$comments as &$row ) {
					if ( $n < $limit && $row['user_id'] === $a[0] ) {
						$row['user_id'] = 0;
						$n++;
					}
				}
				unset( $row );
				return $n;
			}
			if ( str_contains( $sql, 'UPDATE wp_pandat69_task_change_buffers SET' ) ) {
				return self::updateWhere( 'change_buffers', 'actor_id', 0, $a[0], $limit );
			}
			if ( str_contains( $sql, 'UPDATE wp_pandat69_work_audit_log SET' ) ) {
				return self::updateWhere( 'work_audit', 'actor_id', 0, $a[0], $limit );
			}
			if ( str_contains( $sql, 'UPDATE wp_pandat69_project_task_references SET' ) ) {
				return self::updateWhere( 'project_references', 'created_by', 0, $a[0], $limit );
			}
			if ( str_contains( $sql, 'UPDATE wp_pandat69_project_flow_layouts SET' ) ) {
				return self::updateWhere( 'project_layouts', 'updated_by', 0, $a[0], $limit );
			}

			if ( str_contains( $sql, 'DELETE FROM wp_pandat69_work_entries' ) ) {
				$kept    = array();
				$deleted = 0;
				foreach ( TaskPrivacyHarness::$work_entries as $row ) {
					if ( $deleted < $limit && $row['user_id'] === $a[0] && ! TaskPrivacyHarness::entryRetained( (int) $row['id'] ) ) {
						$deleted++;
						continue;
					}
					$kept[] = $row;
				}
				TaskPrivacyHarness::$work_entries = $kept;
				return $deleted;
			}
			if ( str_contains( $sql, 'UPDATE wp_pandat69_work_entries SET user_id = 0' ) ) {
				$n = 0;
				foreach ( TaskPrivacyHarness::$work_entries as &$row ) {
					if ( $n < $limit && $row['user_id'] === $a[0] && TaskPrivacyHarness::entryRetained( (int) $row['id'] ) ) {
						$row['user_id'] = 0;
						$row['created_by'] = 0;
						$row['notes'] = null;
						$n++;
					}
				}
				unset( $row );
				return $n;
			}
			if ( str_contains( $sql, 'UPDATE wp_pandat69_work_entries SET created_by = 0' ) ) {
				$n = 0;
				foreach ( TaskPrivacyHarness::$work_entries as &$row ) {
					if ( $n < $limit && $row['created_by'] === $a[0] && $row['user_id'] !== $a[0] ) {
						$row['created_by'] = 0;
						$n++;
					}
				}
				unset( $row );
				return $n;
			}
			if ( str_contains( $sql, 'DELETE FROM wp_pandat69_task_private_notes' ) ) {
				return self::deleteWhere( 'private_notes', static fn( $r ) => $r['owner_user_id'] === $a[0], $limit );
			}
			if ( str_contains( $sql, 'DELETE FROM wp_pandat69_task_private_note_audit' ) ) {
				return self::deleteWhere( 'private_audit', static fn( $r ) => $r['actor_id'] === $a[0], $limit );
			}
			if ( str_contains( $sql, 'DELETE FROM wp_pandat69_assignments' ) ) {
				return self::deleteWhere( 'assignments', static fn( $r ) => $r['user_id'] === $a[0], $limit );
			}
			if ( str_contains( $sql, 'UPDATE wp_pandat69_comments SET' ) ) {
				$n = 0;
				foreach ( TaskPrivacyHarness::$comments as &$row ) {
					if ( $n < $limit && $row['user_id'] === $a[0] ) {
						$row['comment_text'] = '';
						$row['user_id'] = 0;
						$n++;
					}
				}
				unset( $row );
				return $n;
			}
			if ( str_contains( $sql, 'UPDATE wp_pandat69_tasks SET creator_id = NULL' ) ) {
				return self::updateWhere( 'tasks', 'creator_id', null, $a[0], $limit );
			}
			if ( str_contains( $sql, 'UPDATE wp_pandat69_task_work_occurrences SET' ) ) {
				return self::updateWhere( 'occurrences', 'creator_id_snapshot', null, $a[0], $limit );
			}
			if ( str_contains( $sql, 'UPDATE wp_pandat69_task_history SET' ) ) {
				return self::updateWhere( 'history', 'user_id', 0, $a[0], $limit );
			}
			if ( str_contains( $sql, 'UPDATE wp_pandat69_board_events SET' ) ) {
				return self::updateWhere( 'board_events', 'actor_id', 0, $a[0], $limit );
			}
			throw new RuntimeException( 'Unimplemented fixture write: ' . $sql );
		}

		private static function deleteWhere( string $field, callable $match, int $limit ): int {
			$kept    = array();
			$deleted = 0;
			foreach ( TaskPrivacyHarness::${$field} as $row ) {
				if ( $deleted < $limit && $match( $row ) ) {
					$deleted++;
					continue;
				}
				$kept[] = $row;
			}
			TaskPrivacyHarness::${$field} = $kept;
			return $deleted;
		}

		private static function updateWhere( string $field, string $column, mixed $value, int $uid, int $limit ): int {
			$n = 0;
			foreach ( TaskPrivacyHarness::${$field} as &$row ) {
				if ( $n < $limit && $row[ $column ] === $uid ) {
					$row[ $column ] = $value;
					$n++;
				}
			}
			unset( $row );
			return $n;
		}
	}

	$GLOBALS['wpdb']                  = new TaskPrivacyWpdb();
	$GLOBALS['task_privacy_hooks']   = array();
	$GLOBALS['task_privacy_signals'] = array();
	$GLOBALS['task_privacy_users']   = array(
		'alice@example.test' => new WP_User( 7, 'alice@example.test' ),
		'bob@example.test'   => new WP_User( 9, 'bob@example.test' ),
	);
	$GLOBALS['task_privacy_scheduled']        = array();
	$GLOBALS['task_privacy_existing_users']   = array();
	$GLOBALS['task_privacy_transients']        = array();
	$checks = 0;
	TaskPrivacyHarness::reset();
}

namespace Pandatask\Infrastructure\Persistence {
	final class DatabaseContext {
		public static function getDbPrefix(): string { return 'wp_pandat69_'; }
	}

	final class NoteRepository {
		public static function query_failed(): bool { return '' !== $GLOBALS['wpdb']->last_error; }
	}
}

namespace {
	use Pandatask\Infrastructure\Persistence\TaskPrivacyRepository;
	use Pandatask\Infrastructure\Privacy\TaskPrivacyRegistrar;

	require dirname( __DIR__ ) . '/src/Infrastructure/Persistence/TaskPrivacyRepository.php';
	require dirname( __DIR__ ) . '/src/Infrastructure/Privacy/TaskPrivacyRegistrar.php';
	require dirname( __DIR__ ) . '/src/Application/Task/PersonalBoardRetirementService.php';

	// Collaborator doubles for the real PersonalBoardRetirementService.
	// The mutation fake mirrors the ordinary deletion cascade (tombstone
	// occurrences, delete task-attached rows and relationships either
	// way, unlink subtasks, record attachment-file deletion); the mover
	// fake mirrors updateTask's board-change refusal while descendants
	// remain on the source board, and its parent-link reset.
	final class PersonalBoardFakeMutation {
		public array $fail_ids = array();
		public array $updates = array();

		public function deleteTaskForAccountDeletion( $task_id ) {
			$task_id = (int) $task_id;
			if ( in_array( $task_id, $this->fail_ids, true ) ) {
				return new WP_Error( 'pandatask_delete_failed' );
			}
			foreach ( TaskPrivacyHarness::$occurrences as &$occurrence ) {
				if ( $occurrence['task_id'] === $task_id ) {
					$occurrence['tombstoned_at'] = '2026-12-15 00:00:00';
					if ( 'open' === ( $occurrence['state'] ?? 'open' ) ) {
						$occurrence['state'] = 'cancelled';
					}
				}
			}
			unset( $occurrence );
			TaskPrivacyHarness::$assignments        = array_values( array_filter( TaskPrivacyHarness::$assignments, static fn( $r ) => $r['task_id'] !== $task_id ) );
			TaskPrivacyHarness::$comments           = array_values( array_filter( TaskPrivacyHarness::$comments, static fn( $r ) => $r['task_id'] !== $task_id ) );
			TaskPrivacyHarness::$history            = array_values( array_filter( TaskPrivacyHarness::$history, static fn( $r ) => $r['task_id'] !== $task_id ) );
			TaskPrivacyHarness::$change_buffers     = array_values( array_filter( TaskPrivacyHarness::$change_buffers, static fn( $r ) => $r['task_id'] !== $task_id ) );
			TaskPrivacyHarness::$private_notes      = array_values( array_filter( TaskPrivacyHarness::$private_notes, static fn( $r ) => $r['task_id'] !== $task_id ) );
			TaskPrivacyHarness::$private_audit      = array_values( array_filter( TaskPrivacyHarness::$private_audit, static fn( $r ) => $r['task_id'] !== $task_id ) );
			TaskPrivacyHarness::$relationships      = array_values( array_filter( TaskPrivacyHarness::$relationships, static fn( $r ) => $r['task_id'] !== $task_id && $r['predecessor_id'] !== $task_id ) );
			foreach ( TaskPrivacyHarness::$tasks as &$row ) {
				if ( ( $row['parent_task_id'] ?? null ) === $task_id ) {
					$row['parent_task_id'] = null;
				}
			}
			unset( $row );
			TaskPrivacyHarness::$tasks = array_values( array_filter( TaskPrivacyHarness::$tasks, static fn( $r ) => $r['id'] !== $task_id ) );
			TaskPrivacyHarness::$deleted_tasks[]      = $task_id;
			TaskPrivacyHarness::$deleted_task_files[] = $task_id;
			return true;
		}

		public function updateTask( $task_id, $data, $comment = '', $actor_id = null ) {
			unset( $comment, $actor_id );
			$this->updates[] = array( (int) $task_id, $data );
			if ( array_key_exists( 'parent_task_id', (array) $data ) ) {
				foreach ( TaskPrivacyHarness::$tasks as &$row ) {
					if ( $row['id'] === (int) $task_id ) {
						$row['parent_task_id'] = $data['parent_task_id'];
					}
				}
				unset( $row );
			}
			return true;
		}
	}

	final class PersonalBoardFakeMover {
		public array $fail_ids = array();

		public function moveForAccountDeletion( $task_id, $destination_board ) {
			$task_id = (int) $task_id;
			if ( in_array( $task_id, $this->fail_ids, true ) ) {
				return new WP_Error( 'pandatask_move_failed' );
			}
			$task = null;
			foreach ( TaskPrivacyHarness::$tasks as $row ) {
				if ( $row['id'] === $task_id ) {
					$task = $row;
				}
			}
			if ( null === $task ) {
				return new WP_Error( 'rest_task_not_found' );
			}
			$source_board = $task['board_name'];
			$descendants  = array();
			$frontier     = array( $task_id );
			while ( ! empty( $frontier ) ) {
				$next = array();
				foreach ( TaskPrivacyHarness::$tasks as $row ) {
					if ( in_array( $row['parent_task_id'] ?? null, $frontier, true ) ) {
						$descendants[] = $row;
						$next[]        = $row['id'];
					}
				}
				$frontier = $next;
			}
			foreach ( $descendants as $descendant ) {
				if ( $descendant['board_name'] === $source_board ) {
					return new WP_Error( 'pandatask_task_has_children' );
				}
			}
			foreach ( TaskPrivacyHarness::$tasks as &$row ) {
				if ( $row['id'] === $task_id ) {
					$row['board_name'] = $destination_board;
					$parent_id         = $row['parent_task_id'] ?? null;
					if ( null !== $parent_id ) {
						foreach ( TaskPrivacyHarness::$tasks as $parent ) {
							if ( $parent['id'] === $parent_id && $parent['board_name'] !== $destination_board ) {
								$row['parent_task_id'] = null;
							}
						}
					}
				}
			}
			unset( $row );
			TaskPrivacyHarness::$moved_tasks[] = $task_id;
			return true;
		}
	}

	final class PersonalBoardFakePrivateNotes {
		public function findNoteByTaskId( $task_id ) {
			foreach ( TaskPrivacyHarness::$private_notes as $row ) {
				if ( $row['task_id'] === (int) $task_id ) {
					return (object) $row;
				}
			}
			return null;
		}
	}

	final class PersonalBoardFakeNoteWriter {
		public bool $fail = false;

		public function capture( array $input, int $actor ) {
			if ( $this->fail ) {
				return new WP_Error( 'pandatask_note_storage' );
			}
			$task_id = 0;
			if ( isset( $input['capture_id'] ) && preg_match( '/preserve-(\d+)-/', (string) $input['capture_id'], $matches ) ) {
				$task_id = (int) $matches[1];
			}
			TaskPrivacyHarness::$preserved_notes[] = array(
				'task_id'       => $task_id,
				'owner_user_id' => $actor,
				'content'       => (string) ( $input['content'] ?? '' ),
			);
			return array( 'id' => 9000 + count( TaskPrivacyHarness::$preserved_notes ) );
		}
	}

	final class PersonalBoardFakeProjectRepository {
		public function findForBoard( $board ) {
			return array_map(
				static fn( $r ) => (object) $r,
				array_values( array_filter( TaskPrivacyHarness::$projects, static fn( $r ) => $r['board_name'] === $board ) )
			);
		}
	}

	final class PersonalBoardFakeProjectService {
		public function deleteProject( $project_id ) {
			foreach ( TaskPrivacyHarness::$projects as $row ) {
				if ( ( $row['parent_project_id'] ?? null ) === (int) $project_id ) {
					return new WP_Error( 'project_has_children' );
				}
			}
			TaskPrivacyHarness::$projects = array_values( array_filter( TaskPrivacyHarness::$projects, static fn( $r ) => $r['id'] !== (int) $project_id ) );
			return true;
		}
	}

	final class PersonalBoardFakeCategoryRepository {
		public function findForBoard( $board ) {
			return array_map(
				static fn( $r ) => (object) $r,
				array_values( array_filter( TaskPrivacyHarness::$categories, static fn( $r ) => $r['board_name'] === $board ) )
			);
		}
	}

	final class PersonalBoardFakeCategoryService {
		public function deleteCategory( $category_id, $board ) {
			TaskPrivacyHarness::$categories = array_values(
				array_filter(
					TaskPrivacyHarness::$categories,
					static fn( $r ) => ! ( $r['id'] === (int) $category_id && $r['board_name'] === $board )
				)
			);
			return true;
		}
	}

	final class PersonalBoardFakeStatusRepository {
		public function findForBoard( $board ) {
			return array_map(
				static fn( $r ) => (object) $r,
				array_values( array_filter( TaskPrivacyHarness::$statuses, static fn( $r ) => $r['board_name'] === $board ) )
			);
		}
	}

	final class PersonalBoardFakeStatusService {
		public function deleteStatus( $board, $status_key ) {
			TaskPrivacyHarness::$statuses = array_values(
				array_filter(
					TaskPrivacyHarness::$statuses,
					static fn( $r ) => ! ( $r['board_name'] === $board && $r['status_key'] === $status_key )
				)
			);
			return true;
		}
	}

	/**
	 * Build a registrar wired to the real retirement service over fakes.
	 *
	 * @param int $max_batches Inline batch guard.
	 * @return array{0: TaskPrivacyRegistrar, 1: PersonalBoardFakeMutation, 2: PersonalBoardFakeMover, 3: PersonalBoardFakeNoteWriter}
	 */
	function personal_test_registrar( int $max_batches = 1000 ): array {
		$mutation = new PersonalBoardFakeMutation();
		$mover    = new PersonalBoardFakeMover();
		$writer   = new PersonalBoardFakeNoteWriter();
		$service  = new \Pandatask\Application\Task\PersonalBoardRetirementService(
			new TaskPrivacyRepository(),
			$mutation,
			$mover,
			new PersonalBoardFakePrivateNotes(),
			$writer,
			new PersonalBoardFakeProjectRepository(),
			new PersonalBoardFakeProjectService(),
			new PersonalBoardFakeCategoryRepository(),
			new PersonalBoardFakeCategoryService(),
			new PersonalBoardFakeStatusRepository(),
			new PersonalBoardFakeStatusService()
		);
		return array( new TaskPrivacyRegistrar( new TaskPrivacyRepository(), $max_batches, $service ), $mutation, $mover, $writer );
	}

	function task_privacy_check( bool $condition, string $label ): void {
		if ( ! $condition ) {
			throw new RuntimeException( $label );
		}
		$GLOBALS['checks']++;
	}

	function task_privacy_row( array $rows, string $key, mixed $value ): ?array {
		foreach ( $rows as $row ) {
			if ( ( $row[ $key ] ?? null ) === $value ) {
				return $row;
			}
		}
		return null;
	}

	[ $registrar, $fake_mutation, $fake_mover, $fake_writer ] = personal_test_registrar();

	// Registration shape.
	$exporters = $registrar->exporters( array() );
	task_privacy_check( isset( $exporters['pandatask-tasks-work']['callback'] ), 'Exporter registered.' );
	$erasers = $registrar->erasers( array() );
	task_privacy_check( isset( $erasers['pandatask-tasks-work']['callback'] ), 'Eraser registered.' );

	// register() hooks the two privacy filters and, since D17, account
	// deletion to the lighter retirement path (not the full erasure).
	unset( $GLOBALS['task_privacy_hooks']['deleted_user'] );
	$registrar->register();
	task_privacy_check( isset( $GLOBALS['task_privacy_hooks']['wp_privacy_personal_data_exporters'], $GLOBALS['task_privacy_hooks']['wp_privacy_personal_data_erasers'] ), 'Register hooks the privacy filters.' );
	$deleted_user_hook = $GLOBALS['task_privacy_hooks']['deleted_user'] ?? null;
	$deleted_user_callback = is_array( $deleted_user_hook ) ? ( $deleted_user_hook[0] ?? null ) : $deleted_user_hook;
	task_privacy_check( is_array( $deleted_user_callback ) && ( $deleted_user_callback[0] ?? null ) === $registrar && 'deleted_user' === ( $deleted_user_callback[1] ?? null ), 'Register hooks deleted_user to the Pandatask task handler.' );
	$retire_hook = $GLOBALS['task_privacy_hooks']['pandatask_task_retirement_continue'] ?? null;
	$retire_callback = is_array( $retire_hook ) ? ( $retire_hook[0] ?? null ) : $retire_hook;
	task_privacy_check( is_array( $retire_callback ) && ( $retire_callback[0] ?? null ) === $registrar && 'retire_deleted_user_batch' === ( $retire_callback[1] ?? null ), 'Register hooks the retirement continuation.' );

	// Export: Alice appears in tasks 1, 2 and 4, never in Bob-only task 3.
	$page1 = $registrar->export_personal_data( 'alice@example.test', 1 );
	task_privacy_check( is_array( $page1 ) && 20 === count( $page1['data'] ) && false === $page1['done'], 'First export page holds twenty records and is not done.' );
	$ids1 = array_column( $page1['data'], 'item_id' );
	task_privacy_check( in_array( 'pandatask-tasks-1', $ids1, true ) && in_array( 'pandatask-tasks-2', $ids1, true ) && in_array( 'pandatask-tasks-4', $ids1, true ), 'Export includes created and assigned tasks.' );
	task_privacy_check( ! in_array( 'pandatask-tasks-3', $ids1, true ), 'Export excludes the other user-only task.' );

	$page2 = $registrar->export_personal_data( 'alice@example.test', 2 );
	task_privacy_check( is_array( $page2 ) && true === $page2['done'] && count( $page2['data'] ) > 0, 'Second export page finishes the export.' );
	$all_ids = array_merge( $ids1, array_column( $page2['data'], 'item_id' ) );
	task_privacy_check( count( $all_ids ) === count( array_unique( $all_ids ) ), 'Export pages do not repeat records.' );
	foreach ( array( 'pandatask-comments-1', 'pandatask-private_notes-1', 'pandatask-work_entries-1', 'pandatask-work_entries-3', 'pandatask-history-1', 'pandatask-board_events-1' ) as $expected_id ) {
		task_privacy_check( in_array( $expected_id, $all_ids, true ), 'Export includes ' . $expected_id . '.' );
	}
	foreach ( array( 'pandatask-comments-2', 'pandatask-private_notes-2', 'pandatask-work_entries-4', 'pandatask-history-2', 'pandatask-board_events-2' ) as $unexpected_id ) {
		task_privacy_check( ! in_array( $unexpected_id, $all_ids, true ), 'Export excludes ' . $unexpected_id . '.' );
	}
	$unknown = $registrar->export_personal_data( 'nobody@example.test', 1 );
	task_privacy_check( is_array( $unknown ) && array() === $unknown['data'] && true === $unknown['done'], 'Unknown mailbox exports nothing.' );

	// Erasure across batches, as WordPress drives it.
	$removed_seen  = false;
	$retained_seen = false;
	$messages_seen = 0;
	for ( $i = 0; $i < 10; $i++ ) {
		$step = $registrar->erase_personal_data( 'alice@example.test', $i + 1 );
		task_privacy_check( is_array( $step ), 'Eraser batch responds.' );
		$removed_seen  = $removed_seen || $step['items_removed'];
		$retained_seen = $retained_seen || $step['items_retained'];
		$messages_seen += count( $step['messages'] );
		if ( $step['done'] ) {
			break;
		}
	}
	task_privacy_check( true === $removed_seen && true === $retained_seen && $messages_seen > 0, 'Eraser reports removed and anonymised records.' );

	$tasks = TaskPrivacyHarness::$tasks;
	task_privacy_check( null === task_privacy_row( $tasks, 'id', 1 )['creator_id'] && null === task_privacy_row( $tasks, 'id', 4 )['creator_id'], 'Created-by is anonymised on shared and solo tasks, rows kept.' );
	task_privacy_check( 9 === task_privacy_row( $tasks, 'id', 2 )['creator_id'], 'Other creator unchanged.' );
	task_privacy_check( ! TaskPrivacyHarness::assigned( 1, 7 ) && ! TaskPrivacyHarness::assigned( 2, 7 ) && TaskPrivacyHarness::assigned( 1, 9 ), 'Assignments removed only for the erased user.' );

	$alice_comment = task_privacy_row( TaskPrivacyHarness::$comments, 'id', 1 );
	task_privacy_check( null !== $alice_comment && '' === $alice_comment['comment_text'] && 0 === $alice_comment['user_id'], 'Comment text removed and attribution anonymised, row kept.' );
	task_privacy_check( 'Bob comment' === task_privacy_row( TaskPrivacyHarness::$comments, 'id', 2 )['comment_text'], 'Other comment unchanged.' );

	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$private_notes, 'task_id', 1 ), 'Private working note removed.' );
	task_privacy_check( null !== task_privacy_row( TaskPrivacyHarness::$private_notes, 'task_id', 2 ), 'Other private working note kept.' );
	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$private_audit, 'actor_id', 7 ), 'Private note audit rows for the user removed.' );

	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$work_entries, 'id', 1 ), 'Dependent-free work entry removed.' );
	$retained_entry = task_privacy_row( TaskPrivacyHarness::$work_entries, 'id', 2 );
	task_privacy_check( null !== $retained_entry && 0 === $retained_entry['user_id'] && 0 === $retained_entry['created_by'] && null === $retained_entry['notes'], 'Work entry with a dependent allocation retained and anonymised.' );
	$bob_entry = task_privacy_row( TaskPrivacyHarness::$work_entries, 'id', 3 );
	task_privacy_check( null !== $bob_entry && 9 === $bob_entry['user_id'] && 0 === $bob_entry['created_by'] && 'bob entry notes' === $bob_entry['notes'], 'Entry logged for another person keeps owner and notes, loses creator.' );
	task_privacy_check( 9 === task_privacy_row( TaskPrivacyHarness::$work_entries, 'id', 4 )['user_id'], 'Other work entry unchanged.' );

	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$occurrences, 'id', 1 )['creator_id_snapshot'], 'Occurrence creator snapshot anonymised.' );
	task_privacy_check( 0 === task_privacy_row( TaskPrivacyHarness::$history, 'id', 1 )['user_id'] && 9 === task_privacy_row( TaskPrivacyHarness::$history, 'id', 2 )['user_id'], 'History anonymised only for the erased user.' );
	task_privacy_check( 0 === task_privacy_row( TaskPrivacyHarness::$board_events, 'id', 1 )['actor_id'], 'Board event actor anonymised.' );

	$unknown_erase = $registrar->erase_personal_data( 'nobody@example.test', 1 );
	task_privacy_check( is_array( $unknown_erase ) && true === $unknown_erase['done'] && false === $unknown_erase['items_removed'], 'Unknown mailbox erases nothing.' );

	// Account deletion (D17): deleted_user runs the lighter retirement path.
	TaskPrivacyHarness::reset();
	$bob_comment_before    = task_privacy_row( TaskPrivacyHarness::$comments, 'id', 2 );
	$bob_note_before       = task_privacy_row( TaskPrivacyHarness::$private_notes, 'task_id', 2 );
	$bob_assignment_before = task_privacy_row( TaskPrivacyHarness::$assignments, 'id', 2 );
	$bob_entry_before      = task_privacy_row( TaskPrivacyHarness::$work_entries, 'id', 4 );
	$bob_occurrence_before = task_privacy_row( TaskPrivacyHarness::$occurrences, 'id', 2 );
	$bob_history_before    = task_privacy_row( TaskPrivacyHarness::$history, 'id', 2 );
	$bob_event_before      = task_privacy_row( TaskPrivacyHarness::$board_events, 'id', 2 );
	$bob_project_before    = task_privacy_row( TaskPrivacyHarness::$project_assignments, 'id', 2 );
	$bob_reference_before  = task_privacy_row( TaskPrivacyHarness::$project_references, 'id', 2 );
	$bob_layout_before     = task_privacy_row( TaskPrivacyHarness::$project_layouts, 'project_id', 11 );
	$bob_buffer_before     = task_privacy_row( TaskPrivacyHarness::$change_buffers, 'id', 2 );
	$bob_audit_before      = task_privacy_row( TaskPrivacyHarness::$work_audit, 'id', 2 );
	$bob_decision_before   = task_privacy_row( TaskPrivacyHarness::$suggestion_decisions, 'id', 2 );
	$bob_delegate_before   = task_privacy_row( TaskPrivacyHarness::$inbox_delegates, 'id', 3 );
	$owner_delegate_before = task_privacy_row( TaskPrivacyHarness::$inbox_delegates, 'id', 1 );
	$moved_task_before     = task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 5 );
	$bob_tree_root_before  = task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 8 );
	$bob_tree_child_before = task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 9 );
	$waiting_task_before   = task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 7 );
	$personal_allocation_before = task_privacy_row( TaskPrivacyHarness::$allocations, 'id', 2 );
	$bob_share_before      = task_privacy_row( TaskPrivacyHarness::$group_shares, 'id', 3 );
	$former_share_before   = task_privacy_row( TaskPrivacyHarness::$group_shares, 'id', 4 );
	$former_resolution_before = task_privacy_row( TaskPrivacyHarness::$resolutions, 'id', 2 );
	$registrar->deleted_user( 7, null, new WP_User( 7, 'alice@example.test' ) );

	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$private_notes, 'task_id', 1 ), 'Retirement removes the shared-task private working note.' );
	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$private_notes, 'task_id', 4 ), 'Personal-board private note deleted with its task.' );
	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$private_audit, 'id', 1 ) && null !== task_privacy_row( TaskPrivacyHarness::$private_audit, 'id', 2 ) && null === task_privacy_row( TaskPrivacyHarness::$private_audit, 'id', 3 ), 'Private note audit rows removed everywhere, including the personal board.' );
	task_privacy_check( ! TaskPrivacyHarness::assigned( 1, 7 ) && ! TaskPrivacyHarness::assigned( 2, 7 ) && ! TaskPrivacyHarness::assigned( 4, 7 ), 'Assignments removed on shared and personal-board tasks.' );
	task_privacy_check( in_array( 4, TaskPrivacyHarness::$deleted_tasks, true ) && in_array( 6, TaskPrivacyHarness::$deleted_tasks, true ) && in_array( 5, TaskPrivacyHarness::$moved_tasks, true ) && in_array( 4, TaskPrivacyHarness::$deleted_task_files, true ), 'Personal tasks and subtask deleted through the deletion path, other-created task moved.' );
	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 6 ) && null === task_privacy_row( TaskPrivacyHarness::$relationships, 'id', 1 ) && null !== task_privacy_row( TaskPrivacyHarness::$relationships, 'id', 2 ), 'Subtask gone and waiting-on relationship removed both ways.' );
	task_privacy_check( $waiting_task_before === task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 7 ), 'Group task waiting on a deleted personal task otherwise untouched.' );
	task_privacy_check( 1 === count( TaskPrivacyHarness::$preserved_notes ) && 6 === TaskPrivacyHarness::$preserved_notes[0]['task_id'] && 9 === TaskPrivacyHarness::$preserved_notes[0]['owner_user_id'] && 'Bob note on Alice subtask' === TaskPrivacyHarness::$preserved_notes[0]['content'], 'Other member private working note preserved before its task was deleted.' );
	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$projects, 'id', 20 ) && null === task_privacy_row( TaskPrivacyHarness::$projects, 'id', 21 ) && null !== task_privacy_row( TaskPrivacyHarness::$projects, 'id', 10 ) && null === task_privacy_row( TaskPrivacyHarness::$categories, 'id', 2 ) && null !== task_privacy_row( TaskPrivacyHarness::$categories, 'id', 1 ) && 0 === count( array_filter( TaskPrivacyHarness::$statuses, static fn( $r ) => 'user_7' === $r['board_name'] ) ) && 1 === count( array_filter( TaskPrivacyHarness::$statuses, static fn( $r ) => 'team' === $r['board_name'] ) ), 'Personal board structure (projects, categories, statuses) removed, other boards kept.' );
	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$project_assignments, 'id', 1 ) && null !== task_privacy_row( TaskPrivacyHarness::$project_assignments, 'id', 2 ), 'Project assignments removed only for the deleted user.' );
	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$inbox_delegates, 'id', 1 ) && null === task_privacy_row( TaskPrivacyHarness::$inbox_delegates, 'id', 2 ) && null !== task_privacy_row( TaskPrivacyHarness::$inbox_delegates, 'id', 3 ), 'Delegation rows removed in both directions.' );
	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$suggestion_decisions, 'id', 1 ), 'Work suggestion decisions removed for the deleted user.' );
	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$group_shares, 'user_id', 7 ), 'Group work-log shares removed for the deleted user.' );

	$alice_comment = task_privacy_row( TaskPrivacyHarness::$comments, 'id', 1 );
	task_privacy_check( null !== $alice_comment && 'Alice comment' === $alice_comment['comment_text'] && 0 === $alice_comment['user_id'], 'Comment text kept, attributed to user 0.' );
	$filler_comment = task_privacy_row( TaskPrivacyHarness::$comments, 'id', 100 );
	task_privacy_check( null !== $filler_comment && 'Alice filler 0' === $filler_comment['comment_text'] && 0 === $filler_comment['user_id'], 'Every comment keeps its text under retirement.' );
	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$comments, 'id', 3 ) && null === task_privacy_row( TaskPrivacyHarness::$comments, 'id', 4 ), 'Comments on deleted personal-board tasks gone with the cascade.' );
	$moved_comment = task_privacy_row( TaskPrivacyHarness::$comments, 'id', 5 );
	task_privacy_check( null !== $moved_comment && 9 === $moved_comment['user_id'] && 'Bob on moved task' === $moved_comment['comment_text'], 'Moved task keeps its comments intact.' );

	$retired_entry = task_privacy_row( TaskPrivacyHarness::$work_entries, 'id', 1 );
	task_privacy_check( null !== $retired_entry && 0 === $retired_entry['user_id'] && 0 === $retired_entry['created_by'] && 'alice only notes' === $retired_entry['notes'], 'Own work entry kept with its notes, attributed to user 0.' );
	$shared_entry = task_privacy_row( TaskPrivacyHarness::$work_entries, 'id', 2 );
	task_privacy_check( null !== $shared_entry && 0 === $shared_entry['user_id'] && 9 === $shared_entry['created_by'] && 'shared work notes' === $shared_entry['notes'], 'Shared work entry keeps notes and the other creator.' );
	$bob_logged_entry = task_privacy_row( TaskPrivacyHarness::$work_entries, 'id', 3 );
	task_privacy_check( null !== $bob_logged_entry && 9 === $bob_logged_entry['user_id'] && 0 === $bob_logged_entry['created_by'] && 'bob entry notes' === $bob_logged_entry['notes'], 'Entry logged for another person keeps owner and notes, loses the deleted creator.' );
	$personal_entry = task_privacy_row( TaskPrivacyHarness::$work_entries, 'id', 5 );
	task_privacy_check( null !== $personal_entry && 0 === $personal_entry['user_id'] && 0 === $personal_entry['created_by'] && 'personal entry notes' === $personal_entry['notes'], 'Work entry logged against a personal task survives anonymised with its notes.' );
	task_privacy_check( $personal_allocation_before === task_privacy_row( TaskPrivacyHarness::$allocations, 'id', 2 ), 'Personal-task allocation keeps every snapshot unchanged.' );
	$personal_occurrence = task_privacy_row( TaskPrivacyHarness::$occurrences, 'id', 3 );
	task_privacy_check( null !== $personal_occurrence && null === $personal_occurrence['creator_id_snapshot'] && null !== $personal_occurrence['tombstoned_at'], 'Personal occurrence tombstoned by the deletion path, creator snapshot anonymised, row kept.' );

	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 1 )['creator_id'] && 9 === task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 2 )['creator_id'], 'Shared task creator anonymised, other creator kept.' );
	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 4 ), 'Personal-board task row deleted.' );
	$moved_task_expected = $moved_task_before;
	$moved_task_expected['board_name'] = 'user_9';
	task_privacy_check( $moved_task_expected === task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 5 ), 'Other-created task moved to its creator board intact apart from the board name.' );
	$bob_tree_expected = $bob_tree_root_before;
	$bob_tree_expected['board_name'] = 'user_9';
	task_privacy_check( $bob_tree_expected === task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 8 ), 'Other member tree root moved whole.' );
	$bob_child_expected = $bob_tree_child_before;
	$bob_child_expected['board_name'] = 'user_9';
	task_privacy_check( $bob_child_expected === task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 9 ), 'Other member subtask moved with its parent link restored.' );
	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 10 ), 'Deleted member subtask under another member task deleted.' );
	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$occurrences, 'id', 1 )['creator_id_snapshot'], 'Occurrence snapshot anonymised on shared tasks.' );
	task_privacy_check( 0 === task_privacy_row( TaskPrivacyHarness::$history, 'id', 1 )['user_id'] && null === task_privacy_row( TaskPrivacyHarness::$history, 'id', 3 ), 'History anonymised on shared tasks, deleted with personal tasks.' );
	task_privacy_check( 0 === task_privacy_row( TaskPrivacyHarness::$board_events, 'id', 1 )['actor_id'] && 0 === task_privacy_row( TaskPrivacyHarness::$board_events, 'id', 3 )['actor_id'], 'Board event actors anonymised, including retained personal-board activity.' );
	task_privacy_check( 0 === task_privacy_row( TaskPrivacyHarness::$change_buffers, 'id', 1 )['actor_id'] && null === task_privacy_row( TaskPrivacyHarness::$change_buffers, 'id', 3 ), 'Change buffer anonymised on shared tasks, deleted with personal tasks.' );
	task_privacy_check( 0 === task_privacy_row( TaskPrivacyHarness::$work_audit, 'id', 1 )['actor_id'] && 0 === task_privacy_row( TaskPrivacyHarness::$work_audit, 'id', 3 )['actor_id'] && 0 === task_privacy_row( TaskPrivacyHarness::$work_audit, 'id', 4 )['actor_id'], 'Work audit actors anonymised everywhere.' );
	task_privacy_check( 0 === task_privacy_row( TaskPrivacyHarness::$project_references, 'id', 1 )['created_by'], 'Project-task reference creator anonymised.' );
	task_privacy_check( 0 === task_privacy_row( TaskPrivacyHarness::$project_layouts, 'project_id', 10 )['updated_by'], 'Project flow layout updater anonymised.' );

	$colliding_resolution = task_privacy_row( TaskPrivacyHarness::$resolutions, 'id', 1 );
	task_privacy_check( null !== $colliding_resolution && 7 === $colliding_resolution['user_id'] && 7 === $colliding_resolution['resolved_by'], 'Colliding time resolution left wholly untouched under the deleted ID, no record lost.' );
	task_privacy_check( 0 === task_privacy_row( TaskPrivacyHarness::$resolutions, 'id', 3 )['user_id'] && 9 === task_privacy_row( TaskPrivacyHarness::$resolutions, 'id', 3 )['resolved_by'], 'Non-colliding time resolution anonymised.' );
	task_privacy_check( 9 === task_privacy_row( TaskPrivacyHarness::$resolutions, 'id', 4 )['user_id'] && 0 === task_privacy_row( TaskPrivacyHarness::$resolutions, 'id', 4 )['resolved_by'], 'Other resolution keeps its user, loses the deleted resolver.' );
	$personal_resolution = task_privacy_row( TaskPrivacyHarness::$resolutions, 'id', 5 );
	task_privacy_check( null !== $personal_resolution && 0 === $personal_resolution['user_id'] && 0 === $personal_resolution['resolved_by'], 'Time resolution on a personal occurrence survives anonymised.' );

	task_privacy_check( $bob_comment_before === task_privacy_row( TaskPrivacyHarness::$comments, 'id', 2 ), 'Other comment byte-identical after retirement.' );
	task_privacy_check( $bob_note_before === task_privacy_row( TaskPrivacyHarness::$private_notes, 'task_id', 2 ), 'Other private note byte-identical after retirement.' );
	task_privacy_check( $bob_assignment_before === task_privacy_row( TaskPrivacyHarness::$assignments, 'id', 2 ), 'Other assignment byte-identical after retirement.' );
	task_privacy_check( $bob_entry_before === task_privacy_row( TaskPrivacyHarness::$work_entries, 'id', 4 ), 'Other work entry byte-identical after retirement.' );
	task_privacy_check( $bob_occurrence_before === task_privacy_row( TaskPrivacyHarness::$occurrences, 'id', 2 ), 'Other occurrence byte-identical after retirement.' );
	task_privacy_check( $bob_history_before === task_privacy_row( TaskPrivacyHarness::$history, 'id', 2 ), 'Other history row byte-identical after retirement.' );
	task_privacy_check( $bob_event_before === task_privacy_row( TaskPrivacyHarness::$board_events, 'id', 2 ), 'Other board event byte-identical after retirement.' );
	task_privacy_check( $bob_project_before === task_privacy_row( TaskPrivacyHarness::$project_assignments, 'id', 2 ), 'Other project assignment byte-identical after retirement.' );
	task_privacy_check( $bob_reference_before === task_privacy_row( TaskPrivacyHarness::$project_references, 'id', 2 ), 'Other project reference byte-identical after retirement.' );
	task_privacy_check( $bob_layout_before === task_privacy_row( TaskPrivacyHarness::$project_layouts, 'project_id', 11 ), 'Other project layout byte-identical after retirement.' );
	task_privacy_check( $bob_buffer_before === task_privacy_row( TaskPrivacyHarness::$change_buffers, 'id', 2 ), 'Other change buffer byte-identical after retirement.' );
	task_privacy_check( $bob_audit_before === task_privacy_row( TaskPrivacyHarness::$work_audit, 'id', 2 ), 'Other work audit row byte-identical after retirement.' );
	task_privacy_check( $bob_decision_before === task_privacy_row( TaskPrivacyHarness::$suggestion_decisions, 'id', 2 ), 'Other suggestion decision byte-identical after retirement.' );
	task_privacy_check( $bob_delegate_before === task_privacy_row( TaskPrivacyHarness::$inbox_delegates, 'id', 3 ), 'Unrelated delegation row byte-identical after retirement.' );
	task_privacy_check( $bob_share_before === task_privacy_row( TaskPrivacyHarness::$group_shares, 'id', 3 ) && $former_share_before === task_privacy_row( TaskPrivacyHarness::$group_shares, 'id', 4 ), 'Other and former-member shares byte-identical after retirement.' );
	task_privacy_check( $former_resolution_before === task_privacy_row( TaskPrivacyHarness::$resolutions, 'id', 2 ), 'Existing user 0 resolution byte-identical after the merge.' );

	// Running retirement again changes nothing, and user 0 is never a subject.
	$state_after_first = TaskPrivacyHarness::snapshot();
	$again             = ( new TaskPrivacyRepository() )->retire_batch( 7, 20 );
	task_privacy_check( 0 === $again['removed'] && 0 === $again['retained'] && true === $again['done'] && $state_after_first === TaskPrivacyHarness::snapshot(), 'Second retirement run changes nothing.' );
	$zero_subject = ( new TaskPrivacyRepository() )->retire_batch( 0, 20 );
	task_privacy_check( 0 === $zero_subject['removed'] && 0 === $zero_subject['retained'] && true === $zero_subject['done'] && $state_after_first === TaskPrivacyHarness::snapshot(), 'Retirement for user 0 changes nothing.' );
	$deleted_before_second_call = TaskPrivacyHarness::$deleted_tasks;
	$registrar->deleted_user( 7, null, new WP_User( 7, 'alice@example.test' ) );
	task_privacy_check( $deleted_before_second_call === TaskPrivacyHarness::$deleted_tasks && $state_after_first === TaskPrivacyHarness::snapshot(), 'Second deleted_user call deletes nothing more.' );

	// Small batches still terminate and reach the same end state.
	TaskPrivacyHarness::reset();
	$batch_done = false;
	for ( $i = 0; $i < 500; $i++ ) {
		$step = ( new TaskPrivacyRepository() )->retire_batch( 7, 2 );
		if ( $step['done'] ) {
			$batch_done = true;
			break;
		}
	}
	task_privacy_check( $batch_done, 'Retirement batch loop terminates at a small limit.' );
	task_privacy_check( 'Alice comment' === task_privacy_row( TaskPrivacyHarness::$comments, 'id', 1 )['comment_text'] && 0 === task_privacy_row( TaskPrivacyHarness::$comments, 'id', 1 )['user_id'] && null === task_privacy_row( TaskPrivacyHarness::$private_notes, 'task_id', 1 ) && null === task_privacy_row( TaskPrivacyHarness::$private_notes, 'task_id', 4 ), 'Small-batch retirement keeps comment text and removes private notes everywhere.' );
	task_privacy_check( 7 === task_privacy_row( TaskPrivacyHarness::$resolutions, 'id', 1 )['user_id'] && 0 === task_privacy_row( TaskPrivacyHarness::$work_entries, 'id', 5 )['user_id'], 'Small-batch retirement leaves colliding resolutions untouched and anonymises personal entries.' );

	// The SQL itself must be unguarded (personal tasks go through the
	// deletion path first), with only the collision exclusion remaining.
	TaskPrivacyHarness::reset();
	$GLOBALS['wpdb']->queries = array();
	( new TaskPrivacyRepository() )->retire_batch( 7, 20 );
	$find_sql = static function ( string $needle ): ?string {
		foreach ( $GLOBALS['wpdb']->queries as $query ) {
			if ( str_contains( $query, $needle ) ) {
				return $query;
			}
		}
		return null;
	};
	$comments_sql = $find_sql( 'UPDATE wp_pandat69_comments SET user_id = 0' );
	task_privacy_check( null !== $comments_sql && str_contains( $comments_sql, 'WHERE user_id = %d LIMIT' ) && ! str_contains( $comments_sql, 'NOT EXISTS' ), 'Comments update SQL has no personal-board guard.' );
	$buffers_sql = $find_sql( 'UPDATE wp_pandat69_task_change_buffers SET actor_id = 0' );
	task_privacy_check( null !== $buffers_sql && str_contains( $buffers_sql, 'WHERE actor_id = %d LIMIT' ) && ! str_contains( $buffers_sql, 'NOT EXISTS' ), 'Change-buffer update SQL has no personal-board guard.' );
	$resolutions_sql = $find_sql( 'UPDATE wp_pandat69_task_time_resolutions SET user_id = 0' );
	task_privacy_check( null !== $resolutions_sql && str_contains( $resolutions_sql, 'NOT EXISTS (SELECT 1 FROM wp_pandat69_task_time_resolutions z WHERE z.user_id = 0 AND z.occurrence_id = r.occurrence_id AND z.revision = r.revision)' ), 'Time-resolution update SQL contains the collision exclusion.' );
	task_privacy_check( null !== $resolutions_sql && ! str_contains( $resolutions_sql, 'pt.board_name' ), 'Time-resolution update SQL has no personal-board guard.' );
	$resolved_sql = $find_sql( 'UPDATE wp_pandat69_task_time_resolutions SET resolved_by = 0' );
	task_privacy_check( null !== $resolved_sql && str_contains( $resolved_sql, 'NOT EXISTS (SELECT 1 FROM wp_pandat69_task_time_resolutions z WHERE z.user_id = 0' ), 'Resolved-by update SQL contains the collision exclusion.' );
	$work_user_sql = $find_sql( 'UPDATE wp_pandat69_work_entries SET user_id = 0' );
	task_privacy_check( null !== $work_user_sql && str_contains( $work_user_sql, 'WHERE user_id = %d LIMIT' ) && ! str_contains( $work_user_sql, 'board_name_snapshot' ), 'Work-entry user update SQL has no allocation guard.' );
	$work_created_sql = $find_sql( 'UPDATE wp_pandat69_work_entries SET created_by = 0' );
	task_privacy_check( null !== $work_created_sql && str_contains( $work_created_sql, 'WHERE created_by = %d LIMIT' ) && ! str_contains( $work_created_sql, 'board_name_snapshot' ), 'Work-entry created-by update SQL has no allocation guard.' );
	$audit_sql = $find_sql( 'UPDATE wp_pandat69_work_audit_log SET actor_id = 0' );
	task_privacy_check( null !== $audit_sql && str_contains( $audit_sql, 'WHERE actor_id = %d LIMIT' ) && ! str_contains( $audit_sql, 'board_name_snapshot' ), 'Work-audit update SQL has no allocation guard.' );
	$merge_sql = $find_sql( 'DELETE FROM wp_pandat69_task_time_resolutions' );
	task_privacy_check( null === $merge_sql, 'No time-resolution merge-delete statement remains.' );
	$tasks_sql = $find_sql( 'UPDATE wp_pandat69_tasks SET creator_id = NULL' );
	task_privacy_check( null !== $tasks_sql && str_contains( $tasks_sql, 'WHERE creator_id = %d LIMIT' ) && ! str_contains( $tasks_sql, 'board_name <>' ), 'Task creator update SQL has no personal-board exclusion.' );
	$history_sql = $find_sql( 'UPDATE wp_pandat69_task_history SET user_id = 0' );
	task_privacy_check( null !== $history_sql && str_contains( $history_sql, 'WHERE user_id = %d LIMIT' ) && ! str_contains( $history_sql, 'NOT EXISTS' ), 'History update SQL has no personal-board guard.' );
	$notes_sql = $find_sql( 'DELETE FROM wp_pandat69_task_private_notes' );
	task_privacy_check( null !== $notes_sql && str_contains( $notes_sql, 'WHERE owner_user_id = %d LIMIT' ), 'Private-note delete SQL has no personal-board guard.' );
	$delegates_sql = $find_sql( 'DELETE FROM wp_pandat69_inbox_delegates' );
	task_privacy_check( null === $delegates_sql, 'Retirement batches no longer delete delegates (done first, separately).' );
	$GLOBALS['wpdb']->queries = array();
	( new TaskPrivacyRepository() )->delete_delegate_rows( 7, 20 );
	$delegates_sql = $find_sql( 'DELETE FROM wp_pandat69_inbox_delegates' );
	task_privacy_check( null !== $delegates_sql && str_contains( $delegates_sql, 'WHERE (owner_user_id = %d OR user_id = %d) LIMIT' ), 'Delegate delete SQL covers both directions.' );

	// Multisite: removal from one site while the account exists changes nothing.
	TaskPrivacyHarness::reset();
	$before_multisite = TaskPrivacyHarness::snapshot();
	$GLOBALS['task_privacy_existing_users'][7] = new WP_User( 7, 'alice@example.test' );
	$registrar->deleted_user( 7, null, new WP_User( 7, 'alice@example.test' ) );
	task_privacy_check( $before_multisite === TaskPrivacyHarness::snapshot() && null !== task_privacy_row( TaskPrivacyHarness::$private_notes, 'task_id', 1 ), 'Existing account (multisite site removal) returns early untouched.' );
	unset( $GLOBALS['task_privacy_existing_users'][7] );
	$registrar->deleted_user( 7, null, new WP_User( 7, 'alice@example.test' ) );
	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$private_notes, 'task_id', 1 ) && null === task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 4 ), 'Real deletion (no account) retires and deletes personal tasks after the multisite check.' );

	// Guard hit schedules exactly one continuation, which finishes without rescheduling.
	TaskPrivacyHarness::reset();
	[ $limited ] = personal_test_registrar( 1 );
	$limited->deleted_user( 7, null, new WP_User( 7, 'alice@example.test' ) );
	$guard_events = array_values( array_filter( $GLOBALS['task_privacy_scheduled'], static fn( array $event ): bool => 'pandatask_task_retirement_continue' === $event['hook'] && array( 7 ) === $event['args'] ) );
	task_privacy_check( 1 === count( $guard_events ), 'Batch guard hit schedules exactly one continuation.' );
	task_privacy_check( 0 === count( array_filter( $GLOBALS['task_privacy_signals'], static fn( array $signal ): bool => 'pandatask_task_privacy_cleanup_failed' === $signal[0] ) ), 'Batch guard hit alone emits no failure signal.' );
	$limited->retire_deleted_user_batch( 7 );
	task_privacy_check( 1 === count( $GLOBALS['task_privacy_scheduled'] ) && 0 === task_privacy_row( TaskPrivacyHarness::$comments, 'id', 121 )['user_id'], 'Continuation finishes the remaining batches without rescheduling.' );
	$limited->retire_deleted_user_batch( 7 );
	task_privacy_check( 1 === count( $GLOBALS['task_privacy_scheduled'] ), 'Repeat continuation after completion does not reschedule.' );

	// A throwing batch signals storage and schedules the same continuation.
	TaskPrivacyHarness::reset();
	$GLOBALS['wpdb']->throw_queries = true;
	$registrar->deleted_user( 7, null, new WP_User( 7, 'alice@example.test' ) );
	task_privacy_check( 1 === count( $GLOBALS['task_privacy_scheduled'] ) && 'pandatask_task_retirement_continue' === $GLOBALS['task_privacy_scheduled'][0]['hook'] && array( 7 ) === $GLOBALS['task_privacy_scheduled'][0]['args'], 'Throwing batch schedules exactly one continuation.' );
	task_privacy_check( 1 === count( array_filter( $GLOBALS['task_privacy_signals'], static fn( array $signal ): bool => 'pandatask_task_privacy_cleanup_failed' === $signal[0] && 'storage' === $signal[1][1] ) ), 'Throwing batch emits the storage failure signal.' );
	$GLOBALS['wpdb']->throw_queries = false;
	$registrar->retire_deleted_user_batch( 7 );
	task_privacy_check( 1 === count( $GLOBALS['task_privacy_scheduled'] ) && null === task_privacy_row( TaskPrivacyHarness::$private_notes, 'task_id', 1 ), 'Continuation after a storage failure finishes without rescheduling.' );

	// A failing tree is skipped for the rest of the run: delegates are
	// already gone, the rest of the board and retirement still run, the
	// failure is signalled once, and a fresh continuation retries it.
	TaskPrivacyHarness::reset();
	[ $fail_registrar, $fail_mutation ] = personal_test_registrar();
	$fail_mutation->fail_ids = array( 4 );
	$fail_registrar->deleted_user( 7, null, new WP_User( 7, 'alice@example.test' ) );
	task_privacy_check( null !== task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 4 ), 'Failing personal task stays for a later retry.' );
	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 6 ) && 'user_9' === task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 8 )['board_name'], 'Other trees still processed after one tree fails.' );
	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$inbox_delegates, 'id', 1 ) && null === task_privacy_row( TaskPrivacyHarness::$inbox_delegates, 'id', 2 ), 'Delegates deleted first even though a personal task failed.' );
	task_privacy_check( 0 === task_privacy_row( TaskPrivacyHarness::$comments, 'id', 1 )['user_id'], 'Retirement statements still run after a skipped tree.' );
	task_privacy_check( 1 === count( array_filter( $GLOBALS['task_privacy_signals'], static fn( array $signal ): bool => 'storage' === $signal[1][1] ) ), 'Skipped tree failure signalled once.' );
	task_privacy_check( 1 === count( $GLOBALS['task_privacy_scheduled'] ), 'Continuation scheduled to retry the skipped tree.' );
	$fail_mutation->fail_ids = array();
	[ $retry_registrar ] = personal_test_registrar();
	$retry_registrar->retire_deleted_user_batch( 7 );
	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 4 ), 'Continuation retries the skipped tree successfully.' );

	// Bounded attempts: three failing runs exhaust the tree, signal
	// incomplete once and stop scheduling.
	TaskPrivacyHarness::reset();
	$scheduled_total = 0;
	for ( $attempt_run = 0; $attempt_run < 3; $attempt_run++ ) {
		if ( $attempt_run > 0 ) {
			// Simulate cron consuming the scheduled continuation.
			$scheduled_total += count( $GLOBALS['task_privacy_scheduled'] );
			$GLOBALS['task_privacy_scheduled'] = array();
		}
		[ $attempt_registrar, $attempt_mutation ] = personal_test_registrar();
		$attempt_mutation->fail_ids                = array( 4 );
		if ( 0 === $attempt_run ) {
			$attempt_registrar->deleted_user( 7, null, new WP_User( 7, 'alice@example.test' ) );
		} else {
			$attempt_registrar->retire_deleted_user_batch( 7 );
		}
	}
	$scheduled_total += count( $GLOBALS['task_privacy_scheduled'] );
	task_privacy_check( null !== task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 4 ), 'Exhausted failing task remains after bounded attempts.' );
	task_privacy_check( 1 === count( array_filter( $GLOBALS['task_privacy_signals'], static fn( array $signal ): bool => 'incomplete' === $signal[1][1] ) ), 'Exhaustion signals incomplete exactly once.' );
	task_privacy_check( 2 === $scheduled_total, 'Exhaustion stops scheduling continuations.' );

	// A failed preservation capture must not delete the task (or its subtree root).
	TaskPrivacyHarness::reset();
	[ $preserve_registrar, , , $preserve_writer ] = personal_test_registrar();
	$preserve_writer->fail = true;
	$preserve_registrar->deleted_user( 7, null, new WP_User( 7, 'alice@example.test' ) );
	task_privacy_check( null !== task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 6 ) && null !== task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 4 ), 'Failed preservation capture leaves the task and its root undeleted.' );
	task_privacy_check( null !== task_privacy_row( TaskPrivacyHarness::$private_notes, 'task_id', 6 ), 'Unpreserved working note not deleted by the cascade.' );
	task_privacy_check( 0 === count( TaskPrivacyHarness::$preserved_notes ), 'Nothing preserved after the failed capture.' );
	$preserve_writer->fail = false;
	[ $preserve_retry ] = personal_test_registrar();
	$preserve_retry->retire_deleted_user_batch( 7 );
	task_privacy_check( null === task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 6 ) && 1 === count( TaskPrivacyHarness::$preserved_notes ), 'Retry preserves the note and then deletes the task.' );

	// A failing personal-board step signals storage, schedules one
	// continuation, and the continuation then deletes the personal tasks.
	TaskPrivacyHarness::reset();
	[ $fail_registrar, $fail_mutation ] = personal_test_registrar();
	$fail_mutation->fail_ids            = array( 4 );
	$fail_registrar->deleted_user( 7, null, new WP_User( 7, 'alice@example.test' ) );
	task_privacy_check( 1 === count( $GLOBALS['task_privacy_scheduled'] ) && 1 === count( array_filter( $GLOBALS['task_privacy_signals'], static fn( array $signal ): bool => 'pandatask_task_privacy_cleanup_failed' === $signal[0] && 'storage' === $signal[1][1] ) ), 'Failing personal-board step signals storage and schedules one continuation.' );
	[ $fail_retry ] = personal_test_registrar();
	$fail_retry->retire_deleted_user_batch( 7 );
	task_privacy_check( 1 === count( $GLOBALS['task_privacy_scheduled'] ) && null === task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 4 ) && null === task_privacy_row( TaskPrivacyHarness::$tasks, 'id', 6 ), 'Continuation after a personal-board failure deletes the personal tasks.' );

	echo 'task-privacy: ' . $GLOBALS['checks'] . " checks passed\n";
}
