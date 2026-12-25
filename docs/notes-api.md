# Notes API contract

Current contract for first-class knowledge notes. Notes are independent of
task-private working notes. This API uses `pandatask/v1` and requires an
authenticated WordPress user. Every response uses `private, no-store`.

Note, asset and target record IDs are positive integers no greater than
`9007199254740991`, the JavaScript safe-integer limit. `expected_version` is the
positive current optimistic note revision, not a note record ID. In history
responses, `version` names the historical revision being read; a restore still
uses a separate `expected_version` for the current note.

## Audience and content

`scope` is `private` (default) or `board`, fixed at capture. A private note has
`board_name: user_N` and `owner_user_id: N`, derived from the authenticated user.
Administrators and Inbox delegates do not bypass private ownership. A board note
has a non-personal `board_name`, no individual owner, and uses current board
read/write permissions. Scope, owner, creator and capture identity cannot be
changed by editing, categorizing, linking or restoring a revision.

Capture requires `capture_id`, an opaque 8–128 character client-generated key
using letters, numbers, `.`, `_`, `:`, or `-`. It is unique per creator. Its
durable request digest excludes generated IDs and server timestamps. Retrying
unchanged input returns the authorized saved note. Changed input conflicts;
revoked access prevents replay. Notes never enter generic transient replay storage.

`content` is a string with `content_format: plain` (default) or `html` on REST.
MCP also accepts Markdown and converts it before calling REST. Stored content
is sanitized rich HTML with `format_version: 1` and derived plain search text.
The limit is 200,000 visible Unicode characters and 1 MiB of sanitized HTML. HTML preserves ordinary
rich text, tables, code and Mermaid figures. Scripts, event handlers, embedded
media and external images are excluded. Protected note images are added through
the asset contract. Empty text is allowed so a newly captured note can receive
sources or assets.

`title` is optional, at most 255 characters. A blank or omitted title is stored
as an empty string, and `title` is always returned as stored. Every returned
note, summary and revision note also includes a read-only, non-empty
`display_title` derived on read: the stored title when present; otherwise the
start of the text with whitespace collapsed and clipped at a word boundary to
80 characters with `…`; otherwise the first non-empty source title with the
same limit; otherwise the first asset as `Screenshot, <date>`, `Image, <date>`
or `Voice note, <date>` using the site date format and time zone and the note's
creation date; otherwise `Untitled note`. Retry digests for an empty title keep
the old fallback title so earlier captures still replay. A bounded one-off
upgrade pass clears stored titles that exactly match the old fallback rule,
without changing versions, edit dates, revisions or capture digests.
`instructions` is optional plain text, at most 10,000 characters, stored apart
from captured content. It records user intent for an agent; the server does not
execute it. `origin` is `user`, `agent`, or `import`, defaulting to `user`.

`category_id` is nullable and must belong to the note's own `board_name`.
Sources are a complete replacement list on update, at most 20 entries. Each
source has an optional existing `id`, `kind` (`web`, `library`, `manual`),
`namespace`, `url`, `external_id`, `title`, `excerpt`, `source_version`,
`locator` (a bounded JSON object), and optional `captured_at` (UTC ISO 8601).
At least a URL or external identity is required. URLs are HTTP(S), without
embedded credentials; they are stored without server-side fetching. Titles and
external identities are at most 255 characters, excerpts 50,000 characters,
locators 8 KiB (16 KiB for the reserved native capture namespace). The normalized capture/update payload is at most 2 MiB.
Generated source IDs and capture times are not part of the retry digest.

The MCP `note_capture` schema accepts all of these nested source fields and
forwards them to REST. The PHP SDK may decode an empty root `locator: {}` as an
empty array; the handler restores that known field to an object. PHP cannot
distinguish an empty nested JSON object from an empty array after decoding, so
that distinction is not preserved for nested empty values.

## Notes from the same source

Every note carries the text it was taken from, read-only: `source` in a summary
and `source_group` in a full note, `{key,title,url}` or `null`. Notes with the
same `key` belong together. The first source that names a text decides, by its
web address, otherwise its file, otherwise its title. A source from another
program without an address is known by its `namespace` and `external_id`, so two
of them stay apart even under one title. An address is compared
without its scheme, `www.`, tracking parameters, a trailing slash and the place
on the page. A window title is used without the name of its application.

A reader who may see several boards finds their notes from one source together;
`board_name` narrows the list to one of them.

The group follows the sources when they are edited, until someone chooses the
note's place by hand. `POST /notes/{id}/source` keeps a note with another source, named by any
readable note from it in `like_note_id`; `null` leaves the note on its own. A
board note can only join notes on its own board, since the title of a group
comes from its notes. Moving changes neither the note's own sources nor its
version. A published snapshot is grouped by the sources it was published with.

