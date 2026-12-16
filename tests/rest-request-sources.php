<?php
/**
 * Request-source and canonical-name checks for the 16 December 2026 security fixes.
 *
 * S1: task permission checks read the task id from the route, and a query or
 * body that contradicts a route segment is refused. S2: board names are
 * matched as the database compares them. S3: a former member's work entries
 * (user 0) belong to nobody signed out. S4: project creation has no public
 * bug-report fallback. The request stub follows WordPress's parameter order
 * (JSON body, form body, query, URL), which is what made S1 possible.
 *
 * Run with: php tests/rest-request-sources.php
 */

namespace Pandatask\Application\Project {
	final class ProjectService {}
}

namespace Pandatask\Application\Comment {
	final class CommentService {}
}

namespace Pandatask\Infrastructure\Persistence {
	final class InboxDelegateRepository {}

	final class WorkEntryRepository {
		public function findById( $entry_id ) {
			return $GLOBALS['rs_entries'][ (int) $entry_id ] ?? null;
		}
	}
}

namespace Pandatask\Application\Task {
	require_once dirname( __DIR__ ) . '/src/Application/Task/TaskAuthorizationReader.php';

	final class TaskAuthorizationReadService implements TaskAuthorizationReader {
		public function getTaskForAuthorization( $task_id ) {
			unset( $task_id );
			return null;
		}
	}
}

namespace {
	$GLOBALS['rs_user']         = 9;
	$GLOBALS['rs_caps']         = array( 9 => array( 'edit_posts' ) );
	$GLOBALS['rs_group_member'] = array();
	$GLOBALS['rs_filters']      = array();
	$GLOBALS['rs_entries']      = array();

