import { __ } from '@wordpress/i18n';
import { formatDuration } from './dateFormat.mjs';
import { cleanBoardLabel } from './utils.js';

const DEFAULT_LABELS = {
	activity: __( 'Not specified', 'pandatask' ),
	board: __( 'Private tasks', 'pandatask' ),
	capacity: __( 'Not specified', 'pandatask' ),
	category: __( 'No task category', 'pandatask' ),
	project: __( 'No project', 'pandatask' ),
	task: __( 'No task', 'pandatask' ),
};

export const formatWorkDuration = ( seconds = 0 ) =>
	formatDuration( seconds ?? 0 );

const humanizeWorkKey = ( value = '' ) =>
	String( value )
		.replace( /^group_/, 'Group ' )
		.replace( /[_-]+/g, ' ' )
		.replace( /\b\w/g, ( character ) => character.toUpperCase() );

export const getCapacityLabel = ( value = '' ) => {
	switch ( String( value || '' ).toLowerCase() ) {
		case 'paid':
			return __( 'Paid', 'pandatask' );
		case 'volunteer':
			return __( 'Volunteer', 'pandatask' );
		case 'other':
			return __( 'Other', 'pandatask' );
		case 'unspecified':
			return __( 'Unspecified', 'pandatask' );
		default:
			return '';
	}
};

export const getWorkTypeLabel = ( key, activityTypes = [] ) => {
	if ( ! key ) {
		return DEFAULT_LABELS.activity;
	}
	return (
		activityTypes.find( ( item ) => item.key === key )?.label ||
		humanizeWorkKey( key )
	);
};

export const getWorkAllocationLabel = ( allocation, boards = [] ) => {
	const taskName = allocation.task_name_snapshot || allocation.task_name;
	if ( taskName ) {
		return taskName;
	}
	const boardName = allocation.board_name_snapshot || allocation.board_name;
	return boardName
		? getBoardLabel( boardName, boards )
		: __( 'Unallocated', 'pandatask' );
};

export const getBoardLabel = ( boardName, boards = [] ) => {
	if ( ! boardName ) {
		return DEFAULT_LABELS.board;
	}
	const board = boards.find(
		( item ) =>
			String( item.id ) === String( boardName ) ||
			item.board_name === boardName
	);
	const resolved =
		cleanBoardLabel( board?.display_name ) ||
		cleanBoardLabel( board?.name ) ||
		cleanBoardLabel( board?.label );
	if ( resolved ) {
		return resolved;
	}
	if ( String( boardName ).startsWith( 'user_' ) ) {
		return DEFAULT_LABELS.board;
	}
	// An unresolved board is a plain word, never its slug or a
	// humanised slug such as "Group 19".
	return __( 'This board', 'pandatask' );
};

const getBreakdownLabel = ( row, dimension, activityTypes, boards ) => {
	switch ( dimension ) {
		case 'activity':
			return getWorkTypeLabel( row.activity_type, activityTypes );
		case 'board':
			return getBoardLabel( row.board_name || row.name, boards );
		case 'capacity': {
			const value = row.capacity || row.name;
			return value
				? getCapacityLabel( value ) || humanizeWorkKey( value )
				: DEFAULT_LABELS.capacity;
		}
		case 'category':
			return (
				row.category_name_snapshot ||
				row.name ||
				DEFAULT_LABELS.category
			);
		case 'project':
			return (
				row.project_name_snapshot || row.name || DEFAULT_LABELS.project
			);
		case 'task':
			return row.task_name_snapshot || row.name || DEFAULT_LABELS.task;
		default:
			return __( 'Other', 'pandatask' );
	}
};

export const normalizeWorkBreakdown = (
	rows = [],
	{ dimension, activityTypes = [], boards = [] } = {}
) => {
	const grouped = new Map();
	rows.forEach( ( row ) => {
		if (
			[ 'activity', 'capacity' ].includes( dimension ) &&
			row.kind === 'residual'
		) {
			return;
		}
		const label = getBreakdownLabel(
			row,
			dimension,
			activityTypes,
			boards
		);
		grouped.set(
			label,
			( grouped.get( label ) || 0 ) + Number( row.duration_seconds || 0 )
		);
	} );

	return Array.from( grouped, ( [ label, durationSeconds ] ) => ( {
		label,
		duration_seconds: durationSeconds,
	} ) ).sort( ( first, second ) =>
		second.duration_seconds === first.duration_seconds
			? first.label.localeCompare( second.label )
			: second.duration_seconds - first.duration_seconds
	);
};

export const getWorkEntryPresentation = (
	entry,
	{ activityTypes = [], boards = [] } = {}
) => {
	const taskAllocation = ( entry.allocations || [] ).find(
		( allocation ) => allocation.task_id_snapshot
	);
	const boardAllocation = ( entry.allocations || [] ).find(
		( allocation ) => allocation.board_name
	);
	const isResidual = entry.kind === 'residual';

	return {
		isResidual,
		title: isResidual
			? taskAllocation?.task_name_snapshot ||
				__( 'Other task time', 'pandatask' )
			: entry.title,
		typeLabel: isResidual
			? __( 'Other task time', 'pandatask' )
			: getWorkTypeLabel( entry.activity_type, activityTypes ),
		contextLabel:
			taskAllocation?.task_name_snapshot ||
			getBoardLabel( boardAllocation?.board_name, boards ),
		task: taskAllocation
			? {
					id: taskAllocation.task_id_snapshot,
					name: taskAllocation.task_name_snapshot,
				}
			: null,
	};
};
