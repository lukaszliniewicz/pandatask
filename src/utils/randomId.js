import { __ } from '@wordpress/i18n';
// crypto.randomUUID() exists only in secure contexts: HTTPS pages,
// localhost, and extension pages. Pandatask also runs on plain HTTP
// installs (a LAN or staging hostname), where calling it throws, in
// NoteForm before the form can even render. crypto.getRandomValues()
// is available there, so build a version 4 UUID from it instead.
// There is deliberately no Math.random fallback: these values are
// capture and draft identities, and a predictable one could collide
// with or guess another capture.
export const createRandomId = () => {
	const cryptoObject = globalThis.crypto;

	if ( typeof cryptoObject?.randomUUID === 'function' ) {
		return cryptoObject.randomUUID();
	}

	if ( typeof cryptoObject?.getRandomValues !== 'function' ) {
		throw new Error(
			__(
				'This browser cannot generate a secure random ID. Open Pandatask over HTTPS and try again.',
				'pandatask'
			)
		);
	}

	const bytes = new Uint8Array( 16 );
	cryptoObject.getRandomValues( bytes );
	// Stamp the RFC 4122 version (4 in the high nibble of byte 6) and
	// variant (10 in the high bits of byte 8), keeping the random rest.
	bytes[ 6 ] = ( bytes[ 6 ] % 16 ) + 64;
	bytes[ 8 ] = ( bytes[ 8 ] % 64 ) + 128;
	const hex = Array.from( bytes, ( byte ) =>
		byte.toString( 16 ).padStart( 2, '0' )
	).join( '' );
	return `${ hex.slice( 0, 8 ) }-${ hex.slice( 8, 12 ) }-${ hex.slice(
		12,
		16
	) }-${ hex.slice( 16, 20 ) }-${ hex.slice( 20 ) }`;
};
