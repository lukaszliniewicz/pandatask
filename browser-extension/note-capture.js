// Canonical shared Notes capture module. Generated addon copy: browser-extension/note-capture.js.

const DEFINITIVE_HTTP_STATUSES = new Set( [ 400, 401, 403, 404, 409, 413, 415, 422 ] );
const MUTATING_STAGES = new Set( [ 'capture', 'publish', 'asset' ] );
const CAPTURE_ID_PATTERN = /^[A-Za-z0-9._:-]{8,128}$/;

function isPositiveSafeInteger( value ) {
	return Number.isSafeInteger( value ) && value > 0;
}

function httpStatus( error ) {
	return Number.isSafeInteger( error?.status ) && error.status >= 100 && error.status <= 599
		? error.status
		: 0;
}

function failureMetadata( stage, error, savedNoteId ) {
	const status = httpStatus( error );
	return {
		stage,
		status,
		definitive: MUTATING_STAGES.has( stage ) && DEFINITIVE_HTTP_STATUSES.has( status ),
		...( isPositiveSafeInteger( savedNoteId ) ? { savedNoteId } : {} ),
	};
}

function attachCaptureFailure( error, failure ) {
	const result = error instanceof Error ? error : new Error( 'The capture could not be completed.' );
	try {
		Object.defineProperty( result, 'captureFailure', {
			configurable: true,
			value: failure,
			writable: true,
		} );
		return result;
	} catch {
		const wrapped = new Error( result.message );
		wrapped.captureFailure = failure;
		return wrapped;
	}
}

function stageError( message, stage, savedNoteId ) {
	return attachCaptureFailure(
		new Error( message ),
		failureMetadata( stage, null, savedNoteId )
	);
}

function clearFailure( payload ) {
	const rest = { ...payload };
	delete rest.failure;
	return rest;
}

async function persistWithNotification( { store, candidate, onDurable, setDurable, savedNoteId } ) {
	const next = { ...candidate, updatedAt: new Date().toISOString() };
	try {
		await store.put( next );
	} catch ( error ) {
		throw attachCaptureFailure(
			error,
			failureMetadata( 'checkpoint', error, savedNoteId ?? candidate.payload?.savedNoteId )
		);
	}
	setDurable( next );
	try {
		await onDurable?.( next );
	} catch ( error ) {
		throw attachCaptureFailure(
			error,
			failureMetadata( 'checkpoint', error, savedNoteId ?? next.payload?.savedNoteId )
		);
	}
	return next;
}

async function notifyFailure( { error, failure, durable, store, record, onDurable } ) {
	let latest = durable;
	if ( ! latest && typeof store.get === 'function' ) {
		try {
			latest = await store.get( record.account, record.captureId );
		} catch {
			// An unavailable read cannot make an uncommitted checkpoint durable.
		}
	}
	if ( latest ) {
		const failed = {
			...latest,
			updatedAt: new Date().toISOString(),
			payload: { ...latest.payload, failure },
		};
		try {
			await store.put( failed );
			latest = failed;
		} catch {
			// Keep the last confirmed checkpoint; failure metadata is best-effort.
		}
		try {
			await onDurable?.( latest );
		} catch {
			// A notification cannot replace the original request or checkpoint failure.
		}
	}
	throw attachCaptureFailure( error, failure );
}

async function requestWithFailureStage( stage, savedNoteId, request ) {
	try {
		return await request();
	} catch ( error ) {
		throw attachCaptureFailure( error, failureMetadata( stage, error, savedNoteId ) );
	}
}

function validNote( note ) {
	return isPositiveSafeInteger( note?.id ) && isPositiveSafeInteger( note?.version );
}

