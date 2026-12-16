import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import {
	getDateSettings,
	resetDateFormat,
	configureFromMeta,
	formatDate,
	formatDayMonth,
	formatShortDay,
	formatLongDay,
	formatWeekdayDate,
	formatLongDate,
	formatTime,
	formatDateTime,
	formatDateTimeWithZone,
	formatMonthHeading,
	formatMonthHeadingShort,
	formatWeekdayShort,
	formatIsoDate,
	getCalendarDate,
	startOfWeek,
	addCalendarDays,
	formatDuration,
	formatDurationTotal,
	formatNumber,
} from '../src/dateFormat.mjs';
import { workLogRangeForPreset, formatWorkLogRange } from '../src/workLogUiModel.mjs';
import { workTrendBuckets } from '../src/workLogExplorerModel.mjs';

const AUCKLAND = { timeZone: 'Pacific/Auckland' };
const LOS_ANGELES = { timeZone: 'America/Los_Angeles' };

test( 'formats an instant in two time zones across midnight', () => {
	// 16:56 UTC on Saturday 12 December 2026 is already Sunday in Auckland
	// and still Saturday morning in Los Angeles.
	const instant = new Date( '2026-12-12T16:56:00Z' );
	assert.equal( formatDate( instant, AUCKLAND ), '13 Dec 2026' );
	assert.equal( formatDate( instant, LOS_ANGELES ), '12 Dec 2026' );
	assert.equal( formatShortDay( instant, AUCKLAND ), 'Sun 13 Dec' );
	assert.equal( formatShortDay( instant, LOS_ANGELES ), 'Sat 12 Dec' );
	assert.equal( formatDayMonth( instant, AUCKLAND ), '13 Dec' );
	assert.equal( formatDayMonth( instant, LOS_ANGELES ), '12 Dec' );
	assert.equal( formatLongDay( instant, AUCKLAND ), 'Sun, 13 December 2026' );
	assert.equal( formatLongDay( instant, LOS_ANGELES ), 'Sat, 12 December 2026' );
	assert.equal( formatWeekdayDate( instant, AUCKLAND ), 'Sun 13 Dec 2026' );
	assert.equal( formatWeekdayDate( instant, LOS_ANGELES ), 'Sat 12 Dec 2026' );
	assert.equal( formatWeekdayDate( '2026-12-12', AUCKLAND ), 'Sat 12 Dec 2026' );
	assert.equal( formatLongDate( instant, AUCKLAND ), '13 December 2026' );
	assert.equal( formatLongDate( '2027-06-30' ), '30 June 2027' );
	assert.equal( formatWeekdayDate( null ), '' );
	assert.equal( formatLongDate( undefined ), '' );
	assert.equal( formatDateTime( instant, AUCKLAND ), '13 Dec 2026, 05:56' );
	assert.equal( formatDateTime( instant, LOS_ANGELES ), '12 Dec 2026, 08:56' );
	assert.equal( formatTime( instant, AUCKLAND ), '05:56' );
	assert.equal( formatTime( instant, LOS_ANGELES ), '08:56' );
	assert.equal( formatMonthHeading( instant, AUCKLAND ), 'December 2026' );
	assert.equal( formatMonthHeading( instant, LOS_ANGELES ), 'December 2026' );
	assert.equal( formatMonthHeadingShort( instant, AUCKLAND ), 'Dec 2026' );
	assert.equal( formatIsoDate( instant, AUCKLAND ), '2026-12-13' );
	assert.equal( formatIsoDate( instant, LOS_ANGELES ), '2026-12-12' );
	assert.deepEqual( getCalendarDate( instant, AUCKLAND ), {
		year: 2026,
		month: 12,
		day: 13,
		weekday: 0,
	} );
} );

test( 'date and time with zone names the zone it is shown in', () => {
	const instant = new Date( '2026-12-12T16:56:00Z' );
	assert.equal(
		formatDateTimeWithZone( instant, { timeZone: 'UTC' } ),
		'12 Dec 2026, 16:56 (UTC)'
	);
	assert.equal(
		formatDateTimeWithZone( '2026-12-12 16:56:00', AUCKLAND ),
		'13 Dec 2026, 05:56 (GMT+13)'
	);
	assert.equal( formatDateTimeWithZone( null, AUCKLAND ), '' );
	assert.equal( formatDateTimeWithZone( 'not a date', AUCKLAND ), '' );
} );

test( 'short day uses the weekday of the formatted date', () => {
	const instant = new Date( '2026-12-11T16:56:00Z' );
	assert.equal( formatShortDay( instant, LOS_ANGELES ), 'Fri 11 Dec' );
} );

test( 'month heading follows the time zone across a month boundary', () => {
	const instant = new Date( '2026-12-31T16:30:00Z' );
	assert.equal( formatMonthHeading( instant, AUCKLAND ), 'January 2027' );
	assert.equal( formatMonthHeading( instant, LOS_ANGELES ), 'December 2026' );
	assert.equal( formatDate( instant, AUCKLAND ), '1 Jan 2027' );
	assert.equal( formatDate( instant, LOS_ANGELES ), '31 Dec 2026' );
} );

