<?php
/**
 * Immutable desktop capture protocol validation.
 *
 * @package Pandatask
 */

namespace Pandatask\Domain\Capture;

use WP_Error;

/** Validates exact wire bytes without sanitizing immutable identities. */
final class CaptureManifest {
	public const CHUNK_BYTES     = 1048576;
	public const MAX_MEDIA_BYTES = 536870912;

	/**
	 * Parse and validate an immutable manifest.
	 *
	 * @param string $raw Exact JSON bytes.
	 * @param string $digest Advertised digest.
	 * @return array|WP_Error Validated manifest.
	 */
	public static function parse( string $raw, string $digest ): array|WP_Error {
		if ( strlen( $raw ) > 393216 ) {
			return self::error( 'oversized', 413 );
		}
		if ( ! self::digest( $digest ) || ! hash_equals( hash( 'sha256', $raw ), $digest ) ) {
			return self::error( 'digest', 400 );
		}
		$value = json_decode( $raw );
		if ( JSON_ERROR_NONE !== json_last_error() || ! $value instanceof \stdClass || ! self::integer_numbers( $value ) ) {
			return self::error( 'manifest', 400 );
		}
		$m        = (array) $value;
		$required = array( 'protocol_version', 'capture_id', 'kind', 'created_at_ms', 'text', 'observation', 'parent_capture_id', 'parent_note_version', 'assets' );
		$optional = array( 'title', 'destination', 'client_name', 'content_format' );
		if ( array_diff( array_keys( $m ), array_merge( $required, $optional ) ) || array_diff( $required, array_keys( $m ) ) ) {
			return self::error( 'manifest', 400 );
		}
		if ( 1 !== $m['protocol_version'] ) {
			return self::error( 'protocol', 426 );
		}
		if ( null !== $m['observation'] && ! self::observation( $m['observation'] ) ) {
			return self::error( 'observation', 400 );
		}
		if ( strlen( $raw ) > 131072 && ! isset( $m['observation']->excerpt ) ) {
			return self::error( 'oversized', 413 );
		}
		if ( ! self::uuid( $m['capture_id'] ) || ! self::milliseconds( $m['created_at_ms'] ) || ! self::plain( $m['text'], 65536 ) || ! in_array( $m['kind'], array( 'text', 'selection', 'audio', 'screenshot', 'annotation' ), true ) || ! is_array( $m['assets'] ) || count( $m['assets'] ) > 20 ) {
			return self::error( 'manifest', 400 );
		}
		if ( array_key_exists( 'title', $m ) && ! self::label( $m['title'], 255 ) ) {
			return self::error( 'manifest', 400 );
		}
		if ( array_key_exists( 'client_name', $m ) && ! self::label( $m['client_name'], 64 ) ) {
			return self::error( 'manifest', 400 );
		}
		if ( array_key_exists( 'destination', $m ) && 'task' !== $m['destination'] ) {
			return self::error( 'manifest', 400 );
		}
		if ( array_key_exists( 'content_format', $m ) && 'markdown' !== $m['content_format'] ) {
			return self::error( 'manifest', 400 );
		}
		$has_title       = array_key_exists( 'title', $m );
		$has_destination = array_key_exists( 'destination', $m );
		$has_client_name = array_key_exists( 'client_name', $m );
		$has_text        = 1 === preg_match( '/\S/u', $m['text'] );
		if ( 'annotation' === $m['kind'] && ( $has_title || $has_destination || $has_client_name || array_key_exists( 'content_format', $m ) ) ) {
			return self::error( 'manifest', 400 );
		}
		if ( 'audio' === $m['kind'] && $has_destination ) {
			return self::error( 'manifest', 400 );
		}
		if ( 'screenshot' === $m['kind'] && $has_destination && ! $has_title && ! $has_text ) {
			return self::error( 'manifest', 400 );
		}
		if ( 'annotation' === $m['kind'] ) {
			if ( ! self::uuid( $m['parent_capture_id'] ) || $m['parent_capture_id'] === $m['capture_id'] || ! is_int( $m['parent_note_version'] ) || $m['parent_note_version'] < 1 || $m['parent_note_version'] > 9007199254740991 ) {
				return self::error( 'manifest', 400 );
			}
		} elseif ( null !== $m['parent_capture_id'] || null !== $m['parent_note_version'] ) {
			return self::error( 'manifest', 400 );
		}
		$total = 0;
		$ids   = array();
		foreach ( $m['assets'] as &$asset ) {
			if ( ! $asset instanceof \stdClass || ! self::asset( (array) $asset ) || isset( $ids[ $asset->asset_id ] ) ) {
				return self::error( 'asset', 400 );
			}
			$asset                     = (array) $asset;
			$ids[ $asset['asset_id'] ] = true;
			$total                    += $asset['byte_length'];
		}
		unset( $asset );
		if ( $total > self::MAX_MEDIA_BYTES ) {
			return self::error( 'oversized', 413 );
		}
		if ( in_array( $m['kind'], array( 'text', 'selection' ), true ) && ( ! $has_text || $m['assets'] ) ) {
			return self::error( 'manifest', 400 );
		}
		if ( in_array( $m['kind'], array( 'audio', 'screenshot' ), true ) && ( 1 !== count( $m['assets'] ) || $m['assets'][0]['kind'] !== $m['kind'] ) ) {
			return self::error( 'manifest', 400 );
		}
		if ( 'annotation' === $m['kind'] && ( count( $m['assets'] ) > 1 || ( $m['assets'] && 'audio' !== $m['assets'][0]['kind'] ) || ( ! $has_text && ! $m['assets'] ) ) ) {
			return self::error( 'manifest', 400 );
		}
		return $m;
	}

