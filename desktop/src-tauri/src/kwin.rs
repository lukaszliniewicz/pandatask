//! KDE/Wayland policy for Capture's own toolbar and panel. GTK 3 has no portable
//! keep-above/taskbar protocol, and KDE's shortcut portal may omit activation
//! tokens. One short-lived KWin script handles only our PID, app ID and one window title.

use gtk::{gio, glib, prelude::WidgetExt};
use std::{
    cell::{Cell, RefCell},
    fs::{DirBuilder, OpenOptions},
    io::Write,
    os::unix::fs::{DirBuilderExt, OpenOptionsExt},
    path::PathBuf,
    sync::atomic::{AtomicBool, Ordering},
    time::{Duration, Instant},
};
use tauri::{Manager, Runtime, WebviewWindow};

use crate::capture_windows::{PANEL, TOOLBAR};

static SUSPENDED: AtomicBool = AtomicBool::new(false);
static SOURCE_ACTIVE: AtomicBool = AtomicBool::new(false);
/// `run` returns before KWin has evaluated the script; it needs this long.
const SCRIPT_TURN: Duration = Duration::from_millis(80);
/// A busy desktop can miss the 250 ms call limit now and then. Ask again a few
/// times, and then leave KWin alone for a while, so that a broken one does not
/// hold up GTK's main thread with every click.
const ATTEMPTS: u8 = 4;
const REST: Duration = Duration::from_secs(60);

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

/// Each window keeps its own request, so placing the panel cannot cancel what
/// the toolbar asked for. Only one script runs at a time (see
/// `begin_source_query`), whichever window it is for.
#[derive(Default)]
struct Request {
    pending: Option<glib::SourceId>,
    beside_toolbar: bool,
}

/// A window's top left corner in the compositor's own coordinates.
#[derive(Clone, Copy, Debug, PartialEq, Eq, serde::Deserialize, serde::Serialize)]
pub(crate) struct Place {
    pub x: i32,
    pub y: i32,
}

/// A window of any application, by KWin's own name for it.
#[derive(Clone, Debug, serde::Deserialize, serde::Serialize, PartialEq, Eq)]
#[serde(deny_unknown_fields)]
pub(crate) struct WindowReference {
    pub id: String,
    pub pid: u32,
}

struct Policy {
    toolbar: Request,
    panel: Request,
    /// Where the toolbar stood when the pointer last came to it.
    toolbar_place: Option<Place>,
    /// The toolbar is being shown again and belongs in `toolbar_place`.
    toolbar_returns: bool,
    /// Which window gets the keyboard back from the toolbar.
    return_to: Option<WindowReference>,
    above: bool,
    failures: u8,
    resting_until: Option<Instant>,
    flight: Option<Flight>,
}

/// The one running script, and the window it is for.
struct Flight {
    label: &'static str,
    started: Instant,
    _script: InFlight,
}

impl Policy {
    /// Whether to ask again now.
    fn failed(&mut self, now: Instant) -> bool {
        self.failures += 1;
        if self.failures < ATTEMPTS {
            return true;
        }
        self.failures = 0;
        self.resting_until = Some(now + REST);
        false
    }

    fn answered(&mut self) {
        self.failures = 0;
        self.resting_until = None;
    }

    fn resting(&self, now: Instant) -> bool {
        self.resting_until.is_some_and(|until| now < until)
    }

    fn of(&mut self, label: &'static str) -> &mut Request {
        if label == PANEL {
            &mut self.panel
        } else {
            &mut self.toolbar
        }
    }
}

fn label_of<R: Runtime>(window: &WebviewWindow<R>) -> &'static str {
    if window.label() == PANEL {
        PANEL
    } else {
        TOOLBAR
    }
}

thread_local! {
    static POLICY: RefCell<Policy> = const { RefCell::new(Policy {
        toolbar: Request { pending: None, beside_toolbar: false },
        panel: Request { pending: None, beside_toolbar: false },
        toolbar_place: None, toolbar_returns: false, return_to: None, above: true, failures: 0, resting_until: None, flight: None,
    }) };
}

/// Ask for the panel to be placed against the toolbar the next time a request
/// for it runs. Only for a panel that is just opening.
pub(crate) fn place_panel_beside_toolbar() {
    POLICY.with_borrow_mut(|policy| policy.panel.beside_toolbar = true);
}

