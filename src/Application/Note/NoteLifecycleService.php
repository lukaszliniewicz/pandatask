<?php
/**
 * Note export, permanent deletion, privacy erasure and orphan collection.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Note;

use Pandatask\Application\Security\NoteAccessPolicy;
use Pandatask\Domain\Note\NoteInput;
use Pandatask\Infrastructure\Media\NoteAssetStorage;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\NoteLifecycleRepository;
use Pandatask\Infrastructure\Persistence\NoteRepository;
use Throwable;
use WP_Error;

/** Owns metadata transactions; byte cleanup occurs only after commit. */
final class NoteLifecycleService {
	/**
	 * Construct.
	 *
	 * @param ?NoteLifecycleRepository $repository Lifecycle SQL.
	 * @param ?NoteRepository          $notes Existing revision writer.
	 * @param ?NoteLifecyclePolicy     $policy Purge policy.
	 * @param ?NoteReader              $reader Permission-filtered reader.
	 * @param ?NoteWriter              $writer Graph serialization.
	 * @param ?NoteAssetStorage        $storage Private bytes.
	 */
	public function __construct( private ?NoteLifecycleRepository $repository = null, private ?NoteRepository $notes = null, private ?NoteLifecyclePolicy $policy = null, private ?NoteReader $reader = null, private ?NoteWriter $writer = null, private ?NoteAssetStorage $storage = null ) {
		$this->repository = $repository ?? new NoteLifecycleRepository();
		$this->notes      = $notes ?? new NoteRepository();
		$this->policy     = $policy ?? new NoteLifecyclePolicy();
		$this->reader     = $reader ?? new NoteReader();
		$this->writer     = $writer ?? new NoteWriter();
		$this->storage    = $storage ?? new NoteAssetStorage();
	}

	/**
	 * Export the current permission-filtered snapshot without capabilities.
	 *
	 * @param int $id Note ID.
	 * @param int $actor Current user.
	 * @return array|WP_Error Versioned snapshot.
	 */
	public function export_snapshot( int $id, int $actor ): array|WP_Error {
		$result = $this->reader->get_note( $id, $actor );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$note = $result['note'];
		unset( $note['capture_id'], $note['capture_hash'] );
		foreach ( $note['assets'] ?? array() as $index => $asset ) {
			unset( $asset['capture_id'], $asset['capture_hash'], $asset['content_hash'], $asset['storage_key'], $asset['download_url'] );
			$note['assets'][ $index ] = $asset;
		}
		return array(
			'format'         => 'pandatask-note',
			'format_version' => 1,
			'exported_at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'note'           => $note,
		);
	}

	/**
	 * Permanently delete a current trashed Note after explicit confirmation.
	 *
	 * @param int   $id Note ID.
	 * @param array $input Expected version and confirmation.
	 * @param int   $actor Current user.
	 * @return array|WP_Error Minimal durable receipt.
	 */
	public function purge( int $id, array $input, int $actor ): array|WP_Error {
		if ( $actor <= 0 ) {
			return NoteAccessPolicy::auth_error( $actor );
		}
		if ( ! NoteInput::positive_id( $input['expected_version'] ?? null ) || 'delete_permanently' !== ( $input['confirmation'] ?? null ) ) {
			return NoteInput::invalid( 'confirmation' );
		}
		return $this->writer->with_graph_locks( fn(): array|WP_Error => $this->delete_serialized( $id, $actor, (int) $input['expected_version'] ) );
	}

	/**
	 * Trusted internal privacy entrypoint; never expose through HTTP or MCP.
	 *
	 * @param int $user_id User whose completed deletion/privacy request is handled.
	 * @return array|WP_Error Completed cleanup totals.
	 */
	public function erase_user( int $user_id ): array|WP_Error {
		$totals = array(
			'removed'  => 0,
			'retained' => 0,
			'done'     => false,
		);
		do {
			$batch = $this->erase_user_batch( $user_id );
			if ( is_wp_error( $batch ) ) {
				return $batch;
			}
			$totals['removed']  += $batch['removed'];
			$totals['retained'] += $batch['retained'];
			$totals['done']      = $batch['done'];
		} while ( ! $totals['done'] );
		return $totals;
	}

	/**
	 * Erase at most twenty affected Notes, always taking remaining first rows.
	 *
	 * @param int $user_id User ID supplied by privacy infrastructure.
	 * @return array|WP_Error Counts and completion.
	 */
	public function erase_user_batch( int $user_id ): array|WP_Error {
		if ( $user_id <= 0 ) {
			return array(
				'removed'  => 0,
				'retained' => 0,
				'done'     => true,
			);
		}
		return $this->writer->with_graph_locks(
			function () use ( $user_id ): array|WP_Error {
				$removed  = 0;
				$retained = 0;
				try {
					foreach ( $this->repository->private_batch( $user_id ) as $note ) {
						$result = $this->delete_serialized( (int) $note['id'], 0, null, $user_id );
						if ( is_wp_error( $result ) ) {
							return $result;
						}
						++$removed;
					}
					if ( $removed < 20 ) {
						foreach ( $this->repository->retained_batch( $user_id, 20 - $removed ) as $note ) {
							if ( ! DatabaseContext::beginTransaction() ) {
								return NoteRepository::storage_error();
							}
							$locked = $this->repository->note( (int) $note['id'], true );
							if ( null !== $locked && ( 'board' === $locked['scope'] || ( 'private' === $locked['scope'] && (int) $locked['owner_user_id'] !== $user_id ) ) ) {
								$this->repository->anonymize_retained( (int) $note['id'], $user_id );
								++$retained;
							}
							if ( ! DatabaseContext::commit() ) {
								DatabaseContext::rollback();
								return NoteRepository::storage_error();
							}
						}
					}
					$done = ! $this->repository->private_batch( $user_id, 1 ) && ! $this->repository->retained_batch( $user_id, 1 );
					return array(
						'removed'  => $removed,
						'retained' => $retained,
						'done'     => $done,
					);
				} catch ( Throwable $exception ) {
					DatabaseContext::rollback();
					return NoteRepository::storage_error();
				}
			}
		);
	}

