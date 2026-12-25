type DeliveryState = 'pending' | 'sending' | 'sent' | 'failed' | 'unsupported_pending';

export interface ConnectionProfile {
  profileId: string;
  restRoot: string;
  actorUserId: number;
  username: string;
}

export interface DeliveryStatus {
  state: 'unpaired' | 'paired';
  recoveryProfile?: string | null;
  baseUrl?: string | null;
  activeProfile?: ConnectionProfile | null;
  profiles: ConnectionProfile[];
  pendingCount: number;
  unassignedCount: number;
  attentionCount: number;
  acceptedCount: number;
  unsupportedCount: number;
}

export type CaptureDestinationKind = 'task';
/** Plain text is never named. */
export type CaptureTextFormat = 'markdown';

export interface CaptureDestination {
  captureId: string;
  profileId: string | null;
  state: 'protected_local' | 'queued' | 'uploading' | 'accepted' | 'needs_attention';
  errorCode: string | null;
  noteId: number | null;
  noteVersion: number | null;
  taskId: number | null;
  requestDigest: string | null;
  nextRetryAtMs: number | null;
}

export interface CaptureStorageStatus {
  databaseBytes: number;
  encryptedMediaBytes: number;
  originalMediaBytes: number;
  retainedAudioBytes: number;
}

interface AttachmentDescriptor {
  attachmentId: string;
  role: 'audio' | 'screenshot' | 'source_file' | 'thumbnail' | 'other';
  mediaType: string;
  expectedSize: number;
  sha256: string;
  filename?: string;
  dimensions?: { width: number; height: number };
  durationMs?: number;
}

export interface CaptureReceipt {
  captureId: string;
  createdAtMs: number;
  deliveryState: DeliveryState;
  idempotencyKey: string;
}

/** What a saved capture is about, for the list of recent ones. */
export interface CaptureSummary {
  captureId: string;
  /** Its title or how its text begins; null for a picture without words. */
  beginning: string | null;
  /** Captures with the same key are from the same page or document. */
  source: { key: string; title: string } | null;
}

export interface DecryptedCapture extends CaptureReceipt {
  text: string;
  title?: string | null;
  destination?: CaptureDestinationKind | null;
  clientName?: string | null;
  contentFormat?: CaptureTextFormat | null;
  browserSelection?: BrowserSelectionCapture;
  sourceObservation?: SourceObservationCapture;
  attachmentCapture?: { kind: string; attachments: AttachmentDescriptor[] };
}

interface BrowserSelectionCapture {
  action: 'save_selection' | 'append_to_draft';
  selectionText: string;
  quotePrefix?: string;
  quoteSuffix?: string;
  pageUrl?: string;
  title?: string;
  frameUrl?: string;
  producer: 'chrome' | 'firefox';
  extensionId: string;
  method: 'webextension_context_menu';
}

export interface PendingAppendIntent {
  captureId: string;
  text: string;
}

// Retained for decoding historical desktop/browser source observations. The
// desktop editor no longer exposes a direct clipboard command.
type SourceCaptureAction = 'save' | 'append_to_draft';

interface SourceObservationCapture {
  action: SourceCaptureAction;
  source: {
    method: 'desktop_clipboard' | 'desktop_accessibility_selection' | 'desktop_primary_selection';
    observedAtMs: number;
    availability: 'available';
    confidence: 'exact' | 'low';
    quote?: { exact: string };
    producer: {
      kind: 'desktop';
      // 'compass-desktop' is the legacy producer identity in imported
      // observations; new producers use 'pandatask-capture'.
      identity: 'compass-desktop' | 'pandatask-capture';
      version: string;
    };
    /**
     * Explicit accessibility name, or foreground app observed by the native
     * compositor fallback. Primary-selection context has low confidence.
     */
    application?: string;
    window?: string;
    title?: string;
    url?: string;
    fileLocator?: string;
  };
}

export type QuickCaptureRequest = { kind: 'open' } | { kind: 'selection'; requestId: string } | null;

export type SelectionDraftResult =
  | { status: 'imported'; draft: OrdinaryDraft; primary: boolean; sourceUnknown: boolean }
  | { status: 'unavailable' | 'empty' | 'oversize' | 'secure' | 'changed' };

