<?php

/**
 * Calendar export (.ics) checks for I-11.
 *
 * Run with: php tests/task-calendar-export.php
 */

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = null ) {
		unset( $domain );
		return $text;
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return 7;
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url ) {
		return parse_url( (string) $url );
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $value, $remove_breaks = false ) {
		$text = preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', ' ', (string) $value );
		$text = strip_tags( (string) $text );
		return $remove_breaks ? preg_replace( '/[\r\n\t ]+/', ' ', $text ) : $text;
	}
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private $code;
		private $message;
		private $data;
		public function __construct( $code, $message, $data = array() ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_message() {
			return $this->message;
		}
		public function get_error_data() {
			return $this->data;
		}
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}
}
if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		private $data;
		private $status;
		private $headers;
		public function __construct( $data, $status = 200, $headers = array() ) {
			$this->data    = $data;
			$this->status  = $status;
			$this->headers = $headers;
		}
		public function get_data() {
			return $this->data;
		}
		public function get_status() {
			return $this->status;
		}
		public function get_headers() {
			return $this->headers;
		}
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		private $route;
		private $method;
		public function __construct( $route = '', $method = 'GET' ) {
			$this->route  = $route;
			$this->method = $method;
		}
		public function get_route() {
			return $this->route;
		}
		public function get_method() {
			return $this->method;
		}
	}
}

require_once dirname( __DIR__ ) . '/src/Application/Task/TaskCalendarExportService.php';
require_once dirname( __DIR__ ) . '/src/Http/Rest/V1/TaskRouteHandler.php';

use Pandatask\Application\Task\TaskCalendarExportService;
use Pandatask\Http\Rest\V1\TaskRouteHandler;

$failures = array();
$assert   = static function ( $condition, $message ) use ( &$failures ) {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};
$assert_same = static function ( $expected, $actual, $message ) use ( $assert ) {
	$assert( $expected === $actual, $message . ' Expected ' . var_export( $expected, true ) . ', received ' . var_export( $actual, true ) . '.' );
};
$unfold = static function ( $body ) {
	return str_replace( "\r\n ", '', (string) $body );
};

$service = new TaskCalendarExportService();

// A dated task: start and deadline become the all-day range, the
// description keeps its paragraph breaks and escapes commas.
$dated = $service->build_calendar(
	(object) array(
		'id'          => 42,
		'name'        => 'Prepare newsletter, final draft',
		'description' => '<h2>Working brief</h2><p>One, two; three.</p><ul><li>First point</li><li>Second point</li></ul>',
		'start_date'  => '2026-12-12',
		'deadline'    => '2026-12-15',
	),
	'https://example.test/tasks/?open_task=42'
);
$assert( is_string( $dated ), 'A dated task must produce a calendar body.' );
$dated_unfolded = $unfold( $dated );
$assert( false !== strpos( $dated_unfolded, "BEGIN:VCALENDAR\r\n" ), 'The body must open a calendar.' );
$assert_same( 1, preg_match( '/DTSTAMP:\d{8}T\d{6}Z/', $dated_unfolded ), 'DTSTAMP must be a UTC timestamp.' );
$assert( false !== strpos( $dated_unfolded, 'DTSTART;VALUE=DATE:20261212' ), 'DTSTART must be the start date.' );
$assert( false !== strpos( $dated_unfolded, 'DTEND;VALUE=DATE:20261216' ), 'DTEND must be the day after the deadline.' );
$assert( false !== strpos( $dated_unfolded, 'SUMMARY:Prepare newsletter\, final draft' ), 'SUMMARY must escape commas.' );
$assert( false !== strpos( $dated_unfolded, 'DESCRIPTION:Working brief\nOne\, two\; three.\n- First point\n- Second point' ), 'DESCRIPTION must keep paragraph and list breaks and escape commas and semicolons.' );
$assert( false !== strpos( $dated_unfolded, 'URL:https://example.test/tasks/?open_task=42' ), 'The event must link back to the task.' );
$assert( false !== strpos( $dated_unfolded, "UID:pandatask-task-42@example.test\r\n" ), 'UID must name the task on the site host.' );
$assert( false !== strpos( $dated_unfolded, "END:VCALENDAR\r\n" ), 'The body must close the calendar.' );
$assert( false === strpos( $dated_unfolded, 'RRULE:' ), 'A non-recurring task must have no RRULE.' );

