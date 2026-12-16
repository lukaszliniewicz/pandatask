import React, { forwardRef, useId } from 'react';

const Checkbox = forwardRef(( { label, description, className = '', children, ...rest }, ref ) => {
	const text = label ?? children;
	const descriptionId = useId();
	const hasDescription = description !== undefined && description !== null && description !== '';
	const classes = [ 'pandat69-ui-checkbox', className ].filter( Boolean ).join( ' ' );
	const input = (
		<input
			ref={ ref }
			type="checkbox"
			className="pandat69-ui-checkbox-input"
			aria-describedby={ hasDescription ? descriptionId : rest[ 'aria-describedby' ] }
			{ ...rest }
		/>
	);
	if ( text === undefined || text === null ) {
		return <span className={ classes }>{ input }</span>;
	}
	const control = (
		<label className={ classes }>
			{ input }
			<span className="pandat69-ui-checkbox-label">{ text }</span>
		</label>
	);
	if ( ! hasDescription ) {
		return control;
	}
	// The description sits under the label text, outside the label, so it
	// describes the checkbox without becoming part of its name.
	return (
		<div className="pandat69-ui-checkbox-described">
			{ control }
			<span id={ descriptionId } className="pandat69-ui-checkbox-description">{ description }</span>
		</div>
	);
} );

Checkbox.displayName = 'Checkbox';

export default Checkbox;