async function readOrCaptureNote( { apiClient, pending, durable } ) {
	const kind = pending.payload.kind;
	let result;
	let readExistingNote = false;
	if ( kind === 'publish' ) {
		result = await requestWithFailureStage( 'publish', undefined, () => apiClient.post(
			`notes/${ pending.payload.sourceNoteId }/publish`,
			pending.payload.publicationRequest
		) );
	} else if ( kind === 'assets' || pending.payload.savedNoteId ) {
		readExistingNote = true;
		const noteId = pending.payload.savedNoteId;
		result = await requestWithFailureStage( 'receipt', noteId, () => apiClient.get(
			`notes/${ noteId }`
		) );
	} else {
		result = await requestWithFailureStage( 'capture', undefined, () => apiClient.post(
			'notes',
			pending.payload.noteRequest
		) );
	}
	const note = result?.note;
	if (
		! validNote( note ) ||
		( ! readExistingNote && result.persisted !== true ) ||
		( readExistingNote && kind === 'assets' && note.id !== pending.payload.savedNoteId )
	) {
		throw stageError(
			'The server did not confirm the note. Your capture is kept for retry.',
			'receipt',
			durable?.payload?.savedNoteId
		);
	}
	return note;
}

async function uploadPendingAssets( { apiClient, note, pending, persist } ) {
	const assets = pending.payload.assets ?? [];
	const completedAssets = pending.payload.completedAssets ?? 0;
	if (
		! Array.isArray( assets ) ||
		! Number.isSafeInteger( completedAssets ) ||
		completedAssets < 0 || completedAssets > assets.length
	) {
		throw stageError(
			'The server did not confirm the note. Your capture is kept for retry.',
			'receipt',
			note.id
		);
	}
	for ( let index = completedAssets; index < assets.length; index++ ) {
		const result = await requestWithFailureStage( 'asset', note.id, () => apiClient.post(
			`notes/${ note.id }/assets`,
			{
				...assets[ index ],
				expected_version: note.version,
			}
		) );
		if (
			result?.persisted !== true ||
			! isPositiveSafeInteger( result?.asset?.id ) ||
			result?.note?.id !== note.id ||
			! isPositiveSafeInteger( result?.note?.version )
		) {
			throw stageError(
				'The server did not confirm an image. Your capture is kept for retry.',
				'receipt',
				note.id
			);
		}
		note = result.note;
		pending = await persist( {
			...pending,
			payload: {
				...clearFailure( pending.payload ),
				savedNoteId: note.id,
				completedAssets: index + 1,
			},
		}, note.id );
	}
	return note;
}

// Send one durable capture intent, retaining it until every receipt is confirmed.
export const capturePendingNote = async ( {
	apiClient,
	store,
	record,
	onDurable,
	onConfirmed,
} ) => {
	let durable = null;
	let pending = {
		...record,
		updatedAt: new Date().toISOString(),
		payload: { ...record.payload, phase: 'pending' },
	};
	const persist = async ( candidate, savedNoteId ) => {
		pending = await persistWithNotification( {
			store,
			candidate,
			onDurable,
			savedNoteId,
			setDurable: ( value ) => { durable = value; },
		} );
		return pending;
	};
	let note;
	let stage = 'checkpoint';
	try {
		await persist( pending );
		stage = 'receipt';
		note = await readOrCaptureNote( { apiClient, pending, durable } );
		if ( pending.payload.kind !== 'publish' && pending.payload.savedNoteId !== note.id ) {
			const payload = clearFailure( pending.payload );
			await persist( {
				...pending,
				payload: { ...payload, savedNoteId: note.id },
			}, note.id );
		} else if ( pending.payload.kind !== 'publish' && pending.payload.failure ) {
			pending = { ...pending, payload: clearFailure( pending.payload ) };
		}
		note = await uploadPendingAssets( { apiClient, note, pending, persist } );
		stage = 'receipt';
		try {
			await onConfirmed?.( note );
		} catch ( error ) {
			throw attachCaptureFailure( error, failureMetadata( 'receipt', error, durable?.payload?.savedNoteId ) );
		}
		stage = 'checkpoint';
		try {
			await store.remove( record.account, record.captureId );
		} catch ( error ) {
			throw attachCaptureFailure( error, failureMetadata( 'checkpoint', error, durable?.payload?.savedNoteId ) );
		}
		return note;
	} catch ( error ) {
		const failure = error?.captureFailure || failureMetadata(
			stage,
			error,
			durable?.payload?.savedNoteId
		);
		return notifyFailure( { error, failure, durable, store, record, onDurable } );
	}
};

