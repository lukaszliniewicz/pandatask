<?php
/**
 * SQL storage for independent notes.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Persistence;

use Pandatask\Domain\Note\NoteSourceGroup;
use WP_Error;

/** Fixed-table SQL operations; callers own ordinary transaction boundaries. */
final class NoteRepository {
	/**
	 * Fixed prefixed notes table.
	 *
	 * @var string
	 */
	private string $notes;
	/**
	 * Fixed prefixed source table.
	 *
	 * @var string
	 */
	private string $sources;
	/**
	 * Fixed prefixed reference table.
	 *
	 * @var string
	 */
	private string $references;
	/**
	 * Fixed prefixed revision table.
	 *
	 * @var string
	 */
	private string $revisions;

	/**
	 * Construct.
	 */
	public function __construct() {
		$prefix           = DatabaseContext::getDbPrefix();
		$this->notes      = $prefix . 'notes';
		$this->sources    = $prefix . 'note_sources';
		$this->references = $prefix . 'note_references';
		$this->revisions  = $prefix . 'note_revisions';
	}

	/**
	 * Find note.
	 *
	 * @param int $id Id.
	 * @return ?array Result.
	 */
	public function find_note( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed prefixed note table and current authorization data.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->notes} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Lock note.
	 *
	 * @param int $id Id.
	 * @return ?array Result.
	 */
	public function lock_note( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Transaction row lock on fixed prefixed table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->notes} WHERE id = %d FOR UPDATE", $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Find capture.
	 *
	 * @param int    $actor Actor.
	 * @param string $capture_id Capture id.
	 * @return ?array Result.
	 */
	public function find_capture( int $actor, string $capture_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Durable idempotency key lookup.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->notes} WHERE created_by = %d AND capture_id = %s", $actor, $capture_id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Board names.
	 *
	 * @return array Result.
	 */
	public function board_names(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Current board inventory from fixed note table.
		return array_values( array_filter( (array) $wpdb->get_col( "SELECT DISTINCT board_name FROM {$this->notes} WHERE scope = 'board'" ), 'is_string' ) );
	}