A summary's `quote` holds the start of the passage behind the note, at most 300
characters, and is empty when the note's own text already shows it.
`sort=reading` puts notes without a passage first, as thoughts on the whole
text, then the others in the order they were made.

## Routes

| Method and route | Input and result |
| --- | --- |
| `POST /notes` | Capture fields above, optional `references`; returns `{note, replayed, persisted:true}` (201, or 200 for replay). |
| `GET /notes` | `scope=visible\|private\|board`, optional `board_name`, `search`, `category_id`, `target_type`, `target_id`, `unfiled`, `state=active\|trash\|all`, `source_key`, `sort=updated\|newest\|oldest\|reading`, `page`, `per_page`; returns `{notes,total,page,per_page,total_pages}`. |
| `GET /notes/groups` | The same filters; returns `{groups,total,page,per_page,total_pages}`, one entry per source and one per note without a source: `{source,count,updated_at,latest}`. Counts cover only notes the reader can see and the filters match. |
| `GET /notes/{id}` | Returns `{note}` with current sources and visible references. |
| `PATCH /notes/{id}` | `expected_version` and supplied title/content/instructions/category/sources/origin; returns `{note}`. |
| `POST /notes/{id}/actions` | `expected_version`, durable actor-scoped `capture_id`, `board_name`, and nonempty task `name`; optional `description` (HTML on REST), `project_id`, `priority` (1–10, default 5), `deadline` (strict `YYYY-MM-DD` or null), and `origin`; creates one task and a related note reference atomically, returning `{note,task,persisted:true,replayed}`. |
| `GET /notes/{id}/export` | Returns the exact current permission-filtered versioned document `{format:"pandatask-note",format_version:1,exported_at,note}`. It excludes capture secrets, asset hashes/storage keys/download URLs, binary bytes and revision history. |
| `POST /notes/{id}/references` | `expected_version`, `target_type=project\|task\|note`, `target_id`, optional `origin`; returns `{note}`. |
| `DELETE /notes/{id}/references/{target_type}/{target_id}` | `expected_version`, optional `origin`; returns `{note}`. |
| `POST /notes/{id}/publish` | Source `expected_version`, new `capture_id`, destination `board_name`, optional destination category and `include_sources` (true), `include_references` (false), `include_instructions` (false), `include_device_context` (false); returns `{note,replayed,persisted:true}`. |
| `GET /notes/{id}/revisions` | Bounded metadata list, same pagination shape with `revisions`. |
| `GET /notes/{id}/revisions/{version}` | Returns `{revision}` containing a permission-filtered snapshot. |
| `POST /notes/{id}/revisions/{version}/restore` | Current `expected_version`, optional `origin`; returns `{note}` with a new version. |
| `POST /notes/{id}/source` | `expected_version`, `like_note_id` (a note from the source to join, or `null`), optional `origin`; returns `{note}`. |
| `POST /notes/{id}/trash` | `expected_version`, optional `origin`; returns `{note}`. |
| `POST /notes/{id}/restore` | `expected_version`, optional `origin`; returns `{note}`. |
| `DELETE /notes/{id}` | Permanently deletes only a trashed note. Requires current `expected_version` and `confirmation:"delete_permanently"`; returns `{deleted:true,id,scope,board_name,persisted:true}`. |

The notes and asset registrars define 20 endpoint records across 15 registered
route patterns, representing 21 method/path pairs because the binary content
endpoint accepts both `GET` and `HEAD`.

A full note includes ID, scope, board, owner, creator/editor, the stored `title`
which can be empty, the read-only `display_title`, sanitized `content`,
`format_version`, instructions, category, version, UTC timestamps,
`trashed_at`, sources, visible references, asset metadata, `can_edit`, and
`can_purge`. `can_purge` reflects current deletion permission: private-note owner,
or a board-note writer who can also manage that board. A true value does not skip
the required trash state, current-version check or explicit delete confirmation.
Lists return summaries with the stored `title`, `display_title`, a bounded text
excerpt, audience and version, without full bodies/instructions. Note names in
reference summaries use `display_title`. A summary excerpt uses body plain text
when it exists; otherwise it falls back to the first nonempty source excerpt in
source order. A summary also has `image_count` and `image`: the first current image
or screenshot (`id`, `kind`, `alt`, `bytes`, `download_url`), or null. The address
returns the original; there are no smaller copies.
Capture digests and raw revision JSON are never returned. `unfiled` means no
category and no currently visible project/task reference; hidden references
cannot affect this filter. Page size is 1–100, default 30. Search is literal,
bounded to 200 characters, over title, body and source titles/excerpts/URLs. The
list query applies current audience and target-visibility restrictions before
computing the total and uses the same predicate for the paginated page.
Permission checks and database errors propagate; a failed count/page query does
not become a partial successful list.

