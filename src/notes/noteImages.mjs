// The list downloads originals: there are no smaller copies, because each one
// would also have to follow its original through permanent deletion.
export const LIST_IMAGE_MAX_BYTES = 1024 * 1024;

const viewerImage = ( asset ) => ( {
	id: asset.id,
	src: asset.download_url,
	alt: asset.alt || '',
} );

export const noteImages = ( note ) =>
	( note?.assets || [] )
		.filter( ( asset ) => asset.kind !== 'audio' && asset.download_url )
		.map( viewerImage );

// What the viewer can show for a list row: its first image at once, and all of
// them when the note itself has loaded.
export const rowImages = ( row, note ) => {
	const loaded = noteImages( note );
	if ( loaded.length > 0 || ! row?.image ) {
		return loaded;
	}
	return [ viewerImage( row.image ) ];
};
