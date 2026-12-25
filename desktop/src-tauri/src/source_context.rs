//! One-shot KDE foreground identity/context. No focus watcher or selection read.
//! Hover keeps only a window UUID/PID; names are read on the explicit note action.

use glib::variant::ToVariant;
use gtk::{gio, glib};
use serde::Deserialize;
use std::{
    cell::RefCell,
    fs::{DirBuilder, OpenOptions},
    io::Write,
    os::unix::fs::{DirBuilderExt, OpenOptionsExt},
    path::PathBuf,
    time::Duration,
};
use tauri::{AppHandle, Emitter, Runtime};

const INTERFACE: &str = crate::identity::DBUS_SOURCE_INTERFACE;
const LIMIT: usize = 4096;
/// Every synchronous KWin D-Bus call runs on GTK's main thread.
const KWIN_CALL_TIMEOUT_MS: i32 = 250;
/// KWin evaluates a loaded script asynchronously after `run` returns.
const SCRIPT_LIFETIME_MS: u64 = 600;
/// A takeover can unload one policy script (250 ms), then GetNameOwner,
/// loadScript and run can each use the 250 ms call limit before the script's
/// 600 ms life starts; 200 ms covers main-loop scheduling.
const RESULT_WAIT: Duration =
    Duration::from_millis((KWIN_CALL_TIMEOUT_MS as u64) * 4 + SCRIPT_LIFETIME_MS + 200);
/// Closing the flight may unload the script with one more bounded KWin call.
const CLOSE_WAIT: Duration = Duration::from_millis(KWIN_CALL_TIMEOUT_MS as u64 + 750);

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum SourceUnavailableReason {
    NotSupported,
    Busy,
    TimedOut,
    NoWindow,
    WindowGone,
    OwnWindow,
    NoProcessId,
    ProcessMismatch,
    NoNames,
    Failed,
}

impl SourceUnavailableReason {
    pub(crate) fn code(self) -> &'static str {
        match self {
            Self::NotSupported => "not_supported",
            Self::Busy => "busy",
            Self::TimedOut => "timed_out",
            Self::NoWindow => "no_window",
            Self::WindowGone => "window_gone",
            Self::OwnWindow => "own_window",
            Self::NoProcessId => "no_process_id",
            Self::ProcessMismatch => "process_mismatch",
            Self::NoNames => "no_names",
            Self::Failed => "failed",
        }
    }

    fn from_wire(code: &str) -> Self {
        match code {
            "no_window" => Self::NoWindow,
            "window_gone" => Self::WindowGone,
            "own_window" => Self::OwnWindow,
            _ => Self::Failed,
        }
    }

    /// One line on standard error, the code alone. Never include a title,
    /// name, address or selected text for support.
    pub(crate) fn report(self) {
        eprintln!("{}", self.code());
    }
}

pub(crate) use crate::kwin::WindowReference;

#[derive(Clone, Debug, Deserialize, PartialEq, Eq)]
#[serde(deny_unknown_fields)]
pub(crate) struct WindowContext {
    pub reference: WindowReference,
    #[serde(default)]
    pub application: Option<String>,
    #[serde(default)]
    pub caption: Option<String>,
}

pub(crate) fn supported() -> bool {
    std::env::var("XDG_CURRENT_DESKTOP")
        .unwrap_or_default()
        .split(':')
        .any(|part| part.eq_ignore_ascii_case("KDE"))
        && (std::env::var("XDG_SESSION_TYPE").as_deref() == Ok("wayland")
            || std::env::var_os("WAYLAND_DISPLAY").is_some_and(|s| !s.is_empty()))
}

thread_local! {
    static ACTIVE: RefCell<Option<(String, Flight)>> = const { RefCell::new(None) };
}

fn finish(id: &str) {
    let flight = ACTIVE.with_borrow_mut(|active| {
        if active.as_ref().is_some_and(|(owner, _)| owner == id) {
            active.take()
        } else {
            None
        }
    });
    if let Some((_, flight)) = flight {
        drop(flight);
        crate::kwin::end_source_query();
    }
}

