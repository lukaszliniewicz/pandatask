#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
mod accessibility_selection;
pub mod attachment;
#[cfg(feature = "desktop-audio")]
pub mod audio_capture;
pub mod capture;
#[cfg(any(feature = "desktop", feature = "desktop-commands"))]
mod capture_windows;
#[cfg(all(target_os = "linux", feature = "desktop-commands"))]
mod clipboard_image;
#[cfg(any(feature = "desktop", feature = "desktop-commands"))]
mod commands;
pub mod crypto;
#[cfg(all(target_os = "linux", feature = "desktop"))]
mod desktop_shortcuts;
#[cfg(any(feature = "desktop", feature = "desktop-commands"))]
mod desktop_vault;
pub mod error;
pub mod identity;
#[cfg(feature = "desktop")]
mod kde_shortcut_alias;
pub mod key_store;
#[cfg(all(target_os = "linux", feature = "desktop-commands"))]
mod kwin;
#[cfg(any(feature = "desktop", feature = "desktop-commands"))]
mod local_media;
#[cfg(all(
    target_os = "linux",
    feature = "desktop-selection",
    feature = "desktop-commands"
))]
mod note_selection;
pub mod pandatask_delivery;
pub mod path;
pub mod preferences;
pub mod recovery;
mod recovery_profile;
#[cfg(all(target_os = "linux", feature = "desktop-commands"))]
mod region_capture;
#[cfg(all(target_os = "linux", feature = "desktop-commands"))]
mod region_image;
#[cfg(all(target_os = "linux", feature = "desktop-commands"))]
mod region_overlay;
#[cfg(all(target_os = "linux", feature = "desktop"))]
mod release;
#[cfg(all(target_os = "linux", feature = "desktop-commands"))]
mod screencast_frames;
#[cfg(all(target_os = "linux", feature = "desktop-commands"))]
mod screencast_token;
#[cfg(feature = "desktop-screenshot")]
pub mod screenshot_capture;
mod selection_quote;
#[cfg(all(
    target_os = "linux",
    feature = "desktop-selection",
    feature = "desktop-commands"
))]
mod source_context;
pub mod spool;
#[cfg(all(target_os = "linux", feature = "desktop-commands"))]
mod window_activation;

#[cfg(feature = "desktop")]
use std::env;
#[cfg(feature = "desktop")]
use std::str::FromStr;

#[cfg(feature = "desktop")]
use audio_capture::AudioRecorder;
#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
use commands::request_selection_review;
#[cfg(feature = "desktop")]
use commands::{AppState, open_quick_capture};
#[cfg(feature = "desktop")]
use desktop_vault::DesktopKeyProvider;
#[cfg(feature = "desktop")]
use spool::Spool;
#[cfg(feature = "desktop")]
use tauri::{AppHandle, Manager, Runtime};
#[cfg(all(target_os = "linux", feature = "desktop"))]
use tauri::{
    menu::{Menu, MenuItem},
    tray::TrayIconBuilder,
};
#[cfg(feature = "desktop")]
use tauri_plugin_global_shortcut::{GlobalShortcutExt, Shortcut, ShortcutEvent, ShortcutState};

#[cfg(feature = "desktop")]
const DEFAULT_SHORTCUT: &str = "CommandOrControl+Shift+Space";
#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
const DEFAULT_SELECTION_SHORTCUT: &str = "CommandOrControl+Shift+Alt+Space";

