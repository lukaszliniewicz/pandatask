<script lang="ts">
  import { onMount, tick } from 'svelte';

  import { tauriCaptureApi } from './lib/capture';
  import { ProtectedDraft } from './lib/ordinary-draft';
  import type {
    AnnotationIntentMode,
    AudioRecordingStatus,
    CaptureApi,
    CaptureReceipt,
    CaptureDestination,
    CaptureStorageStatus,
    DecryptedCapture,
    CapturePreferences,
    CapturePreferencesUpdate,
    DeliveryStatus,
    PendingAnnotationIntent,
    PendingAppendIntent,
    PasteContext,
    PasteHint,
    ReleaseStatus,
    UpdateCheck,
    ShortcutStatus,
    OrdinaryDraft,
  } from './lib/types';

  let { api = tauriCaptureApi }: { api?: CaptureApi } = $props();

  let draft = $state('');
  let draftReady = $state(false);
  let draftProtection = $state<'dirty' | 'saving' | 'saved' | 'error'>('saved');
  let draftTimer: number | undefined;
  let view = $state<'write' | 'recent' | 'settings'>('write');
  let shortcutStatus = $state<ShortcutStatus | null>(null);
  const protectedDraft = new ProtectedDraft({
    loadOrdinaryDraft: () => api.loadOrdinaryDraft(),
    updateOrdinaryDraft: (...args) => api.updateOrdinaryDraft(...args),
    commitOrdinaryDraft: (...args) => api.commitOrdinaryDraft(...args),
  }, (receipt, submittedText) => {
    receipts = [receipt, ...receipts.filter((item) => item.captureId !== receipt.captureId)].slice(0, 20);
    if (!saving && draft === submittedText) {
      draft = '';
      draftSelectionSource = null;
      draftSelectionSourceUnknown = false;
      draftScreenshot = null;
      pendingPasteHint = null;
      feedbackKind = 'saved';
      feedback = 'Saved locally; the previous receipt was recovered.';
    }
  });

  let receipts = $state<CaptureReceipt[]>([]);
  let saving = $state(false);
  let selectionReviewRequest = $state<string | null>(null);
  let typingFocusUntil = 0;
  let nativeWindowFocused = false;
  let settingsTab = $state<HTMLButtonElement | undefined>(undefined);
  let feedback = $state('');
  let feedbackKind = $state<'idle' | 'pending' | 'saved' | 'error'>('idle');
  let recoveryExportPassword = $state('');
  let recoveryExportConfirmation = $state('');
  let recoveryImportPassword = $state('');
  let recoveryBusy = $state<'export' | 'import' | null>(null);
  let recoveryFeedback = $state('');
  let recoveryFeedbackKind = $state<'idle' | 'saved' | 'error'>('idle');
  let deliveryStatus = $state<DeliveryStatus>({ state: 'unpaired', pendingCount: 0, unsupportedCount: 0, profiles: [], unassignedCount: 0, attentionCount: 0, acceptedCount: 0 });
  let destinations = $state<CaptureDestination[]>([]);
  let selectedCapture = $state<DecryptedCapture | null>(null);
  let selectedCaptureId = $state<string | null>(null);
  let recentBusy = $state(false);
  let recentFeedback = $state('');
  let assignReview = $state<string | null>(null);
  let removeReview = $state<string | null>(null);
  let storageStatus = $state<CaptureStorageStatus | null>(null);
  let connectionRoot = $state('');
  let connectionUsername = $state('');
  let connectionPassword = $state('');
  let connectionBusy = $state(false);
  let connectionFeedback = $state('');
  let lifecycleBusy = $state(false);
  let expanded = $state(false);
  let resizingWidget = $state(true);
  let preferences = $state<CapturePreferences | null>(null);
  let preferencesBusy = $state(false);
  let preferencesFeedback = $state('');
  let preferencesFeedbackKind = $state<'idle' | 'saved' | 'error'>('idle');
  let releaseStatus = $state<ReleaseStatus | null>(null);
  let releaseUpdate = $state<UpdateCheck | null>(null);
  let releaseBusy = $state<'status' | 'check' | 'apply' | 'rollback' | null>(null);
  let releaseConfirmation = $state<'apply' | 'rollback' | null>(null);
  let releaseFeedback = $state('');
  let releaseFeedbackKind = $state<'idle' | 'saved' | 'error'>('idle');
  let textarea = $state<HTMLTextAreaElement>();
  let pendingPasteCandidate = $state<{
    pastedFragment: string;
    expectedDraft: string;
    pasteContext: PasteContext;
  } | null>(null);
  let pendingPasteHint = $state<PasteHint | null>(null);
  let widgetResizeQueue: Promise<void> = Promise.resolve();
  let pendingWidgetResizes = 0;
  // This is intentionally session-local. If acknowledgement fails, a later
  // expansion in this Svelte session must not append the same intent twice; a
  // fresh session will reload the still-pending durable intent.
  // eslint-disable-next-line svelte/prefer-svelte-reactivity -- Delivery bookkeeping is never rendered.
  const appliedAppendIntentIds = new Set<string>();
  // eslint-disable-next-line svelte/prefer-svelte-reactivity -- Delivery bookkeeping is never rendered.
  const acknowledgedAppendIntentIds = new Set<string>();
  let appendIntentLoadQueue: Promise<void> = Promise.resolve();
  let audioStatus = $state<AudioRecordingStatus>({ state: 'idle', elapsedMs: 0 });
  let audioBusy = $state(false);
  let screenshotBusy = $state(false);
  let selectionBusy = $state(false);
  let draftSelectionSource = $state<{label: string; location?: string; unverified: boolean} | null>(null);
  let draftSelectionSourceUnknown = $state(false);
  let draftScreenshot = $state<OrdinaryDraft['screenshot']>(null);
  let screenshotState = $state<'idle' | 'error'>('idle');
  let toolbarSourcePrimed = false;
  let toolbarPointerPressed = false;
  let toolbarLeavePending = false;
  let toolbarSelectionClaimed = false;
  let leaveForgetTimer: number | undefined;
  let snapMenu = $state(false);
  let screenshotActions = $state<HTMLDivElement>();
  let screenshotTrigger: HTMLButtonElement | null = null;
  let annotationIntent = $state<PendingAnnotationIntent | null>(null);
  let annotationDraft = $state('');
  let annotationDraftPersisted = $state('');
  let annotationDraftState = $state<'dirty' | 'saving' | 'saved' | 'error'>('saved');
  let annotationDraftTimer: number | undefined;
  let annotationDraftQueue: Promise<void> = Promise.resolve();
  // Every lifecycle action advances this generation. A late polling response
  // from an earlier recording may describe valid historical state, but it must
  // never resurrect that state over a later stop, discard, or fresh start.
  let audioGeneration = 0;

  const MAX_CAPTURE_BYTES = 64 * 1024;
  const DRAFT_PROTECTION_ERROR = 'Couldn’t protect the draft. Keep this window open and retry.';
  const MAX_PASTE_CONTEXT_BYTES = 32 * 1024;
  const MAX_PASTE_URIS = 8;
  const MAX_PASTE_FILES = 8;
  const MAX_PASTE_URI_BYTES = 2_048;
  const MAX_PASTE_FILE_TEXT_BYTES = 255;
  const MAX_PASTE_FILE_SIZE = 268_435_456;
  const PASTE_FORMATS = new Set(['text/plain', 'text/html', 'text/uri-list', 'Files']);

  onMount(() => {
    let disposed = false;
    let stopListening: (() => void) | undefined;
    let stopFocusListening: (() => void) | undefined;
    let stopLifecycle: (() => void) | undefined;
    let stopTrayQuitBlockedListening: (() => void) | undefined;
    const initialResize = setWidgetExpanded(false, '', true);

    void (async () => {
      try {
        const restored = await protectedDraft.restore();
        if (disposed) return;
        draft = restored.text;
        pendingPasteHint = restored.pasteHint;
        rememberDraftSource(restored);
        draftReady = true;
        draftProtection = 'saved';
      } catch {
        draftProtection = 'error';
        feedbackKind = 'error';
        feedback = 'Couldn’t open the protected draft. Existing data is unchanged.';
      }
      try {
        const unlisten = await api.onLifecycleRequest((kind) => { void finishLifecycle(kind); });
        if (disposed) unlisten(); else stopLifecycle = unlisten;
      } catch { /* Native close stays blocked if its flush handler is unavailable. */ }
      // Finish the WebKit compact-size correction before accepting open
      // requests. Native state retains any request that arrived earlier.
      await initialResize;
      try {
        const stop = await api.onWindowFocusChanged((focused) => {
          nativeWindowFocused = focused;
          if (focused && typingFocusUntil > Date.now() && expanded && view === 'write') {
            typingFocusUntil = 0;
            void focusDraftInput(true);
          }
        });
        if (disposed) stop(); else stopFocusListening = stop;
      } catch { /* The direct DOM focus below remains available. */ }

      try {
        const unlisten = await api.onOpenQuickCapture(() => {
          if (!disposed) void consumeAndOpenQuickCapture();
        });
        if (disposed) {
          unlisten();
          return;
        }
        stopListening = unlisten;
      } catch {
        // Ordinary toolbar interaction remains available if this event is not.
      }

      try {
        const stopTrayQuitBlocked = await api.onTrayQuitBlocked(() => {
          feedbackKind = 'error';
          feedback = 'Finish or discard the voice note before quitting Capture.';
          void setWidgetExpanded(true, 'Finish or discard the voice note before quitting Capture.');
        });
        if (disposed) {
          stopTrayQuitBlocked();
          return;
        }
        stopTrayQuitBlockedListening = stopTrayQuitBlocked;
      } catch {
        // The desktop surface remains usable when an older host lacks this
        // Linux-only, redacted tray event.
      }
      await consumeAndOpenQuickCapture();

      try {
        const loadedReceipts = await api.listCaptureReceipts(5);
        // Initial receipt loading is only a convenience. It may finish after
        // a new explicit save, so merge rather than overwriting the durable
        // acknowledgement that the user has just seen.
        receipts = [
          ...receipts,
          ...loadedReceipts.filter((loaded) => !receipts.some((item) => item.captureId === loaded.captureId)),
        ].slice(0, 20);
      } catch {
        // A receipt list is a convenience. It must never make fresh capture fail.
      }

      await refreshDeliveryStatus();
      await refreshAudioStatus();
      await loadPreferences();
      await loadReleaseStatus();
      await refreshShortcutStatus();
    })();

    const statusPoll = window.setInterval(() => {
      if (!disposed) {
        void refreshDeliveryStatus();
        void refreshReceipts();
        void refreshShortcutStatus();
      }
    }, 5_000);
    const audioPoll = window.setInterval(() => {
      if (!disposed && audioStatus.state !== 'idle') void refreshAudioStatus();
    }, 750);

    return () => {
      disposed = true;
      window.clearInterval(statusPoll);
      window.clearInterval(audioPoll);
      if (annotationDraftTimer !== undefined) window.clearTimeout(annotationDraftTimer);
      if (draftTimer !== undefined) window.clearTimeout(draftTimer);
      void flushOrdinaryDraft();
      stopLifecycle?.();
      stopListening?.();
      stopFocusListening?.();
      stopTrayQuitBlockedListening?.();
    };
  });

  async function changeView(next: 'write' | 'recent' | 'settings') {
    if (audioDecisionPending() || lifecycleBusy || connectionBusy || recoveryBusy) return;
    if (!(await flushOrdinaryDraft()) || !(await flushAnnotationDraftBeforeCollapse())) return;
    if (snapMenu && !(await setSnapMenu(false, false))) return;
    view = next;
    typingFocusUntil = 0;
    if (next === 'recent') await refreshReceipts();
    if (next === 'settings') {
      await Promise.all([loadReleaseStatus(), refreshShortcutStatus(), (async () => { try { storageStatus = await api.getCaptureStorageStatus(); } catch { storageStatus = null; } })()]);
    }
    if (next === 'write') await focusDraftInput();
  }

  async function refreshShortcutStatus() {
    try { shortcutStatus = await api.getShortcutStatus(); } catch { shortcutStatus = null; }
  }

  async function refreshReceipts() {
    try {
      const [loaded, states] = await Promise.all([api.listCaptureReceipts(20), api.listCaptureDestinations(20)]);
      receipts = loaded;
      destinations = states;
    } catch { /* Retain the last confirmed receipts on a failed read. */ }
  }

  function destination(captureId: string) {
    return destinations.find((row) => row.captureId === captureId);
  }

  function destinationLabel(captureId: string) {
    switch (destination(captureId)?.state) {
      case 'queued': return 'Queued for Pandatask';
      case 'uploading': return 'Uploading to Pandatask';
      case 'accepted': return 'Accepted by Pandatask';
      case 'needs_attention': return 'Needs attention';
      default: return 'Protected on this device';
    }
  }

  function deliveryProblem(code: string | null | undefined) {
    const messages: Record<string, string> = {
      authentication_required: 'The application password needs renewing. Connect to the same account again.',
      credential_unavailable: 'Unlock the system vault or renew the application password.',
      actor_mismatch: 'The server identity changed. Delivery is paused for this destination.',
      upgrade_required: 'Update the Pandatask plugin to enable this capture protocol.',
      permanent_oversize: 'The original exceeds Pandatask’s upload limits. Keep it locally or export a backup.',
      unsupported_media: 'This original is not supported by Pandatask. It remains protected here.',
      annotation_conflict: 'The parent Note changed. This annotation remains protected here for review.',
      target_purged: 'The destination Note was permanently removed. This capture will not recreate it.',
      local_capture_unreadable: 'The local capture needs recovery from a verified backup.',
      redirect_refused: 'The server redirected a credentialed request. Check the canonical REST address.',
      manifest_conflict: 'The server has different content for this capture ID. The local original is kept.',
      request_rejected: 'Pandatask rejected this capture. The local original is kept.',
    };
    return code ? messages[code] ?? 'Delivery needs review. The local original is kept.' : '';
  }

  async function selectRecent(captureId: string) {
    selectedCaptureId = captureId;
    selectedCapture = null;
    assignReview = null;
    removeReview = null;
    recentBusy = true;
    recentFeedback = '';
    try {
      const loaded = await api.getCapture(captureId);
      if (selectedCaptureId === captureId) selectedCapture = loaded;
    } catch { recentFeedback = 'Could not read this protected capture. Keep it for recovery.'; }
    finally { recentBusy = false; }
  }

  function mediaUrl(captureId: string, assetId: string) {
    return `capture-media://localhost/${encodeURIComponent(captureId)}/${encodeURIComponent(assetId)}`;
  }

  function formatBytes(bytes: number) {
    return bytes < 1048576 ? `${Math.ceil(bytes / 1024)} KiB` : `${(bytes / 1048576).toFixed(1)} MiB`;
  }

  async function assignRecent(captureId: string) {
    const profile = deliveryStatus.activeProfile;
    if (!profile || recentBusy) return;
    recentBusy = true;
    try { await api.assignCaptureProfile(captureId, profile.profileId); assignReview = null; await refreshReceipts(); await refreshDeliveryStatus(); }
    catch { recentFeedback = 'Could not assign this capture. An existing destination is kept.'; }
    finally { recentBusy = false; }
  }

  function screenshotNeedsCopy(capture: DecryptedCapture) {
    return capture.attachmentCapture?.kind === 'screenshot' && capture.attachmentCapture.attachments.some((asset) => asset.role === 'screenshot' && asset.mediaType === 'image/png' && (asset.expectedSize > 5242880 || (asset.dimensions && (asset.dimensions.width > 8192 || asset.dimensions.height > 8192 || asset.dimensions.width * asset.dimensions.height > 32000000))));
  }

  async function createUploadCopy(captureId: string) {
    if (recentBusy) return;
    recentBusy = true;
    try {
      const copy = await api.createScreenshotUploadCopy(captureId);
      await refreshReceipts(); await refreshDeliveryStatus();
      await selectRecent(copy.captureId);
      recentFeedback = 'Smaller copy protected locally. Review its destination before sending. The original is kept.';
    } catch { recentFeedback = 'Could not create a smaller copy. The original is kept. Finish pending annotations first; unsupported PNG formats or groups too large for one backup part need separate review.'; }
    finally { recentBusy = false; }
  }

  async function removeRecent(captureId: string) {
    if (recentBusy) return;
    recentBusy = true;
    try {
      await api.removeAcceptedLocalCapture(captureId);
      removeReview = null; selectedCapture = null; selectedCaptureId = null;
      await refreshReceipts(); await refreshDeliveryStatus();
    } catch { recentFeedback = 'Could not remove the local copy. A related annotation or active upload may still need it.'; }
    finally { recentBusy = false; }
  }

  async function openNote(captureId: string) {
    recentBusy = true;
    try { await api.openCaptureNote(captureId); }
    catch { recentFeedback = 'Could not open the verified Note link. Check this account’s connection.'; }
    finally { recentBusy = false; }
  }

  async function connectPandatask() {
    if (connectionBusy || audioDecisionPending() || screenshotBusy) return;
    connectionBusy = true;
    const password = connectionPassword;
    connectionPassword = '';
    connectionFeedback = 'Verifying the server and account…';
    try {
      const profile = await api.connectPandatask(connectionRoot.trim(), connectionUsername.trim(), password);
      connectionFeedback = `Connected as ${profile.username} (user ${profile.actorUserId}). New captures use this destination.`;
      await refreshDeliveryStatus();
    } catch (error) {
      const code = typeof error === 'string' ? error : '';
      connectionFeedback = code === 'invalid_destination'
        ? 'Enter the canonical HTTPS address ending in /wp-json/pandatask/v1/.'
        : code === 'upgrade_required' ? 'The server needs the Capture-enabled Pandatask plugin. Local capture still works.'
        : 'Could not verify this connection. Check the address, username, application password and system vault.';
    } finally { connectionPassword = ''; connectionBusy = false; }
  }

  async function chooseCaptureProfile(profileId: string) {
    if (connectionBusy || audioDecisionPending() || screenshotBusy) return;
    connectionBusy = true;
    try { deliveryStatus = await api.selectCaptureProfile(profileId || null); connectionFeedback = 'Destination for new captures updated. Existing captures keep their own destinations.'; }
    catch { connectionFeedback = 'Could not change the destination. The previous choice is kept.'; }
    finally { connectionBusy = false; }
  }

  async function retryDelivery() {
    connectionBusy = true;
    try { deliveryStatus = await api.retryDelivery(); connectionFeedback = 'Retry requested for delivery that can safely resume.'; await refreshReceipts(); }
    catch { connectionFeedback = 'Could not retry delivery. Local captures are kept.'; }
    finally { connectionBusy = false; }
  }

  function scheduleOrdinaryDraft() {
    draftProtection = 'dirty';
    if (draftTimer !== undefined) window.clearTimeout(draftTimer);
    draftTimer = window.setTimeout(() => { void flushOrdinaryDraft(); }, 180);
  }

  async function flushOrdinaryDraft(): Promise<boolean> {
    if (draftTimer !== undefined) { window.clearTimeout(draftTimer); draftTimer = undefined; }
    if (!draftReady) return false;
    const snapshot = draft;
    const hint = pendingPasteHint;
    draftProtection = 'saving';
    try {
      await protectedDraft.protect(snapshot, hint);
      if (draft === snapshot) draftProtection = 'saved';
      if (feedback === DRAFT_PROTECTION_ERROR) { feedback = ''; feedbackKind = 'idle'; }
      return true;
    } catch {
      draftProtection = 'error';
      feedbackKind = 'error';
      feedback = DRAFT_PROTECTION_ERROR;
      return false;
    }
  }

  async function finishLifecycle(kind: 'hide' | 'quit') {
    if (audioDecisionPending() || lifecycleBusy || connectionBusy || recoveryBusy) return;
    lifecycleBusy = true;
    try {
      if (!(await flushOrdinaryDraft()) || !(await flushAnnotationDraftBeforeCollapse())) return;
      if (snapMenu && !(await setSnapMenu(false, false))) return;
      if (kind === 'quit') await api.completeExit();
      else await api.hideCaptureWindow();
    } catch {
      feedbackKind = 'error';
      feedback = 'Couldn’t close safely. Your draft remains here.';
    } finally { lifecycleBusy = false; }
  }

  async function loadPreferences() {
    try {
      preferences = await api.getCapturePreferences();
      preferencesFeedbackKind = 'idle';
      preferencesFeedback = '';
    } catch {
      preferencesFeedbackKind = 'error';
      preferencesFeedback = 'Couldn’t load Capture settings. Capture data is unchanged.';
    }
  }

  async function updatePreferences(update: CapturePreferencesUpdate) {
    if (preferencesBusy) return;
    preferencesBusy = true;
    preferencesFeedback = '';
    try {
      preferences = await api.updateCapturePreferences(update);
      preferencesFeedbackKind = 'saved';
      preferencesFeedback = 'Settings saved.';
    } catch {
      preferencesFeedbackKind = 'error';
      preferencesFeedback = 'Couldn’t save Capture settings. Nothing changed.';
    } finally {
      preferencesBusy = false;
    }
  }

  async function loadReleaseStatus() {
    releaseBusy = 'status';
    try {
      releaseStatus = await api.getReleaseStatus();
      releaseFeedbackKind = 'idle';
      releaseFeedback = '';
    } catch {
      releaseStatus = null;
      releaseFeedbackKind = 'error';
      releaseFeedback = 'Capture release state is unavailable. No update action was started.';
    } finally {
      releaseBusy = null;
    }
  }

  async function checkForReleaseUpdate() {
    if (releaseBusy) return;
    releaseBusy = 'check';
    releaseConfirmation = null;
    releaseFeedbackKind = 'idle';
    releaseFeedback = 'Checking the signed Capture release index…';
    try {
      releaseUpdate = await api.checkForReleaseUpdate();
      releaseFeedbackKind = 'saved';
      releaseFeedback = releaseUpdate.available
        ? `Version ${releaseUpdate.version} is ready to review.`
        : 'Capture is up to date.';
    } catch {
      releaseUpdate = null;
      releaseFeedbackKind = 'error';
      releaseFeedback = 'Couldn’t verify a signed update. Nothing was changed.';
    } finally {
      releaseBusy = null;
    }
  }

  function askToApplyReleaseUpdate() {
    if (!releaseUpdate?.available || releaseBusy || audioDecisionPending()) return;
    releaseConfirmation = releaseConfirmation === 'apply' ? null : 'apply';
    releaseFeedbackKind = 'idle';
    releaseFeedback = releaseConfirmation === 'apply'
      ? 'Capture will close, install the verified release, and restart.'
      : '';
  }

  async function applyReleaseUpdate() {
    if (releaseConfirmation !== 'apply' || !releaseUpdate?.available || releaseBusy || audioDecisionPending()) return;
    if (!(await flushOrdinaryDraft()) || !(await flushAnnotationDraftBeforeCollapse())) return;
    releaseBusy = 'apply';
    releaseFeedbackKind = 'idle';
    releaseFeedback = 'Applying the verified release — Capture will restart…';
    try {
      await api.applyReleaseUpdate();
    } catch {
      releaseBusy = null;
      releaseFeedbackKind = 'error';
      releaseFeedback = 'The update was not started. Your current Capture remains active.';
    }
  }

  function askToRollbackRelease() {
    if (!releaseStatus?.rollbackAvailable || releaseBusy || audioDecisionPending()) return;
    releaseConfirmation = releaseConfirmation === 'rollback' ? null : 'rollback';
    releaseFeedbackKind = 'idle';
    releaseFeedback = releaseConfirmation === 'rollback'
      ? 'Capture will close, restore the previous release, and restart.'
      : '';
  }

  async function rollbackRelease() {
    if (releaseConfirmation !== 'rollback' || !releaseStatus?.rollbackAvailable || releaseBusy || audioDecisionPending()) return;
    if (!(await flushOrdinaryDraft()) || !(await flushAnnotationDraftBeforeCollapse())) return;
    releaseBusy = 'rollback';
    releaseFeedbackKind = 'idle';
    releaseFeedback = 'Restoring the previous release — Capture will restart…';
    try {
      await api.rollbackRelease();
    } catch {
      releaseBusy = null;
      releaseFeedbackKind = 'error';
      releaseFeedback = 'Rollback was not started. Your current Capture remains active.';
    }
  }

  async function consumeAndOpenQuickCapture() {
    try {
      const request = await api.consumeQuickCaptureRequest();
      if (request?.kind === 'selection') {
        selectionReviewRequest = request.requestId;
      } else if (request?.kind === 'open') {
        await setWidgetExpanded(true, 'Couldn’t open quick capture.');
      }
    } catch {
      // The visible toolbar remains a complete fallback entry point.
    }
  }

  // Keep a shortcut arriving during Save/resize until the current transition
  // finishes. Its native snapshot stays immutable; never read the editor again.
  $effect(() => {
    const requestId = selectionReviewRequest;
    if (requestId && draftReady && !saving && !selectionBusy && !resizingWidget && !screenshotBusy && !lifecycleBusy) {
      selectionReviewRequest = null;
      void openNoteForReview(requestId);
    }
  });

  function rememberDraftSource(record: OrdinaryDraft) {
    draftScreenshot = record.screenshot ?? null;
    const source = record.selectionSource?.source;
    const label = source ? [...new Set([source.application, source.window, source.title].filter(Boolean))].join(' · ') : '';
    draftSelectionSource = source ? { label: label || 'application selection', location: source.url ?? source.fileLocator, unverified: source.confidence === 'low' } : null;
  }

  function clearLeaveForgetTimer() {
    if (leaveForgetTimer !== undefined) {
      window.clearTimeout(leaveForgetTimer);
      leaveForgetTimer = undefined;
    }
  }

  function forgetToolbarSource() {
    toolbarSourcePrimed = false;
    void api.forgetSelectionSource().catch(() => undefined);
  }

  function primeToolbarSource() {
    toolbarSourcePrimed = true;
    void api.primeSelectionSource().catch(() => undefined);
  }

  function startToolbarPointerPress(event: PointerEvent) {
    if (event.button === 0) toolbarPointerPressed = true;
    startWidgetDrag(event);
  }

  function leaveToolbar(event: PointerEvent) {
    if (toolbarPointerPressed || selectionBusy || event.buttons !== 0) {
      toolbarLeavePending = true;
      return;
    }
    clearLeaveForgetTimer();
    toolbarLeavePending = false;
    forgetToolbarSource();
  }

  function releaseToolbarPointer() {
    if (!toolbarPointerPressed && !toolbarLeavePending) return;
    toolbarPointerPressed = false;
    if (!toolbarLeavePending && !toolbarSourcePrimed) return;
    clearLeaveForgetTimer();
    // A click raised by this release takes the remembered reference first;
    // this fallback forgets a press that ended without a selection click.
    leaveForgetTimer = window.setTimeout(() => {
      leaveForgetTimer = undefined;
      if (toolbarSelectionClaimed || selectionBusy) return;
      if (!toolbarLeavePending && !toolbarSourcePrimed) return;
      toolbarLeavePending = false;
      forgetToolbarSource();
    }, 0);
  }

  async function openNoteForReview(requestId?: string) {
    if (selectionBusy || saving || resizingWidget || screenshotBusy || lifecycleBusy || !draftReady) return;
    if (!requestId) {
      toolbarSelectionClaimed = true;
      toolbarPointerPressed = false;
      toolbarLeavePending = false;
      clearLeaveForgetTimer();
    }
    selectionBusy = true;
    let selectionCommandStarted = false;
    try {
      if (!(await flushOrdinaryDraft()) || !(await flushAnnotationDraftBeforeCollapse())) return;
      if (snapMenu && !(await setSnapMenu(false, false))) return;
      const result = await protectedDraft.importSelection((id, revision) => {
        selectionCommandStarted = true;
        return requestId
          ? api.captureSelectionForNote(id, revision, requestId)
          : api.captureSelectionForNote(id, revision);
      });
      if (result.status === 'imported') {
        const alreadyPresent = result.draft.text === draft;
        draft = result.draft.text;
        pendingPasteCandidate = null;
        pendingPasteHint = result.draft.pasteHint;
        draftProtection = 'saved';
        rememberDraftSource(result.draft);
        draftSelectionSourceUnknown = result.sourceUnknown;
        feedbackKind = 'idle';
        feedback = alreadyPresent ? 'This selection is already in your draft. Review it, then save.' : result.primary
          ? 'Linux primary selection added. Review it before saving; its source cannot be verified.'
          : 'Selected text added to your draft. Review it, then save.';
      } else if (result.status !== 'empty') {
        feedbackKind = 'idle';
        feedback = {
          empty: '',
          unavailable: 'Selection isn’t available here. Copy and paste into the editor.',
          oversize: 'Selection is too large. Select a smaller passage or paste it into the editor.',
          secure: 'Capture won’t read protected password text. Your draft is kept.',
          changed: 'Selection changed or couldn’t be verified. Select it again or paste into the editor.',
        }[result.status];
      }
    } catch {
      // Reconcile a possible native commit without overwriting an existing draft.
      try { const restored = await protectedDraft.reload(); draft = restored.text; pendingPasteHint = restored.pasteHint; rememberDraftSource(restored); } catch { /* Keep the visible draft on read failure. */ }
      feedbackKind = 'error';
      feedback = 'Couldn’t add selected text safely. Your draft is kept; retry or paste into the editor.';
    } finally {
      selectionBusy = false;
      if (toolbarLeavePending) {
        toolbarLeavePending = false;
        if (!selectionCommandStarted) forgetToolbarSource();
      }
      await setWidgetExpanded(true, 'Couldn’t open the note; your draft is kept.');
    }
  }

  function validateDraft() {
    if (!draft.trim() && !draftScreenshot) {
      feedbackKind = 'error';
      feedback = 'Add a thought first.';
      return false;
    }
    return true;
  }

  async function requestWindowHide() {
    if (audioBusy || screenshotBusy || audioStatus.state !== 'idle') return;
    // Do not let a close race the debounced encrypted write-draft save. The
    // screenshot intent is already durable; this protects the newest typed
    // annotation as well before the widget goes away.
    if (!(await flushOrdinaryDraft()) || !(await flushAnnotationDraftBeforeCollapse())) return;
    // Hiding is convenience-only, so a compositor/window-manager failure must
    // not rewrite a successful receipt as a failed save or resurrect a draft.
    if (snapMenu && !(await setSnapMenu(false, false))) return;
    await api.hideCaptureWindow().catch(() => undefined);
  }

  function startWidgetDrag(event: PointerEvent) {
    if (event.button !== 0) return;
    if (event.target instanceof Element && event.target.closest('button, input, textarea, summary')) return;
    void api.startWidgetDrag().catch(() => undefined);
  }

  function startWidgetResize(event: PointerEvent) {
    if ((event.button !== undefined && event.button !== 0) || resizingWidget) return;
    void api.startWidgetResize().catch(() => {
      feedbackKind = 'error';
      feedback = 'Couldn’t start resizing; draft kept.';
    });
  }

  async function focusDraftInput(requireNativeFocus = false) {
    await tick();
    if (!expanded || view !== 'write' || (requireNativeFocus && !nativeWindowFocused)) return;
    textarea?.focus();
    textarea?.setSelectionRange(draft.length, draft.length);
  }

  async function openSettingsFromToolbar() {
    if (saving || resizingWidget || screenshotBusy || selectionBusy || audioDecisionPending() || lifecycleBusy || !draftReady) return;
    if (!(await flushOrdinaryDraft()) || !(await flushAnnotationDraftBeforeCollapse())) return;
    if (await setWidgetExpanded(true, 'Couldn’t open Settings; your draft is kept.', false, 'settings')) {
      await changeView('settings');
    }
  }

  function setWidgetExpanded(
    nextExpanded: boolean,
    failureFeedback = 'Couldn’t resize; draft kept.',
    initializing = false,
    targetView: 'write' | 'settings' = 'write',
  ): Promise<boolean> {
    pendingWidgetResizes += 1;
    resizingWidget = true;

    const operation = widgetResizeQueue.then(async () => {
      const previousExpanded = expanded;
      const previousSnapMenu = snapMenu;
      try {
        if (!initializing && !nextExpanded && (!(await flushOrdinaryDraft()) || !(await flushAnnotationDraftBeforeCollapse()))) return false;
        if (nextExpanded) {
          expanded = true;
          snapMenu = false;
          view = targetView;
        }
        typingFocusUntil = nextExpanded && targetView === 'write' ? Date.now() + 2_000 : 0;
        // Keep the expanded layout until native code has measured its size.
        // Hiding it first can make GTK report the minimum as the remembered size.
        await api.setWidgetExpanded(nextExpanded);
        expanded = nextExpanded;
        snapMenu = false;
        if (nextExpanded) {
          await loadPendingAppendIntents();
          await loadPendingAnnotationIntents();
          void refreshDeliveryStatus();
          view = targetView;
        }
        return true;
      } catch {
        expanded = previousExpanded;
        snapMenu = previousSnapMenu;
        if (failureFeedback) {
          feedbackKind = 'error';
          feedback = failureFeedback;
        }
        return false;
      } finally {
        pendingWidgetResizes -= 1;
        resizingWidget = pendingWidgetResizes > 0;
        await tick();
        if (nextExpanded && expanded && view === 'write') await focusDraftInput();
        else if (nextExpanded && expanded && view === 'settings') settingsTab?.focus();
      }
    });
    widgetResizeQueue = operation.then(() => undefined);
    return operation;
  }

  function appendToDraft(selectionText: string) {
    pendingPasteCandidate = null;
    pendingPasteHint = null;
    draft = draft.length === 0 ? selectionText : `${draft}\n${selectionText}`;
    scheduleOrdinaryDraft();
  }

  function setActiveAnnotationIntent(intent: PendingAnnotationIntent | null) {
    if (annotationDraftTimer !== undefined) {
      window.clearTimeout(annotationDraftTimer);
      annotationDraftTimer = undefined;
    }
    annotationIntent = intent;
    annotationDraft = intent?.mode === 'write' ? intent.draft ?? '' : '';
    annotationDraftPersisted = annotationDraft;
    annotationDraftState = 'saved';
  }

  async function loadPendingAnnotationIntents() {
    try {
      const intents = await api.listPendingAnnotationIntents();
      if (!annotationIntent && intents.length > 0) setActiveAnnotationIntent(intents[0]);
    } catch {
      // The screenshot and intent stay protected locally; ordinary typing
      // remains a complete fallback until this small resume query succeeds.
    }
  }

  function scheduleAnnotationDraftPersist() {
    if (!annotationIntent || annotationIntent.mode !== 'write') return;
    if (annotationDraftTimer !== undefined) window.clearTimeout(annotationDraftTimer);
    const parentCaptureId = annotationIntent.parentCaptureId;
    const draftToPersist = annotationDraft;
    annotationDraftState = 'dirty';
    annotationDraftTimer = window.setTimeout(() => {
      annotationDraftTimer = undefined;
      void enqueueAnnotationDraftPersist(parentCaptureId, draftToPersist).catch(() => undefined);
    }, 350);
  }

  function enqueueAnnotationDraftPersist(parentCaptureId: string, draftToPersist: string): Promise<void> {
    const operation = annotationDraftQueue.then(async () => {
      annotationDraftState = 'saving';
      try {
        await api.updateAnnotationDraft(parentCaptureId, draftToPersist);
      } catch (error) {
        if (annotationIntent?.mode === 'write' && annotationIntent.parentCaptureId === parentCaptureId) {
          annotationDraftState = 'error';
        }
        throw error;
      }
      if (annotationIntent?.mode === 'write' && annotationIntent.parentCaptureId === parentCaptureId) {
        annotationDraftPersisted = draftToPersist;
        annotationDraftState = annotationDraft === draftToPersist ? 'saved' : 'dirty';
      }
    });
    // A failed asynchronous autosave must not poison later explicit flushes.
    annotationDraftQueue = operation.catch(() => undefined);
    return operation;
  }

  async function persistAnnotationDraftNow() {
    if (!annotationIntent || annotationIntent.mode !== 'write') return;
    if (annotationDraftTimer !== undefined) {
      window.clearTimeout(annotationDraftTimer);
      annotationDraftTimer = undefined;
    }
    const parentCaptureId = annotationIntent.parentCaptureId;
    const draftToPersist = annotationDraft;
    await enqueueAnnotationDraftPersist(parentCaptureId, draftToPersist);
  }

  async function flushAnnotationDraftBeforeCollapse() {
    if (!annotationIntent || annotationIntent.mode !== 'write') return true;
    if (annotationDraftState === 'saved' && annotationDraft === annotationDraftPersisted) return true;
    try {
      await persistAnnotationDraftNow();
      return true;
    } catch {
      feedbackKind = 'error';
      feedback = 'Couldn’t protect the newest annotation draft; it remains open.';
      return false;
    }
  }

  function annotationDraftStatus() {
    switch (annotationDraftState) {
      case 'dirty':
        return 'Draft has unsaved changes.';
      case 'saving':
        return 'Protecting draft…';
      case 'error':
        return 'Draft couldn’t be protected; keep this panel open.';
      case 'saved':
        return 'Draft protected locally until you finish.';
    }
  }

  function loadPendingAppendIntents(): Promise<void> {
    if (!draftReady) return Promise.resolve();
    const operation = appendIntentLoadQueue.then(async () => {
      let intents: PendingAppendIntent[];
      try {
        intents = await api.listPendingAppendIntents();
      } catch {
        // The widget remains a complete typed-capture fallback when the host or
        // spool is unavailable. The durable intent stays pending for later.
        return;
      }

      for (const intent of intents) {
        if (appliedAppendIntentIds.has(intent.captureId)) {
          if (acknowledgedAppendIntentIds.has(intent.captureId)) continue;
          try {
            if (!(await flushOrdinaryDraft())) return;
            await api.acknowledgeAppendIntent(intent.captureId);
            acknowledgedAppendIntentIds.add(intent.captureId);
            void refreshDeliveryStatus();
          } catch {
            // Keep retrying the durable acknowledgement without appending a
            // second live-session copy.
          }
          continue;
        }
        appliedAppendIntentIds.add(intent.captureId);
        appendToDraft(intent.text);
        // Let the live composer observe the appended text before declaring the
        // durable intent consumed. A failed acknowledgement intentionally leaves
        // it pending for the next Svelte session.
        await tick();
        try {
          if (!(await flushOrdinaryDraft())) return;
          await api.acknowledgeAppendIntent(intent.captureId);
          acknowledgedAppendIntentIds.add(intent.captureId);
          void refreshDeliveryStatus();
        } catch {
          // See above: never remove it from durable storage just because the UI
          // already has a live-session copy.
        }
      }
    });
    appendIntentLoadQueue = operation.catch(() => undefined);
    return operation;
  }

  async function save() {
    if (saving || screenshotBusy || !validateDraft()) return;

    const submittedDraft = draft;
    // A hint only crosses the native boundary while the exact textarea value
    // produced by that one paste remains untouched. It is deliberately an
    // optional observation, never a prerequisite for a durable text save.
    const submittedPasteHint = pendingPasteHint?.postPasteDraft === submittedDraft
      ? pendingPasteHint
      : undefined;
    saving = true;
    feedbackKind = 'pending';
    feedback = 'Saving locally…';

    try {
      if (draftTimer !== undefined) window.clearTimeout(draftTimer);
      const receipt = await protectedDraft.commit(submittedDraft, submittedPasteHint ?? null);
      draftProtection = 'saved';
      draftScreenshot = null;
      draftSelectionSource = null;
      draftSelectionSourceUnknown = false;
      void refreshDeliveryStatus();
      receipts = [receipt, ...receipts.filter((item) => item.captureId !== receipt.captureId)].slice(0, 20);
      feedbackKind = 'saved';
      if (draft === submittedDraft) {
        draft = '';
        pendingPasteHint = null;
        feedback = 'Saved';
        const collapsed = await setWidgetExpanded(false, '');
        if (!collapsed) {
          feedbackKind = 'saved';
          feedback = 'Saved locally; couldn’t return to toolbar.';
        }
      } else {
        await flushOrdinaryDraft();
        feedback = 'Saved — newer draft kept.';
      }
    } catch {
      feedbackKind = 'error';
      feedback = 'Couldn’t save; draft kept.';
    } finally {
      saving = false;
    }
  }

  async function refreshAudioStatus() {
    // A lifecycle action owns the visible recording transition. Polling while
    // start/stop/discard is in flight can only return an intermediate native
    // state, so leave that transition to the command and its explicit error
    // recovery instead.
    if (audioBusy) return;
    const generation = audioGeneration;
    try {
      const status = await api.getAudioRecordingStatus();
      if (status && !audioBusy && generation === audioGeneration) audioStatus = status;
    } catch {
      // A microphone problem is only surfaced after an explicit user action;
      // ordinary typed capture remains independent and available.
    }
  }

  function audioLabel() {
    const annotation = annotationIntent?.mode === 'speak';
    if (audioStatus.state === 'recording') return annotation ? 'Stop and save voice annotation' : 'Stop and save voice note';
    if (audioStatus.state === 'stopped_with_warning') return annotation ? 'Save stopped voice annotation' : 'Save stopped voice note';
    if (audioStatus.state === 'finalizing') return annotation ? 'Retry saving voice annotation' : 'Retry saving voice note';
    return annotation ? 'Start voice annotation' : 'Start voice note';
  }

  function audioDecisionPending() {
    return audioBusy || screenshotBusy || audioStatus.state !== 'idle';
  }

  function hideLabel() {
    if (screenshotBusy) return 'Wait for the screenshot picker before hiding Capture';
    if (audioBusy || audioStatus.state !== 'idle') return 'Stop or discard the voice note before hiding Capture';
    return 'Hide Capture widget';
  }

  function audioElapsed() {
    const seconds = Math.floor(audioStatus.elapsedMs / 1_000);
    return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
  }

  async function toggleAudio() {
    if (audioBusy || screenshotBusy) return;
    const finishingExistingRecording = audioStatus.state !== 'idle';
    const annotationParentCaptureId = annotationIntent?.mode === 'speak'
      ? annotationIntent.parentCaptureId
      : undefined;
    audioBusy = true;
    const generation = ++audioGeneration;
    try {
      if (snapMenu && !(await setSnapMenu(false, false))) return;
      if (audioStatus.state === 'idle') {
        const status = await api.startAudioCapture();
        if (generation !== audioGeneration) return;
        audioStatus = status;
        feedbackKind = 'pending';
        feedback = annotationParentCaptureId ? 'Recording voice annotation…' : 'Recording voice note…';
      } else {
        const receipt = annotationParentCaptureId
          ? await api.stopAudioCaptureForAnnotation(annotationParentCaptureId)
          : await api.stopAudioCapture();
        if (generation !== audioGeneration) return;
        audioStatus = { state: 'idle', elapsedMs: 0 };
        feedbackKind = 'saved';
        feedback = receipt.state === 'repair_pending'
          ? 'Voice note is durably accepted. Capture will repair its local attachment journal before delivery.'
          : receipt.warning
          ? `${receipt.warning} Saved locally.`
          : annotationParentCaptureId
          ? 'Voice annotation saved locally.'
          : 'Voice note saved locally.';
        if (annotationParentCaptureId) setActiveAnnotationIntent(null);
        void refreshDeliveryStatus();
      }
    } catch {
      if (generation !== audioGeneration) return;
      feedbackKind = 'error';
      feedback = audioStatus.state === 'idle'
        ? 'Couldn’t start the microphone. No audio was saved.'
        : audioStatus.state === 'finalizing'
          ? 'Voice note is finalized locally. Retry saving it or discard it.'
          : 'Couldn’t finish the voice note safely. Stop or discard it before trying again.';
      const status = await api.getAudioRecordingStatus().catch(() => undefined);
      if (generation === audioGeneration && status) audioStatus = status;
    } finally {
      // A poll that happened to start during a delayed stop must not be able
      // to resurrect its pre-stop state after the command has completed.
      // Starting already advances the epoch before native work begins; stop
      // and discard advance it again at their completed durable boundary.
      if (finishingExistingRecording) audioGeneration += 1;
      audioBusy = false;
      if (finishingExistingRecording) void refreshAudioStatus();
    }
  }

  async function changeDraftScreenshot(remove = false) {
    if (screenshotBusy || saving || selectionBusy || !draftReady || audioStatus.state !== 'idle') return;
    if (!(await flushOrdinaryDraft()) || !(await flushAnnotationDraftBeforeCollapse())) return;
    screenshotBusy = true;
    feedbackKind = 'pending';
    feedback = remove ? 'Removing screenshot…' : 'Choose a screenshot to attach…';
    try {
      const result = await protectedDraft.mutate(async (id, revision) => {
        if (remove) return api.removeDraftScreenshot(id, revision);
        const attached = await api.attachScreenshotToDraft(id, revision);
        return attached.status === 'attached' ? attached.draft : null;
      });
      if (result) {
        draft = result.text;
        pendingPasteHint = result.pasteHint;
        rememberDraftSource(result);
        draftProtection = 'saved';
        feedbackKind = 'idle';
        feedback = remove ? 'Screenshot removed. Your text is kept.' : 'Screenshot attached to this draft. Save note when ready.';
      } else {
        feedbackKind = 'idle';
        feedback = 'Screenshot cancelled. Your draft is kept.';
      }
    } catch {
      try {
        const restored = await protectedDraft.reload();
        draft = restored.text; pendingPasteHint = restored.pasteHint; rememberDraftSource(restored);
      } catch { /* Keep the visible composing state if protection cannot be read. */ }
      feedbackKind = 'error';
      feedback = 'Couldn’t finish changing the screenshot. The protected draft is kept; review it and retry.';
    } finally {
      screenshotBusy = false;
      await focusDraftInput(true);
    }
  }

  async function takeScreenshot(annotationMode?: AnnotationIntentMode) {
    if (screenshotBusy || audioStatus.state !== 'idle') return;
    screenshotBusy = true;
    screenshotState = 'idle';
    feedbackKind = 'pending';
    feedback = 'Choose what to capture…';
    try {
      // Protect both editors before the native window is hidden for selection.
      if (!(await flushOrdinaryDraft()) || !(await flushAnnotationDraftBeforeCollapse())) return;
      if (!(await setSnapMenu(false, false))) return;
      const result = annotationMode
        ? await api.takeScreenshotWithAnnotation(annotationMode)
        : await api.takeScreenshot();
      if (result.status === 'cancelled') {
        feedbackKind = 'idle';
        feedback = 'Screenshot cancelled.';
        return;
      }
      // The receipt and status copy acknowledge success. Return the toolbar
      // action to neutral so it does not resemble an active sync operation.
      screenshotState = 'idle';
      feedbackKind = 'saved';
      if (result.annotationIntent) setActiveAnnotationIntent({
        parentCaptureId: result.annotationIntent.parentCaptureId,
        intentId: result.annotationIntent.intentId,
        mode: result.annotationIntent.mode,
      });
      feedback = result.state === 'repair_pending'
        ? `Screenshot ${result.width}×${result.height} durably accepted; protected storage will finish repairing it.`
        : annotationMode === 'write'
        ? `Screenshot ${result.width}×${result.height} saved. Add your note when ready.`
        : annotationMode === 'speak'
        ? `Screenshot ${result.width}×${result.height} saved. Record your annotation when ready.`
        : `Screenshot ${result.width}×${result.height} saved locally.`;
      void refreshDeliveryStatus();
      // Plain Snap preserves the old tiny-widget cadence: the one capture is
      // acknowledged, then the action sheet closes back to the toolbar.
      // Paired captures remain expanded so their already-durable intent can
      // be completed or explicitly discarded.
      if (result.annotationIntent) {
        await setWidgetExpanded(true, 'Screenshot saved; reopen the editor to finish its annotation.');
        await tick();
        document.querySelector<HTMLTextAreaElement>('#annotation-text')?.focus();
      } else {
        const collapsed = await setWidgetExpanded(false, 'Screenshot saved locally; couldn’t return to toolbar.');
        if (!collapsed) {
          feedbackKind = 'saved';
          feedback = 'Screenshot saved locally; couldn’t return to toolbar.';
        }
      }
      try {
        receipts = await api.listCaptureReceipts(5);
      } catch {
        // The durable screenshot receipt already succeeded; this list is only
        // a convenience and must not rewrite that truth.
      }
    } catch {
      screenshotState = 'error';
      feedbackKind = 'error';
      feedback = 'Couldn’t save that screenshot safely. No screenshot was accepted.';
    } finally {
      screenshotBusy = false;
    }
  }

  async function saveAnnotation() {
    if (!annotationIntent || annotationIntent.mode !== 'write' || saving) return;
    if (!annotationDraft.trim()) {
      feedbackKind = 'error';
      feedback = 'Add a note for this screenshot first.';
      return;
    }
    const submittedIntent = annotationIntent;
    const submittedText = annotationDraft;
    saving = true;
    feedbackKind = 'pending';
    feedback = 'Saving screenshot annotation locally…';
    try {
      await persistAnnotationDraftNow();
      const receipt = await api.saveAnnotationText(submittedIntent.parentCaptureId, submittedText);
      receipts = [receipt, ...receipts.filter((item) => item.captureId !== receipt.captureId)].slice(0, 20);
      if (annotationIntent?.intentId === submittedIntent.intentId && annotationDraft === submittedText) {
        setActiveAnnotationIntent(null);
      }
      feedbackKind = 'saved';
      feedback = 'Screenshot annotation saved locally.';
      void refreshDeliveryStatus();
    } catch {
      feedbackKind = 'error';
      feedback = 'Couldn’t save the annotation; the screenshot and draft are kept.';
    } finally {
      saving = false;
    }
  }

  async function discardAnnotationIntent() {
    if (!annotationIntent || saving || audioStatus.state !== 'idle') return;
    try {
      await api.discardAnnotationIntent(annotationIntent.parentCaptureId);
      setActiveAnnotationIntent(null);
      feedbackKind = 'idle';
      feedback = 'Screenshot kept; its pending annotation was discarded.';
    } catch {
      feedbackKind = 'error';
      feedback = 'Couldn’t discard the pending annotation. The screenshot remains safe.';
    }
  }

  function setSnapMenu(open: boolean, restoreFocus = true): Promise<boolean> {
    pendingWidgetResizes += 1;
    resizingWidget = true;
    const operation = widgetResizeQueue.then(async () => {
      const previous = snapMenu;
      if (previous === open) return true;
      try {
        // A compact palette gets only the extra height it needs, never the
        // full editor or its remembered size. Expanded palettes are overlays.
        if (!expanded) await api.setWidgetExpanded(false, open);
        snapMenu = open;
        await tick();
        if (open) screenshotActions?.querySelector<HTMLButtonElement>('button')?.focus();
        return true;
      } catch {
        feedbackKind = 'error';
        feedback = 'Couldn’t resize screenshot actions. Try again.';
        return false;
      }
    }).finally(async () => {
      pendingWidgetResizes -= 1;
      resizingWidget = pendingWidgetResizes > 0;
      await tick();
      if (!snapMenu && restoreFocus) screenshotTrigger?.focus();
    });
    widgetResizeQueue = operation.then(() => undefined);
    return operation;
  }

  function openSnapMenu(event: MouseEvent) {
    if (screenshotBusy || audioBusy || resizingWidget || audioStatus.state !== 'idle') return;
    screenshotTrigger = event.currentTarget as HTMLButtonElement;
    void setSnapMenu(!snapMenu);
  }

  function handleSnapMenuKeydown(event: KeyboardEvent) {
    if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
    const buttons = Array.from(screenshotActions?.querySelectorAll<HTMLButtonElement>('button') ?? []);
    const index = buttons.indexOf(document.activeElement as HTMLButtonElement);
    const next = event.key === 'Home' ? 0 : event.key === 'End' ? buttons.length - 1
      : (index + (event.key === 'ArrowRight' ? 1 : -1) + buttons.length) % buttons.length;
    event.preventDefault();
    buttons[next]?.focus();
  }

  function handleWindowKeydown(event: KeyboardEvent) {
    if (event.key === 'Escape' && snapMenu) {
      event.preventDefault();
      event.stopPropagation();
      void setSnapMenu(false);
    }
  }

  function dismissSnapMenu(event: PointerEvent | FocusEvent) {
    const target = event instanceof FocusEvent ? event.relatedTarget : event.target;
    // These controls close the palette as part of their own queued action.
    // Resizing on pointerdown/focusout would disable Open/Collapse before the
    // following click, forcing an unnecessary second click on a slow host.
    if (target instanceof Element && target.closest('.toolbar-actions, .window-bar, .capture-views')) return;
    if (snapMenu && target instanceof Node && !screenshotActions?.contains(target)
      && !screenshotTrigger?.contains(target)) void setSnapMenu(false, false);
  }

  async function cancelAudio() {
    if (audioBusy || audioStatus.state === 'idle') return;
    audioBusy = true;
    const generation = ++audioGeneration;
    try {
      await api.cancelAudioCapture();
      if (generation !== audioGeneration) return;
      audioStatus = { state: 'idle', elapsedMs: 0 };
      feedbackKind = 'idle';
      feedback = 'Voice note discarded.';
    } catch {
      if (generation !== audioGeneration) return;
      feedbackKind = 'error';
      feedback = 'Couldn’t discard the voice note safely.';
    } finally {
      // See `toggleAudio`: invalidate any status request that began before or
      // while the explicit discard was pending before exposing idle state.
      audioGeneration += 1;
      audioBusy = false;
      void refreshAudioStatus();
    }
  }

  function handleKeydown(event: KeyboardEvent) {
    if (event.isComposing || event.keyCode === 229) return;
    if (snapMenu && event.key === 'Escape') return;
    if (event.key === 'Enter' && !event.shiftKey) {
      event.preventDefault();
      void save();
    }
    if (event.key === 'Escape' && draft.length === 0) {
      event.preventDefault();
      void setWidgetExpanded(false);
    }
  }

  function handlePaste(event: ClipboardEvent) {
    pendingPasteCandidate = null;
    pendingPasteHint = null;
    const data = event.clipboardData;
    const target = event.currentTarget;
    if (!data || !(target instanceof HTMLTextAreaElement)) return;

    // `text/plain` is the only text that will be inserted into this editor.
    // Browser-native paste remains completely untouched; this merely snapshots
    // bounded format evidence while the browser has it synchronously exposed.
    const pastedFragment = normalizeTextareaText(data.getData('text/plain'));
    if (!pastedFragment || utf8Bytes(pastedFragment) > MAX_CAPTURE_BYTES) return;
    const start = target.selectionStart;
    const end = target.selectionEnd;
    if (start === null || end === null || start > end) return;
    const expectedDraft = `${target.value.slice(0, start)}${pastedFragment}${target.value.slice(end)}`;
    if (utf8Bytes(expectedDraft) > MAX_CAPTURE_BYTES) return;
    const pasteContext = readPasteContext(data);
    const hint: PasteHint = { pastedFragment, postPasteDraft: expectedDraft, pasteContext };
    // An oversized optional context is simply unavailable. It never changes
    // what the browser pastes or whether the user can save the draft.
    if (utf8Bytes(JSON.stringify(hint)) > MAX_PASTE_CONTEXT_BYTES) return;
    pendingPasteCandidate = { pastedFragment, expectedDraft, pasteContext };
  }

  function handleCompositionStart() {
    pendingPasteCandidate = null;
    pendingPasteHint = null;
  }

  function handleInput(event: Event) {
    const value = event.currentTarget instanceof HTMLTextAreaElement
      ? event.currentTarget.value
      : draft;
    if (!value) {
      draftSelectionSource = null;
      draftSelectionSourceUnknown = false;
    }
    const candidate = pendingPasteCandidate;
    pendingPasteCandidate = null;
    if (candidate && value === candidate.expectedDraft) {
      pendingPasteHint = {
        pastedFragment: candidate.pastedFragment,
        postPasteDraft: candidate.expectedDraft,
        pasteContext: candidate.pasteContext,
      };
    } else {
      // Typing, an IME commit, a second paste, or a browser-specific paste
      // transformation all invalidate the previous observation.
      pendingPasteHint = null;
    }
    if (feedbackKind === 'error') {
      feedbackKind = 'idle';
      feedback = '';
    }
    scheduleOrdinaryDraft();
  }

  function pasteHintSummary() {
    const context = pendingPasteHint?.pasteContext;
    if (!context) return '';
    const pieces: string[] = [];
    if (context.clipboardReportedUris?.length) pieces.push(`${context.clipboardReportedUris.length} reported link${context.clipboardReportedUris.length === 1 ? '' : 's'}`);
    if (context.htmlContentLinks?.length) pieces.push(`${context.htmlContentLinks.length} content link${context.htmlContentLinks.length === 1 ? '' : 's'}`);
    if (context.files?.length) pieces.push(`${context.files.length} file metadata item${context.files.length === 1 ? '' : 's'}`);
    return pieces.join(' / ');
  }

  function utf8Bytes(value: string) {
    return new TextEncoder().encode(value).byteLength;
  }

  function normalizeTextareaText(value: string) {
    return value.replace(/\r\n?/g, '\n');
  }

  function readPasteContext(data: DataTransfer): PasteContext {
    const offeredFormats = [...data.types].filter((format): format is PasteContext['offeredFormats'][number] => PASTE_FORMATS.has(format));
    const context: PasteContext = { offeredFormats };
    const reported = readUriList(data.getData('text/uri-list'));
    if (reported.length) context.clipboardReportedUris = reported;
    const htmlLinks = readHtmlLinks(data.getData('text/html'));
    if (htmlLinks.length) context.htmlContentLinks = htmlLinks;
    const files = readPasteFiles(data.files);
    if (files.length) context.files = files;
    return context;
  }

  function readUriList(value: string) {
    if (utf8Bytes(value) > MAX_CAPTURE_BYTES) return [];
    return uniqueRemoteUris(value.split(/\r?\n/).filter((line) => line && !line.startsWith('#')));
  }

  function readHtmlLinks(value: string) {
    if (utf8Bytes(value) > MAX_CAPTURE_BYTES || !value) return [];
    try {
      const document = new DOMParser().parseFromString(value, 'text/html');
      return uniqueRemoteUris(Array.from(document.querySelectorAll('a[href]'), (link) => link.getAttribute('href') ?? ''));
    } catch {
      return [];
    }
  }

  function uniqueRemoteUris(values: Iterable<string>) {
    const result: string[] = [];
    // eslint-disable-next-line svelte/prefer-svelte-reactivity -- Local deduplication within one synchronous validation.
    const seen = new Set<string>();
    for (const value of values) {
      if (result.length >= MAX_PASTE_URIS || utf8Bytes(value) > MAX_PASTE_URI_BYTES) continue;
      try {
        const url = new URL(value);
        if (!['http:', 'https:'].includes(url.protocol) || !url.host || url.username || url.password) continue;
        const normalized = url.toString();
        if (!seen.has(normalized)) {
          seen.add(normalized);
          result.push(normalized);
        }
      } catch {
        // An untrusted optional candidate is not evidence.
      }
    }
    return result;
  }

  function hasControlCharacters(value: string) {
    return Array.from(value).some((character) => character.charCodeAt(0) <= 31 || character.charCodeAt(0) === 127);
  }

  function readPasteFiles(files: FileList) {
    const result: NonNullable<PasteContext['files']> = [];
    for (const file of Array.from(files).slice(0, MAX_PASTE_FILES)) {
      if (
        !file.name
        || utf8Bytes(file.name) > MAX_PASTE_FILE_TEXT_BYTES
        || file.name.includes('/')
        || file.name.includes('\\')
        || hasControlCharacters(file.name)
        || utf8Bytes(file.type) > MAX_PASTE_FILE_TEXT_BYTES
        || hasControlCharacters(file.type)
        || !Number.isSafeInteger(file.size)
        || file.size < 0
        || file.size > MAX_PASTE_FILE_SIZE
        || !Number.isSafeInteger(file.lastModified)
        || file.lastModified < 0
      ) continue;
      result.push({ name: file.name, mediaType: file.type, size: file.size, lastModified: file.lastModified });
    }
    return result;
  }

  function receiptTimestamp(receipt: CaptureReceipt) {
    return new Intl.DateTimeFormat(undefined, {
      hour: 'numeric',
      minute: '2-digit',
    }).format(new Date(receipt.createdAtMs));
  }

  async function refreshDeliveryStatus() {
    try {
      deliveryStatus = await api.getDeliveryStatus();
    } catch {
      // Capture remains entirely local if the status convenience call fails.
    }
  }

  function deliverySummary() {
    return `${deliveryStatus.pendingCount} queued · ${deliveryStatus.unassignedCount} local only · ${deliveryStatus.attentionCount} need attention · ${deliveryStatus.acceptedCount} accepted`;
  }

  function setRecoveryFeedback(kind: 'idle' | 'saved' | 'error', message: string) {
    recoveryFeedbackKind = kind;
    recoveryFeedback = message;
  }

  async function exportRecovery() {
    if (recoveryBusy) return;
    if (recoveryExportPassword !== recoveryExportConfirmation) {
      setRecoveryFeedback('error', 'The recovery passwords do not match. Your draft is untouched.');
      return;
    }

    if (!(await flushOrdinaryDraft()) || !(await flushAnnotationDraftBeforeCollapse())) return;
    recoveryBusy = 'export';
    setRecoveryFeedback('idle', 'Waiting for a save location…');
    try {
      const passphrase = recoveryExportPassword;
      recoveryExportPassword = ''; recoveryExportConfirmation = '';
      const receipt = await api.exportRecovery(passphrase);
      if (receipt.cancelled) {
        setRecoveryFeedback('idle', 'Recovery export cancelled. Your draft is untouched.');
      } else {
        recoveryExportPassword = '';
        recoveryExportConfirmation = '';
        setRecoveryFeedback(
          'saved',
          `Recovery export created for ${receipt.captureCount} ${receipt.captureCount === 1 ? 'capture' : 'captures'}.`,
        );
      }
    } catch {
      setRecoveryFeedback('error', 'Could not create the recovery export. Your draft is untouched.');
    } finally {
      recoveryExportPassword = ''; recoveryExportConfirmation = '';
      recoveryBusy = null;
    }
  }

  async function importRecovery() {
    if (recoveryBusy) return;

    if (!(await flushOrdinaryDraft()) || !(await flushAnnotationDraftBeforeCollapse())) return;
    recoveryBusy = 'import';
    setRecoveryFeedback('idle', 'Waiting for a recovery export…');
    try {
      const passphrase = recoveryImportPassword; recoveryImportPassword = '';
      const receipt = await api.importRecovery(passphrase);
      if (receipt.cancelled) {
        setRecoveryFeedback('idle', 'Recovery import cancelled. Your draft is untouched.');
      } else {
        recoveryImportPassword = '';
        setRecoveryFeedback(
          'saved',
          `Recovery import added ${receipt.importedCount} ${receipt.importedCount === 1 ? 'capture' : 'captures'} and skipped ${receipt.skippedCount} duplicate${receipt.skippedCount === 1 ? '' : 's'}.`,
        );
        if (receipt.complete === false) setRecoveryFeedback('error', `Imported ${receipt.importedCount} captures before storage became unavailable. Re-import the same backup to resume.`);
        else if (receipt.draftConflict) setRecoveryFeedback('saved', `Imported ${receipt.importedCount} captures. Your existing draft was kept; the backup draft remains in the backup.`);
        else if (receipt.draftRestored) {
          const restored = await protectedDraft.reload(); draft = restored.text; pendingPasteHint = restored.pasteHint;
          setRecoveryFeedback('saved', `Imported ${receipt.importedCount} captures and restored the protected draft.`);
        }
        await refreshDeliveryStatus(); await refreshReceipts();
      }
    } catch {
      setRecoveryFeedback('error', 'Could not import that recovery export. Your draft is untouched.');
    } finally {
      recoveryImportPassword = '';
      recoveryBusy = null;
    }
  }