export type PassageResult =
  | { status: 'saved'; captureId: string; sourceUnknown: boolean }
  /** `moved`: into the draft, which may have been saved or discarded since. */
  | { status: 'repeated'; fate: 'saved' | 'undone' | 'moved' }
  | { status: 'unavailable' | 'empty' | 'oversize' | 'secure' | 'changed' };

export interface DeleteReceipt {
  captureId: string;
  deletedAtMs: number;
}

export interface RecoveryExportReceipt {
  cancelled: boolean;
  captureCount: number;
  partCount?: number;
}

export interface RecoveryImportReceipt {
  cancelled: boolean;
  importedCount: number;
  skippedCount: number;
  completedParts?: number;
  totalParts?: number;
  complete?: boolean;
  draftRestored?: boolean;
  draftConflict?: boolean;
  errorCode?: string | null;
}

type AudioRecordingState = 'idle' | 'recording' | 'stopped_with_warning' | 'finalizing';
type AudioSaveState = 'saved' | 'repair_pending';
export type AnnotationIntentMode = 'write' | 'speak';

export interface PendingAnnotationIntent {
  parentCaptureId: string;
  intentId: string;
  mode: AnnotationIntentMode;
  draft?: string;
}

interface CreatedAnnotationIntent {
  parentCaptureId: string;
  intentId: string;
  mode: AnnotationIntentMode;
}

export interface AudioRecordingStatus {
  state: AudioRecordingState;
  elapsedMs: number;
  sampleRateHz?: number;
  warning?: string;
}

export interface AudioCaptureReceipt {
  captureId: string;
  durationMs: number;
  bytes: number;
  warning?: string;
  state: AudioSaveState;
}

/** Non-secret Rust-owned presentation choices only. */
export interface CapturePreferences {
  version: number;
  alwaysOnTop: boolean;
  startHiddenWhenAutostarted: boolean;
  rememberExpandedSize: boolean;
  expandedWidth: number;
  expandedHeight: number;
  clientName?: string;
}

export interface CapturePreferencesUpdate {
  alwaysOnTop?: boolean;
  startHiddenWhenAutostarted?: boolean;
  rememberExpandedSize?: boolean;
  clientName?: string;
}

interface ReleaseOperation {
  kind: string;
  fromVersion: string;
  toVersion: string;
}

export interface ReleaseStatus {
  managed: boolean;
  runningVersion: string;
  currentVersion?: string;
  previousVersion?: string;
  rollbackAvailable: boolean;
  lastOperation?: ReleaseOperation;
}

export interface UpdateCheck {
  available: boolean;
  version: string;
  notes: string;
  reviewFingerprint: string;
}

export interface ReleaseAction {
  restartRequired: boolean;
}

export type ScreenshotCaptureResult =
  | { status: 'cancelled' }
  | {
      status: 'saved';
      captureId: string;
      bytes: number;
      width: number;
      height: number;
      state: AudioSaveState;
      annotationIntent?: CreatedAnnotationIntent;
    };

/** What the toolbar can ask the panel to do. */
export type ToolbarAction =
  | 'write'
  | 'task'
  | 'settings'
  | 'problem'
  | 'screenshot'
  | 'screenshot-write'
  | 'screenshot-speak'
  | 'screenshot-markup'
  | 'audio'
  | 'discard-audio'
  | 'passage-undo'
  | 'passage-comment'
  | 'passage-done'
  | 'hide';

/** What the panel tells the toolbar to show: labels and status, never captured text. */
export interface ToolbarState {
  ready: boolean;
  busy: boolean;
  selecting: boolean;
  screenshotBusy: boolean;
  screenshotFailed: boolean;
  audioBusy: boolean;
  audioState: AudioRecordingStatus['state'];
  audioElapsed: string;
  audioLabel: string;
  hideLabel: string;
  canHide: boolean;
  canOpenSettings: boolean;
  problem: string | null;
  passage: ToolbarPassage | null;
}

/** A passage that was just saved, and what can still be done with it. */
interface ToolbarPassage {
  /** Changes with every passage, so that each is shown for its full time. */
  shown: number;
  label: string;
  /** What the button beside Undo says, or neither button. */
  comment: string | null;
}

