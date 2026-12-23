# Password-protected recovery sets, version 1

A recovery set is an exclusively created private directory. Its final
`manifest.pcrs` authenticates the ordered parts. Each part is an unchanged CCRA
version-one container with fresh salt and nonce and the existing
Argon2id/NFC/XChaCha20-Poly1305 protection. Its logical payload is the oldest
version that can hold the content: five, six when a capture or the draft has a
title, a task destination or a computer name, and seven when a capture or the
draft is Markdown (capture envelope six). Legacy single-file archives and
logical payload versions one to six remain readable. Builds before 0.3.0 refuse
a set that needs version six, and builds before 0.4.0 refuse a set that needs
version seven, before they write anything. Each logical capture fits in one part;
current first-release recordings (120 MiB maximum) fit below the legacy 128 MiB
part ceiling. Unsupported larger logical records fail before publishing a set.

Parts are `part-000001.ccra`, `part-000002.ccra`, etc. Pack complete records to a
64 MiB target, putting an individually larger record in its own part. Exact
legacy framing must remain below 128 MiB. At most 100,000 captures/parts are
allowed. Export pins a read-only SQLite snapshot, never exports the OS vault
key, profiles, credentials or remote destination authority, and never writes
plaintext media to a temporary file. A failed/incomplete export cannot replace
an existing destination or publish a success manifest.

The SQLite view is pinned when the native snapshot is acquired. If an original
attachment is deleted before its file is opened, export fails safely. Once an
original file is open, its authenticated bytes remain valid snapshot data even
if that original is deleted while the export continues. No export/delete lease
is held; capture and deletion can continue during encryption and publication.

Manifest bytes: `PCRS` (4), version `1` (1), salt (16), nonce (24), unsigned
big-endian plaintext byte length (8), then XChaCha20-Poly1305 ciphertext/tag.
The key derivation uses the existing recovery Argon2id parameters and NFC
password normalization, without trimming. AAD is
`pandatask-capture:recovery-set-manifest:v1\0` followed by the entire 53-byte
header. Maximum plaintext is 16 MiB. The encrypted JSON has `version:1`,
`set_id` (UUID), `created_at_ms`, `capture_count`, `parts` and nullable
`ordinary_draft`. Each ordered part has `index`, fixed `filename`, `bytes`,
`sha256` and ordered `capture_ids`. No user filenames nominate local paths.
Manifest and parts are written privately, flushed and synced before an atomic
no-replace directory publication and parent-directory sync.

Import authenticates the manifest and verifies the entire set's fixed names,
lengths, hashes, per-part AEAD, record identities and relation topology before
the first capture mutation. Missing, reordered, duplicate, changed, symlinked or
truncated parts fail closed. Parent captures precede annotations. Imports commit
bounded parts using existing idempotent recovery logic; storage interruption
reports completed parts/imported/skipped counts and a resumable incomplete state.
Retry checks the set again and skips exact captures already accepted. Source
files remain unchanged. A reimport cannot retarget an existing destination.

Imported captures are unassigned. The active ordinary draft is included inside
the encrypted manifest. Restore it only into an empty receiving composing slot,
preserving its ID/revision; an already committed draft ID is never resurrected.
An occupied, different draft yields an explicit draft conflict without overwrite.
This does not prevent importing captures. A recovery export is a media backup;
the ordinary Note JSON export remains metadata-only.
