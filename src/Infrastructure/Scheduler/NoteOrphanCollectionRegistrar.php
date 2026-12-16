<?php
/**
 * Daily scheduled collection of orphan note image bytes.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Scheduler;

use Closure;
use Pandatask\Application\Note\NoteLifecycleService;
use WP_Error;

/** Schedules one bounded orphan page per day and persists its cursor. */
final class NoteOrphanCollectionRegistrar {
	private const HOOK            = 'pandatask_collect_note_orphans';
	private const CURSOR_OPTION   = 'pandatask_note_orphan_gc_cursor';
	private const BATCH_SIZE      = 100;
	private const MIN_AGE_SECONDS = 86400;

	/**
	 * Construct.
	 *
	 * The optional callback is a narrow synthetic-test seam. Production
	 * calls NoteLifecycleService directly.
	 *
	 * @param ?NoteLifecycleService $service Orphan collection service.
	 * @param ?Closure              $collector Test callback for one page.
	 */
	public function __construct( private ?NoteLifecycleService $service = null, private ?Closure $collector = null ) {}

	/**
	 * Register daily scheduling and the collection callback.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'schedule' ) );
		add_action( self::HOOK, array( $this, 'run' ) );
	}

	/**
	 * Schedule the daily collection once.
	 *
	 * @return void
	 */
	public function schedule(): void {
		if ( wp_next_scheduled( self::HOOK ) ) {
			return;
		}
		wp_schedule_event( time(), 'daily', self::HOOK );
	}

	/**
	 * Collect one bounded page, or only report it in a dry run.
	 *
	 * A write run never deletes a file newer than 24 hours. The page cursor
	 * is persisted after a write run, so each daily run resumes where the
	 * previous one stopped and resets once the scan is done.
	 *
	 * @param bool $dry_run Report candidates without deleting or moving the cursor.
	 * @return array|WP_Error Page report with no filesystem paths.
	 */
	public function run( bool $dry_run = false ): array|WP_Error {
		$cursor = (string) get_option( self::CURSOR_OPTION, '' );
		$result = $this->collect_page( $cursor, ! $dry_run );
		if ( is_wp_error( $result ) ) {
			$this->signal_failure( (string) $result->get_error_code() );
			return $result;
		}
		if ( ! isset( $result['candidates'], $result['deleted'], $result['done'] ) || ! array_key_exists( 'next_cursor', $result ) || ! is_array( $result['candidates'] ) || ! is_int( $result['deleted'] ) || ! is_bool( $result['done'] ) || ( null !== $result['next_cursor'] && ! is_string( $result['next_cursor'] ) ) ) {
			$this->signal_failure( 'invalid_result' );
			return new WP_Error( 'pandatask_note_orphan_collection_failed', __( 'Note orphan collection failed.', 'pandatask' ), array( 'status' => 500 ) );
		}
		if ( ! $dry_run ) {
			update_option( self::CURSOR_OPTION, $result['done'] ? '' : (string) $result['next_cursor'], false );
		}
		return $result;
	}

	/**
	 * Run one collection page through the service or the test callback.
	 *
	 * @param string $cursor Exclusive key cursor.
	 * @param bool   $write Whether to delete eligible orphans.
	 * @return array|WP_Error Page report.
	 */
	private function collect_page( string $cursor, bool $write ): array|WP_Error {
		if ( null !== $this->collector ) {
			$result = ( $this->collector )( $write, $cursor, self::BATCH_SIZE, self::MIN_AGE_SECONDS );
			if ( ! is_array( $result ) && ! is_wp_error( $result ) ) {
				return new WP_Error( 'pandatask_note_orphan_collection_failed', __( 'Note orphan collection failed.', 'pandatask' ), array( 'status' => 500 ) );
			}
			return $result;
		}
		$this->service ??= new NoteLifecycleService();
		return $this->service->collect_orphans( $write, $cursor, self::BATCH_SIZE, self::MIN_AGE_SECONDS );
	}

	/**
	 * Emit only a fixed failure code, never orphan keys or paths.
	 *
	 * @param string $code Stable internal error code.
	 * @return void
	 */
	private function signal_failure( string $code ): void {
		do_action( 'pandatask_note_orphan_collection_failed', $code );
	}
}
