use std::{
    fs,
    io::{Cursor, Read},
    path::{Path, PathBuf},
    time::{SystemTime, UNIX_EPOCH},
};

use fs2::FileExt;
#[cfg(unix)]
use std::os::unix::fs::{OpenOptionsExt, PermissionsExt};

use rusqlite::{Connection, OpenFlags, OptionalExtension, TransactionBehavior, params};
use uuid::Uuid;
use zeroize::{Zeroize, Zeroizing};

use crate::{
    attachment::{
        AttachmentReader, StagedAttachment, attachment_root, blob_exists, ensure_layout,
        open_reader, publish_staged, remove_blob, remove_staged, stage_from_reader, staged_exists,
    },
    capture::{
        AttachmentDescriptor, BrowserCaptureAction, BrowserSelectionCapture,
        CaptureDestinationKind, CaptureEnvelopeKind, CaptureReceipt, CaptureRelationKind,
        CaptureRelationReference, DecryptedCapture, DeleteReceipt, DeliveryState, PasteHint,
        PayloadFormat, PendingAppendIntent, SourceCaptureAction, SourceObservationCapture,
        encode_attachment_capture, encode_browser_selection_capture,
        encode_desktop_editor_paste_capture, encode_legacy_recovery_text_capture,
        encode_related_attachment_capture, encode_source_observation_capture,
        encode_text_annotation_capture, encode_text_capture, validate_attachment_descriptor,
        validate_capture_relation_reference, validate_receipt_limit,
    },
    crypto::{
        decrypt_bytes, decrypt_text, encrypt_bytes, encrypt_spool_key_canary,
        verify_spool_key_canary,
    },
    error::{CaptureError, Result},
    key_store::{EncryptionKey, KeyProvider},
    recovery::{
        ArchiveV4LogicalRecord, ArchiveV4LogicalSizeAccumulator, ArchivedAnnotationIntent,
        ArchivedAnnotationIntentMode, ArchivedAttachment, ArchivedCapture, read_recovery_archive,
        write_recovery_archive,
    },
};

#[path = "ordinary_draft.rs"]
mod ordinary_draft;
pub use ordinary_draft::{OrdinaryDraft, OrdinaryDraftCommit, OrdinaryDraftRestoreOutcome};
#[path = "capture_summary.rs"]
mod capture_summary;
#[path = "passage.rs"]
mod passage;
pub use capture_summary::CaptureSummary;
#[path = "ordinary_draft_screenshot.rs"]
mod ordinary_draft_screenshot;
pub use ordinary_draft_screenshot::OrdinaryDraftScreenshot;

#[path = "recovery_set.rs"]
mod recovery_set;
pub use recovery_set::{
    RecoverySetExportReceipt, RecoverySetImport, RecoverySetImportReceipt, RecoverySetSnapshot,
};

#[path = "capture_destination.rs"]
mod capture_destination;
pub use capture_destination::{CaptureDestination, ConnectionProfile, PendingCaptureDelivery};

#[path = "screenshot_upload_copy.rs"]
mod screenshot_upload_copy;

#[path = "capture_inventory.rs"]
mod capture_inventory;
pub use capture_inventory::{CaptureConnectionStatus, CaptureStorageStatus, LocalCaptureMedia};

const MIGRATION_V1: &str = include_str!("../migrations/0001_capture_spool.sql");
const MIGRATION_V2: &str = include_str!("../migrations/0002_key_canary.sql");
const MIGRATION_V3: &str = include_str!("../migrations/0003_browser_append_intents.sql");
const MIGRATION_V4: &str = include_str!("../migrations/0004_capture_payload_formats.sql");
const MIGRATION_V5: &str = include_str!("../migrations/0005_delivery_state.sql");
const MIGRATION_V6: &str = include_str!("../migrations/0006_delivery_authority.sql");
const MIGRATION_V7: &str = include_str!("../migrations/0007_attachment_spool.sql");
const MIGRATION_V8: &str = include_str!("../migrations/0008_capture_relations.sql");
const MIGRATION_V9: &str = include_str!("../migrations/0009_ordinary_draft.sql");
const MIGRATION_V10: &str = include_str!("../migrations/0010_capture_destination.sql");
const MIGRATION_V11: &str = include_str!("../migrations/0011_ordinary_draft_screenshot.sql");
const MIGRATION_V12: &str = include_str!("../migrations/0012_capture_tasks.sql");
const SCHEMA_VERSION: &str = "14";
const UNSUPPORTED_ATTACHMENT_ERROR: &str = "attachment_bytes_unavailable";
const LOCAL_CAPTURE_UNREADABLE_ERROR: &str = "local_capture_unreadable";
const MAX_DELIVERY_METADATA_BYTES: usize = 512;
const MAX_DELIVERY_ERROR_CODE_BYTES: usize = 64;

// This stays test-only: it proves recovery's logical size preflight rejects an
// oversized archive before a blob reader is opened (and therefore before a
// blob body can be reserved or consumed). Thread-local state keeps parallel
// Rust tests from observing each other's normal export activity.
#[cfg(test)]
thread_local! {
    static RECOVERY_EXPORT_ATTACHMENT_READER_OPENS: std::cell::Cell<usize> = const {
        std::cell::Cell::new(0)
    };
    static RECOVERY_EXPORT_PREFLIGHT_LIVE_CAPTURES: std::cell::Cell<usize> = const {
        std::cell::Cell::new(0)
    };
    static RECOVERY_EXPORT_PREFLIGHT_MAX_LIVE_CAPTURES: std::cell::Cell<usize> = const {
        std::cell::Cell::new(0)
    };
}

#[cfg(test)]
struct RecoveryExportPreflightCaptureGuard;

#[cfg(test)]
impl RecoveryExportPreflightCaptureGuard {
    fn enter() -> Self {
        RECOVERY_EXPORT_PREFLIGHT_LIVE_CAPTURES.with(|live| {
            let current = live.get().checked_add(1).expect("test capture count");
            live.set(current);
            RECOVERY_EXPORT_PREFLIGHT_MAX_LIVE_CAPTURES.with(|maximum| {
                maximum.set(maximum.get().max(current));
            });
        });
        Self
    }
}

#[cfg(test)]
impl Drop for RecoveryExportPreflightCaptureGuard {
    fn drop(&mut self) {
        RECOVERY_EXPORT_PREFLIGHT_LIVE_CAPTURES.with(|live| {
            live.set(live.get().checked_sub(1).expect("test capture count"));
        });
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, serde::Serialize)]
#[serde(rename_all = "snake_case")]
pub enum DeliveryConnectionState {
    Paired,
    Offline,
    ServerUnavailable,
    Revoked,
    CredentialUnavailable,
}

impl DeliveryConnectionState {
    fn as_str(self) -> &'static str {
        match self {
            Self::Paired => "paired",
            Self::Offline => "offline",
            Self::ServerUnavailable => "server_unavailable",
            Self::Revoked => "revoked",
            Self::CredentialUnavailable => "credential_unavailable",
        }
    }

    fn parse(value: &str) -> Result<Self> {
        match value {
            "paired" => Ok(Self::Paired),
            "offline" => Ok(Self::Offline),
            "server_unavailable" => Ok(Self::ServerUnavailable),
            "revoked" => Ok(Self::Revoked),
            "credential_unavailable" => Ok(Self::CredentialUnavailable),
            _ => Err(CaptureError::StorageUnavailable),
        }
    }
}

#[derive(Clone, Debug, PartialEq, Eq)]
pub struct DeliveryMetadata {
    pub base_url: String,
    pub refresh_keyring_account: String,
    pub connection_state: DeliveryConnectionState,
    pub pairing_generation: i64,
    pub rotation_in_doubt: bool,
}

#[derive(Debug, serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct DeliveryStatus {
    pub state: String,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub base_url: Option<String>,
    pub pending_count: u32,
    pub unsupported_count: u32,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub next_retry_at_ms: Option<i64>,
}

#[derive(Debug)]
pub struct PendingDelivery {
    pub capture: DecryptedCapture,
    pub attempt_count: u32,
}

#[derive(Clone, Copy, Debug, Eq, PartialEq, serde::Deserialize, serde::Serialize)]
#[serde(rename_all = "snake_case")]
pub enum AnnotationIntentMode {
    Write,
    Speak,
}

impl AnnotationIntentMode {
    fn as_str(self) -> &'static str {
        match self {
            Self::Write => "write",
            Self::Speak => "speak",
        }
    }

    fn parse(value: &str) -> Result<Self> {
        match value {
            "write" => Ok(Self::Write),
            "speak" => Ok(Self::Speak),
            _ => Err(CaptureError::UnreadableCapture),
        }
    }
}

#[derive(Clone, Debug, serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct PendingAnnotationIntent {
    pub parent_capture_id: String,
    pub intent_id: String,
    pub mode: AnnotationIntentMode,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub draft: Option<String>,
}

#[derive(Clone, Debug, Eq, PartialEq)]
pub struct PendingRelationDelivery {
    pub relation_id: String,
    pub parent_capture_id: String,
    pub child_capture_id: String,
    pub kind: CaptureRelationKind,
    pub attempt_count: u32,
}

/// A trusted native capture producer supplies a reader, never a webview path.
/// This is intentionally not a Tauri command: microphone/screenshot clients
/// will construct it inside Rust after an explicit OS capture action.
pub struct AttachmentInput<R: Read> {
    pub descriptor: AttachmentDescriptor,
    pub reader: R,
}

pub struct AttachmentUpload {
    pub descriptor: AttachmentDescriptor,
    pub reader: AttachmentReader,
}

/// The attachment rows and encrypted staging files become durable together at
/// the SQLite commit boundary. Callers may clean only a pre-commit failure;
/// doing so after a partial publish would destroy the sole recoverable copy.
enum StagedAttachmentSaveError {
    BeforeCommit(CaptureError),
    AfterCommit {
        error: CaptureError,
        receipt: CaptureReceipt,
    },
}

/// A capture row and attachment staging journal can be durable before every
/// attachment reaches its final private blob name. Callers that understand
/// this distinction must not ask the user to record the same evidence again:
/// reopening or an immediate repair can complete publication from that journal.
pub(crate) enum AttachmentCaptureSaveOutcome {
    Committed(CaptureReceipt),
    RepairPending(CaptureReceipt),
}

struct PreparedRecoveryCapture {
    capture: ArchivedCapture,
    payload: Zeroizing<Vec<u8>>,
    payload_format: PayloadFormat,
    browser_selection: Option<BrowserSelectionCapture>,
    source_observation: Option<SourceObservationCapture>,
    parent_relation: Option<CaptureRelationReference>,
    annotation_intent: Option<ArchivedAnnotationIntent>,
}

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
enum RecoveryImportDisposition {
    New,
    Existing,
}

struct StagedRecoveryAttachment {
    capture_id: String,
    descriptor: AttachmentDescriptor,
    artifact: StagedAttachment,
}

#[derive(Clone, Debug)]
struct AnnotationIntentSeed {
    intent_id: String,
    mode: AnnotationIntentMode,
    relation: Option<CaptureRelationReference>,
}

struct ExistingAnnotationIntent {
    intent_id: String,
    mode: String,
    draft_version: Option<i64>,
    draft_nonce: Option<Vec<u8>>,
    draft_ciphertext: Option<Vec<u8>>,
    created_at_ms: i64,
    updated_at_ms: i64,
    consumed_at_ms: Option<i64>,
    discarded_at_ms: Option<i64>,
}

impl AnnotationIntentSeed {
    #[cfg(any(feature = "desktop-audio", test))]
    fn for_relation(relation: CaptureRelationReference, mode: AnnotationIntentMode) -> Self {
        Self {
            intent_id: relation.relation_id.clone(),
            mode,
            relation: Some(relation),
        }
    }

    fn relation(&self) -> Option<CaptureRelationReference> {
        self.relation.clone()
    }
}

fn add_client_name_to_envelope(client_name: Option<&str>, envelope: &[u8]) -> Result<Vec<u8>> {
    match client_name {
        Some(client_name) => {
            crate::capture::add_capture_metadata(envelope, None, None, Some(client_name), None)
        }
        None => Ok(envelope.to_vec()),
    }
}

/// Rust is the sole owner of this connection. The webview only receives typed
/// command results and has no SQLite, file, or key-store authority.
pub struct Spool<K: KeyProvider> {
    connection: Connection,
    key: EncryptionKey,
    // Retaining the provider makes the ownership boundary explicit and prevents a
    // future refactor from quietly replacing the vault-backed construction path.
    _key_provider: K,
    device_id: String,
    #[allow(dead_code)]
    path: PathBuf,
    attachment_root: PathBuf,
    client_name: Option<String>,
    #[cfg(test)]
    test_fail_attachment_precommit_once: bool,
    #[cfg(test)]
    test_fail_attachment_publication_once: bool,
    #[cfg(test)]
    test_fail_attachment_repair: bool,
    #[cfg(all(test, feature = "desktop-screenshot"))]
    test_fail_attachment_cleanup_remaining: u8,
}

