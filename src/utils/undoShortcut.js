// The Undo shortcut key, and whether the member is typing in a field
// (I-22). Matching the letter first keeps Latin layouts honest: AZERTY
// and Dvorak put Z somewhere other than the US position, and the member
// presses the keycap that says Z there. Only when the key produced is a
// letter outside the Latin alphabet (Cyrillic, Greek, Hebrew and the
// like, where no Z keycap exists) does the physical position count, so
// muscle memory still works. A punctuation key on the US Z position, such
// as the semicolon Dvorak puts there, is the character it says it is and
// never reaches this fallback.
const LATIN_LETTER = /^[a-zA-Z]$/;
const LETTER = /^\p{L}$/u;

export function undoKeyMatches( key, code ) {
	const value = String( key ?? '' );
	if ( value.toLowerCase() === 'z' ) {
		return true;
	}
	if ( code !== 'KeyZ' ) {
		return false;
	}
	return LETTER.test( value ) && ! LATIN_LETTER.test( value );
}

const EDITABLE_SELECTOR =
	'input, textarea, select, [contenteditable]:not([contenteditable="false"])';

export function elementIsEditable( element ) {
	return Boolean(
		element?.isContentEditable || element?.closest?.( EDITABLE_SELECTOR )
	);
}

// document.activeElement stops at a shadow host: the field actually
// focused inside an open shadow root is found by walking through each
// shadowRoot in turn.
export function deepestActiveElement( ownerDocument ) {
	let element = ownerDocument?.activeElement || null;
	while ( element?.shadowRoot?.activeElement ) {
		element = element.shadowRoot.activeElement;
	}
	return element;
}

// event.target is retargeted to the shadow host when the field is inside
// an open shadow root, so the member's own typing would look like a press
// on the host page. composedPath()[0] is the field itself; the deepest
// active element covers events dispatched without a path.
export function eventTargetIsEditable( event, ownerDocument ) {
	const path =
		typeof event?.composedPath === 'function' ? event.composedPath() : null;
	const target = path?.[ 0 ] || event?.target || null;
	const document =
		ownerDocument || target?.ownerDocument || event?.target?.ownerDocument;
	return (
		elementIsEditable( target ) ||
		elementIsEditable( deepestActiveElement( document ) )
	);
}
