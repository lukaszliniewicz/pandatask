//! Keyboard activation shared by the editor and explicit PRIMARY fallback.
//! Call on GTK's main thread, only after any source selection read is finished.

use crate::error::{CaptureError, Result};
use gtk::{
    glib::{
        prelude::ObjectExt,
        translate::{ToGlibPtr, from_glib},
    },
    prelude::GtkWindowExt,
    prelude::WidgetExt,
};
use tauri::{Runtime, Webview, WebviewWindow};

pub(crate) fn present_for_input<R: Runtime>(
    window: &WebviewWindow<R>,
    token: Option<&str>,
) -> Result<()> {
    set_focusable(window, true)?;
    let native = window
        .gtk_window()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    if let Some(token) = token {
        let display = native.display();
        // SAFETY: GTK is initialized and this function runs on its main thread.
        // The GDK type getter is process-global and returns a valid GType.
        let wayland_type: gtk::glib::Type =
            unsafe { from_glib(gdk_wayland_sys::gdk_wayland_display_get_type()) };
        if display.type_().is_a(wayland_type) {
            // SAFETY: the runtime type check establishes a Wayland display;
            // both borrowed pointers remain valid for this synchronous call.
            let display_ptr: *mut gtk::gdk::ffi::GdkDisplay = display.to_glib_none().0;
            unsafe {
                gdk_wayland_sys::gdk_wayland_display_set_startup_notification_id(
                    display_ptr.cast(),
                    token.to_glib_none().0,
                );
            }
        } else {
            native.set_startup_id(token);
        }
    }
    // Tauri's setters enqueue window operations even from the GTK thread. Keep
    // focusability, the one-use token and presentation in the same GTK turn;
    // otherwise presentation can overtake the focusability change.
    native.present_with_time(gtk::gdk::ffi::GDK_CURRENT_TIME as u32);
    crate::kwin::request(window, None, true);
    // WebviewWindow::set_focus targets the top-level window. Wry's separate
    // webview focus operation makes the embedded GTK widget accept keyboard input.
    let webview: &Webview<R> = window.as_ref();
    webview
        .set_focus()
        .map_err(|_| CaptureError::StorageUnavailable)
}

/// Keep both GTK focus policies aligned when returning to the passive toolbar.
/// Call on GTK's main thread, including timeout/cancellation restoration.
pub(crate) fn set_focusable<R: Runtime>(
    window: &WebviewWindow<R>,
    accepts_focus: bool,
) -> Result<()> {
    let native = window
        .gtk_window()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    native.set_accept_focus(accepts_focus);
    native.set_focus_on_map(accepts_focus);
    if !accepts_focus {
        crate::kwin::request(window, None, false);
    }
    Ok(())
}
