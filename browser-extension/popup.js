import { apiRequest, browserCall, getSettings, storageGet, storageSet, storageRemove, writableBoards } from './common.js';
import { captureRequest, captureIntent, captureReceipt, pageUrl, restoreDraft, DRAFT_TTL } from './capture-model.js';

import { loadContextCapture, completeContextCapture } from './context-capture.js';
import { clipNoteText } from './note-capture.js';
import { bindPicker } from './destination-picker.js';
import { bindCommands } from './quick-commands.js';

let captureId = new URLSearchParams(globalThis.location?.search || '').get('capture');
let contextCapture = null, draftKey = 'pandataskDraft';
const persistDraft = (draft) => storageSet({ [draftKey]: contextCapture ? { ...contextCapture, draft } : draft });
const clearDraft = () => contextCapture ? persistDraft(null) : storageRemove([draftKey]);

const $ = (id) => document.getElementById(id);
const form = $('capture-form');
const fields = $('capture-fields');
const status = $('status');
const disableFields = (disabled) => { fields.disabled = disabled; $('capture').disabled = disabled; $('discard').disabled = disabled; };
let settings, context, activeTab, selectedText = '', intent = null, ready = false, busy = false;
let writes = Promise.resolve();
let initialTitle = '';
let noteComposer = null, activeKind = 'task', contextModeLocked = false, taskReceipt = null, selectionSnapshot = '';
let connecting = false;
let boards = [], projectGeneration = 0, projectsReady = true;
let boardChoices = [], availableProjects = [], projectsLoading = Promise.resolve();
const boardPicker = bindPicker($('destination-search'), $('board-options'), (id) => {
  $('destination').value = id;
  if (ready) void loadProjects().then(() => { if (!busy && $('success').hidden) return saveDraft(); }).catch((error) => message(error.message, true));
});
const projectPicker = bindPicker($('project-search'), $('project-options'), (id) => {
  $('project').value = id; projectsReady = true; $('project-status').textContent = '';
  if (ready) void saveDraft().catch((error) => message(error.message, true));
});
const message = (text, error = false) => { status.textContent = text; status.classList.toggle('error', error); };
const queue = (action) => {
  const next = writes.then(action);
  writes = next.catch(() => {});
  return next;
};
const snapshot = () => ({
  context, updatedAt: Date.now(), title: $('title').value, note: $('note').value,
  destination: $('destination').value, includeUrl: $('include-url').checked,
  includeSelection: $('include-selection').checked, sourceUrl: pageUrl(activeTab?.url),
  referenceUrl: contextCapture?.referenceUrl || '',
  sourceTitle: activeTab?.title || '', selectedText, intent,
  deadline: $('deadline').value, priority: Number($('priority').value), projectId: $('project').value,
});
const saveDraft = () => queue(() => persistDraft(snapshot()));
const showSuccess = (receipt, draft) => {
  taskReceipt = receipt;
  commands.close({ restoreFocus: false });
  form.hidden = true;
  $('draft-status').hidden = true;
  $('success').hidden = false;
  $('receipt').textContent = `“${receipt.name || draft.title.trim()}” · Task #${receipt.id}`;
  $('open-task').hidden = !receipt.url;
  if (receipt.url) $('open-task').href = receipt.url;
};


function projectChoices(projects) {
  const byId = new Map(projects.map((project) => [String(project.id), project]));
  return projects.map((project) => {
    const path = [project.name], seen = new Set([String(project.id)]);
    let parent = byId.get(String(project.parent_project_id));
    while (parent && !seen.has(String(parent.id))) {
      seen.add(String(parent.id)); path.unshift(parent.name);
      parent = byId.get(String(parent.parent_project_id));
    }
    return { id: String(project.id), label: path.join(' › ') };
  });
}
function loadProjects(projectId = '') {
  projectsLoading = fetchProjects(projectId);
  return projectsLoading;
}
async function fetchProjects(projectId) {
  const generation = ++projectGeneration;
  const board = $('destination').value;
  const isBoard = Boolean(board && board !== 'inbox');
  $('deadline-help').hidden = isBoard;
  $('project-section').hidden = !isBoard;
  $('project').value = projectId;
  projectsReady = !projectId;
  $('retry-projects').hidden = true;
  $('project-search').disabled = true;
  availableProjects = [{ id: '', label: 'No project' }];
  projectPicker.setOptions(availableProjects, '');
  if (!isBoard) { $('project').value = ''; projectsReady = true; return; }
  $('project-status').textContent = 'Loading projects…';
  try {
    const payload = await apiRequest(settings, `/boards/${encodeURIComponent(board)}/projects?private_only=true`);
    if (generation !== projectGeneration) return;
    const projects = payload.projects;
    if (!Array.isArray(projects) || projects.some((project) => !project || !Number.isSafeInteger(Number(project.id)) || Number(project.id) <= 0 || typeof project.name !== 'string')) throw new Error('The site returned an invalid project list.');
    const choices = [{ id: '', label: 'No project' }, ...projectChoices(projects.filter((project) => project.board_name === board))];
    availableProjects = choices;
    const available = choices.some((choice) => choice.id === projectId);
    projectPicker.setOptions(choices, available ? projectId : '');
    // Keep an unavailable saved ID in the draft until the user replaces it.
    $('project').value = projectId;
    projectsReady = available;
    $('project-search').disabled = false;
    $('project-status').textContent = available ? '' : 'The saved project is no longer available. Choose a project or No project.';
    if (!available) $('task-details').open = true;
  } catch {
    if (generation !== projectGeneration) return;
    $('project-status').textContent = projectId ? 'Could not verify your saved project. Retry or choose No project.' : 'Projects could not be loaded. You can capture to this board without a project.';
    // Offer an explicit escape from a stale project while keeping server data untrusted.
    $('project-search').disabled = false;
    $('retry-projects').hidden = false;
    if (projectId) $('task-details').open = true;
  }
}
$('retry-projects').addEventListener('click', () => { if (!busy) void loadProjects($('project').value); });

