<?php

namespace Pandatask\Infrastructure\Persistence;

final class DatabaseContext {

    public static function getDbPrefix() {
        global $wpdb;

        return $wpdb->prefix . 'pandat69_';
    }

	/**
	 * Pandatask table suffixes, without the multisite database prefix.
	 *
	 * Keep this list in step with DatabaseLifecycle::createTables() and the
	 * note, note-asset, note-action and capture-ingest schemas. Uninstall
	 * uses it to drop every Pandatask table when data removal is opted in.
	 *
	 * @return string[] Fixed table suffixes.
	 */
	public static function getTableSuffixes() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		return array(
			'tasks',
			'categories',
			'assignments',
			'comments',
			'projects',
			'project_assignments',
			'task_history',
			'task_change_buffers',
			'task_relationships',
			'board_events',
			'task_work_occurrences',
			'work_entries',
			'work_areas',
			'work_allocations',
			'task_time_resolutions',
			'work_audit_log',
			'work_suggestion_decisions',
			'work_log_group_shares',
			'inbox_delegates',
			'project_task_references',
			'project_flow_layouts',
			'task_recurrence_series',
			'task_private_notes',
			'task_private_note_audit',
			'task_statuses',
			'notes',
			'note_sources',
			'note_references',
			'note_revisions',
			'note_assets',
			'note_asset_links',
			'note_actions',
			'capture_ingest',
		);
	}

	/**
	 * Full Pandatask table names for this site.
	 *
	 * @return string[] Prefixed table names.
	 */
	public static function getTableNames() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- CamelCase name preserved for this class API.
		$prefix = self::getDbPrefix();
		return array_map(
			static function ( $suffix ) use ( $prefix ) {
				return $prefix . $suffix;
			},
			self::getTableSuffixes()
		);
	}

    public static function acquireDependencyGraphLock( $timeout_seconds = 5 ) {
        global $wpdb;

        $lock_name = self::dependencyGraphLockName();
        $timeout   = max( 0, (int) $timeout_seconds );
        $result    = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT GET_LOCK(%s, %d)',
                $lock_name,
                $timeout
            )
        );

        return 1 === (int) $result;
    }

    public static function releaseDependencyGraphLock() {
        global $wpdb;

        $result = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT RELEASE_LOCK(%s)',
                self::dependencyGraphLockName()
            )
        );

        return 1 === (int) $result;
    }

    public static function acquireProjectHierarchyLock( $timeout_seconds = 5 ) {
        global $wpdb;

        $result = $wpdb->get_var(
            $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::projectHierarchyLockName(), max( 0, (int) $timeout_seconds ) )
        );

        return 1 === (int) $result;
    }

    public static function releaseProjectHierarchyLock() {
        global $wpdb;

        $result = $wpdb->get_var(
            $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::projectHierarchyLockName() )
        );

        return 1 === (int) $result;
    }

    public static function getBoardCacheVersion( $board_name, $type = 'tasks' ) {
        $key     = "pandat69_v_{$type}_{$board_name}";
        $version = get_transient( $key );

        return false === $version ? 1 : (int) $version;
    }

    public static function invalidateBoardCache( $board_name, $types = null ) {
        $allowed_types = array( 'tasks', 'categories', 'projects', 'parent_tasks', 'reports' );
        $types         = null === $types ? $allowed_types : array_intersect( (array) $types, $allowed_types );

        foreach ( $types as $type ) {
            self::incrementBoardCacheVersion( $board_name, $type );
        }
    }

    public static function invalidateUserCache( $user_id ) {
        if ( $user_id > 0 ) {
            self::incrementUserCacheVersion( $user_id );
        }
    }

    public static function getUserCacheVersion( $user_id ) {
        $key     = 'pandat69_v_user_' . (int) $user_id;
        $version = get_transient( $key );

        return false === $version ? 1 : (int) $version;
    }

    public static function getTaskCacheKey( $task_id ) {
        return 'pandat69_task_v2_' . (int) $task_id;
    }

    public static function invalidateTaskCache( $task_id ) {
        delete_transient( self::getTaskCacheKey( $task_id ) );
        delete_transient( 'pandat69_task_' . (int) $task_id );
    }

    public static function beginTransaction() {
        global $wpdb;

        return false !== $wpdb->query( 'START TRANSACTION' );
    }

    public static function commit() {
        global $wpdb;

        return false !== $wpdb->query( 'COMMIT' );
    }

    public static function rollback() {
        global $wpdb;

        return false !== $wpdb->query( 'ROLLBACK' );
    }

    private static function incrementBoardCacheVersion( $board_name, $type = 'tasks' ) {
        $key     = "pandat69_v_{$type}_{$board_name}";
        $version = self::getBoardCacheVersion( $board_name, $type );

        set_transient( $key, $version + 1, YEAR_IN_SECONDS );
    }

    private static function incrementUserCacheVersion( $user_id ) {
        $key     = 'pandat69_v_user_' . (int) $user_id;
        $version = self::getUserCacheVersion( $user_id );

        set_transient( $key, $version + 1, YEAR_IN_SECONDS );
    }

    private static function dependencyGraphLockName() {
        $database_name = defined( 'DB_NAME' ) ? (string) DB_NAME : '';

        return 'pandatask_dependency_graph_' . substr( md5( $database_name . ':' . self::getDbPrefix() ), 0, 32 );
    }

    private static function projectHierarchyLockName() {
        $database_name = defined( 'DB_NAME' ) ? (string) DB_NAME : '';

        return 'pandatask_project_hierarchy_' . substr( md5( $database_name . ':' . self::getDbPrefix() ), 0, 32 );
    }
}
