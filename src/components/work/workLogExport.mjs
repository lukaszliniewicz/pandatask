import { __ } from '@wordpress/i18n';
import { workLogCsv } from '../../workLogUiModel.mjs';
import { workEntryCsvRows } from '../../workLogExplorerModel.mjs';

export const downloadWorkText = ( content, filename ) => {
	const url = URL.createObjectURL(
		new Blob( Array.isArray( content ) ? content : [ content ], {
			type: 'text/csv;charset=utf-8',
		} )
	);
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = filename;
	link.click();
	window.setTimeout( () => URL.revokeObjectURL( url ), 0 );
};

export const collectWorkLogCsv = async (
	apiClient,
	route,
	filters,
	activityTypes,
	boards,
	areas = [],
	includeWorkArea = false
) => {
	const parts = [
		workLogCsv( [
			[
				__( 'Date', 'pandatask' ),
				__( 'Work type', 'pandatask' ),
				...( includeWorkArea
					? [ __( 'Work area', 'pandatask' ) ]
					: [] ),
				__( 'Title', 'pandatask' ),
				__( 'Selected duration (seconds)', 'pandatask' ),
				__( 'Full entry duration (seconds)', 'pandatask' ),
				__( 'Capacity', 'pandatask' ),
				__( 'Allocated targets', 'pandatask' ),
				__( 'Notes', 'pandatask' ),
			],
		] ),
	];
	const limit = 500;
	let offset = 0;
	for (;;) {
		const response = await apiClient.get( route, {
			params: { ...filters, include_report: false, limit, offset },
		} );
		const entries = response.entries || [];
		if ( entries.length ) {
			parts.push(
				`\n${ workLogCsv( workEntryCsvRows( entries, activityTypes, boards, areas, includeWorkArea ) ).slice( 1 ) }`
			);
		}
		const pagination = response.pagination;
		if (
			pagination?.has_more === false ||
			( ! pagination && entries.length < limit )
		) {
			break;
		}
		const next = pagination
			? Number( pagination.next_offset )
			: offset + limit;
		if (
			! entries.length ||
			! Number.isSafeInteger( next ) ||
			next <= offset
		) {
			throw new Error(
				__(
					'The export stopped because pagination did not advance. Please try again.',
					'pandatask'
				)
			);
		}
		offset = next;
	}
	return parts;
};
