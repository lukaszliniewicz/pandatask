<?php
/**
 * Checked SQL for Note lifecycle and privacy operations.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Persistence;

use RuntimeException;

/** Fixed table names, checked reads, caller-owned transactions. */
final class NoteLifecycleRepository {
	/**
	 * Optional action table existence; read once per repository instance.
	 *
	 * @var ?bool
	 */
	private ?bool $actions_exist = null;

	/**
	 * Read incoming edge owners before acquiring row locks.
	 *
	 * @param int $id Target Note.
	 * @return array Note IDs.
	 */
	public function incoming_ids( int $id ): array {
		return array_map( 'intval', array_column( $this->rows( 'SELECT DISTINCT note_id FROM ' . $this->table( 'note_references' ) . " WHERE target_type = 'note' AND target_id = %d ORDER BY note_id", array( $id ) ), 'note_id' ) );
	}

	/**
	 * Find or lock a Note with errors distinguished from absence.
	 *
	 * @param int  $id Note ID.
	 * @param bool $lock Whether to lock.
	 * @return ?array Note.
	 */
	public function note( int $id, bool $lock = false ): ?array {
		$rows = $this->rows( 'SELECT * FROM ' . $this->table( 'notes' ) . ' WHERE id = %d' . ( $lock ? ' FOR UPDATE' : '' ), array( $id ) );
		return $rows[0] ?? null;
	}

	/**
	 * Remove source metadata atomically; leave created Tasks untouched.
	 *
	 * @param int $id Note ID.
	 * @return array Removed opaque keys.
	 */
	public function delete_note( int $id ): array {
		$keys = array_column( $this->rows( 'SELECT storage_key FROM ' . $this->table( 'note_assets' ) . ' WHERE note_id = %d', array( $id ) ), 'storage_key' );
		$this->execute( 'DELETE FROM ' . $this->table( 'note_references' ) . " WHERE target_type = 'note' AND target_id = %d", array( $id ) );
		foreach ( array( 'note_sources', 'note_references', 'note_revisions', 'note_asset_links', 'note_assets' ) as $suffix ) {
			$this->execute( 'DELETE FROM ' . $this->table( $suffix ) . ' WHERE note_id = %d', array( $id ) );
		}
		if ( $this->has_actions() ) {
			$this->execute( 'DELETE FROM ' . $this->table( 'note_actions' ) . ' WHERE note_id = %d', array( $id ) );
		}
		$this->execute( 'DELETE FROM ' . $this->table( 'notes' ) . ' WHERE id = %d', array( $id ) );
		return array_values( array_unique( $keys ) );
	}

	/**
	 * Count every asset row, including historical and publication copies.
	 *
	 * @param string $key Opaque storage key.
	 * @return int Reference count.
	 * @throws RuntimeException On an invalid count.
	 */
	public function asset_count( string $key ): int {
		$rows = $this->rows( 'SELECT COUNT(*) AS total FROM ' . $this->table( 'note_assets' ) . ' WHERE storage_key = %s', array( $key ) );
		if ( ! isset( $rows[0]['total'] ) || ! is_numeric( $rows[0]['total'] ) ) {
			throw new RuntimeException( 'Note storage query failed.' );
		}
		return (int) $rows[0]['total'] + ( new CaptureIngestRepository() )->journal_count( $key );
	}

	/**
	 * Export owned private Notes only.
	 *
	 * @param int $user_id User.
	 * @param int $page One-based page.
	 * @param int $limit Batch size.
	 * @return array Rows.
	 */
	public function export_page( int $user_id, int $page, int $limit = 20 ): array {
		return $this->rows( 'SELECT * FROM ' . $this->table( 'notes' ) . " WHERE scope = 'private' AND owner_user_id = %d ORDER BY id LIMIT %d OFFSET %d", array( $user_id, $limit, ( max( 1, $page ) - 1 ) * $limit ) );
	}

	/**
	 * Select the first remaining private Notes for erasure.
	 *
	 * @param int $user_id User.
	 * @param int $limit Batch size.
	 * @return array Rows.
	 */
	public function private_batch( int $user_id, int $limit = 20 ): array {
		return $this->rows( 'SELECT * FROM ' . $this->table( 'notes' ) . " WHERE scope = 'private' AND owner_user_id = %d ORDER BY id LIMIT %d", array( $user_id, $limit ) );
	}

