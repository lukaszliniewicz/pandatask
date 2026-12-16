<?php

/**
 * Disposable, real-WordPress private-note integration checks.
 *
 * Run with WP-CLI inside the harness created by
 * scripts/test-private-note-integration.sh.
 */

use Pandatask\Application\Task\TaskService;
use Pandatask\Infrastructure\Persistence\DatabaseContext;

function pandatask_private_note_test_fail( $message ) {
    throw new RuntimeException( (string) $message );
}

function pandatask_private_note_test_assert( $condition, $message ) {
    if ( ! $condition ) {
        pandatask_private_note_test_fail( $message );
    }
}

function pandatask_private_note_test_db_check( $context ) {
    global $wpdb;

    if ( ! empty( $wpdb->last_error ) ) {
        pandatask_private_note_test_fail( $context . ': wpdb error' );
    }
}

function pandatask_private_note_test_db_var( $sql, $context = 'database read' ) {
    global $wpdb;

    $wpdb->last_error = '';
    $result = $wpdb->get_var( $sql );
    pandatask_private_note_test_db_check( $context );

    return $result;
}

function pandatask_private_note_test_db_row( $sql, $context = 'database row read' ) {
    global $wpdb;

    $wpdb->last_error = '';
    $result = $wpdb->get_row( $sql );
    pandatask_private_note_test_db_check( $context );

    return $result;
}

function pandatask_private_note_test_db_results( $sql, $context = 'database result read' ) {
    global $wpdb;

    $wpdb->last_error = '';
    $result = $wpdb->get_results( $sql );
    pandatask_private_note_test_db_check( $context );

    return (array) $result;
}

function pandatask_private_note_test_status( $response ) {
    if ( is_wp_error( $response ) ) {
        $data = $response->get_error_data();

        return is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
    }

    return method_exists( $response, 'get_status' ) ? (int) $response->get_status() : 0;
}

function pandatask_private_note_test_headers( $response ) {
    if ( is_wp_error( $response ) ) {
        $data = $response->get_error_data();

        return is_array( $data ) && is_array( $data['headers'] ?? null ) ? $data['headers'] : array();
    }

    return method_exists( $response, 'get_headers' ) ? (array) $response->get_headers() : array();
}

function pandatask_private_note_test_header( $response, $name ) {
    foreach ( pandatask_private_note_test_headers( $response ) as $key => $value ) {
        if ( strtolower( (string) $key ) === strtolower( $name ) ) {
            return (string) $value;
        }
    }

    return '';
}

function pandatask_private_note_test_require_no_store( $response, $label ) {
    $cache_control = strtolower( pandatask_private_note_test_header( $response, 'Cache-Control' ) );
    $response_kind = is_object( $response ) ? get_class( $response ) : gettype( $response );

    pandatask_private_note_test_assert(
        false !== strpos( $cache_control, 'private' ) && false !== strpos( $cache_control, 'no-store' ),
        $label . ': final response did not carry private, no-store (type: ' . $response_kind . '; headers: ' . implode( ',', array_keys( pandatask_private_note_test_headers( $response ) ) ) . ')'
    );
}

function pandatask_private_note_test_expect_status( $response, $expected, $label, $no_store = false ) {
    pandatask_private_note_test_db_check( $label );
    $actual = pandatask_private_note_test_status( $response );

    pandatask_private_note_test_assert( $expected === $actual, $label . ': expected HTTP ' . $expected . ', got ' . $actual );

    if ( $no_store ) {
        pandatask_private_note_test_require_no_store( $response, $label );
    }

    return $response;
}

function pandatask_private_note_test_payload( $response ) {
    return is_wp_error( $response ) || ! method_exists( $response, 'get_data' ) ? array() : $response->get_data();
}

function pandatask_private_note_test_error_code( $response ) {
    if ( is_wp_error( $response ) ) {
        return (string) $response->get_error_code();
    }

    $payload = pandatask_private_note_test_payload( $response );

    return is_array( $payload ) ? (string) ( $payload['code'] ?? '' ) : '';
}

function pandatask_private_note_test_dispatch( $method, $path, array $body = array(), array $headers = array() ) {
    if ( 0 === did_action( 'rest_api_init' ) ) {
        do_action( 'rest_api_init' );
    }

    $request = new WP_REST_Request( strtoupper( $method ), $path );

    if ( 'GET' === strtoupper( $method ) ) {
        $request->set_query_params( $body );
    } elseif ( ! empty( $body ) ) {
        $request->set_body( wp_json_encode( $body ) );
        $request->set_header( 'Content-Type', 'application/json' );
    }

    foreach ( $headers as $name => $value ) {
        $request->set_header( $name, $value );
    }

    $server = rest_get_server();
    $response = rest_do_request( $request );
    // rest_do_request() dispatches callbacks but does not run the final
    // rest_post_dispatch stage that WP_REST_Server::serve_request() applies
    // to an HTTP response. Apply that stage explicitly so this harness checks
    // the actual final response headers for success and permission errors.
    $response = apply_filters( 'rest_post_dispatch', $response, $server, $request );
    pandatask_private_note_test_db_check( 'REST ' . strtoupper( $method ) . ' ' . $path );

    return $response;
}

