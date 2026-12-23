# Pandatask REST API Reference (core task, project and comment endpoints)

**Base URL:** `/wp-json/pandatask/v1/`

This is a partial reference. It covers the core task, project, project
reference and comment endpoints. The remaining REST surface is described
elsewhere in this repository: notes and their assets in
[docs/notes-api.md](docs/notes-api.md) and
[docs/note-assets-api.md](docs/note-assets-api.md), desktop capture ingest
in [docs/desktop-capture-api.md](docs/desktop-capture-api.md), checklists,
recurrence and task private notes in [docs/mcp-checklists.md](docs/mcp-checklists.md),
[docs/mcp-recurrence.md](docs/mcp-recurrence.md) and
[docs/mcp-task-private-notes.md](docs/mcp-task-private-notes.md), work areas
in [docs/work-purpose-classification.md](docs/work-purpose-classification.md),
and the full MCP tool surface in `src/Mcp/catalog.json` with
[docs/native-mcp.md](docs/native-mcp.md). A generated full REST reference
can follow.

## Notes

Notes are documented in [docs/notes-api.md](docs/notes-api.md). A note's stored
`title` may be empty. Note summaries, full notes, revision notes and note
receipts carry a read-only non-empty `display_title` derived on read from the
stored title, then the start of the text or first non-empty source title (at
most 80 characters, cut at a word boundary with `…`), then the first asset as
`Screenshot, <date>`, `Image, <date>` or `Voice note, <date>` in the site date
format and time zone, and finally `Untitled note`. Publishing copies the stored
title as is.

## Authentication

Endpoints require WordPress cookie authentication or a WordPress Application Password over HTTPS unless the administrator has explicitly enabled the constrained public bug-submission route for the requester's logged-in/logged-out state. Permission checks are performed for each board or resource. Administrative directory and batch endpoints require `manage_options`.

Authenticated mutations may include an `Idempotency-Key` header containing 8-128 letters, numbers, dots, underscores, colons, or hyphens. Successful responses are retained per user, HTTP method, and route for 24 hours. Replaying the same request/key returns the stored response; reusing the key with different parameters returns HTTP 409. A concurrent identical request also returns HTTP 409 with `pandatask_idempotency_in_progress` and may be retried shortly.

### Board names and access

Board access depends on the board name's shape:

- `group_<id>` boards follow group membership; board management means a group admin or moderator (or `bp_moderate` / `manage_options`).
- `user_<id>` boards belong to that user only.
- Any other board name (for example `project_alpha`) uses the standalone fallback: read and write access requires the `edit_posts` capability, and board management requires `edit_others_posts`. This fallback is deliberate for installs without BuddyPress group and personal boards; it is not a group-membership check.

The MCP tools that create content on a board (`task_create`, `task_create_subtask`, `task_follow_up_create`, `task_status_create`, `project_create`, `category_create`, `project_plan`) refuse to bring a new board into existence whose name is neither `group_<id>` nor `user_<id>` unless the caller passes `allow_custom_board: true`. A custom-named board exists from its first task, so the flag is needed only while the board has no tasks (open or archived); creates on an existing custom board go through without it. The check is two read-only task lookups. The refusal uses code `pandatask_custom_board_not_allowed` with HTTP status 422 and nothing is written.

Creating a follow-up (`POST /tasks/{id}/follow-ups`) requires update permission on the source task, not just read access, because it copies assignments and writes to the source task's history. Creating a category (`POST /boards/{board_name}/categories`) requires board-management permission, like renaming and removing categories; other members are refused and told to ask a board manager.

Public bug submissions are budgeted per window: 5 submissions per 10 minutes for anonymous submitters (`pandatask_public_bug_rate_limit`) and 20 per 10 minutes per logged-in account (`pandatask_public_bug_logged_in_rate_limit`). The window itself is `pandatask_public_bug_rate_window` (default 600 seconds). Refusals return HTTP 429 with code `pandatask_rate_limited`.

---

## Agent & LLM Integration Guide

If you are an AI agent or building an automation script, follow these best practices:

1.  **Use Batching for trusted administration:** Administrators may use `POST /batch` to reduce network overhead for sequences of operations. Other clients must use the resource endpoints so object-level permissions are enforced.
2.  **Context First:** Before performing updates, fetch the relevant context (Users, Categories, Projects) to ensure you use valid IDs.
    -   Users: `GET /users`
    -   Projects: `GET /boards/{board_name}/projects`
    -   Categories: `GET /boards/{board_name}/categories`
3.  **Search:** Use the `search` parameter on `GET /boards/{board_name}/tasks` to find specific tasks before updating them.
4.  **Dates:** Always use `YYYY-MM-DD` format for dates.
5.  **IDs:** All references to other objects (Users, Projects, Categories) must be their integer IDs, not names.
6.  **Pagination:** Agent task reads should supply `limit` and `offset`; the response includes `pagination.has_more` and `pagination.next_offset`.
7.  **Retries:** Supply a stable `Idempotency-Key` for creates and batches, and reuse it unchanged after ambiguous network failures.

---

## General

### 1. Get Boards

-   **Endpoint:** `GET /boards`
-   **Description:** Retrieves a list of all available task boards. Use this to discover valid `board_name` values.
-   **Query Parameters:**
    -   `search` (string, optional): Filter boards by name.
-   **Response Example:**
    ```json
    [
        { "id": "project_alpha", "name": "Project Alpha" },
        { "id": "group_4", "name": "Group: Marketing" }
    ]
    ```

### 2. Get Users

-   **Endpoint:** `GET /users`
-   **Description:** Retrieves a list of users. Important for obtaining `user_id` integers for assignments.
-   **Query Parameters:**
    -   `search` (string, optional): Filter by name/email.
    -   `board_name` (string, optional): Contextual search. If a group board (e.g., `group_123`), returns only group members.
-   **Response Example:**
    ```json
    {
        "users": [
            { "id": 1, "name": "Admin User" },
            { "id": 45, "name": "John Doe" }
        ]
    }
    ```

### 3. Get User's Writable Boards

-   **Endpoint:** `GET /users/me/boards`
-   **Description:** Returns boards the current user can write to (their personal board and any BuddyPress group boards with tasks enabled), sorted with their personal board first, then group boards by display name, then other personal boards and other boards by display name.
-   **Query Parameters:**
    -   `search` (string, optional): Case-insensitive substring match on `display_name`.
    -   `limit` (integer, optional, 1 to 999): Maximum boards returned, applied after sorting and searching. Omit it for the full list.
    -   `scope` (string, optional): `mine` (the default) or `all`. `all` is for administrators only and adds every other board known to Pandatask. A non-administrator asking for `scope=all` gets HTTP 403 with code `rest_forbidden`.
