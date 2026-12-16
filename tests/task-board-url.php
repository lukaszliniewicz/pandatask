<?php

/**
 * Focused checks for canonical task/project board URLs and service decoration.
 *
 * Run with: php tests/task-board-url.php
 */

namespace Pandatask\Integration\BuddyPress {
    final class BuddyPressSupport {
        public static function groupUrl( $group ) {
            return 'https://example.test/groups/' . $group->slug . '/';
        }
    }
}

namespace {
    if ( ! function_exists( '__' ) ) {
        function __( $text, $domain = null ) { return $text; }
    }
    if ( ! function_exists( 'absint' ) ) {
        function absint( $value ) { return abs( (int) $value ); }
    }
    if ( ! function_exists( 'wp_list_pluck' ) ) {
        function wp_list_pluck( $items, $field ) {
            return array_map( static function ( $item ) use ( $field ) { return $item->{$field}; }, $items );
        }
    }
    if ( ! function_exists( 'sanitize_key' ) ) {
        function sanitize_key( $key ) { return strtolower( preg_replace( '/[^a-z0-9_-]/', '', (string) $key ) ); }
    }
    if ( ! function_exists( 'sanitize_text_field' ) ) {
        function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
    }
    if ( ! function_exists( 'is_wp_error' ) ) {
        function is_wp_error( $value ) { return $value instanceof \WP_Error; }
    }
    if ( ! class_exists( 'WP_Error' ) ) {
        class WP_Error {
            private $code;
            private $message;
            private $data;
            public function __construct( $code = '', $message = '', $data = array() ) {
                $this->code = $code;
                $this->message = $message;
                $this->data = $data;
            }
            public function get_error_code() { return $this->code; }
            public function get_error_message() { return $this->message; }
            public function get_error_data() { return $this->data; }
        }
    }
    if ( ! function_exists( 'get_transient' ) ) {
        function get_transient( $key ) { return $GLOBALS['pandatask_url_transients'][ $key ] ?? false; }
    }
    if ( ! function_exists( 'set_transient' ) ) {
        function set_transient( $key, $value, $expiration ) {
            $GLOBALS['pandatask_url_transients'][ $key ] = $value;
            return true;
        }
    }
    if ( ! function_exists( 'delete_transient' ) ) {
        function delete_transient( $key ) {
            unset( $GLOBALS['pandatask_url_transients'][ $key ] );
            return true;
        }
    }
    if ( ! function_exists( 'trailingslashit' ) ) {
        function trailingslashit( $value ) { return rtrim( (string) $value, '/' ) . '/'; }
    }
    if ( ! function_exists( 'add_query_arg' ) ) {
        function add_query_arg( $key, $value, $url ) {
            return (string) $url . ( false === strpos( (string) $url, '?' ) ? '?' : '&' ) . rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
        }
    }
    if ( ! function_exists( 'get_permalink' ) ) {
        function get_permalink( $post_id ) { return 'https://example.test/shortcode-board/' . (int) $post_id . '/'; }
    }
    if ( ! function_exists( 'groups_get_group' ) ) {
        function groups_get_group( $group_id ) { return (object) array( 'slug' => 'group-' . (int) $group_id ); }
    }
    if ( ! function_exists( 'bp_core_get_user_domain' ) ) {
        function bp_core_get_user_domain( $user_id ) { return 'https://example.test/members/user-' . (int) $user_id . '/'; }
    }
    if ( ! function_exists( 'get_current_user_id' ) ) {
        function get_current_user_id() { return 7; }
    }
    if ( ! function_exists( 'user_can' ) ) {
        function user_can( $user_id, $capability ) { return false; }
    }
    if ( ! function_exists( 'is_user_logged_in' ) ) {
        function is_user_logged_in() { return true; }
    }

