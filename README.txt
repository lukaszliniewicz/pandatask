=== Pandatask ===
Contributors: l.liniewicz
Tags: task management, project management, buddypress, kanban, todo, tasks, calendar, subtasks, recurring tasks, gantt, bug tracker
Requires at least: 6.6
Tested up to: 7.0
Stable tag: 1.10.0
Requires PHP: 8.2
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

A WordPress plugin that renders task management boards via shortcode, with optional BuddyPress integration. Includes list, Kanban, calendar, and dependency-aware Gantt views, subtasks, recurring tasks, and a bug tracker.

== Description ==

Pandatask adds a fully interactive task management interface to WordPress using the `[task_board]` shortcode. The front end is a React SPA with support for multiple boards, user assignments, categories, projects, comments with @mentions, and an audit log.

When BuddyPress is active, boards can be attached to BuddyPress groups (with per-group enable/disable) and user profiles, and notifications appear in the BuddyPress notification centre.

= Core features =

*   **Multiple boards** – Each shortcode instance with a unique `board_name` creates a separate board with its own tasks, categories, and projects.
*   **Light and dark appearance** – Choose System, Light, or Dark from the board header. Works with ordinary WordPress themes and shares appearance with other participating apps on the same site.
*   **Notes and knowledge capture** – Keep private or board-owned text, sources, protected images/screenshots and diagrams. Link projects or tasks without changing audience; publish a separate board snapshot when sharing. Includes history, recovery, keyboard capture and native HTTP MCP tools.
*   **Five view modes** – Compact list (with subtask tree and drag-and-drop reparenting), full list (with inline actions), Kanban (drag between columns), monthly calendar, and a dependency-aware Gantt with parent roll-ups and an unscheduled-work tray.
*   **Board and personal workspace tabs** – All Tasks, Projects, Overview, Archive, and Report on boards, with Inbox and Work Log added to personal workspaces.
*   **Task hierarchy** – Tasks can have same-board parent-child relationships (subtasks). Subtasks inherit the parent's project, including descendant cascades when the project changes; parent board moves are blocked until children are moved or detached.
*   **Task dependencies and lifecycle** – Tasks can list readable predecessors across boards, with global cycle checks and permission-safe redaction. Completion has an explicit work-accounting boundary, while reopen, post-completion work, and causal follow-up tasks remain distinct auditable operations.
*   **Recurring tasks** – Configurable weekly intervals, selected weekdays, fixed-date monthly schedules, or first/second/third/fourth/last weekday-of-month rules. A daily cron rolls over completed instances to the next occurrence.
*   **Deadline management** – Fixed dates or relative duration (days after start). Per-task deadline reminders with configurable lead time.
*   **User roles** – Assignees (responsible) and supervisors (oversight). Both receive notifications.
*   **Categories and work types** – Board categories support rename, removal, and suggested defaults; personal work types support custom labels, archiving, and restoration from the same management dialog.
*   **Custom task states** – Pending, In Progress, Blocked, Deferred, and Done defaults, with custom open states, labels, colors, and archiving. Kanban supports remembered column selection and a full-viewport mode.
*   **Quick task edits** – Click task-detail metadata to edit status, priority, dates, category, assignees, and supervisors according to your permissions.
*   **Project workspaces** – Each project has focused List, dependency Flow, and Timeline modes. Included/related references add cross-project context without copying or moving canonical tasks; personal workspaces include enabled group projects and a private-only filter.
*   **Shared Flow arrangements** – Group admins and other board managers can position task groups, choose header colors and a compact or expanded default, and save the view for everyone. Members can pan, zoom, search, inspect dependencies, and temporarily expand groups.
*   **Comments with @mentions** – Autocomplete user search, email and BuddyPress notifications for mentions.
*   **Attachments** – Upload via the WordPress media library or attach an external URL.
*   **Audit log** – Every field change is recorded. Multiple rapid changes are aggregated into a single history entry with a digest email.
*   **Google Calendar export** – One-click export of task deadlines to Google Calendar.
*   **Full view** – Expand the current board above the WordPress/theme shell without losing state; the protected legacy fullscreen URL remains available for bookmarks.
*   **Floating bug reporter** – A draggable button (configurable visibility: logged-in, logged-out, everyone, or off) that opens a bug submission form pre-filled with the current URL and system info.
*   **Bug tracker shortcode** – `[pandatask_bug_tracker board_name="..."]` renders a standalone bug list and submission form.
*   **Reports** – Logged-work reports with date ranges, group/project/category/type filters, sorting, trends and complete CSV export, alongside task-activity reports.
*   **Shared work logs** – Choose groups that may read your complete personal log. Their Member work logs view provides the same filters and reports with read-only access.
*   **REST API** – Full CRUD plus project workspace/reference export/import, explicit task move/preview, lifecycle, Inbox, work-accounting, batch, and report endpoints.
*   **Personal Inbox and quick capture** – Capture normal tasks before classifying them, delegate submit-only or triage access, and move items to writable boards without changing task identity. Editing an item to give it a project or category files it, completed items leave the open inbox list and stay findable in My tasks, and items can be marked reviewed, discarded or restored.
*   **Browser quick capture** – An optional Manifest V3 extension in the source repository captures the current page or selection into My Inbox or a writable board.
*   **Caching** – Transient-based with version invalidation per board and per user. All mutations clear relevant caches.

