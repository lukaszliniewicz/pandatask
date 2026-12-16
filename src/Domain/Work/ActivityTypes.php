<?php

namespace Pandatask\Domain\Work;

final class ActivityTypes {

    private const TYPES = array(
        'meeting'        => 'Meeting',
        'call'           => 'Call',
        'correspondence' => 'Email / messages',
        'research'       => 'Research',
        'writing'        => 'Writing / documents',
        'development'    => 'Development',
        'planning'       => 'Planning / coordination',
        'administration' => 'Administration',
        'event'          => 'Event / representation',
        'travel'         => 'Travel',
        'other'          => 'Other',
    );

	/**
	 * Built-in labels translated at display time; keys stay stable.
	 *
	 * @return array<string,string>
	 */
	private static function labels(): array {
		return array(
			'meeting'        => __( 'Meeting', 'pandatask' ),
			'call'           => __( 'Call', 'pandatask' ),
			'correspondence' => __( 'Email / messages', 'pandatask' ),
			'research'       => __( 'Research', 'pandatask' ),
			'writing'        => __( 'Writing / documents', 'pandatask' ),
			'development'    => __( 'Development', 'pandatask' ),
			'planning'       => __( 'Planning / coordination', 'pandatask' ),
			'administration' => __( 'Administration', 'pandatask' ),
			'event'          => __( 'Event / representation', 'pandatask' ),
			'travel'         => __( 'Travel', 'pandatask' ),
			'other'          => __( 'Other', 'pandatask' ),
		);
	}

    public static function all() {
		return self::labels();
    }

    public static function isValid( $activity_type ) {
        return is_string( $activity_type ) && array_key_exists( $activity_type, self::TYPES );
    }

    public static function label( $activity_type ) {
		$labels = self::labels();
		return $labels[ $activity_type ] ?? '';
	}

	/**
	 * Canonical unstored label for a built-in type.
	 *
	 * @param string $activity_type Activity type key.
	 * @return string
	 */
	public static function default_label( $activity_type ) {
        return self::TYPES[ $activity_type ] ?? '';
    }
}
