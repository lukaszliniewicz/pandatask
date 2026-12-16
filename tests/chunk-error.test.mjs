import assert from 'node:assert/strict';
import test from 'node:test';
import { isChunkLoadError } from '../src/utils/chunkError.js';

test( 'a webpack script chunk failure is a chunk load error', () => {
	const error = new Error( 'Loading chunk 123 failed.' );
	error.name = 'ChunkLoadError';
	error.type = 'missing';
	error.request = 'https://example.test/chunk.js?ver=abc';
	assert.equal( isChunkLoadError( error ), true );
} );

test( 'a webpack CSS chunk failure is a chunk load error', () => {
	const error = new Error( 'Loading CSS chunk 456 failed.' );
	error.name = 'ChunkLoadError';
	error.code = 'CSS_CHUNK_LOAD_FAILED';
	error.type = 'error';
	error.request = 'https://example.test/456.1234abcd.css';
	assert.equal( isChunkLoadError( error ), true );
} );

test( 'the CSS failure code alone is enough', () => {
	assert.equal( isChunkLoadError( { code: 'CSS_CHUNK_LOAD_FAILED' } ), true );
} );

test( 'ordinary render errors are not chunk load errors', () => {
	assert.equal( isChunkLoadError( new Error( 'Render blew up' ) ), false );
	assert.equal( isChunkLoadError( new TypeError( 'x is not a function' ) ), false );
	assert.equal( isChunkLoadError( { name: 'ChunkLoadErrorish' } ), false );
} );

test( 'non-objects are not chunk load errors', () => {
	assert.equal( isChunkLoadError( null ), false );
	assert.equal( isChunkLoadError( undefined ), false );
	assert.equal( isChunkLoadError( 'ChunkLoadError' ), false );
} );
