import { mount } from 'svelte';
import App from '../src/App.svelte';
import Toolbar from '../src/Toolbar.svelte';
import '../src/app.css';
import { joinWindows } from './join-windows';
import type { AudioRecordingStatus, CaptureApi, CaptureReceipt, CaptureDestination, CaptureSummary, ConnectionProfile, DeliveryStatus, OrdinaryDraft, CapturePreferences, PendingAnnotationIntent } from '../src/lib/types';

let mode = 'normal';
let quickCaptureListener: (() => void) | null = null;
let nativeFocusListener: ((focused: boolean) => void) | null = null;
let plainOpenPending = false;
let pendingShortcut: string | null = null;
let passage: { captureId: string; fate: 'saved' | 'undone' | 'moved' } | null = null;
const selectionExample = new URLSearchParams(location.search).get('selection') ?? 'empty';
const normalSize = new URLSearchParams(location.search).get('size') === 'minimum' ? [352, 252] : [440, 480];
let expandedSize = normalSize;
let markedPicture: Uint8Array | null = null;

/** A made-up page, the size the fixture's screenshot claims to be. */
async function examplePicture(): Promise<ArrayBuffer> {
  const page = new OffscreenCanvas(1200, 720);
  const pen = page.getContext('2d')!;
  pen.fillStyle = '#f7f6f3';
  pen.fillRect(0, 0, 1200, 720);
  pen.fillStyle = '#24424f';
  pen.fillRect(0, 0, 1200, 64);
  pen.fillRect(860, 560, 200, 48);
  pen.fillStyle = '#ffffff';
  pen.font = '600 22px sans-serif';
  pen.fillText('Example membership page', 32, 40);
  pen.fillText('Renew', 930, 591);
  pen.fillStyle = '#2b2b2b';
  pen.font = '20px sans-serif';
  ['Name: Jan Example', 'Membership number: 0000-1234', 'Renewal date: 31 January', 'Status: waiting for a decision'].forEach((line, index) => pen.fillText(line, 60, 150 + index * 46));
  return (await page.convertToBlob({ type: 'image/png' })).arrayBuffer();
}
let draft: OrdinaryDraft = { draftId: crypto.randomUUID(), revision: 0, text: '', pasteHint: null };
let audio: AudioRecordingStatus = { state: 'idle', elapsedMs: 0 };
let recordingStarted = 0;
let annotation: PendingAnnotationIntent | null = null;
let preferences: CapturePreferences = { version: 1, alwaysOnTop: true, startHiddenWhenAutostarted: false, rememberExpandedSize: true, expandedWidth: 380, expandedHeight: 420 };
// The Svelte fixture may pass reactive hint objects; clone their JSON wire
// representation just as native IPC does, rather than cloning a browser Proxy.
const draftSnapshot = (): OrdinaryDraft => JSON.parse(JSON.stringify(draft)) as OrdinaryDraft;
const receipts: CaptureReceipt[] = [];
const examples = new Map<string, CaptureSummary>();
// Three passages from one article and a thought of one's own, on request.
if (new URLSearchParams(location.search).has('recent')) {
  const article = { key: 'https://journal.example.org/articles/whose-memory', title: 'Whose memory is it? Groups, dreams and the social unconscious' };
  [
    ['“The dream belongs to the matrix before it belongs to the dreamer, and is told there for the first time.”', article],
    ['Ring the printer about the folded programme before Thursday.', null],
    ['“A group remembers what none of its members can say alone.”', article],
    [null, null],
    ['“She arrived late, and nobody mentioned it.” This is the move I missed in the seminar.', article],
  ].forEach(([beginning, source], index) => {
    const captureId = crypto.randomUUID();
    receipts.push({ captureId, createdAtMs: Date.now() - index * 7 * 3_600_000, deliveryState: 'pending', idempotencyKey: `example:${index}` });
    examples.set(captureId, { captureId, beginning, source } as CaptureSummary);
  });
}
const texts = new Map<string, string>();
const profiles: ConnectionProfile[] = [];
const destinations = new Map<string, CaptureDestination>();
let activeProfile: ConnectionProfile | null = null;
let lifecycle: ((kind: 'hide' | 'quit' | 'close') => void) | null = null;
const panelRoot = document.querySelector<HTMLElement>('#panel')!;
function resizeFixture() {
  const [toolbarWidth, toolbarHeight] = [600, 40];
  const style = document.documentElement.style;
  style.setProperty('--fixture-toolbar-height', `${toolbarHeight}px`);
  style.setProperty('--fixture-width', `${expandedSize[0]}px`);
  style.setProperty('--fixture-height', `${expandedSize[1]}px`);
  const size = panelRoot.hidden ? [toolbarWidth, toolbarHeight] : [Math.max(toolbarWidth, expandedSize[0]), toolbarHeight + 8 + expandedSize[1]];
  if (window.parent !== window) window.parent.postMessage({ resize: size }, location.origin);
}
const report = (receipt: string) => {
  if (window.parent === window) document.querySelector('#fixture-result')!.textContent = receipt;
  else window.parent.postMessage({ receipt }, location.origin);
};
for (const button of document.querySelectorAll<HTMLButtonElement>('[data-mode]')) {
  button.addEventListener('click', () => window.postMessage({ fixture: button.dataset.mode }, location.origin));
}
window.addEventListener('message', (event) => {
  if (event.origin !== location.origin || event.source !== window.parent) return;
  if (event.data?.fixture === 'open-shortcut') {
    plainOpenPending = true;
    quickCaptureListener?.();
    report('Open note shortcut requested (simulated).');
  } else if (event.data?.fixture === 'selection-shortcut') {
    pendingShortcut ??= crypto.randomUUID();
    quickCaptureListener?.();
    report('Selection shortcut requested (simulated).');
  } else if (event.data?.fixture === 'quit') lifecycle?.('quit');
  else if (['normal', 'mic-error', 'storage-error'].includes(event.data?.fixture)) { mode = event.data.fixture; report(`Fixture mode: ${mode}`); }
});
function accepted(id: string = crypto.randomUUID(), text = ''): CaptureReceipt {
  const receipt: CaptureReceipt = { captureId: id, createdAtMs: Date.now(), deliveryState: 'pending', idempotencyKey: `fixture:${id}` };
  receipts.unshift(receipt);
  texts.set(id, text);
  destinations.set(id, { captureId: id, profileId: activeProfile?.profileId ?? null, state: activeProfile ? 'queued' : 'protected_local', errorCode: null, noteId: null, noteVersion: null, taskId: null, requestDigest: null, nextRetryAtMs: null });
  return receipt;
}
function deliveryStatus(): DeliveryStatus {
  return { state: activeProfile ? 'paired' : 'unpaired', activeProfile, profiles: [...profiles], pendingCount: [...destinations.values()].filter((d) => d.state === 'queued').length, unsupportedCount: 0, unassignedCount: [...destinations.values()].filter((d) => !d.profileId).length, attentionCount: 0, acceptedCount: 0 };
}
function recordingStatus(): AudioRecordingStatus {
  return audio.state === 'recording' ? { ...audio, elapsedMs: Date.now() - recordingStarted } : audio;
}
const api: CaptureApi = {
  forgetSelectionSource: async () => undefined,
  attachScreenshotToDraft: async (id, revision) => {
    if (id !== draft.draftId || revision !== draft.revision) throw new Error('Revision conflict');
    if (mode === 'storage-error') throw new Error('Disposable storage fault');
    markedPicture = null;
    draft = { ...draft, revision: revision + 1, screenshot: { captureId: crypto.randomUUID(), attachment: { attachmentId: crypto.randomUUID(), role: 'screenshot', mediaType: 'image/png', expectedSize: 512, sha256: 'a'.repeat(64), dimensions: { width: 1200, height: 720 } } } };
    report('Screenshot attached to draft (simulated); no Note saved.');
    return { status: 'attached', draft: draftSnapshot() };
  },
  pasteImageIntoDraft: async (id, revision, replace) => {
    if (id !== draft.draftId || revision !== draft.revision) throw new Error('Revision conflict');
    if (draft.screenshot && !replace) return { status: 'occupied' };
    const attached = await api.attachScreenshotToDraft(id, revision);
    return attached.status === 'attached' ? attached : { status: 'empty' };
  },
  readDraftScreenshot: async (id, revision) => {
    if (id !== draft.draftId || revision !== draft.revision) throw new Error('Revision conflict');
    return markedPicture?.slice().buffer ?? examplePicture();
  },
  replaceDraftScreenshot: async (id, revision, png) => {
    if (id !== draft.draftId || revision !== draft.revision || !draft.screenshot) throw new Error('Revision conflict');
    if (mode === 'storage-error') throw new Error('Disposable storage fault');
    markedPicture = new Uint8Array(png);
    draft = { ...draft, revision: revision + 1, screenshot: { ...draft.screenshot, attachment: { ...draft.screenshot.attachment, attachmentId: crypto.randomUUID(), expectedSize: png.length } } };
    report('Marked screenshot kept in fixture memory; the plain one is gone.');
    return draftSnapshot();
  },
  setPanelMarkup: async (open, width, height) => {
    expandedSize = open ? [Math.min(width, 1000), Math.min(height, 760)] : normalSize;
    resizeFixture();
  },
  removeDraftScreenshot: async (id, revision) => {
    if (id !== draft.draftId || revision !== draft.revision) throw new Error('Revision conflict');
    draft = { ...draft, revision: revision + 1, screenshot: null };
    return draftSnapshot();
  },
  discardOrdinaryDraft: async (id, revision) => {
    if (id !== draft.draftId || revision !== draft.revision) throw new Error('Revision conflict');
    if (mode === 'storage-error') throw new Error('Disposable storage fault');
    draft = { draftId: crypto.randomUUID(), revision: 0, text: '', pasteHint: null };
    return draftSnapshot();
  },
  savePassage: async (requestId) => {
    if (requestId && requestId !== pendingShortcut) throw new Error('Unknown snapshot');
    pendingShortcut = null;
    if (mode === 'storage-error') throw new Error('Disposable storage fault');
    if (selectionExample === 'empty' || selectionExample === 'secure' || selectionExample === 'unavailable') return { status: selectionExample };
    if (passage) return { status: 'repeated', fate: passage.fate };
    passage = { captureId: accepted(undefined, '“Make the next step small enough to start.”').captureId, fate: 'saved' };
    report('Passage saved as a note of its own (simulated).');
    return { status: 'saved', captureId: passage.captureId, sourceUnknown: selectionExample === 'unknown' };
  },
  releasePassage: async () => report('Passage released for delivery (simulated).'),
  undoPassage: async (captureId) => { if (passage) passage.fate = 'undone'; await api.deleteCapture(captureId); report('Passage taken back (simulated).'); },
  movePassageToDraft: async (captureId, id, revision) => {
    const moved = await api.captureSelectionForNote(id, revision);
    if (moved.status === 'imported') { if (passage) passage.fate = 'moved'; await api.deleteCapture(captureId); }
    return moved;
  },
  captureSelectionForNote: async (id, revision) => {
    if (mode === 'storage-error') throw new Error('Disposable storage fault');
    if (selectionExample === 'empty') return { status: 'empty' };
    if (selectionExample === 'secure') return { status: 'secure' };
    if (selectionExample === 'unavailable') return { status: 'unavailable' };
    if (id !== draft.draftId || revision !== draft.revision) throw new Error('Revision conflict');
    const text = 'Make the next step small enough to start.\nSelected in a synthetic reader.';
    if (draft.text === text || draft.text.endsWith(`\n\n${text}`)) return { status: 'imported', draft: draftSnapshot(), primary: selectionExample === 'primary', sourceUnknown: selectionExample === 'unknown' };
    const source = { action: 'save' as const, source: { method: 'desktop_accessibility_selection' as const, observedAtMs: Date.now(), availability: 'available' as const, confidence: 'exact' as const, producer: { kind: 'desktop' as const, identity: 'pandatask-capture' as const, version: '0.1.6' }, application: 'Firefox', title: 'Reading notes' } };
    draft = { ...draft, text: draft.text ? `${draft.text}\n\n${text}` : text, revision: revision + 1, pasteHint: null, selectionSource: !draft.text && !['primary', 'unknown'].includes(selectionExample) ? source : null };
    report('Selected text staged in review draft (simulated); no Note saved.');
    return { status: 'imported', draft: draftSnapshot(), primary: selectionExample === 'primary', sourceUnknown: selectionExample === 'unknown' };
  },
  saveTextCapture: async (text) => accepted(undefined, text),
  getCapture: async (id) => {
    const receipt = receipts.find((r) => r.captureId === id);
    if (!receipt) throw new Error('Capture absent');
    return { ...receipt, text: texts.get(id) ?? '' };
  },
  deleteCapture: async (captureId) => {
    const index = receipts.findIndex((receipt) => receipt.captureId === captureId);
    if (index >= 0) receipts.splice(index, 1);
    destinations.delete(captureId);
    return { captureId, deletedAtMs: Date.now() };
  },
  acknowledgeAppendIntent: async () => undefined,
  exportRecovery: async () => ({ cancelled: true, captureCount: 0 }),
  importRecovery: async () => ({ cancelled: true, importedCount: 0, skippedCount: 0 }),
  connectPandatask: async (restRoot, username) => { activeProfile = { profileId: crypto.randomUUID(), restRoot, actorUserId: 42, username }; profiles.push(activeProfile); return activeProfile; },
  selectCaptureProfile: async (id) => { activeProfile = profiles.find((p) => p.profileId === id) ?? null; return deliveryStatus(); },
  listCaptureDestinations: async () => [...destinations.values()],
  assignCaptureProfile: async (id, profileId) => { const destination = destinations.get(id); if (destination) destinations.set(id, { ...destination, profileId, state: 'queued' }); report('Explicit capture destination accepted (simulated).'); },
  createScreenshotUploadCopy: async () => accepted(undefined, 'Smaller upload copy (simulated). Original retained.'),
  getCaptureStorageStatus: async () => ({ databaseBytes: 49152, encryptedMediaBytes: 1048576, originalMediaBytes: 1048576, retainedAudioBytes: 0 }),
  removeAcceptedLocalCapture: async (captureId) => ({ captureId, deletedAtMs: Date.now() }),
  openCaptureNote: async () => report('Open accepted Note requested (simulated).'),
  retryDelivery: async () => deliveryStatus(),
  showCaptureWindow: async () => undefined,
  checkForReleaseUpdate: async () => { throw new Error('Updates disabled'); },
  applyReleaseUpdate: async () => { throw new Error('Updates disabled'); },
  rollbackRelease: async () => { throw new Error('Updates disabled'); },
  loadOrdinaryDraft: async () => draftSnapshot(),
  updateOrdinaryDraft: async (id, revision, text, pasteHint, title = null, destination = null, contentFormat = null) => {
    if (mode === 'storage-error') throw new Error('Disposable storage fault');
    if (id !== draft.draftId || revision !== draft.revision) throw new Error('Revision conflict');
    draft = { ...draft, revision: revision + 1, text, title, destination, contentFormat, pasteHint, selectionSource: text === draft.text ? draft.selectionSource : null };
    report(`Draft protected in fixture memory · revision ${draft.revision}`);
    return draftSnapshot();
  },
  commitOrdinaryDraft: async (id, revision) => {
    const existing = receipts.find((r) => r.captureId === id);
    if (existing) return { receipt: existing, draft: draftSnapshot() };
    if (mode === 'storage-error' || id !== draft.draftId || revision !== draft.revision) throw new Error('Disposable storage fault');
    const receipt = accepted(id, draft.text);
    draft = { draftId: crypto.randomUUID(), revision: 0, text: '', pasteHint: null };
    report('Local capture accepted in fixture memory.');
    return { receipt, draft: draftSnapshot() };
  },
  listCaptureReceipts: async () => [...receipts],
  listCaptureSummaries: async (ids) => ids.map((captureId) => examples.get(captureId) ?? { captureId, beginning: texts.get(captureId)?.slice(0, 100) || null, source: null }),
  listPendingAppendIntents: async () => [],
  listPendingAnnotationIntents: async () => annotation ? [annotation] : [],
  getDeliveryStatus: async () => deliveryStatus(),
  getAudioRecordingStatus: async () => recordingStatus(),
  getCapturePreferences: async () => preferences,
  updateCapturePreferences: async (update) => { preferences = { ...preferences, ...update }; return preferences; },
  getReleaseStatus: async () => ({ managed: false, runningVersion: '0.1.6', rollbackAvailable: false }),
  getShortcutStatus: async () => ({ backend: 'portal', state: 'denied', portalVersion: 2, openLabel: null, selectionLabel: null, canConfigure: true }),
  retryShortcuts: async () => report('Portal reconnect requested (simulated).'),
  configureShortcuts: async () => report('Portal configuration requested (simulated).'),
  cancelShortcuts: async () => report('Portal cancellation requested (simulated).'),
  onWindowFocusChanged: async (handler) => { nativeFocusListener = handler; return () => { nativeFocusListener = null; }; },
  onOpenQuickCapture: async (handler) => { quickCaptureListener = handler; return () => { quickCaptureListener = null; }; },
  onTrayQuitBlocked: async () => () => undefined,
  onLifecycleRequest: async (handler) => { lifecycle = handler; return () => { lifecycle = null; }; },
  consumeQuickCaptureRequest: async () => {
    if (pendingShortcut) return { kind: 'selection', requestId: pendingShortcut };
    if (plainOpenPending) { plainOpenPending = false; return { kind: 'open' }; }
    return null;
  },
  completeExit: async () => report('Quit accepted after draft protection (simulated).'),
  hideCaptureWindow: async () => { panelRoot.hidden = true; resizeFixture(); report('Hide accepted after draft protection (simulated).'); },
  startWidgetDrag: async () => undefined,
  startWidgetResize: async () => undefined,
  setPanelOpen: async (open) => { panelRoot.hidden = !open; resizeFixture(); nativeFocusListener?.(open); },
  publishToolbarState: async () => undefined,
  onToolbarAction: async () => () => undefined,
  startAudioCapture: async () => {
    if (mode === 'mic-error') throw new Error('Disposable microphone fault');
    recordingStarted = Date.now();
    audio = { state: 'recording', elapsedMs: 0, sampleRateHz: 16000 };
    return audio;
  },
  stopAudioCapture: async () => {
    const durationMs = recordingStatus().elapsedMs;
    audio = { state: 'idle', elapsedMs: 0 };
    return { captureId: accepted(undefined, 'Voice fixture').captureId, durationMs, bytes: 8044, state: 'saved' };
  },
  cancelAudioCapture: async () => { audio = { state: 'idle', elapsedMs: 0 }; return true; },
  stopAudioCaptureForAnnotation: async () => { const result = await api.stopAudioCapture(); annotation = null; return result; },
  takeScreenshot: async () => ({ status: 'saved', captureId: accepted().captureId, bytes: 4096, width: 1200, height: 800, state: 'saved' }),
  takeScreenshotWithAnnotation: async (mode) => {
    const captureId = accepted().captureId;
    annotation = { parentCaptureId: captureId, intentId: crypto.randomUUID(), mode, draft: '' };
    return { status: 'saved', captureId, bytes: 4096, width: 1200, height: 800, state: 'saved', annotationIntent: annotation };
  },
  updateAnnotationDraft: async (_id, text) => { if (annotation) annotation.draft = text; },
  saveAnnotationText: async (_id, text) => { annotation = null; return accepted(undefined, text); },
  discardAnnotationIntent: async () => { annotation = null; },
};
// Stand in for the compositor: only the visible part of the toolbar has a pointer.
const toolbarRoot = document.querySelector<HTMLElement>('#toolbar')!;
let visible = { width: 40, left: false };
const windows = joinWindows(api, {
  setToolbarReach: async (width, left) => { visible = { width: Math.max(40, width), left }; },
  onToolbarPointer: async (handler) => {
    let over = false;
    const follow = (event: PointerEvent) => {
      const box = toolbarRoot.getBoundingClientRect();
      const [x, y] = [event.clientX - box.left, event.clientY - box.top];
      const start = visible.left ? 320 - visible.width : 280;
      const now = y >= 0 && y < 40 && x >= start && x < start + visible.width;
      if (now !== over) handler(over = now);
    };
    const leave = () => { if (over) handler(over = false); };
    window.addEventListener('pointermove', follow);
    document.documentElement.addEventListener('pointerleave', leave);
    return () => {
      window.removeEventListener('pointermove', follow);
      document.documentElement.removeEventListener('pointerleave', leave);
    };
  },
  onToolbarSide: async (handler) => {
    handler(new URLSearchParams(location.search).has('left'));
    return () => undefined;
  },
});
mount(Toolbar, { target: toolbarRoot, props: { api: windows.toolbar } });
mount(App, { target: panelRoot, props: { api: windows.panel } });
resizeFixture();
