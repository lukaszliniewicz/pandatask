<?php
/**
 * Synthetic original-audio, authorization and bounded-stream acceptance.
 * No live site, UI or real captures are used.
 *
 * @package Pandatask
 */

declare(strict_types=1);

final class WP_Error {
	public function __construct( public string $code, public string $message, public array $data = array() ) {}
	public function get_error_code(): string {
		return $this->code;
	}
	public function get_error_message(): string {
		return $this->message; }
	public function get_error_data(): array {
		return $this->data;
	}
}

function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error;
}

function wp_unslash( string $value ): string {
	return stripslashes( $value );
}

function __( string $message, string $domain = '' ): string {
	return $message;
}

function apply_filters( string $name, mixed $value ): mixed {
	return 'pandatask_protected_media_dir' === $name ? $GLOBALS['asset_test_root'] : $value;
}

function wp_upload_dir( mixed $time = null, bool $create = true ): array {
	return array( 'basedir' => ABSPATH . 'wp-content/uploads' );
}

function wp_mkdir_p( string $path ): bool {
	return is_dir( $path ) || mkdir( $path, 0750, true );
}

function sanitize_file_name( string $name ): string {
	return trim( preg_replace( '/[^a-zA-Z0-9._-]/', '-', $name ), '.-' );
}

function rest_url( string $path ): string {
	return 'https://example.test/wp-json/' . $path;
}

function wp_create_nonce( string $action ): string {
	return 'nonce-for-test';
}

function add_query_arg( string $key, string $value, string $url ): string {
	return $url . '?' . $key . '=' . $value;
}

function wp_json_encode( mixed $value, int $flags = 0 ): string|false {
	return json_encode( $value, $flags );
}


function current_time( string $type, bool $gmt = false ): string {
	return '2026-10-16 00:00:00'; }
function get_current_user_id(): int {
	return $GLOBALS['audio_actor'] ?? 7; }

final class NoteAudioTestDb {
	public string $prefix      = 'test_';
	public string $last_error  = '';
	public int $insert_id      = 0;
	public array $assets       = array();
	public array $links        = array();
	private int $next_asset_id = 3;

	public function prepare( string $query, mixed ...$args ): string {
		return sprintf( $query, ...$args );
	}

	public function get_results( string $query, string $output ): array {
		$this->last_error = '';
		if ( ! str_contains( $query, 'COALESCE(l.alt_override, a.alt)' ) ) {
			$this->last_error = 'effective alt projection missing';
			return array();
		}
		preg_match( '/l\.note_id = ([0-9]+)/', $query, $matches );
		$note_id = (int) ( $matches[1] ?? 0 );
		$rows    = array();
		foreach ( $this->links as $link ) {
			if ( $note_id !== $link['note_id'] || ! isset( $this->assets[ $link['asset_id'] ] ) ) {
				continue;
			}
			$row                  = $this->assets[ $link['asset_id'] ];
			$row['effective_alt'] = null === $link['alt_override'] ? $row['alt'] : $link['alt_override'];
			$row['position']      = $link['position'];
			$rows[]               = $row;
		}
		usort( $rows, static fn( array $left, array $right ): int => $left['position'] <=> $right['position'] );
		return $rows;
	}

	public function get_row( string $query, string $output ): ?array {
		$this->last_error = '';
		if ( str_contains( $query, 'FROM test_pandat69_notes' ) ) {
			return array(
				'id'            => 5,
				'scope'         => 'private',
				'owner_user_id' => 7,
				'board_name'    => 'user_7',
			);
		}
		if ( str_contains( $query, 'SELECT COUNT(*) AS total' ) ) {
			preg_match( '/WHERE note_id = ([0-9]+)/', $query, $matches );
			$note_id   = (int) ( $matches[1] ?? 0 );
			$positions = array_column(
				array_values( array_filter( $this->links, static fn( array $link ): bool => $link['note_id'] === $note_id ) ),
				'position'
			);
			return array(
				'total'         => count( $positions ),
				'last_position' => $positions ? max( $positions ) : -1,
			);
		}
		preg_match( '/a\.note_id = ([0-9]+) AND a\.id = ([0-9]+)/', $query, $matches );
		$note_id  = (int) ( $matches[1] ?? 0 );
		$asset_id = (int) ( $matches[2] ?? 0 );
		if ( ! isset( $this->assets[ $asset_id ] ) || $note_id !== $this->assets[ $asset_id ]['note_id'] ) {
			return null;
		}
		$row                  = $this->assets[ $asset_id ];
		$row['original_alt']  = $row['alt'];
		$row['effective_alt'] = isset( $this->links[ $note_id . ':' . $asset_id ] ) && null !== $this->links[ $note_id . ':' . $asset_id ]['alt_override']
			? $this->links[ $note_id . ':' . $asset_id ]['alt_override']
			: $row['alt'];
		return $row;
	}

