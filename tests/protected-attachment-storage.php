<?php

/**
 * Dependency-light protected attachment storage checks using real temporary files.
 *
 * Run with: php tests/protected-attachment-storage.php
 */

namespace Pandatask\Infrastructure\Persistence {
	final class TaskRepository {
		public function findById( $id ) {
			return $GLOBALS['storage_tasks'][ $id ] ?? null;
		}
	}
}

namespace Pandatask\Infrastructure\Media {
	function chmod( $path, $mode ) {
		$hook = $GLOBALS['storage_chmod_hook'] ?? null;
		if ( $hook && false === $hook( $path, $mode ) ) {
			return false;
		}
		return \chmod( $path, $mode );
	}

	function chown( $path, $owner ) {
		return empty( $GLOBALS['storage_fail_ownership'] ) ? \chown( $path, $owner ) : false;
	}

	function chgrp( $path, $group ) {
		return empty( $GLOBALS['storage_fail_ownership'] ) ? \chgrp( $path, $group ) : false;
	}

	function copy( $source, $target ) {
		++$GLOBALS['storage_copy_count'];
		if ( ! empty( $GLOBALS['storage_partial_copy'] ) ) {
			\file_put_contents( $target, 'partial' );
			return false;
		}
		return \copy( $source, $target );
	}

	function filesize( $path ) {
		return ! empty( $GLOBALS['storage_fail_filesize'] ) ? false : \filesize( $path );
	}
}

namespace {
	use Pandatask\Infrastructure\Media\ProtectedAttachmentService;

	final class WP_Error {
		private $code;
		private $data;

		public function __construct( $code, $message = '', $data = null ) {
			$this->code = $code;
			$this->data = $data;
		}

		public function get_error_code() {
			return $this->code;
		}

		public function get_error_data() {
			return $this->data;
		}
	}

	function get_option( $key, $default = array() ) {
		return $GLOBALS['storage_options'][ $key ] ?? $default;
	}

	function update_option( $key, $value, $autoload = false ) {
		$GLOBALS['storage_options'][ $key ] = $value;
		return true;
	}

	function delete_option( $key ) {
		unset( $GLOBALS['storage_options'][ $key ] );
		return true;
	}

	function get_attached_file( $id ) {
		return $GLOBALS['storage_sources'][ $id ] ?? false;
	}