Every reference requires permission to edit the note and read the target. A
reference grants no access. Display, history and inverse target filtering require
current access to both ends; hidden IDs, titles, URLs and counts are omitted.
Project/task deletion unlinks references while preserving the note and recording
a new revision. Deleted categories are cleared without changing audience.

Publication reads the locked current private snapshot, checks its expected
version and destination write access, and creates a new board note in one
transaction. The private original and version history are retained. The
published note copies the stored `title` as it is, empty or not, and derives
its own `display_title` on read. Sources get
new IDs. The new note's initial history contains only its published snapshot.
Its `published_from` reference is visible only to readers of both notes. Ordinary
references are copied only when explicitly requested and currently authorized.

## Atomicity and errors

Capture creates the note, sources, references and revision together. Every
subsequent change locks the note, checks current write access and
`expected_version`, applies the complete validated change and inserts its
revision in one transaction. Revision snapshots include current content,
sources and references. Restore creates a new version; missing or now
inaccessible targets are omitted, and removed categories become null.
Trash is reversible and does not delete sources/history or change ownership.
Versions count content edits only, so trashing and restoring from trash add
neither a version nor a revision row; the trash state is read from the
note's `trashed_at`.
Permanent deletion is separate and explicit. It locks the note and incoming
references, rechecks authorization and current version, and requires that the
note already be trashed. The private-note owner may delete; deleting a board note
requires both note write permission and board-management permission.
Administrators do not bypass private ownership. The REST receipt field is `id`;
MCP also projects it as `note_id`.

The WordPress personal-data exporter includes current private notes owned by
the requested user. Erasure permanently removes those private notes. Notes owned
by another person or a board are retained when they contain that user's
attribution; matching actor/creator/editor/owner metadata is anonymized while
authored note/source text remains intact. The `deleted_user` cleanup operates on
the current blog's prefixed tables only. Multisite installations must perform
the corresponding per-site handling explicitly.

Reference writes acquire the existing dependency-graph lock and then the project
hierarchy lock before starting a transaction. This shares task/project deletion
serialization. System reference/category cleanup joins its caller's transaction
and locks affected notes in ascending ID order before recording revisions.

Errors use `WP_Error`: 401 unauthenticated, 403 forbidden, 404 absent note or
revision, 400 invalid input, 409 stale version or capture-key conflict, 503 lock
contention, and 500 storage failure. A stale version response includes only the
authorized `current_version`; it never replaces the caller's proposed content.
No-op reference requests may retain the current version, after checking CAS.

The additive migration uses `notes`, `note_sources`, `note_references` and
`note_revisions` under the existing Pandatask database prefix. Note version,
capture uniqueness, reference uniqueness and revision uniqueness are indexed.
Task actions add `note_actions`, with durable uniqueness on actor plus capture
ID.
Rollback retains these tables and their data; older plugin packages ignore
them. Protected assets use the separate additive [asset tables and contract](note-assets-api.md).

Native HTTP MCP exposes 18 first-class Note tools in every profile, including
normal `core`: `note_capture`, `note_list`, `note_get`, `note_update`,
`note_link`, `note_unlink`, `note_publish`, `note_history`,
`note_revision_restore`, `note_trash`, `note_restore`, `note_asset_add`,
`note_asset_get`, `note_asset_remove`, `note_action_create`,
`note_asset_update`, `note_export`, and `note_delete`. Reads use
`{ok:true,data}` and do not claim mutation or dry-run state. Writes use the
native dry-run guard and default to compact receipts; `response_mode:"full"`
returns the complete REST result. Action creation returns the task ID and
durable replay flag. Export is a direct read of the versioned REST document and
adds no write boilerplate.

REST preserves nested JSON object/array shapes in source locators. The current
PHP MCP SDK decodes nested empty objects as empty arrays; the handler preserves
the known empty root locator object, but nested empty objects cannot be
distinguished from empty arrays. Omit unused nested empty objects or use REST
when that distinction matters.

## Native desktop observations

[Capture protocol v1](desktop-capture-api.md) maps exact, gesture-created desktop
observations to manual sources in the reserved `pandatask-capture:v1` namespace.
Ordinary Note mutations cannot impersonate that namespace. The locator preserves
observation milliseconds, exposed context and excerpt truncation independently of
the full Note body. The context is descriptive; file locations are never fetched.

Publication strips structured application, window and document context and its
source title by default, even when sources are included. The explicit
`include_device_context:true` choice shares it. This does not rewrite text already
present in the Note body or excerpt. The UI previews that context before sharing.
Notes JSON export remains metadata-only; it is not a backup of media originals.
