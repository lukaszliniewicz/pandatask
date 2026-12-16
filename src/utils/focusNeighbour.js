import { useCallback, useRef } from 'react';
import { focusIsFree } from './focusState.js';

// Focus must never fall to <body> when the focused element is removed
// (a picked suggestion, a deleted row, a Save button that unmounts or
// becomes disabled). Callers remember the element before the removal and
// restore afterwards: the remembered element if it is still usable, else
// the neighbour at the same index, else a caller named fallback, else the
// container heading, else the container itself.

const FOCUSABLE_SELECTOR = [
	'a[href]',
	'button:not([disabled])',
	'input:not([disabled]):not([type="hidden"])',
	'select:not([disabled])',
	'textarea:not([disabled])',
	'[tabindex]:not([tabindex="-1"])',
].join( ',' );

// The element a removed item's focus should land on: the item that moved
// into the removed index, else the last remaining item, else null.
export function pickNeighbour( list, removedIndex ) {
	const items = Array.from( list || [] );
	if ( items.length === 0 ) {
		return null;
	}
	const index = Number.isFinite( removedIndex )
		? Math.trunc( removedIndex )
		: 0;
	if ( index < 0 ) {
		return items[ 0 ];
	}
	if ( index < items.length ) {
		return items[ index ];
	}
	return items[ items.length - 1 ];
}

const resolveElement = ( elementOrRef ) => {
	if ( ! elementOrRef ) {
		return null;
	}
	if ( typeof elementOrRef === 'object' && 'current' in elementOrRef ) {
		return elementOrRef.current || null;
	}
	return elementOrRef;
};

const firstFocusableIn = ( scope, selector ) => {
	if ( ! scope ) {
		return null;
	}
	const wanted = selector || FOCUSABLE_SELECTOR;
	if ( scope.matches?.( wanted ) ) {
		return scope;
	}
	return scope.querySelector?.( wanted ) || null;
};

// A popover that closes because a dialog opened from it records its
// trigger here instead of stealing focus back. The dialog consumes the
// candidate when it closes and its own opener is no longer connected.
let focusReturnCandidate = null;

export function setFocusReturnCandidate( element ) {
	focusReturnCandidate = element?.isConnected ? element : null;
}

export function consumeFocusReturnCandidate() {
	const element = focusReturnCandidate;
	focusReturnCandidate = null;
	return element?.isConnected ? element : null;
}

export function useFocusAfterRemoval( containerRef = null ) {
	const rememberedRef = useRef( null );

	const remember = useCallback(
		( elementOrRef, listSelector = null ) => {
			const resolved = resolveElement( elementOrRef );
			const ownerDocument =
				resolved?.ownerDocument ||
				resolveElement( containerRef )?.ownerDocument ||
				null;
			const activeElement = ownerDocument?.activeElement;
			const element =
				resolved ||
				( activeElement && activeElement !== ownerDocument.body
					? activeElement
					: null );
			if ( ! element ) {
				rememberedRef.current = null;
				return null;
			}
			let listIndex = -1;
			let container = resolveElement( containerRef );
			if ( listSelector ) {
				const item = element.closest?.( listSelector );
				if ( item ) {
					container =
						container ||
						item.closest( 'section, form, ul, ol' ) ||
						document;
					const list = Array.from(
						container.querySelectorAll( listSelector )
					);
					listIndex = list.indexOf( item );
				}
			}
			rememberedRef.current = {
				element,
				listIndex,
				listSelector,
				container,
			};
			return element;
		},
		[ containerRef ]
	);

	const restore = useCallback(
		( fallbackSelectorOrOptions = null ) => {
			const options =
				typeof fallbackSelectorOrOptions === 'string'
					? { fallbackSelector: fallbackSelectorOrOptions }
					: fallbackSelectorOrOptions || {};
			const remembered = rememberedRef.current;
			const container =
				options.container ||
				remembered?.container ||
				resolveElement( containerRef ) ||
				document;
			const findFallback = () =>
				options.fallbackSelector && container.querySelector
					? container.querySelector( options.fallbackSelector )
					: null;

			if ( options.preferFallback ) {
				const preferred = findFallback();
				if ( preferred ) {
					preferred.focus();
					return preferred;
				}
			}

			const element = remembered?.element;
			if ( element?.isConnected && ! element.disabled ) {
				element.focus();
				return element;
			}

			if (
				remembered &&
				remembered.listIndex >= 0 &&
				remembered.listSelector &&
				container.querySelectorAll
			) {
				const list = Array.from(
					container.querySelectorAll( remembered.listSelector )
				);
				const neighbour = pickNeighbour( list, remembered.listIndex );
				const target = firstFocusableIn(
					neighbour,
					options.focusSelector
				);
				if ( target ) {
					target.focus();
					return target;
				}
			}

			const fallback = findFallback();
			if ( fallback ) {
				fallback.focus();
				return fallback;
			}

			const scope = container === document ? document.body : container;
			const heading = scope?.querySelector?.( 'h1, h2, h3, h4' );
			if ( heading ) {
				if ( ! heading.hasAttribute( 'tabindex' ) ) {
					heading.setAttribute( 'tabindex', '-1' );
				}
				heading.focus();
				return heading;
			}

			if (
				scope &&
				scope !== document.body &&
				typeof scope.focus === 'function'
			) {
				if ( ! scope.hasAttribute?.( 'tabindex' ) ) {
					scope.setAttribute?.( 'tabindex', '-1' );
				}
				scope.focus();
				return scope;
			}
			return null;
		},
		[ containerRef ]
	);

	return { remember, restore };
}

// Calls `restore` the moment `element` leaves the document, from a mutation
// observer: it runs as a microtask straight after the commit that removed the
// element, before the next paint, so no frame is ever shown with focus on
// <body> (a screen reader announces that drop). Polling would leave at least
// one. It restores only if focus is free (see focusIsFree, armed with the
// element focused when the watch starts): when the member has moved focus
// elsewhere in the meantime, the removal is left alone. Gives up after
// `timeout` ms, restoring only if focus is lost by then. Returns a function
// that cancels the watch.
export function restoreWhenRemoved( element, restore, timeout = 4000 ) {
	if ( ! element || typeof restore !== 'function' ) {
		return () => {};
	}
	const armedFocus = element.ownerDocument.activeElement;
	let finished = false;
	let observer = null;
	let timer = null;
	const finish = () => {
		finished = true;
		observer?.disconnect();
		window.clearTimeout( timer );
	};
	const check = () => {
		if ( finished || element.isConnected ) {
			return;
		}
		finish();
		if ( focusIsFree( armedFocus ) ) {
			restore();
		}
	};
	observer = new window.MutationObserver( check );
	observer.observe( document.body, { childList: true, subtree: true } );
	timer = window.setTimeout( () => {
		if ( finished ) {
			return;
		}
		finish();
		if (
			element.ownerDocument.activeElement === element.ownerDocument.body
		) {
			restore();
		}
	}, timeout );
	check();
	return finish;
}
