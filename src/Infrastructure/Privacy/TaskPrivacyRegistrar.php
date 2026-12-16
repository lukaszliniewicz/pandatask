<?php
/**
 * WordPress personal-data callbacks for tasks and work (O-07).
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Privacy;

use Pandatask\Application\Task\PersonalBoardRetirementService;
use Pandatask\Infrastructure\Persistence\TaskPrivacyRepository;
use Throwable;
use WP_Error;
use WP_User;

/**
 * Exports and erases one person's tasks, comments, work, notes and history.
 *
 * Two different rules run through this class. The exporter and the eraser
 * (an administrator's erasure request) follow the full erasure rule in
 * TaskPrivacyRepository::erase_batch(). Account deletion (the
 * deleted_user hook) follows the lighter retirement rule in
 * TaskPrivacyRepository::retire_batch() (D17): private working notes and
 * assignments go, shared comment text and work records stay attributed
 * to a former member. The member's personal-board tasks are deleted
 * first through the ordinary task-deletion path (D19); see
 * PersonalBoardRetirementService.
 */
final class TaskPrivacyRegistrar {
	private const KEY         = 'pandatask-tasks-work';
	private const PAGE_SIZE   = 20;
	private const RETIRE_HOOK = 'pandatask_task_retirement_continue';

	/**
	 * Record kinds in export order, with their friendly labels.
	 *
	 * @return array<string,string>
	 */
	private static function kinds(): array {
		return array(
			'tasks'         => __( 'Tasks I created or am assigned to', 'pandatask' ),
			'comments'      => __( 'My comments', 'pandatask' ),
			'private_notes' => __( 'My private working notes', 'pandatask' ),
			'work_entries'  => __( 'My work entries', 'pandatask' ),
			'history'       => __( 'My task history entries', 'pandatask' ),
			'board_events'  => __( 'My board activity', 'pandatask' ),
		);
	}

	/**
	 * Construct.
	 *
	 * @param ?TaskPrivacyRepository          $repository Privacy reads and writes.
	 * @param int                             $max_batches Inline batches before a continuation is scheduled.
	 * @param ?PersonalBoardRetirementService $personal_board_service Personal-board retirement step.
	 */
	public function __construct( private ?TaskPrivacyRepository $repository = null, private int $max_batches = 1000, private ?PersonalBoardRetirementService $personal_board_service = null ) {
		$this->repository  = $repository ?? new TaskPrivacyRepository();
		$this->max_batches = max( 1, $max_batches );
	}

	/**
	 * Resolve the personal-board retirement service, sharing the privacy repository.
	 *
	 * @return PersonalBoardRetirementService Service.
	 */
	private function personal_board_service(): PersonalBoardRetirementService {
		return $this->personal_board_service ??= new PersonalBoardRetirementService( $this->repository );
	}

