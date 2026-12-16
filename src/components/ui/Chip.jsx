import React, { forwardRef } from 'react';
import Icon from '../Icon';
import { STATUS_TONES } from './StatusDot';

const Chip = forwardRef(( {
	tone = 'neutral',
	icon = null,
	onRemove,
	removeLabel,
	onMenu,
	menuLabel,
	className = '',
	children,
	...rest
}, ref ) => {
	if ( ! STATUS_TONES.includes( tone ) ) {
		throw new Error( `Chip tone must be one of ${ STATUS_TONES.join( ', ' ) }; got "${ tone }".` );
	}
	if ( onRemove && ! removeLabel ) {
		throw new Error( 'Chip with onRemove requires removeLabel.' );
	}
	if ( onMenu && ! menuLabel ) {
		throw new Error( 'Chip with onMenu requires menuLabel.' );
	}
	const classes = [
		'pandat69-ui-chip',
		tone !== 'neutral' ? `pandat69-ui-chip-${ tone }` : '',
		className,
	].filter( Boolean ).join( ' ' );
	return (
		<span ref={ ref } className={ classes } { ...rest }>
			{ icon && <span className="pandat69-ui-chip-icon" aria-hidden="true">{ icon }</span> }
			<span className="pandat69-ui-chip-label">{ children }</span>
			{ onRemove && (
				<button type="button" className="pandat69-ui-chip-action" aria-label={ removeLabel } title={ removeLabel } onClick={ onRemove }>
					<Icon name="x" size={ 14 } />
				</button>
			) }
			{ onMenu && (
				<button type="button" className="pandat69-ui-chip-action" aria-label={ menuLabel } title={ menuLabel } aria-haspopup="menu" onClick={ onMenu }>
					<Icon name="more" size={ 14 } />
				</button>
			) }
		</span>
	);
} );

Chip.displayName = 'Chip';

export default Chip;
