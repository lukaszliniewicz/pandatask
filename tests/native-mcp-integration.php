<?php

/**
 * Disposable, real-WordPress native MCP HTTP integration checks.
 *
 * Run with WP-CLI inside the fixture created by
 * scripts/test-native-mcp-integration.sh.
 */

use Pandatask\Application\Task\TaskService;
use Pandatask\Application\Project\ProjectService;

const PANDATASK_NATIVE_MCP_TEST_SENTINEL = 'PANDATASK_NATIVE_MCP_PRIVATE_SENTINEL_9f2a';

function pandatask_native_mcp_test_fail( $message ) {
    throw new RuntimeException( (string) $message );
}

function pandatask_native_mcp_test_assert( $condition, $message ) {
    if ( ! $condition ) {
        pandatask_native_mcp_test_fail( $message );
    }
}

function pandatask_native_mcp_test_response_status( $response ) {
    if ( is_wp_error( $response ) ) {
        $data = $response->get_error_data();

        return is_array( $data ) ? (int) ( $data['status'] ?? 0 ) : 0;
    }

    return (int) wp_remote_retrieve_response_code( $response );
}

function pandatask_native_mcp_test_response_headers( $response ) {
    if ( is_wp_error( $response ) ) {
        $data = $response->get_error_data();

        return is_array( $data ) && is_array( $data['headers'] ?? null ) ? $data['headers'] : array();
    }

    $headers = wp_remote_retrieve_headers( $response );

    $headers = (array) $headers;
    if ( isset( $headers[ "\0*\0data" ] ) && is_array( $headers[ "\0*\0data" ] ) ) {
        return $headers[ "\0*\0data" ];
    }

    return $headers;
}

function pandatask_native_mcp_test_header( $response, $name ) {
    foreach ( pandatask_native_mcp_test_response_headers( $response ) as $key => $value ) {
        if ( strtolower( (string) $key ) === strtolower( $name ) ) {
            return is_array( $value ) ? implode( ', ', $value ) : (string) $value;
        }
    }

    return '';
}

function pandatask_native_mcp_test_require_no_store( $response, $label ) {
    $cache_control = strtolower( pandatask_native_mcp_test_header( $response, 'Cache-Control' ) );

    pandatask_native_mcp_test_assert(
        false !== strpos( $cache_control, 'private' ) && false !== strpos( $cache_control, 'no-store' ),
        $label . ': response did not carry private, no-store (headers: ' . implode( ',', array_keys( pandatask_native_mcp_test_response_headers( $response ) ) ) . ')'
    );
}

function pandatask_native_mcp_test_body( $response ) {
    if ( is_wp_error( $response ) ) {
        return array();
    }

    $body = wp_remote_retrieve_body( $response );

    if ( '' === $body ) {
        return array();
    }

    $decoded = json_decode( $body, true );

    pandatask_native_mcp_test_assert( JSON_ERROR_NONE === json_last_error() && is_array( $decoded ), 'Native MCP response was not a JSON object.' );

    return $decoded;
}

function pandatask_native_mcp_test_credentials( $login, $name ) {
    $user = get_user_by( 'login', $login );
    pandatask_native_mcp_test_assert( $user, 'Synthetic user is missing: ' . $login );

    if ( ! class_exists( 'WP_Application_Passwords' ) ) {
        require_once ABSPATH . WPINC . '/class-wp-application-passwords.php';
    }

    $created = WP_Application_Passwords::create_new_application_password(
        (int) $user->ID,
        array( 'name' => $name )
    );
    pandatask_native_mcp_test_assert( ! is_wp_error( $created ) && is_array( $created ) && isset( $created[0], $created[1] ), 'Could not create the fixture Application Password for ' . $login . '.' );

    return array(
        'user_id'  => (int) $user->ID,
        'username' => (string) $user->user_login,
        'password' => str_replace( ' ', '', (string) $created[0] ),
        'uuid'     => (string) ( $created[1]['uuid'] ?? '' ),
    );
}

function pandatask_native_mcp_test_http( $credentials, $payload = null, array $headers = array(), $method = 'POST' ) {
    $request_headers = array(
        'Accept'        => 'application/json, text/event-stream',
        'Content-Type'  => 'application/json',
        'Authorization' => null === $credentials
            ? ''
            : 'Basic ' . base64_encode( $credentials['username'] . ':' . $credentials['password'] ),
    );
    foreach ( $headers as $name => $value ) {
        $request_headers[ $name ] = $value;
    }

    $args = array(
        'method'             => strtoupper( $method ),
        'timeout'            => 30,
        'redirection'        => 0,
        'reject_unsafe_urls' => false,
        'sslverify'          => false,
        'headers'            => $request_headers,
    );

    if ( null !== $payload ) {
        $args['body'] = wp_json_encode( $payload );
    }

    $response = wp_remote_request( home_url( '/wp-json/pandatask-mcp/v1/mcp' ), $args );
    if ( is_wp_error( $response ) ) {
        pandatask_native_mcp_test_fail( 'Loopback HTTP request failed: ' . $response->get_error_message() );
    }

    return $response;
}

