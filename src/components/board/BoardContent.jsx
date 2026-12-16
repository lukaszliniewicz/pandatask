import React, { Suspense } from 'react';
import TaskWorkspace from '../TaskWorkspace';
import LazyLoadBoundary from '../LazyLoadBoundary';
import { lazyWithRetry } from '../../utils/lazyWithRetry';
import { __ } from '@wordpress/i18n';

const ArchiveView = lazyWithRetry(() => import(/* webpackChunkName: "archive-view" */ '../ArchiveView'));
const OverviewView = lazyWithRetry(() => import(/* webpackChunkName: "overview-view" */ '../OverviewView'));
const ProjectsView = lazyWithRetry(() => import('../ProjectsView'));
const ReportView = lazyWithRetry(() => import(/* webpackChunkName: "report-view" */ '../ReportView'));
const WorkLogView = lazyWithRetry(() => import(/* webpackChunkName: "work-log-view" */ '../WorkLogView'));
const InboxView = lazyWithRetry(() => import(/* webpackChunkName: "inbox-view" */ '../InboxView'));
const NoteCollection = lazyWithRetry(() => import(/* webpackChunkName: "notes-view" */ '../notes/NoteCollection'));

const BoardContent = ({ controller }) => (
    <div className="pandat69-tabs">
        <div
            id="pandatask-current-tabpanel"
            role="tabpanel"
            aria-labelledby={`pandatask-${controller.currentTab}-tab`}
            className={`pandat69-tab-content pandat69-tab-${controller.currentTab} active`}
        >
            {controller.currentTab === 'tasks' && (
                <TaskWorkspace
                    filters={controller.filters}
                    onFilterChange={controller.setFilter}
                    currentView={controller.currentView}
                    allSubtasksExpanded={controller.allSubtasksExpanded}
                    onToggleSubtasks={controller.toggleAllSubtasks}
                    groupByProject={controller.groupByProject}
                    onToggleProjectGrouping={controller.toggleProjectGrouping}
                    tasks={controller.data}
                    isLoading={controller.isLoading}
                    isError={controller.isError}
                    error={controller.error}
                    onRetry={() => void controller.refetch()}
                    onTaskAction={controller.handleTaskAction}
                />
            )}
            {controller.currentTab === 'projects' && (
				<LazyLoadBoundary>
				<Suspense
					fallback={
						<div className="pandat69-loading" role="status">
							{__( 'Loading projects…', 'pandatask' )}
						</div>
					}
				>
					<ProjectsView
						onEditProject={controller.openProjectDialog}
						onAddNote={controller.openNoteDialog}
						onTaskAction={controller.handleTaskAction}
						privateOnly={controller.isUserBoard && controller.filters.onlyMyTasks}
						selectedProjectId={controller.selectedProjectId}
						onSelectProject={controller.setSelectedProject}
						currentProjectView={controller.currentProjectView}
						onProjectViewChange={controller.setCurrentProjectView}
					/>
				</Suspense>
				</LazyLoadBoundary>
            )}
            {controller.currentTab === 'archive' && (
				<LazyLoadBoundary>
				<Suspense
					fallback={
						<div className="pandat69-loading" role="status">
							{__( 'Loading archived tasks…', 'pandatask' )}
						</div>
					}
				>
					<ArchiveView onTaskAction={controller.handleTaskAction} />
				</Suspense>
				</LazyLoadBoundary>
            )}
			{controller.currentTab === 'notes' && <LazyLoadBoundary><Suspense fallback={<div className="pandat69-loading" role="status">{__( 'Loading notes…', 'pandatask' )}</div>}><NoteCollection showPending focusNoteId={controller.noteFocus?.noteId || null} onFocusConsumed={controller.clearNoteFocus} /></Suspense></LazyLoadBoundary>}
            {controller.currentTab === 'overview' && (
				<LazyLoadBoundary>
				<Suspense
					fallback={
						<div className="pandat69-loading" role="status">
							{__( 'Loading overview…', 'pandatask' )}
						</div>
					}
				>
					<OverviewView onTaskAction={controller.handleTaskAction} />
				</Suspense>
				</LazyLoadBoundary>
            )}
            {controller.currentTab === 'inbox' && controller.isUserBoard && (
                <LazyLoadBoundary>
                <Suspense
                    fallback={
                        <div className="pandat69-loading" role="status">
                            {__( 'Loading inbox…', 'pandatask' )}
                        </div>
                    }
                >
                    <InboxView onOpenTask={controller.openTask} />
                </Suspense>
                </LazyLoadBoundary>
            )}
            {controller.currentTab === 'work' && controller.isUserBoard && controller.workLogEnabled && (
                <LazyLoadBoundary>
                <Suspense
                    fallback={
                        <div className="pandat69-loading" role="status">
                            {__( 'Loading work log…', 'pandatask' )}
                        </div>
                    }
                >
                    <WorkLogView
                        onLogWork={controller.openWorkDialog}
                        onManageWorkTypes={controller.openWorkTypesDialog}
                        onOpenTask={controller.openTask}
                    />
                </Suspense>
                </LazyLoadBoundary>
            )}
            {controller.currentTab === 'report' && (
                <LazyLoadBoundary>
                <Suspense
                    fallback={
                        <div className="pandat69-loading" role="status">
                            {__( 'Loading reports…', 'pandatask' )}
                        </div>
                    }
                >
                    <ReportView
                        onLogWork={controller.openWorkDialog}
						onManageWorkTypes={controller.openWorkTypesDialog}
                        onOpenTask={controller.openTask}
                        workLogEnabled={controller.workLogEnabled}
                    />
                </Suspense>
                </LazyLoadBoundary>
            )}
        </div>
    </div>
);

export default BoardContent;
