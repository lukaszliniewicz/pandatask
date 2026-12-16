<?php
/**
 * Scheduled note-image orphan collection: daily, bounded, dry-run reports
 * only, and nothing newer than 24 hours is ever deleted by the schedule.
 *
 * Run with: php tests/note-orphan-collection.php
 */
declare(strict_types=1);

namespace {
	final class WP_Error {
		public function __construct( public string $code, public string $message = '', public array $data = array() ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): array { return $this->data; }
	}
	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
	function __( string $value, string $domain = '' ): string { return $value; }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	function apply_filters( string $hook, mixed $value ): mixed { return $value; }
	function wp_upload_dir( mixed $time = null, bool $create = false ): array { return array( 'basedir' => ABSPATH . 'uploads' ); }
	function wp_mkdir_p( string $path ): bool { return is_dir( $path ) || mkdir( $path, 0750, true ); }
	function sanitize_file_name( string $filename ): string { return preg_replace( '/[^A-Za-z0-9._-]/', '', $filename ); }
	function wp_unslash( mixed $value ): mixed { return is_string( $value ) ? stripslashes( $value ) : $value; }
	function get_option( string $key, mixed $default = false ): mixed { return $GLOBALS['orphan_options'][ $key ] ?? $default; }
	function update_option( string $key, mixed $value, bool $autoload = true ): bool { $GLOBALS['orphan_options'][ $key ] = $value; return true; }
	function delete_option( string $key ): bool { unset( $GLOBALS['orphan_options'][ $key ] ); return true; }
	function add_action( string $hook, mixed $callback, int $priority = 10, int $args = 1 ): void { $GLOBALS['orphan_hooks'][] = array( $hook, $callback ); }
	function do_action( string $hook, mixed ...$args ): void { $GLOBALS['orphan_signals'][] = array( $hook, $args ); }
	function wp_next_scheduled( string $hook ): int|false { return in_array( $hook, $GLOBALS['orphan_scheduled'], true ) ? time() + 3600 : false; }
	function wp_schedule_event( int $timestamp, string $recurrence, string $hook, array $args = array() ): bool {
		$GLOBALS['orphan_scheduled'][] = $hook;
		$GLOBALS['orphan_schedule_calls'][] = array( $recurrence, $hook, $args );
		return true;
	}
	define( 'DB_HOST', 'localhost' );
	define( 'DB_NAME', 'orphan_test' );
	define( 'ORPHAN_SCRATCH', rtrim( sys_get_temp_dir(), '/' ) . '/pandatask-orphan-' . getmypid() . '-' . bin2hex( random_bytes( 8 ) ) );
	define( 'ABSPATH', ORPHAN_SCRATCH . '/public/' );
	define( 'PANDATASK_PROTECTED_MEDIA_DIR', ORPHAN_SCRATCH . '/private' );
	$GLOBALS['orphan_options'] = array();
	$GLOBALS['orphan_hooks'] = array();
	$GLOBALS['orphan_signals'] = array();
	$GLOBALS['orphan_scheduled'] = array();
	$GLOBALS['orphan_schedule_calls'] = array();
	$GLOBALS['orphan_referenced'] = array();
}

namespace Pandatask\Infrastructure\Persistence {
	final class DatabaseContext {
		public static function getDbPrefix(): string { return 'wp_pandat69_'; }
		public static function beginTransaction(): bool { return true; }
		public static function commit(): bool { return true; }
		public static function rollback(): bool { return true; }
	}
	final class NoteRepository {
		public static function query_failed(): bool { return false; }
		public static function storage_error(): \WP_Error { return new \WP_Error( 'pandatask_note_storage' ); }
	}
	final class NoteLifecycleRepository {
		public function asset_count( string $key ): int { return $GLOBALS['orphan_referenced'][ $key ] ?? 0; }
	}
}

namespace Pandatask\Application\Security {
	final class NoteAccessPolicy {
		public static function auth_error( int $actor ): \WP_Error { return new \WP_Error( 'rest_forbidden' ); }
		public static function not_found(): \WP_Error { return new \WP_Error( 'pandatask_note_not_found' ); }
	}
}

namespace Pandatask\Domain\Note {
	final class NoteInput {
		public static function positive_id( mixed $id ): bool { return is_int( $id ) && $id > 0; }
		public static function invalid( string $field ): \WP_Error { return new \WP_Error( 'pandatask_note_invalid' ); }
	}
}

namespace Pandatask\Application\Note {
	final class NoteLifecyclePolicy {}
	final class NoteReader {
		public function get_note( int $id, int $actor ): array|\WP_Error { return new \WP_Error( 'pandatask_note_not_found' ); }
	}
	final class NoteWriter {
		public function with_graph_locks( callable $callback ): array|\WP_Error { return $callback(); }
	}
}

namespace {
	use Pandatask\Application\Note\NoteLifecycleService;
	use Pandatask\Infrastructure\Media\NoteAssetStorage;
	use Pandatask\Infrastructure\Persistence\NoteLifecycleRepository;
	use Pandatask\Infrastructure\Persistence\NoteRepository;
	use Pandatask\Infrastructure\Scheduler\NoteOrphanCollectionRegistrar;

	require dirname( __DIR__ ) . '/src/Infrastructure/Media/NoteAssetStorage.php';
	require dirname( __DIR__ ) . '/src/Application/Note/NoteLifecycleService.php';
	require dirname( __DIR__ ) . '/src/Infrastructure/Scheduler/NoteOrphanCollectionRegistrar.php';

