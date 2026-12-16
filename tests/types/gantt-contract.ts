import {
	buildGanttModel,
	buildGanttTimelineWindow,
	getGanttTaskSet,
} from '../../src/ganttModel.mjs';
import { getGanttBarGeometry } from '../../src/gantt/geometry.mjs';
import type { GanttRow, GanttTaskInput } from '../../src/types/gantt';

const tasks = [
	{
		id: 1,
		name: 'Typed task',
		board_name: 'board',
		start_date: '2026-10-05',
	},
];
const model = buildGanttModel( tasks );
const row = model.scheduledRows[ 0 ];
if ( row ) {
	const board: string = row.task.board_name;
	const start: Date = row.effectiveStart;
	getGanttBarGeometry( row, { start, end: start }, board.length );
}
const contextualTasks = getGanttTaskSet( tasks );
const board: string | undefined = contextualTasks[ 0 ]?.board_name;
void board;
const window = buildGanttTimelineWindow( model.rows, new Date() );
const visibleDate: Date | undefined = window.visibleRows[ 0 ]?.effectiveEnd;
void visibleDate;

// @ts-expect-error Task identifiers cannot be arbitrary records.
buildGanttModel( [ { id: { value: 1 } } ] );
// @ts-expect-error Hydrated predecessor identifiers retain the task identifier contract.
getGanttTaskSet( [ { id: 1, predecessors: [ { id: false } ] } ] );

const unscheduled: GanttRow< GanttTaskInput > = {
	id: '1',
	task: { id: 1 },
	children: [],
	parent: null,
	depth: 0,
	ownStart: null,
	ownEnd: null,
	effectiveStart: null,
	effectiveEnd: null,
	scheduleKind: 'unscheduled',
	warnings: [],
};
// @ts-expect-error Bar geometry requires a row with both effective dates.
getGanttBarGeometry( unscheduled, { start: new Date(), end: new Date() }, 10 );
// @ts-expect-error Timeline arithmetic requires dates rather than wire-format strings.
buildGanttTimelineWindow( [], '2026-10-05' );
