<?php
/**
 * Disposable WordPress/database checks for revisioned note-image metadata.
 *
 * Run in the isolated native-MCP WordPress fixture after its note and asset schema is installed.
 *
 * @package Pandatask
 */

use Pandatask\Application\Note\NoteAssetService;
use Pandatask\Application\Note\NotePublisher;
use Pandatask\Application\Note\NoteWriter;
use Pandatask\Infrastructure\Media\NoteAssetStorage;
use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\NoteAssetRepository;
use Pandatask\Infrastructure\Persistence\NoteRepository;
use Pandatask\Infrastructure\Setup\NoteAssetSchema;

/** Assert an integration acceptance condition.
 *
 * @param bool   $condition Whether the condition passed.
 * @param string $message Fixed failure label.
 * @throws RuntimeException When the condition fails.
 */
function pandatask_note_asset_metadata_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( esc_html( $message ) );
	}
}

/** Build a small valid PNG without GD.
 *
 * @return string PNG bytes.
 */
function pandatask_note_asset_metadata_png(): string {
	$pixel = pack( 'C4', 40, 70, 220, 255 );
	$chunk = static function ( string $type, string $data ): string {
		return pack( 'N', strlen( $data ) ) . $type . $data . pack( 'H*', hash( 'crc32b', $type . $data ) );
	};
	return "\x89PNG\r\n\x1a\n"
		. $chunk( 'IHDR', pack( 'N2C5', 1, 1, 8, 6, 0, 0, 0 ) )
		. $chunk( 'IDAT', gzcompress( "\0" . $pixel, 9 ) )
		. $chunk( 'IEND', '' );
}

/** Read the relevant synthetic note, link and revision state.
 *
 * @param int $note_id Note identity.
 * @param int $asset_id Asset identity.
 * @return array State used to prove failed writes are atomic.
 */
function pandatask_note_asset_metadata_state( int $note_id, int $asset_id ): array {
	$notes         = new NoteRepository();
	$assets        = new NoteAssetRepository();
	$note          = $notes->find_note( $note_id );
	$asset         = $assets->find_for_note( $note_id, $asset_id );
	$links         = $assets->list_for_note( $note_id );
	$history_count = $notes->revision_count( $note_id );
	pandatask_note_asset_metadata_assert( null !== $note && null !== $asset, 'Synthetic metadata test rows are missing.' );
	pandatask_note_asset_metadata_assert( ! NoteRepository::query_failed(), 'Could not read synthetic metadata test state.' );
	return array(
		'version'      => (int) $note['version'],
		'revisions'    => $history_count,
		'link_count'   => count( $links ),
		'current_alt'  => $links[0]['alt'] ?? null,
		'original_alt' => $asset['original_alt'],
		'capture_id'   => $asset['capture_id'],
		'capture_hash' => $asset['capture_hash'],
		'storage_key'  => $asset['storage_key'],
		'bytes'        => (int) $asset['bytes'],
	);
}

/** Get the status from an expected service error.
 *
 * @param mixed $value Service result.
 * @return int HTTP-compatible error status.
 */
function pandatask_note_asset_metadata_error_status( $value ): int {
	pandatask_note_asset_metadata_assert( is_wp_error( $value ), 'An invalid, stale, unauthorized, or historic metadata request unexpectedly succeeded.' );
	$data = $value->get_error_data();
	return (int) ( is_array( $data ) ? ( $data['status'] ?? 0 ) : 0 );
}

