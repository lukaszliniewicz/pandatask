<?php
/**
 * Public note-image metadata projection.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Note;

/** Serializes authorized current or historical image rows. */
final class NoteAssetProjection {
	/**
	 * Project authorized asset rows.
	 *
	 * @param array $rows Asset rows.
	 * @param int   $note_id Owning note.
	 * @return array Public asset metadata.
	 */
	public static function project( array $rows, int $note_id ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$id    = (int) $row['id'];
			$out[] = array(
				'id'           => $id,
				'kind'         => $row['kind'],
				'filename'     => $row['filename'],
				'alt'          => $row['alt'],
				'mime_type'    => $row['mime_type'],
				'bytes'        => (int) $row['bytes'],
				'width'        => 'audio' === $row['kind'] ? null : (int) $row['width'],
				'height'       => 'audio' === $row['kind'] ? null : (int) $row['height'],
				'content_hash' => $row['content_hash'] ?? null,
				'duration_ms'  => $row['duration_ms'] ?? null,
				'sample_rate'  => $row['sample_rate'] ?? null,
				'channels'     => $row['channels'] ?? null,
				'description'  => $row['description'] ?? null,
				'created_at'   => str_replace( ' ', 'T', $row['created_at'] ) . 'Z',
				'download_url' => self::download_url( $note_id, $id ),
			);
		}
		return $out;
	}

	/**
	 * Address of the protected bytes for the current session.
	 *
	 * @param int $note_id Owning note.
	 * @param int $asset_id Asset identity.
	 * @return string Authenticated address.
	 */
	public static function download_url( int $note_id, int $asset_id ): string {
		return add_query_arg( '_wpnonce', wp_create_nonce( 'wp_rest' ), rest_url( 'pandatask/v1/notes/' . $note_id . '/assets/' . $asset_id . '/content' ) );
	}
}
