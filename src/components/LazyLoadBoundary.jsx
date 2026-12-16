import React from 'react';
import Button from './ui/Button';
import Modal from './Modal';
import { isChunkLoadError } from '../utils/chunkError';
import { __ } from '@wordpress/i18n';

// Local boundary for lazy chunks. A chunk that fails to load (a deploy
// replaced the plugin folder under an open board, or a network blip while
// opening a dialog) shows a reload prompt in place of that view or dialog
// body, and the rest of the board keeps working. Any other render error is
// rethrown so AppErrorBoundary still shows the fatal panel.
class LazyLoadBoundary extends React.Component {
	constructor( props ) {
		super( props );
		this.state = { error: null };
	}

	static getDerivedStateFromError( error ) {
		return { error };
	}

	componentDidCatch( error ) {
		if ( isChunkLoadError( error ) ) {
			window.console?.warn?.(
				'Pandatask could not load part of the board. Reloading the page usually fixes it.',
				error
			);
		}
	}

	render() {
		const { error } = this.state;
		if ( ! error ) {
			return this.props.children;
		}
		if ( ! isChunkLoadError( error ) ) {
			throw error;
		}
		if ( this.props.quiet ) {
			return null;
		}
		const message = (
			<div className="pandat69-chunk-error" role="alert">
				<p>
					{__( 'This part of Pandatask could not load. It may have been updated.', 'pandatask' )}
				</p>
				<Button onClick={ () => window.location.reload() }>
					{__( 'Reload', 'pandatask' )}
				</Button>
			</div>
		);
		// A lazy component that owns its own Modal has no dialog shell
		// when its chunk fails, so supply one that can still be closed.
		if ( this.props.dialogTitle ) {
			return (
				<Modal
					isOpen
					onClose={ this.props.onClose }
					title={ this.props.dialogTitle }
				>
					{ message }
				</Modal>
			);
		}
		return message;
	}
}

export default LazyLoadBoundary;
