<?php
/**
 * Synthetic private image boundary checks; no WordPress database or live files.
 *
 * @package Pandatask
 */

declare(strict_types=1);

final class WP_Error {
	public function __construct( public string $code, public string $message, public array $data = array() ) {}
	public function get_error_code(): string {
		return $this->code;
	}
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

$scratch_parent = sys_get_temp_dir() . '/pandatask-note-assets';
if ( ! is_dir( $scratch_parent ) && ! mkdir( $scratch_parent, 0700, true ) ) {
	throw new RuntimeException( 'Scratch unavailable.' );
}
$scratch = $scratch_parent . '/run-' . bin2hex( random_bytes( 6 ) );
mkdir( $scratch, 0700 );
mkdir( $scratch . '/public/site/wp-content/uploads', 0700, true );
define( 'ABSPATH', $scratch . '/public/site/' );
define( 'WP_CONTENT_DIR', $scratch . '/public/site/wp-content' );
define( 'ARRAY_A', 'ARRAY_A' );
$GLOBALS['asset_test_root'] = $scratch . '/protected';
$wpdb = new class() {
	public string $prefix = 'test_';
	public string $last_error = '';
	public ?array $asset_capture = null;
	public bool $lookup_error = false;
	public bool $revoked = false;
	public function prepare( string $sql, mixed ...$args ): string {
		return sprintf( $sql, ...$args );
	}
	public function get_row( string $sql, string $output ): ?array {
		if ( str_contains( $sql, 'FROM test_pandat69_note_assets' ) ) {
			$this->last_error = $this->lookup_error ? 'synthetic lookup failure' : '';
			return $this->lookup_error ? null : $this->asset_capture;
		}
		if ( str_contains( $sql, 'FROM test_pandat69_notes' ) ) {
			$this->last_error = '';
			return array( 'id' => 3, 'scope' => 'private', 'owner_user_id' => $this->revoked ? 8 : 7, 'board_name' => 'user_7' );
		}
		return null;
	}
};

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

use Pandatask\Application\Note\NoteAssetService;
use Pandatask\Infrastructure\Media\NoteAssetStorage;

$checks = 0;
$check = static function ( bool $condition, string $message ) use ( &$checks ): void {
	++$checks;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};

$storage = new NoteAssetStorage();
$png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL/nwAAAABJRU5ErkJggg==' );
$valid = $storage->validate_blob( $png, '../Screenshot.HTML', 'A sample', 'screenshot' );
$check( is_array( $valid ) && 'image/png' === $valid['mime_type'] && 1 === $valid['width'] && 'Screenshot.png' === $valid['filename'], 'Detected image MIME and safe basename.' );
$check( is_wp_error( $storage->validate_blob( '<svg xmlns="http://www.w3.org/2000/svg"/>', 'x.svg' ) ), 'SVG rejected.' );
$check( is_wp_error( $storage->validate_blob( str_repeat( 'x', NoteAssetStorage::MAX_BYTES + 1 ) ) ), 'Oversized bytes rejected.' );
$check( is_wp_error( $storage->validate_blob( $png, 'x.png', '', 'document' ) ), 'Non-image kind rejected.' );
$check( is_wp_error( $storage->validate_blob( $png, 'x.png', str_repeat( 'a', 1001 ) ) ), 'Long alt rejected.' );
$check( is_wp_error( $storage->read( '../' . str_repeat( 'a', 64 ) . '.png' ) ), 'Traversal key rejected.' );
$check( is_wp_error( $storage->read( '/etc/passwd' ) ), 'Absolute key rejected.' );

$GLOBALS['asset_test_root'] = ABSPATH . 'wp-content/uploads/note-assets';
$check( is_wp_error( $storage->write( $png, 'image/png' ) ) && ! is_dir( $GLOBALS['asset_test_root'] ), 'Public configured root rejected before directory creation.' );
$GLOBALS['asset_test_root'] = '';
$default_saved = $storage->write( $png, 'image/png' );
$check( is_array( $default_saved ) && isset( $default_saved['storage_key'] ) && $png === $storage->read( $default_saved['storage_key'] ) && is_file( $scratch . '/public/.pandatask-media/index.php' ) && is_file( $scratch . '/public/.pandatask-media/.htaccess' ), 'Missing private-root configuration uses the shared default outside WordPress, with deny guards.' );
$_SERVER['DOCUMENT_ROOT'] = $scratch . '/public';
$GLOBALS['asset_test_root'] = $scratch . '/public/beside-wordpress';
$check( is_wp_error( $storage->write( $png, 'image/png' ) ) && ! is_dir( $GLOBALS['asset_test_root'] ), 'A directory beside subdirectory WordPress is still rejected inside the web document root.' );
$GLOBALS['asset_test_root'] = $scratch . '/protected';

$saved = $storage->write( $png, 'image/png' );
$saved_parts = is_array( $saved ) ? explode( '/', $saved['storage_key'] ) : array();
$expected_namespace = substr( hash( 'sha256', ( defined( 'DB_HOST' ) ? (string) constant( 'DB_HOST' ) : '' ) . ':' . ( defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : '' ) . ':test_pandat69_' ), 0, 24 );
$check( $expected_namespace === $saved_parts[0], 'Database namespace uses server identity and tolerates absent pure-fixture identity constants.' );
$check( is_array( $saved ) && 80 >= strlen( $saved['storage_key'] ) && preg_match( '/^[a-f0-9]{24}\/[a-f0-9]{48}\.png$/D', $saved['storage_key'] ), 'Opaque namespaced cryptographic storage key fits the database column.' );
$check( $png === $storage->read( $saved['storage_key'] ), 'Immutable original bytes read.' );
$mode = fileperms( $scratch . '/protected/notes/' . $saved['storage_key'] ) & 0777;
$check( 0640 === $mode, 'Protected file mode.' );
$check( 0750 === ( fileperms( $scratch . '/protected/notes/' . $saved_parts[0] ) & 0777 ), 'Protected namespace directory mode.' );
$check( 0750 === ( fileperms( $scratch . '/protected/notes' ) & 0777 ), 'Protected note directory mode.' );

$row = $valid + array( 'id' => 8, 'capture_id' => 'private-key', 'capture_hash' => 'secret', 'storage_key' => $saved['storage_key'], 'created_at' => '2026-10-06 09:00:00', 'created_by' => 7 );
$projected = NoteAssetService::project_assets( array( $row ), 3 )[0];
$check( ! isset( $projected['storage_key'], $projected['capture_id'], $projected['capture_hash'], $projected['created_by'] ), 'DTO excludes private storage and capture fields.' );
$check( str_contains( $projected['download_url'], '/notes/3/assets/8/content?_wpnonce=nonce-for-test' ), 'URL generated with current nonce.' );

$service = new NoteAssetService();
$GLOBALS['asset_test_root'] = $scratch . '/untouched';
$forbidden = $service->add( 3, array( 'expected_version' => 1, 'asset_capture_id' => 'sample-key', 'content_base64' => 'invalid!' ), 8 );
$check( is_wp_error( $forbidden ) && 403 === $forbidden->get_error_data()['status'] && ! is_dir( $GLOBALS['asset_test_root'] ), 'Write permission checked before upload parsing or storage.' );
$invalid = $service->add( 3, array( 'expected_version' => 1, 'asset_capture_id' => 'sample-key', 'content_base64' => 'invalid!' ), 7 );
$check( is_wp_error( $invalid ) && 400 === $invalid->get_error_data()['status'], 'Invalid base64 rejected.' );
$oversize = $service->add( 3, array( 'expected_version' => 1, 'asset_capture_id' => 'sample-key', 'content_base64' => str_repeat( 'A', 6990512 ) ), 7 );
$check( is_wp_error( $oversize ) && 413 === $oversize->get_error_data()['status'], 'Oversized base64 rejected before decode.' );
$extra = $service->add( 3, array( 'expected_version' => 1, 'asset_capture_id' => 'sample-key', 'content_base64' => 'invalid!', 'unexpected' => true ), 7 );
$check( is_wp_error( $extra ) && 400 === $extra->get_error_data()['status'], 'Add rejects unknown fields.' );
$bad_filter = $service->get( 3, 8, array( 'include_content' => 'yes' ), 7 );
$check( is_wp_error( $bad_filter ) && 400 === $bad_filter->get_error_data()['status'], 'Get rejects unrecognized include-content value.' );
$extra_remove = $service->remove( 3, 8, array( 'expected_version' => 1, 'unexpected' => true ), 7 );
$check( is_wp_error( $extra_remove ) && 400 === $extra_remove->get_error_data()['status'], 'Remove rejects unknown fields.' );
$version_method = new ReflectionMethod( NoteAssetService::class, 'version' );
$check( 1 === $version_method->invoke( null, array( 'expected_version' => '1' ) ), 'Safe JSON numeric version accepted.' );
$check( is_wp_error( $version_method->invoke( null, array( 'expected_version' => '9007199254740992' ) ) ), 'Unsafe JSON numeric version rejected.' );
$GLOBALS['asset_test_root'] = $scratch . '/protected';

$recover = new ReflectionMethod( NoteAssetService::class, 'recover_failed_add' );
$postcommit_failure = new WP_Error( 'postcommit_read', 'No receipt.', array( 'status' => 403 ) );
$persisted = $storage->write( $png, 'image/png' );
$wpdb->asset_capture = array( 'id' => 9, 'storage_key' => $persisted['storage_key'], 'capture_hash' => 'saved-digest' );
$wpdb->revoked = true;
$after_commit = $recover->invoke( $service, 3, 'sample-key', 'saved-digest', 7, $persisted['storage_key'], $postcommit_failure );
$check( is_wp_error( $after_commit ) && 403 === $after_commit->get_error_data()['status'] && $png === $storage->read( $persisted['storage_key'] ), 'Postcommit read denial retains referenced bytes and leaks no receipt.' );
$wpdb->revoked = false;
$wpdb->asset_capture = null;
$wpdb->lookup_error = true;
$unknown = $storage->write( $png, 'image/png' );
$lookup_failure = $recover->invoke( $service, 3, 'sample-key', 'saved-digest', 7, $unknown['storage_key'], $postcommit_failure );
$check( $postcommit_failure === $lookup_failure && $png === $storage->read( $unknown['storage_key'] ), 'Uncertain lookup retains newly created bytes.' );
$wpdb->lookup_error = false;
$wpdb->asset_capture = array( 'id' => 9, 'storage_key' => $persisted['storage_key'], 'capture_hash' => 'other-digest' );
$twin = $storage->write( $png, 'image/png' );
$race = $recover->invoke( $service, 3, 'sample-key', 'saved-digest', 7, $twin['storage_key'], $postcommit_failure );
$check( is_wp_error( $race ) && 409 === $race->get_error_data()['status'] && is_wp_error( $storage->read( $twin['storage_key'] ) ), 'Competing capture preserves its bytes but discards this request’s unreferenced file.' );
$wpdb->asset_capture = null;
$absent = $storage->write( $png, 'image/png' );
$result_absent = $recover->invoke( $service, 3, 'sample-key', 'saved-digest', 7, $absent['storage_key'], $postcommit_failure );
$check( $postcommit_failure === $result_absent && is_wp_error( $storage->read( $absent['storage_key'] ) ), 'Confirmed absent capture discards only its new file.' );
$storage->discard_created( $persisted['storage_key'] );
$storage->discard_created( $unknown['storage_key'] );

$saved_discard = $storage->discard_created( $saved['storage_key'] );
$check( true === $saved_discard, 'Current namespace discard reports its own file removal.' );
$check( is_wp_error( $storage->read( $saved['storage_key'] ) ), 'New file can be removed on failed transaction.' );
$symlink_root = $scratch . '/symlink-protected';
mkdir( $symlink_root, 0750 );
symlink( $scratch . '/public/site/wp-content/uploads', $symlink_root . '/notes' );
$GLOBALS['asset_test_root'] = $symlink_root;
$check( is_wp_error( $storage->write( $png, 'image/png' ) ), 'Symlinked notes directory rejected.' );

unlink( $symlink_root . '/notes' );
rmdir( $symlink_root );
foreach ( array( 'index.php', '.htaccess', 'web.config' ) as $guard_file ) {
	if ( is_file( $scratch . '/protected/' . $guard_file ) ) {
		unlink( $scratch . '/protected/' . $guard_file );
	}
}
rmdir( $scratch . '/protected/notes/' . $saved_parts[0] );
rmdir( $scratch . '/protected/notes' );
rmdir( $scratch . '/protected' );
$remove_tree = static function ( string $path ) use ( &$remove_tree ): void {
	if ( is_file( $path ) || is_link( $path ) ) {
		unlink( $path );
		return;
	}
	if ( ! is_dir( $path ) ) {
		return;
	}
	foreach ( scandir( $path ) ?: array() as $entry ) {
		if ( '.' !== $entry && '..' !== $entry ) {
			$remove_tree( $path . '/' . $entry );
		}
	}
	rmdir( $path );
};
$remove_tree( $scratch . '/public/.pandatask-media' );
rmdir( $scratch . '/public/site/wp-content/uploads' );
rmdir( $scratch . '/public/site/wp-content' );
rmdir( $scratch . '/public/site' );
rmdir( $scratch . '/public' );
rmdir( $scratch );
echo "notes-assets: {$checks} checks passed\n";
