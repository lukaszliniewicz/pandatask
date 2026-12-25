import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/svelte';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { joinWindows } from '../fixtures/join-windows';
import App from './App.svelte';
import Toolbar from './Toolbar.svelte';
import type {
  CaptureApi,
  CaptureReceipt,
  DeliveryStatus,
  RecoveryExportReceipt,
  RecoveryImportReceipt,
  PassageResult,
  QuickCaptureRequest,
  SelectionDraftResult,
  OrdinaryDraft,
  PendingAppendIntent,
  ToolbarApi,
  ToolbarState,
} from './lib/types';

const receipt: CaptureReceipt = {
  captureId: '01993a2c-0d40-7000-9000-000000000001',
  createdAtMs: Date.UTC(2026, 7, 11, 8, 30),
  deliveryState: 'pending',
  idempotencyKey: 'compass:01993a2c-0d40-7000-9000-000000000001',
};

const recoveryExportReceipt: RecoveryExportReceipt = {
  cancelled: false,
  captureCount: 2,
};

const recoveryImportReceipt: RecoveryImportReceipt = {
  cancelled: false,
  importedCount: 2,
  skippedCount: 1,
};

const unpairedDelivery: DeliveryStatus = {
  state: 'unpaired',
  profiles: [], unassignedCount: 0, attentionCount: 0, acceptedCount: 0,
  pendingCount: 0,
  unsupportedCount: 0,
};

function apiWith(overrides: Partial<CaptureApi> = {}): CaptureApi {
  let protectedState: OrdinaryDraft = { draftId: receipt.captureId, revision: 0, text: '', pasteHint: null as import('./lib/types').PasteHint | null };
  const api: CaptureApi = {
    forgetSelectionSource: vi.fn().mockResolvedValue(undefined),
    captureSelectionForNote: vi.fn().mockResolvedValue({ status: 'empty' }),
    savePassage: vi.fn().mockResolvedValue({ status: 'empty' }),
    releasePassage: vi.fn().mockResolvedValue(undefined),
    undoPassage: vi.fn().mockResolvedValue(undefined),
    movePassageToDraft: vi.fn().mockResolvedValue({ status: 'empty' }),
    attachScreenshotToDraft: vi.fn(async (draftId, revision) => {
      protectedState = { ...protectedState, revision: revision + 1, screenshot: { captureId: '01993a2c-0d40-7000-9000-000000000022', attachment: { attachmentId: '01993a2c-0d40-7000-9000-000000000023', role: 'screenshot', mediaType: 'image/png', expectedSize: 200, sha256: 'b'.repeat(64), dimensions: { width: 800, height: 600 } } } };
      return { status: 'attached' as const, draft: { ...protectedState, draftId } };
    }),
    pasteImageIntoDraft: vi.fn(async (draftId, revision, replace) => {
      if (protectedState.screenshot && !replace) return { status: 'occupied' as const };
      const size = { width: replace ? 300 : 200, height: 100 };
      protectedState = { ...protectedState, revision: revision + 1, screenshot: { captureId: '01993a2c-0d40-7000-9000-000000000023', attachment: { attachmentId: '01993a2c-0d40-7000-9000-000000000033', role: 'screenshot', mediaType: 'image/png', expectedSize: 900, sha256: 'b'.repeat(64), dimensions: size } } };
      return { status: 'attached' as const, draft: { ...protectedState, draftId } };
    }),
    readDraftScreenshot: vi.fn().mockResolvedValue(new ArrayBuffer(8)),
    replaceDraftScreenshot: vi.fn(async (_draftId, revision, png) => {
      const screenshot = protectedState.screenshot!;
      protectedState = { ...protectedState, revision: revision + 1, screenshot: { ...screenshot, attachment: { ...screenshot.attachment, attachmentId: '01993a2c-0d40-7000-9000-000000000044', expectedSize: png.length } } };
      return { ...protectedState };
    }),
    setPanelMarkup: vi.fn().mockResolvedValue(undefined),
    removeDraftScreenshot: vi.fn(async (_draftId, revision) => {
      protectedState = { ...protectedState, revision: revision + 1, screenshot: null };
      return { ...protectedState };
    }),
    discardOrdinaryDraft: vi.fn(async () => {
      protectedState = { draftId: '01993a2c-0d40-7000-9000-000000000098', revision: 0, text: '', pasteHint: null };
      return { ...protectedState };
    }),
    loadOrdinaryDraft: vi.fn(async () => ({ ...protectedState })),
    updateOrdinaryDraft: vi.fn(async (draftId, expectedRevision, text, pasteHint, title = null, destination = null, contentFormat = null) => {
      protectedState = { ...protectedState, draftId, revision: expectedRevision + 1, text, pasteHint, title, destination, contentFormat };
      return { ...protectedState };
    }),
    commitOrdinaryDraft: vi.fn(async () => {
      const snapshot = { ...protectedState };
      const result = snapshot.pasteHint
        ? await api.saveTextCapture(snapshot.text, snapshot.pasteHint)
        : await api.saveTextCapture(snapshot.text);
      protectedState = { draftId: '01993a2c-0d40-7000-9000-000000000099', revision: 0, text: '', pasteHint: null };
      return { receipt: { ...result, captureId: snapshot.draftId }, draft: { ...protectedState } };
    }),
    getShortcutStatus: vi.fn().mockResolvedValue({ backend: 'portal', state: 'ready', portalVersion: 2, openLabel: 'Ctrl+Shift+Space', selectionLabel: 'Ctrl+Alt+Shift+Space', canConfigure: true }),
    retryShortcuts: vi.fn().mockResolvedValue(undefined),
    cancelShortcuts: vi.fn().mockResolvedValue(undefined),
    configureShortcuts: vi.fn().mockResolvedValue(undefined),
    onLifecycleRequest: vi.fn().mockResolvedValue(() => undefined),
    completeExit: vi.fn().mockResolvedValue(undefined),
    saveTextCapture: vi.fn().mockResolvedValue(receipt),
    listCaptureReceipts: vi.fn().mockResolvedValue([]),
    listCaptureSummaries: vi.fn().mockResolvedValue([]),
    listPendingAppendIntents: vi.fn().mockResolvedValue([]),
    acknowledgeAppendIntent: vi.fn().mockResolvedValue(undefined),
    getCapture: vi.fn(),
    deleteCapture: vi.fn(),
    exportRecovery: vi.fn().mockResolvedValue(recoveryExportReceipt),
    importRecovery: vi.fn().mockResolvedValue(recoveryImportReceipt),
    connectPandatask: vi.fn().mockResolvedValue({ profileId: '01993a2c-0d40-7000-9000-000000000002', restRoot: 'https://pandatask.example/wp-json/pandatask/v1/', actorUserId: 1, username: 'fixture' }),
    selectCaptureProfile: vi.fn().mockResolvedValue(unpairedDelivery),
    listCaptureDestinations: vi.fn().mockResolvedValue([]),
    assignCaptureProfile: vi.fn().mockResolvedValue(undefined),
    createScreenshotUploadCopy: vi.fn().mockResolvedValue(receipt),
    getCaptureStorageStatus: vi.fn().mockResolvedValue({ databaseBytes: 0, encryptedMediaBytes: 0, originalMediaBytes: 0, retainedAudioBytes: 0 }),
    removeAcceptedLocalCapture: vi.fn().mockResolvedValue({ captureId: receipt.captureId, deletedAtMs: Date.now() }),
    openCaptureNote: vi.fn().mockResolvedValue(undefined),
    getDeliveryStatus: vi.fn().mockResolvedValue(unpairedDelivery),
    retryDelivery: vi.fn().mockResolvedValue(unpairedDelivery),
    showCaptureWindow: vi.fn(),
    hideCaptureWindow: vi.fn().mockResolvedValue(undefined),
    consumeQuickCaptureRequest: vi.fn().mockResolvedValue(null),
    onOpenQuickCapture: vi.fn().mockResolvedValue(() => undefined),
    onWindowFocusChanged: vi.fn().mockResolvedValue(() => undefined),
    startWidgetDrag: vi.fn().mockResolvedValue(undefined),
    startWidgetResize: vi.fn().mockResolvedValue(undefined),
    setPanelOpen: vi.fn().mockResolvedValue(undefined),
    publishToolbarState: vi.fn().mockResolvedValue(undefined),
    onToolbarAction: vi.fn().mockResolvedValue(() => undefined),
    getCapturePreferences: vi.fn().mockResolvedValue({
      version: 1,
      alwaysOnTop: true,
      startHiddenWhenAutostarted: true,
      rememberExpandedSize: true,
      expandedWidth: 352,
      expandedHeight: 252,
    }),
    updateCapturePreferences: vi.fn().mockImplementation(async (update) => ({
      version: 1,
      alwaysOnTop: update.alwaysOnTop ?? true,
      startHiddenWhenAutostarted: update.startHiddenWhenAutostarted ?? true,
      rememberExpandedSize: update.rememberExpandedSize ?? true,
      expandedWidth: 352,
      expandedHeight: 252,
    })),
    getReleaseStatus: vi.fn().mockResolvedValue({
      managed: true,
      runningVersion: '0.1.1',
      currentVersion: '0.1.1',
      previousVersion: undefined,
      rollbackAvailable: false,
      lastOperation: undefined,
    }),
    checkForReleaseUpdate: vi.fn().mockResolvedValue({
      available: false,
      version: '0.1.1',
      notes: '',
      reviewFingerprint: '0'.repeat(64),
    }),
    applyReleaseUpdate: vi.fn().mockResolvedValue({ restartRequired: true }),
    rollbackRelease: vi.fn().mockResolvedValue({ restartRequired: true }),
    onTrayQuitBlocked: vi.fn().mockResolvedValue(() => undefined),
    startAudioCapture: vi.fn().mockResolvedValue({
      state: 'recording',
      elapsedMs: 0,
      sampleRateHz: 16_000,
    }),
    stopAudioCapture: vi.fn().mockResolvedValue({
      captureId: '01993a2c-0d40-7000-9000-000000000004',
      durationMs: 250,
      bytes: 8_044,
      state: 'saved',
    }),
    cancelAudioCapture: vi.fn().mockResolvedValue(true),
    getAudioRecordingStatus: vi.fn().mockResolvedValue({ state: 'idle', elapsedMs: 0 }),
    takeScreenshot: vi.fn().mockResolvedValue({
      status: 'saved',
      captureId: '01993a2c-0d40-7000-9000-000000000140',
      bytes: 4_096,
      width: 1200,
      height: 800,
      state: 'saved',
    }),
    takeScreenshotWithAnnotation: vi.fn().mockResolvedValue({
      status: 'saved',
      captureId: '01993a2c-0d40-7000-9000-000000000141',
      bytes: 4_096,
      width: 1200,
      height: 800,
      state: 'saved',
      annotationIntent: {
        parentCaptureId: '01993a2c-0d40-7000-9000-000000000141',
        intentId: '01993a2c-0d40-7000-9000-000000000142',
        mode: 'write',
      },
    }),
    saveAnnotationText: vi.fn().mockResolvedValue(receipt),
    updateAnnotationDraft: vi.fn().mockResolvedValue(undefined),
    listPendingAnnotationIntents: vi.fn().mockResolvedValue([]),
    discardAnnotationIntent: vi.fn().mockResolvedValue(undefined),
    stopAudioCaptureForAnnotation: vi.fn().mockResolvedValue({
      captureId: '01993a2c-0d40-7000-9000-000000000143',
      durationMs: 250,
      bytes: 8_044,
      state: 'saved',
    }),
    ...overrides,
  };
  return api;
}

const panelWindow = () => document.querySelector<HTMLElement>('[data-window="panel"]')!;
const panel = () => within(panelWindow());
const toolbar = () => within(document.querySelector<HTMLElement>('[data-window="toolbar"]')!);

/** Both windows in one page. The panel's is hidden and shown as the native side would. */
async function renderCapture(api: CaptureApi, commands: Partial<ToolbarApi> = {}): Promise<ToolbarApi> {
  const windows = joinWindows(api, {
    setToolbarMenu: vi.fn().mockResolvedValue(undefined),
    ...commands,
  });
  for (const name of ['toolbar', 'panel']) {
    const element = document.createElement('div');
    element.dataset.window = name;
    element.hidden = name === 'panel';
    document.body.append(element);
  }
  const native: CaptureApi = {
    ...windows.panel,
    setPanelOpen: async (open) => { await api.setPanelOpen(open); panelWindow().hidden = !open; },
    hideCaptureWindow: async () => { await api.hideCaptureWindow(); panelWindow().hidden = true; },
  };
  render(Toolbar, { target: document.querySelector('[data-window="toolbar"]')!, props: { api: windows.toolbar } });
  render(App, { target: panelWindow(), props: { api: native } });
  await waitFor(async () => expect(await windows.toolbar.getToolbarState()).not.toBeNull());
  return windows.toolbar;
}

function captureStatus() {
  return panel().getByRole('status', { name: 'Capture status' });
}

/** The circle stays a handle while it cannot be used, so it is never `disabled`. */
const blocked = (button: HTMLElement) =>
  (button as HTMLButtonElement).disabled || button.getAttribute('aria-disabled') === 'true';

async function clickToolbar(name: string) {
  const button = await toolbar().findByRole('button', { name });
  await waitFor(() => expect(blocked(button)).toBe(false));
  await fireEvent.click(button);
}

async function openPanel() {
  await clickToolbar('Open quick capture');
  await waitFor(() => expect(panelWindow().hidden).toBe(false));
  const close = panel().getByRole('button', { name: 'Close panel' });
  await waitFor(() => expect((close as HTMLButtonElement).disabled).toBe(false));
}

const savedPassage = { status: 'saved' as const, captureId: '01993a2c-0d40-7000-9000-000000000200', sourceUnknown: false };

/** A selection that is saved, and what Comment then brings into the draft. */
function selecting(draft: OrdinaryDraft, about: { primary?: boolean; sourceUnknown?: boolean } = {}): Partial<CaptureApi> {
  return {
    savePassage: vi.fn().mockResolvedValue(savedPassage),
    movePassageToDraft: vi.fn().mockResolvedValue({ status: 'imported', draft, primary: false, sourceUnknown: false, ...about }),
  };
}

/** Save the selection with the pencil and open it for a comment. */
async function commentOnSelection(name: 'Comment' | 'Add to draft' = 'Comment') {
  await clickToolbar('Open quick capture');
  await clickToolbar(name);
  await waitFor(() => expect(panelWindow().hidden).toBe(false));
  await waitFor(() => expect((panel().getByRole('button', { name: 'Close panel' }) as HTMLButtonElement).disabled).toBe(false));
}

async function closePanel() {
  await fireEvent.click(panel().getByRole('button', { name: 'Close panel' }));
}

const panelClosed = () => waitFor(() => expect(panelWindow().hidden).toBe(true));

async function selectView(name: 'Write' | 'Recent' | 'Settings') {
  const button = panel().getByRole('button', { name });
  await waitFor(() => expect((button as HTMLButtonElement).disabled).toBe(false));
  await fireEvent.click(button);
  await waitFor(() => expect(button.getAttribute('aria-current')).toBe('page'));
}

function deferred<T>() {
  let resolve!: (value: T) => void;
  let reject!: (reason?: unknown) => void;
  const promise = new Promise<T>((promiseResolve, promiseReject) => {
    resolve = promiseResolve;
    reject = promiseReject;
  });
  return { promise, reject, resolve };
}

function pasteEvent(
  target: Element,
  values: Record<string, string>,
  files: File[] = [],
) {
  const event = new Event('paste', { bubbles: true, cancelable: true });
  Object.defineProperty(event, 'clipboardData', {
    value: {
      types: [...Object.keys(values), ...(files.length ? ['Files'] : [])],
      files,
      getData: (format: string) => values[format] ?? '',
    },
  });
  return fireEvent(target, event);
}

