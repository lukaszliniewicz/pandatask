<?php
/**
 * Resumable private desktop capture ingestion.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Capture;

use Pandatask\Application\Note\NoteWriter;
use Pandatask\Application\Task\TaskDescriptionService;
use Pandatask\Application\Task\TaskMutationService;
use Pandatask\Domain\Capture\CaptureManifest;
use Pandatask\Domain\Note\NoteInput;
use Pandatask\Domain\Note\NoteSourceGroup;
use Pandatask\Infrastructure\Media\CaptureStagingStore;
use Pandatask\Infrastructure\Media\NoteAssetStorage;
use Pandatask\Infrastructure\Notifications\TaskBoardUrlResolver;
use Pandatask\Infrastructure\Persistence\CaptureIngestRepository;
use Pandatask\Infrastructure\Persistence\NoteActionRepository;
use Pandatask\Infrastructure\Persistence\NoteAssetRepository;
use Pandatask\Infrastructure\Persistence\NoteRepository;
use RuntimeException;
use Throwable;
use WP_Error;

/** Actor lock precedes graph locks; NoteWriter owns the only SQL transaction. */
final class CaptureIngestService {
	/**
	 * Construct.
	 *
	 * @param CaptureIngestRepository|null $ledger Permanent identities.
	 * @param CaptureStagingStore|null     $staging Private chunks.
	 * @param NoteAssetStorage|null        $storage Protected originals.
	 * @param NoteWriter|null              $writer Canonical Note transactions.
	 * @param NoteRepository|null          $notes Canonical Note reads.
	 * @param TaskMutationService|null     $mutations Task transaction owner.
	 * @param NoteActionRepository|null    $actions Durable Note task receipts.
	 */
	public function __construct( private ?CaptureIngestRepository $ledger = null, private ?CaptureStagingStore $staging = null, private ?NoteAssetStorage $storage = null, private ?NoteWriter $writer = null, private ?NoteRepository $notes = null, private ?TaskMutationService $mutations = null, private ?NoteActionRepository $actions = null ) {
		$this->ledger    = $ledger ?? new CaptureIngestRepository();
		$this->storage   = $storage ?? new NoteAssetStorage();
		$this->staging   = $staging ?? new CaptureStagingStore( $this->storage );
		$this->writer    = $writer ?? new NoteWriter();
		$this->notes     = $notes ?? new NoteRepository();
		$this->mutations = $mutations ?? new TaskMutationService();
		$this->actions   = $actions ?? new NoteActionRepository();
	}

	/**
	 * Advertise authenticated protocol limits.
	 *
	 * @param int $actor Verified actor.
	 * @return array|WP_Error Capabilities.
	 */
	public function capabilities( int $actor ): array|WP_Error {
		if ( $actor <= 0 ) {
			return CaptureManifest::error( 'authentication', 401 );
		}
		return array(
			'protocol_version'            => 1,
			'observation_version'         => 1,
			'actor_user_id'               => $actor,
			'chunk_bytes'                 => CaptureManifest::CHUNK_BYTES,
			'max_manifest_bytes'          => 131072,
			'source_excerpts'             => true,
			'primary_context'             => true,
			'capture_titles'              => true,
			'capture_client_names'        => true,
			'capture_markdown'            => true,
			'capture_task_kinds'          => array( 'text', 'selection', 'screenshot' ),
			'max_quoted_manifest_bytes'   => 393216,
			'max_text_bytes'              => 65536,
			'max_assets'                  => 20,
			'max_media_bytes'             => CaptureManifest::MAX_MEDIA_BYTES,
			'max_image_bytes'             => 5242880,
			'max_image_edge'              => 8192,
			'max_image_pixels'            => 32000000,
			'max_audio_bytes'             => 125829120,
			'max_audio_duration_ms'       => 300000,
			'min_audio_sample_rate'       => 8000,
			'max_audio_sample_rate'       => 192000,
			'audio_channels'              => 1,
			'max_pending_captures'        => 10,
			'max_reserved_media_bytes'    => CaptureManifest::MAX_MEDIA_BYTES,
			'staging_lifetime_seconds'    => 604800,
			'max_note_content_characters' => 200000,
			'kinds'                       => array( 'text', 'selection', 'audio', 'screenshot', 'annotation' ),
		);
	}

	/**
	 * Reserve exact immutable bytes; text-only captures commit immediately.
	 *
	 * @param string $raw Exact body.
	 * @param string $digest Digest header.
	 * @param int    $actor Authenticated actor.
	 * @return array|WP_Error Minimal state.
	 */
	public function submit( string $raw, string $digest, int $actor ): array|WP_Error {
		$manifest = CaptureManifest::parse( $raw, $digest );
		if ( is_wp_error( $manifest ) ) {
			return $manifest;
		}
		return $this->run(
			$actor,
			function () use ( $manifest, $raw, $digest, $actor ): array|WP_Error {
				$row      = $this->ledger->find( $actor, $manifest['capture_id'] );
				$replayed = null !== $row;
				if ( null !== $row && ! hash_equals( $row['request_digest'], $digest ) ) {
					return CaptureManifest::error( 'identity_conflict', 409 );
				}
				if ( null !== $row ) {
					$row = $this->reconcile( $row );
					if ( 'purged' === $row['state'] ) {
						return CaptureManifest::error( 'purged', 410 );
					}
					if ( 'committed' === $row['state'] ) {
						return $this->receipt( $row, true );
					}
				}
				if ( null === $row || 'expired' === $row['state'] ) {
					$bytes = array_sum( array_column( $manifest['assets'], 'byte_length' ) );
					if ( ! $this->ledger->admits( $actor, $bytes ) ) {
						return CaptureManifest::error( 'quota', 429 );
					}
					if ( null === $row ) {
						$row = $this->ledger->reserve( $actor, $manifest, $raw, $digest );
					} else {
						$fields = array(
							'manifest_json'  => $raw,
							'state'          => 'uploading',
							'generation'     => bin2hex( random_bytes( 24 ) ),
							'reserved_bytes' => $bytes,
							'journal_json'   => '{}',
						);
						if ( isset( $manifest['destination'] ) ) {
							$fields['task_id']     = null;
							$fields['destination'] = $manifest['destination'];
						} elseif ( null !== ( $row['task_id'] ?? null ) || null !== ( $row['destination'] ?? null ) ) {
							$fields['task_id']     = null;
							$fields['destination'] = null;
						}
						$row = $this->ledger->update( $row, $fields );
					}
				}
				if ( ! $manifest['assets'] ) {
					return $this->commit_row( $row, $manifest, $replayed );
				}
				return $this->receipt( $row, $replayed );
			}
		);
	}

