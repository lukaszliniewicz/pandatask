import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { execFileSync } from "node:child_process";
import test from "node:test";
import { descriptionToPlainText, generateGCalUrl, taskCalendarIcsUrl } from "../src/calendarExportModel.mjs";
import { TASK_LIST_FIELDS } from "../src/taskCollectionFields.mjs";
import { createTaskFormDefaults } from "../src/taskFormModel.mjs";

test("list projection keeps collection metadata without full descriptions or checklists", () => {
  const source = readFileSync(
    new URL("../src/Http/Rest/V1/Support/RequestHelper.php", import.meta.url),
    "utf8",
  );
  const fieldList = source
    .split("public static function taskCollectionFields()")[1]
    .split(");")[0];
  const allowed = [...fieldList.matchAll(/'([a-z_]+)'/g)].map(
    (match) => match[1],
  );
  assert.deepEqual(
    TASK_LIST_FIELDS,
    allowed.filter((field) => !["description", "description_rendered", "checklist"].includes(field)),
  );
  assert.equal(new Set(TASK_LIST_FIELDS).size, TASK_LIST_FIELDS.length);
  assert.ok(TASK_LIST_FIELDS.includes("has_description"));
  assert.ok(TASK_LIST_FIELDS.includes("checklist_total"));
});

test("omitting rendered HTML preserves authoring input", () => {
  const description = "<h2>Working brief</h2><p>Keep this exact content.</p>";
  const task = {
    id: 1,
    name: "A task",
    board_name: "user_8",
    description,
    deadline: "2027-01-12",
    assigned_users: [],
    supervisor_users: [],
  };
  assert.equal(new URL(generateGCalUrl(task)).searchParams.get("details"), "Working brief\nKeep this exact content.");
  assert.equal(
    createTaskFormDefaults({
      task,
      boardName: "user_8",
      currentUser: { id: 8 },
    }).description,
    description,
  );
});

test("calendar export plain text matches the server conversion and keeps breaks", () => {
  const html = "<h2>Working brief</h2><p>One, two; three.</p><ul><li>First point</li><li>Second point</li></ul>";
  assert.equal(
    descriptionToPlainText(html),
    "Working brief\nOne, two; three.\n- First point\n- Second point",
  );
  const task = {
    id: 42,
    name: "Prepare newsletter, final draft",
    description: html,
    deadline: "2026-12-15",
    start_date: "2026-12-12",
    frontend_url: "https://example.test/tasks/?open_task=42",
  };
  const url = new URL(generateGCalUrl(task));
  assert.equal(url.searchParams.get("dates"), "20261212/20261216");
  assert.equal(
    url.searchParams.get("details"),
    "Working brief\nOne, two; three.\n- First point\n- Second point\n\nhttps://example.test/tasks/?open_task=42",
  );
  const diagram = descriptionToPlainText(
    '<p>Before</p><figure class="iarf-mermaid"><strong class="iarf-mermaid-title">Review flow</strong><pre><code>flowchart LR\nA --&gt; B</code></pre></figure><p>After</p>',
  );
  assert.equal(diagram, "Before\n[Diagram: Review flow]\nAfter");
});

test("the calendar download address carries the task in the route only", () => {
  assert.equal(
    taskCalendarIcsUrl(42, "https://example.test/wp-json/pandatask/v1/", "nonce123"),
    "https://example.test/wp-json/pandatask/v1/tasks/42/calendar?_wpnonce=nonce123",
  );
  assert.equal(taskCalendarIcsUrl(42, "", ""), "tasks/42/calendar");
  assert.equal(taskCalendarIcsUrl(0, "https://example.test/wp-json/pandatask/v1/", "x"), null);
});

test("the calendar download address works with a plain-permalink REST root", () => {
  // Pretty permalinks: the route is a path segment and the nonce is the
  // only query parameter, with no trailing slash duplication.
  assert.equal(
    taskCalendarIcsUrl(42, "https://example.test/wp-json/pandatask/v1", "nonce123"),
    "https://example.test/wp-json/pandatask/v1/tasks/42/calendar?_wpnonce=nonce123",
  );
  assert.equal(
    taskCalendarIcsUrl(42, "https://example.test/wp-json/pandatask/v1/", ""),
    "https://example.test/wp-json/pandatask/v1/tasks/42/calendar",
  );
  // Plain permalinks: the REST root is ?rest_route=..., so the route
  // continues that value and the nonce joins with &, never a second ?.
  assert.equal(
    taskCalendarIcsUrl(42, "https://example.test/?rest_route=/pandatask/v1/", "nonce123"),
    "https://example.test/?rest_route=/pandatask/v1/tasks/42/calendar&_wpnonce=nonce123",
  );
  assert.equal(
    taskCalendarIcsUrl(42, "https://example.test/?rest_route=/pandatask/v1", ""),
    "https://example.test/?rest_route=/pandatask/v1/tasks/42/calendar",
  );
  assert.equal(
    taskCalendarIcsUrl(42, "?rest_route=/pandatask/v1/", "nonce123"),
    "?rest_route=/pandatask/v1/tasks/42/calendar&_wpnonce=nonce123",
  );
  const plain = taskCalendarIcsUrl(
    42,
    "https://example.test/?rest_route=/pandatask/v1/",
    "nonce&123",
  );
  assert.equal((plain.match(/\?/g) || []).length, 1);
  assert.equal(new URL(plain).searchParams.get("rest_route"), "/pandatask/v1/tasks/42/calendar");
  assert.equal(new URL(plain).searchParams.get("_wpnonce"), "nonce&123");
});

test("the actual REST projection and default-response fixture remains compatible", () => {
  const output = execFileSync("php", ["tests/visible-tasks-rest.php"], {
    cwd: new URL("..", import.meta.url),
    encoding: "utf8",
  });
  assert.match(output, /passed/i);
});
