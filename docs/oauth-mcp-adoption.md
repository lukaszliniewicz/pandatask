# OAuth MCP adoption

Pandatask's native MCP endpoint works with a WordPress Application Password
without any companion. OAuth is optional: install the separate WordPress MCP
Connect companion when a client needs delegated OAuth access instead.

The companion owns the shared issuer, consent, credentials and request
identity. Pandatask owns its tools, schemas, canonical REST and domain
policies, and the operation-to-scope mapping. The resource identity is the
configured site origin plus `/wp-json/pandatask-mcp/v1/mcp`. No network
plugin or companion theme is required, and core Pandatask remains usable
without the companion. Configure and provision the companion before
connecting an OAuth client, then connect the client to that exact endpoint.

Initial OAuth consent follows the site setting under "AI connections (MCP)"
on Pandatask's settings page: `read_write` requests only `pandatask.read` and
`pandatask.write`, and `all` requests the full ten-scope vocabulary. Fresh
installations start with `read_write`; installations that existed when the
setting arrived keep `all`. With MCP Connect 0.1.1 or newer, either request is
intersected with current account eligibility before approval: an `all` request
gives ordinary users and group administrators nine domain scopes, and only
site administrators (`manage_options`) can also approve `pandatask.admin`.
Explicitly narrower client requests remain narrow, and existing grants keep
the scopes they were granted; refresh does not enlarge a grant. Neither
consent nor group administration grants another user's private notes.

## Scope contract

The machine-readable contract is `src/Mcp/oauth-operation-manifest.v1.json`;
`OAuthOperationManifest` resolves required scopes from catalog-validated
input. The manifest covers all 110 tool names and exactly preserves the
current core/full/admin profiles (36/106/110). Profiles control tool
availability and are not user roles. Scope names have no implicit hierarchy.

| Scope | Delegated ceiling |
| --- | --- |
| `pandatask.read` | Permitted board/task/project/work metadata and records |
| `pandatask.write` | Permitted domain mutations; current object/field rights still apply |
| `pandatask.admin` | Installation-wide board directory, unscoped user directory and the existing administrative batch surface |
| `pandatask.notes.read` | Knowledge-note text/history and permission-filtered text export |
| `pandatask.notes.write` | Knowledge-note edits and lifecycle operations |
| `pandatask.task_notes.read` | Explicit task-private-note text access |
| `pandatask.task_notes.write` | Task-private-note updates |
| `pandatask.files.read` | Explicit protected asset bytes, including base64 and copies made for publication |
| `pandatask.files.write` | Note asset creation/removal and final note purge that can remove assets |
| `pandatask.sharing.write` | Audience, delegation or assignment changes and private-to-board publication |

Scopes cap the connection's authority; existing board membership, task roles
and private-note ownership still decide whether the action is allowed. Write
operations that read or return existing records explicitly require their
corresponding read scopes too. A write suffix never implies read permission.

## Conditional and compound operations

- `user_search` with a board uses read scope and canonical board access; an
  omitted/empty board additionally needs admin scope and its native admin gate.
- `note_asset_get` returns metadata by default. Explicit `include_content=true`
  additionally requires file-read scope. Raw streaming URLs remain subject to
  their separate authenticated viewer boundary; URLs are not grants.
- Board-scoped `note_capture` and `note_publish` require sharing scope. Publish
  copies assets by default and also needs file-read unless `include_assets=false`.
  Text-only `note_export` exposes no asset bytes, storage keys or download URLs.
- Task and project assignment fields, including nested workflow/bulk fields and
  empty arrays that remove people, require sharing scope. Dedicated assignment,
  inbox delegation and board-move writers always require it. Follow-up creation
  also always requires it because the native handler copies source participants
  by default. A task's board move still checks source and destination authority.
- `task_private_note_update` always writes both sharing booleans in its existing
  payload, so it requires sharing scope even for a content edit. Avoid silently
  treating it as a text-only operation. Its owner-only service remains decisive.
- `note_action_create` enters the note REST route, then creates the task through
  its domain service. Source-note write, destination-board write and exact project
  membership must all survive the adapter; task-create REST admission is not
  assumed to have run inside that service.
- `batch_execute` remains admin-only, with its fixed 11 action selectors. Do not
  make it member-visible by removing the outer gate. First-class bulk workflows
  retain per-task REST authorization and all required scopes.
- `task_time_resolve` is a mutation despite its native task-read callback.
  `project_plan` includes writes and rollback deletes. Both need write scope;
  read-only annotations or a successful dry-run never authorize real effects.

Scope resolution receives the same normalized input that the handler executes,
before effects and before idempotency replay. Unknown tools, profiles and
selectors fail closed. The adapter returns transport 401/403 challenges for
delegation failures and preserves application errors for domain denials.
