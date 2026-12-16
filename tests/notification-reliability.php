<?php

/**
 * Notification reliability checks: one assignment notification per person
 * per save (E-18), buffered update emails to every participant except the
 * actor (E-19), and one scheduled buffered-changes event per task and
 * actor on every scheduling path (E-22).
 *
 * Run with: php tests/notification-reliability.php
 */

namespace Pandatask\Application\Security {
	final class TaskAccessPolicy {
		public function canReadTask( $task_id, $user_id = null ) {
			unset( $task_id, $user_id );
			return true;
		}
	}
}

namespace Pandatask\Application\Task {
	final class TaskService {
		public function getTask( $task_id ) {
			unset( $task_id );
			return $GLOBALS['pandatask_reliability_task'] ?? null;
		}
	}
}

namespace Pandatask\Infrastructure\Notifications {
	final class TaskBoardUrlResolver {
		public static function resolve( $board_name, $task_id = 0 ) {
			return 'https://example.test/tasks/' . rawurlencode( $board_name ) . '/' . (int) $task_id;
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
	}
}

namespace {
	define( 'ABSPATH', dirname( __DIR__ ) );

	if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
		define( 'MINUTE_IN_SECONDS', 60 );
	}
	if ( ! defined( 'DAY_IN_SECONDS' ) ) {
		define( 'DAY_IN_SECONDS', 86400 );
	}

	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error {
			private $code;
			private $message;
			private $data;

			public function __construct( $code, $message = '', $data = null ) {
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

	function __( $text, $domain = null ) {
		unset( $domain );
		return $text;
	}
	function _n( $singular, $plural, $number, $domain = null ) {
		unset( $domain );
		return 1 === (int) $number ? $singular : $plural;
	}
	function absint( $value ) {
		return abs( (int) $value );
	}
	function get_option( $name ) {
		unset( $name );
		return 'admin@example.test';
	}
	function get_bloginfo( $field ) {
		unset( $field );
		return 'Pandatask Test';
	}
	function home_url() {
		return 'https://example.test';
	}
	function get_userdata( $user_id ) {
		return (object) array(
			'ID'           => (int) $user_id,
			'display_name' => 'User ' . (int) $user_id,
			'user_email'   => 'user' . (int) $user_id . '@example.test',
		);
	}
	function esc_html( $value ) {
		return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
	function esc_html__( $text, $domain = null ) {
		return esc_html( __( $text, $domain ) );
	}
	function esc_url( $value ) {
		return (string) $value;
	}
	function apply_filters( $hook, $value ) {
		unset( $hook );
		return $value;
	}
	function wp_mail( $to, $subject, $message, $headers ) {
		$GLOBALS['pandatask_reliability_mail'][] = array(
			'to'      => $to,
			'subject' => $subject,
			'message' => $message,
			'headers' => $headers,
		);
		return true;
	}
	function wp_strip_all_tags( $value, $remove_breaks = false ) {
		$text = strip_tags( (string) $value );
		return $remove_breaks ? preg_replace( '/[\r\n\t ]+/', ' ', $text ) : $text;
	}
	function wp_trim_words( $text, $word_limit = 55, $more = null ) {
		$words = preg_split( '/\s+/', trim( (string) $text ) );
		if ( count( $words ) <= $word_limit ) {
			return trim( (string) $text );
		}
		return implode( ' ', array_slice( $words, 0, $word_limit ) ) . ( null === $more ? '&hellip;' : $more );
	}
	function wp_kses_post( $value ) {
		return (string) $value;
	}
	function wp_json_encode( $data ) {
		return json_encode( $data );
	}
	function add_query_arg( $args, $url ) {
		return $url . '?' . http_build_query( $args );
	}
	function wp_create_nonce( $action ) {
		unset( $action );
		return 'nonce';
	}
	function wp_list_pluck( $list, $field ) {
		return array_map(
			static function ( $item ) use ( $field ) {
				return is_object( $item ) ? ( $item->{$field} ?? null ) : ( $item[ $field ] ?? null );
			},
			(array) $list
		);
	}
	function get_transient( $key ) {
		unset( $key );
		return false;
	}
	function delete_transient( $key ) {
		unset( $key );
		return true;
	}
	function wp_clear_scheduled_hook( $hook, $args = array() ) {
		$remaining = array();
		$removed   = 0;
		foreach ( $GLOBALS['pandatask_reliability_events'] ?? array() as $event ) {
			if ( $event['hook'] === $hook && $event['args'] === $args ) {
				$removed++;
			} else {
				$remaining[] = $event;
			}
		}
		$GLOBALS['pandatask_reliability_events'] = $remaining;
		return $removed;
	}
	function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
		$GLOBALS['pandatask_reliability_events'][] = array(
			'timestamp' => (int) $timestamp,
			'hook'      => $hook,
			'args'      => $args,
		);
		return true;
	}
	function buddypress() {
		return true;
	}
	function bp_is_active( $component ) {
		return 'notifications' === $component;
	}
	function bp_core_current_time() {
		return gmdate( 'Y-m-d H:i:s' );
	}
	function bp_notifications_add_notification( $args ) {
		$GLOBALS['pandatask_reliability_bp_notifications'][] = $args;
		return count( $GLOBALS['pandatask_reliability_bp_notifications'] );
	}

	class BP_Notifications_Notification {
		public static function get( $args = array() ) {
			return array( (object) array( 'id' => (int) ( $args['id'] ?? 0 ), 'user_id' => 20 ) );
		}
	}

	require_once dirname( __DIR__ ) . '/src/Application/Task/TaskDescriptionService.php';
	require_once dirname( __DIR__ ) . '/src/Application/Task/TaskRecurrenceMutationCoordinator.php';
	require_once dirname( __DIR__ ) . '/src/Infrastructure/Notifications/EmailNotifier.php';
	require_once dirname( __DIR__ ) . '/src/Infrastructure/Notifications/BuddyPressNotifier.php';
	require_once dirname( __DIR__ ) . '/src/Application/Task/TaskHistoryBufferService.php';
	require_once dirname( __DIR__ ) . '/src/Application/Task/TaskMutationService.php';
	require_once dirname( __DIR__ ) . '/src/Bootstrap/CronRegistrar.php';

	use Pandatask\Application\Task\TaskHistoryBufferService;
	use Pandatask\Application\Task\TaskMutationService;
	use Pandatask\Bootstrap\CronRegistrar;
	use Pandatask\Infrastructure\Notifications\BuddyPressNotifier;

	final class ReliabilityBufferRepository {
		public $rows = array();

		public function findGroupForUpdate( $task_id, $actor_id ) {
			unset( $task_id, $actor_id );
			return $this->rows;
		}

		public function deleteIds( $ids ) {
			unset( $ids );
			return true;
		}

		public function findDueGroups( $limit = 100 ) {
			unset( $limit );
			return array();
		}

		public function append( $task_id, $actor_id, $changes, $comment, $deliver_after ) {
			unset( $task_id, $actor_id, $changes, $comment, $deliver_after );
			return true;
		}
	}

	final class ReliabilityHistoryService {
		public $entries = array();

		public function addEntry( $task_id, $actor_id, $field_changed, $old_value = '', $new_value = '', $change_comment = '' ) {
			$this->entries[] = array( $task_id, $actor_id, $field_changed, $old_value, $new_value, $change_comment );
			return true;
		}
	}

	final class ReliabilityTaskRepository {
		public $task;

		public function findById( $task_id ) {
			unset( $task_id );
			return $this->task;
		}
	}

	final class ReliabilityCronMutationService {
		public $result = false;
		public $calls  = array();

		public function processBufferedChanges( $task_id, $actor_id ) {
			$this->calls[] = array( (int) $task_id, (int) $actor_id );
			return $this->result;
		}
	}

	$failures = array();
	$assert_same = static function ( $expected, $actual, $message ) use ( &$failures ) {
		if ( $expected !== $actual ) {
			$failures[] = $message . ' Expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . '.';
		}
	};
	$assert_true = static function ( $condition, $message ) use ( &$failures ) {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};
	$reset_captures = static function () {
		$GLOBALS['pandatask_reliability_mail']            = array();
		$GLOBALS['pandatask_reliability_bp_notifications'] = array();
		$GLOBALS['pandatask_reliability_events']         = array();
	};
	$mail_for = static function ( $user_id ) {
		$address = 'user' . (int) $user_id . '@example.test';
		return array_values(
			array_filter(
				$GLOBALS['pandatask_reliability_mail'] ?? array(),
				static function ( $mail ) use ( $address ) {
					return $mail['to'] === $address;
				}
			)
		);
	};
	$bp_for = static function ( $user_id, $action = null ) {
		return array_values(
			array_filter(
				$GLOBALS['pandatask_reliability_bp_notifications'] ?? array(),
				static function ( $notification ) use ( $user_id, $action ) {
					if ( (int) $notification['user_id'] !== (int) $user_id ) {
						return false;
					}
					return null === $action || $notification['component_action'] === $action;
				}
			)
		);
	};
	$events_for = static function ( $task_id, $actor_id ) {
		$args = array( (int) $task_id, (int) $actor_id );
		return array_values(
			array_filter(
				$GLOBALS['pandatask_reliability_events'] ?? array(),
				static function ( $event ) use ( $args ) {
					return 'pandatask_process_buffered_changes' === $event['hook'] && $event['args'] === $args;
				}
			)
		);
	};
	$make_buffer_task = static function ( $creator_id, $assignees, $supervisors ) {
		return (object) array(
			'id'                  => 42,
			'name'                => 'Reliability task',
			'description'         => '<p>Review the launch specification.</p>',
			'board_name'          => 'group_test',
			'status'              => 'pending',
			'priority'            => 5,
			'deadline'            => null,
			'creator_id'          => $creator_id,
			'assigned_user_ids'   => $assignees,
			'supervisor_user_ids' => $supervisors,
		);
	};
	$change_row = static function ( $deliver_after ) {
		return (object) array(
			'id'             => 1,
			'changes'        => json_encode( array( array( 'field' => 'deadline', 'from' => '2026-01-01', 'to' => '2026-02-01' ) ) ),
			'change_comment' => '',
			'deliver_after'  => $deliver_after,
		);
	};

	$GLOBALS['pandatask_reliability_task'] = $make_buffer_task( 10, array( 20, 21 ), array( 30 ) );

	// E-18: one email and one in-app notification per person per save.
	try {
		$reset_captures();
		$buffer_repository = new ReliabilityBufferRepository();
		$buffer_service    = new TaskHistoryBufferService( $buffer_repository, new ReliabilityHistoryService(), new ReliabilityTaskRepository() );
		$mutation_service  = new TaskMutationService(
			new stdClass(),
			new stdClass(),
			new stdClass(),
			new stdClass(),
			$buffer_service,
			null,
			new stdClass(),
			new stdClass(),
			new stdClass(),
			new stdClass(),
			null,
			null
		);
		$send_assignment = new ReflectionMethod( $mutation_service, 'sendAssignmentNotifications' );
		$send_assignment->setAccessible( true );
		$send_assignment->invoke(
			$mutation_service,
			42,
			array(
				'assignee'   => array( 'added' => array( 20 => 'User 20', 21 => 'User 21', 99 => 'User 99' ) ),
				'supervisor' => array( 'added' => array( 20 => 'User 20', 22 => 'User 22', 99 => 'User 99' ) ),
			),
			99
		);

		$both_mail = $mail_for( 20 );
		$assert_same( 1, count( $both_mail ), 'E-18: a person added as assignee and supervisor must receive one email.' );
		$assert_true( isset( $both_mail[0] ) && false !== strpos( $both_mail[0]['subject'], 'to and made supervisor of' ), 'E-18: the combined email subject must name both roles.' );
		$assert_true( isset( $both_mail[0] ) && false !== strpos( $both_mail[0]['message'], 'to and made supervisor of' ), 'E-18: the combined email body must name both roles.' );
		$assert_same( 1, count( $bp_for( 20 ) ), 'E-18: a person added as assignee and supervisor must receive one in-app notification.' );
		$assert_same( 1, count( $bp_for( 20, 'task_assignment_and_supervision' ) ), 'E-18: the combined in-app notification must use the combined action.' );

		$assignee_mail = $mail_for( 21 );
		$assert_same( 1, count( $assignee_mail ), 'E-18: an assignee-only person must receive one email.' );
		$assert_true( isset( $assignee_mail[0] ) && false !== strpos( $assignee_mail[0]['subject'], 'assigned to a task' ), 'E-18: an assignee-only email must keep the assignee wording.' );
		$assert_same( 1, count( $bp_for( 21, 'task_assignment' ) ), 'E-18: an assignee-only person must receive one assignment notification.' );

		$supervisor_mail = $mail_for( 22 );
		$assert_same( 1, count( $supervisor_mail ), 'E-18: a supervisor-only person must receive one email.' );
		$assert_true( isset( $supervisor_mail[0] ) && false !== strpos( $supervisor_mail[0]['subject'], 'as supervisor for a task' ), 'E-18: a supervisor-only email must keep the supervisor wording.' );
		$assert_same( 1, count( $bp_for( 22, 'task_supervision' ) ), 'E-18: a supervisor-only person must receive one supervision notification.' );

		$assert_same( 0, count( $mail_for( 99 ) ), 'E-18: the actor must receive no assignment email.' );
		$assert_same( 0, count( $bp_for( 99 ) ), 'E-18: the actor must receive no in-app assignment notification.' );
		$assert_same( 3, count( $GLOBALS['pandatask_reliability_mail'] ), 'E-18: exactly three assignment emails must be sent in this scenario.' );
		$assert_same( 3, count( $GLOBALS['pandatask_reliability_bp_notifications'] ), 'E-18: exactly three in-app assignment notifications must be created in this scenario.' );

		$combined_text = BuddyPressNotifier::format_notifications( 'task_assignment_and_supervision', 42, 99, 1, 'string', 'task_assignment_and_supervision', 'pandatask', 5 );
		$assert_true( false !== strpos( (string) $combined_text, 'and made you its supervisor' ), 'E-18: the combined in-app text must name both roles.' );
		$assert_true( false !== strpos( (string) $combined_text, 'Review the launch specification.' ), 'E-18: the combined in-app text must include the description excerpt.' );
	} catch ( Throwable $exception ) {
		$assert_true( false, 'E-18 threw: ' . $exception->getMessage() );
	}

	// F12-15: an anonymous public bug report (actor 0, the only anonymous
	// creation path) must not trigger mention mail by naming board
	// readers in its description. The assignment notification to the
	// configured assignee still goes out, bounded by the per-address
	// submission budget.
	try {
		$reset_captures();
		$notify_mentions = new ReflectionMethod( $mutation_service, 'notifyNewDescriptionMentions' );
		$notify_mentions->setAccessible( true );
		$notify_mentions->invoke( $mutation_service, 42, 0, '<p>Please ask @[Member](20)</p>', '' );
		$assert_same( 0, count( $GLOBALS['pandatask_reliability_mail'] ), 'F12-15: an anonymous report must not send mention email.' );
		$assert_same( 0, count( $GLOBALS['pandatask_reliability_bp_notifications'] ), 'F12-15: an anonymous report must not send in-app mention notifications.' );

		$reset_captures();
		$send_assignment->invoke(
			$mutation_service,
			42,
			array(
				'assignee'   => array( 'added' => array( 20 => 'User 20' ) ),
				'supervisor' => array( 'added' => array() ),
			),
			0
		);
		$assert_same( 1, count( $mail_for( 20 ) ), 'F12-15: the configured assignee must still receive assignment email for an anonymous report.' );
		$assert_same( 1, count( $bp_for( 20, 'task_assignment' ) ), 'F12-15: the configured assignee must still receive the in-app assignment notification for an anonymous report.' );
	} catch ( Throwable $exception ) {
		$assert_true( false, 'F12-15 threw: ' . $exception->getMessage() );
	}

	// E-19: buffered update emails go to every participant except the actor.
	try {
		$past = gmdate( 'Y-m-d H:i:s', time() - 60 );

		// The creator edits a task with assignees and no supervisors.
		$reset_captures();
		$GLOBALS['pandatask_reliability_task'] = $make_buffer_task( 10, array( 20, 21 ), array() );
		$repository = new ReliabilityBufferRepository();
		$repository->rows = array( $change_row( $past ) );
		$task_repository = new ReliabilityTaskRepository();
		$task_repository->task = $GLOBALS['pandatask_reliability_task'];
		$buffer = new TaskHistoryBufferService( $repository, new ReliabilityHistoryService(), $task_repository );
		$assert_true( true === $buffer->process( 42, 10 ), 'E-19: processing the creator buffer group must succeed.' );
		$assert_same( 1, count( $mail_for( 20 ) ), 'E-19: a creator edit with no supervisors must email the first assignee.' );
		$assert_same( 1, count( $mail_for( 21 ) ), 'E-19: a creator edit with no supervisors must email the second assignee.' );
		$assert_same( 0, count( $mail_for( 10 ) ), 'E-19: the creator actor must receive no buffered update email.' );
		$assert_same( 2, count( $GLOBALS['pandatask_reliability_mail'] ), 'E-19: exactly two buffered update emails must be sent for the creator edit.' );

		// An administrator who is no participant edits a task with everyone.
		$reset_captures();
		$GLOBALS['pandatask_reliability_task'] = $make_buffer_task( 10, array( 20 ), array( 30, 20 ) );
		$repository = new ReliabilityBufferRepository();
		$repository->rows = array( $change_row( $past ) );
		$task_repository = new ReliabilityTaskRepository();
		$task_repository->task = $GLOBALS['pandatask_reliability_task'];
		$buffer = new TaskHistoryBufferService( $repository, new ReliabilityHistoryService(), $task_repository );
		$assert_true( true === $buffer->process( 42, 99 ), 'E-19: processing the administrator buffer group must succeed.' );
		$assert_same( 1, count( $mail_for( 10 ) ), 'E-19: an outside edit must email the creator.' );
		$assert_same( 1, count( $mail_for( 20 ) ), 'E-19: an outside edit must email a person who is both assignee and supervisor once.' );
		$assert_same( 1, count( $mail_for( 30 ) ), 'E-19: an outside edit must email the supervisor.' );
		$assert_same( 0, count( $mail_for( 99 ) ), 'E-19: the outside actor must receive no buffered update email.' );
		$assert_same( 3, count( $GLOBALS['pandatask_reliability_mail'] ), 'E-19: exactly three buffered update emails must be sent for the outside edit.' );

		// A supervisor actor is excluded too.
		$reset_captures();
		$repository = new ReliabilityBufferRepository();
		$repository->rows = array( $change_row( $past ) );
		$task_repository = new ReliabilityTaskRepository();
		$task_repository->task = $GLOBALS['pandatask_reliability_task'];
		$buffer = new TaskHistoryBufferService( $repository, new ReliabilityHistoryService(), $task_repository );
		$assert_true( true === $buffer->process( 42, 30 ), 'E-19: processing the supervisor buffer group must succeed.' );
		$assert_same( 0, count( $mail_for( 30 ) ), 'E-19: a supervisor actor must receive no buffered update email.' );
		$assert_same( 1, count( $mail_for( 10 ) ), 'E-19: a supervisor edit must still email the creator.' );
		$assert_same( 1, count( $mail_for( 20 ) ), 'E-19: a supervisor edit must still email the assignee.' );

		// Nothing is sent when the aggregated change list is empty.
		$reset_captures();
		$repository = new ReliabilityBufferRepository();
		$repository->rows = array(
			(object) array(
				'id'             => 1,
				'changes'        => '[]',
				'change_comment' => '',
				'deliver_after'  => $past,
			),
		);
		$task_repository = new ReliabilityTaskRepository();
		$task_repository->task = $GLOBALS['pandatask_reliability_task'];
		$buffer = new TaskHistoryBufferService( $repository, new ReliabilityHistoryService(), $task_repository );
		$assert_true( true === $buffer->process( 42, 99 ), 'E-19: processing an empty buffer group must succeed.' );
		$assert_same( 0, count( $GLOBALS['pandatask_reliability_mail'] ), 'E-19: no buffered update email must be sent when nothing changed.' );
	} catch ( Throwable $exception ) {
		$assert_true( false, 'E-19 threw: ' . $exception->getMessage() );
	}

	// E-22: scheduling twice through each path leaves one event.
	try {
		$repository = new ReliabilityBufferRepository();
		$buffer = new TaskHistoryBufferService( $repository, new ReliabilityHistoryService(), new ReliabilityTaskRepository() );

		$reset_captures();
		$buffer->schedule( 42, 7 );
		$buffer->schedule( 42, 7 );
		$assert_same( 1, count( $events_for( 42, 7 ) ), 'E-22: scheduling twice through schedule() must leave one event.' );
		$buffer->schedule( 42, 8 );
		$assert_same( 1, count( $events_for( 42, 7 ) ), 'E-22: scheduling for another actor must not clear the first event.' );
		$assert_same( 1, count( $events_for( 42, 8 ) ), 'E-22: scheduling for another actor must leave its own event.' );

		$reset_captures();
		$future = gmdate( 'Y-m-d H:i:s', time() + 600 );
		$repository->rows = array( $change_row( $future ) );
		$assert_true( true === $buffer->process( 42, 7 ), 'E-22: a not-yet-due group must be rescheduled without being processed.' );
		$assert_true( true === $buffer->process( 42, 7 ), 'E-22: a second not-yet-due pass must also reschedule.' );
		$not_yet_due = $events_for( 42, 7 );
		$assert_same( 1, count( $not_yet_due ), 'E-22: rescheduling a not-yet-due group twice must leave one event.' );
		$assert_same( strtotime( $future . ' UTC' ), $not_yet_due[0]['timestamp'] ?? null, 'E-22: the rescheduled event must land at the latest delivery time.' );

		$reset_captures();
		$repository->rows = array();
		$cron_mutation = new ReliabilityCronMutationService();
		$cron_mutation->result = false;
		$cron = new CronRegistrar( $cron_mutation, $buffer );
		$before = time();
		$cron->processBufferedChanges( 42, 7 );
		$cron->processBufferedChanges( 42, 7 );
		$after = time();
		$retry = $events_for( 42, 7 );
		$assert_same( 1, count( $retry ), 'E-22: a failed cron retry scheduled twice must leave one event.' );
		$retry_timestamp = $retry[0]['timestamp'] ?? 0;
		$assert_true( $retry_timestamp >= $before + MINUTE_IN_SECONDS - 1 && $retry_timestamp <= $after + MINUTE_IN_SECONDS, 'E-22: the cron retry must stay one minute out.' );

		$reset_captures();
		$cron_mutation->result = true;
		$cron->processBufferedChanges( 42, 7 );
		$assert_same( 0, count( $events_for( 42, 7 ) ), 'E-22: a successful cron run must schedule no retry.' );
	} catch ( Throwable $exception ) {
		$assert_true( false, 'E-22 threw: ' . $exception->getMessage() );
	}

	// I-20 review: a checklist-only burst records history but sends no mail.
	// A mixed burst mails once and carries the checklist summary line.
	try {
		$before_items = array(
			array( 'id' => 'a', 'text' => 'one', 'checked' => false ),
			array( 'id' => 'b', 'text' => 'two', 'checked' => false ),
		);
		$middle_items = array(
			array( 'id' => 'a', 'text' => 'one', 'checked' => true ),
			array( 'id' => 'b', 'text' => 'two', 'checked' => false ),
		);
		$after_items = array(
			array( 'id' => 'a', 'text' => 'one', 'checked' => true ),
			array( 'id' => 'b', 'text' => 'two', 'checked' => true ),
			array( 'id' => 'c', 'text' => 'three', 'checked' => false ),
		);
		$checklist_row = static function ( $id, $from_items, $to_items, $extra_changes = array() ) use ( $past ) {
			return (object) array(
				'id'             => $id,
				'changes'        => json_encode(
					array_merge(
						array( array( 'field' => 'checklist', 'from' => json_encode( $from_items ), 'to' => json_encode( $to_items ) ) ),
						$extra_changes
					)
				),
				'change_comment' => '',
				'deliver_after'  => $past,
			);
		};

		$GLOBALS['pandatask_reliability_task'] = $make_buffer_task( 10, array( 20, 21 ), array( 30 ) );
		$reset_captures();
		$repository = new ReliabilityBufferRepository();
		$repository->rows = array(
			$checklist_row( 1, $before_items, $middle_items ),
			$checklist_row( 2, $middle_items, $after_items ),
		);
		$history_service = new ReliabilityHistoryService();
		$task_repository = new ReliabilityTaskRepository();
		$task_repository->task = $GLOBALS['pandatask_reliability_task'];
		$buffer = new TaskHistoryBufferService( $repository, $history_service, $task_repository );
		$assert_true( true === $buffer->process( 42, 99 ), 'I-20: processing a checklist-only burst must succeed.' );
		$assert_same( 1, count( $history_service->entries ), 'I-20: a checklist-only burst should still record one aggregated history entry.' );
		$assert_same( 0, count( $GLOBALS['pandatask_reliability_mail'] ), 'I-20: a checklist-only burst must send no participant email.' );

		$reset_captures();
		$repository->rows = array(
			$checklist_row( 1, $before_items, $middle_items, array( array( 'field' => 'name', 'from' => 'Old name', 'to' => 'Middle name' ) ) ),
			$checklist_row( 2, $middle_items, $after_items, array( array( 'field' => 'name', 'from' => 'Middle name', 'to' => 'New name' ) ) ),
		);
		$buffer = new TaskHistoryBufferService( $repository, new ReliabilityHistoryService(), $task_repository );
		$assert_true( true === $buffer->process( 42, 99 ), 'I-20: processing a mixed burst must succeed.' );
		$bodies = array_map(
			static function ( $mail ) {
				return (string) ( $mail['message'] ?? '' );
			},
			$GLOBALS['pandatask_reliability_mail']
		);
		$assert_same( 4, count( $bodies ), 'I-20: a mixed burst should email each other participant once.' );
		foreach ( $bodies as $body ) {
			$assert_true( false !== strpos( $body, 'Name was changed from &quot;Old name&quot; to &quot;New name&quot;.' ), 'I-20: the mixed burst email should cover the name change.' );
			$assert_true( false !== strpos( $body, 'Checklist was updated: checked 2 items, added 1 item.' ), 'I-20: the mixed burst email should carry the checklist summary line.' );
			$assert_true( false === strpos( $body, '[{"id"' ), 'I-20: the aggregated email must not dump the raw checklist JSON.' );
		}
	} catch ( Throwable $exception ) {
		$assert_true( false, 'I-20 checklist email threw: ' . $exception->getMessage() );
	}

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "Notification reliability tests passed.\n";
}