	/**
	 * Select first retained Notes with current or historical attribution.
	 *
	 * Only schema-known snapshot paths select historical attribution.
	 * Quoted authored text is never inspected or rewritten.
	 *
	 * @param int $user_id User.
	 * @param int $limit Batch size.
	 * @return array Rows.
	 */
	public function retained_batch( int $user_id, int $limit = 20 ): array {
		$n        = $this->table( 'notes' );
		$r        = $this->table( 'note_revisions' );
		$f        = $this->table( 'note_references' );
		$a        = $this->table( 'note_assets' );
		$identity = "JSON_UNQUOTE(JSON_EXTRACT(r.snapshot_json, '$.note.created_by')) = %s OR JSON_UNQUOTE(JSON_EXTRACT(r.snapshot_json, '$.note.updated_by')) = %s OR JSON_UNQUOTE(JSON_EXTRACT(r.snapshot_json, '$.note.owner_user_id')) = %s";
		$args     = array( $user_id, $user_id, $user_id, (string) $user_id, (string) $user_id, (string) $user_id );
		foreach ( array( 'references', 'assets' ) as $collection ) {
			$identity .= " OR JSON_CONTAINS(JSON_EXTRACT(r.snapshot_json, '$.{$collection}[*].created_by'), %s) OR JSON_CONTAINS(JSON_EXTRACT(r.snapshot_json, '$.{$collection}[*].created_by'), %s)";
			$args[]    = (string) $user_id;
			$args[]    = '"' . $user_id . '"';
		}
		$sql = "SELECT n.* FROM $n n WHERE (n.scope = 'board' OR (n.scope = 'private' AND n.owner_user_id <> %d)) AND (n.created_by = %d OR n.updated_by = %d OR EXISTS (SELECT 1 FROM $r r WHERE r.note_id = n.id AND (r.actor_id = %d OR ($identity))) OR EXISTS (SELECT 1 FROM $f f WHERE f.note_id = n.id AND f.created_by = %d) OR EXISTS (SELECT 1 FROM $a a WHERE a.note_id = n.id AND a.created_by = %d)";
		array_unshift( $args, $user_id );
		$args[] = $user_id;
		$args[] = $user_id;
		if ( $this->has_actions() ) {
			$sql   .= ' OR EXISTS (SELECT 1 FROM ' . $this->table( 'note_actions' ) . ' x WHERE x.note_id = n.id AND x.actor_id = %d)';
			$args[] = $user_id;
		}
		$sql   .= ') ORDER BY n.id LIMIT %d';
		$args[] = $limit;
		return $this->rows( $sql, $args );
	}

