use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};
use url::Url;
use uuid::{Uuid, Variant};
use zeroize::Zeroize;

use crate::error::{CaptureError, Result};

pub const MAX_CAPTURE_BYTES: usize = 64 * 1024;
/// A capture may carry a bounded original source quote beside its edited body.
/// Both text fields retain individual 64 KiB limits and a bounded encoded total.
pub const MAX_CAPTURE_ENVELOPE_BYTES: usize = 320 * 1024;
pub const MAX_RECEIPT_LIMIT: u32 = 50;
pub const MAX_BROWSER_CONTEXT_BYTES: usize = 4 * 1024;
pub const MAX_BROWSER_URL_BYTES: usize = 8 * 1024;
pub const MAX_BROWSER_TITLE_BYTES: usize = 1024;
pub const MAX_BROWSER_EXTENSION_ID_BYTES: usize = 256;
pub const MAX_PASTE_HINT_BYTES: usize = 32 * 1024;
pub const MAX_PASTE_URI_BYTES: usize = 2 * 1024;
pub const MAX_PASTE_FILE_TEXT_BYTES: usize = 255;
pub const MAX_PASTE_URI_COUNT: usize = 8;
pub const MAX_PASTE_FILE_COUNT: usize = 8;
pub const MAX_PASTE_FILE_SIZE: u64 = 256 * 1024 * 1024;
pub const MAX_SAFE_JSON_INTEGER: i64 = 9_007_199_254_740_991;
pub const CAPTURE_ENVELOPE_MAGIC: &[u8] = b"CCAP";
/// The outer framing version remains one so historical text/browser payloads
/// are byte-for-byte stable.  The JSON payload has a separately authenticated
/// version, which lets the attachment shape evolve without ever reinterpreting
/// old records.
pub const CAPTURE_ENVELOPE_VERSION: u8 = 1;
const ATTACHMENT_ENVELOPE_VERSION: u8 = 2;
/// Version three is reserved for a child capture that carries one immutable
/// parent-capture relation.  The outer frame remains stable, so v1/v2 bytes
/// keep their historical interpretation exactly.
const RELATED_CAPTURE_ENVELOPE_VERSION: u8 = 3;
/// Version four adds an observation shape which is shared by native producers
/// rather than pretending every text capture originated in a browser. The
/// outer frame remains stable, so older records retain their exact meaning.
const SOURCE_OBSERVATION_ENVELOPE_VERSION: u8 = 4;
/// Version five adds optional title, task destination and computer name fields.
/// It is used only when at least one is present, so older envelopes keep their
/// exact bytes and interpretation.
const CAPTURE_METADATA_ENVELOPE_VERSION: u8 = 5;
/// Version six adds the optional Markdown content format. It is used only
/// when that field is present, so older envelopes keep their exact bytes.
const CAPTURE_MARKDOWN_ENVELOPE_VERSION: u8 = 6;
pub const MAX_CAPTURE_TITLE_CHARS: usize = 255;
pub const MAX_CLIENT_NAME_CHARS: usize = 64;
pub const MAX_CAPTURE_ATTACHMENTS: usize = 20;
pub const MAX_ATTACHMENT_BYTES: u64 = 256 * 1024 * 1024;

/// This is deliberately persisted outside the ciphertext. Never infer it from
/// plaintext bytes: historical bare captures may begin with `CCAP`.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum PayloadFormat {
    LegacyBareText,
    EnvelopeV1,
}

impl PayloadFormat {
    pub const ENVELOPE_V1_DB_VALUE: &'static str = "envelope_v1";

    pub fn from_db(value: Option<String>) -> Result<Self> {
        match value.as_deref() {
            None => Ok(Self::LegacyBareText),
            Some(Self::ENVELOPE_V1_DB_VALUE) => Ok(Self::EnvelopeV1),
            Some(_) => Err(CaptureError::UnreadableCapture),
        }
    }

    pub fn as_db_value(self) -> Option<&'static str> {
        match self {
            Self::LegacyBareText => None,
            Self::EnvelopeV1 => Some(Self::ENVELOPE_V1_DB_VALUE),
        }
    }

    pub fn archive_tag(self) -> u8 {
        match self {
            Self::LegacyBareText => 0,
            Self::EnvelopeV1 => 1,
        }
    }

    pub fn from_archive_tag(value: u8) -> Result<Self> {
        match value {
            0 => Ok(Self::LegacyBareText),
            1 => Ok(Self::EnvelopeV1),
            _ => Err(CaptureError::InvalidRecoveryArchive),
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum DeliveryState {
    Pending,
    Sending,
    Sent,
    Failed,
    UnsupportedPending,
}

impl DeliveryState {
    pub fn as_str(self) -> &'static str {
        match self {
            Self::Pending => "pending",
            Self::Sending => "sending",
            Self::Sent => "sent",
            Self::Failed => "failed",
            // This is a UI/API projection of a durable failed row with an
            // explicit unsupported reason; legacy SQLite rows retain their
            // original constrained vocabulary for safe in-place migration.
            Self::UnsupportedPending => "unsupported_pending",
        }
    }
    pub fn parse(value: &str) -> Result<Self> {
        match value {
            "pending" => Ok(Self::Pending),
            "sending" => Ok(Self::Sending),
            "sent" => Ok(Self::Sent),
            "failed" => Ok(Self::Failed),
            "unsupported_pending" => Ok(Self::UnsupportedPending),
            _ => Err(CaptureError::UnreadableCapture),
        }
    }
}

#[derive(Clone, Copy, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum BrowserCaptureAction {
    SaveSelection,
    AppendToDraft,
}
#[derive(Clone, Copy, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum BrowserProducer {
    Chrome,
    Firefox,
}
#[derive(Clone, Copy, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum BrowserCaptureMethod {
    WebextensionContextMenu,
}

/// The requested effect belongs to the capture, rather than the observed
/// source. Keeping it separate lets the same source shape support future
/// reader, share, and desktop producers without a browser-shaped escape hatch.
#[derive(Clone, Copy, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum SourceCaptureAction {
    Save,
    AppendToDraft,
}

#[derive(Clone, Copy, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum SourceObservationMethod {
    DesktopClipboard,
    DesktopAccessibilitySelection,
    DesktopPrimarySelection,
    DesktopEditorPaste,
}

#[derive(Clone, Copy, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum SourceProducerKind {
    Desktop,
}

#[derive(Clone, Copy, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum SourceObservationAvailability {
    Available,
}

#[derive(Clone, Copy, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum SourceObservationConfidence {
    Exact,
    Low,
}

/// A narrow, producer-neutral source fact encrypted beside the captured text.
/// Optional fields remain absent until a dedicated producer can attest them;
/// this client never infers foreground app, window, file, or browser context.
#[derive(Clone, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct SourceObservation {
    pub method: SourceObservationMethod,
    pub observed_at_ms: i64,
    pub availability: SourceObservationAvailability,
    pub confidence: SourceObservationConfidence,
    pub producer: SourceProducer,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub url: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub frame_url: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub title: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub application: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub window: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub file_locator: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub quote: Option<SourceObservationQuote>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub paste_context: Option<PasteContext>,
}

/// Unverified format evidence from the webview's synchronous editor paste
/// event. This is intentionally a tiny allowlist, not a generic clipboard
/// serialization and not application/window/file-path provenance.
#[derive(Clone, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct PasteHint {
    pub pasted_fragment: String,
    /// This binds the transient hint to the complete draft passed to the
    /// native command. It is never persisted beside the encrypted capture.
    pub post_paste_draft: String,
    pub paste_context: PasteContext,
}

#[derive(Clone, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct PasteContext {
    pub offered_formats: Vec<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub clipboard_reported_uris: Option<Vec<String>>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub html_content_links: Option<Vec<String>>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub files: Option<Vec<PasteFileMetadata>>,
}

#[derive(Clone, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct PasteFileMetadata {
    pub name: String,
    pub media_type: String,
    pub size: u64,
    pub last_modified: i64,
}

impl Zeroize for PasteFileMetadata {
    fn zeroize(&mut self) {
        self.name.zeroize();
        self.media_type.zeroize();
        self.size.zeroize();
        self.last_modified.zeroize();
    }
}

impl Zeroize for PasteContext {
    fn zeroize(&mut self) {
        self.offered_formats.zeroize();
        self.clipboard_reported_uris.zeroize();
        self.html_content_links.zeroize();
        self.files.zeroize();
    }
}

impl Zeroize for PasteHint {
    fn zeroize(&mut self) {
        self.pasted_fragment.zeroize();
        self.post_paste_draft.zeroize();
        self.paste_context.zeroize();
    }
}

#[derive(Clone, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct SourceObservationQuote {
    pub exact: String,
}

#[derive(Clone, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct SourceProducer {
    pub kind: SourceProducerKind,
    pub identity: String,
    pub version: String,
}

#[derive(Clone, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct SourceObservationCapture {
    pub action: SourceCaptureAction,
    pub source: SourceObservation,
}

#[derive(Clone, Debug, Default)]
pub struct DesktopSelectionContext {
    pub application: Option<String>,
    pub window: Option<String>,
    pub document_title: Option<String>,
    pub document_uri: Option<String>,
}

impl SourceObservationCapture {
    /// Whether the observation names any application, window, document title
    /// or address. A quote alone is selected text, not source identity.
    pub fn has_known_source(&self) -> bool {
        let source = &self.source;
        source.application.is_some()
            || source.window.is_some()
            || source.title.is_some()
            || source.url.is_some()
            || source.frame_url.is_some()
            || source.file_locator.is_some()
    }

    /// Only an explicitly exposed Document attribute is eligible here. A
    /// window name is retained separately and never promoted into a filename.
    pub fn with_document_context(mut self, title: Option<String>, uri: Option<String>) -> Self {
        self.source.title = title;
        if let Some(uri) = uri {
            if uri.starts_with("file:") {
                self.source.file_locator = Some(uri);
            } else {
                self.source.url = Some(uri);
            }
        }
        self
    }
    pub fn desktop_clipboard(action: SourceCaptureAction, observed_at_ms: i64) -> Self {
        Self {
            action,
            source: SourceObservation {
                method: SourceObservationMethod::DesktopClipboard,
                observed_at_ms,
                availability: SourceObservationAvailability::Available,
                confidence: SourceObservationConfidence::Exact,
                producer: SourceProducer {
                    kind: SourceProducerKind::Desktop,
                    identity: "pandatask-capture".to_owned(),
                    version: env!("CARGO_PKG_VERSION").to_owned(),
                },
                url: None,
                frame_url: None,
                title: None,
                application: None,
                window: None,
                file_locator: None,
                quote: None,
                paste_context: None,
            },
        }
    }

    /// An exact selected-text observation from the explicit Linux AT-SPI
    /// shortcut. `application` is carried only when AT-SPI exposed a bounded
    /// name directly; URLs, file locators, routing paths, and inferred window
    /// titles stay absent.
    pub fn desktop_accessibility_selection(
        action: SourceCaptureAction,
        observed_at_ms: i64,
        application: Option<String>,
        window: Option<String>,
    ) -> Self {
        Self {
            action,
            source: SourceObservation {
                method: SourceObservationMethod::DesktopAccessibilitySelection,
                observed_at_ms,
                availability: SourceObservationAvailability::Available,
                confidence: SourceObservationConfidence::Exact,
                producer: SourceProducer {
                    kind: SourceProducerKind::Desktop,
                    identity: "pandatask-capture".to_owned(),
                    version: env!("CARGO_PKG_VERSION").to_owned(),
                },
                url: None,
                frame_url: None,
                title: None,
                application,
                window,
                file_locator: None,
                quote: None,
                paste_context: None,
            },
        }
    }

