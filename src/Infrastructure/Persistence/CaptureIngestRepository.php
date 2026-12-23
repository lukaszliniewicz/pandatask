<?php
/**
 * Permanent actor-scoped desktop capture ledger.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Persistence;

use RuntimeException;

/** Checked uncached SQL; callers hold the actor lock and own transactions. */
final class CaptureIngestRepository {
	/**
	 * Serialize every admission and mutation by site and authenticated actor.
	 *
	 * @param int      $actor Actor.
	 * @param callable $callback Serialized operation.
	 * @return mixed Result.
	 * @throws RuntimeException On lock or database failure.
	 */
	public function serialized( int $actor, callable $callback ): mixed {
		global $wpdb;
		$name = 'pt_capture_' . substr( hash( 'sha256', ( defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : '' ) . ':' . DatabaseContext::getDbPrefix() . ':' . $actor ), 0, 48 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-scoped bounded actor lock.
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $name ) );
		if ( '1' !== (string) $locked || NoteRepository::query_failed() ) {
			throw new RuntimeException( 'Capture storage unavailable.' );
		}
		try {
			return $callback();
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the same connection lock on every path.
			$released = $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			if ( '1' !== (string) $released || NoteRepository::query_failed() ) {
				throw new RuntimeException( 'Capture storage unavailable.' );
			}
		}
	}

	/**
	 * Find only the authenticated actor's identity.
	 *
	 * @param int    $actor Actor.
	 * @param string $capture_id Canonical UUID.
	 * @return array|null Ledger row.
	 */
	public function find( int $actor, string $capture_id ): ?array {
		return $this->rows( 'SELECT * FROM ' . $this->table() . ' WHERE actor_user_id = %d AND capture_id = %s', array( $actor, $capture_id ) )[0] ?? null;
	}

	/**
	 * Reserve permanent identity.
	 *
	 * @param int    $actor Actor.
	 * @param array  $manifest Manifest.
	 * @param string $raw Immutable JSON.
	 * @param string $digest Digest.
	 * @return array New ledger row.
	 * @throws RuntimeException On failed persistence.
	 */
	public function reserve( int $actor, array $manifest, string $raw, string $digest ): array {
		global $wpdb;
		$now = current_time( 'mysql', true );
		$row = array(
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Fixed table and explicit checked insert under actor lock.
		if ( 1 !== $wpdb->insert( $this->table(), $row ) ) {
			throw new RuntimeException( 'Capture storage unavailable.' );
		}
		$row['id'] = (int) $wpdb->insert_id;
		return $row;
	}

	/**
	 * Persist an internal state transition; errors never look like absence.
	 *
	 * @param array $row Actor-scoped row.
	 * @param array $fields Internal values.
	 * @return array Updated row.
	 * @throws RuntimeException On failed update.
	 */
	public function update( array $row, array $fields ): array {
		global $wpdb;
		$fields['updated_at'] = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Caller holds actor lock; ledger acceptance shares canonical Note transaction.
		$result = $wpdb->update(
			$this->table(),
			$fields,
			array(
				'id'            => $row['id'],
				'actor_user_id' => $row['actor_user_id'],
			)
		);
		if ( false === $result || NoteRepository::query_failed() ) {
			throw new RuntimeException( 'Capture storage unavailable.' );
		}
		return array_replace( $row, $fields );
	}

	/**
	 * Check admission while the actor is serialized.
	 *
	 * @param int $actor Actor.
	 * @param int $bytes Proposed media reservation.
	 * @return bool Whether capacity is available.
	 * @throws RuntimeException On invalid results.
	 */
	public function admits( int $actor, int $bytes ): bool {
		$r = $this->rows( 'SELECT COUNT(*) AS total, COALESCE(SUM(reserved_bytes),0) AS bytes FROM ' . $this->table() . " WHERE actor_user_id = %d AND state = 'uploading'", array( $actor ) )[0] ?? null;
		if ( ! is_array( $r ) || ! isset( $r['total'], $r['bytes'] ) ) {
			throw new RuntimeException( 'Capture storage unavailable.' );
		}
		return (int) $r['total'] < 10 && (int) $r['bytes'] + $bytes <= 536870912;
	}

	/**
	 * Select a bounded maintenance page, without returning manifest content.
	 *
	 * @param int $after Exclusive row cursor.
	 * @param int $limit Maximum records.
	 * @return array Identities.
	 */
	public function maintenance_page( int $after, int $limit ): array {
		return $this->rows( 'SELECT id,actor_user_id,capture_id FROM ' . $this->table() . " WHERE id > %d AND (state = 'uploading' OR journal_json <> '{}' OR (state = 'committed')) ORDER BY id LIMIT %d", array( $after, $limit ) );
	}

	/**
	 * Bounded trusted privacy export for one actor only.
	 *
	 * @param int $actor Privacy subject.
	 * @param int $page One-based page.
	 * @param int $limit Page size from 1 to 100.
	 * @return array Actor-owned ledger rows, including pending manifest.
	 * @throws RuntimeException On invalid bounds or failed storage.
	 */
	public function actor_page( int $actor, int $page, int $limit = 20 ): array {
		if ( $actor <= 0 || $page < 1 || $limit < 1 || $limit > 100 || $page > intdiv( PHP_INT_MAX, $limit ) ) {
			throw new RuntimeException( 'Capture storage unavailable.' );
		}
		return $this->rows( 'SELECT * FROM ' . $this->table() . ' WHERE actor_user_id = %d ORDER BY id LIMIT %d OFFSET %d', array( $actor, $limit, ( $page - 1 ) * $limit ) );
	}

	/**
	 * First bounded actor-owned rows still needing erasure cleanup.
	 *
	 * @param int $actor Privacy subject.
	 * @param int $limit Maximum records.
	 * @return array Rows.
	 */
	public function erasure_batch( int $actor, int $limit ): array {
		return $this->rows( 'SELECT * FROM ' . $this->table() . " WHERE actor_user_id = %d AND (state <> 'purged' OR manifest_json IS NOT NULL OR journal_json <> '{}') ORDER BY id LIMIT %d", array( $actor, $limit ) );
	}

	/**
	 * Count durable journal reservations globally, excluding one cleanup owner.
	 *
	 * @param string $key Opaque publication key.
	 * @param int    $except_id Row being cleaned, or zero.
	 * @return int Reservation count.
	 * @throws RuntimeException On malformed journals.
	 */
	public function journal_count( string $key, int $except_id = 0 ): int {
		$count = 0;
		// Journal objects have <=20 keys; LIKE narrows candidates without trusting wildcard input.
		global $wpdb;
		$rows = $this->rows( 'SELECT journal_json FROM ' . $this->table() . ' WHERE id <> %d AND (journal_json LIKE %s OR journal_json LIKE %s)', array( $except_id, '%' . $wpdb->esc_like( $key ) . '%', '%' . $wpdb->esc_like( str_replace( '/', '\\/', $key ) ) . '%' ) );
		foreach ( $rows as $row ) {
			$journal = json_decode( $row['journal_json'], true );
			if ( ! is_array( $journal ) ) {
				throw new RuntimeException( 'Capture storage unavailable.' );
			}
			$count += in_array( $key, $journal, true ) ? 1 : 0;
		}
		return $count;
	}

	/**
	 * Get actual Note asset references for cleanup, including history/publication.
	 *
	 * @param string $key Storage key.
	 * @return int Count.
	 * @throws RuntimeException On invalid query results.
	 */
	public function asset_count( string $key ): int {
		$r = $this->rows( 'SELECT COUNT(*) AS total FROM ' . DatabaseContext::getDbPrefix() . 'note_assets WHERE storage_key = %s', array( $key ) );
		if ( ! isset( $r[0]['total'] ) || ! is_numeric( $r[0]['total'] ) ) {
			throw new RuntimeException( 'Capture storage unavailable.' );
		}
		return (int) $r[0]['total'];
	}

	/**
	 * Check whether a Task created by a capture still exists.
	 *
	 * @param int $task_id Task ID.
	 * @return bool Existence.
	 * @throws RuntimeException On invalid query results.
	 */
	public function task_exists( int $task_id ): bool {
		if ( $task_id <= 0 ) {
			return false;
		}
		$r = $this->rows( 'SELECT COUNT(*) AS total FROM ' . DatabaseContext::getDbPrefix() . 'tasks WHERE id = %d', array( $task_id ) )[0] ?? null;
		if ( ! is_array( $r ) || ! isset( $r['total'] ) || ! is_numeric( $r['total'] ) ) {
			throw new RuntimeException( 'Capture storage unavailable.' );
		}
		return (int) $r['total'] > 0;
	}

	/**
	 * Checked row query for fixed internal SQL.
	 *
	 * @param string $sql Fixed SQL.
	 * @param array  $args Values.
	 * @return array Rows.
	 * @throws RuntimeException On any database failure.
	 */
	private function rows( string $sql, array $args ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- SQL is assembled only from fixed table identifiers and placeholders in this repository.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		if ( NoteRepository::query_failed() || ! is_array( $rows ) ) {
			throw new RuntimeException( 'Capture storage unavailable.' );
		}
		return $rows;
	}

	/**
	 * Fixed site-prefixed ledger table.
	 *
	 * @return string Table.
	 */
	private function table(): string {
		return DatabaseContext::getDbPrefix() . 'capture_ingest';
	}
}