// The JavaScript conversion must produce the same plain text (see
// tests/task-collection-fields.test.mjs for the matching case).
$assert_same(
	"Working brief\nOne, two; three.\n- First point\n- Second point",
	TaskCalendarExportService::plain_text_description( '<h2>Working brief</h2><p>One, two; three.</p><ul><li>First point</li><li>Second point</li></ul>' ),
	'The plain-text conversion must keep breaks.'
);

// An all-day task with only a deadline is a one-day event on that date.
$all_day = $unfold( $service->build_calendar(
	(object) array(
		'id'          => 7,
		'name'        => 'Send the report',
		'description' => '',
		'deadline'    => '2026-12-20',
	),
	''
) );
$assert( false !== strpos( $all_day, 'DTSTART;VALUE=DATE:20261220' ), 'A deadline-only task must start on its deadline.' );
$assert( false !== strpos( $all_day, 'DTEND;VALUE=DATE:20261221' ), 'A deadline-only task must end the next day.' );
$assert( false === strpos( $all_day, 'DESCRIPTION:' ), 'An empty description must omit the DESCRIPTION line.' );
$assert( false === strpos( $all_day, 'URL:' ), 'No known task link must omit the URL line.' );

// A task with no date cannot be put in a calendar.
$assert_same(
	null,
	$service->build_calendar( (object) array( 'id' => 9, 'name' => 'Undated', 'description' => '', 'start_date' => null, 'deadline' => null ), '' ),
	'An undated task must produce no calendar body.'
);

// A recurring task carries the recurrence rule and its end date. These
// fixtures carry a real series row (pandat69_task_recurrence_series):
// active, and this task is its current occurrence.
$recurring = $unfold( $service->build_calendar(
	(object) array(
		'id'                     => 11,
		'name'                   => 'Weekly check-in',
		'description'            => '',
		'start_date'             => '2026-12-14',
		'deadline'               => '2026-12-14',
		'is_recurring'           => 1,
		'recurrence_series_id'   => 511,
		'status'                 => 'pending',
		'recurrence_frequency'   => 'custom_weekly',
		'recurrence_interval'    => 2,
		'recurrence_days'        => '1,3,5',
		'recurrence_ends_on'     => '2027-01-31',
	),
	'',
	(object) array( 'id' => 511, 'active' => 1, 'current_task_id' => 11 )
) );
$assert( false !== strpos( $recurring, 'RRULE:FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,WE,FR;UNTIL=20270131' ), 'A custom weekly task must carry its RRULE.' );
$assert( false !== strpos( $recurring, 'UID:pandatask-recurrence-series-511@pandatask.local' ), 'A recurring export must carry the series UID.' );

$monthly_weekday = $unfold( $service->build_calendar(
	(object) array(
		'id'                      => 12,
		'name'                    => 'Board meeting',
		'description'             => '',
		'start_date'              => '2026-12-14',
		'deadline'                => '2026-12-14',
		'is_recurring'            => 1,
		'recurrence_series_id'    => 512,
		'status'                  => 'pending',
		'recurrence_frequency'    => 'monthly_weekday',
		'recurrence_interval'     => 1,
		'recurrence_days'         => '1',
		'recurrence_month_week'   => 'second',
		'recurrence_ends_on'      => null,
	),
	'',
	(object) array( 'id' => 512, 'active' => 1, 'current_task_id' => 12 )
) );
$assert( false !== strpos( $monthly_weekday, 'RRULE:FREQ=MONTHLY;INTERVAL=1;BYDAY=2MO' ), 'A monthly weekday task must carry its ordinal RRULE.' );