/// Call on GTK's main thread.
#[cfg(feature = "desktop-selection")]
pub(crate) fn remember_toolbar_place(place: Place) {
    POLICY.with_borrow_mut(|policy| policy.toolbar_place = Some(place));
}

/// A window that was hidden is a new one to KWin, which puts it in the middle
/// of the screen. Ask for the toolbar to go back where it was instead.
pub(crate) fn return_toolbar_to_its_place() {
    POLICY.with_borrow_mut(|policy| policy.toolbar_returns = true);
}

/// Clicking the toolbar, or reading PRIMARY through it, takes the keyboard from
/// the application someone is reading in. Call on GTK's main thread.
#[cfg(feature = "desktop-selection")]
pub(crate) fn return_focus<R: Runtime>(toolbar: &WebviewWindow<R>, window: WindowReference) {
    POLICY.with_borrow_mut(|policy| policy.return_to = Some(window));
    request(toolbar, None, false);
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
    let label = label_of(window);
    cancel_script(label);
    let resting = POLICY.with_borrow_mut(|policy| {
        if let Some(above) = above {
            policy.above = above;
        }
        policy.resting(Instant::now())
    });
    if resting || SUSPENDED.load(Ordering::Acquire) {
        return;
    }
    let window = window.clone();
    // Let GTK commit the mapped surface before KWin looks it up. This is not
    // a focus acknowledgement: the PRIMARY reader still waits for is-active.
    let timer = glib::timeout_add_local_once(Duration::from_millis(80), move || {
        let (above, beside_toolbar, place, return_to, script_running) =
            POLICY.with_borrow_mut(|policy| {
                policy.of(label).pending = None;
                (
                    policy.above,
                    policy.of(label).beside_toolbar,
                    policy
                        .toolbar_place
                        .filter(|_| label == TOOLBAR && policy.toolbar_returns),
                    policy
                        .return_to
                        .clone()
                        .filter(|_| label == TOOLBAR && !activate),
                    policy
                        .flight
                        .as_ref()
                        .is_some_and(|flight| flight.started.elapsed() < SCRIPT_TURN),
                )
            });
        if SUSPENDED.load(Ordering::Acquire)
            || !window.gtk_window().is_ok_and(|native| native.is_visible())
        {
            return;
        }
        if SOURCE_ACTIVE.load(Ordering::Acquire) || script_running {
            // Coalesce through the normal cancellable request path. A hide,
            // collapse or later user action still cancels this activation.
            request(&window, Some(above), activate);
            return;
        }
        // The other window's script has had its turn. Its cleanup is not due
        // yet, and waiting for that would hold this window back visibly.
        let finished = POLICY.with_borrow_mut(|policy| policy.flight.take());
        drop(finished);
        #[cfg(feature = "native-fixture")]
        eprintln!(
            "[fixture] compositor policy request: window={label} above={above} activate={activate} beside={beside_toolbar} place={place:?}"
        );
        let title = |window: &WebviewWindow<R>| window.title().unwrap_or_default();
        let toolbar = window
            .app_handle()
            .get_webview_window(TOOLBAR)
            .map(|toolbar| title(&toolbar))
            .unwrap_or_default();
        let script = Script {
            above,
            activate,
            caption: title(&window),
            toolbar_caption: toolbar,
            beside_toolbar,
            place,
            return_to,
        };
        if let Ok(flight) = apply(&script) {
            POLICY.with_borrow_mut(|policy| {
                policy.answered();
                policy.of(label).beside_toolbar = false;
                if label == TOOLBAR {
                    policy.toolbar_returns = false;
                    policy.return_to = None;
                }
                policy.flight = Some(Flight {
                    label,
                    started: Instant::now(),
                    _script: flight,
                });
            });
            // Script.run loads/evaluates asynchronously in KWin. Retain the
            // script until that turn has completed; it installs no listeners.
            let cleanup = glib::timeout_add_local_once(Duration::from_millis(500), move || {
                let flight = POLICY.with_borrow_mut(|policy| {
                    policy.of(label).pending = None;
                    policy.flight.take_if(|flight| flight.label == label)
                });
                drop(flight);
            });
            POLICY.with_borrow_mut(|policy| policy.of(label).pending = Some(cleanup));
        } else {
            // Optional compositor support must not block capture or generate
            // repeated D-Bus timeout loops. Ordinary GTK/paste remains usable.
            let again = POLICY.with_borrow_mut(|policy| policy.failed(Instant::now()));
            #[cfg(feature = "native-fixture")]
            eprintln!("[fixture] compositor policy failed; asking again: {again}");
            if again {
                request(&window, Some(above), activate);
            }
        }
    });
    POLICY.with_borrow_mut(|policy| policy.of(label).pending = Some(timer));
}