= BuddyPress integration =

*   **Group boards** – A "Tasks" tab (and optionally a separate "Bug Tracker" tab) can be enabled per group. Access is controlled by group membership.
*   **Profile boards** – A "My Tasks" tab on user profiles showing tasks across all boards the user is assigned to.
*   **Notifications** – BuddyPress in-app notifications for assignments, comments, @mentions, and approaching deadlines. Clicking a notification marks it read and deep-links to the task.

= Notifications =

*   **Email** – Assignment, comment, @mention, deadline approaching, deadline missed, and aggregated update notifications sent via `wp_mail` (HTML format).
*   **BuddyPress** – In-app notifications for the same events, managed via the `bp_notifications` API.

= Requirements =

*   WordPress 6.6 or higher (tested up to 7.0)
*   PHP 8.2 or higher
*   BuddyPress (optional – required for group boards, profile tab, and BP notifications)
*   Single-site installation; on a multisite network, activate Pandatask per site (each site keeps its own data, and account deletion and uninstall cover the current site only)

== Installation ==

1. Upload the `pandatask` folder to `/wp-content/plugins/`, or upload and activate the plugin ZIP via Plugins > Add New.
2. Activate the plugin through the Plugins menu.
3. Place the shortcode `[task_board board_name="your_unique_id"]` on any page or post.

Protected files (note images and task attachments) are stored outside the web root. Without configuration Pandatask uses a default directory beside WordPress. To choose your own private directory, add this line to `wp-config.php`:

`define( 'PANDATASK_PROTECTED_MEDIA_DIR', '/path/outside/wordpress' );`

The Settings page shows which directory is in use.

== Frequently Asked Questions ==

= How do I use the shortcode? =

Add `[task_board board_name="project_alpha"]` to any page or post. Replace `"project_alpha"` with a unique identifier for the board. Each board name must be unique.

= How do permissions work? =

Standard boards are accessible to logged-in users with `edit_posts`. BuddyPress group boards require group membership, and private user boards (`user_{ID}`) are accessible only to the owner. Participants may update ordinary task fields; only creators, supervisors, board managers, or administrators may change task roles, and board moves require board-manager authority. The batch endpoint is administrator-only.

= Can I have multiple boards? =

Yes. Each unique `board_name` in the shortcode creates a separate board with its own tasks, categories, and projects.

= How does dark mode work? =

Use Appearance in the board header to choose System, Light, or Dark. System follows your device. Your choice is shared across participating apps on the same origin and is remembered when browser storage and the site’s UI-preference consent allow it; otherwise it lasts for the current visit. With an ordinary WordPress theme, Pandatask themes its own boards, dialogs, full views, and floating reporter. With a theme or host that provides the shared appearance contract, it follows that appearance.

Custom task-state and category colors are preserved. Authored Mermaid diagrams retain a light backing for readability.

= Does it work with BuddyPress? =

Yes. When BuddyPress is active with the Groups component, the plugin adds configurable Tasks and Bug Tracker tabs to groups, a My Tasks tab to user profiles, and BuddyPress notifications.

= Does Pandatask work on WordPress multisite? =

Pandatask works on single sites and can be activated per site on a multisite network; network activation is refused. Each site keeps its own boards, tasks, notes, settings and data, and account deletion and uninstall cover the current site only.

= Is there a REST API? =

Yes. All operations are available via the `pandatask/v1` REST API, including a batch endpoint for executing multiple actions in one request. See `API_REFERENCE.md` for details.

== Screenshots ==

1. Compact list view showing task hierarchy and filters
2. Kanban board with drag-and-drop columns
3. Calendar view
4. Task detail modal with comments and history
5. Project sidebar filtering
6. BuddyPress group Tasks tab

== Changelog ==

= 1.10.0 =
* Notes are grouped by source. Everything you keep from one article, page or document is a single row that opens into your notes, with thoughts on the whole text first and the rest in the order you made them. You can still arrange notes by date, and the choice is remembered on the device.
* A remark on a passage shows the passage under it in the list.
* An opened note no longer repeats a passage under Sources when its own text holds it.
* You can add a note to a source from its group, combine the group into one note to share or write up, and move a note to another source or keep it on its own.
* Searching notes also finds them by the title of the source they are kept with.

= 1.9.15 =
* A note from a desktop capture no longer shows its own text again under Sources. Text selected in another application is still quoted there.

= 1.9.14 =
* Desktop captures can carry formatted text: bold, italic, links, lists and quotes written as Markdown arrive formatted in the note or the task. Whatever cannot be converted is kept as it was typed, and captures without formatting are stored as before.

= 1.9.13 =
* Searching notes works for text with letters beyond plain English, such as ż, é or ü. Until now such a search ended in an error.
* The clean-up of automatic note titles that came with 1.9.12 no longer stops at the first title with such a letter.
* Desktop captures can carry a title, ask for an Inbox task instead of a note, and name the computer they came from. Existing captures keep their receipts and stored notes unchanged.