    /// PRIMARY text has unverified provenance; metadata describes only the foreground context.
    /// The caller must attach the original selected text as `source.quote`.
    pub fn desktop_primary_selection(
        action: SourceCaptureAction,
        observed_at_ms: i64,
        application: Option<String>,
        window: Option<String>,
    ) -> Self {
        let mut capture =
            Self::desktop_accessibility_selection(action, observed_at_ms, application, window);
        capture.source.method = SourceObservationMethod::DesktopPrimarySelection;
        capture.source.confidence = SourceObservationConfidence::Low;
        capture
    }

    pub fn desktop_editor_paste(
        pasted_fragment: String,
        paste_context: PasteContext,
        observed_at_ms: i64,
    ) -> Self {
        Self {
            action: SourceCaptureAction::Save,
            source: SourceObservation {
                method: SourceObservationMethod::DesktopEditorPaste,
                observed_at_ms,
                availability: SourceObservationAvailability::Available,
                confidence: SourceObservationConfidence::Low,
                producer: SourceProducer {
                    kind: SourceProducerKind::Desktop,
                    identity: "pandatask-capture".to_owned(),
                    version: env!("CARGO_PKG_VERSION").to_owned(),
                },
                url: None,
                frame_url: None,
                title: None,
                application: None,
                window: None,
                file_locator: None,
                quote: Some(SourceObservationQuote {
                    exact: pasted_fragment,
                }),
                paste_context: Some(paste_context),
            },
        }
    }

    pub fn appends_to_draft(&self) -> bool {
        self.action == SourceCaptureAction::AppendToDraft
    }
}

#[derive(Clone, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct BrowserSelectionCapture {
    pub action: BrowserCaptureAction,
    pub selection_text: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub quote_prefix: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub quote_suffix: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub page_url: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub title: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub frame_url: Option<String>,
    pub producer: BrowserProducer,
    pub extension_id: String,
    pub method: BrowserCaptureMethod,
}

/// The text is the envelope's top-level `text`; this source struct ensures it
/// cannot be serialized a second time in browser-selection envelopes.
#[derive(Clone, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct BrowserSelectionSource {
    action: BrowserCaptureAction,
    #[serde(skip_serializing_if = "Option::is_none")]
    quote_prefix: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    quote_suffix: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    page_url: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    title: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    frame_url: Option<String>,
    producer: BrowserProducer,
    extension_id: String,
    method: BrowserCaptureMethod,
}

impl From<&BrowserSelectionCapture> for BrowserSelectionSource {
    fn from(value: &BrowserSelectionCapture) -> Self {
        Self {
            action: value.action,
            quote_prefix: value.quote_prefix.clone(),
            quote_suffix: value.quote_suffix.clone(),
            page_url: value.page_url.clone(),
            title: value.title.clone(),
            frame_url: value.frame_url.clone(),
            producer: value.producer,
            extension_id: value.extension_id.clone(),
            method: value.method,
        }
    }
}
impl BrowserSelectionSource {
    fn with_text(self, selection_text: String) -> BrowserSelectionCapture {
        BrowserSelectionCapture {
            action: self.action,
            selection_text,
            quote_prefix: self.quote_prefix,
            quote_suffix: self.quote_suffix,
            page_url: self.page_url,
            title: self.title,
            frame_url: self.frame_url,
            producer: self.producer,
            extension_id: self.extension_id,
            method: self.method,
        }
    }
}

#[derive(Clone, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct CaptureEnvelope {
    version: u8,
    kind: CaptureEnvelopeKind,
    text: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    title: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    destination: Option<CaptureDestinationKind>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    client_name: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    content_format: Option<CaptureContentFormat>,
    #[serde(skip_serializing_if = "Option::is_none")]
    browser_selection: Option<BrowserSelectionSource>,
    #[serde(skip_serializing_if = "Option::is_none")]
    source_observation: Option<SourceObservationCapture>,
    #[serde(skip_serializing_if = "Vec::is_empty", default)]
    attachments: Vec<AttachmentDescriptor>,
    /// This is intentionally encrypted inside the child payload. SQLite keeps
    /// only opaque IDs and delivery bookkeeping for the relation journal.
    #[serde(skip_serializing_if = "Option::is_none")]
    parent_relation: Option<CaptureRelationReference>,
}
#[derive(Clone, Copy, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum CaptureEnvelopeKind {
    Text,
    BrowserSelection,
    Voice,
    Screenshot,
    Mixed,
}

#[derive(Clone, Copy, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum CaptureRelationKind {
    Annotation,
}

impl CaptureRelationKind {
    pub const fn as_str(self) -> &'static str {
        match self {
            Self::Annotation => "annotation",
        }
    }
}

/// A relation is authored by the child capture.  The child ID itself is the
/// enclosing capture row, which prevents a caller from supplying an arbitrary
/// third identity in an encrypted envelope.
#[derive(Clone, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct CaptureRelationReference {
    pub relation_id: String,
    pub parent_capture_id: String,
    pub kind: CaptureRelationKind,
}

/// Reservation metadata is encrypted inside the capture envelope.  SQLite only
/// retains the opaque ID, exact byte count, digest, and delivery bookkeeping
/// needed to resume a transfer; filenames, role, media type, and optional
/// observation metadata never enter database pages or their WAL.
#[derive(Clone, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct AttachmentDescriptor {
    pub attachment_id: String,
    pub role: AttachmentRole,
    pub media_type: String,
    pub expected_size: u64,
    pub sha256: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub filename: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub dimensions: Option<AttachmentDimensions>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub duration_ms: Option<u64>,
}

#[derive(Clone, Copy, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum AttachmentRole {
    Audio,
    Screenshot,
    SourceFile,
    Thumbnail,
    Other,
}

#[derive(Clone, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct AttachmentDimensions {
    pub width: u32,
    pub height: u32,
}

#[derive(Clone, Debug, PartialEq, Eq, Serialize)]
pub struct DecodedAttachmentCapture {
    pub kind: CaptureEnvelopeKind,
    pub attachments: Vec<AttachmentDescriptor>,
}

#[derive(Clone, Copy, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum CaptureDestinationKind {
    Task,
}

impl CaptureDestinationKind {
    pub fn as_str(self) -> &'static str {
        match self {
            Self::Task => "task",
        }
    }
}

#[derive(Clone, Copy, Debug, Deserialize, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum CaptureContentFormat {
    Markdown,
}

impl CaptureContentFormat {
    pub fn as_str(self) -> &'static str {
        match self {
            Self::Markdown => "markdown",
        }
    }
}

#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct CaptureReceipt {
    pub capture_id: String,
    pub created_at_ms: i64,
    pub delivery_state: DeliveryState,
    pub idempotency_key: String,
}
#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct DecryptedCapture {
    #[serde(flatten)]
    pub receipt: CaptureReceipt,
    pub text: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub title: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub destination: Option<CaptureDestinationKind>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub client_name: Option<String>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub content_format: Option<CaptureContentFormat>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub browser_selection: Option<BrowserSelectionCapture>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub source_observation: Option<SourceObservationCapture>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub attachment_capture: Option<DecodedAttachmentCapture>,
}
#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct PendingAppendIntent {
    pub capture_id: String,
    pub text: String,
}
#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct DeleteReceipt {
    pub capture_id: String,
    pub deleted_at_ms: i64,
}

pub fn validate_capture_text(text: &str) -> Result<()> {
    if text.trim().is_empty() {
        return Err(CaptureError::EmptyCapture);
    }
    if text.len() > MAX_CAPTURE_BYTES {
        return Err(CaptureError::CaptureTooLarge);
    }
    Ok(())
}

fn valid_capture_label(value: &str, max_chars: usize) -> bool {
    !value.trim().is_empty()
        && value.chars().count() <= max_chars
        && !value
            .chars()
            .any(|character| character.is_control() || matches!(character, '\u{2028}' | '\u{2029}'))
}

pub fn validate_capture_title(title: &str) -> Result<()> {
    if !valid_capture_label(title, MAX_CAPTURE_TITLE_CHARS) {
        return Err(CaptureError::InvalidCaptureTitle);
    }
    Ok(())
}

pub fn validate_client_name(client_name: &str) -> Result<()> {
    if !valid_capture_label(client_name, MAX_CLIENT_NAME_CHARS) {
        return Err(CaptureError::InvalidClientName);
    }
    Ok(())
}

fn validate_capture_metadata(
    kind: CaptureEnvelopeKind,
    text: &str,
    annotation: bool,
    title: Option<&str>,
    destination: Option<CaptureDestinationKind>,
    client_name: Option<&str>,
    content_format: Option<CaptureContentFormat>,
) -> Result<()> {
    if annotation
        && (title.is_some()
            || destination.is_some()
            || client_name.is_some()
            || content_format.is_some())
    {
        return Err(CaptureError::UnreadableCapture);
    }
    if let Some(title) = title {
        validate_capture_title(title)?;
    }
    if let Some(client_name) = client_name {
        validate_client_name(client_name)?;
    }
    if content_format.is_some() && text.trim().is_empty() {
        return Err(CaptureError::UnreadableCapture);
    }
    if destination.is_some() {
        if matches!(
            kind,
            CaptureEnvelopeKind::Voice | CaptureEnvelopeKind::Mixed
        ) {
            return Err(CaptureError::UnreadableCapture);
        }
        if title.is_none() && text.trim().is_empty() {
            return Err(CaptureError::TaskNameRequired);
        }
    }
    Ok(())
}

pub fn validate_browser_selection_capture(capture: &BrowserSelectionCapture) -> Result<()> {
    validate_capture_text(&capture.selection_text)?;
    if capture.selection_text.contains('\0') {
        return Err(CaptureError::InvalidBrowserCapture);
    }
    validate_optional_text(capture.quote_prefix.as_deref(), MAX_BROWSER_CONTEXT_BYTES)?;
    validate_optional_text(capture.quote_suffix.as_deref(), MAX_BROWSER_CONTEXT_BYTES)?;
    validate_optional_url(capture.page_url.as_deref())?;
    validate_optional_url(capture.frame_url.as_deref())?;
    validate_optional_text(capture.title.as_deref(), MAX_BROWSER_TITLE_BYTES)?;
    validate_required_text(&capture.extension_id, MAX_BROWSER_EXTENSION_ID_BYTES)?;
    if !capture
        .extension_id
        .bytes()
        .all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'.' | b'_' | b'-' | b'@'))
    {
        return Err(CaptureError::InvalidBrowserCapture);
    }
    Ok(())
}

