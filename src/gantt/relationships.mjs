/**
 * @param {unknown} value
 * @return {string} Normalized identifier, or an empty string for missing values.
 */
export const toGanttId = ( value ) => {
	if ( value === null || value === undefined || value === '' ) {
		return '';
	}
	return String( value );
};

/**
 * @param {import("../types/gantt").GanttTaskInput} task
 * @return {string[]} Deduplicated normalized predecessor identifiers.
 */
export const getGanttPredecessorIds = ( task ) => {
	const explicitIds = Array.isArray( task.predecessor_ids )
		? task.predecessor_ids
		: [];
	const hydratedIds = Array.isArray( task.predecessors )
		? task.predecessors.map( ( predecessor ) => predecessor.id )
		: [];
	/** @type {Set<string>} */
	const ids = new Set();

	for ( const value of [ ...explicitIds, ...hydratedIds ] ) {
		const id = toGanttId( value );
		if ( id ) {
			ids.add( id );
		}
	}
	return Array.from( ids );
};
