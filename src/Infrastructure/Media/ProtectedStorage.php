<?php
/**
 * One storage rule for protected files (O-07, SA-01).
 *
 * Both note images and task attachments store files under one root: the
 * PANDATASK_PROTECTED_MEDIA_DIR constant (or the
 * pandatask_protected_media_dir filter) when defined, otherwise a default
 * directory beside the WordPress root. When the operator defines the
 * constant, the root stays where they put it across updates.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Media;

/** Resolves, reports and guards the protected files root. */
final class ProtectedStorage {

	/**
	 * The operator-configured root, or an empty string when none is set.
	 *
	 * @return string Configured absolute directory, normalised, or empty.
	 */
	public static function configured_dir(): string {
		$configured = defined( 'PANDATASK_PROTECTED_MEDIA_DIR' ) && is_string( PANDATASK_PROTECTED_MEDIA_DIR )
			? PANDATASK_PROTECTED_MEDIA_DIR
			: '';
		$filtered   = (string) apply_filters( 'pandatask_protected_media_dir', $configured );
		return rtrim( self::normalize( $filtered ), '/' );
	}

	/**
	 * The default root used when nothing is configured.
	 *
	 * @return string Directory beside the WordPress root.
	 */
	public static function default_dir(): string {
		$wordpress_root = defined( 'ABSPATH' ) ? rtrim( ABSPATH, '/\\' ) : '';
		return self::normalize( dirname( $wordpress_root ) . '/.pandatask-media' );
	}

	/**
	 * The effective root both storage services must use.
	 *
	 * @return string Configured directory, or the default when none is set.
	 */
	public static function root(): string {
		$configured = self::configured_dir();
		return '' !== $configured ? $configured : self::default_dir();
	}

	/**
	 * Whether an operator configured the root explicitly.
	 *
	 * @return bool Whether the constant or filter supplied the root.
	 */
	public static function is_configured(): bool {
		return '' !== self::configured_dir();
	}

	/**
	 * The exact wp-config.php line an administrator can add.
	 *
	 * @return string Line defining PANDATASK_PROTECTED_MEDIA_DIR.
	 */
	public static function suggested_config_line(): string {
		return "define( 'PANDATASK_PROTECTED_MEDIA_DIR', '" . self::default_dir() . "' );";
	}

	/**
	 * Report whether the effective root can be used for protected files.
	 *
	 * Usable means an absolute path outside the web root, not a symlink,
	 * whose parent directory exists. Nothing is created here.
	 *
	 * @return array{root: string, configured: bool, inside_web_root: bool, usable: bool} Storage status.
	 */
	public static function status(): array {
		$root     = self::root();
		$inside   = self::inside_web_root( $root );
		$absolute = str_starts_with( $root, '/' );
		$parent   = realpath( dirname( $root ) );
		$usable   = $absolute && ! $inside && ! is_link( $root ) && false !== $parent && is_dir( $parent );
		return array(
			'root'            => $root,
			'configured'      => self::is_configured(),
			'inside_web_root' => $inside,
			'usable'          => $usable,
		);
	}

	/**
	 * Create deny guards in an existing protected root, never overwriting.
	 *
	 * @param string $directory Protected root directory.
	 * @return bool Whether every guard file exists after the call.
	 */
	public static function ensure_guards( string $directory ): bool {
		if ( ! is_dir( $directory ) || is_link( $directory ) ) {
			return false;
		}
		$guards = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "Require all denied\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);
		$ok     = true;
		foreach ( $guards as $name => $contents ) {
			$path = rtrim( $directory, '/' ) . '/' . $name;
			if ( file_exists( $path ) ) {
				continue;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Guard file inside the protected root being created by Pandatask.
			$ok = false !== file_put_contents( $path, $contents ) && $ok;
		}
		return $ok;
	}

	/**
	 * Whether a path sits inside a public WordPress root.
	 *
	 * The one shared public-root check for note images and task
	 * attachments. The candidate is canonicalised with realpath (the
	 * nearest existing ancestor when the root does not exist yet, so a
	 * symlinked parent cannot smuggle the root under the web root) and
	 * compared with ABSPATH, the content directory, uploads and
	 * DOCUMENT_ROOT. A path that cannot be proven absolute and outside
	 * every public root is treated as public, so callers refuse rather
	 * than guess.
	 *
	 * @param string $path Candidate protected root.
	 * @return bool Whether the path is inside the web root, or cannot be proven outside it.
	 */
	public static function inside_web_root( string $path ): bool {
		$candidate = self::canonical_path( $path );
		if ( null === $candidate ) {
			return true;
		}
		$roots = array();
		if ( defined( 'ABSPATH' ) ) {
			$roots[] = ABSPATH;
		}
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$content_dir = (string) constant( 'WP_CONTENT_DIR' );
			if ( '' !== $content_dir ) {
				$roots[] = $content_dir;
			}
		}
		if ( function_exists( 'wp_upload_dir' ) ) {
			$upload = wp_upload_dir( null, false );
			if ( ! empty( $upload['basedir'] ) ) {
				$roots[] = $upload['basedir'];
			}
		}
		if ( isset( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] ) && '' !== $_SERVER['DOCUMENT_ROOT'] && function_exists( 'wp_unslash' ) ) {
			$roots[] = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : wp_unslash( $_SERVER['DOCUMENT_ROOT'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared with realpath and never rendered.
		}
		foreach ( $roots as $public_root ) {
			$real = realpath( (string) $public_root );
			if ( false === $real ) {
				continue;
			}
			$real = self::normalize( $real );
			if ( $candidate === $real || str_starts_with( $candidate, rtrim( $real, '/' ) . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Canonicalise a not-yet-created absolute path through its nearest
	 * existing ancestor, resolving symlinks and dot segments there.
	 * Unix absolute paths and Windows drive-letter absolute paths
	 * (C:/..., after separator normalisation) are accepted; relative
	 * paths, including drive-relative C:... forms, are refused.
	 *
	 * @param string $path Candidate absolute path.
	 * @return string|null Canonical path, or null when the path is not absolute.
	 */
	private static function canonical_path( string $path ): ?string {
		$path = self::normalize( $path );
		if ( '' === $path || ( ! str_starts_with( $path, '/' ) && 1 !== preg_match( '#^[A-Za-z]:/#', $path ) ) ) {
			return null;
		}
		$suffix = '';
		$dir    = $path;
		while ( true ) {
			$real = realpath( $dir );
			if ( false !== $real ) {
				break;
			}
			// Stop at the filesystem root (and at the drive root on
			// Windows paths) instead of descending past it: dirname
			// of a drive root is not its own parent on every platform.
			if ( '/' === $dir || 1 === preg_match( '#^[A-Za-z]:(/$|$)#', $dir ) ) {
				return null;
			}
			$suffix = '' === $suffix ? basename( $dir ) : basename( $dir ) . '/' . $suffix;
			$parent = dirname( $dir );
			if ( $parent === $dir ) {
				return null;
			}
			$dir = self::normalize( $parent );
		}
		$real = self::normalize( $real );
		return '' === $suffix ? $real : rtrim( $real, '/' ) . '/' . $suffix;
	}

	/**
	 * Normalise directory separators without depending on a WP helper.
	 *
	 * @param string $path Filesystem path.
	 * @return string Path with forward slashes.
	 */
	private static function normalize( string $path ): string {
		return str_replace( '\\', '/', $path );
	}
}
