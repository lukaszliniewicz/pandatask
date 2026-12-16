<?php
/**
 * Lifecycle acceptance entrypoint for the existing disposable WordPress fixture.
 *
 * Run with WP-CLI eval-file only inside scripts/test-native-mcp-integration.sh's
 * synthetic environment. Never run against an installed or production site.
 */

use Pandatask\Application\Note\NoteAssetService;
use Pandatask\Application\Note\NoteLifecycleService;
use Pandatask\Application\Note\NotePublisher;
use Pandatask\Application\Note\NoteReader;
use Pandatask\Application\Note\NoteWriter;
use Pandatask\Infrastructure\Media\NoteAssetStorage;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\NoteActionRepository;
use Pandatask\Infrastructure\Persistence\NoteLifecycleRepository;
use Pandatask\Infrastructure\Privacy\NotePrivacyRegistrar;
use Pandatask\Infrastructure\Setup\NoteActionSchema;

global $wpdb;

if ( '1' !== getenv( 'PANDATASK_SYNTHETIC_NATIVE_MCP_TEST' ) || 'local' !== wp_get_environment_type() || 'pandatask_test' !== DB_NAME || ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	throw new RuntimeException( 'Refusing lifecycle tests outside the disposable WordPress fixture.' );
}

function pandatask_lifecycle_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	++$GLOBALS['pandatask_lifecycle_assertions'];
}

function pandatask_lifecycle_ok( array|WP_Error $result, string $label ): array {
	pandatask_lifecycle_assert( ! is_wp_error( $result ), $label . ': ' . ( is_wp_error( $result ) ? $result->get_error_code() : '' ) );
	return $result;
}

function pandatask_lifecycle_capture( int $actor, string $capture, string $scope = 'private' ): array {
	return pandatask_lifecycle_ok(
		( new NoteWriter() )->capture(
			array_merge(
			array(
				'capture_id'     => $capture,
				'scope'          => $scope,
				'title'          => 'Synthetic lifecycle Note',
				'content'        => 'Synthetic authored shared text must survive privacy erasure.',
				'content_format' => 'plain',
				'instructions'   => 'Synthetic instructions.',
				'sources'        => array( array( 'kind' => 'manual', 'namespace' => 'fixture', 'external_id' => 'synthetic-source', 'title' => 'Synthetic source', 'excerpt' => 'Synthetic quoted source passage.' ) ),
			),
			'board' === $scope ? array( 'board_name' => 'lifecycle_fixture' ) : array()
			),
			$actor
		),
		'Capture lifecycle Note'
	)['note'];
}

function pandatask_lifecycle_purge( array $note, int $actor ): array|WP_Error {
	return ( new NoteLifecycleService() )->purge( (int) $note['id'], array( 'expected_version' => (int) $note['version'], 'confirmation' => 'delete_permanently' ), $actor );
}

