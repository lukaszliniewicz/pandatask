<?php
/**
 * Focused project flow-layout contract harness.
 *
 * Run with: php tests/project-flow-layout.php
 */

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

        public function get_error_code() { return $this->code; }
        public function get_error_message() { return $this->message; }
        public function get_error_data() { return $this->data; }
    }
}

if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $value ) { return $value instanceof WP_Error; }
}
if ( ! function_exists( '__' ) ) {
    function __( $text, $domain = null ) { unset( $domain ); return $text; }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
    function get_current_user_id() { return 7; }
}
if ( ! function_exists( 'wp_json_encode' ) ) {
    function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
}

if ( ! class_exists( 'Pandatask\Infrastructure\Persistence\DatabaseContext' ) ) {
    eval(
        'namespace Pandatask\Infrastructure\Persistence; final class DatabaseContext {
            public static $begin_result = true;
            public static $commit_result = true;
            public static $begins = 0;
            public static $commits = 0;
            public static $rollbacks = 0;
            public static function getDbPrefix() { return "wp_pandat69_"; }
            public static function beginTransaction() { self::$begins++; return self::$begin_result; }
            public static function commit() { self::$commits++; return self::$commit_result; }
            public static function rollback() { self::$rollbacks++; return true; }
        }'
    );
}

require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/ProjectFlowLayoutRepository.php';
require_once dirname( __DIR__ ) . '/src/Application/Security/BoardAccessPolicy.php';
require_once dirname( __DIR__ ) . '/src/Application/Project/ProjectReferenceService.php';
require_once dirname( __DIR__ ) . '/src/Application/Project/ProjectFlowLayoutService.php';

final class ProjectFlowLayoutTestRepository {
    public $project = null;
    public $layout = null;
    public $insert_result = true;
    public $update_result = 1;
    public $lock_calls = 0;
    public $writes = array();

    public function lockProject( $project_id ) {
        $this->lock_calls++;
        return $this->project;
    }

    public function findLayout( $project_id ) { return $this->layout; }

    public function insertLayout( $project_id, $revision, $layout_json, $updated_by, $updated_at ) {
        $this->writes[] = array( 'type' => 'insert', 'project_id' => $project_id, 'revision' => $revision, 'json' => $layout_json );
        if ( ! $this->insert_result ) {
            return false;
        }
        $this->layout = (object) array( 'project_id' => $project_id, 'revision' => $revision, 'layout_json' => $layout_json, 'updated_by' => $updated_by, 'updated_at' => $updated_at );
        return true;
    }

    public function updateLayout( $project_id, $expected_revision, $revision, $layout_json, $updated_by, $updated_at ) {
        $this->writes[] = array( 'type' => 'update', 'project_id' => $project_id, 'expected_revision' => $expected_revision, 'revision' => $revision, 'json' => $layout_json );
        if ( 1 !== $this->update_result ) {
            return $this->update_result;
        }
        $this->layout->revision = $revision;
        $this->layout->layout_json = $layout_json;
        $this->layout->updated_by = $updated_by;
        $this->layout->updated_at = $updated_at;
        return 1;
    }
}

final class ProjectFlowLayoutTestWorkspaceService {
    public $workspace;
    public $error = null;
    public $calls = 0;

    public function getWorkspace( $project_id, $actor_id ) {
        $this->calls++;
        return null !== $this->error ? $this->error : $this->workspace;
    }
}

final class ProjectFlowLayoutTestBoardPolicy {
    public $manage = true;
    public $read = true;
    public function canManageBoard( $board_name, $actor_id ) {
        return $this->manage ? true : new WP_Error( 'rest_forbidden', 'forbidden', array( 'status' => 403 ) );
    }
    public function canReadBoard( $board_name, $actor_id ) {
        return $this->read ? true : new WP_Error( 'rest_forbidden', 'forbidden', array( 'status' => 403 ) );
    }
}

$failures = array();
$assert = static function ( $condition, $message ) use ( &$failures ) {
    if ( ! $condition ) {
        $failures[] = $message;
    }
};
$assert_error = static function ( $value, $code, $status, $message ) use ( &$failures ) {
    if ( ! ( $value instanceof WP_Error ) || $code !== $value->get_error_code() || $status !== (int) ( $value->get_error_data()['status'] ?? 0 ) ) {
        $failures[] = $message;
    }
};
$json = static function ( $density, $positions, $accents ) {
    return json_encode(
        array(
            'density' => $density,
            'positions' => (object) $positions,
            'accents' => (object) $accents,
        )
    );
};

