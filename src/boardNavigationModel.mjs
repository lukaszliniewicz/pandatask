import { isBoardTabAvailable } from './boardTabs.mjs';

const VALID_VIEWS = new Set( [
	'compact',
	'list',
	'kanban',
	'calendar',
	'gantt',
] );

const VALID_PROJECT_VIEWS = new Set( [
	'list',
	'flow',
	'timeline',
	'materials',
] );

// Only the task list and the project workspace read the selected project.
// Every other tab fetches its own data without it, so the selection is
// dropped when leaving for those tabs instead of following silently.
const TABS_USING_SELECTED_PROJECT = new Set( [ 'tasks', 'projects' ] );

export const tabUsesSelectedProject = ( tabId ) =>
	TABS_USING_SELECTED_PROJECT.has( tabId );

export const normalizeProjectSelection = ( value ) => {
	if ( value === 'none' ) {
		return 'none';
	}

	const rawValue = String( value ?? '' );
	if ( ! /^\d+$/.test( rawValue ) ) {
		return 'all';
	}

	const projectId = Number( rawValue );
	return Number.isSafeInteger( projectId ) && projectId > 0
		? projectId
		: 'all';
};

export const readBoardNavigationSearch = (
	search,
	isUserBoard = false,
	workLogEnabled = true
) => {
	const params = new URLSearchParams( search );
	const tab = params.get( 'pandatask_tab' );
	const view = params.get( 'pandatask_view' );
	const projectView = params.get( 'pandatask_project_view' );
	const taskValue = Number.parseInt( params.get( 'open_task' ) || '', 10 );
	const noteValue = params.get( 'open_note' ) || '';
	const selectedProjectId = normalizeProjectSelection(
		params.get( 'pandatask_project' )
	);
	const selectedTaskId =
		Number.isInteger( taskValue ) && taskValue > 0 ? taskValue : null;
	const selectedNoteId =
		/^[1-9]\d*$/.test( noteValue ) &&
		Number.isSafeInteger( Number( noteValue ) )
			? Number( noteValue )
			: null;

	// A bare project link (the shape notification and project URLs
	// carry: ?pandatask_project=31 with no tab) opens that project's
	// workspace. An explicit tab wins, so a filtered All tasks entry
	// pins pandatask_tab=tasks and stays a filtered list, and a task
	// or note deep link keeps its own landing tab.
	const isProjectDeepLink =
		typeof selectedProjectId === 'number' &&
		selectedTaskId === null &&
		selectedNoteId === null;
	const hasTab = isBoardTabAvailable( tab || '', isUserBoard, {
		workLogEnabled,
	} );
	let currentTab = 'tasks';
	if ( hasTab ) {
		currentTab = tab;
	} else if ( isProjectDeepLink ) {
		currentTab = 'projects';
	}

	return {
		// The compatibility fullscreen page redirects here (I-18): the
		// board opens in Focus mode inside its host page.
		isFocusMode: params.get( 'pandatask_focus_mode' ) === '1',
		currentTab,
		currentView: VALID_VIEWS.has( view ) ? view : 'compact',
		currentProjectView: VALID_PROJECT_VIEWS.has( projectView )
			? projectView
			: 'list',
		selectedProjectId,
		selectedTaskId,
		selectedNoteId,
	};
};

export const projectSelectionQueryValue = ( value ) => {
	const selection = normalizeProjectSelection( value );
	return selection === 'all' ? null : selection;
};

// Choosing a project from a tab that ignores the selection (Notes,
// Overview, Archive and the rest) lands on All tasks with that
// project, in the same history push, so the click is never eaten by
// the cleanup that drops the selection on those tabs. Landing on
// All tasks always pins pandatask_tab=tasks explicitly: a bare
// ?pandatask_project= URL is a project deep link to the workspace,
// so the filtered list needs its tab named to survive a reload or
// Back to this history entry (I-14).
export const navigationForProjectSelection = ( currentTab, projectId ) => {
	const selectedProjectId = projectSelectionQueryValue( projectId );
	const switchToTasks = ! tabUsesSelectedProject( currentTab );
	const landsOnTasks = switchToTasks || currentTab === 'tasks';
	return {
		currentTab: switchToTasks ? 'tasks' : currentTab,
		selectedProjectId: selectedProjectId ?? 'all',
		values: {
			pandatask_project: selectedProjectId,
			...( landsOnTasks ? { pandatask_tab: 'tasks' } : {} ),
		},
	};
};

const locationSearchAfterValues = ( search, values ) => {
	const params = new URLSearchParams( search );

	Object.entries( values ).forEach( ( [ key, value ] ) => {
		if ( value === null || value === undefined || value === '' ) {
			params.delete( key );
		} else {
			params.set( key, String( value ) );
		}
	} );

	return params.toString();
};

export const hasNavigationChange = ( search, values ) =>
	locationSearchAfterValues( search, values ) !==
	new URLSearchParams( search ).toString();
