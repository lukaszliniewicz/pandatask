<?php
/** Pure SQL construction and bounded summary-shape checks. */

declare(strict_types=1);

final class WP_Error {
	public function __construct( public string $code, public string $message = '', public array $data = array() ) {}
}
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function __( string $message, string $domain = '' ): string { return $message; }
const ARRAY_A = 'ARRAY_A';
$wpdb = new class() {
	public string $prefix = 'fixture_';
	public string $users = 'fixture_users';
	public string $last_error = '';
	public array $prepared = array();
	public array $queries = array();
	public function prepare( string $sql, mixed ...$args ): string {
		if ( count( $args ) !== preg_match_all( '/%[sd]/', $sql ) ) { throw new RuntimeException( 'Placeholder/argument mismatch.' ); }
		$this->prepared[] = array( $sql, $args );
		return $sql;
	}
	public function esc_like( string $value ): string { return addcslashes( $value, '_%\\' ); }
	public function get_col( string $sql ): array { $this->queries[] = $sql; return array( 'custom_project_only', 'user_3' ); }
	public function get_var( string $sql ): int { $this->queries[] = $sql; return 1000; }
	public function get_results( string $sql, string $format ): array {
		$this->queries[] = $sql;
		return array( array( 'id' => '9', 'excerpt' => 'Source passage' ) );
	}
};
require_once dirname( __DIR__ ) . '/vendor/autoload.php';

use Pandatask\Infrastructure\Persistence\NoteListRepository;

$checks = 0;
$check = static function ( bool $ok, string $message ) use ( &$checks ): void {
	++$checks;
	if ( ! $ok ) { throw new RuntimeException( $message ); }
};
$repository = new NoteListRepository();
$base = array( 'scope' => 'visible', 'state' => 'active', 'search' => '', 'unfiled' => false, 'page' => 1, 'per_page' => 1, 'sort' => 'updated' );
$boards = $repository->board_names();
$check( in_array( 'custom_project_only', $boards, true ), 'Project-only board inventory survives.' );
$result = $repository->list_notes( 3, $boards, $base );
$check( 1000 === $result['total'] && 1 === count( $result['notes'] ), 'Count and summary page stay separate.' );
$check( 3 === count( $wpdb->queries ), 'Inventory/count/page have constant query count.' );
$check( ! str_contains( $wpdb->queries[2], 'SELECT *' ) && ! str_contains( $wpdb->queries[2], 'n.content,' ) && ! str_contains( $wpdb->queries[2], 'instructions' ), 'No full note fields are selected.' );
$check( str_contains( $wpdb->queries[2], "NULLIF(n.content_text,'')" ) && str_contains( $wpdb->queries[2], "s.excerpt <> ''" ) && str_contains( $wpdb->queries[2], 'ORDER BY s.position ASC,s.id ASC LIMIT 1' ), 'Excerpt fallback has stable source order.' );
$check( str_contains( $wpdb->queries[2], 'LEFT(n.content_text,400) AS display_text' ) && str_contains( $wpdb->queries[2], "s.title REGEXP '[^[:space:]]'" ) && str_contains( $wpdb->queries[2], 'AS display_source_title' ) && str_contains( $wpdb->queries[2], 'FROM fixture_pandat69_note_asset_links l' ) && str_contains( $wpdb->queries[2], 'AS display_asset_kind' ), 'Display title inputs come from the same summary query.' );
$check( str_contains( $wpdb->queries[2], "a.kind <> 'audio' ORDER BY l.position ASC,a.id ASC LIMIT 1) AS image_id" ) && ! str_contains( $wpdb->queries[2], 'storage_key' ), 'The first current image comes in the page query, in display order and without its storage key.' );
$check( array( 3, 'custom_project_only', 1, 0 ) === $wpdb->prepared[1][1], 'Personal boards never enter board-note audience; limit and offset are bound.' );

foreach ( array( array(), $boards ) as $readable ) {
	foreach ( array( 'project', 'task', 'note' ) as $type ) {
		foreach ( array( 'visible', 'private', 'board' ) as $scope ) {
			$filters = array_replace( $base, array( 'scope' => $scope, 'search' => '100%_\\', 'target_type' => $type, 'target_id' => 44, 'unfiled' => true, 'page' => 3, 'per_page' => 2 ) );
			$repository->list_notes( 3, $readable, $filters );
			[$sql, $args] = $wpdb->prepared[count( $wpdb->prepared ) - 1];
			$check( ! str_contains( $sql, 'IN ()' ) && str_contains( $sql, 'NOT EXISTS' ), 'Empty lists and unfiled use valid SQL.' );
			$check( 6 === count( array_filter( $args, static fn( mixed $arg ): bool => '%100\\%\\_\\\\%' === $arg ) ), 'Every LIKE search binds escaped literal metacharacters.' );
			$check( array( 2, 4 ) === array_slice( $args, -2 ), 'Pagination binds requested page.' );
			$check( str_contains( $sql, "d.role = 'triager'" ) && str_contains( $sql, 'fixture_users' ) && ! str_contains( $sql, 't.archived' ) && ! str_contains( $sql, 't.status' ), 'Inbox owner existence/triager and archived task semantics survive.' );
		}
	}
}
echo "notes-query: {$checks} checks passed\n";