-   **Board fields:**
    -   `id` (string): Board name, such as `user_1` or `group_10`.
    -   `name` (string): Kept for existing clients and carries the same resolved value as `display_name`.
    -   `display_name` (string, new): Member-facing name resolved by Pandatask (the group name, "My tasks" for the member's own personal board, or another member's name in the `all` scope). It is never the board slug.
    -   `kind` (string, new): `personal`, `group` or `other`.
-   **Permissions:** Any signed-in member for the default list; `manage_options` for `scope=all`.
-   **Response Example:**
    ```json
    {
        "boards": [
            { "id": "user_1", "name": "My tasks", "display_name": "My tasks", "kind": "personal" },
            { "id": "group_10", "name": "Developers", "display_name": "Developers", "kind": "group" }
        ]
    }
    ```

### 4. Get Site Metadata

-   **Endpoint:** `GET /meta`
-   **Description:** Returns the canonical WordPress site date/timezone plus automation-relevant capabilities and limits. Use `today` for deadline and workload calculations rather than the agent host's UTC date.
-   **Response Example:**
    ```json
    {
        "plugin_version": "1.0.33",
        "today": "2026-07-24",
        "now": "2026-07-24T12:30:00+02:00",
        "timezone": "Europe/Warsaw",
        "is_administrator": false,
        "capabilities": {
            "idempotency": true,
            "task_pagination": true
        },
        "limits": {
            "task_page_size_max": 500,
            "idempotency_ttl_seconds": 86400
        }
    }
    ```

---

## Batch Processing

### 1. Execute Multiple Actions

-   **Endpoint:** `POST /batch`
-   **Description:** Executes a series of trusted administrative actions in a single API call.
-   **Body Parameters:**
    -   `actions` (array, required): An array of action objects.
        -   **Supported Actions:**
            -   `create_task`, `update_task`, `delete_task`
            -   `create_project`, `update_project`, `delete_project`
            -   `create_category`, `delete_category`
            -   `create_comment`, `update_comment`, `delete_comment`
    -   **Action Object Structure:**
        -   `action` (string): The action name.
        -   `board_name` (string): Required for `create_*` actions and `delete_category`.
        -   `data` (object): The payload. Matches the body parameters of the corresponding single endpoint.
            -   For `update_*` and `delete_*` actions, `id` must be included in `data`.
-   **Permissions:** Administrator only (`manage_options`).
-   **Limits:** At most 100 actions per request. More than 100 returns HTTP 422 with code `pandatask_batch_too_large` and no action is run. A failed action is reported in `results` with the generic message "The action could not be completed."; internal exception text is never returned.

-   **Example Request Body:**
    ```json
    {
        "actions": [
            {
                "action": "create_category",
                "board_name": "project_alpha",
                "data": { "name": "Backend" }
            },
            {
                "action": "create_task",
                "board_name": "project_alpha",
                "data": {
                    "name": "Setup Database",
                    "status": "pending",
                    "priority": 8,
                    "description": "Use MySQL 8.0"
                }
            },
            {
                "action": "update_task",
                "data": {
                    "id": 123,
                    "status": "done"
                }
            }
        ]
    }
    ```

-   **Example Response (200 OK):**
    ```json
    {
        "results": [
            {
                "success": true,
                "action_description": "create_category (Backend)",
                "message": "Success. ID: 5"
            },
            {
                "success": true,
                "action_description": "create_task (Setup Database)",
                "message": "Success. ID: 125"
            },
            {
                "success": true,
                "action_description": "update_task (123)",
                "message": "Task 123 updated successfully."
            }
        ]
    }
    ```

---

## Tasks

### Data Schema (Task Object)

Fields available when creating or updating tasks.

| Field | Type | Description |
| :--- | :--- | :--- |
| `id` | Integer | Unique ID (Read-only, required for updates) |
| `name` | String | Task title (Required for creation) |
| `description` | String | Canonical sanitized HTML task description. Legacy plain/inline text remains accepted and is paragraph-formatted when rendered. |
| `status` | String | Active board status key, discovered with `GET /boards/{board_name}/statuses`. Defaults: `pending`, `in-progress`, `blocked`, `deferred`, `done`. Use the completion endpoint to enter `done`. |
| `priority` | Integer | 1 (Low) to 10 (High). Default: 5 |
| `deadline` | String or null | `YYYY-MM-DD`; null clears the deadline |
| `start_date` | String or null | `YYYY-MM-DD`; null clears the start date |
| `deadline_days_after_start` | Integer | Relative deadline: days after start date |
| `provisional_start_date` | String or null (read-only, response only) | `YYYY-MM-DD` computed start date for a task waiting on another task with no start date of its own; null otherwise |
| `provisional_deadline` | String or null (read-only, response only) | `YYYY-MM-DD` provisional start plus `deadline_days_after_start` days, when the task has no deadline of its own; null otherwise |
| `assigned_persons` | Array[Int] | IDs of assigned users |
| `supervisor_persons` | Array[Int] | IDs of supervisor users |
| `predecessors` | Array[Int] | IDs of readable tasks this task depends on. Dependencies may cross boards and are cycle-checked globally. |
| `category_id` | Integer or null | ID of category; null removes the category |
| `project_id` | Integer | ID of project. For a subtask, the server always replaces this with the parent task's project. |
| `parent_task_id` | Integer | ID of a same-board parent task. Changing a parent task's project cascades to all descendants; a task with descendants cannot change boards until they are moved or detached. |
| `is_recurring` | Boolean | `true` if this is a recurring template |
| `recurrence_frequency`| String | `weekly`, `bi-weekly` (legacy alias for weekly interval 2), `monthly`, `custom_weekly`, `monthly_weekday` |
| `recurrence_interval` | Integer | Positive number of weeks or months between recurrence cycles |
| `recurrence_days` | String | ISO weekdays `1` (Monday) through `7` (Sunday); one or more for `custom_weekly`, exactly one for `monthly_weekday` |
| `recurrence_month_week` | String | `first`, `second`, `third`, `fourth`, or `last`; required for `monthly_weekday` |
| `recurrence_ends_on` | String | `YYYY-MM-DD` — recurrence stops after this date |
| `attachment_type` | String | `file` or `link` |
| `attachment_url` | String | URL of the attachment |
| `attachment_post_id` | Integer | WordPress media library attachment post ID |
| `attachment_filename` | String | Display filename for the attachment |
| `public_copy` | Object (read-only, response only) | For a protected file attachment: `{ "exists": bool, "removable": bool }`. `exists` is true while the Media Library original is still present. `removable` is true only when no other post, task or note references that original. See "Remove a Public Copy" below. |
| `task_type` | String | Custom type label (e.g. `"bug"`) |
| `bug_url` | String | URL associated with a bug report |

