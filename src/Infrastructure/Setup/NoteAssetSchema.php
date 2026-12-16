<?php
/**
 * Additive protected note image tables.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Setup;

use Pandatask\Infrastructure\Persistence\DatabaseContext;

/** Creates and verifies immutable asset and current-link tables. */
final class NoteAssetSchema {
	/**
	 * Create both tables and verify their safety properties.
	 *
	 * @param string $charset_collate WordPress charset/collation clause.
	 * @return bool Whether both tables have the required schema.
	 */
	public static function create_tables( string $charset_collate ): bool {
		$prefix = DatabaseContext::getDbPrefix();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Fixed additive schema via WordPress dbDelta.
		dbDelta(
			'CREATE TABLE ' . $prefix . 'note_assets (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			note_id bigint(20) unsigned NOT NULL,
			capture_id varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
			capture_hash char(64) NOT NULL,
			storage_key varchar(80) NOT NULL,
			kind varchar(20) NOT NULL,
			filename varchar(255) NOT NULL,
			alt text NOT NULL,
			mime_type varchar(64) NOT NULL,
			bytes bigint(20) unsigned NOT NULL,
			width int unsigned NULL,
			height int unsigned NULL,
			content_hash char(64) NULL,
			duration_ms int unsigned NULL,
			sample_rate int unsigned NULL,
			channels int unsigned NULL,
			description text NULL,
			created_by bigint(20) unsigned NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY note_capture (note_id,capture_id),
			KEY note_id (note_id)
		) ENGINE=InnoDB ' . $charset_collate . ';'
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- Fixed additive schema via WordPress dbDelta.
		dbDelta(
			'CREATE TABLE ' . $prefix . 'note_asset_links (
			note_id bigint(20) unsigned NOT NULL,
			asset_id bigint(20) unsigned NOT NULL,
			position int unsigned NOT NULL,
			alt_override text NULL,
			PRIMARY KEY  (note_id,asset_id),
			KEY note_position (note_id,position,asset_id)
		) ENGINE=InnoDB ' . $charset_collate . ';'
		);
		return self::ensure_nullable_dimensions() && self::verify_schema();
	}

	/**
	 * Upgrade legacy image dimensions; dbDelta compares types, not nullability.
	 *
	 * @return bool Whether existing rows now accept absent audio dimensions.
	 */
	private static function ensure_nullable_dimensions(): bool {
		global $wpdb;
		$table = DatabaseContext::getDbPrefix() . 'note_assets';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed prefixed schema metadata; no request identifiers.
		$rows = $wpdb->get_results( "SHOW FULL COLUMNS FROM `{$table}`", ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return false;
		}
		$columns = array_column( $rows, null, 'Field' );
		if ( ! isset( $columns['width'], $columns['height'] ) ) {
			return false;
		}
		if ( 'YES' === ( $columns['width']['Null'] ?? '' ) && 'YES' === ( $columns['height']['Null'] ?? '' ) ) {
			return true;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed additive compatibility migration changes only nullability and preserves all image dimensions.
		return false !== $wpdb->query( "ALTER TABLE `{$table}` MODIFY width int unsigned NULL, MODIFY height int unsigned NULL" );
	}

	/**
	 * Fail closed for absent, altered, or nontransactional tables.
	 *
	 * @return bool Whether the fixed schema is present.
	 */
	public static function verify_schema(): bool {
		global $wpdb;
		$specs = array(
			'note_assets'      => array(
				'columns' => array(
					'id'           => 'bigint unsigned',
					'note_id'      => 'bigint unsigned',
					'capture_id'   => 'varchar(128)',
					'capture_hash' => 'char(64)',
					'storage_key'  => 'varchar(80)',
					'kind'         => 'varchar(20)',
					'filename'     => 'varchar(255)',
					'alt'          => 'text',
					'mime_type'    => 'varchar(64)',
					'bytes'        => 'bigint unsigned',
					'width'        => 'int unsigned',
					'height'       => 'int unsigned',
					'content_hash' => 'char(64)',
					'duration_ms'  => 'int unsigned',
					'sample_rate'  => 'int unsigned',
					'channels'     => 'int unsigned',
					'description'  => 'text',
					'created_by'   => 'bigint unsigned',
					'created_at'   => 'datetime',
				),
				'indexes' => array(
					'PRIMARY'      => array( 'id' ),
					'note_capture' => array( 'note_id', 'capture_id' ),
					'note_id'      => array( 'note_id' ),
				),
			),
			'note_asset_links' => array(
				'columns' => array(
					'note_id'      => 'bigint unsigned',
					'asset_id'     => 'bigint unsigned',
					'position'     => 'int unsigned',
					'alt_override' => 'text',
				),
				'indexes' => array(
					'PRIMARY'       => array( 'note_id', 'asset_id' ),
					'note_position' => array( 'note_id', 'position', 'asset_id' ),
				),
			),
		);
		foreach ( $specs as $suffix => $spec ) {
			$table = DatabaseContext::getDbPrefix() . $suffix;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed prefixed schema metadata.
			$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ), ARRAY_A );
			if ( ! is_array( $status ) || 'InnoDB' !== ( $status['Engine'] ?? '' ) ) {
				return false;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed prefixed schema identifier.
			$rows    = $wpdb->get_results( "SHOW FULL COLUMNS FROM `{$table}`", ARRAY_A );
			$columns = array_column( (array) $rows, null, 'Field' );
			foreach ( $spec['columns'] as $name => $type ) {
				$actual = strtolower( (string) ( $columns[ $name ]['Type'] ?? '' ) );
				if ( preg_replace( '/\(\d+\)/', '', $actual ) !== preg_replace( '/\(\d+\)/', '', $type ) || ( str_contains( $type, '(' ) && $actual !== $type ) ) {
					return false;
				}
			}
			if ( 'note_asset_links' === $suffix && 'YES' !== ( $columns['alt_override']['Null'] ?? '' ) ) {
				return false;
			}
			if ( 'note_assets' === $suffix ) {
				foreach ( array( 'width', 'height', 'content_hash', 'duration_ms', 'sample_rate', 'channels', 'description' ) as $nullable ) {
					if ( 'YES' !== ( $columns[ $nullable ]['Null'] ?? '' ) ) {
						return false;
					}
				}
			}
			if ( 'note_assets' === $suffix && 'ascii_bin' !== ( $columns['capture_id']['Collation'] ?? '' ) ) {
				return false;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed prefixed schema identifier.
			$indexes = $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
			$found   = array();
			foreach ( (array) $indexes as $index ) {
				$found[ $index['Key_name'] ]['columns'][ (int) $index['Seq_in_index'] ] = $index['Column_name'];
				$found[ $index['Key_name'] ]['unique']                                  = 0 === (int) $index['Non_unique'];
			}
			foreach ( $spec['indexes'] as $name => $expected ) {
				if ( ! isset( $found[ $name ] ) ) {
					return false;
				}
				ksort( $found[ $name ]['columns'], SORT_NUMERIC );
				if ( array_values( $found[ $name ]['columns'] ) !== $expected || ( in_array( $name, array( 'PRIMARY', 'note_capture' ), true ) && ! $found[ $name ]['unique'] ) ) {
					return false;
				}
			}
		}
		return true;
	}
}
