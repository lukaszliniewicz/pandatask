import React from 'react';
import WorkEntryForm from './WorkEntryForm';
import { useWorkMutations } from '../../hooks/useWorkLog';
import { __ } from '@wordpress/i18n';

// The board's Log work and Edit entry dialog body. The update mutation lives
// here, in the lazy work-entry chunk, instead of in the board's dialog layer,
// so the main bundle does not carry the work-log hooks.
const BoardWorkEntryForm = ( { task, entry, initialValues, onSaved } ) => {
	const { updateEntry } = useWorkMutations();
	return (
		<WorkEntryForm
			task={ task }
			initialValues={ entry || initialValues }
			onSubmitOverride={
				entry
					? ( data ) =>
							updateEntry.mutateAsync( {
								id: entry.id,
								data,
								previousAllocations: entry.allocations || [],
							} )
					: null
			}
			isSubmitting={ updateEntry.isPending }
			submitLabel={ entry ? __( 'Save changes', 'pandatask' ) : null }
			onSaved={ onSaved }
		/>
	);
};

export default BoardWorkEntryForm;
