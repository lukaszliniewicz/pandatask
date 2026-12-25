use rusqlite::{Connection, OptionalExtension, TransactionBehavior, params};
use serde::{Deserialize, Serialize};
use uuid::Uuid;
use zeroize::{Zeroize, Zeroizing};

use super::{Spool, insert_new_capture, now_ms, read_capture_by_id, validate_capture_id};
use crate::{
    capture::{
        CaptureContentFormat, CaptureDestinationKind, CaptureReceipt, DeliveryState,
        MAX_CAPTURE_BYTES, PasteHint, SourceCaptureAction, SourceObservationCapture,
        SourceObservationMethod, SourceObservationQuote, add_capture_metadata,
        encode_desktop_editor_paste_capture, encode_source_observation_capture,
        encode_text_capture, validate_capture_text, validate_capture_title, validate_paste_hint,
        validate_source_observation_capture,
    },
    crypto::{EncryptedPayload, decrypt_bytes, encrypt_bytes},
    error::{CaptureError, Result},
    key_store::{EncryptionKey, KeyProvider},
};

const MAX_DRAFT_JSON_BYTES: usize = 1024 * 1024;

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct OrdinaryDraft {
    pub draft_id: String,
    pub revision: u64,
    pub text: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub title: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub destination: Option<CaptureDestinationKind>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub content_format: Option<CaptureContentFormat>,
    pub paste_hint: Option<PasteHint>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub selection_source: Option<SourceObservationCapture>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub screenshot: Option<super::OrdinaryDraftScreenshot>,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum OrdinaryDraftRestoreOutcome {
    Restored,
    Unchanged,
    Conflict,
    AlreadyCommitted,
}

#[derive(Clone, Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct OrdinaryDraftCommit {
    pub receipt: CaptureReceipt,
    pub draft: OrdinaryDraft,
}

#[derive(Serialize, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
struct DraftPayload {
    text: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    title: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    destination: Option<CaptureDestinationKind>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    content_format: Option<CaptureContentFormat>,
    paste_hint: Option<PasteHint>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    selection_source: Option<SourceObservationCapture>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    screenshot: Option<super::OrdinaryDraftScreenshot>,
}

impl Drop for DraftPayload {
    fn drop(&mut self) {
        self.text.zeroize();
        if let Some(title) = self.title.as_mut() {
            title.zeroize();
        }
        self.paste_hint.zeroize();
        zeroize_source_observation_capture(&mut self.selection_source);
    }
}

