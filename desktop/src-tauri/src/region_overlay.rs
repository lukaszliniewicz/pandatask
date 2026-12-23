//! Native frozen-frame selection. Pixels never enter the webview or a pathname.

use crate::{
    error::{CaptureError, Result},
    region_image::{CroppedPixels, Frame, PixelRect, Point, Viewport, crop_argb},
};
use gtk::{cairo, gdk, glib, prelude::*};
use std::{
    cell::{Cell, RefCell},
    rc::Rc,
    sync::atomic::{AtomicU64, Ordering},
    time::Duration,
};

type SelectionResult = Result<Option<CroppedPixels>>;
type SourceGeometry = (Option<(i32, i32)>, Option<(i32, i32)>);
static NEXT_ID: AtomicU64 = AtomicU64::new(1);
thread_local! { static ACTIVE: RefCell<Option<Rc<Session>>> = const { RefCell::new(None) }; }

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
struct MonitorRect {
    x: i32,
    y: i32,
    width: i32,
    height: i32,
}

fn map_monitors(sources: &[SourceGeometry], monitors: &[MonitorRect]) -> Result<Vec<usize>> {
    let mut selected = Vec::new();
    for (position, size) in sources {
        let matches: Vec<_> = monitors
            .iter()
            .enumerate()
            .filter(|(_, m)| {
                position.is_none_or(|p| p == (m.x, m.y))
                    && size.is_none_or(|s| s == (m.width, m.height))
            })
            .map(|(i, _)| i)
            .collect();
        if matches.len() != 1 || selected.contains(&matches[0]) {
            return Err(CaptureError::ScreenshotUnavailable);
        }
        // Missing metadata is only unambiguous with a single physical display.
        if (position.is_none() || size.is_none()) && monitors.len() != 1 {
            return Err(CaptureError::ScreenshotUnavailable);
        }
        selected.push(matches[0]);
    }
    Ok(selected)
}

struct Screen {
    window: gtk::Window,
    monitor: gdk::Monitor,
    area: gtk::DrawingArea,
    surface: cairo::ImageSurface,
    width: u32,
    height: u32,
}

#[derive(Clone, Copy)]
struct Drag {
    screen: usize,
    anchor: Option<Point>,
    cursor: Point,
    mouse_down: bool,
}

impl Drag {
    fn adjust(
        &mut self,
        key: gdk::keys::Key,
        modifiers: gdk::ModifierType,
        view: Viewport,
    ) -> bool {
        use gdk::keys::constants as k;
        if key == k::space {
            self.anchor = Some(self.cursor);
            self.mouse_down = false;
        } else if key == k::r || key == k::R {
            self.anchor = None;
            self.mouse_down = false;
        } else {
            let step = if modifiers.contains(gdk::ModifierType::SHIFT_MASK) {
                10.
            } else {
                1.
            };
            if key == k::Left {
                self.cursor.x -= step;
            } else if key == k::Right {
                self.cursor.x += step;
            } else if key == k::Up {
                self.cursor.y -= step;
            } else if key == k::Down {
                self.cursor.y += step;
            } else {
                return false;
            }
        }
        self.cursor = view.clamp(self.cursor);
        true
    }
}

struct Session {
    id: u64,
    screens: RefCell<Vec<Screen>>,
    drag: Cell<Drag>,
    done: Cell<bool>,
    sender: RefCell<Option<tauri::async_runtime::Sender<SelectionResult>>>,
    timer: RefCell<Option<glib::SourceId>>,
    geometry_timer: RefCell<Option<glib::SourceId>>,
    signals: RefCell<Vec<(glib::Object, glib::SignalHandlerId)>>,
    style: gtk::CssProvider,
    gdk_screen: gdk::Screen,
}

impl Session {
    fn finish(&self, result: SelectionResult) {
        if self.done.replace(true) {
            return;
        }
        if let Some(timer) = self.timer.borrow_mut().take() {
            timer.remove();
        }
        if let Some(timer) = self.geometry_timer.borrow_mut().take() {
            timer.remove();
        }
        for (object, id) in self.signals.borrow_mut().drain(..) {
            object.disconnect(id);
        }
        let screens = self.screens.take();
        for screen in &screens {
            screen.window.close();
        }
        gtk::StyleContext::remove_provider_for_screen(&self.gdk_screen, &self.style);
        if let Some(sender) = self.sender.borrow_mut().take() {
            let _ = sender.try_send(result);
        }
        ACTIVE.with(|active| {
            if active.borrow().as_ref().is_some_and(|s| s.id == self.id) {
                active.take();
            }
        });
    }

