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
    source_context::{self, WindowContext, WindowReference},
};
use gtk::{gdk, glib, prelude::GtkWindowExt};
use std::{cell::RefCell, rc::Rc, time::Duration};
use tauri::{AppHandle, Manager, Runtime};
use zeroize::Zeroizing;

#[derive(Clone)]
pub(crate) enum NoteSelection {
    Text {
        text: Zeroizing<String>,
        source: Option<Box<SourceObservationCapture>>,
        primary: bool,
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
    }
}

/// Only an unavailable accessibility API permits the review fallback. A known
/// empty, changed, oversized or secure selection must never read another source.
fn accessibility_result(result: AccessibilitySelectionResult) -> Result<NoteSelection> {
    Ok(match result {
        AccessibilitySelectionResult::Exact(mut selection) => {
            let observed_at_ms = i64::try_from(
                std::time::SystemTime::now()
                    .duration_since(std::time::UNIX_EPOCH)
                    .map_err(|_| CaptureError::StorageUnavailable)?
                    .as_millis(),
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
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
            NoteSelection::Text {
                text: selection.text,
                source: Some(Box::new(source)),
                primary: false,
            }
        }
        AccessibilitySelectionResult::Empty => NoteSelection::Empty,
        AccessibilitySelectionResult::Oversize => NoteSelection::Oversize,
        AccessibilitySelectionResult::Secure => NoteSelection::Secure,
        AccessibilitySelectionResult::Changed => NoteSelection::Changed,
        AccessibilitySelectionResult::Unavailable => NoteSelection::Unavailable,
    })
}

struct AnchorProbe {
    started: std::time::Instant,
    job: tauri::async_runtime::JoinHandle<(Option<SelectionAnchor>, Option<WindowReference>)>,
}

#[derive(Default)]
pub(crate) struct SourceAnchorState(std::sync::Mutex<Option<AnchorProbe>>);

/// Optional pointer-entry hint. It retains routing identity for three seconds,
/// coalesces repeated entries, and never asks Text/Document for user content.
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
    if slot
        .as_ref()
        .is_some_and(|p| p.started.elapsed() < Duration::from_millis(750))
    {
        return;
    }
    let started = std::time::Instant::now();
    let app = app.clone();
    *slot = Some(AnchorProbe {
        started,
        job: tauri::async_runtime::spawn(async move {
            let (anchor, native) = futures_lite::future::zip(
                tauri::async_runtime::spawn_blocking(move || observe_focus_anchor_once(started)),
                source_context::observe(&app, None, false),
            )
            .await;
            (
                anchor.ok().flatten(),
                native.map(|context| context.reference),
            )
        }),
    });
}

async fn take_anchor<R: Runtime>(
    app: &AppHandle<R>,
) -> (Option<SelectionAnchor>, Option<WindowReference>) {
    let probe = app
        .try_state::<SourceAnchorState>()
        .and_then(|state| state.0.lock().ok().and_then(|mut slot| slot.take()));
    let Some(probe) = probe.filter(|p| p.started.elapsed() < Duration::from_secs(3)) else {
        return (None, None);
    };
    let result = futures_lite::future::or(async { probe.job.await.ok() }, async {
        async_io::Timer::after(Duration::from_millis(850)).await;
        None
    })
    .await;
    if probe.started.elapsed() >= Duration::from_secs(3) {
        return (None, None);
    }
    result
        .map(|(a, b)| (a.filter(SelectionAnchor::is_fresh), b))
        .unwrap_or((None, None))
}

async fn primary_with_context<R: Runtime>(
    app: &AppHandle<R>,
    focusable: std::sync::Arc<std::sync::atomic::AtomicBool>,
    activation_token: Option<String>,
    context: Option<WindowContext>,
) -> Result<NoteSelection> {
    // Capture document metadata before requesting our own keyboard focus. This
    // lookup does not require an app to implement selected-text accessibility.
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
    if let NoteSelection::Text { text, source, .. } = &mut selection {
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
        let (anchor, native) = take_anchor(app).await;
        let context = if let Some(native) = native {
            source_context::observe(app, Some(native), true).await
        } else {
            None
        };
        if let Some(anchor) = anchor {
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
            let anchored = accessibility_result(result)?;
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
        return primary_with_context(app, focusable, activation_token.take(), context).await;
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
    let selection = accessibility_result(selection)?;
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
    primary_with_context(app, focusable, activation_token.take(), context).await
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
        };
        let offered = |text: &str| NoteSelection::Text {
            text: Zeroizing::new(text.to_owned()),
            source: None,
            primary: true,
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
                accessibility_result(value).unwrap(),
                NoteSelection::Unavailable
            ));
        }
        assert!(matches!(
            accessibility_result(AccessibilitySelectionResult::Unavailable).unwrap(),
            NoteSelection::Unavailable
        ));
    }
}
