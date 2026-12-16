import React, { useEffect, useRef } from 'react';
import { createRoot } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { ConfigProvider } from '../../src/context/ConfigContext';
import { CompletionProvider } from '../../src/context/CompletionContext';
import { ToastProvider } from '../../src/components/ui';
import Header from '../../src/components/Header';
import BoardTabNavigation from '../../src/components/board/BoardTabNavigation';
import CompactTaskItem from '../../src/components/CompactTaskItem';
import KanbanView from '../../src/components/KanbanView';
import WorkLogToolbar from '../../src/components/work/WorkLogToolbar';
import Icon from '../../src/components/Icon';
import { DEFAULT_TASK_STATUSES } from '../../src/hooks/useTaskStatuses';
import '../../src/index.jsx';
import '../../assets/scss/main.scss';
import '../../assets/scss/components/_notes.scss';

const params = new URLSearchParams( window.location.search );
const only = params.get( 'only' );
const modeParam = params.get( 'mode' );
const copy = ( value ) => JSON.parse( JSON.stringify( value ) );
const avatar =
	'data:image/svg+xml,' +
	encodeURIComponent(
		'<svg xmlns="http://www.w3.org/2000/svg" width="32" height="32"><rect width="32" height="32" rx="16" fill="#dde5ef"/><text x="16" y="21" text-anchor="middle" font-family="sans-serif" font-size="13" fill="#384d68">A</text></svg>'
	);

const apiClient = {
	get: async ( path ) => {
		if ( path.endsWith( '/statuses' ) ) {
			return { statuses: copy( DEFAULT_TASK_STATUSES ), can_manage: true };
		}
		if ( path.includes( '/tasks' ) ) {
			return { tasks: [] };
		}
		if ( path.includes( '/projects' ) ) {
			return { projects: [] };
		}
		if ( path.includes( '/categories' ) ) {
			return { categories: [] };
		}
		if ( path === 'users/me/boards' ) {
			return { boards: [ { id: 'fixture', name: 'Fixture' } ] };
		}
		if ( path === 'work/activity-types' ) {
			return { activity_types: [] };
		}
		return new Promise( () => {} );
	},
	post: async () => ( {} ),
	patch: async () => ( {} ),
	delete: async () => ( {} ),
};

const compactTask = {
	id: 42,
	board_name: 'fixture',
	name: 'Prepare the community newsletter for the trustees',
	status: 'pending',
	priority: 9,
	deadline: '2026-12-20',
	is_blocked: 1,
	blocking_predecessor_count: 1,
	checklist: [ { id: 1, checked: true }, { id: 2, checked: false } ],
	checklist_total: 2,
	checklist_checked: 1,
	can_edit: true,
	assigned_users: [ { id: 8, name: 'Ada', avatar } ],
};

const kanbanTasks = DEFAULT_TASK_STATUSES.map( ( status, index ) => ( {
	id: 100 + index,
	board_name: 'fixture',
	name: `Task in ${ status.label }`,
	status: status.key,
	priority: 4,
	can_edit: true,
	assigned_users: [],
	checklist: [],
} ) );

const noop = () => {};

// The real KanbanView and its cards (I-21 took the drag handle out of
// the card element, so the real cards no longer nest interactive
// elements and axe can see them as they ship).

function CompactRow() {
	return (
		<ul className="pandat69-compact-list">
			<CompactTaskItem
				task={ compactTask }
				hasChildren={ false }
				isExpanded={ false }
				onToggleExpand={ noop }
				onAction={ noop }
			/>
		</ul>
	);
}

