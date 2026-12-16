import { parseDate } from './utils.js';

// Calendar export models for one task: the Google Calendar link text and
// the .ics download address. Kept out of utils.js so the conversion stays
// in the lazy calendar export chunk instead of the main bundle.

const decodeHtmlEntities = ( text ) => {
	const namedEntities = {
		amp: '&',
		lt: '<',
		gt: '>',
		quot: '"',
		apos: "'",
		nbsp: ' ',
		hellip: '…',
		mdash: '—',
		ndash: '–',
	};
	return text.replace(
		/&(#(?:x[0-9a-fA-F]+|\d+)|[a-zA-Z]+);/g,
		( match, entity ) => {
			if ( entity.startsWith( '#' ) ) {
				const codePoint =
					entity[ 1 ] === 'x'
						? Number.parseInt( entity.slice( 2 ), 16 )
						: Number.parseInt( entity.slice( 1 ), 10 );
				return Number.isFinite( codePoint )
					? String.fromCodePoint( codePoint )
					: match;
			}
			return namedEntities[ entity.toLowerCase() ] ?? match;
		}
	);
};

// Convert a stored HTML description to plain text, keeping paragraph, list
// and line breaks. This mirrors TaskCalendarExportService on the server, so
// the Google Calendar link and the .ics download read the same.
export function descriptionToPlainText( html ) {
	if ( ! html ) {
		return '';
	}
	let text = String( html );
	text = text.replace(
		/<figure\b[^>]*class="[^"]*\b(?:pandat69|iarf)-mermaid\b[^"]*"[^>]*>[\s\S]*?<\/figure>/gi,
		( figure ) => {
			const titleMatch = figure.match(
				/class="[^"]*\b(?:pandat69|iarf)-mermaid-title\b[^"]*"[^>]*>([\s\S]*?)<\//i
			);
			const titleText = titleMatch
				? titleMatch[ 1 ].replace( /<[^>]*>/g, '' )
				: '';
			const title = decodeHtmlEntities( titleText )
				.replace( /\s+/g, ' ' )
				.trim();
			return `\n${ title ? `[Diagram: ${ title }]` : '[Diagram]' }\n`;
		}
	);
	text = text
		.replace( /<br\b[^>]*>/gi, '\n' )
		.replace( /<\/(?:td|th)\s*>/gi, ' ' )
		.replace( /<li\b[^>]*>/gi, '\n- ' )
		.replace(
			/<\/(?:p|h[1-6]|div|blockquote|pre|ul|ol|figure|figcaption|tr)\s*>/gi,
			'\n'
		)
		.replace( /<[^>]*>/g, '' );
	text = decodeHtmlEntities( text ).replace( /\r\n?/g, '\n' );
	const lines = text
		.split( '\n' )
		.map( ( line ) => line.replace( /[ \t]+/g, ' ' ).trim() );
	return lines
		.join( '\n' )
		.replace( /\n{2,}/g, '\n' )
		.trim();
}

const validCalendarDate = ( value ) => {
	if ( typeof value !== 'string' || ! /^\d{4}-\d{2}-\d{2}$/.test( value ) ) {
		return null;
	}
	const date = parseDate( value );
	if ( ! date || Number.isNaN( date.getTime() ) ) {
		return null;
	}
	const [ year, month, day ] = value.split( '-' ).map( Number );
	return date.getFullYear() === year &&
		date.getMonth() === month - 1 &&
		date.getDate() === day
		? value
		: null;
};

export function generateGCalUrl( task ) {
	const startDate =
		validCalendarDate( task.start_date ) ||
		validCalendarDate( task.deadline );
	if ( ! startDate ) {
		return null;
	}
	const deadlineDate = validCalendarDate( task.deadline );
	const endBase =
		deadlineDate && deadlineDate >= startDate ? deadlineDate : startDate;

	// Dates must be in YYYYMMDD format for all-day events. The end date is
	// exclusive, so a one-day event ends on the following day.
	const formatDateForGCal = ( value ) => value.replace( /-/g, '' );
	const addOneDay = ( value ) => {
		const date = parseDate( value );
		date.setDate( date.getDate() + 1 );
		const month = String( date.getMonth() + 1 ).padStart( 2, '0' );
		const day = String( date.getDate() ).padStart( 2, '0' );
		return `${ date.getFullYear() }${ month }${ day }`;
	};

	const descriptionText = descriptionToPlainText(
		task.description || task.description_rendered || ''
	);
	const taskLink =
		typeof task.frontend_url === 'string' && task.frontend_url.trim()
			? task.frontend_url.trim()
			: '';
	let details = descriptionText;
	if ( taskLink ) {
		details = descriptionText
			? `${ descriptionText }\n\n${ taskLink }`
			: taskLink;
	}

	const gcalUrl = new URL( 'https://www.google.com/calendar/render' );
	gcalUrl.searchParams.set( 'action', 'TEMPLATE' );
	gcalUrl.searchParams.set( 'text', task.name );
	gcalUrl.searchParams.set(
		'dates',
		`${ formatDateForGCal( startDate ) }/${ addOneDay( endBase ) }`
	);
	gcalUrl.searchParams.set( 'details', details );

	return gcalUrl.toString();
}

// Build the .ics download address for one task from the REST root the app
// already uses. The route segment carries the task id; no other parameter
// repeats it. With plain permalinks the REST root is a query string
// itself (?rest_route=/pandatask/v1), so the route belongs inside that
// value and the nonce joins with &, never a second ?. Built with URL and
// URLSearchParams where the root is absolute; a relative root keeps the
// same shape by hand because URL cannot parse it on its own. The
// rest_route value keeps its slashes readable, as rest_url() prints it:
// URLSearchParams would percent-encode them.
export function taskCalendarIcsUrl( taskId, root, nonce ) {
	const id = Number( taskId );
	if ( ! Number.isInteger( id ) || id <= 0 ) {
		return null;
	}
	const routePath = `tasks/${ id }/calendar`;
	const nonceParams = nonce
		? new URLSearchParams( { _wpnonce: String( nonce ) } ).toString()
		: '';
	const joinNonce = ( url ) =>
		nonceParams
			? `${ url }${ url.includes( '?' ) ? '&' : '?' }${ nonceParams }`
			: url;

	const rawRoot = root ? String( root ).replace( /\/+$/, '' ) : '';
	if ( ! rawRoot ) {
		const prefix = root && String( root ).startsWith( '/' ) ? '/' : '';
		return joinNonce( `${ prefix }${ routePath }` );
	}

	let parsedRoot = null;
	try {
		parsedRoot = new URL( rawRoot );
	} catch {
		parsedRoot = null;
	}
	if ( parsedRoot ) {
		const restRoute = parsedRoot.searchParams.get( 'rest_route' );
		if ( null !== restRoute ) {
			const query = new URLSearchParams( parsedRoot.searchParams );
			query.delete( 'rest_route' );
			const otherParams = query.toString();
			const basePath = parsedRoot.pathname.replace( /\/+$/, '' ) || '/';
			const base = `${ parsedRoot.origin }${ basePath }`;
			const url = `${ base }?rest_route=${ restRoute.replace( /\/+$/, '' ) }/${ routePath }`;
			const withOthers = otherParams ? `${ url }&${ otherParams }` : url;
			return joinNonce( withOthers );
		}
		parsedRoot.pathname = `${ parsedRoot.pathname.replace( /\/+$/, '' ) }/${ routePath }`;
		if ( nonce ) {
			parsedRoot.searchParams.set( '_wpnonce', String( nonce ) );
		}
		return parsedRoot.toString();
	}

	// Relative root: apply the same two shapes without URL parsing.
	const restRouteMarker = '?rest_route=';
	const restRouteIndex = rawRoot.indexOf( restRouteMarker );
	if ( -1 !== restRouteIndex ) {
		const valueStart = restRouteIndex + restRouteMarker.length;
		const valueEnd = rawRoot.indexOf( '&', valueStart );
		const routeValue = rawRoot
			.slice( valueStart, -1 === valueEnd ? undefined : valueEnd )
			.replace( /\/+$/, '' );
		const suffix = -1 === valueEnd ? '' : rawRoot.slice( valueEnd );
		return joinNonce(
			`${ rawRoot.slice( 0, valueStart ) }${ routeValue }/${ routePath }${ suffix }`
		);
	}
	return joinNonce( `${ rawRoot }/${ routePath }` );
}
