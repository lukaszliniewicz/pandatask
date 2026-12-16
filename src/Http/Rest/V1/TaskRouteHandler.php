<?php

namespace Pandatask\Http\Rest\V1;

use Exception;
use Pandatask\Application\Board\BoardActivityService;
use Pandatask\Application\Security\BoardAccessPolicy;
use Pandatask\Application\Security\PublicBugSubmissionPolicy;
use Pandatask\Application\Security\TaskAccessPolicy;
use Pandatask\Application\Task\HistoryService;
use Pandatask\Application\Task\TaskCalendarExportService;
use Pandatask\Application\Task\TaskChecklistService;
use Pandatask\Application\Task\TaskService;
use Pandatask\Application\Task\TaskRecurrenceService;
use Pandatask\Http\Rest\V1\Support\RequestHelper;
use Pandatask\Http\Rest\V1\Support\TaskInputNormalizer;
use Pandatask\Infrastructure\Notifications\TaskBoardUrlResolver;
use Pandatask\Infrastructure\Persistence\TaskRecurrenceRepository;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class TaskRouteHandler {

    private $task_service;

    private $history_service;

    private $board_access_policy;

    private $public_bug_submission_policy;

    private $task_access_policy;

    private $input_normalizer;

    private $board_activity_service;

    private $task_checklist_service;

	/**
	 * Recurrence repository used for the calendar series lookup.
	 *
	 * @var TaskRecurrenceRepository|null
	 */
	private $recurrence_repository;

	/**
	 * Construct the handler, creating any service that is not supplied.
	 *
	 * @param mixed $task_service Task service instance.
	 * @param mixed $history_service History service instance.
	 * @param mixed $board_access_policy Board access policy instance.
	 * @param mixed $public_bug_submission_policy Public bug submission policy instance.
	 * @param mixed $task_access_policy Task access policy instance.
	 * @param mixed $input_normalizer Task input normalizer instance.
	 * @param mixed $board_activity_service Board activity service instance.
	 * @param mixed $task_checklist_service Task checklist service instance, or null to construct lazily.
	 * @param mixed $recurrence_repository Recurrence repository instance, or null to construct lazily.
	 */
	public function __construct( $task_service = null, $history_service = null, $board_access_policy = null, $public_bug_submission_policy = null, $task_access_policy = null, $input_normalizer = null, $board_activity_service = null, $task_checklist_service = null, $recurrence_repository = null ) {
        $this->task_service    = $task_service ?: new TaskService();
        $this->history_service = $history_service ?: new HistoryService();
        $this->board_access_policy = $board_access_policy ?: new BoardAccessPolicy();
        $this->public_bug_submission_policy = $public_bug_submission_policy ?: new PublicBugSubmissionPolicy();
        $this->task_access_policy = $task_access_policy ?: new TaskAccessPolicy( $this->task_service, $this->board_access_policy );
        $this->input_normalizer = $input_normalizer ?: new TaskInputNormalizer();
        $this->board_activity_service = $board_activity_service ?: new BoardActivityService();
        $this->task_checklist_service = $task_checklist_service;

		$this->recurrence_repository = $recurrence_repository;
    }

    public function get_board_activity( $request ) {
        $board_name = sanitize_key( (string) $request['board_name'] );
        $limit = isset( $request['limit'] ) ? max( 1, min( 100, (int) $request['limit'] ) ) : 20;

        return new WP_REST_Response(
            $this->board_activity_service->getBoardActivity( $board_name, $limit ),
            200
        );
    }

    public function get_potential_parent_tasks( $request ) {
        $board_name = $request['board_name'];
		$params     = $request->get_params();
		$current_id = isset( $params['current_task_id'] ) ? (int) $params['current_task_id'] : 0;
		$search     = isset( $params['search'] ) ? sanitize_text_field( (string) $params['search'] ) : '';
		$limit      = isset( $params['limit'] ) ? max( 1, min( 100, (int) $params['limit'] ) ) : 0;
		$include_id = isset( $params['task_id'] ) ? (int) $params['task_id'] : 0;
		$tasks      = $this->task_service->getPotentialParentTasks( $board_name, $current_id, $search, $limit, $include_id );

        return new WP_REST_Response( array( 'parent_tasks' => $tasks ), 200 );
    }

    public function get_task_history( $request ) {
		$limit     = isset( $request['limit'] ) ? max( 1, min( 100, (int) $request['limit'] ) ) : 50;
		$before_id = isset( $request['before_id'] ) && (int) $request['before_id'] > 0 ? (int) $request['before_id'] : null;
		$page      = $this->history_service->getTaskHistory( (int) $request['id'], $limit, $before_id );

		return new WP_REST_Response(
			array(
				'history'        => $page['history'],
				'has_more'       => $page['has_more'],
				'next_before_id' => $page['next_before_id'],
			),
			200
		);
    }

    public function get_tasks( $request ) {
        $board_name = $request['board_name'];
        $params     = $request->get_params();

        $fields = null;
        if ( array_key_exists( 'fields', $params ) ) {
            $fields = RequestHelper::parseTaskFields( $params['fields'] );

            if ( is_wp_error( $fields ) ) {
                return $fields;
            }
        }

        $assigned_to_me = isset( $params['assigned_to_me'] ) && rest_sanitize_boolean( $params['assigned_to_me'] );
        $assignee_id    = null;

        if ( array_key_exists( 'assignee_id', $params ) ) {
            $assignee_id = RequestHelper::parsePositiveId( $params['assignee_id'] );

            if ( is_wp_error( $assignee_id ) ) {
                return $assignee_id;
            }

            if ( $assigned_to_me && $assignee_id !== get_current_user_id() ) {
                return new WP_Error(
                    'rest_invalid_param',
                    __( 'assignee_id must match the current user when assigned_to_me is enabled.', 'pandatask' ),
                    array( 'status' => 400, 'param' => 'assignee_id' )
                );
            }
        }

        $search            = $params['search'] ?? '';
        $sort              = $params['sort'] ?? 'created_at_desc';
        $status_filter     = $params['status_filter'] ?? 'open';
        if ( 'all' === $status_filter ) {
            $status_filter = '';
        }
        $project_filter    = $params['project_filter'] ?? null;
        $archived          = isset( $params['archived'] ) ? (int) $params['archived'] : 0;
        $private_only      = isset( $params['private_only'] ) && rest_sanitize_boolean( $params['private_only'] );
        $include_templates = ! isset( $params['include_templates'] ) || rest_sanitize_boolean( $params['include_templates'] );
        $task_type_filter  = $params['task_type_filter'] ?? '';
        $limit             = isset( $params['limit'] ) ? max( 1, min( 500, (int) $params['limit'] ) ) : 500;
        $offset            = max( 0, (int) ( $params['offset'] ?? 0 ) );

		$is_user_board = preg_match( '/^user_(\d+)$/', $board_name, $matches ) ? $matches : null;
		$allowed_sorts = $is_user_board
			? array( 'name', 'priority', 'deadline', 'status', 'project_name', 'created_at' )
			: array( 'name', 'priority', 'deadline', 'status', 'assigned_user_names', 'category_name', 'project_name', 'created_at' );

		list( $sort_by, $sort_order ) = $this->normalize_task_sort( (string) $sort, $allowed_sorts );

		$cursor = $this->parse_task_cursor( $params, $sort_by, $sort_order );
		if ( is_wp_error( $cursor ) ) {
			return $cursor;
		}
		$overlap_range = $this->parse_task_overlap( $params );
		if ( is_wp_error( $overlap_range ) ) {
			return $overlap_range;
		}

		if ( $is_user_board ) {
			$board_user_id = intval( $is_user_board[1] );

            if ( $board_user_id !== get_current_user_id() && ! current_user_can( 'manage_options' ) ) {
				return new WP_Error( 'rest_forbidden', __( 'Access denied', 'pandatask' ), array( 'status' => 403 ) );
            }

			$tasks = $this->task_service->getTasksForUserAcrossBoards( $board_user_id, $search, $sort_by, $sort_order, $status_filter, $archived, $project_filter, $private_only, $include_templates, $limit + 1, $offset, $assignee_id, null, $cursor, $overlap_range );
        } else {
            $date_filter    = '';
            $start_date     = '';
            $end_date       = '';
            $filter_user_id = null;

            if ( $assigned_to_me && is_user_logged_in() ) {
                $filter_user_id = get_current_user_id();
            }

			$tasks = $this->task_service->getTasks( $board_name, $search, $sort_by, $sort_order, $status_filter, $date_filter, $start_date, $end_date, $archived, $project_filter, $include_templates, $task_type_filter, $filter_user_id, $limit + 1, $offset, null, $assignee_id, $cursor, $overlap_range );
        }

        $has_more = count( $tasks ) > $limit;

        if ( $has_more ) {
            $tasks = array_slice( $tasks, 0, $limit );
        }

		$next_cursor = $has_more && ! empty( $tasks ) ? $this->encode_task_cursor( end( $tasks ), $sort_by, $sort_order ) : null;

        if ( null === $fields || in_array( 'description_rendered', $fields, true ) ) {
            RequestHelper::renderTaskCollection( $tasks );
        }

        if ( null !== $fields ) {
            $tasks = RequestHelper::projectTaskCollection( $tasks, $fields );
        }

        return new WP_REST_Response(
            array(
                'tasks'      => $tasks,
                'pagination' => array(
					'limit'       => $limit,
					'offset'      => $offset,
					'returned'    => count( $tasks ),
					'has_more'    => $has_more,
                    'next_offset' => $has_more ? $offset + $limit : null,
					'next_cursor' => $next_cursor,
                ),
            ),
            200
        );
    }

    /**
     * List every task the current user can read without requiring clients to walk
     * boards one at a time. Direct task participation is honoured for private
     * boards, matching TaskAccessPolicy::canReadTask().
     */
    public function get_visible_tasks( $request ) {
        $params = $request->get_params();

        $fields = null;
        if ( array_key_exists( 'fields', $params ) ) {
            $fields = RequestHelper::parseTaskFields( $params['fields'] );

            if ( is_wp_error( $fields ) ) {
                return $fields;
            }
        }

        $current_user_id = get_current_user_id();
        $assigned_to_me  = isset( $params['assigned_to_me'] ) && rest_sanitize_boolean( $params['assigned_to_me'] );
        $assignee_id     = null;

        if ( array_key_exists( 'assignee_id', $params ) ) {
            $assignee_id = RequestHelper::parsePositiveId( $params['assignee_id'] );

            if ( is_wp_error( $assignee_id ) ) {
                return $assignee_id;
            }

            if ( $assigned_to_me && $assignee_id !== $current_user_id ) {
                return new WP_Error(
                    'rest_invalid_param',
                    __( 'assignee_id must match the current user when assigned_to_me is enabled.', 'pandatask' ),
                    array( 'status' => 400, 'param' => 'assignee_id' )
                );
            }
        }

        $search            = $params['search'] ?? '';
        $sort              = $params['sort'] ?? 'created_at_desc';
        $status_filter     = $params['status_filter'] ?? '';
        if ( 'all' === $status_filter ) {
            $status_filter = '';
        }
        $project_filter    = $params['project_filter'] ?? null;
        $archived          = isset( $params['archived'] ) ? (int) $params['archived'] : null;
        $include_templates = ! isset( $params['include_templates'] ) || rest_sanitize_boolean( $params['include_templates'] );
        $task_type_filter  = $params['task_type_filter'] ?? '';
        $limit             = isset( $params['limit'] ) ? max( 1, min( 500, (int) $params['limit'] ) ) : 500;
        $offset            = max( 0, (int) ( $params['offset'] ?? 0 ) );

		list( $sort_by, $sort_order ) = $this->normalize_task_sort(
			(string) $sort,
			array( 'name', 'priority', 'deadline', 'status', 'assigned_user_names', 'category_name', 'project_name', 'created_at' )
		);

		$cursor = $this->parse_task_cursor( $params, $sort_by, $sort_order );
		if ( is_wp_error( $cursor ) ) {
			return $cursor;
		}
		$overlap_range = $this->parse_task_overlap( $params );
		if ( is_wp_error( $overlap_range ) ) {
			return $overlap_range;
        }

        $tasks = $this->task_service->getVisibleTasksForUser(
            $current_user_id,
            $search,
            $sort_by,
			$sort_order,
            $status_filter,
            $archived,
            $project_filter,
            $include_templates,
            $task_type_filter,
            $assigned_to_me,
            $limit + 1,
            $offset,
			$assignee_id,
			$cursor,
			$overlap_range
        );

        $has_more = count( $tasks ) > $limit;

        if ( $has_more ) {
            $tasks = array_slice( $tasks, 0, $limit );
        }

		$next_cursor = $has_more && ! empty( $tasks ) ? $this->encode_task_cursor( end( $tasks ), $sort_by, $sort_order ) : null;

        if ( null === $fields || in_array( 'description_rendered', $fields, true ) ) {
            RequestHelper::renderTaskCollection( $tasks );
        }

        if ( null !== $fields ) {
            $tasks = RequestHelper::projectTaskCollection( $tasks, $fields );
        }

        return new WP_REST_Response(
            array(
                'tasks'      => $tasks,
                'pagination' => array(
                    'limit'       => $limit,
                    'offset'      => $offset,
                    'returned'    => count( $tasks ),
                    'has_more'    => $has_more,
                    'next_offset' => $has_more ? $offset + $limit : null,
					'next_cursor' => $next_cursor,
                ),
            ),
            200
        );
    }

    public function create_task( $request ) {
        $params = RequestHelper::bodyParams( $request );

        if ( empty( $params['name'] ) ) {
			return new WP_Error( 'rest_missing', __( 'Name is required', 'pandatask' ), array( 'status' => 400 ) );
        }

        $attributes = $request->get_attributes();
        $is_public_bug_submission = ! empty( $attributes['pandatask_public_bug_submission'] );
        $data = $is_public_bug_submission
            ? $this->buildPublicBugCreateData( $request['board_name'], $params )
            : $this->input_normalizer->buildCreateData( $request['board_name'], $params );

        if ( is_wp_error( $data ) ) {
            return $data;
        }

        $task_id = $this->task_service->createTask( $data );

        if ( is_wp_error( $task_id ) ) {
            return $task_id;
        }

        if ( ! $task_id ) {
			return new WP_Error( 'rest_error', __( 'Failed to create task', 'pandatask' ), array( 'status' => 500 ) );
        }

		// A public bug submission comes from a caller without ordinary
		// board write access, who may not be able to read the task back.
		// Give them only the acknowledgement, never the decorated task
		// with its assignee and internal fields (P15-05).
		if ( $is_public_bug_submission ) {
			return new WP_REST_Response(
				array(
					'message' => __( 'Task added', 'pandatask' ),
					'id'      => $task_id,
					'status'  => 'received',
				),
				201
			);
		}

        if ( RequestHelper::isMinimalResponse( $request ) ) {
			return new WP_REST_Response(
				array(
					'message' => __( 'Task added', 'pandatask' ),
					'id'      => $task_id,
				),
				201
			);
        }

        $new_task = RequestHelper::renderTask( $this->task_service->getTask( $task_id ) );

		return new WP_REST_Response(
			array(
				'message' => __( 'Task added', 'pandatask' ),
				'task'    => $new_task,
			),
			201
		);
    }

    public function get_task( $request ) {
        $task = RequestHelper::renderTask( $this->task_service->getTask( (int) $request['id'] ) );

        return new WP_REST_Response( array( 'task' => $task ), 200 );
    }

	/**
	 * Open subtasks and unchecked checklist items for the completion
	 * dialog (I-09). Read-only and permissive: completing with open
	 * work stays allowed, this only describes it. The route permission
	 * callback requires read access to the task.
	 *
	 * @param \WP_REST_Request $request Current request, with the task id in the route.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_task_completion_open_work( $request ) {
		$result = $this->task_service->getCompletionOpenWork( (int) $request['id'], get_current_user_id() );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return new WP_REST_Response( $result, 200 );
	}

    public function get_task_recurrence( $request ) {
        $service = new TaskRecurrenceService( null, null, null, null, null, $this->task_access_policy );
        $result = $service->getSeries( (int) $request['id'], get_current_user_id(), $request['limit'] ?? 50, $request['before_sequence'] ?? null );
        return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 200 );
    }

	/**
	 * Serve one task as a downloadable all-day calendar event.
	 *
	 * @param \WP_REST_Request $request Current request, with the task id in the route.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_task_calendar( $request ) {
		$task_id = (int) $request['id'];

		// The route permission callback already requires read access; check
		// again here so a direct handler call cannot leak a task either.
		$policy = $this->task_access_policy;
		if ( is_object( $policy ) && method_exists( $policy, 'canReadTask' ) ) {
			$permission = $policy->canReadTask( $task_id, get_current_user_id() );
			if ( true !== $permission ) {
				return is_wp_error( $permission )
					? $permission
					: new WP_Error( 'rest_forbidden', __( 'You cannot read this task.', 'pandatask' ), array( 'status' => 403 ) );
			}
		}

		$task = $this->task_service->getTask( $task_id );

		if ( ! $task ) {
			return new WP_Error( 'rest_task_not_found', __( 'Task not found.', 'pandatask' ), array( 'status' => 404 ) );
		}

		$task_url = ( isset( $task->frontend_url ) && is_string( $task->frontend_url ) && '' !== trim( $task->frontend_url ) )
			? trim( $task->frontend_url )
			: TaskBoardUrlResolver::resolve( (string) ( $task->board_name ?? '' ), $task_id );
		$task_url = is_string( $task_url ) ? $task_url : '';

		// The task row alone does not say whether its series is still
		// running, so look the series up for linked occurrences. If the
		// lookup fails, pass no series: the export then stays one plain
		// event rather than an endless series.
		$series = null;
		if ( ! empty( $task->recurrence_series_id ) ) {
			try {
				$series = $this->get_recurrence_repository()->findForTask( $task_id );
			} catch ( Throwable $exception ) {
				unset( $exception );
				$series = null;
			}
		}

		$body = ( new TaskCalendarExportService() )->build_calendar( $task, $task_url, $series );

		if ( null === $body ) {
			return new WP_Error(
				'pandatask_calendar_no_date',
				__( 'Set a start date or deadline on this task before adding it to a calendar.', 'pandatask' ),
				array( 'status' => 400 )
			);
		}

		return new WP_REST_Response(
			$body,
			200,
			array(
				'Content-Type'        => 'text/calendar; charset=utf-8',
				'Content-Disposition' => 'attachment; filename="pandatask-task-' . $task_id . '.ics"',
				'Cache-Control'       => 'private, no-store',
			)
		);
	}

	/**
	 * Serve the raw calendar body for the calendar route instead of the
	 * JSON encoding WP_REST_Server would otherwise apply to the string
	 * response. Registered on rest_pre_serve_request by RouteRegistrar,
	 * like the note asset content serving. The server sends the response
	 * headers (Content-Type, Content-Disposition and Cache-Control above)
	 * before this filter runs, so this callback only writes the body.
	 * Errors stay JSON: a non-200 response, any other route, a response
	 * already served upstream and a non-string body are all left alone.
	 *
	 * @param bool             $served Whether another callback served it.
	 * @param WP_REST_Response $response Dispatched response.
	 * @param WP_REST_Request  $request Request, checked by route.
	 * @param mixed            $server REST server.
	 * @return bool Whether the response was served.
	 */
	public function serve_task_calendar( bool $served, WP_REST_Response $response, WP_REST_Request $request, $server ): bool {
		unset( $server );
		if ( $served || 200 !== $response->get_status() ) {
			return $served;
		}
		if ( 1 !== preg_match( '#^/pandatask/v1/tasks/\d+/calendar$#D', $request->get_route() ) ) {
			return $served;
		}
		if ( 'HEAD' === strtoupper( $request->get_method() ) ) {
			return true;
		}
		$body = $response->get_data();
		if ( ! is_string( $body ) || '' === $body ) {
			return $served;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated iCalendar body for this route only; escaping it would corrupt the download.
		echo $body;
		return true;
	}

	/**
	 * Recurrence repository for calendar series lookups, created lazily
	 * so the plain task paths do not need it.
	 *
	 * @return TaskRecurrenceRepository
	 */
	private function get_recurrence_repository() {
		if ( ! $this->recurrence_repository ) {
			$this->recurrence_repository = new TaskRecurrenceRepository();
		}
		return $this->recurrence_repository;
	}

    public function get_task_checklist( $request ) {
        $checklist = $this->getChecklistService()->getChecklist( (int) $request['id'], get_current_user_id() );

        if ( is_wp_error( $checklist ) ) {
            return $checklist;
        }

        return new WP_REST_Response( $checklist, 200 );
    }

    public function update_task_checklist( $request ) {
        $params = RequestHelper::bodyParams( $request );
        $items = array_key_exists( 'items', $params ) ? $params['items'] : null;
        $expected_version = array_key_exists( 'expected_version', $params ) ? $params['expected_version'] : null;

        $checklist = $this->getChecklistService()->updateChecklist(
            (int) $request['id'],
            $items,
            $expected_version,
            get_current_user_id(),
            $params['recurrence_scope'] ?? 'this',
            $params['expected_series_version'] ?? null
        );

        if ( is_wp_error( $checklist ) ) {
            return $checklist;
        }

        return new WP_REST_Response( $checklist, 200 );
    }

    private function getChecklistService() {
        if ( ! $this->task_checklist_service ) {
            $this->task_checklist_service = new TaskChecklistService( null, $this->task_service, $this->history_service, $this->task_access_policy );
        }
        return $this->task_checklist_service;
    }

    public function update_task( $request ) {
        $id             = (int) $request['id'];
        $params         = RequestHelper::bodyParams( $request );
        $change_comment = $params['change_comment'] ?? '';
        $current_task = $this->task_service->getTask( $id );

        if ( ! $current_task ) {
            return new WP_Error( 'rest_task_not_found', __( 'Task not found.', 'pandatask' ), array( 'status' => 404 ) );
        }

        $data = $this->input_normalizer->buildUpdateData( $params, $current_task );

        if ( is_wp_error( $data ) ) {
            return $data;
        }

		if ( array_key_exists( 'expected_updated_at', $params ) && is_scalar( $params['expected_updated_at'] ) ) {
			$data['expected_updated_at'] = sanitize_text_field( (string) $params['expected_updated_at'] );
		}

        $field_permission = $this->validateSensitiveTaskUpdate( $id, $data, $current_task );

        if ( is_wp_error( $field_permission ) ) {
            return $field_permission;
        }

        $target_board = $data['board_name'] ?? $current_task->board_name;

        if ( $target_board !== $current_task->board_name ) {
            $destination_permission = $this->board_access_policy->canWriteBoard( $target_board, get_current_user_id() );

            if ( true !== $destination_permission ) {
                return $destination_permission;
            }
        }

        $result         = $this->task_service->updateTask( $id, $data, $change_comment, get_current_user_id() );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        if ( $result ) {
            $task = RequestHelper::renderTask( $this->task_service->getTask( $id ) );

			return new WP_REST_Response(
				array(
					'message' => __( 'Task updated', 'pandatask' ),
					'task'    => $task,
				),
				200
			);
        }

        return new WP_Error( 'pandatask_update_failed', __( 'The task could not be updated.', 'pandatask' ), array( 'status' => 500 ) );
    }

    public function delete_task( $request ) {
        $result = $this->task_service->deleteTask( (int) $request['id'], $request['delete_scope'] ?? null );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        if ( $result ) {
			return new WP_REST_Response( array( 'message' => __( 'Task deleted', 'pandatask' ) ), 200 );
        }

		return new WP_Error( 'rest_error', __( 'Delete failed', 'pandatask' ), array( 'status' => 500 ) );
    }

    public function create_task_from_batch( $board_name, $data ) {
        if ( ! $board_name ) {
            throw new Exception( '`board_name` is required for create actions.' );
        }

        if ( empty( $data['name'] ) ) {
			return new WP_Error( 'rest_missing', __( 'Name is required', 'pandatask' ), array( 'status' => 400 ) );
        }

        $task_data = $this->input_normalizer->buildCreateData( $board_name, $data );

        if ( is_wp_error( $task_data ) ) {
            return $task_data;
        }

        $task_id = $this->task_service->createTask( $task_data );

        if ( is_wp_error( $task_id ) ) {
            return $task_id;
        }

        if ( ! $task_id ) {
			return new WP_Error( 'rest_error', __( 'Failed to create task', 'pandatask' ), array( 'status' => 500 ) );
        }

        return array(
			'message' => __( 'Task added', 'pandatask' ),
            'task'    => RequestHelper::renderTask( $this->task_service->getTask( $task_id ) ),
        );
    }

    public function update_task_from_batch( $data ) {
        if ( ! isset( $data['id'] ) ) {
            throw new Exception( 'ID is required for update actions.' );
        }

        $task_id          = (int) $data['id'];
        $change_comment   = $data['change_comment'] ?? '';
        $current_task = $this->task_service->getTask( $task_id );

        if ( ! $current_task ) {
            return new WP_Error( 'rest_task_not_found', __( 'Task not found.', 'pandatask' ), array( 'status' => 404 ) );
        }

        $task_data = $this->input_normalizer->buildUpdateData( $data, $current_task );

        if ( is_wp_error( $task_data ) ) {
            return $task_data;
        }

		if ( is_array( $data ) && array_key_exists( 'expected_updated_at', $data ) && is_scalar( $data['expected_updated_at'] ) ) {
			$task_data['expected_updated_at'] = sanitize_text_field( (string) $data['expected_updated_at'] );
		}

        $field_permission = $this->validateSensitiveTaskUpdate( $task_id, $task_data, $current_task );

        if ( is_wp_error( $field_permission ) ) {
            return $field_permission;
        }

        $target_board = $task_data['board_name'] ?? $current_task->board_name;

        if ( $target_board !== $current_task->board_name ) {
            $destination_permission = $this->board_access_policy->canWriteBoard( $target_board, get_current_user_id() );

            if ( true !== $destination_permission ) {
                return $destination_permission;
            }
        }

        $update_succeeded = $this->task_service->updateTask( $task_id, $task_data, $change_comment, get_current_user_id() );

        if ( is_wp_error( $update_succeeded ) ) {
            return $update_succeeded;
        }

        if ( ! $update_succeeded ) {
			return array( 'message' => __( 'No changes or update failed', 'pandatask' ) );
        }

        return array(
			'message' => __( 'Task updated', 'pandatask' ),
            'task'    => RequestHelper::renderTask( $this->task_service->getTask( $task_id ) ),
        );
    }

    public function delete_task_from_batch( $data ) {
        if ( ! isset( $data['id'] ) ) {
            throw new Exception( 'ID is required for delete actions.' );
        }

        $result = $this->task_service->deleteTask( (int) $data['id'], $data['delete_scope'] ?? null );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        if ( ! $result ) {
			return new WP_Error( 'rest_error', __( 'Delete failed', 'pandatask' ), array( 'status' => 500 ) );
        }

		return array( 'message' => __( 'Task deleted', 'pandatask' ) );
    }

    private function buildPublicBugCreateData( $board_name, $params ) {
        $board_name = sanitize_key( $board_name );

        if (
            ! $this->public_bug_submission_policy->canSubmit(
                $board_name,
                sanitize_key( $params['task_type'] ?? '' ),
                is_user_logged_in()
            )
        ) {
            return new WP_Error( 'rest_forbidden', __( 'Public bug submission is not enabled for this board.', 'pandatask' ), array( 'status' => 403 ) );
        }

		$rate_limit = $this->public_bug_submission_policy->consume_submission_budget();

        if ( is_wp_error( $rate_limit ) ) {
            return $rate_limit;
        }

        $assignee_id = $this->public_bug_submission_policy->getConfiguredAssigneeId();
        $public_params = array(
            'name'        => $params['name'] ?? '',
            'description' => $params['description'] ?? '',
            'task_type'   => 'bug',
            'bug_url'     => $params['bug_url'] ?? '',
            'status'      => 'pending',
            'priority'    => 5,
        );

        if ( $assignee_id > 0 && $this->board_access_policy->isUserAllowedOnBoard( $board_name, $assignee_id ) ) {
            $public_params['assigned_persons'] = array( $assignee_id );
        }

        return $this->input_normalizer->buildCreateData( $board_name, $public_params );
    }

	/**
	 * Normalize a sort parameter to the effective field and direction.
	 *
	 * @param string $sort Raw sort parameter.
	 * @param array  $allowed_sorts Allowed sort fields.
	 * @return array{0:string,1:string}
	 */
	private function normalize_task_sort( $sort, $allowed_sorts ) {
		$last_underscore_pos = strrpos( $sort, '_' );
		if ( false !== $last_underscore_pos ) {
			$sort_by    = substr( $sort, 0, $last_underscore_pos );
			$sort_order = substr( $sort, $last_underscore_pos + 1 );
		} else {
			$sort_by    = $sort;
			$sort_order = 'asc';
		}
		$sort_order = 'DESC' === strtoupper( $sort_order ) ? 'DESC' : 'ASC';
		if ( ! in_array( $sort_by, $allowed_sorts, true ) ) {
			return array( 'name', 'ASC' );
		}

		return array( $sort_by, $sort_order );
	}

	/**
	 * Parse and validate the overlap_from/overlap_to parameters.
	 *
	 * @param array $params Request parameters.
	 * @return array{from:string,to:string}|WP_Error|null
	 */
	private function parse_task_overlap( $params ) {
		$has_from = array_key_exists( 'overlap_from', $params ) && '' !== (string) $params['overlap_from'];
		$has_to   = array_key_exists( 'overlap_to', $params ) && '' !== (string) $params['overlap_to'];
		if ( ! $has_from && ! $has_to ) {
			return null;
		}
		$from = $has_from ? (string) $params['overlap_from'] : '';
		$to   = $has_to ? (string) $params['overlap_to'] : '';
		if ( ! $this->is_task_calendar_date( $from ) || ! $this->is_task_calendar_date( $to ) || $from > $to ) {
			return new WP_Error(
				'rest_invalid_param',
				__( 'overlap_from and overlap_to must be YYYY-MM-DD dates with overlap_from on or before overlap_to.', 'pandatask' ),
				array(
					'status' => 400,
					'param'  => 'overlap_from',
				)
			);
		}

		return array(
			'from' => $from,
			'to'   => $to,
		);
	}

	/**
	 * Check a canonical YYYY-MM-DD date.
	 *
	 * @param mixed $value Candidate date.
	 * @return bool
	 */
	private function is_task_calendar_date( $value ) {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value ) ) {
			return false;
		}

		return checkdate( (int) substr( $value, 5, 2 ), (int) substr( $value, 8, 2 ), (int) substr( $value, 0, 4 ) );
	}

	/**
	 * Parse and validate the cursor parameter for an effective sort.
	 *
	 * @param array  $params Request parameters.
	 * @param string $sort_by Effective sort field.
	 * @param string $sort_order Effective sort direction.
	 * @return array|WP_Error|null
	 */
	private function parse_task_cursor( $params, $sort_by, $sort_order ) {
		if ( ! array_key_exists( 'cursor', $params ) ) {
			return null;
		}
		$raw = trim( (string) $params['cursor'] );
		if ( '' === $raw ) {
			return null;
		}
		$cursor  = $this->decode_task_cursor( $raw );
		$invalid = new WP_Error(
			'rest_invalid_param',
			__( 'cursor is invalid.', 'pandatask' ),
			array(
				'status' => 400,
				'param'  => 'cursor',
			)
		);
		if ( null === $cursor ) {
			return $invalid;
		}
		if ( $cursor['s'] !== $sort_by || $cursor['o'] !== $sort_order || 'assigned_user_names' === $sort_by ) {
			return $invalid;
		}
		$expected_keys = 'project_name' === $sort_by ? 2 : 1;
		if ( count( $cursor['k'] ) !== $expected_keys ) {
			return $invalid;
		}

		return $cursor;
	}

	/**
	 * Decode an opaque base64url cursor payload.
	 *
	 * @param string $raw Encoded cursor.
	 * @return array{s:string,o:string,k:array,id:int}|null
	 */
	private function decode_task_cursor( $raw ) {
		$base64 = strtr( $raw, '-_', '+/' );
		$pad    = strlen( $base64 ) % 4;
		if ( $pad ) {
			$base64 .= str_repeat( '=', 4 - $pad );
		}
		$json = base64_decode( $base64, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Cursor transport encoding; strict decoding is checked below.
		if ( false === $json || '' === $json ) {
			return null;
		}
		$data = json_decode( $json, true );
		if ( ! is_array( $data ) || 1 !== ( $data['v'] ?? null ) || ! isset( $data['s'], $data['o'], $data['k'], $data['id'] ) ) {
			return null;
		}
		if ( ! is_string( $data['s'] ) || ! in_array( $data['o'], array( 'ASC', 'DESC' ), true ) || ! is_array( $data['k'] ) ) {
			return null;
		}
		foreach ( $data['k'] as $key_value ) {
			if ( null !== $key_value && ! is_scalar( $key_value ) ) {
				return null;
			}
		}
		if ( ! is_int( $data['id'] ) && ! ( is_string( $data['id'] ) && ctype_digit( $data['id'] ) ) ) {
			return null;
		}
		$id = (int) $data['id'];
		if ( $id <= 0 ) {
			return null;
		}

		return array(
			'v'  => 1,
			's'  => $data['s'],
			'o'  => $data['o'],
			'k'  => array_values( $data['k'] ),
			'id' => $id,
		);
	}

	/**
	 * Encode the next-page cursor from the last returned task.
	 *
	 * @param object $task Last task on the page.
	 * @param string $sort_by Effective sort field.
	 * @param string $sort_order Effective sort direction.
	 * @return string|null
	 */
	private function encode_task_cursor( $task, $sort_by, $sort_order ) {
		if ( ! isset( $task->id ) || (int) $task->id <= 0 ) {
			return null;
		}
		switch ( $sort_by ) {
			case 'name':
				$keys = array( isset( $task->name ) ? (string) $task->name : null );
				break;
			case 'status':
				$keys = array( isset( $task->status ) ? (string) $task->status : null );
				break;
			case 'priority':
				$keys = array( isset( $task->priority ) ? (int) $task->priority : null );
				break;
			case 'deadline':
				$keys = array( isset( $task->deadline ) ? (string) $task->deadline : null );
				break;
			case 'category_name':
				$keys = array( isset( $task->category_name ) ? (string) $task->category_name : null );
				break;
			case 'assigned_user_names':
				// The SQL sorts by MIN(display_name) under the column collation, which
				// PHP cannot reproduce exactly; this sort pages by offset instead.
				return null;
			case 'project_name':
				$keys = array(
					isset( $task->project_name ) ? (string) $task->project_name : null,
					isset( $task->name ) ? (string) $task->name : null,
				);
				break;
			case 'created_at':
			default:
				$keys    = array( isset( $task->created_at ) ? (string) $task->created_at : null );
				$sort_by = 'created_at';
				break;
		}
		$payload = array(
			'v'  => 1,
			's'  => $sort_by,
			'o'  => $sort_order,
			'k'  => $keys,
			'id' => (int) $task->id,
		);
		$json    = json_encode( $payload ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Internal ASCII cursor payload.
		if ( false === $json ) {
			return null;
		}

		return rtrim( strtr( base64_encode( $json ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Cursor transport encoding.
	}

    private function validateSensitiveTaskUpdate( $task_id, $data, $current_task ) {
        if ( array_key_exists( 'assigned_persons', $data ) || array_key_exists( 'supervisor_persons', $data ) ) {
            $role_permission = $this->task_access_policy->canManageTaskRoles( $task_id, get_current_user_id() );

            if ( true !== $role_permission ) {
                return new WP_Error(
                    'rest_forbidden_task_roles',
                    __( 'Only the task creator, a supervisor, or a board manager may change task roles.', 'pandatask' ),
                    array( 'status' => 403 )
                );
            }
        }

        if ( isset( $data['board_name'] ) && $data['board_name'] !== $current_task->board_name ) {
            $move_permission = $this->task_access_policy->canMoveTask( $task_id, get_current_user_id() );

            if ( true !== $move_permission ) {
                return new WP_Error(
                    'rest_forbidden_task_move',
                    __( 'Only a board manager may move a task to another board.', 'pandatask' ),
                    array( 'status' => 403 )
                );
            }
        }

        return true;
    }

}
