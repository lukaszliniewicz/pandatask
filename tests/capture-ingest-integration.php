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
use Pandatask\Infrastructure\Notifications\TaskBoardUrlResolver;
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
$identities = array(); $note_ids = array(); $published_keys = array(); $task_ids = array();
$task_keys = array( 'protocol_version', 'capture_id', 'request_digest', 'state', 'note_id', 'note_version', 'missing_chunks', 'replayed', 'task_id' );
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
	$check( true === $caps['capture_titles'] && true === $caps['capture_client_names'] && true === $caps['capture_markdown'] && array( 'text', 'selection', 'screenshot' ) === $caps['capture_task_kinds'], 'Capture task and title capabilities are advertised.' );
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

	$titled = $manifest( 'selection', 'Selected text with a title.' ); $titled['title'] = 'Titled capture'; $titled['client_name'] = 'Synthetic laptop';
	$titled['observation'] = array( 'version' => 1, 'method' => 'accessibility', 'observed_at_ms' => 1792108800123, 'producer' => 'pandatask-capture', 'producer_version' => '0.1.11', 'application' => 'Synthetic Reader', 'window' => null, 'document_title' => 'Synthetic document', 'document_uri' => 'file:///synthetic/private-note.odt', 'file_locator' => null );
	[$status, $titled_receipt] = $submit( $titled );
	$check( 200 === $status && 'committed' === $titled_receipt['state'] && array( 'protocol_version', 'capture_id', 'request_digest', 'state', 'note_id', 'note_version', 'missing_chunks', 'replayed' ) === array_keys( $titled_receipt ), 'Titled note keeps the eight-key receipt.' );
	$note_ids[] = $titled_receipt['note_id'];
	$titled_note = $notes->find_note( $titled_receipt['note_id'] ); $titled_sources = $notes->sources( $titled_receipt['note_id'] ); $titled_locator = json_decode( $titled_sources[0]['locator_json'], true );
	$check( 'Titled capture' === $titled_note['title'] && 'Synthetic laptop' === $titled_locator['client_name'] && 1792108800123 === $titled_locator['created_at_ms'], 'Titled note stores title and client name beside created_at_ms.' );

	$formatted = $manifest( 'text', "**Order** the chairs\n- [two benches](https://example.test/benches)\n- <b>twelve</b> [list](file:///synthetic/list.odt) [x](javascript:alert)" ); $formatted['content_format'] = 'markdown';
	[$status, $formatted_receipt] = $submit( $formatted );
	$check( 200 === $status && 'committed' === $formatted_receipt['state'], 'Formatted note accepted.' );
	$note_ids[] = $formatted_receipt['note_id'];
	$formatted_note = $notes->find_note( $formatted_receipt['note_id'] ); $formatted_sources = $notes->sources( $formatted_receipt['note_id'] );
	$check( str_contains( $formatted_note['content'], '<strong>Order</strong> the chairs' ) && str_contains( $formatted_note['content'], '<li><a href="https://example.test/benches">two benches</a></li>' ), 'Formatted note survives WordPress sanitisation.' );
	$check( str_contains( $formatted_note['content'], '&lt;b&gt;twelve&lt;/b&gt; list (file:///synthetic/list.odt) x (javascript:alert)' ), 'Typed HTML and other addresses stay as text.' );
	$check( $formatted['text'] === $formatted_sources[0]['excerpt'], 'Formatted note source keeps the typed text.' );
	$formatted_task = $manifest( 'text', "**Order** the chairs\n\n> before *Friday*" ); $formatted_task['content_format'] = 'markdown'; $formatted_task['destination'] = 'task';
	[$status, $formatted_task_receipt] = $submit( $formatted_task );
	$task_ids[] = $formatted_task_receipt['task_id'];
	$formatted_task_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$prefix}tasks WHERE id = %d", $formatted_task_receipt['task_id'] ) );
	$check( 200 === $status && 'Order the chairs' === $formatted_task_row->name && str_contains( $formatted_task_row->description, '<blockquote>' ) && str_contains( $formatted_task_row->description, '<em>Friday</em>' ), 'Formatted task has a plain name and a formatted description.' );

	$text_task = $manifest( 'text', "Plan the launch.\n\nInvite the volunteers on Friday." ); $text_task['title'] = 'Launch plan'; $text_task['destination'] = 'task';
	$text_task['observation'] = array( 'version' => 1, 'method' => 'accessibility', 'observed_at_ms' => 1792108800123, 'producer' => 'pandatask-capture', 'producer_version' => '0.1.11', 'application' => 'Synthetic Reader', 'window' => null, 'document_title' => 'Synthetic plan', 'document_uri' => 'https://example.test/plan', 'file_locator' => null );
	[$status, $text_task_receipt] = $submit( $text_task );
	$check( 200 === $status && 'committed' === $text_task_receipt['state'] && null === $text_task_receipt['note_id'] && null === $text_task_receipt['note_version'] && is_int( $text_task_receipt['task_id'] ) && array( 'protocol_version', 'capture_id', 'request_digest', 'state', 'note_id', 'note_version', 'missing_chunks', 'replayed', 'task_id' ) === array_keys( $text_task_receipt ), 'Text task receipt has null note fields and task_id.' );
	$task_ids[] = $text_task_receipt['task_id'];
	$task_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$prefix}tasks WHERE id = %d", $text_task_receipt['task_id'] ) );
	$check( 'user_' . $actor === $task_row->board_name && 'untriaged' === $task_row->inbox_state && 'pending' === $task_row->status && 'desktop' === $task_row->capture_source && 'Launch plan' === $task_row->name && 'https://example.test/plan' === $task_row->capture_url && str_contains( $task_row->description, 'Plan the launch.' ) && str_contains( $task_row->description, 'Invite the volunteers on Friday.' ), 'Text task is an inbox capture with desktop source, URL and paragraph description.' );
	$check( null === $notes->find_capture( $actor, 'desktop:' . $text_task['capture_id'] ), 'Text task creates no note.' );
	[$status, $text_task_replay] = $submit( $text_task );
	$check( 200 === $status && true === $text_task_replay['replayed'] && $text_task_receipt['task_id'] === $text_task_replay['task_id'] && 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$prefix}tasks WHERE board_name = %s AND name = %s", 'user_' . $actor, 'Launch plan' ) ), 'Lost text task response replays the same task without another.' );
	$text_task_row = $state( $text_task['capture_id'] ); $check( 'task' === $text_task_row['destination'] && $text_task_receipt['task_id'] === (int) $text_task_row['task_id'], 'Ledger records destination and task ID.' );
	$text_annotation = $manifest( 'annotation', 'No note to extend.' ); $text_annotation['parent_capture_id'] = $text_task['capture_id']; $text_annotation['parent_note_version'] = 1;
	[$status] = $submit( $text_annotation ); $check( 409 === $status && null === $notes->find_capture( $actor, 'desktop:' . $text_annotation['capture_id'] ), 'Annotation on a text-only task answers parent_conflict.' );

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

	// Screenshot task acceptance, replay, crash/edit recovery, expiry and reconcile.
	$shot_task = $manifest( 'screenshot', '', array( $descriptor( 'screenshot', $png ) ) ); $shot_task['title'] = 'Screenshot task'; $shot_task['destination'] = 'task'; $shot_task['client_name'] = 'Synthetic laptop';
	[$status, $shot_pending] = $submit( $shot_task );
	$check( 200 === $status && 'uploading' === $shot_pending['state'] && null === $shot_pending['note_id'] && null === $shot_pending['note_version'] && null === $shot_pending['task_id'] && array( 'protocol_version', 'capture_id', 'request_digest', 'state', 'note_id', 'note_version', 'missing_chunks', 'replayed', 'task_id' ) === array_keys( $shot_pending ) && array( 'asset_id' => $shot_task['assets'][0]['asset_id'], 'indices' => array( 0 ) ) === $shot_pending['missing_chunks'][0], 'Screenshot task starts uploading with null IDs and task_id key.' );
	$upload( $shot_task, $png );
	[$status, $shot_receipt] = $rest( $actor, 'POST', '/captures/' . $shot_task['capture_id'] . '/commit', '{}' );
	$check( 200 === $status && 'committed' === $shot_receipt['state'] && is_int( $shot_receipt['note_id'] ) && 2 === $shot_receipt['note_version'] && is_int( $shot_receipt['task_id'] ) && array_keys( $shot_receipt ) === $task_keys, 'Screenshot task committed with note version after link and task_id.' );
	$note_ids[] = $shot_receipt['note_id']; $task_ids[] = $shot_receipt['task_id'];
	$shot_note = $notes->find_note( $shot_receipt['note_id'] ); $shot_sources = $notes->sources( $shot_receipt['note_id'] ); $shot_locator = json_decode( $shot_sources[0]['locator_json'], true );
	$check( 'Screenshot task' === $shot_note['title'] && 2 === (int) $shot_note['version'] && 'Synthetic laptop' === $shot_locator['client_name'], 'Screenshot task note stores title, linked version and client name.' );
	$shot_rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$prefix}tasks WHERE id = %d", $shot_receipt['task_id'] ) );
	$shot_row_task = $shot_rows[0] ?? null;
	$shot_resolved_url = TaskBoardUrlResolver::resolve_note( 'user_' . $actor, $shot_receipt['note_id'] );
	$shot_expected_url = $shot_resolved_url ? esc_url_raw( $shot_resolved_url ) : null;
	$check( is_object( $shot_row_task ) && 'user_' . $actor === $shot_row_task->board_name && 'untriaged' === $shot_row_task->inbox_state && 'desktop' === $shot_row_task->capture_source && $shot_row_task->capture_url === $shot_expected_url && ( null === $shot_expected_url || str_contains( $shot_row_task->capture_url, 'open_note=' . $shot_receipt['note_id'] ) ), 'Screenshot task is an untriaged desktop inbox task linked to its note page when a board page exists.' );
	$check( 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$prefix}note_references WHERE note_id = %d AND target_type = 'task' AND target_id = %d", $shot_receipt['note_id'], $shot_receipt['task_id'] ) ) && 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$prefix}note_actions WHERE note_id = %d AND capture_id = %s AND task_id = %d", $shot_receipt['note_id'], 'desktop:' . $shot_task['capture_id'], $shot_receipt['task_id'] ) ), 'Screenshot task is linked both ways with a durable note action receipt.' );
	$shot_assets = ( new \Pandatask\Infrastructure\Persistence\NoteAssetRepository() )->list_for_note( $shot_receipt['note_id'] ); foreach ( $shot_assets as $asset ) { $published_keys[] = $asset['storage_key']; }
	$check( 1 === count( $shot_assets ) && null === $state( $shot_task['capture_id'] )['manifest_json'], 'Screenshot task keeps its asset and removes staging after final acceptance.' );
	[$status, $shot_replay] = $rest( $actor, 'POST', '/captures/' . $shot_task['capture_id'] . '/commit', '{}' );
	$check( 200 === $status && true === $shot_replay['replayed'] && $shot_receipt['note_id'] === $shot_replay['note_id'] && 2 === $shot_replay['note_version'] && $shot_receipt['task_id'] === $shot_replay['task_id'], 'Lost screenshot task commit response replays the same receipt.' );

	$fail_task = true; $fail_task_insert = static function ( string $sql ) use ( &$fail_task, $prefix ): string { if ( $fail_task && str_contains( $sql, 'INSERT INTO `' . $prefix . 'tasks`' ) ) { $fail_task = false; return 'INSERT INTO pandatask_deliberately_missing_fixture_table VALUES (1)'; } return $sql; };
	$crash_task = $manifest( 'screenshot', '', array( $descriptor( 'screenshot', $png ) ) ); $crash_task['title'] = 'Crash recovery'; $crash_task['destination'] = 'task';
	[$status] = $submit( $crash_task ); $upload( $crash_task, $png );
	$fail_task = true; add_filter( 'query', $fail_task_insert );
	[$status] = $rest( $actor, 'POST', '/captures/' . $crash_task['capture_id'] . '/commit', '{}' );
	remove_filter( 'query', $fail_task_insert );
	$check( 500 === $status, 'Task insert failure after note save returns a storage failure.' );
	$crash_state = $state( $crash_task['capture_id'] ); $crash_note_id = (int) $crash_state['note_id']; $note_ids[] = $crash_note_id;
	$check( 'uploading' === $crash_state['state'] && $crash_note_id > 0 && 'task' === $crash_state['destination'] && null === $crash_state['task_id'] && null !== $notes->find_note( $crash_note_id ) && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$prefix}tasks WHERE name = %s", 'Crash recovery' ) ), 'Half-finished screenshot row records its saved note without a task.' );
	[$status, $half] = $rest( $actor, 'GET', '/captures/' . $crash_task['capture_id'] );
	$check( 200 === $status && 'uploading' === $half['state'] && null === $half['note_id'] && null === $half['note_version'] && null === $half['task_id'] && array() === $half['missing_chunks'] && array_keys( $half ) === $task_keys, 'Half-finished task receipt is uploading with null IDs and no missing chunks.' );
	wp_set_current_user( $actor ); $crash_edit = ( new NoteWriter() )->update_note( $crash_note_id, array( 'expected_version' => 1, 'content' => 'Edited between attempts.' ), $actor );
	$check( ! is_wp_error( $crash_edit ) && 2 === (int) $notes->find_note( $crash_note_id )['version'], 'Note edited between task attempts.' );
	[$status, $crash_retry] = $rest( $actor, 'POST', '/captures/' . $crash_task['capture_id'] . '/commit', '{}' );
	$check( 200 === $status && 'committed' === $crash_retry['state'] && $crash_note_id === $crash_retry['note_id'] && 3 === $crash_retry['note_version'] && is_int( $crash_retry['task_id'] ), 'Retry after crash and note edit links one task at the current note version.' );
	$task_ids[] = $crash_retry['task_id'];
	$check( 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$prefix}tasks WHERE name = %s", 'Crash recovery' ) ) && 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$prefix}note_references WHERE note_id = %d AND target_type = 'task' AND target_id = %d", $crash_note_id, $crash_retry['task_id'] ) ), 'Crash retry ends with one task linked to one note.' );
	$crash_assets = ( new \Pandatask\Infrastructure\Persistence\NoteAssetRepository() )->list_for_note( $crash_note_id ); foreach ( $crash_assets as $asset ) { $published_keys[] = $asset['storage_key']; }

	$expire_task = $manifest( 'screenshot', '', array( $descriptor( 'screenshot', $png ) ) ); $expire_task['title'] = 'Half finished expiry'; $expire_task['destination'] = 'task';
	[$status] = $submit( $expire_task ); $upload( $expire_task, $png );
	$fail_task = true; add_filter( 'query', $fail_task_insert );
	[$status] = $rest( $actor, 'POST', '/captures/' . $expire_task['capture_id'] . '/commit', '{}' );
	remove_filter( 'query', $fail_task_insert );
	$check( 500 === $status, 'Half-finished expiry fixture failed at the task step.' );
	$expire_state = $state( $expire_task['capture_id'] ); $expire_note_id = (int) $expire_state['note_id']; $note_ids[] = $expire_note_id;
	$wpdb->update( $prefix . 'capture_ingest', array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 604801 ) ), array( 'id' => (int) $expire_state['id'] ) );
	[$status, $expired_task] = $rest( $actor, 'GET', '/captures/' . $expire_task['capture_id'] );
	$check( 200 === $status && 'expired' === $expired_task['state'] && null === $expired_task['note_id'] && null === $expired_task['note_version'] && null === $expired_task['task_id'] && $expire_note_id === (int) $state( $expire_task['capture_id'] )['note_id'] && null !== $notes->find_note( $expire_note_id ), 'Half-finished task row expires without losing its saved note.' );
	$expire_raw = $encode( $expire_task ); [$status, $restarted_task] = $rest( $actor, 'POST', '/captures', $expire_raw, array( 'X-Pandatask-Capture-SHA256' => hash( 'sha256', $expire_raw ) ) );
	$check( 200 === $status && 'uploading' === $restarted_task['state'] && null === $restarted_task['task_id'], 'Expired task resubmission restarts uploading.' );
	$upload( $expire_task, $png );
	[$status, $resumed_task] = $rest( $actor, 'POST', '/captures/' . $expire_task['capture_id'] . '/commit', '{}' );
	$check( 200 === $status && 'committed' === $resumed_task['state'] && $expire_note_id === $resumed_task['note_id'] && 2 === $resumed_task['note_version'] && is_int( $resumed_task['task_id'] ), 'Expired task resumes at the task without a second note.' );
	$task_ids[] = $resumed_task['task_id'];
	$check( 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$prefix}tasks WHERE name = %s", 'Half finished expiry' ) ), 'Expired task restart creates one task.' );
	$expire_assets = ( new \Pandatask\Infrastructure\Persistence\NoteAssetRepository() )->list_for_note( $expire_note_id ); foreach ( $expire_assets as $asset ) { $published_keys[] = $asset['storage_key']; }

	$wpdb->delete( $prefix . 'tasks', array( 'id' => $text_task_receipt['task_id'] ) );
	[$status, $purged_text_task] = $rest( $actor, 'GET', '/captures/' . $text_task['capture_id'] );
	$check( 200 === $status && 'purged' === $purged_text_task['state'] && array_keys( $purged_text_task ) === $task_keys, 'Deleted task purges a text-only task receipt.' );
	wp_set_current_user( $actor ); $trash_shot = ( new NoteWriter() )->set_trashed( $shot_receipt['note_id'], true, array( 'expected_version' => (int) $notes->find_note( $shot_receipt['note_id'] )['version'] ), $actor );
	$purge_shot = is_wp_error( $trash_shot ) ? $trash_shot : ( new NoteLifecycleService() )->purge( $shot_receipt['note_id'], array( 'expected_version' => (int) $notes->find_note( $shot_receipt['note_id'] )['version'], 'confirmation' => 'delete_permanently' ), $actor );
	$check( ! is_wp_error( $purge_shot ), 'Screenshot task note purged for reconcile check.' );
	[$status, $still_task] = $rest( $actor, 'GET', '/captures/' . $shot_task['capture_id'] );
	$check( 200 === $status && 'committed' === $still_task['state'] && $shot_receipt['task_id'] === $still_task['task_id'] && $shot_receipt['note_id'] === $still_task['note_id'], 'Accepted screenshot task row stays accepted while its task exists.' );
	$wpdb->delete( $prefix . 'tasks', array( 'id' => $shot_receipt['task_id'] ) );
	[$status, $gone_shot] = $rest( $actor, 'GET', '/captures/' . $shot_task['capture_id'] );
	$check( 200 === $status && 'purged' === $gone_shot['state'], 'Accepted screenshot task row is purged when its note and task are both gone.' );

	// Expire prior unresolved annotations, then measure actor-wide reservation caps.
	foreach ( array( $conflict, $missing, $text_annotation ) as $pending_m ) { $wpdb->update( $prefix . 'capture_ingest', array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 604801 ) ), array( 'actor_user_id' => $actor, 'capture_id' => $pending_m['capture_id'] ) ); }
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
	$privacy_task = $manifest( 'text', 'Private text task capture' ); $privacy_task['destination'] = 'task';
	[$status, $privacy_task_receipt] = $submit( $privacy_task ); $task_ids[] = $privacy_task_receipt['task_id'];
	$actor_exports = $ledger->actor_page( $actor, 1, 100 );
	$export_rows = array_values( array_filter( $actor_exports, static fn( array $row ): bool => $row['capture_id'] === $privacy_task['capture_id'] ) );
	$check( 200 === $status && 1 === count( $export_rows ) && $privacy_task_receipt['task_id'] === (int) $export_rows[0]['task_id'], 'Privacy export row includes the capture task ID.' );
	$erased_actor = $service->erase_actor_batch( $actor, 100 );
	$erased_task_row = $ledger->find( $actor, $privacy_task['capture_id'] );
	$check( ! is_wp_error( $erased_actor ) && $erased_actor['done'] && 'purged' === $erased_task_row['state'] && $privacy_task_receipt['task_id'] === (int) $erased_task_row['task_id'] && 1 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$prefix}tasks WHERE id = %d", $privacy_task_receipt['task_id'] ) ), 'Capture erasure keeps the linked task and its ledger task ID.' );
	echo "capture-ingest-integration: {$checks} checks passed\n";
} finally {
	if ( null !== $fail_revision ) { remove_filter( 'query', $fail_revision ); }
	if ( isset( $fail_task_insert ) ) { remove_filter( 'query', $fail_task_insert ); }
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
		foreach ( array( 'note_sources', 'note_references', 'note_revisions', 'note_asset_links', 'note_assets', 'note_actions' ) as $table ) { $wpdb->delete( $prefix . $table, array( 'note_id' => $note_id ) ); }
		$wpdb->delete( $prefix . 'notes', array( 'id' => $note_id ) );
	}
	foreach ( array_unique( array_filter( $task_ids ) ) as $task_id ) {
		$wpdb->delete( $prefix . 'note_actions', array( 'task_id' => $task_id ) );
		foreach ( array( 'assignments', 'task_history', 'task_work_occurrences', 'board_events', 'task_change_buffers', 'comments' ) as $table ) { $wpdb->delete( $prefix . $table, array( 'task_id' => $task_id ) ); }
		$wpdb->delete( $prefix . 'tasks', array( 'id' => $task_id ) );
	}
	foreach ( array_unique( $published_keys ) as $key ) { if ( 0 === ( new NoteLifecycleRepository() )->asset_count( $key ) ) { $storage->delete_managed( $key ); } }
	$wpdb->suppress_errors( $original_suppress );
	wp_set_current_user( 0 );
}
