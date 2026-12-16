import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { createRandomId } from '../src/utils/randomId.js';
import { readNoteImage } from '../src/notes/captureNote.mjs';

const UUID_V4 =
	/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/;

// globalThis.crypto is a getter-only global in Node, so a test that
// simulates a plain HTTP origin (no randomUUID) has to replace it with
// defineProperty and put the original descriptor back afterwards.
const replaceCrypto = ( value ) => {
	const descriptor = Object.getOwnPropertyDescriptor( globalThis, 'crypto' );
	Object.defineProperty( globalThis, 'crypto', {
		configurable: true,
		value,
	} );
	return () => {
		if ( descriptor ) {
			Object.defineProperty( globalThis, 'crypto', descriptor );
		}
	};
};

test( 'createRandomId returns unique version 4 UUIDs when randomUUID exists', () => {
	const ids = new Set(
		Array.from( { length: 100 }, () => createRandomId() )
	);
	assert.equal( ids.size, 100 );
	for ( const id of ids ) {
		assert.match( id, UUID_V4 );
	}
} );

test( 'createRandomId falls back to getRandomValues on a plain HTTP origin', () => {
	const original = globalThis.crypto;
	const restore = replaceCrypto( {
		getRandomValues: original.getRandomValues.bind( original ),
	} );
	try {
		const ids = new Set(
			Array.from( { length: 100 }, () => createRandomId() )
		);
		assert.equal( ids.size, 100 );
		for ( const id of ids ) {
			assert.match( id, UUID_V4 );
		}
	} finally {
		restore();
	}
} );

test( 'the fallback stamps the version and variant bits', () => {
	const restore = replaceCrypto( {
		getRandomValues: ( bytes ) => bytes.fill( 0xff ),
	} );
	try {
		assert.equal(
			createRandomId(),
			'ffffffff-ffff-4fff-bfff-ffffffffffff'
		);
	} finally {
		restore();
	}
} );

test( 'createRandomId refuses to invent a predictable ID without crypto', () => {
	const restore = replaceCrypto( undefined );
	try {
		assert.throws( () => createRandomId(), /secure random ID/ );
	} finally {
		restore();
	}
} );

test( 'readNoteImage resolves over plain HTTP, where the form used to hang', async () => {
	const originalCrypto = globalThis.crypto;
	const restoreCrypto = replaceCrypto( {
		getRandomValues: originalCrypto.getRandomValues.bind( originalCrypto ),
	} );
	const fileReaderDescriptor = Object.getOwnPropertyDescriptor(
		globalThis,
		'FileReader'
	);
	globalThis.FileReader = class {
		readAsDataURL() {
			this.result = 'data:image/png;base64,AAAA';
			this.onload();
		}
	};
	try {
		const asset = await readNoteImage( {
			type: 'image/png',
			size: 3,
			name: 'shot.png',
		} );
		assert.match( asset.asset_capture_id, UUID_V4 );
		assert.equal( asset.filename, 'shot.png' );
		assert.equal( asset.content_base64, 'AAAA' );
	} finally {
		restoreCrypto();
		if ( fileReaderDescriptor ) {
			Object.defineProperty( globalThis, 'FileReader', fileReaderDescriptor );
		} else {
			delete globalThis.FileReader;
		}
	}
} );

test( 'no listed call site calls crypto.randomUUID directly', () => {
	const root = new URL( '..', import.meta.url );
	const files = [
		'src/components/notes/NoteForm.jsx',
		'src/components/notes/NoteAssets.jsx',
		'src/components/notes/NotePublication.jsx',
		'src/components/notes/NoteTaskAction.jsx',
		'src/components/task-detail/TaskChecklist.jsx',
		'src/notes/captureNote.mjs',
	];
	for ( const file of files ) {
		const source = readFileSync( new URL( file, root ), 'utf8' );
		assert.doesNotMatch(
			source,
			/crypto\.randomUUID\s*\(/,
			`${ file } must use createRandomId so plain HTTP origins work.`
		);
		assert.match(
			source,
			/createRandomId/,
			`${ file } should use the shared createRandomId helper.`
		);
	}
} );
