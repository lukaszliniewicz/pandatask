<?php
/**
 * Synthetic source privacy projection and canonical publication behavior.
 * No WordPress database, UI, real captures or external services are used.
 *
 * @package Pandatask
 */

declare(strict_types=1);

namespace {
	final class WP_Error {
		public function __construct( public string $code, public string $message = '', public array $data = array() ) {}
	}
	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
	function __( string $text, string $domain = '' ): string { return $text; }
	function wp_json_encode( mixed $value, int $flags = 0 ): string|false { return json_encode( $value, $flags ); }

	final class DesktopPrivacyHarness {
		public static array $notes = array();
		public static array $sources = array();
		public static array $bundles = array();
		public static int $transactions = 0;
		public static int $commits = 0;
		public static int $graph_locks = 0;
		public static function source_note(): array {
			return array( 'id' => 3, 'scope' => 'private', 'owner_user_id' => 7, 'created_by' => 7, 'version' => 4, 'title' => 'Original Note title', 'content' => '<p>Quoted body /synthetic/private/file.txt remains written by its author. 🐼</p>', 'content_text' => 'Quoted body /synthetic/private/file.txt remains written by its author. 🐼', 'instructions' => 'Private instructions.' );
		}
	}
}
namespace Pandatask\Infrastructure\Persistence {
	final class DatabaseContext {
		public static function beginTransaction(): bool { ++\DesktopPrivacyHarness::$transactions; return true; }
		public static function commit(): bool { ++\DesktopPrivacyHarness::$commits; return true; }
		public static function rollback(): bool { return true; }
	}
	final class NoteRepository {
		public function find_note( int $id ): ?array { return \DesktopPrivacyHarness::$notes[ $id ] ?? null; }
		public function lock_note( int $id ): ?array { return $this->find_note( $id ); }
		public function find_capture( int $actor, string $capture ): ?array {
			foreach ( \DesktopPrivacyHarness::$notes as $note ) {
				if ( ( $note['created_by'] ?? null ) === $actor && ( $note['capture_id'] ?? null ) === $capture ) { return $note; }
			}
			return null;
		}
		public function sources( int $id ): array { return \DesktopPrivacyHarness::$sources[ $id ] ?? array(); }
		public function create_bundle( array $note, array $sources, array $references, int $actor, string $origin, string $event, array $assets = array() ): int {
			$id = 10 + count( \DesktopPrivacyHarness::$bundles );
			$note += array( 'id' => $id, 'version' => 1, 'created_by' => $actor );
			\DesktopPrivacyHarness::$notes[ $id ] = $note;
			\DesktopPrivacyHarness::$sources[ $id ] = $sources;
			\DesktopPrivacyHarness::$bundles[] = array( 'note' => $note, 'sources' => $sources, 'references' => $references, 'origin' => $origin, 'event' => $event, 'assets' => $assets );
			return $id;
		}
		public static function query_failed(): bool { return false; }
		public static function storage_error(): \WP_Error { return new \WP_Error( 'synthetic_storage_failure' ); }
	}
	final class NoteAssetRepository {
		public function list_for_note( int $note_id ): array { return array(); }
	}
}
namespace Pandatask\Application\Security {
	final class NoteAccessPolicy {
		public function can_read_note( array $note, int $actor ): bool { return 7 === $actor && ( 'board' === $note['scope'] || 7 === $note['owner_user_id'] ); }
		public function can_write_note( array $note, int $actor ): bool { return $this->can_read_note( $note, $actor ); }
		public function can_create( string $scope, string $board, int $actor ): bool { return 'board' === $scope && 'group_1' === $board && 7 === $actor; }
		public function category_valid( ?int $id, string $board ): bool { return null === $id && 'group_1' === $board; }
		public static function auth_error( int $actor ): \WP_Error { return new \WP_Error( 'rest_forbidden' ); }
		public static function not_found(): \WP_Error { return new \WP_Error( 'not_found' ); }
	}
}
namespace Pandatask\Application\Note {
	final class NoteReader {
		public function get_note( int $id, int $actor ): array { return array( 'note' => \DesktopPrivacyHarness::$notes[ $id ] ); }
	}
	final class NoteWriter {
		public function with_graph_locks( callable $callback ): array|\WP_Error { ++\DesktopPrivacyHarness::$graph_locks; return $callback(); }
	}
}
namespace {
	require dirname( __DIR__ ) . '/src/Domain/Note/NoteInput.php';
	require dirname( __DIR__ ) . '/src/Domain/Capture/DesktopSourcePrivacy.php';
	require dirname( __DIR__ ) . '/src/Application/Note/NotePublisher.php';

	use Pandatask\Application\Note\NotePublisher;
	use Pandatask\Domain\Capture\DesktopSourcePrivacy;