impl<K: KeyProvider> Spool<K> {
    pub fn open(path: impl AsRef<Path>, key_provider: K) -> Result<Self> {
        let path = path.as_ref().to_path_buf();
        let parent = path.parent().ok_or(CaptureError::StorageUnavailable)?;
        secure_spool_directory(parent)?;
        let attachment_root = attachment_root(parent);
        ensure_layout(&attachment_root)?;
        let lock_path = initialization_lock_path(&path)?;
        let _initialization_lock = InitializationLock::acquire(&lock_path)?;

        // The existence check, key decision, and every mutating initialization step
        // are serialized across processes. Tauri's single-instance plugin is useful
        // UX, but it is not a durable storage-initialization lock.
        let spool_exists = path
            .try_exists()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let key = load_or_create_key(&key_provider, spool_exists)?;
        if spool_exists {
            // Existing data must authenticate the supplied vault key before this
            // process repairs its mode, configures SQLite, or changes schema state.
            // The read-only connection is closed before the writable path begins.
            preflight_existing_spool(&path, &key)?;
        }

        let mut connection =
            Connection::open(&path).map_err(|_| CaptureError::StorageUnavailable)?;
        secure_private_file(&path)?;
        configure_connection(&connection)?;
        migrate(&mut connection)?;
        initialize_or_verify_spool_key_canary(&mut connection, &key)?;
        let device_id = read_or_create_device_id(&connection)?;
        repair_attachment_store(&connection, &attachment_root)?;
        connection
            .execute(
                "UPDATE capture_destinations SET state = 'queued' WHERE state = 'uploading'",
                [],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        // A process can die after claiming a capture and before recording a
        // receipt. The durable receipt/reconcile path makes returning that
        // claim to pending safe; leaving it `sending` would strand it forever.
        connection
            .execute(
                "UPDATE captures
                 SET delivery_state = 'pending', updated_at_ms = ?1
                 WHERE device_id = ?2 AND delivery_state = 'sending' AND deleted_at_ms IS NULL",
                params![now_ms()?, device_id],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        connection
            .execute(
                "UPDATE capture_relations
                 SET delivery_state = 'pending', updated_at_ms = ?1
                 WHERE delivery_state = 'sending'",
                [now_ms()?],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;

        Ok(Self {
            connection,
            key,
            _key_provider: key_provider,
            device_id,
            path,
            attachment_root,
            client_name: None,
            #[cfg(test)]
            test_fail_attachment_precommit_once: false,
            #[cfg(test)]
            test_fail_attachment_publication_once: false,
            #[cfg(test)]
            test_fail_attachment_repair: false,
            #[cfg(all(test, feature = "desktop-screenshot"))]
            test_fail_attachment_cleanup_remaining: 0,
        })
    }

    pub fn set_client_name(&mut self, client_name: Option<String>) -> Result<()> {
        if let Some(name) = client_name.as_deref() {
            crate::capture::validate_client_name(name)?;
        }
        if let Some(old) = self.client_name.as_mut() {
            old.zeroize();
        }
        self.client_name = client_name;
        Ok(())
    }

    pub(super) fn add_client_name_to_capture(&self, envelope: &[u8]) -> Result<Vec<u8>> {
        add_client_name_to_envelope(self.client_name.as_deref(), envelope)
    }

    /// Provides the native recorder a fresh in-memory copy of the spool key
    /// and the already-private spool parent. This is crate-internal only: no
    /// Tauri command or webview receives a path, key, or attachment bytes.
    #[cfg(any(feature = "desktop", feature = "desktop-commands"))]
    pub(crate) fn audio_recording_context(&self) -> Result<(PathBuf, EncryptionKey)> {
        let parent = self
            .path
            .parent()
            .ok_or(CaptureError::StorageUnavailable)?
            .to_path_buf();
        Ok((parent, EncryptionKey::from_bytes(self.key.as_bytes())?))
    }

    /// Recorder finalization uses the opaque attachment ID as its durable
    /// commit witness. This is crate-internal and intentionally reveals no
    /// capture payload, filename, or attachment path to the webview.
    #[cfg(feature = "desktop-audio")]
    pub(crate) fn has_attachment_id(&self, attachment_id: &str) -> Result<bool> {
        Uuid::parse_str(attachment_id).map_err(|_| CaptureError::UnreadableCapture)?;
        self.connection
            .query_row(
                "SELECT EXISTS(SELECT 1 FROM capture_attachments WHERE attachment_id = ?1)",
                [attachment_id],
                |row| row.get::<_, i64>(0),
            )
            .map(|exists| exists != 0)
            .map_err(|_| CaptureError::StorageUnavailable)
    }

    pub fn save_text_capture(&mut self, text: &str) -> Result<CaptureReceipt> {
        self.save_text_capture_with_paste_hint(text, None)
    }

    pub fn save_text_capture_with_paste_hint(
        &mut self,
        text: &str,
        mut paste_hint: Option<PasteHint>,
    ) -> Result<CaptureReceipt> {
        // A malformed optional hint cannot turn a valid explicit text save into
        // a failure. The fallback has no observation rather than widening the
        // source vocabulary or preserving unvalidated clipboard data.
        let envelope = match paste_hint.as_ref() {
            Some(hint) => encode_desktop_editor_paste_capture(text, hint, now_ms()?)
                .or_else(|_| encode_text_capture(text))?,
            None => encode_text_capture(text)?,
        };
        if let Some(hint) = paste_hint.as_mut() {
            hint.zeroize();
        }
        let capture_id = Uuid::now_v7().to_string();
        let idempotency_key = format!("compass:{capture_id}");
        self.save_new_capture(capture_id, idempotency_key, envelope, false)
    }

    /// A single explicit native clipboard gesture. The source is deliberately
    /// restricted to the copied text itself: no foreground process, window,
    /// URL, file path, or inferred selection is sampled or persisted.
    pub fn save_desktop_clipboard_capture(
        &mut self,
        text: &str,
        action: SourceCaptureAction,
    ) -> Result<CaptureReceipt> {
        let source = SourceObservationCapture::desktop_clipboard(action, now_ms()?);
        let envelope = encode_source_observation_capture(text, source)?;
        let capture_id = Uuid::now_v7().to_string();
        let idempotency_key = format!("compass:{capture_id}");
        self.save_new_capture(
            capture_id,
            idempotency_key,
            envelope,
            action == SourceCaptureAction::AppendToDraft,
        )
    }

    /// Persists a verified one-shot AT-SPI selection through the same encrypted
    /// v4 source-observation envelope, SQLite commit, delivery queue, and
    /// recovery archive as copied-text capture. No routing/path metadata is
    /// accepted or retained.
    pub fn save_desktop_accessibility_selection(
        &mut self,
        text: &str,
        action: SourceCaptureAction,
        application: Option<String>,
        window: Option<String>,
    ) -> Result<CaptureReceipt> {
        self.save_desktop_accessibility_selection_with_context(
            text,
            action,
            crate::capture::DesktopSelectionContext {
                application,
                window,
                document_title: None,
                document_uri: None,
            },
        )
    }

    pub fn save_desktop_accessibility_selection_with_context(
        &mut self,
        text: &str,
        action: SourceCaptureAction,
        context: crate::capture::DesktopSelectionContext,
    ) -> Result<CaptureReceipt> {
        let source = SourceObservationCapture::desktop_accessibility_selection(
            action,
            now_ms()?,
            context.application,
            context.window,
        )
        .with_document_context(context.document_title, context.document_uri);
        let envelope = encode_source_observation_capture(text, source)?;
        let capture_id = Uuid::now_v7().to_string();
        let idempotency_key = format!("compass:{capture_id}");
        self.save_new_capture(
            capture_id,
            idempotency_key,
            envelope,
            action == SourceCaptureAction::AppendToDraft,
        )
    }

    /// Creates a separate immutable text capture, records its one-way
    /// screenshot annotation relation, and consumes the matching pending
    /// write intent in one SQLite transaction.  The screenshot is already
    /// durable before this can run; cancelling this intent never touches it.
    pub fn save_annotation_text(
        &mut self,
        parent_capture_id: &str,
        text: &str,
    ) -> Result<CaptureReceipt> {
        validate_capture_id(parent_capture_id)?;
        crate::capture::validate_capture_text(text)?;
        let timestamp = now_ms()?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let relation = active_annotation_relation(
            &transaction,
            &self.key,
            &self.device_id,
            parent_capture_id,
            AnnotationIntentMode::Write,
        )?;
        let capture_id = Uuid::now_v7().to_string();
        validate_capture_relation_reference(&relation, Some(&capture_id))?;
        let envelope = encode_text_annotation_capture(text, relation.clone())?;
        let idempotency_key = format!("compass:{capture_id}");
        insert_new_capture(
            &transaction,
            &self.key,
            &self.device_id,
            &capture_id,
            &idempotency_key,
            timestamp,
            &envelope,
        )?;
        insert_capture_relation(&transaction, &relation, &capture_id, timestamp)?;
        consume_annotation_intent(
            &transaction,
            parent_capture_id,
            &relation.relation_id,
            AnnotationIntentMode::Write,
            timestamp,
        )?;
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        Ok(CaptureReceipt {
            capture_id,
            created_at_ms: timestamp,
            delivery_state: DeliveryState::Pending,
            idempotency_key,
        })
    }

    /// Update the encrypted write draft without ever exposing it to SQLite
    /// plaintext pages. An empty draft remains valid while the user is still
    /// composing; final save uses the normal non-empty capture validation.
    pub fn update_annotation_draft(&mut self, parent_capture_id: &str, draft: &str) -> Result<()> {
        validate_capture_id(parent_capture_id)?;
        validate_annotation_draft(draft)?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let intent_id: String = transaction
            .query_row(
                "SELECT intent_id FROM pending_annotation_intents
                 WHERE parent_capture_id = ?1 AND mode = 'write'
                   AND consumed_at_ms IS NULL AND discarded_at_ms IS NULL",
                [parent_capture_id],
                |row| row.get(0),
            )
            .optional()
            .map_err(|_| CaptureError::StorageUnavailable)?
            .ok_or(CaptureError::CaptureNotFound)?;
        let encrypted = encrypt_bytes(
            &self.key,
            &annotation_intent_aad(&intent_id),
            draft.as_bytes(),
        )?;
        let changed = transaction
            .execute(
                "UPDATE pending_annotation_intents
                 SET draft_version = ?1, draft_nonce = ?2, draft_ciphertext = ?3,
                     updated_at_ms = ?4
                 WHERE parent_capture_id = ?5 AND intent_id = ?6 AND mode = 'write'
                   AND consumed_at_ms IS NULL AND discarded_at_ms IS NULL",
                params![
                    encrypted.version,
                    encrypted.nonce,
                    encrypted.ciphertext,
                    now_ms()?,
                    parent_capture_id,
                    intent_id,
                ],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if changed != 1 {
            return Err(CaptureError::CaptureNotFound);
        }
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)
    }

    pub fn list_pending_annotation_intents(&self) -> Result<Vec<PendingAnnotationIntent>> {
        let mut statement = self
            .connection
            .prepare(
                "SELECT i.parent_capture_id, i.intent_id, i.mode, i.draft_version,
                        i.draft_nonce, i.draft_ciphertext
                 FROM pending_annotation_intents AS i
                 JOIN captures AS c ON c.capture_id = i.parent_capture_id
                 WHERE c.device_id = ?1 AND c.deleted_at_ms IS NULL
                   AND i.consumed_at_ms IS NULL AND i.discarded_at_ms IS NULL
                 ORDER BY i.created_at_ms ASC, i.intent_id ASC",
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let rows = statement
            .query_map([&self.device_id], |row| {
                Ok((
                    row.get::<_, String>(0)?,
                    row.get::<_, String>(1)?,
                    row.get::<_, String>(2)?,
                    row.get::<_, Option<i64>>(3)?,
                    row.get::<_, Option<Vec<u8>>>(4)?,
                    row.get::<_, Option<Vec<u8>>>(5)?,
                ))
            })
            .map_err(|_| CaptureError::StorageUnavailable)?;
        rows.map(|row| {
            let (parent_capture_id, intent_id, mode, version, nonce, ciphertext) =
                row.map_err(|_| CaptureError::StorageUnavailable)?;
            validate_capture_id(&parent_capture_id)?;
            validate_capture_id(&intent_id)?;
            let mode = AnnotationIntentMode::parse(&mode)?;
            let draft = match (mode, version, nonce, ciphertext) {
                (AnnotationIntentMode::Write, Some(version), Some(nonce), Some(ciphertext)) => {
                    Some(decrypt_text(
                        &self.key,
                        &annotation_intent_aad(&intent_id),
                        version,
                        &nonce,
                        &ciphertext,
                    )?)
                }
                (AnnotationIntentMode::Speak, None, None, None) => None,
                _ => return Err(CaptureError::UnreadableCapture),
            };
            Ok(PendingAnnotationIntent {
                parent_capture_id,
                intent_id,
                mode,
                draft,
            })
        })
        .collect()
    }

    pub fn discard_annotation_intent(&mut self, parent_capture_id: &str) -> Result<()> {
        validate_capture_id(parent_capture_id)?;
        let changed = self
            .connection
            .execute(
                "UPDATE pending_annotation_intents
                 SET discarded_at_ms = ?1, updated_at_ms = ?1
                 WHERE parent_capture_id = ?2
                   AND consumed_at_ms IS NULL AND discarded_at_ms IS NULL",
                params![now_ms()?, parent_capture_id],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if changed != 1 {
            return Err(CaptureError::CaptureNotFound);
        }
        Ok(())
    }

    #[cfg(any(feature = "desktop-audio", test))]
    fn pending_annotation_relation(
        &self,
        parent_capture_id: &str,
        mode: AnnotationIntentMode,
    ) -> Result<CaptureRelationReference> {
        active_annotation_relation(
            &self.connection,
            &self.key,
            &self.device_id,
            parent_capture_id,
            mode,
        )
    }

    /// Commits an explicit browser gesture before the Native Messaging host may
    /// acknowledge it. A retried request ID is accepted only when every encrypted
    /// logical field matches the original capture.
    pub fn save_browser_selection_capture(
        &mut self,
        request_id: &str,
        capture: &BrowserSelectionCapture,
    ) -> Result<CaptureReceipt> {
        validate_capture_id(request_id).map_err(|_| CaptureError::InvalidBrowserCapture)?;
        let envelope = encode_browser_selection_capture(capture)?;
        let idempotency_key = format!("browser:{request_id}");
        self.save_new_capture(
            Uuid::now_v7().to_string(),
            idempotency_key,
            envelope,
            capture.action == BrowserCaptureAction::AppendToDraft,
        )
    }

    /// Persist one future voice, screenshot, or mixed capture from a trusted
    /// native stream.  No pathname crosses the webview command boundary, the
    /// source is encrypted as it is read, and the capture is acknowledged only
    /// after both durable SQLite state and a published private blob exist.
    pub fn save_attachment_capture<R: Read + 'static>(
        &mut self,
        kind: CaptureEnvelopeKind,
        text: Option<&str>,
        input: AttachmentInput<R>,
    ) -> Result<CaptureReceipt> {
        match self.save_attachment_capture_with_outcome(kind, text, input)? {
            AttachmentCaptureSaveOutcome::Committed(receipt) => Ok(receipt),
            // Preserve the established generic public API for ordinary
            // producers. The native voice path uses the explicit outcome API
            // below to show that its capture is already durable and being
            // repaired, rather than pretending it failed before commit.
            AttachmentCaptureSaveOutcome::RepairPending(receipt) => {
                let _ = receipt;
                Err(CaptureError::StorageUnavailable)
            }
        }
    }

    pub(crate) fn save_attachment_capture_with_outcome<R: Read + 'static>(
        &mut self,
        kind: CaptureEnvelopeKind,
        text: Option<&str>,
        input: AttachmentInput<R>,
    ) -> Result<AttachmentCaptureSaveOutcome> {
        validate_attachment_descriptor(&input.descriptor)?;
        self.save_attachment_capture_inputs_with_outcome(
            kind,
            text,
            vec![AttachmentInput {
                descriptor: input.descriptor,
                reader: Box::new(input.reader),
            }],
            None,
        )
    }

    /// Starts a paired screenshot flow. The pending intent is inserted in the
    /// same SQLite commit as the screenshot capture and its attachment journal,
    /// so a successful UI acknowledgement can always be resumed after restart.
    #[cfg(any(feature = "desktop-screenshot", test))]
    pub(crate) fn save_attachment_capture_with_annotation_intent<R: Read + 'static>(
        &mut self,
        kind: CaptureEnvelopeKind,
        text: Option<&str>,
        input: AttachmentInput<R>,
        intent_id: String,
        mode: AnnotationIntentMode,
    ) -> Result<AttachmentCaptureSaveOutcome> {
        validate_capture_id(&intent_id)?;
        validate_attachment_descriptor(&input.descriptor)?;
        if kind != CaptureEnvelopeKind::Screenshot {
            return Err(CaptureError::UnreadableCapture);
        }
        self.save_attachment_capture_inputs_with_outcome(
            kind,
            text,
            vec![AttachmentInput {
                descriptor: input.descriptor,
                reader: Box::new(input.reader),
            }],
            Some(AnnotationIntentSeed {
                intent_id,
                mode,
                relation: None,
            }),
        )
    }

    /// Finalizes an already-recorded voice attachment as a screenshot
    /// annotation. The recorder stage stays available for retry if this fails
    /// before the SQLite transaction commits.
    #[cfg(any(feature = "desktop-audio", test))]
    pub(crate) fn save_related_attachment_capture_with_outcome<R: Read + 'static>(
        &mut self,
        kind: CaptureEnvelopeKind,
        text: Option<&str>,
        input: AttachmentInput<R>,
        parent_capture_id: &str,
    ) -> Result<AttachmentCaptureSaveOutcome> {
        validate_capture_id(parent_capture_id)?;
        validate_attachment_descriptor(&input.descriptor)?;
        if kind != CaptureEnvelopeKind::Voice {
            return Err(CaptureError::UnreadableCapture);
        }
        let relation =
            self.pending_annotation_relation(parent_capture_id, AnnotationIntentMode::Speak)?;
        self.save_attachment_capture_inputs_with_outcome(
            kind,
            text,
            vec![AttachmentInput {
                descriptor: input.descriptor,
                reader: Box::new(input.reader),
            }],
            Some(AnnotationIntentSeed::for_relation(
                relation,
                AnnotationIntentMode::Speak,
            )),
        )
    }

    pub fn save_attachment_capture_inputs(
        &mut self,
        kind: CaptureEnvelopeKind,
        text: Option<&str>,
        inputs: Vec<AttachmentInput<Box<dyn Read>>>,
    ) -> Result<CaptureReceipt> {
        match self.save_attachment_capture_inputs_with_outcome(kind, text, inputs, None)? {
            AttachmentCaptureSaveOutcome::Committed(receipt) => Ok(receipt),
            AttachmentCaptureSaveOutcome::RepairPending(receipt) => {
                let _ = receipt;
                Err(CaptureError::StorageUnavailable)
            }
        }
    }

    fn save_attachment_capture_inputs_with_outcome(
        &mut self,
        kind: CaptureEnvelopeKind,
        text: Option<&str>,
        inputs: Vec<AttachmentInput<Box<dyn Read>>>,
        annotation: Option<AnnotationIntentSeed>,
    ) -> Result<AttachmentCaptureSaveOutcome> {
        self.save_attachment_capture_inputs_with_policy(
            kind, text, None, None, None, inputs, annotation, false,
        )
    }

    #[allow(clippy::too_many_arguments)]
    fn save_attachment_capture_inputs_with_policy(
        &mut self,
        kind: CaptureEnvelopeKind,
        text: Option<&str>,
        title: Option<&str>,
        destination: Option<CaptureDestinationKind>,
        content_format: Option<crate::capture::CaptureContentFormat>,
        mut inputs: Vec<AttachmentInput<Box<dyn Read>>>,
        annotation: Option<AnnotationIntentSeed>,
        force_local: bool,
    ) -> Result<AttachmentCaptureSaveOutcome> {
        if inputs.is_empty() || inputs.len() > crate::capture::MAX_CAPTURE_ATTACHMENTS {
            return Err(CaptureError::UnreadableCapture);
        }
        let capture_id = Uuid::now_v7().to_string();
        let idempotency_key = format!("compass:{capture_id}");
        let descriptors = inputs
            .iter()
            .map(|input| input.descriptor.clone())
            .collect::<Vec<_>>();
        let envelope = match annotation.as_ref().and_then(AnnotationIntentSeed::relation) {
            Some(relation) => encode_related_attachment_capture(kind, text, descriptors, relation)?,
            None => encode_attachment_capture(kind, text, descriptors)?,
        };
        let envelope = crate::capture::add_capture_metadata(
            &envelope,
            title,
            destination,
            None,
            content_format,
        )?;
        let envelope = if annotation
            .as_ref()
            .and_then(AnnotationIntentSeed::relation)
            .is_some()
        {
            envelope
        } else {
            self.add_client_name_to_capture(&envelope)?
        };
        let mut staged = Vec::with_capacity(inputs.len());
        for input in &mut inputs {
            match stage_from_reader(
                &self.attachment_root,
                &self.key,
                &capture_id,
                &input.descriptor,
                &mut input.reader,
            ) {
                Ok(artifact) => staged.push((input.descriptor.clone(), artifact)),
                Err(error) => {
                    for (_, artifact) in staged {
                        let _ = fs::remove_file(
                            self.attachment_root
                                .join(".staging")
                                .join(&artifact.staged_name),
                        );
                    }
                    return Err(error);
                }
            }
        }
        match self.save_staged_attachment_capture(
            capture_id,
            idempotency_key,
            envelope,
            &staged,
            annotation,
            force_local,
            None,
        ) {
            Ok(receipt) => Ok(AttachmentCaptureSaveOutcome::Committed(receipt)),
            Err(StagedAttachmentSaveError::BeforeCommit(error)) => {
                for (_, artifact) in staged {
                    let _ = fs::remove_file(
                        self.attachment_root
                            .join(".staging")
                            .join(&artifact.staged_name),
                    );
                }
                Err(error)
            }
            // A durable `staged` row is the restart-recovery journal. Its
            // matching encrypted bytes must remain available whether a prior
            // sibling publication already succeeded or not.
            Err(StagedAttachmentSaveError::AfterCommit { error, receipt }) => {
                let _ = error;
                Ok(AttachmentCaptureSaveOutcome::RepairPending(receipt))
            }
        }
    }

    /// Saves the capture and publishes its files. Once the rows are committed the
    /// encrypted staging journal is durable, so a failed publication is retried
    /// here at once instead of waiting for the next start of Capture.
    #[allow(clippy::too_many_arguments)]
    fn save_staged_attachment_capture(
        &mut self,
        capture_id: String,
        idempotency_key: String,
        envelope: Vec<u8>,
        staged: &[(AttachmentDescriptor, StagedAttachment)],
        annotation: Option<AnnotationIntentSeed>,
        force_local: bool,
        draft_mutation: Option<&ordinary_draft_screenshot::DraftAttachmentMutation>,
    ) -> std::result::Result<CaptureReceipt, StagedAttachmentSaveError> {
        match self.commit_staged_attachment_capture(
            capture_id,
            idempotency_key,
            envelope,
            staged,
            annotation,
            force_local,
            draft_mutation,
        ) {
            Err(StagedAttachmentSaveError::AfterCommit { receipt, .. })
                if self.repair_attachment_publication().is_ok() =>
            {
                Ok(receipt)
            }
            result => result,
        }
    }

    // Keep all transaction inputs explicit at this shared durability boundary.
    #[allow(clippy::too_many_arguments)]
    fn commit_staged_attachment_capture(
        &mut self,
        capture_id: String,
        idempotency_key: String,
        envelope: Vec<u8>,
        staged: &[(AttachmentDescriptor, StagedAttachment)],
        annotation: Option<AnnotationIntentSeed>,
        force_local: bool,
        draft_mutation: Option<&ordinary_draft_screenshot::DraftAttachmentMutation>,
    ) -> std::result::Result<CaptureReceipt, StagedAttachmentSaveError> {
        #[cfg(test)]
        if self.test_fail_attachment_precommit_once {
            self.test_fail_attachment_precommit_once = false;
            return Err(StagedAttachmentSaveError::BeforeCommit(
                CaptureError::StorageUnavailable,
            ));
        }
        let timestamp = now_ms().map_err(StagedAttachmentSaveError::BeforeCommit)?;
        let encrypted = encrypt_bytes(&self.key, &capture_id, &envelope)
            .map_err(StagedAttachmentSaveError::BeforeCommit)?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| {
                StagedAttachmentSaveError::BeforeCommit(CaptureError::StorageUnavailable)
            })?;
        transaction
            .execute(
                "INSERT INTO captures (
                    capture_id, device_id, idempotency_key, created_at_ms, updated_at_ms,
                    payload_version, payload_nonce, payload_ciphertext, delivery_state
                ) VALUES (?1, ?2, ?3, ?4, ?4, ?5, ?6, ?7, ?8)",
                params![
                    capture_id,
                    self.device_id,
                    idempotency_key,
                    timestamp,
                    encrypted.version,
                    encrypted.nonce,
                    encrypted.ciphertext,
                    DeliveryState::Pending.as_str(),
                ],
            )
            .map_err(|_| {
                StagedAttachmentSaveError::BeforeCommit(CaptureError::StorageUnavailable)
            })?;
        if force_local {
            let changed = transaction
                .execute(
                    "UPDATE capture_destinations SET profile_id = NULL, state = 'protected_local'
                 WHERE capture_id = ?1",
                    [&capture_id],
                )
                .map_err(|_| {
                    StagedAttachmentSaveError::BeforeCommit(CaptureError::StorageUnavailable)
                })?;
            if changed != 1 {
                return Err(StagedAttachmentSaveError::BeforeCommit(
                    CaptureError::StorageUnavailable,
                ));
            }
        }
        if let Some(annotation) = &annotation {
            match annotation.relation() {
                Some(relation) => {
                    validate_capture_relation_reference(&relation, Some(&capture_id)).map_err(
                        |_| {
                            StagedAttachmentSaveError::BeforeCommit(CaptureError::UnreadableCapture)
                        },
                    )?;
                    verify_and_consume_annotation_intent(
                        &transaction,
                        &self.key,
                        &self.device_id,
                        &relation,
                        annotation.mode,
                        &capture_id,
                        timestamp,
                    )
                    .map_err(StagedAttachmentSaveError::BeforeCommit)?;
                }
                None => {
                    insert_annotation_intent(
                        &transaction,
                        &self.key,
                        &capture_id,
                        &annotation.intent_id,
                        annotation.mode,
                        timestamp,
                    )
                    .map_err(StagedAttachmentSaveError::BeforeCommit)?;
                }
            }
        }
        transaction
            .execute(
                "INSERT INTO capture_payload_formats (capture_id, payload_format) VALUES (?1, ?2)",
                params![capture_id, PayloadFormat::EnvelopeV1.as_db_value()],
            )
            .map_err(|_| {
                StagedAttachmentSaveError::BeforeCommit(CaptureError::StorageUnavailable)
            })?;
        for (descriptor, staged) in staged {
            transaction
                .execute(
                    "INSERT INTO capture_attachments (
                    capture_id, attachment_id, storage_name, staged_name, expected_size,
                    sha256, state, created_at_ms, updated_at_ms
                 ) VALUES (?1, ?2, ?3, ?4, ?5, ?6, 'staged', ?7, ?7)",
                    params![
                        capture_id,
                        descriptor.attachment_id,
                        staged.storage_name,
                        staged.staged_name,
                        i64::try_from(staged.expected_size).map_err(|_| {
                            StagedAttachmentSaveError::BeforeCommit(
                                CaptureError::StorageUnavailable,
                            )
                        })?,
                        staged.sha256,
                        timestamp,
                    ],
                )
                .map_err(|_| {
                    StagedAttachmentSaveError::BeforeCommit(CaptureError::StorageUnavailable)
                })?;
        }
        if let Some(mutation) = draft_mutation {
            ordinary_draft_screenshot::apply_mutation(
                &transaction,
                &self.key,
                &self.device_id,
                mutation,
            )
            .map_err(StagedAttachmentSaveError::BeforeCommit)?;
        }
        transaction.commit().map_err(|_| {
            StagedAttachmentSaveError::BeforeCommit(CaptureError::StorageUnavailable)
        })?;

        let receipt = CaptureReceipt {
            capture_id: capture_id.clone(),
            created_at_ms: timestamp,
            delivery_state: DeliveryState::Pending,
            idempotency_key: idempotency_key.clone(),
        };
        for (descriptor, staged) in staged {
            #[cfg(test)]
            if self.test_fail_attachment_publication_once {
                self.test_fail_attachment_publication_once = false;
                return Err(StagedAttachmentSaveError::AfterCommit {
                    error: CaptureError::StorageUnavailable,
                    receipt,
                });
            }
            publish_staged(
                &self.attachment_root,
                &staged.staged_name,
                &staged.storage_name,
            )
            .map_err(|error| StagedAttachmentSaveError::AfterCommit {
                error,
                receipt: receipt.clone(),
            })?;
            let changed = self
                .connection
                .execute(
                    "UPDATE capture_attachments
                 SET state = 'ready', staged_name = NULL, updated_at_ms = ?1
                 WHERE capture_id = ?2 AND attachment_id = ?3 AND storage_name = ?4
                   AND state = 'staged'",
                    params![
                        timestamp,
                        capture_id,
                        descriptor.attachment_id,
                        staged.storage_name
                    ],
                )
                .map_err(|_| StagedAttachmentSaveError::AfterCommit {
                    error: CaptureError::StorageUnavailable,
                    receipt: receipt.clone(),
                })?;
            if changed != 1 {
                return Err(StagedAttachmentSaveError::AfterCommit {
                    error: CaptureError::StorageUnavailable,
                    receipt,
                });
            }
        }
        Ok(receipt)
    }

    /// Replays the existing durable per-attachment staging journal without
    /// opening a new capture or accepting new plaintext. This is deliberately
    /// crate-internal; a webview cannot request an arbitrary repair path.
    pub(crate) fn repair_attachment_publication(&mut self) -> Result<()> {
        #[cfg(test)]
        if self.test_fail_attachment_repair {
            return Err(CaptureError::StorageUnavailable);
        }
        repair_attachment_store(&self.connection, &self.attachment_root)
    }

    #[cfg(test)]
    pub(crate) fn fail_next_attachment_precommit_for_test(&mut self) {
        self.test_fail_attachment_precommit_once = true;
    }

    #[cfg(test)]
    pub(crate) fn fail_next_attachment_publication_for_test(&mut self) {
        self.test_fail_attachment_publication_once = true;
    }

    #[cfg(test)]
    pub(crate) fn fail_attachment_repair_for_test(&mut self, enabled: bool) {
        self.test_fail_attachment_repair = enabled;
    }

    #[cfg(all(test, feature = "desktop-screenshot"))]
    pub(crate) fn fail_attachment_cleanup_for_test(&mut self, times: u8) {
        self.test_fail_attachment_cleanup_remaining = times;
    }

    fn save_new_capture(
        &mut self,
        capture_id: String,
        idempotency_key: String,
        envelope: Vec<u8>,
        enqueue_append: bool,
    ) -> Result<CaptureReceipt> {
        let envelope = self.add_client_name_to_capture(&envelope)?;
        let timestamp = now_ms()?;

        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if let Some(existing) = read_capture_by_idempotency(&transaction, &idempotency_key)? {
            let existing_payload = decrypt_capture_payload(&self.key, &existing)?;
            if existing.payload_format != PayloadFormat::EnvelopeV1
                || (existing_payload.raw_envelope.as_slice() != envelope.as_slice()
                    && !crate::capture::capture_envelopes_match_ignoring_metadata(
                        &existing_payload.raw_envelope,
                        &envelope,
                    )?)
            {
                return Err(CaptureError::IdempotencyCollision);
            }
            return Ok(existing.receipt);
        }
        let encrypted = encrypt_bytes(&self.key, &capture_id, &envelope)?;
        transaction
            .execute(
                "INSERT INTO captures (
                    capture_id, device_id, idempotency_key, created_at_ms, updated_at_ms,
                    payload_version, payload_nonce, payload_ciphertext, delivery_state
                ) VALUES (?1, ?2, ?3, ?4, ?4, ?5, ?6, ?7, ?8)",
                params![
                    capture_id,
                    self.device_id,
                    idempotency_key,
                    timestamp,
                    encrypted.version,
                    encrypted.nonce,
                    encrypted.ciphertext,
                    DeliveryState::Pending.as_str(),
                ],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        transaction
            .execute(
                "INSERT INTO capture_payload_formats (capture_id, payload_format) VALUES (?1, ?2)",
                params![capture_id, PayloadFormat::EnvelopeV1.as_db_value()],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if enqueue_append {
            transaction
                .execute(
                    "INSERT INTO append_intents (capture_id, created_at_ms) VALUES (?1, ?2)",
                    params![capture_id, timestamp],
                )
                .map_err(|_| CaptureError::StorageUnavailable)?;
        }
        // SQLite is configured with WAL + synchronous=FULL. This commit is the point at
        // which the command is permitted to acknowledge a saved capture.
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)?;

        Ok(CaptureReceipt {
            capture_id,
            created_at_ms: timestamp,
            delivery_state: DeliveryState::Pending,
            idempotency_key,
        })
    }

    pub fn list_pending_append_intents(&self) -> Result<Vec<PendingAppendIntent>> {
        let mut statement = self
            .connection
            .prepare(
                "SELECT c.capture_id, c.created_at_ms,
                        CASE WHEN c.last_error_code = 'attachment_bytes_unavailable'
                             THEN 'unsupported_pending' ELSE c.delivery_state END,
                        c.idempotency_key,
                        c.payload_version, c.payload_nonce, c.payload_ciphertext,
                        f.payload_format
                 FROM append_intents AS i
                 JOIN captures AS c ON c.capture_id = i.capture_id
                 LEFT JOIN capture_payload_formats AS f ON f.capture_id = c.capture_id
                 WHERE i.acknowledged_at_ms IS NULL
                   AND c.device_id = ?1
                   AND c.deleted_at_ms IS NULL
                 ORDER BY i.created_at_ms ASC",
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let rows = statement
            .query_map([&self.device_id], |row| {
                Ok(StoredCapture {
                    receipt: receipt_from_row(row)?,
                    payload_version: row.get(4)?,
                    nonce: row.get(5)?,
                    ciphertext: row.get(6)?,
                    payload_format: PayloadFormat::from_db(row.get(7)?).map_err(to_sql_error)?,
                })
            })
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let captures = rows
            .collect::<std::result::Result<Vec<_>, _>>()
            .map_err(|_| CaptureError::UnreadableCapture)?;
        captures
            .into_iter()
            .map(|capture| {
                let payload = decrypt_capture_payload(&self.key, &capture)?;
                if !payload_appends_to_draft(
                    payload.browser_selection.as_ref(),
                    payload.source_observation.as_ref(),
                ) {
                    return Err(CaptureError::UnreadableCapture);
                }
                Ok(PendingAppendIntent {
                    capture_id: capture.receipt.capture_id,
                    text: payload.text,
                })
            })
            .collect()
    }

    pub fn acknowledge_append_intent(&mut self, capture_id: &str) -> Result<()> {
        validate_capture_id(capture_id)?;
        let timestamp = now_ms()?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let changed = transaction
            .execute(
                "UPDATE append_intents
                 SET acknowledged_at_ms = COALESCE(acknowledged_at_ms, ?1)
                 WHERE capture_id = ?2
                   AND EXISTS (
                       SELECT 1 FROM captures
                       WHERE captures.capture_id = append_intents.capture_id
                         AND captures.device_id = ?3
                   )",
                params![timestamp, capture_id, self.device_id],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if changed != 1 {
            return Err(CaptureError::CaptureNotFound);
        }
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)
    }

    pub fn list_capture_receipts(&self, limit: u32) -> Result<Vec<CaptureReceipt>> {
        validate_receipt_limit(limit)?;
        let mut statement = self
            .connection
            .prepare(
                "SELECT capture_id, created_at_ms,
                        CASE WHEN last_error_code = 'attachment_bytes_unavailable'
                             THEN 'unsupported_pending' ELSE delivery_state END,
                        idempotency_key
                 FROM captures
                 WHERE device_id = ?1 AND deleted_at_ms IS NULL
                   AND NOT EXISTS (SELECT 1 FROM ordinary_draft_screenshots AS b WHERE b.capture_id = captures.capture_id)
                 ORDER BY created_at_ms DESC
                 LIMIT ?2",
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let rows = statement
            .query_map(params![self.device_id, i64::from(limit)], receipt_from_row)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        rows.collect::<std::result::Result<Vec<_>, _>>()
            .map_err(|_| CaptureError::UnreadableCapture)
    }

    pub fn get_capture(&self, capture_id: &str) -> Result<DecryptedCapture> {
        validate_capture_id(capture_id)?;
        let stored = self
            .connection
            .query_row(
                "SELECT capture_id, created_at_ms,
                        CASE WHEN last_error_code = 'attachment_bytes_unavailable'
                             THEN 'unsupported_pending' ELSE delivery_state END,
                        idempotency_key,
                        payload_version, payload_nonce, payload_ciphertext,
                        (SELECT payload_format FROM capture_payload_formats WHERE capture_id = captures.capture_id)
                 FROM captures
                 WHERE capture_id = ?1 AND device_id = ?2 AND deleted_at_ms IS NULL",
                params![capture_id, self.device_id],
                |row| {
                    Ok(StoredCapture {
                        receipt: receipt_from_row(row)?,
                        payload_version: row.get(4)?,
                        nonce: row.get(5)?,
                        ciphertext: row.get(6)?,
                        payload_format: PayloadFormat::from_db(row.get(7)?).map_err(to_sql_error)?,
                    })
                },
            )
            .optional()
            .map_err(|_| CaptureError::StorageUnavailable)?
            .ok_or(CaptureError::CaptureNotFound)?;
        let payload = decrypt_capture_payload(&self.key, &stored)?;

        Ok(DecryptedCapture {
            receipt: stored.receipt,
            text: payload.text,
            title: payload.title,
            destination: payload.destination,
            client_name: payload.client_name,
            content_format: payload.content_format,
            browser_selection: payload.browser_selection,
            source_observation: payload.source_observation,
            attachment_capture: payload.attachment_capture,
        })
    }

    /// Read only non-secret pairing information. The refresh credential is
    /// intentionally absent: it is addressed by its keyring account and never
    /// copied into the encrypted spool, UI, logs, recovery archive, or receipt.
    pub fn delivery_metadata(&self) -> Result<Option<DeliveryMetadata>> {
        self.connection
            .query_row(
                "SELECT base_url, refresh_keyring_account, connection_state
                        , pairing_generation, rotation_state
                 FROM delivery_metadata WHERE metadata_id = 1",
                [],
                |row| {
                    let state: String = row.get(2)?;
                    let rotation_state: String = row.get(4)?;
                    Ok(DeliveryMetadata {
                        base_url: row.get(0)?,
                        refresh_keyring_account: row.get(1)?,
                        connection_state: DeliveryConnectionState::parse(&state)
                            .map_err(to_sql_error)?,
                        pairing_generation: row.get(3)?,
                        rotation_in_doubt: match rotation_state.as_str() {
                            "clean" => false,
                            "in_doubt" => true,
                            _ => return Err(to_sql_error(CaptureError::StorageUnavailable)),
                        },
                    })
                },
            )
            .optional()
            .map_err(|_| CaptureError::StorageUnavailable)
    }

    /// Pairing changes this local pointer only after a refresh token was stored
    /// in the OS vault. A replacement targeting another server gets its own
    /// account, so this transaction cannot overwrite the prior working pair.
    pub fn replace_delivery_metadata(
        &mut self,
        base_url: &str,
        refresh_keyring_account: &str,
    ) -> Result<Option<DeliveryMetadata>> {
        validate_delivery_metadata(base_url, refresh_keyring_account)?;
        let timestamp = now_ms()?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let previous = transaction
            .query_row(
                "SELECT base_url, refresh_keyring_account, connection_state,
                        pairing_generation, rotation_state
                 FROM delivery_metadata WHERE metadata_id = 1",
                [],
                |row| {
                    let state: String = row.get(2)?;
                    let rotation_state: String = row.get(4)?;
                    Ok(DeliveryMetadata {
                        base_url: row.get(0)?,
                        refresh_keyring_account: row.get(1)?,
                        connection_state: DeliveryConnectionState::parse(&state)
                            .map_err(to_sql_error)?,
                        pairing_generation: row.get(3)?,
                        rotation_in_doubt: rotation_state == "in_doubt",
                    })
                },
            )
            .optional()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        transaction
            .execute(
                "INSERT INTO delivery_metadata (
                    metadata_id, base_url, refresh_keyring_account, connection_state,
                    last_error_code, updated_at_ms, pairing_generation, rotation_state
                 ) VALUES (1, ?1, ?2, 'paired', NULL, ?3, 1, 'clean')
                 ON CONFLICT(metadata_id) DO UPDATE SET
                    base_url = excluded.base_url,
                    refresh_keyring_account = excluded.refresh_keyring_account,
                    connection_state = 'paired',
                    last_error_code = NULL,
                    updated_at_ms = excluded.updated_at_ms,
                    pairing_generation = delivery_metadata.pairing_generation + 1,
                    rotation_state = 'clean'",
                params![base_url, refresh_keyring_account, timestamp],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        Ok(previous)
    }

    pub fn set_delivery_connection_state(
        &mut self,
        state: DeliveryConnectionState,
        error_code: Option<&str>,
    ) -> Result<()> {
        validate_delivery_error_code(error_code)?;
        let changed = self
            .connection
            .execute(
                "UPDATE delivery_metadata
                 SET connection_state = ?1, last_error_code = ?2, updated_at_ms = ?3
                 WHERE metadata_id = 1",
                params![state.as_str(), error_code, now_ms()?],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if changed != 1 {
            return Err(CaptureError::StorageUnavailable);
        }
        Ok(())
    }

    /// Write this before transmitting a refresh token. A refresh predecessor
    /// can be consumed remotely even when the client loses the response, so a
    /// restart must never automatically try it a second time.
    pub fn mark_refresh_rotation_in_doubt(&mut self, metadata: &DeliveryMetadata) -> Result<()> {
        let changed = self
            .connection
            .execute(
                "UPDATE delivery_metadata
                 SET rotation_state = 'in_doubt', connection_state = 'credential_unavailable',
                     last_error_code = 'refresh_rotation_in_doubt', updated_at_ms = ?1
                 WHERE metadata_id = 1 AND pairing_generation = ?2
                   AND refresh_keyring_account = ?3 AND rotation_state = 'clean'",
                params![
                    now_ms()?,
                    metadata.pairing_generation,
                    metadata.refresh_keyring_account,
                ],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if changed != 1 {
            return Err(CaptureError::DeliveryCredentialUnavailable);
        }
        Ok(())
    }

    /// This is the second half of the refresh durability boundary. It succeeds
    /// only for the same active pairing generation that was marked in doubt.
    pub fn complete_refresh_rotation(&mut self, metadata: &DeliveryMetadata) -> Result<()> {
        let changed = self
            .connection
            .execute(
                "UPDATE delivery_metadata
                 SET rotation_state = 'clean', connection_state = 'paired',
                     last_error_code = NULL, updated_at_ms = ?1
                 WHERE metadata_id = 1 AND pairing_generation = ?2
                   AND refresh_keyring_account = ?3 AND rotation_state = 'in_doubt'",
                params![
                    now_ms()?,
                    metadata.pairing_generation,
                    metadata.refresh_keyring_account,
                ],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if changed != 1 {
            return Err(CaptureError::DeliveryCredentialUnavailable);
        }
        Ok(())
    }

    pub fn delivery_status(&self) -> Result<DeliveryStatus> {
        let metadata = self.delivery_metadata()?;
        let pending_count: u32 = self
            .connection
            .query_row(
                "SELECT COUNT(*) FROM captures
                 WHERE device_id = ?1 AND deleted_at_ms IS NULL
                   AND NOT EXISTS (SELECT 1 FROM ordinary_draft_screenshots AS b WHERE b.capture_id = captures.capture_id)
                   AND delivery_state != 'sent'
                   AND (last_error_code IS NULL OR last_error_code != ?2)",
                params![self.device_id, UNSUPPORTED_ATTACHMENT_ERROR],
                |row| row.get(0),
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let unsupported_count: u32 = self
            .connection
            .query_row(
                "SELECT COUNT(*) FROM captures
                 WHERE device_id = ?1 AND deleted_at_ms IS NULL
                   AND NOT EXISTS (SELECT 1 FROM ordinary_draft_screenshots AS b WHERE b.capture_id = captures.capture_id)
                   AND last_error_code = ?2",
                params![self.device_id, UNSUPPORTED_ATTACHMENT_ERROR],
                |row| row.get(0),
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let next_retry_at_ms = self
            .connection
            .query_row(
                "SELECT MIN(next_attempt_at_ms) FROM captures
                 WHERE device_id = ?1 AND deleted_at_ms IS NULL
                   AND NOT EXISTS (SELECT 1 FROM ordinary_draft_screenshots AS b WHERE b.capture_id = captures.capture_id)
                   AND delivery_state != 'sent' AND next_attempt_at_ms IS NOT NULL",
                [&self.device_id],
                |row| row.get(0),
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let (state, base_url) = match metadata {
            Some(metadata) => (
                if metadata.rotation_in_doubt {
                    DeliveryConnectionState::CredentialUnavailable
                        .as_str()
                        .to_owned()
                } else {
                    metadata.connection_state.as_str().to_owned()
                },
                Some(metadata.base_url),
            ),
            None => ("unpaired".to_owned(), None),
        };
        Ok(DeliveryStatus {
            state,
            base_url,
            pending_count,
            unsupported_count,
            next_retry_at_ms,
        })
    }

    /// Claim a single immutable capture for serial delivery. SQLite's immediate
    /// transaction is the lease: all network work follows after the transaction
    /// commits, and startup returns an interrupted lease to pending.
    pub fn claim_due_delivery(&mut self) -> Result<Option<PendingDelivery>> {
        let timestamp = now_ms()?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        // Bound this pass to the candidates visible under the serial lease.
        // Quarantining one corrupt row must not strand a valid later capture.
        let candidate_count: i64 = transaction
            .query_row(
                "SELECT COUNT(*) FROM captures AS c
                 WHERE c.device_id = ?1 AND c.deleted_at_ms IS NULL
                   AND c.delivery_state IN ('pending', 'failed')
                   AND NOT EXISTS (SELECT 1 FROM ordinary_draft_screenshots AS b WHERE b.capture_id = c.capture_id)
                   AND (c.next_attempt_at_ms IS NULL OR c.next_attempt_at_ms <= ?2)
                   AND (c.last_error_code IS NULL OR c.last_error_code NOT IN (?3, ?4))
                   AND NOT EXISTS (
                       SELECT 1 FROM capture_attachments AS a
                       WHERE a.capture_id = c.capture_id AND a.state != 'ready'
                   )",
                params![
                    self.device_id,
                    timestamp,
                    UNSUPPORTED_ATTACHMENT_ERROR,
                    LOCAL_CAPTURE_UNREADABLE_ERROR,
                ],
                |row| row.get(0),
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        for _ in 0..candidate_count {
            let stored = transaction
                .query_row(
                    "SELECT c.capture_id, c.created_at_ms,
                        CASE WHEN c.last_error_code = ?1 THEN 'unsupported_pending'
                             ELSE c.delivery_state END,
                        c.idempotency_key, c.payload_version, c.payload_nonce,
                        c.payload_ciphertext, f.payload_format, c.attempt_count
                 FROM captures AS c
                 LEFT JOIN capture_payload_formats AS f ON f.capture_id = c.capture_id
                 WHERE c.device_id = ?2 AND c.deleted_at_ms IS NULL
                   AND c.delivery_state IN ('pending', 'failed')
                   AND NOT EXISTS (SELECT 1 FROM ordinary_draft_screenshots AS b WHERE b.capture_id = c.capture_id)
                   AND (c.next_attempt_at_ms IS NULL OR c.next_attempt_at_ms <= ?3)
                   AND (c.last_error_code IS NULL OR c.last_error_code NOT IN (?1, ?4))
                   AND NOT EXISTS (
                       SELECT 1 FROM capture_attachments AS a
                       WHERE a.capture_id = c.capture_id AND a.state != 'ready'
                   )
                 ORDER BY c.created_at_ms ASC, c.capture_id ASC
                 LIMIT 1",
                    params![
                        UNSUPPORTED_ATTACHMENT_ERROR,
                        self.device_id,
                        timestamp,
                        LOCAL_CAPTURE_UNREADABLE_ERROR,
                    ],
                    |row| {
                        Ok((
                            StoredCapture {
                                receipt: receipt_from_row(row)?,
                                payload_version: row.get(4)?,
                                nonce: row.get(5)?,
                                ciphertext: row.get(6)?,
                                payload_format: PayloadFormat::from_db(row.get(7)?)
                                    .map_err(to_sql_error)?,
                            },
                            row.get(8)?,
                        ))
                    },
                )
                .optional()
                .map_err(|_| CaptureError::StorageUnavailable)?;
            let Some((stored, attempt_count)) = stored else {
                break;
            };
            // The key has already authenticated the spool canary during open.
            // Only record-local authentication/validation errors are quarantined;
            // storage and other global failures roll back this entire claim pass.
            let payload = match decrypt_capture_payload(&self.key, &stored) {
                Ok(payload) => payload,
                Err(
                    CaptureError::UnreadableCapture
                    | CaptureError::CaptureTooLarge
                    | CaptureError::EmptyCapture
                    | CaptureError::InvalidCaptureId
                    | CaptureError::InvalidBrowserCapture
                    | CaptureError::InvalidSourceObservation,
                ) => {
                    transaction
                        .execute(
                            "UPDATE captures
                         SET delivery_state = 'failed', next_attempt_at_ms = NULL,
                             last_error_code = ?1, updated_at_ms = ?2
                         WHERE capture_id = ?3 AND device_id = ?4",
                            params![
                                LOCAL_CAPTURE_UNREADABLE_ERROR,
                                timestamp,
                                stored.receipt.capture_id,
                                self.device_id,
                            ],
                        )
                        .map_err(|_| CaptureError::StorageUnavailable)?;
                    continue;
                }
                Err(error) => return Err(error),
            };
            let updated = transaction
                .execute(
                    "UPDATE captures SET delivery_state = 'sending', updated_at_ms = ?1
                 WHERE capture_id = ?2 AND device_id = ?3
                   AND delivery_state IN ('pending', 'failed')",
                    params![timestamp, stored.receipt.capture_id, self.device_id],
                )
                .map_err(|_| CaptureError::StorageUnavailable)?;
            if updated != 1 {
                return Err(CaptureError::StorageUnavailable);
            }
            transaction
                .commit()
                .map_err(|_| CaptureError::StorageUnavailable)?;
            return Ok(Some(PendingDelivery {
                capture: DecryptedCapture {
                    receipt: stored.receipt,
                    text: payload.text,
                    title: payload.title,
                    destination: payload.destination,
                    client_name: payload.client_name,
                    content_format: payload.content_format,
                    browser_selection: payload.browser_selection,
                    source_observation: payload.source_observation,
                    attachment_capture: payload.attachment_capture,
                },
                attempt_count,
            }));
        }
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        Ok(None)
    }

    /// Relation delivery is deliberately a separate lease from capture
    /// delivery. It cannot run until both immutable capture receipts are
    /// server-committed, and startup turns an interrupted relation lease back
    /// into a replay-safe pending row under its stable relation ID.
    pub fn claim_due_relation_delivery(&mut self) -> Result<Option<PendingRelationDelivery>> {
        let timestamp = now_ms()?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let relation = transaction
            .query_row(
                "SELECT r.relation_id, r.parent_capture_id, r.child_capture_id, r.kind,
                        r.attempt_count
                 FROM capture_relations AS r
                 JOIN captures AS parent ON parent.capture_id = r.parent_capture_id
                 JOIN captures AS child ON child.capture_id = r.child_capture_id
                 WHERE r.delivery_state IN ('pending', 'failed')
                   AND (r.next_attempt_at_ms IS NULL OR r.next_attempt_at_ms <= ?1)
                   AND parent.device_id = ?2 AND child.device_id = ?2
                   AND parent.deleted_at_ms IS NULL AND child.deleted_at_ms IS NULL
                   AND parent.delivery_state = 'sent' AND child.delivery_state = 'sent'
                   AND parent.server_capture_id IS NOT NULL AND child.server_capture_id IS NOT NULL
                 ORDER BY r.created_at_ms ASC, r.relation_id ASC
                 LIMIT 1",
                params![timestamp, self.device_id],
                |row| {
                    Ok((
                        row.get::<_, String>(0)?,
                        row.get::<_, String>(1)?,
                        row.get::<_, String>(2)?,
                        row.get::<_, String>(3)?,
                        row.get::<_, i64>(4)?,
                    ))
                },
            )
            .optional()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let Some((relation_id, parent_capture_id, child_capture_id, kind, attempt_count)) =
            relation
        else {
            transaction
                .commit()
                .map_err(|_| CaptureError::StorageUnavailable)?;
            return Ok(None);
        };
        validate_capture_id(&relation_id)?;
        validate_capture_id(&parent_capture_id)?;
        validate_capture_id(&child_capture_id)?;
        let kind = match kind.as_str() {
            "annotation" => CaptureRelationKind::Annotation,
            _ => return Err(CaptureError::UnreadableCapture),
        };
        let attempt_count =
            u32::try_from(attempt_count).map_err(|_| CaptureError::UnreadableCapture)?;
        let changed = transaction
            .execute(
                "UPDATE capture_relations SET delivery_state = 'sending', updated_at_ms = ?1
                 WHERE relation_id = ?2 AND delivery_state IN ('pending', 'failed')",
                params![timestamp, relation_id],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if changed != 1 {
            return Err(CaptureError::StorageUnavailable);
        }
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        Ok(Some(PendingRelationDelivery {
            relation_id,
            parent_capture_id,
            child_capture_id,
            kind,
            attempt_count,
        }))
    }

    pub fn record_delivery_created(
        &mut self,
        capture_id: &str,
        server_capture_id: &str,
        server_status: &str,
    ) -> Result<()> {
        self.record_delivery_receipt(capture_id, "created", server_capture_id, server_status)
    }

    fn record_delivery_receipt(
        &mut self,
        capture_id: &str,
        step: &str,
        server_capture_id: &str,
        server_status: &str,
    ) -> Result<()> {
        validate_capture_id(capture_id)?;
        validate_capture_id(server_capture_id)?;
        validate_delivery_receipt_status(server_status)?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        ordinary_draft_screenshot::require_unbound(&transaction, capture_id)?;
        insert_delivery_receipt(
            &transaction,
            capture_id,
            step,
            server_capture_id,
            server_status,
            now_ms()?,
        )?;
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)
    }

    pub fn mark_delivery_committed(
        &mut self,
        capture_id: &str,
        server_capture_id: &str,
        server_status: &str,
        reconciled: bool,
    ) -> Result<()> {
        validate_capture_id(capture_id)?;
        validate_capture_id(server_capture_id)?;
        validate_delivery_receipt_status(server_status)?;
        let timestamp = now_ms()?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        ordinary_draft_screenshot::require_unbound(&transaction, capture_id)?;
        insert_delivery_receipt(
            &transaction,
            capture_id,
            "committed",
            server_capture_id,
            server_status,
            timestamp,
        )?;
        if reconciled {
            insert_delivery_receipt(
                &transaction,
                capture_id,
                "reconciled",
                server_capture_id,
                server_status,
                timestamp,
            )?;
        }
        let updated = transaction
            .execute(
                "UPDATE captures
                 SET delivery_state = 'sent', server_capture_id = ?1,
                     acknowledged_at_ms = ?2, next_attempt_at_ms = NULL,
                     last_error_code = NULL, updated_at_ms = ?2
                 WHERE capture_id = ?3 AND device_id = ?4 AND deleted_at_ms IS NULL",
                params![server_capture_id, timestamp, capture_id, self.device_id],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if updated != 1 {
            return Err(CaptureError::CaptureNotFound);
        }
        transaction
            .execute(
                "UPDATE capture_attachments
                 SET state = 'acknowledged', updated_at_ms = ?1
                 WHERE capture_id = ?2 AND state = 'ready'",
                params![timestamp, capture_id],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        // Server acknowledgement is deliberately *not* the local destructive
        // boundary. Attachments remain encrypted while their capture is
        // non-deleted, so an offline logical recovery export can include the
        // original evidence. Exact per-attachment receipts still prevent a
        // later delivery retry from uploading these bytes again.
        Ok(())
    }

    pub fn mark_relation_delivery_committed(
        &mut self,
        relation_id: &str,
        server_relation_id: &str,
        server_status: &str,
        reconciled: bool,
    ) -> Result<()> {
        validate_capture_id(relation_id)?;
        validate_capture_id(server_relation_id)?;
        if !matches!(server_status, "created" | "existing") {
            return Err(CaptureError::UnreadableCapture);
        }
        let timestamp = now_ms()?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        insert_capture_relation_delivery_receipt(
            &transaction,
            relation_id,
            "committed",
            server_relation_id,
            server_status,
            timestamp,
        )?;
        if reconciled {
            insert_capture_relation_delivery_receipt(
                &transaction,
                relation_id,
                "reconciled",
                server_relation_id,
                server_status,
                timestamp,
            )?;
        }
        let changed = transaction
            .execute(
                "UPDATE capture_relations
                 SET delivery_state = 'sent', server_relation_id = ?1,
                     acknowledged_at_ms = ?2, next_attempt_at_ms = NULL,
                     last_error_code = NULL, updated_at_ms = ?2
                 WHERE relation_id = ?3 AND delivery_state = 'sending'",
                params![server_relation_id, timestamp, relation_id],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if changed != 1 {
            return Err(CaptureError::CaptureNotFound);
        }
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)
    }

    fn cleanup_acknowledged_attachments(&mut self, capture_id: &str) -> Result<()> {
        #[cfg(all(test, feature = "desktop-screenshot"))]
        if self.test_fail_attachment_cleanup_remaining > 0 {
            self.test_fail_attachment_cleanup_remaining -= 1;
            return Err(CaptureError::StorageUnavailable);
        }
        let mut statement = self
            .connection
            .prepare(
                "SELECT storage_name, staged_name FROM capture_attachments
                 WHERE capture_id = ?1 AND state = 'acknowledged'",
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let names = statement
            .query_map([capture_id], |row| {
                Ok((row.get::<_, String>(0)?, row.get::<_, Option<String>>(1)?))
            })
            .map_err(|_| CaptureError::StorageUnavailable)?
            .collect::<std::result::Result<Vec<_>, _>>()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        drop(statement);
        for (storage_name, staged_name) in &names {
            remove_blob(&self.attachment_root, storage_name)?;
            if let Some(staged_name) = staged_name {
                remove_staged(&self.attachment_root, staged_name)?;
            }
        }
        // Keep the opaque row and its immutable delivery receipts.  The blob
        // is the only user material and is removed strictly after the durable
        // acknowledgement boundary; retaining metadata makes post-restart
        // reconciliation auditable without resurrecting attachment bytes.
        Ok(())
    }

    pub fn defer_delivery_retry(
        &mut self,
        capture_id: &str,
        next_attempt_at_ms: i64,
        error_code: &str,
    ) -> Result<()> {
        validate_capture_id(capture_id)?;
        ordinary_draft_screenshot::require_unbound(&self.connection, capture_id)?;
        validate_delivery_error_code(Some(error_code))?;
        let timestamp = now_ms()?;
        let updated = self
            .connection
            .execute(
                "UPDATE captures
                 SET delivery_state = 'pending', attempt_count = attempt_count + 1,
                     next_attempt_at_ms = ?1, last_error_code = ?2, updated_at_ms = ?3
                 WHERE capture_id = ?4 AND device_id = ?5
                   AND deleted_at_ms IS NULL AND delivery_state = 'sending'",
                params![
                    next_attempt_at_ms,
                    error_code,
                    timestamp,
                    capture_id,
                    self.device_id
                ],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if updated != 1 {
            return Err(CaptureError::CaptureNotFound);
        }
        Ok(())
    }

    pub fn mark_delivery_unsupported_pending(&mut self, capture_id: &str) -> Result<()> {
        validate_capture_id(capture_id)?;
        ordinary_draft_screenshot::require_unbound(&self.connection, capture_id)?;
        let updated = self
            .connection
            .execute(
                "UPDATE captures
                 SET delivery_state = 'failed', next_attempt_at_ms = NULL,
                     last_error_code = ?1, updated_at_ms = ?2
                 WHERE capture_id = ?3 AND device_id = ?4 AND deleted_at_ms IS NULL",
                params![
                    UNSUPPORTED_ATTACHMENT_ERROR,
                    now_ms()?,
                    capture_id,
                    self.device_id
                ],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if updated != 1 {
            return Err(CaptureError::CaptureNotFound);
        }
        Ok(())
    }

    /// Open one exact local encrypted blob only after the encrypted envelope
    /// descriptor agrees with the minimal operational row.  The reader owns no
    /// SQLite borrow, so delivery can stream it without an open transaction.
    pub fn attachment_upload(
        &self,
        capture_id: &str,
        descriptor: AttachmentDescriptor,
    ) -> Result<AttachmentUpload> {
        validate_capture_id(capture_id)?;
        validate_attachment_descriptor(&descriptor)?;
        let (storage_name, expected_size, sha256, state): (String, i64, String, String) = self
            .connection
            .query_row(
                "SELECT storage_name, expected_size, sha256, state
                 FROM capture_attachments
                 WHERE capture_id = ?1 AND attachment_id = ?2",
                params![capture_id, descriptor.attachment_id],
                |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?, row.get(3)?)),
            )
            .map_err(|_| CaptureError::UnreadableCapture)?;
        if state != "ready"
            || u64::try_from(expected_size).ok() != Some(descriptor.expected_size)
            || sha256 != descriptor.sha256
        {
            return Err(CaptureError::UnreadableCapture);
        }
        // A first bounded streaming pass authenticates every chunk and the
        // descriptor digest before network authority sees this attachment.
        // Reopen afterwards for the raw Content-Length upload; the v1 max is
        // never buffered in memory.
        let mut verification_reader = open_reader(
            &self.attachment_root,
            &self.key,
            capture_id,
            descriptor.clone(),
            &storage_name,
        )?;
        let mut discard = [0_u8; 8192];
        while verification_reader
            .read(&mut discard)
            .map_err(|_| CaptureError::UnreadableCapture)?
            != 0
        {}
        let reader = open_reader(
            &self.attachment_root,
            &self.key,
            capture_id,
            descriptor.clone(),
            &storage_name,
        )?;
        Ok(AttachmentUpload { descriptor, reader })
    }

    pub fn attachment_was_uploaded(&self, capture_id: &str, attachment_id: &str) -> Result<bool> {
        validate_capture_id(capture_id)?;
        validate_capture_id(attachment_id)?;
        self.connection
            .query_row(
                "SELECT EXISTS(
                     SELECT 1 FROM capture_attachment_delivery_receipts
                     WHERE capture_id = ?1 AND attachment_id = ?2 AND step = 'uploaded'
                 )",
                params![capture_id, attachment_id],
                |row| row.get(0),
            )
            .map_err(|_| CaptureError::StorageUnavailable)
    }

    pub fn record_attachment_uploaded(
        &mut self,
        capture_id: &str,
        attachment_id: &str,
        reconciled: bool,
    ) -> Result<()> {
        validate_capture_id(capture_id)?;
        validate_capture_id(attachment_id)?;
        let timestamp = now_ms()?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        ordinary_draft_screenshot::require_unbound(&transaction, capture_id)?;
        insert_attachment_delivery_receipt(
            &transaction,
            capture_id,
            attachment_id,
            "uploaded",
            "verified",
            timestamp,
        )?;
        if reconciled {
            insert_attachment_delivery_receipt(
                &transaction,
                capture_id,
                attachment_id,
                "reconciled",
                "verified",
                timestamp,
            )?;
        }
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)
    }

    pub fn retry_pending_delivery_now(&mut self) -> Result<()> {
        let timestamp = now_ms()?;
        self.connection
            .execute(
                "UPDATE captures
                 SET delivery_state = 'pending', next_attempt_at_ms = ?1,
                     last_error_code = NULL, updated_at_ms = ?1
                 WHERE device_id = ?2 AND deleted_at_ms IS NULL
                   AND delivery_state != 'sent'
                   AND (last_error_code IS NULL OR last_error_code NOT IN (?3, ?4))",
                params![
                    timestamp,
                    self.device_id,
                    UNSUPPORTED_ATTACHMENT_ERROR,
                    LOCAL_CAPTURE_UNREADABLE_ERROR,
                ],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        self.connection
            .execute(
                "UPDATE capture_relations
                 SET delivery_state = 'pending', next_attempt_at_ms = ?1,
                     last_error_code = NULL, updated_at_ms = ?1
                 WHERE delivery_state != 'sent'",
                [timestamp],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        Ok(())
    }

    pub fn defer_relation_delivery_retry(
        &mut self,
        relation_id: &str,
        retry_at_ms: i64,
        error_code: &str,
    ) -> Result<()> {
        validate_capture_id(relation_id)?;
        if error_code.len() > MAX_DELIVERY_ERROR_CODE_BYTES || error_code.is_empty() {
            return Err(CaptureError::StorageUnavailable);
        }
        let changed = self
            .connection
            .execute(
                "UPDATE capture_relations
                 SET delivery_state = 'failed', attempt_count = attempt_count + 1,
                     next_attempt_at_ms = ?1, last_error_code = ?2, updated_at_ms = ?3
                 WHERE relation_id = ?4 AND delivery_state = 'sending'",
                params![retry_at_ms, error_code, now_ms()?, relation_id],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if changed != 1 {
            return Err(CaptureError::CaptureNotFound);
        }
        Ok(())
    }

    pub fn delete_capture(&mut self, capture_id: &str) -> Result<DeleteReceipt> {
        validate_capture_id(capture_id)?;
        let deleted_at_ms = now_ms()?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        ordinary_draft_screenshot::require_unbound(&transaction, capture_id)?;
        // Annotation relations are immutable evidence edges. A parent
        // screenshot remains the only stable context for a non-deleted child,
        // so refuse this destructive operation before tombstoning any row.
        // The error deliberately reveals no IDs, titles, or captured content.
        let has_related_annotation: bool = transaction
            .query_row(
                "SELECT EXISTS(
                    SELECT 1
                    FROM capture_relations AS relation
                    JOIN captures AS child ON child.capture_id = relation.child_capture_id
                    WHERE relation.parent_capture_id = ?1
                      AND child.deleted_at_ms IS NULL
                    UNION ALL
                    SELECT 1
                    FROM pending_annotation_intents AS intent
                    WHERE intent.parent_capture_id = ?1
                      AND intent.consumed_at_ms IS NULL
                      AND intent.discarded_at_ms IS NULL
                 )",
                [capture_id],
                |row| row.get(0),
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if has_related_annotation {
            return Err(CaptureError::CaptureHasRelatedAnnotation);
        }
        let updated = transaction
            .execute(
                "UPDATE captures
                 SET deleted_at_ms = ?1, updated_at_ms = ?1
                 WHERE capture_id = ?2 AND device_id = ?3 AND deleted_at_ms IS NULL
                   AND delivery_state != 'sending'",
                params![deleted_at_ms, capture_id, self.device_id],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if updated != 1 {
            let state: Option<String> = transaction
                .query_row(
                    "SELECT delivery_state FROM captures
                     WHERE capture_id = ?1 AND device_id = ?2 AND deleted_at_ms IS NULL",
                    params![capture_id, self.device_id],
                    |row| row.get(0),
                )
                .optional()
                .map_err(|_| CaptureError::StorageUnavailable)?;
            return match state.as_deref() {
                Some("sending") => Err(CaptureError::CaptureDeliveryInProgress),
                _ => Err(CaptureError::CaptureNotFound),
            };
        }
        // Explicit user deletion is the local destructive boundary. It marks
        // every owned encrypted blob acknowledged in the same tombstone
        // transaction, then removes only those names after commit. Server ack
        // alone intentionally retains material for logical recovery export.
        transaction
            .execute(
                "UPDATE capture_attachments
                 SET state = 'acknowledged', updated_at_ms = ?1
                 WHERE capture_id = ?2 AND state IN ('staged', 'ready')",
                params![deleted_at_ms, capture_id],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        self.cleanup_acknowledged_attachments(capture_id)?;

        Ok(DeleteReceipt {
            capture_id: capture_id.to_owned(),
            deleted_at_ms,
        })
    }

    /// Exports only logical, non-deleted captures. The archive never includes the
    /// database pages or this spool's OS-vault key. Attachment plaintext is
    /// held only inside the password-encrypted archive payload; source blobs
    /// remain private encrypted files throughout.
    pub fn export_recovery_archive(&self, destination: &Path, passphrase: &str) -> Result<u32> {
        // A single read transaction pins the SQLite snapshot for both passes.
        // Attachment files are separately authenticated when opened in pass
        // two, so a concurrent deletion/substitution fails closed rather than
        // producing a hybrid database/blob archive.
        let transaction = self
            .connection
            .unchecked_transaction()
            .map_err(|_| CaptureError::RecoveryUnavailable)?;

        // Pass one is intentionally streaming: it decrypts one bounded capture
        // envelope, updates exact v4 framing/identity accounting, and drops the
        // plaintext before the next row. No attachment reader can be opened on
        // this path.
        let mut preflight = ArchiveV4LogicalSizeAccumulator::new();
        self.visit_recovery_export_captures(&transaction, |capture| {
            #[cfg(test)]
            let _capture_guard = RecoveryExportPreflightCaptureGuard::enter();
            let logical = ArchiveV4LogicalRecord {
                capture_id: &capture.capture_id,
                created_at_ms: capture.created_at_ms,
                updated_at_ms: capture.updated_at_ms,
                idempotency_key: &capture.idempotency_key,
                payload: &capture.payload,
                attachments: &capture.attachments,
                annotation_intent: capture.annotation_intent.as_ref(),
            };
            preflight
                .push(&logical)
                .map_err(|_| CaptureError::RecoveryUnavailable)
        })?;
        let _exact_plaintext_size = preflight
            .finish()
            .map_err(|_| CaptureError::RecoveryUnavailable)?;

        // Only a complete, bounded preflight may materialize the capture set
        // and decrypt attachment bodies for the archive serializer.
        let mut archived = Vec::new();
        self.visit_recovery_export_captures(&transaction, |mut capture| {
            let descriptors = capture
                .attachments
                .iter()
                .map(|attachment| attachment.descriptor.clone())
                .collect::<Vec<_>>();
            capture.attachments =
                self.export_archived_attachments(&transaction, &capture.capture_id, &descriptors)?;
            archived.push(capture);
            Ok(())
        })?;
        transaction
            .commit()
            .map_err(|_| CaptureError::RecoveryUnavailable)?;
        write_recovery_archive(destination, archived, passphrase)
    }

    /// Visits exactly the logical captures in the caller's SQLite snapshot.
    /// The callback owns one decrypted capture at a time; it must not retain
    /// it during preflight.
    fn visit_recovery_export_captures<F>(&self, connection: &Connection, visit: F) -> Result<()>
    where
        F: FnMut(ArchivedCapture) -> Result<()>,
    {
        self.visit_recovery_export_capture(connection, None, visit)
    }

    fn visit_recovery_export_capture<F>(
        &self,
        connection: &Connection,
        capture_id: Option<&str>,
        mut visit: F,
    ) -> Result<()>
    where
        F: FnMut(ArchivedCapture) -> Result<()>,
    {
        let sql = format!(
            "SELECT c.capture_id, c.created_at_ms, c.updated_at_ms, c.idempotency_key,
                        c.payload_version, c.payload_nonce, c.payload_ciphertext,
                        f.payload_format, i.acknowledged_at_ms,
                        a.intent_id, a.mode, a.draft_version, a.draft_nonce,
                        a.draft_ciphertext, a.created_at_ms, a.updated_at_ms
                 FROM captures AS c
                 LEFT JOIN capture_payload_formats AS f ON f.capture_id = c.capture_id
                 LEFT JOIN append_intents AS i ON i.capture_id = c.capture_id
                 LEFT JOIN pending_annotation_intents AS a
                    ON a.parent_capture_id = c.capture_id
                   AND a.consumed_at_ms IS NULL AND a.discarded_at_ms IS NULL
                 WHERE c.deleted_at_ms IS NULL {}
                 ORDER BY c.capture_id ASC",
            if capture_id.is_some() {
                "AND c.capture_id = ?1"
            } else {
                ""
            },
        );
        let mut statement = connection
            .prepare(&sql)
            .map_err(|_| CaptureError::RecoveryUnavailable)?;
        let rows = statement
            .query_map(rusqlite::params_from_iter(capture_id), |row| {
                Ok((
                    row.get::<_, String>(0)?,
                    row.get::<_, i64>(1)?,
                    row.get::<_, i64>(2)?,
                    row.get::<_, String>(3)?,
                    row.get::<_, i64>(4)?,
                    row.get::<_, Vec<u8>>(5)?,
                    row.get::<_, Vec<u8>>(6)?,
                    row.get::<_, Option<String>>(7)?,
                    row.get::<_, Option<i64>>(8)?,
                    row.get::<_, Option<String>>(9)?,
                    row.get::<_, Option<String>>(10)?,
                    row.get::<_, Option<i64>>(11)?,
                    row.get::<_, Option<Vec<u8>>>(12)?,
                    row.get::<_, Option<Vec<u8>>>(13)?,
                    row.get::<_, Option<i64>>(14)?,
                    row.get::<_, Option<i64>>(15)?,
                ))
            })
            .map_err(|_| CaptureError::RecoveryUnavailable)?;
        for row in rows {
            let (
                capture_id,
                created_at_ms,
                updated_at_ms,
                idempotency_key,
                payload_version,
                nonce,
                ciphertext,
                payload_format,
                append_acknowledged_at_ms,
                annotation_intent_id,
                annotation_mode,
                annotation_draft_version,
                annotation_draft_nonce,
                annotation_draft_ciphertext,
                annotation_created_at_ms,
                annotation_updated_at_ms,
            ) = row.map_err(|_| CaptureError::RecoveryUnavailable)?;
            let stored = StoredCapture {
                receipt: CaptureReceipt {
                    capture_id,
                    created_at_ms,
                    delivery_state: DeliveryState::Pending,
                    idempotency_key,
                },
                payload_version,
                nonce,
                ciphertext,
                payload_format: PayloadFormat::from_db(payload_format)
                    .map_err(|_| CaptureError::RecoveryUnavailable)?,
            };
            let payload = decrypt_capture_payload(&self.key, &stored)
                .map_err(|_| CaptureError::RecoveryUnavailable)?;
            let append_intent = if payload_appends_to_draft(
                payload.browser_selection.as_ref(),
                payload.source_observation.as_ref(),
            ) {
                match append_acknowledged_at_ms {
                    Some(_) => crate::recovery::ArchivedAppendIntent::Acknowledged,
                    None => crate::recovery::ArchivedAppendIntent::Pending,
                }
            } else {
                crate::recovery::ArchivedAppendIntent::None
            };
            let attachments = payload
                .attachment_capture
                .as_ref()
                .map(|attachment_capture| {
                    attachment_capture
                        .attachments
                        .iter()
                        .cloned()
                        .map(|descriptor| ArchivedAttachment {
                            descriptor,
                            bytes: Zeroizing::new(Vec::new()),
                        })
                        .collect()
                })
                .unwrap_or_default();
            let annotation_intent = match (
                annotation_intent_id,
                annotation_mode,
                annotation_draft_version,
                annotation_draft_nonce,
                annotation_draft_ciphertext,
                annotation_created_at_ms,
                annotation_updated_at_ms,
            ) {
                (None, None, None, None, None, None, None) => None,
                (
                    Some(intent_id),
                    Some(mode),
                    draft_version,
                    draft_nonce,
                    draft_ciphertext,
                    Some(intent_created_at_ms),
                    Some(intent_updated_at_ms),
                ) => {
                    validate_capture_id(&stored.receipt.capture_id)
                        .map_err(|_| CaptureError::RecoveryUnavailable)?;
                    validate_capture_id(&intent_id)
                        .map_err(|_| CaptureError::RecoveryUnavailable)?;
                    let mode = AnnotationIntentMode::parse(&mode)
                        .map_err(|_| CaptureError::RecoveryUnavailable)?;
                    let draft = match (mode, draft_version, draft_nonce, draft_ciphertext) {
                        (
                            AnnotationIntentMode::Write,
                            Some(version),
                            Some(nonce),
                            Some(ciphertext),
                        ) => Some(Zeroizing::new(
                            decrypt_text(
                                &self.key,
                                &annotation_intent_aad(&intent_id),
                                version,
                                &nonce,
                                &ciphertext,
                            )
                            .map_err(|_| CaptureError::RecoveryUnavailable)?,
                        )),
                        (AnnotationIntentMode::Speak, None, None, None) => None,
                        _ => return Err(CaptureError::RecoveryUnavailable),
                    };
                    Some(ArchivedAnnotationIntent {
                        parent_capture_id: stored.receipt.capture_id.clone(),
                        intent_id,
                        mode: match mode {
                            AnnotationIntentMode::Write => ArchivedAnnotationIntentMode::Write,
                            AnnotationIntentMode::Speak => ArchivedAnnotationIntentMode::Speak,
                        },
                        created_at_ms: intent_created_at_ms,
                        updated_at_ms: intent_updated_at_ms,
                        draft,
                    })
                }
                _ => return Err(CaptureError::RecoveryUnavailable),
            };
            visit(ArchivedCapture {
                capture_id: stored.receipt.capture_id,
                created_at_ms,
                updated_at_ms,
                idempotency_key: Zeroizing::new(stored.receipt.idempotency_key),
                text: Zeroizing::new(payload.text),
                payload: payload.raw_envelope,
                payload_format: stored.payload_format,
                append_intent,
                legacy_archive_v1: false,
                attachments,
                annotation_intent,
            })?;
        }
        Ok(())
    }

    fn export_archived_attachments(
        &self,
        connection: &Connection,
        capture_id: &str,
        attachment_descriptors: &[AttachmentDescriptor],
    ) -> Result<Vec<ArchivedAttachment>> {
        let row_count = connection
            .query_row(
                "SELECT COUNT(*) FROM capture_attachments WHERE capture_id = ?1",
                [capture_id],
                |row| row.get::<_, i64>(0),
            )
            .map_err(|_| CaptureError::RecoveryUnavailable)
            .and_then(|count| {
                usize::try_from(count).map_err(|_| CaptureError::RecoveryUnavailable)
            })?;
        if row_count != attachment_descriptors.len() {
            return Err(CaptureError::RecoveryUnavailable);
        }
        let mut archived = Vec::with_capacity(attachment_descriptors.len());
        for descriptor in attachment_descriptors {
            validate_attachment_descriptor(descriptor)
                .map_err(|_| CaptureError::RecoveryUnavailable)?;
            let (storage_name, expected_size, sha256, state): (String, i64, String, String) =
                connection
                    .query_row(
                        "SELECT storage_name, expected_size, sha256, state
                     FROM capture_attachments
                     WHERE capture_id = ?1 AND attachment_id = ?2",
                        params![capture_id, descriptor.attachment_id],
                        |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?, row.get(3)?)),
                    )
                    .map_err(|_| CaptureError::RecoveryUnavailable)?;
            if !matches!(state.as_str(), "ready" | "acknowledged")
                || u64::try_from(expected_size).ok() != Some(descriptor.expected_size)
                || sha256 != descriptor.sha256
            {
                return Err(CaptureError::RecoveryUnavailable);
            }
            #[cfg(test)]
            RECOVERY_EXPORT_ATTACHMENT_READER_OPENS.with(|opens| {
                opens.set(opens.get() + 1);
            });
            let mut reader = open_reader(
                &self.attachment_root,
                &self.key,
                capture_id,
                descriptor.clone(),
                &storage_name,
            )
            .map_err(|_| CaptureError::RecoveryUnavailable)?;
            let capacity = usize::try_from(descriptor.expected_size)
                .map_err(|_| CaptureError::RecoveryUnavailable)?;
            let mut bytes = Zeroizing::new(Vec::new());
            bytes
                .try_reserve_exact(capacity)
                .map_err(|_| CaptureError::RecoveryUnavailable)?;
            reader
                .read_to_end(&mut bytes)
                .map_err(|_| CaptureError::RecoveryUnavailable)?;
            if u64::try_from(bytes.len()).ok() != Some(descriptor.expected_size) {
                return Err(CaptureError::RecoveryUnavailable);
            }
            archived.push(ArchivedAttachment {
                descriptor: descriptor.clone(),
                bytes,
            });
        }
        Ok(archived)
    }

    /// Fully decrypts and validates a selected recovery archive before opening the
    /// SQLite transaction. Every inserted row is encrypted under this receiving
    /// spool's current vault key and device identity.
    pub fn import_recovery_archive(
        &mut self,
        source: &Path,
        passphrase: &str,
    ) -> Result<(u32, u32)> {
        self.import_recovery_archive_with_publisher(source, passphrase, |root, staged, storage| {
            publish_staged(root, staged, storage)
        })
    }

    fn import_recovery_archive_with_publisher<F>(
        &mut self,
        source: &Path,
        passphrase: &str,
        publish: F,
    ) -> Result<(u32, u32)>
    where
        F: FnMut(&Path, &str, &str) -> Result<()>,
    {
        // `read_recovery_archive` authenticates and bounds the full archive
        // before SQLite or attachment storage changes. Normalize the legacy
        // payload variants and re-check the descriptor/byte binding next.
        let captures = read_recovery_archive(source, passphrase)?;
        self.import_recovery_captures_with_publisher(captures, publish, None)
    }

    fn import_recovery_captures_with_publisher<F>(
        &mut self,
        captures: Vec<ArchivedCapture>,
        mut publish: F,
        committed_counts: Option<&mut (u32, u32)>,
    ) -> Result<(u32, u32)>
    where
        F: FnMut(&Path, &str, &str) -> Result<()>,
    {
        let prepared = captures
            .into_iter()
            .map(prepare_recovery_capture)
            .collect::<Result<Vec<_>>>()?;
        validate_recovery_annotation_topology(&prepared)?;
        let root = self.attachment_root.clone();
        let import_key = EncryptionKey::from_bytes(self.key.as_bytes())
            .map_err(|_| CaptureError::RecoveryUnavailable)?;

        // Preflight collisions using only reads. A malformed or incompatible
        // archive must not create a SQLite write transaction, WAL entry, or
        // attachment artifact before it is rejected.
        let mut dispositions = Vec::with_capacity(prepared.len());
        let mut annotation_dispositions = Vec::with_capacity(prepared.len());
        for capture in &prepared {
            dispositions.push(preflight_recovery_collision(
                &self.connection,
                &import_key,
                &root,
                capture,
            )?);
            annotation_dispositions.push(preflight_recovery_annotation_intent(
                &self.connection,
                &import_key,
                capture,
            )?);
        }

        let mut staged = Vec::new();
        for (capture, disposition) in prepared.iter().zip(&dispositions) {
            if !matches!(disposition, RecoveryImportDisposition::New) {
                continue;
            }
            for attachment in &capture.capture.attachments {
                let artifact = match stage_from_reader(
                    &root,
                    &import_key,
                    &capture.capture.capture_id,
                    &attachment.descriptor,
                    &mut Cursor::new(attachment.bytes.as_slice()),
                ) {
                    Ok(artifact) => artifact,
                    Err(error) => {
                        remove_staged_recovery_attachments(&root, &staged);
                        return Err(error);
                    }
                };
                staged.push(StagedRecoveryAttachment {
                    capture_id: capture.capture.capture_id.clone(),
                    descriptor: attachment.descriptor.clone(),
                    artifact,
                });
            }
        }

        let result = (|| -> Result<(u32, u32)> {
            // The read-only preflight above ensures failures leave no durable
            // state behind. Recheck after acquiring the writer lease so a
            // concurrent import cannot turn staged material into a clobber.
            let transaction = self
                .connection
                .transaction_with_behavior(TransactionBehavior::Immediate)
                .map_err(|_| CaptureError::RecoveryUnavailable)?;
            let mut imported_count = 0_u32;
            let mut skipped_count = 0_u32;
            for (capture, expected_disposition) in prepared.iter().zip(&dispositions) {
                let disposition =
                    preflight_recovery_collision(&transaction, &import_key, &root, capture)?;
                if disposition != *expected_disposition {
                    return Err(CaptureError::InvalidRecoveryArchive);
                }
                match disposition {
                    RecoveryImportDisposition::Existing => {
                        reconcile_existing_recovery_capture(&transaction, &import_key, capture)?;
                        skipped_count = skipped_count
                            .checked_add(1)
                            .ok_or(CaptureError::RecoveryUnavailable)?;
                    }
                    RecoveryImportDisposition::New => {
                        insert_recovery_capture(
                            &transaction,
                            &import_key,
                            &self.device_id,
                            capture,
                            staged.iter().filter(|attachment| {
                                attachment.capture_id == capture.capture.capture_id
                            }),
                        )?;
                        imported_count = imported_count
                            .checked_add(1)
                            .ok_or(CaptureError::RecoveryUnavailable)?;
                    }
                }
            }
            for (capture, expected_disposition) in prepared.iter().zip(&annotation_dispositions) {
                let disposition =
                    preflight_recovery_annotation_intent(&transaction, &import_key, capture)?;
                if disposition != *expected_disposition {
                    return Err(CaptureError::InvalidRecoveryArchive);
                }
                if matches!(disposition, Some(RecoveryImportDisposition::New)) {
                    insert_recovery_annotation_intent(
                        &transaction,
                        &import_key,
                        capture
                            .annotation_intent
                            .as_ref()
                            .expect("checked new intent"),
                    )?;
                }
            }
            // v4 archives already contain the authenticated v3 child envelope,
            // so they need no format bump for a relation journal. Recreate the
            // opaque local delivery rows only after every capture row exists;
            // archive order is by UUID, not parent-before-child.
            for capture in &prepared {
                if let Some(relation) = &capture.parent_relation {
                    reconstruct_recovery_relation(
                        &transaction,
                        &import_key,
                        &self.device_id,
                        relation,
                        &capture.capture.capture_id,
                        capture.capture.created_at_ms,
                    )?;
                }
            }
            transaction
                .commit()
                .map_err(|_| CaptureError::RecoveryUnavailable)?;
            Ok((imported_count, skipped_count))
        })();
        let counts = match result {
            Ok(counts) => counts,
            Err(error) => {
                // No SQLite commit occurred, so every staged file is an
                // unreferenced encrypted temporary and can be removed safely.
                remove_staged_recovery_attachments(&root, &staged);
                return Err(error);
            }
        };
        // The set importer needs exact durable counts even if subsequent blob
        // publication or storage reads fail. The legacy wrapper keeps its error.
        if let Some(committed_counts) = committed_counts {
            *committed_counts = counts;
        }

        // The committed `staged` rows are the durable publication journal. A
        // post-commit filesystem failure must leave them and their encrypted
        // bytes intact for restart repair, never roll back a sibling blob.
        for attachment in &staged {
            publish(
                &root,
                &attachment.artifact.staged_name,
                &attachment.artifact.storage_name,
            )?;
            let changed = self
                .connection
                .execute(
                    "UPDATE capture_attachments
                     SET state = 'ready', staged_name = NULL, updated_at_ms = ?1
                     WHERE capture_id = ?2 AND attachment_id = ?3 AND storage_name = ?4
                       AND state = 'staged'",
                    params![
                        now_ms()?,
                        attachment.capture_id,
                        attachment.descriptor.attachment_id,
                        attachment.artifact.storage_name,
                    ],
                )
                .map_err(|_| CaptureError::StorageUnavailable)?;
            if changed != 1 {
                return Err(CaptureError::StorageUnavailable);
            }
        }
        Ok(counts)
    }

    #[cfg(test)]
    pub(crate) fn connection(&self) -> &Connection {
        &self.connection
    }

    #[cfg(test)]
    fn device_id(&self) -> &str {
        &self.device_id
    }
}

fn prepare_recovery_capture(capture: ArchivedCapture) -> Result<PreparedRecoveryCapture> {
    let (payload, payload_format) =
        if capture.legacy_archive_v1 || capture.payload_format == PayloadFormat::LegacyBareText {
            (
                Zeroizing::new(
                    encode_legacy_recovery_text_capture(&capture.text)
                        .map_err(|_| CaptureError::RecoveryUnavailable)?,
                ),
                PayloadFormat::EnvelopeV1,
            )
        } else {
            (capture.payload.clone(), capture.payload_format)
        };
    let decoded = crate::capture::decode_capture_payload_details(payload_format, &payload)
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    let descriptor_count = decoded
        .attachment_capture
        .as_ref()
        .map_or(0, |attachment_capture| attachment_capture.attachments.len());
    if descriptor_count != capture.attachments.len()
        || decoded
            .attachment_capture
            .as_ref()
            .is_some_and(|attachment_capture| {
                attachment_capture
                    .attachments
                    .iter()
                    .zip(&capture.attachments)
                    .any(|(descriptor, attachment)| descriptor != &attachment.descriptor)
            })
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    for attachment in &capture.attachments {
        validate_attachment_descriptor(&attachment.descriptor)
            .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
        if u64::try_from(attachment.bytes.len()).ok() != Some(attachment.descriptor.expected_size) {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
    }
    if capture.annotation_intent.is_some()
        && decoded
            .attachment_capture
            .as_ref()
            .map(|attachment| attachment.kind)
            != Some(CaptureEnvelopeKind::Screenshot)
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let annotation_intent = capture.annotation_intent.clone();
    Ok(PreparedRecoveryCapture {
        capture,
        payload,
        payload_format,
        browser_selection: decoded.browser_selection,
        source_observation: decoded.source_observation,
        parent_relation: decoded.parent_relation,
        annotation_intent,
    })
}

fn validate_recovery_annotation_topology(prepared: &[PreparedRecoveryCapture]) -> Result<()> {
    let mut intent_ids = std::collections::HashSet::new();
    let mut intent_parents = std::collections::HashSet::new();
    let mut relation_parents = std::collections::HashSet::new();
    for capture in prepared {
        if let Some(intent) = capture.annotation_intent.as_ref()
            && (intent.parent_capture_id != capture.capture.capture_id
                || !intent_ids.insert(intent.intent_id.as_str())
                || !intent_parents.insert(intent.parent_capture_id.as_str()))
        {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        if let Some(relation) = capture.parent_relation.as_ref() {
            relation_parents.insert(relation.parent_capture_id.as_str());
        }
    }
    if intent_parents
        .iter()
        .any(|parent_capture_id| relation_parents.contains(parent_capture_id))
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    Ok(())
}

fn preflight_recovery_collision(
    connection: &Connection,
    key: &EncryptionKey,
    root: &Path,
    incoming: &PreparedRecoveryCapture,
) -> Result<RecoveryImportDisposition> {
    let idempotency_key = incoming.capture.idempotency_key.to_string();
    let existing =
        read_recovery_collision(connection, &incoming.capture.capture_id, &idempotency_key)?;
    if existing.len() > 1 {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let Some(existing) = existing.into_iter().next() else {
        return Ok(RecoveryImportDisposition::New);
    };
    if existing.capture_id != incoming.capture.capture_id
        || existing.idempotency_key != idempotency_key
        || existing.created_at_ms != incoming.capture.created_at_ms
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let existing_payload = decrypt_capture_payload(
        key,
        &StoredCapture {
            receipt: CaptureReceipt {
                capture_id: existing.capture_id.clone(),
                created_at_ms: existing.created_at_ms,
                delivery_state: DeliveryState::Pending,
                idempotency_key: existing.idempotency_key.clone(),
            },
            payload_version: existing.payload_version,
            nonce: existing.nonce.clone(),
            ciphertext: existing.ciphertext.clone(),
            payload_format: existing.payload_format,
        },
    )
    .map_err(|_| CaptureError::RecoveryUnavailable)?;
    if existing.payload_format != incoming.payload_format
        || existing_payload.raw_envelope.as_slice() != incoming.payload.as_slice()
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let existing_descriptors = existing_payload
        .attachment_capture
        .as_ref()
        .map_or(&[][..], |attachment_capture| {
            attachment_capture.attachments.as_slice()
        });
    if existing_descriptors.len() != incoming.capture.attachments.len()
        || existing_descriptors
            .iter()
            .zip(&incoming.capture.attachments)
            .any(|(descriptor, attachment)| descriptor != &attachment.descriptor)
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    validate_existing_attachment_rows(
        connection,
        root,
        key,
        &existing.capture_id,
        &incoming.capture.attachments,
    )?;
    let existing_append_intent = existing_append_intent_state(
        &existing,
        existing_payload.browser_selection.as_ref(),
        existing_payload.source_observation.as_ref(),
    )?;
    validate_append_reconciliation(existing_append_intent, incoming.capture.append_intent)?;
    Ok(RecoveryImportDisposition::Existing)
}

fn preflight_recovery_annotation_intent(
    connection: &Connection,
    key: &EncryptionKey,
    incoming: &PreparedRecoveryCapture,
) -> Result<Option<RecoveryImportDisposition>> {
    let Some(intent) = incoming.annotation_intent.as_ref() else {
        return Ok(None);
    };
    let completed_relation_exists: bool = connection
        .query_row(
            "SELECT EXISTS(
                SELECT 1 FROM capture_relations WHERE parent_capture_id = ?1
             )",
            [&intent.parent_capture_id],
            |row| row.get(0),
        )
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    if completed_relation_exists {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let existing: Option<ExistingAnnotationIntent> = connection
        .query_row(
            "SELECT intent_id, mode, draft_version, draft_nonce, draft_ciphertext,
                    created_at_ms, updated_at_ms, consumed_at_ms, discarded_at_ms
             FROM pending_annotation_intents WHERE parent_capture_id = ?1",
            [&intent.parent_capture_id],
            |row| {
                Ok(ExistingAnnotationIntent {
                    intent_id: row.get(0)?,
                    mode: row.get(1)?,
                    draft_version: row.get(2)?,
                    draft_nonce: row.get(3)?,
                    draft_ciphertext: row.get(4)?,
                    created_at_ms: row.get(5)?,
                    updated_at_ms: row.get(6)?,
                    consumed_at_ms: row.get(7)?,
                    discarded_at_ms: row.get(8)?,
                })
            },
        )
        .optional()
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    let Some(existing) = existing else {
        return Ok(Some(RecoveryImportDisposition::New));
    };
    if existing.consumed_at_ms.is_some()
        || existing.discarded_at_ms.is_some()
        || existing.intent_id != intent.intent_id
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let mode = AnnotationIntentMode::parse(&existing.mode)
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    let archived_mode = match mode {
        AnnotationIntentMode::Write => ArchivedAnnotationIntentMode::Write,
        AnnotationIntentMode::Speak => ArchivedAnnotationIntentMode::Speak,
    };
    if archived_mode != intent.mode
        || existing.created_at_ms != intent.created_at_ms
        || existing.updated_at_ms != intent.updated_at_ms
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let existing_draft = match (
        mode,
        existing.draft_version,
        existing.draft_nonce,
        existing.draft_ciphertext,
    ) {
        (AnnotationIntentMode::Write, Some(version), Some(nonce), Some(ciphertext)) => Some(
            decrypt_text(
                key,
                &annotation_intent_aad(&existing.intent_id),
                version,
                &nonce,
                &ciphertext,
            )
            .map_err(|_| CaptureError::RecoveryUnavailable)?,
        ),
        (AnnotationIntentMode::Speak, None, None, None) => None,
        _ => return Err(CaptureError::RecoveryUnavailable),
    };
    if existing_draft.as_deref() != intent.draft.as_ref().map(|draft| draft.as_str()) {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    Ok(Some(RecoveryImportDisposition::Existing))
}

fn insert_recovery_annotation_intent(
    transaction: &rusqlite::Transaction<'_>,
    key: &EncryptionKey,
    intent: &ArchivedAnnotationIntent,
) -> Result<()> {
    let mode = match intent.mode {
        ArchivedAnnotationIntentMode::Write => AnnotationIntentMode::Write,
        ArchivedAnnotationIntentMode::Speak => AnnotationIntentMode::Speak,
    };
    let draft = match (mode, intent.draft.as_ref()) {
        (AnnotationIntentMode::Write, Some(draft)) => {
            validate_annotation_draft(draft).map_err(|_| CaptureError::InvalidRecoveryArchive)?;
            Some(
                encrypt_bytes(
                    key,
                    &annotation_intent_aad(&intent.intent_id),
                    draft.as_bytes(),
                )
                .map_err(|_| CaptureError::RecoveryUnavailable)?,
            )
        }
        (AnnotationIntentMode::Speak, None) => None,
        _ => return Err(CaptureError::InvalidRecoveryArchive),
    };
    transaction
        .execute(
            "INSERT INTO pending_annotation_intents (
                parent_capture_id, intent_id, mode, draft_version, draft_nonce,
                draft_ciphertext, created_at_ms, updated_at_ms
             ) VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8)",
            params![
                intent.parent_capture_id,
                intent.intent_id,
                mode.as_str(),
                draft.as_ref().map(|draft| draft.version),
                draft.as_ref().map(|draft| draft.nonce.as_slice()),
                draft.as_ref().map(|draft| draft.ciphertext.as_slice()),
                intent.created_at_ms,
                intent.updated_at_ms,
            ],
        )
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    Ok(())
}

fn validate_existing_attachment_rows(
    connection: &Connection,
    root: &Path,
    key: &EncryptionKey,
    capture_id: &str,
    attachments: &[ArchivedAttachment],
) -> Result<()> {
    let count = connection
        .query_row(
            "SELECT COUNT(*) FROM capture_attachments WHERE capture_id = ?1",
            [capture_id],
            |row| row.get::<_, i64>(0),
        )
        .map_err(|_| CaptureError::RecoveryUnavailable)
        .and_then(|count| usize::try_from(count).map_err(|_| CaptureError::RecoveryUnavailable))?;
    if count != attachments.len() {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let intentionally_removed: bool = connection
        .query_row(
            "SELECT EXISTS(SELECT 1 FROM captures AS c WHERE c.capture_id = ?1
           AND c.deleted_at_ms IS NOT NULL
           AND NOT EXISTS(SELECT 1 FROM capture_attachments AS a
                          WHERE a.capture_id = c.capture_id AND a.state != 'acknowledged'))",
            [capture_id],
            |row| row.get(0),
        )
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    for attachment in attachments {
        let found: Option<(String, i64, String, String)> = connection
            .query_row(
                "SELECT storage_name, expected_size, sha256, state FROM capture_attachments
                 WHERE capture_id = ?1 AND attachment_id = ?2",
                params![capture_id, attachment.descriptor.attachment_id],
                |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?, row.get(3)?)),
            )
            .optional()
            .map_err(|_| CaptureError::RecoveryUnavailable)?;
        let Some((storage_name, expected_size, sha256, state)) = found else {
            return Err(CaptureError::InvalidRecoveryArchive);
        };
        if !matches!(state.as_str(), "ready" | "acknowledged")
            || u64::try_from(expected_size).ok() != Some(attachment.descriptor.expected_size)
            || sha256 != attachment.descriptor.sha256
        {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        if intentionally_removed {
            // The immutable envelope and every opaque row descriptor already
            // match the authenticated archive. A local deletion is permanent:
            // replay skips it without recreating the capture or its bytes.
            continue;
        }
        let mut reader = open_reader(
            root,
            key,
            capture_id,
            attachment.descriptor.clone(),
            &storage_name,
        )
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
        let mut buffer = Zeroizing::new([0_u8; 64 * 1024]);
        loop {
            let read = reader
                .read(&mut *buffer)
                .map_err(|_| CaptureError::RecoveryUnavailable)?;
            if read == 0 {
                break;
            }
        }
        buffer.zeroize();
    }
    Ok(())
}

fn reconcile_existing_recovery_capture(
    transaction: &rusqlite::Transaction<'_>,
    key: &EncryptionKey,
    incoming: &PreparedRecoveryCapture,
) -> Result<()> {
    let existing = read_recovery_collision(
        transaction,
        &incoming.capture.capture_id,
        &incoming.capture.idempotency_key,
    )?;
    if existing.len() != 1 {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let existing = existing.into_iter().next().expect("checked exact length");
    let existing_payload = decrypt_capture_payload(
        key,
        &StoredCapture {
            receipt: CaptureReceipt {
                capture_id: existing.capture_id.clone(),
                created_at_ms: existing.created_at_ms,
                delivery_state: DeliveryState::Pending,
                idempotency_key: existing.idempotency_key.clone(),
            },
            payload_version: existing.payload_version,
            nonce: existing.nonce.clone(),
            ciphertext: existing.ciphertext.clone(),
            payload_format: existing.payload_format,
        },
    )
    .map_err(|_| CaptureError::RecoveryUnavailable)?;
    if existing.payload_format != incoming.payload_format
        || existing_payload.raw_envelope.as_slice() != incoming.payload.as_slice()
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    // The immediate transaction already reran full descriptor/blob validation
    // in `preflight_recovery_collision` before dispatching here.
    let existing_append_intent = existing_append_intent_state(
        &existing,
        existing_payload.browser_selection.as_ref(),
        existing_payload.source_observation.as_ref(),
    )?;
    reconcile_append_intent(
        transaction,
        &existing.capture_id,
        existing_append_intent,
        incoming.capture.append_intent,
    )
}

fn validate_append_reconciliation(
    existing: crate::recovery::ArchivedAppendIntent,
    archived: crate::recovery::ArchivedAppendIntent,
) -> Result<()> {
    use crate::recovery::ArchivedAppendIntent::{Acknowledged, None, Pending};

    match (existing, archived) {
        (None, None)
        | (Pending, Pending)
        | (Acknowledged, Acknowledged)
        | (Acknowledged, Pending)
        | (Pending, Acknowledged) => Ok(()),
        _ => Err(CaptureError::InvalidRecoveryArchive),
    }
}

fn insert_recovery_capture<'a>(
    transaction: &rusqlite::Transaction<'_>,
    key: &EncryptionKey,
    device_id: &str,
    capture: &PreparedRecoveryCapture,
    staged: impl Iterator<Item = &'a StagedRecoveryAttachment>,
) -> Result<()> {
    let encrypted = encrypt_bytes(key, &capture.capture.capture_id, &capture.payload)
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    transaction
        .execute(
            "INSERT INTO captures (
                capture_id, device_id, idempotency_key, created_at_ms, updated_at_ms,
                payload_version, payload_nonce, payload_ciphertext, delivery_state
            ) VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?8, ?9)",
            params![
                capture.capture.capture_id,
                device_id,
                capture.capture.idempotency_key.as_str(),
                capture.capture.created_at_ms,
                capture.capture.updated_at_ms,
                encrypted.version,
                encrypted.nonce,
                encrypted.ciphertext,
                DeliveryState::Pending.as_str(),
            ],
        )
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    // Recovery imports never acquire the currently selected live destination.
    // This hook runs only for a new row, preserving existing/reimported bindings.
    transaction
        .execute(
            "UPDATE capture_destinations SET profile_id = NULL, state = 'protected_local'
             WHERE capture_id = ?1",
            [&capture.capture.capture_id],
        )
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    if capture.payload_format == PayloadFormat::EnvelopeV1 {
        transaction
            .execute(
                "INSERT INTO capture_payload_formats (capture_id, payload_format) VALUES (?1, ?2)",
                params![
                    capture.capture.capture_id,
                    PayloadFormat::EnvelopeV1.as_db_value()
                ],
            )
            .map_err(|_| CaptureError::RecoveryUnavailable)?;
    }
    if payload_appends_to_draft(
        capture.browser_selection.as_ref(),
        capture.source_observation.as_ref(),
    ) && capture.capture.append_intent != crate::recovery::ArchivedAppendIntent::None
    {
        transaction
            .execute(
                "INSERT INTO append_intents (capture_id, created_at_ms, acknowledged_at_ms)
                 VALUES (?1, ?2, ?3)",
                params![
                    capture.capture.capture_id,
                    capture.capture.created_at_ms,
                    if capture.capture.append_intent
                        == crate::recovery::ArchivedAppendIntent::Acknowledged
                    {
                        Some(capture.capture.updated_at_ms)
                    } else {
                        None
                    },
                ],
            )
            .map_err(|_| CaptureError::RecoveryUnavailable)?;
    }
    let timestamp = now_ms().map_err(|_| CaptureError::RecoveryUnavailable)?;
    let mut inserted = 0_usize;
    for attachment in staged {
        transaction
            .execute(
                "INSERT INTO capture_attachments (
                    capture_id, attachment_id, storage_name, staged_name, expected_size,
                    sha256, state, created_at_ms, updated_at_ms
                 ) VALUES (?1, ?2, ?3, ?4, ?5, ?6, 'staged', ?7, ?7)",
                params![
                    capture.capture.capture_id,
                    attachment.descriptor.attachment_id,
                    attachment.artifact.storage_name,
                    attachment.artifact.staged_name,
                    i64::try_from(attachment.artifact.expected_size)
                        .map_err(|_| CaptureError::RecoveryUnavailable)?,
                    attachment.artifact.sha256,
                    timestamp,
                ],
            )
            .map_err(|_| CaptureError::RecoveryUnavailable)?;
        inserted += 1;
    }
    if inserted != capture.capture.attachments.len() {
        return Err(CaptureError::RecoveryUnavailable);
    }
    Ok(())
}

fn reconstruct_recovery_relation(
    transaction: &rusqlite::Transaction<'_>,
    key: &EncryptionKey,
    device_id: &str,
    relation: &CaptureRelationReference,
    child_capture_id: &str,
    created_at_ms: i64,
) -> Result<()> {
    validate_capture_relation_reference(relation, Some(child_capture_id))
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    let parent = read_capture_by_id(transaction, &relation.parent_capture_id, device_id)?
        .ok_or(CaptureError::InvalidRecoveryArchive)?;
    let parent_payload =
        decrypt_capture_payload(key, &parent).map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    if parent_payload
        .attachment_capture
        .as_ref()
        .map(|attachment| attachment.kind)
        != Some(CaptureEnvelopeKind::Screenshot)
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let inserted = transaction
        .execute(
            "INSERT INTO capture_relations (
                relation_id, parent_capture_id, child_capture_id, kind, created_at_ms,
                updated_at_ms, delivery_state
             ) VALUES (?1, ?2, ?3, ?4, ?5, ?5, 'pending')
             ON CONFLICT(relation_id) DO NOTHING",
            params![
                relation.relation_id,
                relation.parent_capture_id,
                child_capture_id,
                relation.kind.as_str(),
                created_at_ms,
            ],
        )
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    if inserted == 1 {
        return Ok(());
    }
    let existing: Option<(String, String, String)> = transaction
        .query_row(
            "SELECT parent_capture_id, child_capture_id, kind
             FROM capture_relations WHERE relation_id = ?1",
            [&relation.relation_id],
            |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)),
        )
        .optional()
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    if existing.as_ref()
        == Some(&(
            relation.parent_capture_id.clone(),
            child_capture_id.to_owned(),
            relation.kind.as_str().to_owned(),
        ))
    {
        Ok(())
    } else {
        Err(CaptureError::InvalidRecoveryArchive)
    }
}

fn remove_staged_recovery_attachments(root: &Path, staged: &[StagedRecoveryAttachment]) {
    for attachment in staged {
        let _ = fs::remove_file(root.join(".staging").join(&attachment.artifact.staged_name));
    }
}

fn load_or_create_key<K: KeyProvider>(
    key_provider: &K,
    spool_exists: bool,
) -> Result<EncryptionKey> {
    match key_provider.load_existing()? {
        Some(key) => Ok(key),
        None if spool_exists => Err(CaptureError::ExistingSpoolKeyMissing),
        None => {
            let proposed = EncryptionKey::generate()?;
            key_provider.store(&proposed)?;
            let verified = key_provider
                .load_existing()?
                .ok_or(CaptureError::KeyInitializationConflict)?;
            if verified.as_bytes() != proposed.as_bytes() {
                return Err(CaptureError::KeyInitializationConflict);
            }
            Ok(verified)
        }
    }
}

struct InitializationLock {
    _file: fs::File,
}

impl InitializationLock {
    fn acquire(path: &Path) -> Result<Self> {
        let mut options = fs::OpenOptions::new();
        options.create(true).read(true).write(true);
        #[cfg(unix)]
        options.mode(0o600);
        let file = options
            .open(path)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        secure_private_file(path)?;
        file.lock_exclusive()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        Ok(Self { _file: file })
    }
}

/// The database, WAL, and SHM files all live below this private directory. We
/// deliberately do not rely on SQLite's process umask for that containment.
fn secure_spool_directory(path: &Path) -> Result<()> {
    fs::create_dir_all(path).map_err(|_| CaptureError::StorageUnavailable)?;
    #[cfg(unix)]
    fs::set_permissions(path, fs::Permissions::from_mode(0o700))
        .map_err(|_| CaptureError::StorageUnavailable)?;
    Ok(())
}

fn secure_private_file(path: &Path) -> Result<()> {
    #[cfg(unix)]
    fs::set_permissions(path, fs::Permissions::from_mode(0o600))
        .map_err(|_| CaptureError::StorageUnavailable)?;
    #[cfg(not(unix))]
    let _ = path;
    Ok(())
}

fn initialization_lock_path(database_path: &Path) -> Result<PathBuf> {
    let parent = database_path
        .parent()
        .ok_or(CaptureError::StorageUnavailable)?;
    let mut lock_name = database_path
        .file_name()
        .ok_or(CaptureError::StorageUnavailable)?
        .to_os_string();
    lock_name.push(".init.lock");
    Ok(parent.join(lock_name))
}

fn configure_connection(connection: &Connection) -> Result<()> {
    connection
        .execute_batch(
            "PRAGMA foreign_keys = ON;
             PRAGMA journal_mode = WAL;
             PRAGMA synchronous = FULL;
             PRAGMA busy_timeout = 5000;",
        )
        .map_err(|_| CaptureError::StorageUnavailable)
}

fn preflight_existing_spool(path: &Path, key: &EncryptionKey) -> Result<()> {
    let connection = Connection::open_with_flags(path, OpenFlags::SQLITE_OPEN_READ_ONLY)
        .map_err(|_| CaptureError::StorageUnavailable)?;
    let schema_version = read_schema_version(&connection)?;
    let canary_table_exists = table_exists(&connection, "spool_key_canary")?;
    let canary = if canary_table_exists {
        read_key_canary(&connection)?
    } else {
        None
    };

    match canary {
        Some(canary) => {
            verify_spool_key_canary(key, canary.version, &canary.nonce, &canary.ciphertext)
                .map_err(|_| CaptureError::ExistingSpoolKeyMismatch)
        }
        None if schema_version == "1" => {
            // The representative query itself validates that the legacy captures
            // table and its required encrypted columns exist. No ciphertext means
            // no key proof, so existing empty v1 spools are never auto-migrated.
            if prove_key_with_existing_capture(&connection, key)? {
                Ok(())
            } else {
                Err(CaptureError::ExistingEmptyLegacySpool)
            }
        }
        None => Err(CaptureError::StorageUnavailable),
    }
}

fn read_schema_version(connection: &Connection) -> Result<String> {
    connection
        .query_row(
            "SELECT value FROM spool_metadata WHERE key = 'schema_version'",
            [],
            |row| row.get(0),
        )
        .optional()
        .map_err(|_| CaptureError::StorageUnavailable)?
        .filter(|version: &String| {
            matches!(
                version.as_str(),
                "1" | "2"
                    | "3"
                    | "4"
                    | "5"
                    | "6"
                    | "7"
                    | "8"
                    | "9"
                    | "10"
                    | "11"
                    | "12"
                    | "13"
                    | SCHEMA_VERSION
            )
        })
        .ok_or(CaptureError::StorageUnavailable)
}

fn table_exists(connection: &Connection, table_name: &str) -> Result<bool> {
    connection
        .query_row(
            "SELECT EXISTS(
                SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?1
            )",
            [table_name],
            |row| row.get(0),
        )
        .map_err(|_| CaptureError::StorageUnavailable)
}

fn read_key_canary(connection: &Connection) -> Result<Option<StoredKeyCanary>> {
    connection
        .query_row(
            "SELECT payload_version, payload_nonce, payload_ciphertext
             FROM spool_key_canary WHERE canary_id = 1",
            [],
            |row| {
                Ok(StoredKeyCanary {
                    version: row.get(0)?,
                    nonce: row.get(1)?,
                    ciphertext: row.get(2)?,
                })
            },
        )
        .optional()
        .map_err(|_| CaptureError::StorageUnavailable)
}

fn migrate(connection: &mut Connection) -> Result<()> {
    let transaction = connection
        .transaction_with_behavior(TransactionBehavior::Immediate)
        .map_err(|_| CaptureError::StorageUnavailable)?;
    transaction
        .execute_batch(MIGRATION_V1)
        .map_err(|_| CaptureError::StorageUnavailable)?;
    transaction
        .execute_batch(MIGRATION_V2)
        .map_err(|_| CaptureError::StorageUnavailable)?;
    transaction
        .execute_batch(MIGRATION_V3)
        .map_err(|_| CaptureError::StorageUnavailable)?;
    transaction
        .execute_batch(MIGRATION_V4)
        .map_err(|_| CaptureError::StorageUnavailable)?;
    transaction
        .execute_batch(MIGRATION_V5)
        .map_err(|_| CaptureError::StorageUnavailable)?;
    transaction
        .execute_batch(MIGRATION_V7)
        .map_err(|_| CaptureError::StorageUnavailable)?;
    transaction
        .execute_batch(MIGRATION_V8)
        .map_err(|_| CaptureError::StorageUnavailable)?;
    transaction
        .execute_batch(MIGRATION_V9)
        .map_err(|_| CaptureError::StorageUnavailable)?;
    transaction
        .execute_batch(MIGRATION_V10)
        .map_err(|_| CaptureError::StorageUnavailable)?;
    transaction
        .execute_batch(MIGRATION_V11)
        .map_err(|_| CaptureError::StorageUnavailable)?;
    let current: Option<String> = transaction
        .query_row(
            "SELECT value FROM spool_metadata WHERE key = 'schema_version'",
            [],
            |row| row.get(0),
        )
        .optional()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    // SQLite has no portable `ADD COLUMN IF NOT EXISTS`. Inspect the actual
    // table shape instead of trusting only the schema marker: an interrupted
    // migration or a restored logical legacy marker must never make us replay
    // either ALTER TABLE against an already-upgraded database.
    let has_pairing_generation =
        table_has_column(&transaction, "delivery_metadata", "pairing_generation")?;
    let has_rotation_state = table_has_column(&transaction, "delivery_metadata", "rotation_state")?;
    match (has_pairing_generation, has_rotation_state) {
        (false, false) => transaction
            .execute_batch(MIGRATION_V6)
            .map_err(|_| CaptureError::StorageUnavailable)?,
        (true, true) => {}
        // A half-applied authority migration has ambiguous constraints. Fail
        // closed instead of silently blessing a shape we did not create.
        _ => return Err(CaptureError::StorageUnavailable),
    }
    if table_exists(&transaction, "capture_destinations_v13")? {
        return Err(CaptureError::StorageUnavailable);
    }
    if !table_has_column(&transaction, "capture_destinations", "task_id")? {
        transaction
            .execute_batch(MIGRATION_V12)
            .map_err(|_| CaptureError::StorageUnavailable)?;
    }
    match current.as_deref() {
        None => {
            transaction
                .execute(
                    "INSERT INTO spool_metadata (key, value) VALUES ('schema_version', ?1)",
                    [SCHEMA_VERSION],
                )
                .map_err(|_| CaptureError::StorageUnavailable)?;
        }
        Some("1" | "2" | "3" | "4" | "5" | "6" | "7" | "8" | "9" | "10" | "11" | "12" | "13") => {
            transaction
                .execute(
                    "UPDATE spool_metadata SET value = ?1 WHERE key = 'schema_version'",
                    [SCHEMA_VERSION],
                )
                .map_err(|_| CaptureError::StorageUnavailable)?;
        }
        Some(SCHEMA_VERSION) => {}
        Some(_) => return Err(CaptureError::StorageUnavailable),
    }
    transaction
        .commit()
        .map_err(|_| CaptureError::StorageUnavailable)
}

fn table_has_column(connection: &Connection, table_name: &str, column_name: &str) -> Result<bool> {
    if !matches!(table_name, "delivery_metadata" | "capture_destinations") {
        return Err(CaptureError::StorageUnavailable);
    }
    let mut statement = connection
        .prepare(&format!("PRAGMA table_info({table_name})"))
        .map_err(|_| CaptureError::StorageUnavailable)?;
    let names = statement
        .query_map([], |row| row.get::<_, String>(1))
        .map_err(|_| CaptureError::StorageUnavailable)?;
    for name in names {
        if name.map_err(|_| CaptureError::StorageUnavailable)? == column_name {
            return Ok(true);
        }
    }
    Ok(false)
}

fn initialize_or_verify_spool_key_canary(
    connection: &mut Connection,
    key: &EncryptionKey,
) -> Result<()> {
    let transaction = connection
        .transaction_with_behavior(TransactionBehavior::Immediate)
        .map_err(|_| CaptureError::StorageUnavailable)?;
    let existing = read_key_canary(&transaction)?;

    match existing {
        Some(canary) => {
            verify_spool_key_canary(key, canary.version, &canary.nonce, &canary.ciphertext)
                .map_err(|_| CaptureError::ExistingSpoolKeyMismatch)?
        }
        None => {
            let _ = prove_key_with_existing_capture(&transaction, key)?;
            let canary = encrypt_spool_key_canary(key)?;
            transaction
                .execute(
                    "INSERT INTO spool_key_canary (
                        canary_id, payload_version, payload_nonce, payload_ciphertext
                    ) VALUES (1, ?1, ?2, ?3)",
                    params![canary.version, canary.nonce, canary.ciphertext],
                )
                .map_err(|_| CaptureError::StorageUnavailable)?;
        }
    }
    transaction
        .commit()
        .map_err(|_| CaptureError::StorageUnavailable)
}

fn prove_key_with_existing_capture(connection: &Connection, key: &EncryptionKey) -> Result<bool> {
    let existing: Option<(String, i64, Vec<u8>, Vec<u8>)> = connection
        .query_row(
            "SELECT capture_id, payload_version, payload_nonce, payload_ciphertext
             FROM captures ORDER BY created_at_ms ASC LIMIT 1",
            [],
            |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?, row.get(3)?)),
        )
        .optional()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    if let Some((capture_id, version, nonce, ciphertext)) = existing {
        let mut plaintext = decrypt_text(key, &capture_id, version, &nonce, &ciphertext)
            .map_err(|_| CaptureError::ExistingSpoolKeyMismatch)?;
        plaintext.zeroize();
        Ok(true)
    } else {
        Ok(false)
    }
}

fn read_or_create_device_id(connection: &Connection) -> Result<String> {
    let current: Option<String> = connection
        .query_row(
            "SELECT value FROM spool_metadata WHERE key = 'device_id'",
            [],
            |row| row.get(0),
        )
        .optional()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    match current {
        Some(device_id) => {
            validate_capture_id(&device_id)?;
            Ok(device_id)
        }
        None => {
            let device_id = Uuid::now_v7().to_string();
            connection
                .execute(
                    "INSERT INTO spool_metadata (key, value) VALUES ('device_id', ?1)",
                    [&device_id],
                )
                .map_err(|_| CaptureError::StorageUnavailable)?;
            Ok(device_id)
        }
    }
}

fn receipt_from_row(row: &rusqlite::Row<'_>) -> rusqlite::Result<CaptureReceipt> {
    let delivery_state: String = row.get(2)?;
    let delivery_state = DeliveryState::parse(&delivery_state).map_err(|_| {
        rusqlite::Error::FromSqlConversionFailure(
            2,
            rusqlite::types::Type::Text,
            Box::new(std::fmt::Error),
        )
    })?;
    Ok(CaptureReceipt {
        capture_id: row.get(0)?,
        created_at_ms: row.get(1)?,
        delivery_state,
        idempotency_key: row.get(3)?,
    })
}

fn to_sql_error(_: CaptureError) -> rusqlite::Error {
    rusqlite::Error::FromSqlConversionFailure(
        0,
        rusqlite::types::Type::Text,
        Box::new(std::fmt::Error),
    )
}

fn validate_delivery_metadata(base_url: &str, refresh_keyring_account: &str) -> Result<()> {
    if base_url.is_empty()
        || base_url.len() > MAX_DELIVERY_METADATA_BYTES
        || refresh_keyring_account.is_empty()
        || refresh_keyring_account.len() > MAX_DELIVERY_METADATA_BYTES
        || base_url.chars().any(char::is_control)
        || refresh_keyring_account.chars().any(char::is_control)
    {
        return Err(CaptureError::StorageUnavailable);
    }
    Ok(())
}

fn validate_delivery_error_code(error_code: Option<&str>) -> Result<()> {
    let Some(error_code) = error_code else {
        return Ok(());
    };
    if error_code.is_empty()
        || error_code.len() > MAX_DELIVERY_ERROR_CODE_BYTES
        || !error_code
            .bytes()
            .all(|byte| byte.is_ascii_lowercase() || byte.is_ascii_digit() || byte == b'_')
    {
        return Err(CaptureError::StorageUnavailable);
    }
    Ok(())
}

fn validate_delivery_receipt_status(value: &str) -> Result<()> {
    if value.is_empty()
        || value.len() > MAX_DELIVERY_ERROR_CODE_BYTES
        || !value
            .bytes()
            .all(|byte| byte.is_ascii_lowercase() || byte == b'_')
    {
        return Err(CaptureError::StorageUnavailable);
    }
    Ok(())
}

fn insert_delivery_receipt(
    transaction: &rusqlite::Transaction<'_>,
    capture_id: &str,
    step: &str,
    server_capture_id: &str,
    server_status: &str,
    received_at_ms: i64,
) -> Result<()> {
    let inserted = transaction
        .execute(
            "INSERT INTO capture_delivery_receipts (
                capture_id, step, server_capture_id, server_status, received_at_ms
             ) VALUES (?1, ?2, ?3, ?4, ?5)
             ON CONFLICT(capture_id, step) DO NOTHING",
            params![
                capture_id,
                step,
                server_capture_id,
                server_status,
                received_at_ms
            ],
        )
        .map_err(|_| CaptureError::StorageUnavailable)?;
    if inserted == 1 {
        return Ok(());
    }
    let existing: Option<(String, String)> = transaction
        .query_row(
            "SELECT server_capture_id, server_status FROM capture_delivery_receipts
             WHERE capture_id = ?1 AND step = ?2",
            params![capture_id, step],
            |row| Ok((row.get(0)?, row.get(1)?)),
        )
        .optional()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    if existing.as_ref() == Some(&(server_capture_id.to_owned(), server_status.to_owned())) {
        Ok(())
    } else {
        Err(CaptureError::StorageUnavailable)
    }
}

fn insert_attachment_delivery_receipt(
    transaction: &rusqlite::Transaction<'_>,
    capture_id: &str,
    attachment_id: &str,
    step: &str,
    server_status: &str,
    received_at_ms: i64,
) -> Result<()> {
    if !matches!(step, "uploaded" | "reconciled") || server_status != "verified" {
        return Err(CaptureError::StorageUnavailable);
    }
    let inserted = transaction
        .execute(
            "INSERT INTO capture_attachment_delivery_receipts (
                capture_id, attachment_id, step, server_status, received_at_ms
             ) VALUES (?1, ?2, ?3, ?4, ?5)
             ON CONFLICT(capture_id, attachment_id, step) DO NOTHING",
            params![
                capture_id,
                attachment_id,
                step,
                server_status,
                received_at_ms
            ],
        )
        .map_err(|_| CaptureError::StorageUnavailable)?;
    if inserted == 1 {
        return Ok(());
    }
    let existing: Option<String> = transaction
        .query_row(
            "SELECT server_status FROM capture_attachment_delivery_receipts
             WHERE capture_id = ?1 AND attachment_id = ?2 AND step = ?3",
            params![capture_id, attachment_id, step],
            |row| row.get(0),
        )
        .optional()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    if existing.as_deref() == Some(server_status) {
        Ok(())
    } else {
        Err(CaptureError::StorageUnavailable)
    }
}

fn insert_capture_relation_delivery_receipt(
    transaction: &rusqlite::Transaction<'_>,
    relation_id: &str,
    step: &str,
    server_relation_id: &str,
    server_status: &str,
    received_at_ms: i64,
) -> Result<()> {
    if !matches!(step, "committed" | "reconciled")
        || !matches!(server_status, "created" | "existing")
    {
        return Err(CaptureError::StorageUnavailable);
    }
    let inserted = transaction
        .execute(
            "INSERT INTO capture_relation_delivery_receipts (
                relation_id, step, server_relation_id, server_status, received_at_ms
             ) VALUES (?1, ?2, ?3, ?4, ?5)
             ON CONFLICT(relation_id, step) DO NOTHING",
            params![
                relation_id,
                step,
                server_relation_id,
                server_status,
                received_at_ms,
            ],
        )
        .map_err(|_| CaptureError::StorageUnavailable)?;
    if inserted == 1 {
        return Ok(());
    }
    let existing: Option<(String, String)> = transaction
        .query_row(
            "SELECT server_relation_id, server_status
             FROM capture_relation_delivery_receipts
             WHERE relation_id = ?1 AND step = ?2",
            params![relation_id, step],
            |row| Ok((row.get(0)?, row.get(1)?)),
        )
        .optional()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    if existing.as_ref() == Some(&(server_relation_id.to_owned(), server_status.to_owned())) {
        Ok(())
    } else {
        Err(CaptureError::StorageUnavailable)
    }
}