= 1.9.12 =
* Inbox: an item leaves the open list when it is completed, discarded, or filed by giving it a project or a category. Completed items can still be found in My tasks, and an item that is reopened comes back to the inbox. Saving a task without changing its project or category does not file it.
* Notes without a title stay untitled. The list shows the start of the text instead, or the source or file name when there is no text. On upgrade, titles that were only a copy of the note's first words are cleared; the edit date and the version history stay as they are.
* The notes list shows a note's first image and how many it has. Images open in a viewer with previous and next, from the list or the note. Images over 1 MB show an icon in the list, so that a list never downloads large originals.
* A menu opened right after reopening a task no longer closes by itself.
* MCP: `inbox_list` returns open items by default; pass `status: "all"` for all of them. The new `inbox_discard` archives an inbox item or restores it, and `inbox_set_state` is now in the core profile, which has 38 tools (107 in `full`, 111 in `admin`). The REST inbox list is unchanged.

= 1.9.11 =
* Closing a dialog moves focus straight back to the control that opened it, or the nearest one left. On a slow device focus no longer rests on the page in between, where a screen reader would announce it.
* A dialog no longer takes focus back to its first field when focus was moved inside it before it finished opening.

= 1.9.10 =
* In public groups, the activity card says only that there is new activity in the group's tasks; private and hidden groups keep the task names. Existing cards in public groups are refreshed once.
* A new AI connections setting chooses whether new OAuth connections ask for read and write tasks or everything the account may do. New installations start with read and write; existing installations keep everything they were granted.
* MCP clients now see 36 tools by default in the core profile: everyday board, task, comment, checklist, private task note, time, work log, Inbox and note capture and read tools. The full member profile (106 tools) and administrator profile (110 tools) remain available: set PANDATASK_MCP_TOOL_PROFILE to full or admin in wp-config.php, then reconnect the client.
* Members who leave, are removed from or are banned from a group lose access to that group's tasks. Their history and authorship stay, and group admins are told about open tasks still assigned to them.
* Pandatask is single-site: network activation is refused with a message to activate it per site. Each site keeps its own data, and account deletion and uninstall cover the current site only.

= 1.9.9 =
* Pandatask themes its boards and dialogs with its own colours on any theme. The board header offers System, Light and Dark.
* The interface can be translated: every visible string in the board goes through WordPress translations, and the plugin ships a translation template.
* In wp-admin, Pandatask has a single menu item that opens its settings page. The AI assistant page and its REST endpoint are removed, old links to the assistant go to the settings page, and the settings page has clearer labels and works on narrow screens.
* Anonymous bug reports from the public reporter are accepted again; since 1.9.0 every one was refused. The reporter now answers "Thank you, your report was received." instead of returning the task.
* Notes and task checklists work on sites served over plain HTTP, where the browser offers no randomUUID.
* Task attachments are never stored inside the web root: Pandatask refuses to write there and says how to set PANDATASK_PROTECTED_MEDIA_DIR.
* Uninstalling with data removal deletes only the folders Pandatask created, and clears every scheduled event it added.
* Exported CSV cells cannot start a spreadsheet formula, including cells that begin with a tab or a carriage return.
* MCP results mark text written by members as data for AI clients, never instructions.
* The plugin package carries the full licence texts of its bundled libraries.

= 1.9.8 =
* Comments work again: in 1.9.7, opening a task's comments or posting one answered an error on sites where no other plugin loaded the formatting library.

= 1.9.7 =
* Completing a task says what is still open: its open subtasks and unchecked checklist items, each a link, with "Complete anyway" beside Cancel. The dialog is titled "Complete task" with the task's name below, logged time reads "1 min" or "2 hours", and completing asks for your actual time or "Not tracked".
* In the task details, a subtask can be added in place, naming its parent. A done task offers Follow up and Reopen under its status and says why it takes no new subtasks; its checklist stays editable. Relationships list the tasks waiting on this one and its follow-ups.
* Comments show basic formatting (bold, italics, code, links and lists), and a new comment scrolls into view.
* The time card offers Edit and Delete on your own entries while the task's time is not resolved, and names each activity type. An entry's exact seconds are kept until you change its duration.
* A working-note draft stays on screen, read-only, if your access changes while you write, and "Load latest saved note" asks first.
* When a member's account is deleted, their part of shared tasks shows as "Former member". Their personal tasks, private working notes, assignments and Inbox delegations go; comments and work records stay, and a task someone else created on their board moves to its creator.

= 1.9.6 =
* Security: a signed-in member could read and comment on tasks they cannot open, and members who can edit posts could reach group and personal boards by writing a board's name differently; both are refused now. Work records refuse anyone who is not signed in, project creation no longer follows public bug reporting, and only a file's uploader or someone who can delete it from the Media Library can remove its public copy.
* The bundled DOMPurify is 3.5.1 again (1.9.1 to 1.9.5 shipped 3.4.17).