test( 'date-only and database UTC strings keep their calendar date', () => {
	assert.equal( formatDate( '2026-12-12', AUCKLAND ), '12 Dec 2026' );
	assert.equal( formatDate( '2026-12-12', LOS_ANGELES ), '12 Dec 2026' );
	assert.equal(
		formatDateTime( '2026-12-12 16:56:00', AUCKLAND ),
		'13 Dec 2026, 05:56'
	);
	assert.equal(
		formatDateTime( '2026-12-12 16:56:00', LOS_ANGELES ),
		'12 Dec 2026, 08:56'
	);
} );

test( 'invalid values format as empty strings', () => {
	assert.equal( formatDate( null ), '' );
	assert.equal( formatDate( undefined ), '' );
	assert.equal( formatTime( 'not a date' ), '' );
	assert.equal( formatIsoDate( '' ), '' );
} );

test( 'durations sum seconds first and round last', () => {
	assert.equal( formatDuration( 0 ), '0 s' );
	assert.equal( formatDuration( 30 ), '30 s' );
	assert.equal( formatDuration( 45 ), '45 s' );
	assert.equal( formatDuration( 59 ), '59 s' );
	assert.equal( formatDuration( 60 ), '1 min' );
	assert.equal( formatDuration( 720 ), '12 min' );
	assert.equal( formatDuration( 2700 ), '45 min' );
	assert.equal( formatDuration( 3599 ), '1 h' );
	assert.equal( formatDuration( 3900 ), '1 h 5 min' );
	assert.equal( formatDuration( 5400 ), '1 h 30 min' );
	assert.equal( formatDuration( 10800 ), '3 h' );
	assert.equal( formatDuration( -30 ), '0 s' );
	assert.equal( formatDuration( Number.NaN ), '0 s' );
	assert.equal( formatDurationTotal( [ 30, 30 ] ), '1 min' );
	assert.equal( formatDurationTotal( [ 1800, 900 ] ), '45 min' );
	assert.equal( formatDurationTotal( [] ), '0 s' );
} );

test( 'numbers use en-GB grouping', () => {
	assert.equal( formatNumber( 10000 ), '10,000' );
	assert.equal( formatNumber( 50000 ), '50,000' );
	assert.equal( formatNumber( 200000 ), '200,000' );
} );

test( 'startOfWeek honours start_of_week 0, 1 and 6 in two time zones across midnight', () => {
	// 11:00 UTC on Sunday 13 December 2026 is Monday in Auckland and
	// early Sunday in Los Angeles.
	const instant = new Date( '2026-12-13T11:00:00Z' );
	const cases = [
		[ AUCKLAND, 1, '2026-12-14' ],
		[ AUCKLAND, 0, '2026-12-13' ],
		[ AUCKLAND, 6, '2026-12-12' ],
		[ LOS_ANGELES, 1, '2026-12-07' ],
		[ LOS_ANGELES, 0, '2026-12-13' ],
		[ LOS_ANGELES, 6, '2026-12-12' ],
	];
	for ( const [ options, startOfWeekDay, expected ] of cases ) {
		const weekStart = startOfWeek( instant, {
			...options,
			startOfWeek: startOfWeekDay,
		} );
		assert.equal(
			formatIsoDate( weekStart, options ),
			expected,
			`${ options.timeZone } start ${ startOfWeekDay }`
		);
	}
	assert.equal(
		formatShortDay( startOfWeek( instant, { ...LOS_ANGELES, startOfWeek: 1 } ), LOS_ANGELES ),
		'Mon 7 Dec'
	);
	assert.equal(
		formatShortDay( startOfWeek( instant, { ...AUCKLAND, startOfWeek: 1 } ), AUCKLAND ),
		'Mon 14 Dec'
	);
} );

