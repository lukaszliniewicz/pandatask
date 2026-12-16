<?php

namespace Pandatask\Domain\Project;

use WP_Error;

final class ProjectHierarchy {

    public static function normalizeParentId( $value ) {
        if ( null === $value ) {
            return null;
        }

        if ( is_int( $value ) && $value > 0 ) {
            return $value;
        }

        if ( is_string( $value ) && preg_match( '/^[0-9]+$/D', $value ) ) {
            $digits = ltrim( $value, '0' );
            if ( '' !== $digits ) {
                $parsed = filter_var( $digits, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
                if ( false !== $parsed ) {
                    return $parsed;
                }
            }
        }

		return new WP_Error( 'invalid_parent_project', __( 'Parent project must be a positive integer or null.', 'pandatask' ), array( 'status' => 422 ) );
    }
}
