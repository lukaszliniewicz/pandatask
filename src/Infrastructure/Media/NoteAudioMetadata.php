<?php
/**
 * Bounded inspection of original PCM WAV files.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Media;

use WP_Error;

/** Reads chunk headers without loading PCM data into memory. */
final class NoteAudioMetadata {
	public const MAX_BYTES = 125829120;

	/**
	 * Inspect an open, seekable original; caller owns and closes the handle.
	 *
	 * @param resource $handle Open file positioned anywhere.
	 * @param int      $size Exact file size.
	 * @return array|WP_Error Derived immutable metadata.
	 */
	public static function inspect( $handle, int $size ): array|WP_Error {
		if ( $size > self::MAX_BYTES ) {
			return self::error( 413 );
		}
		if ( $size < 44 || 0 !== fseek( $handle, 0 ) ) {
			return self::error();
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bounded native read of immutable private original; failures are checked.
		$header = fread( $handle, 12 );
		if ( false === $header || 12 !== strlen( $header ) || 'RIFF' !== substr( $header, 0, 4 ) || 'WAVE' !== substr( $header, 8, 4 ) || unpack( 'V', substr( $header, 4, 4 ) )[1] !== $size - 8 ) {
			return self::error();
		}
		$offset = 12;
		$format = null;
		$data   = null;
		while ( $offset < $size ) {
			if ( $offset + 8 > $size || 0 !== fseek( $handle, $offset ) ) {
				return self::error();
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bounded native read of immutable private original; failures are checked.
			$chunk = fread( $handle, 8 );
			if ( false === $chunk || 8 !== strlen( $chunk ) ) {
				return self::error();
			}
			$id     = substr( $chunk, 0, 4 );
			$length = unpack( 'V', substr( $chunk, 4, 4 ) )[1];
			$end    = $offset + 8 + $length;
			if ( $end + ( $length % 2 ) > $size ) {
				return self::error();
			}
			if ( 'fmt ' === $id ) {
				if ( null !== $format || null !== $data || ! in_array( $length, array( 16, 18 ), true ) ) {
					return self::error();
				}
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bounded native read of immutable private original; failures are checked.
				$bytes = fread( $handle, $length );
				if ( false === $bytes || strlen( $bytes ) !== $length || ( 18 === $length && "\0\0" !== substr( $bytes, 16, 2 ) ) ) {
					return self::error();
				}
				$format = unpack( 'vencoding/vchannels/Vrate/Vbyte_rate/valign/vbits', substr( $bytes, 0, 16 ) );
				if ( 1 !== $format['encoding'] || 1 !== $format['channels'] || 16 !== $format['bits'] || $format['rate'] < 8000 || $format['rate'] > 192000 || 2 !== $format['align'] || $format['byte_rate'] !== $format['rate'] * 2 ) {
					return self::error();
				}
			} elseif ( 'data' === $id ) {
				if ( null === $format || null !== $data || 0 === $length || 0 !== $length % 2 ) {
					return self::error();
				}
				$data = $length;
			}
			$offset = $end + ( $length % 2 );
		}
		if ( null === $format || null === $data || $data / 2 > $format['rate'] * 300 ) {
			return self::error();
		}
		return array(
			'mime_type'   => 'audio/wav',
			'bytes'       => $size,
			'width'       => null,
			'height'      => null,
			'duration_ms' => intdiv( intdiv( $data, 2 ) * 1000, $format['rate'] ),
			'sample_rate' => $format['rate'],
			'channels'    => $format['channels'],
		);
	}

	/**
	 * Return a bounded, path-free error.
	 *
	 * @param int $status HTTP status.
	 * @return WP_Error Failure.
	 */
	private static function error( int $status = 400 ): WP_Error {
		return new WP_Error( 413 === $status ? 'pandatask_note_asset_too_large' : 'pandatask_note_asset_invalid', __( 'Note asset request failed.', 'pandatask' ), array( 'status' => $status ) );
	}
}
