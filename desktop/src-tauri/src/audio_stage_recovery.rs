use super::*;

/// Only this path may turn an unmarked stream into an interrupted recording.
/// The header selects the AAD; it never authenticates a recording by itself.
fn recover_prefix(path: &Path, key: &EncryptionKey, recording_id: &str) -> Result<FinishedStaging> {
    validate_private_regular_file(path)?;
    let mut file = open_private_readonly(path)?;
    let mut header = [0_u8; STAGING_HEADER_LEN];
    file.read_exact(&mut header)
        .map_err(|_| CaptureError::UnreadableCapture)?;
    if &header[..4] != STAGING_MAGIC || header[4] != STAGING_VERSION || header[9..] != [1, 16] {
        return Err(CaptureError::UnreadableCapture);
    }
    let rate = u32::from_be_bytes(
        header[5..9]
            .try_into()
            .map_err(|_| CaptureError::UnreadableCapture)?,
    );
    validate_stage_rate(rate)?;
    let limit = max_pcm_samples(rate)?;
    let cipher = XChaCha20Poly1305::new(key.as_bytes().into());
    let mut samples = 0_u64;
    let mut chunks = 0_u64;
    loop {
        let mut nonce = [0_u8; 24];
        if file.read_exact(&mut nonce).is_err() {
            break;
        }
        let mut length = [0_u8; 4];
        if file.read_exact(&mut length).is_err() {
            break;
        }
        let length = u32::from_be_bytes(length) as usize;
        if !(STAGING_TAG_BYTES + 2..=STAGING_CHUNK_BYTES + STAGING_TAG_BYTES).contains(&length) {
            break;
        }
        let mut ciphertext = vec![0_u8; length];
        if file.read_exact(&mut ciphertext).is_err() {
            break;
        }
        let aad = stage_aad(recording_id, rate, chunks);
        let nonce =
            XNonce::try_from(nonce.as_slice()).map_err(|_| CaptureError::UnreadableCapture)?;
        let Ok(plaintext) = cipher.decrypt(
            &nonce,
            Payload {
                msg: &ciphertext,
                aad: &aad,
            },
        ) else {
            break;
        };
        let plaintext = Zeroizing::new(plaintext);
        if plaintext.is_empty() || plaintext.len() % 2 != 0 {
            break;
        }
        let count = (plaintext.len() / 2) as u64;
        let Some(next_samples) = samples.checked_add(count).filter(|value| *value <= limit) else {
            break;
        };
        samples = next_samples;
        chunks += 1;
        if samples == limit {
            break;
        }
    }
    validate_stage_counts(rate, samples, chunks)?;
    // The original stream and every unreadable/truncated tail byte remain in
    // place. The authenticated sidecar is the sole permission to stop early.
    file.sync_all()
        .map_err(|_| CaptureError::StorageUnavailable)?;
    let metadata_path =
        write_finalized_metadata(path, key, recording_id, rate, samples, chunks, true)?;
    Ok(FinishedStaging {
        path: path.to_path_buf(),
        metadata_path,
        key: Zeroizing::new(*key.as_bytes()),
        recording_id: recording_id.to_owned(),
        sample_rate_hz: rate,
        sample_count: samples,
        chunk_count: chunks,
        interrupted: true,
    })
}

fn quarantine(root: &Path, paths: &[PathBuf]) -> Result<()> {
    let quarantine = root.join(".quarantine");
    ensure_private_directory(&quarantine)?;
    let destination = quarantine.join(uuid::Uuid::now_v7().to_string());
    ensure_private_directory(&destination)?;
    for path in paths {
        match fs::symlink_metadata(path) {
            Ok(_) => {
                let name = path.file_name().ok_or(CaptureError::StorageUnavailable)?;
                fs::rename(path, destination.join(name))
                    .map_err(|_| CaptureError::StorageUnavailable)?;
            }
            Err(error) if error.kind() == io::ErrorKind::NotFound => {}
            Err(_) => return Err(CaptureError::StorageUnavailable),
        }
    }
    sync_private_directory(&destination)?;
    sync_private_directory(&quarantine)?;
    sync_private_directory(root)
}

