<?php
/**
 * Cursor paging contract for the task collection route and repository.
 *
 * Run with: php tests/task-collection-cursor.php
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
if ( ! function_exists( 'rest_sanitize_boolean' ) ) {
    function rest_sanitize_boolean( $value ) { return filter_var( $value, FILTER_VALIDATE_BOOLEAN ); }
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
if ( ! function_exists( 'wp_kses_allowed_html' ) ) {
    function wp_kses_allowed_html( $context ) { unset( $context ); return array(); }
}
if ( ! function_exists( 'wp_kses' ) ) {
    function wp_kses( $string, $allowed_html ) { unset( $allowed_html ); return (string) $string; }
}
if ( ! function_exists( 'wpautop' ) ) {
    function wpautop( $text ) { return '<p>' . (string) $text . '</p>'; }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
    function get_current_user_id() { return 7; }
}
if ( ! function_exists( 'get_transient' ) ) {
    function get_transient( $key ) { unset( $key ); return false; }
}
if ( ! function_exists( 'set_transient' ) ) {
    function set_transient( $key, $value, $expiration ) { unset( $key, $value, $expiration ); return true; }
}
if ( ! function_exists( 'trailingslashit' ) ) {
    function trailingslashit( $value ) { return rtrim( (string) $value, '/' ) . '/'; }
}
if ( ! function_exists( 'add_query_arg' ) ) {
    function add_query_arg( $key, $value, $url ) { unset( $key, $value ); return (string) $url; }
}
if ( ! function_exists( 'get_permalink' ) ) {
    function get_permalink( $post_id ) { return 'https://example.test/board/' . (int) $post_id . '/'; }
}
if ( ! function_exists( 'wp_date' ) ) {
    function wp_date( $format ) { return gmdate( $format ); }
}
if ( ! function_exists( 'current_user_can' ) ) {
    function current_user_can( $capability ) { unset( $capability ); return false; }
}
if ( ! function_exists( 'is_user_logged_in' ) ) {
    function is_user_logged_in() { return true; }
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
    define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        private $code;
        private $message;
        private $data;
        public function __construct( $code = '', $message = '', $data = array() ) {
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
if ( ! class_exists( 'WP_REST_Response' ) ) {
    class WP_REST_Response {
        private $data;
        private $status;
        public function __construct( $data = null, $status = 200 ) { $this->data = $data; $this->status = $status; }
        public function get_data() { return $this->data; }
        public function get_status() { return $this->status; }
    }
}

final class TaskCursorCapturingWpdb {
    public $prefix = 'wp_';
    public $users = 'wp_users';
    public $queries = array();
    public function prepare( $query, ...$args ) {
        $this->queries[] = array( 'sql' => $query, 'args' => $args );
        return $query;
    }
    public function esc_like( $value ) { return (string) $value; }
    public function get_results( $query ) {
        $this->queries[] = array( 'sql' => $query, 'args' => array() );
        return array();
    }
    public function get_var( $query ) { unset( $query ); return 0; }
    public function get_row( $query ) { unset( $query ); return null; }
    public function lastQuery() {
        $last = end( $this->queries );
        return $last ? $last['sql'] : '';
    }
}
$GLOBALS['wpdb'] = new TaskCursorCapturingWpdb();

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/src/Http/Rest/V1/Support/RequestHelper.php';
require_once dirname( __DIR__ ) . '/src/Http/Rest/V1/TaskRouteHandler.php';

use Pandatask\Http\Rest\V1\TaskRouteHandler;
use Pandatask\Infrastructure\Persistence\TaskRepository;

$failures = array();
$assert = static function ( $condition, $message ) use ( &$failures ) {
    if ( ! $condition ) {
        $failures[] = $message;
    }
};

$make_tasks = static function ( $count ) {
    $tasks = array();
    for ( $id = 1; $id <= $count; $id++ ) {
        $tasks[] = (object) array(
            'id' => $id,
            'board_name' => 'alpha',
            'name' => 'Task ' . $id,
            'description' => '',
            'status' => 'pending',
            'priority' => 5,
            'deadline' => null,
            'start_date' => null,
            'created_at' => gmdate( 'Y-m-d H:i:s', strtotime( '2026-01-01 00:00:00 UTC' ) + ( $count - $id ) * 60 ),
            'archived' => 0,
        );
    }
    return $tasks;
};

$service = new class( $make_tasks( 1050 ) ) {
    public $tasks;
    public $calls = array();
    public function __construct( $tasks ) { $this->tasks = $tasks; }
    public function getTasks( ...$arguments ) {
        $this->calls[] = $arguments;
        $limit = (int) $arguments[13];
        $offset = (int) $arguments[14];
        $cursor = $arguments[17] ?? null;
        $overlap = $arguments[18] ?? null;
        $rows = $this->tasks;
        usort( $rows, static function ( $a, $b ) {
            $by_date = strcmp( $b->created_at, $a->created_at );
            return 0 !== $by_date ? $by_date : ( $b->id <=> $a->id );
        } );
        if ( is_array( $overlap ) ) {
            $rows = array_values( array_filter( $rows, static function ( $row ) use ( $overlap ) {
                $start = $row->start_date ?: $row->deadline;
                $end = $row->deadline ?: $row->start_date;
                return $start && $end && $start <= $overlap['to'] && $end >= $overlap['from'];
            } ) );
        }
        if ( is_array( $cursor ) ) {
            $key = (string) $cursor['k'][0];
            $cursor_id = (int) $cursor['id'];
            $rows = array_values( array_filter( $rows, static function ( $row ) use ( $key, $cursor_id ) {
                return $row->created_at < $key || ( $row->created_at === $key && (int) $row->id < $cursor_id );
            } ) );
        } else {
            $rows = array_slice( $rows, $offset );
        }
        return array_slice( $rows, 0, $limit );
    }
};

$request_class = new class implements ArrayAccess {
    private $params;
    public function __construct( $params = array() ) { $this->params = $params; }
    public function setParams( $params ) { $this->params = $params; }
    public function get_params() { return $this->params; }
    public function get_param( $key ) { return $this->params[ $key ] ?? null; }
    public function offsetExists( $offset ) { return isset( $this->params[ $offset ] ) || 'board_name' === $offset; }
    public function offsetGet( $offset ) { return 'board_name' === $offset ? 'alpha' : ( $this->params[ $offset ] ?? null ); }
    public function offsetSet( $offset, $value ) { $this->params[ $offset ] = $value; }
    public function offsetUnset( $offset ) { unset( $this->params[ $offset ] ); }
};

$handler = new TaskRouteHandler( $service, new stdClass(), new stdClass(), new stdClass(), new stdClass(), new stdClass(), new stdClass() );

$all_ids = array();
$cursor = null;
$pages = 0;
for ( $page = 0; $page < 5; $page++ ) {
    $params = array( 'limit' => 500, 'sort' => 'created_at_desc', 'status_filter' => '' );
    if ( null !== $cursor ) {
        $params['cursor'] = $cursor;
    }
    $request_class->setParams( $params );
    $response = $handler->get_tasks( $request_class );
    $assert( $response instanceof WP_REST_Response, 'Cursor page ' . $page . ' must return a REST response.' );
    if ( ! $response instanceof WP_REST_Response ) {
        break;
    }
    $payload = $response->get_data();
    $pages++;
    foreach ( $payload['tasks'] as $task ) {
        $all_ids[] = (int) $task->id;
    }
    if ( 0 === $page ) {
        $assert( is_string( $payload['pagination']['next_cursor'] ?? null ) && '' !== $payload['pagination']['next_cursor'], 'First cursor page must return next_cursor.' );
        $decoded = json_decode( base64_decode( strtr( $payload['pagination']['next_cursor'], '-_', '+/' ) ), true );
        $assert( is_array( $decoded ) && 1 === $decoded['v'] && 'created_at' === $decoded['s'] && 'DESC' === $decoded['o'] && 500 === $decoded['id'], 'Next cursor must use the declared v/s/o/k/id shape.' );
        // Concurrent insert of the newest task between pages.
        $service->tasks = array_merge(
            array( (object) array( 'id' => 1051, 'board_name' => 'alpha', 'name' => 'Inserted', 'description' => '', 'status' => 'pending', 'priority' => 5, 'deadline' => null, 'start_date' => null, 'created_at' => '2026-06-01 00:00:00', 'archived' => 0 ) ),
            $service->tasks
        );
    }
    if ( empty( $payload['pagination']['has_more'] ) ) {
        $assert( null === $payload['pagination']['next_cursor'], 'Terminal cursor page must return a null next_cursor.' );
        break;
    }
    $cursor = $payload['pagination']['next_cursor'];
}
$assert( 3 === $pages, '1050 tasks at 500 per page must take three cursor pages.' );
$assert( $all_ids === range( 1, 1050 ), 'Cursor paging with a concurrent insert must return each original task once, in order.' );
$assert( ! in_array( 1051, $all_ids, true ), 'The inserted newest task must not duplicate a returned row.' );

// Offset compatibility for older clients.
$request_class->setParams( array( 'limit' => 2, 'offset' => 3, 'sort' => 'created_at_desc', 'status_filter' => '' ) );
$offset_payload = $handler->get_tasks( $request_class )->get_data();
$assert( 2 === count( $offset_payload['tasks'] ) && 5 === $offset_payload['pagination']['next_offset'] && 3 === $offset_payload['pagination']['offset'], 'Offset requests must keep the legacy pagination shape.' );
$assert( is_string( $offset_payload['pagination']['next_cursor'] ?? null ), 'Offset pages must also expose next_cursor for clients that switch.' );

// Malformed and mismatched cursors fail before repository work.
$calls_before = count( $service->calls );
$request_class->setParams( array( 'cursor' => 'not-a-cursor', 'sort' => 'created_at_desc' ) );
$bad = $handler->get_tasks( $request_class );
$assert( is_wp_error( $bad ) && 400 === ( $bad->get_error_data()['status'] ?? 0 ), 'A malformed cursor must return 400.' );

$request_class->setParams( array( 'limit' => 500, 'sort' => 'created_at_desc', 'status_filter' => '' ) );
$first = $handler->get_tasks( $request_class )->get_data();
$request_class->setParams( array( 'cursor' => $first['pagination']['next_cursor'], 'sort' => 'name_asc' ) );
$mismatch = $handler->get_tasks( $request_class );
$assert( is_wp_error( $mismatch ) && 400 === ( $mismatch->get_error_data()['status'] ?? 0 ), 'A cursor for another sort must return 400.' );
$assert( count( $service->calls ) === $calls_before + 1, 'Invalid cursors must not reach the task service.' );

// Overlap range is validated and forwarded; dated rows are kept by the service stub.
$service->tasks = $make_tasks( 10 );
$service->tasks[0]->start_date = '2026-12-07';
$service->tasks[0]->deadline = '2026-12-13';
$service->tasks[1]->start_date = '2025-01-01';
$service->tasks[1]->deadline = '2025-01-02';
$request_class->setParams( array( 'overlap_from' => '2026-12-07', 'overlap_to' => '2026-12-13', 'sort' => 'created_at_desc', 'status_filter' => '' ) );
$overlap_payload = $handler->get_tasks( $request_class )->get_data();
$assert( 1 === count( $overlap_payload['tasks'] ) && 1 === (int) $overlap_payload['tasks'][0]->id, 'Overlap requests must return only tasks overlapping the visible range.' );

$calls_before = count( $service->calls );
$request_class->setParams( array( 'overlap_from' => '2026-12-13', 'overlap_to' => '2026-12-07' ) );
$bad_overlap = $handler->get_tasks( $request_class );
$assert( is_wp_error( $bad_overlap ) && 400 === ( $bad_overlap->get_error_data()['status'] ?? 0 ), 'An inverted overlap range must return 400.' );
$assert( count( $service->calls ) === $calls_before, 'An invalid overlap range must not reach the task service.' );

// Repository SQL shape: cursor mode uses a keyset clause without OFFSET,
// offset mode keeps LIMIT/OFFSET, and overlap adds an overlap predicate.
$wpdb = new TaskCursorCapturingWpdb();
$GLOBALS['wpdb'] = $wpdb;
$repository = new TaskRepository();

$repository->findForBoard( 'alpha', '', 'created_at', 'DESC', '', '', '', '', 0, null, true, '', null, 501, 0, null, null, array( 's' => 'created_at', 'o' => 'DESC', 'k' => array( '2026-01-01 00:00:00' ), 'id' => 42 ) );
$cursor_sql = $wpdb->lastQuery();
$assert( false !== strpos( $cursor_sql, 'COALESCE(t.created_at' ), 'Cursor queries must filter on the coalesced sort key.' );
$assert( false !== strpos( $cursor_sql, 'LIMIT %d' ) && false === strpos( $cursor_sql, 'OFFSET' ), 'Cursor queries must use LIMIT without OFFSET.' );

$repository->findForBoard( 'alpha', '', 'created_at', 'DESC', '', '', '', '', 0, null, true, '', null, 501, 500, null, null, null );
$offset_sql = $wpdb->lastQuery();
$assert( false !== strpos( $offset_sql, 'LIMIT %d OFFSET %d' ), 'Offset queries must keep LIMIT/OFFSET.' );

$repository->findForBoard( 'alpha', '', 'created_at', 'DESC', '', '', '', '', 0, null, true, '', null, 501, 0, null, null, null, array( 'from' => '2026-12-07', 'to' => '2026-12-13' ) );
$overlap_sql = $wpdb->lastQuery();
$assert( false !== strpos( $overlap_sql, 'COALESCE(t.start_date, t.deadline) <= %s' ) && false !== strpos( $overlap_sql, 'COALESCE(t.deadline, t.start_date) >= %s' ), 'Overlap queries must filter by date-range overlap.' );

if ( ! empty( $failures ) ) {
    fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
    exit( 1 );
}

echo "Task collection cursor tests passed.\n";