function NarrowSections() {
	return (
		<>
			<CompactRow />
			<KanbanView tasks={ kanbanTasks } onTaskAction={ noop } />
			<div className="pandat69-work-log">
				<WorkLogToolbar
					startDate="2026-11-13"
					endDate="2026-12-12"
					preset="custom"
					onPresetChange={ noop }
					onStartDateChange={ noop }
					onEndDateChange={ noop }
					onExportCsv={ noop }
					onPrint={ noop }
					canExport={ true }
				/>
			</div>
			<section aria-label="Notes example">
				<div className="pandat69-notes">
					<div className="pandat69-note-filters">
						<label>
							Search
							<input className="pandat69-ui-text-input" type="search" placeholder="Find text in notes" />
						</label>
						<label>
							Board
							<select className="pandat69-ui-select" defaultValue="all">
								<option value="all">All boards</option>
							</select>
						</label>
						<label>
							Category
							<select className="pandat69-ui-select" defaultValue="all">
								<option value="all">All categories</option>
							</select>
						</label>
					</div>
					<ul className="pandat69-note-list">
						<li>
							<button type="button" className="pandat69-note-list-button">
								<span className="pandat69-note-list-title">Notes from the autumn gathering with a long title</span>
								<span className="pandat69-note-list-excerpt">A short excerpt that wraps inside the board.</span>
							</button>
						</li>
					</ul>
				</div>
			</section>
			<section aria-label="Comments example">
				<div className="pandat69-task-comments">
					<h4>Comments</h4>
					<ul className="pandat69-comment-list">
						<li className="pandat69-comment-item">
							<span className="pandat69-comment-avatar">
								<img src={ avatar } alt="" />
							</span>
							<div className="pandat69-comment-content">
								<div className="pandat69-comment-meta">
									<span className="pandat69-comment-author">Ada</span>
									<span className="pandat69-comment-date">12 Dec 2026</span>
								</div>
								<p className="pandat69-comment-text">A comment with enough words to wrap on a narrow board.</p>
								<div className="pandat69-comment-actions">
									<button type="button" className="pandat69-icon-button" aria-label="Edit comment">
										<Icon name="pencil" />
									</button>
									<button type="button" className="pandat69-icon-button" aria-label="Delete comment">
										<Icon name="trash" />
									</button>
								</div>
							</div>
						</li>
					</ul>
					<form className="pandat69-add-comment-form">
						<label>
							Add a comment
							<textarea className="pandat69-ui-textarea" rows="2" />
						</label>
					</form>
				</div>
			</section>
			<section aria-label="People picker example">
				<div className="pandat69-ui-combobox">
					<label>
						Assign someone
						<input className="pandat69-ui-text-input" type="search" placeholder="Search people" />
					</label>
					<div className="pandat69-ui-combobox-chips">
						<span className="pandat69-ui-combobox-chip">
							<span className="pandat69-ui-combobox-chip-label">Alexandra Longname</span>
							<button type="button" className="pandat69-ui-combobox-chip-remove" aria-label="Remove Alexandra Longname">
								×
							</button>
						</span>
					</div>
					<ul className="pandat69-ui-combobox-list" style={ { position: 'static' } }>
						<li className="pandat69-ui-combobox-option">Alexandra Longname</li>
					</ul>
				</div>
			</section>
			<section aria-label="Categories example">
				<div className="pandat69-category-manager">
					<ul className="pandat69-settings-list">
						<li>
							<strong className="pandat69-settings-name">Communications and community engagement</strong>
							<span className="pandat69-settings-actions">
								<button type="button" className="pandat69-ui-button pandat69-button" aria-label="Remove Communications and community engagement">
									Remove
								</button>
							</span>
						</li>
					</ul>
					<form className="pandat69-settings-create">
						<label>
							New category
							<input className="pandat69-ui-text-input" type="text" placeholder="Category name" />
						</label>
						<button type="submit" className="pandat69-ui-button pandat69-button pandat69-button-primary">
							Add category
						</button>
					</form>
				</div>
			</section>
			<section aria-label="Bug tracker example">
				<div className="pandat69-bug-tracker-example">
					<div className="pandat69-bug-item-header">
						<div className="pandat69-bug-item-title-status">
							<h4>Board does not load on narrow widths</h4>
						</div>
						<div className="pandat69-bug-item-meta">
							<span className="pandat69-bug-meta-item">Open</span>
						</div>
					</div>
					<div className="pandat69-bug-discussion-container">
						<ul className="pandat69-bug-comment-list">
							<li className="pandat69-bug-comment-item">
								<span className="pandat69-bug-comment-avatar">
									<img src={ avatar } alt="" />
								</span>
								<div className="pandat69-bug-comment-content">
									<div className="pandat69-bug-comment-meta">
										<span className="pandat69-bug-comment-author">Ada</span>
									</div>
									<p className="pandat69-bug-comment-text">Seen on a narrow board with a long string that must wrap anywhere.</p>
								</div>
							</li>
						</ul>
					</div>
				</div>
			</section>
		</>
	);
}