async function connect() {
  if (connecting) return;
  connecting = true;
  ready = false;
  disableFields(true);
  $('retry').hidden = true;
  $('connection').textContent = 'Connecting…';
  try {
    settings = await getSettings();
    if (!settings.siteUrl) {
      $('connection').textContent = 'Connect your Pandatask site to start capturing.';
      message('Open Settings to connect with your WordPress Application Password.');
      return;
    }
    boards = writableBoards(await apiRequest(settings, '/users/me/boards'));
    $('destination').replaceChildren(new Option('My Inbox — triage later', 'inbox'));
    if (boards.length) {
      const group = document.createElement('optgroup');
      group.label = 'Save directly to a board';
      for (const board of boards) group.append(new Option(board.name, board.id));
      $('destination').append(group);
    }
    boardChoices = [{ id: 'inbox', label: 'My Inbox — triage later' }, ...boards.map((board) => ({ id: board.id, label: board.name }))];
    const scope = [settings.siteUrl, settings.username, pageUrl(activeTab?.url)];
    if (captureId !== null) scope.push(captureId);
    context = JSON.stringify(scope);
    const stored = (await storageGet([draftKey]))[draftKey];
    const saved = contextCapture ? stored?.draft : stored;
    if (saved && Date.now() - saved.updatedAt >= DRAFT_TTL) await clearDraft();
    const draft = restoreDraft(saved, context);
    if (draft) {
      $('title').value = draft.title;
      $('note').value = draft.note;
      $('deadline').value = draft.deadline || '';
      $('priority').value = String(draft.priority || 5);
      $('project').value = draft.projectId || '';
      $('task-details').open = Boolean(draft.deadline || draft.projectId || (draft.priority && draft.priority !== 5));
      $('include-url').checked = draft.includeUrl;
      $('include-selection').checked = draft.includeSelection;
      selectedText = draft.selectedText || '';
      intent = draft.intent || null;
      $('destination').value = draft.destination;
      if (!$('destination').value) {
        $('destination').value = 'inbox';
        message('The saved board is no longer available. Choose a destination before capturing.');
      } else message(draft.receipt ? 'Capture confirmed.' : 'Your draft has been restored.');
      if (draft.receipt) showSuccess(draft.receipt, draft);
    } else { intent = null; message(''); }
    boardPicker.setOptions(boardChoices, $('destination').value);
    await loadProjects($('project').value);
    updateSource();
    $('connection').textContent = `${settings.username} · ${new URL(settings.siteUrl).host}`;
    disableFields(false);
    ready = true;
  } catch (error) {
    $('connection').textContent = 'Connection unavailable';
    message(error.message || 'Could not connect.', true);
    $('retry').hidden = false;
  } finally { connecting = false; }
}

function updateSource() {
  const page = pageUrl(activeTab?.url), reference = pageUrl(contextCapture?.referenceUrl);
  const url = reference || page;
  $('include-url').disabled = !url;
  $('source-url').textContent = url || 'This page has no capturable web link. You can still create a task.';
  $('task-reference-context').hidden = !reference || !page || reference === page;
  $('task-reference-context').textContent = `Source page also kept in the task: ${page}`;
  $('selection-section').hidden = !selectedText.trim();
  $('selection-summary').textContent = `Preview selection · ${[...selectedText].length.toLocaleString()} characters`;
  $('selection-preview').textContent = selectedText;
}

