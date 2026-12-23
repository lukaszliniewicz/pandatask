<?php
/** Synthetic desktop-capture privacy and scheduler checks; no live database. */
declare(strict_types=1);

namespace {
	final class WP_Error {
		public function __construct( public string $code, public string $message = '', public array $data = array() ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
	}

	final class WP_User {
		public function __construct( public int $ID, public string $user_email = 'capture@example.test' ) {}
	}

	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
	function __( string $value, string $domain = '' ): string { return $value; }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	function add_filter( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): void { $GLOBALS['capture_privacy_hooks'][ $hook ] = $callback; }
	function add_action( string $hook, mixed $callback, int $priority = 10, int $accepted_args = 1 ): void { $GLOBALS['capture_privacy_hooks'][ $hook ] = array( $callback, $accepted_args ); }
	function do_action( string $hook, mixed ...$args ): void { $GLOBALS['capture_privacy_signals'][] = array( $hook, $args ); }
	function get_user_by( string $field, string $value ): WP_User|false { return $GLOBALS['capture_privacy_users'][ $value ] ?? false; }
	function get_userdata( int $user_id ): WP_User|false { return $GLOBALS['capture_privacy_existing_users'][ $user_id ] ?? false; }
	function get_option( string $option, mixed $default = false ): mixed { return $GLOBALS['capture_privacy_options'][ $option ] ?? $default; }
	function update_option( string $option, mixed $value, ?bool $autoload = null ): bool {
		$GLOBALS['capture_privacy_options'][ $option ] = $value;
		$GLOBALS['capture_privacy_autoload'][ $option ] = $autoload;
		return true;
	}
	function wp_next_scheduled( string $hook, array $args = array() ): int|false {
		foreach ( $GLOBALS['capture_privacy_events'] as $event ) {
			if ( $event['hook'] === $hook && $event['args'] === $args ) { return $event['timestamp']; }
		}
		return false;
	}
	function wp_schedule_single_event( int $timestamp, string $hook, array $args = array(), bool $wp_error = false ): bool|WP_Error {
		if ( false !== wp_next_scheduled( $hook, $args ) ) { return false; }
		$GLOBALS['capture_privacy_events'][] = array( 'timestamp' => $timestamp, 'recurrence' => false, 'hook' => $hook, 'args' => $args );
		return true;
	}
	function wp_schedule_event( int $timestamp, string $recurrence, string $hook, array $args = array(), bool $wp_error = false ): bool|WP_Error {
		if ( false !== wp_next_scheduled( $hook, $args ) ) { return false; }
		$GLOBALS['capture_privacy_events'][] = array( 'timestamp' => $timestamp, 'recurrence' => $recurrence, 'hook' => $hook, 'args' => $args );
		return true;
	}
	function wp_unschedule_hook( string $hook, bool $wp_error = false ): int|false|WP_Error {
		$before = count( $GLOBALS['capture_privacy_events'] );
		$GLOBALS['capture_privacy_events'] = array_values( array_filter( $GLOBALS['capture_privacy_events'], static fn( array $event ): bool => $event['hook'] !== $hook ) );
		return $before - count( $GLOBALS['capture_privacy_events'] );
	}
	function wp_clear_scheduled_hook( string $hook, array $args = array(), bool $wp_error = false ): int|false|WP_Error { return wp_unschedule_hook( $hook, $wp_error ); }
	function flush_rewrite_rules( bool $hard = true ): void {}

	final class CapturePrivacyWpdb {
		public string $last_error = '';
		public string $prefix = 'synthetic_';
		public bool $busy = false;
		public bool $fail_get_lock = false;
		public bool $fail_release = false;
		public bool $locked = false;
		public array $queries = array();

		public function prepare( string $sql, mixed ...$args ): string {
			return (string) json_encode( array( $sql, $args ) );
		}

		public function get_var( string $prepared ): string|false|null {
			[$sql, $args] = json_decode( $prepared, true );
			$this->queries[] = array( $sql, $args );
			$this->last_error = '';
			if ( str_contains( $sql, 'GET_LOCK' ) ) {
				if ( $this->fail_get_lock ) { $this->last_error = 'Synthetic SQL failure'; return null; }
				if ( $this->busy || $this->locked ) { return '0'; }
				$this->locked = true;
				return '1';
			}
			if ( str_contains( $sql, 'RELEASE_LOCK' ) ) {
				if ( $this->fail_release ) { $this->last_error = 'Synthetic SQL failure'; return null; }
				if ( ! $this->locked ) { return '0'; }
				$this->locked = false;
				return '1';
			}
			$this->last_error = 'Unimplemented fixture query';
			return null;
		}
	}

