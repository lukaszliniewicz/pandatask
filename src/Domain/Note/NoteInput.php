<?php
/**
 * Canonical input for independent notes.
 *
 * @package Pandatask
 */

namespace Pandatask\Domain\Note;

use DateTimeImmutable;
use DateTimeZone;
use WP_Error;

/** Pure value normalization; authorization and persistence belong to callers. */
final class NoteInput {
	/**
	 * Normalize.
	 *
	 * @param array $input Input.
	 * @param bool  $capture Capture.
	 * @param array $existing_source_ids Existing source ids.
	 * @return array|WP_Error Result.
	 */
	public static function normalize( array $input, bool $capture = true, array $existing_source_ids = array() ): array|WP_Error {
		$allowed = array( 'capture_id', 'scope', 'board_name', 'title', 'content', 'content_format', 'instructions', 'category_id', 'sources', 'references', 'origin' );
		$mutable = array( 'title', 'content', 'content_format', 'instructions', 'category_id', 'sources', 'origin' );
		foreach ( array_keys( $input ) as $key ) {
			if ( ! in_array( $key, $capture ? $allowed : $mutable, true ) ) {
				return self::invalid( 'fields' );
			}
		}
		if ( $capture && ( ! isset( $input['capture_id'] ) || ! is_string( $input['capture_id'] ) || ! preg_match( '/^[A-Za-z0-9._:-]{8,128}$/D', $input['capture_id'] ) ) ) {
			return self::invalid( 'capture_id' );
		}
		$result = array();
		if ( $capture ) {
			$scope = $input['scope'] ?? 'private';
			if ( ! in_array( $scope, array( 'private', 'board' ), true ) ) {
				return self::invalid( 'scope' );
			}
			$result['scope']      = $scope;
			$result['capture_id'] = $input['capture_id'];
			if ( 'board' === $scope ) {
				$board = $input['board_name'] ?? null;
				if ( ! is_string( $board ) || ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,190}$/D', $board ) || preg_match( '/^user_[0-9]+$/D', $board ) ) {
					return self::invalid( 'board_name' );
				}
				$result['board_name'] = $board;
			} elseif ( array_key_exists( 'board_name', $input ) ) {
				return self::invalid( 'board_name' );
			}
		}
		if ( $capture || array_key_exists( 'content', $input ) ) {
			$body   = $input['content'] ?? '';
			$format = $input['content_format'] ?? 'plain';
			if ( ! is_string( $body ) || ! self::utf8( $body ) || ! in_array( $format, array( 'plain', 'html' ), true ) ) {
				return self::invalid( 'content' );
			}
			$html         = 'plain' === $format ? self::plain_html( $body ) : $body;
			$allowed_html = wp_kses_allowed_html( 'post' );
			foreach ( array( 'figure', 'div', 'pre', 'code', 'span', 'figcaption', 'table', 'thead', 'tbody', 'tr', 'th', 'td' ) as $tag ) {
				$allowed_html[ $tag ]          = $allowed_html[ $tag ] ?? array();
				$allowed_html[ $tag ]['class'] = true;
			}
			foreach ( array( 'th', 'td' ) as $tag ) {
				$allowed_html[ $tag ]['colspan'] = true;
				$allowed_html[ $tag ]['rowspan'] = true;
				$allowed_html[ $tag ]['scope']   = true;
			}
			foreach ( array( 'img', 'audio', 'video', 'source', 'iframe', 'embed', 'object', 'script', 'style', 'form', 'input', 'button', 'textarea' ) as $tag ) {
				unset( $allowed_html[ $tag ] );
			}
			foreach ( $allowed_html as &$attributes ) {
				foreach ( array_keys( $attributes ) as $attribute ) {
					if ( str_starts_with( strtolower( $attribute ), 'on' ) ) {
						unset( $attributes[ $attribute ] );
					}
				}
			}
			unset( $attributes );
			$html = wp_kses( $html, $allowed_html );
			if ( strlen( $html ) > 1048576 ) {
				return self::invalid( 'content' );
			}
			$result['content']      = $html;
			$spaced_html            = preg_replace( '/<\/?(?:p|div|h[1-6]|li|blockquote|pre|tr|br|hr)\b[^>]*>/i', ' ', $html );
			$result['content_text'] = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( (string) $spaced_html, true ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
			if ( self::length( $result['content_text'] ) > 200000 ) {
				return self::invalid( 'content' );
			}
			$result['format_version'] = 1;
		} elseif ( array_key_exists( 'content_format', $input ) ) {
			return self::invalid( 'content_format' );
		}
		if ( $capture || array_key_exists( 'instructions', $input ) ) {
			$instructions = $input['instructions'] ?? '';
			if ( ! is_string( $instructions ) || ! self::utf8( $instructions ) || self::length( $instructions ) > 10000 ) {
				return self::invalid( 'instructions' );
			}
			$result['instructions'] = $instructions;
		}
		if ( $capture || array_key_exists( 'sources', $input ) ) {
			$sources = self::sources( $input['sources'] ?? array(), $existing_source_ids );
			if ( is_wp_error( $sources ) ) {
				return $sources;
			}
			$result['sources'] = $sources;
		}
		if ( $capture || array_key_exists( 'title', $input ) ) {
			$title = $input['title'] ?? '';
			if ( ! is_string( $title ) || ! self::utf8( $title ) || self::length( $title ) > 255 ) {
				return self::invalid( 'title' );
			}
			$result['title'] = trim( $title );
		}
		if ( $capture || array_key_exists( 'category_id', $input ) ) {
			$category = $input['category_id'] ?? null;
			if ( null !== $category && ( ! self::positive_id( $category ) ) ) {
				return self::invalid( 'category_id' );
			}
			$result['category_id'] = null === $category ? null : (int) $category;
		}
		if ( $capture ) {
			$refs = self::references( $input['references'] ?? array() );
			if ( is_wp_error( $refs ) ) {
				return $refs;
			}
			$result['references'] = $refs;
		}
		$origin = $input['origin'] ?? 'user';
		if ( ! in_array( $origin, array( 'user', 'agent', 'import' ), true ) ) {
			return self::invalid( 'origin' );
		}
		$result['origin'] = $origin;
		if ( strlen( (string) wp_json_encode( $result ) ) > 2097152 ) {
			return self::invalid( 'payload' );
		}
		return $result;
	}

