use std::{
    path::PathBuf,
    sync::{
        Arc, Mutex,
        atomic::{AtomicBool, Ordering},
    },
};

use tauri::{AppHandle, Emitter, LogicalSize, Manager, Runtime, State};
use tauri_plugin_dialog::DialogExt;
use zeroize::{Zeroize, Zeroizing};

use crate::{
    audio_capture::{AudioCaptureReceipt, AudioRecorder, AudioRecordingStatus},
    capture::{CaptureReceipt, DecryptedCapture, DeleteReceipt, PasteHint, PendingAppendIntent},
    capture_windows::{self, ToolbarAction, ToolbarState},
    desktop_vault::DesktopKeyProvider,
    error::{CaptureError, Result},
    pandatask_delivery::CaptureDeliveryController,
    preferences::{self, Preferences, PreferencesStore, PreferencesUpdate},
    screenshot_capture::{self, ScreenshotCaptureResult},
    spool::{AnnotationIntentMode, CaptureSummary, PendingAnnotationIntent, Spool},
};

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
use crate::note_selection::{NoteSelection, ReadThrough};

pub struct AppState {
    pub spool: Arc<Mutex<Spool<DesktopKeyProvider>>>,
    pub delivery: CaptureDeliveryController,
    pub quick_capture_pending: AtomicBool,
    pub exit_authorized: AtomicBool,
    pub toolbar_accepts_focus: Arc<AtomicBool>,
    pub toolbar_state: Mutex<Option<ToolbarState>>,
    pub pending_activation_token: Mutex<Option<String>>,
    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    pub selection_capture_pending: AtomicBool,
    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    pub selection_review: Mutex<Option<PendingSelectionReview>>,
    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    pub last_passage: Mutex<Option<LastPassage>>,
    pub audio: AudioRecorder,
    pub preferences: Mutex<PreferencesStore>,
    #[cfg(feature = "desktop")]
    pub release_update: Mutex<Option<UpdateCheck>>,
}

#[cfg(feature = "desktop")]
#[derive(Clone, Debug, PartialEq, Eq, serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ReleaseStatus {
    pub managed: bool,
    pub running_version: String,
    pub current_version: Option<String>,
    pub previous_version: Option<String>,
    pub rollback_available: bool,
    pub last_operation: Option<ReleaseOperation>,
}

#[cfg(feature = "desktop")]
#[derive(Clone, Debug, PartialEq, Eq, serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ReleaseOperation {
    pub kind: String,
    pub from_version: String,
    pub to_version: String,
}

#[cfg(feature = "desktop")]
#[derive(Clone, Debug, PartialEq, Eq, serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct UpdateCheck {
    pub available: bool,
    pub version: String,
    pub notes: String,
    /// Native-owned opaque identity of the exact reviewed signed envelope.
    pub review_fingerprint: String,
}

#[cfg(feature = "desktop")]
#[derive(Clone, Debug, PartialEq, Eq, serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ReleaseAction {
    pub restart_required: bool,
}

const EXPANDED_MIN_WIDTH: f64 = preferences::EXPANDED_MIN_WIDTH;
const EXPANDED_MIN_HEIGHT: f64 = preferences::EXPANDED_MIN_HEIGHT;

#[tauri::command]
pub async fn load_ordinary_draft<R: Runtime>(
    app: AppHandle<R>,
) -> std::result::Result<crate::spool::OrdinaryDraft, String> {
    let spool = app.state::<AppState>().spool.clone();
    tauri::async_runtime::spawn_blocking(move || {
        spool
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?
            .load_ordinary_draft()
    })
    .await
    .map_err(|_| command_error(CaptureError::StorageUnavailable))?
    .map_err(command_error)
}

#[tauri::command]
#[allow(clippy::too_many_arguments)]
pub async fn update_ordinary_draft<R: Runtime>(
    app: AppHandle<R>,
    draft_id: String,
    expected_revision: u64,
    text: String,
    mut paste_hint: Option<PasteHint>,
    title: Option<String>,
    destination: Option<crate::capture::CaptureDestinationKind>,
    content_format: Option<crate::capture::CaptureContentFormat>,
) -> std::result::Result<crate::spool::OrdinaryDraft, String> {
    let spool = app.state::<AppState>().spool.clone();
    let text = Zeroizing::new(text);
    tauri::async_runtime::spawn_blocking(move || {
        let result = spool
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)
            .and_then(|mut s| {
                s.update_ordinary_draft(
                    &draft_id,
                    expected_revision,
                    &text,
                    paste_hint.take(),
                    title,
                    destination,
                    content_format,
                )
            });
        paste_hint.zeroize();
        result
    })
    .await
    .map_err(|_| command_error(CaptureError::StorageUnavailable))?
    .map_err(command_error)
}

#[tauri::command]
pub async fn commit_ordinary_draft<R: Runtime>(
    app: AppHandle<R>,
    draft_id: String,
    expected_revision: u64,
) -> std::result::Result<crate::spool::OrdinaryDraftCommit, String> {
    let spool = app.state::<AppState>().spool.clone();
    let result = tauri::async_runtime::spawn_blocking(move || {
        spool
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?
            .commit_ordinary_draft(&draft_id, expected_revision)
    })
    .await
    .map_err(|_| command_error(CaptureError::StorageUnavailable))?
    .map_err(command_error)?;
    app.state::<AppState>().delivery.wake();
    Ok(result)
}

#[tauri::command]
pub async fn complete_exit<R: Runtime>(app: AppHandle<R>) -> std::result::Result<(), String> {
    let worker = app.clone();
    tauri::async_runtime::spawn_blocking(move || {
        let state = worker.state::<AppState>();
        state.audio.while_idle(|| {
            // Do not wait out an in-flight delivery request when quitting.
            state.delivery.stop_without_waiting();
            state.exit_authorized.store(true, Ordering::Release);
            Ok(())
        })
    })
    .await
    .map_err(|_| command_error(CaptureError::StorageUnavailable))?
    .map_err(command_error)?;
    let exiting = app.clone();
    app.run_on_main_thread(move || {
        for label in [capture_windows::PANEL, capture_windows::TOOLBAR] {
            if let Some(window) = exiting.get_webview_window(label) {
                if label == capture_windows::PANEL && window.is_visible().unwrap_or(false) {
                    let _ = remember_expanded_size(&exiting, &window);
                }
                #[cfg(target_os = "linux")]
                crate::kwin::cancel(&window);
            }
        }
        exiting.exit(0);
    })
    .map_err(|_| command_error(CaptureError::StorageUnavailable))?;
    Ok(())
}

/// A bounded, native-owned snapshot. It is read before editor activation and
/// retained for a retry until the frontend protects its latest composing draft.
#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
pub struct PendingSelectionReview {
    request_id: String,
    selection: NoteSelection,
}

#[derive(Clone, Debug, PartialEq, Eq, serde::Serialize)]
#[serde(
    tag = "kind",
    rename_all = "snake_case",
    rename_all_fields = "camelCase"
)]
pub enum QuickCaptureRequest {
    Open,
    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    Selection {
        request_id: String,
    },
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
fn pending_selection(
    pending: &Mutex<Option<PendingSelectionReview>>,
    request_id: &str,
) -> Result<NoteSelection> {
    pending
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)?
        .as_ref()
        .filter(|review| review.request_id == request_id)
        .map(|review| review.selection.clone())
        .ok_or(CaptureError::StorageUnavailable)
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
fn finish_selection_review(
    pending: &Mutex<Option<PendingSelectionReview>>,
    request_id: &str,
) -> Result<()> {
    let mut pending = pending
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    if pending
        .as_ref()
        .is_some_and(|review| review.request_id == request_id)
    {
        pending.take();
    }
    Ok(())
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
struct SelectionCapturePendingReset<'a>(&'a AtomicBool);

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
impl Drop for SelectionCapturePendingReset<'_> {
    fn drop(&mut self) {
        self.0.store(false, Ordering::Release);
    }
}

#[tauri::command]
pub fn save_text_capture(
    state: State<'_, AppState>,
    mut text: String,
    paste_hint: Option<PasteHint>,
) -> std::result::Result<CaptureReceipt, String> {
    let result = state
        .spool
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)
        .and_then(|mut spool| spool.save_text_capture_with_paste_hint(&text, paste_hint));
    text.zeroize();
    if result.is_ok() {
        state.delivery.wake();
    }
    result.map_err(command_error)
}

#[derive(serde::Serialize)]
#[serde(tag = "status", rename_all = "snake_case")]
pub enum SelectionDraftResult {
    Imported {
        draft: Box<crate::spool::OrdinaryDraft>,
        primary: bool,
        #[serde(rename = "sourceUnknown")]
        source_unknown: bool,
    },
    Empty,
    Unavailable,
    Oversize,
    Secure,
    Changed,
}

/// Drop the remembered hover window when a click reads nothing.
#[tauri::command]
pub fn forget_selection_source<R: Runtime>(app: AppHandle<R>) {
    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    crate::note_selection::forget_source(&app);
    #[cfg(not(all(target_os = "linux", feature = "desktop-selection")))]
    let _ = app;
}

/// The snapshot a shortcut has already taken, or what is selected now. While a
/// snapshot waits for the panel, nothing else is read.
#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
async fn requested_selection<R: Runtime>(
    app: &AppHandle<R>,
    request_id: Option<&str>,
    through: ReadThrough,
) -> Result<NoteSelection> {
    let review = &app.state::<AppState>().selection_review;
    if let Some(id) = request_id {
        return pending_selection(review, id);
    }
    if review
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)?
        .is_some()
    {
        return Ok(NoteSelection::Unavailable);
    }
    crate::note_selection::read_for_note(app, &mut None, through).await
}

