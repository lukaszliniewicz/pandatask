<?php
/**
 * Bounded one-off removal of legacy fallback titles from existing notes.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Note;

use Pandatask\Domain\Note\NoteInput;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\NoteRepository;
use WP_Error;

/** Clears only generated fallback titles, preserving every other column. */
final class NoteTitleCleanup {
	public const OPTION       = 'pandatask_note_title_cleanup';
	public const DONE         = 'done';
	private const BATCH_SIZE  = 100;
	private const MAX_BATCHES = 5;

	/**
	 * Clear matching titles from one bounded batch, or preview the counts.
	 *
	 * @param bool $dry_run When true, count matches without updating rows.
	 * @param int  $after_id Exclusive note ID cursor.
	 * @param int  $limit Maximum notes to scan.
	 * @return array|WP_Error Counts and next cursor, or storage error.
	 */
	public function run( bool $dry_run = true, int $after_id = 0, int $limit = self::BATCH_SIZE ): array|WP_Error {
		global $wpdb;
		if ( $after_id < 0 || $limit < 1 || $limit > 500 ) {
			return NoteInput::invalid( 'limit' );
		}
		$table = DatabaseContext::getDbPrefix() . 'notes';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed plugin table; bounded legacy-title scan in ascending ID order.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id,title,content_text,version FROM {$table} WHERE id > %d AND title <> '' ORDER BY id ASC LIMIT %d", $after_id, $limit ), ARRAY_A );
		if ( NoteRepository::query_failed() || ! is_array( $rows ) ) {
			return NoteRepository::storage_error();
		}
		$scanned     = count( $rows );
		$matched     = 0;
		$cleared     = 0;
		$next_cursor = $after_id;
		foreach ( $rows as $row ) {
			$id          = (int) $row['id'];
			$title       = (string) $row['title'];
			$text        = (string) $row['content_text'];
			$next_cursor = $id;
			if ( ! self::is_fallback( $title, $text ) ) {
				continue;
			}
			++$matched;
			if ( $dry_run ) {
				continue;
			}
			// A note edited between the read and the write has a new version and keeps its title.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed plugin table; only the title column changes.
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET title = '' WHERE id = %d AND version = %d AND BINARY title = %s", $id, (int) $row['version'], $title ) );
			if ( NoteRepository::query_failed() || false === $updated ) {
				return NoteRepository::storage_error();
			}
			if ( 1 === $updated ) {
				++$cleared;
			}
		}
		return array(
			'dry_run'     => $dry_run,
			'scanned'     => $scanned,
			'matched'     => $matched,
			'cleared'     => $cleared,
			'skipped'     => $scanned - $matched,
			'next_cursor' => $next_cursor,
			'done'        => $scanned < $limit,
		);
	}

	/**
	 * Continue the bounded upgrade cleanup across at most five batches.
	 *
	 * @return array|WP_Error Accumulated counts or storage error.
	 */
	public function advance(): array|WP_Error {
		$state  = get_option( self::OPTION, '' );
		$totals = array(
			'dry_run' => false,
			'scanned' => 0,
			'matched' => 0,
			'cleared' => 0,
			'skipped' => 0,
			'done'    => true,
		);
		if ( self::DONE === $state ) {
			return $totals;
		}
		$cursor         = is_numeric( $state ) && (int) $state >= 0 ? (int) $state : 0;
		$totals['done'] = false;
		for ( $batch = 0; $batch < self::MAX_BATCHES; ++$batch ) {
			$result = $this->run( false, $cursor, self::BATCH_SIZE );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$totals['scanned']    += $result['scanned'];
			$totals['matched']    += $result['matched'];
			$totals['cleared']    += $result['cleared'];
			$totals['skipped']    += $result['skipped'];
			$cursor                = $result['next_cursor'];
			$totals['next_cursor'] = $cursor;
			if ( $result['done'] ) {
				update_option( self::OPTION, self::DONE, true );
				$totals['done'] = true;
				return $totals;
			}
			update_option( self::OPTION, $cursor, true );
		}
		return $totals;
	}

	/**
	 * Whether a stored title matches the legacy fallback rule.
	 *
	 * @param string $title Stored title.
	 * @param string $content_text Current plain text.
	 * @return bool Whether the title came from the old fallback.
	 */
	public static function is_fallback( string $title, string $content_text ): bool {
		if ( '' === trim( $content_text ) ) {
			return 'Untitled note' === $title || __( 'Untitled note', 'pandatask' ) === $title;
		}
		return self::slice( $content_text, 255 ) === $title;
	}

	/**
	 * First 255 Unicode characters.
	 *
	 * @param string $value Value.
	 * @param int    $max Maximum characters.
	 * @return string Slice.
	 */
	private static function slice( string $value, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max, 'UTF-8' ) : implode( '', array_slice( preg_split( '//u', $value, -1, PREG_SPLIT_NO_EMPTY ), 0, $max ) );
	}
}
