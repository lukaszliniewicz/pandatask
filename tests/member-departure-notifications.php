<?php
/**
 * Former participants must not receive comment, update or deadline
 * notifications, and existing BuddyPress task notifications must be
 * redacted when their owner can no longer read the task.
 *
 * Run with: php tests/member-departure-notifications.php
 */

namespace Pandatask\Application\Security {
	final class TaskAccessPolicy {
		public function canReadTask( $task_id, $user_id = null ) {
			$task_id = (int) $task_id;
			$user_id = (int) $user_id;
			$GLOBALS['np_policy_calls'][] = array( $task_id, $user_id );
			return in_array( $user_id, $GLOBALS['np_readable'][ $task_id ] ?? array(), true );
		}
	}
}

namespace Pandatask\Application\Task {
	final class TaskService {
		public function getTask( $task_id ) {
			return $GLOBALS['np_tasks'][ (int) $task_id ] ?? null;
		}
	}
}

namespace Pandatask\Infrastructure\Notifications {
	final class TaskBoardUrlResolver {
		public static function resolve( $board_name, $task_id = 0 ) {
			return 'https://example.test/tasks/' . rawurlencode( (string) $board_name ) . '/' . (int) $task_id;
		}
	}
}

namespace Pandatask\Infrastructure\Persistence {
	final class DatabaseContext {
		public static function getDbPrefix() {
			return 'wp_pandat69_';
		}

		public static function beginTransaction() {
			return true;
		}

		public static function commit() {
			return true;
		}

		public static function rollback() {
			return true;
		}

		public static function invalidateTaskCache( $task_id ) {
			unset( $task_id );
		}
	}

	final class DeadlineNotificationRepository {
		public function findApproaching( $today, $limit = 500 ) {
			unset( $today, $limit );
			return array_values( $GLOBALS['np_deadline_tasks'] ?? array() );
		}

		public function findMissed( $today, $limit = 500 ) {
			unset( $today, $limit );
			return array_values( $GLOBALS['np_deadline_tasks'] ?? array() );
		}

		public function findRecipientMap( array $task_ids, array $roles ) {
			unset( $roles );
			$map = array();
			foreach ( $task_ids as $task_id ) {
				$map[ (int) $task_id ] = $GLOBALS['np_deadline_recipients'][ (int) $task_id ] ?? array();
			}
			return $map;
		}

		public function markApproachingSent( $task_id, $deadline ) {
			$GLOBALS['np_marked_approaching'][] = array( (int) $task_id, (string) $deadline );
			return true;
		}

