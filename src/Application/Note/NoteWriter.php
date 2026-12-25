<?php
/**
 * Transactional note mutations.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Note;

use Pandatask\Application\Security\NoteAccessPolicy;
use Pandatask\Domain\Note\NoteInput;
use Pandatask\Domain\Note\NoteSourceGroup;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\NoteRepository;
use Pandatask\Infrastructure\Persistence\NoteAssetRepository;
use Throwable;
use WP_Error;

/** Owns note-specific compare-and-swap and initial capture orchestration. */
final class NoteWriter {
	/**
	 * Construct.
	 *
	 * @param ?NoteRepository   $repository Repository.
	 * @param ?NoteAccessPolicy $policy Policy.
	 * @param ?NoteReader       $reader Reader.
	 */
	public function __construct( private ?NoteRepository $repository = null, private ?NoteAccessPolicy $policy = null, private ?NoteReader $reader = null ) {
		$this->repository = $repository ?? new NoteRepository();
		$this->policy     = $policy ?? new NoteAccessPolicy( $this->repository );
		$this->reader     = $reader ?? new NoteReader( $this->repository, $this->policy );
	}

	/**
	 * Capture.
	 *
	 * @param array $input Input.
	 * @param int   $actor Actor.
	 * @return array|WP_Error Result.
	 */
	public function capture( array $input, int $actor ): array|WP_Error {
		return $this->capture_transaction( $input, $actor );
	}

	/**
	 * Create a prepared private desktop capture in the canonical transaction.
	 *
	 * @param array    $input Canonical Note input with internal capture prefix.
	 * @param array    $initial_assets Validated protected immutable metadata.
	 * @param int      $actor Actor.
	 * @param callable $before_commit Atomic receipt callback accepting ID/version.
	 * @param string   $capture_digest Exact request digest.
	 * @return array|WP_Error Result.
	 */
	public function capture_prepared( array $input, array $initial_assets, int $actor, callable $before_commit, string $capture_digest ): array|WP_Error {
		if ( 'private' !== ( $input['scope'] ?? null ) || ! preg_match( '/^desktop:[a-f0-9-]{36}$/D', (string) ( $input['capture_id'] ?? '' ) ) || ! preg_match( '/^[a-f0-9]{64}$/D', $capture_digest ) ) {
			return NoteInput::invalid( 'capture_id' );
		}
		return $this->capture_transaction( $input, $actor, $initial_assets, $before_commit, $capture_digest );
	}

