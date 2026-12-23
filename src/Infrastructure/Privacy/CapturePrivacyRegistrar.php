<?php
/**
 * WordPress personal-data callbacks for desktop captures.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Privacy;

use Closure;
use Pandatask\Application\Capture\CaptureIngestService;
use Pandatask\Domain\Capture\CaptureManifest;
use Pandatask\Infrastructure\Persistence\CaptureIngestRepository;
use RuntimeException;
use Throwable;
use WP_Error;
use WP_User;

/** Exports and erases only this blog's actor-owned capture ledger rows. */
final class CapturePrivacyRegistrar {
	private const KEY        = 'pandatask-desktop-captures';
	private const ERASE_HOOK = 'pandatask_capture_erase_user';
	/**
	 * Construct.
	 *
	 * The optional callbacks are narrow synthetic-test seams. Production uses
	 * the capture repository and service directly.
	 *
	 * @param ?CaptureIngestService    $service Capture erasure service.
	 * @param ?CaptureIngestRepository $repository Capture ledger reads.
	 * @param ?Closure                 $actor_page Test callback for export paging.
	 * @param ?Closure                 $erase_actor_batch Test callback for erasure.
	 */
	public function __construct(
		private ?CaptureIngestService $service = null,
		private ?CaptureIngestRepository $repository = null,
		private ?Closure $actor_page = null,
		private ?Closure $erase_actor_batch = null
	) {}