= 1.9.5 =
* Kanban cards move by a drag handle, and the board says how many of its columns and tasks are showing. A project link opens that project's workspace, and a task added to a project from elsewhere is a linked task.
* Your personal board has an Inbox you can triage and clear, and the Work log has its own tabs and filters. When a group has shared work logs switched off, members are told so and group administrators get a link to the setting.
* Notes can be moved to the trash and restored; export sits under More.
* The calendar has a month overview, and a task with dates can be downloaded as a calendar file (.ics); a repeating task exports as a series only while the series is running.
* The Gantt view has a report, and task history loads in pages.
* The task form separates fixed dates from dynamic scheduling after waiting-on tasks; a picker that fails to load says so and offers Try again. Repetition is only unavailable with dynamic scheduling.
* Focus mode is available on every board, and old full-screen links open the board in Focus mode on its own page. Lists, Gantt and dialogs leave room at the end for a floating launcher.
* Undo works with non-Latin keyboard layouts, Escape in an editor closes its dialog, and notices wrap instead of being cut off.
* Group work logs follow the same filters as a member's log, and a host can send the work-log settings link to its own group settings.
* Relabelled GPL-3.0-or-later because the package ships the Apache-2.0 mcp/sdk, which GPLv2 cannot carry.

= 1.9.4 =
* Every view and the task details share one actions menu with the same items in the same order; the task title opens the task. Priorities have names (Low, Normal, High, Urgent), and a stored number stays as it is unless the level is changed. Overdue tasks say so in words, the status dot shows its word on hover and focus, and Kanban cards name their board only when the cards come from more than one.
* Filters are visible: each active filter is a chip you can remove, Reset restores the defaults, and the filter button shows how many are on. Subtasks that match a filter appear under their parent, which is shown muted for context. A selected project no longer follows you onto tabs that do not use it.
* Board settings has Categories and Statuses tabs. Managers can reorder statuses and delete a custom status no task uses; members see both lists read-only. Done is always last, so on a board with custom statuses its Kanban column moves after them. Work types live in your personal Work log.
* In wp-admin, Pandatask has one menu with Settings first and AI assistant second, the work-area table has proper columns, and boards are named by their group or as "Name's tasks" instead of by their internal identifier.
* Closing an Edit dialog you have not changed no longer asks "Discard your changes?". The task menu offers only what you may do (an assignee can edit but not delete), and the working note is no longer requested by members who cannot read it.
* Database schema 1.0.33: task statuses gain a stored order.

= 1.9.3 =
* Dialogs share one system: three sizes, a full-height sheet on phones, focus on the first field (on Cancel in anything that removes or stops something), and a form with unsaved changes asks before it closes. Field labels, required markers and footers follow one layout.
* Status colours read well in light and dark, and the wording follows one style: sentence case, British English, one verb per action and no internal codes on screen.
* Archiving, status changes, board moves and checklist deletions offer Undo in a toast, also inside a dialog and in Focus mode. Ctrl+Z (Cmd+Z on a Mac) runs the newest Undo when focus is not in a text field. After a board move, Undo is offered only when the move changed nothing else.
* Focus stays where you were working: after a change it moves to the next row, Escape closes one layer at a time, skip links lead to each part of the board, and the board's tabs follow the arrow keys.
* Views and dialogs load when first needed, so a board starts with less to download. If a part fails to load after an update, only that part asks for a reload.
* No database schema change.

= 1.9.2 =
* On a phone, the expanded task row's action buttons wrap instead of making the page wider than the screen.
* No database schema change.

= 1.9.1 =
* Tasks that wait on others show an amber "Waiting" chip and provisional dates, in the board, the task and the task picker.
* Moving a task to another board opens a rebuilt dialog: search the destinations, read what the move will change in plain words, and see why a button is disabled. Reopening the dialog always starts afresh, and the list of boards never hides the buttons.
* One set of words across the app, for example "Only me", "No project" and "Waiting on".
* The task title keeps its width on narrow boards, with its actions underneath.
* Withdrawing a public copy refuses visitors who are not signed in before any lookup, and the focus-mode page names a board only to people who may open it.
* No database schema change.

= 1.9.0 =
* A compact board header: two rows on a phone, an icon menu for appearance, a segmented view switch and one Add menu. Inside a host page the board runs edge to edge without its own border.
* One set of interface components for buttons, fields, menus, popovers, toasts with Undo, confirmation dialogs, tabs and pickers, with 44 px touch targets on phones. Layouts follow the space the board is given rather than the window.
* Saving a task that someone else changed meanwhile shows what changed instead of overwriting it.
* Dates, times and durations use one format (12 Dec 2026, 1 h 5 min) in the site's time zone, and calendars start the week on the site's first day.
* Large boards load page by page, and reports count every matching task even when a list shows the first 500.
* Dependencies show provisional dates and say "Waiting on"; moving a task offers ordered, searchable destinations.
* Follow-ups and new categories need the matching permission. Over MCP, creating a board that is neither a group nor a personal board needs `allow_custom_board`.
* Removing the plugin can delete its data (off unless chosen in settings); orphaned files are collected daily; a public copy of an attachment can be withdrawn.
* Notification, accessibility and styling fixes throughout; no theme-specific styling is required. No database schema change.

= 1.8.1 =
* Security and dependency update: DOMPurify 3.5.1 (also used by Mermaid diagrams), league/commonmark 2.10.12 and the MCP SDK 0.9.0, which closes the OAuth middleware memory-exhaustion advisory and checks the site's origins against DNS rebinding. Markdown follows GitHub-flavoured Markdown slightly more closely at the edges. No database change.

