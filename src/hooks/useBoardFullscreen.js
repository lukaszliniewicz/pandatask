import { useEffect, useRef, useState } from 'react';
import { readBoardNavigationSearch } from '../boardNavigationModel.mjs';
import { isLiveLayer } from '../utils/liveLayer';

const FOCUSABLE_SELECTOR =
	'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

// An inner layer that owns Escape (and Tab) itself: a native dialog,
// an open popover menu, or the phone project drawer. The Focus mode
// shell must not also act while one of those is open. A combobox
// open inside the board needs no check here: it stops the Escape
// keydown from ever reaching this document listener.
const innerLayerOpen = () =>
	Boolean(
		document.querySelector( '.pandat69-react-modal[open]' ) ||
		document.querySelector( '.pandat69-popover:popover-open' ) ||
		document.querySelector(
			'.pandat69-project-sidebar.is-mobile[role="dialog"]'
		)
	);

export const useBoardFullscreen = () => {
	// A deep link may ask for Focus mode on the first render (I-18):
	// the compatibility page redirects to the host page with
	// pandatask_focus_mode=1, and the board opens already focused.
	const [ isFullscreen, setIsFullscreen ] = useState(
		() => readBoardNavigationSearch( window.location.search ).isFocusMode
	);
	const fullscreenToggleRef = useRef( null );
	const shouldRestoreFocusRef = useRef( false );

	useEffect( () => {
		if ( ! isFullscreen ) {
			return undefined;
		}

		document.body.classList.add( 'pandat69-viewport-open' );
		const shell = document.querySelector( '.pandat69-viewport-shell' );

		// The host page behind the shell becomes inert: the shell's
		// siblings, and the siblings of each ancestor up to <body>,
		// so a host header that wraps the board is covered too.
		// Layers portalled to <body> later (menus, dialogs) are not
		// in this snapshot and stay interactive; the toast layer is
		// there from the start and is skipped by name (I-01).
		const inerted = [];
		if ( shell ) {
			let exempt = shell;
			while (
				exempt.parentElement &&
				exempt.parentElement !== document.documentElement
			) {
				const parent = exempt.parentElement;
				[ ...parent.children ].forEach( ( child ) => {
					if ( child !== exempt && ! isLiveLayer( child ) ) {
						inerted.push( [ child, child.inert ] );
						child.inert = true;
					}
				} );
				exempt = parent;
			}
		}

		const handleTabTrap = ( event ) => {
			if ( ! shell ) {
				return;
			}
			const controls = [
				...shell.querySelectorAll( FOCUSABLE_SELECTOR ),
			].filter( ( element ) => element.getClientRects().length > 0 );
			if ( ! controls.length ) {
				return;
			}
			const first = controls[ 0 ];
			const last = controls.at( -1 );
			const activeElement = shell.ownerDocument.activeElement;
			if (
				activeElement === shell.ownerDocument.body ||
				activeElement === shell.ownerDocument.documentElement
			) {
				event.preventDefault();
				first.focus( { preventScroll: true } );
			} else if ( event.shiftKey && activeElement === first ) {
				event.preventDefault();
				last.focus( { preventScroll: true } );
			} else if ( ! event.shiftKey && activeElement === last ) {
				event.preventDefault();
				first.focus( { preventScroll: true } );
			}
		};
		const handleKeyDown = ( event ) => {
			if ( innerLayerOpen() ) {
				return;
			}
			if ( event.key !== 'Escape' ) {
				if ( event.key !== 'Tab' || ! shell ) {
					return;
				}
				handleTabTrap( event );
				return;
			}
			event.preventDefault();
			setIsFullscreen( false );
		};
		document.addEventListener( 'keydown', handleKeyDown );

		return () => {
			document.removeEventListener( 'keydown', handleKeyDown );
			[ ...inerted ].reverse().forEach( ( [ element, wasInert ] ) => {
				element.inert = wasInert;
			} );
			window.requestAnimationFrame( () => {
				if ( ! document.querySelector( '.pandat69-viewport-shell' ) ) {
					document.body.classList.remove( 'pandat69-viewport-open' );
				}
			} );
		};
	}, [ isFullscreen ] );

	// Keep the URL honest without a history entry: entering Focus mode
	// sets pandatask_focus_mode=1 and leaving removes it, so a refresh
	// does not bounce the member back into a mode they just left.
	useEffect( () => {
		const url = new URL( window.location.href );
		const requested =
			url.searchParams.get( 'pandatask_focus_mode' ) === '1';
		if ( requested === isFullscreen ) {
			return;
		}
		if ( isFullscreen ) {
			url.searchParams.set( 'pandatask_focus_mode', '1' );
		} else {
			url.searchParams.delete( 'pandatask_focus_mode' );
		}
		window.history.replaceState(
			window.history.state,
			'',
			`${ url.pathname }${ url.search }${ url.hash }`
		);
	}, [ isFullscreen ] );

	useEffect( () => {
		if ( isFullscreen ) {
			shouldRestoreFocusRef.current = true;
			return undefined;
		}
		if ( ! shouldRestoreFocusRef.current ) {
			return undefined;
		}

		shouldRestoreFocusRef.current = false;
		const focusFrame = window.requestAnimationFrame( () => {
			fullscreenToggleRef.current?.focus();
		} );
		return () => window.cancelAnimationFrame( focusFrame );
	}, [ isFullscreen ] );

	return {
		fullscreenToggleRef,
		isFullscreen,
		toggleFullscreen: () => setIsFullscreen( ( active ) => ! active ),
	};
};