	/**
	 * Register standard privacy callbacks and bounded post-deletion cleanup.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'erasers' ) );
		add_action( 'deleted_user', array( $this, 'deleted_user' ), 10, 3 );
		add_action( self::ERASE_HOOK, array( $this, 'erase_deleted_user_batch' ), 10, 1 );
	}

	/**
	 * Add the capture exporter.
	 *
	 * @param array $exporters Existing exporters.
	 * @return array Exporters.
	 */
	public function exporters( array $exporters ): array {
		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'Pandatask desktop captures', 'pandatask' ),
			'callback'               => array( $this, 'export_personal_data' ),
		);
		return $exporters;
	}

	/**
	 * Add the capture eraser.
	 *
	 * @param array $erasers Existing erasers.
	 * @return array Erasers.
	 */
	public function erasers( array $erasers ): array {
		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'Pandatask desktop captures', 'pandatask' ),
			'callback'             => array( $this, 'erase_personal_data' ),
		);
		return $erasers;
	}

	/**
	 * Export metadata for one actor, twenty ledger rows per page.
	 *
	 * @param string $email_address Privacy request email.
	 * @param int    $page One-based page.
	 * @return array|WP_Error WordPress privacy exporter response.
	 */
	public function export_personal_data( string $email_address, int $page = 1 ): array|WP_Error {
		if ( $page < 1 ) {
			return $this->privacy_error();
		}

		try {
			$user = get_user_by( 'email', $email_address );
		} catch ( Throwable $exception ) {
			return $this->privacy_error();
		}
		if ( ! $user instanceof WP_User ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		try {
			$rows = $this->actor_page( (int) $user->ID, $page );
			if ( is_wp_error( $rows ) ) {
				$this->signal_failure( (int) $user->ID, 'storage' );
				return $this->privacy_error();
			}
			if ( count( $rows ) > 20 ) {
				$this->signal_failure( (int) $user->ID, 'storage' );
				return $this->privacy_error();
			}
			$data = array();
			foreach ( $rows as $row ) {
				$metadata = $this->export_metadata( $row, (int) $user->ID );
				if ( is_wp_error( $metadata ) ) {
					$this->signal_failure( (int) $user->ID, 'storage' );
					return $this->privacy_error();
				}
				$json = wp_json_encode( $metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
				if ( ! is_string( $json ) ) {
					return $this->privacy_error();
				}
				$data[] = array(
					'group_id'    => self::KEY,
					'group_label' => __( 'Pandatask desktop captures', 'pandatask' ),
					'item_id'     => 'pandatask-capture-' . $metadata['capture_id'],
					'data'        => array(
						array(
							'name'  => __( 'Capture metadata', 'pandatask' ),
							'value' => $json,
						),
					),
				);
			}

			return array(
				'data' => $data,
				'done' => count( $rows ) < 20,
			);
		} catch ( Throwable $exception ) {
			$this->signal_failure( (int) $user->ID, 'storage' );
			return $this->privacy_error();
		}
	}

	/**
	 * Erase one bounded actor batch while retaining replay tombstones.
	 *
	 * @param string $email_address Privacy request email.
	 * @param int    $page WordPress batch number.
	 * @return array|WP_Error WordPress privacy eraser response.
	 */
	public function erase_personal_data( string $email_address, int $page = 1 ): array|WP_Error {
		if ( $page < 1 ) {
			return $this->privacy_error();
		}

		try {
			$user = get_user_by( 'email', $email_address );
		} catch ( Throwable $exception ) {
			return $this->privacy_error();
		}
		if ( ! $user instanceof WP_User ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}

		try {
			$result = $this->erase_batch( (int) $user->ID, 20 );
			if ( is_wp_error( $result ) ) {
				$this->signal_failure( (int) $user->ID, $this->error_code( $result ) );
				return $this->privacy_error();
			}
			if ( ! isset( $result['removed'], $result['retained'], $result['done'] ) ) {
				$this->signal_failure( (int) $user->ID, 'invalid_result' );
				return $this->privacy_error();
			}

			$processed = (int) $result['removed'] + (int) $result['retained'];
			return array(
				'items_removed'  => (int) $result['removed'] > 0,
				'items_retained' => (int) $result['retained'] > 0,
				'messages'       => $processed > 0 ? array( __( 'Private pending capture data was removed. Minimal replay identities were retained to prevent deleted Notes from being recreated.', 'pandatask' ) ) : array(),
				'done'           => (bool) $result['done'],
			);
		} catch ( Throwable $exception ) {
			$this->signal_failure( (int) $user->ID, 'storage' );
			return $this->privacy_error();
		}
	}

	/**
	 * Start bounded cleanup after WordPress deletes an account.
	 *
	 * @param int     $user_id Deleted user ID.
	 * @param ?int    $reassign WordPress reassignment target, unused here.
	 * @param WP_User $user The user captured before deletion.
	 * @return void
	 */
	public function deleted_user( int $user_id, ?int $reassign, WP_User $user ): void {
		if ( $user_id <= 0 || (int) $user->ID !== $user_id ) {
			return;
		}
		// Multisite removal from one site still fires this hook while the account exists.
		if ( false !== get_userdata( $user_id ) ) {
			return;
		}
		$this->erase_deleted_user( $user_id, 100 );
	}

	/**
	 * Continue one scheduled batch for a deleted user.
	 *
	 * @param int $user_id Deleted user ID.
	 * @return void
	 */
	public function erase_deleted_user_batch( int $user_id ): void {
		if ( $user_id > 0 ) {
			$this->erase_deleted_user( $user_id, 100 );
		}
	}

	/**
	 * Process one deleted-user batch and schedule continuation when needed.
	 *
	 * @param int $user_id Deleted user ID.
	 * @param int $limit Batch limit.
	 * @return void
	 */
	private function erase_deleted_user( int $user_id, int $limit ): void {
		try {
			$result = $this->erase_batch( $user_id, $limit );
			if ( is_wp_error( $result ) ) {
				$this->signal_failure( $user_id, $this->error_code( $result ) );
				$this->schedule_erasure( $user_id );
				return;
			}
			if ( ! isset( $result['done'] ) ) {
				$this->signal_failure( $user_id, 'invalid_result' );
				$this->schedule_erasure( $user_id );
				return;
			}
			if ( ! $result['done'] ) {
				$this->schedule_erasure( $user_id );
			}
		} catch ( Throwable $exception ) {
			$this->signal_failure( $user_id, 'storage' );
			$this->schedule_erasure( $user_id );
		}
	}

	/**
	 * Schedule only one short-delay continuation for a user.
	 *
	 * @param int $user_id Deleted user ID.
	 * @return void
	 */
	private function schedule_erasure( int $user_id ): void {
		try {
			$args = array( $user_id );
			if ( $this->erasure_scheduled( $args ) ) {
				return;
			}
			$scheduled = wp_schedule_single_event( time() + 10, self::ERASE_HOOK, $args );
			if ( false === $scheduled && ! $this->erasure_scheduled( $args ) ) {
				$this->signal_failure( $user_id, 'schedule_failed' );
			}
		} catch ( Throwable $exception ) {
			$this->signal_failure( $user_id, 'schedule_failed' );
		}
	}

	/**
	 * Check for a queued erasure event.
	 *
	 * @param array $args Event arguments.
	 * @return bool Whether a matching event is scheduled.
	 * @phpstan-impure WordPress cron state can change between calls.
	 */
	private function erasure_scheduled( array $args ): bool {
		return false !== wp_next_scheduled( self::ERASE_HOOK, $args );
	}

	/**
	 * Return only whitelisted subject-owned metadata.
	 *
	 * @param array $row Actor-owned ledger row.
	 * @param int   $actor Expected owner.
	 * @return array|WP_Error Privacy export metadata or a generic failure.
	 */
	private function export_metadata( array $row, int $actor ): array|WP_Error {
		foreach ( array( 'actor_user_id', 'capture_id', 'state', 'created_at', 'updated_at', 'request_digest', 'manifest_json' ) as $field ) {
			if ( ! array_key_exists( $field, $row ) ) {
				return $this->privacy_error();
			}
		}
		$owner = $this->nullable_integer( $row['actor_user_id'] );
		if ( is_wp_error( $owner ) || $owner !== $actor ) {
			return $this->privacy_error();
		}
		$capture_id = $row['capture_id'];
		$digest     = $row['request_digest'];
		if ( ! is_string( $capture_id ) || ! is_string( $row['state'] ) || ! is_string( $row['created_at'] ) || ! is_string( $row['updated_at'] ) || ! is_string( $digest ) || ! CaptureManifest::uuid( $capture_id ) || ! CaptureManifest::digest( $digest ) ) {
			return $this->privacy_error();
		}

		$note_id      = $this->nullable_integer( $row['note_id'] ?? null );
		$note_version = $this->nullable_integer( $row['note_version'] ?? null );
		$task_id      = $this->nullable_integer( $row['task_id'] ?? null );
		if ( is_wp_error( $note_id ) || is_wp_error( $note_version ) || is_wp_error( $task_id ) ) {
			return $this->privacy_error();
		}
		$manifest = null;
		if ( null !== $row['manifest_json'] ) {
			if ( ! is_string( $row['manifest_json'] ) ) {
				return $this->privacy_error();
			}
			$manifest = CaptureManifest::parse( $row['manifest_json'], $digest );
			if ( is_wp_error( $manifest ) || $manifest['capture_id'] !== $capture_id ) {
				return $this->privacy_error();
			}
		}

		return array(
			'capture_id'       => $capture_id,
			'state'            => $row['state'],
			'created_at'       => $row['created_at'],
			'updated_at'       => $row['updated_at'],
			'note_id'          => $note_id,
			'note_version'     => $note_version,
			'task_id'          => $task_id,
			'digest'           => $digest,
			'pending_manifest' => $manifest,
		);
	}

	/**
	 * Read one bounded actor-owned page.
	 *
	 * @param int $actor User ID.
	 * @param int $page One-based page.
	 * @return array|WP_Error Ledger rows or a generic failure.
	 */
	private function actor_page( int $actor, int $page ): array|WP_Error {
		try {
			if ( null !== $this->actor_page ) {
				$rows = ( $this->actor_page )( $actor, $page, 20 );
				if ( ! is_array( $rows ) ) {
					return $this->privacy_error();
				}
				return $rows;
			}
			$this->repository ??= new CaptureIngestRepository();
			return $this->repository->actor_page( $actor, $page, 20 );
		} catch ( Throwable $exception ) {
			return $this->privacy_error();
		}
	}

	/**
	 * Run one bounded erasure batch.
	 *
	 * @param int $actor User ID.
	 * @param int $limit Batch limit.
	 * @return array|WP_Error Erasure result.
	 * @throws RuntimeException If the synthetic callback returns an invalid value.
	 */
	private function erase_batch( int $actor, int $limit ): array|WP_Error {
		if ( null !== $this->erase_actor_batch ) {
			$result = ( $this->erase_actor_batch )( $actor, $limit );
			if ( ! is_array( $result ) && ! is_wp_error( $result ) ) {
				throw new RuntimeException( 'Capture storage unavailable.' );
			}
			return $result;
		}
		$this->service ??= new CaptureIngestService();
		return $this->service->erase_actor_batch( $actor, $limit );
	}

	/**
	 * Convert nullable database integer fields without leaking malformed values.
	 *
	 * @param mixed $value Database value.
	 * @return int|null|WP_Error Integer value or a generic failure.
	 */
	private function nullable_integer( mixed $value ): int|null|WP_Error {
		if ( null === $value ) {
			return null;
		}
		if ( ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) {
			return $this->privacy_error();
		}
		return (int) $value;
	}

	/**
	 * Emit a generic cleanup failure without subject data or exception text.
	 *
	 * @param int    $actor User ID.
	 * @param string $code Stable internal error code.
	 * @return void
	 */
	private function signal_failure( int $actor, string $code ): void {
		do_action( 'pandatask_capture_privacy_cleanup_failed', $actor, $code );
	}

	/**
	 * Return a path-free internal error code.
	 *
	 * @param WP_Error $error Capture service error.
	 * @return string Safe error code.
	 */
	private function error_code( WP_Error $error ): string {
		$code = $error->get_error_code();
		return 1 === preg_match( '/^[a-z0-9_-]{1,64}$/iD', $code ) ? $code : 'storage';
	}

	/**
	 * Return a generic WordPress privacy error.
	 *
	 * @return WP_Error Failure.
	 */
	private function privacy_error(): WP_Error {
		return new WP_Error( 'pandatask_capture_privacy_storage', __( 'Capture privacy operation failed. Retry the request.', 'pandatask' ) );
	}
}