// Monthly recurrence clamps to the month end in Pandatask, so anchor days
// past the 28th expand to every day from the 28th to the anchor with
// BYSETPOS=-1: the anchor day where it exists, otherwise the last day.
$make_monthly = static function ( $anchor_day ) use ( $service, $unfold ) {
	return $unfold( $service->build_calendar(
		(object) array(
			'id'                    => 14,
			'name'                  => 'Monthly task',
			'description'           => '',
			'start_date'            => sprintf( '2026-12-%02d', $anchor_day ),
			'deadline'              => sprintf( '2026-12-%02d', $anchor_day ),
			'is_recurring'          => 1,
			'recurrence_series_id'  => 514,
			'status'                => 'pending',
			'recurrence_frequency'  => 'monthly',
			'recurrence_interval'   => 1,
			'recurrence_anchor_day' => $anchor_day,
			'recurrence_ends_on'    => null,
		),
		'',
		(object) array( 'id' => 514, 'active' => 1, 'current_task_id' => 14 )
	) );
};
$assert( false !== strpos( $make_monthly( 31 ), 'RRULE:FREQ=MONTHLY;INTERVAL=1;BYMONTHDAY=28,29,30,31;BYSETPOS=-1' ), 'An anchor day of 31 must carry the clamped monthly rule.' );
$assert( false !== strpos( $make_monthly( 30 ), 'RRULE:FREQ=MONTHLY;INTERVAL=1;BYMONTHDAY=28,29,30;BYSETPOS=-1' ), 'An anchor day of 30 must carry the clamped monthly rule.' );
$mid_month = $make_monthly( 15 );
$assert( false !== strpos( $mid_month, 'RRULE:FREQ=MONTHLY;INTERVAL=1;BYMONTHDAY=15' ), 'An anchor day of 15 must keep the plain monthly rule.' );
$assert( false === strpos( $mid_month, 'BYSETPOS' ), 'An anchor day of 15 must not carry BYSETPOS.' );

// Series state gates the RRULE. Every occurrence keeps is_recurring=1
// and its recurrence fields, including after "Stop repeating" (which
// only marks the series inactive) and on completed past occurrences, so
// these fixtures carry the series row the handler looks up.
$make_series_export = static function ( $task_fields, $series_fields ) use ( $service, $unfold ) {
	$task = (object) array_merge(
		array(
			'id'                     => 21,
			'name'                   => 'Weekly check-in',
			'description'            => '',
			'start_date'             => '2026-12-14',
			'deadline'               => '2026-12-14',
			'is_recurring'           => 1,
			'recurrence_series_id'   => 77,
			'status'                 => 'pending',
			'archived'               => 0,
			'recurrence_frequency'   => 'weekly',
			'recurrence_interval'    => 1,
			'recurrence_ends_on'     => null,
		),
		$task_fields
	);
	$series = (object) array_merge(
		array( 'id' => 77, 'active' => 1, 'current_task_id' => 21 ),
		$series_fields
	);

	return $unfold( $service->build_calendar( $task, 'https://example.test/tasks/?open_task=' . (int) $task->id, $series ) );
};
$uid_of = static function ( $body ) {
	return 1 === preg_match( '/UID:([^\r\n]+)/', (string) $body, $matches ) ? $matches[1] : null;
};

// Active series, current open occurrence: RRULE with the series UID.
$active_export = $make_series_export( array(), array() );
$assert( false !== strpos( $active_export, 'RRULE:FREQ=WEEKLY;INTERVAL=1' ), 'The current occurrence of an active series must carry its RRULE.' );
$assert_same( 'pandatask-recurrence-series-77@example.test', $uid_of( $active_export ), 'A recurring export must use the series UID.' );

// Stopped series: one plain event with the per-task UID, never endless.
$stopped_export = $make_series_export( array(), array( 'active' => 0 ) );
$assert( false === strpos( $stopped_export, 'RRULE:' ), 'A stopped series must export as one plain event.' );
$assert_same( 'pandatask-task-21@example.test', $uid_of( $stopped_export ), 'A plain event must keep the per-task UID.' );

