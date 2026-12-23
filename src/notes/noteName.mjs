import { __ } from '@wordpress/i18n';

const collapse = ( value ) =>
	String( value || '' )
		.replace( /\s+/gu, ' ' )
		.trim();

/**
 * The plain text of a note's content, by the server's rule: block elements
 * separate words, inline ones do not.
 *
 * @param {string} html Note content.
 * @return {string} Plain text.
 */
export const htmlText = ( html ) =>
	collapse(
		new window.DOMParser().parseFromString(
			String( html || '' ).replace(
				/<\/?(?:p|div|h[1-6]|li|blockquote|pre|tr|br|hr)\b[^>]*>/gi,
				' '
			),
			'text/html'
		).body.textContent
	);

/**
 * What to call a note. A note may have no title; the server then names it after
 * its text, its source or what is attached to it.
 *
 * @param {Object} note Note or summary.
 * @return {string} Name, never empty.
 */
export const noteName = ( note ) =>
	note?.title || note?.display_title || __( 'Untitled note', 'pandatask' );

/**
 * Whether the name is only the start of the text, so that showing both would
 * show the same words twice. A title of 255 characters may be the start of a
 * longer text: versions saved before titles could be empty have such titles.
 *
 * @param {Object} note Note or summary.
 * @param {string} text Its plain text, or the start of it.
 * @return {boolean} Whether to leave the name out.
 */
export const isNamedByText = ( note, text ) => {
	const words = collapse( text );
	if ( ! words ) {
		return false;
	}
	if ( ! note.title ) {
		const name = collapse( noteName( note ) ).replace( /…$/u, '' );
		return words.startsWith( name );
	}
	const title = collapse( note.title );
	return Array.from( note.title ).length >= 255
		? words.startsWith( title )
		: words === title;
};