	/**
	 * Sources.
	 *
	 * @param int $id Id.
	 * @return array Result.
	 */
	public function sources( int $id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed child table.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->sources} WHERE note_id = %d ORDER BY position ASC, id ASC", $id ), ARRAY_A );
	}

	/**
	 * References.
	 *
	 * @param int $id Id.
	 * @return array Result.
	 */
	public function references( int $id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed child table; never returned directly to callers.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->references} WHERE note_id = %d ORDER BY target_type ASC, target_id ASC, relation_type ASC", $id ), ARRAY_A );
	}

	/**
	 * Create bundle.
	 *
	 * @param array  $normalized_note Normalized note.
	 * @param array  $sources Sources.
	 * @param array  $references References.
	 * @param int    $actor Actor.
	 * @param string $origin Origin.
	 * @param string $event Event.
	 * @param array  $assets Authorized current images to clone for publication.
	 * @param array  $initial_assets Validated prepared initial asset metadata.
	 * @return int|WP_Error Result.
	 */
	public function create_bundle( array $normalized_note, array $sources, array $references, int $actor, string $origin, string $event, array $assets = array(), array $initial_assets = array() ): int|WP_Error {
		global $wpdb;
		$now    = current_time( 'mysql', true );
		$fields = array(
			'scope'          => $normalized_note['scope'],
			'board_name'     => $normalized_note['board_name'],
			'owner_user_id'  => $normalized_note['owner_user_id'],
			'created_by'     => $actor,
			'updated_by'     => $actor,
			'title'          => $normalized_note['title'],
			'content'        => $normalized_note['content'],
			'content_text'   => $normalized_note['content_text'],
			'instructions'   => $normalized_note['instructions'],
			'format_version' => 1,
			'category_id'    => $normalized_note['category_id'],
			'capture_id'     => $normalized_note['capture_id'],
			'capture_hash'   => $normalized_note['capture_hash'],
			'version'        => 1,
			'created_at'     => $now,
			'updated_at'     => $now,
			'trashed_at'     => null,
		) + NoteSourceGroup::from_sources( $sources );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Transactional fixed-table persistence.
		if ( false === $wpdb->insert( $this->notes, $fields ) ) {
			return self::storage_error();
		}
		$id         = (int) $wpdb->insert_id;
		$related    = array_values( array_filter( $references, static fn( array $reference ): bool => 'published_from' !== ( $reference['relation_type'] ?? 'related' ) ) );
		$provenance = array_values( array_filter( $references, static fn( array $reference ): bool => 'published_from' === ( $reference['relation_type'] ?? 'related' ) ) );
		if ( ! $this->replace_sources( $id, $sources ) || ! $this->replace_references( $id, $related, $actor ) ) {
			return self::storage_error();
		}
		foreach ( $provenance as $reference ) {
			if ( 'note' !== $reference['target_type'] || ! $this->add_reference( $id, 'note', (int) $reference['target_id'], 'published_from', $actor ) ) {
				return self::storage_error();
			}
		}
		$asset_repository = new NoteAssetRepository();
		foreach ( $initial_assets as $metadata ) {
			$asset_id = $asset_repository->insert_asset( $id, $metadata, $actor );
			if ( is_wp_error( $asset_id ) || ! $asset_repository->link( $id, $asset_id ) ) {
				return self::storage_error();
			}
		}
		if ( ! ( new NoteAssetRepository() )->clone_for_note( $id, $assets, $actor ) || ! $this->record_revision( $id, $actor, $origin, $event ) ) {
			return self::storage_error();
		}
		return $id;
	}

	/**
	 * Replace sources.
	 *
	 * @param int   $note_id Note id.
	 * @param array $sources Sources.
	 * @return bool Result.
	 */
	public function replace_sources( int $note_id, array $sources ): bool {
		global $wpdb;
		$keep = array_values( array_filter( array_map( static fn( array $source ): int => (int) ( $source['id'] ?? 0 ), $sources ) ) );
		if ( $keep ) {
			$marks = implode( ', ', array_fill( 0, count( $keep ), '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table with bounded integer placeholders.
			$result = $wpdb->query( $wpdb->prepare( "DELETE FROM {$this->sources} WHERE note_id = %d AND id NOT IN ({$marks})", array_merge( array( $note_id ), $keep ) ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed child table.
			$result = $wpdb->query( $wpdb->prepare( "DELETE FROM {$this->sources} WHERE note_id = %d", $note_id ) );
		}
		if ( false === $result ) {
			return false;
		}
		foreach ( $sources as $position => $source ) {
			$fields = array(
				'note_id'        => $note_id,
				'kind'           => $source['kind'],
				'namespace'      => $source['namespace'],
				'url'            => $source['url'],
				'external_id'    => $source['external_id'],
				'title'          => $source['title'],
				'excerpt'        => $source['excerpt'],
				'source_version' => $source['source_version'],
				'locator_json'   => $source['locator_json'],
				'captured_at'    => null === ( $source['captured_at'] ?? null ) ? current_time( 'mysql', true ) : str_replace( array( 'T', 'Z' ), array( ' ', '' ), $source['captured_at'] ),
				'position'       => $position,
			);
			if ( ! empty( $source['id'] ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transactional child row update.
				$updated = $wpdb->update(
					$this->sources,
					$fields,
					array(
						'id'      => (int) $source['id'],
						'note_id' => $note_id,
					)
				);
				if ( 1 !== $updated && 0 !== $updated ) {
					return false;
				}
			} elseif ( false === $wpdb->insert( $this->sources, $fields ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transactional child row insert.
				return false;
			}
		}
		return true;
	}

	/**
	 * Add reference.
	 *
	 * @param int    $note_id Note id.
	 * @param string $type Type.
	 * @param int    $target_id Target id.
	 * @param string $relation Relation.
	 * @param int    $actor Actor.
	 * @return bool Result.
	 */
	public function add_reference( int $note_id, string $type, int $target_id, string $relation, int $actor ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Transactional fixed-table edge insertion.
		return false !== $wpdb->insert(
			$this->references,
			array(
				'note_id'       => $note_id,
				'target_type'   => $type,
				'target_id'     => $target_id,
				'relation_type' => $relation,
				'created_by'    => $actor,
				'created_at'    => current_time( 'mysql', true ),
			)
		);
	}

	/**
	 * Remove reference.
	 *
	 * @param int    $note_id Note id.
	 * @param string $type Type.
	 * @param int    $target_id Target id.
	 * @param string $relation Relation.
	 * @return bool Result.
	 */
	public function remove_reference( int $note_id, string $type, int $target_id, string $relation = 'related' ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transactional fixed-table edge deletion.
		return false !== $wpdb->delete(
			$this->references,
			array(
				'note_id'       => $note_id,
				'target_type'   => $type,
				'target_id'     => $target_id,
				'relation_type' => $relation,
			)
		);
	}

	/**
	 * Replace references.
	 *
	 * @param int   $note_id Note id.
	 * @param array $references References.
	 * @param int   $actor Actor.
	 * @return bool Result.
	 */
	public function replace_references( int $note_id, array $references, int $actor ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed relation and table.
		if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$this->references} WHERE note_id = %d AND relation_type = 'related'", $note_id ) ) ) {
			return false;
		}
		foreach ( $references as $reference ) {
			if ( ! $this->add_reference( $note_id, $reference['target_type'], (int) $reference['target_id'], 'related', $actor ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Update note.
	 *
	 * Versions count content edits only: trash and restore pass
	 * $bump_version as false so moving a note to or from trash does not
	 * consume a version number (I-15).
	 *
	 * @param int   $id Id.
	 * @param array $fields Fields.
	 * @param int   $actor Actor.
	 * @param bool  $bump_version Whether this change counts as a new version.
	 * @return bool Result.
	 */
	public function update_note( int $id, array $fields, int $actor, bool $bump_version = true ): bool {
		global $wpdb;
		$allowed = array( 'title', 'content', 'content_text', 'instructions', 'format_version', 'category_id', 'trashed_at', 'source_key', 'source_title', 'source_url', 'source_moved' );
		if ( array_diff( array_keys( $fields ), $allowed ) ) {
			return false;
		}
		$fields['updated_by'] = $actor;
		$fields['updated_at'] = current_time( 'mysql', true );
		if ( $bump_version ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table and restricted field names.
			$result = $wpdb->query( $wpdb->prepare( "UPDATE {$this->notes} SET version = version + 1 WHERE id = %d", $id ) );
			if ( 1 !== $result ) {
				return false;
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transactional canonical note update.
		return false !== $wpdb->update( $this->notes, $fields, array( 'id' => $id ) );
	}

	/**
	 * Record revision.
	 *
	 * @param int    $id Id.
	 * @param int    $actor Actor.
	 * @param string $origin Origin.
	 * @param string $event Event.
	 * @return bool Result.
	 */
	public function record_revision( int $id, int $actor, string $origin, string $event ): bool {
		global $wpdb;
		$note = $this->find_note( $id );
		if ( null === $note ) {
			return false;
		}
		unset( $note['capture_hash'] );
		$sources = $this->sources( $id );
		if ( self::query_failed() ) {
			return false;
		}
		$references = $this->references( $id );
		if ( self::query_failed() ) {
			return false;
		}
		$assets = ( new NoteAssetRepository() )->list_for_note( $id );
		if ( self::query_failed() ) {
			return false;
		}
		$snapshot = array(
			'note'       => $note,
			'sources'    => $sources,
			'references' => $references,
			'assets'     => $assets,
		);
		$json     = wp_json_encode( $snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $json ) ) {
			return false;
		}
		// Revision rows are insert-only and immutable. Trash and restore
		// write no revision row at all (I-15): they change only the note
		// row, and readers derive the trash state from trashed_at there.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transactional immutable revision insert.
		return false !== $wpdb->insert(
			$this->revisions,
			array(
				'note_id'       => $id,
				'version'       => (int) $note['version'],
				'actor_id'      => $actor,
				'event'         => $event,
				'origin'        => $origin,
				'snapshot_json' => $json,
				'created_at'    => current_time( 'mysql', true ),
			)
		);
	}

	/**
	 * Revision.
	 *
	 * @param int $id Id.
	 * @param int $version Version.
	 * @return ?array Result.
	 */
	public function revision( int $id, int $version ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Current immutable history from fixed table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->revisions} WHERE note_id = %d AND version = %d", $id, $version ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Revision page.
	 *
	 * @param int $id Id.
	 * @param int $limit Limit.
	 * @param int $offset Offset.
	 * @return array Result.
	 */
	public function revision_page( int $id, int $limit, int $offset ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table; excludes snapshot data.
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT note_id,version,actor_id,event,origin,created_at FROM {$this->revisions} WHERE note_id = %d ORDER BY version DESC LIMIT %d OFFSET %d", $id, $limit, $offset ), ARRAY_A );
	}

	/**
	 * Revision count.
	 *
	 * @param int $id Id.
	 * @return int Result.
	 */
	public function revision_count( int $id ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table metadata count.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->revisions} WHERE note_id = %d", $id ) );
	}

	/**
	 * Matching ids.
	 *
	 * @param int   $actor Actor.
	 * @param array $boards Boards.
	 * @param array $filters Filters.
	 * @return array Result.
	 */
	public function matching_ids( int $actor, array $boards, array $filters ): array {
		global $wpdb;
		$where    = array();
		$args     = array();
		$scope    = $filters['scope'];
		$audience = array();
		if ( 'board' !== $scope ) {
			$audience[] = '(n.scope = \'private\' AND n.owner_user_id = %d)';
			$args[]     = $actor;
		}
		if ( 'private' !== $scope && $boards ) {
			$marks      = implode( ', ', array_fill( 0, count( $boards ), '%s' ) );
			$audience[] = "(n.scope = 'board' AND n.board_name IN ({$marks}))";
			array_push( $args, ...$boards );
		}
		if ( ! $audience ) {
			return array();
		}
		$where[] = '(' . implode( ' OR ', $audience ) . ')';
		if ( isset( $filters['board_name'] ) ) {
			$where[] = 'n.board_name = %s';
			$args[]  = $filters['board_name'];
		}
		if ( 'active' === $filters['state'] ) {
			$where[] = 'n.trashed_at IS NULL';
		} elseif ( 'trash' === $filters['state'] ) {
			$where[] = 'n.trashed_at IS NOT NULL';
		}
		if ( isset( $filters['category_id'] ) ) {
			$where[] = 'n.category_id = %d';
			$args[]  = $filters['category_id'];
		}
		if ( '' !== $filters['search'] ) {
			$like    = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
			$where[] = "(n.title LIKE %s OR n.content_text LIKE %s OR EXISTS (SELECT 1 FROM {$this->sources} s WHERE s.note_id = n.id AND (s.title LIKE %s OR s.excerpt LIKE %s OR s.url LIKE %s)))";
			array_push( $args, $like, $like, $like, $like, $like );
		}
		if ( isset( $filters['target_type'], $filters['target_id'] ) ) {
			$relations = 'note' === $filters['target_type'] ? "('related','published_from')" : "('related')";
			$where[]   = "EXISTS (SELECT 1 FROM {$this->references} r WHERE r.note_id = n.id AND r.target_type = %s AND r.target_id = %d AND r.relation_type IN {$relations})";
			array_push( $args, $filters['target_type'], $filters['target_id'] );
		}
		$sql = "SELECT n.id FROM {$this->notes} n WHERE " . implode( ' AND ', $where ) . ' ORDER BY n.updated_at DESC, n.id DESC';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Fixed identifiers and safely prepared dynamic predicate; permission predicate precedes pagination.
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( $sql, ...$args ) ) );
	}

	/**
	 * Unlink target.
	 *
	 * @param string $type Type.
	 * @param int    $target_id Target id.
	 * @param int    $actor Actor.
	 * @return bool Result.
	 */
	public function unlink_target( string $type, int $target_id, int $actor ): bool {
		global $wpdb;
		if ( ! in_array( $type, array( 'project', 'task' ), true ) || $target_id <= 0 ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table, ascending IDs for deterministic row locking.
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT note_id FROM {$this->references} WHERE target_type = %s AND target_id = %d ORDER BY note_id ASC", $type, $target_id ) ) );
		if ( self::query_failed() ) {
			return false;
		}
		foreach ( $ids as $id ) {
			if ( null === $this->lock_note( $id ) ) {
				return false;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed transactional child table.
			$removed = $wpdb->query( $wpdb->prepare( "DELETE FROM {$this->references} WHERE note_id = %d AND target_type = %s AND target_id = %d", $id, $type, $target_id ) );
			if ( false === $removed || ( $removed > 0 && ( ! $this->update_note( $id, array(), $actor ) || ! $this->record_revision( $id, $actor, 'user', 'target_deleted' ) ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Clear category.
	 *
	 * @param int    $category_id Category id.
	 * @param string $board_name Board name.
	 * @param int    $actor Actor.
	 * @return bool Result.
	 */
	public function clear_category( int $category_id, string $board_name, int $actor ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed table, board-scoped ascending IDs.
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$this->notes} WHERE category_id = %d AND board_name = %s ORDER BY id ASC", $category_id, $board_name ) ) );
		if ( self::query_failed() ) {
			return false;
		}
		foreach ( $ids as $id ) {
			$note = $this->lock_note( $id );
			if ( null === $note ) {
				return false;
			}
			if ( (int) $note['category_id'] === $category_id && ( ! $this->update_note( $id, array( 'category_id' => null ), $actor ) || ! $this->record_revision( $id, $actor, 'user', 'category_deleted' ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Read the error state immediately after a note storage query.
	 *
	 * Queries change the shared wpdb state; each operation must inspect it
	 * before a later query can replace the failure with a successful result.
	 *
	 * @phpstan-impure
	 * @return bool Whether the last database operation failed.
	 */
	public static function query_failed(): bool {
		global $wpdb;
		return '' !== $wpdb->last_error;
	}

	/**
	 * Storage error.
	 *
	 * @return WP_Error Result.
	 */
	public static function storage_error(): WP_Error {
		return new WP_Error( 'pandatask_note_storage_failed', __( 'The note could not be saved.', 'pandatask' ), array( 'status' => 500 ) );
	}
}
