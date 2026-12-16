<?php
/**
 * Synthetic note-image metadata and repository checks; no WordPress database.
 *
 * @package Pandatask
 */

declare(strict_types=1);

final class WP_Error {
	public function __construct( public string $code, public string $message = '', public array $data = array() ) {}
}

function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error;
}

function current_time( string $type, bool $gmt = false ): string {
	return '2026-10-15 00:00:00';
}

function rest_url( string $path ): string {
	return 'https://example.test/wp-json/' . $path;
}

function wp_create_nonce( string $action ): string {
	return 'metadata-test-nonce';
}

function add_query_arg( string $key, string $value, string $url ): string {
	return $url . '?' . $key . '=' . $value;
}

final class NoteAssetMetadataTestDb {
	public string $prefix = 'test_';
	public string $last_error = '';
	public int $insert_id = 0;
	public array $assets = array();
	public array $links = array();
	private int $next_asset_id = 3;

	public function prepare( string $query, mixed ...$args ): string {
		return sprintf( $query, ...$args );
	}

	public function get_results( string $query, string $output ): array {
		$this->last_error = '';
		if ( ! str_contains( $query, 'COALESCE(l.alt_override, a.alt)' ) ) {
			$this->last_error = 'effective alt projection missing';
			return array();
		}
		preg_match( '/l\.note_id = ([0-9]+)/', $query, $matches );
		$note_id = (int) ( $matches[1] ?? 0 );
		$rows    = array();
		foreach ( $this->links as $link ) {
			if ( $note_id !== $link['note_id'] || ! isset( $this->assets[ $link['asset_id'] ] ) ) {
				continue;
			}
			$row             = $this->assets[ $link['asset_id'] ];
			$row['effective_alt'] = null === $link['alt_override'] ? $row['alt'] : $link['alt_override'];
			$row['position'] = $link['position'];
			$rows[]          = $row;
		}
		usort( $rows, static fn( array $left, array $right ): int => $left['position'] <=> $right['position'] );
		return $rows;
	}

	public function get_row( string $query, string $output ): ?array {
		$this->last_error = '';
		if ( str_contains( $query, 'SELECT COUNT(*) AS total' ) ) {
			preg_match( '/WHERE note_id = ([0-9]+)/', $query, $matches );
			$note_id   = (int) ( $matches[1] ?? 0 );
			$positions = array_column(
				array_values( array_filter( $this->links, static fn( array $link ): bool => $link['note_id'] === $note_id ) ),
				'position'
			);
			return array(
				'total'         => count( $positions ),
				'last_position' => $positions ? max( $positions ) : -1,
			);
		}
		preg_match( '/a\.note_id = ([0-9]+) AND a\.id = ([0-9]+)/', $query, $matches );
		$note_id  = (int) ( $matches[1] ?? 0 );
		$asset_id = (int) ( $matches[2] ?? 0 );
		if ( ! isset( $this->assets[ $asset_id ] ) || $note_id !== $this->assets[ $asset_id ]['note_id'] ) {
			return null;
		}
		$row                  = $this->assets[ $asset_id ];
		$row['original_alt']  = $row['alt'];
		$row['effective_alt'] = isset( $this->links[ $note_id . ':' . $asset_id ] ) && null !== $this->links[ $note_id . ':' . $asset_id ]['alt_override']
			? $this->links[ $note_id . ':' . $asset_id ]['alt_override']
			: $row['alt'];
		return $row;
	}

	public function update( string $table, array $data, array $where ): int|false {
		$this->last_error = '';
		$key              = $where['note_id'] . ':' . $where['asset_id'];
		if ( ! isset( $this->links[ $key ] ) ) {
			return 0;
		}
		if ( $this->links[ $key ]['alt_override'] === $data['alt_override'] ) {
			return 0;
		}
		$this->links[ $key ]['alt_override'] = $data['alt_override'];
		return 1;
	}

