<?php
/**
 * Disposable WordPress HTTP checks for original PCM audio.
 * Run only in the existing native MCP synthetic fixture, after schema setup.
 *
 * @package Pandatask
 */

use Pandatask\Application\Note\NoteWriter;
use Pandatask\Infrastructure\Media\NoteAssetStorage;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\NoteAssetRepository;
use Pandatask\Infrastructure\Setup\NoteAssetSchema;
use Pandatask\Infrastructure\Setup\NoteSchema;

const PANDATASK_NOTES_AUDIO_INTEGRATION_SENTINEL = 'PANDATASK_SYNTHETIC_PRIVATE_AUDIO_NOTE_8fc2';

/** Fail an asset integration assertion with a bounded diagnostic.
 *
 * @param string $message Fixed test failure text.
 * @throws RuntimeException When an assertion fails.
 */
function pandatask_notes_audio_integration_fail( string $message ): never {
	// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Diagnostics are fixed test labels and are escaped at the CLI boundary.
	throw new RuntimeException( $message );
}

/** Assert a synthetic asset acceptance condition.
 *
 * @param bool   $condition Whether the condition passed.
 * @param string $message Fixed test failure text.
 */
function pandatask_notes_audio_integration_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		pandatask_notes_audio_integration_fail( $message );
	}
}

/** Create one scoped Application Password for a disposable fixture actor.
 *
 * @param string $login Fixture login name.
 * @param string $label Synthetic password label.
 * @return array<string,mixed> Credentials for local HTTP requests.
 */
