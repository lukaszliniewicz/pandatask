<?php

/**
 * Disposable, real-WordPress workflow integration checks.
 *
 * Run with WP-CLI inside the harness created by
 * scripts/test-workflow-integration.sh. The test uses only synthetic users and
 * the disposable database supplied by that harness.
 */

use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Setup\DatabaseLifecycle;

function pandatask_workflow_fail( $message ) {
    throw new RuntimeException( (string) $message );
}

function pandatask_workflow_assert( $condition, $message ) {
    if ( ! $condition ) {
        pandatask_workflow_fail( $message );
    }
}

function pandatask_workflow_value( $value, $key, $default = null ) {
    if ( is_array( $value ) && array_key_exists( $key, $value ) ) {
        return $value[ $key ];
    }

    if ( is_object( $value ) && isset( $value->{$key} ) ) {
        return $value->{$key};
    }

    return $default;
}

function pandatask_workflow_db_check( $context ) {
    global $wpdb;

    if ( ! empty( $wpdb->last_error ) ) {
        pandatask_workflow_fail( $context . ': wpdb error: ' . $wpdb->last_error );
    }
}

function pandatask_workflow_db_var( $sql, $context = 'get_var' ) {
    global $wpdb;

    $wpdb->last_error = '';
    $result = $wpdb->get_var( $sql );
    pandatask_workflow_db_check( $context );

    return $result;
}

function pandatask_workflow_db_row( $sql, $context = 'get_row' ) {
    global $wpdb;

    $wpdb->last_error = '';
    $result = $wpdb->get_row( $sql );
    pandatask_workflow_db_check( $context );

    return $result;
}

