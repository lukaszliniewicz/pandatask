<?php
/**
 * Private immutable desktop capture staging.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Media;

use Pandatask\Domain\Capture\CaptureManifest;
use RuntimeException;

/** Filesystem operations accept only server generations and validated identities. */
final class CaptureStagingStore {
	/**
	 * Construct.
	 *
	 * @param NoteAssetStorage|null $storage Protected storage owner.
	 */
	public function __construct( private ?NoteAssetStorage $storage = null ) {
		$this->storage = $storage ?? new NoteAssetStorage();
	}

	/**
	 * Publish one durable immutable chunk, or acknowledge an exact duplicate.
	 *
	 * @param string $generation Server generation.
	 * @param string $asset_id Validated UUID.
	 * @param int    $index Validated chunk number.
	 * @param string $bytes Exact raw bytes.
	 * @return bool False when an accepted index has different bytes.
	 * @throws RuntimeException On unsafe paths or storage failure.
	 */
	public function put( string $generation, string $asset_id, int $index, string $bytes ): bool {
		$directory = $this->directory( $generation, $asset_id, true );
		$path      = $directory . '/' . $index . '.chunk';
		$this->regular( $path );
		if ( is_file( $path ) ) {
			$same = filesize( $path ) === strlen( $bytes ) && hash_equals( hash( 'sha256', $bytes ), $this->hash( $path ) );
			$this->sync_directory( $directory );
			return $same;
		}
		$temp = $directory . '/' . bin2hex( random_bytes( 16 ) ) . '.tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Native private staging uses checked exclusive handles and checked file modes/deletion.
		$stream = fopen( $temp, 'x+b' );
		if ( false === $stream ) {
			throw new RuntimeException( 'Capture staging unavailable.' );
		}
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Native private staging uses checked exclusive handles and checked file modes/deletion.
			if ( ! chmod( $temp, 0600 ) || strlen( $bytes ) !== fwrite( $stream, $bytes ) || ! fflush( $stream ) || ! fsync( $stream ) || ! hash_equals( hash( 'sha256', $bytes ), $this->hash( $temp ) ) || ! link( $temp, $path ) ) {
				throw new RuntimeException( 'Capture staging unavailable.' );
			}
			$this->sync_directory( $directory );
			return true;
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Native private staging uses checked exclusive handles and checked file modes/deletion.
			fclose( $stream );
			if ( is_file( $temp ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native private staging uses checked exclusive handles and checked file modes/deletion.
				unlink( $temp );
			}
		}
	}

	/**
	 * Return missing indices for one asset.
	 *
	 * @param string $generation Generation.
	 * @param array  $asset Descriptor.
	 * @return array Missing indices.
	 */
	public function missing( string $generation, array $asset ): array {
		$directory = $this->directory( $generation, $asset['asset_id'], false );
		$missing   = array();
		$count     = (int) ceil( $asset['byte_length'] / CaptureManifest::CHUNK_BYTES );
		for ( $i = 0; $i < $count; ++$i ) {
			$path = $directory . '/' . $i . '.chunk';
			$this->regular( $path );
			if ( ! is_file( $path ) || filesize( $path ) !== min( CaptureManifest::CHUNK_BYTES, $asset['byte_length'] - $i * CaptureManifest::CHUNK_BYTES ) ) {
				$missing[] = $i;
			}
		}
		return $missing;
	}

	/**
	 * Assemble bounded streams and verify the immutable original hash.
	 *
	 * @param string $generation Generation.
	 * @param array  $asset Descriptor.
	 * @return string Internal path, never exposed in a receipt.
	 * @throws RuntimeException On storage failure.
	 * @throws \UnexpectedValueException On an original hash mismatch.
	 */
	public function assemble( string $generation, array $asset ): string {
		$directory = $this->directory( $generation, $asset['asset_id'], true );
		$path      = $directory . '/original';
		$this->regular( $path );
		if ( is_file( $path ) ) {
			if ( filesize( $path ) === $asset['byte_length'] && hash_equals( $asset['sha256'], $this->hash( $path ) ) ) {
				return $path;
			}
			throw new RuntimeException( 'Capture staging unavailable.' );
		}
		$temp = $directory . '/' . bin2hex( random_bytes( 16 ) ) . '.tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Native private staging uses checked exclusive handles and checked file modes/deletion.
		$output = fopen( $temp, 'x+b' );
		if ( false === $output ) {
			throw new RuntimeException( 'Capture staging unavailable.' );
		}
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Native private staging uses checked exclusive handles and checked file modes/deletion.
			if ( ! chmod( $temp, 0600 ) || $this->missing( $generation, $asset ) ) {
				throw new RuntimeException( 'Capture staging unavailable.' );
			}
			$count = (int) ceil( $asset['byte_length'] / CaptureManifest::CHUNK_BYTES );
			for ( $i = 0; $i < $count; ++$i ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Native private staging uses checked exclusive handles and checked file modes/deletion.
				$input = fopen( $directory . '/' . $i . '.chunk', 'rb' );
				if ( false === $input ) {
					throw new RuntimeException( 'Capture staging unavailable.' );
				}
				try {
					$length = min( CaptureManifest::CHUNK_BYTES, $asset['byte_length'] - $i * CaptureManifest::CHUNK_BYTES );
					if ( stream_copy_to_stream( $input, $output, $length ) !== $length ) {
						throw new RuntimeException( 'Capture staging unavailable.' );
					}
				} finally {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Native private staging uses checked exclusive handles and checked file modes/deletion.
					fclose( $input );
				}
			}
			if ( ! fflush( $output ) || ! fsync( $output ) || ! hash_equals( $asset['sha256'], $this->hash( $temp ) ) ) {
				throw new \UnexpectedValueException( 'Capture original does not match.' );
			}
			if ( ! link( $temp, $path ) ) {
				throw new RuntimeException( 'Capture staging unavailable.' );
			}
			$this->sync_directory( $directory );
			return $path;
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Native private staging uses checked exclusive handles and checked file modes/deletion.
			fclose( $output );
			if ( is_file( $temp ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native private staging uses checked exclusive handles and checked file modes/deletion.
				unlink( $temp );
			}
		}
	}

