<?php
/**
 * Bounded desktop-capture maintenance scheduling.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Scheduler;

use Closure;
use Pandatask\Application\Capture\CaptureIngestService;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\NoteRepository;
use RuntimeException;
use Throwable;
use WP_Error;

/** Schedules and serializes bounded capture-ledger maintenance per blog. */
final class CaptureMaintenanceRegistrar {
	private const HOOK          = 'pandatask_capture_maintenance';
	private const CURSOR_OPTION = 'pandatask_capture_maintenance_cursor';
	private const PAGE_SIZE     = 20;
	private const MAX_PAGES     = 5;

	/**
	 * Construct.
	 *
	 * The optional callback is a narrow synthetic-test seam. Production calls
	 * CaptureIngestService directly.
	 *
	 * @param ?CaptureIngestService $service Capture maintenance service.
	 * @param ?Closure              $maintenance Test callback for bounded scans.
	 */
	public function __construct( private ?CaptureIngestService $service = null, private ?Closure $maintenance = null ) {}

	/**
	 * Register schedule initialization and the hourly maintenance callback.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'schedule' ) );
		add_action( self::HOOK, array( $this, 'run' ) );
	}

	/**
	 * Schedule hourly work only after the capture schema version is installed.
	 *
	 * @return void
	 */
	public function schedule(): void {
		if ( version_compare( (string) get_option( 'pandat69_db_version', '0.0.0' ), '1.0.31', '<' ) || $this->event_scheduled() ) {
			return;
		}
		$scheduled = wp_schedule_event( time(), 'hourly', self::HOOK );
		if ( false === $scheduled && ! $this->event_scheduled() ) {
			$this->signal_failure( 'schedule_failed' );
		}
	}

	/**
	 * Check whether hourly maintenance is already queued.
	 *
	 * @return bool Whether an event is scheduled.
	 * @phpstan-impure WordPress cron state can change between calls.
	 */
	private function event_scheduled(): bool {
		return (bool) wp_next_scheduled( self::HOOK );
	}

	/**
	 * Run at most five twenty-row pages under a zero-wait site lock.
	 *
	 * @return void
	 */
	public function run(): void {
		global $wpdb;

		try {
			$lock_name = $this->lock_name();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Zero-wait connection-scoped scheduler lock.
			$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );
			if ( '1' === (string) $locked ) {
				try {
					if ( NoteRepository::query_failed() ) {
						$this->signal_failure( 'storage' );
						return;
					}
					$this->process_pages();
				} catch ( Throwable $exception ) {
					$this->signal_failure( 'storage' );
				} finally {
					$this->release_lock( $lock_name );
				}
				return;
			}
			if ( NoteRepository::query_failed() || null === $locked || false === $locked ) {
				$this->signal_failure( 'storage' );
				return;
			}
			if ( '0' === (string) $locked ) {
				return;
			}
			$this->signal_failure( 'storage' );
		} catch ( Throwable $exception ) {
			$this->signal_failure( 'storage' );
		}
	}

	/**
	 * Process and persist one cursor only after every requested page succeeds.
	 *
	 * @return void
	 * @throws RuntimeException On a failed service or option operation.
	 */
	private function process_pages(): void {
		$stored_cursor = get_option( self::CURSOR_OPTION, 0 );
		$cursor        = is_numeric( $stored_cursor ) && (int) $stored_cursor >= 0 ? (int) $stored_cursor : 0;
		$next_cursor   = $cursor;
		$done          = false;

		for ( $page = 0; $page < self::MAX_PAGES; ++$page ) {
			$result = $this->maintenance_page( $next_cursor );
			if ( is_wp_error( $result ) ) {
				throw new RuntimeException( 'Capture maintenance unavailable.' );
			}
			if ( ! isset( $result['scanned'], $result['next_cursor'], $result['done'] ) || ! is_int( $result['scanned'] ) || $result['scanned'] < 0 || $result['scanned'] > self::PAGE_SIZE || ! is_int( $result['next_cursor'] ) || $result['next_cursor'] < $next_cursor || ! is_bool( $result['done'] ) || ( ! $result['done'] && ( 0 === $result['scanned'] || $result['next_cursor'] === $next_cursor ) ) ) {
				throw new RuntimeException( 'Capture maintenance unavailable.' );
			}
			$next_cursor = $result['next_cursor'];
			if ( $result['done'] ) {
				$next_cursor = 0;
				$done        = true;
				break;
			}
		}

		$this->persist_cursor( $done ? 0 : $next_cursor );
	}

	/**
	 * Run one bounded service page.
	 *
	 * @param int $cursor Exclusive ledger cursor.
	 * @return array|WP_Error Page result.
	 * @throws RuntimeException If the synthetic callback returns an invalid value.
	 */
	private function maintenance_page( int $cursor ): array|WP_Error {
		if ( null !== $this->maintenance ) {
			$result = ( $this->maintenance )( $cursor, self::PAGE_SIZE );
			if ( ! is_array( $result ) && ! is_wp_error( $result ) ) {
				throw new RuntimeException( 'Capture maintenance unavailable.' );
			}
			return $result;
		}
		$this->service ??= new CaptureIngestService();
		return $this->service->maintenance( $cursor, self::PAGE_SIZE );
	}

	/**
	 * Persist the per-blog cursor without autoloading it on normal requests.
	 *
	 * @param int $cursor Next cursor, or zero after completion.
	 * @return void
	 * @throws RuntimeException If WordPress did not persist the cursor.
	 */
	private function persist_cursor( int $cursor ): void {
		update_option( self::CURSOR_OPTION, $cursor, false );
		if ( (int) get_option( self::CURSOR_OPTION, -1 ) !== $cursor ) {
			throw new RuntimeException( 'Capture maintenance unavailable.' );
		}
	}

	/**
	 * Release the scheduler lock and signal any database failure generically.
	 *
	 * @param string $lock_name Lock to release.
	 * @return void
	 */
	private function release_lock( string $lock_name ): void {
		global $wpdb;
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the connection-scoped scheduler lock.
			$released = $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			if ( '1' !== (string) $released || NoteRepository::query_failed() ) {
				$this->signal_failure( 'storage' );
			}
		} catch ( Throwable $exception ) {
			$this->signal_failure( 'storage' );
		}
	}

	/**
	 * Build a bounded lock name unique to this database and blog prefix.
	 *
	 * @return string Lock name.
	 */
	private function lock_name(): string {
		$database = defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : '';
		$site     = $database . ':' . DatabaseContext::getDbPrefix();
		return 'pt_capmaint_' . substr( hash( 'sha256', $site ), 0, 48 );
	}

	/**
	 * Emit only a fixed failure code and no capture or actor data.
	 *
	 * @param string $code Stable internal error code.
	 * @return void
	 */
	private function signal_failure( string $code ): void {
		do_action( 'pandatask_capture_maintenance_failed', $code );
	}
}
