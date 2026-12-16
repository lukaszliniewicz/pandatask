<?php
/** Disposable WordPress/MySQL work-log list and report acceptance. */

use Pandatask\Application\Work\WorkReportService;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\WorkEntryRepository;
use Pandatask\Infrastructure\Persistence\WorkLogQueryScope;
use Pandatask\Infrastructure\Persistence\WorkReportRepository;

function wr_assert( $condition, $message ) {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
}
wr_assert( '1' === getenv( 'PANDATASK_SYNTHETIC_WORK_REPORT_TEST' ) && defined( 'DB_NAME' ) && 'pandatask_test' === DB_NAME, 'Refusing non-disposable database.' );
global $wpdb;
$entries_table = DatabaseContext::getDbPrefix() . 'work_entries';
$allocations_table = DatabaseContext::getDbPrefix() . 'work_allocations';
$user_id = wp_insert_user( array( 'user_login' => 'work_report_' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
wr_assert( ! is_wp_error( $user_id ), 'Synthetic user creation failed.' );
$other_user_id = 0;
$other_owner_entry_id = 0;
$ids = array();
$allocation_ids = array();
$repository = new WorkEntryRepository();
$reports = new WorkReportRepository();
$create = static function ( $title, $seconds, $date, $type = 'development', $capacity = 'paid', $kind = 'manual', $deleted = null ) use ( &$ids, $user_id, $repository ) {
	$id = $repository->insert( array( 'user_id' => $user_id, 'title' => $title, 'notes' => 'Synthetic report fixture', 'duration_seconds' => $seconds, 'work_date' => $date, 'activity_type' => $type, 'capacity' => $capacity, 'kind' => $kind, 'deleted_at' => $deleted, 'created_by' => $user_id, 'created_at' => '2050-01-01 00:00:00', 'updated_at' => '2050-01-01 00:00:00' ) );
	wr_assert( false !== $id, 'Entry insertion failed.' );
	$ids[] = $id;
	return $id;
};
$allocate = static function ( $entry_id, $seconds, $board, $category, $task = null, $context = 'specific', $project_id = null, $project_name = null ) use ( &$allocation_ids, $wpdb, $allocations_table ) {
	wr_assert( 1 === $wpdb->insert( $allocations_table, array( 'work_entry_id' => $entry_id, 'seconds' => $seconds, 'board_name_snapshot' => $board, 'category_id_snapshot' => $category, 'category_name_snapshot' => 'Category ' . $category, 'project_id_snapshot' => $project_id, 'project_name_snapshot' => $project_name, 'task_id_snapshot' => $task, 'task_name_snapshot' => null === $task ? null : 'Task ' . $task, 'allocation_context' => $context, 'created_at' => '2050-01-01 00:00:00' ) ), 'Allocation insertion failed.' );
	$allocation_ids[] = (int) $wpdb->insert_id;
};
try {
	$split = $create( 'Split', 5400, '2050-01-02' );
	$allocate( $split, 1800, 'board_a', 101, 1, 'specific', 970001, 'Alpha project' );
	$allocate( $split, 3600, 'board_b', 202, 2, 'specific', 970002, 'Beta project' );
	$partial = $create( 'Partial', 3600, '2050-01-03', 'administration', 'volunteer' );
	$allocate( $partial, 900, 'board_a', 202, null, 'specific', 970001, 'Zulu project snapshot' );
	$create( 'Unallocated', 600, '2050-01-01', 'historical_key', null );
	$residual = $create( 'Residual', 1200, '2050-01-03', 'development', 'paid', 'residual' );
	$allocate( $residual, 1200, 'board_a', 101, 1, 'post_completion' );
	$literal = $create( 'literal 100%_done', 300, '2050-01-01', 'historical_key', '' );
	$allocate( $literal, 50, 'board_b', 202, null, 'specific', 970001, 'Beta project snapshot' );
	$allocate( $literal, 0, 'board_b', 202, null, 'specific', 0, 'No project' );
	$injection = $create( "' OR 1=1 --", 240, '2050-01-02', 'historical_key', null );
	$deleted = $create( 'Deleted', 400, '2050-01-02', 'development', 'paid', 'manual', '2050-01-04 00:00:00' );
	$allocate( $deleted, 400, 'deleted_board', 999, null, 'specific', 970003, 'Deleted project snapshot' );
	$outside = $create( 'Outside window', 800, '2049-12-31' );
	$allocate( $outside, 800, 'outside_board', 998, null, 'specific', 970004, 'Outside project snapshot' );
	$other_user_id = wp_insert_user( array( 'user_login' => 'work_report_other_' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	wr_assert( ! is_wp_error( $other_user_id ), 'Synthetic other-owner creation failed.' );
	$other_owner_entry_id = $repository->insert( array( 'user_id' => $other_user_id, 'title' => 'Other owner project', 'notes' => 'Synthetic report fixture', 'duration_seconds' => 100, 'work_date' => '2050-01-02', 'activity_type' => 'development', 'capacity' => 'paid', 'kind' => 'manual', 'deleted_at' => null, 'created_by' => $other_user_id, 'created_at' => '2050-01-01 00:00:00', 'updated_at' => '2050-01-01 00:00:00' ) );
	wr_assert( false !== $other_owner_entry_id, 'Other-owner entry insertion failed.' );
	$allocate( $other_owner_entry_id, 100, 'other_owner_board', 997, null, 'specific', 970005, 'Other owner project snapshot' );
	$start = '2050-01-01';
	$end = '2050-01-03';
	$summary = $reports->personalSummary( $user_id, $start, $end );
	wr_assert( 11340 === $summary['total_seconds'] && 7550 === $summary['allocated_seconds'] && 3790 === $summary['unallocated_seconds'], 'Unfiltered entry/partial allocation totals differ.' );
	wr_assert( 6 === $summary['entry_count'] && 3 === $summary['active_days'] && array( 900, 5640, 4800 ) === array_column( $summary['daily_breakdown'], 'duration_seconds' ), 'Inclusive dates, daily totals, or counts differ.' );
	wr_assert( 6600 === $summary['task_linked_seconds'] && 5400 === $summary['task_detailed_seconds'] && 950 === $summary['board_only_seconds'] && 1200 === $summary['post_completion_seconds'] && 1200 === $summary['residual_seconds'], 'Conditional metric totals differ.' );
	$cases = array(
		array( array( 'board_name' => 'board_a' ), 3900, 3 ),
		array( array( 'board_name' => 'board_a', 'category_id' => 101 ), 3000, 2 ),
		array( array( 'board_name' => 'board_b', 'category_id' => 101 ), 0, 0 ),
		array( array( 'category_id' => 202 ), 4550, 3 ),
		array( array( 'project_id' => 970001 ), 2750, 3 ),
		array( array( 'project_id' => 970002 ), 3600, 1 ),
		array( array( 'board_name' => 'board_a', 'project_id' => 970001 ), 2700, 2 ),
		array( array( 'board_name' => 'board_b', 'project_id' => 970001 ), 50, 1 ),
		array( array( 'board_name' => 'board_a', 'project_id' => 970002 ), 0, 0 ),
		array( array( 'category_id' => 101, 'project_id' => 970002 ), 0, 0 ),
		array( array( 'board_name' => 'board_b', 'category_id' => 202, 'project_id' => 970002 ), 3600, 1 ),
		array( array( 'activity_type' => 'administration' ), 3600, 1 ),
		array( array( 'capacity' => 'volunteer' ), 3600, 1 ),
		array( array( 'capacity' => 'unspecified' ), 1140, 3 ),
		array( array( 'kind' => 'residual' ), 1200, 1 ),
		array( array( 'kind' => 'entry' ), 10140, 5 ),
		array( array( 'search' => '%' ), 300, 1 ),
		array( array( 'search' => '_' ), 300, 1 ),
		array( array( 'search' => "' OR 1=1 --" ), 240, 1 ),
		array( array( 'board_name' => 'board_a', 'activity_type' => 'administration' ), 900, 1 ),
	);
	foreach ( $cases as [ $filters, $total, $count ] ) {
		$before = $wpdb->num_queries;
		$report = $reports->personalSummary( $user_id, $start, $end, $filters );
		wr_assert( 4 === $wpdb->num_queries - $before, 'Report query count must remain four.' );
		$list = $repository->findForUser( $user_id, $start, $end, 200, 0, $filters );
		wr_assert( $total === $report['total_seconds'] && $count === $report['entry_count'] && $count === count( $list ), 'Selection total/count differs: ' . wp_json_encode( $filters ) );
		wr_assert( $total === array_sum( array_map( static fn( $row ) => $row->reported_seconds, $list ) ), 'List selected durations disagree with report.' );
		wr_assert( $total === array_sum( array_column( $report['daily_breakdown'], 'duration_seconds' ) ) && $total === array_sum( array_column( $report['activity_breakdown'], 'duration_seconds' ) ) && $total === array_sum( array_column( $report['capacity_breakdown'], 'duration_seconds' ) ), 'Breakdowns disagree with report.' );
		wr_assert( $summary['filter_options'] === $report['filter_options'], 'Filter choices must ignore non-date selection.' );
		$shared = ( new WorkReportService( $reports ) )->sharedPersonal( $user_id, $start, $end, $filters );
		wr_assert( $total === $shared['total_seconds'] && ! array_key_exists( 'unresolved', $shared ) && ! array_key_exists( 'unresolved_occurrences', $shared ), 'Shared numeric report or privacy differs.' );
	}
	$list = $repository->findForUser( $user_id, $start, $end, 200, 0, array( 'board_name' => 'board_a', 'category_id' => 101, 'project_id' => 970001, 'order' => 'asc' ) );
	wr_assert( $split === (int) $list[0]->id && 5400 === (int) $list[0]->duration_seconds && 1800 === $list[0]->reported_seconds && 2 === count( $list[0]->allocations ), 'List must retain full entry duration and every allocation.' );
	$duration_order = $repository->findForUser( $user_id, $start, $end, 200, 0, array( 'board_name' => 'board_a', 'sort_by' => 'duration_seconds', 'order' => 'desc' ) );
	wr_assert( array( $split, $residual, $partial ) === array_map( static fn( $row ) => (int) $row->id, $duration_order ), 'Allocation duration sorting must use slices: 1800, 1200, 900 rather than full entry durations: 5400, 1200, 3600.' );
	wr_assert( 'allocation' === $reports->personalSummary( $user_id, $start, $end, array( 'board_name' => 'board_a' ) )['duration_basis'] && 'allocation' === $reports->personalSummary( $user_id, $start, $end, array( 'project_id' => 970001 ) )['duration_basis'] && 'entry' === $summary['duration_basis'], 'Duration metadata differs.' );
	wr_assert( array( 'board_a', 'board_b' ) === array_column( $summary['filter_options']['boards'], 'id' ) && array( 101, 202 ) === array_column( $summary['filter_options']['categories'], 'id' ), 'Deleted/outside snapshots leaked into filter choices.' );
	wr_assert( array( 'board_a' ) === $summary['filter_options']['categories'][0]['board_names'] && array( 'board_a', 'board_b' ) === $summary['filter_options']['categories'][1]['board_names'], 'Category choices must retain every recorded board for unambiguous labels.' );
	wr_assert( array( 970001, 970002 ) === array_column( $summary['filter_options']['projects'], 'id' ) && array( 'Alpha project', 'Beta project' ) === array_column( $summary['filter_options']['projects'], 'name' ), 'Project choices must deduplicate snapshot names and exclude deleted, outside-date, other-owner, and non-positive IDs.' );
	wr_assert( array( 'board_a', 'board_b' ) === $summary['filter_options']['projects'][0]['board_names'] && array( 'board_b' ) === $summary['filter_options']['projects'][1]['board_names'], 'Project choices must deduplicate and retain recorded board names.' );
	foreach ( array( 'work_date', 'duration_seconds', 'title', 'activity_type' ) as $sort ) {
		foreach ( array( 'asc', 'desc' ) as $order ) {
			$filters = array( 'sort_by' => $sort, 'order' => $order );
			$all = $repository->findForUser( $user_id, $start, $end, 200, 0, $filters );
			$paged = array_merge( $repository->findForUser( $user_id, $start, $end, 2, 0, $filters ), $repository->findForUser( $user_id, $start, $end, 2, 2, $filters ), $repository->findForUser( $user_id, $start, $end, 2, 4, $filters ) );
			wr_assert( array_column( $all, 'id' ) === array_column( $paged, 'id' ) && 6 === count( array_unique( array_column( $paged, 'id' ) ) ), 'Stable pagination differs for ' . $sort . ' ' . $order );
		}
	}
	for ( $i = 0; $i < 1000; ++$i ) {
		$id = $create( 'Representative ' . $i, 100, '2051-04-01' );
		$allocate( $id, 40, 'representative_board', 101, 1, 'specific', 970006, 'Representative project' );
	}
	$before = $wpdb->num_queries;
	$large_filters = array( 'board_name' => 'representative_board', 'project_id' => 970006 );
	$large = $reports->personalSummary( $user_id, '2051-04-01', '2051-04-01', $large_filters );
	wr_assert( 4 === $wpdb->num_queries - $before && 40000 === $large['total_seconds'] && 1000 === $large['entry_count'] && 'allocation' === $large['duration_basis'], 'Representative project/board report must stay bounded and preserve slices.' );
	$before = $wpdb->num_queries;
	$large_list = $repository->findForUser( $user_id, '2051-04-01', '2051-04-01', 100, 0, $large_filters );
	wr_assert( 2 === $wpdb->num_queries - $before, 'Page allocations must use one bulk query.' );
	wr_assert( 100 === count( $large_list ), 'Representative project/board page must retain its requested page size.' );
	$scope = new WorkLogQueryScope( $user_id, '2051-04-01', '2051-04-01', $large_filters );
	$predicate = $scope->entry_predicate();
	$plan = $wpdb->get_results( $wpdb->prepare( "EXPLAIN SELECT entry.id FROM {$entries_table} entry WHERE {$predicate['where']} ORDER BY entry.work_date DESC, entry.id DESC LIMIT 100", ...$predicate['params'] ), ARRAY_A );
	wr_assert( ! empty( $plan ), 'EXPLAIN returned no plan.' );
	$entry_plan = array_values( array_filter( $plan, static fn( $row ) => 'entry' === $row['table'] ) );
	wr_assert( ! empty( $entry_plan ) && str_contains( (string) $entry_plan[0]['possible_keys'], 'user_date' ), 'User/date index is absent from candidate plan.' );

	// Real-MySQL acceptance of the optional independent purpose dimension.
	// The existing four-query accounting contract above remains unchanged when
	// the feature is off, including for residual and taskless work.
	$previous_feature_settings = get_option( 'pandatask_feature_settings', array() );
	$area_ids = array();
	update_option( 'pandatask_feature_settings', array_merge( (array) $previous_feature_settings, array(
		'work_areas_enabled' => 1,
		'work_area_label' => 'Programme',
	) ) );
	try {
		$area_service = new \Pandatask\Application\Work\WorkAreaService();
		$root = $area_service->create( 'Synthetic programme' );
		wr_assert( ! is_wp_error( $root ), 'Cannot create a purpose area.' );
		$area_ids[] = $root->id;
		$child = $area_service->create( 'Synthetic sessions', $root->id );
		wr_assert( ! is_wp_error( $child ), 'Cannot create a child purpose area.' );
		$area_ids[] = $child->id;
		wr_assert( 1 === $wpdb->update( $entries_table, array( 'work_area_id' => $child->id ), array( 'id' => $split ), array( '%d' ), array( '%d' ) ), 'Cannot classify a split entry.' );
		wr_assert( 1 === $wpdb->update( $entries_table, array( 'work_area_id' => $root->id ), array( 'id' => $residual ), array( '%d' ), array( '%d' ) ), 'Cannot classify residual time.' );
		$by_date = $reports->personalSummary( $user_id, '2050-01-02', '2050-01-02' );
		wr_assert( 5640 === $by_date['total_seconds'] && 'Programme' === $by_date['work_area_label'], 'Work area opt-in changed total or label.' );
		wr_assert( 5640 === array_sum( array_column( $by_date['work_area_breakdown'], 'duration_seconds' ) ), 'Parent purposes do not reconcile to unfiltered total.' );
		wr_assert( 5640 === array_sum( array_column( $by_date['work_subarea_breakdown'], 'duration_seconds' ) ), 'Detailed purposes do not reconcile to unfiltered total.' );
		wr_assert( 5400 === $reports->personalSummary( $user_id, '2050-01-02', '2050-01-02', array( 'work_area_id' => $root->id ) )['total_seconds'], 'Parent filter failed to include its child.' );
		wr_assert( 5400 === $reports->personalSummary( $user_id, '2050-01-02', '2050-01-02', array( 'work_area_id' => $child->id ) )['total_seconds'], 'Child filter selected incorrect work.' );
		$by_board = $reports->personalSummary( $user_id, '2050-01-02', '2050-01-02', array( 'board_name' => 'board_a' ) );
		wr_assert( 1800 === $by_board['total_seconds'] && 1800 === array_sum( array_column( $by_board['work_area_breakdown'], 'duration_seconds' ) ), 'Purpose breakdown must use allocation slices under board filtering.' );
		$by_residual = $reports->personalSummary( $user_id, '2050-01-03', '2050-01-03', array( 'work_area_id' => $root->id ) );
		wr_assert( 1200 === $by_residual['total_seconds'], 'Directly classified residual time was lost.' );
		$shared_purpose = ( new WorkReportService( $reports ) )->sharedPersonal( $user_id, '2050-01-02', '2050-01-02' );
		wr_assert( isset( $shared_purpose['work_area_breakdown'] ) && $shared_purpose['total_seconds'] === $by_date['total_seconds'], 'Shared purpose report diverged from personal report.' );
	} finally {
		update_option( 'pandatask_feature_settings', $previous_feature_settings );
		foreach ( array_reverse( $area_ids ) as $area_id ) {
			$wpdb->delete( DatabaseContext::getDbPrefix() . 'work_areas', array( 'id' => $area_id ), array( '%d' ) );
		}
	}

	echo 'Work report integration passed; report=4 queries, page=2 queries, 1000 rows; EXPLAIN=' . wp_json_encode( $plan ) . "\n";
} finally {
	foreach ( $allocation_ids as $id ) { $wpdb->delete( $allocations_table, array( 'id' => $id ), array( '%d' ) ); }
	foreach ( $ids as $id ) { $wpdb->delete( $entries_table, array( 'id' => $id, 'user_id' => $user_id ), array( '%d', '%d' ) ); }
	if ( ! function_exists( 'wp_delete_user' ) ) { require_once ABSPATH . 'wp-admin/includes/user.php'; }
	if ( $other_owner_entry_id ) { $wpdb->delete( $entries_table, array( 'id' => $other_owner_entry_id, 'user_id' => $other_user_id ), array( '%d', '%d' ) ); }
	if ( $other_user_id ) { wp_delete_user( $other_user_id ); }
	wp_delete_user( $user_id );
}