	/**
	 * Build canonical manual source input, preserving full observation context.
	 *
	 * @param array $manifest Validated manifest.
	 * @return array Source input.
	 */
	public static function source( array $manifest ): array {
		$observation = null === $manifest['observation'] ? null : clone $manifest['observation'];
		$excerpt     = $observation->excerpt ?? $manifest['text'];
		if ( null !== $observation ) {
			unset( $observation->excerpt );
		}
		$chars   = preg_split( '//u', $excerpt, -1, PREG_SPLIT_NO_EMPTY );
		$locator = array( 'created_at_ms' => $manifest['created_at_ms'] );
		if ( array_key_exists( 'client_name', $manifest ) ) {
			$locator['client_name'] = $manifest['client_name'];
		}
		$locator['observation']       = $observation;
		$locator['excerpt_truncated'] = count( $chars ) > 50000;
		return array(
			'kind'        => 'manual',
			'namespace'   => 'pandatask-capture:v1',
			'external_id' => $manifest['capture_id'],
			'excerpt'     => implode( '', array_slice( $chars, 0, 50000 ) ),
			'locator'     => (object) $locator,
			'captured_at' => gmdate( 'Y-m-d\TH:i:s\Z', intdiv( $manifest['created_at_ms'], 1000 ) ),
		);
	}

