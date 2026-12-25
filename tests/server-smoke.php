<?php
/**
 * Read-only server smoke test for a deployed Pandatask build.
 *
 * Run with: wp eval-file /path/to/server-smoke.php --path=/path/to/wordpress
 */

use Pandatask\Http\Rest\V1\Support\RequestHelper;
use Pandatask\Application\Project\ProjectService;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\TaskRepository;

if ( ! defined( 'ABSPATH' ) || ! class_exists( TaskRepository::class ) ) {
    WP_CLI::error( 'WordPress and Pandatask must be loaded.' );
}

global $wpdb;

if ( 0 === did_action( 'rest_api_init' ) ) {
    do_action( 'rest_api_init' );
}

$failures = array();
$result   = array(
    'plugin_version' => defined( 'PANDAT69_VERSION' ) ? PANDAT69_VERSION : null,
    'db_version'     => get_option( 'pandat69_db_version' ),
);

$non_admins = get_users(
    array(
        'role__not_in' => array( 'administrator' ),
        'number'       => 1,
    )
);

if ( empty( $non_admins ) ) {
    $failures[] = 'No non-administrator account was available for the batch authorization probe.';
} else {
    wp_set_current_user( (int) $non_admins[0]->ID );

    $batch_request = new WP_REST_Request( 'POST', '/pandatask/v1/batch' );
    $batch_request->set_body_params(
        array(
            'actions' => array(
                array( 'action' => 'unknown_noop' ),
            ),
        )
    );
    $batch_response       = rest_do_request( $batch_request );
    $result['batch_auth'] = array(
        'user_id' => (int) $non_admins[0]->ID,
        'roles'   => array_values( $non_admins[0]->roles ),
        'status'  => $batch_response->get_status(),
    );

    if ( 403 !== $batch_response->get_status() ) {
        $failures[] = 'The batch route did not reject a non-administrator with HTTP 403.';
    }
}

add_shortcode(
    'pandatask_smoke_shortcode',
    static function () {
        return 'SHORTCODE_EXECUTED';
    }
);

$rendered_task = RequestHelper::renderTask(
    (object) array(
        'description' => '<script>alert(1)</script>[pandatask_smoke_shortcode]',
    )
);
remove_shortcode( 'pandatask_smoke_shortcode' );

$result['content_rendering'] = array(
    'script_removed'     => false === stripos( $rendered_task->description_rendered, '<script' ),
    'shortcode_inert'    => false === strpos( $rendered_task->description_rendered, 'SHORTCODE_EXECUTED' ),
    'shortcode_preserved' => false !== strpos( $rendered_task->description_rendered, '[pandatask_smoke_shortcode]' ),
);

if ( ! $result['content_rendering']['script_removed'] || ! $result['content_rendering']['shortcode_inert'] ) {
    $failures[] = 'Task rendering did not preserve the no-script/no-shortcode invariant.';
}

$admins = get_users(
    array(
        'role'   => 'administrator',
        'number' => 1,
    )
);