function pandatask_private_note_test_call( $label, callable $callable ) {
    global $wpdb;

    $wpdb->last_error = '';

    try {
        $result = $callable();
    } catch ( Throwable $exception ) {
        pandatask_private_note_test_fail( $label . ': ' . $exception->getMessage() );
    }

    pandatask_private_note_test_db_check( $label );

    if ( is_wp_error( $result ) ) {
        pandatask_private_note_test_fail( $label . ': unexpected WP_Error ' . $result->get_error_code() );
    }

    return $result;
}

function pandatask_private_note_test_user_id( $login ) {
    $user = get_user_by( 'login', $login );

    pandatask_private_note_test_assert( $user, 'Synthetic user is missing: ' . $login );

    return (int) $user->ID;
}

function pandatask_private_note_test_note_path( $task_id ) {
    return '/pandatask/v1/tasks/' . (int) $task_id . '/private-note';
}

function pandatask_private_note_test_note_payload( $payload ) {
    return array(
        'content'                 => (string) ( $payload['content'] ?? '' ),
        'share_with_assignees'    => (bool) ( $payload['share_with_assignees'] ?? false ),
        'share_with_supervisors'  => (bool) ( $payload['share_with_supervisors'] ?? false ),
        'expected_version'        => (int) ( $payload['expected_version'] ?? -1 ),
    );
}

function pandatask_private_note_test_note_update( $task_id, array $payload, $method = 'PATCH', array $headers = array() ) {
    return pandatask_private_note_test_dispatch( $method, pandatask_private_note_test_note_path( $task_id ), $payload, $headers );
}

function pandatask_private_note_test_private_note_row( $task_id ) {
    global $wpdb;

    $table = DatabaseContext::getDbPrefix() . 'task_private_notes';

    return pandatask_private_note_test_db_row(
        $wpdb->prepare( "SELECT task_id, owner_user_id, content, version FROM {$table} WHERE task_id = %d", (int) $task_id ),
        'private note read'
    );
}

function pandatask_private_note_test_idempotency_replay_count() {
    global $wpdb;

    $table = $wpdb->options;

    return (int) pandatask_private_note_test_db_var(
        "SELECT COUNT(*) FROM {$table} WHERE option_name LIKE '_transient_pandatask_idem_%'",
        'idempotency replay count'
    );
}

function pandatask_private_note_test_assert_note_envelope( $response, $expected_task_id, $expected_version, $expected_owner, $expected_content, $label ) {
    $payload = pandatask_private_note_test_payload( $response );
    $note    = $payload['private_note'] ?? array();

    pandatask_private_note_test_assert( $expected_task_id === (int) ( $note['task_id'] ?? 0 ), $label . ': wrong stable task ID' );
    pandatask_private_note_test_assert( $expected_version === (int) ( $note['version'] ?? -1 ), $label . ': wrong note version' );
    pandatask_private_note_test_assert( $expected_owner === (int) ( $note['owner_user_id'] ?? 0 ), $label . ': wrong note owner' );
    pandatask_private_note_test_assert( $expected_content === (string) ( $note['content'] ?? '' ), $label . ': wrong note replacement' );

    return $payload;
}

function pandatask_private_note_test_assert_no_sentinel( $value, $sentinel, $label ) {
    pandatask_private_note_test_assert( false === strpos( serialize( $value ), $sentinel ), $label . ': private-note sentinel leaked' );
}

