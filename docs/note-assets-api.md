# Protected Note images, screenshots and voice

Notes keep media outside public WordPress uploads. Current note permissions
apply to every metadata and file request, including images retained by history.
Sharing an image URL does not grant access. Publication copies the selected
current images into the new board snapshot; the private note and its history
remain private.

You may set `PANDATASK_PROTECTED_MEDIA_DIR` in `wp-config.php`, or the
`pandatask_protected_media_dir` filter, to an absolute private directory outside
all web document roots, WordPress content and public uploads. When neither
sets a root, Pandatask uses a default directory beside the WordPress root:
`.pandatask-media` in the parent directory of `ABSPATH`. The settings screen
reports the effective root and whether it is usable. Back up the entire
effective private root together with the database; restoring only the database
does not restore protected media bytes. The server must be able to create its
`notes` subdirectory in the effective root. Uploads fail closed when the
effective root is not absolute, is inside a web root, is symlinked, or its
parent directory does not exist. Existing text notes and references remain
usable without image storage.

New files are written beneath
`<private-root>/notes/<24-hex-database-namespace>/<48-hex-random-name>.(png|jpg|webp|wav)`.
The namespace is derived from the database host, database name and current
Pandatask database prefix. Every clone or restoration must use its own copied private root, regardless of
database identity. Never attach a clone to the source site's live root: imported
foreign-namespace references do not create cross-database garbage-collection
protection for the source. Independent multisite blogs may share a root when
their database prefixes differ and their asset records have independent origins.
Reads also support legacy flat 64-hex filenames and namespaced files from other
database namespaces under the restored root. New writes and orphan collection
use only the current namespace. Legacy flat keys and foreign-namespace keys are
not implicitly migrated or removed; if ownership cannot be established, bytes
are retained.

The current contract accepts PNG, JPEG and WebP images, up to 5 MiB each, 8,192 pixels
on either edge and 32 million pixels in total. A note has at most 20 current assets across images and audio. SVG, embedded HTML, remote image fetching and arbitrary files are outside
this release. Source URLs can still record references to other material.

| Method and route | Input and result |
| --- | --- |
| `POST /notes/{id}/assets` | JSON `expected_version`, stable `asset_capture_id`, `content_base64`, optional `filename`, `alt`, `kind=image\|screenshot`, `origin`; returns `{note,asset,replayed,persisted:true}`. |
| `GET /notes/{id}/assets/{asset_id}` | Returns `{asset}`. Optional `include_content=true` includes bounded `content_base64` (5 MiB image, 1 MiB audio), otherwise metadata only. |
| `GET` or `HEAD /notes/{id}/assets/{asset_id}/content` | Authenticated binary media; audio supports one Range of at most 8 MiB, plus full GET/HEAD, with private, no-store and nosniff headers. |
| `DELETE /notes/{id}/assets/{asset_id}` | JSON `expected_version`, optional `origin`; returns `{note}`. |
| `PATCH /notes/{id}/assets/{asset_id}` | JSON `expected_version`, required `alt` (at most 1,000 Unicode code points; empty clears it), optional `origin`; returns `{note,asset}`. The change is a revisioned link-level alt override. |

`asset_capture_id` uses the same opaque 8–128 character alphabet as note capture
IDs and is unique within its original note. Retry unchanged bytes and metadata
with the same key after an uncertain save. The durable digest excludes generated
IDs, paths and times. Replay rechecks note write access before returning the
saved receipt. Changed input conflicts; a stale version cannot attach a new
image. Notes and images do not use transient idempotency headers.

Image capture metadata and bytes are immutable. Adding or removing an image
checks the current note version, updates its current image links and records a
new revision in one database transaction. The metadata patch changes only the
current link's alt override; it does not change the asset's original alt,
capture digest or bytes. Alt text is valid UTF-8 and limited to 1,000 Unicode
code points; an empty value clears the override. Removal detaches the current
image without deleting bytes needed by older revisions. Restoring a revision
restores its image links and effective alt text as well as content. Publication
accepts `include_assets` (default true) and creates new image identities for the
destination snapshot. Protected immutable bytes may be shared internally; no
storage key, filesystem path or request/capture digest is exposed. The original
content SHA-256 is public metadata for integrity checks.

Image metadata includes ID, filename, MIME type, kind, alternative text, byte
size, dimensions, creation time and an authenticated `download_url`. Browser
URLs include a current REST nonce; API clients may instead authenticate with
their Application Password. URLs are generated on read, never stored in note
content or revision snapshots. Alternative text is optional and at most 1,000
Unicode code points. JSON image-upload bodies are bounded to 8 MiB.

The additive `note_assets` and `note_asset_links` tables retain immutable image
records separately from current links. Failed uploads remove only the newly
created unreferenced file. Normal removal and rollback to an older plugin retain
existing image records and files.

Native HTTP MCP provides `note_asset_add`, `note_asset_get`,
`note_asset_remove` and `note_asset_update` in all profiles. Writes use the same
dry-run guard and compact persisted receipts as notes. `note_asset_get` can
retrieve base64 bytes explicitly; ordinary note lists and reads return image
metadata without binary payloads. The [Notes API contract](notes-api.md)
documents the 18-tool MCP surface, export, permanent deletion and privacy scope.

## Manual orphan collection

The `wp pandatask notes-gc` command previews candidates by default and reports
opaque keys without filesystem paths. It scans only the current database
namespace and considers a file orphaned only when no `note_assets` row refers to
its key, including rows retained for note history or publication copies.

```sh
wp pandatask notes-gc --limit=100
wp pandatask notes-gc --after='<opaque-key-from-next_cursor>' --limit=100
wp pandatask notes-gc --write --limit=100
```

`--limit` accepts 1–1000 and defaults to 100. `--after` resumes after the
previous batch's `next_cursor`. Only the explicit `--write` flag deletes
zero-reference files. Legacy flat keys and other namespaces are outside this
collector's scope and remain untouched.

## Original audio

The [desktop capture protocol](desktop-capture-api.md) accepts mono PCM16 WAV at
8,000–192,000 Hz, up to five minutes and 120 MiB. Media metadata is derived from
the actual bytes and must match the manifest. Ordinary `POST /notes/{id}/assets`
and MCP `note_asset_add` remain image-only; large audio uses chunked capture REST.
Audio metadata adds nullable `duration_ms`, `sample_rate`, `channels`,
`description` and `content_hash`. Audio dimensions are null and alt text is empty;
image dimensions/alt behavior remain compatible. Playback/download authorization
always follows the current Note, including assets retained by historical versions.

History restoration, publication, trash/purge, shared-file accounting, privacy
and collection include audio. JSON exports and normal MCP responses include only
metadata. Download originals through authenticated asset content or back up the
server database together with the whole protected root. Do not roll back an
installation with audio data to plugin 1.6.0; retain an audio-capable rollback.

Publication writes a checked private `.pending` file, syncs it, then atomically
links the complete original to its reserved final name. Exact retries recheck
hash, permissions and file/directory durability. Pending-only leftovers participate
in the same managed-key collection as final files; journal references protect
files awaiting capture commit. Automatic capture maintenance expires inactive
staging after seven days while retaining minimal permanent replay identities.
