<?php

namespace Pandatask\Integration\BuddyPress;

use Pandatask\Infrastructure\Notifications\TaskBoardUrlResolver;
use Pandatask\Infrastructure\Persistence\BoardEventRepository;
use Pandatask\Infrastructure\Persistence\DatabaseContext;

final class BoardActivityProjector {

	private const ACTIVITY_TYPE             = 'pandatask_board_activity';
	private const LEGACY_ACTIVITY_TYPE      = 'pandatask_task';
	private const CREATED_META              = 'pandatask_board_created_at';
	private const LAST_EVENT_META           = 'pandatask_board_last_event_at';
	private const MIGRATION_OPTION          = 'pandat69_board_activity_migration_v1';
	private const MIGRATION_PROGRESS_OPTION = 'pandat69_board_activity_migration_progress_v1';
	private const MIGRATION_HOOK            = 'pandatask_migrate_board_activity';
	private const MIGRATION_BATCH_SIZE      = 100;
	private const PUBLIC_REFRESH_OPTION     = 'pandat69_board_activity_public_refresh_v1';
	private const PUBLIC_REFRESH_HOOK       = 'pandatask_refresh_public_board_activity';
	private const AUTHOR_SCRUB_OPTION       = 'pandat69_board_activity_author_scrub_v1';
	private const AUTHOR_SCRUB_HOOK         = 'pandatask_scrub_board_activity_authors';

    private $event_repository;

    public function __construct( $event_repository = null ) {
        $this->event_repository = $event_repository ?: new BoardEventRepository();
    }

    public function register() {
        add_action( 'bp_register_activity_actions', array( $this, 'registerActivityAction' ) );
        add_action( 'pandatask_task_created', array( $this, 'onTaskCreated' ), 10, 3 );
        add_action( 'pandatask_task_changed', array( $this, 'onTaskChanged' ), 10, 6 );
        add_action( 'pandatask_task_deleted', array( $this, 'onTaskDeleted' ), 10, 3 );
        add_action( 'pandatask_group_task_settings_updated', array( $this, 'onGroupSettingsUpdated' ), 10, 2 );
		add_action( 'groups_group_after_save', array( $this, 'onGroupSaved' ) );
		add_action( 'init', array( $this, 'schedulePublicRefresh' ) );
		add_action( self::PUBLIC_REFRESH_HOOK, array( $this, 'refreshPublicGroupActivities' ) );
		add_action( 'init', array( $this, 'schedule_author_scrub' ) );
		add_action( self::AUTHOR_SCRUB_HOOK, array( $this, 'scrub_activity_authors' ) );
		add_action( 'init', array( $this, 'scheduleMigration' ) );
		add_action( self::MIGRATION_HOOK, array( $this, 'runScheduledMigration' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'pandatask migrate-board-activity', array( $this, 'cliMigrateLegacyActivities' ) );
		}
    }

    public function registerActivityAction() {
        if ( function_exists( 'bp_activity_set_action' ) ) {
            bp_activity_set_action(
                'groups',
                self::ACTIVITY_TYPE,
                __( 'Tasks activity', 'pandatask' )
            );
        }
    }

    public function onTaskCreated( $task_id, $task, $actor_id ) {
        if ( ! $task ) {
            return;
        }

        $board_name = (string) ( $task->board_name ?? '' );
        if ( $this->groupIdFromBoard( $board_name ) < 1 ) {
            return;
        }

        $this->recordAndProject(
            $board_name,
            $task,
            (int) $actor_id,
            'task_created',
            true,
            array()
        );
    }

    public function onTaskChanged( $task_id, $before, $after, $changes, $actor_id, $comment ) {
        if ( ! $after ) {
            return;
        }

        $changes = (array) $changes;
        $actor_id = (int) $actor_id;
        $before_board = (string) ( $before->board_name ?? '' );
        $after_board = (string) ( $after->board_name ?? '' );
        $before_group_id = $this->groupIdFromBoard( $before_board );
        $after_group_id = $this->groupIdFromBoard( $after_board );
        $event_data = array(
            'changes' => $this->normalizeChanges( $changes ),
        );
        if ( '' !== trim( (string) $comment ) ) {
            $event_data['comment'] = sanitize_text_field( (string) $comment );
        }

        if ( $before_board !== $after_board ) {
            $event_data['from_board'] = $before_board;
            $event_data['to_board'] = $after_board;

            if ( $before_group_id > 0 ) {
                $this->recordAndProject(
                    $before_board,
                    $after,
                    $actor_id,
                    'task_moved_out',
                    true,
                    $event_data
                );
            }

            if ( $after_group_id > 0 ) {
                $this->recordAndProject(
                    $after_board,
                    $after,
                    $actor_id,
                    'task_moved_in',
                    true,
                    $event_data
                );
            }
            return;
        }

        if ( $after_group_id < 1 || empty( $changes ) ) {
            return;
        }

        $event_type = $this->eventTypeForChange( $before, $after, $changes );
        $promote = $this->shouldPromote( $after, $before, $changes );
        $this->recordAndProject( $after_board, $after, $actor_id, $event_type, $promote, $event_data );
    }

