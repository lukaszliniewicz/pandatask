# Task private notes

Pandatask private notes hold creator-owned working context for one task. They
are separate from the shared task description and are never included in
ordinary task list, search, board context, briefing, or task detail payloads.
Use `task_private_note_get` to read the note when the authenticated user is
the creator or an allowed current assignee/supervisor. The REST API is the
authority for visibility: assignees and supervisors can be read-only when the
corresponding sharing flag is enabled, and administrator status alone does not
grant access.

`task_private_note_update` is a complete replacement. Every write supplies
`content`, both `share_with_assignees` and `share_with_supervisors` flags, and
`expected_version` from the latest read. Markdown and plain input is converted
to canonical HTML by MCP before the request. The converted content is limited
to 100,000 Unicode characters. A stale revision returns
`pandatask_private_note_conflict` with HTTP 409; reconcile the latest note
before retrying. A forbidden read or write returns
`pandatask_private_note_forbidden` with HTTP 403.

The default write response is minimal and keeps task identity, note version,
audience flags, and `can_edit`, while omitting note bodies and history. Use
`response_mode: "full"` only when the authorized note body is needed. Dry-run
returns the exact replacement request without network access. This route does
not use idempotency keys; optimistic revision checks protect replacements and
avoid caching private content in generic mutation replay state.

Recurring task occurrences do not copy
private notes automatically; each occurrence has its own note and revision.
