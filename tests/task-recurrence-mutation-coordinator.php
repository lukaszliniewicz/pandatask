<?php
/**
 * Focused checks for recurrence calls selected at the task mutation boundary.
 *
 * Run with: php tests/task-recurrence-mutation-coordinator.php
 */

namespace Pandatask\Application\Task {
    final class TaskRecurrenceService {
        public static $construction_count = 0;
        public static $constructor_args = array();
        public static $run_due_result;

        public function __construct( $repository, $commands, $occurrences, $history, $tasks, $policy, $invariants, $cache, $calculator ) {
            self::$construction_count++;
            self::$constructor_args = func_get_args();
        }

        public function attachTask( $task_id, $actor_id ) {
            unset( $task_id, $actor_id );
            return null;
        }

        public function lockForUpdate( $task_id, $scope, $expected_version, $actor_id ) {
            unset( $task_id, $scope, $expected_version, $actor_id );
            return null;
        }

        public function syncTemplate( $task_id, $series, $actor_id, $schedule_changed = false, $enabled = null ) {
            unset( $task_id, $series, $actor_id, $schedule_changed, $enabled );
        }

        public function advance( $task_id, $actor_id = 0, $force = false, $skip = false, $stop = false ) {
            unset( $task_id, $actor_id, $force, $skip, $stop );
            return null;
        }

        public function runDue() {
            return self::$run_due_result;
        }
    }

    final class RecurrenceMutationCoordinatorSpy {
        public $attach_calls = array();
        public $lock_calls = array();
        public $sync_calls = array();
        public $advance_calls = array();
        public $lock_result;
        public $advance_result;
        public $run_due_result;

        public function attachTask( $task_id, $actor_id ) {
            $this->attach_calls[] = func_get_args();
            return null;
        }

        public function lockForUpdate( $task_id, $scope, $expected_version, $actor_id ) {
            $this->lock_calls[] = func_get_args();
            return $this->lock_result;
        }

        public function syncTemplate( $task_id, $series, $actor_id, $schedule_changed = false, $enabled = null ) {
            $this->sync_calls[] = func_get_args();
        }

        public function advance( $task_id, $actor_id = 0, $force = false, $skip = false, $stop = false ) {
            $this->advance_calls[] = func_get_args();
            return $this->advance_result;
        }

        public function runDue() {
            return $this->run_due_result;
        }
    }
}

namespace {
    if ( ! class_exists( 'WP_Error' ) ) {
        class WP_Error {
            public $code;

            public function __construct( $code ) {
                $this->code = $code;
            }
        }
    }

    if ( ! function_exists( 'is_wp_error' ) ) {
        function is_wp_error( $value ) {
            return $value instanceof WP_Error;
        }
    }

    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskRecurrenceMutationCoordinator.php';

    $failures = array();
    $assert = static function ( $condition, $message ) use ( &$failures ) {
        if ( ! $condition ) {
            $failures[] = $message;
        }
    };

    $calculator = new stdClass();
    $lazy_coordinator = new \Pandatask\Application\Task\TaskRecurrenceMutationCoordinator( null, $calculator );
    $ordinary_task = (object) array( 'recurrence_series_id' => null );

    $lazy_coordinator->attach_created_task( 42, 7, false );
    $assert( null === $lazy_coordinator->lock_for_update( 42, $ordinary_task, 'this', null, 7 ), 'An ordinary task should not request a recurrence lock.' );
    $assert( null === $lazy_coordinator->lock_for_update( 42, false, 'this', null, 7 ), 'A missing task should not request a recurrence lock.' );
    $lazy_coordinator->sync_updated_task( 42, null, 'this', 7, false, array( 'is_recurring' => 0 ) );
    $lazy_coordinator->advance_completed_task( 42, 7, false, (object) array( 'recurrence_series_id' => 77 ) );
    $lazy_coordinator->advance_completed_task( 42, 7, true, $ordinary_task );
    $lazy_coordinator->advance_completed_task( 42, 7, true, false );
    $assert( 0 === \Pandatask\Application\Task\TaskRecurrenceService::$construction_count, 'No-op mutation paths must not construct the recurrence service.' );

    $lazy_coordinator->attach_created_task( 42, 7, true );
    $assert( 1 === \Pandatask\Application\Task\TaskRecurrenceService::$construction_count, 'The first conditional recurrence operation should construct the service once.' );
    $assert(
        array( null, null, null, null, null, null, null, null, $calculator ) === \Pandatask\Application\Task\TaskRecurrenceService::$constructor_args,
        'Lazy service construction should forward the injected calculator in the ninth slot.'
    );
    $lazy_due_result = (object) array( 'scanned' => 1 );
    \Pandatask\Application\Task\TaskRecurrenceService::$run_due_result = $lazy_due_result;
    $assert( $lazy_due_result === $lazy_coordinator->run_due(), 'Due processing should return the lazy service result by identity.' );