	/**
	 * Anonymize relational identities and known historical snapshot fields.
	 *
	 * @param int $id Retained Note owned by another person or a board.
	 * @param int $user_id Erased user.
	 * @return void
	 * @throws RuntimeException On invalid historical metadata.
	 */
	public function anonymize_retained( int $id, int $user_id ): void {
		$notes = $this->table( 'notes' );
		$this->execute( "UPDATE $notes SET capture_id = %s, capture_hash = %s, created_by = 0 WHERE id = %d AND created_by = %d", array( 'anonymized-' . $id, str_repeat( '0', 64 ), $id, $user_id ) );
		$this->execute( "UPDATE $notes SET updated_by = 0 WHERE id = %d AND updated_by = %d", array( $id, $user_id ) );
		foreach ( array( 'note_references', 'note_assets' ) as $suffix ) {
			$this->execute( 'UPDATE ' . $this->table( $suffix ) . ' SET created_by = 0 WHERE note_id = %d AND created_by = %d', array( $id, $user_id ) );
		}
		if ( $this->has_actions() ) {
			$this->execute( 'UPDATE ' . $this->table( 'note_actions' ) . " SET actor_id = 0, capture_id = CONCAT('anonymized-action-', id), capture_hash = %s WHERE note_id = %d AND actor_id = %d", array( str_repeat( '0', 64 ), $id, $user_id ) );
		}
		$table = $this->table( 'note_revisions' );
		foreach ( $this->rows( "SELECT version, actor_id, snapshot_json FROM $table WHERE note_id = %d ORDER BY version", array( $id ) ) as $row ) {
			$snapshot = json_decode( $row['snapshot_json'], true, 512, JSON_THROW_ON_ERROR );
			if ( ! is_array( $snapshot ) || ! is_array( $snapshot['note'] ?? null ) ) {
				throw new RuntimeException( 'Invalid Note revision.' );
			}
			self::anonymize_snapshot( $snapshot, $user_id, $id );
			$json = wp_json_encode( $snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( ! is_string( $json ) ) {
				throw new RuntimeException( 'Invalid Note revision.' );
			}
			$this->execute( "UPDATE $table SET actor_id = %d, snapshot_json = %s WHERE note_id = %d AND version = %d", array( (int) $row['actor_id'] === $user_id ? 0 : (int) $row['actor_id'], $json, $id, (int) $row['version'] ) );
		}
	}

	/**
	 * Rewrite only schema-known identity metadata, preserving authored strings.
	 *
	 * @param array $snapshot Revision snapshot, by reference.
	 * @param int   $user_id User.
	 * @param int   $id Note ID.
	 * @return void
	 */
	public static function anonymize_snapshot( array &$snapshot, int $user_id, int $id ): void {
		foreach ( array( 'created_by', 'updated_by', 'owner_user_id' ) as $field ) {
			if ( (int) ( $snapshot['note'][ $field ] ?? 0 ) === $user_id ) {
				$snapshot['note'][ $field ] = 0;
				if ( 'created_by' === $field ) {
					$snapshot['note']['capture_id'] = 'anonymized-' . $id;
					if ( isset( $snapshot['note']['capture_hash'] ) ) {
						$snapshot['note']['capture_hash'] = str_repeat( '0', 64 );
					}
				}
			}
		}
		foreach ( array( 'references', 'assets' ) as $collection ) {
			foreach ( $snapshot[ $collection ] ?? array() as $index => $item ) {
				if ( (int) ( $item['created_by'] ?? 0 ) === $user_id ) {
					$snapshot[ $collection ][ $index ]['created_by'] = 0;
				}
			}
		}
	}

	/**
	 * Check optional additive action schema without wildcard ambiguity.
	 *
	 * @return bool Whether present.
	 */
	private function has_actions(): bool {
		global $wpdb;
		if ( null === $this->actions_exist ) {
			$table               = $this->table( 'note_actions' );
			$rows                = $this->rows( 'SHOW TABLES LIKE %s', array( $wpdb->esc_like( $table ) ) );
			$this->actions_exist = ! empty( $rows );
		}
		return $this->actions_exist;
	}

	/**
	 * Resolve a fixed internal table suffix.
	 *
	 * @param string $suffix Internal table suffix.
	 * @return string Identifier.
	 */
	private function table( string $suffix ): string {
		return DatabaseContext::getDbPrefix() . $suffix;
	}

	/**
	 * Execute a checked read from fixed internal SQL templates.
	 *
	 * @param string $sql Internal SQL template.
	 * @param array  $args Bound values.
	 * @return array Rows.
	 * @throws RuntimeException On any failed read.
	 */
	private function rows( string $sql, array $args ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Only private fixed-table templates reach this checked, uncached transaction reader; every value is bound here.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		if ( ! is_array( $rows ) || NoteRepository::query_failed() ) {
			throw new RuntimeException( 'Note storage query failed.' );
		}
		return $rows;
	}

	/**
	 * Execute a checked write from fixed internal SQL templates.
	 *
	 * @param string $sql Internal SQL template.
	 * @param array  $args Bound values.
	 * @return void
	 * @throws RuntimeException On any failed write.
	 */
	private function execute( string $sql, array $args ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Only private fixed-table templates reach this transaction writer; every value is bound here.
		if ( false === $wpdb->query( $wpdb->prepare( $sql, $args ) ) || NoteRepository::query_failed() ) {
			throw new RuntimeException( 'Note storage query failed.' );
		}
	}
}
