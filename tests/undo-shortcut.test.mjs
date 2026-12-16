import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
	deepestActiveElement,
	elementIsEditable,
	eventTargetIsEditable,
	undoKeyMatches,
} from '../src/utils/undoShortcut.js';

// Item 1: the letter Z first (AZERTY and Dvorak put it on another
// physical key), the US Z position only for a non-Latin letter.
test('undoKeyMatches fires for the letter z on any physical key', () => {
	assert.equal( undoKeyMatches( 'z', 'KeyZ' ), true );
	assert.equal( undoKeyMatches( 'Z', 'KeyZ' ), true );
	// AZERTY: Z sits where US keyboards have W.
	assert.equal( undoKeyMatches( 'z', 'KeyW' ), true );
	// Dvorak: Z is reached on a different code again.
	assert.equal( undoKeyMatches( 'z', 'Slash' ), true );
});

test('undoKeyMatches falls back to KeyZ for a non-Latin letter', () => {
	// Cyrillic, Greek and Hebrew layouts have no Latin Z keycap: the
	// physical Z position produces a letter of their own alphabet.
	assert.equal( undoKeyMatches( 'я', 'KeyZ' ), true );
	assert.equal( undoKeyMatches( 'ζ', 'KeyZ' ), true );
	assert.equal( undoKeyMatches( 'ז', 'KeyZ' ), true );
});

test('undoKeyMatches does not fire for a Latin letter other than z', () => {
	// AZERTY puts W on the US Z position: pressing it types w.
	assert.equal( undoKeyMatches( 'w', 'KeyZ' ), false );
	assert.equal( undoKeyMatches( 'x', 'KeyZ' ), false );
});

test('undoKeyMatches does not fire for punctuation on KeyZ', () => {
	// Dvorak puts a semicolon on the US Z position: it stays a semicolon.
	assert.equal( undoKeyMatches( ';', 'KeyZ' ), false );
	assert.equal( undoKeyMatches( ',', 'KeyZ' ), false );
});

test('undoKeyMatches does not fire without the falling-back letter or key', () => {
	assert.equal( undoKeyMatches( 'я', 'KeyW' ), false );
	assert.equal( undoKeyMatches( 'a', 'KeyA' ), false );
	assert.equal( undoKeyMatches( 'Dead', 'KeyZ' ), false );
	assert.equal( undoKeyMatches( '', 'KeyZ' ), false );
	assert.equal( undoKeyMatches( undefined, 'KeyZ' ), false );
	assert.equal( undoKeyMatches( 'z', undefined ), true );
});

// Item 2: a field inside a host page's shadow root. Fakes carry only the
// surface the helpers use: closest(), isContentEditable, shadowRoot.
const editableElement = {
	isContentEditable: false,
	closest: ( selector ) => ( selector.includes( 'input' ) ? editableElement : null ),
};
const plainElement = {
	isContentEditable: false,
	closest: () => null,
};

test('elementIsEditable recognises fields and contenteditable, not plain controls', () => {
	assert.equal( elementIsEditable( editableElement ), true );
	assert.equal( elementIsEditable( { isContentEditable: true, closest: () => null } ), true );
	assert.equal( elementIsEditable( plainElement ), false );
	assert.equal( elementIsEditable( null ), false );
});

test('deepestActiveElement walks through open shadow roots', () => {
	const inner = { shadowRoot: null };
	const middle = { shadowRoot: { activeElement: inner } };
	const host = { shadowRoot: { activeElement: middle } };
	const ownerDocument = { activeElement: host };
	assert.equal( deepestActiveElement( ownerDocument ), inner );
	assert.equal( deepestActiveElement( { activeElement: plainElement } ), plainElement );
	assert.equal( deepestActiveElement( {} ), null );
	assert.equal( deepestActiveElement( null ), null );
});

test('eventTargetIsEditable uses the composed path before the retargeted host', () => {
	const host = { closest: () => null, shadowRoot: { activeElement: plainElement } };
	const event = {
		target: host,
		composedPath: () => [ editableElement, host ],
	};
	assert.equal( eventTargetIsEditable( event, { activeElement: host } ), true );
});

test('eventTargetIsEditable reaches the field through the shadow host', () => {
	const host = {
		closest: () => null,
		shadowRoot: { activeElement: editableElement },
	};
	// No composed path (an event dispatched without one): the deepest
	// active element still finds the field behind the host.
	assert.equal(
		eventTargetIsEditable( { target: host }, { activeElement: host } ),
		true
	);
});

test('eventTargetIsEditable stays false outside fields, shadow or not', () => {
	const host = { closest: () => null, shadowRoot: { activeElement: plainElement } };
	assert.equal(
		eventTargetIsEditable(
			{ target: host, composedPath: () => [ plainElement, host ] },
			{ activeElement: host }
		),
		false
	);
	assert.equal(
		eventTargetIsEditable( { target: plainElement }, { activeElement: plainElement } ),
		false
	);
});
