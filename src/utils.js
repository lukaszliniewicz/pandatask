import { __, sprintf } from '@wordpress/i18n';
import { startOfWeek } from './dateFormat.mjs';
import {
	BOARD_SELECTOR,
	firstUsableBoard,
	focusIsFree,
} from './utils/focusState.js';

export function parseDate( dateStr ) {
	if ( ! dateStr ) {
		return null;
	}
	// Handle YYYY-MM-DD to avoid UTC issues
	if (
		typeof dateStr === 'string' &&
		/^\d{4}-\d{2}-\d{2}$/.test( dateStr )
	) {
		const [ year, month, day ] = dateStr.split( '-' ).map( Number );
		return new Date( year, month - 1, day );
	}
	return new Date( dateStr );
}

export function wouldCreateTaskCycle( tasks, taskId, proposedParentId ) {
	const normalizedTaskId = Number( taskId );
	let currentId = Number( proposedParentId );
	const parents = new Map(
		( tasks || [] ).map( ( task ) => [
			Number( task.id ),
			Number( task.parent_task_id ) || 0,
		] )
	);
	const visited = new Set();

	while ( currentId > 0 && ! visited.has( currentId ) ) {
		if ( currentId === normalizedTaskId ) {
			return true;
		}
		visited.add( currentId );
		currentId = parents.get( currentId ) || 0;
	}

	return false;
}

export function parseUtcDateTime( value ) {
	if ( ! value ) {
		return null;
	}
	if ( value instanceof Date ) {
		return value;
	}
	if (
		typeof value === 'string' &&
		/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test( value )
	) {
		return new Date( `${ value.replace( ' ', 'T' ) }Z` );
	}
	return new Date( value );
}

export function formatDate( date ) {
	if ( ! date ) {
		return '';
	}
	const d = new Date( date );
	const month = String( d.getMonth() + 1 ).padStart( 2, '0' );
	const day = String( d.getDate() ).padStart( 2, '0' );
	return `${ d.getFullYear() }-${ month }-${ day }`;
}

export function getMonday( date, options ) {
	return startOfWeek( date, options );
}

// Member-facing text helpers (packet L-04). A board slug, a status key
// or an API error code must never reach the screen, a tooltip, an
// accessible name or a live region: these helpers turn stored keys and
// server errors into the plain words a member reads instead.

// A display label that is really a slug: group_19, user_8, a
// snake_case board name, or the server fallback "Group 19" / "User 8"
// for a board that no longer resolves. Returns '' for anything else
// that is not a usable label, so callers can fall back to a plain word.
export function cleanBoardLabel( value ) {
	if ( typeof value !== 'string' ) {
		return '';
	}
	const label = value.trim();
	if ( ! label ) {
		return '';
	}
	if ( /^(group|user|board|project)_\d+$/i.test( label ) ) {
		return '';
	}
	if ( /^(Group|User) \d+$/i.test( label ) ) {
		return '';
	}
	if ( /^[a-z]+(_[a-z0-9]+)+$/i.test( label ) ) {
		return '';
	}
	return label;
}

// An unknown status key shown as words a member can read:
// awaiting_review and awaiting-review both become "Awaiting review".
export function interpolateTextParts( template, values = [] ) {
	const parts = [];
	const pattern = /%(?:(\d+)\$)?[sd]/g;
	let lastIndex = 0;
	let next = 0;
	let match;
	while ( ( match = pattern.exec( template ) ) ) {
		if ( match.index > lastIndex ) {
			parts.push( template.slice( lastIndex, match.index ) );
		}
		const index = match[ 1 ] ? Number( match[ 1 ] ) - 1 : next++;
		const value = values[ index ];
		if ( value !== undefined && value !== null && value !== '' ) {
			parts.push( value );
		}
		lastIndex = match.index + match[ 0 ].length;
	}
	if ( lastIndex < template.length ) {
		parts.push( template.slice( lastIndex ) );
	}
	return parts;
}

export function humanizeStatusKey( key ) {
	const words = String( key || '' )
		.replace( /[_-]+/g, ' ' )
		.trim();
	if ( ! words ) {
		return '';
	}
	return words.charAt( 0 ).toUpperCase() + words.slice( 1 );
}

const INTERNAL_CODE_PATTERN =
	/\b[a-z]+(_[a-z0-9]+)+\b|\b(?:Group|User) \d+\b|\[object Object\]|\bundefined\b|\bNaN\b|\bnull\b|\bmcp\b|status code \d{3}|\bHTTP \d{3}\b|\bDraggable item\b|\b(?:in-progress|awaiting[-_]review|has[-_]descendants|not[-_]on[-_]destination)\b/i;

// The server's own message when it reads as plain member-facing text,
// otherwise the caller's fixed plain sentence. Error codes, snake_case
// keys, HTTP status text and similar internals never pass through.
export function memberErrorMessage( error, fallback = '' ) {
	const candidates = [
		typeof error === 'string' ? error : error?.message,
		error?.response?.data?.message,
	];
	for ( const candidate of candidates ) {
		const message = typeof candidate === 'string' ? candidate.trim() : '';
		if ( message && ! INTERNAL_CODE_PATTERN.test( message ) ) {
			return message;
		}
	}
	return fallback;
}

const dragTaskName = ( active ) =>
	String( active?.data?.current?.task?.name || '' ).trim() ||
	__( 'this task', 'pandatask' );

