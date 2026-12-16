import { __, sprintf } from '@wordpress/i18n';
import { startOfWeek as startOfLocalWeek } from './dateModel.mjs';

const DATE_LOCALE = 'en-GB';

const DEFAULT_START_OF_WEEK = 1;

let configured = { timeZone: undefined, startOfWeek: undefined };

const hasKey = ( value, key ) =>
	value !== null &&
	value !== undefined &&
	Object.prototype.hasOwnProperty.call( value, key );

const validTimeZone = ( timeZone ) => {
	if ( typeof timeZone !== 'string' || ! timeZone ) {
		return false;
	}
	try {
		new Intl.DateTimeFormat( DATE_LOCALE, { timeZone } );
		return true;
	} catch {
		return false;
	}
};

const normalizeStartOfWeek = ( value ) => {
	const day = Number( value );
	return Number.isInteger( day ) && day >= 0 && day <= 6 ? day : undefined;
};

const globalSettings = () =>
	globalThis.pandatask_api_settings &&
	typeof globalThis.pandatask_api_settings === 'object'
		? globalThis.pandatask_api_settings
		: {};

const resolveSettings = ( options = {} ) => {
	const settings = options && typeof options === 'object' ? options : {};
	let timeZone;
	if ( hasKey( settings, 'timeZone' ) || hasKey( settings, 'timezone' ) ) {
		// An explicit null time zone means browser-local time.
		const requested = settings.timeZone ?? settings.timezone;
		timeZone = validTimeZone( requested ) ? requested : undefined;
	} else if ( validTimeZone( configured.timeZone ) ) {
		timeZone = configured.timeZone;
	} else if ( validTimeZone( globalSettings().timezone ) ) {
		timeZone = globalSettings().timezone;
	}
	const startOfWeek =
		normalizeStartOfWeek(
			settings.startOfWeek ?? settings.start_of_week
		) ??
		normalizeStartOfWeek( configured.startOfWeek ) ??
		normalizeStartOfWeek( globalSettings().start_of_week ) ??
		DEFAULT_START_OF_WEEK;
	return { timeZone, startOfWeek };
};

export const getDateSettings = ( options = {} ) => ( {
	locale: DATE_LOCALE,
	...resolveSettings( options ),
} );

const configureDateFormat = ( settings = {} ) => {
	if ( ! settings || typeof settings !== 'object' ) {
		return getDateSettings();
	}
	if ( hasKey( settings, 'timeZone' ) || hasKey( settings, 'timezone' ) ) {
		const requested = settings.timeZone ?? settings.timezone;
		configured.timeZone = validTimeZone( requested )
			? requested
			: undefined;
	}
	if (
		hasKey( settings, 'startOfWeek' ) ||
		hasKey( settings, 'start_of_week' )
	) {
		configured.startOfWeek = normalizeStartOfWeek(
			settings.startOfWeek ?? settings.start_of_week
		);
	}
	return getDateSettings();
};

// Accepts the /meta payload shape: { timezone, start_of_week }.
export const configureFromMeta = ( meta = {} ) =>
	configureDateFormat( {
		timeZone: meta?.timezone ?? meta?.timeZone,
		startOfWeek: meta?.start_of_week ?? meta?.startOfWeek,
	} );

export const resetDateFormat = () => {
	configured = { timeZone: undefined, startOfWeek: undefined };
};

const zonedParts = ( instant, timeZone ) => {
	const parts = {};
	for ( const part of new Intl.DateTimeFormat( DATE_LOCALE, {
		timeZone,
		year: 'numeric',
		month: '2-digit',
		day: '2-digit',
		hour: '2-digit',
		minute: '2-digit',
		second: '2-digit',
		hourCycle: 'h23',
	} ).formatToParts( instant ) ) {
		if ( part.type !== 'literal' ) {
			parts[ part.type ] = Number( part.value );
		}
	}
	return parts;
};

// Midday on a calendar date in the given time zone, so date-only values
// keep the same calendar date in every zone and DST gaps cannot shift it.
const zonedMidday = ( year, month, day, timeZone ) => {
	if ( ! timeZone ) {
		return new Date( year, month - 1, day, 12 );
	}
	let instant = Date.UTC( year, month - 1, day, 12 );
	for ( let attempt = 0; attempt < 2; attempt++ ) {
		const parts = zonedParts( new Date( instant ), timeZone );
		const difference =
			Date.UTC( year, month - 1, day, 12 ) -
			Date.UTC(
				parts.year,
				parts.month - 1,
				parts.day,
				parts.hour,
				parts.minute,
				parts.second
			);
		if ( ! difference ) {
			break;
		}
		instant += difference;
	}
	return new Date( instant );
};

