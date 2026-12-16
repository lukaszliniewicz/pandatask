<?php
/**
 * SQL aggregates for personal and consented shared work reports.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Persistence;

use Pandatask\Application\Settings\FeatureSettings;
use Pandatask\Application\Work\WorkAreaService;

/** Aggregate the same selection used by the work-entry list in four queries. */
final class PersonalWorkReportRepository {
	/**
	 * Return personal aggregate fields without hydrating entries.
	 *
	 * @param int    $user_id Owner ID.
	 * @param string $start_date Inclusive start date.
	 * @param string $end_date Inclusive end date.
	 * @param array  $filters Normalized selection.
	 * @return array Summary fields.
	 */
	public function summary( $user_id, $start_date, $end_date, array $filters = array() ) {
		$entries     = DatabaseContext::getDbPrefix() . 'work_entries';
		$allocations = DatabaseContext::getDbPrefix() . 'work_allocations';
		$scope       = new WorkLogQueryScope( $user_id, $start_date, $end_date, $filters );
		$entry       = $scope->entry_predicate();
		$allocation  = $scope->allocation_predicate();
		$duration    = $scope->duration_expression();
		$groups      = $this->query(
			"SELECT entry.work_date, entry.activity_type, entry.kind, entry.capacity,
			 COUNT(*) AS entry_count, SUM({$duration['sql']}) AS duration_seconds
			 FROM {$entries} entry WHERE {$entry['where']}
			 GROUP BY entry.work_date, entry.activity_type, entry.kind, entry.capacity",
			array_merge( $duration['params'], $entry['params'] )
		);
		$join        = "FROM {$allocations} allocation INNER JOIN {$entries} entry ON entry.id = allocation.work_entry_id WHERE {$entry['where']} AND {$allocation['where']}";
		$params      = array_merge( $entry['params'], $allocation['params'] );
		$metrics     = $this->query(
			"SELECT COALESCE(SUM(allocation.seconds), 0) AS allocated_seconds,
			 COALESCE(SUM(CASE WHEN allocation.task_id_snapshot IS NOT NULL THEN allocation.seconds ELSE 0 END), 0) AS task_linked_seconds,
			 COALESCE(SUM(CASE WHEN allocation.task_id_snapshot IS NULL AND allocation.board_name_snapshot IS NOT NULL AND allocation.board_name_snapshot <> '' THEN allocation.seconds ELSE 0 END), 0) AS board_only_seconds,
			 COALESCE(SUM(CASE WHEN allocation.allocation_context = 'post_completion' THEN allocation.seconds ELSE 0 END), 0) AS post_completion_seconds {$join}",
			$params
		);
		$summary     = $this->entry_aggregates( $groups, $filters );
		foreach ( array( 'allocated_seconds', 'task_linked_seconds', 'board_only_seconds', 'post_completion_seconds' ) as $field ) {
			$summary[ $field ] = (int) ( $metrics[0]->{$field} ?? 0 );
		}
		$summary['task_detailed_seconds'] = max( 0, $summary['task_linked_seconds'] - $summary['residual_seconds'] );
		$summary['unallocated_seconds']   = max( 0, $summary['total_seconds'] - $summary['allocated_seconds'] );
		$parts                            = array();
		$breakdown_params                 = array();
		foreach ( array( 'task', 'board', 'project', 'category' ) as $dimension ) {
			$id                                   = 'board' === $dimension ? 'allocation.board_name_snapshot' : "allocation.{$dimension}_id_snapshot";
			$name                                 = 'board' === $dimension ? $id : "allocation.{$dimension}_name_snapshot";
			$parts[]                              = "SELECT '{$dimension}' AS dimension, {$id} AS id, {$name} AS name, SUM(allocation.seconds) AS duration_seconds {$join} AND {$id} IS NOT NULL AND {$id} <> '' GROUP BY {$id}, {$name}";
			$breakdown_params                     = array_merge( $breakdown_params, $params );
			$summary[ $dimension . '_breakdown' ] = array();
		}
		foreach ( $this->query( implode( ' UNION ALL ', $parts ), $breakdown_params ) as $row ) {
			$dimension = $row->dimension;
			unset( $row->dimension );
			$row->id                                = 'board' === $dimension ? (string) $row->id : (int) $row->id;
			$row->duration_seconds                  = (int) $row->duration_seconds;
			$summary[ $dimension . '_breakdown' ][] = $row;
		}
		foreach ( array( 'task', 'board', 'project', 'category' ) as $dimension ) {
			$this->sort_breakdown( $summary[ $dimension . '_breakdown' ], $filters );
		}
		if ( ( new FeatureSettings() )->workAreasEnabled() ) {
			$this->add_work_area_breakdown( $summary, $scope, $entry, $duration, $entries, $filters );
		}
		$summary['filters']        = $filters;
		$summary['duration_basis'] = $scope->is_allocation_basis() ? 'allocation' : 'entry';
		$summary['filter_options'] = $this->filter_options( $user_id, $start_date, $end_date );
		if ( ( new FeatureSettings() )->workAreasEnabled() ) {
			$summary['filter_options']['work_areas'] = ( new WorkAreaService() )->all();
		}
		return $summary;
	}

