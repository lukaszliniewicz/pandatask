import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { getBoardTabs } from '../src/boardTabs.mjs';
import { captureSourceLabel } from '../src/inboxModel.mjs';
import { serializeCompletionWorkItems } from '../src/components/work/completionWorkModel.mjs';
import {
  flattenInboxPages,
  getInboxNextPageParam,
} from '../src/inboxModel.mjs';

const repoRoot = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const read = relativePath => fs.readFileSync(path.join(repoRoot, relativePath), 'utf8');

test('personal Inbox is a dedicated user-board surface, not a duplicate task list', () => {
  assert.equal(getBoardTabs(false).some(tab => tab.id === 'inbox'), false);
  assert.equal(getBoardTabs(true).some(tab => tab.id === 'inbox'), true);
  const repository = read('src/Infrastructure/Persistence/TaskRepository.php');
  assert.match(repository, /AND \(t\.inbox_state IS NULL OR t\.status = 'done'\)/);
  assert.match(repository, /findInboxForOwner/);
  assert.match(repository, /'any'/);
});

test('Inbox provenance and lifecycle lineage are protected behind dedicated APIs', () => {
  const schema = read('src/Http/Rest/V1/Support/SchemaProvider.php');
  const normalizer = read('src/Http/Rest/V1/Support/TaskInputNormalizer.php');
  for (const field of ['inbox_state', 'capture_source', 'capture_url', 'follow_up_of_task_id']) {
    assert.doesNotMatch(schema, new RegExp(`['\"]${field}['\"]\\s*=>`));
    assert.doesNotMatch(normalizer, new RegExp(`array_key_exists\\( ['\"]${field}['\"]`));
  }
  const inboxRoutes = read('src/Http/Rest/V1/InboxRouteRegistrar.php');
  const inboxService = read('src/Application/Task/InboxService.php');
  const lifecycleRoutes = read('src/Http/Rest/V1/TaskLifecycleRouteRegistrar.php');
  assert.match(inboxRoutes, /\/users\/me\/inbox/);
  assert.match(inboxRoutes, /inbox-state/);
  assert.match(inboxService, /createTask\(\s*\$data,\s*array\(\s*'actor_id'\s*=>\s*\(int\) \$actor_id,\s*'creator_id'\s*=>\s*\(int\) \$owner_user_id/s);
  assert.match(lifecycleRoutes, /move-preview/);
  assert.match(lifecycleRoutes, /\/reopen/);
  assert.match(lifecycleRoutes, /follow-ups/);
});

test('cross-board move is previewable, preserves identity, and refreshes only open occurrence snapshots', () => {
  const moveService = read('src/Application/Task/TaskMoveService.php');
  const mutation = read('src/Application/Task/TaskMutationService.php');
  const occurrence = read('src/Infrastructure/Persistence/WorkOccurrenceRepository.php');
  assert.match(moveService, /strict.*reset_incompatible/s);
  assert.match(moveService, /'task_id', 'history', 'comments', 'attachments', 'work'/);
  assert.match(moveService, /canWriteBoard/);
  assert.match(moveService, /move_or_detach_subtasks_first/);
  assert.match(mutation, /refreshOpenSnapshot/);
  assert.match(occurrence, /array\( 'id' => \(int\) \$occurrence_id, 'state' => 'open' \)/);
});

test('reopen, follow-up task, and post-completion work remain distinct lifecycle operations', () => {
  const mutation = read('src/Application/Task/TaskMutationService.php');
  const lifecycle = read('src/Http/Rest/V1/TaskLifecycleRouteHandler.php');
  const work = read('src/Application/Work/WorkEntryService.php');
  assert.match(mutation, /pandatask_reopen_required/);
  assert.match(mutation, /pandatask_completion_required/);
  assert.match(mutation, /'reopen' === \$lifecycle_operation/);
  assert.match(lifecycle, /follow_up_created/);
  assert.match(lifecycle, /follow_up_of_task_id/);
  const taskService = read('src/Application/Task/TaskService.php');
  assert.match(taskService, /protectFollowUpSourceForViewer/);
  assert.match(taskService, /follow_up_source_restricted/);
  assert.match(taskService, /follow_up_of_task_name = null/);
  assert.match(work, /post_completion_requires_done_task/);
  assert.match(work, /'occurrence_id'\s*=>\s*\$occurrence && 'post_completion' !== \$allocation_context \? \(int\) \$occurrence->id : null/);
});

test('itemised completion refuses to exceed the still-unlogged actual time', () => {
  const good = serializeCompletionWorkItems(
    [{ minutes: 30, activity_type: 'research', capacity: 'paid' }],
    1800,
  );
  assert.deepEqual(good, [{ duration_seconds: 1800, activity_type: 'research', capacity: 'paid' }]);
  assert.throws(
    () => serializeCompletionWorkItems([{ minutes: 31, activity_type: 'research' }], 1800),
    /cannot exceed/i,
  );
  assert.throws(
    () => serializeCompletionWorkItems([{ minutes: 15, activity_type: '' }], 1800),
    /work type/i,
  );
  const timeService = read('src/Application/Work/TaskTimeService.php');
  assert.match(timeService, /pandatask_itemised_time_exceeds_remaining/);
  assert.match(timeService, /completion_item_created/);
});

test('database schema persists Inbox delegation, follow-up lineage, and work allocation context', () => {
  const lifecycle = read('src/Infrastructure/Setup/DatabaseLifecycle.php');
	assert.match(lifecycle, /DB_VERSION = '1\.0\.35'/);
  assert.match(lifecycle, /follow_up_of_task_id/);
  assert.match(lifecycle, /inbox_delegates/);
  assert.match(lifecycle, /allocation_context VARCHAR\(32\) NOT NULL DEFAULT 'occurrence'/);
  assert.match(lifecycle, /board_inbox_created/);
});

test('status=all is explicit across MCP and REST while omitted board status remains actionable-only', () => {
    const nativeTools = read('src/Mcp/DirectTools.php');
    const catalog = JSON.parse(read('src/Mcp/catalog.json'));
    const handler = read('src/Http/Rest/V1/TaskRouteHandler.php');
    assert.match(nativeTools, /\$query\['status_filter'\] = \$input\['status'\] \?\? 'open'/);
    const status = catalog.tools.find((tool) => tool.name === 'task_list').inputSchema.properties.status;
    assert.equal(status.default, 'open');
    assert.ok(status.anyOf.some((schema) => schema.enum?.includes('all')));
  assert.match(handler, /\$status_filter\s*=\s*\$params\['status_filter'\] \?\? 'open'/);
  assert.match(handler, /if \( 'all' === \$status_filter \) \{\s*\$status_filter = '';/s);
});

test('browser extension remains a thin generic capture client', () => {
  const manifest = JSON.parse(read('browser-extension/manifest.json'));
  const popup = read('browser-extension/popup.js');
  const capture = read('browser-extension/capture-model.js');
  assert.equal(manifest.manifest_version, 3);
  assert.ok(manifest.permissions.includes('storage'));
  assert.match(capture, /\/users\/me\/inbox/);
  assert.match(popup, /\/users\/me\/boards/);
  assert.match(capture, /\/boards\/\$\{encodeURIComponent\(draft\.destination\)\}\/tasks/);
  assert.doesNotMatch(popup + capture, /follow_up_of_task_id|inbox_state|allocation_context/);
});

test('Inbox pages flatten and follow server pagination metadata', () => {
  assert.deepEqual(
    flattenInboxPages([
      { tasks: [{ id: 1 }, { id: 2 }] },
      { tasks: [] },
      { tasks: [{ id: 3 }] },
    ]),
    [{ id: 1 }, { id: 2 }, { id: 3 }],
  );
  assert.equal(
    getInboxNextPageParam({
      pagination: { has_more: true, next_offset: 200 },
    }),
    200,
  );
  assert.equal(
    getInboxNextPageParam({
      pagination: { has_more: false, next_offset: null },
    }),
    undefined,
  );
  assert.equal(
    getInboxNextPageParam({
      pagination: { has_more: true, next_offset: null },
    }),
    undefined,
  );
});

test('Inbox UI wires paginated reads and visible triage failures', () => {
  const hook = read('src/hooks/useInbox.js');
  const view = read('src/components/InboxView.jsx');
  assert.match(hook, /useInfiniteQuery/);
  assert.match(hook, /getNextPageParam: getInboxNextPageParam/);
  assert.match(hook, /offset: pageParam/);
  assert.match(view, /fetchNextPage/);
  assert.match(view, /setState\.mutateAsync/);
  assert.match(view, /Could not update inbox item\./);
});

test('Inbox asks for open items and completion, filing and reopening refresh it without losing focus', () => {
  const view = read('src/components/InboxView.jsx');
  const hook = read('src/hooks/useInbox.js');
  const mutations = read('src/hooks/useTaskMutations.js');
  const completion = read('src/context/CompletionContext.jsx');
  const modal = read('src/components/Modal.jsx');
  const directTools = read('src/Mcp/DirectTools.php');
  const catalog = JSON.parse(read('src/Mcp/catalog.json'));
  assert.match(view, /status: 'open'/);
  assert.match(view, /data-task-id=\{task\.id\}/);
  assert.match(view, /_n\( '%d open item', '%d open items'/);
  assert.match(view, /No open items\. New captures will appear here\./);
  assert.match(hook, /queryFilters = \{ status: 'open', \.\.\.filters \}/);
  assert.equal((mutations.match(/queryKeys\.inbox\.all\(\)/g) || []).length, 4, 'update, complete, reopen and delete refresh the inbox');
  assert.match(completion, /pandat69-inbox-item-title/);
  assert.match(modal, /pickNeighbour/);
  assert.match(modal, /\[data-task-id\]/);
  assert.match(directTools, /'status' => \$input\['status'\] \?\? 'open'/);
  const inboxStatus = catalog.tools.find((tool) => tool.name === 'inbox_list').inputSchema.properties.status;
  assert.equal(inboxStatus.default, 'open');
  assert.ok(inboxStatus.anyOf.some((schema) => schema.enum?.includes('all')));
});

test( 'capture sources read as the D3 names while stored values stay as they are', () => {
	assert.equal( captureSourceLabel( 'quick_capture' ), 'Quick add' );
	assert.equal( captureSourceLabel( 'pandatask_quick_add' ), 'Quick add' );
	assert.equal( captureSourceLabel( 'mcp' ), 'AI assistant' );
	assert.equal( captureSourceLabel( 'browser_extension' ), 'Browser extension' );
	assert.equal( captureSourceLabel( 'desktop' ), 'Desktop app' );
	assert.equal( captureSourceLabel( 'email' ), 'Email' );
	assert.equal( captureSourceLabel( 'some_new_source' ), 'Some new source' );
	const desktopSource = read( 'src/components/notes/NoteDesktopSource.jsx' );
	assert.match( desktopSource, /__\( 'Computer', 'pandatask' \), source\.locator\?\.client_name/ );
	assert.match( desktopSource, /const computer = typeof source\.locator\?\.client_name === 'string'/ );
	assert.match( desktopSource, /if \(!observation && !computer\) return null/ );
	assert.match( desktopSource, /\{observation && <p>/ );
	assert.match( desktopSource, /\.\.\.\(observation \? \[/ );
} );
