// The task report response caps each list (500 rows) and sends the true counts
// in `totals`. Headings count from `totals`, never from the list length.

const LIST_KEYS = [ 'tasks_added', 'tasks_completed', 'missed_deadlines' ];

export const reportSectionCount = ( report, key ) => {
	const list = Array.isArray( report?.[ key ] ) ? report[ key ] : [];
	const total = Number( report?.totals?.[ key ] );
	return Number.isFinite( total ) && total >= list.length
		? total
		: list.length;
};

export const reportSectionTruncation = ( report, key ) => {
	const shown = Array.isArray( report?.[ key ] ) ? report[ key ].length : 0;
	const total = reportSectionCount( report, key );
	return total > shown ? { shown, total } : null;
};

export const reportCounts = ( report ) =>
	Object.fromEntries(
		LIST_KEYS.map( ( key ) => [ key, reportSectionCount( report, key ) ] )
	);
