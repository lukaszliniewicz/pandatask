<?php
/**
 * Private immutable note image bytes.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Media;

use WP_Error;
use Pandatask\Infrastructure\Persistence\DatabaseContext;

require_once __DIR__ . '/ProtectedStorage.php';

/** Restricts original image bytes to a private canonical directory. */
final class NoteAssetStorage {
	public const MAX_BYTES   = 5242880;
	private const EXTENSIONS = array(
		'image/png'  => 'png',
		'image/jpeg' => 'jpg',
		'image/webp' => 'webp',
		'audio/wav'  => 'wav',
	);

	/**
	 * Validate bytes before any filesystem or database write.
	 *
	 * @param string $bytes Original image bytes.
	 * @param string $filename Supplied filename.
	 * @param string $alt Alternative text.
	 * @param string $kind Image or screenshot.
	 * @return array|WP_Error Validated metadata.
	 */
	public function validate_blob( string $bytes, string $filename = '', string $alt = '', string $kind = 'image' ): array|WP_Error {
		if ( 'audio' === $kind ) {
			return $this->validate_audio_blob( $bytes, $filename, $alt );
		}
		$size = strlen( $bytes );
		if ( $size > self::MAX_BYTES ) {
			return self::error( 'pandatask_note_asset_too_large', 413 );
		}
		if ( 0 === $size || ! in_array( $kind, array( 'image', 'screenshot' ), true ) || ! preg_match( '//u', $alt ) || ( function_exists( 'mb_strlen' ) ? mb_strlen( $alt, 'UTF-8' ) : count( preg_split( '//u', $alt, -1, PREG_SPLIT_NO_EMPTY ) ) ) > 1000 ) {
			return self::error( 'pandatask_note_asset_invalid', 400 );
		}
		$info = getimagesizefromstring( $bytes );
		$mime = is_array( $info ) ? $info['mime'] : '';
		if ( ! isset( self::EXTENSIONS[ $mime ] ) || (int) $info[0] <= 0 || (int) $info[1] <= 0 || (int) $info[0] > 8192 || (int) $info[1] > 8192 || (int) $info[0] * (int) $info[1] > 32000000 ) {
			return self::error( 'pandatask_note_asset_invalid', 400 );
		}
		$extension = self::EXTENSIONS[ $mime ];
		$basename  = str_replace( '\\', '/', $filename );
		$basename  = basename( $basename );
		$basename  = '' === $basename ? '' : sanitize_file_name( $basename );
		$stem      = pathinfo( $basename, PATHINFO_FILENAME );
		$stem      = '' === $stem ? 'image' : $stem;
		$stem      = substr( $stem, 0, 250 - strlen( $extension ) );
		return array(
			'kind'         => $kind,
			'filename'     => $stem . '.' . $extension,
			'alt'          => $alt,
			'mime_type'    => $mime,
			'bytes'        => $size,
			'width'        => (int) $info[0],
			'height'       => (int) $info[1],
			'content_hash' => hash( 'sha256', $bytes ),
			'duration_ms'  => null,
			'sample_rate'  => null,
			'channels'     => null,
			'description'  => null,
		);
	}

