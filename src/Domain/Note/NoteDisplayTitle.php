<?php
/**
 * Read-only note label shared by every note representation.
 *
 * @package Pandatask
 */

namespace Pandatask\Domain\Note;

use DateTimeImmutable;
use DateTimeZone;

/** Derives a non-empty label without changing the stored title. */
final class NoteDisplayTitle {
	public const MAX_LENGTH = 80;

	/**
	 * Build the label from a note row, its sources and its assets.
	 *
	 * @param array $note Note fields including title, content_text and created_at.
	 * @param array $sources Ordered note sources.
	 * @param array $assets Ordered current note assets.
	 * @return string Non-empty label.
	 */
	public static function for_note( array $note, array $sources = array(), array $assets = array() ): string {
		$source_title = '';
		foreach ( $sources as $source ) {
			if ( is_array( $source ) && '' !== trim( (string) ( $source['title'] ?? '' ) ) ) {
				$source_title = (string) $source['title'];
				break;
			}
		}
		$asset_kind = '';
		foreach ( $assets as $asset ) {
			if ( is_array( $asset ) && '' !== (string) ( $asset['kind'] ?? '' ) ) {
				$asset_kind = (string) $asset['kind'];
				break;
			}
		}
		return self::from_candidates(
			(string) ( $note['title'] ?? '' ),
			(string) ( $note['content_text'] ?? '' ),
			$source_title,
			$asset_kind,
			(string) ( $note['created_at'] ?? '' )
		);
	}

	/**
	 * Build the label from scalar candidates already read for a note.
	 *
	 * @param string $title Stored title.
	 * @param string $content_text Derived plain text.
	 * @param string $source_title First non-empty source title.
	 * @param string $asset_kind First asset kind.
	 * @param string $created_at UTC note creation timestamp.
	 * @return string Non-empty label.
	 */
	public static function from_candidates( string $title, string $content_text, string $source_title, string $asset_kind, string $created_at ): string {
		$title = trim( $title );
		if ( '' !== $title ) {
			return $title;
		}
		$label = self::clip( $content_text );
		if ( '' !== $label ) {
			return $label;
		}
		$label = self::clip( $source_title );
		if ( '' !== $label ) {
			return $label;
		}
		if ( '' !== $asset_kind ) {
			return self::asset_label( $asset_kind, $created_at );
		}
		return __( 'Untitled note', 'pandatask' );
	}

	/**
	 * Collapse whitespace and clip to the label limit at a word boundary.
	 *
	 * @param string $value Raw text or source title.
	 * @return string Clipped text or an empty string.
	 */
	private static function clip( string $value ): string {
		$collapsed = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
		if ( '' === $collapsed ) {
			return '';
		}
		if ( self::length( $collapsed ) <= self::MAX_LENGTH ) {
			return $collapsed;
		}
		$cut   = self::slice( $collapsed, self::MAX_LENGTH - 1 );
		$space = self::last_space( $cut );
		if ( $space > 0 ) {
			$cut = self::slice( $cut, $space );
		}
		return rtrim( $cut ) . '…';
	}

	/**
	 * Format the label for a note whose first asset is shown.
	 *
	 * @param string $kind Asset kind.
	 * @param string $created_at UTC note creation timestamp.
	 * @return string Label.
	 */
	private static function asset_label( string $kind, string $created_at ): string {
		$date   = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $created_at, new DateTimeZone( 'UTC' ) );
		$stamp  = false === $date ? 0 : $date->getTimestamp();
		$format = (string) get_option( 'date_format', 'F j, Y' );
		$value  = function_exists( 'wp_date' ) ? (string) wp_date( $format, $stamp ) : gmdate( $format, $stamp );
		if ( 'screenshot' === $kind ) {
			/* translators: %s: formatted date. */
			return sprintf( __( 'Screenshot, %s', 'pandatask' ), $value );
		}
		if ( 'audio' === $kind ) {
			/* translators: %s: formatted date. */
			return sprintf( __( 'Voice note, %s', 'pandatask' ), $value );
		}
		/* translators: %s: formatted date. */
		return sprintf( __( 'Image, %s', 'pandatask' ), $value );
	}

	/**
	 * Unicode code point length.
	 *
	 * @param string $value Value.
	 * @return int Length.
	 */
	private static function length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : (int) preg_match_all( '/./us', $value );
	}

	/**
	 * Leading Unicode characters.
	 *
	 * @param string $value Value.
	 * @param int    $max Maximum characters.
	 * @return string Slice.
	 */
	private static function slice( string $value, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max, 'UTF-8' ) : implode( '', array_slice( preg_split( '//u', $value, -1, PREG_SPLIT_NO_EMPTY ), 0, $max ) );
	}

	/**
	 * Position of the last space in a string, or -1.
	 *
	 * @param string $value Value.
	 * @return int Position.
	 */
	private static function last_space( string $value ): int {
		if ( function_exists( 'mb_strrpos' ) ) {
			$position = mb_strrpos( $value, ' ', 0, 'UTF-8' );
			return false === $position ? -1 : (int) $position;
		}
		$parts = preg_split( '/( +)/u', $value, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $parts ) ) {
			return -1;
		}
		$length = 0;
		$found  = -1;
		foreach ( $parts as $part ) {
			if ( ' ' === $part ) {
				$found = $length;
			}
			$length += self::length( $part );
		}
		return $found;
	}
}
