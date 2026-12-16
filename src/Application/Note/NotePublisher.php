<?php
/**
 * Explicit private-note publication.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Note;

use Pandatask\Application\Security\NoteAccessPolicy;
use Pandatask\Domain\Note\NoteInput;
use Pandatask\Domain\Capture\DesktopSourcePrivacy;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\NoteRepository;
use Pandatask\Infrastructure\Persistence\NoteAssetRepository;
use Throwable;
use WP_Error;

/** Creates an independent board snapshot without copying private history. */
final class NotePublisher {
	/**
	 * Construct.
	 *
	 * @param ?NoteRepository   $repository Repository.
	 * @param ?NoteAccessPolicy $policy Policy.
	 * @param ?NoteReader       $reader Reader.
	 * @param ?NoteWriter       $writer Writer.
	 */
	public function __construct( private ?NoteRepository $repository = null, private ?NoteAccessPolicy $policy = null, private ?NoteReader $reader = null, private ?NoteWriter $writer = null ) {
		$this->repository = $repository ?? new NoteRepository();
		$this->policy     = $policy ?? new NoteAccessPolicy( $this->repository );
		$this->reader     = $reader ?? new NoteReader( $this->repository, $this->policy );
		$this->writer     = $writer ?? new NoteWriter( $this->repository, $this->policy, $this->reader );
	}

