<?php
/**
 * One storage rule for protected files (O-07, SA-01): the configured root
 * when set, otherwise the shared default beside WordPress, refused inside
 * the web root, with deny guards. No live database.
 *
 * Run with: php tests/protected-storage.php
 */
declare(strict_types=1);

namespace Pandatask\Infrastructure\Persistence {
	final class DatabaseContext {
		public static function getDbPrefix(): string { return 'wp_pandat69_'; }
	}

	final class TaskRepository {
		public function findById( $id ) {
			return $GLOBALS['protected_storage_tasks'][ $id ] ?? null;
		}
	}
}

namespace Pandatask\Infrastructure\Media {
	// Windows drive paths cannot exist on this host, so map a drive
	// letter onto a fixture directory and resolve the rest for real.
	// Every other path delegates to the genuine realpath.
	function realpath( $path ) {
		$path = str_replace( '\\', '/', (string) $path );
		if ( 1 === preg_match( '#^[A-Za-z]:(/|$)#', $path ) ) {
			$drive_root = (string) ( $GLOBALS['protected_storage_drive_root'] ?? '' );
			if ( '' === $drive_root ) {
				return false;
			}
			$mapped = \realpath( $drive_root . substr( $path, 2 ) );
			return false === $mapped ? false : substr( $path, 0, 2 ) . str_replace( '\\', '/', $mapped );
		}
		return \realpath( $path );
	}
}

