//! KDE/Wayland policy for Capture's own main window. GTK 3 has no portable
//! keep-above/taskbar protocol, and KDE's shortcut portal may omit activation
//! tokens. One short-lived KWin script handles only our PID, app ID and title.

use gtk::{gio, glib, prelude::WidgetExt};
use std::{
    cell::RefCell,
    fs::{DirBuilder, OpenOptions},
    io::Write,
    os::unix::fs::{DirBuilderExt, OpenOptionsExt},
    path::PathBuf,
    sync::atomic::{AtomicBool, Ordering},
    time::Duration,
};
use tauri::{Runtime, WebviewWindow};

static SUSPENDED: AtomicBool = AtomicBool::new(false);
static SOURCE_ACTIVE: AtomicBool = AtomicBool::new(false);

/// KWin allocates script IDs from its current script count. Keep our source
/// query and own-window policy mutually exclusive; out-of-order removal can
/// otherwise cause a later script to inherit an occupied D-Bus object path.
/// Call on GTK's main thread. Pending policy requests remain queued.
#[cfg(feature = "desktop-selection")]
pub(crate) fn begin_source_query() -> bool {
    if SOURCE_ACTIVE.swap(true, Ordering::AcqRel) {
        return false;
    }
    let flight = POLICY.with_borrow_mut(|policy| policy.flight.take());
    drop(flight);
    true
}

#[cfg(feature = "desktop-selection")]
pub(crate) fn end_source_query() {
    SOURCE_ACTIVE.store(false, Ordering::Release);
}

struct Policy {
    pending: Option<glib::SourceId>,
    above: bool,
    unavailable: bool,
    flight: Option<InFlight>,
}

thread_local! {
    static POLICY: RefCell<Policy> = const { RefCell::new(Policy {
        pending: None, above: true, unavailable: false, flight: None,
    }) };
}

fn supported(desktop: &str, wayland: bool) -> bool {
    wayland
        && desktop
            .split(':')
            .any(|part| part.eq_ignore_ascii_case("KDE"))
}

fn enabled() -> bool {
    supported(
        &std::env::var("XDG_CURRENT_DESKTOP").unwrap_or_default(),
        std::env::var("XDG_SESSION_TYPE").as_deref() == Ok("wayland")
            || std::env::var_os("WAYLAND_DISPLAY").is_some_and(|v| !v.is_empty()),
    )
}

/// Call on GTK's main thread. A later request replaces an earlier activation;
/// collapsing/hiding must never leave a delayed focus request behind.
pub(crate) fn request<R: Runtime>(window: &WebviewWindow<R>, above: Option<bool>, activate: bool) {
    if !enabled() {
        return;
    }
    cancel();
    let unavailable = POLICY.with_borrow_mut(|policy| {
        if let Some(above) = above {
            policy.above = above;
        }
        policy.unavailable
    });
    if unavailable || SUSPENDED.load(Ordering::Acquire) {
        return;
    }
    let window = window.clone();
    // Let GTK commit the mapped surface before KWin looks it up. This is not
    // a focus acknowledgement: the PRIMARY reader still waits for is-active.
    let timer = glib::timeout_add_local_once(Duration::from_millis(80), move || {
        let above = POLICY.with_borrow_mut(|policy| {
            policy.pending = None;
            policy.above
        });
        if SUSPENDED.load(Ordering::Acquire)
            || !window.gtk_window().is_ok_and(|native| native.is_visible())
        {
            return;
        }
        if SOURCE_ACTIVE.load(Ordering::Acquire) {
            // Coalesce through the normal cancellable request path. A hide,
            // collapse or later user action still cancels this activation.
            request(&window, Some(above), activate);
            return;
        }
        #[cfg(feature = "native-fixture")]
        eprintln!("[fixture] compositor policy request: above={above} activate={activate}");
        if let Ok(flight) = apply(above, activate) {
            POLICY.with_borrow_mut(|policy| policy.flight = Some(flight));
            // Script.run loads/evaluates asynchronously in KWin. Retain the
            // script until that turn has completed; it installs no listeners.
            let cleanup = glib::timeout_add_local_once(Duration::from_millis(500), || {
                let flight = POLICY.with_borrow_mut(|policy| {
                    policy.pending = None;
                    policy.flight.take()
                });
                drop(flight);
            });
            POLICY.with_borrow_mut(|policy| policy.pending = Some(cleanup));
        } else {
            // Optional compositor support must not block capture or generate
            // repeated D-Bus timeout loops. Ordinary GTK/paste remains usable.
            #[cfg(feature = "native-fixture")]
            eprintln!("[fixture] compositor policy unavailable");
            POLICY.with_borrow_mut(|policy| policy.unavailable = true);
        }
    });
    POLICY.with_borrow_mut(|policy| policy.pending = Some(timer));
}