describe('Capture capture surface', () => {
  it('reads a selection only when the pencil is clicked', async () => {
    const api = apiWith();
    await renderCapture(api);
    const pencil = toolbar().getByRole('button', { name: 'Open quick capture' }) as HTMLButtonElement;
    await waitFor(() => expect(pencil.disabled).toBe(false));
    await fireEvent.pointerEnter(toolbar().getByRole('toolbar', { name: 'Capture toolbar' }));
    expect(api.savePassage).not.toHaveBeenCalled();
    await fireEvent.click(pencil);
    await waitFor(() => expect(api.savePassage).toHaveBeenCalledOnce());
  });

  it('forgets the hovered window when a click cannot read the selection', async () => {
    const save = deferred<CaptureReceipt>();
    const api = apiWith({ saveTextCapture: vi.fn().mockReturnValue(save.promise) });
    const commands = await renderCapture(api);
    await openPanel();
    vi.mocked(api.forgetSelectionSource).mockClear();
    vi.mocked(api.savePassage).mockClear();
    await fireEvent.input(panel().getByLabelText('What do you want to remember?'), { target: { value: 'Being saved' } });
    await fireEvent.click(panel().getByRole('button', { name: 'Save capture' }));
    // The click left the toolbar just before the panel said it was busy.
    await commands.requestPanelAction('write');
    await waitFor(() => expect(api.forgetSelectionSource).toHaveBeenCalledOnce());
    expect(api.savePassage).not.toHaveBeenCalled();
    save.resolve(receipt);
    await panelClosed();
  });

  it('says when the selection source is unknown and clears the hint with the next selection', async () => {
    const first = { draftId: receipt.captureId, revision: 1, text: 'A selection with no known source.', pasteHint: null };
    const second = { draftId: receipt.captureId, revision: 2, text: 'A selection with no known source.\n\nA named selection.', pasteHint: null };
    const api = apiWith({
      savePassage: vi.fn().mockResolvedValue(savedPassage),
      movePassageToDraft: vi.fn()
        .mockResolvedValueOnce({ status: 'imported', draft: first, primary: false, sourceUnknown: true })
        .mockResolvedValueOnce({ status: 'imported', draft: second, primary: false, sourceUnknown: false }),
    });
    await renderCapture(api);
    await commentOnSelection();
    expect(panel().getByText("Couldn't tell which app this came from.")).toBeDefined();
    await closePanel();
    await commentOnSelection('Add to draft');
    await waitFor(() => expect((panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe(second.text));
    expect(panel().queryByText("Couldn't tell which app this came from.")).toBeNull();
  });

  it('clears the unknown-source hint when the draft is saved', async () => {
    const imported = { draftId: receipt.captureId, revision: 1, text: 'A selection with no known source.', pasteHint: null };
    const api = apiWith(selecting(imported, { sourceUnknown: true }));
    await renderCapture(api);
    await commentOnSelection();
    expect(panel().getByText("Couldn't tell which app this came from.")).toBeDefined();
    await fireEvent.click(panel().getByRole('button', { name: 'Save capture' }));
    await waitFor(() => expect(api.commitOrdinaryDraft).toHaveBeenCalledOnce());
    await waitFor(() => expect(panel().queryByText("Couldn't tell which app this came from.")).toBeNull());
  });

  it('does not show the unknown-source hint for a named selection source', async () => {
    const imported = { draftId: receipt.captureId, revision: 1, text: 'A named selection.', pasteHint: null };
    const api = apiWith(selecting(imported));
    await renderCapture(api);
    await commentOnSelection();
    expect(panel().queryByText("Couldn't tell which app this came from.")).toBeNull();
  });

  it('attaches a screenshot to the open draft and saves one note with its text', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    const input = panel().getByLabelText('What do you want to remember?');
    await fireEvent.input(input, { target: { value: 'A thought about this image' } });
    await fireEvent.click(panel().getByRole('button', { name: 'Attach screenshot to note' }));
    await waitFor(() => expect(panel().getByLabelText('Attached image')).toBeDefined());
    expect((input as HTMLTextAreaElement).value).toBe('A thought about this image');
    expect(api.takeScreenshot).not.toHaveBeenCalled();
    expect(api.saveTextCapture).not.toHaveBeenCalled();
    await fireEvent.click(panel().getByRole('button', { name: 'Save capture' }));
    await waitFor(() => expect(api.commitOrdinaryDraft).toHaveBeenCalledWith(receipt.captureId, 2));
    expect(api.saveTextCapture).toHaveBeenCalledOnce();
    await waitFor(() => expect(panel().queryByLabelText('Attached image')).toBeNull());
  });

  it('allows an image-only draft, cancellation and removing the image without clearing text', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    await fireEvent.click(panel().getByRole('button', { name: 'Attach screenshot to note' }));
    await waitFor(() => expect(panel().getByLabelText('Attached image')).toBeDefined());
    const input = panel().getByLabelText('What do you want to remember?');
    await fireEvent.input(input, { target: { value: 'Keep this text' } });
    await fireEvent.click(panel().getByRole('button', { name: 'Remove attached image' }));
    await waitFor(() => expect(panel().queryByLabelText('Attached image')).toBeNull());
    expect((input as HTMLTextAreaElement).value).toBe('Keep this text');
    vi.mocked(api.attachScreenshotToDraft).mockResolvedValueOnce({ status: 'cancelled' });
    await fireEvent.click(panel().getByRole('button', { name: 'Attach screenshot to note' }));
    await waitFor(() => expect(panel().getByLabelText('Capture status').textContent).toContain('cancelled'));
    expect((input as HTMLTextAreaElement).value).toBe('Keep this text');
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
  });

  it('discards a draft with its title and image, but only after asking', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    const input = panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    expect(panel().queryByRole('button', { name: 'Discard this note' })).toBeNull();
    await fireEvent.input(input, { target: { value: 'Not worth keeping' } });
    await fireEvent.input(panel().getByLabelText('Title (optional)'), { target: { value: 'Old idea' } });
    await fireEvent.click(panel().getByRole('button', { name: 'Attach screenshot to note' }));
    await waitFor(() => expect(panel().getByLabelText('Attached image')).toBeDefined());

    await fireEvent.click(panel().getByRole('button', { name: 'Discard this note' }));
    const question = within(panel().getByRole('group', { name: 'Discard this note?' }));
    expect(question.getByText('Discard this note and its image?')).toBeDefined();
    const keep = question.getByRole('button', { name: 'Keep' });
    await waitFor(() => expect(document.activeElement).toBe(keep));
    await fireEvent.keyDown(keep, { key: 'Escape' });
    expect(panel().queryByRole('group', { name: 'Discard this note?' })).toBeNull();
    expect(input.value).toBe('Not worth keeping');
    expect(api.discardOrdinaryDraft).not.toHaveBeenCalled();

    await fireEvent.click(panel().getByRole('button', { name: 'Discard this note' }));
    await fireEvent.click(panel().getByRole('button', { name: 'Discard' }));
    await waitFor(() => expect(panel().getByLabelText('Capture status').textContent).toContain('Note discarded.'));
    expect(input.value).toBe('');
    expect((panel().getByLabelText('Title (optional)') as HTMLInputElement).value).toBe('');
    expect(panel().queryByLabelText('Attached image')).toBeNull();
    const stored = await api.loadOrdinaryDraft();
    expect([stored.text, stored.title ?? null, stored.screenshot ?? null]).toEqual(['', null, null]);
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
    expect(panel().queryByRole('button', { name: 'Discard this note' })).toBeNull();
  });

  it('withdraws the question when typing goes on', async () => {
    await renderCapture(apiWith());
    await openPanel();
    const input = panel().getByLabelText('What do you want to remember?');
    await fireEvent.input(input, { target: { value: 'First' } });
    await fireEvent.click(panel().getByRole('button', { name: 'Discard this note' }));
    await fireEvent.input(input, { target: { value: 'First thought' } });
    expect(panel().queryByRole('group', { name: 'Discard this note?' })).toBeNull();
    expect((input as HTMLTextAreaElement).value).toBe('First thought');
  });

  it('keeps and protects the newest words when discarding fails', async () => {
    const api = apiWith({ discardOrdinaryDraft: vi.fn().mockRejectedValue(new Error('disk')) });
    await renderCapture(api);
    await openPanel();
    const input = panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    await fireEvent.input(input, { target: { value: 'Still needed' } });
    await fireEvent.click(panel().getByRole('button', { name: 'Attach screenshot to note' }));
    await waitFor(() => expect(panel().getByLabelText('Attached image')).toBeDefined());
    await fireEvent.click(panel().getByRole('button', { name: 'Discard this note' }));
    await fireEvent.click(panel().getByRole('button', { name: 'Discard' }));
    await waitFor(() => expect(panel().getByLabelText('Capture status').textContent).toContain('still here'));
    expect(input.value).toBe('Still needed');
    expect(panel().getByLabelText('Attached image')).toBeDefined();
    expect((await api.loadOrdinaryDraft()).text).toBe('Still needed');
  });

  it('does not discard text that arrives from Pandatask meanwhile', async () => {
    const waiting = deferred<PendingAppendIntent[]>();
    const api = apiWith({ listPendingAppendIntents: vi.fn().mockReturnValue(waiting.promise) });
    await renderCapture(api);
    // The panel can be used while it still looks for text from Pandatask.
    await clickToolbar('Open quick capture');
    await waitFor(() => expect(panelWindow().hidden).toBe(false));
    const input = panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    await fireEvent.input(input, { target: { value: 'Old words' } });
    await fireEvent.click(panel().getByRole('button', { name: 'Discard this note' }));
    await fireEvent.click(panel().getByRole('button', { name: 'Discard' }));
    waiting.resolve([{ captureId: '01993a2c-0d40-7000-9000-000000000055', text: 'Sent from Pandatask' }]);
    await waitFor(() => expect(captureStatus().textContent).toContain('nothing was discarded'));
    expect(input.value).toBe('Old words\nSent from Pandatask');
    expect(api.discardOrdinaryDraft).not.toHaveBeenCalled();
  });

  it('attaches a pasted image and asks before it replaces one', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    const editor = panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    await fireEvent.input(editor, { target: { value: 'With an arrow on it' } });
    await pasteEvent(editor, {}, [new File(['png'], 'image.png', { type: 'image/png' })]);
    await waitFor(() => expect(panel().getByText(/200 × 100/)).toBeDefined());
    expect(editor.value).toBe('With an arrow on it');

    await pasteEvent(editor, {});
    const question = await panel().findByRole('group', { name: 'Replace the attached image?' });
    expect(panel().getByText(/200 × 100/)).toBeDefined();
    await fireEvent.click(within(question).getByRole('button', { name: 'Keep' }));
    expect(panel().queryByRole('group', { name: 'Replace the attached image?' })).toBeNull();
    expect(panel().getByText(/200 × 100/)).toBeDefined();

    await pasteEvent(editor, {});
    await fireEvent.click(await panel().findByRole('button', { name: 'Replace' }));
    await waitFor(() => expect(panel().getByText(/300 × 100/)).toBeDefined());
    expect(vi.mocked(api.pasteImageIntoDraft).mock.calls.map((call) => call[2])).toEqual([false, false, false, true]);
  });

  it('takes no typing or saving while a pasted image waits for the draft to be protected', async () => {
    let protect: (() => void) | undefined;
    let slow = false;
    const quick = apiWith();
    const api: CaptureApi = {
      ...quick,
      updateOrdinaryDraft: async (...change) => {
        if (slow) await new Promise<void>((resolve) => { protect = resolve; });
        return quick.updateOrdinaryDraft(...change);
      },
    };
    await renderCapture(api);
    await openPanel();
    const editor = panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    slow = true;
    await fireEvent.input(editor, { target: { value: 'Typed just before' } });
    await pasteEvent(editor, {}, [new File(['png'], 'image.png', { type: 'image/png' })]);
    await waitFor(() => expect(protect).toBeDefined());
    expect(editor.disabled).toBe(true);
    expect((panel().getByRole('button', { name: 'Save capture' }) as HTMLButtonElement).disabled).toBe(true);
    slow = false;
    protect?.();
    await waitFor(() => expect(panel().getByText(/200 × 100/)).toBeDefined());
    expect(editor.value).toBe('Typed just before');
    expect(editor.disabled).toBe(false);
  });

  it('leaves a paste of text to the editor and does nothing for an empty clipboard', async () => {
    const api = apiWith({ pasteImageIntoDraft: vi.fn().mockResolvedValue({ status: 'empty' }) });
    await renderCapture(api);
    await openPanel();
    const editor = panel().getByLabelText('What do you want to remember?');
    expect(await pasteEvent(editor, { 'text/plain': 'words' }, [new File(['png'], 'image.png', { type: 'image/png' })])).toBe(true);
    expect(api.pasteImageIntoDraft).not.toHaveBeenCalled();
    expect(await pasteEvent(editor, {})).toBe(false);
    await waitFor(() => expect(api.pasteImageIntoDraft).toHaveBeenCalledOnce());
    expect(panel().queryByLabelText('Attached image')).toBeNull();
    expect(captureStatus().textContent).not.toContain('Couldn’t');
  });

  it('offers a smaller copy at once when a screenshot is too large to send', async () => {
    const paired: DeliveryStatus = { ...unpairedDelivery, state: 'paired', activeProfile: { profileId: '01993a2c-0d40-7000-9000-000000000002', restRoot: 'https://pandatask.example/wp-json/pandatask/v1/', actorUserId: 1, username: 'fixture' } };
    const captureId = '01993a2c-0d40-7000-9000-000000000140';
    const api = apiWith({
      getDeliveryStatus: vi.fn().mockResolvedValue(paired),
      takeScreenshot: vi.fn().mockResolvedValue({ status: 'saved', captureId, bytes: 7 * 1024 * 1024, width: 3840, height: 2160, state: 'saved' }),
    });
    await renderCapture(api);
    await waitFor(() => expect(api.getDeliveryStatus).toHaveBeenCalled());
    await clickToolbar('Choose screenshot action');
    await fireEvent.click(await toolbar().findByRole('button', { name: 'Screenshot only' }));
    await waitFor(() => expect(panelWindow().hidden).toBe(false));
    const question = panel().getByRole('group', { name: 'Screenshot too large to send' });
    expect(question.textContent).toContain('7.0 MiB');
    const copy = within(question).getByRole('button', { name: 'Make a smaller copy' });
    await waitFor(() => expect((copy as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(copy);
    await waitFor(() => expect(api.createScreenshotUploadCopy).toHaveBeenCalledExactlyOnceWith(captureId));
    expect(panel().getByRole('button', { name: 'Recent' }).getAttribute('aria-current')).toBe('page');
  });

  it('keeps the panel open for a saved draft whose image is too large, and says nothing without a connection', async () => {
    const big = { captureId: '01993a2c-0d40-7000-9000-000000000024', attachment: { attachmentId: '01993a2c-0d40-7000-9000-000000000034', role: 'screenshot' as const, mediaType: 'image/png', expectedSize: 6 * 1024 * 1024, sha256: 'c'.repeat(64), dimensions: { width: 3000, height: 2000 } } };
    const paired: DeliveryStatus = { ...unpairedDelivery, state: 'paired', activeProfile: { profileId: '01993a2c-0d40-7000-9000-000000000002', restRoot: 'https://pandatask.example/wp-json/pandatask/v1/', actorUserId: 1, username: 'fixture' } };
    for (const connected of [true, false]) {
      const api = apiWith({
        getDeliveryStatus: vi.fn().mockResolvedValue(connected ? paired : unpairedDelivery),
        loadOrdinaryDraft: vi.fn().mockResolvedValue({ draftId: receipt.captureId, revision: 3, text: 'Look at this', pasteHint: null, screenshot: big }),
      });
      await renderCapture(api);
      await waitFor(() => expect(api.getDeliveryStatus).toHaveBeenCalled());
      await openPanel();
      await fireEvent.click(panel().getByRole('button', { name: 'Save capture' }));
      await waitFor(() => expect(api.commitOrdinaryDraft).toHaveBeenCalledOnce());
      if (connected) {
        await panel().findByRole('group', { name: 'Screenshot too large to send' });
        expect(panelWindow().hidden).toBe(false);
        await fireEvent.click(panel().getByRole('button', { name: 'Keep it here' }));
      } else await panelClosed();
      expect(panel().queryByRole('group', { name: 'Screenshot too large to send', hidden: true })).toBeNull();
      cleanup();
      document.querySelectorAll('[data-window]').forEach((element) => element.remove());
    }
  });

  it('saves a screenshot-only composing draft without demanding text', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    await fireEvent.click(panel().getByRole('button', { name: 'Attach screenshot to note' }));
    await waitFor(() => expect(panel().getByLabelText('Attached image')).toBeDefined());
    await fireEvent.click(panel().getByRole('button', { name: 'Save capture' }));
    await waitFor(() => expect(api.commitOrdinaryDraft).toHaveBeenCalledOnce());
  });

  it('opens Settings from the compact cog without capturing selection or losing the draft', async () => {
    const original = { draftId: receipt.captureId, revision: 2, text: 'Keep my composing text.', pasteHint: null };
    const api = apiWith({ loadOrdinaryDraft: vi.fn().mockResolvedValue(original) });
    await renderCapture(api);
    const cog = await toolbar().findByRole('button', { name: 'Open Capture settings' });
    await waitFor(() => expect((cog as HTMLButtonElement).disabled).toBe(false));
    expect(document.querySelector('.grip')).toBeNull();
    await fireEvent.pointerDown(cog, { button: 0 });
    expect(api.startWidgetDrag).not.toHaveBeenCalled();
    await fireEvent.click(cog);
    const settings = await panel().findByRole('button', { name: 'Settings' });
    await waitFor(() => expect(settings.getAttribute('aria-current')).toBe('page'));
    await waitFor(() => expect(document.activeElement).toBe(settings));
    expect(api.savePassage).not.toHaveBeenCalled();
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
    await selectView('Write');
    expect((panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe(original.text);
  });

  it('focuses the writing input again after native activation and keeps the caret at the end', async () => {
    let open: (() => void) | undefined;
    let focus: ((focused: boolean) => void) | undefined;
    let pending: QuickCaptureRequest = null;
    const original = { draftId: receipt.captureId, revision: 2, text: 'Existing draft.', pasteHint: null };
    const api = apiWith({
      loadOrdinaryDraft: vi.fn().mockResolvedValue(original),
      consumeQuickCaptureRequest: vi.fn(async () => { const result = pending; pending = null; return result; }),
      onOpenQuickCapture: vi.fn(async (handler) => { open = handler; return () => undefined; }),
      onWindowFocusChanged: vi.fn(async (handler) => { focus = handler; return () => undefined; }),
    });
    await renderCapture(api);
    await waitFor(() => expect(open).toBeTypeOf('function'));
    pending = { kind: 'open' };
    open?.();
    const editor = await panel().findByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    await waitFor(() => expect(document.activeElement).toBe(editor));
    expect(editor.selectionStart).toBe(original.text.length);
    (panel().getByRole('button', { name: 'Save capture' }) as HTMLButtonElement).focus();
    focus?.(true);
    await waitFor(() => expect(document.activeElement).toBe(editor));
    expect(editor.selectionStart).toBe(original.text.length);
    expect(editor.selectionEnd).toBe(original.text.length);
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
  });

  it('keeps Settings focused when a late native focus event arrives', async () => {
    let focus: ((focused: boolean) => void) | undefined;
    const api = apiWith({ onWindowFocusChanged: vi.fn(async (handler) => { focus = handler; return () => undefined; }) });
    await renderCapture(api);
    const cog = await toolbar().findByRole('button', { name: 'Open Capture settings' });
    await waitFor(() => expect((cog as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(cog);
    const settings = await panel().findByRole('button', { name: 'Settings' });
    await waitFor(() => expect(document.activeElement).toBe(settings));
    focus?.(true);
    expect(settings.getAttribute('aria-current')).toBe('page');
    expect(document.activeElement).toBe(settings);
  });

  it('shows that an installed newer release requires quitting and reopening Capture', async () => {
    const api = apiWith({ getReleaseStatus: vi.fn().mockResolvedValue({ managed: true, runningVersion: '0.1.4', currentVersion: '0.1.5', previousVersion: '0.1.3', rollbackAvailable: true }) });
    await renderCapture(api);
    const cog = await toolbar().findByRole('button', { name: 'Open Capture settings' });
    await waitFor(() => expect((cog as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(cog);
    expect(await panel().findByText('Update installed. Quit and reopen Capture to load 0.1.5.')).toBeDefined();
    await waitFor(() => expect(api.getReleaseStatus).toHaveBeenCalledTimes(2));
  });

  it('saves what an early selection shortcut read and leaves the panel closed', async () => {
    const api = apiWith({
      consumeQuickCaptureRequest: vi.fn().mockResolvedValueOnce({ kind: 'selection', requestId: 'native-snapshot' }).mockResolvedValue(null),
      savePassage: vi.fn().mockResolvedValue(savedPassage),
    });
    await renderCapture(api);
    expect((await toolbar().findByRole('status')).textContent).toBe('Saved');
    expect(api.savePassage).toHaveBeenCalledExactlyOnceWith('native-snapshot');
    expect(panelWindow().hidden).toBe(true);
    expect(api.updateOrdinaryDraft).not.toHaveBeenCalled();
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
  });

  it('opens the writing view from Settings to comment on a passage and focuses the end for comments', async () => {
    const selected: import('./lib/types').OrdinaryDraft = {
      draftId: receipt.captureId, revision: 1, text: '“Quoted browser passage.”\n\n--- Firefox · Disposable article\nhttps://example.test/article\n\n', pasteHint: null,
      selectionSource: { action: 'save', source: {
        method: 'desktop_accessibility_selection', observedAtMs: 1, availability: 'available', confidence: 'exact',
        producer: { kind: 'desktop', identity: 'pandatask-capture', version: '0.1.8' },
        application: 'Firefox', title: 'Disposable article', url: 'https://example.test/article', quote: { exact: 'Quoted browser passage.' },
      } },
    };
    const api = apiWith(selecting(selected));
    await renderCapture(api);
    const cog = await toolbar().findByRole('button', { name: 'Open Capture settings' });
    await waitFor(() => expect((cog as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(cog);
    await waitFor(() => expect(panel().getByRole('button', { name: 'Settings', current: 'page' })).toBeDefined());
    await commentOnSelection();
    const editor = panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    await waitFor(() => expect(editor.value).toBe(selected.text));
    await waitFor(() => expect(document.activeElement).toBe(editor));
    expect(editor.closest('form')?.hidden).toBe(false);
    expect(editor.selectionStart).toBe(selected.text.length);
    expect(editor.selectionEnd).toBe(selected.text.length);
    expect(panel().getByLabelText('Selection source URL or document').textContent).toBe('https://example.test/article');
    expect(panel().getByText(/Source: Firefox · Disposable article/)).toBeDefined();
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
    await fireEvent.input(editor, { target: { value: `${selected.text}\nMy comment.` } });
    expect(panel().getByLabelText('Selection source URL or document').textContent).toBe('https://example.test/article');
    expect(panel().getByText('Source: Firefox · Disposable article')).toBeDefined();
    expect(editor.value).toContain('My comment.');
    await fireEvent.input(editor, { target: { value: '' } });
    expect(panel().queryByLabelText('Selection source URL or document')).toBeNull();
  });

  it.each([
    ['Firefox', 'Example article — Mozilla Firefox', 'Example article', 'Source: Example article — Mozilla Firefox'],
    ['Reader', 'Reading room', 'Example article', 'Source: Reader · Reading room · Example article'],
  ])('names a source without saying the same thing twice (%s)', async (application, window, title, line) => {
    const api = apiWith();
    vi.mocked(api.loadOrdinaryDraft).mockResolvedValue({
      draftId: receipt.captureId, revision: 1, text: 'Passage', pasteHint: null,
      selectionSource: { action: 'save', source: {
        method: 'desktop_accessibility_selection', observedAtMs: 1, availability: 'available', confidence: 'exact',
        producer: { kind: 'desktop', identity: 'pandatask-capture', version: '0.4.1' }, application, window, title,
      } },
    });
    await renderCapture(api);
    await openPanel();
    await waitFor(() => expect(panel().getByText(line)).toBeDefined());
  });

  it('counts as open until the native close has finished', async () => {
    const closing = deferred<void>();
    const api = apiWith({ setPanelOpen: vi.fn((open: boolean) => open ? Promise.resolve() : closing.promise) });
    await renderCapture(api);
    await openPanel();
    const editor = panel().getByLabelText('What do you want to remember?');
    await waitFor(() => expect(document.activeElement).toBe(editor));
    await closePanel();
    await waitFor(() => expect(api.setPanelOpen).toHaveBeenLastCalledWith(false));
    expect(panelWindow().hidden).toBe(false);
    expect(blocked(toolbar().getByRole('button', { name: 'Open quick capture' }))).toBe(true);
    closing.resolve();
    await panelClosed();
    await waitFor(() => expect(blocked(toolbar().getByRole('button', { name: 'Open quick capture' }))).toBe(false));
  });

  it('protects current edits before a passage joins them', async () => {
    const api = apiWith({
      savePassage: vi.fn().mockResolvedValueOnce({ status: 'empty' }).mockResolvedValue(savedPassage),
      movePassageToDraft: vi.fn(async (_captureId, id, revision): Promise<SelectionDraftResult> => (
        { status: 'imported', draft: { draftId: id, revision: revision + 1, text: 'My unfinished thought.\n\nSelected elsewhere.', pasteHint: null }, primary: false, sourceUnknown: false }
      )),
    });
    await renderCapture(api);
    await openPanel();
    const editor = await panel().findByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    await fireEvent.input(editor, { target: { value: 'My unfinished thought.' } });
    await commentOnSelection('Add to draft');
    await waitFor(() => expect(editor.value).toBe('My unfinished thought.\n\nSelected elsewhere.'));
    expect(api.movePassageToDraft).toHaveBeenCalledExactlyOnceWith(savedPassage.captureId, receipt.captureId, 1);
    const protectOrder = vi.mocked(api.updateOrdinaryDraft).mock.invocationCallOrder[0];
    expect(protectOrder).toBeLessThan(vi.mocked(api.movePassageToDraft).mock.invocationCallOrder[0]);
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
  });

  it('saves a passage once however often its shortcut is announced, and leaves the open draft alone', async () => {
    let open: (() => void) | undefined;
    let pending: QuickCaptureRequest = null;
    const api = apiWith({
      consumeQuickCaptureRequest: vi.fn(async () => { const request = pending; pending = null; return request; }),
      onOpenQuickCapture: vi.fn(async (handler) => { open = handler; return () => undefined; }),
      savePassage: vi.fn(async (requestId): Promise<PassageResult> => requestId ? savedPassage : { status: 'empty' }),
    });
    await renderCapture(api);
    await openPanel();
    const editor = await panel().findByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    await fireEvent.input(editor, { target: { value: 'My unfinished thought.' } });
    pending = { kind: 'selection', requestId: 'immutable-snapshot' };
    open?.(); open?.();
    await toolbar().findByRole('button', { name: 'Undo' });
    expect(api.savePassage).toHaveBeenCalledTimes(2); // one pencil read, one shortcut
    expect(api.savePassage).toHaveBeenLastCalledWith('immutable-snapshot');
    expect(editor.value).toBe('My unfinished thought.');
    expect(panelWindow().hidden).toBe(false);
  });

  it('waits for an in-flight Save before saving what a shortcut read', async () => {
    let open: (() => void) | undefined;
    let pending: QuickCaptureRequest = null;
    const next = { draftId: '01993a2c-0d40-7000-9000-000000000099', revision: 0, text: '', pasteHint: null };
    const commit = deferred<{ receipt: CaptureReceipt; draft: typeof next }>();
    const api = apiWith({
      consumeQuickCaptureRequest: vi.fn(async () => { const result = pending; pending = null; return result; }),
      onOpenQuickCapture: vi.fn(async (handler) => { open = handler; return () => undefined; }),
      commitOrdinaryDraft: vi.fn(() => commit.promise),
      savePassage: vi.fn(async (requestId): Promise<PassageResult> => requestId ? savedPassage : { status: 'empty' }),
    });
    await renderCapture(api);
    await openPanel();
    await fireEvent.input(await panel().findByLabelText('What do you want to remember?'), { target: { value: 'The Note I am saving.' } });
    await fireEvent.click(panel().getByRole('button', { name: 'Save capture' }));
    await waitFor(() => expect(api.commitOrdinaryDraft).toHaveBeenCalledOnce());
    pending = { kind: 'selection', requestId: 'next-selection' };
    open?.();
    await waitFor(() => expect(api.consumeQuickCaptureRequest).toHaveBeenCalledTimes(2));
    expect(api.savePassage).toHaveBeenCalledTimes(1);
    commit.resolve({ receipt, draft: next });
    await waitFor(() => expect(api.savePassage).toHaveBeenLastCalledWith('next-selection'));
    expect(api.commitOrdinaryDraft).toHaveBeenCalledOnce();
    expect(api.updateOrdinaryDraft).toHaveBeenCalledTimes(1);
  });

  it('opens an unchanged draft when a shortcut snapshot reports protected text', async () => {
    const api = apiWith({
      consumeQuickCaptureRequest: vi.fn().mockResolvedValueOnce({ kind: 'selection', requestId: 'secure' }).mockResolvedValue(null),
      loadOrdinaryDraft: vi.fn().mockResolvedValue({ draftId: receipt.captureId, revision: 2, text: 'Keep this draft.', pasteHint: null }),
      savePassage: vi.fn().mockResolvedValue({ status: 'secure' }),
    });
    await renderCapture(api);
    await waitFor(() => expect(panelWindow().hidden).toBe(false));
    expect((panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe('Keep this draft.');
    expect(captureStatus().textContent).toContain('protected password');
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
  });

  it('moves a passage into the draft before opening the editor and waits for explicit Save', async () => {
    const imported = { draftId: receipt.captureId, revision: 1, text: 'A selected passage.\nCafé 世界', pasteHint: null };
    const api = apiWith({
      ...selecting(imported),
      commitOrdinaryDraft: vi.fn().mockResolvedValue({ receipt, draft: { ...imported, revision: 0, text: '' } }),
    });
    await renderCapture(api);
    await commentOnSelection();
    const editor = await panel().findByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    expect(editor.value).toBe(imported.text);
    expect(api.movePassageToDraft).toHaveBeenCalledWith(savedPassage.captureId, receipt.captureId, 0);
    const readOrder = vi.mocked(api.movePassageToDraft).mock.invocationCallOrder[0];
    const expandOrder = vi.mocked(api.setPanelOpen).mock.invocationCallOrder[0];
    expect(readOrder).toBeLessThan(expandOrder);
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
    expect(api.saveTextCapture).not.toHaveBeenCalled();
    await waitFor(() => expect(document.activeElement).toBe(editor));
    await fireEvent.click(panel().getByRole('button', { name: 'Save capture' }));
    await waitFor(() => expect(api.commitOrdinaryDraft).toHaveBeenCalledWith(receipt.captureId, 1));
  });

  describe('a passage saved from a selection', () => {
    const passage = () => toolbar().queryByRole('status');

    it('is saved with the panel closed, and delivered when its time on the toolbar is over', async () => {
      vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'], shouldAdvanceTime: true });
      try {
        const api = apiWith({ savePassage: vi.fn().mockResolvedValue(savedPassage) });
        await renderCapture(api);
        await clickToolbar('Open quick capture');
        expect((await toolbar().findByRole('status')).textContent).toBe('Saved');
        expect(panelWindow().hidden).toBe(true);
        expect(toolbar().queryByRole('button', { name: 'Add a task' })).toBeNull();
        await vi.advanceTimersByTimeAsync(5_000);
        // Someone is about to choose, so the time starts again.
        await fireEvent.pointerMove(passage()!);
        await vi.advanceTimersByTimeAsync(5_000);
        expect(api.releasePassage).not.toHaveBeenCalled();
        await vi.advanceTimersByTimeAsync(2_500);
        expect(api.releasePassage).toHaveBeenCalledExactlyOnceWith(savedPassage.captureId);
        await waitFor(() => expect(passage()).toBeNull());
        expect(toolbar().getByRole('button', { name: 'Add a task' })).toBeDefined();
        expect(api.undoPassage).not.toHaveBeenCalled();
      } finally { vi.useRealTimers(); }
    });

    it('leaves the pencil in its place for the next one', async () => {
      const next = { ...savedPassage, captureId: '01993a2c-0d40-7000-9000-000000000599' };
      const api = apiWith({ savePassage: vi.fn().mockResolvedValueOnce(savedPassage).mockResolvedValueOnce(next) });
      await renderCapture(api);
      await clickToolbar('Open quick capture');
      await toolbar().findByRole('button', { name: 'Undo' });
      await clickToolbar('Open quick capture');
      await waitFor(() => expect(api.savePassage).toHaveBeenCalledTimes(2));
      await clickToolbar('Undo');
      await waitFor(() => expect(api.undoPassage).toHaveBeenCalledExactlyOnceWith(next.captureId));
      expect(panelWindow().hidden).toBe(true);
    });

    it('can be taken back', async () => {
      const api = apiWith({ savePassage: vi.fn().mockResolvedValue(savedPassage) });
      await renderCapture(api);
      await clickToolbar('Open quick capture');
      await clickToolbar('Undo');
      await waitFor(() => expect(api.undoPassage).toHaveBeenCalledExactlyOnceWith(savedPassage.captureId));
      await waitFor(() => expect(passage()).toBeNull());
      expect(api.releasePassage).not.toHaveBeenCalled();
      expect(panelWindow().hidden).toBe(true);
    });

    it('says so when it can no longer be taken back', async () => {
      const api = apiWith({ savePassage: vi.fn().mockResolvedValue(savedPassage), undoPassage: vi.fn().mockRejectedValue(new Error('On its way')) });
      await renderCapture(api);
      await clickToolbar('Open quick capture');
      await clickToolbar('Undo');
      expect(await toolbar().findByRole('button', { name: /The passage is still saved/ })).toBeDefined();
    });

    it('stays a note of its own when the draft has no room for it', async () => {
      const api = apiWith({ savePassage: vi.fn().mockResolvedValue(savedPassage), movePassageToDraft: vi.fn().mockResolvedValue({ status: 'oversize' }) });
      await renderCapture(api);
      await commentOnSelection();
      await waitFor(() => expect(captureStatus().textContent).toContain('The passage stays saved as a note.'));
      expect(api.releasePassage).toHaveBeenCalledExactlyOnceWith(savedPassage.captureId);
    });

    it('says when it was saved without a source', async () => {
      await renderCapture(apiWith({ savePassage: vi.fn().mockResolvedValue({ ...savedPassage, sourceUnknown: true }) }));
      await clickToolbar('Open quick capture');
      expect((await toolbar().findByRole('status')).textContent).toBe('No source');
    });

    it.each([
      ['saved' as const, 'already saved as a note of its own'],
      ['undone' as const, 'You took the selected passage back'],
      ['moved' as const, 'You moved the selected passage into a draft'],
    ])('opens an empty note when the pencil meets it again (%s)', async (fate, message) => {
      const api = apiWith({ savePassage: vi.fn().mockResolvedValue({ status: 'repeated', fate }) });
      await renderCapture(api);
      await openPanel();
      expect((panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe('');
      expect(captureStatus().textContent).toContain(message);
      expect(passage()).toBeNull();
    });

    it('leaves no old remark about it in the panel, and keeps other messages', async () => {
      const api = apiWith({ savePassage: vi.fn().mockResolvedValueOnce({ status: 'repeated', fate: 'saved' }).mockResolvedValue({ status: 'empty' }) });
      await renderCapture(api);
      await clickToolbar('Open quick capture');
      await waitFor(() => expect(captureStatus().textContent).toContain('already saved'));
      const text = panel().getByLabelText('What do you want to remember?');
      await fireEvent.keyDown(text, { key: 'Escape' });
      await panelClosed();
      await openPanel();
      expect(captureStatus().textContent).toBe('');
      await fireEvent.input(text, { target: { value: 'A thought' } });
      await fireEvent.keyDown(text, { key: 'Enter' });
      await panelClosed();
      await openPanel();
      expect(captureStatus().textContent).toContain('Saved');
    });

    it('is not saved again by the shortcut', async () => {
      const api = apiWith({
        consumeQuickCaptureRequest: vi.fn().mockResolvedValueOnce({ kind: 'selection', requestId: 'again' }).mockResolvedValue(null),
        savePassage: vi.fn().mockResolvedValue({ status: 'repeated', fate: 'saved' }),
      });
      await renderCapture(api);
      expect((await toolbar().findByRole('status')).textContent).toBe('Already saved');
      expect(toolbar().queryByRole('button', { name: 'Undo' })).toBeNull();
      expect(panelWindow().hidden).toBe(true);
    });

    it('can still be undone while the shortcut says that it is saved already', async () => {
      const again = { kind: 'selection', requestId: 'again' };
      let request: (() => void) | undefined;
      const api = apiWith({
        consumeQuickCaptureRequest: vi.fn().mockResolvedValueOnce(again).mockResolvedValueOnce(again).mockResolvedValue(null),
        savePassage: vi.fn().mockResolvedValueOnce(savedPassage).mockResolvedValue({ status: 'repeated', fate: 'saved' }),
        undoPassage: vi.fn().mockResolvedValue(undefined),
        onOpenQuickCapture: vi.fn(async (handler) => { request = handler; return () => undefined; }),
      });
      await renderCapture(api);
      await waitFor(() => expect(toolbar().queryByRole('status')?.textContent).toBe('Saved'));
      request?.();
      await waitFor(() => expect(toolbar().queryByRole('status')?.textContent).toBe('Already saved'));
      expect(api.releasePassage).not.toHaveBeenCalled();
      await clickToolbar('Undo');
      expect(api.undoPassage).toHaveBeenCalledExactlyOnceWith(savedPassage.captureId);
    });

    it('is not reached by a button pressed for the one before', async () => {
      const next = { ...savedPassage, captureId: '01993a2c-0d40-7000-9000-000000000201' };
      const api = apiWith({
        savePassage: vi.fn().mockResolvedValueOnce(savedPassage).mockResolvedValue(next),
        undoPassage: vi.fn().mockResolvedValue(undefined),
      });
      const commands = await renderCapture(api);
      await clickToolbar('Open quick capture');
      const first = (await commands.getToolbarState())!.passage!.shown;
      await clickToolbar('Open quick capture');
      await waitFor(async () => expect((await commands.getToolbarState())!.passage!.shown).not.toBe(first));
      await commands.requestPanelAction('passage-undo', first);
      expect(api.undoPassage).not.toHaveBeenCalled();
      await clickToolbar('Undo');
      expect(api.undoPassage).toHaveBeenCalledExactlyOnceWith(next.captureId);
    });

    it('turns an empty task draft into a note when there is nothing to save', async () => {
      const api = apiWith();
      await renderCapture(api);
      await clickToolbar('Add a task');
      await panel().findByLabelText('Task details');
      await clickToolbar('Open quick capture');
      expect(await panel().findByLabelText('What do you want to remember?')).toBeDefined();
    });
  });

  it('keeps an existing draft when a selection cannot be read', async () => {
    const original = { draftId: receipt.captureId, revision: 3, text: 'Already composing this thought.', pasteHint: null };
    const api = apiWith({ loadOrdinaryDraft: vi.fn().mockResolvedValue(original), savePassage: vi.fn().mockResolvedValue({ status: 'secure' }) });
    await renderCapture(api);
    await openPanel();
    expect((await panel().findByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe(original.text);
    expect(captureStatus().textContent).toContain('protected password');
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
  });

  it('groups recent captures by their page and shows how they begin, reading each once', async () => {
    const [first, second, third, own] = ['1', '2', '3', '4'].map((id, index) => ({ ...receipt, captureId: `01993a2c-0d40-7000-9000-00000000050${id}`, createdAtMs: 1_800_000_000_000 - index * 60_000 }));
    const page = { key: 'https://example.test/article', title: 'An article' };
    const api = apiWith({
      listCaptureReceipts: vi.fn().mockResolvedValue([first, own, second, third]),
      listCaptureSummaries: vi.fn().mockResolvedValue([
        { captureId: first.captureId, beginning: '“Newest passage”', source: page },
        { captureId: own.captureId, beginning: 'My own thought', source: null },
        { captureId: second.captureId, beginning: '“Older passage”', source: page },
      ]),
    });
    await renderCapture(api);
    await openPanel();
    expect(api.listCaptureSummaries).not.toHaveBeenCalled();
    await selectView('Recent');
    const article = within(await panel().findByRole('list', { name: 'An article' }));
    expect(article.getAllByRole('button').map((button) => button.querySelector('.receipt-beginning')?.textContent)).toEqual(['“Newest passage”', '“Older passage”']);
    expect(panel().getAllByRole('heading', { name: 'An article' })).toHaveLength(1);
    expect(panel().getByRole('button', { name: /My own thought/ })).toBeDefined();
    // One that cannot be read keeps its place and is not asked for again.
    expect(panel().getByRole('button', { name: /Picture or voice note/ })).toBeDefined();
    await selectView('Write');
    await selectView('Recent');
    await panel().findByRole('list', { name: 'An article' });
    expect(api.listCaptureSummaries).toHaveBeenCalledTimes(2);
    // What was read is not kept while the panel is closed.
    await closePanel();
    await panelClosed();
    await openPanel();
    await selectView('Recent');
    await panel().findByRole('list', { name: 'An article' });
    expect(api.listCaptureSummaries).toHaveBeenCalledTimes(3);
  });

  it('shows an added passage from its first line and keeps the cursor at the end', async () => {
    // One line of text is 20 pixels high here.
    const height = vi.spyOn(HTMLTextAreaElement.prototype, 'scrollHeight', 'get').mockImplementation(function (this: HTMLTextAreaElement) {
      return this.value.split('\n').length * 20;
    });
    try {
      const imported = { draftId: receipt.captureId, revision: 2, text: 'My own line\n\n“Passage”\n\n--- Firefox\n\n', pasteHint: null };
      const api = apiWith(selecting(imported));
      vi.mocked(api.loadOrdinaryDraft).mockResolvedValue({ ...imported, revision: 1, text: 'My own line' });
      await renderCapture(api);
      await commentOnSelection('Add to draft');
      const input = panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement;
      await waitFor(() => expect(input.value).toBe(imported.text));
      await waitFor(() => expect(input.scrollTop).toBe(40));
      expect(input.selectionStart).toBe(imported.text.length);
      expect(panelWindow().querySelectorAll('textarea')).toHaveLength(1);
    } finally { height.mockRestore(); }
  });

  it('reviews a primary selection without asserting an application source', async () => {
    const imported = { draftId: receipt.captureId, revision: 1, text: 'Linux primary selection text.', pasteHint: null };
    const api = apiWith(selecting(imported, { primary: true }));
    await renderCapture(api);
    await commentOnSelection();
    expect((await panel().findByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe(imported.text);
    expect(captureStatus().textContent).toContain('Selected text added to your draft');
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
  });

  it('does not start a second selection while the first is being read', async () => {
    const pending = deferred<PassageResult>();
    const api = apiWith({ savePassage: vi.fn(() => pending.promise) });
    await renderCapture(api);
    const open = await toolbar().findByRole('button', { name: 'Open quick capture' });
    await waitFor(() => expect((open as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(open);
    await waitFor(() => expect(api.savePassage).toHaveBeenCalledTimes(1));
    await fireEvent.click(open);
    expect(api.savePassage).toHaveBeenCalledTimes(1);
    pending.resolve({ status: 'empty' });
    await panel().findByLabelText('What do you want to remember?');
  });

  it('recovers a draft after a lost import response without automatically saving a Note', async () => {
    const oldDraft = { draftId: receipt.captureId, revision: 0, text: '', pasteHint: null };
    const staged = { ...oldDraft, revision: 1, text: 'A selection already protected by the native command.' };
    const api = apiWith({
      loadOrdinaryDraft: vi.fn().mockResolvedValueOnce(oldDraft).mockResolvedValue(staged),
      savePassage: vi.fn().mockResolvedValue(savedPassage),
      movePassageToDraft: vi.fn().mockRejectedValue(new Error('Lost response')),
      releasePassage: vi.fn().mockRejectedValue(new Error('It has moved')),
    });
    await renderCapture(api);
    await commentOnSelection();
    expect((await panel().findByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe(staged.text);
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
    expect(api.movePassageToDraft).toHaveBeenCalledOnce();
    await waitFor(() => expect(api.releasePassage).toHaveBeenCalledExactlyOnceWith(savedPassage.captureId));
    expect(captureStatus().textContent).not.toContain('stays saved as a note');
  });

  it('loads and saves non-secret presentation settings through the typed native API', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    await selectView('Settings');

    const alwaysOnTop = await panel().findByRole('checkbox', { name: 'Keep Capture above other windows' });
    expect((alwaysOnTop as HTMLInputElement).checked).toBe(true);
    await fireEvent.click(alwaysOnTop);

    await waitFor(() => expect(api.updateCapturePreferences).toHaveBeenCalledWith({ alwaysOnTop: false }));
    expect(panel().getByRole('status', { name: 'Capture settings status' }).textContent).toContain('Settings saved.');
  });

  it('surfaces a redacted tray quit block without exposing capture details', async () => {
    let blocked: (() => void) | undefined;
    const api = apiWith({
      onTrayQuitBlocked: vi.fn(async (handler) => {
        blocked = handler;
        return () => undefined;
      }),
    });
    await renderCapture(api);
    await waitFor(() => expect(blocked).toBeTypeOf('function'));
    blocked?.();
    await waitFor(() => expect(captureStatus().textContent).toContain('Finish or discard the voice note before quitting Capture.'));
  });

  it('still reaches Settings, closes and hides when the protected draft would not open', async () => {
    const api = apiWith({ loadOrdinaryDraft: vi.fn().mockRejectedValue(new Error('unreadable')) });
    await renderCapture(api);
    const problem = await toolbar().findByRole('button', { name: /Couldn’t open the protected draft/ });
    expect((toolbar().getByRole('button', { name: 'Choose screenshot action' }) as HTMLButtonElement).disabled).toBe(true);
    await fireEvent.click(problem);
    await waitFor(() => expect(panelWindow().hidden).toBe(false));
    await fireEvent.click(panel().getByRole('button', { name: 'Settings' }));
    expect(await panel().findByRole('heading', { name: 'Capture settings' })).toBeDefined();
    await fireEvent.click(panel().getByRole('button', { name: 'Close panel' }));
    await panelClosed();
    await clickToolbar('Open Capture settings');
    await waitFor(() => expect(panelWindow().hidden).toBe(false));
    await clickToolbar('Hide Capture');
    await waitFor(() => expect(api.hideCaptureWindow).toHaveBeenCalledOnce());
    expect(api.updateOrdinaryDraft).not.toHaveBeenCalled();
  });

  it('drops the question about replacing an image once that image is gone', async () => {
    const image = { attachment: { attachmentId: '01993a2c-0d40-7000-9000-0000000000a1', dimensions: { width: 10, height: 10 }, expectedSize: 100 } };
    const other = { attachment: { ...image.attachment, attachmentId: '01993a2c-0d40-7000-9000-0000000000a2' } };
    const base = { draftId: receipt.captureId, text: 'Look', pasteHint: null };
    const api = apiWith({
      loadOrdinaryDraft: vi.fn().mockResolvedValue({ ...base, revision: 1, screenshot: image }),
      pasteImageIntoDraft: vi.fn().mockResolvedValue({ status: 'occupied' }),
      removeDraftScreenshot: vi.fn().mockResolvedValue({ ...base, revision: 2, screenshot: null }),
      attachScreenshotToDraft: vi.fn().mockResolvedValue({ status: 'attached', draft: { ...base, revision: 3, screenshot: other } }),
    });
    await renderCapture(api);
    await openPanel();
    const data = { getData: () => '', types: ['Files'], files: [], items: [] };
    await fireEvent.paste(panel().getByLabelText('What do you want to remember?'), { clipboardData: data });
    await panel().findByRole('group', { name: 'Replace the attached image?' });
    await fireEvent.click(panel().getByRole('button', { name: 'Remove attached image' }));
    await waitFor(() => expect(panel().queryByLabelText('Attached image')).toBeNull());
    await fireEvent.click(panel().getByRole('button', { name: 'Attach screenshot to note' }));
    await waitFor(() => expect(panel().getByLabelText('Attached image')).toBeDefined());
    expect(panel().queryByRole('group', { name: 'Replace the attached image?' })).toBeNull();
  });

  describe('marking up a screenshot', () => {
    const image = { captureId: '01993a2c-0d40-7000-9000-000000000022', attachment: { attachmentId: '01993a2c-0d40-7000-9000-000000000023', role: 'screenshot' as const, mediaType: 'image/png', expectedSize: 10, sha256: 'a'.repeat(64), dimensions: { width: 600, height: 400 } } };
    const flat = new Uint8Array([1, 2, 3]);
    const pen = new Proxy({ measureText: () => ({ width: 50 }) } as Record<string, unknown>, { get: (target, key: string) => target[key] ?? (() => undefined), set: (target, key: string, value) => { target[key] = value; return true; } });

    beforeEach(() => {
      vi.stubGlobal('createImageBitmap', vi.fn(async () => ({ close: vi.fn() })));
      vi.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(pen as unknown as never);
      vi.spyOn(HTMLCanvasElement.prototype, 'toBlob').mockImplementation((done) => done({ arrayBuffer: async () => flat.buffer } as Blob));
      vi.spyOn(HTMLCanvasElement.prototype, 'getBoundingClientRect').mockReturnValue({ left: 0, top: 0, width: 600, height: 400 } as DOMRect);
      Element.prototype.setPointerCapture = vi.fn();
    });
    afterEach(() => { vi.unstubAllGlobals(); vi.restoreAllMocks(); });

    async function draw(from: [number, number], to: [number, number]) {
      const sheet = document.querySelector('.markup-sheet')!;
      await fireEvent.pointerDown(sheet, { button: 0, clientX: from[0], clientY: from[1] });
      await fireEvent.pointerMove(sheet, { clientX: to[0], clientY: to[1] });
      await fireEvent.pointerUp(sheet, { clientX: to[0], clientY: to[1] });
    }
    const editor = () => panel().findByRole('region', { name: 'Mark up the screenshot' });
    const withImage = (overrides: Partial<CaptureApi> = {}) => apiWith({
      loadOrdinaryDraft: vi.fn().mockResolvedValue({ draftId: receipt.captureId, revision: 4, text: 'Look here', pasteHint: null, title: 'Broken page', destination: 'task', screenshot: image }),
      replaceDraftScreenshot: vi.fn(async (draftId, revision) => ({ draftId, revision: revision + 1, text: 'Look here', pasteHint: null, title: 'Broken page', destination: 'task' as const, screenshot: { ...image, attachment: { ...image.attachment, attachmentId: '01993a2c-0d40-7000-9000-000000000044' } } })),
      ...overrides,
    });
    async function openEditor(api: CaptureApi) {
      await renderCapture(api);
      await openPanel();
      await fireEvent.click(panel().getByRole('button', { name: 'Mark up' }));
      await editor();
      await waitFor(() => expect((panel().getByRole('button', { name: 'Done' }) as HTMLButtonElement).disabled).toBe(false));
    }

    it('puts the marked picture in the place of the plain one and keeps the draft', async () => {
      const api = withImage();
      await openEditor(api);
      expect(api.setPanelMarkup).toHaveBeenLastCalledWith(true, 632, 554);
      await draw([20, 20], [200, 100]);
      expect(panel().getByRole('img', { name: 'Screenshot with one mark' })).toBeDefined();
      await fireEvent.click(panel().getByRole('button', { name: 'Done' }));
      await waitFor(() => expect(panel().queryByRole('region', { name: 'Mark up the screenshot' })).toBeNull());
      expect(api.replaceDraftScreenshot).toHaveBeenCalledExactlyOnceWith(receipt.captureId, 4, flat);
      expect(api.setPanelMarkup).toHaveBeenLastCalledWith(false, 0, 0);
      expect((panel().getByPlaceholderText('Details (optional)') as HTMLTextAreaElement).value).toBe('Look here');
      expect((panel().getByRole('textbox', { name: 'Task name' }) as HTMLInputElement).value).toBe('Broken page');
    });

    it('changes nothing without marks, or when they are discarded', async () => {
      const api = withImage();
      await openEditor(api);
      await fireEvent.click(panel().getByRole('button', { name: 'Done' }));
      await waitFor(() => expect(panel().queryByRole('region', { name: 'Mark up the screenshot' })).toBeNull());
      await fireEvent.click(panel().getByRole('button', { name: 'Mark up' }));
      await waitFor(() => expect((panel().getByRole('button', { name: 'Done' }) as HTMLButtonElement).disabled).toBe(false));
      await draw([20, 20], [200, 100]);
      await fireEvent.click(panel().getByRole('button', { name: 'Discard marks' }));
      await waitFor(() => expect(panel().queryByRole('region', { name: 'Mark up the screenshot' })).toBeNull());
      expect(api.replaceDraftScreenshot).not.toHaveBeenCalled();
    });

    it('takes back the last mark, and ignores a click that drew nothing', async () => {
      await openEditor(withImage());
      await draw([20, 20], [200, 100]);
      await draw([50, 50], [51, 50]);
      await draw([20, 20], [300, 200]);
      expect(panel().getByRole('img', { name: 'Screenshot with 2 marks' })).toBeDefined();
      await fireEvent.keyDown(window, { key: 'z', ctrlKey: true });
      expect(panel().getByRole('img', { name: 'Screenshot with one mark' })).toBeDefined();
      await fireEvent.click(panel().getByRole('button', { name: 'Undo' }));
      expect(panel().getByRole('button', { name: 'Back' })).toBeDefined();
    });

    it('writes words where they were asked for, and leaves none for Escape', async () => {
      await openEditor(withImage());
      await fireEvent.click(panel().getByRole('button', { name: 'Text' }));
      const sheet = document.querySelector('.markup-sheet')!;
      await fireEvent.click(sheet, { clientX: 100, clientY: 100 });
      const words = await panel().findByRole('textbox', { name: 'Words on the picture' });
      await fireEvent.input(words, { target: { value: 'Not this one' } });
      // Undo is for the words here, not for the marks on the picture.
      const execCommand = vi.fn();
      Object.assign(document, { execCommand });
      await fireEvent.keyDown(words, { key: 'z', ctrlKey: true });
      Reflect.deleteProperty(document, 'execCommand');
      expect(execCommand).toHaveBeenCalledWith('undo');
      await fireEvent.keyDown(words, { key: 'Enter' });
      expect(panel().getByRole('img', { name: 'Screenshot with one mark' })).toBeDefined();
      await fireEvent.click(sheet, { clientX: 100, clientY: 200 });
      await fireEvent.input(await panel().findByRole('textbox', { name: 'Words on the picture' }), { target: { value: 'Never mind' } });
      await fireEvent.keyDown(panel().getByRole('textbox', { name: 'Words on the picture' }), { key: 'Escape' });
      await waitFor(() => expect(panel().queryByRole('textbox', { name: 'Words on the picture' })).toBeNull());
      expect(panel().getByRole('img', { name: 'Screenshot with one mark' })).toBeDefined();
    });

    it('draws and writes with the keyboard alone', async () => {
      await openEditor(withImage());
      const sheet = panel().getByRole('application', { name: 'Drawing area' });
      sheet.focus();
      await fireEvent.keyDown(sheet, { key: 'ArrowLeft' });
      expect(panel().getByText(/Press Enter to start the mark/)).toBeDefined();
      await fireEvent.keyDown(sheet, { key: 'Enter' });
      for (let press = 0; press < 5; press += 1) await fireEvent.keyDown(sheet, { key: 'ArrowRight' });
      await fireEvent.keyDown(sheet, { key: 'Enter' });
      expect(panel().getByRole('img', { name: 'Screenshot with one mark' })).toBeDefined();
      await fireEvent.keyDown(sheet, { key: 'Enter' });
      await fireEvent.keyDown(sheet, { key: 'ArrowRight' });
      await fireEvent.keyDown(sheet, { key: 'Escape' });
      expect(panel().getByRole('img', { name: 'Screenshot with one mark' })).toBeDefined();
      await fireEvent.click(panel().getByRole('button', { name: 'Text' }));
      await fireEvent.keyDown(sheet, { key: 'Enter' });
      const words = await panel().findByRole('textbox', { name: 'Words on the picture' });
      await fireEvent.input(words, { target: { value: 'Here' } });
      await fireEvent.keyDown(words, { key: 'Enter' });
      expect(panel().getByRole('img', { name: 'Screenshot with 2 marks' })).toBeDefined();
      await waitFor(() => expect(document.activeElement).toBe(sheet));
      await fireEvent.keyDown(sheet, { key: 'Enter' });
      await fireEvent.keyDown(await panel().findByRole('textbox', { name: 'Words on the picture' }), { key: 'Escape' });
      await waitFor(() => expect(document.activeElement).toBe(sheet));
      expect(panel().getByRole('img', { name: 'Screenshot with 2 marks' })).toBeDefined();
    });

    it('waits while a voice note is being recorded, which the toolbar has to be able to stop', async () => {
      await renderCapture(withImage({ getAudioRecordingStatus: vi.fn().mockResolvedValue({ state: 'recording', elapsedMs: 1000 }) }));
      await openPanel();
      await waitFor(() => expect((panel().getByRole('button', { name: 'Mark up' }) as HTMLButtonElement).disabled).toBe(true));
    });

    it('keeps the marks when they could not be saved', async () => {
      const api = withImage({ replaceDraftScreenshot: vi.fn().mockRejectedValue(new Error('storage')) });
      await openEditor(api);
      await draw([20, 20], [200, 100]);
      await fireEvent.click(panel().getByRole('button', { name: 'Done' }));
      expect(await panel().findByText(/They are still here/)).toBeDefined();
      expect(panel().getByRole('img', { name: 'Screenshot with one mark' })).toBeDefined();
    });

    it('accepts a replacement whose answer was lost', async () => {
      const marked = { draftId: receipt.captureId, revision: 5, text: 'Look here', pasteHint: null, screenshot: { ...image, attachment: { ...image.attachment, attachmentId: '01993a2c-0d40-7000-9000-000000000055' } } };
      const load = vi.fn().mockResolvedValueOnce({ ...marked, revision: 4, screenshot: image }).mockResolvedValue(marked);
      await openEditor(withImage({ loadOrdinaryDraft: load, replaceDraftScreenshot: vi.fn().mockRejectedValue(new Error('lost')) }));
      await draw([20, 20], [200, 100]);
      await fireEvent.click(panel().getByRole('button', { name: 'Done' }));
      await waitFor(() => expect(panel().queryByRole('region', { name: 'Mark up the screenshot' })).toBeNull());
      expect(panel().getByText('Marks saved with the screenshot.')).toBeDefined();
    });

    it('comes back to the marks from the toolbar after the panel was closed', async () => {
      const api = withImage();
      await openEditor(api);
      await draw([20, 20], [200, 100]);
      await fireEvent.click(panel().getByRole('button', { name: 'Close panel' }));
      await panelClosed();
      vi.mocked(api.captureSelectionForNote).mockClear();
      await clickToolbar('Add a task');
      await waitFor(() => expect(panelWindow().hidden).toBe(false));
      expect(panel().getByRole('img', { name: 'Screenshot with one mark' })).toBeDefined();
      expect(api.setPanelMarkup).toHaveBeenLastCalledWith(true, 632, 554);
      expect(api.captureSelectionForNote).not.toHaveBeenCalled();
    });

    it('takes a screenshot straight into the editor, but not over one the draft holds', async () => {
      const api = apiWith();
      await renderCapture(api);
      await clickToolbar('Choose screenshot action');
      await clickToolbar('Screenshot to mark up');
      await editor();
      expect(api.attachScreenshotToDraft).toHaveBeenCalledOnce();
      cleanup();
      const full = withImage();
      await renderCapture(full);
      await clickToolbar('Choose screenshot action');
      await clickToolbar('Screenshot to mark up');
      expect(await panel().findByText(/already holds a screenshot/)).toBeDefined();
      expect(full.attachScreenshotToDraft).not.toHaveBeenCalled();
    });
  });

  describe('formatting', () => {
    const editor = () => panel().getByLabelText<HTMLTextAreaElement>('What do you want to remember?');
    const toggle = () => panel().getByRole('button', { name: 'Formatting' });
    async function write(text: string, start = text.length, end = start) {
      await fireEvent.input(editor(), { target: { value: text } });
      editor().setSelectionRange(start, end);
    }

    it('marks the words, turns itself on, and saves the note as Markdown', async () => {
      const api = apiWith();
      await renderCapture(api);
      await openPanel();
      expect(toggle().getAttribute('aria-pressed')).toBe('false');
      expect(panel().queryByRole('button', { name: 'Bold' })).toBeNull();
      await write('Order the chairs', 0, 5);
      await fireEvent.keyDown(editor(), { key: 'b', code: 'KeyB', ctrlKey: true });
      expect(editor().value).toBe('**Order** the chairs');
      expect([editor().selectionStart, editor().selectionEnd]).toEqual([2, 7]);
      expect(toggle().getAttribute('aria-pressed')).toBe('true');
      await fireEvent.click(panel().getByRole('button', { name: 'Bulleted list' }));
      expect(editor().value).toBe('- **Order** the chairs');
      await fireEvent.keyDown(editor(), { key: 'Enter' });
      await panelClosed();
      expect(api.updateOrdinaryDraft).toHaveBeenLastCalledWith(expect.any(String), expect.any(Number), '- **Order** the chairs', null, null, null, 'markdown');
      // The next note starts plain.
      await openPanel();
      expect(toggle().getAttribute('aria-pressed')).toBe('false');
    });

    it('goes on with a list on Shift and Enter, only while it is on', async () => {
      const api = apiWith();
      await renderCapture(api);
      await openPanel();
      await write('- chairs');
      await fireEvent.keyDown(editor(), { key: 'Enter', shiftKey: true });
      expect(editor().value).toBe('- chairs');
      await fireEvent.click(toggle());
      await fireEvent.keyDown(editor(), { key: 'Enter', shiftKey: true });
      expect(editor().value).toBe('- chairs\n- ');
      expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
    });

    it('can be turned off, which sends the signs as they are', async () => {
      const api = apiWith();
      await renderCapture(api);
      await openPanel();
      await write('2 * 3 = 6');
      await fireEvent.click(toggle());
      await fireEvent.click(toggle());
      await fireEvent.click(panel().getByRole('button', { name: 'Save capture' }));
      await panelClosed();
      expect(api.updateOrdinaryDraft).toHaveBeenLastCalledWith(expect.any(String), expect.any(Number), '2 * 3 = 6', null, null, null, null);
    });

    it('takes back typing and formatting in every text box', async () => {
      const execCommand = vi.fn();
      Object.assign(document, { execCommand });
      try {
        await renderCapture(apiWith());
        await openPanel();
        for (const box of [editor(), panel().getByRole('textbox', { name: 'Title (optional)' })]) {
          execCommand.mockClear();
          for (const keys of [{ key: 'z' }, { key: 'Z', shiftKey: true }, { key: 'y' }]) await fireEvent.keyDown(box, { ...keys, ctrlKey: true });
          await fireEvent.keyDown(box, { key: 'z' });
          expect(execCommand.mock.calls).toEqual([['undo'], ['redo'], ['redo']]);
        }
        execCommand.mockClear();
        await fireEvent.keyDown(toggle(), { key: 'z', ctrlKey: true });
        expect(execCommand).not.toHaveBeenCalled();
      } finally {
        Reflect.deleteProperty(document, 'execCommand');
      }
    });

    it('comes back with a protected draft', async () => {
      const api = apiWith({ loadOrdinaryDraft: vi.fn().mockResolvedValue({ draftId: receipt.captureId, revision: 4, text: '**Chairs**', pasteHint: null, contentFormat: 'markdown' }) });
      await renderCapture(api);
      await openPanel();
      expect(toggle().getAttribute('aria-pressed')).toBe('true');
      expect(panel().getByRole('group', { name: 'Formatting' })).toBeDefined();
    });
  });

  describe('titles and tasks', () => {
    const title = () => panel().getByRole('textbox', { name: /^(Title \(optional\)|Task name)$/ }) as HTMLInputElement;
    const kind = (name: 'Note' | 'Task') => within(panel().getByRole('group', { name: 'What to capture' })).getByRole('button', { name });

    it('saves a note with its title', async () => {
      const api = apiWith();
      await renderCapture(api);
      await openPanel();
      await fireEvent.input(title(), { target: { value: '  Committee\tnotes ' } });
      await fireEvent.input(panel().getByLabelText('What do you want to remember?'), { target: { value: 'Bring the list' } });
      await fireEvent.click(panel().getByRole('button', { name: 'Save capture' }));
      await panelClosed();
      expect(api.updateOrdinaryDraft).toHaveBeenLastCalledWith(expect.any(String), expect.any(Number), 'Bring the list', null, 'Committee notes', null, null);
      await openPanel();
      expect(title().value).toBe('');
    });

    it('opens a task from the toolbar at its name, and Enter there adds it', async () => {
      const api = apiWith();
      await renderCapture(api);
      await clickToolbar('Add a task');
      await waitFor(() => expect(panelWindow().hidden).toBe(false));
      expect(kind('Task').getAttribute('aria-pressed')).toBe('true');
      expect(panel().getByRole('button', { name: 'Save capture' }).textContent).toContain('Add task');
      await waitFor(() => expect(document.activeElement).toBe(title()));
      await fireEvent.input(title(), { target: { value: 'Call the printer' } });
      await fireEvent.keyDown(title(), { key: 'Enter' });
      await panelClosed();
      expect(api.updateOrdinaryDraft).toHaveBeenLastCalledWith(expect.any(String), expect.any(Number), 'Call the printer', null, null, 'task', null);
      expect(api.commitOrdinaryDraft).toHaveBeenCalledOnce();
      // The next capture is a note again.
      await openPanel();
      expect(kind('Note').getAttribute('aria-pressed')).toBe('true');
    });

    it('asks for a name before a task that is only a screenshot', async () => {
      const api = apiWith();
      await renderCapture(api);
      await openPanel();
      await fireEvent.click(kind('Task'));
      expect(panel().queryByRole('button', { name: 'Start voice note' })).toBeNull();
      await fireEvent.click(panel().getByRole('button', { name: 'Attach screenshot to task' }));
      await waitFor(() => expect(panel().getByLabelText('Attached image')).toBeDefined());
      expect(panel().getByText(/saves with this task/)).toBeDefined();
      await fireEvent.click(panel().getByRole('button', { name: 'Save capture' }));
      expect(panel().getByText('Give the task a name first.')).toBeDefined();
      expect(document.activeElement).toBe(title());
      expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
      await fireEvent.input(title(), { target: { value: 'Broken page' } });
      await fireEvent.click(panel().getByRole('button', { name: 'Save capture' }));
      await waitFor(() => expect(api.commitOrdinaryDraft).toHaveBeenCalledOnce());
      expect(api.updateOrdinaryDraft).toHaveBeenLastCalledWith(expect.any(String), expect.any(Number), '', null, 'Broken page', 'task', null);
    });

    it('turns a started note into a task when asked, and never the other way round', async () => {
      const api = apiWith();
      await renderCapture(api);
      await openPanel();
      await fireEvent.input(panel().getByLabelText('What do you want to remember?'), { target: { value: 'Half a thought' } });
      await clickToolbar('Add a task');
      expect(await panel().findByText(/Your draft is a task now/)).toBeDefined();
      expect((panel().getByLabelText('Task details') as HTMLTextAreaElement).value).toBe('Half a thought');
      await clickToolbar('Open quick capture');
      await waitFor(() => expect(api.savePassage).toHaveBeenCalledTimes(2));
      expect(api.captureSelectionForNote).toHaveBeenCalledOnce();
      expect(kind('Task').getAttribute('aria-pressed')).toBe('true');
      await fireEvent.click(kind('Note'));
      expect((panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe('Half a thought');
    });

    it('restores the title and the kind of a protected draft', async () => {
      const api = apiWith({ loadOrdinaryDraft: vi.fn().mockResolvedValue({ draftId: receipt.captureId, revision: 4, text: 'Details', title: 'Order paper', destination: 'task', pasteHint: null }) });
      await renderCapture(api);
      await openPanel();
      expect(title().value).toBe('Order paper');
      expect(kind('Task').getAttribute('aria-pressed')).toBe('true');
      await fireEvent.click(panel().getByRole('button', { name: 'Close panel' }));
      await panelClosed();
      expect(api.updateOrdinaryDraft).not.toHaveBeenCalled();
    });

    it('says in Recent that a capture is a task and where it went', async () => {
      const api = apiWith({
        listCaptureReceipts: vi.fn().mockResolvedValue([receipt]),
        listCaptureDestinations: vi.fn().mockResolvedValue([{ captureId: receipt.captureId, profileId: null, state: 'accepted', errorCode: null, noteId: null, noteVersion: null, taskId: 77, requestDigest: null, nextRetryAtMs: null }]),
        getCapture: vi.fn().mockResolvedValue({ ...receipt, text: 'Glossy, A4', title: 'Order paper', destination: 'task' }),
      });
      await renderCapture(api);
      await openPanel();
      await fireEvent.click(panel().getByRole('button', { name: 'Recent' }));
      await fireEvent.click(await panel().findByRole('button', { name: /In your Pandatask Inbox/ }));
      expect(await panel().findByText('Order paper')).toBeDefined();
      expect(panel().getByText('Task for your Inbox')).toBeDefined();
      await fireEvent.click(panel().getByRole('button', { name: 'Open in Pandatask' }));
      expect(api.openCaptureNote).toHaveBeenCalledWith(receipt.captureId);
    });

    it('names this computer in Settings', async () => {
      const api = apiWith();
      await renderCapture(api);
      await clickToolbar('Open Capture settings');
      const field = await panel().findByRole('textbox', { name: /Name of this computer/ });
      await fireEvent.change(field, { target: { value: ' Study laptop ' } });
      await waitFor(() => expect(api.updateCapturePreferences).toHaveBeenCalledWith({ clientName: 'Study laptop' }));
    });
  });

  it('uses ordinary editor paste as the fallback and saves the pasted draft durably', async () => {
    const api = apiWith();
    await renderCapture(api);

    expect(panel().queryByRole('button', { name: /paste copied text/i, hidden: true })).toBeNull();
    expect(panel().queryByRole('button', { name: /save copy/i, hidden: true })).toBeNull();
    await openPanel();
    const textarea = panel().getByLabelText('What do you want to remember?');
    await fireEvent.input(textarea, { target: { value: 'Text pasted from another application' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });

    await waitFor(() => expect(api.saveTextCapture).toHaveBeenCalledWith('Text pasted from another application'));
    await panelClosed();
  });

  it('retains bounded synchronous paste format hints without changing native paste or storing raw HTML', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    const textarea = panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    textarea.value = 'Before  after';
    textarea.setSelectionRange(7, 7);
    const file = new File(['not persisted'], 'research.pdf', { type: 'application/pdf', lastModified: 123 });

    await pasteEvent(textarea, {
      'text/plain': 'pasted fact',
      'text/uri-list': '# ignored comment\nhttps://reported.example.test/a\nfile:///not-a-source',
      'text/html': '<a href="https://linked.example.test/b">pasted fact</a><script>private raw html</script>',
    }, [file]);
    await fireEvent.input(textarea, { target: { value: 'Before pasted fact after' } });

    expect(panel().getByText(/Paste includes 1 reported link.*1 content link.*1 file metadata item/i)).toBeDefined();
    await fireEvent.keyDown(textarea, { key: 'Enter' });
    await waitFor(() => expect(api.saveTextCapture).toHaveBeenCalledWith(
      'Before pasted fact after',
      expect.objectContaining({
        pastedFragment: 'pasted fact',
        postPasteDraft: 'Before pasted fact after',
        pasteContext: {
          offeredFormats: ['text/plain', 'text/uri-list', 'text/html', 'Files'],
          clipboardReportedUris: ['https://reported.example.test/a'],
          htmlContentLinks: ['https://linked.example.test/b'],
          files: [{ name: 'research.pdf', mediaType: 'application/pdf', size: 13, lastModified: 123 }],
        },
      }),
    ));
    const hint = (api.saveTextCapture as ReturnType<typeof vi.fn>).mock.calls[0][1];
    expect(JSON.stringify(hint)).not.toContain('<script>');
    expect(JSON.stringify(hint)).not.toContain('private raw html');
  });

  it('drops a paste hint on a later edit while still saving the ordinary draft', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    const textarea = panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    await pasteEvent(textarea, { 'text/plain': 'pasted fact', 'text/uri-list': 'https://reported.example.test/a' });
    await fireEvent.input(textarea, { target: { value: 'pasted fact' } });
    await fireEvent.input(textarea, { target: { value: 'pasted fact, edited' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });

    await waitFor(() => expect(api.saveTextCapture).toHaveBeenCalledWith('pasted fact, edited'));
    expect(panel().queryByText(/Paste includes/i)).toBeNull();
  });

  it('omits malformed or oversized optional paste metadata without blocking a text save', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    const textarea = panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    await pasteEvent(textarea, {
      'text/plain': 'safe paste',
      'text/uri-list': `https://safe.example.test/${'x'.repeat(3_000)}`,
      'text/html': `<a href="https://linked.example.test/${'x'.repeat(70_000)}">oversized</a>`,
    });
    await fireEvent.input(textarea, { target: { value: 'safe paste' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });

    await waitFor(() => expect(api.saveTextCapture).toHaveBeenCalledWith(
      'safe paste',
      expect.objectContaining({ pasteContext: { offeredFormats: ['text/plain', 'text/uri-list', 'text/html'] } }),
    ));
  });

  it('shows the screenshot choices in the toolbar itself, with arrow keys and Escape', async () => {
    const api = apiWith();
    const commands = await renderCapture(api);
    const trigger = toolbar().getByRole('button', { name: 'Choose screenshot action' });
    await waitFor(() => expect((trigger as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(trigger);
    const only = await toolbar().findByRole('button', { name: 'Screenshot only' });
    await waitFor(() => expect(document.activeElement).toBe(only));
    expect(commands.setToolbarMenu).toHaveBeenLastCalledWith(true);
    expect(toolbar().queryByRole('button', { name: 'Add a task' })).toBeNull();
    expect(toolbar().getByRole('button', { name: 'Open quick capture' })).toBeDefined();
    expect(panelWindow().hidden).toBe(true);
    await fireEvent.keyDown(only, { key: 'ArrowRight' });
    expect(document.activeElement).toBe(toolbar().getByRole('button', { name: 'Screenshot to mark up' }));
    await fireEvent.keyDown(document.activeElement!, { key: 'Escape' });
    await waitFor(() => expect(toolbar().queryByRole('toolbar', { name: 'Screenshot actions' })).toBeNull());
    expect(commands.setToolbarMenu).toHaveBeenLastCalledWith(false);
    await waitFor(() => expect(document.activeElement).toBe(toolbar().getByRole('button', { name: 'Choose screenshot action' })));
    expect(api.takeScreenshot).not.toHaveBeenCalled();
  });

  it('cancels attaching a screenshot without closing the panel or losing a draft', async () => {
    const api = apiWith({ attachScreenshotToDraft: vi.fn().mockResolvedValue({ status: 'cancelled' }) });
    await renderCapture(api);
    await openPanel();
    const editor = panel().getByLabelText('What do you want to remember?');
    await fireEvent.input(editor, { target: { value: 'Keep this thought.' } });
    await fireEvent.click(panel().getByRole('button', { name: 'Attach screenshot to note' }));
    await waitFor(() => expect(panel().getByLabelText('Capture status').textContent).toContain('cancelled'));
    expect((editor as HTMLTextAreaElement).value).toBe('Keep this thought.');
    expect(panelWindow().hidden).toBe(false);
  });

  it('goes back from the screenshot choices to the whole toolbar', async () => {
    const api = apiWith();
    await renderCapture(api);
    await clickToolbar('Choose screenshot action');
    await fireEvent.click(await toolbar().findByRole('button', { name: 'Back to the toolbar' }));
    await clickToolbar('Open quick capture');
    await waitFor(() => expect(api.setPanelOpen).toHaveBeenLastCalledWith(true));
    expect(api.takeScreenshot).not.toHaveBeenCalled();
  });

  it('keeps a cancelled screenshot compact and never creates an annotation', async () => {
    const api = apiWith({ takeScreenshotWithAnnotation: vi.fn().mockResolvedValue({ status: 'cancelled' }) });
    await renderCapture(api);
    await waitFor(() => expect((toolbar().getByRole('button', { name: 'Choose screenshot action' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(toolbar().getByRole('button', { name: 'Choose screenshot action' }));
    await fireEvent.click(await toolbar().findByRole('button', { name: 'Screenshot + text' }));
    await waitFor(() => expect(api.takeScreenshotWithAnnotation).toHaveBeenCalledWith('write'));
    await waitFor(() => expect((toolbar().getByRole('button', { name: 'Choose screenshot action' }) as HTMLButtonElement).disabled).toBe(false));
    expect(panel().queryByLabelText('Annotation for saved screenshot')).toBeNull();
    expect(panelWindow().hidden).toBe(true);
    expect(api.setPanelOpen).not.toHaveBeenCalledWith(true);
    expect(toolbar().queryByRole('toolbar', { name: 'Screenshot actions' })).toBeNull();
  });

  it('leaves the screenshot choices when another window takes over, and hides both windows', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    await clickToolbar('Choose screenshot action');
    await toolbar().findByRole('toolbar', { name: 'Screenshot actions' });
    await fireEvent.blur(window);
    await waitFor(() => expect(toolbar().queryByRole('toolbar', { name: 'Screenshot actions' })).toBeNull());
    await clickToolbar('Hide Capture');
    await waitFor(() => expect(api.hideCaptureWindow).toHaveBeenCalledTimes(1));
    await panelClosed();
  });

  it('takes the screenshot even when the desktop refuses the toolbar the keyboard', async () => {
    const api = apiWith();
    await renderCapture(api, { setToolbarMenu: vi.fn().mockRejectedValue(new Error('compositor refused')) });
    await clickToolbar('Choose screenshot action');
    await fireEvent.click(await toolbar().findByRole('button', { name: 'Screenshot only' }));
    await waitFor(() => expect(api.takeScreenshot).toHaveBeenCalledTimes(1));
  });

  it('offers an explicit plain Snap action from the compact toolbar without exposing a path', async () => {
    const api = apiWith();
    await renderCapture(api);

    await waitFor(() => expect((toolbar().getByRole('button', { name: 'Choose screenshot action' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(toolbar().getByRole('button', { name: 'Choose screenshot action' }));
    await fireEvent.click(await toolbar().findByRole('button', { name: 'Screenshot only' }));
    await waitFor(() => expect(api.takeScreenshot).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(toolbar().queryByRole('button', { name: 'Screenshot picker open' })).toBeNull());
    expect(panelWindow().hidden).toBe(true);
    const screenshotButton = await toolbar().findByRole('button', { name: 'Choose screenshot action' });
    expect(screenshotButton.classList).not.toContain('toolbar-button--saved');
    expect(screenshotButton.classList).not.toContain('toolbar-button--recording');
    expect(panel().queryByText(/\/home\//i)).toBeNull();
  });

  it('captures Snap + write first, then saves a separate durable annotation child', async () => {
    const parentCaptureId = '01993a2c-0d40-7000-9000-000000000151';
    const api = apiWith({
      takeScreenshotWithAnnotation: vi.fn().mockResolvedValue({
        status: 'saved',
        captureId: parentCaptureId,
        bytes: 4_096,
        width: 1200,
        height: 800,
        state: 'saved',
        annotationIntent: {
          parentCaptureId,
          intentId: '01993a2c-0d40-7000-9000-000000000152',
          mode: 'write',
        },
      }),
    });
    await renderCapture(api);

    await waitFor(() => expect((toolbar().getByRole('button', { name: 'Choose screenshot action' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(toolbar().getByRole('button', { name: 'Choose screenshot action' }));
    await fireEvent.click(await toolbar().findByRole('button', { name: 'Screenshot + text' }));
    await waitFor(() => expect(api.takeScreenshotWithAnnotation).toHaveBeenCalledWith('write'));

    const annotation = await panel().findByLabelText('Annotation for saved screenshot');
    await fireEvent.input(annotation, { target: { value: 'The paragraph to revisit.' } });
    await fireEvent.click(panel().getByRole('button', { name: 'Save annotation' }));

    await waitFor(() => expect(api.updateAnnotationDraft).toHaveBeenCalledWith(parentCaptureId, 'The paragraph to revisit.'));
    await waitFor(() => expect(api.saveAnnotationText).toHaveBeenCalledWith(parentCaptureId, 'The paragraph to revisit.'));
    await waitFor(() => expect(panel().queryByLabelText('Annotation for saved screenshot')).toBeNull());
  });

  it('lets an annotation be discarded without deleting the prior screenshot', async () => {
    const parentCaptureId = '01993a2c-0d40-7000-9000-000000000161';
    const api = apiWith({
      takeScreenshotWithAnnotation: vi.fn().mockResolvedValue({
        status: 'saved',
        captureId: parentCaptureId,
        bytes: 4_096,
        width: 1200,
        height: 800,
        state: 'saved',
        annotationIntent: {
          parentCaptureId,
          intentId: '01993a2c-0d40-7000-9000-000000000162',
          mode: 'write',
        },
      }),
    });
    await renderCapture(api);

    await waitFor(() => expect((toolbar().getByRole('button', { name: 'Choose screenshot action' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(toolbar().getByRole('button', { name: 'Choose screenshot action' }));
    await fireEvent.click(await toolbar().findByRole('button', { name: 'Screenshot + text' }));
    await fireEvent.click(await panel().findByRole('button', { name: 'Discard annotation' }));

    await waitFor(() => expect(api.discardAnnotationIntent).toHaveBeenCalledWith(parentCaptureId));
    expect(api.deleteCapture).not.toHaveBeenCalled();
  });

  it('resumes an encrypted pending write annotation after reopening the widget', async () => {
    const parentCaptureId = '01993a2c-0d40-7000-9000-000000000166';
    const api = apiWith({
      listPendingAnnotationIntents: vi.fn().mockResolvedValue([{
        parentCaptureId,
        intentId: '01993a2c-0d40-7000-9000-000000000167',
        mode: 'write',
        draft: 'A durably saved draft from before restart.',
      }]),
    });
    await renderCapture(api);

    await openPanel();
    const annotation = await panel().findByLabelText('Annotation for saved screenshot');
    expect((annotation as HTMLTextAreaElement).value).toBe('A durably saved draft from before restart.');
    await fireEvent.input(annotation, { target: { value: 'A revised draft.' } });
    await fireEvent.click(panel().getByRole('button', { name: 'Save annotation' }));
    await waitFor(() => expect(api.saveAnnotationText).toHaveBeenCalledWith(parentCaptureId, 'A revised draft.'));
  });

  it('flushes a dirty screenshot draft before collapse and remains expanded when protection fails', async () => {
    const parentCaptureId = '01993a2c-0d40-7000-9000-000000000168';
    const update = deferred<void>();
    const api = apiWith({
      listPendingAnnotationIntents: vi.fn().mockResolvedValue([{
        parentCaptureId,
        intentId: '01993a2c-0d40-7000-9000-000000000169',
        mode: 'write',
        draft: 'durably saved before this edit',
      }]),
      updateAnnotationDraft: vi.fn().mockReturnValue(update.promise),
    });
    await renderCapture(api);

    await openPanel();
    const annotation = await panel().findByLabelText('Annotation for saved screenshot');
    vi.mocked(api.setPanelOpen).mockClear();
    await fireEvent.input(annotation, { target: { value: 'newest private edit' } });
    expect(panel().getByText('Draft has unsaved changes.')).toBeDefined();

    await closePanel();
    await waitFor(() => expect(api.updateAnnotationDraft).toHaveBeenCalledWith(parentCaptureId, 'newest private edit'));
    expect(panel().getByText('Protecting draft…')).toBeDefined();
    expect(api.setPanelOpen).not.toHaveBeenCalledWith(false);

    update.reject(new Error('durable write unavailable'));
    await waitFor(() => expect(panel().getByText('Draft couldn’t be protected; keep this panel open.')).toBeDefined());
    expect(panel().getByLabelText('Annotation for saved screenshot')).toBeDefined();
    expect(api.setPanelOpen).not.toHaveBeenCalledWith(false);
  });

  it('collapses only after the dirty screenshot draft has been protected', async () => {
    const parentCaptureId = '01993a2c-0d40-7000-9000-000000000170';
    const update = deferred<void>();
    const api = apiWith({
      listPendingAnnotationIntents: vi.fn().mockResolvedValue([{
        parentCaptureId,
        intentId: '01993a2c-0d40-7000-9000-000000000171',
        mode: 'write',
        draft: '',
      }]),
      updateAnnotationDraft: vi.fn().mockReturnValue(update.promise),
    });
    await renderCapture(api);

    await openPanel();
    const annotation = await panel().findByLabelText('Annotation for saved screenshot');
    vi.mocked(api.setPanelOpen).mockClear();
    await fireEvent.input(annotation, { target: { value: 'keep this before toolbar' } });
    await closePanel();
    await waitFor(() => expect(api.updateAnnotationDraft).toHaveBeenCalledWith(parentCaptureId, 'keep this before toolbar'));
    expect(api.setPanelOpen).not.toHaveBeenCalledWith(false);

    update.resolve();
    await waitFor(() => expect(api.setPanelOpen).toHaveBeenLastCalledWith(false));
    expect(toolbar().getByRole('toolbar', { name: 'Capture toolbar' })).toBeDefined();
  });

  it('records a Snap + speak child only after the screenshot intent exists', async () => {
    const parentCaptureId = '01993a2c-0d40-7000-9000-000000000171';
    const api = apiWith({
      takeScreenshotWithAnnotation: vi.fn().mockResolvedValue({
        status: 'saved',
        captureId: parentCaptureId,
        bytes: 4_096,
        width: 1200,
        height: 800,
        state: 'saved',
        annotationIntent: {
          parentCaptureId,
          intentId: '01993a2c-0d40-7000-9000-000000000172',
          mode: 'speak',
        },
      }),
    });
    await renderCapture(api);

    await waitFor(() => expect((toolbar().getByRole('button', { name: 'Choose screenshot action' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(toolbar().getByRole('button', { name: 'Choose screenshot action' }));
    await fireEvent.click(await toolbar().findByRole('button', { name: 'Screenshot + audio' }));
    await waitFor(() => expect(api.takeScreenshotWithAnnotation).toHaveBeenCalledWith('speak'));
    await waitFor(() => expect((panel().getByRole('button', { name: 'Start recording' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(panel().getByRole('button', { name: 'Start recording' }));
    await waitFor(() => expect(api.startAudioCapture).toHaveBeenCalledTimes(1));
    await fireEvent.click(await panel().findByRole('button', { name: 'Stop and save' }));

    await waitFor(() => expect(api.stopAudioCaptureForAnnotation).toHaveBeenCalledWith(parentCaptureId));
    expect(api.stopAudioCapture).not.toHaveBeenCalled();
    expect(panel().queryByRole('button', { name: 'Start recording' })).toBeNull();
  });

  it('does not run another native capture or hide while the screenshot picker is pending', async () => {
    const screenshot = deferred<{
      status: 'saved';
      captureId: string;
      bytes: number;
      width: number;
      height: number;
      state: 'saved';
    }>();
    const api = apiWith({ takeScreenshot: vi.fn().mockReturnValue(screenshot.promise) });
    await renderCapture(api);

    await waitFor(() => expect((toolbar().getByRole('button', { name: 'Choose screenshot action' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(toolbar().getByRole('button', { name: 'Choose screenshot action' }));
    await fireEvent.click(await toolbar().findByRole('button', { name: 'Screenshot only' }));
    await waitFor(() => expect(api.takeScreenshot).toHaveBeenCalledTimes(1));
    expect(toolbar().queryByRole('toolbar', { name: 'Screenshot actions' })).toBeNull();
    expect((toolbar().getByRole('button', { name: 'Screenshot picker open' }) as HTMLButtonElement).disabled).toBe(true);
    const hide = toolbar().getByRole('button', { name: 'Wait for the screenshot picker before hiding Capture' });
    expect((hide as HTMLButtonElement).disabled).toBe(true);
    await fireEvent.click(hide);
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();

    screenshot.resolve({
      status: 'saved',
      captureId: '01993a2c-0d40-7000-9000-000000000141',
      bytes: 4_096,
      width: 1200,
      height: 800,
      state: 'saved',
    });
    await panelClosed();
  });

  it('starts and saves an explicit voice note from the toolbar without opening the panel', async () => {
    const api = apiWith();
    await renderCapture(api);

    const microphone = toolbar().getByRole('button', { name: 'Start voice note' });
    await fireEvent.click(microphone);
    await waitFor(() => expect(api.startAudioCapture).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(toolbar().getByRole('button', { name: 'Stop and save voice note' }).classList).toContain('toolbar-circle--recording'));
    expect(panelWindow().hidden).toBe(true);

    await waitFor(() => expect(toolbar().getByRole('button', { name: 'Stop and save voice note' })).toBeDefined());
    await fireEvent.click(toolbar().getByRole('button', { name: 'Stop and save voice note' }));

    await waitFor(() => expect(api.stopAudioCapture).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(toolbar().getByRole('button', { name: 'Open quick capture' }).className).toBe('toolbar-circle'));
    expect(toolbar().getByRole('button', { name: 'Start voice note' })).toBeDefined();
    expect(panelWindow().hidden).toBe(true);
  });

  it('does not permit hiding Capture while a voice note needs a visible stop or discard decision', async () => {
    const api = apiWith();
    await renderCapture(api);

    await fireEvent.click(toolbar().getByRole('button', { name: 'Start voice note' }));
    await waitFor(() => expect(toolbar().getByRole('button', { name: 'Stop and save voice note' })).toBeDefined());
    const blockedHide = toolbar().getByRole('button', { name: 'Stop or discard the voice note before hiding Capture' });
    expect((blockedHide as HTMLButtonElement).disabled).toBe(true);
    await fireEvent.click(blockedHide);
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();

    await fireEvent.click(toolbar().getByRole('button', { name: 'Stop and save voice note' }));
    await waitFor(() => expect(toolbar().getByRole('button', { name: 'Hide Capture' })).toBeDefined());
    expect((toolbar().getByRole('button', { name: 'Hide Capture' }) as HTMLButtonElement).disabled).toBe(false);
  });

  it('does not run a second audio operation while an explicit start is pending', async () => {
    const start = deferred<{ state: 'recording'; elapsedMs: number; sampleRateHz: number }>();
    const api = apiWith({ startAudioCapture: vi.fn().mockReturnValue(start.promise) });
    await renderCapture(api);

    const microphone = toolbar().getByRole('button', { name: 'Start voice note' });
    await fireEvent.click(microphone);
    await fireEvent.click(microphone);
    await waitFor(() => expect(api.startAudioCapture).toHaveBeenCalledTimes(1));

    start.resolve({ state: 'recording', elapsedMs: 0, sampleRateHz: 16_000 });
    await waitFor(() => expect(toolbar().getByRole('button', { name: 'Stop and save voice note' })).toBeDefined());
  });

  it('keeps a finalized local voice note visible for retry or explicit discard after a save failure', async () => {
    const api = apiWith({
      stopAudioCapture: vi.fn().mockRejectedValue(new Error('pre-commit storage failure')),
      getAudioRecordingStatus: vi.fn()
        .mockResolvedValueOnce({ state: 'idle', elapsedMs: 0 })
        .mockResolvedValueOnce({ state: 'finalizing', elapsedMs: 250, sampleRateHz: 16_000 }),
    });
    await renderCapture(api);
    await waitFor(() => expect(api.getAudioRecordingStatus).toHaveBeenCalledTimes(1));

    await fireEvent.click(toolbar().getByRole('button', { name: 'Start voice note' }));
    await waitFor(() => expect(toolbar().getByRole('button', { name: 'Stop and save voice note' })).toBeDefined());
    await fireEvent.click(toolbar().getByRole('button', { name: 'Stop and save voice note' }));

    const retryButton = await toolbar().findByRole('button', { name: 'Retry saving voice note' });
    expect(retryButton.classList).toContain('toolbar-circle--attention');
    expect(retryButton.classList).not.toContain('toolbar-circle--recording');
    expect(
      (toolbar().getByRole('button', {
        name: 'Stop or discard the voice note before hiding Capture',
      }) as HTMLButtonElement).disabled,
    ).toBe(true);
    await openPanel();
    expect(panel().getByText('Voice note finalized locally — retry save or discard it.')).toBeDefined();
    expect(toolbar().getByRole('button', { name: 'Discard current voice note' })).toBeDefined();
  });

  it('reports a post-commit attachment-journal repair as durable acceptance', async () => {
    const api = apiWith({
      stopAudioCapture: vi.fn().mockResolvedValue({
        captureId: '01993a2c-0d40-7000-9000-000000000099',
        durationMs: 250,
        bytes: 8_044,
        state: 'repair_pending',
      }),
    });
    await renderCapture(api);

    await fireEvent.click(toolbar().getByRole('button', { name: 'Start voice note' }));
    await waitFor(() => expect(toolbar().getByRole('button', { name: 'Stop and save voice note' })).toBeDefined());
    await fireEvent.click(toolbar().getByRole('button', { name: 'Stop and save voice note' }));

    await openPanel();
    await waitFor(() => expect(captureStatus().textContent).toContain('durably accepted'));
  });

  it('offers explicit discard only after expanding an active voice note', async () => {
    const api = apiWith({ getAudioRecordingStatus: vi.fn().mockResolvedValue({ state: 'recording', elapsedMs: 2_000, sampleRateHz: 16_000 }) });
    await renderCapture(api);
    await openPanel();

    await waitFor(() => expect(toolbar().getByRole('button', { name: 'Discard current voice note' })).toBeDefined());
    await fireEvent.click(toolbar().getByRole('button', { name: 'Discard current voice note' }));
    await waitFor(() => expect(api.cancelAudioCapture).toHaveBeenCalledTimes(1));
    expect(captureStatus().textContent).toContain('Voice note discarded');
  });

  it('does not let a delayed older recording status overwrite a completed stop', async () => {
    const oldStatus = deferred<{ state: 'recording'; elapsedMs: number; sampleRateHz: number }>();
    const api = apiWith({ getAudioRecordingStatus: vi.fn().mockReturnValueOnce(oldStatus.promise) });
    await renderCapture(api);

    await fireEvent.click(toolbar().getByRole('button', { name: 'Start voice note' }));
    await waitFor(() => expect(toolbar().getByRole('button', { name: 'Stop and save voice note' })).toBeDefined());
    await fireEvent.click(toolbar().getByRole('button', { name: 'Stop and save voice note' }));
    await waitFor(() => expect(api.stopAudioCapture).toHaveBeenCalledTimes(1));
    oldStatus.resolve({ state: 'recording', elapsedMs: 9_000, sampleRateHz: 16_000 });

    await waitFor(() => expect(toolbar().getByRole('button', { name: 'Start voice note' })).toBeDefined());
  });

  it('does not let a delayed older recording status overwrite an explicit discard', async () => {
    const oldStatus = deferred<{ state: 'recording'; elapsedMs: number; sampleRateHz: number }>();
    const api = apiWith({ getAudioRecordingStatus: vi.fn().mockReturnValueOnce(oldStatus.promise) });
    await renderCapture(api);

    await fireEvent.click(toolbar().getByRole('button', { name: 'Start voice note' }));
    await waitFor(() => expect(toolbar().getByRole('button', { name: 'Stop and save voice note' })).toBeDefined());
    await openPanel();
    await fireEvent.click(toolbar().getByRole('button', { name: 'Discard current voice note' }));
    await waitFor(() => expect(api.cancelAudioCapture).toHaveBeenCalledTimes(1));
    oldStatus.resolve({ state: 'recording', elapsedMs: 9_000, sampleRateHz: 16_000 });

    await waitFor(() => expect(toolbar().queryByRole('button', { name: 'Discard current voice note' })).toBeNull());
  });

  it('suppresses status polling throughout delayed stop and discard operations', async () => {
    const stop = deferred<{
      captureId: string;
      durationMs: number;
      bytes: number;
      state: 'saved';
    }>();
    const discard = deferred<boolean>();
    const api = apiWith({
      stopAudioCapture: vi.fn().mockReturnValue(stop.promise),
      cancelAudioCapture: vi.fn().mockReturnValue(discard.promise),
    });
    await renderCapture(api);
    await waitFor(() => expect(api.getAudioRecordingStatus).toHaveBeenCalledTimes(1));

    await fireEvent.click(toolbar().getByRole('button', { name: 'Start voice note' }));
    await waitFor(() => expect(toolbar().getByRole('button', { name: 'Stop and save voice note' })).toBeDefined());
    await fireEvent.click(toolbar().getByRole('button', { name: 'Stop and save voice note' }));
    await waitFor(() => expect(api.stopAudioCapture).toHaveBeenCalledTimes(1));
    const callsDuringStop = vi.mocked(api.getAudioRecordingStatus).mock.calls.length;
    await new Promise((resolve) => window.setTimeout(resolve, 850));
    expect(api.getAudioRecordingStatus).toHaveBeenCalledTimes(callsDuringStop);
    stop.resolve({
      captureId: '01993a2c-0d40-7000-9000-000000000105',
      durationMs: 250,
      bytes: 8_044,
      state: 'saved',
    });
    await waitFor(() => expect(toolbar().getByRole('button', { name: 'Start voice note' })).toBeDefined());

    await fireEvent.click(toolbar().getByRole('button', { name: 'Start voice note' }));
    await waitFor(() => expect(toolbar().getByRole('button', { name: 'Stop and save voice note' })).toBeDefined());
    await openPanel();
    await fireEvent.click(toolbar().getByRole('button', { name: 'Discard current voice note' }));
    await waitFor(() => expect(api.cancelAudioCapture).toHaveBeenCalledTimes(1));
    const callsDuringDiscard = vi.mocked(api.getAudioRecordingStatus).mock.calls.length;
    await new Promise((resolve) => window.setTimeout(resolve, 850));
    expect(api.getAudioRecordingStatus).toHaveBeenCalledTimes(callsDuringDiscard);
    discard.resolve(true);
    await waitFor(() => expect(toolbar().queryByRole('button', { name: 'Discard current voice note' })).toBeNull());
  });

  it('expands and focuses the draft when the native quick-capture event arrives', async () => {
    let openQuickCapture: (() => void) | undefined;
    let nativeRequestPending = false;
    const api = apiWith({
      consumeQuickCaptureRequest: vi.fn(async () => {
        const pending = nativeRequestPending;
        nativeRequestPending = false;
        return pending ? { kind: 'open' as const } : null;
      }),
      onOpenQuickCapture: vi.fn(async (handler) => {
        openQuickCapture = handler;
        return () => undefined;
      }),
    });
    await renderCapture(api);

    await waitFor(() => expect(openQuickCapture).toBeTypeOf('function'));
    nativeRequestPending = true;
    openQuickCapture?.();

    const textarea = await panel().findByLabelText('What do you want to remember?');
    await waitFor(() => expect(document.activeElement).toBe(textarea));
    expect(api.setPanelOpen).toHaveBeenLastCalledWith(true);
  });

  it('loads each pending browser append once, then acknowledges it after applying it', async () => {
    const appendIntent = {
      captureId: '01993a2c-0d40-7000-9000-000000000002',
      text: 'Selected browser text',
    };
    const api = apiWith({ listPendingAppendIntents: vi.fn().mockResolvedValue([appendIntent]) });
    await renderCapture(api);

    await openPanel();
    const textarea = await panel().findByLabelText('What do you want to remember?');
    await waitFor(() => expect((textarea as HTMLTextAreaElement).value).toBe('Selected browser text'));
    await waitFor(() => expect(api.acknowledgeAppendIntent).toHaveBeenCalledWith(appendIntent.captureId));

    await closePanel();
    await panelClosed();
    await openPanel();
    expect((panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe('Selected browser text');
    expect(api.acknowledgeAppendIntent).toHaveBeenCalledTimes(1);
  });

  it('keeps the old backend disabled while local capture is available', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    await selectView('Settings');
    expect(panel().getByLabelText('Pandatask REST address')).toBeDefined();
    expect(panel().queryByLabelText('Carlina address')).toBeNull();
    expect(api.connectPandatask).not.toHaveBeenCalled();
  });

  it('shows granted portal bindings and offers configuration explicitly', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    await selectView('Settings');
    await fireEvent.click(await panel().findByRole('button', { name: 'Configure shortcuts' }));
    expect(api.configureShortcuts).toHaveBeenCalledOnce();
    expect(panel().getAllByText('Selection: Ctrl+Alt+Shift+Space').length).toBeGreaterThan(0);
  });

  it('reports denied portal shortcuts without claiming a default works', async () => {
    const api = apiWith({ getShortcutStatus: vi.fn().mockResolvedValue({ backend: 'portal', state: 'denied', portalVersion: 2, openLabel: null, selectionLabel: null, canConfigure: true }) });
    await renderCapture(api);
    await openPanel();
    await selectView('Settings');
    expect(await panel().findByText('portal: denied')).toBeDefined();
    await fireEvent.click(panel().getByRole('button', { name: 'Reconnect shortcuts' }));
    expect(api.retryShortcuts).toHaveBeenCalledOnce();
  });

  it('reports deliverable and unsupported attachment captures separately', async () => {
    const api = apiWith({
      getDeliveryStatus: vi.fn().mockResolvedValue({
        state: 'paired',
        profiles: [], unassignedCount: 0, attentionCount: 2, acceptedCount: 0,
        baseUrl: 'https://carlina.example/',
        pendingCount: 1,
        unsupportedCount: 2,
      }),
    });
    await renderCapture(api);

    await openPanel();
    await selectView('Settings');
    await waitFor(() => {
      const summary = panel().getByText(/1 queued/).textContent;
      expect(summary).toContain('1 queued');
      expect(summary).toContain('2 need attention');
    });
  });

  it('retries acknowledgement without duplicating a durable append in one live session', async () => {
    const appendIntent = {
      captureId: '01993a2c-0d40-7000-9000-000000000003',
      text: 'Durably pending selection',
    };
    const api = apiWith({
      listPendingAppendIntents: vi.fn().mockResolvedValue([appendIntent]),
      acknowledgeAppendIntent: vi.fn()
        .mockRejectedValueOnce(new Error('temporarily unavailable'))
        .mockResolvedValue(undefined),
    });
    await renderCapture(api);

    await openPanel();
    await waitFor(() => expect(api.acknowledgeAppendIntent).toHaveBeenCalledTimes(1));
    await closePanel();
    await panelClosed();
    await openPanel();

    expect((panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe('Durably pending selection');
    await waitFor(() => expect(api.acknowledgeAppendIntent).toHaveBeenCalledTimes(2));
  });

  it('opens for a shortcut that arrived before the panel was listening', async () => {
    const restoring = deferred<OrdinaryDraft>();
    let nativeRequestPending = true;
    const api = apiWith({
      loadOrdinaryDraft: vi.fn().mockReturnValue(restoring.promise),
      consumeQuickCaptureRequest: vi.fn(async () => {
        const pending = nativeRequestPending;
        nativeRequestPending = false;
        return pending ? { kind: 'open' as const } : null;
      }),
    });
    await renderCapture(api);
    // The toolbar already works, but nothing can be written before the draft is back.
    expect((toolbar().getByRole('button', { name: 'Start voice note' }) as HTMLButtonElement).disabled).toBe(false);
    expect(blocked(toolbar().getByRole('button', { name: 'Open quick capture' }))).toBe(true);
    expect(api.setPanelOpen).not.toHaveBeenCalled();

    restoring.resolve({ draftId: receipt.captureId, revision: 0, text: '', pasteHint: null });

    await waitFor(() => expect(panelWindow().hidden).toBe(false));
    await waitFor(() => expect(document.activeElement).toBe(panel().getByLabelText('What do you want to remember?')));
    expect(vi.mocked(api.setPanelOpen).mock.calls).toEqual([[true]]);
  });

  it('saves with Enter, then returns to the floating toolbar after the durable receipt returns', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    const textarea = panel().getByLabelText('What do you want to remember?');

    await fireEvent.input(textarea, { target: { value: 'Call Maria on Tuesday' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });

    await waitFor(() => expect(api.saveTextCapture).toHaveBeenCalledWith('Call Maria on Tuesday'));
    await panelClosed();
    expect(api.setPanelOpen).toHaveBeenLastCalledWith(false);
    await openPanel();
    expect(captureStatus().textContent).toContain('Saved');
    expect(panel().getByText(/Saved at/)).toBeDefined();
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();
  });

  it('does not clear the draft or hide until the save command resolves a receipt', async () => {
    const durableSave = deferred<CaptureReceipt>();
    const api = apiWith({ saveTextCapture: vi.fn().mockReturnValue(durableSave.promise) });
    await renderCapture(api);
    await openPanel();
    const textarea = panel().getByLabelText('What do you want to remember?');

    await fireEvent.input(textarea, { target: { value: 'Do this after lunch' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });

    expect((textarea as HTMLTextAreaElement).value).toBe('Do this after lunch');
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();

    durableSave.resolve(receipt);
    await panelClosed();
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();
  });

  it('keeps newer edits and the window open when a pending save resolves', async () => {
    const durableSave = deferred<CaptureReceipt>();
    const api = apiWith({ saveTextCapture: vi.fn().mockReturnValue(durableSave.promise) });
    await renderCapture(api);
    await openPanel();
    const textarea = panel().getByLabelText('What do you want to remember?');

    await fireEvent.input(textarea, { target: { value: 'First thought' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });
    await fireEvent.input(textarea, { target: { value: 'Second thought' } });

    durableSave.resolve(receipt);
    await waitFor(() => expect(captureStatus().textContent).toContain('newer draft kept'));
    expect((textarea as HTMLTextAreaElement).value).toBe('Second thought');
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();
    expect(panel().getByText(/Saved at/)).toBeDefined();
  });

  it('keeps a Shift+Enter line break in the draft instead of saving', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    const textarea = panel().getByLabelText('What do you want to remember?');

    await fireEvent.input(textarea, { target: { value: 'First line' } });
    await fireEvent.keyDown(textarea, { key: 'Enter', shiftKey: true });

    expect(api.saveTextCapture).not.toHaveBeenCalled();
    expect((textarea as HTMLTextAreaElement).value).toBe('First line');
  });

  it('rejects whitespace without clearing the draft', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    const textarea = panel().getByLabelText('What do you want to remember?');

    await fireEvent.input(textarea, { target: { value: '   \n  ' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });

    expect(api.saveTextCapture).not.toHaveBeenCalled();
    expect((textarea as HTMLTextAreaElement).value).toBe('   \n  ');
    expect(captureStatus().textContent).toContain('Add a thought first');
  });

  it('preserves the draft if the local save fails', async () => {
    const api = apiWith({ saveTextCapture: vi.fn().mockRejectedValue(new Error('unavailable')) });
    await renderCapture(api);
    await openPanel();
    const textarea = panel().getByLabelText('What do you want to remember?');

    await fireEvent.input(textarea, { target: { value: 'Do not lose this' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });

    expect((textarea as HTMLTextAreaElement).value).toBe('Do not lose this');
    await waitFor(() => expect(captureStatus().textContent).toContain('draft kept'));
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();
  });

  it('keeps the saved result and collapses without using the hide command', async () => {
    const api = apiWith({ hideCaptureWindow: vi.fn().mockRejectedValue(new Error('blocked')) });
    await renderCapture(api);
    await openPanel();
    const textarea = panel().getByLabelText('What do you want to remember?');

    await fireEvent.input(textarea, { target: { value: 'Saved despite window trouble' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });

    await panelClosed();
    expect(api.setPanelOpen).toHaveBeenLastCalledWith(false);
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();
  });

  it('keeps a truthful saved receipt if the compositor cannot close the panel after a save', async () => {
    const api = apiWith({
      setPanelOpen: vi.fn(async (nextOpen: boolean) => {
        if (!nextOpen) throw new Error('close rejected');
      }),
    });
    await renderCapture(api);
    await openPanel();
    const textarea = panel().getByLabelText('What do you want to remember?');

    await fireEvent.input(textarea, { target: { value: 'Committed once' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });

    await waitFor(() => expect(captureStatus().textContent).toContain('Saved locally'));
    expect(captureStatus().textContent).toContain('couldn’t close the panel');
    expect((panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe('');
    expect(panel().getByText(/Saved at/)).toBeDefined();
    expect(api.saveTextCapture).toHaveBeenCalledTimes(1);
  });

  it('only lets Escape collapse an empty, unchanged capture widget', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    const textarea = panel().getByLabelText('What do you want to remember?');

    await fireEvent.input(textarea, { target: { value: 'Keep the draft' } });
    await fireEvent.keyDown(textarea, { key: 'Escape' });
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();

    await fireEvent.input(textarea, { target: { value: '' } });
    await fireEvent.keyDown(textarea, { key: 'Escape' });
    await panelClosed();
    expect(api.setPanelOpen).toHaveBeenLastCalledWith(false);
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();
  });

  it('shows each view of the panel on its own', async () => {
    const api = apiWith({ listCaptureReceipts: vi.fn().mockResolvedValue([receipt]) });
    await renderCapture(api);
    expect(panelWindow().hidden).toBe(true);

    await openPanel();
    expect(api.setPanelOpen).toHaveBeenCalledWith(true);
    expect(panel().queryByRole('heading', { name: 'Recent captures' })).toBeNull();
    await selectView('Recent');
    expect(panel().getByRole('heading', { name: 'Recent captures' })).toBeDefined();
    await selectView('Settings');
    expect(panel().getByText('Recovery')).toBeDefined();

    await closePanel();
    await panelClosed();
    expect(api.setPanelOpen).toHaveBeenLastCalledWith(false);
  });

  it('requires explicit confirmation before applying a signed release update', async () => {
    const api = apiWith({
      checkForReleaseUpdate: vi.fn().mockResolvedValue({ available: true, version: '0.1.2', notes: 'Linux fixes.', reviewFingerprint: 'a'.repeat(64) }),
    });
    await renderCapture(api);
    await openPanel();
    await selectView('Settings');

    await waitFor(() => expect((panel().getByRole('button', { name: 'Check for updates' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(panel().getByRole('button', { name: 'Check for updates' }));
    await waitFor(() => expect(panel().getByRole('button', { name: 'Review 0.1.2' })).toBeDefined());
    expect(api.applyReleaseUpdate).not.toHaveBeenCalled();

    await fireEvent.click(panel().getByRole('button', { name: 'Review 0.1.2' }));
    expect(panel().getByText('Apply 0.1.2 and restart?')).toBeDefined();
    await fireEvent.click(panel().getByRole('button', { name: 'Apply and restart' }));
    await waitFor(() => expect(api.applyReleaseUpdate).toHaveBeenCalledTimes(1));
  });

  it('requires explicit confirmation before rolling back to the previous release', async () => {
    const api = apiWith({
      getReleaseStatus: vi.fn().mockResolvedValue({
        managed: true,
        runningVersion: '0.1.2',
        currentVersion: '0.1.2',
        previousVersion: '0.1.1',
        rollbackAvailable: true,
      }),
    });
    await renderCapture(api);
    await openPanel();
    await selectView('Settings');

    await waitFor(() => expect(panel().getByRole('button', { name: 'Review rollback to 0.1.1' })).toBeDefined());
    expect(api.rollbackRelease).not.toHaveBeenCalled();
    await fireEvent.click(panel().getByRole('button', { name: 'Review rollback to 0.1.1' }));
    expect(panel().getByText('Restore 0.1.1 and restart?')).toBeDefined();
    await fireEvent.click(panel().getByRole('button', { name: 'Roll back and restart' }));
    await waitFor(() => expect(api.rollbackRelease).toHaveBeenCalledTimes(1));
  });

  it('shows keyboard instructions and keeps the empty-editor Escape hint accessible', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();

    expect(panel().getByText('Shift + Enter').closest('p')?.id).toBe('capture-help');
    expect(panel().getByText('. Escape closes the panel when the capture is empty.').classList.contains('sr-only')).toBe(true);
  });

  it('hides without touching the draft', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    const textarea = panel().getByLabelText('What do you want to remember?');
    await fireEvent.input(textarea, { target: { value: 'Keep this exactly as written' } });
    await clickToolbar('Hide Capture');
    await waitFor(() => expect(api.hideCaptureWindow).toHaveBeenCalledTimes(1));
    expect((textarea as HTMLTextAreaElement).value).toBe('Keep this exactly as written');
  });

  it('closes the panel when the compositor asks, after protecting the draft', async () => {
    let request: ((kind: 'hide' | 'quit' | 'close') => void) | undefined;
    const api = apiWith({ onLifecycleRequest: vi.fn(async (handler) => { request = handler; return () => undefined; }) });
    await renderCapture(api);
    await openPanel();
    await fireEvent.input(panel().getByLabelText('What do you want to remember?'), { target: { value: 'Half a thought' } });
    request?.('close');
    await panelClosed();
    const saved = vi.mocked(api.updateOrdinaryDraft).mock;
    expect(saved.calls.at(-1)?.[2]).toBe('Half a thought');
    expect(saved.invocationCallOrder.at(-1)).toBeLessThan(vi.mocked(api.setPanelOpen).mock.invocationCallOrder.at(-1)!);
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();
  });

  it('tells the toolbar about a problem without sending it any captured text', async () => {
    const api = apiWith({ startAudioCapture: vi.fn().mockRejectedValue(new Error('no microphone')) });
    const commands = await renderCapture(api);
    await openPanel();
    await fireEvent.input(panel().getByLabelText('What do you want to remember?'), { target: { value: 'A private sentence' } });
    await closePanel();
    await panelClosed();
    await clickToolbar('Start voice note');
    const problem = await toolbar().findByRole('button', { name: /^Capture problem: Couldn’t start the microphone/ });
    expect(JSON.stringify(await commands.getToolbarState())).not.toContain('private sentence');
    await fireEvent.click(problem);
    await waitFor(() => expect(panelWindow().hidden).toBe(false));
    expect(captureStatus().textContent).toContain('Couldn’t start the microphone');
  });

  describe('the toolbar as a circle', () => {
    const circle = () => toolbar().getByRole('button', { name: 'Open quick capture' });
    const unfolded = () => toolbar().getByRole('toolbar', { name: 'Capture toolbar' }).classList.contains('toolbar--open');
    /** The compositor's side: where the pointer is, and which side has room. */
    async function renderCircle(api = apiWith()) {
      let pointer: (over: boolean) => void = () => undefined;
      let side: (left: boolean) => void = () => undefined;
      const setToolbarReach = vi.fn().mockResolvedValue(undefined);
      await renderCapture(api, {
        setToolbarReach,
        onToolbarPointer: async (handler) => { pointer = handler; return () => undefined; },
        onToolbarSide: async (handler) => { side = handler; return () => undefined; },
      });
      await waitFor(() => expect(blocked(circle())).toBe(false));
      return { api, setToolbarReach, pointer: (over: boolean) => pointer(over), side: (left: boolean) => side(left) };
    }

    it('is dragged by the circle, and a drag is no click', async () => {
      const { api, pointer } = await renderCircle();
      pointer(true);
      await waitFor(() => expect(unfolded()).toBe(true));
      await fireEvent.mouseDown(circle(), { button: 0, buttons: 1, clientX: 20, clientY: 20 });
      await fireEvent.mouseMove(circle(), { buttons: 1, clientX: 22, clientY: 21 });
      expect(api.startWidgetDrag).not.toHaveBeenCalled();
      // A quick pull is outside the circle by the time it is noticed.
      await fireEvent.mouseMove(document.body, { buttons: 1, clientX: 90, clientY: 21 });
      expect(api.startWidgetDrag).toHaveBeenCalledOnce();
      expect(unfolded()).toBe(false);
      await fireEvent.click(circle());
      expect(api.savePassage).not.toHaveBeenCalled();
      // The compositor keeps the end of a drag to itself, so the next press starts afresh.
      await fireEvent.mouseDown(circle(), { button: 0, buttons: 1, clientX: 20, clientY: 20 });
      await fireEvent.click(circle());
      await waitFor(() => expect(api.savePassage).toHaveBeenCalledOnce());
    });

    it('answers the keyboard at once after a drag', async () => {
      const { api } = await renderCircle();
      await fireEvent.mouseDown(circle(), { button: 0, buttons: 1, clientX: 20, clientY: 20 });
      await fireEvent.mouseMove(document.body, { buttons: 1, clientX: 90, clientY: 21 });
      expect(api.startWidgetDrag).toHaveBeenCalledOnce();
      await fireEvent.keyDown(circle(), { key: 'Enter' });
      await fireEvent.click(circle());
      await waitFor(() => expect(api.savePassage).toHaveBeenCalledOnce());
    });

    it('unfolds for the keyboard and folds up when it has gone', async () => {
      await renderCircle();
      const task = toolbar().getByRole('button', { name: 'Add a task' });
      await fireEvent.keyDown(document.body, { key: 'Tab' });
      task.focus();
      await fireEvent.keyUp(task, { key: 'Tab' });
      await waitFor(() => expect(unfolded()).toBe(true));
      (document.activeElement as HTMLElement).blur();
      await waitFor(() => expect(unfolded()).toBe(false));
    });

    it('says again how far it goes when that was not heard', async () => {
      const { setToolbarReach, pointer } = await renderCircle();
      await waitFor(() => expect(setToolbarReach).toHaveBeenCalled());
      setToolbarReach.mockRejectedValueOnce(new Error('busy'));
      Object.defineProperty(document.querySelector('.toolbar-row')!, 'offsetWidth', { value: 236 });
      pointer(true);
      await waitFor(() => expect(setToolbarReach.mock.calls.filter(([width]) => width === 236)).toHaveLength(2));
    });

    it('does not start a drag when the button was let go elsewhere', async () => {
      const { api } = await renderCircle();
      await fireEvent.mouseDown(circle(), { button: 0, buttons: 1, clientX: 20, clientY: 20 });
      await fireEvent.mouseMove(circle(), { buttons: 0, clientX: 35, clientY: 20 });
      expect(api.startWidgetDrag).not.toHaveBeenCalled();
    });

    it('unfolds while the pointer rests on it and says how far it goes', async () => {
      const { setToolbarReach, pointer, side } = await renderCircle();
      const row = document.querySelector<HTMLElement>('.toolbar-row')!;
      Object.defineProperty(row, 'offsetWidth', { value: 236 });
      pointer(true);
      pointer(false);
      await new Promise((resolve) => setTimeout(resolve, 200));
      expect(unfolded()).toBe(false);
      pointer(true);
      await waitFor(() => expect(unfolded()).toBe(true));
      await waitFor(() => expect(setToolbarReach).toHaveBeenLastCalledWith(236, false));
      side(true);
      await waitFor(() => expect(setToolbarReach).toHaveBeenLastCalledWith(236, true));
      expect(toolbar().getByRole('toolbar', { name: 'Capture toolbar' }).classList).toContain('toolbar--left');
      pointer(false);
      expect(unfolded()).toBe(true);
      await waitFor(() => expect(unfolded()).toBe(false));
      await waitFor(() => expect(setToolbarReach).toHaveBeenLastCalledWith(0, true));
    });

    it('unfolds by itself for a passage that was saved, and for the screenshot choices', async () => {
      const { pointer } = await renderCircle(apiWith({ savePassage: vi.fn().mockResolvedValue(savedPassage), undoPassage: vi.fn().mockResolvedValue(undefined) }));
      await clickToolbar('Open quick capture');
      await toolbar().findByRole('button', { name: 'Undo' });
      await waitFor(() => expect(unfolded()).toBe(true));
      await clickToolbar('Undo');
      await waitFor(() => expect(unfolded()).toBe(false));
      await clickToolbar('Choose screenshot action');
      await waitFor(() => expect(unfolded()).toBe(true));
      pointer(true);
      pointer(false);
      await new Promise((resolve) => setTimeout(resolve, 600));
      expect(unfolded()).toBe(true);
    });
  });

  it('has an accessible resize handle in its corner', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    const handle = panel().getByRole('button', { name: 'Resize panel' });
    await waitFor(() => expect((handle as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.pointerDown(handle, { button: 0 });
    expect(api.startWidgetResize).toHaveBeenCalledTimes(1);
  });

  it('keeps expanded content in one scroll region beneath the fixed header', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();

    const header = panel().getByRole('toolbar', { name: 'Capture window controls' });
    const content = document.querySelector('.expanded-content');
    const details = document.querySelector('.details-panel');
    expect(header).toBeDefined();
    expect(content).toBeDefined();
    expect(details).toBeDefined();
    expect(content?.classList.contains('expanded-content')).toBe(true);
    expect(details?.classList.contains('details-panel')).toBe(true);
  });

  it('requires matching recovery passwords without disturbing the capture draft', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    const textarea = panel().getByLabelText('What do you want to remember?');
    await fireEvent.input(textarea, { target: { value: 'Keep this draft' } });
    await selectView('Settings');
    await fireEvent.input(panel().getByLabelText('Recovery password'), { target: { value: 'one' } });
    await fireEvent.input(panel().getByLabelText('Confirm recovery password'), { target: { value: 'two' } });
    await fireEvent.click(panel().getByRole('button', { name: 'Create recovery export' }));

    expect(api.exportRecovery).not.toHaveBeenCalled();
    expect((textarea as HTMLTextAreaElement).value).toBe('Keep this draft');
    expect(panel().getByRole('status', { name: 'Recovery status' }).textContent).toContain('do not match');
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();
  });

  it('shows recovery export success and clears only recovery password fields', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    const textarea = panel().getByLabelText('What do you want to remember?');
    await fireEvent.input(textarea, { target: { value: 'Keep this draft too' } });
    await selectView('Settings');
    const password = panel().getByLabelText('Recovery password');
    const confirmation = panel().getByLabelText('Confirm recovery password');
    await fireEvent.input(password, { target: { value: 'recovery password' } });
    await fireEvent.input(confirmation, { target: { value: 'recovery password' } });
    await fireEvent.click(panel().getByRole('button', { name: 'Create recovery export' }));

    await waitFor(() => expect(api.exportRecovery).toHaveBeenCalledWith('recovery password'));
    expect((password as HTMLInputElement).value).toBe('');
    expect((confirmation as HTMLInputElement).value).toBe('');
    expect((textarea as HTMLTextAreaElement).value).toBe('Keep this draft too');
    await waitFor(() => expect(panel().getByRole('status', { name: 'Recovery status' }).textContent).toContain('created for 2 captures'));
  });

  it('reports recovery cancellation and import failure without touching the draft', async () => {
    const api = apiWith({
      exportRecovery: vi.fn().mockResolvedValue({ cancelled: true, captureCount: 0 }),
      importRecovery: vi.fn().mockRejectedValue(new Error('invalid archive')),
    });
    await renderCapture(api);
    await openPanel();
    const textarea = panel().getByLabelText('What do you want to remember?');
    await fireEvent.input(textarea, { target: { value: 'Still here' } });
    await selectView('Settings');
    await fireEvent.input(panel().getByLabelText('Recovery password'), { target: { value: 'password' } });
    await fireEvent.input(panel().getByLabelText('Confirm recovery password'), { target: { value: 'password' } });
    await fireEvent.click(panel().getByRole('button', { name: 'Create recovery export' }));
    await waitFor(() => expect(panel().getByRole('status', { name: 'Recovery status' }).textContent).toContain('cancelled'));

    await fireEvent.input(panel().getByLabelText('Recovery archive password'), { target: { value: 'password' } });
    await fireEvent.click(panel().getByRole('button', { name: 'Import recovery export' }));
    await waitFor(() => expect(panel().getByRole('status', { name: 'Recovery status' }).textContent).toContain('Could not import'));
    expect((textarea as HTMLTextAreaElement).value).toBe('Still here');
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();
  });

  it('shows imported and skipped recovery counts', async () => {
    const api = apiWith();
    await renderCapture(api);
    await openPanel();
    await selectView('Settings');
    await fireEvent.input(panel().getByLabelText('Recovery archive password'), { target: { value: 'password' } });
    await fireEvent.click(panel().getByRole('button', { name: 'Import recovery export' }));

    await waitFor(() => expect(api.importRecovery).toHaveBeenCalledWith('password'));
    await waitFor(() => expect(panel().getByRole('status', { name: 'Recovery status' }).textContent).toContain('added 2 captures and skipped 1 duplicate'));
  });
});

describe('Capture toolbar', () => {
  it('keeps a state that arrived while the first one was still on its way', async () => {
    let answer: ((state: ToolbarState) => void) | undefined;
    let show: ((state: ToolbarState) => void) | undefined;
    const state = (ready: boolean): ToolbarState => ({
      ready, busy: false, selecting: false, screenshotBusy: false, screenshotFailed: false, audioBusy: false,
      audioState: 'idle', audioElapsed: '', audioLabel: 'Start voice note', hideLabel: 'Hide Capture',
      canHide: true, canOpenSettings: ready, problem: null, passage: null,
    });
    const { toolbar: commands } = joinWindows(apiWith(), {
      onToolbarState: async (handler) => { show = handler; return () => undefined; },
      getToolbarState: () => new Promise((resolve) => { answer = resolve; }),
    });
    render(Toolbar, { props: { api: commands } });
    await waitFor(() => expect(answer).toBeDefined());
    show?.(state(true));
    answer?.(state(false));
    const pencil = screen.getByRole('button', { name: 'Open quick capture' });
    await waitFor(() => expect(blocked(pencil)).toBe(false));
    await Promise.resolve();
    expect(blocked(pencil)).toBe(false);
  });
});

describe('Pandatask connection and explicit queue controls', () => {
  const profile = { profileId: '01993a2c-0d40-7000-9000-000000000503', restRoot: 'https://pandatask.example/wp-json/pandatask/v1/', actorUserId: 7, username: 'collector' };
  const localDestination = { captureId: receipt.captureId, profileId: null, state: 'protected_local' as const, errorCode: null, noteId: null, noteVersion: null, requestDigest: null, nextRetryAtMs: null };
  it('clears transient application passwords even when verification fails', async () => {
    const api = apiWith({ connectPandatask: vi.fn().mockRejectedValue('authentication_required') });
    await renderCapture(api); await openPanel(); await selectView('Settings');
    await fireEvent.input(panel().getByLabelText('Pandatask REST address'), { target: { value: profile.restRoot } });
    await fireEvent.input(panel().getByLabelText('WordPress username'), { target: { value: profile.username } });
    const password = panel().getByLabelText('Application password');
    await fireEvent.input(password, { target: { value: 'synthetic disposable password' } });
    await fireEvent.click(panel().getByRole('button', { name: 'Verify and connect' }));
    await waitFor(() => expect(panel().getByRole('status', { name: 'Connection status' }).textContent).toContain('Could not verify'));
    expect((password as HTMLInputElement).value).toBe('');
    expect(api.connectPandatask).toHaveBeenCalledWith(profile.restRoot, profile.username, 'synthetic disposable password');
  });
  it('requires reviewed assignment before an unassigned capture can leave this device', async () => {
    const api = apiWith({
      getDeliveryStatus: vi.fn().mockResolvedValue({ ...unpairedDelivery, state: 'paired', profiles: [profile], activeProfile: profile, unassignedCount: 1 }),
      listCaptureReceipts: vi.fn().mockResolvedValue([receipt]), listCaptureDestinations: vi.fn().mockResolvedValue([localDestination]),
      getCapture: vi.fn().mockResolvedValue({ ...receipt, text: 'A private saved thought' }),
    });
    await renderCapture(api); await openPanel(); await selectView('Recent');
    await fireEvent.click(panel().getByRole('button', { name: /Saved at/ }));
    await panel().findByText('A private saved thought');
    await fireEvent.click(panel().getByRole('button', { name: 'Send to selected account…' }));
    expect(api.assignCaptureProfile).not.toHaveBeenCalled();
    await fireEvent.click(panel().getByRole('button', { name: 'Confirm destination' }));
    await waitFor(() => expect(api.assignCaptureProfile).toHaveBeenCalledWith(receipt.captureId, profile.profileId));
  });
  it('only exposes local cleanup for accepted captures and asks before removing bytes', async () => {
    const api = apiWith({ listCaptureReceipts: vi.fn().mockResolvedValue([receipt]), listCaptureDestinations: vi.fn().mockResolvedValue([{ ...localDestination, state: 'accepted', profileId: profile.profileId, noteId: 23, noteVersion: 1, requestDigest: '1'.repeat(64) }]), getCapture: vi.fn().mockResolvedValue({ ...receipt, text: 'Accepted thought' }) });
    await renderCapture(api); await openPanel(); await selectView('Recent');
    await fireEvent.click(panel().getByRole('button', { name: /Saved at/ }));
    await fireEvent.click(await panel().findByRole('button', { name: 'Free local space…' }));
    expect(api.removeAcceptedLocalCapture).not.toHaveBeenCalled();
    await fireEvent.click(panel().getByRole('button', { name: 'Remove local copy' }));
    await waitFor(() => expect(api.removeAcceptedLocalCapture).toHaveBeenCalledWith(receipt.captureId));
  });
  it('opens a smaller screenshot copy for review without assigning it or removing the original', async () => {
    const copy = { ...receipt, captureId: '01993a2c-0d40-7000-9000-000000000504' };
    const original = { ...receipt, text: 'Oversized screenshot', attachmentCapture: { kind: 'screenshot', attachments: [{ attachmentId: '01993a2c-0d40-7000-9000-000000000505', role: 'screenshot', mediaType: 'image/png', expectedSize: 6000000, sha256: 'a'.repeat(64), dimensions: { width: 4000, height: 2000 } }] } };
    const api = apiWith({
      getDeliveryStatus: vi.fn().mockResolvedValue({ ...unpairedDelivery, state: 'paired', profiles: [profile], activeProfile: profile, unassignedCount: 2 }),
      listCaptureReceipts: vi.fn().mockResolvedValueOnce([receipt]).mockResolvedValue([copy, receipt]),
      listCaptureDestinations: vi.fn().mockResolvedValue([localDestination, { ...localDestination, captureId: copy.captureId }]),
      getCapture: vi.fn().mockImplementation(async (id) => id === receipt.captureId ? original : { ...copy, text: 'Smaller screenshot ready for review' }),
      createScreenshotUploadCopy: vi.fn().mockResolvedValue(copy),
    });
    await renderCapture(api); await openPanel(); await selectView('Recent');
    await fireEvent.click(panel().getByRole('button', { name: /Saved at/ }));
    await fireEvent.click(await panel().findByRole('button', { name: 'Create smaller upload copy' }));
    await panel().findByText('Smaller screenshot ready for review');
    expect(api.createScreenshotUploadCopy).toHaveBeenCalledWith(receipt.captureId);
    expect(api.getCapture).toHaveBeenLastCalledWith(copy.captureId);
    expect(api.assignCaptureProfile).not.toHaveBeenCalled();
    expect(api.deleteCapture).not.toHaveBeenCalled();
    expect(api.removeAcceptedLocalCapture).not.toHaveBeenCalled();
    expect(panel().getByRole('button', { name: 'Send to selected account…' })).toBeDefined();
  });
  it('reloads the native draft identity after restoring a backup into an empty draft', async () => {
    const restored = { draftId: '01993a2c-0d40-7000-9000-000000000888', revision: 7, text: 'Recovered protected thought', pasteHint: null };
    const api = apiWith({ loadOrdinaryDraft: vi.fn().mockResolvedValueOnce({ ...restored, draftId: receipt.captureId, revision: 0, text: '' }).mockResolvedValue(restored), importRecovery: vi.fn().mockResolvedValue({ cancelled: false, importedCount: 0, skippedCount: 0, complete: true, draftRestored: true }) });
    await renderCapture(api); await openPanel(); await selectView('Settings');
    await fireEvent.input(panel().getByLabelText('Recovery archive password'), { target: { value: 'disposable' } });
    await fireEvent.click(panel().getByRole('button', { name: 'Import recovery export' }));
    await waitFor(() => expect(panel().getByRole('status', { name: 'Recovery status' }).textContent).toContain('restored the protected draft'));
    await selectView('Write');
    expect((panel().getByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe(restored.text);
  });
});
