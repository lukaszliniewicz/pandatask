<?php
/** Dependency-free work-log selection and SQL-scope regression checks. */

function __( $text, $domain = null ) { return $text; }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
class WP_Error {
	public function __construct( public $code, public $message, public $data ) {}
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
$wpdb = new class {
	public $prefix = 'wp_';
	public function esc_like( $value ) { return addcslashes( $value, '_%\\' ); }
};
require_once dirname( __DIR__ ) . '/src/Application/Work/WorkLogFilters.php';
require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/DatabaseContext.php';
require_once dirname( __DIR__ ) . '/src/Infrastructure/Persistence/WorkLogQueryScope.php';
use Pandatask\Application\Work\WorkLogFilters;
use Pandatask\Infrastructure\Persistence\WorkLogQueryScope;
function query_assert( $condition, $message ) {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
}
query_assert( array() === WorkLogFilters::normalize( array( 'search' => ' ', 'activity_type' => null, 'capacity' => '' ) ), 'Empty fields must be ignored.' );
$valid = array( 'search' => '100%_literal', 'activity_type' => 'historical_custom-key', 'capacity' => 'unspecified', 'kind' => 'entry', 'board_name' => ' board_a ', 'category_id' => '42', 'project_id' => '501', 'sort_by' => 'title', 'order' => 'asc', 'breakdown_sort_by' => 'name', 'breakdown_order' => 'asc' );
$normalized = WorkLogFilters::normalize( $valid );
query_assert( ! is_wp_error( $normalized ) && 42 === $normalized['category_id'] && 501 === $normalized['project_id'] && 'board_a' === $normalized['board_name'], 'Valid selection normalization differs.' );
foreach ( array(
	'search' => array( true, 123, array(), str_repeat( 'x', 201 ) ),
	'activity_type' => array( 'BAD', 'has space', str_repeat( 'x', 33 ), false ),
	'capacity' => array( 'maybe', 'PAID', array() ),
	'kind' => array( 'manual', false ),
	'board_name' => array( str_repeat( 'x', 192 ), 7, array() ),
	'category_id' => array( 0, -1, 1.5, true, false, '1.5', '01', '999999999999999999999999' ),
	'project_id' => array( 0, -1, 1.5, true, false, '1.5', '01', '999999999999999999999999', '1 OR 1=1', '1; DROP TABLE work_entries', array( 'id' => 501 ) ),
	'sort_by' => array( 'title DESC; DROP TABLE users', 'id' ),
	'order' => array( 'ASC', 'other' ),
	'breakdown_sort_by' => array( 'id' ),
	'breakdown_order' => array( 'other' ),
) as $field => $values ) {
	foreach ( $values as $value ) {
		$error = WorkLogFilters::normalize( array( $field => $value ) );
		query_assert( is_wp_error( $error ) && 400 === $error->get_error_data()['status'], 'Invalid ' . $field . ' must return 400.' );
	}
}
query_assert( ! is_wp_error( WorkLogFilters::normalize( array( 'search' => str_repeat( 'ą', 200 ) ) ) ), 'Search length counts characters.' );
$scope = new WorkLogQueryScope( 9, '2050-01-01', '2050-01-31', $normalized );
$predicate = $scope->entry_predicate();
query_assert( str_contains( $predicate['where'], 'EXISTS' ) && ! str_contains( $predicate['where'], 'board_a' ), 'Allocation values must be bound.' );
query_assert( array( 9, '2050-01-01', '2050-01-31', '%100\\%\\_literal%', '%100\\%\\_literal%', 'historical_custom-key', 'board_a', 42, 501 ) === $predicate['params'], 'Entry parameter order or literal search escaping differs.' );
query_assert( str_contains( $predicate['where'], "entry.capacity IS NULL OR entry.capacity = ''" ) && str_contains( $predicate['where'], "entry.kind <> 'residual'" ), 'Entry predicates differ.' );
$allocation = $scope->allocation_predicate();
query_assert( str_contains( $allocation['where'], 'allocation.board_name_snapshot = %s AND allocation.category_id_snapshot = %d AND allocation.project_id_snapshot = %d' ), 'Board/category/project must match the same allocation.' );
query_assert( 'entry.title ASC, entry.id ASC' === $scope->entry_order(), 'Stable entry order differs.' );
query_assert( array( 'board_a', 42, 501 ) === $scope->duration_expression()['params'] && $scope->is_allocation_basis(), 'Allocation duration parameters differ.' );
$project_scope = new WorkLogQueryScope( 9, '', '', array( 'project_id' => 501 ) );
$project_predicate = $project_scope->entry_predicate();
query_assert( str_contains( $project_predicate['where'], 'EXISTS' ) && array( 9, 501 ) === $project_predicate['params'], 'Project-only selection must use the allocation predicate.' );
$project_duration = $project_scope->duration_expression();
query_assert( $project_scope->is_allocation_basis() && str_contains( $project_duration['sql'], 'allocation.project_id_snapshot = %d' ) && array( 501 ) === $project_duration['params'], 'Project-only duration must use selected allocation slices.' );
$duration_scope = new WorkLogQueryScope( 9, '', '', array( 'board_name' => 'board_a', 'sort_by' => 'duration_seconds', 'order' => 'desc' ) );
query_assert( 'reported_seconds DESC, entry.id DESC' === $duration_scope->entry_order(), 'Duration ordering must use the displayed selected slice.' );
$scope = new WorkLogQueryScope( 9 );
query_assert( 'entry.duration_seconds' === $scope->duration_expression()['sql'] && ! $scope->is_allocation_basis(), 'Unfiltered reports count entry duration once.' );
query_assert( 'entry.work_date DESC, entry.id DESC' === $scope->entry_order(), 'Default order differs.' );
echo "Work log query tests passed.\n";