	/**
	 * Read only a known actor-scoped identity.
	 *
	 * @param string $capture_id UUID.
	 * @param int    $actor Actor.
	 * @return array|WP_Error Minimal state.
	 */
	public function get( string $capture_id, int $actor ): array|WP_Error {
		return $this->run(
			$actor,
			function () use ( $capture_id, $actor ): array|WP_Error {
				$row = $this->known( $capture_id, $actor );
				return is_wp_error( $row ) ? $row : $this->receipt( $this->reconcile( $row ), true );
			}
		);
	}

	/**
	 * Accept a raw immutable chunk of exactly the descriptor's required size.
	 *
	 * @param string $capture_id Capture UUID.
	 * @param string $asset_id Asset UUID.
	 * @param int    $index Chunk index.
	 * @param string $bytes Raw body.
	 * @param string $digest Header digest.
	 * @param int    $actor Actor.
	 * @return array|WP_Error State.
	 */
	public function chunk( string $capture_id, string $asset_id, int $index, string $bytes, string $digest, int $actor ): array|WP_Error {
		return $this->run(
			$actor,
			function () use ( $capture_id, $asset_id, $index, $bytes, $digest, $actor ): array|WP_Error {
				$row = $this->known( $capture_id, $actor );
				if ( is_wp_error( $row ) ) {
					return $row;
				}
				$row = $this->reconcile( $row );
				if ( 'uploading' !== $row['state'] ) {
					return CaptureManifest::error( 'purged' === $row['state'] ? 'purged' : 'state_conflict', 'purged' === $row['state'] ? 410 : 409 );
				}
				$m      = $this->manifest( $row );
				$assets = array_column( $m['assets'], null, 'asset_id' );
				if ( ! CaptureManifest::uuid( $asset_id ) || ! isset( $assets[ $asset_id ] ) ) {
					return CaptureManifest::error( 'not_found', 404 );
				}
				$a = $assets[ $asset_id ];
				if ( $index < 0 || $index >= (int) ceil( $a['byte_length'] / CaptureManifest::CHUNK_BYTES ) ) {
					return CaptureManifest::error( 'range', 416 );
				}
				$expected = min( CaptureManifest::CHUNK_BYTES, $a['byte_length'] - $index * CaptureManifest::CHUNK_BYTES );
				if ( strlen( $bytes ) !== $expected || ! CaptureManifest::digest( $digest ) || ! hash_equals( hash( 'sha256', $bytes ), $digest ) ) {
					return CaptureManifest::error( 'chunk', 400 );
				}
				if ( ! $this->staging->put( $row['generation'], $asset_id, $index, $bytes ) ) {
					return CaptureManifest::error( 'chunk_conflict', 409 );
				}
				$row = $this->ledger->update( $row, array() );
				return $this->receipt( $row, false );
			}
		);
	}

	/**
	 * Commit staged media and Note metadata exactly once.
	 *
	 * @param string $capture_id UUID.
	 * @param int    $actor Actor.
	 * @return array|WP_Error Minimal receipt.
	 */
	public function commit( string $capture_id, int $actor ): array|WP_Error {
		return $this->run(
			$actor,
			function () use ( $capture_id, $actor ): array|WP_Error {
				$row = $this->known( $capture_id, $actor );
				if ( is_wp_error( $row ) ) {
					return $row;
				}
				$row = $this->reconcile( $row );
				if ( 'purged' === $row['state'] ) {
					return CaptureManifest::error( 'purged', 410 );
				}
				if ( 'committed' === $row['state'] || 'expired' === $row['state'] ) {
					return $this->receipt( $row, true );
				}
				return $this->commit_row( $row, $this->manifest( $row ), false );
			}
		);
	}

	/**
	 * Bounded explicit expiry/reconciliation. Parent owns cron/erasure wiring.
	 *
	 * @param int $after Exclusive ledger cursor.
	 * @param int $limit Maximum 100 records.
	 * @return array|WP_Error Counts and next cursor, without capture text.
	 */
	public function maintenance( int $after = 0, int $limit = 20 ): array|WP_Error {
		if ( $after < 0 || $limit < 1 || $limit > 100 ) {
			return CaptureManifest::error( 'range', 416 );
		}
		try {
			$page = $this->ledger->maintenance_page( $after, $limit );
			foreach ( $page as $identity ) {
				$result = $this->run(
					(int) $identity['actor_user_id'],
					function () use ( $identity ): array {
						$row = $this->ledger->find( (int) $identity['actor_user_id'], $identity['capture_id'] );
						if ( null === $row ) {
							return array();
						}
						$row = $this->reconcile( $row );
						if ( 'uploading' !== $row['state'] && ( '{}' !== $row['journal_json'] || null !== $row['manifest_json'] ) ) {
							$this->cleanup( $row );
						}
						return array();
					}
				);
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$after = (int) $identity['id'];
			}
			return array(
				'scanned'     => count( $page ),
				'next_cursor' => $after,
				'done'        => count( $page ) < $limit,
			);
		} catch ( Throwable $exception ) {
			return CaptureManifest::error( 'storage', 500 );
		}
	}