	/**
	 * Register the standard privacy filters, the account-deletion hook and
	 * its scheduled continuation. Full erasure stays with the eraser
	 * above; deleted_user() runs the lighter retirement rule instead (D17).
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'erasers' ) );
		add_action( 'deleted_user', array( $this, 'deleted_user' ), 10, 3 );
		add_action( self::RETIRE_HOOK, array( $this, 'retire_deleted_user_batch' ), 10, 1 );
	}

	/**
	 * Add the exporter.
	 *
	 * @param array $exporters Existing exporters.
	 * @return array Exporters.
	 */
	public function exporters( array $exporters ): array {
		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'Pandatask tasks and work', 'pandatask' ),
			'callback'               => array( $this, 'export_personal_data' ),
		);
		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @param array $erasers Existing erasers.
	 * @return array Erasers.
	 */
	public function erasers( array $erasers ): array {
		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'Pandatask tasks and work', 'pandatask' ),
			'callback'             => array( $this, 'erase_personal_data' ),
		);
		return $erasers;
	}

	/**
	 * Export the mailbox owner's records, twenty items per page across kinds.
	 *
	 * Kinds are taken in order, so page one holds the user's first tasks and
	 * later pages move on to comments, notes, work, history and activity.
	 *
	 * @param string $email_address Privacy request email.
	 * @param int    $page One-based page.
	 * @return array|WP_Error WordPress privacy exporter response.
	 */
	public function export_personal_data( string $email_address, int $page = 1 ): array|WP_Error {
		if ( $page < 1 ) {
			return $this->privacy_error();
		}
		$user = get_user_by( 'email', $email_address );
		if ( ! $user instanceof WP_User ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$user_id = (int) $user->ID;
		try {
			$offset = ( $page - 1 ) * self::PAGE_SIZE;
			$total  = 0;
			$data   = array();
			foreach ( self::kinds() as $kind => $label ) {
				$count  = $this->repository->export_count( $kind, $user_id );
				$total += $count;
				if ( $offset >= $count ) {
					$offset -= $count;
					continue;
				}
				$room = self::PAGE_SIZE - count( $data );
				if ( $room <= 0 ) {
					break;
				}
				$rows   = $this->repository->export_page( $kind, $user_id, $offset, min( $room, $count - $offset ) );
				$offset = 0;
				foreach ( $rows as $row ) {
					$json = wp_json_encode( $row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
					if ( ! is_string( $json ) ) {
						return $this->privacy_error();
					}
					$id_key = 'private_notes' === $kind ? ( $row['task_id'] ?? 0 ) : ( $row['id'] ?? 0 );
					$data[] = array(
						'group_id'    => self::KEY,
						'group_label' => __( 'Pandatask tasks and work', 'pandatask' ),
						'item_id'     => 'pandatask-' . $kind . '-' . (int) $id_key,
						'data'        => array(
							array(
								/* translators: %s is the kind of record, for example "My comments". */
								'name'  => sprintf( __( 'Record: %s', 'pandatask' ), $label ),
								'value' => $json,
							),
						),
					);
				}
			}
			return array(
				'data' => $data,
				'done' => $page * self::PAGE_SIZE >= $total,
			);
		} catch ( Throwable $exception ) {
			return $this->privacy_error();
		}
	}

	/**
	 * Erase or anonymise one bounded batch for the mailbox owner.
	 *
	 * @param string $email_address Privacy request email.
	 * @param int    $page WordPress batch number; each call takes remaining rows.
	 * @return array|WP_Error WordPress privacy eraser response.
	 */
	public function erase_personal_data( string $email_address, int $page = 1 ): array|WP_Error {
		if ( $page < 1 ) {
			return $this->privacy_error();
		}
		$user = get_user_by( 'email', $email_address );
		if ( ! $user instanceof WP_User ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}
		try {
			$result = $this->repository->erase_batch( (int) $user->ID, self::PAGE_SIZE );
		} catch ( Throwable $exception ) {
			return $this->privacy_error();
		}
		return array(
			'items_removed'  => $result['removed'] > 0,
			'items_retained' => $result['retained'] > 0,
			'messages'       => $result['retained'] > 0 ? array( __( 'Shared tasks, history and work that other people rely on were kept, with your name removed. Your working notes, comment text and work entries that no report uses were removed.', 'pandatask' ) ) : array(),
			'done'           => $result['done'],
		);
	}

	/**
	 * Retire task and work data after actual account deletion (D17).
	 *
	 * This is deliberately not the full erasure: private working notes
	 * and assignments are deleted, while comment text, work records and
	 * shared-task attribution stay as a former member. Full erasure
	 * remains the administrator-run erasure request (erase_personal_data).
	 * The member's personal-board tasks are deleted first through the
	 * ordinary task-deletion path (D19); tasks another member created
	 * there move to that member's board instead.
	 *
	 * On multisite the hook also fires when wp_delete_user() only removes
	 * the user from one site while the account still exists, so an
	 * existing account returns early. Core clears the user cache before
	 * the hook, so get_userdata() is false on a real deletion.
	 *
	 * Large accounts continue through one scheduled continuation (see
	 * retire_deleted_user_batch()) instead of stopping at the batch guard.
	 *
	 * @param int     $user_id Deleted user ID.
	 * @param ?int    $reassign WordPress reassignment target, unused here.
	 * @param WP_User $user The user captured by WordPress before deletion.
	 * @return void
	 */
	public function deleted_user( int $user_id, ?int $reassign, WP_User $user ): void {
		if ( $user_id <= 0 || (int) $user->ID !== $user_id ) {
			return;
		}
		if ( false !== get_userdata( $user_id ) ) {
			return;
		}
		$this->retire_deleted_user( $user_id );
	}

	/**
	 * Continue retirement for a deleted user from the scheduled hook.
	 *
	 * Runs more bounded batches and reschedules itself until done,
	 * following the capture registrar pattern.
	 *
	 * @param int $user_id Deleted user ID.
	 * @return void
	 */
	public function retire_deleted_user_batch( int $user_id ): void {
		if ( $user_id <= 0 || false !== get_userdata( $user_id ) ) {
			return;
		}
		$this->retire_deleted_user( $user_id );
	}

	/**
	 * Run retirement batches, scheduling a continuation when needed.
	 *
	 * @param int $user_id Deleted user ID.
	 * @return void
	 */
	private function retire_deleted_user( int $user_id ): void {
		try {
			// Delegations first, so no delegate can capture into the board
			// while it is being emptied. Then personal-board tasks (D19),
			// then the retirement statements.
			if ( 'guard' === $this->retire_delegates_until_guard( $user_id ) ) {
				if ( ! $this->schedule_retirement( $user_id ) ) {
					$this->signal_failure( $user_id, 'incomplete' );
				}
				return;
			}
			$personal_status = $this->retire_personal_until_guard( $user_id );
			if ( 'guard' === $personal_status ) {
				if ( ! $this->schedule_retirement( $user_id ) ) {
					$this->signal_failure( $user_id, 'incomplete' );
				}
				return;
			}
			$retire_done = $this->retire_until_guard( $user_id );
			if ( 'blocked' === $personal_status ) {
				// Skipped tasks exhausted their bounded attempts: the
				// retirement statements above still ran, now stop.
				$this->signal_failure( $user_id, 'incomplete' );
				return;
			}
			if ( ( 'pending' === $personal_status || ! $retire_done ) && ! $this->schedule_retirement( $user_id ) ) {
				$this->signal_failure( $user_id, 'incomplete' );
			}
		} catch ( Throwable $exception ) {
			// Emit a generic internal failure signal without subject data, then retry through the continuation.
			$this->signal_failure( $user_id, 'storage' );
			$this->schedule_retirement( $user_id );
		}
	}

	/**
	 * Delete inbox delegations involving the user, in bounded batches.
	 *
	 * @param int $user_id Deleted user ID.
	 * @return string 'done' or 'guard'.
	 * @throws Throwable On a failed delegate batch.
	 */
	private function retire_delegates_until_guard( int $user_id ): string {
		for ( $batch = 0; $batch < $this->max_batches; $batch++ ) {
			$affected = $this->repository->delete_delegate_rows( $user_id, self::PAGE_SIZE );
			if ( $affected < self::PAGE_SIZE ) {
				return 'done';
			}
		}
		return 'guard';
	}

	/**
	/**
	 * Run personal-board batches until done, pending, blocked or the guard.
	 *
	 * @param int $user_id Deleted user ID.
	 * @return string 'done', 'pending' (only skipped roots remain this
	 *                run), 'blocked' (remaining tasks exhausted their
	 *                bounded attempts) or 'guard'.
	 * @throws Throwable On a failed personal-board batch.
	 */
	private function retire_personal_until_guard( int $user_id ): string {
		for ( $batch = 0; $batch < $this->max_batches; $batch++ ) {
			$result = $this->personal_board_service()->retire_batch( $user_id, self::PAGE_SIZE );
			if ( ! empty( $result['blocked'] ) ) {
				return 'blocked';
			}
			if ( $result['done'] ) {
				return 'done';
			}
			if ( 0 === $result['processed'] ) {
				return 'pending';
			}
		}
		return 'guard';
	}

	/**
	 * Run batches until retirement is done or the batch guard is hit.
	 *
	 * Every progressing batch changes or removes attributable rows, so
	 * the guard is only reached by very large accounts. A batch that
	 * reports no progress while not done is terminal and signals
	 * `incomplete` rather than rescheduling forever.
	 *
	 * @param int $user_id Deleted user ID.
	 * @return bool True when finished, false when the guard was hit.
	 * @throws Throwable On a failed batch.
	 */
	private function retire_until_guard( int $user_id ): bool {
		for ( $batch = 0; $batch < $this->max_batches; $batch++ ) {
			$result = $this->repository->retire_batch( $user_id, self::PAGE_SIZE );
			if ( $result['done'] ) {
				return true;
			}
			if ( 0 === $result['removed'] && 0 === $result['retained'] ) {
				$this->signal_failure( $user_id, 'incomplete' );
				return true;
			}
		}
		return false;
	}

	/**
	 * Schedule only one short-delay continuation for a user.
	 *
	 * @param int $user_id Deleted user ID.
	 * @return bool Whether a continuation is scheduled (by this call or already).
	 */
	private function schedule_retirement( int $user_id ): bool {
		try {
			$args = array( $user_id );
			if ( $this->retirement_scheduled( $args ) ) {
				return true;
			}
			$scheduled = wp_schedule_single_event( time() + 10, self::RETIRE_HOOK, $args );
			return false !== $scheduled || $this->retirement_scheduled( $args );
		} catch ( Throwable $exception ) {
			return false;
		}
	}

	/**
	 * Check for a queued continuation event.
	 *
	 * @param array $args Event arguments.
	 * @return bool Whether a matching event is scheduled.
	 * @phpstan-impure WordPress cron state can change between calls.
	 */
	private function retirement_scheduled( array $args ): bool {
		return false !== wp_next_scheduled( self::RETIRE_HOOK, $args );
	}

	/**
	 * Emit a generic cleanup failure without subject data.
	 *
	 * @param int    $user_id Deleted user ID.
	 * @param string $code Stable internal error code.
	 * @return void
	 */
	private function signal_failure( int $user_id, string $code ): void {
		do_action( 'pandatask_task_privacy_cleanup_failed', $user_id, $code );
	}

	/**
	 * Return a safe WordPress privacy failure.
	 *
	 * @return WP_Error Failure.
	 */
	private function privacy_error(): WP_Error {
		return new WP_Error( 'pandatask_task_privacy_storage', __( 'Task privacy operation failed. Retry the request.', 'pandatask' ) );
	}
}
