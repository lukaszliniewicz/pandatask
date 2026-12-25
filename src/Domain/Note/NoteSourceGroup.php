<?php
/**
 * The text a note was taken from.
 *
 * @package Pandatask
 */

namespace Pandatask\Domain\Note;

/** Gives notes from the same page, file or titled document the same key. */
final class NoteSourceGroup {
	public const KEY_PATTERN = '^[a-f0-9]{64}$';
	public const NONE        = array(
		'source_key'   => '',
		'source_title' => '',
		'source_url'   => '',
	);

	/** Query parameters that only say how a reader arrived. */
	private const TRACKING = '/^(utm_[a-z_]+|fbclid|gclid|dclid|msclkid|igshid|mc_cid|mc_eid)$/i';

	/**
	 * Name the group from the first source that identifies a text.
	 *
	 * @param array $sources Ordered normalised or stored sources.
	 * @return array{source_key:string,source_title:string,source_url:string} Note columns.
	 */
	public static function from_sources( array $sources ): array {
		foreach ( $sources as $source ) {
			$group = is_array( $source ) ? self::identify( $source ) : null;
			if ( null !== $group ) {
				return $group;
			}
		}
		return self::NONE;
	}

	/**
	 * Follow edited sources, unless the note was moved to another group.
	 *
	 * @param array $note Stored note.
	 * @param array $before Sources before the edit.
	 * @param array $after Sources after the edit.
	 * @return array Changed note columns.
	 */
	public static function follow( array $note, array $before, array $after ): array {
		$group = self::from_sources( $after );
		$moved = (string) ( $note['source_key'] ?? '' ) !== self::from_sources( $before )['source_key'];
		return $moved || self::of_note( $note ) === $group ? array() : $group;
	}

	/**
	 * Group columns of a stored note.
	 *
	 * @param array $note Stored note.
	 * @return array{source_key:string,source_title:string,source_url:string} Note columns.
	 */
	public static function of_note( array $note ): array {
		return array(
			'source_key'   => (string) ( $note['source_key'] ?? '' ),
			'source_title' => (string) ( $note['source_title'] ?? '' ),
			'source_url'   => (string) ( $note['source_url'] ?? '' ),
		);
	}

	/**
	 * Public form of a note's group.
	 *
	 * @param array $note Stored note.
	 * @return array{key:string,title:string,url:string}|null Group, or null for a note of its own.
	 */
	public static function project( array $note ): ?array {
		$group = self::of_note( $note );
		return '' === $group['source_key'] ? null : array(
			'key'   => $group['source_key'],
			'title' => $group['source_title'],
			'url'   => $group['source_url'],
		);
	}

	/**
	 * Identify one source: by web address, then file, then title.
	 *
	 * @param array $source Source.
	 * @return array{source_key:string,source_title:string,source_url:string}|null Group.
	 */
	private static function identify( array $source ): ?array {
		$url   = trim( (string) ( $source['url'] ?? '' ) );
		$title = self::line( (string) ( $source['title'] ?? '' ) );
		$file  = '';
		if ( 'pandatask-capture:v1' === ( $source['namespace'] ?? '' ) ) {
			$locator  = json_decode( (string) ( $source['locator_json'] ?? '' ), true );
			$observed = is_array( $locator ) && is_array( $locator['observation'] ?? null ) ? $locator['observation'] : array();
			$address  = trim( (string) ( $observed['document_uri'] ?? '' ) );
			if ( 1 === preg_match( '#^https?://#i', $address ) ) {
				$url = $address;
			}
			$file  = self::path( '' === $url && '' !== $address ? $address : (string) ( $observed['file_locator'] ?? '' ) );
			$title = self::document_title( $observed );
		} elseif ( '' === $url && '' !== (string) ( $source['external_id'] ?? '' ) ) {
			$external = (string) $source['namespace'] . ':' . $source['external_id'];
			return self::group( 'id:' . $external, '' === $title ? $external : $title );
		}
		if ( '' !== $url ) {
			return self::group( 'url:' . self::address( $url ), '' === $title ? (string) preg_replace( '#^https?://#i', '', $url ) : $title, $url );
		}
		if ( '' !== $file ) {
			return self::group( 'file:' . $file, '' === $title ? basename( $file ) : $title );
		}
		return '' === $title ? null : self::group( 'title:' . self::lower( $title ), $title );
	}

