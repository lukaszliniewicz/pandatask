import { __ } from '@wordpress/i18n';
import type { ApiClient } from './client';

interface TaskCollectionItem {
	id: number | string;
	[ key: string ]: unknown;
}

interface TaskCollectionPage {
	tasks: TaskCollectionItem[];
	pagination?: {
		limit: number;
		offset: number;
		returned: number;
		has_more: boolean;
		next_offset: number | null;
		next_cursor?: string | null;
	};
}

const PAGE_SIZE = 500;
const incompleteCollection = () =>
	new Error(
		__(
			'Tasks could not be loaded completely. Please refresh and try again.',
			'pandatask'
		)
	);

export const getCompleteTaskCollection = async (
	apiClient: Pick< ApiClient, 'get' >,
	path: string,
	params: URLSearchParams,
	signal?: AbortSignal
): Promise< TaskCollectionItem[] > => {
	const tasks: TaskCollectionItem[] = [];
	const seenIds = new Set< number >();
	const seenCursors = new Set< string >();
	let offset = 0;
	let cursor: string | null = null;

	for (;;) {
		signal?.throwIfAborted();
		const pageParams = new URLSearchParams( params );
		pageParams.delete( 'offset' );
		pageParams.delete( 'cursor' );
		pageParams.set( 'limit', String( PAGE_SIZE ) );
		if ( cursor ) {
			pageParams.set( 'cursor', cursor );
		} else {
			pageParams.set( 'offset', String( offset ) );
		}
		const sentCursor: string | null = cursor;
		const page = await apiClient.get< TaskCollectionPage >( path, {
			params: pageParams,
			...( signal ? { signal } : {} ),
		} );
		signal?.throwIfAborted();
		if ( ! Array.isArray( page?.tasks ) || page.tasks.length > PAGE_SIZE ) {
			throw incompleteCollection();
		}

		const pagination = page.pagination;
		// Older hosts returned only tasks. Keep their first-page contract.
		if ( pagination === undefined && offset !== 0 ) {
			throw incompleteCollection();
		}
		if ( pagination === undefined && sentCursor ) {
			throw incompleteCollection();
		}

		let nextCursor: string | null = null;
		if ( pagination !== undefined ) {
			if (
				! pagination ||
				! Number.isSafeInteger( pagination.limit ) ||
				pagination.limit < 1 ||
				pagination.limit > PAGE_SIZE ||
				pagination.returned !== page.tasks.length ||
				page.tasks.length > pagination.limit ||
				typeof pagination.has_more !== 'boolean'
			) {
				throw incompleteCollection();
			}
			if ( ! sentCursor && pagination.offset !== offset ) {
				throw incompleteCollection();
			}
			if ( pagination.has_more ) {
				if ( page.tasks.length !== pagination.limit ) {
					throw incompleteCollection();
				}
				if (
					typeof pagination.next_cursor === 'string' &&
					pagination.next_cursor !== ''
				) {
					nextCursor = pagination.next_cursor;
				} else if (
					pagination.next_cursor !== undefined &&
					pagination.next_cursor !== null
				) {
					throw incompleteCollection();
				} else if (
					! sentCursor &&
					( ! Number.isSafeInteger( pagination.next_offset ) ||
						pagination.next_offset !== offset + pagination.limit )
				) {
					// Offset fallback for hosts and clients that predate cursors.
					throw incompleteCollection();
				} else if ( sentCursor ) {
					throw incompleteCollection();
				}
				if (
					nextCursor &&
					( nextCursor === sentCursor ||
						seenCursors.has( nextCursor ) )
				) {
					throw incompleteCollection();
				}
			} else if (
				pagination.next_offset !== null ||
				( pagination.next_cursor !== undefined &&
					pagination.next_cursor !== null )
			) {
				throw incompleteCollection();
			}
		}

		for ( const task of page.tasks ) {
			const id = Number( task?.id );
			if ( ! Number.isSafeInteger( id ) || id < 1 ) {
				throw incompleteCollection();
			}
			// A concurrent insert or edit can shift a row across a page
			// boundary. Keep the first copy instead of failing the load.
			if ( seenIds.has( id ) ) {
				continue;
			}
			seenIds.add( id );
			tasks.push( task );
		}
		if ( ! pagination?.has_more ) {
			return tasks;
		}
		if ( sentCursor ) {
			seenCursors.add( sentCursor );
		}
		if ( nextCursor ) {
			cursor = nextCursor;
		} else {
			cursor = null;
			offset =
				( pagination.next_offset as number ) ??
				offset + pagination.limit;
		}
	}
};
