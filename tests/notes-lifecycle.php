<?php
/** Synthetic lifecycle fault/permission/privacy checks; no live database. */
declare(strict_types=1);

namespace {
	final class WP_Error {
		public function __construct( public string $code, public string $message = '', public array $data = array() ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
	}
	final class WP_User { public function __construct( public int $ID, public string $user_email = 'synthetic@example.test' ) {} }
	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
	function __( string $value, string $domain = '' ): string { return $value; }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	function current_time( string $type, bool $gmt = false ): string { return '2026-10-15 12:00:00'; }
	function apply_filters( string $hook, mixed $value ): mixed { return $value; }
	function wp_upload_dir( mixed $time = null, bool $create = false ): array { return array( 'basedir' => ABSPATH . '/uploads' ); }
	function wp_unslash( mixed $value ): mixed { return $value; }
	function wp_mkdir_p( string $path ): bool { return mkdir( $path, 0750, true ); }
	function add_filter( string $hook, mixed $callback ): void { $GLOBALS['hooks'][$hook] = $callback; }
	function add_action( string $hook, mixed $callback, int $priority = 10, int $args = 1 ): void { $GLOBALS['hooks'][$hook] = array( $callback, $args ); }
	function do_action( string $hook, mixed ...$args ): void { $GLOBALS['signals'][] = array( $hook, $args ); }
	function get_user_by( string $field, string $value ): WP_User|false { return 'synthetic@example.test' === $value ? new WP_User( 3 ) : false; }
	function get_userdata( int $user_id ): WP_User|false { return $GLOBALS['lifecycle_existing_users'][ $user_id ] ?? false; }
	define( 'ARRAY_A', 'ARRAY_A' );
	define( 'LIFECYCLE_SCRATCH', rtrim( sys_get_temp_dir(), '/' ) . '/pandatask-note-lifecycle-' . getmypid() . '-' . bin2hex( random_bytes( 8 ) ) );
	define( 'ABSPATH', LIFECYCLE_SCRATCH . '/public/' );
	define( 'PANDATASK_PROTECTED_MEDIA_DIR', LIFECYCLE_SCRATCH . '/private' );
	final class LifecycleHarness {
		public static array $notes = array();
		public static array $assets = array();
		public static array $references = array();
		public static array $revisions = array();
		public static array $actions = array();
		public static array $sources = array();
		public static array $backup = array();
		public static array $locks = array();
		public static array $graph = array();
		public static string $fail = '';
		public static bool $fail_commit = false;
		public static bool $action_schema = true;
		public static array $journals = array();
		public static function note( int $id = 1, string $scope = 'private', int $owner = 3, int $creator = 3 ): array {
			return array( 'id' => $id, 'scope' => $scope, 'owner_user_id' => $owner, 'created_by' => $creator, 'updated_by' => $creator, 'board_name' => 'private' === $scope ? 'user_' . $owner : 'group_1', 'version' => 2, 'trashed_at' => '2026-01-01 00:00:00', 'title' => 'Synthetic', 'content' => 'Keep authored text: created_by 3', 'instructions' => 'Instructions', 'capture_id' => 'same-key', 'capture_hash' => str_repeat( 'a', 64 ) );
		}
		public static function reset(): void {
			self::$notes = array( 1 => self::note() ); self::$assets = self::$sources = self::$references = self::$revisions = self::$actions = self::$locks = self::$graph = array();
			self::$journals = array(); self::$fail = ''; self::$fail_commit = false; self::$action_schema = true; $GLOBALS['wpdb']->last_error = '';
		}
		public static function attributed( int $id, int $user ): bool {
			$n = self::$notes[$id];
			if ( (int) $n['created_by'] === $user || (int) $n['updated_by'] === $user ) { return true; }
			foreach ( self::$revisions as $r ) {
				if ( $r['note_id'] !== $id ) { continue; }
				if ( (int) $r['actor_id'] === $user ) { return true; }
				$s = json_decode( $r['snapshot_json'], true );
				foreach ( array( 'created_by', 'updated_by', 'owner_user_id' ) as $f ) { if ( (int) ( $s['note'][$f] ?? 0 ) === $user ) { return true; } }
				foreach ( array( 'references', 'assets' ) as $f ) { foreach ( $s[$f] ?? array() as $a ) { if ( (int) ( $a['created_by'] ?? 0 ) === $user ) { return true; } } }
			}
			foreach ( array( self::$references, self::$assets, self::$actions ) as $rows ) { foreach ( $rows as $r ) { if ( $r['note_id'] === $id && (int) ( $r['created_by'] ?? $r['actor_id'] ?? 0 ) === $user ) { return true; } } }
			return false;
		}
	}
	final class LifecycleWpdb {
		public string $last_error = '';
		public string $prefix = 'wp_';
		public function prepare( string $sql, mixed ...$args ): string { return json_encode( array( $sql, count( $args ) === 1 && is_array( $args[0] ) ? $args[0] : $args ) ); }
		public function esc_like( string $value ): string { return addcslashes( $value, '_%\\' ); }
		public function get_results( string $encoded, mixed $format = null ): ?array {
			[$sql, $a] = json_decode( $encoded, true ); $this->last_error = '';
			if ( LifecycleHarness::$fail && str_contains( $sql, LifecycleHarness::$fail ) ) { $this->last_error = 'Synthetic SQL fault'; return null; }
			if ( str_starts_with( $sql, 'SHOW TABLES' ) ) { return LifecycleHarness::$action_schema ? array( array( 'table' => 'actions' ) ) : array(); }
			if ( str_contains( $sql, 'SELECT journal_json' ) ) { return array_values( array_filter( LifecycleHarness::$journals, fn( $row ) => $row['id'] !== $a[0] && ( str_contains( $row['journal_json'], stripcslashes( trim( $a[1], '%' ) ) ) || str_contains( $row['journal_json'], stripcslashes( trim( $a[2], '%' ) ) ) ) ) ); }
			if ( str_contains( $sql, 'COUNT(*)' ) ) { return array( array( 'total' => count( array_filter( LifecycleHarness::$assets, fn( $r ) => $r['storage_key'] === $a[0] ) ) ) ); }
			if ( str_contains( $sql, 'DISTINCT note_id' ) ) { $ids = array(); foreach ( LifecycleHarness::$references as $r ) { if ( 'note' === $r['target_type'] && $r['target_id'] === $a[0] ) { $ids[$r['note_id']] = array( 'note_id' => $r['note_id'] ); } } ksort( $ids ); return array_values( $ids ); }
			if ( str_contains( $sql, 'SELECT storage_key' ) ) { return array_values( array_filter( LifecycleHarness::$assets, fn( $r ) => $r['note_id'] === $a[0] ) ); }
			if ( str_contains( $sql, 'SELECT version, actor_id' ) ) { return array_values( array_filter( LifecycleHarness::$revisions, fn( $r ) => $r['note_id'] === $a[0] ) ); }
			if ( str_contains( $sql, "n.scope = 'board'" ) ) { return array_slice( array_values( array_filter( LifecycleHarness::$notes, fn( $r ) => ( 'board' === $r['scope'] || ( 'private' === $r['scope'] && $r['owner_user_id'] !== $a[0] ) ) && LifecycleHarness::attributed( $r['id'], $a[0] ) ) ), 0, end( $a ) ); }
			if ( str_contains( $sql, "scope = 'private'" ) ) {
				$rows = array_values( array_filter( LifecycleHarness::$notes, fn( $r ) => 'private' === $r['scope'] && $r['owner_user_id'] === $a[0] ) );
				return str_contains( $sql, 'OFFSET' ) ? array_slice( $rows, $a[2], $a[1] ) : array_slice( $rows, 0, end( $a ) );
			}
			if ( str_contains( $sql, 'WHERE id = %d' ) ) { if ( str_contains( $sql, 'FOR UPDATE' ) ) { LifecycleHarness::$locks[] = $a[0]; } return isset( LifecycleHarness::$notes[$a[0]] ) ? array( LifecycleHarness::$notes[$a[0]] ) : array(); }
			throw new RuntimeException( 'Unimplemented fixture read: ' . $sql );
		}
		public function query( string $encoded ): int|false {
			[$sql, $a] = json_decode( $encoded, true ); $this->last_error = '';
			if ( LifecycleHarness::$fail && str_contains( $sql, LifecycleHarness::$fail ) ) { $this->last_error = 'Synthetic SQL fault'; return false; }
			if ( str_starts_with( $sql, 'DELETE' ) ) {
				if ( str_contains( $sql, 'note_references' ) && str_contains( $sql, 'target_id' ) ) { LifecycleHarness::$references = array_values( array_filter( LifecycleHarness::$references, fn( $r ) => 'note' !== $r['target_type'] || $r['target_id'] !== $a[0] ) ); return 1; }
				if ( str_contains( $sql, '_notes WHERE id' ) ) { unset( LifecycleHarness::$notes[$a[0]] ); return 1; }
				foreach ( array( 'note_assets' => 'assets', 'note_references' => 'references', 'note_revisions' => 'revisions', 'note_actions' => 'actions', 'note_sources' => 'sources' ) as $table => $field ) { if ( str_contains( $sql, $table ) ) { LifecycleHarness::${$field} = array_values( array_filter( LifecycleHarness::${$field}, fn( $r ) => $r['note_id'] !== $a[0] ) ); return 1; } }
				return 0;
			}
			if ( str_contains( $sql, '_notes SET capture_id' ) ) { if ( LifecycleHarness::$notes[$a[2]]['created_by'] === $a[3] ) { LifecycleHarness::$notes[$a[2]]['created_by'] = 0; LifecycleHarness::$notes[$a[2]]['capture_id'] = $a[0]; LifecycleHarness::$notes[$a[2]]['capture_hash'] = $a[1]; } return 1; }
			if ( str_contains( $sql, '_notes SET updated_by' ) ) { if ( LifecycleHarness::$notes[$a[0]]['updated_by'] === $a[1] ) { LifecycleHarness::$notes[$a[0]]['updated_by'] = 0; } return 1; }
			if ( str_contains( $sql, 'SET created_by' ) ) { $field = str_contains( $sql, 'note_assets' ) ? 'assets' : 'references'; foreach ( LifecycleHarness::${$field} as &$r ) { if ( $r['note_id'] === $a[0] && $r['created_by'] === $a[1] ) { $r['created_by'] = 0; } } return 1; }
			if ( str_contains( $sql, 'note_actions' ) ) { foreach ( LifecycleHarness::$actions as &$r ) { if ( $r['note_id'] === $a[1] && $r['actor_id'] === $a[2] ) { $r['actor_id'] = 0; $r['capture_id'] = 'anonymized-action-' . $r['id']; $r['capture_hash'] = $a[0]; } } return 1; }
			if ( str_contains( $sql, 'note_revisions SET' ) ) { foreach ( LifecycleHarness::$revisions as &$r ) { if ( $r['note_id'] === $a[2] && $r['version'] === $a[3] ) { $r['actor_id'] = $a[0]; $r['snapshot_json'] = $a[1]; } } return 1; }
			throw new RuntimeException( 'Unimplemented fixture write: ' . $sql );
		}
	}
	$GLOBALS['wpdb'] = new LifecycleWpdb();
}
namespace Pandatask\Infrastructure\Persistence {
	final class DatabaseContext {
		public static function getDbPrefix(): string { return 'wp_pandat69_'; }
		public static function beginTransaction(): bool { \LifecycleHarness::$backup = array( \LifecycleHarness::$notes, \LifecycleHarness::$assets, \LifecycleHarness::$references, \LifecycleHarness::$revisions, \LifecycleHarness::$actions, \LifecycleHarness::$sources ); return true; }
		public static function commit(): bool { return ! \LifecycleHarness::$fail_commit; }
		public static function rollback(): bool { if ( \LifecycleHarness::$backup ) { [\LifecycleHarness::$notes, \LifecycleHarness::$assets, \LifecycleHarness::$references, \LifecycleHarness::$revisions, \LifecycleHarness::$actions, \LifecycleHarness::$sources] = \LifecycleHarness::$backup; } return true; }
	}
	final class NoteRepository {
		public static function query_failed(): bool { return '' !== $GLOBALS['wpdb']->last_error; }
		public static function storage_error(): \WP_Error { return new \WP_Error( 'pandatask_note_storage' ); }
		public function update_note( int $id, array $fields, int $actor ): bool { ++\LifecycleHarness::$notes[$id]['version']; \LifecycleHarness::$notes[$id]['updated_by'] = $actor; return true; }
		public function record_revision( int $id, int $actor, string $origin, string $event ): bool { \LifecycleHarness::$revisions[] = array( 'note_id' => $id, 'version' => \LifecycleHarness::$notes[$id]['version'], 'actor_id' => $actor, 'event' => $event, 'snapshot_json' => json_encode( array( 'note' => \LifecycleHarness::$notes[$id], 'references' => array_values( array_filter( \LifecycleHarness::$references, fn( $r ) => $r['note_id'] === $id ) ), 'assets' => array_values( array_filter( \LifecycleHarness::$assets, fn( $r ) => $r['note_id'] === $id ) ) ) ) ); return true; }
	}
}
namespace Pandatask\Application\Security {
	final class BoardAccessPolicy { public function canManageBoard( string $board, int $actor ): bool { return in_array( $actor, array( 7, 9 ), true ); } }
	final class NoteAccessPolicy {
		public function can_write_note( array $note, int $actor ): bool { return 'private' === $note['scope'] ? $actor === $note['owner_user_id'] : in_array( $actor, array( 2, 7, 9 ), true ); }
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
	final class NoteWriter {
		public function with_graph_locks( callable $callback ): array|\WP_Error { \LifecycleHarness::$graph[] = 'dependency'; \LifecycleHarness::$graph[] = 'hierarchy'; try { return $callback(); } finally { \LifecycleHarness::$graph[] = 'release-hierarchy'; \LifecycleHarness::$graph[] = 'release-dependency'; } }
	}
	final class NoteReader {
		public function get_note( int $id, int $actor ): array|\WP_Error {
			$n = \LifecycleHarness::$notes[$id] ?? null;
			if ( ! $n || ( 'private' === $n['scope'] && $n['owner_user_id'] !== $actor ) ) { return new \WP_Error( 'pandatask_note_not_found' ); }
			$n['sources'] = array( array( 'excerpt' => 'Original quote' ) ); $n['references'] = array(); $n['assets'] = array( array( 'id' => 4, 'alt' => 'Alt text', 'storage_key' => 'secret', 'capture_hash' => 'secret', 'capture_id' => 'secret', 'content_hash' => 'secret', 'download_url' => 'expiring-nonce' ) );
			return array( 'note' => $n );
		}
	}
}
namespace {
	foreach ( array( 'Application/Note/NoteLifecyclePolicy', 'Infrastructure/Persistence/NoteLifecycleRepository', 'Infrastructure/Persistence/CaptureIngestRepository', 'Infrastructure/Media/NoteAssetStorage', 'Application/Note/NoteLifecycleService', 'Infrastructure/Privacy/NotePrivacyRegistrar' ) as $file ) { require dirname( __DIR__ ) . '/src/' . $file . '.php'; }
	use Pandatask\Application\Note\NoteLifecyclePolicy;
	use Pandatask\Application\Note\NoteLifecycleService;
	use Pandatask\Infrastructure\Persistence\NoteLifecycleRepository;
	use Pandatask\Infrastructure\Privacy\NotePrivacyRegistrar;
	use Pandatask\Infrastructure\Media\NoteAssetStorage;
	$checks = 0;
	function check_lifecycle( bool $condition, string $label ): void { if ( ! $condition ) { throw new RuntimeException( $label ); } ++$GLOBALS['checks']; }
	function lifecycle_service(): NoteLifecycleService { return new NoteLifecycleService(); }
	function lifecycle_key( string $digit ): string { return LIFECYCLE_NAMESPACE . '/' . str_repeat( $digit, 48 ) . '.png'; }
	function lifecycle_file( string $key ): string { return PANDATASK_PROTECTED_MEDIA_DIR . '/notes/' . $key; }
	function lifecycle_cleanup( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			if ( ! unlink( $path ) ) { throw new RuntimeException( 'Could not clean an owned fixture file.' ); }
			return;
		}
		if ( ! is_dir( $path ) ) { return; }
		foreach ( new DirectoryIterator( $path ) as $entry ) {
			if ( ! $entry->isDot() ) { lifecycle_cleanup( $entry->getPathname() ); }
		}
		if ( ! rmdir( $path ) ) { throw new RuntimeException( 'Could not clean an owned fixture directory.' ); }
	}
	try {
	if ( ! mkdir( LIFECYCLE_SCRATCH, 0700 ) || ! mkdir( ABSPATH, 0750 ) ) { throw new RuntimeException( 'Could not create isolated lifecycle fixture.' ); }
	$storage = new NoteAssetStorage();
	$seed = $storage->write( 'synthetic namespace seed', 'image/png' );
	check_lifecycle( ! is_wp_error( $seed ) && 1 === preg_match( '/^[a-f0-9]{24}\/[a-f0-9]{48}\.(png|jpg|webp)$/D', $seed['storage_key'] ) && strlen( $seed['storage_key'] ) <= 80, 'New managed files use the bounded database namespace key grammar' );
	define( 'LIFECYCLE_NAMESPACE', explode( '/', $seed['storage_key'], 2 )[0] );
	check_lifecycle( true === $storage->discard_created( $seed['storage_key'] ), 'Fixture seed is removed only through the current namespace' );
	LifecycleHarness::reset();
	$policy = new NoteLifecyclePolicy();
	check_lifecycle( $policy->can_purge( LifecycleHarness::note(), 3 ) && ! $policy->can_purge( LifecycleHarness::note(), 9 ), 'Private purge owner only, even admin' );
	check_lifecycle( $policy->can_purge( LifecycleHarness::note( 2, 'board' ), 7 ) && ! $policy->can_purge( LifecycleHarness::note( 2, 'board' ), 2 ), 'Board manager required' );
	$good = array( 'expected_version' => 2, 'confirmation' => 'delete_permanently' );
	foreach ( array( array( 'expected_version' => 2, 'confirmation' => 'yes' ), array( 'expected_version' => 0, 'confirmation' => 'delete_permanently' ), array( 'expected_version' => 1, 'confirmation' => 'delete_permanently' ) ) as $input ) { LifecycleHarness::reset(); check_lifecycle( is_wp_error( lifecycle_service()->purge( 1, $input, 3 ) ) && isset( LifecycleHarness::$notes[1] ), 'Purge validation/CAS denies' ); }
	LifecycleHarness::$notes[1]['trashed_at'] = null;
	check_lifecycle( is_wp_error( lifecycle_service()->purge( 1, $good, 3 ) ), 'Active Note purge denied' );
	LifecycleHarness::reset();
	$export = lifecycle_service()->export_snapshot( 1, 3 );
	check_lifecycle( 'pandatask-note' === $export['format'] && 1 === $export['format_version'] && 'Original quote' === $export['note']['sources'][0]['excerpt'] && 'Instructions' === $export['note']['instructions'], 'Versioned current export includes content metadata' );
	check_lifecycle( ! str_contains( json_encode( $export ), 'secret' ) && ! str_contains( json_encode( $export ), 'capture_id' ) && ! str_contains( json_encode( $export ), 'expiring-nonce' ), 'Export omits storage/capture hashes and nonce URLs' );
	check_lifecycle( is_wp_error( lifecycle_service()->export_snapshot( 1, 9 ) ), 'Export private policy holds' );
	$key = lifecycle_key( 'a' ); file_put_contents( lifecycle_file( $key ), 'synthetic image' );
	foreach ( array( 'SELECT storage_key', 'DELETE FROM wp_pandat69_note_sources', 'COMMIT', 'SELECT DISTINCT' ) as $failure ) {
		LifecycleHarness::reset(); LifecycleHarness::$assets = array( array( 'note_id' => 1, 'storage_key' => $key ) );
		if ( 'COMMIT' === $failure ) { LifecycleHarness::$fail_commit = true; } else { LifecycleHarness::$fail = $failure; }
		check_lifecycle( is_wp_error( lifecycle_service()->purge( 1, $good, 3 ) ) && isset( LifecycleHarness::$notes[1] ) && is_file( lifecycle_file( $key ) ), 'SQL/commit failure rolls back and keeps image: ' . $failure );
	}
	LifecycleHarness::reset();
	LifecycleHarness::$notes[4] = LifecycleHarness::note( 4, 'board' ); LifecycleHarness::$notes[2] = LifecycleHarness::note( 2, 'private', 8, 8 );
	LifecycleHarness::$references = array( array( 'note_id' => 2, 'target_type' => 'note', 'target_id' => 1, 'created_by' => 8 ) );
	LifecycleHarness::$assets = array( array( 'note_id' => 1, 'storage_key' => $key ), array( 'note_id' => 4, 'storage_key' => $key ) );
	$r = lifecycle_service()->purge( 1, $good, 3 );
	check_lifecycle( ! is_wp_error( $r ) && ! isset( $r['note'] ) && ! isset( LifecycleHarness::$notes[1] ) && is_file( lifecycle_file( $key ) ), 'Publication asset row retains shared blob after metadata purge' );
	check_lifecycle( array( 1, 2 ) === LifecycleHarness::$locks && 'reference_deleted' === LifecycleHarness::$revisions[0]['event'] && 3 === LifecycleHarness::$notes[2]['version'] && array() === LifecycleHarness::$references, 'Sorted locks and private incoming reference housekeeping revision' );
	LifecycleHarness::reset(); LifecycleHarness::$assets = array( array( 'note_id' => 1, 'storage_key' => $key ) ); LifecycleHarness::$fail = 'COUNT(*)';
	$r = lifecycle_service()->purge( 1, $good, 3 );
	check_lifecycle( ! is_wp_error( $r ) && ! isset( LifecycleHarness::$notes[1] ) && is_file( lifecycle_file( $key ) ), 'Postcommit count failure retains bytes without undoing durable receipt' );
	LifecycleHarness::reset();
	$storage = new NoteAssetStorage();
	$outside = LIFECYCLE_SCRATCH . '/symlink-target'; file_put_contents( $outside, 'keep' );
	$link = lifecycle_key( 'b' ); symlink( $outside, lifecycle_file( $link ) );
	check_lifecycle( is_wp_error( $storage->delete_managed( '../symlink-target' ) ) && is_wp_error( $storage->delete_managed( LIFECYCLE_NAMESPACE . '/../symlink-target' ) ) && is_wp_error( $storage->delete_managed( $link ) ) && is_wp_error( $storage->discard_created( $link ) ) && 'keep' === file_get_contents( $outside ) && is_link( lifecycle_file( $link ) ), 'Managed deletion and rollback discard refuse traversal and current-namespace symlinks' );
	file_put_contents( lifecycle_file( lifecycle_key( 'c' ) ), 'orphan' );
	$legacy = str_repeat( 'e', 64 ) . '.png';
	file_put_contents( lifecycle_file( $legacy ), 'legacy bytes with unknown namespace ownership' );
	check_lifecycle( false === $storage->delete_managed( $legacy ) && false === $storage->discard_created( $legacy ) && 'legacy bytes with unknown namespace ownership' === $storage->read( $legacy ), 'Legacy flat bytes remain readable and cannot be deleted or discarded' );
	LifecycleHarness::$assets = array( array( 'note_id' => 1, 'storage_key' => $legacy ) );
	$legacy_purge = lifecycle_service()->purge( 1, $good, 3 );
	check_lifecycle( ! is_wp_error( $legacy_purge ) && is_file( lifecycle_file( $legacy ) ) && ! isset( LifecycleHarness::$notes[1] ), 'Committed metadata purge retains zero-reference legacy flat bytes' );
	$referenced = lifecycle_key( 'd' );
	file_put_contents( lifecycle_file( $referenced ), 'referenced namespaced bytes' );
	LifecycleHarness::$assets = array( array( 'note_id' => 404, 'storage_key' => $referenced ) );
	$foreign_namespace = str_repeat( '0', 24 ) === LIFECYCLE_NAMESPACE ? str_repeat( '1', 24 ) : str_repeat( '0', 24 );
	$foreign = $foreign_namespace . '/' . str_repeat( 'f', 48 ) . '.png';
	if ( ! mkdir( dirname( lifecycle_file( $foreign ) ), 0750 ) ) { throw new RuntimeException( 'Could not create isolated foreign namespace.' ); }
	file_put_contents( lifecycle_file( $foreign ), 'foreign namespace bytes' );
	check_lifecycle( false === $storage->delete_managed( $foreign ) && false === $storage->discard_created( $foreign ) && is_wp_error( $storage->managed_keys( $foreign ) ) && 'foreign namespace bytes' === file_get_contents( lifecycle_file( $foreign ) ), 'Foreign namespace files cannot be deleted, discarded or used as GC cursors' );
	$gc = lifecycle_service()->collect_orphans();
	check_lifecycle( $gc['preview'] && 0 === $gc['deleted'] && is_file( lifecycle_file( $key ) ) && ! in_array( $link, $gc['candidates'], true ) && ! in_array( $legacy, $gc['candidates'], true ) && ! in_array( $foreign, $gc['candidates'], true ) && ! in_array( $referenced, $gc['candidates'], true ), 'GC preview changes nothing and excludes symlinks, legacy, foreign namespace and referenced files' );
	$page = $storage->managed_keys( '', 1 ); $next = $storage->managed_keys( $page['next_cursor'], 1 );
	check_lifecycle( ! $page['done'] && count( $page['keys'] ) === 1 && $next['keys'][0] > $page['keys'][0], 'Bounded key pagination' );
	LifecycleHarness::$fail = 'COUNT(*)';
	check_lifecycle( is_wp_error( lifecycle_service()->collect_orphans( true ) ) && is_file( lifecycle_file( $key ) ), 'GC unknown count fails closed' );
	LifecycleHarness::$fail = 'SELECT journal_json';
	check_lifecycle( is_wp_error( lifecycle_service()->collect_orphans( true ) ) && is_file( lifecycle_file( $key ) ), 'GC unknown capture journal count fails closed' );
	LifecycleHarness::$fail = '';
	LifecycleHarness::$journals = array( array( 'id' => 1, 'journal_json' => json_encode( array( '0199a000-0000-7000-8000-000000000003' => $key ) ) ) );
	$reserved_gc = lifecycle_service()->collect_orphans();
	check_lifecycle( ! is_wp_error( $reserved_gc ) && ! in_array( $key, $reserved_gc['candidates'], true ) && is_file( lifecycle_file( $key ) ), 'Pending durable capture journal protects bytes before Note metadata exists' );
	LifecycleHarness::$journals = array();
	$gc = lifecycle_service()->collect_orphans( true );
	check_lifecycle( ! $gc['preview'] && 2 === $gc['deleted'] && is_file( $outside ) && ! is_file( lifecycle_file( $key ) ) && ! is_file( lifecycle_file( lifecycle_key( 'c' ) ) ) && is_file( lifecycle_file( $legacy ) ) && is_file( lifecycle_file( $foreign ) ) && 'referenced namespaced bytes' === $storage->read( $referenced ), 'GC write deletes only zero-reference current namespace files and protects referenced, legacy and foreign bytes' );
	unlink( lifecycle_file( $link ) );
	LifecycleHarness::reset();
	LifecycleHarness::$notes[1]['trashed_at'] = null;
	LifecycleHarness::$notes[2] = LifecycleHarness::note( 2, 'private', 8, 3 );
	foreach ( array( 3, 4 ) as $id ) {
		LifecycleHarness::$notes[$id] = LifecycleHarness::note( $id, 'board', 0, $id === 3 ? 3 : 8 );
		LifecycleHarness::$revisions[] = array( 'note_id' => $id, 'version' => 2, 'actor_id' => 3, 'snapshot_json' => json_encode( array( 'note' => LifecycleHarness::$notes[$id], 'assets' => array( array( 'created_by' => 3 ) ), 'references' => array( array( 'created_by' => 3 ) ) ) ) );
		LifecycleHarness::$actions[] = array( 'id' => $id, 'note_id' => $id, 'actor_id' => 3, 'capture_id' => 'same-key', 'capture_hash' => str_repeat( 'a', 64 ) );
	}
	$r = lifecycle_service()->erase_user( 3 );
	check_lifecycle( ! is_wp_error( $r ) && $r['done'] && 1 === $r['removed'] && 3 === $r['retained'] && count( LifecycleHarness::$notes ) === 3, 'Trusted erasure removes owned private Notes and retains other-owner private/shared Notes' );
	check_lifecycle( 8 === LifecycleHarness::$notes[2]['owner_user_id'] && 0 === LifecycleHarness::$notes[2]['created_by'] && 'anonymized-2' === LifecycleHarness::$notes[2]['capture_id'] && 'Keep authored text: created_by 3' === LifecycleHarness::$notes[2]['content'], 'Creator attribution on another owner private Note is anonymized without deletion' );
	check_lifecycle( 'anonymized-3' === LifecycleHarness::$notes[3]['capture_id'] && 0 === LifecycleHarness::$notes[3]['created_by'] && 'anonymized-action-3' === LifecycleHarness::$actions[0]['capture_id'] && 'anonymized-action-4' === LifecycleHarness::$actions[1]['capture_id'], 'Unique capture IDs survive shared anonymization' );
	$s = json_decode( LifecycleHarness::$revisions[0]['snapshot_json'], true );
	check_lifecycle( 0 === $s['note']['created_by'] && 0 === $s['assets'][0]['created_by'] && 0 === $s['references'][0]['created_by'] && 'Keep authored text: created_by 3' === $s['note']['content'], 'Known snapshot metadata anonymized, authored shared text preserved' );
	check_lifecycle( array( 'removed' => 0, 'retained' => 0, 'done' => true ) === lifecycle_service()->erase_user( 3 ), 'Privacy cleanup idempotent' );
	// Purging a board Note can add housekeeping attribution to a private Note
	// owned by somebody else. Erasing the purging actor must remove that
	// attribution while preserving the private owner's Note and authored text.
	LifecycleHarness::reset();
	LifecycleHarness::$notes = array(
		1 => LifecycleHarness::note( 1, 'board', 0, 7 ),
		2 => LifecycleHarness::note( 2, 'private', 8, 8 ),
		3 => LifecycleHarness::note( 3, 'private', 8, 7 ),
		4 => LifecycleHarness::note( 4, 'board', 0, 8 ),
	);
	LifecycleHarness::$references = array(
		array( 'note_id' => 2, 'target_type' => 'note', 'target_id' => 1, 'created_by' => 8 ),
		array( 'note_id' => 2, 'target_type' => 'note', 'target_id' => 4, 'created_by' => 7 ),
	);
	LifecycleHarness::$assets = array( array( 'note_id' => 2, 'created_by' => 7, 'storage_key' => lifecycle_key( 'd' ) ) );
	LifecycleHarness::$actions = array( array( 'id' => 51, 'note_id' => 2, 'actor_id' => 7, 'capture_id' => 'housekeeping-action', 'capture_hash' => str_repeat( 'a', 64 ) ) );
	$purge = lifecycle_service()->purge( 1, $good, 7 );
	check_lifecycle( ! is_wp_error( $purge ) && 7 === LifecycleHarness::$notes[2]['updated_by'] && 7 === LifecycleHarness::$revisions[0]['actor_id'], 'Board purge adds private incoming-reference housekeeping attribution' );
	$body = LifecycleHarness::$notes[2]['content'];
	$erase = lifecycle_service()->erase_user( 7 );
	check_lifecycle( ! is_wp_error( $erase ) && $erase['done'] && 0 === $erase['removed'] && 2 === $erase['retained'] && 8 === LifecycleHarness::$notes[2]['owner_user_id'] && $body === LifecycleHarness::$notes[2]['content'], 'Erasing board purger converges while preserving the other owner private Note' );
	$snapshot = json_decode( LifecycleHarness::$revisions[0]['snapshot_json'], true );
	check_lifecycle( 0 === LifecycleHarness::$notes[2]['updated_by'] && 0 === LifecycleHarness::$revisions[0]['actor_id'] && 0 === $snapshot['note']['updated_by'] && 8 === $snapshot['note']['owner_user_id'] && $body === $snapshot['note']['content'], 'Other owner private current and historical housekeeping attribution is anonymized' );
	check_lifecycle( 0 === LifecycleHarness::$references[0]['created_by'] && 0 === LifecycleHarness::$assets[0]['created_by'] && 0 === LifecycleHarness::$actions[0]['actor_id'] && 0 === $snapshot['references'][0]['created_by'] && 0 === $snapshot['assets'][0]['created_by'], 'Retained private reference asset action and known snapshot identities are anonymized' );
	check_lifecycle( 8 === LifecycleHarness::$notes[3]['owner_user_id'] && 0 === LifecycleHarness::$notes[3]['created_by'] && 'anonymized-3' === LifecycleHarness::$notes[3]['capture_id'], 'Other owner private Note is retained when creator is the erased actor' );
	check_lifecycle( array( 'removed' => 0, 'retained' => 0, 'done' => true ) === lifecycle_service()->erase_user( 7 ), 'Retained private cleanup is idempotent' );
	LifecycleHarness::reset(); for ( $i = 1; $i <= 25; ++$i ) { LifecycleHarness::$notes[$i] = LifecycleHarness::note( $i ); }
	$privacy = new NotePrivacyRegistrar(); $privacy->register();
	check_lifecycle( isset( $GLOBALS['hooks']['deleted_user'] ) && 3 === $GLOBALS['hooks']['deleted_user'][1] && ! isset( $GLOBALS['hooks']['delete_user'] ) && ! isset( $GLOBALS['hooks']['remove_user_from_blog'] ), 'Completed account deletion hook only' );
	$e = $privacy->export_personal_data( 'synthetic@example.test', 1 );
	check_lifecycle( count( $e['data'] ) === 20 && ! $e['done'] && 'pandatask-note-1' === $e['data'][0]['item_id'], 'Standard privacy export stable item IDs and batch 20' );
	$first = $privacy->erase_personal_data( 'synthetic@example.test', 1 ); $last = $privacy->erase_personal_data( 'synthetic@example.test', 2 );
	check_lifecycle( ! $first['done'] && $last['done'] && array() === LifecycleHarness::$notes, 'Eraser first remaining batch never skips removed rows' );
	LifecycleHarness::reset(); $privacy->deleted_user( 3, null, new WP_User( 3, 'deleted@example.test' ) );
	check_lifecycle( array() === LifecycleHarness::$notes && $privacy->erase_personal_data( 'unknown@example.test' )['done'], 'Completed deleted_user uses captured ID and unknown email finishes' );
	LifecycleHarness::reset(); $GLOBALS['lifecycle_existing_users'] = array( 3 => new WP_User( 3, 'deleted@example.test' ) ); $privacy->deleted_user( 3, null, new WP_User( 3, 'deleted@example.test' ) );
	check_lifecycle( 1 === count( LifecycleHarness::$notes ), 'Multisite site removal with existing account leaves Notes untouched' );
	$GLOBALS['lifecycle_existing_users'] = array();
	LifecycleHarness::reset(); LifecycleHarness::$action_schema = false;
	check_lifecycle( ! is_wp_error( lifecycle_service()->purge( 1, $good, 3 ) ), 'Older pure fixture without action schema supported' );
	LifecycleHarness::reset(); LifecycleHarness::$fail = 'SHOW TABLES';
	check_lifecycle( is_wp_error( lifecycle_service()->purge( 1, $good, 3 ) ) && isset( LifecycleHarness::$notes[1] ), 'Optional action-schema read failure rolls back' );
	LifecycleHarness::reset(); LifecycleHarness::$notes[1] = LifecycleHarness::note( 1, 'board', 0, 3 );
	$r = ( new NotePrivacyRegistrar() )->erase_personal_data( 'synthetic@example.test' );
	check_lifecycle( $r['items_retained'] && $r['items_removed'] && array( 'Notes owned by other people or shared boards were retained; personal attribution was anonymised.' ) === $r['messages'], 'Retained material reported with the approved ownership message' );
	echo 'Notes lifecycle checks passed: ' . $checks . "\n";
	} finally {
		lifecycle_cleanup( LIFECYCLE_SCRATCH );
	}
}