impl<K: KeyProvider> Spool<K> {
    pub fn restore_ordinary_draft_from_recovery(
        &mut self,
        incoming: &OrdinaryDraft,
    ) -> Result<OrdinaryDraftRestoreOutcome> {
        validate_recovery_draft(incoming)?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let committed: bool = transaction
            .query_row(
                "SELECT EXISTS(SELECT 1 FROM captures WHERE capture_id = ?1)",
                [&incoming.draft_id],
                |row| row.get(0),
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let outcome = if committed {
            OrdinaryDraftRestoreOutcome::AlreadyCommitted
        } else {
            if let Some(screenshot) = &incoming.screenshot {
                super::ordinary_draft_screenshot::verify_holder(
                    &transaction,
                    &self.key,
                    &self.device_id,
                    screenshot,
                    false,
                )
                .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
            }
            let current = read_draft(&transaction, &self.key)?;
            match current {
                Some(current) if current == *incoming => OrdinaryDraftRestoreOutcome::Unchanged,
                Some(current)
                    if !current.text.is_empty()
                        || current.title.is_some()
                        || current.screenshot.is_some() =>
                {
                    OrdinaryDraftRestoreOutcome::Conflict
                }
                Some(current) => {
                    replace_draft(&transaction, &self.key, &current, incoming)?;
                    OrdinaryDraftRestoreOutcome::Restored
                }
                None => {
                    let encrypted = encrypt_draft(&self.key, incoming)?;
                    transaction.execute(
                        "INSERT INTO ordinary_draft_slot
                         (slot,draft_id,revision,payload_version,nonce,ciphertext) VALUES (1,?1,?2,?3,?4,?5)",
                        params![incoming.draft_id, incoming.revision as i64, encrypted.version, encrypted.nonce, encrypted.ciphertext],
                    ).map_err(|_| CaptureError::StorageUnavailable)?;
                    OrdinaryDraftRestoreOutcome::Restored
                }
            }
        };
        if matches!(
            outcome,
            OrdinaryDraftRestoreOutcome::Restored | OrdinaryDraftRestoreOutcome::Unchanged
        ) && let Some(screenshot) = &incoming.screenshot
        {
            super::ordinary_draft_screenshot::bind_holder(
                &transaction,
                &incoming.draft_id,
                &screenshot.capture_id,
            )?;
        }
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        Ok(outcome)
    }

    pub fn load_ordinary_draft(&mut self) -> Result<OrdinaryDraft> {
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let draft = match read_draft(&transaction, &self.key)? {
            Some(draft) => draft,
            None => {
                let draft = fresh_draft();
                let encrypted = encrypt_draft(&self.key, &draft)?;
                transaction
                    .execute(
                        "INSERT INTO ordinary_draft_slot
                         (slot, draft_id, revision, payload_version, nonce, ciphertext)
                         VALUES (1, ?1, ?2, ?3, ?4, ?5)",
                        params![
                            draft.draft_id,
                            0_i64,
                            encrypted.version,
                            encrypted.nonce,
                            encrypted.ciphertext
                        ],
                    )
                    .map_err(|_| CaptureError::StorageUnavailable)?;
                draft
            }
        };
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        Ok(draft)
    }

    #[allow(clippy::too_many_arguments)]
    pub fn update_ordinary_draft(
        &mut self,
        draft_id: &str,
        expected_revision: u64,
        text: &str,
        paste_hint: Option<PasteHint>,
        title: Option<String>,
        destination: Option<CaptureDestinationKind>,
        content_format: Option<CaptureContentFormat>,
    ) -> Result<OrdinaryDraft> {
        let title = title.map(Zeroizing::new);
        validate_capture_id(draft_id)?;
        let mut payload = DraftPayload {
            text: text.to_owned(),
            title: title.map(|title| title.as_str().to_owned()),
            destination,
            content_format,
            paste_hint,
            selection_source: None,
            screenshot: None,
        };
        validate_draft_payload(&payload.text)?;
        if let Some(error) = payload
            .title
            .as_deref()
            .and_then(|title| validate_capture_title(title).err())
        {
            payload.paste_hint.zeroize();
            return Err(error);
        }
        if payload
            .paste_hint
            .as_ref()
            .is_some_and(|hint| validate_paste_hint(hint, text).is_err())
        {
            payload.paste_hint.zeroize();
            payload.paste_hint = None;
        }
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let mut current =
            read_draft(&transaction, &self.key)?.ok_or(CaptureError::DraftConflict)?;
        require_revision(&current, draft_id, expected_revision)?;
        // The quotation is immutable evidence, independent of editable body text.
        // Upgrade an older unedited desktop selection before the first edit.
        preserve_original_quote(&mut current.selection_source, &current.text);
        payload.selection_source = if payload.text.trim().is_empty()
            || (payload.text != current.text
                && current
                    .selection_source
                    .as_ref()
                    .is_some_and(|s| s.source.quote.is_none()))
        {
            None
        } else {
            std::mem::take(&mut current.selection_source)
        };
        let revision = expected_revision
            .checked_add(1)
            .filter(|revision| *revision <= i64::MAX as u64)
            .ok_or(CaptureError::DraftConflict)?;
        let draft = OrdinaryDraft {
            draft_id: draft_id.to_owned(),
            revision,
            text: std::mem::take(&mut payload.text),
            title: payload.title.take(),
            destination: payload.destination,
            content_format: payload.content_format,
            paste_hint: payload.paste_hint.take(),
            selection_source: payload.selection_source.take(),
            screenshot: current.screenshot.clone(),
        };
        replace_draft(&transaction, &self.key, &current, &draft)?;
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        Ok(draft)
    }

    /// Stages an explicit desktop selection in the encrypted review draft.
    /// This does not create a capture row; delivery still requires Save.
    pub fn stage_selection_in_ordinary_draft(
        &mut self,
        draft_id: &str,
        expected_revision: u64,
        selection_text: &str,
        source: Option<SourceObservationCapture>,
    ) -> Result<OrdinaryDraft> {
        validate_capture_id(draft_id)?;
        validate_capture_text(selection_text)?;
        let source = with_passage(source, selection_text)?;
        let formatted = crate::selection_quote::format_selection(selection_text, source.as_ref());
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let mut current =
            read_draft(&transaction, &self.key)?.ok_or(CaptureError::DraftConflict)?;
        require_revision(&current, draft_id, expected_revision)?;

        // A repeated trailing import is idempotent, including its citation.
        // Historical raw drafts remain readable and can gain missing metadata
        // without duplicating the selected text.
        let already_present = current.text.ends_with(&formatted)
            || (current.text == selection_text
                && (current.selection_source.is_none()
                    || current
                        .selection_source
                        .as_ref()
                        .zip(source.as_ref())
                        .is_some_and(|(old, new)| {
                            same_selection_source_except_observed_at(old, new)
                        })))
            || (source.is_none()
                && current
                    .text
                    .strip_suffix(selection_text)
                    .is_some_and(|prefix| prefix.ends_with("\n\n")));
        if already_present && (current.selection_source.is_some() || source.is_none()) {
            transaction
                .commit()
                .map_err(|_| CaptureError::StorageUnavailable)?;
            return Ok(current);
        }
        let text = if already_present {
            current.text.clone()
        } else if current.text.is_empty() {
            formatted
        } else {
            format!(
                "{}{}{}",
                current.text,
                if current.text.ends_with("\n\n") {
                    ""
                } else {
                    "\n\n"
                },
                formatted
            )
        };
        preserve_original_quote(&mut current.selection_source, &current.text);
        validate_draft_payload(&text)?;
        let revision = expected_revision
            .checked_add(1)
            .filter(|revision| *revision <= i64::MAX as u64)
            .ok_or(CaptureError::DraftConflict)?;
        let draft = OrdinaryDraft {
            draft_id: draft_id.to_owned(),
            revision,
            text,
            title: current.title.clone(),
            destination: current.destination,
            content_format: current.content_format,
            paste_hint: None,
            screenshot: current.screenshot.clone(),
            // Keep the first structured source. Later selections each carry
            // their own editable citation, without erasing earlier evidence.
            selection_source: current.selection_source.clone().or(source),
        };
        replace_draft(&transaction, &self.key, &current, &draft)?;
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        Ok(draft)
    }

    /// Commits only the authenticated persisted revision. Retrying a finalized
    /// ID returns its receipt and leaves the subsequent composing slot intact.
    pub fn commit_ordinary_draft(
        &mut self,
        draft_id: &str,
        expected_revision: u64,
    ) -> Result<OrdinaryDraftCommit> {
        validate_capture_id(draft_id)?;
        let client_name = self.client_name.clone();
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let mut current =
            read_draft(&transaction, &self.key)?.ok_or(CaptureError::DraftConflict)?;
        if current.draft_id != draft_id {
            let stored = read_capture_by_id(&transaction, draft_id, &self.device_id)?
                .ok_or(CaptureError::DraftConflict)?;
            transaction
                .commit()
                .map_err(|_| CaptureError::StorageUnavailable)?;
            return Ok(OrdinaryDraftCommit {
                receipt: stored.receipt,
                draft: current,
            });
        }
        require_revision(&current, draft_id, expected_revision)?;
        if current.screenshot.is_some() {
            drop(transaction);
            return self.commit_ordinary_draft_screenshot(current);
        }
        let timestamp = now_ms()?;
        let encoded = match current.selection_source.as_ref() {
            Some(source) => encode_source_observation_capture(&current.text, source.clone()),
            None => match current.paste_hint.as_ref() {
                Some(hint) => encode_desktop_editor_paste_capture(&current.text, hint, timestamp)
                    .or_else(|_| encode_text_capture(&current.text)),
                None => encode_text_capture(&current.text),
            },
        };
        let title = current
            .title
            .as_ref()
            .map(|title| Zeroizing::new(title.clone()));
        let destination = current.destination;
        current.paste_hint.zeroize();
        current.text.zeroize();
        if let Some(title) = current.title.as_mut() {
            title.zeroize();
        }
        zeroize_source_observation_capture(&mut current.selection_source);
        let encoded = encoded?;
        let encoded = add_capture_metadata(
            &encoded,
            title.as_ref().map(|title| title.as_str()),
            destination,
            None,
            current.content_format,
        )?;
        drop(title);
        let envelope = Zeroizing::new(super::add_client_name_to_envelope(
            client_name.as_deref(),
            &encoded,
        )?);
        let idempotency_key = format!("compass:{draft_id}");
        insert_new_capture(
            &transaction,
            &self.key,
            &self.device_id,
            draft_id,
            &idempotency_key,
            timestamp,
            &envelope,
        )?;
        let draft = fresh_draft();
        replace_draft(&transaction, &self.key, &current, &draft)?;
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        Ok(OrdinaryDraftCommit {
            receipt: CaptureReceipt {
                capture_id: draft_id.to_owned(),
                created_at_ms: timestamp,
                delivery_state: DeliveryState::Pending,
                idempotency_key,
            },
            draft,
        })
    }
}

pub(super) fn fresh_draft() -> OrdinaryDraft {
    OrdinaryDraft {
        draft_id: Uuid::now_v7().to_string(),
        revision: 0,
        text: String::new(),
        title: None,
        destination: None,
        content_format: None,
        paste_hint: None,
        selection_source: None,
        screenshot: None,
    }
}

fn draft_aad(draft_id: &str, revision: u64) -> String {
    format!("pandatask-capture:ordinary-draft:v1:{draft_id}:{revision}")
}

pub(super) fn require_revision(draft: &OrdinaryDraft, draft_id: &str, revision: u64) -> Result<()> {
    if draft.draft_id != draft_id || draft.revision != revision {
        return Err(CaptureError::DraftConflict);
    }
    Ok(())
}

fn validate_draft_payload(text: &str) -> Result<()> {
    if text.len() > MAX_CAPTURE_BYTES {
        return Err(CaptureError::CaptureTooLarge);
    }
    Ok(())
}

fn validate_draft_selection_source(source: &SourceObservationCapture, text: &str) -> Result<()> {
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
    Ok(())
}

/// The source of a selection, checked against it and holding its exact words.
pub(super) fn with_passage(
    mut source: Option<SourceObservationCapture>,
    passage: &str,
) -> Result<Option<SourceObservationCapture>> {
    if let Some(source) = source.as_ref() {
        validate_draft_selection_source(source, passage)?;
        if source
            .source
            .quote
            .as_ref()
            .is_some_and(|quote| quote.exact != passage)
        {
            return Err(CaptureError::InvalidSourceObservation);
        }
    }
    preserve_original_quote(&mut source, passage);
    Ok(source)
}

fn preserve_original_quote(source: &mut Option<SourceObservationCapture>, original: &str) {
    if let Some(source) = source
        && source.source.producer.identity == "pandatask-capture"
        && source.source.method == SourceObservationMethod::DesktopAccessibilitySelection
        && source.source.quote.is_none()
    {
        source.source.quote = Some(SourceObservationQuote {
            exact: original.to_owned(),
        });
    }
}

fn same_selection_source_except_observed_at(
    current: &SourceObservationCapture,
    incoming: &SourceObservationCapture,
) -> bool {
    let mut comparable = incoming.clone();
    comparable.source.observed_at_ms = current.source.observed_at_ms;
    let same = current == &comparable;
    let mut comparable = Some(comparable);
    zeroize_source_observation_capture(&mut comparable);
    same
}

fn zeroize_source_observation_capture(source: &mut Option<SourceObservationCapture>) {
    if let Some(capture) = source.as_mut() {
        let observation = &mut capture.source;
        observation.producer.identity.zeroize();
        observation.producer.version.zeroize();
        observation.url.zeroize();
        observation.frame_url.zeroize();
        observation.title.zeroize();
        observation.application.zeroize();
        observation.window.zeroize();
        observation.file_locator.zeroize();
        if let Some(quote) = observation.quote.as_mut() {
            quote.exact.zeroize();
        }
        observation.paste_context.zeroize();
    }
    source.take();
}

fn encrypt_draft(key: &EncryptionKey, draft: &OrdinaryDraft) -> Result<EncryptedPayload> {
    #[derive(Serialize)]
    #[serde(rename_all = "camelCase")]
    struct BorrowedPayload<'a> {
        text: &'a str,
        #[serde(skip_serializing_if = "Option::is_none")]
        title: Option<&'a str>,
        #[serde(skip_serializing_if = "Option::is_none")]
        destination: Option<CaptureDestinationKind>,
        #[serde(skip_serializing_if = "Option::is_none")]
        content_format: Option<CaptureContentFormat>,
        paste_hint: Option<&'a PasteHint>,
        #[serde(skip_serializing_if = "Option::is_none")]
        selection_source: Option<&'a SourceObservationCapture>,
        #[serde(skip_serializing_if = "Option::is_none")]
        screenshot: Option<&'a super::OrdinaryDraftScreenshot>,
    }
    let mut serialized = Zeroizing::new(Vec::new());
    serde_json::to_writer(
        &mut *serialized,
        &BorrowedPayload {
            text: &draft.text,
            title: draft.title.as_deref(),
            destination: draft.destination,
            content_format: draft.content_format,
            paste_hint: draft.paste_hint.as_ref(),
            selection_source: draft.selection_source.as_ref(),
            screenshot: draft.screenshot.as_ref(),
        },
    )
    .map_err(|_| CaptureError::StorageUnavailable)?;
    if serialized.len() > MAX_DRAFT_JSON_BYTES {
        return Err(CaptureError::CaptureTooLarge);
    }
    encrypt_bytes(
        key,
        &draft_aad(&draft.draft_id, draft.revision),
        &serialized,
    )
}