    $false_service_coordinator = new \Pandatask\Application\Task\TaskRecurrenceMutationCoordinator( false, $calculator );
    $false_service_coordinator->run_due();
    $assert( 2 === \Pandatask\Application\Task\TaskRecurrenceService::$construction_count, 'A legacy false service argument should resolve the default service, as it did before extraction.' );

    $spy = new \Pandatask\Application\Task\RecurrenceMutationCoordinatorSpy();
    $coordinator = new \Pandatask\Application\Task\TaskRecurrenceMutationCoordinator( $spy, $calculator );
    $coordinator->attach_created_task( '42', '7', 1 );
    $coordinator->attach_created_task( '43', '7', 0 );
    $assert( array( array( '42', '7' ) ) === $spy->attach_calls, 'Only truthy creation recurrence should attach, preserving argument values.' );

    $series = (object) array( 'id' => 77 );
    $recurring_task = (object) array( 'recurrence_series_id' => 77 );
    $spy->lock_result = $series;
    $assert( $series === $coordinator->lock_for_update( '42', $recurring_task, 'future', 3, '7' ), 'A lock result should be returned by identity.' );
    $assert( array( array( '42', 'future', 3, '7' ) ) === $spy->lock_calls, 'A recurring lock should forward its complete context unchanged.' );
    $lock_error = new WP_Error( 'lock_failed' );
    $spy->lock_result = $lock_error;
    $assert( $lock_error === $coordinator->lock_for_update( '42', $recurring_task, 'this', null, '7' ), 'A lock error should be returned by identity.' );
    $assert( null === $coordinator->lock_for_update( '42', $ordinary_task, 'this', null, '7' ), 'A task without a series should return null without asking the service to lock.' );
    $assert( null === $coordinator->lock_for_update( '42', false, 'this', null, '7' ), 'A missing task should return null without asking the service to lock.' );
    $assert( 2 === count( $spy->lock_calls ), 'Ordinary tasks should not be forwarded to the lock service.' );

    $coordinator->sync_updated_task( '42', $series, 'future', '7', true, array( 'is_recurring' => false ) );
    $coordinator->sync_updated_task( '42', $series, 'future', '7', false, array() );
    $coordinator->sync_updated_task( '42', $series, 'this', '7', true, array( 'is_recurring' => true ) );
    $coordinator->sync_updated_task( '42', null, 'this', '7', false, array( 'is_recurring' => 1 ) );
    $coordinator->sync_updated_task( '42', null, 'future', '7', false, array( 'is_recurring' => 0 ) );
    $assert(
        array(
            array( '42', $series, '7', true, false ),
            array( '42', $series, '7', false, null ),
        ) === $spy->sync_calls,
        'Only future scope should sync a locked series, preserving false and null enable values.'
    );
    $assert( array( array( '42', '7' ), array( '42', '7' ) ) === $spy->attach_calls, 'Enabling recurrence on an unlinked task should attach it once.' );

    $coordinator->advance_completed_task( 42, 7, false, $recurring_task );
    $coordinator->advance_completed_task( 42, 7, true, $ordinary_task );
    $coordinator->advance_completed_task( 42, 7, true, $recurring_task );
    $assert( array( array( 42, 7 ) ) === $spy->advance_calls, 'Only completion of a recurring task should request a plain advance.' );

    $deletion_scopes = array(
        array( null, true, false ),
        array( 'single', true, false ),
        array( 'this', true, false ),
        array( 'following', false, true ),
        array( 'all', true, true ),
        array( 'series', true, true ),
        array( 'future', false, true ),
    );
    $spy->advance_result = false;
    foreach ( $deletion_scopes as $deletion ) {
        $scope = $deletion[0];
        $assert( true === $coordinator->delete_occurrence( '42', '7', $scope ), 'A non-error delete result should normalize to true for scope ' . ( null === $scope ? 'null' : $scope ) . '.' );
    }
    $expected_deletions = array();
    foreach ( $deletion_scopes as $deletion ) {
        $expected_deletions[] = array( '42', '7', true, $deletion[1], $deletion[2] );
    }
    $assert( $expected_deletions === array_slice( $spy->advance_calls, 1 ), 'Deletion scopes should map to their exact skip and stop flags.' );
    $delete_error = new WP_Error( 'delete_failed' );
    $spy->advance_result = $delete_error;
    $assert( $delete_error === $coordinator->delete_occurrence( 42, 7, 'single' ), 'A deletion error should be returned by identity.' );

    $spy_due_result = array( 'scanned' => 5, 'advanced' => 2 );
    $spy->run_due_result = $spy_due_result;
    $assert( $spy_due_result === $coordinator->run_due(), 'Due processing should return the injected service result by identity.' );

    if ( ! empty( $failures ) ) {
        fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
        exit( 1 );
    }

    echo "Task recurrence mutation coordinator tests passed.\n";
}
