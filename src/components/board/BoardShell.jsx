import React, { useCallback, useEffect, useId, useRef } from 'react';
import { useAppearanceBoundary } from '../../appearance/AppearanceContext';
import Header from '../Header';
import ProjectSidebar from '../ProjectSidebar';
import BoardContent from './BoardContent';
import BoardDialogLayer from './BoardDialogLayer';
import BoardTabNavigation from './BoardTabNavigation';
import { prefetchTaskView } from './taskViewLoaders';
import { __ } from '@wordpress/i18n';

const VIEW_BY_LABEL = {
    Calendar: 'calendar',
    Gantt: 'gantt',
    Kanban: 'kanban',
    List: 'list',
};

const BoardShell = ({ controller, embedded = false }) => {
    const shellRef = useRef(null);
    const controllerRef = controller.containerRef;
    const attachShell = useCallback(element => {
        shellRef.current = element;
        controllerRef(element);
    }, [controllerRef]);
    useAppearanceBoundary(shellRef, controller.isFullscreen);

    // Skip-link targets are derived from a per-instance id: several
    // boards can sit on one page, so a shared id would jump to the
    // first board on the page instead of this one.
    const instanceId = useId().replace(/[^a-zA-Z0-9_-]/g, '');
    const tasksTargetId = `pandatask-${instanceId}-tasks`;
    const tabsTargetId = `pandatask-${instanceId}-tabs`;

    // The first task is the useful target: landing on the main
    // element would still leave the tab strip and the filter bar
    // between the member and the first task row.
    const focusFirstTask = (event) => {
        event.preventDefault();
        const root = shellRef.current;
        const target = root?.querySelector('.pandat69-compact-title')
            || root?.querySelector('[data-task-id] button:not([disabled])')
            || root?.querySelector('.pandat69-task-list-container li button:not([disabled])')
            || document.getElementById(tasksTargetId);
        target?.focus({ preventScroll: true });
    };

    const focusBoardTabs = (event) => {
        event.preventDefault();
        const root = shellRef.current;
        const target = root?.querySelector('[role="tab"][aria-selected="true"]')
            || document.getElementById(tabsTargetId);
        target?.focus({ preventScroll: true });
    };

    // A board that opens on the list view (from its URL) starts that view's
    // chunk at once, in parallel with the task query the view waits for.
    // Only here, on the board's first render: at module evaluation it was
    // fetched on every page that loads main.js, board or not.
    const initialViewRef = useRef({ tab: controller.currentTab, view: controller.currentView });
    useEffect(() => {
        const { tab, view } = initialViewRef.current;
        if (tab === 'tasks' && view === 'list') {
            prefetchTaskView('list');
        }
    }, []);

    // Entering Focus mode puts focus on the board heading, never on
    // a hidden element and never left behind on the host page.
    useEffect(() => {
        if (!controller.isFullscreen) {
            return;
        }
        const root = shellRef.current;
        if (!root) {
            return;
        }
        const heading = root.querySelector('.pandat69-header-title h2');
        if (heading) {
            heading.tabIndex = -1;
            heading.focus({ preventScroll: true });
            return;
        }
        root.querySelector('.pandat69-header button:not([disabled])')?.focus({ preventScroll: true });
    }, [controller.isFullscreen]);
    const prefetchViewFromEvent = (event) => {
        const view = VIEW_BY_LABEL[event.target?.closest?.('button')?.getAttribute('aria-label')];
        if (view) {
            prefetchTaskView(view);
        }
    };
    return (
    <div
        ref={attachShell}
        onMouseOver={prefetchViewFromEvent}
        onFocus={prefetchViewFromEvent}
        className={`pandat69-container ${controller.isFullscreen ? 'pandat69-viewport-shell' : ''} ${
            embedded ? 'pandat69-embedded' : ''
        }`}
        data-pandatask-viewport={controller.isFullscreen ? 'active' : 'inline'}
        data-pandatask-container-mode={controller.containerMode}
        data-pandatask-touch={controller.narrow ? 'true' : undefined}
    >
        <div className="pandat69-skip-links">
            <a className="pandat69-skip-link" href={`#${tasksTargetId}`} onClick={focusFirstTask}>{__( 'Skip to tasks', 'pandatask' )}</a>
            <a className="pandat69-skip-link" href={`#${tabsTargetId}`} onClick={focusBoardTabs}>{__( 'Skip to board tabs', 'pandatask' )}</a>
        </div>
        <Header
            onAddTask={controller.openTaskDialog}
			onAddNote={controller.openNoteDialog}
			onAddProject={() => controller.openProjectDialog(null)}
                onAddNote={controller.openNoteDialog}
            onLogWork={controller.openWorkDialog}
            workLogEnabled={controller.workLogEnabled}
            onManageCategories={controller.openCategoryDialog}
            onFullscreen={controller.toggleFullscreen}
            isFullscreen={controller.isFullscreen}
            fullscreenToggleRef={controller.fullscreenToggleRef}
            currentView={controller.currentView}
            onViewChange={controller.setCurrentView}
			currentTab={controller.currentTab}
            toggleSidebar={controller.toggleSidebar}
            isSidebarOpen={controller.isSidebarOpen}
        />

        <div className="pandat69-layout-body">
            {/* The project sidebar filters the task list, so it is not
                shown on the personal work log (a time screen). */}
            {controller.currentTab !== 'work' && (
            <ProjectSidebar
                isOpen={controller.isSidebarOpen}
                isMobile={controller.narrow}
                selectedProjectId={controller.filters.project}
                onSelectProject={projectId => controller.setFilter('project', projectId)}
                onClose={() => controller.setIsSidebarOpen(false)}
                onAddProject={() => controller.openProjectDialog(null)}
                onAddNote={controller.openNoteDialog}
                privateOnly={controller.isUserBoard && controller.filters.onlyMyTasks}
            />
            )}

            <main className="pandat69-main-content" id={tasksTargetId} tabIndex={-1}>
                <BoardTabNavigation
                    id={tabsTargetId}
                    currentTab={controller.currentTab}
                    onChange={controller.setCurrentTab}
                    isUserBoard={controller.isUserBoard}
                    workLogEnabled={controller.workLogEnabled}
                />
                <BoardContent controller={controller} />
            </main>
        </div>

        <BoardDialogLayer controller={controller} />
    </div>
);
};

export default BoardShell;
