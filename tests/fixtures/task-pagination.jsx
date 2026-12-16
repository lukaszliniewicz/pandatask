import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ConfigProvider } from '../../src/context/ConfigContext';
import { CompletionProvider } from '../../src/context/CompletionContext';
import { ToastProvider } from '../../src/components/ui';
import CompactListView from '../../src/components/CompactListView';
import { useTasks } from '../../src/hooks/useTasks';
import { queryKeys } from '../../src/query/queryKeys';
import TaskCalendarExport from '../../src/components/TaskCalendarExport';

const scenario = new URLSearchParams( location.search ).get( 'scenario' );
const boardName = scenario === 'group' ? 'group_10' : 'user_8';
const client = new QueryClient( { defaultOptions: { queries: {
	retry: false, refetchOnWindowFocus: false,
} } } );
const apiClient = { get: async ( path, { params, signal } = {} ) => {
	const query = new URLSearchParams( params );
	query.set( 'scenario', scenario );
	const response = await fetch( `/api/${ path }?${ query }`, { signal } );
	if ( ! response.ok ) throw Error( 'Task page unavailable' );
	return response.json();
} };

function Board() {
	const [ search, setSearch ] = useState( '' );
	const [ exportTask, setExportTask ] = useState( null );
	const { data: tasks = [], isLoading, isError, error, isFetching } = useTasks( { search } );
	window.fixtureState = { tasks, isLoading, isError, isFetching };
	return <main className="pandat69-container">
		<h1>Task collection fixture</h1>
		<button onClick={ () => setSearch( search ? '' : 'twelve' ) }>Toggle filter</button>
		<button onClick={ () => client.invalidateQueries( { queryKey: queryKeys.tasks.board( boardName ) } ) }>Refresh tasks</button>
		{ isLoading && <p role="status">Loading tasks…</p> }
		{ isError && <p role="alert">{ error.message }</p> }
		{ ! isLoading && ! isError && <CompactListView
			tasks={ tasks } allSubtasksExpanded={ false } groupByProject={ false }
			onTaskAction={ ( action, task ) => {
				window.fixtureAction = { action, task };
				if ( action === 'gcal-export' ) setExportTask( task );
			} }
		/> }
		{ exportTask && <TaskCalendarExport task={ exportTask } /> }
	</main>;
}

createRoot( document.getElementById( 'root' ) ).render(
	<ConfigProvider config={ { apiClient, boardName, currentUser: { id: 8 }, features: { workLog: false } } }>
		<QueryClientProvider client={ client }><ToastProvider><CompletionProvider><Board /></CompletionProvider></ToastProvider></QueryClientProvider>
	</ConfigProvider>
);
