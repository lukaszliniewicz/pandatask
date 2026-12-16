import assert from 'node:assert/strict';
import test from 'node:test';
import { getCompleteTaskCollection } from '../src/api/taskCollection.ts';

// Server side of the declared cursor shape, implemented here as a stub:
// request `cursor` (opaque base64url JSON) and `limit`; response
// pagination carries `next_cursor` (string) while `has_more` is true and
// null afterwards. Rows are ordered created_at DESC, id DESC.
const encodeCursor = ( task ) => Buffer.from( JSON.stringify( {
	v: 1,
	s: 'created_at',
	o: 'DESC',
	k: [ task.created_at ],
	id: task.id,
} ) ).toString( 'base64url' );

const makeRows = ( count ) => Array.from( { length: count }, ( _, index ) => {
	const id = index + 1;
	return {
		id,
		name: `Task ${ id }`,
		created_at: new Date( Date.UTC( 2026, 0, 1, 0, 0, 0 ) + ( count - id ) * 60000 )
			.toISOString().slice( 0, 19 ).replace( 'T', ' ' ),
	};
} );

const cursorPage = ( rows, params, limit = 500 ) => {
	let eligible = rows;
	const rawCursor = params.get( 'cursor' );
	if ( rawCursor ) {
		const cursor = JSON.parse( Buffer.from( rawCursor, 'base64url' ).toString() );
		eligible = rows.filter( ( row ) =>
			row.created_at < cursor.k[ 0 ] ||
			( row.created_at === cursor.k[ 0 ] && row.id < cursor.id ) );
	} else {
		const offset = Number( params.get( 'offset' ) || 0 );
		eligible = rows.slice( offset );
	}
	const selected = eligible.slice( 0, limit );
	const hasMore = eligible.length > limit;
	return {
		tasks: selected,
		pagination: {
			limit,
			offset: Number( params.get( 'offset' ) || 0 ),
			returned: selected.length,
			has_more: hasMore,
			next_offset: hasMore ? Number( params.get( 'offset' ) || 0 ) + limit : null,
			next_cursor: hasMore ? encodeCursor( selected[ selected.length - 1 ] ) : null,
		},
	};
};

test( 'pages 1050 tasks by cursor with a concurrent insert, each task once', async () => {
	const rows = makeRows( 1050 );
	const requests = [];
	let inserted = false;
	const result = await getCompleteTaskCollection( {
		get: async ( _, { params } ) => {
			const limit = Number( params.get( 'limit' ) );
			requests.push( {
				cursor: params.get( 'cursor' ),
				offset: params.get( 'offset' ),
				limit,
			} );
			const pageResult = cursorPage( rows, params, limit );
			if ( ! inserted ) {
				inserted = true;
				rows.unshift( {
					id: 1051,
					name: 'Inserted during paging',
					created_at: '2026-06-01 00:00:00',
				} );
			}
			return pageResult;
		},
	}, 'boards/group_3/tasks', new URLSearchParams() );

	const ids = result.map( ( task ) => task.id );
	assert.deepEqual( ids, Array.from( { length: 1050 }, ( _, index ) => index + 1 ) );
	assert.equal( new Set( ids ).size, 1050 );
	assert.equal( requests.length, 3 );
	assert.equal( requests[ 0 ].cursor, null );
	assert.equal( requests[ 0 ].offset, '0' );
	assert.ok( requests[ 1 ].cursor );
	assert.equal( requests[ 1 ].offset, null );
	assert.ok( requests[ 2 ].cursor );
	assert.notEqual( requests[ 1 ].cursor, requests[ 2 ].cursor );
} );

test( 'falls back to offset paging when no cursor is returned', async () => {
	const rows = makeRows( 501 );
	const offsets = [];
	const result = await getCompleteTaskCollection( {
		get: async ( _, { params } ) => {
			const offset = Number( params.get( 'offset' ) );
			offsets.push( offset );
			const selected = rows.slice( offset, offset + 500 );
			const hasMore = rows.length > offset + 500;
			return {
				tasks: selected,
				pagination: {
					limit: 500,
					offset,
					returned: selected.length,
					has_more: hasMore,
					next_offset: hasMore ? offset + 500 : null,
				},
			};
		},
	}, 'boards/group_3/tasks', new URLSearchParams() );
	assert.deepEqual( result.map( ( task ) => task.id ), rows.map( ( row ) => row.id ) );
	assert.deepEqual( offsets, [ 0, 500 ] );
} );

test( 'rejects a stalled cursor instead of looping', async () => {
	const rows = makeRows( 1001 );
	await assert.rejects( getCompleteTaskCollection( {
		get: async ( _, { params } ) => {
			const pageResult = cursorPage( rows, params, 500 );
			if ( params.get( 'cursor' ) && pageResult.pagination.next_cursor ) {
				pageResult.pagination.next_cursor = params.get( 'cursor' );
			}
			return pageResult;
		},
	}, 'boards/group_3/tasks', new URLSearchParams() ), /loaded completely/ );
} );

test( 'rejects a malformed cursor value from the server', async () => {
	const rows = makeRows( 501 );
	await assert.rejects( getCompleteTaskCollection( {
		get: async ( _, { params } ) => {
			const pageResult = cursorPage( rows, params, 500 );
			if ( pageResult.pagination.next_cursor ) {
				pageResult.pagination.next_cursor = 42;
			}
			return pageResult;
		},
	}, 'boards/group_3/tasks', new URLSearchParams() ), /loaded completely/ );
} );
