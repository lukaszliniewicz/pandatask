type NoteScope = 'private' | 'board';
type JsonValue =
	| null
	| boolean
	| number
	| string
	| JsonValue[]
	| { [ key: string ]: JsonValue };
interface NoteSource {
	id?: number;
	kind: 'web' | 'library' | 'manual';
	namespace: string;
	url?: string;
	external_id?: string;
	title?: string;
	excerpt?: string;
	source_version?: string;
	captured_at?: string;
	locator?: { [ key: string ]: JsonValue };
}
interface NoteReference {
	target_type: 'note' | 'task' | 'project';
	target_id: number;
	relation_type: 'related' | 'published_from';
	name?: string;
	frontend_url?: string | null;
}
interface NoteAsset {
	id: number;
	kind: 'image' | 'screenshot' | 'audio';
	filename: string;
	alt: string;
	mime_type: 'image/png' | 'image/jpeg' | 'image/webp' | 'audio/wav';
	bytes: number;
	width: number | null;
	height: number | null;
	content_hash?: string | null;
	duration_ms?: number | null;
	sample_rate?: number | null;
	channels?: number | null;
	description?: string | null;
	download_url?: string;
}
interface NoteSummaryImage {
	id: number;
	kind: 'image' | 'screenshot';
	alt: string;
	bytes: number;
	download_url: string;
}
/** The text a note was taken from, shared by every note from it. */
interface NoteSourceGroup {
	key: string;
	title: string;
	url: string;
}
interface NoteSummary {
	id: number;
	scope: NoteScope;
	board_name: string;
	owner_user_id: number | null;
	title: string;
	display_title: string;
	category_id: number | null;
	version: number;
	created_at: string;
	updated_at: string;
	trashed_at: string | null;
	excerpt: string;
	/** Passage behind the note, empty when its text already shows it. */
	quote: string;
	/** Null for a note that stands on its own. */
	source: NoteSourceGroup | null;
	/** First current image; null when the note has none. */
	image: NoteSummaryImage | null;
	image_count: number;
}
export interface Note extends Omit<
	NoteSummary,
	'excerpt' | 'quote' | 'source' | 'image' | 'image_count'
> {
	content: string;
	instructions: string;
	format_version: number;
	created_by: number;
	updated_by: number;
	can_edit: boolean;
	can_purge: boolean;
	frontend_url: string | null;
	source_group: NoteSourceGroup | null;
	sources: NoteSource[];
	references: NoteReference[];
	assets: NoteAsset[];
}
export interface NoteFilters {
	scope?: NoteScope | 'visible';
	state?: 'active' | 'trash' | 'all';
	board_name?: string;
	category_id?: number;
	search?: string;
	target_type?: NoteReference[ 'target_type' ];
	target_id?: number;
	unfiled?: boolean;
	source_key?: string;
	/** "reading": notes on the whole text first, then in the order taken. */
	sort?: 'updated' | 'newest' | 'oldest' | 'reading';
	page?: number;
	per_page?: number;
}
export interface NotePage {
	notes: NoteSummary[];
	total: number;
	page: number;
	per_page: number;
	total_pages: number;
}
export interface NoteGroupPage extends Omit< NotePage, 'notes' > {
	groups: {
		source: NoteSourceGroup | null;
		count: number;
		updated_at: string;
		latest: NoteSummary;
	}[];
}
export interface NotePatch {
	expected_version: number;
	title?: string;
	content?: string;
	content_format?: 'plain' | 'html';
	instructions?: string;
	category_id?: number | null;
	sources?: NoteSource[];
}
export interface NoteActionRequest {
	expected_version: number;
	capture_id: string;
	board_name: string;
	name: string;
	description?: string;
	project_id?: number | null;
	priority?: number;
	deadline?: string | null;
}
export interface NoteActionReceipt {
	note: Note;
	task: {
		id: number;
		name: string;
		board_name: string;
		frontend_url: string | null;
	};
	persisted: true;
	replayed: boolean;
}
export interface NoteExport {
	format: 'pandatask-note';
	format_version: 1;
	exported_at: string;
	note: Omit< Note, 'assets' > & {
		assets: Omit< NoteAsset, 'download_url' >[];
	};
}
