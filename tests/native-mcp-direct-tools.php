<?php

/** Focused request-contract checks using the actual native MCP classes. */

namespace {
	require_once dirname( __DIR__ ) . '/vendor/autoload.php';

	function get_current_user_id() {
		return 7;
	}

	if ( ! function_exists( '__' ) ) {
		function __( $text, $domain = null ) { unset( $domain ); return $text; }
	}
}

namespace Pandatask\Mcp {
	class RecordingRestClient extends RestClient {
		public array $calls = array();
		public bool $nextDryRun = false;
		/** @var array<string,array<int,int>> Task ids a board holds, keyed by board name then archived flag. */
		public array $boardTasks = array();

		public function __construct() {}

		public function request( array $options ): mixed {
			$this->calls[] = array( 'type' => 'request', 'options' => $options );
			if ( preg_match( '#^/boards/([^/]+)/tasks$#', (string) ( $options['path'] ?? '' ), $match ) ) {
				$archived = (int) ( $options['query']['archived'] ?? 0 );
				$ids      = $this->boardTasks[ rawurldecode( $match[1] ) ][ $archived ] ?? array();
				return array( 'tasks' => array_map( static fn( $id ) => array( 'id' => $id ), $ids ) );
			}
			return array( 'fixture' => 'request' );
		}

		public function mutate( array $options, bool $requestedDryRun = false ): mixed {
			$this->calls[] = array(
				'type'    => 'mutate',
				'options' => $options,
				'dry_run' => $requestedDryRun,
			);
			return array( 'fixture' => 'mutate' );
		}
	}
}

namespace {
	require_once dirname( __DIR__ ) . '/src/Mcp/DirectTools.php';

	use Pandatask\Mcp\DirectTools;
	use Pandatask\Mcp\RecordingRestClient;

	$failures = array();
	$assert = static function ( bool $condition, string $message ) use ( &$failures ): void {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};
	$assert_same = static function ( mixed $expected, mixed $actual, string $message ) use ( &$failures ): void {
		if ( $expected !== $actual ) {
			$failures[] = $message . ' Expected ' . var_export( $expected, true ) . ', received ' . var_export( $actual, true ) . '.';
		}
	};
	$last_call = static function ( RecordingRestClient $client ): array {
		$call = $client->calls[0] ?? null;
		if ( ! is_array( $call ) ) {
			throw new \RuntimeException( 'Expected a recorded REST call.' );
		}
		return $call;
	};

	$direct_names = array(
		'board_list', 'board_list_writable', 'user_search', 'task_list',
		'task_status_list', 'task_status_create', 'task_status_update', 'task_status_archive',
		'task_get', 'task_private_note_get', 'task_private_note_update', 'task_recurrence_get',
		'task_checklist_get', 'task_checklist_update', 'task_get_history', 'task_list_potential_parents',
		'task_create', 'task_update', 'task_delete', 'task_set_status', 'task_set_archived',
		'task_set_schedule', 'task_set_dependencies', 'task_create_subtask', 'task_move_preview',
		'task_move', 'task_reopen', 'task_follow_up_list', 'task_follow_up_create',
		'inbox_list', 'inbox_capture', 'inbox_set_state', 'inbox_discard', 'inbox_shared_with_me',
		'inbox_delegate_list', 'inbox_delegate_set', 'project_list', 'project_get',
		'project_workspace_get', 'project_reference_list', 'project_reference_add',
		'project_reference_update', 'project_reference_remove', 'project_reference_export',
		'project_reference_import', 'project_create', 'project_update', 'project_delete',
		'category_list', 'category_create', 'category_delete', 'category_update',
		'category_seed_defaults', 'comment_list', 'comment_create', 'comment_update',
		'comment_delete', 'report_get', 'batch_execute', 'task_complete', 'task_time_resolve',
		'task_time_log', 'task_work_get', 'work_log', 'work_list', 'work_get', 'work_update',
		'work_delete', 'work_type_list', 'work_type_create', 'work_type_update',
		'work_type_archive', 'work_report', 'work_log_sharing_get', 'work_log_sharing_update',
		'group_work_logs', 'group_work_log', 'group_work_report',
	);
	$composite_names = array(
		'connection_check', 'board_get_context', 'board_get_summary', 'board_deadline_review',
		'board_get_workload', 'daily_briefing', 'task_list_visible', 'task_set_assignments',
		'task_bulk_update', 'task_archive_completed', 'project_plan',
	);

