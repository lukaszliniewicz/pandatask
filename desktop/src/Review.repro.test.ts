import { fireEvent, render, screen, waitFor } from '@testing-library/svelte';
import { describe, expect, it, vi } from 'vitest';

import App from './App.svelte';
import type {
  CaptureApi,
  CaptureReceipt,
  DeliveryStatus,
  RecoveryExportReceipt,
  RecoveryImportReceipt,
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
  let protectedState = { draftId: receipt.captureId, revision: 0, text: '', pasteHint: null as import('./lib/types').PasteHint | null };
  const api: CaptureApi = {
    forgetSelectionSource: async () => undefined,
    captureSelectionForNote: vi.fn().mockResolvedValue({ status: 'empty' }),
    savePassage: vi.fn().mockResolvedValue({ status: 'empty' }),
    releasePassage: vi.fn().mockResolvedValue(undefined),
    undoPassage: vi.fn().mockResolvedValue(undefined),
    movePassageToDraft: vi.fn().mockResolvedValue({ status: 'empty' }),
    attachScreenshotToDraft: vi.fn().mockResolvedValue({ status: 'cancelled' }),
    pasteImageIntoDraft: vi.fn().mockResolvedValue({ status: 'empty' }),
    removeDraftScreenshot: vi.fn(),
    discardOrdinaryDraft: vi.fn(),
    readDraftScreenshot: vi.fn(),
    replaceDraftScreenshot: vi.fn(),
    setPanelMarkup: vi.fn(),
    loadOrdinaryDraft: vi.fn(async () => ({ ...protectedState })),
    updateOrdinaryDraft: vi.fn(async (draftId, expectedRevision, text, pasteHint) => {
      protectedState = { draftId, revision: expectedRevision + 1, text, pasteHint };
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
    consumeQuickCaptureRequest: vi.fn().mockResolvedValueOnce({ kind: 'open' }).mockResolvedValue(null),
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

function captureStatus() {
  return screen.getByRole('status', { name: 'Capture status' });
}

/** The panel opens itself for the shortcut that `apiWith` leaves waiting. */
async function panelOpened() {
  const editor = screen.getByLabelText('What do you want to remember?');
  await waitFor(() => expect(document.activeElement).toBe(editor));
}

async function selectView(name: 'Write' | 'Recent' | 'Settings') {
  const button = screen.getByRole('button', { name });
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

describe('Review regression protections', () => {
  it('releases resize controls after annotation protection fails', async () => {
    const api = apiWith({
      listPendingAnnotationIntents: vi.fn().mockResolvedValue([{
        parentCaptureId: '01993a2c-0d40-7000-9000-000000000168',
        intentId: '01993a2c-0d40-7000-9000-000000000169',
        mode: 'write', draft: '',
      }]),
      updateAnnotationDraft: vi.fn().mockRejectedValue(new Error('disposable storage fault')),
    });
    render(App, { props: { api } });
    await panelOpened();
    await fireEvent.input(await screen.findByLabelText('Annotation for saved screenshot'), { target: { value: 'Keep this annotation' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Close panel' }));
    await waitFor(() => expect(captureStatus().textContent).toContain('Couldn’t protect'));
    vi.mocked(api.updateAnnotationDraft).mockResolvedValue(undefined);
    await fireEvent.click(screen.getByRole('button', { name: 'Save annotation' }));
    await waitFor(() => expect(screen.queryByLabelText('Annotation for saved screenshot')).toBeNull());
    expect((screen.getByRole('button', { name: 'Close panel' }) as HTMLButtonElement).disabled).toBe(false);
    expect((screen.getByRole('button', { name: 'Resize panel' }) as HTMLButtonElement).disabled).toBe(false);
  });

  it('freezes the submitted annotation while its local save resolves', async () => {
    const saved = deferred<CaptureReceipt>();
    const api = apiWith({
      listPendingAnnotationIntents: vi.fn().mockResolvedValue([{
        parentCaptureId: '01993a2c-0d40-7000-9000-000000000168',
        intentId: '01993a2c-0d40-7000-9000-000000000169',
        mode: 'write', draft: '',
      }]),
      saveAnnotationText: vi.fn().mockReturnValue(saved.promise),
    });
    render(App, { props: { api } });
    await panelOpened();
    const annotation = await screen.findByLabelText('Annotation for saved screenshot');
    await fireEvent.input(annotation, { target: { value: 'Submitted annotation' } });
    await fireEvent.click(screen.getByRole('button', { name: 'Save annotation' }));
    await waitFor(() => expect(api.saveAnnotationText).toHaveBeenCalledWith(expect.any(String), 'Submitted annotation'));
    expect((annotation as HTMLTextAreaElement).readOnly).toBe(true);
    saved.resolve(receipt);
    await waitFor(() => expect(screen.queryByLabelText('Annotation for saved screenshot')).toBeNull());
    expect(api.saveAnnotationText).toHaveBeenCalledTimes(1);
    expect(api.updateAnnotationDraft).not.toHaveBeenCalledWith(expect.any(String), 'Newer annotation that was never submitted');
  });

  it('does not submit Enter while an IME composition is active', async () => {
    const api = apiWith();
    render(App, { props: { api } });
    await panelOpened();
    const editor = screen.getByRole('textbox', { name: 'What do you want to remember?' });
    await fireEvent.input(editor, { target: { value: '日本語' } });
    await fireEvent.compositionStart(editor);
    await fireEvent.keyDown(editor, { key: 'Enter', code: 'Enter', isComposing: true });
    expect(api.saveTextCapture).not.toHaveBeenCalled();
    await fireEvent.compositionEnd(editor);
    await fireEvent.keyDown(editor, { key: 'Enter', code: 'Enter', isComposing: false });
    await waitFor(() => expect(api.saveTextCapture).toHaveBeenCalledWith('日本語'));
  });

  it('protects the ordinary draft before a process-restarting update', async () => {
    const api = apiWith({
      checkForReleaseUpdate: vi.fn().mockResolvedValue({ available: true, version: '0.1.5', notes: 'Disposable update fixture.', reviewFingerprint: 'a'.repeat(64) }),
    });
    render(App, { props: { api } });
    await panelOpened();
    await fireEvent.input(screen.getByRole('textbox', { name: 'What do you want to remember?' }), { target: { value: 'Unfinished typed thought' } });
    await selectView('Settings');
    await waitFor(() => expect((screen.getByRole('button', { name: 'Check for updates' }) as HTMLButtonElement).disabled).toBe(false));
    await fireEvent.click(screen.getByRole('button', { name: 'Check for updates' }));
    await fireEvent.click(await screen.findByRole('button', { name: 'Review 0.1.5' }));
    await fireEvent.click(screen.getByRole('button', { name: 'Apply and restart' }));
    await waitFor(() => expect(api.applyReleaseUpdate).toHaveBeenCalledTimes(1));
    expect(api.updateOrdinaryDraft).toHaveBeenCalledWith(expect.any(String), expect.any(Number), 'Unfinished typed thought', null, null, null, null);
    expect(vi.mocked(api.updateOrdinaryDraft).mock.invocationCallOrder.at(-1)).toBeLessThan(vi.mocked(api.applyReleaseUpdate).mock.invocationCallOrder[0]);
    expect(api.saveTextCapture).not.toHaveBeenCalled();
  });
});
