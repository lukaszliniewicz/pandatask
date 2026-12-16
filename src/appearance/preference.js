// Pandatask's own appearance preference: System, Light or Dark, stored under
// the neutral localStorage key pandatask.appearance. No cookie, no consent
// gate; refreshes only where a board mounts.
import { __ } from '@wordpress/i18n';

const APPEARANCE_STORAGE_KEY = 'pandatask.appearance';

export const APPEARANCE_CHOICES = [
	{ value: 'system', label: __( 'System', 'pandatask' ), icon: 'monitor' },
	{ value: 'light', label: __( 'Light', 'pandatask' ), icon: 'sun' },
	{ value: 'dark', label: __( 'Dark', 'pandatask' ), icon: 'moon' },
];

const VALID_PREFERENCES = new Set(
	APPEARANCE_CHOICES.map( ( choice ) => choice.value )
);
const listeners = new Set();
let fallbackPreference = 'system';
let mediaQuery;
let mediaListening = false;

const getMedia = () => {
	if ( mediaQuery !== undefined ) {
		return mediaQuery;
	}
	try {
		mediaQuery =
			typeof window !== 'undefined' &&
			typeof window.matchMedia === 'function'
				? window.matchMedia( '(prefers-color-scheme: dark)' )
				: null;
	} catch {
		mediaQuery = null;
	}
	return mediaQuery;
};

const resolveMode = ( preference ) => {
	if ( preference === 'light' || preference === 'dark' ) {
		return preference;
	}
	return getMedia()?.matches ? 'dark' : 'light';
};

const notify = () => {
	const state = getAppearanceState();
	for ( const listener of [ ...listeners ] ) {
		try {
			listener( state );
		} catch {
			// One subscriber cannot block another.
		}
	}
};

const ensureMediaListener = () => {
	const media = getMedia();
	if (
		mediaListening ||
		! media ||
		typeof media.addEventListener !== 'function'
	) {
		return;
	}
	media.addEventListener( 'change', notify );
	mediaListening = true;
};

export const getAppearanceState = () => {
	let preference = fallbackPreference;
	let persistence = 'available';
	try {
		const saved = window.localStorage.getItem( APPEARANCE_STORAGE_KEY );
		preference = VALID_PREFERENCES.has( saved ) ? saved : 'system';
	} catch {
		persistence = 'unavailable';
	}
	if ( ! VALID_PREFERENCES.has( preference ) ) {
		preference = 'system';
	}
	return { preference, mode: resolveMode( preference ), persistence };
};

const setAppearancePreference = ( value ) => {
	if ( ! VALID_PREFERENCES.has( value ) ) {
		return false;
	}
	fallbackPreference = value;
	try {
		window.localStorage.setItem( APPEARANCE_STORAGE_KEY, value );
	} catch {
		// Storage unavailable: the choice holds for this page visit.
	}
	notify();
	return true;
};

export const subscribeAppearance = ( listener ) => {
	if ( typeof listener !== 'function' ) {
		return () => {};
	}
	listeners.add( listener );
	ensureMediaListener();
	try {
		listener( getAppearanceState() );
	} catch {
		// Subscriber failures are its own.
	}
	return () => {
		listeners.delete( listener );
	};
};

const syncFullscreenBody = ( root, mode ) => {
	const body = root?.ownerDocument?.body;
	if ( body?.classList?.contains( 'pandat69-fullscreen-body' ) ) {
		body.setAttribute( 'data-pandatask-mode', mode );
	}
};

// Follows the stored preference on one mount and keeps its mode attribute
// current. System mode follows prefers-color-scheme as the media changes.
export const attachOwnAppearance = ( root ) => {
	if ( ! root || typeof root.getAttribute !== 'function' ) {
		return () => {};
	}
	const update = ( state ) => {
		if ( ! state?.mode ) {
			return;
		}
		if ( root.getAttribute( 'data-pandatask-mode' ) !== state.mode ) {
			root.setAttribute( 'data-pandatask-mode', state.mode );
		}
		syncFullscreenBody( root, state.mode );
	};
	const unsubscribe = subscribeAppearance( update );
	return () => {
		unsubscribe();
		const body = root.ownerDocument?.body;
		if ( body?.classList?.contains( 'pandat69-fullscreen-body' ) ) {
			body.removeAttribute( 'data-pandatask-mode' );
		}
	};
};

const ownControlSource = {
	getState: () => getAppearanceState(),
	subscribe: ( listener ) => subscribeAppearance( listener ),
	setPreference: ( value ) => setAppearancePreference( value ),
	note: ( state ) =>
		state?.persistence === 'unavailable'
			? __( 'For this visit. Browser storage unavailable.', 'pandatask' )
			: null,
};

export const getControlSource = () =>
	window.PandataskAppearanceAdapter?.control || ownControlSource;
