<?php

declare(strict_types=1);

namespace Pandatask\Mcp;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;

final class RichContent {
	public const TASK_DESCRIPTION_MAX_LENGTH = 10000;
	public const PRIVATE_NOTE_MAX_LENGTH     = 100000;

	private const MERMAID_MAX_SOURCE_LENGTH = 50000;

	private static ?MarkdownConverter $converter = null;

	public static function plainTextToHtml( mixed $value ): string {
		$text = self::stringValue( $value );
		$text = preg_replace( '/\r\n?/', "\n", $text ) ?? $text;
		if ( '' === self::trimUnicode( $text ) ) {
			return '';
		}

		$paragraphs = preg_split( '/\n{2,}/', $text ) ?: array();
		return implode( '', array_map( static fn( string $paragraph ): string => '<p>' . str_replace( "\n", '<br>', self::escapeHtml( $paragraph ) ) . '</p>', $paragraphs ) );
	}

	public static function markdownToHtml( mixed $value ): string {
		$source = self::convertMermaidMarkdownFences( self::stringValue( $value ) );
		return (string) self::converter()->convert( $source );
	}

	/**
	 * @param array<string,mixed> $body
	 * @return array<string,mixed>
	 */
	public static function normalizeTaskDescriptionBody( array $body ): array {
		$normalized = $body;
		$format     = $normalized['description_format'] ?? null;
		unset( $normalized['description_format'] );

		if ( null !== $format && ! array_key_exists( 'description', $normalized ) ) {
			throw new \InvalidArgumentException( 'description_format requires description to be supplied in the same operation.' );
		}
		if ( ! array_key_exists( 'description', $normalized ) ) {
			return $normalized;
		}

		$description = self::stringValue( $normalized['description'] );
		switch ( $format ?? 'html' ) {
			case 'html':
				$normalized['description'] = $description;
				break;
			case 'markdown':
				$normalized['description'] = self::markdownToHtml( $description );
				break;
			case 'plain':
				$normalized['description'] = self::plainTextToHtml( $description );
				break;
			default:
				throw new \InvalidArgumentException( 'description_format must be html, markdown, or plain.' );
		}

		if ( self::javascriptLength( (string) $normalized['description'] ) > self::TASK_DESCRIPTION_MAX_LENGTH ) {
			throw new \InvalidArgumentException( 'Task description HTML must be 10000 JavaScript string code units or fewer after conversion; shorten the description and try again.' );
		}

		return $normalized;
	}

	/**
	 * @param array<int,mixed> $actions
	 * @return array<int,mixed>
	 */
	public static function normalizeBatchTaskDescriptions( array $actions ): array {
		foreach ( $actions as $index => $action ) {
			if ( ! is_array( $action ) || ! in_array( (string) ( $action['action'] ?? '' ), array( 'create_task', 'update_task' ), true ) ) {
				continue;
			}
			if ( ! isset( $action['data'] ) || ! is_array( $action['data'] ) || ! self::isAssociative( $action['data'] ) ) {
				continue;
			}
			$action['data'] = self::normalizeTaskDescriptionBody( $action['data'] );
			$actions[ $index ] = $action;
		}
		return $actions;
	}

	/**
	 * Ports the private-note mutation body.  Task and transport fields are
	 * intentionally omitted; the caller supplies the task path and dry-run
	 * handling separately.
	 *
	 * @param array<string,mixed> $input
	 * @return array<string,mixed>
	 */
	public static function privateNoteBody( array $input ): array {
		$format = $input['content_format'] ?? 'html';
		$content = match ( $format ) {
			'html'    => self::stringValue( $input['content'] ?? '' ),
			'markdown' => self::markdownToHtml( $input['content'] ?? '' ),
			'plain'   => self::plainTextToHtml( $input['content'] ?? '' ),
			default   => throw new \InvalidArgumentException( 'content_format must be html, markdown, or plain.' ),
		};

		if ( self::unicodeLength( $content ) > self::PRIVATE_NOTE_MAX_LENGTH ) {
			throw new \InvalidArgumentException( 'Working note HTML must be 100000 Unicode characters or fewer after conversion; shorten the note and try again.' );
		}

		return array(
			'content'                => $content,
			'share_with_assignees'   => $input['share_with_assignees'] ?? null,
			'share_with_supervisors' => $input['share_with_supervisors'] ?? null,
			'expected_version'       => $input['expected_version'] ?? null,
		);
	}

