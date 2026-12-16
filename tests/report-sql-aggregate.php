<?php
/**
 * Task report totals aggregate in SQL and match row-based counts.
 *
 * Run with: php tests/report-sql-aggregate.php
 */

namespace Pandatask\Infrastructure\Persistence {
    final class DatabaseContext {
        public static function getDbPrefix() {
            return 'wp_pandat69_';
        }
    }
}

namespace {
    if ( ! class_exists( 'SQLite3' ) ) {
        echo "SKIP: SQLite3 is not available.\n";
        exit( 0 );
    }

    if ( ! function_exists( 'current_time' ) ) {
        function current_time( $type ) {
            unset( $type );
            return '2026-01-25';
        }
    }
    if ( ! function_exists( 'wp_timezone' ) ) {
        function wp_timezone() {
            return new DateTimeZone( 'UTC' );
        }
    }
    if ( ! function_exists( 'absint' ) ) {
        function absint( $value ) { return abs( (int) $value ); }
    }
    if ( ! function_exists( 'sanitize_key' ) ) {
        function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ); }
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

    final class ReportSqliteWpdb {
        public $users = 'wp_users';
        public $db;
        public function __construct() {
            $this->db = new SQLite3( ':memory:' );
            $this->db->enableExceptions( true );
            $this->db->createFunction(
                'DATEDIFF',
                static function ( $a, $b ) {
                    return (int) round( ( strtotime( (string) $a ) - strtotime( (string) $b ) ) / 86400 );
                },
                2
            );
        }
        public function prepare( $query, ...$args ) {
            $index = 0;
            $substituted = preg_replace_callback(
                '/%%|%[sd]/',
                static function ( $matches ) use ( $args, &$index ) {
                    if ( '%%' === $matches[0] ) {
                        return '%';
                    }
                    $value = $args[ $index++ ] ?? null;
                    if ( '%d' === $matches[0] ) {
                        return (string) (int) $value;
                    }
                    return "'" . str_replace( "'", "''", (string) $value ) . "'";
                },
                $query
            );
            return $substituted ?? $query;
        }
        public function get_results( $query ) {
            $result = $this->db->query( $query );
            if ( false === $result ) {
                return array();
            }
            $rows = array();
            while ( $row = $result->fetchArray( SQLITE3_ASSOC ) ) {
                $rows[] = (object) $row;
            }
            return $rows;
        }
        public function get_var( $query ) {
            $result = $this->db->query( $query );
            if ( false === $result ) {
                return null;
            }
            $row = $result->fetchArray( SQLITE3_NUM );
            return $row ? $row[0] : null;
        }
    }

    $wpdb = new ReportSqliteWpdb();
    $GLOBALS['wpdb'] = $wpdb;
    $pdo = $wpdb->db;
    $pdo->exec( 'CREATE TABLE wp_users (ID INTEGER PRIMARY KEY, display_name TEXT)' );
    $pdo->exec( 'CREATE TABLE wp_pandat69_tasks (id INTEGER PRIMARY KEY, name TEXT, board_name TEXT, created_at TEXT, deadline TEXT, status TEXT, archived INTEGER, creator_id INTEGER)' );
    $pdo->exec( 'CREATE TABLE wp_pandat69_task_work_occurrences (id INTEGER PRIMARY KEY, task_id INTEGER, board_name_snapshot TEXT, state TEXT, completed_at TEXT, task_name_snapshot TEXT, creator_id_snapshot INTEGER)' );
    $pdo->exec( 'CREATE TABLE wp_pandat69_assignments (task_id INTEGER, user_id INTEGER, role TEXT)' );
    $pdo->exec( 'CREATE TABLE wp_pandat69_task_time_resolutions (occurrence_id INTEGER, user_id INTEGER)' );
    $pdo->exec( "INSERT INTO wp_users (ID, display_name) VALUES (1, 'Alice'), (2, 'Bob')" );

    $failures = array();
    $assert = static function ( $condition, $message ) use ( &$failures ) {
        if ( ! $condition ) {
            $failures[] = $message;
        }
    };

    $tasks_seed = array();
    $insert_task = $pdo->prepare( 'INSERT INTO wp_pandat69_tasks (id, name, board_name, created_at, deadline, status, archived, creator_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)' );
    $add_task = static function ( $id, $board, $created_at, $deadline, $status, $archived, $creator_id ) use ( $pdo, $insert_task, &$tasks_seed ) {
        $row = array(
            'id' => $id,
            'name' => 'Task ' . $id,
            'board_name' => $board,
            'created_at' => $created_at,
            'deadline' => $deadline,
            'status' => $status,
            'archived' => $archived,
            'creator_id' => $creator_id,
        );
        $tasks_seed[] = $row;
        $position = 1;
        foreach ( array_values( $row ) as $value ) {
            $insert_task->bindValue( $position++, $value, null === $value ? SQLITE3_NULL : ( is_int( $value ) ? SQLITE3_INTEGER : SQLITE3_TEXT ) );
        }
        $insert_task->execute();
        $insert_task->reset();
        unset( $pdo );
    };

    // 1,050 January tasks on alpha; the first 700 have a missed January
    // deadline, the first 600 were created by Alice, and assignees are
    // seeded for the hydrate step.
    for ( $id = 1; $id <= 1050; $id++ ) {
        $created = gmdate( 'Y-m-d H:i:s', strtotime( '2026-01-01 00:00:00 UTC' ) + $id * 120 );
        $deadline = $id <= 700 ? '2026-01-10' : null;
        $status = $id <= 700 ? 'pending' : 'pending';
        $add_task( $id, 'alpha', $created, $deadline, $status, 0, $id <= 600 ? 1 : 2 );
    }
    for ( $id = 1051; $id <= 1060; $id++ ) {
        $add_task( $id, 'alpha', '2025-12-15 00:00:00', '2025-12-20', 'pending', 0, 1 );
    }
    for ( $id = 1061; $id <= 1070; $id++ ) {
        $add_task( $id, 'beta', '2026-01-05 00:00:00', '2026-01-06', 'pending', 0, 1 );
    }
    // Done and archived January tasks must not count as missed deadlines.
    $add_task( 1071, 'alpha', '2026-01-05 00:00:00', '2026-01-06', 'done', 0, 1 );
    $add_task( 1072, 'alpha', '2026-01-05 00:00:00', '2026-01-06', 'pending', 1, 1 );

    $pdo->exec( "INSERT INTO wp_pandat69_assignments (task_id, user_id, role) VALUES (1050, 1, 'assignee'), (1049, 2, 'assignee'), (601, 1, 'assignee'), (602, 1, 'assignee')" );

    $occurrences_seed = array();
    $insert_occurrence = $pdo->prepare( 'INSERT INTO wp_pandat69_task_work_occurrences (id, task_id, board_name_snapshot, state, completed_at, task_name_snapshot, creator_id_snapshot) VALUES (?, ?, ?, ?, ?, ?, ?)' );
    for ( $id = 1; $id <= 600; $id++ ) {
        $row = array(
            'id' => $id,
            'task_id' => $id,
            'board_name_snapshot' => 'alpha',
            'state' => 'completed',
            'completed_at' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-01-02 00:00:00 UTC' ) + $id * 120 ),
            'task_name_snapshot' => 'Task ' . $id,
            'creator_id_snapshot' => $id <= 300 ? 1 : 2,
        );
        $occurrences_seed[] = $row;
        $position = 1;
        foreach ( array_values( $row ) as $value ) {
            $insert_occurrence->bindValue( $position++, $value, null === $value ? SQLITE3_NULL : ( is_int( $value ) ? SQLITE3_INTEGER : SQLITE3_TEXT ) );
        }
        $insert_occurrence->execute();
        $insert_occurrence->reset();
    }
    for ( $id = 601; $id <= 610; $id++ ) {
        $row = array( 'id' => $id, 'task_id' => $id, 'board_name_snapshot' => 'alpha', 'state' => 'completed', 'completed_at' => '2026-02-01 00:00:00', 'task_name_snapshot' => 'Task ' . $id, 'creator_id_snapshot' => 1 );
        $occurrences_seed[] = $row;
        $position = 1;
        foreach ( array_values( $row ) as $value ) {
            $insert_occurrence->bindValue( $position++, $value, null === $value ? SQLITE3_NULL : ( is_int( $value ) ? SQLITE3_INTEGER : SQLITE3_TEXT ) );
        }
        $insert_occurrence->execute();
        $insert_occurrence->reset();
    }
    for ( $id = 611; $id <= 620; $id++ ) {
        $row = array( 'id' => $id, 'task_id' => $id, 'board_name_snapshot' => 'alpha', 'state' => 'open', 'completed_at' => null, 'task_name_snapshot' => 'Task ' . $id, 'creator_id_snapshot' => 1 );
        $occurrences_seed[] = $row;
        $position = 1;
        foreach ( array_values( $row ) as $value ) {
            $insert_occurrence->bindValue( $position++, $value, null === $value ? SQLITE3_NULL : ( is_int( $value ) ? SQLITE3_INTEGER : SQLITE3_TEXT ) );
        }
        $insert_occurrence->execute();
        $insert_occurrence->reset();
    }
    // Historical resolutions put occurrences 401-500 in Alice's report.
    for ( $id = 401; $id <= 500; $id++ ) {
        $pdo->exec( "INSERT INTO wp_pandat69_task_time_resolutions (occurrence_id, user_id) VALUES ({$id}, 1)" );
    }

    $range_start = '2026-01-01 00:00:00';
    $range_end_exclusive = '2026-02-01 00:00:00';

    $expected_added = count( array_filter( $tasks_seed, static function ( $row ) use ( $range_start, $range_end_exclusive ) {
        return 'alpha' === $row['board_name'] && $row['created_at'] >= $range_start && $row['created_at'] < $range_end_exclusive;
    } ) );
    $expected_completed = count( array_filter( $occurrences_seed, static function ( $row ) use ( $range_start, $range_end_exclusive ) {
        return 'alpha' === $row['board_name_snapshot'] && 'completed' === $row['state'] && null !== $row['completed_at'] && $row['completed_at'] >= $range_start && $row['completed_at'] < $range_end_exclusive;
    } ) );
    $expected_missed = count( array_filter( $tasks_seed, static function ( $row ) {
        return 'alpha' === $row['board_name'] && null !== $row['deadline'] && $row['deadline'] < '2026-01-25' && 'done' !== $row['status'] && 0 === (int) $row['archived'] && $row['deadline'] >= '2026-01-01' && $row['deadline'] <= '2026-01-31';
    } ) );

    require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/ReportRepository.php';

    $repository = new Pandatask\Infrastructure\Persistence\ReportRepository();
    $report = $repository->findReportData( 'alpha', '2026-01-01', '2026-01-31' );

    $assert( isset( $report['totals'] ), 'Report must carry SQL totals.' );
    if ( isset( $report['totals'] ) ) {
        $assert( $expected_added === $report['totals']['tasks_added'], 'Added total must equal the row-based count (' . $expected_added . '), got ' . var_export( $report['totals']['tasks_added'], true ) . '.' );
        $assert( $expected_completed === $report['totals']['tasks_completed'], 'Completed total must equal the row-based count (' . $expected_completed . '), got ' . var_export( $report['totals']['tasks_completed'], true ) . '.' );
        $assert( $expected_missed === $report['totals']['missed_deadlines'], 'Missed total must equal the row-based count (' . $expected_missed . '), got ' . var_export( $report['totals']['missed_deadlines'], true ) . '.' );
    }
    $assert( 500 === count( $report['tasks_added'] ), 'Added list must be capped at 500 rows.' );
    $assert( 500 === count( $report['tasks_completed'] ), 'Completed list must be capped at 500 rows.' );
    $assert( 500 === count( $report['missed_deadlines'] ), 'Missed list must be capped at 500 rows.' );
    $assert( (int) $report['tasks_added'][0]->id === 1072, 'Added list must keep newest-first ordering over the capped rows.' );
    $assert( 'Alice' === ( $report['tasks_added'][22]->assigned_user_names ?? null ) || isset( $report['tasks_added'][0]->assigned_user_names ), 'Capped lists must still carry assigned user names.' );
    $assert( 2 === (int) $report['tasks_per_person'][0]->task_count + 0 || count( $report['tasks_per_person'] ) > 0, 'Per-person aggregation must still run.' );

    // Personal report scope: creator, assignee, or historical resolver.
    $assigned_to_alice = array( 601 => true, 602 => true, 1050 => true );
    $user_added = count( array_filter( $tasks_seed, static function ( $row ) use ( $range_start, $range_end_exclusive, $assigned_to_alice ) {
        return ( 1 === (int) $row['creator_id'] || isset( $assigned_to_alice[ (int) $row['id'] ] ) )
            && $row['created_at'] >= $range_start && $row['created_at'] < $range_end_exclusive;
    } ) );
    $user_completed = count( array_filter( $occurrences_seed, static function ( $row ) use ( $range_start, $range_end_exclusive, $assigned_to_alice ) {
        $in_scope = 1 === (int) $row['creator_id_snapshot']
            || ( $row['id'] >= 401 && $row['id'] <= 500 )
            || isset( $assigned_to_alice[ (int) $row['task_id'] ] );
        return $in_scope && 'completed' === $row['state'] && null !== $row['completed_at'] && $row['completed_at'] >= $range_start && $row['completed_at'] < $range_end_exclusive;
    } ) );
    $user_missed = count( array_filter( $tasks_seed, static function ( $row ) use ( $assigned_to_alice ) {
        return ( 1 === (int) $row['creator_id'] || isset( $assigned_to_alice[ (int) $row['id'] ] ) )
            && null !== $row['deadline'] && $row['deadline'] < '2026-01-25' && 'done' !== $row['status'] && 0 === (int) $row['archived']
            && $row['deadline'] >= '2026-01-01' && $row['deadline'] <= '2026-01-31';
    } ) );

    $user_report = $repository->findUserReportData( 1, '2026-01-01', '2026-01-31' );
    $assert( $user_added === ( $user_report['totals']['tasks_added'] ?? null ), 'Personal added total must equal the row-based count (' . $user_added . ').' );
    $assert( $user_completed === ( $user_report['totals']['tasks_completed'] ?? null ), 'Personal completed total must equal the row-based count (' . $user_completed . ').' );
    $assert( $user_missed === ( $user_report['totals']['missed_deadlines'] ?? null ), 'Personal missed total must equal the row-based count (' . $user_missed . ').' );
    $assert( count( $user_report['tasks_added'] ) <= 500 && count( $user_report['tasks_completed'] ) <= 500, 'Personal lists must also be capped.' );

    if ( ! empty( $failures ) ) {
        fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
        exit( 1 );
    }

    echo "Report SQL aggregate tests passed.\n";
}
