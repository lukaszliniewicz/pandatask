# Native Pandatask MCP

Pandatask provides an MCP endpoint directly in the WordPress plugin:

```text
https://your-site.example/wp-json/pandatask-mcp/v1/mcp
```

Use the site's actual REST URL, including its WordPress subdirectory where applicable. No network plugin or companion theme is required. Tools execute through the existing REST routes as the authenticated WordPress user.

## Installation and authentication

Install a complete plugin package built by `npm run zip`. It includes production dependencies from `composer.lock`. Source installations require `composer install --no-dev --prefer-dist --optimize-autoloader`.

Requirements: WordPress 6.6+, PHP 8.2+, the PHP extensions required by Composer, and HTTPS. Create a separate WordPress Application Password for each client and configure HTTP Basic authentication in that client or its connection layer. Ordinary WordPress users can connect; existing board, task, project, work and private-note permissions apply. Administrator tools still require administrator privileges. Login cookies, REST nonces and primary passwords do not authenticate MCP.

### Optional OAuth

The OAuth adapter uses the separate WordPress MCP Connect companion. The same
companion supports a standalone Pandatask installation; no network plugin or
companion theme is required. Configure and provision the companion
before connecting an OAuth client. Pandatask's resource is the exact MCP endpoint
above, including any WordPress subdirectory. The companion publishes its issuer
and path-specific protected-resource metadata. Installing Pandatask alone keeps
the Application Password connection available.

Initial OAuth consent follows the site setting under "AI connections (MCP)"
on Pandatask's settings page, shown while MCP Connect is active. "Read and
write tasks (recommended)" (`read_write`) requests only `pandatask.read` and
`pandatask.write`; "Everything the account may do" (`all`) requests the full
ten-scope vocabulary. Fresh installations start with `read_write`.
Installations that existed when the setting arrived keep today's behaviour
with `all`, decided once at activation or on the first load after the update.
With `read_write`, the remaining scopes (notes, task notes, files, sharing and
`pandatask.admin`) are requested step-up when a tool needs them, through the
usual scope challenge and additional consent; with `all`, they are part of
the first consent request. The setting drives the registered resource's
initial scopes, the protected-resource metadata and the initial 401 scope
challenge; the issuer metadata always lists the full vocabulary. With MCP
Connect 0.1.1 or newer, either request is intersected with the scopes
currently available to the signed-in account: for `all`, ordinary users and
editors receive nine operational scopes and site administrators can also
approve `pandatask.admin`. Explicitly narrower client requests remain narrow
and can require additional consent for later operations. Existing connections
keep the scopes they were granted; refresh does not enlarge a grant. A client
that cannot act on a step-up challenge can still read and write ordinary tasks
on a new `read_write` connection, while tools needing a further scope fail
with that challenge until the user consents again.

Scopes cap the connection's authority; existing board membership, task roles and
private-note ownership still decide whether the action is allowed. Group
administrators and moderators retain their group rights without receiving
installation administration rights.

OAuth discovery filters installation-admin tools for ordinary users and may
include tools that need a later scope upgrade. The configured tool profile controls
availability and does not grant permissions. Invalid or revoked tokens fail even
when the browser has a valid WordPress login cookie. Refreshing an access token
preserves the same connection's legacy MCP session; permissions and scopes are
checked again on every call.

See [OAuth MCP adoption](oauth-mcp-adoption.md) for how OAuth scopes map to
operations for an installer.

Installing an updated package does not update any MCP client's cached
discovery. Reconnect each client through its own configuration and verify
current tools with fresh HTTP discovery; these instructions do not establish
any particular client connection or cache state.

## Client migration

The Node and stdio adapter has been retired. Configure each MCP client for Streamable HTTP at the endpoint above, with an `Authorization: Basic ...` header derived from a dedicated WordPress Application Password. Keep credentials in the client's protected secret store, outside the repository.

Check the operator constants below when migrating a write-enabled client. A globally enabled native dry-run guard cannot be overridden by a client argument. Confirm the transport, profile and effective dry-run setting through `connection_check`; a client that merely connects does not by itself prove acceptance.

## Operator configuration

Optional constants in `wp-config.php`, before WordPress loads plugins:

```php
define( 'PANDATASK_MCP_TOOL_PROFILE', 'core' ); // core (default), full, or admin.
define( 'PANDATASK_MCP_DRY_RUN', true );       // Default: previews only.
```

Set `PANDATASK_MCP_DRY_RUN` to boolean `false` to enable authorized writes. The tool argument `dry_run: true` still previews an individual write. A client cannot override a globally enabled guard with `dry_run: false`. Configuration belongs to the WordPress server; retired adapter environment variables no longer apply.