	/**
	 * Each entry has at most one purpose classification. The top-level summary
	 * rolls children into parents and includes unclassified time, preserving
	 * the exact selected-total reconciliation even for residual and taskless
	 * work. Project/board filters still use their allocation time slice.
	 *
	 * @param array             $summary Mutable report summary.
	 * @param WorkLogQueryScope $scope Selection scope.
	 * @param array             $entry Entry query clauses.
	 * @param array             $duration Duration expression.
	 * @param string            $entries Work entry table.
	 * @param array             $filters Selection filters.
	 * @return void
	 */
	private function add_work_area_breakdown( array &$summary, $scope, array $entry, array $duration, $entries, array $filters ) {
		$areas         = DatabaseContext::getDbPrefix() . 'work_areas';
		$rows          = $this->query(
			"SELECT entry.work_area_id AS id, area.name AS name, area.parent_id AS parent_id,
                parent.name AS parent_name, SUM({$duration['sql']}) AS duration_seconds
             FROM {$entries} entry
             LEFT JOIN {$areas} area ON area.id = entry.work_area_id
             LEFT JOIN {$areas} parent ON parent.id = area.parent_id
             WHERE {$entry['where']}
             GROUP BY entry.work_area_id, area.name, area.parent_id, parent.name",
			array_merge( $duration['params'], $entry['params'] )
		);
		$parent_totals = array();
		$detail_totals = array();
		foreach ( $rows as $row ) {
			$seconds     = (int) $row->duration_seconds;
			$id          = $row->id ? (int) $row->id : 0;
			$parent_id   = $row->parent_id ? (int) $row->parent_id : 0;
			$root_id     = $parent_id ? $parent_id : $id;
			$root_name   = $parent_id ? (string) $row->parent_name : ( $id ? (string) $row->name : __( 'Unclassified', 'pandatask' ) );
			$detail_name = $id ? (string) $row->name : __( 'Unclassified', 'pandatask' );
			if ( ! isset( $parent_totals[ $root_id ] ) ) {
				$parent_totals[ $root_id ] = (object) array(
					'id'               => $root_id,
					'name'             => $root_name,
					'duration_seconds' => 0,
				);
			}
			$parent_totals[ $root_id ]->duration_seconds += $seconds;
			$detail_totals[]                              = (object) array(
				'id'               => $id,
				'parent_id'        => $parent_id ? $parent_id : null,
				'name'             => $detail_name,
				'duration_seconds' => $seconds,
			);
		}
		$summary['work_area_breakdown']    = array_values( $parent_totals );
		$summary['work_subarea_breakdown'] = $detail_totals;
		$summary['work_area_label']        = ( new FeatureSettings() )->workAreaLabel();
		$this->sort_breakdown( $summary['work_area_breakdown'], $filters );
		$this->sort_breakdown( $summary['work_subarea_breakdown'], $filters );
	}

