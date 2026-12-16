<?php
/** Regression checks for empty SQL scopes after input normalization. */

namespace Pandatask\Infrastructure\Persistence {
    final class DatabaseContext {
        public static $invalidations = array();
        public static function getDbPrefix() { return 'wp_pandat69_'; }
        public static function invalidateTaskCache( $id ) { self::$invalidations[] = array( 'task', $id ); }
        public static function invalidateBoardCache( $board, $types ) { self::$invalidations[] = array( 'board', $board ); }
        public static function invalidateUserCache( $id ) { self::$invalidations[] = array( 'user', $id ); }
    }
}

namespace {
    function absint( $value ) { return abs( (int) $value ); }
    function wp_list_pluck( $rows, $field ) { return array_map( static fn( $row ) => $row->$field, $rows ); }
    final class EmptyScopeWpdb {
        public $queries = array();
        public $prepared = array();
        public $mismatches = array();
        public $count = 2;
        public function prepare( $sql, ...$args ) {
            if ( preg_match( '/IN\s*\(\s*\)/i', $sql ) ) {
                throw new \RuntimeException( 'Invalid empty SQL IN list.' );
            }
            if ( preg_match_all( '/%[ds]/', $sql ) !== count( $args ) ) {
                throw new \RuntimeException( 'Placeholder count differs from arguments.' );
            }
            $this->prepared[] = array( $sql, $args );
            $index = 0;
            return preg_replace_callback( '/%[ds]/', static function ( $match ) use ( $args, &$index ) {
                $value = $args[ $index++ ];
                return '%d' === $match[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
            }, $sql );
        }
        public function get_var( $sql ) { $this->queries[] = $sql; return str_contains( $sql, ') latest' ) ? $this->count : 0; }
        public function get_results( $sql ) { $this->queries[] = $sql; return $this->mismatches; }
        public function get_col( $sql ) { $this->queries[] = $sql; return str_contains( $sql, 'SELECT id FROM' ) ? array( 51 ) : array( 7 ); }
        public function query( $sql ) { $this->queries[] = $sql; return 0; }
    }
    require dirname( __DIR__ ) . '/src/Infrastructure/Persistence/TaskTimeRepository.php';
    require dirname( __DIR__ ) . '/src/Infrastructure/Setup/DatabaseLifecycle.php';
    $assert = static function ( $condition, $message ) { if ( ! $condition ) throw new \RuntimeException( $message ); };
    $wpdb = new EmptyScopeWpdb();
    $repository = new \Pandatask\Infrastructure\Persistence\TaskTimeRepository();
    foreach ( array( array(), array( 0 ), array( null, '', '0', 0 ) ) as $ids ) {
        $assert( 0 === $repository->countUnresolvedForOccurrence( 42, $ids ), 'An empty normalized user scope must return zero.' );
        $assert( array() === $wpdb->queries && array() === $wpdb->prepared, 'An empty user scope must not query the database.' );
    }
    $assert( 2 === $repository->countUnresolvedForOccurrence( 42, array( '7', 7, 0, -9 ) ), 'A valid scope must return the database count.' );
    $assert( array( 42, 7, 9, 42 ) === $wpdb->prepared[0][1], 'IDs must be normalized/deduplicated and the occurrence bound twice.' );
    foreach ( array( array( '' ), array( 'user_7', '' ), array( 'user_7', 'user_7' ) ) as $boards ) {
        $wpdb = new EmptyScopeWpdb();
        $wpdb->mismatches = array_map( static fn( $board ) => (object) array( 'id' => 51, 'board_name' => $board ), $boards );
        \Pandatask\Infrastructure\Persistence\DatabaseContext::$invalidations = array();
        $assert( true === \Pandatask\Infrastructure\Setup\DatabaseLifecycle::repairProjectInheritance(), 'Legacy mismatch repair must continue for every stored board scope.' );
        $assert( array_values( array_unique( $boards ) ) === $wpdb->prepared[0][1], 'Repair must retain empty stored board names as bound values.' );
        $assert( in_array( array( 'task', 51 ), \Pandatask\Infrastructure\Persistence\DatabaseContext::$invalidations, true ), 'Repair must invalidate affected task caches, including malformed boards.' );
        $assert( in_array( array( 'user', 7 ), \Pandatask\Infrastructure\Persistence\DatabaseContext::$invalidations, true ), 'Repair must invalidate affected user caches.' );
    }
    echo "Empty SQL scope regression checks passed.\n";
}
