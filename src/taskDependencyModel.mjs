import { __, sprintf } from '@wordpress/i18n';
const isTruthyFlag = ( value ) => [ true, 1, '1' ].includes( value );

const hasDate = ( value ) =>
	typeof value === 'string' && value !== '' && value !== '0000-00-00';

const predecessorName = ( predecessor ) =>
	typeof predecessor?.name === 'string' ? predecessor.name.trim() : '';

export const isDependencyBlocked = ( task ) =>
	Boolean( task ) &&
	task.status !== 'done' &&
	isTruthyFlag( task.is_blocked );

export const blockingPredecessors = ( task ) =>
	( Array.isArray( task?.predecessors ) ? task.predecessors : [] ).filter(
		( predecessor ) => {
			if ( ! predecessor || isTruthyFlag( predecessor.archived ) ) {
				return false;
			}
			if ( predecessor.is_blocking !== undefined ) {
				return isTruthyFlag( predecessor.is_blocking );
			}
			return predecessor.status !== 'done';
		}
	);

const blockingNames = ( task ) =>
	blockingPredecessors( task ).map( predecessorName ).filter( Boolean );

const restrictedBlockingCount = ( task ) =>
	Math.max( 0, Number( task?.restricted_blocking_predecessor_count || 0 ) );

export const hiddenWaitingText = ( count ) =>
	count === 1
		? __( 'a task you cannot see', 'pandatask' )
		: sprintf(
				/* translators: %d: number of hidden tasks. */
				__( '%d tasks you cannot see', 'pandatask' ),
				count
			);

export const waitingOnLabel = ( task ) => {
	const parts = blockingNames( task );
	const restricted = restrictedBlockingCount( task );
	if ( restricted > 0 ) {
		parts.push( hiddenWaitingText( restricted ) );
	}
	if ( parts.length > 0 ) {
		return sprintf(
			/* translators: %s: names of the tasks this task waits on. */
			__( 'Waiting on %s', 'pandatask' ),
			parts.join( ', ' )
		);
	}
	const count = Number( task?.blocking_predecessor_count || 0 );
	return count > 1
		? sprintf(
				/* translators: %d: number of other tasks this task waits on. */
				__( 'Waiting on %d other tasks', 'pandatask' ),
				count
			)
		: __( 'Waiting on another task', 'pandatask' );
};

export const waitingOnChipText = ( task, compact = false ) => {
	if ( compact ) {
		return __( 'Waiting', 'pandatask' );
	}
	const names = blockingNames( task );
	if ( names.length > 0 ) {
		const more = names.length - 1 + restrictedBlockingCount( task );
		return more > 0
			? sprintf(
					/* translators: 1: task name, 2: number of further tasks. */
					__( 'Waiting on %1$s and %2$d more', 'pandatask' ),
					names[ 0 ],
					more
				)
			: sprintf(
					/* translators: %s: task name. */
					__( 'Waiting on %s', 'pandatask' ),
					names[ 0 ]
				);
	}
	const restricted = restrictedBlockingCount( task );
	if ( restricted > 0 ) {
		return sprintf(
			/* translators: %s: summary of hidden tasks. */
			__( 'Waiting on %s', 'pandatask' ),
			hiddenWaitingText( restricted )
		);
	}
	return waitingOnLabel( task );
};

// Mirrors processDependencyCascade in TaskMutationService.php: when the
// last open task this task waits on is completed, a pending task starts
// automatically (unless its own start date is in the future), and a task
// with any other status keeps that status.
export const waitingStatusText = ( task, today = null ) => {
	const currentDate = today ?? new Date().toISOString().slice( 0, 10 );
	const hasFutureStart =
		hasDate( task?.start_date ) && task.start_date > currentDate;
	if ( task?.status === 'pending' && hasFutureStart ) {
		return __(
			'When the last of these tasks is completed, this task stops waiting. Because it has a future start date, it does not start yet.',
			'pandatask'
		);
	}
	if ( task?.status === 'pending' ) {
		return __(
			'When the last of these tasks is completed, this task starts automatically because it is pending. A task with another status keeps that status.',
			'pandatask'
		);
	}
	return __(
		'When the last of these tasks is completed, this task stops waiting. Its status stays as it is.',
		'pandatask'
	);
};

export const provisionalStartDate = ( task ) => {
	if ( hasDate( task?.start_date ) ) {
		return { date: task.start_date, provisional: false };
	}
	return hasDate( task?.provisional_start_date )
		? { date: task.provisional_start_date, provisional: true }
		: null;
};

export const provisionalDeadlineDate = ( task ) => {
	if ( hasDate( task?.deadline ) ) {
		return { date: task.deadline, provisional: false };
	}
	return hasDate( task?.provisional_deadline )
		? { date: task.provisional_deadline, provisional: true }
		: null;
};

export const provisionalExplanation = ( task ) => {
	const names = blockingNames( task );
	if ( names.length === 1 ) {
		return sprintf(
			/* translators: %s: task name. */
			__( 'Planned from when %s is due.', 'pandatask' ),
			names[ 0 ]
		);
	}
	if ( names.length > 1 ) {
		return sprintf(
			/* translators: %s: names of tasks this task waits on. */
			__( 'Planned from when %s are due.', 'pandatask' ),
			names.join( ', ' )
		);
	}
	return __(
		'Planned from when the task this task is waiting on is due.',
		'pandatask'
	);
};
