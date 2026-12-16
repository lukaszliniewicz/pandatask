import assert from 'node:assert/strict';
import test from 'node:test';
import { buildProjectFlowModel } from '../src/projectWorkspaceModel.mjs';
import { copyFlowPresentation, createFlowEditor, flowEditorReducer, flowPresentationsEqual, getFlowEdges, getFlowPositions, flowGroupHeight } from '../src/projectFlowCanvasModel.mjs';
const tasks = [
	{ workspace_key: 'root', name: 'Root', status: 'pending' },
	{ workspace_key: 'child', name: 'Child', parent_workspace_key: 'root', status: 'done' },
	{ workspace_key: 'grandchild', name: 'Grandchild', parent_workspace_key: 'child', status: 'pending' },
	{ workspace_key: 'other', name: 'Other', status: 'pending' },
	{ workspace_key: 'target', name: 'Target', parent_workspace_key: 'other', status: 'pending' },
].map( ( task ) => ( { ...task, visible_in_visuals: true, origin: 'native' } ) );
const dependencies = [ [ 'child', 'target' ], [ 'grandchild', 'target' ], [ 'child', 'grandchild' ] ].map( ( [ predecessor_key, successor_key ] ) => ( { predecessor_key, successor_key } ) );
const model = buildProjectFlowModel( tasks, dependencies );

test( 'collapsed edges retain every canonical subtask relation, including internal dependencies', () => {
	const compact = getFlowEdges( model, 'compact' );
	assert.equal( compact.length, 2 );
	const cross = compact.find( ( edge ) => edge.source !== edge.target );
	assert.equal( cross.sourceHandle, 'out:root' );
	assert.equal( cross.targetHandle, 'in:other' );
	assert.deepEqual( cross.data.relations.map( ( relation ) => [ relation.from, relation.to ] ).sort(), [ [ 'child', 'target' ], [ 'grandchild', 'target' ] ] );
	const internal = compact.find( ( edge ) => edge.source === edge.target );
	assert.equal( internal.targetHandle, 'within:root' );
	assert.equal( internal.data.relations[ 0 ].to, 'grandchild' );
	const expanded = getFlowEdges( model, 'compact', { root: true, other: true } );
	assert.equal( expanded.length, 3 );
	assert.ok( expanded.some( ( edge ) => edge.sourceHandle === 'out:child' && edge.targetHandle === 'in:target' ) );
	assert.ok( expanded.some( ( edge ) => edge.sourceHandle === 'out:child' && edge.targetHandle === 'within:grandchild' ) );
	assert.deepEqual( getFlowEdges( model, 'expanded' ), expanded );
} );

test( 'new task groups use free space without disturbing the saved arrangement', () => {
	const saved = copyFlowPresentation( { positions: { root: { x: 36, y: 36 } } } );
	const withNew = buildProjectFlowModel( [ ...tasks, { workspace_key: 'new', name: 'New', visible_in_visuals: true } ], dependencies );
	const result = getFlowPositions( withNew, saved );
	assert.deepEqual( result.root, saved.positions.root );
	const rootHeight = flowGroupHeight( model.groups.find( ( group ) => group.key === 'root' ), true );
	assert.ok( result.new.x >= result.root.x + 300 || result.new.y >= result.root.y + rootHeight + 24 );
	assert.equal( Object.keys( result ).length, 3 );
	assert.deepEqual( saved.positions, { root: { x: 36, y: 36 } } );
} );

test( 'explicit auto-arrange ignores manual positions; reload respects them and negative coordinates', () => {
	const layout = copyFlowPresentation( { density: 'compact', positions: { root: { x: -300, y: -160 }, other: { x: 1500, y: 300 } }, accents: { root: 'teal' } } );
	assert.deepEqual( getFlowPositions( model, layout ), layout.positions );
	assert.notDeepEqual( getFlowPositions( model, layout, false ), layout.positions );
	assert.deepEqual( getFlowPositions( model, layout, false ), getFlowPositions( model, copyFlowPresentation( { density: 'compact' } ) ) );
} );

test( 'one undo reverses a full drag and redo restores it, without changing the saved baseline', () => {
	const layout = copyFlowPresentation( { positions: { root: { x: 0, y: 0 } } } );
	let state = flowEditorReducer( createFlowEditor(), { type: 'start', layout, revision: 7 } );
	state = flowEditorReducer( state, { type: 'drag-start' } );
	for ( const x of [ 16, 32, 48 ] ) state = flowEditorReducer( state, { type: 'move', positions: { root: { x, y: 0 } } } );
	state = flowEditorReducer( state, { type: 'drag-end' } );
	assert.equal( state.past.length, 1 );
	assert.deepEqual( state.baseline, layout );
	state = flowEditorReducer( state, { type: 'undo' } );
	assert.deepEqual( state.present, layout );
	state = flowEditorReducer( state, { type: 'redo' } );
	assert.equal( state.present.positions.root.x, 48 );
	assert.equal( state.revision, 7 );
} );

test( 'a new presentation edit after undo clears redo; inactive viewers cannot create layout edits', () => {
	let state = createFlowEditor();
	assert.equal( flowEditorReducer( state, { type: 'move', positions: { root: { x: 12, y: 12 } } } ), state );
	state = flowEditorReducer( state, { type: 'start', layout: {}, revision: 0 } );
	state = flowEditorReducer( state, { type: 'change', presentation: copyFlowPresentation( { density: 'compact' } ) } );
	state = flowEditorReducer( state, { type: 'undo' } );
	state = flowEditorReducer( state, { type: 'change', presentation: copyFlowPresentation( { accents: { root: 'blue' } } ) } );
	assert.equal( state.future.length, 0 );
	assert.equal( state.present.density, 'expanded' );
	assert.deepEqual( state.present.accents, { root: 'blue' } );
	assert.equal( flowEditorReducer( state, { type: 'stop' } ).active, false );
} );

test( 'presentation equality ignores map ordering and detects changes in coordinates, density, and accents', () => {
	const a = copyFlowPresentation( { positions: { root: { x: 3, y: 4 }, other: { x: 5, y: 6 } }, accents: { root: 'blue' } } );
	const b = copyFlowPresentation( { positions: { other: { x: 5, y: 6 }, root: { x: 3, y: 4 } }, accents: { root: 'blue' } } );
	assert.ok( flowPresentationsEqual( a, b ) );
	b.positions.root.x = 0;
	assert.ok( ! flowPresentationsEqual( a, b ) );
	assert.equal( a.positions.root.x, 3 );
	assert.ok( ! flowPresentationsEqual( a, { ...a, density: 'compact' } ) );
	assert.ok( ! flowPresentationsEqual( a, { ...a, accents: {} } ) );
} );
