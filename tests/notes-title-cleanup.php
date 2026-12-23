<?php
/** Synthetic legacy note-title cleanup checks; no WordPress database. */

declare(strict_types=1);

final class WP_Error {
	public function __construct( public string $code, public string $message = '', public array $data = array() ) {}
	public function get_error_code(): string {
		return $this->code;
	}
}

function is_wp_error( mixed $value ): bool {
	return $value instanceof WP_Error;
}

function __( string $text, string $domain = '' ): string {
	return $GLOBALS['cleanup_translations'][ $text ] ?? $text;
}

function get_option( string $name, mixed $default = false ): mixed {
	return array_key_exists( $name, $GLOBALS['cleanup_options'] ) ? $GLOBALS['cleanup_options'][ $name ] : $default;
}

function update_option( string $name, mixed $value, mixed $autoload = null ): bool {
	$GLOBALS['cleanup_options'][ $name ] = $value;
	return true;
}

$GLOBALS['cleanup_options']      = array();
$GLOBALS['cleanup_translations'] = array();
const ARRAY_A                    = 'ARRAY_A';

$wpdb = new class() {
	public string $prefix = 'fixture_';
	public string $last_error = '';
	public array $rows = array();
	public array $updates = array();
	public array $race = array();

	public function prepare( string $sql, mixed ...$args ): string {
		return json_encode( array( $sql, $args ) );
	}

	public function get_results( string $encoded, string $format ): array {
		[$sql, $args] = json_decode( $encoded, true );
		if ( ! str_contains( $sql, 'SELECT id,title,content_text,version FROM fixture_pandat69_notes' ) ) {
			throw new RuntimeException( 'Unexpected cleanup read: ' . $sql );
		}
		ksort( $this->rows );
		$result = array();
		foreach ( $this->rows as $id => $row ) {
			if ( $id <= (int) $args[0] || '' === $row['title'] ) {
				continue;
			}
			$result[] = array(
				'id'           => $id,
				'title'        => $row['title'],
				'content_text' => $row['content_text'],
				'version'      => $row['version'],
			);
			if ( count( $result ) >= (int) $args[1] ) {
				break;
			}
		}
		return $result;
	}

	public function query( string $encoded ): int|false {
		[$sql, $args] = json_decode( $encoded, true );
		if ( "UPDATE fixture_pandat69_notes SET title = '' WHERE id = %d AND version = %d AND BINARY title = %s" !== $sql ) {
			throw new RuntimeException( 'Unexpected cleanup write: ' . $sql );
		}
		$id       = (int) $args[0];
		$expected = (string) $args[2];
		$this->updates[] = array( $id, $expected );
		if ( isset( $this->race[ $id ] ) ) {
			$this->rows[ $id ] = array_replace( $this->rows[ $id ], $this->race[ $id ] );
		}
		if ( ! isset( $this->rows[ $id ] ) || $this->rows[ $id ]['version'] !== (int) $args[1] || $this->rows[ $id ]['title'] !== $expected ) {
			return 0;
		}
		$this->rows[ $id ]['title'] = '';
		return 1;
	}

	public function add_row( int $id, string $title, string $content_text ): void {
		$this->rows[ $id ] = array(
			'title'        => $title,
			'content_text' => $content_text,
			'version'      => 7,
			'updated_at'   => '2026-10-16 08:00:00',
			'updated_by'   => 11,
			'capture_hash' => str_repeat( 'c', 64 ),
		);
	}
};

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

use Pandatask\Application\Note\NoteTitleCleanup;

$checks = 0;
$check  = static function ( bool $condition, string $message ) use ( &$checks ): void {
	++$checks;
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};
$replace = static function ( array $overrides = array() ) use ( $wpdb ): void {
	$wpdb->rows    = array();
	$wpdb->updates = array();
	$wpdb->race    = array();
	$wpdb->last_error = '';
	$long_text = str_repeat( 'a', 300 );
	$rows      = array(
		1 => array( substr( $long_text, 0, 255 ), $long_text ),
		2 => array( 'Custom title', 'Body text' ),
		3 => array( '', 'Body text' ),
		4 => array( 'Untitled note', '' ),
		5 => array( 'Ohne Titel', "  \n " ),
		6 => array( 'Source title', 'Different body' ),
		7 => array( 'hello world', 'Hello world' ),
		8 => array( str_repeat( 'ż', 255 ), str_repeat( 'ż', 255 ) ),
		9 => array( str_repeat( 'ż', 255 ), str_repeat( 'ż', 300 ) ),
	);
	$rows = array_replace( $rows, $overrides );
	foreach ( $rows as $id => [$title, $text] ) {
		$wpdb->add_row( (int) $id, (string) $title, (string) $text );
	}
};

