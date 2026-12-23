<?php
/**
 * Across-board "My tasks" group filtering happens in SQL before pagination,
 * readable groups come from BuddyPress membership rather than cached board
 * names, and the transient key includes the membership-set hash.
 *
 * Run with: php tests/my-tasks-pagination-scope.php
 */

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__ ) . '/' );
	}
	if ( ! defined( 'HOUR_IN_SECONDS' ) ) { define( 'HOUR_IN_SECONDS', 3600 ); }
	if ( ! defined( 'DAY_IN_SECONDS' ) ) { define( 'DAY_IN_SECONDS', 86400 ); }

	class WP_Error {
		public $code;
		public $message;
		public $data;
		public function __construct( $code = '', $message = '', $data = array() ) { $this->code = $code; $this->message = $message; $this->data = $data; }
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
		public function get_error_data() { return $this->data; }
	}

	$GLOBALS['mp_members']    = array( 7 => array( 13 => true ) );
	$GLOBALS['mp_groups']     = array( 12 => (object) array( 'id' => 12, 'name' => 'Old group' ), 13 => (object) array( 'id' => 13, 'name' => 'Shared group' ) );
	$GLOBALS['mp_users']      = array(
		7 => (object) array( 'ID' => 7, 'display_name' => 'Member Seven', 'user_email' => 'seven@example.test' ),
		8 => (object) array( 'ID' => 8, 'display_name' => 'Member Eight', 'user_email' => 'eight@example.test' ),
	);
	$GLOBALS['mp_caps']       = array( 7 => array(), 8 => array() );
	$GLOBALS['mp_transients'] = array();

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
	function get_userdata( $user_id ) { return $GLOBALS['mp_users'][ (int) $user_id ] ?? false; }
	function get_avatar_url( $user_id, $args = array() ) { unset( $args ); return 'https://example.test/avatar/' . (int) $user_id; }
	function cache_users( $user_ids ) { unset( $user_ids ); return true; }
	function user_can( $user_id, $capability ) { return ! empty( $GLOBALS['mp_caps'][ (int) $user_id ][ $capability ] ); }
	function current_user_can( $capability ) { return user_can( get_current_user_id(), $capability ); }
	function groups_is_user_member( $user_id, $group_id ) { return ! empty( $GLOBALS['mp_members'][ (int) $user_id ][ (int) $group_id ] ); }
	function groups_is_user_admin( $user_id, $group_id ) { unset( $user_id, $group_id ); return false; }
	function groups_is_user_mod( $user_id, $group_id ) { unset( $user_id, $group_id ); return false; }
	function groups_get_group( $group_id ) { return $GLOBALS['mp_groups'][ (int) $group_id ] ?? null; }
	function groups_get_groups( $args = array() ) {
		$user_id = (int) ( $args['user_id'] ?? 0 );
		$groups  = array();
		if ( $user_id <= 0 ) {
			foreach ( $GLOBALS['mp_groups'] as $group ) {
				$groups[] = $group;
			}
		} else {
			foreach ( array_keys( $GLOBALS['mp_groups'] ) as $group_id ) {
				if ( ! empty( $GLOBALS['mp_members'][ $user_id ][ (int) $group_id ] ) ) {
					$groups[] = $GLOBALS['mp_groups'][ (int) $group_id ];
				}
			}
		}
		return array( 'groups' => $groups, 'total' => count( $groups ) );
	}
	function buddypress() { return (object) array( 'groups' => (object) array( 'table_name' => 'wp_bp_groups' ) ); }
	function get_transient( $key ) {
		if ( false !== strpos( (string) $key, 'pandat69_board_url_' ) ) {
			return 'https://example.test/board';
		}
		return $GLOBALS['mp_transients'][ $key ] ?? false;
	}
	function set_transient( $key, $value, $expiration = 0 ) { unset( $expiration ); $GLOBALS['mp_transients'][ $key ] = $value; return true; }
	function delete_transient( $key ) { unset( $GLOBALS['mp_transients'][ $key ] ); return true; }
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

	final class MP_SqliteWpdb {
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
	}

	$wpdb = new MP_SqliteWpdb();
	$GLOBALS['wpdb'] = $wpdb;
	$pdo = $wpdb->db;
	$pdo->exec( 'CREATE TABLE wp_users (ID INTEGER PRIMARY KEY, display_name TEXT, user_email TEXT)' );
	$pdo->exec( 'CREATE TABLE wp_bp_groups (id INTEGER PRIMARY KEY, name TEXT)' );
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
	$pdo->exec( "INSERT INTO wp_users (ID, display_name, user_email) VALUES (7, 'Member Seven', 'seven@example.test'), (8, 'Member Eight', 'eight@example.test')" );
	$pdo->exec( "INSERT INTO wp_bp_groups (id, name) VALUES (12, 'Old group'), (13, 'Shared group')" );

	$insert_task = $pdo->prepare( 'INSERT INTO wp_pandat69_tasks (id, board_name, name, creator_id, status, archived, created_at, attachment_type) VALUES (?, ?, ?, ?, ?, ?, ?, ?)' );
	$add_task = static function ( $id, $board, $name, $creator ) use ( $insert_task ) {
		$insert_task->bindValue( 1, $id, SQLITE3_INTEGER );
		$insert_task->bindValue( 2, $board, SQLITE3_TEXT );
		$insert_task->bindValue( 3, $name, SQLITE3_TEXT );
		$insert_task->bindValue( 4, $creator, SQLITE3_INTEGER );
		$insert_task->bindValue( 5, 'pending', SQLITE3_TEXT );
		$insert_task->bindValue( 6, 0, SQLITE3_INTEGER );
		$insert_task->bindValue( 7, '2026-01-05 00:00:00', SQLITE3_TEXT );
		$insert_task->bindValue( 8, '', SQLITE3_TEXT );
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

	$add_task( 1, 'group_12', 'A old group', 8 );
	$add_task( 2, 'group_12', 'B old group', 8 );
	$add_task( 3, 'group_13', 'C shared group', 8 );
	$add_task( 4, 'user_7', 'D personal', 7 );
	$add_task( 5, 'standard', 'E standard', 8 );
	$add_task( 6, 'user_8', 'F personal other', 8 );
	$add_assignment( 1, 7 );
	$add_assignment( 2, 7 );
	$add_assignment( 3, 7 );
	$add_assignment( 4, 7 );
	$add_assignment( 5, 7 );
	$add_assignment( 6, 8 );

	require_once dirname( __DIR__ ) . '/vendor/autoload.php';

	use Pandatask\Application\Task\TaskService;

	$failures = array();
	$assert = static function ( $condition, $message ) use ( &$failures ) {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};
	$ids = static function ( $rows ) {
		return array_values( array_map( static function ( $row ) { return (int) ( is_object( $row ) ? $row->id : $row ); }, (array) $rows ) );
	};

	$board_service = new class {
		public $calls = 0;
		public function getAllBoardNames() {
			++$this->calls;
			// Deliberately stale/incomplete: no group_13 entry.
			return array(
				(object) array( 'id' => 'standard' ),
				(object) array( 'id' => 'user_99' ),
			);
		}
		public function getBoardDisplayName( $board_name ) { return 'Board ' . $board_name; }
	};
	$board_policy = new class {
		public function canReadBoard( $board_name, $user_id ) {
			$board_name = strtolower( (string) $board_name );
			if ( preg_match( '/^group_([0-9]+)$/', $board_name, $matches ) ) {
				return groups_is_user_member( (int) $user_id, (int) $matches[1] );
			}
			return in_array( $board_name, array( 'standard', 'user_7' ), true );
		}
		public function canManageBoard( $board_name, $user_id = null ) { unset( $board_name, $user_id ); return false; }
	};
	$task_policy = new class {
		public function canReadTask( $task_id, $user_id = null ) { unset( $task_id, $user_id ); return true; }
		public function canUpdateLoadedTask( $task, $user_id = null, $manage = null ) { unset( $task, $user_id, $manage ); return false; }
		public function canDeleteLoadedTask( $task, $user_id = null, $manage = null ) { unset( $task, $user_id, $manage ); return false; }
		public function canManageTaskRoles( $task_id, $user_id = null ) { unset( $task_id, $user_id ); return false; }
	};
	$status_service = new class {
		public function getStatuses( $board_name ) { unset( $board_name ); return array(); }
	};
	$service = new TaskService(
		new \Pandatask\Infrastructure\Persistence\TaskRepository(),
		$board_service,
		new class { public function getComments( $task_id, $task = null ) { unset( $task_id, $task ); return array(); } },
		new stdClass(),
		$board_policy,
		$task_policy,
		$status_service
	);

	// 1. Pagination applies the group filter in SQL before LIMIT/OFFSET.
	$page_one = $service->getTasksForUserAcrossBoards( 7, '', 'name', 'ASC', '', 0, null, false, true, 2, 0 );
	$assert( array( 3, 4 ) === $ids( $page_one ), 'First page of My tasks must skip unreadable group tasks before LIMIT; got ' . json_encode( $ids( $page_one ) ) . '.' );
	$page_two = $service->getTasksForUserAcrossBoards( 7, '', 'name', 'ASC', '', 0, null, false, true, 2, 2 );
	$assert( array( 5 ) === $ids( $page_two ), 'Second page of My tasks must continue after readable rows; got ' . json_encode( $ids( $page_two ) ) . '.' );
	$page_three = $service->getTasksForUserAcrossBoards( 7, '', 'name', 'ASC', '', 0, null, false, true, 2, 4 );
	$assert( array() === $ids( $page_three ), 'Third page of My tasks must be empty after filtering unreadable group tasks; got ' . json_encode( $ids( $page_three ) ) . '.' );

	// 2. Visible tasks derive readable group boards from membership even
	// when the cached board-name inventory is stale.
	$visible = $service->getVisibleTasksForUser( 7, '', 'name', 'ASC', '', 0, null, true, '', false, 0, 0 );
	$assert( array( 3, 4, 5 ) === $ids( $visible ), 'Visible tasks must use BuddyPress membership for group boards instead of cached board names; got ' . json_encode( $ids( $visible ) ) . '.' );

	// 3. A membership change without an explicit cache delete produces a new transient key.
	$GLOBALS['mp_transients'] = array();
	$GLOBALS['mp_members'][7][13] = true;
	$before = $service->getTasksForUserAcrossBoards( 7, '', 'name', 'ASC', '', 0, null, false, true, 0, 0 );
	$assert( array( 3, 4, 5 ) === $ids( $before ), 'Member My tasks should include the shared group task; got ' . json_encode( $ids( $before ) ) . '.' );
	$keys_before = array_values( array_filter( array_keys( $GLOBALS['mp_transients'] ), static function ( $key ) { return 0 === strpos( (string) $key, 'pandat69_user_tasks_' ); } ) );
	$assert( 1 === count( $keys_before ), 'The first member My tasks read must store one task transient; got ' . json_encode( $keys_before ) . '.' );
	unset( $GLOBALS['mp_members'][7][13] );
	$after = $service->getTasksForUserAcrossBoards( 7, '', 'name', 'ASC', '', 0, null, false, true, 0, 0 );
	$assert( array( 4, 5 ) === $ids( $after ), 'After losing group membership, My tasks must drop that group task; got ' . json_encode( $ids( $after ) ) . '.' );
	$keys_after = array_values( array_filter( array_keys( $GLOBALS['mp_transients'] ), static function ( $key ) { return 0 === strpos( (string) $key, 'pandat69_user_tasks_' ); } ) );
	$assert( 2 === count( $keys_after ), 'A membership-set change must produce a distinct My tasks transient key even without an explicit invalidation; got ' . json_encode( $keys_after ) . '.' );
	$assert( $keys_before !== $keys_after && count( array_diff( $keys_after, $keys_before ) ) >= 1, 'The membership-set hash must be part of the My tasks transient key.' );

	// 4. Completed inbox items stay findable across boards, while open inbox
	// items remain excluded from the ordinary actionable task list.
	$add_task( 7, 'user_7', 'G inbox completed', 7 );
	$add_task( 8, 'user_7', 'H inbox open', 7 );
	$pdo->exec( "UPDATE wp_pandat69_tasks SET status = 'done', inbox_state = 'untriaged' WHERE id = 7" );
	$pdo->exec( "UPDATE wp_pandat69_tasks SET status = 'pending', inbox_state = 'untriaged' WHERE id = 8" );
	$inbox_completed = $service->getTasksForUserAcrossBoards( 7, 'inbox', 'name', 'ASC', '', 0, null, false, true, 0, 0 );
	$assert( array( 7 ) === $ids( $inbox_completed ), 'Completed inbox items must remain in the across-board task list and open inbox items stay out; got ' . json_encode( $ids( $inbox_completed ) ) . '.' );
	$inbox_done_only = $service->getTasksForUserAcrossBoards( 7, 'inbox', 'name', 'ASC', 'done', 0, null, false, true, 0, 0 );
	$assert( array( 7 ) === $ids( $inbox_done_only ), 'The done filter must find a completed inbox item across boards; got ' . json_encode( $ids( $inbox_done_only ) ) . '.' );
	$inbox_open_only = $service->getTasksForUserAcrossBoards( 7, 'inbox', 'name', 'ASC', 'open', 0, null, false, true, 0, 0 );
	$assert( array() === $ids( $inbox_open_only ), 'The open filter must not surface open inbox items in the across-board task list; got ' . json_encode( $ids( $inbox_open_only ) ) . '.' );
	$inbox_all = $service->getTasksForUserAcrossBoards( 7, 'inbox', 'name', 'ASC', '', 0, null, false, true, 0, 0 );
	$assert( array( 7 ) === $ids( $inbox_all ) && ! in_array( 8, $ids( $inbox_all ), true ), 'An inbox item completed in the meantime is listed only after completion.' );

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "My tasks pagination and membership scope tests passed.\n";
}