= 1.8.0 =
* Add optional, site-wide work-purpose classification with configurable display labels, top-level areas and subareas, independently of task categories and activity types.
* Classify taskless entries and reconciled residual time without changing completed tasks or recorded durations; include purpose filters, reports, shared-log summaries and CSV export.
* Expose administrator taxonomy tools and entry classification through REST and native MCP; existing installations keep the feature disabled until enabled in settings.

= 1.7.7 =
* Request all eligible Pandatask OAuth permissions during initial connection. MCP Connect filters consent by the current account; explicit narrow requests and native access checks remain enforced.

= 1.7.6 =
* Update compatible DOMPurify and follow-redirects dependencies, and load Mermaid as a module so diagrams use the patched sanitizer. Capture quotation and source behavior are unchanged.

= 1.7.5 =
* Desktop Capture keeps the original source excerpt separate from an edited Note, and accepts explicitly unverified Linux primary-selection context.

= 1.7.4 =
* Add optional OAuth through WordPress MCP Connect with current task, board, and group permissions.
* Preserve native Application Password access and per-operation consent.

= 1.7.3 =
* Keep complete task metadata in lists and load full descriptions and checklist items on demand.
* Load the full task before editing or preparing a Google Calendar export, with loading and retry states.
* Align native MCP list field choices with the REST collection contract, including has_description.

= 1.7.2 =
* Follow task collection pages beyond 500 items, preserving hierarchy and complete view inputs.
* Reject incomplete page sequences and retain request cancellation and the 50-row display window.

= 1.7.1 =
* Reduce task list transfer and initial rendering; load status choices on demand.
* Filter personal-calendar task deadlines in SQL before hydration.

= 1.7.0 =
* Add private, resumable desktop capture ingestion and original WAV audio assets.
* Keep desktop app/document context private by default when publishing Notes.
* Add independent Pandatask Capture source, recovery sets and Linux packaging.
* Database schema 1.0.31; rollback after audio ingestion requires an audio-capable plugin.

= 1.6.0 =
* Improve Notes query performance, error handling, partial-save recovery and mobile presentation.
* Add full history/conflict metadata, category filtering, image previews and editable alternative text.
* Create linked tasks with durable replay, export current Notes and permanently delete confirmed Trash.
* Add privacy handling and safe image collection; update native MCP, Quick Capture and documentation.


= 1.5.1 =
* Filter personal and shared work logs and reports by recorded project, alone or together with a board and category. Totals count only matching allocations, including historical project snapshots.
* Add project selection to native MCP read tools and complete CSV export; board selection narrows the project choices.

= 1.5.0 =
* Add period-based logged-work reports with filters, sorting, charts, breakdowns and complete CSV exports.
* Reuse one personal/shared explorer and count matching allocation slices correctly when filtering by group or category.
* Add native HTTP MCP tools for own sharing preferences, shared-log discovery, shared entries and shared reports; extend work-list/report filters.
* Aggregate work reports in SQL and batch page allocations, with permission, privacy, pagination and real-database regressions.

= 1.4.2 =
* Make MCP Note capture and updates compatible with clients that simplify JSON Schema composition, retaining server-side validation.
* Refine the separately distributed Quick Capture addon with a single Note field, clear selected-text/source handling, keyboard metadata commands and reliable popup scrolling.

= 1.4.1 =
* Show the titles of readable task references in Notes.
* Show the change and agent/import origin labels in Note revision history.

= 1.4.0 =
* Add first-class private/board Notes, sources, protected assets, relationships, revisions, trash/restore and explicit board publication.
* Add Notes capture, search, project Materials, task-linked sources and keyboard commands.
* Add 14 core native HTTP MCP Note tools and retire the Node/stdio adapter.
* Add Task/Note browser capture with images/screenshots and unfinished Notes that have no expiry.

= 1.3.3 =

* Require PHP 8.2 or later.
* Correct project checklist summaries, restricted workspace metadata, and empty task-query scopes.
* Preserve zero-valued estimates and titles, and strengthen protected attachment storage checks.
* Simplify task, project, work-log and dependency internals while retaining existing behavior.

= 1.3.2 =

* Update Markdown and rich-content security dependencies.
* Preserve follow-up drafts during background task refreshes and improve Flow fullscreen focus.
* Improve missing-group handling in BuddyPress integration.

= 1.3.1 =

* Keep compact task lists flush and symmetrical when a host theme adds article-list spacing.

= 1.3.0 =

* Add System, Light, and Dark appearance with shared site preferences and standalone product styling.
* Theme board views, project Flow, dialogs, full-screen views, mobile navigation, rich-content controls, and the floating reporter.
* Preserve open dialogs and unsaved drafts during appearance changes.
* Fix floating-reporter dependency/context loading and defer rich-editor initialization until its lazy dialog mounts.

= 1.2.0 =
* Organize projects into nested hierarchies with expandable navigation, breadcrumbs, and parent selection.
* Create subprojects, move branches, or return a project to the top level without changing its tasks or permissions.
* Prevent cyclic and cross-board hierarchies, and require moving subprojects before deleting a parent.
* Expose nesting through REST and both MCP adapters, with safe compatibility checks for older sites.

