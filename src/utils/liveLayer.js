// Layers that must stay usable while a modal surface (board Focus mode,
// Kanban focus mode, the phone project drawer) makes the rest of the page
// inert: the toast stack with its Undo and the polite announcer. They are
// portalled to <body> carrying this attribute, and every loop that sets
// `inert` on the page skips them. An inert ancestor cannot be undone by a
// descendant, which is why the layer lives directly under <body>.
export const LIVE_LAYER_ATTRIBUTE = 'data-pandatask-live-layer';

export const isLiveLayer = ( element ) =>
	Boolean( element?.hasAttribute?.( LIVE_LAYER_ATTRIBUTE ) );
