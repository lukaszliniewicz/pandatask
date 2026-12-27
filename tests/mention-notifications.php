<?php

/**
 * Mention extraction and notification recipient checks.
 *
 * Run with: php tests/mention-notifications.php
 */

namespace Pandatask\Application\Task {
	final class TaskService {
		public function getTask( $task_id ) {
			unset( $task_id );
			return $GLOBALS['pandatask_mention_task'] ?? null;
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

namespace Pandatask\Application\Security {
	final class TaskAccessPolicy {
		public function __construct( ...$args ) {
			unset( $args );
		}

		public function canReadTask( $task_id, $user_id = null ) {
			unset( $task_id );
			return in_array( (int) $user_id, $GLOBALS['pandatask_mention_readable_user_ids'] ?? array(), true );
		}
	}
}

namespace Pandatask\Infrastructure\Persistence {
	final class DatabaseContext {
		public static function invalidateTaskCache( $task_id ) {
			$GLOBALS['pandatask_mention_cache_invalidations'][] = (int) $task_id;
		}
	}
}

namespace {
	define( 'ABSPATH', dirname( __DIR__ ) );

	function __( $text, $domain = null ) {
		unset( $domain );
		return $text;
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
	function get_current_user_id() {
		return (int) ( $GLOBALS['pandatask_mention_current_user_id'] ?? 1 );
	}
	function esc_html( $value ) {
		return htmlspecialchars( (string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}
	function esc_url( $value ) {
		return (string) $value;
	}
	function apply_filters( $hook, $value ) {
		unset( $hook );
		return $value;
	}
	function wp_mail( $to, $subject, $message, $headers ) {
		$GLOBALS['pandatask_mention_mail'][] = array(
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
	function add_query_arg( $args, $url ) {
		return $url . '?' . http_build_query( $args );
	}
	function wp_create_nonce( $action ) {
		unset( $action );
		return 'nonce';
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
		$GLOBALS['pandatask_mention_bp_notifications'][] = $args;
		return count( $GLOBALS['pandatask_mention_bp_notifications'] );
	}
	function bp_notifications_update_meta( $notification_id, $meta_key, $meta_value ) {
		$GLOBALS['pandatask_mention_bp_meta'][] = array( $notification_id, $meta_key, $meta_value );
		return true;
	}

	class BP_Notifications_Notification {}

	require_once dirname( __DIR__ ) . '/src/Application/Task/TaskDescriptionService.php';
	require_once dirname( __DIR__ ) . '/src/Infrastructure/Notifications/EmailNotifier.php';
	require_once dirname( __DIR__ ) . '/src/Infrastructure/Notifications/BuddyPressNotifier.php';
	require_once dirname( __DIR__ ) . '/src/Application/Notification/MentionNotificationService.php';
	require_once dirname( __DIR__ ) . '/src/Application/Comment/CommentService.php';

	use Pandatask\Application\Comment\CommentService;
	use Pandatask\Application\Notification\MentionNotificationService;
	use Pandatask\Application\Security\TaskAccessPolicy;

	final class MentionTestCommentRepository {
		public $comments = array();
		public $next_id = 101;

		public function create( $task_id, $user_id, $comment_text ) {
			$comment = (object) array(
				'id'           => $this->next_id++,
				'task_id'      => (int) $task_id,
				'user_id'      => (int) $user_id,
				'comment_text' => $comment_text,
			);
			$this->comments[ $comment->id ] = $comment;
			return clone $comment;
		}

		public function findById( $comment_id ) {
			return isset( $this->comments[ $comment_id ] ) ? clone $this->comments[ $comment_id ] : null;
		}

		public function update( $comment_id, $comment_text ) {
			if ( ! isset( $this->comments[ $comment_id ] ) ) {
				return false;
			}
			$this->comments[ $comment_id ]->comment_text = $comment_text;
			return true;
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
		$GLOBALS['pandatask_mention_mail'] = array();
		$GLOBALS['pandatask_mention_bp_notifications'] = array();
		$GLOBALS['pandatask_mention_bp_meta'] = array();
	};
	$mail_for = static function ( $user_id ) {
		$address = 'user' . (int) $user_id . '@example.test';
		return array_values(
			array_filter(
				$GLOBALS['pandatask_mention_mail'] ?? array(),
				static function ( $mail ) use ( $address ) {
					return $mail['to'] === $address;
				}
			)
		);
	};
	$bp_for = static function ( $user_id, $action = null ) {
		return array_values(
			array_filter(
				$GLOBALS['pandatask_mention_bp_notifications'] ?? array(),
				static function ( $notification ) use ( $user_id, $action ) {
					if ( (int) $notification['user_id'] !== (int) $user_id ) {
						return false;
					}
					return null === $action || $notification['component_action'] === $action;
				}
			)
		);
	};

	$GLOBALS['pandatask_mention_readable_user_ids'] = array( 1, 2, 3, 5, 6, 8 );
	$GLOBALS['pandatask_mention_current_user_id'] = 1;
	$GLOBALS['pandatask_mention_task'] = (object) array(
		'id'                  => 42,
		'name'                => 'Mention task',
		'description'         => '',
		'board_name'          => 'group_test',
		'status'              => 'pending',
		'priority'            => 5,
		'deadline'            => null,
		'assigned_user_ids'   => array( 3, 6 ),
		'supervisor_user_ids' => array( 5 ),
	);
	$reset_captures();

	// Extraction: comment markup.
	$assert_same(
		array( 2, 3 ),
		MentionNotificationService::extractMentionedUserIds( '@[Member](2), again @[Member](2), @[Assignee](3)' ),
		'Comment mentions must be extracted once, in order.'
	);
	$assert_same(
		array(),
		MentionNotificationService::extractMentionedUserIds( 'Plain @Member, a link @[Foo](bar), and user 2.' ),
		'Plain @names and non-numeric targets must not be treated as mentions.'
	);
	$assert_same(
		array(),
		MentionNotificationService::extractMentionedUserIds( '' ),
		'Empty content must have no mentions.'
	);

	// Extraction: description HTML.
	$assert_same(
		array( 2, 8 ),
		MentionNotificationService::extractMentionedUserIds( '<p>Hi <a class="pandat69-mention" data-user-id="2">@Member</a> and @[Other](8)</p>' ),
		'Description mentions must cover mention anchors with a user id and react-mentions markup.'
	);
	$assert_same(
		array(),
		MentionNotificationService::extractMentionedUserIds( '<p><a href="https://example.test/members/member/" class="pandat69-mention">@Member</a></p>' ),
		'A mention anchor without a numeric user id cannot identify a recipient.'
	);
	$assert_same(
		array( 8 ),
		MentionNotificationService::extractNewMentionedUserIds( '@[Member](2) @[Other](8)', '@[Member](2)' ),
		'Only mentions added since the previous text must be new.'
	);

	$mention_service = new MentionNotificationService( new TaskAccessPolicy() );

	// Recipients: member kept, non-reader and author dropped, duplicates dropped.
	$assert_same(
		array( 2 ),
		$mention_service->filterMentionRecipients( 42, array( 2, 4, 1, 2 ), 1 ),
		'Recipient filtering must skip the author, non-readers, and duplicates.'
	);

	// Comment creation through CommentService.
	$repository = new MentionTestCommentRepository();
	$comment_service = new CommentService( $repository, $mention_service );
	$comment = $comment_service->addComment( 42, 1, '@[Member](2) @[Outsider](4) @[Myself](1) @[Assignee](3) please review' );
	$assert_true( false !== $comment, 'Comment creation must return the created comment.' );

	$member_mail = $mail_for( 2 );
	$assert_same( 1, count( $member_mail ), 'A mentioned member must receive one email.' );
	$assert_true( isset( $member_mail[0] ) && false !== strpos( $member_mail[0]['subject'], 'You were mentioned in task' ), 'A mentioned member must receive the mention email.' );
	$assert_same( 1, count( $bp_for( 2, 'task_mention' ) ), 'A mentioned member must receive one in-app mention notification.' );

	$assignee_mail = $mail_for( 3 );
	$assert_same( 1, count( $assignee_mail ), 'A mentioned assignee must receive one email, not a mention and a comment email.' );
	$assert_true( isset( $assignee_mail[0] ) && false !== strpos( $assignee_mail[0]['subject'], 'You were mentioned in task' ), 'A mentioned assignee must receive the mention email instead of the generic comment email.' );
	$assert_same( 1, count( $bp_for( 3, 'task_mention' ) ), 'A mentioned assignee must receive one in-app mention notification.' );
	$assert_same( 0, count( $bp_for( 3, 'task_comment' ) ), 'A mentioned assignee must not also receive the generic in-app comment notification.' );

	$assert_same( 0, count( $mail_for( 4 ) ), 'A mentioned non-member who cannot read the task must receive no email.' );
	$assert_same( 0, count( $bp_for( 4 ) ), 'A mentioned non-member who cannot read the task must receive no in-app notification.' );
	$assert_same( 0, count( $mail_for( 1 ) ), 'The author must receive no email.' );
	$assert_same( 0, count( $bp_for( 1 ) ), 'The author must receive no in-app notification.' );

	foreach ( array( 5, 6 ) as $generic_user_id ) {
		$generic_mail = $mail_for( $generic_user_id );
		$assert_same( 1, count( $generic_mail ), 'User ' . $generic_user_id . ' must receive the generic comment email.' );
		$assert_true( isset( $generic_mail[0] ) && false !== strpos( $generic_mail[0]['subject'], 'New comment on task' ), 'User ' . $generic_user_id . ' must receive the generic comment email subject.' );
		$assert_same( 1, count( $bp_for( $generic_user_id, 'task_comment' ) ), 'User ' . $generic_user_id . ' must receive the in-app comment notification.' );
	}
	$assert_same( 4, count( $GLOBALS['pandatask_mention_mail'] ), 'Comment creation must send exactly four emails in this scenario.' );
	$assert_same( 4, count( $GLOBALS['pandatask_mention_bp_notifications'] ), 'Comment creation must send exactly four in-app notifications in this scenario.' );

	// Comment edit: only the newly added mention is notified.
	$reset_captures();
	$comment_service->updateComment( $comment->id, '@[Member](2) @[Assignee](3) and @[New Person](8)' );
	$assert_same( 1, count( $mail_for( 8 ) ), 'An edit adding a mention must email only the newly mentioned person.' );
	$assert_same( 1, count( $bp_for( 8, 'task_mention' ) ), 'An edit adding a mention must create one in-app mention notification for the new person.' );
	$assert_same( 0, count( $mail_for( 2 ) ), 'An edit must not re-email a person mentioned before the edit.' );
	$assert_same( 0, count( $bp_for( 2 ) ), 'An edit must not re-notify a person mentioned before the edit.' );
	$assert_same( 1, count( $GLOBALS['pandatask_mention_mail'] ), 'An edit adding one mention must send exactly one email.' );
	$assert_same( 1, count( $GLOBALS['pandatask_mention_bp_notifications'] ), 'An edit adding one mention must send exactly one in-app notification.' );

	// Comment edit without a new mention: nobody is notified.
	$reset_captures();
	$comment_service->updateComment( $comment->id, 'Reworded, still @[Member](2) and @[New Person](8)' );
	$assert_same( 0, count( $GLOBALS['pandatask_mention_mail'] ), 'An edit with no new mention must send no email.' );
	$assert_same( 0, count( $GLOBALS['pandatask_mention_bp_notifications'] ), 'An edit with no new mention must send no in-app notification.' );

	// Description save: only newly mentioned readers are notified.
	$reset_captures();
	$description_recipients = $mention_service->notifyNewMentions(
		42,
		1,
		'<p>Now @[Member](2) and <a class="pandat69-mention" data-user-id="8">@New Person</a> and @[Outsider](4)</p>',
		'<p>Previously @[Member](2)</p>',
		'description'
	);
	$assert_same( array( 8 ), $description_recipients, 'A description save must notify only users newly mentioned and able to read the task.' );
	$assert_same( 1, count( $mail_for( 8 ) ), 'A newly mentioned reader must receive one description mention email.' );
	$assert_same( 1, count( $bp_for( 8, 'task_description_mention' ) ), 'A newly mentioned reader must receive one in-app description mention notification.' );
	$assert_same( 0, count( $mail_for( 2 ) ), 'A description save must not re-email a person mentioned in the previous description.' );
	$assert_same( 0, count( $mail_for( 4 ) ), 'A description save must not email a mentioned non-reader.' );

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "Mention notification tests passed.\n";
}
