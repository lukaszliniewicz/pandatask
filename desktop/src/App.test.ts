import { fireEvent, render, screen, waitFor } from '@testing-library/svelte';
import { describe, expect, it, vi } from 'vitest';

import App from './App.svelte';
import type {
  CaptureApi,
  CaptureReceipt,
  DeliveryStatus,
  RecoveryExportReceipt,
  RecoveryImportReceipt,
  QuickCaptureRequest,
  SelectionDraftResult,
  OrdinaryDraft,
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
    primeSelectionSource: vi.fn().mockResolvedValue(undefined),
    forgetSelectionSource: vi.fn().mockResolvedValue(undefined),
    captureSelectionForNote: vi.fn().mockResolvedValue({ status: 'empty' }),
    attachScreenshotToDraft: vi.fn(async (draftId, revision) => {
      protectedState = { ...protectedState, revision: revision + 1, screenshot: { captureId: '01993a2c-0d40-7000-9000-000000000022', attachment: { attachmentId: '01993a2c-0d40-7000-9000-000000000023', role: 'screenshot', mediaType: 'image/png', expectedSize: 200, sha256: 'b'.repeat(64), dimensions: { width: 800, height: 600 } } } };
      return { status: 'attached' as const, draft: { ...protectedState, draftId } };
    }),
    removeDraftScreenshot: vi.fn(async (_draftId, revision) => {
      protectedState = { ...protectedState, revision: revision + 1, screenshot: null };
      return { ...protectedState };
    }),
    loadOrdinaryDraft: vi.fn(async () => ({ ...protectedState })),
    updateOrdinaryDraft: vi.fn(async (draftId, expectedRevision, text, pasteHint) => {
      protectedState = { ...protectedState, draftId, revision: expectedRevision + 1, text, pasteHint };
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
    setWidgetExpanded: vi.fn().mockResolvedValue(undefined),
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

function captureStatus() {
  return screen.getByRole('status', { name: 'Capture status' });
}

async function expandWidget() {
  const button = screen.getByRole('button', { name: 'Open quick capture' });
  await waitFor(() => expect((button as HTMLButtonElement).disabled).toBe(false));
  await fireEvent.click(button);
  await screen.findByLabelText('What do you want to remember?');
}

async function selectView(name: 'Write' | 'Recent' | 'Settings') {
  const button = screen.getByRole('button', { name });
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
  it('primes source identity on toolbar entry but waits for the pencil before reading a selection', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    const toolbar = await screen.findByRole('toolbar', { name: 'Capture toolbar' });
    await fireEvent.pointerEnter(toolbar);
    expect(api.primeSelectionSource).toHaveBeenCalledOnce();
    expect(api.captureSelectionForNote).not.toHaveBeenCalled();
    await waitFor(() => expect((screen.getByRole('button', { name: 'Open quick capture' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(screen.getByRole('button', { name: 'Open quick capture' }));
    await waitFor(() => expect(api.captureSelectionForNote).toHaveBeenCalledOnce());
  });

  it('forgets the hovered window when the pointer leaves the toolbar', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    const toolbar = await screen.findByRole('toolbar', { name: 'Capture toolbar' });
    await fireEvent.pointerEnter(toolbar);
    await fireEvent.pointerLeave(toolbar);
    await waitFor(() => expect(api.forgetSelectionSource).toHaveBeenCalledOnce());
  });

  it('keeps the hovered window when a press leaves the toolbar before the click', async () => {
    const imported = { draftId: receipt.captureId, revision: 1, text: 'Shifted toolbar selection.', pasteHint: null };
    const api = apiWith({
      captureSelectionForNote: vi.fn().mockResolvedValue({ status: 'imported', draft: imported, primary: false, sourceUnknown: false }),
    });
    render(App, { props: { api } });
    const toolbar = await screen.findByRole('toolbar', { name: 'Capture toolbar' });
    const pencil = screen.getByRole('button', { name: 'Open quick capture' });
    await waitFor(() => expect((pencil as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.pointerEnter(toolbar);
    await fireEvent.pointerDown(pencil, { button: 0 });
    await fireEvent.pointerLeave(toolbar);
    expect(api.forgetSelectionSource).not.toHaveBeenCalled();
    await fireEvent.click(pencil);
    await waitFor(() => expect(api.captureSelectionForNote).toHaveBeenCalledOnce());
    expect(api.forgetSelectionSource).not.toHaveBeenCalled();
  });

  it('forgets a press that leaves the toolbar and ends without a click', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    const toolbar = await screen.findByRole('toolbar', { name: 'Capture toolbar' });
    await fireEvent.pointerEnter(toolbar);
    await fireEvent.pointerDown(toolbar, { button: 0 });
    await fireEvent.pointerLeave(toolbar);
    expect(api.forgetSelectionSource).not.toHaveBeenCalled();
    await fireEvent.pointerUp(window);
    await waitFor(() => expect(api.forgetSelectionSource).toHaveBeenCalledOnce());
  });

  it('says when the selection source is unknown and clears the hint with the next selection', async () => {
    const first = { draftId: receipt.captureId, revision: 1, text: 'A selection with no known source.', pasteHint: null };
    const second = { draftId: receipt.captureId, revision: 2, text: 'A selection with no known source.\n\nA named selection.', pasteHint: null };
    const api = apiWith({
      captureSelectionForNote: vi.fn()
        .mockResolvedValueOnce({ status: 'imported', draft: first, primary: false, sourceUnknown: true })
        .mockResolvedValueOnce({ status: 'imported', draft: second, primary: false, sourceUnknown: false }),
    });
    render(App, { props: { api } });
    await expandWidget();
    expect(screen.getByText("Couldn't tell which app this came from.")).toBeDefined();
    await fireEvent.click(screen.getByRole('button', { name: 'Collapse Capture details' }));
    const pencil = await screen.findByRole('button', { name: 'Open quick capture' });
    await waitFor(() => expect((pencil as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(pencil);
    await waitFor(() => expect((screen.getByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe(second.text));
    expect(screen.queryByText("Couldn't tell which app this came from.")).toBeNull();
  });

  it('clears the unknown-source hint when the draft is saved', async () => {
    const imported = { draftId: receipt.captureId, revision: 1, text: 'A selection with no known source.', pasteHint: null };
    const api = apiWith({
      captureSelectionForNote: vi.fn().mockResolvedValue({ status: 'imported', draft: imported, primary: false, sourceUnknown: true }),
    });
    render(App, { props: { api } });
    await expandWidget();
    expect(screen.getByText("Couldn't tell which app this came from.")).toBeDefined();
    await fireEvent.click(screen.getByRole('button', { name: 'Save capture' }));
    await waitFor(() => expect(api.commitOrdinaryDraft).toHaveBeenCalledOnce());
    await waitFor(() => expect(screen.queryByText("Couldn't tell which app this came from.")).toBeNull());
  });

  it('does not show the unknown-source hint for a named selection source', async () => {
    const imported = { draftId: receipt.captureId, revision: 1, text: 'A named selection.', pasteHint: null };
    const api = apiWith({
      captureSelectionForNote: vi.fn().mockResolvedValue({ status: 'imported', draft: imported, primary: false, sourceUnknown: false }),
    });
    render(App, { props: { api } });
    await expandWidget();
    expect(screen.queryByText("Couldn't tell which app this came from.")).toBeNull();
  });

  it('attaches a screenshot to the open draft and saves one note with its text', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await expandWidget();
    const input = screen.getByLabelText('What do you want to remember?');
    await fireEvent.input(input, { target: { value: 'A thought about this image' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Attach screenshot to note' }));
    await waitFor(() => expect(screen.getByLabelText('Draft screenshot attachment')).toBeDefined());
    expect((input as HTMLTextAreaElement).value).toBe('A thought about this image');
    expect(api.takeScreenshot).not.toHaveBeenCalled();
    expect(api.saveTextCapture).not.toHaveBeenCalled();
    await fireEvent.click(screen.getByRole('button', { name: 'Save capture' }));
    await waitFor(() => expect(api.commitOrdinaryDraft).toHaveBeenCalledWith(receipt.captureId, 2));
    expect(api.saveTextCapture).toHaveBeenCalledOnce();
    await waitFor(() => expect(screen.queryByLabelText('Draft screenshot attachment')).toBeNull());
  });

  it('allows an image-only draft, cancellation and removing the image without clearing text', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await expandWidget();
    await fireEvent.click(screen.getByRole('button', { name: 'Attach screenshot to note' }));
    await waitFor(() => expect(screen.getByLabelText('Draft screenshot attachment')).toBeDefined());
    const input = screen.getByLabelText('What do you want to remember?');
    await fireEvent.input(input, { target: { value: 'Keep this text' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Remove draft screenshot' }));
    await waitFor(() => expect(screen.queryByLabelText('Draft screenshot attachment')).toBeNull());
    expect((input as HTMLTextAreaElement).value).toBe('Keep this text');
    vi.mocked(api.attachScreenshotToDraft).mockResolvedValueOnce({ status: 'cancelled' });
    await fireEvent.click(screen.getByRole('button', { name: 'Attach screenshot to note' }));
    await waitFor(() => expect(screen.getByLabelText('Capture status').textContent).toContain('cancelled'));
    expect((input as HTMLTextAreaElement).value).toBe('Keep this text');
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
  });

  it('saves a screenshot-only composing draft without demanding text', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await expandWidget();
    await fireEvent.click(screen.getByRole('button', { name: 'Attach screenshot to note' }));
    await waitFor(() => expect(screen.getByLabelText('Draft screenshot attachment')).toBeDefined());
    await fireEvent.click(screen.getByRole('button', { name: 'Save capture' }));
    await waitFor(() => expect(api.commitOrdinaryDraft).toHaveBeenCalledOnce());
  });

  it('opens Settings from the compact cog without capturing selection or losing the draft', async () => {
    const original = { draftId: receipt.captureId, revision: 2, text: 'Keep my composing text.', pasteHint: null };
    const api = apiWith({ loadOrdinaryDraft: vi.fn().mockResolvedValue(original) });
    render(App, { props: { api } });
    const cog = await screen.findByRole('button', { name: 'Open Capture settings' });
    await waitFor(() => expect((cog as HTMLButtonElement).disabled).toBe(false));
    expect(document.querySelector('.grip')).toBeNull();
    await fireEvent.pointerDown(cog, { button: 0 });
    expect(api.startWidgetDrag).not.toHaveBeenCalled();
    await fireEvent.click(cog);
    const settings = await screen.findByRole('button', { name: 'Settings' });
    await waitFor(() => expect(settings.getAttribute('aria-current')).toBe('page'));
    await waitFor(() => expect(document.activeElement).toBe(settings));
    expect(api.captureSelectionForNote).not.toHaveBeenCalled();
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
    await selectView('Write');
    expect((screen.getByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe(original.text);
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
    render(App, { props: { api } });
    await waitFor(() => expect(open).toBeTypeOf('function'));
    pending = { kind: 'open' };
    open?.();
    const editor = await screen.findByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    await waitFor(() => expect(document.activeElement).toBe(editor));
    expect(editor.selectionStart).toBe(original.text.length);
    (screen.getByRole('button', { name: 'Save capture' }) as HTMLButtonElement).focus();
    focus?.(true);
    await waitFor(() => expect(document.activeElement).toBe(editor));
    expect(editor.selectionStart).toBe(original.text.length);
    expect(editor.selectionEnd).toBe(original.text.length);
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
  });

  it('keeps Settings focused when a late native focus event arrives', async () => {
    let focus: ((focused: boolean) => void) | undefined;
    const api = apiWith({ onWindowFocusChanged: vi.fn(async (handler) => { focus = handler; return () => undefined; }) });
    render(App, { props: { api } });
    const cog = await screen.findByRole('button', { name: 'Open Capture settings' });
    await waitFor(() => expect((cog as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(cog);
    const settings = await screen.findByRole('button', { name: 'Settings' });
    await waitFor(() => expect(document.activeElement).toBe(settings));
    focus?.(true);
    expect(settings.getAttribute('aria-current')).toBe('page');
    expect(document.activeElement).toBe(settings);
  });

  it('shows that an installed newer release requires quitting and reopening Capture', async () => {
    const api = apiWith({ getReleaseStatus: vi.fn().mockResolvedValue({ managed: true, runningVersion: '0.1.4', currentVersion: '0.1.5', previousVersion: '0.1.3', rollbackAvailable: true }) });
    render(App, { props: { api } });
    const cog = await screen.findByRole('button', { name: 'Open Capture settings' });
    await waitFor(() => expect((cog as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(cog);
    expect(await screen.findByText('Update installed. Quit and reopen Capture to load 0.1.5.')).toBeDefined();
    await waitFor(() => expect(api.getReleaseStatus).toHaveBeenCalledTimes(2));
  });

  it('restores an early selection shortcut into a review draft without saving', async () => {
    const selected = { draftId: receipt.captureId, revision: 1, text: 'Keyboard selection.\nCafé 世界', pasteHint: null };
    const api = apiWith({
      consumeQuickCaptureRequest: vi.fn().mockResolvedValueOnce({ kind: 'selection', requestId: 'native-snapshot' }).mockResolvedValue(null),
      captureSelectionForNote: vi.fn().mockResolvedValue({ status: 'imported', draft: selected, primary: false, sourceUnknown: false }),
    });
    render(App, { props: { api } });
    const editor = await screen.findByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    expect(editor.value).toBe(selected.text);
    expect(api.captureSelectionForNote).toHaveBeenCalledExactlyOnceWith(receipt.captureId, 0, 'native-snapshot');
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
    expect(api.saveTextCapture).not.toHaveBeenCalled();
    await waitFor(() => expect(document.activeElement).toBe(editor));
    expect(captureStatus().textContent).toContain('Review it, then save');
  });

  it('opens the writing view from Settings after a selection shortcut and focuses the end for comments', async () => {
    let open: (() => void) | undefined;
    let pending: QuickCaptureRequest = null;
    const selected: import('./lib/types').OrdinaryDraft = {
      draftId: receipt.captureId, revision: 1, text: '“Quoted browser passage.”\n\n--- Firefox · Disposable article\nhttps://example.test/article\n\n', pasteHint: null,
      selectionSource: { action: 'save', source: {
        method: 'desktop_accessibility_selection', observedAtMs: 1, availability: 'available', confidence: 'exact',
        producer: { kind: 'desktop', identity: 'pandatask-capture', version: '0.1.8' },
        application: 'Firefox', title: 'Disposable article', url: 'https://example.test/article', quote: { exact: 'Quoted browser passage.' },
      } },
    };
    const api = apiWith({
      consumeQuickCaptureRequest: vi.fn(async () => { const request = pending; pending = null; return request; }),
      onOpenQuickCapture: vi.fn(async (handler) => { open = handler; return () => undefined; }),
      captureSelectionForNote: vi.fn().mockResolvedValue({ status: 'imported', draft: selected, primary: false, sourceUnknown: false }),
    });
    render(App, { props: { api } });
    const cog = await screen.findByRole('button', { name: 'Open Capture settings' });
    await waitFor(() => expect((cog as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(cog);
    await waitFor(() => expect(screen.getByRole('button', { name: 'Settings', current: 'page' })).toBeDefined());
    pending = { kind: 'selection', requestId: 'selection-from-settings' };
    open?.();
    const editor = screen.getByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    await waitFor(() => expect(editor.value).toBe(selected.text));
    await waitFor(() => expect(document.activeElement).toBe(editor));
    expect(editor.closest('form')?.hidden).toBe(false);
    expect(editor.selectionStart).toBe(selected.text.length);
    expect(editor.selectionEnd).toBe(selected.text.length);
    expect(screen.getByLabelText('Selection source URL or document').textContent).toBe('https://example.test/article');
    expect(screen.getByText(/Source: Firefox · Disposable article/)).toBeDefined();
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
    await fireEvent.input(editor, { target: { value: `${selected.text}\nMy comment.` } });
    expect(screen.getByLabelText('Selection source URL or document').textContent).toBe('https://example.test/article');
    expect(screen.getByText(/original passage and source stay saved as you edit/)).toBeDefined();
    expect(editor.value).toContain('My comment.');
    await fireEvent.input(editor, { target: { value: '' } });
    expect(screen.queryByLabelText('Selection source URL or document')).toBeNull();
  });

  it('keeps the editor visible until native collapse has measured its expanded size', async () => {
    let completeCollapse: (() => void) | undefined;
    let compactRequests = 0;
    const api = apiWith({ setWidgetExpanded: vi.fn(async (expanded: boolean) => {
      if (!expanded && ++compactRequests > 1) await new Promise<void>((resolve) => { completeCollapse = resolve; });
    }) });
    render(App, { props: { api } });
    const pencil = await screen.findByRole('button', { name: 'Open quick capture' });
    await waitFor(() => expect((pencil as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(pencil);
    const editor = await screen.findByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    await waitFor(() => expect(document.activeElement).toBe(editor));
    await fireEvent.click(screen.getByRole('button', { name: 'Collapse Capture details' }));
    await waitFor(() => expect(completeCollapse).toBeDefined());
    expect(editor.closest('form')?.hidden).toBe(false);
    completeCollapse?.();
    await waitFor(() => expect(editor.isConnected).toBe(false));
  });

  it('protects current edits before importing a shortcut snapshot and ignores duplicate open events', async () => {
    let open: (() => void) | undefined;
    let pending: QuickCaptureRequest = null;
    const api = apiWith({
      consumeQuickCaptureRequest: vi.fn(async () => pending),
      onOpenQuickCapture: vi.fn(async (handler) => { open = handler; return () => undefined; }),
      captureSelectionForNote: vi.fn(async (id, revision, requestId): Promise<SelectionDraftResult> => requestId
        ? { status: 'imported', draft: { draftId: id, revision: revision + 1, text: 'My unfinished thought.\n\nSelected elsewhere.', pasteHint: null }, primary: false, sourceUnknown: false }
        : { status: 'empty' }),
    });
    render(App, { props: { api } });
    await expandWidget();
    const editor = await screen.findByLabelText('What do you want to remember?');
    await fireEvent.input(editor, { target: { value: 'My unfinished thought.' } });
    pending = { kind: 'selection', requestId: 'immutable-snapshot' };
    open?.(); open?.();
    await waitFor(() => expect((editor as HTMLTextAreaElement).value).toBe('My unfinished thought.\n\nSelected elsewhere.'));
    expect(api.captureSelectionForNote).toHaveBeenCalledTimes(2); // one pencil read, one cached snapshot
    expect(api.captureSelectionForNote).toHaveBeenLastCalledWith(receipt.captureId, 1, 'immutable-snapshot');
    const protectOrder = vi.mocked(api.updateOrdinaryDraft).mock.invocationCallOrder[0];
    const importOrder = vi.mocked(api.captureSelectionForNote).mock.invocationCallOrder[1];
    expect(protectOrder).toBeLessThan(importOrder);
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
  });

  it('waits for an in-flight Save before importing a shortcut into the next draft', async () => {
    let open: (() => void) | undefined;
    let pending: QuickCaptureRequest = null;
    const next = { draftId: '01993a2c-0d40-7000-9000-000000000099', revision: 0, text: '', pasteHint: null };
    const commit = deferred<{ receipt: CaptureReceipt; draft: typeof next }>();
    const api = apiWith({
      consumeQuickCaptureRequest: vi.fn(async () => { const result = pending; pending = null; return result; }),
      onOpenQuickCapture: vi.fn(async (handler) => { open = handler; return () => undefined; }),
      commitOrdinaryDraft: vi.fn(() => commit.promise),
      captureSelectionForNote: vi.fn(async (id, revision, requestId): Promise<SelectionDraftResult> => requestId
        ? { status: 'imported', draft: { draftId: id, revision: revision + 1, text: 'Selection for the next Note.', pasteHint: null }, primary: false, sourceUnknown: false }
        : { status: 'empty' }),
    });
    render(App, { props: { api } });
    await expandWidget();
    await fireEvent.input(await screen.findByLabelText('What do you want to remember?'), { target: { value: 'The Note I am saving.' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Save capture' }));
    await waitFor(() => expect(api.commitOrdinaryDraft).toHaveBeenCalledOnce());
    pending = { kind: 'selection', requestId: 'next-selection' };
    open?.();
    await waitFor(() => expect(api.consumeQuickCaptureRequest).toHaveBeenCalledTimes(2));
    expect(api.captureSelectionForNote).toHaveBeenCalledTimes(1);
    commit.resolve({ receipt, draft: next });
    await waitFor(() => expect((screen.getByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe('Selection for the next Note.'));
    expect(api.captureSelectionForNote).toHaveBeenLastCalledWith(next.draftId, 0, 'next-selection');
    expect(api.commitOrdinaryDraft).toHaveBeenCalledOnce();
    expect(api.updateOrdinaryDraft).toHaveBeenCalledTimes(1);
  });

  it('opens an unchanged draft when a shortcut snapshot reports protected text', async () => {
    const api = apiWith({
      consumeQuickCaptureRequest: vi.fn().mockResolvedValueOnce({ kind: 'selection', requestId: 'secure' }).mockResolvedValue(null),
      loadOrdinaryDraft: vi.fn().mockResolvedValue({ draftId: receipt.captureId, revision: 2, text: 'Keep this draft.', pasteHint: null }),
      captureSelectionForNote: vi.fn().mockResolvedValue({ status: 'secure' }),
    });
    render(App, { props: { api } });
    expect((await screen.findByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe('Keep this draft.');
    expect(captureStatus().textContent).toContain('protected password');
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
  });

  it('stages selected text before opening the editor and waits for explicit Save', async () => {
    const imported = { draftId: receipt.captureId, revision: 1, text: 'A selected passage.\nCafé 世界', pasteHint: null };
    const api = apiWith({
      captureSelectionForNote: vi.fn().mockResolvedValue({ status: 'imported', draft: imported, primary: false, sourceUnknown: false }),
      commitOrdinaryDraft: vi.fn().mockResolvedValue({ receipt, draft: { ...imported, revision: 0, text: '' } }),
    });
    render(App, { props: { api } });
    await expandWidget();
    const editor = await screen.findByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    expect(editor.value).toBe(imported.text);
    expect(api.captureSelectionForNote).toHaveBeenCalledWith(receipt.captureId, 0);
    const readOrder = vi.mocked(api.captureSelectionForNote).mock.invocationCallOrder[0];
    const expandOrder = vi.mocked(api.setWidgetExpanded).mock.invocationCallOrder[1];
    expect(readOrder).toBeLessThan(expandOrder);
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
    expect(api.saveTextCapture).not.toHaveBeenCalled();
    await waitFor(() => expect(document.activeElement).toBe(editor));
    await fireEvent.click(screen.getByRole('button', { name: 'Save capture' }));
    await waitFor(() => expect(api.commitOrdinaryDraft).toHaveBeenCalledWith(receipt.captureId, 1));
  });

  it('keeps an existing draft when a selection cannot be read', async () => {
    const original = { draftId: receipt.captureId, revision: 3, text: 'Already composing this thought.', pasteHint: null };
    const api = apiWith({ loadOrdinaryDraft: vi.fn().mockResolvedValue(original), captureSelectionForNote: vi.fn().mockResolvedValue({ status: 'secure' }) });
    render(App, { props: { api } });
    await expandWidget();
    expect((await screen.findByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe(original.text);
    expect(captureStatus().textContent).toContain('protected password');
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
  });

  it('reviews a primary selection without asserting an application source', async () => {
    const imported = { draftId: receipt.captureId, revision: 1, text: 'Linux primary selection text.', pasteHint: null };
    const api = apiWith({ captureSelectionForNote: vi.fn().mockResolvedValue({ status: 'imported', draft: imported, primary: true, sourceUnknown: false }) });
    render(App, { props: { api } });
    await expandWidget();
    expect((await screen.findByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe(imported.text);
    expect(captureStatus().textContent).toContain('source cannot be verified');
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
  });

  it('does not start a second selection import while the first is pending', async () => {
    const pending = deferred<import('./lib/types').SelectionDraftResult>();
    const api = apiWith({ captureSelectionForNote: vi.fn(() => pending.promise) });
    render(App, { props: { api } });
    const open = await screen.findByRole('button', { name: 'Open quick capture' });
    await waitFor(() => expect((open as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(open);
    await waitFor(() => expect(api.captureSelectionForNote).toHaveBeenCalledTimes(1));
    await fireEvent.click(open);
    expect(api.captureSelectionForNote).toHaveBeenCalledTimes(1);
    pending.resolve({ status: 'empty' });
    await screen.findByLabelText('What do you want to remember?');
  });

  it('recovers a draft after a lost import response without automatically saving a Note', async () => {
    const oldDraft = { draftId: receipt.captureId, revision: 0, text: '', pasteHint: null };
    const staged = { ...oldDraft, revision: 1, text: 'A selection already protected by the native command.' };
    const api = apiWith({
      loadOrdinaryDraft: vi.fn().mockResolvedValueOnce(oldDraft).mockResolvedValue(staged),
      captureSelectionForNote: vi.fn().mockRejectedValue(new Error('Lost response')),
    });
    render(App, { props: { api } });
    await expandWidget();
    expect((await screen.findByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe(staged.text);
    expect(api.commitOrdinaryDraft).not.toHaveBeenCalled();
    expect(api.captureSelectionForNote).toHaveBeenCalledOnce();
  });

  it('loads and saves non-secret presentation settings through the typed native API', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await expandWidget();
    await selectView('Settings');

    const alwaysOnTop = await screen.findByRole('checkbox', { name: 'Keep Capture above other windows' });
    expect((alwaysOnTop as HTMLInputElement).checked).toBe(true);
    await fireEvent.click(alwaysOnTop);

    await waitFor(() => expect(api.updateCapturePreferences).toHaveBeenCalledWith({ alwaysOnTop: false }));
    expect(screen.getByRole('status', { name: 'Capture settings status' }).textContent).toContain('Settings saved.');
  });

  it('surfaces a redacted tray quit block without exposing capture details', async () => {
    let blocked: (() => void) | undefined;
    const api = apiWith({
      onTrayQuitBlocked: vi.fn(async (handler) => {
        blocked = handler;
        return () => undefined;
      }),
    });
    render(App, { props: { api } });
    await waitFor(() => expect(blocked).toBeTypeOf('function'));
    blocked?.();
    await waitFor(() => expect(captureStatus().textContent).toContain('Finish or discard the voice note before quitting Capture.'));
  });

  it('uses ordinary editor paste as the fallback and saves the pasted draft durably', async () => {
    const api = apiWith();
    render(App, { props: { api } });

    expect(screen.queryByRole('button', { name: /paste copied text/i })).toBeNull();
    expect(screen.queryByRole('button', { name: /save copy/i })).toBeNull();
    await expandWidget();
    const textarea = screen.getByLabelText('What do you want to remember?');
    await fireEvent.input(textarea, { target: { value: 'Text pasted from another application' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });

    await waitFor(() => expect(api.saveTextCapture).toHaveBeenCalledWith('Text pasted from another application'));
    await waitFor(() => expect(screen.getByRole('toolbar', { name: 'Capture toolbar' })).toBeDefined());
  });

  it('retains bounded synchronous paste format hints without changing native paste or storing raw HTML', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await expandWidget();
    const textarea = screen.getByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    textarea.value = 'Before  after';
    textarea.setSelectionRange(7, 7);
    const file = new File(['not persisted'], 'research.pdf', { type: 'application/pdf', lastModified: 123 });

    await pasteEvent(textarea, {
      'text/plain': 'pasted fact',
      'text/uri-list': '# ignored comment\nhttps://reported.example.test/a\nfile:///not-a-source',
      'text/html': '<a href="https://linked.example.test/b">pasted fact</a><script>private raw html</script>',
    }, [file]);
    await fireEvent.input(textarea, { target: { value: 'Before pasted fact after' } });

    expect(screen.getByText(/Paste includes 1 reported link.*1 content link.*1 file metadata item/i)).toBeDefined();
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
    render(App, { props: { api } });
    await expandWidget();
    const textarea = screen.getByLabelText('What do you want to remember?') as HTMLTextAreaElement;
    await pasteEvent(textarea, { 'text/plain': 'pasted fact', 'text/uri-list': 'https://reported.example.test/a' });
    await fireEvent.input(textarea, { target: { value: 'pasted fact' } });
    await fireEvent.input(textarea, { target: { value: 'pasted fact, edited' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });

    await waitFor(() => expect(api.saveTextCapture).toHaveBeenCalledWith('pasted fact, edited'));
    expect(screen.queryByText(/Paste includes/i)).toBeNull();
  });

  it('omits malformed or oversized optional paste metadata without blocking a text save', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await expandWidget();
    const textarea = screen.getByLabelText('What do you want to remember?') as HTMLTextAreaElement;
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

  it('opens a compact screenshot palette, supports arrow keys and restores focus on Escape', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    const trigger = screen.getByRole('button', { name: 'Choose screenshot action' });
    await waitFor(() => expect((trigger as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(trigger);
    const only = await screen.findByRole('button', { name: 'Screenshot only' });
    await waitFor(() => expect(document.activeElement).toBe(only));
    expect(api.setWidgetExpanded).toHaveBeenLastCalledWith(false, true);
    expect(screen.queryByLabelText('What do you want to remember?')).toBeNull();
    await fireEvent.keyDown(only, { key: 'ArrowRight' });
    expect(document.activeElement).toBe(screen.getByRole('button', { name: 'Screenshot + text' }));
    await fireEvent.keyDown(document.activeElement!, { key: 'Escape' });
    await waitFor(() => expect(screen.queryByRole('toolbar', { name: 'Screenshot actions' })).toBeNull());
    expect(api.setWidgetExpanded).toHaveBeenLastCalledWith(false, false);
    await waitFor(() => expect(document.activeElement).toBe(trigger));
    expect(api.takeScreenshot).not.toHaveBeenCalled();
  });

  it('cancels attaching a screenshot without collapsing or losing a draft', async () => {
    const api = apiWith({ attachScreenshotToDraft: vi.fn().mockResolvedValue({ status: 'cancelled' }) });
    render(App, { props: { api } });
    await expandWidget();
    const editor = screen.getByLabelText('What do you want to remember?');
    await fireEvent.input(editor, { target: { value: 'Keep this thought.' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Attach screenshot to note' }));
    await waitFor(() => expect(screen.getByLabelText('Capture status').textContent).toContain('cancelled'));
    expect((editor as HTMLTextAreaElement).value).toBe('Keep this thought.');
    expect(screen.getByRole('button', { name: 'Collapse Capture details' })).toBeDefined();
  });

  it('opens the editor with one click while the compact palette is open', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await waitFor(() => expect((screen.getByRole('button', { name: 'Choose screenshot action' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(screen.getByRole('button', { name: 'Choose screenshot action' }));
    await screen.findByRole('toolbar', { name: 'Screenshot actions' });
    const open = screen.getByRole('button', { name: 'Open quick capture' }) as HTMLButtonElement;
    await waitFor(() => expect(open.disabled).toBe(false));
    await fireEvent.pointerDown(open);
    expect(open.disabled).toBe(false);
    await fireEvent.click(open);
    await screen.findByLabelText('What do you want to remember?');
    await waitFor(() => expect(api.setWidgetExpanded).toHaveBeenLastCalledWith(true));
    expect(screen.queryByRole('toolbar', { name: 'Screenshot actions' })).toBeNull();
  });

  it('keeps a cancelled screenshot compact and never creates an annotation', async () => {
    const api = apiWith({ takeScreenshotWithAnnotation: vi.fn().mockResolvedValue({ status: 'cancelled' }) });
    render(App, { props: { api } });
    await waitFor(() => expect((screen.getByRole('button', { name: 'Choose screenshot action' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(screen.getByRole('button', { name: 'Choose screenshot action' }));
    await fireEvent.click(await screen.findByRole('button', { name: 'Screenshot + text' }));
    await waitFor(() => expect(api.takeScreenshotWithAnnotation).toHaveBeenCalledWith('write'));
    await waitFor(() => expect((screen.getByRole('button', { name: 'Choose screenshot action' }) as HTMLButtonElement).disabled).toBe(false));
    expect(screen.queryByLabelText('Annotation for saved screenshot')).toBeNull();
    expect(api.setWidgetExpanded).not.toHaveBeenCalledWith(true);
    expect(screen.queryByRole('toolbar', { name: 'Screenshot actions' })).toBeNull();
  });

  it('closes the palette before hiding the widget', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await waitFor(() => expect((screen.getByRole('button', { name: 'Choose screenshot action' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(screen.getByRole('button', { name: 'Choose screenshot action' }));
    await screen.findByRole('toolbar', { name: 'Screenshot actions' });
    await fireEvent.click(screen.getByRole('button', { name: 'Hide Capture widget' }));
    await waitFor(() => expect(api.hideCaptureWindow).toHaveBeenCalledTimes(1));
    expect(api.setWidgetExpanded).toHaveBeenLastCalledWith(false, false);
    expect(screen.queryByRole('toolbar', { name: 'Screenshot actions' })).toBeNull();
  });

  it('offers an explicit plain Snap action from the compact toolbar without exposing a path', async () => {
    const api = apiWith();
    render(App, { props: { api } });

    await waitFor(() => expect((screen.getByRole('button', { name: 'Choose screenshot action' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(screen.getByRole('button', { name: 'Choose screenshot action' }));
    await fireEvent.click(await screen.findByRole('button', { name: 'Screenshot only' }));
    await waitFor(() => expect(api.takeScreenshot).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(screen.getByRole('toolbar', { name: 'Capture toolbar' })).toBeDefined());
    const screenshotButton = await screen.findByRole('button', { name: 'Choose screenshot action' });
    expect(screenshotButton.classList).not.toContain('toolbar-button--saved');
    expect(screenshotButton.classList).not.toContain('toolbar-button--recording');
    expect(screen.queryByText(/\/home\//i)).toBeNull();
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
    render(App, { props: { api } });

    await waitFor(() => expect((screen.getByRole('button', { name: 'Choose screenshot action' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(screen.getByRole('button', { name: 'Choose screenshot action' }));
    await fireEvent.click(await screen.findByRole('button', { name: 'Screenshot + text' }));
    await waitFor(() => expect(api.takeScreenshotWithAnnotation).toHaveBeenCalledWith('write'));

    const annotation = await screen.findByLabelText('Annotation for saved screenshot');
    await fireEvent.input(annotation, { target: { value: 'The paragraph to revisit.' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Save annotation' }));

    await waitFor(() => expect(api.updateAnnotationDraft).toHaveBeenCalledWith(parentCaptureId, 'The paragraph to revisit.'));
    await waitFor(() => expect(api.saveAnnotationText).toHaveBeenCalledWith(parentCaptureId, 'The paragraph to revisit.'));
    await waitFor(() => expect(screen.queryByLabelText('Annotation for saved screenshot')).toBeNull());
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
    render(App, { props: { api } });

    await waitFor(() => expect((screen.getByRole('button', { name: 'Choose screenshot action' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(screen.getByRole('button', { name: 'Choose screenshot action' }));
    await fireEvent.click(await screen.findByRole('button', { name: 'Screenshot + text' }));
    await fireEvent.click(await screen.findByRole('button', { name: 'Discard annotation' }));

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
    render(App, { props: { api } });

    await expandWidget();
    const annotation = await screen.findByLabelText('Annotation for saved screenshot');
    expect((annotation as HTMLTextAreaElement).value).toBe('A durably saved draft from before restart.');
    await fireEvent.input(annotation, { target: { value: 'A revised draft.' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Save annotation' }));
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
    render(App, { props: { api } });

    await expandWidget();
    const annotation = await screen.findByLabelText('Annotation for saved screenshot');
    vi.mocked(api.setWidgetExpanded).mockClear();
    await fireEvent.input(annotation, { target: { value: 'newest private edit' } });
    expect(screen.getByText('Draft has unsaved changes.')).toBeDefined();

    await fireEvent.click(screen.getByRole('button', { name: 'Collapse Capture details' }));
    await waitFor(() => expect(api.updateAnnotationDraft).toHaveBeenCalledWith(parentCaptureId, 'newest private edit'));
    expect(screen.getByText('Protecting draft…')).toBeDefined();
    expect(api.setWidgetExpanded).not.toHaveBeenCalledWith(false);

    update.reject(new Error('durable write unavailable'));
    await waitFor(() => expect(screen.getByText('Draft couldn’t be protected; keep this panel open.')).toBeDefined());
    expect(screen.getByLabelText('Annotation for saved screenshot')).toBeDefined();
    expect(api.setWidgetExpanded).not.toHaveBeenCalledWith(false);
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
    render(App, { props: { api } });

    await expandWidget();
    const annotation = await screen.findByLabelText('Annotation for saved screenshot');
    vi.mocked(api.setWidgetExpanded).mockClear();
    await fireEvent.input(annotation, { target: { value: 'keep this before toolbar' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Collapse Capture details' }));
    await waitFor(() => expect(api.updateAnnotationDraft).toHaveBeenCalledWith(parentCaptureId, 'keep this before toolbar'));
    expect(api.setWidgetExpanded).not.toHaveBeenCalledWith(false);

    update.resolve();
    await waitFor(() => expect(api.setWidgetExpanded).toHaveBeenLastCalledWith(false));
    expect(screen.getByRole('toolbar', { name: 'Capture toolbar' })).toBeDefined();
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
    render(App, { props: { api } });

    await waitFor(() => expect((screen.getByRole('button', { name: 'Choose screenshot action' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(screen.getByRole('button', { name: 'Choose screenshot action' }));
    await fireEvent.click(await screen.findByRole('button', { name: 'Screenshot + audio' }));
    await waitFor(() => expect(api.takeScreenshotWithAnnotation).toHaveBeenCalledWith('speak'));
    await waitFor(() => expect((screen.getByRole('button', { name: 'Start recording' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(screen.getByRole('button', { name: 'Start recording' }));
    await waitFor(() => expect(api.startAudioCapture).toHaveBeenCalledTimes(1));
    await fireEvent.click(await screen.findByRole('button', { name: 'Stop and save' }));

    await waitFor(() => expect(api.stopAudioCaptureForAnnotation).toHaveBeenCalledWith(parentCaptureId));
    expect(api.stopAudioCapture).not.toHaveBeenCalled();
    expect(screen.queryByRole('button', { name: 'Start recording' })).toBeNull();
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
    render(App, { props: { api } });

    await waitFor(() => expect((screen.getByRole('button', { name: 'Choose screenshot action' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(screen.getByRole('button', { name: 'Choose screenshot action' }));
    await fireEvent.click(await screen.findByRole('button', { name: 'Screenshot only' }));
    await waitFor(() => expect(api.takeScreenshot).toHaveBeenCalledTimes(1));
    expect(screen.queryByRole('toolbar', { name: 'Screenshot actions' })).toBeNull();
    expect((screen.getByRole('button', { name: 'Screenshot picker open' }) as HTMLButtonElement).disabled).toBe(true);
    const hide = screen.getByRole('button', { name: 'Wait for the screenshot picker before hiding Capture' });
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
    await waitFor(() => expect(screen.getByRole('toolbar', { name: 'Capture toolbar' })).toBeDefined());
  });

  it('starts and saves an explicit voice note from the compact toolbar without expanding it', async () => {
    const api = apiWith();
    render(App, { props: { api } });

    const microphone = screen.getByRole('button', { name: 'Start voice note' });
    expect(screen.getByRole('button', { name: 'Open quick capture' }).classList).not.toContain('toolbar-button--primary');
    await fireEvent.click(microphone);
    await waitFor(() => expect(api.startAudioCapture).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Stop and save voice note' }).classList).toContain('toolbar-button--recording'));
    expect(screen.queryByLabelText('What do you want to remember?')).toBeNull();

    await waitFor(() => expect(screen.getByRole('button', { name: 'Stop and save voice note' })).toBeDefined());
    await fireEvent.click(screen.getByRole('button', { name: 'Stop and save voice note' }));

    await waitFor(() => expect(api.stopAudioCapture).toHaveBeenCalledTimes(1));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Start voice note' }).classList).not.toContain('toolbar-button--recording'));
    expect(screen.getByRole('button', { name: 'Start voice note' }).classList).not.toContain('toolbar-button--attention');
    expect(screen.queryByLabelText('What do you want to remember?')).toBeNull();
  });

  it('does not permit hiding Capture while a voice note needs a visible stop or discard decision', async () => {
    const api = apiWith();
    render(App, { props: { api } });

    await fireEvent.click(screen.getByRole('button', { name: 'Start voice note' }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Stop and save voice note' })).toBeDefined());
    const blockedHide = screen.getByRole('button', { name: 'Stop or discard the voice note before hiding Capture' });
    expect((blockedHide as HTMLButtonElement).disabled).toBe(true);
    await fireEvent.click(blockedHide);
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();

    await fireEvent.click(screen.getByRole('button', { name: 'Stop and save voice note' }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Hide Capture widget' })).toBeDefined());
    expect((screen.getByRole('button', { name: 'Hide Capture widget' }) as HTMLButtonElement).disabled).toBe(false);
  });

  it('does not run a second audio operation while an explicit start is pending', async () => {
    const start = deferred<{ state: 'recording'; elapsedMs: number; sampleRateHz: number }>();
    const api = apiWith({ startAudioCapture: vi.fn().mockReturnValue(start.promise) });
    render(App, { props: { api } });

    const microphone = screen.getByRole('button', { name: 'Start voice note' });
    await fireEvent.click(microphone);
    await fireEvent.click(microphone);
    await waitFor(() => expect(api.startAudioCapture).toHaveBeenCalledTimes(1));

    start.resolve({ state: 'recording', elapsedMs: 0, sampleRateHz: 16_000 });
    await waitFor(() => expect(screen.getByRole('button', { name: 'Stop and save voice note' })).toBeDefined());
  });

  it('keeps a finalized local voice note visible for retry or explicit discard after a save failure', async () => {
    const api = apiWith({
      stopAudioCapture: vi.fn().mockRejectedValue(new Error('pre-commit storage failure')),
      getAudioRecordingStatus: vi.fn()
        .mockResolvedValueOnce({ state: 'idle', elapsedMs: 0 })
        .mockResolvedValueOnce({ state: 'finalizing', elapsedMs: 250, sampleRateHz: 16_000 }),
    });
    render(App, { props: { api } });
    await waitFor(() => expect(api.getAudioRecordingStatus).toHaveBeenCalledTimes(1));

    await fireEvent.click(screen.getByRole('button', { name: 'Start voice note' }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Stop and save voice note' })).toBeDefined());
    await fireEvent.click(screen.getByRole('button', { name: 'Stop and save voice note' }));

    const retryButton = await screen.findByRole('button', { name: 'Retry saving voice note' });
    expect(retryButton.classList).toContain('toolbar-button--attention');
    expect(retryButton.classList).not.toContain('toolbar-button--recording');
    expect(
      (screen.getByRole('button', {
        name: 'Stop or discard the voice note before hiding Capture',
      }) as HTMLButtonElement).disabled,
    ).toBe(true);
    await expandWidget();
    expect(screen.getByText('Voice note finalized locally — retry save or discard it.')).toBeDefined();
    expect(screen.getByRole('button', { name: 'Discard current voice note' })).toBeDefined();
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
    render(App, { props: { api } });

    await fireEvent.click(screen.getByRole('button', { name: 'Start voice note' }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Stop and save voice note' })).toBeDefined());
    await fireEvent.click(screen.getByRole('button', { name: 'Stop and save voice note' }));

    await expandWidget();
    await waitFor(() => expect(captureStatus().textContent).toContain('durably accepted'));
  });

  it('offers explicit discard only after expanding an active voice note', async () => {
    const api = apiWith({ getAudioRecordingStatus: vi.fn().mockResolvedValue({ state: 'recording', elapsedMs: 2_000, sampleRateHz: 16_000 }) });
    render(App, { props: { api } });
    await expandWidget();

    await waitFor(() => expect(screen.getByRole('button', { name: 'Discard current voice note' })).toBeDefined());
    await fireEvent.click(screen.getByRole('button', { name: 'Discard current voice note' }));
    await waitFor(() => expect(api.cancelAudioCapture).toHaveBeenCalledTimes(1));
    expect(captureStatus().textContent).toContain('Voice note discarded');
  });

  it('does not let a delayed older recording status overwrite a completed stop', async () => {
    const oldStatus = deferred<{ state: 'recording'; elapsedMs: number; sampleRateHz: number }>();
    const api = apiWith({ getAudioRecordingStatus: vi.fn().mockReturnValueOnce(oldStatus.promise) });
    render(App, { props: { api } });

    await fireEvent.click(screen.getByRole('button', { name: 'Start voice note' }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Stop and save voice note' })).toBeDefined());
    await fireEvent.click(screen.getByRole('button', { name: 'Stop and save voice note' }));
    await waitFor(() => expect(api.stopAudioCapture).toHaveBeenCalledTimes(1));
    oldStatus.resolve({ state: 'recording', elapsedMs: 9_000, sampleRateHz: 16_000 });

    await waitFor(() => expect(screen.getByRole('button', { name: 'Start voice note' })).toBeDefined());
  });

  it('does not let a delayed older recording status overwrite an explicit discard', async () => {
    const oldStatus = deferred<{ state: 'recording'; elapsedMs: number; sampleRateHz: number }>();
    const api = apiWith({ getAudioRecordingStatus: vi.fn().mockReturnValueOnce(oldStatus.promise) });
    render(App, { props: { api } });

    await fireEvent.click(screen.getByRole('button', { name: 'Start voice note' }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Stop and save voice note' })).toBeDefined());
    await expandWidget();
    await fireEvent.click(screen.getByRole('button', { name: 'Discard current voice note' }));
    await waitFor(() => expect(api.cancelAudioCapture).toHaveBeenCalledTimes(1));
    oldStatus.resolve({ state: 'recording', elapsedMs: 9_000, sampleRateHz: 16_000 });

    await waitFor(() => expect(screen.queryByRole('button', { name: 'Discard current voice note' })).toBeNull());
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
    render(App, { props: { api } });
    await waitFor(() => expect(api.getAudioRecordingStatus).toHaveBeenCalledTimes(1));

    await fireEvent.click(screen.getByRole('button', { name: 'Start voice note' }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Stop and save voice note' })).toBeDefined());
    await fireEvent.click(screen.getByRole('button', { name: 'Stop and save voice note' }));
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
    await waitFor(() => expect(screen.getByRole('button', { name: 'Start voice note' })).toBeDefined());

    await fireEvent.click(screen.getByRole('button', { name: 'Start voice note' }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Stop and save voice note' })).toBeDefined());
    await expandWidget();
    await fireEvent.click(screen.getByRole('button', { name: 'Discard current voice note' }));
    await waitFor(() => expect(api.cancelAudioCapture).toHaveBeenCalledTimes(1));
    const callsDuringDiscard = vi.mocked(api.getAudioRecordingStatus).mock.calls.length;
    await new Promise((resolve) => window.setTimeout(resolve, 850));
    expect(api.getAudioRecordingStatus).toHaveBeenCalledTimes(callsDuringDiscard);
    discard.resolve(true);
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Discard current voice note' })).toBeNull());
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
    render(App, { props: { api } });

    await waitFor(() => expect(openQuickCapture).toBeTypeOf('function'));
    nativeRequestPending = true;
    openQuickCapture?.();

    const textarea = await screen.findByLabelText('What do you want to remember?');
    await waitFor(() => expect(document.activeElement).toBe(textarea));
    expect(api.setWidgetExpanded).toHaveBeenLastCalledWith(true);
  });

  it('loads each pending browser append once, then acknowledges it after applying it', async () => {
    const appendIntent = {
      captureId: '01993a2c-0d40-7000-9000-000000000002',
      text: 'Selected browser text',
    };
    const api = apiWith({ listPendingAppendIntents: vi.fn().mockResolvedValue([appendIntent]) });
    render(App, { props: { api } });

    await expandWidget();
    const textarea = await screen.findByLabelText('What do you want to remember?');
    await waitFor(() => expect((textarea as HTMLTextAreaElement).value).toBe('Selected browser text'));
    await waitFor(() => expect(api.acknowledgeAppendIntent).toHaveBeenCalledWith(appendIntent.captureId));

    await fireEvent.click(screen.getByRole('button', { name: 'Collapse Capture details' }));
    await waitFor(() => expect(screen.getByRole('toolbar', { name: 'Capture toolbar' })).toBeDefined());
    await expandWidget();
    expect((screen.getByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe('Selected browser text');
    expect(api.acknowledgeAppendIntent).toHaveBeenCalledTimes(1);
  });

  it('keeps the old backend disabled while local capture is available', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await expandWidget();
    await selectView('Settings');
    expect(screen.getByLabelText('Pandatask REST address')).toBeDefined();
    expect(screen.queryByLabelText('Carlina address')).toBeNull();
    expect(api.connectPandatask).not.toHaveBeenCalled();
  });

  it('shows granted portal bindings and offers configuration explicitly', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await expandWidget();
    await selectView('Settings');
    await fireEvent.click(await screen.findByRole('button', { name: 'Configure shortcuts' }));
    expect(api.configureShortcuts).toHaveBeenCalledOnce();
    expect(screen.getAllByText('Selection: Ctrl+Alt+Shift+Space').length).toBeGreaterThan(0);
  });

  it('reports denied portal shortcuts without claiming a default works', async () => {
    const api = apiWith({ getShortcutStatus: vi.fn().mockResolvedValue({ backend: 'portal', state: 'denied', portalVersion: 2, openLabel: null, selectionLabel: null, canConfigure: true }) });
    render(App, { props: { api } });
    await expandWidget();
    await selectView('Settings');
    expect(await screen.findByText('portal: denied')).toBeDefined();
    await fireEvent.click(screen.getByRole('button', { name: 'Reconnect shortcuts' }));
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
    render(App, { props: { api } });

    await expandWidget();
    await selectView('Settings');
    await waitFor(() => {
      const summary = screen.getByText(/1 queued/).textContent;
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
    render(App, { props: { api } });

    await expandWidget();
    await waitFor(() => expect(api.acknowledgeAppendIntent).toHaveBeenCalledTimes(1));
    await fireEvent.click(screen.getByRole('button', { name: 'Collapse Capture details' }));
    await waitFor(() => expect(screen.getByRole('toolbar', { name: 'Capture toolbar' })).toBeDefined());
    await expandWidget();

    expect((screen.getByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe('Durably pending selection');
    await waitFor(() => expect(api.acknowledgeAppendIntent).toHaveBeenCalledTimes(2));
  });

  it('lets an early native quick-open request win after the initial compact resize', async () => {
    const initialCompactResize = deferred<void>();
    let firstCompactRequest = true;
    let nativeRequestPending = true;
    const api = apiWith({
      setWidgetExpanded: vi.fn((nextExpanded: boolean) => {
        if (!nextExpanded && firstCompactRequest) {
          firstCompactRequest = false;
          return initialCompactResize.promise;
        }
        return Promise.resolve();
      }),
      consumeQuickCaptureRequest: vi.fn(async () => {
        const pending = nativeRequestPending;
        nativeRequestPending = false;
        return pending ? { kind: 'open' as const } : null;
      }),
    });
    render(App, { props: { api } });

    await waitFor(() => expect(api.setWidgetExpanded).toHaveBeenCalledWith(false));
    expect(api.onOpenQuickCapture).not.toHaveBeenCalled();

    initialCompactResize.resolve();

    const textarea = await screen.findByLabelText('What do you want to remember?');
    await waitFor(() => expect(document.activeElement).toBe(textarea));
    expect(api.setWidgetExpanded).toHaveBeenNthCalledWith(1, false);
    expect(api.setWidgetExpanded).toHaveBeenNthCalledWith(2, true);
  });

  it('saves with Enter, then returns to the floating toolbar after the durable receipt returns', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await expandWidget();
    const textarea = screen.getByLabelText('What do you want to remember?');

    await fireEvent.input(textarea, { target: { value: 'Call Maria on Tuesday' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });

    expect(api.saveTextCapture).toHaveBeenCalledWith('Call Maria on Tuesday');
    await waitFor(() => expect(screen.getByRole('toolbar', { name: 'Capture toolbar' })).toBeDefined());
    expect(api.setWidgetExpanded).toHaveBeenLastCalledWith(false);
    await expandWidget();
    expect(captureStatus().textContent).toContain('Saved');
    expect(screen.getByText(/Saved at/)).toBeDefined();
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();
  });

  it('does not clear the draft or hide until the save command resolves a receipt', async () => {
    const durableSave = deferred<CaptureReceipt>();
    const api = apiWith({ saveTextCapture: vi.fn().mockReturnValue(durableSave.promise) });
    render(App, { props: { api } });
    await expandWidget();
    const textarea = screen.getByLabelText('What do you want to remember?');

    await fireEvent.input(textarea, { target: { value: 'Do this after lunch' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });

    expect((textarea as HTMLTextAreaElement).value).toBe('Do this after lunch');
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();

    durableSave.resolve(receipt);
    await waitFor(() => expect(screen.getByRole('toolbar', { name: 'Capture toolbar' })).toBeDefined());
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();
  });

  it('keeps newer edits and the window open when a pending save resolves', async () => {
    const durableSave = deferred<CaptureReceipt>();
    const api = apiWith({ saveTextCapture: vi.fn().mockReturnValue(durableSave.promise) });
    render(App, { props: { api } });
    await expandWidget();
    const textarea = screen.getByLabelText('What do you want to remember?');

    await fireEvent.input(textarea, { target: { value: 'First thought' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });
    await fireEvent.input(textarea, { target: { value: 'Second thought' } });

    durableSave.resolve(receipt);
    await waitFor(() => expect(captureStatus().textContent).toContain('newer draft kept'));
    expect((textarea as HTMLTextAreaElement).value).toBe('Second thought');
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();
    expect(screen.getByText(/Saved at/)).toBeDefined();
  });

  it('keeps a Shift+Enter line break in the draft instead of saving', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await expandWidget();
    const textarea = screen.getByLabelText('What do you want to remember?');

    await fireEvent.input(textarea, { target: { value: 'First line' } });
    await fireEvent.keyDown(textarea, { key: 'Enter', shiftKey: true });

    expect(api.saveTextCapture).not.toHaveBeenCalled();
    expect((textarea as HTMLTextAreaElement).value).toBe('First line');
  });

  it('rejects whitespace without clearing the draft', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await expandWidget();
    const textarea = screen.getByLabelText('What do you want to remember?');

    await fireEvent.input(textarea, { target: { value: '   \n  ' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });

    expect(api.saveTextCapture).not.toHaveBeenCalled();
    expect((textarea as HTMLTextAreaElement).value).toBe('   \n  ');
    expect(captureStatus().textContent).toContain('Add a thought first');
  });

  it('preserves the draft if the local save fails', async () => {
    const api = apiWith({ saveTextCapture: vi.fn().mockRejectedValue(new Error('unavailable')) });
    render(App, { props: { api } });
    await expandWidget();
    const textarea = screen.getByLabelText('What do you want to remember?');

    await fireEvent.input(textarea, { target: { value: 'Do not lose this' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });

    expect((textarea as HTMLTextAreaElement).value).toBe('Do not lose this');
    await waitFor(() => expect(captureStatus().textContent).toContain('draft kept'));
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();
  });

  it('keeps the saved result and collapses without using the hide command', async () => {
    const api = apiWith({ hideCaptureWindow: vi.fn().mockRejectedValue(new Error('blocked')) });
    render(App, { props: { api } });
    await expandWidget();
    const textarea = screen.getByLabelText('What do you want to remember?');

    await fireEvent.input(textarea, { target: { value: 'Saved despite window trouble' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });

    await waitFor(() => expect(screen.getByRole('toolbar', { name: 'Capture toolbar' })).toBeDefined());
    expect(api.setWidgetExpanded).toHaveBeenLastCalledWith(false);
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();
  });

  it('keeps a truthful saved receipt if the compositor rejects post-save collapse', async () => {
    let compactRequests = 0;
    const api = apiWith({
      setWidgetExpanded: vi.fn(async (nextExpanded: boolean) => {
        if (!nextExpanded && ++compactRequests > 1) {
          throw new Error('resize rejected');
        }
      }),
    });
    render(App, { props: { api } });
    await expandWidget();
    const textarea = screen.getByLabelText('What do you want to remember?');

    await fireEvent.input(textarea, { target: { value: 'Committed once' } });
    await fireEvent.keyDown(textarea, { key: 'Enter' });

    await waitFor(() => expect(captureStatus().textContent).toContain('Saved locally'));
    expect(captureStatus().textContent).toContain('couldn’t return to toolbar');
    expect((screen.getByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe('');
    expect(screen.getByText(/Saved at/)).toBeDefined();
    expect(api.saveTextCapture).toHaveBeenCalledTimes(1);
  });

  it('only lets Escape collapse an empty, unchanged capture widget', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await expandWidget();
    const textarea = screen.getByLabelText('What do you want to remember?');

    await fireEvent.input(textarea, { target: { value: 'Keep the draft' } });
    await fireEvent.keyDown(textarea, { key: 'Escape' });
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();

    await fireEvent.input(textarea, { target: { value: '' } });
    await fireEvent.keyDown(textarea, { key: 'Escape' });
    await waitFor(() => expect(screen.getByRole('toolbar', { name: 'Capture toolbar' })).toBeDefined());
    expect(api.setWidgetExpanded).toHaveBeenLastCalledWith(false);
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();
  });

  it('keeps capture as a dense toolbar until an action expands receipts and recovery', async () => {
    const api = apiWith({ listCaptureReceipts: vi.fn().mockResolvedValue([receipt]) });
    render(App, { props: { api } });

    expect(screen.queryByRole('heading', { name: 'Recent captures' })).toBeNull();
    expect(screen.queryByText('Recovery')).toBeNull();

    await expandWidget();

    expect(api.setWidgetExpanded).toHaveBeenCalledWith(true);
    expect(screen.getByRole('button', { name: 'Collapse Capture details' }).getAttribute('aria-expanded')).toBe('true');
    expect(screen.queryByRole('heading', { name: 'Recent captures' })).toBeNull();
    await selectView('Recent');
    expect(screen.getByRole('heading', { name: 'Recent captures' })).toBeDefined();
    await selectView('Settings');
    expect(screen.getByText('Recovery')).toBeDefined();

    await fireEvent.click(screen.getByRole('button', { name: 'Collapse Capture details' }));

    await waitFor(() => expect(api.setWidgetExpanded).toHaveBeenLastCalledWith(false));
    expect(screen.queryByRole('heading', { name: 'Recent captures' })).toBeNull();
  });

  it('requires explicit confirmation before applying a signed release update', async () => {
    const api = apiWith({
      checkForReleaseUpdate: vi.fn().mockResolvedValue({ available: true, version: '0.1.2', notes: 'Linux fixes.', reviewFingerprint: 'a'.repeat(64) }),
    });
    render(App, { props: { api } });
    await expandWidget();
    await selectView('Settings');

    await waitFor(() => expect((screen.getByRole('button', { name: 'Check for updates' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(screen.getByRole('button', { name: 'Check for updates' }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Review 0.1.2' })).toBeDefined());
    expect(api.applyReleaseUpdate).not.toHaveBeenCalled();

    await fireEvent.click(screen.getByRole('button', { name: 'Review 0.1.2' }));
    expect(screen.getByText('Apply 0.1.2 and restart?')).toBeDefined();
    await fireEvent.click(screen.getByRole('button', { name: 'Apply and restart' }));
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
    render(App, { props: { api } });
    await expandWidget();
    await selectView('Settings');

    await waitFor(() => expect(screen.getByRole('button', { name: 'Review rollback to 0.1.1' })).toBeDefined());
    expect(api.rollbackRelease).not.toHaveBeenCalled();
    await fireEvent.click(screen.getByRole('button', { name: 'Review rollback to 0.1.1' }));
    expect(screen.getByText('Restore 0.1.1 and restart?')).toBeDefined();
    await fireEvent.click(screen.getByRole('button', { name: 'Roll back and restart' }));
    await waitFor(() => expect(api.rollbackRelease).toHaveBeenCalledTimes(1));
  });

  it('shows keyboard instructions and keeps the empty-editor Escape hint accessible', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await expandWidget();

    expect(screen.getByText('Shift + Enter').closest('p')?.id).toBe('capture-help');
    expect(screen.getByText('. Escape returns to the toolbar when the capture is empty.').classList.contains('sr-only')).toBe(true);
  });

  it('can hide the frameless widget from its icon rail without touching the draft', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await expandWidget();
    const textarea = screen.getByLabelText('What do you want to remember?');
    await fireEvent.input(textarea, { target: { value: 'Keep this exactly as written' } });

    await fireEvent.click(screen.getByRole('button', { name: 'Hide Capture widget' }));

    await waitFor(() => expect(api.hideCaptureWindow).toHaveBeenCalledTimes(1));
    expect((textarea as HTMLTextAreaElement).value).toBe('Keep this exactly as written');
  });

  it('starts a native drag from the toolbar background', async () => {
    const api = apiWith();
    render(App, { props: { api } });

    await fireEvent.pointerDown(screen.getByRole('toolbar', { name: 'Capture toolbar' }), { button: 0 });

    expect(api.startWidgetDrag).toHaveBeenCalledTimes(1);
  });

  it('exposes an accessible south-east resize handle only while expanded', async () => {
    const api = apiWith();
    render(App, { props: { api } });

    expect(screen.queryByRole('button', { name: 'Resize expanded Capture widget' })).toBeNull();
    await expandWidget();
    const handle = screen.getByRole('button', { name: 'Resize expanded Capture widget' });
    await waitFor(() => expect((handle as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.pointerDown(handle, { button: 0 });
    expect(api.startWidgetResize).toHaveBeenCalledTimes(1);

    await fireEvent.click(screen.getByRole('button', { name: 'Collapse Capture details' }));
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Resize expanded Capture widget' })).toBeNull());
  });

  it('keeps expanded content in one scroll region beneath the fixed header', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await expandWidget();

    const header = screen.getByRole('toolbar', { name: 'Capture window controls' });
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
    render(App, { props: { api } });
    await expandWidget();
    const textarea = screen.getByLabelText('What do you want to remember?');
    await fireEvent.input(textarea, { target: { value: 'Keep this draft' } });
    await selectView('Settings');
    await fireEvent.input(screen.getByLabelText('Recovery password'), { target: { value: 'one' } });
    await fireEvent.input(screen.getByLabelText('Confirm recovery password'), { target: { value: 'two' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Create recovery export' }));

    expect(api.exportRecovery).not.toHaveBeenCalled();
    expect((textarea as HTMLTextAreaElement).value).toBe('Keep this draft');
    expect(screen.getByRole('status', { name: 'Recovery status' }).textContent).toContain('do not match');
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();
  });

  it('shows recovery export success and clears only recovery password fields', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await expandWidget();
    const textarea = screen.getByLabelText('What do you want to remember?');
    await fireEvent.input(textarea, { target: { value: 'Keep this draft too' } });
    await selectView('Settings');
    const password = screen.getByLabelText('Recovery password');
    const confirmation = screen.getByLabelText('Confirm recovery password');
    await fireEvent.input(password, { target: { value: 'recovery password' } });
    await fireEvent.input(confirmation, { target: { value: 'recovery password' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Create recovery export' }));

    await waitFor(() => expect(api.exportRecovery).toHaveBeenCalledWith('recovery password'));
    expect((password as HTMLInputElement).value).toBe('');
    expect((confirmation as HTMLInputElement).value).toBe('');
    expect((textarea as HTMLTextAreaElement).value).toBe('Keep this draft too');
    await waitFor(() => expect(screen.getByRole('status', { name: 'Recovery status' }).textContent).toContain('created for 2 captures'));
  });

  it('reports recovery cancellation and import failure without touching the draft', async () => {
    const api = apiWith({
      exportRecovery: vi.fn().mockResolvedValue({ cancelled: true, captureCount: 0 }),
      importRecovery: vi.fn().mockRejectedValue(new Error('invalid archive')),
    });
    render(App, { props: { api } });
    await expandWidget();
    const textarea = screen.getByLabelText('What do you want to remember?');
    await fireEvent.input(textarea, { target: { value: 'Still here' } });
    await selectView('Settings');
    await fireEvent.input(screen.getByLabelText('Recovery password'), { target: { value: 'password' } });
    await fireEvent.input(screen.getByLabelText('Confirm recovery password'), { target: { value: 'password' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Create recovery export' }));
    await waitFor(() => expect(screen.getByRole('status', { name: 'Recovery status' }).textContent).toContain('cancelled'));

    await fireEvent.input(screen.getByLabelText('Recovery archive password'), { target: { value: 'password' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Import recovery export' }));
    await waitFor(() => expect(screen.getByRole('status', { name: 'Recovery status' }).textContent).toContain('Could not import'));
    expect((textarea as HTMLTextAreaElement).value).toBe('Still here');
    expect(api.hideCaptureWindow).not.toHaveBeenCalled();
  });

  it('shows imported and skipped recovery counts', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await expandWidget();
    await selectView('Settings');
    await fireEvent.input(screen.getByLabelText('Recovery archive password'), { target: { value: 'password' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Import recovery export' }));

    await waitFor(() => expect(api.importRecovery).toHaveBeenCalledWith('password'));
    await waitFor(() => expect(screen.getByRole('status', { name: 'Recovery status' }).textContent).toContain('added 2 captures and skipped 1 duplicate'));
  });
});

describe('Pandatask connection and explicit queue controls', () => {
  const profile = { profileId: '01993a2c-0d40-7000-9000-000000000503', restRoot: 'https://pandatask.example/wp-json/pandatask/v1/', actorUserId: 7, username: 'collector' };
  const localDestination = { captureId: receipt.captureId, profileId: null, state: 'protected_local' as const, errorCode: null, noteId: null, noteVersion: null, requestDigest: null, nextRetryAtMs: null };
  it('clears transient application passwords even when verification fails', async () => {
    const api = apiWith({ connectPandatask: vi.fn().mockRejectedValue('authentication_required') });
    render(App, { props: { api } }); await expandWidget(); await selectView('Settings');
    await fireEvent.input(screen.getByLabelText('Pandatask REST address'), { target: { value: profile.restRoot } });
    await fireEvent.input(screen.getByLabelText('WordPress username'), { target: { value: profile.username } });
    const password = screen.getByLabelText('Application password');
    await fireEvent.input(password, { target: { value: 'synthetic disposable password' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Verify and connect' }));
    await waitFor(() => expect(screen.getByRole('status', { name: 'Connection status' }).textContent).toContain('Could not verify'));
    expect((password as HTMLInputElement).value).toBe('');
    expect(api.connectPandatask).toHaveBeenCalledWith(profile.restRoot, profile.username, 'synthetic disposable password');
  });
  it('requires reviewed assignment before an unassigned capture can leave this device', async () => {
    const api = apiWith({
      getDeliveryStatus: vi.fn().mockResolvedValue({ ...unpairedDelivery, state: 'paired', profiles: [profile], activeProfile: profile, unassignedCount: 1 }),
      listCaptureReceipts: vi.fn().mockResolvedValue([receipt]), listCaptureDestinations: vi.fn().mockResolvedValue([localDestination]),
      getCapture: vi.fn().mockResolvedValue({ ...receipt, text: 'A private saved thought' }),
    });
    render(App, { props: { api } }); await expandWidget(); await selectView('Recent');
    await fireEvent.click(screen.getByRole('button', { name: /Saved at/ }));
    await screen.findByText('A private saved thought');
    await fireEvent.click(screen.getByRole('button', { name: 'Send to selected account…' }));
    expect(api.assignCaptureProfile).not.toHaveBeenCalled();
    await fireEvent.click(screen.getByRole('button', { name: 'Confirm destination' }));
    await waitFor(() => expect(api.assignCaptureProfile).toHaveBeenCalledWith(receipt.captureId, profile.profileId));
  });
  it('only exposes local cleanup for accepted captures and asks before removing bytes', async () => {
    const api = apiWith({ listCaptureReceipts: vi.fn().mockResolvedValue([receipt]), listCaptureDestinations: vi.fn().mockResolvedValue([{ ...localDestination, state: 'accepted', profileId: profile.profileId, noteId: 23, noteVersion: 1, requestDigest: '1'.repeat(64) }]), getCapture: vi.fn().mockResolvedValue({ ...receipt, text: 'Accepted thought' }) });
    render(App, { props: { api } }); await expandWidget(); await selectView('Recent');
    await fireEvent.click(screen.getByRole('button', { name: /Saved at/ }));
    await fireEvent.click(await screen.findByRole('button', { name: 'Free local space…' }));
    expect(api.removeAcceptedLocalCapture).not.toHaveBeenCalled();
    await fireEvent.click(screen.getByRole('button', { name: 'Remove local copy' }));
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
    render(App, { props: { api } }); await expandWidget(); await selectView('Recent');
    await fireEvent.click(screen.getByRole('button', { name: /Saved at/ }));
    await fireEvent.click(await screen.findByRole('button', { name: 'Create smaller upload copy' }));
    await screen.findByText('Smaller screenshot ready for review');
    expect(api.createScreenshotUploadCopy).toHaveBeenCalledWith(receipt.captureId);
    expect(api.getCapture).toHaveBeenLastCalledWith(copy.captureId);
    expect(api.assignCaptureProfile).not.toHaveBeenCalled();
    expect(api.deleteCapture).not.toHaveBeenCalled();
    expect(api.removeAcceptedLocalCapture).not.toHaveBeenCalled();
    expect(screen.getByRole('button', { name: 'Send to selected account…' })).toBeDefined();
  });
  it('reloads the native draft identity after restoring a backup into an empty draft', async () => {
    const restored = { draftId: '01993a2c-0d40-7000-9000-000000000888', revision: 7, text: 'Recovered protected thought', pasteHint: null };
    const api = apiWith({ loadOrdinaryDraft: vi.fn().mockResolvedValueOnce({ ...restored, draftId: receipt.captureId, revision: 0, text: '' }).mockResolvedValue(restored), importRecovery: vi.fn().mockResolvedValue({ cancelled: false, importedCount: 0, skippedCount: 0, complete: true, draftRestored: true }) });
    render(App, { props: { api } }); await expandWidget(); await selectView('Settings');
    await fireEvent.input(screen.getByLabelText('Recovery archive password'), { target: { value: 'disposable' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Import recovery export' }));
    await waitFor(() => expect(screen.getByRole('status', { name: 'Recovery status' }).textContent).toContain('restored the protected draft'));
    await selectView('Write');
    expect((screen.getByLabelText('What do you want to remember?') as HTMLTextAreaElement).value).toBe(restored.text);
  });
});
