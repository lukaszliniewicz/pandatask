<?php
/**
 * Queries and read projections that must drop a former group member's
 * group-board tasks once they leave the group (D24, P04-05).
 *
 * Run with: php tests/removed-group-member-queries.php
 */

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__ ) . '/' );
	}
	if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
		define( 'HOUR_IN_SECONDS', 3600 );
	}
	if ( ! defined( 'DAY_IN_SECONDS' ) ) {
		define( 'DAY_IN_SECONDS', 86400 );
	}

	class WP_Error {
		public $code;
		public $message;
		public $data;

		public function __construct( $code = '', $message = '', $data = array() ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
		public function get_error_data() { return $this->data; }
	}

	class WP_REST_Response {
		private $data;
		private $status;

		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}

		public function get_data() { return $this->data; }
		public function get_status() { return $this->status; }
	}

	$GLOBALS['q27q_members']     = array();
	$GLOBALS['q27q_transients']  = array();
	$GLOBALS['q27q_users']       = array(
		7 => (object) array( 'ID' => 7, 'display_name' => 'Member Seven', 'user_email' => 'seven@example.test' ),
		8 => (object) array( 'ID' => 8, 'display_name' => 'Member Eight', 'user_email' => 'eight@example.test' ),
		9 => (object) array( 'ID' => 9, 'display_name' => 'Member Nine', 'user_email' => 'nine@example.test' ),
	);
	$GLOBALS['q27q_caps']        = array( 7 => array(), 8 => array(), 9 => array() );

	function __( $text, $domain = null ) { unset( $domain ); return $text; }
	function _n( $singular, $plural, $number, $domain = null ) { unset( $domain ); return 1 === (int) $number ? $singular : $plural; }
	function absint( $value ) { return abs( (int) $value ); }
	function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ) ); }
	function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
	function sanitize_textarea_field( $value ) { return trim( strip_tags( (string) $value ) ); }
	function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
	function wp_unslash( $value ) { return $value; }
	function wp_list_pluck( $list, $field ) {
		$values = array();
		foreach ( (array) $list as $item ) {
			$values[] = is_object( $item ) ? ( $item->{$field} ?? null ) : ( $item[ $field ] ?? null );
		}
		return $values;
	}
	function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
	function is_wp_error( $value ) { return $value instanceof WP_Error; }
	function get_current_user_id() { return 7; }
	function is_user_logged_in() { return true; }
	function get_userdata( $user_id ) { return $GLOBALS['q27q_users'][ (int) $user_id ] ?? false; }
	function get_avatar_url( $user_id, $args = array() ) { unset( $args ); return 'https://example.test/avatar/' . (int) $user_id; }
	function cache_users( $user_ids ) { unset( $user_ids ); return true; }
	function user_can( $user_id, $capability ) { return ! empty( $GLOBALS['q27q_caps'][ (int) $user_id ][ $capability ] ); }
	function current_user_can( $capability ) { return user_can( get_current_user_id(), $capability ); }
	function groups_is_user_member( $user_id, $group_id ) { return ! empty( $GLOBALS['q27q_members'][ (int) $group_id ][ (int) $user_id ] ); }
	function groups_get_groups( $args = array() ) {
		$user_id = (int) ( $args['user_id'] ?? 0 );
		$groups  = array();
		foreach ( array_keys( $GLOBALS['q27q_members'] ) as $group_id ) {
			if ( ! empty( $GLOBALS['q27q_members'][ (int) $group_id ][ $user_id ] ) ) {
				$groups[] = (object) array( 'id' => (int) $group_id, 'name' => 'Group ' . (int) $group_id );
			}
		}
		return array( 'groups' => $groups, 'total' => count( $groups ) );
	}
	function groups_is_user_admin( $user_id, $group_id ) { unset( $user_id, $group_id ); return false; }
	function groups_is_user_mod( $user_id, $group_id ) { unset( $user_id, $group_id ); return false; }
	function get_transient( $key ) {
		if ( false !== strpos( (string) $key, 'pandat69_board_url_' ) ) {
			return 'https://example.test/board';
		}
		return $GLOBALS['q27q_transients'][ $key ] ?? false;
	}
	function set_transient( $key, $value, $expiration = 0 ) { unset( $expiration ); $GLOBALS['q27q_transients'][ $key ] = $value; return true; }
	function delete_transient( $key ) { unset( $GLOBALS['q27q_transients'][ $key ] ); return true; }
	function get_option( $name, $default = false ) { unset( $name ); return $default; }
	function update_option( $name, $value, $autoload = null ) { unset( $name, $value, $autoload ); return true; }
	function delete_option( $name ) { unset( $name ); return true; }
	function add_query_arg( $args, $url = '' ) {
		if ( is_array( $args ) ) {
			return $url . ( false === strpos( (string) $url, '?' ) ? '?' : '&' ) . http_build_query( $args );
		}
		$key = func_get_arg( 0 );
		$value = func_get_arg( 1 );
		$url = func_num_args() > 2 ? func_get_arg( 2 ) : '';
		return $url . ( false === strpos( (string) $url, '?' ) ? '?' : '&' ) . rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
	}
	function trailingslashit( $value ) { return rtrim( (string) $value, '/' ) . '/'; }
	function apply_filters( $tag, $value ) { unset( $tag ); return $value; }
	function current_time( $type ) { unset( $type ); return '2026-01-25'; }
	function wp_timezone() { return new DateTimeZone( 'UTC' ); }
	function wp_date( $format ) { return gmdate( (string) $format ); }
	function is_wp_error_data( $value ) { return $value instanceof WP_Error; }

	final class Q27SqliteWpdb {
		public $prefix = 'wp_';
		public $users = 'wp_users';
		public $posts = 'wp_posts';
		public $db;

		public function __construct() {
			$this->db = new SQLite3( ':memory:' );
			$this->db->enableExceptions( true );
			$this->db->createFunction(
				'DATEDIFF',
				static function ( $a, $b ) {
					return (int) round( ( strtotime( (string) $a ) - strtotime( (string) $b ) ) / 86400 );
				},
				2
			);
			$this->db->createFunction(
				'REGEXP',
				static function ( $pattern, $value ) {
					return 1 === preg_match( '/' . str_replace( '/', '\\/', (string) $pattern ) . '/', (string) $value ) ? 1 : 0;
				},
				2
			);
		}

		public function prepare( $query, ...$args ) {
			$index = 0;
			$substituted = preg_replace_callback(
				'/%%|%[sd]/',
				static function ( $matches ) use ( $args, &$index ) {
					if ( '%%' === $matches[0] ) {
						return '%';
					}
					$value = $args[ $index++ ] ?? null;
					if ( '%d' === $matches[0] ) {
						return (string) (int) $value;
					}
					return "'" . str_replace( "'", "''", (string) $value ) . "'";
				},
				$query
			);
			return $substituted ?? $query;
		}

		public function esc_like( $value ) { return $value; }

		public function get_results( $query ) {
			$result = $this->db->query( $query );
			if ( false === $result ) {
				return array();
			}
			$rows = array();
			while ( $row = $result->fetchArray( SQLITE3_ASSOC ) ) {
				$rows[] = (object) $row;
			}
			return $rows;
		}

		public function get_row( $query ) {
			$result = $this->db->query( $query );
			if ( false === $result ) {
				return null;
			}
			$row = $result->fetchArray( SQLITE3_ASSOC );
			return $row ? (object) $row : null;
		}

		public function get_var( $query ) {
			$result = $this->db->query( $query );
			if ( false === $result ) {
				return null;
			}
			$row = $result->fetchArray( SQLITE3_NUM );
			return $row ? $row[0] : null;
		}

		public function get_col( $query ) {
			$result = $this->db->query( $query );
			if ( false === $result ) {
				return array();
			}
			$values = array();
			while ( $row = $result->fetchArray( SQLITE3_NUM ) ) {
				$values[] = $row[0];
			}
			return $values;
		}

		public function delete( $table, $where, $format = null ) {
			unset( $format );
			$clauses = array();
			foreach ( $where as $column => $value ) {
				$clauses[] = $column . ' = ' . ( is_numeric( $value ) ? (int) $value : "'" . str_replace( "'", "''", (string) $value ) . "'" );
			}
			$this->db->exec( 'DELETE FROM ' . $table . ' WHERE ' . implode( ' AND ', $clauses ) );
			return 1;
		}
	}

	$wpdb = new Q27SqliteWpdb();
	$GLOBALS['wpdb'] = $wpdb;
	$pdo = $wpdb->db;

	$pdo->exec( 'CREATE TABLE wp_users (ID INTEGER PRIMARY KEY, display_name TEXT, user_email TEXT)' );
	$pdo->exec( 'CREATE TABLE wp_pandat69_tasks (
		id INTEGER PRIMARY KEY,
		board_name TEXT NOT NULL,
		name TEXT NOT NULL,
		creator_id INTEGER NULL,
		description TEXT NULL,
		checklist_json TEXT NULL,
		checklist_version INTEGER DEFAULT 0,
		task_type TEXT DEFAULT "task",
		status TEXT DEFAULT "pending",
		priority INTEGER DEFAULT 5,
		start_date TEXT NULL,
		deadline TEXT NULL,
		deadline_days_after_start INTEGER NULL,
		archived INTEGER DEFAULT 0,
		parent_task_id INTEGER NULL,
		follow_up_of_task_id INTEGER NULL,
		inbox_state TEXT NULL,
		completed_at TEXT NULL,
		is_recurring INTEGER DEFAULT 0,
		recurrence_series_id INTEGER NULL,
		project_id INTEGER NULL,
		category_id INTEGER NULL,
		created_at TEXT NULL,
		updated_at TEXT NULL,
		attachment_type TEXT DEFAULT "",
		attachment_url TEXT NULL,
		attachment_post_id INTEGER NULL,
		attachment_filename TEXT NULL,
		missed_deadline_notified INTEGER DEFAULT 0,
		deadline_reminder_sent_for TEXT NULL
	)' );
	$pdo->exec( 'CREATE TABLE wp_pandat69_categories (id INTEGER PRIMARY KEY, board_name TEXT, name TEXT)' );
	$pdo->exec( 'CREATE TABLE wp_pandat69_projects (id INTEGER PRIMARY KEY, board_name TEXT, name TEXT)' );
	$pdo->exec( 'CREATE TABLE wp_pandat69_assignments (id INTEGER PRIMARY KEY AUTOINCREMENT, task_id INTEGER, user_id INTEGER, role TEXT)' );
	$pdo->exec( 'CREATE TABLE wp_pandat69_task_relationships (id INTEGER PRIMARY KEY AUTOINCREMENT, task_id INTEGER, predecessor_id INTEGER)' );
	$pdo->exec( 'CREATE TABLE wp_pandat69_task_work_occurrences (
		id INTEGER PRIMARY KEY,
		task_id INTEGER,
		board_name_snapshot TEXT,
		state TEXT,
		completed_at TEXT,
		task_name_snapshot TEXT,
		creator_id_snapshot INTEGER
	)' );
	$pdo->exec( 'CREATE TABLE wp_pandat69_task_time_resolutions (id INTEGER PRIMARY KEY AUTOINCREMENT, occurrence_id INTEGER, user_id INTEGER)' );
	$pdo->exec( 'CREATE TABLE wp_pandat69_inbox_delegates (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_user_id INTEGER, user_id INTEGER, role TEXT)' );

	$pdo->exec( "INSERT INTO wp_users (ID, display_name, user_email) VALUES (7, 'Member Seven', 'seven@example.test'), (8, 'Member Eight', 'eight@example.test'), (9, 'Member Nine', 'nine@example.test')" );

	$insert_task = $pdo->prepare( 'INSERT INTO wp_pandat69_tasks (id, board_name, name, creator_id, status, archived, deadline, inbox_state, created_at, attachment_type) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)' );
	$add_task = static function ( $id, $board, $name, $creator, $status = 'pending', $archived = 0, $deadline = null, $inbox = null ) use ( $insert_task ) {
		$insert_task->bindValue( 1, $id, SQLITE3_INTEGER );
		$insert_task->bindValue( 2, $board, SQLITE3_TEXT );
		$insert_task->bindValue( 3, $name, SQLITE3_TEXT );
		$insert_task->bindValue( 4, $creator, SQLITE3_INTEGER );
		$insert_task->bindValue( 5, $status, SQLITE3_TEXT );
		$insert_task->bindValue( 6, $archived, SQLITE3_INTEGER );
		$insert_task->bindValue( 7, $deadline, null === $deadline ? SQLITE3_NULL : SQLITE3_TEXT );
		$insert_task->bindValue( 8, $inbox, null === $inbox ? SQLITE3_NULL : SQLITE3_TEXT );
		$insert_task->bindValue( 9, '2026-01-05 00:00:00', SQLITE3_TEXT );
		$insert_task->bindValue( 10, '', SQLITE3_TEXT );
		$insert_task->execute();
		$insert_task->reset();
	};
	$add_assignment = static function ( $task_id, $user_id, $role = 'assignee' ) use ( $pdo ) {
		$statement = $pdo->prepare( 'INSERT INTO wp_pandat69_assignments (task_id, user_id, role) VALUES (?, ?, ?)' );
		$statement->bindValue( 1, $task_id, SQLITE3_INTEGER );
		$statement->bindValue( 2, $user_id, SQLITE3_INTEGER );
		$statement->bindValue( 3, $role, SQLITE3_TEXT );
		$statement->execute();
		$statement->reset();
	};

	// Group 12 is the group the member left; group 13 is a group they still belong to.
	$GLOBALS['q27q_members'][13][7] = true;
	$add_task( 1, 'group_12', 'A Left group task', 7 );
	$add_task( 2, 'user_9', 'B Personal direct task', 8 );
	$add_task( 3, 'standard', 'C Standard direct task', 8 );
	$add_task( 4, 'group_13', 'D Member group task', 7 );
	$add_task( 5, 'user_7', 'E Own board task', 7 );
	$add_assignment( 1, 7 );
	$add_assignment( 2, 7 );
	$add_assignment( 3, 7 );
	$add_assignment( 4, 8 );
	$add_assignment( 5, 7 );

	require_once dirname( __DIR__ ) . '/vendor/autoload.php';

	$failures = array();
	$assert = static function ( $condition, $message ) use ( &$failures ) {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};
	$ids = static function ( $rows ) {
		return array_values( array_map( static function ( $row ) { return (int) ( is_object( $row ) ? $row->id : $row ); }, (array) $rows ) );
	};

	// ---------------------------------------------------------------------
	// Cross-board visible-task query: direct participation counts on group
	// boards only through the board policy's readable board list.
	// ---------------------------------------------------------------------
	$task_repository = new \Pandatask\Infrastructure\Persistence\TaskRepository();
	$visible = $task_repository->findVisibleForUser( 7, array( 'group_13', 'user_7', 'standard' ), '', 'name', 'ASC', '', null, null, true, '', false, 0, 0 );
	$assert(
		array( 2, 3, 4, 5 ) === $ids( $visible ),
		'Visible task query must exclude direct participation on group_12 when it is not readable; got ' . json_encode( $ids( $visible ) ) . '.'
	);
	$visible_assigned = $task_repository->findVisibleForUser( 7, array( 'group_13', 'user_7', 'standard' ), '', 'name', 'ASC', '', null, null, true, '', true, 0, 0 );
	$assert(
		array( 2, 3, 5 ) === $ids( $visible_assigned ),
		'assigned_to_me across boards must exclude group_12 tasks after leaving; got ' . json_encode( $ids( $visible_assigned ) ) . '.'
	);

	// ---------------------------------------------------------------------
	// Personal board / profile across-board list filters group tasks at read
	// time, so a cached collection cannot restore access after leaving and a
	// rejoin restores the tasks without another write.
	// ---------------------------------------------------------------------
	$board_service = new class {
		public function getBoardDisplayName( $board_name ) { return 'Board ' . $board_name; }
	};
	$status_service = new class {
		public function getStatuses( $board_name ) { unset( $board_name ); return array(); }
	};
	$task_service = new \Pandatask\Application\Task\TaskService(
		$task_repository,
		$board_service,
		new class { public function getComments( $task_id, $task = null ) { unset( $task_id, $task ); return array(); } },
		new stdClass(),
		new \Pandatask\Application\Security\BoardAccessPolicy(),
		null,
		$status_service
	);
	$GLOBALS['q27q_members'][12][7] = true;
	$as_member = $ids( $task_service->getTasksForUserAcrossBoards( 7, '', 'name', 'ASC', '', 0, null, false, true, 0, 0 ) );
	$assert( array( 1, 2, 3, 4, 5 ) === $as_member, 'Across-board list for a member must include their group_12 task; got ' . json_encode( $as_member ) . '.' );
	unset( $GLOBALS['q27q_members'][12][7] );
	$after_leave = $ids( $task_service->getTasksForUserAcrossBoards( 7, '', 'name', 'ASC', '', 0, null, false, true, 0, 0 ) );
	$assert( array( 2, 3, 4, 5 ) === $after_leave, 'Across-board list after leaving must drop the group_12 task even from the cached collection; got ' . json_encode( $after_leave ) . '.' );
	$GLOBALS['q27q_members'][12][7] = true;
	$after_rejoin = $ids( $task_service->getTasksForUserAcrossBoards( 7, '', 'name', 'ASC', '', 0, null, false, true, 0, 0 ) );
	$assert( array( 1, 2, 3, 4, 5 ) === $after_rejoin, 'Across-board list after rejoining must restore the group_12 task; got ' . json_encode( $after_rejoin ) . '.' );
	unset( $GLOBALS['q27q_members'][12][7] );

	// ---------------------------------------------------------------------
	// Note list task-visibility SQL mirrors the task policy.
	// ---------------------------------------------------------------------
	$note_repository = new \Pandatask\Infrastructure\Persistence\NoteListRepository();
	$method = new ReflectionMethod( $note_repository, 'task_visible' );
	$method->setAccessible( true );
	$note_args = array();
	$invoke = array( 't', 7, array( 'group_13', 'user_9', 'standard', 'user_7' ), &$note_args );
	$note_predicate = $method->invokeArgs( $note_repository, $invoke );
	$note_sql = $wpdb->prepare( 'SELECT t.id FROM wp_pandat69_tasks t WHERE ' . $note_predicate . ' ORDER BY t.id ASC', ...$note_args );
	$note_rows = $wpdb->get_col( $note_sql );
	$assert(
		array( 2, 3, 4, 5 ) === array_map( 'intval', $note_rows ),
		'Note-list task SQL must exclude group_12 direct participation while keeping readable group_13; got ' . json_encode( $note_rows ) . '.'
	);

	// ---------------------------------------------------------------------
	// Personal task report (user_<id> board report) excludes group-board
	// tasks and occurrences after leaving.
	// ---------------------------------------------------------------------
	$insert_occurrence = $pdo->prepare( 'INSERT INTO wp_pandat69_task_work_occurrences (id, task_id, board_name_snapshot, state, completed_at, task_name_snapshot, creator_id_snapshot) VALUES (?, ?, ?, ?, ?, ?, ?)' );
	$add_occurrence = static function ( $id, $task_id, $board, $creator ) use ( $insert_occurrence ) {
		$insert_occurrence->bindValue( 1, $id, SQLITE3_INTEGER );
		$insert_occurrence->bindValue( 2, $task_id, SQLITE3_INTEGER );
		$insert_occurrence->bindValue( 3, $board, SQLITE3_TEXT );
		$insert_occurrence->bindValue( 4, 'completed', SQLITE3_TEXT );
		$insert_occurrence->bindValue( 5, '2026-01-05 12:00:00', SQLITE3_TEXT );
		$insert_occurrence->bindValue( 6, 'Occurrence ' . $id, SQLITE3_TEXT );
		$insert_occurrence->bindValue( 7, $creator, SQLITE3_INTEGER );
		$insert_occurrence->execute();
		$insert_occurrence->reset();
	};
	$add_occurrence( 10, 1, 'group_12', 7 );
	$add_occurrence( 11, 4, 'group_13', 8 );
	$add_occurrence( 12, 2, 'user_9', 8 );
	$add_occurrence( 13, 1, 'group_12', 8 );
	$pdo->exec( 'INSERT INTO wp_pandat69_task_time_resolutions (occurrence_id, user_id) VALUES (10, 7), (11, 7), (12, 7), (13, 7)' );
	$pdo->exec( "UPDATE wp_pandat69_tasks SET deadline = '2026-01-10' WHERE id IN (1, 4, 2)" );

	$report_repository = new \Pandatask\Infrastructure\Persistence\ReportRepository();
	$report = $report_repository->findUserReportData( 7, '2026-01-01', '2026-01-31', array( 'group_13', 'user_9', 'user_7' ) );
	$sorted_ids = static function ( $rows ) use ( $ids ) {
		$list = $ids( $rows );
		sort( $list );
		return $list;
	};
	$assert(
		array( 2, 3, 4, 5 ) === $sorted_ids( $report['tasks_added'] ?? array() ),
		'Personal report tasks added must exclude group_12 tasks after leaving; got ' . json_encode( $ids( $report['tasks_added'] ?? array() ) ) . '.'
	);
	$assert(
		array( 2, 4 ) === $sorted_ids( $report['tasks_completed'] ?? array() ),
		'Personal report completed occurrences must exclude group_12 after leaving; got ' . json_encode( $ids( $report['tasks_completed'] ?? array() ) ) . '.'
	);
	$assert(
		array( 2, 4 ) === $sorted_ids( $report['missed_deadlines'] ?? array() ),
		'Personal report missed deadlines must exclude group_12 after leaving; got ' . json_encode( $ids( $report['missed_deadlines'] ?? array() ) ) . '.'
	);

	// ---------------------------------------------------------------------
	// Open assigned-task queries for the admin notice: open, active,
	// assignee role only, capped at 20 with a full count.
	// ---------------------------------------------------------------------
	$notice_tasks = array();
	for ( $i = 1; $i <= 25; $i++ ) {
		$id = 99 + $i;
		$add_task( $id, 'group_12', 'Assigned task ' . $i, 8 );
		$add_assignment( $id, 7, 'assignee' );
		$notice_tasks[] = $id;
	}
	$add_task( 60, 'group_12', 'Done task', 8, 'done' );
	$add_assignment( 60, 7, 'assignee' );
	$add_task( 61, 'group_12', 'Archived task', 8, 'pending', 1 );
	$add_assignment( 61, 7, 'assignee' );
	$add_task( 62, 'group_12', 'Supervised task', 8 );
	$add_assignment( 62, 7, 'supervisor' );
	$add_task( 63, 'group_12', 'Other board task', 8 );
	$add_assignment( 63, 7, 'assignee' );
	$pdo->exec( "UPDATE wp_pandat69_tasks SET board_name = 'group_13' WHERE id = 63" );

	if ( ! method_exists( $task_repository, 'findOpenAssignedTasksOnBoard' ) || ! method_exists( $task_repository, 'countOpenAssignedTasksOnBoard' ) ) {
		$failures[] = 'TaskRepository must provide open assigned-task queries for the group admin notice.';
	} else {
		$open_rows = $task_repository->findOpenAssignedTasksOnBoard( 'group_12', 7, 20 );
		$open_ids  = $ids( $open_rows );
		$assert( 20 === count( $open_ids ), 'Open assigned-task list must be capped at 20; got ' . count( $open_ids ) . '.' );
		$assert(
			! in_array( 60, $open_ids, true ) && ! in_array( 61, $open_ids, true ) && ! in_array( 62, $open_ids, true ) && ! in_array( 63, $open_ids, true ),
			'Open assigned-task list must omit done, archived, supervised and other-board tasks; got ' . json_encode( $open_ids ) . '.'
		);
		$assert(
			26 === (int) $task_repository->countOpenAssignedTasksOnBoard( 'group_12', 7 ),
			'Open assigned-task count must count every matching open active assignee task; got ' . var_export( $task_repository->countOpenAssignedTasksOnBoard( 'group_12', 7 ), true ) . '.'
		);
	}

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "Removed group member query tests passed.\n";
}
