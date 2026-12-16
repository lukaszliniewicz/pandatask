import { workAreaDisplayName } from './workAreaModel.mjs';
import { getDateSettings } from './dateFormat.mjs';
import {
	formatWorkDuration,
	getBoardLabel,
	getCapacityLabel,
	getWorkAllocationLabel,
	getWorkEntryPresentation,
} from './workReportModel.mjs';
import { __ } from '@wordpress/i18n';

export const WORK_REPORT_DIMENSIONS = [
	{
		value: 'board',
		label: __( 'Groups and boards', 'pandatask' ),
		field: 'board_breakdown',
	},
	{
		value: 'category',
		label: __( 'Task categories', 'pandatask' ),
		field: 'category_breakdown',
	},
	{
		value: 'work-area',
		label: __( 'Work areas', 'pandatask' ),
		field: 'work_area_breakdown',
	},
	{
		value: 'work-subarea',
		label: __( 'Work subareas', 'pandatask' ),
		field: 'work_subarea_breakdown',
	},
	{
		value: 'activity',
		label: __( 'Work types', 'pandatask' ),
		field: 'activity_breakdown',
	},
	{
		value: 'project',
		label: __( 'Projects', 'pandatask' ),
		field: 'project_breakdown',
	},
	{
		value: 'capacity',
		label: __( 'Capacity', 'pandatask' ),
		field: 'capacity_breakdown',
	},
	{
		value: 'task',
		label: __( 'Tasks', 'pandatask' ),
		field: 'task_breakdown',
	},
];

export const EMPTY_WORK_LOG_SELECTION = {
	search: '',
	board_name: '',
	project_id: '',
	category_id: '',
	work_area_id: '',
	activity_type: '',
	capacity: '',
	kind: '',
	sort: 'work_date:desc',
};

export const WORK_ENTRY_SORTS = [
	{ value: 'work_date:desc', label: __( 'Newest first', 'pandatask' ) },
	{ value: 'work_date:asc', label: __( 'Oldest first', 'pandatask' ) },
	{
		value: 'duration_seconds:desc',
		label: __( 'Longest first', 'pandatask' ),
	},
	{
		value: 'duration_seconds:asc',
		label: __( 'Shortest first', 'pandatask' ),
	},
	{ value: 'title:asc', label: __( 'Title A–Z', 'pandatask' ) },
	{ value: 'activity_type:asc', label: __( 'Work type A–Z', 'pandatask' ) },
];

export const validWorkLogRange = ( start, end ) => {
	const validDate = ( value ) => {
		if ( ! /^\d{4}-\d{2}-\d{2}$/.test( value || '' ) ) {
			return false;
		}
		const date = new Date( `${ value }T12:00:00Z` );
		return (
			! Number.isNaN( date.getTime() ) &&
			date.toISOString().slice( 0, 10 ) === value
		);
	};
	return validDate( start ) && validDate( end ) && start <= end;
};

export const workSelectionParams = ( range, selection, search = '' ) => {
	const [ sortBy, order ] = ( selection.sort || 'work_date:desc' ).split(
		':'
	);
	const params = {
		start_date: range.startDate,
		end_date: range.endDate,
		sort_by: sortBy,
		order,
	};
	for ( const key of [
		'activity_type',
		'board_name',
		'project_id',
		'category_id',
		'work_area_id',
		'capacity',
		'kind',
	] ) {
		if ( selection[ key ] !== '' && selection[ key ] !== undefined ) {
			params[ key ] = [
				'project_id',
				'category_id',
				'work_area_id',
			].includes( key )
				? Number( selection[ key ] )
				: selection[ key ];
		}
	}
	if ( search.trim() ) {
		params.search = search.trim();
	}
	return params;
};

const workSnapshotLabel = ( choice, boards, fallback ) => {
	const name = choice.name || fallback;
	const contexts = ( choice.board_names || [] ).map( ( board ) =>
		getBoardLabel( board, boards )
	);
	return contexts.length ? `${ name } · ${ contexts.join( ' / ' ) }` : name;
};

export const workCategoryLabel = ( category, boards = [] ) =>
	workSnapshotLabel(
		category,
		boards,
		__( 'Unnamed task category', 'pandatask' )
	);

export const workProjectLabel = ( project, boards = [] ) =>
	workSnapshotLabel( project, boards, __( 'Unnamed project', 'pandatask' ) );

export const workProjectsForBoard = ( projects = [], boardName = '' ) =>
	boardName
		? projects.filter( ( project ) =>
				project.board_names?.includes( boardName )
			)
		: projects;

export const changeWorkLogSelection = (
	selection,
	key,
	value,
	options = {}
) => {
	const next = { ...selection, [ key ]: value };
	if ( key === 'board_name' && value && selection.project_id ) {
		const project = options.projects?.find(
			( item ) => String( item.id ) === String( selection.project_id )
		);
		if ( project && ! project.board_names?.includes( value ) ) {
			next.project_id = '';
		}
	}
	return next;
};

