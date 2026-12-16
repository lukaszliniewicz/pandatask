<?php
/**
 * Real-filesystem checks for per-database note-asset storage namespaces.
 *
 * @package Pandatask
 */

declare(strict_types=1);

use Pandatask\Infrastructure\Media\NoteAssetStorage;
use Pandatask\Infrastructure\Persistence\DatabaseContext;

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

function __( string $text, string $domain = '' ): string {
	unset( $domain );
	return $text;
}

function wp_unslash( string $value ): string {
	return stripslashes( $value );
}

function apply_filters( string $name, mixed $value ): mixed {
	return 'pandatask_protected_media_dir' === $name ? $GLOBALS['asset_storage_test_root'] : $value;
}

function wp_upload_dir( mixed $time = null, bool $create = true ): array {
	return array( 'basedir' => $GLOBALS['asset_storage_test_public'] . '/site/wp-content/uploads' );
}

function wp_mkdir_p( string $path ): bool {
	return is_dir( $path ) || mkdir( $path, 0750, true );
}

function pandatask_storage_isolation_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	++$GLOBALS['asset_storage_test_checks'];
}

function pandatask_storage_isolation_remove_tree( string $path ): void {
	$scratch = (string) $GLOBALS['asset_storage_test_scratch'];
	if ( $path !== $scratch && ! str_starts_with( $path, $scratch . '/' ) ) {
		throw new RuntimeException( 'Refusing cleanup outside the unique storage-test directory.' );
	}
	if ( is_link( $path ) || is_file( $path ) ) {
		unlink( $path );
		return;
	}
	if ( ! is_dir( $path ) ) {
		return;
	}
	foreach ( new DirectoryIterator( $path ) as $entry ) {
		if ( $entry->isDot() ) {
			continue;
		}
		pandatask_storage_isolation_remove_tree( $entry->getPathname() );
	}
	rmdir( $path );
}

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

define( 'DB_HOST', 'notes-storage-isolation.example' );
define( 'DB_NAME', 'notes_storage_isolation' );
$wpdb = new class() {
	public string $prefix = 'wp_2_';
};

$scratch_base = '/tmp/pandatask-notes-storage-isolation-01a14092';
if ( is_link( $scratch_base ) || ( ! is_dir( $scratch_base ) && ! mkdir( $scratch_base, 0700, true ) ) ) {
	throw new RuntimeException( 'Could not create the designated isolated scratch parent.' );
}
$scratch = $scratch_base . '/run-' . bin2hex( random_bytes( 8 ) );
if ( ! mkdir( $scratch, 0700 ) || ! mkdir( $scratch . '/public/site/wp-content/uploads', 0700, true ) ) {
	throw new RuntimeException( 'Could not create the isolated storage-test fixture.' );
}
define( 'ABSPATH', $scratch . '/public/site/' );
define( 'WP_CONTENT_DIR', $scratch . '/public/site/wp-content' );
$GLOBALS['asset_storage_test_scratch'] = $scratch;
$GLOBALS['asset_storage_test_public']  = $scratch . '/public';
$GLOBALS['asset_storage_test_root']    = $scratch . '/protected';
$GLOBALS['asset_storage_test_checks']  = 0;

$storage = new NoteAssetStorage();
$png     = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL/nwAAAABJRU5ErkJggg==' );

