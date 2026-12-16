<?php
/** Synthetic domain and policy contract checks; no WordPress database. */

declare(strict_types=1);

final class WP_Error {
	public function __construct( public string $code, public string $message, public array $data = array() ) {}
	public function get_error_code(): string {
		return $this->code;
	}
}

function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error;
}

function __( string $value, string $domain = '' ): string {
	return $value;
}

function wp_json_encode( mixed $value, int $flags = 0 ): string|false {
	return json_encode( $value, $flags );
}

function wp_kses_allowed_html( string $context ): array {
	return array( 'p' => array(), 'img' => array( 'src' => true ), 'script' => array(), 'table' => array() );
}

function wp_kses( string $html, array $allowed ): string {
	$GLOBALS['notes_allowed_html'] = $allowed;
	return strip_tags( $html, '<p><table>' );
}

function wp_strip_all_tags( string $html, bool $remove_breaks = false ): string {
	return strip_tags( $html );
}

function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
}

function wp_parse_url( string $url ): array|false {
	return parse_url( $url );
}

function user_can( int $user_id, string $capability ): bool {
	return true;
}

function rest_url( string $path ): string {
	return 'https://example.test/wp-json/' . $path;
}

$wpdb = new class() {
	public string $prefix = 'test_';
};

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

use Pandatask\Application\Security\NoteAccessPolicy;
use Pandatask\Domain\Note\NoteInput;

$checks = 0;
$check = static function ( bool $condition, string $message ) use ( &$checks ): void {
	++$checks;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};

$base = array( 'capture_id' => 'stable-key-0001', 'content' => "Alpha <beta>\n\nGamma", 'sources' => array( array( 'kind' => 'web', 'namespace' => 'web', 'url' => 'https://example.test/article', 'title' => 'Source' ) ) );
$note = NoteInput::normalize( $base );
$check( is_array( $note ), 'Minimal source capture normalizes.' );
$check( 'private' === $note['scope'] && 'Alpha <beta> Gamma' === $note['content_text'], 'Plain content is escaped and searchable.' );
$check( 'Alpha <beta> Gamma' === $note['title'], 'Title falls back to body text.' );
$check( ! isset( $GLOBALS['notes_allowed_html']['img'] ) && ! isset( $GLOBALS['notes_allowed_html']['script'] ) && ! isset( $GLOBALS['notes_allowed_html']['iframe'] ), 'Embedded media and scripts are excluded from the allowed tags.' );

$zero = NoteInput::normalize( array( 'capture_id' => 'stable-key-0002', 'content' => '', 'title' => '0' ) );
$check( '0' === $zero['title'], 'The explicit title 0 is preserved.' );
$untitled = NoteInput::normalize( array( 'capture_id' => 'stable-key-0003', 'content' => '' ) );
$check( 'Untitled note' === $untitled['title'], 'Empty body has deterministic fallback.' );

$with_id = $note;
$with_id['sources'][0]['id'] = 981;
$check( NoteInput::digest( $note ) === NoteInput::digest( $with_id ), 'Generated source identity does not change capture digest.' );
$reordered = $note;
$reordered['sources'][0]['position'] = 99;
$check( NoteInput::digest( $note ) !== NoteInput::digest( $reordered ), 'Source order contributes to capture digest.' );
$with_timestamp = $note;
$with_timestamp['sources'][0]['captured_at'] = '2026-10-06T00:00:00Z';
$check( NoteInput::digest( $note ) !== NoteInput::digest( $with_timestamp ), 'An explicitly supplied source timestamp does change digest.' );

$bad_utf8 = NoteInput::normalize( array( 'capture_id' => 'stable-key-0004', 'content' => "\xFF" ) );
$check( is_wp_error( $bad_utf8 ) && 'pandatask_note_invalid' === $bad_utf8->get_error_code(), 'Invalid UTF-8 fails validation.' );
$bad_url = NoteInput::normalize( array( 'capture_id' => 'stable-key-0005', 'sources' => array( array( 'url' => 'https://name:secret@example.test/' ) ) ) );
$check( is_wp_error( $bad_url ), 'URLs with credentials are rejected.' );
$too_many = NoteInput::normalize( array( 'capture_id' => 'stable-key-0006', 'sources' => array_fill( 0, 21, array( 'external_id' => 'id' ) ) ) );
$check( is_wp_error( $too_many ), 'Source count is bounded.' );
$new_source_id = NoteInput::normalize( array( 'capture_id' => 'stable-key-0007', 'sources' => array( array( 'id' => 5, 'external_id' => 'x' ) ) ) );
$check( is_wp_error( $new_source_id ), 'Capture cannot reuse a source ID.' );
$refs = NoteInput::references( array( array( 'target_type' => 'task', 'target_id' => 3 ), array( 'target_type' => 'task', 'target_id' => 3 ) ) );
$check( 1 === count( $refs ), 'Initial references use a deterministic set.' );

$policy = new NoteAccessPolicy();
$private = array( 'scope' => 'private', 'owner_user_id' => 7, 'board_name' => 'user_7' );
$check( $policy->can_read_note( $private, 7 ) && $policy->can_write_note( $private, 7 ), 'Owner can read and write a private note.' );
$check( ! $policy->can_read_note( $private, 8 ) && ! $policy->can_write_note( $private, 8 ), 'Even an admin cannot cross private ownership.' );
$check( ! $policy->can_create( 'board', 'user_7', 7 ), 'Personal board names cannot become board notes.' );
$check( ! NoteInput::positive_id( '9223372036854775808' ) && ! NoteInput::positive_id( 9007199254740992 ), 'IDs outside safe JSON integer range are rejected.' );

$locator_a = NoteInput::sources( array( array( 'external_id' => 'locator', 'locator' => (object) array( 'z' => 1, 'a' => (object) array( 'b' => 2, 'a' => new stdClass() ), 'list' => array() ) ) ) );
$locator_b = NoteInput::sources( array( array( 'external_id' => 'locator', 'locator' => (object) array( 'list' => array(), 'a' => (object) array( 'a' => new stdClass(), 'b' => 2 ), 'z' => 1 ) ) ) );
$check( $locator_a[0]['locator_json'] === $locator_b[0]['locator_json'], 'Reordered locator object keys preserve capture digest.' );
$check( str_contains( $locator_a[0]['locator_json'], '"a":{}' ) && str_contains( $locator_a[0]['locator_json'], '"list":[]' ), 'Locator retains empty objects and lists distinctly.' );

echo "notes-domain: {$checks} checks passed\n";