### 1. Get Tasks for a Board

-   **Endpoint:** `GET /boards/{board_name}/tasks`
-   **Description:** Retrieves a list of tasks for a specified board. Supports extensive filtering and sorting.
-   **URL Parameters:**
    -   `board_name` (string, required): The unique identifier for the board.
-   **Query Parameters:**
    -   `search` (string, optional): Search tasks by name, description, or assignee.
    -   `status_filter` (string, optional): `open` (default, every state except `done`), `all`, a board status key, `missed_deadline`, or the legacy `pending_in-progress` subset. Overdue filtering includes all open states.
    -   `sort` (string, optional): Sort field and direction separated by an underscore, e.g. `created_at_desc` (default), `priority_desc`, `created_at_asc`, `name_asc`.
    -   `project_filter` (integer, optional): Only tasks belonging to the given project ID.
    -   `archived` (integer, optional): Set to `1` to return archived (soft-deleted) tasks instead of active ones. Default: `0`.
    -   `private_only` (string, optional): On a `user_{ID}` board, `"true"` restricts the cross-board personal view to tasks stored on that private board.
    -   `assigned_to_me` (string, optional): `"true"` to filter by tasks assigned to the current user.
    -   `assignee_id` (integer, optional): Filter by an arbitrary user assigned with the assignee role. Supervisor-only assignments do not match. When `assigned_to_me=true`, this must either be omitted or equal the current user's ID.
    -   `fields` (string or string array, optional): Return only the selected allowlisted fields on each task. A comma-separated string such as `id,name,description` is accepted. Filtering, sorting, and pagination happen before projection; the response envelope and pagination metadata are always retained. Unknown or empty selections return HTTP 400.
    -   `include_templates` (string, optional): `"true"` to include recurring template tasks. Front end always sends `"true"`.
    -   `task_type_filter` (string, optional): Filter by `task_type` value (e.g. `"bug"`).
    -   `limit` (integer, optional): Return at most 1-500 tasks. Omit it to preserve the unpaginated legacy front-end response.
    -   `offset` (integer, optional): Zero-based offset used with `limit`.
-   **Permissions:** User must have read access to the board. The board-list permission check runs before the handler, so participant-only visibility is not available here: use `GET /users/me/tasks` or the single-task route for tasks the user can read without board access.
-   **Example Response (200 OK):**
    ```json
    {
        "tasks": [
            {
                "id": 1,
                "board_name": "project_alpha",
                "frontend_url": "https://example.test/task-board/?open_task=1",
                "name": "Design the new logo",
                "description": "<p>Use the brand guidelines.</p>",
                "description_rendered": "<p>Use the brand guidelines.</p>",
                "status": "in-progress",
                "priority": 7,
                "deadline": "2025-08-15",
                "start_date": "2025-07-01",
                "assigned_user_ids": ["1", "5"],
                "supervisor_user_ids": ["2"],
                "category_id": 3,
                "project_id": 1,
                "parent_task_id": null,
                "predecessor_ids": [101, 102],
                "is_recurring": false,
                "created_at": "2025-07-01 09:00:00",
                "creator_id": 1
            }
        ],
        "pagination": {
            "limit": 100,
            "offset": 0,
            "returned": 1,
            "has_more": false,
            "next_offset": null
        }
    }
    ```

    The projection allowlist is: `id`, `board_name`, `board_display_name`, `frontend_url`, `name`, `description`, `description_rendered`, `status`, `status_definition`, `can_edit`, `can_manage_roles`, `priority`, `start_date`, `deadline`, `provisional_start_date`, `provisional_deadline`, `deadline_days_after_start`, `notify_deadline`, `notify_days_before`, `archived`, `parent_task_id`, `parent_task_name`, `parent_task_status`, `completed_at`, `created_at`, `updated_at`, `category_id`, `category_name`, `project_id`, `project_name`, `is_recurring`, `recurrence_frequency`, `recurrence_interval`, `recurrence_days`, `recurrence_month_week`, `recurrence_ends_on`, `next_recurrence_date`, `parent_recurring_task_id`, `missed_deadline_notified`, `attachment_type`, `attachment_url`, `attachment_post_id`, `attachment_filename`, `attachment_protected`, `attachment_public_source_retained`, `task_type`, `bug_url`, `recurrence_anchor_day`, `deadline_reminder_sent_for`, `creator_id`, `estimated_effort_seconds`, `current_work_occurrence_id`, `follow_up_of_task_id`, `follow_up_of_task_name`, `follow_up_source_restricted`, `inbox_state`, `capture_source`, `capture_url`, `predecessors`, `predecessor_ids`, `restricted_predecessor_count`, `blocking_predecessor_count`, `restricted_blocking_predecessor_count`, `is_blocked`, `assigned_users`, `assigned_user_ids`, `supervisor_users`, and `supervisor_user_ids`.

    `frontend_url` is the canonical current-board link for opening the task and is safe to surface to users. It is `false` only when Pandatask cannot resolve a published board route. `description_rendered` is computed only for an unprojected response or when explicitly requested. For example, `fields=name,description` returns exactly those two task properties without rendering or returning the rest of each record.

	When a task has predecessors the viewer cannot read, those predecessors are omitted from both `predecessors` and `predecessor_ids`; `restricted_predecessor_count` reports only how many were withheld. `is_blocked` is a computed indicator, independent of the chosen `status`: an open task is waiting on another task while any prerequisite is unfinished and unarchived. `blocking_predecessor_count` includes all current blockers, while `restricted_blocking_predecessor_count` counts only unreadable blockers. Readable `predecessors` include `archived` and `is_blocking`. Completed tasks report no blockers. Dependency fields are refreshed on reads, including cached responses; completing, archiving, deleting, or disconnecting a prerequisite clears its contribution, and reopening or unarchiving it restores that contribution. No automatic status write occurs. An ordinary edit that does not explicitly replace predecessors preserves hidden relationships. `provisional_start_date` and `provisional_deadline` are present on every task object in unprojected collection and single-task responses (`YYYY-MM-DD` or null), and are returned under `fields` projection when requested. `provisional_start_date` is the latest planned deadline among the task's open predecessors when the task is waiting on another task and has no start date of its own; a predecessor without a deadline contributes nothing, and if none have one it is null. `provisional_deadline` adds `deadline_days_after_start` days to that provisional start when the task has a duration and no deadline of its own; otherwise it is null. Both fields are computed on read for one page with a single dependency lookup and are never stored. When a blocking predecessor is hidden from the viewer, both fields are null.

