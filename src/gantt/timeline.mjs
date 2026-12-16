import {
	addGanttDays,
	hasGanttSchedule,
	ganttDayDifference,
	MAX_GANTT_TIMELINE_DAYS,
} from './date.mjs';

/**
 * @template {import('../types/gantt').GanttSchedule} T
 *
 * @param {T[]}  rows
 *
 * @param {Date} targetDate
 *
 * @return {Date} Target date or a nearby dense cluster of scheduled tasks.
 */
export const pickGanttFocusDate = ( rows, targetDate ) => {
	const scheduledRows = rows.filter( hasGanttSchedule );
	if ( ! scheduledRows.length ) {
		return targetDate;
	}

	if (
		scheduledRows.some(
			( row ) =>
				row.effectiveStart <= targetDate &&
				row.effectiveEnd >= targetDate
		)
	) {
		return targetDate;
	}

	const candidates = scheduledRows.map( ( row ) =>
		row.effectiveEnd < targetDate ? row.effectiveEnd : row.effectiveStart
	);
	const nearbyCandidates = candidates.filter(
		( date ) => Math.abs( ganttDayDifference( targetDate, date ) ) <= 366
	);
	const focusCandidates = nearbyCandidates.length
		? nearbyCandidates
		: candidates;

	// Counting the rows inside each candidate window by scanning every
	// row again makes this quadratic (A-26). With the starts and ends
	// sorted once, a window count is two binary searches: rows starting
	// by the window end, minus rows already ended before its start.
	// Sorting is the only super-linear step.
	const starts = scheduledRows.map( ( row ) => row.effectiveStart.getTime() );
	starts.sort( ( first, second ) => first - second );
	const ends = scheduledRows.map( ( row ) => row.effectiveEnd.getTime() );
	ends.sort( ( first, second ) => first - second );
	/**
	 * @param {number[]} sortedTimes
	 *
	 * @param {number}   time
	 *
	 * @param {boolean}  isUpperBound
	 *
	 * @return {number} How many timestamps the bound includes.
	 */
	const countBy = ( sortedTimes, time, isUpperBound ) => {
		let low = 0;
		let high = sortedTimes.length;
		while ( low < high ) {
			const middle = Math.floor( ( low + high ) / 2 );
			const middleTime = sortedTimes[ middle ] ?? 0;
			if (
				middleTime < time ||
				( isUpperBound && middleTime === time )
			) {
				low = middle + 1;
			} else {
				high = middle;
			}
		}
		return low;
	};

	let bestDate = targetDate;
	let bestDensity = -1;
	let bestDistance = Number.POSITIVE_INFINITY;

	for ( const candidate of focusCandidates ) {
		const windowStart = addGanttDays( candidate, -21 ).getTime();
		const windowEnd = addGanttDays( candidate, 21 ).getTime();
		const density =
			countBy( starts, windowEnd, true ) -
			countBy( ends, windowStart, false );
		const distance = Math.abs(
			ganttDayDifference( targetDate, candidate )
		);

		if (
			density > bestDensity ||
			( density === bestDensity && distance < bestDistance )
		) {
			bestDate = candidate;
			bestDensity = density;
			bestDistance = distance;
		}
	}

	return bestDate;
};

/**
 * @template {import('../types/gantt').GanttSchedule} T
 *
 * @param {T[]}    rows
 *
 * @param {Date}   targetDate
 *
 * @param {number} padding
 *
 * @param {number} maximumDays
 *
 * @return {import('../types/gantt').GanttTimelineWindow<T>} Bounded timeline and intersecting scheduled rows.
 */
export const buildGanttTimelineWindow = (
	rows,
	targetDate,
	padding = 0,
	maximumDays = MAX_GANTT_TIMELINE_DAYS
) => {
	const scheduledRows = rows.filter( hasGanttSchedule );
	const safeMaximumDays = Math.max( 31, Math.floor( maximumDays ) );
	const focusDate = pickGanttFocusDate( scheduledRows, targetDate );
	let earliest = targetDate;
	let latest = targetDate;
	for ( const row of scheduledRows ) {
		if ( row.effectiveStart < earliest ) {
			earliest = row.effectiveStart;
		}
		if ( row.effectiveEnd > latest ) {
			latest = row.effectiveEnd;
		}
	}
	const naturalStart = addGanttDays( earliest || targetDate, -padding );
	const naturalEnd = addGanttDays( latest || targetDate, padding );
	const naturalDayCount = ganttDayDifference( naturalStart, naturalEnd ) + 1;
	let start = naturalStart;
	let end = naturalEnd;
	let wasBounded = false;

	if ( naturalDayCount > safeMaximumDays ) {
		wasBounded = true;
		const daysBeforeFocus = Math.floor( ( safeMaximumDays - 1 ) / 2 );
		start = addGanttDays( focusDate, -daysBeforeFocus );
		end = addGanttDays( start, safeMaximumDays - 1 );
	}

	const visibleRows = scheduledRows.filter(
		( row ) => row.effectiveStart <= end && row.effectiveEnd >= start
	);

	return {
		start,
		end,
		focusDate,
		dayCount: ganttDayDifference( start, end ) + 1,
		visibleRows,
		excludedRowCount: scheduledRows.length - visibleRows.length,
		wasBounded,
		todayIsVisible: targetDate >= start && targetDate <= end,
	};
};