/// Put what is selected now into the encrypted draft. Nothing is delivered
/// before the draft is saved.
#[tauri::command]
pub async fn capture_selection_for_note<R: Runtime>(
    app: AppHandle<R>,
    draft_id: String,
    expected_revision: u64,
) -> std::result::Result<SelectionDraftResult, String> {
    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    {
        let state = app.state::<AppState>();
        if SCREENSHOT_PENDING.load(Ordering::Acquire)
            || state.selection_capture_pending.swap(true, Ordering::AcqRel)
        {
            return Ok(SelectionDraftResult::Unavailable);
        }
        let _reset = SelectionCapturePendingReset(&state.selection_capture_pending);
        let selection = requested_selection(&app, None, ReadThrough::Panel)
            .await
            .map_err(command_error)?;
        let target = app.clone();
        tauri::async_runtime::spawn_blocking(move || {
            stage_note_selection(selection, |text, source| {
                target
                    .state::<AppState>()
                    .spool
                    .lock()
                    .map_err(|_| CaptureError::StorageUnavailable)?
                    .stage_selection_in_ordinary_draft(&draft_id, expected_revision, text, source)
            })
        })
        .await
        .map_err(|_| command_error(CaptureError::StorageUnavailable))?
        .map_err(command_error)
    }
    #[cfg(not(all(target_os = "linux", feature = "desktop-selection")))]
    {
        let _ = (app, draft_id, expected_revision);
        Ok(SelectionDraftResult::Unavailable)
    }
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
fn stage_note_selection(
    selection: NoteSelection,
    stage: impl FnOnce(
        &str,
        Option<crate::capture::SourceObservationCapture>,
    ) -> Result<crate::spool::OrdinaryDraft>,
) -> Result<SelectionDraftResult> {
    Ok(match selection {
        NoteSelection::Text {
            text,
            source,
            primary,
            source_reason,
        } => {
            let source_unknown = source
                .as_deref()
                .is_none_or(|source| !source.has_known_source());
            match stage(&text, source.map(|source| *source)) {
                Ok(draft) => {
                    if source_unknown {
                        source_reason
                            .unwrap_or(crate::source_context::SourceUnavailableReason::NoNames)
                            .report();
                    }
                    SelectionDraftResult::Imported {
                        draft: Box::new(draft),
                        primary,
                        source_unknown,
                    }
                }
                // The combined draft can exceed the limit even when the passage
                // alone fits. This is terminal for this snapshot, so a subsequent
                // shortcut can read a smaller selection instead of retrying it.
                Err(CaptureError::CaptureTooLarge) => SelectionDraftResult::Oversize,
                Err(error) => return Err(error),
            }
        }
        NoteSelection::Empty => SelectionDraftResult::Empty,
        NoteSelection::Unavailable => SelectionDraftResult::Unavailable,
        NoteSelection::Secure => SelectionDraftResult::Secure,
        NoteSelection::Changed => SelectionDraftResult::Changed,
        NoteSelection::Oversize => SelectionDraftResult::Oversize,
    })
}

/// The passage last saved from a selection, for Undo, for Comment and to tell
/// a second press on it from a new passage.
#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
pub struct LastPassage {
    capture_id: String,
    fingerprint: PassageFingerprint,
    fate: PassageFate,
    /// The passage itself, only until it is released.
    held: Option<(
        zeroize::Zeroizing<String>,
        Option<Box<crate::capture::SourceObservationCapture>>,
    )>,
    /// The toolbar was hidden and came up only to show this.
    hide_toolbar: bool,
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
impl LastPassage {
    /// What a second press on the same passage means. The shortcut has no other
    /// use than saving, so it saves again what is no longer a note of its own.
    /// The pencil is
    /// also the way to an empty note, while the old passage is still selected.
    fn repeated(
        &self,
        fingerprint: &PassageFingerprint,
        by_shortcut: bool,
    ) -> Option<PassageResult> {
        let saved = self.fate == PassageFate::Saved;
        (self.fingerprint.same_passage(fingerprint) && (saved || !by_shortcut))
            .then_some(PassageResult::Repeated { fate: self.fate })
    }
}

/// The words of a passage and its address, without keeping either.
#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
#[derive(Clone, Debug)]
struct PassageFingerprint {
    text: [u8; 32],
    address: Option<[u8; 32]>,
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
impl PassageFingerprint {
    fn new(text: &str, source: Option<&crate::capture::SourceObservationCapture>) -> Self {
        use sha2::Digest;
        let address = source.and_then(|capture| {
            let source = &capture.source;
            source.url.as_deref().or(source.file_locator.as_deref())
        });
        Self {
            text: sha2::Sha256::digest(text).into(),
            address: address.map(|address| sha2::Sha256::digest(address).into()),
        }
    }

    /// A busy computer can find the source of a passage one time and miss it
    /// the next, so only two different addresses tell equal words apart.
    fn same_passage(&self, other: &Self) -> bool {
        self.text == other.text
            && (self.address == other.address || self.address.is_none() || other.address.is_none())
    }
}

/// What became of a passage after it was saved.
#[derive(Clone, Copy, Debug, PartialEq, Eq, serde::Serialize)]
#[serde(rename_all = "snake_case")]
pub enum PassageFate {
    Saved,
    Undone,
    /// Into the draft, which may have been saved or discarded since.
    Moved,
}

#[derive(Debug, PartialEq, Eq, serde::Serialize)]
#[serde(
    tag = "status",
    rename_all = "snake_case",
    rename_all_fields = "camelCase"
)]
pub enum PassageResult {
    Saved {
        capture_id: String,
        source_unknown: bool,
    },
    Repeated {
        fate: PassageFate,
    },
    Empty,
    Unavailable,
    Oversize,
    Secure,
    Changed,
}

/// Save the selection as a note of its own, without opening the panel.
#[tauri::command]
pub async fn save_passage<R: Runtime>(
    app: AppHandle<R>,
    request_id: Option<String>,
) -> std::result::Result<PassageResult, String> {
    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    {
        let state = app.state::<AppState>();
        if SCREENSHOT_PENDING.load(Ordering::Acquire)
            || state.selection_capture_pending.swap(true, Ordering::AcqRel)
        {
            return Ok(PassageResult::Unavailable);
        }
        let _reset = SelectionCapturePendingReset(&state.selection_capture_pending);
        let selection = requested_selection(&app, request_id.as_deref(), ReadThrough::Toolbar)
            .await
            .map_err(command_error)?;
        let target = app.clone();
        let by_shortcut = request_id.is_some();
        let result = tauri::async_runtime::spawn_blocking(move || {
            save_selected_passage(&target.state::<AppState>(), selection, by_shortcut)
        })
        .await
        .map_err(|_| command_error(CaptureError::StorageUnavailable))?
        .map_err(command_error)?;
        // The pencil opens an empty note for a passage it has saved before.
        let nothing_opens = match result {
            PassageResult::Saved { .. } => true,
            PassageResult::Repeated { .. } => by_shortcut,
            _ => false,
        };
        let came_to_read = TOOLBAR_CAME_TO_READ.swap(false, Ordering::AcqRel);
        if let Some(id) = request_id {
            finish_selection_review(&state.selection_review, &id).map_err(command_error)?;
        }
        if nothing_opens {
            // Nothing will use up the shortcut's token.
            if let Ok(mut token) = state.pending_activation_token.lock() {
                token.take();
            }
            show_toolbar_for_passage(&app, came_to_read).map_err(command_error)?;
            crate::note_selection::go_on_reading(&app);
        } else {
            hide_toolbar_again(&app, came_to_read)
                .await
                .map_err(command_error)?;
        }
        Ok(result)
    }
    #[cfg(not(all(target_os = "linux", feature = "desktop-selection")))]
    {
        let _ = (app, request_id);
        Ok(PassageResult::Unavailable)
    }
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
fn save_selected_passage(
    state: &AppState,
    selection: NoteSelection,
    by_shortcut: bool,
) -> Result<PassageResult> {
    let (text, source) = match selection {
        NoteSelection::Text { text, source, .. } => (text, source),
        NoteSelection::Empty => return Ok(PassageResult::Empty),
        NoteSelection::Unavailable => return Ok(PassageResult::Unavailable),
        NoteSelection::Oversize => return Ok(PassageResult::Oversize),
        NoteSelection::Secure => return Ok(PassageResult::Secure),
        NoteSelection::Changed => return Ok(PassageResult::Changed),
    };
    let fingerprint = PassageFingerprint::new(&text, source.as_deref());
    let mut last = state
        .last_passage
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    if let Some(repeated) = last
        .as_ref()
        .and_then(|last| last.repeated(&fingerprint, by_shortcut))
    {
        return Ok(repeated);
    }
    let mut spool = state
        .spool
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    let receipt = match spool.save_passage(&text, source.as_deref().cloned()) {
        Err(CaptureError::CaptureTooLarge) => return Ok(PassageResult::Oversize),
        saved => saved?,
    };
    // Only one passage at a time can be undone. The one before may go now; if
    // that fails, it still goes when its hold runs out.
    let mut hide_toolbar = false;
    if let Some(before) = last.take()
        && before.held.is_some()
    {
        hide_toolbar = before.hide_toolbar;
        let _ = spool.release_passage(&before.capture_id);
    }
    let source_unknown = source
        .as_deref()
        .is_none_or(|source| !source.has_known_source());
    *last = Some(LastPassage {
        capture_id: receipt.capture_id.clone(),
        fingerprint,
        fate: PassageFate::Saved,
        held: Some((text, source)),
        hide_toolbar,
    });
    Ok(PassageResult::Saved {
        capture_id: receipt.capture_id,
        source_unknown,
    })
}

/// The toolbar is where a passage saved by the shortcut can be undone. If it
/// was hidden, it leaves again when that is over.
#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
fn show_toolbar_for_passage<R: Runtime>(app: &AppHandle<R>, came_to_read: bool) -> Result<()> {
    let visible = capture_windows::toolbar(app)?.is_visible().unwrap_or(true);
    if visible && !came_to_read {
        return Ok(());
    }
    if let Ok(mut last) = app.state::<AppState>().last_passage.lock()
        && let Some(last) = last.as_mut()
    {
        last.hide_toolbar = true;
    }
    if visible {
        return Ok(());
    }
    show_window(app)
}

/// Run `work` on the passage that is still held, and let go of it if that
/// succeeds. Returns whether the toolbar has to be hidden again.
#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
fn finish_passage<T>(
    state: &AppState,
    capture_id: &str,
    work: impl FnOnce(
        &mut Spool<DesktopKeyProvider>,
        &mut LastPassage,
        &str,
        Option<crate::capture::SourceObservationCapture>,
    ) -> Result<T>,
) -> Result<(T, bool)> {
    let mut last = state
        .last_passage
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    let last = last
        .as_mut()
        .filter(|last| last.capture_id == capture_id)
        .ok_or(CaptureError::CaptureNotFound)?;
    let (text, source) = last.held.take().ok_or(CaptureError::CaptureNotFound)?;
    let done = state
        .spool
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)
        .and_then(|mut spool| work(&mut spool, last, &text, source.as_deref().cloned()));
    match done {
        Ok(done) => Ok((done, std::mem::take(&mut last.hide_toolbar))),
        Err(error) => {
            last.held = Some((text, source));
            Err(error)
        }
    }
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
async fn hide_toolbar_again<R: Runtime>(app: &AppHandle<R>, hide: bool) -> Result<()> {
    if !hide {
        return Ok(());
    }
    note_toolbar_place(app).await;
    capture_windows::toolbar(app)?
        .hide()
        .map_err(|_| CaptureError::StorageUnavailable)
}

/// Undo is over: the passage may be delivered.
#[tauri::command]
pub async fn release_passage<R: Runtime>(
    app: AppHandle<R>,
    capture_id: String,
) -> std::result::Result<(), String> {
    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    {
        let state = app.state::<AppState>();
        let ((), hide) = finish_passage(&state, &capture_id, |spool, _, _, _| {
            spool.release_passage(&capture_id)
        })
        .map_err(command_error)?;
        state.delivery.wake();
        hide_toolbar_again(&app, hide).await.map_err(command_error)
    }
    #[cfg(not(all(target_os = "linux", feature = "desktop-selection")))]
    {
        let _ = (app, capture_id);
        Err(command_error(CaptureError::CaptureNotFound))
    }
}

/// Delete the passage that was just saved.
#[tauri::command]
pub async fn undo_passage<R: Runtime>(
    app: AppHandle<R>,
    capture_id: String,
) -> std::result::Result<(), String> {
    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    {
        let ((), hide) = finish_passage(
            &app.state::<AppState>(),
            &capture_id,
            |spool, last, _, _| {
                spool.undo_passage(&capture_id)?;
                last.fate = PassageFate::Undone;
                Ok(())
            },
        )
        .map_err(command_error)?;
        crate::note_selection::go_on_reading(&app);
        hide_toolbar_again(&app, hide).await.map_err(command_error)
    }
    #[cfg(not(all(target_os = "linux", feature = "desktop-selection")))]
    {
        let _ = (app, capture_id);
        Err(command_error(CaptureError::CaptureNotFound))
    }
}

/// Move the passage that was just saved into the open draft, for a comment.
#[tauri::command]
pub async fn move_passage_to_draft<R: Runtime>(
    app: AppHandle<R>,
    capture_id: String,
    draft_id: String,
    expected_revision: u64,
) -> std::result::Result<SelectionDraftResult, String> {
    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    {
        let moved = finish_passage(
            &app.state::<AppState>(),
            &capture_id,
            |spool, last, text, source| {
                let source_unknown = source
                    .as_ref()
                    .is_none_or(|source| !source.has_known_source());
                let primary = source.as_ref().is_none_or(|source| {
                    source.source.method
                        == crate::capture::SourceObservationMethod::DesktopPrimarySelection
                });
                let draft = spool.move_passage_to_draft(
                    &capture_id,
                    &draft_id,
                    expected_revision,
                    text,
                    source,
                )?;
                last.fate = PassageFate::Moved;
                Ok(SelectionDraftResult::Imported {
                    draft: Box::new(draft),
                    primary,
                    source_unknown,
                })
            },
        );
        match moved {
            Ok((result, hide)) => {
                hide_toolbar_again(&app, hide)
                    .await
                    .map_err(command_error)?;
                Ok(result)
            }
            // The passage stays saved; only the draft has no room for it.
            Err(CaptureError::CaptureTooLarge) => Ok(SelectionDraftResult::Oversize),
            Err(error) => Err(command_error(error)),
        }
    }
    #[cfg(not(all(target_os = "linux", feature = "desktop-selection")))]
    {
        let _ = (app, capture_id, draft_id, expected_revision);
        Err(command_error(CaptureError::CaptureNotFound))
    }
}

/// An explicit press starts default-device microphone capture. The webview
/// gets neither an input path nor raw PCM authority; all bytes move directly
/// from CPAL's bounded SPSC queue into Rust-owned encrypted staging.
#[tauri::command]
pub async fn start_audio_capture<R: Runtime>(
    app: AppHandle<R>,
) -> std::result::Result<AudioRecordingStatus, String> {
    tauri::async_runtime::spawn_blocking(move || {
        let state = app.state::<AppState>();
        let (spool_parent, key) = state
            .spool
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?
            .audio_recording_context()?;
        let status = state.audio.start(&spool_parent, &key)?;
        // The panel can be opened by shortcut while the toolbar is hidden, and
        // can then be closed. A live microphone always shows on the toolbar.
        if capture_windows::toolbar(&app)
            .and_then(|toolbar| {
                toolbar
                    .is_visible()
                    .map_err(|_| CaptureError::StorageUnavailable)
            })
            .is_ok_and(|visible| !visible)
        {
            let _ = show_window(&app);
        }
        Ok(status)
    })
    .await
    .map_err(|_| command_error(CaptureError::StorageUnavailable))?
    .map_err(command_error)
}

/// A successful receipt means the capture row plus either the ready encrypted
/// CCAT blob or its crash-repair journal is durable. The receipt distinguishes
/// the latter so the UI never asks the user to repeat an accepted recording.
#[tauri::command]
pub async fn stop_audio_capture<R: Runtime>(
    app: AppHandle<R>,
) -> std::result::Result<AudioCaptureReceipt, String> {
    tauri::async_runtime::spawn_blocking(move || {
        let state = app.state::<AppState>();
        let result = state
            .spool
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)
            .and_then(|mut spool| {
                let interrupted = state.audio.current_recording_interrupted()?;
                let result = state.audio.stop_and_save(&mut spool);
                recover_audio_after_failed_finalize(&state.audio, &mut spool, &result);
                result.map(|mut receipt| {
                    if interrupted {
                        receipt.warning = Some(
                            "Interrupted recording: the recovered audio prefix was saved."
                                .to_owned(),
                        );
                    }
                    receipt
                })
            });
        if result.is_ok() {
            state.delivery.wake();
        }
        result
    })
    .await
    .map_err(|_| command_error(CaptureError::StorageUnavailable))?
    .map_err(command_error)
}

#[tauri::command]
pub async fn cancel_audio_capture<R: Runtime>(
    app: AppHandle<R>,
) -> std::result::Result<bool, String> {
    tauri::async_runtime::spawn_blocking(move || app.state::<AppState>().audio.cancel())
        .await
        .map_err(|_| command_error(CaptureError::StorageUnavailable))?
        .map_err(command_error)
}

#[tauri::command]
pub fn get_audio_recording_status(
    state: State<'_, AppState>,
) -> std::result::Result<AudioRecordingStatus, String> {
    let mut status = state.audio.status().map_err(command_error)?;
    if state
        .audio
        .current_recording_interrupted()
        .map_err(command_error)?
    {
        status.warning = Some("Recovered interrupted recording. Only the authenticated audio prefix is available; save it or discard it.".to_owned());
    }
    Ok(status)
}

fn recover_audio_after_failed_finalize<K: crate::key_store::KeyProvider>(
    audio: &AudioRecorder,
    spool: &mut Spool<K>,
    result: &Result<AudioCaptureReceipt>,
) {
    if result.is_err()
        && audio
            .status()
            .is_ok_and(|status| status.state == crate::audio_capture::AudioRecordingState::Idle)
        && let Ok((parent, key)) = spool.audio_recording_context()
    {
        // Recovery reuses the verified key and never clears the original
        // failure. The next status read exposes the retained Save/Discard decision.
        let _ = audio.recover_finalized(&parent, &key, spool);
    }
}

static SCREENSHOT_PENDING: AtomicBool = AtomicBool::new(false);
/// The panel was asked for while a screenshot was being taken.
static PANEL_WANTED: AtomicBool = AtomicBool::new(false);

/// Restores the visible windows on success, cancellation, error or future drop.
/// Keeping the lease for the entire native operation prevents overlapping
/// screenshot commands from restoring a window into each other's capture.
struct ScreenshotWindowGuard<R: Runtime> {
    app: AppHandle<R>,
    restore: Vec<tauri::WebviewWindow<R>>,
}

/// KWin forgets where a window stood once it is hidden, so ask beforehand.
/// Without an answer the toolbar goes back to where it was last seen.
pub(crate) async fn note_toolbar_place<R: Runtime>(app: &AppHandle<R>) {
    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    if capture_windows::toolbar(app).is_ok_and(|window| window.is_visible().unwrap_or(false)) {
        let _ = crate::source_context::observe(app, None, false).await;
    }
    #[cfg(not(all(target_os = "linux", feature = "desktop-selection")))]
    let _ = app;
}

impl<R: Runtime> ScreenshotWindowGuard<R> {
    async fn begin(app: &AppHandle<R>) -> Result<Self> {
        note_toolbar_place(app).await;
        SCREENSHOT_PENDING
            .compare_exchange(false, true, Ordering::AcqRel, Ordering::Acquire)
            .map_err(|_| CaptureError::ScreenshotUnavailable)?;
        #[cfg(target_os = "linux")]
        crate::kwin::suspend();
        let mut guard = Self {
            app: app.clone(),
            restore: Vec::new(),
        };
        for window in [capture_windows::toolbar(app)?, capture_windows::panel(app)?] {
            if window
                .is_visible()
                .map_err(|_| CaptureError::ScreenshotUnavailable)?
            {
                guard.restore.push(window.clone());
                window
                    .hide()
                    .map_err(|_| CaptureError::ScreenshotUnavailable)?;
            }
        }
        Ok(guard)
    }
}

impl<R: Runtime> Drop for ScreenshotWindowGuard<R> {
    fn drop(&mut self) {
        #[cfg(target_os = "linux")]
        crate::kwin::resume();
        // The toolbar comes back first, so that the panel can be placed against it.
        for window in self.restore.drain(..) {
            let is_panel = window.label() == capture_windows::PANEL;
            let accepts_focus = is_panel
                || window
                    .app_handle()
                    .state::<AppState>()
                    .toolbar_accepts_focus
                    .load(Ordering::Acquire);
            let _ = window.show();
            if accepts_focus {
                let _ = window.set_focus();
            }
            #[cfg(target_os = "linux")]
            {
                let restoring = window.clone();
                let _ = window.run_on_main_thread(move || {
                    if is_panel {
                        crate::kwin::place_panel_beside_toolbar();
                    } else {
                        crate::kwin::return_toolbar_to_its_place();
                    }
                    crate::kwin::request(&restoring, None, accepts_focus)
                });
            }
        }
        SCREENSHOT_PENDING.store(false, Ordering::Release);
        if PANEL_WANTED.swap(false, Ordering::AcqRel) {
            let app = self.app.clone();
            let _ = self.app.run_on_main_thread(move || {
                let _ = open_panel(&app);
            });
        }
    }
}

/// Obtains portal permission and native area selection before the spool mutex, then performs
/// hashing/encrypted publication on Tauri's blocking pool. The webview receives
/// only a receipt and can never nominate or read a filesystem path.
#[tauri::command]
pub async fn take_screenshot<R: Runtime>(
    app: AppHandle<R>,
) -> std::result::Result<ScreenshotCaptureResult, String> {
    let _window_guard = ScreenshotWindowGuard::begin(&app)
        .await
        .map_err(command_error)?;
    let file = match request_screenshot_file(&app).await.map_err(command_error)? {
        Some(file) => file,
        None => return Ok(ScreenshotCaptureResult::Cancelled),
    };
    let worker_app = app.clone();
    let result = tauri::async_runtime::spawn_blocking(move || {
        worker_app
            .state::<AppState>()
            .spool
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)
            .and_then(|mut spool| screenshot_capture::save_screenshot_file(&mut spool, file, None))
    })
    .await
    .map_err(|_| CaptureError::ScreenshotCaptureFailed)
    .and_then(|result| result)
    .map_err(command_error)?;
    app.state::<AppState>().delivery.wake();
    Ok(result)
}

