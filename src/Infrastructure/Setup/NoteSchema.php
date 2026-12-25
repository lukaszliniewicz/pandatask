<?php
/**
 * Additive transactional note tables.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Setup;

use Pandatask\Infrastructure\Persistence\DatabaseContext;

/** Creates and verifies the four fixed note tables. */
final class NoteSchema {
	/**
	 * Create tables.
	 *
	 * @param string $charset_collate Charset collate.
	 * @return bool Result.
	 */
	public static function create_tables( string $charset_collate ): bool {
		$prefix      = DatabaseContext::getDbPrefix();
		$definitions = array(
			'notes'           => '(
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				scope varchar(20) NOT NULL,
				board_name varchar(191) NOT NULL,
				owner_user_id bigint(20) unsigned NULL,
				created_by bigint(20) unsigned NOT NULL,
				updated_by bigint(20) unsigned NOT NULL,
				title varchar(255) NOT NULL,
				content longtext NOT NULL,
				content_text longtext NOT NULL,
				instructions longtext NOT NULL,
				format_version int unsigned NOT NULL DEFAULT 1,
				category_id bigint(20) unsigned NULL,
				capture_id varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
				capture_hash char(64) NOT NULL,
				source_key varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'\',
				source_title varchar(255) NOT NULL DEFAULT \'\',
				source_url varchar(2048) NOT NULL DEFAULT \'\',
				source_moved tinyint(1) unsigned NOT NULL DEFAULT 0,
				version bigint(20) unsigned NOT NULL DEFAULT 1,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				trashed_at datetime NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY creator_capture (created_by,capture_id),
				KEY scope_owner_updated (scope,owner_user_id,updated_at,id),
				KEY board_updated (board_name,updated_at,id),
				KEY category_id (category_id),
				KEY source_key (source_key),
				KEY trashed_at (trashed_at)
			)',
			'note_sources'    => '(
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				note_id bigint(20) unsigned NOT NULL,
				kind varchar(20) NOT NULL,
				namespace varchar(64) NOT NULL,
				url varchar(2048) NOT NULL,
				external_id varchar(255) NOT NULL,
				title varchar(255) NOT NULL,
				excerpt longtext NOT NULL,
				source_version varchar(255) NOT NULL,
				locator_json longtext NOT NULL,
				captured_at datetime NOT NULL,
				position int unsigned NOT NULL,
				PRIMARY KEY  (id),
				KEY note_position (note_id,position,id)
			)',
			'note_references' => '(
				note_id bigint(20) unsigned NOT NULL,
				target_type varchar(20) NOT NULL,
				target_id bigint(20) unsigned NOT NULL,
				relation_type varchar(20) NOT NULL DEFAULT \'related\',
				created_by bigint(20) unsigned NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (note_id,target_type,target_id,relation_type),
				KEY target_notes (target_type,target_id,note_id)
			)',
			'note_revisions'  => '(
				note_id bigint(20) unsigned NOT NULL,
				version bigint(20) unsigned NOT NULL,
				actor_id bigint(20) unsigned NOT NULL,
				event varchar(32) NOT NULL,
				origin varchar(20) NOT NULL,
				snapshot_json longtext NOT NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (note_id,version)
			)',
		);
		foreach ( $definitions as $suffix => $columns ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- dbDelta is the WordPress additive migration API; fixed table suffixes only.
			dbDelta( 'CREATE TABLE ' . $prefix . $suffix . ' ' . $columns . ' ENGINE=InnoDB ' . $charset_collate . ';' );
		}
		return self::verify_schema();
	}

	/**
	 * Verify schema.
	 *
	 * @return bool Result.
	 */
	public static function verify_schema(): bool {
		global $wpdb;
		$required = array(
			'notes'           => array(
				'columns' => array(
					'id'             => 'bigint unsigned',
					'scope'          => 'varchar(20)',
					'board_name'     => 'varchar(191)',
					'owner_user_id'  => 'bigint unsigned',
					'created_by'     => 'bigint unsigned',
					'updated_by'     => 'bigint unsigned',
					'title'          => 'varchar(255)',
					'content'        => 'longtext',
					'content_text'   => 'longtext',
					'instructions'   => 'longtext',
					'format_version' => 'int unsigned',
					'category_id'    => 'bigint unsigned',
					'capture_id'     => 'varchar(128)',
					'capture_hash'   => 'char(64)',
					'source_key'     => 'varchar(64)',
					'source_title'   => 'varchar(255)',
					'source_url'     => 'varchar(2048)',
					'source_moved'   => 'tinyint unsigned',
					'version'        => 'bigint unsigned',
					'created_at'     => 'datetime',
					'updated_at'     => 'datetime',
					'trashed_at'     => 'datetime',
				),
				'indexes' => array(
					'PRIMARY'             => array( 'id' ),
					'creator_capture'     => array( 'created_by', 'capture_id' ),
					'scope_owner_updated' => array( 'scope', 'owner_user_id', 'updated_at', 'id' ),
					'board_updated'       => array( 'board_name', 'updated_at', 'id' ),
					'category_id'         => array( 'category_id' ),
					'source_key'          => array( 'source_key' ),
					'trashed_at'          => array( 'trashed_at' ),
				),
			),
			'note_sources'    => array(
				'columns' => array(
					'id'             => 'bigint unsigned',
					'note_id'        => 'bigint unsigned',
					'kind'           => 'varchar(20)',
					'namespace'      => 'varchar(64)',
					'url'            => 'varchar(2048)',
					'external_id'    => 'varchar(255)',
					'title'          => 'varchar(255)',
					'excerpt'        => 'longtext',
					'source_version' => 'varchar(255)',
					'locator_json'   => 'longtext',
					'captured_at'    => 'datetime',
					'position'       => 'int unsigned',
				),
				'indexes' => array(
					'PRIMARY'       => array( 'id' ),
					'note_position' => array( 'note_id', 'position', 'id' ),
				),
			),
			'note_references' => array(
				'columns' => array(
					'note_id'       => 'bigint unsigned',
					'target_type'   => 'varchar(20)',
					'target_id'     => 'bigint unsigned',
					'relation_type' => 'varchar(20)',
					'created_by'    => 'bigint unsigned',
					'created_at'    => 'datetime',
				),
				'indexes' => array(
					'PRIMARY'      => array( 'note_id', 'target_type', 'target_id', 'relation_type' ),
					'target_notes' => array( 'target_type', 'target_id', 'note_id' ),
				),
			),
			'note_revisions'  => array(
				'columns' => array(
					'note_id'       => 'bigint unsigned',
					'version'       => 'bigint unsigned',
					'actor_id'      => 'bigint unsigned',
					'event'         => 'varchar(32)',
					'origin'        => 'varchar(20)',
					'snapshot_json' => 'longtext',
					'created_at'    => 'datetime',
				),
				'indexes' => array( 'PRIMARY' => array( 'note_id', 'version' ) ),
			),
		);
		foreach ( $required as $suffix => $spec ) {
			$table = DatabaseContext::getDbPrefix() . $suffix;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed, prefix-derived schema identifier; metadata cannot be cached.
			$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ), ARRAY_A );
			if ( ! $status || 'InnoDB' !== $status['Engine'] ) {
				return false;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed, prefix-derived schema identifier.
			$columns = $wpdb->get_results( "SHOW FULL COLUMNS FROM `{$table}`", ARRAY_A );
			$found   = array();
			foreach ( (array) $columns as $column ) {
				$found[ $column['Field'] ] = $column;
			}
			foreach ( $spec['columns'] as $name => $type ) {
				if ( ! isset( $found[ $name ] ) || ! str_contains( preg_replace( '/\(\d+\)/', '', strtolower( $found[ $name ]['Type'] ) ), preg_replace( '/\(\d+\)/', '', $type ) ) || ( str_contains( $type, '(' ) && strtolower( $found[ $name ]['Type'] ) !== $type ) ) {
					return false;
				}
			}
			if ( 'notes' === $suffix && 'ascii_bin' !== $found['capture_id']['Collation'] ) {
				return false;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Fixed, prefix-derived schema identifier.
			$indexes       = $wpdb->get_results( "SHOW INDEX FROM `{$table}`", ARRAY_A );
			$found_indexes = array();
			$unique        = array();
			foreach ( (array) $indexes as $index ) {
				$found_indexes[ $index['Key_name'] ][ (int) $index['Seq_in_index'] ] = $index['Column_name'];
				$unique[ $index['Key_name'] ]                                        = 0 === (int) $index['Non_unique'];
			}
			foreach ( $spec['indexes'] as $name => $expected ) {
				if ( ! isset( $found_indexes[ $name ] ) ) {
					return false;
				}
				ksort( $found_indexes[ $name ], SORT_NUMERIC );
				if ( array_values( $found_indexes[ $name ] ) !== $expected || ( in_array( $name, array( 'PRIMARY', 'creator_capture' ), true ) && ! $unique[ $name ] ) ) {
					return false;
				}
			}
		}
		return true;
	}
}