pub(crate) async fn observe<R: Runtime>(
    app: &AppHandle<R>,
    reference: Option<WindowReference>,
    details: bool,
) -> std::result::Result<WindowContext, SourceUnavailableReason> {
    if !supported() {
        return Err(SourceUnavailableReason::NotSupported);
    }
    let id = uuid::Uuid::now_v7().simple().to_string();
    let operation = id.clone();
    let toolbar = crate::capture_windows::toolbar(app)
        .ok()
        .and_then(|window| window.title().ok())
        .unwrap_or_default();
    let (sender, mut receiver) = tauri::async_runtime::channel(1);
    let handle = app.clone();
    app.run_on_main_thread(move || {
        if !crate::kwin::begin_source_query() {
            let _ = sender.try_send(Err(SourceUnavailableReason::Busy));
            return;
        }
        match start(&handle, reference, details, &toolbar, sender.clone()) {
            Ok(flight) => {
                ACTIVE.with_borrow_mut(|active| *active = Some((operation.clone(), flight)));
                glib::timeout_add_local_once(
                    Duration::from_millis(SCRIPT_LIFETIME_MS),
                    move || finish(&operation),
                );
            }
            Err(reason) => {
                crate::kwin::end_source_query();
                let _ = sender.try_send(Err(reason));
            }
        }
    })
    .map_err(|_| SourceUnavailableReason::Failed)?;
    let result = futures_lite::future::or(async { receiver.recv().await }, async {
        async_io::Timer::after(RESULT_WAIT).await;
        None
    })
    .await;
    // A result is not complete until its script is unloaded on GTK's thread.
    // Do not start the next source query or editor activation while it is alive.
    let (done, mut completed) = tauri::async_runtime::channel(1);
    let handoff = app.run_on_main_thread(move || {
        finish(&id);
        let _ = done.try_send(());
    });
    if handoff.is_ok() {
        let _ = futures_lite::future::or(async { completed.recv().await }, async {
            async_io::Timer::after(CLOSE_WAIT).await;
            None
        })
        .await;
    }
    match result {
        Some(result) => result,
        None if handoff.is_ok() => Err(SourceUnavailableReason::TimedOut),
        None => Err(SourceUnavailableReason::Failed),
    }
}

struct Flight {
    bus: gio::DBusConnection,
    registration: Option<gio::RegistrationId>,
    name: String,
    root: PathBuf,
    loaded: bool,
}

impl Drop for Flight {
    fn drop(&mut self) {
        if let Some(registration) = self.registration.take() {
            let _ = self.bus.unregister_object(registration);
        }
        if self.loaded {
            let _ = call(
                &self.bus,
                "org.kde.KWin",
                "/Scripting",
                "org.kde.kwin.Scripting",
                "unloadScript",
                Some(&(self.name.as_str(),).to_variant()),
            );
        }
        let _ = std::fs::remove_file(self.root.join("source.js"));
        let _ = std::fs::remove_dir(&self.root);
    }
}

fn call(
    bus: &gio::DBusConnection,
    destination: &str,
    path: &str,
    interface: &str,
    method: &str,
    args: Option<&glib::Variant>,
) -> Result<glib::Variant, ()> {
    bus.call_sync(
        Some(destination),
        path,
        interface,
        method,
        args,
        None,
        gio::DBusCallFlags::NONE,
        KWIN_CALL_TIMEOUT_MS,
        gio::Cancellable::NONE,
    )
    .map_err(|_| ())
}

fn valid_context(
    context: &WindowContext,
    requested: Option<&WindowReference>,
    details: bool,
) -> bool {
    let reference = &context.reference;
    uuid::Uuid::parse_str(reference.id.trim_matches(['{', '}'])).is_ok()
        && reference.pid > 1
        && reference.pid != std::process::id()
        && requested.is_none_or(|wanted| wanted.id == reference.id && wanted.pid == reference.pid)
        && [context.application.as_deref(), context.caption.as_deref()]
            .iter()
            .flatten()
            .all(|value| value.len() <= LIMIT && !value.contains('\0'))
        && (details || (context.application.is_none() && context.caption.is_none()))
}

fn parse_script_reply(
    json: &str,
    requested: Option<&WindowReference>,
    details: bool,
) -> Option<std::result::Result<WindowContext, SourceUnavailableReason>> {
    let mut value: serde_json::Value = serde_json::from_str(json).ok()?;
    if let Some(reply) = value.as_object_mut() {
        reply.remove("toolbar");
    }
    if let Some(code) = value.get("unavailable").and_then(serde_json::Value::as_str) {
        return Some(Err(SourceUnavailableReason::from_wire(code)));
    }
    if value.is_null() {
        return Some(Err(if requested.is_some() {
            SourceUnavailableReason::WindowGone
        } else {
            SourceUnavailableReason::NoWindow
        }));
    }
    let context = serde_json::from_value::<WindowContext>(value).ok()?;
    Some(if valid_context(&context, requested, details) {
        Ok(context)
    } else {
        Err(SourceUnavailableReason::Failed)
    })
}

