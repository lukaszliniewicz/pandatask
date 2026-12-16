import React, { useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import AppearanceControl from '../../src/appearance/AppearanceControl';
import { attachOwnAppearance } from '../../src/appearance/preference';
import { StatusDot, StatusPill, Switch } from '../../src/components/ui';
import { serializeMermaidFigure } from '../../src/rich-content/mermaidContent.mjs';
import { renderMermaidFigures } from '../../src/rich-content/renderMermaid';

const diagramHtml = serializeMermaidFigure( {
	source: 'flowchart LR\nA[Start] --> B[Done]',
	title: 'Flow',
} );
const TONES = [ 'neutral', 'info', 'progress', 'success', 'warning', 'danger' ];

const Fixture = () => {
	const boundaryRef = useRef( null );
	const diagramRef = useRef( null );
	const [ mine, setMine ] = useState( false );

	useEffect( () => {
		window.__v02Boot = 'boot-marker';
	}, [] );

	useEffect( () => {
		const boundary = boundaryRef.current;
		const release = boundary ? attachOwnAppearance( boundary ) : undefined;
		return () => {
			if ( typeof release === 'function' ) release();
		};
	}, [] );

	useEffect( () => {
		if ( diagramRef.current ) {
			void renderMermaidFigures( diagramRef.current );
		}
	}, [] );

	return (
		<main
			id="boundary"
			ref={ boundaryRef }
			className="pandat69-root pandat69-container"
			data-pandatask-mode="light"
			style={ { padding: '16px', maxWidth: '900px' } }
		>
			<h1>Appearance parity</h1>
			<p id="board-marker">Board marker</p>
			<AppearanceControl />

			<section id="switch-bar" style={ { background: 'var(--pandatask-color-sunken)', padding: '8px' } }>
				<Switch id="switch-off" label="Show my assigned tasks only" checked={ mine } onChange={ setMine }>
					Mine
				</Switch>{ ' ' }
				<Switch id="switch-on" label="Show done tasks" checked={ true } onChange={ () => {} }>
					Done
				</Switch>
			</section>

			<section id="statuses">
				{ TONES.map( ( tone ) => (
					<React.Fragment key={ tone }>
						<StatusPill tone={ tone }>{ tone }</StatusPill>{ ' ' }
						<StatusDot tone={ tone } label={ tone } />{ ' ' }
					</React.Fragment>
				) ) }
				<StatusPill id="pill-custom" color="#384d68">In progress</StatusPill>{ ' ' }
				<StatusPill id="pill-custom-pale" color="#eeeeee">Pale</StatusPill>{ ' ' }
				<StatusDot id="dot-custom" color="#384d68" />{ ' ' }
				<StatusDot id="dot-custom-pale" color="#eeeeee" />
			</section>

			<div ref={ diagramRef } dangerouslySetInnerHTML={ { __html: diagramHtml } } />
		</main>
	);
};

createRoot( document.getElementById( 'root' ) ).render( <Fixture /> );
