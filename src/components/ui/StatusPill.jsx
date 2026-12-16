import React, { forwardRef } from 'react';
import StatusDot, { STATUS_TONES, useAdjustedStatusColor } from './StatusDot';

const StatusPill = forwardRef(( {
	tone = 'neutral',
	color,
	disabled = false,
	className = '',
	children,
	onClick,
	...rest
}, ref ) => {
	const adjustedColor = useAdjustedStatusColor( color, { blend: 0.12 } );
	if ( ! STATUS_TONES.includes( tone ) ) {
		throw new Error( `StatusPill tone must be one of ${ STATUS_TONES.join( ', ' ) }; got "${ tone }".` );
	}
	const classes = [
		'pandat69-ui-status-pill',
		`pandat69-ui-status-pill-${ tone }`,
		color ? 'pandat69-ui-status-pill-custom' : '',
		onClick ? 'pandat69-ui-status-pill-interactive' : '',
		className,
	].filter( Boolean ).join( ' ' );
	const style = adjustedColor ? { '--pandat69-ui-status-color': adjustedColor } : undefined;
	const content = (
		<>
			<StatusDot tone={ tone } color={ adjustedColor } />
			<span className="pandat69-ui-status-pill-label">{ children }</span>
		</>
	);
	if ( onClick ) {
		return (
			<button
				ref={ ref }
				type="button"
				className={ classes }
				style={ style }
				disabled={ disabled }
				onClick={ onClick }
				{ ...rest }
			>
				{ content }
			</button>
		);
	}
	return (
		<span ref={ ref } className={ classes } style={ style } { ...rest }>
			{ content }
		</span>
	);
} );

StatusPill.displayName = 'StatusPill';

export default StatusPill;