pub fn validate_source_observation_capture(
    capture: &SourceObservationCapture,
    text: &str,
) -> Result<()> {
    validate_capture_text(text)?;
    let source = &capture.source;
    if source.observed_at_ms < 0
        || source.availability != SourceObservationAvailability::Available
        || source.producer.kind != SourceProducerKind::Desktop
        || !matches!(
            source.producer.identity.as_str(),
            "compass-desktop" | "pandatask-capture"
        )
        || source.producer.version.is_empty()
        || source.producer.version.len() > MAX_BROWSER_TITLE_BYTES
        || source.frame_url.is_some()
    {
        return Err(CaptureError::InvalidSourceObservation);
    }
    validate_required_text(&source.producer.version, MAX_BROWSER_TITLE_BYTES)
        .map_err(|_| CaptureError::InvalidSourceObservation)?;
    let has_document =
        source.url.is_some() || source.title.is_some() || source.file_locator.is_some();
    if has_document
        && (source.producer.identity != "pandatask-capture"
            || !matches!(
                source.method,
                SourceObservationMethod::DesktopAccessibilitySelection
                    | SourceObservationMethod::DesktopPrimarySelection
            ))
    {
        return Err(CaptureError::InvalidSourceObservation);
    }
    validate_optional_text(source.title.as_deref(), 1024)
        .map_err(|_| CaptureError::InvalidSourceObservation)?;
    if let Some(uri) = source.url.as_ref().or(source.file_locator.as_ref()) {
        let url = url::Url::parse(uri).map_err(|_| CaptureError::InvalidSourceObservation)?;
        if uri.len() > 2048
            || !url.username().is_empty()
            || url.password().is_some()
            || !matches!(url.scheme(), "http" | "https" | "file")
            || (source.file_locator.is_some() && url.scheme() != "file")
            || (source.url.is_some() && url.scheme() == "file")
            || (source.url.is_some() && source.file_locator.is_some())
            || uri.chars().any(char::is_control)
        {
            return Err(CaptureError::InvalidSourceObservation);
        }
    }
    match source.method {
        SourceObservationMethod::DesktopClipboard
            if source.confidence == SourceObservationConfidence::Exact
                && source.application.is_none()
                && source.window.is_none()
                && source.quote.is_none()
                && source.paste_context.is_none() =>
        {
            Ok(())
        }
        SourceObservationMethod::DesktopAccessibilitySelection
        | SourceObservationMethod::DesktopPrimarySelection => {
            let primary = source.method == SourceObservationMethod::DesktopPrimarySelection;
            if source.confidence
                != if primary {
                    SourceObservationConfidence::Low
                } else {
                    SourceObservationConfidence::Exact
                }
                || source.paste_context.is_some()
                || (primary && source.quote.is_none())
                || ((primary || source.quote.is_some())
                    && source.producer.identity != "pandatask-capture")
            {
                return Err(CaptureError::InvalidSourceObservation);
            }
            if let Some(quote) = &source.quote {
                if quote.exact.contains('\0') {
                    return Err(CaptureError::InvalidSourceObservation);
                }
                validate_capture_text(&quote.exact)
                    .map_err(|_| CaptureError::InvalidSourceObservation)?;
            }
            validate_optional_text(source.application.as_deref(), MAX_BROWSER_TITLE_BYTES)
                .map_err(|_| CaptureError::InvalidSourceObservation)?;
            validate_optional_text(source.window.as_deref(), MAX_BROWSER_TITLE_BYTES)
                .map_err(|_| CaptureError::InvalidSourceObservation)
        }
        SourceObservationMethod::DesktopEditorPaste => {
            if source.confidence != SourceObservationConfidence::Low
                || source.application.is_some()
                || source.window.is_some()
            {
                return Err(CaptureError::InvalidSourceObservation);
            }
            let quote = source
                .quote
                .as_ref()
                .ok_or(CaptureError::InvalidSourceObservation)?;
            validate_capture_text(&quote.exact)
                .map_err(|_| CaptureError::InvalidSourceObservation)?;
            let context = source
                .paste_context
                .as_ref()
                .ok_or(CaptureError::InvalidSourceObservation)?;
            validate_paste_context(context)
        }
        _ => Err(CaptureError::InvalidSourceObservation),
    }
}

pub fn validate_paste_hint(hint: &PasteHint, text: &str) -> Result<()> {
    validate_capture_text(text)?;
    if hint.post_paste_draft != text {
        return Err(CaptureError::InvalidSourceObservation);
    }
    validate_capture_text(&hint.pasted_fragment)?;
    if !text.contains(&hint.pasted_fragment) {
        return Err(CaptureError::InvalidSourceObservation);
    }
    validate_paste_context(&hint.paste_context)?;
    let serialized = serde_json::to_vec(&serde_json::json!({
        "pastedFragment": hint.pasted_fragment,
        "pasteContext": hint.paste_context,
    }))
    .map_err(|_| CaptureError::InvalidSourceObservation)?;
    if serialized.len() > MAX_PASTE_HINT_BYTES {
        return Err(CaptureError::InvalidSourceObservation);
    }
    Ok(())
}

pub fn validate_paste_context(context: &PasteContext) -> Result<()> {
    if context.offered_formats.is_empty()
        || context.offered_formats.len() > 4
        || context.offered_formats.iter().any(|format| {
            !matches!(
                format.as_str(),
                "text/plain" | "text/html" | "text/uri-list" | "Files"
            )
        })
        || {
            let mut seen = std::collections::HashSet::new();
            !context
                .offered_formats
                .iter()
                .all(|format| seen.insert(format))
        }
    {
        return Err(CaptureError::InvalidSourceObservation);
    }
    for values in [
        context.clipboard_reported_uris.as_ref(),
        context.html_content_links.as_ref(),
    ] {
        if values.is_some_and(|uris| {
            uris.len() > MAX_PASTE_URI_COUNT || uris.iter().any(|uri| !valid_paste_uri(uri))
        }) {
            return Err(CaptureError::InvalidSourceObservation);
        }
    }
    if context.files.as_ref().is_some_and(|files| {
        files.len() > MAX_PASTE_FILE_COUNT || files.iter().any(|file| !valid_paste_file(file))
    }) {
        return Err(CaptureError::InvalidSourceObservation);
    }
    Ok(())
}

fn valid_paste_uri(value: &str) -> bool {
    if value.is_empty() || value.len() > MAX_PASTE_URI_BYTES || value.chars().any(char::is_control)
    {
        return false;
    }
    Url::parse(value).is_ok_and(|url| {
        matches!(url.scheme(), "http" | "https")
            && url.host().is_some()
            && url.username().is_empty()
            && url.password().is_none()
    })
}

fn valid_paste_file(file: &PasteFileMetadata) -> bool {
    !file.name.is_empty()
        && file.name.len() <= MAX_PASTE_FILE_TEXT_BYTES
        && !file.name.contains(['/', '\\'])
        && !file.name.chars().any(char::is_control)
        && file.media_type.len() <= MAX_PASTE_FILE_TEXT_BYTES
        && !file.media_type.chars().any(char::is_control)
        && file.size <= MAX_PASTE_FILE_SIZE
        && (0..=MAX_SAFE_JSON_INTEGER).contains(&file.last_modified)
}
pub fn validate_receipt_limit(limit: u32) -> Result<()> {
    if !(1..=MAX_RECEIPT_LIMIT).contains(&limit) {
        return Err(CaptureError::InvalidReceiptLimit);
    }
    Ok(())
}

pub fn encode_text_capture(text: &str) -> Result<Vec<u8>> {
    validate_capture_text(text)?;
    encode_envelope(CaptureEnvelope {
        version: CAPTURE_ENVELOPE_VERSION,
        kind: CaptureEnvelopeKind::Text,
        text: text.to_owned(),
        title: None,
        destination: None,
        client_name: None,
        content_format: None,
        browser_selection: None,
        source_observation: None,
        attachments: Vec::new(),
        parent_relation: None,
    })
}

/// Importing an historical bare row must not turn a previously readable NUL
/// into an unrecoverable record. This is deliberately not used by new UI or
/// browser writes, both of which keep the stricter text validation above.
pub(crate) fn encode_legacy_recovery_text_capture(text: &str) -> Result<Vec<u8>> {
    validate_legacy_text(text)?;
    encode_envelope(CaptureEnvelope {
        version: CAPTURE_ENVELOPE_VERSION,
        kind: CaptureEnvelopeKind::Text,
        text: text.to_owned(),
        title: None,
        destination: None,
        client_name: None,
        content_format: None,
        browser_selection: None,
        source_observation: None,
        attachments: Vec::new(),
        parent_relation: None,
    })
}
pub fn encode_browser_selection_capture(capture: &BrowserSelectionCapture) -> Result<Vec<u8>> {
    validate_browser_selection_capture(capture)?;
    encode_envelope(CaptureEnvelope {
        version: CAPTURE_ENVELOPE_VERSION,
        kind: CaptureEnvelopeKind::BrowserSelection,
        text: capture.selection_text.clone(),
        title: None,
        destination: None,
        client_name: None,
        content_format: None,
        browser_selection: Some(capture.into()),
        source_observation: None,
        attachments: Vec::new(),
        parent_relation: None,
    })
}

pub fn encode_source_observation_capture(
    text: &str,
    source_observation: SourceObservationCapture,
) -> Result<Vec<u8>> {
    validate_source_observation_capture(&source_observation, text)?;
    encode_envelope(CaptureEnvelope {
        version: SOURCE_OBSERVATION_ENVELOPE_VERSION,
        kind: CaptureEnvelopeKind::Text,
        text: text.to_owned(),
        title: None,
        destination: None,
        client_name: None,
        content_format: None,
        browser_selection: None,
        source_observation: Some(source_observation),
        attachments: Vec::new(),
        parent_relation: None,
    })
}

pub fn encode_desktop_editor_paste_capture(
    text: &str,
    hint: &PasteHint,
    observed_at_ms: i64,
) -> Result<Vec<u8>> {
    validate_paste_hint(hint, text)?;
    encode_source_observation_capture(
        text,
        SourceObservationCapture::desktop_editor_paste(
            hint.pasted_fragment.clone(),
            hint.paste_context.clone(),
            observed_at_ms,
        ),
    )
}

/// Create a v2 JSON envelope while retaining the v1 outer `CCAP\x01` framing.
/// This API is intentionally Rust-internal: OS capture implementations pass a
/// trusted stream to the spool, not a pathname or webview-controlled file URL.
pub fn encode_attachment_capture(
    kind: CaptureEnvelopeKind,
    text: Option<&str>,
    attachments: Vec<AttachmentDescriptor>,
) -> Result<Vec<u8>> {
    encode_capture_with_attachments(kind, text, attachments, None)
}

/// Ordinary composing drafts alone combine a screenshot with unchanged,
/// validated desktop accessibility selection evidence.
pub fn encode_draft_screenshot_capture(
    text: Option<&str>,
    descriptor: AttachmentDescriptor,
    source: Option<SourceObservationCapture>,
) -> Result<Vec<u8>> {
    validate_attachment_descriptor(&descriptor)?;
    if descriptor.role != AttachmentRole::Screenshot {
        return Err(CaptureError::UnreadableCapture);
    }
    let text = text.unwrap_or_default();
    if !text.is_empty() {
        validate_capture_text(text)?;
    }
    if let Some(source) = &source {
        validate_source_observation_capture(source, text)?;
        if source.action != SourceCaptureAction::Save
            || !matches!(
                source.source.method,
                SourceObservationMethod::DesktopAccessibilitySelection
                    | SourceObservationMethod::DesktopPrimarySelection
            )
        {
            return Err(CaptureError::InvalidSourceObservation);
        }
    }
    encode_envelope(CaptureEnvelope {
        version: if source.is_some() {
            SOURCE_OBSERVATION_ENVELOPE_VERSION
        } else {
            ATTACHMENT_ENVELOPE_VERSION
        },
        kind: CaptureEnvelopeKind::Screenshot,
        text: text.to_owned(),
        title: None,
        destination: None,
        client_name: None,
        content_format: None,
        browser_selection: None,
        source_observation: source,
        attachments: vec![descriptor],
        parent_relation: None,
    })
}

pub(crate) fn encode_text_annotation_capture(
    text: &str,
    relation: CaptureRelationReference,
) -> Result<Vec<u8>> {
    validate_capture_relation_reference(&relation, None)?;
    validate_capture_text(text)?;
    encode_envelope(CaptureEnvelope {
        version: RELATED_CAPTURE_ENVELOPE_VERSION,
        kind: CaptureEnvelopeKind::Text,
        text: text.to_owned(),
        title: None,
        destination: None,
        client_name: None,
        content_format: None,
        browser_selection: None,
        source_observation: None,
        attachments: Vec::new(),
        parent_relation: Some(relation),
    })
}

pub(crate) fn encode_related_attachment_capture(
    kind: CaptureEnvelopeKind,
    text: Option<&str>,
    attachments: Vec<AttachmentDescriptor>,
    relation: CaptureRelationReference,
) -> Result<Vec<u8>> {
    validate_capture_relation_reference(&relation, None)?;
    encode_capture_with_attachments(kind, text, attachments, Some(relation))
}

