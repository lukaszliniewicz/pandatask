<?php
/**
 * Database-free capture titles, client names, Inbox tasks and receipts using in-memory stand-ins.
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
	function __( string $text, string $domain = '' ): string { return $text; }
	function wp_unslash( string $text ): string { return stripslashes( $text ); }
	function wp_parse_url( string $url ): array|false { return parse_url( $url ); }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
	function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' ); }
	function wp_strip_all_tags( string $html, bool $remove_breaks = false ): string { return strip_tags( $html ); }
	function wp_kses_allowed_html( string $context ): array {
		return array_fill_keys( array( 'p', 'br', 'strong', 'em', 'a', 'ul', 'ol', 'li', 'blockquote', 'code', 'pre', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'figure', 'figcaption', 'div', 'span', 'table', 'thead', 'tbody', 'tr', 'th', 'td' ), array() );
	}
	function wp_kses( string $html, array $allowed ): string {
		$html = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', '', $html );
		if ( ! $allowed ) { return strip_tags( $html ); }
		$tags = '';
		foreach ( array_keys( $allowed ) as $tag ) { $tags .= '<' . $tag . '>'; }
		return strip_tags( $html, $tags );
	}
	function sanitize_text_field( mixed $value ): string {
		$value = strip_tags( (string) $value );
		$value = (string) preg_replace( '/[\r\n\t ]+/', ' ', $value );
		return trim( $value );
	}
	function sanitize_key( mixed $value ): string { return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ); }
	function esc_url_raw( mixed $url ): string { return is_string( $url ) ? $url : ''; }
	function absint( mixed $value ): int { return abs( (int) $value ); }
	function current_time( string $type = 'mysql', bool $gmt = false ): string { return gmdate( 'Y-m-d H:i:s' ); }
	function apply_filters( string $name, mixed $value ): mixed { return $value; }

	final class CaptureTasksHarness {
		public static array $ledger = array();
		public static int $ledger_next = 1;
		public static array $notes = array();
		public static int $note_next = 10;
		public static array $note_sources = array();
		public static array $note_references = array();
		public static array $note_revisions = array();
		public static array $note_assets = array();
		public static int $note_asset_next = 500;
		public static array $tasks = array();
		public static int $task_next = 200;
		public static array $task_actions = array();
		public static array $staging = array();
		public static array $assembled_meta = array();
		public static array $published = array();
		public static int $key_next = 1;
		public static array $task_create_calls = array();
		public static int $writer_calls = 0;
		public static int $graph_locks = 0;
		public static ?WP_Error $fail_next_task = null;
		public static bool $fail_task_after_before_commit = false;
		public static bool $reject_task_columns = false;
		public static $on_lock_note = null;

		public static function reset(): void {
			self::$ledger = array();
			self::$ledger_next = 1;
			self::$notes = array();
			self::$note_next = 10;
			self::$note_sources = array();
			self::$note_references = array();
			self::$note_revisions = array();
			self::$note_assets = array();
			self::$note_asset_next = 500;
			self::$tasks = array();
			self::$task_next = 200;
			self::$task_actions = array();
			self::$staging = array();
			self::$assembled_meta = array();
			self::$published = array();
			self::$key_next = 1;
			self::$task_create_calls = array();
			self::$writer_calls = 0;
			self::$graph_locks = 0;
			self::$fail_next_task = null;
			self::$fail_task_after_before_commit = false;
			self::$reject_task_columns = false;
			self::$on_lock_note = null;
		}

		public static function snapshot(): array {
			return array(
				'ledger'          => self::$ledger,
				'notes'           => self::$notes,
				'note_sources'    => self::$note_sources,
				'note_references' => self::$note_references,
				'note_revisions'  => self::$note_revisions,
				'note_assets'     => self::$note_assets,
				'tasks'           => self::$tasks,
				'task_actions'    => self::$task_actions,
			);
		}

		public static function restore( array $snapshot ): void {
			self::$ledger = $snapshot['ledger'];
			self::$notes = $snapshot['notes'];
			self::$note_sources = $snapshot['note_sources'];
			self::$note_references = $snapshot['note_references'];
			self::$note_revisions = $snapshot['note_revisions'];
			self::$note_assets = $snapshot['note_assets'];
			self::$tasks = $snapshot['tasks'];
			self::$task_actions = $snapshot['task_actions'];
		}

		public static function store_sources( array $sources ): array {
			foreach ( $sources as &$source ) {
				if ( null !== ( $source['captured_at'] ?? null ) ) {
					$source['captured_at'] = str_replace( array( 'T', 'Z' ), array( ' ', '' ), $source['captured_at'] );
				}
			}
			unset( $source );
			return $sources;
		}

		public static function edit_note( int $id, array $changes = array() ): void {
			if ( ! isset( self::$notes[ $id ] ) ) { throw new RuntimeException( 'Missing synthetic note.' ); }
			self::$notes[ $id ] = array_merge( self::$notes[ $id ], $changes, array( 'version' => (int) self::$notes[ $id ]['version'] + 1, 'updated_at' => '2026-10-16 00:02:00' ) );
		}

		public static function delete_note( int $id ): void {
			unset( self::$notes[ $id ], self::$note_sources[ $id ], self::$note_references[ $id ], self::$note_revisions[ $id ], self::$note_assets[ $id ] );
		}

		public static function delete_task( int $id ): void {
			unset( self::$tasks[ $id ] );
		}

		public static function trash_note( int $id ): void {
			if ( ! isset( self::$notes[ $id ] ) ) { throw new RuntimeException( 'Missing synthetic note.' ); }
			self::$notes[ $id ]['trashed_at'] = '2026-10-16 00:03:00';
		}

		public static function age_ledger_row( int $id ): void {
			self::$ledger[ $id ]['updated_at'] = gmdate( 'Y-m-d H:i:s', time() - 604801 );
		}
	}
}

namespace Pandatask\Infrastructure\Media {
	final class CaptureStagingStore {
		public function __construct( private ?NoteAssetStorage $storage = null ) {}

		public function put( string $generation, string $asset_id, int $index, string $bytes ): bool {
			$existing = \CaptureTasksHarness::$staging[ $generation ][ $asset_id ][ $index ] ?? null;
			if ( null !== $existing ) { return $existing === $bytes; }
			\CaptureTasksHarness::$staging[ $generation ][ $asset_id ][ $index ] = $bytes;
			return true;
		}

		public function missing( string $generation, array $asset ): array {
			$missing = array();
			$count   = (int) ceil( $asset['byte_length'] / 1048576 );
			for ( $i = 0; $i < $count; ++$i ) {
				if ( ! isset( \CaptureTasksHarness::$staging[ $generation ][ $asset['asset_id'] ][ $i ] ) ) { $missing[] = $i; }
			}
			return $missing;
		}

		public function assemble( string $generation, array $asset ): string {
			if ( $this->missing( $generation, $asset ) ) { throw new \UnexpectedValueException( 'Missing chunks.' ); }
			$bytes = '';
			for ( $i = 0; $i < (int) ceil( $asset['byte_length'] / 1048576 ); ++$i ) {
				$bytes .= \CaptureTasksHarness::$staging[ $generation ][ $asset['asset_id'] ][ $i ];
			}
			if ( hash( 'sha256', $bytes ) !== $asset['sha256'] ) { throw new \UnexpectedValueException( 'Digest mismatch.' ); }
			$path = 'staging://' . $generation . '/' . $asset['asset_id'];
			\CaptureTasksHarness::$assembled_meta[ $path ] = array(
				'mime_type'    => $asset['mime_type'],
				'bytes'        => $asset['byte_length'],
				'content_hash' => $asset['sha256'],
				'width'        => $asset['width'],
				'height'       => $asset['height'],
				'duration_ms'  => $asset['duration_ms'],
				'sample_rate'  => $asset['sample_rate'],
				'channels'     => $asset['channels'],
				'bytes_raw'    => $bytes,
			);
			return $path;
		}

		public function remove( string $generation ): void {
			unset( \CaptureTasksHarness::$staging[ $generation ] );
		}
	}

	final class NoteAssetStorage {
		public function validate_file( string $path, string $filename, string $alt, string $kind ): array|\WP_Error {
			$meta = \CaptureTasksHarness::$assembled_meta[ $path ] ?? null;
			return null === $meta ? new \WP_Error( 'storage', 'Missing synthetic original.' ) : $meta;
		}

		public function allocate_key( string $mime_type ): string {
			return 'synthetic-key-' . \CaptureTasksHarness::$key_next++;
		}

		public function write_file( string $path, string $mime_type, string $key ): bool|\WP_Error {
			$meta = \CaptureTasksHarness::$assembled_meta[ $path ] ?? null;
			if ( null === $meta ) { return new \WP_Error( 'storage', 'Missing synthetic original.' ); }
			\CaptureTasksHarness::$published[ $key ] = $meta['bytes_raw'];
			return true;
		}

		public function delete_managed( string $key ): bool|\WP_Error {
			unset( \CaptureTasksHarness::$published[ $key ] );
			return true;
		}
	}
}

namespace Pandatask\Infrastructure\Persistence {
	final class NoteRepository {
		public function find_note( int $id ): ?array { return \CaptureTasksHarness::$notes[ $id ] ?? null; }
		public function lock_note( int $id ): ?array {
			$hook = \CaptureTasksHarness::$on_lock_note;
			if ( is_callable( $hook ) ) { $hook( $id ); }
			return $this->find_note( $id );
		}
		public function find_capture( int $actor, string $capture_id ): ?array {
			foreach ( \CaptureTasksHarness::$notes as $note ) {
				if ( (int) $note['created_by'] === $actor && $note['capture_id'] === $capture_id ) { return $note; }
			}
			return null;
		}
		public function sources( int $id ): array { return \CaptureTasksHarness::$note_sources[ $id ] ?? array(); }
		public function references( int $id ): array { return \CaptureTasksHarness::$note_references[ $id ] ?? array(); }
		public function replace_sources( int $id, array $sources ): bool {
			\CaptureTasksHarness::$note_sources[ $id ] = \CaptureTasksHarness::store_sources( $sources );
			return true;
		}
		public function add_reference( int $note_id, string $type, int $target_id, string $relation, int $actor ): bool {
			\CaptureTasksHarness::$note_references[ $note_id ][] = array( 'target_type' => $type, 'target_id' => $target_id, 'relation_type' => $relation, 'created_by' => $actor );
			return true;
		}
		public function update_note( int $id, array $fields, int $actor, bool $bump_version = true ): bool {
			if ( ! isset( \CaptureTasksHarness::$notes[ $id ] ) ) { return false; }
			$note = \CaptureTasksHarness::$notes[ $id ];
			if ( $bump_version ) { $note['version'] = (int) $note['version'] + 1; }
			$note = array_merge( $note, $fields, array( 'updated_by' => $actor, 'updated_at' => '2026-10-16 00:01:00' ) );
			\CaptureTasksHarness::$notes[ $id ] = $note;
			return true;
		}
		public function record_revision( int $id, int $actor, string $origin, string $event ): bool {
			if ( ! isset( \CaptureTasksHarness::$notes[ $id ] ) ) { return false; }
			\CaptureTasksHarness::$note_revisions[ $id ][] = array( 'version' => (int) \CaptureTasksHarness::$notes[ $id ]['version'], 'actor_id' => $actor, 'event' => $event, 'origin' => $origin );
			return true;
		}
		public static function query_failed(): bool { return false; }
		public static function storage_error(): \WP_Error { return new \WP_Error( 'pandatask_note_storage_failed', 'The note could not be saved.', array( 'status' => 500 ) ); }
	}

	final class NoteAssetRepository {
		public function insert_asset( int $note_id, array $metadata, int $actor ): int|\WP_Error {
			$id = ++\CaptureTasksHarness::$note_asset_next;
			\CaptureTasksHarness::$note_assets[ $note_id ][] = array_merge( $metadata, array( 'id' => $id, 'note_id' => $note_id, 'created_by' => $actor ) );
			return $id;
		}
		public function link( int $note_id, int $asset_id ): bool { return true; }
	}

	final class NoteActionRepository {
		public function find_capture( int $actor, string $capture_id ): array|null|\WP_Error {
			foreach ( \CaptureTasksHarness::$task_actions as $action ) {
				if ( (int) $action['actor_id'] === $actor && $action['capture_id'] === $capture_id ) { return $action; }
			}
			return null;
		}
		public function insert( int $note_id, int $actor, string $capture_id, string $digest, int $task_id ): bool {
			$existing = $this->find_capture( $actor, $capture_id );
			if ( is_array( $existing ) ) { return false; }
			\CaptureTasksHarness::$task_actions[] = array( 'note_id' => $note_id, 'actor_id' => $actor, 'capture_id' => $capture_id, 'capture_hash' => $digest, 'task_id' => $task_id );
			return true;
		}
	}

	final class CaptureIngestRepository {
		public function serialized( int $actor, callable $callback ): mixed { return $callback(); }

		public function find( int $actor, string $capture_id ): ?array {
			foreach ( \CaptureTasksHarness::$ledger as $row ) {
				if ( (int) $row['actor_user_id'] === $actor && $row['capture_id'] === $capture_id ) { return $row; }
			}
			return null;
		}

		public function reserve( int $actor, array $manifest, string $raw, string $digest ): array {
			$now = gmdate( 'Y-m-d H:i:s' );
			$id  = \CaptureTasksHarness::$ledger_next++;
			$row = array(
				'id'             => $id,
				'actor_user_id'  => $actor,
				'capture_id'     => $manifest['capture_id'],
				'request_digest' => $digest,
				'manifest_json'  => $raw,
				'state'          => 'uploading',
				'generation'     => bin2hex( random_bytes( 24 ) ),
				'note_id'        => null,
				'note_version'   => null,
				'journal_json'   => '{}',
				'reserved_bytes' => array_sum( array_column( $manifest['assets'], 'byte_length' ) ),
				'created_at'     => $now,
				'updated_at'     => $now,
			);
			if ( isset( $manifest['destination'] ) ) {
				$row['task_id']     = null;
				$row['destination'] = $manifest['destination'];
			}
			if ( \CaptureTasksHarness::$reject_task_columns && ( array_key_exists( 'task_id', $row ) || array_key_exists( 'destination', $row ) ) ) {
				throw new \RuntimeException( 'Unknown capture ledger column.' );
			}
			\CaptureTasksHarness::$ledger[ $id ] = $row;
			return $row;
		}

		public function update( array $row, array $fields ): array {
			$id = (int) $row['id'];
			if ( ! isset( \CaptureTasksHarness::$ledger[ $id ] ) ) { throw new \RuntimeException( 'Capture storage unavailable.' ); }
			if ( \CaptureTasksHarness::$reject_task_columns && ( array_key_exists( 'task_id', $fields ) || array_key_exists( 'destination', $fields ) ) ) {
				throw new \RuntimeException( 'Unknown capture ledger column.' );
			}
			$fields['updated_at'] = gmdate( 'Y-m-d H:i:s' );
			\CaptureTasksHarness::$ledger[ $id ] = array_replace( \CaptureTasksHarness::$ledger[ $id ], $fields );
			return \CaptureTasksHarness::$ledger[ $id ];
		}

		public function admits( int $actor, int $bytes ): bool {
			$count = 0;
			$sum   = 0;
			foreach ( \CaptureTasksHarness::$ledger as $row ) {
				if ( (int) $row['actor_user_id'] === $actor && 'uploading' === $row['state'] ) { ++$count; $sum += (int) $row['reserved_bytes']; }
			}
			return $count < 10 && $sum + $bytes <= 536870912;
		}

		public function maintenance_page( int $after, int $limit ): array {
			$out = array();
			foreach ( \CaptureTasksHarness::$ledger as $row ) {
				if ( (int) $row['id'] > $after && ( 'uploading' === $row['state'] || '{}' !== $row['journal_json'] || 'committed' === $row['state'] ) ) {
					$out[] = array( 'id' => (int) $row['id'], 'actor_user_id' => (int) $row['actor_user_id'], 'capture_id' => $row['capture_id'] );
				}
			}
			usort( $out, static fn( array $a, array $b ): int => $a['id'] <=> $b['id'] );
			return array_slice( $out, 0, $limit );
		}

		public function actor_page( int $actor, int $page, int $limit = 20 ): array {
			$rows = array_values( array_filter( \CaptureTasksHarness::$ledger, static fn( array $row ): bool => (int) $row['actor_user_id'] === $actor ) );
			return array_slice( $rows, ( max( 1, $page ) - 1 ) * $limit, $limit );
		}

		public function erasure_batch( int $actor, int $limit ): array {
			$rows = array_values( array_filter( \CaptureTasksHarness::$ledger, static fn( array $row ): bool => (int) $row['actor_user_id'] === $actor && ( 'purged' !== $row['state'] || null !== $row['manifest_json'] || '{}' !== $row['journal_json'] ) ) );
			return array_slice( $rows, 0, $limit );
		}

		public function journal_count( string $key, int $except_id = 0 ): int {
			$count = 0;
			foreach ( \CaptureTasksHarness::$ledger as $row ) {
				if ( (int) $row['id'] === $except_id ) { continue; }
				$journal = json_decode( (string) $row['journal_json'], true );
				if ( ! is_array( $journal ) ) { throw new \RuntimeException( 'Capture storage unavailable.' ); }
				$count += in_array( $key, $journal, true ) ? 1 : 0;
			}
			return $count;
		}

		public function asset_count( string $key ): int {
			$count = 0;
			foreach ( \CaptureTasksHarness::$note_assets as $assets ) {
				foreach ( $assets as $asset ) { $count += ( $asset['storage_key'] ?? null ) === $key ? 1 : 0; }
			}
			return $count;
		}

		public function task_exists( int $task_id ): bool { return isset( \CaptureTasksHarness::$tasks[ $task_id ] ); }
	}
}

namespace Pandatask\Application\Note {
	final class NoteWriter {
		public function with_graph_locks( callable $callback ): array|\WP_Error {
			++\CaptureTasksHarness::$graph_locks;
			return $callback();
		}

		public function capture_prepared( array $input, array $initial_assets, int $actor, callable $before_commit, string $capture_digest ): array|\WP_Error {
			++\CaptureTasksHarness::$writer_calls;
			$existing = null;
			foreach ( \CaptureTasksHarness::$notes as $note ) {
				if ( (int) $note['created_by'] === $actor && $note['capture_id'] === ( $input['capture_id'] ?? '' ) ) { $existing = $note; break; }
			}
			if ( null !== $existing ) {
				if ( ! hash_equals( (string) $existing['capture_hash'], $capture_digest ) ) {
					return new \WP_Error( 'pandatask_note_capture_conflict', 'This capture key was used with different input.', array( 'status' => 409 ) );
				}
				return array( 'note' => $existing, 'replayed' => true );
			}
			$normalized = \Pandatask\Domain\Note\NoteInput::normalize( $input );
			if ( is_wp_error( $normalized ) ) { return $normalized; }
			$snapshot = \CaptureTasksHarness::snapshot();
			$id       = \CaptureTasksHarness::$note_next++;
			$now      = '2026-10-16 00:00:00';
			$note     = array(
				'id'             => $id,
				'scope'          => $normalized['scope'],
				'board_name'     => 'private' === $normalized['scope'] ? 'user_' . $actor : $normalized['board_name'],
				'owner_user_id'  => 'private' === $normalized['scope'] ? $actor : null,
				'created_by'     => $actor,
				'updated_by'     => $actor,
				'title'          => $normalized['title'],
				'content'        => $normalized['content'],
				'content_text'   => $normalized['content_text'],
				'instructions'   => $normalized['instructions'],
				'format_version' => 1,
				'category_id'    => $normalized['category_id'],
				'capture_id'     => $normalized['capture_id'],
				'capture_hash'   => $capture_digest,
				'version'        => 1,
				'created_at'     => $now,
				'updated_at'     => $now,
				'trashed_at'     => null,
			);
			\CaptureTasksHarness::$notes[ $id ]           = $note;
			\CaptureTasksHarness::$note_sources[ $id ]    = \CaptureTasksHarness::store_sources( $normalized['sources'] );
			\CaptureTasksHarness::$note_references[ $id ] = array();
			\CaptureTasksHarness::$note_revisions[ $id ]  = array( array( 'version' => 1, 'actor_id' => $actor, 'event' => 'captured', 'origin' => $normalized['origin'] ) );
			\CaptureTasksHarness::$note_assets[ $id ]     = array();
			foreach ( $initial_assets as $metadata ) {
				$asset_id = ++\CaptureTasksHarness::$note_asset_next;
				\CaptureTasksHarness::$note_assets[ $id ][] = array_merge( $metadata, array( 'id' => $asset_id, 'note_id' => $id, 'created_by' => $actor ) );
			}
			$receipt = $before_commit( $id, 1 );
			if ( is_wp_error( $receipt ) || false === $receipt ) {
				\CaptureTasksHarness::restore( $snapshot );
				return is_wp_error( $receipt ) ? $receipt : \Pandatask\Infrastructure\Persistence\NoteRepository::storage_error();
			}
			return array( 'note' => $note, 'replayed' => false );
		}

		public function change( int $id, int $expected_version, int $actor, string $origin, string $event, callable $callback ): array|\WP_Error {
			$note = \CaptureTasksHarness::$notes[ $id ] ?? null;
			if ( null === $note ) { return new \WP_Error( 'not_found', 'Not found.', array( 'status' => 404 ) ); }
			if ( (int) $note['version'] !== $expected_version ) {
				return new \WP_Error( 'pandatask_note_conflict', 'The note changed. Reload before retrying.', array( 'status' => 409, 'current_version' => (int) $note['version'] ) );
			}
			$snapshot = \CaptureTasksHarness::snapshot();
			$result   = $callback( new \Pandatask\Infrastructure\Persistence\NoteRepository(), $note );
			if ( is_wp_error( $result ) || ! is_array( $result ) || ! isset( $result['fields'], $result['changed'] ) ) {
				\CaptureTasksHarness::restore( $snapshot );
				return is_wp_error( $result ) ? $result : \Pandatask\Infrastructure\Persistence\NoteRepository::storage_error();
			}
			if ( $result['changed'] ) {
				\CaptureTasksHarness::$notes[ $id ] = array_merge( $note, $result['fields'], array( 'version' => (int) $note['version'] + 1, 'updated_by' => $actor, 'updated_at' => '2026-10-16 00:01:00' ) );
				\CaptureTasksHarness::$note_revisions[ $id ][] = array( 'version' => (int) $note['version'] + 1, 'actor_id' => $actor, 'event' => $event, 'origin' => $origin );
			}
			return array( 'note' => \CaptureTasksHarness::$notes[ $id ] );
		}
	}
}

namespace Pandatask\Application\Task {
	final class TaskMutationService {
		public function createTask( $data, array $context = array() ): int|\WP_Error {
			\CaptureTasksHarness::$task_create_calls[] = array( 'data' => $data, 'context_keys' => array_keys( $context ), 'has_before_commit' => isset( $context['before_commit'] ) );
			if ( null !== \CaptureTasksHarness::$fail_next_task ) {
				$error = \CaptureTasksHarness::$fail_next_task;
				\CaptureTasksHarness::$fail_next_task = null;
				return $error;
			}
			if ( array_key_exists( 'before_commit', $context ) && ! is_callable( $context['before_commit'] ) ) {
				return new \WP_Error( 'pandatask_invalid_task_callback', 'Invalid task transaction callback.', array( 'status' => 500 ) );
			}
			$actor = (int) ( $context['actor_id'] ?? 0 );
			$creator = (int) ( $context['creator_id'] ?? $actor );
			$name = sanitize_text_field( $data['name'] ?? '' );
			if ( '' === $name ) { return new \WP_Error( 'rest_invalid_param', 'Task name cannot be empty.', array( 'status' => 422 ) ); }
			$snapshot = \CaptureTasksHarness::snapshot();
			$task_id  = \CaptureTasksHarness::$task_next++;
			\CaptureTasksHarness::$tasks[ $task_id ] = array(
				'id'                  => $task_id,
				'board_name'          => $data['board_name'] ?? 'user_' . $actor,
				'name'                => $name,
				'description'         => \Pandatask\Application\Task\TaskDescriptionService::sanitize( $data['description'] ?? '' ),
				'status'              => $data['status'] ?? 'pending',
				'priority'            => (int) ( $data['priority'] ?? 5 ),
				'task_type'           => $data['task_type'] ?? 'task',
				'inbox_state'         => $data['inbox_state'] ?? null,
				'capture_source'      => $data['capture_source'] ?? null,
				'capture_url'         => $data['capture_url'] ?? null,
				'attachment_type'     => $data['attachment_type'] ?? null,
				'attachment_url'      => $data['attachment_url'] ?? null,
				'attachment_filename' => $data['attachment_filename'] ?? null,
				'is_recurring'        => ! empty( $data['is_recurring'] ) ? 1 : 0,
				'creator_id'          => $creator,
				'actor_id'            => $actor,
			);
			try {
				if ( isset( $context['before_commit'] ) ) {
					$result = $context['before_commit']( $task_id, $actor );
					if ( is_wp_error( $result ) ) {
						$current_notes = \CaptureTasksHarness::$notes;
						\CaptureTasksHarness::restore( $snapshot );
						if ( in_array( $result->get_error_code(), array( 'pandatask_note_conflict', 'pandatask_capture_note_missing', 'pandatask_capture_note_full' ), true ) ) {
							\CaptureTasksHarness::$notes = $current_notes;
						}
						return $result;
					}
					if ( \CaptureTasksHarness::$fail_task_after_before_commit ) {
						\CaptureTasksHarness::$fail_task_after_before_commit = false;
						throw new \RuntimeException( 'Synthetic task commit failure.' );
					}
				}
			} catch ( \Throwable $exception ) {
				\CaptureTasksHarness::restore( $snapshot );
				return new \WP_Error( 'pandatask_create_failed', 'The task could not be created.', array( 'status' => 500 ) );
			}
			return $task_id;
		}
	}
}

namespace Pandatask\Infrastructure\Notifications {
	final class TaskBoardUrlResolver {
		public static function resolve_note( $board_name, $note_id = 0 ): string|false {
			return (int) $note_id > 0 ? 'https://example.test/tasks/?pandatask_tab=notes&open_note=' . (int) $note_id : false;
		}
	}
}

namespace {
	// As in WordPress: the plugin's own classes load by themselves, Composer's packages do not.
	defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' );
	require dirname( __DIR__ ) . '/src/autoload.php';
	require dirname( __DIR__ ) . '/src/Domain/Capture/CaptureManifest.php';
	require dirname( __DIR__ ) . '/src/Domain/Note/NoteInput.php';
	require dirname( __DIR__ ) . '/src/Application/Task/TaskDescriptionService.php';
	require dirname( __DIR__ ) . '/src/Application/Capture/CaptureIngestService.php';

	use Pandatask\Application\Capture\CaptureIngestService;
	use Pandatask\Domain\Capture\CaptureManifest;
	use Pandatask\Domain\Note\NoteInput;

	$checks = 0;
	$check = static function ( bool $value, string $message ) use ( &$checks ): void {
		++$checks;
		if ( ! $value ) { throw new RuntimeException( $message ); }
	};
	$same = static function ( mixed $expected, mixed $actual, string $message ) use ( $check ): void {
		$check( $expected === $actual, $message . ' Expected ' . var_export( $expected, true ) . ', received ' . var_export( $actual, true ) . '.' );
	};
	$seq = 0;
	$uuid = static function () use ( &$seq ): string {
		++$seq;
		return sprintf( '0199a000-0000-7000-8000-%012x', $seq );
	};
	$make = static function (): CaptureIngestService {
		$storage = new \Pandatask\Infrastructure\Media\NoteAssetStorage();
		$staging = new \Pandatask\Infrastructure\Media\CaptureStagingStore( $storage );
		return new CaptureIngestService(
			new \Pandatask\Infrastructure\Persistence\CaptureIngestRepository(),
			$staging,
			$storage,
			new \Pandatask\Application\Note\NoteWriter(),
			new \Pandatask\Infrastructure\Persistence\NoteRepository(),
			new \Pandatask\Application\Task\TaskMutationService(),
			new \Pandatask\Infrastructure\Persistence\NoteActionRepository()
		);
	};
	$encode = static fn( array $manifest ): string => (string) json_encode( $manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	$submit = static function ( CaptureIngestService $service, array $manifest, int $actor = 7, ?string $fixed_raw = null ) use ( $encode ): array {
		$raw    = $fixed_raw ?? $encode( $manifest );
		$digest = hash( 'sha256', $raw );
		return array( $service->submit( $raw, $digest, $actor ), $raw, $digest );
	};
	$manifest = static function ( array $overrides = array() ) use ( $uuid, $encode ): array {
		$base = array(
			'protocol_version'     => 1,
			'capture_id'           => $uuid(),
			'kind'                 => 'text',
			'created_at_ms'        => 1792108800123,
			'text'                 => 'A synthetic capture.',
			'observation'          => null,
			'parent_capture_id'    => null,
			'parent_note_version'  => null,
			'assets'               => array(),
		);
		return array_merge( $base, $overrides );
	};
	$observation = static function ( array $overrides = array() ): array {
		return array_merge( array(
			'version'           => 1,
			'method'            => 'accessibility',
			'observed_at_ms'    => 1792108800123,
			'producer'          => 'pandatask-capture',
			'producer_version'  => '0.1.11',
			'application'       => 'Synthetic Reader',
			'window'            => 'Synthetic window',
			'document_title'    => 'Synthetic title',
			'document_uri'      => 'https://example.test/synthetic/page',
			'file_locator'      => null,
		), $overrides );
	};
	$png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aWQ0AAAAASUVORK5CYII=', true );
	$descriptor = static fn( string $bytes ): array => array(
		'asset_id'     => '0199a000-0000-7000-8000-000000000077',
		'kind'         => 'screenshot',
		'mime_type'    => 'image/png',
		'filename'     => 'synthetic.png',
		'byte_length'  => strlen( $bytes ),
		'sha256'       => hash( 'sha256', $bytes ),
		'width'        => 1,
		'height'       => 1,
		'duration_ms'  => null,
		'sample_rate'  => null,
		'channels'     => null,
	);
	$chunk = static function ( CaptureIngestService $service, array $manifest, string $bytes, int $actor = 7 ): array|\WP_Error {
		$asset = $manifest['assets'][0];
		return $service->chunk( $manifest['capture_id'], $asset['asset_id'], 0, $bytes, hash( 'sha256', $bytes ), $actor );
	};
	$legacy_keys = array( 'protocol_version', 'capture_id', 'request_digest', 'state', 'note_id', 'note_version', 'missing_chunks', 'replayed' );
	$task_keys   = array( 'protocol_version', 'capture_id', 'request_digest', 'state', 'note_id', 'note_version', 'missing_chunks', 'replayed', 'task_id' );
	$assert_keys = static function ( array $receipt, array $keys, string $message ) use ( $same ): void {
		$same( $keys, array_keys( $receipt ), $message . ' receipt keys.' );
	};
	$is_error = static function ( mixed $result, string $code, int $status, string $message ) use ( $check ): void {
		$check( is_wp_error( $result ) && $result->get_error_code() === $code && ( $result->get_error_data()['status'] ?? null ) === $status, $message );
	};

	// Capabilities stay additive and keep protocol version 1.
	CaptureTasksHarness::reset();
	$service = $make();
	$caps = $service->capabilities( 7 );
	$check( is_array( $caps ) && 1 === $caps['protocol_version'] && array( 'text', 'selection', 'audio', 'screenshot', 'annotation' ) === $caps['kinds'], 'Capabilities keep protocol version and existing kinds.' );
	$same( true, $caps['capture_titles'], 'Capabilities advertise capture titles.' );
	$same( true, $caps['capture_client_names'], 'Capabilities advertise client names.' );
	$same( true, $caps['capture_markdown'], 'Capabilities advertise Markdown.' );
	$same( array( 'text', 'selection', 'screenshot' ), $caps['capture_task_kinds'], 'Capabilities advertise task kinds.' );

	// Pinned legacy manifest: exact note, source, locator and digest.
	CaptureTasksHarness::reset();
	$service = $make();
	$fixture_raw = (string) file_get_contents( dirname( __DIR__ ) . '/desktop/contracts/text-v1.json' );
	$fixture_manifest = json_decode( $fixture_raw, true );
	[$legacy_receipt] = $submit( $service, $fixture_manifest, 7, $fixture_raw );
	$assert_keys( $legacy_receipt, $legacy_keys, 'Pinned legacy note' );
	$same( array(
		'protocol_version' => 1,
		'capture_id'       => '0199a000-0000-7000-8000-000000000001',
		'request_digest'   => 'dce7e0b1b565d7db040a76a58ac6279435ae5419eacf5c0b3a20a9d0fc0fdd1d',
		'state'            => 'committed',
		'note_id'          => 10,
		'note_version'     => 1,
		'missing_chunks'   => array(),
		'replayed'         => false,
	), $legacy_receipt, 'Pinned legacy receipt.' );
	$legacy_note = \CaptureTasksHarness::$notes[10];
	$same( '', $legacy_note['title'], 'Pinned legacy note title.' );
	$same( 'desktop:0199a000-0000-7000-8000-000000000001', $legacy_note['capture_id'], 'Pinned legacy note capture ID.' );
	$same( 'dce7e0b1b565d7db040a76a58ac6279435ae5419eacf5c0b3a20a9d0fc0fdd1d', $legacy_note['capture_hash'], 'Pinned legacy note digest.' );
	$same( 'private', $legacy_note['scope'], 'Pinned legacy note scope.' );
	$same( 'user_7', $legacy_note['board_name'], 'Pinned legacy note board.' );
	$same( '<p>A thought worth keeping.<br>' . "\n" . 'Zażółć gęślą jaźń 🐼</p>', $legacy_note['content'], 'Pinned legacy note content.' );
	$legacy_source = \CaptureTasksHarness::$note_sources[10][0];
	$same( 'pandatask-capture:v1', $legacy_source['namespace'], 'Pinned legacy source namespace.' );
	$same( '{"created_at_ms":1792108800123,"excerpt_truncated":false,"observation":null}', $legacy_source['locator_json'], 'Pinned legacy source locator.' );
	$same( '2026-10-16 00:00:00', $legacy_source['captured_at'], 'Pinned legacy captured time.' );
	$same( "A thought worth keeping.\nZażółć gęślą jaźń 🐼", $legacy_source['excerpt'], 'Pinned legacy source excerpt.' );
	$legacy_parsed = CaptureManifest::parse( $fixture_raw, hash( 'sha256', $fixture_raw ) );
	$check( is_array( $legacy_parsed ) && ! array_key_exists( 'title', $legacy_parsed ) && ! array_key_exists( 'destination', $legacy_parsed ) && ! array_key_exists( 'client_name', $legacy_parsed ), 'Absent optional fields stay absent from parsed manifests.' );
	$legacy_source_input = CaptureManifest::source( $legacy_parsed );
	$same( array( 'created_at_ms', 'observation', 'excerpt_truncated' ), array_keys( (array) $legacy_source_input['locator'] ), 'Pinned legacy locator field order.' );

	// A formatted note is stored converted; its receipt and source are those of any other note.
	CaptureTasksHarness::reset();
	$service = $make();
	$formatted_raw = (string) file_get_contents( dirname( __DIR__ ) . '/desktop/contracts/markdown-note-v1.json' );
	$formatted = json_decode( $formatted_raw, true );
	[$formatted_receipt] = $submit( $service, $formatted, 7, $formatted_raw );
	$assert_keys( $formatted_receipt, $legacy_keys, 'Formatted note' );
	$formatted_note = \CaptureTasksHarness::$notes[ $formatted_receipt['note_id'] ];
	$same( "<p><strong>Order</strong> the chairs</p>\n<ul>\n<li>twelve folding</li>\n<li><a href=\"https://example.test/benches\">two benches</a></li>\n</ul>\n", $formatted_note['content'], 'Formatted note content.' );
	$same( 'Order the chairs twelve folding two benches', $formatted_note['content_text'], 'Formatted note search text has no signs.' );
	$same( $formatted['text'], \CaptureTasksHarness::$note_sources[ $formatted_receipt['note_id'] ][0]['excerpt'], 'Formatted note source keeps the typed text.' );
	[$formatted_replay] = $submit( $service, $formatted, 7, $formatted_raw );
	$same( array( true, $formatted_receipt['note_id'] ), array( $formatted_replay['replayed'], $formatted_replay['note_id'] ), 'Formatted note replays.' );

	// Without the mark, the same signs are only text.
	[$unmarked_receipt] = $submit( $service, $manifest( array( 'text' => '**Order** the chairs' ) ) );
	$same( '<p>**Order** the chairs</p>', \CaptureTasksHarness::$notes[ $unmarked_receipt['note_id'] ]['content'], 'Unmarked text is not converted.' );

	// Text that cannot be converted whole is kept as it was typed.
	[$kept_receipt] = $submit( $service, $manifest( array( 'text' => "[todo]: call\n\n**now**", 'content_format' => 'markdown' ) ) );
	$same( '<p>[todo]: call</p><p>**now**</p>', \CaptureTasksHarness::$notes[ $kept_receipt['note_id'] ]['content'], 'A link definition is not lost.' );

	// A formatted task is named after its words, and keeps the formatting in its description.
	[$formatted_task] = $submit( $service, $manifest( array( 'text' => "- **Order** the [chairs](https://example.test/chairs)\n- Book the hall", 'content_format' => 'markdown', 'destination' => 'task' ) ) );
	$assert_keys( $formatted_task, $task_keys, 'Formatted task' );
	$formatted_task_row = \CaptureTasksHarness::$tasks[ $formatted_task['task_id'] ];
	$same( 'Order the chairs', $formatted_task_row['name'], 'Formatted task name has no signs.' );
	$check( str_contains( $formatted_task_row['description'], '<li><strong>Order</strong> the <a href="https://example.test/chairs">chairs</a></li>' ), 'Formatted task keeps its link and list.' );
	[$linked_task] = $submit( $service, $manifest( array( 'text' => '[Chairs](https://example.test/chairs)', 'content_format' => 'markdown', 'destination' => 'task' ) ) );
	$linked_task_row = \CaptureTasksHarness::$tasks[ $linked_task['task_id'] ];
	$same( 'Chairs', $linked_task_row['name'], 'A task of one link is named after it.' );
	$check( str_contains( $linked_task_row['description'], 'https://example.test/chairs' ), 'The address of a one-link task stays in its description.' );

	// Text-only task receipt, inbox fields, replay and atomic ledger failure.
	CaptureTasksHarness::reset();
	$service = $make();
	$text_task_manifest = $manifest( array(
		'text'        => "Plan the launch.\n\nInvite the volunteers on Friday.",
		'title'       => 'Launch plan',
		'destination' => 'task',
		'observation' => $observation(),
	) );
	[$text_receipt, $text_raw, $text_digest] = $submit( $service, $text_task_manifest );
	$assert_keys( $text_receipt, $task_keys, 'Text task' );
	$same( 'committed', $text_receipt['state'], 'Text task committed.' );
	$same( null, $text_receipt['note_id'], 'Text task has no note ID.' );
	$same( null, $text_receipt['note_version'], 'Text task has no note version.' );
	$same( 200, $text_receipt['task_id'], 'Text task ID.' );
	$same( array(), $text_receipt['missing_chunks'], 'Text task has no missing chunks.' );
	$same( 0, count( \CaptureTasksHarness::$notes ), 'Text task creates no note.' );
	$same( 1, count( \CaptureTasksHarness::$tasks ), 'Text task creates one task.' );
	$created = \CaptureTasksHarness::$tasks[200];
	$same( 'user_7', $created['board_name'], 'Text task goes to actor inbox board.' );
	$same( 'untriaged', $created['inbox_state'], 'Text task is untriaged.' );
	$same( 'pending', $created['status'], 'Text task status.' );
	$same( 5, $created['priority'], 'Text task priority.' );
	$same( 'task', $created['task_type'], 'Text task type.' );
	$same( 'desktop', $created['capture_source'], 'Text task capture source.' );
	$same( 7, $created['creator_id'], 'Text task creator.' );
	$same( 'Launch plan', $created['name'], 'Title wins as task name.' );
	$same( '<p>Plan the launch.</p><p>Invite the volunteers on Friday.</p>', $created['description'], 'Task description keeps the whole text and paragraphs.' );
	$same( 'https://example.test/synthetic/page', $created['capture_url'], 'HTTP observation URI becomes capture URL.' );
	$same( 'link', $created['attachment_type'], 'Inbox link attachment type.' );
	$same( 'https://example.test/synthetic/page', $created['attachment_url'], 'Inbox link attachment URL.' );
	$same( 'Launch plan', $created['attachment_filename'], 'Inbox link attachment name.' );
	$same( array( 'actor_id', 'creator_id', 'before_commit' ), \CaptureTasksHarness::$task_create_calls[0]['context_keys'], 'Text task uses createTask before_commit hook.' );
	[$text_replay] = $submit( $service, $text_task_manifest );
	$check( is_array( $text_replay ) && true === $text_replay['replayed'] && $text_replay['task_id'] === 200, 'Lost text task response replays the same task.' );
	$same( 1, count( \CaptureTasksHarness::$tasks ), 'Text task replay creates nothing.' );

	CaptureTasksHarness::reset();
	$service = $make();
	$atomic_manifest = $manifest( array( 'text' => 'Atomic text task', 'destination' => 'task' ) );
	\CaptureTasksHarness::$fail_task_after_before_commit = true;
	[$failed_atomic] = $submit( $service, $atomic_manifest );
	$is_error( $failed_atomic, 'pandatask_create_failed', 500, 'Task transaction failure is reported.' );
	$same( 0, count( \CaptureTasksHarness::$tasks ), 'Failed task transaction leaves no task.' );
	$atomic_id = $atomic_manifest['capture_id'];
	$atomic_row = \CaptureTasksHarness::$ledger[1];
	$same( 'uploading', $atomic_row['state'], 'Failed task transaction rolls back ledger acceptance.' );
	$same( null, $atomic_row['task_id'], 'Failed task transaction keeps no task ID.' );
	$same( 'task', $atomic_row['destination'], 'Ledger records task destination before commit.' );
	[$atomic_retry] = $submit( $service, $atomic_manifest );
	$check( is_array( $atomic_retry ) && 'committed' === $atomic_retry['state'] && is_int( $atomic_retry['task_id'] ) && $atomic_retry['task_id'] > 0, 'Text task retry after rollback succeeds once.' );
	$same( 1, count( \CaptureTasksHarness::$tasks ), 'Text task retry leaves one task.' );

	// Name derivation, description repetition, word cut, title precedence and file URL exclusion.
	CaptureTasksHarness::reset();
	$service = $make();
	$only_name = $manifest( array( 'text' => "  Only a task name.  \n", 'destination' => 'task' ) );
	[$only_receipt] = $submit( $service, $only_name );
	$only_task = \CaptureTasksHarness::$tasks[ $only_receipt['task_id'] ];
	$same( 'Only a task name.', $only_task['name'], 'Task name comes from first non-blank text line.' );
	$same( '', $only_task['description'], 'Text that is only the name is not repeated.' );
	$same( null, $only_task['capture_url'], 'No observation gives no capture URL.' );
	$same( null, $only_task['attachment_type'], 'No URL adds no link attachment.' );

	CaptureTasksHarness::reset();
	$service = $make();
	$words = array_fill( 0, 60, 'word' );
	$long_line = implode( ' ', $words );
	$long_manifest = $manifest( array( 'kind' => 'selection', 'text' => $long_line, 'destination' => 'task', 'observation' => $observation( array( 'document_uri' => 'file:///synthetic/local.txt' ) ) ) );
	[$long_receipt] = $submit( $service, $long_manifest );
	$long_task = \CaptureTasksHarness::$tasks[ $long_receipt['task_id'] ];
	$same( implode( ' ', array_slice( $words, 0, 51 ) ), $long_task['name'], 'Long task name is cut at a word boundary.' );
	$check( strlen( $long_task['name'] ) <= 255, 'Task name respects its limit.' );
	$same( '<p>' . $long_line . '</p>', $long_task['description'], 'Long text remains the full description.' );
	$same( null, $long_task['capture_url'], 'Local file URI is not a task capture URL.' );

	CaptureTasksHarness::reset();
	$service = $make();
	$title_only = $manifest( array( 'text' => 'Different body stays as description.', 'title' => 'Explicit title', 'destination' => 'task' ) );
	[$title_receipt] = $submit( $service, $title_only );
	$title_task = \CaptureTasksHarness::$tasks[ $title_receipt['task_id'] ];
	$same( 'Explicit title', $title_task['name'], 'Explicit title wins over text.' );
	$same( '<p>Different body stays as description.</p>', $title_task['description'], 'Description keeps text when it differs from title.' );

	// Plain-text descriptions escape markup, keep paragraphs and line breaks.
	CaptureTasksHarness::reset();
	$service = $make();
	$markup_text = "Anna <anna@example.org>\n\nVec<String> and if x < 5 and y > 3\n\nLiteral <img src=\"x\" onerror=\"alert(1)\"> tag";
	$markup_manifest = $manifest( array( 'text' => $markup_text, 'title' => 'Angle brackets', 'destination' => 'task' ) );
	[$markup_receipt] = $submit( $service, $markup_manifest );
	$markup_task = \CaptureTasksHarness::$tasks[ $markup_receipt['task_id'] ];
	$markup_stored = $markup_task['description'];
	$markup_rendered = \Pandatask\Application\Task\TaskDescriptionService::render( $markup_stored );
	$check( str_contains( $markup_stored, '<p>Anna &lt;anna@example.org&gt;</p>' ), 'Angle brackets in stored description are escaped.' );
	$check( str_contains( $markup_stored, '<p>Vec&lt;String&gt; and if x &lt; 5 and y &gt; 3</p>' ), 'Generic type and comparison text survives escaped.' );
	$check( str_contains( $markup_stored, '&lt;img src=&quot;x&quot; onerror=&quot;alert(1)&quot;&gt;' ) && ! str_contains( $markup_stored, '<img' ), 'Literal img markup stays escaped text in storage.' );
	$check( str_contains( $markup_rendered, 'Anna &lt;anna@example.org&gt;' ) && str_contains( $markup_rendered, '&lt;img src=&quot;x&quot;' ) && ! str_contains( $markup_rendered, '<img' ) && 3 === substr_count( $markup_rendered, '<p>' ), 'Rendered description keeps escaped text and separate paragraphs.' );

	CaptureTasksHarness::reset();
	$service = $make();
	$lines_manifest = $manifest( array( 'text' => "First line\nSecond line\n\nNew paragraph", 'title' => 'Line breaks', 'destination' => 'task' ) );
	[$lines_receipt] = $submit( $service, $lines_manifest );
	$lines_task = \CaptureTasksHarness::$tasks[ $lines_receipt['task_id'] ];
	$lines_rendered = \Pandatask\Application\Task\TaskDescriptionService::render( $lines_task['description'] );
	$check( str_contains( $lines_task['description'], '<p>First line<br>' . "\n" . 'Second line</p><p>New paragraph</p>' ), 'Single line breaks and blank-line paragraphs stay in stored description.' );
	$check( str_contains( $lines_rendered, 'First line<br>' ) && str_contains( $lines_rendered, '<p>New paragraph</p>' ), 'Rendered description keeps line breaks and paragraphs.' );

	// Name fallback, lost label characters and markup-only labels.
	CaptureTasksHarness::reset();
	$service = $make();
	$lost_line_manifest = $manifest( array( 'text' => 'Anna <anna@example.org>', 'destination' => 'task' ) );
	[$lost_line_receipt] = $submit( $service, $lost_line_manifest );
	$lost_line_task = \CaptureTasksHarness::$tasks[ $lost_line_receipt['task_id'] ];
	$same( 'Anna', $lost_line_task['name'], 'Single text line losing bracketed characters still names the task.' );
	$same( '<p>Anna &lt;anna@example.org&gt;</p>', $lost_line_task['description'], 'Single text line losing characters keeps whole text as description.' );

	CaptureTasksHarness::reset();
	$service = $make();
	$markup_first_manifest = $manifest( array( 'text' => "<b></b>\nSecond real line\n\nThird paragraph", 'destination' => 'task' ) );
	[$markup_first_receipt] = $submit( $service, $markup_first_manifest );
	$markup_first_task = \CaptureTasksHarness::$tasks[ $markup_first_receipt['task_id'] ];
	$same( 'Second real line', $markup_first_task['name'], 'All-markup first line falls back to the next line.' );
	$check( str_contains( $markup_first_task['description'], '<p>&lt;b&gt;&lt;/b&gt;<br>' ) && str_contains( $markup_first_task['description'], 'Second real line' ) && str_contains( $markup_first_task['description'], '<p>Third paragraph</p>' ), 'All-markup first line stays in escaped description text.' );

	CaptureTasksHarness::reset();
	$service = $make();
	$lost_title_manifest = $manifest( array( 'text' => "Real line\nSecond line", 'title' => '<foo>', 'destination' => 'task' ) );
	[$lost_title_receipt] = $submit( $service, $lost_title_manifest );
	$lost_title_task = \CaptureTasksHarness::$tasks[ $lost_title_receipt['task_id'] ];
	$same( 'Real line', $lost_title_task['name'], 'Markup-only title falls back to first surviving text line.' );
	$check( str_starts_with( $lost_title_task['description'], '<p>&lt;foo&gt;</p><p>Real line<br>' ) && str_contains( $lost_title_task['description'], 'Second line' ), 'Lost title leads the description as its own paragraph before the whole text.' );

	CaptureTasksHarness::reset();
	$service = $make();
	$markup_only = $manifest( array( 'text' => '<em></em>', 'title' => '<foo>', 'destination' => 'task' ) );
	[$markup_only_receipt] = $submit( $service, $markup_only );
	$markup_only_task = \CaptureTasksHarness::$tasks[ $markup_only_receipt['task_id'] ];
	$same( 'Desktop capture', $markup_only_task['name'], 'All-markup title and text use the translated fallback name.' );
	$same( '<p>&lt;foo&gt;</p><p>&lt;em&gt;&lt;/em&gt;</p>', $markup_only_task['description'], 'All-markup title and text keep both pieces escaped.' );

	CaptureTasksHarness::reset();
	$service = $make();
	$lost_nonempty_manifest = $manifest( array( 'text' => 'Task body', 'title' => 'Anna <anna@example.org>', 'destination' => 'task' ) );
	[$lost_nonempty_receipt] = $submit( $service, $lost_nonempty_manifest );
	$lost_nonempty_task = \CaptureTasksHarness::$tasks[ $lost_nonempty_receipt['task_id'] ];
	$same( 'Anna', $lost_nonempty_task['name'], 'Non-empty title losing characters still names the task.' );
	$check( str_starts_with( $lost_nonempty_task['description'], '<p>Anna &lt;anna@example.org&gt;</p>' ) && str_contains( $lost_nonempty_task['description'], '<p>Task body</p>' ), 'Lost non-empty title leads description and full text follows.' );

	// Screenshot task: uploading receipt, chunk ack, committed receipt and link.
	CaptureTasksHarness::reset();
	$service = $make();
	$shot_manifest = $manifest( array(
		'kind'         => 'screenshot',
		'text'         => '',
		'title'        => 'Broken page',
		'destination'  => 'task',
		'observation'  => $observation(),
		'assets'       => array( $descriptor( $png ) ),
	) );
	[$shot_pending, $shot_raw, $shot_digest] = $submit( $service, $shot_manifest );
	$assert_keys( $shot_pending, $task_keys, 'Screenshot task pending' );
	$same( 'uploading', $shot_pending['state'], 'Screenshot task starts uploading.' );
	$same( null, $shot_pending['note_id'], 'Pending screenshot task hides note ID.' );
	$same( null, $shot_pending['note_version'], 'Pending screenshot task hides note version.' );
	$same( null, $shot_pending['task_id'], 'Pending screenshot task has null task ID.' );
	$same( array( array( 'asset_id' => '0199a000-0000-7000-8000-000000000077', 'indices' => array( 0 ) ) ), $shot_pending['missing_chunks'], 'Pending screenshot task lists missing chunks.' );
	$ack = $chunk( $service, $shot_manifest, $png );
	$assert_keys( $ack, $task_keys, 'Screenshot chunk ack' );
	$same( 'uploading', $ack['state'], 'Chunk ack stays uploading.' );
	$same( array(), $ack['missing_chunks'], 'Chunk ack reports no missing chunks.' );
	$same( null, $ack['task_id'], 'Chunk ack has null task ID.' );
	$commit = $service->commit( $shot_manifest['capture_id'], 7 );
	$assert_keys( $commit, $task_keys, 'Screenshot task committed' );
	$same( 'committed', $commit['state'], 'Screenshot task committed.' );
	$same( 10, $commit['note_id'], 'Screenshot task note ID.' );
	$same( 2, $commit['note_version'], 'Screenshot task receipt uses version after link.' );
	$same( 200, $commit['task_id'], 'Screenshot task ID.' );
	$same( array(), $commit['missing_chunks'], 'Committed screenshot task has no missing chunks.' );
	$shot_note = \CaptureTasksHarness::$notes[10];
	$same( 'Broken page', $shot_note['title'], 'Screenshot note stores the title.' );
	$same( 2, $shot_note['version'], 'Note version advances when linked.' );
	$same( 1, count( \CaptureTasksHarness::$note_references[10] ), 'Note has task reference.' );
	$same( 'task', \CaptureTasksHarness::$note_references[10][0]['target_type'], 'Note reference target type.' );
	$same( 200, \CaptureTasksHarness::$note_references[10][0]['target_id'], 'Note reference task ID.' );
	$revisions = \CaptureTasksHarness::$note_revisions[10];
	$same( array( 'version' => 2, 'actor_id' => 7, 'event' => 'task_created', 'origin' => 'user' ), end( $revisions ), 'Note records task_created revision.' );
	$same( 1, count( \CaptureTasksHarness::$task_actions ), 'Durable note task receipt inserted.' );
	$same( 'desktop:' . $shot_manifest['capture_id'], \CaptureTasksHarness::$task_actions[0]['capture_id'], 'Note task receipt uses capture-derived ID.' );
	$same( 200, \CaptureTasksHarness::$task_actions[0]['task_id'], 'Note task receipt task ID.' );
	$same( $shot_digest, \CaptureTasksHarness::$task_actions[0]['capture_hash'], 'Note task receipt digest.' );
	$shot_task = \CaptureTasksHarness::$tasks[200];
	$same( 'user_7', $shot_task['board_name'], 'Screenshot task goes to inbox.' );
	$same( 'untriaged', $shot_task['inbox_state'], 'Screenshot task is untriaged.' );
	$same( 'desktop', $shot_task['capture_source'], 'Screenshot task source.' );
	$same( 'Broken page', $shot_task['name'], 'Screenshot title names the task.' );
	$same( '', $shot_task['description'], 'Empty screenshot text makes no description.' );
	$same( 'https://example.test/tasks/?pandatask_tab=notes&open_note=10', $shot_task['capture_url'], 'Screenshot task links to its note page.' );
	$same( 1, count( \CaptureTasksHarness::$note_assets[10] ), 'Screenshot note keeps its image asset.' );
	$check( count( \CaptureTasksHarness::$published ) >= 1, 'Published original remains for the note.' );
	$shot_row = \CaptureTasksHarness::$ledger[1];
	$check( empty( \CaptureTasksHarness::$staging[ $shot_row['generation'] ] ?? array() ), 'Staged screenshot removed after final acceptance.' );
	$same( null, $shot_row['manifest_json'], 'Accepted task manifest removed.' );
	$shot_replay = $service->commit( $shot_manifest['capture_id'], 7 );
	$check( is_array( $shot_replay ) && true === $shot_replay['replayed'] && 10 === $shot_replay['note_id'] && 2 === $shot_replay['note_version'] && 200 === $shot_replay['task_id'], 'Lost screenshot commit response replays exact receipt.' );
	$same( 1, count( \CaptureTasksHarness::$notes ), 'Screenshot replay keeps one note.' );
	$same( 1, count( \CaptureTasksHarness::$tasks ), 'Screenshot replay keeps one task.' );
	$require_title = $manifest( array( 'kind' => 'screenshot', 'text' => "  \n", 'destination' => 'task', 'assets' => array( $descriptor( $png ) ) ) );
	[$require_title_raw] = $submit( $service, $require_title );
	$check( is_wp_error( $require_title_raw ) && 400 === ( $require_title_raw->get_error_data()['status'] ?? null ), 'Screenshot task without title or text is refused.' );

	// Crash between note and task, then an edit before the retry.
	CaptureTasksHarness::reset();
	$service = $make();
	$crash_manifest = $manifest( array(
		'kind'        => 'screenshot',
		'text'        => 'Screenshot with follow-up notes.',
		'title'       => 'Recovered screenshot',
		'destination' => 'task',
		'assets'      => array( $descriptor( $png ) ),
	) );
	[$crash_pending] = $submit( $service, $crash_manifest );
	$chunk( $service, $crash_manifest, $png );
	\CaptureTasksHarness::$fail_next_task = new WP_Error( 'pandatask_create_failed', 'The task could not be created.', array( 'status' => 500 ) );
	$crash_error = $service->commit( $crash_manifest['capture_id'], 7 );
	$is_error( $crash_error, 'pandatask_create_failed', 500, 'Task failure after note save returns the task error.' );
	$same( 1, count( \CaptureTasksHarness::$notes ), 'Note survives task failure.' );
	$same( 0, count( \CaptureTasksHarness::$tasks ), 'No task exists after failure.' );
	$crash_row = \CaptureTasksHarness::$ledger[1];
	$same( 'uploading', $crash_row['state'], 'Half-finished row remains uploading.' );
	$same( 10, $crash_row['note_id'], 'Ledger records the saved note for retry.' );
	$check( isset( \CaptureTasksHarness::$staging[ $crash_row['generation'] ] ), 'Staging is kept until final acceptance.' );
	$pending = $service->get( $crash_manifest['capture_id'], 7 );
	$assert_keys( $pending, $task_keys, 'Half-finished receipt' );
	$same( 'uploading', $pending['state'], 'Half-finished receipt stays uploading.' );
	$same( null, $pending['note_id'], 'Half-finished receipt hides note ID.' );
	$same( null, $pending['note_version'], 'Half-finished receipt hides note version.' );
	$same( null, $pending['task_id'], 'Half-finished receipt hides task ID.' );
	$same( array(), $pending['missing_chunks'], 'Half-finished receipt reports no missing chunks.' );
	\CaptureTasksHarness::edit_note( 10, array( 'content' => '<p>Edited before the retry.</p>', 'content_text' => 'Edited before the retry.' ) );
	$retry = $service->commit( $crash_manifest['capture_id'], 7 );
	$assert_keys( $retry, $task_keys, 'Retried screenshot task' );
	$check( is_array( $retry ) && 'committed' === $retry['state'] && 10 === $retry['note_id'] && 3 === $retry['note_version'] && 200 === $retry['task_id'], 'Retry after crash and note edit links one task at the current note version.' );
	$same( 3, \CaptureTasksHarness::$notes[10]['version'], 'Note edited between attempts then linked.' );
	$same( 1, count( \CaptureTasksHarness::$notes ), 'Retry does not duplicate the note.' );
	$same( 1, count( \CaptureTasksHarness::$tasks ), 'Retry creates one task.' );
	$same( 'Recovered screenshot', \CaptureTasksHarness::$tasks[200]['name'], 'Retried task name.' );
	$same( '<p>Screenshot with follow-up notes.</p>', \CaptureTasksHarness::$tasks[200]['description'], 'Screenshot text becomes description unless it is only the name.' );

	// Note conflicts during the screenshot task step: retry once, then return uploading.
	CaptureTasksHarness::reset();
	$service = $make();
	$conflict_once_manifest = $manifest( array( 'kind' => 'screenshot', 'text' => '', 'title' => 'Conflict once', 'destination' => 'task', 'assets' => array( $descriptor( $png ) ) ) );
	$submit( $service, $conflict_once_manifest );
	$chunk( $service, $conflict_once_manifest, $png );
	$edits = 1;
	\CaptureTasksHarness::$on_lock_note = static function ( int $id ) use ( &$edits ): void {
		if ( $edits > 0 ) { --$edits; \CaptureTasksHarness::edit_note( $id ); }
	};
	$conflict_once = $service->commit( $conflict_once_manifest['capture_id'], 7 );
	\CaptureTasksHarness::$on_lock_note = null;
	$assert_keys( $conflict_once, $task_keys, 'One note conflict recovered' );
	$check( is_array( $conflict_once ) && 'committed' === $conflict_once['state'] && 10 === $conflict_once['note_id'] && 3 === $conflict_once['note_version'] && is_int( $conflict_once['task_id'] ), 'One note conflict re-reads and links at the new version.' );
	$same( 3, \CaptureTasksHarness::$notes[10]['version'], 'Recovered conflict bumps the note once more.' );
	$same( 1, count( \CaptureTasksHarness::$tasks ), 'Recovered conflict leaves one task.' );
	$same( 1, count( \CaptureTasksHarness::$note_references[10] ), 'Recovered conflict links the note once.' );
	$same( $conflict_once['task_id'], \CaptureTasksHarness::$note_references[10][0]['target_id'], 'Recovered conflict reference points to the task.' );
	$same( 1, count( \CaptureTasksHarness::$task_actions ), 'Recovered conflict stores one note action receipt.' );

	CaptureTasksHarness::reset();
	$service = $make();
	$conflict_twice_manifest = $manifest( array( 'kind' => 'screenshot', 'text' => '', 'title' => 'Conflict twice', 'destination' => 'task', 'assets' => array( $descriptor( $png ) ) ) );
	$submit( $service, $conflict_twice_manifest );
	$chunk( $service, $conflict_twice_manifest, $png );
	$edits = 2;
	\CaptureTasksHarness::$on_lock_note = static function ( int $id ) use ( &$edits ): void {
		if ( $edits > 0 ) { --$edits; \CaptureTasksHarness::edit_note( $id ); }
	};
	$asked_to_retry = $service->commit( $conflict_twice_manifest['capture_id'], 7 );
	\CaptureTasksHarness::$on_lock_note = null;
	$assert_keys( $asked_to_retry, $task_keys, 'Two note conflicts return uploading' );
	$same( 'uploading', $asked_to_retry['state'], 'Two note conflicts stay uploading.' );
	$same( null, $asked_to_retry['note_id'], 'Uploading after conflicts hides note ID.' );
	$same( null, $asked_to_retry['note_version'], 'Uploading after conflicts hides note version.' );
	$same( null, $asked_to_retry['task_id'], 'Uploading after conflicts hides task ID.' );
	$same( array(), $asked_to_retry['missing_chunks'], 'Uploading after conflicts reports no missing chunks.' );
	$same( false, $asked_to_retry['replayed'], 'Uploading after conflicts is not a replay.' );
	$same( 1, count( \CaptureTasksHarness::$notes ), 'Two conflicts keep one saved note.' );
	$same( 0, count( \CaptureTasksHarness::$tasks ), 'Two conflicts create no task.' );
	$same( 0, count( \CaptureTasksHarness::$note_references[10] ), 'Two conflicts create no note reference.' );
	$same( 0, count( \CaptureTasksHarness::$task_actions ), 'Two conflicts create no note action receipt.' );
	$conflict_twice_retry = $service->commit( $conflict_twice_manifest['capture_id'], 7 );
	$check( is_array( $conflict_twice_retry ) && 'committed' === $conflict_twice_retry['state'] && 10 === $conflict_twice_retry['note_id'] && 4 === $conflict_twice_retry['note_version'] && is_int( $conflict_twice_retry['task_id'] ), 'Next commit after two conflicts links one task at the latest version.' );
	$same( 1, count( \CaptureTasksHarness::$tasks ), 'Next commit after two conflicts creates one task.' );

	// A binned or gone Note still gets its task, without a Note link or page URL.
	CaptureTasksHarness::reset();
	$service = $make();
	$bin_manifest = $manifest( array( 'kind' => 'screenshot', 'text' => '', 'title' => 'Task for binned note', 'destination' => 'task', 'assets' => array( $descriptor( $png ) ) ) );
	$submit( $service, $bin_manifest );
	$chunk( $service, $bin_manifest, $png );
	\CaptureTasksHarness::$fail_next_task = new WP_Error( 'pandatask_create_failed', 'The task could not be created.', array( 'status' => 500 ) );
	$check( is_wp_error( $service->commit( $bin_manifest['capture_id'], 7 ) ), 'Binned note fixture saved its note first.' );
	\CaptureTasksHarness::edit_note( 10, array( 'content' => '<p>Edited before bin.</p>', 'content_text' => 'Edited before bin.' ) );
	\CaptureTasksHarness::trash_note( 10 );
	$bin_receipt = $service->commit( $bin_manifest['capture_id'], 7 );
	$assert_keys( $bin_receipt, $task_keys, 'Binned note task' );
	$check( is_array( $bin_receipt ) && 'committed' === $bin_receipt['state'] && 10 === $bin_receipt['note_id'] && 2 === $bin_receipt['note_version'] && is_int( $bin_receipt['task_id'] ), 'Binned note task commits with recorded note ID and last known version.' );
	$bin_task = \CaptureTasksHarness::$tasks[ $bin_receipt['task_id'] ];
	$same( null, $bin_task['capture_url'], 'Binned note task has no note page capture URL.' );
	$same( null, $bin_task['attachment_type'], 'Binned note task adds no link attachment.' );
	$same( null, $bin_task['attachment_url'], 'Binned note task has no attachment URL.' );
	$same( 0, count( \CaptureTasksHarness::$note_references[10] ?? array() ), 'Binned note gets no task reference.' );
	$same( 0, count( \CaptureTasksHarness::$task_actions ), 'Binned note task has no note action receipt.' );
	$same( 2, \CaptureTasksHarness::$notes[10]['version'], 'Binned note version is not bumped again.' );
	$check( null !== \CaptureTasksHarness::$notes[10]['trashed_at'], 'Binned note stays in the bin.' );

	CaptureTasksHarness::reset();
	$service = $make();
	$gone_manifest = $manifest( array( 'kind' => 'screenshot', 'text' => '', 'title' => 'Task for deleted note', 'destination' => 'task', 'assets' => array( $descriptor( $png ) ) ) );
	$submit( $service, $gone_manifest );
	$chunk( $service, $gone_manifest, $png );
	\CaptureTasksHarness::$fail_next_task = new WP_Error( 'pandatask_create_failed', 'The task could not be created.', array( 'status' => 500 ) );
	$check( is_wp_error( $service->commit( $gone_manifest['capture_id'], 7 ) ), 'Gone note fixture saved its note first.' );
	\CaptureTasksHarness::delete_note( 10 );
	$gone_receipt = $service->commit( $gone_manifest['capture_id'], 7 );
	$assert_keys( $gone_receipt, $task_keys, 'Gone note task' );
	$check( is_array( $gone_receipt ) && 'committed' === $gone_receipt['state'] && 10 === $gone_receipt['note_id'] && 1 === $gone_receipt['note_version'] && is_int( $gone_receipt['task_id'] ), 'Gone note task commits with recorded note ID and last known version.' );
	$gone_task = \CaptureTasksHarness::$tasks[ $gone_receipt['task_id'] ];
	$same( null, $gone_task['capture_url'], 'Gone note task has no note page capture URL.' );
	$same( null, $gone_task['attachment_type'], 'Gone note task adds no link attachment.' );
	$same( 0, count( \CaptureTasksHarness::$note_references[10] ?? array() ), 'Gone note gets no task reference.' );
	$same( 0, count( \CaptureTasksHarness::$task_actions ), 'Gone note task has no note action receipt.' );
	$gone_again = $service->get( $gone_manifest['capture_id'], 7 );
	$check( is_array( $gone_again ) && 'committed' === $gone_again['state'] && 10 === $gone_again['note_id'] && 1 === $gone_again['note_version'] && $gone_receipt['task_id'] === $gone_again['task_id'], 'Gone note task receipt stays committed while its task exists.' );
	$gone_row = \CaptureTasksHarness::$ledger[1];
	$same( 10, $gone_row['note_id'], 'Ledger keeps gone note ID.' );
	$same( 1, $gone_row['note_version'], 'Ledger keeps last known gone note version.' );
	$same( $gone_receipt['task_id'], $gone_row['task_id'], 'Ledger keeps unlinked task ID.' );

	// A Note that already has every link it may have keeps them, and the task still opens its page.
	foreach ( array( 99 => 100, 100 => 100 ) as $before => $after ) {
		CaptureTasksHarness::reset();
		$service = $make();
		$full_manifest = $manifest( array( 'kind' => 'screenshot', 'text' => '', 'title' => 'Task for full note', 'destination' => 'task', 'assets' => array( $descriptor( $png ) ) ) );
		$submit( $service, $full_manifest );
		$chunk( $service, $full_manifest, $png );
		\CaptureTasksHarness::$fail_next_task = new WP_Error( 'pandatask_create_failed', 'The task could not be created.', array( 'status' => 500 ) );
		$check( is_wp_error( $service->commit( $full_manifest['capture_id'], 7 ) ), 'Full note fixture saved its note first.' );
		\CaptureTasksHarness::$note_references[10] = array_fill( 0, $before, array( 'target_type' => 'task', 'target_id' => 1, 'relation_type' => 'related', 'created_by' => 7 ) );
		$full_receipt = $service->commit( $full_manifest['capture_id'], 7 );
		$check( is_array( $full_receipt ) && 'committed' === $full_receipt['state'] && 10 === $full_receipt['note_id'] && is_int( $full_receipt['task_id'] ), "Task commits for a note with $before links." );
		$same( $after, count( \CaptureTasksHarness::$note_references[10] ), "A note with $before links ends with $after." );
		$check( is_string( \CaptureTasksHarness::$tasks[ $full_receipt['task_id'] ]['capture_url'] ), "The task still opens a note with $before links." );
		$same( 1, count( \CaptureTasksHarness::$tasks ), 'One task is made.' );
	}

	// Expiry of a half-finished row keeps the note and resumes the task on resubmission.
	CaptureTasksHarness::reset();
	$service = $make();
	$expire_manifest = $manifest( array(
		'kind'        => 'screenshot',
		'text'        => '',
		'title'       => 'Long pending screenshot',
		'destination' => 'task',
		'assets'      => array( $descriptor( $png ) ),
	) );
	[$expire_pending] = $submit( $service, $expire_manifest );
	$chunk( $service, $expire_manifest, $png );
	\CaptureTasksHarness::$fail_next_task = new WP_Error( 'pandatask_create_failed', 'The task could not be created.', array( 'status' => 500 ) );
	$check( is_wp_error( $service->commit( $expire_manifest['capture_id'], 7 ) ), 'Half-finished row prepared for expiry.' );
	\CaptureTasksHarness::age_ledger_row( 1 );
	$expired = $service->get( $expire_manifest['capture_id'], 7 );
	$assert_keys( $expired, $task_keys, 'Expired task receipt' );
	$same( 'expired', $expired['state'], 'Inactive half-finished row expires.' );
	$same( null, $expired['note_id'], 'Expired task receipt hides note ID.' );
	$same( null, $expired['note_version'], 'Expired task receipt hides note version.' );
	$same( null, $expired['task_id'], 'Expired task receipt has null task ID.' );
	$same( 1, count( \CaptureTasksHarness::$notes ), 'Expiry does not lose the saved note.' );
	$expired_row = \CaptureTasksHarness::$ledger[1];
	$same( null, $expired_row['manifest_json'], 'Expiry removes the manifest.' );
	$same( 10, $expired_row['note_id'], 'Expiry retains the saved note identity.' );
	$check( empty( \CaptureTasksHarness::$staging[ $expired_row['generation'] ] ?? array() ), 'Expiry removes staged chunks.' );
	[$restarted, $expire_raw, $expire_digest] = $submit( $service, $expire_manifest );
	$assert_keys( $restarted, $task_keys, 'Restarted expired task' );
	$same( 'uploading', $restarted['state'], 'Expired resubmission restarts uploading.' );
	$same( array( array( 'asset_id' => '0199a000-0000-7000-8000-000000000077', 'indices' => array( 0 ) ) ), $restarted['missing_chunks'], 'Restarted generation asks for chunks again.' );
	$chunk( $service, $expire_manifest, $png );
	$resumed = $service->commit( $expire_manifest['capture_id'], 7 );
	$check( is_array( $resumed ) && 'committed' === $resumed['state'] && 10 === $resumed['note_id'] && 2 === $resumed['note_version'] && 200 === $resumed['task_id'], 'Resubmission resumes at the task without a second note.' );
	$same( 1, count( \CaptureTasksHarness::$notes ), 'Expired restart keeps one note.' );
	$same( 1, count( \CaptureTasksHarness::$tasks ), 'Expired restart creates one task.' );

	// Reconcile accepted rows against note and task existence.
	CaptureTasksHarness::reset();
	$service = $make();
	$text_delete_manifest = $manifest( array( 'text' => 'Task to delete', 'destination' => 'task' ) );
	[$text_delete_receipt] = $submit( $service, $text_delete_manifest );
	$text_delete_task = $text_delete_receipt['task_id'];
	\CaptureTasksHarness::delete_task( $text_delete_task );
	$purged_text = $service->get( $text_delete_manifest['capture_id'], 7 );
	$assert_keys( $purged_text, $task_keys, 'Purged text task' );
	$same( 'purged', $purged_text['state'], 'Deleted task purges a text-only task row.' );
	[$purged_replay] = $submit( $service, $text_delete_manifest );
	$is_error( $purged_replay, 'pandatask_capture_purged', 410, 'Purged text task cannot replay.' );

	$shot_a_manifest = $manifest( array( 'kind' => 'screenshot', 'text' => '', 'title' => 'Delete note first', 'destination' => 'task', 'assets' => array( $descriptor( $png ) ) ) );
	$submit( $service, $shot_a_manifest );
	$chunk( $service, $shot_a_manifest, $png );
	$shot_a = $service->commit( $shot_a_manifest['capture_id'], 7 );
	\CaptureTasksHarness::delete_note( $shot_a['note_id'] );
	$still_a = $service->get( $shot_a_manifest['capture_id'], 7 );
	$check( is_array( $still_a ) && 'committed' === $still_a['state'] && $shot_a['task_id'] === $still_a['task_id'] && $shot_a['note_id'] === $still_a['note_id'], 'Deleting only the note keeps an accepted screenshot task row accepted.' );
	\CaptureTasksHarness::delete_task( $shot_a['task_id'] );
	$purged_a = $service->get( $shot_a_manifest['capture_id'], 7 );
	$same( 'purged', $purged_a['state'], 'Deleting note and task purges the row.' );

	$shot_b_manifest = $manifest( array( 'kind' => 'screenshot', 'text' => '', 'title' => 'Delete task first', 'destination' => 'task', 'assets' => array( $descriptor( $png ) ) ) );
	$submit( $service, $shot_b_manifest );
	$chunk( $service, $shot_b_manifest, $png );
	$shot_b = $service->commit( $shot_b_manifest['capture_id'], 7 );
	\CaptureTasksHarness::delete_task( $shot_b['task_id'] );
	$still_b = $service->get( $shot_b_manifest['capture_id'], 7 );
	$check( is_array( $still_b ) && 'committed' === $still_b['state'] && $shot_b['task_id'] === $still_b['task_id'] && $shot_b['note_id'] === $still_b['note_id'], 'Deleting only the task keeps an accepted screenshot task row accepted.' );
	\CaptureTasksHarness::delete_note( $shot_b['note_id'] );
	$purged_b = $service->get( $shot_b_manifest['capture_id'], 7 );
	$same( 'purged', $purged_b['state'], 'Deleting task then note purges the row.' );

	$legacy_delete_manifest = $manifest( array( 'text' => 'Legacy note to delete' ) );
	[$legacy_delete_receipt] = $submit( $service, $legacy_delete_manifest );
	\CaptureTasksHarness::delete_note( $legacy_delete_receipt['note_id'] );
	$purged_legacy = $service->get( $legacy_delete_manifest['capture_id'], 7 );
	$assert_keys( $purged_legacy, $legacy_keys, 'Purged legacy note' );
	$same( 'purged', $purged_legacy['state'], 'Deleting a plain note purges its row as before.' );

	// Annotation on a text-only task has no note to append to.
	CaptureTasksHarness::reset();
	$service = $make();
	$parent_task_manifest = $manifest( array( 'text' => 'Parent text task', 'destination' => 'task' ) );
	[$parent_task_receipt] = $submit( $service, $parent_task_manifest );
	$annotation = $manifest( array(
		'kind'               => 'annotation',
		'text'               => 'Appended text.',
		'parent_capture_id'  => $parent_task_manifest['capture_id'],
		'parent_note_version' => 1,
	) );
	[$annotation_result] = $submit( $service, $annotation );
	$is_error( $annotation_result, 'pandatask_capture_parent_conflict', 409, 'Annotation on a text-only task answers parent_conflict.' );
	$same( 0, count( \CaptureTasksHarness::$notes ), 'Annotation on a text-only task creates no note.' );

	// A parent erased before it was committed keeps the old 410 answer.
	CaptureTasksHarness::reset();
	$service = $make();
	$erased_parent = $manifest( array( 'kind' => 'screenshot', 'text' => 'Parent erased before commit', 'assets' => array( $descriptor( $png ) ) ) );
	$submit( $service, $erased_parent );
	$same( 'uploading', \CaptureTasksHarness::$ledger[1]['state'], 'Erased parent starts pending.' );
	$erased_parent_batch = $service->erase_actor_batch( 7, 20 );
	$check( is_array( $erased_parent_batch ) && true === $erased_parent_batch['done'] && 'purged' === \CaptureTasksHarness::$ledger[1]['state'], 'Pending parent erased before commit.' );
	$erased_annotation = $manifest( array( 'kind' => 'annotation', 'text' => 'Append after erase.', 'parent_capture_id' => $erased_parent['capture_id'], 'parent_note_version' => 1 ) );
	[$erased_annotation_result] = $submit( $service, $erased_annotation );
	$is_error( $erased_annotation_result, 'pandatask_capture_purged', 410, 'Parent erased before commit keeps the 410 answer.' );

	// Note title and client name: stored source locator and Capture context input.
	CaptureTasksHarness::reset();
	$service = $make();
	$titled_note = $manifest( array(
		'kind'        => 'selection',
		'text'        => 'Selected passage for the note.',
		'title'       => 'Reading notes',
		'client_name' => 'Synthetic laptop',
		'observation' => $observation( array( 'document_uri' => 'file:///synthetic/private-draft.odt' ) ),
	) );
	[$titled_receipt] = $submit( $service, $titled_note );
	$assert_keys( $titled_receipt, $legacy_keys, 'Titled note receipt' );
	$same( 1, \CaptureTasksHarness::$notes[10]['version'], 'Titled note has no task link.' );
	$same( 'Reading notes', \CaptureTasksHarness::$notes[10]['title'], 'Title is stored on the note.' );
	$titled_locator = json_decode( \CaptureTasksHarness::$note_sources[10][0]['locator_json'], true );
	$same( 'Synthetic laptop', $titled_locator['client_name'], 'Client name stored in source locator.' );
	$same( 1792108800123, $titled_locator['created_at_ms'], 'Created timestamp remains next to client name.' );
	$same( 'file:///synthetic/private-draft.odt', $titled_locator['observation']['document_uri'], 'Observation context is preserved.' );
	$parsed_titled = CaptureManifest::parse( $encode( $titled_note ), hash( 'sha256', $encode( $titled_note ) ) );
	$check( is_array( $parsed_titled ) && 'task' !== ( $parsed_titled['destination'] ?? null ), 'Titled note defaults to a note destination.' );
	$titled_source = CaptureManifest::source( $parsed_titled );
	$same( array( 'created_at_ms', 'client_name', 'observation', 'excerpt_truncated' ), array_keys( (array) $titled_source['locator'] ), 'Client name sits next to created_at_ms in locator.' );

	$untitled_empty = $manifest( array( 'kind' => 'selection', 'text' => 'Another selected passage.' ) );
	[$untitled_receipt] = $submit( $service, $untitled_empty );
	$same( '', \CaptureTasksHarness::$notes[ $untitled_receipt['note_id'] ]['title'], 'Note without title keeps empty title.' );

	// Text-only task drops client_name because it creates no source row.
	CaptureTasksHarness::reset();
	$service = $make();
	$drop_manifest = $manifest( array( 'text' => 'Drop the computer name.', 'destination' => 'task', 'client_name' => 'Synthetic laptop' ) );
	[$drop_receipt] = $submit( $service, $drop_manifest );
	$same( 0, count( \CaptureTasksHarness::$notes ), 'Text-only task has nowhere to keep client name.' );
	$same( 200, $drop_receipt['task_id'], 'Text-only task with client name still accepted.' );

	// Ordinary captures avoid task columns on a ledger that rejects them.
	CaptureTasksHarness::reset();
	$service = $make();
	\CaptureTasksHarness::$reject_task_columns = true;
	$ordinary_manifest = $manifest( array( 'kind' => 'screenshot', 'text' => 'Ordinary capture', 'assets' => array( $descriptor( $png ) ) ) );
	[$ordinary_pending] = $submit( $service, $ordinary_manifest );
	$assert_keys( $ordinary_pending, $legacy_keys, 'Ordinary capture without task columns pending' );
	$chunk( $service, $ordinary_manifest, $png );
	$ordinary_committed = $service->commit( $ordinary_manifest['capture_id'], 7 );
	$assert_keys( $ordinary_committed, $legacy_keys, 'Ordinary capture without task columns committed' );
	$same( 'committed', $ordinary_committed['state'], 'Ordinary capture commits against ledger without task columns.' );
	$check( ! array_key_exists( 'destination', \CaptureTasksHarness::$ledger[1] ) && ! array_key_exists( 'task_id', \CaptureTasksHarness::$ledger[1] ), 'Ordinary reserve and transitions do not touch task columns.' );

	CaptureTasksHarness::reset();
	$service = $make();
	$reused_manifest = $manifest( array( 'text' => 'Reused expired ordinary capture' ) );
	$reused_raw = $encode( $reused_manifest );
	$reused_digest = hash( 'sha256', $reused_raw );
	$ledger = new \Pandatask\Infrastructure\Persistence\CaptureIngestRepository();
	$reserved = $ledger->reserve( 7, $reused_manifest, $reused_raw, $reused_digest );
	\CaptureTasksHarness::$ledger[ $reserved['id'] ] = array_merge( $reserved, array( 'state' => 'expired', 'manifest_json' => null, 'generation' => 'old-generation', 'journal_json' => '{}', 'reserved_bytes' => 0, 'task_id' => 77, 'destination' => 'task' ) );
	[$reused_receipt] = $submit( $service, $reused_manifest, 7, $reused_raw );
	$assert_keys( $reused_receipt, $legacy_keys, 'Expired ordinary reuse clears stale task columns' );
	$same( 'committed', $reused_receipt['state'], 'Expired ordinary reuse commits as a note.' );
	$reused_row = \CaptureTasksHarness::$ledger[ $reserved['id'] ];
	$same( null, $reused_row['destination'], 'Expired ordinary reuse clears old destination.' );
	$same( null, $reused_row['task_id'], 'Expired ordinary reuse clears old task ID.' );

	CaptureTasksHarness::reset();
	$service = $make();
	\CaptureTasksHarness::$reject_task_columns = true;
	$legacy_reuse = $manifest( array( 'text' => 'Expired legacy capture without task columns' ) );
	$legacy_raw = $encode( $legacy_reuse );
	$legacy_digest = hash( 'sha256', $legacy_raw );
	$ledger = new \Pandatask\Infrastructure\Persistence\CaptureIngestRepository();
	$reserved = $ledger->reserve( 7, $legacy_reuse, $legacy_raw, $legacy_digest );
	\CaptureTasksHarness::$ledger[ $reserved['id'] ] = array_merge( $reserved, array( 'state' => 'expired', 'manifest_json' => null, 'generation' => 'old-generation', 'journal_json' => '{}', 'reserved_bytes' => 0 ) );
	[$legacy_reuse_receipt] = $submit( $service, $legacy_reuse, 7, $legacy_raw );
	$assert_keys( $legacy_reuse_receipt, $legacy_keys, 'Expired ordinary reuse without task columns' );
	$same( 'committed', $legacy_reuse_receipt['state'], 'Expired ordinary row commits without touching missing task columns.' );
	$check( ! array_key_exists( 'destination', \CaptureTasksHarness::$ledger[ $reserved['id'] ] ) && ! array_key_exists( 'task_id', \CaptureTasksHarness::$ledger[ $reserved['id'] ] ), 'Expired ordinary reuse leaves absent task columns untouched.' );

	// Erasure purges task rows without deleting the task itself.
	CaptureTasksHarness::reset();
	$service = $make();
	$erase_manifest = $manifest( array( 'text' => 'Task kept on erasure', 'destination' => 'task' ) );
	[$erase_receipt] = $submit( $service, $erase_manifest );
	$erased = $service->erase_actor_batch( 7, 20 );
	$erased_row = \CaptureTasksHarness::$ledger[1];
	$check( is_array( $erased ) && true === $erased['done'] && 'purged' === $erased_row['state'] && null === $erased_row['manifest_json'] && '{}' === $erased_row['journal_json'] && 200 === $erase_receipt['task_id'] && 200 === (int) $erased_row['task_id'] && isset( \CaptureTasksHarness::$tasks[200] ), 'Capture erasure keeps the linked task and its ledger task ID.' );

	echo 'capture-tasks: ' . $checks . " checks passed\n";
}
