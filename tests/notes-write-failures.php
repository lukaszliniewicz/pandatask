<?php
/** Synthetic NoteWriter source-query failure checks; no WordPress database. */

declare(strict_types=1);

namespace {
	final class WP_Error {
		public function __construct( public string $code, public string $message = '', public array $data = array() ) {}
		public function get_error_code(): string {
			return $this->code;
		}
	}

	function is_wp_error( mixed $value ): bool {
		return $value instanceof WP_Error;
	}

	function __( string $message, string $domain = '' ): string {
		return $message;
	}

	function current_time( string $type, bool $gmt = false ): string {
		return '2026-01-01 00:00:00';
	}

	final class WriterHarness {
		public static array $committed;
		public static array $working;
		public static int $source_reads;
		public static int $fail_source_read;
		public static int $begins;
		public static int $rollbacks;
		public static int $commits;
		public static int $normalizations;
		public static bool $fail_reference_read = false;
		public static bool $target_unreadable = false;
		public static bool $fail_target_read = false;

		public static function reset( int $fail_source_read = 0 ): void {
			self::$committed = array(
				'note'       => array(
					'id' => 7, 'version' => 1, 'scope' => 'private', 'owner_user_id' => 3,
					'board_name' => 'user_3', 'title' => 'Original', 'content' => '',
					'content_text' => '', 'instructions' => '', 'format_version' => 1,
					'category_id' => null, 'trashed_at' => null,
				),
				'sources'    => array( array( 'id' => 41, 'kind' => 'manual', 'namespace' => 'test', 'url' => '', 'external_id' => 'source', 'title' => 'Original source', 'excerpt' => '', 'source_version' => '', 'locator_json' => '{}', 'captured_at' => '2026-01-01 00:00:00' ) ),
				'references' => array(),
				'history'    => array( array( 1, 'captured' ) ),
			);
			self::$working          = self::$committed;
			self::$source_reads     = 0;
			self::$fail_source_read = $fail_source_read;
			self::$begins           = 0;
			self::$rollbacks        = 0;
			self::$commits          = 0;
			self::$normalizations   = 0;
			self::$fail_reference_read = false;
			self::$target_unreadable   = false;
			self::$fail_target_read    = false;
			$GLOBALS['wpdb']->last_error = '';
		}
	}

	$wpdb = new class() {
		public string $last_error = '';
	};
}

namespace Pandatask\Infrastructure\Persistence {
	use WriterHarness;
	use WP_Error;

	final class DatabaseContext {
		public static function beginTransaction(): bool {
			++WriterHarness::$begins;
			WriterHarness::$working = WriterHarness::$committed;
			return true;
		}
		public static function rollback(): bool {
			++WriterHarness::$rollbacks;
			WriterHarness::$working = WriterHarness::$committed;
			return true;
		}
		public static function commit(): bool {
			++WriterHarness::$commits;
			WriterHarness::$committed = WriterHarness::$working;
			return true;
		}
		public static function acquireDependencyGraphLock(): bool { return true; }
		public static function acquireProjectHierarchyLock(): bool { return true; }
		public static function releaseDependencyGraphLock(): bool { return true; }
		public static function releaseProjectHierarchyLock(): bool { return true; }
	}

