<?php
/**
 * Follow-up source redaction must batch access lookups for a collection.
 *
 * Run with: php tests/followup-redaction-batch.php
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
if ( ! function_exists( 'is_wp_error' ) ) {
    function is_wp_error( $value ) { return $value instanceof WP_Error; }
}
if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        private $code;
        private $data;
        public function __construct( $code = '', $message = '', $data = array() ) { unset( $message ); $this->code = $code; $this->data = $data; }
        public function get_error_code() { return $this->code; }
        public function get_error_data() { return $this->data; }
    }
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
    define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
    define( 'DAY_IN_SECONDS', 86400 );
}

final class FollowupBatchWpdb {
    public $prefix = 'wp_';
    public $users = 'wp_users';
    public $posts = 'wp_posts';
    public function prepare( $query ) { return $query; }
    public function esc_like( $value ) { return (string) $value; }
    public function get_var( $query ) { unset( $query ); return null; }
    public function get_results( $query ) { unset( $query ); return array(); }
    public function get_row( $query ) { unset( $query ); return null; }
}
$GLOBALS['wpdb'] = new FollowupBatchWpdb();

require_once dirname( __DIR__ ) . '/vendor/autoload.php';
require_once dirname( __DIR__ ) . '/src/Infrastructure/Media/ProtectedAttachmentService.php';
require_once dirname( __DIR__ ) . '/src/Application/Task/TaskDescriptionService.php';
require_once dirname( __DIR__ ) . '/src/Infrastructure/Notifications/TaskBoardUrlResolver.php';
require_once dirname( __DIR__ ) . '/src/Domain/Task/TaskChecklist.php';
require_once dirname( __DIR__ ) . '/src/Application/Task/TaskService.php';

use Pandatask\Application\Task\TaskService;

$failures = array();
$assert = static function ( $condition, $message ) use ( &$failures ) {
    if ( ! $condition ) {
        $failures[] = $message;
    }
};

$sources = array();
for ( $i = 1; $i <= 10; $i++ ) {
    $source_id = 9000 + $i;
    $sources[ $source_id ] = (object) array(
        'id' => $source_id,
        'board_name' => 'alpha',
        'creator_id' => 1,
        'inbox_state' => null,
        'follow_up_of_task_id' => 0,
        'status' => 'done',
        'assigned_user_ids' => array(),
        'supervisor_user_ids' => array(),
    );
}

$followups = array();
for ( $i = 1; $i <= 1000; $i++ ) {
    $source_id = 9001 + ( $i % 10 );
    $followups[] = (object) array(
        'id' => $i,
        'board_name' => 'alpha',
        'name' => 'Follow-up ' . $i,
        'status' => 'pending',
        'archived' => 0,
        'predecessors' => array(),
        'attachment_type' => '',
        'follow_up_of_task_id' => $source_id,
        'follow_up_of_task_name' => 'Source ' . $source_id,
    );
}

$repository = new class( $sources, $followups ) {
    public $sources;
    public $followups;
    public $batch_calls = array();
    public $single_calls = 0;
    public function __construct( $sources, $followups ) {
        $this->sources = $sources;
        $this->followups = $followups;
    }
    public function findFollowUps( $task_id ) {
        unset( $task_id );
        return $this->followups;
    }
    public function findAccessRecordsByIds( $ids ) {
        $this->batch_calls[] = array_values( array_map( 'intval', (array) $ids ) );
        $records = array();
        foreach ( (array) $ids as $id ) {
            $records[ (int) $id ] = $this->sources[ (int) $id ] ?? null;
        }
        return $records;
    }
    public function findAccessRecordById( $id ) {
        $this->single_calls++;
        return $this->sources[ (int) $id ] ?? null;
    }
};

$board_service = new class {
    public function getBoardDisplayName( $board_name ) { return 'Board ' . $board_name; }
};
$status_service = new class {
    public function getStatuses( $board_name ) { unset( $board_name ); return array(); }
};
$access_policy = new class {
    public function canReadTask( $task_id, $user_id = null ) {
        unset( $user_id );
        return 1 === ( (int) $task_id % 2 );
    }
    public function canUpdateLoadedTask( $task, $user_id = null, $board_can_manage = null ) { return false; }
    public function canDeleteLoadedTask( $task, $user_id = null, $board_can_manage = null ) { return false; }
};

$service = new TaskService( $repository, $board_service, new stdClass(), new stdClass(), new class() { public function canManageBoard() { return false; } }, $access_policy, $status_service );
$result = $service->getFollowUps( 42 );

$assert( 1 === count( $repository->batch_calls ), 'Follow-up redaction must make exactly one batched access lookup for the page.' );
$assert( 0 === $repository->single_calls, 'Follow-up redaction must not fall back to one access lookup per task.' );
if ( 1 === count( $repository->batch_calls ) ) {
    $batched = $repository->batch_calls[0];
    sort( $batched );
    $assert( range( 9001, 9010 ) === $batched, 'The batched lookup must cover each distinct source once.' );
}

$readable = 0;
$restricted = 0;
foreach ( $result as $task ) {
    $source_id = (int) $task->follow_up_of_task_id;
    if ( 1 === ( $source_id % 2 ) ) {
        $readable++;
        if ( false !== $task->follow_up_source_restricted || null === $task->follow_up_of_task_name ) {
            $failures[] = 'Readable follow-up sources must keep their name.';
            break;
        }
    } else {
        $restricted++;
        if ( true !== $task->follow_up_source_restricted || null !== $task->follow_up_of_task_name ) {
            $failures[] = 'Unreadable follow-up sources must be redacted.';
            break;
        }
    }
}
$assert( 500 === $readable && 500 === $restricted, 'All 1000 follow-ups must be classified.' );

if ( ! empty( $failures ) ) {
    fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
    exit( 1 );
}

echo "Follow-up redaction batch tests passed.\n";