/// The same native selection flow as plain Snap, but its SQLite commit also creates a
/// durable pending write/speak intent. The webview receives no portal path,
/// image bytes, local database access, or relation delivery authority.
#[tauri::command]
pub async fn take_screenshot_with_annotation<R: Runtime>(
    app: AppHandle<R>,
    mode: AnnotationIntentMode,
) -> std::result::Result<ScreenshotCaptureResult, String> {
    let _window_guard = ScreenshotWindowGuard::begin(&app)
        .await
        .map_err(command_error)?;
    let file = match request_screenshot_file(&app).await.map_err(command_error)? {
        Some(file) => file,
        None => return Ok(ScreenshotCaptureResult::Cancelled),
    };
    let worker_app = app.clone();
    let result = tauri::async_runtime::spawn_blocking(move || {
        worker_app
            .state::<AppState>()
            .spool
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)
            .and_then(|mut spool| {
                screenshot_capture::save_screenshot_file(&mut spool, file, Some(mode))
            })
    })
    .await
    .map_err(|_| CaptureError::ScreenshotCaptureFailed)
    .and_then(|result| result)
    .map_err(command_error)?;
    app.state::<AppState>().delivery.wake();
    Ok(result)
}

#[derive(serde::Serialize)]
#[serde(tag = "status", rename_all = "snake_case")]
pub enum DraftScreenshotResult {
    Cancelled,
    /// There is no image to paste.
    Empty,
    /// The draft holds one image and has another already; ask before replacing it.
    Occupied,
    Attached {
        draft: Box<crate::spool::OrdinaryDraft>,
    },
}

/// Read the draft the renderer means, or refuse if it has moved on.
fn current_draft<R: Runtime>(
    app: &AppHandle<R>,
    draft_id: &str,
    expected_revision: u64,
) -> Result<crate::spool::OrdinaryDraft> {
    let state = app.state::<AppState>();
    let mut spool = state
        .spool
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    let current = spool.load_ordinary_draft()?;
    if current.draft_id != draft_id || current.revision != expected_revision {
        return Err(CaptureError::DraftConflict);
    }
    Ok(current)
}

async fn stage_in_draft<R: Runtime>(
    app: &AppHandle<R>,
    file: std::fs::File,
    draft_id: String,
    expected_revision: u64,
) -> Result<DraftScreenshotResult> {
    let worker = app.clone();
    let draft = tauri::async_runtime::spawn_blocking(move || {
        worker
            .state::<AppState>()
            .spool
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)
            .and_then(|mut spool| {
                screenshot_capture::stage_draft_screenshot_file(
                    &mut spool,
                    file,
                    &draft_id,
                    expected_revision,
                )
            })
    })
    .await
    .map_err(|_| CaptureError::ScreenshotCaptureFailed)??;
    Ok(DraftScreenshotResult::Attached {
        draft: Box::new(draft),
    })
}

/// Attach the clipboard's image to the draft after an explicit paste.
#[tauri::command]
pub async fn paste_image_into_draft<R: Runtime>(
    app: AppHandle<R>,
    draft_id: String,
    expected_revision: u64,
    replace: bool,
) -> std::result::Result<DraftScreenshotResult, String> {
    let current = current_draft(&app, &draft_id, expected_revision).map_err(command_error)?;
    let Some(file) = request_clipboard_image(&app).await.map_err(command_error)? else {
        return Ok(DraftScreenshotResult::Empty);
    };
    if current.screenshot.is_some() && !replace {
        return Ok(DraftScreenshotResult::Occupied);
    }
    stage_in_draft(&app, file, draft_id, expected_revision)
        .await
        .map_err(command_error)
}

async fn request_clipboard_image<R: Runtime>(app: &AppHandle<R>) -> Result<Option<std::fs::File>> {
    #[cfg(target_os = "linux")]
    {
        crate::clipboard_image::read(app).await
    }
    #[cfg(not(target_os = "linux"))]
    {
        let _ = app;
        Err(CaptureError::ClipboardUnavailable)
    }
}

#[tauri::command]
pub async fn attach_screenshot_to_draft<R: Runtime>(
    app: AppHandle<R>,
    draft_id: String,
    expected_revision: u64,
) -> std::result::Result<DraftScreenshotResult, String> {
    current_draft(&app, &draft_id, expected_revision).map_err(command_error)?;
    let _guard = ScreenshotWindowGuard::begin(&app)
        .await
        .map_err(command_error)?;
    let Some(file) = request_screenshot_file(&app).await.map_err(command_error)? else {
        return Ok(DraftScreenshotResult::Cancelled);
    };
    stage_in_draft(&app, file, draft_id, expected_revision)
        .await
        .map_err(command_error)
}

#[tauri::command]
pub fn remove_draft_screenshot(
    state: State<'_, AppState>,
    draft_id: String,
    expected_revision: u64,
) -> std::result::Result<crate::spool::OrdinaryDraft, String> {
    state
        .spool
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)
        .and_then(|mut spool| spool.remove_ordinary_draft_screenshot(&draft_id, expected_revision))
        .map_err(command_error)
}

#[tauri::command]
pub fn discard_ordinary_draft(
    state: State<'_, AppState>,
    draft_id: String,
    expected_revision: u64,
) -> std::result::Result<crate::spool::OrdinaryDraft, String> {
    state
        .spool
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)
        .and_then(|mut spool| spool.discard_ordinary_draft(&draft_id, expected_revision))
        .map_err(command_error)
}

