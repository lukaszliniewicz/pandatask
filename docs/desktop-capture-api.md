# Desktop capture API, version 1

This is the implementation contract for Pandatask Capture. Routes are relative
to the site's canonical `/wp-json/pandatask/v1` REST root. Authentication uses
a dedicated WordPress Application Password over HTTPS. The authenticated actor
owns every capture and its private Note. Clients cannot supply an owner, board,
filesystem path or server-fetchable attachment URL. Responses are private and
`no-store`. The existing Notes and image endpoints remain compatible.

## Manifest and immutable identity

`POST /captures` accepts a UTF-8 JSON object, at most 128 KiB for legacy manifests
or 384 KiB for a validated quote-aware observation with `excerpt`. The
`X-Pandatask-Capture-SHA256` header is the lowercase SHA-256 of the **exact request
body bytes**. The client persists these bytes before its first request and reuses
them on every retry. Whitespace and object order therefore matter to identity;
servers do not reinterpret a changed representation as an identical retry.
Unknown fields, invalid UTF-8, floating point numbers and inconsistent media
descriptors are rejected. Capture and asset IDs are lowercase canonical UUIDs.

Required manifest fields (use JSON `null` for unavailable optional values):

| Field | Type and limits |
| --- | --- |
| `protocol_version` | Integer `1`. |
| `capture_id` | Stable UUID, unique per authenticated actor. |
| `kind` | `text`, `selection`, `audio`, `screenshot` or `annotation`. |
| `created_at_ms` | Integer from zero through 253402300799999 (end of UTC year 9999). |
| `text` | UTF-8 string, at most 65,536 bytes; full text becomes the Note body. |
| `observation` | `null` or the versioned observation below. |
| `parent_capture_id` | UUID only for an annotation; otherwise `null`. |
| `parent_note_version` | Positive integer only for an annotation; otherwise `null`. |
| `assets` | Ordered array, at most 20 descriptors and 512 MiB total. |

Four optional top-level fields may also be present. A client leaves a field out when it has nothing to say; JSON `null` is not accepted, and unknown fields remain rejected.

| Field | Type and limits |
| --- | --- |
| `title` | Plain single-line text, not blank, without line breaks or other control characters, at most 255 characters. Stored as the Note's title. |
| `destination` | Exactly `"task"`. A Note is the default and is never named. Refused on `audio`. |
| `client_name` | Same rules as `title`, at most 64 characters. |
| `content_format` | Exactly `"markdown"`: `text` is Markdown. Plain text is the default and is never named. |

All four are refused (`manifest`, 400) on `annotation`. A `screenshot` with `destination: "task"` requires a `title` or non-blank `text`, because a task needs a name. Task captures go to the authenticated actor's own Inbox (`user_<actor>`, state `untriaged`), never to a board. Their `capture_source` is `desktop` (shown as "Desktop app"). `capture_url` is the observation's `document_uri` when it is HTTP(S); for a screenshot it is the Note's own page, as creating a task from a Note does, and the task carries the same link attachment as an Inbox capture. The task name is the title, otherwise the first line of the text that survives plain-text sanitisation, cut to the task name limit at a word boundary where possible, and "Desktop capture" if no candidate survives. The description is the whole text escaped as plain text, sanitised as an Inbox capture keeps paragraphs, with any title text lost during sanitisation at the top as its own paragraph; it is left empty when the text is only the name and nothing was lost. `client_name` is stored next to `created_at_ms` in the manual source locator and shown as "Computer" in the Note's Capture context. A text-only task creates no source row, so its `client_name` is dropped. If a screenshot Note is in the bin or gone when its task is linked, the task is still created, without the Note link or the Note's page as `capture_url`, and the receipt keeps the recorded `note_id` and `note_version`. The same happens when the Note already has its 100 links, except that the task keeps the Note's page.

A capture with `content_format` is stored as formatted text, in the Note and in
a task's description. Bold, italic, links, bulleted and numbered lists, quotes,
headings, rules and code follow CommonMark, with two differences: a single line
break stays a line break, and web and email addresses become links by themselves.
Everything else stays the text that was typed, including HTML, entities and
indented lines. The address of an image becomes a link, after its `!`. A link
that is not to `http`, `https`, `mailto` or `tel` becomes its words followed by
the address in brackets. Text that cannot be converted whole, for example
because it holds link definitions, which CommonMark does not show, is stored as
plain text: formatting never causes a refusal. The
source excerpt keeps `text` as it was typed. A task without a title is named
after the first line of the converted text, without its signs.

