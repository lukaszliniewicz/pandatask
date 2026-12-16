import React, { useEffect, useRef, useState } from 'react';
import { useFocusAfterRemoval } from '../../utils/focusNeighbour';
import { useActivityTypes, useWorkMutations } from '../../hooks/useWorkLog';
import Icon from '../Icon';
import { EmptyState, useToast } from '../ui';
import Button from '../ui/Button';
import TextInput from '../ui/TextInput';
import Field from '../ui/Field';
import { createInterpolateElement } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

const errorMessage = ( error ) =>
	error?.response?.data?.message ||
	error?.message ||
	__( 'That change could not be saved. Please try again.', 'pandatask' );

const WorkTypeManager = () => {
	const {
		data: workTypes = [],
		isLoading,
		isError,
		refetch,
	} = useActivityTypes();
	const { createActivityType, updateActivityType, archiveActivityType } =
		useWorkMutations();
	const toast = useToast();
	const [ newLabel, setNewLabel ] = useState( '' );
	const [ editingKey, setEditingKey ] = useState( '' );
	const [ editingLabel, setEditingLabel ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const isMutating =
		createActivityType.isPending ||
		updateActivityType.isPending ||
		archiveActivityType.isPending;
	const containerRef = useRef( null );
	const createInputRef = useRef( null );
	const renameInputRef = useRef( null );
	const editReturnPendingRef = useRef( false );
	const togglePendingRef = useRef( false );
	const { remember, restore } = useFocusAfterRemoval( containerRef );

	// Opening a rename replaces its button: focus the field. Closing it
	// (save, cancel or Escape) returns focus to the row Rename button.
	useEffect( () => {
		if ( editingKey ) {
			renameInputRef.current?.focus();
		} else if ( editReturnPendingRef.current ) {
			editReturnPendingRef.current = false;
			restore();
		}
	}, [ editingKey, restore ] );

	// Archive and Restore disable themselves while pending; put focus
	// back on the button once the toggle settles.
	useEffect( () => {
		if ( ! isMutating && togglePendingRef.current ) {
			togglePendingRef.current = false;
			restore();
		}
	}, [ isMutating, restore ] );

	const cancelEdit = () => {
		editReturnPendingRef.current = true;
		setEditingKey( '' );
	};

	const create = async ( event ) => {
		event.preventDefault();
		if ( ! newLabel.trim() ) return;
		// Success clears the label and disables the focused Add button;
		// keep focus on the stable label field instead.
		createInputRef.current?.focus();
		setError( '' );
		try {
			await createActivityType.mutateAsync( { label: newLabel.trim() } );
			toast( sprintf(
				/* translators: %s: work type label. */
				__( 'Created work type “%s”.', 'pandatask' ),
				newLabel.trim()
			) );
			setNewLabel( '' );
		} catch ( creationError ) {
			setError( errorMessage( creationError ) );
		}
	};

	const save = async ( key ) => {
		if ( ! editingLabel.trim() ) return;
		setError( '' );
		try {
			await updateActivityType.mutateAsync( {
				key,
				data: { label: editingLabel.trim() },
			} );
			toast( sprintf(
				/* translators: %s: work type label. */
				__( 'Saved work type “%s”.', 'pandatask' ),
				editingLabel.trim()
			) );
			editReturnPendingRef.current = true;
			setEditingKey( '' );
		} catch ( updateError ) {
			setError( errorMessage( updateError ) );
		}
	};

	const setActive = async ( type, isActive, trigger = null ) => {
		if ( trigger ) remember( trigger );
		togglePendingRef.current = true;
		setError( '' );
		try {
			if ( isActive ) {
				await updateActivityType.mutateAsync( {
					key: type.key,
					data: { is_active: true },
				} );
				toast( sprintf(
					/* translators: %s: work type label. */
					__( 'Restored work type “%s”.', 'pandatask' ),
					type.label
				) );
			} else {
				await archiveActivityType.mutateAsync( { key: type.key } );
				toast( sprintf(
					/* translators: %s: work type label. */
					__( 'Archived work type “%s”.', 'pandatask' ),
					type.label
				) );
			}
		} catch ( updateError ) {
			setError( errorMessage( updateError ) );
		}
	};

	if ( isLoading ) {
		return <div className="pandat69-loading">{__( 'Loading work types…', 'pandatask' )}</div>;
	}
	if ( isError ) {
		return (
			<EmptyState
				message={__( 'Work types could not be loaded.', 'pandatask' )}
				action={
					<Button
						onClick={ () => refetch() }
					>
						{__( 'Try again', 'pandatask' )}
					</Button>
				}
			/>
		);
	}

	return (
		<div ref={ containerRef } className="pandat69-work-type-manager">
			<div className="pandat69-work-type-intro">
				<p>
					{createInterpolateElement(
						/* translators: <em> emphasises what work types describe. */
						__( 'Work types describe <em>what kind of work you did</em>: such as research, writing or a meeting. Task categories remain separate and describe what the task is about. These work types are personal to you. Rename or archive the defaults, or add your own; archived types remain on past work entries.', 'pandatask' ),
						{ em: <em /> }
					)}
				</p>
			</div>

			{ error && (
				<div className="pandat69-error" role="alert">
					{ error }
				</div>
			) }

			<form className="pandat69-work-type-create" onSubmit={ create }>
				<Field label={__( 'New work type', 'pandatask' )}>
					{({ id: controlId }) => (
					<div>
					<TextInput
						ref={ createInputRef }
						id={controlId}
						value={ newLabel }
						onChange={ ( event ) =>
							setNewLabel( event.target.value )
						}
						placeholder={__( 'e.g. Facilitation', 'pandatask' )}
						maxLength={ 80 }
					/>
					<Button variant="primary"
						type="submit"
						pending={ createActivityType.isPending }
						disabled={ ! newLabel.trim() }
					>
						<Icon name="plus" size={ 16 } />{' '}{__( 'Add type', 'pandatask' )}
					</Button>
					</div>
					)}
				</Field>
			</form>

			<ul className="pandat69-work-type-list">
				{ workTypes.map( ( type ) => {
					const active =
						type.is_active !== false && type.is_active !== 0;
					const editing = editingKey === type.key;
					return (
						<li
							key={ type.key }
							className={ active ? '' : 'is-archived' }
						>
							<div className="pandat69-work-type-name">
								{ editing ? (
									<TextInput
										ref={ renameInputRef }
										value={ editingLabel }
										onChange={ ( event ) =>
											setEditingLabel(
												event.target.value
											)
										}
										onKeyDown={ ( event ) => {
											if ( event.key === 'Escape' ) {
												event.preventDefault();
												event.stopPropagation();
												cancelEdit();
											} else if ( event.key === 'Enter' ) {
												event.preventDefault();
												save( type.key );
											}
										} }
										aria-label={sprintf(
											/* translators: %s: work type label. */
											__( 'Rename %s', 'pandatask' ),
											type.label
										)}
										maxLength={ 80 }
									/>
								) : (
									<div>
										<strong>{ type.label }</strong>
										<span>
											{sprintf(
												/* translators: 1: work type origin (Built in or Custom), 2: availability (Available or Archived). */
												__( '%1$s · %2$s', 'pandatask' ),
												type.is_system ? __( 'Built in', 'pandatask' ) : __( 'Custom', 'pandatask' ),
												active ? __( 'Available', 'pandatask' ) : __( 'Archived', 'pandatask' )
											)}
										</span>
									</div>
								) }
							</div>
							<div className="pandat69-work-type-actions">
								{ editing ? (
									<>
										<Button
											 className="pandat69-compact-control"
											onClick={ cancelEdit }
											pending={ isMutating }
										>
											{__( 'Cancel', 'pandatask' )}
										</Button>
										<Button
											 className="pandat69-compact-control"
											onClick={ () => save( type.key ) }
											pending={ isMutating }
											disabled={ ! editingLabel.trim() }
										>
											{__( 'Save', 'pandatask' )}
										</Button>
									</>
								) : (
									<>
										<Button
											 className="pandat69-compact-control"
											onClick={ ( event ) => {
												remember( event.currentTarget, 'li' );
												setEditingKey( type.key );
												setEditingLabel( type.label );
											} }
											pending={ isMutating }
										>
											{__( 'Rename', 'pandatask' )}
										</Button>
										<Button
											 className="pandat69-compact-control"
											onClick={ ( event ) =>
												setActive( type, ! active, event.currentTarget )
											}
											pending={ isMutating }
										>
											{ active ? __( 'Archive', 'pandatask' ) : __( 'Restore', 'pandatask' ) }
										</Button>
									</>
								) }
							</div>
						</li>
					);
				} ) }
			</ul>
		</div>
	);
};

export default WorkTypeManager;