### 1A. Get All Tasks Visible to the Current User

-   **Endpoint:** `GET /users/me/tasks`
-   **Description:** Retrieves tasks readable by the authenticated user across all boards in one paginated collection, including direct creator/assignment visibility where applicable.
-   **Query Parameters:** Supports `search`, `status_filter`, `sort`, `project_filter`, `archived`, `assigned_to_me`, `assignee_id`, `fields`, `include_templates`, `task_type_filter`, `limit`, and `offset` with the same validation and projection semantics as the board task endpoint. Unlike the board endpoint, omitting `archived` includes both active and archived tasks, and omitting `include_templates` includes recurring templates.
-   **Permissions:** Every result is restricted to tasks the authenticated user can read. `assignee_id` narrows that visible set; it does not grant access to another user's tasks.

### 2. Create a Task

-   **Endpoint:** `POST /boards/{board_name}/tasks`
-   **Description:** Creates a new task.
-   **URL Parameters:**
    -   `board_name` (string, required): The board identifier.
-   **Query Parameters:**
    -   `response_format` (string, optional): Set to `minimal` to receive a lightweight response with only the ID and message.
-   **Body Parameters:** See **Data Schema (Task Object)** above. Only `name` is required.
-   **Permissions:** User must have write access to the board.
-   **Example Request:**
    ```json
    {
        "name": "Write API documentation",
        "status": "in-progress",
        "priority": 6,
        "assigned_persons": [1, 5],
        "deadline": "2025-12-31",
        "predecessors": [101, 102]
    }
    ```
-   **Example Response (201 Created):**
    ```json
    {
        "message": "Task added",
        "task": {
            "id": 124,
            "board_name": "project_alpha",
            "frontend_url": "https://example.test/task-board/?open_task=124",
            "name": "Write API documentation",
            "status": "in-progress",
            "priority": 6,
            "deadline": "2025-12-31",
            "assigned_user_ids": ["1", "5"],
            "predecessor_ids": [101, 102]
        }
    }
    ```
-   **Example Response — minimal format (201 Created):**
    ```json
    {
        "message": "Task added",
        "id": 124
    }
    ```

### 3. Get a Single Task

-   **Endpoint:** `GET /tasks/{id}`
-   **Description:** Retrieves details for a single task.
-   **URL Parameters:**
    -   `id` (integer, required): The ID of the task.
-   **Permissions:** User must have read access to the board the task belongs to, be assigned to the task, supervise it, or be its creator.
-   **Response Example:**
    ```json
    {
        "task": {
            "id": 1,
            "board_name": "project_alpha",
            "frontend_url": "https://example.test/task-board/?open_task=1",
            "name": "Design the new logo",
            "status": "in-progress",
            "priority": 7,
            "deadline": "2025-08-15",
            "assigned_user_ids": ["1", "5"],
            "description_rendered": "<p>Use the brand guidelines.</p>"
        }
    }
    ```

### 4. Update a Task

-   **Endpoint:** `PUT /tasks/{id}` or `PATCH /tasks/{id}`
-   **Description:** Updates an existing task. Send only the fields you want to change.
-   **Inbox items:** An update that really changes `project_id` to a different non-empty project, or `category_id` to a different non-empty category, clears `inbox_state` in the same write. Sending the stored value, clearing a project or category, and editing only the name, dates, assignee or status leave the item in the inbox. Completing and reopening never change `inbox_state`.
-   **URL Parameters:**
    -   `id` (integer, required): The ID of the task.
-   **Body Parameters:** See **Data Schema (Task Object)** above.
-   **Permissions:** User must be a task participant (assignee, supervisor or creator), a board manager, a site administrator, or an inbox triager for that inbox task. Board read access on its own is not sufficient.
-   **Example Request:**
    ```json
    {
        "status": "done",
        "change_comment": "Finished the documentation draft."
    }
    ```
-   **Example Response (200 OK):**
    ```json
    {
        "message": "Task updated",
        "task": {
            "id": 124,
            "status": "done",
            "name": "Write API documentation"
        }
    }
    ```

### 5. Delete a Task

-   **Endpoint:** `DELETE /tasks/{id}`
-   **Description:** Deletes an ordinary task permanently. For a recurring task, this endpoint archives or skips occurrences and can stop future generation; no scope removes the series row or its preserved history.
-   **URL Parameters:**
    -   `id` (integer, required): The ID of the task to delete.
-   **Query Parameters:**
    -   `delete_scope` (string, optional): One of `single`, `this`, `following`, `future`, `all`, `series`. For a recurring task: `single` and `this` archive or skip only the selected occurrence and generate a successor when it is the latest member, so the series continues; `following` and `future` stop future generation while preserving the selected and past history; `all` and `series` skip the selected occurrence and stop future generation while preserving history. Omitting the scope behaves like `single` for a recurring task: one occurrence is skipped and the series continues. Omitting the scope deletes an ordinary task permanently.
-   **Permissions:** User must be the task creator, a supervisor, a board manager, or a site administrator. A plain assignee cannot delete a task.
-   **Example Response (200 OK):**
    ```json
    { "message": "Task deleted" }
    ```

### 6. Get Task History

-   **Endpoint:** `GET /tasks/{id}/history`
-   **Description:** Retrieves the audit log of changes for a specific task.
-   **URL Parameters:**
    -   `id` (integer, required): The ID of the task.