test( 'short weekday labels follow the en-GB formatter', () => {
	// 1 January 2023 was a Sunday; the month header walks from there.
	const labels = Array.from( { length: 7 }, ( _, i ) =>
		formatWeekdayShort( new Date( 2023, 0, 1 + i ), { timeZone: null } )
	);
	assert.deepEqual( labels, [ 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat' ] );
} );

test( 'startOfWeek accepts date-only values', () => {
	assert.equal(
		formatIsoDate(
			startOfWeek( '2026-12-12', { ...LOS_ANGELES, startOfWeek: 1 } ),
			LOS_ANGELES
		),
		'2026-12-07'
	);
	assert.equal(
		formatIsoDate( addCalendarDays( '2026-12-12', 6, LOS_ANGELES ), LOS_ANGELES ),
		'2026-12-18'
	);
} );

test( 'settings can be configured from the /meta payload shape', () => {
	try {
		configureFromMeta( { timezone: 'Pacific/Auckland', start_of_week: 0 } );
		const instant = new Date( '2026-12-12T16:56:00Z' );
		assert.equal( formatDate( instant ), '13 Dec 2026' );
		assert.equal( formatIsoDate( startOfWeek( instant ) ), '2026-12-13' );
	} finally {
		resetDateFormat();
	}
	assert.equal(
		formatDate( new Date( '2026-12-12T16:56:00Z' ), LOS_ANGELES ),
		'12 Dec 2026'
	);
} );

test( 'work log week presets begin on the configured start of week', () => {
	// The same instant is Monday 14 December in Auckland and Sunday
	// 13 December in Los Angeles.
	const now = new Date( '2026-12-13T11:00:00Z' );
	assert.deepEqual(
		workLogRangeForPreset( 'this_week', now, { ...AUCKLAND, startOfWeek: 1 } ),
		{ startDate: '2026-12-14', endDate: '2026-12-14' }
	);
	assert.deepEqual(
		workLogRangeForPreset( 'this_week', now, { ...LOS_ANGELES, startOfWeek: 1 } ),
		{ startDate: '2026-12-07', endDate: '2026-12-13' }
	);
	assert.deepEqual(
		workLogRangeForPreset( 'this_week', now, { ...LOS_ANGELES, startOfWeek: 0 } ),
		{ startDate: '2026-12-13', endDate: '2026-12-13' }
	);
	assert.deepEqual(
		workLogRangeForPreset( 'last_week', now, { ...LOS_ANGELES, startOfWeek: 6 } ),
		{ startDate: '2026-12-05', endDate: '2026-12-11' }
	);
} );

test( 'work trend week buckets begin on the configured start of week', () => {
	const rows = [
		{ work_date: '2026-12-13', duration_seconds: 600 },
		{ work_date: '2026-12-14', duration_seconds: 1200 },
	];
	const sundayStart = workTrendBuckets( rows, '2026-09-01', '2026-12-31', {
		startOfWeek: 0,
	} );
	assert.equal( sundayStart.unit, 'week' );
	assert.equal(
		sundayStart.rows.find( ( row ) => row.date === '2026-12-13' ).seconds,
		1800
	);
	const mondayStart = workTrendBuckets( rows, '2026-09-01', '2026-12-31' );
	assert.equal(
		mondayStart.rows.find( ( row ) => row.date === '2026-12-14' ).seconds,
		1200
	);
} );

test( 'work log range labels use en-GB day and month formats', () => {
	assert.equal(
		formatWorkLogRange( '2026-12-07', '2026-12-13' ),
		'7 Dec – 13 Dec 2026'
	);
	assert.equal(
		formatWorkLogRange( '2026-12-28', '2027-01-03' ),
		'28 Dec 2026 – 3 Jan 2027'
	);
	assert.equal( formatWorkLogRange( '', '' ), 'Choose dates' );
} );

test( 'no locale formatting calls remain in src outside dateFormat.mjs', () => {
	// fileURLToPath decodes the path; URL.pathname keeps a space as %20.
	const srcRoot = fileURLToPath( new URL( '../src', import.meta.url ) );
	const pattern = /\.toLocaleDateString\(|\.toLocaleTimeString\(|\.toLocaleString\(/;
	const offenders = [];
	const walk = ( directory ) => {
		for ( const entry of fs.readdirSync( directory, { withFileTypes: true } ) ) {
			const fullPath = path.join( directory, entry.name );
			if ( entry.isDirectory() ) {
				walk( fullPath );
			} else if ( fullPath !== path.join( srcRoot, 'dateFormat.mjs' ) ) {
				const text = fs.readFileSync( fullPath, 'utf8' );
				if ( pattern.test( text ) ) {
					offenders.push( path.relative( srcRoot, fullPath ) );
				}
			}
		}
	};
	walk( srcRoot );
	assert.deepEqual( offenders, [] );
} );

test( 'reads the site settings that wp_localize_script sends as strings', () => {
	const previous = globalThis.pandatask_api_settings;
	globalThis.pandatask_api_settings = { timezone: 'Pacific/Auckland', start_of_week: '0' };
	try {
		const settings = getDateSettings();
		assert.equal( settings.timeZone, 'Pacific/Auckland' );
		assert.equal( settings.startOfWeek, 0 );
	} finally {
		globalThis.pandatask_api_settings = previous;
	}
} );

test( 'the server sends the time zone and week start to the board and to /meta', () => {
	const read = ( file ) => fs.readFileSync( path.join( import.meta.dirname, '..', file ), 'utf8' );
	const assets = read( 'src/Bootstrap/AssetRegistrar.php' );
	assert.match( assets, /'timezone'\s*=>\s*wp_timezone_string\(\)/ );
	assert.match( assets, /'start_of_week'\s*=>\s*\(int\) get_option\( 'start_of_week', 1 \)/ );
	assert.match( read( 'src/Http/Rest/V1/DirectoryRouteHandler.php' ), /'start_of_week'\s*=>/ );
} );
