import { htmlText, isNamedByText } from './noteName.mjs';

export const isDesktopCapture = ( source ) =>
	source.namespace === 'pandatask-capture:v1';

/**
 * The passage a source adds to a note. Words typed or pasted into Capture are
 * the note itself; only a selection in another application is a quotation, and
 * it is not repeated when the note already holds it.
 *
 * @param {Object} source Note source.
 * @param {string} text   Plain text of the note.
 * @return {string} Passage, or empty.
 */
export const quotation = ( source, text ) => {
	const method = source.locator?.observation?.method;
	const quoted =
		! isDesktopCapture( source ) ||
		[ 'accessibility', 'primary' ].includes( method )
			? source.excerpt || ''
			: '';
	return text.includes( quoted.replace( /\s+/gu, ' ' ).trim() ) ? '' : quoted;
};

const paragraphs = ( text ) =>
	text
		.split( /\n+/u )
		.filter( ( line ) => line.trim() )
		.map( ( line ) => {
			const paragraph = document.createElement( 'p' );
			paragraph.textContent = line.trim();
			return paragraph.outerHTML;
		} )
		.join( '' );

/**
 * One text from several notes: each with its title and the passages it is
 * about, separated by a line.
 *
 * @param {Object[]} notes Full notes, in the order they are read.
 * @return {string} Note content.
 */
export const combinedContent = ( notes ) =>
	notes
		.map( ( note ) => {
			const text = htmlText( note.content );
			const heading = document.createElement( 'p' );
			heading.append( document.createElement( 'strong' ) );
			heading.firstChild.textContent = note.title;
			const passages = ( note.sources || [] )
				.map( ( source ) => paragraphs( quotation( source, text ) ) )
				.filter( Boolean )
				.map( ( passage ) => `<blockquote>${ passage }</blockquote>` );
			return [
				note.title && ! isNamedByText( note, text )
					? heading.outerHTML
					: '',
				...passages,
				note.content || '',
			].join( '' );
		} )
		.filter( Boolean )
		.join( '<hr>' );

/**
 * Where a combined note is saved unless its author chooses otherwise: on the
 * board all of the notes are on already, or else privately.
 *
 * @param {Object[]} notes Full notes.
 * @return {Object} Defaults for the form.
 */
export const combinedAudience = ( notes ) => {
	const [ first ] = notes;
	return notes.every(
		( note ) =>
			note.scope === 'board' && note.board_name === first.board_name
	)
		? { scope: 'board', board_name: first.board_name }
		: { scope: 'private' };
};
