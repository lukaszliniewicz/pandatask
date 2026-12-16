import { ganttDayDifference } from './date.mjs';

/**
 *
 * @param {number} value
 * @param {number} minimum
 * @param {number} maximum
 */
const clamp = ( value, minimum, maximum ) =>
	Math.min( maximum, Math.max( minimum, value ) );

/**
 *
 * @param {import('../types/gantt').GanttScheduledRange & {ownStart: Date|null, ownEnd: Date|null}} row
 *
 * @param {{start: Date, end: Date}}                                                                timelineWindow
 *
 * @param {number}                                                                                  dayWidth
 */
export const getGanttBarGeometry = ( row, timelineWindow, dayWidth ) => {
	const visibleStart =
		row.effectiveStart < timelineWindow.start
			? timelineWindow.start
			: row.effectiveStart;
	const visibleEnd =
		row.effectiveEnd > timelineWindow.end
			? timelineWindow.end
			: row.effectiveEnd;
	const left =
		ganttDayDifference( timelineWindow.start, visibleStart ) * dayWidth;
	const width = Math.max(
		dayWidth,
		( ganttDayDifference( visibleStart, visibleEnd ) + 1 ) * dayWidth
	);
	const hasVisibleOwnRange = Boolean(
		row.ownStart &&
		row.ownEnd &&
		row.ownStart <= timelineWindow.end &&
		row.ownEnd >= timelineWindow.start
	);
	let visibleOwnStart = null;
	let visibleOwnEnd = null;
	if ( hasVisibleOwnRange && row.ownStart && row.ownEnd ) {
		visibleOwnStart =
			row.ownStart < timelineWindow.start
				? timelineWindow.start
				: row.ownStart;
		visibleOwnEnd =
			row.ownEnd > timelineWindow.end ? timelineWindow.end : row.ownEnd;
	}

	return {
		left,
		width,
		hasVisibleOwnRange,
		ownLeft: visibleOwnStart
			? ganttDayDifference( visibleStart, visibleOwnStart ) * dayWidth
			: 0,
		ownWidth:
			visibleOwnStart && visibleOwnEnd
				? Math.max(
						dayWidth,
						( ganttDayDifference( visibleOwnStart, visibleOwnEnd ) +
							1 ) *
							dayWidth
					)
				: 0,
	};
};

/**
 *
 * @param {{
 * edge: import('../types/gantt').GanttDependencyEdge,
 * rowIndexes: ReadonlyMap<string, number>,
 * rowsById: ReadonlyMap<string, import('../types/gantt').GanttSchedule>,
 * timelineStart: Date,
 * timelineWidth: number,
 * dayWidth: number,
 * rowHeight: number
 * }} options
 *
 * @return {string} SVG connector path, or an empty string for missing endpoints.
 */
export const getGanttDependencyPath = ( {
	edge,
	rowIndexes,
	rowsById,
	timelineStart,
	timelineWidth,
	dayWidth,
	rowHeight,
} ) => {
	const from = rowsById.get( edge.from );
	const to = rowsById.get( edge.to );
	const fromIndex = rowIndexes.get( edge.from );
	const toIndex = rowIndexes.get( edge.to );
	if (
		! from?.effectiveEnd ||
		! to?.effectiveStart ||
		fromIndex === undefined ||
		toIndex === undefined
	) {
		return '';
	}

	const rawFromX =
		( ganttDayDifference( timelineStart, from.effectiveEnd ) + 1 ) *
		dayWidth;
	const rawToX =
		ganttDayDifference( timelineStart, to.effectiveStart ) * dayWidth;
	const fromX = clamp( rawFromX, 0, timelineWidth );
	const toX = clamp( rawToX, 0, timelineWidth );
	const fromY = fromIndex * rowHeight + rowHeight / 2;
	const toY = toIndex * rowHeight + rowHeight / 2;
	const bendX =
		toX > fromX + 18
			? fromX + ( toX - fromX ) / 2
			: Math.max( fromX, toX ) + 18;
	return `M ${ fromX } ${ fromY } H ${ bendX } V ${ toY } H ${ toX }`;
};