	public function update( string $table, array $data, array $where ): int|false {
		$this->last_error = '';
		$key              = $where['note_id'] . ':' . $where['asset_id'];
		if ( ! isset( $this->links[ $key ] ) ) {
			return 0;
		}
		if ( $this->links[ $key ]['alt_override'] === $data['alt_override'] ) {
			return 0;
		}
		$this->links[ $key ]['alt_override'] = $data['alt_override'];
		return 1;
	}

	public function delete( string $table, array $where ): int|false {
		$this->last_error = '';
		$removed          = 0;
		foreach ( $this->links as $key => $link ) {
			if ( (int) $where['note_id'] === $link['note_id'] ) {
				unset( $this->links[ $key ] );
				++$removed;
			}
		}
		return $removed;
	}

	public function insert( string $table, array $data ): int|false {
		$this->last_error = '';
		if ( str_ends_with( $table, 'note_assets' ) ) {
			$this->insert_id                  = $this->next_asset_id++;
			$data['id']                       = $this->insert_id;
			$this->assets[ $this->insert_id ] = $data;
			return 1;
		}
		$key                  = $data['note_id'] . ':' . $data['asset_id'];
		$data['alt_override'] = $data['alt_override'] ?? null;
		$this->links[ $key ]  = $data;
		return 1;
	}
}


