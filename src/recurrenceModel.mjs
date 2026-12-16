import { formatLongDate } from './dateFormat.mjs';
import { __, sprintf } from '@wordpress/i18n';

// Client mirror of RecurrenceCalculator::next in
// src/Domain/Task/RecurrenceCalculator.php, which the server uses to
// work out the next occurrence. The form preview must promise the same
// dates the server will create, so the arithmetic is copied rule for
// rule and tested against the cases in tests/backend-domain.php
// (monthly anchor clamped to month end, custom weekdays jumping by the
// interval, monthly weekday ordinals) and
// tests/task-recurrence-service.php (2024-01-31 monthly -> 2024-02-29
// -> 2024-03-31).
//
// All dates are ISO YYYY-MM-DD strings handled in UTC, so daylight
// saving and the browser time zone cannot shift a day.

const DAY_MS = 24 * 60 * 60 * 1000;

const parseIsoDate = ( value ) => {
	if ( typeof value !== 'string' ) {
		return null;
	}
	const match = value.trim().match( /^(\d{4})-(\d{2})-(\d{2})$/ );
	if ( ! match ) {
		return null;
	}
	const year = Number( match[ 1 ] );
	const month = Number( match[ 2 ] );
	const day = Number( match[ 3 ] );
	const time = Date.UTC( year, month - 1, day );
	const date = new Date( time );
	if (
		date.getUTCFullYear() !== year ||
		date.getUTCMonth() !== month - 1 ||
		date.getUTCDate() !== day
	) {
		return null;
	}
	return time;
};

const toIsoDate = ( time ) => {
	const date = new Date( time );
	const month = String( date.getUTCMonth() + 1 ).padStart( 2, '0' );
	const day = String( date.getUTCDate() ).padStart( 2, '0' );
	return `${ date.getUTCFullYear() }-${ month }-${ day }`;
};

// ISO weekday: Monday 1 to Sunday 7, as the server stores it.
const isoWeekday = ( time ) => ( ( new Date( time ).getUTCDay() + 6 ) % 7 ) + 1;

const parsePositiveInterval = ( interval ) => {
	const parsed =
		typeof interval === 'string' && interval.trim() !== ''
			? Number( interval )
			: interval;
	return Number.isInteger( parsed ) && parsed >= 1 ? parsed : null;
};

const parseWeekdays = ( days ) => {
	let values = [];
	if ( Array.isArray( days ) ) {
		values = days;
	} else if ( typeof days === 'string' && days !== '' ) {
		values = days.split( ',' );
	} else if ( typeof days === 'number' ) {
		values = [ days ];
	}
	const parsed = [ ...new Set( values.map( ( value ) => Number( value ) ) ) ]
		.filter(
			( value ) => Number.isInteger( value ) && value >= 1 && value <= 7
		)
		.sort( ( a, b ) => a - b );
	return parsed;
};

const parseSingleWeekday = ( days ) => {
	if ( typeof days === 'number' ) {
		return Number.isInteger( days ) && days >= 1 && days <= 7 ? days : null;
	}
	if ( typeof days !== 'string' || ! /^[1-7]$/.test( days.trim() ) ) {
		return null;
	}
	return Number( days.trim() );
};

const MONTH_WEEKS = [ 'first', 'second', 'third', 'fourth', 'last' ];

const parseMonthWeek = ( monthWeek ) =>
	MONTH_WEEKS.includes( monthWeek ) ? monthWeek : null;

const daysInMonth = ( year, monthIndex ) =>
	new Date( Date.UTC( year, monthIndex + 1, 0 ) ).getUTCDate();