Text/selection captures require nonblank text and no assets. Audio and screenshot
captures require exactly one corresponding asset. An annotation contains text,
one audio asset, or both; its parent must be a committed capture of the same actor.
An annotation appends to the existing private Note at `parent_note_version` and
never overwrites intervening edits. A conflict requires explicit resolution and
a new annotation identity; an already accepted annotation always replays its
original receipt. A missing parent receipt defers delivery. Trashed or purged
parent Notes cannot receive an annotation. An annotation whose parent capture was a
text-only task has no Note to append to and answers `parent_conflict` (409).

Every asset descriptor contains `asset_id`, `kind`, `mime_type`, `filename`,
`byte_length`, `sha256`, `width`, `height`, `duration_ms`, `sample_rate` and
`channels`. Only `screenshot` and `audio` are supported initially. Images use
PNG/JPEG/WebP, at most 5 MiB, 8,192 pixels per edge and 32 million pixels; audio
fields are null. Audio uses `audio/wav`, PCM signed 16-bit little-endian mono,
8,000–192,000 Hz, at most 300,000 ms and 120 MiB; dimensions are null. Duration is
the integer floor of PCM sample frames multiplied by 1,000 divided by sample
rate. The server derives MIME, dimensions, duration, rate, channels, size and hash
from original bytes and requires an exact match. Filenames are display metadata,
never storage names. Invalid or oversized originals remain local until repaired
explicitly; the client does not silently change the original identity.

An observation requires these fields: `version: 1`, `method` (`accessibility`,
`primary`, `paste` or `legacy_import`), `observed_at_ms`, `producer: "pandatask-capture"`,
`producer_version` (1–128 bytes), and nullable `application`, `window`, `document_title`,
`document_uri`, `file_locator`. Strings are plain UTF-8, at most 1,024 bytes each
(URI/locator 2,048), with no NUL. Observation milliseconds have the same bounds
as capture milliseconds. A document URI is HTTP(S) or a genuine local
file URI; local files are context only and are never fetched. Paste has no
application/window/document attribution. The source is a `manual` source with
namespace `pandatask-capture:v1`, external ID equal to this capture ID and this
observation in its locator. Its UTC `captured_at` uses whole seconds; exact
milliseconds remain in the locator. A convenience excerpt is independently
limited to 50,000 characters and the locator records `excerpt_truncated`.

An optional `excerpt` field on `accessibility`/`primary` observations carries the
original selected passage independently of edited `text`. It must be nonblank
UTF-8, at most 65,536 bytes with no NUL. `primary` requires it; historical
`accessibility` observations without it remain valid. `primary` means unverified
PRIMARY provenance with separately observed foreground app/document context.
The source row uses `excerpt` when present, otherwise legacy `text`; it retains
the existing 50,000-character cap. The locator excludes the duplicate excerpt.
Unknown observation fields remain rejected. `paste` and `legacy_import` cannot
carry this new field.

## Routes and receipts

`GET /capture-capabilities` returns `protocol_version: 1`,
`observation_version: 1`, `actor_user_id`, `chunk_bytes: 1048576`,
`max_manifest_bytes: 131072`, media/Note limits and the supported kinds. The client
verifies this authenticated actor before storing a destination profile.
Pandatask 1.7.5 adds `source_excerpts: true`, `primary_context: true` and
`max_quoted_manifest_bytes: 393216`, retaining the old version/128 KiB fields.
Capture titles, client names and task destinations add `capture_titles: true`,
`capture_client_names: true` and `capture_task_kinds: ["text", "selection", "screenshot"]`.
Pandatask 1.9.14 adds `capture_markdown: true` for `content_format`. A client may
send the same text without the field to an older server, where it is readable as
plain text.
Existing clients ignore unknown capability fields, and receipts for unmodified
manifests keep their original eight keys.
Before freezing or sending a quote-aware capture the client requires those
capabilities (PRIMARY also requires `primary_context`). Pairing and old frozen
requests remain compatible with older capability responses. Unsupported new
captures stay local with `upgrade_required` for explicit retry after upgrade.
Incompatible or absent capabilities require a plugin upgrade; local capture
continues and no automatic unsupported-endpoint retry loop starts.

`POST /captures` reserves the actor/capture ID and immutable digest. Text-only
requests commit immediately. Media requests return `uploading`; incomplete
captures never appear in the ordinary Notes list. `GET /captures/{capture_id}`
returns only the known identity's receipt or upload state. It has no list/search
interface and never returns manifest text, paths, credentials or other actors'
identities.

`PUT /captures/{capture_id}/assets/{asset_id}/chunks/{index}` sends raw bytes,
`Content-Type: application/octet-stream` and
`X-Pandatask-Chunk-SHA256`. Index starts at zero. Each chunk is exactly 1 MiB,
except the final chunk, whose length is fixed by the manifest. Length and digest
are checked before durable acknowledgement. An identical duplicate succeeds;
changed bytes at an accepted index conflict. Requests cannot nominate paths.

