import React, { useState } from 'react';
import { _n, sprintf } from '@wordpress/i18n';
import { useNote } from '../../hooks/useNotes';
import { LIST_IMAGE_MAX_BYTES, rowImages } from '../../notes/noteImages.mjs';
import { noteName } from '../../notes/noteName.mjs';
import Icon from '../Icon';
import { ImageViewer } from '../ui';

const NoteListImageViewer = ( { note, onClose } ) => {
	// The row carries its first image only; the note has the others.
	const query = useNote( note.image_count > 1 ? note.id : null );
	return (
		<ImageViewer
			images={ rowImages( note, query.data?.note ) }
			title={ noteName( note ) }
			onClose={ onClose }
		/>
	);
};

const NoteListImage = ( { note } ) => {
	const [ open, setOpen ] = useState( false );
	const [ failed, setFailed ] = useState( false );
	const { image, image_count: count } = note;
	const shown = ! failed && image.bytes <= LIST_IMAGE_MAX_BYTES;
	return (
		<>
			<button
				type="button"
				className="pandat69-note-list-image"
				onClick={ () => setOpen( true ) }
				aria-label={ sprintf(
					/* translators: 1: number of images, 2: note title. */
					_n( 'View image: %2$s', 'View %1$d images: %2$s', count, 'pandatask' ),
					count,
					noteName( note )
				) }
			>
				{ shown ? (
					<img src={ image.download_url } alt="" loading="lazy" decoding="async" onError={ () => setFailed( true ) } />
				) : (
					<Icon name="image" size={ 24 } />
				) }
				{ count > 1 && <span className="pandat69-note-list-image-count">{ count }</span> }
				<span className="pandat69-note-list-image-open"><Icon name="maximize" size={ 14 } /></span>
			</button>
			{ open && <NoteListImageViewer note={ note } onClose={ () => setOpen( false ) } /> }
		</>
	);
};

export default NoteListImage;
