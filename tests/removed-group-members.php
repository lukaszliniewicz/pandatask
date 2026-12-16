<?php
/**
 * D24 / P04-05: a member who leaves, is removed from or is banned from a
 * group loses access to its board through every route and MCP path, while
 * history stays, admins get one notice about open assigned tasks and the
 * task people field marks people who are no longer group members.
 *
 * Run with: php tests/removed-group-members.php
 */

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__ ) . '/' );
	}
	if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
		define( 'MINUTE_IN_SECONDS', 60 );
	}
	if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
		define( 'HOUR_IN_SECONDS', 3600 );
	}
	if ( ! defined( 'DAY_IN_SECONDS' ) ) {
		define( 'DAY_IN_SECONDS', 86400 );
	}
	if ( ! defined( 'YEAR_IN_SECONDS' ) ) {
		define( 'YEAR_IN_SECONDS', 31536000 );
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
		private $headers = array();

		public function __construct( $data = null, $status = 200 ) {
			$this->data   = $data;
			$this->status = $status;
		}

		public function get_data() { return $this->data; }
		public function get_status() { return $this->status; }
		public function get_headers() { return $this->headers; }
		public function header( $name, $value ) { $this->headers[ $name ] = $value; }
	}

	class WP_REST_Server {
		const READABLE  = 'GET';
		const CREATABLE = 'POST';
		const EDITABLE  = 'POST, PUT, PATCH';
		const DELETABLE = 'DELETE';
	}

	class WP_REST_Request implements ArrayAccess {
		private $method;
		private $route;
		private $url = array();
		private $query = array();
		private $body = array();
		private $json = array();

		public function __construct( $method = 'GET', $route = '' ) {
			$this->method = $method;
			$this->route  = $route;
		}

		public function get_method() { return $this->method; }
		public function get_route() { return $this->route; }
		public function get_url_params() { return $this->url; }
		public function set_url_params( $params ) { $this->url = (array) $params; }
		public function get_query_params() { return $this->query; }
		public function set_query_params( $params ) { $this->query = (array) $params; }
		public function get_body_params() { return $this->body; }
		public function set_body_params( $params ) { $this->body = (array) $params; }
		public function get_json_params() { return $this->json; }
		public function set_json_params( $params ) { $this->json = (array) $params; }
		public function get_params() { return array_merge( $this->url, $this->query, $this->body, $this->json ); }
		public function get_param( $key ) { return $this->query[ $key ] ?? $this->body[ $key ] ?? $this->json[ $key ] ?? $this->url[ $key ] ?? null; }
		public function set_param( $key, $value ) { $this->url[ $key ] = $value; }
		public function offsetExists( $offset ): bool { return null !== $this->get_param( $offset ); }
		public function offsetGet( $offset ): mixed { return $this->get_param( $offset ); }
		public function offsetSet( $offset, $value ): void { $this->query[ $offset ] = $value; }
		public function offsetUnset( $offset ): void { unset( $this->query[ $offset ] ); }
	}

	class BP_Notifications_Notification {}

	$GLOBALS['q27_members']      = array();
	$GLOBALS['q27_caps']         = array( 7 => array(), 8 => array(), 9 => array(), 1 => array( 'manage_options' => true ) );
	$GLOBALS['q27_transients']   = array();
	$GLOBALS['q27_actions']      = array();
	$GLOBALS['q27_routes']       = array();
	$GLOBALS['q27_mail']         = array();
	$GLOBALS['q27_bp_notifications'] = array();
	$GLOBALS['q27_bp_meta']      = array();
	$GLOBALS['q27_users']        = array(
		1 => (object) array( 'ID' => 1, 'display_name' => 'Admin One', 'user_email' => 'one@example.test' ),
		7 => (object) array( 'ID' => 7, 'display_name' => 'Member Seven', 'user_email' => 'seven@example.test' ),
		8 => (object) array( 'ID' => 8, 'display_name' => 'Admin Eight', 'user_email' => 'eight@example.test' ),
		9 => (object) array( 'ID' => 9, 'display_name' => 'Admin Nine', 'user_email' => 'nine@example.test' ),
	);
	$GLOBALS['q27_groups']       = array(
		12 => (object) array( 'id' => 12, 'name' => 'Test group', 'slug' => 'test-group' ),
		13 => (object) array( 'id' => 13, 'name' => 'Other group', 'slug' => 'other-group' ),
	);
	$GLOBALS['q27_group_admins'] = array( 12 => array( 8, 9 ), 13 => array( 8 ) );
	$GLOBALS['q27_notice_repo']  = null;

	function __( $text, $domain = null ) { unset( $domain ); return $text; }
	function _n( $singular, $plural, $number, $domain = null ) { unset( $domain ); return 1 === (int) $number ? $singular : $plural; }
	function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
	function esc_html__( $text, $domain = null ) { return esc_html( __( $text, $domain ) ); }
	function esc_html_e( $text, $domain = null ) { echo esc_html__( $text, $domain ); }
	function esc_attr( $value ) { return esc_html( $value ); }
	function esc_attr__( $text, $domain = null ) { return esc_html__( $text, $domain ); }
	function esc_attr_e( $text, $domain = null ) { echo esc_html__( $text, $domain ); }
	function esc_url( $value ) { return (string) $value; }
	function absint( $value ) { return abs( (int) $value ); }
	function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ) ); }
	function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
	function sanitize_textarea_field( $value ) { return trim( strip_tags( (string) $value ) ); }
	function wp_strip_all_tags( $value ) { return strip_tags( (string) $value ); }
	function wp_unslash( $value ) { return $value; }
	function wp_kses_post( $value ) { return (string) $value; }
	function wp_trim_words( $text, $limit = 55, $more = null ) {
		$words = preg_split( '/\s+/', trim( (string) $text ) );
		if ( count( $words ) <= $limit ) {
			return trim( (string) $text );
		}
		return implode( ' ', array_slice( $words, 0, $limit ) ) . ( null === $more ? '&hellip;' : $more );
	}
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
	function get_userdata( $user_id ) { return $GLOBALS['q27_users'][ (int) $user_id ] ?? false; }
	function get_avatar_url( $user_id, $args = array() ) { unset( $args ); return 'https://example.test/avatar/' . (int) $user_id; }
	function cache_users( $user_ids ) { unset( $user_ids ); return true; }
	function user_can( $user_id, $capability ) { return ! empty( $GLOBALS['q27_caps'][ (int) $user_id ][ $capability ] ); }
	function current_user_can( $capability ) { return user_can( get_current_user_id(), $capability ); }
	function groups_is_user_member( $user_id, $group_id ) { return ! empty( $GLOBALS['q27_members'][ (int) $group_id ][ (int) $user_id ] ); }
	function groups_is_user_admin( $user_id, $group_id ) { unset( $user_id, $group_id ); return false; }
	function groups_is_user_mod( $user_id, $group_id ) { unset( $user_id, $group_id ); return false; }
	function groups_get_group( $group_id ) { return $GLOBALS['q27_groups'][ (int) $group_id ] ?? null; }
	function groups_get_group_admins( $group_id ) {
		$ids = $GLOBALS['q27_group_admins'][ (int) $group_id ] ?? array();
		return array_map( static function ( $id ) { return (object) array( 'user_id' => (int) $id, 'date_modified' => '2026-01-01 00:00:00' ); }, $ids );
	}
	function buddypress() { return (object) array(); }
	function bp_is_active( $component ) { return in_array( $component, array( 'groups', 'notifications' ), true ); }
	function bp_get_group_url( $group ) { return 'https://example.test/groups/' . $group->slug; }
	function bp_core_current_time() { return '2026-01-01 00:00:00'; }
	function bp_notifications_add_notification( $args ) {
		$GLOBALS['q27_bp_notifications'][] = $args;
		return count( $GLOBALS['q27_bp_notifications'] );
	}
	function bp_notifications_update_meta( $notification_id, $key, $value ) {
		$GLOBALS['q27_bp_meta'][ (int) $notification_id ][ $key ] = $value;
		return true;
	}
	function bp_notifications_get_meta( $notification_id, $key, $single = true ) {
		unset( $single );
		return $GLOBALS['q27_bp_meta'][ (int) $notification_id ][ $key ] ?? '';
	}
	function get_transient( $key ) {
		if ( 'pandat69_task_v2_41' === $key && isset( $GLOBALS['q27_cached_task'] ) ) {
			return $GLOBALS['q27_cached_task'];
		}
		return $GLOBALS['q27_transients'][ $key ] ?? false;
	}
	function set_transient( $key, $value, $expiration = 0 ) { unset( $expiration ); $GLOBALS['q27_transients'][ $key ] = $value; return true; }
	function delete_transient( $key ) { unset( $GLOBALS['q27_transients'][ $key ] ); return true; }
	function get_option( $name, $default = false ) {
		if ( 'admin_email' === $name ) {
			return 'admin@example.test';
		}
		return $GLOBALS['q27_transients']['option:' . $name] ?? $default;
	}
	function update_option( $name, $value, $autoload = null ) { unset( $autoload ); $GLOBALS['q27_transients']['option:' . $name] = $value; return true; }
	function delete_option( $name ) { unset( $GLOBALS['q27_transients']['option:' . $name] ); return true; }
	function get_bloginfo( $field ) { unset( $field ); return 'Pandatask Test'; }
	function home_url() { return 'https://example.test'; }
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
	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['q27_actions'][] = array( 'hook' => $hook, 'callback' => $callback, 'priority' => $priority, 'args' => $accepted_args );
		return true;
	}
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		unset( $hook, $callback, $priority, $accepted_args );
		return true;
	}
	function register_rest_route( $namespace, $route, $args ) {
		$entries = isset( $args['callback'] ) ? array( $args ) : (array) $args;
		foreach ( $entries as $entry ) {
			if ( is_array( $entry ) ) {
				$GLOBALS['q27_routes'][ $namespace ][ $route ][] = $entry;
			}
		}
		return true;
	}
	function wp_mail( $to, $subject, $message, $headers = array() ) {
		$GLOBALS['q27_mail'][] = compact( 'to', 'subject', 'message', 'headers' );
		return true;
	}
	function wp_create_nonce( $action ) { unset( $action ); return 'nonce'; }
	function rest_sanitize_boolean( $value ) { return filter_var( $value, FILTER_VALIDATE_BOOLEAN ); }
	function current_time( $type ) { unset( $type ); return '2026-01-25'; }
	function wp_timezone() { return new DateTimeZone( 'UTC' ); }
	function wp_date( $format ) { return gmdate( (string) $format ); }
	function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' ); }
	function wp_salt( $scheme = '' ) { unset( $scheme ); return 'q27-salt'; }

	$GLOBALS['wpdb'] = new class {
		public $prefix = 'wp_';
		public $posts = 'wp_posts';
		public function prepare( $query, ...$args ) { unset( $args ); return (string) $query; }
		public function delete( $table, $where, $format = null ) { unset( $table, $where, $format ); return 1; }
		public function get_var( $query ) { unset( $query ); return 0; }
		public function get_results( $query ) { unset( $query ); return array(); }
		public function esc_like( $value ) { return $value; }
	};

	require_once dirname( __DIR__ ) . '/vendor/autoload.php';

	use Pandatask\Application\Notification\GroupMemberTaskNoticeService;
	use Pandatask\Application\Security\BoardAccessPolicy;
	use Pandatask\Application\Security\CommentAccessPolicy;
	use Pandatask\Application\Security\InboxAccessPolicy;
	use Pandatask\Application\Security\TaskAccessPolicy;
	use Pandatask\Application\Security\TaskPrivateNoteAccessPolicy;
	use Pandatask\Application\Task\TaskPrivateNoteService;
	use Pandatask\Application\Task\TaskService;
	use Pandatask\Infrastructure\Notifications\BuddyPressNotifier;
	use Pandatask\Infrastructure\Media\ProtectedAttachmentService;
	use Pandatask\Infrastructure\Persistence\TaskAssignmentHydrator;
	use Pandatask\Http\Rest\V1\PermissionChecker;
	use Pandatask\Http\Rest\V1\RouteRegistrar;
	use Pandatask\Http\Rest\V1\TaskLifecycleRouteRegistrar;
	use Pandatask\Http\Rest\V1\TaskPrivateNoteRouteRegistrar;
	use Pandatask\Http\Rest\V1\WorkRouteRegistrar;
	use Pandatask\Mcp\Config;
	use Pandatask\Mcp\DirectTools;
	use Pandatask\Mcp\RestClient;

	final class Q27TaskReader implements \Pandatask\Application\Task\TaskAuthorizationReader {
		public $tasks = array();

		public function __construct( array $tasks ) {
			$this->tasks = $tasks;
		}

		public function getTaskForAuthorization( $task_id ) {
			return $this->tasks[ (int) $task_id ] ?? null;
		}
	}

	final class Q27NoticeTaskRepository {
		public $tasks = array();
		public $total = 0;
		public $calls = array();

		public function findOpenAssignedTasksOnBoard( $board_name, $user_id, $limit = 20 ) {
			$this->calls[] = array( 'find', $board_name, (int) $user_id, (int) $limit );
			return array_slice( $this->tasks, 0, max( 0, (int) $limit ) );
		}

		public function countOpenAssignedTasksOnBoard( $board_name, $user_id ) {
			$this->calls[] = array( 'count', $board_name, (int) $user_id );
			return (int) $this->total;
		}
	}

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
	$task_record = static function ( $id, $board, $creator, $assigned, $supervisors = array() ) {
		return (object) array(
			'id'                  => (int) $id,
			'name'                => 'Task ' . $id,
			'board_name'          => $board,
			'creator_id'          => (int) $creator,
			'assigned_user_ids'   => array_map( 'intval', (array) $assigned ),
			'supervisor_user_ids' => array_map( 'intval', (array) $supervisors ),
			'inbox_state'         => null,
			'follow_up_of_task_id' => null,
			'status'              => 'in-progress',
		);
	};

	// User 7 is creator, assignee and supervisor on the group task.
	$tasks = array(
		41 => $task_record( 41, 'group_12', 7, array( 7 ), array( 7 ) ),
		42 => $task_record( 42, 'user_7', 8, array( 7 ), array( 7 ) ),
		43 => $task_record( 43, 'standard', 8, array( 7 ), array( 7 ) ),
		44 => $task_record( 44, 'group_12', 8, array( 8 ), array( 8 ) ),
	);
	$reader = new Q27TaskReader( $tasks );
	$board_policy = new BoardAccessPolicy();
	$inbox_policy = new InboxAccessPolicy( new class { public function roleFor( $owner, $user ) { unset( $owner, $user ); return null; } } );
	$task_policy = new TaskAccessPolicy( $reader, $board_policy, $inbox_policy );

	$GLOBALS['q27_members'][12][7] = true;
	$GLOBALS['q27_members'][13][7] = true;
	$assert( true === $task_policy->canReadTask( 41, 7 ), 'A member who is creator, assignee and supervisor can read the group task.' );
	$assert( true === $task_policy->canUpdateTask( 41, 7 ), 'A member can update the group task.' );
	$assert( true === $task_policy->canDeleteTask( 41, 7 ), 'A member can delete the group task.' );
	$assert( true === $task_policy->canManageTaskRoles( 41, 7 ), 'A member can manage task roles.' );

	unset( $GLOBALS['q27_members'][12][7] );
	$assert( 403 === $status( $task_policy->canReadTask( 41, 7 ) ), 'After leaving, a former creator/assignee/supervisor must not read the group task (403).' );
	$assert( 403 === $status( $task_policy->canUpdateTask( 41, 7 ) ), 'After leaving, a former participant must not update the group task (403).' );
	$assert( 403 === $status( $task_policy->canDeleteTask( 41, 7 ) ), 'After leaving, a former participant must not delete the group task (403).' );
	$assert( 403 === $status( $task_policy->canManageTaskRoles( 41, 7 ) ), 'After leaving, a former participant must not manage task roles (403).' );
	$assert( true === $task_policy->canReadTask( 42, 7 ), 'A personal board direct participant keeps access after leaving a group.' );
	$assert( true === $task_policy->canUpdateTask( 42, 7 ), 'A personal board direct participant keeps update access after leaving a group.' );
	$assert( true === $task_policy->canReadTask( 43, 7 ), 'A standard board direct participant keeps access after leaving a group.' );
	$assert( true === $task_policy->canUpdateTask( 43, 7 ), 'A standard board direct participant keeps update access after leaving a group.' );
	$assert( true === $task_policy->canReadTask( 41, 1 ), 'A site administrator keeps access to the group task.' );
	$assert( true === $task_policy->canUpdateTask( 41, 1 ), 'A site administrator keeps update access to the group task.' );
	$assert( true === $task_policy->canDeleteTask( 41, 1 ), 'A site administrator keeps delete access to the group task.' );
	$assert( true === $task_policy->canManageTaskRoles( 41, 1 ), 'A site administrator keeps task-role access.' );
	$GLOBALS['q27_members'][12][7] = true;
	$assert( true === $task_policy->canReadTask( 41, 7 ), 'Rejoining restores read access without another step.' );
	$assert( true === $task_policy->canUpdateTask( 41, 7 ), 'Rejoining restores update access without another step.' );
	$assert( true === $task_policy->canDeleteTask( 41, 7 ), 'Rejoining restores delete access without another step.' );
	$assert( true === $task_policy->canManageTaskRoles( 41, 7 ), 'Rejoining restores task-role access without another step.' );
	unset( $GLOBALS['q27_members'][12][7] );

	// ---------------------------------------------------------------------
	// Route-level permission callbacks registered by the real registrars.
	// ---------------------------------------------------------------------
	$comment_service = new class {
		public function getComment( $comment_id ) {
			return 17 === (int) $comment_id ? (object) array( 'id' => 17, 'task_id' => 41, 'user_id' => 7 ) : null;
		}
		public function canUserManageComment( $comment ) { unset( $comment ); return true; }
	};
	$permissions = new PermissionChecker();
	$set_private = static function ( $object, $property, $value ) {
		$reflection = new ReflectionProperty( get_class( $object ), $property );
		$reflection->setAccessible( true );
		$reflection->setValue( $object, $value );
	};
	$set_private( $permissions, 'task_access_policy', $task_policy );
	$set_private( $permissions, 'comment_access_policy', new CommentAccessPolicy( $comment_service, $task_policy ) );
	$set_private( $permissions, 'board_access_policy', $board_policy );

	$schema_stub = new class {
		public function __call( $name, $arguments ) { unset( $name, $arguments ); return array( 'name' => array(), 'comment_text' => array() ); }
	};
	$GLOBALS['q27_routes'] = array();
	( new RouteRegistrar( 'pandatask/v1', $permissions, new stdClass(), new stdClass(), new stdClass(), new stdClass(), new stdClass(), new stdClass(), new stdClass(), $schema_stub ) )->register();
	( new TaskLifecycleRouteRegistrar( 'pandatask/v1', $permissions, new stdClass() ) )->register();
	$private_note_repo = new class {
		public function findNoteByTaskId( $task_id ) { unset( $task_id ); return null; }
	};
	$private_note_task_repo = new class( $tasks ) {
		private $tasks;
		public function __construct( $tasks ) { $this->tasks = $tasks; }
		public function findAccessRecordById( $task_id ) { return $this->tasks[ (int) $task_id ] ?? null; }
	};
	$private_note_policy = new TaskPrivateNoteAccessPolicy( $task_policy, new stdClass(), $private_note_task_repo );
	$private_note_service = new TaskPrivateNoteService( $private_note_repo, $private_note_policy, new stdClass() );
	( new TaskPrivateNoteRouteRegistrar( 'pandatask/v1', $private_note_service, $private_note_policy ) )->register();
	( new WorkRouteRegistrar(
		'pandatask/v1',
		$permissions,
		new stdClass(),
		new class { public function canManageEntry( $id, $user_id ) { unset( $id, $user_id ); return true; } },
		new class { public function workLogEnabled() { return true; } },
		new class { public function canManageOwnSharing() { return true; } },
		new stdClass()
	) )->register();

	$route_permission = static function ( $route, $method ) {
		foreach ( $GLOBALS['q27_routes']['pandatask/v1'][ $route ] ?? array() as $entry ) {
			$methods = $entry['methods'] ?? '';
			$methods = is_array( $methods ) ? implode( ',', $methods ) : (string) $methods;
			if ( false !== strpos( $methods, $method ) ) {
				return $entry['permission_callback'] ?? null;
			}
		}
		return null;
	};
	$check_route = static function ( $route, $method, array $params ) use ( $route_permission ) {
		$callback = $route_permission( $route, $method );
		if ( ! is_callable( $callback ) ) {
			return 0;
		}
		$request = new WP_REST_Request( $method, '/pandatask/v1/route-check' );
		$request->set_url_params( $params );
		return $callback( $request );
	};

	$route_checks = array(
		'task read'      => array( '/tasks/(?P<id>\d+)', 'GET', array( 'id' => 41 ) ),
		'task update'    => array( '/tasks/(?P<id>\d+)', 'PATCH', array( 'id' => 41 ) ),
		'task delete'    => array( '/tasks/(?P<id>\d+)', 'DELETE', array( 'id' => 41 ) ),
		'comment create' => array( '/tasks/(?P<task_id>\d+)/comments', 'POST', array( 'task_id' => 41 ) ),
		'comment edit'   => array( '/comments/(?P<id>\d+)', 'PATCH', array( 'id' => 17 ) ),
		'time resolve'   => array( '/tasks/(?P<id>\d+)/time-resolution', 'POST', array( 'id' => 41 ) ),
		'task work'      => array( '/tasks/(?P<id>\d+)/work', 'GET', array( 'id' => 41 ) ),
		'complete'       => array( '/tasks/(?P<id>\d+)/complete', 'POST', array( 'id' => 41 ) ),
		'follow-up list' => array( '/tasks/(?P<id>\d+)/follow-ups', 'GET', array( 'id' => 41 ) ),
		'follow-up new'  => array( '/tasks/(?P<id>\d+)/follow-ups', 'POST', array( 'id' => 41 ) ),
		'private note'   => array( '/tasks/(?P<id>\d+)/private-note', 'GET', array( 'id' => 41 ) ),
		'private update' => array( '/tasks/(?P<id>\d+)/private-note', 'PATCH', array( 'id' => 41 ) ),
	);
	foreach ( $route_checks as $label => $check ) {
		$GLOBALS['q27_members'][12][7] = true;
		$allowed = $check_route( $check[0], $check[1], $check[2] );
		$assert( 200 === $status( $allowed ), 'Before leaving, route "' . $label . '" must allow the participant; got ' . $status( $allowed ) . '.' );
		unset( $GLOBALS['q27_members'][12][7] );
		$refused = $check_route( $check[0], $check[1], $check[2] );
		$assert( 403 === $status( $refused ), 'After leaving, route "' . $label . '" must refuse with 403; got ' . $status( $refused ) . '.' );
		$GLOBALS['q27_members'][12][7] = true;
		$restored = $check_route( $check[0], $check[1], $check[2] );
		$assert( 200 === $status( $restored ), 'After rejoining, route "' . $label . '" must allow again; got ' . $status( $restored ) . '.' );
	}
	unset( $GLOBALS['q27_members'][12][7] );

	// ---------------------------------------------------------------------
	// Protected attachment access uses the same group-membership gate.
	// ---------------------------------------------------------------------
	$attachment_task = (object) array(
		'id'                  => 41,
		'board_name'          => 'group_12',
		'creator_id'          => 7,
		'assigned_user_ids'   => array( 7 ),
		'supervisor_user_ids' => array( 7 ),
	);
	$viewer_can_access = new ReflectionMethod( ProtectedAttachmentService::class, 'viewerCanAccess' );
	$viewer_can_access->setAccessible( true );
	$assert( false === $viewer_can_access->invoke( null, $attachment_task, 7 ), 'A former member must not receive a signed protected-attachment URL.' );
	$GLOBALS['q27_members'][12][7] = true;
	$assert( true === $viewer_can_access->invoke( null, $attachment_task, 7 ), 'Rejoining must restore protected-attachment access.' );
	unset( $GLOBALS['q27_members'][12][7] );

	// ---------------------------------------------------------------------
	// MCP task_get and task_list reach REST and are refused after leaving.
	// ---------------------------------------------------------------------
	function rest_do_request( $request ) {
		$route = $request->get_route();
		if ( preg_match( '#^/pandatask/v1/tasks/(\d+)$#', $route, $match ) ) {
			$request->set_url_params( array( 'id' => $match[1] ) );
			$permission = null;
			foreach ( $GLOBALS['q27_routes']['pandatask/v1']['/tasks/(?P<id>\d+)'] ?? array() as $entry ) {
				$methods = is_array( $entry['methods'] ?? '' ) ? implode( ',', $entry['methods'] ) : (string) ( $entry['methods'] ?? '' );
				if ( false !== strpos( $methods, 'GET' ) ) {
					$permission = $entry['permission_callback'] ?? null;
					break;
				}
			}
			if ( is_callable( $permission ) ) {
				$result = $permission( $request );
				if ( is_wp_error( $result ) ) {
					$data = $result->get_error_data();
					return new WP_REST_Response( array( 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ), (int) ( $data['status'] ?? 500 ) );
				}
			}
			return new WP_REST_Response( array( 'task' => array( 'id' => 41, 'name' => 'Task 41' ) ), 200 );
		}
		if ( preg_match( '#^/pandatask/v1/boards/([^/]+)/tasks$#', $route, $match ) ) {
			$request->set_url_params( array( 'board_name' => rawurldecode( $match[1] ) ) );
			$permission = null;
			foreach ( $GLOBALS['q27_routes']['pandatask/v1']['/boards/(?P<board_name>[\w-]+)/tasks'] ?? array() as $entry ) {
				$methods = is_array( $entry['methods'] ?? '' ) ? implode( ',', $entry['methods'] ) : (string) ( $entry['methods'] ?? '' );
				if ( false !== strpos( $methods, 'GET' ) ) {
					$permission = $entry['permission_callback'] ?? null;
					break;
				}
			}
			if ( is_callable( $permission ) ) {
				$result = $permission( $request );
				if ( is_wp_error( $result ) ) {
					$data = $result->get_error_data();
					return new WP_REST_Response( array( 'code' => $result->get_error_code(), 'message' => $result->get_error_message() ), (int) ( $data['status'] ?? 500 ) );
				}
			}
			return new WP_REST_Response( array( 'tasks' => array( array( 'id' => 41 ) ), 'pagination' => array( 'has_more' => false ) ), 200 );
		}
		return new WP_REST_Response( array( 'code' => 'not_found' ), 404 );
	}

	$mcp_config = new Config(
		array(
			'siteUrl'           => 'https://example.test',
			'apiBaseUrl'        => 'https://example.test/wp-json/pandatask/v1',
			'defaultDryRun'     => false,
			'maxCollectionItems' => 100,
		)
	);
	$mcp_tools = new DirectTools( new RestClient( $mcp_config ) );
	$GLOBALS['q27_members'][12][7] = true;
	$allowed_mcp = $mcp_tools->execute( 'task_get', array( 'task_id' => 41 ) );
	$assert( 41 === (int) ( $allowed_mcp['task']['id'] ?? 0 ), 'MCP task_get must return the task while the user is a member.' );
	$allowed_list = $mcp_tools->execute( 'task_list', array( 'board_name' => 'group_12' ) );
	$assert( 1 === count( $allowed_list['tasks'] ?? array() ), 'MCP task_list must list the board while the user is a member.' );
	unset( $GLOBALS['q27_members'][12][7] );
	foreach ( array( 'task_get' => array( 'task_id' => 41 ), 'task_list' => array( 'board_name' => 'group_12' ) ) as $tool => $input ) {
		$refused_mcp = null;
		try {
			$mcp_tools->execute( $tool, $input );
		} catch ( \Pandatask\Mcp\ApiException $error ) {
			$refused_mcp = $error;
		}
		$assert( null !== $refused_mcp && 403 === (int) $refused_mcp->status, 'MCP ' . $tool . ' must be refused with 403 after leaving; got ' . ( null === $refused_mcp ? 'success' : $refused_mcp->status ) . '.' );
	}
	$GLOBALS['q27_members'][12][7] = true;
	$restored_mcp = $mcp_tools->execute( 'task_get', array( 'task_id' => 41 ) );
	$assert( 41 === (int) ( $restored_mcp['task']['id'] ?? 0 ), 'MCP task_get must work again after rejoining.' );
	unset( $GLOBALS['q27_members'][12][7] );

	// ---------------------------------------------------------------------
	// Marker in the task people field, derived at read time including cached
	// task rows, and false on personal boards.
	// ---------------------------------------------------------------------
	$hydrator = new TaskAssignmentHydrator();
	$GLOBALS['q27_members'][12][8] = true;
	$hydrated_group = (object) array( 'id' => 41, 'board_name' => 'group_12' );
	$hydrator->hydrate_collection(
		array( $hydrated_group ),
		array(
			(object) array( 'task_id' => 41, 'user_id' => 7, 'role' => 'assignee' ),
			(object) array( 'task_id' => 41, 'user_id' => 8, 'role' => 'supervisor' ),
		)
	);
	$assert( true === ( $hydrated_group->assigned_users[0]->left_group ?? null ), 'A departed assignee must be marked in assigned_users at read time.' );
	$assert( false === ( $hydrated_group->supervisor_users[0]->left_group ?? null ), 'A current member supervisor must not be marked as left.' );
	$hydrator->hydrate_collection( array( $hydrated_group ), array( (object) array( 'task_id' => 41, 'user_id' => 8, 'role' => 'assignee' ) ) );
	$assert( false === ( $hydrated_group->assigned_users[0]->left_group ?? null ), 'A member assignee must not be marked as left.' );
	$hydrated_personal = (object) array( 'id' => 42, 'board_name' => 'user_7' );
	$hydrator->hydrate_collection( array( $hydrated_personal ), array( (object) array( 'task_id' => 42, 'user_id' => 7, 'role' => 'assignee' ) ) );
	$assert( false === ( $hydrated_personal->assigned_users[0]->left_group ?? null ), 'A personal-board assignee must not be marked as left.' );

	$GLOBALS['q27_cached_task'] = (object) array(
		'id'                     => 41,
		'name'                   => 'Cached task',
		'board_name'             => 'group_12',
		'creator_id'             => 7,
		'description'            => '',
		'status'                 => 'pending',
		'priority'               => 5,
		'deadline'               => null,
		'start_date'             => null,
		'archived'               => 0,
		'checklist_json'         => '[]',
		'checklist_version'      => 0,
		'attachment_type'        => '',
		'follow_up_of_task_id'   => null,
		'assigned_user_ids'      => array( '7' ),
		'supervisor_user_ids'    => array(),
		'assigned_users'         => array( (object) array( 'id' => '7', 'name' => 'Member Seven', 'avatar' => '', 'left_group' => false ) ),
		'supervisor_users'       => array(),
	);
	$marker_service = new TaskService(
		new class { public function findById( $id ) { unset( $id ); return null; } },
		new class { public function getBoardDisplayName( $board ) { return (string) $board; } },
		new class { public function getComments( $id, $task = null ) { unset( $id, $task ); return array(); } },
		new stdClass(),
		new class { public function canManageBoard( $board, $user = null ) { unset( $board, $user ); return false; } },
		new class {
			public function canUpdateLoadedTask( $task, $user = null, $cache = null ) { unset( $task, $user, $cache ); return false; }
			public function canDeleteLoadedTask( $task, $user = null, $cache = null ) { unset( $task, $user, $cache ); return false; }
			public function canManageTaskRoles( $task, $user = null ) { unset( $task, $user ); return false; }
		},
		new class { public function getStatuses( $board ) { unset( $board ); return array(); } }
	);
	$cached_result = $marker_service->getTask( 41 );
	$assert( true === ( $cached_result->assigned_users[0]->left_group ?? null ), 'A cached task read must recompute the departed-member marker at read time.' );
	$assert( false === ( $GLOBALS['q27_cached_task']->assigned_users[0]->left_group ?? null ), 'Read-time marker decoration must not mutate the cached canonical task.' );
	unset( $GLOBALS['q27_cached_task'] );

	// ---------------------------------------------------------------------
	// One admin notice per group admin listing up to 20 open assigned tasks
	// with title and link, and a count of the rest; none when none are open.
	// ---------------------------------------------------------------------
	$notice_repo = new Q27NoticeTaskRepository();
	for ( $i = 1; $i <= 25; $i++ ) {
		$notice_repo->tasks[] = (object) array( 'id' => 100 + $i, 'name' => 'Task ' . $i );
	}
	$notice_repo->total = 25;
	$GLOBALS['q27_notice_repo'] = $notice_repo;
	$notice_service = class_exists( GroupMemberTaskNoticeService::class ) ? new GroupMemberTaskNoticeService( $notice_repo ) : null;
	$make_registrar = static function () use ( $notice_service ) {
		$registrar = new \Pandatask\Integration\BuddyPress\BuddyPressRegistrar(
			new class {
				public function clearGroupBoardNameCache( $group_id ) { unset( $group_id ); }
				public function clearAllBoardNamesCache() {}
			},
			new class { public function register() {} public function scrub_departed_member_activity( $group_id, $user_id ) { unset( $group_id, $user_id ); } },
			$notice_service
		);
		$GLOBALS['q27_actions'] = array();
		$registrar->registerCacheHooks();
		return $registrar;
	};
	$registrar = $make_registrar();
	$dispatch = static function ( $hook ) {
		$args = array_slice( func_get_args(), 1 );
		foreach ( $GLOBALS['q27_actions'] as $action ) {
			if ( $action['hook'] !== $hook ) {
				continue;
			}
			call_user_func_array( $action['callback'], array_slice( $args, 0, (int) $action['args'] ) );
		}
	};
	$GLOBALS['q27_mail'] = array();
	$GLOBALS['q27_bp_notifications'] = array();
	$GLOBALS['q27_bp_meta'] = array();
	$dispatch( 'groups_leave_group', 12, 7 );
	$dispatch( 'shutdown' );
	$assert( 2 === count( $GLOBALS['q27_mail'] ), 'Leaving a group must send one email notice to each of the two group admins; got ' . count( $GLOBALS['q27_mail'] ) . '.' );
	$assert( 2 === count( $GLOBALS['q27_bp_notifications'] ), 'Leaving a group must create one BuddyPress notice per admin; got ' . count( $GLOBALS['q27_bp_notifications'] ) . '.' );
	if ( 2 === count( $GLOBALS['q27_mail'] ) ) {
		$first_mail = $GLOBALS['q27_mail'][0];
		$assert( 'eight@example.test' === $first_mail['to'] && 'nine@example.test' === $GLOBALS['q27_mail'][1]['to'], 'Admin notices must go to the group administrators.' );
		$assert( false !== strpos( $first_mail['message'], 'Member Seven' ) && false !== strpos( $first_mail['message'], 'Test group' ), 'Admin notice email must name the member and group.' );
		$assert( false !== strpos( $first_mail['message'], 'Task 1' ) && false !== strpos( $first_mail['message'], 'Task 20' ), 'Admin notice email must list the first 20 open tasks.' );
		$assert( false === strpos( $first_mail['message'], 'Task 21' ) && false === strpos( $first_mail['message'], 'Task 25' ), 'Admin notice email must stop listing after 20 tasks.' );
		$assert( false !== strpos( $first_mail['message'], '5 more open tasks are not listed.' ), 'Admin notice email must count the remaining open tasks.' );
		$assert( false !== strpos( $first_mail['message'], 'https://example.test/groups/test-group/tasks?open_task=101' ), 'Admin notice email must link each listed task.' );
	}
	if ( 2 === count( $GLOBALS['q27_bp_notifications'] ) ) {
		$notice = $GLOBALS['q27_bp_notifications'][0];
		$assert( 'group_member_open_tasks' === $notice['component_action'] && 'pandatask' === $notice['component_name'], 'BuddyPress admin notice must use the pandatask group_member_open_tasks action.' );
		$assert( 12 === (int) $notice['item_id'] && 7 === (int) $notice['secondary_item_id'], 'BuddyPress admin notice must carry the group and departed member ids.' );
		$formatted = BuddyPressNotifier::format_notifications( 'group_member_open_tasks', 12, 7, 2, 'string', 'group_member_open_tasks', 'pandatask', 1 );
		$assert( is_string( $formatted ) && false !== strpos( $formatted, 'Member Seven' ) && false !== strpos( $formatted, 'Task 1' ), 'Formatted BuddyPress admin notice must list the member and tasks; got ' . $formatted . '.' );
	}
	$assert(
		array( array( 'find', 'group_12', 7, 20 ), array( 'count', 'group_12', 7 ) ) === $notice_repo->calls,
		'Admin notice must query the group board for the departed member with a 20-task list cap and a full count.'
	);

	$GLOBALS['q27_mail'] = array();
	$GLOBALS['q27_bp_notifications'] = array();
	$notice_repo->tasks = array();
	$notice_repo->total = 0;
	$make_registrar();
	$dispatch( 'groups_member_after_remove', (object) array( 'group_id' => 12, 'user_id' => 7 ) );
	$dispatch( 'group_member_banned', 8, 12 );
	$dispatch( 'shutdown' );
	$assert( array() === $GLOBALS['q27_mail'] && array() === $GLOBALS['q27_bp_notifications'], 'No admin notice may be sent when the member has no open task.' );

	$notice_repo->tasks = array( (object) array( 'id' => 150, 'name' => 'Single open task' ) );
	$notice_repo->total = 1;
	$GLOBALS['q27_mail'] = array();
	$GLOBALS['q27_bp_notifications'] = array();
	$make_registrar();
	$dispatch( 'groups_member_after_remove', (object) array( 'group_id' => 12, 'user_id' => 7 ) );
	$dispatch( 'shutdown' );
	$assert( 2 === count( $GLOBALS['q27_mail'] ) && 2 === count( $GLOBALS['q27_bp_notifications'] ), 'Removing a member must send one notice to each group admin.' );
	$GLOBALS['q27_mail'] = array();
	$GLOBALS['q27_bp_notifications'] = array();
	$make_registrar();
	$dispatch( 'group_member_banned', 7, 12 );
	$dispatch( 'shutdown' );
	$assert( 2 === count( $GLOBALS['q27_mail'] ) && 2 === count( $GLOBALS['q27_bp_notifications'] ), 'Banning a member must send one notice to each group admin.' );

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "Removed group member access, notice and marker tests passed.\n";
}
