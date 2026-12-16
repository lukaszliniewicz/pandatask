import React, { forwardRef, useRef, useState } from 'react';

const SegmentedControl = forwardRef(( {
	options,
	value,
	onChange,
	ariaLabel,
	compact = false,
	className = '',
	id,
	...rest
}, ref ) => {
	if ( ! ariaLabel ) {
		throw new Error( 'SegmentedControl requires ariaLabel.' );
	}
	if ( ! Array.isArray( options ) || options.length < 2 || options.length > 5 ) {
		throw new Error( 'SegmentedControl takes two to five options; use a select for more.' );
	}
	const optionRefs = useRef( [] );
	const [ focusedValue, setFocusedValue ] = useState( null );
	const activeValue = focusedValue ?? value;
	const classes = [
		'pandat69-ui-segmented',
		compact ? 'pandat69-ui-segmented-compact' : '',
		className,
	].filter( Boolean ).join( ' ' );

	const selectOption = ( nextValue ) => {
		if ( nextValue === value ) {
			return;
		}
		onChange?.( nextValue );
	};

	const moveFocus = ( direction ) => {
		const enabled = options.filter( ( option ) => ! option.disabled );
		if ( ! enabled.length ) {
			return;
		}
		const current = enabled.findIndex( ( option ) => option.value === activeValue );
		const start = current === -1 ? 0 : current;
		const next = enabled[ ( start + direction + enabled.length ) % enabled.length ];
		setFocusedValue( next.value );
		const index = options.findIndex( ( option ) => option.value === next.value );
		optionRefs.current[ index ]?.focus();
		selectOption( next.value );
	};

	const jumpFocus = ( toLast ) => {
		const enabled = options.filter( ( option ) => ! option.disabled );
		if ( ! enabled.length ) {
			return;
		}
		const next = toLast ? enabled[ enabled.length - 1 ] : enabled[ 0 ];
		setFocusedValue( next.value );
		const index = options.findIndex( ( option ) => option.value === next.value );
		optionRefs.current[ index ]?.focus();
		selectOption( next.value );
	};

	const handleKeyDown = ( event ) => {
		if ( event.key === 'ArrowRight' || event.key === 'ArrowDown' ) {
			event.preventDefault();
			moveFocus( 1 );
		} else if ( event.key === 'ArrowLeft' || event.key === 'ArrowUp' ) {
			event.preventDefault();
			moveFocus( - 1 );
		} else if ( event.key === 'Home' ) {
			event.preventDefault();
			jumpFocus( false );
		} else if ( event.key === 'End' ) {
			event.preventDefault();
			jumpFocus( true );
		}
	};

	return (
		<div
			ref={ ref }
			id={ id }
			className={ classes }
			role="radiogroup"
			aria-label={ ariaLabel }
			onKeyDown={ handleKeyDown }
			{ ...rest }
		>
			{ options.map( ( option, index ) => {
				const checked = option.value === value;
				return (
					<button
						key={ option.value }
						ref={ ( element ) => {
							optionRefs.current[ index ] = element;
						} }
						type="button"
						role="radio"
						aria-checked={ checked }
						aria-label={ option.label }
						title={ option.label }
						className="pandat69-ui-segmented-option"
						disabled={ option.disabled }
						tabIndex={ ! option.disabled && option.value === activeValue ? 0 : - 1 }
						onClick={ () => {
							setFocusedValue( option.value );
							selectOption( option.value );
						} }
						onFocus={ () => setFocusedValue( option.value ) }
					>
						{ option.icon && <span className="pandat69-ui-segmented-icon" aria-hidden="true">{ option.icon }</span> }
						<span className="pandat69-ui-segmented-label">{ option.label }</span>
					</button>
				);
			} ) }
		</div>
	);
} );

SegmentedControl.displayName = 'SegmentedControl';

export default SegmentedControl;
