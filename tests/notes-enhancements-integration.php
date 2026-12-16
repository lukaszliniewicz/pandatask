<?php
/**
 * Disposable HTTP/native MCP acceptance for the completed Notes operations.
 *
 * Run through WP-CLI in scripts/test-native-mcp-integration.sh's local fixture.
 * This file deliberately does not include any other executable integration suite.
 *
 * @package Pandatask
 */

use Pandatask\Infrastructure\Persistence\DatabaseContext;

/** Assert a fixed acceptance condition without printing request secrets. */
function pandatask_notes_enhancements_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

/** Create one dedicated Application Password and retain its exact cleanup UUID. */
function pandatask_notes_enhancements_credentials( string $login, string $suffix ): array {
	$user = get_user_by( 'login', $login );
	pandatask_notes_enhancements_assert( $user instanceof WP_User, 'Required synthetic fixture user is missing: ' . $login );
	if ( ! class_exists( 'WP_Application_Passwords' ) ) {
		require_once ABSPATH . WPINC . '/class-wp-application-passwords.php';
	}
	$created = WP_Application_Passwords::create_new_application_password( (int) $user->ID, array( 'name' => 'Notes enhancements ' . $suffix ) );
	pandatask_notes_enhancements_assert( is_array( $created ) && isset( $created[0], $created[1]['uuid'] ), 'Could not create a dedicated fixture Application Password.' );
	return array( 'user_id' => (int) $user->ID, 'username' => $user->user_login, 'password' => str_replace( ' ', '', $created[0] ), 'uuid' => $created[1]['uuid'] );
}

/** Send JSON only to the exact configured disposable WordPress host. */
function pandatask_notes_enhancements_http( array $credentials, string $path, string $method, ?array $payload, array $headers = array() ): array {
	$url = home_url( $path );
	$site = wp_parse_url( home_url( '/' ) );
	$target = wp_parse_url( $url );
	pandatask_notes_enhancements_assert(
		is_array( $site ) && is_array( $target ) && isset( $site['host'], $target['host'] )
		&& $site['host'] === $target['host'] && ( $site['scheme'] ?? '' ) === ( $target['scheme'] ?? '' )
		&& ( $site['port'] ?? null ) === ( $target['port'] ?? null )
		&& str_starts_with( $target['host'], 'pandatask-native-mcp-test-wp-' )
		&& str_starts_with( $path, '/wp-json/' ),
		'Refusing an HTTP request outside the exact disposable fixture host.'
	);
	$args = array(
		'method' => $method, 'timeout' => 30, 'redirection' => 0,
		'reject_unsafe_urls' => false, 'sslverify' => false,
		'headers' => array_merge(
			array( 'Accept' => 'application/json, text/event-stream', 'Content-Type' => 'application/json', 'Authorization' => 'Basic ' . base64_encode( $credentials['username'] . ':' . $credentials['password'] ) ),
			$headers
		),
	);
	if ( null !== $payload ) {
		$args['body'] = wp_json_encode( $payload, JSON_THROW_ON_ERROR );
	}
	$response = wp_remote_request( $url, $args );
	pandatask_notes_enhancements_assert( ! is_wp_error( $response ), 'Synthetic fixture HTTP transport failed.' );
	$cache = strtolower( (string) wp_remote_retrieve_header( $response, 'Cache-Control' ) );
	pandatask_notes_enhancements_assert( str_contains( $cache, 'private' ) && str_contains( $cache, 'no-store' ), 'HTTP response omitted private/no-store cache protection.' );
	$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	pandatask_notes_enhancements_assert( JSON_ERROR_NONE === json_last_error() && is_array( $body ), 'HTTP response was not a JSON object.' );
	return array( 'status' => (int) wp_remote_retrieve_response_code( $response ), 'body' => $body );
}

/** Exercise an actual authenticated REST route and its exact expected status. */
function pandatask_notes_enhancements_rest( array $credentials, string $method, string $path, ?array $payload, int $status ): array {
	$response = pandatask_notes_enhancements_http( $credentials, '/wp-json/pandatask/v1' . $path, $method, $payload );
	pandatask_notes_enhancements_assert( $status === $response['status'], $method . ' ' . $path . ': expected HTTP ' . $status . ', received ' . $response['status'] . '.' );
	return $response['body'];
}