	private static function converter(): MarkdownConverter {
		if ( null === self::$converter ) {
			$environment = new Environment();
			$environment->addExtension( new CommonMarkCoreExtension() );
			$environment->addExtension( new GithubFlavoredMarkdownExtension() );
			self::$converter = new MarkdownConverter( $environment );
		}
		return self::$converter;
	}

	private static function convertMermaidMarkdownFences( string $markdown ): string {
		$pattern = '~(?<prefix>^|\n)(?<indent>[ \t]*)(?<fence>\x60{3,}|\x7E{3,})[ \t]*mermaid[^\n]*\n(?<source>[\s\S]*?)\n(?P=indent)(?P=fence)[ \t]*(?=\n|$)~i';
		$result  = preg_replace_callback(
			$pattern,
			static function ( array $match ): string {
				return $match['prefix'] . self::serializeMermaidFigure( $match['source'] );
			},
			$markdown
		);
		return is_string( $result ) ? $result : $markdown;
	}

	private static function serializeMermaidFigure( string $rawSource ): string {
		$source = preg_replace( '/\r\n?/', "\n", $rawSource ) ?? $rawSource;
		$source = self::trimUnicode( $source );
		$error  = self::validateMermaidSource( $source );
		if ( null !== $error ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- this is an exception message, not rendered output.
			throw new \InvalidArgumentException( $error );
		}

		// The legacy iarf-mermaid* class names are written alongside the
		// Pandatask names only for rollback safety to 1.9.8 and earlier; they
		// can go two releases after this one.
		return '<figure class="pandat69-mermaid iarf-mermaid">'
			. '<div class="pandat69-mermaid-header iarf-mermaid-header"><span class="pandat69-mermaid-badge iarf-mermaid-badge">Diagram</span><strong class="pandat69-mermaid-title iarf-mermaid-title">Imported diagram</strong></div>'
			. '<div class="pandat69-mermaid-stage iarf-mermaid-stage"><pre class="pandat69-mermaid-source iarf-mermaid-source"><code class="language-mermaid">'
			. self::escapeHtml( $source )
			. '</code></pre></div>'
			. '<span class="pandat69-mermaid-description iarf-mermaid-description">Mermaid diagram imported from Markdown.</span></figure>';
	}

	private static function validateMermaidSource( string $source ): ?string {
		if ( '' === $source ) {
			return 'Mermaid diagram source cannot be empty.';
		}
		if ( self::javascriptLength( $source ) > self::MERMAID_MAX_SOURCE_LENGTH ) {
			return 'Mermaid source must be 50000 characters or fewer.';
		}
		if ( preg_match( '/%%\s*\{[\s\S]*?\}%%/m', $source ) ) {
			return 'Mermaid init directives are not supported.';
		}
		if ( preg_match( '~^\s*---\s*\n([\s\S]*?)\n---\s*(?:\n|$)~', $source, $frontmatter ) && preg_match( '/(?:^|\n)\s*config\s*:/i', $frontmatter[1] ) ) {
			return 'Mermaid frontmatter configuration is not supported.';
		}
		if ( preg_match( '/(?:^|\n)\s*click\s+\S+/i', $source ) ) {
			return 'Mermaid click actions are not supported.';
		}
		return null;
	}

	private static function escapeHtml( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	private static function stringValue( mixed $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}
		return (string) $value;
	}

	private static function trimUnicode( string $value ): string {
		// Match ECMAScript String.prototype.trim(), including non-breaking and
		// ideographic spaces which PCRE's default \s class does not cover.
		$white_space = '\\x{0009}-\\x{000D}\\x{0020}\\x{00A0}\\x{1680}\\x{2000}-\\x{200A}\\x{2028}\\x{2029}\\x{202F}\\x{205F}\\x{3000}\\x{FEFF}';
		$trimmed    = preg_replace( '/^[' . $white_space . ']+|[' . $white_space . ']+$/u', '', $value );
		return is_string( $trimmed ) ? $trimmed : trim( $value );
	}

	private static function javascriptLength( string $value ): int {
		return (int) ( strlen( mb_convert_encoding( $value, 'UTF-16LE', 'UTF-8' ) ) / 2 );
	}

	private static function unicodeLength( string $value ): int {
		return (int) mb_strlen( $value, 'UTF-8' );
	}

	/** @param array<int|string,mixed> $value */
	private static function isAssociative( array $value ): bool {
		return ! array_is_list( $value );
	}
}
