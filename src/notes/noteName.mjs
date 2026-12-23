import { __ } from '@wordpress/i18n';

const squash = ( value ) => String( value || '' ).replace( /\s+/gu, '' );

export const htmlText = ( html ) =>
	new window.DOMParser().parseFromString( html || '', 'text/html' ).body
		.textContent;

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
	const words = squash( text );
	if ( ! words ) {
		return false;
	}
	if ( ! note.title ) {
		const name = squash( noteName( note ) ).replace( /…$/u, '' );
		return words.startsWith( name );
	}
	const title = squash( note.title );
	return Array.from( note.title ).length >= 255
		? words.startsWith( title )
		: words === title;
};