	/**
	 * Delete only one opaque generation, without traversing symlinks.
	 *
	 * @param string $generation Generation.
	 * @return void
	 * @throws RuntimeException On unsafe paths or storage failure.
	 */
	public function remove( string $generation ): void {
		$root = $this->root();
		if ( ! preg_match( '/^[a-f0-9]{48}$/D', $generation ) ) {
			throw new RuntimeException( 'Capture staging unavailable.' );
		}
		$path = $root . '/' . $generation;
		$this->remove_tree( $path );
	}

	/**
	 * Safe generated subdirectories.
	 *
	 * @param string $generation Generation.
	 * @param string $asset_id Asset UUID.
	 * @param bool   $create Create when absent.
	 * @return string Directory.
	 * @throws RuntimeException On unsafe paths.
	 */
	private function directory( string $generation, string $asset_id, bool $create ): string {
		if ( ! preg_match( '/^[a-f0-9]{48}$/D', $generation ) || ! CaptureManifest::uuid( $asset_id ) ) {
			throw new RuntimeException( 'Capture staging unavailable.' );
		}
		$root = $this->root();
		foreach ( array( $root . '/' . $generation, $root . '/' . $generation . '/' . $asset_id ) as $path ) {
			if ( is_link( $path ) || ( file_exists( $path ) && ! is_dir( $path ) ) ) {
				throw new RuntimeException( 'Capture staging unavailable.' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod,WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Native private staging uses checked exclusive handles and checked file modes/deletion.
			if ( $create && ( ( ! is_dir( $path ) && ! mkdir( $path, 0700 ) ) || ! chmod( $path, 0700 ) ) ) {
				throw new RuntimeException( 'Capture staging unavailable.' );
			}
			if ( $create ) {
				$this->sync_directory( dirname( $path ) );
			}
		}
		return $root . '/' . $generation . '/' . $asset_id;
	}

	/**
	 * Obtain protected per-site storage root.
	 *
	 * @return string Root.
	 * @throws RuntimeException On storage failure.
	 */
	private function root(): string {
		$root = $this->storage->staging_root();
		if ( is_wp_error( $root ) || is_link( $root ) || ! is_dir( $root ) ) {
			throw new RuntimeException( 'Capture staging unavailable.' );
		}
		return $root;
	}

	/**
	 * Reject symlinks and non-regular existing files.
	 *
	 * @param string $path Internal path.
	 * @return void
	 * @throws RuntimeException On unsafe files.
	 */
	private function regular( string $path ): void {
		if ( is_link( $path ) || ( file_exists( $path ) && ! is_file( $path ) ) ) {
			throw new RuntimeException( 'Capture staging unavailable.' );
		}
	}

	/**
	 * Read back an immutable file hash.
	 *
	 * @param string $path Internal path.
	 * @return string Hash.
	 * @throws RuntimeException On failure.
	 */
	private function hash( string $path ): string {
		$hash = hash_file( 'sha256', $path );
		if ( false === $hash ) {
			throw new RuntimeException( 'Capture staging unavailable.' );
		}
		return $hash;
	}

	/**
	 * Sync directory entries before acknowledging durable publication.
	 *
	 * @param string $directory Internal directory.
	 * @return void
	 * @throws RuntimeException On failure.
	 */
	private function sync_directory( string $directory ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Native private staging uses checked exclusive handles and checked file modes/deletion.
		$stream = fopen( $directory, 'r' );
		if ( false === $stream ) {
			throw new RuntimeException( 'Capture staging unavailable.' );
		}
		try {
			if ( ! fsync( $stream ) ) {
				throw new RuntimeException( 'Capture staging unavailable.' );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Native private staging uses checked exclusive handles and checked file modes/deletion.
			fclose( $stream );
		}
	}

	/**
	 * Remove a validated generation tree, rejecting unexpected directory names.
	 *
	 * @param string $path Internal path.
	 * @return void
	 * @throws RuntimeException On unsafe or failed deletion.
	 */
	private function remove_tree( string $path ): void {
		if ( is_link( $path ) ) {
			throw new RuntimeException( 'Capture staging unavailable.' );
		}
		if ( ! file_exists( $path ) ) {
			return;
		}
		if ( ! is_dir( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Native private staging uses checked exclusive handles and checked file modes/deletion.
			if ( ! is_file( $path ) || ! unlink( $path ) ) {
				throw new RuntimeException( 'Capture staging unavailable.' );
			}
			return;
		}
		$entries = scandir( $path );
		if ( false === $entries ) {
			throw new RuntimeException( 'Capture staging unavailable.' );
		}
		foreach ( $entries as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				$this->remove_tree( $path . '/' . $entry );
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Native private staging uses checked exclusive handles and checked file modes/deletion.
		if ( ! rmdir( $path ) ) {
			throw new RuntimeException( 'Capture staging unavailable.' );
		}
	}
}
