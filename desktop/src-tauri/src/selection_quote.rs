//! Editable presentation of a selection. The original quotation belongs to the
//! structured source; this text is only a convenient, editable citation.

use crate::capture::{SourceObservationCapture, SourceObservationMethod};

/// Dragging over a line easily takes in the space after it.
pub(crate) fn quoted(text: &str) -> String {
    format!("“{}”", text.trim())
}

pub(crate) fn format_selection(text: &str, source: Option<&SourceObservationCapture>) -> String {
    let mut result = quoted(text);
    if let Some(capture) = source {
        let source = &capture.source;
        let unverified = source.method == SourceObservationMethod::DesktopPrimarySelection;
        // File names, paths and local window titles remain in private source
        // metadata. Plain note content can later be explicitly published.
        let web_url = source
            .url
            .as_deref()
            .filter(|url| url.starts_with("https://") || url.starts_with("http://"));
        let mut labels = Vec::new();
        if let Some(app) = source
            .application
            .as_deref()
            .map(one_line)
            .filter(|s| !s.is_empty())
        {
            labels.push(app);
        }
        if web_url.is_some()
            && let Some(title) = source
                .title
                .as_deref()
                .map(one_line)
                .filter(|s| !s.is_empty())
            && !labels.contains(&title)
        {
            labels.push(title);
        }
        if !labels.is_empty() || web_url.is_some() {
            result.push_str("\n\n--- ");
            result.push_str(&labels.join(" · "));
            if unverified {
                if !labels.is_empty() {
                    result.push(' ');
                }
                result.push_str("(source unverified)");
            }
            if let Some(url) = web_url {
                if !labels.is_empty() || unverified {
                    result.push('\n');
                }
                result.push_str(url);
            }
        }
    }
    result.push_str("\n\n");
    result
}

fn one_line(value: &str) -> String {
    value.split_whitespace().collect::<Vec<_>>().join(" ")
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::capture::SourceCaptureAction;

    #[test]
    fn quotes_keep_paragraphs_and_leave_room_for_comments() {
        let source = SourceObservationCapture::desktop_accessibility_selection(
            SourceCaptureAction::Save,
            1,
            Some("Firefox".into()),
            None,
        )
        .with_document_context(
            Some("A public article".into()),
            Some("https://example.test/article".into()),
        );
        assert_eq!(
            format_selection("One.\nTwo.", Some(&source)),
            "“One.\nTwo.”\n\n--- Firefox · A public article\nhttps://example.test/article\n\n"
        );
    }

    #[test]
    fn local_document_details_are_not_copied_into_publishable_content() {
        let source = SourceObservationCapture::desktop_accessibility_selection(
            SourceCaptureAction::Save,
            1,
            Some("Writer".into()),
            Some("Private file.odt".into()),
        )
        .with_document_context(
            Some("Private file.odt".into()),
            Some("file:///private/file.odt".into()),
        );
        assert_eq!(
            format_selection("Passage", Some(&source)),
            "“Passage”\n\n--- Writer\n\n"
        );
        assert_eq!(format_selection("Passage", None), "“Passage”\n\n");
    }

    #[test]
    fn primary_context_is_not_presented_as_verified_attribution() {
        let source = SourceObservationCapture::desktop_primary_selection(
            SourceCaptureAction::Save,
            1,
            Some("Firefox".into()),
            None,
        );
        assert_eq!(
            format_selection("Passage", Some(&source)),
            "“Passage”\n\n--- Firefox (source unverified)\n\n"
        );
    }
}