	$assert_same( 78, count( $direct_names ), 'The direct catalog surface must contain 78 tools.' );
	$client = new RecordingRestClient();
	$tools  = new DirectTools( $client );
	foreach ( $direct_names as $name ) {
		$assert( $tools->supports( $name ), 'DirectTools must support ' . $name . '.' );
	}
	foreach ( $composite_names as $name ) {
		$assert( ! $tools->supports( $name ), 'DirectTools must leave composite tool ' . $name . ' to WorkflowTools.' );
	}

	$input = array(
		'board_name' => 'group_42', 'search' => 'needle', 'include_ids' => array( 7 ),
		'sort' => 'created_at_desc', 'archived' => false,
		'include_templates' => true, 'limit' => 25, 'offset' => 0, 'task_id' => 12,
		'project_id' => 9, 'category_id' => 8, 'id' => 8, 'comment_id' => 6, 'entry_id' => 5,
		'key' => 'in-progress', 'label' => 'Deep work', 'name' => 'New item',
		'color' => '#64748b', 'expected_version' => 2, 'idempotency_key' => 'direct-key-1',
		'dry_run' => false, 'content' => '<p>Private</p>', 'content_format' => 'html',
		'share_with_assignees' => true, 'share_with_supervisors' => false,
		'predecessor_ids' => array( 2 ), 'assigned_persons' => array( 7 ),
		'description' => 'Description', 'description_format' => 'plain',
		'reason' => 'Corrective rework', 'status' => 'in-progress',
		'owner_user_id' => 7, 'state' => 'reviewed', 'discarded' => true, 'delegates' => array( array( 'user_id' => 8, 'role' => 'triager' ) ),
		'relation_type' => 'included', 'reference_key' => 'reference-1',
		'version' => 1, 'references' => array(), 'comment_text' => 'Comment',
		'period' => 'this_week', 'actions' => array(), 'actual_seconds' => 600,
		'not_tracked' => false, 'no_personal_work' => false, 'activity_type' => 'deep_work',
		'duration_seconds' => 900, 'work_date' => '2026-09-20', 'title' => 'Focused work',
		'notes' => 'Details', 'capacity' => 'volunteer', 'allocations' => array(
			array( 'task_id' => 12, 'seconds' => 900 ),
		),
	);

	$inputs = array_fill_keys( $direct_names, $input );
	$inputs['board_list_writable'] = array();
	$inputs['task_get'] = array( 'task_id' => 12 );
	$inputs['task_private_note_get'] = array( 'task_id' => 12 );
	$inputs['task_checklist_get'] = array( 'task_id' => 12 );
	$inputs['task_get_history'] = array( 'task_id' => 12 );
	$inputs['task_follow_up_list'] = array( 'task_id' => 12 );
	$inputs['task_work_get'] = array( 'task_id' => 12 );
	$inputs['work_get'] = array( 'entry_id' => 5 );
	$inputs['work_type_list'] = array();
	$inputs['inbox_shared_with_me'] = array();
	$inputs['inbox_delegate_list'] = array();
	$inputs['comment_list'] = array( 'task_id' => 12 );
	$inputs['project_get'] = array( 'project_id' => 9 );
	$inputs['project_workspace_get'] = array( 'project_id' => 9 );
	$inputs['project_reference_list'] = array( 'project_id' => 9 );
	$inputs['project_reference_export'] = array( 'project_id' => 9 );
	$inputs['category_list'] = array( 'board_name' => 'group_42' );
	$inputs['report_get'] = array( 'board_name' => 'group_42', 'period' => 'this_week' );
	$inputs['work_report'] = array();
	$inputs['work_list'] = array(
		'start_date' => '2026-09-01', 'end_date' => '2026-09-30', 'search' => 'weekly review',
		'activity_type' => 'research', 'capacity' => 'volunteer', 'kind' => 'entry',
		'board_name' => 'group_42', 'project_id' => 19, 'category_id' => 8, 'sort_by' => 'duration_seconds', 'order' => 'desc',
		'limit' => 25, 'offset' => 5,
	);
	$inputs['work_report'] = array(
		'period' => 'custom', 'start_date' => '2026-09-01', 'end_date' => '2026-09-30',
		'search' => 'weekly review', 'activity_type' => 'research', 'capacity' => 'volunteer',
		'kind' => 'entry', 'board_name' => 'group_42', 'project_id' => 19, 'category_id' => 8,
		'breakdown_sort_by' => 'name', 'breakdown_order' => 'asc',
	);
	$inputs['work_log_sharing_get'] = array();
	$inputs['work_log_sharing_update'] = array(
		'group_ids' => array( 42, 43 ), 'dry_run' => true, 'idempotency_key' => 'sharing-replace-1', 'response_mode' => 'full',
	);
	$inputs['group_work_logs'] = array(
		'group_id' => 42, 'period' => 'custom', 'start_date' => '2026-09-01', 'end_date' => '2026-09-30',
	);
	$inputs['group_work_log'] = array(
		'group_id' => 42, 'user_id' => 11, 'period' => 'custom', 'start_date' => '2026-09-01', 'end_date' => '2026-09-30',
		'search' => 'weekly review', 'activity_type' => 'research', 'capacity' => 'volunteer', 'kind' => 'entry',
		'board_name' => 'group_42', 'project_id' => 19, 'category_id' => 8, 'sort_by' => 'work_date', 'order' => 'asc',
		'limit' => 20, 'offset' => 10, 'include_report' => false,
	);
	$inputs['group_work_report'] = array(
		'group_id' => 42, 'user_id' => 11, 'period' => 'custom', 'start_date' => '2026-09-01', 'end_date' => '2026-09-30',
		'search' => 'weekly review', 'activity_type' => 'research', 'capacity' => 'volunteer', 'kind' => 'entry',
		'board_name' => 'group_42', 'project_id' => 19, 'category_id' => 8, 'breakdown_sort_by' => 'name', 'breakdown_order' => 'asc',
	);
	$inputs['work_type_update'] = array( 'key' => 'deep_work', 'label' => 'Deep work', 'dry_run' => false );
	$inputs['work_type_archive'] = array( 'key' => 'deep_work', 'dry_run' => false );