	/**
	 * Validate a canonical UUID.
	 *
	 * @param mixed $value Value.
	 * @return bool Validity.
	 */
	public static function uuid( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $value );
	}

	/**
	 * Validate a digest.
	 *
	 * @param string $value Value.
	 * @return bool Validity.
	 */
	public static function digest( string $value ): bool {
		return 1 === preg_match( '/^[a-f0-9]{64}$/D', $value );
	}

	/**
	 * Stable privacy-safe protocol error.
	 *
	 * @param string $code Machine suffix.
	 * @param int    $status HTTP status.
	 * @return WP_Error Error.
	 */
	public static function error( string $code, int $status ): WP_Error {
		return new WP_Error( 'pandatask_capture_' . $code, __( 'Capture request could not be completed.', 'pandatask' ), array( 'status' => $status ) );
	}

	/**
	 * Check exact object fields.
	 *
	 * @param array $value Object.
	 * @param array $keys Keys.
	 * @return bool Validity.
	 */
	private static function fields( array $value, array $keys ): bool {
		return count( $value ) === count( $keys ) && ! array_diff( array_keys( $value ), $keys );
	}

	/**
	 * Check plain bounded UTF-8.
	 *
	 * @param mixed $value Value.
	 * @param int   $bytes Maximum bytes.
	 * @return bool Validity.
	 */
	private static function plain( mixed $value, int $bytes ): bool {
		return is_string( $value ) && strlen( $value ) <= $bytes && ! str_contains( $value, "\0" ) && 1 === preg_match( '//u', $value );
	}

	/**
	 * Check one single-line plain-text label.
	 *
	 * @param mixed $value Value.
	 * @param int   $max Maximum Unicode characters.
	 * @return bool Validity.
	 */
	private static function label( mixed $value, int $max ): bool {
		if ( ! is_string( $value ) || 1 !== preg_match( '//u', $value ) || 1 !== preg_match( '/\S/u', $value ) || 1 === preg_match( '/[\p{Cc}\p{Zl}\p{Zp}]/u', $value ) ) {
			return false;
		}
		$characters = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : (int) preg_match_all( '/./us', $value );
		return $characters <= $max;
	}

	/**
	 * Check safe integer milliseconds.
	 *
	 * @param mixed $value Value.
	 * @return bool Validity.
	 */
	private static function milliseconds( mixed $value ): bool {
		return is_int( $value ) && $value >= 0 && $value <= 253402300799999;
	}

	/**
	 * Reject floating point values recursively.
	 *
	 * @param mixed $value Value.
	 * @return bool Validity.
	 */
	private static function integer_numbers( mixed $value ): bool {
		if ( is_float( $value ) ) {
			return false;
		}
		if ( is_array( $value ) || $value instanceof \stdClass ) {
			foreach ( (array) $value as $child ) {
				if ( ! self::integer_numbers( $child ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Validate observation context without fetching any URI.
	 *
	 * @param mixed $value Observation.
	 * @return bool Validity.
	 */
	private static function observation( mixed $value ): bool {
		if ( ! $value instanceof \stdClass ) {
			return false;
		}
		$o      = (array) $value;
		$fields = array( 'version', 'method', 'observed_at_ms', 'producer', 'producer_version', 'application', 'window', 'document_title', 'document_uri', 'file_locator' );
		if ( array_key_exists( 'excerpt', $o ) ) {
			$fields[] = 'excerpt';
			if ( ! in_array( $o['method'] ?? null, array( 'accessibility', 'primary' ), true ) || ! self::plain( $o['excerpt'], 65536 ) || 1 !== preg_match( '/\S/u', $o['excerpt'] ) ) {
				return false;
			}
		} elseif ( 'primary' === ( $o['method'] ?? null ) ) {
			return false;
		}
		if ( ! self::fields( $o, $fields ) || 1 !== $o['version'] || 'pandatask-capture' !== $o['producer'] || ! self::milliseconds( $o['observed_at_ms'] ) || ! in_array( $o['method'], array( 'accessibility', 'primary', 'paste', 'legacy_import' ), true ) || ! self::plain( $o['producer_version'], 128 ) ) {
			return false;
		}
		foreach ( array( 'application', 'window', 'document_title', 'document_uri', 'file_locator' ) as $field ) {
			if ( null !== $o[ $field ] && ( ! self::plain( $o[ $field ], in_array( $field, array( 'document_uri', 'file_locator' ), true ) ? 2048 : 1024 ) || 'paste' === $o['method'] ) ) {
				return false;
			}
		}
		if ( null !== $o['document_uri'] ) {
			$uri = wp_parse_url( $o['document_uri'] );
			if ( ! is_array( $uri ) || isset( $uri['user'] ) || isset( $uri['pass'] ) || preg_match( '/[\x00-\x20\x7f]/', $o['document_uri'] ) ) {
				return false;
			}
			$scheme = strtolower( $uri['scheme'] ?? '' );
			if ( 'file' === $scheme ) {
				if ( ! str_starts_with( $uri['path'] ?? '', '/' ) || ! in_array( strtolower( $uri['host'] ?? '' ), array( '', 'localhost' ), true ) ) {
					return false;
				}
			} elseif ( ! in_array( $scheme, array( 'http', 'https' ), true ) || empty( $uri['host'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Validate a media descriptor.
	 *
	 * @param array $a Descriptor.
	 * @return bool Validity.
	 */
	private static function asset( array $a ): bool {
		if ( ! self::fields( $a, array( 'asset_id', 'kind', 'mime_type', 'filename', 'byte_length', 'sha256', 'width', 'height', 'duration_ms', 'sample_rate', 'channels' ) ) || ! self::uuid( $a['asset_id'] ) || ! is_string( $a['sha256'] ) || ! self::digest( $a['sha256'] ) || ! self::plain( $a['filename'], 255 ) || ! is_int( $a['byte_length'] ) || $a['byte_length'] <= 0 ) {
			return false;
		}
		if ( 'screenshot' === $a['kind'] ) {
			return in_array( $a['mime_type'], array( 'image/png', 'image/jpeg', 'image/webp' ), true ) && $a['byte_length'] <= 5242880 && is_int( $a['width'] ) && is_int( $a['height'] ) && min( $a['width'], $a['height'] ) > 0 && max( $a['width'], $a['height'] ) <= 8192 && $a['width'] * $a['height'] <= 32000000 && null === $a['duration_ms'] && null === $a['sample_rate'] && null === $a['channels'];
		}
		return 'audio' === $a['kind'] && 'audio/wav' === $a['mime_type'] && $a['byte_length'] <= 125829120 && null === $a['width'] && null === $a['height'] && is_int( $a['duration_ms'] ) && $a['duration_ms'] >= 0 && $a['duration_ms'] <= 300000 && is_int( $a['sample_rate'] ) && $a['sample_rate'] >= 8000 && $a['sample_rate'] <= 192000 && 1 === $a['channels'];
	}
}
