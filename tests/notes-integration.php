<?php

/**
 * Disposable HTTP acceptance checks for independent notes and native MCP.
 *
 * Run with WP-CLI in the synthetic fixture created by
 * scripts/test-native-mcp-integration.sh.
 */

use Pandatask\Application\Category\CategoryService;
use Pandatask\Application\Task\TaskService;
use Pandatask\Infrastructure\Persistence\ProjectRepository;
use Pandatask\Infrastructure\Setup\NoteSchema;

const PANDATASK_NOTES_INTEGRATION_SENTINEL = 'PANDATASK_NOTES_PRIVATE_SENTINEL_7c14';

function pandatask_notes_integration_fail( string $message ): never {
	throw new RuntimeException( $message );
}

function pandatask_notes_integration_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		pandatask_notes_integration_fail( $message );
	}
}

function pandatask_notes_integration_credentials( string $login, string $name ): array {
	$user = get_user_by( 'login', $login );
	pandatask_notes_integration_assert( $user instanceof WP_User, 'A required synthetic test user is missing.' );
	if ( ! class_exists( 'WP_Application_Passwords' ) ) {
		require_once ABSPATH . WPINC . '/class-wp-application-passwords.php';
	}
	$created = WP_Application_Passwords::create_new_application_password( (int) $user->ID, array( 'name' => $name ) );
	pandatask_notes_integration_assert( is_array( $created ) && isset( $created[0] ), 'Could not create a synthetic Application Password.' );
	return array(
		'user_id'  => (int) $user->ID,
		'username' => (string) $user->user_login,
		'password' => str_replace( ' ', '', (string) $created[0] ),
	);
}

function pandatask_notes_integration_headers( $response ): array {
	$headers = (array) wp_remote_retrieve_headers( $response );
	if ( isset( $headers[ "\0*\0data" ] ) && is_array( $headers[ "\0*\0data" ] ) ) {
		return $headers[ "\0*\0data" ];
	}
	return $headers;
}

function pandatask_notes_integration_header( $response, string $name ): string {
	foreach ( pandatask_notes_integration_headers( $response ) as $key => $value ) {
		if ( strtolower( (string) $key ) === strtolower( $name ) ) {
			return is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}
	}
	return '';
}

function pandatask_notes_integration_require_no_store( $response, string $label ): void {
	$cache_control = strtolower( pandatask_notes_integration_header( $response, 'Cache-Control' ) );
	pandatask_notes_integration_assert(
		false !== strpos( $cache_control, 'private' ) && false !== strpos( $cache_control, 'no-store' ),
		$label . ': expected private, no-store response headers.'
	);
}

function pandatask_notes_integration_http( ?array $credentials, string $path, string $method, ?array $payload = null, array $headers = array() ) {
	$url = home_url( $path );
	pandatask_notes_integration_assert(
		parse_url( $url, PHP_URL_HOST ) === parse_url( home_url(), PHP_URL_HOST ),
		'Refusing a non-loopback integration request.'
	);
	$request_headers = array_merge(
		array(
			'Accept'       => 'application/json, text/event-stream',
			'Content-Type' => 'application/json',
		),
		$headers
	);
	if ( null !== $credentials ) {
		$request_headers['Authorization'] = 'Basic ' . base64_encode( $credentials['username'] . ':' . $credentials['password'] );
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
		$args['body'] = wp_json_encode( $payload, JSON_THROW_ON_ERROR );
	}
	$response = wp_remote_request( $url, $args );
	pandatask_notes_integration_assert( ! is_wp_error( $response ), 'A synthetic loopback HTTP request failed.' );
	return $response;
}

function pandatask_notes_integration_response( $response, int $expected_status, string $label, bool $require_no_store = true ): array {
	$status = (int) wp_remote_retrieve_response_code( $response );
	pandatask_notes_integration_assert( $status === $expected_status, $label . ': unexpected HTTP status ' . $status . '.' );
	if ( $require_no_store ) {
		pandatask_notes_integration_require_no_store( $response, $label );
	}
	$raw  = (string) wp_remote_retrieve_body( $response );
	$data = json_decode( $raw, true );
	pandatask_notes_integration_assert( JSON_ERROR_NONE === json_last_error() && is_array( $data ), $label . ': expected a JSON object response.' );
	return array( 'body' => $data, 'raw' => $raw, 'status' => $status, 'response' => $response );
}

/** Compare JSON values strictly while ignoring object property order. */
function pandatask_notes_integration_same_json( mixed $expected, mixed $actual ): bool {
	if ( ! is_array( $expected ) || ! is_array( $actual ) ) {
		return $expected === $actual;
	}
	if ( count( $expected ) !== count( $actual ) || array_is_list( $expected ) !== array_is_list( $actual ) ) {
		return false;
	}
	foreach ( $expected as $key => $value ) {
		if ( ! array_key_exists( $key, $actual ) || ! pandatask_notes_integration_same_json( $value, $actual[ $key ] ) ) {
			return false;
		}
	}
	return true;
}

function pandatask_notes_integration_rest( ?array $credentials, string $method, string $path, ?array $payload, int $expected_status, string $label, array $headers = array() ): array {
	$response = pandatask_notes_integration_http( $credentials, '/wp-json/pandatask/v1' . $path, $method, $payload, $headers );
	return pandatask_notes_integration_response( $response, $expected_status, $label );
}