function pandatask_native_mcp_test_rest_get( $credentials, $route ) {
    $response = wp_remote_get(
        rest_url( ltrim( (string) $route, '/' ) ),
        array(
            'headers'            => array(
                'Accept'        => 'application/json',
                'Authorization' => 'Basic ' . base64_encode( $credentials['username'] . ':' . $credentials['password'] ),
            ),
            'timeout'            => 30,
            'redirection'        => 0,
            'reject_unsafe_urls' => false,
            'sslverify'          => false,
        )
    );
    if ( is_wp_error( $response ) ) {
        pandatask_native_mcp_test_fail( 'Loopback REST request failed.' );
    }

    return $response;
}

function pandatask_native_mcp_test_expect_status( $response, $expected, $label, $no_store = true ) {
    $actual = pandatask_native_mcp_test_response_status( $response );
    $body   = is_wp_error( $response ) ? $response->get_error_message() : wp_remote_retrieve_body( $response );
    pandatask_native_mcp_test_assert( $expected === $actual, $label . ': expected HTTP ' . $expected . ', got ' . $actual . '; body=' . substr( $body, 0, 500 ) );

    if ( $no_store ) {
        pandatask_native_mcp_test_require_no_store( $response, $label );
    }

    return $response;
}

function pandatask_native_mcp_test_modern_meta() {
    return array(
        'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
        'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
        'io.modelcontextprotocol/clientInfo'         => array( 'name' => 'pandatask-native-fixture', 'version' => '1.0.0' ),
    );
}

function pandatask_native_mcp_test_rpc_result( $response, $label ) {
    pandatask_native_mcp_test_expect_status( $response, 200, $label );
    $body = pandatask_native_mcp_test_body( $response );
    pandatask_native_mcp_test_assert( isset( $body['jsonrpc'], $body['id'] ), $label . ': missing JSON-RPC envelope.' );
    pandatask_native_mcp_test_assert( isset( $body['result'] ) && ! isset( $body['error'] ), $label . ': JSON-RPC error: ' . wp_json_encode( $body['error'] ?? array() ) );

    return is_array( $body['result'] ) ? $body['result'] : array();
}

function pandatask_native_mcp_test_tool_data( $response, $label, $expected_ok = true ) {
    $result = pandatask_native_mcp_test_rpc_result( $response, $label );
    $data   = $result['structuredContent'] ?? null;
    if ( ! is_array( $data ) ) {
        foreach ( (array) ( $result['content'] ?? array() ) as $content ) {
            if ( is_array( $content ) && 'text' === ( $content['type'] ?? '' ) ) {
                $candidate = json_decode( (string) ( $content['text'] ?? '' ), true );
                if ( is_array( $candidate ) ) {
                    $data = $candidate;
                    break;
                }
            }
        }
    }
    pandatask_native_mcp_test_assert( is_array( $data ), $label . ': missing structured tool result.' );
    pandatask_native_mcp_test_assert( $expected_ok === (bool) ( $data['ok'] ?? false ), $label . ': unexpected tool result: ' . wp_json_encode( $data ) );

    return $data;
}