// Completed past occurrence: the series has moved on to a successor, so
// this occurrence exports as one plain event on its own date.
$past_export = $make_series_export(
	array(
		'id'         => 20,
		'status'     => 'done',
		'start_date' => '2026-12-07',
		'deadline'   => '2026-12-07',
	),
	array( 'current_task_id' => 21 )
);
$assert( false === strpos( $past_export, 'RRULE:' ), 'A completed past occurrence must export as one plain event.' );
$assert_same( 'pandatask-task-20@example.test', $uid_of( $past_export ), 'A completed occurrence must keep its per-task UID.' );
$assert( false !== strpos( $past_export, 'DTSTART;VALUE=DATE:20261207' ), 'A completed occurrence must keep its own date.' );

// A completed occurrence that is still marked current (before rollover)
// is likewise not open, so it carries no RRULE either.
$done_current_export = $make_series_export( array( 'status' => 'done' ), array() );
$assert( false === strpos( $done_current_export, 'RRULE:' ), 'A completed current occurrence must not carry an RRULE.' );

// Two successive current occurrences of one series: each export is made
// at a time when that occurrence is the series' current one, and both
// recurring exports share the series UID, so a re-import updates the
// same calendar event instead of adding an overlapping series.
$next_export = $make_series_export(
	array(
		'id'         => 22,
		'start_date' => '2026-12-21',
		'deadline'   => '2026-12-21',
	),
	array( 'current_task_id' => 22 )
);
$assert( false !== strpos( $next_export, 'RRULE:FREQ=WEEKLY;INTERVAL=1' ), 'The next occurrence must carry the RRULE when it becomes current.' );
$assert_same( $uid_of( $active_export ), $uid_of( $next_export ), 'Two occurrences of one series must give the same UID on recurring exports.' );

// A linked task whose series row cannot be verified exports plain.
$unverified_export = $unfold( $service->build_calendar(
	(object) array(
		'id'                   => 23,
		'name'                 => 'Weekly check-in',
		'description'          => '',
		'start_date'           => '2026-12-14',
		'deadline'             => '2026-12-14',
		'is_recurring'         => 1,
		'recurrence_series_id' => 77,
		'status'               => 'pending',
		'recurrence_frequency' => 'weekly',
		'recurrence_interval'  => 1,
	),
	'https://example.test/tasks/?open_task=23'
) );
$assert( false === strpos( $unverified_export, 'RRULE:' ), 'A linked task with no verified series must export as one plain event.' );

// An unlinked legacy recurring task (not yet linked by the setup
// migration) likewise exports as one plain event for this occurrence.
$legacy_export = $unfold( $service->build_calendar(
	(object) array(
		'id'                   => 24,
		'name'                 => 'Weekly check-in',
		'description'          => '',
		'start_date'           => '2026-12-14',
		'deadline'             => '2026-12-14',
		'is_recurring'         => 1,
		'status'               => 'pending',
		'recurrence_frequency' => 'weekly',
		'recurrence_interval'  => 1,
	),
	'https://example.test/tasks/?open_task=24'
) );
$assert( false === strpos( $legacy_export, 'RRULE:' ), 'An unlinked legacy recurring task must export as one plain event.' );

// Expanding the anchor-31 rule against real month lengths must land on
// the clamped dates Pandatask itself would generate.
$expand_monthly_rule = static function ( $body, $year, $month ) {
	if ( ! preg_match( '/BYMONTHDAY=([0-9,]+);BYSETPOS=(-?\d+)/', (string) $body, $rule_match ) ) {
		return null;
	}
	$days_in_month = (int) ( new DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ) ) )->format( 't' );
	$candidates    = array_values( array_filter(
		array_map( 'intval', explode( ',', $rule_match[1] ) ),
		static fn ( $day ) => $day <= $days_in_month
	) );
	$position      = (int) $rule_match[2];
	$index         = $position > 0 ? $position - 1 : count( $candidates ) + $position;
	if ( ! isset( $candidates[ $index ] ) ) {
		return null;
	}

	return sprintf( '%04d-%02d-%02d', $year, $month, $candidates[ $index ] );
};
$anchor_31_body = $make_monthly( 31 );
$assert_same( '2027-02-28', $expand_monthly_rule( $anchor_31_body, 2027, 2 ), 'The anchor-31 rule must clamp February 2027 to the 28th.' );
$assert_same( '2027-03-31', $expand_monthly_rule( $anchor_31_body, 2027, 3 ), 'The anchor-31 rule must keep the 31st where it exists.' );
$assert_same( '2027-04-30', $expand_monthly_rule( $anchor_31_body, 2027, 4 ), 'The anchor-31 rule must clamp April 2027 to the 30th.' );

