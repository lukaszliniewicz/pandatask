// Prefetch loaders for board tabs. Chunk names must match the lazy imports
// in BoardContent so a prefetch warms the chunk the tab will load.
const loadArchiveView = () =>
	import( /* webpackChunkName: "archive-view" */ '../ArchiveView' );
const loadOverviewView = () =>
	import( /* webpackChunkName: "overview-view" */ '../OverviewView' );
const loadProjectsView = () => import( '../ProjectsView' );
const loadNotesView = () =>
	import( /* webpackChunkName: "notes-view" */ '../notes/NoteCollection' );
const loadInboxView = () =>
	import( /* webpackChunkName: "inbox-view" */ '../InboxView' );
const loadWorkLogView = () =>
	import( /* webpackChunkName: "work-log-view" */ '../WorkLogView' );
const loadReportView = () =>
	import( /* webpackChunkName: "report-view" */ '../ReportView' );

const TAB_LOADERS = {
	archive: loadArchiveView,
	inbox: loadInboxView,
	notes: loadNotesView,
	overview: loadOverviewView,
	projects: loadProjectsView,
	report: loadReportView,
	work: loadWorkLogView,
};

export const prefetchBoardTab = ( tab ) => {
	TAB_LOADERS[ tab ]?.().catch( () => {} );
};
