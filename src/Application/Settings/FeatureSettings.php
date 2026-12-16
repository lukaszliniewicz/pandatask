<?php

namespace Pandatask\Application\Settings;

/**
 * Canonical application feature settings.
 */
final class FeatureSettings {

    const OPTION_NAME = 'pandatask_feature_settings';

	/**
	 * Optional site-wide purpose taxonomy, separate from work type and board
	 * categories. Disabled by default; hiding it never deletes classifications.
	 *
	 * @return bool Whether enabled.
	 */
	public function workAreasEnabled() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Public feature-settings API.
		$settings = get_option( self::OPTION_NAME, array() );
		$enabled  = is_array( $settings ) && ! empty( $settings['work_areas_enabled'] );
		return function_exists( 'apply_filters' )
			? (bool) apply_filters( 'pandatask_work_areas_enabled', $enabled, $settings )
			: (bool) $enabled;
	}

	/**
	 * Display name of the optional purpose dimension.
	 *
	 * @return string Configured and bounded label.
	 */
	public function workAreaLabel() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- Public feature-settings API.
        $settings = get_option( self::OPTION_NAME, array() );
		$label    = is_array( $settings ) ? trim( (string) ( $settings['work_area_label'] ?? '' ) ) : '';
		$label    = function_exists( 'mb_substr' ) ? mb_substr( $label, 0, 60 ) : substr( $label, 0, 60 );
		return '' === $label ? __( 'Work area', 'pandatask' ) : $label;
	}

    /**
     * Work logging is enabled by default for backwards compatibility.
     *
     * @return bool
     */
	public function workLogEnabled() {
		$settings = get_option( self::OPTION_NAME, array() );
        $enabled  = ! is_array( $settings ) || ! array_key_exists( 'work_log_enabled', $settings )
            ? true
            : (bool) $settings['work_log_enabled'];

        if ( function_exists( 'apply_filters' ) ) {
            $enabled = apply_filters( 'pandatask_work_log_enabled', $enabled, $settings );
        }

        return (bool) $enabled;
    }
}
