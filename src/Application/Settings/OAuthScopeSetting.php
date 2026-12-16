<?php
/**
 * Site choice for the scopes requested by a new OAuth connection.
 *
 * @package Pandatask
 */

declare(strict_types=1);

namespace Pandatask\Application\Settings;

/** Reads and seeds the site's initial OAuth scope policy. */
final class OAuthScopeSetting {
	public const OPTION     = 'pandatask_oauth_initial_scopes';
	public const READ_WRITE = 'read_write';
	public const ALL        = 'all';

	/**
	 * Whether the optional MCP Connect companion is loaded.
	 *
	 * @return bool
	 */
	public static function companion_active(): bool {
		return class_exists( '\WpMcpConnect\WordPress\Plugin' ) && null !== \WpMcpConnect\WordPress\Plugin::instance();
	}

	/**
	 * Return the configured policy; absent or unknown values read as read_write.
	 *
	 * @return string Either read_write or all.
	 */
	public static function value(): string {
		$stored = get_option( self::OPTION, self::READ_WRITE );
		return self::ALL === $stored ? self::ALL : self::READ_WRITE;
	}

	/**
	 * Choose the initial scopes list to register with the companion.
	 *
	 * @param string[] $read_write_scopes Manifest scopes for read_write.
	 * @param string[] $all_scopes         Complete manifest vocabulary for all.
	 * @return string[] Scope names.
	 */
	public static function initial_scopes( array $read_write_scopes, array $all_scopes ): array {
		return self::ALL === self::value() ? $all_scopes : $read_write_scopes;
	}

	/**
	 * Sanitise a submitted setting to the two supported values.
	 *
	 * @param mixed $value Submitted value.
	 * @return string Either read_write or all.
	 */
	public static function sanitize( mixed $value ): string {
		$value = is_string( $value ) ? sanitize_key( $value ) : '';
		return self::ALL === $value ? self::ALL : self::READ_WRITE;
	}

	/**
	 * Seed the setting at activation: fresh installs start narrow, reactivations keep today's full set.
	 *
	 * @return void
	 */
	public static function install_default(): void {
		if ( false !== get_option( self::OPTION, false ) ) {
			return;
		}
		$existing = false !== get_option( 'pandat69_db_version', false );
		// Autoloaded so later loads read it from WordPress's alloptions cache without a query.
		add_option( self::OPTION, $existing ? self::ALL : self::READ_WRITE );
	}

	/**
	 * Seed the setting at load time when activation did not: an existing
	 * installation updated by file replacement keeps full consent, and a fresh
	 * install that skipped the activation hook (a must-use load, activation
	 * written straight into the options) is pinned narrow on its first load,
	 * before the load's own table creation records a database version.
	 *
	 * @return void
	 */
	public static function upgrade_existing_install(): void {
		if ( false !== get_option( self::OPTION, false ) ) {
			return;
		}
		$existing = false !== get_option( 'pandat69_db_version', false );
		add_option( self::OPTION, $existing ? self::ALL : self::READ_WRITE );
	}
}
