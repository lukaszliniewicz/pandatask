<?php

/**
 * Inbox capture must refuse a file attachment the acting user cannot use
 * (existing media policy, via TaskInvariantService) and must clear a
 * requested attachment_post_id sent with a link or empty attachment type.
 *
 * Run with: php tests/inbox-attachment-permission.php
 */

if ( ! function_exists( '__' ) ) {
    function __( $text, $domain = null ) {
        unset( $domain );
        return $text;
    }
}
if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        private $code;
        private $message;
        private $data;
        public function __construct( $code, $message, $data = null ) {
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
if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
}
if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ); }
}
if ( ! function_exists( 'esc_url_raw' ) ) {
    function esc_url_raw( $value ) { return (string) $value; }
}
if ( ! function_exists( 'absint' ) ) {
    function absint( $value ) { return abs( (int) $value ); }
}
if ( ! function_exists( 'rest_sanitize_boolean' ) ) {
    function rest_sanitize_boolean( $value ) { return filter_var( $value, FILTER_VALIDATE_BOOLEAN ); }
}
if ( ! function_exists( 'wp_timezone' ) ) {
    function wp_timezone() { return new DateTimeZone( 'UTC' ); }
}
if ( ! function_exists( 'apply_filters' ) ) {
    function apply_filters( $hook, $value ) {
        unset( $hook );
        return $value;
    }
}
if ( ! function_exists( 'wp_kses_allowed_html' ) ) {
    function wp_kses_allowed_html( $context ) {
        unset( $context );
        return array();
    }
}
if ( ! function_exists( 'wp_kses' ) ) {
    function wp_kses( $value, $allowed ) {
        unset( $allowed );
        return (string) $value;
    }
}

require_once dirname( __DIR__ ) . '/src/Application/Task/TaskDescriptionService.php';
require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/DatabaseContext.php';
require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/TaskStatusRepository.php';
require_once dirname( __DIR__ ) . '/src/Application/Task/TaskStatusService.php';
require_once dirname( __DIR__ ) . '/src/Domain/Task/TaskGraph.php';
require_once dirname( __DIR__ ) . '/src/Application/Task/TaskInvariantService.php';
require_once dirname( __DIR__ ) . '/src/Application/Task/InboxService.php';

use Pandatask\Application\Task\InboxService;
use Pandatask\Application\Task\TaskInvariantService;

final class InboxAttachmentTestTaskRepository {
    public function findBoardTaskRecordsByIds() { return array(); }
    public function findIncompletePredecessorIds() { return array(); }
}
final class InboxAttachmentTestScopedRepository {
    public function existsOnBoard() { return true; }
}
final class InboxAttachmentTestBoardPolicy {
    public function isUserAllowedOnBoard() { return true; }
}
final class InboxAttachmentTestMediaPolicy {
    public function authorize( $attachment_post_id = null, $current_task = null ) {
        $attachment_post_id = absint( $attachment_post_id );
        if ( $current_task && (int) ( $current_task->attachment_post_id ?? 0 ) === $attachment_post_id ) {
            return true;
        }
        $readable = $GLOBALS['pandatask_test_readable_attachments'] ?? array();
        if ( ! empty( $readable[ $attachment_post_id ] ) ) {
            return true;
        }
        return new WP_Error( 'rest_forbidden_attachment', 'You cannot attach this Media Library item.', array( 'status' => 403 ) );
    }
}
final class InboxAttachmentTestTaskService {
    public function getTask( $task_id ) { return (object) array( 'id' => (int) $task_id ); }
}
final class InboxAttachmentTestMutationService {
    public $calls = 0;
    public $last_data = null;
    private $invariants;
    public function __construct() {
        $this->invariants = new TaskInvariantService(
            new InboxAttachmentTestTaskRepository(),
            new InboxAttachmentTestScopedRepository(),
            new InboxAttachmentTestScopedRepository(),
            new InboxAttachmentTestBoardPolicy(),
            new InboxAttachmentTestMediaPolicy()
        );
    }
    public function createTask( $data, $context ) {
        unset( $context );
        $validated = $this->invariants->applyAndValidate( $data );
        if ( is_wp_error( $validated ) ) {
            return $validated;
        }
        $this->calls++;
        $this->last_data = $validated;
        return 77;
    }
}
final class InboxAttachmentTestAccessPolicy {
    public function canSubmitToInbox() { return true; }
}

