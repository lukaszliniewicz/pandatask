<?php
/**
 * Formatted text in desktop captures.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Capture;

use League\CommonMark\Environment\Environment;
use League\CommonMark\MarkdownConverter;
use Throwable;

/** Turns the Markdown typed into Capture into note HTML. */
final class CaptureMarkdown {
	private const MAX_HTML_BYTES = 524288;

	/**
	 * Converted text, or null when the capture is better kept as plain text.
	 *
	 * Formatting never holds a capture back: whatever cannot be converted
	 * without losing words is stored as it was typed.
	 *
	 * @param array $manifest Validated manifest.
	 * @return string|null HTML that still needs the usual sanitising.
	 */
	public static function html( array $manifest ): ?string {
		if ( 'markdown' !== ( $manifest['content_format'] ?? null ) || 1 !== preg_match( '/\S/u', $manifest['text'] ) ) {
			return null;
		}
		// WordPress starts the plugin without its Composer packages.
		$autoload = dirname( __DIR__, 3 ) . '/vendor/autoload.php';
		if ( ! is_readable( $autoload ) ) {
			return null;
		}
		require_once $autoload;
		try {
			$environment = new Environment(
				array(
					// A line break in a quick note is meant as one.
					'renderer'                => array( 'soft_break' => "<br>\n" ),
					'max_nesting_level'       => 20,
					'max_delimiters_per_line' => 1000,
				)
			);
			$environment->addExtension( new CaptureMarkdownExtension( $manifest['text'] ) );
			$rendered = ( new MarkdownConverter( $environment ) )->convert( $manifest['text'] );
		} catch ( Throwable ) {
			return null;
		}
		// CommonMark leaves link definitions out of its output.
		if ( count( $rendered->getDocument()->getReferenceMap() ) > 0 ) {
			return null;
		}
		$html = $rendered->getContent();
		return '' === trim( $html ) || strlen( $html ) > self::MAX_HTML_BYTES ? null : $html;
	}

	/**
	 * The words of converted text, one entry for each line a person sees.
	 *
	 * @param string $html Converted text.
	 * @return string[] Plain lines.
	 */
	public static function lines( string $html ): array {
		$broken = (string) preg_replace( '#<br\s*/?>|</?(?:p|h[1-6]|li|ul|ol|blockquote|pre|hr)\b[^>]*>#i', "\n", $html );
		return explode( "\n", html_entity_decode( wp_strip_all_tags( $broken ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