/// Every reply also says where our own toolbar stands, if it is on screen, and
/// whether its buttons have to unfold to the left there.
#[derive(Debug, PartialEq, Deserialize)]
struct ToolbarStand {
    #[serde(flatten)]
    place: crate::kwin::Place,
    left: bool,
}

fn toolbar_stand(json: &str) -> Option<ToolbarStand> {
    #[derive(Deserialize)]
    struct Reply {
        toolbar: Option<ToolbarStand>,
    }
    serde_json::from_str::<Reply>(json).ok()?.toolbar
}

fn start<R: Runtime>(
    app: &AppHandle<R>,
    reference: Option<WindowReference>,
    details: bool,
    toolbar: &str,
    sender: tauri::async_runtime::Sender<
        std::result::Result<WindowContext, SourceUnavailableReason>,
    >,
) -> std::result::Result<Flight, SourceUnavailableReason> {
    use SourceUnavailableReason::Failed;
    let bus =
        gio::bus_get_sync(gio::BusType::Session, gio::Cancellable::NONE).map_err(|_| Failed)?;
    let reply = call(
        &bus,
        "org.freedesktop.DBus",
        "/org/freedesktop/DBus",
        "org.freedesktop.DBus",
        "GetNameOwner",
        Some(&("org.kde.KWin",).to_variant()),
    )
    .map_err(|_| Failed)?;
    let (owner,) = reply.get::<(String,)>().ok_or(Failed)?;
    let nonce = uuid::Uuid::now_v7().simple().to_string();
    let path = format!("/{}/{nonce}", INTERFACE.replace('.', "/"));
    let node = gio::DBusNodeInfo::for_xml(&format!("<node><interface name='{INTERFACE}'><method name='Record'><arg type='s' direction='in'/></method></interface></node>")).map_err(|_| Failed)?;
    let interface = node.lookup_interface(INTERFACE).ok_or(Failed)?;
    let requested = reference.clone();
    let expected = reference.clone();
    let app = app.clone();
    let registration = bus
        .register_object(
            &path,
            &interface,
            move |_, caller, _, _, method, params, invocation| {
                // Only KWin's current unique owner may supply this private callback.
                let value = if caller == owner && method == "Record" && params.size() <= 16 * 1024 {
                    params.get::<(String,)>().and_then(|(json,)| {
                        if let Some(stand) = toolbar_stand(&json) {
                            crate::kwin::remember_toolbar_place(stand.place);
                            let _ = app.emit_to(
                                crate::capture_windows::TOOLBAR,
                                "capture-toolbar-side",
                                stand.left,
                            );
                        }
                        parse_script_reply(&json, expected.as_ref(), details)
                    })
                } else {
                    None
                };
                invocation.return_value(None);
                if caller == owner
                    && let Some(value) = value
                {
                    let _ = sender.try_send(value);
                }
            },
            |_, _, _, _, _| ().to_variant(),
            |_, _, _, _, _, _| false,
        )
        .map_err(|_| Failed)?;
    let root = std::env::temp_dir().join(format!("pandatask-capture-source-{nonce}"));
    // Construct the cleanup guard before any fallible file/script work.
    let mut flight = Flight {
        bus,
        registration: Some(registration),
        name: format!("pandatask-source-{nonce}"),
        root,
        loaded: false,
    };
    DirBuilder::new()
        .mode(0o700)
        .create(&flight.root)
        .map_err(|_| Failed)?;
    let file = flight.root.join("source.js");
    let config = serde_json::json!({"pid":std::process::id(), "appId":crate::path::CAPTURE_APP_IDENTIFIER,
        "reference":requested.map(|r|serde_json::json!({"id":r.id,"pid":r.pid})), "details":details, "toolbar":toolbar,
        "destination":flight.bus.unique_name().ok_or(Failed)?.as_str(),"path":path});
    let mut output = OpenOptions::new()
        .write(true)
        .create_new(true)
        .mode(0o600)
        .open(&file)
        .map_err(|_| Failed)?;
    writeln!(output, "const sourceRequest = {config};").map_err(|_| Failed)?;
    // The script template carries a token instead of the interface name so
    // the deployed bytes follow desktop/identity.json (see IDENTITY.md).
    let script =
        include_str!("kwin_source.js").replace("__PANDATASK_SOURCE_INTERFACE__", INTERFACE);
    output.write_all(script.as_bytes()).map_err(|_| Failed)?;
    drop(output);
    // KWin may hold the script even if its answer comes too late.
    flight.loaded = true;
    let reply = call(
        &flight.bus,
        "org.kde.KWin",
        "/Scripting",
        "org.kde.kwin.Scripting",
        "loadScript",
        Some(&(file.to_str().ok_or(Failed)?, flight.name.as_str()).to_variant()),
    )
    .map_err(|_| Failed)?;
    let (id,) = reply.get::<(i32,)>().ok_or(Failed)?;
    if id < 0 {
        return Err(Failed);
    }
    call(
        &flight.bus,
        "org.kde.KWin",
        &format!("/Scripting/Script{id}"),
        "org.kde.kwin.Script",
        "run",
        None,
    )
    .map_err(|_| Failed)?;
    Ok(flight)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn own_reference() -> WindowReference {
        WindowReference {
            id: uuid::Uuid::now_v7().to_string(),
            pid: std::process::id() + 1,
        }
    }

    #[test]
    fn stale_or_self_window_context_and_hover_metadata_are_rejected() {
        let mut context = WindowContext {
            reference: own_reference(),
            application: None,
            caption: None,
        };
        assert!(valid_context(&context, None, false));
        context.application = Some("Fixture".into());
        assert!(!valid_context(&context, None, false));
        assert!(valid_context(&context, None, true));
        let other = WindowReference {
            id: uuid::Uuid::now_v7().to_string(),
            pid: context.reference.pid,
        };
        assert!(!valid_context(&context, Some(&other), true));
        context.reference.pid = std::process::id();
        assert!(!valid_context(&context, None, true));
    }

    #[test]
    fn script_replies_keep_context_and_report_why_none_was_found() {
        let context = WindowContext {
            reference: own_reference(),
            application: Some("fixture.desktop".into()),
            caption: Some("Fixture window".into()),
        };
        let json = serde_json::json!({
            "reference": { "id": context.reference.id, "pid": context.reference.pid },
            "application": "fixture.desktop",
            "caption": "Fixture window",
        })
        .to_string();
        assert_eq!(parse_script_reply(&json, None, true), Some(Ok(context)));
        assert_eq!(
            parse_script_reply(r#"{"unavailable":"own_window"}"#, None, true),
            Some(Err(SourceUnavailableReason::OwnWindow))
        );
        assert_eq!(
            parse_script_reply(
                r#"{"unavailable":"window_gone"}"#,
                Some(&own_reference()),
                true
            ),
            Some(Err(SourceUnavailableReason::WindowGone))
        );
        assert_eq!(
            parse_script_reply("null", None, true),
            Some(Err(SourceUnavailableReason::NoWindow))
        );
        assert_eq!(
            parse_script_reply("null", Some(&own_reference()), true),
            Some(Err(SourceUnavailableReason::WindowGone))
        );
    }

    #[test]
    fn the_toolbar_position_travels_with_any_reply_and_is_not_part_of_the_source() {
        let reference = own_reference();
        let json = serde_json::json!({
            "reference": { "id": reference.id, "pid": reference.pid },
            "toolbar": { "x": -12, "y": 940, "left": true },
        })
        .to_string();
        assert!(matches!(
            parse_script_reply(&json, None, false),
            Some(Ok(_))
        ));
        assert_eq!(
            toolbar_stand(&json),
            Some(ToolbarStand {
                place: crate::kwin::Place { x: -12, y: 940 },
                left: true
            })
        );
        let own = r#"{"unavailable":"own_window","toolbar":{"x":4,"y":8,"left":false}}"#;
        assert_eq!(
            parse_script_reply(own, None, false),
            Some(Err(SourceUnavailableReason::OwnWindow))
        );
        assert!(toolbar_stand(own).is_some_and(|stand| !stand.left));
        assert_eq!(toolbar_stand(r#"{"unavailable":"no_window"}"#), None);
        assert_eq!(toolbar_stand("null"), None);
    }

    #[test]
    fn unavailable_reason_codes_are_stable_underscore_tokens() {
        for reason in [
            SourceUnavailableReason::NotSupported,
            SourceUnavailableReason::Busy,
            SourceUnavailableReason::TimedOut,
            SourceUnavailableReason::NoWindow,
            SourceUnavailableReason::WindowGone,
            SourceUnavailableReason::OwnWindow,
            SourceUnavailableReason::NoProcessId,
            SourceUnavailableReason::ProcessMismatch,
            SourceUnavailableReason::NoNames,
            SourceUnavailableReason::Failed,
        ] {
            let code = reason.code();
            assert!(!code.is_empty());
            assert!(
                code.bytes()
                    .all(|byte| byte.is_ascii_lowercase() || byte == b'_')
            );
        }
        assert_eq!(SourceUnavailableReason::NoWindow.code(), "no_window");
        assert_eq!(SourceUnavailableReason::WindowGone.code(), "window_gone");
        assert_eq!(SourceUnavailableReason::OwnWindow.code(), "own_window");
    }
}