/** Perform a fresh stateless JSON-RPC request through the native HTTP endpoint. */
function pandatask_notes_enhancements_rpc( array $credentials, string $method, array $params ): array {
	static $id = 19000;
	++$id;
	$params['_meta'] = array(
		'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
		'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
		'io.modelcontextprotocol/clientInfo' => array( 'name' => 'pandatask-notes-enhancements-fixture', 'version' => '1.0.0' ),
	);
	$headers = array( 'MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => $method );
	if ( isset( $params['name'] ) ) {
		$headers['Mcp-Name'] = $params['name'];
	}
	$response = pandatask_notes_enhancements_http( $credentials, '/wp-json/pandatask-mcp/v1/mcp', 'POST', array( 'jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params ), $headers );
	$body = $response['body'];
	pandatask_notes_enhancements_assert( 200 === $response['status'] && '2.0' === ( $body['jsonrpc'] ?? null ) && $id === ( $body['id'] ?? null ) && ! isset( $body['error'] ) && is_array( $body['result'] ?? null ), 'Native MCP ' . $method . ' failed its JSON-RPC contract.' );
	return $body['result'];
}

/** Return a successful native tool's real structured result. */
function pandatask_notes_enhancements_tool( array $credentials, string $name, array $arguments ): array {
	$result = pandatask_notes_enhancements_rpc( $credentials, 'tools/call', array( 'name' => $name, 'arguments' => $arguments ) );
	$data = $result['structuredContent'] ?? null;
	if ( ! is_array( $data ) ) {
		foreach ( $result['content'] ?? array() as $block ) {
			if ( 'text' === ( $block['type'] ?? null ) ) {
				$candidate = json_decode( (string) ( $block['text'] ?? '' ), true );
				if ( is_array( $candidate ) ) {
					$data = $candidate;
					break;
				}
			}
		}
	}
	pandatask_notes_enhancements_assert( is_array( $data ) && true === ( $data['ok'] ?? null ) && is_array( $data['data'] ?? null ), 'Native tool failed or omitted its result: ' . $name );
	return $data['data'];
}

/** Compare durable Notes/task row counts around previews and rejected writes. */
function pandatask_notes_enhancements_counts(): array {
	global $wpdb;
	$out = array();
	foreach ( array( 'notes', 'tasks', 'note_actions', 'note_assets', 'note_asset_links', 'note_references', 'note_revisions' ) as $suffix ) {
		$table = DatabaseContext::getDbPrefix() . $suffix;
		$out[ $suffix ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
		pandatask_notes_enhancements_assert( '' === $wpdb->last_error, 'Could not inspect disposable row counts.' );
	}
	return $out;
}

/** Reject storage identifiers and capability URLs anywhere in an export. */
function pandatask_notes_enhancements_safe_export( array $value ): bool {
	foreach ( $value as $key => $item ) {
		if ( in_array( $key, array( 'capture_hash', 'storage_key', 'download_url' ), true ) || ( is_array( $item ) && ! pandatask_notes_enhancements_safe_export( $item ) ) ) {
			return false;
		}
	}
	return true;
}

/** Compare JSON values without assigning significance to object-key order. */
function pandatask_notes_enhancements_same_json( mixed $expected, mixed $actual ): bool {
	if ( ! is_array( $expected ) || ! is_array( $actual ) ) {
		return $expected === $actual;
	}
	if ( count( $expected ) !== count( $actual ) || array_is_list( $expected ) !== array_is_list( $actual ) ) {
		return false;
	}
	foreach ( $expected as $key => $value ) {
		if ( ! array_key_exists( $key, $actual ) || ! pandatask_notes_enhancements_same_json( $value, $actual[ $key ] ) ) {
			return false;
		}
	}
	return true;
}

/** Generate a valid one-pixel RGBA PNG without image-library dependencies. */
function pandatask_notes_enhancements_png(): string {
	$chunk = static fn( string $type, string $data ): string => pack( 'N', strlen( $data ) ) . $type . $data . pack( 'H*', hash( 'crc32b', $type . $data ) );
	return "\x89PNG\r\n\x1a\n" . $chunk( 'IHDR', pack( 'N2C5', 1, 1, 8, 6, 0, 0, 0 ) ) . $chunk( 'IDAT', gzcompress( "\0" . pack( 'C4', 24, 100, 180, 255 ), 9 ) ) . $chunk( 'IEND', '' );
}

$credentials_to_remove = array();
$failure = null;
try {
	pandatask_notes_enhancements_assert(
		defined( 'ABSPATH' ) && defined( 'WP_CLI' ) && true === WP_CLI
		&& '1' === getenv( 'PANDATASK_SYNTHETIC_NATIVE_MCP_TEST' )
		&& defined( 'DB_NAME' ) && 'pandatask_test' === DB_NAME
		&& function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type(),
		'Refusing Notes enhancement mutations outside the local synthetic WP-CLI fixture.'
	);
	pandatask_notes_enhancements_assert( defined( 'PANDATASK_MCP_DRY_RUN' ) && false === PANDATASK_MCP_DRY_RUN, 'Synthetic fixture must permit explicit native writes.' );
	add_filter( 'wp_is_application_passwords_supported', '__return_true', PHP_INT_MAX );
	add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
	$suffix = gmdate( 'YmdHis' ) . bin2hex( random_bytes( 4 ) );
	// The harness creates admin/owner/assignee/other; it has no author login.
	$owner = pandatask_notes_enhancements_credentials( 'pandatask_test_admin', $suffix );
	$credentials_to_remove[] = $owner;
	$other = pandatask_notes_enhancements_credentials( 'pandatask_test_other', $suffix );
	$credentials_to_remove[] = $other;
	$board = 'user_' . $owner['user_id'];

	$tools  = array();
	$cursor = null;
	do {
		$params = null === $cursor ? array() : array( 'cursor' => $cursor );
		$discovery = pandatask_notes_enhancements_rpc( $owner, 'tools/list', $params );
		foreach ( (array) ( $discovery['tools'] ?? array() ) as $tool ) {
			$tools[ (string) ( $tool['name'] ?? '' ) ] = $tool;
		}
		$cursor = $discovery['nextCursor'] ?? null;
	} while ( null !== $cursor );
	$actual = array_values( array_filter( array_keys( $tools ), static fn( string $name ): bool => str_starts_with( $name, 'note_' ) ) );
	$expected = array( 'note_capture', 'note_asset_add', 'note_asset_get', 'note_asset_remove', 'note_list', 'note_get', 'note_update', 'note_link', 'note_unlink', 'note_publish', 'note_history', 'note_revision_restore', 'note_trash', 'note_restore', 'note_action_create', 'note_asset_update', 'note_export', 'note_delete' );
	sort( $actual );
	sort( $expected );
	pandatask_notes_enhancements_assert( $actual === $expected, 'Fresh native discovery did not advertise all eighteen Notes tools.' );
	foreach ( array( 'note_capture', 'note_update' ) as $tool ) {
		$source_schema = $tools[ $tool ]['inputSchema']['properties']['sources']['items'] ?? array();
		foreach ( array( 'kind', 'namespace', 'url', 'external_id', 'title', 'excerpt', 'source_version', 'locator', 'captured_at' ) as $field ) {
			pandatask_notes_enhancements_assert( isset( $source_schema['properties'][ $field ] ), 'Fresh discovery omitted rich source field ' . $tool . '.' . $field );
		}
		pandatask_notes_enhancements_assert( 'object' === ( $source_schema['properties']['locator']['type'] ?? null ) && true === ( $source_schema['properties']['locator']['additionalProperties'] ?? null ), 'Native source locator schema did not preserve source-specific data.' );
	}
	foreach ( array( 'note_action_create', 'note_asset_update', 'note_delete' ) as $tool ) {
		pandatask_notes_enhancements_assert( in_array( 'full', $tools[ $tool ]['inputSchema']['properties']['response_mode']['enum'] ?? array(), true ), 'Fresh native mutation schema omitted full result support: ' . $tool );
	}

	$locator = array( 'page' => 7, 'passage' => array( 'offsets' => array( 2, 19 ), 'highlight' => true ), 'frame' => array( 'url' => 'https://example.invalid/frame/' . $suffix ) );
	$source = array( 'kind' => 'web', 'namespace' => 'synthetic.enhancements', 'url' => 'https://example.invalid/source/' . $suffix, 'external_id' => 'source-' . $suffix, 'title' => 'Synthetic rich source', 'excerpt' => 'Captured passage with Unicode 🐼.', 'source_version' => 'revision-v1', 'locator' => $locator, 'captured_at' => '2026-10-15T12:30:00Z' );
	$sentinel = 'PRIVATE_ENHANCEMENTS_BODY_' . $suffix;
	$captured = pandatask_notes_enhancements_tool( $owner, 'note_capture', array( 'capture_id' => 'enhancements-main-' . $suffix, 'scope' => 'private', 'title' => 'Synthetic enhancements ' . $suffix, 'content' => $sentinel, 'content_format' => 'plain', 'instructions' => 'Retain this separately from source material.', 'sources' => array( $source ), 'dry_run' => false, 'response_mode' => 'full' ) );
	$note = $captured['note'] ?? array();
	$note_id = (int) ( $note['id'] ?? 0 );
	pandatask_notes_enhancements_assert( $note_id > 0 && true === ( $captured['persisted'] ?? null ) && 1 === ( $note['version'] ?? 0 ) && str_contains( $note['content'] ?? '', $sentinel ), 'Actual native rich capture did not persist its full private note.' );
	foreach ( $source as $field => $value ) {
		pandatask_notes_enhancements_assert( pandatask_notes_enhancements_same_json( $value, $note['sources'][0][ $field ] ?? null ), 'Native capture failed rich source round-trip: ' . $field );
	}

	$action = array( 'expected_version' => 1, 'capture_id' => 'enhancements-action-' . $suffix, 'board_name' => $board, 'name' => 'Explicit synthetic task ' . $suffix );
	$created = pandatask_notes_enhancements_rest( $owner, 'POST', '/notes/' . $note_id . '/actions', $action, 201 );
	$task_id = (int) ( $created['task']['id'] ?? 0 );
	pandatask_notes_enhancements_assert( $task_id > 0 && true === ( $created['persisted'] ?? null ) && false === ( $created['replayed'] ?? null ) && 2 === ( $created['note']['version'] ?? 0 ) && 1 === count( $created['note']['references'] ?? array() ) && $task_id === (int) ( $created['note']['references'][0]['target_id'] ?? 0 ), 'REST action omitted its new version or unique task reference.' );
	$after_action = pandatask_notes_enhancements_counts();
	pandatask_notes_enhancements_rest( $owner, 'POST', '/notes/' . $note_id . '/actions', array_merge( $action, array( 'capture_id' => 'enhancements-stale-' . $suffix ) ), 409 );
	$replayed = pandatask_notes_enhancements_rest( $owner, 'POST', '/notes/' . $note_id . '/actions', $action, 200 );
	pandatask_notes_enhancements_assert( true === ( $replayed['replayed'] ?? null ) && $task_id === (int) ( $replayed['task']['id'] ?? 0 ) && pandatask_notes_enhancements_counts() === $after_action, 'REST action CAS or exact replay persisted another task/reference.' );
	$task_response = pandatask_notes_enhancements_rest( $owner, 'GET', '/tasks/' . $task_id, null, 200 );
	$task = $task_response['task'] ?? array();
	pandatask_notes_enhancements_assert( array_key_exists( 'description', $task ) && '' === $task['description'], 'Private note body was implicitly copied into the task description.' );
	$preview = pandatask_notes_enhancements_tool( $owner, 'note_action_create', array( 'note_id' => $note_id, 'expected_version' => 2, 'capture_id' => 'enhancements-preview-' . $suffix, 'board_name' => $board, 'name' => 'Preview only', 'dry_run' => true ) );
	pandatask_notes_enhancements_assert( true === ( $preview['dry_run'] ?? null ) && false === ( $preview['persisted'] ?? null ) && 'POST' === ( $preview['would_execute']['method'] ?? null ) && 2 === ( $preview['would_execute']['body']['expected_version'] ?? 0 ) && pandatask_notes_enhancements_counts() === $after_action, 'Native action preview persisted rows or omitted its exact planned request.' );

	$original_alt = 'Original one-pixel image';
	$asset_added = pandatask_notes_enhancements_rest( $owner, 'POST', '/notes/' . $note_id . '/assets', array( 'expected_version' => 2, 'asset_capture_id' => 'enhancements-image-' . $suffix, 'content_base64' => base64_encode( pandatask_notes_enhancements_png() ), 'filename' => 'enhancements.png', 'alt' => $original_alt, 'kind' => 'image' ), 201 );
	$asset_id = (int) ( $asset_added['asset']['id'] ?? 0 );
	$asset_version = (int) ( $asset_added['note']['version'] ?? 0 );
	pandatask_notes_enhancements_assert( $asset_id > 0 && 3 === $asset_version && 1 === ( $asset_added['asset']['width'] ?? 0 ) && 1 === ( $asset_added['asset']['height'] ?? 0 ), 'HTTP PNG capture did not persist a one-pixel image.' );
	$http_alt = 'HTTP alternative text 🐼';
	$patched = pandatask_notes_enhancements_rest( $owner, 'PATCH', '/notes/' . $note_id . '/assets/' . $asset_id, array( 'expected_version' => $asset_version, 'alt' => $http_alt ), 200 );
	pandatask_notes_enhancements_assert( 4 === ( $patched['note']['version'] ?? 0 ) && $http_alt === ( $patched['asset']['alt'] ?? null ), 'HTTP metadata patch failed its emoji/version round-trip.' );
	$native_alt = 'Native alternative text 🦉';
	$updated = pandatask_notes_enhancements_tool( $owner, 'note_asset_update', array( 'note_id' => $note_id, 'asset_id' => $asset_id, 'expected_version' => 4, 'alt' => $native_alt, 'dry_run' => false, 'response_mode' => 'full' ) );
	pandatask_notes_enhancements_assert( true === ( $updated['persisted'] ?? null ) && 5 === ( $updated['note']['version'] ?? 0 ) && $native_alt === ( $updated['asset']['alt'] ?? null ), 'Native metadata update did not dispatch or return full current alt/version.' );
	$historic = pandatask_notes_enhancements_rest( $owner, 'GET', '/notes/' . $note_id . '/revisions/' . $asset_version, null, 200 );
	pandatask_notes_enhancements_assert( $original_alt === ( $historic['revision']['note']['assets'][0]['alt'] ?? null ), 'Current metadata edits rewrote the historical original alt.' );

	$export = pandatask_notes_enhancements_rest( $owner, 'GET', '/notes/' . $note_id . '/export', null, 200 );
	$native_export = pandatask_notes_enhancements_tool( $owner, 'note_export', array( 'note_id' => $note_id ) );
	foreach ( array( $export, $native_export ) as $document ) {
		pandatask_notes_enhancements_assert( 'pandatask-note' === ( $document['format'] ?? null ) && 1 === ( $document['format_version'] ?? 0 ) && is_string( $document['exported_at'] ?? null ) && 5 === ( $document['note']['version'] ?? 0 ) && $source['excerpt'] === ( $document['note']['sources'][0]['excerpt'] ?? null ) && $native_alt === ( $document['note']['assets'][0]['alt'] ?? null ) && count( $document['note']['references'] ?? array() ) === 1 && pandatask_notes_enhancements_safe_export( $document ), 'REST/native export omitted snapshot fields or exposed storage/capability fields.' );
	}
	pandatask_notes_enhancements_assert( $export['note'] === $native_export['note'], 'REST/native export snapshots differ.' );

	$before_delete = pandatask_notes_enhancements_counts();
	$confirmation = array( 'expected_version' => 5, 'confirmation' => 'delete_permanently' );
	pandatask_notes_enhancements_rest( $owner, 'DELETE', '/notes/' . $note_id, $confirmation, 409 );
	pandatask_notes_enhancements_assert( pandatask_notes_enhancements_counts() === $before_delete, 'Active-note purge changed persisted rows.' );
	$trashed = pandatask_notes_enhancements_rest( $owner, 'POST', '/notes/' . $note_id . '/trash', array( 'expected_version' => 5 ), 200 );
	$trash_version = (int) ( $trashed['note']['version'] ?? 0 );
	pandatask_notes_enhancements_assert( 5 === $trash_version && ! empty( $trashed['note']['trashed_at'] ), 'HTTP trash changed the current version.' );
	$after_trash = pandatask_notes_enhancements_counts();
	pandatask_notes_enhancements_rest( $owner, 'DELETE', '/notes/' . $note_id, array( 'expected_version' => 4, 'confirmation' => 'delete_permanently' ), 409 );
	pandatask_notes_enhancements_rest( $other, 'DELETE', '/notes/' . $note_id, array( 'expected_version' => $trash_version, 'confirmation' => 'delete_permanently' ), 403 );
	$delete_preview = pandatask_notes_enhancements_tool( $owner, 'note_delete', array( 'note_id' => $note_id, 'expected_version' => $trash_version, 'confirmation' => 'delete_permanently', 'dry_run' => true ) );
	pandatask_notes_enhancements_assert( true === ( $delete_preview['dry_run'] ?? null ) && false === ( $delete_preview['persisted'] ?? null ) && 'DELETE' === ( $delete_preview['would_execute']['method'] ?? null ) && 'delete_permanently' === ( $delete_preview['would_execute']['body']['confirmation'] ?? null ) && pandatask_notes_enhancements_counts() === $after_trash, 'Native purge preview or rejected purges changed persisted rows.' );
	pandatask_notes_enhancements_rest( $owner, 'GET', '/notes/' . $note_id, null, 200 );
	$deleted = pandatask_notes_enhancements_rest( $owner, 'DELETE', '/notes/' . $note_id, array( 'expected_version' => $trash_version, 'confirmation' => 'delete_permanently' ), 200 );
	pandatask_notes_enhancements_assert( true === ( $deleted['deleted'] ?? null ) && $note_id === (int) ( $deleted['id'] ?? 0 ), 'Confirmed REST purge did not return the deleted Note identity.' );
	pandatask_notes_enhancements_rest( $owner, 'GET', '/notes/' . $note_id, null, 404 );

	// A second representative note proves the new native action/delete dispatches
	// persist real HTTP/DB changes as well as supporting local dry-run previews.
	$second = pandatask_notes_enhancements_rest( $owner, 'POST', '/notes', array( 'capture_id' => 'enhancements-native-note-' . $suffix, 'scope' => 'private', 'title' => 'Native dispatch fixture ' . $suffix, 'content' => 'Second private action fixture.', 'content_format' => 'plain' ), 201 );
	$second_id = (int) ( $second['note']['id'] ?? 0 );
	pandatask_notes_enhancements_assert( $second_id > 0, 'Second representative note was not created.' );
	$native_action = pandatask_notes_enhancements_tool( $owner, 'note_action_create', array( 'note_id' => $second_id, 'expected_version' => 1, 'capture_id' => 'enhancements-native-action-' . $suffix, 'board_name' => $board, 'name' => 'Native persistent action ' . $suffix, 'dry_run' => false, 'response_mode' => 'full' ) );
	$second_task = (int) ( $native_action['task']['id'] ?? 0 );
	pandatask_notes_enhancements_assert( true === ( $native_action['persisted'] ?? null ) && $second_task > 0 && $second_task !== $task_id && 2 === ( $native_action['note']['version'] ?? 0 ) && $second_task === (int) ( $native_action['note']['references'][0]['target_id'] ?? 0 ), 'Native action did not persist its task and reference.' );
	$second_read = pandatask_notes_enhancements_rest( $owner, 'GET', '/notes/' . $second_id, null, 200 );
	pandatask_notes_enhancements_assert( 2 === ( $second_read['note']['version'] ?? 0 ) && 1 === count( $second_read['note']['references'] ?? array() ), 'Native action was not visible through actual HTTP readback.' );
	pandatask_notes_enhancements_rest( $owner, 'POST', '/notes/' . $second_id . '/trash', array( 'expected_version' => 2 ), 200 );
	$native_deleted = pandatask_notes_enhancements_tool( $owner, 'note_delete', array( 'note_id' => $second_id, 'expected_version' => 2, 'confirmation' => 'delete_permanently', 'dry_run' => false, 'response_mode' => 'full' ) );
	pandatask_notes_enhancements_assert( true === ( $native_deleted['deleted'] ?? null ) && true === ( $native_deleted['persisted'] ?? null ) && $second_id === (int) ( $native_deleted['id'] ?? 0 ), 'Native permanent delete did not return its persisted identity.' );
	pandatask_notes_enhancements_rest( $owner, 'GET', '/notes/' . $second_id, null, 404 );
} catch ( Throwable $error ) {
	$failure = $error;
} finally {
	foreach ( $credentials_to_remove as $credentials ) {
		if ( ! WP_Application_Passwords::delete_application_password( $credentials['user_id'], $credentials['uuid'] ) && null === $failure ) {
			$failure = new RuntimeException( 'Dedicated fixture Application Password cleanup failed.' );
		}
	}
}
if ( null !== $failure ) {
	fwrite( STDERR, 'FAIL Notes enhancements integration: ' . $failure->getMessage() . "\n" );
	exit( 1 );
}
echo "PASS Notes enhancements HTTP/native MCP: fresh eighteen-tool discovery, rich sources, task CAS/replay/previews, revisioned emoji alt, safe export, confirmed purge and real native dispatch\n";