const REPLACE_DRAFT_ID_HEADER: &str = "x-pandatask-draft-id";
const REPLACE_REVISION_HEADER: &str = "x-pandatask-expected-revision";

fn replacement_request_headers(headers: &tauri::http::HeaderMap) -> Result<(String, u64)> {
    let draft_id = headers
        .get(REPLACE_DRAFT_ID_HEADER)
        .and_then(|value| value.to_str().ok())
        .ok_or(CaptureError::InvalidCaptureId)?;
    crate::spool::validate_capture_id(draft_id)?;
    let expected_revision = headers
        .get(REPLACE_REVISION_HEADER)
        .and_then(|value| value.to_str().ok())
        .and_then(|value| value.parse::<u64>().ok())
        .ok_or(CaptureError::DraftConflict)?;
    Ok((draft_id.to_owned(), expected_revision))
}

fn replacement_body_bytes(body: &tauri::ipc::InvokeBody) -> Result<&[u8]> {
    match body {
        tauri::ipc::InvokeBody::Raw(bytes) => {
            screenshot_capture::validate_screenshot_body_len(bytes.len())?;
            Ok(bytes.as_slice())
        }
        tauri::ipc::InvokeBody::Json(_) => Err(CaptureError::ScreenshotCaptureFailed),
    }
}

/// Read a composing draft's screenshot as raw PNG bytes for the panel editor.
#[tauri::command]
pub async fn read_draft_screenshot<R: Runtime>(
    app: AppHandle<R>,
    draft_id: String,
    expected_revision: u64,
) -> std::result::Result<tauri::ipc::Response, String> {
    let spool = app.state::<AppState>().spool.clone();
    let bytes = tauri::async_runtime::spawn_blocking(move || {
        spool
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?
            .read_ordinary_draft_screenshot(&draft_id, expected_revision)
    })
    .await
    .map_err(|_| command_error(CaptureError::StorageUnavailable))?
    .map_err(command_error)?;
    Ok(tauri::ipc::Response::new(bytes))
}

/// Replace a composing draft's screenshot with the panel's flattened PNG.
#[tauri::command]
pub async fn replace_draft_screenshot<R: Runtime>(
    app: AppHandle<R>,
    request: tauri::ipc::Request<'_>,
) -> std::result::Result<crate::spool::OrdinaryDraft, String> {
    let (draft_id, expected_revision) =
        replacement_request_headers(request.headers()).map_err(command_error)?;
    let bytes = replacement_body_bytes(request.body())
        .map_err(command_error)?
        .to_vec();
    tauri::async_runtime::spawn_blocking(move || {
        let state = app.state::<AppState>();
        let mut spool = state
            .spool
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        screenshot_capture::replace_draft_screenshot_bytes(
            &mut spool,
            &draft_id,
            expected_revision,
            bytes,
        )
    })
    .await
    .map_err(|_| command_error(CaptureError::StorageUnavailable))?
    .map_err(command_error)
}

async fn request_screenshot_file<R: Runtime>(app: &AppHandle<R>) -> Result<Option<std::fs::File>> {
    #[cfg(target_os = "linux")]
    {
        crate::region_capture::request(app).await
    }
    #[cfg(not(target_os = "linux"))]
    {
        let _ = app;
        Err(CaptureError::ScreenshotUnavailable)
    }
}

#[tauri::command]
pub fn save_annotation_text(
    state: State<'_, AppState>,
    parent_capture_id: String,
    mut text: String,
) -> std::result::Result<CaptureReceipt, String> {
    let result = state
        .spool
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)
        .and_then(|mut spool| spool.save_annotation_text(&parent_capture_id, &text));
    text.zeroize();
    if result.is_ok() {
        state.delivery.wake();
    }
    result.map_err(command_error)
}

#[tauri::command]
pub fn update_annotation_draft(
    state: State<'_, AppState>,
    parent_capture_id: String,
    mut draft: String,
) -> std::result::Result<(), String> {
    let result = state
        .spool
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)
        .and_then(|mut spool| spool.update_annotation_draft(&parent_capture_id, &draft));
    draft.zeroize();
    result.map_err(command_error)
}

#[tauri::command]
pub fn list_pending_annotation_intents(
    state: State<'_, AppState>,
) -> std::result::Result<Vec<PendingAnnotationIntent>, String> {
    state
        .spool
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)
        .and_then(|spool| spool.list_pending_annotation_intents())
        .map_err(command_error)
}

#[tauri::command]
pub fn discard_annotation_intent(
    state: State<'_, AppState>,
    parent_capture_id: String,
) -> std::result::Result<(), String> {
    state
        .spool
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)
        .and_then(|mut spool| spool.discard_annotation_intent(&parent_capture_id))
        .map_err(command_error)
}

#[tauri::command]
pub async fn stop_audio_capture_for_annotation<R: Runtime>(
    app: AppHandle<R>,
    parent_capture_id: String,
) -> std::result::Result<AudioCaptureReceipt, String> {
    tauri::async_runtime::spawn_blocking(move || {
        let state = app.state::<AppState>();
        let result = state
            .spool
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)
            .and_then(|mut spool| {
                let interrupted = state.audio.current_recording_interrupted()?;
                let result = state
                    .audio
                    .stop_and_save_annotation(&mut spool, &parent_capture_id);
                recover_audio_after_failed_finalize(&state.audio, &mut spool, &result);
                result.map(|mut receipt| {
                    if interrupted {
                        receipt.warning = Some(
                            "Interrupted recording: the recovered audio prefix was saved."
                                .to_owned(),
                        );
                    }
                    receipt
                })
            });
        if result.is_ok() {
            state.delivery.wake();
        }
        result
    })
    .await
    .map_err(|_| command_error(CaptureError::StorageUnavailable))?
    .map_err(command_error)
}

#[tauri::command]
pub fn list_capture_receipts(
    state: State<'_, AppState>,
    limit: u32,
) -> std::result::Result<Vec<CaptureReceipt>, String> {
    state
        .spool
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)
        .and_then(|spool| spool.list_capture_receipts(limit))
        .map_err(command_error)
}

/// Decrypts every capture asked for, so it stays off the main thread.
#[tauri::command]
pub async fn list_capture_summaries<R: Runtime>(
    app: AppHandle<R>,
    capture_ids: Vec<String>,
) -> std::result::Result<Vec<CaptureSummary>, String> {
    tauri::async_runtime::spawn_blocking(move || {
        app.state::<AppState>()
            .spool
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?
            .capture_summaries(&capture_ids)
    })
    .await
    .map_err(|_| command_error(CaptureError::StorageUnavailable))?
    .map_err(command_error)
}

#[tauri::command]
pub fn list_pending_append_intents(
    state: State<'_, AppState>,
) -> std::result::Result<Vec<PendingAppendIntent>, String> {
    state
        .spool
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)
        .and_then(|spool| spool.list_pending_append_intents())
        .map_err(command_error)
}

#[tauri::command]
pub fn acknowledge_append_intent(
    state: State<'_, AppState>,
    capture_id: String,
) -> std::result::Result<(), String> {
    let result = state
        .spool
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)
        .and_then(|mut spool| spool.acknowledge_append_intent(&capture_id));
    if result.is_ok() {
        state.delivery.wake();
    }
    result.map_err(command_error)
}

#[tauri::command]
pub fn get_capture(
    state: State<'_, AppState>,
    capture_id: String,
) -> std::result::Result<DecryptedCapture, String> {
    state
        .spool
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)
        .and_then(|spool| spool.get_capture(&capture_id))
        .map_err(command_error)
}

#[tauri::command]
pub fn delete_capture(
    state: State<'_, AppState>,
    capture_id: String,
) -> std::result::Result<DeleteReceipt, String> {
    state
        .spool
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)
        .and_then(|mut spool| spool.delete_capture(&capture_id))
        .map_err(command_error)
}

#[derive(serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct NativeRecoveryExport {
    cancelled: bool,
    capture_count: u32,
    part_count: u32,
}

#[derive(serde::Serialize)]
pub struct NativeRecoveryImport {
    cancelled: bool,
    #[serde(flatten)]
    receipt: crate::spool::RecoverySetImportReceipt,
}

fn empty_import_receipt() -> crate::spool::RecoverySetImportReceipt {
    crate::spool::RecoverySetImportReceipt {
        imported_count: 0,
        skipped_count: 0,
        completed_parts: 0,
        total_parts: 0,
        complete: true,
        draft_restored: false,
        draft_conflict: false,
        error_code: None,
    }
}

#[tauri::command]
pub async fn export_recovery<R: Runtime>(
    app: AppHandle<R>,
    mut passphrase: String,
) -> std::result::Result<NativeRecoveryExport, String> {
    let result = async {
        let Some(destination) = choose_recovery_export_path(&app).await? else {
            return Ok(NativeRecoveryExport {
                cancelled: true,
                capture_count: 0,
                part_count: 0,
            });
        };
        let passphrase = Zeroizing::new(std::mem::take(&mut passphrase));
        let spool = app.state::<AppState>().spool.clone();
        let receipt = tauri::async_runtime::spawn_blocking(move || {
            let snapshot = spool
                .lock()
                .map_err(|_| CaptureError::RecoveryUnavailable)?
                .recovery_set_snapshot()?;
            // Hashing/KDF/encryption never holds the live spool mutex.
            snapshot.export(&destination, &passphrase)
        })
        .await
        .map_err(|_| CaptureError::RecoveryUnavailable)??;
        Ok(NativeRecoveryExport {
            cancelled: false,
            capture_count: receipt.capture_count,
            part_count: receipt.part_count,
        })
    }
    .await;
    passphrase.zeroize();
    result.map_err(command_error)
}

#[tauri::command]
pub async fn import_recovery<R: Runtime>(
    app: AppHandle<R>,
    mut passphrase: String,
) -> std::result::Result<NativeRecoveryImport, String> {
    let result = async {
        let Some(source) = choose_recovery_import_path(&app).await? else {
            return Ok(NativeRecoveryImport {
                cancelled: true,
                receipt: empty_import_receipt(),
            });
        };
        let passphrase = Zeroizing::new(std::mem::take(&mut passphrase));
        let spool = app.state::<AppState>().spool.clone();
        let receipt = tauri::async_runtime::spawn_blocking(move || {
            if source
                .extension()
                .is_some_and(|extension| extension == "pcrs")
            {
                // Preflight every authenticated part before the first mutation.
                let mut import = crate::spool::RecoverySetImport::open(&source, &passphrase)?;
                let mut guard = spool
                    .lock()
                    .map_err(|_| CaptureError::RecoveryUnavailable)?;
                import.import_into(&mut guard)
            } else {
                let (imported_count, skipped_count) = spool
                    .lock()
                    .map_err(|_| CaptureError::RecoveryUnavailable)?
                    .import_recovery_archive(&source, &passphrase)?;
                Ok(crate::spool::RecoverySetImportReceipt {
                    imported_count,
                    skipped_count,
                    completed_parts: 1,
                    total_parts: 1,
                    ..empty_import_receipt()
                })
            }
        })
        .await
        .map_err(|_| CaptureError::RecoveryUnavailable)??;
        Ok(NativeRecoveryImport {
            cancelled: false,
            receipt,
        })
    }
    .await;
    passphrase.zeroize();
    if result.is_ok() {
        app.state::<AppState>().delivery.wake();
    }
    result.map_err(command_error)
}

#[tauri::command]
pub async fn connect_pandatask<R: Runtime>(
    app: AppHandle<R>,
    rest_root: String,
    username: String,
    password: String,
) -> std::result::Result<crate::spool::ConnectionProfile, String> {
    let password = Zeroizing::new(password);
    tauri::async_runtime::spawn_blocking(move || {
        let state = app.state::<AppState>();
        let mut profile = None;
        let mut error = None;
        state
            .audio
            .while_idle(|| {
                match state.delivery.connect(&rest_root, &username, password) {
                    Ok(connected) => profile = Some(connected),
                    Err(failure) => error = Some(failure.code().to_owned()),
                }
                Ok(())
            })
            .map_err(command_error)?;
        if let Some(error) = error {
            return Err(error);
        }
        state
            .spool
            .lock()
            .map_err(|_| command_error(CaptureError::StorageUnavailable))?
            .retry_capture_delivery()
            .map_err(command_error)?;
        state.delivery.wake();
        profile.ok_or_else(|| "transport_unavailable".to_owned())
    })
    .await
    .map_err(|_| "transport_unavailable".to_owned())?
}

