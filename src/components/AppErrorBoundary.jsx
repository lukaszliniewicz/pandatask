import React from 'react';
import { __ } from '@wordpress/i18n';

class AppErrorBoundary extends React.Component {
	constructor( props ) {
		super( props );
		this.state = { error: null };
	}

	static getDerivedStateFromError( error ) {
		return { error };
	}

	componentDidCatch( error, info ) {
		// Keep diagnostics available to site operators without rendering details
		// that may contain upstream response data.
		window.console?.error?.( 'Pandatask rendering error', error, info );
	}

	render() {
		if ( ! this.state.error ) {
			return this.props.children;
		}

		return (
			<div className="pandat69-error pandat69-fatal-error" role="alert">
				<strong>{__( 'Pandatask could not render this view.', 'pandatask' )}</strong>
				<p>
					{__( 'Refresh the page to retry loading the application. Your saved tasks have not been changed.', 'pandatask' )}
				</p>
				<button type="button" onClick={ () => window.location.reload() }>
					{__( 'Refresh Pandatask', 'pandatask' )}
				</button>
			</div>
		);
	}
}

export default AppErrorBoundary;
