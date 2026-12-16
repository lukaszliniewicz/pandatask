import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ConfigProvider } from '../../src/context/ConfigContext';
import { CompletionProvider } from '../../src/context/CompletionContext';
import CalendarView from '../../src/components/CalendarView';
import OverviewView from '../../src/components/OverviewView';
import TaskWorkspace from '../../src/components/TaskWorkspace';
import { DEFAULT_FILTERS } from '../../src/filterModel.mjs';

const copy = ( value ) => JSON.parse( JSON.stringify( value ) );
const mode = new URLSearchParams( window.location.search ).get( 'mode' ) || 'busy';

// December 2026, with the fixture clock fixed at Saturday 12 December 2026.
const busyTasks = [
	{ id: 1, board_name: 'fixture', name: 'Prepare the winter newsletter draft for trustees', status: 'pending', priority: 5, start_date: '2026-12-02', deadline: '2026-12-11', is_recurring: 0 },
	{ id: 2, board_name: 'fixture', name: 'Collect venue confirmation', status: 'in-progress', priority: 5, start_date: '2026-12-07', deadline: '2026-12-09', is_recurring: 0 },
	{ id: 3, board_name: 'fixture', name: 'Book the village hall', status: 'pending', priority: 5, deadline: '2026-12-09', is_recurring: 0 },
	{ id: 4, board_name: 'fixture', name: 'Send the papers to the printer', status: 'done', priority: 5, start_date: '2026-12-09', is_recurring: 0 },
	{ id: 5, board_name: 'fixture', name: 'Publish the newsletter', status: 'pending', priority: 5, deadline: '2026-12-12', is_recurring: 1 },
	{ id: 6, board_name: 'fixture', name: 'Review comments from members', status: 'pending', priority: 5, start_date: '2026-12-14', deadline: '2026-12-18', is_recurring: 0 },
];

const requests = [];
const overlaps = ( task, from, to ) => {
	if ( ! from || ! to ) return true;
	const start = task.start_date || task.deadline;
	const end = task.deadline || task.start_date;
	return start && end && start <= to && end >= from;
};

const apiClient = {
	get: async ( path, options = {} ) => {
		const params = options.params || new URLSearchParams();
		requests.push( { path, overlapFrom: params.get( 'overlap_from' ), overlapTo: params.get( 'overlap_to' ) } );
		if ( mode === 'overview-error' ) throw new Error( 'Network down' );
		if ( path.endsWith( '/tasks' ) ) {
			return { tasks: copy( busyTasks.filter( ( task ) => overlaps( task, params.get( 'overlap_from' ), params.get( 'overlap_to' ) ) ) ) };
		}
		if ( path.endsWith( '/statuses' ) ) return { statuses: [ { key: 'pending', label: 'Pending', color: '#888888' }, { key: 'in-progress', label: 'In progress', color: '#3366cc' }, { key: 'done', label: 'Done', color: '#338833' } ], can_manage: true };
		if ( path.endsWith( '/projects' ) ) return { projects: [] };
		if ( path.endsWith( '/categories' ) ) return { categories: [] };
		if ( path === 'users/me/boards' ) return { boards: [] };
		if ( path === 'users' ) return { users: [] };
		throw new Error( `Unexpected GET ${ path }` );
	},
	post: async () => ( {} ),
	patch: async () => ( {} ),
	delete: async () => ( {} ),
};

let retryCount = 0;
window.calendarFixture = {
	requests,
	tasks: () => copy( busyTasks ),
	retries: () => retryCount,
};

const Fixture = () => {
	const [ selected, setSelected ] = useState( null );
	const onTaskAction = ( _action, task ) => setSelected( task.id );
	const onRetry = () => { retryCount++; };
	return (
		<main className="pandat69-root pandat69-container">
			<h1>Calendar and overview fixture</h1>
			<p aria-label="Selected task">Selected task: { selected ? `#${ selected }` : 'none' }</p>
			{ mode === 'empty' && (
				<CalendarView tasks={ [] } hasActiveFilters={ true } onTaskAction={ onTaskAction } />
			) }
			{ mode === 'calendar-error' && (
				<CalendarView tasks={ [] } isError={ true } error={ new Error( 'Network down' ) } onRetry={ onRetry } onTaskAction={ onTaskAction } />
			) }
			{ mode === 'workspace-error' && (
				<TaskWorkspace
					filters={ { ...DEFAULT_FILTERS } }
					onFilterChange={ () => {} }
					currentView="calendar"
					allSubtasksExpanded={ false }
					onToggleSubtasks={ () => {} }
					groupByProject={ true }
					onToggleProjectGrouping={ () => {} }
					tasks={ [] }
					isLoading={ false }
					isError={ true }
					error={ new Error( 'Network down' ) }
					onRetry={ onRetry }
					onTaskAction={ onTaskAction }
				/>
			) }
			{ ( mode === 'busy' || mode === 'overview' || mode === 'overview-error' || mode === 'overview-narrow' ) && (
				mode === 'busy'
					? <CalendarView tasks={ busyTasks } onTaskAction={ onTaskAction } />
					: (
						<div style={ mode === 'overview-narrow' ? { width: '645px', maxWidth: '100%' } : undefined }>
							<OverviewView onTaskAction={ onTaskAction } />
						</div>
					)
			) }
		</main>
	);
};

const queryClient = new QueryClient( { defaultOptions: { queries: { retry: false, refetchOnWindowFocus: false } } } );
createRoot( document.getElementById( 'root' ) ).render(
	<ConfigProvider config={ { apiClient, boardName: 'fixture', currentUser: { id: 1 }, text: {}, features: { workLog: false } } }>
		<QueryClientProvider client={ queryClient }>
			<CompletionProvider>
				<Fixture />
			</CompletionProvider>
		</QueryClientProvider>
	</ConfigProvider>
);
