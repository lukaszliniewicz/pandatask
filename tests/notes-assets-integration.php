<?php
/**
 * Disposable HTTP acceptance checks for private note images.
 *
 * Run with WP-CLI in the synthetic fixture from
 * scripts/test-native-mcp-integration.sh after notes-integration.php.
 *
 * @package Pandatask
 */

use Pandatask\Infrastructure\Media\NoteAssetStorage;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Setup\NoteAssetSchema;
use Pandatask\Infrastructure\Setup\NoteSchema;

const PANDATASK_NOTES_ASSETS_INTEGRATION_SENTINEL = 'PANDATASK_SYNTHETIC_PRIVATE_IMAGE_NOTE_91c7';

/** Fail an asset integration assertion with a bounded diagnostic.
 *
 * @param string $message Fixed test failure text.
 * @throws RuntimeException When an assertion fails.
 */
function pandatask_notes_assets_integration_fail( string $message ): never {
	// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Diagnostics are fixed test labels and are escaped at the CLI boundary.
	throw new RuntimeException( $message );
}

/** Assert a synthetic asset acceptance condition.
 *
 * @param bool   $condition Whether the condition passed.
 * @param string $message Fixed test failure text.
 */
function pandatask_notes_assets_integration_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		pandatask_notes_assets_integration_fail( $message );
	}
}

/** Create one scoped Application Password for a disposable fixture actor.
 *
 * @param string $login Fixture login name.
 * @param string $label Synthetic password label.
 * @return array<string,mixed> Credentials for local HTTP requests.
 */
function pandatask_notes_assets_integration_credentials( string $login, string $label ): array {
	$user = get_user_by( 'login', $login );
	pandatask_notes_assets_integration_assert( $user instanceof WP_User, 'A required synthetic image test user is missing.' );
	if ( ! class_exists( 'WP_Application_Passwords' ) ) {
		require_once ABSPATH . WPINC . '/class-wp-application-passwords.php';
	}
	$created = WP_Application_Passwords::create_new_application_password( (int) $user->ID, array( 'name' => $label ) );
	pandatask_notes_assets_integration_assert( is_array( $created ) && isset( $created[0] ), 'Could not create a synthetic image-test Application Password.' );
	return array(
		'user_id'  => (int) $user->ID,
		'username' => (string) $user->user_login,
		'password' => str_replace( ' ', '', (string) $created[0] ),
	);
}

/** Normalize WordPress HTTP response headers to an ordinary array.
 *
 * @param mixed $response HTTP response.
 * @return array<string,mixed> Normalized headers.
 */
function pandatask_notes_assets_integration_headers( $response ): array {
	$headers = (array) wp_remote_retrieve_headers( $response );
	if ( isset( $headers["\0*\0data"] ) && is_array( $headers["\0*\0data"] ) ) {
		return $headers["\0*\0data"];
	}
	return $headers;
}

/** Read a header case-insensitively from a WordPress HTTP response.
 *
 * @param mixed  $response HTTP response.
 * @param string $name Header name.
 * @return string Header value.
 */
function pandatask_notes_assets_integration_header( $response, string $name ): string {
	foreach ( pandatask_notes_assets_integration_headers( $response ) as $key => $value ) {
		if ( strtolower( (string) $key ) === strtolower( $name ) ) {
			return is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}
	}
	return '';
}

/** Require private non-cacheable headers on an endpoint response.
 *
 * @param mixed  $response HTTP response.
 * @param string $label Assertion label.
 */
function pandatask_notes_assets_integration_no_store( $response, string $label ): void {
	$cache_control = strtolower( pandatask_notes_assets_integration_header( $response, 'Cache-Control' ) );
	pandatask_notes_assets_integration_assert(
		false !== strpos( $cache_control, 'private' ) && false !== strpos( $cache_control, 'no-store' ),
		$label . ': response must be private and non-cacheable.'
	);
}

/** Send a bounded HTTP request only to the disposable private WordPress container.
 *
 * @param ?array<string,mixed> $credentials Optional fixture credentials.
 * @param string               $path Request path.
 * @param string               $method HTTP method.
 * @param ?array<string,mixed> $payload Optional JSON request body.
 * @param array<string,string> $headers Additional request headers.
 * @return array|WP_Error HTTP response.
 */
function pandatask_notes_assets_integration_http( ?array $credentials, string $path, string $method, ?array $payload = null, array $headers = array() ) {
	$site       = home_url( '/' );
	$url        = home_url( $path );
	$site_parts = wp_parse_url( $site );
	$url_parts  = wp_parse_url( $url );
	$host       = strtolower( (string) ( $url_parts['host'] ?? '' ) );
	$resolved   = gethostbyname( $host );
	$ip         = ip2long( $resolved );
	$private_ip = false !== $ip && (
		0x0a000000 === ( $ip & 0xff000000 )
		|| 0xac100000 === ( $ip & 0xfff00000 )
		|| 0xc0a80000 === ( $ip & 0xffff0000 )
		|| 0x7f000000 === ( $ip & 0xff000000 )
	);
	pandatask_notes_assets_integration_assert(
		isset( $site_parts['scheme'], $site_parts['host'], $url_parts['scheme'], $url_parts['host'] )
		&& 'http' === strtolower( $url_parts['scheme'] )
		&& strtolower( (string) $site_parts['host'] ) === $host
		&& str_starts_with( $host, 'pandatask-native-mcp-test-wp-' )
		&& $private_ip,
		'Refusing an HTTP request outside the disposable private fixture network.'
	);
	$request_headers = array_merge(
		array(
			'Accept'       => 'application/json, text/event-stream',
			'Content-Type' => 'application/json',
		),
		$headers
	);
	if ( null !== $credentials ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Basic authentication is required for the synthetic Application Password HTTP contract.
		$request_headers['Authorization'] = 'Basic ' . base64_encode( $credentials['username'] . ':' . $credentials['password'] );
	}
	$args = array(
		'method'             => strtoupper( $method ),
		'timeout'            => 60,
		'redirection'        => 0,
		'reject_unsafe_urls' => false,
		'sslverify'          => false,
		'headers'            => $request_headers,
	);
	if ( null !== $payload ) {
		$args['body'] = wp_json_encode( $payload, JSON_THROW_ON_ERROR );
	}
	$response = wp_remote_request( $url, $args );
	pandatask_notes_assets_integration_assert( ! is_wp_error( $response ), 'A request to the disposable WordPress container failed.' );
	return $response;
}

/** Validate response status, cache headers and optional JSON body.
 *
 * @param mixed  $response HTTP response.
 * @param int    $expected_status Expected HTTP status.
 * @param string $label Assertion label.
 * @param bool   $json Whether to decode a JSON body.
 * @return array<string,mixed> Validated response parts.
 */
function pandatask_notes_assets_integration_response( $response, int $expected_status, string $label, bool $json = true ): array {
	$status = (int) wp_remote_retrieve_response_code( $response );
	pandatask_notes_assets_integration_assert( $status === $expected_status, $label . ': unexpected HTTP status ' . $status . '.' );
	pandatask_notes_assets_integration_no_store( $response, $label );
	$raw = (string) wp_remote_retrieve_body( $response );
	if ( ! $json ) {
		return array(
			'raw'      => $raw,
			'status'   => $status,
			'response' => $response,
		);
	}
	$data = json_decode( $raw, true );
	pandatask_notes_assets_integration_assert( JSON_ERROR_NONE === json_last_error() && is_array( $data ), $label . ': expected a JSON object response.' );
	return array(
		'body'     => $data,
		'raw'      => $raw,
		'status'   => $status,
		'response' => $response,
	);
}