fn repair_attachment_store(connection: &Connection, root: &Path) -> Result<()> {
    ensure_layout(root)?;
    let mut statement = connection
        .prepare(
            "SELECT a.capture_id, a.attachment_id, a.storage_name, a.staged_name, a.state,
                    c.deleted_at_ms IS NOT NULL
             FROM capture_attachments AS a
             JOIN captures AS c ON c.capture_id = a.capture_id
             ORDER BY a.capture_id, a.attachment_id",
        )
        .map_err(|_| CaptureError::StorageUnavailable)?;
    let rows = statement
        .query_map([], |row| {
            Ok((
                row.get::<_, String>(0)?,
                row.get::<_, String>(1)?,
                row.get::<_, String>(2)?,
                row.get::<_, Option<String>>(3)?,
                row.get::<_, String>(4)?,
                row.get::<_, bool>(5)?,
            ))
        })
        .map_err(|_| CaptureError::StorageUnavailable)?
        .collect::<std::result::Result<Vec<_>, _>>()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    drop(statement);
    for (capture_id, attachment_id, storage_name, staged_name, state, deleted) in rows {
        match state.as_str() {
            "ready" => {
                if !blob_exists(root, &storage_name)? {
                    return Err(CaptureError::UnreadableCapture);
                }
            }
            "staged" => {
                let Some(staged_name) = staged_name else {
                    return Err(CaptureError::UnreadableCapture);
                };
                if blob_exists(root, &storage_name)? {
                    connection
                        .execute(
                            "UPDATE capture_attachments
                             SET state = 'ready', staged_name = NULL
                             WHERE capture_id = ?1 AND attachment_id = ?2
                               AND storage_name = ?3 AND state = 'staged'",
                            params![capture_id, attachment_id, storage_name],
                        )
                        .map_err(|_| CaptureError::StorageUnavailable)?;
                } else if staged_exists(root, &staged_name)? {
                    publish_staged(root, &staged_name, &storage_name)?;
                    connection
                        .execute(
                            "UPDATE capture_attachments
                             SET state = 'ready', staged_name = NULL
                             WHERE capture_id = ?1 AND attachment_id = ?2
                               AND storage_name = ?3 AND state = 'staged'",
                            params![capture_id, attachment_id, storage_name],
                        )
                        .map_err(|_| CaptureError::StorageUnavailable)?;
                } else {
                    return Err(CaptureError::UnreadableCapture);
                }
            }
            "acknowledged" => {
                if deleted {
                    // The committed tombstone is durable cleanup eligibility.
                    // Keep it on failure so reopening retries only this deletion.
                    remove_blob(root, &storage_name)?;
                    if let Some(staged_name) = staged_name {
                        remove_staged(root, &staged_name)?;
                    }
                    continue;
                }
                // New spools retain acknowledged blobs while the capture is
                // non-deleted. Older spools may have already removed them
                // under the previous cleanup contract; both states remain
                // openable, but only retained material is recoverable.
                let _ = blob_exists(root, &storage_name)?;
            }
            _ => return Err(CaptureError::UnreadableCapture),
        }
    }
    Ok(())
}