	/**
	 * Build the note columns.
	 *
	 * @param string $identity Canonical identity.
	 * @param string $title Readable name.
	 * @param string $url Web address, if any.
	 * @return array{source_key:string,source_title:string,source_url:string} Note columns.
	 */
	private static function group( string $identity, string $title, string $url = '' ): array {
		return array(
			'source_key'   => hash( 'sha256', $identity ),
			'source_title' => self::clip( $title, 255 ),
			'source_url'   => strlen( $url ) > 2048 ? '' : $url,
		);
	}

	/**
	 * Drop the parts of a web address that do not name another text.
	 *
	 * @param string $url HTTP address.
	 * @return string Comparable address.
	 */
	private static function address( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return $url;
		}
		$query    = array_filter(
			explode( '&', (string) ( $parts['query'] ?? '' ) ),
			static fn( string $pair ): bool => '' !== $pair && 1 !== preg_match( self::TRACKING, explode( '=', $pair, 2 )[0] )
		);
		$fragment = (string) ( $parts['fragment'] ?? '' );
		// Some sites keep the page itself behind "#/" or "#!"; elsewhere it is a place on the page.
		$route = 1 === preg_match( '#^[/!]#', $fragment ) ? '#' . $fragment : '';
		return (string) preg_replace( '/^www\./', '', strtolower( $parts['host'] ) )
			. ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' )
			. rtrim( (string) ( $parts['path'] ?? '' ), '/' )
			. ( $query ? '?' . implode( '&', $query ) : '' )
			. $route;
	}

	/**
	 * Path of a local document.
	 *
	 * @param string $value File address or path.
	 * @return string Decoded path.
	 */
	private static function path( string $value ): string {
		if ( 1 === preg_match( '#^file://(?:localhost)?(/[^?\#]*)#i', $value, $match ) ) {
			return rawurldecode( $match[1] );
		}
		return str_starts_with( $value, '/' ) ? $value : '';
	}

	/**
	 * Title of the observed document. A window title often ends with the name of its application.
	 *
	 * @param array $observed Observation.
	 * @return string Title.
	 */
	private static function document_title( array $observed ): string {
		$title = self::line( (string) ( $observed['document_title'] ?? '' ) );
		if ( '' !== $title ) {
			return $title;
		}
		$window      = self::line( (string) ( $observed['window'] ?? '' ) );
		$application = self::line( (string) ( $observed['application'] ?? '' ) );
		if ( '' !== $application && 1 === preg_match( '/^(.*\S)\s+[-\x{2013}\x{2014}]\s+(\S.*?)$/u', $window, $match ) && str_contains( self::lower( $match[2] ), self::lower( $application ) ) ) {
			return $match[1];
		}
		return $window;
	}

	/**
	 * One readable line.
	 *
	 * @param string $value Value.
	 * @return string Line.
	 */
	private static function line( string $value ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
	}

	/**
	 * Lower case for comparison.
	 *
	 * @param string $value Value.
	 * @return string Value.
	 */
	private static function lower( string $value ): string {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	/**
	 * First characters of a value.
	 *
	 * @param string $value Value.
	 * @param int    $max Maximum characters.
	 * @return string Value.
	 */
	private static function clip( string $value, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max, 'UTF-8' ) : implode( '', array_slice( (array) preg_split( '//u', $value, -1, PREG_SPLIT_NO_EMPTY ), 0, $max ) );
	}
}
