/**
 * Minimal PNG reader, writer and comparator for the visual baselines.
 * Supports the 8-bit, non-interlaced images Chromium produces.
 */
import zlib from 'node:zlib';

const signature = Buffer.from( [ 137, 80, 78, 71, 13, 10, 26, 10 ] );

function channelsFor( colorType ) {
	return { 0: 1, 2: 3, 4: 2, 6: 4 }[ colorType ] ?? null;
}

function decodePng( buffer ) {
	if ( ! buffer.subarray( 0, 8 ).equals( signature ) ) throw new Error( 'Not a PNG file.' );
	let offset = 8;
	let width, height, bitDepth, colorType, interlace;
	const chunks = [];
	while ( offset < buffer.length ) {
		const length = buffer.readUInt32BE( offset );
		const type = buffer.toString( 'ascii', offset + 4, offset + 8 );
		const data = buffer.subarray( offset + 8, offset + 8 + length );
		offset += 12 + length;
		if ( type === 'IHDR' ) {
			width = data.readUInt32BE( 0 );
			height = data.readUInt32BE( 4 );
			bitDepth = data[ 8 ];
			colorType = data[ 9 ];
			interlace = data[ 12 ];
		} else if ( type === 'IDAT' ) {
			chunks.push( data );
		} else if ( type === 'IEND' ) {
			break;
		}
	}
	const channels = channelsFor( colorType );
	if ( bitDepth !== 8 || interlace !== 0 || ! channels ) throw new Error( `Unsupported PNG (bit depth ${ bitDepth }, colour type ${ colorType }, interlace ${ interlace }).` );
	const raw = zlib.inflateSync( Buffer.concat( chunks ) );
	const stride = width * channels;
	const pixels = Buffer.alloc( stride * height );
	let previous = Buffer.alloc( stride );
	for ( let row = 0; row < height; row++ ) {
		const filter = raw[ row * ( stride + 1 ) ];
		const line = Buffer.from( raw.subarray( row * ( stride + 1 ) + 1, ( row + 1 ) * ( stride + 1 ) ) );
		for ( let index = 0; index < stride; index++ ) {
			const left = index >= channels ? line[ index - channels ] : 0;
			const up = previous[ index ];
			const corner = index >= channels ? previous[ index - channels ] : 0;
			if ( filter === 1 ) line[ index ] = ( line[ index ] + left ) & 255;
			else if ( filter === 2 ) line[ index ] = ( line[ index ] + up ) & 255;
			else if ( filter === 3 ) line[ index ] = ( line[ index ] + Math.floor( ( left + up ) / 2 ) ) & 255;
			else if ( filter === 4 ) {
				const estimate = left + up - corner;
				const a = Math.abs( estimate - left );
				const b = Math.abs( estimate - up );
				const c = Math.abs( estimate - corner );
				line[ index ] = ( line[ index ] + ( a <= b && a <= c ? left : b <= c ? up : corner ) ) & 255;
			} else if ( filter !== 0 ) throw new Error( `Unsupported PNG filter ${ filter }.` );
		}
		line.copy( pixels, row * stride );
		previous = line;
	}
	return { width, height, channels, pixels };
}

const crcTable = Array.from( { length: 256 }, ( _, entry ) => {
	let value = entry;
	for ( let bit = 0; bit < 8; bit++ ) value = value & 1 ? 0xedb88320 ^ ( value >>> 1 ) : value >>> 1;
	return value >>> 0;
} );

function crc32( buffer ) {
	let crc = 0xffffffff;
	for ( const byte of buffer ) crc = crcTable[ ( crc ^ byte ) & 0xff ] ^ ( crc >>> 8 );
	return ( crc ^ 0xffffffff ) >>> 0;
}

function chunk( type, payload ) {
	const header = Buffer.alloc( 8 );
	header.writeUInt32BE( payload.length, 0 );
	header.write( type, 4, 'ascii' );
	const crc = Buffer.alloc( 4 );
	crc.writeUInt32BE( crc32( Buffer.concat( [ header.subarray( 4 ), payload ] ) ) );
	return Buffer.concat( [ header, payload, crc ] );
}