$GLOBALS['pandatask_lifecycle_assertions'] = 0;
$created_users = array();
$created_notes = array();
$registrar = new NotePrivacyRegistrar();
$registrar->register();
$prefix = DatabaseContext::getDbPrefix();
$suffix = bin2hex( random_bytes( 5 ) );
$admin = get_user_by( 'login', 'pandatask_test_admin' );
pandatask_lifecycle_assert( $admin instanceof WP_User, 'Synthetic fixture admin missing.' );
pandatask_lifecycle_assert( NoteActionSchema::verify_schema(), 'Action schema unavailable.' );
try {
	foreach ( array( 'one', 'two', 'deleted', 'purger' ) as $label ) {
		$id = wp_insert_user( array( 'user_login' => 'lifecycle_' . $label . '_' . $suffix, 'user_email' => 'lifecycle_' . $label . '_' . $suffix . '@example.invalid', 'user_pass' => wp_generate_password( 24 ), 'role' => 'purger' === $label ? 'editor' : 'author' ) );
		pandatask_lifecycle_assert( ! is_wp_error( $id ), 'Could not create synthetic actor.' );
		$created_users[] = (int) $id;
	}
	[$owner, $other, $deleted, $purger] = $created_users;
	$service = new NoteLifecycleService();
	$writer = new NoteWriter();
	$reader = new NoteReader();
	$storage = new NoteAssetStorage();
	$repository = new NoteLifecycleRepository();
	$note = pandatask_lifecycle_capture( $owner, 'lifecycle-private-' . $suffix );
	$note_id = (int) $note['id']; $created_notes[] = $note_id;
	pandatask_lifecycle_assert( is_wp_error( pandatask_lifecycle_purge( $note, $owner ) ), 'Active Note purge accepted.' );
	// Versions count content edits only (I-15): a content edit moves the
	// Note to version 2, and trashing afterwards leaves that version in
	// place, so expected_version 1 below is genuinely stale at purge time.
	$note = pandatask_lifecycle_ok(
		$writer->update_note(
			$note_id,
			array(
				'expected_version' => $note['version'],
				'title'            => 'Synthetic lifecycle Note edited',
			),
			$owner
		),
		'Edit Note before trash'
	)['note'];
	pandatask_lifecycle_assert( 2 === (int) $note['version'], 'Content edit did not advance the Note version.' );
	$note = pandatask_lifecycle_ok( $writer->set_trashed( $note_id, true, array( 'expected_version' => $note['version'] ), $owner ), 'Trash Note' )['note'];
	pandatask_lifecycle_assert( 2 === (int) $note['version'], 'Trash changed the Note version.' );
	pandatask_lifecycle_assert( is_wp_error( pandatask_lifecycle_purge( $note, (int) $admin->ID ) ), 'Admin purged another owner private Note.' );
	pandatask_lifecycle_assert( is_wp_error( $service->purge( $note_id, array( 'expected_version' => 1, 'confirmation' => 'delete_permanently' ), $owner ) ), 'Stale version purge accepted.' );
	pandatask_lifecycle_assert( is_wp_error( $service->purge( $note_id, array( 'expected_version' => $note['version'], 'confirmation' => 'yes' ), $owner ) ), 'Non-exact confirmation accepted.' );
	pandatask_lifecycle_ok( pandatask_lifecycle_purge( $note, $owner ), 'Owner purge' );
	pandatask_lifecycle_assert( null === $repository->note( $note_id ), 'Purge left source row.' );

	$note = pandatask_lifecycle_capture( $owner, 'lifecycle-image-' . $suffix );
	$note_id = (int) $note['id']; $created_notes[] = $note_id;
	$png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=', true );
	$image = pandatask_lifecycle_ok( ( new NoteAssetService() )->add( $note_id, array( 'expected_version' => 1, 'asset_capture_id' => 'lifecycle-image-capture-' . $suffix, 'content_base64' => base64_encode( $png ), 'filename' => 'fixture.png', 'alt' => 'Synthetic alternative text' ), $owner ), 'Add lifecycle image' );
	$note = pandatask_lifecycle_ok( $reader->get_note( $note_id, $owner ), 'Read image Note' )['note'];
	$asset = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$prefix}note_assets WHERE note_id = %d", $note_id ), ARRAY_A );
	pandatask_lifecycle_assert( is_array( $asset ), 'Image asset metadata missing.' );
	$export = pandatask_lifecycle_ok( $service->export_snapshot( $note_id, $owner ), 'Export current Note' );
	$json = wp_json_encode( $export );
	pandatask_lifecycle_assert( 'pandatask-note' === $export['format'] && 1 === $export['format_version'] && isset( $export['note']['instructions'], $export['note']['sources'][0]['excerpt'], $export['note']['references'], $export['note']['assets'][0]['alt'] ), 'Export omitted current metadata.' );
	foreach ( array( 'storage_key', 'capture_id', 'capture_hash', 'content_hash', 'download_url' ) as $field ) { pandatask_lifecycle_assert( false === strpos( $json, '"' . $field . '"' ), 'Export exposed internal capability metadata.' ); }
	$published = pandatask_lifecycle_ok( ( new NotePublisher() )->publish( $note_id, array( 'expected_version' => $note['version'], 'capture_id' => 'lifecycle-publication-' . $suffix, 'board_name' => 'lifecycle_fixture' ), $owner ), 'Publish image snapshot' )['note'];
	$published_id = (int) $published['id']; $created_notes[] = $published_id;
	$note = pandatask_lifecycle_ok( $writer->set_trashed( $note_id, true, array( 'expected_version' => $note['version'] ), $owner ), 'Trash image Note' )['note'];
	$fault = static function ( string $sql ) use ( $prefix ): string { return str_starts_with( $sql, 'DELETE FROM ' . $prefix . 'note_sources' ) ? 'PANDATASK_SYNTHETIC_INVALID_QUERY' : $sql; };
	$old_suppress = $wpdb->suppress_errors( true );
	add_filter( 'query', $fault );
	try { $failed = pandatask_lifecycle_purge( $note, $owner ); } finally { remove_filter( 'query', $fault ); $wpdb->suppress_errors( $old_suppress ); }
	pandatask_lifecycle_assert( is_wp_error( $failed ) && null !== $repository->note( $note_id ) && $png === $storage->read( $asset['storage_key'] ), 'Failed transaction removed metadata or bytes.' );
	pandatask_lifecycle_ok( pandatask_lifecycle_purge( $note, $owner ), 'Purge private image source' );
	pandatask_lifecycle_assert( 1 === $repository->asset_count( $asset['storage_key'] ) && $png === $storage->read( $asset['storage_key'] ), 'Publication copy did not retain bytes.' );
	$published = pandatask_lifecycle_ok( $reader->get_note( $published_id, $owner ), 'Read publication' )['note'];
	pandatask_lifecycle_assert( 2 === $published['version'] && array() === $published['references'], 'Incoming reference not removed with revision.' );
	$published = pandatask_lifecycle_ok( $writer->set_trashed( $published_id, true, array( 'expected_version' => $published['version'] ), $owner ), 'Trash shared image Note' )['note'];
	pandatask_lifecycle_assert( is_wp_error( pandatask_lifecycle_purge( $published, $owner ) ), 'Board member purged shared Note without management.' );
	pandatask_lifecycle_ok( pandatask_lifecycle_purge( $published, (int) $admin->ID ), 'Board manager purge' );
	pandatask_lifecycle_assert( is_wp_error( $storage->read( $asset['storage_key'] ) ), 'Final asset deletion retained orphan bytes.' );

	$orphan = pandatask_lifecycle_ok( $storage->write( $png, 'image/png' ), 'Write orphan fixture' );
	$preview = pandatask_lifecycle_ok( $service->collect_orphans(), 'Preview orphan GC' );
	pandatask_lifecycle_assert( $preview['preview'] && 0 === $preview['deleted'] && $png === $storage->read( $orphan['storage_key'] ), 'Preview GC mutated bytes.' );
	// A pending upload holds graph serialization before writing bytes. A separate
	// DB connection proves GC cannot inspect/delete its zero-row pending file.
	$second = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$lock_name = 'pandatask_dependency_graph_' . substr( md5( DB_NAME . ':' . $prefix ), 0, 32 );
	pandatask_lifecycle_assert( 1 === (int) $second->get_var( $second->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) ), 'Could not hold pending-upload graph lock.' );
	try { $blocked = $service->collect_orphans( true ); } finally { $second->get_var( $second->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) ); $second->close(); }
	pandatask_lifecycle_assert( is_wp_error( $blocked ) && $png === $storage->read( $orphan['storage_key'] ), 'GC deleted a graph-serialized pending upload.' );
	$write = pandatask_lifecycle_ok( $service->collect_orphans( true ), 'Write orphan GC' );
	pandatask_lifecycle_assert( ! $write['preview'] && is_wp_error( $storage->read( $orphan['storage_key'] ) ), 'Explicit GC did not collect zero-row bytes.' );

	foreach ( array( $owner, $other ) as $subject ) {
		$board_note = pandatask_lifecycle_capture( $subject, 'lifecycle-collision-' . $suffix, 'board' );
		$id = (int) $board_note['id']; $created_notes[] = $id;
		pandatask_lifecycle_assert( ( new NoteActionRepository() )->insert( $id, $subject, 'lifecycle-action-collision-' . $suffix, str_repeat( 'a', 64 ), 0 ), 'Could not insert action collision fixture.' );
		$private = pandatask_lifecycle_capture( $subject, 'lifecycle-erase-private-' . $suffix ); $created_notes[] = (int) $private['id'];
		$user = get_userdata( $subject );
		$exported = $registrar->export_personal_data( $user->user_email );
		pandatask_lifecycle_assert( ! is_wp_error( $exported ) && count( $exported['data'] ) === 1 && $exported['done'], 'Privacy exporter included shared or omitted private Notes.' );
		$erased = $registrar->erase_personal_data( $user->user_email, 1 );
		pandatask_lifecycle_assert( ! is_wp_error( $erased ) && $erased['items_removed'] && $erased['items_retained'] && $erased['done'], 'Privacy eraser did not report retained shared content.' );
		$row = $repository->note( $id );
		pandatask_lifecycle_assert( null === $repository->note( (int) $private['id'] ) && 0 === (int) $row['created_by'] && 0 === (int) $row['updated_by'] && 'anonymized-' . $id === $row['capture_id'] && $board_note['content'] === $row['content'], 'Privacy erasure metadata/content contract failed.' );
		$receipt = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$prefix}note_actions WHERE note_id = %d", $id ), ARRAY_A );
		pandatask_lifecycle_assert( 0 === (int) $receipt['actor_id'] && 'anonymized-action-' . $receipt['id'] === $receipt['capture_id'], 'Action capture anonymization failed.' );
		$revision = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$prefix}note_revisions WHERE note_id = %d", $id ), ARRAY_A );
		$snapshot = json_decode( $revision['snapshot_json'], true );
		pandatask_lifecycle_assert( 0 === (int) $revision['actor_id'] && 0 === (int) $snapshot['note']['created_by'] && 'anonymized-' . $id === $snapshot['note']['capture_id'], 'Revision attribution survived erasure.' );
	}
	// Regression: board-reference housekeeping can attribute a revision to a
	// manager in somebody else's private Note. Privacy must retain that Note
	// while removing the manager's current and historical identity metadata.
	$target = pandatask_lifecycle_capture( $other, 'lifecycle-retained-target-' . $suffix, 'board' ); $created_notes[] = (int) $target['id'];
	$incoming = pandatask_lifecycle_capture( $other, 'lifecycle-retained-private-' . $suffix ); $created_notes[] = (int) $incoming['id'];
	$incoming_id = (int) $incoming['id'];
	$incoming_image = pandatask_lifecycle_ok( ( new NoteAssetService() )->add( $incoming_id, array( 'expected_version' => $incoming['version'], 'asset_capture_id' => 'lifecycle-retained-image-' . $suffix, 'content_base64' => base64_encode( $png ), 'filename' => 'retained.png', 'alt' => 'Synthetic retained private image' ), $other ), 'Add retained private image' );
	$incoming = pandatask_lifecycle_ok( $reader->get_note( $incoming_id, $other ), 'Read retained private image Note' )['note'];
	$incoming = pandatask_lifecycle_ok( $writer->link( $incoming_id, array( 'expected_version' => $incoming['version'], 'target_type' => 'note', 'target_id' => (int) $target['id'] ), $other ), 'Link incoming private Note' )['note'];
	$kept_target = pandatask_lifecycle_capture( $other, 'lifecycle-retained-other-target-' . $suffix, 'board' ); $created_notes[] = (int) $kept_target['id'];
	$incoming = pandatask_lifecycle_ok( $writer->link( $incoming_id, array( 'expected_version' => $incoming['version'], 'target_type' => 'note', 'target_id' => (int) $kept_target['id'] ), $other ), 'Link retained private reference' )['note'];
	pandatask_lifecycle_assert( false !== $wpdb->update( $prefix . 'note_references', array( 'created_by' => $purger ), array( 'note_id' => $incoming_id, 'target_type' => 'note', 'target_id' => (int) $kept_target['id'] ) ), 'Could not seed retained reference attribution.' );
	pandatask_lifecycle_assert( false !== $wpdb->update( $prefix . 'note_assets', array( 'created_by' => $purger ), array( 'note_id' => $incoming_id ) ), 'Could not seed retained asset attribution.' );
	pandatask_lifecycle_assert( ( new NoteActionRepository() )->insert( $incoming_id, $purger, 'lifecycle-retained-action-' . $suffix, str_repeat( 'a', 64 ), 0 ), 'Could not seed retained action attribution.' );
	$creator_only = pandatask_lifecycle_capture( $other, 'lifecycle-retained-creator-' . $suffix ); $created_notes[] = (int) $creator_only['id'];
	pandatask_lifecycle_assert( false !== $wpdb->update( $prefix . 'notes', array( 'created_by' => $purger ), array( 'id' => (int) $creator_only['id'] ) ), 'Could not seed other-owner creator attribution.' );
	$target = pandatask_lifecycle_ok( $writer->set_trashed( (int) $target['id'], true, array( 'expected_version' => $target['version'] ), $other ), 'Trash incoming reference target' )['note'];
	pandatask_lifecycle_ok( pandatask_lifecycle_purge( $target, $purger ), 'Purge board Note referenced by another owner private Note' );
	$after_purge = $repository->note( $incoming_id );
	$housekeeping = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$prefix}note_revisions WHERE note_id = %d ORDER BY version DESC LIMIT 1", $incoming_id ), ARRAY_A );
	pandatask_lifecycle_assert( (int) $after_purge['updated_by'] === $purger && (int) $housekeeping['actor_id'] === $purger && 'reference_deleted' === $housekeeping['event'], 'Actual purge did not reproduce private housekeeping attribution.' );
	$purger_user = get_userdata( $purger );
	$retained = pandatask_lifecycle_ok( $registrar->erase_personal_data( $purger_user->user_email ), 'Erase purging manager attribution' );
	pandatask_lifecycle_assert( $retained['done'] && $retained['items_retained'] && array( 'Notes owned by other people or shared boards were retained; personal attribution was anonymised.' ) === $retained['messages'], 'Other-owner retained privacy response was inaccurate.' );
	$remaining = $repository->note( $incoming_id );
	$creator_remaining = $repository->note( (int) $creator_only['id'] );
	pandatask_lifecycle_assert( (int) $remaining['owner_user_id'] === $other && $incoming['content'] === $remaining['content'] && 0 === (int) $remaining['updated_by'] && (int) $creator_remaining['owner_user_id'] === $other && 0 === (int) $creator_remaining['created_by'], 'Other owner private Notes were deleted or retained personal attribution.' );
	$housekeeping = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$prefix}note_revisions WHERE note_id = %d ORDER BY version DESC LIMIT 1", $incoming_id ), ARRAY_A );
	$private_snapshot = json_decode( $housekeeping['snapshot_json'], true );
	pandatask_lifecycle_assert( 0 === (int) $housekeeping['actor_id'] && 0 === (int) $private_snapshot['note']['updated_by'] && (int) $private_snapshot['note']['owner_user_id'] === $other && $incoming['content'] === $private_snapshot['note']['content'] && 0 === (int) $private_snapshot['references'][0]['created_by'] && 0 === (int) $private_snapshot['assets'][0]['created_by'], 'Known private housekeeping snapshot identities were not anonymized.' );
	foreach ( array( 'note_references' => 'created_by', 'note_assets' => 'created_by', 'note_actions' => 'actor_id' ) as $table_suffix => $field ) {
		$personal_rows = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$prefix}{$table_suffix} WHERE note_id = %d AND {$field} = %d", $incoming_id, $purger ) );
		pandatask_lifecycle_assert( 0 === (int) $personal_rows, 'Retained private related metadata attribution survived erasure.' );
	}
	$again = pandatask_lifecycle_ok( $service->erase_user( $purger ), 'Repeat retained private cleanup' );
	pandatask_lifecycle_assert( $again['done'] && 0 === $again['removed'] && 0 === $again['retained'], 'Retained private cleanup did not converge.' );
	// Pagination removes the first remaining twenty rather than using offsets.
	for ( $i = 0; $i < 21; ++$i ) { $n = pandatask_lifecycle_capture( $deleted, 'lifecycle-batch-' . $suffix . '-' . $i ); $created_notes[] = (int) $n['id']; }
	$user = get_userdata( $deleted );
	$batch1 = $registrar->erase_personal_data( $user->user_email, 1 ); $batch2 = $registrar->erase_personal_data( $user->user_email, 2 );
	pandatask_lifecycle_assert( ! is_wp_error( $batch1 ) && ! $batch1['done'] && ! is_wp_error( $batch2 ) && $batch2['done'], 'Privacy eraser skipped removed rows.' );
	$last = pandatask_lifecycle_capture( $deleted, 'lifecycle-account-delete-' . $suffix ); $created_notes[] = (int) $last['id'];
	require_once ABSPATH . 'wp-admin/includes/user.php';
	pandatask_lifecycle_assert( wp_delete_user( $deleted ) && null === $repository->note( (int) $last['id'] ), 'Completed deleted_user did not erase private Notes.' );
	pandatask_lifecycle_assert( $registrar->erase_personal_data( $user->user_email )['done'], 'Deleted unknown email did not finish.' );
	echo 'Notes lifecycle WordPress integration checks passed: ' . (int) $GLOBALS['pandatask_lifecycle_assertions'] . "\n";
} finally {
	// All records are this entrypoint's synthetic IDs in the guarded fixture.
	foreach ( $created_notes as $id ) {
		foreach ( array( 'note_actions', 'note_asset_links', 'note_assets', 'note_revisions', 'note_references', 'note_sources' ) as $suffix_table ) { $wpdb->delete( $prefix . $suffix_table, array( 'note_id' => $id ) ); }
		$wpdb->delete( $prefix . 'notes', array( 'id' => $id ) );
	}
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( $created_users as $id ) { if ( get_userdata( $id ) ) { wp_delete_user( $id ); } }
}
