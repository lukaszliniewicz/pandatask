<?php
/**
 * One-time grouping of notes saved before groups existed.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Note;

use Pandatask\Domain\Note\NoteSourceGroup;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\NoteRepository;
use WP_Error;

/** Fills the group columns from the stored sources, a bounded batch per load. */
final class NoteSourceBackfill {
	public const OPTION      = 'pandatask_note_source_backfill';
	public const DONE        = 'done';
	private const BATCH_SIZE = 200;

	/**
	 * Group the next batch.
	 *
	 * @return array{grouped:int,done:bool}|WP_Error Progress or storage error.
	 */
	public function advance(): array|WP_Error {
		global $wpdb;
		$state = get_option( self::OPTION, '' );
		if ( self::DONE === $state ) {
			return array(
				'grouped' => 0,
				'done'    => true,
			);
		}
		$prefix = DatabaseContext::getDbPrefix();
		$after  = is_numeric( $state ) ? max( 0, (int) $state ) : 0;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed plugin table; bounded scan in ascending ID order.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$prefix}notes WHERE id > %d ORDER BY id ASC LIMIT %d", $after, self::BATCH_SIZE ) );
		if ( NoteRepository::query_failed() ) {
			return NoteRepository::storage_error();
		}
		$repository = new NoteRepository();
		$grouped    = 0;
		foreach ( $ids as $id ) {
			$result = $this->group( $repository, (int) $id );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			$grouped += (int) $result;
			$after    = (int) $id;
		}
		$done = count( $ids ) < self::BATCH_SIZE;
		update_option( self::OPTION, $done ? self::DONE : $after, true );
		return array(
			'grouped' => $grouped,
			'done'    => $done,
		);
	}

	/**
	 * Group one note from its current sources, unless it has a place already.
	 *
	 * @param NoteRepository $repository Repository.
	 * @param int            $id Note.
	 * @return bool|WP_Error Whether the note was grouped, or a storage error.
	 */
	private function group( NoteRepository $repository, int $id ): bool|WP_Error {
		if ( ! DatabaseContext::beginTransaction() ) {
			return NoteRepository::storage_error();
		}
		// An edit of the sources takes the same lock, so neither can miss the other.
		$note  = $repository->lock_note( $id );
		$group = NoteSourceGroup::NONE;
		if ( ! NoteRepository::query_failed() && null !== $note && '' === $note['source_key'] && empty( $note['source_moved'] ) ) {
			$group = NoteSourceGroup::from_sources( $repository->sources( $id ) );
		}
		$failed = NoteRepository::query_failed();
		if ( ! $failed && '' !== $group['source_key'] ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed plugin table; the row is locked above.
			$failed = false === $wpdb->update( DatabaseContext::getDbPrefix() . 'notes', $group, array( 'id' => $id ) );
		}
		if ( $failed || ! DatabaseContext::commit() ) {
			DatabaseContext::rollback();
			return NoteRepository::storage_error();
		}
		return '' !== $group['source_key'];
	}
}
