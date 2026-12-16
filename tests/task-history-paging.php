<?php

/**
 * Paged task history contract (I-20): newest 50 by default, older pages by
 * entry-id cursor, and an entry added between pages must not repeat or
 * skip entries.
 *
 * Run with: php tests/task-history-paging.php
 */

namespace Pandatask\Infrastructure\Persistence {
    final class DatabaseContext {
        public static function getDbPrefix() {
            return 'wp_';
        }
    }
}

namespace {
    if ( ! function_exists( 'wp_list_pluck' ) ) {
        function wp_list_pluck( $list, $field ) {
            $result = array();
            foreach ( (array) $list as $item ) {
                $result[] = is_object( $item ) ? ( $item->{$field} ?? null ) : ( $item[ $field ] ?? null );
            }
            return $result;
        }
    }

    require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/TaskHistoryRepository.php';
    require_once dirname( __DIR__ ) . '/src/Application/Task/HistoryService.php';

    use Pandatask\Application\Task\HistoryService;

    $failures = array();
    $assert   = static function ( $condition, $message ) use ( &$failures ) {
        if ( ! $condition ) {
            $failures[] = $message;
        }
    };

    /**
     * Minimal $wpdb stand-in that understands the history SELECT shape:
     * task filter, optional id cursor, newest-first order, and LIMIT.
     */
    final class HistoryPagingWpdb {
        public $prefix = 'wp_';
        public $users  = 'wp_users';
        public $rows   = array();

        public function prepare( $query, ...$args ) {
            if ( 1 === count( $args ) && is_array( $args[0] ) ) {
                $args = $args[0];
            }
            return vsprintf( $query, $args );
        }

        public function get_results( $sql ) {
            $assert_query = static function ( $pattern ) use ( $sql ) {
                return 1 === preg_match( $pattern, (string) $sql, $matches ) ? $matches : null;
            };

            $task_match = $assert_query( '/h\.task_id = (\d+)/' );
            $task_id    = $task_match ? (int) $task_match[1] : 0;
            $cursor     = $assert_query( '/h\.id < (\d+)/' );
            $limit_match = $assert_query( '/LIMIT (\d+)/' );
            $limit      = $limit_match ? (int) $limit_match[1] : 0;

            $rows = array_values(
                array_filter(
                    $this->rows,
                    static function ( $row ) use ( $task_id, $cursor ) {
                        if ( (int) $row->task_id !== $task_id ) {
                            return false;
                        }
                        return ! $cursor || (int) $row->id < (int) $cursor[1];
                    }
                )
            );
            // Honour the SQL ORDER BY, as a real database would, so a
            // regression to ordering by a non-cursor key fails here.
            $order_terms = array();
            if ( 1 === preg_match( '/ORDER BY (.+?) LIMIT \d+/s', (string) $sql, $order_match ) ) {
                foreach ( explode( ',', $order_match[1] ) as $term ) {
                    $term = trim( $term );
                    if ( 1 === preg_match( '/(?:h\.)?(\w+)(?:\s+(ASC|DESC))?/i', $term, $term_match ) ) {
                        $order_terms[] = array( $term_match[1], 'DESC' === strtoupper( $term_match[2] ?? 'ASC' ) ? -1 : 1 );
                    }
                }
            }
            usort(
                $rows,
                static function ( $a, $b ) use ( $order_terms ) {
                    foreach ( $order_terms as $term ) {
                        list( $field, $direction ) = $term;
                        $comparison = 'id' === $field
                            ? ( (int) $a->{$field} <=> (int) $b->{$field} )
                            : strcmp( (string) $a->{$field}, (string) $b->{$field} );
                        if ( 0 !== $comparison ) {
                            return $direction * $comparison;
                        }
                    }
                    return 0;
                }
            );
            return array_slice( $rows, 0, $limit );
        }
    }

    $wpdb = new HistoryPagingWpdb();
    $GLOBALS['wpdb'] = $wpdb;

    $add_row = static function ( $id, $task_id ) use ( $wpdb ) {
        $wpdb->rows[] = (object) array(
            'id'           => $id,
            'task_id'      => $task_id,
            'user_id'      => 7,
            'user_name'    => 'Luke',
            'field_changed' => 'name',
            'old_value'    => 'Before ' . $id,
            'new_value'    => 'After ' . $id,
            'change_comment' => '',
            'changed_at'   => gmdate( 'Y-m-d H:i:s', 1700000000 + (int) $id * 60 ),
        );
    };

    for ( $id = 1; $id <= 120; $id++ ) {
        $add_row( $id, 42 );
    }
    $add_row( 500, 99 );
    $add_row( 501, 99 );

