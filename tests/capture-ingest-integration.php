<?php
/**
 * Desktop capture acceptance in the disposable WordPress/MySQL fixture.
 * Run only through the guarded native integration harness; never on a live site.
 * This uses real REST dispatch, authorization, SQL transactions and protected files.
 *
 * @package Pandatask
 */

use Pandatask\Application\Capture\CaptureIngestService;
use Pandatask\Application\Note\NoteLifecycleService;
use Pandatask\Application\Note\NoteWriter;
use Pandatask\Domain\Capture\CaptureManifest;
use Pandatask\Http\Rest\V1\CaptureRouteRegistrar;
use Pandatask\Infrastructure\Media\NoteAssetStorage;
use Pandatask\Infrastructure\Persistence\CaptureIngestRepository;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\NoteLifecycleRepository;
use Pandatask\Infrastructure\Persistence\NoteRepository;
use Pandatask\Infrastructure\Setup\CaptureIngestSchema;

global $wpdb;
if ( '1' !== getenv( 'PANDATASK_SYNTHETIC_NATIVE_MCP_TEST' ) || 'local' !== wp_get_environment_type() || 'pandatask_test' !== DB_NAME ) {
	throw new RuntimeException( 'Refusing capture tests outside the disposable fixture.' );
}
$checks = 0;
$check = static function ( bool $value, string $message ) use ( &$checks ): void {
	++$checks;
	if ( ! $value ) { throw new RuntimeException( $message ); }
};
$owner = get_user_by( 'login', 'pandatask_test_owner' );
$other = get_user_by( 'login', 'pandatask_test_other' );
$check( $owner instanceof WP_User && $other instanceof WP_User, 'Synthetic fixture actors exist.' );
$actor = (int) $owner->ID; $other_actor = (int) $other->ID;
$prefix = DatabaseContext::getDbPrefix();
$ledger = new CaptureIngestRepository(); $service = new CaptureIngestService(); $notes = new NoteRepository();
$storage = new NoteAssetStorage();
$identities = array(); $note_ids = array(); $published_keys = array();
$encode = static fn( array $m ): string => wp_json_encode( $m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$manifest = static function ( string $kind = 'text', string $text = 'A synthetic capture. Zażółć 🐼', array $assets = array() ) use ( &$identities ): array {
	$id = wp_generate_uuid4(); $identities[] = $id;
	return array( 'protocol_version' => 1, 'capture_id' => $id, 'kind' => $kind, 'created_at_ms' => 1792108800123, 'text' => $text, 'observation' => null, 'parent_capture_id' => null, 'parent_note_version' => null, 'assets' => $assets );
};
$rest = static function ( int $user, string $method, string $path, string $raw = '', array $headers = array() ) use ( $check ): array {
	wp_set_current_user( $user );
	$request = new WP_REST_Request( $method, '/pandatask/v1' . $path );
	$request->set_header( 'Content-Type', 'application/json' );
	foreach ( $headers as $key => $value ) { $request->set_header( $key, $value ); }
	$request->set_body( $raw );
	$response = rest_do_request( $request );
	// rest_do_request dispatches internally; model the HTTP server post-dispatch header filter explicitly.
	$response = apply_filters( 'rest_post_dispatch', $response, rest_get_server(), $request );
	$check( str_contains( strtolower( $response->get_headers()['Cache-Control'] ?? '' ), 'no-store' ), 'Every capture response is no-store.' );
	return array( $response->get_status(), $response->get_data() );
};
$submit = static function ( array $m, int $user = 0 ) use ( $rest, $encode, $actor ): array {
	$raw = $encode( $m );
	return $rest( $user ?: $actor, 'POST', '/captures', $raw, array( 'X-Pandatask-Capture-SHA256' => hash( 'sha256', $raw ) ) );
};
$state = static function ( string $id ) use ( $ledger, $actor ): array { return $ledger->find( $actor, $id ); };
$upload = static function ( array $m, string $bytes ) use ( $rest, $actor, $check ): void {
	$a = $m['assets'][0]; $count = (int) ceil( strlen( $bytes ) / CaptureManifest::CHUNK_BYTES );
	for ( $i = 0; $i < $count; ++$i ) {
		$chunk = substr( $bytes, $i * CaptureManifest::CHUNK_BYTES, CaptureManifest::CHUNK_BYTES );
		[$status] = $rest( $actor, 'PUT', '/captures/' . $m['capture_id'] . '/assets/' . $a['asset_id'] . '/chunks/' . $i, $chunk, array( 'Content-Type' => 'application/octet-stream', 'X-Pandatask-Chunk-SHA256' => hash( 'sha256', $chunk ) ) );
		$check( 200 === $status, 'Original chunk accepted.' );
	}
};
$descriptor = static function ( string $kind, string $bytes ): array {
	return array( 'asset_id' => wp_generate_uuid4(), 'kind' => $kind, 'mime_type' => 'audio' === $kind ? 'audio/wav' : 'image/png', 'filename' => 'audio' === $kind ? 'synthetic.wav' : 'synthetic.png', 'byte_length' => strlen( $bytes ), 'sha256' => hash( 'sha256', $bytes ), 'width' => 'audio' === $kind ? null : 1, 'height' => 'audio' === $kind ? null : 1, 'duration_ms' => 'audio' === $kind ? 1000 : null, 'sample_rate' => 'audio' === $kind ? 8000 : null, 'channels' => 'audio' === $kind ? 1 : null );
};
$original_suppress = $wpdb->suppress_errors( true );
$fail_revision = null;
try {
	$check( CaptureIngestSchema::verify_schema(), 'Capture ledger schema verified.' );
	$routes = rest_get_server()->get_routes();
	if ( ! isset( $routes['/pandatask/v1/capture-capabilities'] ) ) { ( new CaptureRouteRegistrar() )->register(); }
	[$status] = $rest( 0, 'GET', '/capture-capabilities' ); $check( in_array( $status, array( 401, 403 ), true ), 'Anonymous capabilities refused.' );
	[$status, $caps] = $rest( $actor, 'GET', '/capture-capabilities' ); $check( 200 === $status && $actor === $caps['actor_user_id'] && 1048576 === $caps['chunk_bytes'], 'Capabilities bind actual authenticated actor.' );
	$check( 1 === $caps['protocol_version'] && 1 === $caps['observation_version'] && 131072 === $caps['max_manifest_bytes'] && true === $caps['source_excerpts'] && true === $caps['primary_context'] && 393216 === $caps['max_quoted_manifest_bytes'], 'Additive source capabilities retain old protocol and size advertisement.' );
	foreach ( array( 'accessibility', 'primary' ) as $method ) {
		$quoted = $manifest( 'selection', str_repeat( 'b', 65536 ) );
		$quoted['observation'] = array( 'version' => 1, 'method' => $method, 'observed_at_ms' => 1792108800123, 'producer' => 'pandatask-capture', 'producer_version' => '0.1.9', 'application' => 'Synthetic Reader', 'window' => null, 'document_title' => 'Synthetic title', 'document_uri' => 'https://example.test/synthetic', 'file_locator' => null, 'excerpt' => str_repeat( 'q', 65536 ) );
		$check( strlen( $encode( $quoted ) ) > 131072, 'Quote fixture exceeds legacy manifest cap.' );
		[$status, $quote_receipt] = $submit( $quoted );
		$check( 200 === $status && 'committed' === $quote_receipt['state'], 'Quote-aware selection accepted.' );
		$quoted_id = $quote_receipt['note_id']; $note_ids[] = $quoted_id;
		$quote_sources = $notes->sources( $quoted_id );
		$quote_locator = json_decode( $quote_sources[0]['locator_json'], true );
		$check( $quoted['text'] === $notes->find_note( $quoted_id )['content_text'] && str_repeat( 'q', 50000 ) === $quote_sources[0]['excerpt'], 'Editable Note body and original source passage remain independent.' );
		$check( ! isset( $quote_locator['observation']['excerpt'] ) && strlen( $quote_sources[0]['locator_json'] ) < 16384 && $quote_locator['excerpt_truncated'] && $method === $quote_locator['observation']['method'], 'Stored locator keeps bounded metadata without duplicating quote.' );
		wp_set_current_user( $actor );
		$edit = ( new NoteWriter() )->update_note( $quoted_id, array( 'expected_version' => 1, 'content' => 'Later freeform edited body.' ), $actor );
		$check( ! is_wp_error( $edit ) && $quote_sources === $notes->sources( $quoted_id ), 'Later Note edit preserves original capture evidence.' );
		[$status, $quote_replay] = $submit( $quoted );
		$check( 200 === $status && $quote_replay['replayed'] && 1 === $quote_replay['note_version'] && 'Later freeform edited body.' === $notes->find_note( $quoted_id )['content_text'], 'Frozen quote replay retains original receipt without replacing edited body.' );
		$changed_quote = $quoted; $changed_quote['observation']['excerpt'] = 'Different captured passage';
		[$status] = $submit( $changed_quote );
		$check( 409 === $status && $quote_sources === $notes->sources( $quoted_id ), 'Changed quote conflicts with immutable capture and retains original evidence.' );
	}
	$m = $manifest(); [$status, $accepted] = $submit( $m );
	$check( 200 === $status && 'committed' === $accepted['state'] && 1 === $accepted['note_version'], 'Text accepted immediately.' );
	$id = $accepted['note_id']; $note_ids[] = $id;
	$n = $notes->find_note( $id ); $check( str_contains( $n['content'], 'Zażółć 🐼' ) && 'private' === $n['scope'] && $actor === (int) $n['owner_user_id'], 'Unicode full body and fixed private ownership.' );
	$sources = $notes->sources( $id ); $source_locator = json_decode( $sources[0]['locator_json'], true );
	$check( 'pandatask-capture:v1' === $sources[0]['namespace'] && 1792108800123 === $source_locator['created_at_ms'] && '2026-10-16 00:00:00' === $sources[0]['captured_at'], 'Typed manual source stores exact timestamp and original identity.' );
	[$status] = $rest( $other_actor, 'GET', '/captures/' . $m['capture_id'] ); $check( 404 === $status, 'Other actor cannot discover receipt.' );
	[$status, $replayed] = $submit( $m ); $check( 200 === $status && $replayed['replayed'] && $id === $replayed['note_id'] && 1 === $replayed['note_version'], 'Lost response replays exact original receipt.' );
	$raw = $encode( $m ) . ' '; [$status] = $rest( $actor, 'POST', '/captures', $raw, array( 'X-Pandatask-Capture-SHA256' => hash( 'sha256', $raw ) ) ); $check( 409 === $status, 'Changed raw representation conflicts.' );
	$bad = $manifest(); $bad['owner_user_id'] = $other_actor; [$status] = $submit( $bad ); $check( 400 === $status && null === $ledger->find( $actor, $bad['capture_id'] ), 'Unknown field rejected before reservation.' );
	$raw = $encode( $manifest() ); [$status] = $rest( $actor, 'POST', '/captures', $raw, array( 'X-Pandatask-Capture-SHA256' => str_repeat( '0', 64 ) ) ); $check( 400 === $status, 'Raw request digest verified.' );
	$large = $manifest( 'text', str_repeat( '<', 65536 ) ); [$status, $large_receipt] = $submit( $large ); $check( 200 === $status, 'Full allowed escaped body accepted.' ); $note_ids[] = $large_receipt['note_id'];
	$check( str_repeat( '<', 65536 ) === $notes->find_note( $large_receipt['note_id'] )['content_text'], 'No text truncation.' );
	$large_sources = $notes->sources( $large_receipt['note_id'] ); $check( 50000 === strlen( $large_sources[0]['excerpt'] ) && json_decode( $large_sources[0]['locator_json'] )->excerpt_truncated, 'Independent bounded excerpt.' );

	$annotation = $manifest( 'annotation', 'An appended synthetic comment.' ); $annotation['parent_capture_id'] = $m['capture_id']; $annotation['parent_note_version'] = 1;
	[$status, $annotation_receipt] = $submit( $annotation ); $check( 200 === $status && $id === $annotation_receipt['note_id'] && 2 === $annotation_receipt['note_version'], 'Annotation changes same Note once.' );
	$check( str_contains( $notes->find_note( $id )['content'], $m['text'] ) && str_contains( $notes->find_note( $id )['content'], $annotation['text'] ), 'Annotation appends without losing prior content.' );
	wp_set_current_user( $actor ); $edit = ( new NoteWriter() )->update_note( $id, array( 'expected_version' => 2, 'content' => 'A later explicit edit.' ), $actor ); $check( ! is_wp_error( $edit ), 'Intervening Note edit accepted.' );
	[$status, $again] = $submit( $annotation ); $check( 200 === $status && 2 === $again['note_version'] && $id === $again['note_id'], 'Accepted annotation retains original receipt after later edit.' );
	$conflict = $manifest( 'annotation', 'Must not overwrite.' ); $conflict['parent_capture_id'] = $m['capture_id']; $conflict['parent_note_version'] = 2; [$status] = $submit( $conflict ); $check( 409 === $status && 'A later explicit edit.' === $notes->find_note( $id )['content_text'], 'Annotation CAS preserves intervening edits.' );
	$missing = $manifest( 'annotation', 'Deferred parent.' ); $missing['parent_capture_id'] = wp_generate_uuid4(); $missing['parent_note_version'] = 1; [$status] = $submit( $missing ); $check( 409 === $status, 'Missing parent cannot create another Note.' );

	// Generated synthetic originals only; these are not user media.
	$png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aWQ0AAAAASUVORK5CYII=', true );
	$pcm = str_repeat( "\0\0", 8000 ); $wav = 'RIFF' . pack( 'V', 36 + strlen( $pcm ) ) . 'WAVEfmt ' . pack( 'VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16 ) . 'data' . pack( 'V', strlen( $pcm ) ) . $pcm;
	foreach ( array( 'screenshot' => $png, 'audio' => $wav ) as $kind => $bytes ) {
		$media = $manifest( $kind, '', array( $descriptor( $kind, $bytes ) ) ); [$status, $pending] = $submit( $media );
		$check( 200 === $status && 'uploading' === $pending['state'] && null === $pending['note_id'] && array( 0 ) === $pending['missing_chunks'][0]['indices'], 'Media remains staged with exact missing indices.' );
		$check( null === $notes->find_capture( $actor, 'desktop:' . $media['capture_id'] ), 'Incomplete media absent from canonical Notes.' );
		[$status] = $rest( $other_actor, 'POST', '/captures/' . $media['capture_id'] . '/commit', '{}' ); $check( 404 === $status, 'Other actor commit refused.' );
		[$status] = $rest( $actor, 'POST', '/captures/' . $media['capture_id'] . '/commit', '{}' ); $check( 409 === $status, 'Incomplete commit rejected.' );
		$upload( $media, $bytes ); $upload( $media, $bytes );
		$changed = $bytes; $changed[0] = 'X'; [$status] = $rest( $actor, 'PUT', '/captures/' . $media['capture_id'] . '/assets/' . $media['assets'][0]['asset_id'] . '/chunks/0', $changed, array( 'Content-Type' => 'application/octet-stream', 'X-Pandatask-Chunk-SHA256' => hash( 'sha256', $changed ) ) ); $check( 409 === $status, 'Changed accepted chunk conflicts.' );
		if ( 'screenshot' === $kind ) {
			$bad_storage = static fn(): string => rtrim( ABSPATH, '/' );
			add_filter( 'pandatask_protected_media_dir', $bad_storage, 999 );
			[$status] = $rest( $actor, 'POST', '/captures/' . $media['capture_id'] . '/commit', '{}' );
			remove_filter( 'pandatask_protected_media_dir', $bad_storage, 999 );
			$check( 500 === $status && null === $notes->find_capture( $actor, 'desktop:' . $media['capture_id'] ), 'Storage refusal leaves staged originals and no partial Note.' );
		}
		if ( 'audio' === $kind ) {
			$fail_once = true;
			$fail_revision = static function ( string $sql ) use ( &$fail_once, $prefix ): string {
				if ( $fail_once && str_contains( $sql, 'INSERT INTO `' . $prefix . 'note_revisions`' ) ) { $fail_once = false; return 'INSERT INTO pandatask_deliberately_missing_fixture_table VALUES (1)'; }
				return $sql;
			};
			add_filter( 'query', $fail_revision );
			[$status] = $rest( $actor, 'POST', '/captures/' . $media['capture_id'] . '/commit', '{}' );
			remove_filter( 'query', $fail_revision ); $fail_revision = null;
			$check( 500 === $status && null === $notes->find_capture( $actor, 'desktop:' . $media['capture_id'] ), 'Revision SQL failure rolls back entire canonical Note.' );
			$failed = $state( $media['capture_id'] ); $journal = json_decode( $failed['journal_json'], true ); $reserved = array_values( $journal )[0]; $published_keys[] = $reserved;
			$check( 'uploading' === $failed['state'] && 1 === count( $journal ) && ( new NoteLifecycleRepository() )->asset_count( $reserved ) > 0, 'Failed transaction retains durable journal reservation.' );
		}
		[$status, $committed] = $rest( $actor, 'POST', '/captures/' . $media['capture_id'] . '/commit', '{}' );
		$check( 200 === $status && 'committed' === $committed['state'], 'Media commit/retry accepted.' ); $note_ids[] = $committed['note_id'];
		$assets = ( new \Pandatask\Infrastructure\Persistence\NoteAssetRepository() )->list_for_note( $committed['note_id'] ); $published_keys[] = $assets[0]['storage_key'];
		$check( 1 === count( $assets ) && hash( 'sha256', $bytes ) === hash( 'sha256', $storage->read( $assets[0]['storage_key'] ) ), 'Published protected original exact byte roundtrip.' );
		$revision = $notes->revision( $committed['note_id'], 1 ); $check( 1 === count( json_decode( $revision['snapshot_json'], true )['assets'] ), 'Initial revision atomically includes media asset.' );
		[$status, $same] = $rest( $actor, 'POST', '/captures/' . $media['capture_id'] . '/commit', '{}' ); $check( 200 === $status && $same['replayed'] && $same['note_id'] === $committed['note_id'] && 1 === $same['note_version'], 'Lost commit response replay never duplicates media Note.' );
		$clean = $state( $media['capture_id'] ); $check( null === $clean['manifest_json'] && '{}' === $clean['journal_json'], 'Committed manifest removed after safe staging cleanup.' );
	}

	// Expire prior unresolved annotations, then measure actor-wide reservation caps.
	foreach ( array( $conflict, $missing ) as $pending_m ) { $wpdb->update( $prefix . 'capture_ingest', array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 604801 ) ), array( 'actor_user_id' => $actor, 'capture_id' => $pending_m['capture_id'] ) ); }
	$cursor = 0; do { $maintenance = $service->maintenance( $cursor, 100 ); $check( ! is_wp_error( $maintenance ), 'Bounded expiry maintenance succeeds.' ); $cursor = $maintenance['next_cursor']; } while ( ! $maintenance['done'] );
	$pending_ids = array();
	for ( $i = 0; $i < 10; ++$i ) { $q = $manifest( 'screenshot', '', array( $descriptor( 'screenshot', $png ) ) ); [$status] = $submit( $q ); $check( 200 === $status, 'Pending quota admits up to ten.' ); $pending_ids[] = $q['capture_id']; }
	$q = $manifest( 'screenshot', '', array( $descriptor( 'screenshot', $png ) ) ); [$status] = $submit( $q ); $check( 429 === $status, 'Eleventh incomplete capture refused.' );
	$expire_id = $pending_ids[0]; $before = $state( $expire_id );
	$wpdb->update( $prefix . 'capture_ingest', array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 604801 ) ), array( 'id' => $before['id'] ) );
	[$status, $expired] = $rest( $actor, 'GET', '/captures/' . $expire_id ); $check( 200 === $status && 'expired' === $expired['state'] && null === $state( $expire_id )['manifest_json'], 'Inactive generation expires without losing permanent identity.' );
	$raw = $before['manifest_json']; [$status, $restart] = $rest( $actor, 'POST', '/captures', $raw, array( 'X-Pandatask-Capture-SHA256' => $before['request_digest'] ) ); $check( 200 === $status && 'uploading' === $restart['state'] && $before['generation'] !== $state( $expire_id )['generation'], 'Exact expired replay reserves a fresh opaque generation.' );
	$raw .= ' '; [$status] = $rest( $actor, 'POST', '/captures', $raw, array( 'X-Pandatask-Capture-SHA256' => hash( 'sha256', $raw ) ) ); $check( 409 === $status, 'Expired identity retains original exact digest.' );

	foreach ( $pending_ids as $pending_id ) { $wpdb->update( $prefix . 'capture_ingest', array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 604801 ) ), array( 'actor_user_id' => $actor, 'capture_id' => $pending_id ) ); }
	$cursor = 0; do { $maintenance = $service->maintenance( $cursor, 100 ); $check( ! is_wp_error( $maintenance ), 'Expire count-quota reservations.' ); $cursor = $maintenance['next_cursor']; } while ( ! $maintenance['done'] );
	$big_pending = array();
	for ( $i = 0; $i < 5; ++$i ) {
		$a = $descriptor( 'audio', $wav ); $a['byte_length'] = 125829120;
		$q = $manifest( 'audio', '', array( $a ) ); [$status] = $submit( $q );
		$check( ( $i < 4 ? 200 : 429 ) === $status, 'Actor-wide 512MiB reserved byte quota.' ); $big_pending[] = $q['capture_id'];
	}
	foreach ( $big_pending as $pending_id ) { $wpdb->update( $prefix . 'capture_ingest', array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 604801 ) ), array( 'actor_user_id' => $actor, 'capture_id' => $pending_id ) ); }
	$cursor = 0; do { $maintenance = $service->maintenance( $cursor, 100 ); $check( ! is_wp_error( $maintenance ), 'Expire byte-quota reservations.' ); $cursor = $maintenance['next_cursor']; } while ( ! $maintenance['done'] );

	// Purge remains permanent even after a receipt has been accepted and edited.
	wp_set_current_user( $actor ); $current = $notes->find_note( $id );
	$trash = ( new NoteWriter() )->set_trashed( $id, true, array( 'expected_version' => (int) $current['version'] ), $actor ); $check( ! is_wp_error( $trash ), 'Parent trashed for lifecycle check.' );
	$trashed_annotation = $manifest( 'annotation', 'Do not append to trash.' ); $trashed_annotation['parent_capture_id'] = $m['capture_id']; $trashed_annotation['parent_note_version'] = (int) $notes->find_note( $id )['version']; [$status] = $submit( $trashed_annotation ); $check( 410 === $status, 'Trashed parent never accepts annotation.' );
	$purge = ( new NoteLifecycleService() )->purge( $id, array( 'expected_version' => (int) $notes->find_note( $id )['version'], 'confirmation' => 'delete_permanently' ), $actor );
	$check( ! is_wp_error( $purge ), 'Canonical parent purge accepted.' );
	[$status, $purged] = $rest( $actor, 'GET', '/captures/' . $m['capture_id'] ); $check( 200 === $status && 'purged' === $purged['state'], 'Receipt reconciles to permanent purge tombstone.' );
	[$status] = $submit( $m ); $check( 410 === $status && null === $notes->find_note( $id ), 'Purged capture cannot recreate Note.' );
	$privacy = $manifest( 'screenshot', '', array( $descriptor( 'screenshot', $png ) ) ); [$status] = $submit( $privacy, $other_actor );
	$check( 200 === $status, 'Privacy fixture reserved by separate actor.' );
	$exports = $ledger->actor_page( $other_actor, 1, 100 );
	$check( (bool) array_filter( $exports, static fn( array $row ): bool => $row['capture_id'] === $privacy['capture_id'] && null !== $row['manifest_json'] ) && ! array_filter( $exports, static fn( array $row ): bool => (int) $row['actor_user_id'] !== $other_actor ), 'Privacy export is actor scoped and includes pending data.' );
	$erased = $service->erase_actor_batch( $other_actor, 100 );
	$privacy_row = $ledger->find( $other_actor, $privacy['capture_id'] );
	$check( ! is_wp_error( $erased ) && $erased['done'] && 'purged' === $privacy_row['state'] && null === $privacy_row['manifest_json'] && '{}' === $privacy_row['journal_json'], 'Privacy cleanup leaves minimal permanent tombstone.' );
	[$status] = $submit( $privacy, $other_actor ); $check( 410 === $status, 'Erased pending capture cannot replay/recreate.' );
	$wpdb->delete( $prefix . 'capture_ingest', array( 'id' => $privacy_row['id'] ) );
	echo "capture-ingest-integration: {$checks} checks passed\n";
} finally {
	if ( null !== $fail_revision ) { remove_filter( 'query', $fail_revision ); }
	// Only rows and bytes allocated by this invocation are eligible for teardown.
	foreach ( $identities as $capture_id ) {
		$row = $ledger->find( $actor, $capture_id );
		if ( null !== $row ) {
			if ( null !== $row['note_id'] ) { $note_ids[] = (int) $row['note_id']; }
			foreach ( json_decode( $row['journal_json'], true ) ?: array() as $key ) { $published_keys[] = $key; }
			( new \Pandatask\Infrastructure\Media\CaptureStagingStore() )->remove( $row['generation'] );
			$wpdb->delete( $prefix . 'capture_ingest', array( 'id' => $row['id'] ) );
		}
	}
	foreach ( array_unique( $note_ids ) as $note_id ) {
		foreach ( array( 'note_sources', 'note_references', 'note_revisions', 'note_asset_links', 'note_assets' ) as $table ) { $wpdb->delete( $prefix . $table, array( 'note_id' => $note_id ) ); }
		$wpdb->delete( $prefix . 'notes', array( 'id' => $note_id ) );
	}
	foreach ( array_unique( $published_keys ) as $key ) { if ( 0 === ( new NoteLifecycleRepository() )->asset_count( $key ) ) { $storage->delete_managed( $key ); } }
	$wpdb->suppress_errors( $original_suppress );
	wp_set_current_user( 0 );
}