try {
	pandatask_note_asset_metadata_assert(
		defined( 'WP_CLI' ) && WP_CLI
		&& '1' === getenv( 'PANDATASK_SYNTHETIC_NATIVE_MCP_TEST' )
		&& defined( 'DB_NAME' ) && 'pandatask_test' === DB_NAME
		&& function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type()
		&& defined( 'PANDATASK_PROTECTED_MEDIA_DIR' )
		&& '/var/www/pandatask-protected' === rtrim( (string) PANDATASK_PROTECTED_MEDIA_DIR, '/' ),
		'Refusing metadata mutations outside the disposable local WordPress, database and protected-media fixture.'
	);
	pandatask_note_asset_metadata_assert( NoteAssetSchema::verify_schema(), 'Protected image metadata schema verification failed.' );
	$owner = get_user_by( 'login', 'pandatask_test_owner' );
	$other = get_user_by( 'login', 'pandatask_test_other' );
	pandatask_note_asset_metadata_assert( $owner instanceof WP_User && $other instanceof WP_User, 'Synthetic note metadata fixture users are missing.' );
	$original_roles = array_values( $owner->roles );
	if ( ! user_can( $owner, 'edit_posts' ) ) {
		$owner->set_role( 'author' );
	}
	$actor    = (int) $owner->ID;
	$other_id = (int) $other->ID;
	$suffix   = gmdate( 'YmdHis' ) . bin2hex( random_bytes( 4 ) );
	$writer   = new NoteWriter();
	$service  = new NoteAssetService();
	$notes    = new NoteRepository();
	$assets   = new NoteAssetRepository();
	$storage  = new NoteAssetStorage();
	$created  = $writer->capture(
		array(
			'capture_id'     => 'metadata-note-' . $suffix,
			'scope'          => 'private',
			'title'          => 'Synthetic metadata note ' . $suffix,
			'content'        => 'Metadata revision fixture.',
			'content_format' => 'plain',
		),
		$actor
	);
	pandatask_note_asset_metadata_assert( ! is_wp_error( $created ), 'Could not create the synthetic private note.' );
	$note_id = (int) $created['note']['id'];
	$png     = pandatask_note_asset_metadata_png();
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encode only the synthetic PNG for the private asset service fixture.
	$png_base64           = base64_encode( $png );
	$prefix               = DatabaseContext::getDbPrefix();
	$lock_name            = 'pandatask_dependency_graph_' . substr( md5( DB_NAME . ':' . $prefix ), 0, 32 );
	$second               = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
	$pending_gc           = array(
		'storage_key'        => null,
		'metadata_count'     => null,
		'lock_acquired'      => null,
		'pending_file_bytes' => null,
	);
	$probe_pending_upload = static function ( string $sql ) use ( &$pending_gc, $prefix, $second, $lock_name, $storage ): string {
		if ( ! str_starts_with( $sql, 'INSERT' ) || ! str_contains( $sql, $prefix . 'note_assets' ) ) {
			return $sql;
		}
		if ( 1 !== preg_match( '#[a-f0-9]{24}/[a-f0-9]{48}\.(?:png|jpg|webp)#', $sql, $matches ) ) {
			return $sql;
		}
		$pending_gc['storage_key']        = $matches[0];
		$pending_gc['metadata_count']     = (int) $second->get_var( $second->prepare( "SELECT COUNT(*) FROM {$prefix}note_assets WHERE storage_key = %s", $pending_gc['storage_key'] ) );
		$pending_gc['lock_acquired']      = (int) $second->get_var( $second->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );
		$pending_gc['pending_file_bytes'] = $storage->read( $pending_gc['storage_key'] );
		if ( 1 === $pending_gc['lock_acquired'] ) {
			$second->get_var( $second->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
		return $sql;
	};
	add_filter( 'query', $probe_pending_upload );
	try {
		$added = $service->add(
			$note_id,
			array(
				'expected_version' => 1,
				'asset_capture_id' => 'metadata-asset-' . $suffix,
				'content_base64'   => $png_base64,
				'filename'         => 'metadata.png',
				'alt'              => 'Original metadata alternative text',
				'kind'             => 'image',
			),
			$actor
		);
	} finally {
		remove_filter( 'query', $probe_pending_upload );
		$second->close();
	}
	pandatask_note_asset_metadata_assert( ! is_wp_error( $added ), 'Could not create the synthetic private image.' );
	pandatask_note_asset_metadata_assert(
		is_string( $pending_gc['storage_key'] ) && 0 === $pending_gc['metadata_count']
		&& 0 === $pending_gc['lock_acquired'] && $png === $pending_gc['pending_file_bytes'],
		'Collector could see a new zero-row upload without being blocked by the upload graph lock.'
	);
	$asset_id = (int) $added['asset']['id'];
	$initial  = pandatask_note_asset_metadata_state( $note_id, $asset_id );
	pandatask_note_asset_metadata_assert( 2 === $initial['version'] && 2 === $initial['revisions'] && 'Original metadata alternative text' === $initial['current_alt'], 'Asset capture did not create the expected initial metadata revision.' );

	$unicode_1000 = str_repeat( 'é', 1000 );
	$edited       = $service->update_metadata(
		$note_id,
		$asset_id,
		array(
			'expected_version' => 2,
			'alt'              => $unicode_1000,
		),
		$actor
	);
	pandatask_note_asset_metadata_assert(
		! is_wp_error( $edited ) && 3 === (int) $edited['note']['version'] && $unicode_1000 === $edited['asset']['alt']
		&& ! isset( $edited['asset']['capture_id'], $edited['asset']['capture_hash'], $edited['asset']['storage_key'], $edited['asset']['content_base64'] ),
		'Metadata edit did not accept 1000 Unicode characters and return a safe effective-asset receipt.'
	);
	$revision_two   = $notes->revision( $note_id, 2 );
	$revision_three = $notes->revision( $note_id, 3 );
	$old_snapshot   = is_array( $revision_two ) ? json_decode( $revision_two['snapshot_json'], true ) : null;
	$new_snapshot   = is_array( $revision_three ) ? json_decode( $revision_three['snapshot_json'], true ) : null;
	$new_alt        = $new_snapshot['assets'][0]['alt'] ?? null;
	pandatask_note_asset_metadata_assert(
		'asset_added' === ( $revision_two['event'] ?? '' )
		&& 'Original metadata alternative text' === ( $old_snapshot['assets'][0]['alt'] ?? null )
		&& 'asset_metadata_updated' === ( $revision_three['event'] ?? '' )
		&& $new_alt === $unicode_1000,
		'Full note history did not preserve old and new effective alternative text.'
	);

	$before_noop = pandatask_note_asset_metadata_state( $note_id, $asset_id );
	$noop        = $service->update_metadata(
		$note_id,
		$asset_id,
		array(
			'expected_version' => 3,
			'alt'              => $unicode_1000,
		),
		$actor
	);
	pandatask_note_asset_metadata_assert( ! is_wp_error( $noop ) && 3 === (int) $noop['note']['version'] && pandatask_note_asset_metadata_state( $note_id, $asset_id ) === $before_noop, 'Same effective alternative text did not retain the current version after its CAS check.' );

	$before_failures = pandatask_note_asset_metadata_state( $note_id, $asset_id );
	$too_long        = $service->update_metadata(
		$note_id,
		$asset_id,
		array(
			'expected_version' => 3,
			'alt'              => str_repeat( 'é', 1001 ),
		),
		$actor
	);
	$bad_utf8        = $service->update_metadata(
		$note_id,
		$asset_id,
		array(
			'expected_version' => 3,
			'alt'              => "bad\xC3\x28",
		),
		$actor
	);
	$stale           = $service->update_metadata(
		$note_id,
		$asset_id,
		array(
			'expected_version' => 2,
			'alt'              => 'Stale alt',
		),
		$actor
	);
	$denied          = $service->update_metadata(
		$note_id,
		$asset_id,
		array(
			'expected_version' => 3,
			'alt'              => 'Unauthorized alt',
		),
		$other_id
	);
	pandatask_note_asset_metadata_assert(
		400 === pandatask_note_asset_metadata_error_status( $too_long )
		&& 400 === pandatask_note_asset_metadata_error_status( $bad_utf8 )
		&& 409 === pandatask_note_asset_metadata_error_status( $stale )
		&& 403 === pandatask_note_asset_metadata_error_status( $denied )
		&& pandatask_note_asset_metadata_state( $note_id, $asset_id ) === $before_failures,
		'Invalid, stale or unauthorized metadata edits changed the current link or revision history.'
	);

	$cleared = $service->update_metadata(
		$note_id,
		$asset_id,
		array(
			'expected_version' => 3,
			'alt'              => '',
		),
		$actor
	);
	pandatask_note_asset_metadata_assert( ! is_wp_error( $cleared ) && 4 === (int) $cleared['note']['version'] && '' === $cleared['asset']['alt'], 'An empty alt value did not clear effective alternative text.' );
	$restored = $writer->restore_revision( $note_id, 2, array( 'expected_version' => 4 ), $actor );
	pandatask_note_asset_metadata_assert(
		! is_wp_error( $restored ) && 5 === (int) $restored['note']['version']
		&& 'Original metadata alternative text' === ( $restored['note']['assets'][0]['alt'] ?? null ),
		'Revision restore did not restore the earlier effective asset alternative text.'
	);

	$source_alt  = 'Published snapshot alternative text';
	$source_edit = $service->update_metadata(
		$note_id,
		$asset_id,
		array(
			'expected_version' => 5,
			'alt'              => $source_alt,
		),
		$actor
	);
	pandatask_note_asset_metadata_assert( ! is_wp_error( $source_edit ) && 6 === (int) $source_edit['note']['version'], 'Could not prepare the private source metadata for publication.' );
	$source_row           = $assets->find_for_note( $note_id, $asset_id );
	$bytes_before_publish = $storage->read( $source_row['storage_key'] );
	$published            = ( new NotePublisher() )->publish(
		$note_id,
		array(
			'expected_version' => 6,
			'capture_id'       => 'metadata-publish-' . $suffix,
			'board_name'       => 'asset_metadata_fixture',
		),
		$actor
	);
	pandatask_note_asset_metadata_assert( ! is_wp_error( $published ), 'Could not publish the synthetic note with current image metadata.' );
	$published_note     = $published['note'];
	$published_asset    = $published_note['assets'][0] ?? array();
	$published_asset_id = (int) ( $published_asset['id'] ?? 0 );
	$published_row      = $assets->find_for_note( (int) $published_note['id'], $published_asset_id );
	pandatask_note_asset_metadata_assert(
		$published_asset_id > 0 && $published_asset_id !== $asset_id
		&& ( $published_asset['alt'] ?? null ) === $source_alt
		&& $source_row['storage_key'] === $published_row['storage_key']
		&& $source_row['capture_id'] !== $published_row['capture_id']
		&& $source_row['capture_hash'] !== $published_row['capture_hash']
		&& $bytes_before_publish === $storage->read( $source_row['storage_key'] ),
		'Publication did not clone effective alt into independent metadata while retaining the same immutable bytes.'
	);
	$changed_source              = $service->update_metadata(
		$note_id,
		$asset_id,
		array(
			'expected_version' => 6,
			'alt'              => 'Changed after publication',
		),
		$actor
	);
	$published_after_source_edit = $assets->find_for_note( (int) $published_note['id'], $published_asset_id );
	$source_after_edit           = $assets->find_for_note( $note_id, $asset_id );
	pandatask_note_asset_metadata_assert(
		! is_wp_error( $changed_source )
		&& 'Changed after publication' === $source_after_edit['alt']
		&& $source_alt === $published_after_source_edit['alt']
		&& $initial['original_alt'] === $source_after_edit['original_alt']
		&& $initial['capture_id'] === $source_after_edit['capture_id']
		&& $initial['capture_hash'] === $source_after_edit['capture_hash']
		&& $initial['storage_key'] === $source_after_edit['storage_key']
		&& $bytes_before_publish === $storage->read( $source_after_edit['storage_key'] ),
		'Private edits changed immutable capture data or altered the published alternative text.'
	);

	$removed = $service->remove( $note_id, $asset_id, array( 'expected_version' => 7 ), $actor );
	pandatask_note_asset_metadata_assert( ! is_wp_error( $removed ) && 8 === (int) $removed['note']['version'], 'Could not detach the synthetic historic asset.' );
	$before_historic_edit = pandatask_note_asset_metadata_state( $note_id, $asset_id );
	$historic             = $service->update_metadata(
		$note_id,
		$asset_id,
		array(
			'expected_version' => 8,
			'alt'              => 'Historic edit',
		),
		$actor
	);
	pandatask_note_asset_metadata_assert(
		404 === pandatask_note_asset_metadata_error_status( $historic )
		&& pandatask_note_asset_metadata_state( $note_id, $asset_id ) === $before_historic_edit
		&& $bytes_before_publish === $storage->read( $source_row['storage_key'] ),
		'Detached historic metadata was editable or its bytes/history changed.'
	);

	if ( $original_roles ) {
		$owner->set_role( (string) $original_roles[0] );
		foreach ( array_slice( $original_roles, 1 ) as $restore_role ) {
			$owner->add_role( (string) $restore_role );
		}
	}
	echo "Notes asset metadata integration checks passed\n";
} catch ( Throwable $exception ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Fixed WP-CLI fixture diagnostics belong on STDERR.
	fwrite( STDERR, 'Notes asset metadata integration failed: ' . esc_html( $exception->getMessage() ) . "\n" );
	exit( 1 );
}
