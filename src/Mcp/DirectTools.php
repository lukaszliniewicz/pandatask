<?php

namespace Pandatask\Mcp;

/**
 * Executes single-request MCP tools through native WordPress routes.
 *
 * Composite planning and summary tools belong to WorkflowTools. This class
 * deliberately contains only direct REST operations, including work/time
 * operations whose allocation payloads are assembled locally.
 */
final class DirectTools {
	/**
	 * Tools whose first write can bring a board into existence. For a board
	 * whose name is neither group_<id> nor user_<id>, they require an
	 * explicit allow_custom_board: true (E-16, R-04).
	 */
	private const BOARD_CREATING_TOOLS = array(
		'task_create',
		'task_create_subtask',
		'task_follow_up_create',
		'task_status_create',
		'project_create',
		'category_create',
	);

	private const COMPOSITE_TOOLS = array(
		'connection_check',
		'board_get_context',
		'board_get_summary',
		'board_deadline_review',
		'board_get_workload',
		'daily_briefing',
		'task_list_visible',
		'task_set_assignments',
		'task_bulk_update',
		'task_archive_completed',
		'project_plan',
	);

	private const TOOLS = array(
		'board_list',
		'board_list_writable',
		'user_search',
		'task_list',
		'task_status_list',
		'task_status_create',
		'task_status_update',
		'task_status_archive',
		'task_get',
		'task_private_note_get',
		'task_private_note_update',
		'task_recurrence_get',
		'task_checklist_get',
		'task_checklist_update',
		'task_get_history',
		'task_list_potential_parents',
		'task_create',
		'task_update',
		'task_delete',
		'task_set_status',
		'task_set_archived',
		'task_set_schedule',
		'task_set_dependencies',
		'task_create_subtask',
		'task_move_preview',
		'task_move',
		'task_reopen',
		'task_follow_up_list',
		'task_follow_up_create',
		'inbox_list',
		'inbox_capture',
		'inbox_set_state',
		'inbox_discard',
		'inbox_shared_with_me',
		'inbox_delegate_list',
		'inbox_delegate_set',
		'project_list',
		'project_get',
		'project_workspace_get',
		'project_reference_list',
		'project_reference_add',
		'project_reference_update',
		'project_reference_remove',
		'project_reference_export',
		'project_reference_import',
		'project_create',
		'project_update',
		'project_delete',
		'category_list',
		'category_create',
		'category_delete',
		'category_update',
		'category_seed_defaults',
		'comment_list',
		'comment_create',
		'comment_update',
		'comment_delete',
		'report_get',
		'batch_execute',
		// Work/time tools from work-tools.ts.
		'task_complete',
		'task_time_resolve',
		'task_time_log',
		'task_work_get',
		'work_log',
		'work_list',
		'work_get',
		'work_update',
		'work_delete',
		'work_area_list',
		'work_area_create',
		'work_area_update',
		'work_classify',
		'work_type_list',
		'work_type_create',
		'work_type_update',
		'work_type_archive',
		'work_report',
		'work_log_sharing_get',
		'work_log_sharing_update',
		'group_work_logs',
		'group_work_log',
		'group_work_report',
	);

	private RestClient $client;

	public function __construct( RestClient $client ) {
		$this->client = $client;
	}

	public function supports( string $name ): bool {
		return ! in_array( $name, self::COMPOSITE_TOOLS, true ) && in_array( $name, self::TOOLS, true );
	}

