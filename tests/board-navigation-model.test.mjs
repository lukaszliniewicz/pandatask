import assert from 'node:assert/strict';
import test from 'node:test';
import {
	hasNavigationChange,
	navigationForProjectSelection,
	normalizeProjectSelection,
	projectSelectionQueryValue,
	readBoardNavigationSearch,
	tabUsesSelectedProject,
} from '../src/boardNavigationModel.mjs';

test( 'reads canonical task and project deep links', () => {
	assert.deepEqual(
		readBoardNavigationSearch(
			'?pandatask_project=12&open_task=484&pandatask_view=gantt'
		),
		{
			isFocusMode: false,
			currentTab: 'tasks',
			currentView: 'gantt',
			currentProjectView: 'list',
			selectedProjectId: 12,
			selectedTaskId: 484,
			selectedNoteId: null,
		}
	);
} );

test( 'a bare project deep link opens the workspace, explicit and task links keep their tab', () => {
	// The shape notification and project URLs carry (I-14).
	assert.equal(
		readBoardNavigationSearch( '?pandatask_project=31' ).currentTab,
		'projects',
		'A bare project link opens the project workspace, not a filtered task list.'
	);
	assert.equal(
		readBoardNavigationSearch( '?pandatask_project=31&pandatask_view=gantt' )
			.currentTab,
		'projects'
	);
	assert.equal(
		readBoardNavigationSearch( '?pandatask_project=31&pandatask_tab=tasks' )
			.currentTab,
		'tasks',
		'An explicit All tasks tab keeps the filtered list.'
	);
	assert.equal(
		readBoardNavigationSearch( '?pandatask_project=31&pandatask_tab=notes' )
			.currentTab,
		'notes'
	);
	assert.equal(
		readBoardNavigationSearch( '?pandatask_project=31&open_note=9' )
			.currentTab,
		'tasks',
		'A note deep link is not redirected to the workspace.'
	);
	assert.equal(
		readBoardNavigationSearch( '?pandatask_project=none' ).currentTab,
		'tasks',
		'The no-project selection is not a workspace deep link.'
	);
	assert.equal(
		readBoardNavigationSearch( '?pandatask_project=all' ).currentTab,
		'tasks'
	);
	assert.equal(
		readBoardNavigationSearch( '?pandatask_project=31&pandatask_tab=bogus' )
			.currentTab,
		'projects',
		'An unknown tab falls back to the workspace for a project link.'
	);
} );

test( 'reads the Focus mode deep link only as pandatask_focus_mode=1', () => {
	assert.equal(
		readBoardNavigationSearch( '?pandatask_focus_mode=1' ).isFocusMode,
		true
	);
	assert.equal( readBoardNavigationSearch( '' ).isFocusMode, false );
	assert.equal(
		readBoardNavigationSearch( '?pandatask_focus_mode=0' ).isFocusMode,
		false
	);
	assert.equal(
		readBoardNavigationSearch( '?pandatask_focus_mode=yes' ).isFocusMode,
		false
	);
	assert.equal(
		readBoardNavigationSearch( '?pandatask_focus=1' ).isFocusMode,
		false
	);
} );

test( 'reads and normalizes the dedicated project workspace view', () => {
	assert.equal(
		readBoardNavigationSearch( '?pandatask_project_view=flow' )
			.currentProjectView,
		'flow'
	);
	assert.equal(
		readBoardNavigationSearch( '?pandatask_project_view=wall-of-yarn' )
			.currentProjectView,
		'list'
	);
} );

test( 'normalizes invalid and special project selections safely', () => {
	assert.equal( normalizeProjectSelection( 'none' ), 'none' );
	assert.equal( normalizeProjectSelection( '0' ), 'all' );
	assert.equal( normalizeProjectSelection( 'project-12' ), 'all' );
	assert.equal( normalizeProjectSelection( '12-project' ), 'all' );
	assert.equal( normalizeProjectSelection( '9007199254740992' ), 'all' );
	assert.equal( projectSelectionQueryValue( 'all' ), null );
	assert.equal( projectSelectionQueryValue( 'none' ), 'none' );
	assert.equal( projectSelectionQueryValue( 12 ), 12 );
} );

test( 'only All tasks and Projects honour a selected project', () => {
	assert.equal( tabUsesSelectedProject( 'tasks' ), true );
	assert.equal( tabUsesSelectedProject( 'projects' ), true );
	for ( const tab of [ 'notes', 'overview', 'archive', 'inbox', 'work', 'report' ] ) {
		assert.equal( tabUsesSelectedProject( tab ), false, `${ tab } must not carry a selected project.` );
	}
	assert.equal( tabUsesSelectedProject( '' ), false );
	assert.equal( tabUsesSelectedProject( undefined ), false );
} );

test( 'choosing a project on a tab that ignores it lands on All tasks in one push', () => {
	assert.deepEqual( navigationForProjectSelection( 'notes', 12 ), {
		currentTab: 'tasks',
		selectedProjectId: 12,
		values: { pandatask_project: 12, pandatask_tab: 'tasks' },
	} );
	assert.equal(
		hasNavigationChange( '?pandatask_tab=notes', navigationForProjectSelection( 'notes', 12 ).values ),
		true,
		'The Notes URL changes in the same push that selects the project.'
	);
	assert.deepEqual( navigationForProjectSelection( 'archive', 'none' ), {
		currentTab: 'tasks',
		selectedProjectId: 'none',
		values: { pandatask_project: 'none', pandatask_tab: 'tasks' },
	} );
	assert.deepEqual( navigationForProjectSelection( 'notes', 'all' ), {
		currentTab: 'tasks',
		selectedProjectId: 'all',
		values: { pandatask_project: null, pandatask_tab: 'tasks' },
	} );
} );

test( 'choosing a project on a tab that uses it stays on that tab', () => {
	assert.deepEqual( navigationForProjectSelection( 'tasks', 12 ), {
		currentTab: 'tasks',
		selectedProjectId: 12,
		// The tab is named so a reload or Back to this entry stays on
		// the filtered list instead of reading as a workspace deep link.
		values: { pandatask_project: 12, pandatask_tab: 'tasks' },
	} );
	assert.deepEqual( navigationForProjectSelection( 'projects', 'none' ), {
		currentTab: 'projects',
		selectedProjectId: 'none',
		values: { pandatask_project: 'none' },
	} );
} );

test( 'history is only pushed when the location actually changes', () => {
	assert.equal(
		hasNavigationChange( '?pandatask_view=list', {
			pandatask_view: 'list',
		} ),
		false
	);
	assert.equal(
		hasNavigationChange( '?pandatask_view=list', {
			pandatask_view: 'kanban',
		} ),
		true
	);
	assert.equal(
		hasNavigationChange( '?pandatask_tab=notes', {
			pandatask_project: null,
		} ),
		false
	);
	assert.equal(
		hasNavigationChange( '?pandatask_tab=notes', {
			pandatask_tab: null,
		} ),
		true
	);
	assert.equal( hasNavigationChange( '', { pandatask_view: null } ), false );
	assert.equal(
		hasNavigationChange( '?open_task=42', { open_task: 43 } ),
		true
	);
} );