#[cfg(feature = "desktop")]
pub fn run() {
    // GTK 3's Wayland xdg_toplevel app_id defaults to GLib's program name,
    // independently of GtkApplication's D-Bus ID. Set it before GTK creates any
    // surfaces so taskbar matching, portal activation and KWin rules agree.
    #[cfg(target_os = "linux")]
    gtk::glib::set_prgname(Some(path::CAPTURE_APP_IDENTIFIER));
    let builder = tauri::Builder::default().plugin(tauri_plugin_dialog::init());
    #[cfg(not(feature = "native-fixture"))]
    let builder = builder.plugin(tauri_plugin_single_instance::init(|app, _args, _cwd| {
        // Starting Capture again brings back a hidden toolbar as well.
        let _ = commands::show_window(app);
        let _ = open_quick_capture(app);
    }));
    // global-hotkey initializes X11 resources; do not even load it on Wayland.
    let builder = if std::env::var("XDG_SESSION_TYPE").as_deref() == Ok("x11")
        && !desktop_shortcuts::is_wayland_session()
    {
        builder.plugin(tauri_plugin_global_shortcut::Builder::new().build())
    } else {
        builder
    };
    builder
        .register_asynchronous_uri_scheme_protocol(
            "capture-media",
            |context, request, responder| {
                // The toolbar's page has no business with captured media.
                if context.webview_label() != capture_windows::PANEL {
                    responder.respond(local_media::refused(tauri::http::StatusCode::NOT_FOUND));
                    return;
                }
                let app = context.app_handle().clone();
                tauri::async_runtime::spawn_blocking(move || {
                    responder.respond(local_media::respond(
                        &app.state::<AppState>().spool,
                        request,
                    ));
                });
            },
        )
        .setup(|app| {
            desktop_vault::validate_environment().map_err(|error| error.to_string())?;
            // Preferences are non-secret but still strict and fail closed.
            // Loading them happens before the encrypted spool is opened so a
            // corrupt/symlinked document cannot cause any capture mutation.
            let preferences = preferences::PreferencesStore::open()
                .map_err(|_| "Capture preferences are unavailable or unsafe.")?;
            let app_data_dir = path::capture_app_data_dir()
                .map_err(|_| "Capture cannot create its protected local storage.")?;
            let mut spool = Spool::open(
                path::capture_spool_path(&app_data_dir),
                DesktopKeyProvider::new().map_err(|error| error.to_string())?,
            )
            .map_err(|error| error.to_string())?;
            spool
                .set_client_name(preferences.get().effective_client_name())
                .map_err(|error| error.to_string())?;
            let spool = std::sync::Arc::new(std::sync::Mutex::new(spool));
            let audio = AudioRecorder::default();
            {
                let mut guard = spool
                    .lock()
                    .map_err(|_| "Capture cannot recover protected local audio.")?;
                let (spool_parent, key) = guard
                    .audio_recording_context()
                    .map_err(|error| error.to_string())?;
                audio
                    .recover_finalized(&spool_parent, &key, &mut guard)
                    .map_err(|error| error.to_string())?;
            }
            #[cfg(feature = "native-fixture")]
            let delivery = pandatask_delivery::CaptureDeliveryController::local_only();
            #[cfg(not(feature = "native-fixture"))]
            let delivery = pandatask_delivery::CaptureDeliveryController::start(
                spool.clone(),
                pandatask_delivery::SystemAppPasswordProvider,
            );
            #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
            app.manage(note_selection::SourceAnchorState::default());
            app.manage(note_selection::ReadingWindow::default());
            app.manage(AppState {
                spool,
                delivery,
                quick_capture_pending: std::sync::atomic::AtomicBool::new(false),
                exit_authorized: std::sync::atomic::AtomicBool::new(false),
                #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
                selection_capture_pending: std::sync::atomic::AtomicBool::new(false),
                #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
                selection_review: std::sync::Mutex::new(None),
                #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
                last_passage: std::sync::Mutex::new(None),
                pending_activation_token: std::sync::Mutex::new(None),
                toolbar_accepts_focus: std::sync::Arc::new(std::sync::atomic::AtomicBool::new(
                    false,
                )),
                toolbar_state: std::sync::Mutex::new(None),
                audio,
                preferences: std::sync::Mutex::new(preferences),
                release_update: std::sync::Mutex::new(None),
            });
            #[cfg(target_os = "linux")]
            for label in [capture_windows::TOOLBAR, capture_windows::PANEL] {
                use gtk::prelude::{GtkWindowExt, WidgetExt};

                let Some(window) = app.get_webview_window(label) else {
                    continue;
                };
                let native = window.gtk_window()?;
                // Keep a custom, hidden titlebar: None lets GTK insert a new
                // default 28px bar when the editor becomes resizable on Wayland.
                // Each window provides its own controls and drag area.
                let titlebar = gtk::Box::new(gtk::Orientation::Horizontal, 0);
                titlebar.set_no_show_all(true);
                native.set_titlebar(Some(&titlebar));
                native.set_decorated(false);
                let hidden = window.clone();
                native.connect_hide(move |_| kwin::cancel(&hidden));
            }
            #[cfg(target_os = "linux")]
            {
                let above = app
                    .state::<AppState>()
                    .preferences
                    .lock()
                    .map_err(|_| "Capture preferences are unavailable.")?
                    .get()
                    .always_on_top;
                if let Some(window) = app.get_webview_window(capture_windows::TOOLBAR) {
                    kwin::request_once_drawn(&window, above);
                }
            }
            // Some GTK/WebKit compositors apply their own first-show minimum.
            // Reassert the compact contract after the native window exists so
            // Capture never flashes as a conventional application window.
            commands::shape_toolbar(app.handle()).map_err(|error| error.to_string())?;
            #[cfg(all(target_os = "linux", feature = "desktop-selection"))]
            note_selection::watch_toolbar(app.handle()).map_err(|error| error.to_string())?;
            #[cfg(target_os = "linux")]
            {
                desktop_shortcuts::start(app.handle());
                if !desktop_shortcuts::is_wayland_session()
                    && std::env::var("XDG_SESSION_TYPE").as_deref() == Ok("x11")
                {
                    let open = register_shortcut(app.handle());
                    let selection = register_selection_shortcut(app.handle());
                    desktop_shortcuts::set_x11_bindings(app.handle(), open, selection);
                }
            }
            #[cfg(target_os = "linux")]
            {
                // A tray host is optional on Linux. Launcher, shortcut, and
                // the visible capture surface remain complete fallbacks.
                let _ = install_linux_tray(app.handle());
            }
            #[cfg(feature = "native-fixture")]
            for (label, title) in [
                (
                    capture_windows::TOOLBAR,
                    "[Fixture] Pandatask Capture — local only",
                ),
                (
                    capture_windows::PANEL,
                    "[Fixture] Pandatask Capture panel — local only",
                ),
            ] {
                if let Some(window) = app.get_webview_window(label) {
                    let _ = window.set_title(title);
                }
            }
            let launched_by_autostart = launched_by_autostart();
            let start_hidden = app
                .state::<AppState>()
                .preferences
                .lock()
                .map_err(|_| "Capture preferences are unavailable or unsafe.")?
                .get()
                .start_hidden_when_autostarted;
            if !launched_by_autostart || !start_hidden {
                commands::show_window(app.handle()).map_err(|error| error.to_string())?;
            }
            Ok(())
        })
        .on_window_event(|window, event| {
            if let tauri::WindowEvent::CloseRequested { api, .. } = event {
                api.prevent_close();
                if window.label() == capture_windows::PANEL {
                    commands::close_panel_safely(window.app_handle());
                } else {
                    commands::quit_from_tray(window.app_handle());
                }
            }
        })
        .invoke_handler(tauri::generate_handler![
            commands::load_ordinary_draft,
            commands::update_ordinary_draft,
            commands::commit_ordinary_draft,
            commands::read_draft_screenshot,
            commands::replace_draft_screenshot,
            commands::complete_exit,
            desktop_shortcuts::get_shortcut_status,
            desktop_shortcuts::retry_shortcuts,
            desktop_shortcuts::cancel_shortcuts,
            desktop_shortcuts::configure_shortcuts,
            commands::save_text_capture,
            commands::capture_selection_for_note,
            commands::save_passage,
            commands::release_passage,
            commands::undo_passage,
            commands::move_passage_to_draft,
            commands::forget_selection_source,
            commands::list_capture_receipts,
            commands::list_capture_summaries,
            commands::list_pending_append_intents,
            commands::acknowledge_append_intent,
            commands::get_capture,
            commands::delete_capture,
            commands::export_recovery,
            commands::import_recovery,
            commands::show_capture_window,
            commands::hide_capture_window,
            commands::consume_quick_capture_request,
            commands::start_widget_drag,
            commands::set_panel_open,
            commands::set_panel_markup,
            commands::set_toolbar_menu,
            commands::set_toolbar_reach,
            commands::request_panel_action,
            commands::publish_toolbar_state,
            commands::get_toolbar_state,
            commands::get_capture_preferences,
            commands::update_capture_preferences,
            commands::get_release_status,
            commands::check_for_release_update,
            commands::apply_release_update,
            commands::rollback_release,
            commands::connect_pandatask,
            commands::select_capture_profile,
            commands::list_capture_destinations,
            commands::assign_capture_profile,
            commands::get_capture_storage_status,
            commands::create_screenshot_upload_copy,
            commands::remove_accepted_local_capture,
            commands::open_capture_note,
            commands::get_delivery_status,
            commands::retry_delivery,
            commands::start_audio_capture,
            commands::stop_audio_capture,
            commands::cancel_audio_capture,
            commands::get_audio_recording_status,
            commands::take_screenshot,
            commands::attach_screenshot_to_draft,
            commands::paste_image_into_draft,
            commands::remove_draft_screenshot,
            commands::discard_ordinary_draft,
            commands::take_screenshot_with_annotation,
            commands::save_annotation_text,
            commands::update_annotation_draft,
            commands::list_pending_annotation_intents,
            commands::discard_annotation_intent,
            commands::stop_audio_capture_for_annotation,
        ])
        .build(tauri::generate_context!())
        .expect("error while building Pandatask Capture")
        .run(|app, event| {
            if let tauri::RunEvent::ExitRequested { api, .. } = &event
                && !app
                    .state::<AppState>()
                    .exit_authorized
                    .load(std::sync::atomic::Ordering::Acquire)
            {
                api.prevent_exit();
                commands::quit_from_tray(app);
            }
            if matches!(event, tauri::RunEvent::Exit) {
                app.state::<AppState>().delivery.stop();
            }
        });
}

