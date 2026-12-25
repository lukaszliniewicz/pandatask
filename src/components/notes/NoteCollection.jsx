import React, { useCallback, useEffect, useId, useState } from 'react';
import { createPendingCaptureStore } from '../../../shared/notes/pending-captures.js';
import { useConfig } from '../../context/ConfigContext';
import { useDebouncedValue } from '../../hooks/useDebouncedValue';
import { useNote, useNoteGroups, useNotes } from '../../hooks/useNotes';
import { useCategories } from '../../hooks/useCategories';
import { useUserBoards } from '../../hooks/useUserBoards';
import Icon from '../Icon';
import { EmptyState } from '../ui';
import { Checkbox } from '../ui';
import NoteDialog from './NoteDialog';
import { htmlText } from '../../notes/noteName.mjs';
import { combinedAudience, combinedContent } from '../../notes/combineNotes.mjs';
import NoteListGroup from './NoteListGroup';
import NoteListRow from './NoteListRow';
import Button from '../ui/Button';
import { useConfirm } from '../ui';
import Field from '../ui/Field';
import SearchInput from '../ui/SearchInput';
import Select from '../ui/Select';
import { createInterpolateElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

const store = createPendingCaptureStore();
const ARRANGEMENTS = [ 'source', 'updated', 'newest', 'oldest' ];
const arrangementKey = ( userId ) => `pandatask:notes-arrangement:${ userId || 'viewer' }`;
const readArrangement = ( userId ) => {
	try {
		const saved = window.localStorage.getItem( arrangementKey( userId ) );
		return ARRANGEMENTS.includes( saved ) ? saved : 'source';
	} catch {
		return 'source';
	}
};
const writeArrangement = ( userId, value ) => {
	try {
		window.localStorage.setItem( arrangementKey( userId ), value );
	} catch {
		// Kept for this visit only when storage is unavailable.
	}
};
const NoteCollection = ( {
	targetType = null,
	targetId = null,
	title = __( 'Notes', 'pandatask' ),
	showPending = false,
	focusNoteId = null,
	onFocusConsumed,
} ) => {
	const askConfirm = useConfirm();
	const { boardName, captureAccount, currentUser } = useConfig();
	const id = useId();
	const [ search, setSearch ] = useState( '' );
	const hasFocus = ! targetId && Boolean( focusNoteId );
	const [ selectedNoteId, setSelectedNoteId ] = useState(
		hasFocus ? focusNoteId : null
	);
	const [ scope, setScope ] = useState(
		hasFocus
			? 'visible'
			: targetId
				? 'visible'
				: boardName.startsWith( 'user_' )
					? 'private'
					: 'board'
	);
	const [ filterBoard, setFilterBoard ] = useState( hasFocus ? '' : !targetId && !boardName.startsWith('user_') ? boardName : '' );
	const [ category, setCategory ] = useState('');
	const categoryBoard = scope === 'private' ? `user_${currentUser?.id}` : filterBoard;
	const categories = useCategories(categoryBoard,{enabled:Boolean(categoryBoard)});
	const boards = useUserBoards();
	const [ state, setState ] = useState( 'active' );
	const [ unfiled, setUnfiled ] = useState( false );
	const [ page, setPage ] = useState( 1 );
	const [ arrangement, setArrangement ] = useState( () => readArrangement( currentUser?.id ) );
	const [ dialog, setDialog ] = useState( null );
	const [ pending, setPending ] = useState( [] );
	const [ storageError, setStorageError ] = useState( '' );
	const querySearch = useDebouncedValue( search );
	const filters = {
		scope,
		state,
		search: querySearch,
		unfiled,
		...(scope !== 'private' && filterBoard ? {board_name:filterBoard} : {}),
		...(category ? {category_id:Number(category)} : {}),
		...( targetId ? { target_type: targetType, target_id: targetId } : {} ),
	};
	const bySource = arrangement === 'source';
	const paged = { ...filters, page, per_page: 30 };
	const list = useNotes( { ...paged, sort: bySource ? 'updated' : arrangement }, ! bySource );
	const groups = useNoteGroups( paged, bySource );
	const query = bySource ? groups : list;
	// The selected note can lie inside a closed group.
	const selected = useNote( bySource ? selectedNoteId : null );
	const selectedSource = selected.data?.note.source_group?.key;
	useEffect(() => {setPage(1);},[boardName,targetId,targetType]);
	useEffect(() => {
		if(query.data && !query.isFetching && Number(query.data.page)===page && page>Math.max(1,query.data.total_pages))setPage(Math.max(1,query.data.total_pages));
	},[page,query.data,query.isFetching]);
	const loadPending = useCallback( async () => {
		if ( ! showPending ) return;
		try {
			setPending( await store.list( captureAccount ) );
			setStorageError( '' );
		} catch {
			setPending( [] );
			setStorageError( __( 'Draft storage is unavailable on this device.', 'pandatask' ) );
		}
	}, [ captureAccount, showPending ] );
	useEffect( () => {
		void loadPending();
		window.addEventListener( 'focus', loadPending );
		return () => window.removeEventListener( 'focus', loadPending );
	}, [ loadPending ] );
	useEffect( () => {
		if ( targetId || ! focusNoteId ) {
			return;
		}
		setSelectedNoteId( focusNoteId );
		setScope( 'visible' );
		setFilterBoard( '' );
		setSearch( '' );
		setCategory( '' );
		setUnfiled( false );
		setState( 'active' );
		setPage( 1 );
		onFocusConsumed?.();
	}, [ focusNoteId, targetId, onFocusConsumed ] );
	const discard = async ( record ) => {
		const confirmed = await askConfirm( {
			title: __( 'Discard this unfinished capture?', 'pandatask' ),
			description: __( 'Any part already saved on the server will remain.', 'pandatask' ),
			confirmLabel: __( 'Discard', 'pandatask' ),
			tone: 'danger',
		} );
		if ( ! confirmed )
			return;
		try {
			await store.remove( captureAccount, record.captureId );
			await loadPending();
		} catch {
			setStorageError( __( 'The draft could not be removed.', 'pandatask' ) );
		}
	};
	const showSavedNote = ( saved ) => {
		if ( targetId || ! saved?.id ) {
			return;
		}
		setSelectedNoteId( saved.id );
		setScope( 'visible' );
		setFilterBoard( '' );
		setSearch( '' );
		setCategory( '' );
		setUnfiled( false );
		setState( 'active' );
		setPage( 1 );
	};
	const boardDisplayName = ( boardId ) =>
		( boards.data || [] ).find( ( row ) => row.id === boardId )?.name;
	// One Audience select carries scope and board together (I-15): the
	// old Audience and Board pair said the same thing twice. Board
	// entries are the member's own boards only (useUserBoards), never
	// personal boards, whose notes are the "Only me" entry.
	const audienceBoards = (
		boards.isError ? [] : boards.data || []
	).filter( ( row ) => ! row.id.startsWith( 'user_' ) );
	const audienceValue =
		scope === 'board' ? filterBoard || 'board' : scope;
	const selectAudience = ( value ) => {
		setCategory( '' );
		setPage( 1 );
		if ( value === 'visible' || value === 'private' ) {
			setScope( value );
			setFilterBoard( '' );
			return;
		}
		setScope( 'board' );
		setFilterBoard( value === 'board' ? '' : value );
	};
	const openNote = ( noteId ) => {
		setSelectedNoteId( noteId );
		setDialog( { noteId } );
	};
	// A plain list is a list of single notes.
	const entries = query.isError
		? []
		: bySource
			? query.data?.groups || []
			: ( query.data?.notes || [] ).map( ( latest ) => ( { count: 1, latest } ) );
	return (
		<section
			className="pandat69-notes"
			aria-labelledby={ `${ id }-heading` }
		>
			<header className="pandat69-notes-header">
				<div>
					<h3 id={ `${ id }-heading` }>{ title }</h3>
				</div>
				<Button
					onClick={ () => setDialog( { create: true } ) }
				>
					<Icon name="plus" size={ 16 } />{' '}{__( 'Create note', 'pandatask' )}
				</Button>
			</header>
			<div className="pandat69-note-filters">
				<Field label={__( 'Search', 'pandatask' )} controlId={ `${ id }-search` }>
					<SearchInput
						id={ `${ id }-search` }
						value={ search }
						maxLength={ 200 }
						onChange={ ( event ) => {
							setSearch( event.target.value );
							setPage( 1 );
						} }
						placeholder={__( 'Search text or a source', 'pandatask' )}
					/>
				</Field>
				<Field label={__( 'Audience', 'pandatask' )} controlId={ `${ id }-scope` }>
					<Select
						id={ `${ id }-scope` }
						value={ audienceValue }
						onChange={ ( event ) =>
							selectAudience( event.target.value )
						}
					>
						<option value="visible">{__( 'All I can see', 'pandatask' )}</option>
						<option value="private">{__( 'Only me', 'pandatask' )}</option>
						<option value="board">{__( 'All boards', 'pandatask' )}</option>
						{ audienceBoards.map( ( row ) => (
							<option key={ row.id } value={ row.id }>
								{ row.name }
							</option>
						) ) }
					</Select>
				</Field>
                <Field label={__( 'Category', 'pandatask' )} controlId={`${id}-filter-category`}><Select id={`${id}-filter-category`}  value={category} disabled={!categoryBoard || categories.isError} onChange={(event)=>{setCategory(event.target.value);setPage(1);}}><option value="">{categoryBoard?__( 'All categories', 'pandatask' ):__( 'Choose a board first', 'pandatask' )}</option>{(categories.isError?[]:categories.data || []).map((row)=><option key={row.id} value={row.id}>{row.name}</option>)}</Select></Field>
				<Field label={__( 'Show', 'pandatask' )} controlId={ `${ id }-state` }>
					<Select
						id={ `${ id }-state` }
						value={ state }
						onChange={ ( event ) => {
							setState( event.target.value );
							setPage( 1 );
						} }
					>
						<option value="active">{__( 'Current notes', 'pandatask' )}</option>
						<option value="trash">{__( 'Trash', 'pandatask' )}</option>
					</Select>
				</Field>
				<Field label={__( 'Arrange', 'pandatask' )} controlId={ `${ id }-arrange` }>
					<Select
						id={ `${ id }-arrange` }
						value={ arrangement }
						onChange={ ( event ) => {
							setArrangement( event.target.value );
							writeArrangement( currentUser?.id, event.target.value );
							setPage( 1 );
						} }
					>
						<option value="source">{__( 'By source', 'pandatask' )}</option>
						<option value="updated">{__( 'Last changed first', 'pandatask' )}</option>
						<option value="newest">{__( 'Newest first', 'pandatask' )}</option>
						<option value="oldest">{__( 'Oldest first', 'pandatask' )}</option>
					</Select>
				</Field>
				{ ! targetId && (
					<Checkbox
						label={__( 'Unfiled', 'pandatask' )}
						checked={ unfiled }
						onChange={ ( event ) => {
							setUnfiled( event.target.checked );
							setPage( 1 );
						} }
					/>
				) }
			</div>
			{ showPending && pending.length > 0 && (
				<details className="pandat69-note-organize" open>
					<summary>
						{sprintf(
							/* translators: %s: number of unfinished captures. */
							__( 'Unfinished captures on this device · %s', 'pandatask' ),
							pending.length
						)}
					</summary>
					<ul className="pandat69-note-upload-list">
						{ pending.map( ( record ) => (
							<li key={ record.captureId }>
								<button
									type="button"
									onClick={ () =>
										setDialog( { capture: record } )
									}
								>
									{ record.payload.noteRequest?.title ||
										record.payload.noteTitle ||
										htmlText( record.payload.noteRequest?.content ).trim().slice( 0, 70 ) ||
										( record.payload.phase === 'draft'
											? __( 'Note draft', 'pandatask' )
											: __( 'Unconfirmed note capture', 'pandatask' ) ) }
								</button>
								<button
									type="button"
									onClick={ () => discard( record ) }
								>
									{__( 'Discard', 'pandatask' )}
								</button>
							</li>
						) ) }
					</ul>
				</details>
			) }
			{ storageError && <p role="status">{ storageError }</p> }
			{ query.isPending && <p role="status">{__( 'Loading notes…', 'pandatask' )}</p> }
			{ query.isError && (
				<p className="pandat69-form-message pandat69-error" role="alert">
					{createInterpolateElement(
						/* translators: <button> is the Try again button. */
						__( 'Notes could not be loaded. <button>Try again</button>', 'pandatask' ),
						{ button: <button type="button" onClick={ () => query.refetch() }>Try again</button> }
					)}
				</p>
			) }
			{ ! query.isPending && ! query.isError && entries.length === 0 && (
				<EmptyState>
					{ search || unfiled
						? __( 'No notes match these filters.', 'pandatask' )
						: state === 'trash'
							? __( 'No notes in trash.', 'pandatask' )
							: __( 'A place for ideas, sources and things to come back to.', 'pandatask' ) }
				</EmptyState>
			) }
			<ul className="pandat69-note-list">
				{ entries.map( ( { source, count, latest, ...group } ) =>
					count > 1 ? (
						<NoteListGroup
							key={ source.key }
							group={ { ...group, source, count, latest } }
							filters={ filters }
							selectedNoteId={ selectedNoteId }
							holdsSelected={ source.key === selectedSource }
							boardDisplayName={ boardDisplayName }
							onOpen={ openNote }
							onAdd={ ( chosen ) =>
								// A note can always join one with the same audience.
								setDialog( {
									create: true,
									keepWith: chosen,
									defaults: {
										scope: chosen.latest.scope,
										...( chosen.latest.scope === 'board' ? { board_name: chosen.latest.board_name } : {} ),
									},
								} )
							}
							onCombine={ ( chosen, notes ) =>
								setDialog( {
									create: true,
									keepWith: chosen,
									defaults: {
										combined: notes.length,
										title: chosen.source.title,
										content: combinedContent( notes ),
										...combinedAudience( notes ),
									},
								} )
							}
						/>
					) : (
						<NoteListRow
							key={ latest.id }
							note={ latest }
							selected={ latest.id === selectedNoteId }
							boardDisplayName={ boardDisplayName }
							onOpen={ openNote }
						/>
					)
				) }
			</ul>
			{ (query.data?.total_pages > 1 || page>1) && ! query.isError && (
				<nav
					className="pandat69-note-pagination"
					aria-label={__( 'Note pages', 'pandatask' )}
				>
					<button
						type="button"
						disabled={ page === 1 }
						onClick={ () => setPage( ( value ) => value - 1 ) }
					>
						{__( 'Previous', 'pandatask' )}
					</button>
					<span>
						{sprintf(
							/* translators: 1: current page number, 2: total number of pages. */
							__( 'Page %1$s of %2$s', 'pandatask' ),
							page,
							Math.max(1,query.data?.total_pages || 1)
						)}
					</span>
					<button
						type="button"
						disabled={ page >= (query.data?.total_pages || 1) }
						onClick={ () => setPage( ( value ) => value + 1 ) }
					>
						{__( 'Next', 'pandatask' )}
					</button>
				</nav>
			) }
			{ dialog && (
				<NoteDialog
					noteId={ dialog.noteId }
					initialCapture={ dialog.capture }
					keepWith={ dialog.keepWith }
					defaults={ {
						...dialog.defaults,
						...( targetId
							? {
									references: [
										{
											target_type: targetType,
											target_id: targetId,
										},
									],
								}
							: {} ),
					} }
					onSaved={ showSavedNote }
					onShowSavedNote={ () => setDialog( null ) }
					onClose={ () => {
						setDialog( null );
						void loadPending();
					} }
				/>
			) }
		</section>
	);
};

export default NoteCollection;