	/**
	 * Sources.
	 *
	 * @param mixed $raw Raw.
	 * @param array $existing_ids Existing ids.
	 * @return array|WP_Error Result.
	 */
	public static function sources( mixed $raw, array $existing_ids = array() ): array|WP_Error {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > 20 ) {
			return self::invalid( 'sources' );
		}
		$result = array();
		$seen   = array();
		foreach ( $raw as $position => $source ) {
			if ( ! is_array( $source ) || array_diff( array_keys( $source ), array( 'id', 'kind', 'namespace', 'url', 'external_id', 'title', 'excerpt', 'source_version', 'locator', 'captured_at' ) ) ) {
				return self::invalid( 'sources' );
			}
			$id = $source['id'] ?? null;
			if ( null !== $id && ( ! self::positive_id( $id ) || ! in_array( (int) $id, $existing_ids, true ) || isset( $seen[ (int) $id ] ) ) ) {
				return self::invalid( 'sources.id' );
			}
			if ( null !== $id ) {
				$seen[ (int) $id ] = true;
			}
			$kind      = $source['kind'] ?? 'manual';
			$namespace = $source['namespace'] ?? 'manual';
			if ( ! in_array( $kind, array( 'web', 'library', 'manual' ), true ) || ! is_string( $namespace ) || ( 'pandatask-capture:v1' !== $namespace && ! preg_match( '/^[a-z][a-z0-9_.-]{0,63}$/D', $namespace ) ) ) {
				return self::invalid( 'sources.namespace' );
			}
			$strings = array();
			foreach ( array(
				'url'            => 2048,
				'external_id'    => 255,
				'title'          => 255,
				'excerpt'        => 50000,
				'source_version' => 255,
			) as $field => $max ) {
				$value = $source[ $field ] ?? '';
				if ( ! is_string( $value ) || ! self::utf8( $value ) || self::length( $value ) > $max ) {
					return self::invalid( 'sources.' . $field );
				}
				$strings[ $field ] = $value;
			}
			if ( '' === $strings['url'] && '' === $strings['external_id'] ) {
				return self::invalid( 'sources.url' );
			}
			if ( '' !== $strings['url'] ) {
				$parts = wp_parse_url( $strings['url'] );
				if ( ! is_array( $parts ) || ! in_array( strtolower( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || preg_match( '/[\x00-\x20\x7F]/', $strings['url'] ) ) {
					return self::invalid( 'sources.url' );
				}
			}
			$locator = $source['locator'] ?? new \stdClass();
			if ( ! $locator instanceof \stdClass && ( ! is_array( $locator ) || ( array() !== $locator && array_is_list( $locator ) ) ) ) {
				return self::invalid( 'sources.locator' );
			}
			$locator_json = wp_json_encode( self::canonical_value( (object) $locator ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			if ( ! is_string( $locator_json ) || strlen( $locator_json ) > ( 'pandatask-capture:v1' === $namespace ? 16384 : 8192 ) ) {
				return self::invalid( 'sources.locator' );
			}
			$captured = $source['captured_at'] ?? null;
			if ( null !== $captured ) {
				if ( ! is_string( $captured ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $captured ) ) {
					return self::invalid( 'sources.captured_at' );
				}
				$date = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $captured, new DateTimeZone( 'UTC' ) );
				if ( false === $date || $date->format( 'Y-m-d\TH:i:s\Z' ) !== $captured ) {
					return self::invalid( 'sources.captured_at' );
				}
			}
			$result[] = array_merge(
				array(
					'id'        => null === $id ? null : (int) $id,
					'kind'      => $kind,
					'namespace' => $namespace,
				),
				$strings,
				array(
					'locator_json' => $locator_json,
					'captured_at'  => $captured,
					'position'     => $position,
				)
			);
		}
		return $result;
	}

	/**
	 * Sort object keys for durable retries while preserving JSON array order.
	 *
	 * @param mixed $value JSON value.
	 * @return mixed Canonical value.
	 */
	private static function canonical_value( mixed $value ): mixed {
		if ( $value instanceof \stdClass ) {
			$fields = (array) $value;
			ksort( $fields, SORT_STRING );
			return (object) array_map( array( self::class, 'canonical_value' ), $fields );
		}
		if ( is_array( $value ) ) {
			if ( ! array_is_list( $value ) ) {
				ksort( $value, SORT_STRING );
			}
			return array_map( array( self::class, 'canonical_value' ), $value );
		}
		return $value;
	}

	/**
	 * References.
	 *
	 * @param mixed $raw Raw.
	 * @return array|WP_Error Result.
	 */
	public static function references( mixed $raw ): array|WP_Error {
		if ( ! is_array( $raw ) || ! array_is_list( $raw ) || count( $raw ) > 100 ) {
			return self::invalid( 'references' );
		}
		$refs = array();
		foreach ( $raw as $ref ) {
			if ( ! is_array( $ref ) || array_diff( array_keys( $ref ), array( 'target_type', 'target_id' ) ) || ! in_array( $ref['target_type'] ?? null, array( 'project', 'task', 'note' ), true ) || ! self::positive_id( $ref['target_id'] ?? null ) ) {
				return self::invalid( 'references' );
			}
			$key          = $ref['target_type'] . ':' . (int) $ref['target_id'];
			$refs[ $key ] = array(
				'target_type'   => $ref['target_type'],
				'target_id'     => (int) $ref['target_id'],
				'relation_type' => 'related',
			);
		}
		ksort( $refs, SORT_STRING );
		return array_values( $refs );
	}

	/**
	 * Digest.
	 *
	 * @param array $normalized Normalized.
	 * @return string Result.
	 */
	public static function digest( array $normalized ): string {
		$copy = $normalized;
		unset( $copy['capture_id'] );
		if ( isset( $copy['sources'] ) ) {
			foreach ( $copy['sources'] as &$source ) {
				unset( $source['id'] );
			}
			unset( $source );
		}
		// Captures saved before empty titles became canonical used the old
		// fallback title in their digest; keep recognising those retries.
		if ( isset( $copy['title'] ) && '' === $copy['title'] ) {
			$excerpt = $copy['content_text'] ?? '';
			if ( '' === $excerpt ) {
				$excerpt = $copy['sources'][0]['title'] ?? '';
			}
			$copy['title'] = '' === $excerpt ? __( 'Untitled note', 'pandatask' ) : self::slice( $excerpt, 255 );
		}
		return hash( 'sha256', (string) wp_json_encode( $copy, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/**
	 * Positive id.
	 *
	 * @param mixed $value Value.
	 * @return bool Result.
	 */
	public static function positive_id( mixed $value ): bool {
		return ( is_int( $value ) || ( is_string( $value ) && preg_match( '/^[1-9][0-9]*$/D', $value ) ) ) && (int) $value > 0 && (int) $value <= 9007199254740991 && strlen( (string) $value ) <= 16;
	}

	/**
	 * Invalid.
	 *
	 * @param string $field Field.
	 * @return WP_Error Result.
	 */
	public static function invalid( string $field = '' ): WP_Error {
		$data = array( 'status' => 400 );
		if ( '' !== $field ) {
			$data['field'] = $field;
		}
		return new WP_Error( 'pandatask_note_invalid', __( 'Invalid note input.', 'pandatask' ), $data );
	}

	/**
	 * Plain html.
	 *
	 * @param string $text Text.
	 * @return string Result.
	 */
	private static function plain_html( string $text ): string {
		if ( '' === $text ) {
			return '';
		}
		$paragraphs = preg_split( '/\R{2,}/u', $text );
		return implode( '', array_map( static fn( string $part ): string => '<p>' . nl2br( esc_html( trim( $part ) ), false ) . '</p>', $paragraphs ) );
	}

	/**
	 * Utf8.
	 *
	 * @param string $value Value.
	 * @return bool Result.
	 */
	private static function utf8( string $value ): bool {
		return 1 === preg_match( '//u', $value );
	}

	/**
	 * Length.
	 *
	 * @param string $value Value.
	 * @return int Result.
	 */
	private static function length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : (int) preg_match_all( '/./us', $value );
	}

	/**
	 * Slice.
	 *
	 * @param string $value Value.
	 * @param int    $max Max.
	 * @return string Result.
	 */
	private static function slice( string $value, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max, 'UTF-8' ) : implode( '', array_slice( preg_split( '//u', $value, -1, PREG_SPLIT_NO_EMPTY ), 0, $max ) );
	}
}