	$expected_routes = array(
		'board_list' => array( 'GET', '/boards' ), 'board_list_writable' => array( 'GET', '/users/me/boards' ),
		'user_search' => array( 'GET', '/users' ), 'task_list' => array( 'GET', '/boards/group_42/tasks' ),
		'task_status_list' => array( 'GET', '/boards/group_42/statuses' ),
		'task_status_create' => array( 'POST', '/boards/group_42/statuses' ),
		'task_status_update' => array( 'POST', '/boards/group_42/statuses/in-progress' ),
		'task_status_archive' => array( 'POST', '/boards/group_42/statuses/in-progress' ),
		'task_get' => array( 'GET', '/tasks/12' ), 'task_private_note_get' => array( 'GET', '/tasks/12/private-note' ),
		'task_private_note_update' => array( 'POST', '/tasks/12/private-note' ),
		'task_recurrence_get' => array( 'GET', '/tasks/12/recurrence' ), 'task_checklist_get' => array( 'GET', '/tasks/12/checklist' ),
		'task_checklist_update' => array( 'POST', '/tasks/12/checklist' ), 'task_get_history' => array( 'GET', '/tasks/12/history' ),
		'task_list_potential_parents' => array( 'GET', '/boards/group_42/potential-parents' ),
		'task_create' => array( 'POST', '/boards/group_42/tasks' ), 'task_update' => array( 'PATCH', '/tasks/12' ),
		'task_delete' => array( 'DELETE', '/tasks/12' ), 'task_set_status' => array( 'PATCH', '/tasks/12' ),
		'task_set_archived' => array( 'PATCH', '/tasks/12' ), 'task_set_schedule' => array( 'PATCH', '/tasks/12' ),
		'task_set_dependencies' => array( 'PATCH', '/tasks/12' ), 'task_create_subtask' => array( 'POST', '/boards/group_42/tasks' ),
		'task_move_preview' => array( 'POST', '/tasks/12/move-preview' ), 'task_move' => array( 'POST', '/tasks/12/move' ),
		'task_reopen' => array( 'POST', '/tasks/12/reopen' ), 'task_follow_up_list' => array( 'GET', '/tasks/12/follow-ups' ),
		'task_follow_up_create' => array( 'POST', '/tasks/12/follow-ups' ), 'inbox_list' => array( 'GET', '/users/7/inbox' ),
		'inbox_capture' => array( 'POST', '/users/7/inbox' ), 'inbox_set_state' => array( 'POST', '/tasks/12/inbox-state' ),
		'inbox_discard' => array( 'POST', '/tasks/12/inbox-discard' ),
		'inbox_shared_with_me' => array( 'GET', '/users/me/inbox/shared-with-me' ), 'inbox_delegate_list' => array( 'GET', '/users/me/inbox/delegates' ),
		'inbox_delegate_set' => array( 'PUT', '/users/me/inbox/delegates' ), 'project_list' => array( 'GET', '/boards/group_42/projects' ),
		'project_get' => array( 'GET', '/projects/9' ), 'project_workspace_get' => array( 'GET', '/projects/9/workspace' ),
		'project_reference_list' => array( 'GET', '/projects/9/references' ), 'project_reference_add' => array( 'POST', '/projects/9/references' ),
		'project_reference_update' => array( 'PATCH', '/projects/9/references/reference-1' ), 'project_reference_remove' => array( 'DELETE', '/projects/9/references/reference-1' ),
		'project_reference_export' => array( 'GET', '/projects/9/references/export' ), 'project_reference_import' => array( 'POST', '/projects/9/references/import' ),
		'project_create' => array( 'POST', '/boards/group_42/projects' ), 'project_update' => array( 'PATCH', '/projects/9' ),
		'project_delete' => array( 'DELETE', '/projects/9' ), 'category_list' => array( 'GET', '/boards/group_42/categories' ),
		'category_create' => array( 'POST', '/boards/group_42/categories' ), 'category_delete' => array( 'DELETE', '/categories/8' ),
		'category_update' => array( 'POST', '/categories/8' ), 'category_seed_defaults' => array( 'POST', '/boards/group_42/categories/defaults' ),
		'comment_list' => array( 'GET', '/tasks/12/comments' ), 'comment_create' => array( 'POST', '/tasks/12/comments' ),
		'comment_update' => array( 'PATCH', '/comments/6' ), 'comment_delete' => array( 'DELETE', '/comments/6' ),
		'report_get' => array( 'GET', '/boards/group_42/report' ), 'batch_execute' => array( 'POST', '/batch' ),
		'task_complete' => array( 'POST', '/tasks/12/complete' ), 'task_time_resolve' => array( 'POST', '/tasks/12/time-resolution' ),
		'task_time_log' => array( 'POST', '/users/me/work-entries' ), 'task_work_get' => array( 'GET', '/tasks/12/work' ),
		'work_log' => array( 'POST', '/users/me/work-entries' ), 'work_list' => array( 'GET', '/users/me/work-entries' ),
		'work_get' => array( 'GET', '/work-entries/5' ), 'work_update' => array( 'PATCH', '/work-entries/5' ),
		'work_delete' => array( 'DELETE', '/work-entries/5' ), 'work_type_list' => array( 'GET', '/work/activity-types' ),
		'work_type_create' => array( 'POST', '/work/activity-types' ), 'work_type_update' => array( 'PATCH', '/work/activity-types/deep_work' ),
		'work_type_archive' => array( 'DELETE', '/work/activity-types/deep_work' ), 'work_report' => array( 'GET', '/users/me/work-report' ),
		'work_log_sharing_get' => array( 'GET', '/users/me/work-log-sharing' ),
		'work_log_sharing_update' => array( 'PUT', '/users/me/work-log-sharing' ),
		'group_work_logs' => array( 'GET', '/groups/42/work-logs' ),
		'group_work_log' => array( 'GET', '/groups/42/work-logs/11' ),
		'group_work_report' => array( 'GET', '/groups/42/work-logs/11/report' ),
	);