	/**
	 * Preview or collect a bounded page of managed opaque files.
	 *
	 * @param bool   $write Explicit deletion opt-in.
	 * @param string $after Exclusive opaque key cursor.
	 * @param int    $limit Bounded page size.
	 * @param int    $min_age_seconds When positive, only files at least this
	 *                                old may be deleted, and only those files
	 *                                are reported as candidates. Zero keeps
	 *                                the explicit WP-CLI behaviour.
	 * @return array|WP_Error Report with no filesystem paths.
	 */
	public function collect_orphans( bool $write = false, string $after = '', int $limit = 100, int $min_age_seconds = 0 ): array|WP_Error {
		return $this->writer->with_graph_locks(
			function () use ( $write, $after, $limit, $min_age_seconds ): array|WP_Error {
				$page = $this->storage->managed_keys( $after, $limit );
				if ( is_wp_error( $page ) ) {
					return $page;
				}
				$candidates     = array();
				$deleted        = 0;
				$skipped_recent = 0;
				$cutoff         = $min_age_seconds > 0 ? time() - $min_age_seconds : 0;
				try {
					foreach ( $page['keys'] as $key ) {
						if ( 0 !== $this->repository->asset_count( $key ) ) {
							continue;
						}
						if ( $cutoff > 0 ) {
							$mtime = $this->storage->managed_file_mtime( $key );
							if ( false === $mtime || $mtime > $cutoff ) {
								++$skipped_recent;
								continue;
							}
						}
						$candidates[] = $key;
						if ( $write ) {
							$result = $this->storage->delete_managed( $key );
							if ( is_wp_error( $result ) ) {
								return $result;
							}
							$deleted += $result ? 1 : 0;
						}
					}
				} catch ( Throwable $exception ) {
					return NoteRepository::storage_error();
				}
				return array(
					'preview'        => ! $write,
					'scanned'        => count( $page['keys'] ),
					'candidates'     => $candidates,
					'deleted'        => $deleted,
					'skipped_recent' => $skipped_recent,
					'next_cursor'    => $page['next_cursor'],
					'done'           => $page['done'],
				);
			}
		);
	}

	/**
	 * Delete under graph serialization, owning one transaction.
	 *
	 * @param int  $id Note ID.
	 * @param int  $actor User or zero for privacy housekeeping.
	 * @param ?int $version Expected public version, null for trusted privacy.
	 * @param int  $privacy_user Trusted privacy subject, zero for ordinary purge.
	 * @return array|WP_Error Durable receipt.
	 */
	private function delete_serialized( int $id, int $actor, ?int $version, int $privacy_user = 0 ): array|WP_Error {
		if ( ! DatabaseContext::beginTransaction() ) {
			return NoteRepository::storage_error();
		}
		try {
			$incoming = $this->repository->incoming_ids( $id );
			$ids      = array_values( array_unique( array_merge( $incoming, array( $id ) ) ) );
			sort( $ids, SORT_NUMERIC );
			$locked = array();
			foreach ( $ids as $lock_id ) {
				$locked[ $lock_id ] = $this->repository->note( $lock_id, true );
			}
			$note = $locked[ $id ];
			if ( null === $note ) {
				DatabaseContext::rollback();
				return NoteAccessPolicy::not_found();
			}
			if ( $privacy_user > 0 ) {
				$allowed = 'private' === $note['scope'] && (int) $note['owner_user_id'] === $privacy_user;
			} else {
				$allowed = $this->policy->can_purge( $note, $actor );
			}
			if ( ! $allowed ) {
				DatabaseContext::rollback();
				return NoteAccessPolicy::auth_error( $actor );
			}
			if ( 0 === $privacy_user && ( null === $note['trashed_at'] || $version !== (int) $note['version'] ) ) {
				DatabaseContext::rollback();
				return new WP_Error(
					'pandatask_note_conflict',
					__( 'The note changed. Reload before retrying.', 'pandatask' ),
					array(
						'status'          => 409,
						'current_version' => (int) $note['version'],
					)
				);
			}
			$keys = $this->repository->delete_note( $id );
			foreach ( $incoming as $owner_id ) {
				if ( $owner_id !== $id && null !== $locked[ $owner_id ] && ( ! $this->notes->update_note( $owner_id, array(), $actor ) || ! $this->notes->record_revision( $owner_id, $actor, 'user', 'reference_deleted' ) ) ) {
					DatabaseContext::rollback();
					return NoteRepository::storage_error();
				}
			}
			if ( ! DatabaseContext::commit() ) {
				DatabaseContext::rollback();
				return NoteRepository::storage_error();
			}
		} catch ( Throwable $exception ) {
			DatabaseContext::rollback();
			return NoteRepository::storage_error();
		}
		foreach ( $keys as $key ) {
			try {
				if ( 0 === $this->repository->asset_count( $key ) ) {
					$this->storage->delete_managed( $key );
				}
			} catch ( Throwable $exception ) {
				// Metadata is committed. Unknown reference counts retain bytes for manual GC.
				continue;
			}
		}
		return array(
			'deleted'    => true,
			'id'         => $id,
			'scope'      => $note['scope'],
			'board_name' => $note['board_name'],
			'persisted'  => true,
		);
	}
}
