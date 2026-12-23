<?php

/**
 * Disposable, real-WordPress native MCP HTTP acceptance for inbox finishing.
 *
 * Run with WP-CLI inside the fixture created by
 * scripts/test-native-mcp-integration.sh:
 * PANDATASK_SYNTHETIC_NATIVE_MCP_TEST=1 wp eval-file tests/native-mcp-inbox-integration.php
 */

use Pandatask\Application\Category\CategoryService;
use Pandatask\Application\Project\ProjectService;

function pandatask_inbox_mcp_fail( $message ) {
	throw new RuntimeException( (string) $message );
}

function pandatask_inbox_mcp_assert( $condition, $message ) {
	if ( ! $condition ) {
		pandatask_inbox_mcp_fail( $message );
	}
}

function pandatask_inbox_mcp_credentials( $login, $name ) {
	$user = get_user_by( 'login', $login );
	pandatask_inbox_mcp_assert( $user, 'Synthetic user is missing: ' . $login );

	if ( ! class_exists( 'WP_Application_Passwords' ) ) {
		require_once ABSPATH . WPINC . '/class-wp-application-passwords.php';
	}

	$created = WP_Application_Passwords::create_new_application_password(
		(int) $user->ID,
		array( 'name' => $name )
	);
	pandatask_inbox_mcp_assert( ! is_wp_error( $created ) && is_array( $created ) && isset( $created[0] ), 'Could not create the fixture Application Password for ' . $login . '.' );

	return array(
		'user_id'  => (int) $user->ID,
		'username' => (string) $user->user_login,
		'password' => str_replace( ' ', '', (string) $created[0] ),
	);
}

function pandatask_inbox_mcp_http( $credentials, $payload, array $headers = array() ) {
	$request_headers = array(
		'Accept'        => 'application/json, text/event-stream',
		'Content-Type'  => 'application/json',
		'Authorization' => 'Basic ' . base64_encode( $credentials['username'] . ':' . $credentials['password'] ),
	);
	foreach ( $headers as $name => $value ) {
		$request_headers[ $name ] = $value;
	}

	$response = wp_remote_request(
		home_url( '/wp-json/pandatask-mcp/v1/mcp' ),
		array(
			'method'             => 'POST',
			'timeout'            => 30,
			'redirection'        => 0,
			'reject_unsafe_urls' => false,
			'sslverify'          => false,
			'headers'            => $request_headers,
			'body'               => wp_json_encode( $payload ),
		)
	);
	if ( is_wp_error( $response ) ) {
		pandatask_inbox_mcp_fail( 'Loopback HTTP request failed: ' . $response->get_error_message() );
	}

	return $response;
}

function pandatask_inbox_mcp_call( $credentials, $id, $name, array $arguments ) {
	$params = array(
		'_meta'     => array(
			'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
			'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
			'io.modelcontextprotocol/clientInfo'         => array( 'name' => 'pandatask-native-inbox-fixture', 'version' => '1.0.0' ),
		),
		'name'      => $name,
		'arguments' => $arguments,
	);
	$response = pandatask_inbox_mcp_http(
		$credentials,
		array( 'jsonrpc' => '2.0', 'id' => $id, 'method' => 'tools/call', 'params' => $params ),
		array(
			'MCP-Protocol-Version' => '2026-07-28',
			'Mcp-Method'           => 'tools/call',
			'Mcp-Name'             => $name,
		)
	);

	$status = (int) wp_remote_retrieve_response_code( $response );
	$raw    = (string) wp_remote_retrieve_body( $response );
	pandatask_inbox_mcp_assert( 200 === $status, $name . ': expected HTTP 200, got ' . $status . '; body=' . substr( $raw, 0, 500 ) );
	$body = json_decode( $raw, true );
	pandatask_inbox_mcp_assert( is_array( $body ) && isset( $body['result'] ) && ! isset( $body['error'] ), $name . ': JSON-RPC error: ' . substr( $raw, 0, 500 ) );
	$result = $body['result'];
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
	pandatask_inbox_mcp_assert( is_array( $data ), $name . ': missing structured tool result.' );
	pandatask_inbox_mcp_assert( true === (bool) ( $data['ok'] ?? false ), $name . ': unexpected tool result: ' . wp_json_encode( $data ) );

	return $data;
}

function pandatask_inbox_mcp_ids( array $tool_data ) {
	$tasks = $tool_data['data']['tasks'] ?? array();
	return array_values( array_map( static fn( $task ) => (int) ( $task['id'] ?? 0 ), is_array( $tasks ) ? $tasks : array() ) );
}

function pandatask_inbox_mcp_task( array $tool_data ) {
	if ( isset( $tool_data['data']['task'] ) && is_array( $tool_data['data']['task'] ) ) {
		return $tool_data['data']['task'];
	}
	return is_array( $tool_data['data'] ?? null ) ? $tool_data['data'] : array();
}

