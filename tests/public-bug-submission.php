<?php

/**
 * Public bug submission responses (P15-05): a caller who filed through
 * the public bug path, because they have no ordinary board write
 * access, receives only the short acknowledgement. Ordinary signed-in
 * board writers keep the full decorated task.
 *
 * Run with: php tests/public-bug-submission.php
 */

namespace {
	if ( ! function_exists( '__' ) ) {
		function __( $text, $domain = null ) {
			unset( $domain );
			return $text;
		}
	}

	if ( ! function_exists( 'sanitize_key' ) ) {
		function sanitize_key( $key ) {
			return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $key ) );
		}
	}

	if ( ! function_exists( 'absint' ) ) {
		function absint( $value ) {
			return abs( (int) $value );
		}
	}

	$GLOBALS['pb_logged_in'] = false;

	if ( ! function_exists( 'is_user_logged_in' ) ) {
		function is_user_logged_in() {
			return ! empty( $GLOBALS['pb_logged_in'] );
		}
	}

	if ( ! function_exists( 'get_current_user_id' ) ) {
		function get_current_user_id() {
			return ! empty( $GLOBALS['pb_logged_in'] ) ? 7 : 0;
		}
	}

	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error {
			private $code;
			private $message;
			private $data;

			public function __construct( $code, $message = '', $data = array() ) {
				$this->code    = $code;
				$this->message = $message;
				$this->data    = $data;
			}

			public function get_error_code() {
				return $this->code;
			}

			public function get_error_message() {
				return $this->message;
			}

			public function get_error_data() {
				return $this->data;
			}
		}
	}

	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $value ) {
			return $value instanceof WP_Error;
		}
	}

	if ( ! class_exists( 'WP_REST_Response' ) ) {
		class WP_REST_Response {
			public $data;
			public $status;

			public function __construct( $data = null, $status = 200 ) {
				$this->data   = $data;
				$this->status = $status;
			}

			public function get_data() {
				return $this->data;
			}

			public function get_status() {
				return $this->status;
			}
		}
	}

	final class PublicBugTestRequest implements ArrayAccess {
		private $params;
		private $body;
		private $attributes;

		public function __construct( $params, $body, $attributes ) {
			$this->params     = $params;
			$this->body       = $body;
			$this->attributes = $attributes;
		}

		public function get_json_params() {
			return $this->body;
		}

		public function get_body_params() {
			return $this->body;
		}

		public function get_param( $key ) {
			return $this->params[ $key ] ?? $this->body[ $key ] ?? null;
		}

		public function get_attributes() {
			return $this->attributes;
		}

		public function set_attributes( $attributes ) {
			$this->attributes = $attributes;
		}

		public function offsetExists( $offset ) {
			return isset( $this->params[ $offset ] );
		}

		public function offsetGet( $offset ) {
			return $this->params[ $offset ] ?? null;
		}

		public function offsetSet( $offset, $value ) {
			$this->params[ $offset ] = $value;
		}

		public function offsetUnset( $offset ) {
			unset( $this->params[ $offset ] );
		}
	}

	require_once dirname( __DIR__ ) . '/src/Http/Rest/V1/Support/RequestHelper.php';
	require_once dirname( __DIR__ ) . '/src/Http/Rest/V1/TaskRouteHandler.php';

	use Pandatask\Http\Rest\V1\TaskRouteHandler;

	$failures = array();
	$assert   = static function ( $condition, $message ) use ( &$failures ) {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};

	$task_service = new class() {
		public $created = array();

		public function createTask( $data ) {
			$this->created[] = $data;
			return 42;
		}

		public function getTask( $task_id ) {
			return (object) array(
				'id'             => (int) $task_id,
				'board_name'     => 'group_12',
				'name'           => 'Decorated task name',
				'description'    => '',
				'frontend_url'   => 'https://example.test/tasks/42',
				'assigned_users' => array( (object) array( 'id' => 7, 'display_name' => 'Assignee Seven' ) ),
			);
		}
	};

	$bug_policy = new class() {
		public function canSubmit( $board_name, $task_type, $is_logged_in ) {
			unset( $board_name, $task_type, $is_logged_in );
			return true;
		}

		public function consume_submission_budget() {
			return true;
		}

		public function getConfiguredAssigneeId() {
			return 0;
		}
	};

	$board_policy = new class() {
		public function isUserAllowedOnBoard( $board_name, $user_id ) {
			unset( $board_name, $user_id );
			return false;
		}
	};

	$normalizer = new class() {
		public function buildCreateData( $board_name, $params ) {
			return array_merge( array( 'board_name' => $board_name ), (array) $params );
		}
	};

	$make_handler = static function () use ( $task_service, $bug_policy, $board_policy, $normalizer ) {
		return new TaskRouteHandler(
			$task_service,
			new stdClass(),
			$board_policy,
			$bug_policy,
			new stdClass(),
			$normalizer,
			new stdClass(),
			new stdClass(),
			null
		);
	};

	$body = array(
		'name'        => 'Something broke',
		'description' => 'It broke.',
		'task_type'   => 'bug',
	);

	// Anonymous public submission: only the acknowledgement comes back.
	$GLOBALS['pb_logged_in'] = false;
	$response = $make_handler()->create_task(
		new PublicBugTestRequest(
			array( 'board_name' => 'group_12' ),
			$body,
			array( 'pandatask_public_bug_submission' => true )
		)
	);
	$data = $response instanceof WP_REST_Response ? $response->get_data() : null;
	$assert( $response instanceof WP_REST_Response && 201 === $response->get_status(), 'An anonymous public bug submission should be created with 201.' );
	$assert(
		is_array( $data ) && array( 'message', 'id', 'status' ) === array_keys( $data ),
		'An anonymous public bug submission should return only the acknowledgement fields, got ' . json_encode( $data ) . '.'
	);
	$assert( is_array( $data ) && 42 === ( $data['id'] ?? null ) && 'received' === ( $data['status'] ?? null ), 'The acknowledgement should carry the new task id and received status.' );
	$assert( is_array( $data ) && ! isset( $data['task'] ), 'The acknowledgement must not contain the decorated task.' );

	// Logged-in caller on the public path (no ordinary board write
	// access, so PermissionChecker set the same attribute): same
	// acknowledgement, because they may not be able to read the task.
	$GLOBALS['pb_logged_in'] = true;
	$response = $make_handler()->create_task(
		new PublicBugTestRequest(
			array( 'board_name' => 'group_12' ),
			$body,
			array( 'pandatask_public_bug_submission' => true )
		)
	);
	$data = $response instanceof WP_REST_Response ? $response->get_data() : null;
	$assert(
		is_array( $data ) && ! isset( $data['task'] ) && 'received' === ( $data['status'] ?? null ),
		'A public-path bug submission should return only the acknowledgement even when signed in, got ' . json_encode( $data ) . '.'
	);

	// Ordinary signed-in board writer: the full decorated task, as before.
	$response = $make_handler()->create_task(
		new PublicBugTestRequest( array( 'board_name' => 'group_12' ), $body, array() )
	);
	$data = $response instanceof WP_REST_Response ? $response->get_data() : null;
	$assert(
		is_array( $data ) && isset( $data['task'] ) && 'Decorated task name' === ( $data['task']->name ?? null ),
		'An ordinary signed-in task creation should keep the full decorated task response, got ' . json_encode( $data ) . '.'
	);

	// Ordinary creation with response_format=minimal keeps its shape.
	$response = $make_handler()->create_task(
		new PublicBugTestRequest(
			array( 'board_name' => 'group_12', 'response_format' => 'minimal' ),
			$body,
			array()
		)
	);
	$data = $response instanceof WP_REST_Response ? $response->get_data() : null;
	$assert(
		is_array( $data ) && ! isset( $data['task'] ) && 42 === ( $data['id'] ?? null ),
		'A minimal ordinary creation should still return only message and id, got ' . json_encode( $data ) . '.'
	);

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "Public bug submission response tests passed.\n";
}
