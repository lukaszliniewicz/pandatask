use super::*;
use serde::{Deserialize, Serialize};
use zeroize::{Zeroize, Zeroizing};

#[derive(Clone, Debug, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct OrdinaryDraftScreenshot {
    pub capture_id: String,
    pub attachment: AttachmentDescriptor,
}

/// Applied only inside the capture/journal insert transaction. Both snapshots
/// are authenticated; the persisted revision is checked again under its lock.
pub(super) struct DraftAttachmentMutation {
    current: OrdinaryDraft,
    next: OrdinaryDraft,
    finalize: bool,
}

pub(super) fn validate_reference(image: &OrdinaryDraftScreenshot) -> Result<()> {
    validate_capture_id(&image.capture_id)?;
    validate_attachment_descriptor(&image.attachment)?;
    if image.attachment.role != crate::capture::AttachmentRole::Screenshot {
        return Err(CaptureError::UnreadableCapture);
    }
    Ok(())
}

pub(super) fn require_unbound(connection: &Connection, capture_id: &str) -> Result<()> {
    let bound: bool = connection
        .query_row(
            "SELECT EXISTS(SELECT 1 FROM ordinary_draft_screenshots WHERE capture_id = ?1)",
            [capture_id],
            |row| row.get(0),
        )
        .map_err(|_| CaptureError::StorageUnavailable)?;
    if bound {
        Err(CaptureError::CaptureNotFound)
    } else {
        Ok(())
    }
}

fn require_binding(connection: &Connection, draft: &OrdinaryDraft) -> Result<()> {
    if let Some(image) = &draft.screenshot {
        let bound: bool = connection.query_row(
            "SELECT EXISTS(SELECT 1 FROM ordinary_draft_screenshots WHERE draft_id = ?1 AND capture_id = ?2)",
            params![draft.draft_id, image.capture_id], |row| row.get(0),
        ).map_err(|_| CaptureError::StorageUnavailable)?;
        if !bound {
            return Err(CaptureError::UnreadableCapture);
        }
    }
    Ok(())
}

pub(super) fn bind_holder(connection: &Connection, draft_id: &str, capture_id: &str) -> Result<()> {
    connection
        .execute(
            "INSERT INTO ordinary_draft_screenshots (draft_id, capture_id) VALUES (?1, ?2)
         ON CONFLICT(draft_id) DO NOTHING",
            params![draft_id, capture_id],
        )
        .map_err(|_| CaptureError::StorageUnavailable)?;
    let bound: bool = connection.query_row(
        "SELECT EXISTS(SELECT 1 FROM ordinary_draft_screenshots WHERE draft_id = ?1 AND capture_id = ?2)",
        params![draft_id, capture_id], |row| row.get(0),
    ).map_err(|_| CaptureError::StorageUnavailable)?;
    if !bound {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    Ok(())
}

/// Recovery accepts a holder only while it has no external authority or edges.
/// Final Save additionally requires its journal to have reached ready state.
pub(super) fn verify_holder(
    connection: &Connection,
    key: &EncryptionKey,
    device_id: &str,
    image: &OrdinaryDraftScreenshot,
    ready: bool,
) -> Result<()> {
    validate_reference(image)?;
    let valid: bool = connection.query_row(
        "SELECT EXISTS(SELECT 1 FROM captures AS c JOIN capture_destinations AS d USING(capture_id)
         WHERE c.capture_id = ?1 AND c.device_id = ?2 AND c.deleted_at_ms IS NULL
           AND c.delivery_state = 'pending' AND d.profile_id IS NULL AND d.state = 'protected_local'
           AND d.request_digest IS NULL AND d.manifest_ciphertext IS NULL
           AND NOT EXISTS(SELECT 1 FROM capture_relations AS r WHERE r.child_capture_id = c.capture_id OR r.parent_capture_id = c.capture_id)
           AND NOT EXISTS(SELECT 1 FROM pending_annotation_intents AS i WHERE i.parent_capture_id = c.capture_id)
           AND (SELECT COUNT(*) FROM capture_attachments AS a WHERE a.capture_id = c.capture_id) = 1
           AND EXISTS(SELECT 1 FROM capture_attachments AS a WHERE a.capture_id = c.capture_id
             AND a.attachment_id = ?3 AND a.expected_size = ?4 AND a.sha256 = ?5
             AND (a.state = 'ready' OR (?6 = 0 AND a.state = 'staged'))))",
        params![image.capture_id, device_id, image.attachment.attachment_id,
            image.attachment.expected_size as i64, image.attachment.sha256, ready],
        |row| row.get(0),
    ).map_err(|_| CaptureError::StorageUnavailable)?;
    if !valid {
        return Err(CaptureError::UnreadableCapture);
    }
    let stored = read_capture_by_id(connection, &image.capture_id, device_id)?
        .ok_or(CaptureError::UnreadableCapture)?;
    let payload = decrypt_capture_payload(key, &stored)?;
    if !payload.text.is_empty()
        || payload.title.is_some()
        || payload.destination.is_some()
        || payload.client_name.is_some()
        || payload.content_format.is_some()
        || payload.source_observation.is_some()
        || payload.browser_selection.is_some()
        || crate::capture::decode_capture_payload_details(
            stored.payload_format,
            &payload.raw_envelope,
        )?
        .parent_relation
        .is_some()
        || payload.attachment_capture.as_ref().is_none_or(|capture| {
            capture.kind != CaptureEnvelopeKind::Screenshot
                || capture.attachments.as_slice() != std::slice::from_ref(&image.attachment)
        })
    {
        return Err(CaptureError::UnreadableCapture);
    }
    Ok(())
}

