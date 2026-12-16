<?php
/**
 * Parent picker server search: per-board graph cache, bounded SQL search.
 *
 * Run with: php tests/potential-parents-search.php
 */

if ( ! function_exists( '__' ) ) {
    function __( $text, $domain = null ) { unset( $domain ); return $text; }
}
if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $key ) { return strtolower( preg_replace( '/[^a-z0-9_-]/', '', (string) $key ) ); }
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $text ) { return trim( strip_tags( (string) $text ) ); }
}
if ( ! function_exists( 'absint' ) ) {
    function absint( $value ) { return abs( (int) $value ); }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
    function get_current_user_id() { return 7; }
}
$GLOBALS['pandatask_parent_transients'] = array();
if ( ! function_exists( 'get_transient' ) ) {
    function get_transient( $key ) {
        return $GLOBALS['pandatask_parent_transients'][ $key ] ?? false;
    }
}
if ( ! function_exists( 'set_transient' ) ) {
    function set_transient( $key, $value, $expiration ) {
        unset( $expiration );
        $GLOBALS['pandatask_parent_transients'][ $key ] = $value;
        return true;
    }
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
    define( 'HOUR_IN_SECONDS', 3600 );
}

final class PotentialParentWpdb {
    public $prefix = 'wp_';
    public $users = 'wp_users';
    public $queries = array();
    public $last_args = array();
    public $rows = array();
    public function prepare( $query, ...$args ) {
        $this->queries[] = $query;
        $this->last_args = $args;
        $index = 0;
        $substituted = preg_replace_callback(
            '/%[sd]/',
            static function ( $matches ) use ( $args, &$index ) {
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
    public function esc_like( $value ) { return (string) $value; }
    public function get_results( $query ) {
        unset( $query );
        $args = $this->last_args;
        $board = (string) ( $args[0] ?? '' );
        $has_like = isset( $args[1] ) && is_string( $args[1] ) && 0 === strpos( (string) $args[1], '%' );
        $like = $has_like ? trim( (string) $args[1], '%' ) : '';
        $limit = $has_like ? (int) $args[2] : (int) $args[1];
        $offset = $has_like ? (int) $args[3] : (int) $args[2];
        $matched = array_values( array_filter( $this->rows, static function ( $row ) use ( $board, $like ) {
            return $row->board_name === $board && ( '' === $like || false !== stripos( $row->name, $like ) );
        } ) );
        usort( $matched, static function ( $a, $b ) {
            $by_name = strcmp( $a->name, $b->name );
            return 0 !== $by_name ? $by_name : ( (int) $a->id <=> (int) $b->id );
        } );
        return array_slice( $matched, $offset, $limit );
    }
    public function get_row( $query ) {
        unset( $query );
        $id = (int) ( $this->last_args[0] ?? 0 );
        foreach ( $this->rows as $row ) {
            if ( (int) $row->id === $id ) {
                return $row;
            }
        }
        return null;
    }
    public function get_var( $query ) { unset( $query ); return 0; }
}
$GLOBALS['wpdb'] = new PotentialParentWpdb();

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/TaskRepository.php';
require_once dirname( __DIR__ ) . '/src/Application/Task/TaskService.php';

use Pandatask\Application\Task\TaskService;
use Pandatask\Infrastructure\Persistence\TaskRepository;

$failures = array();
$assert = static function ( $condition, $message ) use ( &$failures ) {
    if ( ! $condition ) {
        $failures[] = $message;
    }
};

// Repository: chunked SQL search keeps filling the requested limit after
// excluded descendants, and the selected task is prepended when eligible.
$repository = new TaskRepository();
$seed = array();
for ( $id = 1; $id <= 60; $id++ ) {
    $seed[] = (object) array(
        'id' => $id,
        'name' => sprintf( 'Task %02d', $id ),
        'status' => 'pending',
        'parent_task_id' => $id <= 2 ? 1 : ( 2 === $id ? 1 : 0 ),
        'board_name' => 'alpha',
        'archived' => 0,
    );
}
$GLOBALS['wpdb']->rows = $seed;
$excluded = range( 1, 25 );
$found = $repository->searchPotentialParentTasks( 'alpha', 'task', $excluded, 20, 30 );
$found_ids = array_map( static function ( $row ) { return (int) $row->id; }, $found );
$assert( range( 26, 45 ) === $found_ids, 'Search must skip excluded descendants and fill the limit from later chunks.' );
$assert( false !== strpos( implode( ' ', $GLOBALS['wpdb']->queries ), 'name LIKE %s' ), 'Search must filter by name in SQL.' );
$assert( false !== strpos( implode( ' ', $GLOBALS['wpdb']->queries ), 'ORDER BY name ASC, id ASC LIMIT %d OFFSET %d' ), 'Search must page in name order with a bounded chunk.' );

$GLOBALS['wpdb']->queries = array();
$with_selected = $repository->searchPotentialParentTasks( 'alpha', 'task 50', array(), 20, 50 );
$with_ids = array_map( static function ( $row ) { return (int) $row->id; }, $with_selected );
$assert( array( 50 ) === $with_ids, 'Search must return only matching eligible parents.' );

// Service: the parent graph is cached once per board, not per edited task,
// and each search forwards its own excluded descendants.
$service_repository = new class {
    public $graph_calls = 0;
    public $search_calls = array();
    public function findParentGraphForBoard( $board_name ) {
        $this->graph_calls++;
        unset( $board_name );
        return array(
            1 => array( 2, 3 ),
            2 => array( 4 ),
            10 => array( 11 ),
        );
    }
    public function excludedDescendantIds( $current_task_id, $graph = array() ) {
        $excluded = array( (int) $current_task_id => true );
        $queue = array( (int) $current_task_id );
        for ( $index = 0; $index < count( $queue ); $index++ ) {
            foreach ( $graph[ $queue[ $index ] ] ?? array() as $child_id ) {
                $child_id = (int) $child_id;
                if ( ! isset( $excluded[ $child_id ] ) ) {
                    $excluded[ $child_id ] = true;
                    $queue[] = $child_id;
                }
            }
        }
        return array_map( 'intval', array_keys( $excluded ) );
    }
    public function searchPotentialParentTasks( $board_name, $search = '', $excluded_task_ids = array(), $limit = 0, $include_task_id = 0 ) {
        $this->search_calls[] = func_get_args();
        unset( $board_name, $include_task_id );
        return array( (object) array( 'id' => 99, 'name' => 'Candidate', 'search' => $search, 'limit' => $limit, 'excluded' => $excluded_task_ids ) );
    }
};

$board_service = new class {
    public function getBoardDisplayName( $board_name ) { return (string) $board_name; }
};
$status_service = new class {
    public function getStatuses( $board_name ) { unset( $board_name ); return array(); }
};
$service = new TaskService( $service_repository, $board_service, new stdClass(), new stdClass(), new stdClass(), new stdClass(), $status_service );
$GLOBALS['pandatask_parent_transients'] = array();

$first = $service->getPotentialParentTasks( 'alpha', 1, 'alp', 20, 0 );
$second = $service->getPotentialParentTasks( 'alpha', 10, 'alp', 20, 0 );

$assert( 1 === $service_repository->graph_calls, 'The parent graph must be fetched once per board and then served from cache.' );
$assert( 2 === count( $service_repository->search_calls ), 'Each picker search must still run on the server.' );
if ( 2 === count( $service_repository->search_calls ) ) {
    $excluded_first = $service_repository->search_calls[0][2];
    $excluded_second = $service_repository->search_calls[1][2];
    sort( $excluded_first );
    sort( $excluded_second );
    $assert( array( 1, 2, 3, 4 ) === $excluded_first, 'The first search must exclude the edited task and its descendants.' );
    $assert( array( 10, 11 ) === $excluded_second, 'The second search must exclude its own edited task and descendants.' );
    $assert( 'alp' === $service_repository->search_calls[0][1] && 20 === $service_repository->search_calls[0][3], 'Search terms and limits must be forwarded to the repository.' );
}
$assert( 'Candidate' === $first[0]->name && 'Candidate' === $second[0]->name, 'Search results must pass through the service.' );

if ( ! empty( $failures ) ) {
    fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
    exit( 1 );
}

echo "Potential parent search tests passed.\n";
