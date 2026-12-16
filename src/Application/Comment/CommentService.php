<?php

namespace Pandatask\Application\Comment;

use Pandatask\Application\Comment\CommentHtmlRenderer;
use Pandatask\Application\Notification\MentionNotificationService;
use Pandatask\Infrastructure\Notifications\BuddyPressNotifier;
use Pandatask\Infrastructure\Notifications\EmailNotifier;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\CommentRepository;

final class CommentService {

    private $repository;

	/**
	 * Service that notifies users mentioned in comment text.
	 *
	 * @var MentionNotificationService|null
	 */
	private $mention_notification_service;

	/**
	 * Create the service with a comment repository.
	 *
	 * @param CommentRepository|null          $repository Comment repository.
	 * @param MentionNotificationService|null $mention_notification_service Mention notification service.
	 */
	public function __construct( $repository = null, $mention_notification_service = null ) {
		$this->repository = null === $repository ? new CommentRepository() : $repository;

		$this->mention_notification_service = $mention_notification_service;
    }

    public function getComments( $task_id, $task = null ) {
        return $this->repository->findForTask( $task_id, $task );
    }

    public function addComment( $task_id, $user_id, $comment_text ) {
        $comment = $this->repository->create( $task_id, $user_id, $comment_text );

        if ( ! $comment ) {
            return false;
        }

		$comment_id = is_object( $comment ) && isset( $comment->id ) ? (int) $comment->id : 0;

		$mention_recipients = $this->getMentionNotificationService()->notifyNewMentions(
			(int) $task_id,
			(int) $user_id,
			(string) $comment_text,
			'',
			'comment',
			$comment_id
		);

		$comment_recipients = EmailNotifier::send_comment_notification( $task_id, $user_id, $comment_text, $mention_recipients );

		foreach ( (array) $comment_recipients as $recipient_id ) {
			BuddyPressNotifier::add_comment_notification( (int) $task_id, (int) $recipient_id, (int) $user_id );
		}

        $this->invalidateTaskCaches( $task_id );

        return $comment;
    }

    public function canUserManageComment( $comment, $task = null ) {
        return $this->repository->canUserManageComment( $comment, $task );
    }

    public function getComment( $comment_id ) {
		$comment = $this->repository->findById( $comment_id );
		if ( $comment ) {
			$comment->comment_html_rendered = CommentHtmlRenderer::render( $comment->comment_text );
		}
		return $comment;
    }

    public function updateComment( $comment_id, $comment_text ) {
		$previous_comment = $this->repository->findById( $comment_id );

        $result = $this->repository->update( $comment_id, $comment_text );

        if ( $result ) {
            $comment = $this->repository->findById( $comment_id );

            if ( $comment ) {
                $this->invalidateTaskCaches( $comment->task_id );

				if ( $previous_comment ) {
					$editor_id = get_current_user_id();

					if ( ! $editor_id && isset( $previous_comment->user_id ) ) {
						$editor_id = (int) $previous_comment->user_id;
					}

					$this->getMentionNotificationService()->notifyNewMentions(
						(int) $comment->task_id,
						(int) $editor_id,
						(string) $comment_text,
						isset( $previous_comment->comment_text ) ? (string) $previous_comment->comment_text : '',
						'comment',
						(int) $comment_id
					);
				}
            }
        }

        return $result;
    }

    public function deleteComment( $comment_id ) {
        $comment = $this->repository->findById( $comment_id );

        if ( ! $comment ) {
            return false;
        }

        $result = $this->repository->delete( $comment_id );

        if ( $result ) {
            $this->invalidateTaskCaches( $comment->task_id );
        }

        return $result;
    }

    private function invalidateTaskCaches( $task_id ) {
        DatabaseContext::invalidateTaskCache( $task_id );
    }

	/**
	 * Resolve the mention notification service.
	 *
	 * @return MentionNotificationService
	 */
	private function getMentionNotificationService() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase service API.
		if ( ! $this->mention_notification_service ) {
			$this->mention_notification_service = new MentionNotificationService();
		}

		return $this->mention_notification_service;
	}
}
