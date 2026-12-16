<?php
/**
 * uninstall.php with the data-removal option off removes nothing, and with
 * it on removes tables, options, transients, scheduled events, protected
 * files and Pandatask BuddyPress rows. Uses a stub $wpdb.
 *
 * Run with: php tests/plugin-uninstall.php
 */

function get_option( $key, $default = false ) {
	return $GLOBALS['uninst_options'][ $key ] ?? $default;
}
function delete_option( $key ) {
	if ( ! array_key_exists( $key, $GLOBALS['uninst_options'] ) ) {
		return false;
	}
	unset( $GLOBALS['uninst_options'][ $key ] );
	return true;
}
function wp_clear_scheduled_hook( $hook, $args = array() ) {
	$GLOBALS['uninst_cleared_hooks'][] = $hook;
	return 1;
}
function wp_unschedule_hook( $hook ) {
	$GLOBALS['uninst_cleared_hooks'][] = $hook;
	$GLOBALS['uninst_unscheduled_hooks'][] = $hook;
	return true;
}

final class UninstWpdb {
	public $prefix = 'wp_';
	public $options = 'wp_options';
	public $posts = 'wp_posts';
	public $postmeta = 'wp_postmeta';
	public $queries = array();
	public $tables = array();
	public $activity = array();
	public $activity_meta = array();
	public $notifications = array();
	public function prepare( $query, ...$args ) {
		foreach ( $args as $arg ) {
			$replacement = is_numeric( $arg ) ? (string) (int) $arg : "'" . addslashes( (string) $arg ) . "'";
			$query = preg_replace( '/%[sd]/', $replacement, $query, 1 );
		}
		return $query;
	}
	public function get_var( $query ) {
		if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $query, $m ) ) {
			return in_array( $m[1], $this->tables, true ) ? $m[1] : null;
		}
		return null;
	}
	public function get_col( $query ) {
		$this->queries[] = $query;
		if ( false === strpos( $query, 'option_name' ) ) {
			return array();
		}
		preg_match_all( "/LIKE '([^']+)'/", $query, $matches );
		$prefixes = array();
		foreach ( $matches[1] as $pattern ) {
			$prefixes[] = rtrim( $pattern, '%' );
		}
		$names = array();
		foreach ( array_keys( $GLOBALS['uninst_options'] ) as $name ) {
			foreach ( $prefixes as $prefix ) {
				if ( 0 === strpos( $name, $prefix ) ) {
					$names[] = $name;
					break;
				}
			}
		}
		return $names;
	}
	public function query( $query ) {
		$this->queries[] = $query;
		if ( false !== strpos( $query, 'DROP TABLE' ) ) {
			preg_match_all( '/`([^`]+)`/', $query, $matches );
			foreach ( $matches[1] as $table ) {
				$this->tables = array_values( array_diff( $this->tables, array( $table ) ) );
			}
			return count( $matches[1] );
		}
		if ( false !== strpos( $query, 'wp_bp_activity_meta' ) ) {
			$pandatask_ids = array();
			foreach ( $this->activity as $row ) {
				if ( in_array( $row['type'], array( 'pandatask_board_activity', 'pandatask_task' ), true ) ) {
					$pandatask_ids[] = (int) $row['id'];
				}
			}
			$before = count( $this->activity_meta );
			$this->activity_meta = array_values( array_filter( $this->activity_meta, static function ( $row ) use ( $pandatask_ids ) {
				return ! in_array( (int) $row['activity_id'], $pandatask_ids, true );
			} ) );
			return $before - count( $this->activity_meta );
		}
		if ( false !== strpos( $query, 'DELETE FROM wp_bp_activity' ) ) {
			$before = count( $this->activity );
			$this->activity = array_values( array_filter( $this->activity, static function ( $row ) {
				return ! in_array( $row['type'], array( 'pandatask_board_activity', 'pandatask_task' ), true );
			} ) );
			return $before - count( $this->activity );
		}
		if ( false !== strpos( $query, 'DELETE FROM wp_bp_notifications' ) ) {
			$before = count( $this->notifications );
			$this->notifications = array_values( array_filter( $this->notifications, static function ( $row ) {
				return 'pandatask' !== $row['component_name'];
			} ) );
			return $before - count( $this->notifications );
		}
		return 0;
	}
}

