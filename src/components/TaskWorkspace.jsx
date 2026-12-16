import React, { Suspense } from 'react';
import FilterBar from './FilterBar';
import CompactListView from './CompactListView';
import LazyLoadBoundary from './LazyLoadBoundary';
import { lazyWithRetry } from '../utils/lazyWithRetry';
import { isDependencyBlocked } from '../taskDependencyModel.mjs';
import { withAncestorContext } from '../taskListModel.mjs';
import { countNonDefaultFilters } from '../filterModel.mjs';
import Button from './ui/Button';
import { __ } from '@wordpress/i18n';

const TaskList = lazyWithRetry( () => import( /* webpackChunkName: "task-list" */ './TaskList' ) );
const KanbanView = lazyWithRetry( () => import( /* webpackChunkName: "kanban-view" */ './KanbanView' ) );
const CalendarView = lazyWithRetry( () => import( /* webpackChunkName: "calendar-view" */ './CalendarView' ) );
const GanttView = lazyWithRetry( () => import( /* webpackChunkName: "gantt-view" */ './GanttView' ) );
const LoadingChunk = () => (
	<div className="pandat69-loading">{__( 'Loading view…', 'pandatask' )}</div>
);

const TaskWorkspace = ( {
	filters,
	onFilterChange,
	currentView,
	allSubtasksExpanded,
	onToggleSubtasks,
	groupByProject,
	onToggleProjectGrouping,
	tasks,
	isLoading,
	isError,
	error,
	onRetry,
	onTaskAction,
} ) => {
	// The calendar empty state names filters as a possible reason only
	// when a narrowing filter is actually on (the status filter counts:
	// its default hides completed tasks).
	const hasActiveFilters = countNonDefaultFilters( filters ) > 0 || Boolean( filters.status );
	const visibleTasks = filters.dependencyBlockedOnly
		? tasks?.filter( isDependencyBlocked )
		: tasks;
	// A waiting-on subtask stays under its parent in the hierarchical
	// views, with the parent kept as muted context instead of promoting
	// the subtask to the top level. Flat date and column views keep the
	// plain matched list.
	const hierarchicalTasks = filters.dependencyBlockedOnly && tasks
		? withAncestorContext( tasks, isDependencyBlocked )
		: visibleTasks;
	return (
		<>
			<FilterBar
				filters={ filters }
				onFilterChange={ onFilterChange }
				hideProjectSelect
				hideStatusFilter={ [ 'kanban', 'gantt' ].includes(
					currentView
				) }
				hideDependencyFilter={ currentView === 'kanban' }
				showSubtaskToggle={ currentView === 'compact' }
				showProjectGrouping={ [ 'compact', 'list' ].includes(
					currentView
				) }
				allSubtasksExpanded={ allSubtasksExpanded }
				onToggleSubtasks={ onToggleSubtasks }
				groupByProject={ groupByProject }
				onToggleProjectGrouping={ onToggleProjectGrouping }
			/>

			{ isLoading && <div className="pandat69-loading">{__( 'Loading…', 'pandatask' )}</div> }
			{ isError && currentView !== 'calendar' && (
				<div className="pandat69-error" role="alert">
					{__( 'Error:', 'pandatask' )}{' '}{ error?.message || __( 'Tasks could not be loaded.', 'pandatask' ) }{' '}
					{ onRetry && <Button onClick={ () => void onRetry() }>{__( 'Retry', 'pandatask' )}</Button> }
				</div>
			) }

			{ ! isLoading && ! isError && currentView === 'compact' && (
				<CompactListView
					tasks={ hierarchicalTasks }
					onTaskAction={ onTaskAction }
					allSubtasksExpanded={ allSubtasksExpanded }
					groupByProject={ groupByProject }
				/>
			) }

			{ ! isLoading && ! isError && currentView === 'list' && (
				<LazyLoadBoundary>
					<Suspense fallback={ <LoadingChunk /> }>
						<TaskList
							tasks={ hierarchicalTasks }
							onTaskAction={ onTaskAction }
							groupByProject={ groupByProject }
						/>
					</Suspense>
				</LazyLoadBoundary>
			) }

			{ ! isLoading && ! isError && currentView === 'kanban' && (
				<div className="pandat69-view-container pandat69-kanban-view active">
					<LazyLoadBoundary>
						<Suspense fallback={ <LoadingChunk /> }>
							<KanbanView
								tasks={ visibleTasks }
								onTaskAction={ onTaskAction }
								dependencyBlockedOnly={
									filters.dependencyBlockedOnly
								}
								onDependencyFilterChange={ ( value ) =>
									onFilterChange( 'dependencyBlockedOnly', value )
								}
							/>
						</Suspense>
					</LazyLoadBoundary>
				</div>
			) }

			{ ! isLoading && currentView === 'calendar' && (
				<LazyLoadBoundary>
					<Suspense fallback={ <LoadingChunk /> }>
						<CalendarView
							tasks={ visibleTasks }
							onTaskAction={ onTaskAction }
							hasActiveFilters={ hasActiveFilters }
							isError={ isError }
							error={ error }
							onRetry={ onRetry }
						/>
					</Suspense>
				</LazyLoadBoundary>
			) }

			{ ! isLoading && ! isError && currentView === 'gantt' && (
				<LazyLoadBoundary>
					<Suspense fallback={ <LoadingChunk /> }>
						<GanttView
							tasks={ visibleTasks }
							onTaskAction={ onTaskAction }
						/>
					</Suspense>
				</LazyLoadBoundary>
			) }
		</>
	);
};

export default TaskWorkspace;