	foreach ( $direct_names as $name ) {
		$before = count( $client->calls );
		try {
			$tools->execute( $name, $inputs[ $name ] );
		} catch ( \Throwable $error ) {
			$failures[] = $name . ' threw during route/method coverage: ' . $error->getMessage();
			continue;
		}
		$call = $client->calls[ $before ] ?? null;
		$assert( is_array( $call ), $name . ' must issue one REST call.' );
		if ( ! is_array( $call ) ) {
			continue;
		}
		$options = $call['options'];
		$actual_method = $options['method'] ?? 'GET';
		$assert_same( $expected_routes[ $name ][0], $actual_method, $name . ' method mismatch.' );
		$assert_same( $expected_routes[ $name ][1], $options['path'] ?? null, $name . ' route mismatch.' );
		if ( in_array( $name, array( 'work_list', 'work_report', 'group_work_log', 'group_work_report' ), true ) ) {
			$assert_same( 19, $options['query']['project_id'] ?? null, $name . ' must forward project_id to REST unchanged.' );
		}
	}

	foreach ( array( 'work_list', 'work_report', 'group_work_log', 'group_work_report' ) as $name ) {
		$client->calls = array();
		$zero_project_input = $inputs[ $name ];
		$zero_project_input['project_id'] = 0;
		$tools->execute( $name, $zero_project_input );
		$assert_same( 0, $last_call( $client )['options']['query']['project_id'] ?? null, $name . ' must preserve project_id=0 for REST to reject instead of becoming unfiltered.' );
	}

