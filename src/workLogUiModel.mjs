import {
	formatDate,
	formatDayMonth,
	formatIsoDate,
	getCalendarDate,
	getDateSettings,
} from './dateFormat.mjs';
import { __ } from '@wordpress/i18n';

export const WORK_LOG_RANGE_PRESETS = [
	{ value: 'last_7_days', label: __( 'Last 7 days', 'pandatask' ) },
	{ value: 'this_week', label: __( 'This week', 'pandatask' ) },
	{ value: 'last_week', label: __( 'Last week', 'pandatask' ) },
	{ value: 'this_month', label: __( 'This month', 'pandatask' ) },
	{ value: 'last_month', label: __( 'Last month', 'pandatask' ) },
	{ value: 'last_30_days', label: __( 'Last 30 days', 'pandatask' ) },
	{ value: 'this_year', label: __( 'This year', 'pandatask' ) },
	{ value: 'custom', label: __( 'Custom dates', 'pandatask' ) },
];

export const toLocalIsoDate = ( value ) => {
	const date = value instanceof Date ? value : new Date( value );
	const year = date.getFullYear();
	const month = String( date.getMonth() + 1 ).padStart( 2, '0' );
	const day = String( date.getDate() ).padStart( 2, '0' );
	return `${ year }-${ month }-${ day }`;
};

const shiftIsoDays = ( isoDate, days ) => {
	const date = new Date( `${ isoDate }T12:00:00Z` );
	date.setUTCDate( date.getUTCDate() + days );
	return date.toISOString().slice( 0, 10 );
};

const isoDate = ( year, month, day ) =>
	`${ year }-${ String( month ).padStart( 2, '0' ) }-${ String(
		day
	).padStart( 2, '0' ) }`;

export const workLogRangeForPreset = (
	preset,
	now = new Date(),
	options = {}
) => {
	const settings = getDateSettings( options );
	const todayDate = getCalendarDate( now, settings );
	const today = formatIsoDate( now, settings );
	if ( ! todayDate || ! today ) {
		return { startDate: '', endDate: '' };
	}
	const daysSinceWeekStart =
		( todayDate.weekday - settings.startOfWeek + 7 ) % 7;

	if ( preset === 'last_7_days' ) {
		return {
			startDate: shiftIsoDays( today, -6 ),
			endDate: today,
		};
	}

	if ( preset === 'this_week' ) {
		return {
			startDate: shiftIsoDays( today, -daysSinceWeekStart ),
			endDate: today,
		};
	}
	if ( preset === 'last_week' ) {
		return {
			startDate: shiftIsoDays( today, -daysSinceWeekStart - 7 ),
			endDate: shiftIsoDays( today, -daysSinceWeekStart - 1 ),
		};
	}
	if ( preset === 'last_month' ) {
		const lastMonth = new Date(
			Date.UTC( todayDate.year, todayDate.month - 2, 1 )
		);
		const year = lastMonth.getUTCFullYear();
		const month = lastMonth.getUTCMonth() + 1;
		const endDay = new Date( Date.UTC( year, month, 0 ) ).getUTCDate();
		return {
			startDate: isoDate( year, month, 1 ),
			endDate: isoDate( year, month, endDay ),
		};
	}
	if ( preset === 'this_year' ) {
		return {
			startDate: isoDate( todayDate.year, 1, 1 ),
			endDate: today,
		};
	}

	if ( preset === 'this_month' ) {
		return {
			startDate: isoDate( todayDate.year, todayDate.month, 1 ),
			endDate: today,
		};
	}

	return {
		startDate: shiftIsoDays( today, -29 ),
		endDate: today,
	};
};

export const formatWorkLogRange = ( startDate, endDate, options = {} ) => {
	if ( ! startDate || ! endDate ) {
		return __( 'Choose dates', 'pandatask' );
	}
	const settings = options && typeof options === 'object' ? options : {};
	const start =
		startDate.slice( 0, 4 ) === endDate.slice( 0, 4 )
			? formatDayMonth( startDate, settings )
			: formatDate( startDate, settings );
	return `${ start } – ${ formatDate( endDate, settings ) }`;
};

const csvCell = ( value ) => {
	const text = String( value ?? '' );
	// Spreadsheet formula guard (F14-01, OWASP): prefix cells starting
	// with a formula character, including behind leading whitespace a
	// spreadsheet importer would trim, and cells starting with tab or
	// carriage return themselves.
	const firstSignificant = text
		.replace( /^[\uFEFF \t\r\n]+/, '' )
		.charAt( 0 );
	const spreadsheetSafe =
		/^[\t\r]/.test( text ) || /^[=+\-@|%]/.test( firstSignificant )
			? `'${ text }`
			: text;
	return `"${ spreadsheetSafe.replaceAll( '"', '""' ) }"`;
};

export const workLogCsv = ( rows ) =>
	`\uFEFF${ rows
		.map( ( row ) => row.map( csvCell ).join( ',' ) )
		.join( '\n' ) }`;
