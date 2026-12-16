<?php
/**
 * Immutable note image rows and current links.
 *
 * @package Pandatask
 */

namespace Pandatask\Infrastructure\Persistence;

use WP_Error;

/** Fixed-table operations; caller owns transactions and note locking. */
final class NoteAssetRepository {
	/**
	 * Fixed asset table.
	 *
	 * @var string
	 */
	private string $assets;
	/**
	 * Fixed current-link table.
	 *
	 * @var string
	 */
	private string $links;

	/** Construct fixed prefixed table names. */
	public function __construct() {
		$prefix       = DatabaseContext::getDbPrefix();
		$this->assets = $prefix . 'note_assets';
		$this->links  = $prefix . 'note_asset_links';
	}

	/**
	 * Current links in display order.
	 *
	 * @param int $note_id Owning note.
	 * @return array Asset rows.
	 */
	public function list_for_note( int $note_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Current links from fixed prefixed tables.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT a.*, COALESCE(l.alt_override, a.alt) AS effective_alt, l.position FROM {$this->links} l INNER JOIN {$this->assets} a ON a.id = l.asset_id AND a.note_id = l.note_id WHERE l.note_id = %d ORDER BY l.position ASC, a.id ASC", $note_id ), ARRAY_A );
		return array_map(
			static function ( array $row ): array {
				$row['alt'] = $row['effective_alt'];
				unset( $row['effective_alt'] );
				return self::cast_row( $row );
			},
			(array) $rows
		);
	}

	/**
	 * Look up an immutable row, including detached history assets.
	 *
	 * @param int $note_id Owning note.
	 * @param int $asset_id Asset identity.
	 * @return ?array Asset row.
	 */
	public function find_for_note( int $note_id, int $asset_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Immutable owner lookup includes detached history.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT a.*, a.alt AS original_alt, COALESCE(l.alt_override, a.alt) AS effective_alt FROM {$this->assets} a LEFT JOIN {$this->links} l ON l.note_id = a.note_id AND l.asset_id = a.id WHERE a.note_id = %d AND a.id = %d", $note_id, $asset_id ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$row['alt'] = $row['effective_alt'];
		unset( $row['effective_alt'] );
		return self::cast_row( $row );
	}