	function orphan_assert( bool $condition, string $message ): void {
		if ( ! $condition ) {
			throw new RuntimeException( $message );
		}
	}
	function orphan_path( string $key ): string {
		return PANDATASK_PROTECTED_MEDIA_DIR . '/notes/' . $key;
	}
	function orphan_cleanup( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			unlink( $path );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		foreach ( new DirectoryIterator( $path ) as $entry ) {
			if ( ! $entry->isDot() ) {
				orphan_cleanup( $entry->getPathname() );
			}
		}
		rmdir( $path );
	}

	try {
		orphan_assert( mkdir( ORPHAN_SCRATCH, 0700 ) && mkdir( ABSPATH, 0750 ), 'Could not create orphan fixture.' );
		$storage = new NoteAssetStorage();
		$old     = $storage->write( 'old orphan bytes', 'image/png' );
		$fresh   = $storage->write( 'fresh orphan bytes', 'image/png' );
		$kept    = $storage->write( 'referenced old bytes', 'image/png' );
		orphan_assert( ! is_wp_error( $old ) && ! is_wp_error( $fresh ) && ! is_wp_error( $kept ), 'Could not write orphan fixtures.' );
		$old_key   = $old['storage_key'];
		$fresh_key = $fresh['storage_key'];
		$kept_key  = $kept['storage_key'];
		$two_days_ago = time() - 2 * 86400;
		orphan_assert( touch( orphan_path( $old_key ), $two_days_ago ) && touch( orphan_path( $kept_key ), $two_days_ago ), 'Could not age orphan fixtures.' );
		$GLOBALS['orphan_referenced'] = array( $kept_key => 1 );

		$service = new NoteLifecycleService( new NoteLifecycleRepository(), new NoteRepository(), null, null, null, $storage );

		// Preview with the 24-hour rule reports only the eligible old orphan.
		$preview = $service->collect_orphans( false, '', 100, 86400 );
		orphan_assert( ! is_wp_error( $preview ) && $preview['preview'] && 0 === $preview['deleted'], 'Aged preview deleted files.' );
		orphan_assert( array( $old_key ) === $preview['candidates'], 'Aged preview did not report exactly the old orphan.' );
		orphan_assert( 1 === ( $preview['skipped_recent'] ?? -1 ), 'Aged preview did not count the fresh orphan as skipped recent.' );
		orphan_assert( is_file( orphan_path( $old_key ) ) && is_file( orphan_path( $fresh_key ) ) && is_file( orphan_path( $kept_key ) ), 'Aged preview removed a file.' );

		// Registrar construction and scheduling: daily, once.
		$registrar = new NoteOrphanCollectionRegistrar( $service );
		$registrar->register();
		$hook_seen = false;
		foreach ( $GLOBALS['orphan_hooks'] as $hook_registration ) {
			if ( 'pandatask_collect_note_orphans' === $hook_registration[0] ) {
				$hook_seen = true;
			}
		}
		orphan_assert( $hook_seen, 'Orphan collection hook is not registered.' );
		$registrar->schedule();
		$registrar->schedule();
		orphan_assert( 1 === count( $GLOBALS['orphan_schedule_calls'] ) && 'daily' === $GLOBALS['orphan_schedule_calls'][0][0] && 'pandatask_collect_note_orphans' === $GLOBALS['orphan_schedule_calls'][0][1], 'Orphan collection is not scheduled daily exactly once.' );

		// Dry run through the registrar reports only and leaves the cursor alone.
		$dry = $registrar->run( true );
		orphan_assert( ! is_wp_error( $dry ) && $dry['preview'] && 0 === $dry['deleted'] && array( $old_key ) === $dry['candidates'], 'Registrar dry run did not report only the old orphan.' );
		orphan_assert( ! isset( $GLOBALS['orphan_options']['pandatask_note_orphan_gc_cursor'] ), 'Registrar dry run moved the collection cursor.' );
		orphan_assert( is_file( orphan_path( $old_key ) ), 'Registrar dry run deleted the old orphan.' );

		// A real scheduled run deletes the old orphan only.
		$real = $registrar->run();
		orphan_assert( ! is_wp_error( $real ) && ! $real['preview'] && 1 === $real['deleted'], 'Scheduled run did not delete exactly the old orphan.' );
		orphan_assert( ! is_file( orphan_path( $old_key ) ) && is_file( orphan_path( $fresh_key ) ), 'Scheduled run deleted a file newer than 24 hours.' );
		orphan_assert( is_file( orphan_path( $kept_key ) ), 'Scheduled run deleted a referenced file.' );
		orphan_assert( '' === ( $GLOBALS['orphan_options']['pandatask_note_orphan_gc_cursor'] ?? null ), 'Scheduled run did not reset the finished cursor.' );

		// The explicit WP-CLI write path is unchanged: without an age rule it
		// still collects the fresh orphan, but never a referenced file.
		$cli = $service->collect_orphans( true );
		orphan_assert( ! is_wp_error( $cli ) && 1 === $cli['deleted'] && ! is_file( orphan_path( $fresh_key ) ) && is_file( orphan_path( $kept_key ) ), 'Explicit collection without an age rule changed behaviour.' );

		echo "Note orphan collection checks passed.\n";
	} finally {
		orphan_cleanup( ORPHAN_SCRATCH );
	}
}