pub(super) fn read_draft(
    connection: &Connection,
    key: &EncryptionKey,
) -> Result<Option<OrdinaryDraft>> {
    let stored = connection
        .query_row(
            "SELECT draft_id, revision, payload_version, nonce, ciphertext
         FROM ordinary_draft_slot WHERE slot = 1",
            [],
            |row| {
                Ok((
                    row.get::<_, String>(0)?,
                    row.get::<_, i64>(1)?,
                    row.get::<_, i64>(2)?,
                    row.get::<_, Vec<u8>>(3)?,
                    row.get::<_, Vec<u8>>(4)?,
                ))
            },
        )
        .optional()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    let Some((draft_id, revision, version, nonce, ciphertext)) = stored else {
        return Ok(None);
    };
    if ciphertext.len() > MAX_DRAFT_JSON_BYTES + 16 {
        return Err(CaptureError::UnreadableCapture);
    }
    let id = Uuid::parse_str(&draft_id).map_err(|_| CaptureError::UnreadableCapture)?;
    if id.get_version_num() != 7 {
        return Err(CaptureError::UnreadableCapture);
    }
    let revision = u64::try_from(revision).map_err(|_| CaptureError::UnreadableCapture)?;
    let plaintext = Zeroizing::new(decrypt_bytes(
        key,
        &draft_aad(&draft_id, revision),
        version,
        &nonce,
        &ciphertext,
    )?);
    let mut payload: DraftPayload =
        serde_json::from_slice(&plaintext).map_err(|_| CaptureError::UnreadableCapture)?;
    validate_draft_payload(&payload.text).map_err(|_| CaptureError::UnreadableCapture)?;
    if let Some(title) = payload.title.as_deref() {
        validate_capture_title(title).map_err(|_| CaptureError::UnreadableCapture)?;
    }
    if let Some(hint) = &payload.paste_hint {
        validate_paste_hint(hint, &payload.text).map_err(|_| CaptureError::UnreadableCapture)?;
    }
    // Older versions kept the source when a selection was erased to whitespace.
    // Clear it in memory so the draft opens without rewriting the encrypted row.
    if payload.text.trim().is_empty() {
        zeroize_source_observation_capture(&mut payload.selection_source);
    } else if let Some(source) = &payload.selection_source {
        validate_draft_selection_source(source, &payload.text)
            .map_err(|_| CaptureError::UnreadableCapture)?;
    }
    if let Some(screenshot) = &payload.screenshot {
        super::ordinary_draft_screenshot::validate_reference(screenshot)
            .map_err(|_| CaptureError::UnreadableCapture)?;
    }
    Ok(Some(OrdinaryDraft {
        draft_id,
        revision,
        text: std::mem::take(&mut payload.text),
        title: payload.title.take(),
        destination: payload.destination,
        content_format: payload.content_format,
        paste_hint: payload.paste_hint.take(),
        selection_source: payload.selection_source.take(),
        screenshot: payload.screenshot.take(),
    }))
}