namespace {
	final class WP_Error {
		public function __construct( public string $code, public string $message = '', public array $data = array() ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_data(): array { return $this->data; }
	}

	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
	function __( string $value, string $domain = '' ): string { return $value; }
	function apply_filters( string $name, mixed $value ): mixed {
		if ( 'pandatask_protected_media_dir' === $name ) {
			return $GLOBALS['protected_storage_override'] ?? $value;
		}
		return $value;
	}
	function wp_upload_dir( mixed $time = null, bool $create = false ): array {
		return array( 'basedir' => ABSPATH . 'uploads', 'error' => false );
	}
	function wp_mkdir_p( string $path ): bool { return is_dir( $path ) || mkdir( $path, 0750, true ); }
	function wp_unslash( mixed $value ): mixed { return is_string( $value ) ? stripslashes( $value ) : $value; }
	function sanitize_text_field( string $value ): string { return trim( $value ); }
	function sanitize_file_name( string $name ): string { return trim( preg_replace( '/[^a-zA-Z0-9._-]/', '-', $name ), '.-' ); }
	function trailingslashit( string $path ): string { return rtrim( $path, '/' ) . '/'; }
	function get_option( string $key, mixed $default = false ): mixed { return $GLOBALS['protected_storage_options'][ $key ] ?? $default; }
	function update_option( string $key, mixed $value, ?bool $autoload = null ): bool {
		$GLOBALS['protected_storage_options'][ $key ] = $value;
		return true;
	}
	function delete_option( string $key ): bool {
		unset( $GLOBALS['protected_storage_options'][ $key ] );
		return true;
	}
	function get_attached_file( int $id ): string|false { return $GLOBALS['protected_storage_sources'][ $id ] ?? false; }
	function wp_generate_password( int $length, bool $special = false, bool $extra = false ): string { return 'fixture' . ++$GLOBALS['protected_storage_key_count']; }
	function get_post_mime_type( int $id ): string { return 'text/plain'; }
	function wp_basename( string $path ): string { return basename( $path ); }
	function size_format( int|float $size ): string { return (string) $size; }
	function sanitize_key( string $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
	function wp_normalize_path( string $path ): string { return str_replace( '\\', '/', $path ); }
	function wp_get_upload_dir(): array { return array( 'basedir' => ABSPATH . 'uploads', 'error' => false ); }
	function current_user_can( string $capability ): bool { unset( $capability ); return ! empty( $GLOBALS['protected_storage_admin'] ); }
	function esc_html( string $value ): string { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
	function esc_html__( string $value, string $domain = '' ): string { unset( $domain ); return $value; }

	$checks = 0;
	function protected_storage_check( bool $condition, string $label ): void {
		if ( ! $condition ) {
			throw new RuntimeException( $label );
		}
		$GLOBALS['checks']++;
	}

	function protected_storage_remove_tree( string $path ): void {
		if ( is_link( $path ) || is_file( $path ) ) {
			unlink( $path );
			return;
		}
		if ( ! is_dir( $path ) ) {
			return;
		}
		foreach ( scandir( $path ) ?: array() as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				protected_storage_remove_tree( $path . '/' . $entry );
			}
		}
		rmdir( $path );
	}

	$scratch = sys_get_temp_dir() . '/pandatask-protected-storage-' . bin2hex( random_bytes( 8 ) );
	mkdir( $scratch . '/public', 0755, true );
	define( 'ABSPATH', $scratch . '/public/' );
	define( 'WP_CONTENT_DIR', $scratch . '/public/wp-content' );
	unset( $_SERVER['DOCUMENT_ROOT'] );
	$GLOBALS['protected_storage_override'] = '';
	$GLOBALS['protected_storage_options']  = array();
	$GLOBALS['protected_storage_sources']  = array();
	$GLOBALS['protected_storage_tasks']    = array();
	$GLOBALS['protected_storage_key_count'] = 0;
	$source = $scratch . '/source.txt';
	file_put_contents( $source, 'private fixture' );
	$GLOBALS['protected_storage_sources'][9] = $source;

	require dirname( __DIR__ ) . '/src/Infrastructure/Media/ProtectedStorage.php';
	require dirname( __DIR__ ) . '/src/Infrastructure/Media/NoteAssetStorage.php';
	require dirname( __DIR__ ) . '/src/Infrastructure/Media/ProtectedAttachmentService.php';

	use Pandatask\Infrastructure\Media\NoteAssetStorage;
	use Pandatask\Infrastructure\Media\ProtectedAttachmentService;
	use Pandatask\Infrastructure\Media\ProtectedStorage;

	try {
		$default_root = $scratch . '/.pandatask-media';
		protected_storage_check( $default_root === ProtectedStorage::root(), 'Unconfigured root is the shared default beside WordPress.' );
		protected_storage_check( $default_root . '/notes' !== ProtectedStorage::root(), 'Both services share the one root.' );

		$status = ProtectedStorage::status();
		protected_storage_check( false === $status['configured'] && true === $status['usable'] && false === $status['inside_web_root'], 'Unconfigured default reports usable and outside the web root.' );
		protected_storage_check( "define( 'PANDATASK_PROTECTED_MEDIA_DIR', '" . $default_root . "' );" === ProtectedStorage::suggested_config_line(), 'Suggested wp-config line names the default directory.' );

		// Inside the web root is refused.
		$GLOBALS['protected_storage_override'] = $scratch . '/public/inside';
		$inside_status = ProtectedStorage::status();
		protected_storage_check( true === $inside_status['configured'] && true === $inside_status['inside_web_root'] && false === $inside_status['usable'], 'Configured root inside WordPress is unusable.' );
		$directory = new ReflectionMethod( NoteAssetStorage::class, 'directory' );
		$directory->setAccessible( true );
		$storage = new NoteAssetStorage();
		$refused = $directory->invoke( $storage, true );
		protected_storage_check( is_wp_error( $refused ) && 'Image storage is not set up yet; ask your site administrator' === $refused->get_error_message() && ! is_dir( $scratch . '/public/inside' ), 'Note storage inside the web root fails with the administrator prompt and creates nothing.' );

		// Explicit configured root outside the web root still works, as on IARF.
		$configured_root = $scratch . '/private-media';
		$GLOBALS['protected_storage_override'] = $configured_root;
		protected_storage_check( $configured_root === ProtectedStorage::root() && true === ProtectedStorage::status()['configured'], 'Configured root wins over the default.' );
		$notes_dir = $directory->invoke( $storage, true );
		protected_storage_check( $configured_root . '/notes' === $notes_dir && is_file( $configured_root . '/index.php' ) && is_file( $configured_root . '/.htaccess' ) && is_file( $configured_root . '/web.config' ), 'Configured root gets note storage and deny guards.' );
		file_put_contents( $configured_root . '/index.php', 'custom guard' );
		protected_storage_check( true === ProtectedStorage::ensure_guards( $configured_root ) && 'custom guard' === file_get_contents( $configured_root . '/index.php' ), 'Guards never overwrite an existing file.' );

		// Unconfigured: note images and task attachments both land in the default.
		$GLOBALS['protected_storage_override'] = '';
		$default_notes = $directory->invoke( $storage, true );
		protected_storage_check( $default_root . '/notes' === $default_notes, 'Note storage uses the default when unconfigured.' );

		$GLOBALS['protected_storage_tasks'][1] = (object) array(
			'attachment_type'    => 'file',
			'attachment_post_id' => 9,
			'attachment_filename' => 'private.txt',
		);
		$sync = ProtectedAttachmentService::syncTask( 1 );
		$registry = $GLOBALS['protected_storage_options'][ ProtectedAttachmentService::OPTION_PREFIX . '1' ] ?? array();
		protected_storage_check( is_array( $sync ) && true === ( $sync['protected'] ?? false ) && ! empty( $registry['key'] ) && is_file( $default_root . '/' . $registry['key'] ), 'Task attachment lands in the same default root.' );
		protected_storage_check( 0750 === ( fileperms( $default_root ) & 0777 ), 'Default root mode is restricted.' );

		// Subdirectory shape (P08-03): ABSPATH sits under DOCUMENT_ROOT,
		// so the default root beside WordPress is inside the document
		// root. Task attachments and note images are refused the same way.
		$_SERVER['DOCUMENT_ROOT'] = $scratch;
		protected_storage_check( true === ProtectedStorage::inside_web_root( $default_root ), 'Default root under DOCUMENT_ROOT counts as public.' );
		protected_storage_check( true === ProtectedStorage::status()['inside_web_root'], 'Status reports the default root inside the web root under DOCUMENT_ROOT.' );
		$refused_notes = $directory->invoke( $storage, true );
		protected_storage_check( is_wp_error( $refused_notes ), 'Note storage under DOCUMENT_ROOT is refused.' );
		$GLOBALS['protected_storage_tasks'][2] = (object) array(
			'attachment_type'    => 'file',
			'attachment_post_id' => 9,
			'attachment_filename' => 'private.txt',
		);
		$sync_refused = ProtectedAttachmentService::syncTask( 2 );
		protected_storage_check( is_wp_error( $sync_refused ) && 'pandatask_storage_public' === $sync_refused->get_error_code(), 'Task attachment write under DOCUMENT_ROOT is refused as public storage.' );
		protected_storage_check( empty( $GLOBALS['protected_storage_options'][ ProtectedAttachmentService::OPTION_PREFIX . '2' ] ) && ! is_dir( $default_root . '/2' ), 'Refused task attachment copied nothing and saved no registry.' );
		unset( $_SERVER['DOCUMENT_ROOT'] );

		// A symlinked configured root pointing into the web root is
		// refused through its real path, not its lexical path.
		mkdir( $scratch . '/public/real-media', 0755 );
		symlink( $scratch . '/public/real-media', $scratch . '/linked-media' );
		$GLOBALS['protected_storage_override'] = $scratch . '/linked-media';
		protected_storage_check( true === ProtectedStorage::inside_web_root( $scratch . '/linked-media' ), 'Symlinked root into the web root counts as public.' );
		$GLOBALS['protected_storage_tasks'][3] = (object) array(
			'attachment_type'    => 'file',
			'attachment_post_id' => 9,
			'attachment_filename' => 'private.txt',
		);
		$sync_linked = ProtectedAttachmentService::syncTask( 3 );
		protected_storage_check( is_wp_error( $sync_linked ) && 'pandatask_storage_public' === $sync_linked->get_error_code(), 'Task attachment write through a symlinked public root is refused.' );
		protected_storage_check( 2 === count( scandir( $scratch . '/public/real-media' ) ), 'Refused symlinked write created nothing in the public target.' );
		$GLOBALS['protected_storage_override'] = '';

		// A not-yet-created root below a symlinked parent that points
		// into the web root is public through the resolved parent.
		symlink( $scratch . '/public', $scratch . '/linked-parent' );
		protected_storage_check( true === ProtectedStorage::inside_web_root( $scratch . '/linked-parent/new-media' ), 'Not-yet-created root under a symlinked public parent counts as public.' );
		protected_storage_check( false === ProtectedStorage::inside_web_root( $scratch . '/new-media' ), 'Not-yet-created root outside every public root is not public.' );

		// A relative candidate cannot be proven outside the web root.
		protected_storage_check( true === ProtectedStorage::inside_web_root( 'relative/media' ), 'Relative storage path fails closed as public.' );
		protected_storage_check( false === ProtectedStorage::inside_web_root( $scratch . '/private-media' ), 'Private directory outside every public root is not public.' );

		// Windows drive-letter paths (Q-05 follow-up): a drive root
		// outside a drive-letter DOCUMENT_ROOT is not public, one
		// under it is, backslash forms normalise the same way, and a
		// drive-relative path still fails closed.
		mkdir( $scratch . '/winroot/site', 0755, true );
		$GLOBALS['protected_storage_drive_root'] = $scratch . '/winroot';
		$_SERVER['DOCUMENT_ROOT'] = 'C:/site';
		protected_storage_check( true === ProtectedStorage::inside_web_root( 'C:/site/media' ), 'Drive-letter root under a drive-letter DOCUMENT_ROOT counts as public.' );
		protected_storage_check( true === ProtectedStorage::inside_web_root( 'C:\\site\\media' ), 'Backslash drive-letter root under DOCUMENT_ROOT counts as public.' );
		protected_storage_check( false === ProtectedStorage::inside_web_root( 'C:/private/media' ), 'Drive-letter root outside the web root is not public.' );
		protected_storage_check( true === ProtectedStorage::inside_web_root( 'C:private/media' ), 'Drive-relative path fails closed as public.' );
		unset( $_SERVER['DOCUMENT_ROOT'] );
		$GLOBALS['protected_storage_drive_root'] = '';

		// The administrator notice names the constant to set when the
		// root is public, and stays silent otherwise or for non-admins.
		$GLOBALS['protected_storage_override'] = $scratch . '/public/inside';
		$GLOBALS['protected_storage_admin']    = true;
		ob_start();
		ProtectedAttachmentService::renderStorageNotice();
		$notice = (string) ob_get_clean();
		protected_storage_check( str_contains( $notice, 'notice-error' ) && str_contains( $notice, 'PANDATASK_PROTECTED_MEDIA_DIR' ), 'Admin notice warns and names the constant to set.' );
		$GLOBALS['protected_storage_admin'] = false;
		ob_start();
		ProtectedAttachmentService::renderStorageNotice();
		protected_storage_check( '' === (string) ob_get_clean(), 'Admin notice stays silent for non-administrators.' );
		$GLOBALS['protected_storage_admin']    = true;
		$GLOBALS['protected_storage_override'] = '';
		ob_start();
		ProtectedAttachmentService::renderStorageNotice();
		protected_storage_check( '' === (string) ob_get_clean(), 'Admin notice stays silent when storage is outside the web root.' );

		echo 'protected-storage: ' . $GLOBALS['checks'] . " checks passed\n";
	} finally {
		protected_storage_remove_tree( $scratch );
	}
}
