// Prefetch loaders for task views. Chunk names must match the lazy imports
// in TaskWorkspace so a prefetch warms the chunk the view will load.
const loadTaskList = () =>
	import( /* webpackChunkName: "task-list" */ '../TaskList' );
const loadKanbanView = () =>
	import( /* webpackChunkName: "kanban-view" */ '../KanbanView' );
const loadCalendarView = () =>
	import( /* webpackChunkName: "calendar-view" */ '../CalendarView' );
const loadGanttView = () =>
	import( /* webpackChunkName: "gantt-view" */ '../GanttView' );

const VIEW_LOADERS = {
	calendar: loadCalendarView,
	gantt: loadGanttView,
	kanban: loadKanbanView,
	list: loadTaskList,
};

export const prefetchTaskView = ( view ) => {
	VIEW_LOADERS[ view ]?.().catch( () => {} );
};