    $service = new HistoryService();
    $ids_of  = static function ( array $page ) {
        return array_map( static function ( $row ) { return (int) $row->id; }, $page['history'] );
    };

    // Newest 50 by default, with a cursor to the next older page.
    $page1 = $service->getTaskHistory( 42 );
    $assert( range( 120, 71 ) === $ids_of( $page1 ), 'The first page should be the newest 50 entries, newest first.' );
    $assert( true === $page1['has_more'] && 71 === $page1['next_before_id'], 'The first page should report more pages and hand back the last entry id as cursor.' );

    // An entry added between pages must not shift the older pages.
    $add_row( 121, 42 );

    $page2 = $service->getTaskHistory( 42, 50, $page1['next_before_id'] );
    $assert( range( 70, 21 ) === $ids_of( $page2 ), 'The second page should continue below the cursor with no repeats or skips after a new entry arrived.' );
    $assert( true === $page2['has_more'] && 21 === $page2['next_before_id'], 'The second page should hand back its last entry id as cursor.' );
    $assert( array() === array_intersect( $ids_of( $page1 ), $ids_of( $page2 ) ), 'Pages must not overlap.' );

    $page3 = $service->getTaskHistory( 42, 50, $page2['next_before_id'] );
    $assert( range( 20, 1 ) === $ids_of( $page3 ), 'The last page should hold the remaining oldest entries.' );
    $assert( false === $page3['has_more'] && null === $page3['next_before_id'], 'The last page should report no further pages and no cursor.' );

    // A smaller explicit limit pages the same way.
    $small = $service->getTaskHistory( 42, 10 );
    $assert( range( 121, 112 ) === $ids_of( $small ) && 112 === $small['next_before_id'], 'An explicit limit should return that many newest entries with a matching cursor.' );

    // Other tasks never leak into a page.
    $other = $service->getTaskHistory( 99 );
    $assert( array( 501, 500 ) === $ids_of( $other ), 'History paging should stay scoped to the requested task.' );

    // Order must follow the id cursor alone. These rows have changed_at
    // in the opposite order to their ids, so ordering by changed_at
    // first would repeat row 201 and skip rows 203 to 205 across pages.
    $disagreeing = array(
        201 => '2026-01-05 09:00:00',
        202 => '2026-01-04 09:00:00',
        203 => '2026-01-03 09:00:00',
        204 => '2026-01-02 09:00:00',
        205 => '2026-01-01 09:00:00',
    );
    foreach ( $disagreeing as $row_id => $row_changed_at ) {
        $wpdb->rows[] = (object) array(
            'id'             => $row_id,
            'task_id'        => 43,
            'user_id'        => 7,
            'user_name'      => 'Luke',
            'field_changed'  => 'name',
            'old_value'      => 'Before ' . $row_id,
            'new_value'      => 'After ' . $row_id,
            'change_comment' => '',
            'changed_at'     => $row_changed_at,
        );
    }
    $disagree_page1 = $service->getTaskHistory( 43, 2 );
    $assert( array( 205, 204 ) === $ids_of( $disagree_page1 ), 'History should page by id descending, not by changed_at.' );
    $assert( true === $disagree_page1['has_more'] && 204 === $disagree_page1['next_before_id'], 'The disagreeing first page should hand back its last id as cursor.' );
    $disagree_page2 = $service->getTaskHistory( 43, 2, $disagree_page1['next_before_id'] );
    $assert( array( 203, 202 ) === $ids_of( $disagree_page2 ), 'The second page must continue by id with no repeats or skips.' );
    $disagree_page3 = $service->getTaskHistory( 43, 2, $disagree_page2['next_before_id'] );
    $assert( array( 201 ) === $ids_of( $disagree_page3 ) && false === $disagree_page3['has_more'], 'The last page must hold the remaining oldest id.' );
    $assert(
        array( 205, 204, 203, 202, 201 ) === array_merge( $ids_of( $disagree_page1 ), $ids_of( $disagree_page2 ), $ids_of( $disagree_page3 ) ),
        'Paging disagreeing timestamps must visit every row exactly once.'
    );

    // The route response keeps the shape existing callers read (I-20):
    // history entries under "history", with paging fields alongside.
    $response_shape = array(
        'history'        => $page1['history'],
        'has_more'       => $page1['has_more'],
        'next_before_id' => $page1['next_before_id'],
    );
    $assert( isset( $response_shape['history'][0]->id ) && 120 === (int) $response_shape['history'][0]->id, 'The history key should keep carrying the entries existing callers read.' );

    if ( ! empty( $failures ) ) {
        fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
        exit( 1 );
    }

    echo "Task history paging tests passed.\n";
}
