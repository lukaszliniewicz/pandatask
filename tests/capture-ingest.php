<?php
/** Synthetic capture manifest and durable private chunk acceptance. */

declare(strict_types=1);

final class WP_Error {
	public function __construct( public string $code, public string $message, public array $data = array() ) {}
}
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function __( string $text, string $domain = '' ): string { return $text; }
function wp_unslash( string $text ): string { return stripslashes( $text ); }
function wp_parse_url( string $url ): array|false { return parse_url( $url ); }
function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }
function wp_kses_allowed_html( string $context ): array { return array( 'p' => array(), 'br' => array() ); }
function wp_kses( string $html, array $allowed ): string { return strip_tags( $html, '<p><br>' ); }
function esc_html( string $text ): string { return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' ); }
function wp_strip_all_tags( string $html, bool $remove_breaks = false ): string { return strip_tags( $html ); }
function apply_filters( string $name, mixed $value ): mixed { return 'pandatask_protected_media_dir' === $name ? $GLOBALS['capture_test_root'] : $value; }
function wp_upload_dir( mixed $time = null, bool $create = true ): array { return array( 'basedir' => ABSPATH . 'wp-content/uploads' ); }
function wp_mkdir_p( string $path ): bool { return is_dir( $path ) || mkdir( $path, 0750, true ); }

require dirname( __DIR__ ) . '/vendor/autoload.php';

use Pandatask\Domain\Capture\CaptureManifest;
use Pandatask\Domain\Note\NoteInput;
use Pandatask\Infrastructure\Media\CaptureStagingStore;
use Pandatask\Infrastructure\Media\NoteAssetStorage;

$checks = 0;
$check = static function ( bool $value, string $message ) use ( &$checks ): void {
	++$checks;
	if ( ! $value ) { throw new RuntimeException( $message ); }
};
$parse = static function ( array $m ): array|WP_Error {
	$raw = json_encode( $m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	return CaptureManifest::parse( $raw, hash( 'sha256', $raw ) );
};
$m = json_decode( file_get_contents( dirname( __DIR__ ) . '/desktop/contracts/text-v1.json' ), true );
foreach ( array( 'text', 'selection' ) as $kind ) {
	$raw = file_get_contents( dirname( __DIR__ ) . '/desktop/contracts/' . $kind . '-v1.json' );
	$parsed = CaptureManifest::parse( $raw, hash( 'sha256', $raw ) );
	$check( is_array( $parsed ) && $kind === $parsed['kind'], 'Frozen fixture accepted: ' . $kind );
	$source = CaptureManifest::source( $parsed );
	$check( is_array( NoteInput::sources( array( $source ) ) ), 'Reserved namespace canonical normalization.' );
	$check( 1792108800123 === $source['locator']->created_at_ms && '2026-10-16T00:00:00Z' === $source['captured_at'], 'Exact milliseconds and whole UTC seconds preserved.' );
	$check( is_wp_error( CaptureManifest::parse( $raw . ' ', hash( 'sha256', $raw ) ) ), 'Exact bytes including whitespace are hashed.' );
}
foreach ( array( 'owner' => 7, 'scope' => 'board', 'path' => '/synthetic/path', 'protocol_version' => 1.0, 'capture_id' => strtoupper( $m['capture_id'] ), 'created_at_ms' => 253402300800000, 'text' => "invalid\0text", 'parent_capture_id' => $m['capture_id'], 'assets' => (object) array() ) as $field => $value ) {
	$bad = $m; $bad[ $field ] = $value;
	// Preserve the float token in the raw wire representation.
	$raw = json_encode( $bad, JSON_PRESERVE_ZERO_FRACTION );
	$check( is_wp_error( CaptureManifest::parse( $raw, hash( 'sha256', $raw ) ) ), 'Invalid field rejected: ' . $field );
}
$check( is_wp_error( CaptureManifest::parse( '{"bad":"' . "\xff" . '"}', str_repeat( 'a', 64 ) ) ), 'Invalid UTF-8 rejected.' );
$bad = $m; $bad['text'] = str_repeat( 'a', 65537 ); $check( is_wp_error( $parse( $bad ) ), 'Text byte cap.' );
$bad = $m; $bad['text'] = str_repeat( 'a', 131073 ); $raw = json_encode( $bad );
$check( 413 === CaptureManifest::parse( $raw, hash( 'sha256', $raw ) )->data['status'], 'Manifest byte cap.' );
foreach ( array( '<', '&' ) as $character ) {
	$large = $m; $large['text'] = str_repeat( $character, 65536 );
	$validated = $parse( $large );
	$note = NoteInput::normalize( array( 'capture_id' => 'desktop:' . $m['capture_id'], 'content' => $large['text'], 'sources' => array( CaptureManifest::source( $validated ) ) ) );
	$check( is_array( $note ) && $large['text'] === $note['content_text'], 'Full 64KiB escaped plain text remains intact.' );
	$check( 50000 === strlen( CaptureManifest::source( $validated )['excerpt'] ) && CaptureManifest::source( $validated )['locator']->excerpt_truncated, 'Excerpt independent of full body.' );
}
$check( is_wp_error( NoteInput::normalize( array( 'capture_id' => 'test-long-content', 'content' => str_repeat( 'a', 200001 ) ) ) ), 'Actual Note text remains bounded at 200000 characters.' );
$check( is_wp_error( NoteInput::sources( array( array( 'namespace' => 'other:v1', 'external_id' => 'x' ) ) ) ), 'Namespace exception is exact.' );
$selection = json_decode( file_get_contents( dirname( __DIR__ ) . '/desktop/contracts/selection-v1.json' ) );
$selection->observation->producer_version = str_repeat( 'v', 128 );
foreach ( array( 'application', 'window', 'document_title' ) as $field ) { $selection->observation->$field = str_repeat( 'x', 1024 ); }
$selection->observation->document_uri = 'https://example.test/' . str_repeat( 'x', 2027 );
$selection->observation->file_locator = str_repeat( 'x', 2048 );
$raw = json_encode( $selection ); $valid = CaptureManifest::parse( $raw, hash( 'sha256', $raw ) );
$check( is_array( $valid ) && is_array( NoteInput::sources( array( CaptureManifest::source( $valid ) ) ) ), 'Maximum observation fits canonical source.' );
$selection->observation->method = 'paste'; $raw = json_encode( $selection );
$check( is_wp_error( CaptureManifest::parse( $raw, hash( 'sha256', $raw ) ) ), 'Paste cannot assert device attribution.' );

// Formatted text is announced by one exact value, and never on an annotation.
$raw = file_get_contents( dirname( __DIR__ ) . '/desktop/contracts/markdown-note-v1.json' );
$formatted = CaptureManifest::parse( $raw, hash( 'sha256', $raw ) );
$check( is_array( $formatted ) && 'markdown' === $formatted['content_format'], 'Markdown fixture accepted.' );
$check( $formatted['text'] === CaptureManifest::source( $formatted )['excerpt'], 'The source keeps the text as it was typed.' );
foreach ( array( 'plain', 'html', 'Markdown', '', null, true ) as $format ) {
	$bad = $m; $bad['content_format'] = $format;
	$check( is_wp_error( $parse( $bad ) ), 'Only markdown may be named as a format.' );
}
$annotation = $m; $annotation['kind'] = 'annotation'; $annotation['parent_capture_id'] = '0199a000-0000-7000-8000-000000000099'; $annotation['parent_note_version'] = 1;
$check( is_array( $parse( $annotation ) ), 'Plain annotation accepted.' );
$annotation['content_format'] = 'markdown';
$check( is_wp_error( $parse( $annotation ) ), 'Annotation refuses a format.' );

// Source excerpts are immutable evidence independent of the editable Note body.
$quoted = json_decode( file_get_contents( dirname( __DIR__ ) . '/desktop/contracts/selection-v1.json' ), true );
$quoted['text'] = 'My edited body with commentary.';
$quoted['observation']['excerpt'] = "  Original passage.\n";
foreach ( array( 'accessibility', 'primary' ) as $method ) {
	$quoted['observation']['method'] = $method;
	$valid = $parse( $quoted );
	$check( is_array( $valid ) && $quoted['text'] === $valid['text'], 'Editable body preserved for ' . $method );
	$source = CaptureManifest::source( $valid );
	$check( $quoted['observation']['excerpt'] === $source['excerpt'] && ! isset( $source['locator']->observation->excerpt ), 'Original quote extracted without duplicating it in locator.' );
	$check( isset( $valid['observation']->excerpt ), 'Source projection does not mutate immutable parsed evidence.' );
	$check( strlen( json_encode( $source['locator'] ) ) < 16384 && is_array( NoteInput::sources( array( $source ) ) ), 'Quote source fits existing locator contract.' );
}
$unicode = $quoted; $unicode['observation']['excerpt'] = str_repeat( 'a', 49999 ) . '🐼x';
$source = CaptureManifest::source( $parse( $unicode ) );
$check( str_repeat( 'a', 49999 ) . '🐼' === $source['excerpt'] && $source['locator']->excerpt_truncated, 'Quote truncation counts Unicode characters.' );
$large = $quoted; $large['text'] = str_repeat( "\t", 65535 ) . 'b'; $large['observation']['excerpt'] = str_repeat( "\n", 65535 ) . 'q';
$raw = json_encode( $large );
$check( strlen( $raw ) > 131072 && strlen( $raw ) < 393216 && is_array( $parse( $large ) ), 'Quote-aware manifest uses larger bound with individual 64KiB limits.' );
$legacy = $large; $legacy['observation']['method'] = 'accessibility'; unset( $legacy['observation']['excerpt'] );
$check( 413 === $parse( $legacy )->data['status'], 'Legacy manifest retains 128KiB cap.' );
$too_large = $quoted; $too_large['text'] = str_repeat( "\x01", 65535 ) . 'x'; $too_large['observation']['excerpt'] = $too_large['text'];
$check( 413 === $parse( $too_large )->data['status'], 'Quote-aware hard cap is enforced before parsing.' );
foreach ( array( null, 42, '', '   ', "invalid\0quote", str_repeat( 'x', 65537 ) ) as $excerpt ) {
	$bad = $quoted; $bad['observation']['excerpt'] = $excerpt;
	$check( is_wp_error( $parse( $bad ) ), 'Invalid quote type, emptiness or size rejected.' );
}
foreach ( array( 'paste', 'legacy_import' ) as $method ) {
	$bad = $quoted; $bad['observation']['method'] = $method;
	$check( is_wp_error( $parse( $bad ) ), 'Only selection methods may carry excerpts.' );
}
$bad = $quoted; unset( $bad['observation']['excerpt'] );
$check( is_wp_error( $parse( $bad ) ), 'PRIMARY requires its original quote.' );
$bad['observation']['method'] = 'accessibility';
$check( is_array( $parse( $bad ) ), 'Historical accessibility without quote remains valid.' );
$bad = $quoted; $bad['observation']['unknown'] = 'extra';
$check( is_wp_error( $parse( $bad ) ), 'Optional excerpt does not relax unknown-field validation.' );

// Optional title, destination and client_name manifest fields.
$optional = $m;
$optional['title'] = 'A title';
$optional['destination'] = 'task';
$optional['client_name'] = 'Synthetic laptop';
$parsed_optional = $parse( $optional );
$check( is_array( $parsed_optional ) && 'A title' === $parsed_optional['title'] && 'task' === $parsed_optional['destination'] && 'Synthetic laptop' === $parsed_optional['client_name'], 'All optional capture fields accepted on text.' );
$optional_source = CaptureManifest::source( $parsed_optional );
$check( array( 'created_at_ms', 'client_name', 'observation', 'excerpt_truncated' ) === array_keys( (array) $optional_source['locator'] ) && 'Synthetic laptop' === $optional_source['locator']->client_name, 'Client name is stored next to created_at_ms.' );
foreach ( array( 'title', 'destination', 'client_name' ) as $field ) {
	$bad = $m; $bad[ $field ] = null;
	$check( is_wp_error( $parse( $bad ) ), 'Null optional field rejected: ' . $field );
}
foreach ( array(
	array( '', 'empty' ),
	array( '   ', 'spaces' ),
	array( "\n", 'newline' ),
	array( "line\nbreak", 'line break' ),
	array( "line\rbreak", 'carriage return' ),
	array( "tab\there", 'tab' ),
	array( "bad\0title", 'NUL' ),
	array( "bad\x01title", 'control' ),
	array( "bad\u{2028}title", 'line separator' ),
	array( "bad\u{2029}title", 'paragraph separator' ),
	array( 42, 'integer' ),
	array( array(), 'array' ),
	array( true, 'boolean' ),
) as [$value, $label] ) {
	$bad = $m; $bad['title'] = $value;
	$check( is_wp_error( $parse( $bad ) ), 'Invalid title rejected: ' . $label );
	$bad = $m; $bad['client_name'] = $value;
	$check( is_wp_error( $parse( $bad ) ), 'Invalid client_name rejected: ' . $label );
}
$bad = $m; $bad['title'] = str_repeat( '🐼', 255 );
$check( is_array( $parse( $bad ) ), 'Title limit counts 255 Unicode characters.' );
$bad = $m; $bad['title'] = str_repeat( '🐼', 256 );
$check( is_wp_error( $parse( $bad ) ), 'Title over 255 characters rejected.' );
$bad = $m; $bad['client_name'] = str_repeat( '🐼', 64 );
$check( is_array( $parse( $bad ) ), 'Client name limit counts 64 Unicode characters.' );
$bad = $m; $bad['client_name'] = str_repeat( '🐼', 65 );
$check( is_wp_error( $parse( $bad ) ), 'Client name over 64 characters rejected.' );
foreach ( array( 'note', '', 'TASK', 'Task', 1, array() ) as $destination ) {
	$bad = $m; $bad['destination'] = $destination;
	$check( is_wp_error( $parse( $bad ) ), 'Destination must be exactly task.' );
}
foreach ( array( 'text', 'selection', 'audio', 'screenshot' ) as $kind ) {
	$with_title = $m; $with_title['kind'] = $kind; $with_title['title'] = 'Allowed title'; $with_title['client_name'] = 'Allowed computer';
	if ( 'audio' === $kind || 'screenshot' === $kind ) {
		$asset = array( 'asset_id' => '0199a000-0000-7000-8000-000000000003', 'kind' => $kind, 'mime_type' => ( 'audio' === $kind ? 'audio/wav' : 'image/png' ), 'filename' => ( 'audio' === $kind ? 'a.wav' : 'a.png' ), 'byte_length' => 1, 'sha256' => str_repeat( 'a', 64 ), 'width' => ( 'audio' === $kind ? null : 1 ), 'height' => ( 'audio' === $kind ? null : 1 ), 'duration_ms' => ( 'audio' === $kind ? 1000 : null ), 'sample_rate' => ( 'audio' === $kind ? 8000 : null ), 'channels' => ( 'audio' === $kind ? 1 : null ) );
		$with_title['assets'] = array( $asset );
		$with_title['text'] = 'audio' === $kind ? '' : 'Screenshot text';
	}
	$check( is_array( $parse( $with_title ) ), 'Title and client name accepted for kind: ' . $kind );
}
$bad = $m; $bad['kind'] = 'audio'; $bad['text'] = ''; $bad['destination'] = 'task'; $bad['assets'] = array( array( 'asset_id' => '0199a000-0000-7000-8000-000000000003', 'kind' => 'audio', 'mime_type' => 'audio/wav', 'filename' => 'a.wav', 'byte_length' => 1, 'sha256' => str_repeat( 'a', 64 ), 'width' => null, 'height' => null, 'duration_ms' => 1000, 'sample_rate' => 8000, 'channels' => 1 ) );
$check( is_wp_error( $parse( $bad ) ), 'Destination task is refused on audio.' );
foreach ( array( 'title' => 'Annotation title', 'destination' => 'task', 'client_name' => 'Synthetic laptop' ) as $field => $value ) {
	$bad = $m; $bad['kind'] = 'annotation'; $bad['parent_capture_id'] = $m['capture_id']; $bad['parent_note_version'] = 1; $bad[ $field ] = $value;
	$check( is_wp_error( $parse( $bad ) ), 'Optional field refused on annotation: ' . $field );
}
$shot_task = $m; $shot_task['kind'] = 'screenshot'; $shot_task['text'] = ''; $shot_task['destination'] = 'task'; $shot_task['assets'] = array( array( 'asset_id' => '0199a000-0000-7000-8000-000000000003', 'kind' => 'screenshot', 'mime_type' => 'image/png', 'filename' => 'a.png', 'byte_length' => 1, 'sha256' => str_repeat( 'a', 64 ), 'width' => 1, 'height' => 1, 'duration_ms' => null, 'sample_rate' => null, 'channels' => null ) );
$check( is_wp_error( $parse( $shot_task ) ), 'Screenshot task needs a title or non-blank text.' );
$shot_task['text'] = "  \n"; $check( is_wp_error( $parse( $shot_task ) ), 'Screenshot task refuses whitespace-only text.' );
$shot_task['title'] = 'Screenshot task title';
$check( is_array( $parse( $shot_task ) ), 'Screenshot task accepts a title.' );
unset( $shot_task['title'] ); $shot_task['text'] = 'Screenshot task text';
$check( is_array( $parse( $shot_task ) ), 'Screenshot task accepts non-blank text.' );
$bad = $optional; $bad['unknown_field'] = true;
$check( is_wp_error( $parse( $bad ) ), 'Unknown fields are refused beside optional fields.' );

$scratch = sys_get_temp_dir() . '/pandatask-capture-' . bin2hex( random_bytes( 8 ) );
mkdir( $scratch, 0700 ); mkdir( $scratch . '/wordpress', 0700 );
define( 'ABSPATH', $scratch . '/wordpress/' ); define( 'DB_NAME', 'synthetic_capture' ); define( 'ARRAY_A', 'ARRAY_A' );
$GLOBALS['wpdb'] = (object) array( 'prefix' => 'test_' );
$GLOBALS['capture_test_root'] = $scratch . '/private';
$storage = new NoteAssetStorage(); $staging = new CaptureStagingStore( $storage );
$generation = bin2hex( random_bytes( 24 ) ); $id = '0199a000-0000-7000-8000-000000000003';
$bytes = str_repeat( 'a', 1048576 ) . 'a synthetic final chunk';
$asset = array( 'asset_id' => $id, 'byte_length' => strlen( $bytes ), 'sha256' => hash( 'sha256', $bytes ) );
try {
	$check( array( 0, 1 ) === $staging->missing( $generation, $asset ), 'Empty staging reports exact missing indices.' );
	$check( $staging->put( $generation, $id, 0, substr( $bytes, 0, 1048576 ) ), 'First durable full chunk.' );
	$check( $staging->put( $generation, $id, 0, substr( $bytes, 0, 1048576 ) ), 'Identical duplicate succeeds.' );
	$check( ! $staging->put( $generation, $id, 0, str_repeat( 'b', 1048576 ) ), 'Changed duplicate conflicts without replacement.' );
	$check( array( 1 ) === $staging->missing( $generation, $asset ), 'Partial upload remains incomplete.' );
	$check( $staging->put( $generation, $id, 1, substr( $bytes, 1048576 ) ), 'Final immutable short chunk.' );
	$path = $staging->assemble( $generation, $asset );
	$check( hash_file( 'sha256', $path ) === $asset['sha256'], 'Assembly preserves every original byte.' );
	$check( $staging->assemble( $generation, $asset ) === $path, 'Assembly retry validates exact existing bytes.' );
	$check( 0600 === ( fileperms( $path ) & 0777 ) && 0700 === ( fileperms( dirname( $path ) ) & 0777 ), 'Private staging permissions.' );
	$outside = $scratch . '/outside'; file_put_contents( $outside, 'keep' );
	$root = $storage->staging_root();
	$evil = bin2hex( random_bytes( 24 ) ); symlink( $scratch, $root . '/' . $evil );
	$rejected = false;
	try { $staging->remove( $evil ); } catch ( RuntimeException $exception ) { $rejected = true; }
	$check( $rejected && 'keep' === file_get_contents( $outside ), 'Symlink cleanup never escapes private generation.' );
	unlink( $root . '/' . $evil );
	$staging->remove( $generation ); $check( ! file_exists( dirname( dirname( $path ) ) ), 'Only accepted generation removed.' );
} finally {
	$remove = static function ( string $path ) use ( &$remove ): void {
		if ( is_dir( $path ) && ! is_link( $path ) ) { foreach ( scandir( $path ) as $entry ) { if ( '.' !== $entry && '..' !== $entry ) { $remove( $path . '/' . $entry ); } } rmdir( $path ); } else { unlink( $path ); }
	};
	$remove( $scratch );
}
echo "capture-ingest: {$checks} checks passed\n";
