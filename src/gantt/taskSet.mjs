import { getGanttPredecessorIds, toGanttId } from './relationships.mjs';

/**
 * @template {import('../types/gantt').GanttTaskInput} T
 *
 * @param {T[]}     tasks
 *
 * @param {boolean} showCompleted
 *
 * @return {(T & {is_gantt_context?: boolean})[]} Active tasks and completed hierarchy or dependency context.
 */
export const getGanttTaskSet = ( tasks = [], showCompleted = false ) => {
	const realTasks = tasks.filter(
		( task ) => Number( task.is_recurring ) !== 1
	);
	if ( showCompleted ) {
		return realTasks;
	}

	const tasksById = new Map(
		realTasks.map( ( task ) => [ toGanttId( task.id ), task ] )
	);
	const activeTasks = realTasks.filter( ( task ) => task.status !== 'done' );
	/** @type {Set<string>} */
	const contextualIds = new Set();
	const queue = [ ...activeTasks ];
	const visited = new Set(
		activeTasks.map( ( task ) => toGanttId( task.id ) )
	);

	// An index pointer instead of shift(): shifting an array of active
	// tasks on every step makes the walk quadratic (A-26).
	let queueIndex = 0;
	while ( queueIndex < queue.length ) {
		const task = queue[ queueIndex ];
		queueIndex += 1;
		if ( ! task ) {
			break;
		}
		const relatedIds = [
			toGanttId( task.parent_task_id ),
			...getGanttPredecessorIds( task ),
		].filter( Boolean );

		for ( const id of relatedIds ) {
			const relatedTask = tasksById.get( id );
			if ( ! relatedTask ) {
				continue;
			}
			if ( relatedTask.status === 'done' ) {
				contextualIds.add( id );
			}
			if ( ! visited.has( id ) ) {
				visited.add( id );
				queue.push( relatedTask );
			}
		}
	}

	return realTasks.flatMap( ( task ) => {
		const id = toGanttId( task.id );
		if ( task.status === 'done' && ! contextualIds.has( id ) ) {
			return [];
		}
		return [
			{
				...task,
				is_gantt_context:
					task.status === 'done' && contextualIds.has( id ),
			},
		];
	} );
};