= 1.1.0 =
* Add plugin-native MCP with the official PHP SDK, current 2026-07-28 protocol and legacy client compatibility.
* Preserve all tool profiles, work/time, private notes, checklists, summaries and project planning through internal REST dispatch.
* Require PHP 8.1 and WordPress 5.7; package locked production PHP dependencies.
* Validate every project-plan description before creating records in both native and Node MCP adapters.
* Fix idempotent retries so cached mutations skip execution while rechecking current permissions.

= 1.0.47 =
* Show dependency blocking independently of the chosen task status, with current blocker details and filters across task views.
* Refresh dependency state after prerequisites change while keeping restricted task details private.
* Refine rich-text editor icons, menu alignment, keyboard access, and narrow-screen positioning.
* Unify the task time summary typography and simplify editor focus styling.

= 1.0.46 =
* Improve status badge contrast and align the label, colour indicator, and dropdown chevron consistently in task lists and details.

= 1.0.45 =
* Update compatible frontend, editor, build, MCP, and PHP tooling dependencies.
* Retain React 18 and the current WordPress integration; document the proposed Svelte, TypeScript, and Vite migration.

= 1.0.44 =
* Add editable board statuses, including blocked and deferred, and configurable Kanban columns with full-viewport mode.
* Manage task categories and personal work types, including suggested category defaults.
* Edit status, priority, dates, categories, and people directly in task details; fix clipped task menus and checklist alignment.
* Expose status and category management through MCP, and preserve archive state when creating tasks through REST or MCP.

= 1.0.43 =
* Improve task/board spacing, mobile titles and checklists, dialog navigation, heading hierarchy, primary actions, and Monday-start calendars.
* Keep full time accounting available without repeating all totals in the first expanded view.

= 1.0.42 =
* Simplify task details with a compact time summary and expandable accounting, recurrence, and discussion.
* Add creator-owned private notes with optional read-only sharing to current assignees and supervisors, dedicated REST/MCP tools, and revision protection.
* Integrate checklist and private-note routes with the Network access-policy inventory.

= 1.0.41 =
* Added shared project Flow arrangements with drag and keyboard movement, header colors, compact groups, Undo/Redo, and explicit Auto-arrange.
* Added canvas pan, zoom, search by task name or number, dependency inspection, and fullscreen browsing.
* Added permission-checked, revisioned layout persistence with session draft recovery and conflict protection. Layout changes preserve task hierarchy and dependencies.

= 1.0.40 =
* Add optional task checklists with conflict protection and progress counts.
* Preserve recurring occurrences as separate tasks with series defaults, occurrence history, explicit edit scopes, and safe skip/stop actions.

= 1.0.39 =

* Convert Markdown pasted directly into task descriptions, preserve editable Mermaid diagrams, and align UI/MCP description validation.

= 1.0.38 =

* Keep compact child tasks and relation controls visually muted inside the full-screen Flow portal.

= 1.0.37 =

* Content-hash lazy-loaded stylesheets so browsers and CDNs cannot combine new project views with stale component CSS.

= 1.0.36 =

* Isolate full-screen Flow in a dedicated fixed portal shell so host layout and theme rules cannot displace or restyle the canvas.

= 1.0.35 =

* Preserve Pandatask's scoped control and list styling when the Flow canvas is portaled above a host theme in full-screen mode.

= 1.0.34 =

* Group Flow descendants into compact workstream cards while preserving task-level dependency connections at every hierarchy depth.
* Add background drag-panning, relation highlighting, and zoom-plus-pan reset controls to the project canvas.
* Make full-screen Flow host-shell independent and polish the project view switcher and List heading.

= 1.0.33 =

* Replace the cramped all-project stack with dedicated project workspaces offering focused List, dependency Flow, and Timeline modes.
* Add permission-safe cross-project included/related references and cross-board dependencies without duplicating canonical tasks.
* Expose project workspace/reference CRUD and versioned export/import through REST and the core MCP profile, with restricted-source redaction.

= 1.0.32 =

* Include safe, concise task-description context in assignment and supervision email/BuddyPress notifications.
* Preserve weekly and monthly recurrence intervals, support ordinal weekday-of-month schedules, and reject malformed recurrence combinations with actionable errors.
* Persist estimated effort during task creation and round-trip recurrence fields through REST, MCP, and the task form.

= 1.0.31 =

* Preserve task occurrence identity and per-assignee time accounting when completed tasks are reopened.
* Expose canonical board links for tasks and projects through REST and MCP, and keep project/task deep links in browser navigation state.
* Tighten sparse-field validation and cover minimal idempotent replays, real conflict envelopes, and fresh MCP tool discovery.

= 1.0.30 =

* Add allowlisted sparse-field selection and arbitrary assignee filtering to board and cross-board task collections.
* Default MCP mutations to compact, action-critical receipts while retaining full-response opt-in, detailed dry-runs, and detailed failure diagnostics.

= 1.0.29 =

