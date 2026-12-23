<?php
/**
 * The Markdown a desktop capture can carry.
 *
 * @package Pandatask
 */

namespace Pandatask\Application\Capture;

use League\CommonMark\Environment\EnvironmentBuilderInterface;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\Autolink\EmailAutolinkParser;
use League\CommonMark\Extension\Autolink\UrlAutolinkParser;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Delimiter\Processor\EmphasisDelimiterProcessor;
use League\CommonMark\Extension\CommonMark\Node;
use League\CommonMark\Extension\CommonMark\Parser;
use League\CommonMark\Extension\CommonMark\Renderer;
use League\CommonMark\Extension\ConfigurableExtensionInterface;
use League\CommonMark\Node as CoreNode;
use League\CommonMark\Parser\Inline\NewlineParser;
use League\CommonMark\Renderer as CoreRenderer;
use League\Config\ConfigurationBuilderInterface;
use UnexpectedValueException;

require_once dirname( __DIR__, 3 ) . '/vendor/autoload.php';

/**
 * CommonMark without the parts that would swallow typed text: HTML, images,
 * entities and indented code are left as the characters the person wrote.
 */
final class CaptureMarkdownExtension implements ConfigurableExtensionInterface {
	/**
	 * Construct.
	 *
	 * @param string $source The text as it was typed.
	 */
	public function __construct( private string $source ) {}

	/**
	 * Reuse the core options, which the list and link classes read.
	 *
	 * @param ConfigurationBuilderInterface $builder Configuration.
	 */
	public function configureSchema( ConfigurationBuilderInterface $builder ): void {
		( new CommonMarkCoreExtension() )->configureSchema( $builder );
	}

	/**
	 * Register the supported syntax with the priorities CommonMark gives it.
	 *
	 * @param EnvironmentBuilderInterface $environment Environment.
	 */
	public function register( EnvironmentBuilderInterface $environment ): void {
		$environment
			->addBlockStartParser( new Parser\Block\BlockQuoteStartParser(), 70 )
			->addBlockStartParser( new Parser\Block\HeadingStartParser(), 60 )
			->addBlockStartParser( new Parser\Block\FencedCodeStartParser(), 50 )
			->addBlockStartParser( new Parser\Block\ThematicBreakStartParser(), 20 )
			->addBlockStartParser( new Parser\Block\ListBlockStartParser(), 10 )
			->addInlineParser( new NewlineParser(), 200 )
			->addInlineParser( new Parser\Inline\BacktickParser(), 150 )
			->addInlineParser( new Parser\Inline\EscapableParser(), 80 )
			->addInlineParser( new Parser\Inline\AutolinkParser(), 50 )
			->addInlineParser( new Parser\Inline\CloseBracketParser(), 30 )
			->addInlineParser( new Parser\Inline\OpenBracketParser(), 20 )
			->addInlineParser( new EmailAutolinkParser() )
			->addInlineParser( new UrlAutolinkParser( array( 'http', 'https' ), 'https' ) )
			->addDelimiterProcessor( new EmphasisDelimiterProcessor( '*' ) )
			->addDelimiterProcessor( new EmphasisDelimiterProcessor( '_' ) )
			->addRenderer( CoreNode\Block\Document::class, new CoreRenderer\Block\DocumentRenderer() )
			->addRenderer( CoreNode\Block\Paragraph::class, new CoreRenderer\Block\ParagraphRenderer() )
			->addRenderer( Node\Block\BlockQuote::class, new Renderer\Block\BlockQuoteRenderer() )
			->addRenderer( Node\Block\FencedCode::class, new Renderer\Block\FencedCodeRenderer() )
			->addRenderer( Node\Block\Heading::class, new Renderer\Block\HeadingRenderer() )
			->addRenderer( Node\Block\ListBlock::class, new Renderer\Block\ListBlockRenderer() )
			->addRenderer( Node\Block\ListItem::class, new Renderer\Block\ListItemRenderer() )
			->addRenderer( Node\Block\ThematicBreak::class, new Renderer\Block\ThematicBreakRenderer() )
			->addRenderer( CoreNode\Inline\Newline::class, new CoreRenderer\Inline\NewlineRenderer() )
			->addRenderer( CoreNode\Inline\Text::class, new CoreRenderer\Inline\TextRenderer() )
			->addRenderer( Node\Inline\Code::class, new Renderer\Inline\CodeRenderer() )
			->addRenderer( Node\Inline\Emphasis::class, new Renderer\Inline\EmphasisRenderer() )
			->addRenderer( Node\Inline\Link::class, new Renderer\Inline\LinkRenderer() )
			->addRenderer( Node\Inline\Strong::class, new Renderer\Inline\StrongRenderer() )
			->addEventListener( DocumentParsedEvent::class, array( $this, 'write_out_other_links' ) );
	}

	/**
	 * A link a note cannot hold, such as one to a local file, keeps its address as text.
	 *
	 * @param DocumentParsedEvent $event Parsed text.
	 * @throws UnexpectedValueException When the address cannot be shown as it was typed.
	 */
	public function write_out_other_links( DocumentParsedEvent $event ): void {
		$links = array();
		foreach ( $event->getDocument()->iterator() as $node ) {
			if ( $node instanceof Node\Inline\Link && 1 !== preg_match( '#^(?:https?://|mailto:|tel:)#i', $node->getUrl() ) ) {
				$links[] = $node;
			}
		}
		foreach ( $links as $link ) {
			if ( 1 === preg_match( '#^www\.#i', $link->getUrl() ) ) {
				$link->setUrl( 'https://' . $link->getUrl() );
				continue;
			}
			// The parser decodes some addresses, and a link's title has no place here.
			if ( ! str_contains( $this->source, '(' . $link->getUrl() . ')' ) ) {
				throw new UnexpectedValueException( 'The address was typed differently.' );
			}
			if ( '' !== $link->getUrl() ) {
				$link->insertAfter( new CoreNode\Inline\Text( ' (' . $link->getUrl() . ')' ) );
			}
			foreach ( $link->children() as $child ) {
				$link->insertBefore( $child );
			}
			$link->detach();
		}
	}
}