#[cfg(feature = "desktop")]
fn launched_by_autostart() -> bool {
    std::env::args_os().any(|argument| is_autostart_argument(&argument))
}

#[cfg(feature = "desktop")]
fn is_autostart_argument(argument: &std::ffi::OsStr) -> bool {
    argument == "--autostart"
}

#[cfg(all(target_os = "linux", feature = "desktop"))]
fn install_linux_tray<R: Runtime>(app: &AppHandle<R>) -> tauri::Result<()> {
    let open = MenuItem::with_id(
        app,
        "capture-tray-open",
        "Open Pandatask Capture",
        true,
        None::<&str>,
    )?;
    let hide = MenuItem::with_id(app, "capture-tray-hide", "Hide", true, None::<&str>)?;
    let quit = MenuItem::with_id(app, "capture-tray-quit", "Quit", true, None::<&str>)?;
    let menu = Menu::with_items(app, &[&open, &hide, &quit])?;
    let icon = app
        .default_window_icon()
        .cloned()
        .ok_or(tauri::Error::AssetNotFound("Capture tray icon".into()))?;
    TrayIconBuilder::with_id("capture-tray")
        .menu(&menu)
        .icon(icon)
        // Linux status notifier implementations disagree about mouse events;
        // the explicit context menu above is the supported secondary route.
        .on_menu_event(|app, event| match event.id().as_ref() {
            "capture-tray-open" => {
                let _ = commands::show_window(app);
            }
            "capture-tray-hide" => {
                let _ = commands::hide_window_if_audio_idle(app);
            }
            "capture-tray-quit" => commands::quit_from_tray(app),
            _ => {}
        })
        .build(app)?;
    Ok(())
}