if ( empty( $admins ) ) {
    $failures[] = 'No administrator account was available for the repository performance probe.';
} else {
    $admin_id = (int) $admins[0]->ID;
    wp_set_current_user( $admin_id );

    $status_route = '/pandatask/v1/boards/user_' . $admin_id . '/statuses';
    $status_response = rest_do_request( new WP_REST_Request( 'GET', $status_route ) );
    $status_data = $status_response->get_data();
    $status_keys = is_array( $status_data ) ? wp_list_pluck( $status_data['statuses'] ?? array(), 'key' ) : array();
    $result['task_statuses'] = array(
        'status' => $status_response->get_status(),
        'can_manage' => $status_data['can_manage'] ?? false,
        'default_keys_present' => empty( array_diff( array( 'pending', 'in-progress', 'blocked', 'deferred', 'done' ), $status_keys ) ),
    );
    if ( 200 !== $status_response->get_status() || ! $result['task_statuses']['can_manage'] || ! $result['task_statuses']['default_keys_present'] ) {
        $failures[] = 'Board statuses did not return the five default keys and management permission through the site REST policy.';
    }

    // Valid REST arguments with an empty label reach application validation
    // without creating a status, also exercising the site-level write gate.
    $status_invalid_request = new WP_REST_Request( 'POST', $status_route );
    $status_invalid_request->set_header( 'Content-Type', 'application/json' );
    $status_invalid_request->set_body( wp_json_encode( array( 'label' => ' ', 'color' => '#123456' ) ) );
    $status_invalid_response = rest_do_request( $status_invalid_request );
    $status_invalid_data = $status_invalid_response->get_data();
    $result['task_status_write_gate'] = array(
        'status' => $status_invalid_response->get_status(),
        'code' => $status_invalid_data['code'] ?? null,
    );
    if ( 422 !== $status_invalid_response->get_status() || 'rest_invalid_param' !== $result['task_status_write_gate']['code'] ) {
        $failures[] = 'The status create route did not reach non-mutating application validation through the site REST policy.';
    }

    $tasks_table = DatabaseContext::getDbPrefix() . 'tasks';
    $board_name  = $wpdb->get_var(
        "SELECT board_name FROM {$tasks_table} WHERE archived = 0 GROUP BY board_name ORDER BY COUNT(*) DESC LIMIT 1"
    );

    if ( $board_name ) {
        $query_start = $wpdb->num_queries;
        $time_start  = microtime( true );
        $tasks       = ( new TaskRepository() )->findForBoard( $board_name );

        $result['largest_board'] = array(
            'board'   => $board_name,
            'tasks'   => count( $tasks ),
            'queries' => $wpdb->num_queries - $query_start,
            'ms'      => round( ( microtime( true ) - $time_start ) * 1000, 1 ),
        );

        $tasks_request  = new WP_REST_Request( 'GET', '/pandatask/v1/boards/' . rawurlencode( $board_name ) . '/tasks' );
        $tasks_response = rest_do_request( $tasks_request );
        $tasks_data     = $tasks_response->get_data();

        $result['task_rest'] = array(
            'status' => $tasks_response->get_status(),
            'tasks'  => is_array( $tasks_data ) && isset( $tasks_data['tasks'] ) && is_array( $tasks_data['tasks'] )
                ? count( $tasks_data['tasks'] )
                : null,
        );

        if ( 200 !== $tasks_response->get_status() || null === $result['task_rest']['tasks'] ) {
            $failures[] = 'The largest board task REST request did not return a task collection.';
        }

        $page_request = new WP_REST_Request( 'GET', '/pandatask/v1/boards/' . rawurlencode( $board_name ) . '/tasks' );
        $page_request->set_query_params( array( 'limit' => 1, 'offset' => 0, 'status_filter' => '' ) );
        $page_response = rest_do_request( $page_request );
        $page_data = $page_response->get_data();
        $result['pagination_probe'] = is_array( $page_data ) ? ( $page_data['pagination'] ?? null ) : null;

        if (
            200 !== $page_response->get_status()
            || ! is_array( $result['pagination_probe'] )
            || 1 !== (int) ( $result['pagination_probe']['returned'] ?? 0 )
            || ( (int) $result['largest_board']['tasks'] > 1 && empty( $result['pagination_probe']['has_more'] ) )
        ) {
            $failures[] = 'Bounded task pagination did not expose an exact look-ahead result.';
        }
    }

    $project_query_start = $wpdb->num_queries;
    $project_time_start  = microtime( true );
    $workspace_projects  = ( new ProjectService() )->getProjects( 'user_' . $admin_id );
    $workspace_ids       = array_map( 'intval', wp_list_pluck( $workspace_projects, 'id' ) );

    $result['personal_workspace_projects'] = array(
        'user_id'       => $admin_id,
        'projects'      => count( $workspace_projects ),
        'group_projects' => count(
            array_filter(
                $workspace_projects,
                static function ( $project ) {
                    return 'group' === ( $project->board_scope ?? '' );
                }
            )
        ),
        'queries'       => $wpdb->num_queries - $project_query_start,
        'ms'            => round( ( microtime( true ) - $project_time_start ) * 1000, 1 ),
        'duplicate_ids' => count( $workspace_ids ) - count( array_unique( $workspace_ids ) ),
    );

    if ( $result['personal_workspace_projects']['duplicate_ids'] > 0 ) {
        $failures[] = 'The personal workspace returned a project more than once.';
    }

    $projects_table = DatabaseContext::getDbPrefix() . 'projects';
    $flow_project_id = ! empty( $workspace_ids )
        ? (int) $workspace_ids[0]
        : (int) $wpdb->get_var( "SELECT id FROM {$projects_table} ORDER BY id LIMIT 1" );
    if ( $flow_project_id > 0 ) {
        $flow_route = '/pandatask/v1/projects/' . $flow_project_id . '/flow-layout';
        $flow_response = rest_do_request( new WP_REST_Request( 'GET', $flow_route ) );
        $flow_data = $flow_response->get_data();
        $result['flow_layout_read'] = array(
            'status' => $flow_response->get_status(),
            'valid_snapshot' => is_array( $flow_data )
                && $flow_project_id === (int) ( $flow_data['project_id'] ?? 0 )
                && isset( $flow_data['revision'], $flow_data['density'], $flow_data['positions'], $flow_data['accents'] )
                && in_array( $flow_data['density'], array( 'expanded', 'compact' ), true ),
        );
        if ( 200 !== $flow_response->get_status() || ! $result['flow_layout_read']['valid_snapshot'] ) {
            $failures[] = 'The Flow layout read route did not return its complete snapshot through the site REST policy.';
        }

        // An invalid body must reach validation without writing a layout. This
        // also catches a site-level policy registry missing the new save route.
        $flow_invalid_request = new WP_REST_Request( 'POST', $flow_route );
        $flow_invalid_request->set_header( 'Content-Type', 'application/json' );
        $flow_invalid_request->set_body( '{}' );
        $flow_invalid_response = rest_do_request( $flow_invalid_request );
        $flow_invalid_data = $flow_invalid_response->get_data();
        $result['flow_layout_write_gate'] = array(
            'status' => $flow_invalid_response->get_status(),
            'code' => is_array( $flow_invalid_data ) ? ( $flow_invalid_data['code'] ?? null ) : null,
        );
        if ( 400 !== $flow_invalid_response->get_status() || 'pandatask_invalid_flow_layout' !== $result['flow_layout_write_gate']['code'] ) {
            $failures[] = 'The Flow layout save route did not reach non-mutating payload validation through the site REST policy.';
        }
    }
}