	/**
	 * Execute one already-normalized tool input.
	 *
	 * @param array<string,mixed> $input Normalized schema input.
	 * @param array<string,mixed> $rawInput Input before default insertion. Used
	 *                                     only for recurrence scope presence.
	 */
	public function execute( string $name, array $input, array $rawInput = array() ): mixed {
		if ( ! $this->supports( $name ) ) {
			throw new \InvalidArgumentException( 'DirectTools does not support the requested tool.' );
		}

		if ( in_array( $name, self::BOARD_CREATING_TOOLS, true ) ) {
			$input = CustomBoardGuard::check( $this->client, $input );
		}

		switch ( $name ) {
			case 'board_list':
				return $this->request(
					array(
						'path'  => '/boards',
						'query' => array( 'search' => $input['search'] ?? null ),
					)
				);
			case 'board_list_writable':
				return $this->request( array( 'path' => '/users/me/boards' ) );
			case 'user_search':
				return $this->request(
					array(
						'path'  => '/users',
						'query' => array(
							'board_name' => $input['board_name'] ?? null,
							'search'     => $input['search'] ?? null,
							'include'    => $input['include_ids'] ?? null,
						),
					)
				);
			case 'task_list':
				return $this->request(
					array(
						'path'  => $this->boardPath( (string) $input['board_name'], '/tasks' ),
						'query' => $this->taskListQuery( $input ),
					)
				);
			case 'task_status_list':
				return $this->request( array( 'path' => $this->boardPath( (string) $input['board_name'], '/statuses' ) ) );
			case 'task_status_create':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => $this->boardPath( (string) $input['board_name'], '/statuses' ),
							'body'   => array(
								'label' => $input['label'],
								'color' => $input['color'] ?? '#64748b',
							),
						),
						$input
					),
					$input
				);
			case 'task_status_update':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => $this->boardPath( (string) $input['board_name'], '/statuses' ) . '/' . rawurlencode( (string) $input['key'] ),
							'body'   => $this->statusUpdateBody( $input ),
						),
						$input
					),
					$input
				);
			case 'task_status_archive':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => $this->boardPath( (string) $input['board_name'], '/statuses' ) . '/' . rawurlencode( (string) $input['key'] ),
							'body'   => array(
								'expected_version' => $input['expected_version'],
								'is_active'        => false,
							),
						),
						$input
					),
					$input
				);
			case 'task_get':
				return $this->request( array( 'path' => '/tasks/' . (int) $input['task_id'] ) );
			case 'task_private_note_get':
				return $this->request( array( 'path' => '/tasks/' . (int) $input['task_id'] . '/private-note' ) );
			case 'task_private_note_update':
				// The TS schema deliberately has no idempotency key for private notes.
				return $this->mutate(
					array(
						'method' => 'POST',
						'path'   => '/tasks/' . (int) $input['task_id'] . '/private-note',
						'body'   => RichContent::privateNoteBody( $input ),
					),
					$input
				);
			case 'task_recurrence_get':
				return $this->request(
					array(
						'path'  => '/tasks/' . (int) $input['task_id'] . '/recurrence',
						'query' => array(
							'limit'           => $input['limit'] ?? 50,
							'before_sequence' => $input['before_sequence'] ?? null,
						),
					)
				);
			case 'task_checklist_get':
				return $this->request( array( 'path' => '/tasks/' . (int) $input['task_id'] . '/checklist' ) );
			case 'task_checklist_update':
				$checklist_body = ToolInput::body( $input, array( 'task_id', 'dry_run', 'idempotency_key' ) );
				$this->removeImplicitRecurrenceScope( $checklist_body, $rawInput );
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => '/tasks/' . (int) $input['task_id'] . '/checklist',
							'body'   => $checklist_body,
						),
						$input
					),
					$input
				);
			case 'task_get_history':
				return $this->request(
					array(
						'path'  => '/tasks/' . (int) $input['task_id'] . '/history',
						'query' => array(
							'limit'     => $input['limit'] ?? null,
							'before_id' => $input['before_id'] ?? null,
						),
					)
				);
			case 'task_list_potential_parents':
				return $this->request(
					array(
						'path'  => $this->boardPath( (string) $input['board_name'], '/potential-parents' ),
						'query' => array( 'current_task_id' => $input['current_task_id'] ?? null ),
					)
				);
			case 'task_create':
				if ( ( $input['status'] ?? null ) === 'done' ) {
					throw new \InvalidArgumentException( 'Create the task in an open state, then use task_complete so actual time is resolved explicitly.' );
				}
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => $this->boardPath( (string) $input['board_name'], '/tasks' ),
							'body'   => ToolInput::taskBody( $input, array( 'board_name', 'dry_run', 'idempotency_key' ) ),
						),
						$input
					),
					$input
				);
			case 'task_update':
				$task_body = ToolInput::taskBody( $input, array( 'task_id', 'dry_run' ) );
				$this->removeImplicitRecurrenceScope( $task_body, $rawInput );
				if ( array() === $task_body ) {
					throw new \InvalidArgumentException( 'Provide at least one task field to update.' );
				}
				if ( ( $task_body['status'] ?? null ) === 'done' ) {
					throw new \InvalidArgumentException( 'Use task_complete when completing a task so actual time is resolved explicitly.' );
				}
				return $this->mutate(
					array(
						'method' => 'PATCH',
						'path'   => '/tasks/' . (int) $input['task_id'],
						'body'   => $task_body,
					),
					$input
				);
			case 'task_delete':
				return $this->mutate(
					array(
						'method' => 'DELETE',
						'path'   => '/tasks/' . (int) $input['task_id'],
						'query'  => array( 'delete_scope' => $input['delete_scope'] ?? null ),
					),
					$input
				);
			case 'task_set_status':
				return $this->mutate(
					array(
						'method' => 'PATCH',
						'path'   => '/tasks/' . (int) $input['task_id'],
						'body'   => $this->truthyOptionalBody(
							array(
								'status'         => $input['status'],
								'change_comment' => $input['change_comment'] ?? null,
							)
						),
					),
					$input
				);
			case 'task_set_archived':
				return $this->mutate(
					array(
						'method' => 'PATCH',
						'path'   => '/tasks/' . (int) $input['task_id'],
						'body'   => array( 'archived' => $input['archived'] ),
					),
					$input
				);
			case 'task_set_schedule':
				$schedule_body = ToolInput::body( $input, array( 'task_id', 'dry_run' ) );
				if ( array() === $schedule_body ) {
					throw new \InvalidArgumentException( 'Provide at least one schedule field.' );
				}
				return $this->mutate(
					array(
						'method' => 'PATCH',
						'path'   => '/tasks/' . (int) $input['task_id'],
						'body'   => $schedule_body,
					),
					$input
				);
			case 'task_set_dependencies':
				return $this->mutate(
					array(
						'method' => 'PATCH',
						'path'   => '/tasks/' . (int) $input['task_id'],
						'body'   => $this->dependencyBody(
							array(
								'predecessors'   => $input['predecessor_ids'],
								'change_comment' => $input['change_comment'] ?? null,
							)
						),
					),
					$input
				);
			case 'task_create_subtask':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => $this->boardPath( (string) $input['board_name'], '/tasks' ),
							'body'   => ToolInput::taskBody( $input, array( 'board_name', 'dry_run', 'idempotency_key' ) ),
						),
						$input
					),
					$input
				);
			case 'task_move_preview':
				return $this->request(
					array(
						'method' => 'POST',
						'path'   => '/tasks/' . (int) $input['task_id'] . '/move-preview',
						'body'   => ToolInput::body( $input, array( 'task_id' ) ),
					)
				);
			case 'task_move':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => '/tasks/' . (int) $input['task_id'] . '/move',
							'body'   => ToolInput::body( $input, array( 'task_id', 'dry_run', 'idempotency_key' ) ),
						),
						$input
					),
					$input
				);
			case 'task_reopen':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => '/tasks/' . (int) $input['task_id'] . '/reopen',
							'body'   => array(
								'status' => $input['status'] ?? 'in-progress',
								'reason' => $input['reason'],
							),
						),
						$input
					),
					$input
				);
			case 'task_follow_up_list':
				return $this->request( array( 'path' => '/tasks/' . (int) $input['task_id'] . '/follow-ups' ) );
			case 'task_follow_up_create':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => '/tasks/' . (int) $input['task_id'] . '/follow-ups',
							'body'   => ToolInput::taskBody( $input, array( 'task_id', 'dry_run', 'idempotency_key' ) ),
						),
						$input
					),
					$input
				);
			case 'inbox_list':
				$owner_path = $this->isTruthy( $input['owner_user_id'] ?? null ) ? '/users/' . (int) $input['owner_user_id'] . '/inbox' : '/users/me/inbox';
				return $this->request(
					array(
						'path'  => $owner_path,
						'query' => array(
							'search' => $input['search'] ?? null,
							'status' => $input['status'] ?? 'open',
							'limit'  => $input['limit'] ?? 100,
							'offset' => $input['offset'] ?? 0,
						),
					)
				);
			case 'inbox_capture':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => $this->isTruthy( $input['owner_user_id'] ?? null ) ? '/users/' . (int) $input['owner_user_id'] . '/inbox' : '/users/me/inbox',
							'body'   => ToolInput::taskBody( $input, array( 'owner_user_id', 'dry_run', 'idempotency_key' ) ),
						),
						$input
					),
					$input
				);
			case 'inbox_set_state':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => '/tasks/' . (int) $input['task_id'] . '/inbox-state',
							'body'   => array( 'state' => $input['state'] ),
						),
						$input
					),
					$input
				);
			case 'inbox_discard':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => '/tasks/' . (int) $input['task_id'] . '/inbox-discard',
							'body'   => array( 'discarded' => (bool) $input['discarded'] ),
						),
						$input
					),
					$input
				);
			case 'inbox_shared_with_me':
				return $this->request( array( 'path' => '/users/me/inbox/shared-with-me' ) );
			case 'inbox_delegate_list':
				return $this->request( array( 'path' => '/users/me/inbox/delegates' ) );
			case 'inbox_delegate_set':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'PUT',
							'path'   => '/users/me/inbox/delegates',
							'body'   => array( 'delegates' => $input['delegates'] ),
						),
						$input
					),
					$input
				);
			case 'project_list':
				return $this->request( array( 'path' => $this->boardPath( (string) $input['board_name'], '/projects' ) ) );
			case 'project_get':
				return $this->request( array( 'path' => '/projects/' . (int) $input['project_id'] ) );
			case 'project_workspace_get':
				return $this->request( array( 'path' => '/projects/' . (int) $input['project_id'] . '/workspace' ) );
			case 'project_reference_list':
				return $this->request( array( 'path' => '/projects/' . (int) $input['project_id'] . '/references' ) );
			case 'project_reference_add':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => '/projects/' . (int) $input['project_id'] . '/references',
							'body'   => ToolInput::body( $input, array( 'project_id', 'dry_run', 'idempotency_key' ) ),
						),
						$input
					),
					$input
				);
			case 'project_reference_update':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'PATCH',
							'path'   => '/projects/' . (int) $input['project_id'] . '/references/' . rawurlencode( (string) $input['reference_key'] ),
							'body'   => array( 'relation_type' => $input['relation_type'] ),
						),
						$input
					),
					$input
				);
			case 'project_reference_remove':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'DELETE',
							'path'   => '/projects/' . (int) $input['project_id'] . '/references/' . rawurlencode( (string) $input['reference_key'] ),
						),
						$input
					),
					$input
				);
			case 'project_reference_export':
				return $this->request( array( 'path' => '/projects/' . (int) $input['project_id'] . '/references/export' ) );
			case 'project_reference_import':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => '/projects/' . (int) $input['project_id'] . '/references/import',
							'body'   => array(
								'version'    => $input['version'] ?? 1,
								'references' => $input['references'],
							),
						),
						$input
					),
					$input
				);
			case 'project_create':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => $this->boardPath( (string) $input['board_name'], '/projects' ),
							'body'   => ToolInput::body( $input, array( 'board_name', 'dry_run', 'idempotency_key' ) ),
						),
						$input
					),
					$input
				);
			case 'project_update':
				$project_body = ToolInput::body( $input, array( 'project_id', 'dry_run' ) );
				if ( array() === $project_body ) {
					throw new \InvalidArgumentException( 'Provide at least one project field to update.' );
				}
				return $this->mutate(
					array(
						'method' => 'PATCH',
						'path'   => '/projects/' . (int) $input['project_id'],
						'body'   => $project_body,
					),
					$input
				);
			case 'project_delete':
				return $this->mutate(
					array(
						'method' => 'DELETE',
						'path'   => '/projects/' . (int) $input['project_id'],
					),
					$input
				);
			case 'category_list':
				return $this->request( array( 'path' => $this->boardPath( (string) $input['board_name'], '/categories' ) ) );
			case 'category_create':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => $this->boardPath( (string) $input['board_name'], '/categories' ),
							'body'   => array( 'name' => $input['name'] ),
						),
						$input
					),
					$input
				);
			case 'category_delete':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'DELETE',
							'path'   => '/categories/' . (int) $input['category_id'],
							'body'   => array( 'board_name' => $input['board_name'] ),
						),
						$input
					),
					$input
				);
			case 'category_update':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => '/categories/' . (int) $input['id'],
							'body'   => array(
								'board_name' => $input['board_name'],
								'name'       => $input['name'],
							),
						),
						$input
					),
					$input
				);
			case 'category_seed_defaults':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => $this->boardPath( (string) $input['board_name'], '/categories/defaults' ),
						),
						$input
					),
					$input
				);
			case 'comment_list':
				return $this->request( array( 'path' => '/tasks/' . (int) $input['task_id'] . '/comments' ) );
			case 'comment_create':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => '/tasks/' . (int) $input['task_id'] . '/comments',
							'body'   => array( 'comment_text' => $input['comment_text'] ),
						),
						$input
					),
					$input
				);
			case 'comment_update':
				return $this->mutate(
					array(
						'method' => 'PATCH',
						'path'   => '/comments/' . (int) $input['comment_id'],
						'body'   => array( 'comment_text' => $input['comment_text'] ),
					),
					$input
				);
			case 'comment_delete':
				return $this->mutate(
					array(
						'method' => 'DELETE',
						'path'   => '/comments/' . (int) $input['comment_id'],
					),
					$input
				);
			case 'report_get':
				return $this->request(
					array(
						'path'  => $this->boardPath( (string) $input['board_name'], '/report' ),
						'query' => array(
							'period'     => $input['period'] ?? 'this_week',
							'start_date' => $input['start_date'] ?? null,
							'end_date'   => $input['end_date'] ?? null,
						),
					)
				);
			case 'batch_execute':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => '/batch',
							'body'   => array( 'actions' => RichContent::normalizeBatchTaskDescriptions( $input['actions'] ) ),
						),
						$input
					),
					$input
				);

			case 'task_complete':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => '/tasks/' . (int) $input['task_id'] . '/complete',
							'body'   => $this->completionBody( $input, true ),
						),
						$input
					),
					$input
				);
			case 'task_time_resolve':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => '/tasks/' . (int) $input['task_id'] . '/time-resolution',
							'body'   => $this->completionBody( $input, false ),
						),
						$input
					),
					$input
				);
			case 'task_time_log':
				$time_log_body = array();
				foreach ( array( 'title', 'notes' ) as $field ) {
					if ( $this->isTruthy( $input[ $field ] ?? null ) ) {
						$time_log_body[ $field ] = $input[ $field ];
					}
				}
				$time_log_body['activity_type'] = $input['activity_type'];
				if ( $this->isTruthy( $input['work_date'] ?? null ) ) {
					$time_log_body['work_date'] = $input['work_date'];
				}
				$time_log_body['duration_seconds'] = $input['duration_seconds'];
				if ( $this->isTruthy( $input['capacity'] ?? null ) ) {
					$time_log_body['capacity'] = $input['capacity'];
				}
				$time_log_body['allocations'] = array(
					array(
						'task_id' => (int) $input['task_id'],
						'seconds' => (int) $input['duration_seconds'],
					),
				);
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => '/users/me/work-entries',
							'body'   => $time_log_body,
						),
						$input
					),
					$input
				);
			case 'task_work_get':
				return $this->request( array( 'path' => '/tasks/' . (int) $input['task_id'] . '/work' ) );
			case 'work_log':
				$allocations   = ( is_array( $input['allocations'] ?? null ) && count( $input['allocations'] ) > 0 )
					? $input['allocations']
					: ( $this->isTruthy( $input['task_id'] ?? null )
						? array(
							array(
								'task_id' => (int) $input['task_id'],
								'seconds' => (int) $input['duration_seconds'],
							),
						)
						: ( $this->isTruthy( $input['board_name'] ?? null )
							? array(
								array(
									'board_name' => $input['board_name'],
									'seconds'    => (int) $input['duration_seconds'],
								),
							)
							: array() ) );
				$work_log_body = array( 'title' => $input['title'] );
				if ( $this->isTruthy( $input['notes'] ?? null ) ) {
					$work_log_body['notes'] = $input['notes'];
				}
				$work_log_body['activity_type']    = $input['activity_type'];
				$work_log_body['work_date']        = $input['work_date'];
				$work_log_body['duration_seconds'] = $input['duration_seconds'];
				if ( $this->isTruthy( $input['capacity'] ?? null ) ) {
					$work_log_body['capacity'] = $input['capacity'];
				}
				if ( array_key_exists( 'work_area_id', $input ) ) {
					$work_log_body['work_area_id'] = $input['work_area_id'];
				}
				$work_log_body['allocations'] = $allocations;
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => '/users/me/work-entries',
							'body'   => $work_log_body,
						),
						$input
					),
					$input
				);
			case 'work_list':
				return $this->request(
					array(
						'path'  => '/users/me/work-entries',
						'query' => $this->work_entry_list_query( $input ),
					)
				);
			case 'work_get':
				return $this->request( array( 'path' => '/work-entries/' . (int) $input['entry_id'] ) );
			case 'work_update':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'PATCH',
							'path'   => '/work-entries/' . (int) $input['entry_id'],
							'body'   => ToolInput::body( $input, array( 'entry_id', 'dry_run', 'idempotency_key' ) ),
						),
						$input
					),
					$input
				);
			case 'work_delete':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'DELETE',
							'path'   => '/work-entries/' . (int) $input['entry_id'],
						),
						$input
					),
					$input
				);
			case 'work_area_list':
				return $this->request( array( 'path' => '/work/areas' ) );
			case 'work_area_create':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => '/work/areas',
							'body'   => ToolInput::body( $input, array( 'dry_run', 'idempotency_key', 'response_mode' ) ),
						),
						$input
					),
					$input
				);
			case 'work_area_update':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'PATCH',
							'path'   => '/work/areas/' . (int) $input['area_id'],
							'body'   => ToolInput::body( $input, array( 'area_id', 'dry_run', 'idempotency_key', 'response_mode' ) ),
						),
						$input
					),
					$input
				);
			case 'work_classify':
				if ( ! array_key_exists( 'work_area_id', $input ) ) {
					throw new \InvalidArgumentException( 'Provide work_area_id, or null to clear classification.' );
				}
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'PATCH',
							'path'   => '/work-entries/' . (int) $input['entry_id'] . '/work-area',
							'body'   => array( 'work_area_id' => $input['work_area_id'] ),
						),
						$input
					),
					$input
				);
			case 'work_type_list':
				return $this->request( array( 'path' => '/work/activity-types' ) );
			case 'work_type_create':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'POST',
							'path'   => '/work/activity-types',
							'body'   => array( 'label' => $input['label'] ),
						),
						$input
					),
					$input
				);
			case 'work_type_update':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'PATCH',
							'path'   => '/work/activity-types/' . rawurlencode( (string) $input['key'] ),
							'body'   => ToolInput::body( $input, array( 'key', 'dry_run', 'idempotency_key' ) ),
						),
						$input
					),
					$input
				);
			case 'work_type_archive':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'DELETE',
							'path'   => '/work/activity-types/' . rawurlencode( (string) $input['key'] ),
						),
						$input
					),
					$input
				);
			case 'work_report':
				return $this->request(
					array(
						'path'  => '/users/me/work-report',
						'query' => $this->work_report_query( $input ),
					)
				);
			case 'work_log_sharing_get':
				return $this->request( array( 'path' => '/users/me/work-log-sharing' ) );
			case 'work_log_sharing_update':
				return $this->mutate(
					$this->withIdempotency(
						array(
							'method' => 'PUT',
							'path'   => '/users/me/work-log-sharing',
							'body'   => array( 'group_ids' => $input['group_ids'] ),
						),
						$input
					),
					$input
				);
			case 'group_work_logs':
				return $this->request(
					array(
						'path'  => '/groups/' . (int) $input['group_id'] . '/work-logs',
						'query' => $this->work_date_query( $input ),
					)
				);
			case 'group_work_log':
				$query = $this->work_date_query( $input );
				$query = array_merge(
					$query,
					$this->work_selection_query( $input, true ),
					array(
						'limit'          => $input['limit'] ?? 200,
						'offset'         => $input['offset'] ?? 0,
						'include_report' => $input['include_report'] ?? false,
					)
				);
				return $this->request(
					array(
						'path'  => '/groups/' . (int) $input['group_id'] . '/work-logs/' . (int) $input['user_id'],
						'query' => $query,
					)
				);
			case 'group_work_report':
				return $this->request(
					array(
						'path'  => '/groups/' . (int) $input['group_id'] . '/work-logs/' . (int) $input['user_id'] . '/report',
						'query' => array_merge(
							$this->work_date_query( $input ),
							$this->work_selection_query( $input, false, true )
						),
					)
				);
		}

		// supports() guards this switch; retain a hard failure if the list and
		// implementation ever drift.
		throw new \LogicException( 'Direct tool implementation is missing.' );
	}

	private function request( array $options ): mixed {
		return $this->client->request( $options );
	}

	private function mutate( array $options, array $input ): mixed {
		return $this->client->mutate( $options, ! empty( $input['dry_run'] ) );
	}

	private function withIdempotency( array $options, array $input ): array {
		if ( isset( $input['idempotency_key'] ) && '' !== $input['idempotency_key'] ) {
			$options['idempotencyKey'] = $input['idempotency_key'];
		}
		return $options;
	}

	private function boardPath( string $board, string $suffix ): string {
		return '/boards/' . rawurlencode( $board ) . $suffix;
	}

	private function taskListQuery( array $input ): array {
		$query = array();
		if ( $this->isTruthy( $input['search'] ?? null ) ) {
			$query['search'] = $input['search'];
		}
		$query['status_filter'] = $input['status'] ?? 'open';
		$query['sort']          = $input['sort'] ?? 'created_at_desc';
		if ( array_key_exists( 'project_id', $input ) && null !== $input['project_id'] ) {
			$query['project_filter'] = $input['project_id'];
		}
		if ( array_key_exists( 'archived', $input ) && null !== $input['archived'] ) {
			$query['archived'] = ! empty( $input['archived'] ) ? 1 : 0;
		}
		if ( array_key_exists( 'assigned_to_me', $input ) && null !== $input['assigned_to_me'] ) {
			$query['assigned_to_me'] = $input['assigned_to_me'] ? 'true' : 'false';
		}
		if ( array_key_exists( 'assignee_id', $input ) && null !== $input['assignee_id'] ) {
			$query['assignee_id'] = $input['assignee_id'];
		}
		if ( array_key_exists( 'fields', $input ) && null !== $input['fields'] ) {
			$query['fields'] = implode( ',', $input['fields'] );
		}
		if ( array_key_exists( 'private_only', $input ) && null !== $input['private_only'] ) {
			$query['private_only'] = $input['private_only'] ? 'true' : 'false';
		}
		$query['include_templates'] = ! empty( $input['include_templates'] ) ? 'true' : 'false';
		if ( ! empty( $input['task_type'] ) ) {
			$query['task_type_filter'] = $input['task_type'];
		}
		$query['limit']  = $input['limit'] ?? 100;
		$query['offset'] = $input['offset'] ?? 0;
		return $query;
	}

	/**
	 * Build the REST query for a user's work-entry list.
	 *
	 * @param array<string,mixed> $input Tool input.
	 * @return array<string,mixed> REST query arguments.
	 */
	private function work_entry_list_query( array $input ): array {
		return array_merge(
			$this->work_date_query( $input ),
			$this->work_selection_query( $input, true ),
			array(
				'limit'  => $input['limit'] ?? 200,
				'offset' => $input['offset'] ?? 0,
			)
		);
	}

	/**
	 * Build the REST query for a user's work report.
	 *
	 * @param array<string,mixed> $input Tool input.
	 * @return array<string,mixed> REST query arguments.
	 */
	private function work_report_query( array $input ): array {
		return array_merge( $this->work_date_query( $input ), $this->work_selection_query( $input, false, true ) );
	}

	/**
	 * Build the date and period query shared by work-log routes.
	 *
	 * @param array<string,mixed> $input Tool input.
	 * @return array<string,mixed> REST query arguments.
	 */
	private function work_date_query( array $input ): array {
		return array(
			'period'     => $input['period'] ?? null,
			'start_date' => $input['start_date'] ?? null,
			'end_date'   => $input['end_date'] ?? null,
		);
	}

	/**
	 * Build selection and optional sorting query fields.
	 *
	 * @param array<string,mixed> $input Tool input.
	 * @param bool                $entry_sort Include entry sorting fields.
	 * @param bool                $breakdown_sort Include report breakdown sorting fields.
	 * @return array<string,mixed> REST query arguments.
	 */
	private function work_selection_query( array $input, bool $entry_sort, bool $breakdown_sort = false ): array {
		$query = array(
			'search'        => $input['search'] ?? null,
			'activity_type' => $input['activity_type'] ?? null,
			'capacity'      => $input['capacity'] ?? null,
			'kind'          => $input['kind'] ?? null,
			'board_name'    => $input['board_name'] ?? null,
			'project_id'    => $input['project_id'] ?? null,
			'category_id'   => $input['category_id'] ?? null,
			'work_area_id'  => $input['work_area_id'] ?? null,
		);
		if ( $entry_sort ) {
			$query['sort_by'] = $input['sort_by'] ?? null;
			$query['order']   = $input['order'] ?? null;
		}
		if ( $breakdown_sort ) {
			$query['breakdown_sort_by'] = $input['breakdown_sort_by'] ?? null;
			$query['breakdown_order']   = $input['breakdown_order'] ?? null;
		}

		return $query;
	}

	private function statusUpdateBody( array $input ): array {
		$body = array( 'expected_version' => $input['expected_version'] );
		foreach ( array( 'label', 'color', 'is_active' ) as $field ) {
			if ( array_key_exists( $field, $input ) && null !== $input[ $field ] ) {
				$body[ $field ] = $input[ $field ];
			}
		}
		return $body;
	}

	private function truthyOptionalBody( array $body ): array {
		return array_filter( $body, fn( $value ): bool => $this->isTruthy( $value ) );
	}

	private function dependencyBody( array $body ): array {
		$result = array( 'predecessors' => $body['predecessors'] );
		if ( $this->isTruthy( $body['change_comment'] ?? null ) ) {
			$result['change_comment'] = $body['change_comment'];
		}
		return $result;
	}

	private function removeImplicitRecurrenceScope( array &$body, array $rawInput ): void {
		if ( ! array_key_exists( 'recurrence_scope', $rawInput ) ) {
			unset( $body['recurrence_scope'] );
		}
	}

	private function completionBody( array $input, bool $includeSupervisorMode ): array {
		$body = array(
			'actual_seconds' => $input['actual_seconds'] ?? null,
			'not_tracked'    => $this->isTruthy( $input['not_tracked'] ?? null ),
		);
		if ( $includeSupervisorMode ) {
			$body['no_personal_work'] = $this->isTruthy( $input['no_personal_work'] ?? null );
		}
		foreach ( array( 'change_comment', 'work_items', 'residual' ) as $field ) {
			if ( $this->isTruthy( $input[ $field ] ?? null ) ) {
				$body[ $field ] = $input[ $field ];
			}
		}
		return $body;
	}

	private function isTruthy( mixed $value ): bool {
		if ( null === $value || false === $value || 0 === $value || 0.0 === $value ) {
			return false;
		}
		if ( is_string( $value ) ) {
			return '' !== $value;
		}
		if ( is_array( $value ) ) {
			// JavaScript arrays and objects are truthy even when empty.
			return true;
		}
		return (bool) $value;
	}
}