#[tauri::command]
pub async fn get_delivery_status<R: Runtime>(
    app: AppHandle<R>,
) -> std::result::Result<crate::spool::CaptureConnectionStatus, String> {
    with_spool(app, |spool| spool.capture_connection_status()).await
}

#[tauri::command]
pub async fn retry_delivery<R: Runtime>(
    app: AppHandle<R>,
) -> std::result::Result<crate::spool::CaptureConnectionStatus, String> {
    let result = with_spool(app.clone(), |spool| {
        spool.retry_capture_delivery()?;
        spool.capture_connection_status()
    })
    .await;
    if result.is_ok() {
        app.state::<AppState>().delivery.wake();
    }
    result
}

#[tauri::command]
pub async fn select_capture_profile<R: Runtime>(
    app: AppHandle<R>,
    profile_id: Option<String>,
) -> std::result::Result<crate::spool::CaptureConnectionStatus, String> {
    let worker = app.clone();
    let result = tauri::async_runtime::spawn_blocking(move || {
        let state = worker.state::<AppState>();
        state.audio.while_idle(|| {
            let mut spool = state
                .spool
                .lock()
                .map_err(|_| CaptureError::StorageUnavailable)?;
            spool.select_connection_profile(profile_id.as_deref())?;
            spool.capture_connection_status()
        })
    })
    .await
    .map_err(|_| command_error(CaptureError::StorageUnavailable))?
    .map_err(command_error);
    if result.is_ok() {
        app.state::<AppState>().delivery.wake();
    }
    result
}

#[tauri::command]
pub async fn list_capture_destinations<R: Runtime>(
    app: AppHandle<R>,
    limit: u32,
) -> std::result::Result<Vec<crate::spool::CaptureDestination>, String> {
    with_spool(app, move |spool| spool.capture_destinations(limit)).await
}

#[tauri::command]
pub async fn assign_capture_profile<R: Runtime>(
    app: AppHandle<R>,
    capture_id: String,
    profile_id: String,
) -> std::result::Result<(), String> {
    let result = with_spool(app.clone(), move |spool| {
        spool.assign_capture_destination(&capture_id, &profile_id)
    })
    .await;
    if result.is_ok() {
        app.state::<AppState>().delivery.wake();
    }
    result
}

#[tauri::command]
pub async fn create_screenshot_upload_copy<R: Runtime>(
    app: AppHandle<R>,
    capture_id: String,
) -> std::result::Result<CaptureReceipt, String> {
    with_spool(app, move |spool| {
        spool.create_screenshot_upload_copy(&capture_id)
    })
    .await
}

#[tauri::command]
pub async fn get_capture_storage_status<R: Runtime>(
    app: AppHandle<R>,
) -> std::result::Result<crate::spool::CaptureStorageStatus, String> {
    with_spool(app, |spool| spool.capture_storage_status()).await
}

#[tauri::command]
pub async fn remove_accepted_local_capture<R: Runtime>(
    app: AppHandle<R>,
    capture_id: String,
) -> std::result::Result<DeleteReceipt, String> {
    with_spool(app, move |spool| {
        spool.remove_accepted_local_capture(&capture_id)
    })
    .await
}

#[tauri::command]
pub async fn open_capture_note<R: Runtime>(
    app: AppHandle<R>,
    capture_id: String,
) -> std::result::Result<(), String> {
    tauri::async_runtime::spawn_blocking(move || {
        let url = app
            .state::<AppState>()
            .delivery
            .accepted_note_url(&capture_id)
            .map_err(|error| error.code().to_owned())?;
        let mut child = std::process::Command::new("xdg-open")
            .arg(url.as_str())
            .stdin(std::process::Stdio::null())
            .stdout(std::process::Stdio::null())
            .stderr(std::process::Stdio::null())
            .spawn()
            .map_err(|_| command_error(CaptureError::BrowserLaunchFailed))?;
        child
            .wait()
            .map_err(|_| command_error(CaptureError::BrowserLaunchFailed))?
            .success()
            .then_some(())
            .ok_or_else(|| command_error(CaptureError::BrowserLaunchFailed))
    })
    .await
    .map_err(|_| command_error(CaptureError::BrowserLaunchFailed))?
}

async fn with_spool<R: Runtime, T: Send + 'static>(
    app: AppHandle<R>,
    operation: impl FnOnce(&mut Spool<DesktopKeyProvider>) -> Result<T> + Send + 'static,
) -> std::result::Result<T, String> {
    let spool = app.state::<AppState>().spool.clone();
    tauri::async_runtime::spawn_blocking(move || {
        let mut guard = spool.lock().map_err(|_| CaptureError::StorageUnavailable)?;
        operation(&mut guard)
    })
    .await
    .map_err(|_| command_error(CaptureError::StorageUnavailable))?
    .map_err(command_error)
}

#[tauri::command]
pub fn show_capture_window<R: Runtime>(app: AppHandle<R>) -> std::result::Result<(), String> {
    show_window(&app).map_err(command_error)
}

pub(crate) fn open_quick_capture<R: Runtime>(app: &AppHandle<R>) -> Result<()> {
    *app.state::<AppState>()
        .pending_activation_token
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)? = None;
    queue_quick_capture(app)
}

fn queue_quick_capture<R: Runtime>(app: &AppHandle<R>) -> Result<()> {
    app.state::<AppState>()
        .quick_capture_pending
        .store(true, Ordering::Release);
    capture_windows::tell_panel(app, "capture-open-quick-capture", ())
}

/// Retain the one-use portal token until the renderer has made the editor
/// focusable. Applying it to the compact, non-focusable toolbar wastes activation.
#[cfg(all(target_os = "linux", feature = "desktop"))]
pub(crate) fn open_quick_capture_with_token<R: Runtime>(app: &AppHandle<R>, token: Option<String>) {
    let state = app.state::<AppState>();
    let Ok(mut pending) = state.pending_activation_token.lock() else {
        return;
    };
    *pending = token;
    drop(pending);
    let _ = queue_quick_capture(app);
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
pub(crate) fn request_selection_review<R: Runtime>(app: &AppHandle<R>) {
    request_selection_review_with_token(app, None);
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
pub(crate) fn request_selection_review_with_token<R: Runtime>(
    app: &AppHandle<R>,
    mut token: Option<String>,
) {
    if SCREENSHOT_PENDING.load(Ordering::Acquire)
        || app
            .state::<AppState>()
            .selection_capture_pending
            .swap(true, Ordering::AcqRel)
    {
        return;
    }
    let app = app.clone();
    tauri::async_runtime::spawn(async move {
        let state = app.state::<AppState>();
        let reset = SelectionCapturePendingReset(&state.selection_capture_pending);
        let has_pending = match state.selection_review.lock() {
            Ok(pending) => pending.is_some(),
            Err(_) => return,
        };
        if !has_pending {
            // This is the same bounded AT-SPI/PRIMARY reader used by the pencil.
            // Snapshot first: the following open event may focus Capture.
            let selection =
                crate::note_selection::read_for_note(&app, &mut token, ReadThrough::Toolbar)
                    .await
                    .unwrap_or(NoteSelection::Unavailable);
            let Ok(mut pending) = state.selection_review.lock() else {
                return;
            };
            *pending = Some(PendingSelectionReview {
                request_id: uuid::Uuid::now_v7().to_string(),
                selection,
            });
        }
        drop(reset);
        open_quick_capture_with_token(&app, token);
    });
}

#[tauri::command]
pub fn consume_quick_capture_request(state: State<'_, AppState>) -> Option<QuickCaptureRequest> {
    let open = state.quick_capture_pending.swap(false, Ordering::AcqRel);
    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    if let Ok(pending) = state.selection_review.lock()
        && let Some(review) = pending.as_ref()
    {
        return Some(QuickCaptureRequest::Selection {
            request_id: review.request_id.clone(),
        });
    }
    open.then_some(QuickCaptureRequest::Open)
}

#[tauri::command]
pub async fn hide_capture_window<R: Runtime>(app: AppHandle<R>) -> std::result::Result<(), String> {
    note_toolbar_place(&app).await;
    app.state::<AppState>()
        .audio
        .while_idle(|| {
            close_panel(&app)?;
            capture_windows::toolbar(&app)?
                .hide()
                .map_err(|_| CaptureError::StorageUnavailable)
        })
        .map_err(command_error)
}

/// Used by the Linux tray's explicit Hide action. It shares the same audio
/// guard as the webview command, so a tray action cannot hide an active or
/// finalizing recording behind the user's back.
pub(crate) fn hide_window_if_audio_idle<R: Runtime>(app: &AppHandle<R>) -> Result<()> {
    // The frontend owns the flush/recording decision; taking the operation
    // mutex here could stall GTK while a recording is being finalized.
    capture_windows::tell_panel(app, "capture-lifecycle-request", "hide")
}

/// The window manager asked to close the panel. Its renderer protects the
/// newest typing first and then hides it; Capture keeps running.
pub(crate) fn close_panel_safely<R: Runtime>(app: &AppHandle<R>) {
    let _ = capture_windows::tell_panel(app, "capture-lifecycle-request", "close");
}

/// A tray quit must never silently lose a recording. When audio is active or
/// finalizing, raise Capture and emit only a redacted status token; no capture
/// text, file, device, or spool metadata crosses this event boundary.
pub(crate) fn quit_from_tray<R: Runtime>(app: &AppHandle<R>) {
    match app.state::<AppState>().audio.status() {
        Ok(status) if status.state != crate::audio_capture::AudioRecordingState::Idle => {
            let _ = capture_windows::tell_panel(app, "capture-tray-quit-blocked", ());
        }
        // A panel that never started has no draft to protect and cannot answer.
        Ok(_)
            if app
                .state::<AppState>()
                .toolbar_state
                .lock()
                .is_ok_and(|toolbar| toolbar.is_none()) =>
        {
            let app = app.clone();
            tauri::async_runtime::spawn(async move {
                let _ = complete_exit(app).await;
            });
        }
        Ok(_) => {
            let _ = capture_windows::tell_panel(app, "capture-lifecycle-request", "quit");
        }
        // If the recorder state cannot be read, retain the process and make
        // the visible window the recovery route rather than guessing it safe.
        Err(_) => {
            let _ = capture_windows::tell_panel(app, "capture-tray-quit-blocked", ());
        }
    }
}

#[tauri::command]
pub fn get_capture_preferences(
    state: State<'_, AppState>,
) -> std::result::Result<Preferences, String> {
    state
        .preferences
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)
        .map(|preferences| preferences.get())
        .map_err(command_error)
}

#[tauri::command]
pub fn update_capture_preferences<R: Runtime>(
    app: AppHandle<R>,
    state: State<'_, AppState>,
    update: PreferencesUpdate,
) -> std::result::Result<Preferences, String> {
    let current = state
        .preferences
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)
        .map(|preferences| preferences.get())
        .map_err(command_error)?;
    let mut next = current.clone();
    next.apply_update(update.clone()).map_err(command_error)?;
    next.validate().map_err(command_error)?;

    let saved = state
        .preferences
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)
        .and_then(|mut preferences| preferences.update(update))
        .map_err(command_error)?;
    state
        .spool
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)
        .and_then(|mut spool| spool.set_client_name(saved.effective_client_name()))
        .map_err(command_error)?;

    if next.always_on_top != current.always_on_top {
        // Compositors are allowed to decline pinning. The durable preference
        // is authoritative and will be retried whenever Capture is shown.
        for label in [capture_windows::TOOLBAR, capture_windows::PANEL] {
            let Some(window) = app.get_webview_window(label) else {
                continue;
            };
            let _ = window.set_always_on_top(saved.always_on_top);
            #[cfg(target_os = "linux")]
            {
                let updating = window.clone();
                let _ = window.run_on_main_thread(move || {
                    crate::kwin::request(&updating, Some(saved.always_on_top), false)
                });
            }
        }
    }
    Ok(saved)
}

#[cfg(feature = "desktop")]
#[tauri::command]
pub fn get_release_status() -> std::result::Result<ReleaseStatus, String> {
    #[cfg(target_os = "linux")]
    {
        crate::release::status().map_err(command_error)
    }
    #[cfg(not(target_os = "linux"))]
    {
        Ok(ReleaseStatus {
            managed: false,
            running_version: env!("CARGO_PKG_VERSION").to_owned(),
            current_version: None,
            previous_version: None,
            rollback_available: false,
            last_operation: None,
        })
    }
}