-   **Response Example:**
    ```json
    {
        "history": [
            {
                "id": 50,
                "field_changed": "status",
                "old_value": "pending",
                "new_value": "done",
                "changed_at": "2025-10-27 10:00:00",
                "user_name": "Admin",
                "user_id": 1
            },
            {
                "id": 49,
                "field_changed": "assigned_persons",
                "old_value": "1",
                "new_value": "1,5",
                "changed_at": "2025-10-27 09:30:00",
                "user_name": "Admin",
                "user_id": 1
            }
        ]
    }
    ```

### 7. Get Potential Parent Tasks

-   **Endpoint:** `GET /boards/{board_name}/potential-parents`
-   **Description:** Retrieves a list of tasks that can be set as a parent of another task. Excludes the task being edited and all of its descendants to prevent cycles.
-   **URL Parameters:**
    -   `board_name` (string, required): The board identifier.
-   **Query Parameters:**
    -   `current_task_id` (integer, optional): The ID of the task being edited. Omit when creating a new task.
-   **Permissions:** User must have read access to the board.
-   **Response Example:**
    ```json
    {
        "parent_tasks": [
            { "id": 1, "name": "Design the new logo" },
            { "id": 2, "name": "Setup CI pipeline" }
        ]
    }
    ```

### 8. Remove a Public Copy

-   **Endpoint:** `DELETE /attachments/{id}/public-copy`
-   **Description:** Deletes the Media Library original of a protected task attachment. The protected copy in Pandatask storage is kept. The original is deleted only when nothing else references it: no other task uses the same attachment (`attachment_post_id`) or links to its URL in a description, no other post links to its URL or stores its ID in post meta, and no note links to its URL. Until a public copy is removed this way, the library copy stays public even though the task download is protected, so clients should say so on upload and offer "Remove the public copy" when `public_copy.removable` is true.
-   **URL Parameters:**
    -   `id` (integer, required): The Media Library attachment ID, as held in the task's `attachment_post_id`.
-   **Permissions:** The current user must be able to update an owning task (one whose `attachment_post_id` is this attachment). Otherwise the request is refused with that task permission error, or 404 when no task owns the attachment.
-   **Response (200 OK), original removed:**
    ```json
    {
        "removed": true,
        "attachment_id": 123,
        "task_id": 45,
        "public_copy": { "exists": false, "removable": false }
    }
    ```
-   **Response when the copy was already gone (200 OK):** the same shape with `"removed": false`.
-   **Response when still referenced (409 Conflict):**
    ```json
    {
        "code": "pandatask_public_copy_in_use",
        "message": "The public copy is still in use.",
        "data": {
            "status": 409,
            "reasons": ["other_post"],
            "public_copy": { "exists": true, "removable": false }
        }
    }
    ```
    `reasons` lists every blocking reference kind found: `other_task`, `other_post`, or `note`.
-   **Task responses:** single-task responses (get, create and update) for a task with a protected file attachment include `public_copy: { "exists": bool, "removable": bool }` beside `attachment_protected` and `attachment_public_source_retained`, so an upload can be followed immediately by the choice to remove the public copy.

### 9. Preview and Move a Task Across Boards

-   **Endpoints:** `POST /tasks/{id}/move-preview` and `POST /tasks/{id}/move`
-   **Description:** Preview reports whether a task can move to a destination board and what would change. Move performs the move and returns `{ "plan": ..., "task": ... }`. Both take a JSON body with `destination_board` (string, required) and `mode` (string, optional): `strict` (the default) blocks when a value does not exist on the destination, and `reset_incompatible` clears such values instead.
-   **Permissions:** The actor must be able to move the task and write to the destination board.
-   **Preview response:** `{ "plan": { ... } }`. The plan has `can_move` (boolean), `noop` (boolean), `source_board`, `destination_board`, `mode`, `incompatibilities`, `changes`, `preserved` and `update`.
-   **Changes (new):** `changes.owner_added` (boolean) is true when a move to a personal board adds that board's owner to the assigned people, and `changes.inbox_cleared` (boolean) is true when the move takes the task out of the inbox. Both apply in either mode. The board clients offer Undo after a move only when both are false and no incompatibility has severity `note`, because moving back cannot restore what the move reset or added; otherwise the confirmation says what changed.
-   **Incompatibilities:** An object keyed by field (`subtasks`, `status`, `project_id`, `category_id`, `parent_task_id`, `assigned_persons`, `supervisor_persons`). Each entry keeps its existing fields (`reason`, and `value`, `values`, `task_ids` or `action` where present) and adds:
    -   `code` (string, new): The same machine code as `reason`, for clients that expect a code field.
    -   `message` (string, new): Plain member-facing wording saying what is wrong and what to do. Display this text; do not display `code` or `reason`.
    -   `severity` (string, new): `blocker` when the entry still blocks the move, or `note` when `reset_incompatible` will clear it on the move.
-   **Codes:** `has_descendants` (subtasks), `not_on_destination` (status, project, category and parent task) and `user_not_allowed_on_destination` (assigned and supervisor people). Every code has a fixed entry in one server-side message table, so a new code cannot ship without wording.
-   **Refused destination (preview only):** When the actor cannot write to the destination board, preview still returns HTTP 200 with a plan whose `can_move` is false, `incompatibilities` is empty, `update` is empty and `reason` (string, new) explains the refusal in plain words, for example "You are not a member of this group, so you cannot move tasks to its board." Display `reason` for a refused board instead of disabling the destination silently. `POST /tasks/{id}/move` to the same board keeps its existing HTTP 403 error.
-   **Blocked move:** In `strict` mode a blocked move returns HTTP 409 with code `pandatask_move_incompatible` and the plan, including the new `code`, `message` and `severity` fields, in the error data.
-   **Example response (preview, strict mode):**
    ```json
    {
        "plan": {
            "can_move": false,
            "noop": false,
            "source_board": "group_10",
            "destination_board": "user_1",
            "mode": "strict",
            "incompatibilities": {
                "subtasks": {
                    "reason": "has_descendants",
                    "task_ids": [101],
                    "action": "move_or_detach_subtasks_first",
                    "code": "has_descendants",
                    "message": "This task has subtasks. Move or detach the subtasks first, then move this task.",
                    "severity": "blocker"
                }
            },
            "changes": { "owner_added": false, "inbox_cleared": false },
            "preserved": ["task_id", "history", "comments", "attachments", "work", "capture_provenance", "follow_up_lineage"],
            "update": {
                "board_name": "user_1",
                "status": "pending",
                "project_id": null,
                "category_id": null,
                "parent_task_id": null,
                "assigned_persons": [1],
                "supervisor_persons": []
            }
        }
    }
    ```

