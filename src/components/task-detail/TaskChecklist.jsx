import React, { useEffect, useRef, useState } from 'react';
import { useTaskChecklist } from '../../hooks/useTaskChecklist';
import { useTaskRecurrence } from '../../hooks/useTaskRecurrence';
import ChecklistCount from '../ChecklistCount';
import Icon from '../Icon';
import Button from '../ui/Button';
import { Checkbox } from '../ui';
import TextInput from '../ui/TextInput';
import { createRandomId } from '../../utils/randomId';
import { useFocusAfterRemoval } from '../../utils/focusNeighbour';
import { useToast } from '../ui';
import { __, sprintf } from '@wordpress/i18n';

// The server limit is 500 characters (TaskChecklist::MAX_TEXT_LENGTH),
// counted in Unicode characters: its tests accept 500 astral
// characters, which a browser maxLength of 500 would cut to 250
// because HTML counts UTF-16 units. The limit is therefore enforced
// here in code points, and the counter and message below name the
// same 500 the server enforces (B-17).
const CHECKLIST_ITEM_MAX_LENGTH = 500;
const codePointLength = ( text ) => Array.from( text ).length;
const limitItemText = ( text ) =>
	Array.from( text ).slice( 0, CHECKLIST_ITEM_MAX_LENGTH ).join( '' );