$tasks_table = DatabaseContext::getDbPrefix() . 'tasks';
$result['hierarchy_invalid_links'] = (int) $wpdb->get_var(
    "SELECT COUNT(*)
     FROM {$tasks_table} child
     LEFT JOIN {$tasks_table} parent ON parent.id = child.parent_task_id
     WHERE child.parent_task_id IS NOT NULL
     AND (
         parent.id IS NULL
         OR child.board_name <> parent.board_name
         OR NOT (child.project_id <=> parent.project_id)
     )"
);

if ( $result['hierarchy_invalid_links'] > 0 ) {
    $failures[] = 'An orphaned, cross-board, or project-mismatched subtask remains after the schema repair.';
}

$index_requirements = array(
    'tasks'        => array( 'board_list_deadline', 'board_created', 'board_completed', 'scheduled_start', 'deadline_reminder_queue', 'missed_deadline_queue', 'recurring_rollover', 'project_active_tasks', 'recurrence_series_sequence', 'recurrence_series_id' ),
    'assignments'  => array( 'user_task_role' ),
    'comments'     => array( 'task_created_id' ),
    'task_history' => array( 'task_field', 'task_changed' ),
    'task_change_buffers' => array( 'task_actor_delivery', 'delivery_queue' ),
    'board_events' => array( 'source_activity', 'board_created', 'task_id', 'actor_id', 'event_type' ),
    'task_work_occurrences' => array( 'task_sequence', 'occurrence_key', 'creator_id_snapshot', 'task_state', 'board_state', 'opened_at' ),
    'work_entries' => array( 'source_key', 'user_date', 'activity_type', 'kind', 'deleted_at' ),
    'work_allocations' => array( 'work_entry_id', 'occurrence_id', 'task_id_snapshot', 'board_date_scope', 'project_id_snapshot', 'category_id_snapshot' ),
    'task_time_resolutions' => array( 'occurrence_user_revision', 'occurrence_user', 'state', 'residual_entry_id' ),
    'work_audit_log' => array( 'entity_history', 'actor_id', 'created_at' ),
    'work_suggestion_decisions' => array( 'user_provider_external', 'user_decision', 'work_entry_id' ),
    'work_log_group_shares' => array( 'user_group', 'group_user', 'user_id', 'group_id' ),
    'project_task_references' => array( 'project_task', 'task_id', 'relation_type' ),
    'task_statuses' => array( 'board_status', 'board_label', 'board_active', 'board_order' ),
    'task_private_notes' => array( 'owner_user_id' ),
    'task_private_note_audit' => array( 'task_version', 'task_changed', 'actor_id' ),
);
$result['indexes'] = array();