    fn view(&self, index: usize) -> Option<Viewport> {
        let screens = self.screens.borrow();
        let screen = screens.get(index)?;
        let allocation = screen.area.allocation();
        let monitor = screen.monitor.geometry();
        // A Wayland window can report FULLSCREEN while GTK's fixed-size hint
        // still clamps it to its natural size. Never accept a thumbnail as a
        // screen-coordinate selection surface.
        if allocation.width() != monitor.width() || allocation.height() != monitor.height() {
            return None;
        }
        Some(Viewport::fitted(
            f64::from(allocation.width()),
            f64::from(allocation.height()),
            screen.width,
            screen.height,
        ))
    }

    fn redraw(&self) {
        for screen in self.screens.borrow().iter() {
            screen.area.queue_draw();
        }
    }

    fn capture(&self) {
        let drag = self.drag.get();
        let Some(anchor) = drag.anchor else {
            return;
        };
        let Some(view) = self.view(drag.screen) else {
            return;
        };
        let result = {
            let screens = self.screens.borrow();
            let Some(screen) = screens.get(drag.screen) else {
                return;
            };
            let actual_monitor = screen
                .window
                .window()
                .and_then(|window| window.display().monitor_at_window(&window));
            if actual_monitor.as_ref() != Some(&screen.monitor) {
                drop(screens);
                self.finish(Err(CaptureError::ScreenshotUnavailable));
                return;
            }
            let Some(rect) =
                PixelRect::from_drag(anchor, drag.cursor, view, screen.width, screen.height)
            else {
                return;
            };
            let mut output = Err(CaptureError::ScreenshotCaptureFailed);
            let _ = screen.surface.with_data(|bytes| {
                output = crop_argb(bytes, screen.width, screen.height, rect);
            });
            output.map(Some)
        };
        self.finish(result);
    }

    fn key(&self, key: gdk::keys::Key, modifiers: gdk::ModifierType) -> bool {
        use gdk::keys::constants as k;
        if key == k::Escape {
            self.finish(Ok(None));
            return true;
        }
        if key == k::Return || key == k::KP_Enter {
            self.capture();
            return true;
        }
        let mut drag = self.drag.get();
        let Some(view) = self.view(drag.screen) else {
            return false;
        };
        if !drag.adjust(key, modifiers, view) {
            return false;
        }
        self.drag.set(drag);
        self.redraw();
        true
    }

