import React from 'react';
import { htmlText, isNamedByText, noteName } from '../../notes/noteName.mjs';

// The heading above a note's text; nothing when it would only repeat the text.
const NoteHeading = ( { note, as: Heading } ) =>
	isNamedByText( note, htmlText( note.content ) ) ? null : (
		<Heading>{ noteName( note ) }</Heading>
	);

export default NoteHeading;