	/**
	 * Publish.
	 *
	 * @param int   $source_id Source id.
	 * @param array $input Input.
	 * @param int   $actor Actor.
	 * @return array|WP_Error Result.
	 */
	public function publish( int $source_id, array $input, int $actor ): array|WP_Error {
		if ( $actor <= 0 ) {
			return NoteAccessPolicy::auth_error( $actor );
		}
		if ( array_diff( array_keys( $input ), array( 'expected_version', 'capture_id', 'board_name', 'category_id', 'include_sources', 'include_assets', 'include_references', 'include_instructions', 'include_device_context', 'origin' ) ) ) {
			return NoteInput::invalid( 'publication' );
		}
		$version  = $input['expected_version'] ?? null;
		$capture  = $input['capture_id'] ?? null;
		$board    = $input['board_name'] ?? null;
		$category = $input['category_id'] ?? null;
		$origin   = $input['origin'] ?? 'user';
		if ( ! NoteInput::positive_id( $version ) || ! is_string( $capture ) || ! preg_match( '/^[A-Za-z0-9._:-]{8,128}$/D', $capture ) || ! is_string( $board ) || ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,190}$/D', $board ) || preg_match( '/^user_[0-9]+$/D', $board ) || ( null !== $category && ! NoteInput::positive_id( $category ) ) || ! in_array( $origin, array( 'user', 'agent', 'import' ), true ) ) {
			return NoteInput::invalid( 'publication' );
		}
		$options = array();
		foreach ( array(
			'include_sources'        => true,
			'include_assets'         => true,
			'include_references'     => false,
			'include_instructions'   => false,
			'include_device_context' => false,
		) as $name => $default ) {
			$options[ $name ] = $input[ $name ] ?? $default;
			if ( ! is_bool( $options[ $name ] ) ) {
				return NoteInput::invalid( $name );
			}
		}
		$source = $this->repository->find_note( $source_id );
		if ( null === $source || 'private' !== $source['scope'] || ! $this->policy->can_read_note( $source, $actor ) ) {
			return null === $source ? NoteAccessPolicy::not_found() : NoteAccessPolicy::auth_error( $actor );
		}
		if ( ! $this->policy->can_create( 'board', $board, $actor ) ) {
			return NoteAccessPolicy::auth_error( $actor );
		}
		$digest_options = $options;
		// Preserve the immutable digest of older requests whose default did not
		// include this additive, opt-in publication choice.
		if ( ! $digest_options['include_device_context'] ) {
			unset( $digest_options['include_device_context'] );
		}
		$digest_input = array(
			'source_id'      => $source_id,
			'source_version' => (int) $version,
			'board_name'     => $board,
			'category_id'    => null === $category ? null : (int) $category,
			'options'        => $digest_options,
			'origin'         => $origin,
		);
		$digest       = hash( 'sha256', (string) wp_json_encode( $digest_input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		$existing     = $this->repository->find_capture( $actor, $capture );
		if ( null !== $existing ) {
			return $this->replay( $source, $existing, $digest, $actor );
		}
		if ( ! $this->policy->category_valid( null === $category ? null : (int) $category, $board ) ) {
			return NoteInput::invalid( 'category_id' );
		}
		return $this->writer->with_graph_locks(
			function () use ( $source_id, $source, $version, $capture, $board, $category, $options, $origin, $digest, $actor ): array|WP_Error {
				if ( ! DatabaseContext::beginTransaction() ) {
						return NoteRepository::storage_error();
				}
				try {
					$locked = $this->repository->lock_note( $source_id );
					if ( null === $locked || 'private' !== $locked['scope'] || ! $this->policy->can_read_note( $locked, $actor ) ) {
						DatabaseContext::rollback();
						return NoteAccessPolicy::auth_error( $actor );
					}
					if ( (int) $locked['version'] !== (int) $version ) {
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
					if ( ! $this->policy->can_create( 'board', $board, $actor ) ) {
						DatabaseContext::rollback();
						return NoteAccessPolicy::auth_error( $actor );
					}
					if ( ! $this->policy->category_valid( null === $category ? null : (int) $category, $board ) ) {
						DatabaseContext::rollback();
						return NoteInput::invalid( 'category_id' );
					}
								$source_rows = $options['include_sources'] ? $this->repository->sources( $source_id ) : array();
					if ( NoteRepository::query_failed() ) {
						DatabaseContext::rollback();
						return NoteRepository::storage_error();
					}
					$asset_rows = $options['include_assets'] ? ( new NoteAssetRepository() )->list_for_note( $source_id ) : array();
					if ( NoteRepository::query_failed() ) {
						DatabaseContext::rollback();
						return NoteRepository::storage_error();
					}
					$sources = array();
					foreach ( $source_rows as $row ) {
						$row       = DesktopSourcePrivacy::project( $row, $options['include_device_context'] );
						$sources[] = array(
							'id'             => null,
							'kind'           => $row['kind'],
							'namespace'      => $row['namespace'],
							'url'            => $row['url'],
							'external_id'    => $row['external_id'],
							'title'          => $row['title'],
							'excerpt'        => $row['excerpt'],
							'source_version' => $row['source_version'],
							'locator_json'   => $row['locator_json'],
							'captured_at'    => str_replace( ' ', 'T', $row['captured_at'] ) . 'Z',
						);
					}
					$refs = array(
						array(
							'target_type'   => 'note',
							'target_id'     => $source_id,
							'relation_type' => 'published_from',
						),
					);
					if ( $options['include_references'] ) {
						$source_refs = $this->repository->references( $source_id );
						if ( NoteRepository::query_failed() ) {
							DatabaseContext::rollback();
							return NoteRepository::storage_error();
						}
						foreach ( $source_refs as $ref ) {
							if ( 'related' === $ref['relation_type'] && null !== $this->policy->target_summary( $ref['target_type'], (int) $ref['target_id'], $actor ) ) {
										$refs[] = array(
											'target_type' => $ref['target_type'],
											'target_id'   => (int) $ref['target_id'],
											'relation_type' => 'related',
										);
							}
						}
					}
					$note = array(
						'scope'         => 'board',
						'board_name'    => $board,
						'owner_user_id' => null,
						'title'         => $locked['title'],
						'content'       => $locked['content'],
						'content_text'  => $locked['content_text'],
						'instructions'  => $options['include_instructions'] ? $locked['instructions'] : '',
						'category_id'   => null === $category ? null : (int) $category,
						'capture_id'    => $capture,
						'capture_hash'  => $digest,
					);
					$id   = $this->repository->create_bundle( $note, $sources, $refs, $actor, $origin, 'published', $asset_rows );
					if ( is_wp_error( $id ) ) {
							DatabaseContext::rollback();
							$race = $this->repository->find_capture( $actor, $capture );
							return null === $race ? $id : $this->replay( $source, $race, $digest, $actor );
					}
					if ( ! DatabaseContext::commit() ) {
						DatabaseContext::rollback();
						return NoteRepository::storage_error();
					}
					$result = $this->reader->get_note( $id, $actor );
					return is_wp_error( $result ) ? $result : $result + array( 'replayed' => false );
				} catch ( Throwable $exception ) {
					DatabaseContext::rollback();
					return NoteRepository::storage_error();
				}
			}
		);
	}

	/**
	 * Replay.
	 *
	 * @param array  $source Source.
	 * @param array  $destination Destination.
	 * @param string $digest Digest.
	 * @param int    $actor Actor.
	 * @return array|WP_Error Result.
	 */
	private function replay( array $source, array $destination, string $digest, int $actor ): array|WP_Error {
		if ( ! $this->policy->can_read_note( $source, $actor ) || ! $this->policy->can_read_note( $destination, $actor ) || ! $this->policy->can_write_note( $destination, $actor ) ) {
			return NoteAccessPolicy::auth_error( $actor );
		}
		if ( ! hash_equals( $destination['capture_hash'], $digest ) ) {
			return new WP_Error( 'pandatask_note_capture_conflict', __( 'This capture key was used with different input.', 'pandatask' ), array( 'status' => 409 ) );
		}
		$result = $this->reader->get_note( (int) $destination['id'], $actor );
		return is_wp_error( $result ) ? $result : $result + array( 'replayed' => true );
	}
}
