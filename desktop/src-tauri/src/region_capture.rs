//! One-shot portal permission, native frame acquisition, then a stopped-stream overlay.

use crate::{
    error::{CaptureError, Result},
    region_image, region_overlay,
    screencast_frames::{self, Source},
    screencast_token,
};
use ashpd::desktop::{
    PersistMode, Session,
    screencast::{CursorMode, Screencast, SelectSourcesOptions, SourceType},
};
use std::{fs::File, sync::Arc, time::Duration};
use tauri::{AppHandle, Runtime};
use zeroize::Zeroizing;

/// Also closes on early error or cancellation of the IPC future.
struct CloseSession(Option<Arc<Session<Screencast>>>);
impl Drop for CloseSession {
    fn drop(&mut self) {
        if let Some(session) = self.0.take() {
            tauri::async_runtime::spawn(async move {
                let _ = session.close().await;
            });
        }
    }
}

fn cancelled(error: &ashpd::Error) -> bool {
    matches!(error, ashpd::Error::Response(_))
        && error.to_string() == "Portal request was cancelled"
}

pub(crate) async fn request<R: Runtime>(app: &AppHandle<R>) -> Result<Option<File>> {
    let proxy = Screencast::new()
        .await
        .map_err(|_| CaptureError::ScreenshotUnavailable)?;
    if !proxy
        .available_source_types()
        .await
        .map_err(|_| CaptureError::ScreenshotUnavailable)?
        .contains(SourceType::Monitor)
    {
        return Err(CaptureError::ScreenshotUnavailable);
    }
    let session = Arc::new(
        proxy
            .create_session(Default::default())
            .await
            .map_err(|_| CaptureError::ScreenshotUnavailable)?,
    );
    let mut closer = CloseSession(Some(session.clone()));
    // The token store serializes read/delete/replace even if a blocking worker
    // outlives cancellation. An unavailable vault uses a new permission request.
    let token = if proxy.version() >= 4 {
        tauri::async_runtime::spawn_blocking(screencast_token::take_restore_token)
            .await
            .ok()
            .and_then(std::result::Result::ok)
            .flatten()
    } else {
        None
    };
    let mut options = SelectSourcesOptions::default()
        .set_sources(Some(SourceType::Monitor.into()))
        .set_multiple(true);
    if proxy.version() >= 2 {
        options = options.set_cursor_mode(CursorMode::Hidden);
    }
    if proxy.version() >= 4 {
        options = options
            .set_persist_mode(PersistMode::ExplicitlyRevoked)
            .set_restore_token(token.as_deref().map(String::as_str));
    }
    let selection = proxy.select_sources(&session, options).await;
    match selection.and_then(|r| r.response()) {
        Ok(()) => {}
        Err(error) if cancelled(&error) => return Ok(None),
        Err(_) => return Err(CaptureError::ScreenshotUnavailable),
    }
    let response = match proxy
        .start(&session, None, Default::default())
        .await
        .and_then(|r| r.response())
    {
        Ok(response) => response,
        Err(error) if cancelled(&error) => return Ok(None),
        Err(_) => return Err(CaptureError::ScreenshotUnavailable),
    };
    let sources: Vec<_> = response
        .streams()
        .iter()
        .map(|stream| Source {
            node_id: stream.pipe_wire_node_id(),
            position: stream.position(),
            logical_size: stream.size(),
        })
        .collect();
    if sources.is_empty() || sources.len() > region_image::MAX_MONITORS {
        return Err(CaptureError::ScreenshotUnavailable);
    }
    if let Some(token) = response
        .restore_token()
        .map(|s| Zeroizing::new(s.to_owned()))
    {
        let _ = tauri::async_runtime::spawn_blocking(move || {
            screencast_token::store_restore_token(&token)
        })
        .await;
    }
    let fd = proxy
        .open_pipe_wire_remote(&session, Default::default())
        .await
        .map_err(|_| CaptureError::ScreenshotUnavailable)?;
    let frames = tauri::async_runtime::spawn_blocking(move || {
        // Let the permission chooser leave the compositor before taking a frame.
        std::thread::sleep(Duration::from_millis(300));
        screencast_frames::snapshot(fd, sources)
    })
    .await
    .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
    // No live streams remain when drawing or waiting for the user's selection.
    session
        .close()
        .await
        .map_err(|_| CaptureError::ScreenshotUnavailable)?;
    closer.0.take();
    let Some(crop) = region_overlay::select(app, frames?).await? else {
        return Ok(None);
    };
    tauri::async_runtime::spawn_blocking(move || region_image::encode_png(crop))
        .await
        .map_err(|_| CaptureError::ScreenshotCaptureFailed)?
        .map(Some)
}