	/**
	 * Trusted bounded privacy cleanup, retaining permanent replay tombstones.
	 * Canonical Note deletion belongs to the existing Note privacy service.
	 *
	 * @param int $actor Privacy subject.
	 * @param int $limit Maximum 100 rows.
	 * @return array|WP_Error Removed private payloads, retained identities and completion.
	 */
	public function erase_actor_batch( int $actor, int $limit = 20 ): array|WP_Error {
		if ( $limit < 1 || $limit > 100 ) {
			return CaptureManifest::error( 'range', 416 );
		}
		return $this->run(
			$actor,
			function () use ( $actor, $limit ): array {
				$rows = $this->ledger->erasure_batch( $actor, $limit );
				foreach ( $rows as $row ) {
					$row = $this->ledger->update(
						$row,
						array(
							'state'          => 'purged',
							'reserved_bytes' => 0,
						)
					);
					$this->cleanup( $row );
				}
				return array(
					'removed'  => count( $rows ),
					'retained' => count( $rows ),
					'done'     => ! $this->ledger->erasure_batch( $actor, 1 ),
				);
			}
		);
	}

	/**
	 * Shared authentication, actor serialization and failure boundary.
	 *
	 * @param int      $actor Actor.
	 * @param callable $callback Operation.
	 * @return array|WP_Error Result.
	 */
	private function run( int $actor, callable $callback ): array|WP_Error {
		if ( $actor <= 0 ) {
			return CaptureManifest::error( 'authentication', 401 );
		}
		try {
			return $this->ledger->serialized( $actor, $callback );
		} catch ( Throwable $exception ) {
			return CaptureManifest::error( 'storage', 500 );
		}
	}

	/**
	 * Resolve a known actor-scoped row.
	 *
	 * @param string $capture_id UUID.
	 * @param int    $actor Actor.
	 * @return array|WP_Error Row.
	 */
	private function known( string $capture_id, int $actor ): array|WP_Error {
		if ( ! CaptureManifest::uuid( $capture_id ) ) {
			return CaptureManifest::error( 'not_found', 404 );
		}
		return $this->ledger->find( $actor, $capture_id ) ?? CaptureManifest::error( 'not_found', 404 );
	}

	/**
	 * Revalidate the stored exact manifest before consuming pending originals.
	 *
	 * @param array $row Ledger row.
	 * @return array Manifest.
	 * @throws RuntimeException On corrupt storage.
	 */
	private function manifest( array $row ): array {
		$m = CaptureManifest::parse( (string) $row['manifest_json'], $row['request_digest'] );
		if ( is_wp_error( $m ) ) {
			throw new RuntimeException( 'Capture ledger unavailable.' );
		}
		return $m;
	}

	/**
	 * Privacy-limited receipt, never Note content or filesystem paths.
	 *
	 * @param array $row Ledger row.
	 * @param bool  $replayed Replay marker.
	 * @return array State.
	 */
	private function receipt( array $row, bool $replayed ): array {
		$missing = array();
		if ( 'uploading' === $row['state'] ) {
			foreach ( $this->manifest( $row )['assets'] as $asset ) {
				$indices = $this->staging->missing( $row['generation'], $asset );
				if ( $indices ) {
					$missing[] = array(
						'asset_id' => $asset['asset_id'],
						'indices'  => $indices,
					);
				}
			}
		}
		$is_task   = 'task' === ( $row['destination'] ?? null );
		$unsettled = in_array( $row['state'], array( 'uploading', 'expired' ), true );
		$receipt   = array(
			'protocol_version' => 1,
			'capture_id'       => $row['capture_id'],
			'request_digest'   => $row['request_digest'],
			'state'            => $row['state'],
			'note_id'          => $unsettled || null === $row['note_id'] ? null : (int) $row['note_id'],
			'note_version'     => $unsettled || null === $row['note_version'] ? null : (int) $row['note_version'],
			'missing_chunks'   => $missing,
			'replayed'         => $replayed,
		);
		if ( $is_task ) {
			$receipt['task_id'] = $unsettled || null === ( $row['task_id'] ?? null ) ? null : (int) $row['task_id'];
		}
		return $receipt;
	}

	/**
	 * Reconcile permanent tombstones and inactive generations under actor lock.
	 *
	 * @param array $row Row.
	 * @return array Current row.
	 * @throws RuntimeException On failed storage reads.
	 */
	private function reconcile( array $row ): array {
		if ( 'committed' === $row['state'] ) {
			$note = null === $row['note_id'] ? null : $this->notes->find_note( (int) $row['note_id'] );
			if ( null !== $row['note_id'] && NoteRepository::query_failed() ) {
				throw new RuntimeException( 'Capture storage unavailable.' );
			}
			$task_id = null === ( $row['task_id'] ?? null ) ? null : (int) $row['task_id'];
			if ( null === $task_id && null === $note ) {
				$row = $this->ledger->update( $row, array( 'state' => 'purged' ) );
			} elseif ( null !== $task_id && null === $note && ! $this->ledger->task_exists( $task_id ) ) {
				$row = $this->ledger->update( $row, array( 'state' => 'purged' ) );
			}
		}
		if ( 'uploading' === $row['state'] && strtotime( $row['updated_at'] . ' UTC' ) <= time() - 604800 ) {
			$row = $this->cleanup( $row, true );
		}
		return $row;
	}