---

### 10. Inbox

-   **List endpoints:** `GET /users/me/inbox` and `GET /users/{user_id}/inbox`. The REST `status` parameter defaults to `all`; use `open` for every status except Done, or `all` to include completed inbox items.
-   **Capture endpoint:** `POST /users/me/inbox` or `POST /users/{user_id}/inbox` creates an inbox item on the owner's personal board.
-   **Triage state:** `PATCH` or `POST /tasks/{id}/inbox-state` with `{ "state": "untriaged" }` or `{ "state": "reviewed" }` changes only the triage state.
-   **Discard or restore:** `PATCH` or `POST /tasks/{id}/inbox-discard` with `{ "discarded": true }` archives the inbox item; `{ "discarded": false }` restores it. Nothing is deleted, and the item keeps its identity.
-   **Filing:** move an item with `POST /tasks/{id}/move`, or update it with `PATCH /tasks/{id}` to a different non-empty `project_id` or `category_id`; both clear `inbox_state` in the same write. Completed inbox items remain in the across-boards personal task list, while open inbox items stay out of it.

---

## Projects

### 1. Get Projects for a Board

-   **Endpoint:** `GET /boards/{board_name}/projects`
-   **Description:** Retrieves all projects associated with a board. For a personal `user_{ID}` workspace, the default response also includes projects from enabled BuddyPress groups the user belongs to.
-   **Query Parameters:**
    -   `private_only` (boolean, optional): On a personal workspace, return only projects stored on the user's private board.
-   **Permissions:** User must have read access to the board.
-   **Response Example:**
    ```json
    {
        "projects": [
            {
                "id": 1,
                "board_name": "user_5",
                "frontend_url": "https://example.test/members/user-5/tasks?pandatask_project=1",
                "board_display_name": "My tasks",
                "board_scope": "private",
                "can_manage": true,
                "name": "Personal planning",
                "tasks": [],
                "task_counts": { "open": 0, "done": 0, "total": 0 }
            },
            {
                "id": 2,
                "board_name": "group_10",
                "frontend_url": "https://example.test/groups/developers/tasks?pandatask_project=2",
                "board_display_name": "Developers",
                "board_scope": "group",
                "can_manage": false,
                "name": "Release 2.0",
                "tasks": [{ "id": 42, "name": "Review release notes" }],
                "task_counts": { "open": 1, "done": 2, "total": 3 }
            }
        ]
    }
    ```

    `frontend_url` is the authoritative current-board link for opening a project and is safe to surface to users. Embedded task summaries likewise include their own task `frontend_url`. `tasks` carries the project's open task summaries only; `task_counts` splits all of the project's own tasks that are not archived into `open` (status other than `done`), `done` and `total`. The project workspace `counts.open` and `counts.done` use the same split for the same project.

### 2. Create a Project

-   **Endpoint:** `POST /boards/{board_name}/projects`
-   **Description:** Creates a new project on a board.
-   **Query Parameters:**
    -   `response_format` (string, optional): Set to `minimal` to receive only the ID and message.
-   **Body Parameters:**
    -   `name` (string, required): The name of the project.
    -   `description` (string, optional): Project description.
    -   `deadline` (string, optional): Deadline in `YYYY-MM-DD` format.
    -   `assigned_persons` (array of integers, optional): User IDs assigned to the project.
    -   `supervisor_persons` (array of integers, optional): User IDs supervising the project.
-   **Permissions:** User must have write access to the board.
-   **Example Response (201 Created):**
    ```json
    {
        "project": {
            "id": 3,
            "board_name": "project_alpha",
            "frontend_url": "https://example.test/task-board/?pandatask_project=3",
            "name": "Backend Rewrite",
            "description": "",
            "deadline": null,
            "assigned_user_ids": [],
            "supervisor_user_ids": []
        }
    }
    ```

### 3. Get a Single Project

-   **Endpoint:** `GET /projects/{id}`
-   **Description:** Retrieves details for a single project.
-   **Permissions:** User must have read access to the board the project belongs to.
-   **Response Example:**
    ```json
    {
        "project": {
            "id": 1,
            "board_name": "project_alpha",
            "frontend_url": "https://example.test/task-board/?pandatask_project=1",
            "name": "Release 2.0",
            "description": "",
            "deadline": null,
            "assigned_user_ids": [],
            "supervisor_user_ids": []
        }
    }
    ```

### 4. Update a Project

-   **Endpoint:** `PUT /projects/{id}` or `PATCH /projects/{id}`
-   **Description:** Updates an existing project.
-   **Body Parameters:** Same fields as Create a Project.
-   **Permissions:** User must have board-management permission for the board the project belongs to. Ordinary board write access is not sufficient.

### 5. Delete a Project

-   **Endpoint:** `DELETE /projects/{id}`
-   **Description:** Deletes a project. Tasks within this project will be unassigned from it (their `project_id` is set to null).
-   **Permissions:** User must have board-management permission for the board the project belongs to. Ordinary board write access is not sufficient.
-   **Response Example (200 OK):**
    ```json
    { "message": "Deleted" }
    ```

### 6. Get a Project Workspace

-   **Endpoint:** `GET /projects/{project_id}/workspace`
-   **Description:** Retrieves the project, visible tasks, canonical dependencies, visible project references, and aggregate counts in one response.
-   **Permissions:** User must have read access to the project. Authorization and redaction are enforced by the server; restricted entries do not expose canonical task or project metadata.
-   **Response Shape:** `{ "project": {}, "tasks": [], "dependencies": [], "references": [], "counts": {} }`. `counts` carries `native`, `external` and `restricted` node counts, plus `open` and `done`: the split of the project's own tasks that are not archived into open (status other than `done`) and done, matching `task_counts` on the project list for the same project.

### 7. List Project References

-   **Endpoint:** `GET /projects/{project_id}/references`
-   **Description:** Lists visible included/related project associations and canonical task dependencies, with reference counts.
-   **Permissions:** User must have read access to the project. Unreadable external endpoints are returned only as restricted placeholders without canonical identifiers or source metadata.
-   **Response Shape:** Project references and counts. An `included` association shows a canonical task in this additional project without moving or copying it; `related` is contextual and is not a dependency.

### 8. Add a Project Reference

