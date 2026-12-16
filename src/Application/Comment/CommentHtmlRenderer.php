<?php
/**
 * Renders stored comment text to display HTML.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Comment;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\MarkdownConverter;

/**
 * Renders stored comment text to the small Markdown subset comments support:
 * emphasis, inline code, links (including autolinked bare URLs) and lists.
 * Descriptions render stored HTML through TaskDescriptionService; comments
 * are stored as text, so they are converted here and sanitised to the same
 * post-profile subset before the client displays them. Mention markup
 * (@[Display](id)) is protected from the Markdown pass and restored as a
 * mention span afterwards.
 */
final class CommentHtmlRenderer {

	/**
	 * Shared Markdown converter for comment text.
	 *
	 * @var MarkdownConverter|null
	 */
	private static $converter;

	/**
	 * Render one stored comment to the supported Markdown subset.
	 *
	 * @param string $comment_text Stored comment text or legacy HTML.
	 * @return string Sanitised HTML for display.
	 */
	public static function render( $comment_text ) {
		$text = preg_replace( '/\r\n?/', "\n", (string) $comment_text ) ?? (string) $comment_text;
		if ( '' === trim( $text ) ) {
			return '';
		}

		// Inline code is lifted out first so tag-like text inside it
		// (for example `<div>`) survives as visible code, not markup.
		$codes = array();
		$text  = preg_replace_callback(
			'/`([^`\n]+)`/',
			static function ( $matches ) use ( &$codes ) {
				$codes[] = $matches[1];
				return "\u{E000}code" . ( count( $codes ) - 1 ) . "\u{E001}";
			},
			$text
		) ?? $text;

		$mentions = array();
		$text     = preg_replace_callback(
			'/@\[([^\]]+)\]\(([^)]+)\)/',
			static function ( $matches ) use ( &$mentions ) {
				$mentions[] = $matches[1];
				return "\u{E000}mention" . ( count( $mentions ) - 1 ) . "\u{E001}";
			},
			$text
		) ?? $text;

		// Stored comments may carry old HTML (writes pass wp_kses_post).
		// Reduce it to its text and paragraph breaks so the Markdown pass
		// below is the only source of markup.
		$text = preg_replace( '#<br\s*/?>#i', "\n", $text ) ?? $text;
		$text = preg_replace( '#</p>#i', "\n\n", $text ) ?? $text;
		$text = preg_replace( '#</(?:li|ul|ol|div|blockquote|tr)>#i', "\n", $text ) ?? $text;
		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		$html = (string) self::converter()->convert( $text );

		$allowed = array(
			'p'      => array(),
			'br'     => array(),
			'strong' => array(),
			'em'     => array(),
			'code'   => array(),
			'a'      => array(
				'href'   => true,
				'title'  => true,
				'target' => true,
				'rel'    => true,
			),
			'ul'     => array(),
			'ol'     => array(),
			'li'     => array(),
		);
		$html    = wp_kses( $html, $allowed );

		$html = preg_replace_callback(
			'/<a\b([^>]*)>/i',
			static function ( $matches ) {
				$attributes = $matches[1];
				if ( false === stripos( $attributes, 'href=' ) || false !== stripos( $attributes, 'target=' ) ) {
					return $matches[0];
				}
				return '<a target="_blank" rel="noopener noreferrer"' . $attributes . '>';
			},
			$html
		) ?? $html;

		// Restore lifted mentions and code spans as markup in text
		// nodes only. A token inside a tag (for example in a link
		// title) degrades to its plain text instead of breaking
		// the attribute with injected markup.
		$html = preg_replace_callback(
			'/(<[^>]*>)|(\x{E000}(mention|code)(\d+)\x{E001})/u',
			static function ( $matches ) use ( $mentions, $codes ) {
				if ( '' !== $matches[1] ) {
					return preg_replace_callback(
						'/\x{E000}(mention|code)(\d+)\x{E001}/u',
						static function ( $inner ) use ( $mentions, $codes ) {
							if ( 'mention' === $inner[1] ) {
								return '@' . htmlspecialchars( $mentions[ (int) $inner[2] ] ?? '', ENT_QUOTES, 'UTF-8' );
							}
							return '`' . htmlspecialchars( $codes[ (int) $inner[2] ] ?? '', ENT_QUOTES, 'UTF-8' ) . '`';
						},
						$matches[1]
					);
				}
				if ( 'mention' === $matches[3] ) {
					return '<strong class="pandat69-mention-display">@' . htmlspecialchars( $mentions[ (int) $matches[4] ] ?? '', ENT_QUOTES, 'UTF-8' ) . '</strong>';
				}
				return '<code>' . htmlspecialchars( $codes[ (int) $matches[4] ] ?? '', ENT_QUOTES, 'UTF-8' ) . '</code>';
			},
			$html
		) ?? $html;

		return trim( $html );
	}

	/**
	 * Build the shared converter: CommonMark core plus bare-URL autolinking.
	 *
	 * @return MarkdownConverter
	 */
	private static function converter() {
		if ( null === self::$converter ) {
			// Load Composer's autoloader lazily, like the MCP endpoint does,
			// because comment rendering is the other reader of a package.
			if ( ! class_exists( Environment::class ) ) {
				$autoload = dirname( __DIR__, 3 ) . '/vendor/autoload.php';
				if ( is_readable( $autoload ) ) {
					require_once $autoload;
				}
			}
			$environment = new Environment(
				array(
					'allow_unsafe_links'      => false,
					'html_input'              => 'escape',
					'max_delimiters_per_line' => 20,
					'max_nesting_level'       => 20,
				)
			);
			$environment->addExtension( new CommonMarkCoreExtension() );
			$environment->addExtension( new AutolinkExtension() );
			self::$converter = new MarkdownConverter( $environment );
		}
		return self::$converter;
	}
}