const TaskChecklist = ( { task } ) => {
	const mutation = useTaskChecklist( task.id );
	const recurrence = useTaskRecurrence( task );
	const [ futureSaved, setFutureSaved ] = useState( false );
	const [ expanded, setExpanded ] = useState( false );
	const [ draft, setDraft ] = useState( '' );
	const [ draftLimitExceeded, setDraftLimitExceeded ] = useState( false );
	const [ editing, setEditing ] = useState( null );
	const [ editText, setEditText ] = useState( '' );
	const [ editLimitExceeded, setEditLimitExceeded ] = useState( false );
	const toast = useToast();
	const draftId = useRef( null );
	const latestRef = useRef( null );
	const pendingRestoreRef = useRef( null );
	const inputRef = useRef( null );
	const editRef = useRef( null );
	const sectionRef = useRef( null );
	const pendingDeleteRef = useRef( null );
	const editReturnPendingRef = useRef( false );
	const { remember, restore } = useFocusAfterRemoval( sectionRef );
	const items = task.checklist || [];
	const canEdit = task.can_edit_checklist === true;
	const busy = mutation.isPending;
	const editingItemExists = items.some( ( item ) => item.id === editing );
	const headingId = `pandatask-checklist-${ task.id }`;

	useEffect( () => {
		if ( expanded ) {
			inputRef.current?.focus();
		}
	}, [ expanded ] );

	useEffect( () => {
		if ( editing !== null ) {
			editRef.current?.focus();
		}
	}, [ editing ] );

	// When the editor closes (save, cancel or Escape), focus returns to
	// the row edit button instead of dropping to <body>.
	useEffect( () => {
		if ( editing === null && editReturnPendingRef.current ) {
			editReturnPendingRef.current = false;
			restore( {
				focusSelector: 'button.pandat69-checklist-text',
				fallbackSelector: `#${ headingId }-new`,
			} );
		}
	}, [ editing, headingId, restore ] );

	// After a delete settles, focus the same control on the neighbouring
	// row (next, else previous), else the Add item field.
	useEffect( () => {
		const pending = pendingDeleteRef.current;
		if ( ! pending || busy ) return;
		if ( items.length < pending.countBefore ) {
			pendingDeleteRef.current = null;
			restore( {
				focusSelector: '[data-checklist-delete]',
				fallbackSelector: `#${ headingId }-new`,
			} );
		}
	}, [ items.length, busy, headingId, restore ] );

	// After an Undo restores an item, focus its delete button.
	useEffect( () => {
		const pending = pendingRestoreRef.current;
		if ( ! pending || busy ) return;
		const currentItems = latestRef.current?.items || [];
		if ( currentItems.some( ( item ) => item.id === pending.id ) ) {
			pendingRestoreRef.current = null;
			const buttons = sectionRef.current?.querySelectorAll(
				'[data-checklist-delete]'
			);
			[ ...( buttons || [] ) ]
				.find(
					( button ) =>
						button.dataset.checklistDelete === String( pending.id )
				)
				?.focus();
		}
	}, [ items.length, busy ] );

	const save = async ( nextItems, recurrenceScope ) => {
		setFutureSaved( false );
		try {
			await mutation.mutateAsync( {
				items: nextItems,
				expectedVersion: task.checklist_version || 0,
				recurrenceScope,
				expectedSeriesVersion: recurrenceScope
					? recurrence.data?.series.version
					: undefined,
			} );
			if ( recurrenceScope === 'future' ) {
				setFutureSaved( true );
			}
			return true;
		} catch {
			return false;
		}
	};

	// Undo runs from the toast after this component has re-rendered with
	// the new checklist version, so it always saves through the latest
	// render's items and version rather than the delete-time closure.
	latestRef.current = { items, save };

	const addItem = async ( event ) => {
		event.preventDefault();
		if ( busy || ! draft.trim() ) {
			return;
		}
		draftId.current ||= createRandomId();
		const nextItem = {
			id: draftId.current,
			text: draft.trim(),
			checked: false,
		};
		// Reuse the draft ID after an uncertain network response, preventing a
		// duplicate if the first write succeeded and the refresh found it.
		const nextItems = items.some( ( item ) => item.id === nextItem.id )
			? items.map( ( item ) =>
					item.id === nextItem.id
						? { ...item, text: nextItem.text }
						: item
			  )
			: [ ...items, nextItem ];
		if ( await save( nextItems ) ) {
			setDraft( '' );
			setDraftLimitExceeded( false );
			draftId.current = null;
			inputRef.current?.focus();
		}
	};

	const moveItem = ( index, offset ) => {
		const nextItems = [ ...items ];
		[ nextItems[ index ], nextItems[ index + offset ] ] = [
			nextItems[ index + offset ],
			nextItems[ index ],
		];
		return save( nextItems );
	};

	const editItem = async ( event ) => {
		event.preventDefault();
		if ( busy || ! editText.trim() ) {
			return;
		}
		const nextItems = editingItemExists
			? items.map( ( item ) =>
					item.id === editing
						? { ...item, text: editText.trim() }
						: item
			  )
			: [
					...items,
					{ id: editing, text: editText.trim(), checked: false },
			  ];
		if ( await save( nextItems ) ) {
			editReturnPendingRef.current = true;
			setEditing( null );
		}
	};

	const cancelEdit = () => {
		setEditLimitExceeded( false );
		editReturnPendingRef.current = true;
		setEditing( null );
	};

	const renderEditForm = () => (
		<form
			className="pandat69-checklist-entry"
			onSubmit={ editItem }
			onKeyDown={ ( event ) => {
				if ( event.key === 'Escape' ) {
					event.preventDefault();
					event.stopPropagation();
					cancelEdit();
				}
			} }
		>
			<label
				className="pandat69-visually-hidden"
				htmlFor={ `${ headingId }-edit` }
			>
				{__( 'Checklist item text', 'pandatask' )}
			</label>
			<TextInput
				ref={ editRef }
				id={ `${ headingId }-edit` }
				value={ editText }
				aria-describedby={ `${ headingId }-edit-limit` }
				required
				readOnly={ busy }
				onChange={ ( event ) => {
					setEditLimitExceeded(
						codePointLength( event.target.value ) >
							CHECKLIST_ITEM_MAX_LENGTH
					);
					setEditText( limitItemText( event.target.value ) );
				} }
			/>
			{ codePointLength( editText ) > 0 && (
				<span
					id={ `${ headingId }-edit-limit` }
					className="pandat69-ui-field-hint"
					style={ { flexBasis: '100%' } }
					aria-live="polite"
				>
					{sprintf(
						/* translators: 1: current character count, 2: maximum character count. */
						__( '%1$d / %2$d characters', 'pandatask' ),
						codePointLength( editText ),
						CHECKLIST_ITEM_MAX_LENGTH
					)}
				</span>
			) }
			{ editLimitExceeded && (
				<span
					className="pandat69-ui-field-error"
					style={ { flexBasis: '100%' } }
					role="alert"
				>
					{sprintf(
						/* translators: %d: maximum number of characters. */
						__( 'Checklist items must be %d characters or fewer.', 'pandatask' ),
						CHECKLIST_ITEM_MAX_LENGTH
					)}
				</span>
			) }
			<Button
				type="submit"
				disabled={
					busy ||
					! editText.trim() ||
					( ! editingItemExists && items.length >= 100 )
				}
			>
				{ editingItemExists ? __( 'Save', 'pandatask' ) : __( 'Restore item', 'pandatask' ) }
			</Button>
			<Button
				disabled={ busy }
				onClick={ cancelEdit }
			>
				{__( 'Cancel', 'pandatask' )}
			</Button>
		</form>
	);

	if ( ! items.length && ! expanded && editing === null ) {
		return canEdit ? (
			<div className="pandat69-checklist-add">
				{ task.status === 'done' && (
					<p className="pandat69-ui-field-hint">
						{__( 'This task is done. Its checklist can still be updated; reopen the task if the work itself needs redoing.', 'pandatask' )}
					</p>
				) }
				<Button
					onClick={ () => setExpanded( true ) }
				>
					<Icon name="list-plus" size={ 16 } />{' '}{__( 'Add checklist', 'pandatask' )}
				</Button>
			</div>
		) : null;
	}

	return (
		<section
			ref={ sectionRef }
			className="pandat69-checklist"
			aria-labelledby={ headingId }
			aria-busy={ busy }
		>
			<div className="pandat69-checklist-heading">
				<h3 id={ headingId }>
					<Icon name="list-todo" />{' '}{__( 'Checklist', 'pandatask' )}
				</h3>
				<span aria-live="polite">
					<ChecklistCount task={ task } />
				</span>
			</div>
			{/* A done task's checklist stays editable on purpose: it is the
			    record of what was done, and correcting it should not force
			    a reopen (which would disturb waiting tasks) only to tick
			    a box. The work itself is reopened from the header. */}
			{ task.status === 'done' && (
				<p className="pandat69-ui-field-hint">
					{__( 'This task is done. Its checklist can still be updated; reopen the task if the work itself needs redoing.', 'pandatask' )}
				</p>
			) }
			{ items.length > 0 && (
				<ul className="pandat69-checklist-items">
					{ items.map( ( item, index ) => (
						<li
							key={ item.id }
							className={ item.checked ? 'is-checked' : '' }
							data-checklist-task-id={ task.id }
							data-checklist-item-id={ item.id }
						>
							<div className="pandat69-checklist-row">
								<Checkbox
									checked={ item.checked }
									disabled={
										! canEdit || busy || editing !== null
									}
									aria-label={ item.text }
									onChange={ ( event ) =>
										save(
											items.map( ( candidate ) =>
												candidate.id === item.id
													? {
															...candidate,
															checked:
																event.target
																	.checked,
													  }
													: candidate
											)
										)
									}
								/>
								{ canEdit ? (
									<button
										type="button"
										className="pandat69-checklist-text"
										disabled={ busy || editing !== null }
										aria-label={sprintf(
											/* translators: %s: checklist item text. */
											__( 'Edit checklist item: %s', 'pandatask' ),
											item.text
										)}
										onClick={ ( event ) => {
											remember( event.currentTarget, '.pandat69-checklist-row' );
											setEditing( item.id );
											setEditText( item.text );
											setEditLimitExceeded( false );
											mutation.reset();
										} }
									>
										{ item.text }
									</button>
								) : (
									<span className="pandat69-checklist-text">
										{ item.text }
									</span>
								) }
								{ canEdit && (
									<div className="pandat69-checklist-actions">
										<Button
											variant="quiet"
											size="sm"
											iconOnly
											label={__( 'Move up', 'pandatask' )}
											icon={ <Icon name="arrow-up" size={ 15 } /> }
											disabled={
												busy ||
												editing !== null ||
												index === 0
											}
											aria-label={sprintf(
												/* translators: %s: checklist item text. */
												__( 'Move up: %s', 'pandatask' ),
												item.text
											)}
											title={__( 'Move up', 'pandatask' )}
											onClick={ () =>
												moveItem( index, -1 )
											}
										/>
										<Button
											variant="quiet"
											size="sm"
											iconOnly
											label={__( 'Move down', 'pandatask' )}
											icon={
												<Icon
													name="arrow-up"
													size={ 15 }
													className="pandat69-checklist-down"
												/>
											}
											disabled={
												busy ||
												editing !== null ||
												index === items.length - 1
											}
											aria-label={sprintf(
												/* translators: %s: checklist item text. */
												__( 'Move down: %s', 'pandatask' ),
												item.text
											)}
											title={__( 'Move down', 'pandatask' )}
											onClick={ () =>
												moveItem( index, 1 )
											}
										/>
										<Button
											variant="quiet"
											size="sm"
											iconOnly
											label={__( 'Delete item', 'pandatask' )}
											icon={ <Icon name="trash" size={ 15 } /> }
											disabled={
												busy || editing !== null
											}
											aria-label={sprintf(
												/* translators: %s: checklist item text. */
												__( 'Delete checklist item: %s', 'pandatask' ),
												item.text
											)}
											data-checklist-delete={ item.id }
											title={__( 'Delete item', 'pandatask' )}
											onClick={ async ( event ) => {
												remember( event.currentTarget, '.pandat69-checklist-row' );
												pendingDeleteRef.current = { countBefore: items.length };
												const deleted = await save(
													items.filter(
														( candidate ) =>
															candidate.id !==
															item.id
													)
												);
												if ( deleted ) {
													const deletedIndex = index;
													const deletedItem = item;
													toast(
														sprintf(
															/* translators: %s: checklist item text. */
															__( 'Deleted checklist item “%s”.', 'pandatask' ),
															deletedItem.text
														),
														{
															onUndo: async () => {
																const latest = latestRef.current;
																if ( ! latest ) return;
																const restored = [ ...latest.items ];
																restored.splice(
																	Math.min( deletedIndex, restored.length ),
																	0,
																	deletedItem
																);
																if ( await latest.save( restored ) ) {
																	pendingRestoreRef.current = {
																		id: deletedItem.id,
																		text: deletedItem.text,
																	};
																	toast(
																		sprintf(
																			/* translators: %s: checklist item text. */
																			__( 'Restored “%s”.', 'pandatask' ),
																			deletedItem.text
																		)
																	);
																} else {
																	toast(
																		sprintf(
																			/* translators: %s: checklist item text. */
																			__( 'Couldn\'t restore “%s”: the checklist has changed since. Add it again from the checklist.', 'pandatask' ),
																			deletedItem.text
																		)
																	);
																}
															},
														}
													);
												}
												if ( ! deleted ) {
													pendingDeleteRef.current = null;
													// The row is back; restore
													// focus once the buttons are
													// enabled again.
													window.requestAnimationFrame( () => restore() );
												}
											} }
										/>
									</div>
								) }
							</div>
							{ editing === item.id && renderEditForm() }
						</li>
					) ) }
				</ul>
			) }
			{ canEdit && editing !== null && ! editingItemExists && (
				<div>
					<p className="pandat69-ui-field-error" role="alert">
						{__( 'This item was removed elsewhere. Restore it with your changes or cancel.', 'pandatask' )}
					</p>
					{ renderEditForm() }
				</div>
			) }
			{ canEdit && (
				<form className="pandat69-checklist-entry" onSubmit={ addItem }>
					<label
						className="pandat69-visually-hidden"
						htmlFor={ `${ headingId }-new` }
					>
						{__( 'Add a checklist item', 'pandatask' )}
					</label>
					<TextInput
						ref={ inputRef }
						id={ `${ headingId }-new` }
						value={ draft }
						placeholder={__( 'Add an item…', 'pandatask' )}
						aria-describedby={ `${ headingId }-new-limit` }
						required
						readOnly={ busy }
						disabled={ items.length >= 100 || editing !== null }
						onChange={ ( event ) => {
							setDraftLimitExceeded(
								codePointLength( event.target.value ) >
									CHECKLIST_ITEM_MAX_LENGTH
							);
							setDraft( limitItemText( event.target.value ) );
						} }
					/>
					{ codePointLength( draft ) > 0 && (
						<span
							id={ `${ headingId }-new-limit` }
							className="pandat69-ui-field-hint"
							style={ { flexBasis: '100%' } }
							aria-live="polite"
						>
							{sprintf(
								/* translators: 1: current character count, 2: maximum character count. */
								__( '%1$d / %2$d characters', 'pandatask' ),
								codePointLength( draft ),
								CHECKLIST_ITEM_MAX_LENGTH
							)}
						</span>
					) }
					{ draftLimitExceeded && (
						<span
							className="pandat69-ui-field-error"
							style={ { flexBasis: '100%' } }
							role="alert"
						>
							{sprintf(
								/* translators: %d: maximum number of characters. */
								__( 'Checklist items must be %d characters or fewer.', 'pandatask' ),
								CHECKLIST_ITEM_MAX_LENGTH
							)}
						</span>
					) }
					<Button
						type="submit"
						disabled={
							busy ||
							! draft.trim() ||
							items.length >= 100 ||
							editing !== null
						}
					>
						<Icon name="plus" size={ 16 } />{' '}{__( 'Add', 'pandatask' )}
					</Button>
				</form>
			) }
			{ items.length >= 100 && canEdit && (
				<p className="pandat69-ui-field-hint">
					{__( 'This checklist has reached its limit of 100 items.', 'pandatask' )}
				</p>
			) }
			{ task.recurrence_series_id && (
				<div className="pandat69-checklist-future">
					<p className="pandat69-ui-field-hint">
						{__( 'Checklist edits apply to this occurrence.', 'pandatask' )}
					</p>
					{ canEdit &&
						recurrence.data?.series.can_edit &&
						Number( recurrence.data.series.current_task_id ) ===
							Number( task.id ) && (
							<Button
								disabled={
									busy ||
									editing !== null ||
									Boolean( draft.trim() )
								}
								onClick={ () => save( items, 'future' ) }
							>
								{__( 'Use these steps for future occurrences', 'pandatask' )}
							</Button>
						) }
					{ futureSaved && (
						<p role="status">
							{__( 'Future occurrences will start with these steps unchecked.', 'pandatask' )}
						</p>
					) }
				</div>
			) }
			{ mutation.isError && (
				<p className="pandat69-ui-field-error" role="alert">
					{ mutation.error?.status === 409
						? __( 'The checklist or series changed elsewhere. The latest data has been loaded; review it and try again.', 'pandatask' )
						: mutation.error?.message ||
						  __( 'The checklist could not be saved. Please try again.', 'pandatask' ) }
				</p>
			) }
		</section>
	);
};

export default TaskChecklist;
