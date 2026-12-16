import { __ } from '@wordpress/i18n';
export const minutesToSeconds = ( minutes ) =>
	Math.max( 0, Math.round( Number( minutes || 0 ) * 60 ) );

export const summarizeAllocationDrafts = (
	durationMinutes,
	allocations = []
) => {
	const totalMinutes = Math.max( 0, Number( durationMinutes || 0 ) );
	const allocatedMinutes = allocations.reduce(
		( total, allocation ) =>
			total + Math.max( 0, Number( allocation.minutes || 0 ) ),
		0
	);
	return {
		totalMinutes,
		allocatedMinutes,
		remainingMinutes: Math.max( 0, totalMinutes - allocatedMinutes ),
		overallocatedMinutes: Math.max( 0, allocatedMinutes - totalMinutes ),
	};
};

export const validateAllocationDrafts = (
	durationSeconds,
	allocations = []
) => {
	if ( ! allocations.length ) {
		return '';
	}
	const targetKeys = [];
	for ( const allocation of allocations ) {
		const targetType =
			allocation.targetType ||
			( allocation.boardName ? 'board' : 'task' );
		if ( targetType === 'board' ) {
			if ( ! String( allocation.boardName || '' ).trim() ) {
				return __(
					'Choose a board for each board allocation, or remove the empty allocation row.',
					'pandatask'
				);
			}
			targetKeys.push(
				`board:${ String( allocation.boardName ).trim() }`
			);
		} else {
			if ( ! allocation.taskId ) {
				return __(
					'Choose a task for each task allocation, or remove the empty allocation row.',
					'pandatask'
				);
			}
			targetKeys.push( `task:${ Number( allocation.taskId ) }` );
		}
		if ( minutesToSeconds( allocation.minutes ) <= 0 ) {
			return __(
				'Each allocation needs a positive duration.',
				'pandatask'
			);
		}
	}
	if ( new Set( targetKeys ).size !== targetKeys.length ) {
		return __(
			'A task or board can appear only once in a work entry. Combine its allocated minutes into one row.',
			'pandatask'
		);
	}
	const allocatedSeconds = allocations.reduce(
		( total, allocation ) => total + minutesToSeconds( allocation.minutes ),
		0
	);
	if ( allocatedSeconds > Math.max( 0, Number( durationSeconds || 0 ) ) ) {
		return __(
			'Allocated time cannot exceed the total work-entry duration.',
			'pandatask'
		);
	}
	return '';
};

export const buildAllocationPayload = ( allocations = [] ) =>
	allocations.map( ( allocation ) => {
		const targetType =
			allocation.targetType ||
			( allocation.boardName ? 'board' : 'task' );
		return {
			...( targetType === 'board'
				? { board_name: String( allocation.boardName || '' ).trim() }
				: { task_id: Number( allocation.taskId ) } ),
			seconds: minutesToSeconds( allocation.minutes ),
			...( targetType === 'task' && allocation.residualHandling
				? { residual_handling: allocation.residualHandling }
				: {} ),
		};
	} );

export const workAllocationTargetLabel = ( allocation = {} ) => {
	const taskName = String( allocation.task_name_snapshot || '' ).trim();
	if ( taskName ) {
		return taskName;
	}

	const boardName = String( allocation.board_name_snapshot || '' ).trim();
	if ( /^group_\d+$/.test( boardName ) ) {
		return __( 'Group board', 'pandatask' );
	}
	if ( /^user_\d+$/.test( boardName ) ) {
		return __( 'Private board', 'pandatask' );
	}
	return boardName || __( 'Board', 'pandatask' );
};

export const buildSuggestionAllocationOverride = (
	durationSeconds,
	providerAllocations = [],
	taskAllocations = []
) => {
	if ( ! taskAllocations.length ) {
		return null;
	}

	const totalSeconds = Math.max( 0, Number( durationSeconds || 0 ) );
	const allocatedSeconds = taskAllocations.reduce(
		( total, allocation ) =>
			total + Math.max( 0, Number( allocation.seconds || 0 ) ),
		0
	);
	if ( allocatedSeconds > totalSeconds ) {
		throw new Error(
			__(
				'Task allocations cannot exceed the confirmed work duration.',
				'pandatask'
			)
		);
	}

	const allocations = taskAllocations.map( ( allocation ) => ( {
		...allocation,
	} ) );
	const providerBoardAllocation = providerAllocations.find(
		( allocation ) => allocation?.board_name && ! allocation?.task_id
	);
	if ( providerBoardAllocation && allocatedSeconds < totalSeconds ) {
		allocations.push( {
			board_name: providerBoardAllocation.board_name,
			seconds: totalSeconds - allocatedSeconds,
		} );
	}
	return allocations;
};
