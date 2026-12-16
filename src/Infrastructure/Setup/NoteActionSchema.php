<?php
/**
 * Additive transactional note action receipts.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Setup;

use Pandatask\Infrastructure\Persistence\DatabaseContext;
use Pandatask\Infrastructure\Persistence\NoteRepository;

/** Creates and verifies durable actor-scoped task capture receipts. */
final class NoteActionSchema {

	/**
	 * Create the table and verify its transactional replay constraints.
	 *
	 * @param string $charset_collate WordPress charset/collation clause.
	 * @return bool Whether the required schema is present.
	 */
	public static function create_tables( string $charset_collate ): bool {
		$table = DatabaseContext::getDbPrefix() . 'note_actions';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Fixed additive schema through WordPress dbDelta.
		dbDelta(
			'CREATE TABLE ' . $table . ' (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			note_id bigint(20) unsigned NOT NULL,
			actor_id bigint(20) unsigned NOT NULL,
			capture_id varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			capture_hash char(64) NOT NULL,
			task_id bigint(20) unsigned NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY actor_capture (actor_id,capture_id),
			KEY note_id (note_id),
			KEY task_id (task_id)
		) ENGINE=InnoDB ' . $charset_collate . ';'
		);
		return self::verify_schema();
	}

	/**
	 * Fail closed for missing columns, uniqueness, or transactional storage.
	 *
	 * @return bool Whether the fixed schema is present.
	 */
	public static function verify_schema(): bool {
		global $wpdb;
		$table = DatabaseContext::getDbPrefix() . 'note_actions';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Current fixed-table schema metadata.
		$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ), ARRAY_A );
		if ( NoteRepository::query_failed() || ! is_array( $status ) || 'InnoDB' !== ( $status['Engine'] ?? '' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed prefixed schema identifier.
		$rows = $wpdb->get_results( "SHOW FULL COLUMNS FROM `{$table}`", ARRAY_A );
		if ( NoteRepository::query_failed() ) {
			return false;
		}
		$columns = array_column( (array) $rows, null, 'Field' );
		$types   = array(
			'id'           => 'bigint unsigned',
			'note_id'      => 'bigint unsigned',
			'actor_id'     => 'bigint unsigned',
			'capture_id'   => 'varchar(128)',
			'capture_hash' => 'char(64)',
			'task_id'      => 'bigint unsigned',
			'created_at'   => 'datetime',
		);
		foreach ( $types as $name => $type ) {
			$actual = strtolower( (string) ( $columns[ $name ]['Type'] ?? '' ) );
			if ( preg_replace( '/\(\d+\)/', '', $actual ) !== preg_replace( '/\(\d+\)/', '', $type ) || ( str_contains( $type, '(' ) && $actual !== $type ) || 'NO' !== ( $columns[ $name ]['Null'] ?? '' ) ) {
				return false;
			}
		}
		if ( 'ascii_bin' !== ( $columns['capture_id']['Collation'] ?? '' ) || 'auto_increment' !== strtolower( $columns['id']['Extra'] ?? '' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed prefixed schema identifier.
		$indexes = $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
		if ( NoteRepository::query_failed() ) {
			return false;
		}
		$found = array();
		foreach ( (array) $indexes as $index ) {
			if ( null !== $index['Sub_part'] ) {
				return false;
			}
			$found[ $index['Key_name'] ]['columns'][ (int) $index['Seq_in_index'] ] = $index['Column_name'];
			$found[ $index['Key_name'] ]['unique']                                  = 0 === (int) $index['Non_unique'];
		}
		foreach ( array(
			'PRIMARY'       => array( 'id' ),
			'actor_capture' => array( 'actor_id', 'capture_id' ),
			'note_id'       => array( 'note_id' ),
			'task_id'       => array( 'task_id' ),
		) as $name => $expected ) {
			if ( ! isset( $found[ $name ] ) ) {
				return false;
			}
			ksort( $found[ $name ]['columns'], SORT_NUMERIC );
			if ( array_values( $found[ $name ]['columns'] ) !== $expected || ( in_array( $name, array( 'PRIMARY', 'actor_capture' ), true ) && ! $found[ $name ]['unique'] ) ) {
				return false;
			}
		}
		return true;
	}
}
