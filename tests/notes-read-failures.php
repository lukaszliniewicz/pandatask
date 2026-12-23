<?php
/** Synthetic current/history/list read failures; no WordPress database. */

declare(strict_types=1);

namespace {
	final class WP_Error {
		public function __construct( public string $code, public string $message = '', public array $data = array() ) {}
		public function get_error_code(): string { return $this->code; }
	}
	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
	function __( string $message, string $domain = '' ): string { return $message; }
	const ARRAY_A = 'ARRAY_A';

	$wpdb = new class() {
		public string $prefix = 'test_';
		public string $users = 'test_users';
		public string $last_error = '';
		public int $reads = 0;
		public int $fail_at = 0;
		public function prepare( string $sql, mixed ...$args ): string { return $sql; }
		private function failed(): bool {
			++$this->reads;
			$this->last_error = $this->reads === $this->fail_at ? 'synthetic storage fault' : '';
			return '' !== $this->last_error;
		}
		public function get_row( string $sql, string $format ): ?array {
			if ( $this->failed() ) { return null; }
			return array(
				'id' => 7, 'scope' => 'private', 'owner_user_id' => 3, 'board_name' => 'user_3',
				'created_by' => 3, 'updated_by' => 3, 'format_version' => 1, 'version' => 1,
				'category_id' => null, 'title' => 'Test', 'content' => '', 'instructions' => '',
				'content_text' => '', 'capture_hash' => 'private', 'trashed_at' => null,
			);
		}
		public function get_results( string $sql, string $format ): array {
			if ( $this->failed() ) {
				return array();
			}
			if ( ! str_contains( $sql, 'display_source_title' ) ) {
				return array();
			}
			return array( array( 'id' => '7', 'scope' => 'private', 'board_name' => 'user_3', 'owner_user_id' => '3', 'title' => 'Test', 'category_id' => null, 'version' => '1', 'created_at' => '2026-10-16 08:00:00', 'updated_at' => '2026-10-16 08:00:00', 'trashed_at' => null, 'excerpt' => '', 'display_text' => '', 'display_source_title' => '', 'display_asset_kind' => '' ) );
		}
		public function get_col( string $sql ): array { return $this->failed() ? array() : array( 'user_3' ); }
		public function get_var( string $sql ): ?int { return $this->failed() ? null : 1; }
	};
}
namespace Pandatask\Application\Security {
	final class NoteAccessPolicy {
		public function __construct( mixed $repository = null ) {}
		public function can_read_note( array $note, int $actor ): bool { return 3 === $actor; }
		public function can_write_note( array $note, int $actor ): bool { return 3 === $actor; }
		public static function not_found(): \WP_Error { return new \WP_Error( 'not_found' ); }
		public static function revision_not_found(): \WP_Error { return new \WP_Error( 'revision_not_found' ); }
	}
	final class BoardAccessPolicy {
		public function canReadBoard( string $board, int $actor ): bool { return true; }
	}
}
namespace Pandatask\Infrastructure\Notifications {
	final class TaskBoardUrlResolver {
		public static function resolve_note( string $board, int $id ): bool { return false; }
	}
}
namespace {
	require_once dirname( __DIR__ ) . '/vendor/autoload.php';
	use Pandatask\Application\Note\NoteReader;
	$reader = new NoteReader();
	$checks = 0;
	$probe = static function ( string $label, int $failed_read, callable $run ) use ( &$checks, $wpdb ): void {
		$wpdb->reads = 0;
		$wpdb->fail_at = $failed_read;
		$wpdb->last_error = '';
		$result = $run();
		if ( ! is_wp_error( $result ) || 'pandatask_note_storage_failed' !== $result->get_error_code() ) {
			throw new RuntimeException( $label . ': expected storage failure' );
		}
		if ( $wpdb->reads !== $failed_read ) { throw new RuntimeException( $label . ': a later query cleared failure state' ); }
		$checks += 2;
	};
	foreach ( array( 'note', 'sources', 'references', 'assets' ) as $index => $label ) {
		$probe( $label, $index + 1, static fn() => $reader->get_note( 7, 3 ) );
	}
	foreach ( array( 'inventory', 'count', 'page' ) as $index => $label ) {
		$probe( 'list ' . $label, $index + 1, static fn() => $reader->list_notes( array(), 3 ) );
	}
	$probe( 'history count', 5, static fn() => $reader->list_revisions( 7, array(), 3 ) );
	$probe( 'history page', 6, static fn() => $reader->list_revisions( 7, array(), 3 ) );
	$probe( 'revision lookup', 5, static fn() => $reader->get_revision( 7, 1, 3 ) );
	$wpdb->fail_at = 0;
	$wpdb->last_error = '';
	$full = $reader->get_note( 7, 3 );
	if ( 'Test' !== $full['note']['display_title'] || 'Test' !== $full['note']['title'] ) {
		throw new RuntimeException( 'Full note must include its display title.' );
	}
	++$checks;
	$summaries = $reader->list_notes( array(), 3 );
	if ( 'Test' !== $summaries['notes'][0]['display_title'] ) {
		throw new RuntimeException( 'List summary must include its display title.' );
	}
	++$checks;
	echo "notes-read-failures: {$checks} checks passed\n";
}