$repository = new ProjectFlowLayoutTestRepository();
$repository->project = (object) array( 'id' => 1, 'board_name' => 'group_4' );
$workspace_service = new ProjectFlowLayoutTestWorkspaceService();
$workspace_service->workspace = array(
    'project' => (object) array( 'id' => 1, 'board_name' => 'group_4' ),
    'tasks' => array(
        array( 'workspace_key' => 'task-1', 'visible_in_visuals' => true ),
        array( 'workspace_key' => 'restricted-dependency-1', 'visible_in_visuals' => true ),
        array( 'workspace_key' => 'task-99', 'visible_in_visuals' => false ),
    ),
);
$board_policy = new ProjectFlowLayoutTestBoardPolicy();
$service = new \Pandatask\Application\Project\ProjectFlowLayoutService( $repository, $workspace_service, $board_policy );

$empty = $service->getLayout( 1, 7 );
$assert( ! is_wp_error( $empty ) && 0 === $empty['revision'] && 'expanded' === $empty['density'], 'An absent layout should return the expanded revision-zero default.' );
$assert( $empty['positions'] instanceof stdClass && $empty['accents'] instanceof stdClass, 'Empty layout maps should serialize as JSON objects.' );

$repository->layout = (object) array(
    'project_id' => 1,
    'revision' => 0,
    'layout_json' => $json( 'expanded', array( 'task-99' => array( 'x' => 8, 'y' => 9 ) ), array( 'task-99' => 'violet' ) ),
    'updated_by' => 3,
    'updated_at' => '2026-09-07 00:00:00',
);
$canonical_before = $workspace_service->workspace['tasks'];
$saved = $service->saveLayout(
    1,
    array(
        'expected_revision' => 0,
        'density' => 'compact',
        'positions' => array( 'task-1' => array( 'x' => -12.5, 'y' => 20 ) ),
        'accents' => array( 'restricted-dependency-1' => 'blue' ),
    ),
    7
);
$assert( ! is_wp_error( $saved ) && 1 === $saved['revision'] && 'compact' === $saved['density'], 'A valid save should create revision one.' );
$stored = json_decode( $repository->layout->layout_json, true );
$assert( isset( $stored['positions']['task-99'] ) && isset( $stored['accents']['task-99'] ), 'Invisible entries should be preserved in stored metadata.' );
$read = $service->getLayout( 1, 8 );
$assert( ! is_wp_error( $read ) && isset( $read['positions']->{'task-1'} ) && ! isset( $read['positions']->{'task-99'} ), 'GET should filter invisible canonical keys.' );
$assert( isset( $read['accents']->{'restricted-dependency-1'} ) && ! isset( $read['accents']->{'task-99'} ), 'GET should filter invisible accent keys.' );

$board_policy->manage = false;
$forbidden = $service->saveLayout( 1, array( 'expected_revision' => 1, 'density' => 'expanded', 'positions' => array(), 'accents' => array() ), 8 );
$assert_error( $forbidden, 'rest_forbidden', 403, 'Ordinary readers must not save through the service.' );
$board_policy->manage = true;

$missing_workspace = new ProjectFlowLayoutTestWorkspaceService();
$missing_workspace->error = new WP_Error( 'rest_project_not_found', 'missing', array( 'status' => 404 ) );
$missing_service = new \Pandatask\Application\Project\ProjectFlowLayoutService( $repository, $missing_workspace, $board_policy );
$assert_error( $missing_service->getLayout( 99, 7 ), 'rest_project_not_found', 404, 'Missing projects must fail closed on read.' );

$stale = $service->saveLayout( 1, array( 'expected_revision' => 0, 'density' => 'expanded', 'positions' => array(), 'accents' => array() ), 7 );
$assert_error( $stale, 'pandatask_flow_layout_conflict', 409, 'A stale editor must receive a conflict.' );
$assert( 1 === count( $repository->writes ), 'A stale save must not write a second layout revision.' );

$repository->update_result = 0;
$failure_before = \Pandatask\Infrastructure\Persistence\DatabaseContext::$rollbacks;
$failed_update = $service->saveLayout( 1, array( 'expected_revision' => 1, 'density' => 'expanded', 'positions' => array(), 'accents' => array() ), 7 );
$assert_error( $failed_update, 'pandatask_flow_layout_error', 500, 'An affected-row failure must be reported as a save error.' );
$assert( \Pandatask\Infrastructure\Persistence\DatabaseContext::$rollbacks > $failure_before, 'A failed save must roll back.' );
$repository->update_result = 1;

