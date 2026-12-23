//! One explicit note gesture: verified accessibility first, PRIMARY review fallback.
//! No passive listeners, synthetic copy shortcut or ordinary clipboard reads.

use crate::{
    accessibility_selection::{
        AccessibilitySelectionResult, SelectionAnchor, observe_focus_anchor_once,
        read_anchored_selection_once, read_document_context_once, read_focused_selection_once,
    },
    capture::{
        MAX_CAPTURE_BYTES, SourceCaptureAction, SourceObservationCapture, SourceObservationQuote,
    },
    error::{CaptureError, Result},
    source_context::{self, SourceUnavailableReason, WindowContext, WindowReference},
};
use gtk::{gdk, glib, prelude::GtkWindowExt};
use std::{
    cell::RefCell,
    rc::Rc,
    time::{Duration, Instant},
};
use tauri::{AppHandle, Manager, Runtime};
use zeroize::Zeroizing;

#[derive(Clone)]
pub(crate) enum NoteSelection {
    Text {
        text: Zeroizing<String>,
        source: Option<Box<SourceObservationCapture>>,
        primary: bool,
        source_reason: Option<SourceUnavailableReason>,
    },
    Empty,
    Unavailable,
    Oversize,
    Secure,
    Changed,
}

fn classify_primary(bytes: &[u8]) -> NoteSelection {
    if bytes.len() > MAX_CAPTURE_BYTES {
        return NoteSelection::Oversize;
    }
    let Ok(text) = std::str::from_utf8(bytes) else {
        return NoteSelection::Unavailable;
    };
    if text.contains('\0') || text.contains('\u{fffc}') {
        return NoteSelection::Unavailable;
    }
    if text.trim().is_empty() {
        return NoteSelection::Empty;
    }
    NoteSelection::Text {
        text: Zeroizing::new(text.to_owned()),
        source: None,
        primary: true,
        source_reason: None,
    }
}

/// Fill only a missing accessibility application or window name from the KWin
/// window context. An absent accessibility process ID cannot prove both
/// lookups describe the same process, so names are left absent in that case.
fn fill_missing_names(
    application: &mut Option<String>,
    window: &mut Option<String>,
    accessibility_pid: Option<u32>,
    context_pid: u32,
    context_application: Option<String>,
    context_window: Option<String>,
) -> Option<SourceUnavailableReason> {
    let fill_application = application.is_none() && context_application.is_some();
    let fill_window = window.is_none() && context_window.is_some();
    if !fill_application && !fill_window {
        return None;
    }
    let Some(pid) = accessibility_pid else {
        return Some(SourceUnavailableReason::NoProcessId);
    };
    if pid != context_pid {
        return Some(SourceUnavailableReason::ProcessMismatch);
    }
    if fill_application {
        *application = context_application;
    }
    if fill_window {
        *window = context_window;
    }
    None
}

fn fill_missing_kwin_names(
    application: &mut Option<String>,
    window: &mut Option<String>,
    accessibility_pid: Option<u32>,
    context: Option<&WindowContext>,
) -> Option<SourceUnavailableReason> {
    let Some(context) = context else {
        return None;
    };
    let context_application = if application.is_none() {
        context.application.clone().and_then(application_label)
    } else {
        None
    };
    let context_window = if window.is_none() {
        context.caption.clone()
    } else {
        None
    };
    fill_missing_names(
        application,
        window,
        accessibility_pid,
        context.reference.pid,
        context_application,
        context_window,
    )
}

