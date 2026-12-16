<?php
/**
 * Shared SQL selection for personal work lists and aggregates.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Persistence;

/** SQL fragments use fixed aliases; all caller values remain bound parameters. */
final class WorkLogQueryScope {
	/**
	 * Validated selection.
	 *
	 * @var array Validated selection.
	 */
	private $filters;
	/**
	 * Entry predicate.
	 *
	 * @var string Entry predicate.
	 */
	private $where;
	/**
	 * Entry predicate parameters.
	 *
	 * @var array Entry predicate parameters.
	 */
	private $params;

	/**
	 * Construct the common entry predicate, including same-allocation matching.
	 *
	 * @param int    $user_id Owner ID.
	 * @param string $start_date Inclusive start, or empty.
	 * @param string $end_date Inclusive end, or empty.
	 * @param array  $filters Normalized filters.
	 */
	public function __construct( $user_id, $start_date = '', $end_date = '', array $filters = array() ) {
		global $wpdb;
		$this->filters = $filters;
		$this->where   = 'entry.user_id = %d AND entry.deleted_at IS NULL';
		$this->params  = array( (int) $user_id );
		foreach ( array(
			'>=' => $start_date,
			'<=' => $end_date,
		) as $operator => $date ) {
			if ( '' !== $date ) {
				$this->where   .= " AND entry.work_date {$operator} %s";
				$this->params[] = $date;
			}
		}
		if ( isset( $filters['search'] ) ) {
			$this->where .= ' AND (entry.title LIKE %s OR entry.notes LIKE %s)';
			$search       = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
			array_push( $this->params, $search, $search );
		}
		if ( isset( $filters['activity_type'] ) ) {
			$this->where   .= ' AND entry.activity_type = %s';
			$this->params[] = $filters['activity_type'];
		}
		if ( isset( $filters['capacity'] ) ) {
			if ( 'unspecified' === $filters['capacity'] ) {
				$this->where .= " AND (entry.capacity IS NULL OR entry.capacity = '')";
			} else {
				$this->where   .= ' AND entry.capacity = %s';
				$this->params[] = $filters['capacity'];
			}
		}
		if ( isset( $filters['kind'] ) ) {
			$this->where .= 'residual' === $filters['kind'] ? " AND entry.kind = 'residual'" : " AND entry.kind <> 'residual'";
		}
		if ( isset( $filters['work_area_id'] ) ) {
			$areas          = DatabaseContext::getDbPrefix() . 'work_areas';
			$this->where   .= " AND (entry.work_area_id = %d OR entry.work_area_id IN (SELECT area.id FROM {$areas} area WHERE area.parent_id = %d))";
			$this->params[] = (int) $filters['work_area_id'];
			$this->params[] = (int) $filters['work_area_id'];
		}
		if ( $this->is_allocation_basis() ) {
			$table        = DatabaseContext::getDbPrefix() . 'work_allocations';
			$allocation   = $this->allocation_predicate();
			$this->where .= " AND EXISTS (SELECT 1 FROM {$table} allocation WHERE allocation.work_entry_id = entry.id AND {$allocation['where']})";
			$this->params = array_merge( $this->params, $allocation['params'] );
		}
	}

	/**
	 * SQL predicate and its parameters.
	 *
	 * @return array SQL predicate and its parameters.
	 */
	public function entry_predicate() {
		return array(
			'where'  => $this->where,
			'params' => $this->params,
		);
	}

	/**
	 * Same-row allocation predicate and its parameters.
	 *
	 * @return array Same-row allocation predicate and its parameters.
	 */
	public function allocation_predicate() {
		$where  = array( '1 = 1' );
		$params = array();
		if ( isset( $this->filters['board_name'] ) ) {
			$where[]  = 'allocation.board_name_snapshot = %s';
			$params[] = $this->filters['board_name'];
		}
		if ( isset( $this->filters['category_id'] ) ) {
			$where[]  = 'allocation.category_id_snapshot = %d';
			$params[] = $this->filters['category_id'];
		}
		if ( isset( $this->filters['project_id'] ) ) {
			$where[]  = 'allocation.project_id_snapshot = %d';
			$params[] = $this->filters['project_id'];
		}
		return array(
			'where'  => implode( ' AND ', $where ),
			'params' => $params,
		);
	}

	/**
	 * Whether reporting counts selected allocation slices.
	 *
	 * @return bool Whether reporting counts selected allocation slices.
	 */
	public function is_allocation_basis() {
		return isset( $this->filters['board_name'] ) || isset( $this->filters['category_id'] ) || isset( $this->filters['project_id'] );
	}

	/**
	 * Reported duration SQL expression and its parameters.
	 *
	 * @return array Reported duration SQL expression and its parameters.
	 */
	public function duration_expression() {
		if ( ! $this->is_allocation_basis() ) {
			return array(
				'sql'    => 'entry.duration_seconds',
				'params' => array(),
			);
		}
		$table     = DatabaseContext::getDbPrefix() . 'work_allocations';
		$predicate = $this->allocation_predicate();
		return array(
			'sql'    => "(SELECT COALESCE(SUM(allocation.seconds), 0) FROM {$table} allocation WHERE allocation.work_entry_id = entry.id AND {$predicate['where']})",
			'params' => $predicate['params'],
		);
	}

	/**
	 * Safe entry ordering with a stable ID tie-breaker.
	 *
	 * @return string Safe entry ordering with a stable ID tie-breaker.
	 */
	public function entry_order() {
		$columns = array(
			'work_date'        => 'entry.work_date',
			'duration_seconds' => 'reported_seconds',
			'title'            => 'entry.title',
			'activity_type'    => 'entry.activity_type',
		);
		$column  = $columns[ $this->filters['sort_by'] ?? 'work_date' ];
		$order   = 'asc' === ( $this->filters['order'] ?? 'desc' ) ? 'ASC' : 'DESC';
		return "{$column} {$order}, entry.id {$order}";
	}
}
