import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
	adjustStatusColor,
	contrastRatio,
	parseColor,
	statusOnColor,
	STATUS_SURFACES,
} from '../src/statusColor.mjs';

test('status colours reach 3:1 against the surface in each appearance', () => {
	for ( const [ mode, surface ] of Object.entries( STATUS_SURFACES ) ) {
		for ( const colour of [ '#384d68', '#b7791f', '#b44545', '#76628d', '#3e8d63', '#eeeeee', '#222222' ] ) {
			const adjusted = adjustStatusColor( colour, { mode } );
			assert.ok(
				contrastRatio( adjusted, surface ) >= 3,
				`${mode}: ${colour} adjusted to ${adjusted} should reach 3:1 against ${surface}`,
			);
		}
	}
});

test('a colour that already passes is returned unchanged apart from casing', () => {
	assert.equal( adjustStatusColor( '#384D68', { mode: 'light' } ), '#384d68' );
	assert.equal( adjustStatusColor( '#9ecbff', { mode: 'dark' } ), '#9ecbff' );
});

test('dark mode lightens a navy picked for light mode, light mode darkens a pale picked colour', () => {
	const dark = adjustStatusColor( '#384d68', { mode: 'dark' } );
	assert.ok( contrastRatio( dark, STATUS_SURFACES.dark ) >= 3 );
	assert.notEqual( dark, '#384d68' );
	const light = adjustStatusColor( '#eeeeee', { mode: 'light' } );
	assert.ok( contrastRatio( light, STATUS_SURFACES.light ) >= 3 );
});

test('text chosen for a status colour reaches 4.5:1 on the colour', () => {
	for ( const colour of [ '#384d68', '#b7791f', '#f7d77c', '#9ecbff', '#22633d', '#ffffff', '#000000' ] ) {
		const text = statusOnColor( colour );
		assert.ok(
			contrastRatio( text, colour ) >= 4.5,
			`${text} on ${colour} should reach 4.5:1`,
		);
	}
});

test('a pill tint keeps the adjusted dot at 3:1 against its tinted background', () => {
	for ( const mode of [ 'light', 'dark' ] ) {
		const surface = parseColor( STATUS_SURFACES[ mode ] );
		const adjusted = adjustStatusColor( '#384d68', { mode, blend: 0.12 } );
		const tint = parseColor( adjusted ).map(
			( channel, index ) => Math.round( channel * 0.12 + surface[ index ] * 0.88 ),
		);
		const tintHex = '#' + tint.map( ( channel ) => channel.toString( 16 ).padStart( 2, '0' ) ).join( '' );
		assert.ok(
			contrastRatio( adjusted, tintHex ) >= 3,
			`${mode}: ${adjusted} should reach 3:1 against its pill tint ${tintHex}`,
		);
	}
});

test('token references and unparseable values pass through for CSS to resolve', () => {
	assert.equal(
		adjustStatusColor( 'var(--pandatask-status-warning)', { mode: 'dark' } ),
		'var(--pandatask-status-warning)',
	);
	assert.equal( adjustStatusColor( '', { mode: 'light' } ), '' );
	assert.equal( adjustStatusColor( undefined, { mode: 'light' } ), undefined );
	assert.equal( parseColor( 'var(--pandatask-status-warning)' ), null );
	assert.equal( parseColor( 'rgb(56, 77, 104)' ).join( ',' ), '56,77,104' );
});