// Long lines fold at 75 octets, escapes survive folding, and diagram
// source never leaks into the description.
$long_line   = str_repeat( 'word, word; word\\word ', 12 );
$long_body   = $service->build_calendar(
	(object) array(
		'id'          => 13,
		'name'        => 'Long description',
		'description' => '<p>' . $long_line . '</p><figure class="iarf-mermaid"><div class="iarf-mermaid-header"><strong class="iarf-mermaid-title">Review flow</strong></div><pre><code class="language-mermaid">flowchart LR\nA --&gt; B</code></pre></figure>',
		'deadline'    => '2026-12-20',
	),
	''
);
$assert( is_string( $long_body ), 'A long description must produce a calendar body.' );
foreach ( explode( "\r\n", (string) $long_body ) as $physical_line ) {
	$assert( strlen( $physical_line ) <= 75, 'Every folded line must fit in 75 octets.' );
}
$long_unfolded = $unfold( $long_body );
$assert( false !== strpos( $long_unfolded, 'word\, word\; word\\\\word' ), 'Escapes must survive folding.' );
$assert( false !== strpos( $long_unfolded, '[Diagram: Review flow]' ), 'A diagram must keep its label.' );
$assert( false === strpos( $long_unfolded, 'flowchart' ), 'Mermaid source must not leak into the description.' );
$assert( false === strpos( $long_unfolded, '&gt;' ), 'Escaped arrows must not leak into the description.' );

// The handler serves the body as text/calendar to a reader.
$make_handler = static function ( $task, $can_read, $series_for_task = null ) {
	$task_service = new class( $task ) {
		private $task;
		public function __construct( $task ) {
			$this->task = $task;
		}
		public function getTask( $task_id ) {
			unset( $task_id );
			return $this->task;
		}
	};
	$policy = new class( $can_read ) {
		private $can_read;
		public function __construct( $can_read ) {
			$this->can_read = $can_read;
		}
		public function canReadTask( $task_id, $user_id = null ) {
			unset( $task_id, $user_id );
			return $this->can_read;
		}
	};
	$recurrence_repository = new class( $series_for_task ) {
		private $series;
		public function __construct( $series ) {
			$this->series = $series;
		}
		public function findForTask( $task_id ) {
			unset( $task_id );
			return $this->series;
		}
	};

	return new TaskRouteHandler( $task_service, new stdClass(), new stdClass(), new stdClass(), $policy, new stdClass(), new stdClass(), new stdClass(), $recurrence_repository );
};
$make_request = static function ( $id ) {
	return new class( $id ) implements ArrayAccess {
		private $params;
		public function __construct( $id ) {
			$this->params = array( 'id' => $id );
		}
		public function offsetExists( $offset ) {
			return isset( $this->params[ $offset ] );
		}
		public function offsetGet( $offset ) {
			return $this->params[ $offset ] ?? null;
		}
		public function offsetSet( $offset, $value ) {
			$this->params[ $offset ] = $value;
		}
		public function offsetUnset( $offset ) {
			unset( $this->params[ $offset ] );
		}
	};
};

$readable_task = (object) array(
	'id'           => 42,
	'name'         => 'Prepare newsletter',
	'description'  => '<p>One, two; three.</p>',
	'start_date'   => '2026-12-12',
	'deadline'     => '2026-12-15',
	'board_name'   => 'user_8',
	'frontend_url' => 'https://example.test/tasks/?open_task=42',
);
$reader_handler = $make_handler( $readable_task, true );
$response       = $reader_handler->get_task_calendar( $make_request( 42 ) );
$assert( $response instanceof WP_REST_Response, 'A reader must get a calendar response.' );
if ( $response instanceof WP_REST_Response ) {
	$assert_same( 200, $response->get_status(), 'A reader must get status 200.' );
	$assert_same( 'text/calendar; charset=utf-8', $response->get_headers()['Content-Type'] ?? null, 'The response must be text/calendar.' );
	$assert_same( 'attachment; filename="pandatask-task-42.ics"', $response->get_headers()['Content-Disposition'] ?? null, 'The response must download as an .ics file.' );
	$assert( false !== strpos( (string) $response->get_data(), 'BEGIN:VCALENDAR' ), 'The reader response must carry the calendar body.' );
}