/// Only an unavailable accessibility API permits the review fallback. A known
/// empty, changed, oversized or secure selection must never read another source.
fn accessibility_result(
    result: AccessibilitySelectionResult,
    context: Option<&WindowContext>,
    accessibility_pid: Option<u32>,
    lookup_reason: Option<SourceUnavailableReason>,
) -> Result<NoteSelection> {
    Ok(match result {
        AccessibilitySelectionResult::Exact(mut selection) => {
            let observed_at_ms = i64::try_from(
                std::time::SystemTime::now()
                    .duration_since(std::time::UNIX_EPOCH)
                    .map_err(|_| CaptureError::StorageUnavailable)?
                    .as_millis(),
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
            let fill_reason = fill_missing_kwin_names(
                &mut selection.application,
                &mut selection.window,
                accessibility_pid,
                context,
            );
            let mut source = SourceObservationCapture::desktop_accessibility_selection(
                SourceCaptureAction::Save,
                observed_at_ms,
                selection.application.take(),
                selection.window.take(),
            )
            .with_document_context(
                selection.document_title.take(),
                selection.document_uri.take(),
            );
            source.source.quote = Some(SourceObservationQuote {
                exact: selection.text.to_string(),
            });
            let source_reason = if source.has_known_source() {
                None
            } else {
                Some(
                    fill_reason
                        .or(lookup_reason)
                        .unwrap_or(SourceUnavailableReason::NoWindow),
                )
            };
            NoteSelection::Text {
                text: selection.text,
                source: Some(Box::new(source)),
                primary: false,
                source_reason,
            }
        }
        AccessibilitySelectionResult::Empty => NoteSelection::Empty,
        AccessibilitySelectionResult::Oversize => NoteSelection::Oversize,
        AccessibilitySelectionResult::Secure => NoteSelection::Secure,
        AccessibilitySelectionResult::Changed => NoteSelection::Changed,
        AccessibilitySelectionResult::Unavailable => NoteSelection::Unavailable,
    })
}

struct ProbeOutcome {
    anchor: Option<SelectionAnchor>,
    native: Option<WindowReference>,
    reason: Option<SourceUnavailableReason>,
}

impl ProbeOutcome {
    fn empty() -> Self {
        Self {
            anchor: None,
            native: None,
            reason: None,
        }
    }
}

struct AnchorProbe {
    started: Instant,
    job: tauri::async_runtime::JoinHandle<ProbeOutcome>,
}

const PROBE_COALESCE: Duration = Duration::from_millis(750);
// The hover observation can spend its whole bounded lookup and unload before
// answering; an explicit click waits a little longer than that before dropping it.
const PROBE_WAIT: Duration = Duration::from_millis(2_000);

#[derive(Default)]
struct SourceAnchorSlot {
    probe: Option<AnchorProbe>,
}

impl SourceAnchorSlot {
    fn coalescing(&self, now: Instant) -> bool {
        self.probe
            .as_ref()
            .is_some_and(|probe| now.saturating_duration_since(probe.started) < PROBE_COALESCE)
    }

    fn replace(&mut self, probe: AnchorProbe) -> Option<AnchorProbe> {
        self.probe.replace(probe)
    }

    fn take(&mut self) -> Option<AnchorProbe> {
        self.probe.take()
    }

    fn forget(&mut self) -> Option<AnchorProbe> {
        self.probe.take()
    }
}

#[derive(Default)]
pub(crate) struct SourceAnchorState(std::sync::Mutex<SourceAnchorSlot>);

/// Optional pointer-entry hint. It remembers one foreground window reference
/// until the click, the pointer leaving the toolbar or a newer observation.
/// The accessibility anchor keeps its own three-second freshness limit, and
/// no Text/Document user content is requested here.
pub(crate) fn prime_source<R: Runtime>(app: &AppHandle<R>) {
    let Some(window) = app.get_webview_window("main") else {
        return;
    };
    if window.is_focused().unwrap_or(true) {
        return;
    }
    let Some(state) = app.try_state::<SourceAnchorState>() else {
        return;
    };
    let Ok(mut slot) = state.0.lock() else {
        return;
    };
    if slot.coalescing(Instant::now()) {
        return;
    }
    let started = Instant::now();
    let app = app.clone();
    let probe = AnchorProbe {
        started,
        job: tauri::async_runtime::spawn(async move {
            let (anchor, native) = futures_lite::future::zip(
                tauri::async_runtime::spawn_blocking(move || observe_focus_anchor_once(started)),
                source_context::observe(&app, None, false),
            )
            .await;
            let anchor = anchor.ok().flatten();
            match native {
                Ok(context) => ProbeOutcome {
                    anchor,
                    native: Some(context.reference),
                    reason: None,
                },
                Err(reason) => ProbeOutcome {
                    anchor,
                    native: None,
                    reason: Some(reason),
                },
            }
        }),
    };
    let previous = slot.replace(probe);
    drop(previous);
}

/// The toolbar left, or a non-selection click ended the hover. Drop the
/// remembered window so an older hover never names the next capture's app.
pub(crate) fn forget_source<R: Runtime>(app: &AppHandle<R>) {
    let Some(state) = app.try_state::<SourceAnchorState>() else {
        return;
    };
    let previous = state.0.lock().ok().and_then(|mut slot| slot.forget());
    drop(previous);
}

async fn resolve_probe(probe: AnchorProbe) -> ProbeOutcome {
    let outcome = futures_lite::future::or(
        async { probe.job.await.ok() },
        async {
            async_io::Timer::after(PROBE_WAIT).await;
            None
        },
    )
    .await;
    match outcome {
        Some(outcome) => ProbeOutcome {
            anchor: outcome.anchor.filter(SelectionAnchor::is_fresh),
            native: outcome.native,
            reason: outcome.reason,
        },
        None => ProbeOutcome {
            anchor: None,
            native: None,
            reason: Some(SourceUnavailableReason::TimedOut),
        },
    }
}

async fn take_anchor<R: Runtime>(app: &AppHandle<R>) -> ProbeOutcome {
    let probe = app
        .try_state::<SourceAnchorState>()
        .and_then(|state| state.0.lock().ok().and_then(|mut slot| slot.take()));
    match probe {
        Some(probe) => resolve_probe(probe).await,
        None => ProbeOutcome::empty(),
    }
}

async fn primary_with_context<R: Runtime>(
    app: &AppHandle<R>,
    focusable: std::sync::Arc<std::sync::atomic::AtomicBool>,
    activation_token: Option<String>,
    context: Option<WindowContext>,
    lookup_reason: Option<SourceUnavailableReason>,
) -> Result<NoteSelection> {
    // Capture document metadata before requesting our own keyboard focus. This
    // lookup does not require an app to implement selected-text accessibility.
    let had_context = context.is_some();
    let context = match context {
        Some(context) => {
            let metadata = tauri::async_runtime::spawn_blocking(move || {
                let metadata =
                    read_document_context_once(context.reference.pid, context.caption.as_deref());
                (context, metadata)
            })
            .await
            .map_err(|_| CaptureError::StorageUnavailable)?;
            Some(metadata)
        }
        None => None,
    };
    let mut selection = read_primary_once(app, focusable, activation_token).await?;
    if let NoteSelection::Text {
        text,
        source,
        source_reason,
        ..
    } = &mut selection
    {
        let observed = i64::try_from(
            std::time::SystemTime::now()
                .duration_since(std::time::UNIX_EPOCH)
                .map_err(|_| CaptureError::StorageUnavailable)?
                .as_millis(),
        )
        .map_err(|_| CaptureError::StorageUnavailable)?;
        let mut application = None;
        let mut window = None;
        let mut title = None;
        let mut uri = None;
        if let Some((native, metadata)) = context {
            application = native.application.and_then(application_label);
            window = native.caption;
            if let Some(metadata) = metadata {
                application = metadata.application.or(application);
                window = metadata.window.or(window);
                title = metadata.title;
                uri = metadata.uri;
            }
        }
        let mut capture = SourceObservationCapture::desktop_primary_selection(
            SourceCaptureAction::Save,
            observed,
            application,
            window,
        )
        .with_document_context(title, uri);
        capture.source.quote = Some(SourceObservationQuote {
            exact: text.to_string(),
        });
        *source_reason = if capture.has_known_source() {
            None
        } else {
            Some(lookup_reason.unwrap_or(if had_context {
                SourceUnavailableReason::NoNames
            } else {
                SourceUnavailableReason::NoWindow
            }))
        };
        *source = Some(Box::new(capture));
    }
    Ok(selection)
}

fn application_label(id: String) -> Option<String> {
    use gtk::gio::prelude::AppInfoExt;
    if id.is_empty() || id.len() > 4096 || id.contains(['/', '\\', '\0']) {
        return None;
    }
    let desktop = if id.ends_with(".desktop") {
        id.clone()
    } else {
        format!("{id}.desktop")
    };
    gtk::gio::DesktopAppInfo::new(&desktop)
        .map(|app| app.display_name().to_string())
        .or(Some(id))
}

fn match_anchored_primary(anchored: NoteSelection, primary: NoteSelection) -> NoteSelection {
    match (&anchored, &primary) {
        (NoteSelection::Text { text: selected, .. }, NoteSelection::Text { text: offered, .. })
            if selected == offered =>
        {
            anchored
        }
        (NoteSelection::Text { .. }, NoteSelection::Text { .. }) => NoteSelection::Changed,
        _ => primary,
    }
}

pub(crate) async fn read_for_note<R: Runtime>(
    app: &AppHandle<R>,
    focusable: std::sync::Arc<std::sync::atomic::AtomicBool>,
    activation_token: &mut Option<String>,
) -> Result<NoteSelection> {
    // Some compositors can activate a toolbar despite its non-focusable hint.
    // Never mistake Capture's own editor for the app the user selected from.
    let widget = app
        .get_webview_window("main")
        .ok_or(CaptureError::StorageUnavailable)?;
    if widget.is_focused().unwrap_or(true) {
        let probe = take_anchor(app).await;
        let mut lookup_reason = probe.reason;
        let context = if let Some(native) = probe.native {
            match source_context::observe(app, Some(native), true).await {
                Ok(context) => {
                    lookup_reason = None;
                    Some(context)
                }
                Err(reason) => {
                    lookup_reason = Some(reason);
                    None
                }
            }
        } else {
            None
        };
        if let Some(anchor) = probe.anchor {
            let result =
                tauri::async_runtime::spawn_blocking(move || read_anchored_selection_once(anchor))
                    .await
                    .map_err(|_| CaptureError::StorageUnavailable)?;
            #[cfg(feature = "native-fixture")]
            let result = if std::env::var_os("PANDATASK_CAPTURE_FIXTURE_FORCE_PRIMARY").is_some() {
                AccessibilitySelectionResult::Unavailable
            } else {
                result
            };
            let anchored = accessibility_result(result, context.as_ref(), None, lookup_reason)?;
            if matches!(anchored, NoteSelection::Text { .. }) {
                let primary = read_primary_once(app, focusable, activation_token.take()).await?;
                return Ok(match_anchored_primary(anchored, primary));
            }
            if !matches!(anchored, NoteSelection::Unavailable) {
                return Ok(anchored);
            }
        }
        #[cfg(feature = "native-fixture")]
        eprintln!("[fixture] selection: Capture focused; PRIMARY path");
        return primary_with_context(
            app,
            focusable,
            activation_token.take(),
            context,
            lookup_reason,
        )
        .await;
    }
    // Finish any hover-only native query before starting another script. Its
    // old context is ignored here: the external app is still focused, so use a
    // fresh foreground observation rather than lending it an earlier URL.
    let _ = take_anchor(app).await;
    #[cfg(feature = "native-fixture")]
    let started = std::time::Instant::now();
    let (selection, context) = futures_lite::future::zip(
        tauri::async_runtime::spawn_blocking(read_focused_selection_once),
        source_context::observe(app, None, true),
    )
    .await;
    let selection = selection.map_err(|_| CaptureError::StorageUnavailable)?;
    #[cfg(feature = "native-fixture")]
    let selection = if std::env::var_os("PANDATASK_CAPTURE_FIXTURE_FORCE_PRIMARY").is_some() {
        AccessibilitySelectionResult::Unavailable
    } else {
        selection
    };
    let (context, lookup_reason) = match context {
        Ok(context) => (Some(context), None),
        Err(reason) => (None, Some(reason)),
    };
    let selection = accessibility_result(selection, context.as_ref(), None, lookup_reason)?;
    #[cfg(feature = "native-fixture")]
    eprintln!(
        "[fixture] accessibility elapsed: {} ms",
        started.elapsed().as_millis()
    );
    #[cfg(feature = "native-fixture")]
    eprintln!(
        "[fixture] selection accessibility: {}",
        match &selection {
            NoteSelection::Text { .. } => "exact",
            NoteSelection::Empty => "empty",
            NoteSelection::Unavailable => "unavailable",
            NoteSelection::Oversize => "oversize",
            NoteSelection::Secure => "secure",
            NoteSelection::Changed => "changed",
        }
    );
    if !matches!(selection, NoteSelection::Unavailable) {
        return Ok(selection);
    }
    primary_with_context(
        app,
        focusable,
        activation_token.take(),
        context,
        lookup_reason,
    )
    .await
}

async fn read_primary_once<R: Runtime>(
    app: &AppHandle<R>,
    focusable: std::sync::Arc<std::sync::atomic::AtomicBool>,
    activation_token: Option<String>,
) -> Result<NoteSelection> {
    let (sender, mut receiver) = tauri::async_runtime::channel(1);
    let ui_app = app.clone();
    app.run_on_main_thread(move || {
        let Some(window) = ui_app.get_webview_window("main") else {
            let _ = sender.try_send(NoteSelection::Unavailable);
            return;
        };
        // Wayland offers PRIMARY only to the focused client. Accessibility has
        // finished before this activation; do not guess its source afterwards.
        if crate::window_activation::present_for_input(&window, activation_token.as_deref())
            .is_err()
        {
            let _ = crate::window_activation::set_focusable(
                &window,
                focusable.load(std::sync::atomic::Ordering::Acquire),
            );
            let _ = sender.try_send(NoteSelection::Unavailable);
            return;
        }
        let Ok(native) = window.gtk_window() else {
            let _ = sender.try_send(NoteSelection::Unavailable);
            return;
        };
        let deadline = Rc::new(RefCell::new(None::<glib::SourceId>));
        let focus_wait = Rc::new(RefCell::new(None::<glib::SourceId>));
        let timer_sender = sender.clone();
        let timer_window = window.clone();
        let timer_focusable = focusable.clone();
        let timer_deadline = deadline.clone();
        let timer_focus_wait = focus_wait.clone();
        *deadline.borrow_mut() = Some(glib::timeout_add_local_once(
            Duration::from_millis(600),
            move || {
                timer_deadline.take();
                if let Some(wait) = timer_focus_wait.take() {
                    wait.remove();
                }
                let _ = crate::window_activation::set_focusable(
                    &timer_window,
                    timer_focusable.load(std::sync::atomic::Ordering::Acquire),
                );
                let _ = timer_sender.try_send(NoteSelection::Unavailable);
            },
        ));
        // PRIMARY is offered only after keyboard focus actually arrives. A
        // fixed delay can run before the compositor's focus acknowledgement.
        let active_focus_wait = focus_wait.clone();
        *focus_wait.borrow_mut() = Some(glib::timeout_add_local(
            Duration::from_millis(16),
            move || {
                if sender.is_closed() {
                    active_focus_wait.take();
                    if let Some(timer) = deadline.take() {
                        timer.remove();
                    }
                    let _ = crate::window_activation::set_focusable(
                        &window,
                        focusable.load(std::sync::atomic::Ordering::Acquire),
                    );
                    return glib::ControlFlow::Break;
                }
                if !native.is_active() {
                    return glib::ControlFlow::Continue;
                }
                active_focus_wait.take();
                let request_deadline = deadline.clone();
                let request_window = window.clone();
                let request_focusable = focusable.clone();
                let request_sender = sender.clone();
                let clipboard = gtk::Clipboard::get(&gdk::SELECTION_PRIMARY);
                // Let GTK negotiate the producer's text MIME type. Qt and
                // office apps need not offer the X11-specific UTF8_STRING atom.
                clipboard.request_text(move |_, text| {
                    // A late result after the deadline is discarded, never imported.
                    let Some(timer) = request_deadline.take() else {
                        return;
                    };
                    timer.remove();
                    let result = text.map_or(NoteSelection::Unavailable, |text| {
                        classify_primary(text.as_bytes())
                    });
                    let _ = crate::window_activation::set_focusable(
                        &request_window,
                        request_focusable.load(std::sync::atomic::Ordering::Acquire),
                    );
                    let _ = request_sender.try_send(result);
                });
                glib::ControlFlow::Break
            },
        ));
    })
    .map_err(|_| CaptureError::StorageUnavailable)?;
    receiver
        .recv()
        .await
        .ok_or(CaptureError::StorageUnavailable)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::accessibility_selection::VerifiedAccessibilitySelection;
    use crate::capture::{SourceObservationConfidence, SourceObservationMethod};

    fn window_reference(pid: u32) -> WindowReference {
        WindowReference {
            id: uuid::Uuid::now_v7().to_string(),
            pid,
        }
    }

    fn probe_with(started: Instant, outcome: ProbeOutcome) -> AnchorProbe {
        AnchorProbe {
            started,
            job: tauri::async_runtime::spawn(async move { outcome }),
        }
    }

    #[test]
    fn toolbar_source_requires_an_exact_primary_match() {
        let selected = || NoteSelection::Text {
            text: Zeroizing::new("same passage".to_owned()),
            source: Some(Box::new(
                SourceObservationCapture::desktop_accessibility_selection(
                    SourceCaptureAction::Save,
                    1,
                    Some("Fixture".to_owned()),
                    None,
                ),
            )),
            primary: false,
            source_reason: None,
        };
        let offered = |text: &str| NoteSelection::Text {
            text: Zeroizing::new(text.to_owned()),
            source: None,
            primary: true,
            source_reason: None,
        };
        assert!(matches!(
            match_anchored_primary(selected(), offered("same passage")),
            NoteSelection::Text {
                source: Some(_),
                primary: false,
                ..
            }
        ));
        assert!(matches!(
            match_anchored_primary(selected(), offered("different passage")),
            NoteSelection::Changed
        ));
        assert!(matches!(
            match_anchored_primary(selected(), NoteSelection::Unavailable),
            NoteSelection::Unavailable
        ));
    }

    #[test]
    fn primary_embedded_placeholders_are_never_imported_as_selected_text() {
        assert!(matches!(
            classify_primary("\u{fffc}".as_bytes()),
            NoteSelection::Unavailable
        ));
        assert!(matches!(
            classify_primary("Before \u{fffc} after".as_bytes()),
            NoteSelection::Unavailable
        ));
    }

    #[test]
    fn primary_preserves_exact_text_and_enforces_bytes_without_source_attribution() {
        let NoteSelection::Text {
            text,
            source,
            primary,
            ..
        } = classify_primary("  Café\n世界\n".as_bytes())
        else {
            panic!("text")
        };
        assert_eq!(&*text, "  Café\n世界\n");
        assert!(source.is_none());
        assert!(primary);
        assert!(matches!(
            classify_primary(&vec![b'x'; MAX_CAPTURE_BYTES + 1]),
            NoteSelection::Oversize
        ));
        assert!(matches!(
            classify_primary(b"\xff"),
            NoteSelection::Unavailable
        ));
        assert!(matches!(
            classify_primary(b"secret\0text"),
            NoteSelection::Unavailable
        ));
        assert!(matches!(classify_primary(b"\n \t"), NoteSelection::Empty));
    }

    #[test]
    fn known_accessibility_failures_never_become_primary_fallback() {
        for value in [
            AccessibilitySelectionResult::Empty,
            AccessibilitySelectionResult::Secure,
            AccessibilitySelectionResult::Changed,
            AccessibilitySelectionResult::Oversize,
        ] {
            assert!(!matches!(
                accessibility_result(value, None, None, None).unwrap(),
                NoteSelection::Unavailable
            ));
        }
        assert!(matches!(
            accessibility_result(AccessibilitySelectionResult::Unavailable, None, None, None)
                .unwrap(),
            NoteSelection::Unavailable
        ));
    }

    #[test]
    fn remembered_window_reference_outlives_anchor_freshness_without_expiry() {
        let reference = window_reference(4_242);
        let started = Instant::now() - Duration::from_secs(5);
        let probe = probe_with(
            started,
            ProbeOutcome {
                anchor: None,
                native: Some(reference.clone()),
                reason: None,
            },
        );
        let outcome = tauri::async_runtime::block_on(resolve_probe(probe));
        assert_eq!(outcome.native, Some(reference));
        assert!(outcome.anchor.is_none());
    }

    #[test]
    fn remembered_probe_is_taken_once_dropped_by_leave_and_replaced_by_newer_observation() {
        let first = window_reference(1_001);
        let second = window_reference(2_002);
        let mut slot = SourceAnchorSlot::default();
        slot.replace(probe_with(
            Instant::now(),
            ProbeOutcome {
                anchor: None,
                native: Some(first),
                reason: None,
            },
        ));
        assert!(slot.take().is_some());
        assert!(slot.take().is_none());

        slot.replace(probe_with(
            Instant::now(),
            ProbeOutcome {
                anchor: None,
                native: Some(window_reference(3_003)),
                reason: None,
            },
        ));
        slot.forget();
        assert!(slot.take().is_none());

        let second_start = Instant::now();
        slot.replace(probe_with(
            second_start - Duration::from_secs(4),
            ProbeOutcome {
                anchor: None,
                native: Some(first),
                reason: None,
            },
        ));
        slot.replace(probe_with(
            second_start,
            ProbeOutcome {
                anchor: None,
                native: Some(second.clone()),
                reason: None,
            },
        ));
        let taken = slot.take().expect("newer probe");
        assert_eq!(taken.started, second_start);
        let outcome = tauri::async_runtime::block_on(resolve_probe(taken));
        assert_eq!(outcome.native, Some(second));
    }

    #[test]
    fn kwin_names_only_fill_missing_fields_for_the_same_process() {
        let mut application = None;
        let mut window = Some("Exposed window".to_owned());
        assert_eq!(
            fill_missing_names(
                &mut application,
                &mut window,
                Some(42),
                42,
                Some("Reader".to_owned()),
                Some("Compositor caption".to_owned()),
            ),
            None
        );
        assert_eq!(application.as_deref(), Some("Reader"));
        assert_eq!(window.as_deref(), Some("Exposed window"));

        let mut application = None;
        let mut window = None;
        assert_eq!(
            fill_missing_names(
                &mut application,
                &mut window,
                None,
                42,
                Some("Reader".to_owned()),
                Some("Compositor caption".to_owned()),
            ),
            Some(SourceUnavailableReason::NoProcessId)
        );
        assert!(application.is_none());
        assert!(window.is_none());

        let mut application = None;
        let mut window = None;
        assert_eq!(
            fill_missing_names(
                &mut application,
                &mut window,
                Some(7),
                42,
                Some("Reader".to_owned()),
                Some("Compositor caption".to_owned()),
            ),
            Some(SourceUnavailableReason::ProcessMismatch)
        );
        assert!(application.is_none());
        assert!(window.is_none());
    }

    #[test]
    fn accessibility_fill_keeps_method_and_confidence() {
        let result = AccessibilitySelectionResult::Exact(VerifiedAccessibilitySelection {
            text: Zeroizing::new("selected passage".to_owned()),
            application: Some("Exposed reader".to_owned()),
            window: None,
            document_title: None,
            document_uri: None,
        });
        let context = WindowContext {
            reference: window_reference(42),
            application: None,
            caption: Some("Compositor window".to_owned()),
        };
        let NoteSelection::Text {
            source: Some(source),
            source_reason,
            ..
        } = accessibility_result(result, Some(&context), Some(42), None).unwrap()
        else {
            panic!("exact accessibility selection")
        };
        assert_eq!(source.source.method, SourceObservationMethod::DesktopAccessibilitySelection);
        assert_eq!(source.source.confidence, SourceObservationConfidence::Exact);
        assert_eq!(source.source.application.as_deref(), Some("Exposed reader"));
        assert_eq!(source.source.window.as_deref(), Some("Compositor window"));
        assert!(source_reason.is_none());
    }
}
