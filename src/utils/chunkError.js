// Webpack reports a failed lazy chunk with a ChunkLoadError, not with a
// message worth matching: the script loader sets name "ChunkLoadError"
// with a type ("missing" or "timeout") and the request URL, and the CSS
// chunk loader sets the same name plus code "CSS_CHUNK_LOAD_FAILED".
// Detecting those shapes keeps ordinary render errors going to
// AppErrorBoundary, where members see the fatal panel.
export const isChunkLoadError = ( error ) => {
	if ( ! error || typeof error !== 'object' ) {
		return false;
	}
	if ( error.name === 'ChunkLoadError' ) {
		return true;
	}
	if ( error.code === 'CSS_CHUNK_LOAD_FAILED' ) {
		return true;
	}
	return false;
};
