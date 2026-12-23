<?php
/**
 * Permanent capture identity and recoverable publication ledger.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Setup;

use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\NoteRepository;

/** Additive InnoDB schema, verified before recording migration success. */
final class CaptureIngestSchema {
	/**
	 * Create the capture ledger.
	 *
	 * @param string $charset_collate WordPress charset.
	 * @return bool Schema validity.
	 */
	public static function create_tables( string $charset_collate ): bool {
		$table = DatabaseContext::getDbPrefix() . 'capture_ingest';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Fixed additive migration through dbDelta.
		dbDelta(
			"CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			actor_user_id bigint(20) unsigned NOT NULL,
			capture_id char(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			request_digest char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			manifest_json longtext NULL,
			state varchar(20) NOT NULL,
			generation char(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			note_id bigint(20) unsigned NULL,
			note_version bigint(20) unsigned NULL,
			task_id bigint(20) unsigned NULL,
			destination varchar(20) NULL,
			journal_json longtext NOT NULL,
			reserved_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY actor_capture (actor_user_id,capture_id),
			KEY actor_state (actor_user_id,state),
			KEY state_updated (state,updated_at)
		) ENGINE=InnoDB {$charset_collate};"
		);
		return self::verify_schema();
	}

	/**
	 * Verify durable transaction engine, columns and identity uniqueness.
	 *
	 * @return bool Whether required storage is usable.
	 */
	public static function verify_schema(): bool {
		global $wpdb;
		$table = DatabaseContext::getDbPrefix() . 'capture_ingest';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uncached schema check.
		$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ), ARRAY_A );
		if ( NoteRepository::query_failed() || ! is_array( $status ) || 'InnoDB' !== $status['Engine'] ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed prefix-derived table identifier.
		$columns = $wpdb->get_results( "SHOW FULL COLUMNS FROM `{$table}`", ARRAY_A );
		if ( NoteRepository::query_failed() || ! is_array( $columns ) ) {
			return false;
		}
		$found = array_column( $columns, null, 'Field' );
		$types = array(
			'id'             => 'bigint unsigned',
			'actor_user_id'  => 'bigint unsigned',
			'capture_id'     => 'char(36)',
			'request_digest' => 'char(64)',
			'manifest_json'  => 'longtext',
			'state'          => 'varchar(20)',
			'generation'     => 'char(48)',
			'note_id'        => 'bigint unsigned',
			'note_version'   => 'bigint unsigned',
			'task_id'        => 'bigint unsigned',
			'destination'    => 'varchar(20)',
			'journal_json'   => 'longtext',
			'reserved_bytes' => 'bigint unsigned',
			'created_at'     => 'datetime',
			'updated_at'     => 'datetime',
		);
		foreach ( $types as $name => $type ) {
			if ( ! isset( $found[ $name ] ) ) {
				return false;
			}
			$actual = strtolower( $found[ $name ]['Type'] );
			$actual = str_starts_with( $type, 'bigint' ) ? preg_replace( '/\(\d+\)/', '', $actual ) : $actual;
			if ( $type !== $actual ) {
				return false;
			}
		}
		if ( 'ascii_bin' !== $found['capture_id']['Collation'] || 'char(36)' !== strtolower( $found['capture_id']['Type'] ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed prefix-derived schema identifier.
		$indexes = $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
		if ( NoteRepository::query_failed() || ! is_array( $indexes ) ) {
			return false;
		}
		$identity = array();
		foreach ( $indexes as $index ) {
			if ( 'actor_capture' === $index['Key_name'] && 0 === (int) $index['Non_unique'] ) {
				$identity[ (int) $index['Seq_in_index'] ] = $index['Column_name'];
			}
		}
		ksort( $identity );
		return array( 'actor_user_id', 'capture_id' ) === array_values( $identity );
	}
}