const toInstant = ( value, timeZone ) => {
	if ( value === null || value === undefined || value === '' ) {
		return null;
	}
	if ( value instanceof Date ) {
		return new Date( value.getTime() );
	}
	if ( typeof value === 'number' ) {
		return new Date( value );
	}
	const text = String( value ).trim();
	const dateOnly = text.match( /^(\d{4})-(\d{2})-(\d{2})$/ );
	if ( dateOnly ) {
		return zonedMidday(
			Number( dateOnly[ 1 ] ),
			Number( dateOnly[ 2 ] ),
			Number( dateOnly[ 3 ] ),
			timeZone
		);
	}
	// Database timestamps without an offset are stored in UTC.
	if ( /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(:\d{2})?$/.test( text ) ) {
		return new Date( `${ text.replace( ' ', 'T' ) }Z` );
	}
	return new Date( text );
};

const calendarDateOf = ( instant, timeZone ) => {
	if ( ! instant || Number.isNaN( instant.getTime() ) ) {
		return null;
	}
	const parts = zonedParts( instant, timeZone );
	return {
		year: parts.year,
		month: parts.month,
		day: parts.day,
		weekday: new Date(
			Date.UTC( parts.year, parts.month - 1, parts.day )
		).getUTCDay(),
	};
};

export const getCalendarDate = ( value, options = {} ) => {
	const settings = resolveSettings( options );
	return calendarDateOf(
		toInstant( value, settings.timeZone ),
		settings.timeZone
	);
};

export const formatIsoDate = ( value, options = {} ) => {
	const calendarDate = getCalendarDate( value, options );
	if ( ! calendarDate ) {
		return '';
	}
	const month = String( calendarDate.month ).padStart( 2, '0' );
	const day = String( calendarDate.day ).padStart( 2, '0' );
	return `${ calendarDate.year }-${ month }-${ day }`;
};

export const startOfWeek = ( value, options = {} ) => {
	const settings = resolveSettings( options );
	const instant = toInstant( value, settings.timeZone );
	if ( ! instant || Number.isNaN( instant.getTime() ) ) {
		return instant;
	}
	if ( ! settings.timeZone ) {
		return startOfLocalWeek( instant, settings.startOfWeek );
	}
	const calendarDate = calendarDateOf( instant, settings.timeZone );
	const offset = ( calendarDate.weekday - settings.startOfWeek + 7 ) % 7;
	const target = new Date(
		Date.UTC(
			calendarDate.year,
			calendarDate.month - 1,
			calendarDate.day - offset
		)
	);
	return zonedMidday(
		target.getUTCFullYear(),
		target.getUTCMonth() + 1,
		target.getUTCDate(),
		settings.timeZone
	);
};

export const addCalendarDays = ( value, days, options = {} ) => {
	const settings = resolveSettings( options );
	const calendarDate = getCalendarDate( value, settings );
	if ( ! calendarDate ) {
		return null;
	}
	const target = new Date(
		Date.UTC(
			calendarDate.year,
			calendarDate.month - 1,
			calendarDate.day + Number( days || 0 )
		)
	);
	return zonedMidday(
		target.getUTCFullYear(),
		target.getUTCMonth() + 1,
		target.getUTCDate(),
		settings.timeZone
	);
};

const formatterCache = new Map();

const dateFormatter = ( timeZone, intlOptions ) => {
	const key = `${ timeZone ?? '' }|${ JSON.stringify( intlOptions ) }`;
	if ( ! formatterCache.has( key ) ) {
		formatterCache.set(
			key,
			new Intl.DateTimeFormat( DATE_LOCALE, {
				...intlOptions,
				timeZone,
			} )
		);
	}
	return formatterCache.get( key );
};

const formatWith = ( value, options, intlOptions ) => {
	const settings = resolveSettings( options );
	const instant = toInstant( value, settings.timeZone );
	if ( ! instant || Number.isNaN( instant.getTime() ) ) {
		return '';
	}
	return dateFormatter( settings.timeZone, intlOptions ).format( instant );
};

export const formatDate = ( value, options = {} ) =>
	formatWith( value, options, {
		day: 'numeric',
		month: 'short',
		year: 'numeric',
	} );

export const formatDayMonth = ( value, options = {} ) =>
	formatWith( value, options, { day: 'numeric', month: 'short' } );

export const formatShortDay = ( value, options = {} ) =>
	formatWith( value, options, {
		weekday: 'short',
		day: 'numeric',
		month: 'short',
	} );

export const formatLongDay = ( value, options = {} ) =>
	formatWith( value, options, {
		weekday: 'short',
		day: 'numeric',
		month: 'long',
		year: 'numeric',
	} );

