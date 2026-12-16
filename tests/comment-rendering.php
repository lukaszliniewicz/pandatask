<?php

/**
 * Focused checks for the comment Markdown subset renderer (I-07).
 *
 * Run with: php tests/comment-rendering.php
 */

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
    function wp_strip_all_tags( $text ) {
        return strip_tags( (string) $text );
    }
}

if ( ! function_exists( 'wp_kses' ) ) {
    function wp_kses( $value, $allowed_html ) {
        $allowed = array_map(
            static function ( $tag ) {
                return '<' . $tag . '>';
            },
            array_keys( (array) $allowed_html )
        );
        return strip_tags( (string) $value, implode( '', $allowed ) );
    }
}

// Do not preload Composer's autoloader: the renderer must load it itself in a
// real plugin request, where nothing else has loaded vendor/autoload.php.
require_once dirname( __DIR__ ) . '/src/Application/Comment/CommentHtmlRenderer.php';

use Pandatask\Application\Comment\CommentHtmlRenderer;

$failures = array();
$assert_contains = static function ( $needle, $haystack, $message ) use ( &$failures ) {
    if ( false === strpos( (string) $haystack, $needle ) ) {
        $failures[] = $message . ' Expected to contain ' . var_export( $needle, true ) . ', received ' . var_export( $haystack, true ) . '.';
    }
};
$assert_not_contains = static function ( $needle, $haystack, $message ) use ( &$failures ) {
    if ( false !== strpos( (string) $haystack, $needle ) ) {
        $failures[] = $message . ' Expected not to contain ' . var_export( $needle, true ) . ', received ' . var_export( $haystack, true ) . '.';
    }
};

$html = CommentHtmlRenderer::render( 'This is **bold** and *italic* with `code`.' );
$assert_contains( '<strong>bold</strong>', $html, 'Bold must render.' );
$assert_contains( '<em>italic</em>', $html, 'Italic must render.' );
$assert_contains( '<code>code</code>', $html, 'Inline code must render.' );

$html = CommentHtmlRenderer::render( 'See [the guidelines](https://example.org/guidelines) and https://example.org/news for details.' );
$assert_contains( 'href="https://example.org/guidelines"', $html, 'A Markdown link must keep its href.' );
$assert_contains( 'rel="noopener noreferrer"', $html, 'A Markdown link must carry a safe rel from the server render.' );
$assert_contains( 'href="https://example.org/news"', $html, 'A bare URL must autolink.' );

$html = CommentHtmlRenderer::render( "Please check:\n\n- First point\n- Second point\n\n1. One\n2. Two" );
$assert_contains( '<ul>', $html, 'A bullet list must render.' );
$assert_contains( '<li>First point</li>', $html, 'List items must render.' );
$assert_contains( '<ol>', $html, 'A numbered list must render.' );

$html = CommentHtmlRenderer::render( 'Thanks @[Ada Example](8) for this.' );
$assert_contains( '<strong class="pandat69-mention-display">@Ada Example</strong>', $html, 'A mention must render as a mention span, not a Markdown link.' );
$assert_not_contains( '](8)', $html, 'Mention markup must not leak into the rendered HTML.' );

$html = CommentHtmlRenderer::render( 'Text <script>alert(1)</script> and <strong>old html</strong> plain.' );
$assert_not_contains( '<script>', $html, 'Script tags must never survive rendering.' );
$assert_contains( 'alert(1)', $html, 'Stripped tag text stays as plain text.' );
$assert_contains( 'old html', $html, 'Old HTML from stored comments is reduced to text.' );

$html = CommentHtmlRenderer::render( 'Click [here](javascript:alert(1)) now.' );
$assert_not_contains( 'javascript:', $html, 'Unsafe link protocols must not survive.' );

$html = CommentHtmlRenderer::render( '# Heading\n\nBody text with a [link](https://example.test).' );
$assert_not_contains( '<h1>', $html, 'Headings are outside the comment subset.' );
$assert_contains( 'Heading', $html, 'Heading text is kept as plain text.' );

$html = CommentHtmlRenderer::render( "Line one\nLine two." );
$assert_contains( '<p>Line one' . "\n" . 'Line two.</p>', $html, 'Single line breaks stay inside one paragraph.' );

$html = CommentHtmlRenderer::render( '&lt;div&gt;not markup&lt;/div&gt;' );
$assert_contains( '&lt;div&gt;', $html, 'Entity-encoded HTML must stay visible text, never become markup.' );
$assert_not_contains( '<div>', $html, 'Entity-encoded tags must not render as elements.' );

$html = CommentHtmlRenderer::render( 'Use `<div>` in code.' );
$assert_contains( '<code>&lt;div&gt;</code>', $html, 'Tag-like text inside inline code must render as visible code.' );
$assert_not_contains( '<div>', $html, 'Inline code must not emit real elements.' );

$html = CommentHtmlRenderer::render( '[x](https://a.test "@[Bob](3) hi")' );
$assert_not_contains( "\u{E000}", $html, 'Lifted mention tokens must never leak into the output.' );
$assert_contains( 'title="@Bob hi"', $html, 'A mention inside a link title must degrade to plain text in the attribute.' );
$assert_not_contains( '<strong', $html, 'A mention inside a link title must not inject markup into the attribute.' );

$html = CommentHtmlRenderer::render( str_repeat( '>', 30000 ) );
$assert_contains( '&gt;', $html, 'Pathological delimiter runs must still render (bounded converter).' );

if ( '' !== CommentHtmlRenderer::render( '   ' ) ) {
    $failures[] = 'A blank comment must render to an empty string.';
}

if ( $failures ) {
    fwrite( STDERR, implode( "\n", $failures ) . "\n" );
    exit( 1 );
}

echo "comment-rendering: ok\n";
