import DOMPurify from 'dompurify';

const getPurifier = () => {
	if ( typeof DOMPurify?.sanitize === 'function' ) {
		return DOMPurify;
	}
	if (
		typeof DOMPurify === 'function' &&
		typeof globalThis.window !== 'undefined'
	) {
		return DOMPurify( globalThis.window );
	}
	return null;
};

let targetHookInstalled = false;

// Links may open in a new tab only when they say so explicitly, and then
// always with a safe rel. The server render asks for target="_blank" with
// rel="noopener noreferrer"; DOMPurify drops target by default, so allow
// the attribute and enforce the pair here, for comments and descriptions.
const installTargetHook = ( purifier ) => {
	if ( targetHookInstalled || typeof purifier?.addHook !== 'function' ) {
		return;
	}
	targetHookInstalled = true;
	purifier.addHook( 'uponSanitizeAttribute', ( node, data ) => {
		if ( data.attrName !== 'target' || node.tagName !== 'A' ) {
			return;
		}
		if ( data.attrValue !== '_blank' ) {
			data.keepAttr = false;
			return;
		}
		node.setAttribute( 'rel', 'noopener noreferrer' );
	} );
};

// Same configuration as the Markdown import path in the description editor.
export const sanitizeTaskHtml = ( html ) => {
	const purifier = getPurifier();
	if ( ! purifier ) {
		return '';
	}
	installTargetHook( purifier );
	return purifier.sanitize( String( html ?? '' ), {
		USE_PROFILES: { html: true },
		ADD_ATTR: [ 'class', 'target' ],
	} );
};