function encodePng( { width, height, pixels } ) {
	const stride = width * 4;
	const raw = Buffer.alloc( ( stride + 1 ) * height );
	for ( let row = 0; row < height; row++ ) pixels.copy( raw, row * ( stride + 1 ) + 1, row * stride, ( row + 1 ) * stride );
	const header = Buffer.alloc( 13 );
	header.writeUInt32BE( width, 0 );
	header.writeUInt32BE( height, 4 );
	header[ 8 ] = 8;
	header[ 9 ] = 6;
	return Buffer.concat( [
		signature,
		chunk( 'IHDR', header ),
		chunk( 'IDAT', zlib.deflateSync( raw ) ),
		chunk( 'IEND', Buffer.alloc( 0 ) ),
	] );
}

function toRgba( image ) {
	if ( image.channels === 4 ) return image.pixels;
	const pixels = Buffer.alloc( image.width * image.height * 4, 255 );
	for ( let index = 0; index < image.width * image.height; index++ ) {
		const source = index * image.channels;
		const target = index * 4;
		if ( image.channels === 1 ) {
			pixels[ target ] = pixels[ target + 1 ] = pixels[ target + 2 ] = image.pixels[ source ];
		} else if ( image.channels === 2 ) {
			pixels[ target ] = pixels[ target + 1 ] = pixels[ target + 2 ] = image.pixels[ source ];
			pixels[ target + 3 ] = image.pixels[ source + 1 ];
		} else {
			image.pixels.copy( pixels, target, source, source + 3 );
		}
	}
	return pixels;
}

/**
 * Compares two PNG buffers with a perceptual colour distance. A pixel counts
 * as changed when its YIQ distance exceeds the pixelmatch default threshold
 * (0.1), which ignores anti-aliasing noise but not layout or state changes.
 * Returns the number of changed pixels and a diff image.
 */
export function comparePng( expectedBuffer, actualBuffer, { threshold = 0.1 } = {} ) {
	const expected = decodePng( expectedBuffer );
	const actual = decodePng( actualBuffer );
	if ( expected.width !== actual.width || expected.height !== actual.height ) {
		return { different: true, reason: `size ${ actual.width }x${ actual.height } instead of ${ expected.width }x${ expected.height }`, differing: actual.width * actual.height, diff: null };
	}
	const first = toRgba( expected );
	const second = toRgba( actual );
	const maxDelta = 35215 * threshold * threshold;
	const diff = Buffer.alloc( first.length );
	let differing = 0;
	for ( let index = 0; index < first.length; index += 4 ) {
		const delta = colorDelta( first, second, index );
		if ( delta > maxDelta ) {
			differing++;
			diff[ index ] = 220;
			diff[ index + 1 ] = 30;
			diff[ index + 2 ] = 30;
			diff[ index + 3 ] = 255;
		} else {
			diff[ index ] = 235;
			diff[ index + 1 ] = 235;
			diff[ index + 2 ] = 235;
			diff[ index + 3 ] = 255;
		}
	}
	return {
		different: differing > 0,
		reason: differing ? `${ differing } differing pixel(s)` : '',
		differing,
		diff: differing ? encodePng( { width: expected.width, height: expected.height, pixels: diff } ) : null,
	};
}

// Squared YIQ distance, the same measure pixelmatch uses.
function colorDelta( first, second, index ) {
	const [ r1, g1, b1 ] = first.subarray( index, index + 3 );
	const [ r2, g2, b2 ] = second.subarray( index, index + 3 );
	const y = 0.29889531 * ( r1 - r2 ) + 0.58662247 * ( g1 - g2 ) + 0.11448223 * ( b1 - b2 );
	const i = 0.59597799 * ( r1 - r2 ) - 0.2741761 * ( g1 - g2 ) - 0.32180189 * ( b1 - b2 );
	const q = 0.21147017 * ( r1 - r2 ) - 0.52261711 * ( g1 - g2 ) + 0.31114694 * ( b1 - b2 );
	return 0.5053 * y * y + 0.299 * i * i + 0.1957 * q * q;
}
