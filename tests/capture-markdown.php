<?php
/** Markdown typed into the desktop client becomes note HTML without losing words. */

declare(strict_types=1);

function wp_strip_all_tags( string $html, bool $remove_breaks = false ): string { return strip_tags( $html ); }

// As in WordPress: the plugin's own classes load by themselves, Composer's packages do not.
defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/src/autoload.php';

use Pandatask\Application\Capture\CaptureMarkdown;

$checks = 0;
$same = static function ( mixed $expected, mixed $actual, string $message ) use ( &$checks ): void {
	++$checks;
	if ( $expected !== $actual ) { throw new RuntimeException( $message . "\nExpected: " . var_export( $expected, true ) . "\nActual: " . var_export( $actual, true ) ); }
};
$html = static fn( string $text ): ?string => CaptureMarkdown::html( array( 'content_format' => 'markdown', 'text' => $text ) );

foreach ( array(
	'marks and line breaks'     => array( "**Buy** milk\nand *eggs*", "<p><strong>Buy</strong> milk<br>\nand <em>eggs</em></p>\n" ),
	'lists'                     => array( "- one\n- two\n\n1. first", "<ul>\n<li>one</li>\n<li>two</li>\n</ul>\n<ol>\n<li>first</li>\n</ol>\n" ),
	'quotes'                    => array( "> said\n\nreply", "<blockquote>\n<p>said</p>\n</blockquote>\n<p>reply</p>\n" ),
	'links'                     => array( '[site](https://example.test/a?b=1&c=2) or www.example.test', "<p><a href=\"https://example.test/a?b=1&amp;c=2\">site</a> or <a href=\"https://www.example.test\">www.example.test</a></p>\n" ),
	'link without its scheme'   => array( '[site](www.example.test)', "<p><a href=\"https://www.example.test\">site</a></p>\n" ),
	'addresses a note refuses'  => array( '[**my** file](file:///synthetic/a.odt) [x](javascript:alert) [y](notes/1)', "<p><strong>my</strong> file (file:///synthetic/a.odt) x (javascript:alert) y (notes/1)</p>\n" ),
	'typed HTML'                => array( "<div>\n**x** <b>y</b>\n</div>", "<p>&lt;div&gt;<br>\n<strong>x</strong> &lt;b&gt;y&lt;/b&gt;<br>\n&lt;/div&gt;</p>\n" ),
	'image'                     => array( '![plan](https://example.test/a.png)', "<p>!<a href=\"https://example.test/a.png\">plan</a></p>\n" ),
	'entities and stray signs'  => array( '&copy; snake_case_name 2 * 3 * 4 \*', "<p>&amp;copy; snake_case_name 2 * 3 * 4 *</p>\n" ),
	'indented text'             => array( '    not code', "<p>not code</p>\n" ),
	'code'                      => array( "`a` b", "<p><code>a</code> b</p>\n" ),
) as $case => list( $text, $expected ) ) {
	$same( $expected, $html( $text ), 'Converted: ' . $case );
}

$same( null, CaptureMarkdown::html( array( 'text' => '**x**' ) ), 'Unmarked text is not converted.' );
$same( null, $html( " \n" ), 'Blank text is not converted.' );
$same( null, $html( "[todo]: call\n\n**x**" ), 'A link definition would vanish, so the text stays plain.' );
foreach ( array( '[a](x&amp;y)', '[a](x\_y)', '[a](<local file.txt>)', '[a](file:///synthetic/a.odt "The plan")' ) as $typed ) {
	$same( null, $html( $typed ), 'An address that would read differently leaves the text plain: ' . $typed );
}

$same( array( 'Buy milk', 'one', 'two & three' ), array_values( array_filter( array_map( 'trim', CaptureMarkdown::lines( (string) $html( "**Buy** milk\n- one\n- two & *three*" ) ) ) ) ), 'Lines hold the words only.' );

// Full-size input made to be slow or to grow must still be answered.
foreach ( array( '>', '*a_ ', '[', '[a](', "- a\n", '`', '&', 'www.a.b ' ) as $piece ) {
	$started = microtime( true );
	$result  = $html( substr( str_repeat( $piece, 65536 ), 0, 65536 ) );
	$same( true, null === $result || strlen( $result ) <= 524288, 'Bounded output: ' . trim( $piece ) );
	$same( true, microtime( true ) - $started < 10, 'Bounded time: ' . trim( $piece ) );
}

echo 'capture-markdown: ' . $checks . " checks passed\n";