// Serving path: WP_REST_Server JSON-encodes a string response body, so
// the calendar route is served raw through rest_pre_serve_request. The
// server sends the response headers before that filter runs; here the
// observable contract is the exact body it writes plus those headers on
// the response it is handed.
$make_route_request = static function ( $route, $method = 'GET' ) {
	return new WP_REST_Request( $route, $method );
};
if ( $response instanceof WP_REST_Response ) {
	ob_start();
	$served = $reader_handler->serve_task_calendar( false, $response, $make_route_request( '/pandatask/v1/tasks/42/calendar' ), new stdClass() );
	$served_output = (string) ob_get_clean();
	$assert( true === $served, 'The calendar route must be served by the raw callback.' );
	$assert_same( $response->get_data(), $served_output, 'The served output must be the exact iCalendar text.' );
	$assert( 0 === strpos( $served_output, 'BEGIN:VCALENDAR' ), 'The served output must start with BEGIN:VCALENDAR, unquoted.' );
	$assert( false !== strpos( $served_output, "\r\n" ), 'The served output must use CRLF line endings.' );
	$assert( false === strpos( $served_output, '\\r\\n' ), 'The served output must not carry literal CR/LF escapes from JSON encoding.' );
	$assert_same( 'text/calendar; charset=utf-8', $response->get_headers()['Content-Type'] ?? null, 'The served response must send the calendar Content-Type.' );
	$assert_same( 'attachment; filename="pandatask-task-42.ics"', $response->get_headers()['Content-Disposition'] ?? null, 'The served response must send the download Content-Disposition.' );

	// Other routes are untouched: no serving, no output.
	ob_start();
	$other_served = $reader_handler->serve_task_calendar( false, $response, $make_route_request( '/pandatask/v1/tasks/42' ), new stdClass() );
	$other_output = (string) ob_get_clean();
	$assert( false === $other_served && '' === $other_output, 'Other routes must not be served raw.' );

	// Errors stay JSON: a non-200 response on this route is left alone.
	$error_response = new WP_REST_Response(
		array( 'code' => 'pandatask_calendar_no_date', 'message' => 'Set a date first.', 'data' => array( 'status' => 400 ) ),
		400
	);
	ob_start();
	$error_served = $reader_handler->serve_task_calendar( false, $error_response, $make_route_request( '/pandatask/v1/tasks/42/calendar' ), new stdClass() );
	$error_output = (string) ob_get_clean();
	$assert( false === $error_served && '' === $error_output, 'Error responses must stay JSON, not raw calendar text.' );

	// HEAD serves headers only, and an already-served response is kept.
	ob_start();
	$head_served = $reader_handler->serve_task_calendar( false, $response, $make_route_request( '/pandatask/v1/tasks/42/calendar', 'HEAD' ), new stdClass() );
	$head_output = (string) ob_get_clean();
	$assert( true === $head_served && '' === $head_output, 'A HEAD calendar request must send no body.' );

	ob_start();
	$already_served = $reader_handler->serve_task_calendar( true, $response, $make_route_request( '/pandatask/v1/tasks/42/calendar' ), new stdClass() );
	$already_output = (string) ob_get_clean();
	$assert( true === $already_served && '' === $already_output, 'An already-served response must not be written twice.' );
}