pub(super) fn load_finalized_stages(
    root: &Path,
    key: &EncryptionKey,
) -> Result<(Vec<FinishedStaging>, AudioRecoveryReport)> {
    ensure_private_directory(root)?;
    let mut paths = Vec::new();
    for entry in fs::read_dir(root).map_err(|_| CaptureError::StorageUnavailable)? {
        paths.push(entry.map_err(|_| CaptureError::StorageUnavailable)?.path());
    }
    paths.sort();
    let mut stages = Vec::new();
    let mut markers = std::collections::BTreeSet::new();
    let mut report = AudioRecoveryReport::default();
    for path in &paths {
        if path.file_name().is_some_and(|name| name == ".quarantine") {
            continue;
        }
        let name = path
            .file_name()
            .and_then(|name| name.to_str())
            .unwrap_or("");
        if name.ends_with(".ccar") {
            stages.push(path.clone());
        } else if name.ends_with(".ccar.final") {
            markers.insert(path.clone());
        } else {
            // Interrupted marker publication and unparseable artifacts are
            // retained too. Quarantine failures never authorize deletion.
            report.unreadable_count = report.unreadable_count.saturating_add(1);
            let _ = quarantine(root, std::slice::from_ref(path));
        }
    }
    let mut finalized = Vec::new();
    for path in stages {
        let marker = finalized_metadata_path(&path)?;
        let marked = markers.remove(&marker);
        let result = stage_recording_id(&path).and_then(|id| {
            if marked {
                // Invalid finalization markers cannot be reinterpreted as
                // unfinished audio, even when some chunks would authenticate.
                load_finalized_metadata(&path, key, &id)
            } else {
                recover_prefix(&path, key, &id)
            }
        });
        match result {
            Ok(stage) => finalized.push(stage),
            Err(_) => {
                report.unreadable_count = report.unreadable_count.saturating_add(1);
                let _ = quarantine(root, &[path, marker]);
            }
        }
    }
    for marker in markers {
        report.unreadable_count = report.unreadable_count.saturating_add(1);
        let _ = quarantine(root, &[marker]);
    }
    finalized.sort_by(|left, right| left.recording_id.cmp(&right.recording_id));
    Ok((finalized, report))
}

