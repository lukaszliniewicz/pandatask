# Nested projects

Projects form a tree within a board using nullable `parent_project_id`. Existing projects remain top-level. This relationship is separate from `parent_task_id` and project task references.

- A project can contain any number of subprojects, at multiple levels. Create with a parent, change the parent to move a branch, or set it to `null` to make it top-level. Omitting the field during an update preserves it.
- Each project retains its own tasks, assignments, supervisors, deadline, references, and saved flow layout. Nesting does not inherit permissions or move tasks. Board permissions remain authoritative, and a parent must belong to the same board.
- Workspace views, task filters, and counts remain scoped to direct project membership; historical work allocations are not rewritten. Subprojects have their own workspaces. The index, sidebar, breadcrumbs, and project selector expose the hierarchy and distinguish repeated names by path.
- A project with children cannot be deleted (409 `project_has_children`). Move its children or delete them individually first. Leaf deletion retains existing behavior: its tasks become unassigned, and its project assignments, references, and flow layout are removed.
- Invalid parent values, absent parents, cross-board links, self-parenting, and cycles are rejected. A database-scoped named lock serializes project mutations before transactions and mutable hierarchy reads; it prevents concurrent opposing moves and parent-delete/child-create races. Lock contention fails without a partial write.
- REST and native HTTP MCP share the same mutation path. The MCP field is a positive integer or `null`; REST also accepts positive digit strings. No new tools or profile membership changes are required. MCP executes the installed backend through the same validation path; dry runs preview the operation without a mutation.

The adjacency representation keeps existing IDs, foreign associations, APIs, and direct-project queries stable. Descendant rollups are a separate future feature: silently broadening existing workspaces would mix task references, saved canvas layouts, and report scopes.

Verification covers hierarchy validation, persistence and migration, deletion safety, second-connection lock contention, MCP schema/forwarding, and the rendered create/move/navigation workflow. A source checkout and its disposable acceptance environment do not constitute a production deployment.

## Acceptance commands

- `npm test`, `npm run typecheck`, `npm run lint`, `npm run check:a11y`
- `composer phpstan`, `composer phpcs`
- `npm run build`, `npm run check:build-size`, `npm run audit:production`
- `npm run test:project-hierarchy-integration` (creates and removes disposable WordPress/MySQL Docker resources)
- `npm run test:native-mcp`
- `node scripts/serve-project-hierarchy-fixture.mjs` serves production UI components with a synthetic in-memory API for browser inspection; it does not replace the real database integration test.

## Release 1.2.0

The following describes the historical 1.2.0 release (database schema 1.0.27); its Node MCP adapter was version 1.6.0. Current MCP clients use the [HTTP endpoint](native-mcp.md). Build and validate once, then create the plugin package with `npm run zip` and deploy that archive through your own hosting process. Keep the archive and deployment logs outside the checkout, and retain database and plugin backups on the host and an off-host copy through release observation.

The bundled server smoke check requires schema 1.0.27 and its nullable, indexed parent column. Also compare the complete deployed file manifest to the retained artifact and inspect fresh native HTTP MCP discovery. Reconnect affected clients through their owning host after a tool-surface change.
