<?php

namespace Pandatask\Integration\BuddyPress;

use Pandatask\Application\Board\BoardService;
use Pandatask\Application\Notification\GroupMemberTaskNoticeService;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\WorkLogShareRepository;

final class BuddyPressRegistrar {

	/**
	 * Board service.
	 *
	 * @var BoardService
	 */
	private $board_service;

	/**
	 * Board activity projector.
	 *
	 * @var BoardActivityProjector
	 */
	private $board_activity_projector;

	/**
	 * Group member departure notice service.
	 *
	 * @var GroupMemberTaskNoticeService|null
	 */
	private $group_member_notice_service;

	/**
	 * Departures seen during this request, processed once at shutdown.
	 *
	 * @var array<string,int[]>
	 */
	private $pending_departures = array();

	/**
	 * Whether the shutdown processor is registered for this request.
	 *
	 * @var bool
	 */
	private $departure_processor_registered = false;

	/**
	 * Construct the BuddyPress registrar.
	 *
	 * @param BoardService|null                 $board_service Board service.
	 * @param BoardActivityProjector|null       $board_activity_projector Activity projector.
	 * @param GroupMemberTaskNoticeService|null $group_member_notice_service Departure notice service.
	 */
	public function __construct( $board_service = null, $board_activity_projector = null, $group_member_notice_service = null ) {
		$this->board_service               = null !== $board_service ? $board_service : new BoardService();
		$this->board_activity_projector    = null !== $board_activity_projector ? $board_activity_projector : new BoardActivityProjector();
		$this->group_member_notice_service = $group_member_notice_service;
	}

    public function register() {
        $this->board_activity_projector->register();
        add_action( 'plugins_loaded', array( $this, 'loadIntegrations' ), 20 );
        add_action( 'bp_loaded', array( $this, 'registerCacheHooks' ) );
    }

    public function loadIntegrations() {
        if ( ! BuddyPressSupport::isLoaded() ) {
            return;
        }

        BuddyPressBootstrap::get_instance();
        ProfileTasksPage::get_instance();
    }

    public function registerCacheHooks() {
        if ( ! BuddyPressSupport::isGroupsActive() ) {
            return;
        }

        add_action( 'groups_group_details_updated', array( $this, 'clearGroupBoardNameCache' ), 10, 1 );
		add_action( 'groups_group_details_updated', array( $this, 'clearAllBoardNamesCache' ) );
		add_action( 'groups_group_after_save', array( $this, 'clearGroupBoardNameCacheAfterSave' ), 10, 1 );
        add_action( 'groups_group_created', array( $this, 'clearAllBoardNamesCache' ) );
		add_action( 'groups_delete_group', array( $this, 'clearGroupBoardNameCache' ), 10, 1 );
        add_action( 'groups_delete_group', array( $this, 'clearAllBoardNamesCache' ) );
        add_action( 'groups_join_group', array( $this, 'clearWritableBoardsCache' ), 10, 2 );
		add_action( 'groups_leave_group', array( $this, 'handleLeaveGroup' ), 10, 2 );
		add_action( 'groups_member_after_remove', array( $this, 'handleMemberAfterRemove' ), 10, 1 );
		add_action( 'group_member_banned', array( $this, 'handleMemberBanned' ), 10, 2 );
		add_action( 'groups_member_after_save', array( $this, 'handleMemberAfterSave' ), 10, 1 );
        add_action( 'groups_delete_group', array( $this, 'deleteWorkLogSharesForGroup' ), 10, 1 );
    }

    public function clearGroupBoardNameCache( $group_id ) {
        $this->board_service->clearGroupBoardNameCache( $group_id );
    }

	/**
	 * Clear board name caches after a group save, when BuddyPress may
	 * pass a group ID, a group object or a group array.
	 *
	 * @param mixed $group Group ID or group data passed by BuddyPress.
	 */
	public function clearGroupBoardNameCacheAfterSave( $group ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase integration API.
		$group_id = 0;
		if ( is_object( $group ) && isset( $group->id ) ) {
			$group_id = (int) $group->id;
		} elseif ( is_array( $group ) && isset( $group['id'] ) ) {
			$group_id = (int) $group['id'];
		} elseif ( is_numeric( $group ) ) {
			$group_id = (int) $group;
		}
		$this->clearGroupBoardNameCache( $group_id );
		$this->clearAllBoardNamesCache();
	}

	public function clearAllBoardNamesCache() {
		delete_transient( 'pandat69_all_board_names_v3' );
		delete_transient( 'pandat69_all_board_names_v2' );
		delete_transient( 'pandat69_all_board_names' );
	}

	public function clearWritableBoardsCache( $group_id, $user_id ) {
		unset( $group_id );
		$user_id = (int) $user_id;
		if ( $user_id > 0 ) {
			foreach ( array( 'pandat69_writable_boards_v2_' . $user_id, 'pandat69_writable_boards_' . $user_id ) as $transient_key ) {
				try {
					delete_transient( $transient_key );
				} catch ( \Throwable $exception ) {
					unset( $exception );
				}
			}
			try {
				DatabaseContext::invalidateUserCache( $user_id );
			} catch ( \Throwable $exception ) {
				unset( $exception );
			}
		}
	}

	/**
	 * Handle a successful leave from groups_leave_group.
	 *
	 * @param int $group_id Group ID.
	 * @param int $user_id  User ID.
	 * @return void
	 */
	public function handleLeaveGroup( $group_id, $user_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$this->handleMemberDeparted( $group_id, $user_id );
	}