/// Starting a new recording never owns a previous encrypted recording. Startup
/// recovery must first authenticate it or move it into protected quarantine.
pub(super) fn cleanup_unfinalized_staging(root: &Path) -> Result<()> {
    ensure_private_directory(root)?;
    for entry in fs::read_dir(root).map_err(|_| CaptureError::StorageUnavailable)? {
        let entry = entry.map_err(|_| CaptureError::StorageUnavailable)?;
        if entry.file_name() != ".quarantine" {
            return Err(CaptureError::AudioRecordingInProgress);
        }
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::key_store::TestKeyProvider;

    const ID: &str = "01993a2c-0d40-7000-9000-000000000401";

    fn key() -> EncryptionKey {
        EncryptionKey::from_bytes(&[7; 32]).expect("synthetic key")
    }

    fn raw_stage(root: &Path, id: &str, chunks: &[&[i16]]) -> PathBuf {
        let mut stage = AudioStageWriter::create(root, &key(), id, 16_000).expect("stage");
        for chunk in chunks {
            stage.write_samples(chunk).expect("chunk");
        }
        let path = stage.path.clone();
        drop(stage);
        path
    }

    fn wav(stage: &FinishedStaging) -> Vec<u8> {
        let mut bytes = Vec::new();
        stage
            .reader()
            .expect("reader")
            .read_to_end(&mut bytes)
            .expect("WAV");
        bytes
    }

    fn quarantine_bytes(root: &Path) -> Vec<Vec<u8>> {
        let mut bytes = Vec::new();
        for directory in fs::read_dir(root.join(".quarantine")).expect("quarantine") {
            for entry in fs::read_dir(directory.expect("entry").path()).expect("retained record") {
                bytes.push(fs::read(entry.expect("artifact").path()).expect("retained bytes"));
            }
        }
        bytes
    }

    #[test]
    fn every_truncated_nonce_length_cipher_and_tag_retains_authenticated_prefix_and_tail() {
        // Two valid chunks followed by every possible partial third record.
        let fixture = tempfile::tempdir().expect("fixture");
        let fixture_path = raw_stage(fixture.path(), ID, &[&[1, 2], &[3, 4], &[5, 6]]);
        let complete = fs::read(fixture_path).expect("fixture bytes");
        let record_bytes = 24 + 4 + STAGING_TAG_BYTES + 4;
        let prefix_end = STAGING_HEADER_LEN + 2 * record_bytes;
        for tail_len in 0..record_bytes {
            let directory = tempfile::tempdir().expect("directory");
            let path = raw_stage(directory.path(), ID, &[&[1]]);
            let retained = &complete[..prefix_end + tail_len];
            fs::write(&path, retained).expect("partial tail");
            let (stages, report) =
                load_finalized_stages(directory.path(), &key()).expect("recover");
            assert_eq!(report.unreadable_count, 0);
            assert_eq!(stages.len(), 1);
            let stage = &stages[0];
            assert_eq!((stage.sample_count, stage.chunk_count), (4, 2));
            assert!(stage.interrupted);
            assert_eq!(&wav(stage)[44..], &[1, 0, 2, 0, 3, 0, 4, 0]);
            assert_eq!(fs::read(&path).expect("original preserved"), retained);
            let (reopened, _) = load_finalized_stages(directory.path(), &key()).expect("restart");
            assert!(reopened[0].interrupted);
            assert_eq!(wav(&reopened[0]), wav(stage));
            assert_eq!(fs::read(&path).expect("tail after restart"), retained);
            stage.remove().expect("explicit discard");
            assert!(!path.exists());
            assert!(!stage.metadata_path.exists());
        }
    }

    #[test]
    fn invalid_first_chunk_is_quarantined_and_later_chunks_are_never_accepted() {
        for corrupt_first in [true, false] {
            let directory = tempfile::tempdir().expect("directory");
            let path = raw_stage(directory.path(), ID, &[&[1, 2], &[3, 4], &[5, 6]]);
            let mut bytes = fs::read(&path).expect("bytes");
            let record_bytes = 24 + 4 + STAGING_TAG_BYTES + 4;
            let index = if corrupt_first { 0 } else { 1 };
            bytes[STAGING_HEADER_LEN + index * record_bytes + 28] ^= 1;
            fs::write(&path, &bytes).expect("corrupt selected chunk");
            let (stages, report) = load_finalized_stages(directory.path(), &key()).expect("scan");
            if corrupt_first {
                assert!(stages.is_empty());
                assert_eq!(report.unreadable_count, 1);
                assert!(quarantine_bytes(directory.path()).contains(&bytes));
            } else {
                assert_eq!(stages.len(), 1);
                assert_eq!((stages[0].sample_count, stages[0].chunk_count), (2, 1));
                assert_eq!(&wav(&stages[0])[44..], &[1, 0, 2, 0]);
                assert_eq!(fs::read(&path).expect("tail retained"), bytes);
            }
        }
    }

    #[test]
    fn wrong_key_wrong_identity_header_only_and_oversized_length_never_publish_a_marker() {
        for mode in 0..4 {
            let directory = tempfile::tempdir().expect("directory");
            let mut path = raw_stage(directory.path(), ID, &[&[1, 2]]);
            let mut bytes = fs::read(&path).expect("bytes");
            let mut scan_key = key();
            match mode {
                0 => scan_key = EncryptionKey::from_bytes(&[8; 32]).expect("wrong key"),
                1 => {
                    let renamed = directory
                        .path()
                        .join("01993a2c-0d40-7000-9000-000000000402.ccar");
                    fs::rename(&path, &renamed).expect("wrong AAD identity");
                    path = renamed;
                }
                2 => bytes.truncate(STAGING_HEADER_LEN),
                3 => bytes[STAGING_HEADER_LEN + 24..STAGING_HEADER_LEN + 28]
                    .copy_from_slice(&(STAGING_CHUNK_BYTES as u32 + 17).to_be_bytes()),
                _ => unreachable!(),
            }
            fs::write(&path, &bytes).expect("fixture bytes");
            let (stages, report) =
                load_finalized_stages(directory.path(), &scan_key).expect("fail per record");
            assert!(stages.is_empty());
            assert_eq!(report.unreadable_count, 1);
            assert!(
                !finalized_metadata_path(&path)
                    .expect("marker path")
                    .exists()
            );
            assert_eq!(quarantine_bytes(directory.path()), vec![bytes]);
            let (stages, report) =
                load_finalized_stages(directory.path(), &key()).expect("quarantine skipped");
            assert!(stages.is_empty());
            assert_eq!(report.unreadable_count, 0);
            cleanup_unfinalized_staging(directory.path())
                .expect("quarantine does not block new captures");
        }
    }

    fn write_v1_marker(stage: &FinishedStaging) {
        let mut plaintext = Zeroizing::new(Vec::new());
        plaintext.extend_from_slice(&stage.sample_rate_hz.to_be_bytes());
        plaintext.extend_from_slice(&stage.sample_count.to_be_bytes());
        plaintext.extend_from_slice(&stage.chunk_count.to_be_bytes());
        let nonce = [9_u8; 24];
        let cipher = XChaCha20Poly1305::new(key().as_bytes().into());
        let aad = finalized_state_aad(&stage.recording_id, FINALIZED_VERSION);
        let ciphertext = cipher
            .encrypt(
                &XNonce::try_from(nonce.as_slice()).expect("nonce"),
                Payload {
                    msg: &plaintext,
                    aad: &aad,
                },
            )
            .expect("legacy ciphertext");
        let mut bytes = Vec::new();
        bytes.extend_from_slice(FINALIZED_MAGIC);
        bytes.push(FINALIZED_VERSION);
        bytes.extend_from_slice(&nonce);
        bytes.extend_from_slice(&(ciphertext.len() as u32).to_be_bytes());
        bytes.extend_from_slice(&ciphertext);
        assert_eq!(bytes.len(), FINALIZED_METADATA_LEN);
        fs::write(&stage.metadata_path, bytes).expect("legacy marker");
    }

    #[test]
    fn legacy_v1_and_regular_v2_require_exact_eof_and_invalid_markers_are_quarantined() {
        for legacy in [true, false] {
            let directory = tempfile::tempdir().expect("directory");
            let mut writer =
                AudioStageWriter::create(directory.path(), &key(), ID, 16_000).expect("stage");
            writer.write_samples(&[1, 2]).expect("samples");
            let stage = writer.finish().expect("finish");
            if legacy {
                write_v1_marker(&stage);
            }
            let loaded =
                load_finalized_metadata(&stage.path, &key(), ID).expect("valid exact stage");
            assert!(!loaded.interrupted);
            let mut original = fs::read(&stage.path).expect("stage");
            original.push(0);
            fs::write(&stage.path, &original).expect("trailing byte");
            assert!(load_finalized_metadata(&stage.path, &key(), ID).is_err());
            let (stages, report) = load_finalized_stages(directory.path(), &key()).expect("scan");
            assert!(stages.is_empty());
            assert_eq!(report.unreadable_count, 1);
            assert!(quarantine_bytes(directory.path()).contains(&original));
        }
        let directory = tempfile::tempdir().expect("directory");
        let path = raw_stage(directory.path(), ID, &[&[1, 2]]);
        let (stages, _) = load_finalized_stages(directory.path(), &key()).expect("prefix");
        let mut marker = fs::read(&stages[0].metadata_path).expect("marker");
        assert_eq!(marker[4], 2);
        *marker.last_mut().expect("tag") ^= 1;
        fs::write(&stages[0].metadata_path, &marker).expect("tamper marker");
        let original = fs::read(&path).expect("stream");
        let (stages, report) =
            load_finalized_stages(directory.path(), &key()).expect("scan bad marker");
        assert!(stages.is_empty());
        assert_eq!(report.unreadable_count, 1);
        let retained = quarantine_bytes(directory.path());
        assert!(retained.contains(&marker));
        assert!(retained.contains(&original));
    }

    #[test]
    fn one_second_worker_checkpoints_and_sample_rate_duration_size_limits_are_enforced() {
        let directory = tempfile::tempdir().expect("directory");
        let mut stage = AudioStageWriter::create(directory.path(), &key(), ID, 16).expect("stage");
        stage.write_samples(&[1; 40]).expect("split checkpoints");
        assert_eq!(stage.checkpoint_syncs, 2);
        assert_eq!(stage.samples_since_sync, 8);
        assert_eq!(stage.next_chunk, 3);
        assert!(validate_stage_rate(0).is_err());
        assert!(validate_stage_rate(500_001).is_err());
        assert!(validate_stage_counts(16, 16 * 300 + 1, 1).is_err());
        assert!(
            validate_stage_counts(500_000, (MAX_WAV_BYTES - WAV_HEADER_BYTES) / 2 + 1, 1).is_err()
        );
        assert!(validate_stage_counts(16_000, 1, 2).is_err());
        assert!(stage.write_samples(&[1; 4_800]).is_err());
    }

    #[test]
    fn prefix_scan_stops_at_duration_bound_without_rewriting_excess_authenticated_audio() {
        let directory = tempfile::tempdir().expect("directory");
        let mut writer = AudioStageWriter::create(directory.path(), &key(), ID, 1).expect("stage");
        // Deliberately bypass writer limits to model externally corrupted or
        // historical input; both chunks authenticate under their original AAD.
        writer.write_chunk(&[1; 300]).expect("bounded prefix");
        writer.write_chunk(&[2]).expect("excess chunk");
        let path = writer.path.clone();
        drop(writer);
        let original = fs::read(&path).expect("original bytes");
        let (stages, _) = load_finalized_stages(directory.path(), &key()).expect("bounded scan");
        assert_eq!(stages.len(), 1);
        assert_eq!((stages[0].sample_count, stages[0].chunk_count), (300, 1));
        assert_eq!(wav(&stages[0]).len(), 644);
        assert_eq!(fs::read(path).expect("excess audio retained"), original);
    }

    #[test]
    fn discard_promotes_the_next_recovery_without_deleting_it() {
        let directory = tempfile::tempdir().expect("directory");
        let spool_path = directory.path().join("state").join("spool.sqlite3");
        let mut spool = Spool::open(&spool_path, TestKeyProvider::new([7; 32])).expect("spool");
        let parent = spool_path.parent().expect("parent");
        let root = staging_root(parent);
        let first = raw_stage(&root, ID, &[&[1]]);
        let next = raw_stage(&root, "01993a2c-0d40-7000-9000-000000000405", &[&[2]]);
        let recorder = AudioRecorder::default();
        let report = recorder
            .recover_finalized(parent, &key(), &mut spool)
            .expect("recover queue");
        assert_eq!(report.recovered_count, 2);
        recorder.cancel().expect("discard first");
        assert!(!first.exists());
        assert!(next.exists());
        assert!(recorder.recording.lock().expect("next state").is_some());
        assert!(
            recorder
                .recovery_queue
                .lock()
                .expect("queue promoted")
                .is_empty()
        );
        recorder.cancel().expect("discard next");
        assert!(!next.exists());
    }

    #[test]
    fn valid_recoveries_are_ordered_bad_record_does_not_block_and_save_promotes_next() {
        let directory = tempfile::tempdir().expect("directory");
        let spool_path = directory.path().join("state").join("spool.sqlite3");
        let mut spool =
            Spool::open(&spool_path, TestKeyProvider::new([7; 32])).expect("isolated spool");
        let parent = spool_path.parent().expect("parent");
        let root = staging_root(parent);
        let later_id = "01993a2c-0d40-7000-9000-000000000403";
        let bad_id = "01993a2c-0d40-7000-9000-000000000404";
        let mut later = AudioStageWriter::create(&root, &key(), later_id, 16_000).expect("later");
        later.write_samples(&[9]).expect("later samples");
        let later = later.finish().expect("later finalized");
        let first_path = raw_stage(&root, ID, &[&[1, 2], &[3, 4]]);
        OpenOptions::new()
            .append(true)
            .open(&first_path)
            .expect("append tail")
            .write_all(&[1, 2, 3])
            .expect("partial nonce");
        let first_bytes = fs::read(&first_path).expect("retained source");
        let bad_path = raw_stage(&root, bad_id, &[]);
        let recorder = AudioRecorder::default();
        let report = recorder
            .recover_finalized(parent, &key(), &mut spool)
            .expect("all records independent");
        assert_eq!(
            report,
            AudioRecoveryReport {
                recovered_count: 2,
                interrupted_count: 1,
                unreadable_count: 1
            }
        );
        assert!(
            recorder
                .current_recording_interrupted()
                .expect("interrupted state")
        );
        assert_eq!(
            fs::read(&first_path).expect("tail before explicit save"),
            first_bytes
        );
        assert!(!bad_path.exists());
        assert_eq!(recorder.recovery_queue.lock().expect("queue").len(), 1);
        let receipt = recorder
            .stop_and_save(&mut spool)
            .expect("save authenticated prefix");
        assert!(!first_path.exists());
        assert!(
            !recorder
                .current_recording_interrupted()
                .expect("next is regular")
        );
        let capture = spool
            .get_capture(&receipt.capture_id)
            .expect("durable capture");
        let attachments = capture
            .attachment_capture
            .expect("voice envelope")
            .attachments;
        assert_eq!(attachments[0].attachment_id, ID);
        assert_eq!(attachments[0].expected_size, 52);
        assert!(later.path.exists());
        recorder
            .cancel()
            .expect("explicit discard promotes to idle");
        assert!(!later.path.exists());
        assert!(recorder.recording.lock().expect("recording").is_none());
        assert!(recorder.recovery_queue.lock().expect("queue").is_empty());
    }

    #[test]
    fn pending_unmarked_stream_is_preserved_and_blocks_start_cleanup() {
        let directory = tempfile::tempdir().expect("directory");
        let path = raw_stage(directory.path(), ID, &[&[1, 2]]);
        let before = fs::read(&path).expect("before");
        assert_eq!(
            cleanup_unfinalized_staging(directory.path()),
            Err(CaptureError::AudioRecordingInProgress)
        );
        assert_eq!(fs::read(path).expect("after"), before);
    }
}
