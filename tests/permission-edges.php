<?php
/**
 * Permission-edge checks (R-04): follow-up creation, category creation,
 * custom-board route wiring, the admin batch cap and the public bug
 * submission budgets.
 *
 * Run with: php tests/permission-edges.php
 */

namespace Pandatask\Application\Project {
	final class ProjectService {}
}

namespace Pandatask\Application\Comment {
	final class CommentService {}
}

namespace Pandatask\Infrastructure\Persistence {
	final class InboxDelegateRepository {}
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
	$GLOBALS['pe_caps']            = array();
	$GLOBALS['pe_group_member']    = array();
	$GLOBALS['pe_group_admin']     = array();
	$GLOBALS['pe_group_mod']       = array();
	$GLOBALS['pe_user']            = 9;
	$GLOBALS['pe_logged_in']       = true;
	$GLOBALS['pe_options']         = array();
	$GLOBALS['pe_notoptions']      = array();
	$GLOBALS['pe_ext_cache']       = false;
	$GLOBALS['pe_cache']           = array();
	$GLOBALS['pe_filters']         = array();
	$GLOBALS['pe_routes']          = array();
	$GLOBALS['pe_stale_reads']     = false;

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

	class WP_REST_Server {
		const READABLE  = 'GET';
		const CREATABLE = 'POST';
		const EDITABLE  = 'POST, PUT, PATCH';
		const DELETABLE = 'DELETE';
	}

