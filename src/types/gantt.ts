/** Minimal task fields consumed by the schedule model; richer task records are preserved. */
export interface GanttTaskInput {
	id?: number | string | null;
	name?: string | null;
	parent_task_id?: number | string | null;
	predecessor_ids?: ( number | string | null | undefined )[] | null;
	predecessors?: { id?: number | string | null }[] | null;
	start_date?: string | Date | null;
	deadline?: string | Date | null;
	status?: string;
	is_recurring?: number | string | boolean | null;
	is_gantt_context?: boolean;
}

export interface GanttSchedule {
	effectiveStart: Date | null;
	effectiveEnd: Date | null;
}

export interface GanttScheduledRange {
	effectiveStart: Date;
	effectiveEnd: Date;
}

export interface GanttRow<
	T extends GanttTaskInput = GanttTaskInput,
> extends GanttSchedule {
	id: string;
	task: T;
	children: GanttRow< T >[];
	parent: GanttRow< T > | null;
	depth: number;
	ownStart: Date | null;
	ownEnd: Date | null;
	scheduleKind:
		| 'unscheduled'
		| 'parent-summary'
		| 'rollup-only'
		| 'fixed'
		| 'deadline-only'
		| 'start-only';
	warnings: {
		code:
			| 'hierarchy-cycle'
			| 'invalid-range'
			| 'child-outside-parent'
			| 'dependency-overlap';
		label: string;
	}[];
}

export interface GanttDependencyEdge {
	id: string;
	from: string;
	to: string;
	hasConflict: boolean;
}

export interface GanttModel< T extends GanttTaskInput > {
	rows: GanttRow< T >[];
	scheduledRows: ( GanttRow< T > & GanttScheduledRange )[];
	unscheduledRows: GanttRow< T >[];
	edges: GanttDependencyEdge[];
	rangeStart: Date | null;
	rangeEnd: Date | null;
}

export interface GanttTimelineWindow< T extends GanttSchedule > {
	start: Date;
	end: Date;
	focusDate: Date;
	dayCount: number;
	visibleRows: ( T & GanttScheduledRange )[];
	excludedRowCount: number;
	wasBounded: boolean;
	todayIsVisible: boolean;
}