fn retire_holder(connection: &Connection, draft: &OrdinaryDraft) -> Result<()> {
    require_binding(connection, draft)?;
    if let Some(image) = &draft.screenshot {
        let timestamp = now_ms()?;
        connection
            .execute(
                "DELETE FROM ordinary_draft_screenshots WHERE draft_id = ?1",
                [&draft.draft_id],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        connection
            .execute(
                "UPDATE captures SET deleted_at_ms = ?1, updated_at_ms = ?1 WHERE capture_id = ?2",
                params![timestamp, image.capture_id],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        connection.execute("UPDATE capture_attachments SET state = 'acknowledged', updated_at_ms = ?1 WHERE capture_id = ?2",
            params![timestamp, image.capture_id]).map_err(|_| CaptureError::StorageUnavailable)?;
    }
    Ok(())
}

pub(super) fn apply_mutation(
    connection: &Connection,
    key: &EncryptionKey,
    device_id: &str,
    mutation: &DraftAttachmentMutation,
) -> Result<()> {
    let persisted =
        ordinary_draft::read_draft(connection, key)?.ok_or(CaptureError::DraftConflict)?;
    ordinary_draft::require_revision(
        &persisted,
        &mutation.current.draft_id,
        mutation.current.revision,
    )?;
    require_binding(connection, &persisted)?;
    if mutation.finalize {
        verify_holder(
            connection,
            key,
            device_id,
            persisted
                .screenshot
                .as_ref()
                .ok_or(CaptureError::UnreadableCapture)?,
            true,
        )?;
    }
    retire_holder(connection, &persisted)?;
    ordinary_draft::replace_draft(connection, key, &persisted, &mutation.next)?;
    if !mutation.finalize {
        let image = mutation
            .next
            .screenshot
            .as_ref()
            .ok_or(CaptureError::UnreadableCapture)?;
        verify_holder(connection, key, device_id, image, false)?;
        bind_holder(connection, &mutation.next.draft_id, &image.capture_id)?;
    }
    Ok(())
}

impl<K: KeyProvider> Spool<K> {
    pub fn stage_screenshot_in_ordinary_draft<R: Read + 'static>(
        &mut self,
        draft_id: &str,
        expected_revision: u64,
        mut input: AttachmentInput<R>,
    ) -> Result<OrdinaryDraft> {
        validate_capture_id(draft_id)?;
        let current = self.load_ordinary_draft()?;
        ordinary_draft::require_revision(&current, draft_id, expected_revision)?;
        let capture_id = Uuid::now_v7().to_string();
        let image = OrdinaryDraftScreenshot {
            capture_id: capture_id.clone(),
            attachment: input.descriptor,
        };
        validate_reference(&image)?;
        let envelope =
            crate::capture::encode_draft_screenshot_capture(None, image.attachment.clone(), None)?;
        let mut next = current.clone();
        next.revision = next_revision(expected_revision)?;
        next.screenshot = Some(image.clone());
        let artifact = stage_from_reader(
            &self.attachment_root,
            &self.key,
            &capture_id,
            &image.attachment,
            &mut input.reader,
        )?;
        let mutation = DraftAttachmentMutation {
            current,
            next: next.clone(),
            finalize: false,
        };
        let result = self.save_staged_attachment_capture(
            capture_id.clone(),
            format!("compass:{capture_id}"),
            envelope,
            &[(image.attachment, artifact.clone())],
            None,
            true,
            Some(&mutation),
        );
        match result {
            Ok(_) | Err(StagedAttachmentSaveError::AfterCommit { .. }) => {
                self.cleanup_retired_draft_image(&mutation.current);
                Ok(next)
            }
            Err(StagedAttachmentSaveError::BeforeCommit(error)) => {
                let _ = remove_staged(&self.attachment_root, &artifact.staged_name);
                Err(error)
            }
        }
    }

    pub fn remove_ordinary_draft_screenshot(
        &mut self,
        draft_id: &str,
        expected_revision: u64,
    ) -> Result<OrdinaryDraft> {
        validate_capture_id(draft_id)?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let current = ordinary_draft::read_draft(&transaction, &self.key)?
            .ok_or(CaptureError::DraftConflict)?;
        ordinary_draft::require_revision(&current, draft_id, expected_revision)?;
        let mut next = current.clone();
        next.revision = next_revision(expected_revision)?;
        next.screenshot = None;
        retire_holder(&transaction, &current)?;
        ordinary_draft::replace_draft(&transaction, &self.key, &current, &next)?;
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        self.cleanup_retired_draft_image(&current);
        Ok(next)
    }

    /// Throw away the words, the title, the source and the image together, or
    /// nothing. The next draft has its own identity, so a late save of the old
    /// words cannot bring them back.
    pub fn discard_ordinary_draft(
        &mut self,
        draft_id: &str,
        expected_revision: u64,
    ) -> Result<OrdinaryDraft> {
        validate_capture_id(draft_id)?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let current = ordinary_draft::read_draft(&transaction, &self.key)?
            .ok_or(CaptureError::DraftConflict)?;
        ordinary_draft::require_revision(&current, draft_id, expected_revision)?;
        let next = ordinary_draft::fresh_draft();
        retire_holder(&transaction, &current)?;
        ordinary_draft::replace_draft(&transaction, &self.key, &current, &next)?;
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        self.cleanup_retired_draft_image(&current);
        Ok(next)
    }

    pub fn read_ordinary_draft_screenshot(
        &mut self,
        draft_id: &str,
        expected_revision: u64,
    ) -> Result<Vec<u8>> {
        validate_capture_id(draft_id)?;
        let current = self.load_ordinary_draft()?;
        ordinary_draft::require_revision(&current, draft_id, expected_revision)?;
        require_binding(&self.connection, &current)?;
        let image = current
            .screenshot
            .as_ref()
            .ok_or(CaptureError::UnreadableCapture)?;
        let expected_size = usize::try_from(image.attachment.expected_size)
            .map_err(|_| CaptureError::UnreadableCapture)?;
        let mut upload = self.attachment_upload(&image.capture_id, image.attachment.clone())?;
        let mut output = Zeroizing::new(Vec::<u8>::new());
        output
            .try_reserve_exact(expected_size)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let mut chunk = Zeroizing::new([0_u8; 8192]);
        loop {
            let read = upload
                .reader
                .read(&mut *chunk)
                .map_err(|_| CaptureError::UnreadableCapture)?;
            if read == 0 {
                break;
            }
            if output
                .len()
                .checked_add(read)
                .is_none_or(|length| length > expected_size)
            {
                return Err(CaptureError::UnreadableCapture);
            }
            output.extend_from_slice(&chunk[..read]);
        }
        if output.len() != expected_size {
            return Err(CaptureError::UnreadableCapture);
        }
        Ok(std::mem::take(&mut *output))
    }

    /// A post-commit cleanup is best effort; a second attempt handles a
    /// transient failure while startup remains the final recovery for the
    /// tombstoned holder.
    #[cfg(feature = "desktop-screenshot")]
    pub(crate) fn retry_cleanup_retired_capture(&mut self, capture_id: &str) {
        let remains = (|| -> Result<bool> {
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
            for (storage_name, staged_name) in names {
                if blob_exists(&self.attachment_root, &storage_name)? {
                    return Ok(true);
                }
                if let Some(staged_name) = staged_name
                    && staged_exists(&self.attachment_root, &staged_name)?
                {
                    return Ok(true);
                }
            }
            Ok(false)
        })()
        .unwrap_or(true);
        if remains {
            let _ = self.cleanup_acknowledged_attachments(capture_id);
        }
    }

    pub(super) fn commit_ordinary_draft_screenshot(
        &mut self,
        mut current: OrdinaryDraft,
    ) -> Result<OrdinaryDraftCommit> {
        require_binding(&self.connection, &current)?;
        let image = current
            .screenshot
            .as_ref()
            .ok_or(CaptureError::UnreadableCapture)?;
        verify_holder(&self.connection, &self.key, &self.device_id, image, true)?;
        // The existing reader verifies every chunk and digest before providing
        // a fresh bounded stream. Reencrypt under both new AAD identities.
        let mut upload = self.attachment_upload(&image.capture_id, image.attachment.clone())?;
        let mut descriptor = image.attachment.clone();
        descriptor.attachment_id = Uuid::now_v7().to_string();
        let title = current
            .title
            .as_ref()
            .map(|title| Zeroizing::new(title.clone()));
        let encoded = crate::capture::encode_draft_screenshot_capture(
            Some(&current.text),
            descriptor.clone(),
            current.selection_source.clone(),
        )?;
        let content_format = if current.text.trim().is_empty() {
            None
        } else {
            current.content_format
        };
        let encoded = crate::capture::add_capture_metadata(
            &encoded,
            title.as_ref().map(|title| title.as_str()),
            current.destination,
            None,
            content_format,
        )?;
        drop(title);
        if let Some(title) = current.title.as_mut() {
            title.zeroize();
        }
        let envelope = self.add_client_name_to_capture(&encoded)?;
        let artifact = stage_from_reader(
            &self.attachment_root,
            &self.key,
            &current.draft_id,
            &descriptor,
            &mut upload.reader,
        )?;
        let next = ordinary_draft::fresh_draft();
        let mutation = DraftAttachmentMutation {
            current,
            next: next.clone(),
            finalize: true,
        };
        let result = self.save_staged_attachment_capture(
            mutation.current.draft_id.clone(),
            format!("compass:{}", mutation.current.draft_id),
            envelope,
            &[(descriptor, artifact.clone())],
            None,
            false,
            Some(&mutation),
        );
        match result {
            Ok(receipt) => {
                self.cleanup_retired_draft_image(&mutation.current);
                Ok(OrdinaryDraftCommit {
                    receipt,
                    draft: next,
                })
            }
            Err(StagedAttachmentSaveError::BeforeCommit(error)) => {
                let _ = remove_staged(&self.attachment_root, &artifact.staged_name);
                Err(error)
            }
            Err(StagedAttachmentSaveError::AfterCommit { error, .. }) => {
                self.cleanup_retired_draft_image(&mutation.current);
                Err(error)
            }
        }
    }

    fn cleanup_retired_draft_image(&mut self, draft: &OrdinaryDraft) {
        if let Some(image) = &draft.screenshot {
            // Cleanup is postcommit and best effort. Startup handles remaining
            // acknowledged journal entries; a cleanup error cannot undo Save.
            let _ = self.cleanup_acknowledged_attachments(&image.capture_id);
        }
    }
}

fn next_revision(revision: u64) -> Result<u64> {
    revision
        .checked_add(1)
        .filter(|value| *value <= i64::MAX as u64)
        .ok_or(CaptureError::DraftConflict)
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::{
        capture::{AttachmentRole, SourceObservationMethod},
        key_store::TestKeyProvider,
    };
    use sha2::{Digest, Sha256};

    const BYTES: &[u8] = b"synthetic screenshot bytes, deliberately not personal data";

    fn fixture() -> (tempfile::TempDir, PathBuf, Spool<TestKeyProvider>) {
        let directory = tempfile::tempdir().expect("tempdir");
        let path = directory.path().join("state").join("spool.sqlite3");
        let spool = Spool::open(&path, TestKeyProvider::new([41; 32])).expect("spool");
        (directory, path, spool)
    }

    fn input() -> AttachmentInput<Cursor<Vec<u8>>> {
        AttachmentInput {
            descriptor: AttachmentDescriptor {
                attachment_id: Uuid::now_v7().to_string(),
                role: AttachmentRole::Screenshot,
                media_type: "image/png".to_owned(),
                expected_size: BYTES.len() as u64,
                sha256: Sha256::digest(BYTES)
                    .iter()
                    .map(|byte| format!("{byte:02x}"))
                    .collect(),
                filename: Some("synthetic-sensitive-name.png".to_owned()),
                dimensions: None,
                duration_ms: None,
            },
            reader: Cursor::new(BYTES.to_vec()),
        }
    }

    fn stage(spool: &mut Spool<TestKeyProvider>, draft: &OrdinaryDraft) -> OrdinaryDraft {
        spool
            .stage_screenshot_in_ordinary_draft(&draft.draft_id, draft.revision, input())
            .expect("stage image")
    }

    fn counts(spool: &Spool<TestKeyProvider>) -> (i64, i64) {
        (
            spool
                .connection
                .query_row(
                    "SELECT COUNT(*) FROM captures WHERE deleted_at_ms IS NULL",
                    [],
                    |row| row.get(0),
                )
                .expect("captures"),
            spool
                .connection
                .query_row(
                    "SELECT COUNT(*) FROM ordinary_draft_screenshots",
                    [],
                    |row| row.get(0),
                )
                .expect("bindings"),
        )
    }

    fn image_bytes(
        spool: &Spool<TestKeyProvider>,
        capture_id: &str,
        descriptor: AttachmentDescriptor,
    ) -> Vec<u8> {
        let mut upload = spool
            .attachment_upload(capture_id, descriptor)
            .expect("authenticated image");
        let mut bytes = Vec::new();
        upload
            .reader
            .read_to_end(&mut bytes)
            .expect("read bounded bytes");
        bytes
    }

    #[test]
    fn draft_screenshot_read_returns_exact_bytes_and_refuses_moved_or_missing() {
        let (_directory, _path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("draft");
        assert_eq!(
            spool.read_ordinary_draft_screenshot(&initial.draft_id, initial.revision),
            Err(CaptureError::UnreadableCapture)
        );
        let draft = stage(&mut spool, &initial);
        assert_eq!(
            spool.read_ordinary_draft_screenshot(&draft.draft_id, draft.revision - 1),
            Err(CaptureError::DraftConflict)
        );
        assert_eq!(
            spool.read_ordinary_draft_screenshot(&draft.draft_id, draft.revision + 1),
            Err(CaptureError::DraftConflict)
        );
        assert_eq!(
            spool.read_ordinary_draft_screenshot(&Uuid::now_v7().to_string(), draft.revision),
            Err(CaptureError::DraftConflict)
        );
        assert_eq!(
            spool
                .read_ordinary_draft_screenshot(&draft.draft_id, draft.revision)
                .expect("exact bytes"),
            BYTES
        );
    }

    #[test]
    fn draft_image_is_local_hidden_before_limit_and_cannot_be_assigned_deleted_or_leased() {
        let (_directory, _path, mut spool) = fixture();
        let profile = spool
            .save_connection_profile(
                "https://example.invalid/wp-json/pandatask/v1/",
                3,
                "synthetic",
            )
            .expect("profile");
        spool
            .select_connection_profile(Some(&profile.profile_id))
            .expect("select");
        let visible = spool
            .save_text_capture("visible independent capture")
            .expect("visible");
        let draft = spool.load_ordinary_draft().expect("draft");
        let draft = stage(&mut spool, &draft);
        let image = draft.screenshot.as_ref().expect("image");
        assert_eq!(
            spool.list_capture_receipts(1).expect("receipts")[0].capture_id,
            visible.capture_id
        );
        assert_eq!(
            spool.capture_destinations(1).expect("destinations")[0].capture_id,
            visible.capture_id
        );
        assert!(matches!(
            spool.assign_capture_destination(&image.capture_id, &profile.profile_id),
            Err(CaptureError::CaptureNotFound)
        ));
        assert!(matches!(
            spool.delete_capture(&image.capture_id),
            Err(CaptureError::CaptureNotFound)
        ));
        assert_eq!(
            spool
                .claim_capture_delivery()
                .expect("lease")
                .expect("visible lease")
                .capture
                .receipt
                .capture_id,
            visible.capture_id
        );
        assert!(
            spool
                .claim_capture_delivery()
                .expect("image excluded")
                .is_none()
        );
        // The compatibility delivery lease has its own query and also excludes holders.
        spool
            .connection
            .execute(
                "UPDATE captures SET delivery_state = 'sent' WHERE capture_id = ?1",
                [&visible.capture_id],
            )
            .expect("fixture sent");
        assert!(spool.claim_due_delivery().expect("legacy lease").is_none());
        assert_eq!(spool.load_ordinary_draft().expect("unchanged"), draft);
        assert_eq!(
            spool
                .delivery_status()
                .expect("status excludes holder")
                .pending_count,
            0
        );
        assert!(matches!(
            spool.record_delivery_created(&image.capture_id, &image.capture_id, "created"),
            Err(CaptureError::CaptureNotFound)
        ));
        assert!(matches!(
            spool.mark_delivery_committed(&image.capture_id, &image.capture_id, "committed", false),
            Err(CaptureError::CaptureNotFound)
        ));
        assert!(matches!(
            spool.record_attachment_uploaded(
                &image.capture_id,
                &image.attachment.attachment_id,
                false
            ),
            Err(CaptureError::CaptureNotFound)
        ));
        assert_eq!(counts(&spool), (2, 1));
    }

    #[test]
    fn draft_image_only_save_reencrypts_under_new_identity_and_replay_preserves_next_slot() {
        let (_directory, path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("draft");
        let draft = stage(&mut spool, &initial);
        let holder = draft.screenshot.clone().expect("holder");
        let committed = spool
            .commit_ordinary_draft(&draft.draft_id, draft.revision)
            .expect("image-only save");
        assert_eq!(committed.receipt.capture_id, initial.draft_id);
        assert!(committed.draft.screenshot.is_none());
        let capture = spool.get_capture(&initial.draft_id).expect("capture");
        assert!(capture.text.is_empty());
        let descriptor = capture
            .attachment_capture
            .expect("image capture")
            .attachments[0]
            .clone();
        assert_ne!(descriptor.attachment_id, holder.attachment.attachment_id);
        assert_eq!(
            image_bytes(&spool, &initial.draft_id, descriptor.clone()),
            BYTES
        );
        // The old AAD descriptor cannot decrypt the final blob.
        assert!(
            spool
                .attachment_upload(&initial.draft_id, holder.attachment)
                .is_err()
        );
        assert!(matches!(
            spool.get_capture(&holder.capture_id),
            Err(CaptureError::CaptureNotFound)
        ));
        let next = spool
            .update_ordinary_draft(
                &committed.draft.draft_id,
                0,
                "next composition",
                None,
                None,
                None,
                None,
            )
            .expect("next");
        drop(spool);
        let mut reopened = Spool::open(path, TestKeyProvider::new([41; 32])).expect("reopen");
        let replay = reopened
            .commit_ordinary_draft(&initial.draft_id, draft.revision)
            .expect("replay");
        assert_eq!(replay.receipt.capture_id, initial.draft_id);
        assert_eq!(replay.draft, next);
        assert_eq!(counts(&reopened), (1, 0));
        assert_eq!(image_bytes(&reopened, &initial.draft_id, descriptor), BYTES);
    }

    #[test]
    fn draft_image_and_original_quote_survive_edits_and_combined_save() {
        let (_directory, _path, mut spool) = fixture();
        let draft = spool.load_ordinary_draft().expect("draft");
        let mut source = SourceObservationCapture::desktop_accessibility_selection(
            SourceCaptureAction::Save,
            1786000000000,
            Some("synthetic app".to_owned()),
            Some("synthetic window".to_owned()),
        );
        source.source.quote = Some(crate::capture::SourceObservationQuote {
            exact: "selected text".into(),
        });
        let draft = spool
            .stage_selection_in_ordinary_draft(
                &draft.draft_id,
                0,
                "selected text",
                Some(source.clone()),
            )
            .expect("selection");
        let draft = stage(&mut spool, &draft);
        let image = draft.screenshot.clone();
        let same = spool
            .update_ordinary_draft(
                &draft.draft_id,
                draft.revision,
                &draft.text,
                None,
                None,
                None,
                None,
            )
            .expect("same text");
        assert_eq!(same.selection_source, Some(source.clone()));
        assert_eq!(same.screenshot, image);
        let same = spool
            .update_ordinary_draft(
                &same.draft_id,
                same.revision,
                &format!("{}An additional comment.", same.text),
                None,
                None,
                None,
                None,
            )
            .unwrap();
        assert_eq!(same.selection_source, Some(source));
        let saved = spool
            .commit_ordinary_draft(&same.draft_id, same.revision)
            .expect("save source+image");
        let capture = spool
            .get_capture(&saved.receipt.capture_id)
            .expect("capture");
        assert_eq!(
            capture.text,
            "“selected text”\n\n--- synthetic app\n\nAn additional comment."
        );
        assert_eq!(
            capture.source_observation.expect("source").source.method,
            SourceObservationMethod::DesktopAccessibilitySelection
        );
        let draft = stage(&mut spool, &saved.draft);
        let draft = spool
            .stage_selection_in_ordinary_draft(&draft.draft_id, draft.revision, "first text", None)
            .expect("selection onto image");
        assert!(draft.screenshot.is_some());
        let draft = spool
            .update_ordinary_draft(
                &draft.draft_id,
                draft.revision,
                "edited",
                None,
                None,
                None,
                None,
            )
            .expect("edit");
        assert!(draft.screenshot.is_some());
        assert!(draft.selection_source.is_none());
    }

    #[test]
    fn draft_image_replace_remove_use_cas_and_tombstone_only_after_commit() {
        let (_directory, _path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("draft");
        let first = stage(&mut spool, &initial);
        let old = first.screenshot.as_ref().expect("first image");
        assert!(matches!(
            spool.stage_screenshot_in_ordinary_draft(&first.draft_id, 0, input()),
            Err(CaptureError::DraftConflict)
        ));
        assert!(matches!(
            spool.remove_ordinary_draft_screenshot(&first.draft_id, 0),
            Err(CaptureError::DraftConflict)
        ));
        spool.connection.execute_batch("CREATE TRIGGER reject_rotation BEFORE UPDATE ON ordinary_draft_slot BEGIN SELECT RAISE(ABORT, 'fixture'); END;").expect("fault");
        assert!(
            spool
                .stage_screenshot_in_ordinary_draft(&first.draft_id, first.revision, input())
                .is_err()
        );
        assert!(
            spool
                .remove_ordinary_draft_screenshot(&first.draft_id, first.revision)
                .is_err()
        );
        assert_eq!(spool.load_ordinary_draft().expect("retained"), first);
        assert_eq!(
            image_bytes(&spool, &old.capture_id, old.attachment.clone()),
            BYTES
        );
        assert_eq!(counts(&spool), (1, 1));
        spool
            .connection
            .execute_batch("DROP TRIGGER reject_rotation")
            .expect("release");
        let second = stage(&mut spool, &first);
        assert_ne!(first.screenshot, second.screenshot);
        assert!(spool.get_capture(&old.capture_id).is_err());
        assert_eq!(counts(&spool), (1, 1));
        let removed = spool
            .remove_ordinary_draft_screenshot(&second.draft_id, second.revision)
            .expect("remove");
        assert!(removed.screenshot.is_none());
        assert_eq!(counts(&spool), (0, 0));
        assert!(matches!(
            spool.commit_ordinary_draft(&removed.draft_id, removed.revision),
            Err(CaptureError::EmptyCapture)
        ));
    }

    #[test]
    fn discarding_a_draft_removes_words_and_image_together_or_neither() {
        let (_directory, path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("draft");
        let written = spool
            .update_ordinary_draft(
                &initial.draft_id,
                initial.revision,
                "Not worth keeping",
                None,
                Some("Old idea".into()),
                None,
                None,
            )
            .expect("words");
        let draft = stage(&mut spool, &written);
        let image = draft.screenshot.clone().expect("image");
        // Something added since the question was asked keeps the draft.
        assert!(matches!(
            spool.discard_ordinary_draft(&draft.draft_id, written.revision),
            Err(CaptureError::DraftConflict)
        ));
        spool.connection.execute_batch("CREATE TRIGGER reject_rotation BEFORE UPDATE ON ordinary_draft_slot BEGIN SELECT RAISE(ABORT, 'fixture'); END;").expect("fault");
        assert!(
            spool
                .discard_ordinary_draft(&draft.draft_id, draft.revision)
                .is_err()
        );
        assert_eq!(spool.load_ordinary_draft().expect("retained"), draft);
        assert_eq!(
            image_bytes(&spool, &image.capture_id, image.attachment.clone()),
            BYTES
        );
        spool
            .connection
            .execute_batch("DROP TRIGGER reject_rotation")
            .expect("release");
        let next = spool
            .discard_ordinary_draft(&draft.draft_id, draft.revision)
            .expect("discard");
        assert_ne!(next.draft_id, draft.draft_id);
        assert!(next.text.is_empty() && next.title.is_none() && next.screenshot.is_none());
        assert_eq!(counts(&spool), (0, 0));
        assert!(matches!(
            spool.update_ordinary_draft(
                &draft.draft_id,
                draft.revision,
                "Not worth keeping",
                None,
                None,
                None,
                None,
            ),
            Err(CaptureError::DraftConflict)
        ));
        drop(spool);
        let mut reopened = Spool::open(path, TestKeyProvider::new([41; 32])).expect("reopen");
        assert_eq!(reopened.load_ordinary_draft().expect("empty"), next);
    }

    #[test]
    fn draft_image_stage_precommit_failure_has_no_orphan_row_or_artifact() {
        let (_directory, _path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("draft");
        spool.fail_next_attachment_precommit_for_test();
        assert!(
            spool
                .stage_screenshot_in_ordinary_draft(&initial.draft_id, 0, input())
                .is_err()
        );
        assert_eq!(spool.load_ordinary_draft().expect("retained"), initial);
        assert_eq!(counts(&spool), (0, 0));
        assert_eq!(
            fs::read_dir(spool.attachment_root.join(".staging"))
                .expect("staging")
                .count(),
            0
        );
    }

    #[test]
    fn draft_image_stage_postcommit_failure_returns_durable_draft_and_restart_repairs() {
        let (_directory, path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("draft");
        spool.fail_attachment_repair_for_test(true);
        spool.fail_next_attachment_publication_for_test();
        let draft = stage(&mut spool, &initial);
        assert_eq!(spool.load_ordinary_draft().expect("durable"), draft);
        assert!(
            spool
                .commit_ordinary_draft(&draft.draft_id, draft.revision)
                .is_err()
        );
        assert_eq!(spool.load_ordinary_draft().expect("image retained"), draft);
        assert_eq!(counts(&spool), (1, 1));
        assert!(spool.repair_attachment_publication().is_err());
        drop(spool);
        let mut reopened =
            Spool::open(path, TestKeyProvider::new([41; 32])).expect("repair on reopen");
        assert_eq!(reopened.load_ordinary_draft().expect("draft"), draft);
        reopened
            .commit_ordinary_draft(&draft.draft_id, draft.revision)
            .expect("save repaired draft");
    }

    #[test]
    fn draft_image_publication_failures_are_repaired_without_a_restart() {
        let (_directory, _path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("draft");
        spool.fail_next_attachment_publication_for_test();
        let draft = stage(&mut spool, &initial);
        spool.fail_next_attachment_publication_for_test();
        let saved = spool
            .commit_ordinary_draft(&draft.draft_id, draft.revision)
            .expect("the image and the note are both repaired at once");
        let capture = spool.get_capture(&saved.receipt.capture_id).expect("note");
        let descriptor = capture.attachment_capture.expect("image").attachments[0].clone();
        assert_eq!(
            image_bytes(&spool, &saved.receipt.capture_id, descriptor),
            BYTES
        );
    }

    #[test]
    fn draft_image_final_insert_rotation_and_precommit_failures_preserve_original() {
        for trigger in [
            "CREATE TRIGGER reject_final BEFORE INSERT ON captures BEGIN SELECT RAISE(ABORT, 'fixture'); END;",
            "CREATE TRIGGER reject_final BEFORE UPDATE ON ordinary_draft_slot BEGIN SELECT RAISE(ABORT, 'fixture'); END;",
        ] {
            let (_directory, _path, mut spool) = fixture();
            let initial = spool.load_ordinary_draft().expect("draft");
            let draft = stage(&mut spool, &initial);
            spool.connection.execute_batch(trigger).expect("fault");
            assert!(
                spool
                    .commit_ordinary_draft(&draft.draft_id, draft.revision)
                    .is_err()
            );
            assert_eq!(spool.load_ordinary_draft().expect("retained"), draft);
            assert_eq!(counts(&spool), (1, 1));
            assert_eq!(
                fs::read_dir(spool.attachment_root.join(".staging"))
                    .expect("staging")
                    .count(),
                0
            );
            let image = draft.screenshot.as_ref().expect("image");
            assert_eq!(
                image_bytes(&spool, &image.capture_id, image.attachment.clone()),
                BYTES
            );
        }
    }

    #[test]
    fn draft_image_final_postcommit_failure_replays_and_restart_repairs_final_journal() {
        let (_directory, path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("draft");
        let draft = stage(&mut spool, &initial);
        spool.fail_attachment_repair_for_test(true);
        spool.fail_next_attachment_publication_for_test();
        assert!(
            spool
                .commit_ordinary_draft(&draft.draft_id, draft.revision)
                .is_err()
        );
        let next = spool.load_ordinary_draft().expect("rotated draft");
        assert_ne!(next.draft_id, draft.draft_id);
        assert_eq!(counts(&spool), (1, 0));
        let replay = spool
            .commit_ordinary_draft(&draft.draft_id, draft.revision)
            .expect("committed-ID replay");
        assert_eq!(replay.draft, next);
        assert_eq!(replay.receipt.capture_id, draft.draft_id);
        drop(spool);
        let reopened =
            Spool::open(path, TestKeyProvider::new([41; 32])).expect("repair final publication");
        let capture = reopened.get_capture(&draft.draft_id).expect("final");
        let descriptor = capture.attachment_capture.expect("image").attachments[0].clone();
        assert_eq!(image_bytes(&reopened, &draft.draft_id, descriptor), BYTES);
    }

    #[test]
    fn draft_image_wrong_binding_descriptor_or_tampered_blob_preserves_draft_on_save() {
        for fault in [0, 1, 2] {
            let (_directory, _path, mut spool) = fixture();
            let initial = spool.load_ordinary_draft().expect("draft");
            let draft = stage(&mut spool, &initial);
            let image = draft.screenshot.as_ref().expect("image");
            match fault {
                0 => {
                    spool
                        .connection
                        .execute("DELETE FROM ordinary_draft_screenshots", [])
                        .expect("binding fault");
                }
                1 => {
                    spool
                        .connection
                        .execute(
                            "UPDATE capture_attachments SET sha256 = ?1",
                            ["00".repeat(32)],
                        )
                        .expect("descriptor fault");
                }
                _ => {
                    let name: String = spool
                        .connection
                        .query_row("SELECT storage_name FROM capture_attachments", [], |row| {
                            row.get(0)
                        })
                        .expect("blob");
                    let blob = spool
                        .attachment_root
                        .join("blobs")
                        .join(format!("{name}.ccat"));
                    let mut bytes = fs::read(&blob).expect("bytes");
                    let tail = bytes.len() - 1;
                    bytes[tail] ^= 1;
                    fs::write(blob, bytes).expect("tamper");
                }
            }
            assert!(
                spool
                    .commit_ordinary_draft(&draft.draft_id, draft.revision)
                    .is_err()
            );
            assert_eq!(spool.load_ordinary_draft().expect("retained"), draft);
            assert!(spool.get_capture(&image.capture_id).is_ok());
        }
    }

    #[test]
    fn draft_image_recovery_set_restores_binding_and_conflict_leaves_holder_visible_local() {
        let (directory, _path, mut source) = fixture();
        let draft = source.load_ordinary_draft().expect("draft");
        let draft = stage(&mut source, &draft);
        let destination = directory.path().join("recovery-set");
        source
            .recovery_set_snapshot()
            .expect("snapshot")
            .export(&destination, "synthetic test password")
            .expect("export");
        for conflict in [false, true] {
            let (_target_dir, _target_path, mut target) = fixture();
            let profile = target
                .save_connection_profile(
                    "https://example.invalid/wp-json/pandatask/v1/",
                    3,
                    "synthetic",
                )
                .expect("profile");
            target
                .select_connection_profile(Some(&profile.profile_id))
                .expect("active profile");
            let current = target.load_ordinary_draft().expect("current");
            let current = if conflict {
                stage(&mut target, &current)
            } else {
                current
            };
            let mut archive = RecoverySetImport::open(
                &destination.join("manifest.pcrs"),
                "synthetic test password",
            )
            .expect("open");
            let receipt = archive.import_into(&mut target).expect("import");
            assert!(receipt.complete);
            assert_eq!(receipt.draft_conflict, conflict);
            assert_eq!(receipt.draft_restored, !conflict);
            if conflict {
                assert_eq!(target.load_ordinary_draft().expect("local kept"), current);
                let listed = target
                    .capture_destinations(50)
                    .expect("incoming image visible");
                assert_eq!(listed.len(), 1);
                assert_eq!(
                    listed[0].capture_id,
                    draft.screenshot.as_ref().expect("image").capture_id
                );
                assert!(listed[0].profile_id.is_none());
                assert_eq!(listed[0].state, "protected_local");
            } else {
                assert_eq!(target.load_ordinary_draft().expect("restored"), draft);
                assert!(target.list_capture_receipts(50).expect("hidden").is_empty());
                let repeated = archive.import_into(&mut target).expect("repeat import");
                assert!(repeated.complete && !repeated.draft_conflict);
                target
                    .commit_ordinary_draft(&draft.draft_id, draft.revision)
                    .expect("commit restored");
                let replay = archive
                    .import_into(&mut target)
                    .expect("reimport finalized draft");
                assert!(replay.complete && !replay.draft_conflict && !replay.draft_restored);
                assert_eq!(counts(&target), (1, 0));
            }
        }
    }

    #[test]
    fn draft_image_recovery_rejects_missing_mismatched_assigned_and_related_holders() {
        for fault in [0, 1, 2, 3, 4] {
            let (_directory, _path, mut spool) = fixture();
            let draft = spool.load_ordinary_draft().expect("draft");
            let mut draft = stage(&mut spool, &draft);
            spool
                .connection
                .execute("DELETE FROM ordinary_draft_screenshots", [])
                .expect("unbound import fixture");
            match fault {
                0 => {
                    draft.screenshot.as_mut().expect("image").capture_id =
                        Uuid::now_v7().to_string();
                }
                1 => {
                    draft
                        .screenshot
                        .as_mut()
                        .expect("image")
                        .attachment
                        .filename = None;
                }
                2 => {
                    let profile = spool
                        .save_connection_profile(
                            "https://example.invalid/wp-json/pandatask/v1/",
                            3,
                            "synthetic",
                        )
                        .expect("profile");
                    spool
                        .assign_capture_destination(
                            &draft.screenshot.as_ref().expect("image").capture_id,
                            &profile.profile_id,
                        )
                        .expect("assign fixture");
                }
                3 => {
                    let transaction = spool.connection.transaction().expect("fixture transaction");
                    insert_annotation_intent(
                        &transaction,
                        &spool.key,
                        &draft.screenshot.as_ref().expect("image").capture_id,
                        &Uuid::now_v7().to_string(),
                        AnnotationIntentMode::Write,
                        now_ms().expect("now"),
                    )
                    .expect("annotation fixture");
                    transaction.commit().expect("fixture commit");
                }
                _ => {
                    spool.connection.execute("UPDATE capture_destinations SET request_digest = ?1,
                        manifest_version = 1, manifest_nonce = zeroblob(24), manifest_ciphertext = zeroblob(16)",
                        ["00".repeat(32)]).expect("frozen fixture");
                }
            }
            assert!(matches!(
                spool.restore_ordinary_draft_from_recovery(&draft),
                Err(CaptureError::InvalidRecoveryArchive)
            ));
            assert_eq!(counts(&spool).1, 0);
        }
    }

    #[test]
    fn draft_image_metadata_is_encrypted_in_database_and_wal() {
        let (_directory, path, mut spool) = fixture();
        let draft = spool.load_ordinary_draft().expect("draft");
        stage(&mut spool, &draft);
        for suffix in ["", "-wal"] {
            let bytes = fs::read(PathBuf::from(format!("{}{suffix}", path.display())))
                .expect("sqlite bytes");
            for secret in ["synthetic-sensitive-name.png", "image/png", "screenshot"] {
                // Schema identifiers necessarily contain screenshot; test the
                // actual serialized role value rather than the table name.
                let secret = if secret == "screenshot" {
                    "\"role\":\"screenshot\""
                } else {
                    secret
                };
                assert!(
                    !bytes
                        .windows(secret.len())
                        .any(|window| window == secret.as_bytes())
                );
            }
        }
    }
    #[test]
    fn draft_image_legacy_archive_is_visible_protected_local_without_implicit_queue() {
        let (directory, _path, mut source) = fixture();
        let draft = source.load_ordinary_draft().expect("draft");
        let draft = stage(&mut source, &draft);
        let archive = directory.path().join("legacy.ccra");
        source
            .export_recovery_archive(&archive, "synthetic test password")
            .expect("legacy export");
        let (_directory, _path, mut target) = fixture();
        let profile = target
            .save_connection_profile(
                "https://example.invalid/wp-json/pandatask/v1/",
                3,
                "synthetic",
            )
            .expect("profile");
        target
            .select_connection_profile(Some(&profile.profile_id))
            .expect("profile");
        target
            .import_recovery_archive(&archive, "synthetic test password")
            .expect("import legacy");
        let destinations = target.capture_destinations(50).expect("visible");
        assert_eq!(destinations.len(), 1);
        assert_eq!(
            destinations[0].capture_id,
            draft.screenshot.expect("image").capture_id
        );
        assert!(destinations[0].profile_id.is_none());
        assert_eq!(destinations[0].state, "protected_local");
        assert!(target.claim_capture_delivery().expect("no queue").is_none());
        assert_eq!(counts(&target), (1, 0));
    }

    #[test]
    fn draft_image_cas_is_rechecked_after_streaming_input() {
        struct ConcurrentEdit {
            path: PathBuf,
            draft_id: String,
            reader: Cursor<Vec<u8>>,
            edited: bool,
        }
        impl Read for ConcurrentEdit {
            fn read(&mut self, buffer: &mut [u8]) -> std::io::Result<usize> {
                if !self.edited {
                    self.edited = true;
                    let mut other = Spool::open(&self.path, TestKeyProvider::new([41; 32]))
                        .expect("concurrent spool");
                    other
                        .update_ordinary_draft(
                            &self.draft_id,
                            0,
                            "concurrent text edit",
                            None,
                            None,
                            None,
                            None,
                        )
                        .expect("concurrent edit");
                }
                self.reader.read(buffer)
            }
        }
        let (_directory, path, mut spool) = fixture();
        let draft = spool.load_ordinary_draft().expect("draft");
        let input = input();
        let input = AttachmentInput {
            descriptor: input.descriptor,
            reader: ConcurrentEdit {
                path,
                draft_id: draft.draft_id.clone(),
                reader: input.reader,
                edited: false,
            },
        };
        assert!(matches!(
            spool.stage_screenshot_in_ordinary_draft(&draft.draft_id, 0, input),
            Err(CaptureError::DraftConflict)
        ));
        let current = spool
            .load_ordinary_draft()
            .expect("concurrent text preserved");
        assert_eq!(current.text, "concurrent text edit");
        assert!(current.screenshot.is_none());
        assert_eq!(counts(&spool), (0, 0));
        assert_eq!(
            fs::read_dir(spool.attachment_root.join(".staging"))
                .expect("staging")
                .count(),
            0
        );
    }
    #[test]
    fn recovery_deleted_media_replay_checks_identity_rows_and_live_blob_authentication() {
        for fault in [0, 1, 2, 3, 4] {
            let (directory, _path, mut spool) = fixture();
            let input = input();
            let receipt = spool
                .save_attachment_capture(CaptureEnvelopeKind::Screenshot, None, input)
                .expect("standalone image");
            let archive = directory.path().join("replay.ccra");
            spool
                .export_recovery_archive(&archive, "synthetic test password")
                .expect("export");
            if fault != 3 {
                spool
                    .delete_capture(&receipt.capture_id)
                    .expect("delete media");
            } else {
                let name: String = spool
                    .connection
                    .query_row("SELECT storage_name FROM capture_attachments", [], |row| {
                        row.get(0)
                    })
                    .expect("blob");
                remove_blob(&spool.attachment_root, &name).expect("unreadable live media fixture");
            }
            match fault {
                1 => {
                    spool
                        .connection
                        .execute(
                            "UPDATE capture_attachments SET sha256 = ?1",
                            ["00".repeat(32)],
                        )
                        .expect("alter row");
                }
                2 => {
                    spool
                        .connection
                        .execute("DELETE FROM capture_attachments", [])
                        .expect("missing row");
                }
                4 => {
                    spool
                        .connection
                        .execute("UPDATE capture_attachments SET state = 'ready'", [])
                        .expect("unacknowledged fixture");
                }
                _ => {}
            }
            let result = spool.import_recovery_archive(&archive, "synthetic test password");
            if fault == 0 {
                assert_eq!(result.expect("exact tombstone replay"), (0, 1));
                assert!(spool.get_capture(&receipt.capture_id).is_err());
                assert_eq!(counts(&spool), (0, 0));
                assert_eq!(
                    fs::read_dir(spool.attachment_root.join("blobs"))
                        .expect("blobs")
                        .count(),
                    0
                );
            } else {
                assert!(result.is_err(), "fault {fault} must remain rejected");
            }
        }
    }

    #[test]
    fn draft_screenshot_changes_keep_title_destination_and_commit_them() {
        let (_directory, _path, mut spool) = fixture();
        spool
            .set_client_name(Some("Synthetic screenshot laptop".into()))
            .expect("client name");
        let initial = spool.load_ordinary_draft().expect("draft");
        let updated = spool
            .update_ordinary_draft(
                &initial.draft_id,
                0,
                "Synthetic caption",
                None,
                Some("Screenshot title".into()),
                Some(crate::capture::CaptureDestinationKind::Task),
                None,
            )
            .expect("metadata");
        let staged = stage(&mut spool, &updated);
        assert_eq!(staged.title.as_deref(), Some("Screenshot title"));
        assert_eq!(
            staged.destination,
            Some(crate::capture::CaptureDestinationKind::Task)
        );
        let removed = spool
            .remove_ordinary_draft_screenshot(&staged.draft_id, staged.revision)
            .expect("remove image");
        assert_eq!(removed.title.as_deref(), Some("Screenshot title"));
        assert_eq!(
            removed.destination,
            Some(crate::capture::CaptureDestinationKind::Task)
        );
        let restaged = stage(&mut spool, &removed);
        let committed = spool
            .commit_ordinary_draft(&restaged.draft_id, restaged.revision)
            .expect("commit titled screenshot task");
        assert_eq!(committed.draft.title, None);
        assert_eq!(committed.draft.destination, None);
        let capture = spool
            .get_capture(&restaged.draft_id)
            .expect("committed capture");
        assert_eq!(capture.text, "Synthetic caption");
        assert_eq!(capture.title.as_deref(), Some("Screenshot title"));
        assert_eq!(
            capture.destination,
            Some(crate::capture::CaptureDestinationKind::Task)
        );
        assert_eq!(
            capture.client_name.as_deref(),
            Some("Synthetic screenshot laptop")
        );
        assert!(capture.attachment_capture.is_some());
    }

    #[test]
    fn screenshot_task_accepts_a_title_alone_and_refuses_no_name() {
        let (_directory, _path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("draft");
        let titled = spool
            .update_ordinary_draft(
                &initial.draft_id,
                0,
                "",
                None,
                Some("Broken page".into()),
                Some(crate::capture::CaptureDestinationKind::Task),
                None,
            )
            .expect("title-only task draft");
        let staged = stage(&mut spool, &titled);
        let committed = spool
            .commit_ordinary_draft(&staged.draft_id, staged.revision)
            .expect("title names the screenshot task");
        let capture = spool
            .get_capture(&committed.receipt.capture_id)
            .expect("capture");
        assert!(capture.text.is_empty());
        assert_eq!(capture.title.as_deref(), Some("Broken page"));
        assert_eq!(
            capture.destination,
            Some(crate::capture::CaptureDestinationKind::Task)
        );

        let nameless = spool
            .update_ordinary_draft(
                &committed.draft.draft_id,
                0,
                "",
                None,
                None,
                Some(crate::capture::CaptureDestinationKind::Task),
                None,
            )
            .expect("nameless task draft can be written");
        let staged = stage(&mut spool, &nameless);
        let before = spool.load_ordinary_draft().expect("draft");
        assert!(matches!(
            spool.commit_ordinary_draft(&staged.draft_id, staged.revision),
            Err(CaptureError::TaskNameRequired)
        ));
        assert_eq!(spool.load_ordinary_draft().expect("retained"), before);
        assert_eq!(counts(&spool), (2, 1));
    }

    #[test]
    fn screenshot_changes_keep_markdown_and_commit_with_text_or_blank_text() {
        let (_directory, _path, mut spool) = fixture();
        let initial = spool.load_ordinary_draft().expect("draft");
        let marked = spool
            .update_ordinary_draft(
                &initial.draft_id,
                0,
                "**Order** the chairs",
                None,
                None,
                None,
                Some(crate::capture::CaptureContentFormat::Markdown),
            )
            .expect("Markdown draft");
        let staged = stage(&mut spool, &marked);
        assert_eq!(
            staged.content_format,
            Some(crate::capture::CaptureContentFormat::Markdown)
        );
        let removed = spool
            .remove_ordinary_draft_screenshot(&staged.draft_id, staged.revision)
            .expect("remove image");
        assert_eq!(
            removed.content_format,
            Some(crate::capture::CaptureContentFormat::Markdown)
        );
        let restaged = stage(&mut spool, &removed);
        assert_eq!(
            restaged.content_format,
            Some(crate::capture::CaptureContentFormat::Markdown)
        );
        let committed = spool
            .commit_ordinary_draft(&restaged.draft_id, restaged.revision)
            .expect("commit Markdown screenshot");
        assert_eq!(committed.draft.content_format, None);
        let capture = spool
            .get_capture(&committed.receipt.capture_id)
            .expect("capture");
        assert_eq!(capture.text, "**Order** the chairs");
        assert_eq!(
            capture.content_format,
            Some(crate::capture::CaptureContentFormat::Markdown)
        );
        assert!(capture.attachment_capture.is_some());

        let titled = spool
            .update_ordinary_draft(
                &committed.draft.draft_id,
                0,
                "",
                None,
                Some("Only a screenshot title".into()),
                None,
                Some(crate::capture::CaptureContentFormat::Markdown),
            )
            .expect("blank draft keeps its mark");
        assert_eq!(
            titled.content_format,
            Some(crate::capture::CaptureContentFormat::Markdown)
        );
        let staged = stage(&mut spool, &titled);
        assert_eq!(
            staged.content_format,
            Some(crate::capture::CaptureContentFormat::Markdown),
            "staging the screenshot keeps the draft mark"
        );
        let committed = spool
            .commit_ordinary_draft(&staged.draft_id, staged.revision)
            .expect("title-only screenshot commits");
        let capture = spool
            .get_capture(&committed.receipt.capture_id)
            .expect("capture");
        assert_eq!(capture.text, "");
        assert_eq!(capture.title.as_deref(), Some("Only a screenshot title"));
        assert_eq!(capture.content_format, None);
    }
}
