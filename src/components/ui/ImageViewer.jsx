import React, { useCallback, useEffect, useRef, useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import Icon from '../Icon';
import Modal from '../Modal';
import Button from './Button';

/**
 * Shows images one at a time in a large dialog.
 *
 * `images` are `{ id, src, alt }`. The list may grow while the dialog is open
 * (a list row knows only the first image until its note has loaded), so the
 * current image is remembered by ID rather than by position.
 */
const ImageViewer = ( { images, initialId = null, title, onClose } ) => {
	const frameRef = useRef( null );
	const [ currentId, setCurrentId ] = useState( initialId ?? images[ 0 ]?.id );
	const [ outcome, setOutcome ] = useState( {} );
	const index = Math.max( 0, images.findIndex( ( { id } ) => id === currentId ) );
	const image = images[ index ];
	const count = images.length;
	const state = outcome[ image?.src ];

	const step = useCallback(
		( by ) => {
			if ( count > 1 ) {
				setCurrentId( images[ ( index + by + count ) % count ].id );
			}
		},
		[ count, images, index ]
	);

	// Listens on the dialog, so the keys also work from its close button.
	useEffect( () => {
		const dialog = frameRef.current?.closest( 'dialog' );
		const handleKeyDown = ( event ) => {
			if ( event.altKey || event.ctrlKey || event.metaKey || event.shiftKey ) {
				return;
			}
			if ( event.key === 'ArrowLeft' || event.key === 'ArrowRight' ) {
				event.preventDefault();
				step( event.key === 'ArrowRight' ? 1 : -1 );
			}
		};
		dialog?.addEventListener( 'keydown', handleKeyDown );
		return () => dialog?.removeEventListener( 'keydown', handleKeyDown );
	}, [ step ] );

	if ( ! image ) {
		return null;
	}

	return (
		<Modal
			isOpen
			onClose={ onClose }
			title={ title }
			size="viewer"
			fixedHeight
			// The one control that is there from the start and never moves.
			initialFocusSelector=".pandat69-modal-close"
		>
			<div className="pandat69-image-viewer" ref={ frameRef }>
				<div className="pandat69-image-viewer-stage" aria-busy={ ! state }>
					{ state === 'failed' ? (
						<p className="pandat69-error" role="alert">
							{ __( 'The image could not be loaded. Close it and try again.', 'pandatask' ) }
						</p>
					) : (
						<img
							key={ image.src }
							src={ image.src }
							alt={ image.alt || title }
							onLoad={ () => setOutcome( ( all ) => ( { ...all, [ image.src ]: 'loaded' } ) ) }
							onError={ () => setOutcome( ( all ) => ( { ...all, [ image.src ]: 'failed' } ) ) }
						/>
					) }
				</div>
				{ image.alt && <p className="pandat69-image-viewer-caption">{ image.alt }</p> }
				<div className="pandat69-image-viewer-controls">
					{ count > 1 && (
						<>
							<Button onClick={ () => step( -1 ) }>
								<Icon name="chevron-left" size={ 16 } /> { __( 'Previous', 'pandatask' ) }
							</Button>
							<span role="status">
								{ sprintf(
									/* translators: 1: position of the image shown, 2: number of images. */
									__( '%1$d of %2$d', 'pandatask' ),
									index + 1,
									count
								) }
							</span>
							<Button onClick={ () => step( 1 ) }>
								{ __( 'Next', 'pandatask' ) } <Icon name="chevron-right" size={ 16 } />
							</Button>
						</>
					) }
					<Button href={ image.src } target="_blank" rel="noopener noreferrer">
						{ __( 'Open original', 'pandatask' ) }
					</Button>
				</div>
			</div>
		</Modal>
	);
};

export default ImageViewer;
