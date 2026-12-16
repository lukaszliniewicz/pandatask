<?php
/**
 * Durable receipts for tasks created from notes.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Persistence;

use WP_Error;

/** Fixed-table operations inside the task transaction. */
final class NoteActionRepository {

	/**
	 * Read the authoritative lightweight task receipt without hydration queries.
	 *
	 * @param int $task_id Created task ID.
	 * @return array|WP_Error Task receipt fields or storage failure.
	 */
	public function task_receipt( int $task_id ): array|WP_Error {
		global $wpdb;
		$table = DatabaseContext::getDbPrefix() . 'tasks';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Single authoritative receipt read on a fixed prefixed task table; permission is checked by the caller.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, name, board_name FROM {$table} WHERE id = %d", $task_id ), ARRAY_A );
		if ( NoteRepository::query_failed() || ! is_array( $row ) ) {
			return NoteRepository::storage_error();
		}
		return array(
			'id'         => (int) $row['id'],
			'name'       => $row['name'],
			'board_name' => $row['board_name'],
		);
	}

	/**
	 * Find an actor's accepted intent, checking the query before returning.
	 *
	 * @param int    $actor Actor ID.
	 * @param string $capture_id Durable capture ID.
	 * @return array|null|WP_Error Receipt or failure.
	 */
	public function find_capture( int $actor, string $capture_id ): array|null|WP_Error {
		global $wpdb;
		$table = DatabaseContext::getDbPrefix() . 'note_actions';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed prefixed receipt table; current durable replay lookup.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE actor_id = %d AND capture_id = %s", $actor, $capture_id ), ARRAY_A );
		if ( NoteRepository::query_failed() ) {
			return NoteRepository::storage_error();
		}
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Insert a receipt in the caller's transaction.
	 *
	 * @param int    $note_id Source note ID.
	 * @param int    $actor Actor ID.
	 * @param string $capture_id Durable capture ID.
	 * @param string $digest Normalized intent SHA-256.
	 * @param int    $task_id Created task ID.
	 * @return bool Whether insertion succeeded.
	 */
	public function insert( int $note_id, int $actor, string $capture_id, string $digest, int $task_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixed receipt table; caller owns the encompassing task transaction.
		return 1 === $wpdb->insert(
			DatabaseContext::getDbPrefix() . 'note_actions',
			array(
				'note_id'      => $note_id,
				'actor_id'     => $actor,
				'capture_id'   => $capture_id,
				'capture_hash' => $digest,
				'task_id'      => $task_id,
				'created_at'   => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s', '%d', '%s' )
		);
	}
}