`POST /captures/{capture_id}/commit` takes an empty object. It verifies all bytes
and media metadata, publishes protected immutable files, then atomically creates
or changes the canonical Note, its assets/revision and capture receipt. A
durable journal names publication keys before filesystem publication, allowing
retry/cleanup after a filesystem/database interruption. No committed receipt
precedes both bytes and metadata. Retrying a lost response never creates a second
Note or reapplies an annotation.

All successful capture state responses have these fields:

```json
{"protocol_version":1,"capture_id":"0199a000-0000-7000-8000-000000000001","request_digest":"<64 lowercase hex>","state":"committed","note_id":123,"note_version":1,"missing_chunks":[],"replayed":false}
```

A manifest with `destination: "task"` adds `task_id` (integer or null) as a ninth
key. Every other receipt keeps exactly these eight keys. The ledger row records
the task destination and ID, so a receipt stays complete after the pending
manifest is removed. Task receipts have these states:

- text or selection: `committed`, `note_id` null, `note_version` null, `task_id` set;
- screenshot: `committed`, `note_id`, `note_version` and `task_id` set, with
  `note_version` the Note's version after the task was linked to it;
- Note saved but task not yet linked: `uploading`, all IDs null and
  `missing_chunks` empty. Calling commit again resumes at the missing step.

A text or selection task accepts together with the ledger receipt in one
transaction. A screenshot Note commits first in its own transaction, then the
task links to it in another; retrying after a lost response or a crash between
the steps leaves one Note and one task. A Note version conflict is retried once
before returning the `uploading` receipt so the client calls commit again. An
accepted row stays accepted while the Note or the task it made still exists, and
becomes `purged` when neither does.

`state` is `uploading`, `committed`, `expired` or `purged`. Note fields are null
until committed. Missing chunks are an ordered array of objects containing
`asset_id` and integer `indices`. Server receipts retain the originally committed
version, even when the Note is subsequently edited. Actor-scoped permanent
deduplication survives staging expiry and Note purge; a purged capture cannot
recreate a deleted Note. A matching replay restarts an expired staging generation
with the same identity. Uploads expire after seven inactive days. Per-actor
admission is at most ten incomplete captures and 512 MiB reserved media bytes;
actor serialization protects both admission and mutation races.

Errors use WordPress `code`, `message`, `data.status`: authentication 401/403,
unknown/other-actor identity 404, changed identity or version conflict 409,
purged target 410, oversized request 413, invalid range 416, staging quota 429,
incompatible protocol 426, invalid manifest/chunk/media 400, storage failure 500.
Messages contain no capture text, device paths or credentials. Retryable server
failures keep the exact local originals and immutable request. A failed commit
never publishes a partial Note. Explicit maintenance reconciles expired staging
and unreferenced publication keys without deleting shared Note assets.

## Audio reads and privacy

Existing asset metadata includes `content_hash`; audio adds `duration_ms`,
`sample_rate`, `channels`, `description`, with null image dimensions and no image
alt text. Revision restore/publication preserve these immutable fields. Audio
content uses the existing authenticated Note asset `/content` route, GET/HEAD
and one byte Range. Open/suffix ranges are supported; partial responses are
bounded to 8 MiB and advertise the actual `Content-Range`. Full GET streams
bounded blocks. Current Note authorization and no-store apply to every request.
MCP and JSON asset metadata never include original media by default. Explicit
inline retrieval remains bounded (images 5 MiB, audio 1 MiB) and returns 413 when
the original exceeds that bound. Note JSON export is metadata, not a media backup.

Publishing with sources strips desktop application/window/document/file context
and the computer name by default. A separate explicit `include_device_context`
choice controls sharing that structured context. Body text and quotations are
never silently rewritten. The personal-data export of a capture includes its
`task_id`; erasing a capture leaves the task to the task privacy path and does
not delete it.

## Client destination and durability

A profile is canonical HTTPS REST root plus verified WordPress user ID. A
different site/account creates a different profile. Credentials stay in the
native OS vault; the webview never receives saved passwords. Credential rotation
for the same identity preserves its profile. Each capture is bound when created;
unpaired/imported captures require explicit assignment, and changing the active
profile never retargets old captures. HTTP redirects are disabled for authenticated
requests. Profiles and frozen request bytes are protected by the local vault.
Remote acceptance is recorded only after matching capture ID, digest and state,
with a positive Note ID/version, or a positive task ID when the request asked
for a task. Only this verified state permits deliberate local
original cleanup.

Fixtures in `desktop/contracts/` use synthetic public text and generated media;
they are source contracts and never contain real captures or credentials.
