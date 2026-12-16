//! Wayland session shortcuts use the portal even when GTK runs under XWayland.
//! There is no fallback to global input hooks on a Wayland session.
use std::sync::Mutex;

use ashpd::desktop::global_shortcuts::{GlobalShortcuts, NewShortcut, Shortcut};
use futures_lite::{StreamExt, future::race};
use serde::Serialize;
use tauri::{
    AppHandle, Emitter, Manager, Runtime,
    async_runtime::{Receiver, Sender},
};

const OPEN: &str = "open";
const SELECTION: &str = "capture-selection";

#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct ShortcutStatus {
    pub backend: &'static str,
    pub state: &'static str,
    pub portal_version: Option<u32>,
    pub open_label: Option<String>,
    pub selection_label: Option<String>,
    pub selection_alternate_label: Option<String>,
    pub can_configure: bool,
}

#[derive(Clone, Copy)]
enum Control {
    Retry,
    Cancel,
    Configure,
}

pub struct ShortcutController {
    status: Mutex<ShortcutStatus>,
    sender: Sender<Control>,
}

pub fn is_wayland_session() -> bool {
    session_backend(
        std::env::var("XDG_SESSION_TYPE").ok().as_deref(),
        std::env::var_os("WAYLAND_DISPLAY").is_some(),
    ) == "portal"
}

fn session_backend(session: Option<&str>, wayland_display: bool) -> &'static str {
    if session == Some("wayland") || wayland_display {
        "portal"
    } else if session == Some("x11") {
        "x11"
    } else {
        "unsupported"
    }
}

fn initial_status(backend: &'static str) -> ShortcutStatus {
    ShortcutStatus {
        backend,
        state: "unavailable",
        portal_version: None,
        open_label: None,
        selection_label: None,
        selection_alternate_label: None,
        can_configure: false,
    }
}

fn publish<R: Runtime>(app: &AppHandle<R>, status: ShortcutStatus) {
    if let Ok(mut saved) = app.state::<ShortcutController>().status.lock() {
        *saved = status.clone();
    }
    let _ = app.emit("capture-shortcut-status", status);
}

pub fn start<R: Runtime>(app: &AppHandle<R>) {
    let backend = session_backend(
        std::env::var("XDG_SESSION_TYPE").ok().as_deref(),
        std::env::var_os("WAYLAND_DISPLAY").is_some(),
    );
    let (sender, receiver) = tauri::async_runtime::channel(4);
    app.manage(ShortcutController {
        status: Mutex::new(initial_status(backend)),
        sender,
    });
    if backend == "portal" {
        let app = app.clone();
        tauri::async_runtime::spawn(async move {
            portal_worker(app, receiver).await;
        });
    }
}

pub fn set_x11_bindings<R: Runtime>(
    app: &AppHandle<R>,
    open: Option<String>,
    selection: Option<String>,
) {
    let mut status = initial_status("x11");
    status.state = binding_state(open.is_some(), selection.is_some());
    status.open_label = open;
    status.selection_label = selection;
    publish(app, status);
}

fn binding_state(open: bool, selection: bool) -> &'static str {
    match (open, selection) {
        (true, true) => "ready",
        (false, false) => "denied",
        _ => "partial",
    }
}

fn bound_status(version: u32, shortcuts: &[Shortcut]) -> ShortcutStatus {
    let label = |id| {
        shortcuts.iter().find(|s| s.id() == id).map(|s| {
            s.trigger_description()
                .chars()
                .take(256)
                .collect::<String>()
        })
    };
    let open = label(OPEN);
    let selection = label(SELECTION);
    ShortcutStatus {
        backend: "portal",
        state: binding_state(open.is_some(), selection.is_some()),
        portal_version: Some(version),
        open_label: open,
        selection_label: selection,
        selection_alternate_label: None,
        can_configure: version >= 2,
    }
}

