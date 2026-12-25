import { invoke } from '@tauri-apps/api/core';
import { listen } from '@tauri-apps/api/event';
import { getCurrentWindow } from '@tauri-apps/api/window';

import type {
  CaptureApi,
  ConnectionProfile,
  CaptureDestination,
  CaptureStorageStatus,
  CaptureReceipt,
  CaptureSummary,
  DecryptedCapture,
  DeleteReceipt,
  DeliveryStatus,
  PendingAppendIntent,
  PendingAnnotationIntent,
  RecoveryExportReceipt,
  RecoveryImportReceipt,
  AudioCaptureReceipt,
  AudioRecordingStatus,
  ScreenshotCaptureResult,
  AnnotationIntentMode,
  QuickCaptureRequest,
  CapturePreferences,
  ReleaseAction,
  ReleaseStatus,
  UpdateCheck,
  OrdinaryDraft,
  ShortcutStatus,
  PassageResult,
  SelectionDraftResult,
  ToolbarAction,
} from './types';

export const tauriCaptureApi: CaptureApi = {
  forgetSelectionSource: () => invoke<void>('forget_selection_source'),
  captureSelectionForNote: (draftId, expectedRevision) => invoke<SelectionDraftResult>('capture_selection_for_note', { draftId, expectedRevision }),
  savePassage: (requestId) => invoke<PassageResult>('save_passage', { requestId: requestId ?? null }),
  releasePassage: (captureId) => invoke<void>('release_passage', { captureId }),
  undoPassage: (captureId) => invoke<void>('undo_passage', { captureId }),
  movePassageToDraft: (captureId, draftId, expectedRevision) => invoke<SelectionDraftResult>('move_passage_to_draft', { captureId, draftId, expectedRevision }),
  loadOrdinaryDraft: () => invoke<OrdinaryDraft>('load_ordinary_draft'),
  attachScreenshotToDraft: (draftId, expectedRevision) => invoke('attach_screenshot_to_draft', { draftId, expectedRevision }),
  pasteImageIntoDraft: (draftId, expectedRevision, replace) => invoke('paste_image_into_draft', { draftId, expectedRevision, replace }),
  removeDraftScreenshot: (draftId, expectedRevision) => invoke<OrdinaryDraft>('remove_draft_screenshot', { draftId, expectedRevision }),
  discardOrdinaryDraft: (draftId, expectedRevision) => invoke<OrdinaryDraft>('discard_ordinary_draft', { draftId, expectedRevision }),
  readDraftScreenshot: (draftId, expectedRevision) => invoke<ArrayBuffer>('read_draft_screenshot', { draftId, expectedRevision }),
  replaceDraftScreenshot: (draftId, expectedRevision, png) =>
    invoke<OrdinaryDraft>('replace_draft_screenshot', png, {
      headers: {
        'x-pandatask-draft-id': draftId,
        'x-pandatask-expected-revision': String(expectedRevision),
      },
    }),
  updateOrdinaryDraft: (draftId, expectedRevision, text, pasteHint, title = null, destination = null, contentFormat = null) => invoke<OrdinaryDraft>('update_ordinary_draft', { draftId, expectedRevision, text, pasteHint, title, destination, contentFormat }),
  commitOrdinaryDraft: (draftId, expectedRevision) => invoke<{ receipt: CaptureReceipt; draft: OrdinaryDraft }>('commit_ordinary_draft', { draftId, expectedRevision }),
  getShortcutStatus: () => invoke<ShortcutStatus>('get_shortcut_status'),
  retryShortcuts: () => invoke<void>('retry_shortcuts'),
  cancelShortcuts: () => invoke<void>('cancel_shortcuts'),
  configureShortcuts: () => invoke<void>('configure_shortcuts'),
  onLifecycleRequest: (handler) => listen<'hide' | 'quit' | 'close'>('capture-lifecycle-request', (event) => handler(event.payload)),
  completeExit: () => invoke<void>('complete_exit'),
  saveTextCapture: (text, pasteHint) => invoke<CaptureReceipt>('save_text_capture', { text, pasteHint }),
  listCaptureReceipts: (limit) =>
    invoke<CaptureReceipt[]>('list_capture_receipts', { limit }),
  listCaptureSummaries: (captureIds) => invoke<CaptureSummary[]>('list_capture_summaries', { captureIds }),
  listPendingAppendIntents: () =>
    invoke<PendingAppendIntent[]>('list_pending_append_intents'),
  acknowledgeAppendIntent: (captureId) =>
    invoke<void>('acknowledge_append_intent', { captureId }),
  getCapture: (captureId) =>
    invoke<DecryptedCapture>('get_capture', { captureId }),
  deleteCapture: (captureId) =>
    invoke<DeleteReceipt>('delete_capture', { captureId }),
  exportRecovery: (passphrase) =>
    invoke<RecoveryExportReceipt>('export_recovery', { passphrase }),
  importRecovery: (passphrase) =>
    invoke<RecoveryImportReceipt>('import_recovery', { passphrase }),
  connectPandatask: (restRoot, username, password) => invoke<ConnectionProfile>('connect_pandatask', { restRoot, username, password }),
  selectCaptureProfile: (profileId) => invoke<DeliveryStatus>('select_capture_profile', { profileId }),
  listCaptureDestinations: (limit) => invoke<CaptureDestination[]>('list_capture_destinations', { limit }),
  assignCaptureProfile: (captureId, profileId) => invoke<void>('assign_capture_profile', { captureId, profileId }),
  createScreenshotUploadCopy: (captureId) => invoke<CaptureReceipt>('create_screenshot_upload_copy', { captureId }),
  getCaptureStorageStatus: () => invoke<CaptureStorageStatus>('get_capture_storage_status'),
  removeAcceptedLocalCapture: (captureId) => invoke<DeleteReceipt>('remove_accepted_local_capture', { captureId }),
  openCaptureNote: (captureId) => invoke<void>('open_capture_note', { captureId }),
  getDeliveryStatus: () => invoke<DeliveryStatus>('get_delivery_status'),
  retryDelivery: () => invoke<DeliveryStatus>('retry_delivery'),
  showCaptureWindow: () => invoke<void>('show_capture_window'),
  hideCaptureWindow: () => invoke<void>('hide_capture_window'),
  consumeQuickCaptureRequest: () => invoke<QuickCaptureRequest>('consume_quick_capture_request'),
  onOpenQuickCapture: (handler) =>
    listen('capture-open-quick-capture', handler),
  onWindowFocusChanged: (handler) => getCurrentWindow().onFocusChanged(({ payload }) => handler(payload)),
  startWidgetDrag: () => invoke<void>('start_widget_drag'),
  startWidgetResize: () => getCurrentWindow().startResizeDragging('SouthEast'),
  setPanelOpen: (open) => invoke<void>('set_panel_open', { open }),
  setPanelMarkup: (open, width, height) => invoke<void>('set_panel_markup', { open, width, height }),
  publishToolbarState: (toolbar) => invoke<void>('publish_toolbar_state', { toolbar }),
  onToolbarAction: (handler) => listen<[ToolbarAction, number | null]>('capture-toolbar-action', ({ payload: [action, passage] }) => handler(action, passage ?? undefined)),
  getCapturePreferences: () => invoke<CapturePreferences>('get_capture_preferences'),
  updateCapturePreferences: (update) => invoke<CapturePreferences>('update_capture_preferences', { update }),
  getReleaseStatus: () => invoke<ReleaseStatus>('get_release_status'),
  checkForReleaseUpdate: () => invoke<UpdateCheck>('check_for_release_update'),
  applyReleaseUpdate: () => invoke<ReleaseAction>('apply_release_update'),
  rollbackRelease: () => invoke<ReleaseAction>('rollback_release'),
  onTrayQuitBlocked: (handler) => listen('capture-tray-quit-blocked', handler),
  startAudioCapture: () => invoke<AudioRecordingStatus>('start_audio_capture'),
  stopAudioCapture: () => invoke<AudioCaptureReceipt>('stop_audio_capture'),
  cancelAudioCapture: () => invoke<boolean>('cancel_audio_capture'),
  getAudioRecordingStatus: () => invoke<AudioRecordingStatus>('get_audio_recording_status'),
  takeScreenshot: () => invoke<ScreenshotCaptureResult>('take_screenshot'),
  takeScreenshotWithAnnotation: (mode: AnnotationIntentMode) =>
    invoke<ScreenshotCaptureResult>('take_screenshot_with_annotation', { mode }),
  saveAnnotationText: (parentCaptureId: string, text: string) =>
    invoke<CaptureReceipt>('save_annotation_text', { parentCaptureId, text }),
  updateAnnotationDraft: (parentCaptureId: string, draft: string) =>
    invoke<void>('update_annotation_draft', { parentCaptureId, draft }),
  listPendingAnnotationIntents: () =>
    invoke<PendingAnnotationIntent[]>('list_pending_annotation_intents'),
  discardAnnotationIntent: (parentCaptureId: string) =>
    invoke<void>('discard_annotation_intent', { parentCaptureId }),
  stopAudioCaptureForAnnotation: (parentCaptureId: string) =>
    invoke<AudioCaptureReceipt>('stop_audio_capture_for_annotation', { parentCaptureId }),
};
