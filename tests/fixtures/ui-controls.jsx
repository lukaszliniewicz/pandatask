import '../../assets/scss/main.scss';
import '../../assets/scss/components/_notes.scss';
import '../../assets/scss/components/_work-reporting.scss';
import '../../assets/scss/components/_project-flow.scss';
import React, { useState } from 'react';
import { createRoot } from 'react-dom/client';
import Icon from '../../src/components/Icon';
import GanttToolbar from '../../src/components/gantt/GanttToolbar';
import {
	Button,
	Card,
	Checkbox,
	Chip,
	EmptyState,
	Radio,
	SegmentedControl,
	StatusDot,
	StatusPill,
	Switch,
} from '../../src/components/ui';

const Section = ( { title, children } ) => (
	<section style={ { marginBottom: '24px' } }>
		<h2>{ title }</h2>
		{ children }
	</section>
);

const Fixture = () => {
	const [ view, setView ] = useState( 'compact' );
	const [ period, setPeriod ] = useState( 'week' );
	const [ reportKind, setReportKind ] = useState( 'work' );
	const [ size, setSize ] = useState( 'comfortable' );
	const [ showDone, setShowDone ] = useState( true );
	const [ mineOnly, setMineOnly ] = useState( false );
	const [ values, setValues ] = useState( { tasks: true, subtasks: false, archived: false } );
	const [ mode, setMode ] = useState( 'fixed' );
	const [ zoom, setZoom ] = useState( 'week' );
	const [ showCompleted, setShowCompleted ] = useState( true );
	const [ removed, setRemoved ] = useState( [] );
	const [ menuFor, setMenuFor ] = useState( null );

	return (
		<main
			className="pandat69-container"
			style={ { maxWidth: '900px' } }
		>
			<h1>UI controls</h1>

			<Section title="Buttons">
				<Button id="btn-primary" variant="primary">Save changes</Button>{ ' ' }
				<Button id="btn-secondary" variant="secondary">Cancel</Button>{ ' ' }
				<Button id="btn-quiet" variant="quiet">Details</Button>{ ' ' }
				<Button id="btn-danger" variant="danger">Delete task</Button>{ ' ' }
				<Button id="btn-danger-filled" variant="danger" filled>Delete</Button>
				<div style={ { marginTop: '8px' } }>
					<Button id="btn-primary-sm" variant="primary" size="sm">Save</Button>{ ' ' }
					<Button id="btn-secondary-sm" size="sm">Cancel</Button>{ ' ' }
					<Button id="btn-primary-disabled" variant="primary" disabled>Save changes</Button>{ ' ' }
					<Button id="btn-secondary-disabled" disabled>Cancel</Button>{ ' ' }
					<Button id="btn-busy" variant="primary" busy>Saving</Button>{ ' ' }
					<Button id="btn-busy-disabled" variant="primary" busy disabled>Saving</Button>
				</div>
				<div style={ { marginTop: '8px' } }>
					<Button id="btn-icon" variant="primary" icon={ <Icon name="plus" /> }>Add task</Button>{ ' ' }
					<Button id="btn-icon-only" variant="secondary" iconOnly label="Add task" icon={ <Icon name="plus" /> } />{ ' ' }
					<Button id="btn-icon-props" variant="quiet" iconOnly label="Settings" icon={ <Icon name="sliders" /> } />{ ' ' }
					<Button id="btn-link" variant="primary" href="https://example.invalid/tasks">Open tasks</Button>{ ' ' }
					<Button id="btn-long" variant="secondary">A very long button label that keeps going and going</Button>
				</div>
			</Section>

			<Section title="Status pills and dots">
				<StatusPill tone="neutral">Neutral</StatusPill>{ ' ' }
				<StatusPill tone="info">Info</StatusPill>{ ' ' }
				<StatusPill tone="progress">In progress</StatusPill>{ ' ' }
				<StatusPill tone="success">Done</StatusPill>{ ' ' }
				<StatusPill tone="warning">At risk</StatusPill>{ ' ' }
				<StatusPill tone="danger">Blocked</StatusPill>{ ' ' }
				<StatusPill color="#7a4a00">Custom</StatusPill>
				<div style={ { marginTop: '8px' } }>
					<StatusPill tone="progress" onClick={ () => {} } aria-label="Change status. Current status: In progress">In progress</StatusPill>{ ' ' }
					<StatusDot tone="success" />{ ' ' }
					<StatusDot tone="warning" label="At risk" />{ ' ' }
					<StatusDot color="#7a4a00" />
				</div>
			</Section>

			<Section title="Chips">
				<Chip>Community news</Chip>{ ' ' }
				<Chip icon={ <Icon name="folder" size={ 14 } /> }>Projects</Chip>{ ' ' }
				<Chip tone="danger" icon={ <Icon name="circle-alert" size={ 14 } /> }>Waiting on another task</Chip>{ ' ' }
				{ ! removed.includes( 'luke' ) && (
					<Chip onRemove={ () => setRemoved( [ ...removed, 'luke' ] ) } removeLabel="Remove Luke">Luke</Chip>
				) }{ ' ' }
				<Chip
					onMenu={ () => setMenuFor( 'community' ) }
					menuLabel="Community news options"
				>
					Community
				</Chip>
				{ menuFor && <p role="status">Menu opened for { menuFor }</p> }
			</Section>

			<Section title="Card">
				<Card>
					<strong>Card title</strong>
					<p style={ { margin: '4px 0 0' } }>A card groups related content on a surface with a border.</p>
				</Card>
			</Section>

			<Section title="Empty state">
				<div style={ { display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '12px' } }>
					<Card>
						<EmptyState>No tasks yet. Tasks you add will appear here.</EmptyState>
					</Card>
					<Card>
						<EmptyState
							message="No notes match these filters."
							action={ <Button variant="secondary" size="sm">Clear filters</Button> }
						/>
					</Card>
				</div>
			</Section>

			<Section title="Segmented controls">
				<SegmentedControl
					ariaLabel="Board view"
					value={ view }
					onChange={ setView }
					options={ [
						{ value: 'compact', label: 'Compact', icon: <Icon name="list-todo" /> },
						{ value: 'list', label: 'List', icon: <Icon name="list" /> },
						{ value: 'kanban', label: 'Kanban', icon: <Icon name="columns" /> },
						{ value: 'calendar', label: 'Calendar', icon: <Icon name="calendar" />, disabled: true },
						{ value: 'gantt', label: 'Gantt', icon: <Icon name="gantt" /> },
					] }
				/>
				<p role="status">View: { view }</p>
				<SegmentedControl
					ariaLabel="Overview period"
					value={ period }
					onChange={ setPeriod }
					options={ [
						{ value: 'week', label: 'Week' },
						{ value: 'month', label: 'Month' },
					] }
				/>
				<SegmentedControl
					ariaLabel="Report kind"
					value={ reportKind }
					onChange={ setReportKind }
					compact
					options={ [
						{ value: 'work', label: 'Work report', icon: <Icon name="history" /> },
						{ value: 'tasks', label: 'Task report', icon: <Icon name="bar-chart" /> },
					] }
				/>
			</Section>

			<Section title="Switches">
				<Switch label="Show done tasks" checked={ showDone } onChange={ setShowDone } />
				<div style={ { marginTop: '8px' } }>
					<Switch
						label="Show my assigned tasks only"
						checked={ mineOnly }
						onChange={ setMineOnly }
					>
						Mine
					</Switch>
				</div>
				<div style={ { marginTop: '8px' } }>
					<Switch label="Show archived tasks" checked={ false } disabled onChange={ () => {} } />
				</div>
				<p role="status">Done: { showDone ? 'on' : 'off' }; Mine: { mineOnly ? 'on' : 'off' }</p>
			</Section>

			<Section title="Checkboxes and radios">
				<div>
					<Checkbox
						label="Include subtasks"
						checked={ values.tasks }
						onChange={ ( event ) => setValues( { ...values, tasks: event.target.checked } ) }
					/>
				</div>
				<div>
					<Checkbox
						label="Notify assignees"
						checked={ values.subtasks }
						onChange={ ( event ) => setValues( { ...values, subtasks: event.target.checked } ) }
					/>
				</div>
				<div>
					<Checkbox label="Archived (disabled)" checked={ values.archived } disabled onChange={ () => {} } />
				</div>
				<fieldset style={ { border: 0, margin: '12px 0 0', padding: 0 } }>
					<legend>Schedule mode</legend>
					<Radio
						label="Fixed dates"
						name="schedule-mode"
						value="fixed"
						checked={ mode === 'fixed' }
						onChange={ () => setMode( 'fixed' ) }
					/>
					<Radio
						label="Dynamic dates"
						name="schedule-mode"
						value="dynamic"
						checked={ mode === 'dynamic' }
						onChange={ () => setMode( 'dynamic' ) }
					/>
					<Radio label="Recurring (disabled)" name="schedule-mode" value="recurring" disabled onChange={ () => {} } />
				</fieldset>
				<p role="status">Mode: { mode }</p>
			</Section>

			<Section title="Former bare-button patterns">
				<GanttToolbar
					collapsedIds={ new Set() }
					onCollapseToggle={ () => {} }
					onCompletedChange={ setShowCompleted }
					onScroll={ () => {} }
					onToday={ () => {} }
					onZoomChange={ setZoom }
					showCompleted={ showCompleted }
					todayIsVisible
					zoom={ zoom }
					isViewportExpanded={ false }
					onViewportToggle={ () => {} }
				/>
				<ul className="pandat69-note-list">
					<li>
						<button type="button" className="pandat69-note-list-button" aria-current="true">
							<span className="pandat69-note-list-title">Example note</span>
						</button>
					</li>
				</ul>
				<section className="pandat69-checklist">
					<div className="pandat69-checklist-actions">
						<Button variant="quiet" size="sm" iconOnly label="Move up" icon={ <Icon name="arrow-up" size={ 15 } /> } />
					</div>
				</section>
				<div className="pandat69-project-flow">
					<div className="pandat69-flow-toolbar">
						<Button className="pandat69-flow-button">Arrange</Button>
					</div>
				</div>
				<details className="pandat69-work-unresolved-preview" open>
					<summary>Review completions</summary>
					<ul>
						<li>
							<Button variant="quiet" size="sm" className="pandat69-work-unresolved-link">Example task</Button>
						</li>
					</ul>
				</details>
				<div className="pandat69-note-reference-results">
					<button type="button" className="pandat69-note-reference-button">Referenced note</button>
				</div>
			</Section>

			<Section title="Touch targets">
				<div data-pandatask-touch="true">
					<SegmentedControl
						ariaLabel="Density"
						value={ size }
						onChange={ setSize }
						options={ [
							{ value: 'comfortable', label: 'Comfortable' },
							{ value: 'compact', label: 'Compact' },
						] }
					/>
				</div>
			</Section>
		</main>
	);
};

createRoot( document.getElementById( 'root' ) ).render( <Fixture /> );