async fn publish_bound_status<R: Runtime>(
    app: &AppHandle<R>,
    version: u32,
    shortcuts: &[Shortcut],
) {
    let mut status = bound_status(version, shortcuts);
    if status.selection_label.is_some() && crate::kde_shortcut_alias::ensure().await {
        status.selection_label = Some("Ctrl+Alt+Shift+Space".to_owned());
        status.selection_alternate_label = Some("Ctrl+Shift+Right Alt+Space".to_owned());
    }
    publish(app, status);
}

async fn portal_worker<R: Runtime>(app: AppHandle<R>, mut control: Receiver<Control>) {
    loop {
        let mut status = initial_status("portal");
        status.state = "connecting";
        publish(&app, status);
        // Never emit D-Bus routing or source data.
        let state = portal_session(&app, &mut control)
            .await
            .unwrap_or("unavailable");
        if state == "retry" {
            continue;
        }
        let mut status = initial_status("portal");
        status.state = state;
        publish(&app, status);
        // Reconnect is explicit: denial must not generate a permission-dialog loop.
        loop {
            match control.recv().await {
                Some(Control::Retry) => break,
                Some(Control::Cancel) => publish(
                    &app,
                    ShortcutStatus {
                        state: "cancelled",
                        ..initial_status("portal")
                    },
                ),
                Some(Control::Configure) => (),
                None => return,
            }
        }
    }
}

async fn portal_session<R: Runtime>(
    app: &AppHandle<R>,
    control: &mut Receiver<Control>,
) -> Result<&'static str, ashpd::Error> {
    let connection = zbus::Connection::session().await?;
    // Register this exact connection: portal permissions must never borrow
    // another product's ID, even when no sandbox supplies one automatically.
    ashpd::register_host_app_with_connection(
        connection.clone(),
        crate::path::CAPTURE_APP_IDENTIFIER.parse()?,
    )
    .await?;
    let proxy = GlobalShortcuts::with_connection(connection).await?;
    let version = proxy.version();
    let session = proxy.create_session(Default::default()).await?;
    let session_path = serde_json::to_value(&session)
        .ok()
        .and_then(|v| v.as_str().map(str::to_owned))
        .ok_or(ashpd::Error::NoResponse)?;
    let mut activated = Box::pin(proxy.receive_activated().await?);
    let mut changed = Box::pin(proxy.receive_shortcuts_changed().await?);
    let mut closed = Box::pin(session.receive_closed().await?);
    let mut owner = Box::pin(proxy.receive_owner_changed().await?);
    publish(
        app,
        ShortcutStatus {
            state: "permission_pending",
            portal_version: Some(version),
            ..initial_status("portal")
        },
    );
    let shortcuts = [
        NewShortcut::new(OPEN, "Open Pandatask Capture").preferred_trigger("CTRL+SHIFT+space"),
        NewShortcut::new(SELECTION, "Review selected text in Pandatask")
            .preferred_trigger("CTRL+ALT+SHIFT+space"),
    ];
    // ashpd 0.13 waits for Response inside bind_shortcuts(). While pending,
    // Session.Close cancels the interaction without waiting for that response.
    enum Binding<T> {
        Response(T),
        Control(Option<Control>),
    }
    let binding = race(
        async {
            Binding::Response(
                proxy
                    .bind_shortcuts(&session, &shortcuts, None, Default::default())
                    .await,
            )
        },
        async { Binding::Control(control.recv().await) },
    )
    .await;
    match binding {
        Binding::Control(command) => {
            let _ = session.close().await;
            return Ok(if matches!(command, Some(Control::Retry)) {
                "retry"
            } else {
                "cancelled"
            });
        }
        Binding::Response(result) => match result?.response() {
            Ok(response) => publish_bound_status(app, version, response.shortcuts()).await,
            Err(_) => {
                let _ = session.close().await;
                return Ok("denied");
            }
        },
    }
    enum Event {
        Activate(ashpd::desktop::global_shortcuts::Activated),
        Change(ashpd::desktop::global_shortcuts::ShortcutsChanged),
        Control(Control),
        Lost,
    }
    loop {
        let event = race(
            async {
                activated
                    .next()
                    .await
                    .map(Event::Activate)
                    .unwrap_or(Event::Lost)
            },
            async {
                race(
                    async {
                        changed
                            .next()
                            .await
                            .map(Event::Change)
                            .unwrap_or(Event::Lost)
                    },
                    async {
                        race(
                            async {
                                control
                                    .recv()
                                    .await
                                    .map(Event::Control)
                                    .unwrap_or(Event::Lost)
                            },
                            async {
                                race(
                                    async {
                                        let _ = closed.next().await;
                                        Event::Lost
                                    },
                                    async {
                                        let _ = owner.next().await;
                                        Event::Lost
                                    },
                                )
                                .await
                            },
                        )
                        .await
                    },
                )
                .await
            },
        )
        .await;
        match event {
            Event::Activate(event) => {
                if event.session_handle().as_str() != session_path {
                    continue;
                }
                // Only this session and the two fixed action IDs can trigger an operation.
                let token = event
                    .options()
                    .get("activation_token")
                    .and_then(|v| v.downcast_ref::<&str>().ok())
                    .filter(|v| v.len() <= 4096 && !v.contains('\0'))
                    .map(str::to_owned);
                match event.shortcut_id() {
                    OPEN => crate::commands::open_quick_capture_with_token(app, token),
                    SELECTION => crate::commands::request_selection_review_with_token(app, token),
                    _ => (),
                }
            }
            Event::Change(event) if event.session_handle().as_str() == session_path => {
                publish_bound_status(app, version, event.shortcuts()).await
            }
            Event::Change(_) => (),
            Event::Control(Control::Configure) if version >= 2 => {
                if proxy
                    .configure_shortcuts(&session, None, Default::default())
                    .await
                    .is_err()
                {
                    let _ = session.close().await;
                    return Ok("session_lost");
                }
            }
            Event::Control(Control::Configure) => (),
            Event::Control(command @ (Control::Cancel | Control::Retry)) => {
                let _ = session.close().await;
                return Ok(if matches!(command, Control::Retry) {
                    "retry"
                } else {
                    "cancelled"
                });
            }
            Event::Lost => {
                let _ = session.close().await;
                return Ok("session_lost");
            }
        }
    }
}

