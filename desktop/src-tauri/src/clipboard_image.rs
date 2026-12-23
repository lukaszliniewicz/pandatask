//! One image from the clipboard, read only when the person pastes into the
//! composer. Nothing here watches the clipboard or reads its text.

use crate::{
    error::{CaptureError, Result},
    region_image::{CroppedPixels, encode_png, flatten_pixels},
};
use gtk::{gdk, gdk_pixbuf};
use std::{fs::File, time::Duration};
use tauri::{AppHandle, Runtime};

const READ_WAIT: Duration = Duration::from_secs(8);

/// Decoded pixels rather than the offered file: the copy that is kept then has
/// one known format and none of the metadata another application put in it.
struct PastedImage {
    pixels: gtk::glib::Bytes,
    width: i32,
    height: i32,
    stride: i32,
    channels: i32,
}

/// Returns `None` when the clipboard holds no image GTK can read.
pub(crate) async fn read<R: Runtime>(app: &AppHandle<R>) -> Result<Option<File>> {
    let (sender, mut receiver) = tauri::async_runtime::channel(1);
    app.run_on_main_thread(move || {
        let overdue = sender.clone();
        gtk::Clipboard::get(&gdk::SELECTION_CLIPBOARD).request_image(move |_, image| {
            let _ = sender.try_send(Some(image.map(pasted_image)));
        });
        gtk::glib::timeout_add_local_once(READ_WAIT, move || {
            let _ = overdue.try_send(None);
        });
    })
    .map_err(|_| CaptureError::ClipboardUnavailable)?;
    // Another application supplies the image. One that has hung must not keep
    // the draft busy, because saving and quitting wait for it.
    let image = receiver
        .recv()
        .await
        .flatten()
        .ok_or(CaptureError::ClipboardUnavailable)?;
    let Some(image) = image else {
        return Ok(None);
    };
    tauri::async_runtime::spawn_blocking(move || flatten(&image).and_then(encode_png).map(Some))
        .await
        .map_err(|_| CaptureError::ScreenshotCaptureFailed)?
}

fn pasted_image(image: &gdk_pixbuf::Pixbuf) -> PastedImage {
    PastedImage {
        pixels: image.read_pixel_bytes(),
        width: image.width(),
        height: image.height(),
        stride: image.rowstride(),
        channels: image.n_channels(),
    }
}

fn flatten(image: &PastedImage) -> Result<CroppedPixels> {
    let size =
        |value: i32| usize::try_from(value).map_err(|_| CaptureError::ScreenshotCaptureFailed);
    flatten_pixels(
        &image.pixels,
        size(image.width)?,
        size(image.height)?,
        size(image.stride)?,
        size(image.channels)?,
    )
}
