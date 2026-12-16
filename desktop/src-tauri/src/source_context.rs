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
use tauri::{AppHandle, Runtime};

const INTERFACE: &str = crate::identity::DBUS_SOURCE_INTERFACE;
const LIMIT: usize = 4096;

#[derive(Clone, Debug, Deserialize)]
#[serde(deny_unknown_fields)]
pub(crate) struct WindowReference {
    pub id: String,
    pub pid: u32,
}

#[derive(Clone, Debug, Deserialize)]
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
) -> Option<WindowContext> {
    if !supported() {
        return None;
    }
    let id = uuid::Uuid::now_v7().simple().to_string();
    let operation = id.clone();
    let (sender, mut receiver) = tauri::async_runtime::channel(1);
    app.run_on_main_thread(move || {
        if !crate::kwin::begin_source_query() {
            let _ = sender.try_send(None);
            return;
        }
        match start(reference, details, sender.clone()) {
            Ok(flight) => {
                ACTIVE.with_borrow_mut(|active| *active = Some((operation.clone(), flight)));
                glib::timeout_add_local_once(Duration::from_millis(600), move || {
                    finish(&operation)
                });
            }
            Err(()) => {
                crate::kwin::end_source_query();
                let _ = sender.try_send(None);
            }
        }
    })
    .ok()?;
    let result = futures_lite::future::or(async { receiver.recv().await.flatten() }, async {
        async_io::Timer::after(Duration::from_millis(850)).await;
        None
    })
    .await;
    // A result is not complete until its script is unloaded on GTK's thread.
    // Do not start the next source query or editor activation while it is alive.
    let (done, mut completed) = tauri::async_runtime::channel(1);
    app.run_on_main_thread(move || {
        finish(&id);
        let _ = done.try_send(());
    })
    .ok()?;
    futures_lite::future::or(async { completed.recv().await.and(result) }, async {
        async_io::Timer::after(Duration::from_millis(850)).await;
        None
    })
    .await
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
        80,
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

fn start(
    reference: Option<WindowReference>,
    details: bool,
    sender: tauri::async_runtime::Sender<Option<WindowContext>>,
) -> Result<Flight, ()> {
    let bus = gio::bus_get_sync(gio::BusType::Session, gio::Cancellable::NONE).map_err(|_| ())?;
    let reply = call(
        &bus,
        "org.freedesktop.DBus",
        "/org/freedesktop/DBus",
        "org.freedesktop.DBus",
        "GetNameOwner",
        Some(&("org.kde.KWin",).to_variant()),
    )?;
    let (owner,) = reply.get::<(String,)>().ok_or(())?;
    let nonce = uuid::Uuid::now_v7().simple().to_string();
    let path = format!("/{}/{nonce}", INTERFACE.replace('.', "/"));
    let node = gio::DBusNodeInfo::for_xml(&format!("<node><interface name='{INTERFACE}'><method name='Record'><arg type='s' direction='in'/></method></interface></node>")).map_err(|_| ())?;
    let interface = node.lookup_interface(INTERFACE).ok_or(())?;
    let requested = reference.clone();
    let registration = bus
        .register_object(
            &path,
            &interface,
            move |_, caller, _, _, method, params, invocation| {
                // Only KWin's current unique owner may supply this private callback.
                let value = if caller == owner && method == "Record" && params.size() <= 16 * 1024 {
                    params
                        .get::<(String,)>()
                        .and_then(|(json,)| {
                            serde_json::from_str::<Option<WindowContext>>(&json)
                                .ok()
                                .flatten()
                        })
                        .filter(|context| valid_context(context, requested.as_ref(), details))
                } else {
                    None
                };
                invocation.return_value(None);
                if caller == owner {
                    let _ = sender.try_send(value);
                }
            },
            |_, _, _, _, _| ().to_variant(),
            |_, _, _, _, _, _| false,
        )
        .map_err(|_| ())?;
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
        .map_err(|_| ())?;
    let file = flight.root.join("source.js");
    let config = serde_json::json!({"pid":std::process::id(), "appId":crate::path::CAPTURE_APP_IDENTIFIER,
        "reference":reference.map(|r|serde_json::json!({"id":r.id,"pid":r.pid})), "details":details,
        "destination":flight.bus.unique_name().ok_or(())?.as_str(),"path":path});
    let mut output = OpenOptions::new()
        .write(true)
        .create_new(true)
        .mode(0o600)
        .open(&file)
        .map_err(|_| ())?;
    writeln!(output, "const sourceRequest = {config};").map_err(|_| ())?;
    // The script template carries a token instead of the interface name so
    // the deployed bytes follow desktop/identity.json (see IDENTITY.md).
    let script =
        include_str!("kwin_source.js").replace("__PANDATASK_SOURCE_INTERFACE__", INTERFACE);
    output.write_all(script.as_bytes()).map_err(|_| ())?;
    drop(output);
    let reply = call(
        &flight.bus,
        "org.kde.KWin",
        "/Scripting",
        "org.kde.kwin.Scripting",
        "loadScript",
        Some(&(file.to_str().ok_or(())?, flight.name.as_str()).to_variant()),
    )?;
    let (id,) = reply.get::<(i32,)>().ok_or(())?;
    if id < 0 {
        return Err(());
    }
    flight.loaded = true;
    call(
        &flight.bus,
        "org.kde.KWin",
        &format!("/Scripting/Script{id}"),
        "org.kde.kwin.Script",
        "run",
        None,
    )?;
    Ok(flight)
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn stale_or_self_window_context_and_hover_metadata_are_rejected() {
        let mut context = WindowContext {
            reference: WindowReference {
                id: uuid::Uuid::now_v7().to_string(),
                pid: std::process::id() + 1,
            },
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
}
