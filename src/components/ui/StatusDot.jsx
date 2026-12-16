import React, { forwardRef, useEffect, useState } from 'react';
import { adjustStatusColor, parseColor, STATUS_SURFACES } from '../../statusColor.mjs';

export const STATUS_TONES = [ 'neutral', 'info', 'progress', 'success', 'warning', 'danger' ];

const appearanceSnapshot = () => {
	if ( typeof document === 'undefined' ) {
		return { mode: 'light', surface: STATUS_SURFACES.light };
	}
	const boundary = document.querySelector( '[data-pandatask-mode]' );
	const mode = boundary?.dataset.pandataskMode ||
		document.documentElement.dataset.pandataskMode ||
		( window.matchMedia?.( '(prefers-color-scheme: dark)' ).matches ? 'dark' : 'light' );
	const token = boundary ? getComputedStyle( boundary ).getPropertyValue( '--pandatask-color-surface' ).trim() : '';
	const resolvedMode = mode === 'dark' ? 'dark' : 'light';
	return {
		mode: resolvedMode,
		surface: parseColor( token ) ? token : STATUS_SURFACES[ resolvedMode ],
	};
};

// A picked status colour is adjusted for the current appearance at render
// time (docs/UI_SYSTEM.md, "Status palette"), and adjusted again when the
// appearance changes under a mounted board.
export const useAdjustedStatusColor = ( color, { blend = 0 } = {} ) => {
	const [ snapshot, setSnapshot ] = useState( appearanceSnapshot );
	useEffect( () => {
		if ( ! color ) {
			return undefined;
		}
		const update = () => setSnapshot( appearanceSnapshot() );
		update();
		const observer = new MutationObserver( update );
		const filter = { attributes: true, attributeFilter: [ 'data-pandatask-mode', 'style', 'class' ] };
		observer.observe( document.documentElement, filter );
		const boundary = document.querySelector( '[data-pandatask-mode]' );
		if ( boundary && boundary !== document.documentElement ) {
			observer.observe( boundary, filter );
		}
		// No media listener needed: a system preference change reaches this
		// hook as a mode attribute change on <html> or the boundary.
		return () => {
			observer.disconnect();
		};
	}, [ color ] );
	if ( ! color ) {
		return color;
	}
	return adjustStatusColor( color, { mode: snapshot.mode, surface: snapshot.surface, blend } );
};

const StatusDot = forwardRef(( { tone = 'neutral', color, label, className = '', ...rest }, ref ) => {
	const adjustedColor = useAdjustedStatusColor( color );
	if ( ! STATUS_TONES.includes( tone ) ) {
		throw new Error( `StatusDot tone must be one of ${ STATUS_TONES.join( ', ' ) }; got "${ tone }".` );
	}
	const classes = [
		'pandat69-ui-status-dot',
		`pandat69-ui-status-dot-${ tone }`,
		className,
	].filter( Boolean ).join( ' ' );
	const style = adjustedColor ? { '--pandat69-ui-status-color': adjustedColor } : undefined;
	return (
		<span ref={ ref } className={ classes } style={ style } { ...rest }>
			{ label && <span className="pandat69-visually-hidden">{ label }</span> }
		</span>
	);
} );

StatusDot.displayName = 'StatusDot';

export default StatusDot;