	public function delete( string $table, array $where ): int|false {
		$this->last_error = '';
		$removed          = 0;
		foreach ( $this->links as $key => $link ) {
			if ( (int) $where['note_id'] === $link['note_id'] ) {
				unset( $this->links[ $key ] );
				++$removed;
			}
		}
		return $removed;
	}

	public function insert( string $table, array $data ): int|false {
		$this->last_error = '';
		if ( str_ends_with( $table, 'note_assets' ) ) {
			$this->insert_id              = $this->next_asset_id++;
			$data['id']                   = $this->insert_id;
			$this->assets[ $this->insert_id ] = $data;
			return 1;
		}
		$key                           = $data['note_id'] . ':' . $data['asset_id'];
		$data['alt_override']          = $data['alt_override'] ?? null;
		$this->links[ $key ]           = $data;
		return 1;
	}
}

define( 'ARRAY_A', 'ARRAY_A' );
$wpdb = new NoteAssetMetadataTestDb();

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

use Pandatask\Application\Note\NoteAssetProjection;
use Pandatask\Application\Note\NoteAssetService;
use Pandatask\Infrastructure\Persistence\NoteAssetRepository;

$checks = 0;
$check  = static function ( bool $condition, string $message ) use ( &$checks ): void {
	++$checks;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};

$original_storage_key = str_repeat( 'c', 24 ) . '/' . str_repeat( 'd', 48 ) . '.png';
$legacy_storage_key   = str_repeat( 'a', 64 ) . '.png';
$original_capture     = str_repeat( 'b', 64 );
$wpdb->assets[1]      = array(
	'id'           => 1,
	'note_id'      => 5,
	'capture_id'   => 'metadata-capture-1',
	'capture_hash' => $original_capture,
	'storage_key'  => $original_storage_key,
	'kind'         => 'image',
	'filename'     => 'sample.png',
	'alt'          => 'Original alternative text',
	'mime_type'    => 'image/png',
	'bytes'        => 12,
	'width'        => 1,
	'height'       => 1,
	'created_by'   => 7,
	'created_at'   => '2026-10-15 00:00:00',
);
$wpdb->assets[2]      = $wpdb->assets[1] + array();
$wpdb->assets[2]['id'] = 2;
$wpdb->assets[2]['capture_id'] = 'metadata-capture-2';
$wpdb->assets[2]['storage_key'] = $legacy_storage_key;
$wpdb->assets[2]['alt'] = 'Detached original alternative text';
$wpdb->links['5:1'] = array(
	'note_id'      => 5,
	'asset_id'     => 1,
	'position'     => 0,
	'alt_override' => 'Current alternative text',
);

$repository = new NoteAssetRepository();
$current    = $repository->list_for_note( 5 );
$check( 1 === count( $current ) && 'Current alternative text' === $current[0]['alt'], 'Current-link reads return effective alternative text.' );
$linked = $repository->find_for_note( 5, 1 );
$check( 'Current alternative text' === $linked['alt'] && 'Original alternative text' === $linked['original_alt'], 'Linked asset lookup returns both effective and immutable original alternative text.' );
$detached = $repository->find_for_note( 5, 2 );
$check( 'Detached original alternative text' === $detached['alt'], 'Detached historic asset lookup falls back to immutable original alternative text.' );
$public = NoteAssetProjection::project( array( $linked ), 5 )[0];
$check( 'Current alternative text' === $public['alt'] && ! isset( $public['storage_key'], $public['capture_hash'], $public['capture_id'], $public['created_by'] ), 'Asset projection exposes effective text and excludes internal capture and storage fields.' );

$check( $repository->restore_links( 5, array( array( 'id' => 1, 'alt' => 'Historic override' ) ) ), 'Revision restore accepts a valid effective alternative text.' );
$check( 'Historic override' === $repository->list_for_note( 5 )[0]['alt'], 'Revision restore puts the snapshot alternative text on the current link.' );
$check( $repository->update_alt_override( 5, 1, 'Temporary current override' ), 'Current link override can change without editing immutable asset rows.' );
$check( $repository->restore_links( 5, array( array( 'id' => 1 ) ) ), 'Legacy revision without alt restores using the original asset alternative text.' );
$check( 'Original alternative text' === $repository->list_for_note( 5 )[0]['alt'], 'Legacy restore does not inherit a later current-link override.' );

