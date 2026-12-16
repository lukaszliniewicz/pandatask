import React, { useEffect, useMemo, useState } from 'react';
import { useWorkLogSharing, useWorkMutations } from '../../hooks/useWorkLog';
import Icon from '../Icon';
import Modal from '../Modal';
import { EmptyState } from '../ui';
import { Checkbox } from '../ui';
import Button from '../ui/Button';
import { __ } from '@wordpress/i18n';

const EMPTY_GROUPS = [];

const WorkLogSharingDialog = ( { isOpen, onClose } ) => {
	const sharingQuery = useWorkLogSharing( { enabled: isOpen } );
	const { updateSharing } = useWorkMutations();
	const [ selected, setSelected ] = useState( [] );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		if ( ! isOpen || ! sharingQuery.data ) return;
		setSelected(
			( sharingQuery.data.shared_group_ids || [] ).map( ( id ) => Number( id ) )
		);
		setError( '' );
	}, [ isOpen, sharingQuery.data ] );

	const groups = sharingQuery.data?.groups || EMPTY_GROUPS;
	const enabledGroups = useMemo(
		() => groups.filter( ( group ) => group.enabled ),
		[ groups ]
	);
	const disabledGroups = useMemo(
		() => groups.filter( ( group ) => ! group.enabled ),
		[ groups ]
	);

	const toggle = ( groupId ) => {
		setSelected( ( current ) =>
			current.includes( groupId )
				? current.filter( ( id ) => id !== groupId )
				: [ ...current, groupId ]
		);
	};

	const save = async () => {
		setError( '' );
		try {
			await updateSharing.mutateAsync( selected );
			onClose();
		} catch ( requestError ) {
			setError(
				requestError?.message || __( 'Your sharing choices could not be saved.', 'pandatask' )
			);
		}
	};

	return (
		<Modal isOpen={ isOpen } onClose={ onClose } title={__( 'Share your work log', 'pandatask' )}>
			<div className="pandat69-work-sharing-dialog">
				<div className="pandat69-work-sharing-warning">
					<span aria-hidden="true">
						<Icon name="shield" size={ 20 } />
					</span>
					<div>
						<strong>{__( 'You stay in control', 'pandatask' )}</strong>
						<p>
							{__( 'Selecting a group shares your complete work log, past and future entries, including titles, notes, time, work types, and allocations, with current members of that group, site administrators, and community moderators.', 'pandatask' )}
						</p>
						<small>
							{__( 'The shared view is read-only. Clearing a group removes access through that group immediately.', 'pandatask' )}
						</small>
					</div>
				</div>

				{ sharingQuery.isLoading ? (
					<div className="pandat69-loading" role="status">
						{__( 'Loading your groups…', 'pandatask' )}
					</div>
				) : sharingQuery.isError ? (
					<div className="pandat69-error" role="alert">
						{__( 'Your group sharing settings could not be loaded.', 'pandatask' )}
					</div>
				) : (
					<>
						<fieldset className="pandat69-work-sharing-groups">
							<legend>{__( 'Groups that can receive your log', 'pandatask' )}</legend>
							{ enabledGroups.length ? (
								enabledGroups.map( ( group ) => {
									const groupId = Number( group.id );
									return (
										<label key={ groupId }>
											<Checkbox
												checked={ selected.includes( groupId ) }
												onChange={ () => toggle( groupId ) }
												aria-label={ group.name }
											/>
											<span>
												<strong>{ group.name }</strong>
												<small>
													{ selected.includes( groupId )
														? __( 'Your full log is shared here', 'pandatask' )
														: __( 'Not currently shared', 'pandatask' ) }
												</small>
											</span>
										</label>
									);
								} )
							) : (
								<EmptyState>
									{__( 'None of your groups has enabled member work logs yet.', 'pandatask' )}
								</EmptyState>
							) }
						</fieldset>

						{ disabledGroups.length > 0 && (
							<div className="pandat69-work-sharing-unavailable">
								<strong>{__( 'Not available yet', 'pandatask' )}</strong>
								<p>
									{ disabledGroups.map( ( group ) => group.name ).join( ', ' ) }
								</p>
								<small>
									{__( 'A group administrator must enable member work logs first.', 'pandatask' )}
								</small>
							</div>
						) }
					</>
				) }

				{ error && (
					<div className="pandat69-error" role="alert">
						{ error }
					</div>
				) }

				<div className="pandat69-modal-actions">
					<Button
						onClick={ onClose }
					>
						{__( 'Cancel', 'pandatask' )}
					</Button>
					<Button variant="primary"
						disabled={
							sharingQuery.isLoading ||
							sharingQuery.isError ||
							! sharingQuery.data ||
							updateSharing.isPending
						}
						onClick={ save }
					>
						{ updateSharing.isPending ? __( 'Sharing…', 'pandatask' ) : __( 'Share', 'pandatask' ) }
					</Button>
				</div>
			</div>
		</Modal>
	);
};

export default WorkLogSharingDialog;