#[cfg(feature = "desktop")]
#[tauri::command]
pub fn check_for_release_update(
    state: State<'_, AppState>,
) -> std::result::Result<UpdateCheck, String> {
    #[cfg(target_os = "linux")]
    {
        *state
            .release_update
            .lock()
            .map_err(|_| command_error(CaptureError::StorageUnavailable))? = None;
        let checked = crate::release::check_update().map_err(command_error)?;
        if checked.available {
            *state
                .release_update
                .lock()
                .map_err(|_| command_error(CaptureError::StorageUnavailable))? =
                Some(checked.clone());
        }
        Ok(checked)
    }
    #[cfg(not(target_os = "linux"))]
    {
        let _ = state;
        Err("Capture release updates are unavailable on this platform.".to_owned())
    }
}

#[cfg(feature = "desktop")]
#[tauri::command]
pub fn apply_release_update<R: Runtime>(
    app: AppHandle<R>,
    state: State<'_, AppState>,
) -> std::result::Result<ReleaseAction, String> {
    #[cfg(target_os = "linux")]
    {
        let checked = state
            .release_update
            .lock()
            .map_err(|_| command_error(CaptureError::StorageUnavailable))?
            .take()
            .ok_or_else(|| "Check and review the signed release before applying it.".to_owned())?;
        if let Err(error) = state.audio.while_idle(|| {
            crate::release::spawn_apply(&checked.review_fingerprint)?;
            app.exit(0);
            Ok(())
        }) {
            if let Ok(mut frozen) = state.release_update.lock() {
                *frozen = Some(checked);
            }
            return Err(command_error(error));
        }
        Ok(ReleaseAction {
            restart_required: true,
        })
    }
    #[cfg(not(target_os = "linux"))]
    {
        let _ = app;
        Err("Capture release updates are unavailable on this platform.".to_owned())
    }
}

#[cfg(feature = "desktop")]
#[tauri::command]
pub fn rollback_release<R: Runtime>(
    app: AppHandle<R>,
    state: State<'_, AppState>,
) -> std::result::Result<ReleaseAction, String> {
    #[cfg(target_os = "linux")]
    {
        state
            .audio
            .while_idle(|| {
                crate::release::spawn_rollback()?;
                app.exit(0);
                Ok(())
            })
            .map_err(command_error)?;
        Ok(ReleaseAction {
            restart_required: true,
        })
    }
    #[cfg(not(target_os = "linux"))]
    {
        let _ = app;
        Err("Capture rollback is unavailable on this platform.".to_owned())
    }
}

/// Run window work on GTK's main thread and wait for its answer.
async fn on_main_thread<R: Runtime>(
    app: &AppHandle<R>,
    work: impl FnOnce(&AppHandle<R>) -> Result<()> + Send + 'static,
) -> std::result::Result<(), String> {
    let (sender, mut receiver) = tauri::async_runtime::channel(1);
    let target = app.clone();
    app.run_on_main_thread(move || {
        let _ = sender.try_send(work(&target));
    })
    .map_err(|_| command_error(CaptureError::StorageUnavailable))?;
    receiver
        .recv()
        .await
        .ok_or_else(|| command_error(CaptureError::StorageUnavailable))?
        .map_err(command_error)
}

/// Show or hide the panel. The toolbar keeps its size and position.
#[tauri::command]
pub async fn set_panel_open<R: Runtime>(
    app: AppHandle<R>,
    open: bool,
) -> std::result::Result<(), String> {
    on_main_thread(&app, move |app| {
        if open {
            open_panel(app)
        } else {
            close_panel(app)
        }
    })
    .await
}

/// Give the panel room for a marked-up picture, or return it to its
/// remembered composing size. The toolbar is never touched.
#[tauri::command]
pub async fn set_panel_markup<R: Runtime>(
    app: AppHandle<R>,
    open: bool,
    width: f64,
    height: f64,
) -> std::result::Result<(), String> {
    on_main_thread(&app, move |app| {
        apply_panel_markup(app, open, width, height)
    })
    .await
}

/// Let the toolbar take the keyboard while it shows its screenshot actions.
#[tauri::command]
pub async fn set_toolbar_menu<R: Runtime>(
    app: AppHandle<R>,
    open: bool,
) -> std::result::Result<(), String> {
    on_main_thread(&app, move |app| focus_toolbar(app, open)).await
}

/// The toolbar passes a click on; the panel's renderer decides what happens.
/// `passage` is the one the toolbar showed at the time.
#[tauri::command]
pub fn request_panel_action<R: Runtime>(
    app: AppHandle<R>,
    action: ToolbarAction,
    passage: Option<u32>,
) -> std::result::Result<(), String> {
    capture_windows::tell_panel(&app, "capture-toolbar-action", (action, passage))
        .map_err(command_error)
}

/// The panel tells the toolbar what to show. The last state is kept for a
/// toolbar that starts listening later.
#[tauri::command]
pub fn publish_toolbar_state<R: Runtime>(
    app: AppHandle<R>,
    state: State<'_, AppState>,
    toolbar: ToolbarState,
) -> std::result::Result<(), String> {
    *state
        .toolbar_state
        .lock()
        .map_err(|_| command_error(CaptureError::StorageUnavailable))? = Some(toolbar.clone());
    app.emit_to(capture_windows::TOOLBAR, "capture-toolbar-state", toolbar)
        .map_err(|_| command_error(CaptureError::StorageUnavailable))
}

#[tauri::command]
pub fn get_toolbar_state(
    state: State<'_, AppState>,
) -> std::result::Result<Option<ToolbarState>, String> {
    state
        .toolbar_state
        .lock()
        .map(|toolbar| toolbar.clone())
        .map_err(|_| command_error(CaptureError::StorageUnavailable))
}

/// Each window drags itself: the caller is the window whose bar was pressed.
#[tauri::command]
pub fn start_widget_drag<R: Runtime>(
    window: tauri::WebviewWindow<R>,
) -> std::result::Result<(), String> {
    window
        .start_dragging()
        .map_err(|_| command_error(CaptureError::StorageUnavailable))
}

/// The toolbar has one size, whatever it shows, so it stays where it was put.
pub(crate) fn shape_toolbar<R: Runtime>(app: &AppHandle<R>) -> Result<()> {
    let size = LogicalSize::new(
        f64::from(capture_windows::TOOLBAR_WIDTH),
        f64::from(capture_windows::TOOLBAR_CIRCLE),
    );
    shape_window(&capture_windows::toolbar(app)?, size, size, false)?;
    reach_toolbar(app, 0, false)?;
    focus_toolbar(app, false)
}

/// Say how much of its window the toolbar fills. Everything else is empty, and
/// clicks there go to whatever is underneath.
#[tauri::command]
pub async fn set_toolbar_reach<R: Runtime>(
    app: AppHandle<R>,
    width: u32,
    left: bool,
) -> std::result::Result<(), String> {
    on_main_thread(&app, move |app| reach_toolbar(app, width, left)).await
}

/// Call on GTK's main thread.
fn reach_toolbar<R: Runtime>(app: &AppHandle<R>, width: u32, left: bool) -> Result<()> {
    #[cfg(all(target_os = "linux", feature = "desktop"))]
    {
        use gtk::{cairo, prelude::WidgetExt};
        let (x, width) = capture_windows::visible_toolbar(width, left);
        let visible = cairo::RectangleInt::new(x, 0, width, capture_windows::TOOLBAR_CIRCLE);
        capture_windows::toolbar(app)?
            .gtk_window()
            .map_err(|_| CaptureError::StorageUnavailable)?
            .input_shape_combine_region(Some(&cairo::Region::create_rectangle(&visible)));
    }
    #[cfg(not(all(target_os = "linux", feature = "desktop")))]
    let _ = (app, width, left);
    Ok(())
}

fn focus_toolbar<R: Runtime>(app: &AppHandle<R>, menu_open: bool) -> Result<()> {
    let window = capture_windows::toolbar(app)?;
    set_accepts_focus(&window, menu_open)?;
    #[cfg(target_os = "linux")]
    crate::kwin::request(&window, None, menu_open);
    app.state::<AppState>()
        .toolbar_accepts_focus
        .store(menu_open, Ordering::Release);
    if menu_open {
        present(app, &window)?;
    }
    Ok(())
}

/// Open the panel for a caller that already holds the shortcut's token.
#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
/// The toolbar was hidden and came up only for a selection to be read.
#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
static TOOLBAR_CAME_TO_READ: AtomicBool = AtomicBool::new(false);

/// Give one of our windows the keyboard without opening anything. Call on GTK's
/// main thread.
#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
pub(crate) fn focus_toolbar_to_read<R: Runtime>(
    app: &AppHandle<R>,
    token: Option<String>,
) -> Result<tauri::WebviewWindow<R>> {
    use gtk::prelude::GtkWindowExt;
    TOOLBAR_CAME_TO_READ.store(false, Ordering::Release);
    for window in [capture_windows::toolbar(app)?, capture_windows::panel(app)?] {
        if window.gtk_window().is_ok_and(|native| native.is_active()) {
            return Ok(window);
        }
    }
    let toolbar = capture_windows::toolbar(app)?;
    if !toolbar.is_visible().unwrap_or(true) {
        TOOLBAR_CAME_TO_READ.store(true, Ordering::Release);
        show_window(app)?;
    }
    crate::window_activation::present_for_input(&toolbar, token.as_deref())?;
    Ok(toolbar)
}

/// The toolbar takes the keyboard only while it is needed.
#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
pub(crate) fn rest_toolbar<R: Runtime>(app: &AppHandle<R>) {
    if !app
        .state::<AppState>()
        .toolbar_accepts_focus
        .load(Ordering::Acquire)
        && let Ok(toolbar) = capture_windows::toolbar(app)
    {
        let _ = set_accepts_focus(&toolbar, false);
    }
}

pub(crate) fn open_panel_with_token<R: Runtime>(
    app: &AppHandle<R>,
    token: Option<String>,
) -> Result<()> {
    if token.is_some() {
        *app.state::<AppState>()
            .pending_activation_token
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)? = token;
    }
    open_panel(app)
}

fn open_panel<R: Runtime>(app: &AppHandle<R>) -> Result<()> {
    // Opened during a screenshot, the panel would be in the picture. Ask first
    // and look second, so that a screenshot ending in between is not missed.
    PANEL_WANTED.store(true, Ordering::Release);
    if SCREENSHOT_PENDING.load(Ordering::Acquire) {
        return Ok(());
    }
    PANEL_WANTED.store(false, Ordering::Release);
    let window = capture_windows::panel(app)?;
    let opening = !window
        .is_visible()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    set_accepts_focus(&window, true)?;
    if opening {
        let minimum = LogicalSize::new(EXPANDED_MIN_WIDTH, EXPANDED_MIN_HEIGHT);
        shape_window(&window, expanded_widget_size(app)?, minimum, true)?;
        let _ = window.set_always_on_top(always_on_top(app)?);
        #[cfg(target_os = "linux")]
        crate::kwin::place_panel_beside_toolbar();
        window
            .show()
            .map_err(|_| CaptureError::StorageUnavailable)?;
    }
    present(app, &window)
}

fn close_panel<R: Runtime>(app: &AppHandle<R>) -> Result<()> {
    PANEL_WANTED.store(false, Ordering::Release);
    let window = capture_windows::panel(app)?;
    let remembered = if window
        .is_visible()
        .map_err(|_| CaptureError::StorageUnavailable)?
    {
        remember_expanded_size(app, &window)
    } else {
        Ok(())
    };
    app.state::<AppState>()
        .preferences
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)?
        .set_panel_markup(None);
    remembered?;
    window.hide().map_err(|_| CaptureError::StorageUnavailable)
}

fn set_accepts_focus<R: Runtime>(
    window: &tauri::WebviewWindow<R>,
    accepts_focus: bool,
) -> Result<()> {
    #[cfg(target_os = "linux")]
    return crate::window_activation::set_focusable(window, accepts_focus);
    #[cfg(not(target_os = "linux"))]
    window
        .set_focusable(accepts_focus)
        .map_err(|_| CaptureError::StorageUnavailable)
}

/// Bring a window forward for typing, with the shortcut's one-use token if any.
fn present<R: Runtime>(app: &AppHandle<R>, window: &tauri::WebviewWindow<R>) -> Result<()> {
    if SCREENSHOT_PENDING.load(Ordering::Acquire) {
        return Ok(());
    }
    let token = app
        .state::<AppState>()
        .pending_activation_token
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)?
        .take();
    #[cfg(target_os = "linux")]
    let _ = crate::window_activation::present_for_input(window, token.as_deref());
    #[cfg(not(target_os = "linux"))]
    {
        let _ = token;
        let _ = window.set_focus();
    }
    Ok(())
}

