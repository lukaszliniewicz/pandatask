<?php

/**
 * Focused dependency projection checks for cached task response clones.
 *
 * Run with: php tests/task-dependency-refresh.php
 */

if ( ! function_exists( 'absint' ) ) {
    function absint( $value ) {
        return abs( (int) $value );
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

if ( ! class_exists( 'Pandatask\Infrastructure\Persistence\DatabaseContext' ) ) {
    eval(
        'namespace Pandatask\Infrastructure\Persistence; final class DatabaseContext {
            public static function getDbPrefix() { return "wp_"; }
        }'
    );
}

final class DependencyRefreshTestWpdb {
    public $relationship_rows = array();
    public $successor_rows = array();
    public $query_count = 0;

    public function get_results( $sql ) {
        $this->query_count++;
        if ( false !== strpos( (string) $sql, 'r.predecessor_id IN' ) ) {
            return $this->successor_rows;
        }
        return $this->relationship_rows;
    }
}

$GLOBALS['wpdb'] = new DependencyRefreshTestWpdb();
require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/TaskRepository.php';

$failures = array();
$assert = static function ( $condition, $message ) use ( &$failures ) {
    if ( ! $condition ) {
        $failures[] = $message;
    }
};

$repository = new \Pandatask\Infrastructure\Persistence\TaskRepository();
$canonical = (object) array(
    'id'                         => 101,
    'status'                     => 'pending',
    'archived'                   => 0,
    'predecessors'                => array( (object) array( 'id' => 999 ) ),
    'predecessor_ids'             => array( 999 ),
    'blocking_predecessor_count' => 9,
    'is_blocked'                  => true,
);
$task = clone $canonical;
$second_task = (object) array(
    'id'       => 102,
    'status'   => 'pending',
    'archived' => 0,
);
$GLOBALS['wpdb']->relationship_rows = array(
    (object) array(
        'task_id'  => 101,
        'id'       => 7,
        'name'     => 'Prerequisite',
        'status'   => 'pending',
        'archived' => 0,
    ),
    (object) array(
        'task_id'  => 102,
        'id'       => 8,
        'name'     => 'Second prerequisite',
        'status'   => 'done',
        'archived' => 0,
    ),
);
$GLOBALS['wpdb']->successor_rows = array(
    (object) array(
        'predecessor_id' => 101,
        'id'             => 55,
        'name'           => 'Waiting task',
        'status'         => 'pending',
        'archived'       => 0,
    ),
    (object) array(
        'predecessor_id' => 102,
        'id'             => 56,
        'name'           => 'Second waiting task',
        'status'         => 'done',
        'archived'       => 1,
    ),
);

$repository->refreshDependencies( array( $task, $second_task ) );
$assert( 2 === $GLOBALS['wpdb']->query_count, 'A task collection refresh must use one dependency query per direction.' );
$assert( array( 55 ) === $task->successor_ids && 'Waiting task' === $task->successors[0]->name && 'pending' === $task->successors[0]->status, 'Successors (tasks waiting on this one) must be refreshed from the reverse edges.' );
$assert( array( 56 ) === $second_task->successor_ids && 1 === $second_task->successors[0]->archived, 'Successors must expose current archived state.' );
$assert( array( 7 ) === $task->predecessor_ids, 'Dependency IDs must be refreshed from current edges.' );
$assert( 1 === $task->blocking_predecessor_count && true === $task->is_blocked, 'An active non-done predecessor must block an open successor.' );
$assert( true === $task->predecessors[0]->is_blocking && 0 === $task->predecessors[0]->archived, 'Predecessors must expose current archived and blocking state.' );
$assert( 0 === $second_task->blocking_predecessor_count && false === $second_task->is_blocked, 'Done predecessors must not block.' );
$assert( $canonical->predecessor_ids === array( 999 ) && 9 === $canonical->blocking_predecessor_count, 'Refreshing a clone must not mutate the canonical cached task.' );

$refresh = static function ( $repository, $task, $rows ) {
    $GLOBALS['wpdb']->relationship_rows = $rows;
    $GLOBALS['wpdb']->successor_rows = array();
    $query_count_before = $GLOBALS['wpdb']->query_count;
    $repository->refreshDependencies( array( $task ) );
    return 2 === $GLOBALS['wpdb']->query_count - $query_count_before;
};

$task->status = 'done';
$assert( $refresh( $repository, $task, $GLOBALS['wpdb']->relationship_rows ), 'Done successor refresh must use two dependency queries.' );
$assert( 0 === $task->blocking_predecessor_count && false === $task->is_blocked && false === $task->predecessors[0]->is_blocking, 'Done successors must report no blockers.' );

$task->status = 'pending';
$done_predecessor = (object) array( 'task_id' => 101, 'id' => 7, 'name' => 'Prerequisite', 'status' => 'done', 'archived' => 0 );
$assert( $refresh( $repository, $task, array( $done_predecessor ) ), 'Reopened successor refresh must use two dependency queries.' );
$assert( 0 === $task->blocking_predecessor_count && false === $task->is_blocked, 'Completed predecessors must not block a reopened successor.' );

$archived_predecessor = (object) array( 'task_id' => 101, 'id' => 7, 'name' => 'Prerequisite', 'status' => 'pending', 'archived' => 1 );
$assert( $refresh( $repository, $task, array( $archived_predecessor ) ), 'Archived predecessor refresh must use two dependency queries.' );
$assert( 0 === $task->blocking_predecessor_count && false === $task->is_blocked, 'Archived predecessors must not block.' );

$active_predecessor = clone $archived_predecessor;
$active_predecessor->archived = 0;
$assert( $refresh( $repository, $task, array( $active_predecessor ) ), 'Unarchived predecessor refresh must use two dependency queries.' );
$assert( 1 === $task->blocking_predecessor_count && true === $task->is_blocked, 'Unarchived non-done predecessors must block again.' );

$second_active_predecessor = (object) array( 'task_id' => 101, 'id' => 8, 'name' => 'Second prerequisite', 'status' => 'pending', 'archived' => 0 );
$assert( $refresh( $repository, $task, array( $active_predecessor, $second_active_predecessor ) ), 'Partial dependency resolution refresh must use two dependency queries.' );
$assert( 2 === $task->blocking_predecessor_count && true === $task->is_blocked, 'Two active predecessors must report two blockers.' );
$second_done = clone $second_active_predecessor;
$second_done->status = 'done';
$assert( $refresh( $repository, $task, array( $active_predecessor, $second_done ) ), 'Partial dependency completion refresh must use two dependency queries.' );
$assert( 1 === $task->blocking_predecessor_count && true === $task->is_blocked, 'One remaining active predecessor must report one blocker.' );
$first_done = clone $active_predecessor;
$first_done->status = 'done';
$assert( $refresh( $repository, $task, array( $first_done, $second_done ) ), 'Full dependency resolution refresh must use two dependency queries.' );
$assert( 0 === $task->blocking_predecessor_count && false === $task->is_blocked, 'Two completed predecessors must report zero blockers.' );

$assert( $refresh( $repository, $task, array() ), 'Removed edge refresh must use two dependency queries.' );
$assert( array() === $task->predecessors && array() === $task->predecessor_ids && 0 === $task->blocking_predecessor_count && false === $task->is_blocked, 'Removed dependency edges must clear the projection.' );
$assert( array() === $task->successors && array() === $task->successor_ids, 'Removed reverse edges must clear the successor projection.' );

$task->status = 'blocked';
$assert( $refresh( $repository, $task, array() ), 'Manual blocked status refresh must use two dependency queries.' );
$assert( false === $task->is_blocked, 'Manual blocked status without predecessors must not imply a dependency blocker.' );

$task->status = 'pending';
$task->archived = 1;
$assert( $refresh( $repository, $task, array( $active_predecessor ) ), 'Archived successor refresh must use two dependency queries.' );
$assert( 0 === $task->blocking_predecessor_count && false === $task->is_blocked, 'Archived successors must not report dependency blockers.' );

if ( ! empty( $failures ) ) {
    fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
    exit( 1 );
}

echo "Task dependency refresh tests passed.\n";