	/**
	 * Handle a successful BP_Groups_Member::remove() through any caller.
	 *
	 * @param mixed $membership BP_Groups_Member object.
	 * @return void
	 */
	public function handleMemberAfterRemove( $membership ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		if ( ! is_object( $membership ) ) {
			return;
		}
		$this->handleMemberDeparted( (int) ( $membership->group_id ?? 0 ), (int) ( $membership->user_id ?? 0 ) );
	}

	/**
	 * Handle a successful ban through groups_ban_member (user_id, group_id).
	 *
	 * @param int $user_id  User ID.
	 * @param int $group_id Group ID.
	 * @return void
	 */
	public function handleMemberBanned( $user_id, $group_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$this->handleMemberDeparted( $group_id, $user_id );
	}

	/**
	 * Handle a successful BP_Groups_Member::save() that results in a ban.
	 *
	 * This covers WP-CLI and direct BP_Groups_Member::ban() calls, which do
	 * not emit group_member_banned. Joins, promotions and unbans save with
	 * is_banned empty and are ignored.
	 *
	 * @param mixed $membership BP_Groups_Member object.
	 * @return void
	 */
	public function handleMemberAfterSave( $membership ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		if ( ! is_object( $membership ) || empty( $membership->is_banned ) ) {
			return;
		}
		$this->handleMemberDeparted( (int) ( $membership->group_id ?? 0 ), (int) ( $membership->user_id ?? 0 ) );
	}

	/**
	 * Record a departure: clear the member's caches now and leave the rest
	 * (work-log share, activity card, admin notice) to the end of the request.
	 *
	 * A host's group hierarchy may listen to the same BuddyPress hooks and
	 * put a member straight back while they still hold another grant (an
	 * inherited membership, or a reconcile pass), so a removal hook alone
	 * does not prove the person has left by the time the request ends.
	 *
	 * @param int $group_id Group ID.
	 * @param int $user_id  Departed member ID.
	 * @return void
	 */
	public function handleMemberDeparted( $group_id, $user_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$group_id = absint( $group_id );
		$user_id  = absint( $user_id );
		if ( $group_id <= 0 || $user_id <= 0 ) {
			return;
		}

		$key = $group_id . ':' . $user_id;
		if ( isset( $this->pending_departures[ $key ] ) ) {
			return;
		}
		$this->pending_departures[ $key ] = array( $group_id, $user_id );

		try {
			$this->clearWritableBoardsCache( $group_id, $user_id );
		} catch ( \Throwable $exception ) {
			unset( $exception );
		}

		if ( ! $this->departure_processor_registered ) {
			$this->departure_processor_registered = true;
			add_action( 'shutdown', array( $this, 'processPendingDepartures' ), 0 );
		}
	}

	/**
	 * Run the departure side effects for members still gone at shutdown.
	 *
	 * @return void
	 */
	public function processPendingDepartures() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$pending                  = $this->pending_departures;
		$this->pending_departures = array();

		foreach ( $pending as $departure ) {
			list( $group_id, $user_id ) = $departure;
			try {
				if ( $this->isEffectiveMember( $group_id, $user_id ) ) {
					continue;
				}
			} catch ( \Throwable $exception ) {
				unset( $exception );
			}
			try {
				$this->deleteWorkLogShareForUserGroup( $group_id, $user_id );
			} catch ( \Throwable $exception ) {
				unset( $exception );
			}
			try {
				$this->board_activity_projector->scrub_departed_member_activity( $group_id, $user_id );
			} catch ( \Throwable $exception ) {
				unset( $exception );
			}
			try {
				$this->notifyAdminsOfDepartedMember( $group_id, $user_id );
			} catch ( \Throwable $exception ) {
				unset( $exception );
			}
		}
	}

	/**
	 * Whether the user is a confirmed, unbanned member of the group now,
	 * read from BuddyPress's members table rather than its caches.
	 *
	 * @param int $group_id Group ID.
	 * @param int $user_id  User ID.
	 * @return bool
	 */
	private function isEffectiveMember( $group_id, $user_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		global $wpdb;
		if ( ! function_exists( 'buddypress' ) || ! is_object( $wpdb ) ) {
			return false;
		}
		$bp    = buddypress();
		$table = (string) ( $bp->groups->table_name_members ?? '' );
		if ( '' === $table ) {
			return false;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- BuddyPress names its own table; the cache is what this check must bypass.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE group_id = %d AND user_id = %d AND is_confirmed = 1 AND is_banned = 0 LIMIT 1",
				(int) $group_id,
				(int) $user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return ! empty( $found );
	}

	/**
	 * Tell group administrators about open tasks still assigned to a
	 * departing member (D24, P04-05).
	 *
	 * @param int $group_id  Group ID.
	 * @param int $user_id   Departed member ID.
	 * @return void
	 */
	public function notifyAdminsOfDepartedMember( $group_id, $user_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Preserve the established camelCase integration API.
		try {
			$service = $this->group_member_notice_service;

			if ( null === $service ) {
				$service                           = new GroupMemberTaskNoticeService();
				$this->group_member_notice_service = $service;
			}
			$service->notify_admins( (int) $group_id, (int) $user_id );
		} catch ( \Throwable $exception ) {
			unset( $exception );
		}
	}

    /**
     * BuddyPress emits its leave, remove, and ban hooks as
     * ($group_id, $user_id).
     */
    public function deleteWorkLogShareForUserGroup( $group_id, $user_id ) {
        $group_id = absint( $group_id );
        $user_id  = absint( $user_id );

        if ( $group_id > 0 && $user_id > 0 ) {
            WorkLogShareRepository::deleteForUserGroup( $user_id, $group_id );
        }
    }

    public function deleteWorkLogSharesForGroup( $group_id ) {
        $group_id = absint( $group_id );

        if ( $group_id > 0 ) {
            WorkLogShareRepository::deleteForGroup( $group_id );
        }
    }
}
