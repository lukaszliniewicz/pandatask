<?php
/**
 * Notice to a group's admins when a member leaves with open assigned tasks.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Notification;

use Pandatask\Infrastructure\Notifications\BuddyPressNotifier;
use Pandatask\Infrastructure\Notifications\EmailNotifier;
use Pandatask\Infrastructure\Notifications\TaskBoardUrlResolver;
use Pandatask\Infrastructure\Persistence\TaskRepository;

/**
 * Builds one notice per group admin listing the departing member's open
 * assigned tasks on the group's board (D24, P04-05).
 */
final class GroupMemberTaskNoticeService {

	/**
	 * Maximum tasks listed in one notice.
	 */
	const NOTICE_LIMIT = 20;

	/**
	 * Task repository.
	 *
	 * @var TaskRepository
	 */
	private $task_repository;

	/**
	 * Construct the notice service.
	 *
	 * @param TaskRepository|null $task_repository Optional task repository.
	 */
	public function __construct( $task_repository = null ) {
		$this->task_repository = null !== $task_repository ? $task_repository : new TaskRepository();
	}

	/**
	 * Send one notice to each group administrator when open tasks remain.
	 *
	 * @param int $group_id  Group ID.
	 * @param int $member_id Departed member user ID.
	 * @return void
	 */
	public function notify_admins( $group_id, $member_id ) {
		$group_id  = (int) $group_id;
		$member_id = (int) $member_id;
		if ( $group_id <= 0 || $member_id <= 0 ) {
			return;
		}

		$admin_ids = self::group_admin_ids( $group_id );
		if ( empty( $admin_ids ) ) {
			return;
		}

		$notice = $this->build_notice( $group_id, $member_id );
		if ( null === $notice ) {
			return;
		}

		foreach ( $admin_ids as $admin_id ) {
			if ( $admin_id === $member_id ) {
				continue;
			}
			EmailNotifier::send_group_member_open_tasks_notification( $admin_id, $notice );
			BuddyPressNotifier::add_group_member_open_tasks_notification( $admin_id, $notice );
		}
	}

	/**
	 * Build the notice payload for a member and group.
	 *
	 * @param int $group_id  Group ID.
	 * @param int $member_id Member user ID.
	 * @return array<string,mixed>|null
	 */
	public function build_notice( $group_id, $member_id ) {
		$group_id  = (int) $group_id;
		$member_id = (int) $member_id;
		if ( $group_id <= 0 || $member_id <= 0 ) {
			return null;
		}

		$board_name = 'group_' . $group_id;
		$tasks      = array_values(
			array_filter(
				(array) $this->task_repository->findOpenAssignedTasksOnBoard( $board_name, $member_id, self::NOTICE_LIMIT ),
				'is_object'
			)
		);
		$total      = (int) $this->task_repository->countOpenAssignedTasksOnBoard( $board_name, $member_id );
		if ( empty( $tasks ) || $total <= 0 ) {
			return null;
		}
		$tasks = array_slice( $tasks, 0, self::NOTICE_LIMIT );
		$total = max( $total, count( $tasks ) );

		$items = array();
		foreach ( $tasks as $task ) {
			$task_id = (int) ( $task->id ?? 0 );
			if ( $task_id <= 0 ) {
				continue;
			}
			$url     = TaskBoardUrlResolver::resolve( $board_name, $task_id );
			$items[] = array(
				'id'   => $task_id,
				'name' => (string) ( $task->name ?? '' ),
				'url'  => is_string( $url ) ? $url : '',
			);
		}
		if ( empty( $items ) ) {
			return null;
		}

		$member      = function_exists( 'get_userdata' ) ? get_userdata( $member_id ) : null;
		$member_name = is_object( $member ) && ! empty( $member->display_name )
			? (string) $member->display_name
			: __( 'A member', 'pandatask' );
		$group       = function_exists( 'groups_get_group' ) ? groups_get_group( $group_id ) : null;
		$group_name  = is_object( $group ) && ! empty( $group->name )
			? (string) $group->name
			: __( 'the group', 'pandatask' );
		$board_url   = TaskBoardUrlResolver::resolve( $board_name, 0 );

		return array(
			'group_id'    => $group_id,
			'member_id'   => $member_id,
			'board_name'  => $board_name,
			'member_name' => $member_name,
			'group_name'  => $group_name,
			'tasks'       => $items,
			'total'       => $total,
			'remaining'   => max( 0, $total - count( $items ) ),
			'board_url'   => is_string( $board_url ) ? $board_url : '',
		);
	}

	/**
	 * Group administrator user IDs.
	 *
	 * @param int $group_id Group ID.
	 * @return array<int,int>
	 */
	public static function group_admin_ids( $group_id ) {
		$group_id = (int) $group_id;
		if ( $group_id <= 0 || ! function_exists( 'groups_get_group_admins' ) ) {
			return array();
		}

		$ids = array();
		foreach ( (array) groups_get_group_admins( $group_id ) as $admin ) {
			$admin_id = is_object( $admin ) ? (int) ( $admin->user_id ?? 0 ) : (int) $admin;
			if ( $admin_id > 0 ) {
				$ids[ $admin_id ] = true;
			}
		}

		return array_keys( $ids );
	}
}