	/**
	 * Reconcile safe staging and publication cleanup while respecting all refs.
	 *
	 * @param array $row Row.
	 * @param bool  $expire Whether to expire atomically with manifest cleanup.
	 * @return array Updated row.
	 * @throws RuntimeException On failed cleanup.
	 */
	private function cleanup( array $row, bool $expire = false ): array {
		$result = $this->writer->with_graph_locks(
			function () use ( $row, $expire ): array {
				$journal = $this->journal( $row );
				// Text-only generations cannot have chunks; their erasure needs no media root.
				if ( $journal || ( null !== $row['manifest_json'] && $this->manifest( $row )['assets'] ) ) {
					$this->staging->remove( $row['generation'] );
				}
				foreach ( $journal as $key ) {
					if ( 0 === $this->ledger->asset_count( $key ) && 0 === $this->ledger->journal_count( $key, (int) $row['id'] ) ) {
						$deleted = $this->storage->delete_managed( $key );
						if ( is_wp_error( $deleted ) ) {
								throw new RuntimeException( 'Capture storage unavailable.' );
						}
					}
				}
				return $this->ledger->update(
					$row,
					array_merge(
						array(
							'manifest_json' => null,
							'journal_json'  => '{}',
						),
						$expire ? array(
							'state'          => 'expired',
							'reserved_bytes' => 0,
						) : array()
					)
				);
			}
		);
		if ( is_wp_error( $result ) ) {
			throw new RuntimeException( 'Capture storage unavailable.' );
		}
		return $result;
	}

	/**
	 * Read trusted-but-checked publication journal.
	 *
	 * @param array $row Row.
	 * @return array Journal.
	 * @throws RuntimeException On corruption.
	 */
	private function journal( array $row ): array {
		$journal = json_decode( $row['journal_json'], true );
		if ( ! is_array( $journal ) || count( $journal ) > 20 ) {
			throw new RuntimeException( 'Capture storage unavailable.' );
		}
		foreach ( $journal as $id => $key ) {
			if ( ! CaptureManifest::uuid( $id ) || ! is_string( $key ) ) {
				throw new RuntimeException( 'Capture storage unavailable.' );
			}
		}
		return $journal;
	}