    public function onTaskDeleted( $task_id, $task, $actor_id ) {
        if ( ! $task ) {
            return;
        }

        $board_name = (string) ( $task->board_name ?? '' );
        if ( $this->groupIdFromBoard( $board_name ) < 1 ) {
            return;
        }

        $this->recordAndProject(
            $board_name,
            $task,
            (int) $actor_id,
            'task_deleted',
            true,
            array()
        );
    }

    public function onGroupSettingsUpdated( $group_id, $settings ) {
        $group_id = (int) $group_id;
        if ( $group_id < 1 ) {
            return;
        }

        if ( ! $this->activityEnabled( $group_id ) ) {
            $activity_id = $this->findActivityId( $group_id );
            $this->deleteBoardActivity( $group_id );
            if ( $activity_id > 0 ) {
                do_action(
                    'pandatask_board_activity_projected',
                    $activity_id,
                    'group_' . $group_id,
                    $group_id,
                    'settings_updated',
                    false,
                    get_current_user_id(),
                    0
                );
            }
            return;
        }

        $events = $this->event_repository->getBoardEvents( 'group_' . $group_id, 1 );
        $recorded_at = ! empty( $events[0]->created_at ) ? (string) $events[0]->created_at : gmdate( 'Y-m-d H:i:s' );
        $this->projectBoard( 'group_' . $group_id, 0, false, 'settings_updated', 0, $recorded_at );
    }

	/**
	 * Refresh a group's board activity when the group itself is saved.
	 *
	 * A group that becomes public must not keep a card naming member-only
	 * tasks until its next task event (P13-02, 16 Dec 2026). Only an existing
	 * card is refreshed: saving a group never creates one.
	 *
	 * @param object $group BuddyPress group being saved.
	 * @return void
	 */
	public function onGroupSaved( $group ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$group_id = (int) ( $group->id ?? 0 );
		if ( $group_id < 1 || $this->findActivityId( $group_id ) < 1 ) {
			return;
		}
		$this->onGroupSettingsUpdated( $group_id, array() );
	}