function pandatask_notes_integration_mcp_rpc( ?array $credentials, int $id, string $method, array $params = array() ): array {
	$params['_meta'] = array(
		'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
		'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
		'io.modelcontextprotocol/clientInfo'         => array( 'name' => 'pandatask-notes-fixture', 'version' => '1.0.0' ),
	);
	$headers = array( 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => $method );
	if ( 'tools/call' === $method && isset( $params['name'] ) ) {
		$headers['Mcp-Name'] = (string) $params['name'];
	}
	$response = pandatask_notes_integration_http(
		$credentials,
		'/wp-json/pandatask-mcp/v1/mcp',
		'POST',
		array( 'jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params ),
		$headers
	);
	$parsed = pandatask_notes_integration_response( $response, 200, 'native MCP ' . $method );
	$rpc    = $parsed['body'];
	pandatask_notes_integration_assert( isset( $rpc['jsonrpc'], $rpc['id'], $rpc['result'] ) && ! isset( $rpc['error'] ), 'Native MCP returned an invalid JSON-RPC result.' );
	return $rpc['result'];
}

function pandatask_notes_integration_tool( ?array $credentials, int $id, string $name, array $arguments ): array {
	$result = pandatask_notes_integration_mcp_rpc(
		$credentials,
		$id,
		'tools/call',
		array( 'name' => $name, 'arguments' => $arguments )
	);
	$data = $result['structuredContent'] ?? null;
	if ( ! is_array( $data ) ) {
		foreach ( (array) ( $result['content'] ?? array() ) as $block ) {
			if ( is_array( $block ) && 'text' === ( $block['type'] ?? '' ) ) {
				$candidate = json_decode( (string) ( $block['text'] ?? '' ), true );
				if ( is_array( $candidate ) ) {
					$data = $candidate;
					break;
				}
			}
		}
	}
	pandatask_notes_integration_assert( is_array( $data ) && array_key_exists( 'ok', $data ), 'Native MCP tool omitted structuredContent.' );
	return $data;
}

function pandatask_notes_integration_tool_http_status( array $data ): int {
	return (int) ( $data['error']['http_status'] ?? 0 );
}

function pandatask_notes_integration_capture_counts( int $creator, string $capture_id ): int {
	global $wpdb;
	$table = \Pandatask\Infrastructure\Persistence\DatabaseContext::getDbPrefix() . 'notes';
	return (int) $wpdb->get_var(
		$wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE created_by = %d AND capture_id = %s", $creator, $capture_id )
	);
}

function pandatask_notes_integration_note_state( int $note_id ): array {
	global $wpdb;
	$prefix     = \Pandatask\Infrastructure\Persistence\DatabaseContext::getDbPrefix();
	$notes      = $prefix . 'notes';
	$sources    = $prefix . 'note_sources';
	$references = $prefix . 'note_references';
	$revisions  = $prefix . 'note_revisions';
	$row        = $wpdb->get_row( $wpdb->prepare( "SELECT version, scope, board_name, owner_user_id, created_by, capture_id, title, instructions, category_id, trashed_at FROM `{$notes}` WHERE id = %d", $note_id ), ARRAY_A );
	pandatask_notes_integration_assert( is_array( $row ), 'A persisted fixture note disappeared.' );
	return array(
		'note'       => $row,
		'sources'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$sources}` WHERE note_id = %d", $note_id ) ),
		'references' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$references}` WHERE note_id = %d", $note_id ) ),
		'revisions'  => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$revisions}` WHERE note_id = %d", $note_id ) ),
	);
}

function pandatask_notes_integration_note_row( int $note_id ): array {
	global $wpdb;
	$table = \Pandatask\Infrastructure\Persistence\DatabaseContext::getDbPrefix() . 'notes';
	$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE id = %d", $note_id ), ARRAY_A );
	pandatask_notes_integration_assert( is_array( $row ), 'A persisted fixture note row is missing.' );
	return $row;
}

function pandatask_notes_integration_source_rows( int $note_id ): array {
	global $wpdb;
	$table = \Pandatask\Infrastructure\Persistence\DatabaseContext::getDbPrefix() . 'note_sources';
	return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE note_id = %d ORDER BY position, id", $note_id ), ARRAY_A );
}

function pandatask_notes_integration_option_names( ): array {
	global $wpdb;
	$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", '%' . $wpdb->esc_like( 'pandatask_idem' ) . '%' ) );
	return array_values( array_map( 'strval', (array) $names ) );
}

function pandatask_notes_integration_assert_no_sentinel_in_options(): void {
	global $wpdb;
	$values = $wpdb->get_col( "SELECT option_value FROM {$wpdb->options}" );
	pandatask_notes_integration_assert(
		false === strpos( serialize( $values ), PANDATASK_NOTES_INTEGRATION_SENTINEL ),
		'Private note content appeared in a serialized option or transient.'
	);
}

function pandatask_notes_integration_query_path( string $path, array $query ): string {
	return $path . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
}

function pandatask_notes_integration_create_task( int $actor, string $board, string $name ): int {
	wp_set_current_user( $actor );
	$id = ( new TaskService() )->createTask(
		array(
			'board_name'         => $board,
			'name'               => $name,
			'description'        => 'Synthetic disposable notes integration target.',
			'status'             => 'pending',
			'priority'           => 5,
			'task_type'          => 'task',
			'assigned_persons'   => array(),
			'supervisor_persons' => array(),
			'predecessors'       => array(),
		)
	);
	pandatask_notes_integration_assert( ! is_wp_error( $id ) && (int) $id > 0, 'Could not create a disposable task target.' );
	return (int) $id;
}

function pandatask_notes_integration_index_columns( array $rows, string $index_name ): array {
	$columns = array();
	foreach ( $rows as $row ) {
		if ( $index_name === $row['Key_name'] ) {
			$columns[(int) $row['Seq_in_index']] = (string) $row['Column_name'];
		}
	}
	ksort( $columns, SORT_NUMERIC );
	return array_values( $columns );
}


try {
	global $wpdb;

	pandatask_notes_integration_assert( defined( 'ABSPATH' ), 'WordPress is not bootstrapped.' );
	pandatask_notes_integration_assert(
		'1' === getenv( 'PANDATASK_SYNTHETIC_NATIVE_MCP_TEST' )
		&& defined( 'DB_NAME' ) && 'pandatask_test' === DB_NAME
		&& function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type(),
		'Refusing note mutations outside the local synthetic database fixture.'
	);
	pandatask_notes_integration_assert( class_exists( '\Pandatask\Mcp\HttpEndpoint' ), 'The native MCP endpoint is not loaded.' );
	pandatask_notes_integration_assert( class_exists( '\Pandatask\Mcp\NoteTools' ), 'Native note tools are not loaded.' );
	pandatask_notes_integration_assert( defined( 'PANDATASK_MCP_DRY_RUN' ) && false === PANDATASK_MCP_DRY_RUN, 'The fixture must have native MCP global dry-run disabled.' );
	add_filter( 'wp_is_application_passwords_supported', '__return_true', PHP_INT_MAX );
	add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );

	$suffix      = gmdate( 'YmdHis' ) . bin2hex( random_bytes( 3 ) );
	$owner       = pandatask_notes_integration_credentials( 'pandatask_test_owner', 'notes-fixture-owner-' . $suffix );
	$other       = pandatask_notes_integration_credentials( 'pandatask_test_other', 'notes-fixture-other-' . $suffix );
	$admin       = pandatask_notes_integration_credentials( 'pandatask_test_admin', 'notes-fixture-admin-' . $suffix );
	$owner_user  = get_user_by( 'id', $owner['user_id'] );
	$other_user  = get_user_by( 'id', $other['user_id'] );
	$owner_user->set_role( 'author' );
	$other_user->set_role( 'subscriber' );
	$shared_board  = 'native_notes_fixture';
	$private_board = 'user_' . $owner['user_id'];
	$other_board   = 'user_' . $other['user_id'];
	$passed        = array();

	$unauthenticated = pandatask_notes_integration_rest( null, 'GET', '/notes', null, 401, 'unauthenticated note list' );
	pandatask_notes_integration_assert( ! isset( $unauthenticated['body']['notes'] ), 'Unauthenticated REST exposed notes.' );

	$discovery = pandatask_notes_integration_mcp_rpc( $owner, 1001, 'tools/list' );
	$tool_names = array_map( static fn( $tool ) => (string) ( $tool['name'] ?? '' ), (array) ( $discovery['tools'] ?? array() ) );
	$note_tools = array( 'note_capture', 'note_list', 'note_get', 'note_update', 'note_link', 'note_unlink', 'note_publish', 'note_history', 'note_revision_restore', 'note_trash', 'note_restore' );
	foreach ( array_merge( $note_tools, array( 'task_private_note_get', 'task_private_note_update' ) ) as $required_tool ) {
		pandatask_notes_integration_assert( in_array( $required_tool, $tool_names, true ), 'Core native MCP discovery omitted a required note tool.' );
	}
	$passed[] = 'core discovery exposes independent note tools with existing private-task tools';

	$project = new ProjectRepository();
	$project_id = $project->create(
		array(
			'board_name'        => $shared_board,
			'parent_project_id' => null,
			'name'              => 'Synthetic notes project ' . $suffix,
			'description'       => 'Disposable notes integration target.',
			'deadline'          => null,
			'assigned_persons'  => array(),
			'supervisor_persons'=> array(),
		)
	);
	pandatask_notes_integration_assert( ! is_wp_error( $project_id ) && (int) $project_id > 0, 'Could not create a disposable project target.' );
	$project_id = (int) $project_id;
	$task_title = 'Synthetic notes task ' . $suffix;
	$task_id = pandatask_notes_integration_create_task( $admin['user_id'], $shared_board, $task_title );
	$private_category_id = ( new CategoryService() )->addCategory( $private_board, 'Synthetic notes category ' . $suffix );
	pandatask_notes_integration_assert( (int) $private_category_id > 0, 'Could not create a disposable private-board category.' );
	$other_private_task_id = pandatask_notes_integration_create_task( $other['user_id'], $other_board, 'Synthetic unrelated private task ' . $suffix );

	$other_capture_id = 'notes-other-private-' . $suffix;
	$other_capture = pandatask_notes_integration_rest(
		$other,
		'POST',
		'/notes',
		array( 'capture_id' => $other_capture_id, 'scope' => 'private', 'title' => 'Synthetic unrelated private note ' . $suffix, 'content' => 'Private target for the synthetic access test.', 'content_format' => 'plain' ),
		201,
		'other user private target capture'
	);
	$other_note_id = (int) ( $other_capture['body']['note']['id'] ?? 0 );
	pandatask_notes_integration_assert( $other_note_id > 0, 'Other user private target capture omitted its note identity.' );

	$source_locator = array(
		'book' => array(
			'chapter' => 3,
			'page' => 44,
			'marks' => array( array( 'kind' => 'paragraph', 'offsets' => array( 2, 17 ) ), array( 'kind' => 'section', 'label' => 'B.2' ) ),
		),
		'custom' => array( 'vendor_key' => array( 'deeply' => array( 'preserved' => true ) ) ),
	);
	$source = array(
		'kind'       => 'manual',
		'namespace'  => 'synthetic-fixture',
		'url'        => 'https://example.invalid/notes/' . $suffix,
		'external_id'=> 'notes-source-' . $suffix,
		'title'      => 'Synthetic source ' . $suffix,
		'excerpt'    => 'A source locator fixture; no URL is fetched.',
		'locator'    => $source_locator,
	);
	$capture_id = 'notes-primary-capture-' . $suffix;
	$capture_args = array(
		'capture_id'      => $capture_id,
		'title'           => 'Synthetic notes fixture ' . $suffix . ' primary',
		'content'         => "# Notes fixture\n\n" . PANDATASK_NOTES_INTEGRATION_SENTINEL,
		'content_format'  => 'markdown',
		'instructions'    => 'Synthetic instruction content retained only on the private note.',
		'category_id'     => (int) $private_category_id,
		'sources'         => array( $source ),
		'response_mode'   => 'full',
	);
	$owner_user->set_role( 'subscriber' );
	$captured = pandatask_notes_integration_tool( $owner, 1002, 'note_capture', $capture_args );
	pandatask_notes_integration_assert( ! empty( $captured['ok'] ), 'Native note capture failed.' );
	$captured_value = $captured['data'] ?? array();
	$private_note = $captured_value['note'] ?? array();
	$note_id = (int) ( $private_note['id'] ?? 0 );
	pandatask_notes_integration_assert( $note_id > 0 && 'private' === ( $private_note['scope'] ?? '' ) && $private_board === ( $private_note['board_name'] ?? '' ), 'Native private capture returned the wrong audience.' );
	pandatask_notes_integration_assert( (int) ( $private_note['owner_user_id'] ?? 0 ) === $owner['user_id'] && 1 === (int) ( $private_note['version'] ?? 0 ), 'Native private capture returned the wrong owner or version.' );
	pandatask_notes_integration_assert( ! empty( $captured_value['persisted'] ) && empty( $captured_value['replayed'] ), 'The first native capture was not a persisted write.' );
	pandatask_notes_integration_assert( pandatask_notes_integration_same_json( $source_locator, $private_note['sources'][0]['locator'] ?? null ), 'Nested source locator keys or value types were not preserved.' );
	pandatask_notes_integration_assert( 1 === pandatask_notes_integration_capture_counts( $owner['user_id'], $capture_id ), 'Initial capture did not persist exactly one note.' );
	$initial_state = pandatask_notes_integration_note_state( $note_id );
	pandatask_notes_integration_assert( 1 === $initial_state['sources'] && 0 === $initial_state['references'] && 1 === $initial_state['revisions'], 'Initial capture did not persist one atomic note/source/revision bundle.' );
	$initial_source_id = (int) ( $private_note['sources'][0]['id'] ?? 0 );
	pandatask_notes_integration_assert( $initial_source_id > 0, 'Initial source row omitted its identity.' );
	pandatask_notes_integration_assert_no_sentinel_in_options();
	$passed[] = 'authenticated Markdown capture persists one private bundle and nested source locator';

	$replayed = pandatask_notes_integration_tool( $owner, 1003, 'note_capture', $capture_args );
	pandatask_notes_integration_assert( ! empty( $replayed['ok'] ) && ! empty( $replayed['data']['replayed'] ) && (int) ( $replayed['data']['note']['id'] ?? 0 ) === $note_id, 'An unchanged fresh-request capture did not replay the saved note.' );
	$changed_args = $capture_args;
	$changed_args['content'] .= "\n\nChanged request.";
	$changed = pandatask_notes_integration_tool( $owner, 1004, 'note_capture', $changed_args );
	pandatask_notes_integration_assert( empty( $changed['ok'] ) && 409 === pandatask_notes_integration_tool_http_status( $changed ), 'Changed content under an existing capture key did not conflict.' );
	$changed_json = wp_json_encode( $changed );
	pandatask_notes_integration_assert( false === strpos( (string) $changed_json, PANDATASK_NOTES_INTEGRATION_SENTINEL ), 'A capture conflict echoed private body content.' );
	pandatask_notes_integration_assert( 1 === pandatask_notes_integration_capture_counts( $owner['user_id'], $capture_id ) && pandatask_notes_integration_note_state( $note_id ) === $initial_state, 'Capture replay or conflict created duplicate or partial rows.' );

	$global_config = new \Pandatask\Mcp\Config();
	pandatask_notes_integration_assert( false === $global_config->defaultDryRun, 'Native MCP global dry-run unexpectedly remained enabled.' );
	$dry_capture_id = 'notes-local-dry-run-' . $suffix;
	$notes_table = \Pandatask\Infrastructure\Persistence\DatabaseContext::getDbPrefix() . 'notes';
	$before_dry_run = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$notes_table}`" );
	$dry_run = pandatask_notes_integration_tool(
		$owner,
		1005,
		'note_capture',
		array( 'capture_id' => $dry_capture_id, 'scope' => 'private', 'title' => 'Synthetic local dry run ' . $suffix, 'content' => 'Preview only.', 'content_format' => 'markdown', 'dry_run' => true, 'response_mode' => 'full' )
	);
	pandatask_notes_integration_assert( ! empty( $dry_run['ok'] ) && empty( $dry_run['data']['persisted'] ) && ! empty( $dry_run['data']['dry_run'] ), 'Local native dry-run did not return an unpersisted preview.' );
	pandatask_notes_integration_assert( $before_dry_run === (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$notes_table}`" ) && 0 === pandatask_notes_integration_capture_counts( $owner['user_id'], $dry_capture_id ), 'Local native dry-run created a durable note.' );
	$passed[] = 'fresh MCP capture replay, conflict, and local preview preserve durable idempotency';

	$owner_user->set_role( 'author' );
	$link_project = pandatask_notes_integration_rest( $owner, 'POST', '/notes/' . $note_id . '/references', array( 'expected_version' => 1, 'target_type' => 'project', 'target_id' => $project_id ), 200, 'link readable shared project' );
	pandatask_notes_integration_assert( 2 === (int) ( $link_project['body']['note']['version'] ?? 0 ), 'Project reference did not advance one note version.' );
	$link_task = pandatask_notes_integration_rest( $owner, 'POST', '/notes/' . $note_id . '/references', array( 'expected_version' => 2, 'target_type' => 'task', 'target_id' => $task_id ), 200, 'link readable shared task' );
	pandatask_notes_integration_assert( 3 === (int) ( $link_task['body']['note']['version'] ?? 0 ) && 2 === pandatask_notes_integration_note_state( $note_id )['references'], 'Task reference did not persist alongside the project reference.' );
	$task_reference = array_values( array_filter( (array) ( $link_task['body']['note']['references'] ?? array() ), static fn( $ref ) => 'task' === ( $ref['target_type'] ?? '' ) && $task_id === (int) ( $ref['target_id'] ?? 0 ) ) );
	pandatask_notes_integration_assert( 1 === count( $task_reference ) && $task_title === ( $task_reference[0]['name'] ?? null ), 'REST note link omitted the readable task title.' );
	$mcp_linked_note = pandatask_notes_integration_tool( $owner, 1011, 'note_get', array( 'note_id' => $note_id ) );
	$mcp_task_reference = array_values( array_filter( (array) ( $mcp_linked_note['data']['note']['references'] ?? array() ), static fn( $ref ) => 'task' === ( $ref['target_type'] ?? '' ) && $task_id === (int) ( $ref['target_id'] ?? 0 ) ) );
	pandatask_notes_integration_assert( ! empty( $mcp_linked_note['ok'] ) && 1 === count( $mcp_task_reference ) && $task_title === ( $mcp_task_reference[0]['name'] ?? null ), 'Native note_get omitted the readable task title.' );
	$current_version = 3;

	$immutable_before = pandatask_notes_integration_note_state( $note_id );
	$immutable_attempts = array(
		'scope'         => 'board',
		'owner_user_id' => $owner['user_id'] + 100,
		'created_by'    => $owner['user_id'] + 100,
		'capture_id'    => 'notes-mutated-capture-' . $suffix,
	);
	foreach ( $immutable_attempts as $field => $value ) {
		$attempt = pandatask_notes_integration_rest(
			$owner,
			'PATCH',
			'/notes/' . $note_id,
			array( 'expected_version' => $current_version, $field => $value ),
			400,
			'immutable note field ' . $field
		);
		pandatask_notes_integration_assert( false === strpos( $attempt['raw'], PANDATASK_NOTES_INTEGRATION_SENTINEL ), 'Immutable-field validation echoed private content.' );
		pandatask_notes_integration_assert( pandatask_notes_integration_note_state( $note_id ) === $immutable_before, 'An immutable-field rejection changed note rows.' );
	}

	$stale_content = 'STALE_WRITE_MUST_NOT_ECHO_' . PANDATASK_NOTES_INTEGRATION_SENTINEL;
	$stale_update = pandatask_notes_integration_rest(
		$owner,
		'PATCH',
		'/notes/' . $note_id,
		array( 'expected_version' => 777, 'content' => $stale_content, 'content_format' => 'plain' ),
		409,
		'stale note update'
	);
	$stale_data = (array) ( $stale_update['body']['data'] ?? array() );
	unset( $stale_data['status'] );
	pandatask_notes_integration_assert( array( 'current_version' ) === array_keys( $stale_data ) && $current_version === (int) $stale_data['current_version'], 'Stale note CAS did not return only the authorized current version.' );
	pandatask_notes_integration_assert( false === strpos( $stale_update['raw'], PANDATASK_NOTES_INTEGRATION_SENTINEL ), 'Stale note CAS echoed proposed private content.' );
	pandatask_notes_integration_assert( pandatask_notes_integration_note_state( $note_id ) === $immutable_before, 'Stale CAS changed note rows.' );

	$updated_source = array(
		'kind'        => 'web',
		'namespace'   => 'synthetic-fixture',
		'url'         => 'https://example.invalid/updated/' . $suffix,
		'external_id' => 'notes-updated-source-' . $suffix,
		'title'       => 'Synthetic updated source ' . $suffix,
		'locator'     => array( 'custom' => array( 'updated' => array( 'position' => 9 ) ) ),
	);
	$updated = pandatask_notes_integration_rest(
		$owner,
		'PATCH',
		'/notes/' . $note_id,
		array(
			'expected_version' => $current_version,
			'title'            => 'Synthetic notes fixture ' . $suffix . ' primary revised',
			'content'          => 'Current body for ' . $suffix . '. ' . PANDATASK_NOTES_INTEGRATION_SENTINEL,
			'content_format'   => 'plain',
			'instructions'     => 'Updated synthetic private instructions.',
			'sources'          => array( $updated_source ),
		),
		200,
		'owner compare-and-swap update'
	);
	$current_note = $updated['body']['note'] ?? array();
	$current_version = (int) ( $current_note['version'] ?? 0 );
	pandatask_notes_integration_assert( 4 === $current_version && 'Updated synthetic private instructions.' === ( $current_note['instructions'] ?? '' ), 'Successful note update did not persist mutable fields and advance one version.' );
	$current_source_rows = pandatask_notes_integration_source_rows( $note_id );
	pandatask_notes_integration_assert( 1 === count( $current_source_rows ) && (int) $current_source_rows[0]['id'] !== $initial_source_id, 'Source replacement did not leave exactly the replacement source.' );
	pandatask_notes_integration_assert( 2 === pandatask_notes_integration_note_state( $note_id )['references'] && 4 === pandatask_notes_integration_note_state( $note_id )['revisions'], 'Successful update changed unrelated references or wrote the wrong revision count.' );

	$other_user->set_role( 'author' );
	foreach ( array( array( 'project', $project_id ), array( 'task', $task_id ) ) as $target ) {
		$target_response = pandatask_notes_integration_http( $other, '/wp-json/pandatask/v1/' . $target[0] . 's/' . $target[1], 'GET' );
		pandatask_notes_integration_response( $target_response, 200, 'other author can read shared ' . $target[0], false );
		$other_inverse = pandatask_notes_integration_rest(
			$other,
			'GET',
			pandatask_notes_integration_query_path( '/notes', array( 'target_type' => $target[0], 'target_id' => $target[1], 'scope' => 'visible' ) ),
			null,
			200,
			'other author inverse filter cannot discover private note'
		)['body'];
		pandatask_notes_integration_assert( 0 === (int) ( $other_inverse['total'] ?? -1 ) && empty( $other_inverse['notes'] ), 'An authorized target reader discovered a private note through inverse filtering.' );
	}

	$owner_private_list = pandatask_notes_integration_rest(
		$owner,
		'GET',
		pandatask_notes_integration_query_path( '/notes', array( 'scope' => 'private', 'search' => $suffix, 'page' => 1, 'per_page' => 2 ) ),
		null,
		200,
		'private note summary page one'
	)['body'];
	pandatask_notes_integration_assert( 1 === (int) ( $owner_private_list['total'] ?? -1 ) && 1 === count( (array) ( $owner_private_list['notes'] ?? array() ) ) && 1 === (int) ( $owner_private_list['total_pages'] ?? 0 ), 'Visible private note totals or pagination did not match the synthetic captures.' );
	foreach ( (array) $owner_private_list['notes'] as $summary ) {
		pandatask_notes_integration_assert( ! array_key_exists( 'content', $summary ) && ! array_key_exists( 'instructions', $summary ), 'A note list returned full content or instructions instead of a summary.' );
	}
	$page_two = pandatask_notes_integration_rest(
		$owner,
		'GET',
		pandatask_notes_integration_query_path( '/notes', array( 'scope' => 'private', 'search' => $suffix, 'page' => 2, 'per_page' => 2 ) ),
		null,
		200,
		'private note summary page two'
	)['body'];
	pandatask_notes_integration_assert( 1 === (int) $page_two['total'] && empty( $page_two['notes'] ) && 2 === (int) $page_two['page'] && 1 === (int) $page_two['total_pages'], 'Private note pagination returned an incorrect out-of-range page.' );

	foreach ( array( $other, $admin ) as $reader ) {
		$denied_note = pandatask_notes_integration_rest( $reader, 'GET', '/notes/' . $note_id, null, 404, 'private note read denial' );
		$denied_history = pandatask_notes_integration_rest( $reader, 'GET', '/notes/' . $note_id . '/revisions', null, 404, 'private note history denial' );
		pandatask_notes_integration_assert( false === strpos( $denied_note['raw'] . $denied_history['raw'], PANDATASK_NOTES_INTEGRATION_SENTINEL ), 'A denied private note read leaked body content.' );
		$search = pandatask_notes_integration_rest(
			$reader,
			'GET',
			pandatask_notes_integration_query_path( '/notes', array( 'scope' => 'visible', 'search' => 'Synthetic notes fixture ' . $suffix . ' primary revised' ) ),
			null,
			200,
			'private note search visibility'
		)['body'];
		pandatask_notes_integration_assert( 0 === (int) ( $search['total'] ?? -1 ) && empty( $search['notes'] ), 'Private note search leaked a hidden note or count.' );
	}
	$passed[] = 'REST edits enforce immutable identity, CAS, summary pagination, and owner-only reads';

	$before_link_rejection = pandatask_notes_integration_note_state( $note_id );
	foreach ( array( array( 'task', $other_private_task_id ), array( 'note', $other_note_id ) ) as $target ) {
		$denied_response = pandatask_notes_integration_http(
			$owner,
			'/wp-json/pandatask/v1/notes/' . $note_id . '/references',
			'POST',
			array( 'expected_version' => $current_version, 'target_type' => $target[0], 'target_id' => $target[1] ),
		);
		$denied_status = (int) wp_remote_retrieve_response_code( $denied_response );
		$denied_link = pandatask_notes_integration_response( $denied_response, $denied_status, 'private target reference denial' );
		pandatask_notes_integration_assert( in_array( $denied_status, array( 400, 403 ), true ), 'A private target reference was not denied.' );
		pandatask_notes_integration_assert( false === strpos( $denied_link['raw'], PANDATASK_NOTES_INTEGRATION_SENTINEL ), 'A denied reference write echoed private note content.' );
		pandatask_notes_integration_assert( ! isset( $denied_link['body']['data']['target_id'], $denied_link['body']['data']['name'], $denied_link['body']['data']['url'] ), 'A denied reference response disclosed target identity.' );
		pandatask_notes_integration_assert( pandatask_notes_integration_note_state( $note_id ) === $before_link_rejection, 'A denied reference write changed note, source, reference, or revision rows.' );
	}

	$revision_three = pandatask_notes_integration_rest( $owner, 'GET', '/notes/' . $note_id . '/revisions/3', null, 200, 'current private revision read' )['body']['revision'] ?? array();
	$revision_three_note = $revision_three['note'] ?? array();
	$initial_targets = array_map( static fn( $ref ) => (string) ( $ref['target_type'] ?? '' ) . ':' . (int) ( $ref['target_id'] ?? 0 ), (array) ( $revision_three_note['references'] ?? array() ) );
	pandatask_notes_integration_assert( in_array( 'project:' . $project_id, $initial_targets, true ) && in_array( 'task:' . $task_id, $initial_targets, true ), 'Private revision snapshot omitted readable project/task references.' );

	$category_clear = pandatask_notes_integration_rest( $owner, 'PATCH', '/notes/' . $note_id, array( 'expected_version' => $current_version, 'category_id' => null ), 200, 'clear private note category before visibility revocation' );
	$current_version = (int) ( $category_clear['body']['note']['version'] ?? 0 );
	pandatask_notes_integration_assert( 5 === $current_version && null === ( $category_clear['body']['note']['category_id'] ?? null ), 'Clearing note category did not create the expected version.' );
	$owner_user->set_role( 'subscriber' );
	$hidden_note = pandatask_notes_integration_rest( $owner, 'GET', '/notes/' . $note_id, null, 200, 'private owner read after shared-board permission revocation' )['body']['note'] ?? array();
	pandatask_notes_integration_assert( $current_version === (int) ( $hidden_note['version'] ?? 0 ) && empty( $hidden_note['references'] ), 'Revoked board targets remained visible from the owner private note.' );
	$hidden_revision = pandatask_notes_integration_rest( $owner, 'GET', '/notes/' . $note_id . '/revisions/3', null, 200, 'historical reference recheck after permission revocation' )['body']['revision']['note'] ?? array();
	pandatask_notes_integration_assert( empty( $hidden_revision['references'] ), 'Historical snapshot exposed a target whose current access was revoked.' );
	foreach ( array( array( 'project', $project_id ), array( 'task', $task_id ) ) as $target ) {
		foreach ( array( $owner, $other ) as $reader ) {
			$inverse = pandatask_notes_integration_rest(
				$reader,
				'GET',
				pandatask_notes_integration_query_path( '/notes', array( 'target_type' => $target[0], 'target_id' => $target[1], 'scope' => 'visible' ) ),
				null,
				200,
				'private inverse target filter after permission revocation'
			)['body'];
			pandatask_notes_integration_assert( 0 === (int) ( $inverse['total'] ?? -1 ) && empty( $inverse['notes'] ), 'An inverse target filter leaked a private note or hidden target count.' );
		}
	}
	$unfiled = pandatask_notes_integration_rest(
		$owner,
		'GET',
		pandatask_notes_integration_query_path( '/notes', array( 'scope' => 'private', 'search' => 'primary revised', 'unfiled' => 'true' ) ),
		null,
		200,
		'private note unfiled filtering after permission revocation'
	)['body'];
	pandatask_notes_integration_assert( 1 === (int) ( $unfiled['total'] ?? -1 ) && 1 === count( (array) ( $unfiled['notes'] ?? array() ) ), 'A private note with only inaccessible references did not become unfiled.' );
	$native_unfiled = pandatask_notes_integration_tool(
		$owner,
		1011,
		'note_list',
		array( 'scope' => 'private', 'search' => 'primary revised', 'unfiled' => true )
	);
	pandatask_notes_integration_assert( ! empty( $native_unfiled['ok'] ) && 1 === (int) ( $native_unfiled['data']['total'] ?? -1 ) && 1 === count( (array) ( $native_unfiled['data']['notes'] ?? array() ) ), 'Native note_list did not apply the current-access unfiled filter.' );
	$owner_user->set_role( 'author' );
	$passed[] = 'private ownership survives role changes while hidden references leave reads, history, counts, and filters';

	$category_assign = pandatask_notes_integration_rest( $owner, 'PATCH', '/notes/' . $note_id, array( 'expected_version' => $current_version, 'category_id' => (int) $private_category_id ), 200, 'restore private note category for deletion check' );
	$current_version = (int) ( $category_assign['body']['note']['version'] ?? 0 );
	pandatask_notes_integration_assert( 6 === $current_version, 'Category reassignment did not advance the note version.' );

	$stale_publish_key = 'notes-stale-publish-' . $suffix;
	$publish_base = array(
		'note_id'            => $note_id,
		'expected_version'   => $current_version - 1,
		'capture_id'          => $stale_publish_key,
		'board_name'          => $shared_board,
		'include_sources'     => true,
		'response_mode'       => 'full',
	);
	$stale_publish_before = pandatask_notes_integration_note_state( $note_id );
	$stale_publish = pandatask_notes_integration_tool( $owner, 1006, 'note_publish', $publish_base );
	pandatask_notes_integration_assert( empty( $stale_publish['ok'] ) && 409 === pandatask_notes_integration_tool_http_status( $stale_publish ), 'Stale publication did not fail with compare-and-swap conflict.' );
	pandatask_notes_integration_assert( false === strpos( wp_json_encode( $stale_publish ), PANDATASK_NOTES_INTEGRATION_SENTINEL ), 'Stale publication echoed private content.' );
	pandatask_notes_integration_assert( 0 === pandatask_notes_integration_capture_counts( $owner['user_id'], $stale_publish_key ) && pandatask_notes_integration_note_state( $note_id ) === $stale_publish_before, 'Stale publication created a partial destination or changed the original.' );

	$publish_args = array(
		'note_id'          => $note_id,
		'expected_version' => $current_version,
		'capture_id'        => 'notes-published-capture-' . $suffix,
		'board_name'        => $shared_board,
		'include_sources'   => true,
		'response_mode'     => 'full',
	);
	$original_before_publish = pandatask_notes_integration_note_state( $note_id );
	$private_at_publish = pandatask_notes_integration_rest( $owner, 'GET', '/notes/' . $note_id, null, 200, 'private current snapshot before publication' )['body']['note'] ?? array();
	$published = pandatask_notes_integration_tool( $owner, 1007, 'note_publish', $publish_args );
	pandatask_notes_integration_assert( ! empty( $published['ok'] ) && ! empty( $published['data']['persisted'] ) && empty( $published['data']['replayed'] ), 'Current private note did not publish as a persisted board note.' );
	$board_note = $published['data']['note'] ?? array();
	$board_note_id = (int) ( $board_note['id'] ?? 0 );
	pandatask_notes_integration_assert( $board_note_id > 0 && 'board' === ( $board_note['scope'] ?? '' ) && $shared_board === ( $board_note['board_name'] ?? '' ), 'Publication returned the wrong destination audience.' );
	pandatask_notes_integration_assert( 1 === (int) ( $board_note['version'] ?? 0 ) && '' === ( $board_note['instructions'] ?? null ), 'Publication copied non-default instructions or extra history.' );
	pandatask_notes_integration_assert( ( $board_note['content'] ?? null ) === ( $private_at_publish['content'] ?? false ), 'Publication did not use only the current private body snapshot.' );
	pandatask_notes_integration_assert( empty( $board_note['references'] ) || 1 === count( (array) $board_note['references'] ), 'Publication copied ordinary references despite their default being false.' );
	$published_refs = (array) ( $board_note['references'] ?? array() );
	foreach ( $published_refs as $reference ) {
		pandatask_notes_integration_assert( 'published_from' === ( $reference['relation_type'] ?? '' ), 'Publication copied a private note reference by default.' );
	}
	$published_sources = pandatask_notes_integration_source_rows( $board_note_id );
	$current_private_sources = pandatask_notes_integration_source_rows( $note_id );
	pandatask_notes_integration_assert( 1 === count( $published_sources ) && 1 === count( $current_private_sources ) && (int) $published_sources[0]['id'] !== (int) $current_private_sources[0]['id'], 'Publication did not create a fresh copy of the current source rows.' );
	pandatask_notes_integration_assert( 1 === pandatask_notes_integration_note_state( $board_note_id )['revisions'] && pandatask_notes_integration_note_state( $note_id ) === $original_before_publish, 'Publication copied private history or changed its source note.' );
	pandatask_notes_integration_assert( 1 === pandatask_notes_integration_capture_counts( $owner['user_id'], $publish_args['capture_id'] ), 'Publication did not create exactly one durable destination note.' );
	$publish_replay = pandatask_notes_integration_tool( $owner, 1008, 'note_publish', $publish_args );
	pandatask_notes_integration_assert( ! empty( $publish_replay['ok'] ) && ! empty( $publish_replay['data']['replayed'] ) && (int) ( $publish_replay['data']['note']['id'] ?? 0 ) === $board_note_id, 'An exact publication retry did not replay the saved board note.' );

	$other_user->set_role( 'author' );
	$other_board_note = pandatask_notes_integration_rest( $other, 'GET', '/notes/' . $board_note_id, null, 200, 'other author shared board note read' )['body']['note'] ?? array();
	pandatask_notes_integration_assert( $board_note_id === (int) ( $other_board_note['id'] ?? 0 ) && empty( $other_board_note['references'] ), 'A board reader saw the private source note reference.' );
	$other_original = pandatask_notes_integration_rest( $other, 'GET', '/notes/' . $note_id, null, 404, 'other author cannot read private publication source' );
	pandatask_notes_integration_assert( false === strpos( $other_original['raw'], PANDATASK_NOTES_INTEGRATION_SENTINEL ), 'Other author read the private original during publication.' );
	$owner_original = pandatask_notes_integration_rest( $owner, 'GET', '/notes/' . $note_id, null, 200, 'owner retains private original after publication' )['body']['note'] ?? array();
	pandatask_notes_integration_assert( $note_id === (int) ( $owner_original['id'] ?? 0 ) && false !== strpos( (string) ( $owner_original['content'] ?? '' ), PANDATASK_NOTES_INTEGRATION_SENTINEL ), 'Publication removed or changed the private original.' );
	$owner_board_note = pandatask_notes_integration_rest( $owner, 'GET', '/notes/' . $board_note_id, null, 200, 'owner publication reference read' )['body']['note'] ?? array();
	$owner_refs = (array) ( $owner_board_note['references'] ?? array() );
	pandatask_notes_integration_assert( 1 === count( $owner_refs ) && 'published_from' === ( $owner_refs[0]['relation_type'] ?? '' ) && $note_id === (int) ( $owner_refs[0]['target_id'] ?? 0 ), 'The source owner did not see the publication reference.' );

	$owner_user->set_role( 'subscriber' );
	$revoked_retry = pandatask_notes_integration_tool( $owner, 1009, 'note_publish', $publish_args );
	pandatask_notes_integration_assert( empty( $revoked_retry['ok'] ) && 403 === pandatask_notes_integration_tool_http_status( $revoked_retry ), 'A publication replay bypassed current board-write permission.' );
	pandatask_notes_integration_assert( false === strpos( wp_json_encode( $revoked_retry ), PANDATASK_NOTES_INTEGRATION_SENTINEL ), 'A denied publication replay leaked private body content.' );
	$owner_user->set_role( 'author' );

	$other_user->set_role( 'subscriber' );
	$revoked_board_get = pandatask_notes_integration_rest( $other, 'GET', '/notes/' . $board_note_id, null, 404, 'board note read after current permission revocation' );
	$revoked_mcp_get = pandatask_notes_integration_tool( $other, 1010, 'note_get', array( 'note_id' => $board_note_id ) );
	pandatask_notes_integration_assert( empty( $revoked_mcp_get['ok'] ) && 404 === pandatask_notes_integration_tool_http_status( $revoked_mcp_get ), 'Native note_get bypassed current board-read permission.' );
	$revoked_board_list = pandatask_notes_integration_rest(
		$other,
		'GET',
		pandatask_notes_integration_query_path( '/notes', array( 'scope' => 'board', 'board_name' => $shared_board, 'search' => 'Synthetic notes fixture ' . $suffix ) ),
		null,
		200,
		'board note list after current permission revocation'
	)['body'];
	pandatask_notes_integration_assert( 0 === (int) ( $revoked_board_list['total'] ?? -1 ) && empty( $revoked_board_list['notes'] ), 'Board listing retained notes after the reader lost board access.' );
	pandatask_notes_integration_assert( false === strpos( $revoked_board_get['raw'], PANDATASK_NOTES_INTEGRATION_SENTINEL ) && false === strpos( wp_json_encode( $revoked_board_list ), PANDATASK_NOTES_INTEGRATION_SENTINEL ) && false === strpos( wp_json_encode( $revoked_mcp_get ), PANDATASK_NOTES_INTEGRATION_SENTINEL ), 'Revoked board permission leaked published content.' );
	$other_user->set_role( 'author' );
	$passed[] = 'publication creates a fresh current-version board snapshot and rechecks both readers on replay';

	$private_row_before_cleanup = pandatask_notes_integration_note_row( $note_id );
	$state_before_task_delete = pandatask_notes_integration_note_state( $note_id );
	wp_set_current_user( $owner['user_id'] );
	$task_deleted = ( new TaskService() )->deleteTask( $task_id );
	pandatask_notes_integration_assert( true === $task_deleted, 'Existing task deletion workflow failed for the synthetic target.' );
	$after_task_delete = pandatask_notes_integration_note_state( $note_id );
	pandatask_notes_integration_assert( $after_task_delete['note']['version'] === (string) ( (int) $state_before_task_delete['note']['version'] + 1 ) && 1 === $after_task_delete['references'] && $after_task_delete['revisions'] === $state_before_task_delete['revisions'] + 1, 'Task deletion did not unlink and revise the preserved note.' );
	pandatask_notes_integration_assert( pandatask_notes_integration_note_row( $note_id )['capture_id'] === $private_row_before_cleanup['capture_id'], 'Task deletion changed private note identity.' );
	$after_task_http = pandatask_notes_integration_rest( $owner, 'GET', '/notes/' . $note_id, null, 200, 'note read after task target deletion' )['body']['note'] ?? array();
	pandatask_notes_integration_assert( 1 === count( (array) ( $after_task_http['references'] ?? array() ) ) && 'project' === ( $after_task_http['references'][0]['target_type'] ?? '' ), 'Task deletion did not remove only the task reference through the notes API.' );

	$project_deleted = $project->delete( $project_id );
	pandatask_notes_integration_assert( true === $project_deleted, 'Existing project deletion workflow failed for the synthetic target.' );
	$after_project_delete = pandatask_notes_integration_note_state( $note_id );
	pandatask_notes_integration_assert( $after_project_delete['note']['version'] === (string) ( (int) $after_task_delete['note']['version'] + 1 ) && 0 === $after_project_delete['references'] && $after_project_delete['revisions'] === $after_task_delete['revisions'] + 1, 'Project deletion did not unlink and revise the preserved note.' );
	$after_project_http = pandatask_notes_integration_rest( $owner, 'GET', '/notes/' . $note_id, null, 200, 'note read after project target deletion' )['body']['note'] ?? array();
	pandatask_notes_integration_assert( empty( $after_project_http['references'] ), 'Project deletion left a visible reference in the notes API.' );

	$category_deleted = ( new CategoryService() )->deleteCategory( (int) $private_category_id, $private_board );
	pandatask_notes_integration_assert( true === $category_deleted, 'Existing category deletion workflow failed for the synthetic category.' );
	$after_category_delete = pandatask_notes_integration_note_state( $note_id );
	pandatask_notes_integration_assert( null === $after_category_delete['note']['category_id'] && $after_category_delete['revisions'] === $after_project_delete['revisions'] + 1, 'Category deletion did not clear the note category and record a revision.' );
	pandatask_notes_integration_assert( $note_id > 0 && null !== $after_category_delete['note']['capture_id'], 'Cleanup deleted or reidentified the original private note.' );
	$after_category_http = pandatask_notes_integration_rest( $owner, 'GET', '/notes/' . $note_id, null, 200, 'note read after category deletion' )['body']['note'] ?? array();
	pandatask_notes_integration_assert( null === ( $after_category_http['category_id'] ?? null ), 'Category deletion did not clear the category through the notes API.' );

	$restore_revision = pandatask_notes_integration_rest(
		$owner,
		'POST',
		'/notes/' . $note_id . '/revisions/3/restore',
		array( 'expected_version' => (int) $after_category_delete['note']['version'] ),
		200,
		'restore an old private snapshot after target deletion'
	)['body']['note'] ?? array();
	pandatask_notes_integration_assert( (int) $restore_revision['version'] === (int) $after_category_delete['note']['version'] + 1, 'Revision restore did not create a new version.' );
	pandatask_notes_integration_assert( 'private' === ( $restore_revision['scope'] ?? '' ) && (int) $restore_revision['owner_user_id'] === $owner['user_id'] && (int) $restore_revision['created_by'] === $owner['user_id'] && $capture_id === ( $restore_revision['capture_id'] ?? '' ), 'Revision restore changed immutable audience or capture identity.' );
	pandatask_notes_integration_assert( null === ( $restore_revision['category_id'] ?? null ) && empty( $restore_revision['references'] ), 'Revision restore resurrected deleted or inaccessible targets.' );
	$restored_sources = pandatask_notes_integration_source_rows( $note_id );
	pandatask_notes_integration_assert( 1 === count( $restored_sources ) && 'https://example.invalid/notes/' . $suffix === $restored_sources[0]['url'], 'Revision restore did not restore the old snapshot source.' );

	$state_before_stale_trash = pandatask_notes_integration_note_state( $note_id );
	$stale_trash = pandatask_notes_integration_rest( $owner, 'POST', '/notes/' . $note_id . '/trash', array( 'expected_version' => (int) $state_before_stale_trash['note']['version'] - 1, 'title' => $stale_content ), 409, 'stale trash CAS' );
	$stale_trash_details = (array) ( $stale_trash['body']['data'] ?? array() );
	unset( $stale_trash_details['status'] );
	pandatask_notes_integration_assert( array( 'current_version' ) === array_keys( $stale_trash_details ) && false === strpos( $stale_trash['raw'], PANDATASK_NOTES_INTEGRATION_SENTINEL ), 'Stale trash error leaked private details or content.' );
	pandatask_notes_integration_assert( pandatask_notes_integration_note_state( $note_id ) === $state_before_stale_trash, 'Stale trash CAS changed note rows.' );

	$trashed = pandatask_notes_integration_rest( $owner, 'POST', '/notes/' . $note_id . '/trash', array( 'expected_version' => (int) $state_before_stale_trash['note']['version'] ), 200, 'trash private note' )['body']['note'] ?? array();
	pandatask_notes_integration_assert( ! empty( $trashed['trashed_at'] ) && (int) $trashed['version'] === (int) $state_before_stale_trash['note']['version'], 'Trash did not record a reversible state on the current version.' );
	foreach ( array( 'active' => 0, 'trash' => 1, 'all' => 1 ) as $state => $expected ) {
		$filtered = pandatask_notes_integration_rest(
			$owner,
			'GET',
			pandatask_notes_integration_query_path( '/notes', array( 'scope' => 'private', 'search' => 'primary', 'state' => $state ) ),
			null,
			200,
			'note state filter ' . $state
		)['body'];
		pandatask_notes_integration_assert( (int) ( $filtered['total'] ?? -1 ) === $expected, 'Note state filtering returned the wrong visible total.' );
	}
	$restored = pandatask_notes_integration_rest( $owner, 'POST', '/notes/' . $note_id . '/restore', array( 'expected_version' => (int) $trashed['version'] ), 200, 'restore trashed note' )['body']['note'] ?? array();
	pandatask_notes_integration_assert( null === ( $restored['trashed_at'] ?? null ) && (int) $restored['version'] === (int) $trashed['version'], 'Note restore did not return the note to active state on the same version.' );
	$passed[] = 'target and category deletion preserve notes, revision restore filters deleted edges, and trash is reversible';

	$rest_idem_before = pandatask_notes_integration_option_names();
	$shared_idempotency_key = 'notes-idempotency-header-' . $suffix;
	$rest_capture_a = 'notes-rest-a-' . $suffix;
	$rest_capture_b = 'notes-rest-b-' . $suffix;
	$rest_payload_a = array( 'capture_id' => $rest_capture_a, 'scope' => 'private', 'title' => 'Synthetic notes fixture ' . $suffix . ' REST A', 'content' => 'Direct REST durable capture A.', 'content_format' => 'plain' );
	$rest_payload_b = array( 'capture_id' => $rest_capture_b, 'scope' => 'private', 'title' => 'Synthetic notes fixture ' . $suffix . ' REST B', 'content' => 'Direct REST durable capture B.', 'content_format' => 'plain' );
	$rest_a                 = pandatask_notes_integration_rest( $owner, 'POST', '/notes', $rest_payload_a, 201, 'direct REST capture A', array( 'Idempotency-Key' => $shared_idempotency_key ) );
	$rest_b                 = pandatask_notes_integration_rest( $owner, 'POST', '/notes', $rest_payload_b, 201, 'direct REST capture B with repeated generic key', array( 'Idempotency-Key' => $shared_idempotency_key ) );
	pandatask_notes_integration_assert( true === ( $rest_a['body']['persisted'] ?? null ) && true === ( $rest_b['body']['persisted'] ?? null ), 'Direct REST captures omitted persisted receipts.' );
	pandatask_notes_integration_assert( empty( $rest_a['body']['replayed'] ) && empty( $rest_b['body']['replayed'] ) && (int) $rest_a['body']['note']['id'] !== (int) $rest_b['body']['note']['id'], 'Direct notes REST was replayed by the generic Idempotency-Key header.' );
	pandatask_notes_integration_assert( '' === pandatask_notes_integration_header( $rest_a['response'], 'X-Pandatask-Idempotency-Stored' ) && '' === pandatask_notes_integration_header( $rest_b['response'], 'X-Pandatask-Idempotency-Stored' ), 'Notes REST advertised generic transient replay storage.' );
	$rest_changed = pandatask_notes_integration_rest( $owner, 'POST', '/notes', array_merge( $rest_payload_a, array( 'content' => 'Changed direct REST payload ' . PANDATASK_NOTES_INTEGRATION_SENTINEL ) ), 409, 'direct REST durable capture conflict', array( 'Idempotency-Key' => $shared_idempotency_key ) );
	pandatask_notes_integration_assert( ! isset( $rest_changed['body']['persisted'] ), 'REST capture conflict advertised persistence.' );
	pandatask_notes_integration_assert( false === strpos( $rest_changed['raw'], PANDATASK_NOTES_INTEGRATION_SENTINEL ), 'Direct REST capture conflict leaked private content.' );
	$rest_replay = pandatask_notes_integration_rest( $owner, 'POST', '/notes', $rest_payload_a, 200, 'durable REST capture replay under new generic key', array( 'Idempotency-Key' => 'notes-idempotency-header-other-' . $suffix ) );
	pandatask_notes_integration_assert( true === ( $rest_replay['body']['persisted'] ?? null ), 'Direct REST capture replay omitted its persisted receipt.' );
	pandatask_notes_integration_assert( ! empty( $rest_replay['body']['replayed'] ) && (int) $rest_replay['body']['note']['id'] === (int) $rest_a['body']['note']['id'], 'REST capture_id did not control durable retry behavior.' );
	pandatask_notes_integration_assert( 1 === pandatask_notes_integration_capture_counts( $owner['user_id'], $rest_capture_a ) && 1 === pandatask_notes_integration_capture_counts( $owner['user_id'], $rest_capture_b ), 'REST capture retry or conflict created a duplicate note.' );
	pandatask_notes_integration_assert( pandatask_notes_integration_option_names() === $rest_idem_before, 'Notes REST wrote generic idempotency transient or lock options.' );

	$final_list = pandatask_notes_integration_rest(
		$owner,
		'GET',
		pandatask_notes_integration_query_path( '/notes', array( 'scope' => 'private', 'search' => $suffix, 'state' => 'active', 'page' => 1, 'per_page' => 2 ) ),
		null,
		200,
		'final private summary and visible count'
	)['body'];
	pandatask_notes_integration_assert( 3 === (int) ( $final_list['total'] ?? -1 ) && count( (array) $final_list['notes'] ) === 2 && 2 === (int) $final_list['total_pages'], 'List total did not match currently active notes visible to the owner.' );
	foreach ( (array) $final_list['notes'] as $summary ) {
		pandatask_notes_integration_assert( ! array_key_exists( 'content', $summary ) && ! array_key_exists( 'instructions', $summary ), 'Final list included full note data.' );
	}
	$final_page_two = pandatask_notes_integration_rest(
		$owner,
		'GET',
		pandatask_notes_integration_query_path( '/notes', array( 'scope' => 'private', 'search' => $suffix, 'state' => 'active', 'page' => 2, 'per_page' => 2 ) ),
		null,
		200,
		'final private summary page two'
	)['body'];
	pandatask_notes_integration_assert( 3 === (int) ( $final_page_two['total'] ?? -1 ) && 1 === count( (array) $final_page_two['notes'] ) && 2 === (int) $final_page_two['page'], 'Final visible note pagination did not return the expected remaining note.' );

	pandatask_notes_integration_assert( NoteSchema::verify_schema(), 'The note schema is missing required storage or uniqueness indexes.' );
	$prefix = \Pandatask\Infrastructure\Persistence\DatabaseContext::getDbPrefix();
	$notes_indexes = (array) $wpdb->get_results( "SHOW INDEX FROM `{$prefix}notes`", ARRAY_A );
	$revision_indexes = (array) $wpdb->get_results( "SHOW INDEX FROM `{$prefix}note_revisions`", ARRAY_A );
	$reference_indexes = (array) $wpdb->get_results( "SHOW INDEX FROM `{$prefix}note_references`", ARRAY_A );
	pandatask_notes_integration_assert( array( 'created_by', 'capture_id' ) === pandatask_notes_integration_index_columns( $notes_indexes, 'creator_capture' ), 'Capture uniqueness index is missing or malformed.' );
	pandatask_notes_integration_assert( array( 'note_id', 'version' ) === pandatask_notes_integration_index_columns( $revision_indexes, 'PRIMARY' ), 'Revision uniqueness index is missing or malformed.' );
	pandatask_notes_integration_assert( array( 'note_id', 'target_type', 'target_id', 'relation_type' ) === pandatask_notes_integration_index_columns( $reference_indexes, 'PRIMARY' ), 'Reference uniqueness index is missing or malformed.' );
	pandatask_notes_integration_assert_no_sentinel_in_options();
	$passed[] = 'REST capture keys control retries, summaries stay bounded, and SQL uniqueness constraints are present';

	$source_article = 'https://reading.example.test/' . $suffix;
	$make_grouped   = static function ( string $label, array $sources, array $extra = array() ) use ( $owner, $suffix ): array {
		return pandatask_notes_integration_rest( $owner, 'POST', '/notes', $extra + array( 'capture_id' => 'grouped-' . $label . '-' . $suffix, 'content' => 'grouping-' . $suffix . ' ' . $label, 'sources' => $sources ), 201, 'capture for grouping: ' . $label )['body']['note'];
	};
	$web_source     = static fn( string $url, string $excerpt = '' ): array => array( 'kind' => 'web', 'namespace' => 'web', 'url' => $url, 'title' => 'An article', 'excerpt' => $excerpt );
	$grouped_one    = $make_grouped( 'one', array( $web_source( $source_article, 'A passage' ) ) );
	$grouped_two    = $make_grouped( 'two', array( $web_source( $source_article . '/?utm_source=mail#later', 'Another passage' ) ) );
	$grouped_alone  = $make_grouped( 'alone', array() );
	$group_page     = static fn(): array => pandatask_notes_integration_rest( $owner, 'GET', pandatask_notes_integration_query_path( '/notes/groups', array( 'search' => 'grouping-' . $suffix ) ), null, 200, 'grouped notes' )['body'];
	$group_counts   = static function () use ( $group_page ): array {
		$counts = array_column( $group_page()['groups'], 'count' );
		sort( $counts );
		return $counts;
	};
	pandatask_notes_integration_assert( null === $grouped_alone['source_group'] && $grouped_one['source_group']['key'] === $grouped_two['source_group']['key'] && 'An article' === $grouped_one['source_group']['title'], 'Captured notes did not take their group from their sources.' );
	pandatask_notes_integration_assert( ! isset( $grouped_one['source_key'], $grouped_one['source_title'], $grouped_one['source_url'] ), 'Storage columns of the group reached the API.' );
	pandatask_notes_integration_assert( array( 1, 2 ) === $group_counts(), 'Notes from one page did not form one entry.' );
	$move  = static fn( int $id, int $version, $like, int $status, string $label ): array => pandatask_notes_integration_rest( $owner, 'POST', '/notes/' . $id . '/source', array( 'expected_version' => $version, 'like_note_id' => $like ), $status, $label )['body'];
	$moved = $move( (int) $grouped_alone['id'], 1, (int) $grouped_one['id'], 200, 'join a source' )['note'];
	pandatask_notes_integration_assert( $moved['source_group'] === $grouped_one['source_group'] && 1 === (int) $moved['version'] && array() === $moved['sources'] && array( 3 ) === $group_counts(), 'Moving a note changed more than its place.' );
	$edited = pandatask_notes_integration_rest( $owner, 'PATCH', '/notes/' . $moved['id'], array( 'expected_version' => 1, 'sources' => array( $web_source( 'https://elsewhere.example.test/' . $suffix ) ) ), 200, 'edit a moved note' )['body']['note'];
	pandatask_notes_integration_assert( $edited['source_group'] === $grouped_one['source_group'], 'Editing sources undid a move by hand.' );
	pandatask_notes_integration_assert( null === $move( (int) $edited['id'], 2, null, 200, 'stand alone' )['note']['source_group'] && array( 1, 2 ) === $group_counts(), 'A note could not be taken out of its group.' );
	// A place chosen by hand holds even when the note's own source once agreed with it.
	$chosen = $make_grouped( 'chosen', array( $web_source( 'https://first.example.test/' . $suffix ) ) );
	$move( (int) $chosen['id'], 1, (int) $grouped_one['id'], 200, 'choose a place' );
	foreach ( array( $source_article, 'https://third.example.test/' . $suffix ) as $edit => $address ) {
		$chosen = pandatask_notes_integration_rest( $owner, 'PATCH', '/notes/' . $chosen['id'], array( 'expected_version' => $edit + 1, 'sources' => array( $web_source( $address ) ) ), 200, 'edit the source of a placed note' )['body']['note'];
		pandatask_notes_integration_assert( $chosen['source_group'] === $grouped_one['source_group'] && ! isset( $chosen['source_moved'] ), 'A chosen place was given up after an edit.' );
	}
	$followed = pandatask_notes_integration_rest( $owner, 'PATCH', '/notes/' . $grouped_two['id'], array( 'expected_version' => 1, 'sources' => array( $web_source( 'https://elsewhere.example.test/' . $suffix ) ) ), 200, 'correct a source' )['body']['note'];
	pandatask_notes_integration_assert( $followed['source_group']['url'] === 'https://elsewhere.example.test/' . $suffix, 'A corrected source did not take its note along.' );
	$move( (int) $followed['id'], 1, null, 409, 'move with a stale version' );
	$move( (int) $followed['id'], 2, (int) $edited['id'], 400, 'join a note without a source' );
	$move( (int) $followed['id'], 2, 8999999999, 400, 'join an unknown note' );
	$on_board = $make_grouped( 'board', array(), array( 'scope' => 'board', 'board_name' => $board_note['board_name'] ) );
	$move( (int) $on_board['id'], 1, (int) $grouped_one['id'], 400, 'show a private source on a board' );
	pandatask_notes_integration_assert( null === pandatask_notes_integration_rest( $owner, 'GET', '/notes/' . $on_board['id'], null, 200, 'board note after a refused move' )['body']['note']['source_group'], 'A refused move changed the board note.' );

	$earlier = array( (int) $grouped_one['id'], (int) $followed['id'] );
	$stored  = static fn(): array => (array) $wpdb->get_results( $wpdb->prepare( "SELECT source_key, source_title, source_url, version, updated_at, updated_by FROM `{$prefix}notes` WHERE id IN (%d, %d) ORDER BY id", ...$earlier ), ARRAY_A );
	$before  = $stored();
	$wpdb->query( $wpdb->prepare( "UPDATE `{$prefix}notes` SET source_key = '', source_title = '', source_url = '' WHERE id IN (%d, %d)", ...$earlier ) );
	$taken_out = $move( (int) $chosen['id'], 3, null, 200, 'take a note with a source out' )['note'];
	delete_option( \Pandatask\Application\Note\NoteSourceBackfill::OPTION );
	for ( $pass = 0, $progress = array( 'done' => false ); $pass < 50 && ! $progress['done']; ++$pass ) {
		$progress = ( new \Pandatask\Application\Note\NoteSourceBackfill() )->advance();
		pandatask_notes_integration_assert( is_array( $progress ), 'Grouping earlier notes failed.' );
	}
	pandatask_notes_integration_assert( $progress['done'] && $before === $stored() && '' !== $before[0]['source_key'], 'Earlier notes were not grouped, or were marked as changed.' );
	pandatask_notes_integration_assert( null === pandatask_notes_integration_rest( $owner, 'GET', '/notes/' . $taken_out['id'], null, 200, 'note kept on its own' )['body']['note']['source_group'], 'Grouping earlier notes undid a choice by hand.' );
	pandatask_notes_integration_assert( 'done' === get_option( \Pandatask\Application\Note\NoteSourceBackfill::OPTION ) && 0 === ( new \Pandatask\Application\Note\NoteSourceBackfill() )->advance()['grouped'], 'Grouping earlier notes did not finish for good.' );
	$passed[] = 'notes from one source form a group, follow their sources, move by hand, and earlier notes join without looking edited';

	foreach ( $passed as $case ) {
		echo 'PASS ' . $case . "\n";
	}
	echo "NOTES HTTP AND NATIVE MCP DATABASE ACCEPTANCE PASS\n";
} catch ( Throwable $error ) {
	fwrite( STDERR, 'FAIL notes HTTP and native MCP integration: ' . $error->getMessage() . "\n" );
	exit( 1 );
}
