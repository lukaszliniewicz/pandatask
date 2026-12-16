// The board's filter defaults and the active-filter chips derived from
// them. Stock filters are applied by the server (status, search, assigned
// to me and project travel as query parameters), so a chip never carries a
// client-side count of hidden tasks.
import { __, sprintf } from '@wordpress/i18n';

export const DEFAULT_FILTERS = Object.freeze( {
	search: '',
	sort: 'created_at_desc',
	status: 'open',
	onlyMyTasks: false,
	archived: false,
	dependencyBlockedOnly: false,
	project: 'all',
} );

export const DEFAULT_SORT = DEFAULT_FILTERS.sort;
const DEFAULT_STATUS = DEFAULT_FILTERS.status;

// Filters in their board-default state do not count as active: the open
// status filter is the default, so it is named by its chip but never
// counted or badged. Sort is a view choice with its own pressed button,
// not a narrowing filter, so it is excluded here and from the chips.
export const countNonDefaultFilters = ( filters = {} ) => {
	let count = 0;
	if ( ( filters.status ?? DEFAULT_STATUS ) !== DEFAULT_STATUS ) {
		count += 1;
	}
	if ( filters.search ) {
		count += 1;
	}
	if ( filters.onlyMyTasks ) {
		count += 1;
	}
	if ( filters.dependencyBlockedOnly ) {
		count += 1;
	}
	const project = filters.project ?? 'all';
	if ( project !== 'all' ) {
		count += 1;
	}
	return count;
};

export const differsFromDefaults = ( filters = {} ) =>
	countNonDefaultFilters( filters ) > 0 ||
	( filters.sort ?? DEFAULT_SORT ) !== DEFAULT_SORT;

// Every chip removes exactly one narrowing filter by setting its key to
// the value carried on the descriptor.
export const getActiveFilterChips = (
	filters = {},
	{
		statusOptions = [],
		projectName = null,
		isUserBoard = false,
		hideStatusFilter = false,
	} = {}
) => {
	const chips = [];
	const status = filters.status ?? DEFAULT_STATUS;

	if ( ! hideStatusFilter && status !== '' ) {
		const optionLabel = statusOptions.find(
			( option ) => option.value === status
		)?.label;
		const label =
			status === DEFAULT_STATUS
				? __( 'Open tasks', 'pandatask' )
				: ( optionLabel || __( 'Open tasks', 'pandatask' ) ).replace(
						/ \(archived\)$/,
						''
					);
		chips.push( {
			id: 'status',
			filterKey: 'status',
			filterValue: '',
			label,
			removeLabel: sprintf(
				/* translators: %s: active filter label. */
				__( 'Remove %s filter', 'pandatask' ),
				label
			),
		} );
	}

	const project = filters.project ?? 'all';
	if ( project !== 'all' ) {
		const label =
			project === 'none'
				? __( 'No project', 'pandatask' )
				: sprintf(
						/* translators: %s: project name. */
						__( 'Project: %s', 'pandatask' ),
						projectName || __( 'Selected project', 'pandatask' )
					);
		chips.push( {
			id: 'project',
			filterKey: 'project',
			filterValue: 'all',
			label,
			removeLabel: __( 'Remove project filter', 'pandatask' ),
		} );
	}

	if ( filters.search ) {
		chips.push( {
			id: 'search',
			filterKey: 'search',
			filterValue: '',
			label: sprintf(
				/* translators: %s: search query. */
				__( 'Search: “%s”', 'pandatask' ),
				filters.search
			),
			removeLabel: __( 'Remove search filter', 'pandatask' ),
		} );
	}

	if ( filters.dependencyBlockedOnly ) {
		chips.push( {
			id: 'dependencyBlockedOnly',
			filterKey: 'dependencyBlockedOnly',
			filterValue: false,
			label: __( 'Waiting on another task', 'pandatask' ),
			removeLabel: __( 'Remove waiting-on filter', 'pandatask' ),
		} );
	}

	if ( filters.onlyMyTasks ) {
		chips.push( {
			id: 'onlyMyTasks',
			filterKey: 'onlyMyTasks',
			filterValue: false,
			label: isUserBoard
				? __( 'Private only', 'pandatask' )
				: __( 'Mine only', 'pandatask' ),
			removeLabel: __( 'Remove mine-only filter', 'pandatask' ),
		} );
	}

	return chips;
};