fn annotation_intent_aad(intent_id: &str) -> String {
    // Legacy domain kept verbatim for annotation intents already sealed
    // or stored under it in existing spools and recovery sets.
    format!("carlina-compass:annotation-intent:v1:{intent_id}")
}

fn validate_annotation_draft(draft: &str) -> Result<()> {
    if draft.len() > crate::capture::MAX_CAPTURE_BYTES || draft.contains('\0') {
        return Err(CaptureError::CaptureTooLarge);
    }
    Ok(())
}

fn insert_new_capture(
    transaction: &rusqlite::Transaction<'_>,
    key: &EncryptionKey,
    device_id: &str,
    capture_id: &str,
    idempotency_key: &str,
    timestamp: i64,
    envelope: &[u8],
) -> Result<()> {
    let encrypted = encrypt_bytes(key, capture_id, envelope)?;
    transaction
        .execute(
            "INSERT INTO captures (
                capture_id, device_id, idempotency_key, created_at_ms, updated_at_ms,
                payload_version, payload_nonce, payload_ciphertext, delivery_state
            ) VALUES (?1, ?2, ?3, ?4, ?4, ?5, ?6, ?7, ?8)",
            params![
                capture_id,
                device_id,
                idempotency_key,
                timestamp,
                encrypted.version,
                encrypted.nonce,
                encrypted.ciphertext,
                DeliveryState::Pending.as_str(),
            ],
        )
        .map_err(|_| CaptureError::StorageUnavailable)?;
    transaction
        .execute(
            "INSERT INTO capture_payload_formats (capture_id, payload_format) VALUES (?1, ?2)",
            params![capture_id, PayloadFormat::EnvelopeV1.as_db_value()],
        )
        .map_err(|_| CaptureError::StorageUnavailable)?;
    Ok(())
}

