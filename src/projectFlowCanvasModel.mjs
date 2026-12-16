import { __ } from '@wordpress/i18n';

export const FLOW_CARD_WIDTH = 300;
export const FLOW_HEADER_HEIGHT = 132;
export const FLOW_CHILD_HEIGHT = 44;
export const FLOW_POSITION_LIMIT = 100000;
export const FLOW_ACCENTS = [
	{ value: 'default', label: __( 'Neutral', 'pandatask' ) },
	{ value: 'blue', label: __( 'Blue', 'pandatask' ) },
	{ value: 'violet', label: __( 'Violet', 'pandatask' ) },
	{ value: 'teal', label: __( 'Teal', 'pandatask' ) },
	{ value: 'amber', label: __( 'Amber', 'pandatask' ) },
	{ value: 'rose', label: __( 'Rose', 'pandatask' ) },
];

export const copyFlowPresentation = ( layout = {} ) => ( {
	density: layout.density === 'compact' ? 'compact' : 'expanded',
	positions: Object.fromEntries(
		Object.entries( layout.positions || {} ).map( ( [ key, position ] ) => [
			key,
			{ x: position.x, y: position.y },
		] )
	),
	accents: { ...layout.accents },
} );

export const flowPresentationsEqual = ( left, right ) => {
	if ( left.density !== right.density ) {
		return false;
	}
	for ( const field of [ 'positions', 'accents' ] ) {
		const keys = Object.keys( left[ field ] );
		if ( keys.length !== Object.keys( right[ field ] ).length ) {
			return false;
		}
		for ( const key of keys ) {
			const a = left[ field ][ key ];
			const b = right[ field ][ key ];
			if (
				field === 'positions'
					? ! b || a.x !== b.x || a.y !== b.y
					: a !== b
			) {
				return false;
			}
		}
	}
	return true;
};

export const flowGroupIsExpanded = ( key, density, overrides = {} ) =>
	overrides[ key ] ?? density !== 'compact';

export const flowGroupHeight = ( group, expanded ) =>
	FLOW_HEADER_HEIGHT +
	( expanded
		? Math.max( 0, group.members.length - 1 ) * FLOW_CHILD_HEIGHT
		: 0 );

// Keep saved positions fixed; place new groups in free space without moving them.
export const getFlowPositions = ( model, presentation, useSaved = true ) => {
	const positions = {};
	const occupied = [];
	const heights = new Map(
		model.groups.map( ( group ) => [
			group.key,
			flowGroupHeight( group, presentation.density !== 'compact' ),
		] )
	);
	const record = ( group, position ) => {
		positions[ group.key ] = { ...position };
		occupied.push( {
			...position,
			width: FLOW_CARD_WIDTH,
			height: heights.get( group.key ),
		} );
	};
	if ( useSaved ) {
		for ( const group of model.groups ) {
			const saved = presentation.positions[ group.key ];
			if (
				saved &&
				Number.isFinite( saved.x ) &&
				Number.isFinite( saved.y )
			) {
				record( group, saved );
			}
		}
	}
	const columns = new Map();
	for ( const group of model.groups ) {
		const x = group.x;
		let y = columns.get( x ) || 36;
		columns.set( x, y + heights.get( group.key ) + 48 );
		if ( positions[ group.key ] ) {
			continue;
		}
		let collision;
		do {
			collision = occupied.find(
				( box ) =>
					x < box.x + box.width + 24 &&
					x + FLOW_CARD_WIDTH + 24 > box.x &&
					y < box.y + box.height + 24 &&
					y + heights.get( group.key ) + 24 > box.y
			);
			if ( collision ) {
				y = collision.y + collision.height + 48;
			}
		} while ( collision );
		record( group, { x, y } );
	}
	return positions;
};

// Edges retain their canonical task endpoints even when their handles collapse.
export const getFlowEdges = ( model, density, expansion = {} ) => {
	const groups = new Map(
		model.groups.map( ( group ) => [ group.key, group ] )
	);
	const tasks = new Map( model.nodes.map( ( node ) => [ node.key, node ] ) );
	const edges = new Map();
	for ( const edge of model.edges ) {
		const from = tasks.get( edge.from );
		const to = tasks.get( edge.to );
		if ( ! from || ! to ) {
			continue;
		}
		const source = from.groupKey;
		const target = to.groupKey;
		const sourceExpanded = flowGroupIsExpanded(
			source,
			density,
			expansion
		);
		const targetExpanded = flowGroupIsExpanded(
			target,
			density,
			expansion
		);
		const sourceKey = sourceExpanded ? from.key : groups.get( source ).key;
		const targetKey = targetExpanded ? to.key : groups.get( target ).key;
		const sourceHandle = `out:${ sourceKey }`;
		const targetHandle = `${
			source === target ? 'within' : 'in'
		}:${ targetKey }`;
		const id = `${ source }/${ sourceHandle }/${ target }/${ targetHandle }`;
		if ( ! edges.has( id ) ) {
			edges.set( id, {
				id,
				source,
				target,
				sourceHandle,
				targetHandle,
				type: 'projectDependency',
				data: { withinGroup: source === target, relations: [] },
			} );
		}
		edges.get( id ).data.relations.push( {
			id: edge.id,
			from: from.key,
			to: to.key,
			fromTask: from.task,
			toTask: to.task,
		} );
	}
	return [ ...edges.values() ];
};

export const createFlowEditor = () => ( {
	active: false,
	revision: 0,
	present: copyFlowPresentation(),
	baseline: copyFlowPresentation(),
	past: [],
	future: [],
	dragBefore: null,
} );

const commitPresentation = ( state, present ) =>
	flowPresentationsEqual( state.present, present )
		? state
		: {
				...state,
				present,
				past: [ ...state.past, state.present ].slice( -50 ),
				future: [],
				dragBefore: null,
			};

export const flowEditorReducer = ( state, action ) => {
	if ( action.type === 'start' ) {
		const present = copyFlowPresentation( action.layout );
		return {
			...createFlowEditor(),
			active: true,
			revision: action.revision,
			present,
			baseline: copyFlowPresentation( action.baseline || present ),
		};
	}
	if ( action.type === 'stop' ) {
		return createFlowEditor();
	}
	if ( ! state.active ) {
		return state;
	}
	switch ( action.type ) {
		case 'change':
			return commitPresentation( state, action.presentation );
		case 'drag-start':
			return { ...state, dragBefore: state.present };
		case 'move': {
			const present = {
				...state.present,
				positions: { ...state.present.positions, ...action.positions },
			};
			return state.dragBefore
				? { ...state, present }
				: commitPresentation( state, present );
		}
		case 'drag-end':
			return state.dragBefore &&
				! flowPresentationsEqual( state.dragBefore, state.present )
				? {
						...state,
						past: [ ...state.past, state.dragBefore ].slice( -50 ),
						future: [],
						dragBefore: null,
					}
				: { ...state, dragBefore: null };
		case 'undo':
			return state.past.length
				? {
						...state,
						present: state.past.at( -1 ),
						past: state.past.slice( 0, -1 ),
						future: [ state.present, ...state.future ],
						dragBefore: null,
					}
				: state;
		case 'redo':
			return state.future.length
				? {
						...state,
						present: state.future[ 0 ],
						past: [ ...state.past, state.present ],
						future: state.future.slice( 1 ),
						dragBefore: null,
					}
				: state;
		default:
			return state;
	}
};