	/**
	 * Queue the one-off refresh of cards public groups already have.
	 *
	 * @return void
	 */
	public function schedulePublicRefresh() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		if ( ! BuddyPressSupport::isGroupsActive() || '1' === (string) get_option( self::PUBLIC_REFRESH_OPTION, '0' ) ) {
			return;
		}
		if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( self::PUBLIC_REFRESH_HOOK ) ) {
			return;
		}
		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( time(), self::PUBLIC_REFRESH_HOOK );
		}
	}

	/**
	 * Re-project every public group's existing card without task details, once.
	 *
	 * @return int Cards refreshed.
	 */
	public function refreshPublicGroupActivities() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$refreshed = 0;
		if ( function_exists( 'buddypress' ) ) {
			$bp = buddypress();
			if ( ! empty( $bp->activity->table_name ) ) {
				global $wpdb;
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One-off pass; BuddyPress names its own table.
				$group_ids = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT item_id FROM {$bp->activity->table_name}
						 WHERE component = 'groups'
						   AND type = %s",
						self::ACTIVITY_TYPE
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				foreach ( (array) $group_ids as $group_id ) {
					if ( ! $this->showsTaskDetails( (int) $group_id ) ) {
						$this->onGroupSettingsUpdated( (int) $group_id, array() );
						++$refreshed;
					}
				}
			}
		}
		update_option( self::PUBLIC_REFRESH_OPTION, '1', false );

		return $refreshed;
	}

	/**
	 * Queue the one-off removal of member actors from existing board activity cards.
	 *
	 * @return void
	 */
	public function schedule_author_scrub() {
		if ( ! BuddyPressSupport::isGroupsActive() || '1' === (string) get_option( self::AUTHOR_SCRUB_OPTION, '0' ) ) {
			return;
		}
		if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( self::AUTHOR_SCRUB_HOOK ) ) {
			return;
		}
		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( time(), self::AUTHOR_SCRUB_HOOK );
		}
	}

	/**
	 * Reassign existing board cards whose owner is no longer a member.
	 * Legacy pandatask_task rows record what a person did and keep their author.
	 *
	 * Cards whose owner is still a confirmed, unbanned member of the card's
	 * group are left untouched. Reassigned cards use the group's creator when
	 * still an admin, else the lowest-id admin, else the lowest-id member.
	 *
	 * @return int Rows reassigned.
	 */
	public function scrub_activity_authors() {
		if ( ! function_exists( 'buddypress' ) ) {
			return 0;
		}
		$bp = buddypress();
		if ( empty( $bp->activity->table_name ) ) {
			return 0;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- BuddyPress names its own table; every value is prepared.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, user_id, item_id FROM {$bp->activity->table_name}
				 WHERE component = 'groups'
				   AND type = %s",
				self::ACTIVITY_TYPE
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$reassigned = $this->reassign_inactive_activity_owners( (array) $rows );
		update_option( self::AUTHOR_SCRUB_OPTION, '1', false );
		return $reassigned;
	}

	/**
	 * Schedule one continuation while the legacy migration is unfinished.
	 *
	 * The event is a single-event queue: each run processes one batch and
	 * queues the next, so no page load ever carries the whole migration.
	 *
	 * @return void
	 */
	public function scheduleMigration() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		if ( ! BuddyPressSupport::isGroupsActive() ) {
			return;
		}
		if ( '1' === (string) get_option( self::MIGRATION_OPTION, '0' ) ) {
			return;
		}
		$progress = $this->migrationProgress();
		if ( ! empty( $progress['done'] ) ) {
			return;
		}
		if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( self::MIGRATION_HOOK ) ) {
			return;
		}
		if ( function_exists( 'wp_schedule_single_event' ) ) {
			wp_schedule_single_event( time(), self::MIGRATION_HOOK );
		}
	}

	/**
	 * Run one scheduled migration batch and queue the next when needed.
	 *
	 * @return void
	 */
	public function runScheduledMigration() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$result = $this->migrateLegacyActivities();
		if ( empty( $result['done'] ) ) {
			$this->scheduleMigration();
		}
	}

	/**
	 * Drain the legacy migration in batches from WP-CLI.
	 *
	 * @param array $args Positional arguments.
	 * @param array $assoc_args Explicit options.
	 * @return void
	 */
	public function cliMigrateLegacyActivities( $args, $assoc_args ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		unset( $args, $assoc_args );
		for ( $batch = 0; $batch < 10000; $batch++ ) {
			$result = $this->migrateLegacyActivities();
			\WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			if ( ! empty( $result['done'] ) || 0 === (int) $result['processed'] ) {
				break;
			}
		}
	}

	/**
	 * Stored migration progress, with safe defaults for a fresh site.
	 *
	 * @return array{last_date: string, last_id: int, processed: int, done: bool}
	 */
	private function migrationProgress() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$stored = get_option( self::MIGRATION_PROGRESS_OPTION, array() );

		return array(
			'last_date' => is_array( $stored ) && isset( $stored['last_date'] ) ? (string) $stored['last_date'] : '',
			'last_id'   => is_array( $stored ) && isset( $stored['last_id'] ) ? (int) $stored['last_id'] : 0,
			'processed' => is_array( $stored ) && isset( $stored['processed'] ) ? (int) $stored['processed'] : 0,
			'done'      => is_array( $stored ) && ! empty( $stored['done'] ),
		);
	}

	/**
	 * Migrate one bounded batch of legacy per-task activities.
	 *
	 * Batches hold MIGRATION_BATCH_SIZE rows. Progress is recorded in an
	 * option after every batch, so the next cron run or WP-CLI batch resumes
	 * after the last processed activity instead of rescanning from the start.
	 *
	 * @return array{processed: int, total_processed: int, batch_size: int, done: bool, last_id: int}
	 */
	public function migrateLegacyActivities() {
		$progress = $this->migrationProgress();
		if ( '1' === (string) get_option( self::MIGRATION_OPTION, '0' ) || ! empty( $progress['done'] ) ) {
			return array(
				'processed'       => 0,
				'total_processed' => (int) $progress['processed'],
				'batch_size'      => self::MIGRATION_BATCH_SIZE,
				'done'            => true,
				'last_id'         => (int) $progress['last_id'],
			);
		}
		if ( ! BuddyPressSupport::isGroupsActive() || ! function_exists( 'buddypress' ) || ! function_exists( 'bp_activity_delete' ) ) {
			return array(
				'processed'       => 0,
				'total_processed' => (int) $progress['processed'],
				'batch_size'      => self::MIGRATION_BATCH_SIZE,
				'done'            => false,
				'last_id'         => (int) $progress['last_id'],
			);
		}

		global $wpdb;
		$bp = buddypress();
		if ( empty( $bp->activity->table_name ) ) {
			return array(
				'processed'       => 0,
				'total_processed' => (int) $progress['processed'],
				'batch_size'      => self::MIGRATION_BATCH_SIZE,
				'done'            => false,
				'last_id'         => (int) $progress['last_id'],
			);
		}

		$cursor_clause = '' === $progress['last_date']
			? ''
			: 'AND (date_recorded > %s OR (date_recorded = %s AND id > %d))';
		$query_args    = '' === $progress['last_date']
			? array( self::LEGACY_ACTIVITY_TYPE, self::MIGRATION_BATCH_SIZE )
			: array( self::LEGACY_ACTIVITY_TYPE, $progress['last_date'], $progress['last_date'], $progress['last_id'], self::MIGRATION_BATCH_SIZE );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- BuddyPress activity table name comes from the loaded component; every value is prepared.
		$legacy = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The cursor clause interpolated below carries its own placeholders, and the unpacked arguments match them in order.
			$wpdb->prepare(
				"SELECT id, user_id, item_id, secondary_item_id, date_recorded
				 FROM {$bp->activity->table_name}
				 WHERE component = 'groups' AND type = %s
				   " .
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- Fixed cursor clause with only %s and %d placeholders; its values are in the prepared argument list.
				$cursor_clause .
				'
				 ORDER BY date_recorded ASC, id ASC
				 LIMIT %d',
				...$query_args
			)
		);

		$legacy          = is_array( $legacy ) ? $legacy : array();
		$latest_by_board = array();
		$tasks_table     = DatabaseContext::getDbPrefix() . 'tasks';
		$last_date       = (string) $progress['last_date'];
		$last_id         = (int) $progress['last_id'];

		foreach ( $legacy as $activity ) {
			$group_id = (int) $activity->item_id;
			$task_id  = (int) $activity->secondary_item_id;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Pandatask tasks table from DatabaseContext; the task id is prepared.
			$task = $task_id > 0
				? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$tasks_table} WHERE id = %d", $task_id ) )
				: null;

			if ( $group_id > 0 && $task && ! $this->event_repository->hasSourceActivity( (int) $activity->id ) ) {
				$event_type = 'task_created';
				if ( 'done' === (string) ( $task->status ?? '' ) ) {
					$event_type = 'task_completed';
				} elseif ( 'in-progress' === (string) ( $task->status ?? '' ) ) {
					$event_type = 'task_started';
				}
				$this->event_repository->addEvent(
					'group_' . $group_id,
					$task,
					(int) $activity->user_id,
					$event_type,
					true,
					array( 'migrated_from' => self::LEGACY_ACTIVITY_TYPE ),
					(string) $activity->date_recorded,
					(int) $activity->id
				);
			}

			if ( $group_id > 0 ) {
				$board_name = 'group_' . $group_id;
				if ( ! isset( $latest_by_board[ $board_name ] ) || $latest_by_board[ $board_name ]['date'] < (string) $activity->date_recorded ) {
					$latest_by_board[ $board_name ] = array(
						'date'     => (string) $activity->date_recorded,
						'actor_id' => (int) $activity->user_id,
					);
				}
			}

			$last_date = (string) $activity->date_recorded;
			$last_id   = (int) $activity->id;
			bp_activity_delete( array( 'id' => (int) $activity->id ) );
		}

		// Project each touched board from this batch now. A board seen again
		// in a later batch is projected again from that later activity, so the
		// last projection for a board always uses its latest legacy row.
		foreach ( $latest_by_board as $board_name => $latest ) {
			$this->projectBoard(
				$board_name,
				(int) $latest['actor_id'],
				false,
				'migrated',
				0,
				(string) $latest['date']
			);
		}

		$processed_count = count( $legacy );
		$total_processed = (int) $progress['processed'] + $processed_count;
		$done            = $processed_count < self::MIGRATION_BATCH_SIZE;

		update_option(
			self::MIGRATION_PROGRESS_OPTION,
			array(
				'last_date'  => $last_date,
				'last_id'    => $last_id,
				'processed'  => $total_processed,
				'batch_size' => self::MIGRATION_BATCH_SIZE,
				'done'       => $done,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			false
		);

		if ( $done ) {
			update_option( self::MIGRATION_OPTION, '1', false );
		}

		return array(
			'processed'       => $processed_count,
			'total_processed' => $total_processed,
			'batch_size'      => self::MIGRATION_BATCH_SIZE,
			'done'            => $done,
			'last_id'         => $last_id,
		);
	}

    private function recordAndProject( $board_name, $task, $actor_id, $event_type, $promote, array $event_data ) {
        $event_id = $this->event_repository->addEvent(
            $board_name,
            $task,
            $actor_id,
            $event_type,
            $promote,
            $event_data
        );

        if ( ! $event_id ) {
            return 0;
        }

        return $this->projectBoard(
            $board_name,
            $actor_id,
            $promote,
            $event_type,
            (int) ( $task->id ?? 0 ),
            gmdate( 'Y-m-d H:i:s' )
        );
    }

    private function projectBoard( $board_name, $actor_id, $promote, $event_type, $task_id, $recorded_at = null ) {
        if ( ! BuddyPressSupport::isGroupsActive() || ! function_exists( 'bp_activity_add' ) ) {
            return 0;
        }

        $group_id = $this->groupIdFromBoard( $board_name );
        if ( $group_id < 1 ) {
            return 0;
        }

        if ( ! $this->activityEnabled( $group_id ) ) {
            $this->deleteBoardActivity( $group_id );
            return 0;
        }

        $activity_id = $this->findActivityId( $group_id );
        $summary = $this->event_repository->getBoardSummary( $board_name );
        $events = $this->event_repository->getBoardEvents( $board_name, $this->previewCount( $group_id ) );
        $board_url = TaskBoardUrlResolver::resolve( $board_name );
        $action = $this->buildAction( $group_id, $board_url );
        $content = $this->buildContent( $board_name, $summary, $events, $board_url );
        $now = gmdate( 'Y-m-d H:i:s' );
        $recorded_at = $recorded_at ?: $now;

		if ( ! $this->showsTaskDetails( $group_id ) ) {
			$content = $this->buildPublicContent( $board_name, $board_url );
		}

        if ( $activity_id <= 0 ) {
            $activity_id = (int) bp_activity_add(
                array(
					'user_id'           => $actor_id > 0 ? $actor_id : get_current_user_id(),
                    'action'            => $action,
                    'content'           => $content,
                    'component'         => 'groups',
                    'type'              => self::ACTIVITY_TYPE,
                    'item_id'           => $group_id,
                    'secondary_item_id' => 0,
                    'hide_sitewide'     => $this->hideSitewide( $board_name, $group_id ),
                    'recorded_time'     => $promote ? $now : $recorded_at,
                )
            );

            if ( $activity_id <= 0 ) {
                return 0;
            }

            if ( function_exists( 'bp_activity_update_meta' ) ) {
                bp_activity_update_meta( $activity_id, self::CREATED_META, $recorded_at );
                bp_activity_update_meta( $activity_id, self::LAST_EVENT_META, $now );
            }
        } else {
            if ( ! class_exists( 'BP_Activity_Activity' ) ) {
                return 0;
            }

            $activity = new \BP_Activity_Activity( $activity_id );
            if ( empty( $activity->id ) ) {
                return 0;
            }

			$previous_user_id = (int) $activity->user_id;

            $activity->action = $action;
            $activity->content = $content;
            $activity->component = 'groups';
            $activity->type = self::ACTIVITY_TYPE;
            $activity->item_id = $group_id;
            $activity->secondary_item_id = 0;
            $activity->hide_sitewide = $this->hideSitewide( $board_name, $group_id );
            if ( $promote ) {
                $activity->date_recorded = $now;
                if ( $actor_id > 0 ) {
                    $activity->user_id = $actor_id;
                }
            }
            $activity->save();
			$this->clearActivityCaches( $activity, $previous_user_id );

            if ( function_exists( 'bp_activity_update_meta' ) ) {
                bp_activity_update_meta( $activity_id, self::LAST_EVENT_META, $now );
            }
        }

        do_action(
            'pandatask_board_activity_projected',
            $activity_id,
            $board_name,
            $group_id,
            (string) $event_type,
            (bool) $promote,
            (int) $actor_id,
            (int) $task_id
        );

        return $activity_id;
    }

	/**
	 * Reassign a departed member's group activity card to a current group owner.
	 *
	 * The group's creator is preferred when still an admin, otherwise the
	 * lowest-id admin, otherwise the lowest-id member. If the group has no
	 * remaining members the card is left as it is.
	 *
	 * @param int $group_id Group ID.
	 * @param int $user_id  Departed member ID.
	 * @return void
	 */
	public function scrub_departed_member_activity( $group_id, $user_id ) {
		$group_id = (int) $group_id;
		$user_id  = (int) $user_id;
		if ( $group_id < 1 || $user_id < 1 || ! function_exists( 'buddypress' ) || ! class_exists( '\\BP_Activity_Activity' ) ) {
			return;
		}

		$bp = buddypress();
		if ( empty( $bp->activity->table_name ) ) {
			return;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- BuddyPress names its own table; all values are prepared.
		$activity_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$bp->activity->table_name}
				 WHERE component = 'groups'
				   AND type = %s
				   AND item_id = %d
				   AND user_id = %d",
				self::ACTIVITY_TYPE,
				$group_id,
				$user_id
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( empty( $activity_ids ) ) {
			return;
		}

		$replacement_id = $this->group_card_replacement_owner_id( $group_id );
		if ( $replacement_id <= 0 ) {
			return;
		}

		foreach ( (array) $activity_ids as $activity_id ) {
			$activity = new \BP_Activity_Activity( (int) $activity_id );
			if ( empty( $activity->id ) || (int) $activity->user_id !== $user_id ) {
				continue;
			}
			$previous_user_id  = (int) $activity->user_id;
			$activity->user_id = $replacement_id;
			$activity->save();
			$this->clearActivityCaches( $activity, $previous_user_id );
		}
	}

	/**
	 * Reassign the selected activity rows when their owner is no longer a member.
	 *
	 * @param array<int,object> $rows Activity rows with id, user_id and item_id.
	 * @return int Rows reassigned.
	 */
	private function reassign_inactive_activity_owners( $rows ) {
		if ( empty( $rows ) || ! class_exists( '\\BP_Activity_Activity' ) ) {
			return 0;
		}

		$to_reassign = array();
		foreach ( $rows as $row ) {
			$owner_id = (int) ( $row->user_id ?? 0 );
			$group_id = (int) ( $row->item_id ?? 0 );
			if ( $this->activity_owner_is_group_member( $owner_id, $group_id ) ) {
				continue;
			}
			$to_reassign[] = $row;
		}

		$reassigned = 0;
		$candidates = array();
		foreach ( $to_reassign as $row ) {
			$activity_id = (int) ( $row->id ?? 0 );
			$old_owner   = (int) ( $row->user_id ?? 0 );
			$group_id    = (int) ( $row->item_id ?? 0 );
			if ( $activity_id <= 0 || $group_id <= 0 ) {
				continue;
			}
			if ( ! array_key_exists( $group_id, $candidates ) ) {
				$candidates[ $group_id ] = $this->group_card_replacement_owner_id( $group_id );
			}
			$new_owner = (int) $candidates[ $group_id ];
			if ( $new_owner <= 0 || $new_owner === $old_owner ) {
				continue;
			}

			$activity = new \BP_Activity_Activity( $activity_id );
			if ( empty( $activity->id ) || (int) $activity->user_id !== $old_owner ) {
				continue;
			}
			$activity->user_id = $new_owner;
			$activity->save();
			$this->clearActivityCaches( $activity, $old_owner );
			++$reassigned;
		}

		return $reassigned;
	}

	/**
	 * Whether the user is currently a confirmed, unbanned member of the group.
	 *
	 * @param int $user_id  User ID.
	 * @param int $group_id Group ID.
	 * @return bool
	 */
	private function activity_owner_is_group_member( $user_id, $group_id ) {
		if ( $user_id <= 0 || $group_id <= 0 ) {
			return false;
		}
		if ( ! function_exists( 'groups_is_user_member' ) ) {
			return false;
		}

		return (bool) groups_is_user_member( (int) $user_id, (int) $group_id );
	}

	/**
	 * Choose the replacement owner for a group's activity card.
	 *
	 * @param int $group_id Group ID.
	 * @return int Replacement user ID, or 0 when no current member exists.
	 */
	private function group_card_replacement_owner_id( $group_id ) {
		$group_id = (int) $group_id;
		if ( $group_id <= 0 || ! function_exists( 'buddypress' ) ) {
			return 0;
		}

		$bp = buddypress();
		if ( empty( $bp->groups->table_name ) || empty( $bp->groups->table_name_members ) ) {
			return 0;
		}

		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- BuddyPress names its own tables; all values are prepared.
		$creator_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT creator_id FROM {$bp->groups->table_name} WHERE id = %d",
				$group_id
			)
		);
		if ( $creator_id <= 0 ) {
			return 0;
		}

		$admin_ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT user_id FROM {$bp->groups->table_name_members}
					 WHERE group_id = %d
					   AND is_confirmed = 1
					   AND is_banned = 0
					   AND is_admin = 1
					 ORDER BY user_id ASC",
					$group_id
				)
			)
		);
		$admin_ids = array_values( array_filter( $admin_ids ) );
		sort( $admin_ids, SORT_NUMERIC );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		if ( in_array( $creator_id, $admin_ids, true ) ) {
			return $creator_id;
		}
		if ( ! empty( $admin_ids ) ) {
			return (int) $admin_ids[0];
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- BuddyPress names its own tables; all values are prepared.
		$member_ids = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT user_id FROM {$bp->groups->table_name_members}
					 WHERE group_id = %d
					   AND is_confirmed = 1
					   AND is_banned = 0
					 ORDER BY user_id ASC",
					$group_id
				)
			)
		);
		$member_ids = array_values( array_filter( $member_ids ) );
		sort( $member_ids, SORT_NUMERIC );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return empty( $member_ids ) ? 0 : (int) $member_ids[0];
	}

    private function eventTypeForChange( $before, $after, array $changes ) {
        $old_status = (string) ( $before->status ?? '' );
        $new_status = (string) ( $after->status ?? '' );

        if ( $old_status !== $new_status ) {
            if ( 'done' === $new_status ) {
                return 'task_completed';
            }
            if ( 'done' === $old_status && 'done' !== $new_status ) {
                return 'task_reopened';
            }
            if ( 'in-progress' === $new_status ) {
                return 'task_started';
            }
        }

        return 'task_updated';
    }

    private function shouldPromote( $task, $before, array $changes ) {
        $promoting_fields = array(
            'status',
            'assignee_added',
            'assignee_removed',
            'supervisor_added',
            'supervisor_removed',
            'deadline',
            'deadline_days_after_start',
            'board_name',
            'project_id',
        );

        $promote = false;
        foreach ( $changes as $change ) {
            $field = is_array( $change ) ? (string) ( $change['field'] ?? '' ) : '';
            if ( in_array( $field, $promoting_fields, true ) ) {
                $promote = true;
                break;
            }
        }

        return (bool) apply_filters(
            'pandatask_board_activity_should_promote',
            $promote,
            $task,
            $before,
            $changes
        );
    }

    private function normalizeChanges( array $changes ) {
        $normalized = array();
        foreach ( $changes as $change ) {
            if ( ! is_array( $change ) ) {
                continue;
            }
            $field = sanitize_key( (string) ( $change['field'] ?? '' ) );
            if ( '' === $field ) {
                continue;
            }
            $normalized[] = array(
                'field' => $field,
                'from'  => $this->boundedEventValue( $change['from'] ?? '' ),
                'to'    => $this->boundedEventValue( $change['to'] ?? '' ),
            );
        }
        return $normalized;
    }

    private function boundedEventValue( $value ) {
        if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
            return $value;
        }
        if ( is_array( $value ) ) {
            return array_slice( array_map( 'strval', $value ), 0, 20 );
        }
        return mb_substr( wp_strip_all_tags( (string) $value ), 0, 500 );
    }

    private function activityEnabled( $group_id ) {
        $enabled = BuddyPressSupport::groupFeatureEnabled( $group_id, 'pandat69_tasks_enabled' )
            && BuddyPressSupport::groupFeatureEnabled( $group_id, 'pandat69_task_activity_enabled' );

        return (bool) apply_filters( 'pandatask_board_activity_enabled', $enabled, (int) $group_id );
    }

    private function previewCount( $group_id ) {
        $count = function_exists( 'groups_get_groupmeta' )
            ? (int) groups_get_groupmeta( $group_id, 'pandat69_task_activity_preview_count', true )
            : 0;
        if ( ! in_array( $count, array( 3, 5, 8 ), true ) ) {
            $count = 3;
        }
        return (int) apply_filters( 'pandatask_board_activity_preview_count', $count, (int) $group_id );
    }

    private function groupIdFromBoard( $board_name ) {
        if ( preg_match( '/^group_(\d+)$/', (string) $board_name, $matches ) ) {
            return (int) $matches[1];
        }
        return 0;
    }

    private function findActivityId( $group_id ) {
        if ( $group_id <= 0 || ! function_exists( 'buddypress' ) ) {
            return 0;
        }

        $bp = buddypress();
        if ( empty( $bp->activity->table_name ) ) {
            return 0;
        }

        global $wpdb;
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$bp->activity->table_name}
                 WHERE component = 'groups'
                   AND type = %s
                   AND item_id = %d
                 ORDER BY id ASC
                 LIMIT 1",
                self::ACTIVITY_TYPE,
                $group_id
            )
        );
    }

    private function deleteBoardActivity( $group_id ) {
        $activity_id = $this->findActivityId( (int) $group_id );
        if ( $activity_id > 0 && function_exists( 'bp_activity_delete' ) ) {
            return (bool) bp_activity_delete( array( 'id' => $activity_id ) );
        }
        return true;
    }

    private function hideSitewide( $board_name, $group_id ) {
        return (bool) apply_filters(
            'pandatask_board_activity_hide_sitewide',
            true,
            (string) $board_name,
            (int) $group_id
        );
    }

    private function buildAction( $group_id, $board_url ) {
        $group_name = __( 'group', 'pandatask' );
        $group_url = '';
        if ( function_exists( 'groups_get_group' ) ) {
            $group = groups_get_group( $group_id );
            if ( ! empty( $group->id ) ) {
                $group_name = (string) $group->name;
                $group_url = BuddyPressSupport::groupUrl( $group );
            }
        }

        $group_html = $group_url
            ? '<a href="' . esc_url( $group_url ) . '">' . esc_html( $group_name ) . '</a>'
            : esc_html( $group_name );

        return sprintf(
            /* translators: %s: group link/name. */
            __( 'Tasks activity in %s', 'pandatask' ),
            $group_html
        );
    }

	/**
	 * Whether the group's activity stream may name tasks and count them.
	 *
	 * A public group's stream is readable beyond its members, while its
	 * board is not (BoardAccessPolicy), so a public group's card says only
	 * that the board has new activity (P13-02, 16 Dec 2026). Private and
	 * hidden groups keep the detailed card.
	 *
	 * @param int $group_id Group id.
	 * @return bool
	 */
	private function showsTaskDetails( $group_id ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$status = 'public';
		if ( function_exists( 'groups_get_group' ) ) {
			$group = groups_get_group( (int) $group_id );
			if ( ! empty( $group->id ) ) {
				$status = (string) $group->status;
			}
		}

		return (bool) apply_filters( 'pandatask_board_activity_shows_task_details', 'public' !== $status, (int) $group_id );
	}

	/**
	 * The card for a public group: no task names, no counts.
	 *
	 * @param string       $board_name Board name.
	 * @param string|false $board_url  Board address, when one resolves.
	 * @return string
	 */
	private function buildPublicContent( $board_name, $board_url ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$html  = '<div class="pandatask-board-activity-card" data-pandatask-board="' . esc_attr( $board_name ) . '">';
		$html .= '<p><strong>' . esc_html__( 'Tasks', 'pandatask' ) . '</strong> · ' . esc_html__( "New activity in this group's tasks.", 'pandatask' ) . '</p>';
		if ( $board_url ) {
			$html .= '<p><a href="' . esc_url( $board_url ) . '">' . esc_html__( 'Open tasks', 'pandatask' ) . '</a></p>';
		}
		$html .= '</div>';

		return $html;
	}

    private function buildContent( $board_name, array $summary, array $events, $board_url ) {
        $parts = array();
        $parts[] = sprintf( _n( '%d open task', '%d open tasks', (int) $summary['open'], 'pandatask' ), (int) $summary['open'] );
        if ( ! empty( $summary['in_progress'] ) ) {
            $parts[] = sprintf( _n( '%d in progress', '%d in progress', (int) $summary['in_progress'], 'pandatask' ), (int) $summary['in_progress'] );
        }
        if ( ! empty( $summary['due_today'] ) ) {
            $parts[] = sprintf( _n( '%d due today', '%d due today', (int) $summary['due_today'], 'pandatask' ), (int) $summary['due_today'] );
        }
        if ( ! empty( $summary['overdue'] ) ) {
            $parts[] = sprintf( _n( '%d overdue', '%d overdue', (int) $summary['overdue'], 'pandatask' ), (int) $summary['overdue'] );
        }

        $html = '<div class="pandatask-board-activity-card" data-pandatask-board="' . esc_attr( $board_name ) . '">';
        $html .= '<p><strong>' . esc_html__( 'Tasks', 'pandatask' ) . '</strong> · ' . esc_html( implode( ' · ', $parts ) ) . '</p>';

        if ( ! empty( $events ) ) {
            $html .= '<ul class="pandatask-board-activity-events">';
            foreach ( $events as $event ) {
                $event_text = $this->eventSummary( $event );
                $task_url = false;
                if ( ! empty( $event->task_exists ) && (string) $event->current_board_name === $board_name ) {
                    $task_url = TaskBoardUrlResolver::resolve( $board_name, (int) $event->task_id );
                }
                $html .= '<li>';
                if ( $task_url ) {
                    $html .= '<a href="' . esc_url( $task_url ) . '">' . esc_html( $event_text ) . '</a>';
                } else {
                    $html .= esc_html( $event_text );
                }
                $html .= '</li>';
            }
            $html .= '</ul>';
        }

        if ( $board_url ) {
            $html .= '<p><a href="' . esc_url( $board_url ) . '">' . esc_html__( 'Open tasks', 'pandatask' ) . '</a></p>';
        }
        $html .= '</div>';

        return $html;
    }

    private function eventSummary( $event ) {
        $actor = trim( (string) ( $event->actor_name ?? '' ) );
        if ( '' === $actor ) {
            $actor = __( 'System', 'pandatask' );
        }
        $task_name = (string) ( $event->task_name ?? __( 'task', 'pandatask' ) );

        switch ( (string) ( $event->event_type ?? '' ) ) {
            case 'task_completed':
                return sprintf( __( '%1$s completed “%2$s”', 'pandatask' ), $actor, $task_name );
            case 'task_reopened':
                return sprintf( __( '%1$s reopened “%2$s”', 'pandatask' ), $actor, $task_name );
            case 'task_started':
                return sprintf( __( '%1$s started “%2$s”', 'pandatask' ), $actor, $task_name );
            case 'task_moved_in':
                return sprintf( __( '%1$s moved “%2$s” into this board', 'pandatask' ), $actor, $task_name );
            case 'task_moved_out':
                return sprintf( __( '%1$s moved “%2$s” out of this board', 'pandatask' ), $actor, $task_name );
            case 'task_deleted':
                return sprintf( __( '%1$s deleted “%2$s”', 'pandatask' ), $actor, $task_name );
            case 'task_updated':
                return sprintf( __( '%1$s updated “%2$s”', 'pandatask' ), $actor, $task_name );
            case 'task_created':
            default:
                return sprintf( __( '%1$s created “%2$s”', 'pandatask' ), $actor, $task_name );
        }
    }

	/**
	 * Clear cached activity rows after a projection or author change.
	 *
	 * @param object $activity         Activity object.
	 * @param int    $previous_user_id Previous owner user ID.
	 * @return void
	 */
	private function clearActivityCaches( $activity, $previous_user_id = 0 ) { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
        if ( empty( $activity->id ) ) {
            return;
        }

        wp_cache_delete( (int) $activity->id, 'bp_activity' );
        wp_cache_delete( 'bp_activity_sitewide', 'bp_activity' );
        if ( ! empty( $activity->user_id ) ) {
            wp_cache_delete( 'bp_activity_user_' . (int) $activity->user_id, 'bp_activity' );
        }
		$previous_user_id = (int) $previous_user_id;
		if ( $previous_user_id > 0 && $previous_user_id !== (int) $activity->user_id ) {
			wp_cache_delete( 'bp_activity_user_' . $previous_user_id, 'bp_activity' );
		}
        if ( ! empty( $activity->item_id ) ) {
            wp_cache_delete( 'bp_activity_group_' . (int) $activity->item_id, 'bp_activity' );
        }

        if ( function_exists( 'bp_activity_reset_cache_incrementor' ) ) {
            bp_activity_reset_cache_incrementor();
        } elseif ( function_exists( 'bp_core_reset_incrementor' ) ) {
            bp_core_reset_incrementor( 'bp_activity' );
        }
    }
}