export const workBreakdownRows = (
	report,
	dimension,
	{ activityTypes = [], boards = [], sort = 'duration_seconds:desc' } = {}
) => {
	const field = WORK_REPORT_DIMENSIONS.find(
		( item ) => item.value === dimension
	)?.field;
	const grouped = new Map();
	for ( const row of report?.[ field ] || [] ) {
		if (
			[ 'activity', 'capacity' ].includes( dimension ) &&
			row.kind === 'residual'
		) {
			continue;
		}
		const id =
			row.id ?? row.activity_type ?? row.capacity ?? row.name ?? '';
		let label = row.name || __( 'Not specified', 'pandatask' );
		if ( dimension === 'board' ) {
			label = getBoardLabel( row.board_name || id, boards );
		}
		if ( [ 'category', 'project' ].includes( dimension ) ) {
			const choices =
				dimension === 'project'
					? report.filter_options?.projects
					: report.filter_options?.categories;
			const choice = choices?.find(
				( item ) => Number( item.id ) === Number( row.id )
			);
			if ( choice ) {
				const labelFor =
					dimension === 'project'
						? workProjectLabel
						: workCategoryLabel;
				label = labelFor( { ...choice, name: row.name }, boards );
			}
		}
		if ( dimension === 'work-subarea' && row.id ) {
			label = workAreaDisplayName(
				row.id,
				report.filter_options?.work_areas || []
			);
		}
		if ( dimension === 'activity' ) {
			label = getWorkEntryPresentation(
				{ activity_type: row.activity_type },
				{ activityTypes }
			).typeLabel;
		}
		if ( dimension === 'capacity' ) {
			const value = row.capacity || row.name;
			label = value
				? getCapacityLabel( value ) ||
					value.charAt( 0 ).toUpperCase() + value.slice( 1 )
				: __( 'Unspecified', 'pandatask' );
		}
		// IDs keep identically named projects/categories on different boards distinct.
		// Names preserve separate historical labels after a rename.
		const key = `${ id }:${ label }`;
		const current = grouped.get( key ) || {
			key,
			label,
			duration_seconds: 0,
		};
		current.duration_seconds += Number( row.duration_seconds || 0 );
		grouped.set( key, current );
	}
	const [ fieldName, direction ] = sort.split( ':' );
	return Array.from( grouped.values() ).sort( ( left, right ) => {
		const result =
			fieldName === 'name'
				? left.label.localeCompare( right.label )
				: left.duration_seconds - right.duration_seconds;
		return result
			? result * ( direction === 'desc' ? -1 : 1 )
			: left.key.localeCompare( right.key );
	} );
};

export const workTrendBuckets = (
	rows = [],
	startDate = '',
	endDate = '',
	options = {}
) => {
	if ( ! validWorkLogRange( startDate, endDate ) ) {
		return { unit: 'day', stride: 1, rows: [] };
	}
	const { startOfWeek } = getDateSettings( options );
	const start = new Date( `${ startDate }T12:00:00Z` );
	const end = new Date( `${ endDate }T12:00:00Z` );
	const span = ( end - start ) / 86400000;
	let unit = 'day';
	if ( span > 180 ) {
		unit = 'month';
	} else if ( span > 45 ) {
		unit = 'week';
	}
	const months =
		( end.getUTCFullYear() - start.getUTCFullYear() ) * 12 +
		end.getUTCMonth() -
		start.getUTCMonth() +
		1;
	const stride =
		unit === 'month' ? Math.max( 1, Math.ceil( months / 60 ) ) : 1;
	const monthOrigin = start.getUTCFullYear() * 12 + start.getUTCMonth();
	const bucketDate = ( value ) => {
		const date = new Date( value );
		if ( unit === 'month' ) {
			const month =
				monthOrigin +
				Math.floor(
					( date.getUTCFullYear() * 12 +
						date.getUTCMonth() -
						monthOrigin ) /
						stride
				) *
					stride;
			date.setUTCDate( 1 );
			date.setUTCFullYear( Math.floor( month / 12 ), month % 12 );
		}
		if ( unit === 'week' ) {
			date.setUTCDate(
				date.getUTCDate() -
					( ( date.getUTCDay() - startOfWeek + 7 ) % 7 )
			);
		}
		return date;
	};
	const buckets = new Map();
	const cursor = bucketDate( start );
	while ( cursor <= end ) {
		buckets.set( cursor.toISOString().slice( 0, 10 ), 0 );
		if ( unit === 'month' ) {
			cursor.setUTCMonth( cursor.getUTCMonth() + stride );
		} else {
			cursor.setUTCDate(
				cursor.getUTCDate() + ( unit === 'week' ? 7 : 1 )
			);
		}
	}
	for ( const row of rows ) {
		if ( row.work_date < startDate || row.work_date > endDate ) {
			continue;
		}
		const date = new Date( `${ row.work_date }T12:00:00Z` );
		if ( Number.isNaN( date.getTime() ) ) {
			continue;
		}
		const key = bucketDate( date ).toISOString().slice( 0, 10 );
		buckets.set(
			key,
			( buckets.get( key ) || 0 ) + Number( row.duration_seconds || 0 )
		);
	}
	return {
		unit,
		stride,
		rows: Array.from( buckets, ( [ date, seconds ] ) => ( {
			date,
			seconds,
		} ) ),
	};
};

export const workEntryCsvRows = (
	entries,
	activityTypes,
	boards,
	areas = [],
	includeWorkArea = false
) =>
	entries.map( ( entry ) => {
		const presentation = getWorkEntryPresentation( entry, {
			activityTypes,
			boards,
		} );
		return [
			entry.work_date,
			presentation.typeLabel,
			...( includeWorkArea
				? [ workAreaDisplayName( entry.work_area_id, areas ) ]
				: [] ),
			presentation.title,
			Number( entry.reported_seconds ?? entry.duration_seconds ?? 0 ),
			Number( entry.duration_seconds || 0 ),
			entry.capacity || '',
			( entry.allocations || [] )
				.map( ( allocation ) =>
					getWorkAllocationLabel( allocation, boards )
				)
				.join( ' | ' ),
			entry.notes || '',
		];
	} );

export const workBreakdownCsvRows = ( rows ) => [
	[
		__( 'Group', 'pandatask' ),
		__( 'Duration (seconds)', 'pandatask' ),
		__( 'Duration', 'pandatask' ),
	],
	...rows.map( ( row ) => [
		row.label,
		row.duration_seconds,
		formatWorkDuration( row.duration_seconds ),
	] ),
];