function uninst_assert( $condition, $message ) {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function uninst_remove_tree( $path ) {
	if ( is_link( $path ) || is_file( $path ) ) {
		unlink( $path );
		return;
	}
	if ( ! is_dir( $path ) ) {
		return;
	}
	foreach ( scandir( $path ) as $entry ) {
		if ( '.' !== $entry && '..' !== $entry ) {
			uninst_remove_tree( $path . '/' . $entry );
		}
	}
	rmdir( $path );
}

$scratch = sys_get_temp_dir() . '/pandatask-uninstall-' . bin2hex( random_bytes( 8 ) );
mkdir( $scratch . '/public', 0755, true );
mkdir( $scratch . '/private/notes/ns', 0755, true );
mkdir( $scratch . '/private/1', 0755, true );
file_put_contents( $scratch . '/private/notes/ns/image.png', 'note bytes' );
file_put_contents( $scratch . '/private/1/original.txt', 'protected bytes' );
// The configured root is shared: unrelated files and a same-named file
// with non-guard contents must survive uninstall (P10s-02), while the
// exact guard files Pandatask writes are removed.
mkdir( $scratch . '/private/other-app', 0755 );
file_put_contents( $scratch . '/private/other-app/data.txt', 'not pandatask' );
file_put_contents( $scratch . '/private/shared-keep.txt', 'not pandatask' );
file_put_contents( $scratch . '/private/index.php', "<?php\n// Silence is golden.\n" );
file_put_contents( $scratch . '/private/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n" );
file_put_contents( $scratch . '/private/web.config', 'unrelated config' );
file_put_contents( $scratch . '/keep.txt', 'keep me' );
define( 'ABSPATH', $scratch . '/public/' );
define( 'PANDATASK_PROTECTED_MEDIA_DIR', $scratch . '/private' );
define( 'WP_UNINSTALL_PLUGIN', true );

$GLOBALS['uninst_options'] = array(
	'siteurl' => 'https://example.test',
	'pandat69_db_version' => '1.0.32',
	'pandat69_board_activity_migration_v1' => '1',
	'pandat69_board_activity_migration_progress_v1' => array( 'processed' => 3, 'done' => true ),
	'pandatask_feature_settings' => array( 'work_log_enabled' => 1 ),
	'pandatask_bug_tracker_settings' => array( 'visibility' => 'off' ),
	'pandatask_capture_maintenance_cursor' => 4,
	'pandatask_delete_data_on_uninstall' => 0,
	'pandatask_oauth_initial_scopes' => 'all',
	'pandatask_protected_attachment_7' => array( 'key' => '7/original.txt' ),
	'pandat69_v_tasks_group_1' => array( 'timeout' => 1 ),
	'_transient_pandat69_task_3' => 'cached',
	'_transient_timeout_pandat69_task_3' => 9999999999,
	'_transient_pandatask_something' => 'cached',
	'_transient_timeout_pandatask_something' => 9999999999,
	'_transient_timeout_other_plugin' => 9999999999,
);
$GLOBALS['uninst_cleared_hooks'] = array();

$expected_suffixes = array(
	'tasks', 'categories', 'assignments', 'comments', 'projects', 'project_assignments',
	'task_history', 'task_change_buffers', 'task_relationships', 'board_events',
	'task_work_occurrences', 'work_entries', 'work_areas', 'work_allocations',
	'task_time_resolutions', 'work_audit_log', 'work_suggestion_decisions',
	'work_log_group_shares', 'inbox_delegates', 'project_task_references',
	'project_flow_layouts', 'task_recurrence_series', 'task_private_notes',
	'task_private_note_audit', 'task_statuses', 'notes', 'note_sources',
	'note_references', 'note_revisions', 'note_assets', 'note_asset_links',
	'note_actions', 'capture_ingest',
);

$wpdb = new UninstWpdb();
foreach ( $expected_suffixes as $suffix ) {
	$wpdb->tables[] = 'wp_pandat69_' . $suffix;
}
$wpdb->tables[] = 'wp_bp_activity';
$wpdb->tables[] = 'wp_bp_activity_meta';
$wpdb->tables[] = 'wp_bp_notifications';
$wpdb->tables[] = 'wp_options';
$wpdb->activity = array(
	array( 'id' => 1, 'type' => 'pandatask_board_activity' ),
	array( 'id' => 2, 'type' => 'pandatask_task' ),
	array( 'id' => 3, 'type' => 'activity_update' ),
);
$wpdb->activity_meta = array(
	array( 'activity_id' => 1, 'meta_key' => 'pandatask_board_created_at' ),
	array( 'activity_id' => 3, 'meta_key' => 'other' ),
);
$wpdb->notifications = array(
	array( 'id' => 1, 'component_name' => 'pandatask' ),
	array( 'id' => 2, 'component_name' => 'pandatask' ),
	array( 'id' => 3, 'component_name' => 'groups' ),
);

$uninstall_file = dirname( __DIR__ ) . '/uninstall.php';
uninst_assert( is_file( $uninstall_file ), 'uninstall.php is missing at the plugin root.' );
uninst_assert( false !== strpos( (string) file_get_contents( $uninstall_file ), 'WP_UNINSTALL_PLUGIN' ), 'uninstall.php does not guard on WP_UNINSTALL_PLUGIN.' );

try {
	// Option off: nothing is removed.
	$wpdb->queries = array();
	$GLOBALS['uninst_cleared_hooks'] = array();
	$GLOBALS['uninst_unscheduled_hooks'] = array();
	require $uninstall_file;
	uninst_assert( 0 === count( $wpdb->queries ), 'Uninstall with the option off ran database queries.' );
	uninst_assert( count( $expected_suffixes ) + 4 === count( $wpdb->tables ), 'Uninstall with the option off dropped a table.' );
	uninst_assert( isset( $GLOBALS['uninst_options']['pandat69_db_version'] ), 'Uninstall with the option off deleted an option.' );
	uninst_assert( 'all' === ( $GLOBALS['uninst_options']['pandatask_oauth_initial_scopes'] ?? null ), 'Uninstall with the option off deleted the OAuth scope setting.' );
	uninst_assert( is_file( $scratch . '/private/notes/ns/image.png' ), 'Uninstall with the option off deleted protected files.' );
	uninst_assert( 3 === count( $wpdb->activity ) && 3 === count( $wpdb->notifications ), 'Uninstall with the option off deleted BuddyPress rows.' );
	uninst_assert( 0 === count( $GLOBALS['uninst_cleared_hooks'] ), 'Uninstall with the option off cleared scheduled hooks.' );

	// Option on: tables, options, transients, events, files and BuddyPress rows go.
	$GLOBALS['uninst_options']['pandatask_delete_data_on_uninstall'] = 1;
	$wpdb->queries = array();
	$GLOBALS['uninst_cleared_hooks'] = array();
	$GLOBALS['uninst_unscheduled_hooks'] = array();
	require $uninstall_file;

	$dropped = array();
	foreach ( $wpdb->queries as $query ) {
		if ( false !== strpos( $query, 'DROP TABLE' ) ) {
			preg_match_all( '/`([^`]+)`/', $query, $matches );
			$dropped = array_merge( $dropped, $matches[1] );
		}
	}
	$expected_tables = array_map( static function ( $suffix ) {
		return 'wp_pandat69_' . $suffix;
	}, $expected_suffixes );
	sort( $dropped );
	sort( $expected_tables );
	uninst_assert( $expected_tables === $dropped, 'Uninstall with the option on did not drop exactly the Pandatask tables.' );
	uninst_assert( in_array( 'wp_bp_activity', $wpdb->tables, true ), 'Uninstall dropped the BuddyPress activity table itself.' );

	uninst_assert( isset( $GLOBALS['uninst_options']['siteurl'] ), 'Uninstall deleted an unrelated option.' );
	foreach ( array_keys( $GLOBALS['uninst_options'] ) as $name ) {
		uninst_assert( 0 !== strpos( $name, 'pandat69_' ) && 0 !== strpos( $name, 'pandatask_' ) && 0 !== strpos( $name, '_transient_pandat69_' ) && 0 !== strpos( $name, '_transient_timeout_pandat69_' ) && 0 !== strpos( $name, '_transient_pandatask_' ) && 0 !== strpos( $name, '_transient_timeout_pandatask_' ), 'Uninstall left Pandatask option or transient: ' . $name );
	}
	uninst_assert( isset( $GLOBALS['uninst_options']['_transient_timeout_other_plugin'] ), 'Uninstall deleted another plugin transient.' );
	uninst_assert( ! isset( $GLOBALS['uninst_options']['pandatask_oauth_initial_scopes'] ), 'Uninstall with the option on left the OAuth scope setting.' );

	foreach ( array( 'pandat69_daily_task_start_check', 'pandat69_check_recurring_tasks', 'pandat69_check_deadlines', 'pandatask_process_buffered_changes', 'pandatask_recover_change_buffers', 'pandatask_cleanup_idempotency_locks', 'pandatask_capture_maintenance', 'pandatask_capture_erase_user', 'pandatask_task_retirement_continue', 'pandatask_migrate_board_activity', 'pandatask_refresh_public_board_activity', 'pandatask_scrub_board_activity_authors', 'pandatask_collect_note_orphans' ) as $hook ) {
		uninst_assert( in_array( $hook, $GLOBALS['uninst_cleared_hooks'], true ), 'Uninstall did not clear scheduled hook: ' . $hook );
		uninst_assert( in_array( $hook, $GLOBALS['uninst_unscheduled_hooks'], true ), 'Uninstall did not unschedule every argument variant of hook: ' . $hook );
	}

	uninst_assert( ! file_exists( $scratch . '/private/notes/ns/image.png' ) && ! file_exists( $scratch . '/private/1/original.txt' ), 'Uninstall left Pandatask protected files behind.' );
	uninst_assert( ! file_exists( $scratch . '/private/index.php' ) && ! file_exists( $scratch . '/private/.htaccess' ), 'Uninstall left Pandatask guard files behind.' );
	uninst_assert( is_file( $scratch . '/private/shared-keep.txt' ), 'Uninstall deleted an unrelated file in the shared protected directory.' );
	uninst_assert( is_file( $scratch . '/private/other-app/data.txt' ), 'Uninstall deleted an unrelated directory in the shared protected directory.' );
	uninst_assert( is_file( $scratch . '/private/web.config' ), 'Uninstall deleted a same-named file whose contents are not the Pandatask guard.' );
	uninst_assert( is_dir( $scratch . '/private' ), 'Uninstall removed the shared protected root itself.' );
	uninst_assert( is_file( $scratch . '/keep.txt' ), 'Uninstall deleted a file outside the protected directory.' );

	uninst_assert( 1 === count( $wpdb->activity ) && 'activity_update' === $wpdb->activity[0]['type'], 'Uninstall did not remove only Pandatask activity rows.' );
	uninst_assert( 1 === count( $wpdb->activity_meta ) && 3 === (int) $wpdb->activity_meta[0]['activity_id'], 'Uninstall did not remove Pandatask activity meta rows.' );
	uninst_assert( 1 === count( $wpdb->notifications ) && 'groups' === $wpdb->notifications[0]['component_name'], 'Uninstall did not remove only Pandatask notification rows.' );

	echo "Plugin uninstall checks passed.\n";
} finally {
	uninst_remove_tree( $scratch );
}
