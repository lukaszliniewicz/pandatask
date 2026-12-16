<?php
/**
 * Bounded protected binary response body.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Media;

use WP_Error;

/** Owns one already authorized immutable file handle, never a public path. */
final class NoteAssetStream {
	public const BLOCK_BYTES = 65536;
	public const RANGE_BYTES = 8388608;
	/**
	 * Open immutable file.
	 *
	 * @var resource
	 */
	private $handle;
	/**
	 * Selected first byte.
	 *
	 * @var int
	 */
	private int $offset = 0;
	/**
	 * Selected byte count.
	 *
	 * @var int
	 */
	private int $length;
	/**
	 * Selected HTTP status.
	 *
	 * @var int
	 */
	private int $status = 200;

	/**
	 * Take ownership of an open handle validated by private storage.
	 *
	 * @param resource $handle Open canonical file.
	 * @param int      $size Full byte length.
	 */
	public function __construct( $handle, private int $size ) {
		$this->handle = $handle;
		$this->length = $size;
	}

	/** Close without emitting bytes, including abandoned HEAD responses. */
	public function __destruct() {
		if ( is_resource( $this->handle ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- This object exclusively owns the immutable private read handle.
			fclose( $this->handle );
		}
	}

	/**
	 * Select a single byte range; an empty header selects full delivery.
	 *
	 * @param string $range Raw Range header.
	 * @return bool|WP_Error Whether the range is valid.
	 */
	public function select_range( string $range ): bool|WP_Error {
		if ( '' === $range ) {
			return true;
		}
		if ( ! preg_match( '/^bytes=([0-9]*)-([0-9]*)$/D', $range, $parts ) || ( '' === $parts[1] && '' === $parts[2] ) || strlen( $parts[1] ) > 18 || strlen( $parts[2] ) > 18 ) {
			return $this->range_error();
		}
		if ( '' === $parts[1] ) {
			$suffix = (int) $parts[2];
			if ( 0 === $suffix ) {
				return $this->range_error();
			}
			$start = max( 0, $this->size - $suffix );
			$end   = $this->size - 1;
		} else {
			$start = (int) $parts[1];
			$end   = '' === $parts[2] ? $this->size - 1 : min( (int) $parts[2], $this->size - 1 );
		}
		if ( $start >= $this->size || $start > $end ) {
			return $this->range_error();
		}
		$this->offset = $start;
		$this->length = min( $end - $start + 1, self::RANGE_BYTES );
		$this->status = 206;
		return true;
	}

	/**
	 * Response status after selecting a range.
	 *
	 * @return int HTTP status.
	 */
	public function status(): int {
		return $this->status;
	}

	/**
	 * Exact transport headers without filesystem paths.
	 *
	 * @return array<string,string> Headers.
	 */
	public function headers(): array {
		$headers = array(
			'Content-Length' => (string) $this->length,
			'Accept-Ranges'  => 'bytes',
		);
		if ( 206 === $this->status ) {
			$headers['Content-Range'] = 'bytes ' . $this->offset . '-' . ( $this->offset + $this->length - 1 ) . '/' . $this->size;
		}
		return $headers;
	}

	/**
	 * Copy bounded blocks to the response sink; HEAD emits no bytes.
	 *
	 * @param bool          $head Whether this is HEAD.
	 * @param callable|null $sink Optional bounded block consumer, for verification.
	 * @return bool Whether the selected original was completely delivered.
	 */
	public function deliver( bool $head = false, ?callable $sink = null ): bool {
		if ( $head ) {
			return true;
		}
		if ( 0 !== fseek( $this->handle, $this->offset ) ) {
			return false;
		}
		$remaining = $this->length;
		while ( $remaining > 0 ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bounded native read of immutable private original; failures are checked.
			$block = fread( $this->handle, min( self::BLOCK_BYTES, $remaining ) );
			if ( false === $block || '' === $block ) {
				return false;
			}
			if ( null !== $sink ) {
				$sink( $block );
			} else {
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Authorized MIME-validated original media must be delivered without changing evidence bytes.
				echo $block;
			}
			$remaining -= strlen( $block );
		}
		return true;
	}

	/**
	 * Unsatisfiable response metadata.
	 *
	 * @return WP_Error Range failure.
	 */
	private function range_error(): WP_Error {
		return new WP_Error(
			'pandatask_note_asset_range',
			__(
				'Invalid note asset range.',
				'pandatask'
			),
			array(
				'status'        => 416,
				'content_range' => 'bytes */' . $this->size,
			)
		);
	}
}