function pandatask_notes_audio_integration_credentials( string $login, string $label ): array {
	$user = get_user_by( 'login', $login );
	pandatask_notes_audio_integration_assert( $user instanceof WP_User, 'A required synthetic image test user is missing.' );
	if ( ! class_exists( 'WP_Application_Passwords' ) ) {
		require_once ABSPATH . WPINC . '/class-wp-application-passwords.php';
	}
	$created = WP_Application_Passwords::create_new_application_password( (int) $user->ID, array( 'name' => $label ) );
	pandatask_notes_audio_integration_assert( is_array( $created ) && isset( $created[0] ), 'Could not create a synthetic image-test Application Password.' );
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
function pandatask_notes_audio_integration_headers( $response ): array {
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
function pandatask_notes_audio_integration_header( $response, string $name ): string {
	foreach ( pandatask_notes_audio_integration_headers( $response ) as $key => $value ) {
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
function pandatask_notes_audio_integration_no_store( $response, string $label ): void {
	$cache_control = strtolower( pandatask_notes_audio_integration_header( $response, 'Cache-Control' ) );
	pandatask_notes_audio_integration_assert(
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
function pandatask_notes_audio_integration_http( ?array $credentials, string $path, string $method, ?array $payload = null, array $headers = array() ) {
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
	pandatask_notes_audio_integration_assert(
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
	pandatask_notes_audio_integration_assert( ! is_wp_error( $response ), 'A request to the disposable WordPress container failed.' );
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
function pandatask_notes_audio_integration_response( $response, int $expected_status, string $label, bool $json = true ): array {
	$status = (int) wp_remote_retrieve_response_code( $response );
	pandatask_notes_audio_integration_assert( $status === $expected_status, $label . ': unexpected HTTP status ' . $status . '.' );
	pandatask_notes_audio_integration_no_store( $response, $label );
	$raw = (string) wp_remote_retrieve_body( $response );
	if ( ! $json ) {
		return array(
			'raw'      => $raw,
			'status'   => $status,
			'response' => $response,
		);
	}
	$data = json_decode( $raw, true );
	pandatask_notes_audio_integration_assert( JSON_ERROR_NONE === json_last_error() && is_array( $data ), $label . ': expected a JSON object response.' );
	return array(
		'body'     => $data,
		'raw'      => $raw,
		'status'   => $status,
		'response' => $response,
	);
}


try {
	pandatask_notes_audio_integration_assert(
		defined( 'ABSPATH' )
		&& '1' === getenv( 'PANDATASK_SYNTHETIC_NATIVE_MCP_TEST' )
		&& defined( 'DB_NAME' ) && 'pandatask_test' === DB_NAME
		&& function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type()
		&& defined( 'PANDATASK_PROTECTED_MEDIA_DIR' )
		&& '/var/www/pandatask-protected' === rtrim( (string) PANDATASK_PROTECTED_MEDIA_DIR, '/' ),
		'Refusing audio mutations outside the disposable local database and protected-volume fixture.'
	);
	// WP-CLI loads WordPress without the admin schema helpers used by this direct migration test.
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	pandatask_notes_audio_integration_assert( NoteSchema::verify_schema() && NoteAssetSchema::verify_schema(), 'Audio schema was not installed in the disposable fixture.' );
	// Exercise legacy NOT NULL upgrade only before any fixture audio exists.
	global $wpdb;
	$table = DatabaseContext::getDbPrefix() . 'note_assets';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed disposable fixture table; verify all existing image dimensions survive upgrade.
	$existing = $wpdb->get_results( "SELECT id, width, height FROM `{$table}` ORDER BY id", ARRAY_A );
	$can_upgrade_fixture = is_array( $existing );
	foreach ( (array) $existing as $row ) {
		$can_upgrade_fixture = $can_upgrade_fixture && null !== $row['width'] && null !== $row['height'];
	}
	if ( $can_upgrade_fixture ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Reproduce the legacy image schema only inside this sentinel-guarded disposable database.
		$legacy = $wpdb->query( "ALTER TABLE `{$table}` MODIFY width int unsigned NOT NULL, MODIFY height int unsigned NOT NULL" );
		pandatask_notes_audio_integration_assert( false !== $legacy && NoteAssetSchema::create_tables( $wpdb->get_charset_collate() ), 'Legacy dimensions did not migrate to nullable audio schema.' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Compare only synthetic immutable image dimensions after migration.
		$upgraded = $wpdb->get_results( "SELECT id, width, height FROM `{$table}` ORDER BY id", ARRAY_A );
		pandatask_notes_audio_integration_assert( $existing === $upgraded, 'Audio schema upgrade changed existing image metadata.' );
	}
	add_filter( 'wp_is_application_passwords_supported', '__return_true', PHP_INT_MAX );
	add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
	$suffix   = gmdate( 'YmdHis' ) . bin2hex( random_bytes( 4 ) );
	$owner    = pandatask_notes_audio_integration_credentials( 'pandatask_test_owner', 'note-audio-owner-' . $suffix );
	$other    = pandatask_notes_audio_integration_credentials( 'pandatask_test_other', 'note-audio-other-' . $suffix );
	$pcm      = str_repeat( "\0", 16000 );
	$wav      = 'RIFF' . pack( 'V', strlen( $pcm ) + 36 ) . 'WAVEfmt ' . pack( 'VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16 ) . 'data' . pack( 'V', strlen( $pcm ) ) . $pcm;
	$storage  = new NoteAssetStorage();
	$metadata = $storage->validate_blob( $wav, 'fixture.wav', 'Synthetic audio description', 'audio' );
	$stored   = $storage->write( $wav, 'audio/wav' );
	pandatask_notes_audio_integration_assert( is_array( $metadata ) && is_array( $stored ), 'Synthetic PCM original did not validate or publish.' );
	$writer     = new NoteWriter();
	$capture_id = wp_generate_uuid4();
	$result     = $writer->capture_prepared(
		array(
			'capture_id'     => 'desktop:' . $capture_id,
			'scope'          => 'private',
			'title'          => 'Synthetic audio ' . $suffix,
			'content'        => PANDATASK_NOTES_AUDIO_INTEGRATION_SENTINEL,
			'content_format' => 'plain',
		),
		array(
			$metadata + $stored + array(
				'capture_id'   => 'audio-' . $suffix,
				'capture_hash' => hash( 'sha256', $wav ),
			),
		),
		$owner['user_id'],
		static fn( int $note_id, int $version ): bool => $note_id > 0 && 1 === $version,
		hash( 'sha256', $capture_id )
	);
	pandatask_notes_audio_integration_assert( is_array( $result ) && isset( $result['note']['id'] ), 'Canonical transaction did not create a private note with audio.' );
	$note_id = (int) $result['note']['id'];
	$repo    = new NoteAssetRepository();
	$assets  = $repo->list_for_note( $note_id );
	pandatask_notes_audio_integration_assert( 1 === count( $assets ), 'Private note must have exactly one audio asset.' );
	$asset_id = (int) $assets[0]['id'];
	$path     = '/wp-json/pandatask/v1/notes/' . $note_id . '/assets/' . $asset_id;
	$response = pandatask_notes_audio_integration_http( $owner, $path, 'GET' );
	$body     = pandatask_notes_audio_integration_response( $response, 200, 'audio metadata' )['body'];
	pandatask_notes_audio_integration_assert( ! isset( $body['content_base64'], $body['asset']['storage_key'] ) && null === $body['asset']['width'] && null === $body['asset']['height'] && 1000 === $body['asset']['duration_ms'] && hash( 'sha256', $wav ) === $body['asset']['content_hash'], 'Audio metadata or privacy differs from original.' );
	$response = pandatask_notes_audio_integration_http( $owner, $path . '/content', 'GET' );
	$full     = pandatask_notes_audio_integration_response( $response, 200, 'audio full GET', false );
	pandatask_notes_audio_integration_assert( $wav === $full['raw'] && 'audio/wav' === pandatask_notes_audio_integration_header( $response, 'content-type' ) && 'nosniff' === pandatask_notes_audio_integration_header( $response, 'x-content-type-options' ), 'Full audio HTTP response changed bytes or security headers.' );
	$response = pandatask_notes_audio_integration_http( $owner, $path . '/content', 'HEAD' );
	$head     = pandatask_notes_audio_integration_response( $response, 200, 'audio HEAD', false );
	pandatask_notes_audio_integration_assert( '' === $head['raw'] && (string) strlen( $wav ) === pandatask_notes_audio_integration_header( $response, 'content-length' ), 'Audio HEAD emitted bytes or an incorrect length.' );
	foreach ( array(
		'bytes=0-15'   => substr( $wav, 0, 16 ),
		'bytes=16000-' => substr( $wav, 16000 ),
		'bytes=-8'     => substr( $wav, -8 ),
	) as $range => $expected ) {
		$response = pandatask_notes_audio_integration_http( $owner, $path . '/content', 'GET', null, array( 'Range' => $range ) );
		$partial  = pandatask_notes_audio_integration_response( $response, 206, 'audio single range', false );
		pandatask_notes_audio_integration_assert( $expected === $partial['raw'] && 'bytes' === pandatask_notes_audio_integration_header( $response, 'accept-ranges' ) && str_starts_with( pandatask_notes_audio_integration_header( $response, 'content-range' ), 'bytes ' ), 'Single audio range changed selected original bytes.' );
	}
	foreach ( array( 'bytes=0-1,4-5', 'bytes=999999-' ) as $range ) {
		$response = pandatask_notes_audio_integration_http( $owner, $path . '/content', 'GET', null, array( 'Range' => $range ) );
		pandatask_notes_audio_integration_response( $response, 416, 'invalid audio range' );
		pandatask_notes_audio_integration_assert( 'bytes */' . strlen( $wav ) === pandatask_notes_audio_integration_header( $response, 'content-range' ), '416 must advertise complete original length.' );
	}
	foreach ( array( $other, null ) as $denied ) {
		$response = pandatask_notes_audio_integration_http( $denied, $path . '/content', 'GET' );
		$status   = (int) wp_remote_retrieve_response_code( $response );
		pandatask_notes_audio_integration_assert( in_array( $status, array( 401, 403 ), true ) && ! str_contains( wp_remote_retrieve_body( $response ), $wav ), 'Unauthorized audio original was disclosed.' );
	}
	pandatask_notes_audio_integration_assert( NoteAssetSchema::verify_schema(), 'Final additive audio schema check failed.' );
	echo "Notes audio HTTP integration checks passed\n";
} catch ( Throwable $exception ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Fixed fixture diagnostics on STDERR, never credentials or originals.
	fwrite( STDERR, 'Notes audio HTTP integration failed: ' . esc_html( $exception->getMessage() ) . "\n" );
	exit( 1 );
}
