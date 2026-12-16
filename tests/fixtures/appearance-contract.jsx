import React, { useEffect, useRef } from 'react';
import { createRoot } from 'react-dom/client';
import AppearanceControl from '../../src/appearance/AppearanceControl';
import { attachOwnAppearance } from '../../src/appearance/preference';

const Fixture = () => {
	const ref = useRef( null );
	useEffect( () => {
		const root = ref.current;
		const adapter = window.PandataskAppearanceAdapter;
		if ( typeof adapter?.mount === 'function' ) {
			return adapter.mount( root );
		}
		return attachOwnAppearance( root );
	}, [] );
	return (
		<main id="boundary" ref={ ref } className="pandat69-root" data-testid="board">
			<h1>Appearance palette</h1>
			<p id="board-marker">Board marker</p>
			<AppearanceControl />
			<section id="nested-surface" className="pandatask-container">
				<h2>Nested surface</h2>
			</section>
			<div id="probe-anchor" />
		</main>
	);
};

createRoot( document.getElementById( 'root' ) ).render( <Fixture /> );