// Mirrors addMonthsClamped: move on from the anchor day, clamped to the
// target month's last day, so 31 Jan -> 29 Feb (leap year) -> 31 Mar.
const addMonthsClamped = ( time, months, anchorDay ) => {
	const date = new Date( time );
	const monthIndex = date.getUTCFullYear() * 12 + date.getUTCMonth() + months;
	const year = Math.floor( monthIndex / 12 );
	const month = monthIndex % 12;
	const day = Math.max(
		1,
		Math.min(
			daysInMonth( year, month ),
			Number( anchorDay ) || date.getUTCDate()
		)
	);
	return Date.UTC( year, month, day );
};

// Mirrors monthlyWeekdayOccurrence.
const monthlyWeekdayOccurrence = ( time, months, weekday, monthWeek ) => {
	const date = new Date( time );
	const monthIndex = date.getUTCFullYear() * 12 + date.getUTCMonth() + months;
	const year = Math.floor( monthIndex / 12 );
	const month = monthIndex % 12;
	let day;
	if ( monthWeek === 'last' ) {
		const lastDay = daysInMonth( year, month );
		const lastWeekday = isoWeekday( Date.UTC( year, month, lastDay ) );
		day = lastDay - ( ( lastWeekday - weekday + 7 ) % 7 );
	} else {
		const ordinal = MONTH_WEEKS.indexOf( monthWeek );
		if ( ordinal === -1 || ordinal > 3 ) {
			return null;
		}
		const firstWeekday = isoWeekday( Date.UTC( year, month, 1 ) );
		day = 1 + ( ( weekday - firstWeekday + 7 ) % 7 ) + 7 * ordinal;
	}
	return Date.UTC( year, month, day );
};

export const nextRecurrenceDate = (
	fromDate,
	{
		frequency,
		interval = 1,
		days = null,
		anchorDay = 0,
		monthWeek = null,
	} = {}
) => {
	const from = parseIsoDate( fromDate );
	if ( from === null ) {
		return null;
	}

	let intervalValue = parsePositiveInterval( interval );
	if ( intervalValue === null ) {
		if ( [ 'weekly', 'bi-weekly', 'monthly' ].includes( frequency ) ) {
			// The server falls back to 1 for these frequencies when the
			// interval is not a positive integer.
			intervalValue = 1;
		} else {
			return null;
		}
	}

	if ( frequency === 'weekly' || frequency === 'bi-weekly' ) {
		return toIsoDate( from + 7 * intervalValue * DAY_MS );
	}

	if ( frequency === 'monthly' ) {
		return toIsoDate( addMonthsClamped( from, intervalValue, anchorDay ) );
	}

	if ( frequency === 'monthly_weekday' ) {
		const weekday = parseSingleWeekday( days );
		const week = parseMonthWeek( monthWeek );
		if ( weekday === null || week === null ) {
			return null;
		}
		const candidate = monthlyWeekdayOccurrence(
			from,
			intervalValue,
			weekday,
			week
		);
		return candidate === null ? null : toIsoDate( candidate );
	}

	if ( frequency !== 'custom_weekly' ) {
		return null;
	}

	const weekdays = parseWeekdays( days );
	if ( weekdays.length === 0 ) {
		return null;
	}
	const fromWeekday = isoWeekday( from );
	const weekStart = from - ( fromWeekday - 1 ) * DAY_MS;
	const laterThisWeek = weekdays.find( ( weekday ) => weekday > fromWeekday );
	if ( laterThisWeek !== undefined ) {
		return toIsoDate( weekStart + ( laterThisWeek - 1 ) * DAY_MS );
	}
	return toIsoDate(
		weekStart + ( 7 * intervalValue + weekdays[ 0 ] - 1 ) * DAY_MS
	);
};

export const nextRecurrenceDates = ( startDate, options = {}, count = 3 ) => {
	const { endsOn = null } = options;
	// The monthly anchor is the start day itself when the caller does
	// not supply one, matching how the server records it on save.
	const anchorDay =
		options.anchorDay ??
		( parseIsoDate( startDate ) !== null
			? new Date( parseIsoDate( startDate ) ).getUTCDate()
			: 0 );
	const dates = [];
	let current = startDate;
	for ( let index = 0; index < count; index++ ) {
		const next = nextRecurrenceDate( current, { ...options, anchorDay } );
		if ( next === null || ( endsOn && next > endsOn ) ) {
			break;
		}
		dates.push( next );
		current = next;
	}
	return dates;
};