fn insert_annotation_intent(
    transaction: &rusqlite::Transaction<'_>,
    key: &EncryptionKey,
    parent_capture_id: &str,
    intent_id: &str,
    mode: AnnotationIntentMode,
    timestamp: i64,
) -> Result<()> {
    validate_capture_id(parent_capture_id)?;
    validate_capture_id(intent_id)?;
    let empty_draft = if mode == AnnotationIntentMode::Write {
        Some(encrypt_bytes(key, &annotation_intent_aad(intent_id), b"")?)
    } else {
        None
    };
    transaction
        .execute(
            "INSERT INTO pending_annotation_intents (
                parent_capture_id, intent_id, mode, draft_version, draft_nonce,
                draft_ciphertext, created_at_ms, updated_at_ms
             ) VALUES (?1, ?2, ?3, ?4, ?5, ?6, ?7, ?7)",
            params![
                parent_capture_id,
                intent_id,
                mode.as_str(),
                empty_draft.as_ref().map(|draft| draft.version),
                empty_draft.as_ref().map(|draft| draft.nonce.as_slice()),
                empty_draft
                    .as_ref()
                    .map(|draft| draft.ciphertext.as_slice()),
                timestamp,
            ],
        )
        .map_err(|_| CaptureError::StorageUnavailable)?;
    Ok(())
}

fn active_annotation_relation(
    connection: &Connection,
    key: &EncryptionKey,
    device_id: &str,
    parent_capture_id: &str,
    mode: AnnotationIntentMode,
) -> Result<CaptureRelationReference> {
    let intent_id: String = connection
        .query_row(
            "SELECT i.intent_id
             FROM pending_annotation_intents AS i
             JOIN captures AS c ON c.capture_id = i.parent_capture_id
             WHERE i.parent_capture_id = ?1 AND i.mode = ?2
               AND i.consumed_at_ms IS NULL AND i.discarded_at_ms IS NULL
               AND c.device_id = ?3 AND c.deleted_at_ms IS NULL",
            params![parent_capture_id, mode.as_str(), device_id],
            |row| row.get(0),
        )
        .optional()
        .map_err(|_| CaptureError::StorageUnavailable)?
        .ok_or(CaptureError::CaptureNotFound)?;
    validate_capture_id(&intent_id)?;
    let parent = read_capture_by_id(connection, parent_capture_id, device_id)?
        .ok_or(CaptureError::CaptureNotFound)?;
    let decrypted = decrypt_capture_payload(key, &parent)?;
    if decrypted
        .attachment_capture
        .as_ref()
        .map(|attachment| attachment.kind)
        != Some(CaptureEnvelopeKind::Screenshot)
    {
        return Err(CaptureError::UnreadableCapture);
    }
    Ok(CaptureRelationReference {
        relation_id: intent_id,
        parent_capture_id: parent_capture_id.to_owned(),
        kind: CaptureRelationKind::Annotation,
    })
}

fn insert_capture_relation(
    transaction: &rusqlite::Transaction<'_>,
    relation: &CaptureRelationReference,
    child_capture_id: &str,
    timestamp: i64,
) -> Result<()> {
    validate_capture_relation_reference(relation, Some(child_capture_id))?;
    transaction
        .execute(
            "INSERT INTO capture_relations (
                relation_id, parent_capture_id, child_capture_id, kind, created_at_ms,
                updated_at_ms, delivery_state
             ) VALUES (?1, ?2, ?3, ?4, ?5, ?5, 'pending')",
            params![
                relation.relation_id,
                relation.parent_capture_id,
                child_capture_id,
                relation.kind.as_str(),
                timestamp,
            ],
        )
        .map_err(|_| CaptureError::StorageUnavailable)?;
    capture_destination::inherit_annotation_destination(
        transaction,
        &relation.parent_capture_id,
        child_capture_id,
    )?;
    Ok(())
}

fn consume_annotation_intent(
    transaction: &rusqlite::Transaction<'_>,
    parent_capture_id: &str,
    intent_id: &str,
    mode: AnnotationIntentMode,
    timestamp: i64,
) -> Result<()> {
    let changed = transaction
        .execute(
            "UPDATE pending_annotation_intents
             SET consumed_at_ms = ?1, updated_at_ms = ?1
             WHERE parent_capture_id = ?2 AND intent_id = ?3 AND mode = ?4
               AND consumed_at_ms IS NULL AND discarded_at_ms IS NULL",
            params![timestamp, parent_capture_id, intent_id, mode.as_str()],
        )
        .map_err(|_| CaptureError::StorageUnavailable)?;
    if changed != 1 {
        return Err(CaptureError::CaptureNotFound);
    }
    Ok(())
}

fn verify_and_consume_annotation_intent(
    transaction: &rusqlite::Transaction<'_>,
    key: &EncryptionKey,
    device_id: &str,
    relation: &CaptureRelationReference,
    mode: AnnotationIntentMode,
    child_capture_id: &str,
    timestamp: i64,
) -> Result<()> {
    let active = active_annotation_relation(
        transaction,
        key,
        device_id,
        &relation.parent_capture_id,
        mode,
    )?;
    if active != *relation {
        return Err(CaptureError::CaptureNotFound);
    }
    insert_capture_relation(transaction, relation, child_capture_id, timestamp)?;
    consume_annotation_intent(
        transaction,
        &relation.parent_capture_id,
        &relation.relation_id,
        mode,
        timestamp,
    )
}

pub(crate) fn validate_capture_id(capture_id: &str) -> Result<()> {
    Uuid::parse_str(capture_id)
        .map(|_| ())
        .map_err(|_| CaptureError::InvalidCaptureId)
}

fn now_ms() -> Result<i64> {
    SystemTime::now()
        .duration_since(UNIX_EPOCH)
        .map_err(|_| CaptureError::StorageUnavailable)
        .and_then(|duration| {
            i64::try_from(duration.as_millis()).map_err(|_| CaptureError::StorageUnavailable)
        })
}

struct StoredCapture {
    receipt: CaptureReceipt,
    payload_version: i64,
    nonce: Vec<u8>,
    ciphertext: Vec<u8>,
    payload_format: PayloadFormat,
}

struct DecryptedStoredCapture {
    text: String,
    title: Option<String>,
    destination: Option<crate::capture::CaptureDestinationKind>,
    client_name: Option<String>,
    content_format: Option<crate::capture::CaptureContentFormat>,
    browser_selection: Option<BrowserSelectionCapture>,
    source_observation: Option<SourceObservationCapture>,
    attachment_capture: Option<crate::capture::DecodedAttachmentCapture>,
    raw_envelope: Zeroizing<Vec<u8>>,
}

fn decrypt_capture_payload(
    key: &EncryptionKey,
    stored: &StoredCapture,
) -> Result<DecryptedStoredCapture> {
    let mut plaintext = decrypt_bytes(
        key,
        &stored.receipt.capture_id,
        stored.payload_version,
        &stored.nonce,
        &stored.ciphertext,
    )?;
    let raw_envelope = Zeroizing::new(plaintext.to_vec());
    let decoded =
        crate::capture::decode_capture_payload_details(stored.payload_format, &plaintext)?;
    plaintext.zeroize();
    Ok(DecryptedStoredCapture {
        text: decoded.text,
        title: decoded.title,
        destination: decoded.destination,
        client_name: decoded.client_name,
        content_format: decoded.content_format,
        browser_selection: decoded.browser_selection,
        source_observation: decoded.source_observation,
        attachment_capture: decoded.attachment_capture,
        raw_envelope,
    })
}

fn read_capture_by_idempotency(
    connection: &Connection,
    idempotency_key: &str,
) -> Result<Option<StoredCapture>> {
    connection
        .query_row(
            "SELECT c.capture_id, c.created_at_ms, c.delivery_state, c.idempotency_key,
                    c.payload_version, c.payload_nonce, c.payload_ciphertext,
                    f.payload_format
             FROM captures AS c
             LEFT JOIN capture_payload_formats AS f ON f.capture_id = c.capture_id
             WHERE c.idempotency_key = ?1",
            [idempotency_key],
            |row| {
                Ok(StoredCapture {
                    receipt: receipt_from_row(row)?,
                    payload_version: row.get(4)?,
                    nonce: row.get(5)?,
                    ciphertext: row.get(6)?,
                    payload_format: PayloadFormat::from_db(row.get(7)?).map_err(to_sql_error)?,
                })
            },
        )
        .optional()
        .map_err(|_| CaptureError::StorageUnavailable)
}

fn read_capture_by_id(
    connection: &Connection,
    capture_id: &str,
    device_id: &str,
) -> Result<Option<StoredCapture>> {
    connection
        .query_row(
            "SELECT c.capture_id, c.created_at_ms, c.delivery_state, c.idempotency_key,
                    c.payload_version, c.payload_nonce, c.payload_ciphertext,
                    f.payload_format
             FROM captures AS c
             LEFT JOIN capture_payload_formats AS f ON f.capture_id = c.capture_id
             WHERE c.capture_id = ?1 AND c.device_id = ?2 AND c.deleted_at_ms IS NULL",
            params![capture_id, device_id],
            |row| {
                Ok(StoredCapture {
                    receipt: receipt_from_row(row)?,
                    payload_version: row.get(4)?,
                    nonce: row.get(5)?,
                    ciphertext: row.get(6)?,
                    payload_format: PayloadFormat::from_db(row.get(7)?).map_err(to_sql_error)?,
                })
            },
        )
        .optional()
        .map_err(|_| CaptureError::StorageUnavailable)
}

struct StoredKeyCanary {
    version: i64,
    nonce: Vec<u8>,
    ciphertext: Vec<u8>,
}

struct StoredRecoveryCollision {
    capture_id: String,
    created_at_ms: i64,
    idempotency_key: String,
    payload_version: i64,
    nonce: Vec<u8>,
    ciphertext: Vec<u8>,
    payload_format: PayloadFormat,
    append_intent_exists: bool,
    append_acknowledged_at_ms: Option<i64>,
}

fn read_recovery_collision(
    connection: &Connection,
    capture_id: &str,
    idempotency_key: &str,
) -> Result<Vec<StoredRecoveryCollision>> {
    let mut statement = connection
        .prepare(
            "SELECT c.capture_id, c.created_at_ms, c.updated_at_ms, c.idempotency_key,
                    c.payload_version, c.payload_nonce, c.payload_ciphertext,
                    f.payload_format, i.capture_id, i.acknowledged_at_ms
             FROM captures AS c
             LEFT JOIN capture_payload_formats AS f ON f.capture_id = c.capture_id
             LEFT JOIN append_intents AS i ON i.capture_id = c.capture_id
             WHERE c.capture_id = ?1 OR c.idempotency_key = ?2",
        )
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    let rows = statement
        .query_map(params![capture_id, idempotency_key], |row| {
            Ok(StoredRecoveryCollision {
                capture_id: row.get(0)?,
                created_at_ms: row.get(1)?,
                idempotency_key: row.get(3)?,
                payload_version: row.get(4)?,
                nonce: row.get(5)?,
                ciphertext: row.get(6)?,
                payload_format: PayloadFormat::from_db(row.get(7)?).map_err(to_sql_error)?,
                append_intent_exists: row.get::<_, Option<String>>(8)?.is_some(),
                append_acknowledged_at_ms: row.get(9)?,
            })
        })
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    rows.collect::<std::result::Result<Vec<_>, _>>()
        .map_err(|_| CaptureError::RecoveryUnavailable)
}

fn existing_append_intent_state(
    existing: &StoredRecoveryCollision,
    browser_selection: Option<&BrowserSelectionCapture>,
    source_observation: Option<&SourceObservationCapture>,
) -> Result<crate::recovery::ArchivedAppendIntent> {
    let is_append = payload_appends_to_draft(browser_selection, source_observation);
    match (
        is_append,
        existing.append_intent_exists,
        existing.append_acknowledged_at_ms,
    ) {
        (false, false, None) => Ok(crate::recovery::ArchivedAppendIntent::None),
        (true, true, None) => Ok(crate::recovery::ArchivedAppendIntent::Pending),
        (true, true, Some(_)) => Ok(crate::recovery::ArchivedAppendIntent::Acknowledged),
        _ => Err(CaptureError::InvalidRecoveryArchive),
    }
}

fn payload_appends_to_draft(
    browser_selection: Option<&BrowserSelectionCapture>,
    source_observation: Option<&SourceObservationCapture>,
) -> bool {
    browser_selection.map(|selection| selection.action) == Some(BrowserCaptureAction::AppendToDraft)
        || source_observation.is_some_and(SourceObservationCapture::appends_to_draft)
}

/// Existing acknowledgement is monotonic: an acknowledged destination is never
/// made pending by an older archive, while an acknowledged archive may safely
/// advance a matching pending destination.
fn reconcile_append_intent(
    transaction: &rusqlite::Transaction<'_>,
    capture_id: &str,
    existing: crate::recovery::ArchivedAppendIntent,
    archived: crate::recovery::ArchivedAppendIntent,
) -> Result<()> {
    use crate::recovery::ArchivedAppendIntent::{Acknowledged, None, Pending};

    match (existing, archived) {
        (None, None)
        | (Pending, Pending)
        | (Acknowledged, Acknowledged)
        | (Acknowledged, Pending) => Ok(()),
        (Pending, Acknowledged) => {
            let changed = transaction
                .execute(
                    "UPDATE append_intents
                     SET acknowledged_at_ms = COALESCE(acknowledged_at_ms, ?1)
                     WHERE capture_id = ?2",
                    params![now_ms()?, capture_id],
                )
                .map_err(|_| CaptureError::RecoveryUnavailable)?;
            if changed == 1 {
                Ok(())
            } else {
                Err(CaptureError::InvalidRecoveryArchive)
            }
        }
        _ => Err(CaptureError::InvalidRecoveryArchive),
    }
}

#[cfg(test)]
mod tests {
    use std::{
        cell::Cell,
        fs,
        io::{Cursor, Read},
        sync::{Arc, Barrier},
        thread,
    };

    #[cfg(unix)]
    use std::os::unix::fs::PermissionsExt;

    use super::*;
    use crate::{
        capture::{AttachmentRole, CaptureEnvelopeKind},
        crypto::encrypt_text,
        error::CaptureError,
        key_store::TestKeyProvider,
    };

    fn test_key() -> TestKeyProvider {
        TestKeyProvider::new([42_u8; 32])
    }

    fn spool_path(directory: &tempfile::TempDir) -> PathBuf {
        directory.path().join("state").join("capture.sqlite3")
    }

    fn readonly_connection(path: &Path) -> Connection {
        Connection::open_with_flags(path, OpenFlags::SQLITE_OPEN_READ_ONLY)
            .expect("open read-only SQLite connection")
    }

    fn optional_file_bytes(path: &Path) -> Option<Vec<u8>> {
        match fs::read(path) {
            Ok(bytes) => Some(bytes),
            Err(error) if error.kind() == std::io::ErrorKind::NotFound => None,
            Err(error) => panic!("read {}: {error}", path.display()),
        }
    }

    fn sqlite_sidecar_path(path: &Path, suffix: &str) -> PathBuf {
        PathBuf::from(format!("{}{}", path.display(), suffix))
    }

    fn recovery_path(directory: &tempfile::TempDir) -> PathBuf {
        directory.path().join("recovery.ccra")
    }

    fn capture_count(connection: &Connection) -> i64 {
        connection
            .query_row("SELECT COUNT(*) FROM captures", [], |row| row.get(0))
            .expect("capture count")
    }