    fn draw(&self, index: usize, area: &gtk::DrawingArea, cr: &cairo::Context) -> Result<()> {
        let screens = self.screens.borrow();
        let Some(screen) = screens.get(index) else {
            return Ok(());
        };
        let allocation = area.allocation();
        let w = f64::from(allocation.width());
        let h = f64::from(allocation.height());
        let view = Viewport::fitted(w, h, screen.width, screen.height);
        if view.width <= 0. || view.height <= 0. {
            return Ok(());
        }
        let fail = |_| CaptureError::ScreenshotCaptureFailed;
        cr.set_source_rgb(0., 0., 0.);
        cr.paint().map_err(fail)?;
        cr.save().map_err(fail)?;
        cr.translate(view.x, view.y);
        cr.scale(
            view.width / f64::from(screen.width),
            view.height / f64::from(screen.height),
        );
        cr.set_source_surface(&screen.surface, 0., 0.)
            .map_err(fail)?;
        cr.paint().map_err(fail)?;
        cr.restore().map_err(fail)?;
        let drag = self.drag.get();
        let selection = if drag.screen == index {
            drag.anchor
                .map(|a| (view.clamp(a), view.clamp(drag.cursor)))
        } else {
            None
        };
        cr.set_source_rgba(0.035, 0.047, 0.086, 0.40);
        cr.rectangle(0., 0., w, h);
        if let Some((a, b)) = selection {
            cr.rectangle(
                a.x.min(b.x),
                a.y.min(b.y),
                (a.x - b.x).abs(),
                (a.y - b.y).abs(),
            );
        }
        cr.set_fill_rule(cairo::FillRule::EvenOdd);
        cr.fill().map_err(fail)?;
        cr.set_fill_rule(cairo::FillRule::Winding);
        if let Some((a, b)) = selection {
            let x = a.x.min(b.x);
            let y = a.y.min(b.y);
            let sw = (a.x - b.x).abs();
            let sh = (a.y - b.y).abs();
            cr.rectangle(x + 0.5, y + 0.5, sw, sh);
            cr.set_source_rgba(0.05, 0.03, 0.1, 0.8);
            cr.set_line_width(3.);
            cr.stroke_preserve().map_err(fail)?;
            cr.set_source_rgb(0.72, 0.61, 1.);
            cr.set_line_width(1.5);
            cr.stroke().map_err(fail)?;
            if let Some(rect) = PixelRect::from_drag(a, b, view, screen.width, screen.height) {
                let label = format!("{} × {}", rect.width, rect.height);
                cr.select_font_face("Sans", cairo::FontSlant::Normal, cairo::FontWeight::Normal);
                cr.set_font_size(12.);
                let ext = cr.text_extents(&label).map_err(fail)?;
                let badge_w = ext.width() + 20.;
                let bx = (x + sw - badge_w).clamp(4., (w - badge_w - 4.).max(4.));
                let by = if y + sh + 32. < h {
                    y + sh + 7.
                } else {
                    (y + sh - 31.).max(4.)
                };
                rounded_rect(cr, bx, by, badge_w, 25., 5.);
                cr.set_source_rgb(0.09, 0.105, 0.16);
                cr.fill().map_err(fail)?;
                cr.set_source_rgb(0.96, 0.96, 1.);
                cr.move_to(bx + 10., by + 17.);
                cr.show_text(&label).map_err(fail)?;
            }
        } else if drag.screen == index {
            let p = view.clamp(drag.cursor);
            cr.set_source_rgba(1., 1., 1., 0.85);
            cr.set_line_width(1.);
            cr.move_to(p.x - 10., p.y + 0.5);
            cr.line_to(p.x + 10., p.y + 0.5);
            cr.move_to(p.x + 0.5, p.y - 10.);
            cr.line_to(p.x + 0.5, p.y + 10.);
            cr.stroke().map_err(fail)?;
        }
        Ok(())
    }
}

impl Drop for Session {
    fn drop(&mut self) {
        for screen in self.screens.get_mut().drain(..) {
            screen.window.close();
        }
        if let Some(timer) = self.timer.get_mut().take() {
            timer.remove();
        }
        if let Some(timer) = self.geometry_timer.get_mut().take() {
            timer.remove();
        }
        for (object, id) in self.signals.get_mut().drain(..) {
            object.disconnect(id);
        }
        gtk::StyleContext::remove_provider_for_screen(&self.gdk_screen, &self.style);
    }
}

fn rounded_rect(cr: &cairo::Context, x: f64, y: f64, w: f64, h: f64, r: f64) {
    use std::f64::consts::{FRAC_PI_2, PI};
    cr.new_sub_path();
    cr.arc(x + w - r, y + r, r, -FRAC_PI_2, 0.);
    cr.arc(x + w - r, y + h - r, r, 0., FRAC_PI_2);
    cr.arc(x + r, y + h - r, r, FRAC_PI_2, PI);
    cr.arc(x + r, y + r, r, PI, PI + FRAC_PI_2);
    cr.close_path();
}

