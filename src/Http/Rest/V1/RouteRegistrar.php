<?php

namespace Pandatask\Http\Rest\V1;

use Pandatask\Http\Rest\V1\Support\SchemaProvider;
use WP_REST_Server;

final class RouteRegistrar {

    private $namespace;

    private $permission_checker;

    private $directory_route_handler;

    private $task_route_handler;

    private $project_route_handler;

    private $category_route_handler;

    private $comment_route_handler;

    private $report_route_handler;

    private $batch_action_handler;

    private $schema_provider;

	/**
	 * Construct the core REST route registrar.
	 *
	 * @param string      $route_namespace REST namespace.
	 * @param object      $permission_checker Permission checker.
	 * @param object      $directory_route_handler Directory route handler.
	 * @param object      $task_route_handler Task route handler.
	 * @param object      $project_route_handler Project route handler.
	 * @param object      $category_route_handler Category route handler.
	 * @param object      $comment_route_handler Comment route handler.
	 * @param object      $report_route_handler Report route handler.
	 * @param object      $batch_action_handler Batch action handler.
	 * @param object|null $schema_provider Schema provider.
	 */
	public function __construct( $route_namespace, $permission_checker, $directory_route_handler, $task_route_handler, $project_route_handler, $category_route_handler, $comment_route_handler, $report_route_handler, $batch_action_handler, $schema_provider = null ) {
		$this->namespace               = $route_namespace;
		$this->permission_checker      = $permission_checker;
		$this->directory_route_handler = $directory_route_handler;
		$this->task_route_handler      = $task_route_handler;
		$this->project_route_handler   = $project_route_handler;
		$this->category_route_handler  = $category_route_handler;
		$this->comment_route_handler   = $comment_route_handler;
		$this->report_route_handler    = $report_route_handler;
		$this->batch_action_handler    = $batch_action_handler;
		$this->schema_provider         = $schema_provider ?: new SchemaProvider();
	}