final class WP_REST_Request implements ArrayAccess {
	public function __construct( public string $method = 'GET', public string $range = '' ) {}
	public function offsetExists( mixed $offset ): bool {
		return true; }
	public function offsetGet( mixed $offset ): mixed {
		return 'id' === $offset ? 5 : 3; }
	public function offsetSet( mixed $offset, mixed $value ): void {}
	public function offsetUnset( mixed $offset ): void {}
	public function get_header( string $name ): string {
		return $this->range; }
	public function get_method(): string {
		return $this->method; }
	public function get_route(): string {
		return '/pandatask/v1/notes/5/assets/3/content'; }
}
final class WP_REST_Response {
	public function __construct( private mixed $data, private int $status = 200, private array $headers = array() ) {}
	public function get_data(): mixed {
		return $this->data; }
	public function get_status(): int {
		return $this->status; }
	public function get_headers(): array {
		return $this->headers; }
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

use Pandatask\Application\Note\NoteAssetService;
use Pandatask\Application\Note\NoteAssetProjection;
use Pandatask\Infrastructure\Media\NoteAssetStorage;
use Pandatask\Infrastructure\Media\NoteAssetStream;
use Pandatask\Infrastructure\Media\NoteAudioMetadata;
use Pandatask\Infrastructure\Persistence\NoteAssetRepository;
use Pandatask\Http\Rest\V1\NoteAssetRouteHandler;
use Pandatask\Http\Rest\V1\NoteAssetRouteRegistrar;

$checks = 0;
function audio_check( bool $condition, string $message ): void {
	++$GLOBALS['checks'];
	if ( ! $condition ) {
		throw new RuntimeException( $message ); }
}
function audio_wav( int $frames = 8000, int $rate = 8000 ): string {
	$data = str_repeat( "\0", $frames * 2 );
	return 'RIFF' . pack( 'V', 36 + strlen( $data ) ) . 'WAVEfmt ' . pack( 'VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16 ) . 'data' . pack( 'V', strlen( $data ) ) . $data;
}
function audio_remove( string $path ): void {
	if ( is_link( $path ) || is_file( $path ) ) {
		unlink( $path );
		return; }
	foreach ( new DirectoryIterator( $path ) as $entry ) {
		if ( ! $entry->isDot() ) {
			audio_remove( $entry->getPathname() ); }
	}
	rmdir( $path );
}
$scratch = sys_get_temp_dir() . '/pandatask-notes-audio-' . bin2hex( random_bytes( 8 ) );
mkdir( $scratch, 0700 );
mkdir( $scratch . '/public/site/wp-content/uploads', 0700, true );
define( 'ABSPATH', $scratch . '/public/site/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'MINUTE_IN_SECONDS', 60 );
$GLOBALS['asset_test_root'] = $scratch . '/protected';
$wpdb                       = new NoteAudioTestDb();
$storage                    = new NoteAssetStorage();

try {
	$wav      = audio_wav();
	$metadata = $storage->validate_blob( $wav, '../Evidence.xyz', 'Original observation', 'audio' );
	audio_check( is_array( $metadata ) && 'audio/wav' === $metadata['mime_type'] && 'Evidence.wav' === $metadata['filename'] && 'Original observation' === $metadata['description'] && '' === $metadata['alt'], 'WAV identity and separate description.' );
	audio_check( null === $metadata['width'] && null === $metadata['height'] && 1000 === $metadata['duration_ms'] && 8000 === $metadata['sample_rate'] && 1 === $metadata['channels'] && hash( 'sha256', $wav ) === $metadata['content_hash'], 'Metadata derived from exact original.' );
	$fractional = $storage->validate_blob( audio_wav( 11, 44100 ), '', '', 'audio' );
	audio_check( 0 === $fractional['duration_ms'], 'Duration uses integer floor, including submillisecond audio.' );
	foreach ( array( '', substr( $wav, 0, -1 ), $wav . 'x', substr_replace( $wav, 'RIFX', 0, 4 ), substr_replace( $wav, pack( 'v', 3 ), 20, 2 ), substr_replace( $wav, pack( 'v', 2 ), 22, 2 ), substr_replace( $wav, pack( 'V', 7999 ), 24, 4 ), substr_replace( $wav, pack( 'V', 192001 ), 24, 4 ), substr_replace( $wav, pack( 'V', 1 ), 28, 4 ), substr_replace( $wav, pack( 'v', 4 ), 32, 2 ), substr_replace( $wav, pack( 'v', 8 ), 34, 2 ), substr_replace( $wav, pack( 'V', 15999 ), 40, 4 ), substr_replace( $wav, 'JUNK', 36, 4 ) ) as $invalid ) {
		audio_check( is_wp_error( $storage->validate_blob( $invalid, '', '', 'audio' ) ), 'Malformed/truncated/non-PCM audio rejected.' );
	}
	$extra      = 'JUNK' . pack( 'V', 3 ) . 'abc' . "\0";
	$with_chunk = substr_replace( substr( $wav, 0, 36 ) . $extra . substr( $wav, 36 ), pack( 'V', strlen( $wav ) + strlen( $extra ) - 8 ), 4, 4 );
	audio_check( is_array( $storage->validate_blob( $with_chunk, '', '', 'audio' ) ), 'Valid padded ancillary chunk preserves original identity.' );
	$duplicate = substr_replace( $wav . substr( $wav, 36 ), pack( 'V', strlen( $wav ) * 2 - 44 ), 4, 4 );
	audio_check( is_wp_error( $storage->validate_blob( $duplicate, '', '', 'audio' ) ), 'Duplicate data chunk rejected.' );
	audio_check( is_wp_error( $storage->validate_blob( audio_wav( 8000 * 300 + 1 ), '', '', 'audio' ) ), 'Audio over five minutes rejected without duration rounding loophole.' );
	$handle = tmpfile();
	fwrite( $handle, $wav );
	audio_check( is_wp_error( NoteAudioMetadata::inspect( $handle, NoteAudioMetadata::MAX_BYTES + 1 ) ), 'Audio byte cap checked before scanning.' );
	fclose( $handle );

	$root = $storage->staging_root();
	audio_check( is_string( $root ) && 0750 === ( fileperms( $root ) & 0777 ), 'Private per-site staging root.' );
	$path = $root . '/synthetic.wav';
	file_put_contents( $path, $wav );
	audio_check( $metadata === $storage->validate_file( $path, '../Evidence.xyz', 'Original observation', 'audio' ), 'File and blob validation produce identical metadata.' );
	$key = $storage->allocate_key( 'audio/wav' );
	audio_check( is_string( $key ) && ! file_exists( $scratch . '/protected/notes/' . $key ), 'Journal key allocated without publishing.' );
	$oversize_path = $root . '/oversize.wav';
	$oversize_handle = fopen( $oversize_path, 'xb' );
	ftruncate( $oversize_handle, NoteAudioMetadata::MAX_BYTES + 1 );
	fclose( $oversize_handle );
	$oversize = $storage->validate_file( $oversize_path, '', '', 'audio' );
	audio_check( is_wp_error( $oversize ) && 413 === $oversize->data['status'], 'Real staging file byte cap rejects oversized sparse original.' );
	$written = $storage->write_file( $path, 'audio/wav', $key );
	audio_check( is_array( $written ) && $wav === $storage->read( $key ) && $written === $storage->write_file( $path, 'audio/wav', $key ), 'Immutable publication accepts exact reserved-key retry.' );

	$namespace_dir = dirname( $scratch . '/protected/notes/' . $key );
	$recovery_key = $storage->allocate_key( 'audio/wav' );
	$recovery_final = $scratch . '/protected/notes/' . $recovery_key;
	file_put_contents( $recovery_final . '.pending', substr( $wav, 0, 101 ) );
	chmod( $recovery_final . '.pending', 0600 );
	audio_check( ! file_exists( $recovery_final ) && is_wp_error( $storage->read( $recovery_key ) ), 'Interrupted pending copy has no readable final name.' );
	$recovered = $storage->write_file( $path, 'audio/wav', $recovery_key );
	audio_check( is_array( $recovered ) && hash( 'sha256', $wav ) === hash_file( 'sha256', $recovery_final ) && ! file_exists( $recovery_final . '.pending' ), 'Retry replaces interrupted pending copy and publishes exact original.' );
	audio_check( 0640 === ( fileperms( $recovery_final ) & 0777 ), 'Atomic publication preserves established final-file permissions.' );

	// Reproduce death after the no-replace link but before cleanup/durability ACK.
	link( $recovery_final, $recovery_final . '.pending' );
	chmod( $recovery_final, 0600 );
	$replayed = $storage->write_file( $path, 'audio/wav', $recovery_key );
	clearstatcache( true, $recovery_final );
	audio_check( $recovered === $replayed && 0640 === ( fileperms( $recovery_final ) & 0777 ) && ! file_exists( $recovery_final . '.pending' ), 'Exact linked-final replay restores permissions and removes pending hard link after durability barrier.' );

	$old_partial_key = $storage->allocate_key( 'audio/wav' );
	$old_partial_final = $scratch . '/protected/notes/' . $old_partial_key;
	file_put_contents( $old_partial_final, 'old incomplete final' );
	file_put_contents( $old_partial_final . '.pending', 'retain until explicit cleanup' );
	audio_check( is_wp_error( $storage->write_file( $path, 'audio/wav', $old_partial_key ) ) && 'old incomplete final' === file_get_contents( $old_partial_final ) && file_exists( $old_partial_final . '.pending' ), 'Legacy partial final mismatch fails closed without replacing either name.' );
	audio_check( true === $storage->delete_managed( $old_partial_key ) && ! file_exists( $old_partial_final ) && ! file_exists( $old_partial_final . '.pending' ), 'Managed deletion removes both names for an unreferenced canonical key.' );

	$failed_key = $storage->allocate_key( 'audio/wav' );
	$failed_final = $scratch . '/protected/notes/' . $failed_key;
	$short_source = tmpfile();
	fwrite( $short_source, substr( $wav, 0, 100 ) );
	$publish = new ReflectionMethod( NoteAssetStorage::class, 'publish_handle' );
	$failed = $publish->invoke( $storage, $short_source, $metadata, $failed_key );
	fclose( $short_source );
	audio_check( is_wp_error( $failed ) && ! file_exists( $failed_final ) && ! file_exists( $failed_final . '.pending' ), 'Incomplete source copy cannot publish a final original and removes its checked pending file.' );

	$pending_key = $storage->allocate_key( 'audio/wav' );
	$pending_final = $scratch . '/protected/notes/' . $pending_key;
	file_put_contents( $pending_final . '.pending', 'orphan pending only' );
	// A finalized key with a second regular pending name consumes one GC slot.
	file_put_contents( $recovery_final . '.pending', 'interrupted unrelated attempt under same locked key' );
	$inventory = $storage->managed_keys( '', 1000 );
	$counts = array_count_values( $inventory['keys'] );
	audio_check( 1 === ( $counts[ $pending_key ] ?? 0 ) && 1 === ( $counts[ $recovery_key ] ?? 0 ), 'GC maps pending-only and final/pending pairs to exactly one canonical key each.' );
	$cursor = ''; $paged = array();
	do {
		$page = $storage->managed_keys( $cursor, 1 );
		audio_check( count( $page['keys'] ) <= 1, 'GC key budget includes pending identities without duplicate slots.' );
		$paged = array_merge( $paged, $page['keys'] );
		$cursor = $page['next_cursor'] ?? '';
	} while ( ! $page['done'] );
	audio_check( $inventory['keys'] === $paged && count( $paged ) === count( array_unique( $paged ) ), 'Pending-aware lexical pagination is complete and duplicate-free.' );
	audio_check( true === $storage->delete_managed( $pending_key ) && ! file_exists( $pending_final . '.pending' ), 'GC can delete pending-only orphan without a final file.' );
	file_put_contents( $pending_final . '.pending', 'rollback pending only' );
	audio_check( true === $storage->discard_created( $pending_key ) && ! file_exists( $pending_final . '.pending' ), 'Rollback discard also removes a pending-only canonical key.' );
	audio_check( is_array( $storage->write_file( $path, 'audio/wav', $recovery_key ) ) && ! file_exists( $recovery_final . '.pending' ), 'Exact original replay cleans a regular interrupted pending name.' );

	$pending_symlink_key = $storage->allocate_key( 'audio/wav' );
	$pending_symlink_final = $scratch . '/protected/notes/' . $pending_symlink_key;
	$pending_outside = $scratch . '/pending-outside.wav';
	file_put_contents( $pending_outside, 'outside must remain unchanged' );
	chmod( $pending_outside, 0644 );
	symlink( $pending_outside, $pending_symlink_final . '.pending' );
	audio_check( is_wp_error( $storage->write_file( $path, 'audio/wav', $pending_symlink_key ) ) && ! file_exists( $pending_symlink_final ) && 'outside must remain unchanged' === file_get_contents( $pending_outside ) && 0644 === ( fileperms( $pending_outside ) & 0777 ), 'Pending symlink blocks publication without writing or chmodding its outside target.' );
	audio_check( is_wp_error( $storage->delete_managed( $pending_symlink_key ) ) && is_link( $pending_symlink_final . '.pending' ), 'Managed deletion refuses an associated pending symlink.' );
	unlink( $pending_symlink_final . '.pending' );
	symlink( $pending_outside, $recovery_final . '.pending' );
	audio_check( is_wp_error( $storage->write_file( $path, 'audio/wav', $recovery_key ) ) && hash( 'sha256', $wav ) === hash_file( 'sha256', $recovery_final ) && is_link( $recovery_final . '.pending' ), 'Unsafe cleanup after complete publication returns an error and preserves original plus pending evidence.' );
	unlink( $recovery_final . '.pending' );
	audio_check( $recovered === $storage->write_file( $path, 'audio/wav', $recovery_key ), 'Complete final recovers on exact retry after cleanup obstruction is removed.' );

	$legacy_pending_key = str_repeat( 'e', 64 ) . '.wav';
	$legacy_pending_path = $scratch . '/protected/notes/' . $legacy_pending_key . '.pending';
	file_put_contents( $legacy_pending_path, 'legacy namespace ownership is unknown' );
	audio_check( false === $storage->delete_managed( $legacy_pending_key ) && false === $storage->discard_created( $legacy_pending_key ) && file_exists( $legacy_pending_path ), 'Pending cleanup preserves unowned legacy flat-key restrictions.' );

	file_put_contents( $path, audio_wav( 8001 ) );
	audio_check( is_wp_error( $storage->write_file( $path, 'audio/wav', $key ) ) && $wav === $storage->read( $key ), 'Changed retry never overwrites original.' );
	file_put_contents( $path, $wav );
	$outside = $scratch . '/outside.wav';
	file_put_contents( $outside, $wav );
	audio_check( is_wp_error( $storage->validate_file( $outside, '', '', 'audio' ) ) && is_wp_error( $storage->write_file( $outside, 'audio/wav' ) ), 'External paths have no staging authority.' );
	symlink( $path, $root . '/link.wav' );
	audio_check( is_wp_error( $storage->validate_file( $root . '/link.wav', '', '', 'audio' ) ), 'Staging symlink rejected.' );
	symlink( $root, $root . '/alias' );
	audio_check( is_wp_error( $storage->validate_file( $root . '/alias/synthetic.wav', '', '', 'audio' ) ), 'Symlinked staging component rejected.' );
	$bad_key = $storage->allocate_key( 'audio/wav' );
	symlink( $outside, $scratch . '/protected/notes/' . $bad_key );
	audio_check( is_wp_error( $storage->write_file( $path, 'audio/wav', $bad_key ) ), 'Destination symlink rejected.' );
	audio_check( in_array( $key, $storage->managed_keys()['keys'], true ), 'WAV participates in bounded GC enumeration.' );

	$repo = new NoteAssetRepository();
	$id   = $repo->insert_asset(
		5,
		$metadata + $written + array(
			'capture_id'   => 'synthetic-audio',
			'capture_hash' => str_repeat( 'a', 64 ),
		),
		7
	);
	audio_check( 3 === $id && $repo->link( 5, $id ), 'Audio inserted and linked under canonical note.' );
	$projected = NoteAssetProjection::project( $repo->list_for_note( 5 ), 5 )[0];
	audio_check( null === $projected['width'] && null === $projected['height'] && 1000 === $projected['duration_ms'] && hash( 'sha256', $wav ) === $projected['content_hash'] && ! isset( $projected['storage_key'] ), 'Projection exposes audio metadata without paths.' );
	audio_check( $repo->clone_for_note( 6, $repo->list_for_note( 5 ), 7 ), 'Published audio clone retains shared original.' );
	$cloned = $repo->list_for_note( 6 )[0];
	foreach ( array( 'storage_key', 'content_hash', 'duration_ms', 'sample_rate', 'channels', 'description', 'width', 'height' ) as $field ) {
		audio_check( $cloned[ $field ] === ( 'storage_key' === $field ? $key : $metadata[ $field ] ), 'Clone preserves immutable audio metadata.' );
	}
	$snapshot = $repo->list_for_note( 5 );
	audio_check( $repo->unlink( 5, $id ) && $repo->restore_links( 5, $snapshot ) && $snapshot === $repo->list_for_note( 5 ), 'History restore retains immutable audio metadata and order.' );
	audio_check( ! $repo->clone_for_note( 6, array_fill( 0, 21, $snapshot[0] ), 7 ) && ! $repo->restore_links( 5, array_fill( 0, 21, $snapshot[0] ) ), 'Combined current-asset cap remains twenty.' );

	$service = new NoteAssetService();
	audio_check( ! isset( $service->get( 5, $id, array(), 7 )['content_base64'] ), 'Metadata default excludes audio bytes.' );
	audio_check( $wav === base64_decode( $service->get( 5, $id, array( 'include_content' => true ), 7 )['content_base64'] ), 'Small explicit inline audio works.' );
	$denied = $service->content( 5, $id, 8, 'invalid' );
	audio_check( is_wp_error( $denied ) && 403 === $denied->data['status'], 'Current authorization precedes range handling or storage.' );
	$denied = $service->content( 5, $id, 0 );
	audio_check( is_wp_error( $denied ) && 401 === $denied->data['status'], 'Unauthenticated content request denied.' );
	audio_check(
		is_wp_error(
			$service->add(
				5,
				array(
					'expected_version' => 1,
					'asset_capture_id' => 'old-image-upload',
					'content_base64'   => base64_encode( $wav ),
					'kind'             => 'audio',
				),
				7
			)
		),
		'Existing image POST does not admit audio.'
	);

	$handler   = new NoteAssetRouteHandler();
	$registrar = new NoteAssetRouteRegistrar();
	foreach ( array(
		'bytes=0-9'      => array( 0, 10 ),
		'bytes=10-'      => array( 10, strlen( $wav ) - 10 ),
		'bytes=-11'      => array( strlen( $wav ) - 11, 11 ),
		'bytes=0-999999' => array( 0, strlen( $wav ) ),
	) as $range => $slice ) {
		$response = $handler->content( new WP_REST_Request( 'GET', $range ) );
		audio_check( 206 === $response->get_status() && 'private, no-store' === $response->get_headers()['Cache-Control'] && 'nosniff' === $response->get_headers()['X-Content-Type-Options'], 'Partial response carries privacy headers.' );
		ob_start();
		$served = $registrar->serve_content( false, $response, new WP_REST_Request( 'GET', $range ), null );
		$body   = ob_get_clean();
		audio_check( $served && substr( $wav, $slice[0], $slice[1] ) === $body && (string) $slice[1] === $response->get_headers()['Content-Length'], 'REST partial stream yields selected exact bytes.' );
	}
	foreach ( array( 'bytes=', 'bytes=0-1,3-4', 'bytes=-0', 'bytes=4-3', 'bytes=999999-', 'items=0-1', 'bytes=9999999999999999999999999-' ) as $range ) {
		$response = $handler->content( new WP_REST_Request( 'GET', $range ) );
		audio_check( 416 === $response->get_status() && 'bytes */' . strlen( $wav ) === $response->get_headers()['Content-Range'], 'Invalid or multiple ranges return 416.' );
	}
	$response = $handler->content( new WP_REST_Request( 'HEAD' ) );
	ob_start();
	$served = $registrar->serve_content( false, $response, new WP_REST_Request( 'HEAD' ), null );
	$body   = ob_get_clean();
	audio_check( $served && '' === $body && (string) strlen( $wav ) === $response->get_headers()['Content-Length'], 'HEAD has complete headers and no original bytes.' );

	// Build a representative 115 MiB original on disk using bounded blocks.
	$frames = 192000 * 300;
	$large  = $root . '/large.wav';
	$handle = fopen( $large, 'xb' );
	fwrite( $handle, 'RIFF' . pack( 'V', 36 + $frames * 2 ) . 'WAVEfmt ' . pack( 'VvvVVvv', 16, 1, 1, 192000, 384000, 2, 16 ) . 'data' . pack( 'V', $frames * 2 ) );
	$block = str_repeat( "\0", NoteAssetStream::BLOCK_BYTES );
	for ( $remaining = $frames * 2; $remaining > 0; ) {
		$count = min( strlen( $block ), $remaining );
		fwrite( $handle, substr( $block, 0, $count ) );
		$remaining -= $count;
	}
	fclose( $handle );
	memory_reset_peak_usage();
	$before        = memory_get_usage( true );
	$large_meta    = $storage->validate_file( $large, 'long.wav', '', 'audio' );
	$large_receipt = $storage->write_file( $large, 'audio/wav' );
	audio_check( is_array( $large_receipt ) && 300000 === $large_meta['duration_ms'], 'Maximum-rate five-minute original validated and published.' );
	$stream    = $storage->open_stream( $large_receipt['storage_key'] );
	$hash      = hash_init( 'sha256' );
	$count     = 0;
	$max_block = 0;
	$delivered = $stream->deliver(
		false,
		static function ( string $part ) use ( $hash, &$count, &$max_block ): void {
			hash_update( $hash, $part );
			$count    += strlen( $part );
			$max_block = max( $max_block, strlen( $part ) );
		}
	);
	audio_check( $delivered && $count === $large_meta['bytes'] && $max_block <= 65536 && hash_final( $hash ) === $large_meta['content_hash'] && memory_get_peak_usage( true ) - $before < 8 * 1024 * 1024, 'Long full GET stays in bounded blocks and preserves digest.' );
	$stream = $storage->open_stream( $large_receipt['storage_key'] );
	$stream->select_range( 'bytes=0-' );
	audio_check( '8388608' === $stream->headers()['Content-Length'] && str_starts_with( $stream->headers()['Content-Range'], 'bytes 0-8388607/' ), 'Open partial range advertises actual 8 MiB bounded extent.' );
	$wpdb->assets[3] = array_merge( $wpdb->assets[3], $large_meta, $large_receipt );
	$inline          = $service->get( 5, 3, array( 'include_content' => true ), 7 );
	audio_check( is_wp_error( $inline ) && 413 === $inline->data['status'] && is_array( $service->content( 5, 3, 7 ) ), 'Large audio inline returns 413 while stream remains available.' );
	$inline = $storage->read( $large_receipt['storage_key'], 1048576 );
	audio_check( is_wp_error( $inline ) && 413 === $inline->data['status'], 'Inline cap also checks actual storage size.' );
	unset( $stream, $response );
} finally {
	audio_remove( $scratch );
}
echo "notes-audio: {$checks} checks passed\n";