	function is_wp_error( $value ) { return $value instanceof WP_Error; }
	function __( $text, $domain = null ) { unset( $domain ); return $text; }
	function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_-]/', '', (string) $value ) ); }
	function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
	function sanitize_textarea_field( $value ) { return trim( strip_tags( (string) $value ) ); }
	function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
	function absint( $value ) { return abs( (int) $value ); }
	function wp_unslash( $value ) { return $value; }
	function wp_salt( $scheme = '' ) { unset( $scheme ); return 'permission-edges-salt'; }
	function get_current_user_id() { return (int) $GLOBALS['pe_user']; }
	function is_user_logged_in() { return ! empty( $GLOBALS['pe_logged_in'] ); }
	function get_userdata( $user_id ) {
		$user_id = (int) $user_id;
		return $user_id > 0 ? (object) array( 'ID' => $user_id ) : false;
	}
	function user_can( $user_id, $capability ) {
		return ! empty( $GLOBALS['pe_caps'][(int) $user_id][ $capability ] );
	}
	function current_user_can( $capability ) {
		return user_can( $GLOBALS['pe_user'], $capability );
	}
	function groups_is_user_member( $user_id, $group_id ) {
		return ! empty( $GLOBALS['pe_group_member'][(int) $group_id][(int) $user_id] );
	}
	function groups_is_user_admin( $user_id, $group_id ) {
		return ! empty( $GLOBALS['pe_group_admin'][(int) $group_id][(int) $user_id] );
	}
	function groups_is_user_mod( $user_id, $group_id ) {
		return ! empty( $GLOBALS['pe_group_mod'][(int) $group_id][(int) $user_id] );
	}
	function apply_filters( $tag, $value ) {
		return $GLOBALS['pe_filters'][ $tag ] ?? $value;
	}
	// WordPress itself has no add_transient(); transients live in option
	// rows (_transient_ plus a _transient_timeout_ expiry row) unless a
	// persistent object cache serves them. These stubs mirror both
	// stores so the public bug counter is tested against real
	// semantics. In particular add_option does NOT fail when the row
	// exists in the database: it checks get_option (the notoptions
	// cache included) first, then upserts with INSERT ... ON DUPLICATE
	// KEY UPDATE and returns true, overwriting the value. A request
	// whose cached view says "missing" therefore resets the row to the
	// new value. get_transient reads through get_option and drops an
	// expired row pair. Direct wpdb writes bypass the cached view, as
	// in WordPress, until wp_cache_delete clears it.
	function get_option( $name, $default = false ) {
		if ( ! empty( $GLOBALS['pe_notoptions'][ $name ] ) ) {
			return $default;
		}
		return $GLOBALS['pe_options'][ $name ] ?? $default;
	}
	function add_option( $name, $value, $deprecated = '', $autoload = null ) {
		unset( $deprecated, $autoload );
		if ( false !== get_option( $name ) ) {
			return false;
		}
		$GLOBALS['pe_options'][ $name ] = $value;
		unset( $GLOBALS['pe_notoptions'][ $name ] );
		return true;
	}
	function update_option( $name, $value, $autoload = null ) {
		unset( $autoload );
		$GLOBALS['pe_options'][ $name ] = $value;
		unset( $GLOBALS['pe_notoptions'][ $name ] );
		return true;
	}
	function delete_option( $name ) {
		unset( $GLOBALS['pe_options'][ $name ] );
		$GLOBALS['pe_notoptions'][ $name ] = true;
		return true;
	}
	function get_transient( $key ) {
		if ( ! empty( $GLOBALS['pe_stale_reads'] ) ) {
			return 4; // Every concurrent reader sees the same stale count.
		}
		$timeout = get_option( '_transient_timeout_' . $key );
		if ( false !== $timeout && (int) $timeout < time() ) {
			delete_option( '_transient_timeout_' . $key );
			delete_option( '_transient_' . $key );
			return false;
		}
		return get_option( '_transient_' . $key );
	}
	function set_transient( $key, $value, $expiration = 0 ) {
		if ( $expiration > 0 ) {
			$GLOBALS['pe_options'][ '_transient_timeout_' . $key ] = time() + (int) $expiration;
		} else {
			unset( $GLOBALS['pe_options'][ '_transient_timeout_' . $key ] );
		}
		unset( $GLOBALS['pe_notoptions'][ '_transient_timeout_' . $key ] );
		$GLOBALS['pe_options'][ '_transient_' . $key ] = $value;
		unset( $GLOBALS['pe_notoptions'][ '_transient_' . $key ] );
		return true;
	}
	function delete_transient( $key ) {
		delete_option( '_transient_' . $key );
		delete_option( '_transient_timeout_' . $key );
		return true;
	}
	function wp_cache_delete( $key, $group = '' ) {
		if ( 'options' === $group ) {
			if ( 'notoptions' === $key ) {
				$GLOBALS['pe_notoptions'] = array();
			} else {
				unset( $GLOBALS['pe_notoptions'][ $key ] );
			}
		}
		unset( $GLOBALS['pe_cache'][ $group . "\0" . $key ] );
		return true;
	}
	function wp_using_ext_object_cache() {
		return ! empty( $GLOBALS['pe_ext_cache'] );
	}
	function wp_cache_add( $key, $data, $group = '', $expire = 0 ) {
		$id = $group . "\0" . $key;
		if ( array_key_exists( $id, $GLOBALS['pe_cache'] ) ) {
			return false;
		}
		$GLOBALS['pe_cache'][ $id ] = array(
			'value'   => $data,
			'expires' => $expire > 0 ? time() + (int) $expire : null,
		);
		return true;
	}
	function wp_cache_incr( $key, $offset = 1, $group = '' ) {
		$id = $group . "\0" . $key;
		if ( ! isset( $GLOBALS['pe_cache'][ $id ] ) ) {
			return false;
		}
		$entry = $GLOBALS['pe_cache'][ $id ];
		if ( null !== $entry['expires'] && $entry['expires'] < time() ) {
			unset( $GLOBALS['pe_cache'][ $id ] );
			return false;
		}
		$GLOBALS['pe_cache'][ $id ]['value'] = (int) $entry['value'] + (int) $offset;
		return $GLOBALS['pe_cache'][ $id ]['value'];
	}
	function register_rest_route( $namespace, $route, $args ) {
		$GLOBALS['pe_routes'][] = array(
			'namespace' => $namespace,
			'route'     => $route,
			'args'      => $args,
		);
		return true;
	}
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['pe_filters'][] = array(
			'hook'          => $hook,
			'callback'      => $callback,
			'priority'      => $priority,
			'accepted_args' => $accepted_args,
		);
		return true;
	}

	final class PermissionEdgesWpdb {
		public $prefix      = 'wp_';
		public $options     = 'wp_options';
		public $insert_id   = 0;

		public function prepare( $query, ...$args ) {
			foreach ( $args as $arg ) {
				$replacement = is_int( $arg ) ? (string) $arg : "'" . str_replace( "'", "\\'", (string) $arg ) . "'";
				if ( false !== strpos( $query, '%s' ) ) {
					$query = preg_replace( '/%s/', $replacement, $query, 1 );
				} elseif ( false !== strpos( $query, '%d' ) ) {
					$query = preg_replace( '/%d/', (string) (int) $arg, $query, 1 );
				}
			}
			return $query;
		}

		public function query( $sql ) {
			// Direct SQL writes the database row only; the cached
			// get_option view (notoptions included) is untouched until
			// wp_cache_delete clears it, as in WordPress.
			if ( false !== strpos( $sql, 'INSERT IGNORE' ) && preg_match( "/VALUES \\('([^']+)',\\s*'([^']+)'/", $sql, $matches ) ) {
				if ( array_key_exists( $matches[1], $GLOBALS['pe_options'] ) ) {
					return 0;
				}
				$GLOBALS['pe_options'][ $matches[1] ] = is_numeric( $matches[2] ) ? (int) $matches[2] : $matches[2];
				return 1;
			}
			if ( false !== strpos( $sql, 'ON DUPLICATE KEY UPDATE' ) && preg_match( "/VALUES \\('([^']+)',\\s*'([^']+)'/", $sql, $matches ) ) {
				$GLOBALS['pe_options'][ $matches[1] ] = is_numeric( $matches[2] ) ? (int) $matches[2] : $matches[2];
				return 1;
			}
			if ( false !== strpos( $sql, 'option_value + 1' ) && preg_match( "/option_name = '([^']+)'/", $sql, $matches ) ) {
				$row = $matches[1];
				if ( ! array_key_exists( $row, $GLOBALS['pe_options'] ) ) {
					$this->insert_id = 0;
					return 0;
				}
				$GLOBALS['pe_options'][ $row ] = (int) $GLOBALS['pe_options'][ $row ] + 1;
				$this->insert_id               = (int) $GLOBALS['pe_options'][ $row ];
				return 1;
			}
			return 0;
		}
	}
	$GLOBALS['wpdb'] = new PermissionEdgesWpdb();

	final class PermissionEdgesRequest implements ArrayAccess {
		private $params;
		private $body;

		public function __construct( array $params = array(), array $body = array() ) {
			$this->params = $params;
			$this->body   = $body;
		}

		public function get_json_params() { return $this->body; }
		public function get_body_params() { return $this->body; }
		public function get_param( $key ) { return $this->params[ $key ] ?? $this->body[ $key ] ?? null; }
		public function get_attributes() { return array(); }
		public function set_attributes( $attributes ) { unset( $attributes ); }
		public function offsetExists( $offset ) { return isset( $this->params[ $offset ] ); }
		public function offsetGet( $offset ) { return $this->params[ $offset ] ?? null; }
		public function offsetSet( $offset, $value ) { $this->params[ $offset ] = $value; }
		public function offsetUnset( $offset ) { unset( $this->params[ $offset ] ); }
	}

	$root = dirname( __DIR__ );
	require_once $root . '/src/Application/Security/BoardAccessPolicy.php';
	require_once $root . '/src/Application/Task/TaskAuthorizationReader.php';
	require_once $root . '/src/Application/Security/InboxAccessPolicy.php';
	require_once $root . '/src/Application/Security/TaskAccessPolicy.php';
	require_once $root . '/src/Application/Security/PublicBugSubmissionPolicy.php';
	require_once $root . '/src/Application/Security/CommentAccessPolicy.php';
	require_once $root . '/src/Http/Rest/V1/Support/RequestHelper.php';
	require_once $root . '/src/Http/Rest/V1/PermissionChecker.php';
	require_once $root . '/src/Http/Rest/V1/TaskLifecycleRouteHandler.php';
	require_once $root . '/src/Http/Rest/V1/TaskLifecycleRouteRegistrar.php';
	require_once $root . '/src/Http/Rest/V1/BatchActionHandler.php';
	require_once $root . '/src/Http/Rest/V1/RouteRegistrar.php';

	$failures = array();
	$assert   = static function ( $condition, $message ) use ( &$failures ) {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};
	$error_status = static function ( $value ) {
		return is_wp_error( $value ) ? (int) ( $value->get_error_data()['status'] ?? 0 ) : 0;
	};

	// ---------------------------------------------------------------------
	// (a) Follow-up creation needs update permission on the source task.
	// ---------------------------------------------------------------------
	$source_task = (object) array(
		'id'                  => 41,
		'board_name'          => 'group_12',
		'name'                => 'Source task',
		'description'         => '',
		'priority'            => 5,
		'project_id'          => 3,
		'category_id'         => 4,
		'assigned_user_ids'   => array( 7, 8 ),
		'supervisor_user_ids' => array( 10 ),
	);

	$make_follow_up_handler = static function ( $update_result ) use ( $source_task ) {
		$task_service = new class( $source_task ) {
			public $created = array();
			private $source;
			public function __construct( $source ) { $this->source = $source; }
			public function getTaskForAuthorization( $task_id ) { return (int) $task_id === (int) $this->source->id ? $this->source : null; }
			public function createTask( $data ) { $this->created[] = $data; return 99; }
			public function getTask( $task_id ) {
				return (object) array( 'id' => (int) $task_id, 'board_name' => 'group_12', 'name' => 'Follow up', 'description' => '' );
			}
		};
		$board_policy = new class() {
			public function canWriteBoard( $board_name, $user_id = null ) { unset( $board_name, $user_id ); return true; }
			public function isUserAllowedOnBoard( $board_name, $user_id ) { unset( $board_name, $user_id ); return true; }
		};
		$task_policy = new class( $update_result ) {
			private $update_result;
			public function __construct( $update_result ) { $this->update_result = $update_result; }
			public function canUpdateTask( $task_id, $user_id = null ) { unset( $task_id, $user_id ); return $this->update_result; }
			public function canReadTask( $task_id, $user_id = null ) { unset( $task_id, $user_id ); return true; }
		};
		$history    = new class() {
			public $entries = array();
			public function addEntry( $task_id, $user_id, $action, $old, $new, $reason = '' ) {
				$this->entries[] = array( $task_id, $user_id, $action, $old, $new, $reason );
			}
		};
		$normalizer = new class() {
			public $seen = null;
			public function buildCreateData( $board_name, $params ) { unset( $board_name ); $this->seen = $params; return $params; }
		};
		$handler = new \Pandatask\Http\Rest\V1\TaskLifecycleRouteHandler( $task_service, new stdClass(), $task_policy, $board_policy, $history, $normalizer );
		return array( $handler, $task_service, $history, $normalizer );
	};

	$GLOBALS['pe_user'] = 9; // Ordinary group member who can read the task.
	list( $handler, $task_service, $history, $normalizer ) = $make_follow_up_handler(
		new WP_Error( 'rest_forbidden', 'Group manager access required.', array( 'status' => 403 ) )
	);
	$refused = $handler->create_follow_up(
		new PermissionEdgesRequest( array( 'id' => 41 ), array( 'name' => 'Mine', 'assigned_persons' => array( 9 ) ) )
	);
	$assert( is_wp_error( $refused ) && 403 === $error_status( $refused ), 'A read-only member must not create a follow-up (403).' );
	$assert( array() === $task_service->created, 'A refused follow-up must not create a task or copy assignees.' );
	$assert( array() === $history->entries, 'A refused follow-up must not write to the source task history.' );
	$assert( null === $normalizer->seen, 'A refused follow-up must not reach task input normalisation.' );

	list( $handler, $task_service, $history ) = $make_follow_up_handler( true );
	$allowed = $handler->create_follow_up(
		new PermissionEdgesRequest( array( 'id' => 41 ), array( 'name' => 'Mine', 'assigned_persons' => array( 7 ) ) )
	);
	$assert( $allowed instanceof WP_REST_Response && 201 === $allowed->get_status(), 'A task participant must still create a follow-up (201).' );
	$assert( 1 === count( $task_service->created ) && 41 === (int) ( $task_service->created[0]['follow_up_of_task_id'] ?? 0 ), 'An allowed follow-up must link back to the source task.' );
	$assert( 2 === count( $history->entries ), 'An allowed follow-up must record history on the source and the new task.' );

	$permission_stub = new class() {
		public function check_task_read_permission( $request ) { unset( $request ); return true; }
		public function check_task_update_permission( $request ) { unset( $request ); return true; }
		public function check_user_logged_in_permission( $request ) { unset( $request ); return true; }
	};
	$GLOBALS['pe_routes'] = array();
	( new \Pandatask\Http\Rest\V1\TaskLifecycleRouteRegistrar( 'pandatask/v1', $permission_stub, new stdClass() ) )->register();
	$follow_up_methods = array();
	foreach ( $GLOBALS['pe_routes'] as $route ) {
		if ( '/tasks/(?P<id>\d+)/follow-ups' === $route['route'] ) {
			foreach ( (array) $route['args'] as $option ) {
				$follow_up_methods[ $option['methods'] ] = $option['permission_callback'][1] ?? null;
			}
		}
	}
	$assert( 'check_task_update_permission' === ( $follow_up_methods['POST'] ?? null ), 'POST follow-ups must require task update permission at the route.' );
	$assert( 'check_task_read_permission' === ( $follow_up_methods['GET'] ?? null ), 'GET follow-ups must keep task read permission at the route.' );

	// ---------------------------------------------------------------------
	// (b) Category creation needs board management, with an error that
	//     says who to ask.
	// ---------------------------------------------------------------------
	$GLOBALS['pe_user']                     = 9;
	$GLOBALS['pe_logged_in']                = true;
	$GLOBALS['pe_group_member'][12][9]      = true;
	$GLOBALS['pe_caps'][9]['edit_posts']    = true;
	$GLOBALS['pe_caps'][9]['edit_others_posts'] = false;
	$checker = new \Pandatask\Http\Rest\V1\PermissionChecker();

	if ( method_exists( $checker, 'check_category_create_permission' ) ) {
		$member_create = $checker->check_category_create_permission( new PermissionEdgesRequest( array( 'board_name' => 'group_12' ) ) );
		$message       = is_wp_error( $member_create ) ? $member_create->get_error_message() : '';
		$assert( is_wp_error( $member_create ) && 403 === $error_status( $member_create ), 'An ordinary member must not create categories (403).' );
		$assert( false !== strpos( $message, 'Only board managers can add categories.' ), 'The category refusal must say only board managers can add categories.' );
		$assert( false !== strpos( $message, 'Ask a board manager' ), 'The category refusal must say who to ask.' );

		$GLOBALS['pe_group_admin'][12][9] = true; // Same person, now a group manager.
		$assert( true === $checker->check_category_create_permission( new PermissionEdgesRequest( array( 'board_name' => 'group_12' ) ) ), 'A board manager must create categories.' );
		unset( $GLOBALS['pe_group_admin'][12][9] );

		$assert( true === $checker->check_category_create_permission( new PermissionEdgesRequest( array( 'board_name' => 'user_9' ) ) ), 'The owner of a personal board must create categories on it.' );
		$private_create = $checker->check_category_create_permission( new PermissionEdgesRequest( array( 'board_name' => 'user_8' ) ) );
		$assert(
			is_wp_error( $private_create ) && 'Private board.' === $private_create->get_error_message(),
			'Someone else’s personal board must keep the private-board refusal, not the manager message.'
		);

		$custom_create = $checker->check_category_create_permission( new PermissionEdgesRequest( array( 'board_name' => 'project_alpha' ) ) );
		$assert( is_wp_error( $custom_create ) && 403 === $error_status( $custom_create ), 'A non-manager must not create categories on a custom board.' );

		$missing_board = $checker->check_category_create_permission( new PermissionEdgesRequest( array() ) );
		$assert( is_wp_error( $missing_board ) && 400 === $error_status( $missing_board ), 'Category creation without a board must return 400.' );
	} else {
		$failures[] = 'PermissionChecker must provide check_category_create_permission.';
	}

	$schema_stub = new class() {
		public function __call( $name, $arguments ) {
			unset( $name, $arguments );
			return array( 'name' => array(), 'comment_text' => array() );
		}
	};
	$checker_stub = new class() {
		public function __call( $name, $arguments ) { unset( $name, $arguments ); return true; }
	};
	$GLOBALS['pe_routes'] = array();
	( new \Pandatask\Http\Rest\V1\RouteRegistrar(
		'pandatask/v1',
		$checker_stub,
		new stdClass(),
		new stdClass(),
		new stdClass(),
		new stdClass(),
		new stdClass(),
		new stdClass(),
		new stdClass(),
		$schema_stub
	) )->register();
	$category_post_permission = null;
	foreach ( $GLOBALS['pe_routes'] as $route ) {
		if ( '/boards/(?P<board_name>[\w-]+)/categories' === $route['route'] ) {
			foreach ( (array) $route['args'] as $option ) {
				if ( 'POST' === ( $option['methods'] ?? null ) ) {
					$category_post_permission = $option['permission_callback'][1] ?? null;
				}
			}
		}
	}
	$assert( 'check_category_create_permission' === $category_post_permission, 'POST categories must require board management at the route.' );

	// The calendar download is served raw through rest_pre_serve_request.
	$calendar_filter = null;
	foreach ( $GLOBALS['pe_filters'] ?? array() as $filter ) {
		if ( 'rest_pre_serve_request' === $filter['hook'] ) {
			$calendar_filter = $filter;
		}
	}
	$assert(
		null !== $calendar_filter
		&& 'serve_task_calendar' === ( $calendar_filter['callback'][1] ?? null )
		&& 10 === $calendar_filter['priority']
		&& 4 === $calendar_filter['accepted_args'],
		'Route registration must hook the raw calendar serving callback.'
	);

	// ---------------------------------------------------------------------
	// E-23: admin batch cap and generic failure text.
	// ---------------------------------------------------------------------
	$task_batch_stub = new class() {
		public $calls = 0;
		public function create_task_from_batch( $board_name, $data ) {
			unset( $board_name, $data );
			$this->calls++;
			return array( 'message' => 'Success.', 'id' => 5 );
		}
	};
	$category_batch_stub = new class() {
		public function create_category_from_batch( $board_name, $data ) {
			unset( $board_name, $data );
			throw new Exception( 'SQLSTATE[HY000] secret database detail' );
		}
	};
	$batch_handler = new \Pandatask\Http\Rest\V1\BatchActionHandler( $task_batch_stub, new stdClass(), $category_batch_stub, new stdClass() );

	$assert(
		defined( '\Pandatask\Http\Rest\V1\BatchActionHandler::MAX_BATCH_ACTIONS' ) && 100 === \Pandatask\Http\Rest\V1\BatchActionHandler::MAX_BATCH_ACTIONS,
		'The batch handler must state a 100-action cap.'
	);

	$too_many = $batch_handler->batch_process_actions(
		new PermissionEdgesRequest( array( 'actions' => array_fill( 0, 101, array( 'action' => 'create_task', 'board_name' => 'group_12', 'data' => array( 'name' => 'T' ) ) ) ) )
	);
	$assert( is_wp_error( $too_many ) && 422 === $error_status( $too_many ), 'The 101st batch action must be refused with 422.' );
	$assert(
		is_wp_error( $too_many ) && 'pandatask_batch_too_large' === $too_many->get_error_code(),
		'The batch cap refusal must use the pandatask_batch_too_large code.'
	);
	$assert( 0 === $task_batch_stub->calls, 'A refused oversized batch must not run any action.' );

	$at_cap = $batch_handler->batch_process_actions(
		new PermissionEdgesRequest( array( 'actions' => array_fill( 0, 100, array( 'action' => 'create_task', 'board_name' => 'group_12', 'data' => array( 'name' => 'T' ) ) ) ) )
	);
	$assert(
		$at_cap instanceof WP_REST_Response && 100 === count( $at_cap->get_data()['results'] ?? array() ),
		'A batch at the cap must still run.'
	);

	$failed = $batch_handler->batch_process_actions(
		new PermissionEdgesRequest( array( 'actions' => array( array( 'action' => 'create_category', 'board_name' => 'group_12', 'data' => array( 'name' => 'X' ) ) ) ) )
	);
	$failed_data   = $failed instanceof WP_REST_Response ? $failed->get_data() : array();
	$failed_result = $failed_data['results'][0] ?? array();
	$assert( false === ( $failed_result['success'] ?? true ), 'A throwing batch action must be reported as a failure.' );
	$assert( 'The action could not be completed.' === ( $failed_result['message'] ?? null ), 'A failed batch action must return generic text, never the exception message.' );
	$assert( false === strpos( (string) ( $failed_result['message'] ?? '' ), 'SQLSTATE' ), 'Batch failure text must not leak internal exception detail.' );

	// ---------------------------------------------------------------------
	// E-17: public bug submission budgets (atomic counter, logged-in too).
	// ---------------------------------------------------------------------
	$bug_policy = new \Pandatask\Application\Security\PublicBugSubmissionPolicy();
	$consume    = static function () use ( $bug_policy ) {
		return method_exists( $bug_policy, 'consume_submission_budget' )
			? $bug_policy->consume_submission_budget()
			: $bug_policy->consumeAnonymousSubmissionBudget();
	};

	$GLOBALS['pe_options']     = array();
	$GLOBALS['pe_notoptions']  = array();
	$GLOBALS['pe_cache']       = array();
	$GLOBALS['pe_ext_cache']   = false;
	$GLOBALS['pe_filters']    = array();
	$GLOBALS['pe_logged_in']  = false;
	$_SERVER['REMOTE_ADDR']   = '198.51.100.1';
	$assert( ! function_exists( 'add_transient' ), 'WordPress has no add_transient(); the bug counter must not depend on it.' );
	for ( $i = 0; $i < 5; $i++ ) {
		$assert( true === $consume(), 'Anonymous bug submissions within the budget should be accepted.' );
	}
	$over = $consume();
	$assert( is_wp_error( $over ) && 429 === $error_status( $over ), 'The sixth anonymous bug submission in the window must be refused with 429.' );
	$assert( is_wp_error( $over ) && 600 === (int) ( $over->get_error_data()['retry_after'] ?? 0 ), 'The anonymous refusal must carry the 600-second retry window.' );

	// Once the window expires, the stale counter row must reset instead
	// of keeping the submitter locked out.
	foreach ( array_keys( $GLOBALS['pe_options'] ) as $option_row ) {
		if ( 0 === strpos( $option_row, '_transient_timeout_' ) ) {
			$GLOBALS['pe_options'][ $option_row ] = time() - 1;
		}
	}
	$assert( true === $consume(), 'An expired anonymous window must reset the bug counter.' );

	// Concurrent creator: the counter row already exists with value 3
	// (another request created it), but this request's cached view
	// says it is missing (the notoptions cache). Creation must fail
	// atomically on the existing row and the count must continue from
	// 3, not reset to 1 the way add_option's upsert would.
	$GLOBALS['pe_options']     = array();
	$GLOBALS['pe_notoptions']  = array();
	$GLOBALS['pe_cache']       = array();
	$GLOBALS['pe_ext_cache']   = false;
	$GLOBALS['pe_filters']     = array();
	$GLOBALS['pe_logged_in']   = false;
	$_SERVER['REMOTE_ADDR']    = '198.51.100.9';
	$seed_key                  = 'pandatask_public_bug_' . hash_hmac( 'sha256', '198.51.100.9', wp_salt( 'auth' ) );
	$GLOBALS['pe_options'][ '_transient_' . $seed_key ]          = 3;
	$GLOBALS['pe_options'][ '_transient_timeout_' . $seed_key ]  = time() + 600;
	$GLOBALS['pe_notoptions'][ '_transient_' . $seed_key ]       = true;
	$assert( true === $consume(), 'A submission against a concurrent creator row of 3 must count 4 and be accepted.' );
	$assert( true === $consume(), 'The next submission must count 5 and still be accepted.' );
	$assert( is_wp_error( $consume() ), 'The third submission must count 6 and be refused, proving the row was not reset to 1.' );

	// Concurrent-style burst: every reader sees a stale count of 4, so a
	// read-modify-write counter would wrongly accept all twenty.
	$GLOBALS['pe_options']     = array();
	$GLOBALS['pe_notoptions']  = array();
	$GLOBALS['pe_cache']       = array();
	$GLOBALS['pe_ext_cache']   = false;
	$_SERVER['REMOTE_ADDR']    = '198.51.100.2';
	$GLOBALS['pe_stale_reads'] = true;
	$accepted                  = 0;
	for ( $i = 0; $i < 20; $i++ ) {
		if ( true === $consume() ) {
			$accepted++;
		}
	}
	$GLOBALS['pe_stale_reads'] = false;
	$assert( 5 === $accepted, 'Twenty concurrent-style anonymous submissions against a stale read must accept exactly the budget of five.' );

	// Logged-in submitters get their own budget, keyed by account.
	$GLOBALS['pe_options']     = array();
	$GLOBALS['pe_notoptions']  = array();
	$GLOBALS['pe_cache']       = array();
	$GLOBALS['pe_ext_cache']   = false;
	$GLOBALS['pe_logged_in']  = true;
	$GLOBALS['pe_user']       = 7;
	$accepted                 = 0;
	for ( $i = 0; $i < 21; $i++ ) {
		if ( true === $consume() ) {
			$accepted++;
		}
	}
	$assert( 20 === $accepted, 'A logged-in submitter must be limited to twenty bug reports per window.' );
	$GLOBALS['pe_user'] = 8;
	$assert( true === $consume(), 'A different logged-in account must have its own bug submission budget.' );

	// Both budgets are filterable.
	$GLOBALS['pe_options']     = array();
	$GLOBALS['pe_notoptions']  = array();
	$GLOBALS['pe_cache']       = array();
	$GLOBALS['pe_ext_cache']   = false;
	$GLOBALS['pe_filters']    = array(
		'pandatask_public_bug_rate_limit'             => 2,
		'pandatask_public_bug_logged_in_rate_limit'   => 3,
	);
	$GLOBALS['pe_logged_in'] = false;
	$_SERVER['REMOTE_ADDR']  = '198.51.100.3';
	$assert( true === $consume() && true === $consume() && is_wp_error( $consume() ), 'The anonymous bug budget must honour the pandatask_public_bug_rate_limit filter.' );
	$GLOBALS['pe_logged_in'] = true;
	$GLOBALS['pe_user']      = 9;
	$assert(
		true === $consume() && true === $consume() && true === $consume() && is_wp_error( $consume() ),
		'The logged-in bug budget must honour the pandatask_public_bug_logged_in_rate_limit filter.'
	);

	// With a persistent object cache, transients never reach wp_options:
	// the counter must be created and incremented in the cache instead.
	$GLOBALS['pe_options']     = array();
	$GLOBALS['pe_notoptions']  = array();
	$GLOBALS['pe_cache']       = array();
	$GLOBALS['pe_ext_cache']   = true;
	$GLOBALS['pe_filters']     = array();
	$GLOBALS['pe_logged_in']   = false;
	$_SERVER['REMOTE_ADDR']    = '198.51.100.4';
	for ( $i = 0; $i < 5; $i++ ) {
		$assert( true === $consume(), 'Anonymous bug submissions within the budget should be accepted on a persistent-object-cache site.' );
	}
	$cached_over = $consume();
	$assert( is_wp_error( $cached_over ) && 429 === $error_status( $cached_over ), 'The sixth cached anonymous bug submission in the window must be refused with 429.' );
	$option_counter_rows = array_filter(
		array_keys( $GLOBALS['pe_options'] ),
		static function ( $option_row ) {
			return 0 === strpos( $option_row, '_transient_' );
		}
	);
	$assert( array() === $option_counter_rows, 'On a persistent-object-cache site the bug counter must not write transient option rows.' );
	$GLOBALS['pe_ext_cache'] = false;

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "PASS permission edges: follow-up update rule, category management, batch cap and generic text, atomic bug budgets\n";
}