// The handler looks the series up and hands it to the export: an active
// series' current occurrence carries the RRULE and series UID, a stopped
// series exports one plain event.
$series_task = (object) array(
	'id'                   => 31,
	'name'                 => 'Weekly check-in',
	'description'          => '',
	'start_date'           => '2026-12-14',
	'deadline'             => '2026-12-14',
	'board_name'           => 'user_8',
	'frontend_url'         => 'https://example.test/tasks/?open_task=31',
	'is_recurring'         => 1,
	'recurrence_series_id' => 88,
	'status'               => 'pending',
	'recurrence_frequency' => 'weekly',
	'recurrence_interval'  => 1,
);
$active_handler_response = $make_handler( $series_task, true, (object) array( 'id' => 88, 'active' => 1, 'current_task_id' => 31 ) )->get_task_calendar( $make_request( 31 ) );
$assert( $active_handler_response instanceof WP_REST_Response, 'An active series occurrence must produce a calendar response.' );
if ( $active_handler_response instanceof WP_REST_Response ) {
	$active_body = $unfold( (string) $active_handler_response->get_data() );
	$assert( false !== strpos( $active_body, 'RRULE:FREQ=WEEKLY;INTERVAL=1' ), 'The handler must pass the active series to the export.' );
	$assert( false !== strpos( $active_body, 'UID:pandatask-recurrence-series-88@example.test' ), 'The handler export must use the series UID.' );
}
$stopped_handler_response = $make_handler( $series_task, true, (object) array( 'id' => 88, 'active' => 0, 'current_task_id' => 31 ) )->get_task_calendar( $make_request( 31 ) );
$assert( $stopped_handler_response instanceof WP_REST_Response, 'A stopped series occurrence must still produce a calendar response.' );
if ( $stopped_handler_response instanceof WP_REST_Response ) {
	$stopped_body = $unfold( (string) $stopped_handler_response->get_data() );
	$assert( false === strpos( $stopped_body, 'RRULE:' ), 'The handler must not export a stopped series as endless.' );
	$assert( false !== strpos( $stopped_body, 'UID:pandatask-task-31@example.test' ), 'A stopped series must export with the per-task UID.' );
}

// A non-reader gets 403, whether the policy refuses with an error or false.
$non_reader_handler = $make_handler( $readable_task, false );
$denied             = $non_reader_handler->get_task_calendar( $make_request( 42 ) );
$assert( is_wp_error( $denied ), 'A non-reader must not get a calendar body.' );
if ( is_wp_error( $denied ) ) {
	$assert_same( 403, $denied->get_error_data()['status'] ?? null, 'A non-reader must get 403.' );
}

$error_policy_handler = $make_handler(
	$readable_task,
	new WP_Error( 'rest_forbidden', 'You cannot read this task.', array( 'status' => 403 ) )
);
$denied_error         = $error_policy_handler->get_task_calendar( $make_request( 42 ) );
$assert( is_wp_error( $denied_error ) && 403 === ( $denied_error->get_error_data()['status'] ?? null ), 'A policy refusal must reach the client as 403.' );

// An undated task is a client error, not an empty calendar file.
$undated_handler = $make_handler( (object) array( 'id' => 9, 'name' => 'Undated', 'description' => '', 'board_name' => 'user_8', 'frontend_url' => 'https://example.test/tasks/?open_task=9' ), true );
$undated         = $undated_handler->get_task_calendar( $make_request( 9 ) );
$assert( is_wp_error( $undated ) && 400 === ( $undated->get_error_data()['status'] ?? null ), 'An undated task must answer 400.' );

// The route itself must be registered with task read permission.
$route_source = file_get_contents( dirname( __DIR__ ) . '/src/Http/Rest/V1/RouteRegistrar.php' );
$assert( false !== strpos( (string) $route_source, "'/tasks/(?P<id>\\d+)/calendar'" ), 'The calendar route must be registered.' );
$assert( false !== strpos( (string) $route_source, "'get_task_calendar'" ), 'The calendar route must use the calendar handler.' );
$assert( false !== strpos( (string) $route_source, "'rest_pre_serve_request'" ) && false !== strpos( (string) $route_source, "'serve_task_calendar'" ), 'The calendar route must be served raw through rest_pre_serve_request.' );

if ( ! empty( $failures ) ) {
	fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
	exit( 1 );
}

echo "Task calendar export tests passed.\n";
