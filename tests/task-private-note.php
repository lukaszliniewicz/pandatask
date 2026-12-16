<?php

/**
 * Focused task-private-note policy, service, and REST contract checks.
 *
 * Run with: php tests/task-private-note.php
 */

namespace Pandatask\Infrastructure\Persistence {
    final class DatabaseContext {
        public static $events = array();
        public static $begin_result = true;
        public static $commit_result = true;

        public static function beginTransaction() {
            self::$events[] = 'begin';
            return self::$begin_result;
        }

        public static function commit() {
            self::$events[] = 'commit';
            return self::$commit_result;
        }

        public static function rollback() {
            self::$events[] = 'rollback';
            return true;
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

    if ( ! function_exists( 'get_current_user_id' ) ) {
        function get_current_user_id() {
            return 3;
        }
    }

    if ( ! function_exists( 'wp_kses_allowed_html' ) ) {
        function wp_kses_allowed_html( $context ) {
            unset( $context );
            return array( 'p' => array(), 'strong' => array(), 'em' => array(), 'br' => array() );
        }
    }

    if ( ! function_exists( 'wp_kses' ) ) {
        function wp_kses( $value, $allowed ) {
            unset( $allowed );
            $value = preg_replace( '#<script\b[^>]*>.*?</script>#is', '', (string) $value );
            $value = preg_replace( '/\s+on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', (string) $value );
            return strip_tags( (string) $value, '<p><strong><em><br>' );
        }
    }

    if ( ! function_exists( 'wpautop' ) ) {
        function wpautop( $value ) {
            return '<p>' . (string) $value . '</p>';
        }
    }

    if ( ! class_exists( 'WP_Error' ) ) {
        class WP_Error {
            private $code;
            private $message;
            private $data;

            public function __construct( $code, $message, $data = array() ) {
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

    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskDescriptionService.php';
    require_once dirname( __DIR__ ) . '/src/Application/Security/TaskPrivateNoteAccessPolicy.php';
    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskPrivateNoteService.php';

    use Pandatask\Application\Security\TaskPrivateNoteAccessPolicy;
    use Pandatask\Application\Task\TaskPrivateNoteService;
    use Pandatask\Infrastructure\Persistence\DatabaseContext;

    $failures = array();
    $assert = static function ( $condition, $message ) use ( &$failures ) {
        if ( ! $condition ) {
            $failures[] = $message;
        }
    };

    final class PrivateNoteHarnessTaskRepository {
        public $tasks;

        public function findAccessRecordById( $task_id ) {
            return $this->tasks[ (int) $task_id ] ?? null;
        }
    }

    final class PrivateNoteHarnessTaskService {
        public $tasks;

        public function getTaskForAuthorization( $task_id ) {
            return $this->tasks[ (int) $task_id ] ?? null;
        }
    }

    final class PrivateNoteHarnessTaskAccessPolicy {
        public $readers = array();

        public function canReadTask( $task_id, $actor_id ) {
            return in_array( (int) $actor_id, $this->readers[ (int) $task_id ] ?? array(), true );
        }
    }

    final class PrivateNoteHarnessRepository {
        public $notes = array();
        public $audits = array();
        public $audit_result = true;
        private $before_update;

        public function findNoteByTaskId( $task_id ) {
            return $this->notes[ (int) $task_id ] ?? null;
        }

        public function insertNote( $task_id, $owner_user_id, $content, $share_with_assignees, $share_with_supervisors, $version, $created_at = null, $updated_at = null ) {
            $this->notes[ (int) $task_id ] = (object) array(
                'task_id' => (int) $task_id,
                'owner_user_id' => (int) $owner_user_id,
                'content' => $content,
                'share_with_assignees' => (bool) $share_with_assignees,
                'share_with_supervisors' => (bool) $share_with_supervisors,
                'version' => (int) $version,
                'created_at' => $created_at,
                'updated_at' => $updated_at,
            );
            return true;
        }

        public function updateNote( $task_id, $content, $share_with_assignees, $share_with_supervisors, $version, $updated_at = null ) {
            $note = $this->notes[ (int) $task_id ];
            $this->before_update = clone $note;
            $note->content = $content;
            $note->share_with_assignees = (bool) $share_with_assignees;
            $note->share_with_supervisors = (bool) $share_with_supervisors;
            $note->version = (int) $version;
            $note->updated_at = $updated_at;
            return true;
        }

        public function insertAudit( ...$values ) {
            if ( ! $this->audit_result ) {
                if ( $this->before_update ) {
                    $this->notes[ (int) $values[0] ] = $this->before_update;
                }
                return false;
            }
            $this->audits[] = $values;
            return true;
        }

        public function findAuditByTaskId( $task_id, $limit = 50 ) {
            unset( $task_id, $limit );
            return array_map( static function ( $values ) {
                return (object) array(
                    'actor_id' => $values[1],
                    'version' => $values[2],
                    'event' => $values[3],
                    'content_changed' => $values[4],
                    'old_share_with_assignees' => $values[5],
                    'new_share_with_assignees' => $values[6],
                    'old_share_with_supervisors' => $values[7],
                    'new_share_with_supervisors' => $values[8],
                    'changed_at' => $values[9],
                );
            }, $this->audits );
        }
    }

    final class PrivateNoteHarnessCommands {
        public $events = array();

        public function lockTaskForUpdate( $task_id ) {
            $this->events[] = 'lock:' . (int) $task_id;
            return (int) $task_id;
        }
    }

    $task = (object) array(
        'id' => 41,
        'creator_id' => 3,
        'assigned_user_ids' => array( 4 ),
        'supervisor_user_ids' => array( 5 ),
    );
    $task_repository = new PrivateNoteHarnessTaskRepository();
    $task_repository->tasks = array( 41 => $task );
    $task_service = new PrivateNoteHarnessTaskService();
    $task_service->tasks = $task_repository->tasks;
    $task_policy = new PrivateNoteHarnessTaskAccessPolicy();
    $task_policy->readers = array( 41 => array( 3, 4, 5, 6, 7 ) );
    $note_repository = new PrivateNoteHarnessRepository();
    $note_policy = new TaskPrivateNoteAccessPolicy( $task_policy, $task_service, $task_repository );
    $commands = new PrivateNoteHarnessCommands();
    $service = new TaskPrivateNoteService( $note_repository, $note_policy, $commands );

    $assert( true === $service->checkReadPermission( 41, 3 ), 'REST creator read permission must remain true after no-store wrapping.' );
    $assert( true === $service->checkUpdatePermission( 41, 3 ), 'REST creator update permission must remain true after no-store wrapping.' );
    $assert( is_wp_error( $service->checkReadPermission( 41, 6 ) ), 'REST unrelated readers must remain forbidden.' );
    $virtual = $service->getNote( 41, 3 );
    $assert( ! is_wp_error( $virtual ) && 0 === $virtual['private_note']['version'], 'Creator should receive a virtual version-zero note.' );
    $assert( true === $virtual['can_edit'] && '' === $virtual['private_note']['content'], 'Creator should be able to edit an empty note.' );

    $updated = $service->updateNote(
        41,
        array(
            'content' => '<p>Private <strong>text</strong></p><script>alert(1)</script>',
            'share_with_assignees' => true,
            'share_with_supervisors' => false,
            'expected_version' => 0,
        ),
        3
    );
    $assert( ! is_wp_error( $updated ) && 1 === $updated['private_note']['version'], 'Creator update should advance version one from the virtual version.' );
    $assert( false === strpos( $updated['private_note']['content'], '<script' ), 'Stored private-note HTML must be sanitized.' );
    $assert( 1 === count( $note_repository->audits ) && 'created' === $note_repository->audits[0][3], 'Initial note write should create metadata-only audit.' );
    $assert( false === strpos( serialize( $note_repository->audits ), 'Private' ), 'Audit rows must never contain note bodies.' );

    $assignee = $service->getNote( 41, 4 );
    $assert( ! is_wp_error( $assignee ) && false === $assignee['can_edit'], 'Shared assignees should read but never edit.' );
    $assert( is_wp_error( $service->getNote( 41, 5 ) ), 'Supervisors should be denied when their audience flag is disabled.' );
    $assert( is_wp_error( $service->getNote( 41, 6 ) ), 'Ordinary board readers must not receive private notes.' );
    $assert( is_wp_error( $service->getNote( 41, 7 ) ), 'Admin/editor capability alone must not grant note access.' );
    $assert( 'pandatask_private_note_forbidden' === $service->getNote( 41, 8 )->get_error_code(), 'Removed roles must receive the uniform forbidden error.' );

    $conflict = $service->updateNote(
        41,
        array( 'content' => 'new', 'share_with_assignees' => true, 'share_with_supervisors' => true, 'expected_version' => 0 ),
        3
    );
    $assert( is_wp_error( $conflict ) && 'pandatask_private_note_conflict' === $conflict->get_error_code(), 'Stale expected versions must conflict.' );
    $assert( 1 === (int) $conflict->get_error_data()['version'] && false === strpos( serialize( $conflict->get_error_data() ), 'Private' ), 'Conflicts should expose only version/status metadata.' );

    $second = $service->updateNote(
        41,
        array( 'content' => 'new', 'share_with_assignees' => true, 'share_with_supervisors' => true, 'expected_version' => 1 ),
        3
    );
    $assert( ! is_wp_error( $second ) && 2 === $second['private_note']['version'], 'A valid compare-and-set update should advance the version.' );
    $assert( ! is_wp_error( $service->getNote( 41, 5 ) ), 'Supervisors should read after their audience flag is enabled.' );

    $note_repository->audit_result = false;
    $rolled_back = $service->updateNote(
        41,
        array( 'content' => 'must rollback', 'share_with_assignees' => true, 'share_with_supervisors' => true, 'expected_version' => 2 ),
        3
    );
    $assert( is_wp_error( $rolled_back ) && 500 === (int) $rolled_back->get_error_data()['status'], 'Audit failure should roll back the note write.' );
    $assert( 'new' === $note_repository->notes[41]->content && in_array( 'rollback', DatabaseContext::$events, true ), 'Rollback must retain the previous note.' );

    $null_creator_task = (object) array( 'id' => 42, 'creator_id' => null, 'assigned_user_ids' => array( 3 ), 'supervisor_user_ids' => array() );
    $task_repository->tasks[42] = $null_creator_task;
    $task_service->tasks[42] = $null_creator_task;
    $assert( 'pandatask_private_note_forbidden' === $service->getNote( 42, 3 )->get_error_code(), 'Null-creator tasks must disable private notes.' );
    $assert( $commands->events[0] === 'lock:41', 'Note writes must lock the task before persistence.' );

    $invalid_cases = array(
        array( 'content' => array(), 'share_with_assignees' => false, 'share_with_supervisors' => false, 'expected_version' => 2 ),
        array( 'content' => 'x', 'share_with_assignees' => 'true', 'share_with_supervisors' => false, 'expected_version' => 2 ),
        array( 'content' => 'x', 'share_with_assignees' => false, 'share_with_supervisors' => false, 'expected_version' => '2' ),
        array( 'content' => 'x', 'share_with_assignees' => false, 'share_with_supervisors' => false, 'expected_version' => 2, 'extra' => true ),
        array( 'content' => str_repeat( 'ą', 100001 ), 'share_with_assignees' => false, 'share_with_supervisors' => false, 'expected_version' => 2 ),
    );
    foreach ( $invalid_cases as $invalid ) {
        $assert( is_wp_error( $service->updateNote( 41, $invalid, 3 ) ), 'Private-note input validation must reject malformed payloads.' );
    }

    $route_source = file_get_contents( dirname( __DIR__ ) . '/src/Http/Rest/V1/TaskPrivateNoteRouteRegistrar.php' );
    $idempotency_source = file_get_contents( dirname( __DIR__ ) . '/src/Http/Rest/V1/IdempotencyMiddleware.php' );
    $assert( false !== strpos( $route_source, '/tasks/(?P<id>\\d+)/private-note' ), 'REST route path must match the exact private-note endpoint.' );
    $assert( false !== strpos( $route_source, "array( 'POST', 'PATCH' )" ), 'REST route must expose only POST and PATCH writes.' );
    $assert( false !== strpos( $route_source, 'rest_post_dispatch' ) && false !== strpos( $route_source, 'private, no-store' ), 'REST route must apply no-store to final responses.' );
    $assert( false !== strpos( $idempotency_source, "tasks/\\d+/private-note$#i" ), 'Generic idempotency must exclude private-note writes.' );

    $assert( false !== strpos( $route_source, "private-note$#i" ), 'No-store matching must cover case-insensitive WordPress route dispatch.' );

    if ( ! empty( $failures ) ) {
        fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
        exit( 1 );
    }

    fwrite( STDOUT, "Task private-note tests passed.\n" );
}
