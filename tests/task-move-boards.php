<?php
/**
 * I-10 server-half checks: move-plan member messages and refusal reasons,
 * writable-board destinations (display name, kind, order, search, limit and
 * administrator scope), and the BuddyPress cache invalidation hooks.
 *
 * Run with: php tests/task-move-boards.php
 */

namespace Pandatask\Infrastructure\Persistence {
	final class DatabaseContext {
		public static $invalidated_users = array();

		public static function invalidateUserCache( $user_id ) {
			self::$invalidated_users[] = (int) $user_id;
			return true;
		}
	}

	final class WorkLogShareRepository {
		public static $deleted_for_user_group = array();

		public static function deleteForUserGroup( $user_id, $group_id ) {
			self::$deleted_for_user_group[] = array( (int) $user_id, (int) $group_id );
			return true;
		}

		public static function deleteForGroup( $group_id ) {
			unset( $group_id );
			return true;
		}
	}
}

namespace {
	if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
		define( 'HOUR_IN_SECONDS', 3600 );
	}
	if ( ! defined( 'DAY_IN_SECONDS' ) ) {
		define( 'DAY_IN_SECONDS', 86400 );
	}

	$GLOBALS['mb_transients'] = array();
	$GLOBALS['mb_actions']    = array();
	$GLOBALS['mb_user']       = 7;
	$GLOBALS['mb_caps']       = array( 7 => array() );

	class WP_Error {
		private $code;
		private $message;
		private $data;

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

	function is_wp_error( $value ) { return $value instanceof WP_Error; }
	function __( $text, $domain = null ) { unset( $domain ); return $text; }
	function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
	function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/', '', (string) $value ) ); }
	function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
	function sanitize_textarea_field( $value ) { return trim( strip_tags( (string) $value ) ); }
	function absint( $value ) { return abs( (int) $value ); }
	function wp_list_pluck( $items, $field ) {
		$values = array();
		foreach ( (array) $items as $item ) {
			$values[] = is_object( $item ) ? ( $item->{$field} ?? null ) : ( $item[ $field ] ?? null );
		}
		return $values;
	}
	function get_transient( $key ) { return $GLOBALS['mb_transients'][ $key ] ?? false; }
	function set_transient( $key, $value, $expiration = 0 ) {
		unset( $expiration );
		$GLOBALS['mb_transients'][ $key ] = $value;
		return true;
	}
	function delete_transient( $key ) {
		unset( $GLOBALS['mb_transients'][ $key ] );
		return true;
	}
	function get_current_user_id() { return (int) $GLOBALS['mb_user']; }
	function is_user_logged_in() { return $GLOBALS['mb_user'] > 0; }
	function user_can( $user_id, $capability ) {
		return ! empty( $GLOBALS['mb_caps'][(int) $user_id][ $capability ] );
	}
	function current_user_can( $capability ) { return user_can( $GLOBALS['mb_user'], $capability ); }
	function buddypress() { return (object) array(); }
	function bp_is_active( $component ) { return 'groups' === $component; }
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['mb_actions'][] = array(
			'hook'     => $hook,
			'callback' => $callback,
			'priority' => $priority,
			'args'     => $accepted_args,
		);
		return true;
	}

	final class MoveBoardsFakeRepository {
		public $writable;
		public $all;
		public $group_names = array();
		public $user_names  = array();

		public function __construct() {
			$this->writable = array(
				(object) array( 'id' => 'group_2', 'name' => 'Beta Group' ),
				(object) array( 'id' => 'user_7', 'name' => 'My tasks' ),
				(object) array( 'id' => 'group_1', 'name' => 'Alpha Group' ),
			);
			$this->all = array(
				(object) array( 'id' => 'group_3', 'name' => 'Gamma Group' ),
				(object) array( 'id' => 'user_8', 'name' => "Eight User's tasks" ),
				(object) array( 'id' => 'project_x', 'name' => 'Project X' ),
				(object) array( 'id' => 'group_1', 'name' => 'Alpha Group' ),
			);
			$this->group_names = array(
				1 => 'Alpha Group',
				2 => 'Beta Group',
				3 => 'Gamma Group',
			);
			$this->user_names = array(
				7 => 'Seven User',
				8 => 'Eight User',
			);
		}

		public function findWritableBoardsForUser( $user_id ) {
			unset( $user_id );
			return array_map( static function ( $board ) { return clone $board; }, $this->writable );
		}

		public function findAllBoardNames() {
			return array_map( static function ( $board ) { return clone $board; }, $this->all );
		}

		public function findGroupName( $group_id ) {
			return $this->group_names[(int) $group_id] ?? '';
		}

		public function findUserDisplayName( $user_id ) {
			return $this->user_names[(int) $user_id] ?? '';
		}
	}

	final class MoveBoardsRequest implements ArrayAccess {
		private $params;

		public function __construct( array $params = array() ) {
			$this->params = $params;
		}

		public function get_param( $key ) { return $this->params[ $key ] ?? null; }
		public function get_json_params() { return array(); }

		public function offsetExists( $offset ) { return isset( $this->params[ $offset ] ); }
		public function offsetGet( $offset ) { return $this->params[ $offset ] ?? null; }
		public function offsetSet( $offset, $value ) { $this->params[ $offset ] = $value; }
		public function offsetUnset( $offset ) { unset( $this->params[ $offset ] ); }
	}

	final class MoveBoardsTaskService {
		public $task;

		public function getTaskForAuthorization( $task_id ) {
			return $this->task && (int) $task_id === (int) $this->task->id ? $this->task : null;
		}

		public function getTask( $task_id ) { return $this->getTaskForAuthorization( $task_id ); }
	}

	final class MoveBoardsTaskRepository {
		public $descendants = array();
		public $existing    = array();
		public $full_task;

		public function findById( $task_id ) {
			return $this->full_task && (int) $task_id === (int) $this->full_task->id ? $this->full_task : null;
		}

		public function findDescendantProjectRecords( $task_id, $board_name ) {
			unset( $task_id, $board_name );
			return $this->descendants;
		}

		public function existsOnBoard( $task_id, $board_name ) {
			unset( $board_name );
			return in_array( (int) $task_id, $this->existing, true );
		}
	}

	final class MoveBoardsExistenceRepository {
		public $existing = array();

		public function existsOnBoard( $id, $board_name ) {
			unset( $board_name );
			return in_array( (int) $id, $this->existing, true );
		}
	}

	final class MoveBoardsTaskAccessPolicy {
		public function canMoveTask( $task_id, $actor_id ) {
			unset( $task_id, $actor_id );
			return true;
		}
	}

	final class MoveBoardsBoardAccessPolicy {
		public $writable_boards = array();
		public $allowed_users   = array();

		public function canWriteBoard( $board_name, $user_id = null ) {
			unset( $user_id );
			if ( in_array( $board_name, $this->writable_boards, true ) ) {
				return true;
			}
			if ( preg_match( '/^group_\d+$/', (string) $board_name ) ) {
				$message = 'Not a group member.';
			} elseif ( preg_match( '/^user_\d+$/', (string) $board_name ) ) {
				$message = 'Private board.';
			} else {
				$message = 'Access denied.';
			}
			return new WP_Error( 'rest_forbidden', $message, array( 'status' => 403 ) );
		}

		public function isUserAllowedOnBoard( $board_name, $candidate_user_id ) {
			unset( $board_name );
			return in_array( (int) $candidate_user_id, $this->allowed_users, true );
		}
	}

	final class MoveBoardsMutationService {
		public $last_update;
		public $last_actor;

		public function updateTask( $task_id, $data, $reason, $actor_id ) {
			unset( $task_id, $reason );
			$this->last_update = $data;
			$this->last_actor  = $actor_id;
			return true;
		}
	}

	final class MoveBoardsRecurrenceRepository {
		public $series;

		public function findById( $series_id ) {
			return $this->series && (int) $series_id === (int) $this->series->id ? $this->series : null;
		}
	}

	final class MoveBoardsStatusService {
		public $definitions = array();

		public function getDefinition( $board_name, $status ) {
			return $this->definitions[ $board_name . '|' . $status ] ?? null;
		}
	}

	final class MoveBoardsProjector {
		public function register() {}

		public function scrub_departed_member_activity( $group_id, $user_id ) { unset( $group_id, $user_id ); }
	}

	$root = dirname( __DIR__ );
	require_once $root . '/src/Application/Board/BoardService.php';
	require_once $root . '/src/Application/Task/TaskMoveService.php';
	require_once $root . '/src/Http/Rest/V1/DirectoryRouteHandler.php';
	require_once $root . '/src/Integration/BuddyPress/BuddyPressSupport.php';
	require_once $root . '/src/Integration/BuddyPress/BuddyPressRegistrar.php';

	$failures = array();
	$assert   = static function ( $condition, $message ) use ( &$failures ) {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};
	$assert_same = static function ( $expected, $actual, $message ) use ( &$failures ) {
		if ( $expected !== $actual ) {
			$failures[] = $message . ' Expected ' . var_export( $expected, true ) . ', received ' . var_export( $actual, true ) . '.';
		}
	};
	$error_status = static function ( $value ) {
		return is_wp_error( $value ) ? (int) ( $value->get_error_data()['status'] ?? 0 ) : 0;
	};
	$board_ids = static function ( $boards ) {
		return array_values( array_map( static function ( $board ) { return $board->id ?? null; }, (array) $boards ) );
	};
	$board_field = static function ( $boards, $field ) {
		return array_values( array_map( static function ( $board ) use ( $field ) { return $board->{$field} ?? null; }, (array) $boards ) );
	};

	// ---------------------------------------------------------------------
	// Move plan messages: every incompatibility carries a code, a plain
	// member message and a severity.
	// ---------------------------------------------------------------------
	$task = (object) array(
		'id'                  => 41,
		'board_name'          => 'group_12',
		'status'              => 'in-progress',
		'project_id'          => 3,
		'category_id'         => 4,
		'parent_task_id'      => 5,
		'assigned_user_ids'   => array( 7, 8 ),
		'supervisor_user_ids' => array( 9 ),
		'inbox_state'         => null,
	);
	$move_task_service   = new MoveBoardsTaskService();
	$move_task_service->task = $task;
	$move_task_repo      = new MoveBoardsTaskRepository();
	$move_task_repo->descendants = array( (object) array( 'id' => 101 ) );
	$move_board_policy   = new MoveBoardsBoardAccessPolicy();
	$move_board_policy->writable_boards = array( 'group_99', 'user_7' );
	$move_board_policy->allowed_users   = array( 7 );
	$move_project_repo   = new MoveBoardsExistenceRepository();
	$move_category_repo  = new MoveBoardsExistenceRepository();
	$move_status_service = new MoveBoardsStatusService();
	$move_service        = new \Pandatask\Application\Task\TaskMoveService(
		$move_task_service,
		$move_task_repo,
		new MoveBoardsMutationService(),
		new MoveBoardsTaskAccessPolicy(),
		$move_board_policy,
		$move_project_repo,
		$move_category_repo,
		$move_status_service
	);

	$strict = $move_service->preview( 41, 'group_99', array( 'mode' => 'strict' ), 7 );
	$assert( is_array( $strict ), 'Strict preview must return a plan array.' );
	$assert_same( false, $strict['can_move'] ?? null, 'Strict preview with incompatibilities must not be movable.' );
	$expected_codes = array(
		'subtasks'          => 'has_descendants',
		'status'            => 'not_on_destination',
		'project_id'        => 'not_on_destination',
		'category_id'       => 'not_on_destination',
		'parent_task_id'    => 'not_on_destination',
		'assigned_persons'  => 'user_not_allowed_on_destination',
		'supervisor_persons' => 'user_not_allowed_on_destination',
	);
	foreach ( $expected_codes as $field => $code ) {
		$detail = $strict['incompatibilities'][ $field ] ?? array();
		$assert_same( $code, $detail['reason'] ?? null, "Strict {$field} must keep its existing reason code." );
		$assert_same( $code, $detail['code'] ?? null, "Strict {$field} must carry its code." );
		$assert_same( 'blocker', $detail['severity'] ?? null, "Strict {$field} must be a blocker." );
		$message = $detail['message'] ?? '';
		$assert( is_string( $message ) && '' !== $message, "Strict {$field} must carry a member message." );
		$assert( false === strpos( (string) $message, '_' ), "Strict {$field} message must not contain a code or slug." );
		$assert( false === strpos( (string) $message, $code ), "Strict {$field} message must not repeat its code." );
	}
	$assert_same( array( 101 ), $strict['incompatibilities']['subtasks']['task_ids'] ?? null, 'Subtask incompatibility must keep its task ids.' );
	$assert_same( 'move_or_detach_subtasks_first', $strict['incompatibilities']['subtasks']['action'] ?? null, 'Subtask incompatibility must keep its action.' );
	$assert_same( array( 8 ), $strict['incompatibilities']['assigned_persons']['values'] ?? null, 'Assigned incompatibility must list only the people who cannot move.' );

	$reset = $move_service->preview( 41, 'group_99', array( 'mode' => 'reset_incompatible' ), 7 );
	$assert( is_array( $reset ), 'Reset preview must return a plan array.' );
	$assert_same( false, $reset['can_move'] ?? null, 'Reset preview must still be blocked by subtasks.' );
	$assert_same( 'blocker', $reset['incompatibilities']['subtasks']['severity'] ?? null, 'Subtasks must stay a blocker when values are reset.' );
	foreach ( array( 'status', 'project_id', 'category_id', 'parent_task_id', 'assigned_persons', 'supervisor_persons' ) as $field ) {
		$assert_same( 'note', $reset['incompatibilities'][ $field ]['severity'] ?? null, "Reset {$field} must be a note, not a blocker." );
		$assert( '' !== ( $reset['incompatibilities'][ $field ]['message'] ?? '' ), "Reset {$field} must carry a member message." );
	}
	$assert(
		( $reset['incompatibilities']['status']['message'] ?? '' ) !== ( $strict['incompatibilities']['status']['message'] ?? '' ),
		'Reset status message must say it will be reset, unlike the strict message.'
	);

	// A clean destination stays movable and gains no incompatibilities.
	$move_task_repo->descendants       = array();
	$move_status_service->definitions = array( 'group_99|in-progress' => array( 'is_active' => true ) );
	$move_project_repo->existing      = array( 3 );
	$move_category_repo->existing     = array( 4 );
	$move_task_repo->existing         = array( 5 );
	$move_board_policy->allowed_users = array( 7, 8, 9 );
	$clean = $move_service->preview( 41, 'group_99', array( 'mode' => 'strict' ), 7 );
	$assert_same( true, $clean['can_move'] ?? null, 'A compatible destination must be movable.' );
	$assert_same( array(), $clean['incompatibilities'] ?? null, 'A compatible destination must have no incompatibilities.' );

	// Side effects of a move travel in the plan, so the client can say what
	// changed and offer Undo only when nothing did (I-01). Same keys the
	// client reads in useTaskLifecycle.js: changes.owner_added and
	// changes.inbox_cleared, both booleans.
	$assert_same( array( 'owner_added' => false, 'inbox_cleared' => false ), $clean['changes'] ?? null, 'A clean move must report no side effects.' );
	$task->assigned_user_ids = array( 8 );
	$task->inbox_state       = 'new';
	$move_status_service->definitions['user_7|in-progress'] = array( 'is_active' => true );
	$personal = $move_service->preview( 41, 'user_7', array( 'mode' => 'strict' ), 7 );
	$assert_same( true, $personal['can_move'] ?? null, 'A move to the actor’s own board must be movable.' );
	$assert_same( array( 'owner_added' => true, 'inbox_cleared' => true ), $personal['changes'] ?? null, 'Adding the board owner and clearing the inbox must be reported.' );
	$assert( in_array( 7, $personal['update']['assigned_persons'] ?? array(), true ), 'The board owner must be added to the assignees.' );
	$task->assigned_user_ids = array( 7, 8 );
	$task->inbox_state       = null;
	$own_board = $move_service->preview( 41, 'user_7', array( 'mode' => 'strict' ), 7 );
	$assert_same( array( 'owner_added' => false, 'inbox_cleared' => false ), $own_board['changes'] ?? null, 'An owner already assigned is not added again.' );
	$noop = $move_service->preview( 41, 'group_12', array( 'mode' => 'strict' ), 7 );
	$assert_same( array( 'owner_added' => false, 'inbox_cleared' => false ), $noop['changes'] ?? null, 'A move to the same board must report the same changes shape.' );

	// Triage in place (I-16): filing an inbox item on the board it already
	// sits on applies the chosen project and category and clears the
	// inbox state, with the same destination validation as a real move.
	$move_board_policy->writable_boards[] = 'group_12';
	$task->inbox_state = 'new';
	$triage_in_place = $move_service->preview( 41, 'group_12', array( 'mode' => 'strict', 'project_id' => 3, 'category_id' => 4 ), 7 );
	$assert_same( true, $triage_in_place['can_move'] ?? null, 'Triage in place with on-board project and category must be movable.' );
	$assert_same( false, $triage_in_place['noop'] ?? null, 'Triage in place with classification is not a noop.' );
	$assert_same( 3, $triage_in_place['update']['project_id'] ?? null, 'Triage in place must apply the chosen project.' );
	$assert_same( 4, $triage_in_place['update']['category_id'] ?? null, 'Triage in place must apply the chosen category.' );
	$assert( array_key_exists( 'inbox_state', $triage_in_place['update'] ?? array() ) && null === $triage_in_place['update']['inbox_state'], 'Triage in place must clear the inbox state.' );
	$assert_same( true, $triage_in_place['changes']['inbox_cleared'] ?? null, 'Triage in place must report the cleared inbox.' );
	$triage_bad = $move_service->preview( 41, 'group_12', array( 'mode' => 'strict', 'project_id' => 999, 'category_id' => 0 ), 7 );
	$assert_same( false, $triage_bad['can_move'] ?? null, 'Triage in place with an off-board project must not be movable.' );
	$assert_same( 'blocker', $triage_bad['incompatibilities']['project_id']['severity'] ?? null, 'An off-board triage project must be a blocker.' );
	$assert_same( 'not_on_destination', $triage_bad['incompatibilities']['project_id']['code'] ?? null, 'An off-board triage project must carry its code.' );
	$task->inbox_state = null;

	// Account-deletion system move (D19): a current recurring occurrence
	// moves its series with future scope, so the next occurrence is
	// created on the destination board instead of the deleted board.
	$task->board_name          = 'user_7';
	$task->status              = 'pending';
	$task->project_id          = 0;
	$task->category_id         = 0;
	$task->parent_task_id      = 0;
	$task->creator_id          = 9;
	$task->recurrence_series_id = 55;
	$task->assigned_user_ids   = array();
	$task->supervisor_user_ids = array();
	$task->inbox_state         = null;
	$move_task_repo->full_task = $task;
	$move_task_service->task   = (object) array(
		'id'                  => 41,
		'board_name'          => 'user_7',
		'status'              => 'pending',
		'creator_id'          => 9,
		'project_id'          => 0,
		'category_id'         => 0,
		'parent_task_id'      => 0,
		'assigned_user_ids'   => array(),
		'supervisor_user_ids' => array(),
		'inbox_state'         => null,
	);
	$move_task_repo->descendants = array();
	$move_status_service->definitions['user_9|pending'] = array( 'is_active' => true );
	$move_board_policy->allowed_users = array( 9 );
	$system_mutation = new MoveBoardsMutationService();
	$system_series_repo = new MoveBoardsRecurrenceRepository();
	$system_series_repo->series = (object) array( 'id' => 55, 'version' => 3, 'current_task_id' => 41, 'board_name' => 'user_7' );
	$system_move = new \Pandatask\Application\Task\TaskMoveService(
		$move_task_service,
		$move_task_repo,
		$system_mutation,
		new MoveBoardsTaskAccessPolicy(),
		$move_board_policy,
		$move_project_repo,
		$move_category_repo,
		$move_status_service,
		$system_series_repo
	);
	$system_result = $system_move->moveForAccountDeletion( 41, 'user_9' );
	$assert( true === $system_result, 'Account-deletion move of a current recurring task must succeed.' );
	$assert_same( 'user_9', $system_mutation->last_update['board_name'] ?? null, 'Account-deletion move must target the creator board.' );
	$assert_same( 'future', $system_mutation->last_update['recurrence_scope'] ?? null, 'Current recurring move must use future scope so the series moves too.' );
	$assert_same( 3, $system_mutation->last_update['expected_series_version'] ?? null, 'Current recurring move must carry the series version.' );
	$system_series_repo->series->current_task_id = 99;
	$system_mutation->last_update = null;
	$system_past_result = $system_move->moveForAccountDeletion( 41, 'user_9' );
	$assert( true === $system_past_result, 'Account-deletion move of a past recurring occurrence must succeed.' );
	$assert( ! isset( $system_mutation->last_update['recurrence_scope'] ), 'Past occurrence move must not claim future series scope.' );

	// The message table covers every code and field the service can return.
	$move_source = (string) file_get_contents( $root . '/src/Application/Task/TaskMoveService.php' );
	preg_match_all( "/'reason'\\s*=>\\s*'([^']+)'/", $move_source, $code_matches );
	$service_codes = array_values( array_unique( $code_matches[1] ?? array() ) );
	preg_match_all( "/\\\$incompatibilities\\[\\s*'([^']+)'\\s*\\]/", $move_source, $field_matches );
	$service_fields = array_values( array_unique( $field_matches[1] ?? array() ) );
	$assert( ! empty( $service_codes ), 'The service must declare incompatibility reason codes.' );
	if ( method_exists( '\Pandatask\Application\Task\TaskMoveService', 'incompatibilityMessages' ) ) {
		$table_method = new ReflectionMethod( '\Pandatask\Application\Task\TaskMoveService', 'incompatibilityMessages' );
		$table_method->setAccessible( true );
		$table = $table_method->invoke( null );
		$table_codes = array_values( array_unique( array_column( (array) $table, 'code' ) ) );
		foreach ( $service_codes as $code ) {
			$assert( in_array( $code, $table_codes, true ), "The message table must have an entry for code {$code}." );
		}
		foreach ( $service_fields as $field ) {
			$assert( isset( $table[ $field ] ), "The message table must have an entry for field {$field}." );
			$entry = $table[ $field ] ?? array();
			$assert( in_array( $entry['code'] ?? '', $service_codes, true ), "Message table field {$field} must use a service code." );
			foreach ( array( 'blocker', 'note' ) as $severity ) {
				$message = $entry[ $severity ] ?? '';
				$assert( is_string( $message ) && '' !== $message, "Message table field {$field} must have a {$severity} message." );
				$assert( false === strpos( (string) $message, '_' ), "Message table field {$field} {$severity} message must not contain a code or slug." );
			}
		}
	} else {
		$failures[] = 'TaskMoveService must provide a single incompatibility message table.';
	}

	// A refused destination: preview explains why, move keeps its 403 error.
	$move_board_policy->writable_boards = array( 'user_7' );
	$refused = $move_service->preview( 41, 'group_99', array(), 7 );
	$assert( is_array( $refused ), 'Preview of a refused destination must return a plan array.' );
	$assert_same( false, is_array( $refused ) ? ( $refused['can_move'] ?? null ) : null, 'A refused destination must not be movable.' );
	$assert_same( 'group_99', is_array( $refused ) ? ( $refused['destination_board'] ?? null ) : null, 'A refused plan must name its destination board.' );
	$refusal_reason = is_array( $refused ) ? ( $refused['reason'] ?? '' ) : '';
	$assert( is_string( $refusal_reason ) && '' !== $refusal_reason, 'A refused destination must carry a reason string.' );
	$assert( false !== stripos( (string) $refusal_reason, 'not a member' ), 'A group refusal must say the member is not in the group.' );
	$assert( false === strpos( (string) $refusal_reason, '_' ), 'A refusal reason must not contain a board slug.' );

	$refused_personal = $move_service->preview( 41, 'user_8', array(), 7 );
	$assert( false !== stripos( (string) ( is_array( $refused_personal ) ? ( $refused_personal['reason'] ?? '' ) : '' ), 'personal board' ), 'A personal-board refusal must say it is another member’s board in plain words.' );

	$move_refusal = $move_service->move( 41, 'group_99', array(), 7 );
	$assert( is_wp_error( $move_refusal ), 'Moving to a refused destination must keep returning an error.' );
	$assert_same( 403, $error_status( $move_refusal ), 'Moving to a refused destination must keep HTTP 403.' );
	$assert_same( 'rest_forbidden', is_wp_error( $move_refusal ) ? $move_refusal->get_error_code() : '', 'Moving to a refused destination must keep its error code.' );

	$missing_task = $move_service->preview( 999, 'user_7', array(), 7 );
	$assert( is_wp_error( $missing_task ) && 404 === $error_status( $missing_task ), 'Preview of a missing task must keep its 404 error.' );

	// ---------------------------------------------------------------------
	// Writable boards: display names, kinds, ordering, search and limit.
	// ---------------------------------------------------------------------
	$GLOBALS['mb_transients'] = array();
	$GLOBALS['mb_caps'][7]    = array();
	$fake_repository          = new MoveBoardsFakeRepository();
	$board_service            = new \Pandatask\Application\Board\BoardService( $fake_repository );

	$boards = $board_service->getUserWritableBoards( 7 );
	$assert_same( array( 'user_7', 'group_1', 'group_2' ), $board_ids( $boards ), 'Boards must sort with the member’s personal board first, then groups by name.' );
	$assert_same( array( 'personal', 'group', 'group' ), $board_field( $boards, 'kind' ), 'Boards must carry personal and group kinds.' );
	$assert_same( array( 'My tasks', 'Alpha Group', 'Beta Group' ), $board_field( $boards, 'display_name' ), 'Boards must carry resolved display names.' );
	$assert_same( $board_field( $boards, 'display_name' ), $board_field( $boards, 'name' ), 'The existing name field must carry the display name.' );
	foreach ( (array) $boards as $board ) {
		$assert( ( $board->display_name ?? '' ) !== ( $board->id ?? '' ), 'A board label must never be its slug.' );
		$assert( false === strpos( (string) ( $board->display_name ?? '' ), '_' ), 'A board label must not contain slug underscores.' );
	}

	$searched = $board_service->getUserWritableBoards( 7, array( 'search' => 'alpha' ) );
	$assert_same( array( 'group_1' ), $board_ids( $searched ), 'Search must match display names case-insensitively.' );
	$searched_tasks = $board_service->getUserWritableBoards( 7, array( 'search' => 'MY TASKS' ) );
	$assert_same( array( 'user_7' ), $board_ids( $searched_tasks ), 'Search must run on the resolved display name, not the legacy label.' );
	$limited = $board_service->getUserWritableBoards( 7, array( 'limit' => 2 ) );
	$assert_same( array( 'user_7', 'group_1' ), $board_ids( $limited ), 'Limit must apply after sorting.' );
	$searched_limited = $board_service->getUserWritableBoards( 7, array( 'search' => 'group', 'limit' => 1 ) );
	$assert_same( array( 'group_1' ), $board_ids( $searched_limited ), 'Search must apply before limit.' );

	$scope_all_refused = $board_service->getUserWritableBoards( 7, array( 'scope' => 'all' ) );
	$assert( is_wp_error( $scope_all_refused ), 'scope=all must be refused for a non-administrator.' );
	$assert_same( 403, $error_status( $scope_all_refused ), 'scope=all refusal must be HTTP 403.' );

	$GLOBALS['mb_caps'][7]['manage_options'] = true;
	$all_boards = $board_service->getUserWritableBoards( 7, array( 'scope' => 'all' ) );
	$assert( is_array( $all_boards ), 'scope=all must return boards for an administrator.' );
	$assert_same(
		array( 'user_7', 'group_1', 'group_2', 'group_3', 'user_8', 'project_x' ),
		$board_ids( $all_boards ),
		'scope=all must add the remaining boards once, with the member’s personal board first and groups by name.'
	);
	$assert_same(
		array( 'personal', 'group', 'group', 'group', 'personal', 'other' ),
		$board_field( $all_boards, 'kind' ),
		'scope=all must classify personal, group and other boards.'
	);
	$assert_same(
		array( 'My tasks', 'Alpha Group', 'Beta Group', 'Gamma Group', "Eight User's tasks", 'Project X' ),
		$board_field( $all_boards, 'display_name' ),
		'scope=all must resolve every board through the board service, never a slug.'
	);
	$gamma = $board_service->getUserWritableBoards( 7, array( 'scope' => 'all', 'search' => 'gamma' ) );
	$assert_same( array( 'group_3' ), $board_ids( $gamma ), 'Search must work within scope=all.' );

	// ---------------------------------------------------------------------
	// The REST handler passes the new parameters through and surfaces the
	// administrator refusal.
	// ---------------------------------------------------------------------
	$handler = new \Pandatask\Http\Rest\V1\DirectoryRouteHandler( $board_service, new stdClass() );
	$GLOBALS['mb_caps'][7]['manage_options'] = false;
	$handler_refused = $handler->get_user_writable_boards( new MoveBoardsRequest( array( 'scope' => 'all' ) ) );
	$assert( is_wp_error( $handler_refused ), 'The handler must refuse scope=all for a non-administrator.' );
	$assert_same( 403, $error_status( $handler_refused ), 'The handler scope=all refusal must be HTTP 403.' );

	$GLOBALS['mb_caps'][7]['manage_options'] = true;
	$handler_ok = $handler->get_user_writable_boards( new MoveBoardsRequest( array( 'search' => 'beta', 'limit' => 5 ) ) );
	$assert( $handler_ok instanceof WP_REST_Response, 'The handler must return a response for board search.' );
	$handler_data = $handler_ok instanceof WP_REST_Response ? (array) $handler_ok->get_data() : array();
	$assert_same( array( 'group_2' ), $board_ids( $handler_data['boards'] ?? array() ), 'The handler must pass search to the board lookup.' );

	// ---------------------------------------------------------------------
	// BuddyPress cache hooks drop the writable-board, all-board and
	// per-group display-name caches.
	// ---------------------------------------------------------------------
	$GLOBALS['mb_actions'] = array();
	$dispatch = static function ( $hook ) {
		$args = array_slice( func_get_args(), 1 );
		foreach ( $GLOBALS['mb_actions'] as $action ) {
			if ( $action['hook'] !== $hook ) {
				continue;
			}
			call_user_func_array( $action['callback'], array_slice( $args, 0, (int) $action['args'] ) );
		}
	};
	$writable_key = 'pandat69_writable_boards_v2_7';
	$all_key      = 'pandat69_all_board_names_v3';
	$legacy_all_key = 'pandat69_all_board_names_v2';
	$group_key    = 'pandat69_board_display_name_group_12';
	$group_key_v2 = 'pandat69_board_display_name_group_v2_12';

	$departure_events = array(
		array( 'groups_leave_group', array( 12, 7, new stdClass() ) ),
		array( 'groups_member_after_remove', array( (object) array( 'group_id' => 12, 'user_id' => 7 ) ) ),
		array( 'group_member_banned', array( 7, 12 ) ),
	);
	foreach ( $departure_events as $departure_event ) {
		$GLOBALS['mb_actions'] = array();
		$registrar = new \Pandatask\Integration\BuddyPress\BuddyPressRegistrar( $board_service, new MoveBoardsProjector(), new class() { public function notify_admins( $group_id, $user_id ) { unset( $group_id, $user_id ); } } );
		$registrar->registerCacheHooks();
		$GLOBALS['mb_transients'][ $writable_key ] = array( 'stale' );
		$GLOBALS['mb_transients'][ 'pandat69_writable_boards_7' ] = array( 'stale' );
		$dispatch( $departure_event[0], ...$departure_event[1] );
		$assert( false === get_transient( $writable_key ), "{$departure_event[0]} must drop the writable-boards cache." );
		$assert( false === get_transient( 'pandat69_writable_boards_7' ), "{$departure_event[0]} must drop the legacy writable-boards cache." );
	}
	$GLOBALS['mb_actions'] = array();
	$registrar = new \Pandatask\Integration\BuddyPress\BuddyPressRegistrar( $board_service, new MoveBoardsProjector(), new class() { public function notify_admins( $group_id, $user_id ) { unset( $group_id, $user_id ); } } );
	$registrar->registerCacheHooks();

	$GLOBALS['mb_transients'][ $group_key ] = 'Old name';
	$GLOBALS['mb_transients'][ $group_key_v2 ] = 'Old name';
	$GLOBALS['mb_transients'][ $all_key ]   = array( 'stale' );
	$GLOBALS['mb_transients'][ $legacy_all_key ] = array( 'stale' );
	$dispatch( 'groups_group_details_updated', 12 );
	$assert( false === get_transient( $group_key ), 'A group rename must drop the board display-name cache.' );
	$assert( false === get_transient( $group_key_v2 ), 'A group rename must drop the unescaped board display-name cache.' );
	$assert( false === get_transient( $all_key ), 'A group rename must drop the all-board-names cache.' );
	$assert( false === get_transient( $legacy_all_key ), 'A group rename must drop the legacy all-board-names cache.' );

	$GLOBALS['mb_transients'][ $group_key ] = 'Old name';
	$GLOBALS['mb_transients'][ $group_key_v2 ] = 'Old name';
	$GLOBALS['mb_transients'][ $all_key ]   = array( 'stale' );
	$dispatch( 'groups_group_after_save', (object) array( 'id' => 12 ) );
	$assert( false === get_transient( $group_key ), 'Saving a group must drop the board display-name cache.' );
	$assert( false === get_transient( $group_key_v2 ), 'Saving a group must drop the unescaped board display-name cache.' );
	$assert( false === get_transient( $all_key ), 'Saving a group must drop the all-board-names cache.' );

	$GLOBALS['mb_transients'][ $group_key ] = 'Deleted name';
	$GLOBALS['mb_transients'][ $group_key_v2 ] = 'Deleted name';
	$GLOBALS['mb_transients'][ $all_key ]   = array( 'stale' );
	$dispatch( 'groups_delete_group', 12 );
	$assert( false === get_transient( $group_key ), 'Deleting a group must drop its board display-name cache.' );
	$assert( false === get_transient( $group_key_v2 ), 'Deleting a group must drop its unescaped board display-name cache.' );
	$assert( false === get_transient( $all_key ), 'Deleting a group must drop the all-board-names cache.' );

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "PASS task move and writable boards: plan messages and refusals, board order/search/limit/scope, cache hooks\n";
}