	function check_capture_privacy( bool $condition, string $message ): void {
		$GLOBALS['capture_privacy_checks']++;
		if ( ! $condition ) { throw new RuntimeException( $message ); }
	}

	define( 'DB_NAME', 'synthetic_capture_privacy' );
	define( 'ARRAY_A', 'ARRAY_A' );
	$GLOBALS['wpdb'] = new CapturePrivacyWpdb();
	$GLOBALS['capture_privacy_hooks'] = array();
	$GLOBALS['capture_privacy_signals'] = array();
	$GLOBALS['capture_privacy_users'] = array( 'capture@example.test' => new WP_User( 17 ) );
	$GLOBALS['capture_privacy_options'] = array();
	$GLOBALS['capture_privacy_autoload'] = array();
	$GLOBALS['capture_privacy_events'] = array();
	$GLOBALS['capture_privacy_checks'] = 0;

	require dirname( __DIR__ ) . '/vendor/autoload.php';
}

namespace {
	use Pandatask\Infrastructure\Privacy\CapturePrivacyRegistrar;
	use Pandatask\Infrastructure\Scheduler\CaptureMaintenanceRegistrar;

	$fixture = file_get_contents( dirname( __DIR__ ) . '/desktop/contracts/text-v1.json' );
	if ( ! is_string( $fixture ) ) { throw new RuntimeException( 'Missing frozen text capture fixture.' ); }
	$manifest = json_decode( $fixture, true );
	if ( ! is_array( $manifest ) ) { throw new RuntimeException( 'Invalid frozen text capture fixture.' ); }
	$digest = hash( 'sha256', $fixture );

	$rows = array(
		array(
			'id'             => 991,
			'actor_user_id'  => 17,
			'capture_id'     => $manifest['capture_id'],
			'request_digest' => $digest,
			'manifest_json'  => $fixture,
			'state'          => 'uploading',
			'generation'     => 'PRIVATE_GENERATION',
			'journal_json'   => '{"PRIVATE_JOURNAL":"/private/server/path"}',
			'storage_key'    => 'PRIVATE_STORAGE_KEY',
			'note_id'        => null,
			'note_version'   => null,
			'task_id'        => 42,
			'created_at'     => '2026-10-16 10:00:00',
			'updated_at'     => '2026-10-16 10:01:00',
		),
	);
	$page_calls = array();
	$privacy = new CapturePrivacyRegistrar(
		actor_page: static function ( int $actor, int $page, int $limit ) use ( &$page_calls, &$rows ): array {
			$page_calls[] = array( $actor, $page, $limit );
			return $rows;
		}
	);
	$privacy->register();
	$exporters = $privacy->exporters( array( 'existing' => array() ) );
	$erasers   = $privacy->erasers( array( 'existing' => array() ) );
	check_capture_privacy( isset( $exporters['pandatask-desktop-captures'], $erasers['pandatask-desktop-captures'] ), 'Privacy callbacks use the isolated capture key.' );
	check_capture_privacy( 'Pandatask desktop captures' === $exporters['pandatask-desktop-captures']['exporter_friendly_name'] && 'Pandatask desktop captures' === $erasers['pandatask-desktop-captures']['eraser_friendly_name'], 'Exporter and eraser use the fixed friendly name.' );
	$export = $privacy->export_personal_data( 'capture@example.test', 2 );
	check_capture_privacy( array( array( 17, 2, 20 ) ) === $page_calls && true === $export['done'], 'Export is scoped to the email owner and requests twenty rows.' );
	$item = $export['data'][0];
	$metadata = json_decode( $item['data'][0]['value'], true );
	check_capture_privacy( 'pandatask-desktop-captures' === $item['group_id'] && $manifest['capture_id'] === $metadata['capture_id'] && 'uploading' === $metadata['state'], 'Export includes the capture identity and state.' );
	check_capture_privacy( json_decode( $fixture, true ) === $metadata['pending_manifest'], 'Export decodes the validated pending manifest.' );
	check_capture_privacy( 42 === $metadata['task_id'] && null === $metadata['note_id'] && null === $metadata['note_version'], 'Export includes the capture task ID and nullable note fields.' );
	check_capture_privacy( ! isset( $metadata['generation'], $metadata['journal_json'], $metadata['storage_key'], $metadata['actor_user_id'] ), 'Export excludes internal generations, journals, keys and actor IDs.' );
	$encoded_export = wp_json_encode( $export );
	check_capture_privacy( ! str_contains( $encoded_export, 'PRIVATE_GENERATION' ) && ! str_contains( $encoded_export, 'PRIVATE_JOURNAL' ) && ! str_contains( $encoded_export, 'PRIVATE_STORAGE_KEY' ) && ! str_contains( $encoded_export, '/private/server/path' ), 'Export output contains no internal storage secrets or server paths.' );
	$missing_export = $privacy->export_personal_data( 'missing@example.test' );
	check_capture_privacy( array( 'data' => array(), 'done' => true ) === $missing_export, 'Missing export subject is complete with no records.' );

