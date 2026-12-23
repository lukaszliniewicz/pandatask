<?php
/**
 * Permission-filtered, bounded note summary queries.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Persistence;

use Pandatask\Application\Security\GroupBoardAccess;
use WP_Error;

require_once __DIR__ . '/../../Application/Security/GroupBoardAccess.php';

/** Builds fixed-table predicates without hydrating notes or reference targets. */
final class NoteListRepository {
	/**
	 * Fixed plugin table prefix.
	 *
	 * @var string
	 */
	private string $prefix;

	/** Construct. */
	public function __construct() {
		$this->prefix = DatabaseContext::getDbPrefix();
	}

	/**
	 * Inventory every board relevant to note and target visibility.
	 *
	 * @return array|WP_Error Distinct board names or storage error.
	 */
	public function board_names(): array|WP_Error {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed plugin tables; UNION deduplicates before permission checks.
		$rows = $wpdb->get_col( "SELECT board_name FROM {$this->prefix}notes UNION SELECT board_name FROM {$this->prefix}projects UNION SELECT board_name FROM {$this->prefix}tasks" );
		return NoteRepository::query_failed() ? NoteRepository::storage_error() : array_values( array_filter( (array) $rows, 'is_string' ) );
	}

	/**
	 * Count and fetch only the requested summary page.
	 *
	 * @param int   $actor Actor.
	 * @param array $boards Current readable boards, evaluated once per board.
	 * @param array $filters Validated list filters.
	 * @return array|WP_Error Count and summaries or storage error.
	 */
	public function list_notes( int $actor, array $boards, array $filters ): array|WP_Error {
		global $wpdb;
		$args  = array();
		$where = array( $this->audience( 'n', $actor, $boards, $filters['scope'], $args ) );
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
			$where[] = "(n.title LIKE %s OR n.content_text LIKE %s OR EXISTS (SELECT 1 FROM {$this->prefix}note_sources s WHERE s.note_id = n.id AND (s.title LIKE %s OR s.excerpt LIKE %s OR s.url LIKE %s)))";
			array_push( $args, $like, $like, $like, $like, $like );
		}
		if ( isset( $filters['target_type'], $filters['target_id'] ) ) {
			$relations = 'note' === $filters['target_type'] ? "('related','published_from')" : "('related')";
			$where[]   = "EXISTS (SELECT 1 FROM {$this->prefix}note_references r WHERE r.note_id = n.id AND r.target_type = %s AND r.target_id = %d AND r.relation_type IN {$relations})";
			array_push( $args, $filters['target_type'], $filters['target_id'] );
			$where[] = $this->target_visible( $filters['target_type'], $filters['target_id'], $actor, $boards, $args );
		}
		if ( $filters['unfiled'] ) {
			$where[] = 'n.category_id IS NULL';
			$project = $this->project_visible( 'p', $boards, $args );
			$task    = $this->task_visible( 't', $actor, $boards, $args );
			$where[] = "NOT EXISTS (SELECT 1 FROM {$this->prefix}note_references ur WHERE ur.note_id = n.id AND ur.relation_type = 'related' AND ((ur.target_type = 'project' AND EXISTS (SELECT 1 FROM {$this->prefix}projects p WHERE p.id = ur.target_id AND {$project})) OR (ur.target_type = 'task' AND EXISTS (SELECT 1 FROM {$this->prefix}tasks t WHERE t.id = ur.target_id AND {$task}))))";
		}
		$predicate = implode( ' AND ', $where );
		$count_sql = "SELECT COUNT(*) FROM {$this->prefix}notes n WHERE {$predicate}";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Fixed tables and generated predicates; every variable value is bound below.
		$total = (int) $wpdb->get_var( $args ? $wpdb->prepare( $count_sql, ...$args ) : $count_sql );
		if ( NoteRepository::query_failed() ) {
			return NoteRepository::storage_error();
		}
		$images = "{$this->prefix}note_asset_links l INNER JOIN {$this->prefix}note_assets a ON a.id = l.asset_id AND a.note_id = l.note_id WHERE l.note_id = n.id AND a.kind <> 'audio'";
		$page   = "SELECT n.id,n.scope,n.board_name,n.owner_user_id,n.title,n.category_id,n.version,n.created_at,n.updated_at,n.trashed_at,LEFT(COALESCE(NULLIF(n.content_text,''),(SELECT s.excerpt FROM {$this->prefix}note_sources s WHERE s.note_id = n.id AND s.excerpt <> '' ORDER BY s.position ASC,s.id ASC LIMIT 1),''),240) AS excerpt,(SELECT a.id FROM {$images} ORDER BY l.position ASC,a.id ASC LIMIT 1) AS image_id,(SELECT COUNT(*) FROM {$images}) AS image_count,LEFT(n.content_text,400) AS display_text,(SELECT s.title FROM {$this->prefix}note_sources s WHERE s.note_id = n.id AND s.title REGEXP '[^[:space:]]' ORDER BY s.position ASC,s.id ASC LIMIT 1) AS display_source_title,(SELECT a.kind FROM {$this->prefix}note_asset_links l INNER JOIN {$this->prefix}note_assets a ON a.id = l.asset_id AND a.note_id = l.note_id WHERE l.note_id = n.id ORDER BY l.position ASC,a.id ASC LIMIT 1) AS display_asset_kind FROM {$this->prefix}notes n WHERE {$predicate} ORDER BY n.updated_at DESC,n.id DESC LIMIT %d OFFSET %d";
		$sql    = "SELECT p.*,i.kind AS image_kind,i.bytes AS image_bytes,COALESCE(il.alt_override,i.alt) AS image_alt FROM ({$page}) p LEFT JOIN {$this->prefix}note_assets i ON i.id = p.image_id LEFT JOIN {$this->prefix}note_asset_links il ON il.note_id = p.id AND il.asset_id = p.image_id ORDER BY p.updated_at DESC,p.id DESC";
		array_push( $args, $filters['per_page'], ( $filters['page'] - 1 ) * $filters['per_page'] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- Identical count/page predicate, bound limit and offset; full content and instructions are never selected.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );
		return NoteRepository::query_failed() ? NoteRepository::storage_error() : array(
			'notes' => (array) $rows,
			'total' => $total,
		);
	}

	/**
	 * Build the note audience predicate.
	 *
	 * @param string $alias Fixed note alias.
	 * @param int    $actor Actor.
	 * @param array  $boards Readable boards.
	 * @param string $scope Requested scope.
	 * @param array  $args Bound arguments, appended in SQL order.
	 * @return string Predicate.
	 */
	private function audience( string $alias, int $actor, array $boards, string $scope, array &$args ): string {
		$parts = array();
		if ( 'board' !== $scope ) {
			$parts[] = "({$alias}.scope = 'private' AND {$alias}.owner_user_id = %d)";
			$args[]  = $actor;
		}
		$boards = array_values( array_filter( $boards, static fn( string $board ): bool => ! preg_match( '/^user_[0-9]+$/D', $board ) ) );
		if ( 'private' !== $scope ) {
			$parts[] = "({$alias}.scope = 'board' AND " . $this->in_boards( $alias . '.board_name', $boards, $args ) . ')';
		}
		return $parts ? '(' . implode( ' OR ', $parts ) . ')' : '0=1';
	}

	/**
	 * Empty-list-safe board membership predicate.
	 *
	 * @param string $column Fixed qualified column.
	 * @param array  $boards Readable boards.
	 * @param array  $args Bound arguments.
	 * @return string Predicate.
	 */
	private function in_boards( string $column, array $boards, array &$args ): string {
		if ( ! $boards ) {
			return '0=1';
		}
		$marks = implode( ', ', array_fill( 0, count( $boards ), '%s' ) );
		array_push( $args, ...$boards );
		return "{$column} IN ({$marks})";
	}

	/**
	 * Existing project visibility; no status exclusions.
	 *
	 * @param string $alias Fixed project alias.
	 * @param array  $boards Readable boards.
	 * @param array  $args Bound arguments.
	 * @return string Predicate.
	 */
	private function project_visible( string $alias, array $boards, array &$args ): string {
		return $this->in_boards( $alias . '.board_name', $boards, $args );
	}

	/**
	 * Mirror TaskAccessPolicy::canReadTask without per-target hydration.
	 *
	 * @param string $alias Fixed task alias.
	 * @param int    $actor Actor.
	 * @param array  $boards Readable boards.
	 * @param array  $args Bound arguments.
	 * @return string Predicate.
	 */
	private function task_visible( string $alias, int $actor, array $boards, array &$args ): string {
		global $wpdb;
		$args[] = $actor;
		$args[] = $actor;
		$board  = $this->in_boards( $alias . '.board_name', $boards, $args );
		$args[] = $actor;
		$args[] = $actor;
		// Direct participation shortcuts apply to group boards only while
		// the board is readable, except tasks on a deleted group's board
		// where the shortcut survives (D24, P04-05).
		$participation_board = "SUBSTR(LOWER({$alias}.board_name), 1, 6) <> 'group_'";
		$deleted_group       = GroupBoardAccess::deleted_group_board_sql( $alias . '.board_name' );
		if ( '' !== $deleted_group ) {
			$participation_board = "({$participation_board} OR {$deleted_group})";
		}
		return "((({$alias}.creator_id = %d OR EXISTS (SELECT 1 FROM {$this->prefix}assignments a WHERE a.task_id = {$alias}.id AND a.user_id = %d)) AND {$participation_board}) OR {$board} OR ({$alias}.inbox_state IS NOT NULL AND {$alias}.inbox_state <> '' AND {$alias}.board_name REGEXP '^user_[0-9]+$' AND EXISTS (SELECT 1 FROM {$wpdb->users} u WHERE u.ID = CAST(SUBSTRING({$alias}.board_name,6) AS UNSIGNED) AND (u.ID = %d OR EXISTS (SELECT 1 FROM {$this->prefix}inbox_delegates d WHERE d.owner_user_id = u.ID AND d.user_id = %d AND d.role = 'triager')))))";
	}

	/**
	 * Visibility of the explicitly filtered target.
	 *
	 * @param string $type Target type.
	 * @param int    $id Target ID.
	 * @param int    $actor Actor.
	 * @param array  $boards Readable boards.
	 * @param array  $args Bound arguments.
	 * @return string Predicate.
	 */
	private function target_visible( string $type, int $id, int $actor, array $boards, array &$args ): string {
		$args[] = $id;
		if ( 'project' === $type ) {
			$visible = $this->project_visible( 'fp', $boards, $args );
			return "EXISTS (SELECT 1 FROM {$this->prefix}projects fp WHERE fp.id = %d AND {$visible})";
		}
		if ( 'task' === $type ) {
			$visible = $this->task_visible( 'ft', $actor, $boards, $args );
			return "EXISTS (SELECT 1 FROM {$this->prefix}tasks ft WHERE ft.id = %d AND {$visible})";
		}
		$visible = $this->audience( 'fn', $actor, $boards, 'visible', $args );
		return "EXISTS (SELECT 1 FROM {$this->prefix}notes fn WHERE fn.id = %d AND fn.trashed_at IS NULL AND {$visible})";
	}
}