function pandatask_native_mcp_test_tool_call( $credentials, $id, $name, array $arguments ) {
    $params = array(
        '_meta'     => pandatask_native_mcp_test_modern_meta(),
        'name'      => $name,
        'arguments' => $arguments,
    );

    return pandatask_native_mcp_test_http(
        $credentials,
        array( 'jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => $params ),
        array( 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call', 'Mcp-Name' => $name )
    );
}

function pandatask_native_mcp_test_modern_call( $credentials, $id, $method, array $params = array() ) {
    $params['_meta'] = pandatask_native_mcp_test_modern_meta();

    return pandatask_native_mcp_test_http(
        $credentials,
        array( 'jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params ),
        array( 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => $method )
    );
}

function pandatask_native_mcp_test_legacy_initialize( $credentials, $id ) {
    return pandatask_native_mcp_test_http(
        $credentials,
        array(
            'jsonrpc' => '2.0',
            'id'      => $id,
            'method'  => 'initialize',
            'params'  => array(
                'protocolVersion' => '2025-11-25',
                'capabilities'    => new stdClass(),
                'clientInfo'      => array( 'name' => 'pandatask-native-legacy-fixture', 'version' => '1.0.0' ),
            ),
        ),
        array( 'MCP-Protocol-Version' => '2025-11-25' )
    );
}

function pandatask_native_mcp_test_legacy_call( $credentials, $session_id, $id, $name, array $arguments = array() ) {
    return pandatask_native_mcp_test_http(
        $credentials,
        array(
            'jsonrpc' => '2.0',
            'id'      => $id,
            'method'  => 'tools/call',
            'params'  => array( 'name' => $name, 'arguments' => $arguments ),
        ),
        array(
            'MCP-Protocol-Version' => '2025-11-25',
            'Mcp-Session-Id'       => $session_id,
        )
    );
}

function pandatask_native_mcp_test_task_id( $owner_id, $assignee_id, $project_id ) {
    wp_set_current_user( $owner_id );
    $task_id = ( new TaskService() )->createTask(
        array(
            'board_name'         => 'user_' . $owner_id,
            'project_id'         => $project_id,
            'name'               => 'Synthetic native MCP integration task',
            'description'        => 'Disposable native MCP fixture task.',
            'status'             => 'pending',
            'priority'           => 5,
            'task_type'          => 'task',
            'assigned_persons'   => array( $assignee_id ),
            'supervisor_persons' => array(),
            'predecessors'       => array(),
        )
    );
    pandatask_native_mcp_test_assert( ! is_wp_error( $task_id ) && (int) $task_id > 0, 'Could not create the disposable native MCP task.' );

    return (int) $task_id;
}

function pandatask_native_mcp_test_no_sentinel_in_session_transients() {
    global $wpdb;

    $rows = $wpdb->get_col( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE '_transient_pandatask_mcp_%'" );
    pandatask_native_mcp_test_assert( false === strpos( serialize( $rows ), PANDATASK_NATIVE_MCP_TEST_SENTINEL ), 'Private-note sentinel leaked into MCP session transients.' );
}


try {
    global $wpdb;

    pandatask_native_mcp_test_assert( defined( 'ABSPATH' ), 'WordPress is not bootstrapped.' );
    pandatask_native_mcp_test_assert(
        '1' === getenv( 'PANDATASK_SYNTHETIC_NATIVE_MCP_TEST' ) && 'pandatask_test' === DB_NAME,
        'Refusing to run outside the disposable synthetic native MCP database harness.'
    );
    pandatask_native_mcp_test_assert( class_exists( 'Pandatask\\Mcp\\HttpEndpoint' ), 'Native MCP endpoint classes are not loaded.' );
    add_filter( 'wp_is_application_passwords_supported', '__return_true', PHP_INT_MAX );
    add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );

    $owner    = pandatask_native_mcp_test_credentials( 'pandatask_test_owner', 'native-mcp-owner' );
    $assignee = pandatask_native_mcp_test_credentials( 'pandatask_test_assignee', 'native-mcp-assignee' );
    $owner_second = pandatask_native_mcp_test_credentials( 'pandatask_test_owner', 'native-mcp-owner-second' );
    $other    = pandatask_native_mcp_test_credentials( 'pandatask_test_other', 'native-mcp-other' );
    $board    = 'user_' . $owner['user_id'];
    wp_set_current_user( $owner['user_id'] );
    $project_id = ( new ProjectService() )->addProject( array( 'board_name' => $board, 'name' => 'Synthetic native MCP work project', 'description' => 'Disposable work-report fixture.', 'deadline' => null ) );
    pandatask_native_mcp_test_assert( ! is_wp_error( $project_id ) && (int) $project_id > 0, 'Could not create the disposable work project.' );
    $project_id = (int) $project_id;
    $task_id  = pandatask_native_mcp_test_task_id( $owner['user_id'], $assignee['user_id'], $project_id );

    $synthetic_share_policy = new class() {
        public $calls = array();

        public function canReadGroup( $group_id, $viewer_id ) {
            $this->calls[] = array( 'canReadGroup', (int) $group_id, (int) $viewer_id );
            return new WP_Error( 'rest_forbidden', 'Synthetic nonmember denial.', array( 'status' => 403 ) );
        }

        public function canReadGroupStatus( $group_id, $viewer_id ) {
            $this->calls[] = array( 'canReadGroupStatus', (int) $group_id, (int) $viewer_id );
            return new WP_Error( 'rest_forbidden', 'Synthetic nonmember denial.', array( 'status' => 403 ) );
        }

        public function canReadOwner( $group_id, $owner_id, $viewer_id ) {
            $this->calls[] = array( 'canReadOwner', (int) $group_id, (int) $owner_id, (int) $viewer_id );
            return new WP_Error( 'rest_forbidden', 'Synthetic owner-consent denial.', array( 'status' => 403 ) );
        }
    };
    $synthetic_registrar = new \Pandatask\Http\Rest\V1\WorkRouteRegistrar( 'pandatask/v1', null, null, null, null, $synthetic_share_policy );
    $synthetic_report_request = new WP_REST_Request( 'GET', '/pandatask/v1/groups/42/work-logs/11/report' );
    $synthetic_report_request->set_route( '/pandatask/v1/groups/42/work-logs/11/report' );
    $synthetic_report_request->set_param( 'group_id', 42 );
    $synthetic_report_request->set_param( 'user_id', 11 );
    $synthetic_report_permission = $synthetic_registrar->check_group_work_log_permission( $synthetic_report_request );
    pandatask_native_mcp_test_assert( is_wp_error( $synthetic_report_permission ) && 403 === (int) ( $synthetic_report_permission->get_error_data()['status'] ?? 0 ), 'The shared report permission callback must preserve the nonmember/consent denial.' );
    pandatask_native_mcp_test_assert( array( 'canReadOwner', 42, 11, get_current_user_id() ) === ( $synthetic_share_policy->calls[0] ?? null ), 'The shared report route must delegate group, owner, and current viewer IDs to canReadOwner().' );
    $synthetic_group_request = new WP_REST_Request( 'GET', '/pandatask/v1/groups/42/work-logs' );
    $synthetic_group_request->set_param( 'group_id', 42 );
    $synthetic_group_permission = $synthetic_registrar->check_group_work_logs_permission( $synthetic_group_request );
    pandatask_native_mcp_test_assert( is_wp_error( $synthetic_group_permission ) && 403 === (int) ( $synthetic_group_permission->get_error_data()['status'] ?? 0 ), 'The group work-log roster permission callback must reject a nonmember.' );
    pandatask_native_mcp_test_assert( array( 'canReadGroupStatus', 42, get_current_user_id() ) === ( $synthetic_share_policy->calls[1] ?? null ), 'The group roster route must delegate its viewer ID to canReadGroupStatus().' );
    $synthetic_denial_response = new WP_REST_Response( array( 'code' => 'rest_forbidden' ), 403 );
    $synthetic_denial_response = $synthetic_registrar->set_shared_work_log_no_store_headers( $synthetic_denial_response, rest_get_server(), $synthetic_report_request );
    $synthetic_headers = $synthetic_denial_response->get_headers();
    $synthetic_cache_control = '';
    foreach ( $synthetic_headers as $header_name => $header_value ) {
        if ( 'cache-control' === strtolower( (string) $header_name ) ) {
            $synthetic_cache_control = strtolower( (string) $header_value );
        }
    }
    pandatask_native_mcp_test_assert( false !== strpos( $synthetic_cache_control, 'private' ) && false !== strpos( $synthetic_cache_control, 'no-store' ), 'A synthetic shared report 403 response must receive private, no-store headers.' );

    $missing_auth = pandatask_native_mcp_test_http(
        null,
        array( 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => array() )
    );
    pandatask_native_mcp_test_expect_status( $missing_auth, 401, 'missing Application Password' );
    echo "PASS missing authentication is denied\n";

    // Use a real logged-in session and REST nonce, not an invalid cookie that
    // WordPress would reject before the native endpoint can enforce its policy.
    $cookie_expiry = time() + 600;
    $cookie_token = WP_Session_Tokens::get_instance( $owner['user_id'] )->create( $cookie_expiry );
    $cookie_value = wp_generate_auth_cookie( $owner['user_id'], $cookie_expiry, 'logged_in', $cookie_token );
    $_COOKIE[ LOGGED_IN_COOKIE ] = $cookie_value;
    $cookie_nonce = wp_create_nonce( 'wp_rest' );
    unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
    $cookie_headers = array( 'Cookie' => LOGGED_IN_COOKIE . '=' . rawurlencode( $cookie_value ), 'X-WP-Nonce' => $cookie_nonce );
    $cookie_rest = wp_remote_get( rest_url( 'pandatask/v1/meta' ), array( 'headers' => $cookie_headers, 'timeout' => 30 ) );
    pandatask_native_mcp_test_expect_status( $cookie_rest, 200, 'valid cookie/nonce authenticates ordinary REST', false );
    $cookie_only = pandatask_native_mcp_test_http(
        null,
        array( 'jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list', 'params' => array() ),
        $cookie_headers
    );
    pandatask_native_mcp_test_expect_status( $cookie_only, 401, 'valid cookie/nonce-only cannot authenticate MCP' );
    WP_Session_Tokens::get_instance( $owner['user_id'] )->destroy( $cookie_token );
    echo "PASS valid cookie and nonce authentication is denied for MCP\n";

    $modern_list       = pandatask_native_mcp_test_modern_call( $owner, 10, 'tools/list' );
    $modern_list_result = pandatask_native_mcp_test_rpc_result( $modern_list, '2026 tools/list metadata/header' );
    $modern_tools      = $modern_list_result['tools'] ?? array();
    pandatask_native_mcp_test_assert( is_array( $modern_tools ), '2026 tools/list did not return a tool catalog.' );
    $modern_names = array_map( static fn( $tool ) => (string) ( $tool['name'] ?? '' ), $modern_tools );
    foreach ( array(
        'task_private_note_get', 'task_private_note_update', 'task_checklist_update', 'task_time_log', 'work_log',
        'work_list', 'work_report', 'work_log_sharing_get', 'work_log_sharing_update', 'group_work_logs', 'group_work_log', 'group_work_report',
    ) as $required_tool ) {
        pandatask_native_mcp_test_assert( in_array( $required_tool, $modern_names, true ), '2026 catalog omitted ' . $required_tool . '.' );
    }
    $modern_tools_by_name = array_column( $modern_tools, null, 'name' );
    foreach ( array( 'work_list', 'work_report', 'group_work_log', 'group_work_report' ) as $work_filter_tool ) {
        $project_id_schema = $modern_tools_by_name[ $work_filter_tool ]['inputSchema']['properties']['project_id'] ?? array();
        pandatask_native_mcp_test_assert( 'integer' === ( $project_id_schema['type'] ?? null ), 'Fresh 2026 schema omitted integer project_id for ' . $work_filter_tool . '.' );
        pandatask_native_mcp_test_assert( 1 === ( $project_id_schema['minimum'] ?? null ), 'Fresh 2026 schema must require a positive project_id for ' . $work_filter_tool . '.' );
        pandatask_native_mcp_test_assert( 9007199254740991 === ( $project_id_schema['maximum'] ?? null ), 'Fresh 2026 schema must bound project_id to the safe integer range for ' . $work_filter_tool . '.' );
    }
    echo "PASS 2026 metadata and protocol header discovery\n";

    $missing_group_logs = pandatask_native_mcp_test_rest_get( $owner, 'pandatask/v1/groups/2147483647/work-logs' );
    pandatask_native_mcp_test_expect_status( $missing_group_logs, 403, 'unavailable group work-log list is denied' );
    $missing_group_report = pandatask_native_mcp_test_rest_get( $owner, 'pandatask/v1/groups/2147483647/work-logs/' . $owner['user_id'] . '/report' );
    pandatask_native_mcp_test_expect_status( $missing_group_report, 403, 'unavailable group shared report is denied' );
    if ( function_exists( 'groups_create_group' ) && function_exists( 'groups_update_groupmeta' ) && function_exists( 'groups_join_group' ) && function_exists( 'groups_delete_group' ) ) {
        $nonmember_group = 0;
        $unshared_group  = 0;
        try {
            $nonmember_group = (int) groups_create_group(
                array(
                    'creator_id' => $other['user_id'],
                    'name'       => 'Native MCP nonmember ' . wp_rand( 1000, 9999 ),
                    'slug'       => 'native-mcp-nonmember-' . gmdate( 'YmdHis' ) . '-' . wp_rand( 1000, 9999 ),
                    'status'     => 'public',
                )
            );
            $unshared_group = (int) groups_create_group(
                array(
                    'creator_id' => $owner['user_id'],
                    'name'       => 'Native MCP no-consent ' . wp_rand( 1000, 9999 ),
                    'slug'       => 'native-mcp-no-consent-' . gmdate( 'YmdHis' ) . '-' . wp_rand( 1000, 9999 ),
                    'status'     => 'public',
                )
            );
            pandatask_native_mcp_test_assert( $nonmember_group > 0 && $unshared_group > 0, 'Could not create temporary BuddyPress work-log authorization groups.' );
            groups_update_groupmeta( $nonmember_group, 'pandat69_work_logs_enabled', '1' );
            groups_update_groupmeta( $unshared_group, 'pandat69_work_logs_enabled', '1' );
            pandatask_native_mcp_test_assert( groups_join_group( $unshared_group, $other['user_id'] ), 'Could not add the synthetic work-log owner to the temporary group.' );

            $nonmember_logs = pandatask_native_mcp_test_rest_get( $owner, 'pandatask/v1/groups/' . $nonmember_group . '/work-logs' );
            pandatask_native_mcp_test_expect_status( $nonmember_logs, 403, 'nonmember group work-log access is denied' );
            $unshared_report = pandatask_native_mcp_test_rest_get( $owner, 'pandatask/v1/groups/' . $unshared_group . '/work-logs/' . $other['user_id'] . '/report' );
            pandatask_native_mcp_test_expect_status( $unshared_report, 403, 'unshared owner report is denied' );
        } finally {
            if ( $unshared_group > 0 ) {
                groups_delete_group( $unshared_group );
            }
            if ( $nonmember_group > 0 ) {
                groups_delete_group( $nonmember_group );
            }
        }
    }
    echo "PASS shared work-log REST authorization and private no-store errors\n";

    $owner_tasks = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $owner, 11, 'task_list', array( 'board_name' => $board, 'status' => 'all' ) ),
        'ordinary subscriber own private board access'
    );
    $task_rows = $owner_tasks['data']['tasks'] ?? $owner_tasks['data'] ?? array();
    pandatask_native_mcp_test_assert( is_array( $task_rows ), 'Own private board task_list returned no task collection.' );
    echo "PASS ordinary subscriber can access own private board\n";

    $create_args = array(
        'board_name'      => $board,
        'name'            => 'Synthetic native MCP idempotent create',
        'status'          => 'pending',
        'priority'        => 5,
        'task_type'       => 'task',
        'idempotency_key' => 'native-create-replay-1',
        'response_mode'   => 'full',
    );
    $created_once = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $owner, 111, 'task_create', $create_args ),
        'native task create idempotency first write'
    );
    $created_twice = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $owner, 112, 'task_create', $create_args ),
        'native task create idempotency replay'
    );
    $created_once_id = (int) ( $created_once['data']['task']['id'] ?? $created_once['data']['id'] ?? 0 );
    $created_twice_id = (int) ( $created_twice['data']['task']['id'] ?? $created_twice['data']['id'] ?? 0 );
    pandatask_native_mcp_test_assert( $created_once_id > 0 && $created_once_id === $created_twice_id, 'Replaying the same native create key must return the original task ID.' );
    echo "PASS native task create idempotency replay\n";

    // Exercise the actual WP dispatch lifecycle: cache hits must skip the
    // callback, but they must never bypass a fresh permission check.
    $replay_allowed = true;
    $replay_calls = 0;
    register_rest_route( 'pandatask/v1', '/native-mcp-replay-fixture', array(
        'methods' => 'POST',
        'permission_callback' => static function () use ( &$replay_allowed ) { return $replay_allowed; },
        'callback' => static function () use ( &$replay_calls ) {
            ++$replay_calls;
            return new WP_REST_Response( array( 'executions' => $replay_calls ) );
        },
    ) );
    $replay_request = static function ( $value = 'same' ) {
        $request = new WP_REST_Request( 'POST', '/pandatask/v1/native-mcp-replay-fixture' );
        $request->set_header( 'Content-Type', 'application/json' );
        $request->set_header( 'Idempotency-Key', 'native-hook-regression' );
        $request->set_body( wp_json_encode( array( 'value' => $value ) ) );
        return rest_do_request( $request );
    };
    $replay_request();
    $replay_hit = $replay_request();
    pandatask_native_mcp_test_assert( 1 === $replay_calls && 200 === $replay_hit->get_status(), 'A cached request must not invoke the REST callback twice.' );
    pandatask_native_mcp_test_assert( 'true' === ( $replay_hit->get_headers()['X-Pandatask-Idempotent-Replay'] ?? '' ), 'A cache hit must retain the replay header.' );
    $replay_allowed = false;
    $replay_denied = $replay_request();
    pandatask_native_mcp_test_assert( 403 === $replay_denied->get_status() && 1 === $replay_calls, 'Revoked permission must deny cached data and leave the callback unexecuted.' );
    $replay_allowed = true;
    pandatask_native_mcp_test_assert( 409 === $replay_request( 'changed' )->get_status() && 1 === $replay_calls, 'A reused key with different data must conflict without executing the callback.' );
    echo "PASS idempotency dispatch skips callbacks and rechecks permissions\n";


    $unauthorized = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $other, 12, 'task_get', array( 'task_id' => $task_id ) ),
        'unauthorized task denial',
        false
    );
    pandatask_native_mcp_test_assert( isset( $unauthorized['error']['code'] ), 'Unauthorized task denial did not return a stable tool error.' );
    echo "PASS unauthorized task access is denied\n";

    $dry_run = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $owner, 13, 'task_checklist_update', array(
            'task_id'          => $task_id,
            'expected_version' => 0,
            'items'            => array( array( 'text' => 'Dry-run checklist item', 'checked' => false ) ),
            'dry_run'          => true,
        ) ),
        'checklist dry-run'
    );
    pandatask_native_mcp_test_assert( ! empty( $dry_run['data']['dry_run'] ) || ! empty( $dry_run['data']['would_execute'] ), 'Dry-run response did not describe the planned operation.' );
    $checklist_initial = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $owner, 14, 'task_checklist_get', array( 'task_id' => $task_id ) ),
        'initial checklist read'
    );
    $checklist_version = (int) ( $checklist_initial['data']['checklist_version'] ?? 0 );
    pandatask_native_mcp_test_assert( 0 === $checklist_version, 'Dry-run changed checklist version.' );
    $checklist_write = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $owner, 15, 'task_checklist_update', array(
            'task_id'          => $task_id,
            'expected_version' => 0,
            'items'            => array( array( 'text' => 'CAS checklist item', 'checked' => false ) ),
            'idempotency_key'  => 'native-checklist-cas-1',
            'response_mode'    => 'full',
        ) ),
        'checklist CAS write'
    );
    pandatask_native_mcp_test_assert( 1 === (int) ( $checklist_write['data']['checklist_version'] ?? -1 ), 'Checklist CAS write did not advance to version one.' );
    $checklist_conflict = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $owner, 16, 'task_checklist_update', array(
            'task_id'          => $task_id,
            'expected_version' => 0,
            'items'            => array( array( 'text' => 'Stale checklist item', 'checked' => true ) ),
        ) ),
        'checklist stale CAS conflict',
        false
    );
    pandatask_native_mcp_test_assert( 'pandatask_checklist_conflict' === (string) ( $checklist_conflict['error']['code'] ?? '' ), 'Checklist stale write did not return pandatask_checklist_conflict.' );
    echo "PASS checklist dry-run, write, and compare-and-set conflict\n";

    $note_create = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $owner, 17, 'task_private_note_update', array(
            'task_id'                => $task_id,
            'content'                => PANDATASK_NATIVE_MCP_TEST_SENTINEL,
            'share_with_assignees'   => true,
            'share_with_supervisors' => false,
            'expected_version'       => 0,
        ) ),
        'private-note create'
    );
    pandatask_native_mcp_test_assert( 1 === (int) ( $note_create['data']['private_note']['version'] ?? $note_create['data']['version'] ?? -1 ), 'Private-note create did not advance to version one: ' . wp_json_encode( $note_create ) );
    $assignee_note = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $assignee, 18, 'task_private_note_get', array( 'task_id' => $task_id ) ),
        'shared assignee private-note read'
    );
    pandatask_native_mcp_test_assert( false === (bool) ( $assignee_note['data']['can_edit'] ?? true ), 'Shared assignee private-note read was not read-only.' );
    $assignee_write = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $assignee, 181, 'task_private_note_update', array(
            'task_id'                => $task_id,
            'content'                => 'assignee must not edit private note',
            'share_with_assignees'   => true,
            'share_with_supervisors' => false,
            'expected_version'       => 1,
        ) ),
        'shared assignee private-note write denial',
        false
    );
    pandatask_native_mcp_test_assert( isset( $assignee_write['error']['code'] ), 'Shared assignee private-note write was not denied.' );
    $note_conflict = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $owner, 19, 'task_private_note_update', array(
            'task_id'                => $task_id,
            'content'                => 'stale private note update',
            'share_with_assignees'   => true,
            'share_with_supervisors' => false,
            'expected_version'       => 0,
        ) ),
        'private-note stale conflict',
        false
    );
    pandatask_native_mcp_test_assert( 'pandatask_private_note_conflict' === (string) ( $note_conflict['error']['code'] ?? '' ), 'Private-note stale write did not return pandatask_private_note_conflict.' );
    $note_update = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $owner, 20, 'task_private_note_update', array(
            'task_id'                => $task_id,
            'content'                => 'owner private note revision two',
            'share_with_assignees'   => true,
            'share_with_supervisors' => false,
            'expected_version'       => 1,
        ) ),
        'private-note owner update'
    );
    pandatask_native_mcp_test_assert( 2 === (int) ( $note_update['data']['private_note']['version'] ?? $note_update['data']['version'] ?? -1 ), 'Private-note owner update did not advance to version two: ' . wp_json_encode( $note_update ) );
    $note_revoke = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $owner, 21, 'task_private_note_update', array(
            'task_id'                => $task_id,
            'content'                => 'owner private note revoked',
            'share_with_assignees'   => false,
            'share_with_supervisors' => false,
            'expected_version'       => 2,
        ) ),
        'private-note revoke share'
    );
    pandatask_native_mcp_test_assert( 3 === (int) ( $note_revoke['data']['private_note']['version'] ?? $note_revoke['data']['version'] ?? -1 ), 'Private-note revoke did not advance to version three: ' . wp_json_encode( $note_revoke ) );
    $assignee_revoked = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $assignee, 22, 'task_private_note_get', array( 'task_id' => $task_id ) ),
        'revoked assignee private-note read',
        false
    );
    pandatask_native_mcp_test_assert( isset( $assignee_revoked['error']['code'] ), 'Revoked assignee still received the private note.' );
    echo "PASS private-note owner/share/read-only/conflict/revoke behavior\n";

    $work_types = pandatask_native_mcp_test_tool_data( pandatask_native_mcp_test_tool_call( $owner, 23, 'work_type_list', array() ), 'work type list' );
    $types = $work_types['data'];
    if ( isset( $types['activity_types'] ) ) {
        $types = $types['activity_types'];
    }
    pandatask_native_mcp_test_assert( is_array( $types ) && ! empty( $types ), 'Work type list returned no activity types.' );
    $activity_type = (string) ( $types[0]['key'] ?? 'development' );
    $time_log = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $owner, 24, 'task_time_log', array(
            'task_id'          => $task_id,
            'duration_seconds' => 60,
            'activity_type'    => $activity_type,
            'work_date'        => gmdate( 'Y-m-d' ),
            'title'            => 'Native MCP task time fixture',
        ) ),
        'task_time_log default write'
    );
    pandatask_native_mcp_test_assert( ! empty( $time_log['ok'] ), 'task_time_log default write returned no success.' );
    $filtered_work_title = 'Native MCP filtered work fixture';
    $filtered_work_note  = 'Native MCP filtered search token';
    $work_date           = gmdate( 'Y-m-d' );
    $work_log = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $owner, 25, 'work_log', array(
            'title'            => $filtered_work_title,
            'notes'            => $filtered_work_note,
            'activity_type'    => $activity_type,
            'work_date'        => $work_date,
            'duration_seconds' => 60,
            'allocations'      => array( array( 'task_id' => $task_id, 'seconds' => 60 ) ),
            'response_mode'    => 'full',
        ) ),
        'work_log explicit write'
    );
    pandatask_native_mcp_test_assert( ! empty( $work_log['ok'] ), 'work_log explicit write returned no success.' );

    $filtered_work_list = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $owner, 250, 'work_list', array(
            'start_date'    => $work_date,
            'end_date'      => $work_date,
            'search'        => $filtered_work_note,
            'activity_type' => $activity_type,
            'capacity'      => 'unspecified',
            'kind'          => 'entry',
            'board_name'    => $board,
            'project_id'    => $project_id,
            'sort_by'       => 'work_date',
            'order'         => 'desc',
            'limit'         => 20,
            'offset'        => 0,
        ) ),
        'filtered personal work list'
    );
    $filtered_entries = $filtered_work_list['data']['entries'] ?? array();
    pandatask_native_mcp_test_assert( is_array( $filtered_entries ), 'Filtered work_list returned no entries collection.' );
    $matching_work_entries = array_filter(
        $filtered_entries,
        static fn( $entry ) => ( $entry['title'] ?? '' ) === $filtered_work_title
    );
    pandatask_native_mcp_test_assert( ! empty( $matching_work_entries ), 'Filtered work_list did not forward the literal notes search and entry filters.' );

    $filtered_work_report = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $owner, 251, 'work_report', array(
            'period'            => 'custom',
            'start_date'        => $work_date,
            'end_date'          => $work_date,
            'search'            => $filtered_work_note,
            'activity_type'     => $activity_type,
            'capacity'          => 'unspecified',
            'kind'              => 'entry',
            'board_name'        => $board,
            'project_id'        => $project_id,
            'breakdown_sort_by' => 'name',
            'breakdown_order'   => 'asc',
        ) ),
        'filtered personal work report'
    );
    pandatask_native_mcp_test_assert( (int) ( $filtered_work_report['data']['entry_count'] ?? 0 ) >= 1, 'Filtered work_report did not include the matching work entry.' );
    pandatask_native_mcp_test_assert( 60 === (int) ( $filtered_work_report['data']['total_seconds'] ?? -1 ) && 'allocation' === ( $filtered_work_report['data']['duration_basis'] ?? '' ), 'Board-plus-project HTTP report must count the matching 60-second allocation.' );
    $project_only_report = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $owner, 252, 'work_report', array(
            'period' => 'custom', 'start_date' => $work_date, 'end_date' => $work_date,
            'project_id' => $project_id, 'search' => $filtered_work_note,
        ) ),
        'project-only personal work report'
    );
    pandatask_native_mcp_test_assert( 60 === (int) ( $project_only_report['data']['total_seconds'] ?? -1 ), 'Project-only HTTP report must select the matching allocation.' );
    $mismatched_project_report = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $owner, 253, 'work_report', array(
            'period' => 'custom', 'start_date' => $work_date, 'end_date' => $work_date,
            'project_id' => $project_id + 2147483647,
        ) ),
        'unmatched project work report'
    );
    pandatask_native_mcp_test_assert( 0 === (int) ( $mismatched_project_report['data']['total_seconds'] ?? -1 ), 'An unmatched project must produce an empty report rather than unfiltered work.' );
    echo "PASS personal filtered work-list and report HTTP forwarding\n";

    $task_work = pandatask_native_mcp_test_tool_data( pandatask_native_mcp_test_tool_call( $owner, 26, 'task_work_get', array( 'task_id' => $task_id ) ), 'task work read' );
    pandatask_native_mcp_test_assert( isset( $task_work['data']['entries'] ) && is_array( $task_work['data']['entries'] ), 'task_work_get returned no entries collection.' );
    $work_seconds = 0;
    foreach ( $task_work['data']['entries'] as $entry ) {
        $work_seconds += (int) ( $entry['duration_seconds'] ?? 0 );
    }
    pandatask_native_mcp_test_assert( $work_seconds === 120, 'task_work_get did not report the intended 120 seconds of work: ' . wp_json_encode( $task_work['data'] ) );
    echo "PASS task_time_log, work_log, and task work read\n";

    $note_sentinel_restore = pandatask_native_mcp_test_tool_data(
        pandatask_native_mcp_test_tool_call( $owner, 27, 'task_private_note_update', array(
            'task_id'                => $task_id,
            'content'                => PANDATASK_NATIVE_MCP_TEST_SENTINEL,
            'share_with_assignees'   => false,
            'share_with_supervisors' => false,
            'expected_version'       => 3,
        ) ),
        'private-note sentinel restore for legacy session'
    );
    pandatask_native_mcp_test_assert( 4 === (int) ( $note_sentinel_restore['data']['private_note']['version'] ?? $note_sentinel_restore['data']['version'] ?? -1 ), 'Private-note sentinel restore did not create version four.' );
    $legacy_init = pandatask_native_mcp_test_legacy_initialize( $owner, 30 );
    pandatask_native_mcp_test_expect_status( $legacy_init, 200, '2025-11-25 initialize' );
    $legacy_session = pandatask_native_mcp_test_header( $legacy_init, 'Mcp-Session-Id' );
    pandatask_native_mcp_test_assert( '' !== $legacy_session, 'Legacy initialize did not issue a session ID.' );
    $legacy_initialized = pandatask_native_mcp_test_http(
        $owner,
        array( 'jsonrpc' => '2.0', 'method' => 'notifications/initialized' ),
        array( 'MCP-Protocol-Version' => '2025-11-25', 'Mcp-Session-Id' => $legacy_session )
    );
    pandatask_native_mcp_test_expect_status( $legacy_initialized, 202, '2025-11-25 initialized notification' );
    $legacy_tools = pandatask_native_mcp_test_legacy_call( $owner, $legacy_session, 31, 'task_private_note_get', array( 'task_id' => $task_id ) );
    $legacy_note = pandatask_native_mcp_test_tool_data( $legacy_tools, '2025-11-25 session private-note tools/call' );
    pandatask_native_mcp_test_assert( false !== strpos( serialize( $legacy_note ), PANDATASK_NATIVE_MCP_TEST_SENTINEL ), 'Legacy session private-note read did not return the sentinel body.' );
    $same_owner_reuse = pandatask_native_mcp_test_legacy_call( $owner_second, $legacy_session, 32, 'task_private_note_get', array( 'task_id' => $task_id ) );
    pandatask_native_mcp_test_expect_status( $same_owner_reuse, 404, 'legacy session reused by another Application Password of the same owner' );
    $reused_by_other = pandatask_native_mcp_test_legacy_call( $other, $legacy_session, 33, 'task_private_note_get', array( 'task_id' => $task_id ) );
    pandatask_native_mcp_test_expect_status( $reused_by_other, 404, 'legacy session reused by another Application Password user' );
    echo "PASS legacy initialize/session/tools call and actor-scoped session refusal\n";

    pandatask_native_mcp_test_no_sentinel_in_session_transients();
    echo "PASS no private-note sentinel in MCP session transients\n";
    echo "NATIVE MCP HTTP AUTH LIMITATION: none; loopback used WordPress HTTP with real Application Password headers.\n";
} catch ( Throwable $exception ) {
    fwrite( STDERR, 'NATIVE MCP INTEGRATION FAIL: ' . $exception->getMessage() . "\n" );
    exit( 1 );
}