	$failed_export = new CapturePrivacyRegistrar(
		actor_page: static function (): array { throw new RuntimeException( '/private/server/path' ); }
	);
	$failure = $failed_export->export_personal_data( 'capture@example.test' );
	check_capture_privacy( is_wp_error( $failure ) && ! str_contains( $failure->get_error_message(), '/private/server/path' ), 'Export storage failure is generic and path-free.' );
	$last_signal = end( $GLOBALS['capture_privacy_signals'] );
	check_capture_privacy( 'pandatask_capture_privacy_cleanup_failed' === $last_signal[0] && array( 17, 'storage' ) === $last_signal[1], 'Export failure signal contains only actor ID and generic error code.' );

	$erase_calls = array();
	$eraser = new CapturePrivacyRegistrar(
		erase_actor_batch: static function ( int $actor, int $limit ) use ( &$erase_calls ): array {
			$erase_calls[] = array( $actor, $limit );
			return array( 'removed' => 2, 'retained' => 2, 'done' => false );
		}
	);
	$erase_result = $eraser->erase_personal_data( 'capture@example.test', 1 );
	check_capture_privacy( array( array( 17, 20 ) ) === $erase_calls, 'Privacy eraser processes a bounded twenty-row batch.' );
	check_capture_privacy( true === $erase_result['items_removed'] && true === $erase_result['items_retained'] && false === $erase_result['done'], 'Eraser reports removed data, retained identities and continuation.' );
	check_capture_privacy( array( 'Private pending capture data was removed. Minimal replay identities were retained to prevent deleted Notes from being recreated.' ) === $erase_result['messages'], 'Eraser uses the exact required message after processing rows.' );
	$missing_erase = $eraser->erase_personal_data( 'missing@example.test' );
	check_capture_privacy( true === $missing_erase['done'] && array() === $missing_erase['messages'], 'Missing erasure subject is complete with no records.' );

	$deleted_calls = array();
	$deleted = new CapturePrivacyRegistrar(
		erase_actor_batch: static function ( int $actor, int $limit ) use ( &$deleted_calls ): array {
			$deleted_calls[] = array( $actor, $limit );
			return array( 'removed' => 100, 'retained' => 100, 'done' => count( $deleted_calls ) > 1 );
		}
	);
	$deleted->deleted_user( 18, null, new WP_User( 17 ) );
	check_capture_privacy( array() === $deleted_calls, 'Account deletion ignores a mismatched captured user ID.' );
	$scheduled_at = time();
	$deleted->deleted_user( 17, null, new WP_User( 17 ) );
	$erase_event = end( $GLOBALS['capture_privacy_events'] );
	check_capture_privacy( array( array( 17, 100 ) ) === $deleted_calls && 'pandatask_capture_erase_user' === $erase_event['hook'] && array( 17 ) === $erase_event['args'] && $scheduled_at + 10 === $erase_event['timestamp'], 'Account deletion starts a hundred-row batch and schedules one ten-second continuation.' );
	$GLOBALS['capture_privacy_events'] = array_values( array_filter( $GLOBALS['capture_privacy_events'], static fn( array $event ): bool => 'pandatask_capture_erase_user' !== $event['hook'] ) );
	$deleted->erase_deleted_user_batch( 17 );
	check_capture_privacy( array( array( 17, 100 ), array( 17, 100 ) ) === $deleted_calls && false === wp_next_scheduled( 'pandatask_capture_erase_user', array( 17 ) ), 'Follow-up repeats bounded cleanup and stops when complete.' );
	$GLOBALS['capture_privacy_existing_users'] = array( 17 => new WP_User( 17 ) );
	$deleted->deleted_user( 17, null, new WP_User( 17 ) );
	check_capture_privacy( array( array( 17, 100 ), array( 17, 100 ) ) === $deleted_calls, 'Multisite site removal with existing account leaves captures untouched.' );
	$GLOBALS['capture_privacy_existing_users'] = array();