// Build a first-class note; project and task references never change its audience.
export function noteCaptureRequest( draft, captureId ) {
	const content = String( draft.content || '' );
	const title = String( draft.title || '' ).trim();
	const instructions = String( draft.instructions || '' );
	if ( [ ...content ].length > 200000 || [ ...title ].length > 255 || [ ...instructions ].length > 10000 ) {
		throw new Error( 'The note is too long.' );
	}
	const destination = draft.destination || 'private';
	const scope = destination === 'private' ? 'private' : 'board';
	if ( scope === 'board' && ( ! draft.destination || /^user_[0-9]+$/.test( draft.destination ) ) ) {
		throw new Error( 'Choose a shared board or Only me.' );
	}
	const category = draft.categoryId ? Number( draft.categoryId ) : null;
	if ( category !== null && ( ! Number.isSafeInteger( category ) || category <= 0 ) ) {
		throw new Error( 'Choose a valid category.' );
	}
	const references = [];
	for ( const [ type, field ] of [ [ 'project', 'projectId' ], [ 'task', 'taskId' ] ] ) {
		if ( draft[ field ] === undefined || draft[ field ] === null || draft[ field ] === '' ) {
			continue;
		}
		const targetId = Number( draft[ field ] );
		if ( typeof draft[ field ] === 'boolean' || ! Number.isSafeInteger( targetId ) || targetId <= 0 ) {
			throw new Error( 'Choose a valid reference.' );
		}
		references.push( { target_type: type, target_id: targetId } );
	}
	const sourceUrl = ( value ) => {
		if ( ! draft.includeUrl || ! value ) {
			return '';
		}
		try {
			const parsed = new URL( value );
			if ( ! [ 'http:', 'https:' ].includes( parsed.protocol ) || parsed.username || parsed.password || parsed.href.length > 2048 ) {
				throw new Error();
			}
			return parsed.href;
		} catch {
			throw new Error( 'The source link is invalid.' );
		}
	};
	const pageUrl = sourceUrl( draft.sourceUrl );
	const frameUrl = sourceUrl( draft.frameUrl );
	const clickedUrl = sourceUrl( draft.referenceUrl );
	const excerpt = draft.includeSelection ? String( draft.selectedText || '' ) : '';
	if ( [ ...excerpt ].length > 50000 ) {
		throw new Error( 'The selected passage is too long.' );
	}
	const sourceTitle = clipNoteText( String( draft.sourceTitle || '' ), 255 );
	const capturedAt = draft.capturedAt ? { captured_at: draft.capturedAt } : {};
	const sources = [];
	const includedUrls = new Set();
	if ( pageUrl ) {
		includedUrls.add( pageUrl );
		sources.push( {
			kind: 'web',
			namespace: 'web',
			url: pageUrl,
			title: sourceTitle,
			excerpt: frameUrl && frameUrl !== pageUrl ? '' : excerpt,
			...capturedAt,
		} );
	}
	if ( frameUrl && ! includedUrls.has( frameUrl ) ) {
		includedUrls.add( frameUrl );
		sources.push( {
			kind: 'web',
			namespace: 'web',
			url: frameUrl,
			title: sourceTitle,
			excerpt,
			...capturedAt,
		} );
	}
	if ( clickedUrl && ! includedUrls.has( clickedUrl ) ) {
		includedUrls.add( clickedUrl );
		sources.push( {
			kind: 'web',
			namespace: 'web',
			url: clickedUrl,
			title: 'Clicked link or image',
			...capturedAt,
		} );
	}
	if ( excerpt && ! pageUrl && ! frameUrl ) {
		sources.push( {
			kind: 'manual',
			namespace: 'browser',
			url: '',
			external_id: `${ captureId }:selection`,
			title: sourceTitle,
			excerpt,
			...capturedAt,
		} );
	}
	return {
		capture_id: captureId,
		scope,
		...( scope === 'board' ? { board_name: draft.destination } : {} ),
		title,
		content,
		content_format: 'plain',
		instructions,
		category_id: category,
		sources,
		references,
	};
}

