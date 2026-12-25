import type { ApiClient } from './client';
import type {
	Note,
	NotePage,
	NoteGroupPage,
	NoteFilters,
	NotePatch,
	NoteActionRequest,
	NoteActionReceipt,
	NoteExport,
} from '../types/notes';

/**
 * Typed transport contract; current permissions and versions remain server owned.
 * @param client
 */
export const notesApi = ( client: ApiClient ) => ( {
	list: ( filters: NoteFilters, signal?: AbortSignal ) =>
		client.get< NotePage >( 'notes', {
			params: filters,
			...( signal ? { signal } : {} ),
		} ),
	groups: ( filters: NoteFilters, signal?: AbortSignal ) =>
		client.get< NoteGroupPage >( 'notes/groups', {
			params: filters,
			...( signal ? { signal } : {} ),
		} ),
	get: ( id: number, signal?: AbortSignal ) =>
		client.get< { note: Note } >(
			`notes/${ id }`,
			signal ? { signal } : {}
		),
	update: ( id: number, patch: NotePatch ) =>
		client.patch< { note: Note } >( `notes/${ id }`, patch ),
	/**
	 * Keep a note with the notes of another source; null leaves it on its own.
	 * @param id
	 * @param expectedVersion
	 * @param likeNoteId      A note already in that group.
	 */
	moveToSource: (
		id: number,
		expectedVersion: number,
		likeNoteId: number | null
	) =>
		client.post< { note: Note } >( `notes/${ id }/source`, {
			expected_version: expectedVersion,
			like_note_id: likeNoteId,
		} ),
	createTask: ( id: number, request: NoteActionRequest ) =>
		client.post< NoteActionReceipt >( `notes/${ id }/actions`, request ),
	export: ( id: number ) =>
		client.get< NoteExport >( `notes/${ id }/export` ),
	updateAsset: (
		id: number,
		assetId: number,
		expectedVersion: number,
		alt: string
	) =>
		client.patch< { note: Note; asset: Note[ 'assets' ][ number ] } >(
			`notes/${ id }/assets/${ assetId }`,
			{ expected_version: expectedVersion, alt }
		),
	purge: (
		id: number,
		expectedVersion: number,
		confirmation: 'delete_permanently'
	) =>
		client.delete< { deleted: true; id: number; persisted: true } >(
			`notes/${ id }`,
			{ data: { expected_version: expectedVersion, confirmation } }
		),
} );
