import assert from 'node:assert/strict';
import test from 'node:test';
import { getCompleteTaskCollection } from '../src/api/taskCollection.ts';

const tasks = ( count ) => Array.from( { length: count }, ( _, index ) => ( {
	id: index + 1,
	name: `Task ${ index + 1 }`,
	description: `<p>Original ${ index + 1 }</p>`,
	parent_task_id: index === 500 ? 500 : null,
} ) );

const page = ( rows, offset = 0, limit = 500 ) => {
	const selected = rows.slice( offset, offset + limit );
	const hasMore = rows.length > offset + limit;
	return {
		tasks: selected,
		pagination: {
			limit, offset, returned: selected.length, has_more: hasMore,
			next_offset: hasMore ? offset + limit : null,
		},
	};
};

for ( const count of [ 0, 17, 500, 501, 1000, 1023 ] ) {
	test( `reads all ${ count } tasks with no terminal probe`, async () => {
		const rows = tasks( count );
		const requests = [];
		const params = new URLSearchParams( {
			search: 'a & b', sort: 'created_at_desc', status_filter: 'review',
			project_filter: '3', private_only: 'true', assigned_to_me: 'true',
			archived: '1', task_type_filter: 'bug', include_templates: 'true',
			fields: 'id,name,description,parent_task_id',
		} );
		const original = params.toString();
		const controller = new AbortController();
		const result = await getCompleteTaskCollection( {
			get: async ( path, config ) => {
				assert.equal( path, 'boards/user_8/tasks' );
				assert.equal( config.signal, controller.signal );
				for ( const [ key, value ] of params ) {
					assert.equal( config.params.get( key ), value );
				}
				assert.equal( config.params.get( 'limit' ), '500' );
				const offset = Number( config.params.get( 'offset' ) );
				requests.push( offset );
				return page( rows, offset );
			},
		}, 'boards/user_8/tasks', params, controller.signal );
		assert.deepEqual( result, rows );
		assert.deepEqual( requests, Array.from(
			{ length: Math.max( 1, Math.ceil( count / 500 ) ) },
			( _, index ) => index * 500
		) );
		assert.equal( params.toString(), original );
		if ( count > 500 ) {
			assert.equal( result[ 500 ].parent_task_id, result[ 499 ].id );
		}
	} );
}

test( 'retains a legacy first page without pagination metadata', async () => {
	const rows = tasks( 17 );
	assert.deepEqual( await getCompleteTaskCollection( {
		get: async () => ( { tasks: rows } ),
	}, 'boards/group_3/tasks', new URLSearchParams() ), rows );
} );

test( 'tolerates a duplicate ID within a page instead of throwing', async () => {
	const rows = tasks( 501 );
	const result = await getCompleteTaskCollection( {
		get: async ( _, { params } ) => {
			const offset = Number( params.get( 'offset' ) );
			const pageResult = page( rows, offset );
			if ( offset === 0 ) {
				pageResult.tasks[ 1 ] = pageResult.tasks[ 0 ];
			}
			return pageResult;
		},
	}, 'boards/group_3/tasks', new URLSearchParams() );
	const ids = result.map( ( task ) => task.id );
	assert.equal( new Set( ids ).size, ids.length );
	assert.equal( ids.filter( ( id ) => id === 1 ).length, 1 );
} );

test( 'rejects a later HTTP failure instead of resolving a partial collection', async () => {
	let requests = 0;
	await assert.rejects( getCompleteTaskCollection( {
		get: async () => {
			if ( requests++ ) {
				throw Error( 'Second page unavailable' );
			}
			return page( tasks( 501 ) );
		},
	}, 'boards/group_3/tasks', new URLSearchParams() ), /Second page unavailable/ );
	assert.equal( requests, 2 );
} );

for ( const [ name, change ] of [
	[ 'a repeated offset', ( result ) => { result.pagination.next_offset = 0; } ],
	[ 'a missing page', ( result ) => { result.pagination.next_offset = 1000; } ],
	[ 'a mismatched count', ( result ) => { result.pagination.returned = 499; } ],
	[ 'an oversized page', ( result ) => { result.tasks.push( { id: 9000 } ); } ],
	[ 'a non-boolean continuation', ( result ) => { result.pagination.has_more = 'false'; } ],
	[ 'a missing ID', ( result ) => { result.tasks[ 0 ] = {}; } ],
] ) {
	test( `rejects ${ name } before another request`, async () => {
		let requests = 0;
		await assert.rejects( getCompleteTaskCollection( {
			get: async () => {
				requests++;
				const result = page( tasks( 501 ) );
				change( result );
				return result;
			},
		}, 'boards/group_3/tasks', new URLSearchParams() ), /loaded completely/ );
		assert.equal( requests, 1 );
	} );
}

for ( const mode of [ 'missing metadata', 'wrong offset' ] ) {
	test( `rejects ${ mode } in a later page`, async () => {
		const rows = tasks( 501 );
		await assert.rejects( getCompleteTaskCollection( {
			get: async ( _, { params } ) => {
				const offset = Number( params.get( 'offset' ) );
				const result = page( rows, offset );
				if ( offset ) {
					if ( mode === 'missing metadata' ) delete result.pagination;
					if ( mode === 'wrong offset' ) result.pagination.offset = 0;
				}
				return result;
			},
		}, 'boards/group_3/tasks', new URLSearchParams() ), /loaded completely/ );
	} );
}

test( 'tolerates a repeated task in a later page', async () => {
	const rows = tasks( 501 );
	const result = await getCompleteTaskCollection( {
		get: async ( _, { params } ) => {
			const offset = Number( params.get( 'offset' ) );
			const pageResult = page( rows, offset );
			if ( offset ) {
				pageResult.tasks[ 0 ] = rows[ 0 ];
			}
			return pageResult;
		},
	}, 'boards/group_3/tasks', new URLSearchParams() );
	const ids = result.map( ( task ) => task.id );
	assert.equal( ids.filter( ( id ) => id === 1 ).length, 1 );
	assert.equal( new Set( ids ).size, ids.length );
} );

test( 'cancellation after a page prevents continuation and a partial result', async () => {
	const controller = new AbortController();
	let requests = 0;
	await assert.rejects( getCompleteTaskCollection( {
		get: async () => {
			requests++;
			controller.abort();
			return page( tasks( 501 ) );
		},
	}, 'boards/user_8/tasks', new URLSearchParams(), controller.signal ),
	( error ) => error.name === 'AbortError' );
	assert.equal( requests, 1 );
} );