function normalizedNoteText( value ) {
	const text = String( value ?? '' );
	let normalized = '';
	for ( let index = 0; index < text.length; ) {
		const codePoint = text.codePointAt( index );
		if ( codePoint >= 0xd800 && codePoint <= 0xdfff ) {
			normalized += '\ufffd';
		} else {
			normalized += String.fromCodePoint( codePoint );
		}
		index += codePoint > 0xffff ? 2 : 1;
	}
	return normalized;
}

export function clipNoteText( value, maxCodePoints ) {
	if ( ! Number.isSafeInteger( maxCodePoints ) || maxCodePoints < 0 ) {
		throw new RangeError( 'The text limit must be a non-negative safe integer.' );
	}
	return [ ...normalizedNoteText( value ) ].slice( 0, maxCodePoints ).join( '' );
}

export function noteCaptureReceipt( note, siteUrl ) {
	if ( ! isPositiveSafeInteger( note?.id ) || ! isPositiveSafeInteger( note?.version ) ) {
		throw new Error( 'The note save was not confirmed.' );
	}
	let url = '';
	try {
		const candidate = new URL( note.frontend_url );
		const site = new URL( siteUrl );
		if ( [ 'http:', 'https:' ].includes( candidate.protocol ) && candidate.origin === site.origin && ! candidate.username && ! candidate.password ) {
			url = candidate.href;
		}
	} catch {
		// A site without a canonical board page can still confirm the note.
	}
	return { id: note.id, version: note.version, title: note.display_title || note.title || 'Note', url };
}

function cloneRecord( record ) {
	if ( typeof structuredClone === 'function' ) {
		return structuredClone( record );
	}
	return JSON.parse( JSON.stringify( record ) );
}

export function prepareCaptureRepair( record, { captureId, assets } = {} ) {
	if ( ! record || typeof record !== 'object' || ! record.payload || typeof record.payload !== 'object' ) {
		throw new TypeError( 'Invalid pending capture record.' );
	}
	if ( ! record.payload.failure?.definitive ) {
		throw new Error( 'Only a definitively rejected capture can be repaired.' );
	}
	if ( record.payload.kind === 'publish' ) {
		throw new Error( 'Publication recovery uses its separate source version check.' );
	}
	if ( record.payload.kind === 'action' ) {
		throw new Error( 'Task action captures cannot be repaired as note captures.' );
	}
	if (
		typeof record.account !== 'string' || record.account.length === 0 || record.account.length > 2048 ||
		typeof record.captureId !== 'string' || ! CAPTURE_ID_PATTERN.test( record.captureId ) ||
		typeof captureId !== 'string' || ! CAPTURE_ID_PATTERN.test( captureId )
	) {
		throw new TypeError( 'Invalid pending capture identity.' );
	}
	if ( captureId === record.captureId ) {
		throw new TypeError( 'A repair requires a fresh capture identity.' );
	}
	const repaired = cloneRecord( record );
	repaired.captureId = captureId;
	repaired.payload = clearFailure( repaired.payload );
	if ( isPositiveSafeInteger( repaired.payload.savedNoteId ) ) {
		const completed = Number.isSafeInteger( repaired.payload.completedAssets )
			? repaired.payload.completedAssets
			: 0;
		const confirmedIds = new Set( ( repaired.payload.assets || [] )
			.slice( 0, completed )
			.map( ( asset ) => asset?.asset_capture_id )
			.filter( ( id ) => typeof id === 'string' ) );
		const unfinished = assets === undefined
			? ( repaired.payload.assets || [] ).slice( completed )
			: assets;
		if ( ! Array.isArray( unfinished ) || unfinished.some( ( asset ) => confirmedIds.has( asset?.asset_capture_id ) ) ) {
			throw new TypeError( 'A repaired capture cannot include an already confirmed asset.' );
		}
		repaired.payload = {
			...repaired.payload,
			kind: 'assets',
			phase: 'draft',
			assets: unfinished,
			completedAssets: 0,
			savedNoteId: repaired.payload.savedNoteId,
		};
		delete repaired.payload.noteRequest;
		return repaired;
	}
	const noteRequest = repaired.payload.noteRequest;
	if ( ! noteRequest || typeof noteRequest !== 'object' || Array.isArray( noteRequest ) ) {
		throw new TypeError( 'The rejected capture request cannot be repaired.' );
	}
	repaired.payload = {
		...repaired.payload,
		kind: 'capture',
		phase: 'draft',
		noteRequest: { ...noteRequest, capture_id: captureId },
		completedAssets: 0,
	};
	delete repaired.payload.savedNoteId;
	return repaired;
}