	// inbox_list asks for open items by default and keeps all explicit.
	$client->calls = array();
	$tools->execute( 'inbox_list', array() );
	$inbox_list_default = $last_call( $client )['options'];
	$assert_same( '/users/me/inbox', $inbox_list_default['path'] ?? null, 'inbox_list without an owner must use the current user inbox.' );
	$assert_same( 'open', $inbox_list_default['query']['status'] ?? null, 'inbox_list must default to open items.' );
	$client->calls = array();
	$tools->execute( 'inbox_list', array( 'status' => 'all' ) );
	$assert_same( 'all', $last_call( $client )['options']['query']['status'] ?? null, 'inbox_list must still accept status=all.' );

	// inbox_discard posts a boolean discarded flag so the same tool restores too.
	foreach ( array( true, false ) as $discarded ) {
		$client->calls = array();
		$tools->execute( 'inbox_discard', array( 'task_id' => 12, 'discarded' => $discarded, 'dry_run' => false ) );
		$discard_call = $last_call( $client );
		$assert_same( 'POST', $discard_call['options']['method'] ?? null, 'inbox_discard must use POST.' );
		$assert_same( '/tasks/12/inbox-discard', $discard_call['options']['path'] ?? null, 'inbox_discard must target the inbox-discard route.' );
		$assert_same( array( 'discarded' => $discarded ), $discard_call['options']['body'] ?? null, 'inbox_discard must send the boolean discarded value unchanged.' );
	}

	// Private notes are compare-and-set mutations and never carry replay keys.
	$client->calls = array();
	$tools->execute(
		'task_private_note_update',
		array(
			'task_id' => 12, 'content' => '**Private**', 'content_format' => 'markdown',
			'share_with_assignees' => true, 'share_with_supervisors' => false,
			'expected_version' => 4, 'dry_run' => false, 'idempotency_key' => 'must-not-forward',
		)
	);
	$note = $last_call( $client )['options'];
	$assert( ! array_key_exists( 'idempotencyKey', $note ), 'Private note updates must not forward an idempotency key.' );
	$assert( is_string( $note['body']['content'] ?? null ) && '' !== $note['body']['content'], 'Private note body must retain converted content.' );
	$assert_same( true, $note['body']['share_with_assignees'], 'Private note assignee sharing flag was lost.' );
	$assert_same( false, $note['body']['share_with_supervisors'], 'Private note supervisor sharing flag was lost.' );
	$assert_same( 4, $note['body']['expected_version'], 'Private note CAS version was lost.' );

	// Default recurrence scope is a schema convenience and must not reach REST.
	$client->calls = array();
	$tools->execute(
		'task_checklist_update',
		array( 'task_id' => 12, 'expected_version' => 3, 'items' => array(), 'recurrence_scope' => 'this', 'dry_run' => false ),
		array()
	);
	$checklist_call = $last_call( $client );
	$assert( ! array_key_exists( 'recurrence_scope', $checklist_call['options']['body'] ), 'Checklist default recurrence scope must be omitted.' );
	$client->calls = array();
	$tools->execute(
		'task_checklist_update',
		array( 'task_id' => 12, 'expected_version' => 3, 'items' => array(), 'recurrence_scope' => 'future', 'expected_series_version' => 2, 'dry_run' => false ),
		array( 'recurrence_scope' => 'future' )
	);
	$assert_same( 'future', $last_call( $client )['options']['body']['recurrence_scope'], 'Explicit checklist recurrence scope must be retained.' );

	// History paging inputs forward to REST unchanged (I-20).
	$client->calls = array();
	$tools->execute( 'task_get_history', array( 'task_id' => 12, 'limit' => 10, 'before_id' => 99 ) );
	$history_call = $last_call( $client )['options'];
	$assert_same( '/tasks/12/history', $history_call['path'] ?? null, 'History paging must keep the history route.' );
	$assert_same( 10, $history_call['query']['limit'] ?? null, 'History limit must forward to REST unchanged.' );
	$assert_same( 99, $history_call['query']['before_id'] ?? null, 'History before_id cursor must forward to REST unchanged.' );