	final class NoteRepository {
		public function find_note( int $id ): ?array { return 7 === $id ? WriterHarness::$committed['note'] : null; }
		public function lock_note( int $id ): ?array { return 7 === $id ? WriterHarness::$working['note'] : null; }
		public function sources( int $id ): array {
			++WriterHarness::$source_reads;
			if ( WriterHarness::$source_reads === WriterHarness::$fail_source_read ) {
				$GLOBALS['wpdb']->last_error = 'synthetic private query failure';
				return array();
			}
			$GLOBALS['wpdb']->last_error = '';
			return WriterHarness::$working['sources'];
		}
		public static function query_failed(): bool { return '' !== $GLOBALS['wpdb']->last_error; }
		public static function storage_error(): WP_Error { return new WP_Error( 'pandatask_note_storage_failed' ); }
		public function replace_sources( int $id, array $sources ): bool {
			WriterHarness::$working['sources'] = $sources;
			return true;
		}
		public function update_note( int $id, array $fields, int $actor, bool $bump_version = true ): bool {
			WriterHarness::$working['note'] = array_merge( WriterHarness::$working['note'], $fields );
			if ( $bump_version ) {
				++WriterHarness::$working['note']['version'];
			}
			return true;
		}
		public function record_revision( int $id, int $actor, string $origin, string $event ): bool {
			// Mirrors the real insert-only revisions: rows are appended
			// and never rewritten (I-15).
			WriterHarness::$working['history'][] = array( WriterHarness::$working['note']['version'], $event );
			return true;
		}
		public function revision( int $id, int $version ): ?array {
			if ( 7 !== $id || 1 !== $version ) {
				return null;
			}
			return array( 'snapshot_json' => json_encode( array(
				'note' => WriterHarness::$working['note'],
				'sources' => WriterHarness::$working['sources'],
				'references' => WriterHarness::$working['references'],
			) ) );
		}
		public function references( int $id ): array {
			$GLOBALS['wpdb']->last_error = WriterHarness::$fail_reference_read ? 'synthetic reference failure' : '';
			return WriterHarness::$working['references'];
		}
		public function replace_references( int $id, array $references, int $actor ): bool {
			WriterHarness::$working['references'] = $references;
			return true;
		}
	}

	final class NoteAssetRepository {
		public function restore_links( int $id, array $assets ): bool { return true; }
	}
}

namespace Pandatask\Application\Security {
	use WP_Error;

	final class NoteAccessPolicy {
		public function __construct( mixed $repository = null ) {}
		public function can_write_note( array $note, int $actor ): bool { return 3 === $actor && 3 === $note['owner_user_id']; }
		public function target_summary( string $type, int $id, int $actor ): ?array {
			$GLOBALS['wpdb']->last_error = \WriterHarness::$fail_target_read ? 'synthetic target failure' : '';
			return \WriterHarness::$fail_target_read || \WriterHarness::$target_unreadable ? null : array( 'target_id' => $id );
		}
		public function category_valid( ?int $category, string $board ): bool { return true; }
		public static function auth_error( int $actor ): WP_Error { return new WP_Error( 'rest_forbidden' ); }
		public static function not_found(): WP_Error { return new WP_Error( 'pandatask_note_not_found' ); }
		public static function revision_not_found(): WP_Error { return new WP_Error( 'pandatask_note_revision_not_found' ); }
	}
}

namespace Pandatask\Domain\Note {
	use WP_Error;

	final class NoteInput {
		public static function positive_id( mixed $value ): bool { return is_int( $value ) && $value > 0; }
		public static function invalid( string $field ): WP_Error { return new WP_Error( 'pandatask_note_invalid' ); }
		public static function normalize( array $input, bool $capture = true, array $allowed_ids = array() ): array {
			++\WriterHarness::$normalizations;
			return array( 'origin' => 'user' ) + $input;
		}
		public static function sources( array $sources, array $allowed_ids = array() ): array { return $sources; }
		public static function references( array $references ): array { return $references; }
	}
}

namespace Pandatask\Application\Note {
	final class NoteReader {
		public function __construct( mixed $repository = null, mixed $policy = null ) {}
		public function get_note( int $id, int $actor ): array { return array( 'note' => \WriterHarness::$committed['note'] ); }
	}
}

namespace {
	function wp_parse_url( string $url ): array|false { return parse_url( $url ); }
	require_once dirname( __DIR__ ) . '/src/Domain/Note/NoteSourceGroup.php';
	require_once dirname( __DIR__ ) . '/src/Application/Note/NoteTitleCleanup.php';
	require_once dirname( __DIR__ ) . '/src/Application/Note/NoteWriter.php';

	use Pandatask\Application\Note\NoteWriter;

	$checks = 0;
	$check = static function ( bool $condition, string $message ) use ( &$checks ): void {
		++$checks;
		if ( ! $condition ) {
			throw new \RuntimeException( $message );
		}
	};
	$writer = new NoteWriter();