export async function createPendingNoteAction( { apiClient, store, record, onDurable } ) {
	if (
		! record || typeof record !== 'object' ||
		! record.payload || typeof record.payload !== 'object' ||
		typeof record.account !== 'string' || record.account.length === 0 || record.account.length > 2048 ||
		typeof record.captureId !== 'string' || ! CAPTURE_ID_PATTERN.test( record.captureId ) ||
		! isPositiveSafeInteger( record.payload?.sourceNoteId ) ||
		! record.payload.actionRequest || typeof record.payload.actionRequest !== 'object' ||
		Array.isArray( record.payload.actionRequest ) ||
		record.payload.actionRequest.capture_id !== record.captureId
	) {
		throw new TypeError( 'Invalid pending note action.' );
	}
	let durable = null;
	const pending = {
		...record,
		updatedAt: new Date().toISOString(),
		payload: {
			...record.payload,
			kind: 'action',
			phase: 'pending',
		},
	};
	const persistFailure = async ( error, failure ) => {
		let latest = durable;
		if ( ! latest && typeof store.get === 'function' ) {
			try {
				latest = await store.get( record.account, record.captureId );
			} catch {
				// Preserve the action request even when the store cannot be read.
			}
		}
		if ( latest ) {
			const failed = {
				...latest,
				updatedAt: new Date().toISOString(),
				payload: { ...latest.payload, failure },
			};
			try {
				await store.put( failed );
				latest = failed;
			} catch {
				// Keep the last durable action request.
			}
			try {
				await onDurable?.( latest );
			} catch {
				// Do not replace the action failure with a notification failure.
			}
		}
		throw attachCaptureFailure( error, failure );
	};
	let stage = 'checkpoint';
	try {
		await store.put( pending );
		durable = pending;
		await onDurable?.( pending );
		stage = 'capture';
		let result;
		result = await apiClient.post(
			`notes/${ pending.payload.sourceNoteId }/actions`,
			pending.payload.actionRequest
		);
		stage = 'receipt';
		if (
			result?.persisted !== true ||
			! validNote( result?.note ) ||
			! isPositiveSafeInteger( result?.task?.id )
		) {
			throw stageError( 'The server did not confirm the task action.', 'receipt' );
		}
		stage = 'checkpoint';
		await store.remove( record.account, record.captureId );
		return { note: result.note, task: result.task };
	} catch ( error ) {
		return await persistFailure(
			error,
			error?.captureFailure || failureMetadata( stage, error )
		);
	}
}