// Focus the first element matching `selector` once it appears, polling
// briefly while a refetch redraws the list. Used after an Undo restores a
// row or card, or after a drag settles in its new column: focus goes to
// the thing that came back instead of being left where the redraw put it.
// It never takes focus from where the member has since moved it: each
// step acts only while focus is on <body>, on the board container or
// still on `armedFocus`, the element focused when the action started
// (pass it when the call follows an await; it defaults to the element
// focused now).
export function focusElementWhenPresent(
	selector,
	{
		attempts = 40,
		armedFocus = document.body?.ownerDocument?.activeElement,
	} = {}
) {
	let tries = 0;
	const step = () => {
		if ( ! focusIsFree( armedFocus ) ) {
			return;
		}
		const element = document.querySelector( selector );
		if ( element ) {
			element.focus( { preventScroll: true } );
			// A control can still be disabled from the mutation that
			// restored it; keep trying until focus actually lands.
			if ( element.ownerDocument.activeElement === element ) {
				return;
			}
		}
		tries += 1;
		if ( tries < attempts ) {
			window.setTimeout( step, 50 );
		}
	};
	window.setTimeout( step, 50 );
}

const isFocusLost = () => {
	const doc = document.body?.ownerDocument || document;
	const active = doc.activeElement;
	return ! active || active === doc.body || active === doc.documentElement;
};

// When the focused row or card leaves the list, focus must not fall to
// <body>: land on the heading of the member's own board (never a heading
// of the host page around it) the moment the loss is seen. `scope` is any
// element of that board, or the board container itself; without one the
// first board on the page is used. If focus is still held, watch the page
// for up to `timeout` ms in case the redraw that removes it is still to
// come; nothing happens while the member has focus somewhere.
export function focusHeadingIfFocusLost( scope = null, timeout = 2000 ) {
	const resolved =
		scope && typeof scope === 'object' && 'current' in scope
			? scope.current
			: scope;
	// In Kanban focus mode the viewport is the board: it sits under <body>,
	// and every board behind it is inert, the scope's own included.
	const scoped = resolved?.closest?.( BOARD_SELECTOR );
	const board =
		scoped && ! scoped.closest( '[inert]' ) ? scoped : firstUsableBoard();
	if ( ! board ) {
		return;
	}
	const land = () => {
		const target =
			board.querySelector( '.pandat69-header-title h2' ) ||
			board.querySelector( 'h1, h2' ) ||
			board;
		if ( ! target.hasAttribute( 'tabindex' ) ) {
			target.setAttribute( 'tabindex', '-1' );
		}
		target.focus( { preventScroll: true } );
	};
	if ( isFocusLost() ) {
		land();
		return;
	}
	let timer = null;
	const observer = new window.MutationObserver( () => {
		if ( isFocusLost() ) {
			stop();
			if ( board.isConnected ) {
				land();
			}
		}
	} );
	const stop = () => {
		observer.disconnect();
		window.clearTimeout( timer );
	};
	observer.observe( document.body, { childList: true, subtree: true } );
	timer = window.setTimeout( stop, timeout );
}

// Screen-reader announcements for task drag and drop. Drop targets are
// named by the caller's label (a column name or the target task), never
// by id. `awayLabel` completes "is no longer over …" when there is no
// target, for example "a task" or "any column".
export function createTaskDragAccessibility( {
	targetLabel,
	awayLabel = __( 'a drop target', 'pandatask' ),
	refusedLabel,
} = {} ) {
	const targetFor = ( over ) => {
		if ( ! over || typeof targetLabel !== 'function' ) {
			return '';
		}
		return String( targetLabel( over ) || '' ).trim();
	};
	const refusedFor = ( over ) => {
		if ( ! over || typeof refusedLabel !== 'function' ) {
			return '';
		}
		return String( refusedLabel( over ) || '' ).trim();
	};
	return {
		announcements: {
			onDragStart: ( { active } ) =>
				sprintf(
					/* translators: %s: task name. */
					__(
						'Picked up %s. Use the arrow keys to move it. Press Space to drop it.',
						'pandatask'
					),
					dragTaskName( active )
				),
			onDragOver: ( { active, over } ) => {
				const target = targetFor( over );
				return target
					? sprintf(
							/* translators: 1: task name, 2: drop target. */
							__( 'Moved %1$s over %2$s.', 'pandatask' ),
							dragTaskName( active ),
							target
						)
					: sprintf(
							/* translators: 1: task name, 2: label of what it moved away from. */
							__( '%1$s is no longer over %2$s.', 'pandatask' ),
							dragTaskName( active ),
							awayLabel
						);
			},
			onDragEnd: ( { active, over } ) => {
				const refused = refusedFor( over );
				if ( refused ) {
					return sprintf(
						/* translators: 1: refusal reason, 2: task name. */
						__( '%1$s %2$s returns to its column.', 'pandatask' ),
						refused,
						dragTaskName( active )
					);
				}
				const target = targetFor( over );
				return target
					? sprintf(
							/* translators: 1: task name, 2: drop target. */
							__( 'Dropped %1$s on %2$s.', 'pandatask' ),
							dragTaskName( active ),
							target
						)
					: sprintf(
							/* translators: %s: task name. */
							__( 'Dropped %s.', 'pandatask' ),
							dragTaskName( active )
						);
			},
			onDragCancel: ( { active } ) =>
				sprintf(
					/* translators: %s: task name. */
					__( 'Dragging %s was cancelled.', 'pandatask' ),
					dragTaskName( active )
				),
		},
		screenReaderInstructions: {
			draggable: __(
				'To pick up a task, press Space. While dragging, use the arrow keys to move it. Press Space again to drop it, or press Escape to cancel.',
				'pandatask'
			),
		},
	};
}