	$failure = static function ( string $case, callable $operation, int $fail_read, int $expected_reads, bool $transaction_started ) use ( $writer, $check ): void {
		WriterHarness::reset( $fail_read );
		$before = WriterHarness::$committed;
		$result = $operation( $writer );
		$check( is_wp_error( $result ) && 'pandatask_note_storage_failed' === $result->get_error_code(), $case . ': storage error' );
		$check( WriterHarness::$source_reads === $expected_reads, $case . ': source read order' );
		$check( WriterHarness::$committed === $before, $case . ': note, sources, version and history unchanged' );
		$check( WriterHarness::$commits === 0, $case . ': no commit' );
		$check( WriterHarness::$begins === ( $transaction_started ? 1 : 0 ), $case . ': transaction begins as expected' );
		$check( WriterHarness::$rollbacks === ( $transaction_started ? 1 : 0 ), $case . ': transaction rolls back if opened' );
	};

	$failure( 'update preflight', static fn( NoteWriter $writer ): array|WP_Error => $writer->update_note( 7, array( 'expected_version' => 1, 'title' => 'Edited' ), 3 ), 1, 1, false );
	$check( 0 === WriterHarness::$normalizations, 'Failed preflight read stops before input normalization.' );
	$failure( 'empty-source replacement', static fn( NoteWriter $writer ): array|WP_Error => $writer->update_note( 7, array( 'expected_version' => 1, 'title' => '', 'sources' => array() ), 3 ), 2, 2, true );
	$failure( 'locked source IDs', static fn( NoteWriter $writer ): array|WP_Error => $writer->update_note( 7, array( 'expected_version' => 1, 'sources' => array( WriterHarness::$committed['sources'][0] ) ), 3 ), 2, 2, true );
	$failure( 'revision restore', static fn( NoteWriter $writer ): array|WP_Error => $writer->restore_revision( 7, 1, array( 'expected_version' => 1 ), 3 ), 1, 1, true );

	WriterHarness::reset();
	$result = $writer->update_note( 7, array( 'expected_version' => 1, 'title' => '' ), 3 );
	$check( is_array( $result ), 'Blank title update succeeds.' );
	$check( '' === WriterHarness::$committed['note']['title'], 'Blank update stores an empty title instead of the old fallback.' );
	$check( 1 === WriterHarness::$source_reads, 'Blank title update reads no sources after preflight.' );
	$check( 2 === WriterHarness::$committed['note']['version'] && array( array( 1, 'captured' ), array( 2, 'updated' ) ) === WriterHarness::$committed['history'], 'Blank title update increments version and history.' );
	$check( 1 === WriterHarness::$commits && 0 === WriterHarness::$rollbacks, 'Blank title update commits once.' );

	WriterHarness::reset();
	$source = WriterHarness::$committed['sources'][0];
	$source['title'] = 'Updated source';
	$result = $writer->update_note( 7, array( 'expected_version' => 1, 'title' => '', 'sources' => array( $source ) ), 3 );
	$check( is_array( $result ), 'Source-preserving update succeeds.' );
	$check( '' === WriterHarness::$committed['note']['title'], 'Source title is not copied into the stored title.' );
	$check( 2 === WriterHarness::$source_reads, 'Successful update reads preflight and locked source IDs only.' );
	$check( 41 === WriterHarness::$committed['sources'][0]['id'], 'Successful update preserves source identity.' );
	$check( 2 === WriterHarness::$committed['note']['version'] && array( array( 1, 'captured' ), array( 2, 'updated' ) ) === WriterHarness::$committed['history'], 'Successful update increments version and history.' );
	$check( 1 === WriterHarness::$commits && 0 === WriterHarness::$rollbacks, 'Successful update commits once.' );

	WriterHarness::reset();
	$result = $writer->update_note( 7, array( 'expected_version' => 1, 'title' => '', 'sources' => array() ), 3 );
	$check( is_array( $result ), 'Empty-source update succeeds.' );
	$check( '' === WriterHarness::$committed['note']['title'], 'Clearing sources leaves a blank title empty.' );
	$check( array() === WriterHarness::$committed['sources'], 'Empty-source update clears current sources.' );
	$check( 2 === WriterHarness::$source_reads, 'Empty-source update reads preflight and locked source IDs only.' );
	$check( 2 === WriterHarness::$committed['note']['version'] && array( array( 1, 'captured' ), array( 2, 'updated' ) ) === WriterHarness::$committed['history'], 'Empty-source update increments version and history.' );
	$check( 1 === WriterHarness::$commits && 0 === WriterHarness::$rollbacks, 'Empty-source update commits once.' );