		public function markMissedSent( $task_id, $deadline ) {
			$GLOBALS['np_marked_missed'][] = array( (int) $task_id, (string) $deadline );
			return true;
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__ ) . '/' );
	}
	if ( ! defined( 'MINUTE_IN_SECONDS' ) ) { define( 'MINUTE_IN_SECONDS', 60 ); }
	if ( ! defined( 'HOUR_IN_SECONDS' ) ) { define( 'HOUR_IN_SECONDS', 3600 ); }
	if ( ! defined( 'DAY_IN_SECONDS' ) ) { define( 'DAY_IN_SECONDS', 86400 ); }
	if ( ! defined( 'YEAR_IN_SECONDS' ) ) { define( 'YEAR_IN_SECONDS', 31536000 ); }

	$GLOBALS['np_policy_calls']          = array();
	$GLOBALS['np_readable']              = array();
	$GLOBALS['np_tasks']                 = array();
	$GLOBALS['np_mail']                  = array();
	$GLOBALS['np_bp_notifications']      = array();
	$GLOBALS['np_bp_notifications_meta'] = array();
	$GLOBALS['np_notification_owners']   = array();
	$GLOBALS['np_options']               = array();
	$GLOBALS['np_deadline_tasks']        = array();
	$GLOBALS['np_deadline_recipients']   = array();
	$GLOBALS['np_marked_approaching']    = array();
	$GLOBALS['np_marked_missed']         = array();

	function __( $text, $domain = null ) { unset( $domain ); return $text; }
	function _n( $singular, $plural, $number, $domain = null ) { unset( $domain ); return 1 === (int) $number ? $singular : $plural; }
	function absint( $value ) { return abs( (int) $value ); }
	function sanitize_key( $value ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $value ) ) ); }
	function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
	function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
	function esc_html__( $text, $domain = null ) { return esc_html( __( $text, $domain ) ); }
	function esc_url( $value ) { return (string) $value; }
	function wp_kses_post( $value ) { return (string) $value; }
	function wp_strip_all_tags( $value, $remove_breaks = false ) {
		$text = strip_tags( (string) $value );
		return $remove_breaks ? preg_replace( '/[\r\n\t ]+/', ' ', $text ) : $text;
	}
	function wp_trim_words( $text, $limit = 55, $more = null ) {
		$words = preg_split( '/\s+/', trim( (string) $text ) );
		if ( count( $words ) <= $limit ) {
			return trim( (string) $text );
		}
		return implode( ' ', array_slice( $words, 0, $limit ) ) . ( null === $more ? '&hellip;' : $more );
	}
	function wp_list_pluck( $list, $field ) {
		$values = array();
		foreach ( (array) $list as $item ) {
			$values[] = is_object( $item ) ? ( $item->{$field} ?? null ) : ( $item[ $field ] ?? null );
		}
		return $values;
	}
	function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
	function get_userdata( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return false;
		}
		return (object) array(
			'ID'           => $user_id,
			'display_name' => 'User ' . $user_id,
			'user_email'   => 'user' . $user_id . '@example.test',
		);
	}
	function get_current_user_id() { return 1; }
	function get_option( $name, $default = false ) {
		if ( 'admin_email' === $name ) {
			return 'admin@example.test';
		}
		return array_key_exists( $name, $GLOBALS['np_options'] ) ? $GLOBALS['np_options'][ $name ] : $default;
	}
	function update_option( $name, $value, $autoload = null ) { unset( $autoload ); $GLOBALS['np_options'][ $name ] = $value; return true; }
	function delete_option( $name ) { unset( $GLOBALS['np_options'][ $name ] ); return true; }
	function get_bloginfo( $field ) { unset( $field ); return 'Pandatask Test'; }
	function home_url() { return 'https://example.test'; }
	function wp_mail( $to, $subject, $message, $headers = array() ) {
		$GLOBALS['np_mail'][] = compact( 'to', 'subject', 'message', 'headers' );
		return true;
	}
	function apply_filters( $hook, $value, ...$args ) {
		// The site answers for one account only, and is asked with the account's number.
		if ( 'pandatask_account_receives_email' === $hook ) {
			return $value && array( $GLOBALS['np_mail_held_for'] ?? 0 ) !== $args;
		}
		return $value;
	}
	function add_query_arg( $args, $url = '' ) {
		if ( is_array( $args ) ) {
			return $url . ( false === strpos( (string) $url, '?' ) ? '?' : '&' ) . http_build_query( $args );
		}
		$key = func_get_arg( 0 );
		$value = func_get_arg( 1 );
		$url = func_num_args() > 2 ? func_get_arg( 2 ) : '';
		return $url . ( false === strpos( (string) $url, '?' ) ? '?' : '&' ) . rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
	}
	function wp_create_nonce( $action ) { unset( $action ); return 'nonce'; }
	function wp_timezone() { return new DateTimeZone( 'UTC' ); }
	function wp_date( $format ) { return gmdate( (string) $format ); }
	function get_transient( $key ) { unset( $key ); return false; }
	function set_transient( $key, $value, $expiration = 0 ) { unset( $key, $value, $expiration ); return true; }
	function delete_transient( $key ) { unset( $key ); return true; }
	function wp_clear_scheduled_hook( $hook, $args = array() ) { unset( $hook, $args ); }
	function wp_schedule_single_event( $timestamp, $hook, $args = array() ) { unset( $timestamp, $hook, $args ); }
	function buddypress() { return (object) array(); }
	function bp_is_active( $component ) { return 'notifications' === $component; }
	function bp_core_current_time() { return '2026-01-01 00:00:00'; }
	function bp_notifications_add_notification( $args ) {
		$GLOBALS['np_bp_notifications'][] = $args;
		return count( $GLOBALS['np_bp_notifications'] );
	}
	function bp_notifications_update_meta( $notification_id, $key, $value ) {
		$GLOBALS['np_bp_notifications_meta'][ (int) $notification_id ][ $key ] = $value;
		return true;
	}
	function bp_notifications_get_meta( $notification_id, $key, $single = true ) {
		unset( $single );
		return $GLOBALS['np_bp_notifications_meta'][ (int) $notification_id ][ $key ] ?? '';
	}
	class BP_Notifications_Notification {
		public static function get( $args = array() ) {
			$id = (int) ( $args['id'] ?? 0 );
			// Like BuddyPress, is_new defaults to true, so a read notification
			// is found only with is_new => 'both' (or false).
			$is_new = array_key_exists( 'is_new', $args ) ? $args['is_new'] : true;
			$is_read = isset( $GLOBALS['np_notification_read'][ $id ] );
			if ( ( 'both' !== $is_new && ! empty( $is_new ) && $is_read ) || ( ( 0 === $is_new || false === $is_new ) && ! $is_read ) ) {
				return array();
			}
			if ( isset( $GLOBALS['np_notification_owners'][ $id ] ) ) {
				return array( (object) array( 'id' => $id, 'user_id' => (int) $GLOBALS['np_notification_owners'][ $id ] ) );
			}
			return array();
		}
	}

	require_once dirname( __DIR__ ) . '/src/Application/Task/TaskDescriptionService.php';
	require_once dirname( __DIR__ ) . '/src/Infrastructure/Notifications/EmailNotifier.php';
	require_once dirname( __DIR__ ) . '/src/Infrastructure/Notifications/BuddyPressNotifier.php';
	require_once dirname( __DIR__ ) . '/src/Application/Task/TaskHistoryBufferService.php';
	require_once dirname( __DIR__ ) . '/src/Infrastructure/Scheduler/DeadlineNotificationHandler.php';
	require_once dirname( __DIR__ ) . '/src/Application/Comment/CommentService.php';

	use Pandatask\Application\Comment\CommentService;
	use Pandatask\Application\Task\TaskHistoryBufferService;
	use Pandatask\Infrastructure\Notifications\BuddyPressNotifier;
	use Pandatask\Infrastructure\Notifications\EmailNotifier;
	use Pandatask\Infrastructure\Scheduler\DeadlineNotificationHandler;

	final class NPBufferRepository {
		public $rows = array();
		public function findGroupForUpdate( $task_id, $actor_id ) { unset( $task_id, $actor_id ); return $this->rows; }
		public function deleteIds( $ids ) { unset( $ids ); return true; }
		public function findDueGroups( $limit = 100 ) { unset( $limit ); return array(); }
		public function append( $task_id, $actor_id, $changes, $comment, $deliver_after ) { unset( $task_id, $actor_id, $changes, $comment, $deliver_after ); return true; }
	}
	final class NPHistoryService {
		public function addEntry( $task_id, $actor_id, $field_changed, $old_value = '', $new_value = '', $change_comment = '' ) { unset( $task_id, $actor_id, $field_changed, $old_value, $new_value, $change_comment ); return true; }
	}
	final class NPTaskRepository {
		public $task;
		public function findById( $task_id ) { unset( $task_id ); return $this->task; }
	}
	final class NPCommentRepository {
		public function create( $task_id, $user_id, $comment_text ) {
			return (object) array( 'id' => 1, 'task_id' => (int) $task_id, 'user_id' => (int) $user_id, 'comment_text' => (string) $comment_text );
		}
	}

	$failures = array();
	$assert = static function ( $condition, $message ) use ( &$failures ) {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};
	$mail_to = static function () {
		return array_values( array_map( static function ( $mail ) { return (string) $mail['to']; }, $GLOBALS['np_mail'] ) );
	};
	$bp_recipients = static function ( $action ) {
		$ids = array();
		foreach ( $GLOBALS['np_bp_notifications'] as $notification ) {
			if ( $action === $notification['component_action'] ) {
				$ids[] = (int) $notification['user_id'];
			}
		}
		return $ids;
	};
	$task = static function ( $id, $overrides = array() ) {
		return (object) array_merge(
			array(
				'id'                   => (int) $id,
				'name'                 => 'Secret task ' . $id,
				'description'          => '<p>Secret description ' . $id . '</p>',
				'board_name'           => 'group_12',
				'status'               => 'pending',
				'priority'             => 5,
				'deadline'             => gmdate( 'Y-m-d', time() + 2 * DAY_IN_SECONDS ),
				'creator_id'           => 10,
				'assigned_user_ids'    => array( 7, 8 ),
				'supervisor_user_ids'  => array( 9 ),
			),
			$overrides
		);
	};

	// 1. Comment recipients: only task readers receive the email and BP notice.
	$GLOBALS['np_tasks'][42]      = $task( 42 );
	$GLOBALS['np_readable'][42]   = array( 7, 9, 10 );
	$GLOBALS['np_mail']           = array();
	$GLOBALS['np_bp_notifications'] = array();
	try {
		$comment_service = new CommentService(
			new NPCommentRepository(),
			new class { public function notifyNewMentions( $task_id, $actor_id, $comment_text, $previous = '', $context = 'comment', $comment_id = 0 ) { unset( $task_id, $actor_id, $comment_text, $previous, $context, $comment_id ); return array(); } }
		);
		$comment_service->addComment( 42, 10, 'Secret comment body' );
		$assert(
			array( 'user7@example.test', 'user9@example.test' ) === $mail_to(),
			'Comment email recipients must be filtered through TaskAccessPolicy::canReadTask; got ' . json_encode( $mail_to() ) . '.'
		);
		$assert(
			array( 7, 9 ) === $bp_recipients( 'task_comment' ),
			'BuddyPress comment notifications must only be created for task readers; got ' . json_encode( $bp_recipients( 'task_comment' ) ) . '.'
		);
	} catch ( Throwable $error ) {
		$assert( false, 'Comment notification check threw: ' . $error->getMessage() );
	}

	// 2. Buffered update recipients: only task readers receive the update email.
	$GLOBALS['np_tasks'][43]    = $task( 43 );
	$GLOBALS['np_readable'][43] = array( 7, 9 );
	$GLOBALS['np_mail']         = array();
	try {
		$buffer_repo         = new NPBufferRepository();
		$buffer_repo->rows   = array(
			(object) array(
				'id'             => 1,
				'changes'        => json_encode( array( array( 'field' => 'name', 'from' => 'Old', 'to' => 'New' ) ) ),
				'change_comment' => '',
				'deliver_after'  => gmdate( 'Y-m-d H:i:s', time() - 60 ),
			),
		);
		$task_repo           = new NPTaskRepository();
		$task_repo->task     = $GLOBALS['np_tasks'][43];
		$buffer_service      = new TaskHistoryBufferService( $buffer_repo, new NPHistoryService(), $task_repo );
		$buffer_service->process( 43, 10 );
		$assert(
			array( 'user7@example.test', 'user9@example.test' ) === $mail_to(),
			'Update email recipients must be filtered through TaskAccessPolicy::canReadTask; got ' . json_encode( $mail_to() ) . '.'
		);
	} catch ( Throwable $error ) {
		$assert( false, 'Update notification check threw: ' . $error->getMessage() );
	}

	// 3. Approaching and missed deadline recipients.
	$GLOBALS['np_readable'][44] = array( 7, 9 );
	$GLOBALS['np_readable'][45] = array( 7, 9 );
	$task_45 = $task( 45, array( 'deadline' => gmdate( 'Y-m-d', time() - 3 * DAY_IN_SECONDS ) ) );
	$GLOBALS['np_deadline_tasks']      = array( 44 => $task( 44 ) );
	$GLOBALS['np_deadline_recipients'] = array( 44 => array( 7, 8, 9 ) );
	$GLOBALS['np_mail']                 = array();
	$GLOBALS['np_bp_notifications']     = array();
	$GLOBALS['np_marked_approaching']   = array();
	try {
		DeadlineNotificationHandler::checkApproachingDeadlines();
		$assert(
			array( 'user7@example.test', 'user9@example.test' ) === $mail_to(),
			'Approaching deadline email recipients must be filtered through TaskAccessPolicy::canReadTask; got ' . json_encode( $mail_to() ) . '.'
		);
		$assert(
			array( 7, 9 ) === $bp_recipients( 'task_deadline' ),
			'Approaching deadline BuddyPress recipients must be filtered through TaskAccessPolicy::canReadTask; got ' . json_encode( $bp_recipients( 'task_deadline' ) ) . '.'
		);
		$assert( array( array( 44, $GLOBALS['np_deadline_tasks'][44]->deadline ) ) === $GLOBALS['np_marked_approaching'], 'Approaching deadline should still be marked sent after skipping unreadable recipients.' );
	} catch ( Throwable $error ) {
		$assert( false, 'Approaching deadline check threw: ' . $error->getMessage() );
	}

	$GLOBALS['np_deadline_tasks']      = array( 45 => $task_45 );
	$GLOBALS['np_deadline_recipients'] = array( 45 => array( 7, 8, 9 ) );
	$GLOBALS['np_mail']                = array();
	$GLOBALS['np_marked_missed']       = array();
	try {
		DeadlineNotificationHandler::checkMissedDeadlines();
		$assert(
			array( 'user7@example.test', 'user9@example.test' ) === $mail_to(),
			'Missed deadline email recipients must be filtered through TaskAccessPolicy::canReadTask; got ' . json_encode( $mail_to() ) . '.'
		);
		$assert( array( array( 45, $task_45->deadline ) ) === $GLOBALS['np_marked_missed'], 'Missed deadline should still be marked sent after skipping unreadable recipients.' );
	} catch ( Throwable $error ) {
		$assert( false, 'Missed deadline check threw: ' . $error->getMessage() );
	}

	// A site holds email back for one account: nobody else is affected, the notification in the site stays,
	// and the reminder is settled instead of being tried again as a failure.
	$GLOBALS['np_mail_held_for'] = 9;
	foreach ( array( 'checkApproachingDeadlines' => array( 44, 'np_marked_approaching' ), 'checkMissedDeadlines' => array( 45, 'np_marked_missed' ) ) as $check => list( $held_task_id, $marked ) ) {
		$held_task                         = 44 === $held_task_id ? $task( 44 ) : $task_45;
		$GLOBALS['np_deadline_tasks']      = array( $held_task_id => $held_task );
		$GLOBALS['np_deadline_recipients'] = array( $held_task_id => array( 7, 9 ) );
		$GLOBALS['np_mail']                = array();
		$GLOBALS['np_bp_notifications']    = array();
		$GLOBALS[ $marked ]                = array();
		$stats                             = DeadlineNotificationHandler::$check();
		$assert( array( 'user7@example.test' ) === $mail_to(), $check . ': an account whose email is held back must get none; got ' . json_encode( $mail_to() ) . '.' );
		$assert( 0 === $stats['email_failures'], $check . ': an email held back on purpose is not a failure.' );
		$assert( array( array( $held_task_id, $held_task->deadline ) ) === $GLOBALS[ $marked ], $check . ': the reminder is settled, so it is not tried again.' );
		if ( 44 === $held_task_id ) {
			$assert( array( 7, 9 ) === $bp_recipients( 'task_deadline' ), 'The notification inside the site is not affected by held email.' );
		}
	}
	unset( $GLOBALS['np_mail_held_for'] );

	// 4. Existing BuddyPress task notifications are redacted for a former reader.
	$GLOBALS['np_tasks'][46]      = $task( 46 );
	$GLOBALS['np_readable'][46]   = array( 7 );
	$GLOBALS['np_notification_owners'] = array();
	$actions = array(
		'task_assignment',
		'task_comment',
		'task_mention',
		'task_description_mention',
		'task_deadline',
		'task_supervision',
		'task_assignment_and_supervision',
	);
	$next_notification_id = 500;
	foreach ( $actions as $action ) {
		$notification_id = $next_notification_id++;
		$GLOBALS['np_notification_owners'][ $notification_id ] = 8;
		try {
			$formatted = BuddyPressNotifier::format_notifications( $action, 46, 10, 1, 'string', $action, 'pandatask', $notification_id );
			$assert( is_string( $formatted ), 'Unreadable BP notification for ' . $action . ' must return a string.' );
			if ( is_string( $formatted ) ) {
				$assert( false === strpos( $formatted, 'Secret task 46' ) && false === strpos( $formatted, 'Secret description 46' ) && false === strpos( $formatted, 'tasks/group_12' ), 'Unreadable BP notification for ' . $action . ' must not expose task details or link; got ' . $formatted . '.' );
				$assert( false !== stripos( $formatted, 'no longer available' ), 'Unreadable BP notification for ' . $action . ' must be replaced by the redaction text; got ' . $formatted . '.' );
			}
		} catch ( Throwable $error ) {
			$assert( false, 'BP notification redaction for ' . $action . ' threw: ' . $error->getMessage() );
		}
	}
	$readable_notification_id = $next_notification_id++;
	$GLOBALS['np_notification_owners'][ $readable_notification_id ] = 7;
	$readable_formatted = BuddyPressNotifier::format_notifications( 'task_assignment', 46, 10, 1, 'string', 'task_assignment', 'pandatask', $readable_notification_id );
	$assert( false !== strpos( (string) $readable_formatted, 'Secret task 46' ), 'A readable owner must still see the task notification text; got ' . (string) $readable_formatted . '.' );
	$assert( false !== strpos( (string) $readable_formatted, 'tasks/group_12/46' ), 'A readable owner must still receive the task notification link; got ' . (string) $readable_formatted . '.' );
	$read_notification_id = $next_notification_id++;
	$GLOBALS['np_notification_owners'][ $read_notification_id ] = 7;
	$GLOBALS['np_notification_read'][ $read_notification_id ]   = true;
	$read_formatted = BuddyPressNotifier::format_notifications( 'task_assignment', 46, 10, 1, 'string', 'task_assignment', 'pandatask', $read_notification_id );
	$assert( false !== strpos( (string) $read_formatted, 'Secret task 46' ), 'A notification the readable owner has already read must keep its task text; got ' . (string) $read_formatted . '.' );
	$unreadable_array_id = $next_notification_id++;
	$GLOBALS['np_notification_owners'][ $unreadable_array_id ] = 8;
	$array_formatted = BuddyPressNotifier::format_notifications( 'task_comment', 46, 10, 1, 'array', 'task_comment', 'pandatask', $unreadable_array_id );
	$assert( is_array( $array_formatted ) && '' === ( $array_formatted['link'] ?? null ) && false === strpos( (string) ( $array_formatted['text'] ?? '' ), 'Secret task 46' ), 'Redacted object-format notifications must have no link and no task details.' );

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "Member departure notification tests passed.\n";
}