fn shape_window<R: Runtime>(
    window: &tauri::WebviewWindow<R>,
    size: LogicalSize<f64>,
    minimum: LogicalSize<f64>,
    resizable: bool,
) -> Result<()> {
    #[cfg(all(target_os = "linux", feature = "desktop"))]
    {
        use gtk::prelude::{ContainerExt, GtkWindowExt, WidgetExt};

        // Callers are on GTK's main thread. Configure the native surface here;
        // a with_webview callback must not silently skip geometry when a
        // nested window lookup fails.
        let native = window
            .gtk_window()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let container = window
            .default_vbox()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        // Wry packs the sole WebKit view directly into this GtkBox.
        // `-1` restores WebKit's 200px natural request, so clear both
        // requests to a real 1px minimum before resizing the toplevel.
        container.set_size_request(1, 1);
        for child in container.children() {
            child.set_size_request(1, 1);
        }
        let hints = gtk::gdk::Geometry::new(
            minimum.width as i32,
            minimum.height as i32,
            0,
            0,
            0,
            0,
            1,
            1,
            0.,
            0.,
            gtk::gdk::Gravity::NorthWest,
        );
        native.set_resizable(resizable);
        native.set_geometry_hints(
            None::<&gtk::Widget>,
            Some(&hints),
            gtk::gdk::WindowHints::MIN_SIZE,
        );
        native.resize(size.width as i32, size.height as i32);
        if std::env::var("PANDATASK_CAPTURE_WINDOW_DIAGNOSTICS").as_deref() == Ok("1") {
            let (width, height) = native.size();
            eprintln!(
                "[capture-window] window={} resizable={} requested={}x{} gtk-current={width}x{height}",
                window.label(),
                native.is_resizable(),
                size.width,
                size.height
            );
        }
    }
    #[cfg(not(all(target_os = "linux", feature = "desktop")))]
    {
        window
            .set_min_size(Some(minimum))
            .map_err(|_| CaptureError::StorageUnavailable)?;
        window
            .set_resizable(resizable)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        window
            .set_size(size)
            .map_err(|_| CaptureError::StorageUnavailable)?;
    }
    Ok(())
}

fn always_on_top<R: Runtime>(app: &AppHandle<R>) -> Result<bool> {
    Ok(app
        .state::<AppState>()
        .preferences
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)?
        .get()
        .always_on_top)
}

const MARKUP_WORK_AREA_MARGIN: f64 = 16.0;

fn panel_work_area<R: Runtime>(
    window: &tauri::WebviewWindow<R>,
) -> Result<(tauri::PhysicalRect<i32, u32>, f64)> {
    let monitor = window
        .current_monitor()
        .ok()
        .flatten()
        .or_else(|| window.primary_monitor().ok().flatten())
        .ok_or(CaptureError::StorageUnavailable)?;
    Ok((*monitor.work_area(), monitor.scale_factor()))
}

fn bounded_markup_size(
    wanted: LogicalSize<f64>,
    work_area: tauri::PhysicalRect<i32, u32>,
    scale_factor: f64,
) -> LogicalSize<f64> {
    let scale = if scale_factor.is_finite() && scale_factor > 0.0 {
        scale_factor
    } else {
        1.0
    };
    let width_limit = (f64::from(work_area.size.width) / scale - 2.0 * MARKUP_WORK_AREA_MARGIN)
        .max(EXPANDED_MIN_WIDTH);
    let height_limit = (f64::from(work_area.size.height) / scale - 2.0 * MARKUP_WORK_AREA_MARGIN)
        .max(EXPANDED_MIN_HEIGHT);
    let width = if wanted.width.is_finite() {
        wanted.width.clamp(EXPANDED_MIN_WIDTH, width_limit)
    } else {
        EXPANDED_MIN_WIDTH
    };
    let height = if wanted.height.is_finite() {
        wanted.height.clamp(EXPANDED_MIN_HEIGHT, height_limit)
    } else {
        EXPANDED_MIN_HEIGHT
    };
    LogicalSize::new(width, height)
}

fn apply_panel_markup<R: Runtime>(
    app: &AppHandle<R>,
    open: bool,
    width: f64,
    height: f64,
) -> Result<()> {
    let window = capture_windows::panel(app)?;
    let size = if open {
        // A size set by hand is what the panel returns to.
        if window.is_visible().unwrap_or(false) {
            let _ = remember_expanded_size(app, &window);
        }
        let (work_area, scale_factor) = panel_work_area(&window)?;
        bounded_markup_size(LogicalSize::new(width, height), work_area, scale_factor)
    } else {
        expanded_widget_size(app)?
    };
    shape_window(
        &window,
        size,
        LogicalSize::new(EXPANDED_MIN_WIDTH, EXPANDED_MIN_HEIGHT),
        true,
    )?;
    app.state::<AppState>()
        .preferences
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)?
        .set_panel_markup(open.then_some((size.width, size.height)));
    #[cfg(target_os = "linux")]
    {
        crate::kwin::place_panel_beside_toolbar();
        crate::kwin::request(&window, None, false);
    }
    Ok(())
}

fn clamp_expanded_size(size: LogicalSize<f64>) -> LogicalSize<f64> {
    LogicalSize::new(
        size.width
            .clamp(EXPANDED_MIN_WIDTH, preferences::EXPANDED_MAX_WIDTH),
        size.height
            .clamp(EXPANDED_MIN_HEIGHT, preferences::EXPANDED_MAX_HEIGHT),
    )
}

fn expanded_widget_size<R: Runtime>(app: &AppHandle<R>) -> Result<LogicalSize<f64>> {
    let preferences = app
        .state::<AppState>()
        .preferences
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)?
        .get();
    Ok(clamp_expanded_size(LogicalSize::new(
        preferences.expanded_width,
        preferences.expanded_height,
    )))
}

fn remember_expanded_size<R: Runtime>(
    app: &AppHandle<R>,
    window: &tauri::WebviewWindow<R>,
) -> Result<()> {
    let Ok(scale_factor) = window.scale_factor() else {
        return Ok(());
    };
    if !scale_factor.is_finite() || scale_factor <= 0.0 {
        return Ok(());
    }
    let Ok(size) = window.inner_size() else {
        return Ok(());
    };
    let logical_size = LogicalSize::new(
        f64::from(size.width) / scale_factor,
        f64::from(size.height) / scale_factor,
    );
    if logical_size.width < EXPANDED_MIN_WIDTH || logical_size.height < EXPANDED_MIN_HEIGHT {
        return Ok(());
    }
    let state = app.state::<AppState>();
    let mut preferences = state
        .preferences
        .lock()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    if preferences.is_markup_size(logical_size.width, logical_size.height) {
        return Ok(());
    }
    let remembered = clamp_expanded_size(logical_size);
    preferences.remember_expanded_size(remembered.width, remembered.height)
}

pub fn show_window<R: Runtime>(app: &AppHandle<R>) -> Result<()> {
    if SCREENSHOT_PENDING.load(Ordering::Acquire) {
        return Ok(());
    }
    let window = capture_windows::toolbar(app)?;
    // Pinning is desirable, but a compositor that declines it must not make
    // the capture surface itself unavailable.
    let always_on_top = always_on_top(app)?;
    let _ = window.set_always_on_top(always_on_top);
    #[cfg(target_os = "linux")]
    {
        let showing = window.clone();
        let returning = !window.is_visible().unwrap_or(true);
        let activate = app
            .state::<AppState>()
            .toolbar_accepts_focus
            .load(Ordering::Acquire);
        let _ = window.run_on_main_thread(move || {
            if returning {
                crate::kwin::return_toolbar_to_its_place();
            }
            crate::kwin::request(&showing, Some(always_on_top), activate)
        });
    }
    window
        .show()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    if app
        .state::<AppState>()
        .toolbar_accepts_focus
        .load(Ordering::Acquire)
    {
        window
            .set_focus()
            .map_err(|_| CaptureError::StorageUnavailable)?;
    }
    Ok(())
}

fn command_error(error: CaptureError) -> String {
    error.to_string()
}

async fn choose_recovery_export_path<R: Runtime>(app: &AppHandle<R>) -> Result<Option<PathBuf>> {
    let (sender, mut receiver) = tauri::async_runtime::channel(1);
    app.dialog()
        .file()
        .set_title("Create a new Capture backup folder")
        .set_file_name("capture-backup.pandatask-backup")
        .save_file(move |selected| {
            let selected = selected
                .map(|path| {
                    path.into_path()
                        .map_err(|_| CaptureError::RecoveryUnavailable)
                })
                .transpose();
            // This callback executes on the UI side of the native dialog. A
            // one-item async handoff must never block that event loop.
            let _ = sender.try_send(selected);
        });
    receive_recovery_selection(&mut receiver).await
}

async fn choose_recovery_import_path<R: Runtime>(app: &AppHandle<R>) -> Result<Option<PathBuf>> {
    let (sender, mut receiver) = tauri::async_runtime::channel(1);
    app.dialog()
        .file()
        .set_title("Choose backup manifest.pcrs or legacy .ccra archive")
        .add_filter(
            "Capture backup manifest or legacy archive",
            &["pcrs", "ccra"],
        )
        .pick_file(move |selected| {
            let selected = selected
                .map(|path| {
                    path.into_path()
                        .map_err(|_| CaptureError::RecoveryUnavailable)
                })
                .transpose();
            let _ = sender.try_send(selected);
        });
    receive_recovery_selection(&mut receiver).await
}

async fn receive_recovery_selection(
    receiver: &mut tauri::async_runtime::Receiver<Result<Option<PathBuf>>>,
) -> Result<Option<PathBuf>> {
    receiver
        .recv()
        .await
        .ok_or(CaptureError::RecoveryUnavailable)?
}