function pandatask_workflow_request( $method, $path, array $params = array(), $json_body = false ) {
    $request = new WP_REST_Request( $method, $path );

    if ( $json_body ) {
        $request->set_header( 'Content-Type', 'application/json' );
        $request->set_body( wp_json_encode( $params ) );
    } else {
        foreach ( $params as $key => $value ) {
            $request->set_param( $key, $value );
        }

        if ( in_array( strtoupper( $method ), array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) {
            $request->set_body_params( $params );
        } else {
            $request->set_query_params( $params );
        }
    }

    $response = rest_do_request( $request );
    if ( is_wp_error( $response ) ) {
        $data = $response->get_error_data();
        $status = is_array( $data ) ? (int) ( $data['status'] ?? 500 ) : 500;

        return array(
            'status' => $status,
            'data'   => array(
                'code'    => $response->get_error_code(),
                'message' => $response->get_error_message(),
            ),
        );
    }

    return array(
        'status' => (int) $response->get_status(),
        'data'   => $response->get_data(),
    );
}

function pandatask_workflow_expect( $label, $method, $path, array $params, $expected_status, $json_body = false ) {
    $result = pandatask_workflow_request( $method, $path, $params, $json_body );
    pandatask_workflow_assert(
        (int) $expected_status === (int) $result['status'],
        $label . ': expected HTTP ' . $expected_status . ', got HTTP ' . $result['status'] . ' ' . wp_json_encode( $result['data'] )
    );

    return $result['data'];
}

function pandatask_workflow_task_id( $data ) {
    $task = pandatask_workflow_value( $data, 'task' );
    return (int) pandatask_workflow_value( $task, 'id', pandatask_workflow_value( $data, 'id', 0 ) );
}

function pandatask_workflow_status( $statuses, $key ) {
    foreach ( (array) $statuses as $status ) {
        if ( (string) pandatask_workflow_value( $status, 'key', '' ) === (string) $key ) {
            return $status;
        }
    }

    return null;
}

function pandatask_workflow_task_names( $tasks ) {
    $names = array();

    foreach ( (array) $tasks as $task ) {
        $names[] = (string) pandatask_workflow_value( $task, 'name', '' );
    }

    return $names;
}

function pandatask_workflow_date( $days = 0 ) {
    return ( new DateTimeImmutable( wp_date( 'Y-m-d' ) ) )->modify( ( $days >= 0 ? '+' : '' ) . (int) $days . ' days' )->format( 'Y-m-d' );
}

try {
    global $wpdb;

    pandatask_workflow_assert( defined( 'ABSPATH' ), 'WordPress is not bootstrapped.' );
    pandatask_workflow_assert(
        '1' === getenv( 'PANDATASK_SYNTHETIC_WORKFLOW_TEST' ) && 'pandatask_test' === DB_NAME,
        'Refusing to run outside the disposable synthetic database harness.'
    );
    pandatask_workflow_assert( class_exists( DatabaseLifecycle::class ), 'Pandatask classes are not loaded.' );

    // Keep every notification path inside the disposable fixture.
    add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );

    $admin = get_user_by( 'login', 'pandatask_test_admin' );
    $subscriber = get_user_by( 'login', 'pandatask_test_subscriber' );
    pandatask_workflow_assert( $admin && $subscriber, 'Synthetic users are missing.' );

    $admin_id = (int) $admin->ID;
    $subscriber_id = (int) $subscriber->ID;
    $board = 'user_' . $admin_id;
    $statuses_path = '/pandatask/v1/boards/' . $board . '/statuses';
    $tasks_path = '/pandatask/v1/boards/' . $board . '/tasks';
    $past = pandatask_workflow_date( -1 );
    $prefix = DatabaseContext::getDbPrefix();
    $tasks_table = $prefix . 'tasks';
    $categories_table = $prefix . 'categories';
    $statuses_table = $prefix . 'task_statuses';

    wp_set_current_user( $admin_id );
    foreach ( array( 'omitted' => array(), 'active' => array( 'archived' => false ), 'archived' => array( 'archived' => true ) ) as $case => $archive_params ) {
        $expected_archive = 'archived' === $case ? 1 : 0;
        $archive_name = 'Archive creation ' . $case;
        $archive_data = pandatask_workflow_expect(
            'create task with archive state ' . $case,
            'POST',
            $tasks_path,
            array_merge( array( 'name' => $archive_name, 'status' => 'pending', 'priority' => 4 ), $archive_params ),
            201
        );
        $archive_id = pandatask_workflow_task_id( $archive_data );
        $archive_task = pandatask_workflow_value( $archive_data, 'task' );
        pandatask_workflow_assert( $archive_id > 0 && $expected_archive === (int) pandatask_workflow_value( $archive_task, 'archived', -1 ), 'Create response lost archive state for ' . $case . '.' );
        $archive_read = pandatask_workflow_expect( 'read created archive state ' . $case, 'GET', '/pandatask/v1/tasks/' . $archive_id, array(), 200 );
        $archive_read_task = pandatask_workflow_value( $archive_read, 'task' );
        pandatask_workflow_assert( $expected_archive === (int) pandatask_workflow_value( $archive_read_task, 'archived', -1 ), 'Task read lost archive state for ' . $case . '.' );
        $archive_row = pandatask_workflow_db_row( $wpdb->prepare( "SELECT archived, status, priority FROM {$tasks_table} WHERE id = %d", $archive_id ), 'created archive state readback' );
        pandatask_workflow_assert( $archive_row && $expected_archive === (int) $archive_row->archived && 'pending' === $archive_row->status && 4 === (int) $archive_row->priority, 'Stored archive state or unrelated metadata is incorrect for ' . $case . '.' );
        foreach ( array( 0, 1 ) as $archive_filter ) {
            $archive_list = pandatask_workflow_expect( 'list archive state ' . $archive_filter, 'GET', $tasks_path, array( 'archived' => $archive_filter, 'status_filter' => 'all' ), 200 );
            $archive_names = pandatask_workflow_task_names( pandatask_workflow_value( $archive_list, 'tasks', array() ) );
            pandatask_workflow_assert( ( $archive_filter === $expected_archive ) === in_array( $archive_name, $archive_names, true ), 'Created task appeared in the wrong archive listing for ' . $case . '.' );
        }
    }
    echo "PASS task creation archive flag persists through response, readback, database and filtered lists\n";

    $status_data = pandatask_workflow_expect( 'admin reads default statuses', 'GET', $statuses_path, array(), 200 );
    $statuses = pandatask_workflow_value( $status_data, 'statuses', array() );
    pandatask_workflow_assert( 5 === count( $statuses ), 'A fresh board must expose five logical default statuses.' );
    pandatask_workflow_assert(
        array( 'pending', 'in-progress', 'blocked', 'deferred', 'done' ) === array_map(
            static function ( $status ) { return (string) pandatask_workflow_value( $status, 'key', '' ); },
            $statuses
        ),
        'Default status keys are incomplete or out of order.'
    );
    pandatask_workflow_assert(
        0 === (int) pandatask_workflow_db_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$statuses_table} WHERE board_name = %s", $board ), 'default status row count' ),
        'Reading logical defaults must not insert status rows.'
    );
    echo "PASS admin default status read without materialization\n";

    wp_set_current_user( $subscriber_id );
    pandatask_workflow_expect( 'subscriber reads another user status board', 'GET', $statuses_path, array(), 403 );
    pandatask_workflow_expect( 'subscriber mutates another user status board', 'POST', $statuses_path, array( 'label' => 'Forbidden', 'color' => '#123456' ), 403 );
    echo "PASS subscriber cannot read or mutate another user's board\n";

    wp_set_current_user( $admin_id );
    $created_status = pandatask_workflow_expect( 'admin creates custom status', 'POST', $statuses_path, array( 'label' => 'In review', 'color' => '#123456' ), 201 );
    $custom = pandatask_workflow_value( $created_status, 'status' );
    $custom_key = (string) pandatask_workflow_value( $custom, 'key', '' );
    pandatask_workflow_assert( 'in-review' === $custom_key, 'Custom status key must be generated from its label.' );
    pandatask_workflow_assert( 1 === (int) pandatask_workflow_value( $custom, 'version', 0 ), 'Custom status must start at version one.' );

    $updated_status = pandatask_workflow_expect(
        'admin updates custom status',
        'POST',
        $statuses_path . '/' . $custom_key,
        array( 'expected_version' => 1, 'label' => 'Reviewing', 'color' => '#654321' ),
        200
    );
    $updated_custom = pandatask_workflow_value( $updated_status, 'status' );
    pandatask_workflow_assert( 2 === (int) pandatask_workflow_value( $updated_custom, 'version', 0 ), 'Status update must increment the revision.' );

    pandatask_workflow_expect(
        'stale custom status update conflicts',
        'POST',
        $statuses_path . '/' . $custom_key,
        array( 'expected_version' => 1, 'label' => 'Stale', 'color' => '#ffffff' ),
        409
    );
    $after_stale = pandatask_workflow_expect( 'status values survive stale update', 'GET', $statuses_path, array(), 200 );
    $after_stale_custom = pandatask_workflow_status( pandatask_workflow_value( $after_stale, 'statuses', array() ), $custom_key );
    pandatask_workflow_assert( 'Reviewing' === pandatask_workflow_value( $after_stale_custom, 'label' ), 'Stale update changed the status label.' );
    pandatask_workflow_assert( '#654321' === pandatask_workflow_value( $after_stale_custom, 'color' ), 'Stale update changed the status color.' );
    pandatask_workflow_assert( 2 === (int) pandatask_workflow_value( $after_stale_custom, 'version', 0 ), 'Stale update changed the status revision.' );
    echo "PASS custom status versioning and stale-write protection\n";

    foreach ( array( 'pending', 'in-progress', 'done' ) as $protected_key ) {
        pandatask_workflow_expect(
            'protected status cannot be archived: ' . $protected_key,
            'POST',
            $statuses_path . '/' . $protected_key,
            array( 'expected_version' => 0, 'is_active' => false ),
            422
        );
    }

    $custom_task_data = pandatask_workflow_expect(
        'create task in active custom status',
        'POST',
        $tasks_path,
        array( 'name' => 'Archived custom status task', 'status' => $custom_key, 'deadline' => $past ),
        201
    );
    $custom_task_id = pandatask_workflow_task_id( $custom_task_data );
    pandatask_workflow_assert( $custom_task_id > 0, 'Custom status task ID is missing.' );

    $pending_transition_data = pandatask_workflow_expect(
        'create pending transition fixture',
        'POST',
        $tasks_path,
        array( 'name' => 'Archived status transition fixture', 'status' => 'pending' ),
        201
    );
    $pending_transition_id = pandatask_workflow_task_id( $pending_transition_data );
    pandatask_workflow_assert( $pending_transition_id > 0, 'Transition fixture task ID is missing.' );

    $archived_custom_data = pandatask_workflow_expect(
        'archive custom status',
        'POST',
        $statuses_path . '/' . $custom_key,
        array( 'expected_version' => 2, 'is_active' => false ),
        200
    );
    $archived_custom = pandatask_workflow_value( $archived_custom_data, 'status' );
    pandatask_workflow_assert( false === (bool) pandatask_workflow_value( $archived_custom, 'is_active', true ), 'Custom status was not archived.' );

    pandatask_workflow_expect( 'archive current custom-status task', 'POST', '/pandatask/v1/tasks/' . $custom_task_id, array( 'archived' => true ), 200 );
    pandatask_workflow_expect( 'edit metadata on archived custom-status task', 'POST', '/pandatask/v1/tasks/' . $custom_task_id, array( 'name' => 'Archived custom status task edited' ), 200 );
    $archived_task = pandatask_workflow_db_row( $wpdb->prepare( "SELECT status, archived, name FROM {$tasks_table} WHERE id = %d", $custom_task_id ), 'archived task readback' );
    pandatask_workflow_assert( $archived_task && $custom_key === $archived_task->status && 1 === (int) $archived_task->archived, 'Archived task did not retain its custom status.' );
    pandatask_workflow_assert( 'Archived custom status task edited' === $archived_task->name, 'Archived task metadata edit did not persist.' );
    pandatask_workflow_expect( 'new task cannot use archived status', 'POST', $tasks_path, array( 'name' => 'Rejected archived status task', 'status' => $custom_key ), 422 );
    pandatask_workflow_expect( 'existing task cannot transition into archived status', 'POST', '/pandatask/v1/tasks/' . $pending_transition_id, array( 'status' => $custom_key ), 422 );
    echo "PASS custom status archive rules and archived-task metadata editing\n";

    $pending_open_data = pandatask_workflow_expect( 'create overdue pending task', 'POST', $tasks_path, array( 'name' => 'Overdue pending task', 'status' => 'pending', 'deadline' => $past ), 201 );
    $blocked_open_data = pandatask_workflow_expect( 'create overdue blocked task', 'POST', $tasks_path, array( 'name' => 'Overdue blocked task', 'status' => 'blocked', 'deadline' => $past ), 201 );
    $deferred_open_data = pandatask_workflow_expect( 'create overdue deferred task', 'POST', $tasks_path, array( 'name' => 'Overdue deferred task', 'status' => 'deferred', 'deadline' => $past ), 201 );

    $open_custom_status_data = pandatask_workflow_expect( 'create active custom listing status', 'POST', $statuses_path, array( 'label' => 'Ready for QA', 'color' => '#098765' ), 201 );
    $open_custom = pandatask_workflow_value( $open_custom_status_data, 'status' );
    $open_custom_key = (string) pandatask_workflow_value( $open_custom, 'key', '' );
    pandatask_workflow_assert( '' !== $open_custom_key, 'Active listing custom status key is missing.' );
    $custom_label = (string) pandatask_workflow_value( $updated_custom, 'label', '' );
    $open_custom_label = (string) pandatask_workflow_value( $open_custom, 'label', '' );
    pandatask_workflow_assert( '' !== $custom_label && '' !== $open_custom_label && $custom_key !== $open_custom_key, 'Duplicate-label index fixture statuses are incomplete.' );
    $previous_suppress_errors = $wpdb->suppress_errors( true );
    $wpdb->last_error = '';
    $duplicate_label_result = $wpdb->query(
        $wpdb->prepare(
            "UPDATE {$statuses_table} SET label = %s WHERE board_name = %s AND status_key = %s",
            $open_custom_label,
            $board,
            $custom_key
        )
    );
    $duplicate_label_error = $wpdb->last_error;
    $wpdb->suppress_errors( $previous_suppress_errors );
    $duplicate_label_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$statuses_table} WHERE board_name = %s AND label = %s", $board, $open_custom_label ) );
    if ( false !== $duplicate_label_result ) {
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$statuses_table} SET label = %s WHERE board_name = %s AND status_key = %s",
                $custom_label,
                $board,
                $custom_key
            )
        );
    }
    $wpdb->last_error = '';
    pandatask_workflow_assert( false === $duplicate_label_result && '' !== $duplicate_label_error && 1 === $duplicate_label_count, 'Database must reject duplicate status labels within one board.' );
    echo "PASS database unique board status label enforcement\n";
    $open_custom_task_data = pandatask_workflow_expect( 'create overdue active custom task', 'POST', $tasks_path, array( 'name' => 'Overdue custom task', 'status' => $open_custom_key, 'deadline' => $past ), 201 );
    $done_task_data = pandatask_workflow_expect( 'create overdue done task', 'POST', $tasks_path, array( 'name' => 'Overdue done task', 'status' => 'done', 'deadline' => $past ), 201 );
    pandatask_workflow_assert( pandatask_workflow_task_id( $pending_open_data ) > 0 && pandatask_workflow_task_id( $blocked_open_data ) > 0 && pandatask_workflow_task_id( $deferred_open_data ) > 0 && pandatask_workflow_task_id( $open_custom_task_data ) > 0 && pandatask_workflow_task_id( $done_task_data ) > 0, 'Workflow listing fixture task IDs are missing.' );

    $default_tasks_data = pandatask_workflow_expect( 'board task read defaults to open', 'GET', $tasks_path, array(), 200 );
    $default_tasks = pandatask_workflow_value( $default_tasks_data, 'tasks', array() );
    $default_names = pandatask_workflow_task_names( $default_tasks );
    foreach ( array( 'Overdue pending task', 'Overdue blocked task', 'Overdue deferred task', 'Overdue custom task' ) as $expected_name ) {
        pandatask_workflow_assert( in_array( $expected_name, $default_names, true ), 'Default open task read omitted ' . $expected_name . '.' );
    }
    pandatask_workflow_assert( ! in_array( 'Overdue done task', $default_names, true ), 'Default open task read included a done task.' );

    $missed_data = pandatask_workflow_expect( 'missed deadline reads all non-done statuses', 'GET', $tasks_path, array( 'status_filter' => 'missed_deadline' ), 200 );
    $missed_names = pandatask_workflow_task_names( pandatask_workflow_value( $missed_data, 'tasks', array() ) );
    foreach ( array( 'Overdue pending task', 'Overdue blocked task', 'Overdue deferred task', 'Overdue custom task' ) as $expected_name ) {
        pandatask_workflow_assert( in_array( $expected_name, $missed_names, true ), 'Missed-deadline read omitted ' . $expected_name . '.' );
    }
    pandatask_workflow_assert( ! in_array( 'Overdue done task', $missed_names, true ), 'Missed-deadline read included a done task.' );
    echo "PASS board open and missed-deadline task filters\n";

    wp_set_current_user( $subscriber_id );
    pandatask_workflow_expect( 'subscriber cannot read another user task board', 'GET', $tasks_path, array(), 403 );
    pandatask_workflow_expect( 'subscriber cannot mutate another user task', 'POST', '/pandatask/v1/tasks/' . $pending_transition_id, array( 'name' => 'Unauthorized edit' ), 403 );
    wp_set_current_user( $admin_id );

    $categories_path = '/pandatask/v1/boards/' . $board . '/categories';
    $seed_path = $categories_path . '/defaults';
    $seed_one = pandatask_workflow_expect( 'seed suggested categories', 'POST', $seed_path, array(), 200 );
    $seed_count_one = (int) pandatask_workflow_value( $seed_one, 'created_count', -1 );
    pandatask_workflow_assert( 6 === $seed_count_one, 'First category seed should create six missing categories.' );
    $seed_two = pandatask_workflow_expect( 'repeat suggested category seed', 'POST', $seed_path, array(), 200 );
    pandatask_workflow_assert( 0 === (int) pandatask_workflow_value( $seed_two, 'created_count', -1 ), 'Repeated category seed should create no duplicates.' );
    pandatask_workflow_assert( 6 === (int) pandatask_workflow_db_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$categories_table} WHERE board_name = %s", $board ), 'seed category count' ), 'Repeated category seed changed the category count.' );

    $category_data = pandatask_workflow_expect( 'create category for task', 'POST', $categories_path, array( 'name' => 'Integration Category' ), 201 );
    $category = pandatask_workflow_value( $category_data, 'category' );
    $category_id = (int) pandatask_workflow_value( $category, 'id', 0 );
    pandatask_workflow_assert( $category_id > 0, 'Category ID is missing.' );
    $category_task_data = pandatask_workflow_expect( 'create task with category', 'POST', $tasks_path, array( 'name' => 'Category preservation task', 'status' => 'pending', 'category_id' => $category_id ), 201 );
    $category_task_id = pandatask_workflow_task_id( $category_task_data );

    pandatask_workflow_expect( 'rename category', 'POST', '/pandatask/v1/categories/' . $category_id, array( 'board_name' => $board, 'name' => 'Renamed Integration Category' ), 200 );
    $category_task_row = pandatask_workflow_db_row( $wpdb->prepare( "SELECT category_id FROM {$tasks_table} WHERE id = %d", $category_task_id ), 'renamed category task readback' );
    pandatask_workflow_assert( $category_task_row && $category_id === (int) $category_task_row->category_id, 'Renaming a category changed the task category ID.' );
    pandatask_workflow_expect( 'delete category', 'DELETE', '/pandatask/v1/categories/' . $category_id, array( 'board_name' => $board ), 200 );
    $deleted_category_task = pandatask_workflow_db_row( $wpdb->prepare( "SELECT id, category_id FROM {$tasks_table} WHERE id = %d", $category_task_id ), 'deleted category task readback' );
    pandatask_workflow_assert( $deleted_category_task && null === $deleted_category_task->category_id, 'Deleting a category did not clear task category_id.' );
    echo "PASS category seeding, rename preservation, and delete clearing\n";

    $registered_custom_status = pandatask_workflow_status( pandatask_workflow_value( pandatask_workflow_expect( 'read registered custom status before repair', 'GET', $statuses_path, array(), 200 ), 'statuses', array() ), $open_custom_key );
    pandatask_workflow_assert( $registered_custom_status, 'Registered custom status fixture is missing before repair.' );
    $legacy_task_rows = array(
        array( 'name' => 'Legacy valid custom status task', 'status' => 'legacy-custom' ),
        array( 'name' => 'Malformed status task', 'status' => 'malformed status!' ),
        array( 'name' => 'Reserved status task', 'status' => 'open' ),
    );
    $legacy_ids = array();
    foreach ( $legacy_task_rows as $legacy_task ) {
        $inserted = $wpdb->insert(
            $tasks_table,
            array(
                'board_name' => $board,
                'name'       => $legacy_task['name'],
                'creator_id' => $admin_id,
                'status'     => $legacy_task['status'],
                'priority'   => 5,
                'created_at' => gmdate( 'Y-m-d H:i:s' ),
                'updated_at' => gmdate( 'Y-m-d H:i:s' ),
            ),
            array( '%s', '%s', '%d', '%s', '%d', '%s', '%s' )
        );
        pandatask_workflow_db_check( 'insert legacy status fixture' );
        pandatask_workflow_assert( false !== $inserted, 'Could not insert legacy status fixture.' );
        $legacy_ids[ $legacy_task['status'] ] = (int) $wpdb->insert_id;
    }

    pandatask_workflow_assert( true === DatabaseLifecycle::repairData(), 'DatabaseLifecycle::repairData() failed for the upgrade fixture.' );
    $registered_after_repair = pandatask_workflow_db_row( $wpdb->prepare( "SELECT status_key, label, color, is_active, version FROM {$statuses_table} WHERE board_name = %s AND status_key = %s", $board, $open_custom_key ), 'registered custom status repair readback' );
    $legacy_registry_after_repair = pandatask_workflow_db_row( $wpdb->prepare( "SELECT status_key, is_active, version FROM {$statuses_table} WHERE board_name = %s AND status_key = 'legacy-custom'", $board ), 'legacy custom registry repair readback' );
    pandatask_workflow_assert( $registered_after_repair && (string) pandatask_workflow_value( $registered_custom_status, 'label' ) === (string) $registered_after_repair->label && (string) pandatask_workflow_value( $registered_custom_status, 'color' ) === (string) $registered_after_repair->color, 'Registered custom status was not preserved by repair.' );
    pandatask_workflow_assert( $legacy_registry_after_repair && 1 === (int) $legacy_registry_after_repair->is_active && 1 === (int) $legacy_registry_after_repair->version, 'Valid legacy custom status was not registered by repair.' );
    pandatask_workflow_assert( 'legacy-custom' === (string) pandatask_workflow_db_var( $wpdb->prepare( "SELECT status FROM {$tasks_table} WHERE id = %d", $legacy_ids['legacy-custom'] ), 'legacy task status readback' ), 'Valid legacy custom task status was reset.' );
    pandatask_workflow_assert( 'pending' === (string) pandatask_workflow_db_var( $wpdb->prepare( "SELECT status FROM {$tasks_table} WHERE id = %d", $legacy_ids['malformed status!'] ), 'malformed task status readback' ), 'Malformed legacy status was not reset to pending.' );
    pandatask_workflow_assert( 'pending' === (string) pandatask_workflow_db_var( $wpdb->prepare( "SELECT status FROM {$tasks_table} WHERE id = %d", $legacy_ids['open'] ), 'reserved task status readback' ), 'Reserved legacy status was not reset to pending.' );
    echo "PASS upgrade repair preserves and backfills custom statuses\n";

    $null_category_data = pandatask_workflow_expect( 'create category for null clearing fixture', 'POST', $categories_path, array( 'name' => 'Null Clearing Category' ), 201 );
    $null_category = pandatask_workflow_value( $null_category_data, 'category' );
    $null_category_id = (int) pandatask_workflow_value( $null_category, 'id', 0 );
    pandatask_workflow_assert( $null_category_id > 0, 'Null clearing category ID is missing.' );
    $null_clear_data = pandatask_workflow_expect(
        'create fixed metadata clearing fixture',
        'POST',
        $tasks_path,
        array(
            'name' => 'Null metadata clearing task',
            'description' => 'Description survives null clearing.',
            'status' => 'pending',
            'priority' => 4,
            'start_date' => $past,
            'deadline' => $past,
            'category_id' => $null_category_id,
        ),
        201
    );
    $null_clear_id = pandatask_workflow_task_id( $null_clear_data );
    pandatask_workflow_expect( 'clear nullable task fields through REST', 'POST', '/pandatask/v1/tasks/' . $null_clear_id, array( 'deadline' => null, 'category_id' => null ), 200 );
    $null_clear_row = pandatask_workflow_db_row( $wpdb->prepare( "SELECT deadline, category_id, start_date, status, priority, description FROM {$tasks_table} WHERE id = %d", $null_clear_id ), 'null clearing task readback' );
    pandatask_workflow_assert( $null_clear_row && null === $null_clear_row->deadline && null === $null_clear_row->category_id, 'REST null clearing did not clear deadline and category_id.' );
    pandatask_workflow_assert( $null_clear_row && (string) $past === (string) $null_clear_row->start_date && 'pending' === (string) $null_clear_row->status && 4 === (int) $null_clear_row->priority && 'Description survives null clearing.' === (string) $null_clear_row->description, 'REST null clearing changed unrelated task fields.' );
    pandatask_workflow_expect( 'clear nullable start date through REST', 'POST', '/pandatask/v1/tasks/' . $null_clear_id, array( 'start_date' => null ), 200 );
    $null_start_row = pandatask_workflow_db_row( $wpdb->prepare( "SELECT start_date, status, priority, description FROM {$tasks_table} WHERE id = %d", $null_clear_id ), 'null start date readback' );
    pandatask_workflow_assert( $null_start_row && null === $null_start_row->start_date && 'pending' === (string) $null_start_row->status && 4 === (int) $null_start_row->priority && 'Description survives null clearing.' === (string) $null_start_row->description, 'REST null start date clearing changed unrelated task fields.' );
    echo "PASS REST null clearing preserves unrelated task metadata\n";

    $nullable_data = pandatask_workflow_expect(
        'create task with JSON null optional IDs and duration',
        'POST',
        $tasks_path,
        array(
            'name'                      => 'Nullable task schema fixture',
            'status'                    => 'pending',
            'parent_task_id'            => null,
            'deadline_days_after_start' => null,
            'attachment_post_id'        => null,
            'category_id'               => null,
        ),
        201,
        true
    );
    $nullable_id = pandatask_workflow_task_id( $nullable_data );
    pandatask_workflow_assert( $nullable_id > 0 && $nullable_id === (int) pandatask_workflow_value( pandatask_workflow_value( $nullable_data, 'task' ), 'id', 0 ), 'JSON null creation omitted the task receipt.' );
    $nullable_row = pandatask_workflow_db_row( $wpdb->prepare( "SELECT parent_task_id, deadline_days_after_start, attachment_post_id, category_id FROM {$tasks_table} WHERE id = %d", $nullable_id ), 'JSON null task creation readback' );
    pandatask_workflow_assert( $nullable_row && null === $nullable_row->parent_task_id && null === $nullable_row->deadline_days_after_start && null === $nullable_row->attachment_post_id && null === $nullable_row->category_id, 'JSON null task fields were not stored as null.' );

	$fixture_upload = wp_upload_bits( 'pandatask-nullable-task-fixture.txt', null, 'Synthetic task attachment for optional-field acceptance.' );
	pandatask_workflow_assert( empty( $fixture_upload['error'] ) && is_readable( $fixture_upload['file'] ), 'Could not create the readable synthetic task attachment.' );
    $fixture_attachment = wp_insert_attachment( array( 'post_title' => 'Nullable task fixture attachment', 'post_status' => 'inherit', 'post_mime_type' => 'text/plain' ), $fixture_upload['file'], 0, true );
    pandatask_workflow_assert( ! is_wp_error( $fixture_attachment ) && (int) $fixture_attachment > 0, 'Could not create the synthetic Media Library attachment.' );
    $fixture_attachment_path = get_attached_file( (int) $fixture_attachment );
    pandatask_workflow_assert( is_string( $fixture_attachment_path ) && '' !== $fixture_attachment_path && is_readable( $fixture_attachment_path ), 'The synthetic attachment path must remain readable through WordPress metadata.' );
    $attached_data = pandatask_workflow_expect(
        'assign parent, dynamic days and authorized attachment',
        'POST',
        '/pandatask/v1/tasks/' . $nullable_id,
        array( 'parent_task_id' => $null_clear_id, 'deadline_days_after_start' => 3, 'attachment_type' => 'file', 'attachment_post_id' => (int) $fixture_attachment ),
        200,
        true
    );
    $attached_task = pandatask_workflow_value( $attached_data, 'task' );
    pandatask_workflow_assert( $nullable_id === (int) pandatask_workflow_value( $attached_task, 'id', 0 ), 'Nullable task update omitted the task receipt.' );
    $attached_row = pandatask_workflow_db_row( $wpdb->prepare( "SELECT parent_task_id, deadline_days_after_start, attachment_type, attachment_post_id FROM {$tasks_table} WHERE id = %d", $nullable_id ), 'assigned nullable fields readback' );
    pandatask_workflow_assert( $attached_row && (int) $null_clear_id === (int) $attached_row->parent_task_id && 3 === (int) $attached_row->deadline_days_after_start && 'file' === $attached_row->attachment_type && (int) $fixture_attachment === (int) $attached_row->attachment_post_id, 'Valid nullable-field updates did not persist.' );

    $cleared_data = pandatask_workflow_expect(
        'clear parent, dynamic days and file attachment with JSON null',
        'POST',
        '/pandatask/v1/tasks/' . $nullable_id,
        array( 'parent_task_id' => null, 'deadline_days_after_start' => null, 'attachment_type' => '', 'attachment_post_id' => null ),
        200,
        true
    );
    pandatask_workflow_assert( $nullable_id === (int) pandatask_workflow_value( pandatask_workflow_value( $cleared_data, 'task' ), 'id', 0 ), 'Nullable task clear omitted the task receipt.' );
    $cleared_row = pandatask_workflow_db_row( $wpdb->prepare( "SELECT parent_task_id, deadline_days_after_start, attachment_type, attachment_post_id FROM {$tasks_table} WHERE id = %d", $nullable_id ), 'cleared nullable fields readback' );
    pandatask_workflow_assert( $cleared_row && null === $cleared_row->parent_task_id && null === $cleared_row->deadline_days_after_start && '' === (string) $cleared_row->attachment_type && null === $cleared_row->attachment_post_id, 'JSON null clearing left parent, duration or attachment data.' );
    foreach ( array(
        array( 'deadline_days_after_start' => 0 ),
        array( 'deadline_days_after_start' => 'invalid-days' ),
        array( 'parent_task_id' => 'invalid-parent' ),
        array( 'attachment_post_id' => 'invalid-attachment' ),
    ) as $invalid_nullable ) {
        pandatask_workflow_expect( 'reject invalid nonnull task field', 'POST', '/pandatask/v1/tasks/' . $nullable_id, $invalid_nullable, 400, true );
    }
    $after_invalid_row = pandatask_workflow_db_row( $wpdb->prepare( "SELECT parent_task_id, deadline_days_after_start, attachment_type, attachment_post_id FROM {$tasks_table} WHERE id = %d", $nullable_id ), 'invalid nullable fields readback' );
    pandatask_workflow_assert( $cleared_row == $after_invalid_row, 'Invalid nonnull task fields changed stored metadata.' );
    echo "PASS task REST schema accepts JSON null and rejects invalid nonnull optional fields\n";

	$hydration_data = pandatask_workflow_expect(
		'create assignment hydration fixture',
		'POST',
		$tasks_path,
		array(
			'name'               => 'Assignment hydration task',
			'status'             => 'pending',
			'assigned_persons'   => array( $admin_id, $subscriber_id ),
			'supervisor_persons' => array( $subscriber_id ),
		),
		201
	);
	$hydration_id = pandatask_workflow_task_id( $hydration_data );
	$repository   = new \Pandatask\Infrastructure\Persistence\TaskRepository();
	$hydrated     = $repository->findById( $hydration_id );
	pandatask_workflow_assert( $hydrated && array( (string) $admin_id, (string) $subscriber_id ) === $hydrated->assigned_user_ids, 'Real WordPress assignee IDs must be ordered strings.' );
	pandatask_workflow_assert( array( (string) $subscriber_id ) === $hydrated->supervisor_user_ids, 'Real WordPress supervisor IDs must be ordered strings.' );
	foreach ( $hydrated->assigned_users as $user_projection ) {
		$user = get_userdata( (int) $user_projection->id );
		pandatask_workflow_assert( $user && $user->display_name === $user_projection->name, 'Assignment names must come from WordPress users.' );
		pandatask_workflow_assert( get_avatar_url( (int) $user_projection->id, array( 'size' => 24, 'default' => 'mystery' ) ) === $user_projection->avatar, 'Assignment avatars must retain the WordPress options.' );
	}
	$collection_task = null;
	foreach ( $repository->findForBoard( $board ) as $board_task ) {
		if ( $hydration_id === (int) $board_task->id ) {
			$collection_task = $board_task;
			break;
		}
	}
	pandatask_workflow_assert( $collection_task && $hydrated->assigned_users == $collection_task->assigned_users && $hydrated->supervisor_users == $collection_task->supervisor_users, 'Single and collection reads must have matching assignment projections.' );
	pandatask_workflow_assert( null === $collection_task->category_name && null === $collection_task->start_date && null === $collection_task->deadline, 'Hydration must retain absent category and date fields.' );
	$updated_user = wp_update_user( array( 'ID' => $subscriber_id, 'display_name' => 'Updated synthetic assignee' ) );
	pandatask_workflow_assert( ! is_wp_error( $updated_user ), 'Synthetic user update failed.' );
	$refreshed = $repository->findById( $hydration_id );
	pandatask_workflow_assert( 'Updated synthetic assignee' === $refreshed->assigned_users[1]->name && 'Updated synthetic assignee' === $refreshed->supervisor_users[0]->name, 'A second repository read must not retain an earlier user projection.' );
	echo "PASS real WordPress assignment hydration, collection parity and fresh user projections\n";
} catch ( Throwable $exception ) {
    fwrite( STDERR, 'WORKFLOW TEST FAILURE: ' . $exception->getMessage() . PHP_EOL );
    exit( 1 );
}