</script>

<svelte:window onkeydown={handleWindowKeydown} onpointerdown={dismissSnapMenu} onpointerup={releaseToolbarPointer} onpointercancel={releaseToolbarPointer} onblur={() => { if (snapMenu) void setSnapMenu(false, false); }} />

{#snippet snapActions()}
  <div id="screenshot-actions" class="snap-menu" role="toolbar" aria-label="Screenshot actions" tabindex="-1" bind:this={screenshotActions} onkeydown={handleSnapMenuKeydown} onfocusout={dismissSnapMenu}>
    <button type="button" onclick={() => void takeScreenshot()} disabled={screenshotBusy} aria-label="Screenshot only" title="Choose what to capture and save the screenshot">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h3l1.5-2h5L16 7h3v11H5zM12 10a3 3 0 1 0 0 6 3 3 0 0 0 0-6Z" /></svg>
      <span>Screenshot</span>
    </button>
    <button type="button" onclick={() => void takeScreenshot('write')} disabled={screenshotBusy} aria-label="Screenshot + text" title="Choose what to capture, then add a text note">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4Zm9-13 4 4" /></svg>
      <span>+ Text</span>
    </button>
    <button type="button" onclick={() => void takeScreenshot('speak')} disabled={screenshotBusy} aria-label="Screenshot + audio" title="Choose what to capture, then record a voice note">
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4a3 3 0 0 0-3 3v5a3 3 0 0 0 6 0V7a3 3 0 0 0-3-3Zm-6 7a6 6 0 0 0 12 0M12 17v3m-4 0h8" /></svg>
      <span>+ Audio</span>
    </button>
  </div>
{/snippet}

<main class:expanded inert={lifecycleBusy || selectionBusy} aria-label="Pandatask Capture widget">
  {#if !expanded}
    <div class="toolbar" aria-label="Capture toolbar" role="toolbar" onpointerenter={primeToolbarSource} onpointerleave={leaveToolbar} tabindex="-1" onpointerdown={startToolbarPointerPress} onpointerup={releaseToolbarPointer}>
      <div class="toolbar-start">
        <button class="toolbar-button toolbar-button--quiet" type="button" onclick={() => void openSettingsFromToolbar()}
          disabled={saving || resizingWidget || selectionBusy || screenshotBusy || audioDecisionPending() || !draftReady}
          aria-label="Open Capture settings" title="Settings">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 3-.5 2.8-2.4 1.4-2.7-1-3 5.2 2.2 1.8v2.8l-2.2 1.8 3 5.2 2.7-1 2.4 1.4L9 26h6l.5-2.8 2.4-1.4 2.7 1 3-5.2-2.2-1.8V13l2.2-1.8-3-5.2-2.7 1-2.4-1.4L15 3Z" transform="translate(2 0) scale(.83)"/><circle cx="12" cy="12" r="3"/></svg>
        </button>
        {#if audioStatus.state !== 'idle'}
          <span class="compact-time" role="timer">{audioElapsed()}</span>
        {:else if feedbackKind === 'error'}
          <button type="button" class="compact-attention" disabled={resizingWidget} title={feedback} aria-label={`Capture problem: ${feedback}`} onclick={() => void setWidgetExpanded(true)}>!</button>
        {/if}
      </div>
      <div class="toolbar-actions" aria-label="Capture actions" inert={selectionBusy}>
        <button
          class="toolbar-button"
          type="button"
          onclick={() => void openNoteForReview()}
          disabled={saving || resizingWidget || selectionBusy || screenshotBusy || !draftReady}
          aria-label="Open quick capture"
          title="Add selected text to a note, or write a quick note"
          aria-busy={selectionBusy}
        >
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4Zm9-13 4 4" /></svg>
        </button>
        {#if audioStatus.state === 'idle'}
        <button
          class:toolbar-button--error={screenshotState === 'error'}
          class:toolbar-button--active={snapMenu}
          class="toolbar-button"
          type="button"
          onclick={openSnapMenu}
          disabled={screenshotBusy || audioBusy || resizingWidget || audioStatus.state !== 'idle'}
          aria-expanded={snapMenu}
          aria-controls={snapMenu ? 'screenshot-actions' : undefined}
          aria-busy={screenshotBusy}
          aria-label={screenshotBusy ? 'Screenshot picker open' : 'Choose screenshot action'}
          title={screenshotBusy ? 'Screenshot picker open' : 'Screenshot actions'}
        >
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h3l1.5-2h5L16 7h3v11H5zM12 10a3 3 0 1 0 0 6 3 3 0 0 0 0-6Z" /></svg>
        </button>
        {:else}
          <button type="button" class="toolbar-button" onclick={() => void cancelAudio()} disabled={audioBusy} aria-label="Discard current voice note" title="Discard current voice note">×</button>
        {/if}
        <button
          class:toolbar-button--recording={audioStatus.state === 'recording'}
          class:toolbar-button--attention={audioStatus.state !== 'idle' && audioStatus.state !== 'recording'}
          class="toolbar-button"
          type="button"
          onclick={() => void toggleAudio()}
          disabled={audioBusy || screenshotBusy}
          aria-pressed={audioStatus.state !== 'idle'}
          aria-label={audioLabel()}
          title={audioLabel()}
        >
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4a3 3 0 0 0-3 3v5a3 3 0 0 0 6 0V7a3 3 0 0 0-3-3Zm-6 7a6 6 0 0 0 12 0M12 17v3m-4 0h8" /></svg>
        </button>
        <button
          class="toolbar-button toolbar-button--quiet"
          type="button"
          onclick={requestWindowHide}
          disabled={audioDecisionPending()}
          aria-label={hideLabel()}
          title={hideLabel()}
        >
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 7l10 10M17 7 7 17" /></svg>
        </button>
      </div>
    </div>
    {#if snapMenu}{@render snapActions()}{/if}
  {:else}
  <header class="window-bar" aria-label="Capture window controls" role="toolbar" tabindex="-1" onpointerdown={startWidgetDrag}>
    <div class="drag-region" data-tauri-drag-region>
      <span class="window-title">Quick capture</span>
    </div>
    <div class="icon-rail" aria-label="Widget controls">
      <button
        class="collapse-button"
        type="button"
        onclick={() => void setWidgetExpanded(false)}
        disabled={resizingWidget}
        aria-expanded="true"
        aria-label="Collapse Capture details"
        title="Return to floating toolbar"
      >
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 7-5 5 5 5M4 12h14" /></svg>
        <span>Toolbar</span>
      </button>
      <button
        class="icon-button"
        type="button"
        onclick={requestWindowHide}
        disabled={audioDecisionPending()}
        aria-label={hideLabel()}
        title={hideLabel()}
      >
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" /></svg>
      </button>
    </div>
  </header>

  <nav class="capture-views" aria-label="Capture views">
    <button type="button" disabled={audioDecisionPending() || connectionBusy || recoveryBusy !== null || lifecycleBusy} aria-current={view === 'write' ? 'page' : undefined} onclick={() => void changeView('write')}>Write</button>
    <button type="button" disabled={audioDecisionPending() || connectionBusy || recoveryBusy !== null || lifecycleBusy} aria-current={view === 'recent' ? 'page' : undefined} onclick={() => void changeView('recent')}>Recent</button>
    <button bind:this={settingsTab} type="button" disabled={audioDecisionPending() || connectionBusy || recoveryBusy !== null || lifecycleBusy} aria-current={view === 'settings' ? 'page' : undefined} onclick={() => void changeView('settings')}>Settings</button>
  </nav>
  <div class="expanded-content">
    {#if deliveryStatus.recoveryProfile}<p class="inline-status recovery-profile">Recovery vault · {deliveryStatus.recoveryProfile.slice(0, 8)} · reopen using the recovery launcher</p>{/if}

  {#if annotationIntent && view === 'write'}
    <section class="annotation-panel" aria-label="Pending screenshot annotation">
      {#if annotationIntent.mode === 'write'}
        <div class="annotation-panel__heading">
          <div>
            <span>Screenshot annotation</span>
            <p>Add context now or later. The screenshot is already safely saved.</p>
          </div>
          <button type="button" class="annotation-panel__discard" onclick={() => void discardAnnotationIntent()} disabled={saving}>
            Discard annotation
          </button>
        </div>
        <label class="sr-only" for="annotation-text">Annotation for saved screenshot</label>
        <textarea
          id="annotation-text"
          readonly={saving}
          bind:value={annotationDraft}
          oninput={scheduleAnnotationDraftPersist}
          autocomplete="off"
          maxlength="65536"
          placeholder="What matters in this screenshot?"
          rows="3"
        ></textarea>
        <div class="annotation-panel__footer">
          <span>{annotationDraftStatus()}</span>
          <button type="button" class="annotation-panel__save" onclick={() => void saveAnnotation()} disabled={saving || !annotationDraft.trim()} aria-busy={saving}>
            Save annotation
          </button>
        </div>
      {:else}
        <div class="annotation-panel__heading">
          <div>
            <span>Screenshot annotation</span>
            <p>Record context now or keep the screenshot and finish later.</p>
          </div>
          <button type="button" class="annotation-panel__discard" onclick={() => void discardAnnotationIntent()} disabled={audioDecisionPending()}>
            Discard annotation
          </button>
        </div>
        <div class="annotation-panel__footer">
          <span>{audioStatus.state === 'idle' ? 'The screenshot is already safely saved.' : `Recording ${audioElapsed()}`}</span>
          <button type="button" class="annotation-panel__save" onclick={() => void toggleAudio()} disabled={audioBusy || screenshotBusy} aria-pressed={audioStatus.state !== 'idle'}>
            {audioStatus.state === 'idle' ? 'Start recording' : 'Stop and save'}
          </button>
        </div>
      {/if}
    </section>
  {/if}

  <form class="capture-form" hidden={view !== 'write'} onsubmit={(event) => { event.preventDefault(); void save(); }}>
    <label class="sr-only" for="capture-text">What do you want to remember?</label>
    <div class="composer">
      <textarea
        id="capture-text"
        disabled={!draftReady || screenshotBusy}
        bind:this={textarea}
        bind:value={draft}
        onpaste={handlePaste}
        oninput={handleInput}
        oncompositionstart={handleCompositionStart}
        onkeydown={handleKeydown}
        aria-describedby="capture-help capture-status"
        autocomplete="off"
        maxlength="65536"
        placeholder="Type it before it evaporates…"
        rows="2"
      ></textarea>
      {#if draftScreenshot}
        <div class="draft-attachment" aria-label="Draft screenshot attachment">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h16v14H4zM4 16l5-5 4 4 3-3 4 4M16 9h.01" /></svg>
          <span><strong>Screenshot attached</strong><small>{draftScreenshot.attachment.dimensions?.width} × {draftScreenshot.attachment.dimensions?.height} · saves with this note</small></span>
          <button type="button" onclick={() => void changeDraftScreenshot(true)} disabled={saving || screenshotBusy} aria-label="Remove draft screenshot" title="Remove screenshot">×</button>
        </div>
      {/if}
      <div class="composer-actions">
        <div class="composer-tools">
          <button type="button" class="toolbar-button" onclick={() => void changeDraftScreenshot()} disabled={saving || !draftReady || screenshotBusy || audioBusy || resizingWidget || audioStatus.state !== 'idle'} aria-label={draftScreenshot ? 'Replace draft screenshot' : 'Attach screenshot to note'} title={draftScreenshot ? 'Replace attached screenshot' : 'Attach screenshot to this note'}>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h3l1.5-2h5L16 7h3v11H5zM12 10a3 3 0 1 0 0 6 3 3 0 0 0 0-6Z" /></svg>
          </button>
          <button type="button" class="toolbar-button" class:toolbar-button--recording={audioStatus.state === 'recording'} onclick={() => void toggleAudio()} disabled={audioBusy || screenshotBusy} aria-label={audioLabel()} aria-pressed={audioStatus.state !== 'idle'} title={audioLabel()}>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4a3 3 0 0 0-3 3v5a3 3 0 0 0 6 0V7a3 3 0 0 0-3-3Zm-6 7a6 6 0 0 0 12 0M12 17v3m-4 0h8" /></svg>
          </button>
        </div>
      <button class="save-button" type="submit" disabled={saving || screenshotBusy || !draftReady} aria-busy={saving} aria-label="Save capture" title="Save capture">
        {#if saving}
          <span class="saving-dot" aria-hidden="true"></span>
          <span class="sr-only">Saving capture</span>
        {:else}
          <span>Save note</span>
        {/if}
      </button>
      </div>
    </div>
    <div class="capture-meta">
      <p id="capture-help" class="keyboard-hint"><kbd>Enter</kbd> saves · <kbd>Shift + Enter</kbd> new line<span class="sr-only">. Escape returns to the toolbar when the capture is empty.</span></p>
      {#if pasteHintSummary()}
        <p class="capture-paste-hint" role="note">Paste includes {pasteHintSummary()}. These unverified hints are not the source.</p>
      {/if}
      {#if draftSelectionSource}
        <p class="capture-selection-hint">Source: {draftSelectionSource.label}{draftSelectionSource.unverified ? ' (unverified)' : ''}. The original passage and source stay saved as you edit.</p>
        {#if draftSelectionSource.location}
          <p class="capture-selection-location" aria-label="Selection source URL or document">{draftSelectionSource.location}</p>
        {/if}
      {/if}
      {#if draftSelectionSourceUnknown}
        <p class="capture-selection-hint" role="status">Couldn't tell which app this came from.</p>
      {/if}
      <p class="draft-status" role="status" aria-label="Draft protection">{draftProtection === 'saved' ? 'Draft protected locally' : draftProtection === 'saving' ? 'Protecting draft…' : draftProtection === 'error' ? 'Draft needs protection — keep this window open' : 'Draft changes waiting to be protected'}</p>
      {#if !feedback}
        <p class="capture-selection-hint">{shortcutStatus?.selectionLabel ? `Selection: ${shortcutStatus.selectionLabel}${shortcutStatus.selectionAlternateLabel ? ' · either Alt key' : ''}` : 'Selection shortcut unavailable · copy and paste into the editor'}</p>
      {/if}
      <p id="capture-status" class:status-error={feedbackKind === 'error'} class:status-saved={feedbackKind === 'saved'} role="status" aria-live="polite" aria-label="Capture status">
        {feedback}
      </p>
      {#if audioStatus.state !== 'idle'}
        <p class="audio-status" role="status" aria-live="polite">{audioStatus.state === 'finalizing' ? (audioStatus.warning || 'Voice note finalized locally — retry save or discard it.') : `Voice note ${audioElapsed()}${audioStatus.warning ? ` — ${audioStatus.warning}` : ''}`}</p>
        <button class="audio-cancel" type="button" onclick={() => void cancelAudio()} disabled={audioBusy} aria-label="Discard current voice note">Discard voice note</button>
      {/if}
    </div>
  </form>

    <div class="recent-panel" hidden={view !== 'recent'}>
      <section aria-labelledby="recent-title">
        <div class="recent-heading">
          <h2 id="recent-title">Recent captures</h2>
          <span>{receipts.length}</span>
        </div>
        {#if receipts.length === 0}
          <p class="empty">Your first saved thought will appear here.</p>
        {:else}
          <ol class="receipts">
            {#each receipts as receipt (receipt.captureId)}
              <li>
                <button class="receipt-open" type="button" onclick={() => void selectRecent(receipt.captureId)} aria-expanded={selectedCaptureId === receipt.captureId}>
                  <span>Saved at {receiptTimestamp(receipt)}</span>
                  <span>{destinationLabel(receipt.captureId)}</span>
                </button>
                {#if selectedCaptureId === receipt.captureId}
                  <div class="capture-preview">
                    {#if selectedCapture}
                      {#if selectedCapture.text}<p class="capture-text">{selectedCapture.text}</p>{/if}
                      {#if selectedCapture.sourceObservation}
                        {@const source = selectedCapture.sourceObservation.source}
                        <dl class="capture-context">
                          <dt>Captured using</dt><dd>{source.method === 'desktop_accessibility_selection' ? 'Explicit accessibility selection' : 'Legacy clipboard capture'}</dd>
                          {#if source.application}<dt>Application</dt><dd>{source.application}</dd>{/if}
                          {#if source.window}<dt>Window</dt><dd>{source.window}</dd>{/if}
                          {#if source.title}<dt>Document</dt><dd>{source.title}</dd>{/if}
                          {#if source.url}<dt>Document address</dt><dd>{source.url}</dd>{/if}
                        </dl>
                      {/if}
                      {#each selectedCapture.attachmentCapture?.attachments ?? [] as asset (asset.attachmentId)}
                        {#if asset.mediaType === 'audio/wav'}
                          <audio controls preload="none" aria-label="Protected local voice note" src={mediaUrl(receipt.captureId,asset.attachmentId)}></audio>
                        {:else if asset.mediaType.startsWith('image/') && asset.expectedSize <= 5242880}
                          <img class="capture-image" alt="Captured screenshot" src={mediaUrl(receipt.captureId,asset.attachmentId)} />
                        {/if}
                        <p class="asset-caption">{asset.filename ?? asset.role} · {formatBytes(asset.expectedSize)}{asset.durationMs ? ` · ${Math.round(asset.durationMs / 1000)} seconds` : ''}</p>
                      {/each}
                      {#if destination(receipt.captureId)?.profileId}
                        {@const profile = deliveryStatus.profiles.find((p) => p.profileId === destination(receipt.captureId)?.profileId)}
                        <p class="asset-caption">Destination: {profile ? `${profile.username} (user ${profile.actorUserId}) · ${new URL(profile.restRoot).host}` : 'Original bound account'}</p>
                      {/if}
                      {#if destination(receipt.captureId)?.errorCode}<p class="capture-problem">{deliveryProblem(destination(receipt.captureId)?.errorCode)}</p>{/if}
                      <div class="capture-actions">
                        {#if screenshotNeedsCopy(selectedCapture)}
                          <p>A smaller copy can fit Pandatask’s limits. The original stays here; completed annotations are copied into the new capture.</p>
                          <button class="delivery-action" type="button" disabled={recentBusy} onclick={() => void createUploadCopy(receipt.captureId)}>Create smaller upload copy</button>
                        {/if}
                        {#if destination(receipt.captureId)?.state === 'protected_local' && deliveryStatus.activeProfile}
                          {#if assignReview === receipt.captureId}
                            <p>Send this capture and its related annotations to {deliveryStatus.activeProfile.username} at {new URL(deliveryStatus.activeProfile.restRoot).host}?</p>
                            <button class="delivery-action" type="button" disabled={recentBusy} onclick={() => void assignRecent(receipt.captureId)}>Confirm destination</button>
                            <button class="delivery-action delivery-action--quiet" type="button" onclick={() => assignReview = null}>Cancel</button>
                          {:else}
                            <button class="delivery-action" type="button" disabled={recentBusy} onclick={() => assignReview = receipt.captureId}>Send to selected account…</button>
                          {/if}
                        {/if}
                        {#if destination(receipt.captureId)?.state === 'accepted'}
                          <button class="delivery-action" type="button" disabled={recentBusy} onclick={() => void openNote(receipt.captureId)}>Open in Pandatask</button>
                          {#if removeReview === receipt.captureId}
                            <p>Remove this device’s copy? Pandatask and backup files are unchanged.</p>
                            <button class="delivery-action" type="button" disabled={recentBusy} onclick={() => void removeRecent(receipt.captureId)}>Remove local copy</button>
                            <button class="delivery-action delivery-action--quiet" type="button" onclick={() => removeReview = null}>Cancel</button>
                          {:else}
                            <button class="delivery-action delivery-action--quiet" type="button" disabled={recentBusy} onclick={() => removeReview = receipt.captureId}>Free local space…</button>
                          {/if}
                        {/if}
                      </div>
                    {:else if recentBusy}<p>Opening protected capture…</p>{/if}
                  </div>
                {/if}
              </li>
            {/each}
          </ol>
        {/if}
        <p class="inline-status" role="status">{recentFeedback}</p>
      </section>

    </div>
    <div id="widget-details" class="details-panel" hidden={view !== 'settings'}>
      <section class="preferences" aria-labelledby="preferences-title">
        <div class="recent-heading">
          <h2 id="preferences-title">Capture settings</h2>
        </div>
        {#if preferences}
          <label class="preference-toggle">
            <input
              type="checkbox"
              checked={preferences.alwaysOnTop}
              onchange={(event) => void updatePreferences({ alwaysOnTop: event.currentTarget.checked })}
              disabled={preferencesBusy}
            />
            <span>Keep Capture above other windows</span>
          </label>
          <label class="preference-toggle">
            <input
              type="checkbox"
              checked={preferences.startHiddenWhenAutostarted}
              onchange={(event) => void updatePreferences({ startHiddenWhenAutostarted: event.currentTarget.checked })}
              disabled={preferencesBusy}
            />
            <span>Start hidden after login</span>
          </label>
          <label class="preference-toggle">
            <input
              type="checkbox"
              checked={preferences.rememberExpandedSize}
              onchange={(event) => void updatePreferences({ rememberExpandedSize: event.currentTarget.checked })}
              disabled={preferencesBusy}
            />
            <span>Remember expanded window size</span>
          </label>
        {:else}
          <p class="empty">Settings are unavailable.</p>
        {/if}
        <p class:status-error={preferencesFeedbackKind === 'error'} class:status-saved={preferencesFeedbackKind === 'saved'} class="preferences-status" role="status" aria-live="polite" aria-label="Capture settings status">
          {preferencesFeedback}
        </p>
      </section>
      <section class="shortcuts" aria-label="Native shortcuts">
        <h2>System shortcuts</h2>
        <p>{shortcutStatus ? `${shortcutStatus.backend}: ${shortcutStatus.state}` : 'Shortcut state unavailable'}</p>
        <p>Open: {shortcutStatus?.openLabel ?? 'not granted'}</p>
        <p>Selection: {shortcutStatus?.selectionLabel ?? 'not granted'}</p>
        {#if shortcutStatus?.selectionAlternateLabel}<p>Also {shortcutStatus.selectionAlternateLabel} (Polish layout)</p>{/if}
        <div class="shortcut-actions">
        {#if shortcutStatus?.canConfigure}
          <button type="button" class="delivery-action" onclick={() => void api.configureShortcuts().then(refreshShortcutStatus).catch(() => undefined)}>Configure shortcuts</button>
        {/if}
        {#if shortcutStatus?.backend === 'portal'}
          <button type="button" class="delivery-action delivery-action--quiet" onclick={() => void api.retryShortcuts().then(refreshShortcutStatus).catch(() => undefined)}>Reconnect shortcuts</button>
          <button type="button" class="delivery-action delivery-action--quiet" onclick={() => void api.cancelShortcuts().then(refreshShortcutStatus).catch(() => undefined)}>Cancel shortcuts</button>
        {/if}
        </div>
      </section>
      <section class="release" aria-labelledby="release-title">
        <div class="recent-heading">
          <h2 id="release-title">Capture release</h2>
          {#if releaseStatus?.managed}
            <span>{releaseStatus.currentVersion}</span>
          {/if}
        </div>
        {#if releaseStatus?.managed}
          <p class="release-summary">
            Running {releaseStatus.runningVersion}. Previous: {releaseStatus.previousVersion ?? 'none'}.
          </p>
          {#if releaseStatus.currentVersion !== releaseStatus.runningVersion}
            <p class="inline-status" role="status">Update installed. Quit and reopen Capture to load {releaseStatus.currentVersion}.</p>
          {/if}
        {:else if releaseStatus}
          <p class="release-summary">This copy is not managed by the Capture installer.</p>
        {:else}
          <p class="release-summary">Checking the local managed-install state…</p>
        {/if}
        <div class="release-controls">
          <button
            class="delivery-action"
            type="button"
            onclick={() => void checkForReleaseUpdate()}
            disabled={releaseBusy !== null || !releaseStatus?.managed}
            aria-busy={releaseBusy === 'check' || releaseBusy === 'status'}
          >
            {releaseBusy === 'check' ? 'Checking…' : 'Check for updates'}
          </button>
          {#if releaseUpdate?.available}
            {#if releaseConfirmation === 'apply'}
              <div class="release-confirmation" role="group" aria-label="Confirm Capture update">
                <span>Apply {releaseUpdate.version} and restart?</span>
                <button class="delivery-action" type="button" onclick={() => void applyReleaseUpdate()} disabled={releaseBusy !== null || audioDecisionPending()}>
                  Apply and restart
                </button>
                <button class="delivery-action delivery-action--quiet" type="button" onclick={askToApplyReleaseUpdate} disabled={releaseBusy !== null}>
                  Cancel
                </button>
              </div>
            {:else}
              <button class="delivery-action" type="button" onclick={askToApplyReleaseUpdate} disabled={releaseBusy !== null || audioDecisionPending()}>
                Review {releaseUpdate.version}
              </button>
            {/if}
            <p class="release-notes">{releaseUpdate.notes}</p>
          {:else if releaseUpdate}
            <p class="release-notes">No newer signed release is available.</p>
          {/if}
          {#if releaseStatus?.rollbackAvailable}
            {#if releaseConfirmation === 'rollback'}
              <div class="release-confirmation" role="group" aria-label="Confirm Capture rollback">
                <span>Restore {releaseStatus.previousVersion} and restart?</span>
                <button class="delivery-action" type="button" onclick={() => void rollbackRelease()} disabled={releaseBusy !== null || audioDecisionPending()}>
                  Roll back and restart
                </button>
                <button class="delivery-action delivery-action--quiet" type="button" onclick={askToRollbackRelease} disabled={releaseBusy !== null}>
                  Cancel
                </button>
              </div>
            {:else}
              <button class="delivery-action delivery-action--quiet" type="button" onclick={askToRollbackRelease} disabled={releaseBusy !== null || audioDecisionPending()}>
                Review rollback to {releaseStatus.previousVersion}
              </button>
            {/if}
          {/if}
        </div>
        <p class:status-error={releaseFeedbackKind === 'error'} class:status-saved={releaseFeedbackKind === 'saved'} class="release-status" role="status" aria-live="polite" aria-label="Capture release status">
          {releaseFeedback}
        </p>
      </section>
      <section class="delivery" aria-labelledby="delivery-title">
        <div class="recent-heading">
          <h2 id="delivery-title">Pandatask delivery</h2>
          <span>{deliveryStatus.pendingCount}</span>
        </div>
        <p class="delivery-summary">{deliverySummary()}</p>
        <label for="capture-profile">Destination for new captures</label>
        <select id="capture-profile" value={deliveryStatus.activeProfile?.profileId ?? ''} onchange={(event) => void chooseCaptureProfile(event.currentTarget.value)} disabled={connectionBusy || audioDecisionPending() || screenshotBusy}>
          <option value="">Keep on this device</option>
          {#each deliveryStatus.profiles as profile (profile.profileId)}<option value={profile.profileId}>{profile.username} (user {profile.actorUserId}) · {new URL(profile.restRoot).host}</option>{/each}
        </select>
        <p class="delivery-summary">Existing captures keep their destination. Restored and unassigned captures need an explicit choice in Recent.</p>
        <details class="connect-form">
          <summary>Connect or renew an account</summary>
          <label for="pandatask-root">Pandatask REST address</label>
          <input id="pandatask-root" bind:value={connectionRoot} type="url" placeholder="https://example.org/wp-json/pandatask/v1/" autocomplete="url" disabled={connectionBusy} />
          <label for="pandatask-username">WordPress username</label>
          <input id="pandatask-username" bind:value={connectionUsername} autocomplete="username" disabled={connectionBusy} />
          <label for="pandatask-password">Application password</label>
          <input id="pandatask-password" bind:value={connectionPassword} type="password" autocomplete="off" disabled={connectionBusy} />
          <p class="delivery-summary">Create an application password in your WordPress profile. Capture stores it in the system vault.</p>
          <button class="delivery-action" type="button" disabled={connectionBusy || audioDecisionPending() || screenshotBusy || !connectionRoot || !connectionUsername || !connectionPassword} onclick={() => void connectPandatask()}>{connectionBusy ? 'Verifying…' : 'Verify and connect'}</button>
        </details>
        <button class="delivery-action delivery-action--quiet" type="button" disabled={connectionBusy} onclick={() => void retryDelivery()}>Retry delivery</button>
        <p class="inline-status" role="status" aria-label="Connection status">{connectionFeedback}</p>
        {#if storageStatus}<p class="delivery-summary">Local database: {formatBytes(storageStatus.databaseBytes)} · encrypted media: {formatBytes(storageStatus.encryptedMediaBytes)} · recoverable recordings: {formatBytes(storageStatus.retainedAudioBytes)}. Accepted copies can be removed individually in Recent.</p>{/if}

      </section>

      <details class="recovery">
        <summary>Recovery</summary>
        <p class="recovery-hint">Password-protected backups include all local captures and the protected draft. Import keeps an existing draft and leaves new captures unassigned.</p>

        <div class="recovery-grid" aria-label="Create recovery export">
          <h2>Create a recovery export</h2>
          <label for="recovery-export-password">Recovery password</label>
          <input
            id="recovery-export-password"
            bind:value={recoveryExportPassword}
            type="password"
            autocomplete="new-password"
            maxlength="1024"
            disabled={recoveryBusy !== null}
          />
          <label for="recovery-export-confirmation">Confirm recovery password</label>
          <input
            id="recovery-export-confirmation"
            bind:value={recoveryExportConfirmation}
            type="password"
            autocomplete="new-password"
            maxlength="1024"
            disabled={recoveryBusy !== null}
          />
          <button class="recovery-action" type="button" onclick={() => void exportRecovery()} disabled={recoveryBusy !== null} aria-busy={recoveryBusy === 'export'} aria-label="Create recovery export" title="Create recovery export">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 16V3m0 0L7 8m5-5 5 5M5 13v7h14v-7" /></svg>
          </button>
        </div>

        <div class="recovery-grid" aria-label="Import recovery export">
          <h2>Import a recovery export</h2>
          <label for="recovery-import-password">Recovery archive password</label>
          <input
            id="recovery-import-password"
            bind:value={recoveryImportPassword}
            type="password"
            autocomplete="current-password"
            maxlength="1024"
            disabled={recoveryBusy !== null}
          />
          <button class="recovery-action" type="button" onclick={() => void importRecovery()} disabled={recoveryBusy !== null} aria-busy={recoveryBusy === 'import'} aria-label="Import recovery export" title="Import recovery export">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 8v13m0 0 5-5m-5 5-5-5M5 11V4h14v7" /></svg>
          </button>
        </div>

        <p class:status-error={recoveryFeedbackKind === 'error'} class:status-saved={recoveryFeedbackKind === 'saved'} class="recovery-status" role="status" aria-live="polite" aria-label="Recovery status">
          {recoveryFeedback}
        </p>
      </details>
    </div>
  </div>
    <button
      class="resize-handle"
      type="button"
      onpointerdown={startWidgetResize}
      disabled={resizingWidget}
      aria-label="Resize expanded Capture widget"
      title="Resize expanded Capture widget"
    >
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m8 16 8-8M12 20 20 12" /></svg>
      <span class="sr-only">Drag to resize the expanded Capture widget</span>
    </button>
  {/if}
</main>
{#if lifecycleBusy}<p class="lifecycle-progress" role="status">Protecting the draft and finishing the active request…</p>{/if}
