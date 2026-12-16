<?php

/**
 * Focused dependency-scope, predecessor-privacy, and workspace checks.
 *
 * Run with: php tests/task-dependency-contract.php
 */

if ( ! class_exists( 'Pandatask\Infrastructure\Persistence\DatabaseContext' ) ) {
    eval(
        'namespace Pandatask\Infrastructure\Persistence; final class DatabaseContext {
            public static $lock_available = true;
            public static $lock_acquired = 0;
            public static $lock_released = 0;
            public static function acquireDependencyGraphLock( $timeout_seconds = 5 ) {
                unset( $timeout_seconds );
                if ( ! self::$lock_available ) {
                    return false;
                }
                self::$lock_acquired++;
                return true;
            }
            public static function releaseDependencyGraphLock() {
                self::$lock_released++;
                return true;
            }
            public static function beginTransaction() { return true; }
            public static function commit() { return true; }
            public static function rollback() { return true; }
        }'
    );
}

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
    function sanitize_key( $value ) {
        return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) );
    }
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $value ) {
        return trim( strip_tags( (string) $value ) );
    }
}
if ( ! function_exists( 'esc_url_raw' ) ) {
    function esc_url_raw( $value ) {
        return (string) $value;
    }
}
if ( ! function_exists( 'rest_sanitize_boolean' ) ) {
    function rest_sanitize_boolean( $value ) {
        return filter_var( $value, FILTER_VALIDATE_BOOLEAN );
    }
}
if ( ! function_exists( 'wp_timezone' ) ) {
    function wp_timezone() {
        return new DateTimeZone( 'UTC' );
    }
}
if ( ! function_exists( 'apply_filters' ) ) {
    function apply_filters( $hook, $value ) {
        unset( $hook );
        return $value;
    }
}
if ( ! function_exists( 'wp_kses_allowed_html' ) ) {
    function wp_kses_allowed_html( $context ) {
        unset( $context );
        return array();
    }
}
if ( ! function_exists( 'wp_kses' ) ) {
    function wp_kses( $value, $allowed ) {
        unset( $allowed );
        return (string) $value;
    }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
    function get_current_user_id() {
        return 7;
    }
}
if ( ! function_exists( 'user_can' ) ) {
    function user_can( $user_id, $capability ) {
        unset( $user_id, $capability );
        return false;
    }
}
if ( ! function_exists( 'get_transient' ) ) {
    function get_transient( $key ) {
        return false !== strpos( (string) $key, 'pandat69_board_url_' ) ? 'https://example.test/tasks' : false;
    }
}
if ( ! function_exists( 'set_transient' ) ) {
    function set_transient( $key, $value, $expiration ) {
        unset( $key, $value, $expiration );
    }
}
if ( ! function_exists( 'add_query_arg' ) ) {
    function add_query_arg( $key, $value, $url ) {
        return $url . '?' . $key . '=' . $value;
    }
}
if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $value ) {
        return $value instanceof WP_Error;
    }
}
if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        private $code;
        private $message;
        private $data;

        public function __construct( $code, $message = '', $data = array() ) {
            $this->code = $code;
            $this->message = $message;
            $this->data = $data;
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

require_once dirname( __DIR__ ) . '/src/Domain/Task/TaskGraph.php';
require_once dirname( __DIR__ ) . '/src/Application/Task/TaskDescriptionService.php';
require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/TaskStatusRepository.php';
require_once dirname( __DIR__ ) . '/src/Application/Task/TaskStatusService.php';
require_once dirname( __DIR__ ) . '/src/Application/Task/TaskInvariantService.php';
require_once dirname( __DIR__ ) . '/src/Application/Task/TaskAuthorizationReader.php';
require_once dirname( __DIR__ ) . '/src/Application/Task/TaskAuthorizationReadService.php';
require_once dirname( __DIR__ ) . '/src/Application/Security/BoardAccessPolicy.php';
require_once dirname( __DIR__ ) . '/src/Application/Security/InboxAccessPolicy.php';
require_once dirname( __DIR__ ) . '/src/Application/Security/TaskAccessPolicy.php';
require_once dirname( __DIR__ ) . '/src/Infrastructure/Notifications/TaskBoardUrlResolver.php';
require_once dirname( __DIR__ ) . '/src/Infrastructure/Media/ProtectedAttachmentService.php';
require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/InboxDelegateRepository.php';
require_once dirname( __DIR__ ) . '/src/Domain/Task/TaskChecklist.php';
require_once dirname( __DIR__ ) . '/src/Application/Task/TaskService.php';
require_once dirname( __DIR__ ) . '/src/Http/Rest/V1/Support/RequestHelper.php';
require_once dirname( __DIR__ ) . '/src/Application/Task/TaskRecurrenceMutationCoordinator.php';
require_once dirname( __DIR__ ) . '/src/Application/Notification/MentionNotificationService.php';
require_once dirname( __DIR__ ) . '/src/Application/Task/TaskMutationService.php';

use Pandatask\Application\Task\TaskInvariantService;
use Pandatask\Application\Task\TaskMutationService;
use Pandatask\Application\Task\TaskService;
use Pandatask\Application\Security\InboxAccessPolicy;
use Pandatask\Application\Security\TaskAccessPolicy;
use Pandatask\Application\Task\TaskAuthorizationReadService;
use Pandatask\Http\Rest\V1\Support\RequestHelper;

final class DependencyContractTaskRepository {
    public $tasks;
    public $graph;
    public $refresh_calls = 0;
    public $batch_access_reads = 0;
    public $single_access_reads = 0;

    public function __construct() {
        $this->tasks = array(
            1 => (object) array( 'id' => 1, 'board_name' => 'board_a', 'status' => 'pending', 'archived' => 0, 'project_id' => 1, 'parent_task_id' => null ),
            2 => (object) array( 'id' => 2, 'board_name' => 'board_b', 'status' => 'pending', 'archived' => 0, 'project_id' => 2, 'parent_task_id' => null ),
            3 => (object) array( 'id' => 3, 'board_name' => 'board_b', 'status' => 'pending', 'archived' => 0, 'project_id' => 2, 'parent_task_id' => null ),
        );
        $this->graph = array();
    }

    public function findTaskRecordsByIds( $task_ids ) {
        $records = array();
        foreach ( (array) $task_ids as $task_id ) {
            if ( isset( $this->tasks[ (int) $task_id ] ) ) {
                $records[ (int) $task_id ] = $this->tasks[ (int) $task_id ];
            }
        }
        return $records;
    }

    public function findDependencyGraph() {
        return $this->graph;
    }

    public function findIncompletePredecessorIds( $ids ) {
        unset( $ids );
        return array();
    }

    public function findById( $task_id ) {
        return $this->tasks[ (int) $task_id ] ?? null;
    }

    public function refreshDependencies( $tasks ) {
        $this->refresh_calls++;

        foreach ( (array) $tasks as $task ) {
            $blocking_count = 0;
            $refreshed_predecessors = array();
            foreach ( (array) ( $task->predecessors ?? array() ) as $predecessor ) {
                $predecessor = clone $predecessor;
                $predecessor->archived = (int) ( $predecessor->archived ?? 0 );
                $predecessor->is_blocking = 'done' !== (string) ( $task->status ?? '' )
                    && empty( $task->archived )
                    && 'done' !== (string) ( $predecessor->status ?? '' )
                    && 0 === $predecessor->archived;
                if ( $predecessor->is_blocking ) {
                    $blocking_count++;
                }
                $refreshed_predecessors[] = $predecessor;
            }
            $task->predecessors = $refreshed_predecessors;
            $task->blocking_predecessor_count = $blocking_count;
            $task->is_blocked = $blocking_count > 0;
        }

        return $tasks;
    }

    public function findAccessRecordsByIds( $task_ids ) {
        $this->batch_access_reads++;
        $records = array();
        foreach ( (array) $task_ids as $task_id ) {
            $task_id = (int) $task_id;
            $records[ $task_id ] = $this->makeAccessRecord( $task_id );
        }
        return $records;
    }

    public function findAccessRecordById( $task_id ) {
        $this->single_access_reads++;
        return $this->makeAccessRecord( (int) $task_id );
    }

    private function makeAccessRecord( $task_id ) {
        $task = $this->tasks[ (int) $task_id ] ?? null;
        if ( ! $task ) {
            return null;
        }

        return (object) array(
            'id'                  => (int) $task_id,
            'board_name'          => $task->board_name,
            'creator_id'          => null,
            'inbox_state'         => null,
            'follow_up_of_task_id' => null,
            'status'              => $task->status,
            'assigned_user_ids'   => 2 === (int) $task_id ? array( 7 ) : array(),
            'supervisor_user_ids' => array(),
        );
    }
}

final class DependencyContractScopedRepository {
    public function existsOnBoard() {
        return true;
    }
}

final class DependencyContractBoardPolicy {
    public function isUserAllowedOnBoard() {
        return true;
    }
    public function canReadBoard() {
        return false;
    }
    public function canManageBoard() {
        return false;
    }
}

final class DependencyContractMediaPolicy {
    public function authorize() {
        return true;
    }
}

final class DependencyContractAccessPolicy {
    public function canUpdateTask( $task_id, $actor_id ) { return false; }
    public function canUpdateLoadedTask( $task, $actor_id, $board_can_manage = null ) { return false; }
    public function canDeleteLoadedTask( $task, $actor_id, $board_can_manage = null ) { return false; }
    public function canManageTaskRoles( $task_id, $actor_id ) { return false; }
    public $readable = array( 2 );
    public $calls = array();

    public function canReadTask( $task_id, $actor_id ) {
        $this->calls[] = array( (int) $task_id, (int) $actor_id );
        return in_array( (int) $task_id, $this->readable, true )
            ? true
            : new WP_Error( 'rest_forbidden', 'forbidden', array( 'status' => 403 ) );
    }
}

final class DependencyContractBoardService {
    public function getBoardDisplayName( $board_name ) {
        return strtoupper( $board_name );
    }
}

final class DependencyContractCommentService {
    public function getComments() {
        return array();
    }
}

final class DependencyContractInvariant {
    public function applyAndValidate( $data, $current_task = null ) {
        unset( $current_task );
        return $data;
    }
}

$failures = array();
$assert = static function ( $condition, $message ) use ( &$failures ) {
    if ( ! $condition ) {
        $failures[] = $message;
    }
};

$task_repository = new DependencyContractTaskRepository();
$invariants = new TaskInvariantService(
    $task_repository,
    new DependencyContractScopedRepository(),
    new DependencyContractScopedRepository(),
    new DependencyContractBoardPolicy(),
    new DependencyContractMediaPolicy()
);
$current_task = (object) array(
    'id' => 1,
    'board_name' => 'board_a',
    'status' => 'pending',
    'task_type' => 'task',
    'project_id' => 1,
    'category_id' => null,
    'parent_task_id' => null,
    'follow_up_of_task_id' => null,
    'assigned_user_ids' => array(),
    'supervisor_user_ids' => array(),
    'predecessor_ids' => array(),
    'attachment_type' => '',
);

$accepted = $invariants->applyAndValidate( array( 'predecessors' => array( 2 ) ), $current_task );
$assert( ! is_wp_error( $accepted ) && array( 2 ) === $accepted['predecessors'], 'Cross-board predecessors must pass global structural validation.' );

$task_repository->graph = array( 2 => array( 1 ) );
$cycle = $invariants->applyAndValidate( array( 'predecessors' => array( 2 ) ), $current_task );
$assert( is_wp_error( $cycle ) && 'rest_dependency_cycle' === $cycle->get_error_code(), 'Global cross-board dependency cycles must be rejected.' );

$mutation_policy = new DependencyContractAccessPolicy();
$mutation_repository = new class( $current_task ) {
    private $task;
    public function __construct( $task ) { $this->task = $task; }
    public function findById( $task_id ) { return (int) $task_id === (int) $this->task->id ? $this->task : null; }
};
$mutation_service = new TaskMutationService(
    new stdClass(),
    $mutation_repository,
    new stdClass(),
    new DependencyContractInvariant(),
    new stdClass(),
    new stdClass(),
    new stdClass(),
    new stdClass(),
    new stdClass(),
    new stdClass(),
    $mutation_policy
);
$denied_create = $mutation_service->createTask( array( 'predecessors' => array( 3 ) ), array( 'actor_id' => 7 ) );
$assert( is_wp_error( $denied_create ) && 'rest_predecessor_forbidden' === $denied_create->get_error_code(), 'Unreadable explicit create predecessors must be denied.' );
$denied_update = $mutation_service->updateTask( 1, array( 'predecessors' => array( 3 ) ), '', 7 );
$assert( is_wp_error( $denied_update ) && 'rest_predecessor_forbidden' === $denied_update->get_error_code(), 'Unreadable explicit update predecessors must be denied.' );
$lock_context = 'Pandatask\Infrastructure\Persistence\DatabaseContext';
$lock_context::$lock_available = false;
$lock_acquired_before_failure = $lock_context::$lock_acquired;
$lock_released_before_failure = $lock_context::$lock_released;
$blocked_create = $mutation_service->createTask( array( 'predecessors' => array( 2 ) ), array( 'actor_id' => 7 ) );
$assert(
    is_wp_error( $blocked_create )
    && 'pandatask_dependency_graph_unavailable' === $blocked_create->get_error_code()
    && 503 === (int) ( $blocked_create->get_error_data()['status'] ?? 0 ),
    'Create must return a stable 503 when the dependency graph lock is unavailable.'
);
$assert( $lock_acquired_before_failure === $lock_context::$lock_acquired, 'A failed dependency lock must not report an acquisition.' );
$assert( $lock_released_before_failure === $lock_context::$lock_released, 'A failed dependency lock must not release an unacquired lock.' );
$blocked_update = $mutation_service->updateTask( 1, array( 'predecessors' => array( 2 ) ), '', 7 );
$assert(
    is_wp_error( $blocked_update )
    && 'pandatask_dependency_graph_unavailable' === $blocked_update->get_error_code()
    && 503 === (int) ( $blocked_update->get_error_data()['status'] ?? 0 ),
    'Update must return a stable 503 when the dependency graph lock is unavailable.'
);
$lock_context::$lock_available = true;
$assert( $lock_context::$lock_released === $lock_released_before_failure, 'Lock failure must not mutate release state.' );

$mutation_source = file_get_contents( dirname( __DIR__ ) . '/src/Application/Task/TaskMutationService.php' );
$create_source_start = strpos( $mutation_source, 'public function createTask' );
$update_source_start = strpos( $mutation_source, 'public function updateTask' );
$delete_source_start = strpos( $mutation_source, 'public function deleteTask' );
$create_lock_position = strpos( $mutation_source, 'DatabaseContext::acquireDependencyGraphLock()', $create_source_start );
$create_validation_position = strpos( $mutation_source, 'applyAndValidate( $data )', $create_source_start );
$update_lock_position = strpos( $mutation_source, 'DatabaseContext::acquireDependencyGraphLock()', $update_source_start );
$update_validation_position = strpos( $mutation_source, 'applyAndValidate( $data, $invariant_context )', $update_source_start );
$update_commit_position = strpos( $mutation_source, 'DatabaseContext::commit()', $update_source_start );
$update_release_position = strpos( $mutation_source, 'DatabaseContext::releaseDependencyGraphLock()', $update_source_start );
$delete_lock_position = strpos( $mutation_source, 'DatabaseContext::acquireDependencyGraphLock()', $delete_source_start );
$delete_relationship_position = strpos( $mutation_source, 'deleteTaskRelationships( $task_id )', $delete_source_start );
$delete_release_position = strpos( $mutation_source, 'DatabaseContext::releaseDependencyGraphLock()', $delete_relationship_position );
$assert( $create_lock_position < $create_validation_position, 'Create must acquire the graph lock before graph validation.' );
$assert( $update_lock_position < $update_validation_position, 'Update must acquire the graph lock before graph validation.' );
$assert( $update_commit_position < $update_release_position, 'Update must release the graph lock only after commit/rollback paths.' );
$assert( $delete_lock_position < $delete_relationship_position, 'Task deletion must acquire the graph lock before removing dependency rows.' );
$assert( $delete_relationship_position < $delete_release_position, 'Task deletion must release the graph lock only after relationship removal completes.' );
$database_context_source = file_get_contents( dirname( __DIR__ ) . '/src/Infrastructure/Persistence/DatabaseContext.php' );
$assert( false !== strpos( $database_context_source, 'GET_LOCK' ) && false !== strpos( $database_context_source, 'RELEASE_LOCK' ), 'DatabaseContext must use MySQL advisory lock functions.' );
$assert( false !== strpos( $database_context_source, '$wpdb->prepare' ), 'Advisory lock queries must use wpdb prepare.' );
$assert( false !== strpos( $database_context_source, "defined( 'DB_NAME' )" ), 'Advisory lock names must include the WordPress database identity.' );
$assert( false !== strpos( $database_context_source, "md5( \$database_name . ':' . self::getDbPrefix() )" ), 'Advisory lock names must derive deterministically from the database and Pandatask table prefix.' );
$preserve_hidden = new ReflectionMethod( TaskMutationService::class, 'unreadableExistingPredecessors' );
$preserve_hidden->setAccessible( true );
$preserved = $preserve_hidden->invoke( $mutation_service, array( 2, 3 ), array( 2 ), 7 );
$assert( array( 3 ) === $preserved, 'Unreadable existing predecessors omitted by a viewer must be preserved.' );

$decorated_repository = new DependencyContractTaskRepository();
$decorated_policy = new DependencyContractAccessPolicy();
$task_service = new TaskService(
    $decorated_repository,
    new DependencyContractBoardService(),
    new DependencyContractCommentService(),
    new stdClass(),
    new class() { public function canManageBoard() { return false; } },
    $decorated_policy
);
$canonical = (object) array(
    'id' => 1,
    'board_name' => 'board_a',
    'name' => 'Native task',
    'description' => '',
    'attachment_type' => '',
    'predecessors' => array(
        (object) array( 'id' => 2, 'name' => 'Readable predecessor', 'status' => 'pending' ),
        (object) array( 'id' => 3, 'name' => 'Secret predecessor', 'status' => 'pending', 'board_name' => 'board_b', 'project_id' => 2 ),
    ),
    'predecessor_ids' => array( 2, 3 ),
    'successors' => array(
        (object) array( 'id' => 2, 'name' => 'Readable successor', 'status' => 'pending' ),
        (object) array( 'id' => 3, 'name' => 'Secret successor', 'status' => 'pending', 'board_name' => 'board_b', 'project_id' => 2 ),
    ),
    'successor_ids' => array( 2, 3 ),
);
$decorate = new ReflectionMethod( TaskService::class, 'decorateTaskForViewer' );
$decorate->setAccessible( true );
$projected = $decorate->invoke( $task_service, $canonical );
$assert( 1 === $decorated_repository->refresh_calls, 'Task viewer decoration must refresh dependencies once on the response clone.' );
$assert( array( 2 ) === $projected->predecessor_ids, 'Unreadable predecessor IDs must be removed from REST decoration.' );
$assert( 1 === $projected->restricted_predecessor_count, 'REST decoration must expose the restricted predecessor count.' );
$assert( 1 === $projected->restricted_blocking_predecessor_count, 'Unreadable blocking predecessors must contribute only to the restricted blocker count.' );
$assert( 2 === $projected->blocking_predecessor_count && true === $projected->is_blocked, 'Overall blocker count and blocked state must retain hidden blocking predecessors.' );
$assert( 2 === (int) $projected->predecessors[0]->id && 'Readable predecessor' === $projected->predecessors[0]->name, 'Readable predecessor details must remain unchanged.' );
$assert( 1 === count( $projected->predecessors ), 'Unreadable predecessors must be omitted from REST details.' );
$assert( array( 2 ) === $projected->successor_ids, 'Unreadable successor IDs must be removed from the shared REST/MCP decoration.' );
$assert( 1 === count( $projected->successors ) && 'Readable successor' === $projected->successors[0]->name, 'Unreadable successors must be omitted from the shared REST/MCP decoration.' );
$assert( ! isset( $projected->restricted_successor_count ), 'Decoration must not expose how many successors are hidden.' );
$assert( array( 2, 3 ) === $canonical->predecessor_ids, 'Canonical cached predecessor IDs must not be mutated by decoration.' );
$assert( in_array( 'restricted_predecessor_count', RequestHelper::taskCollectionFields(), true ), 'Task collection projections must allow restricted_predecessor_count.' );
$assert( in_array( 'blocking_predecessor_count', RequestHelper::taskCollectionFields(), true ), 'Task collection projections must allow blocking_predecessor_count.' );
$assert( in_array( 'restricted_blocking_predecessor_count', RequestHelper::taskCollectionFields(), true ), 'Task collection projections must allow restricted_blocking_predecessor_count.' );

$batch_repository = new DependencyContractTaskRepository();
$batch_task_service = new TaskService(
    $batch_repository,
    new stdClass(),
    new stdClass(),
    new stdClass(),
    new DependencyContractBoardPolicy(),
    null,
    new stdClass()
);
$batch_canonical = (object) array(
    'predecessors' => array(
        (object) array( 'id' => 2, 'name' => 'Readable predecessor', 'is_blocking' => true ),
        (object) array( 'id' => 3, 'name' => 'Secret predecessor', 'is_blocking' => true ),
        (object) array( 'id' => 999, 'name' => 'Missing predecessor', 'is_blocking' => true ),
    ),
    'predecessor_ids' => array( 2, 3, 999 ),
    'successors' => array(
        (object) array( 'id' => 2, 'name' => 'Readable successor' ),
        (object) array( 'id' => 3, 'name' => 'Secret successor' ),
        (object) array( 'id' => 999, 'name' => 'Missing successor' ),
    ),
    'successor_ids' => array( 2, 3, 999 ),
);
$decorate_predecessors = new ReflectionMethod( TaskService::class, 'decoratePredecessorsForViewer' );
$decorate_predecessors->setAccessible( true );
$decorate_predecessors->invoke( $batch_task_service, array( $batch_canonical ), 7 );
$assert( 1 === $batch_repository->batch_access_reads, 'Task authorization policy checks should preload predecessor records once in a batch.' );
$assert( 0 === $batch_repository->single_access_reads, 'The real TaskAccessPolicy should use TaskService temporary records without per-predecessor reads.' );
$assert( array( 2 ) === $batch_canonical->predecessor_ids, 'The real TaskAccessPolicy should preserve readable predecessors and redact private or missing IDs.' );
$assert( 2 === $batch_canonical->restricted_predecessor_count, 'The real TaskAccessPolicy should count redacted and missing predecessors.' );
$assert( 2 === $batch_canonical->restricted_blocking_predecessor_count, 'The real TaskAccessPolicy should count redacted blocking predecessors.' );
$assert( array( 2 ) === $batch_canonical->successor_ids, 'Successor IDs must be redacted like predecessor IDs (REST and MCP share this decoration).' );
$assert( 1 === count( $batch_canonical->successors ) && 'Readable successor' === $batch_canonical->successors[0]->name, 'Unreadable and missing successors must be omitted by name too.' );
$assert( ! isset( $batch_canonical->restricted_successor_count ), 'No restricted successor count may be exposed.' );

$throwing_repository = new DependencyContractTaskRepository();
$throwing_board_policy = new class() {
    public function canReadBoard() {
        throw new RuntimeException( 'Intentional task access policy failure.' );
    }

    public function canManageBoard() {
        throw new RuntimeException( 'Intentional task access policy failure.' );
    }
};
$throwing_task_service = new TaskService(
    $throwing_repository,
    new stdClass(),
    new stdClass(),
    new stdClass(),
    $throwing_board_policy,
    null,
    new stdClass()
);
$throwing_policy = new TaskAccessPolicy(
    $throwing_task_service,
    $throwing_board_policy,
    new InboxAccessPolicy( new stdClass() )
);
$authorization_records_property = new ReflectionProperty( TaskService::class, 'authorization_records' );
$authorization_records_property->setAccessible( true );
$authorization_records_property->setValue( $throwing_task_service, null );
$task_access_policy_property = new ReflectionProperty( TaskService::class, 'task_access_policy' );
$task_access_policy_property->setAccessible( true );
$task_access_policy_property->setValue( $throwing_task_service, $throwing_policy );
$decorate_predecessors = new ReflectionMethod( TaskService::class, 'decoratePredecessorsForViewer' );
$decorate_predecessors->setAccessible( true );
$policy_exception = null;
try {
    $decorate_predecessors->invoke(
        $throwing_task_service,
        array( (object) array( 'predecessors' => array( (object) array( 'id' => 3 ) ) ) ),
        7
    );
} catch ( RuntimeException $exception ) {
    $policy_exception = $exception->getMessage();
}
$assert( 'Intentional task access policy failure.' === $policy_exception, 'A task access policy exception should propagate through predecessor decoration.' );
$assert( null === $authorization_records_property->getValue( $throwing_task_service ), 'Temporary authorization records must be cleared when task access policy evaluation throws.' );
$assert( 1 === $throwing_repository->batch_access_reads, 'The exception path must still preload authorization records in one batch.' );
$assert( 0 === $throwing_repository->single_access_reads, 'The exception path must use the preloaded temporary authorization record.' );
$throwing_task_service->getTaskForAuthorization( 3 );
$assert( 1 === $throwing_repository->single_access_reads, 'A later authorization read must leave the temporary batch cache and reach the repository.' );

$default_reader_repository = new class() {
    public $authorization_reads = 0;
    public $hydration_reads = 0;
    public $dependency_refreshes = 0;

    public function findAccessRecordById( $task_id ) {
        $this->authorization_reads++;
        return 71 === (int) $task_id
            ? (object) array(
                'id' => 71,
                'board_name' => 'board_a',
                'creator_id' => null,
                'inbox_state' => null,
                'follow_up_of_task_id' => null,
                'status' => 'pending',
                'assigned_user_ids' => array( 7 ),
                'supervisor_user_ids' => array(),
            )
            : null;
    }

    public function findById( $task_id ) {
        unset( $task_id );
        $this->hydration_reads++;
        return null;
    }

    public function refreshDependencies( $tasks ) {
        unset( $tasks );
        $this->dependency_refreshes++;
        return array();
    }
};
$default_reader_mutation_service = new TaskMutationService(
    new stdClass(),
    $default_reader_repository,
    new stdClass(),
    new stdClass(),
    new stdClass(),
    new stdClass(),
    new stdClass(),
    new stdClass(),
    new stdClass(),
    new stdClass()
);
$get_task_access_policy = new ReflectionMethod( TaskMutationService::class, 'getTaskAccessPolicy' );
$get_task_access_policy->setAccessible( true );
$default_reader_policy = $get_task_access_policy->invoke( $default_reader_mutation_service );
$task_reader_property = new ReflectionProperty( TaskAccessPolicy::class, 'task_reader' );
$task_reader_property->setAccessible( true );
$default_task_reader = $task_reader_property->getValue( $default_reader_policy );
$assert( $default_reader_policy instanceof TaskAccessPolicy, 'Mutation services should lazily construct the canonical task access policy by default.' );
$assert( $default_task_reader instanceof TaskAuthorizationReadService, 'The default mutation policy should use TaskAuthorizationReadService instead of constructing TaskService.' );
$assert( true === $default_reader_policy->canReadTask( 71, 7 ), 'The default mutation policy should authorize through its narrow task reader.' );
$assert( 1 === $default_reader_repository->authorization_reads, 'The default mutation reader should query the authorization record directly.' );
$assert( 0 === $default_reader_repository->hydration_reads, 'The default mutation reader should not hydrate a task for authorization.' );
$assert( 0 === $default_reader_repository->dependency_refreshes, 'The default mutation reader should not decorate dependencies for authorization.' );

$move_service = file_get_contents( dirname( __DIR__ ) . '/src/Application/Task/TaskMoveService.php' );
$assert( false === strpos( $move_service, "incompatibilities['predecessors']" ), 'Board moves must not treat cross-board predecessors as destination incompatibilities.' );
$assert( false !== strpos( $move_service, '$predecessors_explicit' ), 'Board moves must distinguish omitted predecessor state from an explicit replacement.' );

if ( ! empty( $failures ) ) {
    fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
    exit( 1 );
}

echo "Task dependency contract tests passed.\n";
