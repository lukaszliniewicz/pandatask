import { __ } from '@wordpress/i18n';
import { createRandomId } from '../utils/randomId.js';

export {
	capturePendingNote,
	prepareCaptureRepair,
	createPendingNoteAction,
} from '../../shared/notes/note-capture.js';

export const safeNoteSourceUrl = ( value ) => {
	try {
		const url = new URL( value );
		return [ 'http:', 'https:' ].includes( url.protocol ) &&
			! url.username &&
			! url.password &&
			value.length <= 2048
			? url.href
			: null;
	} catch {
		return null;
	}
};

export const readNoteImage = ( file, kind = 'image' ) =>
	new Promise( ( resolve, reject ) => {
		if (
			! [ 'image/png', 'image/jpeg', 'image/webp' ].includes(
				file.type
			) ||
			file.size > 5 * 1024 * 1024
		) {
			reject(
				new Error(
					__(
						'Choose a PNG, JPEG or WebP image up to 5 MiB.',
						'pandatask'
					)
				)
			);
			return;
		}
		const reader = new globalThis.FileReader();
		reader.onerror = () =>
			reject(
				new Error( __( 'The image could not be read.', 'pandatask' ) )
			);
		reader.onload = () =>
			resolve( {
				asset_capture_id: createRandomId(),
				filename: file.name,
				kind,
				alt: '',
				content_base64: String( reader.result ).split( ',' )[ 1 ],
			} );
		reader.readAsDataURL( file );
	} );

export const noteImagePreview = ( asset ) => {
	const extension = /\.(png|jpe?g|webp)$/i
		.exec( asset.filename || '' )?.[ 1 ]
		?.toLowerCase();
	const mime =
		{
			png: 'image/png',
			webp: 'image/webp',
			jpg: 'image/jpeg',
			jpeg: 'image/jpeg',
		}[ extension ] || null;
	return mime &&
		typeof asset.content_base64 === 'string' &&
		/^[A-Za-z0-9+/=]+$/.test( asset.content_base64 )
		? `data:${ mime };base64,${ asset.content_base64 }`
		: undefined;
};
