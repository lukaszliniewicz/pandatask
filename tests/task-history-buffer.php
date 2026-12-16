<?php

/**
 * Buffered checklist aggregation for the task audit log (I-20).
 *
 * A burst of checklist saves by one person inside the buffer window must
 * become one history entry with the first "before" list, the last "after"
 * list, and a net summary. Different people keep separate entries.
 *
 * Run with: php tests/task-history-buffer.php
 */

namespace Pandatask\Infrastructure\Notifications {
    final class EmailNotifier {
        public static $calls = array();

        public static function send_aggregated_update_notification( $task_id, $recipient_user_ids, $actor_id, $log_changes, $aggregated_comment, $task ) {
            self::$calls[] = array( $task_id, $recipient_user_ids, $actor_id, $log_changes, $aggregated_comment );
        }
    }
}

namespace Pandatask\Infrastructure\Persistence {
    final class DatabaseContext {
        public static $events = array();

        public static function beginTransaction() {
            self::$events[] = 'begin';
            return true;
        }

        public static function commit() {
            self::$events[] = 'commit';
            return true;
        }

        public static function rollback() {
            self::$events[] = 'rollback';
            return true;
        }
    }
}

namespace {
    if ( ! function_exists( 'get_transient' ) ) {
        function get_transient( $key ) {
            unset( $key );
            return false;
        }
    }

    if ( ! function_exists( 'delete_transient' ) ) {
        function delete_transient( $key ) {
            unset( $key );
            return true;
        }
    }

    if ( ! function_exists( 'wp_list_pluck' ) ) {
        function wp_list_pluck( $list, $field ) {
            $result = array();
            foreach ( (array) $list as $item ) {
                $result[] = is_object( $item ) ? ( $item->{$field} ?? null ) : ( $item[ $field ] ?? null );
            }
            return $result;
        }
    }

    if ( ! function_exists( 'wp_json_encode' ) ) {
        function wp_json_encode( $value, $flags = 0 ) {
            return json_encode( $value, $flags );
        }
    }

