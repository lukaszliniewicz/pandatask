import React from 'react';
import Icon from './Icon';
import { Chip } from './ui';
import { __ } from '@wordpress/i18n';

const ChecklistCount = ( { task } ) => {
	const total = task.checklist_total ?? task.checklist?.length ?? 0;
	const checked =
		task.checklist_checked ??
		task.checklist?.filter( ( item ) => item.checked ).length ??
		0;
	if ( ! total ) {
		return null;
	}

	return (
		<Chip
			icon={ <Icon name="list-todo" size={ 15 } /> }
			title={__( 'Checklist items checked', 'pandatask' )}
		>
			{ checked }/{ total }{' '}{__( 'checked', 'pandatask' )}
		</Chip>
	);
};

export default ChecklistCount;