-   **Endpoint:** `POST /projects/{project_id}/references`
-   **Description:** Adds one project association or one canonical dependency. The successor in a dependency must be native to the target project.
-   **Body:** Exactly one of:
    -   `{ "relation_type": "included"|"related", "task_id": 123 }`
    -   `{ "relation_type": "dependency", "predecessor_task_id": 123, "successor_task_id": 456 }`
-   **Response Shape:** `{ "message": "...", "reference": {} }`
-   **Permissions:** User must have board-management permission for the project's board. The server also enforces project/task relationship authorization, canonical-home invariants, the project-native successor rule, global cycle safety, and visibility.

### 9. Update a Project Association

-   **Endpoint:** `PATCH /projects/{project_id}/references/{reference_key}`
-   **Description:** Changes an association between `included` and `related`.
-   **URL Parameter:** `reference_key` must match `reference-N`. Canonical dependency keys (`dependency-N`) cannot be relation-updated.
-   **Body:** `{ "relation_type": "included"|"related" }`
-   **Permissions:** User must have board-management permission for the project's board.
-   **Response Shape:** `{ "message": "...", "reference": {} }`

### 10. Remove a Project Reference

-   **Endpoint:** `DELETE /projects/{project_id}/references/{reference_key}`
-   **Description:** Removes an association or a readable canonical dependency. A restricted dependency cannot be removed without source-task access.
-   **URL Parameter:** `reference_key` must match `reference-N` or `dependency-N`.
-   **Permissions:** User must have board-management permission for the project's board.
-   **Response Shape:** `{ "message": "..." }`

### 11. Export Project References

-   **Endpoint:** `GET /projects/{project_id}/references/export`
-   **Description:** Exports version 1 stable task-ID references for safe interchange.
-   **Permissions:** User must have board-management permission for the project's board, as for project update and delete. Project read access is not sufficient.
-   **Response Shape:** `{ "version": 1, "references": [], "omitted_restricted": 0 }`
-   **Privacy:** Restricted references are omitted and reported; canonical task/project metadata is never included merely to make an export complete.

### 12. Import Project References

-   **Endpoint:** `POST /projects/{project_id}/references/import`
-   **Description:** Imports stable task-ID references into a project without accepting display names or copied canonical metadata.
-   **Body:** `{ "version": 1, "references": [...] }`, where each reference uses one of the add-reference bodies above.
-   **Permissions:** User must have board-management permission for the project's board.
-   **Response Shape:** `{ "created": 0, "skipped": 0, "errors": [] }`
-   **Privacy and safety:** Restricted or unresolvable references are safely skipped and reported. The server remains authoritative for authorization, canonical-home rules, project-native successors, duplicate detection, and dependency validity.

### 13. Read or Save the Shared Flow Layout

- **Read:** `GET /projects/{project_id}/flow-layout`, with project read permission.
- **Save:** `POST /projects/{project_id}/flow-layout`, with source-board management permission (group admins/moderators for group projects). Ordinary group members cannot change the shared layout.
- **Response:** `{ "project_id": 17, "revision": 0, "density": "expanded", "positions": {}, "accents": {} }`. Revision zero is the unsaved default. Successful saves return the new snapshot at the next revision. Responses use `Cache-Control: private, no-store`.
- **Save body:**

```json
{
  "expected_revision": 0,
  "density": "compact",
  "positions": { "task-42": { "x": 128, "y": -32 } },
  "accents": { "task-42": "teal" }
}
```

Keys must be current visual workspace keys from the workspace endpoint, including
opaque restricted placeholders where applicable. Reads filter out invisible keys;
saves replace the visible portion and preserve entries the actor cannot see.
Omitting a visible key clears that entry. Density is `expanded` or `compact`;
accent tokens are `default`, `blue`, `violet`, `teal`, `amber`, and `rose`.
Coordinates must be finite numbers between -100000 and 100000. Both submitted
and merged documents are bounded to 5000 entries per map and 2 MiB of JSON.
The document stores presentation only, never task data or dependency changes.

A stale `expected_revision` returns HTTP 409 with code
`pandatask_flow_layout_conflict`; the previous layout stays intact. Validation
failures return HTTP 400; merged-document limits use
`pandatask_flow_layout_limit`. Project-row locking and a revision predicate
serialize saves, including creation of the first layout.

## MCP Project Workspace and Reference Tools

The native HTTP MCP endpoint exposes the same contracts through these first-class,
core-profile tools: `project_workspace_get`, `project_reference_list`,
`project_reference_add`, `project_reference_update`,
`project_reference_remove`, `project_reference_export`, and
`project_reference_import`. Read tools map to the corresponding `GET`
endpoints. Mutation tools map to the `POST`, `PATCH`, or `DELETE` endpoints,
accept `dry_run`, `idempotency_key`, and `response_mode`, and return the
standard `{ok:true,data}` envelope. A dry run returns the exact request
method, URL, body, and non-secret idempotency key without sending the mutation;
`response_mode=minimal` keeps the operation/message, project/reference keys,
and import counts/errors, while `response_mode=full` preserves the REST body.

---

## Categories

### 1. Get Categories for a Board

-   **Endpoint:** `GET /boards/{board_name}/categories`
-   **Description:** Retrieves all categories for a specified board.
-   **Permissions:** User must have read access to the board.
-   **Response Example:**
    ```json
    {
        "categories": [
            { "id": 1, "name": "Frontend" },
            { "id": 2, "name": "Backend" },
            { "id": 3, "name": "DevOps" }
        ]
    }
    ```

### 2. Create a Category

-   **Endpoint:** `POST /boards/{board_name}/categories`
-   **Description:** Creates a new category on a board.
-   **Query Parameters:**
    -   `response_format` (string, optional): Set to `minimal` to receive only the ID and message.
-   **Body Parameters:**
    -   `name` (string, required): A trimmed name of 1–80 characters, unique within the board (case-insensitive).
-   **Permissions:** User must have board-management access.
-   **Example Response (201 Created):**
    ```json
    {
        "category": { "id": 4, "name": "Documentation" }
    }
    ```

### 3. Delete a Category

-   **Endpoint:** `DELETE /categories/{id}`
-   **Description:** Deletes a category.
-   **URL Parameters:**
    -   `id` (integer, required): The ID of the category to delete.
-   **Body Parameters:**
    -   `board_name` (string, required): The board name is required for permission checking.
-   **Permissions:** User must have board-management access.
-   **Response Example (200 OK):**
    ```json
    { "message": "Deleted" }
    ```

---

## Category management and task states