/** Make one REST request and decode its JSON response.
 *
 * @param ?array<string,mixed> $credentials Optional fixture credentials.
 * @param string               $method HTTP method.
 * @param string               $path REST path.
 * @param ?array<string,mixed> $payload Optional JSON request body.
 * @param int                  $status Expected HTTP status.
 * @param string               $label Assertion label.
 * @return array<string,mixed> Validated response parts.
 */
function pandatask_notes_assets_integration_rest( ?array $credentials, string $method, string $path, ?array $payload, int $status, string $label ): array {
	$response = pandatask_notes_assets_integration_http( $credentials, '/wp-json/pandatask/v1' . $path, $method, $payload );
	return pandatask_notes_assets_integration_response( $response, $status, $label );
}

/** Make one modern-protocol native MCP request.
 *
 * @param ?array<string,mixed> $credentials Optional fixture credentials.
 * @param int                  $id JSON-RPC request identity.
 * @param string               $method MCP method.
 * @param array<string,mixed>  $params Request parameters.
 * @return array<string,mixed> MCP result.
 */
function pandatask_notes_assets_integration_rpc( ?array $credentials, int $id, string $method, array $params = array() ): array {
	$params['_meta'] = array(
		'io.modelcontextprotocol/protocolVersion'    => '2026-07-28',
		'io.modelcontextprotocol/clientCapabilities' => new stdClass(),
		'io.modelcontextprotocol/clientInfo'         => array(
			'name'    => 'pandatask-note-assets-fixture',
			'version' => '1.0.0',
		),
	);
	$headers         = array(
		'MCP-Protocol-Version' => '2026-07-28',
		'Mcp-Method'           => $method,
	);
	if ( 'tools/call' === $method && isset( $params['name'] ) ) {
		$headers['Mcp-Name'] = (string) $params['name'];
	}
	$response = pandatask_notes_assets_integration_http(
		$credentials,
		'/wp-json/pandatask-mcp/v1/mcp',
		'POST',
		array(
			'jsonrpc' => '2.0',
			'id'      => $id,
			'method'  => $method,
			'params'  => $params,
		),
		$headers
	);
	$parsed   = pandatask_notes_assets_integration_response( $response, 200, 'native MCP ' . $method );
	$rpc      = $parsed['body'];
	pandatask_notes_assets_integration_assert( isset( $rpc['jsonrpc'], $rpc['id'], $rpc['result'] ) && ! isset( $rpc['error'] ), 'Native MCP returned an invalid JSON-RPC response.' );
	return $rpc['result'];
}

/** Call a native MCP tool and require structured result content.
 *
 * @param ?array<string,mixed> $credentials Optional fixture credentials.
 * @param int                  $id JSON-RPC request identity.
 * @param string               $name Tool name.
 * @param array<string,mixed>  $arguments Tool input.
 * @return array<string,mixed> Structured tool result.
 */
function pandatask_notes_assets_integration_tool( ?array $credentials, int $id, string $name, array $arguments ): array {
	$result = pandatask_notes_assets_integration_rpc(
		$credentials,
		$id,
		'tools/call',
		array(
			'name'      => $name,
			'arguments' => $arguments,
		)
	);
	$data   = $result['structuredContent'] ?? null;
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
	pandatask_notes_assets_integration_assert( is_array( $data ) && array_key_exists( 'ok', $data ), 'Native MCP omitted structured tool results.' );
	return $data;
}

/** Build a tiny valid RGBA PNG without relying on optional GD extensions.
 *
 * @param int   $width PNG width.
 * @param int   $height PNG height.
 * @param array $rgba Pixel color values.
 * @return string Valid PNG bytes.
 */
function pandatask_notes_assets_integration_png( int $width = 1, int $height = 1, array $rgba = array( 220, 32, 48, 255 ) ): string {
	$pixel = pack( 'C4', (int) $rgba[0], (int) $rgba[1], (int) $rgba[2], (int) $rgba[3] );
	$scan  = "\0" . str_repeat( $pixel, $width );
	$raw   = str_repeat( $scan, $height );
	$chunk = static function ( string $type, string $data ): string {
		return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'H*', hash( 'crc32b', $type . $data ) );
	};
	$ihdr  = pack( 'N2C5', $width, $height, 8, 6, 0, 0, 0 );
	return "\x89PNG\r\n\x1a\n"
		. $chunk( 'IHDR', $ihdr )
		. $chunk( 'IDAT', gzcompress( $raw, 9 ) )
		. $chunk( 'IEND', '' );
}

/** Read current database counts for one synthetic note and its image rows.
 *
 * @param int $note_id Synthetic note identity.
 * @return array<string,mixed> Current row and count snapshot.
 */
function pandatask_notes_assets_integration_state( int $note_id ): array {
	global $wpdb;
	$prefix    = DatabaseContext::getDbPrefix();
	$note      = $prefix . 'notes';
	$assets    = $prefix . 'note_assets';
	$links     = $prefix . 'note_asset_links';
	$revisions = $prefix . 'note_revisions';
	// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed prefixed identifiers inspect only the disposable fixture state.
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT version, scope, board_name, owner_user_id, capture_id FROM `{$note}` WHERE id = %d", $note_id ), ARRAY_A );
	pandatask_notes_assets_integration_assert( is_array( $row ), 'A persisted synthetic note disappeared.' );
	$state = array(
		'note'      => $row,
		'assets'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$assets}` WHERE note_id = %d", $note_id ) ),
		'links'     => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$links}` WHERE note_id = %d", $note_id ) ),
		'revisions' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$revisions}` WHERE note_id = %d", $note_id ) ),
	);
	// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	return $state;
}

/** Read internal image metadata for assertions only.
 *
 * @param int $note_id Synthetic note identity.
 * @param int $asset_id Synthetic image identity.
 * @return array<string,mixed> Internal image row.
 */
function pandatask_notes_assets_integration_asset_row( int $note_id, int $asset_id ): array {
	global $wpdb;
	$table = DatabaseContext::getDbPrefix() . 'note_assets';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed prefixed identifier reads fixture-only storage metadata.
	$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$table}` WHERE note_id = %d AND id = %d", $note_id, $asset_id ), ARRAY_A );
	pandatask_notes_assets_integration_assert( is_array( $row ), 'A persisted synthetic image row is missing.' );
	return $row;
}

/** Return all protected-volume file paths and sizes without reading file bytes.
 *
 * @return array<string,int> Relative file paths and sizes.
 */
function pandatask_notes_assets_integration_files(): array {
	$root = rtrim( (string) PANDATASK_PROTECTED_MEDIA_DIR, '/' );
	if ( ! is_dir( $root ) ) {
		return array();
	}
	$files = array();
	$items = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $items as $item ) {
		pandatask_notes_assets_integration_assert( ! $item->isLink(), 'The synthetic protected media volume contains a symbolic link.' );
		if ( $item->isFile() ) {
			$files[ substr( $item->getPathname(), strlen( $root ) + 1 ) ] = $item->getSize();
		}
	}
	ksort( $files, SORT_STRING );
	return $files;
}

/** Ensure approved public asset metadata excludes storage and capture internals.
 *
 * @param array<string,mixed> $asset Public image or audio DTO.
 * @param string              $label Assertion label.
 * @param array<int,string>   $private_values Private values that must not appear.
 */
