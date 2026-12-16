<?php
/**
 * Authorization and durable capture orchestration for private note images.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Note;

use Pandatask\Application\Security\NoteAccessPolicy;
use Pandatask\Domain\Note\NoteInput;
use Pandatask\Infrastructure\Media\NoteAssetStorage;
use Pandatask\Infrastructure\Persistence\NoteAssetRepository;
use Pandatask\Infrastructure\Persistence\NoteRepository;
use WP_Error;

/** Joins asset metadata to note revisions and guards every read. */
final class NoteAssetService {
	/**
	 * Construct service dependencies.
	 *
	 * @param ?NoteRepository      $notes Note rows.
	 * @param ?NoteAssetRepository $assets Asset rows.
	 * @param ?NoteAssetStorage    $storage Protected bytes.
	 * @param ?NoteAccessPolicy    $policy Current access policy.
	 * @param ?NoteWriter          $writer Transactional note writer.
	 * @param ?NoteReader          $reader Permission-filtered note reader.
	 */
	public function __construct(
		private ?NoteRepository $notes = null,
		private ?NoteAssetRepository $assets = null,
		private ?NoteAssetStorage $storage = null,
		private ?NoteAccessPolicy $policy = null,
		private ?NoteWriter $writer = null,
		private ?NoteReader $reader = null
	) {
		$this->notes   = $notes ?? new NoteRepository();
		$this->assets  = $assets ?? new NoteAssetRepository();
		$this->storage = $storage ?? new NoteAssetStorage();
		$this->policy  = $policy ?? new NoteAccessPolicy( $this->notes );
		$this->reader  = $reader ?? new NoteReader( $this->notes, $this->policy );
		$this->writer  = $writer ?? new NoteWriter( $this->notes, $this->policy, $this->reader );
	}