const WEEKDAY_NAMES = [
	__( 'Monday', 'pandatask' ),
	__( 'Tuesday', 'pandatask' ),
	__( 'Wednesday', 'pandatask' ),
	__( 'Thursday', 'pandatask' ),
	__( 'Friday', 'pandatask' ),
	__( 'Saturday', 'pandatask' ),
	__( 'Sunday', 'pandatask' ),
];

const MONTH_WEEK_LABELS = {
	first: __( 'first', 'pandatask' ),
	second: __( 'second', 'pandatask' ),
	third: __( 'third', 'pandatask' ),
	fourth: __( 'fourth', 'pandatask' ),
	last: __( 'last', 'pandatask' ),
};

const everyPhrase = ( interval, unit ) => {
	if ( interval === 1 ) {
		return unit === 'month'
			? __( 'Every month', 'pandatask' )
			: __( 'Every week', 'pandatask' );
	}
	return unit === 'month'
		? sprintf(
				/* translators: %d: number of months between occurrences. */
				__( 'Every %d months', 'pandatask' ),
				interval
			)
		: sprintf(
				/* translators: %d: number of weeks between occurrences. */
				__( 'Every %d weeks', 'pandatask' ),
				interval
			);
};

export const recurrenceSummary = ( {
	frequency,
	interval = 1,
	days = null,
	monthWeek = null,
	endsOn = null,
} = {} ) => {
	const intervalValue = parsePositiveInterval( interval );
	if ( intervalValue === null ) {
		return '';
	}

	let summary = '';
	if ( frequency === 'weekly' || frequency === 'bi-weekly' ) {
		summary = everyPhrase( intervalValue, 'week' );
	} else if ( frequency === 'monthly' ) {
		summary = everyPhrase( intervalValue, 'month' );
	} else if ( frequency === 'custom_weekly' ) {
		const weekdays = parseWeekdays( days );
		if ( weekdays.length === 0 ) {
			return '';
		}
		const names = weekdays.map(
			( weekday ) => WEEKDAY_NAMES[ weekday - 1 ]
		);
		const joined =
			names.length === 1
				? names[ 0 ]
				: sprintf(
						/* translators: 1: comma-separated weekdays, 2: final weekday. */
						__( '%1$s and %2$s', 'pandatask' ),
						names.slice( 0, -1 ).join( ', ' ),
						names[ names.length - 1 ]
					);
		summary = sprintf(
			/* translators: 1: recurrence interval phrase, 2: selected weekdays. */
			__( '%1$s on %2$s', 'pandatask' ),
			everyPhrase( intervalValue, 'week' ),
			joined
		);
	} else if ( frequency === 'monthly_weekday' ) {
		const weekday = parseSingleWeekday( days );
		const week = parseMonthWeek( monthWeek );
		if ( weekday === null || week === null ) {
			return '';
		}
		summary = sprintf(
			/* translators: 1: recurrence interval phrase, 2: week of the month, 3: weekday name. */
			__( '%1$s on the %2$s %3$s', 'pandatask' ),
			everyPhrase( intervalValue, 'month' ),
			MONTH_WEEK_LABELS[ week ],
			WEEKDAY_NAMES[ weekday - 1 ]
		);
	} else {
		return '';
	}

	if ( endsOn && parseIsoDate( endsOn ) !== null ) {
		summary = sprintf(
			/* translators: 1: recurrence phrase, 2: end date. */
			__( '%1$s, until %2$s', 'pandatask' ),
			summary,
			formatLongDate( endsOn )
		);
	}
	return summary;
};
