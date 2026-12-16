import { __ } from '@wordpress/i18n';
import {
	hasGanttSchedule,
	maxGanttDate,
	minGanttDate,
	parseGanttDate,
} from './date.mjs';
import { getGanttPredecessorIds, toGanttId } from './relationships.mjs';

/**
 *
 * @param {import('../types/gantt').GanttRow} first
 *
 * @param {import('../types/gantt').GanttRow} second
 *
 * @param {Map<string, number|null>}          sortTimes
 *
 * @return {number} Ordering by declared date, then task name.
 */
const compareNodes = ( first, second, sortTimes ) => {
	const firstTime = sortTimes.get( first.id ) ?? null;
	const secondTime = sortTimes.get( second.id ) ?? null;

	if (
		firstTime !== null &&
		secondTime !== null &&
		firstTime !== secondTime
	) {
		return firstTime - secondTime;
	}
	if ( firstTime !== null && secondTime === null ) {
		return -1;
	}
	if ( firstTime === null && secondTime !== null ) {
		return 1;
	}
	return String( first.task.name || '' ).localeCompare(
		String( second.task.name || '' )
	);
};

/**
 * @template {import('../types/gantt').GanttTaskInput} T
 *
 * @param {T[]} tasks
 *
 * @return {Map<string, import('../types/gantt').GanttRow<T>>} Unique task nodes indexed by normalized identifier.
 */
const createNodes = ( tasks ) => {
	/** @type {Map<string, import("../types/gantt").GanttRow<T>>} */
	const nodes = new Map();
	for ( const task of tasks ) {
		const id = toGanttId( task.id );
		if ( ! id || nodes.has( id ) ) {
			continue;
		}
		nodes.set( id, {
			id,
			task,
			children: [],
			parent: null,
			depth: 0,
			ownStart: null,
			ownEnd: null,
			effectiveStart: null,
			effectiveEnd: null,
			scheduleKind: 'unscheduled',
			warnings: [],
		} );
	}
	return nodes;
};

/**
 * @template {import('../types/gantt').GanttTaskInput} T
 *
 * @param {Map<string, import('../types/gantt').GanttRow<T>>} nodes
 *
 * @return {import('../types/gantt').GanttRow<T>[]} Sorted roots with parent and child links attached.
 */
const connectHierarchy = ( nodes ) => {
	/** @type {import("../types/gantt").GanttRow<T>[]} */
	const roots = [];
	nodes.forEach( ( node ) => {
		const parentId = toGanttId( node.task.parent_task_id );
		const parent =
			parentId && parentId !== node.id ? nodes.get( parentId ) : null;
		if ( parent ) {
			node.parent = parent;
			parent.children.push( node );
		} else {
			roots.push( node );
		}
	} );
	// Parse each declared date once for the sorts below instead of on
	// every comparison (A-26).
	/** @type {Map<string, number|null>} */
	const sortTimes = new Map();
	nodes.forEach( ( node ) => {
		const declared =
			parseGanttDate( node.task.start_date ) ||
			parseGanttDate( node.task.deadline );
		sortTimes.set( node.id, declared ? declared.getTime() : null );
	} );
	/**
	 * @param {import('../types/gantt').GanttRow} first
	 *
	 * @param {import('../types/gantt').GanttRow} second
	 *
	 * @return {number} Ordering by declared date, then task name.
	 */
	const byDeclaredDate = ( first, second ) =>
		compareNodes( first, second, sortTimes );
	roots.sort( byDeclaredDate );
	nodes.forEach( ( node ) => node.children.sort( byDeclaredDate ) );
	return roots;
};

/**
 * @template {import('../types/gantt').GanttTaskInput} T
 *
 * @param {Map<string, import('../types/gantt').GanttRow<T>>} nodes
 *
 * @param {import('../types/gantt').GanttRow<T>[]}            roots
 */