	$checks = 0;
	$check = static function ( bool $condition, string $message ) use ( &$checks ): void {
		++$checks;
		if ( ! $condition ) { throw new \RuntimeException( $message ); }
	};
	$observation = array(
		'version' => 1, 'method' => 'accessibility', 'observed_at_ms' => 1792108800456,
		'producer' => 'pandatask-capture', 'producer_version' => '0.1.0',
		'application' => 'Synthetic Reader', 'window' => 'Synthetic private window',
		'document_title' => 'Synthetic confidential document',
		'document_uri' => 'file:///synthetic/private/file.txt', 'file_locator' => '/synthetic/private/file.txt',
		'future_device_fingerprint' => array( 'hostname' => 'synthetic-machine', 'directory' => '/synthetic/private/future' ),
	);
	$locator = array( 'created_at_ms' => 1792108800123, 'client_name' => 'Synthetic laptop', 'observation' => $observation, 'excerpt_truncated' => true, 'future_location' => '/synthetic/private/future' );
	$source = array(
		'id' => 12, 'kind' => 'manual', 'namespace' => 'pandatask-capture:v1', 'url' => '',
		'external_id' => '0199a000-0000-7000-8000-000000000001', 'title' => 'Synthetic confidential document',
		'excerpt' => 'Exact author quotation includes /synthetic/private/file.txt and Zażółć 🐼.',
		'source_version' => '', 'captured_at' => '2026-10-16 00:00:00',
		'locator_json' => wp_json_encode( $locator, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), 'position' => 0,
	);
	$original = $source;
	$projected = DesktopSourcePrivacy::project( $source, false );
	$safe_locator = json_decode( $projected['locator_json'], true );
	$check( $source === $original, 'Projection does not mutate its input.' );
	$check( '' === $projected['title'], 'Default reserved source title is removed.' );
	foreach ( array( 'application', 'window', 'document_title', 'document_uri', 'file_locator' ) as $field ) {
		$check( array_key_exists( $field, $safe_locator['observation'] ) && null === $safe_locator['observation'][ $field ], 'Default context field removed: ' . $field );
	}
	foreach ( array( 'version', 'method', 'observed_at_ms', 'producer', 'producer_version' ) as $field ) {
		$check( $observation[ $field ] === $safe_locator['observation'][ $field ], 'Allowed observation field preserved: ' . $field );
	}
	foreach ( array( 'external_id', 'excerpt', 'captured_at', 'namespace', 'kind' ) as $field ) {
		$check( $source[ $field ] === $projected[ $field ], 'Source identity and author quotation preserved: ' . $field );
	}
	$check( 1792108800123 === $safe_locator['created_at_ms'] && true === $safe_locator['excerpt_truncated'], 'Exact capture milliseconds and excerpt flag retained.' );
	$check( false === $safe_locator['device_context_shared'], 'Default sharing choice is explicit in projected locator.' );
	$check( ! array_key_exists( 'client_name', $safe_locator ) && ! array_key_exists( 'future_location', $safe_locator ) && ! array_key_exists( 'future_device_fingerprint', $safe_locator['observation'] ), 'Computer name and unknown future device fields omitted by default.' );
	$check( $source === DesktopSourcePrivacy::project( $source, true ), 'Explicit true preserves all original intended and future context byte-for-byte.' );
	$ordinary = $source; $ordinary['namespace'] = 'manual';
	$check( $ordinary === DesktopSourcePrivacy::project( $ordinary, false ), 'Ordinary source is unchanged by default.' );
	$check( $ordinary === DesktopSourcePrivacy::project( $ordinary, true ), 'Ordinary source is unchanged with explicit sharing.' );
	$similar = $source; $similar['namespace'] = 'pandatask-capture:v2';
	$check( $similar === DesktopSourcePrivacy::project( $similar, false ), 'Reserved namespace comparison is exact.' );
	$unobserved = $source; $unobserved['locator_json'] = wp_json_encode( array( 'created_at_ms' => 1792108800123, 'observation' => null, 'excerpt_truncated' => false ) );
	$unobserved_projection = json_decode( DesktopSourcePrivacy::project( $unobserved, false )['locator_json'], true );
	$check( 1792108800123 === $unobserved_projection['created_at_ms'] && false === $unobserved_projection['excerpt_truncated'] && null === $unobserved_projection['observation']['application'], 'Text-only capture without observation projects safely.' );

