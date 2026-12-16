<?php

/**
 * Focused checks for time resolution permission (H-09), deadline reminder
 * retries (H-10) and report date validation (H-11).
 *
 * Run with: php tests/work-deadline-report-backend.php
 */

namespace Pandatask\Application\Security {
    final class TaskAccessPolicy {
        public function canReadTask( $task_id, $user_id = null ) {
            unset( $task_id, $user_id );
            return true;
        }
    }
}

namespace Pandatask\Infrastructure\Persistence {
    final class DatabaseContext {
        public static function getDbPrefix() {
            return 'wp_pandat69_';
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

        public static function acquireDependencyGraphLock() {
            return true;
        }

        public static function releaseDependencyGraphLock() {
            return true;
        }

        public static function invalidateTaskCache( $task_id ) {
            unset( $task_id );
        }

        public static function invalidateBoardCache( $board_name, $types = null ) {
            unset( $board_name, $types );
        }
    }

    final class DeadlineNotificationRepository {
        public function findApproaching( $today, $limit = 500 ) {
            unset( $today, $limit );
            $tasks = array();
            foreach ( $GLOBALS['deadline_repo_tasks'] ?? array() as $task ) {
                if ( ( $task->deadline_reminder_sent_for ?? null ) !== $task->deadline ) {
                    $tasks[] = $task;
                }
            }
            return $tasks;
        }

        public function findMissed( $today, $limit = 500 ) {
            unset( $today, $limit );
            $tasks = array();
            foreach ( $GLOBALS['deadline_repo_tasks'] ?? array() as $task ) {
                if ( empty( $task->missed_deadline_notified ) ) {
                    $tasks[] = $task;
                }
            }
            return $tasks;
        }

        public function findRecipientMap( array $task_ids, array $roles ) {
            unset( $roles );
            $map = array();
            foreach ( $task_ids as $task_id ) {
                $map[ (int) $task_id ] = $GLOBALS['deadline_repo_recipients'][ (int) $task_id ] ?? array();
            }
            return $map;
        }

        public function markApproachingSent( $task_id, $deadline ) {
            $GLOBALS['deadline_marked_approaching'][] = array( (int) $task_id, (string) $deadline );
            if ( ! empty( $GLOBALS['deadline_mark_approaching_fails'] ) ) {
                return false;
            }
            foreach ( $GLOBALS['deadline_repo_tasks'] ?? array() as $task ) {
                if ( (int) $task->id === (int) $task_id ) {
                    $task->deadline_reminder_sent_for = $task->deadline;
                }
            }
            return true;
        }

