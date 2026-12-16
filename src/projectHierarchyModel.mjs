import { __, _n, sprintf } from '@wordpress/i18n';
// Project containment is independent of task hierarchy and task ownership.

// One count definition on both project surfaces (I-14, C-08): the
// project's own tasks that are not archived, split into open (status
// other than done) and done. The project list sends this split as
// task_counts beside its open-only task summaries; the workspace
// sends it as counts.open and counts.done. Older payloads without
// either fall back to counting the summaries that are present.
const countValue = ( value ) =>
	Number.isFinite( Number( value ) ) && Number( value ) > 0
		? Math.floor( Number( value ) )
		: 0;

export const projectTaskCounts = ( project ) => {
	const counts = project?.task_counts;
	if ( counts && ( 'open' in counts || 'done' in counts ) ) {
		return {
			open: countValue( counts.open ),
			done: countValue( counts.done ),
		};
	}
	const tasks = project?.tasks || [];
	return {
		open: tasks.filter( ( task ) => task.status !== 'done' ).length,
		done: tasks.filter( ( task ) => task.status === 'done' ).length,
	};
};

export const formatProjectTaskCounts = ( counts ) => {
	const open = countValue( counts?.open );
	const done = countValue( counts?.done );
	const openLabel = sprintf(
		/* translators: %d: number of open tasks. */
		_n( '%d open task', '%d open tasks', open, 'pandatask' ),
		open
	);
	return sprintf(
		/* translators: 1: open task count, 2: number of done tasks. */
		__( '%1$s, %2$d done', 'pandatask' ),
		openLabel,
		done
	);
};

export const projectHierarchyRows = ( projects = [] ) => {
	const sortedProjects = [ ...projects ].sort(
		( a, b ) =>
			String( a.name ).localeCompare( String( b.name ) ) ||
			Number( a.id ) - Number( b.id )
	);
	const byId = new Map(
		sortedProjects.map( ( project ) => [ Number( project.id ), project ] )
	);
	const children = new Map();
	const roots = [];
	for ( const project of sortedProjects ) {
		const parent = byId.get( Number( project.parent_project_id ) );
		if (
			parent &&
			parent !== project &&
			parent.board_name === project.board_name
		) {
			const key = Number( parent.id );
			if ( ! children.has( key ) ) {
				children.set( key, [] );
			}
			children.get( key ).push( project );
		} else {
			roots.push( project );
		}
	}
	const rows = [];
	const visited = new Set();
	const walk = ( project, ancestors ) => {
		const id = Number( project.id );
		if ( visited.has( id ) ) {
			return;
		}
		visited.add( id );
		rows.push( {
			project,
			ancestors,
			depth: ancestors.length,
			path: [ ...ancestors, project ]
				.map( ( item ) => item.name )
				.join( ' / ' ),
			children: children.get( id ) || [],
		} );
		for ( const child of children.get( id ) || [] ) {
			walk( child, [ ...ancestors, project ] );
		}
	};
	roots.forEach( ( project ) => walk( project, [] ) );
	// Keep malformed legacy data discoverable, without looping forever.
	sortedProjects.forEach( ( project ) => walk( project, [] ) );
	return rows;
};

export const projectParentOptions = ( projects, boardName, projectId ) =>
	projectHierarchyRows( projects ).filter(
		( row ) =>
			row.project.board_name === boardName &&
			Number( row.project.id ) !== Number( projectId ) &&
			! row.ancestors.some(
				( ancestor ) => Number( ancestor.id ) === Number( projectId )
			)
	);
