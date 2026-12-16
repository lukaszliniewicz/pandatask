import { useCallback, useEffect, useState } from 'react';
import { isBoardTabAvailable } from '../boardTabs.mjs';
import {
	hasNavigationChange,
	navigationForProjectSelection,
	readBoardNavigationSearch,
	tabUsesSelectedProject,
} from '../boardNavigationModel.mjs';

const readLocation = ( isUserBoard = false, workLogEnabled = true ) => {
	return readBoardNavigationSearch(
		window.location.search,
		isUserBoard,
		workLogEnabled
	);
};

const writeLocation = ( values, mode, state = {} ) => {
	if (
		mode === 'push' &&
		! hasNavigationChange( window.location.search, values )
	) {
		return;
	}

	const url = new URL( window.location.href );

	Object.entries( values ).forEach( ( [ key, value ] ) => {
		if ( value === null || value === undefined || value === '' ) {
			url.searchParams.delete( key );
		} else {
			url.searchParams.set( key, String( value ) );
		}
	} );

	window.history[ `${ mode }State` ](
		{ ...( window.history.state || {} ), ...state },
		document.title,
		`${ url.pathname }${ url.search }${ url.hash }`
	);
};

export const useBoardNavigation = (
	isUserBoard = false,
	workLogEnabled = true
) => {
	const [ navigation, setNavigation ] = useState( () =>
		readLocation( isUserBoard, workLogEnabled )
	);

	useEffect( () => {
		const handlePopState = () =>
			setNavigation( readLocation( isUserBoard, workLogEnabled ) );
		window.addEventListener( 'popstate', handlePopState );
		return () => window.removeEventListener( 'popstate', handlePopState );
	}, [ isUserBoard, workLogEnabled ] );

	useEffect( () => {
		if (
			isBoardTabAvailable( navigation.currentTab, isUserBoard, {
				workLogEnabled,
			} )
		) {
			return;
		}
		setNavigation( ( current ) => ( { ...current, currentTab: 'tasks' } ) );
		writeLocation( { pandatask_tab: null }, 'replace' );
	}, [ isUserBoard, navigation.currentTab, workLogEnabled ] );

	// A selected project filters the task list and opens the project
	// workspace; no other tab reads it. Drop it (state and URL) whenever
	// the current tab is one of those, including on a deep link or Back,
	// so the sidebar highlight never implies a filter that is not applied.
	useEffect( () => {
		if (
			tabUsesSelectedProject( navigation.currentTab ) ||
			navigation.selectedProjectId === 'all'
		) {
			return;
		}
		setNavigation( ( current ) => ( {
			...current,
			selectedProjectId: 'all',
		} ) );
		writeLocation( { pandatask_project: null }, 'replace' );
	}, [ navigation.currentTab, navigation.selectedProjectId ] );

	// A project deep link lands on the Projects tab without naming it
	// in the URL. Name it with a replace, so a reload or Back to this
	// entry stays on the workspace instead of falling back to the
	// bare-project reading again.
	useEffect( () => {
		if ( navigation.currentTab !== 'projects' ) {
			return;
		}
		const params = new URLSearchParams( window.location.search );
		if ( params.get( 'pandatask_tab' ) === 'projects' ) {
			return;
		}
		writeLocation( { pandatask_tab: 'projects' }, 'replace' );
	}, [ navigation.currentTab ] );

	const setCurrentTab = useCallback(
		( currentTab ) => {
			if (
				! isBoardTabAvailable( currentTab, isUserBoard, {
					workLogEnabled,
				} )
			) {
				return;
			}
			const usesProject = tabUsesSelectedProject( currentTab );
			setNavigation( ( current ) => ( {
				...current,
				currentTab,
				...( usesProject ? {} : { selectedProjectId: 'all' } ),
			} ) );
			// All tasks is the default tab and normally carries no
			// parameter, but with a project selected the tab must be
			// named: a bare project parameter is a deep link to the
			// workspace (I-14).
			let tabValue = currentTab;
			if (
				currentTab === 'tasks' &&
				navigation.selectedProjectId === 'all'
			) {
				tabValue = null;
			}
			writeLocation(
				{
					pandatask_tab: tabValue,
					...( usesProject ? {} : { pandatask_project: null } ),
				},
				'push'
			);
		},
		[ isUserBoard, navigation.selectedProjectId, workLogEnabled ]
	);

	const setCurrentView = useCallback( ( currentView ) => {
		if (
			! [ 'compact', 'list', 'kanban', 'calendar', 'gantt' ].includes(
				currentView
			)
		) {
			return;
		}
		setNavigation( ( current ) => ( { ...current, currentView } ) );
		writeLocation(
			{ pandatask_view: currentView === 'compact' ? null : currentView },
			'push'
		);
	}, [] );

	const setCurrentProjectView = useCallback( ( currentProjectView ) => {
		if (
			! [ 'list', 'flow', 'timeline', 'materials' ].includes(
				currentProjectView
			)
		) {
			return;
		}
		setNavigation( ( current ) => ( { ...current, currentProjectView } ) );
		writeLocation(
			{
				pandatask_project_view:
					currentProjectView === 'list' ? null : currentProjectView,
			},
			'push'
		);
	}, [] );

	const setSelectedProject = useCallback(
		( projectId ) => {
			const next = navigationForProjectSelection(
				navigation.currentTab,
				projectId
			);
			setNavigation( ( current ) => ( {
				...current,
				currentTab: next.currentTab,
				selectedProjectId: next.selectedProjectId,
			} ) );
			writeLocation( next.values, 'push' );
		},
		[ navigation.currentTab ]
	);

	const openTask = useCallback( ( taskId, { replace = false } = {} ) => {
		const normalizedTaskId = Number.parseInt( taskId, 10 );
		if ( ! Number.isInteger( normalizedTaskId ) || normalizedTaskId <= 0 ) {
			return;
		}
		setNavigation( ( current ) => ( {
			...current,
			selectedTaskId: normalizedTaskId,
		} ) );
		writeLocation(
			{ open_task: normalizedTaskId },
			replace ? 'replace' : 'push',
			{ pandataskModalEntry: ! replace }
		);
	}, [] );

	const closeTask = useCallback( ( { replace = false } = {} ) => {
		setNavigation( ( current ) => ( {
			...current,
			selectedTaskId: null,
		} ) );

		if ( ! replace && window.history.state?.pandataskModalEntry ) {
			window.history.back();
			return;
		}

		writeLocation( { open_task: null }, 'replace', {
			pandataskModalEntry: false,
		} );
	}, [] );

	return {
		...navigation,
		isDetailModalOpen: navigation.selectedTaskId !== null,
		setCurrentTab,
		setCurrentView,
		setCurrentProjectView,
		setSelectedProject,
		openTask,
		closeTask,
		closeNote: () => {
			setNavigation( ( current ) => ( {
				...current,
				selectedNoteId: null,
			} ) );
			writeLocation( { open_note: null }, 'replace' );
		},
	};
};