const computeSchedules = ( nodes, roots ) => {
	const computed = new Set();
	const computing = new Set();

	/**
	 * @param {import('../types/gantt').GanttRow<T>} node
	 * @return {import('../types/gantt').GanttRow<T>} Node with its own and rolled-up dates computed.
	 */
	const computeSchedule = ( node ) => {
		if ( computed.has( node.id ) ) {
			return node;
		}
		if ( computing.has( node.id ) ) {
			node.warnings.push( {
				code: 'hierarchy-cycle',
				label: __( 'This hierarchy contains a cycle.', 'pandatask' ),
			} );
			return node;
		}

		computing.add( node.id );
		const declaredStart = parseGanttDate( node.task.start_date );
		const declaredEnd = parseGanttDate( node.task.deadline );
		let ownStart = declaredStart || declaredEnd;
		let ownEnd = declaredEnd || declaredStart;

		if ( ownStart && ownEnd && ownEnd < ownStart ) {
			node.warnings.push( {
				code: 'invalid-range',
				label: __(
					'The deadline is earlier than the start date.',
					'pandatask'
				),
			} );
			[ ownStart, ownEnd ] = [ ownEnd, ownStart ];
		}

		node.ownStart = ownStart;
		node.ownEnd = ownEnd;
		node.children.forEach( computeSchedule );
		const scheduledChildren = node.children.filter( hasGanttSchedule );
		const childStart = minGanttDate(
			scheduledChildren.map( ( child ) => child.effectiveStart )
		);
		const childEnd = maxGanttDate(
			scheduledChildren.map( ( child ) => child.effectiveEnd )
		);
		node.effectiveStart = minGanttDate( [ ownStart, childStart ] );
		node.effectiveEnd = maxGanttDate( [ ownEnd, childEnd ] );

		if ( ! node.effectiveStart || ! node.effectiveEnd ) {
			node.scheduleKind = 'unscheduled';
		} else if ( scheduledChildren.length ) {
			node.scheduleKind = ownStart ? 'parent-summary' : 'rollup-only';
		} else if ( declaredStart && declaredEnd ) {
			node.scheduleKind = 'fixed';
		} else if ( declaredEnd ) {
			node.scheduleKind = 'deadline-only';
		} else {
			node.scheduleKind = 'start-only';
		}

		if (
			scheduledChildren.length &&
			childStart &&
			childEnd &&
			ownStart &&
			ownEnd &&
			( childStart < ownStart || childEnd > ownEnd )
		) {
			node.warnings.push( {
				code: 'child-outside-parent',
				label: __(
					'A subtask falls outside the task’s own schedule.',
					'pandatask'
				),
			} );
		}

		computing.delete( node.id );
		computed.add( node.id );
		return node;
	};

	roots.forEach( computeSchedule );
	nodes.forEach( computeSchedule );
};

/**
 * @template {import('../types/gantt').GanttTaskInput} T
 *
 * @param {Map<string, import('../types/gantt').GanttRow<T>>} nodes
 *
 * @param {import('../types/gantt').GanttRow<T>[]}            roots
 *
 * @return {import('../types/gantt').GanttRow<T>[]} Hierarchy rows with depth values, visiting each node once.
 */
const flattenHierarchy = ( nodes, roots ) => {
	/** @type {import("../types/gantt").GanttRow<T>[]} */
	const rows = [];
	const flattened = new Set();
	/**
	 *
	 * @param {import("../types/gantt").GanttRow<T>} node
	 * @param {number}                               depth
	 */
	const flatten = ( node, depth = 0 ) => {
		if ( flattened.has( node.id ) ) {
			return;
		}
		flattened.add( node.id );
		node.depth = depth;
		rows.push( node );
		node.children.forEach( ( child ) => flatten( child, depth + 1 ) );
	};
	roots.forEach( ( node ) => flatten( node ) );
	nodes.forEach( ( node ) => flatten( node ) );
	return rows;
};

/**
 * @template {import('../types/gantt').GanttTaskInput} T
 *
 * @param {Map<string, import('../types/gantt').GanttRow<T>>} nodes
 *
 * @param {import('../types/gantt').GanttRow<T>[]}            rows
 *
 * @return {import('../types/gantt').GanttDependencyEdge[]} Explicit dependencies and schedule conflict flags.
 */
const buildDependencyEdges = ( nodes, rows ) => {
	/** @type {import("../types/gantt").GanttDependencyEdge[]} */
	const edges = [];
	const overlapWarnedIds = new Set();
	rows.forEach( ( node ) => {
		getGanttPredecessorIds( node.task ).forEach( ( predecessorId ) => {
			const predecessor = nodes.get( predecessorId );
			if ( ! predecessor ) {
				return;
			}
			const hasConflict = Boolean(
				predecessor.effectiveEnd &&
				node.effectiveStart &&
				node.effectiveStart < predecessor.effectiveEnd
			);
			edges.push( {
				id: `${ predecessor.id }-${ node.id }`,
				from: predecessor.id,
				to: node.id,
				hasConflict,
			} );
			if ( hasConflict && ! overlapWarnedIds.has( node.id ) ) {
				overlapWarnedIds.add( node.id );
				node.warnings.push( {
					code: 'dependency-overlap',
					label: __(
						'This task starts before the task it waits on finishes.',
						'pandatask'
					),
				} );
			}
		} );
	} );
	return edges;
};

/**
 * @template {import('../types/gantt').GanttTaskInput} T
 *
 * @param {T[]} tasks
 *
 * @return {import('../types/gantt').GanttModel<T>} Hierarchy, schedule bounds, warnings and explicit dependencies.
 */
export const buildGanttModel = ( tasks = [] ) => {
	const nodes = createNodes( tasks );
	const roots = connectHierarchy( nodes );
	computeSchedules( nodes, roots );
	const rows = flattenHierarchy( nodes, roots );
	const edges = buildDependencyEdges( nodes, rows );
	const scheduledRows = rows.filter( hasGanttSchedule );
	const unscheduledRows = rows.filter(
		( row ) => ! row.effectiveStart || ! row.effectiveEnd
	);

	return {
		rows,
		scheduledRows,
		unscheduledRows,
		edges,
		rangeStart: minGanttDate(
			scheduledRows.map( ( row ) => row.effectiveStart )
		),
		rangeEnd: maxGanttDate(
			scheduledRows.map( ( row ) => row.effectiveEnd )
		),
	};
};
