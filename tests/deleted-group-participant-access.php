<?php
/**
 * A creator, assignee or supervisor keeps access to tasks on a deleted
 * group's board through the policy, protected attachments and SQL filters.
 *
 * Run with: php tests/deleted-group-participant-access.php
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

	$GLOBALS['dg_members'] = array();
	$GLOBALS['dg_groups']  = array(
		13 => (object) array( 'id' => 13, 'name' => 'Existing group' ),
		14 => (object) array( 'id' => 14, 'name' => 'Member group' ),
	);
	$GLOBALS['dg_users']   = array(
		7 => (object) array( 'ID' => 7, 'display_name' => 'Member Seven', 'user_email' => 'seven@example.test' ),
		8 => (object) array( 'ID' => 8, 'display_name' => 'Member Eight', 'user_email' => 'eight@example.test' ),
		9 => (object) array( 'ID' => 9, 'display_name' => 'Member Nine', 'user_email' => 'nine@example.test' ),
	);
	$GLOBALS['dg_caps']    = array( 1 => array( 'manage_options' => true ), 7 => array(), 8 => array(), 9 => array() );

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
	function get_userdata( $user_id ) { return $GLOBALS['dg_users'][ (int) $user_id ] ?? false; }
	function get_avatar_url( $user_id, $args = array() ) { unset( $args ); return 'https://example.test/avatar/' . (int) $user_id; }
	function cache_users( $user_ids ) { unset( $user_ids ); return true; }
	function user_can( $user_id, $capability ) { return ! empty( $GLOBALS['dg_caps'][ (int) $user_id ][ $capability ] ); }
	function current_user_can( $capability ) { return user_can( get_current_user_id(), $capability ); }
	function groups_is_user_member( $user_id, $group_id ) { return ! empty( $GLOBALS['dg_members'][ (int) $group_id ][ (int) $user_id ] ); }
	function groups_is_user_admin( $user_id, $group_id ) { unset( $user_id, $group_id ); return false; }
	function groups_is_user_mod( $user_id, $group_id ) { unset( $user_id, $group_id ); return false; }
	function groups_get_group( $group_id ) { return $GLOBALS['dg_groups'][ (int) $group_id ] ?? null; }
	function buddypress() { return (object) array( 'groups' => (object) array( 'table_name' => 'wp_bp_groups' ) ); }
	function get_transient( $key ) {
		if ( false !== strpos( (string) $key, 'pandat69_board_url_' ) ) {
			return 'https://example.test/board';
		}
		return $GLOBALS['dg_transients'][ $key ] ?? false;
	}
	function set_transient( $key, $value, $expiration = 0 ) { unset( $expiration ); $GLOBALS['dg_transients'][ $key ] = $value; return true; }
	function delete_transient( $key ) { unset( $GLOBALS['dg_transients'][ $key ] ); return true; }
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

	final class DG_SqliteWpdb {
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

	$wpdb = new DG_SqliteWpdb();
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
	$pdo->exec( "INSERT INTO wp_bp_groups (id, name) VALUES (13, 'Existing group'), (14, 'Member group')" );
	$GLOBALS['dg_members'][14][7] = true;

	$insert_task = $pdo->prepare( 'INSERT INTO wp_pandat69_tasks (id, board_name, name, creator_id, status, archived, deadline, inbox_state, created_at, attachment_type) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)' );
	$add_task = static function ( $id, $board, $name, $creator, $deadline = null ) use ( $insert_task ) {
		$insert_task->bindValue( 1, $id, SQLITE3_INTEGER );
		$insert_task->bindValue( 2, $board, SQLITE3_TEXT );
		$insert_task->bindValue( 3, $name, SQLITE3_TEXT );
		$insert_task->bindValue( 4, $creator, SQLITE3_INTEGER );
		$insert_task->bindValue( 5, 'pending', SQLITE3_TEXT );
		$insert_task->bindValue( 6, 0, SQLITE3_INTEGER );
		$insert_task->bindValue( 7, $deadline, null === $deadline ? SQLITE3_NULL : SQLITE3_TEXT );
		$insert_task->bindValue( 8, null, SQLITE3_NULL );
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

	$add_task( 1, 'group_12', 'A Deleted group task', 8, '2026-01-10' );
	$add_task( 2, 'group_13', 'B Existing group task', 8, '2026-01-10' );
	$add_task( 3, 'standard', 'C Standard task', 8, '2026-01-10' );
	$add_task( 4, 'user_7', 'D Personal task', 7, '2026-01-10' );
	$add_task( 5, 'group_12', 'E Other deleted task', 8 );
	$add_task( 6, 'group_14', 'F Existing member task', 8, '2026-01-10' );
	$add_task( 7, 'group_12', 'G Deleted supervised task', 8, '2026-01-10' );
	$add_task( 8, 'user_8', 'H Other personal task', 8 );
	$add_assignment( 1, 7, 'assignee' );
	$add_assignment( 2, 7, 'assignee' );
	$add_assignment( 3, 7, 'assignee' );
	$add_assignment( 4, 7, 'assignee' );
	$add_assignment( 5, 8, 'assignee' );
	$add_assignment( 6, 7, 'assignee' );
	$add_assignment( 7, 7, 'supervisor' );
	$add_assignment( 8, 8, 'assignee' );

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
	$add_occurrence( 10, 1, 'group_12', 8 );
	$add_occurrence( 11, 2, 'group_13', 8 );
	$add_occurrence( 12, 3, 'standard', 8 );
	$add_occurrence( 13, 4, 'user_7', 7 );
	$add_occurrence( 14, 6, 'group_14', 8 );
	$add_occurrence( 15, 7, 'group_12', 8 );

	require_once dirname( __DIR__ ) . '/vendor/autoload.php';

	use Pandatask\Application\Security\BoardAccessPolicy;
	use Pandatask\Application\Security\TaskAccessPolicy;
	use Pandatask\Infrastructure\Media\ProtectedAttachmentService;

	$failures = array();
	$assert = static function ( $condition, $message ) use ( &$failures ) {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};
	$status = static function ( $result ) {
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			return is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
		}
		return true === $result ? 200 : 0;
	};
	$ids = static function ( $rows ) {
		return array_values( array_map( static function ( $row ) { return (int) ( is_object( $row ) ? $row->id : $row ); }, (array) $rows ) );
	};
	$sorted_ids = static function ( $rows ) use ( $ids ) {
		$list = $ids( $rows );
		sort( $list );
		return $list;
	};

	// Policy: participant shortcuts survive deletion of the group, not leaving it.
	$task_record = static function ( $id, $board, $creator, $assigned, $supervisors = array() ) {
		return (object) array(
			'id'                   => (int) $id,
			'board_name'           => $board,
			'creator_id'           => (int) $creator,
			'assigned_user_ids'    => array_map( 'intval', (array) $assigned ),
			'supervisor_user_ids'  => array_map( 'intval', (array) $supervisors ),
			'inbox_state'          => null,
			'follow_up_of_task_id' => null,
			'status'               => 'pending',
		);
	};
	$reader = new class( array(
		41 => $task_record( 41, 'group_12', 7, array( 7 ), array( 7 ) ),
		42 => $task_record( 42, 'group_13', 7, array( 7 ), array( 7 ) ),
	) ) implements \Pandatask\Application\Task\TaskAuthorizationReader {
		private $tasks;
		public function __construct( array $tasks ) { $this->tasks = $tasks; }
		public function getTaskForAuthorization( $task_id ) { return $this->tasks[ (int) $task_id ] ?? null; }
	};
	$task_policy = new TaskAccessPolicy(
		$reader,
		new BoardAccessPolicy(),
		new class { public function canTriageInbox( $owner, $user ) { unset( $owner, $user ); return false; } }
	);
	$assert( true === $task_policy->canReadTask( 41, 7 ), 'A participant must read a task on a deleted group board.' );
	$assert( true === $task_policy->canUpdateTask( 41, 7 ), 'A participant must update a task on a deleted group board.' );
	$assert( true === $task_policy->canDeleteTask( 41, 7 ), 'A creator/supervisor participant must delete a task on a deleted group board.' );
	$assert( true === $task_policy->canManageTaskRoles( 41, 7 ), 'A creator/supervisor participant must manage roles on a deleted group board.' );
	$assert( 403 === $status( $task_policy->canReadTask( 41, 8 ) ), 'A non-participant must not read a deleted group board task.' );
	$assert( 403 === $status( $task_policy->canReadTask( 42, 7 ) ), 'A participant shortcut must still be refused while the group exists and the user is not a member.' );

	// Attachments follow the same participant shortcut for deleted groups.
	$attachment_task = $task_record( 41, 'group_12', 7, array( 7 ), array( 7 ) );
	$viewer_can_access = new ReflectionMethod( ProtectedAttachmentService::class, 'viewerCanAccess' );
	$viewer_can_access->setAccessible( true );
	$assert( true === $viewer_can_access->invoke( null, $attachment_task, 7 ), 'A participant must receive a signed protected-attachment URL for a deleted group board task.' );
	$assert( false === $viewer_can_access->invoke( null, $attachment_task, 8 ), 'A non-participant must not receive a signed protected-attachment URL for a deleted group board task.' );
	$existing_attachment_task = $task_record( 42, 'group_13', 7, array( 7 ), array( 7 ) );
	$assert( false === $viewer_can_access->invoke( null, $existing_attachment_task, 7 ), 'A non-member participant must still be refused an attachment URL while the group exists.' );

	// SQL filters: visible tasks, notes, across-board list and personal reports.
	$task_repository = new \Pandatask\Infrastructure\Persistence\TaskRepository();
	$visible = $task_repository->findVisibleForUser( 7, array( 'group_14', 'user_7', 'standard' ), '', 'name', 'ASC', '', null, null, true, '', false, 0, 0 );
	$assert( array( 1, 3, 4, 6, 7 ) === $ids( $visible ), 'Visible task SQL must keep participant tasks on deleted group boards; got ' . json_encode( $ids( $visible ) ) . '.' );
	$visible_assigned = $task_repository->findVisibleForUser( 7, array( 'group_14', 'user_7', 'standard' ), '', 'name', 'ASC', '', null, null, true, '', true, 0, 0 );
	$assert( array( 1, 3, 4, 6 ) === $ids( $visible_assigned ), 'assigned_to_me SQL must keep assignee tasks on deleted group boards; got ' . json_encode( $ids( $visible_assigned ) ) . '.' );

	$across = $task_repository->findForUserAcrossBoards( 7, '', 'name', 'ASC', '', 0, null, false, true, 0, 0, null, null, null, null, array( 'group_14', 'user_7', 'standard' ) );
	$assert( array( 1, 3, 4, 6, 7 ) === $ids( $across ), 'Across-board SQL must keep participant tasks on deleted group boards and drop existing non-member group tasks; got ' . json_encode( $ids( $across ) ) . '.' );

	$note_repository = new \Pandatask\Infrastructure\Persistence\NoteListRepository();
	$method = new ReflectionMethod( $note_repository, 'task_visible' );
	$method->setAccessible( true );
	$note_args = array();
	$note_predicate = $method->invokeArgs( $note_repository, array( 't', 7, array( 'group_14', 'user_7', 'standard' ), &$note_args ) );
	$note_sql = $wpdb->prepare( 'SELECT t.id FROM wp_pandat69_tasks t WHERE ' . $note_predicate . ' ORDER BY t.id ASC', ...$note_args );
	$note_rows = $wpdb->get_col( $note_sql );
	$assert( array( 1, 3, 4, 6, 7 ) === array_map( 'intval', $note_rows ), 'Note-list task SQL must keep participant tasks on deleted group boards; got ' . json_encode( $note_rows ) . '.' );

	$report_repository = new \Pandatask\Infrastructure\Persistence\ReportRepository();
	$report = $report_repository->findUserReportData( 7, '2026-01-01', '2026-01-31', array( 'group_14', 'user_7', 'standard' ) );
	$assert( array( 1, 3, 4, 6, 7 ) === $sorted_ids( $report['tasks_added'] ?? array() ), 'Personal report tasks added must keep participant tasks on deleted group boards; got ' . json_encode( $ids( $report['tasks_added'] ?? array() ) ) . '.' );
	$assert( array( 1, 3, 4, 6, 7 ) === $sorted_ids( $report['tasks_completed'] ?? array() ), 'Personal report completed occurrences must keep participant work on deleted group boards; got ' . json_encode( $ids( $report['tasks_completed'] ?? array() ) ) . '.' );
	$assert( array( 1, 3, 4, 6, 7 ) === $sorted_ids( $report['missed_deadlines'] ?? array() ), 'Personal report missed deadlines must keep participant tasks on deleted group boards; got ' . json_encode( $ids( $report['missed_deadlines'] ?? array() ) ) . '.' );

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "Deleted group participant access tests passed.\n";
}