The source catalog declares 38 tools for `core`, 107 for `full` and 111 for
`admin`. These are source declarations, not proof of an installed plugin's live
discovery or a long-lived client's cached tool list. Profiles control discovery
rather than permissions; existing board, task and note permissions still apply.
A client cannot choose a profile in a request. The WordPress operator sets
`PANDATASK_MCP_TOOL_PROFILE` in `wp-config.php` before WordPress loads (`core`
is the default), then the client reconnects or restarts and performs fresh
discovery.

`core` covers everyday member work: `connection_check`, `board_list_writable`,
`board_get_context`, `daily_briefing`, `task_list`, `task_list_visible`,
`task_get`, `task_private_note_get`, `task_private_note_update`,
`task_checklist_get`, `task_checklist_update`, `task_create`,
`task_create_subtask`, `task_update`, `task_set_status`, `task_complete`,
`task_reopen`, `task_move_preview`, `task_move`, `comment_list`,
`comment_create`, `task_time_log`, `task_time_resolve`, `task_work_get`,
`work_log`, `work_list`, `work_get`, `work_update`, `work_report`,
`work_type_list`, `work_area_list`, `inbox_list`, `inbox_capture`,
`inbox_set_state`, `inbox_discard`, `note_capture`, `note_list` and `note_get`.

`full` contains `core` plus the other member tools (107 total):
`board_get_summary`, `board_deadline_review`, `board_get_workload`,
`user_search`, `task_status_list`, `task_status_create`, `task_status_update`,
`task_status_archive`, `task_recurrence_get`, `task_get_history`,
`task_list_potential_parents`, `task_delete`, `task_set_archived`,
`task_set_assignments`, `task_set_schedule`, `task_set_dependencies`,
`task_follow_up_list`, `task_follow_up_create`, `task_bulk_update`,
`task_archive_completed`, `inbox_shared_with_me`,
`inbox_delegate_list`, `inbox_delegate_set`, `project_list`, `project_get`,
`project_workspace_get`, `project_reference_list`, `project_reference_add`,
`project_reference_update`, `project_reference_remove`,
`project_reference_export`, `project_reference_import`, `project_create`,
`project_update`, `project_delete`, `project_plan`, `category_list`,
`category_create`, `category_delete`, `category_update`, `category_seed_defaults`,
`comment_update`, `comment_delete`, `report_get`, `work_delete`,
`work_type_create`, `work_type_update`, `work_type_archive`,
`work_log_sharing_get`, `work_log_sharing_update`, `group_work_logs`,
`group_work_log`, `group_work_report`, `work_classify`,
`note_update`, `note_link`, `note_unlink`, `note_publish`, `note_history`,
`note_revision_restore`, `note_trash`, `note_restore`, `note_asset_add`,
`note_asset_get`, `note_asset_remove`, `note_action_create`, `note_asset_update`,
`note_export` and `note_delete`.

`admin` contains `full` plus the four administrator-only tools: `board_list`,
`batch_execute`, `work_area_create` and `work_area_update`.

Inbox tools help finish an item: file it with `task_move` or `task_update` (a
different non-empty `project_id` or `category_id` clears its inbox state),
complete it with `task_complete` (it leaves the open inbox list while keeping
its inbox state, so reopening returns it), mark it reviewed with
`inbox_set_state`, or discard it with `inbox_discard` (`discarded: false`
restores it). `inbox_list` defaults to open items; `status: "all"` includes
completed inbox items, which stay findable in the personal task list. The REST
inbox list keeps its default of all items.

After installing a changed package, reconnect or restart each affected client
through its owning host, then make fresh authenticated HTTP discovery requests.
The endpoint's current discovery and a connector's cached schema are separate
states. Names, schemas, annotations and profile membership are declared in the
canonical `src/Mcp/catalog.json`; native discovery checks validate those
declarations against the PHP handlers. Reads return `{ok:true,data}`. Writes
return compact receipts by default; `response_mode: "full"` returns complete
data. Failures use `{ok:false,error}` and `isError: true`.

Work logging supports literal title/notes search, period, work type, capacity,
entry kind, recorded board/category filters and stable entry sorting. Reports
support the same selection and breakdown sorting. `work_log_sharing_get` and
`work_log_sharing_update` inspect or replace only the caller's sharing consent;
`group_work_logs`, `group_work_log` and `group_work_report` read consented logs
through the existing group-membership permissions. See
[API_REFERENCE.md](../API_REFERENCE.md) for allocation totals and privacy.