pub(super) fn validate_recovery_draft(draft: &OrdinaryDraft) -> Result<()> {
    let id = Uuid::parse_str(&draft.draft_id).map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    if id.get_version_num() != 7
        || id.to_string() != draft.draft_id
        || draft.revision > i64::MAX as u64
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    validate_draft_payload(&draft.text).map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    if let Some(title) = draft.title.as_deref() {
        validate_capture_title(title).map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    }
    if let Some(screenshot) = &draft.screenshot {
        if screenshot.capture_id == draft.draft_id {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        super::ordinary_draft_screenshot::validate_reference(screenshot)
            .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    }
    if let Some(hint) = &draft.paste_hint {
        validate_paste_hint(hint, &draft.text).map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    }
    if let Some(source) = &draft.selection_source {
        validate_draft_selection_source(source, &draft.text)
            .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    }
    Ok(())
}

pub(super) fn replace_draft(
    connection: &Connection,
    key: &EncryptionKey,
    current: &OrdinaryDraft,
    draft: &OrdinaryDraft,
) -> Result<()> {
    let encrypted = encrypt_draft(key, draft)?;
    let changed = connection
        .execute(
            "UPDATE ordinary_draft_slot SET draft_id = ?1, revision = ?2, payload_version = ?3,
         nonce = ?4, ciphertext = ?5 WHERE slot = 1 AND draft_id = ?6 AND revision = ?7",
            params![
                draft.draft_id,
                draft.revision as i64,
                encrypted.version,
                encrypted.nonce,
                encrypted.ciphertext,
                current.draft_id,
                current.revision as i64
            ],
        )
        .map_err(|_| CaptureError::StorageUnavailable)?;
    if changed != 1 {
        return Err(CaptureError::DraftConflict);
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use std::{fs, path::PathBuf};

    use super::*;
    use crate::{capture::PasteContext, key_store::TestKeyProvider};

    fn provider() -> TestKeyProvider {
        TestKeyProvider::new([73; 32])
    }

    fn fixture() -> (tempfile::TempDir, PathBuf, Spool<TestKeyProvider>) {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = directory.path().join("state").join("draft.sqlite3");
        let spool = Spool::open(&path, provider()).expect("open isolated spool");
        (directory, path, spool)
    }

    fn hint(text: &str, fragment: &str) -> PasteHint {
        PasteHint {
            pasted_fragment: fragment.to_owned(),
            post_paste_draft: text.to_owned(),
            paste_context: PasteContext {
                offered_formats: vec!["text/plain".to_owned()],
                clipboard_reported_uris: None,
                html_content_links: None,
                files: None,
            },
        }
    }

    fn capture_count(spool: &Spool<TestKeyProvider>) -> i64 {
        spool
            .connection
            .query_row("SELECT COUNT(*) FROM captures", [], |row| row.get(0))
            .expect("capture count")
    }

    fn draft_storage(spool: &Spool<TestKeyProvider>) -> (String, i64, i64, Vec<u8>, Vec<u8>) {
        spool
            .connection
            .query_row(
                "SELECT draft_id, revision, payload_version, nonce, ciphertext
                 FROM ordinary_draft_slot WHERE slot = 1",
                [],
                |row| {
                    Ok((
                        row.get(0)?,
                        row.get(1)?,
                        row.get(2)?,
                        row.get(3)?,
                        row.get(4)?,
                    ))
                },
            )
            .expect("stored draft row")
    }

    fn selection_source() -> SourceObservationCapture {
        SourceObservationCapture::desktop_accessibility_selection(
            SourceCaptureAction::Save,
            1_786_000_000_123,
            Some("Synthetic reader".to_owned()),
            Some("Synthetic document".to_owned()),
        )
    }

    #[test]
    fn recovery_restore_preserves_identity_without_overwrite_or_resurrection() {
        let (_directory, path, mut spool) = fixture();
        let incoming = OrdinaryDraft {
            draft_id: Uuid::now_v7().to_string(),
            revision: 17,
            text: "synthetic recovered composing text".to_owned(),
            title: None,
            destination: None,
            content_format: None,
            paste_hint: Some(hint("synthetic recovered composing text", "recovered")),
            selection_source: None,
            screenshot: None,
        };
        assert_eq!(
            spool
                .restore_ordinary_draft_from_recovery(&incoming)
                .expect("empty slot restore"),
            OrdinaryDraftRestoreOutcome::Restored
        );
        assert_eq!(
            spool.load_ordinary_draft().expect("same identity/revision"),
            incoming
        );
        assert_eq!(
            spool
                .restore_ordinary_draft_from_recovery(&incoming)
                .expect("idempotent restore"),
            OrdinaryDraftRestoreOutcome::Unchanged
        );
        let mut different = incoming.clone();
        different.draft_id = Uuid::now_v7().to_string();
        assert_eq!(
            spool
                .restore_ordinary_draft_from_recovery(&different)
                .expect("occupied slot"),
            OrdinaryDraftRestoreOutcome::Conflict
        );
        assert_eq!(
            spool
                .load_ordinary_draft()
                .expect("unchanged composing text"),
            incoming
        );
        let mut invalid = incoming.clone();
        invalid.paste_hint = Some(hint("different text", "different"));
        assert!(
            spool
                .restore_ordinary_draft_from_recovery(&invalid)
                .is_err()
        );
        spool
            .commit_ordinary_draft(&incoming.draft_id, incoming.revision)
            .expect("commit recovered draft");
        spool
            .delete_capture(&incoming.draft_id)
            .expect("tombstone committed draft");
        assert_eq!(
            spool
                .restore_ordinary_draft_from_recovery(&incoming)
                .expect("never resurrect"),
            OrdinaryDraftRestoreOutcome::AlreadyCommitted
        );
        assert!(
            spool
                .load_ordinary_draft()
                .expect("subsequent empty slot")
                .text
                .is_empty()
        );
        for suffix in ["", "-wal"] {
            if let Ok(bytes) = fs::read(PathBuf::from(format!("{}{suffix}", path.display()))) {
                assert!(
                    !bytes
                        .windows(incoming.text.len())
                        .any(|window| window == incoming.text.as_bytes())
                );
            }
        }
        let json = serde_json::json!({"draftId":incoming.draft_id,"revision":17,"text":"x","pasteHint":null,"unexpected":true});
        assert!(serde_json::from_value::<OrdinaryDraft>(json).is_err());
    }

    #[test]
    fn recovery_restore_treats_a_title_as_occupied_but_destination_alone_as_empty() {
        let (_directory, _path, mut spool) = fixture();
        let local = spool.load_ordinary_draft().expect("initialize");
        let local = spool
            .update_ordinary_draft(
                &local.draft_id,
                local.revision,
                "",
                None,
                Some("Local title".into()),
                None,
                None,
            )
            .expect("title-only draft");
        let incoming = OrdinaryDraft {
            draft_id: Uuid::now_v7().to_string(),
            revision: 3,
            text: "recovered body".into(),
            title: Some("Recovered title".into()),
            destination: Some(CaptureDestinationKind::Task),
            content_format: None,
            paste_hint: None,
            selection_source: None,
            screenshot: None,
        };
        assert_eq!(
            spool
                .restore_ordinary_draft_from_recovery(&incoming)
                .expect("title-only slot is occupied"),
            OrdinaryDraftRestoreOutcome::Conflict
        );
        assert_eq!(spool.load_ordinary_draft().expect("retained"), local);

        let (_directory, _path, mut spool) = fixture();
        let local = spool.load_ordinary_draft().expect("initialize");
        spool
            .update_ordinary_draft(
                &local.draft_id,
                local.revision,
                "",
                None,
                None,
                Some(CaptureDestinationKind::Task),
                None,
            )
            .expect("destination-only draft");
        let incoming = OrdinaryDraft {
            draft_id: Uuid::now_v7().to_string(),
            revision: 4,
            text: "recovered body".into(),
            title: None,
            destination: None,
            content_format: None,
            paste_hint: None,
            selection_source: None,
            screenshot: None,
        };
        assert_eq!(
            spool
                .restore_ordinary_draft_from_recovery(&incoming)
                .expect("destination alone is still empty"),
            OrdinaryDraftRestoreOutcome::Restored
        );
        assert_eq!(spool.load_ordinary_draft().expect("replaced"), incoming);
    }

    #[test]
    fn ordinary_draft_survives_reopen_with_exact_text_and_hint() {
        let (_directory, path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("initialize");
        assert_eq!(initial.revision, 0);
        assert!(initial.text.is_empty());
        assert_eq!(
            Uuid::parse_str(&initial.draft_id)
                .expect("UUID")
                .get_version_num(),
            7
        );
        let text = "  Żółw 🐼\n\t pasted\r\n";
        let updated = spool
            .update_ordinary_draft(
                &initial.draft_id,
                0,
                text,
                Some(hint(text, "pasted")),
                None,
                None,
                None,
            )
            .expect("persist draft");
        drop(spool);
        let mut reopened = Spool::open(&path, provider()).expect("reopen");
        assert_eq!(reopened.load_ordinary_draft().expect("read"), updated);
        assert_eq!(capture_count(&reopened), 0);
    }

    fn quoted_source(text: &str) -> SourceObservationCapture {
        let mut source = selection_source();
        source.source.quote = Some(SourceObservationQuote {
            exact: text.to_owned(),
        });
        source
    }

    #[test]
    fn quoted_selection_survives_edits_reopen_and_commits_original_source_only_on_save() {
        let (_directory, path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().unwrap();
        let text = "exact synthetic selected excerpt";
        let source = quoted_source(text);
        let staged = spool
            .stage_selection_in_ordinary_draft(
                &initial.draft_id,
                initial.revision,
                text,
                Some(source.clone()),
            )
            .unwrap();
        assert_eq!(
            staged.text,
            "“exact synthetic selected excerpt”\n\n--- Synthetic reader\n\n"
        );
        assert_eq!(staged.selection_source, Some(source.clone()));
        assert_eq!(capture_count(&spool), 0);
        let edited_text = format!("{}My additional thought.", staged.text);
        let edited = spool
            .update_ordinary_draft(
                &staged.draft_id,
                staged.revision,
                &edited_text,
                None,
                None,
                None,
                None,
            )
            .unwrap();
        assert_eq!(edited.selection_source, Some(source.clone()));
        drop(spool);
        let mut reopened = Spool::open(&path, provider()).unwrap();
        assert_eq!(reopened.load_ordinary_draft().unwrap(), edited);
        let committed = reopened
            .commit_ordinary_draft(&edited.draft_id, edited.revision)
            .unwrap();
        assert!(committed.draft.text.is_empty());
        assert_eq!(committed.draft.selection_source, None);
        let capture = reopened.get_capture(&edited.draft_id).unwrap();
        assert_eq!(capture.text, edited_text);
        assert_eq!(capture.source_observation, Some(source));
    }

    #[test]
    fn appended_quotations_keep_the_original_source_and_each_visible_citation() {
        let (_directory, _path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().unwrap();
        let source = quoted_source("first selected excerpt");
        let selected = spool
            .stage_selection_in_ordinary_draft(
                &initial.draft_id,
                0,
                "first selected excerpt",
                Some(source.clone()),
            )
            .unwrap();
        let mut second = quoted_source("second selected excerpt");
        second.source.application = Some("Other reader".into());
        let combined = spool
            .stage_selection_in_ordinary_draft(
                &selected.draft_id,
                selected.revision,
                "second selected excerpt",
                Some(second.clone()),
            )
            .unwrap();
        assert_eq!(
            combined.text,
            "“first selected excerpt”\n\n--- Synthetic reader\n\n“second selected excerpt”\n\n--- Other reader\n\n"
        );
        assert_eq!(combined.selection_source, Some(source));
        let repeat = spool
            .stage_selection_in_ordinary_draft(
                &combined.draft_id,
                combined.revision,
                "second selected excerpt",
                Some(second),
            )
            .unwrap();
        assert_eq!(repeat, combined);
    }

    #[test]
    fn legacy_selection_gets_an_original_quote_before_edit_but_emptying_clears_it() {
        let (_directory, _path, mut spool) = fixture();
        let mut initial = spool.load_ordinary_draft().unwrap();
        initial.text = "Legacy unformatted quotation".into();
        initial.selection_source = Some(selection_source());
        let old = spool.load_ordinary_draft().unwrap();
        replace_draft(&spool.connection, &spool.key, &old, &initial).unwrap();
        let edited = spool
            .update_ordinary_draft(
                &initial.draft_id,
                initial.revision,
                "Rewritten body plus comments",
                None,
                None,
                None,
                None,
            )
            .unwrap();
        assert_eq!(
            edited.selection_source,
            Some(quoted_source("Legacy unformatted quotation"))
        );
        let blanked = spool
            .update_ordinary_draft(
                &edited.draft_id,
                edited.revision,
                " \n\t ",
                None,
                None,
                None,
                None,
            )
            .unwrap();
        assert_eq!(blanked.text, " \n\t ");
        assert_eq!(blanked.selection_source, None);
        let empty = spool
            .update_ordinary_draft(
                &blanked.draft_id,
                blanked.revision,
                "",
                None,
                None,
                None,
                None,
            )
            .unwrap();
        assert_eq!(empty.selection_source, None);
    }

    #[test]
    fn legacy_whitespace_draft_reopens_and_allows_a_new_capture() {
        let (_directory, path, mut spool) = fixture();
        let current = spool.load_ordinary_draft().expect("initialize");
        let mut legacy = current.clone();
        legacy.text = " \n\t ".to_owned();
        legacy.selection_source = Some(quoted_source("Original selected passage"));
        replace_draft(&spool.connection, &spool.key, &current, &legacy)
            .expect("seed legacy whitespace row");
        let before = draft_storage(&spool);
        drop(spool);
        let mut reopened = Spool::open(&path, provider()).expect("reopen");
        let read = reopened
            .load_ordinary_draft()
            .expect("legacy whitespace row stays readable");
        assert_eq!(read.text, " \n\t ");
        assert_eq!(read.selection_source, None);
        assert_eq!(draft_storage(&reopened), before);
        let edited = reopened
            .update_ordinary_draft(
                &read.draft_id,
                read.revision,
                "Ordinary thought",
                None,
                None,
                None,
                None,
            )
            .expect("edit legacy row");
        assert_eq!(edited.text, "Ordinary thought");
        assert_eq!(edited.selection_source, None);
        assert_eq!(capture_count(&reopened), 0);
        let saved = reopened
            .commit_ordinary_draft(&edited.draft_id, edited.revision)
            .expect("save recovered draft locally");
        assert_eq!(saved.receipt.capture_id, legacy.draft_id);
        assert_eq!(capture_count(&reopened), 1);
        assert!(saved.draft.text.is_empty());
    }

    #[test]
    fn selection_stage_cas_and_combined_overflow_leave_storage_unchanged() {
        let (_directory, _path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("initialize");
        let full_text = "x".repeat(MAX_CAPTURE_BYTES);
        let full = spool
            .update_ordinary_draft(
                &initial.draft_id,
                initial.revision,
                &full_text,
                None,
                None,
                None,
                None,
            )
            .expect("fill draft to limit");
        let before = draft_storage(&spool);
        assert_eq!(capture_count(&spool), 0);

        assert!(matches!(
            spool.stage_selection_in_ordinary_draft(
                &full.draft_id,
                initial.revision,
                "stale selection",
                None
            ),
            Err(CaptureError::DraftConflict)
        ));
        assert_eq!(draft_storage(&spool), before);
        assert_eq!(capture_count(&spool), 0);

        assert!(matches!(
            spool.stage_selection_in_ordinary_draft(
                &full.draft_id,
                full.revision,
                "overflow selection",
                None
            ),
            Err(CaptureError::CaptureTooLarge)
        ));
        assert_eq!(draft_storage(&spool), before);
        assert_eq!(capture_count(&spool), 0);
    }

    #[test]
    fn selection_stage_validates_text_and_source_and_repeats_idempotently() {
        let (_directory, _path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("initialize");
        assert!(
            spool
                .stage_selection_in_ordinary_draft(&initial.draft_id, 0, "", None)
                .is_err()
        );
        assert!(
            spool
                .stage_selection_in_ordinary_draft(
                    &initial.draft_id,
                    0,
                    &"x".repeat(MAX_CAPTURE_BYTES + 1),
                    None
                )
                .is_err()
        );

        let mut wrong_action = selection_source();
        wrong_action.action = SourceCaptureAction::AppendToDraft;
        assert!(matches!(
            spool.stage_selection_in_ordinary_draft(
                &initial.draft_id,
                0,
                "valid selection",
                Some(wrong_action)
            ),
            Err(CaptureError::InvalidSourceObservation)
        ));
        let wrong_method = SourceObservationCapture::desktop_clipboard(
            SourceCaptureAction::Save,
            1_786_000_000_123,
        );
        assert!(matches!(
            spool.stage_selection_in_ordinary_draft(
                &initial.draft_id,
                0,
                "valid selection",
                Some(wrong_method)
            ),
            Err(CaptureError::InvalidSourceObservation)
        ));
        let mut invalid_source = selection_source();
        invalid_source.source.observed_at_ms = -1;
        assert!(matches!(
            spool.stage_selection_in_ordinary_draft(
                &initial.draft_id,
                0,
                "valid selection",
                Some(invalid_source)
            ),
            Err(CaptureError::InvalidSourceObservation)
        ));
        let mismatched = quoted_source("Different original passage");
        assert!(matches!(
            spool.stage_selection_in_ordinary_draft(
                &initial.draft_id,
                0,
                "Actual selected passage",
                Some(mismatched)
            ),
            Err(CaptureError::InvalidSourceObservation)
        ));
        assert_eq!(spool.load_ordinary_draft().expect("unchanged"), initial);
        assert_eq!(capture_count(&spool), 0);

        let source = selection_source();
        let staged = spool
            .stage_selection_in_ordinary_draft(
                &initial.draft_id,
                initial.revision,
                "repeatable selection",
                Some(source.clone()),
            )
            .expect("first stage");
        let persisted = draft_storage(&spool);
        let mut later_observation = source.clone();
        later_observation.source.observed_at_ms += 10_000;
        let repeated = spool
            .stage_selection_in_ordinary_draft(
                &staged.draft_id,
                staged.revision,
                "repeatable selection",
                Some(later_observation),
            )
            .expect("same-context retry with a later observation time");
        assert_eq!(repeated, staged);
        assert_eq!(draft_storage(&spool), persisted);
        assert_eq!(capture_count(&spool), 0);

        let mut different_context = source;
        different_context.source.observed_at_ms += 20_000;
        different_context.source.application = Some("Different synthetic reader".to_owned());
        let appended_with_new_context = spool
            .stage_selection_in_ordinary_draft(
                &repeated.draft_id,
                repeated.revision,
                "repeatable selection",
                Some(different_context),
            )
            .expect("different source context appends");
        assert_eq!(appended_with_new_context.revision, repeated.revision + 1);
        assert_eq!(
            appended_with_new_context.text,
            "“repeatable selection”\n\n--- Synthetic reader\n\n“repeatable selection”\n\n--- Different synthetic reader\n\n"
        );
        assert_eq!(
            appended_with_new_context.selection_source,
            staged.selection_source
        );

        let (_other_directory, _other_path, mut no_source_spool) = fixture();
        let no_source_initial = no_source_spool
            .load_ordinary_draft()
            .expect("initialize no-source slot");
        let no_source_first = no_source_spool
            .stage_selection_in_ordinary_draft(
                &no_source_initial.draft_id,
                no_source_initial.revision,
                "selection without source metadata",
                None,
            )
            .expect("first no-source import");
        let no_source_repeat = no_source_spool
            .stage_selection_in_ordinary_draft(
                &no_source_first.draft_id,
                no_source_first.revision,
                "selection without source metadata",
                None,
            )
            .expect("no-source repeat keeps the review draft");
        assert_eq!(no_source_repeat, no_source_first);
        let combined = no_source_spool
            .update_ordinary_draft(
                &no_source_repeat.draft_id,
                no_source_repeat.revision,
                "Existing thought\n\nselection without source metadata",
                None,
                None,
                None,
                None,
            )
            .unwrap();
        let repeated = no_source_spool
            .stage_selection_in_ordinary_draft(
                &combined.draft_id,
                combined.revision,
                "selection without source metadata",
                None,
            )
            .unwrap();
        assert_eq!(repeated, combined);
    }

    #[test]
    fn recovery_source_roundtrip_and_legacy_payloads_without_source_remain_compatible() {
        let (_directory, _path, mut spool) = fixture();
        let source = selection_source();
        let incoming = OrdinaryDraft {
            draft_id: Uuid::now_v7().to_string(),
            revision: 9,
            text: "selection in a recovery draft".to_owned(),
            title: None,
            destination: None,
            content_format: None,
            paste_hint: None,
            selection_source: Some(source.clone()),
            screenshot: None,
        };
        let recovery_json = serde_json::to_vec(&incoming).expect("serialize recovery draft");
        let decoded: OrdinaryDraft =
            serde_json::from_slice(&recovery_json).expect("deserialize recovery draft");
        assert_eq!(decoded, incoming);
        assert_eq!(
            spool
                .restore_ordinary_draft_from_recovery(&decoded)
                .expect("restore valid recovery"),
            OrdinaryDraftRestoreOutcome::Restored
        );
        assert_eq!(
            spool.load_ordinary_draft().expect("read restored"),
            incoming
        );
        let mut invalid_recovery = incoming.clone();
        invalid_recovery
            .selection_source
            .as_mut()
            .expect("source")
            .action = SourceCaptureAction::AppendToDraft;
        assert!(matches!(
            spool.restore_ordinary_draft_from_recovery(&invalid_recovery),
            Err(CaptureError::InvalidRecoveryArchive)
        ));
        assert_eq!(
            spool
                .load_ordinary_draft()
                .expect("invalid restore left intact"),
            incoming
        );

        let legacy_json = serde_json::json!({
            "draftId": Uuid::now_v7().to_string(),
            "revision": 0,
            "text": "legacy recovery draft",
            "pasteHint": null
        });
        let legacy: OrdinaryDraft =
            serde_json::from_value(legacy_json).expect("legacy recovery DTO");
        assert_eq!(legacy.selection_source, None);
        assert!(
            !serde_json::to_value(&legacy)
                .expect("serialize legacy DTO")
                .as_object()
                .expect("object")
                .contains_key("selectionSource")
        );

        let serialized_legacy_payload = serde_json::to_vec(
            &serde_json::json!({"text": "legacy encrypted draft", "pasteHint": null}),
        )
        .expect("legacy payload JSON");
        let encrypted = encrypt_bytes(
            &spool.key,
            &draft_aad(&incoming.draft_id, incoming.revision),
            &serialized_legacy_payload,
        )
        .expect("encrypt legacy draft shape");
        spool
            .connection
            .execute(
                "UPDATE ordinary_draft_slot
                 SET payload_version = ?1, nonce = ?2, ciphertext = ?3
                 WHERE slot = 1",
                params![encrypted.version, encrypted.nonce, encrypted.ciphertext],
            )
            .expect("store legacy encrypted payload");
        let legacy_read = spool.load_ordinary_draft().expect("read legacy payload");
        assert_eq!(legacy_read.text, "legacy encrypted draft");
        assert_eq!(legacy_read.selection_source, None);

        let invalid_source = SourceObservationCapture::desktop_clipboard(
            SourceCaptureAction::Save,
            1_786_000_000_123,
        );
        let invalid_serialized = serde_json::to_vec(&serde_json::json!({
            "text": "metadata for another method",
            "pasteHint": null,
            "selectionSource": invalid_source
        }))
        .expect("invalid source payload JSON");
        let invalid_encrypted = encrypt_bytes(
            &spool.key,
            &draft_aad(&incoming.draft_id, incoming.revision),
            &invalid_serialized,
        )
        .expect("encrypt inconsistent payload");
        spool
            .connection
            .execute(
                "UPDATE ordinary_draft_slot
                 SET payload_version = ?1, nonce = ?2, ciphertext = ?3
                 WHERE slot = 1",
                params![
                    invalid_encrypted.version,
                    invalid_encrypted.nonce,
                    invalid_encrypted.ciphertext
                ],
            )
            .expect("store inconsistent source payload");
        assert_eq!(
            spool.load_ordinary_draft(),
            Err(CaptureError::UnreadableCapture)
        );
    }

    #[test]
    fn ordinary_draft_upgrades_an_authenticated_v8_spool_without_changing_captures() {
        let (_directory, path, mut spool) = fixture();
        let receipt = spool
            .save_text_capture("Existing v8 capture")
            .expect("save");
        let before = read_capture_by_id(&spool.connection, &receipt.capture_id, &spool.device_id)
            .expect("read")
            .expect("capture");
        spool
            .connection
            .execute_batch(
                "DROP TABLE ordinary_draft_slot;
             UPDATE spool_metadata SET value = '8' WHERE key = 'schema_version';",
            )
            .expect("v8 schema shape");
        drop(spool);
        let mut reopened = Spool::open(&path, provider()).expect("upgrade v8");
        let after = read_capture_by_id(
            &reopened.connection,
            &receipt.capture_id,
            &reopened.device_id,
        )
        .expect("read")
        .expect("capture");
        assert_eq!(before.nonce, after.nonce);
        assert_eq!(before.ciphertext, after.ciphertext);
        assert_eq!(
            reopened
                .get_capture(&receipt.capture_id)
                .expect("decrypt")
                .text,
            "Existing v8 capture"
        );
        assert!(
            reopened
                .load_ordinary_draft()
                .expect("new encrypted slot")
                .text
                .is_empty()
        );
    }

    #[test]
    fn ordinary_draft_empty_unicode_nul_limits_and_cas() {
        let (_directory, _path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("initialize");
        let empty = spool
            .update_ordinary_draft(&initial.draft_id, 0, "", None, None, None, None)
            .expect("empty");
        assert_eq!(empty.revision, 1);
        assert!(matches!(
            spool.commit_ordinary_draft(&initial.draft_id, 1),
            Err(CaptureError::EmptyCapture)
        ));
        let text = "🦝".repeat(MAX_CAPTURE_BYTES / 4);
        let full = spool
            .update_ordinary_draft(&initial.draft_id, 1, &text, None, None, None, None)
            .expect("64 KiB Unicode");
        assert_eq!(full.text, text);
        assert!(matches!(
            spool.update_ordinary_draft(
                &initial.draft_id,
                2,
                &(text + "a"),
                None,
                None,
                None,
                None
            ),
            Err(CaptureError::CaptureTooLarge)
        ));
        assert!(matches!(
            spool.update_ordinary_draft(&initial.draft_id, 1, "stale", None, None, None, None),
            Err(CaptureError::DraftConflict)
        ));
        assert!(matches!(
            spool.update_ordinary_draft(
                &Uuid::now_v7().to_string(),
                2,
                "wrong ID",
                None,
                None,
                None,
                None
            ),
            Err(CaptureError::DraftConflict)
        ));
        let nul = spool
            .update_ordinary_draft(&initial.draft_id, 2, "saved\0draft", None, None, None, None)
            .expect("draft NUL");
        assert_eq!(spool.load_ordinary_draft().expect("read NUL"), nul);
        spool
            .commit_ordinary_draft(&initial.draft_id, 3)
            .expect("existing capture semantics permit NUL");
        assert_eq!(
            spool
                .get_capture(&initial.draft_id)
                .expect("NUL capture")
                .text,
            nul.text
        );
    }

    #[test]
    fn ordinary_draft_hint_projection_accepts_full_text_and_drops_invalid_optional_evidence() {
        let (_directory, _path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("initialize");
        let text = "a".repeat(MAX_CAPTURE_BYTES);
        let full_hint = hint(&text, "a");
        let full = spool
            .update_ordinary_draft(
                &initial.draft_id,
                0,
                &text,
                Some(full_hint.clone()),
                None,
                None,
                None,
            )
            .expect("full text with duplicate hint text");
        assert_eq!(full.paste_hint, Some(full_hint));
        let invalid = spool
            .update_ordinary_draft(
                &initial.draft_id,
                1,
                "new text",
                Some(hint("stale", "stale")),
                None,
                None,
                None,
            )
            .expect("invalid hint falls back");
        assert_eq!(invalid.text, "new text");
        assert_eq!(invalid.paste_hint, None);
        let oversized = spool
            .update_ordinary_draft(
                &initial.draft_id,
                2,
                &text,
                Some(hint(&text, &text)),
                None,
                None,
                None,
            )
            .expect("oversized optional hint falls back");
        assert_eq!(oversized.text, text);
        assert_eq!(oversized.paste_hint, None);
    }

    #[test]
    fn ordinary_draft_plaintext_never_enters_database_or_wal() {
        let (_directory, path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("initialize");
        let text = "synthetic-secret-ordinary-draft-71944 with synthetic-paste-fragment-83629";
        spool
            .update_ordinary_draft(
                &initial.draft_id,
                0,
                text,
                Some(hint(text, "synthetic-paste-fragment-83629")),
                None,
                None,
                None,
            )
            .expect("persist");
        for suffix in ["", "-wal"] {
            let bytes = fs::read(PathBuf::from(format!("{}{suffix}", path.display())))
                .expect("SQLite bytes");
            for needle in [text, "synthetic-paste-fragment-83629"] {
                assert!(
                    !bytes
                        .windows(needle.len())
                        .any(|window| window == needle.as_bytes())
                );
            }
        }
        spool
            .commit_ordinary_draft(&initial.draft_id, 1)
            .expect("commit");
        drop(spool);
        let bytes = fs::read(path).expect("checkpointed bytes");
        assert!(
            !bytes
                .windows(text.len())
                .any(|window| window == text.as_bytes())
        );
    }

    #[test]
    fn ordinary_draft_wrong_key_and_tamper_fail_closed_without_reset() {
        let (_directory, path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("initialize");
        spool
            .update_ordinary_draft(
                &initial.draft_id,
                0,
                "protected draft",
                None,
                None,
                None,
                None,
            )
            .expect("persist");
        drop(spool);
        let before = fs::read(&path).expect("before");
        assert!(matches!(
            Spool::open(&path, TestKeyProvider::new([74; 32])),
            Err(CaptureError::ExistingSpoolKeyMismatch)
        ));
        assert_eq!(fs::read(&path).expect("after"), before);
        let mut spool = Spool::open(&path, provider()).expect("correct key");
        spool
            .connection
            .execute(
                "UPDATE ordinary_draft_slot SET ciphertext = zeroblob(length(ciphertext))",
                [],
            )
            .expect("tamper");
        for result in [
            spool.load_ordinary_draft().map(|_| ()),
            spool
                .update_ordinary_draft(&initial.draft_id, 1, "replacement", None, None, None, None)
                .map(|_| ()),
            spool
                .commit_ordinary_draft(&initial.draft_id, 1)
                .map(|_| ()),
        ] {
            assert_eq!(result, Err(CaptureError::UnreadableCapture));
        }
        assert_eq!(capture_count(&spool), 0);
        let revision: i64 = spool
            .connection
            .query_row("SELECT revision FROM ordinary_draft_slot", [], |row| {
                row.get(0)
            })
            .expect("revision");
        assert_eq!(revision, 1);
    }

    #[test]
    fn ordinary_draft_aad_binds_identity_and_revision() {
        let (_directory, _path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("initialize");
        spool
            .connection
            .execute("UPDATE ordinary_draft_slot SET revision = revision + 1", [])
            .expect("tamper revision");
        assert_eq!(
            spool.load_ordinary_draft(),
            Err(CaptureError::UnreadableCapture)
        );
        spool
            .connection
            .execute(
                "UPDATE ordinary_draft_slot SET revision = 0, draft_id = ?1",
                [Uuid::now_v7().to_string()],
            )
            .expect("tamper identity");
        assert_eq!(
            spool.load_ordinary_draft(),
            Err(CaptureError::UnreadableCapture)
        );
        let persisted_id: String = spool
            .connection
            .query_row("SELECT draft_id FROM ordinary_draft_slot", [], |row| {
                row.get(0)
            })
            .expect("ID");
        assert_ne!(persisted_id, initial.draft_id);
    }

    #[test]
    fn ordinary_draft_commit_replay_after_restart_preserves_subsequent_draft() {
        let (_directory, path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("initialize");
        let text = "immutable submitted text";
        spool
            .update_ordinary_draft(
                &initial.draft_id,
                0,
                text,
                Some(hint(text, "submitted")),
                None,
                None,
                None,
            )
            .expect("persist");
        let committed = spool
            .commit_ordinary_draft(&initial.draft_id, 1)
            .expect("commit");
        assert_eq!(committed.receipt.capture_id, initial.draft_id);
        assert_eq!(
            committed.receipt.idempotency_key,
            format!("compass:{}", initial.draft_id)
        );
        assert_ne!(committed.draft.draft_id, initial.draft_id);
        assert_eq!(committed.draft.revision, 0);
        assert!(committed.draft.text.is_empty());
        let subsequent = spool
            .update_ordinary_draft(
                &committed.draft.draft_id,
                0,
                "subsequent unsent composition",
                None,
                None,
                None,
                None,
            )
            .expect("next autosave");
        drop(spool); // Simulate loss of the commit response and a restarted client.
        let mut spool = Spool::open(&path, provider()).expect("reopen");
        let replay = spool
            .commit_ordinary_draft(&initial.draft_id, 1)
            .expect("retry old commit");
        assert_eq!(replay.receipt.capture_id, committed.receipt.capture_id);
        assert_eq!(
            replay.receipt.created_at_ms,
            committed.receipt.created_at_ms
        );
        assert_eq!(replay.draft, subsequent);
        assert_eq!(
            spool.load_ordinary_draft().expect("read subsequent"),
            subsequent
        );
        assert_eq!(capture_count(&spool), 1);
        let capture = spool
            .get_capture(&initial.draft_id)
            .expect("immutable capture");
        assert_eq!(capture.text, text);
        assert!(capture.source_observation.is_some());
    }

    #[test]
    fn ordinary_draft_insert_or_rotation_fault_rolls_back_both_writes() {
        for trigger in [
            "CREATE TRIGGER reject_commit BEFORE INSERT ON captures BEGIN SELECT RAISE(ABORT, 'fixture'); END;",
            "CREATE TRIGGER reject_commit BEFORE UPDATE ON ordinary_draft_slot BEGIN SELECT RAISE(ABORT, 'fixture'); END;",
        ] {
            let (_directory, _path, mut spool) = fixture();
            let initial = spool.load_ordinary_draft().expect("initialize");
            let persisted = spool
                .update_ordinary_draft(
                    &initial.draft_id,
                    0,
                    "retained after storage fault",
                    None,
                    None,
                    None,
                    None,
                )
                .expect("persist");
            spool
                .connection
                .execute_batch(trigger)
                .expect("fault trigger");
            assert!(matches!(
                spool.commit_ordinary_draft(&initial.draft_id, 1),
                Err(CaptureError::StorageUnavailable)
            ));
            assert_eq!(spool.load_ordinary_draft().expect("retained"), persisted);
            assert_eq!(capture_count(&spool), 0);
            let formats: i64 = spool
                .connection
                .query_row("SELECT COUNT(*) FROM capture_payload_formats", [], |row| {
                    row.get(0)
                })
                .expect("formats");
            assert_eq!(formats, 0);
        }
    }

    #[test]
    fn ordinary_draft_stale_commit_cannot_clear_newer_autosave() {
        let (_directory, path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("initialize");
        spool
            .update_ordinary_draft(&initial.draft_id, 0, "revision one", None, None, None, None)
            .expect("first save");
        let mut other = Spool::open(&path, provider()).expect("second isolated connection");
        let newer = other
            .update_ordinary_draft(&initial.draft_id, 1, "revision two", None, None, None, None)
            .expect("newer autosave");
        assert!(matches!(
            spool.commit_ordinary_draft(&initial.draft_id, 1),
            Err(CaptureError::DraftConflict)
        ));
        assert_eq!(spool.load_ordinary_draft().expect("newer retained"), newer);
        assert_eq!(capture_count(&spool), 0);
    }

    #[test]
    fn ordinary_draft_deleted_or_other_device_capture_cannot_be_recreated_by_retry() {
        for deleted in [true, false] {
            let (_directory, _path, mut spool) = fixture();
            let initial = spool.load_ordinary_draft().expect("initialize");
            spool
                .update_ordinary_draft(
                    &initial.draft_id,
                    0,
                    "submitted once",
                    None,
                    None,
                    None,
                    None,
                )
                .expect("persist");
            let committed = spool
                .commit_ordinary_draft(&initial.draft_id, 1)
                .expect("commit");
            if deleted {
                spool
                    .delete_capture(&initial.draft_id)
                    .expect("delete capture");
            } else {
                spool
                    .connection
                    .execute(
                        "UPDATE captures SET device_id = ?1",
                        [Uuid::now_v7().to_string()],
                    )
                    .expect("different device");
            }
            assert!(matches!(
                spool.commit_ordinary_draft(&initial.draft_id, 1),
                Err(CaptureError::DraftConflict)
            ));
            assert_eq!(
                spool.load_ordinary_draft().expect("slot preserved"),
                committed.draft
            );
            assert_eq!(capture_count(&spool), 1);
        }
    }

    #[test]
    fn ordinary_draft_calls_do_not_create_missing_schema() {
        let (_directory, _path, mut spool) = fixture();
        spool
            .connection
            .execute_batch("DROP TABLE ordinary_draft_slot")
            .expect("remove table");
        assert_eq!(
            spool.load_ordinary_draft(),
            Err(CaptureError::StorageUnavailable)
        );
        let exists: bool = spool
            .connection
            .query_row(
                "SELECT EXISTS(SELECT 1 FROM sqlite_master WHERE name = 'ordinary_draft_slot')",
                [],
                |row| row.get(0),
            )
            .expect("table state");
        assert!(!exists);
    }

    #[test]
    fn draft_title_and_destination_survive_restart_selection_and_commit() {
        let (_directory, path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("initialize");
        assert_eq!(initial.title, None);
        assert_eq!(initial.destination, None);
        let updated = spool
            .update_ordinary_draft(
                &initial.draft_id,
                0,
                "Synthetic body",
                None,
                Some("Reading notes".into()),
                Some(CaptureDestinationKind::Task),
                None,
            )
            .expect("store metadata");
        assert_eq!(updated.title.as_deref(), Some("Reading notes"));
        assert_eq!(updated.destination, Some(CaptureDestinationKind::Task));
        drop(spool);
        let mut reopened = Spool::open(&path, provider()).expect("reopen");
        assert_eq!(reopened.load_ordinary_draft().expect("read"), updated);
        let staged = reopened
            .stage_selection_in_ordinary_draft(
                &updated.draft_id,
                updated.revision,
                "Selected passage",
                Some(selection_source()),
            )
            .expect("selection keeps draft metadata");
        assert_eq!(staged.title.as_deref(), Some("Reading notes"));
        assert_eq!(staged.destination, Some(CaptureDestinationKind::Task));
        let committed = reopened
            .commit_ordinary_draft(&staged.draft_id, staged.revision)
            .expect("commit keeps metadata");
        assert_eq!(committed.draft.title, None);
        assert_eq!(committed.draft.destination, None);
        let capture = reopened.get_capture(&staged.draft_id).expect("capture");
        assert_eq!(capture.title.as_deref(), Some("Reading notes"));
        assert_eq!(capture.destination, Some(CaptureDestinationKind::Task));
    }

    #[test]
    fn draft_refuses_an_overlong_or_invalid_title_without_cutting_or_writing() {
        let (_directory, _path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("initialize");
        let before = draft_storage(&spool);
        for invalid in [
            "".to_owned(),
            "line\nbreak".to_owned(),
            "control\u{0007}char".to_owned(),
            "x".repeat(crate::capture::MAX_CAPTURE_TITLE_CHARS + 1),
        ] {
            assert_eq!(
                spool.update_ordinary_draft(
                    &initial.draft_id,
                    0,
                    "Body",
                    None,
                    Some(invalid),
                    None,
                    None
                ),
                Err(CaptureError::InvalidCaptureTitle)
            );
            assert_eq!(draft_storage(&spool), before);
        }
        let longest = "é".repeat(crate::capture::MAX_CAPTURE_TITLE_CHARS);
        let accepted = spool
            .update_ordinary_draft(
                &initial.draft_id,
                0,
                "Body",
                None,
                Some(longest.clone()),
                None,
                None,
            )
            .expect("255 characters are accepted by character count");
        assert_eq!(accepted.title.as_deref(), Some(longest.as_str()));
        assert_eq!(capture_count(&spool), 0);
    }

    #[test]
    fn title_alone_does_not_make_an_unsaved_text_draft_savable() {
        let (_directory, _path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("initialize");
        let titled = spool
            .update_ordinary_draft(
                &initial.draft_id,
                0,
                "",
                None,
                Some("Only a title".into()),
                None,
                None,
            )
            .expect("title can be staged");
        assert!(matches!(
            spool.commit_ordinary_draft(&titled.draft_id, titled.revision),
            Err(CaptureError::EmptyCapture)
        ));
        assert_eq!(spool.load_ordinary_draft().expect("retained"), titled);
        assert_eq!(capture_count(&spool), 0);
    }

    #[test]
    fn draft_title_destination_and_client_name_never_enter_database_or_wal() {
        let (_directory, path, mut spool) = fixture();
        spool
            .set_client_name(Some("Synthetic-laptop-61".into()))
            .expect("client name");
        let initial = spool.load_ordinary_draft().expect("initialize");
        let title = "Synthetic-draft-title-61";
        let updated = spool
            .update_ordinary_draft(
                &initial.draft_id,
                0,
                "Synthetic-draft-body-61",
                None,
                Some(title.into()),
                Some(CaptureDestinationKind::Task),
                None,
            )
            .expect("store draft");
        for suffix in ["", "-wal"] {
            let bytes = fs::read(PathBuf::from(format!("{}{suffix}", path.display())))
                .expect("SQLite bytes");
            for needle in [title, "Synthetic-draft-body-61", "Synthetic-laptop-61"] {
                assert!(
                    !bytes
                        .windows(needle.len())
                        .any(|window| window == needle.as_bytes())
                );
            }
        }
        spool
            .commit_ordinary_draft(&updated.draft_id, updated.revision)
            .expect("commit");
        for suffix in ["", "-wal"] {
            let candidate = PathBuf::from(format!("{}{suffix}", path.display()));
            if let Ok(bytes) = fs::read(&candidate) {
                for needle in [title, "Synthetic-laptop-61"] {
                    assert!(
                        !bytes
                            .windows(needle.len())
                            .any(|window| window == needle.as_bytes()),
                        "plaintext {needle} persisted"
                    );
                }
            }
        }
    }

    #[test]
    fn draft_markdown_survives_restart_selection_and_commit_but_is_not_content() {
        let (_directory, path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("initialize");
        let markdown = spool
            .update_ordinary_draft(
                &initial.draft_id,
                0,
                "**Order** the chairs",
                None,
                None,
                None,
                Some(CaptureContentFormat::Markdown),
            )
            .expect("persist Markdown draft");
        assert_eq!(
            markdown.content_format,
            Some(CaptureContentFormat::Markdown)
        );
        drop(spool);
        let mut spool = Spool::open(&path, provider()).expect("reopen");
        assert_eq!(spool.load_ordinary_draft().expect("read"), markdown);

        let selected = spool
            .stage_selection_in_ordinary_draft(
                &markdown.draft_id,
                markdown.revision,
                "Selected passage",
                Some(selection_source()),
            )
            .expect("selection keeps the Markdown mark");
        assert_eq!(
            selected.content_format,
            Some(CaptureContentFormat::Markdown)
        );
        let committed = spool
            .commit_ordinary_draft(&selected.draft_id, selected.revision)
            .expect("commit Markdown draft");
        assert_eq!(committed.draft.content_format, None);
        let capture = spool
            .get_capture(&committed.receipt.capture_id)
            .expect("capture");
        assert_eq!(capture.content_format, Some(CaptureContentFormat::Markdown));
        assert!(capture.text.contains("Selected passage"));
        assert!(capture.source_observation.is_some());

        let marked_blank = spool
            .update_ordinary_draft(
                &committed.draft.draft_id,
                0,
                "",
                None,
                None,
                None,
                Some(CaptureContentFormat::Markdown),
            )
            .expect("mark alone is kept in the draft");
        assert_eq!(
            marked_blank.content_format,
            Some(CaptureContentFormat::Markdown)
        );
        drop(spool);
        let mut spool = Spool::open(&path, provider()).expect("reopen marked blank");
        assert_eq!(spool.load_ordinary_draft().expect("read"), marked_blank);
        assert!(matches!(
            spool.commit_ordinary_draft(&marked_blank.draft_id, marked_blank.revision),
            Err(CaptureError::EmptyCapture)
        ));
        assert_eq!(spool.load_ordinary_draft().expect("retained"), marked_blank);

        let incoming = OrdinaryDraft {
            draft_id: Uuid::now_v7().to_string(),
            revision: 2,
            text: "recovers over the mark alone".into(),
            title: None,
            destination: None,
            content_format: None,
            paste_hint: None,
            selection_source: None,
            screenshot: None,
        };
        assert_eq!(
            spool
                .restore_ordinary_draft_from_recovery(&incoming)
                .expect("mark alone leaves the slot empty"),
            OrdinaryDraftRestoreOutcome::Restored
        );
        assert_eq!(spool.load_ordinary_draft().expect("restored"), incoming);
    }
}
