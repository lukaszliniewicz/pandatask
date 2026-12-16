<?php

/**
 * Focused, dependency-free checks for task-time revisions created on reopen.
 *
 * Run with: php tests/task-time-reopen.php
 */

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

        public static function invalidateUserCache( $user_id ) {
            unset( $user_id );
        }

        public static function invalidateBoardCache( $board_name, $types = null ) {
            unset( $board_name, $types );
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
            return trim( (string) $value );
        }
    }

    if ( ! function_exists( 'wp_kses_post' ) ) {
        function wp_kses_post( $value ) {
            return (string) $value;
        }
    }

    if ( ! function_exists( 'wp_date' ) ) {
        function wp_date( $format ) {
            return gmdate( $format );
        }
    }

    if ( ! function_exists( 'wp_timezone' ) ) {
        function wp_timezone() {
            return new \DateTimeZone( 'UTC' );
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

    if ( ! class_exists( 'WP_Error' ) ) {
        class WP_Error {
            private $code;

            public function __construct( $code, $message = '', $data = null ) {
                unset( $message, $data );
                $this->code = $code;
            }

            public function get_error_code() {
                return $this->code;
            }
        }
    }

    if ( ! function_exists( 'is_wp_error' ) ) {
        function is_wp_error( $value ) {
            return $value instanceof WP_Error;
        }
    }

    if ( ! class_exists( 'WP_CLI' ) ) {
        final class WP_CLI {
            public static $lines = array();
            public static $tables = array();
            public static $commands = array();

            public static function add_command( $name, $callable ) {
                self::$commands[ $name ] = $callable;
            }

            public static function line( $message ) {
                self::$lines[] = (string) $message;
            }

            public static function table( $rows, $fields ) {
                self::$tables[] = array( 'rows' => $rows, 'fields' => $fields );
            }

            public static function success( $message ) {
                self::$lines[] = (string) $message;
            }

            public static function error( $message ) {
                throw new \RuntimeException( (string) $message );
            }
        }
    }

    final class TaskTimeReopenTestWpdb {
        public $queries = array();

        public function prepare( $query ) {
            $this->queries[] = $query;
            return $query;
        }

        public function get_col( $query ) {
            $this->queries[] = $query;
            return array( 8, 9 );
        }
    }

    require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/TaskTimeRepository.php';
    require_once dirname( __DIR__ ) . '/src/Domain/Work/TimeReconciler.php';
    require_once dirname( __DIR__ ) . '/src/Application/Work/TaskTimeService.php';
    require_once dirname( __DIR__ ) . '/src/Infrastructure/Cli/RepairResidualTimeCommand.php';
    require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/WorkAreaRepository.php';
    require_once dirname( __DIR__ ) . '/src/Application/Work/WorkAreaService.php';
    require_once dirname( __DIR__ ) . '/src/Application/Settings/FeatureSettings.php';
    require_once dirname( __DIR__ ) . '/src/Application/Security/WorkEntryAccessPolicy.php';
    require_once dirname( __DIR__ ) . '/src/Application/Work/WorkEntryService.php';

    use Pandatask\Infrastructure\Persistence\TaskTimeRepository;
    use Pandatask\Application\Work\TaskTimeService;

    final class TaskTimeReopenTestTimeRepository {
        public $user_ids = array( 8, 9 );
        public $latest_by_user = array();
        public $revisions = array();
        public $fail_user_id = 0;
        private $next_id = 100;

        public function userIdsForOccurrence( $occurrence_id ) {
            return $this->user_ids;
        }

        public function latest( $occurrence_id, $user_id ) {
            foreach ( array_reverse( $this->revisions ) as $revision ) {
                if ( (int) $revision['occurrence_id'] === (int) $occurrence_id && (int) $revision['user_id'] === (int) $user_id ) {
                    return (object) $revision;
                }
            }
            return $this->latest_by_user[ (int) $user_id ] ?? null;
        }

        public function insertRevision( array $data ) {
            if ( (int) $this->fail_user_id === (int) $data['user_id'] ) {
                return false;
            }
            $this->revisions[] = $data;
            return $this->next_id++;
        }
    }

    final class TaskTimeReopenTestWorkRepository {
        public $specific_by_user = array( 8 => 300, 9 => 180 );
        public $valid_entries = array( 501 => true );
        public $entry;
        public $inserted = array();
        private $next_insert_id = 600;

        public function specificSecondsForOccurrenceUser( $occurrence_id, $user_id, $exclude_residual = true ) {
            if ( $this->inserted ) {
                $specific = 0;
                foreach ( $this->inserted as $entry ) {
                    if ( 'manual' !== $entry->kind || (int) $entry->user_id !== (int) $user_id ) {
                        continue;
                    }
                    foreach ( $entry->allocations ?? array() as $allocation ) {
                        if ( (int) $allocation->occurrence_id === (int) $occurrence_id ) {
                            $specific += (int) $allocation->seconds;
                        }
                    }
                }
                return $specific;
            }
            if ( $this->entry && 8 === (int) $user_id ) {
                $specific = 0;
                foreach ( (array) $this->entry->allocations as $allocation ) {
                    if ( (int) ( $allocation->occurrence_id ?? 0 ) === (int) $occurrence_id ) {
                        $specific += (int) $allocation->seconds;
                    }
                }
                return $specific;
            }
            return (int) ( $this->specific_by_user[ (int) $user_id ] ?? 0 );
        }

        public function findById( $entry_id ) {
            if ( isset( $this->inserted[ (int) $entry_id ] ) ) {
                return $this->inserted[ (int) $entry_id ];
            }
            if ( 1 === (int) $entry_id && $this->entry ) {
                return $this->entry;
            }
            if ( 501 === (int) $entry_id && ! empty( $this->valid_entries[501] ) ) {
                return (object) array(
                    'id'            => 501,
                    'kind'          => 'residual',
                    'activity_type' => 'development',
                    'capacity'      => 'other',
                    'title'         => 'Other task time',
                    'notes'         => null,
                );
            }
            return ! empty( $this->valid_entries[ (int) $entry_id ] ) ? (object) array( 'id' => (int) $entry_id ) : null;
        }

        public function insert( array $data ) {
            $entry_id = $this->next_insert_id++;
            $this->inserted[ $entry_id ] = (object) array_merge( $data, array( 'id' => $entry_id, 'allocations' => array() ) );
            return $entry_id;
        }

        public function update( $entry_id, array $data ) {
            $entry = $this->findById( $entry_id );
            if ( ! $entry ) {
                return false;
            }
            foreach ( $data as $key => $value ) {
                $entry->{$key} = $value;
            }
            return true;
        }

        public function replaceAllocations( $entry_id, array $allocations ) {
            $entry = $this->findById( $entry_id );
            if ( ! $entry ) {
                return false;
            }
            $entry->allocations = array_map(
                static function ( $allocation ) {
                    return (object) $allocation;
                },
                $allocations
            );
            return true;
        }
    }

    final class TaskTimeReopenTestAuditRepository {
        public $records = array();
        public $fail_user_id = 0;

        public function record( $entity_type, $entity_id, $action, $actor_id, $before, $after ) {
            $this->records[] = array(
                'entity_type' => $entity_type,
                'entity_id'   => (int) $entity_id,
                'action'      => $action,
                'actor_id'    => (int) $actor_id,
                'before'      => $before,
                'after'       => $after,
            );
            $after_user_id = is_object( $after ) ? (int) ( $after->user_id ?? 0 ) : (int) ( $after['user_id'] ?? 0 );
            return ! $this->fail_user_id || $after_user_id !== (int) $this->fail_user_id;
        }
    }

    final class TaskTimeReopenTestOccurrenceRepository {
        public $occurrence;

        public function __construct() {
            $this->occurrence = (object) array(
                'id'                     => 77,
                'task_id'                => 42,
                'state'                  => 'open',
                'completed_at'           => '2026-09-01 10:00:00',
                'task_name_snapshot'     => 'Reopened task',
                'board_name_snapshot'    => 'audit-board',
                'project_id_snapshot'    => null,
                'project_name_snapshot'  => null,
                'category_id_snapshot'  => null,
                'category_name_snapshot' => null,
            );
        }

        public function findById( $occurrence_id ) {
            return 77 === (int) $occurrence_id ? $this->occurrence : null;
        }

        public function findCurrentForTask( $task_id ) {
            return 42 === (int) $task_id ? $this->occurrence : null;
        }
    }
    final class TaskTimeReopenTestReconciler {}
    final class TaskTimeReopenTestWorkTypeService {
        public function isActive( $key, $user_id ) {
            return 'development' === $key;
        }

        public function isKnown( $key, $user_id ) {
            return 'development' === $key;
        }

        public function label( $key, $user_id ) {
            return 'Development';
        }
    }

    final class TaskTimeResidualTestWorkRepository {
        public $specific_seconds = 1800;
        public $entries = array();
        public $soft_deleted = array();
        private $next_id = 600;

        public function specificSecondsForOccurrenceUser( $occurrence_id, $user_id, $exclude_residual = true ) {
            unset( $occurrence_id, $user_id, $exclude_residual );
            return (int) $this->specific_seconds;
        }

        public function findById( $entry_id ) {
            $entry = $this->entries[ (int) $entry_id ] ?? null;
            return $entry && empty( $entry->deleted_at ) ? $entry : null;
        }

        public function insert( array $data ) {
            $entry_id = $this->next_id++;
            $this->entries[ $entry_id ] = (object) array_merge( $data, array( 'id' => $entry_id, 'deleted_at' => null, 'allocations' => array() ) );
            return $entry_id;
        }

        public function update( $entry_id, array $data ) {
            if ( ! isset( $this->entries[ (int) $entry_id ] ) ) {
                return false;
            }
            foreach ( $data as $key => $value ) {
                $this->entries[ (int) $entry_id ]->{$key} = $value;
            }
            return true;
        }

        public function replaceAllocations( $entry_id, array $allocations ) {
            if ( ! isset( $this->entries[ (int) $entry_id ] ) ) {
                return false;
            }
            $this->entries[ (int) $entry_id ]->allocations = array_map(
                static function ( $allocation ) {
                    return (object) $allocation;
                },
                $allocations
            );
            return true;
        }

        public function softDelete( $entry_id ) {
            $entry = $this->entries[ (int) $entry_id ] ?? null;
            if ( ! $entry || ! empty( $entry->deleted_at ) ) {
                return false;
            }
            $entry->deleted_at = '2026-09-02 00:00:00';
            $this->soft_deleted[] = (int) $entry_id;
            return true;
        }

        public function findLiveResidualEntries() {
            $rows = array();
            foreach ( $this->liveResiduals() as $entry ) {
                foreach ( (array) ( $entry->allocations ?? array() ) as $allocation ) {
                    $rows[] = (object) array(
                        'id'               => (int) $entry->id,
                        'user_id'          => (int) $entry->user_id,
                        'work_date'        => (string) ( $entry->work_date ?? '' ),
                        'duration_seconds' => (int) $entry->duration_seconds,
                        'occurrence_id'    => (int) ( $allocation->occurrence_id ?? 0 ),
                        'task_id'          => (int) ( $allocation->task_id_snapshot ?? 0 ),
                    );
                }
            }
            return $rows;
        }

        public function liveResiduals() {
            return array_values(
                array_filter(
                    $this->entries,
                    static function ( $entry ) {
                        return 'residual' === ( $entry->kind ?? '' ) && empty( $entry->deleted_at );
                    }
                )
            );
        }
    }

    final class TaskTimeReopenTestTaskRepository {
        public function findById( $task_id ) {
            return 42 === (int) $task_id
                ? (object) array(
                    'id'            => 42,
                    'name'          => 'Reopened task',
                    'board_name'    => 'audit-board',
                    'status'        => 'in-progress',
                    'project_id'    => null,
                    'project_name'  => null,
                    'category_id'   => null,
                    'category_name' => null,
                )
                : null;
        }

        public function findDescendantProjectRecords( $task_id, $board_name ) {
            return array();
        }

        public function findFollowUps( $task_id ) {
            return array();
        }
    }

    final class TaskTimeReopenTestTaskAccessPolicy {
        public function canReadTask( $task_id, $user_id ) {
            return true;
        }
    }

    final class TaskTimeReopenTestBoardAccessPolicy {
        public function canReadBoard( $board_name, $user_id ) {
            return true;
        }
    }

    $failures = array();
    $assert = static function ( $condition, $message ) use ( &$failures ) {
        if ( ! $condition ) {
            $failures[] = $message;
        }
    };

    $GLOBALS['wpdb'] = new TaskTimeReopenTestWpdb();
    $database_time_repository = new TaskTimeRepository();
    $database_user_ids = $database_time_repository->userIdsForOccurrence( 77 );
    $assert( array( 8, 9 ) === $database_user_ids, 'The occurrence user query should return unique positive user IDs.' );
    $assert( false !== strpos( $GLOBALS['wpdb']->queries[0] ?? '', 'SELECT DISTINCT user_id' ), 'The occurrence user query should deduplicate users in SQL.' );
    $assert( false !== strpos( $GLOBALS['wpdb']->queries[0] ?? '', 'user_id > 0' ), 'The occurrence user query should exclude non-positive user IDs in SQL.' );

    $time_repository = new TaskTimeReopenTestTimeRepository();
    $time_repository->latest_by_user = array(
        8 => (object) array(
            'state'                   => 'resolved',
            'declared_actual_seconds' => 420,
            'residual_entry_id'       => 501,
        ),
        9 => (object) array(
            'state'                   => 'not_tracked',
            'declared_actual_seconds' => null,
            'residual_entry_id'       => 999,
        ),
    );
    $work_repository = new TaskTimeReopenTestWorkRepository();
    $audit_repository = new TaskTimeReopenTestAuditRepository();
    $service = new TaskTimeService(
        $work_repository,
        $time_repository,
        new TaskTimeReopenTestOccurrenceRepository(),
        $audit_repository,
        new TaskTimeReopenTestReconciler(),
        new TaskTimeReopenTestWorkTypeService()
    );

    $result = $service->reviseOnReopen( 77, 42 );
    $assert( true === $result, 'Reopen time revision should succeed for every user with prior resolution.' );
    $assert( 2 === count( $time_repository->revisions ), 'Reopen should create one latest unresolved revision per resolved user.' );
    $assert(
        array(
            array(
                'occurrence_id'           => 77,
                'user_id'                 => 8,
                'state'                   => 'unresolved',
                'declared_actual_seconds' => 420,
                'specific_seconds'        => 300,
                'residual_entry_id'       => 501,
                'resolved_by'             => 42,
            ),
            array(
                'occurrence_id'           => 77,
                'user_id'                 => 9,
                'state'                   => 'unresolved',
                'declared_actual_seconds' => null,
                'specific_seconds'        => 180,
                'residual_entry_id'       => null,
                'resolved_by'             => 42,
            ),
        ) === $time_repository->revisions,
        'Reopen should preserve declared context and valid residual IDs while recomputing specific seconds.'
    );
    $assert( 2 === count( $audit_repository->records ), 'Every reopened time revision should be audited.' );
    $assert( 'reopened' === $audit_repository->records[0]['action'] && 'reopened' === $audit_repository->records[1]['action'], 'Reopen revisions should use the reopened audit action.' );

    $failing_time_repository = new TaskTimeReopenTestTimeRepository();
    $failing_time_repository->latest_by_user = $time_repository->latest_by_user;
    $failing_time_repository->fail_user_id = 9;
    $failing_audit_repository = new TaskTimeReopenTestAuditRepository();
    $failing_service = new TaskTimeService(
        $work_repository,
        $failing_time_repository,
        new TaskTimeReopenTestOccurrenceRepository(),
        $failing_audit_repository,
        new TaskTimeReopenTestReconciler(),
        new TaskTimeReopenTestWorkTypeService()
    );
    $failed = $failing_service->reviseOnReopen( 77, 42 );
    $assert( false === $failed, 'A failed reopen revision must fail the enclosing mutation.' );
    $assert( 1 === count( $failing_time_repository->revisions ), 'Revision failure should stop before creating later revisions.' );

    $audit_failing_time_repository = new TaskTimeReopenTestTimeRepository();
    $audit_failing_time_repository->latest_by_user = $time_repository->latest_by_user;
    $audit_failing_audit_repository = new TaskTimeReopenTestAuditRepository();
    $audit_failing_audit_repository->fail_user_id = 9;
    $audit_failing_service = new TaskTimeService(
        $work_repository,
        $audit_failing_time_repository,
        new TaskTimeReopenTestOccurrenceRepository(),
        $audit_failing_audit_repository,
        new TaskTimeReopenTestReconciler(),
        new TaskTimeReopenTestWorkTypeService()
    );
    $audit_failed = $audit_failing_service->reviseOnReopen( 77, 42 );
    $assert( false === $audit_failed, 'An audit failure must fail the enclosing reopen mutation.' );

    $addition_time_repository = new TaskTimeReopenTestTimeRepository();
    $addition_time_repository->user_ids = array( 8 );
    $addition_time_repository->latest_by_user = array(
        8 => (object) array(
            'state'                   => 'resolved',
            'declared_actual_seconds' => 420,
            'residual_entry_id'       => 501,
        ),
    );
    $addition_work_repository = new TaskTimeReopenTestWorkRepository();
    $addition_audit_repository = new TaskTimeReopenTestAuditRepository();
    $addition_service = new TaskTimeService(
        $addition_work_repository,
        $addition_time_repository,
        new TaskTimeReopenTestOccurrenceRepository(),
        $addition_audit_repository,
        new \Pandatask\Domain\Work\TimeReconciler(),
        new TaskTimeReopenTestWorkTypeService()
    );
    $assert( true === $addition_service->reviseOnReopen( 77, 42 ), 'The addition scenario should reopen the prior resolution.' );
    $addition_work_repository->specific_by_user[8] = 360;
    $addition_result = $addition_service->applySpecificAddition( 77, 8, 60, '', 42 );
    $addition_latest = $addition_time_repository->latest( 77, 8 );
    $assert( true === $addition_result, 'New detailed work should keep a reopened occurrence unresolved.' );
    $assert(
        $addition_latest
        && 'unresolved' === $addition_latest->state
        && 420 === (int) $addition_latest->declared_actual_seconds
        && 360 === (int) $addition_latest->specific_seconds
        && 501 === (int) $addition_latest->residual_entry_id,
        'New detail after reopen must preserve the existing residual link and declared baseline until re-resolution.'
    );

    $e2e_time_repository = new TaskTimeReopenTestTimeRepository();
    $e2e_time_repository->user_ids = array( 8 );
    $e2e_time_repository->latest_by_user = array(
        8 => (object) array(
            'state'                   => 'resolved',
            'declared_actual_seconds' => 420,
            'residual_entry_id'       => 501,
        ),
    );
    $e2e_work_repository = new TaskTimeReopenTestWorkRepository();
    $e2e_work_repository->entry = (object) array(
        'id'               => 1,
        'user_id'          => 8,
        'created_by'       => 8,
        'title'            => 'Detailed work',
        'notes'            => 'Original detail',
        'activity_type'    => 'development',
        'capacity'         => 'other',
        'work_date'        => '2026-09-01',
        'duration_seconds' => 300,
        'started_at_utc'   => null,
        'ended_at_utc'     => null,
        'timezone'         => 'UTC',
        'visibility'       => 'private',
        'kind'             => 'manual',
        'source_key'       => null,
        'source_url'       => null,
        'allocations'      => array(
            (object) array(
                'occurrence_id'          => 77,
                'allocation_context'    => 'occurrence',
                'seconds'               => 300,
                'task_id_snapshot'      => 42,
                'task_name_snapshot'    => 'Reopened task',
                'board_name_snapshot'   => 'audit-board',
                'project_id_snapshot'   => null,
                'project_name_snapshot' => null,
                'category_id_snapshot'  => null,
                'category_name_snapshot' => null,
            ),
        ),
    );
    $e2e_audit_repository = new TaskTimeReopenTestAuditRepository();
    $e2e_occurrence_repository = new TaskTimeReopenTestOccurrenceRepository();
    $e2e_time_service = new TaskTimeService(
        $e2e_work_repository,
        $e2e_time_repository,
        $e2e_occurrence_repository,
        $e2e_audit_repository,
        new \Pandatask\Domain\Work\TimeReconciler(),
        new TaskTimeReopenTestWorkTypeService()
    );
    $e2e_work_service = new \Pandatask\Application\Work\WorkEntryService(
        $e2e_work_repository,
        new TaskTimeReopenTestTaskRepository(),
        $e2e_occurrence_repository,
        new TaskTimeReopenTestTaskAccessPolicy(),
        $e2e_audit_repository,
        $e2e_time_service,
        new TaskTimeReopenTestBoardAccessPolicy(),
        new TaskTimeReopenTestWorkTypeService()
    );
    $locked_before_reopen = $e2e_work_service->updateEntry( 1, array( 'notes' => 'Must remain locked' ), 8 );
    $assert( is_wp_error( $locked_before_reopen ) && 'pandatask_resolved_work_locked' === $locked_before_reopen->get_error_code(), 'Original detailed work should remain locked while its latest state is resolved.' );
    $assert( true === $e2e_time_service->reviseOnReopen( 77, 42 ), 'The end-to-end reopen revision should succeed before correcting detailed work.' );

    $corrected = $e2e_work_service->updateEntry(
        1,
        array(
            'notes'       => 'Corrected detail',
            'allocations' => array( array( 'task_id' => 42, 'seconds' => 180 ) ),
        ),
        8
    );
    $assert( ! is_wp_error( $corrected ) && 'Corrected detail' === $e2e_work_repository->entry->notes, 'Original detailed work should become editable after reopen.' );
    $assert( 180 === (int) $e2e_work_repository->entry->allocations[0]->seconds, 'The reopened detailed work should retain its corrected lower allocation.' );

    $lower_reresolution = $e2e_time_service->resolveCurrentOccurrence( 42, 8, 200, false, 42 );
    $assert( ! is_wp_error( $lower_reresolution ), 'The same occurrence should accept a lower cumulative actual after detailed work correction.' );
    $assert( 77 === (int) ( $lower_reresolution['occurrence_id'] ?? 0 ), 'Lower re-resolution should target the reopened current occurrence.' );
    $assert( 'resolved' === (string) ( $lower_reresolution['state'] ?? '' ) && 180 === (int) ( $lower_reresolution['specific_seconds'] ?? 0 ), 'Lower re-resolution should use the corrected specific seconds.' );
    $latest_e2e = $e2e_time_repository->latest( 77, 8 );
    $assert( $latest_e2e && 'resolved' === $latest_e2e->state && 200 === (int) $latest_e2e->declared_actual_seconds, 'The latest corrected occurrence resolution should record the lower cumulative actual.' );

    $title_cases = array(
        array( 'input' => '0', 'item' => '0', 'residual' => '0' ),
        array( 'input' => 'Planning', 'item' => 'Planning', 'residual' => 'Planning' ),
        array( 'input' => '', 'item' => 'Work', 'residual' => 'Other task time' ),
        array( 'input' => '   ', 'item' => 'Work', 'residual' => 'Other task time' ),
    );
    foreach ( $title_cases as $case ) {
        $item_work_repository = new TaskTimeReopenTestWorkRepository();
        $item_work_repository->specific_by_user[8] = 0;
        $item_service = new TaskTimeService(
            $item_work_repository,
            new TaskTimeReopenTestTimeRepository(),
            new TaskTimeReopenTestOccurrenceRepository(),
            new TaskTimeReopenTestAuditRepository(),
            new \Pandatask\Domain\Work\TimeReconciler(),
            new TaskTimeReopenTestWorkTypeService()
        );
        $item_result = $item_service->resolveOccurrence(
            77,
            8,
            60,
            false,
            42,
            array(
                'work_items' => array(
                    array( 'duration_seconds' => 60, 'activity_type' => 'development', 'title' => $case['input'] ),
                ),
            )
        );
        $item_entry = reset( $item_work_repository->inserted );
        $assert( ! is_wp_error( $item_result ), 'Itemised completion should accept title input ' . var_export( $case['input'], true ) . '.' );
        $assert( $item_entry && $case['item'] === $item_entry->title, 'Itemised completion persisted the wrong title for ' . var_export( $case['input'], true ) . '.' );

        $residual_work_repository = new TaskTimeReopenTestWorkRepository();
        $residual_work_repository->specific_by_user[8] = 0;
        $residual_service = new TaskTimeService(
            $residual_work_repository,
            new TaskTimeReopenTestTimeRepository(),
            new TaskTimeReopenTestOccurrenceRepository(),
            new TaskTimeReopenTestAuditRepository(),
            new \Pandatask\Domain\Work\TimeReconciler(),
            new TaskTimeReopenTestWorkTypeService()
        );
        $residual_result = $residual_service->resolveOccurrence(
            77,
            8,
            60,
            false,
            42,
            array( 'residual' => array( 'title' => $case['input'] ) )
        );
        $residual_entry = reset( $residual_work_repository->inserted );
        $assert( ! is_wp_error( $residual_result ), 'Residual classification should accept title input ' . var_export( $case['input'], true ) . '.' );
        $assert( $residual_entry && $case['residual'] === $residual_entry->title, 'Residual classification persisted the wrong title for ' . var_export( $case['input'], true ) . '.' );
    }

    $counted_once_work_repository = new TaskTimeResidualTestWorkRepository();
    $counted_once_time_repository = new TaskTimeReopenTestTimeRepository();
    $counted_once_time_repository->user_ids = array( 8 );
    $counted_once_audit_repository = new TaskTimeReopenTestAuditRepository();
    $counted_once_service = new TaskTimeService(
        $counted_once_work_repository,
        $counted_once_time_repository,
        new TaskTimeReopenTestOccurrenceRepository(),
        $counted_once_audit_repository,
        new \Pandatask\Domain\Work\TimeReconciler(),
        new TaskTimeReopenTestWorkTypeService()
    );
    $first_completion = $counted_once_service->resolveOccurrence( 77, 8, 3600, false, 42 );
    $assert( ! is_wp_error( $first_completion ), 'First completion with 60 minutes declared and 30 minutes specific should resolve.' );
    $live_residuals = $counted_once_work_repository->liveResiduals();
    $assert( 1 === count( $live_residuals ) && 1800 === (int) $live_residuals[0]->duration_seconds, 'First completion should create one live residual of 30 minutes.' );
    $first_residual_id = isset( $live_residuals[0] ) ? (int) $live_residuals[0]->id : 0;
    $latest_counted_once = $counted_once_time_repository->latest( 77, 8 );
    $assert( $latest_counted_once && $first_residual_id === (int) $latest_counted_once->residual_entry_id, 'First completion should reference its residual entry.' );
    $assert( true === $counted_once_service->reviseOnReopen( 77, 42 ), 'First reopen should succeed.' );
    $assert( true === $counted_once_service->markUnresolved( 42, 8, 42 ), 'Completing without the time prompt should mark time unresolved.' );
    $latest_counted_once = $counted_once_time_repository->latest( 77, 8 );
    $assert( $latest_counted_once && 'unresolved' === $latest_counted_once->state && $first_residual_id === (int) $latest_counted_once->residual_entry_id, 'Marking unresolved should keep the existing residual entry reference.' );
    $assert( true === $counted_once_service->reviseOnReopen( 77, 42 ), 'Second reopen should succeed.' );
    $latest_counted_once = $counted_once_time_repository->latest( 77, 8 );
    $assert( $latest_counted_once && $first_residual_id === (int) $latest_counted_once->residual_entry_id, 'Second reopen should keep the existing residual entry reference.' );
    $final_completion = $counted_once_service->resolveOccurrence( 77, 8, 3600, false, 42 );
    $assert( ! is_wp_error( $final_completion ), 'Final completion with 60 minutes declared should resolve.' );
    $live_residuals = $counted_once_work_repository->liveResiduals();
    $assert( 1 === count( $live_residuals ), 'Final completion should leave exactly one live residual entry.' );
    $assert( isset( $live_residuals[0] ) && $first_residual_id === (int) $live_residuals[0]->id && 1800 === (int) $live_residuals[0]->duration_seconds, 'The one live residual should be the original 30 minute entry.' );
    $all_residuals = array_filter(
        $counted_once_work_repository->entries,
        static function ( $entry ) {
            return 'residual' === ( $entry->kind ?? '' );
        }
    );
    $assert( 1 === count( $all_residuals ), 'No second residual entry should have been created.' );

    $repair_work_repository = new TaskTimeResidualTestWorkRepository();
    $repair_work_repository->entries[701] = (object) array(
        'id'               => 701,
        'user_id'          => 8,
        'created_by'       => 8,
        'title'            => 'Other task time',
        'notes'            => null,
        'activity_type'    => null,
        'capacity'         => null,
        'work_date'        => '2026-09-01',
        'duration_seconds' => 1800,
        'kind'             => 'residual',
        'deleted_at'       => null,
        'allocations'      => array(
            (object) array(
                'occurrence_id'     => 77,
                'task_id_snapshot'  => 42,
                'seconds'           => 1800,
            ),
        ),
    );
    $repair_work_repository->entries[702] = (object) array(
        'id'               => 702,
        'user_id'          => 8,
        'created_by'       => 8,
        'title'            => 'Other task time',
        'notes'            => null,
        'activity_type'    => null,
        'capacity'         => null,
        'work_date'        => '2026-09-01',
        'duration_seconds' => 1800,
        'kind'             => 'residual',
        'deleted_at'       => null,
        'allocations'      => array(
            (object) array(
                'occurrence_id'     => 77,
                'task_id_snapshot'  => 42,
                'seconds'           => 1800,
            ),
        ),
    );
    foreach ( array( array( 703, 9, 1800 ), array( 704, 10, 1800 ), array( 705, 11, 1800 ), array( 706, 11, 1200 ) ) as $seed ) {
        list( $seed_id, $seed_user, $seed_duration ) = $seed;
        $repair_work_repository->entries[ $seed_id ] = (object) array(
            'id'               => $seed_id,
            'user_id'          => $seed_user,
            'created_by'       => $seed_user,
            'title'            => 'Other task time',
            'notes'            => null,
            'activity_type'    => null,
            'capacity'         => null,
            'work_date'        => '2026-09-01',
            'duration_seconds' => $seed_duration,
            'kind'             => 'residual',
            'deleted_at'       => null,
            'allocations'      => array(
                (object) array(
                    'occurrence_id'    => 77,
                    'task_id_snapshot' => 42,
                    'seconds'          => $seed_duration,
                ),
            ),
        );
    }
    $repair_time_repository = new TaskTimeReopenTestTimeRepository();
    $repair_time_repository->user_ids = array( 8, 9, 10, 11 );
    $repair_time_repository->latest_by_user = array(
        8 => (object) array(
            'state'                   => 'resolved',
            'declared_actual_seconds' => 3600,
            'residual_entry_id'       => 702,
        ),
        9 => (object) array(
            'state'                   => 'unresolved',
            'declared_actual_seconds' => null,
            'specific_seconds'        => 1800,
            'residual_entry_id'       => null,
        ),
        10 => (object) array(
            'state'                   => 'resolved',
            'declared_actual_seconds' => 3600,
            'specific_seconds'        => 1800,
            'residual_entry_id'       => null,
        ),
        11 => (object) array(
            'state'                   => 'unresolved',
            'declared_actual_seconds' => null,
            'specific_seconds'        => 1800,
            'residual_entry_id'       => null,
        ),
    );
    $repair_audit_repository = new TaskTimeReopenTestAuditRepository();
    $repair_service = new TaskTimeService(
        $repair_work_repository,
        $repair_time_repository,
        new TaskTimeReopenTestOccurrenceRepository(),
        $repair_audit_repository,
        new \Pandatask\Domain\Work\TimeReconciler(),
        new TaskTimeReopenTestWorkTypeService()
    );
    $repair_command = new \Pandatask\Infrastructure\Cli\RepairResidualTimeCommand( $repair_service );
    $cli_output = static function () {
        $output = implode( PHP_EOL, \WP_CLI::$lines );
        foreach ( \WP_CLI::$tables as $table ) {
            $output .= PHP_EOL . json_encode( $table['rows'] );
        }
        return $output;
    };

    \WP_CLI::$lines = array();
    \WP_CLI::$tables = array();
    $repair_command->__invoke( array(), array() );
    $assert( array() === $repair_work_repository->soft_deleted, 'Repair dry run should not delete any residual entry.' );
    $assert( 6 === count( $repair_work_repository->liveResiduals() ), 'Repair dry run should leave every residual entry live.' );
    $assert( 0 === count( $repair_audit_repository->records ), 'Repair dry run should not write audit records.' );
    $assert( 0 === count( $repair_time_repository->revisions ), 'Repair dry run should not insert any revision.' );
    $assert( false !== strpos( $cli_output(), '701' ), 'Repair dry run should list the duplicate residual entry for removal.' );
    $assert( false !== strpos( $cli_output(), '703' ), 'Repair dry run should list the single unresolved residual entry for relinking.' );
    $assert( false !== strpos( $cli_output(), '704' ), 'Repair dry run should list the leftover residual entry for removal.' );
    $assert( false !== strpos( $cli_output(), '705' ) && false !== strpos( $cli_output(), '706' ), 'Repair dry run should list both ambiguous residual entries for reporting.' );
    $assert( false === strpos( $cli_output(), '702' ), 'Repair dry run should not list the referenced residual entry.' );
    $assert( false !== strpos( $cli_output(), 'Action totals: remove 2, relink 1, report 2.' ), 'Repair dry run should print totals per action.' );

    $repair_command->__invoke( array(), array( 'apply' => true ) );
    $assert( array( 701, 704 ) === $repair_work_repository->soft_deleted, 'Repair apply should soft-delete the duplicate and leftover residual entries only.' );
    $assert( null !== $repair_work_repository->findById( 702 ), 'Repair apply should keep the referenced residual entry live.' );
    $assert( null !== $repair_work_repository->findById( 703 ), 'Repair apply should keep the relinked residual entry live.' );
    $assert( null !== $repair_work_repository->findById( 705 ) && null !== $repair_work_repository->findById( 706 ), 'Repair apply should leave reported residual entries live.' );
    $assert( null === $repair_work_repository->findById( 701 ) && null === $repair_work_repository->findById( 704 ), 'Repair apply should make removed residual entries no longer live.' );
    $assert( 3 === count( $repair_audit_repository->records ), 'Repair apply should write removal audits for both removed entries and one relink audit.' );
    $repair_audit = $repair_audit_repository->records[0] ?? array();
    $assert( 'work_entry' === ( $repair_audit['entity_type'] ?? '' ) && 701 === (int) ( $repair_audit['entity_id'] ?? 0 ) && 'residual_removed' === ( $repair_audit['action'] ?? '' ) && 0 === (int) ( $repair_audit['actor_id'] ?? -1 ), 'Repair removal audit should match the reconciler removal record with actor 0.' );
    $assert( isset( $repair_audit['before'] ) && 701 === (int) ( $repair_audit['before']->id ?? 0 ) && array_key_exists( 'after', $repair_audit ) && null === $repair_audit['after'], 'Repair removal audit should keep the removed entry as its before value.' );
    $repair_audit = $repair_audit_repository->records[2] ?? array();
    $assert( 'work_entry' === ( $repair_audit['entity_type'] ?? '' ) && 704 === (int) ( $repair_audit['entity_id'] ?? 0 ) && 'residual_removed' === ( $repair_audit['action'] ?? '' ) && 0 === (int) ( $repair_audit['actor_id'] ?? -1 ), 'Repair apply should audit the leftover removal with actor 0.' );
    $assert( 1 === count( $repair_time_repository->revisions ), 'Repair apply should insert exactly one relink revision.' );
    $relink_revision = $repair_time_repository->revisions[0] ?? array();
    $assert( 77 === (int) ( $relink_revision['occurrence_id'] ?? 0 ) && 9 === (int) ( $relink_revision['user_id'] ?? 0 ) && 'unresolved' === ( $relink_revision['state'] ?? '' ) && null === $relink_revision['declared_actual_seconds'] && 1800 === (int) ( $relink_revision['specific_seconds'] ?? 0 ) && 703 === (int) ( $relink_revision['residual_entry_id'] ?? 0 ) && 0 === (int) ( $relink_revision['resolved_by'] ?? -1 ), 'Relink revision should copy the latest revision with the residual linked and resolved_by 0.' );
    $repair_audit = $repair_audit_repository->records[1] ?? array();
    $assert( 'task_time_resolution' === ( $repair_audit['entity_type'] ?? '' ) && 'residual_relinked' === ( $repair_audit['action'] ?? '' ) && 0 === (int) ( $repair_audit['actor_id'] ?? -1 ), 'Relink audit should use the residual_relinked action with actor 0.' );
    $assert( isset( $repair_audit['before'] ) && 'unresolved' === ( $repair_audit['before']->state ?? '' ) && empty( $repair_audit['before']->residual_entry_id ) && 703 === (int) ( $repair_audit['after']['residual_entry_id'] ?? 0 ), 'Relink audit should record the previous latest revision and the new linked data.' );
    $assert( false !== strpos( $cli_output(), 'Action totals: removed 2, relinked 1, report 2.' ), 'Repair apply should print totals per action.' );

    \WP_CLI::$lines = array();
    \WP_CLI::$tables = array();
    $repair_command->__invoke( array(), array( 'apply' => true ) );
    $assert( array( 701, 704 ) === $repair_work_repository->soft_deleted, 'Second repair apply should not delete anything else.' );
    $assert( 3 === count( $repair_audit_repository->records ), 'Second repair apply should not write another audit record.' );
    $assert( 1 === count( $repair_time_repository->revisions ), 'Second repair apply should not insert another revision.' );
    $assert( false !== strpos( $cli_output(), 'Action totals: removed 0, relinked 0, report 2.' ), 'Second repair apply should have nothing left to remove or relink.' );
    $assert( false === strpos( $cli_output(), '701' ) && false === strpos( $cli_output(), '703' ) && false === strpos( $cli_output(), '704' ), 'Second repair apply should list no removed or relinked residual entries.' );

    $following_resolution = $repair_service->resolveOccurrence( 77, 9, 3600, false, 42 );
    $assert( ! is_wp_error( $following_resolution ), 'A following resolution should succeed after relinking.' );
    $assert( 6 === count( $repair_work_repository->entries ), 'A following resolution should reuse the relinked residual instead of creating another entry.' );
    $relinked_live = array_values(
        array_filter(
            $repair_work_repository->liveResiduals(),
            static function ( $entry ) {
                return 9 === (int) $entry->user_id;
            }
        )
    );
    $assert( 1 === count( $relinked_live ) && 703 === (int) $relinked_live[0]->id && 1800 === (int) $relinked_live[0]->duration_seconds, 'The relinked residual should be the one live residual for its group after re-resolution.' );
    $latest_after_resolve = $repair_time_repository->latest( 77, 9 );
    $assert( $latest_after_resolve && 'resolved' === $latest_after_resolve->state && 703 === (int) $latest_after_resolve->residual_entry_id, 'Re-resolution should reference the relinked residual entry.' );

	$shared_work_repository = new TaskTimeResidualTestWorkRepository();
	foreach ( array( 707 => array( 77, 78 ), 708 => array( 77 ) ) as $shared_id => $shared_occurrences ) {
		$shared_work_repository->entries[ $shared_id ] = (object) array(
			'id'               => $shared_id,
			'user_id'          => 12,
			'created_by'       => 12,
			'title'            => 'Other task time',
			'notes'            => null,
			'activity_type'    => null,
			'capacity'         => null,
			'work_date'        => '2026-09-01',
			'duration_seconds' => 1800,
			'kind'             => 'residual',
			'deleted_at'       => null,
			'allocations'      => array_map(
				static function ( $occurrence_id ) {
					return (object) array(
						'occurrence_id'    => $occurrence_id,
						'task_id_snapshot' => 42,
						'seconds'          => 900,
					);
				},
				$shared_occurrences
			),
		);
	}
	$shared_time_repository                     = new TaskTimeReopenTestTimeRepository();
	$shared_time_repository->user_ids           = array( 12 );
	$shared_time_repository->latest_by_user[12] = (object) array(
		'state'                   => 'resolved',
		'declared_actual_seconds' => 3600,
		'specific_seconds'        => 1800,
		'residual_entry_id'       => 708,
	);
	$shared_service = new TaskTimeService(
		$shared_work_repository,
		$shared_time_repository,
		new TaskTimeReopenTestOccurrenceRepository(),
		new TaskTimeReopenTestAuditRepository(),
		new \Pandatask\Domain\Work\TimeReconciler(),
		new TaskTimeReopenTestWorkTypeService()
	);
	$shared_result = $shared_service->repairUnreferencedResidualEntries( true );
	$assert( ! is_wp_error( $shared_result ), 'Repair should succeed when an entry is allocated to two occurrences.' );
	$assert( array() === $shared_work_repository->soft_deleted, 'Repair should never remove an entry allocated to more than one occurrence.' );
	$shared_rows = is_wp_error( $shared_result ) ? array() : $shared_result['candidates'];
	$assert( 1 === count( $shared_rows ) && 707 === $shared_rows[0]['entry_id'] && 'report' === $shared_rows[0]['action'], 'An entry allocated to two occurrences should be reported once.' );

    if ( ! empty( $failures ) ) {
        fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
        exit( 1 );
    }

    echo "Task-time reopen tests passed.\n";
}