fn begin(
    id: u64,
    frames: Vec<Frame>,
    sender: tauri::async_runtime::Sender<SelectionResult>,
    application: Option<&gtk::Application>,
) -> Result<()> {
    if ACTIVE.with(|active| active.borrow().is_some()) {
        return Err(CaptureError::ScreenshotUnavailable);
    }
    let display = gdk::Display::default().ok_or(CaptureError::ScreenshotUnavailable)?;
    let gdk_screen = gdk::Screen::default().ok_or(CaptureError::ScreenshotUnavailable)?;
    let monitors: Vec<_> = (0..display.n_monitors())
        .map(|i| display.monitor(i))
        .collect::<Option<_>>()
        .ok_or(CaptureError::ScreenshotUnavailable)?;
    let geometry: Vec<_> = monitors
        .iter()
        .map(|m| {
            let r = m.geometry();
            MonitorRect {
                x: r.x(),
                y: r.y(),
                width: r.width(),
                height: r.height(),
            }
        })
        .collect();
    let metadata: Vec<_> = frames
        .iter()
        .map(|f| (f.position, f.logical_size))
        .collect();
    let mapping = map_monitors(&metadata, &geometry)?;
    if frames.is_empty() {
        return Err(CaptureError::ScreenshotUnavailable);
    }
    let style = gtk::CssProvider::new();
    style.load_from_data(b"#capture-selection-toolbar, #capture-selection-help { background: #171b29; color: #f5f4ff; border: 1px solid rgba(255,255,255,0.18); border-radius: 10px; padding: 10px 14px; } #capture-selection-toolbar label { color: #f5f4ff; font-size: 13px; } #capture-selection-toolbar button { background: rgba(255,255,255,0.08); color: #f5f4ff; border: 1px solid rgba(255,255,255,0.25); border-radius: 6px; padding: 6px 12px; font-size: 13px; } #capture-selection-toolbar button:focus { outline: 2px solid #b69aff; } #capture-selection-help { font-size: 12px; }")
        .map_err(|_|CaptureError::ScreenshotUnavailable)?;
    let session = Rc::new(Session {
        id,
        screens: RefCell::new(Vec::new()),
        drag: Cell::new(Drag {
            screen: 0,
            anchor: None,
            cursor: Point {
                x: f64::from(geometry[mapping[0]].width) / 2.,
                y: f64::from(geometry[mapping[0]].height) / 2.,
            },
            mouse_down: false,
        }),
        done: Cell::new(false),
        sender: RefCell::new(Some(sender)),
        timer: RefCell::new(None),
        geometry_timer: RefCell::new(None),
        signals: RefCell::new(Vec::new()),
        style,
        gdk_screen,
    });
    for (index, (frame, monitor_index)) in frames.into_iter().zip(mapping).enumerate() {
        let surface = cairo::ImageSurface::create_for_data(
            frame.pixels,
            cairo::Format::ARgb32,
            frame.width as i32,
            frame.height as i32,
            frame.width as i32 * 4,
        )
        .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
        let window = gtk::Window::new(gtk::WindowType::Toplevel);
        window.set_application(application);
        window.set_title("Pandatask Capture — select an area");
        window.set_decorated(false);
        // GTK's fixed-size geometry hints override the compositor's fullscreen
        // configure on Wayland. Fullscreen controls placement; GTK must accept
        // the display's configured dimensions.
        window.set_resizable(true);
        window.set_default_size(
            geometry[monitor_index].width,
            geometry[monitor_index].height,
        );
        window.set_keep_above(true);
        window.set_skip_taskbar_hint(true);
        window.set_skip_pager_hint(true);
        let overlay = gtk::Overlay::new();
        let area = gtk::DrawingArea::new();
        area.set_can_focus(true);
        area.add_events(
            gdk::EventMask::BUTTON_PRESS_MASK
                | gdk::EventMask::BUTTON_RELEASE_MASK
                | gdk::EventMask::POINTER_MOTION_MASK,
        );
        if let Some(accessible) = area.accessible() {
            accessible.set_name("Screenshot area selection");
            accessible.set_description("Drag and release to capture. Arrow keys move, Space starts a rectangle, Enter captures, Escape cancels. A rectangle stays within one display.");
        }
        overlay.add(&area);
        let bar = gtk::Box::new(gtk::Orientation::Horizontal, 18);
        bar.set_widget_name("capture-selection-toolbar");
        bar.set_halign(gtk::Align::Center);
        bar.set_valign(gtk::Align::Start);
        bar.set_margin_top(24);
        let title = gtk::Label::new(None);
        title.set_markup("<b>Select an area</b>");
        bar.pack_start(&title, false, false, 0);
        bar.pack_start(
            &gtk::Label::new(Some("Drag and release to capture")),
            false,
            false,
            0,
        );
        let cancel = gtk::Button::with_label("Cancel  Esc");
        bar.pack_start(&cancel, false, false, 0);
        overlay.add_overlay(&bar);
        let help = gtk::Label::new(Some(
            "Arrows move · Space starts · Enter captures · Shift moves faster · R resets",
        ));
        help.set_widget_name("capture-selection-help");
        help.set_halign(gtk::Align::Center);
        help.set_valign(gtk::Align::End);
        help.set_margin_bottom(24);
        overlay.add_overlay(&help);
        overlay.set_overlay_pass_through(&help, true);
        window.add(&overlay);
        let weak = Rc::downgrade(&session);
        cancel.connect_clicked(move |_| {
            if let Some(s) = weak.upgrade() {
                s.finish(Ok(None));
            }
        });
        let weak = Rc::downgrade(&session);
        window.connect_delete_event(move |_, _| {
            if let Some(s) = weak.upgrade()
                && !s.done.get()
            {
                s.finish(Ok(None));
                return glib::Propagation::Stop;
            }
            glib::Propagation::Proceed
        });
        let weak = Rc::downgrade(&session);
        window.connect_key_press_event(move |window, event| {
            // Tab must reach the native Cancel button with its ordinary activation.
            if event.keyval() != gdk::keys::constants::Escape
                && window
                    .focused_widget()
                    .is_some_and(|focus| focus.is::<gtk::Button>())
            {
                return glib::Propagation::Proceed;
            }
            if weak
                .upgrade()
                .is_some_and(|s| s.key(event.keyval(), event.state()))
            {
                glib::Propagation::Stop
            } else {
                glib::Propagation::Proceed
            }
        });
        let weak = Rc::downgrade(&session);
        area.connect_draw(move |area, cr| {
            if let Some(s) = weak.upgrade()
                && let Err(error) = s.draw(index, area, cr)
            {
                s.finish(Err(error));
            }
            glib::Propagation::Stop
        });
        area.connect_realize(move |area| {
            if let Some(window) = area.window() {
                window.set_cursor(gdk::Cursor::from_name(&window.display(), "crosshair").as_ref());
            }
        });
        let weak = Rc::downgrade(&session);
        area.connect_button_press_event(move |area, event| {
            if let Some(s) = weak.upgrade() {
                if event.button() == 3 {
                    s.finish(Ok(None));
                } else if event.button() == 1
                    && let Some(view) = s.view(index)
                {
                    let (x, y) = event.position();
                    let p = view.clamp(Point { x, y });
                    s.drag.set(Drag {
                        screen: index,
                        anchor: Some(p),
                        cursor: p,
                        mouse_down: true,
                    });
                    area.grab_focus();
                    s.redraw();
                }
            }
            glib::Propagation::Stop
        });
        let weak = Rc::downgrade(&session);
        area.connect_motion_notify_event(move |_, event| {
            if let Some(s) = weak.upgrade() {
                let mut drag = s.drag.get();
                let (x, y) = event.position();
                if !drag.mouse_down && drag.anchor.is_none() {
                    drag.screen = index;
                }
                if drag.screen == index
                    && let Some(view) = s.view(index)
                {
                    drag.cursor = view.clamp(Point { x, y });
                    s.drag.set(drag);
                    s.redraw();
                }
            }
            glib::Propagation::Stop
        });
        let weak = Rc::downgrade(&session);
        area.connect_button_release_event(move |_, event| {
            if event.button() == 1
                && let Some(s) = weak.upgrade()
            {
                let mut drag = s.drag.get();
                if drag.mouse_down && drag.screen == index {
                    let (x, y) = event.position();
                    if let Some(view) = s.view(index) {
                        drag.cursor = view.clamp(Point { x, y });
                    }
                    drag.mouse_down = false;
                    s.drag.set(drag);
                    s.capture();
                    s.redraw();
                }
            }
            glib::Propagation::Stop
        });
        window.fullscreen_on_monitor(&session.gdk_screen, monitor_index as i32);
        session.screens.borrow_mut().push(Screen {
            window,
            monitor: monitors[monitor_index].clone(),
            area,
            surface,
            width: frame.width,
            height: frame.height,
        });
    }
    gtk::StyleContext::add_provider_for_screen(
        &session.gdk_screen,
        &session.style,
        gtk::STYLE_PROVIDER_PRIORITY_APPLICATION,
    );
    let weak = Rc::downgrade(&session);
    let timer = glib::timeout_add_local_once(Duration::from_secs(300), move || {
        if let Some(s) = weak.upgrade() {
            s.timer.take();
            s.finish(Ok(None));
        }
    });
    *session.timer.borrow_mut() = Some(timer);
    let weak = Rc::downgrade(&session);
    let added = display.connect_monitor_added(move |_, _| {
        if let Some(s) = weak.upgrade() {
            s.finish(Ok(None));
        }
    });
    let weak = Rc::downgrade(&session);
    let removed = display.connect_monitor_removed(move |_, _| {
        if let Some(s) = weak.upgrade() {
            s.finish(Ok(None));
        }
    });
    session
        .signals
        .borrow_mut()
        .push((display.clone().upcast(), added));
    session
        .signals
        .borrow_mut()
        .push((display.upcast(), removed));
    for monitor in monitors {
        for property in ["geometry", "scale-factor"] {
            let weak = Rc::downgrade(&session);
            let signal = monitor.connect_notify_local(Some(property), move |_, _| {
                if let Some(s) = weak.upgrade() {
                    s.finish(Ok(None));
                }
            });
            session
                .signals
                .borrow_mut()
                .push((monitor.clone().upcast(), signal));
        }
    }
    ACTIVE.with(|active| *active.borrow_mut() = Some(session.clone()));
    let windows: Vec<_> = session
        .screens
        .borrow()
        .iter()
        .map(|s| s.window.clone())
        .collect();
    let first_area = session.screens.borrow().first().map(|s| s.area.clone());
    for window in &windows {
        window.show_all();
    }
    let weak = Rc::downgrade(&session);
    *session.geometry_timer.borrow_mut() = Some(glib::timeout_add_local_once(
        Duration::from_millis(1_000),
        move || {
            if let Some(s) = weak.upgrade() {
                s.geometry_timer.take();
                let valid = (0..s.screens.borrow().len()).all(|index| s.view(index).is_some());
                if !valid {
                    s.finish(Err(CaptureError::ScreenshotUnavailable));
                }
            }
        },
    ));
    if let Some(window) = windows.first() {
        window.present();
    }
    if let Some(area) = first_area {
        area.grab_focus();
    }
    Ok(())
}