#[tauri::command]
pub fn get_shortcut_status(
    state: tauri::State<'_, ShortcutController>,
) -> Result<ShortcutStatus, String> {
    state
        .status
        .lock()
        .map(|s| s.clone())
        .map_err(|_| "Shortcut state unavailable.".to_owned())
}

fn send(state: tauri::State<'_, ShortcutController>, command: Control) -> Result<(), String> {
    state
        .sender
        .try_send(command)
        .map_err(|_| "Shortcut request already pending.".to_owned())
}
#[tauri::command]
pub fn retry_shortcuts(state: tauri::State<'_, ShortcutController>) -> Result<(), String> {
    send(state, Control::Retry)
}
#[tauri::command]
pub fn cancel_shortcuts(state: tauri::State<'_, ShortcutController>) -> Result<(), String> {
    send(state, Control::Cancel)
}
#[tauri::command]
pub fn configure_shortcuts(state: tauri::State<'_, ShortcutController>) -> Result<(), String> {
    send(state, Control::Configure)
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn xwayland_widget_still_uses_portal_session() {
        assert_eq!(session_backend(Some("wayland"), false), "portal");
        assert_eq!(session_backend(Some("x11"), true), "portal");
        assert_eq!(session_backend(Some("x11"), false), "x11");
        assert_eq!(session_backend(None, false), "unsupported");
    }
    #[test]
    fn denied_or_partial_bindings_are_not_reported_ready() {
        assert_eq!(binding_state(false, false), "denied");
        assert_eq!(binding_state(true, false), "partial");
        assert_eq!(binding_state(false, true), "partial");
        assert_eq!(binding_state(true, true), "ready");
    }
}
