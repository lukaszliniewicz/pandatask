import React, { forwardRef } from 'react';

const Card = forwardRef(( { className = '', children, ...rest }, ref ) => {
	const classes = [ 'pandat69-ui-card', className ].filter( Boolean ).join( ' ' );
	return (
		<div ref={ ref } className={ classes } { ...rest }>
			{ children }
		</div>
	);
} );

Card.displayName = 'Card';

export default Card;
