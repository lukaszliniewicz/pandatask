import React, { forwardRef } from 'react';

const EmptyState = forwardRef(( { title, message, action = null, className = '', children, ...rest }, ref ) => {
	const classes = [ 'pandat69-ui-empty-state', className ].filter( Boolean ).join( ' ' );
	const text = message ?? children;
	if ( text === undefined || text === null || text === '' ) {
		throw new Error( 'EmptyState requires a message saying what will appear here.' );
	}
	return (
		<div ref={ ref } className={ classes } { ...rest }>
			{ title && <strong className="pandat69-ui-empty-state-title">{ title }</strong> }
			<p className="pandat69-ui-empty-state-message">{ text }</p>
			{ action && <div className="pandat69-ui-empty-state-action">{ action }</div> }
		</div>
	);
} );

EmptyState.displayName = 'EmptyState';

export default EmptyState;