$validation_cases = array(
    array( 'expected_revision' => 1, 'density' => 'expanded', 'positions' => array(), 'accents' => array(), 'extra' => true ),
    array( 'expected_revision' => 1, 'density' => 'expanded', 'positions' => array( 'task-1' => array( 'x' => 1, 'y' => 2 ) ), 'accents' => array( 'task-1' => 'red' ) ),
    array( 'expected_revision' => 1, 'density' => 'expanded', 'positions' => array( 'task-404' => array( 'x' => 1, 'y' => 2 ) ), 'accents' => array() ),
    array( 'expected_revision' => 1, 'density' => 'expanded', 'positions' => array( 'task-1' => array( 'x' => INF, 'y' => 2 ) ), 'accents' => array() ),
);
foreach ( $validation_cases as $index => $case ) {
    $assert_error( $service->saveLayout( 1, $case, 7 ), 'pandatask_invalid_flow_layout', 400, 'Invalid layout input case ' . $index . ' should be rejected.' );
}
$too_many = array();
for ( $index = 0; $index < 5001; $index++ ) {
    $too_many[ 'task-' . $index ] = array( 'x' => 0, 'y' => 0 );
}
$assert_error( $service->saveLayout( 1, array( 'expected_revision' => 1, 'density' => 'expanded', 'positions' => $too_many, 'accents' => array() ), 7 ), 'pandatask_invalid_flow_layout', 400, 'Excessive position maps should be rejected.' );

$assert( $canonical_before === $workspace_service->workspace['tasks'], 'Layout operations must not mutate canonical task nodes.' );

// Visible omissions clear presentation metadata; invisible keys remain intact.
$cleared = $service->saveLayout( 1, array( 'expected_revision' => 1, 'density' => 'expanded', 'positions' => array(), 'accents' => array() ), 7 );
$assert( ! is_wp_error( $cleared ) && 2 === $cleared['revision'] && '{}' === json_encode( $cleared['positions'] ) && '{}' === json_encode( $cleared['accents'] ), 'Omitting visible keys must clear them from the shared presentation.' );
$assert( isset( json_decode( $repository->layout->layout_json, true )['positions']['task-99'] ), 'Clearing visible keys must retain hidden metadata.' );

// First saves and a second editor starting at revision zero use the same CAS rule.
$first_repo = new ProjectFlowLayoutTestRepository();
$first_repo->project = $repository->project;
$first_service = new \Pandatask\Application\Project\ProjectFlowLayoutService( $first_repo, $workspace_service, $board_policy );
$first_body = array( 'expected_revision' => 0, 'density' => 'compact', 'positions' => array(), 'accents' => array() );
$first_save = $first_service->saveLayout( 1, $first_body, 7 );
$assert( ! is_wp_error( $first_save ) && 1 === $first_save['revision'] && 'insert' === $first_repo->writes[0]['type'], 'An absent record must insert revision one.' );
$assert_error( $first_service->saveLayout( 1, $first_body, 8 ), 'pandatask_flow_layout_conflict', 409, 'A second first-save attempt must conflict instead of replacing the first.' );
$assert( 1 === count( $first_repo->writes ), 'The stale first-save attempt must not write.' );

// The final merged document, including entries hidden from this actor, is bounded.
foreach ( array( 'count', 'bytes' ) as $limit_case ) {
    $limit_repo = new ProjectFlowLayoutTestRepository();
    $limit_repo->project = $repository->project;
    $hidden = array();
    $hidden_count = 'count' === $limit_case ? 5000 : 2500;
    for ( $index = 0; $index < $hidden_count; $index++ ) {
        $key = 'hidden-' . $index . ( 'bytes' === $limit_case ? str_repeat( 'h', 400 ) : '' );
        $hidden[$key] = array( 'x' => 0, 'y' => 0 );
    }
    $limit_repo->layout = (object) array( 'revision' => 3, 'layout_json' => $json( 'expanded', $hidden, array() ) );
    $limit_workspace = clone $workspace_service;
    $submitted = array();
    $visible_count = 'count' === $limit_case ? 1 : 2500;
    for ( $index = 0; $index < $visible_count; $index++ ) {
        $key = 'visible-' . $index . ( 'bytes' === $limit_case ? str_repeat( 'v', 400 ) : '' );
        $submitted[$key] = array( 'x' => 16, 'y' => 16 );
        $limit_workspace->workspace['tasks'][] = array( 'workspace_key' => $key, 'visible_in_visuals' => true );
    }
    $limit_service = new \Pandatask\Application\Project\ProjectFlowLayoutService( $limit_repo, $limit_workspace, $board_policy );
    $before_layout = clone $limit_repo->layout;
    $rollbacks = \Pandatask\Infrastructure\Persistence\DatabaseContext::$rollbacks;
    $assert_error( $limit_service->saveLayout( 1, array( 'expected_revision' => 3, 'density' => 'compact', 'positions' => $submitted, 'accents' => array() ), 7 ), 'pandatask_flow_layout_limit', 400, 'Merged document ' . $limit_case . ' limit must reject an otherwise valid submission.' );
    $assert( $before_layout == $limit_repo->layout && empty( $limit_repo->writes ), 'Merged limit rejection must leave the document and revision unchanged.' );
    $assert( \Pandatask\Infrastructure\Persistence\DatabaseContext::$rollbacks === $rollbacks + 1, 'Merged limit rejection must roll back.' );
}

