<?php
/**
 * Focused contract harness for project workspace/reference REST support.
 *
 * This is intentionally dependency-light so it can run in CI without a live
 * WordPress database: php tests/project-reference-backend.php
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
        }'
    );
}

if ( ! function_exists( 'absint' ) ) {
    function absint( $value ) {
        return abs( (int) $value );
    }
}
if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $value ) {
        return strtolower( (string) $value );
    }
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $value ) {
        return (string) $value;
    }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
    function get_current_user_id() {
        return 7;
    }
}
if ( ! function_exists( 'get_transient' ) ) {
    function get_transient( $key ) {
        $GLOBALS['pandatask_test_transient_reads'][ (string) $key ] = ( $GLOBALS['pandatask_test_transient_reads'][ (string) $key ] ?? 0 ) + 1;
        return false === strpos( (string) $key, 'pandat69_board_url_' ) ? false : 'https://example.test/tasks';
    }
}
if ( ! function_exists( 'set_transient' ) ) {
    function set_transient( $key, $value, $expiration ) {}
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
if ( ! function_exists( '__' ) ) {
    function __( $text, $domain = null ) {
        unset( $domain );
        return $text;
    }
}
if ( ! function_exists( 'esc_html' ) ) {
    function esc_html( $value ) {
        return $value;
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

require_once dirname( __DIR__ ) . '/src/Infrastructure/Notifications/TaskBoardUrlResolver.php';
require_once dirname( __DIR__ ) . '/src/Application/Project/ProjectWorkspaceReader.php';
require_once dirname( __DIR__ ) . '/src/Application/Project/ProjectReferenceService.php';

final class ProjectReferenceHarnessRepository {
    public $associations = array();
    public $relationships = array();
    public $tasks;
    public $workspace_read_calls = 0;

    public function __construct() {
        $this->tasks = array(
            10 => (object) array( 'id' => 10, 'board_name' => 'board_a', 'project_id' => 1, 'name' => 'Native', 'status' => 'review', 'start_date' => null, 'deadline' => null, 'priority' => 5, 'parent_task_id' => null, 'archived' => 0, 'project_name' => 'Alpha' ),
            11 => (object) array( 'id' => 11, 'board_name' => 'board_a', 'project_id' => 1, 'name' => 'Native child', 'status' => 'review', 'start_date' => null, 'deadline' => null, 'priority' => 4, 'parent_task_id' => 10, 'archived' => 0, 'project_name' => 'Alpha' ),
            20 => (object) array( 'id' => 20, 'board_name' => 'board_b', 'project_id' => 2, 'name' => 'External', 'status' => 'pending', 'start_date' => null, 'deadline' => null, 'priority' => 3, 'parent_task_id' => null, 'archived' => 0, 'project_name' => 'Beta' ),
        );
    }

    public function findProject( $project_id ) { return (object) array( 'id' => 1, 'board_name' => 'board_a', 'name' => 'Alpha' ); }
    public function findNativeTasks( $project_id ) { $this->workspace_read_calls++; return array( $this->tasks[10], $this->tasks[11] ); }
    public function findAssociations( $project_id ) { $this->workspace_read_calls++; return $this->associations; }
    public function findWorkspaceRelationships( $project_id ) { $this->workspace_read_calls++; return $this->relationships; }
    public function findTasksByIds( $ids ) {
        $this->workspace_read_calls++;
        $rows = array();
        foreach ( array_unique( array_map( 'absint', (array) $ids ) ) as $id ) {
            if ( isset( $this->tasks[ $id ] ) ) {
                $rows[] = $this->tasks[ $id ];
            }
        }
        return $rows;
    }
    public function findTask( $task_id ) { return $this->tasks[ (int) $task_id ] ?? null; }
    public function findAssociationByTask( $project_id, $task_id ) {
        foreach ( $this->associations as $row ) {
            if ( (int) $row->task_id === (int) $task_id ) { return $row; }
        }
        return null;
    }
    public function createAssociation( $project_id, $task_id, $relation_type, $created_by ) {
        $id = count( $this->associations ) + 1;
        $this->associations[] = (object) array( 'id' => $id, 'task_id' => $task_id, 'relation_type' => $relation_type );
        return $id;
    }
    public function findAssociation( $project_id, $id ) {
        foreach ( $this->associations as $row ) { if ( (int) $row->id === (int) $id ) { return $row; } }
        return null;
    }
    public function updateAssociation( $project_id, $id, $relation_type ) {
        foreach ( $this->associations as $row ) { if ( (int) $row->id === (int) $id ) { $row->relation_type = $relation_type; return 1; } }
        return false;
    }
    public function deleteAssociation( $project_id, $id ) { return 1; }
    public function findRelationshipByEndpoints( $successor_id, $predecessor_id ) {
        foreach ( $this->relationships as $row ) { if ( (int) $row->task_id === (int) $successor_id && (int) $row->predecessor_id === (int) $predecessor_id ) { return $row; } }
        return null;
    }
    public function findRelationshipIdByEndpoints( $successor_id, $predecessor_id ) {
        $row = $this->findRelationshipByEndpoints( $successor_id, $predecessor_id );
        return $row ? (int) $row->id : 0;
    }
    public function findRelationship( $id ) { foreach ( $this->relationships as $row ) { if ( (int) $row->id === (int) $id ) { return $row; } } return null; }
    public function findPredecessorIds( $successor_id ) { $ids = array(); foreach ( $this->relationships as $row ) { if ( (int) $row->task_id === (int) $successor_id ) { $ids[] = (int) $row->predecessor_id; } } return $ids; }
}

final class ProjectReferenceHarnessTaskService {
    public $update_calls = 0;
    public function isTaskBlocked( $task_id ) { return 20 === (int) $task_id; }
    public function updateTask( $task_id, $data, $comment, $actor_id ) {
        unset( $task_id, $data, $comment, $actor_id );
        $this->update_calls++;
        return true;
    }
}

final class ProjectReferenceHarnessTaskPolicy {
    public $readable = true;
    public function canReadTask( $task_id, $actor_id ) {
        $readable = is_array( $this->readable )
            ? in_array( (int) $task_id, array_map( 'intval', $this->readable ), true )
            : (bool) $this->readable;
        return $readable ? true : new WP_Error( 'rest_forbidden', 'forbidden', array( 'status' => 403 ) );
    }
    public function canUpdateTask( $task_id, $actor_id ) { return true; }
}

final class ProjectReferenceHarnessBoardPolicy {
	public $last_read_actor = null;
	public $readable = true;
	public function canReadBoard( $board_name, $actor_id ) {
		$this->last_read_actor = (int) $actor_id;
		return $this->readable ? true : new WP_Error( 'rest_forbidden', 'forbidden', array( 'status' => 403 ) );
	}
    public function canManageBoard( $board_name, $actor_id ) { return true; }
}

final class ProjectReferenceHarnessBoardService {
    public $calls = array();
    public function getBoardDisplayName( $board_name ) {
        $this->calls[ $board_name ] = ( $this->calls[ $board_name ] ?? 0 ) + 1;
        return strtoupper( $board_name );
    }
}

final class ProjectReferenceHarnessProjectService {
    public $project;
    public function __construct() { $this->project = (object) array( 'id' => 1, 'board_name' => 'board_a', 'name' => 'Alpha' ); }
    public function getProjectUncached( $project_id ) { return $this->project; }
}

final class ProjectReferenceHarnessStatusService {
    public $calls = array();

    public function getStatuses( $board_name ) {
        $this->calls[ $board_name ] = ( $this->calls[ $board_name ] ?? 0 ) + 1;

        return 'board_a' === $board_name
            ? array(
                array(
                    'key'        => 'review',
                    'label'      => 'Review Queue',
                    'color'      => '#12ab34',
                    'is_active'  => true,
                    'is_system'  => false,
                    'version'    => 3,
                ),
            )
            : array(
                array(
                    'key'        => 'pending',
                    'label'      => 'Queued',
                    'color'      => '#34ab12',
                    'is_active'  => true,
                    'is_system'  => true,
                    'version'    => 2,
                ),
            );
    }
}

$repository = new ProjectReferenceHarnessRepository();
$task_service = new ProjectReferenceHarnessTaskService();
$task_policy = new ProjectReferenceHarnessTaskPolicy();
$board_policy = new ProjectReferenceHarnessBoardPolicy();
$board_service = new ProjectReferenceHarnessBoardService();
$project_service = new ProjectReferenceHarnessProjectService();
$status_service = new ProjectReferenceHarnessStatusService();
$service = new \Pandatask\Application\Project\ProjectReferenceService(
    $repository,
	$task_service,
	$task_policy,
	$board_policy,
    $board_service,
    $project_service,
    $status_service
);
$failures = array();
$assert = static function ( $condition, $message ) use ( &$failures ) { if ( ! $condition ) { $failures[] = $message; } };
$node_by_key = static function ( $workspace, $key ) {
	foreach ( $workspace['tasks'] as $node ) {
		if ( $key === $node['workspace_key'] ) {
			return $node;
		}
	}
	return null;
};

$repository->associations[] = (object) array( 'id' => 8, 'task_id' => 20, 'relation_type' => 'included' );
$repository->relationships[] = (object) array( 'id' => 9, 'task_id' => 10, 'predecessor_id' => 20, 'predecessor_status' => 'pending', 'predecessor_archived' => 0 );
$repository->relationships[] = (object) array( 'id' => 12, 'task_id' => 11, 'predecessor_id' => 10, 'predecessor_status' => 'review', 'predecessor_archived' => 0 );
$source_project_snapshot = serialize( $project_service->project );
$source_task_snapshots = array_map( 'serialize', $repository->tasks );
$workspace = $service->getWorkspace( 1, 7 );
$native_node = $node_by_key( $workspace, 'task-10' );
$native_child_node = $node_by_key( $workspace, 'task-11' );
$external_node = $node_by_key( $workspace, 'task-20' );
$assert( ! is_wp_error( $workspace ), 'Workspace should be readable.' );
$assert( 7 === $board_policy->last_read_actor, 'Workspace reads must authorize the supplied actor, not anonymous user zero.' );
$assert( 2 === $workspace['counts']['native'] && 1 === $workspace['counts']['external'] && 0 === $workspace['counts']['restricted'], 'Native/external counts should be distinct.' );
$assert( 2 === $workspace['counts']['open'] && 0 === $workspace['counts']['done'], 'Workspace open and done counts should split the project own tasks by the done status key (I-14).' );
// The project list must use the same definition: ProjectRepository
// reads the project own, not archived tasks in one query and splits
// them into open and done there, instead of filtering done out of the
// query so the two surfaces count different sets (C-08).
$project_repository_code = file_get_contents( dirname( __DIR__ ) . '/src/Infrastructure/Persistence/ProjectRepository.php' );
$assert( false !== strpos( $project_repository_code, "AND t.archived = 0\"" ) && false === strpos( $project_repository_code, "AND t.status != 'done'" ), 'Project list task query should not filter done tasks out before counting.' );
$assert( false !== strpos( $project_repository_code, "'done' === (string) \$task->status" ), 'Project list counts should split own tasks into done by the done status key, matching the workspace reader.' );
$assert( false !== strpos( $project_repository_code, 'task_counts' ), 'Project list rows should carry task_counts for the index and sidebar.' );
$assert( null !== $external_node, 'Visible external tasks should use canonical task keys.' );
$assert( 'Review Queue' === $native_node['status_definition']['label'] && '#12ab34' === $native_node['status_definition']['color'], 'Native workspace nodes should include custom status definitions.' );
$assert( 'Queued' === $external_node['status_definition']['label'] && '#34ab12' === $external_node['status_definition']['color'], 'Readable external workspace nodes should include renamed status definitions.' );
$assert( 1 === ( $status_service->calls['board_a'] ?? 0 ) && 1 === ( $status_service->calls['board_b'] ?? 0 ), 'Workspace status definitions should be fetched once per board.' );
$assert( in_array( 'included', $external_node['relation_types'], true ) && in_array( 'dependency', $external_node['relation_types'], true ), 'Shared readable external relation types should merge.' );
$assert( true === $external_node['is_blocked'], 'Readable external nodes should use canonical dependency blocked state.' );
$assert( true === $native_node['is_blocked'], 'Cross-project dependency should block its successor.' );
$assert( 'task-10' === $native_child_node['parent_workspace_key'], 'Native child nodes should resolve parent workspace keys.' );
$assert( in_array( 'task-10', $native_child_node['predecessor_keys'], true ), 'Native child nodes should expose readable predecessor workspace keys.' );
$assert( in_array( 'task-20', $native_node['predecessor_keys'], true ), 'Native successor nodes should expose readable external predecessor workspace keys.' );
$assert( $project_service->project !== $workspace['project'], 'Workspace project decoration should return a clone of the input project object.' );
$assert( $source_project_snapshot === serialize( $project_service->project ), 'Workspace reads must not mutate the input project object.' );
$assert( $source_task_snapshots === array_map( 'serialize', $repository->tasks ), 'Workspace reads must not mutate task row objects.' );
$workspace_snapshot = serialize( $workspace );
$repeat_workspace = $service->getWorkspace( 1, 7 );
$assert( $workspace_snapshot === serialize( $repeat_workspace ), 'Repeated workspace reads should return a stable snapshot.' );
$assert( $source_project_snapshot === serialize( $project_service->project ), 'Repeated workspace reads must not mutate the input project object.' );
$assert( $source_task_snapshots === array_map( 'serialize', $repository->tasks ), 'Repeated workspace reads must not mutate task row objects.' );

$repository->workspace_read_calls = 0;
$board_policy->readable = false;
$denied_workspace = $service->getWorkspace( 1, 7 );
$assert( is_wp_error( $denied_workspace ), 'Project read denial should be returned unchanged.' );
$assert( 0 === $repository->workspace_read_calls, 'Project denial must happen before any repository workspace reads.' );
$board_policy->readable = true;

$task_policy->readable = false;
$repository->tasks[20]->name = 'PRIVATE_TASK_NAME_20';
$repository->tasks[20]->status = 'private_status_20';
$repository->tasks[20]->board_name = 'private_board_20';
$repository->tasks[20]->project_name = 'PRIVATE_PROJECT_NAME_20';
$private_task_snapshot = serialize( $repository->tasks[20] );
$restricted = $service->getWorkspace( 1, 7 );
$restricted_nodes = array_values( array_filter( $restricted['tasks'], static function ( $task ) { return ! empty( $task['restricted'] ); } ) );
$restricted_node = $restricted_nodes[0] ?? array();
$restricted_json = json_encode( $restricted_node );
$restricted_keys = array_keys( $restricted_node );
sort( $restricted_keys );
$allowed_restricted_keys = array( 'deadline', 'is_blocked', 'name', 'origin', 'parent_workspace_key', 'predecessor_keys', 'priority', 'relation_types', 'restricted', 'start_date', 'status', 'task_id', 'visible_in_visuals', 'workspace_key' );
sort( $allowed_restricted_keys );
$assert( ! empty( $restricted_nodes ), 'Unreadable external references should produce placeholders.' );
$assert( $allowed_restricted_keys === $restricted_keys, 'Restricted placeholders should expose only the metadata whitelist.' );
$assert( ! array_key_exists( 'status_definition', $restricted_node ), 'Restricted placeholders must omit status definitions.' );
$assert( null === ( $restricted_node['task_id'] ?? null ) && 'Restricted external task' === ( $restricted_node['name'] ?? null ), 'Restricted placeholders must not expose task identity.' );
$assert( ! array_key_exists( 'board_name', $restricted_node ) && ! array_key_exists( 'project_id', $restricted_node ), 'Restricted placeholders must omit board/project metadata.' );
$assert( false === strpos( $restricted_json, 'PRIVATE_TASK_NAME_20' ) && false === strpos( $restricted_json, 'private_status_20' ) && false === strpos( $restricted_json, 'private_board_20' ) && false === strpos( $restricted_json, 'PRIVATE_PROJECT_NAME_20' ) && false === strpos( $restricted_json, '20' ), 'Restricted placeholders must not disclose private task values or IDs.' );
$assert( 0 === ( $status_service->calls['private_board_20'] ?? 0 ), 'Restricted placeholders must not request status definitions.' );
$assert( 0 === ( $board_service->calls['private_board_20'] ?? 0 ), 'Restricted placeholders must not request a board display name.' );
$assert( 0 === ( $GLOBALS['pandatask_test_transient_reads']['pandat69_board_url_private_board_20'] ?? 0 ), 'Restricted placeholders must not resolve a task URL.' );
$assert( $private_task_snapshot === serialize( $repository->tasks[20] ), 'Restricted reads must not mutate source task row objects.' );
$export = $service->exportReferences( 1, 7 );
$assert( 2 === (int) $export['omitted_restricted'], 'Restricted export entries should be omitted and counted.' );
$restricted_delete = $service->deleteReference( 1, 'dependency-9', 7 );
$assert( is_wp_error( $restricted_delete ) && 'rest_dependency_predecessor_forbidden' === $restricted_delete->get_error_code(), 'Restricted dependencies must not be silently reported as deleted.' );
$assert( 1 === ( $status_service->calls['board_a'] ?? 0 ) && 1 === ( $status_service->calls['board_b'] ?? 0 ), 'Workspace status definition cache should survive repeated workspace reads.' );
$repository->tasks[20]->name = 'External';
$repository->tasks[20]->status = 'pending';
$repository->tasks[20]->board_name = 'board_b';
$repository->tasks[20]->project_name = 'Beta';

$task_policy->readable = array( 20 );
$readable_ids = new ReflectionMethod( \Pandatask\Application\Project\ProjectReferenceService::class, 'readablePredecessorIds' );
$readable_ids->setAccessible( true );
$assert( array( 20 ) === $readable_ids->invoke( $service, array( 10, 20 ), 7 ), 'Dependency updates must forward only readable existing predecessor IDs.' );
$successful_dependency_delete = $service->deleteReference( 1, 'dependency-9', 7 );
$assert( true === $successful_dependency_delete, 'Dependency deletion should preserve the existing successful mutation behavior.' );

$lock_context = 'Pandatask\Infrastructure\Persistence\DatabaseContext';
$lock_context::$lock_available = false;
$update_calls_before_lock_failure = $task_service->update_calls;
$lock_failure = $service->createReference(
    1,
    array(
        'relation_type'       => 'dependency',
        'predecessor_task_id' => 20,
        'successor_task_id'   => 10,
    ),
    7
);
$assert(
    is_wp_error( $lock_failure )
    && 'pandatask_dependency_graph_unavailable' === $lock_failure->get_error_code()
    && 503 === (int) ( $lock_failure->get_error_data()['status'] ?? 0 ),
    'Dependency creation must return 503 when the graph lock is unavailable.'
);
$assert( $update_calls_before_lock_failure === $task_service->update_calls, 'Dependency lock failure must prevent the task mutation call.' );
$lock_failure = $service->deleteReference( 1, 'dependency-9', 7 );
$assert(
    is_wp_error( $lock_failure )
    && 'pandatask_dependency_graph_unavailable' === $lock_failure->get_error_code()
    && 503 === (int) ( $lock_failure->get_error_data()['status'] ?? 0 ),
    'Dependency deletion must return 503 when the graph lock is unavailable.'
);
$lock_context::$lock_available = true;
$assert( $lock_context::$lock_released > 0, 'Successful dependency lock acquisitions must be released.' );

$oversized_import = $service->importReferences(
	1,
	array(
		'version'    => 1,
		'references' => array_fill( 0, 501, array( 'relation_type' => 'included', 'task_id' => 20 ) ),
	),
	7
);
$assert( is_wp_error( $oversized_import ) && 'rest_import_too_large' === $oversized_import->get_error_code(), 'REST imports must reject more than 500 references before processing.' );

// I-14 count definition: one of the two own tasks done moves it from
// open to done in the workspace counts, the same split the project
// list makes from its single own-tasks query.
$repository->tasks[11]->status = 'done';
$task_policy->readable = true;
$done_workspace = $service->getWorkspace( 1, 7 );
$assert( 1 === $done_workspace['counts']['open'] && 1 === $done_workspace['counts']['done'] && 2 === $done_workspace['counts']['native'], 'A done own task should count as done, not open, in the workspace counts (I-14).' );
$repository->tasks[11]->status = 'review';

$schema = file_get_contents( dirname( __DIR__ ) . '/src/Infrastructure/Setup/DatabaseLifecycle.php' );
$assert( false !== strpos( $schema, "private const DB_VERSION = '1.0.33'" ), 'Database version should be 1.0.33.' );
$assert( false !== strpos( $schema, 'project_task_references' ), 'Project reference table should be part of the lifecycle.' );
$routes = file_get_contents( dirname( __DIR__ ) . '/src/Http/Rest/V1/ProjectReferenceRouteRegistrar.php' );
$assert( false !== strpos( $routes, '/projects/(?P<id>\\d+)/workspace' ), 'Workspace route should be registered.' );
$assert( false !== strpos( $routes, '(?P<reference_key>(?:reference|dependency)-\\d+)' ), 'Reference and dependency keys should be constrained at the route boundary.' );
$delete_code = file_get_contents( dirname( __DIR__ ) . '/src/Application/Task/TaskMutationService.php' );
$assert( false !== strpos( $delete_code, 'deleteTaskProjectReferences' ), 'Task deletion should clean project associations.' );
$assert( false !== strpos( $delete_code, 'deleteProjectTaskReference' ), 'Task project moves should clean redundant associations.' );

if ( ! empty( $failures ) ) {
    fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
    exit( 1 );
}

echo "Project reference backend tests passed.\n";
