<?php
/**
 * Publication projection for private desktop observations.
 *
 * @package Pandatask
 */

namespace Pandatask\Domain\Capture;

/** Keeps explicitly observed device context out of default board snapshots. */
final class DesktopSourcePrivacy {

	/**
	 * Remove device context while retaining source identity and quotation.
	 *
	 * @param array $source Canonical source row.
	 * @param bool  $include_device_context Explicit publication choice.
	 * @return array Projected source row.
	 */
	public static function project( array $source, bool $include_device_context ): array {
		if ( $include_device_context || 'pandatask-capture:v1' !== ( $source['namespace'] ?? '' ) ) {
			return $source;
		}
		$locator = json_decode( (string) ( $source['locator_json'] ?? '{}' ), true );
		// Rebuild an allowlist rather than preserving unknown device fields from
		// a future producer or an unvalidated manual-source edit.
		$observation = is_array( $locator ) && is_array( $locator['observation'] ?? null ) ? $locator['observation'] : array();
		$safe        = array_intersect_key( $observation, array_flip( array( 'version', 'method', 'observed_at_ms', 'producer', 'producer_version' ) ) );
		foreach ( array( 'application', 'window', 'document_title', 'document_uri', 'file_locator' ) as $field ) {
			$safe[ $field ] = null;
		}
		$source['title']        = '';
		$source['locator_json'] = (string) wp_json_encode(
			array(
				'created_at_ms'         => $locator['created_at_ms'] ?? null,
				'observation'           => (object) $safe,
				'excerpt_truncated'     => (bool) ( $locator['excerpt_truncated'] ?? false ),
				'device_context_shared' => false,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		return $source;
	}
}
