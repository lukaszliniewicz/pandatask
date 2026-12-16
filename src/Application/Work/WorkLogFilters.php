<?php
/**
 * Validated personal and shared work-log selections.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Work;

use WP_Error;

/** Normalize optional selection values before constructing SQL. */
final class WorkLogFilters {
	/**
	 * Normalize a caller's selection without discarding invalid values.
	 *
	 * @param array $raw Optional selection fields.
	 * @return array|WP_Error Validated fields or a bad-request error.
	 */
	public static function normalize( array $raw ) {
		$normalized = array();
		$enums      = array(
			'capacity'          => array( 'paid', 'volunteer', 'other', 'unspecified' ),
			'kind'              => array( 'entry', 'residual' ),
			'sort_by'           => array( 'work_date', 'duration_seconds', 'title', 'activity_type' ),
			'order'             => array( 'asc', 'desc' ),
			'breakdown_sort_by' => array( 'duration_seconds', 'name' ),
			'breakdown_order'   => array( 'asc', 'desc' ),
		);
		$fields     = array_merge( array( 'search', 'activity_type', 'board_name', 'category_id', 'project_id', 'work_area_id' ), array_keys( $enums ) );
		foreach ( $fields as $field ) {
			if ( ! array_key_exists( $field, $raw ) || null === $raw[ $field ] || '' === $raw[ $field ] ) {
				continue;
			}
			$value = $raw[ $field ];
			if ( in_array( $field, array( 'category_id', 'project_id', 'work_area_id' ), true ) ) {
				if ( ( ! is_int( $value ) && ! is_string( $value ) ) || ! preg_match( '/^[1-9][0-9]*$/D', (string) $value ) || false === filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) ) {
					return self::invalid();
				}
				$normalized[ $field ] = (int) $value;
				continue;
			}
			if ( ! is_string( $value ) ) {
				return self::invalid();
			}
			$value = trim( $value );
			if ( '' === $value ) {
				continue;
			}
			if ( isset( $enums[ $field ] ) && ! in_array( $value, $enums[ $field ], true ) ) {
				return self::invalid();
			}
			$length = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : preg_match_all( '/./us', $value );
			if ( 'search' === $field && ( false === $length || $length > 200 ) ) {
				return self::invalid();
			}
			if ( 'activity_type' === $field && ( strlen( $value ) > 32 || ! preg_match( '/^[a-z0-9_\-]+$/D', $value ) ) ) {
				return self::invalid();
			}
			if ( 'board_name' === $field ) {
				if ( false === $length || $length > 191 ) {
					return self::invalid();
				}
				$value = sanitize_text_field( $value );
				if ( '' === $value ) {
					continue;
				}
			}
			$normalized[ $field ] = $value;
		}
		return $normalized;
	}

	/**
	 * Invalid selection response.
	 *
	 * @return WP_Error Invalid selection response.
	 */
	private static function invalid() {
		return new WP_Error( 'rest_invalid_param', __( 'Invalid work-log filter.', 'pandatask' ), array( 'status' => 400 ) );
	}
}