	// Clearable schedule fields and empty dependency sets are meaningful values.
	$client->calls = array();
	$tools->execute( 'task_set_schedule', array( 'task_id' => 12, 'start_date' => '', 'deadline' => '', 'dry_run' => false ) );
	$schedule_body = $last_call( $client )['options']['body'];
	$assert_same( '', $schedule_body['start_date'], 'Schedule must preserve an explicit empty start date.' );
	$assert_same( '', $schedule_body['deadline'], 'Schedule must preserve an explicit empty deadline.' );
	$client->calls = array();
	$tools->execute( 'task_set_dependencies', array( 'task_id' => 12, 'predecessor_ids' => array(), 'dry_run' => false ) );
	$assert_same( array(), $last_call( $client )['options']['body']['predecessors'], 'Dependency updates must preserve an empty replacement set.' );

	// Work tools retain split allocation targets and task_time_log creates its
	// one-task allocation from the duration shorthand.
	$client->calls = array();
	$tools->execute(
		'work_log',
		array(
			'title' => 'Split', 'activity_type' => 'deep_work', 'work_date' => '2026-09-20',
			'duration_seconds' => 3600, 'allocations' => array(
				array( 'task_id' => 12, 'seconds' => 1800 ),
				array( 'board_name' => 'group_42', 'seconds' => 900, 'context' => 'occurrence' ),
			), 'dry_run' => false,
		)
	);
	$work_log_body = $last_call( $client )['options']['body'];
	$assert_same( 2, count( $work_log_body['allocations'] ), 'work_log must preserve every explicit allocation.' );
	$assert( ! array_key_exists( 'notes', $work_log_body ), 'work_log must omit absent optional notes.' );
	$client->calls = array();
	$tools->execute( 'task_time_log', array( 'task_id' => 12, 'duration_seconds' => 600, 'activity_type' => 'deep_work', 'dry_run' => false ) );
	$assert_same( array( array( 'task_id' => 12, 'seconds' => 600 ) ), $last_call( $client )['options']['body']['allocations'], 'task_time_log allocation transform is incorrect.' );
	$client->calls = array();
	$tools->execute( 'task_complete', array( 'task_id' => 12, 'actual_seconds' => 0, 'work_items' => array(), 'residual' => array(), 'dry_run' => false ) );
	$completion_body = $last_call( $client )['options']['body'];
	$assert( array_key_exists( 'work_items', $completion_body ), 'task_complete must preserve an explicitly supplied empty work_items array.' );
	$assert( array_key_exists( 'residual', $completion_body ), 'task_complete must preserve an explicitly supplied empty residual object.' );
	$client->calls = array();
	$tools->execute( 'work_update', array( 'entry_id' => 5, 'capacity' => null, 'allocations' => array(), 'dry_run' => false ) );
	$work_update_body = $last_call( $client )['options']['body'];
	$assert_same( null, $work_update_body['capacity'], 'work_update must preserve a nullable capacity clear.' );
	$assert_same( array(), $work_update_body['allocations'], 'work_update must preserve an empty allocation replacement.' );

	// Dry-run is passed to RestClient so its global default and preview contract
	// remain authoritative.
	$client->calls = array();
	$tools->execute( 'task_reopen', array( 'task_id' => 12, 'status' => 'in-progress', 'reason' => 'Correction', 'dry_run' => true ) );
	$assert_same( true, $last_call( $client )['dry_run'], 'Mutation dry_run must reach RestClient::mutate().' );

