import test from 'node:test';
import assert from 'node:assert/strict';
import { mayReadPrivateNote } from '../src/privateNoteModel.mjs';

const task = { creator_id: 3, assigned_user_ids: [ 5, '6' ], supervisor_user_ids: [ 7 ] };

test( 'the creator, assignees and supervisors may ask for the working note', () => {
	assert.equal( mayReadPrivateNote( task, 3 ), true );
	assert.equal( mayReadPrivateNote( task, '5' ), true );
	assert.equal( mayReadPrivateNote( task, 6 ), true );
	assert.equal( mayReadPrivateNote( task, 7 ), true );
} );

test( 'anyone else is not asked about, since the server always refuses them', () => {
	assert.equal( mayReadPrivateNote( task, 9 ), false );
} );

test( 'missing fields or no member mean the server decides', () => {
	assert.equal( mayReadPrivateNote( {}, 9 ), true );
	assert.equal( mayReadPrivateNote( { creator_id: 3, assigned_user_ids: [] }, 9 ), true );
	assert.equal( mayReadPrivateNote( task, undefined ), true );
	assert.equal( mayReadPrivateNote( task, 0 ), true );
} );