/** The toolbar's window may call these commands and no others. */
export interface ToolbarApi {
  startWidgetDrag(): Promise<void>;
  setToolbarMenu(open: boolean): Promise<void>;
  /** How far the visible part of the toolbar goes, and to which side. The rest takes no clicks. */
  setToolbarReach(width: number, left: boolean): Promise<void>;
  /** `passage` is the number of the one on show, so that a late press never reaches the next. */
  requestPanelAction(action: ToolbarAction, passage?: number): Promise<void>;
  getToolbarState(): Promise<ToolbarState | null>;
  onToolbarState(handler: (state: ToolbarState) => void): Promise<() => void>;
  /** Whether the pointer is over the visible part. */
  onToolbarPointer(handler: (over: boolean) => void): Promise<() => void>;
  /** Whether the buttons have to unfold to the left where the toolbar stands now. */
  onToolbarSide(handler: (left: boolean) => void): Promise<() => void>;
}

export interface CaptureApi {
  forgetSelectionSource(): Promise<void>;
  captureSelectionForNote(draftId: string, expectedRevision: number): Promise<SelectionDraftResult>;
  /** Saves the selection as a note of its own. Its delivery waits until it is released. */
  savePassage(requestId?: string): Promise<PassageResult>;
  releasePassage(captureId: string): Promise<void>;
  undoPassage(captureId: string): Promise<void>;
  movePassageToDraft(captureId: string, draftId: string, expectedRevision: number): Promise<SelectionDraftResult>;
  loadOrdinaryDraft(): Promise<OrdinaryDraft>;
  attachScreenshotToDraft(draftId: string, expectedRevision: number): Promise<{ status: 'cancelled' } | { status: 'attached'; draft: OrdinaryDraft }>;
  pasteImageIntoDraft(draftId: string, expectedRevision: number, replace: boolean): Promise<{ status: 'empty' | 'occupied' } | { status: 'attached'; draft: OrdinaryDraft }>;
  removeDraftScreenshot(draftId: string, expectedRevision: number): Promise<OrdinaryDraft>;
  /** Throws away the whole draft or nothing, and returns the empty next one. */
  discardOrdinaryDraft(draftId: string, expectedRevision: number): Promise<OrdinaryDraft>;
  /** The draft's plain picture, for the markup editor. */
  readDraftScreenshot(draftId: string, expectedRevision: number): Promise<ArrayBuffer>;
  /** Put a marked picture in its place; the plain one is deleted. */
  replaceDraftScreenshot(draftId: string, expectedRevision: number, png: Uint8Array): Promise<OrdinaryDraft>;
  updateOrdinaryDraft(draftId: string, expectedRevision: number, text: string, pasteHint: PasteHint | null, title?: string | null, destination?: CaptureDestinationKind | null, contentFormat?: CaptureTextFormat | null): Promise<OrdinaryDraft>;
  commitOrdinaryDraft(draftId: string, expectedRevision: number): Promise<{ receipt: CaptureReceipt; draft: OrdinaryDraft }>;
  getShortcutStatus(): Promise<ShortcutStatus>;
  retryShortcuts(): Promise<void>;
  cancelShortcuts(): Promise<void>;
  configureShortcuts(): Promise<void>;
  onLifecycleRequest(handler: (kind: 'hide' | 'quit' | 'close') => void): Promise<() => void>;
  completeExit(): Promise<void>;
  saveTextCapture(text: string, pasteHint?: PasteHint): Promise<CaptureReceipt>;
  listCaptureReceipts(limit: number): Promise<CaptureReceipt[]>;
  listCaptureSummaries(captureIds: string[]): Promise<CaptureSummary[]>;
  listPendingAppendIntents(): Promise<PendingAppendIntent[]>;
  acknowledgeAppendIntent(captureId: string): Promise<void>;
  getCapture(captureId: string): Promise<DecryptedCapture>;
  deleteCapture(captureId: string): Promise<DeleteReceipt>;
  exportRecovery(passphrase: string): Promise<RecoveryExportReceipt>;
  importRecovery(passphrase: string): Promise<RecoveryImportReceipt>;
  connectPandatask(restRoot: string, username: string, password: string): Promise<ConnectionProfile>;
  selectCaptureProfile(profileId: string | null): Promise<DeliveryStatus>;
  listCaptureDestinations(limit: number): Promise<CaptureDestination[]>;
  assignCaptureProfile(captureId: string, profileId: string): Promise<void>;
  createScreenshotUploadCopy(captureId: string): Promise<CaptureReceipt>;
  getCaptureStorageStatus(): Promise<CaptureStorageStatus>;
  removeAcceptedLocalCapture(captureId: string): Promise<DeleteReceipt>;
  openCaptureNote(captureId: string): Promise<void>;
  getDeliveryStatus(): Promise<DeliveryStatus>;
  retryDelivery(): Promise<DeliveryStatus>;
  showCaptureWindow(): Promise<void>;
  hideCaptureWindow(): Promise<void>;
  consumeQuickCaptureRequest(): Promise<QuickCaptureRequest>;
  onOpenQuickCapture(handler: () => void): Promise<() => void>;
  onWindowFocusChanged(handler: (focused: boolean) => void): Promise<() => void>;
  startWidgetDrag(): Promise<void>;
  startWidgetResize(): Promise<void>;
  setPanelOpen(open: boolean): Promise<void>;
  /** Make room for the markup editor, or go back to the remembered size. */
  setPanelMarkup(open: boolean, width: number, height: number): Promise<void>;
  publishToolbarState(toolbar: ToolbarState): Promise<void>;
  onToolbarAction(handler: (action: ToolbarAction, passage?: number) => void): Promise<() => void>;
  getCapturePreferences(): Promise<CapturePreferences>;
  updateCapturePreferences(update: CapturePreferencesUpdate): Promise<CapturePreferences>;
  getReleaseStatus(): Promise<ReleaseStatus>;
  checkForReleaseUpdate(): Promise<UpdateCheck>;
  applyReleaseUpdate(): Promise<ReleaseAction>;
  rollbackRelease(): Promise<ReleaseAction>;
  onTrayQuitBlocked(handler: () => void): Promise<() => void>;
  startAudioCapture(): Promise<AudioRecordingStatus>;
  stopAudioCapture(): Promise<AudioCaptureReceipt>;
  cancelAudioCapture(): Promise<boolean>;
  getAudioRecordingStatus(): Promise<AudioRecordingStatus>;
  takeScreenshot(): Promise<ScreenshotCaptureResult>;
  takeScreenshotWithAnnotation(mode: AnnotationIntentMode): Promise<ScreenshotCaptureResult>;
  saveAnnotationText(parentCaptureId: string, text: string): Promise<CaptureReceipt>;
  updateAnnotationDraft(parentCaptureId: string, draft: string): Promise<void>;
  listPendingAnnotationIntents(): Promise<PendingAnnotationIntent[]>;
  discardAnnotationIntent(parentCaptureId: string): Promise<void>;
  stopAudioCaptureForAnnotation(parentCaptureId: string): Promise<AudioCaptureReceipt>;
}