    if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
        define( 'MINUTE_IN_SECONDS', 60 );
    }

    require_once dirname( __DIR__ ) . '/src/Application/Task/TaskHistoryBufferService.php';

    use Pandatask\Application\Task\TaskHistoryBufferService;

    $failures = array();
    $assert   = static function ( $condition, $message ) use ( &$failures ) {
        if ( ! $condition ) {
            $failures[] = $message;
        }
    };

    final class HistoryBufferHarnessRepository {
        public $rows_by_actor = array();
        public $deleted_ids   = array();

        public function findGroupForUpdate( $task_id, $actor_id ) {
            unset( $task_id );
            return $this->rows_by_actor[ (int) $actor_id ] ?? array();
        }

        public function deleteIds( $ids ) {
            $this->deleted_ids = array_merge( $this->deleted_ids, array_map( 'intval', (array) $ids ) );
            return true;
        }

        public function findDueGroups( $limit = 100 ) {
            unset( $limit );
            return array();
        }
    }

    final class HistoryBufferHarnessHistory {
        public $entries = array();

        public function addEntry( $task_id, $actor_id, $field, $old, $new, $comment ) {
            $this->entries[] = array( $task_id, $actor_id, $field, $old, $new, $comment );
            return true;
        }
    }

    final class HistoryBufferHarnessTasks {
        public $task;

        public function findById( $task_id ) {
            unset( $task_id );
            return $this->task;
        }
    }

    $item = static function ( $id, $text, $checked ) {
        return array( 'id' => $id, 'text' => $text, 'checked' => $checked );
    };

    $checklist_row = static function ( $id, $from_items, $to_items, $extra_changes = array() ) {
        $past    = gmdate( 'Y-m-d H:i:s', time() - 60 );
        $changes = array_merge(
            array(
                array(
                    'field' => 'checklist',
                    'from'  => json_encode( $from_items ),
                    'to'    => json_encode( $to_items ),
                ),
            ),
            $extra_changes
        );
        return (object) array(
            'id'             => $id,
            'changes'        => json_encode( $changes ),
            'change_comment' => '',
            'deliver_after'  => $past,
        );
    };

    $make_service = static function ( array $rows_by_actor ) {
        $repository        = new HistoryBufferHarnessRepository();
        $repository->rows_by_actor = $rows_by_actor;
        $history           = new HistoryBufferHarnessHistory();
        $tasks             = new HistoryBufferHarnessTasks();
        // No other participants: processing must not send email.
        $tasks->task = (object) array(
            'id'                  => 42,
            'creator_id'          => 7,
            'assigned_user_ids'   => array(),
            'supervisor_user_ids' => array(),
        );
        $service = new TaskHistoryBufferService( $repository, $history, $tasks );
        return array( $service, $history, $repository );
    };

    $l0 = array( $item( 'a', 'one', false ), $item( 'b', 'two', false ), $item( 'c', 'three', false ) );
    $l1 = array( $item( 'a', 'one', true ), $item( 'b', 'two', false ), $item( 'c', 'three', false ) );
    $l2 = array( $item( 'a', 'one', true ), $item( 'b', 'two', true ), $item( 'c', 'three', false ) );
    $l3 = array( $item( 'a', 'one', true ), $item( 'b', 'two', true ), $item( 'd', 'four', false ) );

    // A burst of three saves by one person becomes one entry (I-20).
    list( $service, $history ) = $make_service(
        array(
            7 => array(
                $checklist_row( 1, $l0, $l1 ),
                $checklist_row( 2, $l1, $l2 ),
                $checklist_row( 3, $l2, $l3 ),
            ),
        )
    );
    $assert( true === $service->process( 42, 7 ), 'Processing a due checklist burst should succeed.' );
    $assert( 1 === count( $history->entries ), 'A burst of checklist saves should become exactly one history entry.' );
    $entry = $history->entries[0] ?? array();
    $assert( 42 === $entry[0] && 7 === $entry[1] && 'task_updated_multiple' === $entry[2], 'The aggregated entry should be attributed to the ticking actor.' );
    $changes = json_decode( (string) ( $entry[4] ?? '' ), true );
    $assert( is_array( $changes ) && isset( $changes['checklist'] ), 'The aggregated entry should carry the checklist change.' );
    $assert( $l0 === json_decode( (string) ( $changes['checklist']['from'] ?? '' ), true ), 'The aggregated entry should keep the first before list.' );
    $assert( $l3 === json_decode( (string) ( $changes['checklist']['to'] ?? '' ), true ), 'The aggregated entry should keep the last after list.' );
    $assert(
        array( 'checked' => 2, 'unchecked' => 0, 'added' => 1, 'removed' => 1, 'edited' => 0 ) === ( $changes['checklist']['summary'] ?? null ),
        'The summary should count the net checked, added and removed items.'
    );

    // A burst that ends where it started records nothing.
    list( $service, $history ) = $make_service(
        array(
            7 => array(
                $checklist_row( 1, $l0, $l1 ),
                $checklist_row( 2, $l1, $l0 ),
            ),
        )
    );
    $assert( true === $service->process( 42, 7 ), 'Processing a net-zero burst should succeed.' );
    $assert( 0 === count( $history->entries ), 'A net-zero checklist burst should not record a history entry.' );

    // Each person's ticks stay theirs.
    list( $service, $history ) = $make_service(
        array(
            7 => array( $checklist_row( 1, $l0, $l1 ) ),
            8 => array( $checklist_row( 2, $l0, $l2 ) ),
        )
    );
    $service->process( 42, 7 );
    $service->process( 42, 8 );
    $assert( 2 === count( $history->entries ), 'Two actors ticking the same checklist should produce two entries.' );
    $first_changes  = json_decode( (string) ( $history->entries[0][4] ?? '' ), true );
    $second_changes = json_decode( (string) ( $history->entries[1][4] ?? '' ), true );
    $assert( 7 === ( $history->entries[0][1] ?? null ) && 1 === ( $first_changes['checklist']['summary']['checked'] ?? null ), 'The first actor entry should summarise only their ticks.' );
    $assert( 8 === ( $history->entries[1][1] ?? null ) && 2 === ( $second_changes['checklist']['summary']['checked'] ?? null ), 'The second actor entry should summarise only their ticks.' );
    $assert(
        0 === count( \Pandatask\Infrastructure\Notifications\EmailNotifier::$calls ),
        'Checklist-only bursts should record history without emailing any participant, even another actor participant (I-20 review).'
    );

    // Checklist changes aggregate alongside ordinary fields in one entry.
    list( $service, $history ) = $make_service(
        array(
            7 => array(
                $checklist_row( 1, $l0, $l1, array( array( 'field' => 'name', 'from' => 'Old name', 'to' => 'Middle name' ) ) ),
                (object) array(
                    'id'             => 2,
                    'changes'        => json_encode( array( array( 'field' => 'name', 'from' => 'Middle name', 'to' => 'New name' ) ) ),
                    'change_comment' => '',
                    'deliver_after'  => gmdate( 'Y-m-d H:i:s', time() - 60 ),
                ),
            ),
        )
    );
    $service->process( 42, 7 );
    $mixed = json_decode( (string) ( $history->entries[0][4] ?? '' ), true );
    $assert( 1 === count( $history->entries ), 'A mixed burst should still become one entry.' );
    $assert(
        isset( $mixed['checklist'], $mixed['name'] )
        && 'Old name' === ( $mixed['name']['from'] ?? null ) && 'New name' === ( $mixed['name']['to'] ?? null ),
        'Ordinary fields in the same burst should keep first-from and last-to aggregation.'
    );

    if ( ! empty( $failures ) ) {
        fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
        exit( 1 );
    }

    echo "Task history buffer tests passed.\n";
}
