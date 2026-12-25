import React, { useEffect, useId, useRef, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { useNoteGroups } from '../../hooks/useNotes';
import Button from '../ui/Button';
import Field from '../ui/Field';
import SearchInput from '../ui/SearchInput';

const STEP = 20;
const MOST = 100;

/** Choose the source whose notes a note should be kept with. */
const NoteSourceMove = ( { note, disabled, onMove, onClose } ) => {
	const id = useId();
	const field = useRef( null );
	const [ search, setSearch ] = useState( '' );
	const [ shown, setShown ] = useState( STEP );
	useEffect( () => field.current?.focus(), [] );
	const query = useNoteGroups( {
		search: useDebouncedValue( search ),
		per_page: shown,
		// A note on a board can only join notes its readers see too.
		...( note.scope === 'board' ? { scope: 'board', board_name: note.board_name } : {} ),
	} );
	const groups = ( query.isError ? [] : query.data?.groups || [] ).filter(
		( group ) => group.source && group.source.key !== note.source_group?.key
	);
	return (
		<section className="pandat69-note-organize" aria-label={ __( 'Move to another source', 'pandatask' ) }>
			{ note.source_group && (
				<p>
					{ sprintf(
						/* translators: %s: title of the page or document the note is kept with. */
						__( 'Now kept with “%s”.', 'pandatask' ),
						note.source_group.title
					) }
				</p>
			) }
			<Field label={ __( 'Move to another source', 'pandatask' ) } controlId={ `${ id }-search` }>
				<SearchInput id={ `${ id }-search` } ref={ field } value={ search } maxLength={ 200 } placeholder={ __( 'Search sources', 'pandatask' ) } onChange={ ( event ) => setSearch( event.target.value ) } />
			</Field>
			{ query.isError && <p role="alert">{ __( 'Sources could not be loaded.', 'pandatask' ) }</p> }
			{ ! query.isPending && ! query.isError && groups.length === 0 && <p>{ __( 'No other source found.', 'pandatask' ) }</p> }
			<ul className="pandat69-note-reference-results" aria-label={ __( 'Sources', 'pandatask' ) }>
				{ groups.map( ( group ) => (
					<li key={ group.source.key }>
						<button type="button" className="pandat69-note-reference-button" disabled={ disabled } onClick={ () => onMove( group.latest.id ) }>
							{ group.source.title } <small>{ sprintf(
								/* translators: %d: number of notes from one source. */
								_n( '%d note', '%d notes', group.count, 'pandatask' ),
								group.count
							) }</small>
						</button>
					</li>
				) ) }
			</ul>
			<div className="pandat69-note-actions">
				{ shown < MOST && query.data?.total > shown && <Button onClick={ () => setShown( shown + STEP ) }>{ __( 'Show more', 'pandatask' ) }</Button> }
				{ note.source_group && <Button disabled={ disabled } onClick={ () => onMove( null ) }>{ __( 'Keep on its own', 'pandatask' ) }</Button> }
				<Button variant="quiet" onClick={ onClose }>{ __( 'Cancel', 'pandatask' ) }</Button>
			</div>
		</section>
	);
};

export default NoteSourceMove;
