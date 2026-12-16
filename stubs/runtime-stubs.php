<?php

if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
    define( 'MINUTE_IN_SECONDS', 60 );
}

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
    define( 'HOUR_IN_SECONDS', 3600 );
}

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
    define( 'DAY_IN_SECONDS', 86400 );
}

if ( ! defined( 'YEAR_IN_SECONDS' ) ) {
    define( 'YEAR_IN_SECONDS', 31536000 );
}

if ( ! defined( 'ABSPATH' ) ) {
    define( 'ABSPATH', '/' );
}

if ( ! defined( 'ARRAY_A' ) ) {
    define( 'ARRAY_A', 'ARRAY_A' );
}

if ( ! defined( 'PANDAT69_PLUGIN_DIR' ) ) {
    define( 'PANDAT69_PLUGIN_DIR', dirname( __DIR__ ) . '/' );
}

if ( ! defined( 'PANDAT69_PLUGIN_URL' ) ) {
    define( 'PANDAT69_PLUGIN_URL', 'https://example.test/' );
}

if ( ! defined( 'PANDAT69_VERSION' ) ) {
    define( 'PANDAT69_VERSION', 'test' );
}

if ( ! class_exists( 'WP_CLI' ) ) {
    class WP_CLI {
        public static function add_command( $name, $callable ) {}
        public static function warning( $message ) {}
        public static function error( $message, $exit = true ) {}
        public static function line( $message ) {}
    }
}