export interface OrdinaryDraft {
  draftId: string;
  revision: number;
  text: string;
  title?: string | null;
  destination?: CaptureDestinationKind | null;
  contentFormat?: CaptureTextFormat | null;
  pasteHint: PasteHint | null;
  selectionSource?: SourceObservationCapture | null;
  screenshot?: { captureId: string; attachment: AttachmentDescriptor } | null;
}

export interface ShortcutStatus {
  backend: 'portal' | 'x11' | 'unsupported';
  state: 'connecting' | 'permission_pending' | 'ready' | 'partial' | 'denied' | 'unavailable' | 'session_lost' | 'cancelled';
  portalVersion: number | null;
  openLabel: string | null;
  selectionLabel: string | null;
  selectionAlternateLabel?: string | null;
  canConfigure: boolean;
}

/**
 * Session-local evidence observed during the browser's own paste event. It is
 * deliberately not clipboard provenance: neither the clipboard protocol nor
 * Wayland attests which application supplied it. The Rust boundary rechecks
 * every field before encrypting the small, optional observation.
 */
export interface PasteHint {
  pastedFragment: string;
  postPasteDraft: string;
  pasteContext: PasteContext;
}

export interface PasteContext {
  offeredFormats: Array<'text/plain' | 'text/html' | 'text/uri-list' | 'Files'>;
  clipboardReportedUris?: string[];
  htmlContentLinks?: string[];
  files?: PasteFileMetadata[];
}

interface PasteFileMetadata {
  name: string;
  mediaType: string;
  size: number;
  lastModified: number;
}