	if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
		define( 'MINUTE_IN_SECONDS', 60 );
	}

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

	/** WordPress's order: JSON body, form body, query string, URL, defaults. */
	class WP_REST_Request implements ArrayAccess {
		private $route;
		private $url;
		private $query;
		private $body;
		private $json;
		private $attributes = array();

		public function __construct( $route, array $url = array(), array $query = array(), array $body = array(), $json = null ) {
			$this->route = $route;
			$this->url   = $url;
			$this->query = $query;
			$this->body  = $body;
			$this->json  = $json;
		}

		public function get_route() { return $this->route; }
		public function get_url_params() { return $this->url; }
		public function set_url_params( $params ) { $this->url = $params; }
		public function get_query_params() { return $this->query; }
		public function get_body_params() { return $this->body; }
		public function get_json_params() { return $this->json; }
		public function get_attributes() { return $this->attributes; }
		public function set_attributes( $attributes ) { $this->attributes = $attributes; }

		public function get_params() {
			return array_merge( $this->url, $this->query, $this->body, (array) $this->json );
		}

		public function get_param( $key ) {
			foreach ( array( (array) $this->json, $this->body, $this->query, $this->url ) as $source ) {
				if ( array_key_exists( $key, $source ) ) {
					return $source[ $key ];
				}
			}
			return null;
		}

		/** As WordPress since 5.3: updates every source that holds the key. */
		public function set_param( $key, $value ) {
			$found = false;
			foreach ( array( 'json', 'body', 'query', 'url' ) as $source ) {
				if ( is_array( $this->$source ) && array_key_exists( $key, $this->$source ) ) {
					$this->$source[ $key ] = $value;
					$found                 = true;
				}
			}
			if ( ! $found ) {
				$this->query[ $key ] = $value;
			}
		}

		public function offsetExists( $offset ): bool { return null !== $this->get_param( $offset ); }
		public function offsetGet( $offset ): mixed { return $this->get_param( $offset ); }
		public function offsetSet( $offset, $value ): void { $this->query[ $offset ] = $value; }
		public function offsetUnset( $offset ): void { unset( $this->query[ $offset ] ); }
	}

	function is_wp_error( $value ) { return $value instanceof WP_Error; }
	function __( $text, $domain = null ) { unset( $domain ); return $text; }
	function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ) ); }
	function get_current_user_id() { return (int) $GLOBALS['rs_user']; }
	function is_user_logged_in() { return (int) $GLOBALS['rs_user'] > 0; }
	function get_userdata( $user_id ) { return $user_id > 0 ? (object) array( 'ID' => $user_id ) : false; }
	function user_can( $user_id, $capability ) { return in_array( $capability, $GLOBALS['rs_caps'][ (int) $user_id ] ?? array(), true ); }
	function groups_is_user_member( $user_id, $group_id ) { return in_array( "$user_id:$group_id", $GLOBALS['rs_group_member'], true ); }
	function groups_is_user_admin( $user_id, $group_id ) { unset( $user_id, $group_id ); return false; }
	function groups_is_user_mod( $user_id, $group_id ) { unset( $user_id, $group_id ); return false; }
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) { $GLOBALS['rs_filters'][] = array( $hook, $callback, $priority, $accepted_args ); }

	$root = dirname( __DIR__ );
	require_once $root . '/src/Application/Security/BoardAccessPolicy.php';
	require_once $root . '/src/Application/Security/InboxAccessPolicy.php';
	require_once $root . '/src/Application/Security/TaskAccessPolicy.php';
	require_once $root . '/src/Application/Security/PublicBugSubmissionPolicy.php';
	require_once $root . '/src/Application/Security/CommentAccessPolicy.php';
	require_once $root . '/src/Application/Security/WorkEntryAccessPolicy.php';
	require_once $root . '/src/Http/Rest/V1/Support/RequestHelper.php';
	require_once $root . '/src/Http/Rest/V1/PermissionChecker.php';
	require_once $root . '/src/Http/Rest/V1/RouteParameterGuard.php';

	use Pandatask\Application\Security\BoardAccessPolicy;
	use Pandatask\Application\Security\WorkEntryAccessPolicy;
	use Pandatask\Http\Rest\V1\PermissionChecker;
	use Pandatask\Http\Rest\V1\RouteParameterGuard;

	$failures = array();
	$assert   = static function ( $condition, $message ) use ( &$failures ) {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};
	$status = static function ( $result ) {
		return is_wp_error( $result ) ? (int) ( $result->get_error_data()['status'] ?? 0 ) : 0;
	};

	// S1: the task id comes from the route, never from the query or body.
	$recording = new class() {
		public $seen = array();
		public function canReadTask( $task_id, $user_id = null ) { unset( $user_id ); $this->seen[] = array( 'read', $task_id ); return true; }
		public function canUpdateTask( $task_id, $user_id = null ) { unset( $user_id ); $this->seen[] = array( 'update', $task_id ); return true; }
		public function canDeleteTask( $task_id, $user_id = null ) { unset( $user_id ); $this->seen[] = array( 'delete', $task_id ); return true; }
	};
	$checker  = new PermissionChecker();
	$property = new ReflectionProperty( PermissionChecker::class, 'task_access_policy' );
	$property->setAccessible( true );
	$property->setValue( $checker, $recording );

	$comments = new WP_REST_Request( '/pandatask/v1/tasks/77/comments', array( 'task_id' => '77' ), array( 'id' => '5' ) );
	$checker->check_task_read_permission( $comments );
	$post_comment = new WP_REST_Request( '/pandatask/v1/tasks/77/comments', array( 'task_id' => '77' ), array(), array(), array( 'id' => 5, 'comment_text' => 'x' ) );
	$checker->check_task_read_permission( $post_comment );
	$same = new WP_REST_Request( '/pandatask/v1/tasks/77', array( 'id' => '77' ), array(), array(), array( 'id' => 77, 'name' => 'x' ) );
	$checker->check_task_update_permission( $same );
	// If the guard is ever skipped, a check whose handler would act on
	// another task checks no task (0) instead (Opus review, 16 Dec 2026).
	$task = new WP_REST_Request( '/pandatask/v1/tasks/77', array( 'id' => '77' ), array( 'id' => '5' ) );
	$checker->check_task_update_permission( $task );
	$checker->check_task_delete_permission( $task );
	$checker->check_task_read_permission( new WP_REST_Request( '/PANDATASK/v1/tasks/77/comments', array( 'task_id' => '77' ), array( 'task_id' => '5' ) ) );
	$assert(
		array( array( 'read', 77 ), array( 'read', 77 ), array( 'update', 77 ), array( 'update', 0 ), array( 'delete', 0 ), array( 'read', 0 ) ) === $recording->seen,
		'Task permission checks must use the route task id, and no task when the handler would read another; saw ' . json_encode( $recording->seen ) . '.'
	);

	// S1 guard: a query or body that contradicts a route segment is refused before any callback.
	$guard = static function ( $request ) {
		return RouteParameterGuard::beforeCallbacks( null, array(), $request );
	};
	$assert( 400 === $status( $guard( $task ) ), 'A query id that contradicts the route id must be refused 400.' );
	$assert( 400 === $status( $guard( new WP_REST_Request( '/PANDATASK/v1/tasks/77', array( 'id' => '77' ), array( 'id' => '5' ) ) ) ), 'WordPress matches routes in any case: /PANDATASK/v1/ must be guarded too.' );
	$assert( 400 === $status( $guard( new WP_REST_Request( '/Pandatask/v1/tasks/77/comments', array( 'task_id' => '77' ), array( 'task_id' => '5' ) ) ) ), 'A mixed-case namespace must be guarded too.' );
	$assert( null === $guard( new WP_REST_Request( '/pandatask-mcp/v1/mcp', array(), array( 'id' => '5' ) ) ), 'The MCP namespace is not this guard\'s.' );
	$assert( 400 === $status( $guard( new WP_REST_Request( '/pandatask/v1/tasks/77/comments', array( 'task_id' => '77' ), array( 'task_id' => '5' ) ) ) ), 'A query task_id that contradicts the route must be refused.' );
	$assert( 400 === $status( $guard( new WP_REST_Request( '/pandatask/v1/tasks/77', array( 'id' => '77' ), array(), array(), array( 'id' => array( 77 ) ) ) ) ), 'A non-scalar id in the body must be refused.' );
	$assert( null === $guard( $comments ), 'A query id on a route without an id segment is not a conflict (the check ignores it).' );
	$assert( null === $guard( new WP_REST_Request( '/pandatask/v1/tasks/77', array( 'id' => '77' ), array(), array(), array( 'id' => 77, 'name' => 'Same task' ) ) ), 'A body repeating the same id must pass.' );
	$assert( null === $guard( new WP_REST_Request( '/other/v1/things/77', array( 'id' => '77' ), array( 'id' => '5' ) ) ), 'Other namespaces are left alone.' );
	$earlier = new WP_Error( 'earlier', 'Earlier refusal', array( 'status' => 401 ) );
	$assert( $earlier === RouteParameterGuard::beforeCallbacks( $earlier, array(), $task ), 'An earlier refusal passes through unchanged.' );

	// S2: board names are lower-cased in the URL, and a body naming another board is refused.
	$board_request = new WP_REST_Request( '/pandatask/v1/boards/GROUP_12/tasks', array( 'board_name' => 'GROUP_12' ), array(), array(), array( 'board_name' => 'Group_12', 'name' => 'x' ) );
	$assert( null === $guard( $board_request ), 'A body board_name that names the same board in another case must pass.' );
	$assert( 'group_12' === ( $board_request->get_url_params()['board_name'] ?? null ), 'The route board name must be lower-cased before permission checks.' );
	$assert( 'group_12' === $board_request['board_name'], 'Handlers must read the lower-case board name even when the body repeats it in another case.' );
	$assert( 400 === $status( $guard( new WP_REST_Request( '/pandatask/v1/boards/user_9/tasks', array( 'board_name' => 'user_9' ), array(), array(), array( 'board_name' => 'group_12' ) ) ) ), 'A body board_name naming another board must be refused.' );

	// S2: the policy matches board names as the database compares them.
	$boards = new BoardAccessPolicy();
	$assert( 403 === $status( $boards->canReadBoard( 'GROUP_12', 9 ) ), 'GROUP_12 must be group 12 for a non-member with edit_posts, and refused.' );
	$assert( 403 === $status( $boards->canWriteBoard( 'USER_10', 9 ) ), 'USER_10 must be user 10\'s private board, and refused to user 9.' );
	$assert( true === $boards->canReadBoard( 'USER_9', 9 ), 'A member\'s own board is theirs in any case.' );
	$assert( 403 === $status( $boards->canReadBoard( "group_12 ", 9 ) ), 'A trailing space must not turn a group board into a custom board.' );
	$assert( 403 === $status( $boards->canReadBoard( "gr\u{F3}up_12", 9 ) ), 'An accented lookalike must not reach the custom-board rule.' );
	$assert( 403 === $status( $boards->canReadBoard( '', 9 ) ), 'An empty board name is refused for members.' );
	$assert( 403 === $status( $boards->canReadBoard( "group_12\n", 9 ) ), 'A trailing newline is not part of a valid board name.' );
	$assert( true === $boards->canReadBoard( 'Marketing', 9 ), 'A custom board keeps the edit_posts rule.' );
	$assert( 403 === $status( $boards->canManageBoard( 'GROUP_12', 9 ) ), 'GROUP_12 needs group management, like group_12.' );
	$GLOBALS['rs_group_member'] = array( '9:12' );
	$assert( true === $boards->canReadBoard( 'GROUP_12', 9 ), 'A group member reads their group in any case.' );
	$GLOBALS['rs_group_member'] = array();
	$assert( false === $boards->isUserAllowedOnBoard( 'GROUP_12', 9 ), 'A non-member is not assignable on GROUP_12.' );
	$GLOBALS['rs_caps'][1] = array( 'manage_options' );
	$assert( true === $boards->canReadBoard( 'GROUP_12', 1 ), 'Administrators keep full access.' );

	// S3: a former member's entries (user 0) belong to nobody signed out.
	$GLOBALS['rs_entries'] = array(
		31 => (object) array( 'id' => 31, 'user_id' => 0 ),
		32 => (object) array( 'id' => 32, 'user_id' => 9 ),
	);
	$entries = new WorkEntryAccessPolicy();
	$assert( 401 === $status( $entries->canManageEntry( 31, 0 ) ), 'Signed out must be refused before an entry of user 0 matches.' );
	$assert( 401 === $status( $entries->canManageEntry( 32, 0 ) ), 'Signed out is refused for any entry.' );
	$assert( 403 === $status( $entries->canManageEntry( 31, 9 ) ), 'A former member\'s entry is nobody\'s to manage.' );
	$assert( true === $entries->canManageEntry( 32, 9 ), 'An author manages their own entry.' );
	$assert( true === $entries->canManageEntry( 31, 1 ), 'Administrators manage a former member\'s entry.' );
	$assert( false === $entries->canManageEntryRecord( (object) array( 'user_id' => 0 ), 0 ), 'The record check refuses user 0 against an entry of user 0.' );

	// S4: project creation has its own check without the public bug fallback, and the route uses it.
	$GLOBALS['rs_user'] = 0;
	$project = new WP_REST_Request( '/pandatask/v1/boards/bugs/projects', array( 'board_name' => 'bugs' ), array(), array(), array( 'task_type' => 'bug', 'name' => 'x' ) );
	$assert( 401 === $status( $checker->check_project_create_permission( $project ) ), 'A signed-out visitor cannot create a project, bug board or not.' );
	$GLOBALS['rs_user'] = 9;
	$registrar = (string) file_get_contents( $root . '/src/Http/Rest/V1/RouteRegistrar.php' );
	$assert(
		1 === preg_match( "/'callback'\\s*=>\\s*array\\( \\\$this->project_route_handler, 'create_project' \\),\\s*'permission_callback'\\s*=>\\s*array\\( \\\$this->permission_checker, 'check_project_create_permission' \\)/", $registrar ),
		'POST /boards/{board}/projects must use check_project_create_permission.'
	);

	if ( $failures ) {
		fwrite( STDERR, "Request-source checks failed:\n- " . implode( "\n- ", $failures ) . "\n" );
		exit( 1 );
	}
	echo "Request-source checks passed (S1 to S4).\n";
}
