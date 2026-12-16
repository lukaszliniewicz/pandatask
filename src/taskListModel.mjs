import {
	cleanBoardLabel,
	memberErrorMessage,
	wouldCreateTaskCycle,
} from './utils.js';
import { __ } from '@wordpress/i18n';

const normalizeId = ( value ) => Number.parseInt( value, 10 ) || 0;

const getPersonalContext = ( task, currentUserId ) => {
	const assignedIds = Array.isArray( task.assigned_user_ids )
		? task.assigned_user_ids.map( normalizeId )
		: [];
	const isAssigned = assignedIds.includes( currentUserId );
	const isCreator = normalizeId( task.creator_id ) === currentUserId;

	if ( ! isAssigned && isCreator ) {
		return {
			key: 'added-by-me',
			label: __( 'Added by me', 'pandatask' ),
			order: 1,
		};
	}

	return {
		key: `board-${ task.board_name || 'personal' }`,
		label:
			cleanBoardLabel( task.board_display_name ) ||
			__( 'My tasks', 'pandatask' ),
		order: 0,
	};
};

export const buildTaskListHierarchy = ( tasks = [] ) => {
	const taskMap = new Map();

	for ( const task of tasks ) {
		const id = normalizeId( task.id );
		if ( id ) {
			taskMap.set( id, { ...task, id, children: [] } );
		}
	}

	const roots = [];
	for ( const task of tasks ) {
		const id = normalizeId( task.id );
		const node = taskMap.get( id );
		const parentId = normalizeId( task.parent_task_id );

		if ( ! node ) {
			continue;
		}

		if ( parentId && parentId !== id && taskMap.has( parentId ) ) {
			taskMap.get( parentId ).children.push( node );
		} else {
			roots.push( node );
		}
	}

	const reachable = new Set();
	const markReachable = ( node ) => {
		if ( reachable.has( node.id ) ) {
			return;
		}
		reachable.add( node.id );
		for ( const child of node.children ) {
			markReachable( child );
		}
	};
	roots.forEach( markReachable );

	// Invalid legacy cycles should remain visible instead of disappearing.
	for ( const node of taskMap.values() ) {
		if ( ! reachable.has( node.id ) ) {
			roots.push( { ...node, children: [] } );
		}
	}

	return roots;
};

// Keeps every matching task under its ancestors when a client-side
// filter (such as waiting-on) would otherwise promote a subtask whose
// parent does not match to the top level. Ancestors kept only for
// context are marked isFilterContext so rows can mute them; matching
// tasks are returned unchanged.
export const withAncestorContext = ( tasks = [], predicate ) => {
	const byId = new Map();
	for ( const task of tasks ) {
		const id = normalizeId( task.id );
		if ( id ) {
			byId.set( id, task );
		}
	}

	const keep = new Set();
	for ( const task of tasks ) {
		if ( ! predicate( task ) ) {
			continue;
		}
		let current = task;
		const seen = new Set();
		while ( current ) {
			const id = normalizeId( current.id );
			if ( ! id || seen.has( id ) ) {
				break;
			}
			seen.add( id );
			keep.add( id );
			const parentId = normalizeId( current.parent_task_id );
			current = parentId ? byId.get( parentId ) : null;
		}
	}

	return tasks
		.filter( ( task ) => keep.has( normalizeId( task.id ) ) )
		.map( ( task ) =>
			predicate( task ) ? task : { ...task, isFilterContext: true }
		);
};

export const groupTaskRoots = (
	roots = [],
	{ isUserBoard = false, currentUserId = 0, groupByProject = true } = {}
) => {
	const contexts = new Map();

	for ( const task of roots ) {
		const context = isUserBoard
			? getPersonalContext( task, normalizeId( currentUserId ) )
			: { key: 'current-board', label: '', order: 0 };
		const projectId = normalizeId( task.project_id );
		const project = groupByProject
			? {
					key: projectId ? `project-${ projectId }` : 'project-none',
					label: task.project_name || __( 'No project', 'pandatask' ),
				}
			: { key: 'all-projects', label: '' };

		if ( ! contexts.has( context.key ) ) {
			contexts.set( context.key, { ...context, projects: new Map() } );
		}

		const contextEntry = contexts.get( context.key );
		if ( ! contextEntry.projects.has( project.key ) ) {
			contextEntry.projects.set( project.key, { ...project, tasks: [] } );
		}
		contextEntry.projects.get( project.key ).tasks.push( task );
	}

	return Array.from( contexts.values() )
		.sort( ( first, second ) => {
			if ( first.order !== second.order ) {
				return first.order - second.order;
			}
			return first.label.localeCompare( second.label );
		} )
		.map( ( context ) => ( {
			...context,
			projects: Array.from( context.projects.values() ),
		} ) );
};

export const countTaskTree = ( tasks = [] ) =>
	tasks.reduce(
		( total, task ) => total + 1 + countTaskTree( task.children || [] ),
		0
	);

export const subtaskDropError = ( tasks, activeTask, targetTaskId ) => {
	const taskId = normalizeId( activeTask?.id );
	const targetId = normalizeId( targetTaskId );

	if (
		! taskId ||
		! targetId ||
		taskId === targetId ||
		normalizeId( activeTask.parent_task_id ) === targetId
	) {
		return null;
	}

	if ( wouldCreateTaskCycle( tasks, taskId, targetId ) ) {
		return __(
			'A task cannot be made a subtask of one of its own subtasks.',
			'pandatask'
		);
	}

	return null;
};

export const subtaskDropFailureMessage = ( error ) =>
	memberErrorMessage(
		error,
		__( 'The task could not be moved. Try again.', 'pandatask' )
	);