$GLOBALS['pandatask_test_readable_attachments'] = array( 501 => true );

$make_service = static function () {
    $mutation = new InboxAttachmentTestMutationService();
    $service = new InboxService(
        new InboxAttachmentTestTaskService(),
        $mutation,
        new InboxAttachmentTestAccessPolicy(),
        new stdClass()
    );
    return array( $service, $mutation );
};

$failures = array();
$assert_same = static function ( $expected, $actual, $message ) use ( &$failures ) {
    if ( $expected !== $actual ) {
        $failures[] = $message . ' Expected ' . var_export( $expected, true ) . ', received ' . var_export( $actual, true ) . '.';
    }
};
$assert_forbidden = static function ( $actual, $message ) use ( &$failures ) {
    $status = is_wp_error( $actual ) ? ( $actual->get_error_data()['status'] ?? null ) : null;
    if ( 403 !== $status ) {
        $failures[] = $message . ' Expected a 403 refusal, received ' . var_export( $actual, true ) . '.';
    }
};

list( $service, $mutation ) = $make_service();
$assert_forbidden(
    $service->capture( 8, array(
        'name'               => 'Captured with someone else\'s attachment',
        'attachment_type'    => 'file',
        'attachment_post_id' => 502,
    ), 9 ),
    'Inbox capture with a file attachment the acting user cannot use must be refused with a 403.'
);
$assert_same( 0, $mutation->calls, 'Inbox capture must not create a task for an unusable file attachment.' );

list( $service, $mutation ) = $make_service();
$service->capture( 8, array(
    'name'               => 'Captured as a link with an attachment ID',
    'attachment_type'    => 'link',
    'attachment_url'     => 'https://example.test/news/story',
    'attachment_post_id' => 502,
), 9 );
$assert_same( 1, $mutation->calls, 'Inbox capture with a link type must be accepted.' );
$assert_same( array( true, null ), array( array_key_exists( 'attachment_post_id', $mutation->last_data ), $mutation->last_data['attachment_post_id'] ), 'Inbox capture with a link type must clear a requested attachment_post_id.' );

list( $service, $mutation ) = $make_service();
$service->capture( 8, array(
    'name'               => 'Captured with no attachment type and an attachment ID',
    'attachment_type'    => '',
    'attachment_post_id' => 502,
), 9 );
$assert_same( 1, $mutation->calls, 'Inbox capture with an empty attachment type must be accepted.' );
$assert_same( array( true, null ), array( array_key_exists( 'attachment_post_id', $mutation->last_data ), $mutation->last_data['attachment_post_id'] ), 'Inbox capture with an empty attachment type must clear a requested attachment_post_id.' );

list( $service, $mutation ) = $make_service();
$captured = $service->capture( 8, array(
    'name'               => 'Captured with a usable attachment',
    'attachment_type'    => 'file',
    'attachment_post_id' => 501,
), 9 );
$assert_same( 1, $mutation->calls, 'Inbox capture must accept a usable file attachment.' );
$assert_same( 501, $mutation->last_data['attachment_post_id'] ?? null, 'Inbox capture must keep a usable attachment ID.' );
$assert_same( 77, $captured->id ?? null, 'Inbox capture must return the created task.' );

list( $service, $mutation ) = $make_service();
$service->capture( 8, array( 'name' => 'Captured without an attachment' ), 9 );
$assert_same( 1, $mutation->calls, 'Inbox capture without an attachment must still work.' );

if ( ! empty( $failures ) ) {
    fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
    exit( 1 );
}

echo "Inbox attachment permission tests passed.\n";
