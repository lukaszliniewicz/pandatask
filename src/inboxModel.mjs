import { __ } from '@wordpress/i18n';
export const flattenInboxPages = ( pages = [] ) =>
	pages.flatMap( ( page ) => page?.tasks || [] );

export const getInboxNextPageParam = ( lastPage ) => {
	const pagination = lastPage?.pagination;
	if (
		! pagination?.has_more ||
		pagination.next_offset === null ||
		pagination.next_offset === undefined
	) {
		return undefined;
	}

	const nextOffset = Number( pagination.next_offset );
	return Number.isFinite( nextOffset ) && nextOffset >= 0
		? nextOffset
		: undefined;
};

const CAPTURE_SOURCE_LABELS = {
	quick_capture: __( 'Quick add', 'pandatask' ),
	quick_add: __( 'Quick add', 'pandatask' ),
	pandatask_quick_add: __( 'Quick add', 'pandatask' ),
	browser_extension: __( 'Browser extension', 'pandatask' ),
	desktop: __( 'Desktop app', 'pandatask' ),
	mcp: __( 'AI assistant', 'pandatask' ),
	email: __( 'Email', 'pandatask' ),
	note: __( 'Note', 'pandatask' ),
};

// Stored capture_source values stay as they are; members read the D3 names.
export const captureSourceLabel = ( source ) => {
	const key = String( source || '' )
		.trim()
		.toLowerCase();
	if ( CAPTURE_SOURCE_LABELS[ key ] ) {
		return CAPTURE_SOURCE_LABELS[ key ];
	}
	// A compound source built on the internal name still reads as the
	// AI assistant, never as the internal name itself.
	if ( key.split( /[_-]+/ ).includes( 'mcp' ) ) {
		return CAPTURE_SOURCE_LABELS.mcp;
	}
	const words = key.replace( /[_-]+/g, ' ' ).trim();
	return words.charAt( 0 ).toUpperCase() + words.slice( 1 );
};