foreach ( $index_requirements as $table_suffix => $required_indexes ) {
    $table_name      = DatabaseContext::getDbPrefix() . $table_suffix;
    $present_indexes = array_unique( $wpdb->get_col( "SHOW INDEX FROM {$table_name}", 2 ) );
    $missing_indexes = array_values( array_diff( $required_indexes, $present_indexes ) );

    $result['indexes'][ $table_suffix ] = array(
        'present' => empty( $missing_indexes ),
        'missing' => $missing_indexes,
    );

    if ( ! empty( $missing_indexes ) ) {
        $failures[] = "Missing indexes on {$table_suffix}: " . implode( ', ', $missing_indexes );
    }
}

$plugin_dir      = untrailingslashit( PANDAT69_PLUGIN_DIR );
$required_assets = array(
    'build/main.js',
    'build/main.css',
    'build/main.asset.php',
    'assets/css/floating-bug-reporter.css',
    'assets/js/floating-bug-reporter.js',
);
$missing_assets  = array_values(
    array_filter(
        $required_assets,
        static function ( $relative_path ) use ( $plugin_dir ) {
            return ! is_file( $plugin_dir . '/' . $relative_path );
        }
    )
);

$result['packaging'] = array(
    'present' => empty( $missing_assets ),
    'missing' => $missing_assets,
);

if ( ! empty( $missing_assets ) ) {
    $failures[] = 'Missing packaged assets: ' . implode( ', ', $missing_assets );
}

$task_columns = wp_list_pluck( $wpdb->get_results( "SHOW COLUMNS FROM {$tasks_table}" ), 'Field' );
$result['schema_columns'] = array(
    'deadline_reminder_sent_for' => in_array( 'deadline_reminder_sent_for', $task_columns, true ),
    'checklist_json' => in_array( 'checklist_json', $task_columns, true ),
    'checklist_version' => in_array( 'checklist_version', $task_columns, true ),
    'recurrence_series_id' => in_array( 'recurrence_series_id', $task_columns, true ),
    'recurrence_sequence' => in_array( 'recurrence_sequence', $task_columns, true ),
    'recurrence_scheduled_start' => in_array( 'recurrence_scheduled_start', $task_columns, true ),
    'recurrence_month_week'     => in_array( 'recurrence_month_week', $task_columns, true ),
    'recurrence_anchor_day'      => in_array( 'recurrence_anchor_day', $task_columns, true ),
    'creator_id'                 => in_array( 'creator_id', $task_columns, true ),
    'estimated_effort_seconds'   => in_array( 'estimated_effort_seconds', $task_columns, true ),
    'current_work_occurrence_id' => in_array( 'current_work_occurrence_id', $task_columns, true ),
);

if ( in_array( false, $result['schema_columns'], true ) ) {
    $failures[] = 'A required task schema column is missing.';
}

$result['recurrence_migration'] = array(
    'schema_valid' => \Pandatask\Infrastructure\Setup\DatabaseLifecycle::verifySchema(),
    'legacy_unlinked' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$tasks_table} WHERE is_recurring = 1 AND recurrence_series_id IS NULL" ),
);
if ( ! $result['recurrence_migration']['schema_valid'] || $result['recurrence_migration']['legacy_unlinked'] > 0 ) {
    $failures[] = 'Recurring task schema or legacy series migration is incomplete.';
}

$projects_table = DatabaseContext::getDbPrefix() . 'projects';
$parent_column  = $wpdb->get_row( "SHOW COLUMNS FROM {$projects_table} LIKE 'parent_project_id'" );
$parent_index   = $wpdb->get_row( "SHOW INDEX FROM {$projects_table} WHERE Column_name = 'parent_project_id'" );
$result['project_hierarchy_schema'] = array(
    'nullable_parent' => null !== $parent_column && 'YES' === $parent_column->Null,
    'indexed_parent'  => null !== $parent_index,
);
if ( in_array( false, $result['project_hierarchy_schema'], true ) ) {
    $failures[] = 'The nullable, indexed project parent column is missing.';
}

if ( empty( $result['plugin_version'] ) || version_compare( (string) $result['db_version'], '1.0.35', '<' ) ) {
    $failures[] = 'Expected a loaded plugin with database schema 1.0.35 or newer.';
}

WP_CLI::line( wp_json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );

if ( ! empty( $failures ) ) {
    WP_CLI::error( implode( ' ', $failures ) );
}

WP_CLI::success( 'Pandatask server smoke test passed.' );
