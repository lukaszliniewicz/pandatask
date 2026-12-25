import React, { useEffect, useId, useState } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatDateTimeWithZone } from '../../dateFormat.mjs';
import { notesApi } from '../../api/notes';
import { useConfig } from '../../context/ConfigContext';
import { useNotes } from '../../hooks/useNotes';
import { safeNoteSourceUrl } from '../../notes/captureNote.mjs';
import Icon from '../Icon';
import Button from '../ui/Button';
import NoteListRow from './NoteListRow';

const SHOWN = 100;

/** Notes from one text: a single row that unfolds into them, in reading order. */
const NoteListGroup = ( { group, filters, selectedNoteId, holdsSelected, boardDisplayName, onOpen, onAdd, onCombine } ) => {
	const { apiClient } = useConfig();
	const panelId = useId();
	const [ open, setOpen ] = useState( holdsSelected );
	useEffect( () => {
		if ( holdsSelected ) {
			setOpen( true );
		}
	}, [ holdsSelected ] );
	const query = useNotes(
		{ ...filters, source_key: group.source.key, sort: 'reading', page: 1, per_page: SHOWN },
		open
	);
	const notes = query.isError ? [] : query.data?.notes || [];
	// A search or another filter hides notes that would silently be left out.
	const complete = filters.state === 'active' && ! filters.search && ! filters.unfiled && ! filters.category_id && query.data?.total <= notes.length;
	const [ combining, setCombining ] = useState( false );
	const [ combineError, setCombineError ] = useState( '' );
	const combine = async () => {
		setCombining( true );
		setCombineError( '' );
		try {
			const full = [];
			// The list holds only the beginning of each note. A few at a time spares the server.
			for ( let start = 0; start < notes.length; start += 5 ) {
				const some = notes.slice( start, start + 5 ).map( ( note ) => notesApi( apiClient ).get( note.id ) );
				full.push( ...( await Promise.all( some ) ).map( ( answer ) => answer.note ) );
			}
			onCombine( group, full );
		} catch {
			setCombineError( __( 'These notes could not be loaded. Nothing was changed.', 'pandatask' ) );
		} finally {
			setCombining( false );
		}
	};
	const url = safeNoteSourceUrl( group.source.url );
	const facts = [
		sprintf(
			/* translators: %d: number of notes from one source. */
			_n( '%d note', '%d notes', group.count, 'pandatask' ),
			group.count
		),
		url && new URL( url ).hostname.replace( /^www\./, '' ),
		formatDateTimeWithZone( group.updated_at ),
	].filter( Boolean );
	return (
		<li className="pandat69-note-group">
			<button
				type="button"
				className="pandat69-note-list-button"
				aria-expanded={ open }
				aria-controls={ panelId }
				onClick={ () => setOpen( ! open ) }
			>
				<span className="pandat69-note-list-title">
					<Icon name={ open ? 'chevron-down' : 'chevron-right' } size={ 18 } />
					<span>{ group.source.title }</span>
				</span>
				<small>{ facts.join( ' · ' ) }</small>
			</button>
			<div id={ panelId } className="pandat69-note-group-notes" hidden={ ! open }>
				{ open && query.isPending && <p role="status">{ __( 'Loading notes…', 'pandatask' ) }</p> }
				{ query.isError && (
					<p className="pandat69-error" role="alert">
						{ __( 'These notes could not be loaded.', 'pandatask' ) }{ ' ' }
						<button type="button" onClick={ () => query.refetch() }>{ __( 'Try again', 'pandatask' ) }</button>
					</p>
				) }
				<ul className="pandat69-note-list">
					{ notes.map( ( note ) => (
						<NoteListRow
							key={ note.id }
							grouped
							note={ note }
							selected={ note.id === selectedNoteId }
							boardDisplayName={ boardDisplayName }
							onOpen={ onOpen }
						/>
					) ) }
				</ul>
				{ query.data?.total > notes.length && notes.length > 0 && (
					<p className="pandat69-ui-field-hint">
						{ sprintf(
							/* translators: %d: number of notes shown. */
							__( 'These are the first %d. Search, or arrange by date, to find the others.', 'pandatask' ),
							notes.length
						) }
					</p>
				) }
				<div className="pandat69-note-actions">
					<Button onClick={ () => onAdd( group ) }>
						<Icon name="plus" size={ 16 } /> { __( 'Add a note to this source', 'pandatask' ) }
					</Button>
					{ notes.length > 1 && complete && (
						<Button onClick={ combine } disabled={ combining } aria-busy={ combining }>
							{ __( 'Combine into one note', 'pandatask' ) }
						</Button>
					) }
					{ url && <a href={ url } target="_blank" rel="noopener noreferrer">{ __( 'Open the source', 'pandatask' ) }</a> }
				</div>
				{ combineError && <p className="pandat69-error" role="alert">{ combineError }</p> }
			</div>
		</li>
	);
};

export default NoteListGroup;