	$GLOBALS['capture_privacy_options']['pandat69_db_version'] = '1.0.30';
	$maintenance_calls = array();
	$maintenance = new CaptureMaintenanceRegistrar(
		maintenance: static function ( int $cursor, int $limit ) use ( &$maintenance_calls ): array {
			$maintenance_calls[] = array( $cursor, $limit );
			return array( 'scanned' => 20, 'next_cursor' => $cursor + 20, 'done' => false );
		}
	);
	$maintenance->register();
	$maintenance->schedule();
	check_capture_privacy( false === wp_next_scheduled( 'pandatask_capture_maintenance' ), 'Maintenance is not scheduled before schema version 1.0.31.' );
	$GLOBALS['capture_privacy_options']['pandat69_db_version'] = '1.0.31';
	$maintenance->schedule();
	$maintenance_event = end( $GLOBALS['capture_privacy_events'] );
	check_capture_privacy( 'pandatask_capture_maintenance' === $maintenance_event['hook'] && 'hourly' === $maintenance_event['recurrence'], 'Maintenance uses the hourly event after the schema is installed.' );
	$GLOBALS['capture_privacy_options']['pandatask_capture_maintenance_cursor'] = 40;
	$maintenance->run();
	check_capture_privacy( 5 === count( $maintenance_calls ) && array( 40, 20 ) === $maintenance_calls[0] && array( 120, 20 ) === end( $maintenance_calls ), 'One maintenance run processes no more than five twenty-row pages.' );
	check_capture_privacy( 140 === $GLOBALS['capture_privacy_options']['pandatask_capture_maintenance_cursor'] && false === $GLOBALS['capture_privacy_autoload']['pandatask_capture_maintenance_cursor'] && ! $GLOBALS['wpdb']->locked, 'Maintenance persists the continuation cursor without autoload and releases its lock.' );

	$maintenance_calls = array();
	$complete = new CaptureMaintenanceRegistrar(
		maintenance: static fn( int $cursor, int $limit ): array => array( 'scanned' => 3, 'next_cursor' => $cursor + 3, 'done' => true )
	);
	$complete->run();
	check_capture_privacy( 0 === $GLOBALS['capture_privacy_options']['pandatask_capture_maintenance_cursor'], 'Completed maintenance resets the cursor to zero.' );

	$GLOBALS['capture_privacy_options']['pandatask_capture_maintenance_cursor'] = 77;
	$failed_pages = 0;
	$failed_maintenance = new CaptureMaintenanceRegistrar(
		maintenance: static function ( int $cursor, int $limit ) use ( &$failed_pages ): array|WP_Error {
			++$failed_pages;
			if ( 1 === $failed_pages ) {
				return array( 'scanned' => 20, 'next_cursor' => $cursor + 20, 'done' => false );
			}
			return new WP_Error( 'pandatask_capture_storage', '/private/server/path' );
		}
	);
	$failed_maintenance->run();
	$maintenance_signal = end( $GLOBALS['capture_privacy_signals'] );
	check_capture_privacy( 2 === $failed_pages && 77 === $GLOBALS['capture_privacy_options']['pandatask_capture_maintenance_cursor'], 'Maintenance failure after a successful page leaves the saved cursor unchanged.' );
	check_capture_privacy( 'pandatask_capture_maintenance_failed' === $maintenance_signal[0] && array( 'storage' ) === $maintenance_signal[1], 'Maintenance failure emits only a generic fixed error code.' );

	$GLOBALS['wpdb']->busy = true;
	$before_busy = count( $maintenance_calls );
	$failed_maintenance->run();
	$GLOBALS['wpdb']->busy = false;
	check_capture_privacy( $before_busy === count( $maintenance_calls ) && ! $GLOBALS['wpdb']->locked, 'A concurrent maintenance lock causes a clean zero-wait skip.' );
	$before_lock_failure = count( $GLOBALS['capture_privacy_signals'] );
	$GLOBALS['wpdb']->fail_get_lock = true;
	$failed_maintenance->run();
	$GLOBALS['wpdb']->fail_get_lock = false;
	check_capture_privacy( count( $GLOBALS['capture_privacy_signals'] ) === $before_lock_failure + 1 && ! $GLOBALS['wpdb']->locked, 'A lock query error fails closed and emits a generic failure signal.' );

	$GLOBALS['capture_privacy_events'][] = array( 'timestamp' => time() + 50, 'recurrence' => false, 'hook' => 'pandatask_capture_erase_user', 'args' => array( 17 ) );
	\Pandatask\Plugin::deactivate();
	check_capture_privacy( false === wp_next_scheduled( 'pandatask_capture_maintenance' ) && false === wp_next_scheduled( 'pandatask_capture_erase_user', array( 17 ) ), 'Plugin deactivation clears maintenance and all user-erasure continuations.' );

	echo 'capture-privacy: ' . $GLOBALS['capture_privacy_checks'] . " checks passed\n";
}
