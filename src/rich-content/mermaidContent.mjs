import { formatNumber } from '../dateFormat.mjs';
import { __, sprintf } from '@wordpress/i18n';

export const MERMAID_MAX_SOURCE_LENGTH = 50_000;
const MERMAID_MAX_TITLE_LENGTH = 180;
const MERMAID_MAX_CAPTION_LENGTH = 500;
const MERMAID_MAX_DESCRIPTION_LENGTH = 1_200;

const clampText = ( value, maxLength ) =>
	String( value ?? '' )
		.replace( /\r\n?/g, '\n' )
		.trim()
		.slice( 0, maxLength );

const normalizeSource = ( value ) =>
	String( value ?? '' )
		.replace( /\r\n?/g, '\n' )
		.trim();

export const normalizeMermaidContent = ( value = {} ) => ( {
	// Preserve oversized source so validation can reject it visibly instead of
	// silently changing what the user typed or uploaded.
	source: normalizeSource( value.source ),
	title: clampText( value.title, MERMAID_MAX_TITLE_LENGTH ),
	caption: clampText( value.caption, MERMAID_MAX_CAPTION_LENGTH ),
	description: clampText( value.description, MERMAID_MAX_DESCRIPTION_LENGTH ),
} );

export const validateMermaidSource = ( rawSource ) => {
	const source = String( rawSource ?? '' )
		.replace( /\r\n?/g, '\n' )
		.trim();

	if ( ! source ) {
		return __( 'Enter a Mermaid diagram definition.', 'pandatask' );
	}
	if ( source.length > MERMAID_MAX_SOURCE_LENGTH ) {
		return sprintf(
			/* translators: %s: maximum number of characters. */
			__( 'Diagram source must be %s characters or fewer.', 'pandatask' ),
			formatNumber( MERMAID_MAX_SOURCE_LENGTH )
		);
	}
	if ( /%%\s*\{[\s\S]*?\}%%/m.test( source ) ) {
		return __( 'Mermaid init directives are not supported.', 'pandatask' );
	}

	const frontmatter = source.match(
		/^\s*---\s*\n([\s\S]*?)\n---\s*(?:\n|$)/
	);
	if ( frontmatter && /(^|\n)\s*config\s*:/i.test( frontmatter[ 1 ] ) ) {
		return __(
			'Mermaid frontmatter configuration is not supported.',
			'pandatask'
		);
	}
	if ( /(^|\n)\s*click\s+\S+/i.test( source ) ) {
		return __(
			'Mermaid click actions and external navigation are not supported.',
			'pandatask'
		);
	}

	return null;
};

const escapeRichTextHtml = ( value ) =>
	String( value ?? '' )
		.replace( /&/g, '&amp;' )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' )
		.replace( /"/g, '&quot;' )
		.replace( /'/g, '&#039;' );

export const serializeMermaidFigure = ( value = {} ) => {
	const content = normalizeMermaidContent( value );
	const validationError = validateMermaidSource( content.source );
	if ( validationError ) {
		throw new Error( validationError );
	}
	// The legacy iarf-mermaid* class names are written alongside the
	// Pandatask names only for rollback safety to 1.9.8 and earlier; they can
	// go two releases after this one.
	const title = content.title
		? `<strong class="pandat69-mermaid-title iarf-mermaid-title">${ escapeRichTextHtml(
				content.title
			) }</strong>`
		: '';
	const caption = content.caption
		? `<figcaption class="pandat69-mermaid-caption iarf-mermaid-caption">${ escapeRichTextHtml(
				content.caption
			) }</figcaption>`
		: '';
	const description = content.description
		? `<span class="pandat69-mermaid-description iarf-mermaid-description">${ escapeRichTextHtml(
				content.description
			) }</span>`
		: '';

	return [
		'<figure class="pandat69-mermaid iarf-mermaid">',
		`<div class="pandat69-mermaid-header iarf-mermaid-header"><span class="pandat69-mermaid-badge iarf-mermaid-badge">${ __( 'Diagram', 'pandatask' ) }</span>${ title }</div>`,
		`<div class="pandat69-mermaid-stage iarf-mermaid-stage"><pre class="pandat69-mermaid-source iarf-mermaid-source"><code class="language-mermaid">${ escapeRichTextHtml(
			content.source
		) }</code></pre></div>`,
		caption,
		description,
		'</figure>',
	].join( '' );
};

// Stored descriptions from before the rename use iarf-mermaid classes; both
// spellings keep rendering, and new content is written with pandat69-*.
const MERMAID_CLASSES = ( name ) =>
	`.pandat69-mermaid-${ name }, .iarf-mermaid-${ name }`;

export const readMermaidFigure = ( figure ) =>
	normalizeMermaidContent( {
		source:
			figure.querySelector(
				`.pandat69-mermaid-source code, .iarf-mermaid-source code`
			)?.textContent || '',
		title:
			figure.querySelector( MERMAID_CLASSES( 'title' ) )?.textContent ||
			'',
		caption:
			figure.querySelector( MERMAID_CLASSES( 'caption' ) )?.textContent ||
			'',
		description:
			figure.querySelector( MERMAID_CLASSES( 'description' ) )
				?.textContent || '',
	} );

const MERMAID_FENCE =
	/(^|\n)([ \t]*)(`{3,}|~{3,})[ \t]*mermaid[^\n]*\n([\s\S]*?)\n\2\3[ \t]*(?=\n|$)/gi;

export const convertMermaidMarkdownFences = ( markdown ) =>
	String( markdown ?? '' ).replace(
		MERMAID_FENCE,
		( _match, prefix, _indent, _fence, source ) =>
			`${ prefix }${ serializeMermaidFigure( {
				source,
				title: __( 'Imported diagram', 'pandatask' ),
				description: __(
					'Mermaid diagram imported from Markdown.',
					'pandatask'
				),
			} ) }`
	);

export const plainTextToHtml = ( value ) => {
	const text = String( value ?? '' ).replace( /\r\n?/g, '\n' );
	if ( ! text.trim() ) {
		return '';
	}

	return text
		.split( /\n{2,}/ )
		.map(
			( paragraph ) =>
				`<p>${ escapeRichTextHtml( paragraph ).replace(
					/\n/g,
					'<br>'
				) }</p>`
		)
		.join( '' );
};

export const looksLikeHtml = ( value ) =>
	/<\/?[a-z][^>]*>/i.test( String( value ?? '' ) );

export const defaultMermaidSource = `flowchart LR
    A[Starting point] --> B{Decision}
    B -->|Yes| C[Next step]
    B -->|No| D[Alternative]`;
