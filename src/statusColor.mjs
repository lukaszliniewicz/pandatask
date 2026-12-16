// Status colours members pick are stored as one hex value, but the same
// value can vanish on a dark surface (PT-UX-057). These helpers adjust a
// picked colour at render time until it meets the UI_SYSTEM ratios: 3:1
// against the surface for a dot, 4.5:1 for text sitting on the colour.
// Token references (var(--pandatask-status-*)) are not colours a script can
// measure, so they pass through and CSS resolves the per-appearance value.

export const STATUS_SURFACES = {
	light: '#ffffff',
	dark: '#18222e',
};

export const parseColor = ( value ) => {
	if ( typeof value !== 'string' ) {
		return null;
	}
	const text = value.trim().toLowerCase();
	if ( text.startsWith( '#' ) ) {
		let hex = text.slice( 1 );
		if ( hex.length === 3 || hex.length === 4 ) {
			hex = hex
				.split( '' )
				.map( ( digit ) => digit + digit )
				.join( '' );
		}
		if ( ! /^[0-9a-f]{6}(?:[0-9a-f]{2})?$/.test( hex ) ) {
			return null;
		}
		return [ 0, 2, 4 ].map( ( offset ) =>
			parseInt( hex.slice( offset, offset + 2 ), 16 )
		);
	}
	const rgb = /^rgba?\(([^)]+)\)$/.exec( text );
	if ( rgb ) {
		const parts = rgb[ 1 ]
			.split( '/' )[ 0 ]
			.trim()
			.split( /[\s,]+/ )
			.map( Number );
		if (
			parts.length >= 3 &&
			parts.every( ( part ) => Number.isFinite( part ) )
		) {
			return parts.slice( 0, 3 );
		}
	}
	return null;
};

const toHex = ( channels ) =>
	'#' +
	channels
		.map( ( channel ) =>
			Math.round( channel ).toString( 16 ).padStart( 2, '0' )
		)
		.join( '' );

const luminance = ( [ red, green, blue ] ) => {
	const channel = ( value ) => {
		const scaled = value / 255;
		return scaled <= 0.04045
			? scaled / 12.92
			: ( ( scaled + 0.055 ) / 1.055 ) ** 2.4;
	};
	return (
		0.2126 * channel( red ) +
		0.7152 * channel( green ) +
		0.0722 * channel( blue )
	);
};

export const contrastRatio = ( foreground, background ) => {
	const first = parseColor( foreground );
	const second = parseColor( background );
	if ( ! first || ! second ) {
		return 0;
	}
	const lumFirst = luminance( first );
	const lumSecond = luminance( second );
	return (
		( Math.max( lumFirst, lumSecond ) + 0.05 ) /
		( Math.min( lumFirst, lumSecond ) + 0.05 )
	);
};

// Adjustment mixes the colour toward black (light appearance) or white
// (dark), which keeps its hue while the contrast climbs to the minimum.

// blend, when set, is the share of the colour in a tinted pill background
// mixed with the surface (StatusPill uses 12%), so the dot also clears 3:1
// against the tint it sits on.
export const adjustStatusColor = (
	color,
	{ mode = 'light', surface, blend = 0, minimum = 3 } = {}
) => {
	const channels = parseColor( color );
	if ( ! channels ) {
		return color;
	}
	const surfaceColor =
		parseColor( surface ) ||
		parseColor( STATUS_SURFACES[ mode === 'dark' ? 'dark' : 'light' ] );
	const effectiveBackground = ( candidate ) => {
		if ( ! blend ) {
			return surfaceColor;
		}
		return candidate.map(
			( channel, index ) =>
				channel * blend + surfaceColor[ index ] * ( 1 - blend )
		);
	};
	const ratioFor = ( candidate ) => {
		const bg = luminance( effectiveBackground( candidate ) );
		const fg = luminance( candidate );
		return ( Math.max( fg, bg ) + 0.05 ) / ( Math.min( fg, bg ) + 0.05 );
	};
	if ( ratioFor( channels ) >= minimum ) {
		return toHex( channels );
	}
	const target = mode === 'dark' ? [ 255, 255, 255 ] : [ 0, 0, 0 ];
	for ( let step = 1; step <= 100; step++ ) {
		const mixed = channels.map(
			( channel, index ) =>
				channel + ( target[ index ] - channel ) * ( step / 100 )
		);
		const rounded = parseColor( toHex( mixed ) );
		if ( ratioFor( rounded ) >= minimum ) {
			return toHex( rounded );
		}
	}
	return toHex( target );
};

// Black or white, whichever reads better on the colour. The better of the
// two always reaches at least 4.5:1, because their ratios multiply to 21.
export const statusOnColor = ( color ) => {
	const channels = parseColor( color );
	if ( ! channels ) {
		return '#000000';
	}
	const lum = luminance( channels );
	const onBlack = ( lum + 0.05 ) / 0.05;
	const onWhite = 1.05 / ( lum + 0.05 );
	return onBlack >= onWhite ? '#000000' : '#ffffff';
};