struct CancelOnDrop<R: tauri::Runtime> {
    app: tauri::AppHandle<R>,
    id: u64,
}
impl<R: tauri::Runtime> Drop for CancelOnDrop<R> {
    fn drop(&mut self) {
        let id = self.id;
        let _ = self.app.run_on_main_thread(move || {
            ACTIVE.with(|active| {
                let session = active.borrow().as_ref().filter(|s| s.id == id).cloned();
                if let Some(session) = session {
                    session.finish(Ok(None));
                }
            });
        });
    }
}

pub(crate) async fn select<R: tauri::Runtime>(
    app: &tauri::AppHandle<R>,
    frames: Vec<Frame>,
) -> SelectionResult {
    let id = NEXT_ID.fetch_add(1, Ordering::Relaxed);
    let (sender, mut receiver) = tauri::async_runtime::channel(1);
    let _guard = CancelOnDrop {
        app: app.clone(),
        id,
    };
    let failure_sender = sender.clone();
    let ui_app = app.clone();
    app.run_on_main_thread(move || {
        use tauri::Manager;
        let application = ui_app
            .get_webview_window(crate::capture_windows::TOOLBAR)
            .and_then(|w| w.gtk_window().ok())
            .and_then(|w| w.application());
        if let Err(error) = begin(id, frames, sender, application.as_ref()) {
            let _ = failure_sender.try_send(Err(error));
        }
    })
    .map_err(|_| CaptureError::ScreenshotUnavailable)?;
    receiver
        .recv()
        .await
        .ok_or(CaptureError::ScreenshotUnavailable)?
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    #[ignore = "requires an explicitly enabled native compositor; synthetic pixels only"]
    fn native_fullscreen_geometry_and_crop() {
        assert_eq!(
            std::env::var("PANDATASK_CAPTURE_NATIVE_OVERLAY_TEST").as_deref(),
            Ok("1")
        );
        gtk::init().expect("native GTK display");
        let display = gdk::Display::default().unwrap();
        let monitor = display.monitor(0).unwrap();
        let geometry = monitor.geometry();
        let width = geometry.width() as u32;
        let height = geometry.height() as u32;
        let pixels =
            zeroize::Zeroizing::new([18_u8, 52, 86, 255].repeat(width as usize * height as usize));
        let frame = Frame {
            width,
            height,
            pixels,
            position: Some((geometry.x(), geometry.y())),
            logical_size: Some((geometry.width(), geometry.height())),
        };
        let (sender, mut receiver) = tauri::async_runtime::channel(1);
        begin(909_017, vec![frame], sender, None).expect("synthetic overlay");
        let session = ACTIVE.with(|active| active.borrow().as_ref().unwrap().clone());
        let context = glib::MainContext::default();
        let until = std::time::Instant::now() + Duration::from_millis(800);
        while std::time::Instant::now() < until {
            while context.pending() {
                context.iteration(false);
            }
            std::thread::sleep(Duration::from_millis(10));
        }
        assert!(
            session.view(0).is_some(),
            "overlay must cover the actual logical monitor"
        );
        session.drag.set(Drag {
            screen: 0,
            anchor: Some(Point { x: 40., y: 50. }),
            cursor: Point { x: 140., y: 110. },
            mouse_down: false,
        });
        session.capture();
        let cropped = receiver
            .try_recv()
            .expect("selection response")
            .expect("crop")
            .expect("rectangle");
        assert_eq!((cropped.width, cropped.height), (100, 60));
        assert!(
            cropped
                .rgba
                .as_chunks::<4>()
                .0
                .iter()
                .all(|pixel| *pixel == [86, 52, 18, 255])
        );
        assert!(ACTIVE.with(|active| active.borrow().is_none()));
    }

    #[test]
    fn keyboard_selection_anchors_extends_clamps_and_resets() {
        use gdk::keys::constants as k;
        let view = Viewport {
            x: 0.,
            y: 0.,
            width: 100.,
            height: 60.,
        };
        let mut drag = Drag {
            screen: 0,
            anchor: None,
            cursor: Point { x: 50., y: 30. },
            mouse_down: false,
        };
        let normal = gdk::ModifierType::empty();
        let fast = gdk::ModifierType::SHIFT_MASK;
        assert!(drag.adjust(k::space, normal, view));
        assert_eq!(drag.anchor, Some(Point { x: 50., y: 30. }));
        drag.adjust(k::Right, fast, view);
        drag.adjust(k::Down, fast, view);
        assert_eq!(
            PixelRect::from_drag(drag.anchor.unwrap(), drag.cursor, view, 200, 120),
            Some(PixelRect {
                x: 100,
                y: 60,
                width: 20,
                height: 20
            })
        );
        for _ in 0..20 {
            drag.adjust(k::Left, fast, view);
            drag.adjust(k::Up, fast, view);
        }
        assert_eq!(drag.cursor, Point { x: 0., y: 0. });
        drag.adjust(k::r, normal, view);
        assert!(drag.anchor.is_none());
        assert!(!drag.adjust(k::Tab, normal, view));
    }
    #[test]
    fn matches_negative_origins_and_independent_scaled_monitors() {
        let monitors = [
            MonitorRect {
                x: -1280,
                y: 0,
                width: 1280,
                height: 720,
            },
            MonitorRect {
                x: 0,
                y: 0,
                width: 1536,
                height: 864,
            },
        ];
        assert_eq!(
            map_monitors(
                &[
                    (Some((0, 0)), Some((1536, 864))),
                    (Some((-1280, 0)), Some((1280, 720)))
                ],
                &monitors
            )
            .unwrap(),
            vec![1, 0]
        );
        assert!(map_monitors(&[(None, Some((1536, 864)))], &monitors).is_err());
        assert!(map_monitors(&[(Some((0, 0)), Some((1920, 1080)))], &monitors).is_err());
        assert!(map_monitors(&[(Some((0, 0)), Some((1536, 864))); 2], &monitors).is_err());
        assert!(
            map_monitors(
                &[(Some((0, 0)), Some((1536, 864)))],
                &[monitors[1], monitors[1]]
            )
            .is_err()
        );
        assert_eq!(
            map_monitors(&[(None, None)], &monitors[..1]).unwrap(),
            vec![0]
        );
    }
}
