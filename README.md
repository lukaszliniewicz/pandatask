# Pandatask

Pandatask is a WordPress plugin that adds task management boards to your
site. Add the `[task_board]` shortcode to any page or post and your members
get boards with tasks, subtasks, checklists, comments, projects, notes,
deadlines, recurring tasks, dependencies between tasks, time logging and
reports. It also includes a bug tracker, a browser extension and desktop
capture client for quick capture, and a native MCP endpoint so AI
assistants and other clients can work with the same tasks over the site's
REST API.

**Version:** 1.9.14
**Licence:** GPL-3.0-or-later (see [LICENSE](LICENSE); third-party
components are listed in [THIRD-PARTY-NOTICES.md](THIRD-PARTY-NOTICES.md))
**Requirements:** WordPress 6.6 or later, PHP 8.2 or later (see
`composer.json`)
**Optional:** BuddyPress, for group boards, profile tabs and in-app
notifications (see below)

## Installation

1. Upload the plugin ZIP from Plugins > Add New, or unpack the `pandatask`
   folder into `/wp-content/plugins/`.
2. Activate Pandatask in the Plugins menu. Activation creates its
   database tables (`wp_pandat69_` prefix) and schedules its background
   jobs. No pages are created for you.
3. Add `[task_board board_name="your_unique_id"]` to a page or post.
   Each `board_name` is a separate board; replace it with a unique
   identifier of lowercase letters, numbers and underscores.

Pandatask is single-site: network activation is refused. On a WordPress
multisite network, activate it per site instead. Each site keeps its own
boards, tasks, notes, settings and data, and account deletion and uninstall
cover the current site only.

## Boards

| Board type | Identifier | Who can use it |
|---|---|---|
| Standard | any string, such as `project_alpha` | logged-in users with `edit_posts` |
| BuddyPress group | `group_{ID}` | group members (needs BuddyPress) |
| Private user | `user_{ID}` | the board owner only |

Optional shortcode attributes for group boards are `group_id` and
`page_name`. A second shortcode,
`[pandatask_bug_tracker board_name="..." default_assignee_id="..."]`,
renders a standalone bug list and submission form for one board.

Boards have five views (compact list, list, Kanban, calendar and a
dependency-aware Gantt), board tabs for all tasks, projects, overview,
archive and report, and personal tabs for the inbox and work log.
Tasks support subtasks, one checklist each, categories, custom statuses,
assignees and supervisors, fixed or relative deadlines with reminders,
recurrence, predecessors that block a start until they are done, and file
or link attachments. Every change is recorded in the task history.

## Notes and quick capture

Notes keep the material behind your work: text, source links and passages,
protected images and Mermaid diagrams. General capture defaults to
owner-private; linking a note to a project or task preserves its audience,
and publishing creates a separate board snapshot. See
[the notes API](docs/notes-api.md) and
[the protected asset API](docs/note-assets-api.md).

The [browser extension](browser-extension/README.md) captures the current
page, a selection, a screenshot or a note into your inbox or a writable
board without leaving the page. The
[desktop capture client](desktop/README.md) does the same from a floating
widget on your desktop. Both talk to the `pandatask/v1` REST API of the
site you connect them to.

## BuddyPress (optional)

Pandatask works without BuddyPress, using shortcode boards and private
`user_{ID}` boards. BuddyPress is required for group boards, the group
Tasks, Bug Tracker and Work Logs tabs, the profile "My Tasks" tab, and
in-app notifications. Without it, email notifications still work and a
`group_{ID}` board simply has nobody who can open it. Every BuddyPress
call is guarded, so activation on a site without BuddyPress is clean.

## MCP and REST

The plugin exposes a native MCP endpoint at
`/wp-json/pandatask-mcp/v1/mcp` using WordPress Application Passwords,
with optional OAuth through a companion plugin. Writes are previews by
default: set the `PANDATASK_MCP_DRY_RUN` constant to `false` in
`wp-config.php` to allow writes within the authenticated user's
permissions. See [the MCP documentation](docs/native-mcp.md).

The REST API is based at `/wp-json/pandatask/v1/`; see
[API_REFERENCE.md](API_REFERENCE.md) for endpoints and schemas.

## Embedding in another platform

A host page can mount a board itself with
`window.Pandatask.mountBoard(container, props)` instead of the shortcode,
and pass the same settings object the plugin localises as
`pandatask_api_settings`. See [docs/embedding.md](docs/embedding.md) for
the props, the settings shape and the unmount return value.

## Privacy and where data is stored

- Task, project, comment, work-log and note data is stored in your
  WordPress database in `wp_pandat69_` tables. Notifications go out by
  email through `wp_mail`, or as BuddyPress notifications when BuddyPress
  is active. Nothing is sent to a third-party service by the plugin
  itself; MCP and REST clients connect to your own site.
- WordPress personal-data export and erasure handle private Notes and
  captures. Retained board content keeps an anonymised attribution.
- Note images and other protected attachments are stored as files outside
  the web-accessible uploads area. Set an absolute directory outside the
  web root in `wp-config.php` before members upload note images:

  ```php
  define( 'PANDATASK_PROTECTED_MEDIA_DIR', '/absolute/path/outside/the/web/root' );
  ```

  Without it, note-image uploads fail rather than storing files somewhere
  public. The same constant (or the `pandatask_protected_media_dir`
  filter) sets where protected task attachments are stored; without it
  they fall back to a `.pandatask-media` directory beside the WordPress
  root. Link attachments and files you pick from the media library follow
  their own rules, as described in the board.
- Back up the database and the protected media directory together; note
  images cannot be restored from the database alone.

## Appearance

The board header offers System, Light and Dark. System follows the
member's device, and a choice is shared across participating apps on the
same site when browser storage and the site's UI-preference consent allow
it; otherwise it lasts for the current visit. On an ordinary theme,
Pandatask themes its own boards and dialogs.

## Development

See [CONTRIBUTING.md](CONTRIBUTING.md) for building, testing and sending
changes, and [docs/static-analysis-policy.md](docs/static-analysis-policy.md)
for the static checks and baselines. The full release history is the
changelog in [README.txt](README.txt).