    fn insert_capture_for_recovery_collision<K: KeyProvider>(
        spool: &Spool<K>,
        capture_id: &str,
        created_at_ms: i64,
        text: &str,
    ) {
        let encrypted = encrypt_text(&spool.key, capture_id, text).expect("encrypt collision");
        spool
            .connection()
            .execute(
                "INSERT INTO captures (
                    capture_id, device_id, idempotency_key, created_at_ms, updated_at_ms,
                    payload_version, payload_nonce, payload_ciphertext, delivery_state
                ) VALUES (?1, ?2, ?3, ?4, ?4, ?5, ?6, ?7, ?8)",
                params![
                    capture_id,
                    spool.device_id,
                    format!("compass:{capture_id}"),
                    created_at_ms,
                    encrypted.version,
                    encrypted.nonce,
                    encrypted.ciphertext,
                    DeliveryState::Pending.as_str(),
                ],
            )
            .expect("insert collision");
    }

    fn sqlite_artifact_snapshot(path: &Path) -> (Vec<u8>, Option<Vec<u8>>, Option<Vec<u8>>) {
        (
            fs::read(path).expect("database bytes"),
            optional_file_bytes(&sqlite_sidecar_path(path, "-wal")),
            optional_file_bytes(&sqlite_sidecar_path(path, "-shm")),
        )
    }

    // `-shm` contains SQLite's process-local reader locks and may legitimately
    // change after a read-only collision check. The database and WAL are the
    // durable byte-level state that an invalid recovery archive must not alter.
    fn sqlite_durable_artifact_snapshot(path: &Path) -> (Vec<u8>, Option<Vec<u8>>) {
        (
            fs::read(path).expect("database bytes"),
            optional_file_bytes(&sqlite_sidecar_path(path, "-wal")),
        )
    }

    fn attachment_store_snapshot(path: &Path) -> Vec<(String, Vec<u8>)> {
        let root = attachment_root(path.parent().expect("spool parent"));
        let mut files = Vec::new();
        for directory in [".staging", "blobs"] {
            let directory_path = root.join(directory);
            if !directory_path.exists() {
                continue;
            }
            for entry in fs::read_dir(directory_path).expect("attachment directory") {
                let entry = entry.expect("attachment entry");
                files.push((
                    format!("{directory}/{}", entry.file_name().to_string_lossy()),
                    fs::read(entry.path()).expect("attachment bytes"),
                ));
            }
        }
        files.sort_by(|left, right| left.0.cmp(&right.0));
        files
    }

    fn schema_snapshot(connection: &Connection) -> Vec<(String, String)> {
        let mut statement = connection
            .prepare(
                "SELECT type, name FROM sqlite_master
                 WHERE type IN ('table', 'index') ORDER BY type, name",
            )
            .expect("schema statement");
        statement
            .query_map([], |row| Ok((row.get(0)?, row.get(1)?)))
            .expect("schema query")
            .collect::<std::result::Result<Vec<_>, _>>()
            .expect("schema rows")
    }

    fn browser_selection(action: BrowserCaptureAction) -> BrowserSelectionCapture {
        BrowserSelectionCapture {
            action,
            selection_text: "private browser selection".to_owned(),
            quote_prefix: Some("private quote prefix".to_owned()),
            quote_suffix: Some("private quote suffix".to_owned()),
            page_url: Some("https://example.test/private-page".to_owned()),
            title: Some("private browser title".to_owned()),
            frame_url: Some("https://example.test/private-frame".to_owned()),
            producer: crate::capture::BrowserProducer::Chrome,
            extension_id: "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa".to_owned(),
            method: crate::capture::BrowserCaptureMethod::WebextensionContextMenu,
        }
    }

    fn attachment_descriptor(
        attachment_id: &str,
        role: AttachmentRole,
        media_type: &str,
        bytes: &[u8],
    ) -> AttachmentDescriptor {
        use sha2::Digest as _;

        AttachmentDescriptor {
            attachment_id: attachment_id.to_owned(),
            role,
            media_type: media_type.to_owned(),
            expected_size: u64::try_from(bytes.len()).expect("test attachment length"),
            sha256: sha2::Sha256::digest(bytes)
                .iter()
                .map(|byte| format!("{byte:02x}"))
                .collect(),
            filename: Some("private-capture.bin".to_owned()),
            dimensions: None,
            duration_ms: None,
        }
    }

    fn accepted_attachment(outcome: AttachmentCaptureSaveOutcome) -> CaptureReceipt {
        match outcome {
            AttachmentCaptureSaveOutcome::Committed(receipt)
            | AttachmentCaptureSaveOutcome::RepairPending(receipt) => receipt,
        }
    }

    fn append_authenticated_v4_attachment_record(
        payload: &mut Vec<u8>,
        capture_id: &str,
        created_at_ms: i64,
        idempotency_key: &str,
        descriptor: &AttachmentDescriptor,
        bytes: &[u8],
    ) {
        let envelope = encode_attachment_capture(
            CaptureEnvelopeKind::Screenshot,
            Some("authenticated v4 attachment record"),
            vec![descriptor.clone()],
        )
        .expect("attachment envelope");
        let descriptor_json = serde_json::to_vec(descriptor).expect("descriptor JSON");
        let mut record = Vec::new();
        record.push(PayloadFormat::EnvelopeV1.archive_tag());
        // `ArchivedAppendIntent::None` is archive tag zero.
        record.push(0);
        record.extend_from_slice(
            &u16::try_from(idempotency_key.len())
                .expect("idempotency key length")
                .to_be_bytes(),
        );
        record.extend_from_slice(idempotency_key.as_bytes());
        record.extend_from_slice(
            &u32::try_from(envelope.len())
                .expect("capture envelope length")
                .to_be_bytes(),
        );
        record.extend_from_slice(&envelope);
        record.extend_from_slice(&1_u16.to_be_bytes());
        record.extend_from_slice(
            &u32::try_from(descriptor_json.len())
                .expect("descriptor JSON length")
                .to_be_bytes(),
        );
        record.extend_from_slice(&descriptor_json);
        record.extend_from_slice(
            &u64::try_from(bytes.len())
                .expect("attachment byte length")
                .to_be_bytes(),
        );
        record.extend_from_slice(bytes);

        payload.extend_from_slice(
            Uuid::parse_str(capture_id)
                .expect("capture UUID")
                .as_bytes(),
        );
        payload.extend_from_slice(&created_at_ms.to_be_bytes());
        payload.extend_from_slice(&created_at_ms.to_be_bytes());
        payload.extend_from_slice(
            &u32::try_from(record.len())
                .expect("record length")
                .to_be_bytes(),
        );
        payload.extend_from_slice(&record);
    }

    #[test]
    fn attachment_spool_keeps_synthetic_audio_and_png_encrypted_after_ack() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        let audio = b"synthetic-audio-private-sentinel".to_vec();
        let png = [
            b"synthetic-png-private-sentinel".as_slice(),
            &[8_u8; 65_537],
        ]
        .concat();
        let audio_descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000111",
            AttachmentRole::Audio,
            "audio/ogg",
            &audio,
        );
        let png_descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000112",
            AttachmentRole::Screenshot,
            "image/png",
            &png,
        );
        let receipt = spool
            .save_attachment_capture_inputs(
                CaptureEnvelopeKind::Mixed,
                Some("private structured note"),
                vec![
                    AttachmentInput {
                        descriptor: audio_descriptor.clone(),
                        reader: Box::new(Cursor::new(audio.clone())) as Box<dyn Read>,
                    },
                    AttachmentInput {
                        descriptor: png_descriptor.clone(),
                        reader: Box::new(Cursor::new(png.clone())) as Box<dyn Read>,
                    },
                ],
            )
            .expect("save encrypted attachments");

        let restored = spool
            .get_capture(&receipt.capture_id)
            .expect("read capture");
        assert_eq!(restored.text, "private structured note");
        assert_eq!(
            restored
                .attachment_capture
                .as_ref()
                .expect("attachment envelope")
                .attachments,
            vec![audio_descriptor.clone(), png_descriptor.clone()]
        );
        for suffix in ["", "-wal", "-shm"] {
            let candidate = PathBuf::from(format!("{}{}", path.display(), suffix));
            if candidate.exists() {
                let bytes = fs::read(candidate).expect("SQLite bytes");
                let plaintext = String::from_utf8_lossy(&bytes);
                for sentinel in [
                    "synthetic-audio-private-sentinel",
                    "synthetic-png-private-sentinel",
                    "private-capture.bin",
                    "private structured note",
                ] {
                    assert!(!plaintext.contains(sentinel), "found plaintext {sentinel}");
                }
            }
        }

        let attachment_root = attachment_root(path.parent().expect("spool parent"));
        for entry in fs::read_dir(attachment_root.join("blobs")).expect("blob directory") {
            let bytes = fs::read(entry.expect("blob entry").path()).expect("encrypted blob");
            assert!(!String::from_utf8_lossy(&bytes).contains("synthetic-audio-private-sentinel"));
            assert!(!String::from_utf8_lossy(&bytes).contains("synthetic-png-private-sentinel"));
        }
        assert_eq!(
            spool
                .export_recovery_archive(&recovery_path(&directory), "recovery password")
                .expect("attachment-aware export"),
            1
        );
        let recovery_bytes = fs::read(recovery_path(&directory)).expect("archive bytes");
        assert!(
            !String::from_utf8_lossy(&recovery_bytes).contains("synthetic-audio-private-sentinel")
        );

        let mut uploaded_audio = spool
            .attachment_upload(&receipt.capture_id, audio_descriptor.clone())
            .expect("open audio upload");
        let mut recovered_audio = Vec::new();
        uploaded_audio
            .reader
            .read_to_end(&mut recovered_audio)
            .expect("stream audio");
        assert_eq!(recovered_audio, audio);
        let mut uploaded_png = spool
            .attachment_upload(&receipt.capture_id, png_descriptor.clone())
            .expect("open png upload");
        let mut recovered_png = Vec::new();
        uploaded_png
            .reader
            .read_to_end(&mut recovered_png)
            .expect("stream png");
        assert_eq!(recovered_png, png);

        spool
            .record_attachment_uploaded(&receipt.capture_id, &audio_descriptor.attachment_id, false)
            .expect("persist audio receipt");
        spool
            .record_attachment_uploaded(&receipt.capture_id, &png_descriptor.attachment_id, false)
            .expect("persist png receipt");
        spool
            .mark_delivery_committed(&receipt.capture_id, &receipt.capture_id, "committed", false)
            .expect("commit acknowledgement");
        let retained_rows: i64 = spool
            .connection()
            .query_row(
                "SELECT COUNT(*) FROM capture_attachments
                 WHERE capture_id = ?1 AND state = 'acknowledged'",
                [&receipt.capture_id],
                |row| row.get(0),
            )
            .expect("acknowledged attachment rows");
        assert_eq!(retained_rows, 2);
        let upload_receipts: i64 = spool
            .connection()
            .query_row(
                "SELECT COUNT(*) FROM capture_attachment_delivery_receipts
                 WHERE capture_id = ?1 AND step = 'uploaded'",
                [&receipt.capture_id],
                |row| row.get(0),
            )
            .expect("durable upload receipts");
        assert_eq!(upload_receipts, 2);
        assert_eq!(
            fs::read_dir(attachment_root.join("blobs"))
                .expect("blob directory after acknowledgement")
                .count(),
            2
        );
    }

    #[test]
    fn recovery_v4_round_trips_acknowledged_attachment_evidence_exactly() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let source_path = directory.path().join("source").join("capture.sqlite3");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let audio = b"recovery-v4-audio-private-sentinel".to_vec();
        let png = b"recovery-v4-png-private-sentinel".to_vec();
        let audio_descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000181",
            AttachmentRole::Audio,
            "audio/ogg",
            &audio,
        );
        let png_descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000182",
            AttachmentRole::Screenshot,
            "image/png",
            &png,
        );
        let receipt = {
            let mut source = Spool::open(&source_path, test_key()).expect("source spool");
            let receipt = source
                .save_attachment_capture_inputs(
                    CaptureEnvelopeKind::Mixed,
                    Some("private recovery-v4 note"),
                    vec![
                        AttachmentInput {
                            descriptor: audio_descriptor.clone(),
                            reader: Box::new(Cursor::new(audio.clone())) as Box<dyn Read>,
                        },
                        AttachmentInput {
                            descriptor: png_descriptor.clone(),
                            reader: Box::new(Cursor::new(png.clone())) as Box<dyn Read>,
                        },
                    ],
                )
                .expect("save source evidence");
            for descriptor in [&audio_descriptor, &png_descriptor] {
                source
                    .record_attachment_uploaded(
                        &receipt.capture_id,
                        &descriptor.attachment_id,
                        false,
                    )
                    .expect("upload receipt");
            }
            source
                .mark_delivery_committed(
                    &receipt.capture_id,
                    &receipt.capture_id,
                    "committed",
                    false,
                )
                .expect("server acknowledgement");
            assert_eq!(
                source
                    .connection()
                    .query_row(
                        "SELECT COUNT(*) FROM capture_attachments
                         WHERE capture_id = ?1 AND state = 'acknowledged'",
                        [&receipt.capture_id],
                        |row| row.get::<_, i64>(0),
                    )
                    .expect("acknowledged rows"),
                2
            );
            assert_eq!(
                source
                    .export_recovery_archive(&archive_path, "recovery password")
                    .expect("v4 export"),
                1
            );
            receipt
        };
        let archive_bytes = fs::read(&archive_path).expect("archive");
        for sentinel in [
            "recovery-v4-audio-private-sentinel",
            "recovery-v4-png-private-sentinel",
            "private recovery-v4 note",
            "private-capture.bin",
        ] {
            assert!(!String::from_utf8_lossy(&archive_bytes).contains(sentinel));
        }

        let mut destination =
            Spool::open(&destination_path, TestKeyProvider::new([9_u8; 32])).expect("destination");
        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect("v4 import"),
            (1, 0)
        );
        let restored = destination
            .get_capture(&receipt.capture_id)
            .expect("restored capture");
        assert_eq!(restored.text, "private recovery-v4 note");
        assert_eq!(
            restored
                .attachment_capture
                .expect("restored attachments")
                .attachments,
            vec![audio_descriptor.clone(), png_descriptor.clone()]
        );
        for (descriptor, expected) in [(audio_descriptor, audio), (png_descriptor, png)] {
            let mut upload = destination
                .attachment_upload(&receipt.capture_id, descriptor)
                .expect("restored attachment upload");
            let mut recovered = Vec::new();
            upload
                .reader
                .read_to_end(&mut recovered)
                .expect("read restored attachment");
            assert_eq!(recovered, expected);
        }
        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect("exact v4 replay"),
            (0, 1)
        );
    }

    #[test]
    fn recovery_v4_partial_publication_is_restart_recoverable_without_data_loss() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let source_path = directory.path().join("source").join("capture.sqlite3");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let audio = b"v4 partial publication audio".to_vec();
        let png = b"v4 partial publication image".to_vec();
        let audio_descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000183",
            AttachmentRole::Audio,
            "audio/ogg",
            &audio,
        );
        let png_descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000184",
            AttachmentRole::Screenshot,
            "image/png",
            &png,
        );
        let receipt = {
            let mut source = Spool::open(&source_path, test_key()).expect("source");
            let receipt = source
                .save_attachment_capture_inputs(
                    CaptureEnvelopeKind::Mixed,
                    None,
                    vec![
                        AttachmentInput {
                            descriptor: audio_descriptor.clone(),
                            reader: Box::new(Cursor::new(audio.clone())) as Box<dyn Read>,
                        },
                        AttachmentInput {
                            descriptor: png_descriptor.clone(),
                            reader: Box::new(Cursor::new(png.clone())) as Box<dyn Read>,
                        },
                    ],
                )
                .expect("save source");
            source
                .export_recovery_archive(&archive_path, "recovery password")
                .expect("export source");
            receipt
        };
        let mut destination =
            Spool::open(&destination_path, TestKeyProvider::new([9_u8; 32])).expect("destination");
        let attempts = Cell::new(0_u8);
        assert_eq!(
            destination
                .import_recovery_archive_with_publisher(
                    &archive_path,
                    "recovery password",
                    |root, staged_name, storage_name| {
                        attempts.set(attempts.get() + 1);
                        if attempts.get() == 2 {
                            return Err(CaptureError::StorageUnavailable);
                        }
                        publish_staged(root, staged_name, storage_name)
                    },
                )
                .expect_err("second publication fails after durable import"),
            CaptureError::StorageUnavailable
        );
        assert_eq!(
            destination
                .connection()
                .query_row(
                    "SELECT COUNT(*) FROM capture_attachments
                     WHERE capture_id = ?1",
                    [&receipt.capture_id],
                    |row| row.get::<_, i64>(0),
                )
                .expect("durable attachment rows"),
            2
        );
        assert_eq!(
            destination
                .connection()
                .query_row(
                    "SELECT COUNT(*) FROM capture_attachments
                     WHERE capture_id = ?1 AND state = 'staged'",
                    [&receipt.capture_id],
                    |row| row.get::<_, i64>(0),
                )
                .expect("staged recovery journal"),
            1
        );
        assert_eq!(attachment_store_snapshot(&destination_path).len(), 2);
        drop(destination);

        let reopened =
            Spool::open(&destination_path, TestKeyProvider::new([9_u8; 32])).expect("repair");
        for (descriptor, expected) in [(audio_descriptor, audio), (png_descriptor, png)] {
            let mut upload = reopened
                .attachment_upload(&receipt.capture_id, descriptor)
                .expect("recovered upload");
            let mut actual = Vec::new();
            upload
                .reader
                .read_to_end(&mut actual)
                .expect("recovered bytes");
            assert_eq!(actual, expected);
        }
    }

    #[test]
    fn recovery_v4_corruption_and_attachment_collision_leave_destination_byte_for_byte_unchanged() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let source_path = directory.path().join("source").join("capture.sqlite3");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let collision_path = directory.path().join("collision.ccra");
        let bytes = b"v4 collision attachment private bytes".to_vec();
        let descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000185",
            AttachmentRole::Screenshot,
            "image/png",
            &bytes,
        );
        let receipt = {
            let mut source = Spool::open(&source_path, test_key()).expect("source");
            let receipt = source
                .save_attachment_capture(
                    CaptureEnvelopeKind::Screenshot,
                    Some("v4 collision note"),
                    AttachmentInput {
                        descriptor: descriptor.clone(),
                        reader: Cursor::new(bytes.clone()),
                    },
                )
                .expect("save source");
            source
                .export_recovery_archive(&archive_path, "recovery password")
                .expect("export source");
            receipt
        };
        let mut destination =
            Spool::open(&destination_path, TestKeyProvider::new([9_u8; 32])).expect("destination");
        destination
            .import_recovery_archive(&archive_path, "recovery password")
            .expect("initial import");
        let db_before = sqlite_durable_artifact_snapshot(&destination_path);
        let blobs_before = attachment_store_snapshot(&destination_path);

        let mut corrupted = fs::read(&archive_path).expect("archive bytes");
        corrupted[crate::recovery::ARCHIVE_HEADER_LENGTH] ^= 1;
        fs::write(&collision_path, corrupted).expect("corrupt archive");
        assert_eq!(
            destination
                .import_recovery_archive(&collision_path, "recovery password")
                .expect_err("outer-AEAD corruption"),
            CaptureError::InvalidRecoveryArchive
        );
        assert_eq!(
            sqlite_durable_artifact_snapshot(&destination_path),
            db_before
        );
        assert_eq!(attachment_store_snapshot(&destination_path), blobs_before);
        fs::remove_file(&collision_path).expect("remove corrupted test archive");

        let mut captures =
            read_recovery_archive(&archive_path, "recovery password").expect("read v4 archive");
        let capture = captures.first_mut().expect("one capture");
        capture.attachments[0].bytes[0] ^= 1;
        capture.attachments[0].descriptor.sha256 = {
            use sha2::Digest as _;
            sha2::Sha256::digest(&*capture.attachments[0].bytes)
                .iter()
                .map(|byte| format!("{byte:02x}"))
                .collect()
        };
        capture.payload = Zeroizing::new(
            encode_attachment_capture(
                CaptureEnvelopeKind::Screenshot,
                Some(&capture.text),
                capture
                    .attachments
                    .iter()
                    .map(|attachment| attachment.descriptor.clone())
                    .collect(),
            )
            .expect("changed attachment envelope"),
        );
        write_recovery_archive(&collision_path, captures, "recovery password")
            .expect("write collision archive");
        assert_eq!(
            destination
                .import_recovery_archive(&collision_path, "recovery password")
                .expect_err("different attachment collision"),
            CaptureError::InvalidRecoveryArchive
        );
        assert_eq!(
            sqlite_durable_artifact_snapshot(&destination_path),
            db_before
        );
        assert_eq!(attachment_store_snapshot(&destination_path), blobs_before);
        assert!(destination.get_capture(&receipt.capture_id).is_ok());
    }

    #[test]
    fn attachment_restart_recovers_an_interrupted_per_attachment_publication() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let bytes = b"restart-private-png".to_vec();
        let descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000113",
            AttachmentRole::Screenshot,
            "image/png",
            &bytes,
        );
        let receipt = {
            let mut spool = Spool::open(&path, test_key()).expect("open spool");
            let receipt = spool
                .save_attachment_capture(
                    CaptureEnvelopeKind::Screenshot,
                    None,
                    AttachmentInput {
                        descriptor: descriptor.clone(),
                        reader: Cursor::new(bytes.clone()),
                    },
                )
                .expect("save attachment");
            let storage_name: String = spool
                .connection()
                .query_row(
                    "SELECT storage_name FROM capture_attachments
                     WHERE capture_id = ?1 AND attachment_id = ?2",
                    params![receipt.capture_id, descriptor.attachment_id],
                    |row| row.get(0),
                )
                .expect("storage name");
            let staged_name = format!("{storage_name}.part");
            let root = spool.attachment_root.clone();
            fs::rename(
                root.join("blobs").join(format!("{storage_name}.ccat")),
                root.join(".staging").join(&staged_name),
            )
            .expect("simulate crash before publication");
            spool
                .connection()
                .execute(
                    "UPDATE capture_attachments
                     SET state = 'staged', staged_name = ?1
                     WHERE capture_id = ?2 AND attachment_id = ?3",
                    params![staged_name, receipt.capture_id, descriptor.attachment_id],
                )
                .expect("simulate durable staged row");
            receipt
        };
        let reopened = Spool::open(&path, test_key()).expect("repair on restart");
        let mut upload = reopened
            .attachment_upload(&receipt.capture_id, descriptor)
            .expect("repaired upload");
        let mut recovered = Vec::new();
        upload
            .reader
            .read_to_end(&mut recovered)
            .expect("read repaired blob");
        assert_eq!(recovered, bytes);
    }

    #[test]
    fn partial_attachment_publication_never_deletes_the_committed_staging_journal() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        let audio = b"first committed attachment".to_vec();
        let png = b"second staged attachment".to_vec();
        let audio_descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000114",
            AttachmentRole::Audio,
            "audio/ogg",
            &audio,
        );
        let png_descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000115",
            AttachmentRole::Screenshot,
            "image/png",
            &png,
        );
        let capture_id = Uuid::now_v7().to_string();
        let root = spool.attachment_root.clone();
        let first = stage_from_reader(
            &root,
            &spool.key,
            &capture_id,
            &audio_descriptor,
            &mut Cursor::new(audio.clone()),
        )
        .expect("stage first attachment");
        let second = stage_from_reader(
            &root,
            &spool.key,
            &capture_id,
            &png_descriptor,
            &mut Cursor::new(png.clone()),
        )
        .expect("stage second attachment");
        // Inject a collision only for the second publication. The first
        // publish must have succeeded when this returns its post-commit error.
        let blocked_final = root
            .join("blobs")
            .join(format!("{}.ccat", second.storage_name));
        fs::write(&blocked_final, b"collision").expect("inject second publish failure");
        // The repair that follows a failed publication fails too, as it would
        // if Capture stopped here, so that the restart has the work to do.
        spool.fail_attachment_repair_for_test(true);
        let envelope = encode_attachment_capture(
            CaptureEnvelopeKind::Mixed,
            None,
            vec![audio_descriptor.clone(), png_descriptor.clone()],
        )
        .expect("envelope");
        let outcome = spool.save_staged_attachment_capture(
            capture_id.clone(),
            format!("compass:{capture_id}"),
            envelope,
            &[
                (audio_descriptor.clone(), first.clone()),
                (png_descriptor.clone(), second.clone()),
            ],
            None,
            false,
            None,
        );
        assert!(matches!(
            outcome,
            Err(StagedAttachmentSaveError::AfterCommit {
                error: CaptureError::StorageUnavailable,
                ..
            })
        ));
        assert!(blob_exists(&root, &first.storage_name).expect("first final exists"));
        assert!(staged_exists(&root, &second.staged_name).expect("second journal remains"));
        let durable_rows: i64 = spool
            .connection()
            .query_row(
                "SELECT COUNT(*) FROM capture_attachments WHERE capture_id = ?1",
                [&capture_id],
                |row| row.get(0),
            )
            .expect("durable attachment rows");
        assert_eq!(durable_rows, 2);

        fs::remove_file(&blocked_final).expect("clear injected collision");
        drop(spool);
        let reopened = Spool::open(&path, test_key()).expect("restart repairs staged journal");
        for (descriptor, expected) in [(audio_descriptor, audio), (png_descriptor, png)] {
            let mut upload = reopened
                .attachment_upload(&capture_id, descriptor)
                .expect("repaired attachment opens");
            let mut recovered = Vec::new();
            upload
                .reader
                .read_to_end(&mut recovered)
                .expect("read repaired attachment");
            assert_eq!(recovered, expected);
        }
    }

    #[test]
    fn recovery_import_rejects_authenticated_attachment_envelopes_without_mutation() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let mut destination = Spool::open(&destination_path, test_key()).expect("destination");
        destination
            .save_text_capture("existing recovery record")
            .expect("existing capture");
        let before = sqlite_artifact_snapshot(&destination_path);

        let capture_id = "01993a2c-0d40-7000-9000-000000000116";
        let bytes = b"unarchivable attachment bytes";
        let descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000117",
            AttachmentRole::Screenshot,
            "image/png",
            bytes,
        );
        let inner =
            encode_attachment_capture(CaptureEnvelopeKind::Screenshot, None, vec![descriptor])
                .expect("attachment envelope");
        let idempotency_key = format!("compass:{capture_id}");
        let mut record = Vec::new();
        record.push(PayloadFormat::EnvelopeV1.archive_tag());
        // `ArchivedAppendIntent::None` is archive tag zero.
        record.push(0);
        record.extend_from_slice(
            &u16::try_from(idempotency_key.len())
                .expect("idempotency key length")
                .to_be_bytes(),
        );
        record.extend_from_slice(idempotency_key.as_bytes());
        record.extend_from_slice(&inner);
        let mut payload = Vec::new();
        payload.extend_from_slice(b"CCAP");
        payload.push(3);
        payload.extend_from_slice(&1_u32.to_be_bytes());
        payload.extend_from_slice(
            Uuid::parse_str(capture_id)
                .expect("capture UUID")
                .as_bytes(),
        );
        payload.extend_from_slice(&1_i64.to_be_bytes());
        payload.extend_from_slice(&1_i64.to_be_bytes());
        payload.extend_from_slice(
            &u32::try_from(record.len())
                .expect("record length")
                .to_be_bytes(),
        );
        payload.extend_from_slice(&record);
        let archive = crate::recovery::archive_from_payload_for_test(payload, "recovery password")
            .expect("authenticated archive");
        fs::write(&archive_path, archive).expect("archive file");

        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect_err("attachment envelope is unsupported before archive v4"),
            CaptureError::InvalidRecoveryArchive
        );
        assert_eq!(sqlite_artifact_snapshot(&destination_path), before);
        assert_eq!(capture_count(destination.connection()), 1);
    }

    #[test]
    fn recovery_v4_rejects_duplicate_archive_idempotency_keys_without_mutation() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let mut destination = Spool::open(&destination_path, test_key()).expect("destination");
        destination
            .save_text_capture("existing recovery record")
            .expect("existing capture");
        let db_before = sqlite_artifact_snapshot(&destination_path);
        let attachments_before = attachment_store_snapshot(&destination_path);

        let first_capture_id = "01993a2c-0d40-7000-9000-000000000261";
        let second_capture_id = "01993a2c-0d40-7000-9000-000000000262";
        let shared_idempotency_key = format!("compass:{first_capture_id}");
        let first_bytes = b"first authenticated duplicate-key attachment";
        let second_bytes = b"second authenticated duplicate-key attachment";
        let first_descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000263",
            AttachmentRole::Screenshot,
            "image/png",
            first_bytes,
        );
        let second_descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000264",
            AttachmentRole::Screenshot,
            "image/png",
            second_bytes,
        );
        let mut payload = Vec::from(&b"CCAP"[..]);
        payload.push(4);
        payload.extend_from_slice(&2_u32.to_be_bytes());
        append_authenticated_v4_attachment_record(
            &mut payload,
            first_capture_id,
            1,
            &shared_idempotency_key,
            &first_descriptor,
            first_bytes,
        );
        append_authenticated_v4_attachment_record(
            &mut payload,
            second_capture_id,
            2,
            &shared_idempotency_key,
            &second_descriptor,
            second_bytes,
        );
        let archive = crate::recovery::archive_from_payload_for_test(payload, "recovery password")
            .expect("authenticated v4 archive");
        fs::write(&archive_path, archive).expect("archive file");

        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect_err("archive-wide duplicate idempotency key"),
            CaptureError::InvalidRecoveryArchive
        );
        assert_eq!(sqlite_artifact_snapshot(&destination_path), db_before);
        assert_eq!(
            attachment_store_snapshot(&destination_path),
            attachments_before
        );
        assert_eq!(capture_count(destination.connection()), 1);
    }

    #[test]
    fn recovery_v4_export_rejects_oversized_logical_attachment_before_opening_a_blob() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let archive_path = recovery_path(&directory);
        let spool = Spool::open(&path, test_key()).expect("open spool");
        // Two independently valid envelopes are each below the archive limit;
        // the precise v4 framing plus their declared bytes crosses it only as
        // an aggregate. The absent blobs are deliberate: preflight must not
        // open either one before rejecting the archive.
        for (capture_id, attachment_id, storage_name, timestamp) in [
            (
                "01993a2c-0d40-7000-9000-000000000265",
                "01993a2c-0d40-7000-9000-000000000266",
                "01993a2c-0d40-7000-9000-000000000267",
                1_i64,
            ),
            (
                "01993a2c-0d40-7000-9000-000000000268",
                "01993a2c-0d40-7000-9000-000000000269",
                "01993a2c-0d40-7000-9000-000000000270",
                2_i64,
            ),
        ] {
            let descriptor = AttachmentDescriptor {
                attachment_id: attachment_id.to_owned(),
                role: AttachmentRole::Screenshot,
                media_type: "image/png".to_owned(),
                // Each descriptor is safely within the 256 MiB capture
                // source bound. Together their exact archive framing is
                // larger than the 128 MiB recovery archive bound.
                expected_size: 64_u64 * 1024 * 1024,
                sha256: "a".repeat(64),
                filename: Some("oversized.png".to_owned()),
                dimensions: None,
                duration_ms: None,
            };
            let envelope = encode_attachment_capture(
                CaptureEnvelopeKind::Screenshot,
                None,
                vec![descriptor.clone()],
            )
            .expect("valid bounded attachment envelope");
            let encrypted = encrypt_bytes(&spool.key, capture_id, &envelope).expect("encrypt");
            spool
                .connection()
                .execute(
                    "INSERT INTO captures (
                        capture_id, device_id, idempotency_key, created_at_ms, updated_at_ms,
                        payload_version, payload_nonce, payload_ciphertext, delivery_state
                     ) VALUES (?1, ?2, ?3, ?4, ?4, ?5, ?6, ?7, ?8)",
                    params![
                        capture_id,
                        spool.device_id,
                        format!("compass:{capture_id}"),
                        timestamp,
                        encrypted.version,
                        encrypted.nonce,
                        encrypted.ciphertext,
                        DeliveryState::Pending.as_str(),
                    ],
                )
                .expect("insert capture");
            spool
                .connection()
                .execute(
                    "INSERT INTO capture_payload_formats (capture_id, payload_format) VALUES (?1, ?2)",
                    params![capture_id, PayloadFormat::EnvelopeV1.as_db_value()],
                )
                .expect("insert payload format");
            spool
                .connection()
                .execute(
                    "INSERT INTO capture_attachments (
                        capture_id, attachment_id, storage_name, staged_name, expected_size,
                        sha256, state, created_at_ms, updated_at_ms
                     ) VALUES (?1, ?2, ?3, NULL, ?4, ?5, 'ready', ?6, ?6)",
                    params![
                        capture_id,
                        descriptor.attachment_id,
                        storage_name,
                        i64::try_from(descriptor.expected_size).expect("SQLite attachment size"),
                        descriptor.sha256,
                        timestamp,
                    ],
                )
                .expect("insert attachment row");
        }
        let db_before = sqlite_durable_artifact_snapshot(&path);
        let attachments_before = attachment_store_snapshot(&path);
        RECOVERY_EXPORT_ATTACHMENT_READER_OPENS.with(|opens| opens.set(0));
        RECOVERY_EXPORT_PREFLIGHT_LIVE_CAPTURES.with(|live| live.set(0));
        RECOVERY_EXPORT_PREFLIGHT_MAX_LIVE_CAPTURES.with(|maximum| maximum.set(0));

        assert_eq!(
            spool
                .export_recovery_archive(&archive_path, "recovery password")
                .expect_err("aggregate logical archive limit"),
            CaptureError::RecoveryUnavailable
        );
        RECOVERY_EXPORT_ATTACHMENT_READER_OPENS.with(|opens| assert_eq!(opens.get(), 0));
        RECOVERY_EXPORT_PREFLIGHT_LIVE_CAPTURES.with(|live| assert_eq!(live.get(), 0));
        RECOVERY_EXPORT_PREFLIGHT_MAX_LIVE_CAPTURES.with(|maximum| assert_eq!(maximum.get(), 1));
        assert!(!archive_path.exists());
        assert_eq!(sqlite_durable_artifact_snapshot(&path), db_before);
        assert_eq!(attachment_store_snapshot(&path), attachments_before);
    }

    #[test]
    fn migration_configures_a_durable_spool_and_never_stores_text_plaintext() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        let receipt = spool
            .save_text_capture("private thing to remember")
            .expect("save");

        let journal_mode: String = spool
            .connection()
            .query_row("PRAGMA journal_mode", [], |row| row.get(0))
            .expect("journal mode");
        let foreign_keys: i64 = spool
            .connection()
            .query_row("PRAGMA foreign_keys", [], |row| row.get(0))
            .expect("foreign keys");
        assert_eq!(journal_mode, "wal");
        assert_eq!(foreign_keys, 1);
        assert_eq!(spool.device_id().len(), 36);
        let canary_rows: i64 = spool
            .connection()
            .query_row("SELECT COUNT(*) FROM spool_key_canary", [], |row| {
                row.get(0)
            })
            .expect("key canary");
        assert_eq!(canary_rows, 1);
        let payload_version: i64 = spool
            .connection()
            .query_row(
                "SELECT payload_version FROM captures WHERE capture_id = ?1",
                [&receipt.capture_id],
                |row| row.get(0),
            )
            .expect("payload version");
        assert_eq!(payload_version, crate::crypto::PAYLOAD_VERSION);
        let format: String = spool
            .connection()
            .query_row(
                "SELECT payload_format FROM capture_payload_formats WHERE capture_id = ?1",
                [&receipt.capture_id],
                |row| row.get(0),
            )
            .expect("payload format");
        assert_eq!(format, PayloadFormat::ENVELOPE_V1_DB_VALUE);
        assert_eq!(
            spool.get_capture(&receipt.capture_id).expect("read").text,
            "private thing to remember"
        );

        for suffix in ["", "-wal", "-shm"] {
            let candidate = PathBuf::from(format!("{}{}", path.display(), suffix));
            if candidate.exists() {
                let bytes = fs::read(candidate).expect("SQLite bytes");
                assert!(!String::from_utf8_lossy(&bytes).contains("private thing to remember"));
            }
        }
    }

    #[test]
    fn delivery_acknowledges_only_after_the_durable_committed_receipt() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        let receipt = spool
            .save_text_capture("ack boundary")
            .expect("save capture");

        let claimed = spool
            .claim_due_delivery()
            .expect("claim result")
            .expect("capture claimed");
        assert_eq!(claimed.capture.receipt.capture_id, receipt.capture_id);
        assert_eq!(
            spool
                .get_capture(&receipt.capture_id)
                .expect("claimed capture")
                .receipt
                .delivery_state,
            DeliveryState::Sending
        );
        spool
            .record_delivery_created(&receipt.capture_id, &receipt.capture_id, "ready_to_commit")
            .expect("durable create receipt");
        assert_eq!(
            spool
                .get_capture(&receipt.capture_id)
                .expect("created capture")
                .receipt
                .delivery_state,
            DeliveryState::Sending
        );

        spool
            .mark_delivery_committed(&receipt.capture_id, &receipt.capture_id, "committed", false)
            .expect("durable commit receipt and acknowledgement");
        assert_eq!(
            spool
                .get_capture(&receipt.capture_id)
                .expect("sent capture")
                .receipt
                .delivery_state,
            DeliveryState::Sent
        );
        let receipt_count: i64 = spool
            .connection()
            .query_row(
                "SELECT COUNT(*) FROM capture_delivery_receipts WHERE capture_id = ?1",
                [&receipt.capture_id],
                |row| row.get(0),
            )
            .expect("receipt count");
        assert_eq!(receipt_count, 2);
    }

    #[test]
    fn capture_survives_a_process_restart_with_the_same_test_key() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let receipt = {
            let mut spool = Spool::open(&path, test_key()).expect("open spool");
            spool.save_text_capture("buy coffee").expect("save")
        };

        let spool = Spool::open(&path, test_key()).expect("reopen spool");
        assert_eq!(spool.list_capture_receipts(5).expect("list").len(), 1);
        assert_eq!(
            spool.get_capture(&receipt.capture_id).expect("get").text,
            "buy coffee"
        );
    }

    #[test]
    fn browser_capture_is_encrypted_idempotent_and_fails_closed_on_a_collision() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        let capture = browser_selection(BrowserCaptureAction::SaveSelection);
        let request_id = "01993a2c-0d40-7000-9000-000000000001";

        let first = spool
            .save_browser_selection_capture(request_id, &capture)
            .expect("first commit");
        let retry = spool
            .save_browser_selection_capture(request_id, &capture)
            .expect("same committed receipt");
        assert_eq!(first.capture_id, retry.capture_id);
        assert_eq!(first.created_at_ms, retry.created_at_ms);
        let restored = spool
            .get_capture(&first.capture_id)
            .expect("decrypt capture");
        assert_eq!(restored.text, "private browser selection");
        assert_eq!(restored.browser_selection, Some(capture.clone()));

        let mut mismatched = capture;
        mismatched.title = Some("different title".to_owned());
        assert_eq!(
            spool
                .save_browser_selection_capture(request_id, &mismatched)
                .expect_err("mismatch collision"),
            CaptureError::IdempotencyCollision
        );
        assert_eq!(capture_count(spool.connection()), 1);

        for suffix in ["", "-wal", "-shm"] {
            let candidate = PathBuf::from(format!("{}{}", path.display(), suffix));
            if candidate.exists() {
                let bytes = fs::read(candidate).expect("SQLite bytes");
                let plaintext = String::from_utf8_lossy(&bytes);
                for sensitive in [
                    "private browser selection",
                    "private quote prefix",
                    "private quote suffix",
                    "private-page",
                    "private browser title",
                    "private-frame",
                    "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
                ] {
                    assert!(
                        !plaintext.contains(sensitive),
                        "found plaintext {sensitive}"
                    );
                }
            }
        }
    }

    #[test]
    fn append_intents_survive_restart_until_acknowledged_once() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let request_id = "01993a2c-0d40-7000-9000-000000000002";
        let receipt = {
            let mut spool = Spool::open(&path, test_key()).expect("open spool");
            let receipt = spool
                .save_browser_selection_capture(
                    request_id,
                    &browser_selection(BrowserCaptureAction::AppendToDraft),
                )
                .expect("append commit");
            assert_eq!(
                spool
                    .list_pending_append_intents()
                    .expect("pending intents")[0]
                    .text,
                "private browser selection"
            );
            receipt
        };

        let mut reopened = Spool::open(&path, test_key()).expect("restart spool");
        assert_eq!(
            reopened
                .list_pending_append_intents()
                .expect("pending after restart")[0]
                .capture_id,
            receipt.capture_id
        );
        reopened
            .acknowledge_append_intent(&receipt.capture_id)
            .expect("ack after live application");
        reopened
            .acknowledge_append_intent(&receipt.capture_id)
            .expect("idempotent ack retry");
        assert!(
            reopened
                .list_pending_append_intents()
                .expect("no pending after ack")
                .is_empty()
        );
    }

    #[test]
    fn clipboard_save_and_append_are_encrypted_and_append_resumes_after_restart() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let append = {
            let mut spool = Spool::open(&path, test_key()).expect("open spool");
            let save = spool
                .save_desktop_clipboard_capture("copied private save", SourceCaptureAction::Save)
                .expect("save copied text");
            let append = spool
                .save_desktop_clipboard_capture(
                    "copied private append",
                    SourceCaptureAction::AppendToDraft,
                )
                .expect("append copied text");
            let saved = spool.get_capture(&save.capture_id).expect("saved capture");
            assert_eq!(saved.text, "copied private save");
            assert_eq!(
                saved.source_observation.expect("source observation").action,
                SourceCaptureAction::Save
            );
            assert_eq!(
                spool.list_pending_append_intents().expect("append intent")[0].text,
                "copied private append"
            );
            append
        };

        let mut reopened = Spool::open(&path, test_key()).expect("reopen spool");
        assert_eq!(
            reopened
                .list_pending_append_intents()
                .expect("restart append intent")[0]
                .capture_id,
            append.capture_id
        );
        reopened
            .acknowledge_append_intent(&append.capture_id)
            .expect("acknowledge copied text");
        assert!(
            reopened
                .list_pending_append_intents()
                .expect("acknowledged list")
                .is_empty()
        );

        for suffix in ["", "-wal", "-shm"] {
            let candidate = PathBuf::from(format!("{}{}", path.display(), suffix));
            if candidate.exists() {
                let bytes = fs::read(candidate).expect("SQLite bytes");
                let plaintext = String::from_utf8_lossy(&bytes);
                assert!(!plaintext.contains("copied private save"));
                assert!(!plaintext.contains("copied private append"));
                assert!(!plaintext.contains("desktop_clipboard"));
            }
        }
    }

    #[test]
    fn editor_paste_hint_is_encrypted_and_malformed_hint_falls_back_to_plain_text() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        let text = "draft with private pasted fact";
        let receipt = spool
            .save_text_capture_with_paste_hint(
                text,
                Some(PasteHint {
                    pasted_fragment: "private pasted fact".to_owned(),
                    post_paste_draft: text.to_owned(),
                    paste_context: crate::capture::PasteContext {
                        offered_formats: vec!["text/plain".to_owned(), "text/uri-list".to_owned()],
                        clipboard_reported_uris: Some(vec![
                            "https://sentinel.example.test/private".to_owned(),
                        ]),
                        html_content_links: None,
                        files: Some(vec![crate::capture::PasteFileMetadata {
                            name: "sentinel-private-name.pdf".to_owned(),
                            media_type: "application/pdf".to_owned(),
                            size: 42,
                            last_modified: 0,
                        }]),
                    },
                }),
            )
            .expect("save editor paste");
        let saved = spool
            .get_capture(&receipt.capture_id)
            .expect("read encrypted capture");
        assert_eq!(saved.text, text);
        assert_eq!(
            saved
                .source_observation
                .expect("paste source")
                .source
                .method,
            crate::capture::SourceObservationMethod::DesktopEditorPaste
        );
        let fallback = spool
            .save_text_capture_with_paste_hint(
                "ordinary text still saves",
                Some(PasteHint {
                    pasted_fragment: "fragment".to_owned(),
                    post_paste_draft: "ordinary text still saves".to_owned(),
                    paste_context: crate::capture::PasteContext {
                        offered_formats: vec!["application/private".to_owned()],
                        clipboard_reported_uris: None,
                        html_content_links: None,
                        files: None,
                    },
                }),
            )
            .expect("malformed optional hint must not block save");
        assert!(
            spool
                .get_capture(&fallback.capture_id)
                .expect("fallback capture")
                .source_observation
                .is_none()
        );
        drop(spool);
        for suffix in ["", "-wal", "-shm"] {
            let candidate = PathBuf::from(format!("{}{}", path.display(), suffix));
            if candidate.exists() {
                let bytes = fs::read(candidate).expect("SQLite bytes");
                let plaintext = String::from_utf8_lossy(&bytes);
                for sentinel in [
                    "private pasted fact",
                    "https://sentinel.example.test/private",
                    "sentinel-private-name.pdf",
                    "desktop_editor_paste",
                ] {
                    assert!(
                        !plaintext.contains(sentinel),
                        "encrypted spool leaked {sentinel}"
                    );
                }
            }
        }
    }

    #[test]
    fn accessibility_selection_survives_encrypted_restart_recovery_and_append() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let source_path = directory.path().join("source").join("capture.sqlite3");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let receipt = {
            let mut source = Spool::open(&source_path, test_key()).expect("source spool");
            let receipt = source
                .save_desktop_accessibility_selection(
                    "exact selected research passage",
                    SourceCaptureAction::AppendToDraft,
                    Some("Okular".to_owned()),
                    None,
                )
                .expect("selection commit");
            source
                .export_recovery_archive(&archive_path, "recovery password")
                .expect("export source");
            receipt
        };
        let mut destination =
            Spool::open(&destination_path, test_key()).expect("destination spool");
        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect("import selection"),
            (1, 0)
        );
        let restored = destination
            .get_capture(&receipt.capture_id)
            .expect("restored capture");
        assert_eq!(restored.text, "exact selected research passage");
        let source = restored.source_observation.expect("selection source");
        assert_eq!(
            source.source.method,
            crate::capture::SourceObservationMethod::DesktopAccessibilitySelection
        );
        assert_eq!(source.source.application.as_deref(), Some("Okular"));
        assert_eq!(
            destination
                .list_pending_append_intents()
                .expect("selection append intent")[0]
                .capture_id,
            receipt.capture_id
        );
        for suffix in ["", "-wal", "-shm"] {
            let candidate = PathBuf::from(format!("{}{}", source_path.display(), suffix));
            if candidate.exists() {
                let bytes = fs::read(candidate).expect("SQLite bytes");
                let plaintext = String::from_utf8_lossy(&bytes);
                assert!(!plaintext.contains("exact selected research passage"));
                assert!(!plaintext.contains("desktop_accessibility_selection"));
            }
        }
    }

    #[test]
    fn screenshot_write_intent_encrypts_drafts_survives_restart_and_relates_a_separate_child() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let screenshot_bytes = b"private screenshot evidence".to_vec();
        let descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000201",
            AttachmentRole::Screenshot,
            "image/png",
            &screenshot_bytes,
        );
        let intent_id = "01993a2c-0d40-7000-9000-000000000202".to_owned();
        let draft = "private screenshot annotation draft";
        let (parent_capture_id, relation_id) = {
            let mut spool = Spool::open(&path, test_key()).expect("open spool");
            let parent = accepted_attachment(
                spool
                    .save_attachment_capture_with_annotation_intent(
                        CaptureEnvelopeKind::Screenshot,
                        None,
                        AttachmentInput {
                            descriptor,
                            reader: Cursor::new(screenshot_bytes),
                        },
                        intent_id.clone(),
                        AnnotationIntentMode::Write,
                    )
                    .expect("save paired screenshot"),
            );
            let pending = spool
                .list_pending_annotation_intents()
                .expect("initial pending intent");
            assert_eq!(pending.len(), 1);
            assert_eq!(pending[0].parent_capture_id, parent.capture_id);
            assert_eq!(pending[0].draft.as_deref(), Some(""));
            spool
                .update_annotation_draft(&parent.capture_id, draft)
                .expect("encrypt draft");
            (parent.capture_id, intent_id)
        };

        for suffix in ["", "-wal", "-shm"] {
            let candidate = PathBuf::from(format!("{}{}", path.display(), suffix));
            if candidate.exists() {
                assert!(
                    !String::from_utf8_lossy(&fs::read(candidate).expect("SQLite bytes"))
                        .contains(draft),
                    "annotation draft was stored as SQLite plaintext"
                );
            }
        }

        let mut reopened = Spool::open(&path, test_key()).expect("restart spool");
        let pending = reopened
            .list_pending_annotation_intents()
            .expect("resumed pending intent");
        assert_eq!(pending.len(), 1);
        assert_eq!(pending[0].intent_id, relation_id);
        assert_eq!(pending[0].draft.as_deref(), Some(draft));
        let child = reopened
            .save_annotation_text(&parent_capture_id, "Keep the highlighted sentence")
            .expect("atomically save annotation child");
        assert_ne!(child.capture_id, parent_capture_id);
        assert_eq!(
            reopened
                .get_capture(&child.capture_id)
                .expect("child capture")
                .text,
            "Keep the highlighted sentence"
        );
        assert!(
            reopened
                .list_pending_annotation_intents()
                .expect("consumed intent")
                .is_empty()
        );
        let relation: (String, String, String, String) = reopened
            .connection()
            .query_row(
                "SELECT relation_id, parent_capture_id, child_capture_id, kind
                 FROM capture_relations WHERE relation_id = ?1",
                [&relation_id],
                |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?, row.get(3)?)),
            )
            .expect("durable relation");
        assert_eq!(relation.0, relation_id);
        assert_eq!(relation.1, parent_capture_id);
        assert_eq!(relation.2, child.capture_id);
        assert_eq!(relation.3, "annotation");

        // No relation can leave locally until both capture receipts are
        // committed. The relation itself gets its own restart-safe lease.
        assert!(
            reopened
                .claim_due_relation_delivery()
                .expect("claim before captures")
                .is_none()
        );
        for expected_capture_id in [&parent_capture_id, &child.capture_id] {
            let claimed = reopened
                .claim_due_delivery()
                .expect("claim capture")
                .expect("pending capture");
            assert_eq!(&claimed.capture.receipt.capture_id, expected_capture_id);
            reopened
                .mark_delivery_committed(
                    expected_capture_id,
                    expected_capture_id,
                    "committed",
                    false,
                )
                .expect("durable capture receipt");
        }
        let first_claim = reopened
            .claim_due_relation_delivery()
            .expect("claim relation")
            .expect("eligible relation");
        assert_eq!(first_claim.relation_id, relation_id);
        drop(reopened);

        let mut restarted = Spool::open(&path, test_key()).expect("restart after relation lease");
        let replayed_claim = restarted
            .claim_due_relation_delivery()
            .expect("replay relation lease")
            .expect("replayed relation");
        assert_eq!(replayed_claim, first_claim);
        restarted
            .mark_relation_delivery_committed(
                &replayed_claim.relation_id,
                &replayed_claim.relation_id,
                "created",
                false,
            )
            .expect("durable relation receipt");
        let sent: String = restarted
            .connection()
            .query_row(
                "SELECT delivery_state FROM capture_relations WHERE relation_id = ?1",
                [&relation_id],
                |row| row.get(0),
            )
            .expect("relation sent state");
        assert_eq!(sent, "sent");
    }

    #[test]
    fn discarding_a_screenshot_annotation_never_deletes_its_screenshot() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let bytes = b"screenshot retained after annotation discard".to_vec();
        let descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000203",
            AttachmentRole::Screenshot,
            "image/png",
            &bytes,
        );
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        let parent = accepted_attachment(
            spool
                .save_attachment_capture_with_annotation_intent(
                    CaptureEnvelopeKind::Screenshot,
                    None,
                    AttachmentInput {
                        descriptor,
                        reader: Cursor::new(bytes),
                    },
                    "01993a2c-0d40-7000-9000-000000000204".to_owned(),
                    AnnotationIntentMode::Speak,
                )
                .expect("save screenshot"),
        );
        spool
            .discard_annotation_intent(&parent.capture_id)
            .expect("discard only intent");
        assert!(spool.get_capture(&parent.capture_id).is_ok());
        assert!(
            spool
                .list_pending_annotation_intents()
                .expect("no pending intent")
                .is_empty()
        );
        let relation_count: i64 = spool
            .connection()
            .query_row("SELECT COUNT(*) FROM capture_relations", [], |row| {
                row.get(0)
            })
            .expect("no relation without child");
        assert_eq!(relation_count, 0);
    }

    #[test]
    fn screenshot_speak_finalization_creates_voice_child_and_relation_together() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let screenshot_bytes = b"screenshot paired with voice".to_vec();
        let voice_bytes = b"private voice annotation".to_vec();
        let screenshot_descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000205",
            AttachmentRole::Screenshot,
            "image/png",
            &screenshot_bytes,
        );
        let voice_descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000206",
            AttachmentRole::Audio,
            "audio/wav",
            &voice_bytes,
        );
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        let parent = accepted_attachment(
            spool
                .save_attachment_capture_with_annotation_intent(
                    CaptureEnvelopeKind::Screenshot,
                    None,
                    AttachmentInput {
                        descriptor: screenshot_descriptor,
                        reader: Cursor::new(screenshot_bytes),
                    },
                    "01993a2c-0d40-7000-9000-000000000207".to_owned(),
                    AnnotationIntentMode::Speak,
                )
                .expect("save screenshot"),
        );
        let child = accepted_attachment(
            spool
                .save_related_attachment_capture_with_outcome(
                    CaptureEnvelopeKind::Voice,
                    None,
                    AttachmentInput {
                        descriptor: voice_descriptor,
                        reader: Cursor::new(voice_bytes),
                    },
                    &parent.capture_id,
                )
                .expect("finish voice annotation"),
        );
        assert_ne!(child.capture_id, parent.capture_id);
        assert_eq!(
            spool
                .get_capture(&child.capture_id)
                .expect("voice child")
                .attachment_capture
                .expect("voice attachment")
                .kind,
            CaptureEnvelopeKind::Voice
        );
        let relation_count: i64 = spool
            .connection()
            .query_row(
                "SELECT COUNT(*) FROM capture_relations
                 WHERE parent_capture_id = ?1 AND child_capture_id = ?2 AND kind = 'annotation'",
                params![parent.capture_id, child.capture_id],
                |row| row.get(0),
            )
            .expect("voice relation");
        assert_eq!(relation_count, 1);
        assert!(
            spool
                .list_pending_annotation_intents()
                .expect("voice intent consumed")
                .is_empty()
        );
    }

    #[test]
    fn recovery_v4_reconstructs_annotation_delivery_journal_from_child_envelope() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let source_path = directory.path().join("source").join("capture.sqlite3");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let bytes = b"annotation recovery screenshot evidence".to_vec();
        let descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000208",
            AttachmentRole::Screenshot,
            "image/png",
            &bytes,
        );
        let relation_id = "01993a2c-0d40-7000-9000-000000000209".to_owned();
        let (parent_capture_id, child_capture_id) = {
            let mut source = Spool::open(&source_path, test_key()).expect("source spool");
            let parent = accepted_attachment(
                source
                    .save_attachment_capture_with_annotation_intent(
                        CaptureEnvelopeKind::Screenshot,
                        None,
                        AttachmentInput {
                            descriptor,
                            reader: Cursor::new(bytes),
                        },
                        relation_id.clone(),
                        AnnotationIntentMode::Write,
                    )
                    .expect("save screenshot"),
            );
            let child = source
                .save_annotation_text(&parent.capture_id, "archive this annotation")
                .expect("save child");
            assert_eq!(
                source
                    .delete_capture(&parent.capture_id)
                    .expect_err("annotation child keeps its screenshot context"),
                CaptureError::CaptureHasRelatedAnnotation
            );
            assert_eq!(
                source
                    .export_recovery_archive(&archive_path, "recovery password")
                    .expect("export related captures"),
                2
            );
            (parent.capture_id, child.capture_id)
        };

        let mut destination = Spool::open(&destination_path, TestKeyProvider::new([91_u8; 32]))
            .expect("destination spool");
        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect("import related captures"),
            (2, 0)
        );
        let restored: (String, String, String) = destination
            .connection()
            .query_row(
                "SELECT parent_capture_id, child_capture_id, delivery_state
                 FROM capture_relations WHERE relation_id = ?1",
                [&relation_id],
                |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)),
            )
            .expect("reconstructed relation journal");
        assert_eq!(restored.0, parent_capture_id);
        assert_eq!(restored.1, child_capture_id);
        assert_eq!(restored.2, "pending");
        assert_eq!(
            destination
                .get_capture(&child_capture_id)
                .expect("restored annotation child")
                .text,
            "archive this annotation"
        );
    }

    #[test]
    fn deleting_annotation_child_or_unrelated_capture_remains_allowed() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let bytes = b"deletion topology screenshot".to_vec();
        let descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000214",
            AttachmentRole::Screenshot,
            "image/png",
            &bytes,
        );
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        let parent = accepted_attachment(
            spool
                .save_attachment_capture_with_annotation_intent(
                    CaptureEnvelopeKind::Screenshot,
                    None,
                    AttachmentInput {
                        descriptor,
                        reader: Cursor::new(bytes),
                    },
                    "01993a2c-0d40-7000-9000-000000000215".to_owned(),
                    AnnotationIntentMode::Write,
                )
                .expect("save screenshot"),
        );
        let child = spool
            .save_annotation_text(&parent.capture_id, "annotation child")
            .expect("save annotation child");
        let unrelated = spool
            .save_text_capture("unrelated capture")
            .expect("save unrelated");

        assert_eq!(
            spool
                .delete_capture(&parent.capture_id)
                .expect_err("parent must remain while child exists"),
            CaptureError::CaptureHasRelatedAnnotation
        );
        spool
            .delete_capture(&child.capture_id)
            .expect("child deletion remains available");
        spool
            .delete_capture(&unrelated.capture_id)
            .expect("unrelated deletion remains available");
        spool
            .delete_capture(&parent.capture_id)
            .expect("parent may be deleted after child tombstone");
    }

    #[test]
    fn deleting_a_screenshot_with_an_active_write_or_speak_intent_is_refused() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        for (mode, attachment_id, intent_id) in [
            (
                AnnotationIntentMode::Write,
                "01993a2c-0d40-7000-9000-000000000216",
                "01993a2c-0d40-7000-9000-000000000217",
            ),
            (
                AnnotationIntentMode::Speak,
                "01993a2c-0d40-7000-9000-000000000218",
                "01993a2c-0d40-7000-9000-000000000219",
            ),
        ] {
            let bytes = format!("active {mode:?} annotation screenshot").into_bytes();
            let descriptor = attachment_descriptor(
                attachment_id,
                AttachmentRole::Screenshot,
                "image/png",
                &bytes,
            );
            let parent = accepted_attachment(
                spool
                    .save_attachment_capture_with_annotation_intent(
                        CaptureEnvelopeKind::Screenshot,
                        None,
                        AttachmentInput {
                            descriptor,
                            reader: Cursor::new(bytes),
                        },
                        intent_id.to_owned(),
                        mode,
                    )
                    .expect("save paired screenshot"),
            );
            assert_eq!(
                spool
                    .delete_capture(&parent.capture_id)
                    .expect_err("active annotation intent protects its screenshot"),
                CaptureError::CaptureHasRelatedAnnotation
            );
            spool
                .discard_annotation_intent(&parent.capture_id)
                .expect("explicit intent discard");
            spool
                .delete_capture(&parent.capture_id)
                .expect("screenshot may be deleted after intent discard");
        }
    }

    #[test]
    fn recovery_v5_round_trips_an_unfinished_write_annotation_intent_and_reseals_its_draft() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let source_path = directory.path().join("source").join("capture.sqlite3");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let bytes = b"unfinished annotation screenshot".to_vec();
        let descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000210",
            AttachmentRole::Screenshot,
            "image/png",
            &bytes,
        );
        let parent_capture_id = {
            let mut source = Spool::open(&source_path, test_key()).expect("source spool");
            let parent = accepted_attachment(
                source
                    .save_attachment_capture_with_annotation_intent(
                        CaptureEnvelopeKind::Screenshot,
                        None,
                        AttachmentInput {
                            descriptor,
                            reader: Cursor::new(bytes),
                        },
                        "01993a2c-0d40-7000-9000-000000000211".to_owned(),
                        AnnotationIntentMode::Write,
                    )
                    .expect("save unfinished screenshot"),
            );
            source
                .update_annotation_draft(
                    &parent.capture_id,
                    "still only an encrypted pending draft",
                )
                .expect("save pending draft");
            assert_eq!(
                source
                    .export_recovery_archive(&archive_path, "recovery password")
                    .expect("export screenshot and intent"),
                1
            );
            parent.capture_id
        };

        let restarted = Spool::open(&source_path, test_key()).expect("source restart");
        assert_eq!(
            restarted
                .list_pending_annotation_intents()
                .expect("ordinary restart resumes intent")[0]
                .parent_capture_id,
            parent_capture_id
        );
        let mut destination = Spool::open(&destination_path, TestKeyProvider::new([92_u8; 32]))
            .expect("destination spool");
        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect("import capture-only archive"),
            (1, 0)
        );
        assert_eq!(
            destination
                .list_pending_annotation_intents()
                .expect("incomplete intent restored from recovery archive")[0]
                .parent_capture_id,
            parent_capture_id
        );
        let restored = destination
            .list_pending_annotation_intents()
            .expect("restored write intent");
        assert_eq!(restored[0].mode, AnnotationIntentMode::Write);
        assert_eq!(
            restored[0].draft.as_deref(),
            Some("still only an encrypted pending draft")
        );
        for suffix in ["", "-wal", "-shm"] {
            let candidate = PathBuf::from(format!("{}{}", destination_path.display(), suffix));
            if candidate.exists() {
                assert!(
                    !String::from_utf8_lossy(&fs::read(candidate).expect("SQLite bytes"))
                        .contains("still only an encrypted pending draft"),
                    "recovery import stored the annotation draft as SQLite plaintext"
                );
            }
        }
    }

    #[test]
    fn recovery_v5_round_trips_an_unfinished_speak_annotation_intent() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let source_path = directory.path().join("source").join("capture.sqlite3");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let bytes = b"unfinished spoken annotation screenshot".to_vec();
        let descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000218",
            AttachmentRole::Screenshot,
            "image/png",
            &bytes,
        );
        let (parent_capture_id, intent_id) = {
            let mut source = Spool::open(&source_path, test_key()).expect("source spool");
            let intent_id = "01993a2c-0d40-7000-9000-000000000219".to_owned();
            let parent = accepted_attachment(
                source
                    .save_attachment_capture_with_annotation_intent(
                        CaptureEnvelopeKind::Screenshot,
                        None,
                        AttachmentInput {
                            descriptor,
                            reader: Cursor::new(bytes),
                        },
                        intent_id.clone(),
                        AnnotationIntentMode::Speak,
                    )
                    .expect("save unfinished screenshot"),
            );
            source
                .export_recovery_archive(&archive_path, "recovery password")
                .expect("export screenshot and speak intent");
            (parent.capture_id, intent_id)
        };

        let mut destination = Spool::open(&destination_path, TestKeyProvider::new([93_u8; 32]))
            .expect("destination spool");
        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect("import speak intent"),
            (1, 0)
        );
        let restored = destination
            .list_pending_annotation_intents()
            .expect("restored speak intent");
        assert_eq!(restored.len(), 1);
        assert_eq!(restored[0].parent_capture_id, parent_capture_id);
        assert_eq!(restored[0].intent_id, intent_id);
        assert_eq!(restored[0].mode, AnnotationIntentMode::Speak);
        assert_eq!(restored[0].draft, None);
    }

    #[test]
    fn recovery_v5_annotation_intent_collision_leaves_destination_unchanged() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let source_path = directory.path().join("source").join("capture.sqlite3");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let first_archive = directory.path().join("first.ccra");
        let second_archive = directory.path().join("second.ccra");
        let bytes = b"annotation intent collision screenshot".to_vec();
        let descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000220",
            AttachmentRole::Screenshot,
            "image/png",
            &bytes,
        );
        {
            let mut source = Spool::open(&source_path, test_key()).expect("source spool");
            let parent = accepted_attachment(
                source
                    .save_attachment_capture_with_annotation_intent(
                        CaptureEnvelopeKind::Screenshot,
                        None,
                        AttachmentInput {
                            descriptor,
                            reader: Cursor::new(bytes),
                        },
                        "01993a2c-0d40-7000-9000-000000000221".to_owned(),
                        AnnotationIntentMode::Write,
                    )
                    .expect("save screenshot"),
            );
            source
                .update_annotation_draft(&parent.capture_id, "first private draft")
                .expect("first draft");
            source
                .export_recovery_archive(&first_archive, "recovery password")
                .expect("first export");
            source
                .update_annotation_draft(&parent.capture_id, "conflicting private draft")
                .expect("second draft");
            source
                .export_recovery_archive(&second_archive, "recovery password")
                .expect("second export");
        }
        let mut destination = Spool::open(&destination_path, TestKeyProvider::new([94_u8; 32]))
            .expect("destination spool");
        destination
            .import_recovery_archive(&first_archive, "recovery password")
            .expect("initial import");
        let before = sqlite_durable_artifact_snapshot(&destination_path);
        assert_eq!(
            destination
                .import_recovery_archive(&second_archive, "recovery password")
                .expect_err("intent collision"),
            CaptureError::InvalidRecoveryArchive
        );
        assert_eq!(sqlite_durable_artifact_snapshot(&destination_path), before);
    }

    #[test]
    fn recovery_v5_corrupted_annotation_archive_leaves_destination_unchanged() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let source_path = directory.path().join("source").join("capture.sqlite3");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let bytes = b"corrupted annotation archive screenshot".to_vec();
        let descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000222",
            AttachmentRole::Screenshot,
            "image/png",
            &bytes,
        );
        {
            let mut source = Spool::open(&source_path, test_key()).expect("source spool");
            let parent = accepted_attachment(
                source
                    .save_attachment_capture_with_annotation_intent(
                        CaptureEnvelopeKind::Screenshot,
                        None,
                        AttachmentInput {
                            descriptor,
                            reader: Cursor::new(bytes),
                        },
                        "01993a2c-0d40-7000-9000-000000000223".to_owned(),
                        AnnotationIntentMode::Write,
                    )
                    .expect("save screenshot"),
            );
            source
                .update_annotation_draft(&parent.capture_id, "protected draft")
                .expect("save pending draft");
            source
                .export_recovery_archive(&archive_path, "recovery password")
                .expect("export v5 archive");
        }
        let mut corrupted = fs::read(&archive_path).expect("archive bytes");
        corrupted[crate::recovery::ARCHIVE_HEADER_LENGTH] ^= 1;
        fs::write(&archive_path, corrupted).expect("overwrite corrupt archive");

        let mut destination = Spool::open(&destination_path, TestKeyProvider::new([95_u8; 32]))
            .expect("destination spool");
        let before = sqlite_durable_artifact_snapshot(&destination_path);
        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect_err("corrupt archive"),
            CaptureError::InvalidRecoveryArchive
        );
        assert_eq!(sqlite_durable_artifact_snapshot(&destination_path), before);
    }

    #[test]
    fn recovery_round_trip_preserves_browser_source_and_a_pending_append_intent() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let source_path = directory.path().join("source").join("capture.sqlite3");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let mut source = Spool::open(&source_path, test_key()).expect("source spool");
        let receipt = source
            .save_browser_selection_capture(
                "01993a2c-0d40-7000-9000-000000000008",
                &browser_selection(BrowserCaptureAction::AppendToDraft),
            )
            .expect("source browser append");
        source
            .export_recovery_archive(&archive_path, "recovery password")
            .expect("export source");

        let mut destination =
            Spool::open(&destination_path, test_key()).expect("destination spool");
        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect("import source"),
            (1, 0)
        );
        let restored = destination
            .get_capture(&receipt.capture_id)
            .expect("restored capture");
        assert_eq!(
            restored
                .browser_selection
                .expect("browser source retained")
                .action,
            BrowserCaptureAction::AppendToDraft
        );
        assert_eq!(
            destination
                .list_pending_append_intents()
                .expect("recovered append intent")[0]
                .capture_id,
            receipt.capture_id
        );
    }

    #[test]
    fn recovery_round_trip_preserves_clipboard_source_and_append_identity() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let source_path = directory.path().join("source").join("capture.sqlite3");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let mut source = Spool::open(&source_path, test_key()).expect("source spool");
        let receipt = source
            .save_desktop_clipboard_capture(
                "recovery copied text",
                SourceCaptureAction::AppendToDraft,
            )
            .expect("source clipboard append");
        source
            .export_recovery_archive(&archive_path, "recovery password")
            .expect("export source");

        let mut destination =
            Spool::open(&destination_path, test_key()).expect("destination spool");
        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect("import source"),
            (1, 0)
        );
        let restored = destination
            .get_capture(&receipt.capture_id)
            .expect("restored capture");
        assert_eq!(restored.text, "recovery copied text");
        assert_eq!(
            restored
                .source_observation
                .expect("clipboard source retained")
                .action,
            SourceCaptureAction::AppendToDraft
        );
        assert_eq!(
            destination
                .list_pending_append_intents()
                .expect("recovered append intent")[0]
                .capture_id,
            receipt.capture_id
        );
        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect("idempotent recovery import"),
            (0, 1)
        );
    }

    #[test]
    fn browser_archive_self_reimport_skips_original_idempotency_keys() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let archive_path = recovery_path(&directory);
        let save_request_id = "01993a2c-0d40-7000-9000-000000000013";
        let append_request_id = "01993a2c-0d40-7000-9000-000000000014";
        let mut spool = Spool::open(&path, test_key()).expect("spool");
        let save = spool
            .save_browser_selection_capture(
                save_request_id,
                &browser_selection(BrowserCaptureAction::SaveSelection),
            )
            .expect("save");
        let append = spool
            .save_browser_selection_capture(
                append_request_id,
                &browser_selection(BrowserCaptureAction::AppendToDraft),
            )
            .expect("append");
        spool
            .export_recovery_archive(&archive_path, "recovery password")
            .expect("export");

        assert_eq!(
            spool
                .import_recovery_archive(&archive_path, "recovery password")
                .expect("self reimport"),
            (0, 2)
        );
        assert_eq!(capture_count(spool.connection()), 2);
        for (receipt, request_id) in [(&save, save_request_id), (&append, append_request_id)] {
            let key: String = spool
                .connection()
                .query_row(
                    "SELECT idempotency_key FROM captures WHERE capture_id = ?1",
                    [&receipt.capture_id],
                    |row| row.get(0),
                )
                .expect("stored original key");
            assert_eq!(key, format!("browser:{request_id}"));
        }
        assert_eq!(
            spool
                .list_pending_append_intents()
                .expect("one append")
                .len(),
            1
        );
    }

    #[test]
    fn browser_retry_after_fresh_recovery_returns_restored_receipts_without_duplicates() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let source_path = directory.path().join("source").join("capture.sqlite3");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let save_request_id = "01993a2c-0d40-7000-9000-000000000015";
        let append_request_id = "01993a2c-0d40-7000-9000-000000000016";
        let save_capture = browser_selection(BrowserCaptureAction::SaveSelection);
        let append_capture = browser_selection(BrowserCaptureAction::AppendToDraft);
        let mut source = Spool::open(&source_path, test_key()).expect("source");
        let saved = source
            .save_browser_selection_capture(save_request_id, &save_capture)
            .expect("source save");
        let appended = source
            .save_browser_selection_capture(append_request_id, &append_capture)
            .expect("source append");
        source
            .export_recovery_archive(&archive_path, "recovery password")
            .expect("export");

        let mut destination = Spool::open(&destination_path, test_key()).expect("destination");
        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect("import"),
            (2, 0)
        );
        let saved_retry = destination
            .save_browser_selection_capture(save_request_id, &save_capture)
            .expect("same save receipt");
        let append_retry = destination
            .save_browser_selection_capture(append_request_id, &append_capture)
            .expect("same append receipt");
        assert_eq!(saved_retry.capture_id, saved.capture_id);
        assert_eq!(append_retry.capture_id, appended.capture_id);
        assert_eq!(capture_count(destination.connection()), 2);
        assert_eq!(
            destination
                .list_pending_append_intents()
                .expect("one restored append")
                .len(),
            1
        );
    }

    #[test]
    fn recovery_append_reconciliation_is_monotonic_and_never_resurrects() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let source_path = directory.path().join("source").join("capture.sqlite3");
        let pending_archive = directory.path().join("pending.ccra");
        let acknowledged_archive = directory.path().join("acknowledged.ccra");
        let mut source = Spool::open(&source_path, test_key()).expect("source");
        let receipt = source
            .save_browser_selection_capture(
                "01993a2c-0d40-7000-9000-000000000017",
                &browser_selection(BrowserCaptureAction::AppendToDraft),
            )
            .expect("source append");
        source
            .export_recovery_archive(&pending_archive, "recovery password")
            .expect("pending export");
        source
            .acknowledge_append_intent(&receipt.capture_id)
            .expect("source acknowledgement");
        source
            .export_recovery_archive(&acknowledged_archive, "recovery password")
            .expect("acknowledged export");

        let pending_destination_path = directory
            .path()
            .join("pending-destination")
            .join("capture.sqlite3");
        let mut pending_destination =
            Spool::open(&pending_destination_path, test_key()).expect("pending destination");
        assert_eq!(
            pending_destination
                .import_recovery_archive(&pending_archive, "recovery password")
                .expect("pending import"),
            (1, 0)
        );
        assert_eq!(
            pending_destination
                .list_pending_append_intents()
                .expect("pending")
                .len(),
            1
        );
        assert_eq!(
            pending_destination
                .import_recovery_archive(&acknowledged_archive, "recovery password")
                .expect("ack reconciliation"),
            (0, 1)
        );
        assert!(
            pending_destination
                .list_pending_append_intents()
                .expect("acknowledged wins")
                .is_empty()
        );

        let acknowledged_destination_path = directory
            .path()
            .join("acknowledged-destination")
            .join("capture.sqlite3");
        let mut acknowledged_destination = Spool::open(&acknowledged_destination_path, test_key())
            .expect("acknowledged destination");
        assert_eq!(
            acknowledged_destination
                .import_recovery_archive(&acknowledged_archive, "recovery password")
                .expect("ack import"),
            (1, 0)
        );
        assert!(
            acknowledged_destination
                .list_pending_append_intents()
                .expect("already acknowledged")
                .is_empty()
        );
        assert_eq!(
            acknowledged_destination
                .import_recovery_archive(&pending_archive, "recovery password")
                .expect("pending cannot resurrect"),
            (0, 1)
        );
        assert!(
            acknowledged_destination
                .list_pending_append_intents()
                .expect("still acknowledged")
                .is_empty()
        );
    }

    #[test]
    fn independent_spool_connections_commit_browser_writes_without_merging_requests() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let key_provider = test_key();
        // Initialize once, then use two independent SQLite connections as the
        // desktop and Native Messaging host would.
        drop(Spool::open(&path, key_provider.clone()).expect("initialize spool"));
        let start = Arc::new(Barrier::new(2));
        let first_path = path.clone();
        let first_key = key_provider.clone();
        let first_start = Arc::clone(&start);
        let first = thread::spawn(move || {
            first_start.wait();
            let mut spool = Spool::open(&first_path, first_key).expect("first independent spool");
            spool
                .save_browser_selection_capture(
                    "01993a2c-0d40-7000-9000-000000000006",
                    &browser_selection(BrowserCaptureAction::SaveSelection),
                )
                .expect("first browser write")
        });
        let second_path = path.clone();
        let second_key = key_provider.clone();
        let second_start = Arc::clone(&start);
        let second = thread::spawn(move || {
            second_start.wait();
            let mut spool =
                Spool::open(&second_path, second_key).expect("second independent spool");
            spool
                .save_browser_selection_capture(
                    "01993a2c-0d40-7000-9000-000000000007",
                    &browser_selection(BrowserCaptureAction::AppendToDraft),
                )
                .expect("second browser write")
        });
        let first = first.join().expect("first writer thread");
        let second = second.join().expect("second writer thread");
        assert_ne!(first.capture_id, second.capture_id);
        let spool = Spool::open(&path, key_provider).expect("read independent writes");
        assert_eq!(spool.list_capture_receipts(5).expect("receipts").len(), 2);
        assert_eq!(
            spool
                .list_pending_append_intents()
                .expect("append intent")
                .len(),
            1
        );
    }

    #[test]
    fn legacy_bare_string_payloads_remain_recoverable_after_envelope_migration() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let spool = Spool::open(&path, test_key()).expect("open spool");
        let capture_id = "01993a2c-0d40-7000-9000-000000000004";
        insert_capture_for_recovery_collision(&spool, capture_id, 1, "legacy text row");
        assert_eq!(
            spool.get_capture(capture_id).expect("legacy read").text,
            "legacy text row"
        );
    }

    #[test]
    fn legacy_ccap_and_nul_rows_export_and_import_without_plaintext_guessing() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let source_path = directory.path().join("source").join("capture.sqlite3");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let source = Spool::open(&source_path, test_key()).expect("source spool");
        let ccap_id = "01993a2c-0d40-7000-9000-000000000010";
        let nul_id = "01993a2c-0d40-7000-9000-000000000011";
        let ccap = "CCAP\x01{\"version\":1,\"kind\":\"text\",\"text\":\"bare\"}";
        let legacy_nul = "legacy\0NUL";
        insert_capture_for_recovery_collision(&source, ccap_id, 1, ccap);
        insert_capture_for_recovery_collision(&source, nul_id, 2, legacy_nul);
        assert_eq!(
            source.get_capture(ccap_id).expect("CCAP legacy read").text,
            ccap
        );
        assert_eq!(
            source.get_capture(nul_id).expect("NUL legacy read").text,
            legacy_nul
        );
        source
            .export_recovery_archive(&archive_path, "recovery password")
            .expect("export");

        let mut destination =
            Spool::open(&destination_path, test_key()).expect("destination spool");
        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect("import"),
            (2, 0)
        );
        assert_eq!(
            destination
                .get_capture(ccap_id)
                .expect("CCAP restored")
                .text,
            ccap
        );
        assert_eq!(
            destination.get_capture(nul_id).expect("NUL restored").text,
            legacy_nul
        );
        let formats: i64 = destination
            .connection()
            .query_row(
                "SELECT COUNT(*) FROM capture_payload_formats WHERE payload_format = 'envelope_v1'",
                [],
                |row| row.get(0),
            )
            .expect("imported discriminator rows");
        assert_eq!(formats, 2);
    }

    #[test]
    fn recovery_does_not_requeue_an_acknowledged_append() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let source_path = directory.path().join("source").join("capture.sqlite3");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let mut source = Spool::open(&source_path, test_key()).expect("source spool");
        let receipt = source
            .save_browser_selection_capture(
                "01993a2c-0d40-7000-9000-000000000012",
                &browser_selection(BrowserCaptureAction::AppendToDraft),
            )
            .expect("append");
        source
            .acknowledge_append_intent(&receipt.capture_id)
            .expect("acknowledge");
        source
            .export_recovery_archive(&archive_path, "recovery password")
            .expect("export");
        let mut destination =
            Spool::open(&destination_path, test_key()).expect("destination spool");
        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect("import"),
            (1, 0)
        );
        assert!(
            destination
                .list_pending_append_intents()
                .expect("no requeue")
                .is_empty()
        );
    }

    #[test]
    fn recovery_import_reencrypts_logical_captures_for_the_receiving_spool() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let source_path = directory.path().join("source").join("capture.sqlite3");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let mut source =
            Spool::open(&source_path, TestKeyProvider::new([42_u8; 32])).expect("source spool");
        let source_receipt = source
            .save_text_capture("move this thought safely")
            .expect("source capture");
        source
            .export_recovery_archive(&archive_path, "recovery password")
            .expect("export");
        let archive_before = fs::read(&archive_path).expect("archive before import");

        let mut destination = Spool::open(&destination_path, TestKeyProvider::new([9_u8; 32]))
            .expect("destination spool");
        let destination_device_id = destination.device_id().to_owned();
        let (imported, skipped) = destination
            .import_recovery_archive(&archive_path, "recovery password")
            .expect("import");
        assert_eq!((imported, skipped), (1, 0));
        assert_eq!(
            fs::read(&archive_path).expect("archive unchanged"),
            archive_before
        );

        let restored = destination
            .get_capture(&source_receipt.capture_id)
            .expect("restored capture");
        assert_eq!(restored.text, "move this thought safely");
        assert_eq!(restored.receipt.created_at_ms, source_receipt.created_at_ms);
        assert_eq!(restored.receipt.delivery_state, DeliveryState::Pending);
        assert_eq!(
            restored.receipt.idempotency_key,
            format!("compass:{}", source_receipt.capture_id)
        );
        let imported_row: (String, String, String) = destination
            .connection()
            .query_row(
                "SELECT device_id, delivery_state, idempotency_key FROM captures WHERE capture_id = ?1",
                [&source_receipt.capture_id],
                |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)),
            )
            .expect("imported row");
        assert_eq!(imported_row.0, destination_device_id);
        assert_eq!(imported_row.1, "pending");
        assert_eq!(
            imported_row.2,
            format!("compass:{}", source_receipt.capture_id)
        );
        let stored_ciphertext: Vec<u8> = destination
            .connection()
            .query_row(
                "SELECT payload_ciphertext FROM captures WHERE capture_id = ?1",
                [&source_receipt.capture_id],
                |row| row.get(0),
            )
            .expect("ciphertext");
        assert!(!String::from_utf8_lossy(&stored_ciphertext).contains("move this thought safely"));
    }

    #[test]
    fn recovery_import_skips_an_exact_existing_idempotency_record() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let source_path = directory.path().join("source").join("capture.sqlite3");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let mut source =
            Spool::open(&source_path, TestKeyProvider::new([42_u8; 32])).expect("source spool");
        source
            .save_text_capture("only once")
            .expect("source capture");
        source
            .export_recovery_archive(&archive_path, "recovery password")
            .expect("export");
        let mut destination = Spool::open(&destination_path, TestKeyProvider::new([9_u8; 32]))
            .expect("destination spool");

        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect("first import"),
            (1, 0)
        );
        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect("second import"),
            (0, 1)
        );
        assert_eq!(capture_count(destination.connection()), 1);
    }

    #[test]
    fn recovery_collision_mismatch_rolls_back_every_new_row() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let source_path = directory.path().join("source").join("capture.sqlite3");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let mut source =
            Spool::open(&source_path, TestKeyProvider::new([42_u8; 32])).expect("source spool");
        let first = source
            .save_text_capture("would be new")
            .expect("first capture");
        let second = source
            .save_text_capture("must conflict")
            .expect("second capture");
        source
            .export_recovery_archive(&archive_path, "recovery password")
            .expect("export");

        let conflict = if first.capture_id > second.capture_id {
            &first
        } else {
            &second
        };
        let mut destination = Spool::open(&destination_path, TestKeyProvider::new([9_u8; 32]))
            .expect("destination spool");
        insert_capture_for_recovery_collision(
            &destination,
            &conflict.capture_id,
            conflict.created_at_ms,
            "different text",
        );
        assert_eq!(capture_count(destination.connection()), 1);

        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect_err("collision mismatch"),
            CaptureError::InvalidRecoveryArchive
        );
        assert_eq!(capture_count(destination.connection()), 1);
        assert_eq!(
            destination
                .get_capture(&conflict.capture_id)
                .expect("original collision remains")
                .text,
            "different text"
        );
    }

    #[test]
    fn malformed_recovery_record_causes_no_destination_mutation() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let destination_path = directory.path().join("destination").join("capture.sqlite3");
        let archive_path = recovery_path(&directory);
        let mut malformed_payload = Vec::from(&b"CCAP"[..]);
        malformed_payload.push(1);
        malformed_payload.extend_from_slice(&1_u32.to_be_bytes());
        malformed_payload.extend_from_slice(&[0_u8; 16]);
        malformed_payload.extend_from_slice(&1_i64.to_be_bytes());
        malformed_payload.extend_from_slice(&1_i64.to_be_bytes());
        malformed_payload.extend_from_slice(&1_u32.to_be_bytes());
        malformed_payload.push(b'x');
        let archive =
            crate::recovery::archive_from_payload_for_test(malformed_payload, "recovery password")
                .expect("authenticated malformed archive");
        fs::write(&archive_path, archive).expect("archive file");
        let mut destination = Spool::open(&destination_path, TestKeyProvider::new([9_u8; 32]))
            .expect("destination spool");

        assert_eq!(
            destination
                .import_recovery_archive(&archive_path, "recovery password")
                .expect_err("malformed record"),
            CaptureError::InvalidRecoveryArchive
        );
        assert_eq!(capture_count(destination.connection()), 0);
    }

    #[test]
    fn missing_vault_key_for_existing_spool_fails_closed_on_restart() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let key_provider = test_key();
        {
            let mut spool = Spool::open(&path, key_provider.clone()).expect("open spool");
            spool.save_text_capture("do not replace me").expect("save");
        }

        key_provider.clear();
        assert!(matches!(
            Spool::open(&path, key_provider),
            Err(CaptureError::ExistingSpoolKeyMissing)
        ));
        assert!(path.exists());
    }

    #[test]
    fn replacement_key_for_existing_spool_fails_before_new_writes() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let key_provider = test_key();
        {
            let mut spool = Spool::open(&path, key_provider.clone()).expect("open spool");
            spool
                .save_text_capture("retain this encrypted capture")
                .expect("save");
        }

        key_provider.replace([9_u8; 32]);
        assert!(matches!(
            Spool::open(&path, key_provider),
            Err(CaptureError::ExistingSpoolKeyMismatch)
        ));
    }

    #[test]
    fn legacy_spool_with_captures_proves_the_key_before_creating_a_canary() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let key_provider = test_key();
        {
            let mut spool = Spool::open(&path, key_provider.clone()).expect("open spool");
            spool
                .save_text_capture("legacy encrypted capture")
                .expect("save");
            spool
                .connection()
                .execute_batch(
                    "DROP TABLE spool_key_canary;
                     UPDATE spool_metadata SET value = '1' WHERE key = 'schema_version';",
                )
                .expect("restore prototype schema shape");
        }

        let spool = Spool::open(&path, key_provider).expect("migrate legacy spool");
        let canary_rows: i64 = spool
            .connection()
            .query_row("SELECT COUNT(*) FROM spool_key_canary", [], |row| {
                row.get(0)
            })
            .expect("migrated canary");
        assert_eq!(canary_rows, 1);
        assert_eq!(spool.list_capture_receipts(5).expect("list").len(), 1);
    }

    #[test]
    fn legitimate_empty_legacy_v1_fails_closed_without_mutation() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let key_provider = test_key();
        {
            let spool = Spool::open(&path, key_provider.clone()).expect("open empty spool");
            spool
                .connection()
                .execute_batch(
                    "DROP TABLE spool_key_canary;
                     UPDATE spool_metadata SET value = '1' WHERE key = 'schema_version';
                     PRAGMA wal_checkpoint(TRUNCATE);",
                )
                .expect("restore empty v1 schema shape");
        }

        let before = readonly_connection(&path);
        assert_eq!(read_schema_version(&before).expect("legacy version"), "1");
        assert!(!table_exists(&before, "spool_key_canary").expect("canary absent"));
        let capture_count: i64 = before
            .query_row("SELECT COUNT(*) FROM captures", [], |row| row.get(0))
            .expect("empty captures");
        assert_eq!(capture_count, 0);
        let before_schema = schema_snapshot(&before);
        drop(before);
        let before_artifacts = sqlite_artifact_snapshot(&path);

        assert!(matches!(
            Spool::open(&path, key_provider),
            Err(CaptureError::ExistingEmptyLegacySpool)
        ));

        let after = readonly_connection(&path);
        assert_eq!(
            read_schema_version(&after).expect("version after failure"),
            "1"
        );
        assert!(!table_exists(&after, "spool_key_canary").expect("canary remains absent"));
        assert_eq!(schema_snapshot(&after), before_schema);
        drop(after);
        assert_eq!(sqlite_artifact_snapshot(&path), before_artifacts);
    }

    #[test]
    fn spoofed_empty_v1_that_passes_the_old_representative_query_fails_closed() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        fs::create_dir_all(path.parent().expect("spool parent")).expect("create spool parent");
        let writer = Connection::open(&path).expect("create spoofed SQLite file");
        writer
            .execute_batch(
                "CREATE TABLE spool_metadata (key TEXT PRIMARY KEY NOT NULL, value TEXT NOT NULL);
                 INSERT INTO spool_metadata (key, value) VALUES ('schema_version', '1');
                 CREATE TABLE captures (
                    capture_id TEXT PRIMARY KEY NOT NULL,
                    created_at_ms INTEGER NOT NULL,
                    payload_version INTEGER NOT NULL,
                    payload_nonce BLOB NOT NULL,
                    payload_ciphertext BLOB NOT NULL
                 );",
            )
            .expect("create convincing empty v1 subset");
        drop(writer);

        let before = readonly_connection(&path);
        assert_eq!(read_schema_version(&before).expect("spoofed version"), "1");
        let old_representative: Option<(String, i64, Vec<u8>, Vec<u8>)> = before
            .query_row(
                "SELECT capture_id, payload_version, payload_nonce, payload_ciphertext
                 FROM captures ORDER BY capture_id ASC LIMIT 1",
                [],
                |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?, row.get(3)?)),
            )
            .optional()
            .expect("old representative query passes");
        assert!(old_representative.is_none());
        assert!(!table_exists(&before, "spool_key_canary").expect("canary absent"));
        let before_schema = schema_snapshot(&before);
        drop(before);
        let before_artifacts = sqlite_artifact_snapshot(&path);

        assert!(matches!(
            Spool::open(&path, test_key()),
            Err(CaptureError::ExistingEmptyLegacySpool)
        ));

        let after = readonly_connection(&path);
        assert_eq!(
            read_schema_version(&after).expect("version after failure"),
            "1"
        );
        assert!(!table_exists(&after, "spool_key_canary").expect("canary remains absent"));
        assert_eq!(schema_snapshot(&after), before_schema);
        drop(after);
        assert_eq!(sqlite_artifact_snapshot(&path), before_artifacts);
    }

    #[test]
    fn wrong_key_legacy_v1_preflight_does_not_mutate_the_existing_spool() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let key_provider = test_key();
        {
            let mut spool = Spool::open(&path, key_provider.clone()).expect("open spool");
            spool
                .save_text_capture("legacy capture must remain untouched")
                .expect("save");
            spool
                .connection()
                .execute_batch(
                    "DROP TABLE spool_key_canary;
                     UPDATE spool_metadata SET value = '1' WHERE key = 'schema_version';
                     PRAGMA wal_checkpoint(TRUNCATE);",
                )
                .expect("restore and checkpoint prototype schema shape");
        }

        let before = readonly_connection(&path);
        let before_schema_version = read_schema_version(&before).expect("legacy schema version");
        let before_canary_table = table_exists(&before, "spool_key_canary").expect("canary state");
        assert_eq!(before_schema_version, "1");
        assert!(!before_canary_table);
        let before_capture: (String, i64, Vec<u8>, Vec<u8>) = before
            .query_row(
                "SELECT capture_id, payload_version, payload_nonce, payload_ciphertext
                 FROM captures LIMIT 1",
                [],
                |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?, row.get(3)?)),
            )
            .expect("legacy capture state");
        let before_journal_mode: String = before
            .query_row("PRAGMA journal_mode", [], |row| row.get(0))
            .expect("legacy journal mode");
        drop(before);
        let before_database = fs::read(&path).expect("database bytes");
        let before_wal = optional_file_bytes(&sqlite_sidecar_path(&path, "-wal"));
        let before_shm = optional_file_bytes(&sqlite_sidecar_path(&path, "-shm"));

        assert!(matches!(
            Spool::open(&path, TestKeyProvider::new([9_u8; 32])),
            Err(CaptureError::ExistingSpoolKeyMismatch)
        ));

        let after = readonly_connection(&path);
        assert_eq!(
            read_schema_version(&after).expect("schema version after failed open"),
            before_schema_version
        );
        assert_eq!(
            table_exists(&after, "spool_key_canary").expect("canary state after failed open"),
            before_canary_table
        );
        let after_capture: (String, i64, Vec<u8>, Vec<u8>) = after
            .query_row(
                "SELECT capture_id, payload_version, payload_nonce, payload_ciphertext
                 FROM captures LIMIT 1",
                [],
                |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?, row.get(3)?)),
            )
            .expect("capture state after failed open");
        assert_eq!(after_capture, before_capture);
        assert_eq!(
            after
                .query_row("PRAGMA journal_mode", [], |row| row.get::<_, String>(0))
                .expect("journal mode after failed open"),
            before_journal_mode
        );
        drop(after);
        assert_eq!(
            fs::read(&path).expect("database bytes after failed open"),
            before_database
        );
        assert_eq!(
            optional_file_bytes(&sqlite_sidecar_path(&path, "-wal")),
            before_wal
        );
        assert_eq!(
            optional_file_bytes(&sqlite_sidecar_path(&path, "-shm")),
            before_shm
        );
    }

    #[test]
    fn arbitrary_existing_sqlite_is_not_classified_as_an_empty_legacy_spool() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        fs::create_dir_all(path.parent().expect("spool parent")).expect("create spool parent");
        Connection::open(&path)
            .expect("create unrelated SQLite file")
            .execute_batch("CREATE TABLE unrelated (value TEXT NOT NULL);")
            .expect("create unrelated schema");

        assert!(matches!(
            Spool::open(&path, test_key()),
            Err(CaptureError::StorageUnavailable)
        ));
        let reader = readonly_connection(&path);
        assert!(table_exists(&reader, "unrelated").expect("unrelated table remains"));
        assert!(!table_exists(&reader, "spool_key_canary").expect("no canary table"));
    }

    #[test]
    fn concurrent_first_open_creates_one_shared_key_and_canary() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let key_provider = TestKeyProvider::empty();
        let start = Arc::new(Barrier::new(2));
        let first_path = path.clone();
        let first_provider = key_provider.clone();
        let first_start = Arc::clone(&start);
        let first = thread::spawn(move || {
            first_start.wait();
            Spool::open(first_path, first_provider).map(|_| ())
        });
        let second_path = path.clone();
        let second_provider = key_provider.clone();
        let second_start = Arc::clone(&start);
        let second = thread::spawn(move || {
            second_start.wait();
            Spool::open(second_path, second_provider).map(|_| ())
        });

        first
            .join()
            .expect("first initializer thread")
            .expect("first open");
        second
            .join()
            .expect("second initializer thread")
            .expect("second open");
        assert_eq!(key_provider.store_count(), 1);

        let spool = Spool::open(&path, key_provider).expect("reopen initialized spool");
        let canary_rows: i64 = spool
            .connection()
            .query_row("SELECT COUNT(*) FROM spool_key_canary", [], |row| {
                row.get(0)
            })
            .expect("single canary");
        assert_eq!(canary_rows, 1);
    }

    #[test]
    fn changed_key_observed_after_store_aborts_first_run_before_creating_a_database() {
        struct ReplacingKeyProvider {
            key: std::sync::Mutex<Option<[u8; 32]>>,
        }

        impl KeyProvider for ReplacingKeyProvider {
            fn load_existing(&self) -> Result<Option<EncryptionKey>> {
                self.key
                    .lock()
                    .map_err(|_| CaptureError::KeyUnavailable)?
                    .as_ref()
                    .map(|key| EncryptionKey::from_bytes(key))
                    .transpose()
            }

            fn store(&self, _key: &EncryptionKey) -> Result<()> {
                *self.key.lock().map_err(|_| CaptureError::KeyUnavailable)? = Some([8_u8; 32]);
                Ok(())
            }
        }

        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        assert!(matches!(
            Spool::open(
                &path,
                ReplacingKeyProvider {
                    key: std::sync::Mutex::new(None),
                },
            ),
            Err(CaptureError::KeyInitializationConflict)
        ));
        assert!(!path.exists());
    }

    #[test]
    fn failed_database_transaction_never_acknowledges_a_capture() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        spool
            .connection()
            .execute_batch(
                "CREATE TRIGGER reject_capture BEFORE INSERT ON captures
                 BEGIN SELECT RAISE(ABORT, 'deliberate storage failure'); END;",
            )
            .expect("test trigger");

        let error = spool
            .save_text_capture("must not be acknowledged")
            .expect_err("must fail");
        assert_eq!(error, CaptureError::StorageUnavailable);
        assert!(spool.list_capture_receipts(5).expect("list").is_empty());
        assert!(!error.to_string().contains("deliberate storage failure"));
    }

    #[test]
    fn deletion_is_a_device_scoped_tombstone() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        let receipt = spool
            .save_text_capture("keep until deliberate delete")
            .expect("save");

        let deleted = spool.delete_capture(&receipt.capture_id).expect("delete");
        assert_eq!(deleted.capture_id, receipt.capture_id);
        assert!(spool.list_capture_receipts(5).expect("list").is_empty());
        assert!(matches!(
            spool.get_capture(&receipt.capture_id),
            Err(CaptureError::CaptureNotFound)
        ));
        let discriminator_rows: i64 = spool
            .connection()
            .query_row(
                "SELECT COUNT(*) FROM capture_payload_formats WHERE capture_id = ?1",
                [&receipt.capture_id],
                |row| row.get(0),
            )
            .expect("tombstone retains capture-linked discriminator");
        assert_eq!(discriminator_rows, 1);
    }

    #[test]
    fn restart_finishes_only_committed_attachment_deletions() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        let mut receipts = Vec::new();
        for suffix in ["211", "212"] {
            let bytes = b"crash recovery attachment".to_vec();
            let descriptor = attachment_descriptor(
                &format!("01993a2c-0d40-7000-9000-000000000{suffix}"),
                AttachmentRole::Screenshot,
                "image/png",
                &bytes,
            );
            let receipt = spool
                .save_attachment_capture(
                    CaptureEnvelopeKind::Screenshot,
                    None,
                    AttachmentInput {
                        descriptor: descriptor.clone(),
                        reader: Cursor::new(bytes.clone()),
                    },
                )
                .expect("save attachment");
            spool
                .mark_delivery_committed(
                    &receipt.capture_id,
                    &receipt.capture_id,
                    "committed",
                    false,
                )
                .expect("acknowledge without removing original");
            receipts.push((receipt, descriptor, bytes));
        }
        let retained_before = attachment_store_snapshot(&path);
        // Also simulate a staged artifact retained at the deletion commit.
        let staged = stage_from_reader(
            &spool.attachment_root,
            &spool.key,
            &receipts[0].0.capture_id,
            &receipts[0].1,
            &mut Cursor::new(&receipts[0].2),
        )
        .expect("stage deletion fixture");
        let transaction = spool
            .connection
            .transaction()
            .expect("deletion transaction");
        transaction
            .execute(
                "UPDATE captures SET deleted_at_ms = 1 WHERE capture_id = ?1",
                [&receipts[0].0.capture_id],
            )
            .expect("commit-boundary tombstone");
        transaction
            .execute(
                "UPDATE capture_attachments SET staged_name = ?1 WHERE capture_id = ?2",
                params![staged.staged_name, receipts[0].0.capture_id],
            )
            .expect("durable cleanup journal");
        transaction
            .commit()
            .expect("commit before physical cleanup");
        assert_eq!(attachment_store_snapshot(&path).len(), 3);
        let deleted_storage_name: String = spool
            .connection
            .query_row(
                "SELECT storage_name FROM capture_attachments WHERE capture_id = ?1",
                [&receipts[0].0.capture_id],
                |row| row.get(0),
            )
            .expect("deleted blob name");
        drop(spool);

        let reopened = Spool::open(&path, test_key()).expect("repair committed deletion");
        let remaining = attachment_store_snapshot(&path);
        assert_eq!(remaining.len(), 1);
        assert_eq!(
            remaining,
            retained_before
                .into_iter()
                .filter(|(name, _)| { name != &format!("blobs/{deleted_storage_name}.ccat") })
                .collect::<Vec<_>>()
        );
        assert_eq!(
            reopened.list_capture_receipts(5).expect("receipts").len(),
            1
        );
        drop(reopened);
        Spool::open(&path, test_key()).expect("already absent cleanup is idempotent");
        assert_eq!(attachment_store_snapshot(&path), remaining);
    }

    #[cfg(unix)]
    #[test]
    fn failed_attachment_unlink_retains_committed_cleanup_eligibility() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        let bytes = b"retry failed unlink".to_vec();
        let receipt = spool
            .save_attachment_capture(
                CaptureEnvelopeKind::Screenshot,
                None,
                AttachmentInput {
                    descriptor: attachment_descriptor(
                        "01993a2c-0d40-7000-9000-000000000213",
                        AttachmentRole::Screenshot,
                        "image/png",
                        &bytes,
                    ),
                    reader: Cursor::new(bytes),
                },
            )
            .expect("save attachment");
        let blobs = spool.attachment_root.join("blobs");
        fs::set_permissions(&blobs, fs::Permissions::from_mode(0o500)).expect("prevent unlink");
        let result = spool.delete_capture(&receipt.capture_id);
        fs::set_permissions(&blobs, fs::Permissions::from_mode(0o700))
            .expect("restore blob directory");
        assert_eq!(
            result.expect_err("unlink fails"),
            CaptureError::StorageUnavailable
        );
        let eligible: bool = spool
            .connection
            .query_row(
                "SELECT c.deleted_at_ms IS NOT NULL AND a.state = 'acknowledged'
             FROM captures AS c JOIN capture_attachments AS a USING (capture_id)
             WHERE c.capture_id = ?1",
                [&receipt.capture_id],
                |row| row.get(0),
            )
            .expect("durable retry eligibility");
        assert!(eligible);
        assert_eq!(attachment_store_snapshot(&path).len(), 1);
        drop(spool);
        Spool::open(&path, test_key()).expect("retry cleanup on restart");
        assert!(attachment_store_snapshot(&path).is_empty());
    }

    #[test]
    fn unreadable_delivery_is_quarantined_before_claim_and_survives_retry_and_restart() {
        for malformed_authenticated_payload in [false, true] {
            let directory = tempfile::tempdir().expect("temporary directory");
            let path = spool_path(&directory);
            let mut spool = Spool::open(&path, test_key()).expect("open spool");
            let corrupt = spool
                .save_text_capture("oldest capture")
                .expect("save oldest");
            let valid = spool
                .save_text_capture("following valid capture")
                .expect("save next");
            spool
                .connection
                .execute(
                    "UPDATE captures SET created_at_ms = 1 WHERE capture_id = ?1",
                    [&corrupt.capture_id],
                )
                .expect("deterministic ordering");
            let ciphertext = if malformed_authenticated_payload {
                let payload = encrypt_bytes(&spool.key, &corrupt.capture_id, b"invalid envelope")
                    .expect("encrypt malformed logical payload");
                spool
                    .connection
                    .execute(
                        "UPDATE captures SET payload_nonce = ?1 WHERE capture_id = ?2",
                        params![payload.nonce, corrupt.capture_id],
                    )
                    .expect("fixture nonce");
                payload.ciphertext
            } else {
                vec![0_u8; 32]
            };
            spool
                .connection
                .execute(
                    "UPDATE captures SET payload_ciphertext = ?1 WHERE capture_id = ?2",
                    params![ciphertext, corrupt.capture_id],
                )
                .expect("corrupt one fixture record");
            let claimed = spool
                .claim_due_delivery()
                .expect("skip corrupt record")
                .expect("claim valid following capture in same invocation");
            assert_eq!(claimed.capture.receipt.capture_id, valid.capture_id);
            spool
                .mark_delivery_committed(&valid.capture_id, &valid.capture_id, "committed", false)
                .expect("complete valid fixture delivery");
            spool.retry_pending_delivery_now().expect("manual retry");
            let quarantined: (String, String, Vec<u8>) = spool
                .connection
                .query_row(
                    "SELECT delivery_state, last_error_code, payload_ciphertext
                 FROM captures WHERE capture_id = ?1",
                    [&corrupt.capture_id],
                    |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)),
                )
                .expect("quarantine state");
            assert_eq!(
                quarantined,
                (
                    "failed".to_owned(),
                    LOCAL_CAPTURE_UNREADABLE_ERROR.to_owned(),
                    ciphertext
                )
            );
            assert_eq!(
                spool
                    .list_capture_receipts(5)
                    .expect("receipt projection")
                    .into_iter()
                    .find(|receipt| receipt.capture_id == corrupt.capture_id)
                    .expect("failed receipt")
                    .delivery_state,
                DeliveryState::Failed
            );
            assert!(
                spool
                    .claim_due_delivery()
                    .expect("no automatic retry")
                    .is_none()
            );
            drop(spool);
            let mut reopened = Spool::open(&path, test_key()).expect("reopen quarantine");
            reopened
                .retry_pending_delivery_now()
                .expect("retry after restart");
            assert!(
                reopened
                    .claim_due_delivery()
                    .expect("quarantine remains excluded")
                    .is_none()
            );
            let durable: (String, String, Vec<u8>) = reopened
                .connection
                .query_row(
                    "SELECT delivery_state, last_error_code, payload_ciphertext
                 FROM captures WHERE capture_id = ?1",
                    [&corrupt.capture_id],
                    |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)),
                )
                .expect("durable quarantine");
            assert_eq!(durable, quarantined);
        }
    }

    #[test]
    fn delivery_database_failure_rolls_back_local_quarantine() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        let corrupt = spool
            .save_text_capture("corrupt fixture")
            .expect("save corrupt");
        spool
            .save_text_capture("valid fixture")
            .expect("save valid");
        spool
            .connection
            .execute(
                "UPDATE captures SET payload_ciphertext = zeroblob(32), created_at_ms = 1
             WHERE capture_id = ?1",
                [&corrupt.capture_id],
            )
            .expect("tamper fixture");
        spool
            .connection
            .execute_batch(
                "CREATE TRIGGER reject_delivery_lease BEFORE UPDATE OF delivery_state ON captures
             WHEN NEW.delivery_state = 'sending'
             BEGIN SELECT RAISE(ABORT, 'fixture database failure'); END;",
            )
            .expect("reject lease fixture");
        assert!(matches!(
            spool.claim_due_delivery(),
            Err(CaptureError::StorageUnavailable)
        ));
        let state: (String, Option<String>) = spool
            .connection
            .query_row(
                "SELECT delivery_state, last_error_code FROM captures WHERE capture_id = ?1",
                [&corrupt.capture_id],
                |row| Ok((row.get(0)?, row.get(1)?)),
            )
            .expect("rollback state");
        assert_eq!(state, ("pending".to_owned(), None));
    }

    #[test]
    fn wrong_canary_key_fails_before_record_quarantine_or_mutation() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let key_provider = test_key();
        let mut spool = Spool::open(&path, key_provider.clone()).expect("open spool");
        let capture = spool
            .save_text_capture("preserve wrong-key fixture")
            .expect("save");
        spool
            .connection
            .execute(
                "UPDATE captures SET payload_ciphertext = zeroblob(32) WHERE capture_id = ?1",
                [&capture.capture_id],
            )
            .expect("corrupt record with valid canary");
        drop(spool);
        // Keep the WAL reader lifecycle stable: opening a read-only WAL-mode
        // database can create empty sidecars without changing durable records.
        let witness = readonly_connection(&path);
        let before_state: (String, Option<String>, Vec<u8>) = witness
            .query_row(
                "SELECT delivery_state, last_error_code, payload_ciphertext
                 FROM captures WHERE capture_id = ?1",
                [&capture.capture_id],
                |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)),
            )
            .expect("state before wrong-key open");
        let before = sqlite_durable_artifact_snapshot(&path);
        key_provider.replace([9_u8; 32]);
        assert!(matches!(
            Spool::open(&path, key_provider),
            Err(CaptureError::ExistingSpoolKeyMismatch)
        ));
        let after = sqlite_durable_artifact_snapshot(&path);
        assert!(after.0 == before.0, "database bytes changed");
        assert!(after.1 == before.1, "durable WAL bytes changed");
        let after_state: (String, Option<String>, Vec<u8>) = witness
            .query_row(
                "SELECT delivery_state, last_error_code, payload_ciphertext
                 FROM captures WHERE capture_id = ?1",
                [&capture.capture_id],
                |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)),
            )
            .expect("state after wrong-key open");
        assert_eq!(after_state, before_state);
    }

    #[test]
    fn explicit_attachment_capture_deletion_removes_retained_encrypted_evidence() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        let bytes = b"explicit deletion attachment evidence".to_vec();
        let descriptor = attachment_descriptor(
            "01993a2c-0d40-7000-9000-000000000190",
            AttachmentRole::Screenshot,
            "image/png",
            &bytes,
        );
        let receipt = spool
            .save_attachment_capture(
                CaptureEnvelopeKind::Screenshot,
                Some("delete retained evidence"),
                AttachmentInput {
                    descriptor: descriptor.clone(),
                    reader: Cursor::new(bytes),
                },
            )
            .expect("save attachment capture");
        spool
            .record_attachment_uploaded(&receipt.capture_id, &descriptor.attachment_id, false)
            .expect("attachment upload receipt");
        spool
            .mark_delivery_committed(&receipt.capture_id, &receipt.capture_id, "committed", false)
            .expect("server acknowledgement");
        assert_eq!(attachment_store_snapshot(&path).len(), 1);

        spool
            .delete_capture(&receipt.capture_id)
            .expect("explicit delete");
        assert!(attachment_store_snapshot(&path).is_empty());
    }

    #[test]
    fn delete_refuses_an_active_delivery_lease_and_tombstone_excludes_future_claims() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        let active = spool
            .save_text_capture("active lease")
            .expect("save active");
        let claimed = spool
            .claim_due_delivery()
            .expect("claim")
            .expect("active claim");
        assert_eq!(claimed.capture.receipt.capture_id, active.capture_id);
        assert!(matches!(
            spool.delete_capture(&active.capture_id),
            Err(CaptureError::CaptureDeliveryInProgress)
        ));
        let tombstoned = spool
            .save_text_capture("delete before claim")
            .expect("save tombstone");
        spool
            .delete_capture(&tombstoned.capture_id)
            .expect("delete before claim");

        spool
            .defer_delivery_retry(&active.capture_id, now_ms().expect("clock"), "offline")
            .expect("return active claim");
        let next = spool
            .claim_due_delivery()
            .expect("claim after tombstone")
            .expect("active only");
        assert_eq!(next.capture.receipt.capture_id, active.capture_id);
        assert!(
            spool
                .claim_due_delivery()
                .expect("no tombstoned claim")
                .is_none()
        );
    }

    #[test]
    fn unavailable_key_provider_fails_closed_before_creating_a_database() {
        struct UnavailableKeyProvider;

        impl KeyProvider for UnavailableKeyProvider {
            fn load_existing(&self) -> Result<Option<EncryptionKey>> {
                Err(CaptureError::KeyUnavailable)
            }

            fn store(&self, _key: &EncryptionKey) -> Result<()> {
                Err(CaptureError::KeyUnavailable)
            }
        }

        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        assert!(matches!(
            Spool::open(&path, UnavailableKeyProvider),
            Err(CaptureError::KeyUnavailable)
        ));
        assert!(!path.exists());
    }

    #[cfg(unix)]
    #[test]
    fn spool_directory_and_database_are_private_on_posix() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let spool = Spool::open(&path, test_key()).expect("open spool");
        let spool_directory = path.parent().expect("spool parent");

        drop(spool);
        fs::set_permissions(spool_directory, fs::Permissions::from_mode(0o755))
            .expect("loosen directory permissions for the test");
        fs::set_permissions(&path, fs::Permissions::from_mode(0o644))
            .expect("loosen database permissions for the test");
        let _spool = Spool::open(&path, test_key()).expect("reopen spool");

        assert_eq!(
            fs::metadata(spool_directory)
                .expect("spool directory metadata")
                .permissions()
                .mode()
                & 0o777,
            0o700
        );
        assert_eq!(
            fs::metadata(&path)
                .expect("database metadata")
                .permissions()
                .mode()
                & 0o777,
            0o600
        );
        let lock_path = initialization_lock_path(&path).expect("lock path");
        assert_eq!(
            fs::metadata(lock_path)
                .expect("lock metadata")
                .permissions()
                .mode()
                & 0o777,
            0o600
        );
    }

    fn screenshot_test_input() -> AttachmentInput<Cursor<Vec<u8>>> {
        let bytes = b"synthetic screenshot image bytes".to_vec();
        let descriptor = attachment_descriptor(
            &Uuid::now_v7().to_string(),
            AttachmentRole::Screenshot,
            "image/png",
            &bytes,
        );
        AttachmentInput {
            descriptor,
            reader: Cursor::new(bytes),
        }
    }

    fn voice_test_input() -> AttachmentInput<Cursor<Vec<u8>>> {
        let bytes = b"synthetic voice recording bytes".to_vec();
        let descriptor = attachment_descriptor(
            &Uuid::now_v7().to_string(),
            AttachmentRole::Audio,
            "audio/wav",
            &bytes,
        );
        AttachmentInput {
            descriptor,
            reader: Cursor::new(bytes),
        }
    }

    #[test]
    fn every_ordinary_capture_path_keeps_the_client_name_but_annotations_do_not() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        let existing = spool
            .save_text_capture("Synthetic capture before naming")
            .expect("old capture");
        assert_eq!(
            spool.get_capture(&existing.capture_id).unwrap().client_name,
            None
        );
        spool
            .set_client_name(Some("Synthetic laptop".into()))
            .expect("set client name");
        assert_eq!(
            spool.get_capture(&existing.capture_id).unwrap().client_name,
            None,
            "an existing capture is not rewritten"
        );

        let text = spool
            .save_text_capture("Synthetic typed capture")
            .expect("text capture");
        assert_eq!(
            spool
                .get_capture(&text.capture_id)
                .unwrap()
                .client_name
                .as_deref(),
            Some("Synthetic laptop")
        );

        let clipboard = spool
            .save_desktop_clipboard_capture(
                "Synthetic clipboard capture",
                SourceCaptureAction::Save,
            )
            .expect("clipboard capture");
        assert_eq!(
            spool
                .get_capture(&clipboard.capture_id)
                .unwrap()
                .client_name
                .as_deref(),
            Some("Synthetic laptop")
        );

        let selection = spool
            .save_desktop_accessibility_selection(
                "Synthetic selected passage",
                SourceCaptureAction::Save,
                Some("Synthetic Reader".into()),
                None,
            )
            .expect("selection capture");
        assert_eq!(
            spool
                .get_capture(&selection.capture_id)
                .unwrap()
                .client_name
                .as_deref(),
            Some("Synthetic laptop")
        );

        let request_id = Uuid::now_v7().to_string();
        let browser_capture = browser_selection(BrowserCaptureAction::SaveSelection);
        let browser = spool
            .save_browser_selection_capture(&request_id, &browser_capture)
            .expect("browser capture");
        assert_eq!(
            spool
                .get_capture(&browser.capture_id)
                .unwrap()
                .client_name
                .as_deref(),
            Some("Synthetic laptop")
        );
        spool
            .set_client_name(Some("Synthetic renamed laptop".into()))
            .expect("rename");
        let retried = spool
            .save_browser_selection_capture(&request_id, &browser_capture)
            .expect("retry keeps the original capture");
        assert_eq!(retried.capture_id, browser.capture_id);
        assert_eq!(retried.created_at_ms, browser.created_at_ms);
        assert_eq!(retried.idempotency_key, browser.idempotency_key);
        assert_eq!(
            Uuid::parse_str(&browser.idempotency_key["browser:".len()..]).unwrap(),
            Uuid::parse_str(&request_id).unwrap()
        );
        assert_eq!(
            spool
                .get_capture(&browser.capture_id)
                .unwrap()
                .client_name
                .as_deref(),
            Some("Synthetic laptop"),
            "a preference change never rewrites an existing capture"
        );
        spool
            .set_client_name(Some("Synthetic laptop".into()))
            .expect("restore client name");

        let screenshot = accepted_attachment(
            spool
                .save_attachment_capture_with_outcome(
                    CaptureEnvelopeKind::Screenshot,
                    Some("Synthetic screenshot description"),
                    screenshot_test_input(),
                )
                .expect("screenshot capture"),
        );
        assert_eq!(
            spool
                .get_capture(&screenshot.capture_id)
                .unwrap()
                .client_name
                .as_deref(),
            Some("Synthetic laptop")
        );

        let voice = accepted_attachment(
            spool
                .save_attachment_capture_with_outcome(
                    CaptureEnvelopeKind::Voice,
                    None,
                    voice_test_input(),
                )
                .expect("voice capture"),
        );
        assert_eq!(
            spool
                .get_capture(&voice.capture_id)
                .unwrap()
                .client_name
                .as_deref(),
            Some("Synthetic laptop")
        );

        let draft = spool.load_ordinary_draft().expect("draft");
        let draft = spool
            .update_ordinary_draft(
                &draft.draft_id,
                0,
                "Synthetic draft save",
                None,
                None,
                None,
                None,
            )
            .expect("write draft");
        let committed = spool
            .commit_ordinary_draft(&draft.draft_id, draft.revision)
            .expect("commit draft");
        assert_eq!(
            spool
                .get_capture(&committed.receipt.capture_id)
                .unwrap()
                .client_name
                .as_deref(),
            Some("Synthetic laptop")
        );

        let draft = spool.load_ordinary_draft().expect("draft with screenshot");
        let staged = spool
            .stage_screenshot_in_ordinary_draft(
                &draft.draft_id,
                draft.revision,
                screenshot_test_input(),
            )
            .expect("stage draft screenshot");
        let committed = spool
            .commit_ordinary_draft(&staged.draft_id, staged.revision)
            .expect("commit screenshot draft");
        assert_eq!(
            spool
                .get_capture(&committed.receipt.capture_id)
                .unwrap()
                .client_name
                .as_deref(),
            Some("Synthetic laptop")
        );

        let parent = accepted_attachment(
            spool
                .save_attachment_capture_with_annotation_intent(
                    CaptureEnvelopeKind::Screenshot,
                    Some("Synthetic screenshot with annotation"),
                    screenshot_test_input(),
                    Uuid::now_v7().to_string(),
                    AnnotationIntentMode::Write,
                )
                .expect("screenshot holder"),
        );
        let annotation = spool
            .save_annotation_text(&parent.capture_id, "Synthetic annotation")
            .expect("annotation");
        let annotation_capture = spool.get_capture(&annotation.capture_id).unwrap();
        assert_eq!(annotation_capture.client_name, None);
        assert_eq!(annotation_capture.title, None);
        assert_eq!(annotation_capture.destination, None);
    }

    #[test]
    fn capture_title_destination_and_client_name_never_enter_sqlite_or_wal() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = spool_path(&directory);
        let mut spool = Spool::open(&path, test_key()).expect("open spool");
        spool
            .set_client_name(Some("Synthetic-client-marker-71".into()))
            .expect("client name");
        let draft = spool.load_ordinary_draft().expect("draft");
        let draft = spool
            .update_ordinary_draft(
                &draft.draft_id,
                0,
                "Synthetic-body-marker-71",
                None,
                Some("Synthetic-title-marker-71".into()),
                Some(crate::capture::CaptureDestinationKind::Task),
                None,
            )
            .expect("write draft");
        for suffix in ["", "-wal"] {
            let candidate = PathBuf::from(format!("{}{suffix}", path.display()));
            if let Ok(bytes) = fs::read(candidate) {
                for needle in [
                    "Synthetic-title-marker-71",
                    "Synthetic-client-marker-71",
                    "Synthetic-body-marker-71",
                ] {
                    assert!(
                        !bytes
                            .windows(needle.len())
                            .any(|window| window == needle.as_bytes()),
                        "plaintext {needle} persisted before commit"
                    );
                }
            }
        }
        spool
            .commit_ordinary_draft(&draft.draft_id, draft.revision)
            .expect("commit");
        for suffix in ["", "-wal"] {
            let candidate = PathBuf::from(format!("{}{suffix}", path.display()));
            if let Ok(bytes) = fs::read(candidate) {
                for needle in [
                    "Synthetic-title-marker-71",
                    "Synthetic-client-marker-71",
                    "Synthetic-body-marker-71",
                ] {
                    assert!(
                        !bytes
                            .windows(needle.len())
                            .any(|window| window == needle.as_bytes()),
                        "plaintext {needle} persisted after commit"
                    );
                }
            }
        }
    }
}