	// Compare high-risk request shapes with fixed native contract fixtures.
	$contract_cases = array(
		array( 'name' => 'work_list', 'input' => $inputs['work_list'] ),
		array( 'name' => 'work_report', 'input' => $inputs['work_report'] ),
		array( 'name' => 'work_log_sharing_get', 'input' => array() ),
		array(
			'name' => 'work_log_sharing_update',
			'input' => array( 'group_ids' => array( 42, 43 ), 'dry_run' => true, 'idempotency_key' => 'sharing-replace-1' ),
		),
		array(
			'name' => 'group_work_logs',
			'input' => array( 'group_id' => 42, 'period' => 'custom', 'start_date' => '2026-09-01', 'end_date' => '2026-09-30' ),
		),
		array( 'name' => 'group_work_log', 'input' => $inputs['group_work_log'] ),
		array( 'name' => 'group_work_report', 'input' => $inputs['group_work_report'] ),
		array(
			'name' => 'task_private_note_update',
			'input' => array(
				'task_id' => 12, 'content' => '<p>Private</p>', 'content_format' => 'html',
				'share_with_assignees' => true, 'share_with_supervisors' => false,
				'expected_version' => 4, 'dry_run' => false,
			),
		),
		array(
			'name' => 'task_checklist_update',
			'input' => array(
				'task_id' => 12, 'expected_version' => 3, 'items' => array(),
				'dry_run' => false, 'idempotency_key' => 'checklist-diff-1',
			),
		),
		array(
			'name' => 'task_set_schedule',
			'input' => array( 'task_id' => 12, 'start_date' => '', 'deadline' => '', 'dry_run' => false ),
		),
		array(
			'name' => 'task_recurrence_get',
			'input' => array( 'task_id' => 12, 'limit' => 10, 'before_sequence' => 3 ),
		),
		array(
			'name' => 'task_time_log',
			'input' => array(
				'task_id' => 12, 'duration_seconds' => 600, 'activity_type' => 'deep_work',
				'work_date' => '2026-09-20', 'title' => 'Focused', 'notes' => 'Details',
				'capacity' => 'volunteer', 'dry_run' => false, 'idempotency_key' => 'time-log-diff-1',
			),
		),
		array(
			'name' => 'work_log',
			'input' => array(
				'title' => 'Split', 'notes' => 'Details', 'activity_type' => 'deep_work',
				'work_date' => '2026-09-20', 'duration_seconds' => 3600, 'capacity' => 'volunteer',
				'allocations' => array(
					array( 'task_id' => 12, 'seconds' => 1800 ),
					array( 'board_name' => 'group_42', 'seconds' => 900 ),
				),
				'dry_run' => false, 'idempotency_key' => 'work-log-diff-1',
			),
		),
		array(
			'name' => 'work_update',
			'input' => array(
				'entry_id' => 5, 'capacity' => null, 'allocations' => array(),
				'dry_run' => false, 'idempotency_key' => 'work-update-diff-1',
			),
		),
	);
	$contract_fixture = json_decode(
		file_get_contents( __DIR__ . '/fixtures/native-mcp-contracts/direct-tools.json' ),
		true,
		512,
		JSON_THROW_ON_ERROR
	);
	$contract_client = new RecordingRestClient();
	$contract_tools  = new DirectTools( $contract_client );
	$normalize_query = static function ( array $query ): array {
		foreach ( $query as $key => $value ) {
			if ( null === $value || '' === $value ) {
				unset( $query[ $key ] );
			} elseif ( is_array( $value ) ) {
				$query[ $key ] = array_map( static fn( $item ): string => (string) $item, $value );
			} elseif ( is_bool( $value ) ) {
				$query[ $key ] = $value ? 'true' : 'false';
			} elseif ( null !== $value ) {
				$query[ $key ] = (string) $value;
			}
		}
		return $query;
	};
	$sharing_update_call = null;
	foreach ( $contract_cases as $case ) {
		$contract_client->calls = array();
		$contract_tools->execute( $case['name'], $case['input'] );
		$call    = $last_call( $contract_client );
		$options = $call['options'];
		if ( 'work_log_sharing_update' === $case['name'] ) {
			$sharing_update_call = $call;
		}
		$actual = array(
			'method'         => $options['method'] ?? 'GET',
			'path'           => $options['path'],
			'query'          => $normalize_query( $options['query'] ?? array() ),
			'body'           => $options['body'] ?? null,
			'idempotencyKey' => $options['idempotencyKey'] ?? null,
		);
		$assert( array_key_exists( $case['name'], $contract_fixture ), 'Missing fixed request contract for ' . $case['name'] . '.' );
		$assert_same( $contract_fixture[ $case['name'] ] ?? null, $actual, 'Native request contract mismatch for ' . $case['name'] . '.' );
	}
	$assert_same( true, $sharing_update_call['dry_run'] ?? null, 'Sharing replacement dry_run must reach RestClient::mutate().' );
	$assert_same( array( 'group_ids' => array( 42, 43 ) ), $sharing_update_call['options']['body'] ?? null, 'Sharing replacement must send the complete caller-supplied group set only.' );

