<?php
/**
 * Persistent site-wide work-purpose vocabulary. Categories are independent of
 * board-local task categories and are never hard-deleted from historical logs.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Persistence;

/** Database adapter for the site-wide taxonomy. */
final class WorkAreaRepository {
	/**
	 * Return the plugin-owned taxonomy table name.
	 *
	 * @return string Validated custom WordPress table name.
	 */
	private function table() {
		return DatabaseContext::getDbPrefix() . 'work_areas';
	}

	/**
	 * List current and archived taxonomy terms.
	 *
	 * @return array All terms, including inactive terms.
	 */
	public function all() {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Queries target only the fixed plugin-owned table.
		$rows = $wpdb->get_results( "SELECT id, name, parent_id, is_active FROM {$table} ORDER BY parent_id ASC, name ASC, id ASC" );
		foreach ( $rows as $row ) {
			$row->id        = (int) $row->id;
			$row->parent_id = $row->parent_id ? (int) $row->parent_id : null;
			$row->is_active = (bool) $row->is_active;
		}
		return $rows;
	}

	/**
	 * Fetch one work area by stable identifier.
	 *
	 * @param int $id Term ID.
	 * @return object|null Term.
	 */
	public function find( $id ) {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Queries target only the fixed plugin-owned table.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, name, parent_id, is_active FROM {$table} WHERE id = %d", (int) $id ) );
		if ( $row ) {
			$row->id        = (int) $row->id;
			$row->parent_id = $row->parent_id ? (int) $row->parent_id : null;
			$row->is_active = (bool) $row->is_active;
		}
		return $row;
	}

	/**
	 * Check whether a sibling with this name exists.
	 *
	 * @param string $name Term name.
	 * @param int    $parent_id Parent ID.
	 * @param int    $except_id Excluded term.
	 * @return bool Whether a sibling name exists.
	 */
	public function name_exists( $name, $parent_id = 0, $except_id = 0 ) {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Queries target only the fixed plugin-owned table.
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Trusted plugin-owned table, all values bound.
				"SELECT COUNT(*) FROM {$table} WHERE name = %s AND COALESCE(parent_id, 0) = %d AND id <> %d",
				$name,
				(int) $parent_id,
				(int) $except_id
			)
		);
	}

	/**
	 * Check whether any subareas belong to this area.
	 *
	 * @param int $id Parent ID.
	 * @return bool Whether any subareas exist.
	 */
	public function has_children( $id ) {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Queries target only the fixed plugin-owned table.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE parent_id = %d", (int) $id ) );
	}

	/**
	 * Check whether any active subareas belong to this area.
	 *
	 * @param int $id Parent ID.
	 * @return bool Whether any active subareas exist.
	 */
	public function has_active_children( $id ) {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Queries target only the fixed plugin-owned table.
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE parent_id = %d AND is_active = 1", (int) $id ) );
	}

	/**
	 * Create and persist a site-wide work area.
	 *
	 * @param string $name Term name.
	 * @param int    $parent_id Parent ID.
	 * @return int Created term ID.
	 */
	public function insert( $name, $parent_id ) {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Queries target only the fixed plugin-owned table.
		$ok = $wpdb->insert(
			$this->table(),
			array(
				'name'       => $name,
				'parent_id'  => $parent_id ? $parent_id : null,
				'is_active'  => 1,
				'created_at' => $now,
				'updated_at' => $now,
			),
			array( '%s', '%d', '%d', '%s', '%s' )
		);
		return false === $ok ? 0 : (int) $wpdb->insert_id;
	}

	/**
	 * Update the persisted label and active state.
	 *
	 * @param int    $id Term ID.
	 * @param string $name Term name.
	 * @param int    $parent_id Parent ID.
	 * @param bool   $active Whether active.
	 * @return bool Successful update.
	 */
	public function update( $id, $name, $parent_id, $active ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Queries target only the fixed plugin-owned table.
		return false !== $wpdb->update(
			$this->table(),
			array(
				'name'       => $name,
				'parent_id'  => $parent_id ? $parent_id : null,
				'is_active'  => $active ? 1 : 0,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => (int) $id ),
			array( '%s', '%d', '%d', '%s' ),
			array( '%d' )
		);
	}
}