	/**
	 * Reduce grouped SQL rows into existing and daily breakdown fields.
	 *
	 * @param array $groups Grouped SQL rows, never hydrated entries.
	 * @param array $filters Normalized ordering.
	 * @return array Entry-based aggregates.
	 */
	private function entry_aggregates( array $groups, array $filters ) {
		$total    = 0;
		$count    = 0;
		$residual = 0;
		$activity = array();
		$capacity = array();
		$daily    = array();
		foreach ( $groups as $row ) {
			$seconds      = (int) $row->duration_seconds;
			$entries      = (int) $row->entry_count;
			$total       += $seconds;
			$count       += $entries;
			$residual    += 'residual' === $row->kind ? $seconds : 0;
			$activity_key = wp_json_encode( array( $row->activity_type, $row->kind, $row->capacity ) );
			$capacity_key = wp_json_encode( array( $row->capacity, $row->kind ) );
			if ( ! isset( $activity[ $activity_key ] ) ) {
				$activity[ $activity_key ] = (object) array(
					'activity_type'    => $row->activity_type,
					'kind'             => $row->kind,
					'capacity'         => $row->capacity,
					'entry_count'      => 0,
					'duration_seconds' => 0,
				);
			}
			if ( ! isset( $capacity[ $capacity_key ] ) ) {
				$capacity[ $capacity_key ] = (object) array(
					'name'             => $row->capacity,
					'kind'             => $row->kind,
					'duration_seconds' => 0,
				);
			}
			if ( ! isset( $daily[ $row->work_date ] ) ) {
				$daily[ $row->work_date ] = array(
					'work_date'        => $row->work_date,
					'duration_seconds' => 0,
					'entry_count'      => 0,
				);
			}
			$activity[ $activity_key ]->duration_seconds  += $seconds;
			$activity[ $activity_key ]->entry_count       += $entries;
			$capacity[ $capacity_key ]->duration_seconds  += $seconds;
			$daily[ $row->work_date ]['duration_seconds'] += $seconds;
			$daily[ $row->work_date ]['entry_count']      += $entries;
		}
		$activity = array_values( $activity );
		$capacity = array_values( $capacity );
		$this->sort_breakdown( $activity, $filters );
		$this->sort_breakdown( $capacity, $filters );
		ksort( $daily );
		return array(
			'total_seconds'      => $total,
			'entry_count'        => $count,
			'active_days'        => count( $daily ),
			'residual_seconds'   => $residual,
			'breakdown'          => $activity,
			'activity_breakdown' => $activity,
			'capacity_breakdown' => $capacity,
			'daily_breakdown'    => array_values( $daily ),
		);
	}

