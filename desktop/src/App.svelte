<script lang="ts">
  import { onMount, tick } from 'svelte';

  import Markup from './Markup.svelte';
  import { tauriCaptureApi } from './lib/capture';
  import { applyFormat, continueLine, FORMATS, formatForKeys, letterOf, type Format, type TextEdit } from './lib/markdown';
  import { markupPanelSize } from './lib/markup';
  import { screenshotNeedsCopy, tooLargeToSend } from './lib/screenshot-limits';
  import { heightAbove } from './lib/text-box';
  import { ProtectedDraft, sameContent, type DraftEdit } from './lib/ordinary-draft';
  import type {
    AnnotationIntentMode,
    AudioRecordingStatus,
    CaptureApi,
    CaptureReceipt,
    CaptureSummary,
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
    SelectionDraftResult,
    ToolbarAction,
    ToolbarState,
  } from './lib/types';

  let { api = tauriCaptureApi }: { api?: CaptureApi } = $props();

  let draft = $state('');
  let draftTitle = $state('');
  /** The passage just saved from a selection, while the toolbar offers Undo. */
  let passage = $state.raw<{ captureId: string | null; label: string; shown: number } | null>(null);
  let passagesShown = 0;
  let passageOverdue = 0;
  let draftKind = $state<'note' | 'task'>('note');
  /** The draft's signs are Markdown, for Pandatask to show as formatting. */
  let draftFormatted = $state(false);
  let draftReady = $state(false);
  let draftProtection = $state<'dirty' | 'saving' | 'saved' | 'error'>('saved');
  let draftTimer: number | undefined;
  let view = $state<'write' | 'recent' | 'settings'>('write');
  let shortcutStatus = $state<ShortcutStatus | null>(null);
  const protectedDraft = new ProtectedDraft({
    loadOrdinaryDraft: () => api.loadOrdinaryDraft(),
    updateOrdinaryDraft: (...args) => api.updateOrdinaryDraft(...args),
    commitOrdinaryDraft: (...args) => api.commitOrdinaryDraft(...args),
    discardOrdinaryDraft: (...args) => api.discardOrdinaryDraft(...args),
  }, (receipt, submitted) => {
    receipts = [receipt, ...receipts.filter((item) => item.captureId !== receipt.captureId)].slice(0, 20);
    if (!saving && sameContent(currentEdit(), submitted)) {
      clearDraft();
      feedbackKind = 'saved';
      feedback = 'Saved locally; the previous receipt was recovered.';
    }
  });

  let receipts = $state<CaptureReceipt[]>([]);
  /** Words of saved captures, held only while Recent is open. */
  let summaries = $state.raw(new Map<string, CaptureSummary>());
  /** Newest first, and what is from one page or document stays together. */
  const recentGroups = $derived.by(() => {
    const groups: { key: string; title: string | null; receipts: CaptureReceipt[] }[] = [];
    for (const receipt of receipts) {
      const source = summaries.get(receipt.captureId)?.source;
      const key = source?.key ?? receipt.captureId;
      const group = groups.find((other) => other.key === key);
      if (group) group.receipts.push(receipt);
      else groups.push({ key, title: source?.title ?? null, receipts: [receipt] });
    }
    return groups;
  });
  let saving = $state(false);
  let selectionReviewRequest = $state<string | null>(null);
  let typingFocusUntil = 0;
  let nativeWindowFocused = false;
  let settingsTab = $state<HTMLButtonElement | undefined>(undefined);
  let titleInput = $state<HTMLInputElement | undefined>(undefined);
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
  let open = $state(false);
  let movingPanel = $state(false);
  let toolbarConnected = $state(false);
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
  let panelQueue: Promise<void> = Promise.resolve();
  let pendingPanelMoves = 0;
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
  let discardAsked = $state(false);
  /** Where the passage just added begins, until the draft changes. */
  let passageStart: number | null = null;
  let keepDraftButton = $state<HTMLButtonElement>();
  let draftScreenshot = $state<OrdinaryDraft['screenshot']>(null);
  const draftStarted = $derived(Boolean(draft || draftTitle || draftScreenshot));
  let screenshotState = $state<'idle' | 'error'>('idle');
  /** A saved screenshot that Pandatask would refuse, until the person decides about it. */
  let oversizedScreenshot = $state<{ captureId: string; bytes: number } | null>(null);
  let pasteWouldReplace = $state(false);
  /** The draft's screenshot while it is being marked up. The draft itself waits. */
  let markup = $state.raw<{ png: ArrayBuffer; width: number; height: number } | null>(null);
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
    let stopToolbarActions: (() => void) | undefined;

    void (async () => {
      // First, so that the toolbar works while the draft is still opening.
      try {
        const unlisten = await api.onToolbarAction((action, about) => { void runToolbarAction(action, about); });
        if (disposed) unlisten(); else { stopToolbarActions = unlisten; toolbarConnected = true; }
      } catch { /* The shortcut and the tray still open the panel. */ }
      try {
        const restored = await protectedDraft.restore();
        if (disposed) return;
        adoptDraft(restored);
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
      try {
        const stop = await api.onWindowFocusChanged((focused) => {
          nativeWindowFocused = focused;
          if (focused && typingFocusUntil > Date.now() && open && view === 'write') {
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
        // The toolbar still opens the panel if this event is not available.
      }

      try {
        const stopTrayQuitBlocked = await api.onTrayQuitBlocked(() => {
          feedbackKind = 'error';
          feedback = 'Finish or discard the voice note before quitting Capture.';
          void setPanelOpen(true, 'Finish or discard the voice note before quitting Capture.');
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
      stopToolbarActions?.();
    };
  });

  async function changeView(next: 'write' | 'recent' | 'settings') {
    if (audioDecisionPending() || lifecycleBusy || connectionBusy || recoveryBusy) return;
    if (!(await typingIsSafe())) return;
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

  $effect(() => {
    if (!open || view !== 'recent') {
      if (summaries.size) summaries = new Map();
      return;
    }
    // A saved capture never changes, so each is read once.
    const unknown = receipts.map((receipt) => receipt.captureId).filter((id) => !summaries.has(id));
    if (unknown.length) void describeReceipts(unknown);
  });

  async function describeReceipts(captureIds: string[]) {
    const loaded = await api.listCaptureSummaries(captureIds).catch(() => []);
    if (!open || view !== 'recent') return;
    // What cannot be read is not asked for again.
    const missing = captureIds.map((captureId) => ({ captureId, beginning: null, source: null }));
    summaries = new Map([...summaries, ...[...missing, ...loaded].map((summary) => [summary.captureId, summary] as const)]);
  }

  function destination(captureId: string) {
    return destinations.find((row) => row.captureId === captureId);
  }

  function destinationLabel(captureId: string) {
    switch (destination(captureId)?.state) {
      case 'queued': return 'Queued for Pandatask';
      case 'uploading': return 'Uploading to Pandatask';
      case 'accepted': return destination(captureId)?.taskId ? 'In your Pandatask Inbox' : 'Accepted by Pandatask';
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
    catch { recentFeedback = 'Could not open this in Pandatask. Check this account’s connection.'; }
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
    discardAsked = false;
    passageStart = null;
    draftProtection = 'dirty';
    if (draftTimer !== undefined) window.clearTimeout(draftTimer);
    draftTimer = window.setTimeout(() => { void flushOrdinaryDraft(); }, 180);
  }

  async function flushOrdinaryDraft(): Promise<boolean> {
    if (draftTimer !== undefined) { window.clearTimeout(draftTimer); draftTimer = undefined; }
    if (!draftReady) return false;
    const snapshot = currentEdit();
    draftProtection = 'saving';
    try {
      await protectedDraft.protect(snapshot);
      if (sameContent(currentEdit(), snapshot)) draftProtection = 'saved';
      if (feedback === DRAFT_PROTECTION_ERROR) { feedback = ''; feedbackKind = 'idle'; }
      return true;
    } catch {
      draftProtection = 'error';
      feedbackKind = 'error';
      feedback = DRAFT_PROTECTION_ERROR;
      return false;
    }
  }

  /** Nothing typed may be lost on the way out. An editor that never opened holds
   * nothing, and must not lock anyone in or away from the recovery settings. */
  async function typingIsSafe(): Promise<boolean> {
    return (!draftReady || await flushOrdinaryDraft()) && await flushAnnotationDraftBeforeCollapse();
  }

  async function finishLifecycle(kind: 'hide' | 'quit' | 'close') {
    if (kind === 'close') {
      await setPanelOpen(false);
      return;
    }
    if (audioDecisionPending() || lifecycleBusy || connectionBusy || recoveryBusy) return;
    lifecycleBusy = true;
    try {
      if (!(await typingIsSafe())) return;
        if (kind === 'quit') await api.completeExit();
      else {
        await api.hideCaptureWindow();
        open = false;
      }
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
    if (!(await typingIsSafe())) return;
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
    if (!(await typingIsSafe())) return;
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
        await setPanelOpen(true, 'Couldn’t open quick capture.');
      }
    } catch {
      // The visible toolbar remains a complete fallback entry point.
    }
  }

  // Keep a shortcut arriving during Save/resize until the current transition
  // finishes. Its native snapshot stays immutable; never read the editor again.
  $effect(() => {
    const requestId = selectionReviewRequest;
    if (requestId && draftReady && !saving && !selectionBusy && !movingPanel && !screenshotBusy && !lifecycleBusy) {
      selectionReviewRequest = null;
      void savePassage(requestId);
    }
  });

  function currentEdit(): DraftEdit {
    return {
      text: draft,
      pasteHint: pendingPasteHint,
      // One line without control characters is what a title may be.
      title: draftTitle.replace(/[\p{Cc}\u2028\u2029]+/gu, ' ').trim() || null,
      destination: draftKind === 'task' ? 'task' : null,
      contentFormat: draftFormatted ? 'markdown' : null,
    };
  }

  /** Show the protected draft as it was stored. */
  function adoptDraft(record: OrdinaryDraft) {
    discardAsked = false;
    passageStart = null;
    draft = record.text;
    draftTitle = record.title ?? '';
    draftKind = record.destination ?? 'note';
    draftFormatted = record.contentFormat === 'markdown';
    pendingPasteHint = record.pasteHint;
    if (record.screenshot?.attachment.attachmentId !== draftScreenshot?.attachment.attachmentId) pasteWouldReplace = false;
    draftScreenshot = record.screenshot ?? null;
    const source = record.selectionSource?.source;
    // A window title usually names the document and the app already.
    const names = [...new Set([source?.application, source?.window, source?.title])].filter((name): name is string => Boolean(name));
    const label = names.filter((name) => !names.some((other) => other !== name && other.includes(name))).join(' · ');
    draftSelectionSource = source ? { label: label || 'application selection', location: source.url ?? source.fileLocator, unverified: source.confidence === 'low' } : null;
  }

  function clearDraft() {
    draft = '';
    draftTitle = '';
    draftKind = 'note';
    draftFormatted = false;
    pendingPasteHint = null;
    draftScreenshot = null;
    pasteWouldReplace = false;
    draftSelectionSource = null;
    draftSelectionSourceUnknown = false;
    discardAsked = false;
    passageStart = null;
  }

  /** A click that reads nothing must not leave the pointed-at window remembered. */
  function forgetSelectionSource() {
    void api.forgetSelectionSource().catch(() => undefined);
  }

  async function runToolbarAction(action: ToolbarAction, about?: number) {
    // The next passage can arrive while a button for the one before is pressed.
    if (about !== undefined && about !== passage?.shown) return;
    // Marks live only in the editor: whatever is asked for, show it first.
    if (markup && !['hide', 'passage-undo', 'passage-done'].includes(action)) { await setPanelOpen(true); return; }
    switch (action) {
      case 'write': return savePassage();
      case 'task': return addSelectionToDraft((id, revision) => api.captureSelectionForNote(id, revision), 'task');
      case 'passage-undo': return undoPassage();
      case 'passage-comment': return commentOnPassage();
      case 'passage-done': return releasePassage();
      case 'settings': return openSettingsFromToolbar();
      case 'problem': await setPanelOpen(true); return;
      case 'screenshot': return takeScreenshot();
      case 'screenshot-write': return takeScreenshot('write');
      case 'screenshot-speak': return takeScreenshot('speak');
      case 'screenshot-markup': return takeScreenshotToMarkUp();
      case 'audio': return toggleAudio();
      case 'discard-audio': return cancelAudio();
      case 'hide': return requestWindowHide();
    }
  }

  // The toolbar shows what this window knows. Only labels and status leave it.
  let publishedToolbar = '';
  $effect(() => {
    if (!toolbarConnected) return;
    const toolbar: ToolbarState = {
      ready: draftReady,
      busy: saving || movingPanel || lifecycleBusy,
      selecting: selectionBusy,
      screenshotBusy,
      screenshotFailed: screenshotState === 'error',
      audioBusy,
      audioState: audioStatus.state,
      audioElapsed: audioElapsed(),
      audioLabel: audioLabel(),
      hideLabel: hideLabel(),
      canHide: !audioDecisionPending(),
      canOpenSettings: !saving && !movingPanel && !lifecycleBusy && !selectionBusy && !audioDecisionPending(),
      problem: feedbackKind === 'error' ? feedback : null,
      passage: passage && {
        shown: passage.shown,
        label: passage.label,
        comment: passage.captureId ? (draftStarted ? 'Add to draft' : 'Comment') : null,
      },
    };
    const next = JSON.stringify(toolbar);
    if (next === publishedToolbar) return;
    publishedToolbar = next;
    void api.publishToolbarState(toolbar).catch(() => { publishedToolbar = ''; });
  });

  /** The pencil starts a note and the task button a task. Words already in the
   * draft stay what they are, unless a task is asked for. */
  function chooseKind(kind: 'note' | 'task'): boolean {
    const started = Boolean(draft.trim() || draftTitle.trim() || draftScreenshot);
    if (kind === draftKind || (kind === 'note' && started)) return false;
    draftKind = kind;
    draftProtection = 'dirty';
    return started;
  }

  function switchKind(kind: 'note' | 'task') {
    if (kind === draftKind) return;
    draftKind = kind;
    if (feedbackKind === 'error') { feedbackKind = 'idle'; feedback = ''; }
    scheduleOrdinaryDraft();
    void focusDraftInput();
  }

  const selectionBlocked = () => selectionBusy || saving || movingPanel || screenshotBusy || lifecycleBusy || !draftReady;

  /** Why nothing was read, for the panel that opens instead. */
  function explainUnread(status: 'unavailable' | 'oversize' | 'secure' | 'changed') {
    feedbackKind = 'idle';
    feedback = {
      unavailable: 'Selection isn’t available here. Copy and paste into the editor.',
      oversize: 'Selection is too large. Select a smaller passage or paste it into the editor.',
      secure: 'Capture won’t read protected password text. Your draft is kept.',
      changed: 'Selection changed or couldn’t be verified. Select it again or paste into the editor.',
    }[status];
  }

  let passageFeedback = '';

  /** Save selected text as a note of its own and leave the panel closed. With
   * nothing new selected, the pencil opens it for writing. */
  async function savePassage(requestId?: string) {
    if (selectionBlocked()) {
      if (!requestId) forgetSelectionSource();
      return;
    }
    selectionBusy = true;
    // What was said about the passage before is over.
    if (feedback === passageFeedback) { feedbackKind = 'idle'; feedback = ''; }
    const before = feedback;
    let write = true;
    try {
      const result = await api.savePassage(requestId);
      if (result.status === 'saved') {
        write = false;
        showPassage(result.captureId, result.sourceUnknown ? 'No source' : 'Saved');
        void refreshReceipts();
      } else if (result.status === 'repeated' && requestId) {
        write = false;
        // While the passage can still be undone, that stays on offer.
        showPassage(passage?.captureId ?? null, 'Already saved');
      } else if (result.status === 'repeated') {
        feedbackKind = 'idle';
        feedback = {
          saved: 'The selected passage is already saved as a note of its own.',
          undone: 'You took the selected passage back, so it is left out.',
          moved: 'You moved the selected passage into a draft, so it is left out.',
        }[result.fate];
      } else if (result.status !== 'empty') {
        explainUnread(result.status);
      }
      // A draft without words becomes what the pencil stands for.
      if (write && !draftStarted) switchKind('note');
    } catch {
      feedbackKind = 'error';
      feedback = 'Couldn’t save the selected text. Try again, or paste it into the editor.';
    } finally {
      selectionBusy = false;
      if (feedback !== before) passageFeedback = feedback;
    }
    if (write) await setPanelOpen(true, 'Couldn’t open the note; your draft is kept.');
  }

  /** Offer Undo and Comment on the toolbar, which says when their time is over. */
  function showPassage(captureId: string | null, label: string) {
    window.clearTimeout(passageOverdue);
    passage = { captureId, label, shown: ++passagesShown };
    // A hidden toolbar may never say so.
    passageOverdue = window.setTimeout(() => void releasePassage(), 60_000);
  }

  function takePassage(): string | null {
    window.clearTimeout(passageOverdue);
    const captureId = passage?.captureId ?? null;
    passage = null;
    return captureId;
  }

  async function releasePassage() {
    const captureId = takePassage();
    // If this fails, delivery starts by itself a little later.
    if (captureId) await api.releasePassage(captureId).catch(() => undefined);
  }

  async function undoPassage() {
    const captureId = takePassage();
    if (!captureId) return;
    try {
      await api.undoPassage(captureId);
    } catch {
      feedbackKind = 'error';
      feedback = 'Couldn’t undo. The passage is still saved; you can delete it in Pandatask.';
      await setPanelOpen(true, feedback);
    }
    await refreshReceipts();
  }

  /** The passage leaves its own note for the draft, where there is room to write about it. */
  async function commentOnPassage() {
    if (selectionBlocked()) return;
    const captureId = takePassage();
    if (!captureId) return;
    if (!await addSelectionToDraft((id, revision) => api.movePassageToDraft(captureId, id, revision), 'note')) {
      // Only a passage that did not move can still be released.
      const kept = await api.releasePassage(captureId).then(() => true, () => false);
      if (kept) feedback = `${feedback} The passage stays saved as a note.`.trim();
    }
    await refreshReceipts();
  }

  /** Returns whether the draft holds the selection now. */
  async function addSelectionToDraft(read: (draftId: string, revision: number) => Promise<SelectionDraftResult>, kind: 'note' | 'task'): Promise<boolean> {
    if (selectionBlocked()) {
      forgetSelectionSource();
      return false;
    }
    selectionBusy = true;
    let added = false;
    let selectionCommandStarted = false;
    const converted = chooseKind(kind);
    try {
      if (!(await flushOrdinaryDraft()) || !(await flushAnnotationDraftBeforeCollapse())) return false;
      const result = await protectedDraft.importSelection((id, revision) => {
        selectionCommandStarted = true;
        return read(id, revision);
      });
      if (result.status === 'imported') {
        added = true;
        const alreadyPresent = result.draft.text === draft;
        const before = draft.length;
        pendingPasteCandidate = null;
        adoptDraft(result.draft);
        if (!alreadyPresent) passageStart = draft.length - draft.slice(before).trimStart().length;
        draftProtection = 'saved';
        draftSelectionSourceUnknown = result.sourceUnknown;
        feedbackKind = 'idle';
        // Whether the source is certain stands beside the source itself.
        feedback = alreadyPresent ? 'This selection is already in your draft. Review it, then save.' : 'Selected text added to your draft. Review it, then save.';
      } else if (result.status === 'empty') {
        if (converted) {
          feedbackKind = 'idle';
          feedback = 'Your draft is a task now. Choose Note to change it back.';
        }
      } else {
        explainUnread(result.status);
      }
    } catch {
      // Reconcile a possible native commit without overwriting an existing draft.
      try { adoptDraft(await protectedDraft.reload()); } catch { /* Keep the visible draft on read failure. */ }
      feedbackKind = 'error';
      feedback = 'Couldn’t add selected text safely. Your draft is kept; retry or paste into the editor.';
    } finally {
      selectionBusy = false;
      if (!selectionCommandStarted) forgetSelectionSource();
      await setPanelOpen(true, 'Couldn’t open the note; your draft is kept.');
    }
    return added;
  }

  // A small panel still shows the whole picture, so this may fail quietly.
  async function makeRoomForMarkup() {
    if (!markup) return;
    const size = markupPanelSize(markup, window.devicePixelRatio);
    await api.setPanelMarkup(true, size.width, size.height).catch(() => undefined);
  }

  async function openMarkup() {
    if (!draftScreenshot || markup || saving || selectionBusy || !draftReady || audioDecisionPending()) return;
    screenshotBusy = true;
    try {
      if (!(await flushOrdinaryDraft())) return;
      // The picture and its size come from the same record.
      const current = await protectedDraft.restore();
      const dimensions = current.screenshot?.attachment.dimensions;
      if (!dimensions) throw new Error('No screenshot to mark up.');
      markup = { png: await api.readDraftScreenshot(current.draftId, current.revision), width: dimensions.width, height: dimensions.height };
      await makeRoomForMarkup();
    } catch {
      feedbackKind = 'error';
      feedback = 'Couldn’t open the screenshot for marking up. It is still attached.';
    } finally {
      screenshotBusy = false;
    }
  }

  async function closeMarkup() {
    markup = null;
    await api.setPanelMarkup(false, 0, 0).catch(() => undefined);
    await focusDraftInput(true);
  }

  /** Put the marked picture in the place of the plain one, which is not kept. */
  async function saveMarkup(png: Uint8Array) {
    const before = draftScreenshot?.attachment.attachmentId;
    let result: OrdinaryDraft | null;
    try {
      result = await protectedDraft.mutate((id, revision) => api.replaceDraftScreenshot(id, revision, png));
    } catch (error) {
      // The picture may have been replaced before its answer was lost.
      result = await protectedDraft.reload();
      if (result.screenshot?.attachment.attachmentId === before) throw error;
    }
    if (!result) throw new Error('No marked screenshot.');
    adoptDraft(result);
    draftProtection = 'saved';
    feedbackKind = 'idle';
    feedback = 'Marks saved with the screenshot.';
    await closeMarkup();
  }

  async function takeScreenshotToMarkUp() {
    if (draftScreenshot) {
      feedbackKind = 'idle';
      feedback = `Your draft already holds a screenshot. Save the ${draftKind} first, or replace its screenshot with the camera button.`;
      await setPanelOpen(true);
      return;
    }
    await changeDraftScreenshot();
    if (!draftScreenshot) return;
    await setPanelOpen(true, 'Screenshot attached; open the panel to mark it up.');
    await openMarkup();
  }

  function validateDraft() {
    if (draft.trim() || draftTitle.trim() || (draftKind === 'note' && draftScreenshot)) return true;
    feedbackKind = 'error';
    feedback = draftKind === 'task' ? 'Give the task a name first.' : 'Add a thought first.';
    if (draftKind === 'task') titleInput?.focus();
    return false;
  }

  async function requestWindowHide() {
    if (audioBusy || screenshotBusy || audioStatus.state !== 'idle') return;
    // Do not let a close race the debounced encrypted write-draft save. The
    // screenshot intent is already durable; this protects the newest typed
    // annotation as well before the widget goes away.
    if (!(await typingIsSafe())) return;
    // Hiding is convenience-only, so a compositor/window-manager failure must
    // not rewrite a successful receipt as a failed save or resurrect a draft.
    try {
      await api.hideCaptureWindow();
      open = false;
    } catch { /* Capture stays visible and usable. */ }
  }

  function startWidgetDrag(event: PointerEvent) {
    if (event.button !== 0) return;
    if (event.target instanceof Element && event.target.closest('button, input, textarea, summary')) return;
    void api.startWidgetDrag().catch(() => undefined);
  }

  function startWidgetResize(event: PointerEvent) {
    if ((event.button !== undefined && event.button !== 0) || movingPanel) return;
    void api.startWidgetResize().catch(() => {
      feedbackKind = 'error';
      feedback = 'Couldn’t start resizing; draft kept.';
    });
  }

  async function focusDraftInput(requireNativeFocus = false) {
    await tick();
    if (!open || view !== 'write' || (requireNativeFocus && !nativeWindowFocused)) return;
    // A task starts with its name; anything else goes on where the text ends.
    if (draftKind === 'task' && !draftTitle.trim() && titleInput && !titleInput.disabled) {
      titleInput.focus();
      return;
    }
    textarea?.focus({ preventScroll: passageStart !== null });
    textarea?.setSelectionRange(draft.length, draft.length);
    // The cursor waits below the passage, but what was added must be seen.
    if (textarea && passageStart !== null) textarea.scrollTop = heightAbove(textarea, passageStart);
  }

  async function openSettingsFromToolbar() {
    if (saving || movingPanel || screenshotBusy || selectionBusy || audioDecisionPending() || lifecycleBusy) return;
    if (!(await typingIsSafe())) return;
    if (await setPanelOpen(true, 'Couldn’t open Settings; your draft is kept.', 'settings')) {
      await changeView('settings');
    }
  }

  function setPanelOpen(
    nextOpen: boolean,
    failureFeedback = nextOpen ? 'Couldn’t open the panel; draft kept.' : 'Couldn’t close the panel; draft kept.',
    targetView: 'write' | 'settings' = 'write',
  ): Promise<boolean> {
    pendingPanelMoves += 1;
    movingPanel = true;

    const operation = panelQueue.then(async () => {
      const previousOpen = open;
      const previousView = view;
      try {
        if (!nextOpen && !(await typingIsSafe())) return false;
        if (nextOpen) {
          open = true;
          view = targetView;
        }
        typingFocusUntil = nextOpen && targetView === 'write' ? Date.now() + 2_000 : 0;
        await api.setPanelOpen(nextOpen);
        open = nextOpen;
        if (!nextOpen) discardAsked = false;
        if (nextOpen && markup) await makeRoomForMarkup();
        if (nextOpen) {
          await loadPendingAppendIntents();
          await loadPendingAnnotationIntents();
          void refreshDeliveryStatus();
        }
        return true;
      } catch {
        open = previousOpen;
        view = previousView;
        if (failureFeedback) {
          feedbackKind = 'error';
          feedback = failureFeedback;
        }
        return false;
      } finally {
        pendingPanelMoves -= 1;
        movingPanel = pendingPanelMoves > 0;
        await tick();
        if (nextOpen && open && view === 'write') await focusDraftInput();
        else if (nextOpen && open && view === 'settings') settingsTab?.focus();
      }
    });
    panelQueue = operation.then(() => undefined);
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

    const submitted = currentEdit();
    // A hint only crosses the native boundary while the exact textarea value
    // produced by that one paste remains untouched. It is deliberately an
    // optional observation, never a prerequisite for a durable text save.
    const submittedPasteHint = pendingPasteHint?.postPasteDraft === submitted.text
      ? pendingPasteHint
      : undefined;
    saving = true;
    feedbackKind = 'pending';
    feedback = 'Saving locally…';

    try {
      if (draftTimer !== undefined) window.clearTimeout(draftTimer);
      const image = draftScreenshot?.attachment;
      const receipt = await protectedDraft.commit({ ...submitted, pasteHint: submittedPasteHint ?? null });
      const refused = image ? noteOversizedScreenshot(receipt.captureId, image.expectedSize, image.dimensions?.width, image.dimensions?.height) : false;
      draftProtection = 'saved';
      draftScreenshot = null;
      pasteWouldReplace = false;
      draftSelectionSource = null;
      draftSelectionSourceUnknown = false;
      void refreshDeliveryStatus();
      receipts = [receipt, ...receipts.filter((item) => item.captureId !== receipt.captureId)].slice(0, 20);
      feedbackKind = 'saved';
      if (sameContent(currentEdit(), submitted)) {
        clearDraft();
        feedback = submitted.destination === 'task' ? 'Task saved' : 'Saved';
        // A refused image needs a decision, so the panel stays for it.
        const closed = refused || await setPanelOpen(false, '');
        if (!closed) {
          feedbackKind = 'saved';
          feedback = 'Saved locally; couldn’t close the panel.';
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
    return 'Hide Capture';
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
        adoptDraft(result);
        draftProtection = 'saved';
        feedbackKind = 'idle';
        feedback = remove ? 'Image removed. Your text is kept.' : 'Screenshot attached to this draft.';
      } else {
        feedbackKind = 'idle';
        feedback = 'Screenshot cancelled. Your draft is kept.';
      }
    } catch {
      try {
        adoptDraft(await protectedDraft.reload());
      } catch { /* Keep the visible composing state if protection cannot be read. */ }
      feedbackKind = 'error';
      feedback = 'Couldn’t finish changing the screenshot. The protected draft is kept; review it and retry.';
    } finally {
      screenshotBusy = false;
      await focusDraftInput(true);
    }
  }

  async function askToDiscard() {
    discardAsked = true;
    await tick();
    // Enter must not throw the words away, so the safe answer has the focus.
    keepDraftButton?.focus();
  }

  function keepDraftOnEscape(event: KeyboardEvent) {
    if (event.key !== 'Escape') return;
    event.preventDefault();
    keepDraft();
  }

  function keepDraft() {
    discardAsked = false;
    void focusDraftInput();
  }

  async function discardDraft() {
    discardAsked = false;
    if (saving || screenshotBusy || selectionBusy || !draftReady || audioDecisionPending()) return;
    const [kind, asked] = [draftKind, currentEdit()];
    screenshotBusy = true;
    // Text sent from Pandatask waits its turn, so it is never thrown away unseen.
    const operation = appendIntentLoadQueue.then(async () => {
      if (!sameContent(currentEdit(), asked)) {
        feedbackKind = 'idle';
        feedback = 'New text arrived, so nothing was discarded.';
        return;
      }
      if (draftTimer !== undefined) { window.clearTimeout(draftTimer); draftTimer = undefined; }
      try {
        const next = await protectedDraft.discard();
        adoptDraft(next);
        draftProtection = 'saved';
        feedbackKind = 'idle';
        feedback = kind === 'task' ? 'Task discarded.' : 'Note discarded.';
      } catch {
        // The newest words may not be stored yet, and "still here" has to be true.
        if (!(await flushOrdinaryDraft())) return;
        feedbackKind = 'error';
        feedback = 'Couldn’t discard the draft. It is still here.';
      }
    });
    appendIntentLoadQueue = operation;
    await operation;
    screenshotBusy = false;
    await focusDraftInput(true);
  }

  /** Attaches the clipboard's image after a paste. The native side says whether there is one. */
  async function pasteImage(replace = false) {
    pasteWouldReplace = false;
    if (screenshotBusy || saving || selectionBusy || !draftReady) return;
    if (audioStatus.state !== 'idle') {
      feedbackKind = 'error';
      feedback = 'Finish the voice note before pasting an image.';
      return;
    }
    // Busy from the start: typing or saving during the flush would be overtaken.
    screenshotBusy = true;
    let occupied = false;
    try {
      if (!(await flushOrdinaryDraft())) return;
      const attached = await protectedDraft.mutate(async (id, revision) => {
        const pasted = await api.pasteImageIntoDraft(id, revision, replace);
        occupied = pasted.status === 'occupied';
        return pasted.status === 'attached' ? pasted.draft : null;
      });
      if (attached) {
        adoptDraft(attached);
        draftProtection = 'saved';
        feedbackKind = 'idle';
        feedback = 'Image attached to this draft.';
      } else if (occupied) pasteWouldReplace = true;
      else if (replace) {
        feedbackKind = 'idle';
        feedback = 'The clipboard no longer holds an image. Nothing was replaced.';
      }
    } catch {
      try {
        adoptDraft(await protectedDraft.reload());
      } catch { /* Keep the visible composing state if protection cannot be read. */ }
      feedbackKind = 'error';
      feedback = 'Couldn’t attach the pasted image. Your draft is kept.';
    } finally {
      screenshotBusy = false;
      await focusDraftInput(true);
    }
  }

  function noteOversizedScreenshot(captureId: string, bytes: number, width?: number, height?: number): boolean {
    const refused = Boolean(deliveryStatus.activeProfile) && tooLargeToSend(bytes, width, height);
    oversizedScreenshot = refused ? { captureId, bytes } : null;
    return refused;
  }

  async function shrinkOversizedScreenshot() {
    const captureId = oversizedScreenshot?.captureId;
    if (!captureId) return;
    await changeView('recent');
    if (view !== 'recent') return;
    oversizedScreenshot = null;
    await createUploadCopy(captureId);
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
      // A plain screenshot leaves the panel as it was. A paired one opens it, so
      // that its already durable intent can be completed or discarded.
      const refused = noteOversizedScreenshot(result.captureId, result.bytes, result.width, result.height);
      if (refused && !result.annotationIntent) await setPanelOpen(true, 'Screenshot saved; open the panel to make a copy small enough to send.');
      if (result.annotationIntent) {
        await setPanelOpen(true, 'Screenshot saved; open the panel to finish its annotation.');
        await tick();
        document.querySelector<HTMLTextAreaElement>('#annotation-text')?.focus();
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
    const format = formatForKeys(event);
    if (format) {
      event.preventDefault();
      formatDraft(format);
      return;
    }
    if (event.key === 'Enter' && !event.shiftKey) {
      event.preventDefault();
      void save();
    } else if (event.key === 'Enter' && draftFormatted && textarea) {
      const edit = continueLine(textarea.value, textarea.selectionStart, textarea.selectionEnd);
      if (edit) {
        event.preventDefault();
        editDraft(edit);
      }
    }
    if (event.key === 'Escape' && !draft && !draftTitle) {
      event.preventDefault();
      void setPanelOpen(false);
    }
  }

  /** WebKitGTK remembers typing but gives no keys to take it back. */
  function undoTyping(event: KeyboardEvent) {
    if (!(event.target instanceof HTMLTextAreaElement || event.target instanceof HTMLInputElement)) return;
    if (!(event.ctrlKey || event.metaKey) || event.altKey || event.isComposing) return;
    const key = letterOf(event);
    if (key !== 'z' && (key !== 'y' || event.shiftKey)) return;
    event.preventDefault();
    document.execCommand?.(key === 'y' || event.shiftKey ? 'redo' : 'undo');
  }

  function toggleFormatting() {
    draftFormatted = !draftFormatted;
    scheduleOrdinaryDraft();
    textarea?.focus();
  }

  function formatDraft(format: Format) {
    if (!textarea || !draftReady || screenshotBusy) return;
    draftFormatted = true;
    editDraft(applyFormat(format, textarea.value, textarea.selectionStart, textarea.selectionEnd));
    scheduleOrdinaryDraft();
  }

  /** Goes through the browser's own editing, so that undo takes it back like typing. */
  function editDraft({ from, to, insert, selectionStart, selectionEnd }: TextEdit) {
    if (!textarea) return;
    textarea.focus();
    textarea.setSelectionRange(from, to);
    if (from !== to || insert) {
      const before = textarea.value;
      const wanted = before.slice(0, from) + insert + before.slice(to);
      document.execCommand?.(insert ? 'insertText' : 'delete', false, insert);
      if (textarea.value !== wanted) {
        textarea.value = wanted;
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
      }
    }
    textarea.setSelectionRange(selectionStart, selectionEnd);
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
    // Without text there is nothing for the editor to insert, but there may be an image.
    if (!pastedFragment) {
      event.preventDefault();
      void pasteImage();
      return;
    }
    if (utf8Bytes(pastedFragment) > MAX_CAPTURE_BYTES) return;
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

  function handleTitleKeydown(event: KeyboardEvent) {
    if (event.isComposing || event.keyCode === 229) return;
    if (event.key === 'Enter') {
      event.preventDefault();
      // The name can be a whole task. A note's title is only its beginning.
      if (draftKind === 'task' || draft.trim()) void save();
      else textarea?.focus();
    }
    if (event.key === 'Escape' && !draft && !draftTitle) {
      event.preventDefault();
      void setPanelOpen(false);
    }
  }

  function handleTitleInput() {
    if (feedbackKind === 'error') { feedbackKind = 'idle'; feedback = ''; }
    scheduleOrdinaryDraft();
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
    const saved = new Date(receipt.createdAtMs);
    const day = saved.toDateString() === new Date().toDateString() ? {} : { day: 'numeric', month: 'short' } as const;
    return new Intl.DateTimeFormat(undefined, { ...day, hour: 'numeric', minute: '2-digit' }).format(saved);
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

    if (!(await typingIsSafe())) return;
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

    if (!(await typingIsSafe())) return;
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
          adoptDraft(await protectedDraft.reload());
          draftReady = true;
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

<svelte:window onkeydowncapture={undoTyping} />

<main class="expanded" inert={lifecycleBusy || selectionBusy} aria-label="Pandatask Capture panel">
  <header class="window-bar" aria-label="Capture window controls" role="toolbar" tabindex="-1" onpointerdown={startWidgetDrag}>
    <div class="drag-region" data-tauri-drag-region>
      <span class="window-title">{markup ? 'Mark up screenshot' : 'Quick capture'}</span>
    </div>
    <div class="icon-rail" aria-label="Panel controls">
      <button
        class="icon-button"
        type="button"
        onclick={() => void setPanelOpen(false)}
        disabled={movingPanel}
        aria-label="Close panel"
        title="Close. Drafts are kept."
      >
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18" /></svg>
      </button>
    </div>
  </header>

  {#if markup}
    <Markup {...markup} onsave={saveMarkup} onback={() => void closeMarkup()} />
  {/if}
  <nav class="capture-views" aria-label="Capture views" hidden={markup !== null}>
    <button type="button" disabled={audioDecisionPending() || connectionBusy || recoveryBusy !== null || lifecycleBusy} aria-current={view === 'write' ? 'page' : undefined} onclick={() => void changeView('write')}>Write</button>
    <button type="button" disabled={audioDecisionPending() || connectionBusy || recoveryBusy !== null || lifecycleBusy} aria-current={view === 'recent' ? 'page' : undefined} onclick={() => void changeView('recent')}>Recent</button>
    <button bind:this={settingsTab} type="button" disabled={audioDecisionPending() || connectionBusy || recoveryBusy !== null || lifecycleBusy} aria-current={view === 'settings' ? 'page' : undefined} onclick={() => void changeView('settings')}>Settings</button>
  </nav>
  <div class="expanded-content" hidden={markup !== null}>
    {#if deliveryStatus.recoveryProfile}<p class="inline-status recovery-profile">Recovery vault · {deliveryStatus.recoveryProfile.slice(0, 8)} · reopen using the recovery launcher</p>{/if}

  {#if oversizedScreenshot && !annotationIntent && view === 'write'}
    <div class="capture-question" role="group" aria-label="Screenshot too large to send">
      <span>That screenshot is saved here, but at {formatBytes(oversizedScreenshot.bytes)} it is too large to send to Pandatask.</span>
      <button type="button" onclick={() => void shrinkOversizedScreenshot()} disabled={recentBusy || audioDecisionPending()}>Make a smaller copy</button>
      <button type="button" onclick={() => { oversizedScreenshot = null; }}>Keep it here</button>
    </div>
  {/if}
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
    <div class="capture-heading">
      <div class="capture-kind" role="group" aria-label="What to capture">
        <button type="button" aria-pressed={draftKind === 'note'} onclick={() => switchKind('note')} disabled={!draftReady || saving || screenshotBusy}>Note</button>
        <button type="button" aria-pressed={draftKind === 'task'} onclick={() => switchKind('task')} disabled={!draftReady || saving || screenshotBusy} title="Goes to your Inbox in Pandatask">Task</button>
      </div>
      <input
        id="capture-title"
        type="text"
        disabled={!draftReady || screenshotBusy}
        bind:this={titleInput}
        bind:value={draftTitle}
        oninput={handleTitleInput}
        onkeydown={handleTitleKeydown}
        autocomplete="off"
        maxlength="255"
        aria-label={draftKind === 'task' ? 'Task name' : 'Title (optional)'}
        placeholder={draftKind === 'task' ? 'Task name' : 'Title (optional)'}
      />
    </div>
    <label class="sr-only" for="capture-text">{draftKind === 'task' ? 'Task details' : 'What do you want to remember?'}</label>
    <div class="composer">
      {#if draftFormatted}
        <div class="formatting" role="group" aria-label="Formatting">
          {#each FORMATS as { format, label, keys, path } (format)}
            <button type="button" onclick={() => formatDraft(format)} onpointerdown={(event) => event.preventDefault()} disabled={!draftReady || screenshotBusy} aria-label={label} aria-keyshortcuts={keys.replace('Ctrl', 'Control')} title={`${label} (${keys})`}>
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d={path} /></svg>
            </button>
          {/each}
        </div>
      {/if}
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
        placeholder={draftKind === 'task' ? 'Details (optional)' : 'Type it before it evaporates…'}
        rows="2"
      ></textarea>
      {#if draftScreenshot}
        <div class="draft-attachment" aria-label="Attached image">
          <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 5h16v14H4zM4 16l5-5 4 4 3-3 4 4M16 9h.01" /></svg>
          <span><strong>Image attached</strong><small>{draftScreenshot.attachment.dimensions?.width} × {draftScreenshot.attachment.dimensions?.height} · saves with this {draftKind}</small></span>
          <button type="button" class="draft-attachment-markup" onclick={() => void openMarkup()} disabled={saving || audioDecisionPending()} title="Add arrows, boxes, words or a blur">Mark up</button>
          <button type="button" onclick={() => void changeDraftScreenshot(true)} disabled={saving || screenshotBusy} aria-label="Remove attached image" title="Remove image">×</button>
        </div>
        {#if pasteWouldReplace}
          <div class="capture-question" role="group" aria-label="Replace the attached image?">
            <span>A draft holds one image. Replace the attached one with the image on the clipboard?</span>
            <button type="button" onclick={() => void pasteImage(true)}>Replace</button>
            <button type="button" onclick={() => { pasteWouldReplace = false; void focusDraftInput(); }}>Keep</button>
          </div>
        {/if}
        {#if tooLargeToSend(draftScreenshot.attachment.expectedSize, draftScreenshot.attachment.dimensions?.width, draftScreenshot.attachment.dimensions?.height) && deliveryStatus.activeProfile}
          <p class="capture-question">This image is too large to send. After you save, Capture offers a smaller copy.</p>
        {/if}
      {/if}
      {#if discardAsked && draftStarted}
      <div class="composer-actions" role="group" aria-label={`Discard this ${draftKind}?`}>
        <span class="discard-question">Discard this {draftKind}{draftScreenshot ? ' and its image' : ''}?</span>
        <button type="button" class="discard-button discard-button--sure" onkeydown={keepDraftOnEscape} onclick={() => void discardDraft()} disabled={saving || screenshotBusy}>Discard</button>
        <button type="button" class="discard-button" bind:this={keepDraftButton} onkeydown={keepDraftOnEscape} onclick={keepDraft}>Keep</button>
      </div>
      {:else}
      <div class="composer-actions">
        <div class="composer-tools">
          <button type="button" class="toolbar-button" onclick={() => void changeDraftScreenshot()} disabled={saving || !draftReady || screenshotBusy || audioBusy || movingPanel || audioStatus.state !== 'idle'} aria-label={draftScreenshot ? 'Replace draft screenshot' : `Attach screenshot to ${draftKind}`} title={draftScreenshot ? 'Replace attached screenshot' : `Attach screenshot to this ${draftKind}`}>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 7h3l1.5-2h5L16 7h3v11H5zM12 10a3 3 0 1 0 0 6 3 3 0 0 0 0-6Z" /></svg>
          </button>
          <!-- A voice note is saved on its own, so a task does not offer one. -->
          {#if draftKind === 'note' || audioStatus.state !== 'idle'}
          <button type="button" class="toolbar-button" class:toolbar-button--recording={audioStatus.state === 'recording'} onclick={() => void toggleAudio()} disabled={audioBusy || screenshotBusy} aria-label={audioLabel()} aria-pressed={audioStatus.state !== 'idle'} title={audioLabel()}>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4a3 3 0 0 0-3 3v5a3 3 0 0 0 6 0V7a3 3 0 0 0-3-3Zm-6 7a6 6 0 0 0 12 0M12 17v3m-4 0h8" /></svg>
          </button>
          {/if}
          <button type="button" class="toolbar-button format-toggle" onclick={toggleFormatting} disabled={!draftReady || screenshotBusy} aria-label="Formatting" aria-pressed={draftFormatted} title={draftFormatted ? 'Formatting is on: Pandatask shows these signs as formatting. Press to send them as plain text' : 'Turn on formatting: bold, italic, links, lists and quotes'}>
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 18 8 6l5 12M5 14h6M20 12v6M20 15a2.8 2.8 0 1 1-5.6 0 2.8 2.8 0 0 1 5.6 0Z" /></svg>
          </button>
        </div>
      {#if draftStarted}
        <button class="discard-button" type="button" onclick={() => void askToDiscard()} disabled={saving || screenshotBusy || !draftReady || audioDecisionPending()} aria-label={`Discard this ${draftKind}`}>Discard</button>
      {/if}
      <button class="save-button" type="submit" disabled={saving || screenshotBusy || !draftReady} aria-busy={saving} aria-label="Save capture" title="Save capture">
        {#if saving}
          <span class="saving-dot" aria-hidden="true"></span>
          <span class="sr-only">Saving capture</span>
        {:else}
          <span>{draftKind === 'task' ? 'Add task' : 'Save note'}</span>
        {/if}
      </button>
      </div>
      {/if}
    </div>
    <div class="capture-meta">
      <p id="capture-help" class="keyboard-hint"><kbd>Enter</kbd> saves · <kbd>Shift + Enter</kbd> new line<span class="sr-only">. Escape closes the panel when the capture is empty.</span></p>
      {#if pasteHintSummary()}
        <p class="capture-paste-hint" role="note">Paste includes {pasteHintSummary()}. These unverified hints are not the source.</p>
      {/if}
      {#if draftSelectionSource}
        <p class="capture-selection-hint">Source: {draftSelectionSource.label}{draftSelectionSource.unverified ? ' (unverified)' : ''}</p>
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
          {#each recentGroups as group (group.key)}
          {#if group.title}<h3 class="receipt-source" title={group.title}>{group.title}</h3>{/if}
          <ol class="receipts" class:receipts--together={group.title} aria-label={group.title}>
            {#each group.receipts as receipt (receipt.captureId)}
              <li>
                <button class="receipt-open" type="button" onclick={() => void selectRecent(receipt.captureId)} aria-expanded={selectedCaptureId === receipt.captureId}>
                  {#if summaries.has(receipt.captureId)}<span class="receipt-beginning">{summaries.get(receipt.captureId)?.beginning ?? 'Picture or voice note'}</span>{/if}
                  <span class="receipt-state">Saved at {receiptTimestamp(receipt)} · {destinationLabel(receipt.captureId)}</span>
                </button>
                {#if selectedCaptureId === receipt.captureId}
                  <div class="capture-preview">
                    {#if selectedCapture}
                      {#if selectedCapture.destination === 'task'}<p class="asset-caption">Task for your Inbox</p>{/if}
                      {#if selectedCapture.title}<p class="capture-title">{selectedCapture.title}</p>{/if}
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
          {/each}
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
            <span>Remember panel size</span>
          </label>
          <label class="preference-field">
            <span>Name of this computer</span>
            <input
              type="text"
              value={preferences.clientName ?? ''}
              onchange={(event) => void updatePreferences({ clientName: event.currentTarget.value.trim() })}
              disabled={preferencesBusy}
              autocomplete="off"
              maxlength="64"
              placeholder="As the system calls it"
            />
            <small>Sent with each new capture, so you can tell your computers apart in Pandatask.</small>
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
          <button type="button" class="delivery-action" onclick={() => void api.configureShortcuts().then(refreshShortcutStatus).catch(() => undefined)} aria-label="Configure shortcuts">Configure</button>
        {/if}
        {#if shortcutStatus?.backend === 'portal'}
          <button type="button" class="delivery-action delivery-action--quiet" onclick={() => void api.retryShortcuts().then(refreshShortcutStatus).catch(() => undefined)} aria-label="Reconnect shortcuts">Reconnect</button>
          <button type="button" class="delivery-action delivery-action--quiet" onclick={() => void api.cancelShortcuts().then(refreshShortcutStatus).catch(() => undefined)} aria-label="Cancel shortcuts">Cancel</button>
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
      disabled={movingPanel}
      aria-label="Resize panel"
      title="Resize panel"
    >
      <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m8 16 8-8M12 20 20 12" /></svg>
      <span class="sr-only">Drag to resize the panel</span>
    </button>
</main>
{#if lifecycleBusy}<p class="lifecycle-progress" role="status">Protecting the draft and finishing the active request…</p>{/if}