        public function markMissedSent( $task_id, $deadline ) {
            $GLOBALS['deadline_marked_missed'][] = array( (int) $task_id, (string) $deadline );
            if ( ! empty( $GLOBALS['deadline_mark_missed_fails'] ) ) {
                return false;
            }
            foreach ( $GLOBALS['deadline_repo_tasks'] ?? array() as $task ) {
                if ( (int) $task->id === (int) $task_id ) {
                    $task->missed_deadline_notified = 1;
                }
            }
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
    final class EmailNotifier {
        public static function send_deadline_notification( $task_id, $user_id, $task = null ) {
            unset( $task );
            $GLOBALS['fake_email_calls'][] = array( 'approaching', (int) $task_id, (int) $user_id );
            return $GLOBALS['fake_email_results'][ (int) $user_id ] ?? true;
        }

        public static function send_missed_deadline_notification( $task_id, $user_id, $task = null ) {
            unset( $task );
            $GLOBALS['fake_email_calls'][] = array( 'missed', (int) $task_id, (int) $user_id );
            return $GLOBALS['fake_email_results'][ (int) $user_id ] ?? true;
        }

        public static function send_assignment_notification( $task_id, $user_ids, $role ) {
            unset( $task_id, $user_ids, $role );
            return true;
        }
    }

    final class BuddyPressNotifier {
        public static function add_deadline_notification( $task_id, $user_id ) {
            $GLOBALS['fake_bp_attempts'][] = array( (int) $task_id, (int) $user_id );
            if ( isset( $GLOBALS['fake_bp_results'][ (int) $user_id ] ) && ! $GLOBALS['fake_bp_results'][ (int) $user_id ] ) {
                return false;
            }
            $GLOBALS['fake_bp_successes'][] = array( (int) $task_id, (int) $user_id );
            return 1000 + (int) $user_id;
        }

        public static function add_assignment_notification( $task_id, $user_id, $actor_id, $role ) {
            unset( $task_id, $user_id, $actor_id, $role );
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
    if ( ! function_exists( 'sanitize_text_field' ) ) {
        function sanitize_text_field( $value ) {
            return trim( preg_replace( '/\s+/', ' ', strip_tags( (string) $value ) ) );
        }
    }
    if ( ! function_exists( 'sanitize_textarea_field' ) ) {
        function sanitize_textarea_field( $value ) {
            return trim( (string) $value );
        }
    }
    if ( ! function_exists( 'esc_url_raw' ) ) {
        function esc_url_raw( $value ) {
            return (string) $value;
        }
    }
    if ( ! function_exists( 'get_current_user_id' ) ) {
        function get_current_user_id() {
            return (int) ( $GLOBALS['current_user_id'] ?? 0 );
        }
    }
    if ( ! function_exists( 'get_userdata' ) ) {
        function get_userdata( $user_id ) {
            if ( in_array( (int) $user_id, $GLOBALS['missing_user_ids'] ?? array(), true ) ) {
                return false;
            }
            return (object) array( 'ID' => (int) $user_id, 'display_name' => 'User ' . (int) $user_id );
        }
    }
    if ( ! function_exists( 'get_option' ) ) {
        function get_option( $key, $default = false ) {
            return $GLOBALS['pandatask_test_options'][ $key ] ?? $default;
        }
    }
    if ( ! function_exists( 'update_option' ) ) {
        function update_option( $key, $value, $autoload = null ) {
            unset( $autoload );
            $GLOBALS['pandatask_test_options'][ $key ] = $value;
            return true;
        }
    }
    if ( ! function_exists( 'delete_option' ) ) {
        function delete_option( $key ) {
            unset( $GLOBALS['pandatask_test_options'][ $key ] );
            return true;
        }
    }
    if ( ! function_exists( 'add_option' ) ) {
        function add_option( $key, $value, $deprecated = '', $autoload = null ) {
            unset( $deprecated, $autoload );
            if ( array_key_exists( $key, $GLOBALS['pandatask_test_options'] ?? array() ) ) {
                return false;
            }
            $GLOBALS['pandatask_test_options'][ $key ] = $value;
            return true;
        }
    }
    if ( ! function_exists( 'wp_date' ) ) {
        function wp_date( $format, $timestamp = null ) {
            $date = new DateTimeImmutable( '2026-12-12 12:00:00', new DateTimeZone( 'UTC' ) );
            return $date->format( $format );
        }
    }
    if ( ! function_exists( 'wp_timezone' ) ) {
        function wp_timezone() {
            return new DateTimeZone( 'UTC' );
        }
    }
    if ( ! function_exists( 'wp_timezone_string' ) ) {
        function wp_timezone_string() {
            return 'UTC';
        }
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
        function do_action( $hook, ...$args ) {
            unset( $hook, $args );
        }
    }
    if ( ! class_exists( 'WP_Error' ) ) {
        class WP_Error {
            private $code;
            private $message;
            private $data;

            public function __construct( $code, $message = '', $data = null ) {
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
    if ( ! class_exists( 'WP_REST_Response' ) ) {
        class WP_REST_Response {
            public $data;
            public $status;

            public function __construct( $data, $status = 200 ) {
                $this->data = $data;
                $this->status = $status;
            }
        }
    }
    if ( ! function_exists( 'is_wp_error' ) ) {
        function is_wp_error( $value ) {
            return $value instanceof WP_Error;
        }
    }

    require_once dirname( __DIR__ ) . '/src/Application/Work/WorkLogFilters.php';
    require_once dirname( __DIR__ ) . '/src/Http/Rest/V1/WorkRouteHandler.php';
    require_once dirname( __DIR__ ) . '/src/Http/Rest/V1/ReportRouteHandler.php';
    require_once dirname( __DIR__ ) . '/src/Infrastructure/Scheduler/DeadlineNotificationHandler.php';
    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskRecurrenceMutationCoordinator.php';
    require_once dirname( __DIR__ ) . '/src/Application/Notification/MentionNotificationService.php';
    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskMutationService.php';

    use Pandatask\Http\Rest\V1\ReportRouteHandler;
    use Pandatask\Http\Rest\V1\WorkRouteHandler;
    use Pandatask\Infrastructure\Scheduler\DeadlineNotificationHandler;
    use Pandatask\Application\Task\TaskMutationService;

    final class WorkDeadlineReportTestRequest implements ArrayAccess {
        private $params;
        private $json;

        public function __construct( array $params, array $json = array() ) {
            $this->params = $params;
            $this->json = $json;
        }

        public function get_json_params() {
            return $this->json;
        }

        public function has_param( $key ) {
            return array_key_exists( $key, $this->params );
        }

        public function get_param( $key ) {
            return $this->params[ $key ] ?? null;
        }

        public function offsetExists( $offset ) {
            return isset( $this->params[ $offset ] );
        }

        public function offsetGet( $offset ) {
            return $this->params[ $offset ] ?? null;
        }

        public function offsetSet( $offset, $value ) {
            $this->params[ $offset ] = $value;
        }

        public function offsetUnset( $offset ) {
            unset( $this->params[ $offset ] );
        }
    }

    final class WorkDeadlineReportFakeTaskTimeService {
        public $occurrence_by_task = array();
        public $allowed_occurrence_users = array();
        public $resolve_calls = array();

        public function getTaskSummary( $task_id, $user_id ) {
            unset( $user_id );
            return array(
                'occurrence' => $this->occurrence_by_task[ (int) $task_id ] ?? null,
                'specific_seconds' => 0,
                'resolution' => null,
            );
        }

        public function canUserResolveOccurrence( $occurrence_id, $user_id ) {
            return in_array( (int) $user_id, $this->allowed_occurrence_users[ (int) $occurrence_id ] ?? array(), true );
        }

        public function resolveCurrentOccurrenceStandalone( $task_id, $user_id, $actual_seconds, $not_tracked, $resolved_by, array $options = array() ) {
            $this->resolve_calls[] = array( (int) $task_id, (int) $user_id, $actual_seconds, $not_tracked, (int) $resolved_by, $options );
            if ( empty( $this->occurrence_by_task[ (int) $task_id ] ) ) {
                return new WP_Error( 'pandatask_occurrence_missing', 'The task has no active work occurrence.', array( 'status' => 409 ) );
            }
            return array( 'state' => 'resolved' );
        }
    }

    final class WorkDeadlineReportFakeSuggestionService {
        public $calls = array();

        public function listForUser( $user_id, $range ) {
            $this->calls[] = array( (int) $user_id, $range );
            return array();
        }
    }

    final class WorkDeadlineReportFakeBoardReportService {
        public $calls = array();

        public function getReportData( $board_name, $start_date, $end_date ) {
            $this->calls[] = array( $board_name, $start_date, $end_date );
            return array( 'board_name' => $board_name, 'start_date' => $start_date, 'end_date' => $end_date );
        }
    }

    final class WorkDeadlineReportFakeFeatureSettings {
        private $enabled;

        public function __construct( $enabled = true ) {
            $this->enabled = $enabled;
        }

        public function workLogEnabled() {
            return $this->enabled;
        }
    }

    $failures = array();
    $assert = static function ( $condition, $message ) use ( &$failures ) {
        if ( ! $condition ) {
            $failures[] = $message;
        }
    };

    $make_work_handler = static function ( $task_time_service, $suggestion_service = null ) {
        return new WorkRouteHandler(
            new stdClass(),
            new stdClass(),
            $task_time_service,
            new stdClass(),
            $suggestion_service ?: new WorkDeadlineReportFakeSuggestionService(),
            new stdClass(),
            new WorkDeadlineReportFakeFeatureSettings( true ),
            null,
            new stdClass()
        );
    };

    // H-09: only people who may resolve the occurrence may resolve task time.
    try {
        $task_time_service = new WorkDeadlineReportFakeTaskTimeService();
        $task_time_service->occurrence_by_task[42] = (object) array( 'id' => 77, 'task_id' => 42 );
        $task_time_service->allowed_occurrence_users[77] = array( 8 );
        $handler = $make_work_handler( $task_time_service );

        $GLOBALS['current_user_id'] = 8;
        $response = $handler->resolve_task_time( new WorkDeadlineReportTestRequest( array( 'id' => 42 ), array( 'actual_seconds' => 3600 ) ) );
        $assert( $response instanceof WP_REST_Response && 200 === $response->status, 'H-09: an allowed assignee should resolve task time.' );
        $assert( 1 === count( $task_time_service->resolve_calls ), 'H-09: an allowed assignee should reach the resolver once.' );

        $GLOBALS['current_user_id'] = 9;
        $response = $handler->resolve_task_time( new WorkDeadlineReportTestRequest( array( 'id' => 42 ), array( 'actual_seconds' => 3600 ) ) );
        $assert( is_wp_error( $response ) && 'rest_forbidden' === $response->get_error_code(), 'H-09: an outsider reader should get 403.' );
        $assert( is_wp_error( $response ) && 403 === ( $response->get_error_data()['status'] ?? null ), 'H-09: outsider status should be 403.' );
        $assert( is_wp_error( $response ) && 'You cannot resolve time for this work occurrence.' === $response->get_error_message(), 'H-09: outsider message should match the occurrence route.' );
        $assert( 1 === count( $task_time_service->resolve_calls ), 'H-09: an outsider must not write a resolution.' );

        $GLOBALS['current_user_id'] = 9;
        $response = $handler->resolve_task_time( new WorkDeadlineReportTestRequest( array( 'id' => 43 ), array( 'actual_seconds' => 3600 ) ) );
        $assert( is_wp_error( $response ) && 'pandatask_occurrence_missing' === $response->get_error_code(), 'H-09: a task with no occurrence should keep the 409, not 403.' );
        $assert( is_wp_error( $response ) && 409 === ( $response->get_error_data()['status'] ?? null ), 'H-09: missing occurrence status should stay 409.' );
    } catch ( Throwable $exception ) {
        $assert( false, 'H-09 threw: ' . $exception->getMessage() );
    }

    // H-11 (work report dates).
    try {
        $handler = $make_work_handler( new WorkDeadlineReportFakeTaskTimeService() );
        $date_range = new ReflectionMethod( $handler, 'dateRange' );
        $date_range->setAccessible( true );

        $result = $date_range->invoke( $handler, new WorkDeadlineReportTestRequest( array( 'start_date' => '', 'end_date' => 'garbage' ) ) );
        $assert( is_wp_error( $result[0] ) && 'rest_invalid_date' === $result[0]->get_error_code() && 422 === ( $result[0]->get_error_data()['status'] ?? null ), 'H-11: garbage end only should return 422.' );

        $result = $date_range->invoke( $handler, new WorkDeadlineReportTestRequest( array( 'start_date' => 'garbage', 'end_date' => '2026-01-31' ) ) );
        $assert( is_wp_error( $result[0] ) && 'rest_invalid_date' === $result[0]->get_error_code() && 422 === ( $result[0]->get_error_data()['status'] ?? null ), 'H-11: garbage custom start should return 422.' );

        $result = $date_range->invoke( $handler, new WorkDeadlineReportTestRequest( array( 'start_date' => '2026-01-01', 'end_date' => '2026-01-31' ) ) );
        $assert( array( '2026-01-01', '2026-01-31' ) === $result, 'H-11: a valid range should be unchanged.' );

        $result = $date_range->invoke( $handler, new WorkDeadlineReportTestRequest( array( 'start_date' => '', 'end_date' => '2026-01-31' ) ) );
        $assert( array( '2026-01-02', '2026-01-31' ) === $result, 'H-11: end only should default the start 29 days earlier.' );

        $response = $handler->personal_report( new WorkDeadlineReportTestRequest( array( 'period' => '', 'start_date' => '', 'end_date' => 'garbage' ) ) );
        $assert( is_wp_error( $response ) && 422 === ( $response->get_error_data()['status'] ?? null ), 'H-11: personal report with garbage end should return 422, not throw.' );
    } catch ( Throwable $exception ) {
        $assert( false, 'H-11 work dates threw: ' . $exception->getMessage() );
    }

    // H-11 (board report dates).
    try {
        $board_report_service = new WorkDeadlineReportFakeBoardReportService();
        $report_handler = new ReportRouteHandler( $board_report_service );
        $make_report_request = static function ( $start, $end ) {
            return new WorkDeadlineReportTestRequest(
                array(
                    'board_name' => 'group_1',
                    'period' => 'custom',
                    'start_date' => $start,
                    'end_date' => $end,
                )
            );
        };

        $response = $report_handler->get_report( $make_report_request( 'garbage', '2026-01-31' ) );
        $assert( is_wp_error( $response ) && 'rest_invalid_date' === $response->get_error_code() && 422 === ( $response->get_error_data()['status'] ?? null ), 'H-11: board report garbage custom start should return 422.' );
        $assert( is_wp_error( $response ) && 'Dates must use YYYY-MM-DD.' === $response->get_error_message(), 'H-11: board report message should match the shared date error.' );

        $response = $report_handler->get_report( $make_report_request( '2026-01-01', 'garbage' ) );
        $assert( is_wp_error( $response ) && 'rest_invalid_date' === $response->get_error_code() && 422 === ( $response->get_error_data()['status'] ?? null ), 'H-11: board report garbage end should return 422.' );
        $assert( 0 === count( $board_report_service->calls ), 'H-11: board report must not query with garbage dates.' );

        $response = $report_handler->get_report( $make_report_request( '2026-01-01', '2026-01-31' ) );
        $assert( $response instanceof WP_REST_Response && 200 === $response->status && '2026-01-01' === $response->data['start_date'] && '2026-01-31' === $response->data['end_date'], 'H-11: board report valid range should be unchanged.' );
        $assert( 1 === count( $board_report_service->calls ), 'H-11: board report valid range should reach the service once.' );
    } catch ( Throwable $exception ) {
        $assert( false, 'H-11 board report threw: ' . $exception->getMessage() );
    }

    // H-10 helpers.
    $deadline_log_file = tempnam( sys_get_temp_dir(), 'pandatask_deadline_log_' );
    ini_set( 'error_log', $deadline_log_file );
    $reset_deadline_state = static function () use ( $deadline_log_file ) {
        $GLOBALS['pandatask_test_options'] = array();
        $GLOBALS['fake_email_calls'] = array();
        $GLOBALS['fake_email_results'] = array();
        $GLOBALS['fake_bp_attempts'] = array();
        $GLOBALS['fake_bp_successes'] = array();
        $GLOBALS['fake_bp_results'] = array();
        $GLOBALS['deadline_repo_tasks'] = array();
        $GLOBALS['deadline_repo_recipients'] = array();
        $GLOBALS['deadline_marked_approaching'] = array();
        $GLOBALS['deadline_marked_missed'] = array();
        $GLOBALS['deadline_mark_approaching_fails'] = false;
        $GLOBALS['deadline_mark_missed_fails'] = false;
        $GLOBALS['missing_user_ids'] = array();
        file_put_contents( $deadline_log_file, '' );
    };
    $seed_deadline_task = static function ( $id, $deadline ) {
        $task = (object) array(
            'id' => (int) $id,
            'board_name' => 'group_1',
            'name' => 'Deadline task',
            'status' => 'pending',
            'deadline' => $deadline,
            'deadline_reminder_sent_for' => null,
            'missed_deadline_notified' => 0,
        );
        $GLOBALS['deadline_repo_tasks'][ (int) $id ] = $task;
        return $task;
    };
    $deadline_log = static function () use ( $deadline_log_file ) {
        $contents = file_get_contents( $deadline_log_file );
        return false === $contents ? '' : $contents;
    };
    $deadline_option = static function ( $kind, $task_id ) {
        return $GLOBALS['pandatask_test_options'][ 'pandat69_deadline_' . $kind . '_' . (int) $task_id ] ?? null;
    };
    $email_call_count = static function ( $kind, $user_id ) {
        $count = 0;
        foreach ( $GLOBALS['fake_email_calls'] ?? array() as $call ) {
            if ( $kind === $call[0] && (int) $user_id === (int) $call[2] ) {
                $count++;
            }
        }
        return $count;
    };

    // H-10 approaching: partial failure retries, succeeds third time never happens here.
    try {
        $reset_deadline_state();
        $seed_deadline_task( 101, '2026-12-20' );
        $GLOBALS['deadline_repo_recipients'][101] = array( 11, 12 );
        $GLOBALS['fake_email_results'] = array( 11 => true, 12 => false );

        $stats = DeadlineNotificationHandler::checkApproachingDeadlines();
        $assert( 1 === ( $stats['email_failures'] ?? null ), 'H-10: approaching failure should be counted.' );
        $assert( 0 === count( $GLOBALS['deadline_marked_approaching'] ), 'H-10: approaching task must not be marked when an email fails.' );
        $assert( 2 === count( $GLOBALS['fake_bp_successes'] ), 'H-10: BuddyPress should be added once per recipient on the first pass.' );
        $state = $deadline_option( 'approaching', 101 );
        $assert( is_array( $state ) && '2026-12-20' === ( $state['deadline'] ?? null ) && 1 === ( $state['attempts'] ?? null ), 'H-10: approaching first failure should store one attempt with its deadline.' );
        $assert( is_array( $state ) && array( 11 ) === ( $state['emailed_user_ids'] ?? null ), 'H-10: approaching state should remember who was already emailed.' );

        $stats = DeadlineNotificationHandler::checkApproachingDeadlines();
        $assert( 0 === count( $GLOBALS['deadline_marked_approaching'] ), 'H-10: approaching task must not be marked on the second failure.' );
        $assert( 2 === count( $GLOBALS['fake_bp_successes'] ), 'H-10: BuddyPress must not be added again on a retry.' );
        $assert( 1 === $email_call_count( 'approaching', 11 ), 'H-10: a recipient already emailed should not be emailed again on a retry.' );
        $assert( 2 === $email_call_count( 'approaching', 12 ), 'H-10: only the failed recipient should be emailed again on a retry.' );

        $stats = DeadlineNotificationHandler::checkApproachingDeadlines();
        $assert( array( array( 101, '2026-12-20' ) ) === $GLOBALS['deadline_marked_approaching'], 'H-10: approaching task should be marked after the third failed attempt.' );
        $assert( 2 === count( $GLOBALS['fake_bp_successes'] ), 'H-10: BuddyPress should stay at one success per recipient after three attempts.' );
        $assert( 1 === substr_count( $deadline_log(), 'task 101 failed' ), 'H-10: approaching exhaustion should log once with the task id.' );
        $assert( false === strpos( $deadline_log(), 'User 12' ), 'H-10: log line must not contain member data.' );
        $assert( 1 === $email_call_count( 'approaching', 11 ), 'H-10: the successful recipient should be emailed once across all attempts.' );
        $assert( 3 === $email_call_count( 'approaching', 12 ), 'H-10: the failed recipient should be emailed on each of the three attempts.' );
        $assert( null === $deadline_option( 'approaching', 101 ), 'H-10: reminder state should be deleted when the task is finally marked.' );

        $stats = DeadlineNotificationHandler::checkApproachingDeadlines();
        $assert( 0 === ( $stats['tasks'] ?? null ), 'H-10: a marked approaching task should not be found again.' );
        $assert( 1 === substr_count( $deadline_log(), 'task 101 failed' ), 'H-10: exhaustion should log only once.' );
    } catch ( Throwable $exception ) {
        $assert( false, 'H-10 approaching threw: ' . $exception->getMessage() );
    }

    // H-10 approaching: all succeed marks at once.
    try {
        $reset_deadline_state();
        $seed_deadline_task( 102, '2026-12-20' );
        $GLOBALS['deadline_repo_recipients'][102] = array( 13 );

        $stats = DeadlineNotificationHandler::checkApproachingDeadlines();
        $assert( array( array( 102, '2026-12-20' ) ) === $GLOBALS['deadline_marked_approaching'], 'H-10: approaching task should be marked when every email succeeds.' );
        $assert( null === $deadline_option( 'approaching', 102 ), 'H-10: approaching state should be deleted when every email succeeds.' );
        $assert( 1 === count( $GLOBALS['fake_bp_successes'] ), 'H-10: approaching success should add one BuddyPress notification.' );
        $assert( '' === $deadline_log(), 'H-10: approaching success should not log.' );
    } catch ( Throwable $exception ) {
        $assert( false, 'H-10 approaching success threw: ' . $exception->getMessage() );
    }

    // H-10 missed: retry then succeed.
    try {
        $reset_deadline_state();
        $seed_deadline_task( 201, '2026-12-01' );
        $GLOBALS['deadline_repo_recipients'][201] = array( 21, 22 );
        $GLOBALS['fake_email_results'] = array( 21 => true, 22 => false );

        DeadlineNotificationHandler::checkMissedDeadlines();
        $assert( 0 === count( $GLOBALS['deadline_marked_missed'] ), 'H-10: missed task must not be marked when an email fails.' );

        $GLOBALS['fake_email_results'][22] = true;
        DeadlineNotificationHandler::checkMissedDeadlines();
        $assert( array( array( 201, '2026-12-01' ) ) === $GLOBALS['deadline_marked_missed'], 'H-10: missed task should be marked once every email succeeds on retry.' );
        $assert( 1 === $email_call_count( 'missed', 21 ), 'H-10: missed retry should not email a recipient who already received the reminder.' );
        $assert( 2 === $email_call_count( 'missed', 22 ), 'H-10: missed retry should email only the recipient who failed before.' );
        $assert( null === $deadline_option( 'missed', 201 ), 'H-10: missed reminder state should be deleted when marked.' );
        $assert( '' === $deadline_log(), 'H-10: missed success on retry should not log.' );
    } catch ( Throwable $exception ) {
        $assert( false, 'H-10 missed threw: ' . $exception->getMessage() );
    }

    // H-10 missed: exhausts three attempts.
    try {
        $reset_deadline_state();
        $seed_deadline_task( 202, '2026-12-01' );
        $GLOBALS['deadline_repo_recipients'][202] = array( 23 );
        $GLOBALS['fake_email_results'] = array( 23 => false );

        DeadlineNotificationHandler::checkMissedDeadlines();
        DeadlineNotificationHandler::checkMissedDeadlines();
        $assert( 0 === count( $GLOBALS['deadline_marked_missed'] ), 'H-10: missed task should not be marked before the third attempt.' );
        DeadlineNotificationHandler::checkMissedDeadlines();
        $assert( array( array( 202, '2026-12-01' ) ) === $GLOBALS['deadline_marked_missed'], 'H-10: missed task should be marked after the third failed attempt.' );
        $assert( 1 === substr_count( $deadline_log(), 'task 202 failed' ), 'H-10: missed exhaustion should log once with the task id.' );
        $stats = DeadlineNotificationHandler::checkMissedDeadlines();
        $assert( 0 === ( $stats['tasks'] ?? null ), 'H-10: a marked missed task should not be found again.' );
    } catch ( Throwable $exception ) {
        $assert( false, 'H-10 missed exhaustion threw: ' . $exception->getMessage() );
    }

    // H-10: a deadline change starts the reminder state fresh under the same per-kind key.
    try {
        $reset_deadline_state();
        $task_301 = $seed_deadline_task( 301, '2026-12-20' );
        $GLOBALS['deadline_repo_recipients'][301] = array( 31, 32 );
        $GLOBALS['fake_email_results'] = array( 31 => true, 32 => false );

        DeadlineNotificationHandler::checkApproachingDeadlines();
        DeadlineNotificationHandler::checkApproachingDeadlines();
        $state = $deadline_option( 'approaching', 301 );
        $assert( is_array( $state ) && 2 === ( $state['attempts'] ?? null ) && array( 31 ) === ( $state['emailed_user_ids'] ?? null ), 'H-10: two approaching failures should be stored before the deadline changes.' );
        $assert( 1 === $email_call_count( 'approaching', 31 ), 'H-10: the successful recipient should be emailed once before the deadline changes.' );

        $task_301->deadline = '2026-12-21';
        DeadlineNotificationHandler::checkApproachingDeadlines();
        $assert( 0 === count( $GLOBALS['deadline_marked_approaching'] ), 'H-10: a deadline change should reset the attempt count instead of exhausting it.' );
        $state = $deadline_option( 'approaching', 301 );
        $assert( is_array( $state ) && '2026-12-21' === ( $state['deadline'] ?? null ) && 1 === ( $state['attempts'] ?? null ), 'H-10: the first failure after a deadline change should store one attempt for the new deadline.' );
        $assert( 2 === $email_call_count( 'approaching', 31 ), 'H-10: a deadline change should email previous recipients again for the new deadline.' );
        $task_option_keys = array_filter( array_keys( $GLOBALS['pandatask_test_options'] ?? array() ), static function ( $key ) {
            return false !== strpos( (string) $key, '_301' );
        } );
        $assert( array( 'pandat69_deadline_approaching_301' ) === array_values( $task_option_keys ), 'H-10: a deadline change should leave one option per task and kind, with no deadline in the key.' );
        $assert( 4 === count( $GLOBALS['fake_bp_successes'] ), 'H-10: BuddyPress should be added again per recipient after a deadline change.' );

        DeadlineNotificationHandler::checkApproachingDeadlines();
        $assert( 0 === count( $GLOBALS['deadline_marked_approaching'] ), 'H-10: the second failure for the new deadline should not mark the task.' );
        $assert( 2 === $email_call_count( 'approaching', 31 ), 'H-10: the successful recipient should not be emailed again for the same new deadline.' );

        DeadlineNotificationHandler::checkApproachingDeadlines();
        $assert( array( array( 301, '2026-12-21' ) ) === $GLOBALS['deadline_marked_approaching'], 'H-10: the third failure for the new deadline should mark the task.' );
        $assert( null === $deadline_option( 'approaching', 301 ), 'H-10: reminder state should be deleted after the new deadline is exhausted.' );
        $assert( 1 === substr_count( $deadline_log(), 'task 301 failed' ), 'H-10: a deadline change should log once when the new deadline is exhausted.' );
        $assert( 4 === count( $GLOBALS['fake_bp_successes'] ), 'H-10: BuddyPress should stay at one success per recipient per deadline.' );
    } catch ( Throwable $exception ) {
        $assert( false, 'H-10 deadline change threw: ' . $exception->getMessage() );
    }

    // H-10: approaching and missed attempt counts are separate.
    try {
        $reset_deadline_state();
        $seed_deadline_task( 401, '2026-12-20' );
        $GLOBALS['deadline_repo_recipients'][401] = array( 41 );
        $GLOBALS['fake_email_results'] = array( 41 => false );

        DeadlineNotificationHandler::checkApproachingDeadlines();
        DeadlineNotificationHandler::checkApproachingDeadlines();
        $state = $deadline_option( 'approaching', 401 );
        $assert( is_array( $state ) && 2 === ( $state['attempts'] ?? null ), 'H-10: two approaching failures should be stored separately.' );

        DeadlineNotificationHandler::checkMissedDeadlines();
        $assert( 0 === count( $GLOBALS['deadline_marked_missed'] ), 'H-10: approaching failures must not count towards the missed cap.' );
        $state = $deadline_option( 'missed', 401 );
        $assert( is_array( $state ) && 1 === ( $state['attempts'] ?? null ), 'H-10: the first missed failure should store one missed attempt.' );
        $state = $deadline_option( 'approaching', 401 );
        $assert( is_array( $state ) && 2 === ( $state['attempts'] ?? null ), 'H-10: a missed failure should not change the approaching attempt count.' );
        $assert( '' === $deadline_log(), 'H-10: separate kind counts should not log before either reaches three attempts.' );

        $GLOBALS['fake_email_results'][41] = true;
        DeadlineNotificationHandler::checkMissedDeadlines();
        $assert( array( array( 401, '2026-12-20' ) ) === $GLOBALS['deadline_marked_missed'], 'H-10: missed reminder should be marked when its email succeeds.' );
        $assert( null === $deadline_option( 'missed', 401 ), 'H-10: missed state should be deleted when the missed reminder is marked.' );
        $state = $deadline_option( 'approaching', 401 );
        $assert( is_array( $state ) && 2 === ( $state['attempts'] ?? null ), 'H-10: marking missed should not delete the separate approaching state.' );
        $assert( 2 === $email_call_count( 'approaching', 41 ), 'H-10: approaching emails should be attempted only by the approaching runs.' );
        $assert( 2 === $email_call_count( 'missed', 41 ), 'H-10: missed emails should be attempted only by the missed runs.' );
    } catch ( Throwable $exception ) {
        $assert( false, 'H-10 separate kinds threw: ' . $exception->getMessage() );
    }

    // H-10 mutation: moving the deadline to another past date resets the missed flag.
    try {
        $mutation_task = (object) array(
            'id' => 42,
            'board_name' => 'audit-board',
            'name' => 'Deadline task',
            'description' => '',
            'status' => 'pending',
            'task_type' => 'task',
            'priority' => 5,
            'completed_at' => null,
            'creator_id' => 7,
            'project_id' => null,
            'category_id' => null,
            'start_date' => null,
            'deadline' => '2020-01-01',
            'estimated_effort_seconds' => null,
            'deadline_days_after_start' => null,
            'assigned_user_ids' => array( 8 ),
            'supervisor_user_ids' => array(),
            'is_recurring' => 0,
            'recurrence_frequency' => null,
            'recurrence_series_id' => null,
            'recurrence_anchor_day' => null,
            'recurrence_month_week' => null,
            'missed_deadline_notified' => 1,
            'deadline_reminder_sent_for' => '2020-01-01',
        );
        $mutation_repository = new class {
            public $updated = array();

            public function updateTask( $task_id, $update_data, $format ) {
                unset( $task_id, $format );
                $this->updated = $update_data;
                return 1;
            }

            public function findParticipantUserIdsForTasks( $task_ids ) {
                unset( $task_ids );
                return array();
            }

            public function findSuccessorIds( $task_id ) {
                unset( $task_id );
                return array();
            }
        };
        $mutation_task_repository = new class( $mutation_task ) {
            private $task;

            public function __construct( $task ) {
                $this->task = $task;
            }

            public function findById( $task_id ) {
                return 42 === (int) $task_id ? $this->task : null;
            }

            public function findDescendantProjectRecords( $task_id, $board_name ) {
                unset( $task_id, $board_name );
                return array();
            }

            public function isBlocked( $task_id ) {
                unset( $task_id );
                return false;
            }
        };
        $mutation_invariant = new class {
            public function applyAndValidate( $data, $current_task = null ) {
                unset( $current_task );
                return array_merge(
                    array(
                        'board_name' => 'audit-board',
                        'name' => 'Deadline task',
                        'description' => '',
                        'status' => 'pending',
                        'task_type' => 'task',
                        'priority' => 5,
                    ),
                    $data
                );
            }
        };
        $mutation_history = new class {
            public function addEntry( $task_id, $actor_id ) {
                unset( $task_id, $actor_id );
                return true;
            }
        };
        $mutation_buffer = new class {
            public function buffer() {
                return true;
            }

            public function schedule() {}
        };
        $mutation_cache = new class {
            public function invalidateTask( $task_id, $board_name, $user_ids ) {
                unset( $task_id, $board_name, $user_ids );
            }

            public function invalidateBoard() {}
        };
        $mutation_occurrences = new class {
            public function findCurrentForTask( $task_id ) {
                unset( $task_id );
                return null;
            }
        };
        $mutation_service = new TaskMutationService(
            $mutation_repository,
            $mutation_task_repository,
            $mutation_history,
            $mutation_invariant,
            $mutation_buffer,
            null,
            $mutation_cache,
            $mutation_occurrences,
            new stdClass(),
            new WorkDeadlineReportFakeFeatureSettings( false ),
            null,
            null
        );

        $result = $mutation_service->updateTask( 42, array( 'deadline' => '2020-01-02' ), '', 7 );
        $assert( true === $result, 'H-10: deadline-only update should succeed. Got: ' . ( is_wp_error( $result ) ? $result->get_error_code() . ' ' . $result->get_error_message() : gettype( $result ) ) );
        $assert( '2020-01-02' === ( $mutation_repository->updated['deadline'] ?? null ), 'H-10: the new past deadline should be saved.' );
        $assert( 0 === ( $mutation_repository->updated['missed_deadline_notified'] ?? null ), 'H-10: moving to another past deadline should reset missed_deadline_notified.' );
    } catch ( Throwable $exception ) {
        $assert( false, 'H-10 mutation threw: ' . $exception->getMessage() );
    }

    if ( ! empty( $failures ) ) {
        fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
        exit( 1 );
    }

    echo "Work, deadline and report backend tests passed.\n";
}
