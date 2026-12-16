import React, { useId } from 'react';
import { useConfig } from '../context/ConfigContext';
import { useUserBoards } from '../hooks/useUserBoards';
import Icon from './Icon';
import QuickAddMenu from './QuickAddMenu';
import AppearanceControl from '../appearance/AppearanceControl';
import { SegmentedControl } from './ui';
import { cleanBoardLabel } from '../utils';
import { __, sprintf } from '@wordpress/i18n';

const VIEWS = [
    { id: 'compact', label: __( 'Compact', 'pandatask' ), icon: 'list-todo' },
    { id: 'list', label: __( 'List', 'pandatask' ), icon: 'list' },
    { id: 'kanban', label: __( 'Kanban', 'pandatask' ), icon: 'columns' },
    { id: 'calendar', label: __( 'Calendar', 'pandatask' ), icon: 'calendar' },
    { id: 'gantt', label: __( 'Gantt', 'pandatask' ), icon: 'gantt' },
];

/**
 * Board header. One row in medium and wide containers; in narrow ones the title and
 * New share the first row and the view and tools the second (see `_header.scss`).
 */
const Header = ({
    onAddTask,
	onAddNote,
	onAddProject,
    onLogWork,
    workLogEnabled,
    onManageCategories,
    onFullscreen,
    isFullscreen,
    fullscreenToggleRef,
    currentView,
    onViewChange,
	currentTab,
    toggleSidebar,
    isSidebarOpen,
}) => {
    const { boardName, currentUser } = useConfig();
    const { data: boards } = useUserBoards();
    const viewSelectId = useId();

    const currentBoard = (boards || []).find(board => (board.id || board.board_name) === boardName);
    // A slug, or a server fallback such as "Group 19", is never a heading:
    // the resolved display name wins, then a plain word.
    const boardLabel = cleanBoardLabel(currentBoard?.display_name) || cleanBoardLabel(currentBoard?.name);
    let heading = boardLabel || __( 'Tasks', 'pandatask' );
    if (boardName.startsWith('user_')) {
        heading = boardLabel || (String(currentUser?.id ?? '') === boardName.slice('user_'.length) ? __( 'My tasks', 'pandatask' ) : __( 'Tasks', 'pandatask' ));
    } else if (boardName.startsWith('group_')) {
        heading = boardLabel ? sprintf(
            /* translators: %s: board display name. */
            __( '%s · Tasks', 'pandatask' ),
            boardLabel
        ) : __( 'Tasks', 'pandatask' );
    }
    const isOwnPersonalBoard = boardName.startsWith('user_')
        && String(currentUser?.id ?? '') === boardName.slice('user_'.length);
    const activeView = VIEWS.find(view => view.id === currentView) || VIEWS[0];

    return (
        <div className="pandat69-header">
            <div className="pandat69-header-layout">
                <div className="pandat69-header-identity">
                    {currentTab === 'work' ? null : (
                    <button
                        type="button"
                        className="pandat69-header-icon-button"
                        onClick={toggleSidebar}
                        title={__( 'Sidebar', 'pandatask' )}
                        aria-label={__( 'Sidebar', 'pandatask' )}
                        aria-expanded={isSidebarOpen}
                    >
                        <Icon name="menu" />
                    </button>
                    )}
                    <div className="pandat69-header-title">
                        <h2 title={heading}>{heading}</h2>
                    </div>
                </div>

                {isOwnPersonalBoard && (
                    <p className="pandat69-header-subtitle">{__( 'Assigned to you across boards, plus your private board.', 'pandatask' )}</p>
                )}

                {currentTab === 'tasks' && <div className="pandat69-header-views">
                    <SegmentedControl
                        className="pandat69-header-view-switcher"
                        ariaLabel={__( 'Board view', 'pandatask' )}
                        value={currentView}
                        onChange={onViewChange}
                        options={VIEWS.map(view => ({
                            value: view.id,
                            label: view.label,
                            icon: <Icon name={view.icon} />,
                        }))}
                    />
                    <div className="pandat69-view-select">
                        <label className="pandat69-visually-hidden" htmlFor={viewSelectId}>{__( 'Board view', 'pandatask' )}</label>
                        <Icon name={activeView.icon} className="pandat69-view-select-icon" />
                        <select id={viewSelectId} value={activeView.id} onChange={event => onViewChange(event.target.value)}>
                            {VIEWS.map(view => <option key={view.id} value={view.id}>{view.label}</option>)}
                        </select>
                        <Icon name="chevron-down" className="pandat69-view-select-chevron" />
                    </div>
                </div>}

                <div className="pandat69-header-tools">
                    <AppearanceControl />
                    <button
                        type="button"
                        className="pandat69-header-icon-button pandat69-board-settings-btn"
                        title={__( 'Board settings', 'pandatask' )}
                        aria-label={__( 'Board settings', 'pandatask' )}
                        onClick={onManageCategories}
                    >
                        <Icon name="cog" />
                        <span className="pandat69-board-settings-label">{__( 'Board settings', 'pandatask' )}</span>
                    </button>
                    <button
                        type="button"
                        ref={fullscreenToggleRef}
                        className="pandat69-header-icon-button pandat69-fullscreen-btn"
                        title={isFullscreen ? __( 'Exit focus mode', 'pandatask' ) : __( 'Focus mode', 'pandatask' )}
                        aria-label={isFullscreen ? __( 'Exit focus mode', 'pandatask' ) : __( 'Focus mode', 'pandatask' )}
                        aria-pressed={Boolean(isFullscreen)}
                        onClick={onFullscreen}
                        data-pandatask-viewport-toggle
                    >
                        <Icon name={isFullscreen ? 'minimize' : 'maximize'} />
                    </button>
                </div>

                <QuickAddMenu workLogEnabled={workLogEnabled} onAddTask={onAddTask} onAddNote={onAddNote} onAddProject={onAddProject} onLogWork={onLogWork} />
            </div>
        </div>
    );
};

export default Header;