	/**
	 * Publish originals before one canonical metadata/receipt transaction.
	 *
	 * @param array $row Row.
	 * @param array $manifest Manifest.
	 * @param bool  $replayed Replay marker.
	 * @return array|WP_Error Receipt.
	 */
	private function commit_row( array $row, array $manifest, bool $replayed ): array|WP_Error {
		$receipt = $this->receipt( $row, $replayed );
		if ( $receipt['missing_chunks'] ) {
			return CaptureManifest::error( 'incomplete', 409 );
		}
		if ( 'task' === ( $manifest['destination'] ?? null ) ) {
			return $this->commit_task( $row, $manifest, $replayed );
		}
		$result = $this->writer->with_graph_locks(
			function () use ( &$row, $manifest ): array|WP_Error {
				$prepared = $this->prepare_assets( $row, $manifest );
				if ( is_wp_error( $prepared ) ) {
					return $prepared;
				}
				$actor = (int) $row['actor_user_id'];
				if ( 'annotation' === $manifest['kind'] ) {
					return $this->annotate( $row, $manifest, $prepared );
				}
				return $this->writer->capture_prepared(
					$this->note_input( $manifest ),
					$prepared,
					$actor,
					function ( int $id, int $version ) use ( &$row ): bool {
						$row = $this->ledger->update(
							$row,
							array(
								'state'          => 'committed',
								'note_id'        => $id,
								'note_version'   => $version,
								'reserved_bytes' => 0,
							)
						);
						return true;
					},
					$row['request_digest']
				);
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $this->accepted( (int) $row['actor_user_id'], $row, $replayed );
	}

	/**
	 * Publish the staged originals and build their immutable metadata.
	 *
	 * @param array $row Row, updated when a journal key is reserved.
	 * @param array $manifest Manifest.
	 * @return array|WP_Error Prepared asset metadata.
	 */
	private function prepare_assets( array &$row, array $manifest ): array|WP_Error {
		$prepared = array();
		$journal  = $this->journal( $row );
		foreach ( $manifest['assets'] as $descriptor ) {
			try {
				$path = $this->staging->assemble( $row['generation'], $descriptor );
			} catch ( \UnexpectedValueException $exception ) {
				return CaptureManifest::error( 'media', 400 );
			}
			$metadata = $this->storage->validate_file( $path, $descriptor['filename'], '', $descriptor['kind'] );
			if ( is_wp_error( $metadata ) || ! $this->media_matches( $descriptor, $metadata ) ) {
				return CaptureManifest::error( 'media', 400 );
			}
			$id = $descriptor['asset_id'];
			if ( ! isset( $journal[ $id ] ) ) {
				$key = $this->storage->allocate_key( $metadata['mime_type'] );
				if ( is_wp_error( $key ) ) {
					return CaptureManifest::error( 'storage', 500 );
				}
				$journal[ $id ] = $key;
				$row            = $this->ledger->update( $row, array( 'journal_json' => wp_json_encode( (object) $journal ) ) );
			}
			$written = $this->storage->write_file( $path, $metadata['mime_type'], $journal[ $id ] );
			if ( is_wp_error( $written ) ) {
				return CaptureManifest::error( 'storage', 500 );
			}
			$metadata['storage_key']  = $journal[ $id ];
			$metadata['capture_id']   = 'desktop:' . $id;
			$metadata['capture_hash'] = $descriptor['sha256'];
			$prepared[]               = $metadata;
		}
		return $prepared;
	}

	/**
	 * Build the canonical private Note input for a capture manifest.
	 *
	 * @param array $manifest Manifest.
	 * @return array Note input.
	 */
	private function note_input( array $manifest ): array {
		$input = array(
			'capture_id' => 'desktop:' . $manifest['capture_id'],
			'scope'      => 'private',
			'content'    => $manifest['text'],
			'sources'    => array( CaptureManifest::source( $manifest ) ),
		);
		$html  = CaptureMarkdown::html( $manifest );
		if ( null !== $html ) {
			$input['content']        = $html;
			$input['content_format'] = 'html';
		}
		if ( array_key_exists( 'title', $manifest ) ) {
			$input['title'] = $manifest['title'];
		}
		return $input;
	}

	/**
	 * Finish a durable acceptance: re-read the receipt and remove staging.
	 *
	 * @param int   $actor Actor.
	 * @param array $row Accepted row identity.
	 * @param bool  $replayed Replay marker.
	 * @return array|WP_Error Receipt.
	 */
	private function accepted( int $actor, array $row, bool $replayed ): array|WP_Error {
		// Re-read ledger acceptance: a post-commit Note read failure never reapplies it.
		$accepted = $this->ledger->find( $actor, $row['capture_id'] );
		if ( null === $accepted || 'committed' !== $accepted['state'] ) {
			return CaptureManifest::error( 'storage', 500 );
		}
		try {
			$accepted = $this->cleanup( $accepted );
		} catch ( Throwable $exception ) {
			// Acceptance is durable; retain journal/manifest until bounded maintenance succeeds.
			return $this->receipt( $accepted, $replayed );
		}
		return $this->receipt( $accepted, $replayed );
	}

	/**
	 * Accept a capture whose manifest asks for an Inbox task.
	 *
	 * @param array $row Row.
	 * @param array $manifest Manifest.
	 * @param bool  $replayed Replay marker.
	 * @return array|WP_Error Receipt.
	 * @throws RuntimeException On failed storage reads.
	 */
	private function commit_task( array $row, array $manifest, bool $replayed ): array|WP_Error {
		$actor = (int) $row['actor_user_id'];
		if ( 'screenshot' !== $manifest['kind'] ) {
			$result = $this->create_inbox_task(
				$manifest,
				$actor,
				self::observation_url( $manifest ),
				function ( int $task_id ) use ( &$row ): bool {
					$row = $this->ledger->update(
						$row,
						array(
							'state'          => 'committed',
							'note_id'        => null,
							'note_version'   => null,
							'task_id'        => $task_id,
							'reserved_bytes' => 0,
						)
					);
					return true;
				}
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			return $this->accepted( $actor, $row, $replayed );
		}
		if ( null === $row['note_id'] ) {
			$result = $this->writer->with_graph_locks(
				function () use ( &$row, $manifest, $actor ): array|WP_Error {
					$prepared = $this->prepare_assets( $row, $manifest );
					if ( is_wp_error( $prepared ) ) {
						return $prepared;
					}
					return $this->writer->capture_prepared(
						$this->note_input( $manifest ),
						$prepared,
						$actor,
						function ( int $id, int $version ) use ( &$row ): bool {
							$row = $this->ledger->update(
								$row,
								array(
									'note_id'      => $id,
									'note_version' => $version,
								)
							);
							return true;
						},
						$row['request_digest']
					);
				}
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$note_id      = (int) ( $result['note']['id'] ?? 0 );
			$note_version = (int) ( $result['note']['version'] ?? 0 );
			if ( $note_id <= 0 || $note_version <= 0 ) {
				return CaptureManifest::error( 'storage', 500 );
			}
			$row = $this->ledger->update(
				$row,
				array(
					'note_id'      => $note_id,
					'note_version' => $note_version,
				)
			);
		}
		$note_id = (int) $row['note_id'];
		$note    = $this->notes->find_note( $note_id );
		if ( NoteRepository::query_failed() ) {
			throw new RuntimeException( 'Capture storage unavailable.' );
		}
		if ( null === $note || null !== $note['trashed_at'] ) {
			$last_version = null === $note ? (int) ( $row['note_version'] ?? 0 ) : (int) $note['version'];
			return $this->commit_unlinked_task( $row, $manifest, $actor, $note_id, $replayed, $last_version );
		}
		$result = $this->link_screenshot_task( $row, $manifest, $actor, $note_id, $note );
		if ( is_wp_error( $result ) && 'pandatask_note_conflict' === $result->get_error_code() ) {
			$note = $this->notes->find_note( $note_id );
			if ( NoteRepository::query_failed() ) {
				throw new RuntimeException( 'Capture storage unavailable.' );
			}
			if ( null === $note || null !== $note['trashed_at'] ) {
				$last_version = null === $note ? (int) ( $row['note_version'] ?? 0 ) : (int) $note['version'];
				return $this->commit_unlinked_task( $row, $manifest, $actor, $note_id, $replayed, $last_version );
			}
			$result = $this->link_screenshot_task( $row, $manifest, $actor, $note_id, $note );
			if ( is_wp_error( $result ) && 'pandatask_note_conflict' === $result->get_error_code() ) {
				return $this->receipt( $row, $replayed );
			}
		}
		if ( is_wp_error( $result ) && 'pandatask_capture_note_missing' === $result->get_error_code() ) {
			$last_version = (int) ( $row['note_version'] ?? 0 );
			$missing      = $this->notes->find_note( $note_id );
			if ( null !== $missing ) {
				$last_version = (int) $missing['version'];
			}
			return $this->commit_unlinked_task( $row, $manifest, $actor, $note_id, $replayed, $last_version );
		}
		if ( is_wp_error( $result ) && 'pandatask_capture_note_full' === $result->get_error_code() ) {
			$url = TaskBoardUrlResolver::resolve_note( (string) $note['board_name'], $note_id );
			return $this->commit_unlinked_task( $row, $manifest, $actor, $note_id, $replayed, (int) $note['version'], is_string( $url ) ? $url : null );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $this->accepted( $actor, $row, $replayed );
	}

	/**
	 * Attempt to create and link one screenshot task at the Note's current version.
	 *
	 * @param array $row Row.
	 * @param array $manifest Manifest.
	 * @param int   $actor Actor.
	 * @param int   $note_id Note ID.
	 * @param array $note Note row.
	 * @return array|WP_Error Task reference or error.
	 */
	private function link_screenshot_task( array &$row, array $manifest, int $actor, int $note_id, array $note ): array|WP_Error {
		$expected = (int) $note['version'];
		$url      = TaskBoardUrlResolver::resolve_note( (string) $note['board_name'], (int) $note['id'] );
		return $this->writer->with_graph_locks(
			function () use ( &$row, $manifest, $actor, $note_id, $expected, $url ): array|WP_Error {
				$task_id = $this->create_inbox_task(
					$manifest,
					$actor,
					is_string( $url ) ? $url : null,
					function ( int $task_id ) use ( &$row, $actor, $note_id, $expected, $manifest ): bool|WP_Error {
						$locked = $this->notes->lock_note( $note_id );
						if ( NoteRepository::query_failed() ) {
							return NoteRepository::storage_error();
						}
						if ( null === $locked || null !== $locked['trashed_at'] ) {
							return new WP_Error( 'pandatask_capture_note_missing', __( 'The note is no longer available.', 'pandatask' ), array( 'status' => 409 ) );
						}
						if ( (int) $locked['version'] !== $expected ) {
							return new WP_Error(
								'pandatask_note_conflict',
								__( 'The note changed. Reload before retrying.', 'pandatask' ),
								array(
									'status'          => 409,
									'current_version' => (int) $locked['version'],
								)
							);
						}
						$references = $this->notes->references( $note_id );
						if ( NoteRepository::query_failed() ) {
							return NoteRepository::storage_error();
						}
						if ( count( array_filter( $references, static fn( array $ref ): bool => 'related' === $ref['relation_type'] ) ) >= 100 ) {
							return new WP_Error( 'pandatask_capture_note_full', __( 'The note cannot take another link.', 'pandatask' ), array( 'status' => 409 ) );
						}
						if ( ! $this->notes->add_reference( $note_id, 'task', $task_id, 'related', $actor ) || ! $this->notes->update_note( $note_id, array(), $actor ) || ! $this->notes->record_revision( $note_id, $actor, 'user', 'task_created' ) || ! $this->actions->insert( $note_id, $actor, 'desktop:' . $manifest['capture_id'], $row['request_digest'], $task_id ) ) {
							return NoteRepository::storage_error();
						}
						$row = $this->ledger->update(
							$row,
							array(
								'state'          => 'committed',
								'note_id'        => $note_id,
								'note_version'   => $expected + 1,
								'task_id'        => $task_id,
								'reserved_bytes' => 0,
							)
						);
						return true;
					}
				);
				return is_wp_error( $task_id ) ? $task_id : array( 'task_id' => $task_id );
			}
		);
	}

	/**
	 * Accept a task whose Note is in the bin, gone, or full of links, without linking it.
	 *
	 * @param array       $row          Row.
	 * @param array       $manifest     Manifest.
	 * @param int         $actor        Actor.
	 * @param int         $note_id      Recorded Note ID.
	 * @param bool        $replayed     Replay marker.
	 * @param int         $last_version Last known Note version.
	 * @param string|null $url          Page of a Note that can still be opened.
	 * @return array|WP_Error Receipt.
	 */
	private function commit_unlinked_task( array &$row, array $manifest, int $actor, int $note_id, bool $replayed, int $last_version, ?string $url = null ): array|WP_Error {
		$result = $this->writer->with_graph_locks(
			function () use ( &$row, $manifest, $actor, $note_id, $last_version, $url ): array|WP_Error {
				$task_id = $this->create_inbox_task(
					$manifest,
					$actor,
					$url,
					function ( int $task_id ) use ( &$row, $note_id, $last_version ): bool {
						$row = $this->ledger->update(
							$row,
							array(
								'state'          => 'committed',
								'note_id'        => $note_id,
								'note_version'   => $last_version,
								'task_id'        => $task_id,
								'reserved_bytes' => 0,
							)
						);
						return true;
					}
				);
				return is_wp_error( $task_id ) ? $task_id : array( 'task_id' => $task_id );
			}
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $this->accepted( $actor, $row, $replayed );
	}

	/**
	 * Create an untriaged desktop Inbox task through the canonical mutation service.
	 *
	 * @param array       $manifest      Manifest.
	 * @param int         $actor         Actor.
	 * @param string|null $url           Capture URL, or null to omit it.
	 * @param callable    $before_commit Atomic ledger/link callback.
	 * @return int|WP_Error Task ID or error.
	 */
	private function create_inbox_task( array $manifest, int $actor, ?string $url, callable $before_commit ): int|WP_Error {
		$task_id = $this->mutations->createTask(
			$this->task_data( $manifest, $actor, $url ),
			array(
				'actor_id'      => $actor,
				'creator_id'    => $actor,
				'before_commit' => $before_commit,
			)
		);
		if ( is_wp_error( $task_id ) ) {
			return $task_id;
		}
		if ( ! is_int( $task_id ) || $task_id <= 0 ) {
			return CaptureManifest::error( 'storage', 500 );
		}
		return $task_id;
	}

	/**
	 * Build task input with the same fields an Inbox capture writes.
	 *
	 * @param array       $manifest Manifest.
	 * @param int         $actor Actor.
	 * @param string|null $url Capture URL, or null to omit it.
	 * @return array Task data.
	 */
	private function task_data( array $manifest, int $actor, ?string $url ): array {
		$html        = CaptureMarkdown::html( $manifest );
		$identity    = self::task_identity( $manifest, $html );
		$capture_url = is_string( $url ) && '' !== $url ? esc_url_raw( $url ) : '';
		$data        = array(
			'board_name'     => 'user_' . $actor,
			'name'           => $identity['name'],
			'description'    => TaskDescriptionService::sanitize( self::task_description( $manifest, $identity, $html ) ),
			'status'         => 'pending',
			'priority'       => 5,
			'task_type'      => 'task',
			'inbox_state'    => 'untriaged',
			'capture_source' => 'desktop',
			'capture_url'    => '' !== $capture_url ? $capture_url : null,
			'is_recurring'   => false,
		);
		if ( '' !== $capture_url ) {
			$data['attachment_type']     = 'link';
			$data['attachment_url']      = $capture_url;
			$data['attachment_filename'] = $identity['name'];
		}
		return $data;
	}

	/**
	 * Derive the task name and any label text lost to sanitisation.
	 *
	 * @param array       $manifest Manifest.
	 * @param string|null $html Converted text of a formatted capture.
	 * @return array{name:string,title_lost:?string,name_lost:bool} Task identity.
	 */
	private static function task_identity( array $manifest, ?string $html ): array {
		$name       = '';
		$title_lost = null;
		$name_lost  = false;
		if ( array_key_exists( 'title', $manifest ) ) {
			$title     = (string) $manifest['title'];
			$sanitized = sanitize_text_field( $title );
			$trimmed   = trim( $title );
			if ( $trimmed !== $sanitized ) {
				$title_lost = $title;
			}
			if ( '' !== $sanitized ) {
				$name      = self::cut_name( $sanitized, 255 );
				$name_lost = $sanitized !== $name || $trimmed !== $sanitized;
			}
		}
		if ( '' === $name ) {
			$lines = null === $html ? (array) preg_split( '/\R/u', (string) $manifest['text'] ) : CaptureMarkdown::lines( $html );
			foreach ( $lines as $candidate ) {
				$sanitized = sanitize_text_field( $candidate );
				if ( '' === $sanitized ) {
					continue;
				}
				$name      = self::cut_name( $sanitized, 255 );
				$trimmed   = trim( $candidate );
				$name_lost = $trimmed !== $sanitized || $sanitized !== $name;
				break;
			}
		}
		if ( '' === $name ) {
			$name = __( 'Desktop capture', 'pandatask' );
		}
		return array(
			'name'       => $name,
			'title_lost' => $title_lost,
			'name_lost'  => $name_lost,
		);
	}

	/**
	 * Build the description: converted text, or escaped plain text with its paragraphs and line breaks.
	 *
	 * @param array       $manifest Manifest.
	 * @param array       $identity Task identity.
	 * @param string|null $html Converted text of a formatted capture.
	 * @return string Description HTML.
	 */
	private static function task_description( array $manifest, array $identity, ?string $html ): string {
		$paragraphs = array();
		if ( null !== $identity['title_lost'] ) {
			$paragraphs[] = self::paragraph_html( (string) $identity['title_lost'] );
		}
		$text      = (string) $manifest['text'];
		$collapsed = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( '' !== $collapsed && ( true === $identity['name_lost'] || $collapsed !== $identity['name'] ) ) {
			if ( null !== $html ) {
				$paragraphs[] = $html;
			} else {
				foreach ( (array) preg_split( '/\R{2,}/u', $text ) as $part ) {
					$paragraphs[] = self::paragraph_html( (string) $part );
				}
			}
		}
		return implode( '', $paragraphs );
	}

	/**
	 * Escape one plain-text paragraph and keep single line breaks.
	 *
	 * @param string $text Plain text.
	 * @return string Safe paragraph HTML.
	 */
	private static function paragraph_html( string $text ): string {
		return '<p>' . nl2br( esc_html( trim( $text ) ), false ) . '</p>';
	}

	/**
	 * Read an HTTP(S) observation URI, ignoring local file context.
	 *
	 * @param array $manifest Manifest.
	 * @return string|null URI.
	 */
	private static function observation_url( array $manifest ): ?string {
		$observation = $manifest['observation'] ?? null;
		if ( ! $observation instanceof \stdClass || ! isset( $observation->document_uri ) || ! is_string( $observation->document_uri ) ) {
			return null;
		}
		$parts  = wp_parse_url( $observation->document_uri );
		$scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
		return in_array( $scheme, array( 'http', 'https' ), true ) ? $observation->document_uri : null;
	}

	/**
	 * Cut a task name at a word boundary where possible.
	 *
	 * @param string $name Name.
	 * @param int    $max Maximum characters.
	 * @return string Cut name.
	 */
	private static function cut_name( string $name, int $max ): string {
		if ( self::length( $name ) <= $max ) {
			return $name;
		}
		$cut   = self::slice( $name, $max );
		$space = strrpos( $cut, ' ' );
		if ( false !== $space && $space > 0 ) {
			$cut = rtrim( substr( $cut, 0, $space ) );
		}
		return $cut;
	}

	/**
	 * Count Unicode characters.
	 *
	 * @param string $value Value.
	 * @return int Length.
	 */
	private static function length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : (int) preg_match_all( '/./us', $value );
	}

	/**
	 * Slice Unicode characters.
	 *
	 * @param string $value Value.
	 * @param int    $max Maximum characters.
	 * @return string Slice.
	 */
	private static function slice( string $value, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max, 'UTF-8' ) : implode( '', array_slice( (array) preg_split( '//u', $value, -1, PREG_SPLIT_NO_EMPTY ), 0, $max ) );
	}

	/**
	 * Compare every descriptor-derived media field to original bytes.
	 *
	 * @param array $descriptor Manifest descriptor.
	 * @param array $metadata Derived metadata.
	 * @return bool Exact match.
	 */
	private function media_matches( array $descriptor, array $metadata ): bool {
		foreach ( array(
			'mime_type'   => 'mime_type',
			'byte_length' => 'bytes',
			'sha256'      => 'content_hash',
			'width'       => 'width',
			'height'      => 'height',
			'duration_ms' => 'duration_ms',
			'sample_rate' => 'sample_rate',
			'channels'    => 'channels',
		) as $wire => $derived ) {
			if ( ( $metadata[ $derived ] ?? null ) !== $descriptor[ $wire ] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Append a versioned annotation through the existing canonical CAS writer.
	 *
	 * @param array $row Annotation identity.
	 * @param array $manifest Manifest.
	 * @param array $prepared Original asset metadata.
	 * @return array|WP_Error Canonical mutation result.
	 */
	private function annotate( array $row, array $manifest, array $prepared ): array|WP_Error {
		$actor  = (int) $row['actor_user_id'];
		$parent = $this->ledger->find( $actor, $manifest['parent_capture_id'] );
		if ( null === $parent || ! in_array( $parent['state'], array( 'committed', 'purged' ), true ) ) {
			return CaptureManifest::error( 'parent_conflict', 409 );
		}
		if ( 'task' === ( $parent['destination'] ?? null ) && null === $parent['note_id'] ) {
			return CaptureManifest::error( 'parent_conflict', 409 );
		}
		$parent = $this->reconcile( $parent );
		if ( 'purged' === $parent['state'] ) {
			return CaptureManifest::error( 'purged', 410 );
		}
		$id   = (int) $parent['note_id'];
		$note = $this->notes->find_note( $id );
		if ( NoteRepository::query_failed() ) {
			return CaptureManifest::error( 'storage', 500 );
		}
		if ( null === $note || null !== $note['trashed_at'] ) {
			return CaptureManifest::error( 'purged', 410 );
		}
		return $this->writer->change(
			$id,
			$manifest['parent_note_version'],
			$actor,
			'user',
			'capture_annotated',
			function ( NoteRepository $repo, array $locked ) use ( $row, $manifest, $prepared, $id, $actor ): array|WP_Error {
				if ( null !== $locked['trashed_at'] ) {
					return CaptureManifest::error( 'purged', 410 );
				}
				$comment = NoteInput::normalize( array( 'content' => $manifest['text'] ), false );
				if ( is_wp_error( $comment ) ) {
					return $comment;
				}
				$body = NoteInput::normalize(
					array(
						'content'        => $locked['content'] . ( '' !== $manifest['text'] ? $comment['content'] : '' ),
						'content_format' => 'html',
					),
					false
				);
				if ( is_wp_error( $body ) ) {
					return $body;
				}
				$sources = $repo->sources( $id );
				if ( NoteRepository::query_failed() ) {
					return CaptureManifest::error( 'storage', 500 );
				}
				$stored      = $sources;
				$current_ids = array_column( $sources, 'id' );
				$current_ids = array_map( 'intval', $current_ids );
				foreach ( $sources as &$source ) {
					$source['id']          = (int) $source['id'];
					$source['locator']     = json_decode( $source['locator_json'] );
					$source['captured_at'] = null === $source['captured_at'] ? null : str_replace( ' ', 'T', $source['captured_at'] ) . 'Z';
					$source                = array_intersect_key( $source, array_flip( array( 'id', 'kind', 'namespace', 'url', 'external_id', 'title', 'excerpt', 'source_version', 'locator', 'captured_at' ) ) );
				}
				unset( $source );
				$sources[] = CaptureManifest::source( $manifest );
				$sources   = NoteInput::sources( $sources, $current_ids );
				if ( is_wp_error( $sources ) || ! $repo->replace_sources( $id, $sources ) ) {
					return is_wp_error( $sources ) ? $sources : CaptureManifest::error( 'storage', 500 );
				}
				$assets = new NoteAssetRepository();
				foreach ( $prepared as $metadata ) {
					$asset_id = $assets->insert_asset( $id, $metadata, $actor );
					if ( is_wp_error( $asset_id ) || ! $assets->link( $id, $asset_id ) ) {
						return CaptureManifest::error( 'storage', 500 );
					}
				}
				$this->ledger->update(
					$row,
					array(
						'state'          => 'committed',
						'note_id'        => $id,
						'note_version'   => (int) $locked['version'] + 1,
						'reserved_bytes' => 0,
					)
				);
				return array(
					'fields'  => array_intersect_key( $body, array_flip( array( 'content', 'content_text', 'format_version' ) ) ) + NoteSourceGroup::follow( $locked, $stored, $sources ),
					'changed' => true,
				);
			}
		);
	}
}