* Harden delegated Inbox capture so the owner retains task ownership while the submitting delegate remains the auditable actor, and enforce object-level Media Library authorization across every mutation path.
* Make completion accounting idempotent under repeated and concurrent requests, initialize completed-task time states for every assignee, and prevent MCP status mutations from bypassing explicit completion.
* Add reliable Inbox and shared Work Log pagination, refresh both old and new task-work caches after allocation edits, and use local dates for new work entries.
* Polish Kanban nesting, lazy completion loading, Mermaid size validation, and recurring-template workload summaries.

= 1.0.28 =

* Add a first-class personal Inbox for frictionless quick capture, with separate triage state, contributor/triager delegation, capture provenance, and atomic movement into writable boards.
* Add a thin Manifest V3 browser extension for capturing the current page, selected text, and source URL into My Inbox or directly into a writable board.
* Add explicit move preview/reset semantics that preserve task identity, history, comments, attachments, work records, and follow-up lineage while validating destination-scoped metadata and permissions.
* Add explicit Reopen, causal follow-up tasks, and post-completion follow-up work so later work does not rewrite historical completion facts or resolved occurrence time.
* Allow task completion/time resolution to classify residual time or itemise previously unlogged work by activity and capacity while preserving exact reconciliation invariants.
* Fix MCP/REST `status=all` semantics, protect Inbox/provenance/lineage metadata behind dedicated APIs, and refresh only open occurrence snapshots when active tasks move or are reclassified.
* Keep the initial frontend lean by lazy-loading Inbox, completion, and completed-task lifecycle UI; main JS remains within the existing 73 KiB gzip budget.

= 1.0.27 =

* Add a compact rich-text task-description editor with headings, lists, links, quotes, inline code, language-aware code blocks, tables, and one-way Markdown import.
* Add editable Mermaid diagrams using the shared canonical markup and strict, lazy client-side rendering with defensive SVG sanitization.
* Preserve canonical block HTML without wpautop corruption, improve plain-text notification excerpts, and add MCP `description_format` support for HTML, Markdown, and plain-text task inputs.

= 1.0.26 =

* Add complete MCP work-entry management with fetch, edit, delete, task attachment, detachment, reassignment, and custom work-type tools.
* Add a one-call visible-task listing across readable boards with permission-aware REST pagination and explicit truncation feedback.
* Preserve historical recurring-task occurrence snapshots and creator provenance during work-entry edits, and reject allocation/duration inconsistencies.

= 1.0.24 =

* Add explicit, member-controlled sharing of complete personal Work Logs with selected BuddyPress groups, protected by group-level enablement and live membership checks.
* Add a read-only group Work Logs view with member summaries, full entry history, and privacy-safe shared data projections.
* Consolidate date presets and export actions into compact menus, and make CSV exports include every entry in the selected period with spreadsheet-injection protection.
* Seed Development as a built-in work type and preserve the improved Other task time presentation for reconciliation entries.

= 1.0.23 =

* Make Work Log a default-on module with server-enforced disablement, task completion fallback, and consistent desktop and compact navigation.
* Add a task-or-work quick action and shared work-entry modal, including board defaults, task refinement, editable entries, and responsive feedback states.
* Add user-managed work types with stable keys, rename, archive, and restore while keeping task categories distinct.
* Redesign the dedicated Work Log and report summary with paginated history, readable labels, actionable unresolved completions, and clearer allocation breakdowns.
* Present generated reconciliation residuals as task-linked "Other task time", exclude them from work-type and capacity classifications, and correct last-month report boundaries.

= 1.0.22 =

* Add incremental task-time logging for active tasks through MCP while preserving final cumulative reconciliation on completion.
* Make the personal Work Log reachable from desktop, compact navigation, and direct tab URLs.
* Add task-or-board work allocation and editable factual work entries, including MCP board allocation support.
* Integrate personal work totals into Reports and distinguish task-linked, board-only, unallocated, residual, unresolved, and dimensional breakdowns without double-counting.
* Clarify task time controls for active versus completed tasks.
* Keep incremental task-time logging in the core MCP profile with regression coverage.

= 1.0.21 =

* Add a generic work-suggestion provider boundary with quiet confirm, adjust, and dismiss review in the personal Work Log.
* Keep suggestions outside accounting until confirmation, persist idempotent provider decisions, and protect source provenance behind a trusted import path.
* Allow work allocations to target a board without inventing a task, enabling optional integrations such as host-site group meetings.

= 1.0.20 =

* Add first-class Work Log entries with split task allocations, activity/capacity classification, private notes, and personal cross-board reporting.
* Add durable task work occurrences and cumulative time resolution so recurring, skipped, reopened, and deleted tasks preserve distinct work history without double-counting residual time.
* Centralize human task completion through time-aware REST, React, and MCP boundaries; add effort estimates, audit persistence, access policy, schema 1.0.16 migration/backfill, and Work Log UI.
* Repair personal report scope, recurring MCP semantics, creator persistence, schema/smoke drift, PHPStan stubs, accessibility findings, and production backup coverage for Work Log tables.

= 1.0.19 =

* Group Compact and List tasks by project by default, with an accessible flat/grouped toggle and project-name sorting; preserve source-board headings in personal workspaces.
* Refine navigation, buttons, calendar contrast and mobile dates, project-selection reset behavior, report controls and collapsible report sections.
* Move task context into the detail-modal heading and add a keyboard-accessible full-viewport Gantt mode.