$before_invalid_restore = $wpdb->links;
$too_long               = str_repeat( 'é', 1001 );
$check( ! $repository->restore_links( 5, array( array( 'id' => 1, 'alt' => $too_long ) ) ) && $before_invalid_restore === $wpdb->links, 'Oversized historic alternative text is rejected before replacing links.' );
$invalid_utf8 = "bad\xC3\x28";
$check( ! $repository->restore_links( 5, array( array( 'id' => 1, 'alt' => $invalid_utf8 ) ) ) && $before_invalid_restore === $wpdb->links, 'Invalid UTF-8 historic alternative text is rejected before replacing links.' );
$unicode_1000 = str_repeat( 'é', 1000 );
$check( $repository->restore_links( 5, array( array( 'id' => 1, 'alt' => $unicode_1000 ) ) ) && $unicode_1000 === $repository->list_for_note( 5 )[0]['alt'], 'Restore accepts exactly 1000 Unicode characters.' );

$source_before_clone = $repository->find_for_note( 5, 1 );
$check( $repository->clone_for_note( 9, $repository->list_for_note( 5 ), 7 ), 'Publication clone accepts current effective asset rows.' );
$destination = $repository->list_for_note( 9 );
$check(
	1 === count( $destination )
	&& 1000 === ( function_exists( 'mb_strlen' ) ? mb_strlen( $destination[0]['alt'], 'UTF-8' ) : (int) preg_match_all( '/./us', $destination[0]['alt'] ) )
	&& $unicode_1000 === $destination[0]['alt']
	&& $original_storage_key === $destination[0]['storage_key']
	&& 1 !== (int) $destination[0]['id'],
	'Publication clone copies effective alt with an independent asset identity and shared immutable bytes.'
);
$wpdb->links['5:2'] = array(
	'note_id'      => 5,
	'asset_id'     => 2,
	'position'     => 1,
	'alt_override' => null,
);
$check( $repository->clone_for_note( 10, $repository->list_for_note( 5 ), 7 ), 'Publication clone continues to accept legacy flat storage keys.' );
$legacy_destination = $repository->list_for_note( 10 );
$check(
	2 === count( $legacy_destination )
	&& $original_storage_key === $legacy_destination[0]['storage_key']
	&& $legacy_storage_key === $legacy_destination[1]['storage_key'],
	'Publication cloning retains exact namespaced and legacy storage keys.'
);
$check( $repository->update_alt_override( 5, 1, 'Later source alternative text' ), 'Source metadata can change after publication.' );
$check( 'Later source alternative text' === $repository->list_for_note( 5 )[0]['alt'] && $unicode_1000 === $repository->list_for_note( 9 )[0]['alt'], 'Published alternative text remains independent from later source-link changes.' );
$source_after_clone = $repository->find_for_note( 5, 1 );
$check(
	$source_before_clone['original_alt'] === $source_after_clone['original_alt']
	&& $source_before_clone['capture_hash'] === $source_after_clone['capture_hash']
	&& $source_before_clone['storage_key'] === $source_after_clone['storage_key'],
	'Metadata edits leave original asset alt, capture hash and protected storage identity unchanged.'
);

$validator = new ReflectionMethod( NoteAssetService::class, 'valid_alt' );
$validator->setAccessible( true );
$check( true === $validator->invoke( null, '' ) && true === $validator->invoke( null, $unicode_1000 ), 'Metadata validator accepts empty text and 1000 Unicode characters.' );
$check( false === $validator->invoke( null, $too_long ) && false === $validator->invoke( null, $invalid_utf8 ), 'Metadata validator rejects oversized and invalid UTF-8 text.' );

echo "notes-asset-metadata: {$checks} checks passed\n";