#[cfg(all(test, feature = "desktop"))]
mod lifecycle_tests {
    #[test]
    fn autostart_detection_requires_the_exact_argument() {
        assert!(super::is_autostart_argument(std::ffi::OsStr::new(
            "--autostart"
        )));
        assert!(!super::is_autostart_argument(std::ffi::OsStr::new(
            "--autostart=true"
        )));
        assert!(!super::is_autostart_argument(std::ffi::OsStr::new(
            "--autostarted"
        )));
    }
}

#[cfg(feature = "desktop")]
fn default_shortcut() -> Shortcut {
    Shortcut::from_str(DEFAULT_SHORTCUT).expect("the built-in Capture shortcut must be valid")
}

#[cfg(feature = "desktop")]
fn configured_shortcut() -> Shortcut {
    // This deployment-time setting avoids giving the webview a privileged global
    // shortcut administration API in the first slice. Invalid values fall back to the
    // documented default rather than disabling capture completely.
    let configured =
        env::var("PANDATASK_CAPTURE_SHORTCUT").unwrap_or_else(|_| DEFAULT_SHORTCUT.to_owned());
    Shortcut::from_str(&configured).unwrap_or_else(|_| default_shortcut())
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
fn default_selection_shortcut() -> Shortcut {
    Shortcut::from_str(DEFAULT_SELECTION_SHORTCUT)
        .expect("the built-in Capture selection shortcut must be valid")
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
fn distinct_selection_shortcut(
    shortcut: Shortcut,
    ordinary_shortcut: Shortcut,
) -> Option<Shortcut> {
    (shortcut != ordinary_shortcut).then_some(shortcut)
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
fn configured_selection_shortcut() -> Option<Shortcut> {
    let configured = env::var("PANDATASK_CAPTURE_SELECTION_SHORTCUT")
        .unwrap_or_else(|_| DEFAULT_SELECTION_SHORTCUT.to_owned());
    let shortcut = Shortcut::from_str(&configured).unwrap_or_else(|_| default_selection_shortcut());
    // Selection capture must never silently replace the ordinary show shortcut.
    distinct_selection_shortcut(shortcut, configured_shortcut())
}

#[cfg(feature = "desktop")]
fn activate_capture_window<R: Runtime>(
    app: &AppHandle<R>,
    _shortcut: &Shortcut,
    event: ShortcutEvent,
) {
    if event.state == ShortcutState::Pressed {
        let _ = open_quick_capture(app);
    }
}

#[cfg(feature = "desktop")]
fn register_shortcut<R: Runtime>(app: &AppHandle<R>) -> Option<String> {
    let shortcut = configured_shortcut();
    if app
        .global_shortcut()
        .on_shortcut(shortcut, activate_capture_window::<R>)
        .is_ok()
    {
        return Some(shortcut.to_string());
    }
    if shortcut != default_shortcut()
        && app
            .global_shortcut()
            .on_shortcut(default_shortcut(), activate_capture_window::<R>)
            .is_ok()
    {
        return Some(default_shortcut().to_string());
    }
    None
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
fn activate_selection_review<R: Runtime>(
    app: &AppHandle<R>,
    _shortcut: &Shortcut,
    event: ShortcutEvent,
) {
    if event.state == ShortcutState::Pressed {
        // The worker queries and revalidates the source selection before it
        // reaches `open_quick_capture`, which shows or focuses Capture.
        request_selection_review(app);
    }
}

#[cfg(all(target_os = "linux", feature = "desktop-selection"))]
fn register_selection_shortcut<R: Runtime>(app: &AppHandle<R>) -> Option<String> {
    let shortcut = configured_selection_shortcut()?;
    app.global_shortcut()
        .on_shortcut(shortcut, activate_selection_review::<R>)
        .ok()
        .map(|()| shortcut.to_string())
}

#[cfg(all(test, target_os = "linux", feature = "desktop-selection"))]
mod selection_shortcut_tests {
    use super::*;

    #[test]
    fn selection_shortcut_never_reuses_the_show_shortcut() {
        assert!(
            distinct_selection_shortcut(default_selection_shortcut(), default_selection_shortcut())
                .is_none()
        );
        assert!(
            distinct_selection_shortcut(default_selection_shortcut(), default_shortcut()).is_some()
        );
    }
}