	DesktopPrivacyHarness::$notes[3] = DesktopPrivacyHarness::source_note();
	DesktopPrivacyHarness::$sources[3] = array( $source, $ordinary );
	$publisher = new NotePublisher(
		new \Pandatask\Infrastructure\Persistence\NoteRepository(),
		new \Pandatask\Application\Security\NoteAccessPolicy(),
		new \Pandatask\Application\Note\NoteReader(),
		new \Pandatask\Application\Note\NoteWriter()
	);
	$request = array( 'expected_version' => 4, 'capture_id' => 'desktop-private-default', 'board_name' => 'group_1' );
	$old_digest_input = array(
		'source_id' => 3, 'source_version' => 4, 'board_name' => 'group_1', 'category_id' => null,
		'options' => array( 'include_sources' => true, 'include_assets' => true, 'include_references' => false, 'include_instructions' => false ),
		'origin' => 'user',
	);
	$old_digest = hash( 'sha256', wp_json_encode( $old_digest_input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	$result = $publisher->publish( 3, $request, 7 );
	$check( is_array( $result ) && false === $result['replayed'], 'Real publisher accepts omitted context flag.' );
	$default_bundle = DesktopPrivacyHarness::$bundles[0];
	$check( $old_digest === $default_bundle['note']['capture_hash'], 'Omitted false option retains pre-option publication digest.' );
	$check( '' === $default_bundle['sources'][0]['title'] && $projected['locator_json'] === $default_bundle['sources'][0]['locator_json'], 'Publisher forwards default false to reserved-source projection.' );
	$check( $ordinary['title'] === $default_bundle['sources'][1]['title'] && $ordinary['locator_json'] === $default_bundle['sources'][1]['locator_json'], 'Publisher preserves ordinary source context.' );
	$check( $source['excerpt'] === $default_bundle['sources'][0]['excerpt'] && $source['external_id'] === $default_bundle['sources'][0]['external_id'], 'Publication keeps source quotation and capture identity.' );
	$check( DesktopPrivacyHarness::source_note()['content'] === $default_bundle['note']['content'] && DesktopPrivacyHarness::source_note()['content_text'] === $default_bundle['note']['content_text'], 'Default publication preserves full body and visible text even when they quote device paths.' );
	$check( $original === DesktopPrivacyHarness::$sources[3][0], 'Publication leaves private source context intact.' );

	$false_request = $request; $false_request['capture_id'] = 'desktop-private-explicit-false'; $false_request['include_device_context'] = false;
	$result = $publisher->publish( 3, $false_request, 7 );
	$check( is_array( $result ) && $old_digest === DesktopPrivacyHarness::$bundles[1]['note']['capture_hash'], 'Explicit false shares the legacy digest.' );
	$check( $projected['locator_json'] === DesktopPrivacyHarness::$bundles[1]['sources'][0]['locator_json'], 'Publisher forwards explicit false.' );

	$true_request = $request; $true_request['capture_id'] = 'desktop-private-explicit-true'; $true_request['include_device_context'] = true;
	$result = $publisher->publish( 3, $true_request, 7 );
	$true_bundle = DesktopPrivacyHarness::$bundles[2];
	$check( is_array( $result ) && $source['locator_json'] === $true_bundle['sources'][0]['locator_json'] && $source['title'] === $true_bundle['sources'][0]['title'], 'Publisher forwards exact true and preserves explicit context.' );
	$check( $old_digest !== $true_bundle['note']['capture_hash'], 'True sharing choice changes immutable publication digest.' );
	$replay = $publisher->publish( 3, $true_request, 7 );
	$check( is_array( $replay ) && true === $replay['replayed'] && 3 === count( DesktopPrivacyHarness::$bundles ), 'Explicit true replays without creating another snapshot.' );
	$changed = $true_request; $changed['include_device_context'] = false;
	$conflict = $publisher->publish( 3, $changed, 7 );
	$check( is_wp_error( $conflict ) && 409 === $conflict->data['status'], 'Changing sharing choice cannot reuse accepted publication identity.' );

	// Seed a receipt using exactly the pre-option digest, rather than trusting a newly computed receipt.
	$legacy_request = $request; $legacy_request['capture_id'] = 'desktop-private-legacy-receipt';
	DesktopPrivacyHarness::$notes[99] = array_merge( $default_bundle['note'], array( 'id' => 99, 'capture_id' => $legacy_request['capture_id'], 'capture_hash' => $old_digest ) );
	$legacy_replay = $publisher->publish( 3, $legacy_request, 7 );
	$check( is_array( $legacy_replay ) && true === $legacy_replay['replayed'] && 99 === $legacy_replay['note']['id'] && 3 === count( DesktopPrivacyHarness::$bundles ), 'Existing pre-option digest receipt replays with new default.' );
	$legacy_request['include_device_context'] = false;
	$check( true === $publisher->publish( 3, $legacy_request, 7 )['replayed'], 'Explicit false also replays the legacy receipt.' );
	foreach ( array( 1, 'true', 'false', array(), new \stdClass() ) as $invalid ) {
		$bad = $request; $bad['include_device_context'] = $invalid;
		$error = $publisher->publish( 3, $bad, 7 );
		$check( is_wp_error( $error ) && 'pandatask_note_invalid' === $error->code, 'Only a boolean can opt into device context.' );
	}
	$check( 3 === DesktopPrivacyHarness::$transactions && 3 === DesktopPrivacyHarness::$commits && 3 === DesktopPrivacyHarness::$graph_locks, 'Only new accepted snapshots enter canonical publication transactions.' );
	echo "desktop-source-privacy: {$checks} checks passed\n";
}