    public function register() {
		// The calendar route downloads a raw .ics body; without this the
		// REST server JSON-encodes the calendar string.
		add_filter( 'rest_pre_serve_request', array( $this->task_route_handler, 'serve_task_calendar' ), 10, 4 );

        register_rest_route(
            $this->namespace,
            '/meta',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this->directory_route_handler, 'get_meta' ),
                'permission_callback' => array( $this->permission_checker, 'check_user_logged_in_permission' ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/boards',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this->directory_route_handler, 'get_boards' ),
                'permission_callback' => array( $this->permission_checker, 'check_admin_permission' ),
                'args'                => array(
                    'search' => array(
                        'description' => __( 'Search for boards by name.', 'pandatask' ),
                        'type'        => 'string',
                    ),
                ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/users/me/boards',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this->directory_route_handler, 'get_user_writable_boards' ),
                'permission_callback' => array( $this->permission_checker, 'check_user_logged_in_permission' ),
				'args'                => array(
					'search' => array(
						'description'       => __( 'Search boards by display name.', 'pandatask' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'limit'  => array(
						'description'       => __( 'Maximum boards returned in this page.', 'pandatask' ),
						'type'              => 'integer',
						'minimum'           => 1,
						'maximum'           => 999,
						'sanitize_callback' => 'absint',
					),
					'scope'  => array(
						'description'       => __( 'Board list scope: mine (default) or all, for administrators only.', 'pandatask' ),
						'type'              => 'string',
						'enum'              => array( 'mine', 'all' ),
						'default'           => 'mine',
						'sanitize_callback' => 'sanitize_key',
					),
				),
            )
        );

        register_rest_route(
            $this->namespace,
            '/users/me/tasks',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this->task_route_handler, 'get_visible_tasks' ),
                'permission_callback' => array( $this->permission_checker, 'check_user_logged_in_permission' ),
                'args'                => array(
                    'search' => array(
                        'description'       => __( 'Search task names, descriptions, and assignees.', 'pandatask' ),
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ),
                    'sort' => array(
                        'description'       => __( 'Task sort field and direction, for example created_at_desc.', 'pandatask' ),
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_key',
                    ),
                    'status_filter' => array(
                        'description'       => __( 'Task status filter.', 'pandatask' ),
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_key',
                    ),
                    'project_filter' => array(
                        'description'       => __( 'Project ID, or none for tasks without a project.', 'pandatask' ),
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ),
                    'archived' => array(
                        'description'       => __( 'Archive filter: omit for all tasks, 0 for active tasks, or 1 for archived tasks.', 'pandatask' ),
                        'type'              => 'integer',
                        'enum'              => array( 0, 1 ),
                        'sanitize_callback' => 'absint',
                    ),
                    'limit' => array(
                        'description'       => __( 'Maximum tasks returned in this page.', 'pandatask' ),
                        'type'              => 'integer',
                        'minimum'           => 1,
                        'maximum'           => 500,
                        'sanitize_callback' => 'absint',
                    ),
                    'offset' => array(
                        'description'       => __( 'Zero-based task offset.', 'pandatask' ),
                        'type'              => 'integer',
                        'default'           => 0,
                        'minimum'           => 0,
                        'sanitize_callback' => 'absint',
                    ),
					'cursor'            => array(
						'description'       => __( 'Opaque continuation cursor from pagination.next_cursor. When present, offset is ignored.', 'pandatask' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'overlap_from'      => array(
						'description'       => __( 'Only tasks whose date range overlaps this inclusive YYYY-MM-DD start date.', 'pandatask' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'overlap_to'        => array(
						'description'       => __( 'Only tasks whose date range overlaps this inclusive YYYY-MM-DD end date.', 'pandatask' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
                    'assigned_to_me' => array(
                        'description' => __( 'Restrict to tasks assigned to the current user.', 'pandatask' ),
                        'type'        => 'boolean',
                    ),
                    'assignee_id' => array(
                        'description'       => __( 'Restrict to tasks assigned to this user as an assignee.', 'pandatask' ),
                        'type'              => 'integer',
                        'minimum'           => 1,
                        'sanitize_callback' => 'absint',
                    ),
                    'fields' => array(
                        'description' => __( 'Comma-separated task fields to return, or an array of field names.', 'pandatask' ),
                        'type'        => array( 'string', 'array' ),
                        'items'       => array( 'type' => 'string' ),
                    ),
                    'include_templates' => array(
                        'description' => __( 'Include concrete recurring occurrences (default true).', 'pandatask' ),
                        'type'        => 'boolean',
                    ),
                    'task_type_filter' => array(
                        'description'       => __( 'Restrict to a task type.', 'pandatask' ),
                        'type'              => 'string',
                        'sanitize_callback' => 'sanitize_key',
                    ),
                ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/users',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this->directory_route_handler, 'get_users' ),
                'permission_callback' => array( $this->permission_checker, 'check_directory_permission' ),
                'args'                => array(
                    'search'     => array(
                        'description' => __( 'Search for users by name/email.', 'pandatask' ),
                        'type'        => 'string',
                        'sanitize_callback' => 'sanitize_text_field',
                    ),
                    'board_name' => array(
                        'description' => __( 'If a group board name is provided, search within group members.', 'pandatask' ),
                        'type'        => 'string',
                        'sanitize_callback' => 'sanitize_key',
                    ),
                    'include'    => array(
                        'description' => __( 'User IDs that must be included in the response.', 'pandatask' ),
                        'type'        => 'array',
                        'items'       => array( 'type' => 'integer' ),
                    ),
                ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/boards/(?P<board_name>[\w-]+)/potential-parents',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this->task_route_handler, 'get_potential_parent_tasks' ),
                'permission_callback' => array( $this->permission_checker, 'check_board_read_permission' ),
                'args'                => array(
                    'board_name'      => array(
                        'description' => __( 'The name of the board.', 'pandatask' ),
                        'type'        => 'string',
                        'required'    => true,
                    ),
                    'current_task_id' => array(
                        'description' => __( 'ID of the task being edited (to exclude from parents).', 'pandatask' ),
                        'type'        => 'integer',
                    ),
					'search'          => array(
						'description'       => __( 'Search eligible parent task names.', 'pandatask' ),
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'limit'           => array(
						'description'       => __( 'Maximum parent tasks to return.', 'pandatask' ),
						'type'              => 'integer',
						'minimum'           => 1,
						'maximum'           => 100,
						'sanitize_callback' => 'absint',
					),
					'task_id'         => array(
						'description'       => __( 'Task to include when eligible, for example the selected parent.', 'pandatask' ),
						'type'              => 'integer',
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
					),
                ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/boards/(?P<board_name>[\w-]+)/report',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this->report_route_handler, 'get_report' ),
                'permission_callback' => array( $this->permission_checker, 'check_board_read_permission' ),
                'args'                => array(
                    'board_name' => array(
                        'required' => true,
                        'type'     => 'string',
                    ),
                    'period'     => array(
                        'type'    => 'string',
                        'default' => 'this_week',
                    ),
                    'start_date' => array(
                        'type'   => 'string',
                        'format' => 'date',
                    ),
                    'end_date'   => array(
                        'type'   => 'string',
                        'format' => 'date',
                    ),
                ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/batch',
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array( $this->batch_action_handler, 'batch_process_actions' ),
                'permission_callback' => array( $this->permission_checker, 'check_admin_permission' ),
                'args'                => array(
                    'actions' => array(
                        'description' => __( 'An array of action objects to perform.', 'pandatask' ),
                        'type'        => 'array',
                        'required'    => true,
                    ),
                ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/boards/(?P<board_name>[\w-]+)/activity',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this->task_route_handler, 'get_board_activity' ),
                'permission_callback' => array( $this->permission_checker, 'check_board_read_permission' ),
                'args'                => array(
                    'board_name' => array(
                        'required' => true,
                        'type'     => 'string',
                    ),
                    'limit' => array(
                        'description'       => __( 'Maximum recent board events returned.', 'pandatask' ),
                        'type'              => 'integer',
                        'default'           => 20,
                        'minimum'           => 1,
                        'maximum'           => 100,
                        'sanitize_callback' => 'absint',
                    ),
                ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/boards/(?P<board_name>[\w-]+)/tasks',
            array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array( $this->task_route_handler, 'get_tasks' ),
                    'permission_callback' => array( $this->permission_checker, 'check_board_read_permission' ),
                    'args'                => array(
                        'board_name' => array(
                            'required' => true,
                            'type'     => 'string',
                        ),
                        'search' => array(
                            'description'       => __( 'Search task names and descriptions.', 'pandatask' ),
                            'type'              => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'sort' => array(
                            'description'       => __( 'Task sort field and direction, for example created_at_desc.', 'pandatask' ),
                            'type'              => 'string',
                            'sanitize_callback' => 'sanitize_key',
                        ),
                        'status_filter' => array(
                            'description'       => __( 'Task status filter: all, open, pending, in-progress, done, missed_deadline, pending_in-progress, or a board status key.', 'pandatask' ),
                            'type'              => 'string',
                            'sanitize_callback' => 'sanitize_key',
                        ),
                        'project_filter' => array(
                            'description'       => __( 'Project ID, or none for tasks without a project.', 'pandatask' ),
                            'type'              => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ),
                        'archived' => array(
                            'description'       => __( 'Return archived (1) or active (0) tasks.', 'pandatask' ),
                            'type'              => 'integer',
                            'enum'              => array( 0, 1 ),
                            'sanitize_callback' => 'absint',
                        ),
                        'assigned_to_me' => array(
                            'description'       => __( 'Restrict to tasks assigned to the current user.', 'pandatask' ),
                            'type'              => 'boolean',
                            'sanitize_callback' => 'rest_sanitize_boolean',
                        ),
                        'assignee_id' => array(
                            'description'       => __( 'Restrict to tasks assigned to this user as an assignee.', 'pandatask' ),
                            'type'              => 'integer',
                            'minimum'           => 1,
                            'sanitize_callback' => 'absint',
                        ),
                        'fields' => array(
                            'description' => __( 'Comma-separated task fields to return, or an array of field names.', 'pandatask' ),
                            'type'        => array( 'string', 'array' ),
                            'items'       => array( 'type' => 'string' ),
                        ),
                        'private_only' => array(
                            'description'       => __( 'For user workspaces, restrict to the private board rather than the cross-board view.', 'pandatask' ),
                            'type'              => 'boolean',
                            'sanitize_callback' => 'rest_sanitize_boolean',
                        ),
                        'include_templates' => array(
                            'description'       => __( 'Include concrete recurring occurrences (default true).', 'pandatask' ),
                            'type'              => 'boolean',
                            'sanitize_callback' => 'rest_sanitize_boolean',
                        ),
                        'task_type_filter' => array(
                            'description'       => __( 'Restrict to task or bug.', 'pandatask' ),
                            'type'              => 'string',
                            'enum'              => array( 'task', 'bug' ),
                            'sanitize_callback' => 'sanitize_key',
                        ),
                        'limit'      => array(
                            'description'       => __( 'Maximum tasks returned in this page.', 'pandatask' ),
                            'type'              => 'integer',
                            'minimum'           => 1,
                            'maximum'           => 500,
                            'sanitize_callback' => 'absint',
                        ),
                        'offset'     => array(
                            'description'       => __( 'Zero-based task offset.', 'pandatask' ),
                            'type'              => 'integer',
                            'default'           => 0,
                            'minimum'           => 0,
                            'sanitize_callback' => 'absint',
                        ),
						'cursor'            => array(
							'description'       => __( 'Opaque continuation cursor from pagination.next_cursor. When present, offset is ignored.', 'pandatask' ),
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'overlap_from'      => array(
							'description'       => __( 'Only tasks whose date range overlaps this inclusive YYYY-MM-DD start date.', 'pandatask' ),
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'overlap_to'        => array(
							'description'       => __( 'Only tasks whose date range overlaps this inclusive YYYY-MM-DD end date.', 'pandatask' ),
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
                    ),
                ),
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array( $this->task_route_handler, 'create_task' ),
                    'permission_callback' => array( $this->permission_checker, 'check_board_write_permission' ),
                    'args'                => $this->schema_provider->get_task_schema(),
                ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/tasks/(?P<id>\d+)',
            array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array( $this->task_route_handler, 'get_task' ),
                    'permission_callback' => array( $this->permission_checker, 'check_task_read_permission' ),
                ),
                array(
                    'methods'             => WP_REST_Server::EDITABLE,
                    'callback'            => array( $this->task_route_handler, 'update_task' ),
                    'permission_callback' => array( $this->permission_checker, 'check_task_update_permission' ),
                    'args'                => $this->schema_provider->get_task_schema( true ),
                ),
                array(
                    'methods'             => WP_REST_Server::DELETABLE,
                    'callback'            => array( $this->task_route_handler, 'delete_task' ),
                    'permission_callback' => array( $this->permission_checker, 'check_task_delete_permission' ),
                    'args'                => array(
                        'delete_scope' => array(
                            'description'       => __( 'Skip an occurrence, stop future occurrences, or do both; preserve task history.', 'pandatask' ),
                            'type'              => 'string',
                            'enum'              => array( 'single', 'this', 'following', 'future', 'all', 'series' ),
                            'sanitize_callback' => 'sanitize_key',
                        ),
                    ),
                ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/tasks/(?P<id>\d+)/recurrence',
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array( $this->task_route_handler, 'get_task_recurrence' ),
                'permission_callback' => array( $this->permission_checker, 'check_task_read_permission' ),
                'args' => array(
                    'limit' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50 ),
                    'before_sequence' => array( 'type' => 'integer', 'minimum' => 1 ),
                ),
            )
        );

		register_rest_route(
			$this->namespace,
			'/tasks/(?P<id>\d+)/calendar',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this->task_route_handler, 'get_task_calendar' ),
				'permission_callback' => array( $this->permission_checker, 'check_task_read_permission' ),
				'args'                => array(
					'id' => array(
						'description' => __( 'ID of the task to add to a calendar.', 'pandatask' ),
						'type'        => 'integer',
						'required'    => true,
						'minimum'     => 1,
					),
				),
			)
		);

        register_rest_route(
            $this->namespace,
            '/tasks/(?P<id>\d+)/checklist',
            array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array( $this->task_route_handler, 'get_task_checklist' ),
                    'permission_callback' => array( $this->permission_checker, 'check_task_read_permission' ),
                ),
                array(
                    'methods'             => WP_REST_Server::EDITABLE,
                    'callback'            => array( $this->task_route_handler, 'update_task_checklist' ),
                    'permission_callback' => array( $this->permission_checker, 'check_task_update_permission' ),
                    'args'                => array(
                        'items' => array(
                            'description' => __( 'Ordered checklist items.', 'pandatask' ),
                            'type'        => 'array',
                            'required'    => true,
                            'items'       => array( 'type' => 'object' ),
                        ),
                        'recurrence_scope' => array( 'type' => 'string', 'enum' => array( 'this', 'future' ) ),
                        'expected_series_version' => array( 'type' => 'integer', 'minimum' => 0 ),
                        'expected_version' => array(
                            'description' => __( 'Checklist version read before editing.', 'pandatask' ),
                            'type'        => 'integer',
                            'required'    => true,
                            'minimum'     => 0,
                        ),
                    ),
                ),
            )
        );

		register_rest_route(
			$this->namespace,
			'/tasks/(?P<id>\d+)/completion-open-work',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this->task_route_handler, 'get_task_completion_open_work' ),
				'permission_callback' => array( $this->permission_checker, 'check_task_read_permission' ),
				'args'                => array(
					'id' => array(
						'description' => __( 'ID of the task being completed.', 'pandatask' ),
						'type'        => 'integer',
						'required'    => true,
						'minimum'     => 1,
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
            '/tasks/(?P<id>\d+)/history',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array( $this->task_route_handler, 'get_task_history' ),
                'permission_callback' => array( $this->permission_checker, 'check_task_read_permission' ),
				'args'                => array(
					'limit'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 50,
					),
					'before_id' => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
				),
            )
        );

        register_rest_route(
            $this->namespace,
            '/boards/(?P<board_name>[\w-]+)/projects',
            array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array( $this->project_route_handler, 'get_projects' ),
                    'permission_callback' => array( $this->permission_checker, 'check_board_read_permission' ),
                    'args'                => array(
                        'board_name'   => array(
                            'required' => true,
                            'type'     => 'string',
                        ),
                        'private_only' => array(
                            'description' => __( 'For personal workspaces, restrict projects to the private board.', 'pandatask' ),
                            'type'        => 'boolean',
                            'default'     => false,
                        ),
                    ),
                ),
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array( $this->project_route_handler, 'create_project' ),
					'permission_callback' => array( $this->permission_checker, 'check_project_create_permission' ),
                    'args'                => $this->schema_provider->get_project_schema(),
                ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/projects/(?P<id>\d+)',
            array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array( $this->project_route_handler, 'get_project' ),
                    'permission_callback' => array( $this->permission_checker, 'check_project_permission' ),
                ),
                array(
                    'methods'             => WP_REST_Server::EDITABLE,
                    'callback'            => array( $this->project_route_handler, 'update_project' ),
                    'permission_callback' => array( $this->permission_checker, 'check_project_manage_permission' ),
                    'args'                => $this->schema_provider->get_project_schema( true ),
                ),
                array(
                    'methods'             => WP_REST_Server::DELETABLE,
                    'callback'            => array( $this->project_route_handler, 'delete_project' ),
                    'permission_callback' => array( $this->permission_checker, 'check_project_manage_permission' ),
                ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/boards/(?P<board_name>[\w-]+)/categories',
            array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array( $this->category_route_handler, 'get_categories' ),
                    'permission_callback' => array( $this->permission_checker, 'check_board_read_permission' ),
                ),
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array( $this->category_route_handler, 'create_category' ),
					'permission_callback' => array( $this->permission_checker, 'check_category_create_permission' ),
                    'args'                => $this->schema_provider->get_category_schema(),
                ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/boards/(?P<board_name>[\w-]+)/categories/defaults',
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array( $this->category_route_handler, 'seed_default_categories' ),
                'permission_callback' => array( $this->permission_checker, 'check_category_manage_permission' ),
                'args'                => array(
                    'board_name' => array(
                        'required' => true,
                        'type'     => 'string',
                    ),
                ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/categories/(?P<id>\d+)',
            array(
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array( $this->category_route_handler, 'rename_category' ),
                    'permission_callback' => array( $this->permission_checker, 'check_category_manage_permission' ),
                    'args'                => array_merge(
                        array(
                            'board_name' => array(
                                'required'    => true,
                                'type'        => 'string',
                                'description' => 'Board name is required for validation.',
                            ),
                        ),
                        array( 'name' => $this->schema_provider->get_category_schema()['name'] )
                    ),
                ),
                array(
                    'methods'             => WP_REST_Server::DELETABLE,
                    'callback'            => array( $this->category_route_handler, 'delete_category' ),
                    'permission_callback' => array( $this->permission_checker, 'check_category_manage_permission' ),
                    'args'                => array(
                        'board_name' => array(
                            'required'    => true,
                            'type'        => 'string',
                            'description' => 'Board name is required for validation.',
                        ),
                    ),
                ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/tasks/(?P<task_id>\d+)/comments',
            array(
                array(
                    'methods'             => WP_REST_Server::READABLE,
                    'callback'            => array( $this->comment_route_handler, 'get_comments' ),
                    'permission_callback' => array( $this->permission_checker, 'check_task_read_permission' ),
                ),
                array(
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => array( $this->comment_route_handler, 'create_comment' ),
                    'permission_callback' => array( $this->permission_checker, 'check_task_read_permission' ),
                    'args'                => array(
                        'comment_text' => $this->schema_provider->get_comment_schema()['comment_text'],
                    ),
                ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/comments/(?P<id>\d+)',
            array(
                array(
                    'methods'             => WP_REST_Server::EDITABLE,
                    'callback'            => array( $this->comment_route_handler, 'update_comment' ),
                    'permission_callback' => array( $this->permission_checker, 'check_comment_permission' ),
                    'args'                => array(
                        'comment_text' => $this->schema_provider->get_comment_schema( true )['comment_text'],
                    ),
                ),
                array(
                    'methods'             => WP_REST_Server::DELETABLE,
                    'callback'            => array( $this->comment_route_handler, 'delete_comment' ),
                    'permission_callback' => array( $this->permission_checker, 'check_comment_permission' ),
                ),
            )
        );
    }
}
