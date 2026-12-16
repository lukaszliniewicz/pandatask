// Open Modal dialogs, outermost first (I-01). A native modal <dialog> makes
// everything outside it inert, the top layer included, so while one is open
// toasts are shown and announced inside the innermost one: Modal registers
// each dialog with a function that writes to its own polite announcer.
const layers = [];
const listeners = new Set();
const notify = () => listeners.forEach( ( listener ) => listener() );

// `layer` is { dialog, announce }. Returns the function that removes it.
export const openModalLayer = ( layer ) => {
	layers.push( layer );
	notify();
	return () => {
		const index = layers.indexOf( layer );
		if ( index >= 0 ) {
			layers.splice( index, 1 );
			notify();
		}
	};
};

// A dialog Modal has closed for a moment (a media frame suspends it), or one
// already taken out of the page, does not count as open.
export const isOpenDialog = ( dialog ) =>
	Boolean( dialog?.open && dialog.isConnected );

// The innermost dialog that is open now.
export const innermostModalLayer = () => {
	for ( let index = layers.length - 1; index >= 0; index -= 1 ) {
		if ( isOpenDialog( layers[ index ].dialog ) ) {
			return layers[ index ];
		}
	}
	return null;
};

// The open dialogs, outermost first.
export const openModalDialogs = () =>
	layers.map( ( layer ) => layer.dialog ).filter( isOpenDialog );

export const subscribeModalLayers = ( listener ) => {
	listeners.add( listener );
	return () => listeners.delete( listener );
};