try {
    global $wpdb;

    pandatask_private_note_test_assert( defined( 'ABSPATH' ), 'WordPress is not bootstrapped.' );
    pandatask_private_note_test_assert(
        '1' === getenv( 'PANDATASK_SYNTHETIC_PRIVATE_NOTE_TEST' ) && 'pandatask_test' === DB_NAME,
        'Refusing to run outside the disposable synthetic database harness.'
    );
    pandatask_private_note_test_assert( class_exists( TaskService::class ), 'Pandatask classes are not loaded.' );

    // Vanilla WordPress has no mail/external integration. Keep this fixture
    // wholly local even when the plugin has notification hooks enabled.
    add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );

    $admin_id    = pandatask_private_note_test_user_id( 'pandatask_test_admin' );
    $creator_id  = pandatask_private_note_test_user_id( 'pandatask_test_creator' );
    $assignee_id = pandatask_private_note_test_user_id( 'pandatask_test_assignee' );
    $supervisor_id = pandatask_private_note_test_user_id( 'pandatask_test_supervisor' );
    $reader_id   = pandatask_private_note_test_user_id( 'pandatask_test_board_reader' );
    $unrelated_id = pandatask_private_note_test_user_id( 'pandatask_test_unrelated' );
    $editor_id   = pandatask_private_note_test_user_id( 'pandatask_test_editor' );
    $phase       = (string) ( $args[0] ?? 'main' );
    $tasks_table = DatabaseContext::getDbPrefix() . 'tasks';
    $notes_table = DatabaseContext::getDbPrefix() . 'task_private_notes';
    $audit_table = DatabaseContext::getDbPrefix() . 'task_private_note_audit';

    if ( 'race-create' === $phase ) {
        wp_set_current_user( $creator_id );
        $race_board = 'staff';
        $race_task_id = (int) pandatask_private_note_test_call( 'create concurrent task', function () use ( $race_board ) {
            return ( new TaskService() )->createTask(
                array(
                    'board_name'         => $race_board,
                    'name'               => 'Synthetic private-note concurrency fixture',
                    'description'        => '',
                    'status'             => 'pending',
                    'priority'           => 5,
                    'task_type'          => 'task',
                    'assigned_persons'   => array(),
                    'supervisor_persons' => array(),
                    'predecessors'       => array(),
                )
            );
        } );
        $created = pandatask_private_note_test_expect_status(
            pandatask_private_note_test_note_update(
                $race_task_id,
                array(
                    'content'                => 'PRIVATE_RACE_INITIAL',
                    'share_with_assignees'   => true,
                    'share_with_supervisors' => true,
                    'expected_version'       => 0,
                ),
                'POST'
            ),
            200,
            'create concurrent note',
            true
        );
        pandatask_private_note_test_assert( 1 === (int) ( pandatask_private_note_test_payload( $created )['private_note']['version'] ?? 0 ), 'Concurrent fixture did not create version one.' );
        update_option(
            'pandatask_test_private_note_race',
            array( 'task_id' => $race_task_id, 'creator_id' => $creator_id, 'release_at' => microtime( true ) + 2 ),
            false
        );
        pandatask_private_note_test_db_check( 'save concurrency fixture' );
        echo "PASS private-note concurrency fixture created\n";
        return;
    }

    if ( 'race-worker' === $phase ) {
        $race = get_option( 'pandatask_test_private_note_race' );
        pandatask_private_note_test_assert( is_array( $race ) && ! empty( $race['task_id'] ), 'Concurrent fixture is missing.' );
        while ( microtime( true ) < (float) $race['release_at'] ) {
            usleep( 10000 );
        }
        wp_set_current_user( (int) $race['creator_id'] );
        $worker = 'one' === (string) ( $args[1] ?? '' ) ? 'ONE' : 'TWO';
        $response = pandatask_private_note_test_note_update(
            (int) $race['task_id'],
            array(
                'content'                => 'PRIVATE_RACE_' . $worker,
                'share_with_assignees'   => true,
                'share_with_supervisors' => true,
                'expected_version'       => 1,
            )
        );
        $status = pandatask_private_note_test_status( $response );
        pandatask_private_note_test_require_no_store( $response, 'concurrent worker' );
        if ( 200 === $status ) {
            echo "PASS race worker success\n";
            return;
        }
        if ( 409 === $status ) {
            echo "PASS race worker conflict\n";
            return;
        }
        pandatask_private_note_test_fail( 'Concurrent worker returned an unexpected status.' );
    }

    if ( 'race-verify' === $phase ) {
        $race = get_option( 'pandatask_test_private_note_race' );
        pandatask_private_note_test_assert( is_array( $race ) && ! empty( $race['task_id'] ), 'Concurrent fixture is missing at verification.' );
        $note = pandatask_private_note_test_private_note_row( (int) $race['task_id'] );
        pandatask_private_note_test_assert( $note && 2 === (int) $note->version, 'Concurrent compare-and-set did not store version two.' );
        pandatask_private_note_test_assert( in_array( (string) $note->content, array( 'PRIVATE_RACE_ONE', 'PRIVATE_RACE_TWO' ), true ), 'Concurrent compare-and-set stored an unexpected content.' );
        pandatask_private_note_test_assert(
            2 === (int) pandatask_private_note_test_db_var(
                $wpdb->prepare( "SELECT COUNT(*) FROM {$audit_table} WHERE task_id = %d", (int) $race['task_id'] ),
                'concurrent audit count'
            ),
            'Concurrent update did not add exactly one audit row.'
        );
        delete_option( 'pandatask_test_private_note_race' );
        echo "PASS private-note compare-and-set race stores one success, one 409, version two, and one extra audit\n";
        return;
    }

    pandatask_private_note_test_assert( 'main' === $phase, 'Unknown private-note integration phase.' );
    $board = 'user_' . $creator_id;
    $task_service = new TaskService();
    wp_set_current_user( $creator_id );
    $task_id = (int) pandatask_private_note_test_call( 'create private-note task', function () use ( $board, $assignee_id, $reader_id, $supervisor_id ) {
        return ( new TaskService() )->createTask(
            array(
                'board_name'         => $board,
                'name'               => 'Synthetic private-note integration task',
                'description'        => 'Ordinary task description only.',
                'status'             => 'pending',
                'priority'           => 5,
                'task_type'          => 'task',
                'assigned_persons'   => array( $assignee_id, $reader_id ),
                'supervisor_persons' => array( $supervisor_id ),
                'predecessors'       => array(),
            )
        );
    } );
    pandatask_private_note_test_assert( $task_id > 0, 'TaskService returned no private-note task ID.' );
    $note_path = pandatask_private_note_test_note_path( $task_id );
    $mixed_note_path = '/pandatask/v1/TASKS/' . $task_id . '/PRIVATE-NOTE';

    $virtual = pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', $note_path ), 200, 'creator virtual note', true );
    $virtual_payload = pandatask_private_note_test_payload( $virtual );
    pandatask_private_note_test_assert( $task_id === (int) ( $virtual_payload['private_note']['task_id'] ?? 0 ), 'Creator virtual note changed the stable task ID.' );
    pandatask_private_note_test_assert( 0 === (int) ( $virtual_payload['private_note']['version'] ?? -1 ), 'Creator did not receive a virtual version-zero note.' );
    pandatask_private_note_test_assert( $creator_id === (int) ( $virtual_payload['private_note']['owner_user_id'] ?? 0 ) && true === $virtual_payload['can_edit'], 'Creator virtual note owner/editability is wrong.' );
    echo "PASS creator receives virtual version-zero note\n";

    // The real task policy remains the gate for ordinary task reads/updates.
    wp_set_current_user( $admin_id );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', '/pandatask/v1/tasks/' . $task_id ), 200, 'administrator task read' );
    $ordinary_key = 'ordinary-private-note-key';
    $ordinary_replays_before = pandatask_private_note_test_idempotency_replay_count();
    $ordinary_update = pandatask_private_note_test_expect_status(
        pandatask_private_note_test_dispatch(
            'PATCH',
            '/pandatask/v1/tasks/' . $task_id,
            array( 'name' => 'Synthetic ordinary task update' ),
            array( 'Idempotency-Key' => $ordinary_key )
        ),
        200,
        'administrator task update'
    );
    pandatask_private_note_test_assert( 'true' === strtolower( pandatask_private_note_test_header( $ordinary_update, 'X-Pandatask-Idempotency-Stored' ) ), 'Generic mutation did not store an idempotency replay.' );
    $ordinary_replays_after = pandatask_private_note_test_idempotency_replay_count();
    pandatask_private_note_test_assert( $ordinary_replays_after > $ordinary_replays_before, 'Generic mutation did not create an options replay row.' );
    $ordinary_replay = pandatask_private_note_test_expect_status(
        pandatask_private_note_test_dispatch(
            'PATCH',
            '/pandatask/v1/tasks/' . $task_id,
            array( 'name' => 'Synthetic ordinary task update' ),
            array( 'Idempotency-Key' => $ordinary_key )
        ),
        200,
        'administrator task idempotent replay'
    );
    pandatask_private_note_test_assert( $ordinary_replays_after === pandatask_private_note_test_idempotency_replay_count(), 'Generic idempotency replay count changed on replay.' );
    wp_set_current_user( $assignee_id );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', '/pandatask/v1/tasks/' . $task_id ), 200, 'assignee task read' );
    pandatask_private_note_test_expect_status(
        pandatask_private_note_test_dispatch( 'PATCH', '/pandatask/v1/tasks/' . $task_id, array( 'description' => 'Ordinary assignee edit.' ) ),
        200,
        'assignee task update'
    );
    echo "PASS administrator and assigned users use the real task read/update policy\n";

    wp_set_current_user( $creator_id );
    $sentinel = 'PRIVATE_NOTE_SENTINEL_FIRST';
    $first_content = '<p>' . $sentinel . '</p><script>alert(1)</script><strong onclick="evil()">Safe</strong>';
    $first = pandatask_private_note_test_expect_status(
        pandatask_private_note_test_dispatch(
            'POST',
            $mixed_note_path,
            array(
                'content'                => $first_content,
                'share_with_assignees'   => false,
                'share_with_supervisors' => false,
                'expected_version'       => 0,
            ),
            array( 'Idempotency-Key' => 'private-note-key-1' )
        ),
        200,
        'creator private-note create',
        true
    );
    $first_payload = pandatask_private_note_test_payload( $first );
    $first_note = $first_payload['private_note'] ?? array();
    pandatask_private_note_test_assert( 1 === (int) ( $first_note['version'] ?? 0 ), 'Private-note create did not advance to version one.' );
    pandatask_private_note_test_assert( false === stripos( (string) ( $first_note['content'] ?? '' ), '<script' ) && false === stripos( (string) ( $first_note['content'] ?? '' ), 'onclick' ), 'Private-note content was not sanitized.' );
    pandatask_private_note_test_assert( false !== strpos( (string) ( $first_note['content'] ?? '' ), $sentinel ), 'Sanitized private-note content lost its synthetic sentinel.' );
    pandatask_private_note_test_assert( $ordinary_replays_after === pandatask_private_note_test_idempotency_replay_count(), 'Private-note Idempotency-Key entered generic wp_options replay storage.' );
    echo "PASS strict private-note create, sanitizer, and no-idempotency-storage contract\n";

    // Ordinary task views and history must never carry the private body.
    $ordinary_task = pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', '/pandatask/v1/tasks/' . $task_id ), 200, 'ordinary task get' );
    pandatask_private_note_test_assert_no_sentinel( pandatask_private_note_test_payload( $ordinary_task ), $sentinel, 'ordinary task_get' );
    $ordinary_list = pandatask_private_note_test_expect_status(
        pandatask_private_note_test_dispatch( 'GET', '/pandatask/v1/boards/' . $board . '/tasks', array( 'status_filter' => 'all', 'limit' => 20 ) ),
        200,
        'ordinary task list'
    );
    pandatask_private_note_test_assert_no_sentinel( pandatask_private_note_test_payload( $ordinary_list ), $sentinel, 'ordinary task_list' );
    $ordinary_history = pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', '/pandatask/v1/tasks/' . $task_id . '/history' ), 200, 'ordinary task history' );
    pandatask_private_note_test_assert_no_sentinel( pandatask_private_note_test_payload( $ordinary_history ), $sentinel, 'ordinary task_history' );
    echo "PASS private-note sentinel is absent from task_get, task_list, and task_history\n";

    $default_denied_users = array( $admin_id, $assignee_id, $supervisor_id, $reader_id, $unrelated_id, $editor_id );
    foreach ( $default_denied_users as $actor_id ) {
        wp_set_current_user( $actor_id );
        pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', $note_path ), 403, 'private-note default denial for actor ' . $actor_id, true );
    }
    wp_set_current_user( $unrelated_id );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', $mixed_note_path ), 403, 'mixed-case private-note denial', true );
    echo "PASS private-note default denies every noncreator, including administrators and editors\n";

    wp_set_current_user( $creator_id );
    $shared_content = 'PRIVATE_NOTE_SHARED_REPLACEMENT';
    $shared = pandatask_private_note_test_expect_status(
        pandatask_private_note_test_note_update(
            $task_id,
            array(
                'content'                => $shared_content,
                'share_with_assignees'   => true,
                'share_with_supervisors' => true,
                'expected_version'       => 1,
            ),
            'PATCH',
            array( 'Idempotency-Key' => 'private-note-key-2' )
        ),
        200,
        'creator private-note share update',
        true
    );
    $shared_payload = pandatask_private_note_test_assert_note_envelope( $shared, $task_id, 2, $creator_id, $shared_content, 'shared update' );
    pandatask_private_note_test_assert( $ordinary_replays_after === pandatask_private_note_test_idempotency_replay_count(), 'Private-note share update entered generic wp_options replay storage.' );
    foreach ( array( $assignee_id, $supervisor_id, $reader_id ) as $actor_id ) {
        wp_set_current_user( $actor_id );
        $reader_response = pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', $note_path ), 200, 'shared private-note read for actor ' . $actor_id, true );
        $reader_payload = pandatask_private_note_test_assert_note_envelope( $reader_response, $task_id, 2, $creator_id, $shared_content, 'shared reader ' . $actor_id );
        pandatask_private_note_test_assert( false === $reader_payload['can_edit'], 'Shared reader gained private-note edit permission.' );
        pandatask_private_note_test_expect_status(
            pandatask_private_note_test_note_update( $task_id, array( 'content' => 'MUST_NOT_UPDATE', 'share_with_assignees' => true, 'share_with_supervisors' => true, 'expected_version' => 2 ) ),
            403,
            'shared reader update denial for actor ' . $actor_id,
            true
        );
    }
    foreach ( array( $admin_id, $editor_id ) as $actor_id ) {
        wp_set_current_user( $actor_id );
        pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', $note_path ), 403, 'administrator/editor private-note denial for actor ' . $actor_id, true );
    }
    echo "PASS assignee, supervisor, and board-reader sharing is read-only while admin/editor remain denied\n";

    // A stale revision must not overwrite either content or audience flags.
    wp_set_current_user( $creator_id );
    $stale = pandatask_private_note_test_expect_status(
        pandatask_private_note_test_note_update(
            $task_id,
            array( 'content' => 'PRIVATE_NOTE_STALE_WRITE', 'share_with_assignees' => false, 'share_with_supervisors' => false, 'expected_version' => 1 ),
            'PATCH',
            array( 'Idempotency-Key' => 'private-note-key-stale' )
        ),
        409,
        'stale private-note update',
        true
    );
    pandatask_private_note_test_assert( 'pandatask_private_note_conflict' === pandatask_private_note_test_error_code( $stale ), 'Stale private-note update returned the wrong error.' );
    $after_stale = pandatask_private_note_test_private_note_row( $task_id );
    pandatask_private_note_test_assert( $after_stale && 2 === (int) $after_stale->version && $shared_content === (string) $after_stale->content, 'Stale private-note update overwrote stored content or version.' );
    echo "PASS stale private-note revision returns 409 without overwriting\n";

    // Removing the role from the live assignment table revokes sharing.
    $role_update = pandatask_private_note_test_call( 'remove current assignee role', function () use ( $task_service, $task_id, $reader_id, $supervisor_id, $creator_id ) {
        return $task_service->updateTask(
            $task_id,
            array( 'assigned_persons' => array( $reader_id ), 'supervisor_persons' => array( $supervisor_id ) ),
            'Synthetic role removal',
            $creator_id
        );
    } );
    pandatask_private_note_test_assert( true === $role_update, 'Real TaskService role removal failed.' );
    wp_set_current_user( $assignee_id );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', $note_path ), 403, 'removed assignee private-note denial', true );
    wp_set_current_user( $reader_id );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', $note_path ), 200, 'current board-reader private-note read' , true );
    echo "PASS current assignment removal revokes private-note access\n";

    // Archive, completion, and cross-board movement must preserve note identity.
    wp_set_current_user( $creator_id );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'PATCH', '/pandatask/v1/tasks/' . $task_id, array( 'archived' => true ) ), 200, 'archive task' );
    $archived_note = pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', $note_path ), 200, 'note after archive', true );
    pandatask_private_note_test_assert_note_envelope( $archived_note, $task_id, 2, $creator_id, $shared_content, 'note after archive' );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'PATCH', '/pandatask/v1/tasks/' . $task_id, array( 'archived' => false ) ), 200, 'unarchive task' );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'POST', '/pandatask/v1/tasks/' . $task_id . '/complete', array( 'no_personal_work' => true, 'change_comment' => 'Synthetic completion' ) ), 200, 'complete task' );
    $completed_note = pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', $note_path ), 200, 'note after completion', true );
    pandatask_private_note_test_assert_note_envelope( $completed_note, $task_id, 2, $creator_id, $shared_content, 'note after completion' );
    $move = pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'POST', '/pandatask/v1/tasks/' . $task_id . '/move', array( 'destination_board' => 'staff', 'mode' => 'strict' ) ), 200, 'move task' );
    $moved_task = pandatask_private_note_test_payload( $move )['task'] ?? null;
    pandatask_private_note_test_assert( $moved_task && (int) $moved_task->id === $task_id && 'staff' === $moved_task->board_name, 'Move did not preserve stable task ID or destination board.' );
    $moved_note = pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', $note_path ), 200, 'note after move', true );
    pandatask_private_note_test_assert_note_envelope( $moved_note, $task_id, 2, $creator_id, $shared_content, 'note after move' );
    wp_set_current_user( $reader_id );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', '/pandatask/v1/tasks/' . $task_id ), 200, 'board-reader moved task read' );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', $note_path ), 200, 'board-reader moved note read', true );
    wp_set_current_user( $editor_id );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', '/pandatask/v1/tasks/' . $task_id ), 200, 'ordinary destination board reader' );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', $note_path ), 403, 'destination board membership does not grant note access', true );
    echo "PASS archive, completion, and move retain the same note owner, version, body, and task ID\n";

    // Complete replacement clears omitted/old audience state and remains strict.
    wp_set_current_user( $creator_id );
    $replacement = pandatask_private_note_test_expect_status(
        pandatask_private_note_test_note_update(
            $task_id,
            array( 'content' => 'PRIVATE_NOTE_FINAL_REPLACEMENT', 'share_with_assignees' => false, 'share_with_supervisors' => false, 'expected_version' => 2 ),
            'PATCH',
            array( 'Idempotency-Key' => 'private-note-key-3' )
        ),
        200,
        'strict private-note replacement',
        true
    );
    $replacement_payload = pandatask_private_note_test_assert_note_envelope( $replacement, $task_id, 3, $creator_id, 'PRIVATE_NOTE_FINAL_REPLACEMENT', 'strict replacement' );
    pandatask_private_note_test_assert( false === $replacement_payload['private_note']['share_with_assignees'] && false === $replacement_payload['private_note']['share_with_supervisors'], 'Strict replacement retained an old sharing flag.' );
    wp_set_current_user( $supervisor_id );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', $note_path ), 403, 'supervisor denial after strict audience replacement', true );
    echo "PASS complete replacement replaces body and both audience flags\n";

    // Missing/unknown fields are rejected at the private-note boundary.
    wp_set_current_user( $creator_id );
    pandatask_private_note_test_expect_status(
        pandatask_private_note_test_note_update( $task_id, array( 'content' => 'bad', 'share_with_assignees' => false, 'share_with_supervisors' => false, 'expected_version' => 3, 'unknown' => 'bad' ) ),
        400,
        'unknown private-note field',
        true
    );
    pandatask_private_note_test_expect_status(
        pandatask_private_note_test_note_update( $task_id, array( 'content' => 'bad', 'share_with_assignees' => false, 'expected_version' => 3 ) ),
        400,
        'missing private-note field',
        true
    );
    pandatask_private_note_test_expect_status(
        pandatask_private_note_test_note_update( $task_id, array( 'content' => 123, 'share_with_assignees' => false, 'share_with_supervisors' => false, 'expected_version' => 3 ) ),
        400,
        'non-string private-note content',
        true
    );
    pandatask_private_note_test_expect_status(
        pandatask_private_note_test_note_update( $task_id, array( 'content' => 'bad', 'share_with_assignees' => 'true', 'share_with_supervisors' => false, 'expected_version' => 3 ) ),
        400,
        'non-boolean private-note audience flag',
        true
    );
    pandatask_private_note_test_expect_status(
        pandatask_private_note_test_note_update( $task_id, array( 'content' => 'bad', 'share_with_assignees' => false, 'share_with_supervisors' => false, 'expected_version' => '3' ) ),
        400,
        'non-integer private-note version',
        true
    );
    echo "PASS private-note payload rejects unknown and missing fields\n";

    // A different task remains a separate authorization boundary.
    $other_task_id = (int) pandatask_private_note_test_call( 'create unreadable task', function () {
        return ( new TaskService() )->createTask(
            array(
                'board_name'         => 'staff',
                'name'               => 'Synthetic other private-note task',
                'description'        => '',
                'status'             => 'pending',
                'priority'           => 5,
                'task_type'          => 'task',
                'assigned_persons'   => array(),
                'supervisor_persons' => array(),
                'predecessors'       => array(),
            )
        );
    } );
    pandatask_private_note_test_expect_status(
        pandatask_private_note_test_note_update( $other_task_id, array( 'content' => 'PRIVATE_OTHER_TASK', 'share_with_assignees' => false, 'share_with_supervisors' => false, 'expected_version' => 0 ), 'POST' ),
        200,
        'create other task note',
        true
    );
    wp_set_current_user( $unrelated_id );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', pandatask_private_note_test_note_path( $other_task_id ) ), 403, 'other-task unreadable denial', true );
    wp_set_current_user( 0 );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', $note_path ), 403, 'anonymous private-note denial', true );
    echo "PASS unreadable other task and anonymous access are denied\n";

    // A recurring successor receives independent note storage when practical.
    wp_set_current_user( $creator_id );
    $today = wp_date( 'Y-m-d' );
    $recurring_id = (int) pandatask_private_note_test_call( 'create recurring note task', function () use ( $today, $reader_id, $supervisor_id ) {
        return ( new TaskService() )->createTask(
            array(
                'board_name'           => 'staff',
                'name'                 => 'Synthetic recurring private-note task',
                'description'          => '',
                'status'               => 'pending',
                'priority'             => 5,
                'task_type'            => 'task',
                'start_date'           => $today,
                'deadline'             => $today,
                'is_recurring'         => 1,
                'recurrence_frequency' => 'weekly',
                'recurrence_interval'  => 1,
                'recurrence_ends_on'   => ( new DateTimeImmutable( $today ) )->modify( '+14 days' )->format( 'Y-m-d' ),
                'assigned_persons'     => array( $reader_id ),
                'supervisor_persons'   => array( $supervisor_id ),
                'predecessors'         => array(),
            )
        );
    } );
    pandatask_private_note_test_expect_status(
        pandatask_private_note_test_note_update( $recurring_id, array( 'content' => 'PRIVATE_RECURRING_OLD', 'share_with_assignees' => true, 'share_with_supervisors' => true, 'expected_version' => 0 ), 'POST' ),
        200,
        'create recurring note',
        true
    );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'POST', '/pandatask/v1/tasks/' . $recurring_id . '/complete', array( 'no_personal_work' => true, 'change_comment' => 'Synthetic recurring completion' ) ), 200, 'complete recurring task' );
    $recurring_row = pandatask_private_note_test_db_row( $wpdb->prepare( "SELECT recurrence_series_id FROM {$tasks_table} WHERE id = %d", $recurring_id ), 'recurring task row' );
    $successor_id = (int) pandatask_private_note_test_db_var( $wpdb->prepare( "SELECT current_task_id FROM " . DatabaseContext::getDbPrefix() . "task_recurrence_series WHERE id = %d", (int) $recurring_row->recurrence_series_id ), 'recurrence successor ID' );
    pandatask_private_note_test_assert( $successor_id > 0 && $successor_id !== $recurring_id, 'Recurring completion did not create a distinct successor.' );
    $old_recurring_note = pandatask_private_note_test_private_note_row( $recurring_id );
    $successor_note = pandatask_private_note_test_private_note_row( $successor_id );
    pandatask_private_note_test_assert( $old_recurring_note && 'PRIVATE_RECURRING_OLD' === (string) $old_recurring_note->content && $successor_note === null, 'Recurring successor did not get independent note storage.' );
    echo "PASS recurring successor remains a distinct task with independent private-note storage\n";

    // Hard deletion removes both note and metadata-only audit data under the task transaction.
    $note_before_delete = pandatask_private_note_test_private_note_row( $task_id );
    $audit_before_delete = (int) pandatask_private_note_test_db_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$audit_table} WHERE task_id = %d", $task_id ), 'private-note audit before delete' );
    pandatask_private_note_test_assert( $note_before_delete && $audit_before_delete >= 3, 'Private-note delete fixture has no persisted note/audit.' );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'DELETE', '/pandatask/v1/tasks/' . $task_id ), 200, 'hard delete task' );
    pandatask_private_note_test_assert( null === pandatask_private_note_test_db_row( $wpdb->prepare( "SELECT id FROM {$tasks_table} WHERE id = %d", $task_id ), 'deleted task row' ), 'Hard delete left the task row.' );
    pandatask_private_note_test_assert( null === pandatask_private_note_test_private_note_row( $task_id ), 'Hard delete left private note storage.' );
    pandatask_private_note_test_assert( 0 === (int) pandatask_private_note_test_db_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$audit_table} WHERE task_id = %d", $task_id ), 'deleted private-note audit rows' ), 'Hard delete left private-note audit storage.' );
    pandatask_private_note_test_db_check( 'final' );
    echo "PASS hard delete clears task, private note, and private-note audit atomically\n";
    // Checklist route permissions use the real task policy independently of notes.
    wp_set_current_user( $admin_id );
    $checklist_id = (int) pandatask_private_note_test_call( 'create checklist fixture', function () use ( $assignee_id ) {
        return ( new TaskService() )->createTask( array(
            'board_name' => 'staff',
            'name' => 'Synthetic checklist policy fixture',
            'status' => 'pending',
            'assigned_persons' => array( $assignee_id ),
        ) );
    } );
    $checklist_path = '/pandatask/v1/tasks/' . $checklist_id . '/checklist';
    $read = pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', $checklist_path ), 200, 'admin checklist read' );
    $initial = pandatask_private_note_test_payload( $read );
    $items = array(
        array( 'id' => 'alpha', 'text' => 'First action', 'checked' => false ),
        array( 'id' => 'beta', 'text' => 'Second action', 'checked' => true ),
    );
    $written = pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'POST', $checklist_path, array( 'items' => $items, 'expected_version' => $initial['checklist_version'] ) ), 200, 'admin checklist create' );
    $version = pandatask_private_note_test_payload( $written )['checklist_version'];
    wp_set_current_user( $assignee_id );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', $checklist_path ), 200, 'assignee checklist read' );
    $replacement_items = array( array( 'id' => 'beta', 'text' => 'Revised second action', 'checked' => false ), $items[0] );
    $updated = pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'PATCH', $checklist_path, array( 'items' => $replacement_items, 'expected_version' => $version ) ), 200, 'assignee checklist edit and reorder' );
    $after = pandatask_private_note_test_payload( pandatask_private_note_test_dispatch( 'GET', $checklist_path ) );
    pandatask_private_note_test_assert( $replacement_items === $after['checklist'], 'Checklist did not preserve order, IDs, text, and state.' );
    pandatask_private_note_test_assert( $after['checklist_version'] === pandatask_private_note_test_payload( $updated )['checklist_version'], 'Checklist read and mutation revisions differ.' );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'POST', $checklist_path, array( 'items' => array(), 'expected_version' => $version ) ), 409, 'stale checklist update' );
    wp_set_current_user( $reader_id );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', $checklist_path ), 200, 'board-only checklist read' );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'POST', $checklist_path, array( 'items' => array(), 'expected_version' => $after['checklist_version'] ) ), 403, 'board-only checklist write denied' );
    wp_set_current_user( $unrelated_id );
    pandatask_private_note_test_expect_status( pandatask_private_note_test_dispatch( 'GET', $checklist_path ), 403, 'unrelated checklist read denied' );
    echo "PASS checklist administrator/assignee writes, read-only board access, stable items, and stale revision denial\n";
    echo "PRIVATE NOTE INTEGRATION PASS\n";
} catch ( Throwable $exception ) {
    fwrite( STDERR, 'PRIVATE NOTE INTEGRATION FAIL: ' . $exception->getMessage() . "\n" );
    exit( 1 );
}
