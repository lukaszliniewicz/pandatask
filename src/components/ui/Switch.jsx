import React, { forwardRef } from 'react';

const Switch = forwardRef(( {
	checked = false,
	label,
	disabled = false,
	className = '',
	children,
	onChange,
	...rest
}, ref ) => {
	if ( ! label ) {
		throw new Error( 'Switch requires a label naming the on state, for example "Show done tasks".' );
	}
	const classes = [ 'pandat69-ui-switch', className ].filter( Boolean ).join( ' ' );
	const visible = children ?? label;
	return (
		<button
			ref={ ref }
			type="button"
			role="switch"
			aria-checked={ checked }
			aria-label={ label }
			className={ classes }
			disabled={ disabled }
			onClick={ ( event ) => onChange?.( ! checked, event ) }
			{ ...rest }
		>
			<span className="pandat69-ui-switch-track" aria-hidden="true">
				<span className="pandat69-ui-switch-knob" />
			</span>
			{ visible && <span className="pandat69-ui-switch-label">{ visible }</span> }
		</button>
	);
} );

Switch.displayName = 'Switch';

export default Switch;
