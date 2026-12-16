<?php
/**
 * Disposable-only acceptance of an upgrade from work schema 1.0.31 to 1.0.33.
 *
 * This test deliberately removes a feature table and column. Never run it
 * against a real site: both the database name and environment guard are required.
 */

use Pandatask\Application\Work\WorkAreaService;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\WorkEntryRepository;
use Pandatask\Infrastructure\Setup\DatabaseLifecycle;

if (
    '1' !== getenv( 'PANDATASK_SYNTHETIC_WORK_REPORT_TEST' )
    || ! defined( 'DB_NAME' )
    || 'pandatask_test' !== DB_NAME
    || 'local' !== wp_get_environment_type()
) {
    throw new RuntimeException( 'Refusing to exercise a destructive schema upgrade outside the disposable Pandatask fixture.' );
}

global $wpdb;
$prefix = DatabaseContext::getDbPrefix();
$entries_table = $prefix . 'work_entries';
$areas_table = $prefix . 'work_areas';
$assert = static function ( $truthy, $message ) {
    if ( ! $truthy ) {
        throw new RuntimeException( $message );
    }
};
$has_column = static function () use ( $wpdb, $entries_table ) {
    return (bool) $wpdb->get_var( "SHOW COLUMNS FROM {$entries_table} LIKE 'work_area_id'" );
};
$has_index = static function () use ( $wpdb, $entries_table ) {
    return (bool) $wpdb->get_var( "SHOW INDEX FROM {$entries_table} WHERE Key_name = 'work_area_id'" );
};

$assert( '1.0.33' === get_option( 'pandat69_db_version' ), 'Fixture must start on work schema 1.0.33.' );
$assert( $has_column() && $has_index(), 'Current work-entry schema is incomplete before upgrade test.' );
$assert( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $areas_table ) ) === $areas_table, 'Current work-area table missing.' );
$initial_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$entries_table}" );

// Reproduce the two missing objects on an older installed site. The fixture
// contains no classified work when this suite runs; no real data is involved.
$assert( false !== $wpdb->query( "DROP TABLE {$areas_table}" ), 'Cannot simulate the absence of the work-area table.' );
$assert( false !== $wpdb->query( "ALTER TABLE {$entries_table} DROP COLUMN work_area_id" ), 'Cannot simulate the old work-entry schema.' );
$assert( ! $has_column() && ! $has_index(), 'Old work-entry column/index were not removed.' );
update_option( 'pandat69_db_version', '1.0.31' );
$assert( '1.0.31' === get_option( 'pandat69_db_version' ), 'Could not pin the fixture to schema 1.0.31.' );

DatabaseLifecycle::updateDbCheck();
$assert( '1.0.33' === get_option( 'pandat69_db_version' ), 'Upgrade did not reach schema 1.0.33.' );
$assert( $has_column() && $has_index(), 'Upgrade did not restore the work-area column and index.' );
$assert( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $areas_table ) ) === $areas_table, 'Upgrade did not create the work-area table.' );
$assert( true === DatabaseLifecycle::verifySchema(), 'Post-upgrade schema verifier rejected the new schema.' );

$area_service = new WorkAreaService();
$area = $area_service->create( 'Synthetic upgrade work area' );
$assert( ! is_wp_error( $area ), 'Cannot create a work area after upgrading.' );
$repository = new WorkEntryRepository();
$user_id = wp_insert_user( array( 'user_login' => 'work_upgrade_' . wp_generate_uuid4(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
$assert( ! is_wp_error( $user_id ), 'Unable to create an isolated synthetic user.' );
$id = $repository->insert( array(
    'user_id' => $user_id,
    'title' => 'Synthetic work logged after schema upgrade',
    'work_date' => '2050-06-01',
    'duration_seconds' => 420,
    'activity_type' => 'administration',
    'work_area_id' => $area->id,
    'capacity' => 'paid',
    'kind' => 'manual',
    'created_by' => $user_id,
    'created_at' => '2050-06-01 00:00:00',
    'updated_at' => '2050-06-01 00:00:00',
) );
$assert( $id > 0, 'Work-entry insertion failed on the upgraded schema.' );
$assert( (int) $wpdb->get_var( $wpdb->prepare( "SELECT work_area_id FROM {$entries_table} WHERE id = %d", $id ) ) === (int) $area->id, 'The persisted classification does not match the entry.' );
$assert( 420 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT duration_seconds FROM {$entries_table} WHERE id = %d", $id ) ), 'The upgraded work entry lost or altered its duration.' );

$wpdb->delete( $entries_table, array( 'id' => $id ), array( '%d' ) );
$wpdb->delete( $areas_table, array( 'id' => $area->id ), array( '%d' ) );
if ( ! function_exists( 'wp_delete_user' ) ) {
    require_once ABSPATH . 'wp-admin/includes/user.php';
}
wp_delete_user( $user_id );
$assert( $initial_count === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$entries_table}" ), 'Upgrade fixture leaked a work entry.' );
echo "Work-area upgrade 1.0.31 -> 1.0.33 passed: table, column, index, schema version, work insert and 420-second duration.\n";