	function apply_filters( $name, $value ) {
		unset( $name );
		return $GLOBALS['storage_size_limit'] ?? $value;
	}

	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}

	function wp_normalize_path( $path ) {
		return str_replace( '\\', '/', $path );
	}

	function wp_get_upload_dir() {
		return array( 'basedir' => ABSPATH . 'uploads', 'error' => false );
	}

	function trailingslashit( $path ) {
		return rtrim( $path, '/' ) . '/';
	}

	function wp_mkdir_p( $path ) {
		return is_dir( $path ) || mkdir( $path, 0755, true );
	}

	function wp_generate_password( $length, $special = false, $extra = false ) {
		unset( $length, $special, $extra );
		return 'fixture' . ++$GLOBALS['storage_key_count'];
	}

	function sanitize_key( $value ) {
		return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) );
	}

	function get_post_mime_type( $id ) {
		unset( $id );
		return 'text/plain';
	}

	function wp_basename( $path ) {
		return basename( $path );
	}

	function __( $message, $domain = null ) {
		unset( $domain );
		return $message;
	}

	function size_format( $size ) {
		return (string) $size;
	}

	function check( $condition, $message ) {
		if ( ! $condition ) {
			throw new \RuntimeException( $message );
		}
	}

	function mode( $path ) {
		clearstatcache( true, $path );
		return fileperms( $path ) & 0777;
	}

	function registry( $task_id ) {
		return $GLOBALS['storage_options'][ ProtectedAttachmentService::OPTION_PREFIX . $task_id ] ?? array();
	}

	function task( $id, $attachment_id ) {
		$GLOBALS['storage_tasks'][ $id ] = (object) array(
			'attachment_type' => 'file',
			'attachment_post_id' => $attachment_id,
			'attachment_filename' => 'private.txt',
		);
	}

	function error_code( $result ) {
		return is_wp_error( $result ) ? $result->get_error_code() : null;
	}

	function remove_tree( $path ) {
		if ( ! is_dir( $path ) ) {
			return;
		}
		foreach ( scandir( $path ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$child = $path . '/' . $entry;
			if ( is_dir( $child ) ) {
				remove_tree( $child );
			} else {
				unlink( $child );
			}
		}
		rmdir( $path );
	}

	$scratch = sys_get_temp_dir() . '/pandatask-storage-' . bin2hex( random_bytes( 8 ) );
	mkdir( $scratch, 0700 );
	mkdir( $scratch . '/public', 0755 );
	define( 'ABSPATH', $scratch . '/public/' );
	define( 'PANDATASK_PROTECTED_MEDIA_DIR', $scratch . '/protected' );

	$GLOBALS['storage_options'] = array();
	$GLOBALS['storage_tasks'] = array();
	$GLOBALS['storage_sources'] = array();
	$GLOBALS['storage_key_count'] = 0;
	$GLOBALS['storage_copy_count'] = 0;
	$source = $scratch . '/source.txt';
	file_put_contents( $source, 'private fixture' );
	$GLOBALS['storage_sources'][9] = $source;
	$GLOBALS['storage_sources'][10] = $source;
	umask( 0022 );
	require_once dirname( __DIR__ ) . '/src/Infrastructure/Media/ProtectedAttachmentService.php';

	try {
		task( 1, 9 );
		$result = ProtectedAttachmentService::syncTask( 1 );
		$first = registry( 1 );
		check( true === $result['protected'], 'Normal sync did not report protection.' );
		check( 0750 === mode( PANDATASK_PROTECTED_MEDIA_DIR ), 'Base directory was not restricted.' );
		check( 0750 === mode( PANDATASK_PROTECTED_MEDIA_DIR . '/1' ), 'Task directory was not restricted.' );
		check( 0640 === mode( PANDATASK_PROTECTED_MEDIA_DIR . '/' . $first['key'] ), 'Copied file was not restricted.' );
		check( is_file( $source ), 'Public source was removed.' );

		chmod( PANDATASK_PROTECTED_MEDIA_DIR, 0755 );
		$GLOBALS['storage_chmod_hook'] = static function ( $path ) {
			return PANDATASK_PROTECTED_MEDIA_DIR !== $path;
		};
		task( 2, 9 );
		$copies = $GLOBALS['storage_copy_count'];
		$result = ProtectedAttachmentService::syncTask( 2 );
		check( 'pandatask_storage_permissions' === error_code( $result ), 'Unsafe base did not fail closed.' );
		check( 500 === $result->get_error_data()['status'], 'Unsafe base did not return HTTP 500.' );
		check( array() === registry( 2 ) && $copies === $GLOBALS['storage_copy_count'], 'Unsafe base copied or saved.' );
		chmod( PANDATASK_PROTECTED_MEDIA_DIR, 0750 );

		mkdir( PANDATASK_PROTECTED_MEDIA_DIR . '/3', 0755 );
		$GLOBALS['storage_chmod_hook'] = static function ( $path ) {
			return PANDATASK_PROTECTED_MEDIA_DIR . '/3' !== $path;
		};
		task( 3, 9 );
		$copies = $GLOBALS['storage_copy_count'];
		$result = ProtectedAttachmentService::syncTask( 3 );
		check( 'pandatask_storage_permissions' === error_code( $result ), 'Unsafe task directory did not fail.' );
		check( array() === registry( 3 ) && $copies === $GLOBALS['storage_copy_count'], 'Unsafe task directory copied or saved.' );
		$GLOBALS['storage_chmod_hook'] = null;

		task( 4, 9 );
		$GLOBALS['storage_chmod_hook'] = static function ( $path ) {
			return ! is_file( $path );
		};
		$result = ProtectedAttachmentService::syncTask( 4 );
		check( 'pandatask_storage_permissions' === error_code( $result ), 'Unsafe copied file did not fail.' );
		check( array() === registry( 4 ) && array() === glob( PANDATASK_PROTECTED_MEDIA_DIR . '/4/*' ), 'Unsafe copied file remained or saved.' );
		$GLOBALS['storage_chmod_hook'] = null;

		mkdir( PANDATASK_PROTECTED_MEDIA_DIR . '/5', 0750 );
		$GLOBALS['storage_chmod_hook'] = static function ( $path ) {
			return PANDATASK_PROTECTED_MEDIA_DIR . '/5' !== $path;
		};
		task( 5, 9 );
		$result = ProtectedAttachmentService::syncTask( 5 );
		check( true === $result['protected'], 'Already-safe read-only task directory was rejected.' );
		$GLOBALS['storage_chmod_hook'] = null;

		$GLOBALS['storage_fail_ownership'] = true;
		task( 6, 9 );
		$result = ProtectedAttachmentService::syncTask( 6 );
		check( true === $result['protected'], 'Best-effort ownership failure blocked safe storage.' );
		$GLOBALS['storage_fail_ownership'] = false;

		$GLOBALS['storage_partial_copy'] = true;
		task( 7, 9 );
		$result = ProtectedAttachmentService::syncTask( 7 );
		check( 'pandatask_attachment_copy_failed' === error_code( $result ), 'Failed partial copy returned wrong error.' );
		check( array() === registry( 7 ) && array() === glob( PANDATASK_PROTECTED_MEDIA_DIR . '/7/*' ), 'Partial copy remained or saved.' );
		$GLOBALS['storage_partial_copy'] = false;

		$GLOBALS['storage_fail_filesize'] = true;
		task( 8, 9 );
		$result = ProtectedAttachmentService::syncTask( 8 );
		check( 'pandatask_attachment_source_missing' === error_code( $result ), 'Unreadable size returned wrong error.' );
		$GLOBALS['storage_fail_filesize'] = false;
		$GLOBALS['storage_size_limit'] = 1;
		$result = ProtectedAttachmentService::syncTask( 8 );
		check( 'pandatask_attachment_too_large' === error_code( $result ), 'Oversized source returned wrong error.' );
		check( 413 === $result->get_error_data()['status'], 'Oversized source did not return HTTP 413.' );
		unset( $GLOBALS['storage_size_limit'] );

		chmod( PANDATASK_PROTECTED_MEDIA_DIR . '/' . $first['key'], 0644 );
		$GLOBALS['storage_chmod_hook'] = static function ( $path ) use ( $first ) {
			return PANDATASK_PROTECTED_MEDIA_DIR . '/' . $first['key'] !== $path;
		};
		$result = ProtectedAttachmentService::syncTask( 1 );
		check( 'pandatask_storage_permissions' === error_code( $result ), 'Unsafe existing generation did not fail.' );
		check( $first === registry( 1 ), 'Failed existing generation changed the registry.' );
		$GLOBALS['storage_chmod_hook'] = null;

		task( 1, 10 );
		$GLOBALS['storage_chmod_hook'] = static function ( $path ) use ( $first ) {
			return ! is_file( $path ) || PANDATASK_PROTECTED_MEDIA_DIR . '/' . $first['key'] === $path;
		};
		$result = ProtectedAttachmentService::syncTask( 1 );
		check( 'pandatask_storage_permissions' === error_code( $result ), 'Failed replacement did not return permission error.' );
		check( $first === registry( 1 ), 'Failed replacement changed the previous registry.' );
		check( 1 === count( glob( PANDATASK_PROTECTED_MEDIA_DIR . '/1/*' ) ), 'Failed replacement left a new file.' );
		check( is_file( $source ), 'Public original was removed.' );

		echo "Protected attachment storage checks passed.\n";
	} finally {
		remove_tree( $scratch );
	}
}
