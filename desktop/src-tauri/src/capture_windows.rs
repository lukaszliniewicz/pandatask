//! Capture's two windows. The toolbar stays on screen and never changes size
//! for the others; the panel holds writing, recent captures and settings. The
//! panel's renderer owns every draft and every decision about closing, so
//! those requests go to it alone and the toolbar only passes actions on.

use crate::error::{CaptureError, Result};
use serde::{Deserialize, Serialize};
use tauri::{AppHandle, Emitter, Manager, Runtime, WebviewWindow};

pub(crate) const TOOLBAR: &str = "main";
pub(crate) const PANEL: &str = "panel";

/// The toolbar is a circle in the middle of a window that takes no clicks
/// around it. The buttons unfold from the circle to whichever side has room, so
/// the window itself never has to move for them.
pub(crate) const TOOLBAR_CIRCLE: i32 = 40;
/// From the far side of the circle to the end of the longest row.
pub(crate) const TOOLBAR_REACH: i32 = 320;
pub(crate) const TOOLBAR_WIDTH: i32 = 2 * TOOLBAR_REACH - TOOLBAR_CIRCLE;
/// The empty part on either side of the circle.
pub(crate) const TOOLBAR_MARGIN: i32 = TOOLBAR_REACH - TOOLBAR_CIRCLE;

/// Where the visible part begins, and its width, for a row of `width`.
pub(crate) fn visible_toolbar(width: u32, unfolds_left: bool) -> (i32, i32) {
    let width = i32::try_from(width)
        .unwrap_or(TOOLBAR_REACH)
        .clamp(TOOLBAR_CIRCLE, TOOLBAR_REACH);
    let start = if unfolds_left {
        TOOLBAR_REACH - width
    } else {
        TOOLBAR_MARGIN
    };
    (start, width)
}

pub(crate) fn toolbar<R: Runtime>(app: &AppHandle<R>) -> Result<WebviewWindow<R>> {
    app.get_webview_window(TOOLBAR)
        .ok_or(CaptureError::StorageUnavailable)
}

pub(crate) fn panel<R: Runtime>(app: &AppHandle<R>) -> Result<WebviewWindow<R>> {
    app.get_webview_window(PANEL)
        .ok_or(CaptureError::StorageUnavailable)
}

/// Whether the person is typing or selecting in Capture itself. An unknown
/// answer counts as yes: Capture's own text must never pass for a source.
pub(crate) fn any_focused<R: Runtime>(app: &AppHandle<R>) -> bool {
    [TOOLBAR, PANEL].iter().any(|label| {
        app.get_webview_window(label)
            .is_none_or(|window| window.is_focused().unwrap_or(true))
    })
}

pub(crate) fn tell_panel<R: Runtime, P: Serialize + Clone>(
    app: &AppHandle<R>,
    event: &str,
    payload: P,
) -> Result<()> {
    app.emit_to(PANEL, event, payload)
        .map_err(|_| CaptureError::StorageUnavailable)
}

/// Everything the toolbar can ask for. The panel decides what happens.
#[derive(Clone, Copy, Debug, Deserialize, Serialize, PartialEq, Eq)]
#[serde(rename_all = "kebab-case")]
pub enum ToolbarAction {
    Write,
    Task,
    Settings,
    Problem,
    Screenshot,
    ScreenshotWrite,
    ScreenshotSpeak,
    ScreenshotMarkup,
    Audio,
    DiscardAudio,
    PassageUndo,
    PassageComment,
    PassageDone,
    Hide,
}

/// What the toolbar shows. Labels and status only, never captured text.
#[derive(Clone, Debug, Deserialize, Serialize, PartialEq, Eq)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct ToolbarState {
    pub ready: bool,
    pub busy: bool,
    pub selecting: bool,
    pub screenshot_busy: bool,
    pub screenshot_failed: bool,
    pub audio_busy: bool,
    pub audio_state: String,
    pub audio_elapsed: String,
    pub audio_label: String,
    pub hide_label: String,
    pub can_hide: bool,
    pub can_open_settings: bool,
    pub problem: Option<String>,
    pub passage: Option<ToolbarPassage>,
}

/// A passage that was just saved. The toolbar offers what can still be done.
#[derive(Clone, Debug, Deserialize, Serialize, PartialEq, Eq)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct ToolbarPassage {
    /// Changes with every passage, so that each is shown for its full time.
    pub shown: u32,
    pub label: String,
    /// What the button beside Undo says, or neither button.
    pub comment: Option<String>,
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_row_begins_at_the_circle_on_either_side() {
        let circle = (TOOLBAR_MARGIN, TOOLBAR_CIRCLE);
        assert_eq!(visible_toolbar(0, false), circle);
        assert_eq!(visible_toolbar(0, true), circle);
        assert_eq!(visible_toolbar(240, false), (TOOLBAR_MARGIN, 240));
        let (start, width) = visible_toolbar(240, true);
        assert_eq!(
            (start, start + width),
            (80, TOOLBAR_MARGIN + TOOLBAR_CIRCLE)
        );
        assert_eq!(visible_toolbar(u32::MAX, true), (0, TOOLBAR_REACH));
        let (start, width) = visible_toolbar(9999, false);
        assert_eq!(start + width, TOOLBAR_WIDTH);
    }

    #[test]
    fn toolbar_actions_use_the_names_the_interface_sends() {
        for (action, name) in [
            (ToolbarAction::Write, "write"),
            (ToolbarAction::Task, "task"),
            (ToolbarAction::Settings, "settings"),
            (ToolbarAction::Problem, "problem"),
            (ToolbarAction::Screenshot, "screenshot"),
            (ToolbarAction::ScreenshotWrite, "screenshot-write"),
            (ToolbarAction::ScreenshotSpeak, "screenshot-speak"),
            (ToolbarAction::ScreenshotMarkup, "screenshot-markup"),
            (ToolbarAction::Audio, "audio"),
            (ToolbarAction::DiscardAudio, "discard-audio"),
            (ToolbarAction::PassageUndo, "passage-undo"),
            (ToolbarAction::PassageComment, "passage-comment"),
            (ToolbarAction::PassageDone, "passage-done"),
            (ToolbarAction::Hide, "hide"),
        ] {
            assert_eq!(serde_json::to_value(action).unwrap(), name);
        }
        assert!(serde_json::from_str::<ToolbarAction>("\"quit\"").is_err());
    }
}
