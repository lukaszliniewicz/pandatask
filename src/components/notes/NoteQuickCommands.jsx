import React, { useEffect, useId, useRef, useState } from 'react';
import Button from '../ui/Button';
import TextInput from '../ui/TextInput';
import { __ } from '@wordpress/i18n';

const choices = [
	{ token: '/c', target: 'category', label: __( 'Choose category', 'pandatask' ) },
	{ token: '/sp', target: 'project', label: __( 'Link a project', 'pandatask' ) },
	{ token: '/st', target: 'task', label: __( 'Link a task', 'pandatask' ) },
	{ token: '/sn', target: 'note', label: __( 'Link another note', 'pandatask' ) },
	{ token: '/sb', target: 'audience', label: __( 'Choose audience', 'pandatask' ) },
	{
		token: '/i',
		aliases: [ '/ai' ],
		target: 'instructions',
		label: __( 'Keep agent instructions', 'pandatask' ),
	},
];

const NoteQuickCommands = ( { existingNote, onChoose, onCancel } ) => {
	const id = useId();
	const input = useRef( null );
	const [ search, setSearch ] = useState( '/' );
	const [ active, setActive ] = useState( 0 );
	const token = search.trim().split( /\s+/ )[ 0 ].toLocaleLowerCase();
	const argument = search.trim().split( /\s+/ ).slice( 1 ).join( ' ' );
	const results = choices.filter(
		( choice ) =>
			( ! existingNote ||
				! [ 'audience', 'project', 'task', 'note' ].includes(
					choice.target
				) ) &&
			( [ choice.token, ...( choice.aliases || [] ) ].some( ( value ) =>
				value.startsWith( token )
			) ||
				choice.label
					.toLocaleLowerCase()
					.includes( search.toLocaleLowerCase() ) )
	);
	useEffect( () => {
		input.current?.focus();
	}, [] );
	return (
		<section
			className="pandat69-note-organize"
			aria-label={__( 'Note commands', 'pandatask' )}
			onKeyDown={ ( event ) => {
				if ( event.isComposing ) return;
				if ( event.key === 'Escape' ) {
					event.preventDefault();
					event.stopPropagation();
					onCancel( search );
				} else if ( event.key === 'Enter' ) {
					event.preventDefault();
					if (
						! event.ctrlKey &&
						! event.metaKey &&
						results[ active ]
					)
						onChoose( results[ active ].target, argument );
				} else if (
					[ 'ArrowDown', 'ArrowUp' ].includes( event.key ) &&
					results.length
				) {
					event.preventDefault();
					setActive(
						( value ) =>
							( value +
								( event.key === 'ArrowDown'
									? 1
									: results.length - 1 ) ) %
							results.length
					);
				}
			} }
		>
			<label htmlFor={ id }>{__( 'Quick command', 'pandatask' )}</label>
			<TextInput
				id={ id }
				ref={ input }
				role="combobox"
				aria-autocomplete="list"
				aria-expanded="true"
				aria-controls={ `${ id }-options` }
				aria-activedescendant={
					results[ active ] ? `${ id }-${ active }` : undefined
				}
				value={ search }
				onChange={ ( event ) => {
					setSearch( event.target.value );
					setActive( 0 );
				} }
			/>
			<ul
				id={ `${ id }-options` }
				role="listbox"
				aria-label={__( 'Note command choices', 'pandatask' )}
				className="pandat69-note-reference-results"
			>
				{ results.map( ( choice, index ) => (
					<li role="presentation" key={ choice.target }>
						<button
							type="button"
							className="pandat69-note-reference-button"
							role="option"
							id={ `${ id }-${ index }` }
							aria-selected={ active === index }
							onFocus={ () => setActive( index ) }
							onClick={ () =>
								onChoose( choice.target, argument )
							}
						>
							{ choice.token } · { choice.label }
						</button>
					</li>
				) ) }
			</ul>
			{ ! results.length && <p role="status">{__( 'No matching command.', 'pandatask' )}</p> }
			<p className="pandat69-ui-field-hint">
				{__( '↑ ↓ to choose · Enter to confirm · Esc keeps the slash text.', 'pandatask' )}
			</p>
			<Button
				onClick={ () => onCancel( search ) }
			>
				{__( 'Keep typing', 'pandatask' )}
			</Button>
		</section>
	);
};

export default NoteQuickCommands;