#[cfg(test)]
mod tests {
    use super::*;

    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    #[test]
    fn a_second_press_on_one_passage_does_not_save_it_twice() {
        use crate::capture::{SourceCaptureAction, SourceObservationCapture};
        let document = |address: &str| {
            SourceObservationCapture::desktop_accessibility_selection(
                SourceCaptureAction::Save,
                1,
                Some("Firefox".into()),
                None,
            )
            .with_document_context(None, Some(address.into()))
        };
        let article = document("file:///tmp/a.pdf");
        let mut last = LastPassage {
            capture_id: "capture".to_owned(),
            fingerprint: PassageFingerprint::new("Passage", Some(&article)),
            fate: PassageFate::Saved,
            held: None,
            hide_toolbar: false,
        };
        let same = PassageFingerprint::new("Passage", Some(&article));
        let unsourced = PassageFingerprint::new("Passage", None);
        let elsewhere = PassageFingerprint::new("Passage", Some(&document("file:///tmp/b.pdf")));
        let other = PassageFingerprint::new("Another passage", Some(&article));
        for by_shortcut in [true, false] {
            assert!(last.repeated(&same, by_shortcut).is_some());
            assert!(last.repeated(&unsourced, by_shortcut).is_some());
            assert!(last.repeated(&elsewhere, by_shortcut).is_none());
            assert!(last.repeated(&other, by_shortcut).is_none());
        }
        // Once it is no note of its own any more, the shortcut saves it again,
        // and the pencil opens the panel and says why.
        for fate in [PassageFate::Undone, PassageFate::Moved] {
            last.fate = fate;
            assert!(last.repeated(&same, true).is_none());
            assert_eq!(
                last.repeated(&same, false),
                Some(PassageResult::Repeated { fate })
            );
        }
        assert_eq!(
            serde_json::to_value(PassageResult::Repeated {
                fate: PassageFate::Moved
            })
            .unwrap(),
            serde_json::json!({ "status": "repeated", "fate": "moved" })
        );
    }

    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    #[test]
    fn shortcut_review_wire_request_carries_only_an_opaque_id() {
        let request = QuickCaptureRequest::Selection {
            request_id: "native-snapshot".to_owned(),
        };
        assert_eq!(
            serde_json::to_value(request).unwrap(),
            serde_json::json!({ "kind": "selection", "requestId": "native-snapshot" })
        );
        assert_eq!(
            serde_json::to_value(QuickCaptureRequest::Open).unwrap(),
            serde_json::json!({ "kind": "open" })
        );
    }

    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    #[test]
    fn shortcut_snapshot_is_repeatable_until_staging_succeeds_and_never_rereads_the_editor() {
        let pending = Mutex::new(Some(PendingSelectionReview {
            request_id: "first".to_owned(),
            selection: NoteSelection::Text {
                text: Zeroizing::new("  Café\n世界\n".to_owned()),
                source: None,
                primary: true,
                source_reason: None,
            },
        }));
        assert!(pending_selection(&pending, "wrong").is_err());
        let failed = stage_note_selection(pending_selection(&pending, "first").unwrap(), |_, _| {
            Err(CaptureError::StorageUnavailable)
        });
        assert!(failed.is_err());
        let result = stage_note_selection(
            pending_selection(&pending, "first").unwrap(),
            |text, source| {
                assert_eq!(text, "  Café\n世界\n");
                assert!(source.is_none());
                Ok(crate::spool::OrdinaryDraft {
                    draft_id: "draft".to_owned(),
                    revision: 4,
                    text: text.to_owned(),
                    title: None,
                    destination: None,
                    content_format: None,
                    paste_hint: None,
                    selection_source: None,
                    screenshot: None,
                })
            },
        )
        .unwrap();
        assert!(matches!(
            result,
            SelectionDraftResult::Imported { primary: true, .. }
        ));
        finish_selection_review(&pending, "wrong").unwrap();
        assert!(pending_selection(&pending, "first").is_ok());
        finish_selection_review(&pending, "first").unwrap();
        assert!(pending_selection(&pending, "first").is_err());
    }

    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    #[test]
    fn selection_result_marks_unknown_source_and_omits_the_reason_code() {
        let unknown_source =
            crate::capture::SourceObservationCapture::desktop_accessibility_selection(
                crate::capture::SourceCaptureAction::Save,
                1,
                None,
                None,
            );
        let result = stage_note_selection(
            NoteSelection::Text {
                text: Zeroizing::new("Selected passage".to_owned()),
                source: Some(Box::new(unknown_source.clone())),
                primary: false,
                source_reason: Some(
                    crate::source_context::SourceUnavailableReason::ProcessMismatch,
                ),
            },
            |text, source| {
                Ok(crate::spool::OrdinaryDraft {
                    draft_id: "draft".to_owned(),
                    revision: 1,
                    text: text.to_owned(),
                    title: None,
                    destination: None,
                    content_format: None,
                    paste_hint: None,
                    selection_source: source,
                    screenshot: None,
                })
            },
        )
        .unwrap();
        let value = serde_json::to_value(&result).unwrap();
        assert_eq!(value["status"], "imported");
        assert_eq!(value["sourceUnknown"], true);
        let serialized = serde_json::to_string(&value).unwrap();
        assert!(!serialized.contains("process_mismatch"));
        assert!(!serialized.contains("sourceReason"));

        let known_source =
            crate::capture::SourceObservationCapture::desktop_accessibility_selection(
                crate::capture::SourceCaptureAction::Save,
                1,
                Some("Synthetic Reader".to_owned()),
                None,
            );
        let known = stage_note_selection(
            NoteSelection::Text {
                text: Zeroizing::new("Selected passage".to_owned()),
                source: Some(Box::new(known_source)),
                primary: false,
                source_reason: None,
            },
            |text, source| {
                Ok(crate::spool::OrdinaryDraft {
                    draft_id: "draft".to_owned(),
                    revision: 1,
                    text: text.to_owned(),
                    title: None,
                    destination: None,
                    content_format: None,
                    paste_hint: None,
                    selection_source: source,
                    screenshot: None,
                })
            },
        )
        .unwrap();
        let value = serde_json::to_value(&known).unwrap();
        assert_eq!(value["sourceUnknown"], false);
    }

    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    #[test]
    fn combined_draft_overflow_releases_the_snapshot_as_a_terminal_review_result() {
        let result = stage_note_selection(
            NoteSelection::Text {
                text: Zeroizing::new("A passage that fits alone".to_owned()),
                source: None,
                primary: true,
                source_reason: None,
            },
            |_, _| Err(CaptureError::CaptureTooLarge),
        )
        .unwrap();
        assert!(matches!(result, SelectionDraftResult::Oversize));
    }

    #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
    #[test]
    fn unreadable_shortcut_snapshots_never_stage_text() {
        for selection in [
            NoteSelection::Unavailable,
            NoteSelection::Empty,
            NoteSelection::Secure,
            NoteSelection::Changed,
            NoteSelection::Oversize,
        ] {
            let result =
                stage_note_selection(selection, |_, _| unreachable!("No selection to stage"));
            assert!(!matches!(
                result.unwrap(),
                SelectionDraftResult::Imported { .. }
            ));
        }
        let pending = AtomicBool::new(true);
        {
            let _reset = SelectionCapturePendingReset(&pending);
        }
        assert!(!pending.load(Ordering::Acquire));
    }

    #[test]
    fn recovery_dialog_handoff_is_async_and_nonblocking() {
        let (sender, mut receiver) = tauri::async_runtime::channel(1);
        sender
            .try_send(Ok(Some(PathBuf::from("recovery.ccra"))))
            .expect("empty bounded channel accepts one dialog completion");

        let selection = tauri::async_runtime::block_on(receive_recovery_selection(&mut receiver))
            .expect("asynchronous receiver returns the dialog result");
        assert_eq!(selection, Some(PathBuf::from("recovery.ccra")));
    }

    #[test]
    fn recovery_commands_keep_dialogs_and_recovery_work_off_the_event_loop() {
        let source = include_str!("commands.rs");
        assert!(source.contains("pub async fn export_recovery"));
        assert!(source.contains("pub async fn import_recovery"));
        let blocking_worker = concat!("async_runtime::spawn", "_blocking");
        let recovery_commands = source
            .split_once("pub async fn export_recovery")
            .and_then(|(_, tail)| tail.split_once("pub async fn connect_pandatask"))
            .map(|(recovery, _)| recovery)
            .expect("recovery command markers exist");
        assert_eq!(recovery_commands.matches(blocking_worker).count(), 2);
        let synchronous_channel = concat!("sync_", "channel");
        assert!(!source.contains(synchronous_channel));
    }

    #[test]
    fn the_panel_size_is_kept_within_its_limits() {
        assert_eq!(
            clamp_expanded_size(LogicalSize::new(480.0, 360.0)),
            LogicalSize::new(480.0, 360.0)
        );
        assert_eq!(
            clamp_expanded_size(LogicalSize::new(1.0, 1.0)),
            LogicalSize::new(EXPANDED_MIN_WIDTH, EXPANDED_MIN_HEIGHT)
        );
    }

    #[test]
    fn markup_panel_size_is_bounded_by_work_area_margin_and_normal_minimums() {
        let area = |width, height| tauri::PhysicalRect {
            position: tauri::PhysicalPosition::new(0, 0),
            size: tauri::PhysicalSize::new(width, height),
        };
        // A large picture on a small screen.
        assert_eq!(
            bounded_markup_size(LogicalSize::new(4000.0, 3000.0), area(800, 600), 1.0),
            LogicalSize::new(768.0, 568.0)
        );
        // A tiny picture never shrinks the panel below its normal minimum.
        assert_eq!(
            bounded_markup_size(LogicalSize::new(100.0, 80.0), area(1920, 1080), 1.0),
            LogicalSize::new(EXPANDED_MIN_WIDTH, EXPANDED_MIN_HEIGHT)
        );
        // Even a work area below the minimum keeps the panel's minimum.
        assert_eq!(
            bounded_markup_size(LogicalSize::new(4000.0, 3000.0), area(300, 200), 1.0),
            LogicalSize::new(EXPANDED_MIN_WIDTH, EXPANDED_MIN_HEIGHT)
        );
        // A large picture that fits the bounded work area keeps its wanted size
        // only up to the screen bound.
        assert_eq!(
            bounded_markup_size(LogicalSize::new(2400.0, 1600.0), area(1920, 1080), 1.0),
            LogicalSize::new(1888.0, 1048.0)
        );
        // Fractional scale converts the physical work area to logical pixels
        // before subtracting the margin.
        assert_eq!(
            bounded_markup_size(LogicalSize::new(1440.0, 900.0), area(1600, 1000), 1.25),
            LogicalSize::new(1248.0, 768.0)
        );
        assert_eq!(
            bounded_markup_size(LogicalSize::new(600.0, 400.0), area(1600, 1000), 1.25),
            LogicalSize::new(600.0, 400.0)
        );
        assert_eq!(
            bounded_markup_size(
                LogicalSize::new(f64::NAN, f64::INFINITY),
                area(1920, 1080),
                1.0
            ),
            LogicalSize::new(EXPANDED_MIN_WIDTH, EXPANDED_MIN_HEIGHT)
        );
    }

    #[test]
    fn screenshot_replacement_request_needs_identity_headers_and_a_bounded_raw_body() {
        let draft_id = "01993a2c-0d40-7000-9000-000000000101";
        let mut headers = tauri::http::HeaderMap::new();
        headers.insert(
            REPLACE_DRAFT_ID_HEADER,
            draft_id.parse().expect("header value"),
        );
        headers.insert(REPLACE_REVISION_HEADER, "7".parse().expect("header value"));
        assert_eq!(
            replacement_request_headers(&headers).expect("valid headers"),
            (draft_id.to_owned(), 7)
        );
        headers.remove(REPLACE_REVISION_HEADER);
        assert_eq!(
            replacement_request_headers(&headers),
            Err(CaptureError::DraftConflict)
        );
        headers.insert(
            REPLACE_DRAFT_ID_HEADER,
            "not-a-draft".parse().expect("header value"),
        );
        headers.insert(REPLACE_REVISION_HEADER, "7".parse().expect("header value"));
        assert_eq!(
            replacement_request_headers(&headers),
            Err(CaptureError::InvalidCaptureId)
        );

        let raw_bytes = vec![1_u8; 24];
        let raw = tauri::ipc::InvokeBody::Raw(raw_bytes.clone());
        assert_eq!(
            replacement_body_bytes(&raw).expect("raw body"),
            raw_bytes.as_slice()
        );
        assert_eq!(
            replacement_body_bytes(&tauri::ipc::InvokeBody::Json(serde_json::json!([1, 2, 3]))),
            Err(CaptureError::ScreenshotCaptureFailed)
        );
        assert_eq!(
            screenshot_capture::validate_screenshot_body_len(
                usize::try_from(screenshot_capture::MAX_SCREENSHOT_BYTES).expect("limit fits") + 1
            ),
            Err(CaptureError::ScreenshotCaptureFailed)
        );
        assert!(screenshot_capture::validate_screenshot_body_len(24).is_ok());
    }

    #[test]
    fn both_windows_start_hidden_and_only_the_panel_can_be_resized() {
        let config: serde_json::Value =
            serde_json::from_str(include_str!("../tauri.conf.json")).expect("valid Tauri config");
        let windows = config["app"]["windows"].as_array().expect("windows");
        assert_eq!(windows.len(), 2);
        for (window, label, resizable) in [
            (&windows[0], capture_windows::TOOLBAR, false),
            (&windows[1], capture_windows::PANEL, true),
        ] {
            assert_eq!(window["label"], label);
            assert_eq!(window["resizable"], resizable);
            assert_eq!(window["visible"], false);
            assert!(window.get("maxWidth").is_none());
            assert!(window.get("maxHeight").is_none());
        }
        for (side, size) in [
            ("width", capture_windows::TOOLBAR_WIDTH),
            ("minWidth", capture_windows::TOOLBAR_WIDTH),
            ("height", capture_windows::TOOLBAR_CIRCLE),
            ("minHeight", capture_windows::TOOLBAR_CIRCLE),
        ] {
            assert_eq!(windows[0][side], size);
        }
        // The compositor tells the two apart by title.
        assert_ne!(windows[0]["title"], windows[1]["title"]);
    }

    #[test]
    fn the_toolbar_cannot_reach_captures_settings_or_the_vault() {
        let capability: serde_json::Value =
            serde_json::from_str(include_str!("../capabilities/toolbar.json"))
                .expect("valid capability");
        assert_eq!(
            capability["windows"],
            serde_json::json!([capture_windows::TOOLBAR])
        );
        let mut allowed = capability["permissions"]
            .as_array()
            .expect("permissions")
            .iter()
            .filter_map(|permission| permission.as_str()?.strip_prefix("allow-"))
            .collect::<Vec<_>>();
        allowed.sort_unstable();
        assert_eq!(
            allowed,
            [
                "get-toolbar-state",
                "request-panel-action",
                "set-toolbar-menu",
                "set-toolbar-reach",
                "start-widget-drag",
            ]
        );
    }

    #[test]
    fn widget_capability_allows_only_the_native_drag_operations_it_uses() {
        let capability = include_str!("../capabilities/default.json");
        assert!(capability.contains("\"core:window:allow-start-dragging\""));
        assert!(capability.contains("\"core:window:allow-start-resize-dragging\""));
        assert!(!capability.contains("core:window:allow-close"));
        assert!(!capability.contains("core:window:allow-destroy"));
    }
}