function StaticBoard( { id, width, mode, embedded = false, children } ) {
	return (
		<section aria-label={ `${ mode } board ${ embedded ? 'embedded' : 'standalone' }` } style={ { width: `${ width }px`, maxWidth: '100%', margin: '0 auto 32px' } }>
			<div className="pandat69-root">
				<div
					className={ `pandat69-container${ embedded ? ' pandat69-embedded' : '' }` }
					data-pandatask-container-mode={ mode }
					data-pandatask-touch={ mode === 'narrow' ? 'true' : undefined }
					data-board={ id }
				>
					<Header
						currentTab="tasks"
						currentView="compact"
						onViewChange={ noop }
						onAddTask={ noop }
						onAddNote={ noop }
						onAddProject={ noop }
						onLogWork={ noop }
						workLogEnabled={ true }
						onManageCategories={ noop }
						onFullscreen={ noop }
						isFullscreen={ false }
						toggleSidebar={ noop }
						isSidebarOpen={ false }
					/>
					<div className="pandat69-layout-body">
						<main className="pandat69-main-content">
							<BoardTabNavigation currentTab="tasks" onChange={ noop } isUserBoard={ false } workLogEnabled={ true } />
							<div id="pandatask-current-tabpanel" role="tabpanel" aria-labelledby="pandatask-tasks-tab">
								{ children }
							</div>
						</main>
					</div>
				</div>
			</div>
		</section>
	);
}

function EmbeddedMounts() {
	const embeddedRef = useRef( null );
	const standaloneRef = useRef( null );

	useEffect( () => {
		const settings = {
			boardName: 'fixture',
			apiSettings: { root: 'http://fixture.invalid', nonce: 'fixture', text: {}, apiClient },
			currentUser: { id: 1, name: 'Fixture member' },
		};
		const cleanEmbedded = window.Pandatask?.mountBoard( embeddedRef.current, { ...settings, embedded: true } );
		const cleanStandalone = window.Pandatask?.mountBoard( standaloneRef.current, { ...settings, embedded: false } );
		return () => {
			cleanEmbedded?.();
			cleanStandalone?.();
		};
	}, [] );

	return (
		<main>
			<h1>Embedded board mounts</h1>
			<div style={ { width: '800px', maxWidth: '100%', margin: '0 auto 32px' } }>
				<div ref={ embeddedRef } data-testid="embedded-host" />
			</div>
			<div style={ { width: '800px', maxWidth: '100%', margin: '0 auto 32px' } }>
				<div ref={ standaloneRef } data-testid="standalone-host" />
			</div>
		</main>
	);
}

function Fixture() {
	if ( modeParam === 'embedded' ) {
		return <EmbeddedMounts />;
	}
	if ( modeParam === 'kanban-narrow' ) {
		return (
			<StaticBoard id="narrow-board" width={ 360 } mode="narrow">
				<CompactRow />
				<KanbanView tasks={ kanbanTasks } onTaskAction={ noop } />
			</StaticBoard>
		);
	}
	if ( modeParam === 'kanban-wide' ) {
		return (
			<StaticBoard id="wide-board" width={ 1280 } mode="wide">
				<KanbanView tasks={ kanbanTasks } onTaskAction={ noop } />
				<CompactRow />
			</StaticBoard>
		);
	}
	if ( only === 'narrow' ) {
		return (
			<StaticBoard id="narrow-board" width={ 360 } mode="narrow">
				<NarrowSections />
			</StaticBoard>
		);
	}
	return (
		<main>
			<h1>Responsive boards</h1>
			<p>One board shell at three container widths, embedded and standalone.</p>
			<StaticBoard id="narrow-board" width={ 360 } mode="narrow">
				<NarrowSections />
			</StaticBoard>
			<StaticBoard id="boundary-board" width={ 600 } mode="medium" embedded={ true }>
				<CompactRow />
			</StaticBoard>
			<StaticBoard id="medium-board" width={ 768 } mode="medium" embedded={ true }>
				<CompactRow />
			</StaticBoard>
			<StaticBoard id="wide-board" width={ 1280 } mode="wide">
				<KanbanView tasks={ kanbanTasks } onTaskAction={ noop } />
				<CompactRow />
			</StaticBoard>
		</main>
	);
}

const client = new QueryClient( {
	defaultOptions: { queries: { retry: false, refetchOnWindowFocus: false } },
} );

createRoot( document.getElementById( 'root' ) ).render(
	<ConfigProvider config={ { apiClient, boardName: 'fixture', currentUser: { id: 1, name: 'Fixture member' }, features: { workLog: true } } }>
		<QueryClientProvider client={ client }>
			<ToastProvider><CompletionProvider>
				<Fixture />
			</CompletionProvider></ToastProvider>
		</QueryClientProvider>
	</ConfigProvider>
);
