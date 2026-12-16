import React, { forwardRef } from 'react';

const Radio = forwardRef(( { label, className = '', children, ...rest }, ref ) => {
	const text = label ?? children;
	const classes = [ 'pandat69-ui-radio', className ].filter( Boolean ).join( ' ' );
	const input = (
		<input ref={ ref } type="radio" className="pandat69-ui-radio-input" { ...rest } />
	);
	if ( text === undefined || text === null ) {
		return <span className={ classes }>{ input }</span>;
	}
	return (
		<label className={ classes }>
			{ input }
			<span className="pandat69-ui-radio-label">{ text }</span>
		</label>
	);
} );

Radio.displayName = 'Radio';

export default Radio;
