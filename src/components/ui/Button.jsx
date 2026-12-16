import React, { forwardRef } from 'react';

const VARIANTS = [ 'primary', 'secondary', 'quiet', 'danger' ];
const SIZES = [ 'sm', 'md' ];

// A button that is saving stays focusable. `busy` (with a spinner) and `pending`
// (without one) mark it aria-disabled and aria-busy and ignore clicks and form
// submits instead of setting the native `disabled` attribute: a natively
// disabled button that holds focus drops it to <body> for as long as the save
// takes, which a screen reader announces. Use `disabled` only for a button that
// cannot be used at all (no permission, invalid form).
// The one button. The legacy pandat69-button (and -primary/-danger) classes
// stay as aliases emitted only from here, for styles this packet does not own
// (layouts/_responsive.scss, base/_coexistence.scss); the definitions live in
// assets/scss/components/_ui-controls.scss.
const Button = forwardRef(( {
	variant = 'secondary',
	size = 'md',
	busy = false,
	pending = false,
	icon = null,
	iconOnly = false,
	label,
	href,
	filled = false,
	disabled = false,
	type,
	title,
	className = '',
	children,
	...rest
}, ref ) => {
	if ( ! VARIANTS.includes( variant ) ) {
		throw new Error( `Button variant must be one of ${ VARIANTS.join( ', ' ) }; got "${ variant }".` );
	}
	if ( ! SIZES.includes( size ) ) {
		throw new Error( `Button size must be one of ${ SIZES.join( ', ' ) }; got "${ size }".` );
	}
	if ( iconOnly && ! label && ! rest[ 'aria-label' ] ) {
		throw new Error( 'Icon-only Button requires a label for its accessible name and tooltip.' );
	}
	const classes = [
		'pandat69-ui-button',
		`pandat69-ui-button-${ variant }`,
		`pandat69-ui-button-${ size }`,
		iconOnly ? 'pandat69-ui-button-icon-only' : '',
		busy ? 'pandat69-ui-button-busy' : '',
		filled ? 'pandat69-ui-button-filled' : '',
		'pandat69-button',
		variant === 'primary' ? 'pandat69-button-primary' : '',
		variant === 'danger' ? 'pandat69-button-danger' : '',
		className,
	].filter( Boolean ).join( ' ' );
	const content = iconOnly ? (
		<>
			{ busy && <span className="pandat69-ui-button-spinner" aria-hidden="true" /> }
			{ ! busy && <span className="pandat69-ui-button-icon" aria-hidden="true">{ icon || children }</span> }
		</>
	) : (
		<>
			{ busy && <span className="pandat69-ui-button-spinner" aria-hidden="true" /> }
			{ icon && <span className="pandat69-ui-button-icon" aria-hidden="true">{ icon }</span> }
			{ children && <span className="pandat69-ui-button-label">{ children }</span> }
		</>
	);
	const tooltip = title || ( iconOnly ? label : undefined );
	const inert = busy || pending;
	if ( href ) {
		const anchorDisabled = disabled || inert;
		return (
			<a
				ref={ ref }
				href={ anchorDisabled ? undefined : href }
				className={ classes }
				title={ tooltip }
				aria-disabled={ anchorDisabled || undefined }
				aria-busy={ inert || undefined }
				aria-label={ rest[ 'aria-label' ] || ( iconOnly ? label : undefined ) }
				onClick={ ( event ) => {
					if ( anchorDisabled ) {
						event.preventDefault();
						return;
					}
					rest.onClick?.( event );
				} }
				{ ...Object.fromEntries( Object.entries( rest ).filter( ( [ key ] ) => key !== 'onClick' && key !== 'aria-label' ) ) }
			>
				{ content }
			</a>
		);
	}
	return (
		<button
			ref={ ref }
			type={ type || 'button' }
			className={ classes }
			title={ tooltip }
			disabled={ disabled }
			aria-disabled={ inert ? true : undefined }
			aria-busy={ inert || undefined }
			aria-label={ rest[ 'aria-label' ] || ( iconOnly ? label : undefined ) }
			{ ...rest }
			onClick={ ( event ) => {
				if ( inert ) {
					// Also stops a submit button from submitting the form again.
					event.preventDefault();
					return;
				}
				rest.onClick?.( event );
			} }
		>
			{ content }
		</button>
	);
} );

Button.displayName = 'Button';

export default Button;