- `POST /categories/{id}` with `{ "board_name": "example", "name": "Research" }` renames a category without changing its ID or task assignments. Board-management permission is required. Duplicate names return 409.
- `POST /boards/{board_name}/categories/defaults` explicitly adds missing suggested categories: Administration, Communications, Events, Governance, Research, Technology. Returns `{categories, created_count}`. Repeated calls are safe; reads never restore removed categories. Removing a category clears task links but preserves tasks.
- `GET /boards/{board_name}/statuses` requires board read access and returns `{statuses, can_manage}` in board order, with Done last. Each definition has `key`, `label`, `color`, `is_active`, `is_system`, `version`, `sort_order`, and `task_count` (the number of tasks currently using the status, including archived tasks). Unmodified built-in defaults have version 0.
- `POST /boards/{board_name}/statuses` requires board-management permission and `{label, color}`. The server creates a stable key (up to 20 lowercase letters, digits, or hyphens) and returns `{status}` with version 1. Labels are trimmed, unique within the board, and at most 80 characters; colors use six-digit hexadecimal notation. Boards support up to 40 statuses including defaults and archived statuses.
- `PUT /boards/{board_name}/statuses` requires board-management permission and `{order}` listing every status key exactly once in the new order; Done is moved last whatever position was sent. It returns `{statuses}` with task counts omitted.
- `POST /boards/{board_name}/statuses/{key}` accepts `{expected_version, label?, color?, is_active?}`. A stale revision returns 409. Set `is_active: false` to archive; set `true` to restore. Pending, In Progress, and Done cannot be archived. All statuses can be renamed and recolored.
- `DELETE /boards/{board_name}/statuses/{key}` requires board-management permission. Only custom statuses can be deleted, and only while no task uses them; a used status returns 409. Built-in statuses cannot be deleted.

Custom statuses keep tasks open. Only the `done` key completes work; the existing completion and reopen rules still apply. Tasks already using an archived status remain visible and editable, but new assignments to that status are rejected. Board moves reject unavailable destination statuses in strict mode, or reset them to Pending in `reset_incompatible` mode. Responses include `status_definition`; detail responses also expose `can_edit` and the stricter `can_manage_roles` permission.

Work types remain personal and use the existing `/work/activity-types` API. Archiving a work type preserves historical work entries.

---

## Reports

### 1. Get Board Report

-   **Endpoint:** `GET /boards/{board_name}/report`
-   **Description:** Retrieves statistical data for the board (tasks added, completed, missed deadlines, user workload) for a given period.
-   **URL Parameters:**
    -   `board_name` (string, required): The board identifier.
-   **Query Parameters:**
    -   `period` (string, optional): `this_week` (default), `last_week`, `last_7_days`, `this_month`, `last_month`, `last_30_days`, `custom`.
    -   `start_date` (string, optional): Required if period is `custom`. `YYYY-MM-DD`.
    -   `end_date` (string, optional): Required if period is `custom`. `YYYY-MM-DD`.
-   **Permissions:** User must have read access to the board.
-   **Example Response (200 OK):**
    ```json
    {
        "period": { "start": "2025-10-21", "end": "2025-10-27" },
        "summary": {
            "tasks_added": 5,
            "tasks_completed": 3,
            "missed_deadlines": 1
        },
        "user_workload": [
            { "user_id": 1, "user_name": "Admin", "added": 2, "completed": 1 },
            { "user_id": 5, "user_name": "John Doe", "added": 3, "completed": 2 }
        ]
    }
    ```

---

## Comments

### 1. Get Comments for a Task

-   **Endpoint:** `GET /tasks/{task_id}/comments`
-   **Description:** Retrieves all comments for a specific task.
-   **URL Parameters:**
    -   `task_id` (integer, required): The ID of the task.
-   **Permissions:** User must have read access to the task.
-   **Response Example:**
    ```json
    [
        {
            "id": 10,
            "task_id": 124,
            "user_id": 1,
            "comment_text": "Started working on this.",
            "created_at": "2025-10-27 10:00:00",
            "updated_at": "2025-10-27 10:00:00",
            "user_name": "Admin",
            "user_avatar_url": "https://example.com/avatar.jpg",
            "can_manage": true,
            "created_at_formatted": "2 hours ago",
            "created_at_tooltip": "October 27, 2025 10:00 am",
            "is_edited": false
        }
    ]
    ```

### 2. Create a Comment

-   **Endpoint:** `POST /tasks/{task_id}/comments`
-   **Description:** Adds a new comment to a task.
-   **URL Parameters:**
    -   `task_id` (integer, required): The ID of the task to comment on.
-   **Body Parameters:**
    -   `comment_text` (string, required): The text of the comment. Supports `@mention` syntax: `@[Username](UserID)`.
-   **Permissions:** User must have read access to the task.
-   **Example Request:**
    ```json
    {
        "comment_text": "Let me look into this. @[John Doe](5)"
    }
    ```
-   **Example Response (201 Created):**
    ```json
    {
        "comment": {
            "id": 11,
            "task_id": 124,
            "user_id": 1,
            "comment_text": "Let me look into this. @[John Doe](5)",
            "created_at": "2025-10-27 14:00:00",
            "user_name": "Admin",
            "user_avatar_url": "https://example.com/avatar.jpg",
            "can_manage": true,
            "created_at_formatted": "just now",
            "is_edited": false
        }
    }
    ```

### 3. Update a Comment

-   **Endpoint:** `PUT /comments/{id}` or `PATCH /comments/{id}`
-   **Description:** Updates an existing comment.
-   **URL Parameters:**
    -   `id` (integer, required): The ID of the comment to update.
-   **Body Parameters:**
    -   `comment_text` (string, required): The new content of the comment.
-   **Permissions:** User must be the comment author or have administrative privileges.
-   **Example Response (200 OK):**
    ```json
    {
        "comment": {
            "id": 11,
            "task_id": 124,
            "comment_text": "Updated comment content.",
            "updated_at": "2025-10-27 14:05:00"
        }
    }
    ```

### 4. Delete a Comment

-   **Endpoint:** `DELETE /comments/{id}`
-   **Description:** Deletes a comment.
-   **URL Parameters:**
    -   `id` (integer, required): The ID of the comment to delete.
-   **Permissions:** User must be the comment author or have administrative privileges.
-   **Response Example (200 OK):**
    ```json
    { "message": "Deleted" }
    ```