	$path_client = new \Pandatask\Mcp\RestClient(
		new \Pandatask\Mcp\Config( array( 'siteUrl' => 'https://example.test', 'apiBaseUrl' => 'https://example.test/wp-json/pandatask/v1' ) )
	);
	foreach ( array( '/groups/42/work-logs', '/groups/42/work-logs/11', '/groups/42/work-logs/11/report' ) as $path ) {
		$assert( str_starts_with( $path_client->buildUrl( $path ), 'https://example.test/wp-json/pandatask/v1' . $path ), 'RestClient must accept internal group work-log route ' . $path . '.' );
	}
	foreach ( array( '/external/redirect', '/groups/42/../../users/1', 'https://evil.test/groups/42/work-logs' ) as $invalid_path ) {
		try {
			$path_client->buildUrl( $invalid_path );
			$failures[] = 'RestClient must reject invalid internal path ' . $invalid_path . '.';
		} catch ( \InvalidArgumentException $error ) {
			$assert( false !== strpos( $error->getMessage(), 'Invalid internal Pandatask REST path' ), 'Rejected path must fail through the route allowlist.' );
		}
	}

	// Custom-named boards need an explicit allow_custom_board opt-in (R-04).
	$custom_client = new RecordingRestClient();
	$custom_tools  = new DirectTools( $custom_client );
	$custom_input  = array_merge( $input, array( 'board_name' => 'project_alpha' ) );
	unset( $custom_input['allow_custom_board'] );
	try {
		$custom_tools->execute( 'task_create', $custom_input );
		$failures[] = 'task_create on a custom board without allow_custom_board must be refused.';
	} catch ( \Pandatask\Mcp\ApiException $error ) {
		$assert_same( 'pandatask_custom_board_not_allowed', $error->apiCode, 'Custom-board refusal must use the pandatask_custom_board_not_allowed code.' );
		$assert_same( 422, $error->status, 'Custom-board refusal must carry HTTP status 422.' );
	}
	$custom_writes = static fn( $client ) => array_filter( $client->calls, static fn( $call ) => 'mutate' === $call['type'] );
	$assert( array() === $custom_writes( $custom_client ), 'A refused custom-board task_create must not write.' );
	$assert( 2 === count( $custom_client->calls ) && '/boards/project_alpha/tasks' === $custom_client->calls[0]['options']['path'], 'A custom board without the flag is checked with two read-only task lookups (open and archived).' );
	try {
		$custom_tools->execute( 'category_create', $custom_input );
		$failures[] = 'category_create on a custom board without allow_custom_board must be refused.';
	} catch ( \Pandatask\Mcp\ApiException $error ) {
		$assert_same( 'pandatask_custom_board_not_allowed', $error->apiCode, 'Custom-board category refusal must use the pandatask_custom_board_not_allowed code.' );
	}
	$assert( array() === $custom_writes( $custom_client ), 'A refused custom-board category_create must not write.' );

	// With the flag, a new custom board is created and no lookup is needed.
	$custom_client->calls = array();
	$custom_tools->execute( 'task_create', array_merge( $custom_input, array( 'allow_custom_board' => true ) ) );
	$assert( 1 === count( $custom_client->calls ), 'task_create on a new custom board with allow_custom_board must reach REST once.' );
	$assert( ! array_key_exists( 'allow_custom_board', $custom_client->calls[0]['options']['body'] ?? array() ), 'allow_custom_board must not be forwarded in the REST body.' );

	// An existing custom board (open or archived-only tasks) needs no flag (the maintainer, 13 December 2026).
	foreach ( array( 'open' => array( 0 => array( 11 ) ), 'archived only' => array( 1 => array( 12 ) ) ) as $label => $held ) {
		$existing_client             = new RecordingRestClient();
		$existing_client->boardTasks = array( 'project_alpha' => $held );
		$existing_tools              = new DirectTools( $existing_client );
		$existing_tools->execute( 'task_create', $custom_input );
		$writes = array_values( $custom_writes( $existing_client ) );
		$assert( 1 === count( $writes ), 'task_create on an existing custom board (' . $label . ') without the flag must be written.' );
		$assert( ! array_key_exists( 'allow_custom_board', $writes[0]['options']['body'] ?? array() ), 'The flag must not be forwarded for an existing custom board (' . $label . ').' );
	}

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "Native MCP direct-tool tests passed.\n";
}
