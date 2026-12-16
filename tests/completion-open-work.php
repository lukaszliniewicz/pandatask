<?php

/**
 * Open work for the completion dialog (I-09): open subtasks the viewer
 * can read, unchecked checklist items, and both counts. Completing
 * stays permissive; this read only describes the task. The MCP tool
 * contracts are unchanged: no catalog tool mentions the new route or
 * fields.
 *
 * Run with: php tests/completion-open-work.php
 */

namespace Pandatask\Infrastructure\Persistence {
	final class DatabaseContext {
		public static function getDbPrefix() {
			return 'wp_pandat69_';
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
		function sanitize_key( $key ) {
			return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
		}
	}

	if ( ! function_exists( 'sanitize_text_field' ) ) {
		function sanitize_text_field( $value ) {
			return trim( (string) $value );
		}
	}

	if ( ! function_exists( 'get_current_user_id' ) ) {
		function get_current_user_id() {
			return 7;
		}
	}

	if ( ! function_exists( 'wp_generate_uuid4' ) ) {
		function wp_generate_uuid4() {
			return 'generated-id';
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

	require_once dirname( __DIR__ ) . '/src/Domain/Task/TaskChecklist.php';
	require_once dirname( __DIR__ ) . '/src/Application/Task/TaskAuthorizationReader.php';
	require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/TaskRepository.php';
	require_once dirname( __DIR__ ) . '/src/Application/Task/TaskService.php';
	require_once dirname( __DIR__ ) . '/src/Http/Rest/V1/TaskRouteHandler.php';

	use Pandatask\Application\Task\TaskService;
	use Pandatask\Http\Rest\V1\TaskRouteHandler;
	use Pandatask\Infrastructure\Persistence\TaskRepository;

	$failures = array();
	$assert   = static function ( $condition, $message ) use ( &$failures ) {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};

	$policy = new class() {
		public function canReadTask( $task_id, $viewer_id ) {
			unset( $viewer_id );
			// Subtask 99 is on a board this viewer cannot read.
			return 99 === (int) $task_id
				? new WP_Error( 'rest_forbidden', 'forbidden', array( 'status' => 403 ) )
				: true;
		}
	};

	$repository = new class() {
		public function findById( $task_id ) {
			if ( 42 === (int) $task_id ) {
				return (object) array(
					'id'             => 42,
					'board_name'     => 'fixture',
					'checklist_json' => '[{"id":"done-1","text":"Finished step","checked":true},{"id":"open-1","text":"Send invitations","checked":false},{"id":"open-2","text":"Confirm caterer","checked":false}]',
					'checklist_version' => 3,
				);
			}
			if ( 43 === (int) $task_id ) {
				return (object) array(
					'id'             => 43,
					'board_name'     => 'fixture',
					'checklist_json' => '[{"id":"done-1","text":"Finished step","checked":true}]',
					'checklist_version' => 1,
				);
			}
			if ( 44 === (int) $task_id ) {
				return (object) array(
					'id'             => 44,
					'board_name'     => 'fixture',
					'checklist_json' => 'not json',
					'checklist_version' => 1,
				);
			}
			return null;
		}

		public function findOpenSubtasks( $task_id ) {
			if ( 42 !== (int) $task_id ) {
				return array();
			}
			// What the repository SQL returns: open children only,
			// including one this viewer cannot read.
			return array(
				array(
					'id'     => 51,
					'name'   => 'Book the hall',
					'status' => 'pending',
				),
				array(
					'id'     => 52,
					'name'   => '0',
					'status' => 'pending',
				),
				array(
					'id'     => 99,
					'name'   => 'Hidden subtask',
					'status' => 'in-progress',
				),
			);
		}

		public function findAccessRecordsByIds( $task_ids ) {
			$records = array();
			foreach ( (array) $task_ids as $task_id ) {
				$records[ (int) $task_id ] = (object) array( 'id' => (int) $task_id );
			}
			return $records;
		}
	};

	$make_service = static function () use ( $repository, $policy ) {
		return new TaskService(
			$repository,
			new stdClass(),
			new stdClass(),
			new stdClass(),
			new stdClass(),
			$policy,
			new stdClass()
		);
	};

	$result = $make_service()->getCompletionOpenWork( 42, 7 );
	$assert( ! is_wp_error( $result ), 'Open work for task 42 should resolve.' );
	if ( ! is_wp_error( $result ) ) {
		$assert(
			array(
				array(
					'id'     => 51,
					'name'   => 'Book the hall',
					'status' => 'pending',
				),
				array(
					'id'     => 52,
					'name'   => '0',
					'status' => 'pending',
				),
			) === $result['open_subtasks'],
			'Only the readable open subtasks should be listed, including one named "0", got ' . json_encode( $result['open_subtasks'] ?? null ) . '.'
		);
		$assert( 2 === $result['open_subtask_count'], 'The hidden subtask must not count toward the open subtask count, and a subtask named "0" must count.' );
		$assert(
			array(
				array(
					'id'   => 'open-1',
					'text' => 'Send invitations',
				),
				array(
					'id'   => 'open-2',
					'text' => 'Confirm caterer',
				),
			) === $result['unchecked_checklist_items'],
			'Unchecked items should be listed by id and text, in order, got ' . json_encode( $result['unchecked_checklist_items'] ?? null ) . '.'
		);
		$assert( 2 === $result['unchecked_checklist_count'], 'The unchecked count should exclude checked items.' );
	}

	$clean = $make_service()->getCompletionOpenWork( 43, 7 );
	$assert( ! is_wp_error( $clean ), 'Open work for task 43 should resolve.' );
	if ( ! is_wp_error( $clean ) ) {
		$assert( array() === $clean['open_subtasks'] && 0 === $clean['open_subtask_count'], 'A task without subtasks should report none.' );
		$assert( array() === $clean['unchecked_checklist_items'] && 0 === $clean['unchecked_checklist_count'], 'A fully checked checklist should report no unchecked items.' );
	}

	$missing = $make_service()->getCompletionOpenWork( 4040, 7 );
	$assert( is_wp_error( $missing ) && 'rest_task_not_found' === $missing->get_error_code(), 'A missing task should be a 404 error.' );
	$assert( is_wp_error( $missing ) && 404 === ( $missing->get_error_data()['status'] ?? null ), 'A missing task should carry HTTP status 404.' );

	$malformed = $make_service()->getCompletionOpenWork( 44, 7 );
	$assert( is_wp_error( $malformed ) && 'pandatask_completion_open_work_storage_error' === $malformed->get_error_code(), 'Malformed stored checklist JSON should be a storage error, not a silent empty list.' );

	$invalid = $make_service()->getCompletionOpenWork( 0, 7 );
	$assert( is_wp_error( $invalid ) && 422 === ( $invalid->get_error_data()['status'] ?? null ), 'A task id of zero should be invalid.' );

	// Repository SQL: open means not done and not archived, by parent.
	$wpdb_stub = new class() {
		public $last_sql = '';
		public $rows     = array();

		public function prepare( $query, ...$args ) {
			$this->last_sql = $query;
			return $query;
		}

		public function get_results( $sql ) {
			unset( $sql );
			return $this->rows;
		}
	};
	$GLOBALS['wpdb']                = $wpdb_stub;
	$wpdb_stub->rows                = array(
		(object) array(
			'id'     => '51',
			'name'   => 'Book the hall',
			'status' => 'Pending',
		),
	);
	$real_rows                      = ( new TaskRepository() )->findOpenSubtasks( 42 );
	$assert( false !== strpos( $wpdb_stub->last_sql, 'parent_task_id = %d' ), 'Open subtasks must be selected by parent task.' );
	$assert( false !== strpos( $wpdb_stub->last_sql, "status <> 'done'" ), 'Done subtasks must be excluded.' );
	$assert( false !== strpos( $wpdb_stub->last_sql, 'archived = 0' ), 'Archived subtasks must be excluded.' );
	$assert(
		array(
			array(
				'id'     => 51,
				'name'   => 'Book the hall',
				'status' => 'pending',
			),
		) === $real_rows,
		'Repository rows should be normalised to int id, name and sanitised status.'
	);

	// Handler: the exact shape the dialog reads, on the new route only.
	$handler_service = new class() {
		public function getCompletionOpenWork( $task_id, $viewer_id ) {
			return array(
				'open_subtasks'             => array(
					array(
						'id'     => 51,
						'name'   => 'Book the hall',
						'status' => 'pending',
					),
				),
				'open_subtask_count'        => 1,
				'unchecked_checklist_items' => array(
					array(
						'id'   => 'open-1',
						'text' => 'Send invitations',
					),
				),
				'unchecked_checklist_count' => 1,
			);
		}
	};
	$handler          = new TaskRouteHandler(
		$handler_service,
		new stdClass(),
		new stdClass(),
		new stdClass(),
		new stdClass(),
		new stdClass(),
		new stdClass(),
		new stdClass(),
		new stdClass()
	);
	$response = $handler->get_task_completion_open_work( new ArrayObject( array( 'id' => 42 ) ) );
	$assert( $response instanceof WP_REST_Response && 200 === $response->get_status(), 'The handler should answer 200 with the open work shape.' );
	$assert(
		array( 'open_subtasks', 'open_subtask_count', 'unchecked_checklist_items', 'unchecked_checklist_count' ) === array_keys( (array) $response->get_data() ),
		'The response should carry exactly the four open work fields.'
	);

	$registrar_source = file_get_contents( dirname( __DIR__ ) . '/src/Http/Rest/V1/RouteRegistrar.php' );
	$assert( false !== strpos( $registrar_source, '/tasks/(?P<id>\d+)/completion-open-work' ), 'The completion open work route must be registered.' );
	$assert( false !== strpos( $registrar_source, "'get_task_completion_open_work'" ), 'The route must name the open work callback.' );

	// MCP contracts unchanged: no tool input or catalog entry gains the
	// new route or fields.
	$catalog_source = file_get_contents( dirname( __DIR__ ) . '/src/Mcp/catalog.json' );
	$assert( false === strpos( $catalog_source, 'completion-open-work' ), 'The MCP catalog must not mention the completion open work route.' );
	$assert( false === strpos( $catalog_source, 'open_subtasks' ), 'The MCP catalog must not gain open subtask fields.' );
	$direct_source = file_get_contents( dirname( __DIR__ ) . '/src/Mcp/DirectTools.php' );
	$assert( false === strpos( $direct_source, 'completion-open-work' ), 'No MCP tool may call the completion open work route.' );

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "Completion open work tests passed.\n";
}
