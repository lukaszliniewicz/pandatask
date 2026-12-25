import React from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { formatDateTimeWithZone } from '../../dateFormat.mjs';
import { isNamedByText, noteName } from '../../notes/noteName.mjs';
import NoteListImage from './NoteListImage';

/** One note in a list. Inside a group the source is named once, above the notes. */
const NoteListRow = ( { note, selected, grouped = false, boardDisplayName, onOpen } ) => {
	const board = boardDisplayName( note.board_name );
	const source = ! grouped && note.source?.title !== noteName( note ) ? note.source?.title : '';
	return (
		<li className={ note.image ? 'pandat69-note-list-with-image' : undefined }>
			<button
				type="button"
				className="pandat69-note-list-button"
				aria-current={ selected ? 'true' : undefined }
				onClick={ () => onOpen( note.id ) }
			>
				{ isNamedByText( note, note.excerpt ) ? (
					<span className="pandat69-note-list-text">{ note.excerpt }</span>
				) : (
					<>
						<span className="pandat69-note-list-title">{ noteName( note ) }</span>
						{ note.excerpt && <span className="pandat69-note-list-excerpt">{ note.excerpt }</span> }
					</>
				) }
				{ note.quote && <q className="pandat69-note-list-quote">{ note.quote }</q> }
				{ source && <small>{ source }</small> }
				<small>
					{ note.scope === 'private'
						? sprintf(
								/* translators: %s: note update date and time. */
								__( 'Only me · %s', 'pandatask' ),
								formatDateTimeWithZone( note.updated_at )
						  )
						: board
							? sprintf(
									/* translators: 1: board name, 2: note update date and time. */
									__( 'Board · %1$s · %2$s', 'pandatask' ),
									board,
									formatDateTimeWithZone( note.updated_at )
							  )
							: sprintf(
									/* translators: %s: note update date and time. */
									__( 'Board · %s', 'pandatask' ),
									formatDateTimeWithZone( note.updated_at )
							  ) }
				</small>
			</button>
			{ note.image && <NoteListImage note={ note } /> }
		</li>
	);
};

export default NoteListRow;
