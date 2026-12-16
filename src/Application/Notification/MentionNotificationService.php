<?php
/**
 * Mention notification service.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Notification;

use Pandatask\Application\Security\TaskAccessPolicy;
use Pandatask\Infrastructure\Notifications\BuddyPressNotifier;
use Pandatask\Infrastructure\Notifications\EmailNotifier;

/**
 * Extracts @mentions from comment and description content and decides who
 * receives a mention notification.
 *
 * Extraction is pure. A mention carries a numeric user id either in
 * react-mentions markup (`@[Display Name](12)`), which is how comments and
 * API or MCP descriptions store mentions, or in a `pandat69-mention`
 * anchor with a `data-user-id` attribute.
 */
final class MentionNotificationService {

	/**
	 * Reader used to check that a mentioned user can read the task.
	 *
	 * @var TaskAccessPolicy
	 */
	private $task_access_policy;

	/**
	 * Create the service with the task read policy.
	 *
	 * @param TaskAccessPolicy|null $task_access_policy Optional read policy.
	 */
	public function __construct( $task_access_policy = null ) {
		$this->task_access_policy = $task_access_policy ? $task_access_policy : new TaskAccessPolicy();
	}

	/**
	 * Extract mentioned user ids from content, once each, in order.
	 *
	 * @param mixed $content Comment text or description HTML.
	 * @return int[]
	 */
	public static function extractMentionedUserIds( $content ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		if ( ! is_string( $content ) || '' === $content ) {
			return array();
		}

		$found = array();

		if ( preg_match_all( '/@\[([^\]]+)\]\((\d+)\)/', $content, $matches, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches[2] as $match ) {
				$found[] = array( (int) $match[1], (int) $match[0] );
			}
		}

		if ( preg_match_all( '/<a\b[^>]*>/i', $content, $tags, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $tags[0] as $tag_match ) {
				$tag = $tag_match[0];

				if ( ! preg_match( '/\bclass\s*=\s*("[^"]*\bpandat69-mention\b[^"]*"|\'[^\']*\bpandat69-mention\b[^\']*\')/i', $tag ) ) {
					continue;
				}

				if (
					preg_match( '/\bdata-user-id\s*=\s*["\'](\d+)["\']/i', $tag, $id_match )
					|| preg_match( '/\bdata-id\s*=\s*["\'](\d+)["\']/i', $tag, $id_match )
				) {
					$found[] = array( (int) $tag_match[1], (int) $id_match[1] );
				}
			}
		}

		usort(
			$found,
			static function ( $left, $right ) {
				return $left[0] <=> $right[0];
			}
		);

		$user_ids = array();
		foreach ( $found as $entry ) {
			$user_id = $entry[1];
			if ( $user_id > 0 && ! in_array( $user_id, $user_ids, true ) ) {
				$user_ids[] = $user_id;
			}
		}

		return $user_ids;
	}

	/**
	 * Extract mentioned user ids that were not mentioned in previous content.
	 *
	 * @param mixed $content Comment text or description HTML.
	 * @param mixed $previous_content Previous comment text or description HTML.
	 * @return int[]
	 */
	public static function extractNewMentionedUserIds( $content, $previous_content = '' ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		$previous_user_ids = self::extractMentionedUserIds( is_string( $previous_content ) ? $previous_content : '' );

		return array_values( array_diff( self::extractMentionedUserIds( $content ), $previous_user_ids ) );
	}

	/**
	 * Keep mentioned users who may be notified about this task.
	 *
	 * The author is never notified about their own mention, each person is
	 * listed once, and only users who can read the task are kept.
	 *
	 * @param int   $task_id Task identifier.
	 * @param array $user_ids Mentioned user ids.
	 * @param int   $author_id User who made the change.
	 * @return int[]
	 */
	public function filterMentionRecipients( $task_id, $user_ids, $author_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		$recipients = array();
		$author_id  = (int) $author_id;

		foreach ( (array) $user_ids as $user_id ) {
			$user_id = (int) $user_id;

			if ( $user_id <= 0 || $user_id === $author_id || in_array( $user_id, $recipients, true ) ) {
				continue;
			}

			if ( true === $this->task_access_policy->canReadTask( (int) $task_id, $user_id ) ) {
				$recipients[] = $user_id;
			}
		}

		return $recipients;
	}

	/**
	 * Notify users newly mentioned in changed content.
	 *
	 * Sends the mention email and the in-app mention notification to each
	 * recipient once. Returns the notified user ids so callers can keep a
	 * mentioned assignee or supervisor from also receiving the generic
	 * comment email for the same change.
	 *
	 * @param int    $task_id Task identifier.
	 * @param int    $author_id User who made the change.
	 * @param mixed  $content New comment text or description HTML.
	 * @param mixed  $previous_content Previous comment text or description HTML.
	 * @param string $context Either 'comment' or 'description'.
	 * @param int    $comment_id Comment identifier when the context is a comment.
	 * @return int[]
	 */
	public function notifyNewMentions( $task_id, $author_id, $content, $previous_content = '', $context = 'comment', $comment_id = 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		if ( ! is_string( $content ) || '' === $content ) {
			return array();
		}

		$context    = 'description' === $context ? 'description' : 'comment';
		$candidates = self::extractNewMentionedUserIds( $content, $previous_content );
		$recipients = $this->filterMentionRecipients( $task_id, $candidates, $author_id );

		if ( empty( $recipients ) ) {
			return array();
		}

		EmailNotifier::send_mention_notification( (int) $task_id, $recipients, (int) $author_id, $content, $context );

		foreach ( $recipients as $user_id ) {
			BuddyPressNotifier::add_mention_notification( (int) $task_id, (int) $user_id, (int) $author_id, $context, (int) $comment_id );
		}

		return $recipients;
	}
}
