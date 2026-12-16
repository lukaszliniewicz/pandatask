<?php

/**
 * Provisional dates for tasks waiting on predecessors, plus the
 * dependency auto-start history actor.
 *
 * Run with: php tests/task-provisional-dates.php
 */

namespace Pandatask\Infrastructure\Persistence {
    final class DatabaseContext {
        public static function getDbPrefix() {
            return 'wp_pandat69_';
        }

        public static function acquireDependencyGraphLock() {
            return true;
        }

        public static function releaseDependencyGraphLock() {
            return true;
        }

        public static function beginTransaction() {
            return true;
        }

        public static function commit() {
            return true;
        }

        public static function rollback() {
            return true;
        }
    }
}

namespace Pandatask\Infrastructure\Media {
    final class ProtectedAttachmentService {
        public static function syncTask( $task_id ) {
            unset( $task_id );
            return array( 'created_keys' => array(), 'obsolete_keys' => array() );
        }

        public static function finalizeSync( $sync_result ) {
            unset( $sync_result );
        }

        public static function rollbackSync( $sync_result ) {
            unset( $sync_result );
        }

        public static function prepareTask( $task ) {
            return $task;
        }

        public static function prepareTasks( $tasks ) {
            return $tasks;
        }
    }
}

namespace {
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
        function sanitize_key( $key ) {
            return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $key ) );
        }
    }

    if ( ! function_exists( 'get_current_user_id' ) ) {
        function get_current_user_id() {
            return 7;
        }
    }

    if ( ! function_exists( 'wp_date' ) ) {
        function wp_date( $format ) {
            return gmdate( $format );
        }
    }

    if ( ! function_exists( 'wp_list_pluck' ) ) {
        function wp_list_pluck( $list, $field ) {
            $values = array();

            foreach ( (array) $list as $item ) {
                if ( is_object( $item ) && isset( $item->{$field} ) ) {
                    $values[] = $item->{$field};
                } elseif ( is_array( $item ) && array_key_exists( $field, $item ) ) {
                    $values[] = $item[ $field ];
                }
            }

            return $values;
        }
    }

    if ( ! function_exists( 'do_action' ) ) {
        function do_action( $hook ) {
            unset( $hook );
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

    if ( ! function_exists( 'is_wp_error' ) ) {
        function is_wp_error( $value ) {
            return $value instanceof WP_Error;
        }
    }

    require_once dirname( __DIR__ ) . '/src/Domain/Task/TaskGraph.php';
    require_once dirname( __DIR__ ) . '/src/Domain/Task/TaskChecklist.php';
    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskDescriptionService.php';
    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskAuthorizationReader.php';
    require_once dirname( __DIR__ ) . '/src/Application/Notification/MentionNotificationService.php';
    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskRecurrenceMutationCoordinator.php';
    require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/TaskRepository.php';
    require_once dirname( __DIR__ ) . '/src/Http/Rest/V1/Support/RequestHelper.php';
    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskService.php';
    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskMutationService.php';

    use Pandatask\Application\Task\TaskMutationService;
    use Pandatask\Application\Task\TaskService;
    use Pandatask\Http\Rest\V1\Support\RequestHelper;
    use Pandatask\Infrastructure\Persistence\TaskRepository;

    final class ProvisionalDatesWpdb {
        public $relationship_rows = array();
        public $query_count = 0;

        public function get_results( $sql ) {
            $this->query_count++;
            if ( false !== strpos( (string) $sql, 'r.predecessor_id IN' ) ) {
                return array();
            }
            return $this->relationship_rows;
        }
    }

    $GLOBALS['wpdb'] = new ProvisionalDatesWpdb();

    $failures = array();
    $assert = static function ( $condition, $message ) use ( &$failures ) {
        if ( ! $condition ) {
            $failures[] = $message;
        }
    };

    $make_task = static function ( $overrides = array() ) {
        return (object) array_merge(
            array(
                'id'                         => 101,
                'status'                     => 'pending',
                'archived'                   => 0,
                'start_date'                 => null,
                'deadline'                   => null,
                'deadline_days_after_start'  => null,
            ),
            $overrides
        );
    };

    $predecessor_row = static function ( $task_id, $predecessor_id, $status, $deadline ) {
        return (object) array(
            'task_id'  => $task_id,
            'id'       => $predecessor_id,
            'name'     => 'Earlier task ' . $predecessor_id,
            'status'   => $status,
            'archived' => 0,
            'deadline' => $deadline,
        );
    };

    $repository = new TaskRepository();
    $refresh = static function ( $task, $rows ) use ( $repository ) {
        $GLOBALS['wpdb']->relationship_rows = $rows;
        $queries_before = $GLOBALS['wpdb']->query_count;
        $repository->refreshDependencies( array( $task ) );
        return $GLOBALS['wpdb']->query_count - $queries_before;
    };

    // One open predecessor with a deadline, and a five-day duration.
    $task = $make_task( array( 'deadline_days_after_start' => 5 ) );
    $assert( 2 === $refresh( $task, array( $predecessor_row( 101, 201, 'pending', '2026-12-20' ) ) ), 'Provisional refresh must use one dependency query per direction.' );
    $assert( property_exists( $task, 'provisional_start_date' ) && property_exists( $task, 'provisional_deadline' ), 'Every refreshed task must carry both provisional fields.' );
    $assert( '2026-12-20' === ( $task->provisional_start_date ?? null ), 'Provisional start must be the open predecessor deadline.' );
    $assert( '2026-12-25' === ( $task->provisional_deadline ?? null ), 'Provisional deadline must add the task duration to the provisional start.' );

    // Several predecessors: latest open deadline wins; a completed
    // predecessor with a later deadline and a deadline-less open
    // predecessor contribute nothing.
    $task = $make_task( array( 'deadline_days_after_start' => 2 ) );
    $refresh(
        $task,
        array(
            $predecessor_row( 101, 201, 'pending', '2026-12-20' ),
            $predecessor_row( 101, 202, 'in-progress', '2026-12-28' ),
            $predecessor_row( 101, 203, 'pending', null ),
            $predecessor_row( 101, 204, 'done', '2027-01-10' ),
        )
    );
    $assert( '2026-12-28' === ( $task->provisional_start_date ?? null ), 'Provisional start must be the latest open predecessor deadline.' );
    $assert( '2026-12-30' === ( $task->provisional_deadline ?? null ), 'Provisional deadline must follow the latest open predecessor deadline.' );

    // No predecessors at all.
    $task = $make_task( array( 'deadline_days_after_start' => 5 ) );
    $refresh( $task, array() );
    $assert( property_exists( $task, 'provisional_start_date' ) && null === $task->provisional_start_date, 'A task without predecessors must report a null provisional start.' );
    $assert( property_exists( $task, 'provisional_deadline' ) && null === $task->provisional_deadline, 'A task without predecessors must report a null provisional deadline.' );

    // Only a completed predecessor: not waiting, so no provisional dates.
    $task = $make_task( array( 'deadline_days_after_start' => 5 ) );
    $refresh( $task, array( $predecessor_row( 101, 201, 'done', '2026-12-20' ) ) );
    $assert( null === ( $task->provisional_start_date ?? null ), 'A completed predecessor must not produce a provisional start.' );
    $assert( null === ( $task->provisional_deadline ?? null ), 'A completed predecessor must not produce a provisional deadline.' );

    // Open predecessor without a deadline.
    $task = $make_task( array( 'deadline_days_after_start' => 5 ) );
    $refresh( $task, array( $predecessor_row( 101, 201, 'pending', null ) ) );
    $assert( null === ( $task->provisional_start_date ?? null ), 'A predecessor without a deadline must not produce a provisional start.' );
    $assert( null === ( $task->provisional_deadline ?? null ), 'A predecessor without a deadline must not produce a provisional deadline.' );

    // No duration of its own: provisional start only.
    $task = $make_task();
    $refresh( $task, array( $predecessor_row( 101, 201, 'pending', '2026-12-20' ) ) );
    $assert( '2026-12-20' === ( $task->provisional_start_date ?? null ), 'Provisional start must be reported without a duration.' );
    $assert( null === ( $task->provisional_deadline ?? null ), 'Without a duration the provisional deadline must be null.' );

    // Own dates win: an own start date suppresses the provisional start,
    // an own deadline suppresses only the provisional deadline.
    $task = $make_task( array( 'start_date' => '2026-12-01', 'deadline_days_after_start' => 5 ) );
    $refresh( $task, array( $predecessor_row( 101, 201, 'pending', '2026-12-20' ) ) );
    $assert( null === ( $task->provisional_start_date ?? null ), 'An own start date must suppress the provisional start.' );
    $assert( null === ( $task->provisional_deadline ?? null ), 'Without a provisional start the provisional deadline must be null.' );

    $task = $make_task( array( 'deadline' => '2027-01-05', 'deadline_days_after_start' => 5 ) );
    $refresh( $task, array( $predecessor_row( 101, 201, 'pending', '2026-12-20' ) ) );
    $assert( '2026-12-20' === ( $task->provisional_start_date ?? null ), 'An own deadline must not suppress the provisional start.' );
    $assert( null === ( $task->provisional_deadline ?? null ), 'An own deadline must suppress the provisional deadline.' );

    // A page of 100 waiting tasks makes one dependency lookup.
    $page = array();
    $rows = array();
    for ( $index = 1; $index <= 100; $index++ ) {
        $page[] = $make_task( array( 'id' => $index ) );
        $rows[] = $predecessor_row( $index, 9000 + $index, 'pending', '2026-12-20' );
    }
    $GLOBALS['wpdb']->relationship_rows = $rows;
    $queries_before = $GLOBALS['wpdb']->query_count;
    $repository->refreshDependencies( $page );
    $assert( 2 === $GLOBALS['wpdb']->query_count - $queries_before, 'A page of 100 waiting tasks must make one dependency lookup per direction.' );
    $all_provisional = true;
    foreach ( $page as $page_task ) {
        if ( '2026-12-20' !== ( $page_task->provisional_start_date ?? null ) ) {
            $all_provisional = false;
            break;
        }
    }
    $assert( $all_provisional, 'Every waiting task on the page must receive provisional dates from the shared lookup.' );

    // REST projection: both fields are allowlisted and renderTask
    // guarantees their presence on single-task responses.
    $assert( in_array( 'provisional_start_date', RequestHelper::taskCollectionFields(), true ), 'Task collections must allow provisional_start_date.' );
    $assert( in_array( 'provisional_deadline', RequestHelper::taskCollectionFields(), true ), 'Task collections must allow provisional_deadline.' );

    $bare_task = (object) array( 'id' => 55, 'description' => '' );
    $rendered = RequestHelper::renderTask( $bare_task );
    $assert( property_exists( $rendered, 'provisional_start_date' ) && null === $rendered->provisional_start_date, 'A single task response must carry a null provisional start when none applies.' );
    $assert( property_exists( $rendered, 'provisional_deadline' ) && null === $rendered->provisional_deadline, 'A single task response must carry a null provisional deadline when none applies.' );

    $projected_task = $make_task( array( 'provisional_start_date' => '2026-12-20', 'provisional_deadline' => '2026-12-25' ) );
    $projected = RequestHelper::projectTaskCollection( array( $projected_task ), array( 'id', 'provisional_start_date', 'provisional_deadline' ) );
    $assert( '2026-12-20' === ( $projected[0]->provisional_start_date ?? null ), 'A fields projection must return the requested provisional start.' );
    $assert( '2026-12-25' === ( $projected[0]->provisional_deadline ?? null ), 'A fields projection must return the requested provisional deadline.' );

    // Viewer redaction: a waiting task whose blocking predecessor the
    // viewer cannot read must not leak provisional dates.
    $provisional_policy = new class() {
        public function canReadTask( $task_id, $viewer_id ) {
            unset( $viewer_id );
            return 201 === (int) $task_id
                ? true
                : new WP_Error( 'rest_forbidden', 'forbidden', array( 'status' => 403 ) );
        }
    };
    $provisional_repository = new class() {
        public function findAccessRecordsByIds( $task_ids ) {
            $records = array();
            foreach ( (array) $task_ids as $task_id ) {
                $records[ (int) $task_id ] = (object) array( 'id' => (int) $task_id );
            }
            return $records;
        }
    };
    $board_service = new class() {
        public function getBoardDisplayName( $board_name ) {
            return (string) $board_name;
        }
    };
    $task_service = new TaskService(
        $provisional_repository,
        $board_service,
        new stdClass(),
        new stdClass(),
        new stdClass(),
        $provisional_policy,
        new stdClass()
    );
    $decorate_predecessors = new ReflectionMethod( TaskService::class, 'decoratePredecessorsForViewer' );
    $decorate_predecessors->setAccessible( true );

    $hidden_blocker_task = (object) array(
        'id'                      => 101,
        'board_name'              => 'board-a',
        'status'                  => 'pending',
        'provisional_start_date'  => '2026-12-28',
        'provisional_deadline'    => '2026-12-30',
        'predecessors'            => array(
            (object) array( 'id' => 201, 'name' => 'Readable', 'status' => 'pending', 'archived' => 0, 'is_blocking' => true ),
            (object) array( 'id' => 202, 'name' => 'Hidden', 'status' => 'pending', 'archived' => 0, 'is_blocking' => true ),
        ),
    );
    $decorate_predecessors->invoke( $task_service, array( $hidden_blocker_task ), 7 );
    $assert( null === $hidden_blocker_task->provisional_start_date, 'Unresolved provisional dates must be cleared when a blocking predecessor is hidden from the viewer.' );
    $assert( null === $hidden_blocker_task->provisional_deadline, 'Unresolved provisional deadlines must be cleared when a blocking predecessor is hidden from the viewer.' );

    $visible_blocker_task = (object) array(
        'id'                      => 102,
        'board_name'              => 'board-a',
        'status'                  => 'pending',
        'provisional_start_date'  => '2026-12-20',
        'provisional_deadline'    => '2026-12-25',
        'predecessors'            => array(
            (object) array( 'id' => 201, 'name' => 'Readable', 'status' => 'pending', 'archived' => 0, 'is_blocking' => true ),
        ),
    );
    $decorate_predecessors->invoke( $task_service, array( $visible_blocker_task ), 7 );
    $assert( '2026-12-20' === $visible_blocker_task->provisional_start_date, 'Provisional dates must survive when every blocking predecessor is readable.' );
    $assert( '2026-12-25' === $visible_blocker_task->provisional_deadline, 'Provisional deadlines must survive when every blocking predecessor is readable.' );

    // Dependency auto-start: history is recorded under the member who
    // completed the predecessor, never under user 0.
    $successor = (object) array(
        'id'                         => 43,
        'board_name'                 => 'board-a',
        'name'                       => 'Successor task',
        'description'                => '',
        'status'                     => 'pending',
        'task_type'                  => 'task',
        'priority'                   => 5,
        'completed_at'               => null,
        'creator_id'                 => 9,
        'project_id'                 => null,
        'category_id'                => null,
        'start_date'                 => null,
        'deadline'                   => null,
        'estimated_effort_seconds'   => null,
        'deadline_days_after_start'  => 3,
        'assigned_user_ids'          => array( 9 ),
        'supervisor_user_ids'        => array(),
        'is_recurring'               => 0,
        'recurrence_series_id'       => null,
        'recurrence_frequency'       => null,
        'recurrence_interval'        => null,
        'recurrence_days'            => null,
        'recurrence_ends_on'         => null,
        'recurrence_month_week'      => null,
        'recurrence_anchor_day'      => null,
        'attachment_type'            => '',
        'attachment_url'             => null,
        'attachment_post_id'         => null,
        'attachment_filename'        => null,
        'archived'                   => 0,
        'inbox_state'                => null,
        'follow_up_of_task_id'       => null,
        'notify_deadline'            => 0,
        'notify_days_before'         => null,
        'missed_deadline_notified'   => 0,
        'deadline_reminder_sent_for' => null,
        'updated_at'                 => '2026-01-01 00:00:00',
    );
    $command_repository = new class() {
        public $updated = array();
        public function findSuccessorIds( $completed_task_id ) {
            return 42 === (int) $completed_task_id ? array( 43 ) : array();
        }
        public function updateTask( $task_id, $update_data, $format ) {
            unset( $format );
            $this->updated = array( (int) $task_id, $update_data );
            return 1;
        }
        public function findParticipantUserIdsForTasks( $task_ids ) {
            unset( $task_ids );
            return array();
        }
        public function lockTaskStatusForUpdate( $task_id ) {
            unset( $task_id );
            return 'pending';
        }
    };
    $cascade_task_repository = new class( $successor ) {
        private $successor;
        public function __construct( $successor ) {
            $this->successor = $successor;
        }
        public function findById( $task_id ) {
            return (int) $task_id === (int) $this->successor->id ? $this->successor : null;
        }
        public function isBlocked( $task_id ) {
            unset( $task_id );
            return false;
        }
        public function findDescendantProjectRecords( $task_id, $board_name ) {
            unset( $task_id, $board_name );
            return array();
        }
    };
    $history_service = new class() {
        public $entries = array();
        public function addEntry( $task_id, $actor_id ) {
            $this->entries[] = array( (int) $task_id, (int) $actor_id );
            return true;
        }
    };
    $history_buffer = new class() {
        public $buffered = array();
        public function buffer() {
            $this->buffered[] = func_get_args();
            return true;
        }
        public function schedule() {
        }
    };
    $invariant_service = new class() {
        public function applyAndValidate( $data, $current_task = null ) {
            unset( $current_task );
            return $data;
        }
    };
    $cache_invalidator = new class() {
        public function invalidateTask( $task_id, $board_name, $user_ids ) {
            unset( $task_id, $board_name, $user_ids );
        }
        public function invalidateBoard( $board_name, $scopes, $user_ids ) {
            unset( $board_name, $scopes, $user_ids );
        }
    };
    $occurrence_repository = new class() {
        public function findCurrentForTask( $task_id ) {
            unset( $task_id );
            return null;
        }
    };
    $feature_settings = new class() {
        public function workLogEnabled() {
            return false;
        }
    };
    $mutation_service = new TaskMutationService(
        $command_repository,
        $cascade_task_repository,
        $history_service,
        $invariant_service,
        $history_buffer,
        new stdClass(),
        $cache_invalidator,
        $occurrence_repository,
        new stdClass(),
        $feature_settings,
        new stdClass(),
        null
    );
    $cascade_stats = $mutation_service->processDependencyCascade( 42, 99 );
    $assert( 1 === ( $cascade_stats['started'] ?? 0 ), 'Completing the predecessor must auto-start the waiting successor.' );
    $assert( 'in-progress' === ( $command_repository->updated[1]['status'] ?? null ), 'The auto-start must move the successor to in-progress.' );
    $assert( ! empty( $history_buffer->buffered ), 'The auto-start must buffer its history under the completing member.' );
    $assert( 99 === (int) ( $history_buffer->buffered[0][1] ?? 0 ), 'The auto-start history actor must be the member who completed the predecessor.' );
    $assert( 'Started automatically because a task it was waiting on was completed.' === ( $history_buffer->buffered[0][3] ?? null ), 'The auto-start history label must be plain and name the waiting relationship.' );
    $assert( ! in_array( 0, array_column( $history_service->entries, 1 ), true ), 'The auto-start must not write history under user 0.' );

    // Completion still routes the acting member into the cascade.
    $mutation_source = file_get_contents( dirname( __DIR__ ) . '/src/Application/Task/TaskMutationService.php' );
    $assert( false !== strpos( $mutation_source, 'processDependencyCascade( $task_id, $actor_id )' ), 'Completing a task must pass its actor to the dependency cascade.' );
    $assert( false === strpos( $mutation_source, 'Complete all predecessor tasks before changing this task to that status.' ), 'The waiting-task status error must use waiting-on wording.' );
    $invariant_source = file_get_contents( dirname( __DIR__ ) . '/src/Application/Task/TaskInvariantService.php' );
    $assert( false === strpos( $invariant_source, 'A task with incomplete predecessors must remain pending.' ), 'The invariant waiting-task error must use waiting-on wording.' );

    // MCP catalogue: dependency descriptions and output notes mention
    // the provisional fields, and both list tools can request them.
    $catalog = json_decode( file_get_contents( dirname( __DIR__ ) . '/src/Mcp/catalog.json' ), true );
    $tools_by_name = array_column( is_array( $catalog['tools'] ?? null ) ? $catalog['tools'] : array(), null, 'name' );
    foreach ( array( 'task_list', 'task_list_visible', 'task_get' ) as $tool_name ) {
        $description = (string) ( $tools_by_name[ $tool_name ]['description'] ?? '' );
        $assert( false !== strpos( $description, 'provisional_start_date' ), $tool_name . ' must mention provisional_start_date.' );
        $assert( false !== strpos( $description, 'provisional_deadline' ), $tool_name . ' must mention provisional_deadline.' );
    }
    foreach ( array( 'task_list', 'task_list_visible' ) as $tool_name ) {
        $field_enum = $tools_by_name[ $tool_name ]['inputSchema']['properties']['fields']['items']['enum'] ?? array();
        $assert( in_array( 'provisional_start_date', $field_enum, true ), $tool_name . ' must allow provisional_start_date in fields projection.' );
        $assert( in_array( 'provisional_deadline', $field_enum, true ), $tool_name . ' must allow provisional_deadline in fields projection.' );
        $assert( count( RequestHelper::taskCollectionFields() ) === ( $tools_by_name[ $tool_name ]['inputSchema']['properties']['fields']['maxItems'] ?? null ), $tool_name . ' fields maxItems must match the allowlist count.' );
    }
    $summary_description = (string) ( $tools_by_name['board_get_summary']['description'] ?? '' );
    $assert( false !== strpos( $summary_description, 'waiting on another task' ), 'The board summary description must call waiting tasks waiting on another task.' );

    if ( ! empty( $failures ) ) {
        fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
        exit( 1 );
    }

    echo "Task provisional date tests passed.\n";
}