function pandatask_notes_assets_integration_assert_safe_dto( array $asset, string $label, array $private_values = array() ): void {
	$allowed = array( 'id', 'kind', 'filename', 'alt', 'mime_type', 'bytes', 'width', 'height', 'content_hash', 'duration_ms', 'sample_rate', 'channels', 'description', 'created_at', 'download_url' );
	pandatask_notes_assets_integration_assert( ! array_diff( array_keys( $asset ), $allowed ), $label . ': metadata exposed an unapproved field.' );
	foreach ( array( 'content_hash', 'duration_ms', 'sample_rate', 'channels', 'description' ) as $field ) {
		pandatask_notes_assets_integration_assert( array_key_exists( $field, $asset ), $label . ': metadata omitted an additive public field.' );
	}
	$hash = $asset['content_hash'];
	pandatask_notes_assets_integration_assert( null === $hash || ( is_string( $hash ) && 1 === preg_match( '/^[a-f0-9]{64}$/D', $hash ) ), $label . ': original content hash must be null or lowercase SHA-256.' );
	if ( 'audio' === ( $asset['kind'] ?? null ) ) {
		pandatask_notes_assets_integration_assert(
			is_string( $hash ) && 'audio/wav' === ( $asset['mime_type'] ?? null )
			&& null === $asset['width'] && null === $asset['height'] && '' === $asset['alt']
			&& is_int( $asset['duration_ms'] ) && $asset['duration_ms'] >= 0 && $asset['duration_ms'] <= 300000
			&& is_int( $asset['sample_rate'] ) && $asset['sample_rate'] >= 8000 && $asset['sample_rate'] <= 192000
			&& 1 === $asset['channels'] && ( null === $asset['description'] || is_string( $asset['description'] ) ),
			$label . ': audio metadata does not match the approved PCM contract.'
		);
	} else {
		pandatask_notes_assets_integration_assert( in_array( $asset['kind'] ?? null, array( 'image', 'screenshot' ), true ), $label . ': unsupported public asset kind.' );
		foreach ( array( 'duration_ms', 'sample_rate', 'channels', 'description' ) as $field ) {
			pandatask_notes_assets_integration_assert( null === $asset[ $field ], $label . ': image metadata contains an audio-only value.' );
		}
	}
	$forbidden = array_fill_keys(
		array( 'capture_id', 'capture_hash', 'hash', 'sha256', 'digest', 'storage_key', 'storage_path', 'file_path', 'filepath', 'path', 'base64', 'content_base64', 'base64content', 'created_by', 'note_id' ),
		true
	);
	$walk      = static function ( mixed $value ) use ( &$walk, $forbidden, $label ): void {
		if ( ! is_array( $value ) ) {
			return;
		}
		foreach ( $value as $key => $child ) {
			if ( is_string( $key ) ) {
				pandatask_notes_assets_integration_assert( ! isset( $forbidden[ strtolower( $key ) ] ), $label . ': metadata exposed an internal or binary field.' );
			}
			$walk( $child );
		}
	};
	$walk( $asset );
	$encoded = (string) wp_json_encode( $asset );
	foreach ( $private_values as $value ) {
		if ( is_string( $value ) && '' !== $value ) {
			pandatask_notes_assets_integration_assert( false === strpos( $encoded, $value ), $label . ': metadata exposed private storage or capture material.' );
		}
	}
}

/** Check that a denied response contains neither binary bytes nor base64.
 *
 * @param string $response Response body.
 * @param string $bytes Original bytes.
 * @param string $base64 Encoded original bytes.
 * @param string $label Assertion label.
 */
function pandatask_notes_assets_integration_assert_no_bytes( string $response, string $bytes, string $base64, string $label ): void {
	pandatask_notes_assets_integration_assert(
		false === strpos( $response, $bytes )
		&& false === strpos( $response, $base64 )
		&& false === strpos( $response, PANDATASK_NOTES_ASSETS_INTEGRATION_SENTINEL ),
		$label . ': denied response returned private image or note content.'
	);
}

/** Convert an authenticated same-host download URL to a request path.
 *
 * @param string $url Authenticated download URL.
 * @return string Local request path and query.
 */
function pandatask_notes_assets_integration_url_path( string $url ): string {
	$parts = wp_parse_url( $url );
	$home  = wp_parse_url( home_url( '/' ) );
	pandatask_notes_assets_integration_assert(
		is_array( $parts ) && is_array( $home )
		&& strtolower( (string) ( $parts['host'] ?? '' ) ) === strtolower( (string) ( $home['host'] ?? '' ) ),
		'Refusing an asset URL outside the synthetic fixture host.'
	);
	return (string) ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
}

/** Create the common REST image upload payload.
 *
 * @param int    $version Expected note version.
 * @param string $key Durable image capture identity.
 * @param string $base64 PNG bytes encoded for JSON transport.
 * @param string $alt Synthetic alt text.
 * @return array<string,mixed> Upload request body.
 */
function pandatask_notes_assets_integration_add_body( int $version, string $key, string $base64, string $alt ): array {
	return array(
		'expected_version' => $version,
		'asset_capture_id' => $key,
		'content_base64'   => $base64,
		'filename'         => '../Synthetic capture.png',
		'alt'              => $alt,
		'kind'             => 'image',
	);
}


