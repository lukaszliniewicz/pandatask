# Optional work-purpose classification

Pandatask can optionally classify **why work was undertaken**, independently of
**how it was done** and **where its task is organised**.

This is a general-purpose reporting facility for teams, non-profits, small
organisations, consultancies and personal work logs. It does not prescribe
particular programme names, departments or organisational structures.

## The different dimensions

- **Work area** (optional site-wide purpose): the business function, programme,
  service or strategic area that received the benefit of the work. A work area
  may have one level of more specific **subareas**. Example:
  `Customer service / Onboarding` or `Operations / Facilities`.
- **Work type** (existing per-user activity vocabulary): the method of work,
  such as meetings, correspondence, writing, research, software development,
  administration or technical support. A meeting for Customer service belongs
  to that work area, while remaining a meeting as its activity type.
- **Task category, project and board** (existing task organisation): the task's
  operational home. These are local to a board and **are not a substitute for a
  site-wide purpose classification**.
- **Capacity** (existing): paid, volunteer or other.
- **Entry kind** (existing): recorded work versus task-time residual. Residual
  marks the origin of unitemised time, not a purpose or activity type.

The distinction matters: publishing a page is generally an operational or
editorial activity even if the page is served by software; installing updates
is technical maintenance; creating or materially changing application code is
software development. Work types should record the actual activity rather than
the technical context of the task.

## Configuration

In **WordPress Administration → Pandatask → Settings**, under **Feature
settings**:

1. Tick **Enable work areas on work entries**. It is **off by default** on
   installations that have not opted in.
2. Optionally set the **Display name** field from the default *Work area*
   label to any appropriate local term, for example *Department*,
   *Programme* or *Cost centre*.
3. Save the settings. The **Work areas** manager below the settings form on
   the same page lets administrators add top-level areas, add child areas
   and rename, archive or restore them. Historical classification IDs
   remain stable when renamed.

The optional classification can be disabled again without deleting taxonomy
terms or stored entry assignments. Users retain their original work types,
task links, allocations, durations and work-log sharing permissions.

## Logging, retrospective work and residual time

When enabled, the work-entry form displays an optional selector. A work entry
can be classified without linking it to any task or board. Tasks and projects
remain intact. Selecting a work area does **not** change the associated task
category and does not allocate otherwise unallocated hours to a board.

For existing entries, including time recorded against **completed tasks** and
automatic **residual** time, the work-log timeline provides a classification
selector. Classification updates use a separate, audited endpoint that modifies
only the purpose ID and update timestamp. They do **not** reopen tasks or
recalculate actual time. The old category/ID and the new category/ID appear in
the work audit, while the task-time reconciliation remains untouched.

Selecting a **parent** in the report includes work classified directly under
the parent and work classified under its immediate children. A child selection
counts only the child. An unclassified entry is always included in unfiltered
reports. When enabled, personal and consented shared reports include a
top-level work-area breakdown and a detailed subarea breakdown. Both count
residual and taskless work and reconcile to the same total as the selected
work-log report.

Exports can include this dimension. In contrast, task/board/project filtering
still counts only the allocated portion of a split work entry.

## API and access

- `GET /wp-json/pandatask/v1/work/areas`: list feature configuration and
  the current site-wide vocabulary for authenticated users.
- `POST /wp-json/pandatask/v1/work/areas`: create term, admin-only.
- `PATCH /wp-json/pandatask/v1/work/areas/{id}`: update/rename/archive,
  admin-only. Existing terms cannot be reparented because historical parent totals would change.
- `POST /wp-json/pandatask/v1/users/me/work-entries`: optionally set
  `work_area_id` when enabled, including on taskless entries.
- `PATCH /wp-json/pandatask/v1/work-entries/{id}/work-area`: set
  `{"work_area_id": 123}` or `{"work_area_id": null}` to classify or clear
  independently of accounting, subject to work-entry permissions.
- Work-list and report routes accept `work_area_id` as an additional
  selection filter. Task/project/category filters remain independent.

The native MCP implements `work_area_list`, `work_area_create`,
`work_area_update` and `work_classify`; its existing work-log and work-report
operations accept optional `work_area_id`. Admin mutations require site
administrator rights, including the appropriate delegated scope where used.

**Privacy:** whole-log group sharing continues to require user consent and
membership; purpose classification does not independently grant access. The site-wide vocabulary is visible to any authenticated user, even if
no work is classified in that area. Administrators should avoid sensitive or
confidential taxonomy labels.

Site
administrators control the vocabulary, but classification assignments belong
to the work-entry owner under ordinary work-log permissions.

## Data and migration

The additive schema introduces `pandat69_work_areas` and a nullable
`work_area_id` column on `pandat69_work_entries`. There is no destructive
migration or automatic backfill of existing records. Work area IDs are stable;
archiving never deletes historical associations. Historical records can be
classified incrementally using the per-entry selector or the audited MCP/REST
classification operation. **Do not infer purpose from a task category without
review:** similarly named task categories may belong to unrelated boards.

An entry carries one principal purpose classification. If a single event
substantively serves multiple purposes, the initial model favours separate
factually recorded entries rather than arbitrarily splitting its total.
More granular per-allocation purpose accounting would be a separate feature.

## Validation

Run `npm run test:work-log`, `npm run test:native-mcp`,
`npm run typecheck`, `npm run build` and the PHP static checks.
The focused taxonomy test covers opt-in settings, hierarchy constraints,
renaming/archiving and filters; work-entry update tests cover classification
of reconciled residual time without mutating duration or task allocations.
