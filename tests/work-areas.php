<?php
/**
 * Dependency-free contract tests for the optional work-purpose taxonomy.
 * Run: php tests/work-areas.php
 */
require_once __DIR__ . '/../vendor/autoload.php';
if ( ! function_exists( '__' ) ) { function __( $v, $domain = '' ) { return $v; } }
if ( ! function_exists( 'sanitize_text_field' ) ) { function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); } }
if ( ! function_exists( 'get_option' ) ) { function get_option( $key, $fallback = false ) { return $GLOBALS['work_area_test_options'][ $key ] ?? $fallback; } }
if ( ! function_exists( 'apply_filters' ) ) { function apply_filters( $key, $value ) { return $value; } }
if ( ! function_exists( 'is_wp_error' ) ) { function is_wp_error( $value ) { return $value instanceof WP_Error; } }
if ( ! class_exists( 'WP_Error' ) ) {
    class WP_Error {
        public function __construct( private $code, private $message, private $details = array() ) {}
        public function get_error_code() { return $this->code; }
        public function get_error_data() { return $this->details; }
        public function get_error_message() { return $this->message; }
    }
}
class WorkAreasMemoryRepository {
    private $rows = array();
    private $next = 1;
    public function all() { return array_values( $this->rows ); }
    public function find( $id ) { return $this->rows[ $id ] ?? null; }
    public function name_exists( $name, $parent = 0, $exclude = 0 ) {
        foreach ( $this->rows as $row ) {
            if ( $row->id !== $exclude && (int) $row->parent_id === (int) $parent && strcasecmp( $row->name, $name ) === 0 ) { return true; }
        }
        return false;
    }
    public function has_children( $id ) { foreach ( $this->rows as $row ) { if ( $row->parent_id == $id ) { return true; } } return false; }
    public function has_active_children( $id ) { foreach ( $this->rows as $row ) { if ( $row->parent_id == $id && $row->is_active ) { return true; } } return false; }
    public function insert( $name, $parent ) {
        $id = $this->next++;
        $this->rows[ $id ] = (object) array( 'id' => $id, 'name' => $name, 'parent_id' => $parent ?: null, 'is_active' => true );
        return $id;
    }
    public function update( $id, $name, $parent, $active ) {
        $this->rows[ $id ] = (object) array( 'id' => $id, 'name' => $name, 'parent_id' => $parent ?: null, 'is_active' => $active );
        return true;
    }
}
$assert = function ( $check, $message ) {
    if ( ! $check ) { throw new RuntimeException( $message ); }
};
$settings = new \Pandatask\Application\Settings\FeatureSettings();
$GLOBALS['work_area_test_options'] = array();
$assert( ! $settings->workAreasEnabled(), 'Purpose taxonomy is off by default.' );
$assert( 'Work area' === $settings->workAreaLabel(), 'Default display label is generic.' );
$GLOBALS['work_area_test_options'] = array( 'pandatask_feature_settings' => array( 'work_areas_enabled' => 1, 'work_area_label' => 'Department' ) );
$assert( $settings->workAreasEnabled() && 'Department' === $settings->workAreaLabel(), 'Site configuration is respected.' );
$service = new \Pandatask\Application\Work\WorkAreaService( new WorkAreasMemoryRepository() );
$top = $service->create( 'Operations' );
$sub = $service->create( 'Internal support', $top->id );
$assert( ! is_wp_error( $top ) && ! is_wp_error( $sub ) && $service->assignable( $sub->id ), 'Two-level vocabulary accepts active child.' );
$assert( is_wp_error( $service->create( 'Operations' ) ), 'Duplicate parent name blocked.' );
$assert( is_wp_error( $service->create( 'Grandchild', $sub->id ) ), 'Three-level nesting blocked.' );
$assert( is_wp_error( $service->update( $top->id, array( 'is_active' => false ) ) ), 'Cannot hide parent of active subarea.' );
$renamed = $service->update( $sub->id, array( 'name' => 'Support' ) );
$assert( 'Support' === $renamed->name && $renamed->id === $sub->id, 'Renaming retains stable identity.' );
$archived = $service->update( $sub->id, array( 'is_active' => false ) );
$assert( ! $archived->is_active && ! $service->assignable( $archived->id ), 'Archived terms cannot be newly assigned.' );
$other_parent = $service->create( 'Facilities' );
$assert( is_wp_error( $service->update( $sub->id, array( 'parent_id' => $other_parent->id ) ) ), 'Existing classifications cannot move between parents and rewrite past reports.' );
$assert( ! is_wp_error( $service->update( $top->id, array( 'is_active' => false ) ) ), 'Root can be archived once all children are archived.' );
$assert( ! $service->assignable( $top->id ), 'Archived root cannot be newly assigned.' );
$restored = $service->update( $top->id, array( 'is_active' => true ) );
$assert( $restored->is_active, 'Root can be restored.' );
require_once __DIR__ . '/../src/Application/Work/WorkLogFilters.php';
$filters = \Pandatask\Application\Work\WorkLogFilters::normalize( array( 'work_area_id' => (string) $top->id ) );
$assert( $filters['work_area_id'] === $top->id, 'Purpose filters use a positive numeric identity.' );
$assert( is_wp_error( \Pandatask\Application\Work\WorkLogFilters::normalize( array( 'work_area_id' => 'oops' ) ) ), 'Malformed IDs are rejected.' );
echo "Work area taxonomy tests passed.\n";
