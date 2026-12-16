import { useCallback, useEffect, useRef, useState } from 'react';
import { useAppearanceBoundary } from '../appearance/AppearanceContext';

// Escape priority belongs to the canvas; this hook owns the native dialog lifecycle.
export const useProjectFlowFullscreen = () => {
	const [ fullscreen, setFullscreen ] = useState( false );
	const fullscreenButton = useRef( null );
	const fullscreenDialog = useRef( null );
	// The toolbar remounts when entering/leaving the portal. Focus its new button.
	const focusFullscreenButton = useCallback(
		() => fullscreenButton.current?.focus(),
		[]
	);
	useAppearanceBoundary( fullscreenDialog, fullscreen );

	useEffect( () => {
		if ( ! fullscreen ) {
			return undefined;
		}
		const dialog = fullscreenDialog.current;
		dialog.showModal();
		document.body.classList.add( 'pandat69-project-flow-fullscreen-open' );
		const frame = window.requestAnimationFrame( focusFullscreenButton );
		return () => {
			window.cancelAnimationFrame( frame );
			dialog.close();
			document.body.classList.remove(
				'pandat69-project-flow-fullscreen-open'
			);
			window.requestAnimationFrame( focusFullscreenButton );
		};
	}, [ focusFullscreenButton, fullscreen ] );

	return { fullscreen, setFullscreen, fullscreenButton, fullscreenDialog };
};
