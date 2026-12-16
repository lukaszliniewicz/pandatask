// What counts as "the member's board" for focus fallbacks: a board
// container, or the Kanban viewport while Kanban focus mode has moved it
// under <body> and made every board behind it inert (I-02).
export const BOARD_SELECTOR =
	'.pandat69-container, [data-pandatask-kanban-viewport="active"]';

// True when moving focus now takes it from no one: focus is on <body> or
// nowhere, on a board (where a fallback put it, not a member's choice), or
// still on `armedFocus`, the element that was focused when the caller
// armed itself. Anything else means the member has moved on.
export function focusIsFree( armedFocus = null ) {
	const doc = document.body?.ownerDocument || document;
	const active = doc.activeElement;
	if ( ! active || active === doc.body || active === doc.documentElement ) {
		return true;
	}
	if ( active.matches?.( BOARD_SELECTOR ) ) {
		return true;
	}
	return Boolean( armedFocus ) && active === armedFocus;
}

// The first board that can take focus, never one inside an inert subtree:
// in Kanban focus mode that is the viewport, not the boards behind it.
export function firstUsableBoard() {
	return (
		[ ...document.querySelectorAll( BOARD_SELECTOR ) ].find(
			( element ) => ! element.closest( '[inert]' )
		) || null
	);
}
