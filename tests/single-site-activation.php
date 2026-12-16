<?php
/**
 * D25 / P10s-03 / P10s-04: Pandatask refuses network activation on a
 * multisite network and keeps single-site and per-site activation unchanged.
 *
 * Run with: php tests/single-site-activation.php
 */

namespace Pandatask\Infrastructure\Setup {
	final class DatabaseLifecycle {
		public static function activate() {
			$GLOBALS['q27b_calls'][] = 'database';
		}
	}
}

namespace Pandatask\Bootstrap {
	final class FrontendRegistrar {
		public function addRewriteRules() {
			$GLOBALS['q27b_calls'][] = 'rewrite';
		}
	}

	final class CronRegistrar {
		public function registerSchedulers() {
			$GLOBALS['q27b_calls'][] = 'cron';
		}

		public function initializeDeadlineNotifications() {
			$GLOBALS['q27b_calls'][] = 'deadlines';
		}
	}
}

namespace Pandatask\Infrastructure\Notifications {
	final class DeadlineNotificationHandler {
		public static function deactivate() {}
	}
}

namespace {
	$GLOBALS['q27b_multisite'] = false;
	$GLOBALS['q27b_calls']     = array();
	$GLOBALS['q27b_died']      = null;

	function is_multisite() { return ! empty( $GLOBALS['q27b_multisite'] ); }
	function __( $text, $domain = null ) { unset( $domain ); return $text; }
	function esc_html__( $text, $domain = null ) { return htmlspecialchars( (string) __( $text, $domain ), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ); }
	function wp_die( $message = '', $title = '', $args = array() ) {
		$GLOBALS['q27b_died'] = array( 'message' => $message, 'title' => $title, 'args' => $args );
		throw new RuntimeException( 'wp_die' );
	}
	function flush_rewrite_rules() { $GLOBALS['q27b_calls'][] = 'flush'; }

	require_once dirname( __DIR__ ) . '/src/Plugin.php';

	$failures = array();
	$assert = static function ( $condition, $message ) use ( &$failures ) {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};
	$run = static function ( $network_wide ) {
		$GLOBALS['q27b_calls'] = array();
		$GLOBALS['q27b_died']  = null;
		try {
			\Pandatask\Plugin::activate( $network_wide );
		} catch ( RuntimeException $error ) {
			if ( 'wp_die' !== $error->getMessage() ) {
				throw $error;
			}
		}
		return array(
			'calls' => $GLOBALS['q27b_calls'],
			'died'  => $GLOBALS['q27b_died'],
		);
	};
	$expected_activation = array( 'database', 'rewrite', 'cron', 'deadlines', 'flush' );

	// Single site: unchanged activation.
	$GLOBALS['q27b_multisite'] = false;
	$single = $run( false );
	$assert( null === $single['died'], 'Single-site activation must not call wp_die.' );
	$assert( $expected_activation === $single['calls'], 'Single-site activation must create tables, rewrite rules, cron and flush.' );

	// Multisite per-site activation stays allowed.
	$GLOBALS['q27b_multisite'] = true;
	$per_site = $run( false );
	$assert( null === $per_site['died'], 'Per-site activation on multisite must be allowed.' );
	$assert( $expected_activation === $per_site['calls'], 'Per-site activation on multisite must run the normal activation steps.' );

	// Multisite network-wide activation is refused before anything is created.
	$network = $run( true );
	$assert( null !== $network['died'], 'Network-wide activation on multisite must stop with wp_die.' );
	if ( null !== $network['died'] ) {
		$message = (string) ( $network['died']['message'] ?? '' );
		$assert( false !== strpos( $message, 'works on single sites' ), 'The refusal must say Pandatask works on single sites; got: ' . $message );
		$assert( false !== strpos( $message, 'can be activated per site' ), 'The refusal must say it can be activated per site; got: ' . $message );
		$assert( 403 === (int) ( $network['died']['args']['response'] ?? 0 ), 'The network-activation refusal must use HTTP 403.' );
	}
	$assert( array() === $network['calls'], 'Refused network-wide activation must create no tables, options, cron or rewrite rules; got ' . json_encode( $network['calls'] ) . '.' );

	// Single site with the flag set still follows the single-site path.
	$GLOBALS['q27b_multisite'] = false;
	$single_flag = $run( true );
	$assert( null === $single_flag['died'] && $expected_activation === $single_flag['calls'], 'A single site must keep normal activation even if the flag is passed.' );

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
		exit( 1 );
	}

	echo "Single-site activation checks passed.\n";
}