async function resetDraft() {
  if (busy || !ready) return;
  busy = true;
  commands.close({ restoreFocus: false });
  disableFields(true);
  try {
    await queue(clearDraft);
    intent = null; taskReceipt = null;
    $('title').value = initialTitle;
    $('note').value = '';
    $('destination').value = 'inbox';
    boardPicker.select('inbox');
    $('deadline').value = ''; $('priority').value = '5';
    $('task-details').open = false;
    await loadProjects();
    $('include-url').checked = true;
    $('include-selection').checked = true;
    form.hidden = false;
    $('draft-status').hidden = false;
    $('success').hidden = true;
    message('Ready for a fresh capture.');
  } catch (error) { message(error.message, true); }
  finally { busy = false; disableFields(false); if (!form.hidden) $('title').focus(); }
}

$('settings').addEventListener('click', () => browserCall('runtime', 'openOptionsPage').catch((error) => message(error.message, true)));
$('retry').addEventListener('click', () => { if (!busy) void connect().then(() => showCaptureKind(activeKind)); });
$('discard').addEventListener('click', resetDraft);
$('another').addEventListener('click', resetDraft);
form.addEventListener('input', () => {
  if (ready && !busy) void saveDraft().then(() => { $('draft-status').textContent = 'Draft saved locally · expires after 24 hours.'; }, () => {
    $('draft-status').textContent = 'Draft could not be saved. Keep this popup open.';
  });
});
form.addEventListener('submit', async (event) => {
  event.preventDefault();
  if (busy || !ready) return;
  if (commands.isOpen) { message('Choose a command value or press Escape before capturing.', true); return; }
  busy = true;
  disableFields(true);
  message('Capturing…');
  let receipt;
  try {
    if (!projectsReady) throw new Error('Choose a project or No project before capturing.');
    const draft = snapshot();
    const request = captureRequest(draft);
    intent = captureIntent(intent, request);
    // Persist the retry key before sending: closing the popup must not lose it.
    draft.intent = intent;
    await queue(() => persistDraft(draft));
    const payload = await apiRequest(settings, request.path, { method: 'POST', body: request.body, idempotencyKey: intent.key });
    receipt = captureReceipt(payload, settings.siteUrl);
    showSuccess(receipt, draft);
    await queue(() => persistDraft({ ...draft, receipt, updatedAt: Date.now() }));
    await completeContextCapture(captureId);
    message('Saved to Pandatask.');
  } catch (error) {
    message(receipt ? 'Task was captured, but its receipt or menu state could not be kept locally. Check Pandatask before capturing again.' : error.message || 'Capture failed. Your draft is kept.', true);
  } finally { busy = false; disableFields(false); }
});

const commands = bindCommands({
  editors: [$('title'), $('note')], panel: $('command-panel'), input: $('command-query'), list: $('command-options'), hint: $('command-hint'),
  canOpen: () => ready && !busy && !form.hidden,
  needsBoard: () => !$('destination').value || $('destination').value === 'inbox',
  options: async (mode, boardRequired) => {
    if (mode === 'priority') return [{ id: '2', label: 'Low' }, { id: '5', label: 'Normal' }, { id: '8', label: 'High' }, { id: '10', label: 'Urgent' }];
    if (mode === 'board') return boardChoices.filter((board) => !boardRequired || board.id !== 'inbox');
    await projectsLoading;
    return availableProjects;
  },
  apply: async (mode, id) => {
    if (mode === 'board') {
      const changed = $('destination').value !== id;
      $('destination').value = id; boardPicker.select(id); if (changed) await loadProjects();
    } else {
      $('task-details').open = true;
      if (mode === 'project') { $('project').value = id; projectPicker.select(id); projectsReady = true; $('project-status').textContent = ''; }
      else $(mode).value = id;
    }
    await saveDraft();
    $('draft-status').textContent = 'Draft saved locally · expires after 24 hours.';
  },
});
form.addEventListener('keydown', (event) => {
  if (event.key === 'Enter' && (event.ctrlKey || event.metaKey) && !event.isComposing) {
    event.preventDefault();
    if (ready && !busy && !commands.isOpen) form.requestSubmit();
  }
});

function renderCaptureKind(kind) {
  activeKind = kind;
  const note = kind === 'note';
  $('capture-kind').hidden = contextModeLocked;
  $('capture-heading').textContent = contextModeLocked ? (note ? 'Keep a note' : 'Create a task') : 'Quick Capture';
  form.hidden = note || Boolean(taskReceipt);
  $('draft-status').hidden = note || Boolean(taskReceipt);
  $('success').hidden = note || !taskReceipt;
  $('note-mode').hidden = !note;
  $('capture-task-mode').setAttribute('aria-pressed', String(!note));
  $('capture-note-mode').setAttribute('aria-pressed', String(note));
}