= 1.0.18 =

* Enforce task hierarchy, dependency, board-reference, assignment, schedule, attachment, and recurrence invariants in the application layer for REST, batch, cron, and integration callers.
* Replace aggregate-heavy task reads with bounded bulk hydration, deterministic ordering, exact look-ahead pagination, and cache-safe per-viewer decoration.
* Add schema 1.0.14 with verified hot-path indexes, transactional legacy-data repair, durable task-change buffers, catch-up-safe deadline reminders, and recovery jobs.
* Make protected attachment replacement rollback-safe, preserve monthly recurrence anchors, respect future successor dates, and report scheduled-workflow outcomes.
* Upgrade PHPStan to 2.2.7 at enforced level 4, expand domain/integrity/mutation coverage, and add a restricted pre-migration production database backup.

= 1.0.17 =

* Collapse project subtasks into accessible, expandable parent rows while preserving orphaned and cyclic data safely.
* Repair the Overview timeline crash and add regression coverage for populated timeline rows.
* Hide completed dependency candidates by default and add one-click selection of dated project or board tasks.
* Normalize project-row spacing, task status pills and circles, filter menus, task-form tabs, and the responsive project sidebar across standalone and embedded mounts.

= 1.0.16 =

* Clear the static React accessibility backlog with native dialog, label/control, button, keyboard, stable-key, and combobox semantics, backed by a zero-finding CI gate.
* Split the board shell/controller/dialog layer, Gantt model/renderers, task details, and task form into focused modules with behavior and architecture contract tests.
* Remove avoidable render allocations, lookup scans, prop-sync effects, stale hook dependencies, and ambiguous WordPress media subscriptions.
* Upgrade WordPress Scripts 34, bestzip 3, and the TypeScript 7 native compiler while retaining TypeScript 6 for ESLint's compiler API; keep React 18 aligned with WordPress.

= 1.0.15 =

* Make embedded boards container-responsive so group pages use an overlay project navigator when their real content slot is narrow, while standalone and profile mounts retain the wide layout.
* Add URL-backed tab, view, and task-detail navigation with browser back/forward support; make the public mount API idempotent and preserve other host namespace integrations.
* Centralize React Query keys and retry policy, propagate cancellation, add typed TypeScript API/query boundaries, recover lazy-load failures, and decompose the board workspace and modal layer.
* Bound Gantt rendering and recurring-task catch-up, cap list and protected-file workloads, lazy-load dimensioned avatars, and enforce production bundle budgets.
* Harden task role changes, cross-board moves, comment access, signed downloads, anonymous bug reports, directory search, AI reference data, and MCP credential handling/defaults.
* Pin CI actions, refresh safe package versions, validate release assets and PHP before deployment, and keep the dev rollback until WordPress verification succeeds.

= 1.0.14 =

* Add a dependency-aware Gantt view with explicit predecessor arrows, parent/subtask roll-ups, conflict warnings, three zoom levels, completed-context handling, and an unscheduled-work tray.
* Keep subtasks and dependencies semantically separate: sibling order never creates an implicit dependency, and derived parent dates never overwrite authoritative task dates.
* Open the project sidebar by default on desktop and group personal-workspace projects into Private and per-group sections.
* Improve compact-list grouping and drag affordances, add subtle tab separators, and give sidebar counters safe edge spacing.
* Redesign project cards around active compact task rows, hide completed tasks from summaries, and move project deadlines into subdued header metadata.

= 1.0.13 =

* Replace interface Dashicons with Lucide SVG icons and accessible controls.
* Isolate shortcode styling from host themes and add a state-preserving full-viewport board above host UI.
* Enforce same-board parent-project inheritance, cascade project changes to descendants, reject unsafe parent board moves, and repair legacy mismatch/orphan links on upgrade.
* Include enabled group projects in personal workspaces with source labels, permission-aware controls, and a private-only filter.
* Keep project summaries cache-correct and harden the legacy fullscreen route against unauthorized access, caching, and indexing.

= 1.0.12 =

* Add REST metadata, task pagination, and 24-hour per-user idempotency for authenticated mutations.
* Make MCP summaries site-timezone aware, exclude recurring templates from actionable totals, and prevent duplicate private-board briefing counts.
* Add project-plan dependency preflight, retry/resume keys, rollback on unkeyed failures, progress notifications, bounded concurrency, and response-size limits.
* Add stable MCP output envelopes and schemas, typed administrator batches, richer tool guidance, and core/full/admin tool profiles.

= 1.0.11 =

* Harden REST authorization, public bug submission, content sanitization, and attachment handling.
* Make task, project, and category mutations transactional and preserve omitted assignment fields on partial updates.
* Remove task-list N+1 queries, add targeted cache invalidation and database indexes, and make report date filters index-friendly.
* Improve React Query cache behavior, task hierarchy handling, accessibility, responsive listeners, date parsing, and modal focus management.
* Split the frontend bundle into lazy-loaded chunks and remove unused dependencies and editor assets.
* Add policy regression tests, JavaScript and Sass linting, WordPress security checks, PHPStan analysis, and continuous integration.