Use `note_capture` for a private capture with an opaque `capture_id`; retain that
identity and request until a persisted receipt is confirmed. `note_list` searches
visible notes. Those three note tools are in the default `core` profile; the
following note administration tools are in `full` and `admin`. `note_update`,
`note_link`, `note_unlink`, `note_publish`,
`note_revision_restore`, `note_trash`, `note_restore`, `note_action_create`,
`note_asset_update` and `note_delete` use `expected_version`, which is the
current optimistic note revision, not the note record ID. In `note_history`,
`version` selects a historical revision; it does not stand in for the current
revision guard required by restore. `note_history`, `note_get`, `note_asset_get`
and `note_export` are reads and do not have mutation or dry-run receipts.
`note_action_create` creates one task from explicit input and never copies the
note body implicitly; an optional description is converted from its declared
MCP format to HTML. `note_asset_add`, `note_asset_get`, `note_asset_remove` and
`note_asset_update` cover protected images. `note_export` returns the current
versioned JSON snapshot. `note_delete` permanently removes only an already
trashed note after explicit confirmation. See the [Notes contract](notes-api.md)
and [asset contract](note-assets-api.md). Linking never changes audience;
publication requires an explicit board and creates a new snapshot. Private task
working notes remain a separate feature.

Use `connection_check` and `board_list_writable` first. Work/time, checklists and private task notes are in `core`; the `full` profile adds board statuses, categories, recurrence, project references and planning, summaries, reports and knowledge-note administration. Native multi-step workflows execute serially within the HTTP request. Project plans validate and convert every task description before their first write, so invalid later content cannot leave a partly created project. The endpoint does not advertise progress subscriptions, sampling, elicitation, asynchronous tasks or a GET event stream.

## Protocol compatibility

The pinned official PHP SDK (`mcp/sdk` 0.9.0) supports MCP **2026-07-28** and handshake revisions **2025-11-25**, **2025-06-18**, **2025-03-26**, and **2024-11-05** on the same HTTP endpoint.

Modern requests need no initialization. They include `params._meta` with `io.modelcontextprotocol/protocolVersion` and `io.modelcontextprotocol/clientCapabilities`, plus matching `MCP-Protocol-Version` and `Mcp-Method` headers. Addressed operations also require `Mcp-Name` (tool name, prompt name or resource URI). Example discovery request:

```http
POST /wp-json/pandatask-mcp/v1/mcp
Content-Type: application/json
Accept: application/json, text/event-stream
MCP-Protocol-Version: 2026-07-28
Mcp-Method: server/discover
Authorization: Basic <configured by the client>
```

```json
{
  "jsonrpc": "2.0",
  "id": 1,
  "method": "server/discover",
  "params": {
    "_meta": {
      "io.modelcontextprotocol/protocolVersion": "2026-07-28",
      "io.modelcontextprotocol/clientCapabilities": {}
    }
  }
}
```

Older Streamable HTTP clients use `initialize`, preserve `Mcp-Session-Id`, and send `notifications/initialized`. Clients using 2025-06-18 or later also echo the negotiated `MCP-Protocol-Version`. Missing version headers remain tolerated for older clients. Legacy sessions expire after 30 minutes of inactivity; HTTP 404 means initialize again. DELETE terminates a legacy session. Sessions cannot cross users or Application Passwords. Revision compatibility does not introduce an obsolete HTTP+SSE endpoint.

## Privacy and retries

Every request authenticates independently. HTTP responses are `private, no-store`; modern cache hints are private with zero TTL. Present Origin headers must match the configured WordPress site origin, including scheme and port. Request bodies are limited to 8 MiB, REST results to 10 MiB, and task collection workflows to 2,000 items. A Note image is limited to 5 MiB before base64 encoding.

Legacy session storage contains handshake metadata only, never tool arguments, result queues or private-note bodies. Private-note changes use `expected_version` and cannot enter idempotency replay storage. Other tools forward only explicit supported idempotency keys to the existing REST middleware. Cached retries still pass current route permission checks and skip the mutation callback. Keep a stable key when retrying a create or project plan. Read back after an uncertain request before issuing a new unkeyed mutation.

## Development checks

```sh
composer install
npm run test:native-mcp
composer syntax
composer phpcs
composer phpstan
composer audit
```

Markdown conversion uses CommonMark with GFM support and the WordPress sanitization policy.

Update tool declarations in `src/Mcp/catalog.json` together with their PHP
handlers and input refinements. Update the independent profile fixture when
membership intentionally changes, then run the native catalog, contract and
discovery checks. Source checks do not update an installed plugin or a cached
client schema. After the accepted package is installed, reconnect affected
clients through their owning host and verify the installed endpoint with fresh
HTTP discovery.