fn encode_capture_with_attachments(
    kind: CaptureEnvelopeKind,
    text: Option<&str>,
    attachments: Vec<AttachmentDescriptor>,
    parent_relation: Option<CaptureRelationReference>,
) -> Result<Vec<u8>> {
    if !matches!(
        kind,
        CaptureEnvelopeKind::Voice | CaptureEnvelopeKind::Screenshot | CaptureEnvelopeKind::Mixed
    ) || attachments.is_empty()
        || attachments.len() > MAX_CAPTURE_ATTACHMENTS
    {
        return Err(CaptureError::UnreadableCapture);
    }
    let text = text.unwrap_or_default();
    if !text.is_empty() {
        validate_capture_text(text)?;
    }
    let mut identifiers = std::collections::HashSet::with_capacity(attachments.len());
    for attachment in &attachments {
        validate_attachment_descriptor(attachment)?;
        if !identifiers.insert(&attachment.attachment_id) {
            return Err(CaptureError::UnreadableCapture);
        }
    }
    match kind {
        CaptureEnvelopeKind::Voice
            if attachments
                .iter()
                .all(|attachment| attachment.role != AttachmentRole::Audio) =>
        {
            return Err(CaptureError::UnreadableCapture);
        }
        CaptureEnvelopeKind::Screenshot
            if attachments
                .iter()
                .all(|attachment| attachment.role != AttachmentRole::Screenshot) =>
        {
            return Err(CaptureError::UnreadableCapture);
        }
        _ => {}
    }
    encode_envelope(CaptureEnvelope {
        version: if parent_relation.is_some() {
            RELATED_CAPTURE_ENVELOPE_VERSION
        } else {
            ATTACHMENT_ENVELOPE_VERSION
        },
        kind,
        text: text.to_owned(),
        title: None,
        destination: None,
        client_name: None,
        content_format: None,
        browser_selection: None,
        source_observation: None,
        attachments,
        parent_relation,
    })
}

pub fn decode_capture_payload(
    format: PayloadFormat,
    payload: &[u8],
) -> Result<(String, Option<BrowserSelectionCapture>)> {
    if format == PayloadFormat::LegacyBareText {
        // Historical rows were bare UTF-8 and could contain NUL or text that
        // happens to resemble an envelope. Preserve both exactly.
        return std::str::from_utf8(payload)
            .map(|text| (text.to_owned(), None))
            .map_err(|_| CaptureError::UnreadableCapture);
    }
    let Some((&version, json)) = payload
        .strip_prefix(CAPTURE_ENVELOPE_MAGIC)
        .and_then(|tail| tail.split_first())
    else {
        return Err(CaptureError::UnreadableCapture);
    };
    if version != CAPTURE_ENVELOPE_VERSION {
        return Err(CaptureError::UnreadableCapture);
    }
    let envelope: CaptureEnvelope =
        serde_json::from_slice(json).map_err(|_| CaptureError::UnreadableCapture)?;
    let decoded = decode_envelope(envelope)?;
    Ok((decoded.text, decoded.browser_selection))
}

pub(crate) fn decode_capture_payload_details(
    format: PayloadFormat,
    payload: &[u8],
) -> Result<DecodedCapturePayload> {
    if format == PayloadFormat::LegacyBareText {
        let text = std::str::from_utf8(payload)
            .map(str::to_owned)
            .map_err(|_| CaptureError::UnreadableCapture)?;
        return Ok(DecodedCapturePayload {
            text,
            title: None,
            destination: None,
            client_name: None,
            content_format: None,
            envelope_version: 0,
            browser_selection: None,
            source_observation: None,
            attachment_capture: None,
            parent_relation: None,
        });
    }
    let Some((&version, json)) = payload
        .strip_prefix(CAPTURE_ENVELOPE_MAGIC)
        .and_then(|tail| tail.split_first())
    else {
        return Err(CaptureError::UnreadableCapture);
    };
    if version != CAPTURE_ENVELOPE_VERSION {
        return Err(CaptureError::UnreadableCapture);
    }
    let envelope: CaptureEnvelope =
        serde_json::from_slice(json).map_err(|_| CaptureError::UnreadableCapture)?;
    decode_envelope(envelope)
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub(crate) struct DecodedCapturePayload {
    pub text: String,
    pub title: Option<String>,
    pub destination: Option<CaptureDestinationKind>,
    pub client_name: Option<String>,
    pub content_format: Option<CaptureContentFormat>,
    pub envelope_version: u8,
    pub browser_selection: Option<BrowserSelectionCapture>,
    pub source_observation: Option<SourceObservationCapture>,
    pub attachment_capture: Option<DecodedAttachmentCapture>,
    pub parent_relation: Option<CaptureRelationReference>,
}

fn decode_envelope(envelope: CaptureEnvelope) -> Result<DecodedCapturePayload> {
    if !(CAPTURE_ENVELOPE_VERSION..=CAPTURE_MARKDOWN_ENVELOPE_VERSION).contains(&envelope.version) {
        return Err(CaptureError::UnreadableCapture);
    }
    let has_metadata = envelope.title.is_some()
        || envelope.destination.is_some()
        || envelope.client_name.is_some();
    if envelope.version < CAPTURE_METADATA_ENVELOPE_VERSION && has_metadata {
        return Err(CaptureError::UnreadableCapture);
    }
    if envelope.version < CAPTURE_MARKDOWN_ENVELOPE_VERSION && envelope.content_format.is_some() {
        return Err(CaptureError::UnreadableCapture);
    }
    if envelope.version == CAPTURE_METADATA_ENVELOPE_VERSION && !has_metadata {
        return Err(CaptureError::UnreadableCapture);
    }
    if envelope.version == CAPTURE_MARKDOWN_ENVELOPE_VERSION && envelope.content_format.is_none() {
        return Err(CaptureError::UnreadableCapture);
    }
    let annotation = envelope.parent_relation.is_some();
    validate_capture_metadata(
        envelope.kind,
        &envelope.text,
        annotation,
        envelope.title.as_deref(),
        envelope.destination,
        envelope.client_name.as_deref(),
        envelope.content_format,
    )?;
    let version = envelope.version;
    let metadata = (
        envelope.title.clone(),
        envelope.destination,
        envelope.client_name.clone(),
        envelope.content_format,
    );
    let decoded = match (
        version,
        envelope.kind,
        envelope.browser_selection,
        envelope.source_observation,
        envelope.parent_relation,
    ) {
        (1 | 5 | 6, CaptureEnvelopeKind::Text, None, None, None)
            if envelope.attachments.is_empty() =>
        {
            validate_legacy_text(&envelope.text)?;
            Ok(DecodedCapturePayload {
                text: envelope.text,
                title: metadata.0,
                destination: metadata.1,
                client_name: metadata.2,
                content_format: metadata.3,
                envelope_version: version,
                browser_selection: None,
                source_observation: None,
                attachment_capture: None,
                parent_relation: None,
            })
        }
        (1 | 5 | 6, CaptureEnvelopeKind::BrowserSelection, Some(source), None, None)
            if envelope.attachments.is_empty() =>
        {
            let selection = source.with_text(envelope.text.clone());
            validate_browser_selection_capture(&selection)?;
            Ok(DecodedCapturePayload {
                text: envelope.text,
                title: metadata.0,
                destination: metadata.1,
                client_name: metadata.2,
                content_format: metadata.3,
                envelope_version: version,
                browser_selection: Some(selection),
                source_observation: None,
                attachment_capture: None,
                parent_relation: None,
            })
        }
        (
            ATTACHMENT_ENVELOPE_VERSION
            | CAPTURE_METADATA_ENVELOPE_VERSION
            | CAPTURE_MARKDOWN_ENVELOPE_VERSION,
            kind @ (CaptureEnvelopeKind::Voice
            | CaptureEnvelopeKind::Screenshot
            | CaptureEnvelopeKind::Mixed),
            None,
            None,
            None,
        ) => {
            // Reuse the encoder's strict descriptor and kind validation.  The
            // bytes are discarded; only the validated logical shape proceeds.
            let _ = encode_attachment_capture(
                kind,
                Some(&envelope.text),
                envelope.attachments.clone(),
            )?;
            Ok(DecodedCapturePayload {
                text: envelope.text,
                title: metadata.0,
                destination: metadata.1,
                client_name: metadata.2,
                content_format: metadata.3,
                envelope_version: version,
                browser_selection: None,
                source_observation: None,
                attachment_capture: Some(DecodedAttachmentCapture {
                    kind,
                    attachments: envelope.attachments,
                }),
                parent_relation: None,
            })
        }
        (
            RELATED_CAPTURE_ENVELOPE_VERSION,
            CaptureEnvelopeKind::Text,
            None,
            None,
            Some(relation),
        ) if envelope.attachments.is_empty() => {
            validate_capture_relation_reference(&relation, None)?;
            validate_capture_text(&envelope.text)?;
            Ok(DecodedCapturePayload {
                text: envelope.text,
                title: metadata.0,
                destination: metadata.1,
                client_name: metadata.2,
                content_format: metadata.3,
                envelope_version: version,
                browser_selection: None,
                source_observation: None,
                attachment_capture: None,
                parent_relation: Some(relation),
            })
        }
        (
            RELATED_CAPTURE_ENVELOPE_VERSION,
            kind @ (CaptureEnvelopeKind::Voice
            | CaptureEnvelopeKind::Screenshot
            | CaptureEnvelopeKind::Mixed),
            None,
            None,
            Some(relation),
        ) => {
            validate_capture_relation_reference(&relation, None)?;
            let _ = encode_related_attachment_capture(
                kind,
                Some(&envelope.text),
                envelope.attachments.clone(),
                relation.clone(),
            )?;
            Ok(DecodedCapturePayload {
                text: envelope.text,
                title: metadata.0,
                destination: metadata.1,
                client_name: metadata.2,
                content_format: metadata.3,
                envelope_version: version,
                browser_selection: None,
                source_observation: None,
                attachment_capture: Some(DecodedAttachmentCapture {
                    kind,
                    attachments: envelope.attachments,
                }),
                parent_relation: Some(relation),
            })
        }
        (
            SOURCE_OBSERVATION_ENVELOPE_VERSION
            | CAPTURE_METADATA_ENVELOPE_VERSION
            | CAPTURE_MARKDOWN_ENVELOPE_VERSION,
            CaptureEnvelopeKind::Screenshot,
            None,
            Some(source),
            None,
        ) if envelope.attachments.len() == 1 => {
            let _ = encode_draft_screenshot_capture(
                Some(&envelope.text),
                envelope.attachments[0].clone(),
                Some(source.clone()),
            )?;
            Ok(DecodedCapturePayload {
                text: envelope.text,
                title: metadata.0,
                destination: metadata.1,
                client_name: metadata.2,
                content_format: metadata.3,
                envelope_version: version,
                browser_selection: None,
                source_observation: Some(source),
                attachment_capture: Some(DecodedAttachmentCapture {
                    kind: CaptureEnvelopeKind::Screenshot,
                    attachments: envelope.attachments,
                }),
                parent_relation: None,
            })
        }
        (
            SOURCE_OBSERVATION_ENVELOPE_VERSION
            | CAPTURE_METADATA_ENVELOPE_VERSION
            | CAPTURE_MARKDOWN_ENVELOPE_VERSION,
            CaptureEnvelopeKind::Text,
            None,
            Some(source_observation),
            None,
        ) if envelope.attachments.is_empty() => {
            validate_source_observation_capture(&source_observation, &envelope.text)?;
            Ok(DecodedCapturePayload {
                text: envelope.text,
                title: metadata.0,
                destination: metadata.1,
                client_name: metadata.2,
                content_format: metadata.3,
                envelope_version: version,
                browser_selection: None,
                source_observation: Some(source_observation),
                attachment_capture: None,
                parent_relation: None,
            })
        }
        _ => Err(CaptureError::UnreadableCapture),
    }?;
    Ok(decoded)
}

pub(crate) fn capture_envelopes_match_ignoring_metadata(left: &[u8], right: &[u8]) -> Result<bool> {
    fn parse(payload: &[u8]) -> Result<CaptureEnvelope> {
        let Some((&frame_version, json)) = payload
            .strip_prefix(CAPTURE_ENVELOPE_MAGIC)
            .and_then(|tail| tail.split_first())
        else {
            return Err(CaptureError::UnreadableCapture);
        };
        if frame_version != CAPTURE_ENVELOPE_VERSION {
            return Err(CaptureError::UnreadableCapture);
        }
        let envelope: CaptureEnvelope =
            serde_json::from_slice(json).map_err(|_| CaptureError::UnreadableCapture)?;
        let _ = decode_envelope(envelope.clone())?;
        Ok(envelope)
    }
    let left = parse(left)?;
    let right = parse(right)?;
    Ok(left.kind == right.kind
        && left.text == right.text
        && left.browser_selection == right.browser_selection
        && left.source_observation == right.source_observation
        && left.attachments == right.attachments
        && left.parent_relation == right.parent_relation)
}

/// Adds optional metadata to an already validated encrypted envelope and returns
/// the matching version bytes. When there is nothing to add the original bytes
/// are returned unchanged. Existing fields are preserved unless overridden.
pub fn add_capture_metadata(
    payload: &[u8],
    title: Option<&str>,
    destination: Option<CaptureDestinationKind>,
    client_name: Option<&str>,
    content_format: Option<CaptureContentFormat>,
) -> Result<Vec<u8>> {
    let Some((&frame_version, json)) = payload
        .strip_prefix(CAPTURE_ENVELOPE_MAGIC)
        .and_then(|tail| tail.split_first())
    else {
        return Err(CaptureError::UnreadableCapture);
    };
    if frame_version != CAPTURE_ENVELOPE_VERSION {
        return Err(CaptureError::UnreadableCapture);
    }
    let mut envelope: CaptureEnvelope =
        serde_json::from_slice(json).map_err(|_| CaptureError::UnreadableCapture)?;
    let decoded = decode_envelope(envelope.clone())?;
    if title.is_none() && destination.is_none() && client_name.is_none() && content_format.is_none()
    {
        return Ok(payload.to_vec());
    }
    let title = title.map(str::to_owned).or(decoded.title);
    let destination = destination.or(decoded.destination);
    let client_name = client_name.map(str::to_owned).or(decoded.client_name);
    let content_format = content_format.or(decoded.content_format);
    validate_capture_metadata(
        envelope.kind,
        &envelope.text,
        envelope.parent_relation.is_some(),
        title.as_deref(),
        destination,
        client_name.as_deref(),
        content_format,
    )?;
    envelope.version = if content_format.is_some() {
        CAPTURE_MARKDOWN_ENVELOPE_VERSION
    } else {
        CAPTURE_METADATA_ENVELOPE_VERSION
    };
    envelope.title = title;
    envelope.destination = destination;
    envelope.client_name = client_name;
    envelope.content_format = content_format;
    encode_envelope(envelope)
}

pub(crate) fn validate_capture_relation_reference(
    relation: &CaptureRelationReference,
    child_capture_id: Option<&str>,
) -> Result<()> {
    let relation_id =
        Uuid::parse_str(&relation.relation_id).map_err(|_| CaptureError::InvalidCaptureId)?;
    let parent_id =
        Uuid::parse_str(&relation.parent_capture_id).map_err(|_| CaptureError::InvalidCaptureId)?;
    if relation_id.get_variant() != Variant::RFC4122
        || relation_id.get_version_num() != 7
        || relation_id.to_string() != relation.relation_id
        || parent_id.get_variant() != Variant::RFC4122
        || parent_id.get_version_num() != 7
        || parent_id.to_string() != relation.parent_capture_id
        || child_capture_id.is_some_and(|child| child == relation.parent_capture_id)
    {
        return Err(CaptureError::UnreadableCapture);
    }
    Ok(())
}

fn validate_legacy_text(text: &str) -> Result<()> {
    if text.len() > MAX_CAPTURE_BYTES {
        return Err(CaptureError::CaptureTooLarge);
    }
    Ok(())
}

fn encode_envelope(envelope: CaptureEnvelope) -> Result<Vec<u8>> {
    let json = serde_json::to_vec(&envelope).map_err(|_| CaptureError::StorageUnavailable)?;
    let mut encoded = Vec::with_capacity(CAPTURE_ENVELOPE_MAGIC.len() + 1 + json.len());
    encoded.extend_from_slice(CAPTURE_ENVELOPE_MAGIC);
    encoded.push(CAPTURE_ENVELOPE_VERSION);
    encoded.extend_from_slice(&json);
    if encoded.len() > MAX_CAPTURE_ENVELOPE_BYTES {
        return Err(CaptureError::CaptureTooLarge);
    }
    Ok(encoded)
}

pub fn validate_attachment_descriptor(attachment: &AttachmentDescriptor) -> Result<()> {
    let parsed =
        Uuid::parse_str(&attachment.attachment_id).map_err(|_| CaptureError::InvalidCaptureId)?;
    if parsed.get_variant() != Variant::RFC4122
        || parsed.get_version_num() != 7
        || parsed.to_string() != attachment.attachment_id
        || !(1..=MAX_ATTACHMENT_BYTES).contains(&attachment.expected_size)
        || !valid_media_type(&attachment.media_type)
        || attachment.sha256.len() != 64
        || !attachment
            .sha256
            .bytes()
            .all(|byte| byte.is_ascii_digit() || matches!(byte, b'a'..=b'f'))
        || attachment.filename.as_ref().is_some_and(|name| {
            name.is_empty()
                || name.len() > 255
                || name.contains(['/', '\\'])
                || name.chars().any(char::is_control)
        })
        || attachment.dimensions.as_ref().is_some_and(|value| {
            !(1..=100_000).contains(&value.width) || !(1..=100_000).contains(&value.height)
        })
        || attachment
            .duration_ms
            .is_some_and(|value| value > 86_400_000)
    {
        return Err(CaptureError::UnreadableCapture);
    }
    Ok(())
}

/// Stable, binary descriptor commitment used in the encrypted blob AAD.  This
/// deliberately avoids JSON map ordering and includes every semantically
/// relevant optional field.
pub fn attachment_descriptor_digest(descriptor: &AttachmentDescriptor) -> Result<[u8; 32]> {
    validate_attachment_descriptor(descriptor)?;
    let mut material = Vec::new();
    for value in [
        descriptor.attachment_id.as_bytes(),
        descriptor.role.as_str().as_bytes(),
        descriptor.media_type.as_bytes(),
        descriptor.sha256.as_bytes(),
        descriptor.filename.as_deref().unwrap_or("").as_bytes(),
    ] {
        let length = u32::try_from(value.len()).map_err(|_| CaptureError::StorageUnavailable)?;
        material.extend_from_slice(&length.to_be_bytes());
        material.extend_from_slice(value);
    }
    material.extend_from_slice(&descriptor.expected_size.to_be_bytes());
    match &descriptor.dimensions {
        Some(dimensions) => {
            material.push(1);
            material.extend_from_slice(&dimensions.width.to_be_bytes());
            material.extend_from_slice(&dimensions.height.to_be_bytes());
        }
        None => material.push(0),
    }
    match descriptor.duration_ms {
        Some(duration) => {
            material.push(1);
            material.extend_from_slice(&duration.to_be_bytes());
        }
        None => material.push(0),
    }
    Ok(Sha256::digest(material).into())
}

impl AttachmentRole {
    pub fn as_str(self) -> &'static str {
        match self {
            Self::Audio => "audio",
            Self::Screenshot => "screenshot",
            Self::SourceFile => "source_file",
            Self::Thumbnail => "thumbnail",
            Self::Other => "other",
        }
    }
}