	/**
	 * Look up a note-scoped exact capture key.
	 *
	 * @param int    $note_id Owning note.
	 * @param string $capture_id Opaque capture key.
	 * @return ?array Asset row.
	 */
	public function find_capture( int $note_id, string $capture_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Exact case-sensitive durable capture identity.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->assets} WHERE note_id = %d AND capture_id = %s", $note_id, $capture_id ), ARRAY_A );
		return is_array( $row ) ? self::cast_row( $row ) : null;
	}

	/**
	 * Insert only within the caller's transaction.
	 *
	 * @param int   $note_id Owning note.
	 * @param array $metadata Validated immutable metadata.
	 * @param int   $actor Creator.
	 * @return int|WP_Error New ID or storage error.
	 */
	public function insert_asset( int $note_id, array $metadata, int $actor ): int|WP_Error {
		global $wpdb;
		$row = array(
			'note_id'      => $note_id,
			'capture_id'   => $metadata['capture_id'],
			'capture_hash' => $metadata['capture_hash'],
			'storage_key'  => $metadata['storage_key'],
			'kind'         => $metadata['kind'],
			'filename'     => $metadata['filename'],
			'alt'          => $metadata['alt'],
			'mime_type'    => $metadata['mime_type'],
			'bytes'        => $metadata['bytes'],
			'width'        => $metadata['width'],
			'height'       => $metadata['height'],
			'content_hash' => $metadata['content_hash'] ?? null,
			'duration_ms'  => $metadata['duration_ms'] ?? null,
			'sample_rate'  => $metadata['sample_rate'] ?? null,
			'channels'     => $metadata['channels'] ?? null,
			'description'  => $metadata['description'] ?? null,
			'created_by'   => $actor,
			'created_at'   => current_time( 'mysql', true ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Transactional immutable asset insertion.
		return 1 === $wpdb->insert( $this->assets, $row ) ? (int) $wpdb->insert_id : NoteRepository::storage_error();
	}

	/**
	 * Link an owned asset under its locked note row, within the 20-image limit.
	 *
	 * @param int $note_id Owning note.
	 * @param int $asset_id Asset identity.
	 * @return bool Whether link was inserted.
	 */
	public function link( int $note_id, int $asset_id ): bool {
		global $wpdb;
		if ( null === $this->find_for_note( $note_id, $asset_id ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Locked note serializes link writes.
		$next = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS total, COALESCE(MAX(position), -1) AS last_position FROM {$this->links} WHERE note_id = %d", $note_id ), ARRAY_A );
		if ( ! is_array( $next ) || (int) $next['total'] >= 20 ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Caller owns transaction and locked note.
		return 1 === $wpdb->insert(
			$this->links,
			array(
				'note_id'  => $note_id,
				'asset_id' => $asset_id,
				'position' => (int) $next['last_position'] + 1,
			)
		);
	}

	/**
	 * Detach current link; callers decide whether it changed the note.
	 *
	 * @param int $note_id Owning note.
	 * @param int $asset_id Asset identity.
	 * @return bool Whether the database operation succeeded.
	 */
	public function unlink( int $note_id, int $asset_id ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Caller owns transaction.
		return false !== $wpdb->delete(
			$this->links,
			array(
				'note_id'  => $note_id,
				'asset_id' => $asset_id,
			)
		);
	}

	/**
	 * Set current-link alternative text without changing immutable asset metadata.
	 *
	 * @param int    $note_id Owning note.
	 * @param int    $asset_id Asset identity.
	 * @param string $alt_override Effective alternative text.
	 * @return bool Whether exactly one current link was updated.
	 */
	public function update_alt_override( int $note_id, int $asset_id, string $alt_override ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Caller holds the note transaction and lock.
		return 1 === $wpdb->update(
			$this->links,
			array( 'alt_override' => $alt_override ),
			array(
				'note_id'  => $note_id,
				'asset_id' => $asset_id,
			)
		);
	}

	/**
	 * Validate every historic ID before replacing links inside caller transaction.
	 *
	 * @param int   $note_id Owning note.
	 * @param array $snapshot_rows Historic rows containing IDs and optional effective alt text.
	 * @return bool Whether links were replaced.
	 */
	public function restore_links( int $note_id, array $snapshot_rows ): bool {
		global $wpdb;
		if ( count( $snapshot_rows ) > 20 ) {
			return false;
		}
		$ids    = array();
		$assets = array();
		foreach ( $snapshot_rows as $row ) {
			$id    = (int) ( is_array( $row ) ? ( $row['id'] ?? 0 ) : 0 );
			$asset = $id > 0 ? $this->find_for_note( $note_id, $id ) : null;
			if ( $id <= 0 || isset( $ids[ $id ] ) || null === $asset ) {
				return false;
			}
			$alt = is_array( $row ) && array_key_exists( 'alt', $row ) ? $row['alt'] : $asset['original_alt'];
			if ( ! is_string( $alt ) || ! self::valid_alt( $alt ) ) {
				return false;
			}
			$ids[ $id ] = true;
			$assets[]   = array(
				'id'  => $id,
				'alt' => $alt,
			);
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Caller owns transaction.
		if ( false === $wpdb->delete( $this->links, array( 'note_id' => $note_id ) ) ) {
			return false;
		}
		foreach ( $assets as $position => $asset ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Caller owns transaction.
			if ( 1 !== $wpdb->insert(
				$this->links,
				array(
					'note_id'      => $note_id,
					'asset_id'     => $asset['id'],
					'position'     => $position,
					'alt_override' => $asset['alt'],
				)
			) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Copy current immutable metadata with new destination identities.
	 *
	 * @param int   $destination Destination note.
	 * @param array $source_asset_rows Authorized current source rows.
	 * @param int   $actor Creator.
	 * @return bool Whether cloning succeeded.
	 */
	public function clone_for_note( int $destination, array $source_asset_rows, int $actor ): bool {
		if ( count( $source_asset_rows ) > 20 ) {
			return false;
		}
		foreach ( $source_asset_rows as $row ) {
			if ( ! is_array( $row ) || ! preg_match( '/^(?:[a-f0-9]{64}\.(?:png|jpg|webp|wav)|[a-f0-9]{24}\/[a-f0-9]{48}\.(?:png|jpg|webp|wav))$/D', (string) ( $row['storage_key'] ?? '' ) ) ) {
				return false;
			}
			$metadata                 = array_intersect_key( $row, array_flip( array( 'storage_key', 'kind', 'filename', 'alt', 'mime_type', 'bytes', 'width', 'height', 'content_hash', 'duration_ms', 'sample_rate', 'channels', 'description' ) ) );
			$metadata['capture_id']   = 'published-' . bin2hex( random_bytes( 16 ) );
			$metadata['capture_hash'] = hash( 'sha256', $metadata['capture_id'] . ':' . $metadata['storage_key'] );
			$id                       = $this->insert_asset( $destination, $metadata, $actor );
			if ( is_wp_error( $id ) || ! $this->link( $destination, $id ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Validate plain-text alternative text.
	 *
	 * @param string $alt Alternative text.
	 * @return bool Whether the text is valid UTF-8 and within the 1000-character limit.
	 */
	private static function valid_alt( string $alt ): bool {
		if ( 1 !== preg_match( '//u', $alt ) ) {
			return false;
		}
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $alt, 'UTF-8' ) : (int) preg_match_all( '/./us', $alt );
		return $length <= 1000;
	}

	/**
	 * Cast SQL numeric fields for stable internal rows.
	 *
	 * @param array $row Database row.
	 * @return array Cast row.
	 */
	private static function cast_row( array $row ): array {
		foreach ( array( 'id', 'note_id', 'bytes', 'width', 'height', 'created_by', 'position', 'duration_ms', 'sample_rate', 'channels' ) as $name ) {
			if ( array_key_exists( $name, $row ) && null !== $row[ $name ] ) {
				$row[ $name ] = (int) $row[ $name ];
			}
		}
		return $row;
	}
}