try {
	global $wpdb;

	pandatask_notes_assets_integration_assert(
		defined( 'ABSPATH' )
		&& '1' === getenv( 'PANDATASK_SYNTHETIC_NATIVE_MCP_TEST' )
		&& defined( 'DB_NAME' ) && 'pandatask_test' === DB_NAME
		&& function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type()
		&& defined( 'PANDATASK_PROTECTED_MEDIA_DIR' )
		&& '/var/www/pandatask-protected' === rtrim( (string) PANDATASK_PROTECTED_MEDIA_DIR, '/' ),
		'Refusing image mutations outside the disposable local database and protected-volume fixture.'
	);
	pandatask_notes_assets_integration_assert( class_exists( '\Pandatask\Mcp\HttpEndpoint' ), 'Native MCP endpoint is not loaded.' );
	pandatask_notes_assets_integration_assert( class_exists( '\Pandatask\Mcp\NoteTools' ), 'Native note MCP tools are not loaded.' );
	pandatask_notes_assets_integration_assert( defined( 'PANDATASK_MCP_DRY_RUN' ) && false === PANDATASK_MCP_DRY_RUN, 'The fixture global MCP dry-run guard must be disabled.' );
	add_filter( 'wp_is_application_passwords_supported', '__return_true', PHP_INT_MAX );
	add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
	pandatask_notes_assets_integration_assert( NoteSchema::verify_schema() && NoteAssetSchema::verify_schema(), 'Notes or protected image schema verification failed.' );
	$protected_root = rtrim( (string) PANDATASK_PROTECTED_MEDIA_DIR, '/' );
	pandatask_notes_assets_integration_assert( ! is_link( $protected_root ), 'Protected volume root must not be a symbolic link.' );

	$suffix     = gmdate( 'YmdHis' ) . bin2hex( random_bytes( 4 ) );
	$owner      = pandatask_notes_assets_integration_credentials( 'pandatask_test_owner', 'note-assets-owner-' . $suffix );
	$other      = pandatask_notes_assets_integration_credentials( 'pandatask_test_other', 'note-assets-other-' . $suffix );
	$admin      = pandatask_notes_assets_integration_credentials( 'pandatask_test_admin', 'note-assets-admin-' . $suffix );
	$owner_user = get_user_by( 'id', $owner['user_id'] );
	$other_user = get_user_by( 'id', $other['user_id'] );
	$owner_user->set_role( 'subscriber' );
	$other_user->set_role( 'subscriber' );
	$passed = array();

	// The full profile has more tools than one page of tools/list holds.
	$tool_names = array();
	$cursor     = null;
	do {
		$discovery  = pandatask_notes_assets_integration_rpc( $owner, 2001, 'tools/list', null === $cursor ? array() : array( 'cursor' => $cursor ) );
		$tool_names = array_merge( $tool_names, array_map( static fn( $tool ) => (string) ( $tool['name'] ?? '' ), (array) ( $discovery['tools'] ?? array() ) ) );
		$cursor     = $discovery['nextCursor'] ?? null;
	} while ( is_string( $cursor ) && '' !== $cursor && count( $tool_names ) < 1000 );
	$asset_and_note_tools = array(
		'note_capture',
		'note_asset_add',
		'note_asset_get',
		'note_asset_remove',
		'note_list',
		'note_get',
		'note_update',
		'note_link',
		'note_unlink',
		'note_publish',
		'note_history',
		'note_revision_restore',
		'note_trash',
		'note_restore',
	);
	foreach ( $asset_and_note_tools as $required ) {
		pandatask_notes_assets_integration_assert( in_array( $required, $tool_names, true ), 'Core HTTP MCP discovery omitted a required note or image tool.' );
	}
	pandatask_notes_assets_integration_assert( count( array_unique( $tool_names ) ) === count( $tool_names ), 'Core HTTP MCP discovery returned duplicate tool names.' );
	$passed[] = 'fresh core HTTP discovery includes the 14 capture and image operations exercised here';

	$png = pandatask_notes_assets_integration_png();
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A PNG is encoded only for the documented synthetic JSON upload contract.
	$png_base64       = base64_encode( $png );
	$owner_capture_id = 'asset-private-note-' . $suffix;
	$private_capture  = pandatask_notes_assets_integration_rest(
		$owner,
		'POST',
		'/notes',
		array(
			'capture_id'     => $owner_capture_id,
			'scope'          => 'private',
			'title'          => 'Synthetic private asset note ' . $suffix,
			'content'        => "# Private fixture\n\n" . PANDATASK_NOTES_ASSETS_INTEGRATION_SENTINEL,
			'content_format' => 'plain',
		),
		201,
		'owner private note capture'
	);
	$note_id          = (int) ( $private_capture['body']['note']['id'] ?? 0 );
	pandatask_notes_assets_integration_assert( true === ( $private_capture['body']['persisted'] ?? null ), 'Private REST capture omitted its persisted receipt.' );
	pandatask_notes_assets_integration_assert( $note_id > 0 && 1 === (int) ( $private_capture['body']['note']['version'] ?? 0 ), 'Private image-test note did not start at version one.' );
	$note_capture_id = (string) ( $private_capture['body']['note']['capture_id'] ?? $owner_capture_id );
	// First use of protected storage creates the root, its notes directory
	// and the deny guard files (index.php, .htaccess, web.config; O-07).
	// Establish that steady state before measuring the file delta of the
	// first image add, so the delta below counts asset files only.
	$staging_root = ( new NoteAssetStorage() )->staging_root();
	pandatask_notes_assets_integration_assert( ! is_wp_error( $staging_root ), 'Protected storage did not initialise for the image fixture.' );
	$initial_files      = pandatask_notes_assets_integration_files();
	$initial_note_state = pandatask_notes_assets_integration_state( $note_id );

	$asset_capture_id = 'asset-owner-image-' . $suffix;
	$add_body         = pandatask_notes_assets_integration_add_body( 1, $asset_capture_id, $png_base64, 'Synthetic private image alt' );
	$added            = pandatask_notes_assets_integration_rest( $owner, 'POST', '/notes/' . $note_id . '/assets', $add_body, 201, 'owner image add' );
	$asset_id         = (int) ( $added['body']['asset']['id'] ?? 0 );
	$asset_dto        = $added['body']['asset'] ?? array();
	pandatask_notes_assets_integration_assert( true === ( $added['body']['persisted'] ?? null ), 'REST image add omitted its persisted receipt.' );
	pandatask_notes_assets_integration_assert(
		$asset_id > 0 && empty( $added['body']['replayed'] ) && 2 === (int) ( $added['body']['note']['version'] ?? 0 )
		&& 'image/png' === ( $asset_dto['mime_type'] ?? '' ) && 1 === (int) ( $asset_dto['width'] ?? 0 ) && 1 === (int) ( $asset_dto['height'] ?? 0 )
		&& strlen( $png ) === (int) ( $asset_dto['bytes'] ?? 0 ),
		'Image add did not return the authoritative saved asset and note version.'
	);
	$asset_row = pandatask_notes_assets_integration_asset_row( $note_id, $asset_id );
	pandatask_notes_assets_integration_assert_safe_dto( $asset_dto, 'private add receipt', array( $asset_capture_id, $asset_row['capture_hash'], $asset_row['storage_key'], $png_base64 ) );
	$added_state = pandatask_notes_assets_integration_state( $note_id );
	pandatask_notes_assets_integration_assert( 1 === $added_state['assets'] && 1 === $added_state['links'] && 2 === $added_state['revisions'] && 2 === (int) $added_state['note']['version'], 'Image add did not atomically link one immutable image and create one revision.' );
	$asset_files = pandatask_notes_assets_integration_files();
	pandatask_notes_assets_integration_assert( count( $asset_files ) === count( $initial_files ) + 1, 'Image add did not create exactly one protected file.' );
	pandatask_notes_assets_integration_assert( isset( $asset_files[ 'notes/' . $asset_row['storage_key'] ] ), 'The protected image is outside the mounted notes directory.' );
	$passed[] = 'private PNG upload advances note version and returns metadata without storage secrets';

	$owner_read = pandatask_notes_assets_integration_rest( $owner, 'GET', '/notes/' . $note_id, null, 200, 'owner private note read' );
	pandatask_notes_assets_integration_assert( ! isset( $owner_read['body']['persisted'] ), 'Ordinary note read advertised a new persisted write.' );
	$projected_read = pandatask_notes_assets_integration_rest( $owner, 'GET', '/notes/' . $note_id . '?_fields=note.frontend_url', null, 200, 'desktop Open Note projection' );
	pandatask_notes_assets_integration_assert(
		array_key_exists( 'frontend_url', $owner_read['body']['note'] )
		&& array( 'note' => array( 'frontend_url' => $owner_read['body']['note']['frontend_url'] ) ) === $projected_read['body'],
		'Desktop Open Note projection must retain only the authorized frontend URL in its expected envelope.'
	);
	$passed[] = 'desktop Open Note field projection preserves its authorized private response envelope';
	$owner_note_asset = (array) ( $owner_read['body']['note']['assets'][0] ?? array() );
	pandatask_notes_assets_integration_assert( (int) ( $owner_note_asset['id'] ?? 0 ) === $asset_id, 'Ordinary note read omitted the current image metadata.' );
	pandatask_notes_assets_integration_assert_safe_dto( $owner_note_asset, 'ordinary private note read', array( $asset_capture_id, $asset_row['capture_hash'], $asset_row['storage_key'], $png_base64 ) );
	pandatask_notes_assets_integration_assert( false === strpos( $owner_read['raw'], $png_base64 ) && false === strpos( $owner_read['raw'], 'content_base64' ), 'Ordinary note read embedded image bytes.' );
	$meta = pandatask_notes_assets_integration_rest( $owner, 'GET', '/notes/' . $note_id . '/assets/' . $asset_id, null, 200, 'image metadata read' );
	pandatask_notes_assets_integration_assert_safe_dto( (array) ( $meta['body']['asset'] ?? array() ), 'image metadata read', array( $asset_capture_id, $asset_row['capture_hash'], $asset_row['storage_key'], $png_base64 ) );
	pandatask_notes_assets_integration_assert( false === strpos( $meta['raw'], $png_base64 ) && false === strpos( $meta['raw'], 'content_base64' ), 'Ordinary image metadata embedded image bytes.' );
	$included = pandatask_notes_assets_integration_rest( $owner, 'GET', '/notes/' . $note_id . '/assets/' . $asset_id . '?include_content=true', null, 200, 'explicit base64 image read' );
	pandatask_notes_assets_integration_assert( ( $included['body']['content_base64'] ?? null ) === $png_base64, 'Opt-in image metadata did not return the exact base64 bytes.' );
	pandatask_notes_assets_integration_assert_safe_dto( (array) ( $included['body']['asset'] ?? array() ), 'explicit-content image metadata', array( $asset_capture_id, $asset_row['capture_hash'], $asset_row['storage_key'] ) );

	$content_path   = '/notes/' . $note_id . '/assets/' . $asset_id . '/content';
	$binary         = pandatask_notes_assets_integration_response(
		pandatask_notes_assets_integration_http( $owner, '/wp-json/pandatask/v1' . $content_path, 'GET' ),
		200,
		'authenticated image bytes',
		false
	);
	$binary_headers = $binary['response'];
	pandatask_notes_assets_integration_assert(
		$png === $binary['raw']
		&& 'image/png' === strtolower( pandatask_notes_assets_integration_header( $binary_headers, 'Content-Type' ) )
		&& (string) strlen( $png ) === pandatask_notes_assets_integration_header( $binary_headers, 'Content-Length' )
		&& 'nosniff' === strtolower( pandatask_notes_assets_integration_header( $binary_headers, 'X-Content-Type-Options' ) )
		&& str_contains( pandatask_notes_assets_integration_header( $binary_headers, 'Content-Security-Policy' ), "default-src 'none'; sandbox" ),
		'Binary GET did not preserve exact image bytes and security headers.'
	);
	$head = pandatask_notes_assets_integration_response(
		pandatask_notes_assets_integration_http( $owner, '/wp-json/pandatask/v1' . $content_path, 'HEAD' ),
		200,
		'authenticated image HEAD',
		false
	);
	pandatask_notes_assets_integration_assert(
		'' === $head['raw']
		&& (string) strlen( $png ) === pandatask_notes_assets_integration_header( $head['response'], 'Content-Length' )
		&& 'image/png' === strtolower( pandatask_notes_assets_integration_header( $head['response'], 'Content-Type' ) )
		&& 'nosniff' === strtolower( pandatask_notes_assets_integration_header( $head['response'], 'X-Content-Type-Options' ) )
		&& str_contains( pandatask_notes_assets_integration_header( $head['response'], 'Content-Security-Policy' ), "default-src 'none'; sandbox" ),
		'Binary HEAD returned a body or lost length, MIME, or security headers.'
	);
	$passed[] = 'authenticated binary GET and HEAD preserve exact bytes, no-store and anti-sniff headers';

	$revision_input = array(
		'expected_version' => 2,
		'title'            => 'Synthetic private asset revision ' . $suffix,
	);
	$revision       = pandatask_notes_assets_integration_rest( $owner, 'PATCH', '/notes/' . $note_id, $revision_input, 200, 'advance note after image add' );
	pandatask_notes_assets_integration_assert( 3 === (int) ( $revision['body']['note']['version'] ?? 0 ), 'A note update did not advance the image note version.' );
	$before_replay_state = pandatask_notes_assets_integration_state( $note_id );
	$before_replay_files = pandatask_notes_assets_integration_files();
	$replay              = pandatask_notes_assets_integration_rest( $owner, 'POST', '/notes/' . $note_id . '/assets', $add_body, 200, 'exact image capture retry after a newer revision' );
	pandatask_notes_assets_integration_assert( true === ( $replay['body']['persisted'] ?? null ), 'REST image replay omitted its persisted receipt.' );
	pandatask_notes_assets_integration_assert( ! empty( $replay['body']['replayed'] ) && (int) ( $replay['body']['asset']['id'] ?? 0 ) === $asset_id && 3 === (int) ( $replay['body']['note']['version'] ?? 0 ), 'Exact image retry after a note revision did not replay the saved asset.' );
	pandatask_notes_assets_integration_assert( pandatask_notes_assets_integration_state( $note_id ) === $before_replay_state && pandatask_notes_assets_integration_files() === $before_replay_files, 'Image replay created duplicate rows, revision, link, or protected file.' );
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- A synthetic PNG is encoded to exercise the documented retry digest.
	$changed_bytes                        = base64_encode( pandatask_notes_assets_integration_png( 1, 1, array( 40, 70, 220, 255 ) ) );
	$changed_bytes_body                   = $add_body;
	$changed_bytes_body['content_base64'] = $changed_bytes;
	$changed_bytes_result                 = pandatask_notes_assets_integration_rest( $owner, 'POST', '/notes/' . $note_id . '/assets', $changed_bytes_body, 409, 'changed image bytes under existing capture' );
	$changed_alt_body                     = $add_body;
	$changed_alt_body['alt']              = 'Changed synthetic alternative text';
	$changed_alt_result                   = pandatask_notes_assets_integration_rest( $owner, 'POST', '/notes/' . $note_id . '/assets', $changed_alt_body, 409, 'changed image metadata under existing capture' );
	pandatask_notes_assets_integration_assert( ! isset( $changed_bytes_result['body']['persisted'] ) && ! isset( $changed_alt_result['body']['persisted'] ), 'Rejected image retry advertised persistence.' );
	pandatask_notes_assets_integration_assert_no_bytes( $changed_bytes_result['raw'] . $changed_alt_result['raw'], $png, $png_base64, 'image capture conflict' );
	pandatask_notes_assets_integration_assert( pandatask_notes_assets_integration_state( $note_id ) === $before_replay_state && pandatask_notes_assets_integration_files() === $before_replay_files, 'Changed image retries altered rows, revisions, links, or files.' );
	$passed[] = 'durable image replay survives newer note revisions and conflicts on changed bytes or alt text';

	// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Synthetic invalid and oversized bytes exercise bounded JSON upload validation.
	$invalid_png          = base64_encode( '<svg xmlns="http://www.w3.org/2000/svg"><script>synthetic</script></svg>' );
	$oversized_dimensions = base64_encode( pandatask_notes_assets_integration_png( 8193, 1 ) );
	$large_bytes          = base64_encode( str_repeat( 'x', 5 * 1024 * 1024 + 1 ) );
	// phpcs:enable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	$negative_inputs = array(
		array(
			'key'    => 'asset-invalid-base64-' . $suffix,
			'base64' => 'not!!base64',
			'label'  => 'invalid base64',
			'status' => 400,
		),
		array(
			'key'    => 'asset-invalid-svg-' . $suffix,
			'base64' => $invalid_png,
			'label'  => 'SVG content',
			'status' => 400,
		),
		array(
			'key'    => 'asset-invalid-dimensions-' . $suffix,
			'base64' => $oversized_dimensions,
			'label'  => 'image edge above 8192 pixels',
			'status' => 400,
		),
		array(
			'key'    => 'asset-invalid-large-' . $suffix,
			'base64' => $large_bytes,
			'label'  => 'image bytes above five MiB',
			'status' => 413,
		),
	);
	$negative_state  = pandatask_notes_assets_integration_state( $note_id );
	$negative_files  = pandatask_notes_assets_integration_files();
	foreach ( $negative_inputs as $negative ) {
		$body = pandatask_notes_assets_integration_add_body( 3, $negative['key'], $negative['base64'], 'Synthetic negative test' );
		$wire = wp_json_encode( $body, JSON_THROW_ON_ERROR );
		pandatask_notes_assets_integration_assert( strlen( $wire ) <= 8 * 1024 * 1024, 'A bounded negative image test exceeded the eight-MiB JSON request limit.' );
		$rejected = pandatask_notes_assets_integration_rest( $owner, 'POST', '/notes/' . $note_id . '/assets', $body, $negative['status'], $negative['label'] );
		pandatask_notes_assets_integration_assert_no_bytes( $rejected['raw'], $png, $png_base64, 'invalid image rejection' );
	}
	pandatask_notes_assets_integration_assert( pandatask_notes_assets_integration_state( $note_id ) === $negative_state && pandatask_notes_assets_integration_files() === $negative_files, 'An invalid image request left a partial row, revision, link, or file.' );
	$passed[] = 'SVG, malformed base64, oversized dimensions and bounded over-five-MiB upload are rejected atomically';

	$stale_body         = pandatask_notes_assets_integration_add_body( 2, 'asset-stale-cas-' . $suffix, $png_base64, 'Synthetic stale upload' );
	$before_stale_state = pandatask_notes_assets_integration_state( $note_id );
	$before_stale_files = pandatask_notes_assets_integration_files();
	$stale              = pandatask_notes_assets_integration_rest( $owner, 'POST', '/notes/' . $note_id . '/assets', $stale_body, 409, 'stale upload version' );
	pandatask_notes_assets_integration_assert_no_bytes( $stale['raw'], $png, $png_base64, 'stale image upload' );
	pandatask_notes_assets_integration_assert( pandatask_notes_assets_integration_state( $note_id ) === $before_stale_state && pandatask_notes_assets_integration_files() === $before_stale_files, 'A stale image upload changed note rows, revision, link, or protected-volume file count.' );
	$passed[] = 'stale upload CAS leaves no rows, revision, link or orphan file';

	$other_user->set_role( 'author' );
	$admin_access        = array(
		'other'         => $other,
		'administrator' => $admin,
	);
	$access_before       = pandatask_notes_assets_integration_state( $note_id );
	$files_before_access = pandatask_notes_assets_integration_files();
	foreach ( $admin_access as $label => $credentials ) {
		$denied_meta   = pandatask_notes_assets_integration_rest( $credentials, 'GET', '/notes/' . $note_id . '/assets/' . $asset_id, null, 403, $label . ' private image metadata denial' );
		$denied_get    = pandatask_notes_assets_integration_response(
			pandatask_notes_assets_integration_http( $credentials, '/wp-json/pandatask/v1' . $content_path, 'GET' ),
			403,
			$label . ' private image binary denial'
		);
		$denied_head   = pandatask_notes_assets_integration_response(
			pandatask_notes_assets_integration_http( $credentials, '/wp-json/pandatask/v1' . $content_path, 'HEAD' ),
			403,
			$label . ' private image HEAD denial',
			false
		);
		$denied_add    = pandatask_notes_assets_integration_rest(
			$credentials,
			'POST',
			'/notes/' . $note_id . '/assets',
			pandatask_notes_assets_integration_add_body( 3, 'asset-denied-new-' . $label . '-' . $suffix, $png_base64, 'Synthetic denied add' ),
			403,
			$label . ' private image add denial'
		);
		$denied_replay = pandatask_notes_assets_integration_rest( $credentials, 'POST', '/notes/' . $note_id . '/assets', $add_body, 403, $label . ' private image replay denial' );
		$denied_remove = pandatask_notes_assets_integration_rest(
			$credentials,
			'DELETE',
			'/notes/' . $note_id . '/assets/' . $asset_id,
			array( 'expected_version' => 3 ),
			403,
			$label . ' private image remove denial'
		);
		foreach ( array( $denied_meta, $denied_get, $denied_head, $denied_add, $denied_replay, $denied_remove ) as $denial ) {
			pandatask_notes_assets_integration_assert_no_bytes( (string) ( $denial['raw'] ?? '' ), $png, $png_base64, $label . ' authorization denial' );
		}
	}
	pandatask_notes_assets_integration_assert( pandatask_notes_assets_integration_state( $note_id ) === $access_before && pandatask_notes_assets_integration_files() === $files_before_access, 'Unauthorized asset requests changed note, image or protected-volume state.' );
	$passed[] = 'other author and administrator cannot read, upload, replay, remove, or retrieve private image bytes';

	$detached = pandatask_notes_assets_integration_rest( $owner, 'DELETE', '/notes/' . $note_id . '/assets/' . $asset_id, array( 'expected_version' => 3 ), 200, 'detach image from current note' );
	pandatask_notes_assets_integration_assert( 4 === (int) ( $detached['body']['note']['version'] ?? 0 ) && array() === (array) ( $detached['body']['note']['assets'] ?? null ), 'Removing an image did not detach it at the next note version.' );
	$detached_state = pandatask_notes_assets_integration_state( $note_id );
	pandatask_notes_assets_integration_assert( 1 === $detached_state['assets'] && 0 === $detached_state['links'] && 4 === $detached_state['revisions'] && pandatask_notes_assets_integration_files() === $asset_files, 'Detaching an image deleted immutable metadata, bytes, or history.' );
	$detached_metadata = pandatask_notes_assets_integration_rest( $owner, 'GET', '/notes/' . $note_id . '/assets/' . $asset_id, null, 200, 'detached image metadata' );
	pandatask_notes_assets_integration_assert_safe_dto( (array) ( $detached_metadata['body']['asset'] ?? array() ), 'detached image metadata', array( $asset_capture_id, $asset_row['capture_hash'], $asset_row['storage_key'], $png_base64 ) );
	$revision_two    = pandatask_notes_assets_integration_rest( $owner, 'GET', '/notes/' . $note_id . '/revisions/2', null, 200, 'historic image note revision' );
	$historic_assets = (array) ( $revision_two['body']['revision']['note']['assets'] ?? array() );
	pandatask_notes_assets_integration_assert( 1 === count( $historic_assets ) && (int) ( $historic_assets[0]['id'] ?? 0 ) === $asset_id, 'Historical image revision did not retain its original image identity.' );
	$restore_revision = pandatask_notes_assets_integration_rest( $owner, 'POST', '/notes/' . $note_id . '/revisions/2/restore', array( 'expected_version' => 4 ), 200, 'restore historic image links' );
	pandatask_notes_assets_integration_assert( 5 === (int) ( $restore_revision['body']['note']['version'] ?? 0 ) && (int) ( $restore_revision['body']['note']['assets'][0]['id'] ?? 0 ) === $asset_id, 'Revision restore did not relink the original image identity.' );
	$restored_binary = pandatask_notes_assets_integration_response(
		pandatask_notes_assets_integration_http( $owner, '/wp-json/pandatask/v1' . $content_path, 'GET' ),
		200,
		'restored historical image bytes',
		false
	);
	pandatask_notes_assets_integration_assert( $restored_binary['raw'] === $png && pandatask_notes_assets_integration_files() === $asset_files, 'Restored image bytes changed or were copied unnecessarily.' );
	$passed[] = 'detach retains metadata and bytes; history restores the same image identity and content';

	$owner_user->set_role( 'author' );
	$source_before_publish = pandatask_notes_assets_integration_state( $note_id );
	$files_before_publish  = pandatask_notes_assets_integration_files();
	$published             = pandatask_notes_assets_integration_rest(
		$owner,
		'POST',
		'/notes/' . $note_id . '/publish',
		array(
			'expected_version' => 5,
			'capture_id'       => 'asset-publication-' . $suffix,
			'board_name'       => 'native_assets_fixture',
		),
		201,
		'publish current image note with default assets'
	);
	pandatask_notes_assets_integration_assert( true === ( $published['body']['persisted'] ?? null ), 'REST publication omitted its persisted receipt.' );
	$published_note     = $published['body']['note'] ?? array();
	$published_id       = (int) ( $published_note['id'] ?? 0 );
	$published_asset    = (array) ( $published_note['assets'][0] ?? array() );
	$published_asset_id = (int) ( $published_asset['id'] ?? 0 );
	pandatask_notes_assets_integration_assert( $published_id > 0 && $published_id !== $note_id && 'board' === ( $published_note['scope'] ?? '' ) && 1 === (int) ( $published_note['version'] ?? 0 ), 'Publication did not create an independent board note at version one.' );
	pandatask_notes_assets_integration_assert( 1 === count( (array) ( $published_note['assets'] ?? array() ) ) && $published_asset_id > 0 && $published_asset_id !== $asset_id, 'Default publication did not clone the current image with a new identity.' );
	pandatask_notes_assets_integration_assert_safe_dto( $published_asset, 'published image metadata', array( $asset_capture_id, $asset_row['capture_hash'], $asset_row['storage_key'], $png_base64 ) );
	$published_state = pandatask_notes_assets_integration_state( $published_id );
	pandatask_notes_assets_integration_assert( 1 === $published_state['assets'] && 1 === $published_state['links'] && 1 === $published_state['revisions'], 'Published image did not have one destination row, link, and initial revision.' );
	$publish_replay = pandatask_notes_assets_integration_rest(
		$owner,
		'POST',
		'/notes/' . $note_id . '/publish',
		array(
			'expected_version' => 5,
			'capture_id'       => 'asset-publication-' . $suffix,
			'board_name'       => 'native_assets_fixture',
		),
		200,
		'exact image publication retry'
	);
	pandatask_notes_assets_integration_assert( true === ( $publish_replay['body']['persisted'] ?? null ) && ! empty( $publish_replay['body']['replayed'] ) && (int) ( $publish_replay['body']['note']['id'] ?? 0 ) === $published_id, 'REST publication replay omitted the persisted destination receipt.' );
	pandatask_notes_assets_integration_assert( pandatask_notes_assets_integration_state( $published_id ) === $published_state && pandatask_notes_assets_integration_files() === $files_before_publish, 'REST publication replay changed rows or protected files.' );
	$published_asset_row = pandatask_notes_assets_integration_asset_row( $published_id, $published_asset_id );
	pandatask_notes_assets_integration_assert( $published_asset_row['storage_key'] === $asset_row['storage_key'] && pandatask_notes_assets_integration_state( $note_id ) === $source_before_publish && pandatask_notes_assets_integration_files() === $files_before_publish, 'Publication changed the private original/history or failed to preserve immutable protected bytes.' );
	$published_revision = pandatask_notes_assets_integration_rest( $owner, 'GET', '/notes/' . $published_id . '/revisions/1', null, 200, 'published image initial revision' );
	pandatask_notes_assets_integration_assert( (int) ( $published_revision['body']['revision']['note']['assets'][0]['id'] ?? 0 ) === $published_asset_id, 'Published initial revision omitted the cloned image identity.' );
	$published_content_path = '/notes/' . $published_id . '/assets/' . $published_asset_id . '/content';
	$other_note             = pandatask_notes_assets_integration_rest( $other, 'GET', '/notes/' . $published_id, null, 200, 'other author shared board note read' );
	$other_published_asset  = (array) ( $other_note['body']['note']['assets'][0] ?? array() );
	pandatask_notes_assets_integration_assert( (int) ( $other_published_asset['id'] ?? 0 ) === $published_asset_id, 'Shared board reader did not receive current image metadata.' );
	pandatask_notes_assets_integration_assert_safe_dto( $other_published_asset, 'shared board image metadata', array( $asset_capture_id, $owner_capture_id, $note_capture_id, $asset_row['capture_hash'], $asset_row['storage_key'], $png_base64 ) );
	$published_reference_ids = array_map( 'intval', array_column( (array) ( $other_note['body']['note']['references'] ?? array() ), 'target_id' ) );
	pandatask_notes_assets_integration_assert( ! in_array( $note_id, $published_reference_ids, true ), 'Shared board image response exposed the private source-note reference.' );
	pandatask_notes_assets_integration_assert( false === strpos( $other_note['raw'], $note_capture_id ), 'Shared board image response exposed the private note capture identity.' );
	$old_download_url = (string) ( $other_published_asset['download_url'] ?? '' );
	pandatask_notes_assets_integration_assert( '' !== $old_download_url, 'Shared image metadata omitted its authenticated binary URL.' );
	$other_binary = pandatask_notes_assets_integration_response(
		pandatask_notes_assets_integration_http( $other, '/wp-json/pandatask/v1' . $published_content_path, 'GET' ),
		200,
		'shared board image bytes',
		false
	);
	pandatask_notes_assets_integration_assert( $png === $other_binary['raw'], 'Board publication did not preserve the exact image bytes.' );

	$without_assets = pandatask_notes_assets_integration_rest(
		$owner,
		'POST',
		'/notes/' . $note_id . '/publish',
		array(
			'expected_version' => 5,
			'capture_id'       => 'asset-publication-empty-' . $suffix,
			'board_name'       => 'native_assets_fixture',
			'include_assets'   => false,
		),
		201,
		'publish note with assets explicitly omitted'
	);
	$without_id     = (int) ( $without_assets['body']['note']['id'] ?? 0 );
	pandatask_notes_assets_integration_assert( $without_id > 0 && array() === (array) ( $without_assets['body']['note']['assets'] ?? null ) && 0 === pandatask_notes_assets_integration_state( $without_id )['assets'] && 1 === pandatask_notes_assets_integration_state( $without_id )['revisions'], 'include_assets=false copied images or created unexpected history.' );
	$passed[] = 'publication defaults to new image IDs and initial history; include_assets=false creates an image-free snapshot';

	$other_user->set_role( 'subscriber' );
	$revoked_meta       = pandatask_notes_assets_integration_rest( $other, 'GET', '/notes/' . $published_id . '/assets/' . $published_asset_id, null, 403, 'revoked board image metadata' );
	$revoked_binary     = pandatask_notes_assets_integration_response(
		pandatask_notes_assets_integration_http( $other, '/wp-json/pandatask/v1' . $published_content_path, 'GET' ),
		403,
		'revoked board image binary'
	);
	$revoked_cached_url = pandatask_notes_assets_integration_response(
		pandatask_notes_assets_integration_http( $other, pandatask_notes_assets_integration_url_path( $old_download_url ), 'GET' ),
		403,
		'revoked cached download URL'
	);
	pandatask_notes_assets_integration_assert_no_bytes( $revoked_meta['raw'] . $revoked_binary['raw'] . $revoked_cached_url['raw'], $png, $png_base64, 'revoked board permission' );
	$passed[] = 'revoked board access invalidates cached image metadata and authenticated download URLs';

	$mcp_capture = pandatask_notes_assets_integration_rest(
		$owner,
		'POST',
		'/notes',
		array(
			'capture_id'     => 'asset-mcp-note-' . $suffix,
			'scope'          => 'private',
			'title'          => 'Synthetic MCP image note ' . $suffix,
			'content'        => 'MCP image fixture.',
			'content_format' => 'plain',
		),
		201,
		'MCP asset test note capture'
	);
	$mcp_note_id = (int) ( $mcp_capture['body']['note']['id'] ?? 0 );
	pandatask_notes_assets_integration_assert( $mcp_note_id > 0, 'MCP image test note was not created.' );
	$mcp_key                 = 'asset-mcp-upload-' . $suffix;
	$mcp_args                = array(
		'note_id'          => $mcp_note_id,
		'expected_version' => 1,
		'asset_capture_id' => $mcp_key,
		'content_base64'   => $png_base64,
		'filename'         => 'Synthetic MCP image.png',
		'alt'              => 'Synthetic MCP alt text',
		'kind'             => 'screenshot',
		'response_mode'    => 'full',
	);
	$before_preview_state    = pandatask_notes_assets_integration_state( $mcp_note_id );
	$before_preview_files    = pandatask_notes_assets_integration_files();
	$preview_args            = $mcp_args;
	$preview_args['dry_run'] = true;
	$preview_result          = pandatask_notes_assets_integration_tool( $owner, 2010, 'note_asset_add', $preview_args );
	pandatask_notes_assets_integration_assert( ! empty( $preview_result['ok'] ) && empty( $preview_result['data']['persisted'] ) && ! empty( $preview_result['data']['dry_run'] ), 'Native MCP image preview was not marked unpersisted.' );
	$preview_body    = (array) ( $preview_result['data']['would_execute']['body'] ?? array() );
	$omitted_payload = (array) ( $preview_result['data']['would_execute']['omitted_fields']['content_base64'] ?? array() );
	$preview_json    = (string) wp_json_encode( $preview_result );
	pandatask_notes_assets_integration_assert(
		! array_key_exists( 'content_base64', $preview_body )
		&& strlen( $png_base64 ) === (int) ( $omitted_payload['encoded_characters'] ?? 0 )
		&& false === strpos( $preview_json, $png_base64 ),
		'Native MCP image preview returned base64 payload text.'
	);
	pandatask_notes_assets_integration_assert( pandatask_notes_assets_integration_state( $mcp_note_id ) === $before_preview_state && pandatask_notes_assets_integration_files() === $before_preview_files, 'Native MCP image preview performed a database or protected-file write.' );
	$persisted = pandatask_notes_assets_integration_tool( $owner, 2011, 'note_asset_add', $mcp_args );
	pandatask_notes_assets_integration_assert( ! empty( $persisted['ok'] ) && ! empty( $persisted['data']['persisted'] ) && (int) ( $persisted['data']['note_id'] ?? 0 ) === $mcp_note_id && 2 === (int) ( $persisted['data']['version'] ?? 0 ) && (int) ( $persisted['data']['asset_id'] ?? 0 ) > 0, 'Native MCP image add omitted the authoritative persisted image and note receipt.' );
	$mcp_asset_id  = (int) $persisted['data']['asset_id'];
	$mcp_asset_row = pandatask_notes_assets_integration_asset_row( $mcp_note_id, $mcp_asset_id );
	pandatask_notes_assets_integration_assert_safe_dto( (array) ( $persisted['data']['asset'] ?? array() ), 'native MCP saved image receipt', array( $mcp_key, $mcp_asset_row['capture_hash'], $mcp_asset_row['storage_key'], $png_base64 ) );
	$mcp_meta = pandatask_notes_assets_integration_tool(
		$owner,
		2012,
		'note_asset_get',
		array(
			'note_id'  => $mcp_note_id,
			'asset_id' => $mcp_asset_id,
		)
	);
	pandatask_notes_assets_integration_assert( ! empty( $mcp_meta['ok'] ) && (int) ( $mcp_meta['data']['asset']['id'] ?? 0 ) === $mcp_asset_id && ! isset( $mcp_meta['data']['content_base64'] ), 'Native MCP ordinary asset read returned bytes or omitted metadata.' );
	pandatask_notes_assets_integration_assert_safe_dto( (array) ( $mcp_meta['data']['asset'] ?? array() ), 'native MCP ordinary image read', array( $mcp_key, $mcp_asset_row['capture_hash'], $mcp_asset_row['storage_key'], $png_base64 ) );
	$mcp_full = pandatask_notes_assets_integration_tool(
		$owner,
		2013,
		'note_asset_get',
		array(
			'note_id'         => $mcp_note_id,
			'asset_id'        => $mcp_asset_id,
			'include_content' => true,
		)
	);
	pandatask_notes_assets_integration_assert( ! empty( $mcp_full['ok'] ) && ( $mcp_full['data']['content_base64'] ?? null ) === $png_base64, 'Native MCP explicit image retrieval did not return the original bytes.' );
	$mcp_removed = pandatask_notes_assets_integration_tool(
		$owner,
		2014,
		'note_asset_remove',
		array(
			'note_id'          => $mcp_note_id,
			'asset_id'         => $mcp_asset_id,
			'expected_version' => 2,
			'response_mode'    => 'full',
		)
	);
	pandatask_notes_assets_integration_assert( ! empty( $mcp_removed['ok'] ) && ! empty( $mcp_removed['data']['persisted'] ) && 3 === (int) ( $mcp_removed['data']['version'] ?? 0 ), 'Native MCP image removal did not persist its expected version.' );
	$mcp_state = pandatask_notes_assets_integration_state( $mcp_note_id );
	pandatask_notes_assets_integration_assert( 1 === $mcp_state['assets'] && 0 === $mcp_state['links'] && 3 === $mcp_state['revisions'] && pandatask_notes_assets_integration_files() !== $before_preview_files, 'Native MCP remove deleted the immutable image or failed to detach it with a revision.' );
	$mcp_after_remove = pandatask_notes_assets_integration_tool(
		$owner,
		2015,
		'note_asset_get',
		array(
			'note_id'         => $mcp_note_id,
			'asset_id'        => $mcp_asset_id,
			'include_content' => true,
		)
	);
	pandatask_notes_assets_integration_assert( ! empty( $mcp_after_remove['ok'] ) && ( $mcp_after_remove['data']['content_base64'] ?? null ) === $png_base64, 'Native MCP could not retrieve detached image bytes for history.' );
	$passed[] = 'modern HTTP MCP preview omits base64 and writes, reads, and detaches through current note versions';

	pandatask_notes_assets_integration_assert( NoteAssetSchema::verify_schema(), 'Protected image schema failed its final verification.' );
	foreach ( $passed as $case ) {
		echo 'PASS ' . esc_html( $case ) . "\n";
	}
	echo 'Notes asset HTTP integration checks passed: ' . count( $passed ) . "\n";
} catch ( Throwable $exception ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- WP-CLI fixture diagnostics belong on STDERR.
	fwrite( STDERR, 'Notes asset HTTP integration failed: ' . esc_html( $exception->getMessage() ) . "\n" );
	exit( 1 );
}