	/**
	 * Fetch date-window snapshot choices independently of other filters.
	 *
	 * @param int    $user_id Owner ID.
	 * @param string $start_date Inclusive start.
	 * @param string $end_date Inclusive end.
	 * @return array Recorded board/category/project choices.
	 */
	private function filter_options( $user_id, $start_date, $end_date ) {
		$entries     = DatabaseContext::getDbPrefix() . 'work_entries';
		$allocations = DatabaseContext::getDbPrefix() . 'work_allocations';
		$scope       = new WorkLogQueryScope( $user_id, $start_date, $end_date );
		$entry       = $scope->entry_predicate();
		$join        = "FROM {$allocations} allocation INNER JOIN {$entries} entry ON entry.id = allocation.work_entry_id WHERE {$entry['where']}";
		$rows        = $this->query(
			"SELECT 'boards' AS dimension, allocation.board_name_snapshot AS id, allocation.board_name_snapshot AS name, allocation.board_name_snapshot AS board_name {$join}
			 AND allocation.board_name_snapshot IS NOT NULL AND allocation.board_name_snapshot <> '' GROUP BY allocation.board_name_snapshot
			 UNION ALL SELECT 'categories' AS dimension, allocation.category_id_snapshot AS id, MIN(allocation.category_name_snapshot) AS name, allocation.board_name_snapshot AS board_name {$join}
			 AND allocation.category_id_snapshot > 0 GROUP BY allocation.category_id_snapshot, allocation.board_name_snapshot
			 UNION ALL SELECT 'projects' AS dimension, allocation.project_id_snapshot AS id, MIN(CAST(allocation.project_name_snapshot AS BINARY)) AS name, allocation.board_name_snapshot AS board_name {$join}
			 AND allocation.project_id_snapshot > 0 GROUP BY allocation.project_id_snapshot, allocation.board_name_snapshot ORDER BY name ASC, id ASC, board_name ASC",
			array_merge( $entry['params'], $entry['params'], $entry['params'] )
		);
		$options     = array(
			'boards'     => array(),
			'categories' => array(),
			'projects'   => array(),
		);
		$categories  = array();
		$projects    = array();
		foreach ( $rows as $row ) {
			if ( 'boards' === $row->dimension ) {
				$options['boards'][] = array(
					'id'   => (string) $row->id,
					'name' => (string) $row->name,
				);
				continue;
			}
			if ( 'projects' === $row->dimension ) {
				$id   = (int) $row->id;
				$name = (string) $row->name;
				if ( ! isset( $projects[ $id ] ) ) {
					$projects[ $id ] = array(
						'id'          => $id,
						'name'        => $name,
						'board_names' => array(),
					);
				} elseif ( strcmp( $name, $projects[ $id ]['name'] ) < 0 ) {
					$projects[ $id ]['name'] = $name;
				}
				if ( null !== $row->board_name && '' !== $row->board_name ) {
					$board_name = (string) $row->board_name;
					if ( ! in_array( $board_name, $projects[ $id ]['board_names'], true ) ) {
						$projects[ $id ]['board_names'][] = $board_name;
					}
				}
				continue;
			}
			$id = (int) $row->id;
			if ( ! isset( $categories[ $id ] ) ) {
				$categories[ $id ] = array(
					'id'          => $id,
					'name'        => (string) $row->name,
					'board_names' => array(),
				);
			}
			if ( null !== $row->board_name && '' !== $row->board_name ) {
				$categories[ $id ]['board_names'][] = (string) $row->board_name;
			}
		}
		$options['categories'] = array_values( $categories );
		$project_options       = array_values( $projects );
		foreach ( $project_options as &$project ) {
			sort( $project['board_names'], SORT_STRING );
		}
		unset( $project );
		usort(
			$project_options,
			static function ( $left, $right ) {
				$comparison = strcmp( $left['name'], $right['name'] );
				return 0 !== $comparison ? $comparison : ( $left['id'] <=> $right['id'] );
			}
		);
		$options['projects'] = $project_options;
		return $options;
	}

	/**
	 * Apply deterministic ordering to aggregate rows.
	 *
	 * @param array $rows Aggregate rows, updated in place.
	 * @param array $filters Normalized ordering.
	 * @return void
	 */
	private function sort_breakdown( array &$rows, array $filters ) {
		$name_sort = 'name' === ( $filters['breakdown_sort_by'] ?? 'duration_seconds' );
		$direction = 'asc' === ( $filters['breakdown_order'] ?? 'desc' ) ? 1 : -1;
		usort(
			$rows,
			static function ( $left, $right ) use ( $name_sort, $direction ) {
				$left_name  = (string) ( $left->name ?? $left->activity_type ?? '' );
				$right_name = (string) ( $right->name ?? $right->activity_type ?? '' );
				$comparison = $name_sort ? strcasecmp( $left_name, $right_name ) : $left->duration_seconds <=> $right->duration_seconds;
				$tie        = strcmp( wp_json_encode( array( $left_name, $left->id ?? null, $left->kind ?? null, $left->capacity ?? null ) ), wp_json_encode( array( $right_name, $right->id ?? null, $right->kind ?? null, $right->capacity ?? null ) ) );
				return 0 !== $comparison ? $comparison * $direction : $tie;
			}
		);
	}

	/**
	 * Execute a fresh aggregate over mutable custom work tables.
	 *
	 * @param string $sql SQL built only from fixed identifiers and scope fragments.
	 * @param array  $params Every external value, in placeholder order.
	 * @return array Database row objects.
	 */
	private function query( $sql, array $params ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- SQL is assembled from fixed identifiers; all external values are bound by prepare.
		$prepared = $wpdb->prepare( $sql, ...$params );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared custom-table aggregates must reflect current edits and consented report selections.
		return $wpdb->get_results( $prepared );
	}
}
