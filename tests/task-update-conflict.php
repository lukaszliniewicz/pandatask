<?php

/**
 * Focused checks for optimistic concurrency on general task updates.
 *
 * Run with: php tests/task-update-conflict.php
 */

namespace Pandatask\Infrastructure\Persistence {
    final class DatabaseContext {
        public static function getDbPrefix() {
            return 'wp_pandat69_';
        }

        public static function acquireDependencyGraphLock() {
            $GLOBALS['pandatask_conflict_events'][] = 'dependency_graph_lock';
            return true;
        }

        public static function releaseDependencyGraphLock() {
            $GLOBALS['pandatask_conflict_events'][] = 'dependency_graph_unlock';
            return true;
        }

        public static function beginTransaction() {
            $GLOBALS['pandatask_conflict_events'][] = 'begin';
            return true;
        }

        public static function commit() {
            $GLOBALS['pandatask_conflict_events'][] = 'commit';
            return true;
        }

        public static function rollback() {
            $GLOBALS['pandatask_conflict_events'][] = 'rollback';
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
            $GLOBALS['pandatask_conflict_notifications'][] = array( $task_id, $user_id, $actor_id, $role );
        }
    }

    final class EmailNotifier {
        public static function send_assignment_notification( $task_id, $user_ids, $role ) {
            $GLOBALS['pandatask_conflict_email_notifications'][] = array( $task_id, $user_ids, $role );
        }
    }
}

namespace Pandatask\Application\Notification {
    final class MentionNotificationService {
        public static function extractNewMentionedUserIds( $new_description, $previous_description ) {
            unset( $new_description, $previous_description );
            return array();
        }
    }
}

namespace Pandatask\Http\Rest\V1\Support {
    // Minimal stand-ins so TaskRouteHandler can be exercised without the
    // real presenter, which is not the unit under test here.
    final class RequestHelper {
        public static function bodyParams( $request ) {
            $params = $request->get_params();
            unset( $params['id'] );
            return is_array( $params ) ? $params : array();
        }

        public static function renderTask( $task ) {
            return $task;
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
            return is_scalar( $value ) ? trim( (string) $value ) : '';
        }
    }

    if ( ! function_exists( 'esc_url_raw' ) ) {
        function esc_url_raw( $url ) {
            return (string) $url;
        }
    }

    if ( ! function_exists( 'get_current_user_id' ) ) {
        function get_current_user_id() {
            return 7;
        }
    }

    if ( ! function_exists( 'get_userdata' ) ) {
        function get_userdata( $user_id ) {
            return (object) array( 'display_name' => 'User ' . (int) $user_id );
        }
    }

    if ( ! function_exists( 'wp_date' ) ) {
        function wp_date( $format ) {
            return gmdate( $format );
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

    if ( ! function_exists( 'delete_transient' ) ) {
        function delete_transient( $key ) {
            unset( $key );
            return true;
        }
    }

    if ( ! function_exists( 'do_action' ) ) {
        function do_action( $hook ) {
            unset( $hook );
        }
    }

    if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
        function wp_clear_scheduled_hook( $hook, $args = array() ) {
            unset( $hook, $args );
        }
    }

    if ( ! function_exists( 'wp_schedule_single_event' ) ) {
        function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
            unset( $timestamp, $hook, $args );
        }
    }