try {
	$prefix_a    = DatabaseContext::getDbPrefix();
	$namespace_a = substr( hash( 'sha256', DB_HOST . ':' . DB_NAME . ':' . $prefix_a ), 0, 24 );
	$asset_a     = $storage->write( $png, 'image/png' );
	pandatask_storage_isolation_assert(
		is_array( $asset_a ) && $namespace_a === explode( '/', $asset_a['storage_key'] )[0]
		&& preg_match( '/^[a-f0-9]{24}\/[a-f0-9]{48}\.png$/D', $asset_a['storage_key'] )
		&& strlen( $asset_a['storage_key'] ) <= 80,
		'New storage key did not encode the expected database namespace within the 80-character column.'
	);
	$path_a = $GLOBALS['asset_storage_test_root'] . '/notes/' . $asset_a['storage_key'];
	pandatask_storage_isolation_assert(
		$png === $storage->read( $asset_a['storage_key'] )
		&& 0640 === ( fileperms( $path_a ) & 0777 )
		&& 0750 === ( fileperms( dirname( $path_a ) ) & 0777 ),
		'Namespaced bytes or directory/file permissions were incorrect.'
	);

	$wpdb->prefix = 'wp_';
	$prefix_b     = DatabaseContext::getDbPrefix();
	$namespace_b  = substr( hash( 'sha256', DB_HOST . ':' . DB_NAME . ':' . $prefix_b ), 0, 24 );
	pandatask_storage_isolation_assert( $namespace_a !== $namespace_b, 'Database table prefixes did not produce distinct namespaces.' );
	$empty = $storage->managed_keys();
	pandatask_storage_isolation_assert( is_array( $empty ) && array() === $empty['keys'] && $empty['done'], 'A missing current namespace was not an empty managed-key page.' );
	pandatask_storage_isolation_assert(
		false === $storage->delete_managed( $asset_a['storage_key'] )
		&& false === $storage->discard_created( $asset_a['storage_key'] )
		&& $png === $storage->read( $asset_a['storage_key'] ),
		'Current database removed or could not read a foreign-namespace asset.'
	);

	$asset_b1 = $storage->write( $png, 'image/png' );
	$asset_b2 = $storage->write( $png, 'image/png' );
	pandatask_storage_isolation_assert(
		is_array( $asset_b1 ) && is_array( $asset_b2 )
		&& $namespace_b === explode( '/', $asset_b1['storage_key'] )[0]
		&& $namespace_b === explode( '/', $asset_b2['storage_key'] )[0],
		'New writes did not use only the current database namespace.'
	);
	$page_one = $storage->managed_keys( '', 1 );
	$page_two = is_array( $page_one ) && is_string( $page_one['next_cursor'] ) ? $storage->managed_keys( $page_one['next_cursor'], 1 ) : new WP_Error( 'missing_cursor', 'Missing cursor.' );
	$page_keys = is_array( $page_one ) && is_array( $page_two ) ? array_merge( $page_one['keys'], $page_two['keys'] ) : array();
	$expected_page_keys = array( $asset_b1['storage_key'], $asset_b2['storage_key'] );
	sort( $page_keys, SORT_STRING );
	sort( $expected_page_keys, SORT_STRING );
	pandatask_storage_isolation_assert(
		is_array( $page_one ) && ! $page_one['done'] && 1 === count( $page_one['keys'] )
		&& is_array( $page_two ) && $page_two['done'] && 1 === count( $page_two['keys'] )
		&& $page_keys === $expected_page_keys,
		'Current-namespace key pagination did not return both files exactly once.'
	);
	pandatask_storage_isolation_assert(
		is_wp_error( $storage->managed_keys( $asset_a['storage_key'], 1 ) )
		&& is_wp_error( $storage->managed_keys( str_repeat( 'a', 64 ) . '.png', 1 ) )
		&& is_wp_error( $storage->managed_keys( '../invalid', 1 ) ),
		'Legacy, foreign or malformed cursors were accepted.'
	);

	$legacy = bin2hex( random_bytes( 32 ) ) . '.png';
	file_put_contents( $GLOBALS['asset_storage_test_root'] . '/notes/' . $legacy, $png );
	chmod( $GLOBALS['asset_storage_test_root'] . '/notes/' . $legacy, 0640 );
	$legacy_page = $storage->managed_keys();
	pandatask_storage_isolation_assert(
		$png === $storage->read( $legacy ) && false === $storage->delete_managed( $legacy )
		&& false === $storage->discard_created( $legacy ) && $png === $storage->read( $legacy )
		&& is_array( $legacy_page ) && ! in_array( $legacy, $legacy_page['keys'], true ),
		'Legacy flat asset was not kept readable and excluded from collection.'
	);

	pandatask_storage_isolation_assert(
		is_wp_error( $storage->read( '../' . $asset_a['storage_key'] ) )
		&& is_wp_error( $storage->read( '/etc/passwd' ) )
		&& is_wp_error( $storage->delete_managed( '../' . $asset_b1['storage_key'] ) )
		&& is_wp_error( $storage->discard_created( '../' . $asset_b1['storage_key'] ) ),
		'Traversal or absolute storage keys were accepted.'
	);

	$outside = $scratch . '/public/outside.png';
	file_put_contents( $outside, $png );
	$symlink_name = bin2hex( random_bytes( 24 ) ) . '.png';
	$symlink_key  = $namespace_b . '/' . $symlink_name;
	symlink( $outside, $GLOBALS['asset_storage_test_root'] . '/notes/' . $symlink_key );
	$symlink_page = $storage->managed_keys();
	pandatask_storage_isolation_assert(
		is_wp_error( $storage->read( $symlink_key ) ) && is_wp_error( $storage->delete_managed( $symlink_key ) )
		&& is_wp_error( $storage->discard_created( $symlink_key ) )
		&& $png === file_get_contents( $outside ) && is_array( $symlink_page ) && ! in_array( $symlink_key, $symlink_page['keys'], true ),
		'Symlinked asset was read, collected, or modified its target.'
	);

	$linked_namespace = str_repeat( 'b', 24 );
	$linked_directory = $scratch . '/linked-namespace';
	mkdir( $linked_directory, 0750 );
	symlink( $linked_directory, $GLOBALS['asset_storage_test_root'] . '/notes/' . $linked_namespace );
	$linked_key = $linked_namespace . '/' . bin2hex( random_bytes( 24 ) ) . '.png';
	pandatask_storage_isolation_assert( is_wp_error( $storage->read( $linked_key ) ), 'A symlinked foreign namespace directory was followed.' );

	pandatask_storage_isolation_assert( true === $storage->discard_created( $asset_b1['storage_key'] ), 'Current-namespace discard did not remove its own file.' );
	pandatask_storage_isolation_assert( is_wp_error( $storage->read( $asset_b1['storage_key'] ) ), 'Discarded current-namespace bytes remained readable.' );
	pandatask_storage_isolation_assert( true === $storage->delete_managed( $asset_b2['storage_key'] ), 'Current-namespace managed deletion did not remove its own file.' );
	pandatask_storage_isolation_assert( is_wp_error( $storage->read( $asset_b2['storage_key'] ) ), 'Deleted current-namespace bytes remained readable.' );
	pandatask_storage_isolation_assert( $png === $storage->read( $asset_a['storage_key'] ) && $png === $storage->read( $legacy ), 'Own cleanup damaged foreign or legacy bytes.' );
	$expected_namespace = substr( hash( 'sha256', DB_HOST . ':' . DB_NAME . ':' . $prefix_b ), 0, 24 );
	pandatask_storage_isolation_assert( $namespace_b === $expected_namespace, 'Namespace did not include the server-owned database identity and table prefix.' );
	$maximum_key = $namespace_b . '/' . str_repeat( 'a', 48 ) . '.webp';
	pandatask_storage_isolation_assert( 78 === strlen( $maximum_key ) && 80 >= strlen( $maximum_key ), 'Longest allowed key exceeded the database storage_key width.' );
	$checks = (int) $GLOBALS['asset_storage_test_checks'];
} finally {
	pandatask_storage_isolation_remove_tree( $scratch );
}

echo "notes-storage-isolation: {$checks} checks passed\n";
