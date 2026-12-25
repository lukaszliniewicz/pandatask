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
			$sources = $repository->sources( (int) $id );
			if ( NoteRepository::query_failed() ) {
				return NoteRepository::storage_error();
			}
			$group = NoteSourceGroup::from_sources( $sources );
			if ( '' !== $group['source_key'] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed plugin table; only empty group columns change, so a repeated batch is harmless.
				$updated = $wpdb->update(
					$prefix . 'notes',
					$group,
					array(
						'id'         => (int) $id,
						'source_key' => '',
					)
				);
				if ( false === $updated ) {
					return NoteRepository::storage_error();
				}
				$grouped += $updated;
			}
			$after = (int) $id;
		}
		$done = count( $ids ) < self::BATCH_SIZE;
		update_option( self::OPTION, $done ? self::DONE : $after, true );
		return array(
			'grouped' => $grouped,
			'done'    => $done,
		);
	}
}