// "Fri 12 Dec 2026": the form date readout and recurrence previews, where
// the weekday matters as well as the day. Chrome renders a native date
// input in the browser locale, so this is the page's own reading of
// it. Built from formatShortDay so en-GB does not add its comma after
// the weekday ("Fri, 12 Dec 2026").
export const formatWeekdayDate = ( value, options = {} ) => {
	const shortDay = formatShortDay( value, options );
	if ( ! shortDay ) {
		return '';
	}
	const calendarDate = getCalendarDate( value, options );
	return calendarDate ? `${ shortDay } ${ calendarDate.year }` : shortDay;
};

// "30 June 2027": plain long form for recurrence summaries.
export const formatLongDate = ( value, options = {} ) =>
	formatWith( value, options, {
		day: 'numeric',
		month: 'long',
		year: 'numeric',
	} );

export const formatWeekdayLong = ( value, options = {} ) =>
	formatWith( value, options, { weekday: 'long' } );

export const formatWeekdayShort = ( value, options = {} ) =>
	formatWith( value, options, { weekday: 'short' } );

export const formatTime = ( value, options = {} ) =>
	formatWith( value, options, {
		hour: '2-digit',
		minute: '2-digit',
		hourCycle: 'h23',
	} );

export const formatDateTime = ( value, options = {} ) =>
	formatWith( value, options, {
		day: 'numeric',
		month: 'short',
		year: 'numeric',
		hour: '2-digit',
		minute: '2-digit',
		hourCycle: 'h23',
	} );

// Date and time with the zone they are shown in, for example
// "12 Dec 2026, 16:56 (UTC)". Note history and lists use this so a
// reader in another zone can place the time (I-15, L-03).
export const formatDateTimeWithZone = ( value, options = {} ) => {
	const formatted = formatDateTime( value, options );
	if ( ! formatted ) {
		return '';
	}
	const settings = resolveSettings( options );
	const instant = toInstant( value, settings.timeZone );
	if ( ! instant || Number.isNaN( instant.getTime() ) ) {
		return formatted;
	}
	const zonePart = new Intl.DateTimeFormat( DATE_LOCALE, {
		timeZone: settings.timeZone,
		timeZoneName: 'short',
	} )
		.formatToParts( instant )
		.find( ( part ) => part.type === 'timeZoneName' );
	return zonePart?.value ? `${ formatted } (${ zonePart.value })` : formatted;
};

export const formatMonthHeading = ( value, options = {} ) =>
	formatWith( value, options, { month: 'long', year: 'numeric' } );

export const formatMonthHeadingShort = ( value, options = {} ) =>
	formatWith( value, options, { month: 'short', year: 'numeric' } );

// One duration rule: callers sum seconds first, rounding happens here last.
export const formatDuration = ( seconds = 0 ) => {
	const total = Number( seconds );
	const roundedSeconds = Number.isFinite( total )
		? Math.max( 0, Math.round( total ) )
		: 0;
	if ( roundedSeconds < 60 ) {
		return sprintf(
			/* translators: %d: number of seconds. */
			__( '%d s', 'pandatask' ),
			roundedSeconds
		);
	}
	const totalMinutes = Math.round( roundedSeconds / 60 );
	if ( totalMinutes < 60 ) {
		return sprintf(
			/* translators: %d: number of minutes. */
			__( '%d min', 'pandatask' ),
			totalMinutes
		);
	}
	const hours = Math.floor( totalMinutes / 60 );
	const minutes = totalMinutes % 60;
	return minutes
		? sprintf(
				/* translators: 1: number of hours, 2: number of minutes. */
				__( '%1$d h %2$d min', 'pandatask' ),
				hours,
				minutes
			)
		: sprintf(
				/* translators: %d: number of hours. */
				__( '%d h', 'pandatask' ),
				hours
			);
};

export const formatDurationTotal = ( values = [] ) => {
	const total = Array.from( values ?? [] ).reduce( ( sum, value ) => {
		const seconds = Number(
			value && typeof value === 'object'
				? ( value.duration_seconds ?? value.reported_seconds ?? 0 )
				: value
		);
		return sum + ( Number.isFinite( seconds ) ? seconds : 0 );
	}, 0 );
	return formatDuration( total );
};

export const formatNumber = ( value, options = {} ) => {
	const {
		timeZone: _timeZone,
		timezone: _timezone,
		startOfWeek: _startOfWeek,
		start_of_week: _startOfWeekSnake,
		...numberOptions
	} = options && typeof options === 'object' ? options : {};
	return new Intl.NumberFormat( DATE_LOCALE, numberOptions ).format(
		Number( value ) || 0
	);
};