/// Ask for the toolbar's first rules once it has been drawn: KWin cannot find a
/// window that is not on the screen yet, and at login GTK may take many seconds.
/// A KWin that has just started can also accept the script and never run it, so
/// ask twice more.
pub(crate) fn request_once_drawn<R: Runtime>(window: &WebviewWindow<R>, above: bool) {
    POLICY.with_borrow_mut(|policy| policy.above = above);
    let Ok(native) = window.gtk_window() else {
        return;
    };
    let window = window.clone();
    let drawn = Cell::new(false);
    native.connect_draw(move |_, _| {
        if !drawn.replace(true) {
            request_unless_pending(&window);
            for seconds in [2, 10] {
                let window = window.clone();
                glib::timeout_add_local_once(Duration::from_secs(seconds), move || {
                    request_unless_pending(&window);
                });
            }
        }
        glib::Propagation::Proceed
    });
}

/// A request already on its way may want the keyboard as well; leave it alone.
fn request_unless_pending<R: Runtime>(toolbar: &WebviewWindow<R>) {
    if POLICY.with_borrow(|policy| policy.toolbar.pending.is_none()) {
        request(toolbar, None, false);
    }
}

/// GTK hide/quit callbacks and passive-toolbar transitions cancel queued focus.
pub(crate) fn cancel<R: Runtime>(window: &WebviewWindow<R>) {
    let label = label_of(window);
    cancel_script(label);
    POLICY.with_borrow_mut(|policy| {
        policy.of(label).beside_toolbar = false;
        if label == TOOLBAR {
            policy.toolbar_returns = false;
            policy.return_to = None;
        }
    });
}

/// Stop this window's queued or running script and leave the other's alone.
fn cancel_script(label: &'static str) {
    let flight = POLICY.with_borrow_mut(|policy| {
        if let Some(timer) = policy.of(label).pending.take() {
            timer.remove();
        }
        policy.flight.take_if(|flight| flight.label == label)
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

struct Script {
    above: bool,
    activate: bool,
    caption: String,
    toolbar_caption: String,
    beside_toolbar: bool,
    place: Option<Place>,
    return_to: Option<WindowReference>,
}

fn apply(script: &Script) -> Result<InFlight, ()> {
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
            "above": script.above, "activate": script.activate,
            "caption": script.caption, "toolbarCaption": script.toolbar_caption,
            "beside": script.beside_toolbar, "place": script.place,
            "toolbarMargin": crate::capture_windows::TOOLBAR_MARGIN,
            "returnTo": script.return_to,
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
        // From here on KWin may hold the script even if its answer is late, so
        // whatever happens next also unloads it.
        let flight = InFlight {
            bus: bus.clone(),
            name,
            root: root.clone(),
        };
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
    fn a_slow_answer_is_asked_again_and_a_broken_compositor_is_left_alone_for_a_while() {
        let mut policy = Policy {
            toolbar: Request::default(),
            panel: Request::default(),
            toolbar_place: None,
            toolbar_returns: false,
            return_to: None,
            above: true,
            failures: 0,
            resting_until: None,
            flight: None,
        };
        let now = Instant::now();
        for _ in 1..ATTEMPTS {
            assert!(policy.failed(now));
        }
        policy.answered();
        for _ in 1..ATTEMPTS {
            assert!(policy.failed(now));
            assert!(!policy.resting(now));
        }
        assert!(!policy.failed(now));
        assert!(policy.resting(now));
        assert!(!policy.resting(now + REST));
        assert!(policy.failed(now + REST));
    }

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