/// GTK hide/quit callbacks and passive-toolbar transitions cancel queued focus.
pub(crate) fn cancel() {
    let flight = POLICY.with_borrow_mut(|policy| {
        if let Some(timer) = policy.pending.take() {
            timer.remove();
        }
        policy.flight.take()
    });
    drop(flight);
}

/// Can be called from the screenshot worker before hiding/capturing the widget.
pub(crate) fn suspend() {
    SUSPENDED.store(true, Ordering::Release);
}

pub(crate) fn resume() {
    SUSPENDED.store(false, Ordering::Release);
}

struct InFlight {
    bus: gio::DBusConnection,
    name: String,
    root: PathBuf,
}

impl Drop for InFlight {
    fn drop(&mut self) {
        use glib::variant::ToVariant;
        let _ = self.bus.call_sync(
            Some("org.kde.KWin"),
            "/Scripting",
            "org.kde.kwin.Scripting",
            "unloadScript",
            Some(&(self.name.as_str(),).to_variant()),
            None,
            gio::DBusCallFlags::NONE,
            250,
            gio::Cancellable::NONE,
        );
        let _ = std::fs::remove_file(self.root.join("policy.js"));
        let _ = std::fs::remove_dir(&self.root);
    }
}

fn apply(above: bool, activate: bool) -> Result<InFlight, ()> {
    let root =
        std::env::temp_dir().join(format!("pandatask-capture-kwin-{}", uuid::Uuid::now_v7()));
    DirBuilder::new()
        .mode(0o700)
        .create(&root)
        .map_err(|_| ())?;
    let file = root.join("policy.js");
    let result = (|| {
        let policy = serde_json::json!({
            "pid": std::process::id(), "appId": crate::path::CAPTURE_APP_IDENTIFIER,
            "above": above, "activate": activate,
        });
        let mut output = OpenOptions::new()
            .write(true)
            .create_new(true)
            .mode(0o600)
            .open(&file)
            .map_err(|_| ())?;
        writeln!(output, "const capturePolicy = {policy};").map_err(|_| ())?;
        output
            .write_all(include_bytes!("kwin_policy.js"))
            .map_err(|_| ())?;
        drop(output);
        let bus =
            gio::bus_get_sync(gio::BusType::Session, gio::Cancellable::NONE).map_err(|_| ())?;
        let call = |path: &str, interface: &str, method: &str, args: Option<&glib::Variant>| {
            bus.call_sync(
                Some("org.kde.KWin"),
                path,
                interface,
                method,
                args,
                None,
                gio::DBusCallFlags::NONE,
                250,
                gio::Cancellable::NONE,
            )
            .map_err(|_| {
                #[cfg(feature = "native-fixture")]
                eprintln!("[fixture] compositor method failed: {method}");
            })
        };
        use glib::variant::ToVariant;
        let name = format!("pandatask-capture-{}", uuid::Uuid::now_v7());
        let args = (file.to_str().ok_or(())?, name.as_str()).to_variant();
        let reply = call(
            "/Scripting",
            "org.kde.kwin.Scripting",
            "loadScript",
            Some(&args),
        )?;
        let (id,) = reply.get::<(i32,)>().ok_or(())?;
        if id < 0 {
            return Err(());
        }
        let flight = InFlight {
            bus: bus.clone(),
            name,
            root: root.clone(),
        };
        if !SUSPENDED.load(Ordering::Acquire) {
            call(
                &format!("/Scripting/Script{id}"),
                "org.kde.kwin.Script",
                "run",
                None,
            )?;
        }
        Ok(flight)
    })();
    if result.is_err() {
        let _ = std::fs::remove_file(file);
        let _ = std::fs::remove_dir(root);
    }
    result
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn compositor_adapter_is_scoped_to_kde_wayland_sessions() {
        assert!(supported("KDE", true));
        assert!(supported("KDE:Plasma", true));
        assert!(!supported("KDE", false));
        assert!(!supported("GNOME", true));
        assert!(!supported("other-KDE-app", true));
        assert!(!supported("", true));
    }
}