	/**
	 * Write with x mode; caller discards this request's new key on rollback.
	 *
	 * @param string $bytes Original image bytes.
	 * @param string $mime_type Detected MIME type.
	 * @return array|WP_Error Storage receipt.
	 */
	public function write( string $bytes, string $mime_type ): array|WP_Error {
		if ( ! isset( self::EXTENSIONS[ $mime_type ] ) ) {
			return self::error( 'pandatask_note_asset_invalid', 400 );
		}
		if ( 'audio/wav' === $mime_type ) {
			$metadata = $this->validate_blob( $bytes, '', '', 'audio' );
			if ( is_wp_error( $metadata ) ) {
				return $metadata;
			}
		} else {
			// The legacy image writer accepts bytes already checked by validate_blob.
			// Retain that internal interface; staging publication validates directly.
			if ( strlen( $bytes ) > self::MAX_BYTES ) {
				return self::error( 'pandatask_note_asset_invalid', 400 );
			}
			$metadata = array(
				'mime_type'    => $mime_type,
				'bytes'        => strlen( $bytes ),
				'content_hash' => hash( 'sha256', $bytes ),
			);
		}
		$handle = tmpfile();
		if ( false === $handle ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Process-owned disk-backed temporary original.
		$written = fwrite( $handle, $bytes );
		$result  = strlen( $bytes ) === $written ? $this->publish_handle( $handle, $metadata, null ) : self::error( 'pandatask_note_asset_storage', 500 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing deletes this process-owned temporary original.
		fclose( $handle );
		return $result;
	}

	/**
	 * Read only a key under the current protected root.
	 *
	 * @param string   $storage_key Opaque file key.
	 * @param int|null $max_bytes Optional inline transport bound.
	 * @return string|WP_Error Original bytes.
	 */
	public function read( string $storage_key, ?int $max_bytes = null ): string|WP_Error {
		$path = $this->path( $storage_key );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$limit = str_ends_with( $storage_key, '.wav' ) ? NoteAudioMetadata::MAX_BYTES : self::MAX_BYTES;
		$size  = is_file( $path ) ? filesize( $path ) : false;
		if ( is_link( $path ) || false === $size || ! is_readable( $path ) || realpath( $path ) !== $path || $size > $limit ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		if ( null !== $max_bytes ) {
			$limit = min( $limit, $max_bytes );
			if ( $size > $limit ) {
				return self::error( 'pandatask_note_asset_too_large', 413 );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Explicit inline retrieval is limited before and during reading; content routes use bounded streams instead.
		$bytes = file_get_contents( $path, false, null, 0, $limit + 1 );
		if ( false === $bytes || strlen( $bytes ) !== $size ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		return $bytes;
	}

	/**
	 * Create the per-site private staging directory used only by ingestion.
	 *
	 * @return string|WP_Error Internal canonical directory; never a REST value.
	 */
	public function staging_root(): string|WP_Error {
		$notes = $this->directory( true );
		if ( is_wp_error( $notes ) ) {
			return $notes;
		}
		$root = dirname( $notes ) . '/capture-staging';
		if ( is_link( $root ) ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Protected staging parent must be a real private directory.
		if ( ! is_dir( $root ) && ! mkdir( $root, 0750 ) && ! is_dir( $root ) ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		if ( realpath( $root ) !== $root || ! is_dir( $root ) || $this->is_public( $root ) ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		$directory = $root . '/' . self::storage_namespace();
		if ( is_link( $directory ) ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Per-site server-owned private staging.
		if ( ! is_dir( $directory ) && ! mkdir( $directory, 0750 ) && ! is_dir( $directory ) ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Explicit private directory modes are checked before publication.
		return realpath( $directory ) === $directory && is_dir( $directory ) && chmod( $root, 0750 ) && chmod( $directory, 0750 ) ? $directory : self::error( 'pandatask_note_asset_storage', 500 );
	}

	/**
	 * Reserve an opaque current-namespace identity without publishing bytes.
	 *
	 * @param string $mime_type Validated media MIME.
	 * @return string|WP_Error New key, without a filesystem write.
	 */
	public function allocate_key( string $mime_type ): string|WP_Error {
		return isset( self::EXTENSIONS[ $mime_type ] ) ? self::storage_namespace() . '/' . bin2hex( random_bytes( 24 ) ) . '.' . self::EXTENSIONS[ $mime_type ] : self::error( 'pandatask_note_asset_invalid', 400 );
	}

	/**
	 * Validate a server-owned staging original without loading long audio.
	 *
	 * @param string $path Internal staging file, never a request-supplied path.
	 * @param string $filename Display filename.
	 * @param string $alt Image alternative text, or audio description.
	 * @param string $kind Image, screenshot or audio.
	 * @return array|WP_Error Derived metadata.
	 */
	public function validate_file( string $path, string $filename = '', string $alt = '', string $kind = 'image' ): array|WP_Error {
		$handle = $this->open_staging( $path );
		if ( is_wp_error( $handle ) ) {
			return $handle;
		}
		$result = $this->inspect_handle( $handle, $filename, $alt, $kind );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close our private staging read handle.
		fclose( $handle );
		return $result;
	}

	/**
	 * Publish validated staging bytes under a durable journal's reserved key.
	 *
	 * @param string      $path Internal protected staging original.
	 * @param string      $mime_type Expected derived MIME.
	 * @param string|null $storage_key Previously journaled current-namespace key.
	 * @return array|WP_Error Immutable publication receipt.
	 */
	public function write_file( string $path, string $mime_type, ?string $storage_key = null ): array|WP_Error {
		$handle = $this->open_staging( $path );
		if ( is_wp_error( $handle ) ) {
			return $handle;
		}
		$metadata = $this->inspect_handle( $handle, '', '', 'audio/wav' === $mime_type ? 'audio' : 'image' );
		$result   = is_wp_error( $metadata ) ? $metadata : ( $metadata['mime_type'] === $mime_type ? $this->publish_handle( $handle, $metadata, $storage_key ) : self::error( 'pandatask_note_asset_invalid', 400 ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close only our own staging read handle.
		fclose( $handle );
		return $result;
	}

	/**
	 * Open bounded original delivery after the service checks current policy.
	 *
	 * @param string $storage_key Opaque managed key.
	 * @return NoteAssetStream|WP_Error Owned bounded stream.
	 */
	public function open_stream( string $storage_key ): NoteAssetStream|WP_Error {
		$path = $this->path( $storage_key );
		if ( is_wp_error( $path ) ) {
			return $path;
		}
		$limit = str_ends_with( $storage_key, '.wav' ) ? NoteAudioMetadata::MAX_BYTES : self::MAX_BYTES;
		if ( is_link( $path ) || ! is_file( $path ) || realpath( $path ) !== $path ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Canonical opaque private key, current access already checked by the service.
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		$stat = fstat( $handle );
		if ( false === $stat || $stat['size'] <= 0 || $stat['size'] > $limit || 0100000 !== ( $stat['mode'] & 0170000 ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Failed private read validation; release our handle.
			fclose( $handle );
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		return new NoteAssetStream( $handle, $stat['size'] );
	}

	/**
	 * Reject external paths, symlink components and nonregular staging input.
	 *
	 * @param string $path Internal staging original.
	 * @return resource|WP_Error Open read handle.
	 */
	private function open_staging( string $path ) {
		$root = $this->staging_root();
		if ( is_wp_error( $root ) ) {
			return $root;
		}
		if ( ! str_starts_with( $path, $root . '/' ) || realpath( $path ) !== $path || is_link( $path ) || ! is_file( $path ) ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		$part = dirname( $path );
		while ( $part !== $root ) {
			if ( is_link( $part ) || dirname( $part ) === $part ) {
				return self::error( 'pandatask_note_asset_storage', 500 );
			}
			$part = dirname( $part );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Server-owned canonical staging original, no request path authority.
		$handle = fopen( $path, 'rb' );
		return false === $handle ? self::error( 'pandatask_note_asset_storage', 500 ) : $handle;
	}

	/**
	 * Derive metadata and digest from the same open original.
	 *
	 * @param resource $handle Private seekable input.
	 * @param string   $filename Display name.
	 * @param string   $alt Alternative text or audio description.
	 * @param string   $kind Asset kind.
	 * @return array|WP_Error Validated immutable metadata.
	 */
	private function inspect_handle( $handle, string $filename, string $alt, string $kind ): array|WP_Error {
		$stat = fstat( $handle );
		if ( false === $stat || 0100000 !== ( $stat['mode'] & 0170000 ) || ! preg_match( '//u', $alt ) || ( function_exists( 'mb_strlen' ) ? mb_strlen( $alt, 'UTF-8' ) : (int) preg_match_all( '/./us', $alt ) ) > 1000 ) {
			return self::error( 'pandatask_note_asset_invalid', 400 );
		}
		if ( 'audio' !== $kind ) {
			if ( $stat['size'] > self::MAX_BYTES ) {
				return self::error( 'pandatask_note_asset_too_large', 413 );
			}
			rewind( $handle );
			$bytes = stream_get_contents( $handle, self::MAX_BYTES + 1 );
			return false === $bytes ? self::error( 'pandatask_note_asset_storage', 500 ) : $this->validate_blob( $bytes, $filename, $alt, $kind );
		}
		$metadata = NoteAudioMetadata::inspect( $handle, $stat['size'] );
		if ( is_wp_error( $metadata ) ) {
			return $metadata;
		}
		rewind( $handle );
		$hash = hash_init( 'sha256' );
		if ( hash_update_stream( $hash, $handle ) !== $stat['size'] ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		$stem = pathinfo( sanitize_file_name( basename( str_replace( '\\', '/', $filename ) ) ), PATHINFO_FILENAME );
		return $metadata + array(
			'kind'         => 'audio',
			'filename'     => substr( '' === $stem ? 'audio' : $stem, 0, 247 ) . '.wav',
			'alt'          => '',
			'description'  => $alt,
			'content_hash' => hash_final( $hash ),
		);
	}

	/**
	 * Inspect blob audio via a disk-backed temporary stream.
	 *
	 * @param string $bytes Original audio.
	 * @param string $filename Display name.
	 * @param string $description Audio description.
	 * @return array|WP_Error Immutable metadata.
	 */
	private function validate_audio_blob( string $bytes, string $filename, string $description ): array|WP_Error {
		if ( strlen( $bytes ) > NoteAudioMetadata::MAX_BYTES ) {
			return self::error( 'pandatask_note_asset_too_large', 413 );
		}
		$handle = tmpfile();
		if ( false === $handle ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Disk-backed temporary original, inspected without a second in-memory copy.
		$written = fwrite( $handle, $bytes );
		$result  = strlen( $bytes ) === $written ? $this->inspect_handle( $handle, $filename, $description, 'audio' ) : self::error( 'pandatask_note_asset_storage', 500 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Closing deletes this process-owned temporary file.
		fclose( $handle );
		return $result;
	}

	/**
	 * Copy in bounded blocks; never replace an existing publication.
	 *
	 * @param resource    $source Validated original handle.
	 * @param array       $metadata Derived original metadata.
	 * @param string|null $reserved Durable journal identity.
	 * @return array|WP_Error Publication receipt.
	 */
	private function publish_handle( $source, array $metadata, ?string $reserved ): array|WP_Error {
		$key = $reserved ?? $this->allocate_key( $metadata['mime_type'] );
		if ( is_wp_error( $key ) ) {
			return $key;
		}
		$extension = self::EXTENSIONS[ $metadata['mime_type'] ];
		if ( ! preg_match( '/^' . self::storage_namespace() . '\/[a-f0-9]{48}\.' . $extension . '$/D', $key ) ) {
			return self::error( 'pandatask_note_asset_invalid', 400 );
		}
		$notes = $this->directory( true );
		$dir   = is_wp_error( $notes ) ? $notes : $this->namespace_directory( $notes, self::storage_namespace(), true );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$path    = $dir . '/' . basename( $key );
		$receipt = array(
			'storage_key'  => $key,
			'content_hash' => $metadata['content_hash'],
			'bytes'        => $metadata['bytes'],
		);
		$pending = $path . '.pending';
		if ( is_link( $path ) ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		if ( file_exists( $path ) ) {
			return $this->finish_publication( $path, $pending, $dir, $notes, $metadata ) ? $receipt : self::error( 'pandatask_note_asset_storage', 500 );
		}
		// Reserved-key callers hold graph locks; random legacy keys are unique.
		// A previous process may have died before publishing its complete original.
		$removed = $this->remove_pending( $pending, true );
		if ( is_wp_error( $removed ) ) {
			return $removed;
		}
		if ( ! $this->copy_pending( $source, $pending, $metadata ) ) {
			$this->remove_pending( $pending, true );
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A racing existing destination is checked for exact original identity; failure never replaces it.
		$linked = @link( $pending, $path );
		if ( ! $linked && ! $this->matches_original( $path, $metadata ) ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		return $this->finish_publication( $path, $pending, $dir, $notes, $metadata ) ? $receipt : self::error( 'pandatask_note_asset_storage', 500 );
	}

	/**
	 * Copy and sync a complete original before its final name can exist.
	 *
	 * @param resource $source Validated original handle.
	 * @param string   $pending Server-owned deterministic pending path.
	 * @param array    $metadata Exact original identity.
	 * @return bool Whether the private pending file is complete and durable.
	 */
	private function copy_pending( $source, string $pending, array $metadata ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exclusive private staging; only link publishes the complete file.
		$destination = fopen( $pending, 'xb' );
		if ( false === $destination ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Pending bytes remain owner-only until the complete original is verified.
		$success = chmod( $pending, 0600 ) && rewind( $source );
		$hash    = hash_init( 'sha256' );
		$total   = 0;
		while ( $success && $total < $metadata['bytes'] ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bounded original copy; incomplete reads never publish the final name.
			$block = fread( $source, min( 65536, $metadata['bytes'] - $total ) );
			if ( false === $block || '' === $block ) {
				$success = false;
				break;
			}
			hash_update( $hash, $block );
			$offset       = 0;
			$block_length = strlen( $block );
			while ( $offset < $block_length ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Checked bounded writes to owner-only pending original.
				$written = fwrite( $destination, substr( $block, $offset ) );
				if ( false === $written || 0 === $written ) {
					$success = false;
					break 2;
				}
				$offset += $written;
			}
			$total += strlen( $block );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Confirm exact original length before publication.
		$success = $success && $total === $metadata['bytes'] && hash_equals( $metadata['content_hash'], hash_final( $hash ) ) && '' === fread( $source, 1 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Restore the established protected-final mode only after copying has completed.
		$success = $success && chmod( $pending, 0640 );
		$success = fflush( $destination ) && $success;
		$success = fsync( $destination ) && $success;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Complete original and metadata were synced before closing.
		$success = fclose( $destination ) && $success;
		return $success && $this->matches_original( $pending, $metadata );
	}

	/**
	 * Reapply the durability barrier on initial publication and exact retries.
	 *
	 * @param string $path Final canonical path.
	 * @param string $pending Same-key pending path.
	 * @param string $dir Canonical namespace directory.
	 * @param string $notes Canonical notes directory.
	 * @param array  $metadata Exact original identity.
	 * @return bool Whether complete publication and cleanup are durable.
	 */
	private function finish_publication( string $path, string $pending, string $dir, string $notes, array $metadata ): bool {
		if ( ! $this->matches_original( $path, $metadata ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Exact replay restores the established final-file permissions before ACK.
		if ( ! chmod( $path, 0640 ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen,WordPress.PHP.NoSilencedErrors.Discouraged -- Checked final-file durability handle; native open failures must not expose private paths.
		$handle = @fopen( $path, 'r+b' );
		if ( false === $handle ) {
			return false;
		}
		$stat    = fstat( $handle );
		$success = false !== $stat && 0100000 === ( $stat['mode'] & 0170000 ) && fsync( $handle );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the final-file durability handle even after a failed file sync.
		$success = fclose( $handle ) && $success;
		if ( ! $success || ! $this->sync_directory( $dir ) || ! $this->sync_directory( dirname( $dir ) ) || ! $this->sync_directory( dirname( $notes ) ) ) {
			return false;
		}
		// The pending name may now share the final inode; do not chmod it again.
		$removed = $this->remove_pending( $pending, false );
		return ! is_wp_error( $removed ) && ( ! $removed || $this->sync_directory( $dir ) );
	}

	/**
	 * Remove only a same-key regular pending file under the validated namespace.
	 *
	 * @param string $pending Constructed private pending path.
	 * @param bool   $restrict Restore owner-only mode for an interrupted copy.
	 * @return bool|WP_Error Whether a pending name was removed, absent, or unsafe.
	 */
	private function remove_pending( string $pending, bool $restrict ): bool|WP_Error {
		clearstatcache( true, $pending );
		if ( is_link( $pending ) ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		if ( ! file_exists( $pending ) ) {
			return false;
		}
		if ( ! is_file( $pending ) || realpath( $pending ) !== $pending ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Checked owner-only mode on this key's interrupted pending copy.
		if ( $restrict && ! chmod( $pending, 0600 ) ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Canonical same-key pending file; caller holds graph locks or owns a unique random key.
		return unlink( $pending ) ? true : self::error( 'pandatask_note_asset_storage', 500 );
	}

	/**
	 * Make publication directory entries durable before a Note receipt commits.
	 *
	 * @phpstan-impure
	 *
	 * @param string $directory Canonical private directory.
	 * @return bool Whether the filesystem accepted the durability barrier.
	 */
	private function sync_directory( string $directory ): bool {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Directory fsync is required for durable private publication on the supported Linux server.
		$handle = fopen( $directory, 'r' );
		if ( false === $handle ) {
			return false;
		}
		$success = fsync( $handle );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release our directory durability handle.
		return fclose( $handle ) && $success;
	}

	/**
	 * Check an immutable publication without loading its contents.
	 *
	 * @param string $path Private canonical publication.
	 * @param array  $metadata Original identity.
	 * @return bool Whether bytes and digest match.
	 */
	private function matches_original( string $path, array $metadata ): bool {
		clearstatcache( true, $path );
		return ! is_link( $path ) && is_file( $path ) && realpath( $path ) === $path && filesize( $path ) === $metadata['bytes'] && hash_equals( $metadata['content_hash'], (string) hash_file( 'sha256', $path ) );
	}

	/**
	 * Discard only the newly created key supplied by this request's caller.
	 *
	 * @param string $storage_key Opaque new file key.
	 * @return bool|WP_Error Whether the current-namespace file was discarded, a known unowned key was retained, or input was invalid.
	 */
	public function discard_created( string $storage_key ): bool|WP_Error {
		return $this->remove_managed_pair( $storage_key );
	}

	/**
	 * Enumerate a bounded lexical page without loading image bytes.
	 *
	 * Keeps at most limit plus one names in memory even for a large directory.
	 * Pending-only files map to their canonical key, once per final/pending pair.
	 * Symlinks and names outside the opaque managed-key grammar are excluded.
	 *
	 * @param string $after Exclusive key cursor.
	 * @param int    $limit Page size, maximum 1000.
	 * @return array|WP_Error Keys and continuation cursor; never paths.
	 */
	public function managed_keys( string $after = '', int $limit = 100 ): array|WP_Error {
		$namespace = self::storage_namespace();
		if ( $limit < 1 || $limit > 1000 ) {
			return self::error( 'pandatask_note_asset_invalid', 400 );
		}
		if ( '' !== $after && ( ! preg_match( '/^([a-f0-9]{24})\\/[a-f0-9]{48}\\.(png|jpg|webp|wav)$/D', $after, $cursor ) || $namespace !== $cursor[1] ) ) {
			return self::error( 'pandatask_note_asset_invalid', 400 );
		}
		$notes = $this->directory( false );
		if ( is_wp_error( $notes ) ) {
			return $notes;
		}
		$dir = $this->namespace_directory( $notes, $namespace, false );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		if ( ! is_dir( $dir ) ) {
			return array(
				'keys'        => array(),
				'done'        => true,
				'next_cursor' => null,
			);
		}
		$keys = array();
		try {
			foreach ( new \DirectoryIterator( $dir ) as $entry ) {
				$filename  = $entry->getFilename();
				$canonical = str_ends_with( $filename, '.pending' ) ? substr( $filename, 0, -8 ) : $filename;
				$key       = $namespace . '/' . $canonical;
				if ( $entry->isLink() || ! $entry->isFile() || ! preg_match( '/^[a-f0-9]{48}\\.(png|jpg|webp|wav)$/D', $canonical ) || strcmp( $key, $after ) <= 0 || in_array( $key, $keys, true ) ) {
					continue;
				}
				$keys[] = $key;
				if ( count( $keys ) > $limit ) {
					sort( $keys, SORT_STRING );
					if ( count( $keys ) > $limit + 1 ) {
						array_pop( $keys );
					}
				}
			}
		} catch ( \UnexpectedValueException $exception ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		sort( $keys, SORT_STRING );
		$done = count( $keys ) <= $limit;
		$keys = array_slice( $keys, 0, $limit );
		return array(
			'keys'        => $keys,
			'done'        => $done,
			'next_cursor' => $done || ! $keys ? null : end( $keys ),
		);
	}

	/**
	 * Newest modification time of a managed file and its pending pair.
	 *
	 * @param string $storage_key Opaque managed key.
	 * @return int|false Unix modification time, or false when no managed file exists.
	 */
	public function managed_file_mtime( string $storage_key ): int|false {
		$path = $this->path( $storage_key );
		if ( is_wp_error( $path ) ) {
			return false;
		}
		$mtimes = array();
		foreach ( array( $path, $path . '.pending' ) as $candidate ) {
			clearstatcache( true, $candidate );
			if ( is_link( $candidate ) || ! is_file( $candidate ) ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_time_filemtime -- Canonical managed key under the private root; the time only gates scheduled orphan deletion.
			$mtime = filemtime( $candidate );
			if ( false !== $mtime ) {
				$mtimes[] = $mtime;
			}
		}
		return $mtimes ? max( $mtimes ) : false;
	}

	/**
	 * Delete only an opaque regular file under the canonical private root.
	 *
	 * The lifecycle caller must hold graph locks and freshly verify zero rows.
	 *
	 * @param string $storage_key Opaque managed key.
	 * @return bool|WP_Error Whether a file was deleted, or a safe failure.
	 */
	public function delete_managed( string $storage_key ): bool|WP_Error {
		return $this->remove_managed_pair( $storage_key );
	}

	/**
	 * Remove both names only for a current-namespace key with no references.
	 *
	 * @param string $storage_key Opaque canonical key, never a pending filename.
	 * @return bool|WP_Error Whether either managed name was removed.
	 */
	private function remove_managed_pair( string $storage_key ): bool|WP_Error {
		$path = $this->current_path_for_removal( $storage_key );
		if ( is_wp_error( $path ) || false === $path ) {
			return $path;
		}
		$pending = $path . '.pending';
		foreach ( array( $path, $pending ) as $candidate ) {
			clearstatcache( true, $candidate );
			if ( is_link( $candidate ) || ( file_exists( $candidate ) && ( ! is_file( $candidate ) || realpath( $candidate ) !== $candidate ) ) ) {
				return self::error( 'pandatask_note_asset_storage', 500 );
			}
		}
		$removed = $this->remove_pending( $pending, false );
		if ( is_wp_error( $removed ) || ! file_exists( $path ) ) {
			return $removed;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Both canonical names were checked before removal; caller owns graph locks and the reference check.
		return unlink( $path ) ? true : self::error( 'pandatask_note_asset_storage', 500 );
	}

	/**
	 * Resolve validated opaque key.
	 *
	 * @param string $key Opaque file key.
	 * @return string|WP_Error Canonical path or safe error.
	 */
	private function path( string $key ): string|WP_Error {
		if ( preg_match( '/^[a-f0-9]{64}\.(png|jpg|webp|wav)$/D', $key ) ) {
			$notes = $this->directory( false );
			return is_wp_error( $notes ) ? $notes : $notes . '/' . $key;
		}
		if ( ! preg_match( '/^([a-f0-9]{24})\/([a-f0-9]{48}\.(png|jpg|webp|wav))$/D', $key, $parts ) ) {
			return self::error( 'pandatask_note_asset_invalid', 400 );
		}
		$notes = $this->directory( false );
		if ( is_wp_error( $notes ) ) {
			return $notes;
		}
		$dir = $this->namespace_directory( $notes, $parts[1], false );
		return is_wp_error( $dir ) ? $dir : $dir . '/' . $parts[2];
	}

	/**
	 * Resolve a key only when it belongs to the current namespace.
	 *
	 * @param string $key Opaque storage key.
	 * @return string|false|WP_Error Canonical current-namespace path, false for known unowned keys, or invalid-key error.
	 */
	private function current_path_for_removal( string $key ): string|false|WP_Error {
		if ( preg_match( '/^[a-f0-9]{64}\.(png|jpg|webp|wav)$/D', $key ) ) {
			return false;
		}
		if ( ! preg_match( '/^([a-f0-9]{24})\/[a-f0-9]{48}\.(png|jpg|webp|wav)$/D', $key, $parts ) ) {
			return self::error( 'pandatask_note_asset_invalid', 400 );
		}
		if ( self::storage_namespace() !== $parts[1] ) {
			return false;
		}
		return $this->path( $key );
	}

	/**
	 * Hash the server-owned database identity into its private storage namespace.
	 *
	 * @return string Namespace identifier.
	 */
	private static function storage_namespace(): string {
		$host = defined( 'DB_HOST' ) ? (string) constant( 'DB_HOST' ) : '';
		$name = defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : '';
		return substr( hash( 'sha256', $host . ':' . $name . ':' . DatabaseContext::getDbPrefix() ), 0, 24 );
	}

	/**
	 * Resolve or create one canonical private namespace directory under notes/.
	 *
	 * @param string $notes Canonical private notes directory or its absent lexical path.
	 * @param string $namespace_id Lowercase namespace identifier.
	 * @param bool   $create Whether to create the namespace directory.
	 * @return string|WP_Error Canonical namespace directory or safe error.
	 */
	private function namespace_directory( string $notes, string $namespace_id, bool $create ): string|WP_Error {
		if ( ! preg_match( '/^[a-f0-9]{24}$/D', $namespace_id ) ) {
			return self::error( 'pandatask_note_asset_invalid', 400 );
		}
		$directory = $notes . '/' . $namespace_id;
		if ( is_link( $directory ) ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Each database namespace has a private mode-0750 directory.
		if ( $create && ! is_dir( $directory ) && ! mkdir( $directory, 0750 ) && ! is_dir( $directory ) ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		if ( ! file_exists( $directory ) ) {
			return $directory;
		}
		$canonical = realpath( $directory );
		if ( false === $canonical || ! is_dir( $canonical ) || dirname( $canonical ) !== $notes || $this->is_public( $canonical ) ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Private database namespace directories require mode 0750.
		return chmod( $canonical, 0750 ) ? $canonical : self::error( 'pandatask_note_asset_storage', 500 );
	}

	/**
	 * Resolve every time and refuse public or symlinked storage.
	 *
	 * @param bool $create Whether to create protected directories.
	 * @return string|WP_Error Canonical notes directory or safe error.
	 */
	private function directory( bool $create ): string|WP_Error {
		// One storage rule for protected files (O-07, SA-01): the configured
		// root when set, otherwise the shared safe default beside WordPress.
		// The parent of WordPress can itself be public on subdirectory
		// installs, so a public or missing parent is still refused below.
		$root = ProtectedStorage::root();
		if ( ! str_starts_with( $root, '/' ) || is_link( $root ) ) {
			return self::storage_not_configured_error();
		}
		$parent = realpath( dirname( $root ) );
		if ( false === $parent || dirname( $root ) !== $parent || $this->is_public( $parent ) ) {
			return self::storage_not_configured_error();
		}
		if ( $create && ! is_dir( $root ) && ! wp_mkdir_p( $root ) ) {
			return self::storage_not_configured_error();
		}
		$canonical = realpath( $root );
		if ( false === $canonical || rtrim( $root, '/' ) !== $canonical || ! is_dir( $canonical ) || $this->is_public( $canonical ) ) {
			return self::storage_not_configured_error();
		}
		$notes = $canonical . '/notes';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native private directory creation needs explicit mode 0750.
		if ( is_link( $notes ) || ( $create && ! is_dir( $notes ) && ! mkdir( $notes, 0750 ) ) ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		$real_notes = realpath( $notes );
		if ( false === $real_notes && ! $create && ! file_exists( $notes ) ) {
			$real_notes = $notes;
		} elseif ( false === $real_notes || ! is_dir( $real_notes ) || dirname( $real_notes ) !== $canonical || $this->is_public( $real_notes ) ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Protected root and note directory require mode 0750.
		if ( ! chmod( $canonical, 0750 ) || ( is_dir( $real_notes ) && ! chmod( $real_notes, 0750 ) ) ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		if ( $create && ! ProtectedStorage::ensure_guards( $canonical ) ) {
			return self::error( 'pandatask_note_asset_storage', 500 );
		}
		return $real_notes;
	}

	/**
	 * Member-facing storage setup failure (O-07, SA-01).
	 *
	 * @return WP_Error Error with the exact administrator prompt.
	 */
	private static function storage_not_configured_error(): WP_Error {
		return new WP_Error( 'pandatask_note_asset_storage', __( 'Image storage is not set up yet; ask your site administrator', 'pandatask' ), array( 'status' => 500 ) );
	}

	/**
	 * Check candidate against public WordPress roots.
	 *
	 * Delegates to the one shared check in ProtectedStorage so note
	 * images and task attachments refuse exactly the same roots.
	 *
	 * @param string $path Canonical directory.
	 * @return bool Whether public.
	 */
	private function is_public( string $path ): bool {
		return ProtectedStorage::inside_web_root( $path );
	}

	/**
	 * Create a generic error with no path or image bytes.
	 *
	 * @param string $code Stable code.
	 * @param int    $status HTTP status.
	 * @return WP_Error Error.
	 */
	private static function error( string $code, int $status ): WP_Error {
		return new WP_Error( $code, __( 'Note image request failed.', 'pandatask' ), array( 'status' => $status ) );
	}
}