fn valid_media_type(value: &str) -> bool {
    let mut pieces = value.split('/');
    let (Some(top), Some(subtype)) = (pieces.next(), pieces.next()) else {
        return false;
    };
    pieces.next().is_none()
        && (1..=127).contains(&top.len())
        && (1..=127).contains(&subtype.len())
        && top.as_bytes().first().is_some_and(u8::is_ascii_lowercase)
        && subtype
            .as_bytes()
            .first()
            .is_some_and(u8::is_ascii_lowercase)
        && top.bytes().all(valid_media_token_byte)
        && subtype.bytes().all(valid_media_token_byte)
}

fn valid_media_token_byte(byte: u8) -> bool {
    byte.is_ascii_lowercase()
        || byte.is_ascii_digit()
        || matches!(
            byte,
            b'!' | b'#' | b'$' | b'&' | b'^' | b'_' | b'.' | b'+' | b'-'
        )
}
fn validate_required_text(value: &str, max_bytes: usize) -> Result<()> {
    if value.is_empty() || value.len() > max_bytes || value.contains('\0') {
        return Err(CaptureError::InvalidBrowserCapture);
    }
    Ok(())
}
fn validate_optional_text(value: Option<&str>, max_bytes: usize) -> Result<()> {
    match value {
        Some(value) => validate_required_text(value, max_bytes),
        None => Ok(()),
    }
}
fn validate_optional_url(value: Option<&str>) -> Result<()> {
    let Some(value) = value else {
        return Ok(());
    };
    validate_required_text(value, MAX_BROWSER_URL_BYTES)?;
    let Some((scheme, _)) = value.split_once(':') else {
        return Err(CaptureError::InvalidBrowserCapture);
    };
    if scheme.is_empty()
        || !scheme
            .as_bytes()
            .first()
            .is_some_and(u8::is_ascii_alphabetic)
        || !scheme
            .bytes()
            .all(|byte| byte.is_ascii_alphanumeric() || matches!(byte, b'+' | b'-' | b'.'))
        || value.chars().any(char::is_control)
    {
        return Err(CaptureError::InvalidBrowserCapture);
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;
    fn browser_capture() -> BrowserSelectionCapture {
        BrowserSelectionCapture {
            action: BrowserCaptureAction::SaveSelection,
            selection_text: "private selection".to_owned(),
            quote_prefix: Some("prefix".to_owned()),
            quote_suffix: Some("suffix".to_owned()),
            page_url: Some("https://example.test/page".to_owned()),
            title: Some("Example".to_owned()),
            frame_url: None,
            producer: BrowserProducer::Chrome,
            extension_id: "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa".to_owned(),
            method: BrowserCaptureMethod::WebextensionContextMenu,
        }
    }

    #[test]
    fn producer_neutral_clipboard_observation_is_versioned_and_has_no_inferred_context() {
        let source = SourceObservationCapture::desktop_clipboard(
            SourceCaptureAction::AppendToDraft,
            1_786_000_000_123,
        );
        let encoded = encode_source_observation_capture("copied private text", source.clone())
            .expect("encode");
        let json = std::str::from_utf8(&encoded[CAPTURE_ENVELOPE_MAGIC.len() + 1..])
            .expect("envelope JSON");
        let value: serde_json::Value = serde_json::from_str(json).expect("source JSON");
        assert_eq!(value["version"], SOURCE_OBSERVATION_ENVELOPE_VERSION);
        assert_eq!(value["kind"], "text");
        assert_eq!(
            value["sourceObservation"]["source"]["method"],
            "desktop_clipboard"
        );
        for absent in [
            "url",
            "frameUrl",
            "title",
            "application",
            "window",
            "fileLocator",
        ] {
            assert!(value["sourceObservation"]["source"].get(absent).is_none());
        }
        let decoded = decode_capture_payload_details(PayloadFormat::EnvelopeV1, &encoded)
            .expect("decode v4 source envelope");
        assert_eq!(decoded.text, "copied private text");
        assert_eq!(decoded.source_observation, Some(source));
        assert!(decoded.browser_selection.is_none());

        // The established text/browser envelope still decodes without gaining
        // synthetic source observations.
        let old = encode_text_capture("legacy versioned text").expect("old envelope");
        assert!(
            decode_capture_payload_details(PayloadFormat::EnvelopeV1, &old)
                .expect("old decode")
                .source_observation
                .is_none()
        );
    }

    #[test]
    fn selection_quotes_preserve_original_independently_of_edited_body() {
        for primary in [false, true] {
            let mut source = if primary {
                SourceObservationCapture::desktop_primary_selection(
                    SourceCaptureAction::Save,
                    123,
                    Some("Synthetic Reader".into()),
                    Some("Foreground window".into()),
                )
            } else {
                SourceObservationCapture::desktop_accessibility_selection(
                    SourceCaptureAction::Save,
                    123,
                    Some("Synthetic Reader".into()),
                    None,
                )
            }
            .with_document_context(
                Some("Exposed title".into()),
                Some("file:///tmp/synthetic.txt".into()),
            );
            source.source.quote = Some(SourceObservationQuote {
                exact: "  Original passage.\n".into(),
            });
            let encoded =
                encode_source_observation_capture("An edited note with comments", source.clone())
                    .unwrap();
            let decoded =
                decode_capture_payload_details(PayloadFormat::EnvelopeV1, &encoded).unwrap();
            assert_eq!(decoded.text, "An edited note with comments");
            assert_eq!(decoded.source_observation, Some(source.clone()));
            let descriptor = AttachmentDescriptor {
                attachment_id: Uuid::now_v7().to_string(),
                role: AttachmentRole::Screenshot,
                media_type: "image/png".into(),
                expected_size: 10,
                sha256: "a".repeat(64),
                filename: Some("synthetic.png".into()),
                dimensions: Some(AttachmentDimensions {
                    width: 1,
                    height: 1,
                }),
                duration_ms: None,
            };
            if !primary {
                let mut legacy = source.clone();
                legacy.source.quote = None;
                let encoded = encode_draft_screenshot_capture(
                    Some("Legacy image note"),
                    descriptor.clone(),
                    Some(legacy.clone()),
                )
                .unwrap();
                assert_eq!(
                    decode_capture_payload_details(PayloadFormat::EnvelopeV1, &encoded)
                        .unwrap()
                        .source_observation,
                    Some(legacy)
                );
            }
            let encoded = encode_draft_screenshot_capture(
                Some("Edited image note"),
                descriptor,
                Some(source.clone()),
            )
            .unwrap();
            let decoded =
                decode_capture_payload_details(PayloadFormat::EnvelopeV1, &encoded).unwrap();
            assert_eq!(decoded.text, "Edited image note");
            assert_eq!(decoded.source_observation, Some(source.clone()));
            for invalid in [
                " ".to_owned(),
                "x".repeat(MAX_CAPTURE_BYTES + 1),
                "bad\0quote".to_owned(),
            ] {
                source.source.quote = Some(SourceObservationQuote { exact: invalid });
                assert!(validate_source_observation_capture(&source, "Edited note").is_err());
            }
        }
    }

    #[test]
    fn primary_requires_original_quote_low_confidence_and_current_producer() {
        let mut source = SourceObservationCapture::desktop_primary_selection(
            SourceCaptureAction::Save,
            1,
            None,
            None,
        );
        assert!(validate_source_observation_capture(&source, "Edited body").is_err());
        source.source.quote = Some(SourceObservationQuote {
            exact: "Original".into(),
        });
        assert!(validate_source_observation_capture(&source, "Edited body").is_ok());
        source.source.confidence = SourceObservationConfidence::Exact;
        assert!(validate_source_observation_capture(&source, "Edited body").is_err());
        source.source.confidence = SourceObservationConfidence::Low;
        source.source.producer.identity = "compass-desktop".into();
        assert!(validate_source_observation_capture(&source, "Edited body").is_err());
        source.source.producer.identity = "pandatask-capture".into();
        source.source.frame_url = Some("https://example.test/".into());
        assert!(validate_source_observation_capture(&source, "Edited body").is_err());
        let mut legacy = SourceObservationCapture::desktop_accessibility_selection(
            SourceCaptureAction::Save,
            1,
            None,
            None,
        );
        legacy.source.producer.identity = "compass-desktop".into();
        assert!(validate_source_observation_capture(&legacy, "Legacy body").is_ok());
        legacy.source.quote = Some(SourceObservationQuote {
            exact: "Original".into(),
        });
        assert!(validate_source_observation_capture(&legacy, "Edited body").is_err());
    }

    #[test]
    fn quoted_envelope_keeps_individual_limits_and_enforces_total_limit() {
        let mut source = SourceObservationCapture::desktop_accessibility_selection(
            SourceCaptureAction::Save,
            1,
            None,
            None,
        );
        source.source.quote = Some(SourceObservationQuote {
            exact: "a".repeat(MAX_CAPTURE_BYTES),
        });
        let encoded =
            encode_source_observation_capture(&"b".repeat(MAX_CAPTURE_BYTES), source.clone())
                .unwrap();
        assert!(encoded.len() > 96 * 1024 && encoded.len() <= MAX_CAPTURE_ENVELOPE_BYTES);
        source.source.quote = Some(SourceObservationQuote {
            exact: "\u{0001}".repeat(MAX_CAPTURE_BYTES),
        });
        assert_eq!(
            encode_source_observation_capture("body", source),
            Err(CaptureError::CaptureTooLarge)
        );
    }

    #[test]
    fn clipboard_observation_rejects_unattested_foreground_metadata() {
        let mut source = SourceObservationCapture::desktop_clipboard(SourceCaptureAction::Save, 1);
        source.source.application = Some("guessed app".to_owned());
        assert_eq!(
            encode_source_observation_capture("copied text", source),
            Err(CaptureError::InvalidSourceObservation)
        );
    }

    #[test]
    fn accessibility_selection_observation_keeps_only_exposed_app_context() {
        let source = SourceObservationCapture::desktop_accessibility_selection(
            SourceCaptureAction::Save,
            1_786_000_000_123,
            Some("Okular".to_owned()),
            None,
        );
        let encoded = encode_source_observation_capture("exact selected text", source.clone())
            .expect("encode exact selection");
        let value: serde_json::Value =
            serde_json::from_slice(&encoded[CAPTURE_ENVELOPE_MAGIC.len() + 1..])
                .expect("source JSON");
        assert_eq!(
            value["sourceObservation"]["source"]["method"],
            "desktop_accessibility_selection"
        );
        assert_eq!(
            value["sourceObservation"]["source"]["application"],
            "Okular"
        );
        for absent in ["url", "frameUrl", "title", "fileLocator", "window"] {
            assert!(value["sourceObservation"]["source"].get(absent).is_none());
        }
        let decoded = decode_capture_payload_details(PayloadFormat::EnvelopeV1, &encoded)
            .expect("decode v4 source envelope");
        assert_eq!(decoded.source_observation, Some(source));
    }

    #[test]
    fn accessibility_selection_accepts_filled_kwin_names_and_never_carries_a_reason() {
        let mut source = SourceObservationCapture::desktop_accessibility_selection(
            SourceCaptureAction::Save,
            1,
            Some("Synthetic Reader".to_owned()),
            Some("Synthetic window".to_owned()),
        );
        source.source.quote = Some(SourceObservationQuote {
            exact: "selected passage".to_owned(),
        });
        assert!(validate_source_observation_capture(&source, "edited note").is_ok());
        assert!(source.has_known_source());
        let encoded = encode_source_observation_capture("edited note", source.clone())
            .expect("encode filled accessibility names");
        let text = std::str::from_utf8(&encoded[CAPTURE_ENVELOPE_MAGIC.len() + 1..])
            .expect("envelope JSON");
        assert!(!text.contains("reason"));
        assert!(!text.contains("process_mismatch"));
        let decoded =
            decode_capture_payload_details(PayloadFormat::EnvelopeV1, &encoded).expect("decode");
        assert_eq!(decoded.source_observation, Some(source));

        let unknown = SourceObservationCapture::desktop_accessibility_selection(
            SourceCaptureAction::Save,
            1,
            None,
            None,
        );
        assert!(!unknown.has_known_source());
        assert!(validate_source_observation_capture(&unknown, "selected passage").is_ok());
        let encoded = encode_source_observation_capture("selected passage", unknown)
            .expect("encode unknown-source capture");
        let text = std::str::from_utf8(&encoded[CAPTURE_ENVELOPE_MAGIC.len() + 1..])
            .expect("envelope JSON");
        assert!(!text.contains("reason"));
        assert!(!text.contains("no_names"));
        assert!(!text.contains("process_mismatch"));
    }

    #[test]
    fn exact_document_metadata_is_preserved_without_attributing_pasted_text() {
        let source = SourceObservationCapture::desktop_accessibility_selection(
            SourceCaptureAction::Save,
            123,
            Some("Reader".into()),
            Some("Window".into()),
        )
        .with_document_context(
            Some("A real exposed title".into()),
            Some("file:///tmp/fixture.odt".into()),
        );
        assert!(validate_source_observation_capture(&source, "quoted text").is_ok());
        assert_eq!(
            source.source.file_locator.as_deref(),
            Some("file:///tmp/fixture.odt")
        );
        assert!(source.source.url.is_none());
        let mut paste = SourceObservationCapture::desktop_clipboard(SourceCaptureAction::Save, 123);
        paste.source.file_locator = Some("file:///tmp/fixture.odt".into());
        assert!(validate_source_observation_capture(&paste, "quoted text").is_err());
    }

    #[test]
    fn editor_paste_observation_is_low_confidence_and_keeps_only_bounded_format_hints() {
        let hint = PasteHint {
            pasted_fragment: "quoted pasted fact".to_owned(),
            post_paste_draft: "Before quoted pasted fact after".to_owned(),
            paste_context: PasteContext {
                offered_formats: vec![
                    "text/plain".to_owned(),
                    "text/html".to_owned(),
                    "text/uri-list".to_owned(),
                    "Files".to_owned(),
                ],
                clipboard_reported_uris: Some(vec!["https://reported.example.test/a".to_owned()]),
                html_content_links: Some(vec!["https://linked.example.test/b".to_owned()]),
                files: Some(vec![PasteFileMetadata {
                    name: "research.pdf".to_owned(),
                    media_type: "application/pdf".to_owned(),
                    size: 42,
                    last_modified: 1_786_000_000_123,
                }]),
            },
        };
        let encoded = encode_desktop_editor_paste_capture(
            "Before quoted pasted fact after",
            &hint,
            1_786_000_000_123,
        )
        .expect("encode editor paste");
        let value: serde_json::Value =
            serde_json::from_slice(&encoded[CAPTURE_ENVELOPE_MAGIC.len() + 1..])
                .expect("source JSON");
        let source = &value["sourceObservation"]["source"];
        assert_eq!(source["method"], "desktop_editor_paste");
        assert_eq!(source["confidence"], "low");
        assert_eq!(source["quote"]["exact"], "quoted pasted fact");
        assert_eq!(
            source["pasteContext"]["clipboardReportedUris"][0],
            "https://reported.example.test/a"
        );
        for absent in [
            "url",
            "frameUrl",
            "title",
            "application",
            "window",
            "fileLocator",
        ] {
            assert!(source.get(absent).is_none());
        }
        let decoded = decode_capture_payload_details(PayloadFormat::EnvelopeV1, &encoded)
            .expect("decode editor paste");
        assert_eq!(
            decoded
                .source_observation
                .expect("source")
                .source
                .paste_context,
            Some(hint.paste_context)
        );
    }

    #[test]
    fn editor_paste_hint_rejects_credentials_unknown_context_and_mismatched_draft() {
        let mut hint = PasteHint {
            pasted_fragment: "fragment".to_owned(),
            post_paste_draft: "draft".to_owned(),
            paste_context: PasteContext {
                offered_formats: vec!["text/plain".to_owned()],
                clipboard_reported_uris: Some(vec!["https://safe.example.test/".to_owned()]),
                html_content_links: None,
                files: None,
            },
        };
        assert_eq!(
            encode_desktop_editor_paste_capture("different", &hint, 1),
            Err(CaptureError::InvalidSourceObservation)
        );
        hint.post_paste_draft = "draft".to_owned();
        assert_eq!(
            encode_desktop_editor_paste_capture("draft", &hint, 1),
            Err(CaptureError::InvalidSourceObservation)
        );
        hint.pasted_fragment = "draft".to_owned();
        hint.post_paste_draft = "draft".to_owned();
        hint.paste_context.clipboard_reported_uris =
            Some(vec!["https://user:secret@example.test/".to_owned()]);
        assert_eq!(
            encode_desktop_editor_paste_capture("draft", &hint, 1),
            Err(CaptureError::InvalidSourceObservation)
        );
        hint.paste_context.clipboard_reported_uris = None;
        hint.paste_context
            .offered_formats
            .push("application/x-private".to_owned());
        assert_eq!(
            encode_desktop_editor_paste_capture("draft", &hint, 1),
            Err(CaptureError::InvalidSourceObservation)
        );
    }
    #[test]
    fn rejects_empty_and_oversized_capture_text() {
        assert_eq!(
            validate_capture_text(" \n\t "),
            Err(CaptureError::EmptyCapture)
        );
        assert_eq!(
            validate_capture_text(&"a".repeat(MAX_CAPTURE_BYTES + 1)),
            Err(CaptureError::CaptureTooLarge)
        );
        let typed_with_nul = "typed\0note";
        let encoded = encode_text_capture(typed_with_nul).expect("encode typed NUL");
        assert_eq!(
            decode_capture_payload(PayloadFormat::EnvelopeV1, &encoded).expect("decode typed NUL"),
            (typed_with_nul.to_owned(), None)
        );
    }
    #[test]
    fn browser_capture_allows_inert_browser_urls_but_bounds_ids_and_nuls() {
        let mut capture = browser_capture();
        capture.page_url = Some("file:///private.pdf".to_owned());
        capture.frame_url = Some("chrome://pdf-viewer/".to_owned());
        assert!(validate_browser_selection_capture(&capture).is_ok());
        capture.selection_text.push('\0');
        assert_eq!(
            validate_browser_selection_capture(&capture),
            Err(CaptureError::InvalidBrowserCapture)
        );
        capture.selection_text.pop();
        capture.extension_id.push('\0');
        assert_eq!(
            validate_browser_selection_capture(&capture),
            Err(CaptureError::InvalidBrowserCapture)
        );
    }
    #[test]
    fn envelopes_are_discriminated_and_legacy_ccap_rows_remain_readable() {
        let capture = browser_capture();
        let encoded = encode_browser_selection_capture(&capture).expect("encode");
        assert!(encoded.starts_with(CAPTURE_ENVELOPE_MAGIC));
        let (text, decoded_source) =
            decode_capture_payload(PayloadFormat::EnvelopeV1, &encoded).expect("decode");
        assert_eq!(text, capture.selection_text);
        assert_eq!(decoded_source, Some(capture));
        for legacy in [
            b"CCAP meeting notes".as_slice(),
            b"CCAP\x01{\"version\":1,\"kind\":\"text\",\"text\":\"not an envelope\"}".as_slice(),
            b"legacy\0text".as_slice(),
        ] {
            assert_eq!(
                decode_capture_payload(PayloadFormat::LegacyBareText, legacy)
                    .expect("legacy")
                    .1,
                None
            );
        }
    }
    #[test]
    fn max_browser_envelope_keeps_selection_once_and_fits_bounds() {
        let capture = BrowserSelectionCapture {
            action: BrowserCaptureAction::AppendToDraft,
            selection_text: "s".repeat(MAX_CAPTURE_BYTES),
            quote_prefix: Some("p".repeat(MAX_BROWSER_CONTEXT_BYTES)),
            quote_suffix: Some("q".repeat(MAX_BROWSER_CONTEXT_BYTES)),
            page_url: Some(format!("file:///{}", "u".repeat(MAX_BROWSER_URL_BYTES - 8))),
            frame_url: Some(format!(
                "chrome://{}",
                "f".repeat(MAX_BROWSER_URL_BYTES - 9)
            )),
            title: Some("t".repeat(MAX_BROWSER_TITLE_BYTES)),
            producer: BrowserProducer::Firefox,
            extension_id: "e".repeat(MAX_BROWSER_EXTENSION_ID_BYTES),
            method: BrowserCaptureMethod::WebextensionContextMenu,
        };
        let encoded = encode_browser_selection_capture(&capture).expect("max envelope");
        assert!(encoded.len() <= MAX_CAPTURE_ENVELOPE_BYTES);
        assert_eq!(
            encoded
                .windows(capture.selection_text.len())
                .filter(|window| *window == capture.selection_text.as_bytes())
                .count(),
            1
        );
        assert_eq!(
            decode_capture_payload(PayloadFormat::EnvelopeV1, &encoded)
                .expect("decode")
                .1,
            Some(capture)
        );
    }
    #[test]
    fn bounds_receipt_lists() {
        assert_eq!(
            validate_receipt_limit(0),
            Err(CaptureError::InvalidReceiptLimit)
        );
        assert_eq!(
            validate_receipt_limit(MAX_RECEIPT_LIMIT + 1),
            Err(CaptureError::InvalidReceiptLimit)
        );
        assert!(validate_receipt_limit(5).is_ok());
    }

    fn screenshot_descriptor() -> AttachmentDescriptor {
        AttachmentDescriptor {
            attachment_id: "0199a000-0000-7000-8000-000000000077".to_owned(),
            role: AttachmentRole::Screenshot,
            media_type: "image/png".to_owned(),
            expected_size: 12,
            sha256: "a".repeat(64),
            filename: Some("synthetic.png".to_owned()),
            dimensions: Some(AttachmentDimensions {
                width: 4,
                height: 3,
            }),
            duration_ms: None,
        }
    }

    fn audio_descriptor() -> AttachmentDescriptor {
        AttachmentDescriptor {
            attachment_id: "0199a000-0000-7000-8000-000000000078".to_owned(),
            role: AttachmentRole::Audio,
            media_type: "audio/wav".to_owned(),
            expected_size: 44,
            sha256: "b".repeat(64),
            filename: None,
            dimensions: None,
            duration_ms: Some(1000),
        }
    }

    #[test]
    fn envelope_five_round_trips_optional_metadata_and_old_versions_stay_exact() {
        let base = encode_text_capture("Synthetic body").expect("legacy envelope");
        let original: serde_json::Value =
            serde_json::from_slice(&base[CAPTURE_ENVELOPE_MAGIC.len() + 1..]).unwrap();
        assert_eq!(original["version"], CAPTURE_ENVELOPE_VERSION);
        assert_eq!(
            add_capture_metadata(&base, None, None, None, None).unwrap(),
            base
        );

        let titled = add_capture_metadata(&base, Some("Reading notes"), None, None, None).unwrap();
        let value: serde_json::Value =
            serde_json::from_slice(&titled[CAPTURE_ENVELOPE_MAGIC.len() + 1..]).unwrap();
        assert_eq!(value["version"], CAPTURE_METADATA_ENVELOPE_VERSION);
        assert_eq!(value["title"], "Reading notes");
        assert!(value.get("destination").is_none());
        assert!(value.get("clientName").is_none());
        let decoded = decode_capture_payload_details(PayloadFormat::EnvelopeV1, &titled).unwrap();
        assert_eq!(decoded.title.as_deref(), Some("Reading notes"));
        assert_eq!(decoded.destination, None);
        assert_eq!(decoded.client_name, None);
        assert_eq!(decoded.envelope_version, CAPTURE_METADATA_ENVELOPE_VERSION);

        let task = add_capture_metadata(
            &titled,
            None,
            Some(CaptureDestinationKind::Task),
            Some("Synthetic laptop"),
            None,
        )
        .unwrap();
        let decoded = decode_capture_payload_details(PayloadFormat::EnvelopeV1, &task).unwrap();
        assert_eq!(decoded.title.as_deref(), Some("Reading notes"));
        assert_eq!(decoded.destination, Some(CaptureDestinationKind::Task));
        assert_eq!(decoded.client_name.as_deref(), Some("Synthetic laptop"));
        assert_eq!(
            decode_capture_payload(PayloadFormat::EnvelopeV1, &task)
                .unwrap()
                .0,
            "Synthetic body"
        );

        let only_name =
            add_capture_metadata(&base, None, None, Some("Synthetic laptop"), None).unwrap();
        let value: serde_json::Value =
            serde_json::from_slice(&only_name[CAPTURE_ENVELOPE_MAGIC.len() + 1..]).unwrap();
        assert_eq!(value["clientName"], "Synthetic laptop");
        assert!(value.get("title").is_none());
        assert!(value.get("destination").is_none());

        // Each legacy encoder still produces its original low version.
        assert_eq!(original["version"], 1);
        let browser = browser_capture();
        let encoded = encode_browser_selection_capture(&browser).unwrap();
        let value: serde_json::Value =
            serde_json::from_slice(&encoded[CAPTURE_ENVELOPE_MAGIC.len() + 1..]).unwrap();
        assert_eq!(value["version"], 1);
        let screenshot = encode_draft_screenshot_capture(
            Some("Synthetic body"),
            screenshot_descriptor(),
            Some(SourceObservationCapture::desktop_accessibility_selection(
                SourceCaptureAction::Save,
                1,
                None,
                None,
            )),
        )
        .unwrap();
        let value: serde_json::Value =
            serde_json::from_slice(&screenshot[CAPTURE_ENVELOPE_MAGIC.len() + 1..]).unwrap();
        assert_eq!(value["version"], SOURCE_OBSERVATION_ENVELOPE_VERSION);
        for field in ["title", "destination", "clientName"] {
            assert!(value.get(field).is_none());
        }
    }

    #[test]
    fn envelope_five_validates_labels_kinds_and_annotation_exclusion() {
        let base = encode_text_capture("Synthetic body").unwrap();
        for invalid in [
            "".to_owned(),
            " \n\t ".to_owned(),
            "line\nbreak".to_owned(),
            "with\u{0001}control".to_owned(),
            "separator\u{2028}line".to_owned(),
            "x".repeat(MAX_CAPTURE_TITLE_CHARS + 1),
        ] {
            assert_eq!(
                add_capture_metadata(&base, Some(invalid.as_str()), None, None, None),
                Err(CaptureError::InvalidCaptureTitle)
            );
        }
        for invalid in [
            "".to_owned(),
            " ".to_owned(),
            "line\rbreak".to_owned(),
            "name\0hidden".to_owned(),
            "n".repeat(MAX_CLIENT_NAME_CHARS + 1),
        ] {
            assert_eq!(
                add_capture_metadata(&base, None, None, Some(invalid.as_str()), None),
                Err(CaptureError::InvalidClientName)
            );
        }
        let longest_title = "é".repeat(MAX_CAPTURE_TITLE_CHARS);
        assert!(longest_title.len() > MAX_CAPTURE_TITLE_CHARS);
        assert!(
            add_capture_metadata(&base, Some(longest_title.as_str()), None, None, None).is_ok(),
            "limits count characters, not UTF-8 bytes"
        );
        assert!(
            add_capture_metadata(
                &base,
                None,
                None,
                Some("é".repeat(MAX_CLIENT_NAME_CHARS).as_str()),
                None
            )
            .is_ok()
        );

        let relation = CaptureRelationReference {
            relation_id: "0199a000-0000-7000-8000-000000000081".to_owned(),
            parent_capture_id: "0199a000-0000-7000-8000-000000000082".to_owned(),
            kind: CaptureRelationKind::Annotation,
        };
        let annotation = encode_text_annotation_capture("Synthetic annotation", relation).unwrap();
        for (title, destination, client_name) in [
            (Some("Title"), None, None),
            (None, Some(CaptureDestinationKind::Task), None),
            (None, None, Some("Synthetic laptop")),
        ] {
            assert_eq!(
                add_capture_metadata(&annotation, title, destination, client_name, None),
                Err(CaptureError::UnreadableCapture)
            );
        }
        assert_eq!(
            add_capture_metadata(&annotation, None, None, None, None).unwrap(),
            annotation
        );
        let browser = encode_browser_selection_capture(&browser_capture()).unwrap();
        let source = encode_source_observation_capture(
            "Source body",
            SourceObservationCapture::desktop_clipboard(SourceCaptureAction::Save, 1),
        )
        .unwrap();
        let attachment = encode_attachment_capture(
            CaptureEnvelopeKind::Voice,
            Some("Audio body"),
            vec![audio_descriptor()],
        )
        .unwrap();
        let version_five =
            add_capture_metadata(&base, Some("Reading notes"), None, None, None).unwrap();
        for encoded in [
            &base,
            &browser,
            &attachment,
            &annotation,
            &source,
            &version_five,
        ] {
            let value: serde_json::Value =
                serde_json::from_slice(&encoded[CAPTURE_ENVELOPE_MAGIC.len() + 1..]).unwrap();
            assert!((1..=5).contains(&value["version"].as_u64().unwrap()));
            assert!(value.get("contentFormat").is_none());
            assert_eq!(
                add_capture_metadata(encoded, None, None, None, None).unwrap(),
                encoded.to_vec()
            );
        }

        let audio =
            encode_attachment_capture(CaptureEnvelopeKind::Voice, None, vec![audio_descriptor()])
                .unwrap();
        assert_eq!(
            add_capture_metadata(
                &audio,
                Some("Synthetic audio"),
                Some(CaptureDestinationKind::Task),
                None,
                None
            ),
            Err(CaptureError::UnreadableCapture)
        );
        let titled_audio =
            add_capture_metadata(&audio, Some("Synthetic audio"), None, None, None).unwrap();
        assert!(decode_capture_payload_details(PayloadFormat::EnvelopeV1, &titled_audio).is_ok());

        let screenshot =
            encode_draft_screenshot_capture(None, screenshot_descriptor(), None).unwrap();
        assert_eq!(
            add_capture_metadata(
                &screenshot,
                None,
                Some(CaptureDestinationKind::Task),
                None,
                None
            ),
            Err(CaptureError::TaskNameRequired)
        );
        assert_eq!(
            add_capture_metadata(
                &screenshot,
                Some("  "),
                Some(CaptureDestinationKind::Task),
                None,
                None
            ),
            Err(CaptureError::InvalidCaptureTitle)
        );
        let task = add_capture_metadata(
            &screenshot,
            Some("Synthetic screenshot task"),
            Some(CaptureDestinationKind::Task),
            None,
            None,
        )
        .unwrap();
        let decoded = decode_capture_payload_details(PayloadFormat::EnvelopeV1, &task).unwrap();
        assert_eq!(decoded.destination, Some(CaptureDestinationKind::Task));
        assert_eq!(decoded.title.as_deref(), Some("Synthetic screenshot task"));
    }

    #[test]
    fn envelope_decode_refuses_metadata_in_versions_one_to_four() {
        let base = encode_text_capture("Synthetic body").unwrap();
        let json = std::str::from_utf8(&base[CAPTURE_ENVELOPE_MAGIC.len() + 1..]).unwrap();
        for version in 1..=4 {
            let mut value: serde_json::Value = serde_json::from_str(json).unwrap();
            value["version"] = version.into();
            value["title"] = "Injected".into();
            let mut payload = base[..CAPTURE_ENVELOPE_MAGIC.len() + 1].to_vec();
            payload.extend_from_slice(&serde_json::to_vec(&value).unwrap());
            assert_eq!(
                decode_capture_payload_details(PayloadFormat::EnvelopeV1, &payload),
                Err(CaptureError::UnreadableCapture)
            );
            let mut value: serde_json::Value = serde_json::from_str(json).unwrap();
            value["version"] = version.into();
            value["clientName"] = "Injected".into();
            let mut payload = base[..CAPTURE_ENVELOPE_MAGIC.len() + 1].to_vec();
            payload.extend_from_slice(&serde_json::to_vec(&value).unwrap());
            assert_eq!(
                decode_capture_payload(PayloadFormat::EnvelopeV1, &payload),
                Err(CaptureError::UnreadableCapture)
            );
        }
        let mut value: serde_json::Value = serde_json::from_str(json).unwrap();
        value["version"] = CAPTURE_METADATA_ENVELOPE_VERSION.into();
        let mut payload = base[..CAPTURE_ENVELOPE_MAGIC.len() + 1].to_vec();
        payload.extend_from_slice(&serde_json::to_vec(&value).unwrap());
        assert_eq!(
            decode_capture_payload_details(PayloadFormat::EnvelopeV1, &payload),
            Err(CaptureError::UnreadableCapture)
        );
        value["title"] = "line\nbreak".into();
        let mut payload = base[..CAPTURE_ENVELOPE_MAGIC.len() + 1].to_vec();
        payload.extend_from_slice(&serde_json::to_vec(&value).unwrap());
        assert_eq!(
            decode_capture_payload_details(PayloadFormat::EnvelopeV1, &payload),
            Err(CaptureError::InvalidCaptureTitle)
        );
    }

    #[test]
    fn envelope_six_round_trips_markdown_and_refuses_invalid_shapes() {
        let base = encode_text_capture("**Order** the chairs").unwrap();
        assert_eq!(
            add_capture_metadata(&base, None, None, None, None).unwrap(),
            base
        );
        let markdown = add_capture_metadata(
            &base,
            None,
            None,
            None,
            Some(CaptureContentFormat::Markdown),
        )
        .unwrap();
        let value: serde_json::Value =
            serde_json::from_slice(&markdown[CAPTURE_ENVELOPE_MAGIC.len() + 1..]).unwrap();
        assert_eq!(value["version"], CAPTURE_MARKDOWN_ENVELOPE_VERSION);
        assert_eq!(value["contentFormat"], "markdown");
        let decoded = decode_capture_payload_details(PayloadFormat::EnvelopeV1, &markdown).unwrap();
        assert_eq!(decoded.text, "**Order** the chairs");
        assert_eq!(decoded.content_format, Some(CaptureContentFormat::Markdown));
        assert_eq!(decoded.envelope_version, CAPTURE_MARKDOWN_ENVELOPE_VERSION);

        let combined = add_capture_metadata(
            &markdown,
            Some("Reading notes"),
            Some(CaptureDestinationKind::Task),
            Some("Synthetic laptop"),
            None,
        )
        .unwrap();
        let decoded = decode_capture_payload_details(PayloadFormat::EnvelopeV1, &combined).unwrap();
        assert_eq!(decoded.envelope_version, CAPTURE_MARKDOWN_ENVELOPE_VERSION);
        assert_eq!(decoded.content_format, Some(CaptureContentFormat::Markdown));
        assert_eq!(decoded.title.as_deref(), Some("Reading notes"));
        assert_eq!(decoded.destination, Some(CaptureDestinationKind::Task));
        assert_eq!(decoded.client_name.as_deref(), Some("Synthetic laptop"));

        let version_five =
            add_capture_metadata(&base, Some("Reading notes"), None, None, None).unwrap();
        let five_value: serde_json::Value =
            serde_json::from_slice(&version_five[CAPTURE_ENVELOPE_MAGIC.len() + 1..]).unwrap();
        assert_eq!(five_value["version"], CAPTURE_METADATA_ENVELOPE_VERSION);
        assert_eq!(
            add_capture_metadata(&version_five, None, None, None, None).unwrap(),
            version_five
        );
        let upgraded = add_capture_metadata(
            &version_five,
            None,
            None,
            None,
            Some(CaptureContentFormat::Markdown),
        )
        .unwrap();
        let decoded = decode_capture_payload_details(PayloadFormat::EnvelopeV1, &upgraded).unwrap();
        assert_eq!(decoded.envelope_version, CAPTURE_MARKDOWN_ENVELOPE_VERSION);
        assert_eq!(decoded.title.as_deref(), Some("Reading notes"));
        assert_eq!(decoded.content_format, Some(CaptureContentFormat::Markdown));

        let base_json = std::str::from_utf8(&base[CAPTURE_ENVELOPE_MAGIC.len() + 1..]).unwrap();
        for version in 1..=5 {
            let mut value: serde_json::Value = serde_json::from_str(base_json).unwrap();
            value["version"] = version.into();
            value["contentFormat"] = "markdown".into();
            let mut payload = base[..CAPTURE_ENVELOPE_MAGIC.len() + 1].to_vec();
            payload.extend_from_slice(&serde_json::to_vec(&value).unwrap());
            assert_eq!(
                decode_capture_payload_details(PayloadFormat::EnvelopeV1, &payload),
                Err(CaptureError::UnreadableCapture),
                "version {version} must refuse the Markdown field"
            );
        }
        let markdown_json =
            std::str::from_utf8(&markdown[CAPTURE_ENVELOPE_MAGIC.len() + 1..]).unwrap();
        for malformed in [
            {
                let mut value: serde_json::Value = serde_json::from_str(markdown_json).unwrap();
                value.as_object_mut().unwrap().remove("contentFormat");
                value
            },
            {
                let mut value: serde_json::Value = serde_json::from_str(markdown_json).unwrap();
                value["contentFormat"] = "plain".into();
                value
            },
            {
                let mut value: serde_json::Value = serde_json::from_str(markdown_json).unwrap();
                value["contentFormat"] = "html".into();
                value
            },
            {
                let mut value: serde_json::Value = serde_json::from_str(markdown_json).unwrap();
                value["text"] = " \n\t ".into();
                value
            },
        ] {
            let mut payload = base[..CAPTURE_ENVELOPE_MAGIC.len() + 1].to_vec();
            payload.extend_from_slice(&serde_json::to_vec(&malformed).unwrap());
            assert_eq!(
                decode_capture_payload_details(PayloadFormat::EnvelopeV1, &payload),
                Err(CaptureError::UnreadableCapture)
            );
        }

        let relation = CaptureRelationReference {
            relation_id: "0199a000-0000-7000-8000-000000000081".to_owned(),
            parent_capture_id: "0199a000-0000-7000-8000-000000000082".to_owned(),
            kind: CaptureRelationKind::Annotation,
        };
        let annotation = encode_text_annotation_capture("Synthetic annotation", relation).unwrap();
        assert_eq!(
            add_capture_metadata(
                &annotation,
                None,
                None,
                None,
                Some(CaptureContentFormat::Markdown)
            ),
            Err(CaptureError::UnreadableCapture)
        );
        let mut annotation_value: serde_json::Value =
            serde_json::from_slice(&annotation[CAPTURE_ENVELOPE_MAGIC.len() + 1..]).unwrap();
        annotation_value["version"] = CAPTURE_MARKDOWN_ENVELOPE_VERSION.into();
        annotation_value["contentFormat"] = "markdown".into();
        let mut annotation_payload = annotation[..CAPTURE_ENVELOPE_MAGIC.len() + 1].to_vec();
        annotation_payload.extend_from_slice(&serde_json::to_vec(&annotation_value).unwrap());
        assert_eq!(
            decode_capture_payload_details(PayloadFormat::EnvelopeV1, &annotation_payload),
            Err(CaptureError::UnreadableCapture)
        );

        let screenshot =
            encode_draft_screenshot_capture(None, screenshot_descriptor(), None).unwrap();
        assert_eq!(
            add_capture_metadata(
                &screenshot,
                Some("Screenshot title"),
                None,
                None,
                Some(CaptureContentFormat::Markdown)
            ),
            Err(CaptureError::UnreadableCapture)
        );
        let mut blank_value: serde_json::Value =
            serde_json::from_slice(&screenshot[CAPTURE_ENVELOPE_MAGIC.len() + 1..]).unwrap();
        blank_value["version"] = CAPTURE_MARKDOWN_ENVELOPE_VERSION.into();
        blank_value["contentFormat"] = "markdown".into();
        let mut blank_payload = screenshot[..CAPTURE_ENVELOPE_MAGIC.len() + 1].to_vec();
        blank_payload.extend_from_slice(&serde_json::to_vec(&blank_value).unwrap());
        assert_eq!(
            decode_capture_payload_details(PayloadFormat::EnvelopeV1, &blank_payload),
            Err(CaptureError::UnreadableCapture)
        );
    }
}