	/**
	 * Share normalization, authorization and one transaction for capture writers.
	 *
	 * @param array         $input Input.
	 * @param int           $actor Actor.
	 * @param array         $initial_assets Prepared assets.
	 * @param callable|null $before_commit Atomic receipt callback.
	 * @param string|null   $capture_digest Internal digest override.
	 * @return array|WP_Error Result.
	 */
	private function capture_transaction( array $input, int $actor, array $initial_assets = array(), ?callable $before_commit = null, ?string $capture_digest = null ): array|WP_Error {
		if ( $actor <= 0 ) {
			return NoteAccessPolicy::auth_error( $actor );
		}
		$normalized = NoteInput::normalize( $input );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}
		$board = 'private' === $normalized['scope'] ? 'user_' . $actor : $normalized['board_name'];
		if ( ! $this->policy->can_create( $normalized['scope'], $board, $actor ) ) {
			return NoteAccessPolicy::auth_error( $actor );
		}
		$digest   = $capture_digest ?? NoteInput::digest( $normalized );
		$existing = $this->repository->find_capture( $actor, $normalized['capture_id'] );
		if ( null !== $existing ) {
			return $this->replay( $existing, $digest, $actor );
		}
		if ( ! $this->policy->category_valid( $normalized['category_id'], $board ) ) {
			return NoteInput::invalid( 'category_id' );
		}
		foreach ( $normalized['references'] as $ref ) {
			if ( null === $this->policy->target_summary( $ref['target_type'], $ref['target_id'], $actor ) ) {
				return NoteInput::invalid( 'references' );
			}
		}
		$create = function () use ( $normalized, $board, $digest, $actor, $initial_assets, $before_commit ): array|WP_Error {
			if ( ! DatabaseContext::beginTransaction() ) {
				return NoteRepository::storage_error();
			}
			try {
				if ( ! $this->policy->can_create( $normalized['scope'], $board, $actor ) ) {
					DatabaseContext::rollback();
					return NoteAccessPolicy::auth_error( $actor );
				}
				if ( ! $this->policy->category_valid( $normalized['category_id'], $board ) ) {
					DatabaseContext::rollback();
					return NoteInput::invalid( 'category_id' );
				}
				foreach ( $normalized['references'] as $ref ) {
					if ( null === $this->policy->target_summary( $ref['target_type'], $ref['target_id'], $actor ) ) {
						DatabaseContext::rollback();
						return NoteInput::invalid( 'references' );
					}
				}
				$note                  = $normalized;
				$note['board_name']    = $board;
				$note['owner_user_id'] = 'private' === $note['scope'] ? $actor : null;
				$note['capture_hash']  = $digest;
				$id                    = $this->repository->create_bundle( $note, $normalized['sources'], $normalized['references'], $actor, $normalized['origin'], 'captured', array(), $initial_assets );
				if ( is_wp_error( $id ) ) {
					DatabaseContext::rollback();
					$race = $this->repository->find_capture( $actor, $normalized['capture_id'] );
					return null === $race ? $id : $this->replay( $race, $digest, $actor );
				}
				if ( null !== $before_commit ) {
					$receipt = $before_commit( $id, 1 );
					if ( is_wp_error( $receipt ) || false === $receipt ) {
						DatabaseContext::rollback();
						return is_wp_error( $receipt ) ? $receipt : NoteRepository::storage_error();
					}
				}
				if ( ! DatabaseContext::commit() ) {
					DatabaseContext::rollback();
					return NoteRepository::storage_error();
				}
				$read = $this->reader->get_note( $id, $actor );
				return is_wp_error( $read ) ? $read : $read + array( 'replayed' => false );
			} catch ( Throwable $exception ) {
				DatabaseContext::rollback();
				return NoteRepository::storage_error();
			}
		};
		return $normalized['references'] || null !== $normalized['category_id'] ? $this->with_graph_locks( $create ) : $create();
	}

	/**
	 * Update note.
	 *
	 * @param int   $id Id.
	 * @param array $input Input.
	 * @param int   $actor Actor.
	 * @return array|WP_Error Result.
	 */
	public function update_note( int $id, array $input, int $actor ): array|WP_Error {
		$version = $this->expected_version( $input );
		if ( is_wp_error( $version ) ) {
			return $version;
		}
		$existing = $this->repository->find_note( $id );
		if ( null === $existing || ! $this->policy->can_write_note( $existing, $actor ) ) {
			return null === $existing ? NoteAccessPolicy::not_found() : NoteAccessPolicy::auth_error( $actor );
		}
		$allowed_sources = $this->repository->sources( $id );
		if ( NoteRepository::query_failed() ) {
			return NoteRepository::storage_error();
		}
		$allowed_ids = array_map( static fn( array $source ): int => (int) $source['id'], $allowed_sources );
		$payload     = $input;
		unset( $payload['expected_version'] );
		$normalized = NoteInput::normalize( $payload, false, $allowed_ids );
		if ( is_wp_error( $normalized ) ) {
			return $normalized;
		}
		if ( array_key_exists( 'category_id', $normalized ) && ! $this->policy->category_valid( $normalized['category_id'], $existing['board_name'] ) ) {
			return NoteInput::invalid( 'category_id' );
		}
		$update = function () use ( $id, $version, $actor, $normalized ): array|WP_Error {
			return $this->change(
				$id,
				$version,
				$actor,
				$normalized['origin'],
				'updated',
				function ( NoteRepository $repo, array $locked ) use ( $normalized, $id ): array|WP_Error {
					$fields = array_intersect_key( $normalized, array_flip( array( 'title', 'content', 'content_text', 'instructions', 'format_version', 'category_id' ) ) );
					if ( array_key_exists( 'category_id', $fields ) && ! $this->policy->category_valid( $fields['category_id'], $locked['board_name'] ) ) {
						return NoteInput::invalid( 'category_id' );
					}
					if ( isset( $normalized['sources'] ) ) {
						$current_sources = $repo->sources( $id );
						if ( NoteRepository::query_failed() ) {
							return NoteRepository::storage_error();
						}
						$current_ids = array_map( static fn( array $source ): int => (int) $source['id'], $current_sources );
						foreach ( $normalized['sources'] as $source ) {
							if ( null !== $source['id'] && ! in_array( $source['id'], $current_ids, true ) ) {
								return NoteInput::invalid( 'sources.id' );
							}
						}
						if ( ! $repo->replace_sources( $id, $normalized['sources'] ) ) {
							return NoteRepository::storage_error();
						}
						$fields += NoteSourceGroup::follow( $locked, $normalized['sources'] );
					}
					return array(
						'fields'  => $fields,
						'changed' => (bool) $fields || isset( $normalized['sources'] ),
					);
				}
			);
		};
		return array_key_exists( 'category_id', $normalized ) ? $this->with_graph_locks( $update ) : $update();
	}

	/**
	 * Link.
	 *
	 * @param int   $id Id.
	 * @param array $input Input.
	 * @param int   $actor Actor.
	 * @return array|WP_Error Result.
	 */
	public function link( int $id, array $input, int $actor ): array|WP_Error {
		$version = $this->expected_version( $input );
		if ( is_wp_error( $version ) ) {
			return $version;
		}
		$refs = NoteInput::references(
			array(
				array(
					'target_type' => $input['target_type'] ?? null,
					'target_id'   => $input['target_id'] ?? null,
				),
			)
		);
		if ( is_wp_error( $refs ) ) {
			return $refs;
		}
		$ref    = $refs[0];
		$origin = $this->origin( $input );
		if ( is_wp_error( $origin ) ) {
			return $origin;
		}
		return $this->with_graph_locks(
			function () use ( $id, $version, $actor, $ref, $origin ): array|WP_Error {
				return $this->change(
					$id,
					$version,
					$actor,
					$origin,
					'reference_linked',
					function ( NoteRepository $repo, array $locked ) use ( $id, $ref, $actor ): array|WP_Error {
						if ( null !== $locked['trashed_at'] || ( 'note' === $ref['target_type'] && $id === $ref['target_id'] ) || null === $this->policy->target_summary( $ref['target_type'], $ref['target_id'], $actor ) ) {
							return NoteInput::invalid( 'target_id' );
						}
						global $wpdb;
						$references = $repo->references( $id );
						if ( '' !== $wpdb->last_error ) {
							return NoteRepository::storage_error();
						}
						$related_count = 0;
						foreach ( $references as $existing ) {
							$related_count += 'related' === $existing['relation_type'] ? 1 : 0;
							if ( 'related' === $existing['relation_type'] && $existing['target_type'] === $ref['target_type'] && (int) $existing['target_id'] === $ref['target_id'] ) {
								return array(
									'fields'  => array(),
									'changed' => false,
								);
							}
						}
						if ( $related_count >= 100 ) {
							return NoteInput::invalid( 'references' );
						}
						return $repo->add_reference( $id, $ref['target_type'], $ref['target_id'], 'related', $actor ) ? array(
							'fields'  => array(),
							'changed' => true,
						) : NoteRepository::storage_error();
					}
				);
			}
		);
	}

	/**
	 * Unlink.
	 *
	 * @param int    $id Id.
	 * @param string $target_type Target type.
	 * @param int    $target_id Target id.
	 * @param array  $input Input.
	 * @param int    $actor Actor.
	 * @return array|WP_Error Result.
	 */
	public function unlink( int $id, string $target_type, int $target_id, array $input, int $actor ): array|WP_Error {
		$version = $this->expected_version( $input );
		if ( is_wp_error( $version ) ) {
			return $version;
		}
		$refs = NoteInput::references(
			array(
				array(
					'target_type' => $target_type,
					'target_id'   => $target_id,
				),
			)
		);
		if ( is_wp_error( $refs ) ) {
			return $refs;
		}
		$origin = $this->origin( $input );
		if ( is_wp_error( $origin ) ) {
			return $origin;
		}
		return $this->with_graph_locks(
			function () use ( $id, $target_type, $target_id, $version, $actor, $origin ): array|WP_Error {
				return $this->change(
					$id,
					$version,
					$actor,
					$origin,
					'reference_unlinked',
					function ( NoteRepository $repo ) use ( $id, $target_type, $target_id, $actor ): array|WP_Error {
						if ( null === $this->policy->target_summary( $target_type, $target_id, $actor ) ) {
							return NoteAccessPolicy::auth_error( $actor );
						}
						$references = $repo->references( $id );
						if ( NoteRepository::query_failed() ) {
							return NoteRepository::storage_error();
						}
						foreach ( $references as $ref ) {
							if ( 'related' === $ref['relation_type'] && $ref['target_type'] === $target_type && (int) $ref['target_id'] === $target_id ) {
								return $repo->remove_reference( $id, $target_type, $target_id ) ? array(
									'fields'  => array(),
									'changed' => true,
								) : NoteRepository::storage_error();
							}
						}
						return array(
							'fields'  => array(),
							'changed' => false,
						);
					}
				);
			}
		);
	}

	/**
	 * Restore revision.
	 *
	 * @param int   $id Id.
	 * @param int   $revision Revision.
	 * @param array $input Input.
	 * @param int   $actor Actor.
	 * @return array|WP_Error Result.
	 */
	public function restore_revision( int $id, int $revision, array $input, int $actor ): array|WP_Error {
		$version = $this->expected_version( $input );
		if ( is_wp_error( $version ) ) {
			return $version;
		}
		$origin = $this->origin( $input );
		if ( is_wp_error( $origin ) ) {
			return $origin;
		}
		return $this->with_graph_locks(
			function () use ( $id, $revision, $version, $actor, $origin ): array|WP_Error {
				return $this->change(
					$id,
					$version,
					$actor,
					$origin,
					'revision_restored',
					function ( NoteRepository $repo, array $locked ) use ( $id, $revision, $actor ): array|WP_Error {
						$past = $repo->revision( $id, $revision );
						if ( null === $past ) {
							return NoteAccessPolicy::revision_not_found();
						}
						$snapshot = json_decode( $past['snapshot_json'], true );
						if ( ! is_array( $snapshot ) || ! isset( $snapshot['note'], $snapshot['sources'], $snapshot['references'] ) ) {
								return NoteRepository::storage_error();
						}
						$old      = $snapshot['note'];
						$category = null === $old['category_id'] ? null : (int) $old['category_id'];
						if ( ! $this->policy->category_valid( $category, $locked['board_name'] ) ) {
								$category = null;
						}
						$existing_sources = $repo->sources( $id );
						if ( NoteRepository::query_failed() ) {
							return NoteRepository::storage_error();
						}
						$existing_ids = array_map( static fn( array $source ): int => (int) $source['id'], $existing_sources );
						$sources      = array();
						foreach ( $snapshot['sources'] as $source ) {
								$sources[] = array(
									'id'             => in_array( (int) $source['id'], $existing_ids, true ) ? (int) $source['id'] : null,
									'kind'           => $source['kind'],
									'namespace'      => $source['namespace'],
									'url'            => $source['url'],
									'external_id'    => $source['external_id'],
									'title'          => $source['title'],
									'excerpt'        => $source['excerpt'],
									'source_version' => $source['source_version'],
									'locator'        => json_decode( $source['locator_json'] ) ?? new \stdClass(),
									'captured_at'    => str_replace( ' ', 'T', $source['captured_at'] ) . 'Z',
								);
						}
						$sources = NoteInput::sources( $sources, $existing_ids );
						if ( is_wp_error( $sources ) || ! $repo->replace_sources( $id, $sources ) ) {
							return is_wp_error( $sources ) ? $sources : NoteRepository::storage_error();
						}
						$refs = array();
						foreach ( $snapshot['references'] as $ref ) {
							if ( 'related' !== $ref['relation_type'] ) {
								continue;
							}
							if ( null !== $this->policy->target_summary( $ref['target_type'], (int) $ref['target_id'], $actor ) ) {
								$refs[] = array(
									'target_type' => $ref['target_type'],
									'target_id'   => (int) $ref['target_id'],
								);
							} elseif ( NoteRepository::query_failed() ) {
								// An unread target is not an inaccessible one: leaving it out would drop the link for good.
								return NoteRepository::storage_error();
							}
						}
						$refs = NoteInput::references( $refs );
						if ( is_wp_error( $refs ) || ! $repo->replace_references( $id, $refs, $actor ) ) {
							return is_wp_error( $refs ) ? $refs : NoteRepository::storage_error();
						}
						if ( ! ( new NoteAssetRepository() )->restore_links( $id, $snapshot['assets'] ?? array() ) ) {
							return NoteRepository::storage_error();
						}
						return array(
							'fields'  => array(
								'title'          => NoteTitleCleanup::is_fallback( (string) $old['title'], (string) $old['content_text'] ) ? '' : $old['title'],
								'content'        => $old['content'],
								'content_text'   => $old['content_text'],
								'instructions'   => $old['instructions'],
								'format_version' => 1,
								'category_id'    => $category,
							) + NoteSourceGroup::follow( $locked, $sources ),
							'changed' => true,
						);
					}
				);
			}
		);
	}

	/**
	 * Set trashed.
	 *
	 * @param int   $id Id.
	 * @param bool  $trashed Trashed.
	 * @param array $input Input.
	 * @param int   $actor Actor.
	 * @return array|WP_Error Result.
	 */
	public function set_trashed( int $id, bool $trashed, array $input, int $actor ): array|WP_Error {
		$version = $this->expected_version( $input );
		if ( is_wp_error( $version ) ) {
			return $version;
		}
		$origin = $this->origin( $input );
		if ( is_wp_error( $origin ) ) {
			return $origin;
		}
		return $this->change(
			$id,
			$version,
			$actor,
			$origin,
			$trashed ? 'trashed' : 'restored',
			static function ( NoteRepository $repo, array $locked ) use ( $trashed ): array {
				$already = null !== $locked['trashed_at'];
				return array(
					'fields'  => array( 'trashed_at' => $trashed ? current_time( 'mysql', true ) : null ),
					'changed' => $already !== $trashed,
				);
			}
		);
	}

	/**
	 * Keep a note with the notes from another source, or on its own.
	 *
	 * Its own sources stay as they were captured. The group is named by a note
	 * already in it, so only a group the actor can see can be chosen. A board
	 * note joins notes on its own board only: the name of a group comes from
	 * its notes, and a private one must not show there.
	 *
	 * @param int   $id Id.
	 * @param array $input Input.
	 * @param int   $actor Actor.
	 * @return array|WP_Error Result.
	 */
	public function move_to_source( int $id, array $input, int $actor ): array|WP_Error {
		$version = $this->expected_version( $input );
		if ( is_wp_error( $version ) ) {
			return $version;
		}
		$origin = $this->origin( $input );
		if ( is_wp_error( $origin ) ) {
			return $origin;
		}
		if ( ! array_key_exists( 'like_note_id', $input ) || array_diff( array_keys( $input ), array( 'expected_version', 'origin', 'like_note_id' ) ) || ( null !== $input['like_note_id'] && ! NoteInput::positive_id( $input['like_note_id'] ) ) ) {
			return NoteInput::invalid( 'like_note_id' );
		}
		$group = NoteSourceGroup::NONE;
		$like  = null;
		if ( null !== $input['like_note_id'] ) {
			$like = $this->repository->find_note( (int) $input['like_note_id'] );
			if ( NoteRepository::query_failed() ) {
				return NoteRepository::storage_error();
			}
			if ( null === $like || ! $this->policy->can_read_note( $like, $actor ) || '' === NoteSourceGroup::of_note( $like )['source_key'] ) {
				return NoteInput::invalid( 'like_note_id' );
			}
			$group = NoteSourceGroup::of_note( $like );
		}
		return $this->change(
			$id,
			$version,
			$actor,
			$origin,
			'source_moved',
			static function ( NoteRepository $repo, array $locked ) use ( $group, $like ): array|WP_Error {
				if ( null !== $locked['trashed_at'] ) {
					return NoteInput::invalid( 'id' );
				}
				if ( null !== $like && 'board' === $locked['scope'] && ( 'board' !== $like['scope'] || $like['board_name'] !== $locked['board_name'] ) ) {
					return NoteInput::invalid( 'like_note_id' );
				}
				return array(
					'fields'  => $group + array( 'source_moved' => 1 ),
					'changed' => empty( $locked['source_moved'] ) || NoteSourceGroup::of_note( $locked ) !== $group,
				);
			}
		);
	}

	/**
	 * Change.
	 *
	 * @param int      $id Id.
	 * @param int      $expected_version Expected version.
	 * @param int      $actor Actor.
	 * @param string   $origin Origin.
	 * @param string   $event Event.
	 * @param callable $callback Callback.
	 * @return array|WP_Error Result.
	 */
	public function change( int $id, int $expected_version, int $actor, string $origin, string $event, callable $callback ): array|WP_Error {
		if ( $actor <= 0 ) {
			return NoteAccessPolicy::auth_error( $actor );
		}
		if ( $expected_version <= 0 || ! in_array( $origin, array( 'user', 'agent', 'import' ), true ) || ! preg_match( '/^[a-z_]{1,32}$/D', $event ) ) {
			return NoteInput::invalid( 'expected_version' );
		}
		if ( ! DatabaseContext::beginTransaction() ) {
			return NoteRepository::storage_error();
		}
		try {
			$locked = $this->repository->lock_note( $id );
			if ( null === $locked || ! $this->policy->can_write_note( $locked, $actor ) ) {
				DatabaseContext::rollback();
				return null === $locked ? NoteAccessPolicy::not_found() : NoteAccessPolicy::auth_error( $actor );
			}
			if ( (int) $locked['version'] !== $expected_version ) {
				DatabaseContext::rollback();
				return new WP_Error(
					'pandatask_note_conflict',
					__( 'The note changed. Reload before retrying.', 'pandatask' ),
					array(
						'status'          => 409,
						'current_version' => (int) $locked['version'],
					)
				);
			}
			$result = $callback( $this->repository, $locked );
			if ( is_wp_error( $result ) || ! is_array( $result ) || ! isset( $result['fields'], $result['changed'] ) || ! is_array( $result['fields'] ) || ! is_bool( $result['changed'] ) ) {
				DatabaseContext::rollback();
				return is_wp_error( $result ) ? $result : NoteRepository::storage_error();
			}
			if ( array_diff( array_keys( $result['fields'] ), array( 'title', 'content', 'content_text', 'instructions', 'format_version', 'category_id', 'trashed_at', 'source_key', 'source_title', 'source_url', 'source_moved' ) ) ) {
				DatabaseContext::rollback();
				return NoteInput::invalid( 'fields' );
			}
			if ( isset( $result['fields']['format_version'] ) && 1 !== $result['fields']['format_version'] ) {
				DatabaseContext::rollback();
				return NoteInput::invalid( 'format_version' );
			}
			// Versions count content edits only. Trash, restore and a move to
			// another source change only the note row: no version bump and no
			// revision row, so existing revisions stay immutable (I-15).
			$counts_as_version = ! in_array( $event, array( 'trashed', 'restored', 'source_moved' ), true );
			if ( $result['changed'] && ( ! $this->repository->update_note( $id, $result['fields'], $actor, $counts_as_version ) || ( $counts_as_version && ! $this->repository->record_revision( $id, $actor, $origin, $event ) ) ) ) {
				DatabaseContext::rollback();
				return NoteRepository::storage_error();
			}
			if ( ! DatabaseContext::commit() ) {
				DatabaseContext::rollback();
				return NoteRepository::storage_error();
			}
			return $this->reader->get_note( $id, $actor );
		} catch ( Throwable $exception ) {
			DatabaseContext::rollback();
			return NoteRepository::storage_error();
		}
	}

	/**
	 * With graph locks.
	 *
	 * @param callable $callback Callback.
	 * @return array|WP_Error Result.
	 */
	public function with_graph_locks( callable $callback ): array|WP_Error {
		if ( ! DatabaseContext::acquireDependencyGraphLock() ) {
			return self::busy_error();
		}
		try {
			if ( ! DatabaseContext::acquireProjectHierarchyLock() ) {
				return self::busy_error();
			}
			try {
				return $callback();
			} finally {
				DatabaseContext::releaseProjectHierarchyLock();
			}
		} finally {
			DatabaseContext::releaseDependencyGraphLock();
		}
	}

	/**
	 * Replay.
	 *
	 * @param array  $existing Existing.
	 * @param string $digest Digest.
	 * @param int    $actor Actor.
	 * @return array|WP_Error Result.
	 */
	private function replay( array $existing, string $digest, int $actor ): array|WP_Error {
		if ( ! $this->policy->can_read_note( $existing, $actor ) || ! $this->policy->can_write_note( $existing, $actor ) ) {
			return NoteAccessPolicy::auth_error( $actor );
		}
		if ( ! hash_equals( $existing['capture_hash'], $digest ) ) {
			return new WP_Error( 'pandatask_note_capture_conflict', __( 'This capture key was used with different input.', 'pandatask' ), array( 'status' => 409 ) );
		}
		$result = $this->reader->get_note( (int) $existing['id'], $actor );
		return is_wp_error( $result ) ? $result : $result + array( 'replayed' => true );
	}

	/**
	 * Expected version.
	 *
	 * @param array $input Input.
	 * @return int|WP_Error Result.
	 */
	private function expected_version( array $input ): int|WP_Error {
		return NoteInput::positive_id( $input['expected_version'] ?? null ) ? (int) $input['expected_version'] : NoteInput::invalid( 'expected_version' );
	}

	/**
	 * Origin.
	 *
	 * @param array $input Input.
	 * @return string|WP_Error Result.
	 */
	private function origin( array $input ): string|WP_Error {
		$origin = $input['origin'] ?? 'user';
		return in_array( $origin, array( 'user', 'agent', 'import' ), true ) ? $origin : NoteInput::invalid( 'origin' );
	}

	/**
	 * Busy error.
	 *
	 * @return WP_Error Result.
	 */
	private static function busy_error(): WP_Error {
		return new WP_Error( 'pandatask_note_busy', __( 'The note is busy. Retry shortly.', 'pandatask' ), array( 'status' => 503 ) );
	}
}
