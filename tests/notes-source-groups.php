<?php
/** Which notes belong to the same text; no live database. */
declare(strict_types=1);

function wp_parse_url( string $url ): array|false { return parse_url( $url ); }

require_once dirname( __DIR__ ) . '/src/Domain/Note/NoteSourceGroup.php';

use Pandatask\Domain\Note\NoteSourceGroup;

$checks = 0;
$check  = static function ( bool $condition, string $message ) use ( &$checks ): void {
	++$checks;
	if ( ! $condition ) {
		fwrite( STDERR, $message . PHP_EOL );
		exit( 1 );
	}
};
$web     = static fn( string $url, string $title = '' ): array => array( 'namespace' => 'web', 'url' => $url, 'title' => $title, 'external_id' => '', 'locator_json' => '{}' );
$desktop = static fn( array $observation ): array => array( 'namespace' => 'pandatask-capture:v1', 'url' => '', 'title' => '', 'external_id' => 'capture', 'locator_json' => json_encode( array( 'observation' => $observation ) ) );
$group   = static fn( array ...$sources ): array => NoteSourceGroup::from_sources( $sources );
$key     = static fn( array $source ): string => $group( $source )['source_key'];

$article = $key( $web( 'https://example.test/reading/one' ) );
foreach ( array( 'http://www.example.test/reading/one/', 'https://EXAMPLE.test/reading/one#part-2', 'https://example.test/reading/one?utm_source=mail&fbclid=x' ) as $same ) {
	$check( $article === $key( $web( $same ) ), 'The same page: ' . $same );
}
foreach ( array( 'https://example.test/reading/two', 'https://example.test/reading/one?id=2', 'https://example.test/reading/one#/chapter/2', 'https://example.test:8080/reading/one', 'https://example.test/Reading/One' ) as $other ) {
	$check( $article !== $key( $web( $other ) ), 'Another page: ' . $other );
}
$seen = $group( $desktop( array( 'application' => 'Firefox', 'window' => 'One — Mozilla Firefox', 'document_title' => 'One', 'document_uri' => 'https://example.test/reading/one#x' ) ) );
$check( $article === $seen['source_key'] && 'One' === $seen['source_title'] && 'https://example.test/reading/one#x' === $seen['source_url'], 'Capture and the browser extension agree on a page.' );
$check( 'example.test/reading/one' === $group( $web( 'https://example.test/reading/one' ) )['source_title'], 'A page without a title is named by its address.' );

$file = $group( $desktop( array( 'application' => 'Reader', 'window' => 'case', 'document_uri' => 'file:///srv/reading/A%20case.pdf#page=3' ) ) );
$check( 'case' === $file['source_title'] && '' === $file['source_url'], 'A local document has a name and no link.' );
$check( $file['source_key'] === $key( $desktop( array( 'file_locator' => '/srv/reading/A case.pdf' ) ) ), 'A local document is recognised by its path.' );
$check( 'A case.pdf' === $group( $desktop( array( 'file_locator' => '/srv/reading/A case.pdf' ) ) )['source_title'], 'Without a title, its file name is shown.' );

$window = $group( $desktop( array( 'application' => 'Google Chrome', 'window' => 'On group memory - Google Chrome' ) ) );
$check( 'On group memory' === $window['source_title'], 'The name of the application is not part of the title.' );
$check( $window['source_key'] === $key( $desktop( array( 'application' => 'Firefox', 'window' => 'On Group Memory — Mozilla Firefox' ) ) ), 'Without an address, the title decides.' );
$check( 'Notes - part two' === $group( $desktop( array( 'application' => 'Reader', 'window' => 'Notes - part two' ) ) )['source_title'], 'A dash inside a title stays.' );

$check( NoteSourceGroup::NONE === $group() && NoteSourceGroup::NONE === $group( $desktop( array() ) ) && NoteSourceGroup::NONE === $group( array( 'namespace' => 'pandatask-capture:v1', 'locator_json' => '{"observation":null}', 'external_id' => 'capture' ) ), 'A typed note stands on its own.' );
$check( $article === $group( $desktop( array() ), $web( 'https://example.test/reading/one' ) )['source_key'], 'The first source that names a text counts.' );
$check( 255 === mb_strlen( $group( $web( 'https://example.test/long', str_repeat( 'ż', 300 ) ) )['source_title'] ), 'A long title is cut between characters.' );

$one   = $web( 'https://example.test/one', 'One' );
$two   = $web( 'https://example.test/two', 'Two' );
$note  = array( 'id' => 1 ) + $group( $one );
$check( $group( $two ) === NoteSourceGroup::follow( $note, array( $one ), array( $two ) ), 'An edited source takes the note along.' );
$check( array() === NoteSourceGroup::follow( $note, array( $one ), array( $one, $two ) ), 'A further source changes nothing.' );
$check( NoteSourceGroup::NONE === NoteSourceGroup::follow( $note, array( $one ), array() ), 'Without its source the note stands alone.' );
$check( array() === NoteSourceGroup::follow( array( 'id' => 1 ) + $group( $two ), array( $one ), array() ), 'A note moved by hand stays where it was put.' );
$check( array() === NoteSourceGroup::follow( array( 'id' => 1 ) + NoteSourceGroup::NONE, array( $one ), array( $two ) ), 'A note taken out by hand stays out.' );
$check( null === NoteSourceGroup::project( array( 'id' => 1 ) ) && 'One' === NoteSourceGroup::project( $note )['title'], 'Notes saved before groups existed can still be read.' );

echo 'notes-source-groups: ' . $checks . " checks passed\n";
