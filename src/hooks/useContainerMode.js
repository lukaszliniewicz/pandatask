import { useCallback, useEffect, useState } from 'react';

/*
 * Container modes from docs/UI_SYSTEM.md ("Containers and responsiveness"):
 * narrow under 600 px, medium 600 to 1023 px, wide from 1024 px.
 *
 * Visual behaviour is CSS container queries on the board root
 * (`.pandat69-container`, `container: pandatask-board / inline-size`).
 * This hook exists only where the DOM itself must change with width:
 * the project sidebar portals into a drawer in narrow containers, and
 * the sidebar starts closed there. The mode is also rendered as
 * `data-pandatask-container-mode` on the board root (BoardShell) for
 * portalled surfaces inside the board's React tree.
 */

const NARROW_LIMIT = 600;
const WIDE_LIMIT = 1024;

const containerModeForWidth = ( width ) => {
	if ( width < NARROW_LIMIT ) {
		return 'narrow';
	}
	if ( width < WIDE_LIMIT ) {
		return 'medium';
	}
	return 'wide';
};

export const useContainerMode = () => {
	const [ container, setContainer ] = useState( null );
	const [ width, setWidth ] = useState( 0 );

	const measure = useCallback( ( element ) => {
		// CSS container queries measure the content box, so the JS mode
		// subtracts padding and border to describe the same width.
		const style = window.getComputedStyle( element );
		const extras =
			( parseFloat( style.paddingLeft ) || 0 ) +
			( parseFloat( style.paddingRight ) || 0 ) +
			( parseFloat( style.borderLeftWidth ) || 0 ) +
			( parseFloat( style.borderRightWidth ) || 0 );
		const nextWidth = Math.round(
			element.getBoundingClientRect().width - extras
		);
		if ( nextWidth > 0 ) {
			setWidth( nextWidth );
		}
	}, [] );

	const containerRef = useCallback(
		( element ) => {
			setContainer( element );
			if ( element ) {
				measure( element );
			}
		},
		[ measure ]
	);

	useEffect( () => {
		if ( ! container ) {
			return undefined;
		}

		measure( container );
		if ( typeof window.ResizeObserver === 'function' ) {
			const observer = new window.ResizeObserver( () =>
				measure( container )
			);
			observer.observe( container );
			return () => observer.disconnect();
		}

		const onResize = () => measure( container );
		window.addEventListener( 'resize', onResize );
		return () => window.removeEventListener( 'resize', onResize );
	}, [ container, measure ] );

	// Before the first measurement (width 0) report wide so the inline
	// sidebar does not flash as a drawer; the callback ref measures
	// synchronously on mount, before paint in practice.
	const mode = width === 0 ? 'wide' : containerModeForWidth( width );
	const narrow = mode === 'narrow';

	return {
		containerRef,
		containerWidth: width,
		containerMode: mode,
		narrow,
		medium: mode === 'medium',
		wide: mode === 'wide',
		isContainerNarrow: narrow,
	};
};