    if ( ! class_exists( 'WP_Error' ) ) {
        class WP_Error {
            private $code;
            private $message;
            private $data;

            public function __construct( $code, $message, $data = null ) {
                $this->code    = $code;
                $this->message = $message;
                $this->data    = $data;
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

    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskRecurrenceMutationCoordinator.php';
    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskMutationService.php';
    require_once dirname( __DIR__ ) . '/src/Http/Rest/V1/TaskRouteHandler.php';

    use Pandatask\Application\Task\TaskMutationService;
    use Pandatask\Http\Rest\V1\TaskRouteHandler;

    final class ConflictTestRepository {
        public $events = array();
        public $updates = array();
        public $locked_updated_at;
        public $lock_calls = 0;
        public $assigned_user_ids = array( 8 );
        public $supervisor_user_ids = array();
        public $predecessor_ids = array();

        public function __construct( $locked_updated_at ) {
            $this->locked_updated_at = $locked_updated_at;
        }

        public function updateTask( $task_id, $update_data, $format ) {
            unset( $task_id, $format );
            $this->events[]  = 'update';
            $this->updates[] = $update_data;
            return 1;
        }

        public function lockTaskUpdatedAtForUpdate( $task_id ) {
            unset( $task_id );
            $this->events[] = 'lock_updated_at';
            $this->lock_calls++;
            return $this->locked_updated_at;
        }

        public function lockTaskStatusForUpdate( $task_id ) {
            unset( $task_id );
            return 'pending';
        }

        public function getTaskPredecessorIds( $task_id ) {
            unset( $task_id );
            return $this->predecessor_ids;
        }

        public function insertTaskRelationship( $task_id, $predecessor_id ) {
            unset( $task_id );
            $this->events[]              = 'predecessor_added:' . (int) $predecessor_id;
            $this->predecessor_ids[]     = (int) $predecessor_id;
            return true;
        }

        public function deleteTaskRelationship( $task_id, $predecessor_id ) {
            unset( $task_id );
            $this->events[]            = 'predecessor_removed:' . (int) $predecessor_id;
            $this->predecessor_ids     = array_values( array_diff( $this->predecessor_ids, array( (int) $predecessor_id ) ) );
            return true;
        }

        public function findRoleAssignmentUserIds( $task_id, $role ) {
            unset( $task_id );
            $this->events[] = 'assignment_lookup:' . $role;
            return 'assignee' === $role ? $this->assigned_user_ids : $this->supervisor_user_ids;
        }

        public function findParticipantUserIdsForTasks( $task_ids ) {
            unset( $task_ids );
            return array();
        }

        public function findSuccessorIds( $task_id ) {
            unset( $task_id );
            return array();
        }

        public function insertRoleAssignment( $task_id, $user_id, $role ) {
            unset( $task_id );
            $this->events[] = 'assignment_added:' . $role . ':' . (int) $user_id;
            if ( 'assignee' === $role ) {
                $this->assigned_user_ids[] = (int) $user_id;
            } else {
                $this->supervisor_user_ids[] = (int) $user_id;
            }
            return true;
        }

        public function deleteRoleAssignments( $task_id, $role, $user_ids ) {
            unset( $task_id );
            $this->events[] = 'assignment_removed:' . $role;
            if ( 'assignee' === $role ) {
                $this->assigned_user_ids = array_values( array_diff( $this->assigned_user_ids, array_map( 'intval', (array) $user_ids ) ) );
            } else {
                $this->supervisor_user_ids = array_values( array_diff( $this->supervisor_user_ids, array_map( 'intval', (array) $user_ids ) ) );
            }
            return true;
        }

        public function deleteProjectTaskReference( $project_id, $task_id ) {
            unset( $project_id, $task_id );
            return true;
        }

        public function updateProjectForTasks( $task_ids, $project_id ) {
            unset( $task_ids, $project_id );
            return true;
        }
    }

    final class ConflictTestTaskRepository {
        public $task;

        public function __construct() {
            $this->task = (object) array(
                'id'                        => 42,
                'board_name'                => 'audit-board',
                'name'                      => 'Original name',
                'description'               => '',
                'status'                    => 'pending',
                'task_type'                 => 'task',
                'bug_url'                   => null,
                'archived'                  => 0,
                'priority'                  => 5,
                'completed_at'              => null,
                'creator_id'                => 7,
                'project_id'                  => null,
                'category_id'                 => null,
                'start_date'                  => null,
                'deadline'                    => null,
                'estimated_effort_seconds'    => null,
                'deadline_days_after_start'   => null,
                'notify_deadline'             => 0,
                'notify_days_before'          => 3,
                'parent_task_id'              => null,
                'follow_up_of_task_id'        => null,
                'inbox_state'                 => null,
                'capture_source'              => null,
                'capture_url'                 => null,
                'assigned_user_ids'           => array( 8 ),
                'supervisor_user_ids'         => array(),
                'predecessor_ids'             => array(),
                'is_recurring'                => 0,
                'recurrence_series_id'        => null,
                'recurrence_frequency'        => null,
                'recurrence_interval'         => null,
                'recurrence_days'             => null,
                'recurrence_ends_on'          => null,
                'recurrence_month_week'       => null,
                'recurrence_anchor_day'       => null,
                'attachment_type'             => null,
                'attachment_url'              => null,
                'attachment_post_id'          => null,
                'attachment_filename'         => null,
                'missed_deadline_notified'    => 0,
                'deadline_reminder_sent_for'  => null,
                'updated_at'                  => '2000-01-01 00:00:00',
            );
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
    }

    final class ConflictTestInvariantService {
        public function applyAndValidate( $data, $current_task = null ) {
            unset( $current_task );
            return array_merge(
                array(
                    'board_name' => 'audit-board',
                    'name'       => 'Original name',
                    'description' => '',
                    'status'     => 'pending',
                    'task_type'  => 'task',
                    'priority'   => 5,
                ),
                $data
            );
        }
    }

    final class ConflictTestHistoryService {
        public function addEntry() {
            return true;
        }
    }

    final class ConflictTestHistoryBufferService {
        public $buffer_calls = 0;

        public function buffer() {
            $this->buffer_calls++;
            $GLOBALS['pandatask_conflict_events'][] = 'history_buffer';
            return true;
        }

        public function schedule() {}
    }

    final class ConflictTestCacheInvalidator {
        public function invalidateTask( $task_id, $board_name, $user_ids ) {
            unset( $task_id, $board_name, $user_ids );
        }

        public function invalidateBoard() {}
    }

    final class ConflictTestOccurrenceRepository {
        public function findCurrentForTask( $task_id ) {
            unset( $task_id );
            return (object) array( 'id' => 99, 'task_id' => 42, 'state' => 'open', 'completed_at' => null );
        }

        public function refreshOpenSnapshot( $occurrence_id, $task, $actor_id ) {
            unset( $occurrence_id, $task, $actor_id );
            return true;
        }
    }

    final class ConflictTestTimeService {
        public function markUnresolved( $task_id, $user_id, $resolved_by ) {
            unset( $task_id, $user_id, $resolved_by );
            return true;
        }

        public function ensureUnresolvedForUsers( $task_id, $user_ids, $actor_id ) {
            unset( $task_id, $user_ids, $actor_id );
            return true;
        }
    }

    final class ConflictTestFeatureSettings {
        public function workLogEnabled() {
            return false;
        }
    }

    final class ConflictTestRecurrenceService {
        public function attachTask( $task_id, $actor_id ) {
            unset( $task_id, $actor_id );
            return 77;
        }

        public function lockForUpdate( $task_id, $scope, $expected_version, $actor_id ) {
            unset( $scope, $expected_version, $actor_id );
            return (object) array( 'id' => 77, 'version' => 0, 'current_task_id' => (int) $task_id );
        }

        public function syncTemplate( $task_id, $series, $actor_id, $schedule_changed = false, $enabled = null ) {
            unset( $task_id, $series, $actor_id, $schedule_changed, $enabled );
        }

        public function advance( $task_id, $actor_id = 0, $force = false, $skip = false, $stop = false ) {
            unset( $task_id, $actor_id, $force, $skip, $stop );
            return true;
        }
    }

    final class ConflictTestAccessPolicy {
        public function canReadTask( $task_id, $actor_id ) {
            unset( $task_id, $actor_id );
            return true;
        }
    }

    $failures = array();
    $assert = static function ( $condition, $message ) use ( &$failures ) {
        if ( ! $condition ) {
            $failures[] = $message;
        }
    };

    $make_service = static function ( $repository, $buffer ) {
        return new TaskMutationService(
            $repository,
            new ConflictTestTaskRepository(),
            new ConflictTestHistoryService(),
            new ConflictTestInvariantService(),
            $buffer,
            new stdClass(),
            new ConflictTestCacheInvalidator(),
            new ConflictTestOccurrenceRepository(),
            new ConflictTestTimeService(),
            new ConflictTestFeatureSettings(),
            new ConflictTestAccessPolicy(),
            new ConflictTestRecurrenceService()
        );
    };

    $stored = '2026-12-12 10:00:00';
    $stale  = '2026-12-12 09:00:00';

    // Stale expected value: 409 with both values, and nothing is written.
    $GLOBALS['pandatask_conflict_events'] = array();
    $repository = new ConflictTestRepository( $stored );
    $buffer     = new ConflictTestHistoryBufferService();
    $service    = $make_service( $repository, $buffer );
    $result     = $service->updateTask(
        42,
        array(
            'name'                => 'Stale edit',
            'assigned_persons'    => array( 10 ),
            'expected_updated_at' => $stale,
        ),
        '',
        7
    );
    $assert( is_wp_error( $result ), 'A stale expected_updated_at must be rejected.' );
    $assert( is_wp_error( $result ) && 'pandatask_task_conflict' === $result->get_error_code(), 'A stale save must use the pandatask_task_conflict code.' );
    $error_data = is_wp_error( $result ) ? (array) $result->get_error_data() : array();
    $assert( 409 === (int) ( $error_data['status'] ?? 0 ), 'A stale save must return HTTP 409 semantics.' );
    $assert( $stale === ( $error_data['expected_updated_at'] ?? null ), 'The conflict error must carry the expected value.' );
    $assert( $stored === ( $error_data['current_updated_at'] ?? null ), 'The conflict error must carry the current value.' );
    $assert( 1 === $repository->lock_calls, 'The stored value must be re-read under a row lock inside the transaction.' );
    $assert( empty( $repository->updates ), 'A stale save must not write the task row.' );
    $assert( array( 8 ) === $repository->assigned_user_ids, 'A stale save must not change assignments.' );
    $assert( 0 === $buffer->buffer_calls, 'A stale save must not buffer history.' );
    $assert( ! in_array( 'commit', $GLOBALS['pandatask_conflict_events'], true ), 'A stale save must not commit.' );
    $assert( in_array( 'rollback', $GLOBALS['pandatask_conflict_events'], true ), 'A stale save must roll back.' );

    // Matching expected value: succeeds and advances updated_at.
    $GLOBALS['pandatask_conflict_events'] = array();
    $repository = new ConflictTestRepository( $stored );
    $service    = $make_service( $repository, new ConflictTestHistoryBufferService() );
    $result     = $service->updateTask(
        42,
        array(
            'name'                => 'Fresh edit',
            'expected_updated_at' => $stored,
        ),
        '',
        7
    );
    $assert( true === $result, 'A matching expected_updated_at must succeed.' );
    $assert( ! empty( $repository->updates ), 'A matching save must write the task row.' );
    $advanced = $repository->updates[0]['updated_at'] ?? null;
    $assert( is_string( $advanced ) && '' !== $advanced && $advanced !== $stored, 'A matching save must advance updated_at.' );

    // Absent expected value: unchanged behaviour for older callers.
    $GLOBALS['pandatask_conflict_events'] = array();
    $repository = new ConflictTestRepository( $stored );
    $service    = $make_service( $repository, new ConflictTestHistoryBufferService() );
    $result     = $service->updateTask( 42, array( 'name' => 'Legacy edit' ), '', 7 );
    $assert( true === $result, 'An absent expected_updated_at must succeed.' );
    $assert( 0 === $repository->lock_calls, 'An absent expected_updated_at must not take the conflict lock.' );

    // Assignee-only change: no task columns, but updated_at still advances.
    $GLOBALS['pandatask_conflict_events'] = array();
    $repository = new ConflictTestRepository( $stored );
    $service    = $make_service( $repository, new ConflictTestHistoryBufferService() );
    $result     = $service->updateTask(
        42,
        array(
            'assigned_persons'    => array( 8, 10 ),
            'expected_updated_at' => $stored,
        ),
        '',
        7
    );
    $assert( true === $result, 'An assignee-only change must succeed.' );
    $assert( array( 8, 10 ) === $repository->assigned_user_ids, 'An assignee-only change must persist the new assignee.' );
    $touched = false;
    foreach ( $repository->updates as $update ) {
        if ( isset( $update['updated_at'] ) && '' !== (string) $update['updated_at'] && $stored !== $update['updated_at'] ) {
            $touched = true;
        }
    }
    $assert( $touched, 'An assignee-only change must advance updated_at.' );

    // Dependency-only change: touches the task row the same way.
    $GLOBALS['pandatask_conflict_events'] = array();
    $repository = new ConflictTestRepository( $stored );
    $service    = $make_service( $repository, new ConflictTestHistoryBufferService() );
    $result     = $service->updateTask(
        42,
        array(
            'predecessors'        => array( 3 ),
            'expected_updated_at' => $stored,
        ),
        '',
        7
    );
    $assert( true === $result, 'A dependency-only change must succeed.' );
    $assert( in_array( 3, $repository->predecessor_ids, true ), 'A dependency-only change must persist the predecessor.' );
    $touched = false;
    foreach ( $repository->updates as $update ) {
        if ( isset( $update['updated_at'] ) && '' !== (string) $update['updated_at'] && $stored !== $update['updated_at'] ) {
            $touched = true;
        }
    }
    $assert( $touched, 'A dependency-only change must advance updated_at.' );

    // The REST handler forwards expected_updated_at to the mutation service
    // even though the input normalizer does not know the field, and passes
    // a conflict error back unchanged.
    final class ConflictRouteTaskService {
        public $captured;
        public $result = true;

        public function getTask( $task_id ) {
            return (object) array(
                'id'          => (int) $task_id,
                'board_name'  => 'audit-board',
                'description' => '',
            );
        }

        public function updateTask( $task_id, $data, $change_comment = '', $actor_id = null ) {
            unset( $task_id, $change_comment, $actor_id );
            $this->captured = $data;
            return $this->result;
        }
    }

    final class ConflictRouteNormalizer {
        public function buildUpdateData( $params, $current_task = null ) {
            unset( $current_task );
            return array( 'name' => isset( $params['name'] ) ? (string) $params['name'] : 'x' );
        }
    }

    final class ConflictRouteAccessPolicy {
        public function canManageTaskRoles( $task_id, $actor_id ) {
            unset( $task_id, $actor_id );
            return true;
        }

        public function canMoveTask( $task_id, $actor_id ) {
            unset( $task_id, $actor_id );
            return true;
        }
    }

    final class ConflictRouteBoardPolicy {
        public function canWriteBoard( $board_name, $user_id ) {
            unset( $board_name, $user_id );
            return true;
        }
    }

    final class ConflictRouteRequest implements \ArrayAccess {
        private $params;

        public function __construct( array $params ) {
            $this->params = $params;
        }

        public function get_params() {
            return $this->params;
        }

        public function get_json_params() {
            return $this->params;
        }

        public function get_body_params() {
            return $this->params;
        }

        public function offsetExists( $offset ) {
            return array_key_exists( $offset, $this->params );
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

    $route_service = new ConflictRouteTaskService();
    $handler       = new TaskRouteHandler(
        $route_service,
        new stdClass(),
        new ConflictRouteBoardPolicy(),
        new stdClass(),
        new ConflictRouteAccessPolicy(),
        new ConflictRouteNormalizer(),
        new stdClass(),
        null
    );
    $route_result = $handler->update_task(
        new ConflictRouteRequest(
            array(
                'id'                  => 42,
                'name'                => 'Via route',
                'expected_updated_at' => $stored,
            )
        )
    );
    $assert( $route_result instanceof WP_REST_Response, 'A forwarded save should return a REST response.' );
    $assert( $stored === ( $route_service->captured['expected_updated_at'] ?? null ), 'The route handler must forward expected_updated_at to the mutation service.' );

    $conflict_error = new WP_Error(
        'pandatask_task_conflict',
        'This task changed while you were editing.',
        array(
            'status'              => 409,
            'expected_updated_at' => $stale,
            'current_updated_at'  => $stored,
        )
    );
    $route_service->result = $conflict_error;
    $route_result          = $handler->update_task(
        new ConflictRouteRequest(
            array(
                'id'                  => 42,
                'name'                => 'Via route',
                'expected_updated_at' => $stale,
            )
        )
    );
    $assert( $conflict_error === $route_result, 'The route handler must pass a conflict error through unchanged.' );

    if ( ! empty( $failures ) ) {
        fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
        exit( 1 );
    }

    echo "Task update conflict tests passed.\n";
}
