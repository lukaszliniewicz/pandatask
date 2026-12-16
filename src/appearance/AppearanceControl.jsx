import React, { useEffect, useState } from 'react';
import Icon from '../components/Icon';
import { Menu, MenuItem } from '../components/ui';
import { __, sprintf } from '@wordpress/i18n';
import { APPEARANCE_CHOICES, getControlSource } from './preference';

export default function AppearanceControl() {
	const source = getControlSource();
	const choices = source.choices || APPEARANCE_CHOICES;
	const [ state, setState ] = useState( () => source.getState() );
	useEffect( () => source.subscribe( setState ), [ source ] );

	if ( ! state ) return null;

	const current = choices.find( ( choice ) => choice.value === state.preference ) || choices[ 0 ];
	const note = typeof source.note === 'function' ? source.note( state ) : null;

	return (
		<div>
			<Menu
				label={ __( 'Appearance', 'pandatask' ) }
				align="end"
				trigger={
					<button
						type="button"
						className="pandat69-header-icon-button"
						aria-label={ sprintf(
							/* translators: %s: selected appearance choice. */
							__( 'Appearance: %s', 'pandatask' ),
							current.label
						) }
						title={ __( 'Appearance', 'pandatask' ) }
					>
						<Icon name={ current.icon } />
					</button>
				}
			>
				<p className="pandat69-ui-menu-heading">
					{ __( 'Appearance', 'pandatask' ) }
				</p>
				{ choices.map( ( choice ) => (
					<MenuItem
						key={ choice.value }
						icon={ choice.icon }
						checked={ choice.value === current.value }
						onClick={ () => source.setPreference( choice.value ) }
					>
						{ choice.label }
					</MenuItem>
				) ) }
				{ note && <p className="pandat69-ui-menu-note">{ note }</p> }
			</Menu>
		</div>
	);
}
