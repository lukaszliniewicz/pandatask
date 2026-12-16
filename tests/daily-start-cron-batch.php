<?php
/**
 * Daily start cron: batches of 100 that resume from the last attempted task.
 *
 * Run with: php tests/daily-start-cron-batch.php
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
    }
}

namespace Pandatask\Infrastructure\Notifications {
    final class BuddyPressNotifier {
        public static function add_assignment_notification( $task_id, $user_id, $actor_id, $role ) {
            unset( $task_id, $user_id, $actor_id, $role );
        }
    }
    final class EmailNotifier {
        public static function send_assignment_notification( $task_id, $user_ids, $role ) {
            unset( $task_id, $user_ids, $role );
        }
    }
}

namespace {
    if ( ! function_exists( '__' ) ) {
        function __( $text, $domain = null ) { unset( $domain ); return $text; }
    }
    if ( ! function_exists( 'absint' ) ) {
        function absint( $value ) { return abs( (int) $value ); }
    }
    if ( ! function_exists( 'sanitize_key' ) ) {
        function sanitize_key( $key ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $key ) ); }
    }
    if ( ! function_exists( 'get_current_user_id' ) ) {
        function get_current_user_id() { return 7; }
    }
    if ( ! function_exists( 'wp_date' ) ) {
        function wp_date( $format ) { return gmdate( $format ); }
    }
    if ( ! function_exists( 'wp_list_pluck' ) ) {
        function wp_list_pluck( $list, $field ) {
            return array_map(
                static function ( $item ) use ( $field ) {
                    return is_object( $item ) ? ( $item->{$field} ?? null ) : ( $item[ $field ] ?? null );
                },
                (array) $list
            );
        }
    }
    if ( ! function_exists( 'do_action' ) ) {
        function do_action( $hook ) { unset( $hook ); }
    }
    $GLOBALS['pandatask_cron_events'] = array();
    if ( ! function_exists( 'wp_schedule_single_event' ) ) {
        function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
            $GLOBALS['pandatask_cron_events'][] = array( 'timestamp' => $timestamp, 'hook' => $hook, 'args' => $args );
            return true;
        }
    }
    if ( ! class_exists( 'WP_Error' ) ) {
        class WP_Error {
            private $code;
            private $message;
            private $data;
            public function __construct( $code, $message, $data = null ) {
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

    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskRecurrenceMutationCoordinator.php';
    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskAuthorizationReader.php';
    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskAuthorizationReadService.php';
    require_once dirname( __DIR__ ) . '/src/Application/Security/BoardAccessPolicy.php';
    require_once dirname( __DIR__ ) . '/src/Application/Security/InboxAccessPolicy.php';
    require_once dirname( __DIR__ ) . '/src/Application/Security/TaskAccessPolicy.php';
    require_once dirname( __DIR__ ) . '/src/Application/Notification/MentionNotificationService.php';
    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskMutationService.php';
    require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/TaskCommandRepository.php';
    require_once dirname( __DIR__ ) . '/src/Bootstrap/CronRegistrar.php';

    use Pandatask\Bootstrap\CronRegistrar;
    use Pandatask\Application\Task\TaskMutationService;
    use Pandatask\Infrastructure\Persistence\TaskCommandRepository;

    $failures = array();
    $assert = static function ( $condition, $message ) use ( &$failures ) {
        if ( ! $condition ) {
            $failures[] = $message;
        }
    };

    // Real repository SQL shape, captured by a disposing wpdb double.
    $capturing_wpdb = new class {
        public $prefix = 'wp_';
        public $users = 'wp_users';
        public $queries = array();
        public function prepare( $query, ...$args ) {
            $this->queries[] = array( 'sql' => $query, 'args' => $args );
            return $query;
        }
        public function get_results( $query ) { unset( $query ); return array(); }
    };
    $GLOBALS['wpdb'] = $capturing_wpdb;
    $real_repository = new TaskCommandRepository();
    $real_repository->findPendingTasksToStart( '2026-12-12', 100, 100 );
    $last = end( $capturing_wpdb->queries );
    $assert( false !== strpos( $last['sql'], 'ORDER BY id ASC LIMIT %d' ), 'Daily start query must be ordered with a bounded limit.' );
    $assert( false !== strpos( $last['sql'], 'AND id > %d' ), 'Daily start query must resume after the last attempted id.' );
    $assert( array( '2026-12-12', 100, 100 ) === $last['args'], 'Daily start query must bind today, the resume id, and the batch limit.' );

    $real_repository->findPendingTasksToStart( '2026-12-12', 5000, 0 );
    $last = end( $capturing_wpdb->queries );
    $assert( false === strpos( $last['sql'], 'id > %d' ), 'A fresh daily run must not skip earlier tasks.' );
    $assert( 100 === $last['args'][1], 'The daily start batch must be capped at 100.' );

    // Service and registrar behaviour over 1,000 due tasks.
    $store = new class {
        public $tasks = array();
    };
    for ( $id = 1; $id <= 1000; $id++ ) {
        $store->tasks[ $id ] = (object) array(
            'id' => $id,
            'board_name' => 'alpha',
            'name' => 'Due ' . $id,
            'description' => '',
            'status' => 'pending',
            'task_type' => 'task',
            'priority' => 5,
            'completed_at' => null,
            'creator_id' => 7,
            'project_id' => null,
            'category_id' => null,
            'start_date' => '2026-12-01',
            'deadline' => null,
            'estimated_effort_seconds' => null,
            'deadline_days_after_start' => null,
            'assigned_user_ids' => array(),
            'supervisor_user_ids' => array(),
            'is_recurring' => 0,
            'recurrence_series_id' => null,
            'recurrence_frequency' => null,
            'archived' => 0,
            'updated_at' => '2026-01-01 00:00:00',
        );
    }

    $command_repository = new class( $store ) {
        public $store;
        public $find_calls = array();
        public $update_calls = array();
        public function __construct( $store ) { $this->store = $store; }
        public function findPendingTasksToStart( $today, $limit = 100, $after_id = 0 ) {
            $this->find_calls[] = array( $today, (int) $limit, (int) $after_id );
            $rows = array_values( array_filter( $this->store->tasks, static function ( $task ) use ( $today, $after_id ) {
                return 'pending' === $task->status && ! empty( $task->start_date ) && $task->start_date <= $today && empty( $task->archived ) && (int) $task->id > (int) $after_id;
            } ) );
            usort( $rows, static function ( $a, $b ) { return (int) $a->id <=> (int) $b->id; } );
            return array_slice( $rows, 0, max( 1, min( 100, (int) $limit ) ) );
        }
        public function updateTask( $task_id, $update_data, $format ) {
            unset( $format );
            $this->update_calls[] = (int) $task_id;
            if ( isset( $update_data['status'] ) && isset( $this->store->tasks[ (int) $task_id ] ) ) {
                $this->store->tasks[ (int) $task_id ]->status = (string) $update_data['status'];
            }
            return 1;
        }
        public function findParticipantUserIdsForTasks( $task_ids ) { unset( $task_ids ); return array(); }
        public function findSuccessorIds( $task_id ) { unset( $task_id ); return array(); }
        public function findRoleAssignmentUserIds( $task_id, $role ) { unset( $task_id, $role ); return array(); }
        public function getTaskPredecessorIds( $task_id ) { unset( $task_id ); return array(); }
        public function lockTaskStatusForUpdate( $task_id ) { return $this->store->tasks[ (int) $task_id ]->status ?? null; }
        public function lockTaskUpdatedAtForUpdate( $task_id ) { unset( $task_id ); return '2026-01-01 00:00:00'; }
        public function __call( $name, $arguments ) { unset( $name, $arguments ); return true; }
    };

    $task_repository = new class( $store ) {
        public $store;
        public function __construct( $store ) { $this->store = $store; }
        public function findById( $task_id ) { return $this->store->tasks[ (int) $task_id ] ?? null; }
        public function isBlocked( $task_id ) { return 500 === (int) $task_id; }
        public function findDescendantProjectRecords( $task_id, $board_name ) { unset( $task_id, $board_name ); return array(); }
        public function __call( $name, $arguments ) { unset( $name, $arguments ); return array(); }
    };

    $history_service = new class {
        public function addEntry( ...$arguments ) { unset( $arguments ); return true; }
    };
    $invariant_service = new class {
        public function applyAndValidate( $data, $current_task = null ) { unset( $current_task ); return $data; }
    };
    $buffer_service = new class {
        public function __call( $name, $arguments ) { unset( $name, $arguments ); return true; }
    };
    $cache_invalidator = new class {
        public function invalidateTask( ...$arguments ) { unset( $arguments ); }
        public function __call( $name, $arguments ) { unset( $name, $arguments ); return true; }
    };
    $occurrence_repository = new class {
        public $occurrence;
        public function __construct() {
            $this->occurrence = (object) array( 'id' => 99, 'task_id' => 0, 'state' => 'open', 'completed_at' => null );
        }
        public function createForTask( $task, $sequence_number, $state, $actor_id = 0 ) {
            unset( $sequence_number, $actor_id );
            $this->occurrence->task_id = (int) $task->id;
            $this->occurrence->state = 'completed' === $state ? 'completed' : 'open';
            return 99;
        }
        public function setCurrentOccurrence( $task_id, $occurrence_id ) { unset( $task_id, $occurrence_id ); return true; }
        public function findCurrentForTask( $task_id ) { $this->occurrence->task_id = (int) $task_id; return $this->occurrence; }
        public function refreshOpenSnapshot( $occurrence_id, $task, $actor_id ) { unset( $occurrence_id, $task, $actor_id ); return true; }
        public function setState( $occurrence_id, $state, $actor_id ) { unset( $occurrence_id, $actor_id ); $this->occurrence->state = $state; return true; }
        public function __call( $name, $arguments ) { unset( $name, $arguments ); return true; }
    };
    $time_service = new class {
        public function __call( $name, $arguments ) { unset( $name, $arguments ); return true; }
    };
    $feature_settings = new class {
        public function workLogEnabled() { return true; }
    };
    $recurrence_service = new class {
        public function runDue() { return array( 'scanned' => 0, 'advanced' => 0, 'disabled' => 0, 'failed' => 0 ); }
    };

    $service = new TaskMutationService(
        $command_repository,
        $task_repository,
        $history_service,
        $invariant_service,
        $buffer_service,
        new stdClass(),
        $cache_invalidator,
        $occurrence_repository,
        $time_service,
        $feature_settings,
        null,
        $recurrence_service
    );
    $cron = new CronRegistrar( $service );

    $after_id = 0;
    $runs = 0;
    $continuations = array();
    do {
        $GLOBALS['pandatask_cron_events'] = array();
        $cron->runDailyTaskStartCheck( $after_id );
        $runs++;
        if ( ! empty( $GLOBALS['pandatask_cron_events'] ) ) {
            $event = $GLOBALS['pandatask_cron_events'][0];
            $assert( 'pandat69_daily_task_start_check' === $event['hook'], 'Continuation must reuse the daily start hook.' );
            $after_id = (int) $event['args'][0];
            $continuations[] = $after_id;
        } else {
            $after_id = null;
        }
    } while ( null !== $after_id && $runs < 20 );

    $assert( 11 === $runs, '1000 due tasks must drain over bounded runs, including the empty tail run.' );
    $assert( array( 100, 200, 300, 400, 500, 600, 700, 800, 900, 1000 ) === $continuations, 'Each run must resume where the previous run stopped.' );
    $assert( 11 === count( $command_repository->find_calls ), 'Each run must fetch exactly one batch.' );
    foreach ( $command_repository->find_calls as $index => $call ) {
        $assert( 100 === $call[1], 'Every daily start fetch must request a batch of 100.' );
        $assert( $index * 100 === $call[2], 'Batch resume ids must advance monotonically.' );
    }

    $started_ids = $command_repository->update_calls;
    $assert( 999 === count( $started_ids ), 'Every unblocked due task must start exactly once across runs.' );
    $assert( 999 === count( array_unique( $started_ids ) ), 'No started task must be updated twice.' );
    $assert( ! in_array( 500, $started_ids, true ), 'The blocked task must be attempted without being started.' );
    $assert( 'pending' === $store->tasks[500]->status, 'The blocked task must remain pending without stalling later batches.' );
    $assert( 'in-progress' === $store->tasks[501]->status && 'in-progress' === $store->tasks[1000]->status, 'Tasks after the blocked task must still start.' );

    if ( ! empty( $failures ) ) {
        fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
        exit( 1 );
    }

    echo "Daily start cron batch tests passed.\n";
}
