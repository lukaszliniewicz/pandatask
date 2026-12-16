<?php

/**
 * Synthetic native MCP workflow checks. The fake client records the exact
 * internal REST options, so this remains safe to run without WordPress data.
 */

use Pandatask\Mcp\ApiException;
use Pandatask\Mcp\Config;
use Pandatask\Mcp\RestClient;
use Pandatask\Mcp\Summaries;
use Pandatask\Mcp\WorkflowException;
use Pandatask\Mcp\WorkflowTools;

if ( ! function_exists( 'home_url' ) ) {
    function home_url() { return 'https://example.test'; }
}
if ( ! function_exists( 'rest_url' ) ) {
    function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( $path, '/' ); }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
    function get_current_user_id() { return 1; }
}
if ( ! function_exists( '__' ) ) {
    function __( $text, $domain = null ) { unset( $domain ); return $text; }
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

final class NativeWorkflowFakeClient extends RestClient {
    public array $calls = array();
    public $handler;

    public function __construct( array $overrides = array() ) {
        $this->config = new Config(
            array_merge(
                array(
                    'siteUrl'           => 'https://example.test',
                    'apiBaseUrl'        => 'https://example.test/wp-json/pandatask/v1',
                    'defaultDryRun'     => false,
                    'maxCollectionItems' => 2000,
                ),
                $overrides
            )
        );
    }

    public function request( array $options ): mixed {
        $this->calls[] = array( 'kind' => 'request', 'options' => $options );
        if ( is_callable( $this->handler ) ) {
            return ( $this->handler )( $options, $this );
        }
        return array();
    }

    public function preview( array $options ): array {
        $this->calls[] = array( 'kind' => 'preview', 'options' => $options );
        $operation = $options;
        if ( isset( $operation['idempotencyKey'] ) ) {
            $operation['idempotency_key'] = $operation['idempotencyKey'];
            unset( $operation['idempotencyKey'] );
        }
        return array( 'dry_run' => true, 'validation_scope' => 'local_schema', 'would_execute' => $operation );
    }

    public function mutate( array $options, bool $requestedDryRun = false ): mixed {
        return $this->isDryRun( $requestedDryRun ) ? $this->preview( $options ) : $this->request( $options );
    }

    public function isDryRun( bool $requested = false ): bool {
        return $this->config->defaultDryRun || $requested;
    }
}

function native_workflow_assert( bool $condition, string $message ): void {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
}

function native_workflow_call_options( NativeWorkflowFakeClient $client, string $kind = 'request' ): array {
    foreach ( array_reverse( $client->calls ) as $call ) {
        if ( $kind === $call['kind'] ) {
            return $call['options'];
        }
    }
    throw new RuntimeException( 'No ' . $kind . ' call was recorded.' );
}

try {
    $connection = new NativeWorkflowFakeClient();
    $connection->handler = static function ( array $options ) {
        return '/meta' === $options['path']
            ? array( 'today' => '2026-09-20', 'timezone' => 'Europe/Warsaw' )
            : array( 'boards' => array( array( 'id' => 'alpha' ) ) );
    };
    $connection_result = ( new WorkflowTools( $connection ) )->execute( 'connection_check', array() );
    native_workflow_assert( '2.1.0' === $connection_result['server_version'] && 1 === count( $connection_result['writable_boards'] ), 'connection check must expose the native version and writable boards.' );
    native_workflow_assert( ! array_key_exists( 'credentials', $connection_result['configuration'] ) && ! array_key_exists( 'password', $connection_result['configuration'] ), 'connection configuration must use public data only.' );
    echo "PASS connection check public configuration\n";

    native_workflow_assert(
        array( 1, 2, 2 ) === Summaries::numberIds( '1,2,2' ),
        'numberIds must preserve valid IDs and input order.'
    );
    $summary = Summaries::summarizeTasks(
        array(
            array( 'id' => 1, 'name' => 'Late', 'status' => 'pending', 'deadline' => '2026-09-19', 'priority' => 8, 'assigned_user_ids' => array(), 'is_blocked' => 1 ),
            array( 'id' => 2, 'name' => 'Today', 'status' => 'in-progress', 'deadline' => '2026-09-20', 'priority' => 3, 'assigned_user_ids' => array( 4 ) ),
            array( 'id' => 3, 'name' => 'Done', 'status' => 'done', 'deadline' => '2026-09-18', 'priority' => 10 ),
        ),
        '2026-09-20'
    );
    native_workflow_assert( 3 === $summary['total'] && 1 === $summary['overdue'] && 1 === $summary['due_today'], 'summary counts must match open and completed records.' );
    native_workflow_assert( 1 === count( Summaries::workload( array( array( 'id' => 1, 'status' => 'pending', 'assigned_user_ids' => array( 4 ), 'priority' => 8 ) ), '2026-09-20' ) ), 'workload must group assigned users.' );
    echo "PASS native summaries\n";

    $visible = new NativeWorkflowFakeClient( array( 'maxCollectionItems' => 3 ) );
    $visible_page = 0;
    $visible->handler = static function ( array $options ) use ( &$visible_page ) {
        if ( '/users/me/tasks' !== $options['path'] ) {
            return array();
        }
        ++$visible_page;
        $start = 1 === $visible_page ? 1 : 3;
        return array(
            'tasks' => array(
                array( 'id' => $start ),
                array( 'id' => $start + 1 ),
            ),
            'pagination' => array( 'has_more' => true, 'next_offset' => $start + 1 ),
        );
    };
    $visible_result = ( new WorkflowTools( $visible ) )->execute(
        'task_list_visible',
        array( 'status' => 'all', 'sort' => 'created_at_desc', 'limit' => 2, 'offset' => 0, 'include_templates' => true, 'fields' => array( 'id', 'name' ) )
    );
    $first_query = $visible->calls[0]['options']['query'];
    native_workflow_assert( 2 === $first_query['limit'] && 'id,name' === $first_query['fields'] && 3 === count( $visible_result['tasks'] ), 'visible-task pagination must preserve query construction and the configured cap.' );
    native_workflow_assert( true === $visible_result['pagination']['truncated'] && null === $visible_result['pagination']['total'], 'visible-task cap must expose truncated pagination.' );
    echo "PASS visible-task query, pagination, and cap\n";

    $context = new NativeWorkflowFakeClient();
    $context->handler = static function ( array $options ) {
        if ( str_ends_with( $options['path'], '/tasks' ) ) {
            native_workflow_assert( 'true' === ( $options['query']['private_only'] ?? null ), 'private user-board context must use private_only=true.' );
            return array( 'tasks' => array( array( 'id' => 11, 'status' => 'pending' ) ) );
        }
        if ( '/meta' === $options['path'] ) {
            return array( 'today' => '2026-09-20', 'timezone' => 'Europe/Warsaw' );
        }
        if ( str_ends_with( $options['path'], '/projects' ) ) {
            return array( 'projects' => array() );
        }
        if ( str_ends_with( $options['path'], '/categories' ) ) {
            return array( 'categories' => array() );
        }
        return array( 'users' => array() );
    };
    $context_result = ( new WorkflowTools( $context ) )->execute( 'board_get_context', array( 'board_name' => 'user_7' ) );
    native_workflow_assert( 'private' === $context_result['user_board_scope'] && 1 === count( $context_result['tasks'] ), 'user-board context must keep private scope and task data.' );
    echo "PASS user-board scope and context\n";

    $assignments = new NativeWorkflowFakeClient();
    $assignments->handler = static function ( array $options ) {
        if ( 'GET' === ( $options['method'] ?? 'GET' ) ) {
            return array( 'task' => array( 'assigned_user_ids' => array( 1, 2 ), 'supervisor_user_ids' => '3,4' ) );
        }
        return array( 'task' => array( 'id' => 7 ) );
    };
    $assignment_tools = new WorkflowTools( $assignments );
    $assignment_tools->execute( 'task_set_assignments', array( 'task_id' => 7, 'assignee_ids' => array( 2, 5 ), 'mode' => 'add' ) );
    $add_body = native_workflow_call_options( $assignments )['body'];
    native_workflow_assert( array( 1, 2, 5 ) === $add_body['assigned_persons'], 'assignment add must merge and de-duplicate existing assignees.' );
    $assignment_tools->execute( 'task_set_assignments', array( 'task_id' => 7, 'supervisor_ids' => array( 3 ), 'mode' => 'remove' ) );
    $remove_body = native_workflow_call_options( $assignments )['body'];
    native_workflow_assert( array( 4 ) === $remove_body['supervisor_persons'], 'assignment remove must subtract only requested supervisors.' );
    echo "PASS assignment add/remove\n";

    $bulk = new NativeWorkflowFakeClient();
    $bulk->handler = static function ( array $options ) {
        if ( 2 === (int) basename( $options['path'] ) ) {
            throw new ApiException( 'Synthetic failure', 409, 'synthetic_failure' );
        }
        return array( 'ok' => true );
    };
    $bulk_result = ( new WorkflowTools( $bulk ) )->execute(
        'task_bulk_update',
        array( 'updates' => array( array( 'task_id' => 1, 'changes' => array( 'priority' => 5 ) ), array( 'task_id' => 2, 'changes' => array( 'priority' => 6 ) ) ) )
    );
    native_workflow_assert( 2 === $bulk_result['requested'] && 1 === $bulk_result['succeeded'] && 1 === $bulk_result['failed'] && false === $bulk_result['results'][1]['success'], 'bulk update must isolate per-task failures and preserve order.' );
    echo "PASS bulk failure isolation\n";

    $dry = new NativeWorkflowFakeClient();
    $dry_tools = new WorkflowTools( $dry );
    $long_key = str_repeat( 'x', 121 );
    $dry_result = $dry_tools->execute(
        'project_plan',
        array(
            'board_name' => 'alpha', 'allow_custom_board' => true,
            'project' => array( 'name' => 'Plan' ),
            'tasks' => array( array( 'name' => 'First' ), array( 'name' => 'Second', 'depends_on_task_indexes' => array( 0 ) ) ),
            'rollback_on_failure' => true,
            'dry_run' => true,
            'idempotency_key' => $long_key,
        )
    );
    $dry_key = $dry_result['steps'][0]['would_execute']['idempotency_key'];
    native_workflow_assert( 'pandatask:' . sha1( $long_key . ':project' ) === $dry_key, 'long project-plan keys must use the bounded SHA-1 scoped key.' );
    native_workflow_assert( '$tasks[0].id' === $dry_result['steps'][2]['would_execute']['body']['predecessors'][0], 'project-plan dry run must use symbolic dependency IDs.' );
    echo "PASS project-plan dry run and scoped keys\n";

    foreach ( array( "```mermaid\nflowchart LR\nclick A \"https://example.com\"\n```", str_repeat( "- x\n", 1000 ) ) as $description ) {
        $invalid_content = new NativeWorkflowFakeClient();
        try {
            ( new WorkflowTools( $invalid_content ) )->execute( 'project_plan', array(
                'board_name' => 'alpha', 'allow_custom_board' => true,
                'project' => array( 'name' => 'Invalid content' ),
                'tasks' => array( array( 'name' => 'First' ), array( 'name' => 'Second', 'description' => $description, 'description_format' => 'markdown' ) ),
            ) );
            throw new RuntimeException( 'Expected invalid rich content to fail before creation.' );
        } catch ( InvalidArgumentException $error ) {
            native_workflow_assert( array() === $invalid_content->calls, 'Invalid later task content must not create a project or any tasks.' );
        }
    }
    echo "PASS project-plan rich-content preflight before writes\n";

    $success = new NativeWorkflowFakeClient();
    $success->handler = static function ( array $options ) {
        if ( '/boards/alpha/projects' === $options['path'] ) return array( 'project' => array( 'id' => 50 ) );
        return array( 'task' => array( 'id' => 101 + count( $options['body']['predecessors'] ?? array() ) ) );
    };
    $success_result = ( new WorkflowTools( $success ) )->execute(
        'project_plan',
        array( 'board_name' => 'alpha', 'allow_custom_board' => true, 'project' => array( 'name' => 'Plan' ), 'tasks' => array( array( 'name' => 'First' ), array( 'name' => 'Second', 'depends_on_task_indexes' => array( 0 ) ) ), 'idempotency_key' => 'stable-plan' )
    );
    native_workflow_assert( true === $success_result['complete'] && array( 101 ) === $success->calls[2]['options']['body']['predecessors'], 'project-plan execution must resolve predecessor IDs from earlier task results.' );
    native_workflow_assert( 'stable-plan:task-1' === $success->calls[2]['options']['idempotencyKey'], 'project-plan must scope each task idempotency key.' );
    echo "PASS project-plan create and dependency execution\n";

    $partial = new NativeWorkflowFakeClient();
    $partial->handler = static function ( array $options ) {
        if ( '/boards/alpha/projects' === $options['path'] ) return array( 'id' => 60 );
        if ( '/boards/alpha/tasks' === $options['path'] && 2 === (int) ( $options['body']['priority'] ?? 0 ) ) throw new RuntimeException( 'second task failed' );
        return array( 'id' => 201 );
    };
    try {
        ( new WorkflowTools( $partial ) )->execute( 'project_plan', array( 'board_name' => 'alpha', 'allow_custom_board' => true, 'project' => array( 'name' => 'Plan' ), 'tasks' => array( array( 'name' => 'First', 'priority' => 1 ), array( 'name' => 'Second', 'priority' => 2 ) ), 'idempotency_key' => 'resume-plan' ) );
        throw new RuntimeException( 'Expected resumable project-plan failure.' );
    } catch ( WorkflowException $error ) {
        native_workflow_assert( 'project_plan_resumable_failure' === $error->apiCode && true === $error->details['resumable'], 'idempotent project-plan failure must preserve resumable partial work.' );
    }
    native_workflow_assert( 3 === count( $partial->calls ), 'resumable project-plan failure must not issue rollback requests.' );
    echo "PASS project-plan resumable partial failure\n";

    $rollback = new NativeWorkflowFakeClient();
    $rollback->handler = static function ( array $options ) {
        if ( '/boards/alpha/projects' === $options['path'] ) return array( 'id' => 70 );
        if ( '/boards/alpha/tasks' === $options['path'] && 2 === (int) ( $options['body']['priority'] ?? 0 ) ) throw new RuntimeException( 'second task failed' );
        return array( 'id' => 301 );
    };
    try {
        ( new WorkflowTools( $rollback ) )->execute( 'project_plan', array( 'board_name' => 'alpha', 'allow_custom_board' => true, 'project' => array( 'name' => 'Plan' ), 'tasks' => array( array( 'name' => 'First', 'priority' => 1 ), array( 'name' => 'Second', 'priority' => 2 ) ), 'rollback_on_failure' => true ) );
        throw new RuntimeException( 'Expected rolled-back project-plan failure.' );
    } catch ( WorkflowException $error ) {
        native_workflow_assert( 'project_plan_rolled_back' === $error->apiCode && true === $error->details['rolled_back'], 'non-idempotent project-plan failure must roll back created work.' );
    }
    native_workflow_assert( '/tasks/301' === $rollback->calls[3]['options']['path'] && '/projects/70' === $rollback->calls[4]['options']['path'], 'rollback must delete tasks in reverse order before the project.' );
    echo "PASS project-plan rollback\n";

    $custom_board = new NativeWorkflowFakeClient();
    try {
        ( new WorkflowTools( $custom_board ) )->execute( 'project_plan', array( 'board_name' => 'alpha', 'project' => array( 'name' => 'Plan' ), 'tasks' => array( array( 'name' => 'First' ) ) ) );
        throw new RuntimeException( 'Expected custom-board project-plan refusal.' );
    } catch ( ApiException $error ) {
        native_workflow_assert( 'pandatask_custom_board_not_allowed' === $error->apiCode && 422 === $error->status, 'project-plan on a custom board without allow_custom_board must be refused.' );
    }
    native_workflow_assert( array() === array_filter( $custom_board->calls, static fn( $call ) => 'request' !== $call['kind'] || 'GET' !== strtoupper( $call['options']['method'] ?? 'GET' ) ), 'A refused custom-board project-plan must only read.' );
    echo "PASS project-plan custom-board refusal\n";

    // An existing custom board needs no flag.
    $existing_board          = new NativeWorkflowFakeClient();
    $existing_board->handler = static function ( array $options ) {
        if ( '/boards/alpha/tasks' === ( $options['path'] ?? '' ) ) {
            return array( 'tasks' => array( array( 'id' => 5 ) ) );
        }
        return array();
    };
    try {
        ( new WorkflowTools( $existing_board ) )->execute( 'project_plan', array( 'board_name' => 'alpha', 'dry_run' => true, 'project' => array( 'name' => 'Plan' ), 'tasks' => array( array( 'name' => 'First' ) ) ) );
    } catch ( ApiException $error ) {
        native_workflow_assert( 'pandatask_custom_board_not_allowed' !== $error->apiCode, 'project-plan on an existing custom board must not need allow_custom_board.' );
    } catch ( Throwable $error ) {
        // Later planning steps are covered above; only the guard matters here.
    }
    native_workflow_assert( '/boards/alpha/tasks' === $existing_board->calls[0]['options']['path'], 'An existing custom board is recognised by its tasks.' );
    echo "PASS project-plan existing custom board needs no flag\n";
} catch ( Throwable $error ) {
    fwrite( STDERR, 'FAIL native MCP workflows: ' . $error->getMessage() . "\n" );
    exit( 1 );
}