	/**
	 * Add or replay an immutable image capture.
	 *
	 * @param int   $note_id Owning note.
	 * @param array $input Upload request.
	 * @param int   $actor Authenticated user.
	 * @return array|WP_Error Persisted receipt.
	 */
	public function add( int $note_id, array $input, int $actor ): array|WP_Error {
		$permission = $this->authorized( $note_id, $actor, true );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		if ( array_diff( array_keys( $input ), array( 'expected_version', 'asset_capture_id', 'content_base64', 'filename', 'alt', 'kind', 'origin' ) ) ) {
			return self::invalid();
		}
		$version = self::version( $input );
		$key     = $input['asset_capture_id'] ?? null;
		$origin  = self::origin( $input );
		if ( is_wp_error( $version ) || ! is_string( $key ) || ! preg_match( '/^[A-Za-z0-9._:-]{8,128}$/D', $key ) || is_wp_error( $origin ) ) {
			return self::invalid();
		}
		$encoded = $input['content_base64'] ?? null;
		if ( ! is_string( $encoded ) || 0 === strlen( $encoded ) ) {
			return self::invalid();
		}
		if ( strlen( $encoded ) > 6990508 ) {
			return new WP_Error( 'pandatask_note_asset_too_large', __( 'Note image request failed.', 'pandatask' ), array( 'status' => 413 ) );
		}
		if ( ! preg_match( '/^[A-Za-z0-9+\/]*={0,2}$/D', $encoded ) ) {
			return self::invalid();
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- This is the contract's bounded binary transport, never evaluated.
		$bytes = base64_decode( $encoded, true );
		if ( false === $bytes ) {
			return self::invalid();
		}
		if ( strlen( $bytes ) > NoteAssetStorage::MAX_BYTES ) {
			return new WP_Error( 'pandatask_note_asset_too_large', __( 'Note image request failed.', 'pandatask' ), array( 'status' => 413 ) );
		}
		$filename = $input['filename'] ?? '';
		$alt      = $input['alt'] ?? '';
		$kind     = $input['kind'] ?? 'image';
		if ( ! is_string( $filename ) || ! is_string( $alt ) || ! is_string( $kind ) || ! in_array( $kind, array( 'image', 'screenshot' ), true ) ) {
			return self::invalid();
		}
		$metadata = $this->storage->validate_blob( $bytes, $filename, $alt, $kind );
		if ( is_wp_error( $metadata ) ) {
			return $metadata;
		}
		$digest = hash( 'sha256', wp_json_encode( array( $metadata['kind'], $metadata['filename'], $metadata['alt'], $metadata['mime_type'], $metadata['bytes'], $metadata['width'], $metadata['height'], $metadata['content_hash'], $origin ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		return $this->writer->with_graph_locks(
			function () use ( $note_id, $key, $digest, $metadata, $bytes, $origin, $version, $actor ): array|WP_Error {
				global $wpdb;
				$existing = $this->assets->find_capture( $note_id, $key );
				if ( '' !== $wpdb->last_error ) {
					return NoteRepository::storage_error();
				}
				if ( null !== $existing ) {
					return $this->replay( $note_id, $actor, $existing, $digest );
				}
				$stored = $this->storage->write( $bytes, $metadata['mime_type'] );
				if ( is_wp_error( $stored ) ) {
					return $stored;
				}
				$inserted_id = 0;
				$change      = $this->writer->change(
					$note_id,
					$version,
					$actor,
					$origin,
					'asset_added',
					// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Callback signature belongs to NoteWriter; it holds the locked note transaction.
					function ( NoteRepository $repo, array $locked ) use ( $note_id, $key, $digest, $metadata, $stored, $actor, &$inserted_id ): array|WP_Error {
						global $wpdb;
						$current = $this->assets->list_for_note( $note_id );
						if ( '' !== $wpdb->last_error ) {
							return NoteRepository::storage_error();
						}
						if ( count( $current ) >= 20 ) {
							return self::invalid();
						}
						$inserted = $this->assets->insert_asset(
							$note_id,
							$metadata + array(
								'capture_id'   => $key,
								'capture_hash' => $digest,
								'storage_key'  => $stored['storage_key'],
							),
							$actor
						);
						if ( is_wp_error( $inserted ) ) {
							return $inserted;
						}
						$inserted_id = $inserted;
						return $this->assets->link( $note_id, $inserted ) ? array(
							'fields'  => array(),
							'changed' => true,
						) : NoteRepository::storage_error();
					}
				);
				if ( is_wp_error( $change ) ) {
					return $this->recover_failed_add( $note_id, $key, $digest, $actor, $stored['storage_key'], $change );
				}
				$asset = $this->assets->find_for_note( $note_id, $inserted_id );
				return null === $asset ? NoteRepository::storage_error() : array(
					'note'     => $change['note'],
					'asset'    => NoteAssetProjection::project( array( $asset ), $note_id )[0],
					'replayed' => false,
				);
			}
		);
	}

	/**
	 * Read an owned image, including detached history when authorized.
	 *
	 * @param int   $note_id Owning note.
	 * @param int   $asset_id Asset ID.
	 * @param array $filters Include-content filter.
	 * @param int   $actor Authenticated user.
	 * @return array|WP_Error Asset DTO and optional bytes.
	 */
	public function get( int $note_id, int $asset_id, array $filters, int $actor ): array|WP_Error {
		$permission = $this->authorized( $note_id, $actor, false );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		if ( array_diff( array_keys( $filters ), array( 'include_content' ) ) ) {
			return self::invalid();
		}
		$include = $filters['include_content'] ?? false;
		if ( ! is_bool( $include ) && ! in_array( $include, array( 'true', 'false' ), true ) ) {
			return self::invalid();
		}
		$asset = $this->assets->find_for_note( $note_id, $asset_id );
		if ( null === $asset ) {
			return self::not_found();
		}
		$projected = NoteAssetProjection::project( array( $asset ), $note_id )[0];
		if ( true === $include || 'true' === $include ) {
			$limit = 'audio' === $asset['kind'] ? 1048576 : NoteAssetStorage::MAX_BYTES;
			if ( (int) $asset['bytes'] > $limit ) {
				return new WP_Error( 'pandatask_note_asset_too_large', __( 'Note asset request failed.', 'pandatask' ), array( 'status' => 413 ) );
			}
			$bytes = $this->storage->read( $asset['storage_key'], $limit );
			if ( is_wp_error( $bytes ) ) {
				return $bytes;
			}
			return array(
				'asset'          => $projected,
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Explicit binary retrieval is the API contract.
				'content_base64' => base64_encode( $bytes ),
			);
		}
		return array( 'asset' => $projected );
	}

	/**
	 * Open original delivery after checking current note authorization.
	 *
	 * @param int    $note_id Owning note.
	 * @param int    $asset_id Asset identity, including detached history.
	 * @param int    $actor Current authenticated actor.
	 * @param string $range Optional single byte Range header.
	 * @return array|WP_Error Stream, transport metadata and current public asset.
	 */
	public function content( int $note_id, int $asset_id, int $actor, string $range = '' ): array|WP_Error {
		$permission = $this->authorized( $note_id, $actor, false );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		$asset = $this->assets->find_for_note( $note_id, $asset_id );
		if ( null === $asset ) {
			return self::not_found();
		}
		$stream = $this->storage->open_stream( $asset['storage_key'] );
		if ( is_wp_error( $stream ) ) {
			return $stream;
		}
		$selected = $stream->select_range( $range );
		if ( is_wp_error( $selected ) ) {
			return $selected;
		}
		return array(
			'stream'  => $stream,
			'asset'   => NoteAssetProjection::project( array( $asset ), $note_id )[0],
			'status'  => $stream->status(),
			'headers' => $stream->headers(),
		);
	}

	/**
	 * Update revisioned alternative text on one current note-asset link.
	 *
	 * @param int   $note_id Owning note.
	 * @param int   $asset_id Asset identity.
	 * @param array $input Expected version, alt text and origin.
	 * @param int   $actor Authenticated user.
	 * @return array|WP_Error Updated note and effective asset metadata.
	 */
	public function update_metadata( int $note_id, int $asset_id, array $input, int $actor ): array|WP_Error {
		$permission = $this->authorized( $note_id, $actor, true );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		if ( array_diff( array_keys( $input ), array( 'expected_version', 'alt', 'origin' ) ) || ! array_key_exists( 'alt', $input ) ) {
			return self::invalid();
		}
		$version = self::version( $input );
		$origin  = self::origin( $input );
		$alt     = $input['alt'];
		if ( is_wp_error( $version ) || is_wp_error( $origin ) || ! is_string( $alt ) || ! self::valid_alt( $alt ) ) {
			return self::invalid();
		}
		$change = $this->writer->change(
			$note_id,
			$version,
			$actor,
			$origin,
			'asset_metadata_updated',
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Callback signature belongs to NoteWriter; it holds the locked note transaction.
			function ( NoteRepository $repo, array $locked ) use ( $note_id, $asset_id, $alt ): array|WP_Error {
				global $wpdb;
				$current = null;
				foreach ( $this->assets->list_for_note( $note_id ) as $row ) {
					if ( (int) $row['id'] === $asset_id ) {
						$current = $row;
						break;
					}
				}
				if ( '' !== $wpdb->last_error ) {
					return NoteRepository::storage_error();
				}
				if ( null === $current ) {
					return self::not_found();
				}
				if ( 'audio' === $current['kind'] ) {
					return self::invalid();
				}
				if ( $current['alt'] === $alt ) {
					return array(
						'fields'  => array(),
						'changed' => false,
					);
				}
				return $this->assets->update_alt_override( $note_id, $asset_id, $alt ) ? array(
					'fields'  => array(),
					'changed' => true,
				) : NoteRepository::storage_error();
			}
		);
		if ( is_wp_error( $change ) ) {
			return $change;
		}
		$asset = null;
		foreach ( (array) ( $change['note']['assets'] ?? array() ) as $row ) {
			if ( (int) ( $row['id'] ?? 0 ) === $asset_id ) {
				$asset = $row;
				break;
			}
		}
		return null === $asset ? NoteRepository::storage_error() : array(
			'note'  => $change['note'],
			'asset' => NoteAssetProjection::project( array( $asset ), $note_id )[0],
		);
	}

	/**
	 * Detach current image link without deleting historic bytes.
	 *
	 * @param int   $note_id Owning note.
	 * @param int   $asset_id Asset ID.
	 * @param array $input Version and origin.
	 * @param int   $actor Authenticated user.
	 * @return array|WP_Error Updated note.
	 */
	public function remove( int $note_id, int $asset_id, array $input, int $actor ): array|WP_Error {
		$permission = $this->authorized( $note_id, $actor, true );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		if ( array_diff( array_keys( $input ), array( 'expected_version', 'origin' ) ) ) {
			return self::invalid();
		}
		$version = self::version( $input );
		$origin  = self::origin( $input );
		if ( is_wp_error( $version ) || is_wp_error( $origin ) ) {
			return self::invalid();
		}
		if ( null === $this->assets->find_for_note( $note_id, $asset_id ) ) {
			return self::not_found();
		}
		return $this->writer->change(
			$note_id,
			$version,
			$actor,
			$origin,
			'asset_removed',
			// phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Callback signature belongs to NoteWriter; it holds the locked note transaction.
			function ( NoteRepository $repo, array $locked ) use ( $note_id, $asset_id ): array|WP_Error {
				global $wpdb;
				$current_rows = $this->assets->list_for_note( $note_id );
				if ( '' !== $wpdb->last_error ) {
					return NoteRepository::storage_error();
				}
				$current = array_column( $current_rows, 'id' );
				if ( ! in_array( $asset_id, $current, true ) ) {
					return array(
						'fields'  => array(),
						'changed' => false,
					);
				}
				return $this->assets->unlink( $note_id, $asset_id ) ? array(
					'fields'  => array(),
					'changed' => true,
				) : NoteRepository::storage_error();
			}
		);
	}

	/**
	 * Safe DTO; caller authorizes before invoking this projector.
	 *
	 * @param array $rows Asset rows.
	 * @param int   $note_id Owning note.
	 * @return array Public asset metadata.
	 */
	public static function project_assets( array $rows, int $note_id ): array {
		return NoteAssetProjection::project( $rows, $note_id );
	}

	/**
	 * Recheck current write access before returning an unchanged capture.
	 *
	 * @param int    $note_id Owning note.
	 * @param int    $actor Authenticated user.
	 * @param array  $asset Saved row.
	 * @param string $digest Proposed normalized request hash.
	 * @return array|WP_Error Saved receipt.
	 */
	private function replay( int $note_id, int $actor, array $asset, string $digest ): array|WP_Error {
		global $wpdb;
		$permission = $this->authorized( $note_id, $actor, true );
		if ( is_wp_error( $permission ) ) {
			return $permission;
		}
		if ( ! hash_equals( $asset['capture_hash'], $digest ) ) {
			return new WP_Error( 'pandatask_note_asset_conflict', __( 'Note image request failed.', 'pandatask' ), array( 'status' => 409 ) );
		}
		$current = $this->assets->find_for_note( $note_id, (int) $asset['id'] );
		if ( '' !== $wpdb->last_error ) {
			return NoteRepository::storage_error();
		}
		if ( null === $current ) {
			return self::not_found();
		}
		$read = $this->reader->get_note( $note_id, $actor );
		return is_wp_error( $read ) ? $read : array(
			'note'     => $read['note'],
			'asset'    => NoteAssetProjection::project( array( $current ), $note_id )[0],
			'replayed' => true,
		);
	}

	/**
	 * Resolve an uncertain write before deleting this request's new blob.
	 *
	 * @param int      $note_id Owning note.
	 * @param string   $key Capture key.
	 * @param string   $digest Normalized request hash.
	 * @param int      $actor Authenticated user.
	 * @param string   $storage_key Newly created storage key.
	 * @param WP_Error $failure Write or postcommit read error.
	 * @return array|WP_Error Safe replay or original failure.
	 */
	private function recover_failed_add( int $note_id, string $key, string $digest, int $actor, string $storage_key, WP_Error $failure ): array|WP_Error {
		global $wpdb;
		$saved = $this->assets->find_capture( $note_id, $key );
		if ( '' !== $wpdb->last_error ) {
			return $failure;
		}
		if ( null === $saved || ! hash_equals( $storage_key, (string) $saved['storage_key'] ) ) {
			$this->storage->discard_created( $storage_key );
		}
		return null === $saved ? $failure : $this->replay( $note_id, $actor, $saved, $digest );
	}

	/**
	 * Resolve current note policy before any image lookup or processing.
	 *
	 * @param int  $note_id Owning note.
	 * @param int  $actor Authenticated user.
	 * @param bool $write Require write access.
	 * @return array|WP_Error Note row or error.
	 */
	private function authorized( int $note_id, int $actor, bool $write ): array|WP_Error {
		if ( $actor <= 0 ) {
			return NoteAccessPolicy::auth_error( $actor );
		}
		$note = $this->notes->find_note( $note_id );
		if ( null === $note ) {
			return NoteAccessPolicy::not_found();
		}
		if ( ! ( $write ? $this->policy->can_write_note( $note, $actor ) : $this->policy->can_read_note( $note, $actor ) ) ) {
			return NoteAccessPolicy::auth_error( $actor );
		}
		return $note;
	}

	/**
	 * Parse positive expected version.
	 *
	 * @param array $input Request.
	 * @return int|WP_Error Version or error.
	 */
	private static function version( array $input ): int|WP_Error {
		$value = $input['expected_version'] ?? null;
		return NoteInput::positive_id( $value ) ? (int) $value : self::invalid();
	}

	/**
	 * Parse permitted origin.
	 *
	 * @param array $input Request.
	 * @return string|WP_Error Origin or error.
	 */
	private static function origin( array $input ): string|WP_Error {
		$origin = $input['origin'] ?? 'user';
		return is_string( $origin ) && in_array( $origin, array( 'user', 'agent', 'import' ), true ) ? $origin : self::invalid();
	}

	/**
	 * Validate plain-text alternative text.
	 *
	 * @param string $alt Alternative text.
	 * @return bool Whether the text is valid UTF-8 and within the 1000-character limit.
	 */
	private static function valid_alt( string $alt ): bool {
		if ( 1 !== preg_match( '//u', $alt ) ) {
			return false;
		}
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $alt, 'UTF-8' ) : (int) preg_match_all( '/./us', $alt );
		return $length <= 1000;
	}

	/**
	 * Generic invalid-input error.
	 *
	 * @return WP_Error Error.
	 */
	private static function invalid(): WP_Error {
		return new WP_Error( 'pandatask_note_asset_invalid', __( 'Invalid note image request.', 'pandatask' ), array( 'status' => 400 ) );
	}

	/**
	 * Generic missing-asset error.
	 *
	 * @return WP_Error Error.
	 */
	private static function not_found(): WP_Error {
		return new WP_Error( 'pandatask_note_asset_not_found', __( 'Note image not found.', 'pandatask' ), array( 'status' => 404 ) );
	}
}
