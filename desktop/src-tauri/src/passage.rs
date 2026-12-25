//! A selected passage saved as a note of its own, without opening the panel.
//! It is stored before anything is shown. Only its delivery waits a moment, so
//! that Undo can still take it back and Comment can move it into the draft.

use super::*;

/// Longer than the toolbar offers Undo. If Capture stops in between, delivery
/// starts by itself once this has passed.
const HOLD_MS: i64 = 2 * 60 * 1000;

impl<K: KeyProvider> Spool<K> {
    pub fn save_passage(
        &mut self,
        passage: &str,
        source: Option<SourceObservationCapture>,
    ) -> Result<CaptureReceipt> {
        // The structured source names the origin, so the text does not repeat it.
        let text = Zeroizing::new(crate::selection_quote::quoted(passage));
        let envelope = Zeroizing::new(match ordinary_draft::with_passage(source, passage)? {
            Some(source) => encode_source_observation_capture(&text, source)?,
            None => encode_text_capture(&text)?,
        });
        let envelope = Zeroizing::new(self.add_client_name_to_capture(&envelope)?);
        let capture_id = Uuid::now_v7().to_string();
        let idempotency_key = format!("compass:{capture_id}");
        let created_at_ms = now_ms()?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        insert_new_capture(
            &transaction,
            &self.key,
            &self.device_id,
            &capture_id,
            &idempotency_key,
            created_at_ms,
            &envelope,
        )?;
        transaction
            .execute(
                "UPDATE capture_destinations SET next_retry_at_ms = ?1
                 WHERE capture_id = ?2 AND state = 'queued'",
                params![created_at_ms.saturating_add(HOLD_MS), capture_id],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        Ok(CaptureReceipt {
            capture_id,
            created_at_ms,
            delivery_state: DeliveryState::Pending,
            idempotency_key,
        })
    }

    /// Let delivery have it now. A passage that is already on its way, or that
    /// waits to be sent again after a failure, keeps its own schedule.
    pub fn release_passage(&mut self, capture_id: &str) -> Result<()> {
        validate_capture_id(capture_id)?;
        self.connection
            .execute(
                "UPDATE capture_destinations SET next_retry_at_ms = NULL
                 WHERE capture_id = ?1 AND state = 'queued' AND error_code IS NULL",
                [capture_id],
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        Ok(())
    }

    /// Delete a passage that has not left this computer. Once delivery has
    /// started, deleting the local copy would only hide the note, not undo it.
    pub fn undo_passage(&mut self, capture_id: &str) -> Result<()> {
        self.require_undelivered(capture_id)?;
        self.delete_capture(capture_id).map(|_| ())
    }

    /// Move a passage that has not left this computer into the open draft, to
    /// be saved from there together with a comment.
    pub fn move_passage_to_draft(
        &mut self,
        capture_id: &str,
        draft_id: &str,
        expected_revision: u64,
        passage: &str,
        source: Option<SourceObservationCapture>,
    ) -> Result<OrdinaryDraft> {
        self.require_undelivered(capture_id)?;
        // The draft holds it before the note goes: a failure in between leaves
        // the passage twice, never nowhere.
        let draft =
            self.stage_selection_in_ordinary_draft(draft_id, expected_revision, passage, source)?;
        self.delete_capture(capture_id)?;
        Ok(draft)
    }

    fn require_undelivered(&self, capture_id: &str) -> Result<()> {
        validate_capture_id(capture_id)?;
        let state: Option<String> = self
            .connection
            .query_row(
                "SELECT d.state FROM capture_destinations AS d JOIN captures AS c USING (capture_id)
                 WHERE c.capture_id = ?1 AND c.device_id = ?2 AND c.deleted_at_ms IS NULL",
                params![capture_id, self.device_id],
                |row| row.get(0),
            )
            .optional()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        match state.as_deref() {
            Some("queued" | "protected_local") => Ok(()),
            Some(_) => Err(CaptureError::CaptureDeliveryInProgress),
            None => Err(CaptureError::CaptureNotFound),
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::key_store::TestKeyProvider;

    fn spool() -> (tempfile::TempDir, Spool<TestKeyProvider>) {
        let directory = tempfile::tempdir().expect("temporary directory");
        let path = directory.path().join("state").join("passages.sqlite3");
        let spool = Spool::open(&path, TestKeyProvider::new([41; 32])).expect("open spool");
        (directory, spool)
    }

    fn connected() -> (tempfile::TempDir, Spool<TestKeyProvider>) {
        let (directory, mut spool) = spool();
        let profile = spool
            .save_connection_profile(
                "https://example.invalid/wp-json/pandatask/v1/",
                7,
                "synthetic-user",
            )
            .expect("profile");
        spool
            .select_connection_profile(Some(&profile.profile_id))
            .expect("active profile");
        (directory, spool)
    }

    fn article() -> SourceObservationCapture {
        SourceObservationCapture::desktop_accessibility_selection(
            SourceCaptureAction::Save,
            1_786_000_000_123,
            Some("Firefox".into()),
            None,
        )
        .with_document_context(
            Some("A public article".into()),
            Some("https://example.test/article".into()),
        )
    }

    fn rest_until(spool: &Spool<TestKeyProvider>, capture_id: &str) -> Option<i64> {
        spool
            .connection
            .query_row(
                "SELECT next_retry_at_ms FROM capture_destinations WHERE capture_id = ?1",
                [capture_id],
                |row| row.get(0),
            )
            .expect("destination")
    }

    #[test]
    fn a_passage_is_a_quotation_whose_origin_stays_in_its_source() {
        let (_directory, mut spool) = spool();
        let receipt = spool
            .save_passage("One.\nTwo.", Some(article()))
            .expect("save");
        let stored = spool.get_capture(&receipt.capture_id).expect("read");
        assert_eq!(stored.text, "“One.\nTwo.”");
        let source = stored.source_observation.expect("source");
        assert_eq!(
            source.source.url.as_deref(),
            Some("https://example.test/article")
        );
        assert_eq!(source.source.quote.expect("quote").exact, "One.\nTwo.");
    }

    #[test]
    fn delivery_waits_for_the_passage_to_be_released() {
        let (_directory, mut spool) = connected();
        let receipt = spool.save_passage("Passage", None).expect("save");
        assert_eq!(
            rest_until(&spool, &receipt.capture_id),
            Some(receipt.created_at_ms + HOLD_MS)
        );
        assert!(spool.claim_capture_delivery().expect("claim").is_none());

        spool.release_passage(&receipt.capture_id).expect("release");
        let claimed = spool.claim_capture_delivery().expect("claim").expect("due");
        assert_eq!(claimed.capture.receipt.capture_id, receipt.capture_id);
    }

    #[test]
    fn a_passage_can_be_taken_back_only_before_delivery_starts() {
        let (_directory, mut spool) = connected();
        let first = spool.save_passage("First", None).expect("save").capture_id;
        spool.undo_passage(&first).expect("undo");
        assert!(matches!(
            spool.undo_passage(&first),
            Err(CaptureError::CaptureNotFound)
        ));

        let second = spool.save_passage("Second", None).expect("save").capture_id;
        spool.release_passage(&second).expect("release");
        assert!(spool.claim_capture_delivery().expect("claim").is_some());
        assert!(matches!(
            spool.undo_passage(&second),
            Err(CaptureError::CaptureDeliveryInProgress)
        ));
        let draft = spool.load_ordinary_draft().expect("draft");
        assert!(matches!(
            spool.move_passage_to_draft(&second, &draft.draft_id, draft.revision, "Second", None),
            Err(CaptureError::CaptureDeliveryInProgress)
        ));
        assert_eq!(spool.load_ordinary_draft().expect("draft").text, "");
    }

    #[test]
    fn a_comment_moves_the_passage_into_the_draft() {
        let (_directory, mut spool) = spool();
        let kept = spool
            .save_passage("Passage", Some(article()))
            .expect("save")
            .capture_id;
        let draft = spool.load_ordinary_draft().expect("draft");
        let draft = spool
            .move_passage_to_draft(
                &kept,
                &draft.draft_id,
                draft.revision,
                "Passage",
                Some(article()),
            )
            .expect("move");
        assert!(draft.text.starts_with("“Passage”"));
        assert!(draft.selection_source.is_some());
        assert!(matches!(
            spool.get_capture(&kept),
            Err(CaptureError::CaptureNotFound)
        ));
    }

    #[test]
    fn a_draft_changed_elsewhere_leaves_the_passage_saved() {
        let (_directory, mut spool) = spool();
        let kept = spool
            .save_passage("Passage", None)
            .expect("save")
            .capture_id;
        let draft = spool.load_ordinary_draft().expect("draft");
        assert!(matches!(
            spool.move_passage_to_draft(
                &kept,
                &draft.draft_id,
                draft.revision + 1,
                "Passage",
                None
            ),
            Err(CaptureError::DraftConflict)
        ));
        assert_eq!(spool.get_capture(&kept).expect("kept").text, "“Passage”");
    }
}