	// I-15: versions count content edits only. Trash and restore change
	// only the note row: no version bump and no revision row, so version
	// 1's revision stays byte-identical throughout.
	WriterHarness::reset();
	$history_before = WriterHarness::$committed['history'];
	$result         = $writer->set_trashed( 7, true, array( 'expected_version' => 1 ), 3 );
	$check( is_array( $result ), 'Trash succeeds.' );
	$check( 1 === WriterHarness::$committed['note']['version'] && null !== WriterHarness::$committed['note']['trashed_at'], 'Trash keeps the version and sets trashed_at.' );
	$check( $history_before === WriterHarness::$committed['history'], 'Trash writes no revision row.' );

	$result = $writer->set_trashed( 7, true, array( 'expected_version' => 1 ), 3 );
	$check( is_array( $result ) && $history_before === WriterHarness::$committed['history'], 'Repeated trash changes nothing.' );

	$result = $writer->set_trashed( 7, false, array( 'expected_version' => 1 ), 3 );
	$check( is_array( $result ), 'Restore succeeds.' );
	$check( 1 === WriterHarness::$committed['note']['version'] && null === WriterHarness::$committed['note']['trashed_at'], 'Restore keeps the version and clears trashed_at.' );
	$check( $history_before === WriterHarness::$committed['history'], 'Restore writes no revision row.' );

	$result = $writer->update_note( 7, array( 'expected_version' => 1, 'title' => 'Edited after restore' ), 3 );
	$check( is_array( $result ) && 2 === WriterHarness::$committed['note']['version'] && array( $history_before[0], array( 2, 'updated' ) ) === WriterHarness::$committed['history'], 'The next content edit is version 2 and version 1 revision is untouched.' );

	WriterHarness::reset();
	WriterHarness::$fail_reference_read = true;
	$before = WriterHarness::$committed;
	$result = $writer->unlink( 7, 'task', 4, array( 'expected_version' => 1 ), 3 );
	$check( is_wp_error( $result ) && 'pandatask_note_storage_failed' === $result->get_error_code(), 'Unlink reference read returns storage error.' );
	$check( WriterHarness::$committed === $before, 'Failed unlink preserves note, references and history.' );
	$check( 0 === WriterHarness::$commits && 1 === WriterHarness::$rollbacks, 'Failed unlink rolls back instead of committing a no-op.' );

	// Restoring filters links by what the actor can read now. A lookup that
	// failed is not an answer, and must not remove the link.
	$linked = static function (): void {
		WriterHarness::reset();
		WriterHarness::$committed['references'] = array( array( 'target_type' => 'note', 'target_id' => 8, 'relation_type' => 'related' ) );
		WriterHarness::$committed['note']       = array_replace( WriterHarness::$committed['note'], array( 'title' => 'Same words', 'content_text' => 'Same words' ) );
	};
	$linked();
	WriterHarness::$fail_target_read = true;
	$before = WriterHarness::$committed;
	$result = $writer->restore_revision( 7, 1, array( 'expected_version' => 1 ), 3 );
	$check( is_wp_error( $result ) && 'pandatask_note_storage_failed' === $result->get_error_code(), 'A failed target lookup stops the restore.' );
	$check( WriterHarness::$committed === $before && 0 === WriterHarness::$commits && 1 === WriterHarness::$rollbacks, 'A stopped restore keeps the note and its link.' );
	$linked();
	WriterHarness::$target_unreadable = true;
	$result = $writer->restore_revision( 7, 1, array( 'expected_version' => 1 ), 3 );
	$check( is_array( $result ) && array() === WriterHarness::$committed['references'], 'A target the actor cannot read is still left out.' );
	$check( '' === WriterHarness::$committed['note']['title'], 'Restoring an old version does not bring back an automatic title.' );

	echo "notes-write-failures: {$checks} checks passed\n";
}
