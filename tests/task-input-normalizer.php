<?php

/**
 * Focused recurrence and effort checks for the REST task input adapter.
 *
 * Run with: php tests/task-input-normalizer.php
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
if ( ! function_exists( 'sanitize_key' ) ) {
    function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ); }
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
    function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
}
if ( ! function_exists( 'sanitize_file_name' ) ) {
    function sanitize_file_name( $value ) { return (string) $value; }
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
if ( ! function_exists( 'wp_parse_url' ) ) {
    function wp_parse_url( $url ) { return parse_url( $url ); }
}
require_once dirname( __DIR__ ) . '/src/Application/Task/TaskDescriptionService.php';
require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/DatabaseContext.php';
require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/TaskStatusRepository.php';
require_once dirname( __DIR__ ) . '/src/Application/Task/TaskStatusService.php';
require_once dirname( __DIR__ ) . '/src/Domain/Task/TaskGraph.php';
require_once dirname( __DIR__ ) . '/src/Application/Task/TaskInvariantService.php';
require_once dirname( __DIR__ ) . '/src/Http/Rest/V1/Support/RequestHelper.php';
require_once dirname( __DIR__ ) . '/src/Http/Rest/V1/Support/TaskInputNormalizer.php';

use Pandatask\Application\Task\TaskInvariantService;
use Pandatask\Http\Rest\V1\Support\TaskInputNormalizer;

final class TaskInputTestTaskRepository {
    public function findBoardTaskRecordsByIds() { return array(); }
    public function findIncompletePredecessorIds() { return array(); }
}
final class TaskInputTestScopedRepository {
    public function existsOnBoard() { return true; }
}
final class TaskInputTestBoardPolicy {
    public function isUserAllowedOnBoard() { return true; }
}
final class TaskInputTestMediaPolicy {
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

$normalizer = ( new ReflectionClass( TaskInputNormalizer::class ) )->newInstanceWithoutConstructor();
$invariants = new TaskInvariantService(
    new TaskInputTestTaskRepository(),
    new TaskInputTestScopedRepository(),
    new TaskInputTestScopedRepository(),
    new TaskInputTestBoardPolicy(),
    new TaskInputTestMediaPolicy()
);
$failures = array();
$assert_same = static function ( $expected, $actual, $message ) use ( &$failures ) {
    if ( $expected !== $actual ) {
        $failures[] = $message . ' Expected ' . var_export( $expected, true ) . ', received ' . var_export( $actual, true ) . '.';
    }
};
$assert_error = static function ( $actual, $message_fragment, $message ) use ( &$failures ) {
    if ( ! is_wp_error( $actual ) || false === strpos( $actual->get_error_message(), $message_fragment ) ) {
        $failures[] = $message;
    }
};

$base = array(
    'name'         => 'Recurring task',
    'is_recurring' => true,
    'start_date'   => '2026-09-06',
    'deadline'     => '2026-09-06',
);

$weekly = $normalizer->buildCreateData( 'group_delivery', $base + array(
    'recurrence_frequency' => 'weekly',
    'recurrence_interval'  => 4,
) );
$assert_same( 4, $weekly['recurrence_interval'] ?? null, 'Create normalization must preserve weekly intervals greater than one.' );

$sunday = $normalizer->buildCreateData( 'group_delivery', $base + array(
    'recurrence_frequency' => 'custom_weekly',
    'recurrence_interval'  => 4,
    'recurrence_days'      => '7',
) );
$assert_same( '7', $sunday['recurrence_days'] ?? null, 'ISO Sunday must remain encoded as 7.' );
$assert_same( 4, $sunday['recurrence_interval'] ?? null, 'Custom weekly cadence must preserve its interval.' );

$invalid_sunday = $normalizer->buildCreateData( 'group_delivery', $base + array(
    'recurrence_frequency' => 'custom_weekly',
    'recurrence_days'      => '0',
) );
$assert_error( $invalid_sunday, '1 (Monday) through 7 (Sunday)', 'Weekday 0 must be rejected with an actionable ISO-weekday error.' );

$malformed_weekdays = $normalizer->buildCreateData( 'group_delivery', $base + array(
    'recurrence_frequency' => 'custom_weekly',
    'recurrence_days'      => '1,,7',
) );
$assert_error( $malformed_weekdays, 'without empty entries', 'Malformed weekday lists must be rejected instead of silently canonicalized.' );

$first_sunday = $normalizer->buildCreateData( 'group_delivery', $base + array(
    'recurrence_frequency'  => 'monthly_weekday',
    'recurrence_interval'   => 1,
    'recurrence_days'       => '7',
    'recurrence_month_week' => 'first',
    'estimated_effort_seconds' => 5400,
) );
$assert_same( 'monthly_weekday', $first_sunday['recurrence_frequency'] ?? null, 'Monthly weekday frequency must survive normalization.' );
$assert_same( 'first', $first_sunday['recurrence_month_week'] ?? null, 'Monthly weekday ordinal must survive normalization.' );
$assert_same( 5400, $first_sunday['estimated_effort_seconds'] ?? null, 'Estimated effort must survive create normalization.' );
$validated_first_sunday = $invariants->applyAndValidate( $first_sunday );
$assert_same( 'first', $validated_first_sunday['recurrence_month_week'] ?? null, 'A complete monthly weekday rule must pass domain validation.' );

$missing_ordinal = $normalizer->buildCreateData( 'group_delivery', $base + array(
    'recurrence_frequency' => 'monthly_weekday',
    'recurrence_days'      => '7',
) );
$assert_error( $invariants->applyAndValidate( $missing_ordinal ), 'requires recurrence_month_week', 'Monthly weekday recurrence without an ordinal must return an actionable 422 error.' );

$multiple_monthly_days = $normalizer->buildCreateData( 'group_delivery', $base + array(
    'recurrence_frequency'  => 'monthly_weekday',
    'recurrence_days'       => '1,7',
    'recurrence_month_week' => 'last',
) );
$assert_error( $invariants->applyAndValidate( $multiple_monthly_days ), 'exactly one ISO weekday', 'Monthly weekday recurrence with multiple weekdays must return an actionable 422 error.' );

$legacy_conflict = $normalizer->buildCreateData( 'group_delivery', $base + array(
    'recurrence_frequency' => 'bi-weekly',
    'recurrence_interval'  => 4,
) );
$assert_error( $legacy_conflict, 'legacy alias', 'Conflicting bi-weekly intervals must be rejected rather than overwritten.' );

$unsupported = $normalizer->buildCreateData( 'group_delivery', $base + array(
    'recurrence_frequency'  => 'weekly',
    'recurrence_month_week' => 'last',
) );
$assert_error( $unsupported, 'supported only', 'Monthly ordinal fields must be rejected for non-monthly-weekday recurrence.' );

$update = $normalizer->buildUpdateData( array(
    'recurrence_frequency' => 'weekly',
    'recurrence_interval'  => 4,
) );
$assert_same( 4, $update['recurrence_interval'] ?? null, 'Update normalization must preserve an explicit weekly interval.' );

$form_update = $normalizer->buildUpdateData( array(
    'name'        => 'Renamed inbox item',
    'project_id'  => 0,
    'category_id' => null,
) );
$assert_same( 0, $form_update['project_id'] ?? null, 'A web form update must carry project_id 0 unchanged for the service to compare with the stored value.' );
$assert_same( array( true, null ), array( array_key_exists( 'category_id', $form_update ), $form_update['category_id'] ?? null ), 'A web form update must carry category_id null unchanged for the service to compare with the stored value.' );

foreach ( array( 'omitted' => array(), 'active' => array( 'archived' => false ), 'archived' => array( 'archived' => true ) ) as $case => $archive_params ) {
    $archive_create = $normalizer->buildCreateData( 'group_delivery', array_merge( array( 'name' => 'Archive creation ' . $case ), $archive_params ) );
    $assert_same( 'archived' === $case ? 1 : 0, $archive_create['archived'] ?? null, 'Create normalization must preserve the archive flag for ' . $case . '.' );
}

$GLOBALS['pandatask_test_readable_attachments'] = array( 501 => true );
$attachment_normalizer = new TaskInputNormalizer( new TaskInputTestMediaPolicy() );
$assert_forbidden = static function ( $actual, $message ) use ( &$failures ) {
    $status = is_wp_error( $actual ) ? ( $actual->get_error_data()['status'] ?? null ) : null;
    if ( 403 !== $status ) {
        $failures[] = $message . ' Expected a 403 refusal, received ' . var_export( $actual, true ) . '.';
    }
};

$link_create = $attachment_normalizer->buildCreateData( 'group_delivery', array(
    'name'                 => 'Linked specification',
    'attachment_type'      => 'link',
    'attachment_url'       => 'https://example.test/news/story?draft=1#top',
    'attachment_filename'  => 'https://example.test/news/story?draft=1#top',
    'attachment_post_id'   => 0,
) );
$assert_same( 'example.test/news/story', $link_create['attachment_filename'] ?? null, 'A link attachment must store the host and path as its label, not the raw URL.' );
$assert_same( 'https://example.test/news/story?draft=1#top', $link_create['attachment_url'] ?? null, 'A link attachment must keep the full URL in attachment_url.' );

$link_update = $attachment_normalizer->buildUpdateData( array(
    'attachment_type'     => 'link',
    'attachment_url'      => 'https://example.test/news/story?draft=1#top',
    'attachment_filename' => 'https://example.test/news/story?draft=1#top',
) );
$assert_same( 'example.test/news/story', $link_update['attachment_filename'] ?? null, 'Link updates must store the host and path as the label.' );

$link_url_only = $attachment_normalizer->buildUpdateData(
    array( 'attachment_url' => 'https://example.test/news/story?draft=1#top' ),
    (object) array( 'attachment_type' => 'link', 'attachment_url' => 'https://old.example/a', 'attachment_post_id' => 0 )
);
$assert_same( 'example.test/news/story', $link_url_only['attachment_filename'] ?? null, 'Changing only the link URL must refresh the stored label.' );

$readable_create = $attachment_normalizer->buildCreateData( 'group_delivery', array(
    'name'                => 'Readable attachment',
    'attachment_type'     => 'file',
    'attachment_post_id'  => 501,
    'attachment_filename' => 'report.pdf',
) );
$assert_same( 501, $readable_create['attachment_post_id'] ?? null, 'A readable attachment must remain attachable on create.' );
$assert_same( 'report.pdf', $readable_create['attachment_filename'] ?? null, 'File attachments must keep their filename on create.' );

$readable_update = $attachment_normalizer->buildUpdateData(
    array(
        'attachment_type'    => 'file',
        'attachment_post_id' => 501,
    ),
    (object) array( 'attachment_type' => 'file', 'attachment_post_id' => 501 )
);
$assert_same( 501, $readable_update['attachment_post_id'] ?? null, 'A readable attachment must remain attachable on update.' );

// The mutation path runs TaskInvariantService::applyAndValidate. File
// attachments are authorized there by the media policy; a requested
// attachment_post_id with a link or empty type is cleared (stored as NULL).
$create_link = $readable_create;
$create_link['attachment_type'] = 'link';
$create_link['attachment_url'] = 'https://example.test/news/story';
$create_link['attachment_post_id'] = 502;
$assert_same( array( true, null ), ( static function ( $data ) { return array( array_key_exists( 'attachment_post_id', $data ), $data['attachment_post_id'] ); } )( $invariants->applyAndValidate( $create_link ) ), 'Create with a link type must clear a requested attachment_post_id.' );

$create_empty = $readable_create;
$create_empty['attachment_type'] = '';
$create_empty['attachment_url'] = '';
$create_empty['attachment_post_id'] = 502;
$assert_same( array( true, null ), ( static function ( $data ) { return array( array_key_exists( 'attachment_post_id', $data ), $data['attachment_post_id'] ); } )( $invariants->applyAndValidate( $create_empty ) ), 'Create with an empty attachment type must clear a requested attachment_post_id.' );

$create_file_private = $readable_create;
$create_file_private['attachment_post_id'] = 502;
$assert_forbidden( $invariants->applyAndValidate( $create_file_private ), 'Create with a file attachment the acting user cannot use must be refused with a 403 by the media policy.' );

$current_file_task = (object) array(
    'id'                 => 9,
    'board_name'         => 'group_delivery',
    'status'             => 'pending',
    'attachment_type'    => 'file',
    'attachment_post_id' => 501,
    'attachment_url'     => '',
    'attachment_filename' => 'report.pdf',
);
$update_link = $readable_update;
$update_link['attachment_type'] = 'link';
$update_link['attachment_url'] = 'https://example.test/news/story';
$update_link['attachment_post_id'] = 502;
$assert_same( array( true, null ), ( static function ( $data ) { return array( array_key_exists( 'attachment_post_id', $data ), $data['attachment_post_id'] ); } )( $invariants->applyAndValidate( $update_link, $current_file_task ) ), 'Update with a link type must clear a requested attachment_post_id.' );

$update_empty = $readable_update;
$update_empty['attachment_type'] = '';
$update_empty['attachment_post_id'] = 502;
$assert_same( array( true, null ), ( static function ( $data ) { return array( array_key_exists( 'attachment_post_id', $data ), $data['attachment_post_id'] ); } )( $invariants->applyAndValidate( $update_empty, $current_file_task ) ), 'Update with an empty attachment type must clear a requested attachment_post_id.' );

$update_file_private = $readable_update;
$update_file_private['attachment_post_id'] = 502;
$assert_forbidden( $invariants->applyAndValidate( $update_file_private, $current_file_task ), 'Update with a file attachment the acting user cannot use must be refused with a 403 by the media policy.' );

// An edit that does not name inbox_state must not write the stored one back:
// a filing that clears it can commit between the read and the write.
$inbox_item = (object) array( 'id' => 9, 'board_name' => 'user_7', 'status' => 'pending', 'inbox_state' => 'untriaged' );
$renamed = $invariants->applyAndValidate( array( 'name' => 'Renamed' ), $inbox_item );
$assert_same( array( 'Renamed', false ), is_wp_error( $renamed ) ? $renamed->get_error_message() : array( $renamed['name'], array_key_exists( 'inbox_state', $renamed ) ), 'A rename must leave inbox_state out of the write.' );
$reviewed = $invariants->applyAndValidate( array( 'inbox_state' => 'reviewed' ), $inbox_item );
$assert_same( 'reviewed', is_wp_error( $reviewed ) ? $reviewed->get_error_message() : $reviewed['inbox_state'], 'An explicit inbox_state must still be written.' );
$moved_away = $invariants->applyAndValidate( array( 'board_name' => 'group_delivery' ), $inbox_item );
$assert_same( true, is_wp_error( $moved_away ), 'A stored inbox state must still keep the item on a personal board.' );

if ( ! empty( $failures ) ) {
    fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
    exit( 1 );
}

echo "Task input normalizer tests passed.\n";
