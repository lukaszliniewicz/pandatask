//! What a saved capture is about, for a list that shows many of them.

use super::*;
use crate::capture::SourceObservation;

const BEGINNING_CHARS: usize = 100;
/// The list never shows more.
const MAX_SUMMARIES: usize = 50;

#[derive(Clone, Debug, serde::Serialize, PartialEq, Eq)]
#[serde(rename_all = "camelCase")]
pub struct CaptureSummary {
    pub capture_id: String,
    /// Its title or how its text begins. Nothing for a picture without words.
    pub beginning: Option<String>,
    pub source: Option<SummarySource>,
}

/// The page or document a capture is from. Captures with the same key belong together.
#[derive(Clone, Debug, serde::Serialize, PartialEq, Eq)]
pub struct SummarySource {
    pub key: String,
    pub title: String,
}

impl<K: KeyProvider> Spool<K> {
    /// Captures that are gone or cannot be read are left out.
    pub fn capture_summaries(&self, capture_ids: &[String]) -> Result<Vec<CaptureSummary>> {
        if capture_ids.len() > MAX_SUMMARIES {
            return Err(CaptureError::InvalidReceiptLimit);
        }
        Ok(capture_ids
            .iter()
            .filter_map(|id| self.get_capture(id).ok())
            .map(|mut capture| {
                let summary = CaptureSummary {
                    beginning: capture
                        .title
                        .as_deref()
                        .and_then(beginning)
                        .or_else(|| beginning(&capture.text)),
                    source: capture
                        .source_observation
                        .as_ref()
                        .and_then(|observed| source(&observed.source)),
                    capture_id: std::mem::take(&mut capture.receipt.capture_id),
                };
                capture.text.zeroize();
                summary
            })
            .collect())
    }
}

fn beginning(text: &str) -> Option<String> {
    let mut words = text.split_whitespace();
    let mut result = words.next()?.to_owned();
    for word in words {
        if result.chars().count() > BEGINNING_CHARS {
            break;
        }
        result.push(' ');
        result.push_str(word);
    }
    if result.chars().count() > BEGINNING_CHARS {
        result = result.chars().take(BEGINNING_CHARS).collect();
        result.push('…');
    }
    Some(result)
}

/// An application alone is not a text: two notes from the same browser have
/// nothing in common.
fn source(observed: &SourceObservation) -> Option<SummarySource> {
    let address = observed
        .url
        .as_deref()
        .or(observed.file_locator.as_deref())
        .map(without_place);
    let title = [&observed.title, &observed.window]
        .into_iter()
        .flatten()
        .map(|name| name.trim())
        .find(|name| !name.is_empty())
        .or(address)?;
    Some(SummarySource {
        key: address.unwrap_or(title).to_owned(),
        title: title.to_owned(),
    })
}

/// The address without the place on the page. Some sites put the page itself
/// after the sign.
fn without_place(url: &str) -> &str {
    match url.split_once('#') {
        Some((page, place)) if !place.starts_with(['/', '!']) => page,
        _ => url,
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::key_store::TestKeyProvider;

    fn from_page(title: &str, url: &str) -> SourceObservationCapture {
        SourceObservationCapture::desktop_accessibility_selection(
            SourceCaptureAction::Save,
            1_786_000_000_123,
            Some("Firefox".into()),
            Some(format!("{title} — Mozilla Firefox")),
        )
        .with_document_context(Some(title.into()), Some(url.into()))
    }

    #[test]
    fn captures_from_one_page_share_a_key_and_unreadable_ones_are_left_out() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = directory.path().join("state").join("summaries.sqlite3");
        let mut spool = Spool::open(&path, TestKeyProvider::new([43; 32])).expect("open spool");
        let mut save = |passage: &str, source| {
            spool
                .save_passage(passage, source)
                .expect("save")
                .capture_id
        };
        let ids = [
            save(
                "First\n passage",
                Some(from_page("An article", "https://example.test/a#top")),
            ),
            save(
                &"word ".repeat(60),
                Some(from_page("An article", "https://example.test/a#end")),
            ),
            save(
                "An app",
                Some(from_page("A chat", "https://example.test/#/room/1")),
            ),
            save("No source", None),
            Uuid::now_v7().to_string(),
        ];
        let summaries = spool.capture_summaries(&ids).expect("summaries");
        assert_eq!(summaries.len(), 4);
        assert_eq!(summaries[0].capture_id, ids[0]);
        assert_eq!(summaries[0].beginning.as_deref(), Some("“First passage”"));
        let long = summaries[1].beginning.as_deref().expect("beginning");
        assert_eq!(long.chars().count(), BEGINNING_CHARS + 1);
        assert!(long.ends_with('…'));
        assert_eq!(summaries[0].source, summaries[1].source);
        assert_eq!(
            summaries[0].source.as_ref().expect("source").title,
            "An article"
        );
        assert_eq!(
            summaries[2].source.as_ref().expect("source").key,
            "https://example.test/#/room/1"
        );
        assert_eq!(summaries[3].source, None);
    }

    #[test]
    fn a_page_of_a_document_is_a_place_in_it() {
        let key = |address: &str| {
            source(&from_page("A case", address).source)
                .expect("document")
                .key
        };
        assert_eq!(key("file:///tmp/a.pdf#page=2"), "file:///tmp/a.pdf");
        assert_eq!(key("file:///tmp/a.pdf"), "file:///tmp/a.pdf");
        assert_eq!(
            key("https://example.test/#/page"),
            "https://example.test/#/page"
        );
    }

    #[test]
    fn a_window_names_a_source_without_a_document_and_an_application_does_not() {
        let window = SourceObservationCapture::desktop_primary_selection(
            SourceCaptureAction::Save,
            1,
            Some("Chrome".into()),
            Some("A case report - Google Chrome".into()),
        );
        let named = source(&window.source).expect("window");
        assert_eq!(named.key, "A case report - Google Chrome");
        let application = SourceObservationCapture::desktop_primary_selection(
            SourceCaptureAction::Save,
            1,
            Some("Chrome".into()),
            None,
        );
        assert_eq!(source(&application.source), None);
    }
}