$cleanup = new NoteTitleCleanup();
$GLOBALS['cleanup_translations']['Untitled note'] = 'Ohne Titel';
$replace();
$before = $wpdb->rows;
$dry    = $cleanup->run( true, 0, 100 );
$check( true === $dry['dry_run'] && 8 === $dry['scanned'] && 5 === $dry['matched'] && 0 === $dry['cleared'] && 3 === $dry['skipped'] && true === $dry['done'], 'Dry run reports matching counts without writing.' );
$check( array() === $wpdb->updates && $before === $wpdb->rows, 'Dry run leaves rows untouched.' );

$replace();
$now = $cleanup->run( false, 0, 100 );
$check( false === $now['dry_run'] && 8 === $now['scanned'] && 5 === $now['matched'] && 5 === $now['cleared'] && 3 === $now['skipped'], 'Cleanup clears only legacy fallback titles.' );
$check( '' === $wpdb->rows[1]['title'] && '' === $wpdb->rows[4]['title'] && '' === $wpdb->rows[5]['title'] && '' === $wpdb->rows[8]['title'] && '' === $wpdb->rows[9]['title'], 'Generated titles are cleared with Unicode and translated Untitled note.' );
$check( 'Custom title' === $wpdb->rows[2]['title'] && 'Source title' === $wpdb->rows[6]['title'] && 'hello world' === $wpdb->rows[7]['title'], 'Other titles, source titles and case mismatches stay.' );
$check( 7 === $wpdb->rows[1]['version'] && '2026-10-16 08:00:00' === $wpdb->rows[1]['updated_at'] && 11 === $wpdb->rows[1]['updated_by'] && str_repeat( 'c', 64 ) === $wpdb->rows[1]['capture_hash'], 'Cleanup changes no column except title.' );
$again = $cleanup->run( false, 0, 100 );
$check( 3 === $again['scanned'] && 0 === $again['matched'] && 0 === $again['cleared'], 'Second run is idempotent.' );

$replace();
$page = $cleanup->run( false, 0, 3 );
$check( 3 === $page['scanned'] && 2 === $page['cleared'] && false === $page['done'] && 4 === $page['next_cursor'], 'Bounded batch stops at its limit.' );
$next = $cleanup->run( false, $page['next_cursor'], 100 );
$check( 5 === $next['scanned'] && 3 === $next['cleared'] && true === $next['done'], 'Next batch resumes after the cursor.' );

$replace( array( 1 => array( str_repeat( 'a', 255 ), str_repeat( 'a', 300 ) ) ) );
$wpdb->race[1] = array( 'title' => 'Edited title', 'version' => 8 );
$race          = $cleanup->run( false, 0, 100 );
$check( 5 === $race['matched'] && 4 === $race['cleared'] && 'Edited title' === $wpdb->rows[1]['title'], 'Concurrent title edit is preserved by the guarded write.' );

$replace( array( 1 => array( 'Alpha', 'Alpha' ) ) );
$wpdb->race[1] = array( 'content_text' => 'Beta', 'version' => 8 );
$cleanup->run( false, 0, 100 );
$check( 'Alpha' === $wpdb->rows[1]['title'], 'A title kept by an edit of the text in the meantime is not cleared.' );

$replace();
$advance = $cleanup->advance();
$check( is_array( $advance ) && true === $advance['done'] && 5 === $advance['cleared'] && NoteTitleCleanup::DONE === $GLOBALS['cleanup_options'][ NoteTitleCleanup::OPTION ], 'Upgrade advance completes and records the option.' );
$noop = $cleanup->advance();
$check( is_array( $noop ) && true === $noop['done'] && 0 === $noop['scanned'] && 0 === $noop['cleared'], 'Completed upgrade advance does nothing.' );

$GLOBALS['cleanup_options'] = array();
$wpdb->rows    = array();
$wpdb->updates = array();
$wpdb->race    = array();
$wpdb->last_error = '';
for ( $i = 1; $i <= 550; ++$i ) {
	$wpdb->add_row( $i, 'Body ' . $i, 'Body ' . $i );
}
$first = $cleanup->advance();
$check( is_array( $first ) && false === $first['done'] && 500 === $first['cleared'] && 500 === $GLOBALS['cleanup_options'][ NoteTitleCleanup::OPTION ], 'Upgrade advance is bounded to five batches per run.' );
$second = $cleanup->advance();
$check( is_array( $second ) && true === $second['done'] && 50 === $second['cleared'] && NoteTitleCleanup::DONE === $GLOBALS['cleanup_options'][ NoteTitleCleanup::OPTION ], 'Interrupted bounded cleanup resumes and completes.' );

echo "notes-title-cleanup: {$checks} checks passed\n";