$first_repo->layout->layout_json = '{broken';
$assert_error( $first_service->getLayout( 1, 7 ), 'pandatask_flow_layout_error', 500, 'Corrupt storage must not be presented as an empty default.' );
$assert_error( $first_service->saveLayout( 1, array_merge( $first_body, array( 'expected_revision' => 1 ) ), 7 ), 'pandatask_flow_layout_error', 500, 'A save must not overwrite corrupt storage.' );
$assert( 1 === count( $first_repo->writes ), 'Corrupt storage must remain unchanged.' );

final class ProjectFlowLayoutTestWpdb {
    public $last_error = '';
    public $row = null;
    public $query_result = 1;
    public $insert_result = 1;
    public $delete_result = 1;
    public $queries = array();
    public $writes = array();

    public function prepare( $query, ...$args ) {
        $index = 0;
        return preg_replace_callback( '/%[ds]/', static function ( $match ) use ( $args, &$index ) {
            $arg = $args[ $index++ ];
            return '%d' === $match[0] ? (string) (int) $arg : "'" . addslashes( (string) $arg ) . "'";
        }, $query );
    }
    public function get_row( $query ) { $this->queries[] = $query; return $this->row; }
    public function query( $query ) { $this->queries[] = $query; return $this->query_result; }
    public function insert( $table, $data, $formats = null ) { $this->writes[] = array( 'table' => $table, 'data' => $data ); return $this->insert_result; }
    public function delete( $table, $where, $formats = null ) { $this->writes[] = array( 'table' => $table, 'where' => $where ); return $this->delete_result; }
}

global $wpdb;
$wpdb = new ProjectFlowLayoutTestWpdb();
$wpdb->row = (object) array( 'id' => 1, 'board_name' => 'group_4' );
$sql_repository = new \Pandatask\Infrastructure\Persistence\ProjectFlowLayoutRepository();
$sql_repository->lockProject( 1 );
$assert( false !== strpos( end( $wpdb->queries ), 'FOR UPDATE' ), 'Project locking must use SELECT FOR UPDATE.' );
$sql_repository->updateLayout( 1, 3, 4, '{}', 7, '2026-09-07 00:00:00' );
$assert( false !== strpos( end( $wpdb->queries ), 'AND revision = 3' ), 'Layout updates must include the revision predicate.' );
$wpdb->query_result = 0;
$assert( 0 === $sql_repository->updateLayout( 1, 3, 4, '{}', 7, '2026-09-07 00:00:00' ), 'Repository must expose zero affected rows.' );
$wpdb->query_result = false;
$thrown = false;
try {
    $sql_repository->updateLayout( 1, 3, 4, '{}', 7, '2026-09-07 00:00:00' );
} catch ( RuntimeException $exception ) {
    $thrown = true;
}
$assert( $thrown, 'Repository must throw on database update failure.' );

$schema = file_get_contents( dirname( __DIR__ ) . '/src/Infrastructure/Setup/DatabaseLifecycle.php' );
$assert( false !== strpos( $schema, "private const DB_VERSION = '1.0.35'" ), 'Database version must be 1.0.35.' );
$assert( false !== strpos( $schema, 'project_flow_layouts' ) && false !== strpos( $schema, 'layout_json LONGTEXT NOT NULL' ), 'Flow layout table schema must be declared and verified.' );
$delete_code = file_get_contents( dirname( __DIR__ ) . '/src/Infrastructure/Persistence/ProjectRepository.php' );
$assert( false !== strpos( $delete_code, 'project_flow_layouts' ), 'Project deletion must remove the project flow layout row.' );
$routes = file_get_contents( dirname( __DIR__ ) . '/src/Http/Rest/V1/ProjectFlowLayoutRouteRegistrar.php' );
$assert( false !== strpos( $routes, '/projects/(?P<id>\\d+)/flow-layout' ), 'Flow layout route should be registered.' );
$assert( false !== strpos( $routes, 'check_project_permission' ) && false !== strpos( $routes, 'check_project_manage_permission' ), 'Flow layout routes must use read and manage permissions.' );
$handler = file_get_contents( dirname( __DIR__ ) . '/src/Http/Rest/V1/ProjectFlowLayoutRouteHandler.php' );
$assert( false !== strpos( $handler, 'private, no-store' ), 'Flow layout responses must disable shared/private caching.' );

if ( ! empty( $failures ) ) {
    fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
    exit( 1 );
}

echo "Project flow layout tests passed.\n";