async function showCaptureKind(kind) {
  if (busy || noteComposer?.busy) return;
  if (kind !== 'note') {
    try { await noteComposer?.flush(); }
    catch { message('Your note could not be kept. Keep this popup open until draft storage works.', true); return; }
    noteComposer?.closeCommands(); renderCaptureKind('task');
    if (ready && !form.hidden) $('title').focus();
    return;
  }
  commands.close({ restoreFocus: false });
  renderCaptureKind('note');
  if (!ready || !settings?.siteUrl) return;
  try {
    if (!noteComposer) {
      const { createNoteComposer } = await import('./note-composer.js');
      noteComposer = createNoteComposer({ settings, boards, source: {
        sourceUrl: pageUrl(activeTab?.url), sourceTitle: activeTab?.title || '', selectedText: selectionSnapshot,
        referenceUrl: contextCapture?.referenceUrl || '', frameUrl: contextCapture?.frameUrl || '', selectionTruncated: contextCapture?.selectionTruncated || false,
        tabId: activeTab?.id, windowId: activeTab?.windowId,
        contextCaptureId: captureId, confirmedReceipt: contextCapture?.noteReceipt || null,
        capturedAt: new Date(contextCapture?.createdAt || Date.now()).toISOString().replace(/\.\d{3}Z$/, 'Z'),
      } });
    }
    message(''); noteComposer.focus();
  } catch (error) { message(error.message || 'Note capture could not be opened.', true); }
}
$('capture-note-mode').addEventListener('click', () => { void showCaptureKind('note'); });
$('capture-task-mode').addEventListener('click', () => { void showCaptureKind('task'); });

let sourceAvailable = captureId === null;
try {
  if (captureId === null) {
    [activeTab] = await browserCall('tabs', 'query', { active: true, currentWindow: true });
    if (activeTab?.id != null) {
      sourceAvailable = false;
      const staged = await browserCall('runtime', 'sendMessage', { type: 'pandatask.captureContext', tabId: activeTab.id, sourceUrl: pageUrl(activeTab.url) });
      if (staged?.error) { sourceAvailable = false; throw new Error(staged.error); }
      captureId = staged?.captureId || null;
      sourceAvailable = true;
    }
  }
  if (captureId !== null) {
    sourceAvailable = false;
    const captured = await loadContextCapture(captureId);
    draftKey = captured.key;
    contextCapture = captured.record;
    activeTab = { ...activeTab, title: contextCapture.sourceTitle, url: contextCapture.sourceUrl };
    if (Number.isSafeInteger(contextCapture.tabId)) activeTab.id = contextCapture.tabId;
    if (Number.isSafeInteger(contextCapture.windowId)) activeTab.windowId = contextCapture.windowId;
    selectedText = contextCapture.selectedText;
    sourceAvailable = true;
    if (contextCapture.selectionTruncated) {
      $('page-warning').textContent = 'Selection limited to the first 20,000 characters.';
      $('page-warning').hidden = false;
    }
  }
  initialTitle = clipNoteText(activeTab?.title || '', 255);
  if (captureId === null && activeTab?.id != null && pageUrl(activeTab.url)) {
    try {
      const result = await browserCall('scripting', 'executeScript', { target: { tabId: activeTab.id },
        func: () => globalThis.getSelection?.().toString() || '' });
      selectedText = String(result?.[0]?.result || '');
      if ([...selectedText].length > 20000) {
        selectedText = clipNoteText(selectedText, 20000);
        $('page-warning').textContent = 'Selection limited to the first 20,000 characters.';
        $('page-warning').hidden = false;
      }
      if (selectedText.trim()) initialTitle = clipNoteText(selectedText.trim().split(/\n/)[0], 255);
    } catch {
      $('page-warning').textContent = 'This page blocks text selection capture. You can still save its link or write a task.';
      $('page-warning').hidden = false;
    }
  }
} catch (error) {
  $('page-warning').textContent = !sourceAvailable || captureId !== null ? error.message : 'The current page is unavailable. You can still write a task.';
  $('page-warning').hidden = false;
}
if (captureId !== null && selectedText.trim()) initialTitle = clipNoteText(selectedText.trim().split(/\n/)[0], 255);
$('title').value = initialTitle;
selectionSnapshot = selectedText;
contextModeLocked = ['task', 'note'].includes(contextCapture?.captureKind);
renderCaptureKind(contextCapture?.captureKind === 'note' ? 'note' : 'task');
updateSource();
if (sourceAvailable) await connect();
else $('connection').textContent = 'Capture context unavailable';
if (activeKind === 'note' && ready) await showCaptureKind('note');
else if (ready && !form.hidden && document.activeElement === document.body) { $('title').focus(); $('title').setSelectionRange($('title').value.length, $('title').value.length); }
