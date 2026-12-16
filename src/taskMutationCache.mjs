import { __, sprintf } from '@wordpress/i18n';

// The create endpoint answers a full decorated task to ordinary
// callers and only { message, id, status: 'received' } to a public
// bug reporter, who may not read the task back (P15-05). Callers that
// need the task itself unwrap it here; the acknowledgement has none.
export const taskFromCreateResponse = ( response ) => response?.task ?? null;

export const createTaskToastMessage = ( response ) => {
	if ( response?.task?.name ) {
		return sprintf(
			/* translators: %s: task name. */
			__( 'Created “%s”.', 'pandatask' ),
			response.task.name
		);
	}
	if ( response?.status === 'received' ) {
		return __( 'Thank you, your report was received.', 'pandatask' );
	}
	return null;
};

const toNumericId = ( value ) => {
	if ( value === null || value === undefined || value === '' ) {
		return NaN;
	}
	return Number( value );
};

export const sameTaskId = ( left, right ) => {
	const leftId = toNumericId( left );
	const rightId = toNumericId( right );
	return (
		Number.isFinite( leftId ) &&
		Number.isFinite( rightId ) &&
		leftId === rightId
	);
};

export const applyTaskPatch = ( tasks, taskId, patch ) => {
	if ( ! Array.isArray( tasks ) ) {
		return tasks;
	}
	return tasks.map( ( task ) =>
		sameTaskId( task.id, taskId ) ? { ...task, ...patch } : task
	);
};

export const restoreTask = ( tasks, taskId, previousTask ) => {
	if ( ! Array.isArray( tasks ) || ! previousTask ) {
		return tasks;
	}
	return tasks.map( ( task ) =>
		sameTaskId( task.id, taskId ) ? previousTask : task
	);
};

export const removeTaskById = ( tasks, taskId ) => {
	if ( ! Array.isArray( tasks ) ) {
		return tasks;
	}
	return tasks.filter( ( task ) => ! sameTaskId( task.id, taskId ) );
};

export const insertTaskAt = ( tasks, task, index ) => {
	if ( ! Array.isArray( tasks ) || ! task ) {
		return tasks;
	}
	if ( tasks.some( ( candidate ) => sameTaskId( candidate.id, task.id ) ) ) {
		return tasks;
	}
	const position = Math.max(
		0,
		Math.min( Number( index ) || 0, tasks.length )
	);
	const next = [ ...tasks ];
	next.splice( position, 0, task );
	return next;
};
