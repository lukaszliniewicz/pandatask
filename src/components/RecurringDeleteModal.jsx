import React from 'react';
import Button from './ui/Button';
import { __ } from '@wordpress/i18n';

// Body only: BoardDialogLayer owns the Modal shell so Suspense and the
// chunk-failure boundary sit inside the dialog, like the other dialogs.
const RecurringDeleteModal = ( {
	onClose,
	onConfirm,
	isPending = false,
} ) => (
	<div className="pandat69-modal-body-content">
		<p>
			{__( 'Skipping archives this occurrence and keeps its work history. Stopping the series prevents new occurrences.', 'pandatask' )}
		</p>
		<div className="pandat69-form-actions">
			<Button
				pending={ isPending }
				onClick={ () => onConfirm( 'this' ) }
			>
				{__( 'Skip this occurrence', 'pandatask' )}
			</Button>
			<Button
				pending={ isPending }
				onClick={ () => onConfirm( 'following' ) }
			>
				{__( 'Stop repeating', 'pandatask' )}
			</Button>
			<Button variant="danger"
				pending={ isPending }
				onClick={ () => onConfirm( 'all' ) }
			>
				{__( 'Skip and stop repeating', 'pandatask' )}
			</Button>
			<Button
				pending={ isPending }
				onClick={ onClose }
				data-confirm-cancel
			>
				{__( 'Cancel', 'pandatask' )}
			</Button>
		</div>
	</div>
);
export default RecurringDeleteModal;
