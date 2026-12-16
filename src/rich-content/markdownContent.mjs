import { __, sprintf } from '@wordpress/i18n';
import { marked } from 'marked';
import { convertMermaidMarkdownFences } from './mermaidContent.mjs';
import { formatNumber } from '../dateFormat.mjs';

export const TASK_DESCRIPTION_MAX_LENGTH = 10_000;

const BLOCK_MARKDOWN_PATTERNS = [
	/^ {0,3}#{1,6}(?:[ \t]+|$)/m,
	/^ {0,3}>[ \t]+/m,
	/^ {0,3}(?:[-+*]|\d+[.)])[ \t]+\S/m,
	/^ {0,3}(?:`{3,}|~{3,})/m,
	/^ {0,3}(?:-{3,}|_{3,}|\*{3,})[ \t]*$/m,
	/^ {0,3}\[[^\]]+\]:[ \t]+\S+/m,
];

const INLINE_MARKDOWN_PATTERNS = [
	/(?:^|[^\\])!\[[^\]]*\](?:\([^\n)]*\)|\[[^\]]*\])/,
	/(?:^|[^\\])\[[^\]]+\]\([^\n)]+\)/,
	/(?:^|[^\\])\*\*(?=\S)[\s\S]*?\S\*\*/,
	/(?:^|[^\\])__(?=\S)[\s\S]*?\S__/,
	/(?:^|[^\\])~~(?=\S)[\s\S]*?\S~~/,
	/(?:^|[^\\])`[^`\n]+`/,
];

const hasGfmTable = ( value ) => {
	const lines = value.split( /\r?\n/ );
	return lines.some(
		( line, index ) =>
			index > 0 &&
			/\|/.test( lines[ index - 1 ] ) &&
			/^ {0,3}\|?[ \t]*:?-{3,}:?[ \t]*(?:\|[ \t]*:?-{3,}:?[ \t]*)+\|?[ \t]*$/.test(
				line
			)
	);
};

export const looksLikeTaskMarkdown = ( value ) => {
	const text = String( value ?? '' );
	if ( ! text.trim() ) {
		return false;
	}
	return (
		BLOCK_MARKDOWN_PATTERNS.some( ( pattern ) => pattern.test( text ) ) ||
		INLINE_MARKDOWN_PATTERNS.some( ( pattern ) => pattern.test( text ) ) ||
		hasGfmTable( text )
	);
};

export const validateTaskMarkdown = ( value ) => {
	const text = String( value ?? '' );
	if ( /^ {0,3}[-+*][ \t]+\[[ xX]\][ \t]+/m.test( text ) ) {
		return __(
			'Task-list checkboxes are not supported in descriptions. Use the task checklist instead.',
			'pandatask'
		);
	}
	if ( /(?:^|[^\\])!\[[^\]]*\](?:\([^\n)]*\)|\[[^\]]*\])/.test( text ) ) {
		return __(
			'Markdown images are not supported in descriptions. Add an attachment or paste a link instead.',
			'pandatask'
		);
	}
	return null;
};

export const markdownToTaskHtml = ( markdown ) => {
	const validationError = validateTaskMarkdown( markdown );
	if ( validationError ) {
		throw new Error( validationError );
	}

	return String(
		marked.parse(
			convertMermaidMarkdownFences( String( markdown ?? '' ) ),
			{
				async: false,
				gfm: true,
				breaks: false,
			}
		)
	);
};

export const MARKDOWN_FILE_ERROR = __(
	'Choose a text or Markdown file. That file does not look like text.',
	'pandatask'
);

const MARKDOWN_FILE_EXTENSIONS = /\.(md|markdown|txt)$/i;

// A Markdown import must not read a binary file into the description
// (SA-09): the file picker's accept list is only a hint, so check the
// declared type and then the first bytes for a NUL, which text files
// do not contain. Returns the plain error message, or null when the
// file looks like text.
export const validateMarkdownFile = async ( file ) => {
	if ( ! file ) {
		return null;
	}
	const type = String( file.type || '' ).toLowerCase();
	const name = String( file.name || '' );
	const looksLikeMarkdownName = MARKDOWN_FILE_EXTENSIONS.test( name );
	const typeIsText =
		type === '' ||
		type.startsWith( 'text/' ) ||
		type === 'application/octet-stream';
	if (
		! typeIsText ||
		( type === 'application/octet-stream' && ! looksLikeMarkdownName )
	) {
		return MARKDOWN_FILE_ERROR;
	}
	if ( typeof file.slice === 'function' ) {
		try {
			const firstBytes = new Uint8Array(
				await file.slice( 0, 512 ).arrayBuffer()
			);
			if ( firstBytes.includes( 0 ) ) {
				return MARKDOWN_FILE_ERROR;
			}
		} catch {
			return MARKDOWN_FILE_ERROR;
		}
	}
	return null;
};

export const validateTaskDescriptionLength = ( value ) =>
	String( value ?? '' ).length <= TASK_DESCRIPTION_MAX_LENGTH
		? null
		: sprintf(
				/* translators: %s: maximum number of characters. */
				__(
					'Task descriptions must be %s characters or fewer.',
					'pandatask'
				),
				formatNumber( TASK_DESCRIPTION_MAX_LENGTH )
			);