try {
	pandatask_inbox_mcp_assert(
		defined( 'ABSPATH' ) && '1' === getenv( 'PANDATASK_SYNTHETIC_NATIVE_MCP_TEST' ) && 'pandatask_test' === DB_NAME,
		'Refusing to run outside the disposable synthetic native MCP database harness.'
	);
	pandatask_inbox_mcp_assert( class_exists( 'Pandatask\\Mcp\\HttpEndpoint' ), 'Native MCP endpoint classes are not loaded.' );
	add_filter( 'wp_is_application_passwords_supported', '__return_true', PHP_INT_MAX );
	add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );

	$owner    = pandatask_inbox_mcp_credentials( 'pandatask_test_owner', 'native-mcp-inbox-owner' );
	$board    = 'user_' . $owner['user_id'];
	wp_set_current_user( $owner['user_id'] );
	$project_id = ( new ProjectService() )->addProject(
		array(
			'board_name'  => $board,
			'name'        => 'Synthetic inbox filing project',
			'description' => 'Disposable inbox integration fixture.',
			'deadline'    => null,
		)
	);
	pandatask_inbox_mcp_assert( ! is_wp_error( $project_id ) && (int) $project_id > 0, 'Could not create the disposable inbox project.' );
	$project_id = (int) $project_id;
	$category_id = ( new CategoryService() )->addCategory( $board, 'Synthetic inbox filing category' );
	pandatask_inbox_mcp_assert( ! is_wp_error( $category_id ) && (int) $category_id > 0, 'Could not create the disposable inbox category.' );

	// Capture, list, read and file an inbox item through MCP.
	$captured = pandatask_inbox_mcp_call(
		$owner,
		101,
		'inbox_capture',
		array(
			'name'          => 'Synthetic MCP inbox item to file',
			'description'   => 'Disposable native MCP inbox fixture.',
			'response_mode' => 'full',
		)
	);
	$captured_task = pandatask_inbox_mcp_task( $captured );
	$file_task_id  = (int) ( $captured_task['id'] ?? 0 );
	pandatask_inbox_mcp_assert( $file_task_id > 0, 'inbox_capture returned no task id.' );
	pandatask_inbox_mcp_assert( 'untriaged' === (string) ( $captured_task['inbox_state'] ?? '' ), 'A new capture must be untriaged.' );
	pandatask_inbox_mcp_assert( 'pending' === (string) ( $captured_task['status'] ?? '' ), 'A new capture must be open.' );

	$listed = pandatask_inbox_mcp_call( $owner, 102, 'inbox_list', array( 'limit' => 100 ) );
	pandatask_inbox_mcp_assert( in_array( $file_task_id, pandatask_inbox_mcp_ids( $listed ), true ), 'Default inbox_list did not return the new open capture.' );
	$listed_all = pandatask_inbox_mcp_call( $owner, 103, 'inbox_list', array( 'status' => 'all', 'limit' => 100 ) );
	pandatask_inbox_mcp_assert( in_array( $file_task_id, pandatask_inbox_mcp_ids( $listed_all ), true ), 'inbox_list with status=all did not return the capture.' );

	$read = pandatask_inbox_mcp_call( $owner, 104, 'task_get', array( 'task_id' => $file_task_id ) );
	$read_task = pandatask_inbox_mcp_task( $read );
	pandatask_inbox_mcp_assert( 'untriaged' === (string) ( $read_task['inbox_state'] ?? '' ) && null === ( $read_task['project_id'] ?? null ), 'task_get did not read the captured inbox item.' );

	$renamed = pandatask_inbox_mcp_call(
		$owner,
		105,
		'task_update',
		array(
			'task_id'       => $file_task_id,
			'name'          => 'Synthetic MCP inbox item renamed',
			'project_id'    => 0,
			'category_id'   => 0,
			'response_mode' => 'full',
		)
	);
	$renamed_task = pandatask_inbox_mcp_task( $renamed );
	pandatask_inbox_mcp_assert( array_key_exists( 'inbox_state', $renamed_task ) && 'untriaged' === (string) $renamed_task['inbox_state'], 'An ordinary task_update that only renames must leave the inbox item in the inbox.' );

	$filed = pandatask_inbox_mcp_call(
		$owner,
		106,
		'task_update',
		array(
			'task_id'       => $file_task_id,
			'project_id'    => $project_id,
			'response_mode' => 'full',
		)
	);
	$filed_task = pandatask_inbox_mcp_task( $filed );
	pandatask_inbox_mcp_assert( array_key_exists( 'inbox_state', $filed_task ) && null === $filed_task['inbox_state'], 'task_update with a real project must clear inbox_state.' );
	pandatask_inbox_mcp_assert( $project_id === (int) ( $filed_task['project_id'] ?? 0 ), 'task_update did not store the chosen project.' );
	$read_filed = pandatask_inbox_mcp_task( pandatask_inbox_mcp_call( $owner, 107, 'task_get', array( 'task_id' => $file_task_id ) ) );
	pandatask_inbox_mcp_assert( null === ( $read_filed['inbox_state'] ?? null ) && $project_id === (int) ( $read_filed['project_id'] ?? 0 ), 'The filed task was not read back with a cleared inbox state and its project.' );
	$listed_after_filing = pandatask_inbox_mcp_call( $owner, 108, 'inbox_list', array( 'limit' => 100 ) );
	pandatask_inbox_mcp_assert( ! in_array( $file_task_id, pandatask_inbox_mcp_ids( $listed_after_filing ), true ), 'A filed item must leave the default inbox list.' );
	echo "PASS native MCP inbox capture, default list, read, unchanged edit and project filing\n";

	// Capture, mark reviewed, discard and restore a second inbox item through MCP.
	$captured_second = pandatask_inbox_mcp_call(
		$owner,
		201,
		'inbox_capture',
		array(
			'name'          => 'Synthetic MCP inbox item to discard',
			'response_mode' => 'full',
		)
	);
	$discard_task = pandatask_inbox_mcp_task( $captured_second );
	$discard_task_id = (int) ( $discard_task['id'] ?? 0 );
	pandatask_inbox_mcp_assert( $discard_task_id > 0, 'Second inbox_capture returned no task id.' );
	$listed_before_discard = pandatask_inbox_mcp_call( $owner, 202, 'inbox_list', array( 'limit' => 100 ) );
	pandatask_inbox_mcp_assert( in_array( $discard_task_id, pandatask_inbox_mcp_ids( $listed_before_discard ), true ), 'The second open capture is missing from inbox_list.' );

	$reviewed = pandatask_inbox_mcp_call(
		$owner,
		203,
		'inbox_set_state',
		array(
			'task_id'       => $discard_task_id,
			'state'         => 'reviewed',
			'response_mode' => 'full',
		)
	);
	$reviewed_task = pandatask_inbox_mcp_task( $reviewed );
	pandatask_inbox_mcp_assert( 'reviewed' === (string) ( $reviewed_task['inbox_state'] ?? '' ) && 'pending' === (string) ( $reviewed_task['status'] ?? '' ), 'inbox_set_state must mark reviewed without changing work status.' );

	$discarded = pandatask_inbox_mcp_call(
		$owner,
		204,
		'inbox_discard',
		array(
			'task_id'       => $discard_task_id,
			'discarded'     => true,
			'response_mode' => 'full',
		)
	);
	$discarded_task = pandatask_inbox_mcp_task( $discarded );
	pandatask_inbox_mcp_assert( 1 === (int) ( $discarded_task['archived'] ?? 0 ), 'inbox_discard true must archive the item.' );
	pandatask_inbox_mcp_assert( 'reviewed' === (string) ( $discarded_task['inbox_state'] ?? '' ), 'Discarding must keep the inbox state for restoring.' );
	$read_discarded = pandatask_inbox_mcp_task( pandatask_inbox_mcp_call( $owner, 205, 'task_get', array( 'task_id' => $discard_task_id ) ) );
	pandatask_inbox_mcp_assert( 1 === (int) ( $read_discarded['archived'] ?? 0 ), 'A discarded inbox item must read back archived.' );
	$listed_discarded = pandatask_inbox_mcp_call( $owner, 206, 'inbox_list', array( 'limit' => 100 ) );
	pandatask_inbox_mcp_assert( ! in_array( $discard_task_id, pandatask_inbox_mcp_ids( $listed_discarded ), true ), 'A discarded item must leave the default inbox list.' );

	$restored = pandatask_inbox_mcp_call(
		$owner,
		207,
		'inbox_discard',
		array(
			'task_id'       => $discard_task_id,
			'discarded'     => false,
			'response_mode' => 'full',
		)
	);
	$restored_task = pandatask_inbox_mcp_task( $restored );
	pandatask_inbox_mcp_assert( 0 === (int) ( $restored_task['archived'] ?? 1 ), 'inbox_discard false must un-archive the item.' );
	$listed_restored = pandatask_inbox_mcp_call( $owner, 208, 'inbox_list', array( 'limit' => 100 ) );
	pandatask_inbox_mcp_assert( in_array( $discard_task_id, pandatask_inbox_mcp_ids( $listed_restored ), true ), 'A restored item must return to the default inbox list.' );
	$read_restored = pandatask_inbox_mcp_task( pandatask_inbox_mcp_call( $owner, 209, 'task_get', array( 'task_id' => $discard_task_id ) ) );
	pandatask_inbox_mcp_assert( 0 === (int) ( $read_restored['archived'] ?? 1 ) && 'reviewed' === (string) ( $read_restored['inbox_state'] ?? '' ), 'A restored item must keep its identity and inbox state.' );
	echo "PASS native MCP inbox capture, reviewed state, discard and restore\n";
} catch ( Throwable $exception ) {
	fwrite( STDERR, 'NATIVE MCP INBOX INTEGRATION FAIL: ' . $exception->getMessage() . "\n" );
	exit( 1 );
}