    if ( ! defined( 'DAY_IN_SECONDS' ) ) {
        define( 'DAY_IN_SECONDS', 86400 );
    }
    if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
        define( 'HOUR_IN_SECONDS', 3600 );
    }

    final class TaskBoardUrlTestWpdb {
        public $prefix = 'wp_';
        public $posts = 'wp_posts';
        public $shortcode_post_id = 0;
        public $project_rows = array();
        public $project_task_rows = array();
        public $project_query_count = 0;

        public function get_results( $query ) {
            ++$this->project_query_count;
            if ( false !== strpos( $query, 'FROM wp_pandat69_projects p' ) ) {
                return array_map( static function ( $row ) { return clone $row; }, $this->project_rows );
            }
            if ( false !== strpos( $query, 'FROM wp_pandat69_project_assignments' ) ) {
                return array();
            }
            if ( false !== strpos( $query, 'FROM wp_pandat69_tasks t' ) ) {
                return $this->project_task_rows;
            }
            throw new \RuntimeException( 'Unexpected project read query.' );
        }

        public function prepare( $query, ...$args ) {
            return $query;
        }

        public function esc_like( $value ) {
            return $value;
        }

        public function get_var( $query ) {
            return $this->shortcode_post_id;
        }
    }

    final class TaskBoardUrlTestBoardService {
        public function getBoardDisplayName( $board_name ) {
            return 'Board ' . $board_name;
        }
    }

    final class TaskBoardUrlTestCommentService {
        public function getComments( $task_id, $task ) {
            return array();
        }
    }

    final class TaskBoardUrlTestPolicy {
        public function canUpdateTask( $task_id, $viewer_id ) {
            return true;
        }
        public function canUpdateLoadedTask( $task, $viewer_id, $board_can_manage = null ) {
            return true;
        }
        public function canDeleteLoadedTask( $task, $viewer_id, $board_can_manage = null ) {
            return true;
        }
        public function canManageTaskRoles( $task_id, $viewer_id ) {
            return true;
        }
        public function canManageBoard( $board_name, $viewer_id ) {
            return true;
        }
    }

    final class TaskBoardUrlTestCountingBoardPolicy {
        public $manage_calls = array();

        public function canManageBoard( $board_name, $viewer_id ) {
            unset( $viewer_id );
            $this->manage_calls[ $board_name ] = ( $this->manage_calls[ $board_name ] ?? 0 ) + 1;
            return 'group_manage' === $board_name;
        }

        public function canReadBoard( $board_name, $viewer_id = null ) {
            unset( $board_name, $viewer_id );
            return true;
        }
    }

    final class TaskBoardUrlTestTaskReader {
        public $tasks = array();

        public function getTaskForAuthorization( $task_id ) {
            return $this->tasks[(int) $task_id] ?? null;
        }
    }

    final class TaskBoardUrlTestInboxPolicy {
        public function canTriageInbox( $owner_user_id, $user_id ) {
            return 8 === (int) $owner_user_id && 7 === (int) $user_id;
        }
    }

    final class TaskBoardUrlTestStatusService {
        public function getStatuses( $board_name ) {
            return array(
                array(
                    'key'        => 'pending',
                    'label'      => 'Queued',
                    'color'      => '#b7791f',
                    'is_active'  => true,
                    'is_system'  => true,
                    'version'    => 1,
                ),
            );
        }
    }

    final class TaskBoardUrlTestTaskRepository {
        public $task;
        public $tasks;

        public function findById( $task_id ) {
            return $this->task;
        }

        public function findForBoard( ...$arguments ) {
            return $this->tasks;
        }
    }

    final class TaskBoardUrlTestProjectRepository {
        public $projects = array();
        public $project;

        public function findForBoard( $board_name ) {
            return $this->projects;
        }

        public function findForUserWorkspace( $user_id, $board_names ) {
            return $this->projects;
        }

        public function findById( $project_id ) {
            return $this->project;
        }
    }

    $GLOBALS['pandatask_url_transients'] = array();
    $GLOBALS['wpdb'] = new TaskBoardUrlTestWpdb();
    $failures = array();
    $assert = static function ( $condition, $message ) use ( &$failures ) {
        if ( ! $condition ) {
            $failures[] = $message;
        }
    };

    require_once dirname( __DIR__ ) . '/src/Infrastructure/Notifications/TaskBoardUrlResolver.php';
    require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/DatabaseContext.php';
    require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/TaskStatusRepository.php';
    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskStatusService.php';
    require_once dirname( __DIR__ ) . '/src/Infrastructure/Media/ProtectedAttachmentService.php';
    require_once dirname( __DIR__ ) . '/src/Domain/Task/TaskChecklist.php';
    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskAuthorizationReader.php';
    require_once dirname( __DIR__ ) . '/src/Application/Security/InboxAccessPolicy.php';
    require_once dirname( __DIR__ ) . '/src/Application/Security/TaskAccessPolicy.php';
    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskService.php';
    require_once dirname( __DIR__ ) . '/src/Application/Project/ProjectService.php';
    require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/ProjectRepository.php';
    require_once dirname( __DIR__ ) . '/src/Http/Rest/V1/Support/RequestHelper.php';

    use Pandatask\Application\Project\ProjectService;
    use Pandatask\Application\Task\TaskService;
    use Pandatask\Http\Rest\V1\Support\RequestHelper;
    use Pandatask\Infrastructure\Notifications\TaskBoardUrlResolver;

    $group_task_url = TaskBoardUrlResolver::resolve( 'group_42', 7 );
    $assert( 'https://example.test/groups/group-42/tasks?open_task=7' === $group_task_url, 'Group task URLs must use the BuddyPress group task base.' );
    $assert( 'https://example.test/groups/group-42/tasks?pandatask_project=12' === TaskBoardUrlResolver::resolveProject( 'group_42', 12 ), 'Project URLs must append the canonical project query parameter.' );
    $assert( 'https://example.test/members/user-8/tasks?open_task=7' === TaskBoardUrlResolver::resolve( 'user_8', 7 ), 'Private task URLs must use the owner\'s BuddyPress task page.' );
    $assert( 'https://example.test/members/user-8/tasks?pandatask_project=12' === TaskBoardUrlResolver::resolveProject( 'user_8', 12 ), 'Private project URLs must use the owner\'s BuddyPress task page.' );
    $assert( false === TaskBoardUrlResolver::resolveProject( 'group_42', 0 ), 'Nonpositive project IDs must not produce links.' );
    $assert( false === TaskBoardUrlResolver::resolveProject( 'group_42', 'not-an-id' ), 'Invalid project IDs must not produce links.' );

    $GLOBALS['wpdb']->shortcode_post_id = 101;
    $shortcode_url = TaskBoardUrlResolver::resolve( 'standard' );
    $assert( 'https://example.test/shortcode-board/101/' === $shortcode_url, 'Non-group boards must retain shortcode URL fallback.' );
    $assert( 'https://example.test/shortcode-board/101/?open_task=7' === TaskBoardUrlResolver::resolve( 'standard', 7 ), 'Task links must preserve the resolved shortcode base.' );

    $GLOBALS['wpdb']->shortcode_post_id = 0;
    $assert( false === TaskBoardUrlResolver::resolve( 'unresolved', 7 ), 'Unresolved boards must return false for tasks.' );
    $assert( false === TaskBoardUrlResolver::resolveProject( 'unresolved', 12 ), 'Unresolved boards must return false for projects.' );

    $GLOBALS['wpdb']->shortcode_post_id = 101;
    $GLOBALS['pandatask_url_transients']['pandat69_board_url_standard'] = 'https://example.test/board/';
    $canonical_task = (object) array(
        'id'              => 7,
        'board_name'      => 'standard',
        'name'            => 'Cached task',
        'description'     => '',
        'attachment_type' => '',
        'checklist_json'  => '[{"id":"links","text":"Check links","checked":true},{"id":"send","text":"Send newsletter","checked":false}]',
        'checklist_version' => 3,
    );
    $task_repository = new TaskBoardUrlTestTaskRepository();
    $task_repository->task = $canonical_task;
    $task_repository->tasks = array( $canonical_task );
    $task_service = new TaskService(
        $task_repository,
        new TaskBoardUrlTestBoardService(),
        new TaskBoardUrlTestCommentService(),
        new \stdClass(),
        new class() { public function canManageBoard() { return false; } },
        new TaskBoardUrlTestPolicy()
    );
    $decorated_task = $task_service->getTask( 7 );
    $assert( 'https://example.test/board/?open_task=7' === $decorated_task->frontend_url, 'Task detail decoration must expose the authoritative task URL.' );
    $assert( ! property_exists( $canonical_task, 'frontend_url' ), 'Task URL decoration must not mutate the canonical task object.' );
    $assert( 2 === count( $decorated_task->checklist ) && 'links' === $decorated_task->checklist[0]['id'], 'Task reads must decode stored checklist items before removing raw storage fields.' );
    $assert( 3 === $decorated_task->checklist_version && 2 === $decorated_task->checklist_total && 1 === $decorated_task->checklist_checked, 'Task detail reads must retain the saved checklist revision and counts.' );
    $assert( true === $decorated_task->can_edit_checklist && ! property_exists( $decorated_task, 'checklist_json' ), 'Task detail exposes checklist permission without leaking raw storage fields.' );
    $assert( property_exists( $canonical_task, 'checklist_json' ), 'Checklist decoration must not erase the canonical or cached storage value.' );
    $decorated_tasks = $task_service->getTasks( 'standard' );
    $assert( 'https://example.test/board/?open_task=7' === $decorated_tasks[0]->frontend_url, 'Task list decoration must expose the authoritative task URL.' );
    $assert( ! property_exists( $canonical_task, 'frontend_url' ), 'Task list URL decoration must not mutate the cached task object.' );
    $assert( $decorated_task->checklist === $decorated_tasks[0]->checklist && ! property_exists( $decorated_tasks[0], 'checklist_json' ), 'Task collections must expose the same saved checklist items as task details.' );

    // List decoration: can_edit/can_delete come from the loaded policy
    // rule with no per-row authorization read, and the board-manager
    // decision is asked once per board. The viewer here is user 7.
    $editability_reader = new TaskBoardUrlTestTaskReader();
    $counting_board_policy = new TaskBoardUrlTestCountingBoardPolicy();
    $editability_policy = new \Pandatask\Application\Security\TaskAccessPolicy( $editability_reader, $counting_board_policy, new TaskBoardUrlTestInboxPolicy() );
    $editability_service = new TaskService(
        new TaskBoardUrlTestTaskRepository(),
        new TaskBoardUrlTestBoardService(),
        new TaskBoardUrlTestCommentService(),
        new \stdClass(),
        $counting_board_policy,
        $editability_policy,
        new TaskBoardUrlTestStatusService()
    );
    $make_editability_task = static function ( $id, $board_name, $creator_id, $assigned, $supervisors, $inbox_state = null ) {
        return (object) array(
            'id' => $id,
            'board_name' => $board_name,
            'name' => 'Editability task ' . $id,
            'description' => '',
            'status' => 'pending',
            'archived' => 0,
            'attachment_type' => '',
            'creator_id' => $creator_id,
            'assigned_user_ids' => $assigned,
            'assigned_users' => array(),
            'supervisor_user_ids' => $supervisors,
            'supervisor_users' => array(),
            'inbox_state' => $inbox_state,
            'follow_up_of_task_id' => 0,
            'predecessors' => array(),
            'predecessor_ids' => array(),
            'checklist_json' => '[]',
            'checklist_version' => 1,
        );
    };
    $editability_tasks = array(
        $make_editability_task( 71, 'group_plain', 7, array(), array() ),
        $make_editability_task( 72, 'group_plain', 99, array( '7' ), array() ),
        $make_editability_task( 73, 'group_plain', 99, array(), array( 7 ) ),
        $make_editability_task( 74, 'group_plain', 99, array( 98 ), array( 97 ) ),
        $make_editability_task( 75, 'group_manage', 99, array(), array() ),
        $make_editability_task( 76, 'group_manage', 99, array( 98 ), array() ),
        $make_editability_task( 77, 'user_8', 8, array( 8 ), array(), 'untriaged' ),
    );
    foreach ( $editability_tasks as $editability_task ) {
        $editability_reader->tasks[ $editability_task->id ] = $editability_task;
    }
    $decorate_workspace = new ReflectionMethod( TaskService::class, 'decorateWorkspaceTasksForViewer' );
    $decorate_workspace->setAccessible( true );
    $decorated_editability = $decorate_workspace->invoke( $editability_service, $editability_tasks );
    $manage_calls_after_decoration = $counting_board_policy->manage_calls;
    $assert_same = static function ( $expected, $actual, $message ) use ( &$failures ) {
        if ( $expected !== $actual ) {
            $failures[] = $message . ' Expected ' . var_export( $expected, true ) . ', received ' . var_export( $actual, true ) . '.';
        }
    };
    $assert_same( array( 'group_plain' => 1, 'group_manage' => 1, 'user_8' => 1 ), $manage_calls_after_decoration, 'List decoration must ask canManageBoard once per board, not once per row.' );
    $expected_editability = array(
        71 => array( true, true ),
        72 => array( true, false ),
        73 => array( true, true ),
        74 => array( false, false ),
        75 => array( true, true ),
        76 => array( true, true ),
        77 => array( true, false ),
    );
    foreach ( $decorated_editability as $decorated_row ) {
        $expected_row = $expected_editability[ $decorated_row->id ];
        $assert_same( $expected_row[0], $decorated_row->can_edit ?? null, 'List can_edit for task ' . $decorated_row->id . ' must match the update rule.' );
        $assert_same( $expected_row[1], $decorated_row->can_delete ?? null, 'List can_delete for task ' . $decorated_row->id . ' must match the narrower delete rule.' );
        $assert_same( true === $editability_policy->canUpdateTask( $decorated_row->id, 7 ), $decorated_row->can_edit ?? null, 'List can_edit for task ' . $decorated_row->id . ' must equal canUpdateTask.' );
        $assert_same( true === $editability_policy->canDeleteTask( $decorated_row->id, 7 ), $decorated_row->can_delete ?? null, 'List can_delete for task ' . $decorated_row->id . ' must equal canDeleteTask.' );
    }

    $canonical_task->board_name = 'group_42';
    $moved_task = $task_service->getTask( 7 );
    $assert( 'https://example.test/groups/group-42/tasks?open_task=7' === $moved_task->frontend_url, 'Task links must follow the task\'s current board after a move.' );
    $canonical_task->board_name = 'standard';

    $canonical_project_task = (object) array( 'id' => 7, 'name' => 'Project task', 'status' => 'pending' );
    $canonical_project_task->checklist_json = $canonical_task->checklist_json;
    $canonical_project_task->checklist_version = 3;
    $canonical_project = (object) array(
        'id'         => 12,
        'board_name' => 'standard',
        'name'       => 'Cached project',
        'tasks'      => array( $canonical_project_task ),
    );
    $project_repository = new TaskBoardUrlTestProjectRepository();
    $project_repository->projects = array( $canonical_project );
    $project_repository->project = $canonical_project;
    $project_service = new ProjectService(
        $project_repository,
        new TaskBoardUrlTestBoardService(),
        new TaskBoardUrlTestPolicy(),
        new \stdClass(),
        new TaskBoardUrlTestStatusService()
    );
    $decorated_projects = $project_service->getProjects( 'standard' );
    $assert( 'https://example.test/board/?pandatask_project=12' === $decorated_projects[0]->frontend_url, 'Project list decoration must expose the authoritative project URL.' );
    $assert( 'https://example.test/board/?open_task=7' === $decorated_projects[0]->tasks[0]->frontend_url, 'Embedded project task summaries must expose task URLs.' );
    $assert( ! property_exists( $canonical_project, 'frontend_url' ) && ! property_exists( $canonical_project_task, 'frontend_url' ), 'Project list decoration must not mutate cached project or nested task objects.' );
    $assert( 2 === $decorated_projects[0]->tasks[0]->checklist_total && 1 === $decorated_projects[0]->tasks[0]->checklist_checked, 'Embedded project task rows must include correct checklist counts.' );
    $assert( ! property_exists( $decorated_projects[0]->tasks[0], 'checklist_json' ) && property_exists( $canonical_project_task, 'checklist_json' ), 'Project checklist decoration must remove raw storage only from response clones.' );
    $assert( 'Queued' === $decorated_projects[0]->tasks[0]->status_definition['label'] && '#b7791f' === $decorated_projects[0]->tasks[0]->status_definition['color'], 'Embedded project task summaries must include their board status definition.' );
    $assert( ! property_exists( $canonical_project_task, 'status_definition' ), 'Project status decoration must not mutate cached task summaries.' );

    // Exercise the real repository/service handoff: a service-only stub can hide dropped fields.
    $read_board = 'group_51';
    $GLOBALS['wpdb']->project_rows = array(
        (object) array( 'id' => '13', 'board_name' => $read_board, 'name' => 'Stored project' ),
    );
    $GLOBALS['wpdb']->project_task_rows = array();
    foreach ( array( $canonical_task->checklist_json, null, '[]' ) as $index => $checklist_json ) {
        $GLOBALS['wpdb']->project_task_rows[] = (object) array(
            'id' => (string) ( 30 + $index ), 'project_id' => '13', 'name' => 'Stored task ' . $index,
            'status' => 'pending', 'start_date' => null, 'deadline' => null,
            'priority' => '0', 'parent_task_id' => null,
            'checklist_json' => $checklist_json, 'checklist_version' => '3',
        );
    }
    $real_project_repository = new \Pandatask\Infrastructure\Persistence\ProjectRepository();
    $canonical_rows = $real_project_repository->findForBoard( $read_board );
    $assert( $canonical_task->checklist_json === ( $canonical_rows[0]->tasks[0]->checklist_json ?? null ), 'Repository collection hydration must preserve checklist storage for the service projection.' );
    $GLOBALS['pandatask_url_transients']['pandat69_projects_' . $read_board . '_1'] = array(
        (object) array( 'id' => 13, 'board_name' => $read_board, 'name' => 'Legacy incomplete cache', 'tasks' => array() ),
    );
    $stored_project_service = new ProjectService(
        $real_project_repository, new TaskBoardUrlTestBoardService(), new TaskBoardUrlTestPolicy(),
        new \stdClass(), new TaskBoardUrlTestStatusService()
    );
    $reads_before = $GLOBALS['wpdb']->project_query_count;
    $stored_projects = $stored_project_service->getProjects( $read_board );
    $assert( 'Stored project' === $stored_projects[0]->name && $GLOBALS['wpdb']->project_query_count > $reads_before, 'A legacy project cache must not hide the corrected checklist projection.' );
    $stored_tasks = $stored_projects[0]->tasks;
    $assert( 3 === count( $stored_tasks ) && 2 === ( $stored_tasks[0]->checklist_total ?? null ) && 1 === ( $stored_tasks[0]->checklist_checked ?? null ), 'Real repository/service reads must report saved checklist counts.' );
    foreach ( $stored_tasks as $index => $stored_task ) {
        $assert( ! property_exists( $stored_task, 'checklist_json' ) && ! property_exists( $stored_task, 'checklist' ), 'Embedded task summaries must omit raw JSON and checklist item text.' );
        if ( $index > 0 ) {
            $assert( 0 === $stored_task->checklist_total && 0 === $stored_task->checklist_checked, 'Null and empty saved checklists must have zero counts.' );
        }
    }
    $reads_before = $GLOBALS['wpdb']->project_query_count;
    $cached_projects = $stored_project_service->getProjects( $read_board );
    $assert( $reads_before === $GLOBALS['wpdb']->project_query_count && 2 === ( $cached_projects[0]->tasks[0]->checklist_total ?? null ), 'A second read must reuse raw cached projects without losing checklist counts.' );
    $raw_cached_projects = $GLOBALS['pandatask_url_transients']['pandat69_projects_v3_' . $read_board . '_1'] ?? array();
    $assert( array( 'open' => 3, 'done' => 0, 'total' => 3 ) === $raw_cached_projects[0]->task_counts, 'Cached project rows must carry the I-14 task counts beside the open task summaries.' );
    $assert( array( 'open' => 3, 'done' => 0, 'total' => 3 ) === $cached_projects[0]->task_counts, 'Project list reads must expose open, done and total own-task counts (I-14).' );
    $assert( $canonical_task->checklist_json === ( $raw_cached_projects[0]->tasks[0]->checklist_json ?? null ), 'Response decoration must retain checklist storage in the new canonical cache.' );
    $workspace_rows = $real_project_repository->findForUserWorkspace( 7, array( $read_board ) );
    $assert( $canonical_task->checklist_json === ( $workspace_rows[0]->tasks[0]->checklist_json ?? null ), 'Workspace repository hydration must preserve the same checklist storage.' );
    $workspace_projects = $stored_project_service->getProjects( 'user_7', true );
    $assert( 2 === $workspace_projects[0]->tasks[0]->checklist_total && 1 === $workspace_projects[0]->tasks[0]->checklist_checked && ! property_exists( $workspace_projects[0]->tasks[0], 'checklist_json' ), 'Private workspace service reads must expose counts and redact raw checklist storage.' );

    $GLOBALS['pandatask_url_transients']['pandat69_project_12'] = $canonical_project;
    $decorated_project = $project_service->getProject( 12 );
    $assert( 'https://example.test/board/?pandatask_project=12' === $decorated_project->frontend_url, 'Project detail decoration must expose the authoritative project URL.' );
    $canonical_project->name = 'Renamed project';
    $renamed_project = $project_service->getProject( 12 );
    $assert( $decorated_project->frontend_url === $renamed_project->frontend_url, 'Project links must remain stable across project renames.' );
    $assert( ! property_exists( $canonical_project, 'frontend_url' ), 'Project detail URL decoration must not mutate the cached project object.' );
    $assert( in_array( 'frontend_url', RequestHelper::taskCollectionFields(), true ), 'REST task projections must allow frontend_url.' );

    if ( ! empty( $failures ) ) {
        fwrite( STDERR, implode( "\n", $failures ) . "\n" );
        exit( 1 );
    }

    echo "Task board URL checks passed.\n";
}
