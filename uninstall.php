<?php
/**
 * Pandatask uninstall cleanup.
 *
 * Deleting the plugin removes nothing unless the administrator has turned
 * on "Delete all Pandatask data when the plugin is deleted" in Pandatask
 * settings. With that option on, Pandatask tables, options, transients,
 * scheduled events, protected files, and its BuddyPress activity and
 * notification rows are removed.
 *
 * @package Pandatask
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	return;
}

if ( empty( get_option( 'pandatask_delete_data_on_uninstall', 0 ) ) ) {
	return;
}

global $wpdb;

$pandatask_context_file = __DIR__ . '/src/Infrastructure/Persistence/DatabaseContext.php';
if ( is_file( $pandatask_context_file ) ) {
	require_once $pandatask_context_file;
}

if ( isset( $wpdb ) && is_object( $wpdb ) ) {
	$table_exists = static function ( $table ) use ( $wpdb ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed BuddyPress table name from the site prefix; the table name is prepared.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	};

	// BuddyPress rows first, while the activity rows that own their meta exist.
	$activity_table       = $wpdb->prefix . 'bp_activity';
	$activity_meta_table  = $wpdb->prefix . 'bp_activity_meta';
	$notifications_table  = $wpdb->prefix . 'bp_notifications';
	$pandatask_types      = "('pandatask_board_activity', 'pandatask_task')";
	if ( $table_exists( $activity_meta_table ) && $table_exists( $activity_table ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed BuddyPress table names from the site prefix; the type list is a fixed literal.
		$wpdb->query( "DELETE FROM {$activity_meta_table} WHERE activity_id IN (SELECT id FROM {$activity_table} WHERE type IN {$pandatask_types})" );
	}
	if ( $table_exists( $activity_table ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed BuddyPress table from the site prefix; the type list is a fixed literal.
		$wpdb->query( "DELETE FROM {$activity_table} WHERE type IN {$pandatask_types}" );
	}
	if ( $table_exists( $notifications_table ) ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed BuddyPress table from the site prefix; the component name is prepared.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$notifications_table} WHERE component_name = %s", 'pandatask' ) );
	}

	// Pandatask tables, from the canonical prefix list in DatabaseContext.
	if ( class_exists( 'Pandatask\\Infrastructure\\Persistence\\DatabaseContext' ) ) {
		$table_names = \Pandatask\Infrastructure\Persistence\DatabaseContext::getTableNames();
		$quoted      = array();
		foreach ( $table_names as $table_name ) {
			$quoted[] = '`' . str_replace( '`', '', (string) $table_name ) . '`';
		}
		if ( ! empty( $quoted ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Pandatask table names from DatabaseContext for this site; uninstall is the schema-removal path.
			$wpdb->query( 'DROP TABLE IF EXISTS ' . implode( ', ', $quoted ) );
		}
	}
}

// Options and transients under the Pandatask prefixes, known names first.
foreach (
	array(
		'pandat69_db_version',
		'pandat69_board_activity_migration_v1',
		'pandat69_board_activity_migration_progress_v1',
		'pandatask_feature_settings',
		'pandatask_bug_tracker_settings',
		'pandatask_capture_maintenance_cursor',
		'pandatask_note_orphan_gc_cursor',
		'pandatask_delete_data_on_uninstall',
		'pandatask_oauth_initial_scopes',
	) as $pandatask_option
) {
	delete_option( $pandatask_option );
}

if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_col' ) ) {
	$option_patterns = array(
		'pandat69_%',
		'pandatask_%',
		'_transient_pandat69_%',
		'_transient_timeout_pandat69_%',
		'_transient_pandatask_%',
		'_transient_timeout_pandatask_%',
	);
	$conditions = implode(
		' OR ',
		array_map(
			static function ( $pattern ) {
				return 'option_name LIKE %s';
			},
			$option_patterns
		)
	);
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed Pandatask option prefixes; every pattern is prepared.
	$pandatask_option_names = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE {$conditions}",
			...$option_patterns
		)
	);
	if ( is_array( $pandatask_option_names ) ) {
		foreach ( $pandatask_option_names as $pandatask_option_name ) {
			delete_option( (string) $pandatask_option_name );
		}
	}
}

// Scheduled events registered by Pandatask, including the ones added for
// the legacy migration and the daily note-image orphan collection.
foreach (
	array(
		'pandat69_daily_task_start_check',
		'pandat69_check_recurring_tasks',
		'pandat69_check_deadlines',
		'pandatask_process_buffered_changes',
		'pandatask_recover_change_buffers',
		'pandatask_cleanup_idempotency_locks',
		'pandatask_capture_maintenance',
		'pandatask_capture_erase_user',
		'pandatask_task_retirement_continue',
		'pandatask_migrate_board_activity',
		'pandatask_refresh_public_board_activity',
		'pandatask_scrub_board_activity_authors',
		'pandatask_collect_note_orphans',
	) as $pandatask_hook
) {
	// wp_unschedule_hook clears every argument variant, as several of these
	// hooks are single events carrying a task, user or cursor id. The
	// no-argument wp_clear_scheduled_hook only clears empty-argument events.
	if ( function_exists( 'wp_unschedule_hook' ) ) {
		wp_unschedule_hook( $pandatask_hook );
	} elseif ( function_exists( 'wp_clear_scheduled_hook' ) ) {
		wp_clear_scheduled_hook( $pandatask_hook );
	}
}

// Protected files outside the web root: the configured private directory,
// plus the task-attachment fallback directory the service uses when no
// directory is configured. Only Pandatask's own layout inside the root is
// removed (P10s-02): the notes and capture-staging subtrees, the numeric
// per-task attachment directories, and guard files whose contents are
// exactly the ones ProtectedStorage::ensure_guards writes. Anything else
// in a shared directory the constant happens to point at is left alone,
// and the root itself is removed only when nothing remains in it.
$pandatask_protected_roots = array();
if ( defined( 'PANDATASK_PROTECTED_MEDIA_DIR' ) && is_string( PANDATASK_PROTECTED_MEDIA_DIR ) && '' !== PANDATASK_PROTECTED_MEDIA_DIR ) {
	$pandatask_protected_roots[] = PANDATASK_PROTECTED_MEDIA_DIR;
}
if ( defined( 'ABSPATH' ) && is_string( ABSPATH ) && '' !== ABSPATH ) {
	$pandatask_protected_roots[] = dirname( rtrim( ABSPATH, '/\\' ) ) . '/.pandatask-media';
}

// Never remove WordPress itself or any directory that contains it (a misconfigured protected root).
$pandatask_refuses_path = static function ( $canonical ) {
	if ( '/' === $canonical ) {
		return true;
	}
	if ( defined( 'ABSPATH' ) ) {
		$wordpress_root = realpath( (string) ABSPATH );
		if ( false !== $wordpress_root && ( $canonical === $wordpress_root || str_starts_with( $wordpress_root . '/', rtrim( $canonical, '/' ) . '/' ) ) ) {
			return true;
		}
	}
	return false;
};

$pandatask_delete_tree = static function ( $path ) use ( &$pandatask_delete_tree, $pandatask_refuses_path ) {
	$canonical = realpath( (string) $path );
	if ( false === $canonical || is_link( (string) $path ) || $pandatask_refuses_path( $canonical ) ) {
		return;
	}
	if ( is_file( $canonical ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Canonical file inside a Pandatask subtree of the configured protected root being uninstalled.
		unlink( $canonical );
		return;
	}
	if ( ! is_dir( $canonical ) ) {
		return;
	}
	$entries = scandir( $canonical );
	if ( false === $entries ) {
		return;
	}
	foreach ( $entries as $entry ) {
		if ( '.' !== $entry && '..' !== $entry ) {
			$pandatask_delete_tree( $canonical . '/' . $entry );
		}
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty canonical directory inside a Pandatask subtree of the configured protected root being uninstalled.
	rmdir( $canonical );
};

// Guard contents exactly as ProtectedStorage::ensure_guards writes them;
// keep in sync with that method. A same-named file with other contents
// is not Pandatask's and stays.
$pandatask_guard_contents = array(
	'index.php'  => "<?php\n// Silence is golden.\n",
	'.htaccess'  => "Require all denied\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n",
	'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
);

$pandatask_delete_protected_root = static function ( $path ) use ( $pandatask_delete_tree, $pandatask_guard_contents, $pandatask_refuses_path ) {
	$canonical = realpath( (string) $path );
	if ( false === $canonical || is_link( (string) $path ) || ! is_dir( $canonical ) || $pandatask_refuses_path( $canonical ) ) {
		return;
	}
	$entries = scandir( $canonical );
	if ( false === $entries ) {
		return;
	}
	foreach ( $entries as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}
		$child = $canonical . '/' . $entry;
		if ( is_link( $child ) ) {
			continue;
		}
		if ( is_dir( $child ) && ( in_array( $entry, array( 'notes', 'capture-staging' ), true ) || 1 === preg_match( '/^[0-9]+$/D', $entry ) ) ) {
			$pandatask_delete_tree( $child );
			continue;
		}
		if ( isset( $pandatask_guard_contents[ $entry ] ) && is_file( $child ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local guard file inside the configured protected root; content compared before removal.
			$contents = file_get_contents( $child );
			if ( $pandatask_guard_contents[ $entry ] === $contents ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Pandatask guard file inside the configured protected root being uninstalled.
				unlink( $child );
			}
		}
	}
	$remaining = scandir( $canonical );
	// An operator may have created the root where the web user cannot remove
	// it (its parent is not writable); then the empty root stays, quietly.
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- Local protected root's parent, checked before removal.
	if ( false !== $remaining && 2 === count( $remaining ) && is_writable( dirname( $canonical ) ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty configured protected root being uninstalled.
		rmdir( $canonical );
	}
};

foreach ( array_unique( $pandatask_protected_roots ) as $pandatask_protected_root ) {
	$pandatask_delete_protected_root( $pandatask_protected_root );
}
