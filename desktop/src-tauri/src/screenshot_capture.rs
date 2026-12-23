//! Screenshot validation and encrypted publication through one native descriptor.
//!
//! The desktop Linux overlay supplies a sealed anonymous PNG descriptor. Legacy
//! portal-path callers retain no-follow opening. Both paths validate and hash
//! through one bounded descriptor before streaming into the encrypted spool.
//! No pathname or screenshot bytes cross the webview IPC boundary.

use std::{
    fs::{File, OpenOptions},
    io::{BufReader, Cursor, Read, Seek, SeekFrom},
    path::Path,
};

use serde::Serialize;
use sha2::{Digest, Sha256};
use zeroize::Zeroizing;

#[cfg(unix)]
use std::os::unix::fs::OpenOptionsExt;

use crate::{
    capture::{AttachmentDescriptor, AttachmentDimensions, AttachmentRole, CaptureEnvelopeKind},
    error::{CaptureError, Result},
    key_store::KeyProvider,
    spool::{AnnotationIntentMode, AttachmentCaptureSaveOutcome, AttachmentInput, Spool},
};

const PNG_HEADER_BYTES: usize = 24;
const PNG_IEND_CHUNK: &[u8; 12] = b"\0\0\0\0IEND\xaeB`\x82";
pub(crate) const MAX_SCREENSHOT_BYTES: u64 = 64 * 1024 * 1024;
const MAX_SCREENSHOT_DIMENSION: u32 = 32_768;
const MAX_SCREENSHOT_PIXELS: u64 = 128 * 1024 * 1024;
const PNG_DECODER_ALLOCATION_BUDGET: usize = 4 * 1024 * 1024;

#[derive(Clone, Copy, Debug, Eq, PartialEq, Serialize)]
#[serde(rename_all = "snake_case")]
pub enum ScreenshotSaveState {
    Saved,
    RepairPending,
}

#[derive(Clone, Debug, Eq, PartialEq, Serialize)]
#[serde(tag = "status", rename_all = "snake_case")]
pub enum ScreenshotCaptureResult {
    Cancelled,
    Saved {
        #[serde(rename = "captureId")]
        capture_id: String,
        bytes: u64,
        width: u32,
        height: u32,
        state: ScreenshotSaveState,
        #[serde(skip_serializing_if = "Option::is_none")]
        annotation_intent: Option<CreatedAnnotationIntent>,
    },
}

#[derive(Clone, Debug, Eq, PartialEq, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct CreatedAnnotationIntent {
    pub parent_capture_id: String,
    pub intent_id: String,
    pub mode: AnnotationIntentMode,
}

struct InspectedScreenshot<R> {
    reader: R,
    expected_size: u64,
    sha256: String,
    dimensions: AttachmentDimensions,
}

pub(crate) fn validate_screenshot_body_len(len: usize) -> Result<()> {
    let expected_size = u64::try_from(len).map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
    if !(u64::try_from(PNG_HEADER_BYTES).expect("small constant")..=MAX_SCREENSHOT_BYTES)
        .contains(&expected_size)
    {
        return Err(CaptureError::ScreenshotCaptureFailed);
    }
    Ok(())
}

pub fn save_screenshot_path<K: KeyProvider>(
    spool: &mut Spool<K>,
    path: &Path,
) -> Result<ScreenshotCaptureResult> {
    save_screenshot_path_with_annotation_intent(spool, path, None)
}

pub fn save_screenshot_path_with_annotation<K: KeyProvider>(
    spool: &mut Spool<K>,
    path: &Path,
    mode: AnnotationIntentMode,
) -> Result<ScreenshotCaptureResult> {
    save_screenshot_path_with_annotation_intent(spool, path, Some(mode))
}

fn save_screenshot_path_with_annotation_intent<K: KeyProvider>(
    spool: &mut Spool<K>,
    path: &Path,
    annotation_mode: Option<AnnotationIntentMode>,
) -> Result<ScreenshotCaptureResult> {
    let inspected = inspect_screenshot(path)?;
    save_inspected_screenshot(spool, inspected, annotation_mode)
}

/// Native callers may supply a sealed anonymous PNG, without creating a file path.
pub fn save_screenshot_file<K: KeyProvider>(
    spool: &mut Spool<K>,
    file: File,
    annotation_mode: Option<AnnotationIntentMode>,
) -> Result<ScreenshotCaptureResult> {
    save_inspected_screenshot(spool, inspect_screenshot_file(file)?, annotation_mode)
}

/// Stages a verified native PNG in the composing slot. The eventual note Save
/// owns its publication; a staged draft never delivers a standalone screenshot.
pub fn stage_draft_screenshot_file<K: KeyProvider>(
    spool: &mut Spool<K>,
    file: File,
    draft_id: &str,
    expected_revision: u64,
) -> Result<crate::spool::OrdinaryDraft> {
    let inspected = inspect_screenshot_file(file)?;
    stage_inspected_screenshot(spool, inspected, draft_id, expected_revision)
}

fn stage_inspected_screenshot<K: KeyProvider, R: Read + 'static>(
    spool: &mut Spool<K>,
    inspected: InspectedScreenshot<R>,
    draft_id: &str,
    expected_revision: u64,
) -> Result<crate::spool::OrdinaryDraft> {
    let descriptor = AttachmentDescriptor {
        attachment_id: uuid::Uuid::now_v7().to_string(),
        role: AttachmentRole::Screenshot,
        media_type: "image/png".to_owned(),
        expected_size: inspected.expected_size,
        sha256: inspected.sha256,
        filename: None,
        dimensions: Some(inspected.dimensions),
        duration_ms: None,
    };
    spool.stage_screenshot_in_ordinary_draft(
        draft_id,
        expected_revision,
        AttachmentInput {
            descriptor,
            reader: inspected.reader,
        },
    )
}

/// Replaces the composing draft's screenshot from an in-memory PNG. The old
/// holder is retired in the same transaction as the new one is staged.
pub(crate) fn replace_draft_screenshot_bytes<K: KeyProvider>(
    spool: &mut Spool<K>,
    draft_id: &str,
    expected_revision: u64,
    bytes: Vec<u8>,
) -> Result<crate::spool::OrdinaryDraft> {
    crate::spool::validate_capture_id(draft_id)?;
    let inspected = inspect_screenshot_bytes(bytes)?;
    let current = spool.load_ordinary_draft()?;
    if current.draft_id != draft_id || current.revision != expected_revision {
        return Err(CaptureError::DraftConflict);
    }
    let old = current
        .screenshot
        .as_ref()
        .ok_or(CaptureError::UnreadableCapture)?;
    let old_dimensions = old
        .attachment
        .dimensions
        .as_ref()
        .ok_or(CaptureError::UnreadableCapture)?;
    if &inspected.dimensions != old_dimensions {
        return Err(CaptureError::ScreenshotCaptureFailed);
    }
    let retired_capture_id = old.capture_id.clone();
    drop(current);
    let next = stage_inspected_screenshot(spool, inspected, draft_id, expected_revision)?;
    spool.retry_cleanup_retired_capture(&retired_capture_id);
    Ok(next)
}

fn save_inspected_screenshot<K: KeyProvider>(
    spool: &mut Spool<K>,
    inspected: InspectedScreenshot<File>,
    annotation_mode: Option<AnnotationIntentMode>,
) -> Result<ScreenshotCaptureResult> {
    let attachment_id = uuid::Uuid::now_v7().to_string();
    let descriptor = AttachmentDescriptor {
        attachment_id,
        role: AttachmentRole::Screenshot,
        media_type: "image/png".to_owned(),
        expected_size: inspected.expected_size,
        sha256: inspected.sha256,
        filename: None,
        dimensions: Some(inspected.dimensions.clone()),
        duration_ms: None,
    };
    let intent_id = annotation_mode.map(|_| uuid::Uuid::now_v7().to_string());
    let result = match (annotation_mode, intent_id.as_ref()) {
        (Some(mode), Some(intent_id)) => spool.save_attachment_capture_with_annotation_intent(
            CaptureEnvelopeKind::Screenshot,
            None,
            AttachmentInput {
                descriptor,
                reader: inspected.reader,
            },
            intent_id.clone(),
            mode,
        )?,
        (None, None) => spool.save_attachment_capture_with_outcome(
            CaptureEnvelopeKind::Screenshot,
            None,
            AttachmentInput {
                descriptor,
                reader: inspected.reader,
            },
        )?,
        _ => return Err(CaptureError::StorageUnavailable),
    };
    let (receipt, state) = match result {
        AttachmentCaptureSaveOutcome::Committed(receipt) => (receipt, ScreenshotSaveState::Saved),
        AttachmentCaptureSaveOutcome::RepairPending(receipt) => {
            (receipt, ScreenshotSaveState::RepairPending)
        }
    };
    Ok(ScreenshotCaptureResult::Saved {
        capture_id: receipt.capture_id.clone(),
        bytes: inspected.expected_size,
        width: inspected.dimensions.width,
        height: inspected.dimensions.height,
        state,
        annotation_intent: annotation_mode.zip(intent_id).map(|(mode, intent_id)| {
            CreatedAnnotationIntent {
                parent_capture_id: receipt.capture_id.clone(),
                intent_id,
                mode,
            }
        }),
    })
}

fn inspect_screenshot(path: &Path) -> Result<InspectedScreenshot<File>> {
    let mut options = OpenOptions::new();
    options.read(true);
    #[cfg(unix)]
    options.custom_flags(
        i32::try_from(rustix::fs::OFlags::NOFOLLOW.bits())
            .expect("O_NOFOLLOW fits in the platform OpenOptions flag"),
    );
    let file = options
        .open(path)
        .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
    inspect_screenshot_file(file)
}

fn inspect_screenshot_file(file: File) -> Result<InspectedScreenshot<File>> {
    let metadata = file
        .metadata()
        .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
    let expected_size = metadata.len();
    if !metadata.is_file()
        || !(u64::try_from(PNG_HEADER_BYTES).expect("small constant")..=MAX_SCREENSHOT_BYTES)
            .contains(&expected_size)
    {
        return Err(CaptureError::ScreenshotCaptureFailed);
    }
    inspect_screenshot_reader(file, expected_size)
}

fn inspect_screenshot_bytes(bytes: Vec<u8>) -> Result<InspectedScreenshot<Cursor<Vec<u8>>>> {
    validate_screenshot_body_len(bytes.len())?;
    let expected_size =
        u64::try_from(bytes.len()).map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
    inspect_screenshot_reader(Cursor::new(bytes), expected_size)
}

fn inspect_screenshot_reader<R: Read + Seek>(
    mut reader: R,
    expected_size: u64,
) -> Result<InspectedScreenshot<R>> {
    if !(u64::try_from(PNG_HEADER_BYTES).expect("small constant")..=MAX_SCREENSHOT_BYTES)
        .contains(&expected_size)
    {
        return Err(CaptureError::ScreenshotCaptureFailed);
    }
    reader
        .seek(SeekFrom::Start(0))
        .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
    let (width, height) = validate_png(&mut reader)?;
    reader
        .seek(SeekFrom::Start(0))
        .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;

    let mut digest = Sha256::new();
    let mut buffer = Zeroizing::new([0_u8; 64 * 1024]);
    let mut observed = 0_u64;
    loop {
        let read = reader
            .read(&mut *buffer)
            .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
        if read == 0 {
            break;
        }
        observed = observed
            .checked_add(u64::try_from(read).map_err(|_| CaptureError::ScreenshotCaptureFailed)?)
            .ok_or(CaptureError::ScreenshotCaptureFailed)?;
        if observed > expected_size || observed > MAX_SCREENSHOT_BYTES {
            return Err(CaptureError::ScreenshotCaptureFailed);
        }
        digest.update(&buffer[..read]);
    }
    if observed != expected_size {
        return Err(CaptureError::ScreenshotCaptureFailed);
    }
    reader
        .seek(SeekFrom::Start(0))
        .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
    Ok(InspectedScreenshot {
        reader,
        expected_size,
        sha256: format!("{:x}", digest.finalize()),
        dimensions: AttachmentDimensions { width, height },
    })
}

/// Fully decodes the one non-animated PNG a screenshot portal is expected to
/// return. Decoding is row-by-row with a small allocation budget, so CRC,
/// deflate, scanline and terminal-chunk corruption is rejected without ever
/// materializing the whole screenshot in memory.
fn validate_png<R: Read + Seek>(file: &mut R) -> Result<(u32, u32)> {
    let limits = png::Limits {
        bytes: PNG_DECODER_ALLOCATION_BUDGET,
    };
    let mut decoder = png::Decoder::new_with_limits(BufReader::new(&mut *file), limits);
    decoder.set_ignore_text_chunk(true);
    decoder.set_ignore_iccp_chunk(true);
    let mut reader = decoder
        .read_info()
        .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
    let width = reader.info().width;
    let height = reader.info().height;
    let pixels = u64::from(width)
        .checked_mul(u64::from(height))
        .ok_or(CaptureError::ScreenshotCaptureFailed)?;
    if !(1..=MAX_SCREENSHOT_DIMENSION).contains(&width)
        || !(1..=MAX_SCREENSHOT_DIMENSION).contains(&height)
        || pixels > MAX_SCREENSHOT_PIXELS
        || reader.info().animation_control.is_some()
    {
        return Err(CaptureError::ScreenshotCaptureFailed);
    }
    while reader
        .next_row()
        .map_err(|_| CaptureError::ScreenshotCaptureFailed)?
        .is_some()
    {}
    reader
        .finish()
        .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
    drop(reader);
    file.seek(SeekFrom::End(-12))
        .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
    let mut terminal = [0_u8; PNG_IEND_CHUNK.len()];
    file.read_exact(&mut terminal)
        .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
    if &terminal != PNG_IEND_CHUNK {
        return Err(CaptureError::ScreenshotCaptureFailed);
    }
    Ok((width, height))
}

#[cfg(test)]
mod tests {
    use std::fs;

    use tempfile::TempDir;

    use super::*;
    use crate::{
        capture::{
            CaptureContentFormat, CaptureDestinationKind, DeliveryState, PasteContext, PasteHint,
            SourceCaptureAction, SourceObservationCapture,
        },
        key_store::TestKeyProvider,
    };

    fn png_fixture(width: u32, height: u32) -> Vec<u8> {
        png_fixture_with_byte(width, height, 0x5a)
    }

    fn png_fixture_with_byte(width: u32, height: u32, value: u8) -> Vec<u8> {
        let mut bytes = Vec::new();
        let mut encoder = png::Encoder::new(&mut bytes, width, height);
        encoder.set_color(png::ColorType::Grayscale);
        encoder.set_depth(png::BitDepth::Eight);
        let mut writer = encoder.write_header().expect("PNG header");
        writer
            .write_image_data(&vec![
                value;
                usize::try_from(width * height).expect("test pixels")
            ])
            .expect("PNG pixels");
        drop(writer);
        bytes
    }

    fn stage_png(
        spool: &mut Spool<TestKeyProvider>,
        bytes: Vec<u8>,
        draft_id: &str,
        expected_revision: u64,
    ) -> crate::spool::OrdinaryDraft {
        let inspected = inspect_screenshot_bytes(bytes).expect("valid PNG");
        stage_inspected_screenshot(spool, inspected, draft_id, expected_revision)
            .expect("stage PNG")
    }

    fn blob_snapshot(root: &std::path::Path) -> Vec<(String, Vec<u8>)> {
        let mut entries = fs::read_dir(root.join("capture-attachments").join("blobs"))
            .expect("blob directory")
            .map(|entry| {
                let entry = entry.expect("blob entry");
                (
                    entry.file_name().to_string_lossy().into_owned(),
                    fs::read(entry.path()).expect("blob bytes"),
                )
            })
            .collect::<Vec<_>>();
        entries.sort_by(|left, right| left.0.cmp(&right.0));
        entries
    }

    fn single_blob_path(root: &std::path::Path) -> std::path::PathBuf {
        let entries = fs::read_dir(root.join("capture-attachments").join("blobs"))
            .expect("blob directory")
            .collect::<std::result::Result<Vec<_>, _>>()
            .expect("blob entries");
        assert_eq!(entries.len(), 1, "expected one stored blob");
        entries[0].path()
    }

    #[test]
    fn inspected_png_stays_with_the_draft_until_one_combined_capture_is_committed() {
        let directory = TempDir::new().expect("tempdir");
        let path = directory.path().join("synthetic.png");
        let bytes = png_fixture(64, 48);
        fs::write(&path, &bytes).expect("PNG");
        let mut spool = Spool::open(
            directory.path().join("spool/db.sqlite3"),
            TestKeyProvider::new([79; 32]),
        )
        .expect("spool");
        let draft = spool.load_ordinary_draft().expect("draft");
        let draft = spool
            .update_ordinary_draft(
                &draft.draft_id,
                draft.revision,
                "My image context",
                None,
                None,
                None,
                None,
            )
            .expect("text");
        let draft = stage_draft_screenshot_file(
            &mut spool,
            File::open(&path).unwrap(),
            &draft.draft_id,
            draft.revision,
        )
        .expect("attach");
        assert!(spool.list_capture_receipts(5).unwrap().is_empty());
        fs::write(&path, b"invalid replacement PNG").unwrap();
        assert!(
            stage_draft_screenshot_file(
                &mut spool,
                File::open(&path).unwrap(),
                &draft.draft_id,
                draft.revision
            )
            .is_err()
        );
        assert_eq!(spool.load_ordinary_draft().unwrap(), draft);
        let committed = spool
            .commit_ordinary_draft(&draft.draft_id, draft.revision)
            .expect("save");
        let capture = spool.get_capture(&committed.receipt.capture_id).unwrap();
        assert_eq!(capture.text, "My image context");
        let image = capture.attachment_capture.unwrap();
        assert_eq!(image.attachments.len(), 1);
        assert_eq!(
            image.attachments[0].dimensions,
            Some(AttachmentDimensions {
                width: 64,
                height: 48
            })
        );
        let mut reader = spool
            .attachment_upload(&capture.receipt.capture_id, image.attachments[0].clone())
            .unwrap()
            .reader;
        let mut restored = Vec::new();
        reader.read_to_end(&mut restored).unwrap();
        assert_eq!(restored, bytes);
        assert_eq!(spool.list_capture_receipts(5).unwrap().len(), 1);
    }

    #[test]
    fn valid_screenshot_is_streamed_into_encrypted_attachment_spool() {
        let directory = TempDir::new().expect("temp directory");
        let screenshot = directory.path().join("portal-screenshot.png");
        let bytes = png_fixture(144, 90);
        fs::write(&screenshot, &bytes).expect("screenshot fixture");
        let spool_path = directory.path().join("spool").join("captures.sqlite3");
        let mut spool =
            Spool::open(&spool_path, TestKeyProvider::new([73_u8; 32])).expect("encrypted spool");

        let result = save_screenshot_path(&mut spool, &screenshot).expect("save screenshot");
        let ScreenshotCaptureResult::Saved {
            capture_id,
            bytes: saved_bytes,
            width,
            height,
            state,
            ..
        } = result
        else {
            panic!("screenshot must save");
        };
        assert_eq!(
            saved_bytes,
            u64::try_from(bytes.len()).expect("small fixture")
        );
        assert_eq!((width, height), (144, 90));
        assert_eq!(state, ScreenshotSaveState::Saved);
        let capture = spool.get_capture(&capture_id).expect("saved capture");
        assert_eq!(capture.receipt.delivery_state, DeliveryState::Pending);
        let attachment = capture.attachment_capture.expect("attachment envelope");
        assert_eq!(attachment.kind, CaptureEnvelopeKind::Screenshot);
        assert_eq!(attachment.attachments[0].role, AttachmentRole::Screenshot);
        assert_eq!(attachment.attachments[0].media_type, "image/png");
        assert_eq!(
            attachment.attachments[0].dimensions,
            Some(AttachmentDimensions {
                width: 144,
                height: 90
            })
        );

        let database = fs::read(&spool_path).expect("database bytes");
        assert!(!database.windows(bytes.len()).any(|window| window == bytes));
        for entry in fs::read_dir(
            directory
                .path()
                .join("spool")
                .join("capture-attachments")
                .join("blobs"),
        )
        .expect("encrypted blob directory")
        {
            let blob = fs::read(entry.expect("blob entry").path()).expect("blob bytes");
            assert!(!blob.windows(bytes.len()).any(|window| window == bytes));
        }
    }

    #[test]
    #[cfg(all(target_os = "linux", feature = "desktop-commands"))]
    fn sealed_region_png_keeps_annotation_atomic_and_leaves_only_encrypted_blobs() {
        use crate::region_image::{PixelFormat, PixelRect, copy_frame, crop_argb, encode_png};
        let frame = copy_frame(&[25; 256], 8, 8, 0, 32, 256, PixelFormat::Bgrx).unwrap();
        let crop = crop_argb(
            &frame.pixels,
            8,
            8,
            PixelRect {
                x: 2,
                y: 1,
                width: 4,
                height: 5,
            },
        )
        .unwrap();
        let file = encode_png(crop).unwrap();
        let mut png = Vec::new();
        file.try_clone().unwrap().read_to_end(&mut png).unwrap();
        let directory = TempDir::new().unwrap();
        let mut spool = Spool::open(
            directory.path().join("captures.sqlite3"),
            TestKeyProvider::new([82; 32]),
        )
        .unwrap();
        let result =
            save_screenshot_file(&mut spool, file, Some(AnnotationIntentMode::Write)).unwrap();
        let ScreenshotCaptureResult::Saved {
            capture_id,
            width,
            height,
            annotation_intent: Some(intent),
            ..
        } = result
        else {
            panic!("saved region with intent")
        };
        assert_eq!((width, height), (4, 5));
        assert_eq!(intent.parent_capture_id, capture_id);
        assert_eq!(intent.mode, AnnotationIntentMode::Write);
        let saved = spool.get_capture(&capture_id).unwrap();
        assert_eq!(
            saved.attachment_capture.unwrap().attachments[0].expected_size,
            png.len() as u64
        );
        for entry in
            fs::read_dir(directory.path().join("capture-attachments").join("blobs")).unwrap()
        {
            let blob = fs::read(entry.unwrap().path()).unwrap();
            assert!(!blob.windows(png.len()).any(|bytes| bytes == png));
        }
        assert!(!directory.path().join("screenshot.png").exists());
    }

    #[test]
    fn malformed_or_symlinked_png_is_rejected_without_creating_a_capture() {
        let directory = TempDir::new().expect("temp directory");
        let spool_path = directory.path().join("spool").join("captures.sqlite3");
        let mut spool =
            Spool::open(&spool_path, TestKeyProvider::new([74_u8; 32])).expect("encrypted spool");
        let malformed = directory.path().join("malformed.png");
        fs::write(&malformed, b"not a PNG screenshot").expect("malformed fixture");
        assert_eq!(
            save_screenshot_path(&mut spool, &malformed),
            Err(CaptureError::ScreenshotCaptureFailed)
        );

        #[cfg(unix)]
        {
            use std::os::unix::fs::symlink;
            let valid = directory.path().join("valid.png");
            let link = directory.path().join("link.png");
            fs::write(&valid, png_fixture(12, 12)).expect("valid fixture");
            symlink(&valid, &link).expect("symlink fixture");
            assert_eq!(
                save_screenshot_path(&mut spool, &link),
                Err(CaptureError::ScreenshotCaptureFailed)
            );
        }

        let tailed = directory.path().join("tailed.png");
        let mut tailed_bytes = png_fixture(12, 12);
        tailed_bytes.extend_from_slice(b"not part of the PNG");
        fs::write(&tailed, tailed_bytes).expect("tailed fixture");
        assert_eq!(
            save_screenshot_path(&mut spool, &tailed),
            Err(CaptureError::ScreenshotCaptureFailed)
        );
        assert!(spool.list_capture_receipts(5).expect("receipts").is_empty());
    }

    #[test]
    fn a_failed_publication_is_repaired_at_once_or_reported_for_the_next_start() {
        for (repair_fails, expected) in [
            (false, ScreenshotSaveState::Saved),
            (true, ScreenshotSaveState::RepairPending),
        ] {
            let directory = TempDir::new().expect("temp directory");
            let screenshot = directory.path().join("screenshot.png");
            fs::write(&screenshot, png_fixture(16, 16)).expect("screenshot fixture");
            let spool_path = directory.path().join("spool").join("captures.sqlite3");
            let mut spool = Spool::open(&spool_path, TestKeyProvider::new([75_u8; 32]))
                .expect("encrypted spool");
            spool.fail_attachment_repair_for_test(repair_fails);
            spool.fail_next_attachment_publication_for_test();
            let ScreenshotCaptureResult::Saved { state, .. } =
                save_screenshot_path(&mut spool, &screenshot).expect("durable either way")
            else {
                panic!("screenshot must save");
            };
            assert_eq!(state, expected);
        }
    }

    #[test]
    fn paired_screenshot_commits_its_pending_annotation_intent_with_the_image() {
        let directory = TempDir::new().expect("temp directory");
        let screenshot = directory.path().join("paired-screenshot.png");
        fs::write(&screenshot, png_fixture(64, 48)).expect("screenshot fixture");
        let spool_path = directory.path().join("spool").join("captures.sqlite3");
        let mut spool =
            Spool::open(&spool_path, TestKeyProvider::new([74_u8; 32])).expect("encrypted spool");

        let result = save_screenshot_path_with_annotation(
            &mut spool,
            &screenshot,
            AnnotationIntentMode::Write,
        )
        .expect("save paired screenshot");
        let ScreenshotCaptureResult::Saved {
            capture_id,
            annotation_intent: Some(intent),
            ..
        } = result
        else {
            panic!("paired screenshot must return its durable intent");
        };
        assert_eq!(intent.parent_capture_id, capture_id);
        assert_eq!(intent.mode, AnnotationIntentMode::Write);
        let pending = spool
            .list_pending_annotation_intents()
            .expect("pending intent");
        assert_eq!(pending.len(), 1);
        assert_eq!(pending[0].parent_capture_id, capture_id);
        assert_eq!(pending[0].intent_id, intent.intent_id);
        assert_eq!(pending[0].mode, AnnotationIntentMode::Write);
    }

    #[test]
    fn replacement_keeps_draft_fields_bumps_revision_and_retires_old_blob() {
        let directory = TempDir::new().expect("tempdir");
        let mut spool = Spool::open(
            directory.path().join("capture.sqlite3"),
            TestKeyProvider::new([81; 32]),
        )
        .expect("spool");
        spool
            .set_client_name(Some("Synthetic laptop".into()))
            .expect("client name");
        let initial = spool.load_ordinary_draft().expect("draft");
        let initial = spool
            .update_ordinary_draft(&initial.draft_id, 0, "Caption text", None, None, None, None)
            .expect("text");
        let source = SourceObservationCapture::desktop_accessibility_selection(
            SourceCaptureAction::Save,
            1_786_000_000_123,
            Some("Synthetic reader".into()),
            None,
        );
        let selected = spool
            .stage_selection_in_ordinary_draft(
                &initial.draft_id,
                initial.revision,
                "Selected passage",
                Some(source),
            )
            .expect("selection");
        let hint = PasteHint {
            pasted_fragment: "Selected passage".into(),
            post_paste_draft: selected.text.clone(),
            paste_context: PasteContext {
                offered_formats: vec!["text/plain".into()],
                clipboard_reported_uris: None,
                html_content_links: None,
                files: None,
            },
        };
        let described = spool
            .update_ordinary_draft(
                &selected.draft_id,
                selected.revision,
                &selected.text,
                Some(hint),
                Some("Screenshot title".into()),
                Some(CaptureDestinationKind::Task),
                Some(CaptureContentFormat::Markdown),
            )
            .expect("metadata");
        let staged = stage_png(
            &mut spool,
            png_fixture(64, 48),
            &described.draft_id,
            described.revision,
        );
        let old_image = staged.screenshot.clone().expect("old screenshot");
        let old_blob = single_blob_path(directory.path());
        assert!(old_blob.exists());

        let next_png = png_fixture_with_byte(64, 48, 0x33);
        let replaced = replace_draft_screenshot_bytes(
            &mut spool,
            &staged.draft_id,
            staged.revision,
            next_png.clone(),
        )
        .expect("replace picture");
        assert_eq!(replaced.revision, staged.revision + 1);
        assert_eq!(replaced.draft_id, staged.draft_id);
        assert_eq!(replaced.text, staged.text);
        assert_eq!(replaced.title, staged.title);
        assert_eq!(replaced.destination, staged.destination);
        assert_eq!(replaced.content_format, staged.content_format);
        assert_eq!(
            replaced.content_format,
            Some(CaptureContentFormat::Markdown)
        );
        assert_eq!(replaced.paste_hint, staged.paste_hint);
        assert_eq!(replaced.selection_source, staged.selection_source);
        let new_image = replaced.screenshot.clone().expect("new screenshot");
        assert_ne!(new_image.capture_id, old_image.capture_id);
        assert_ne!(
            new_image.attachment.attachment_id,
            old_image.attachment.attachment_id
        );
        assert_eq!(
            new_image.attachment.dimensions,
            Some(AttachmentDimensions {
                width: 64,
                height: 48
            })
        );
        assert!(!old_blob.exists(), "old blob is removed");
        assert!(spool.get_capture(&old_image.capture_id).is_err());
        assert!(
            spool
                .attachment_upload(&old_image.capture_id, old_image.attachment.clone())
                .is_err(),
            "retired holder cannot be read"
        );
        assert_eq!(
            fs::read_dir(directory.path().join("capture-attachments").join("blobs"))
                .expect("blobs")
                .count(),
            1
        );

        let committed = spool
            .commit_ordinary_draft(&replaced.draft_id, replaced.revision)
            .expect("commit replaced picture");
        let capture = spool
            .get_capture(&committed.receipt.capture_id)
            .expect("committed capture");
        assert_eq!(capture.text, replaced.text);
        assert_eq!(capture.title.as_deref(), Some("Screenshot title"));
        assert_eq!(capture.destination, Some(CaptureDestinationKind::Task));
        assert_eq!(capture.client_name.as_deref(), Some("Synthetic laptop"));
        assert_eq!(capture.content_format, Some(CaptureContentFormat::Markdown));
        let attachment = capture.attachment_capture.expect("attachment").attachments[0].clone();
        let mut upload = spool
            .attachment_upload(&committed.receipt.capture_id, attachment)
            .expect("new picture upload");
        let mut restored = Vec::new();
        upload
            .reader
            .read_to_end(&mut restored)
            .expect("read new picture");
        assert_eq!(restored, next_png);
    }

    #[test]
    fn screenshot_replacement_refusals_leave_draft_picture_and_blob_directory_unchanged() {
        for refusal in [
            "revision",
            "missing",
            "not_png",
            "dimensions",
            "too_large",
            "precommit",
        ] {
            let directory = TempDir::new().expect("tempdir");
            let mut spool = Spool::open(
                directory.path().join("capture.sqlite3"),
                TestKeyProvider::new([82; 32]),
            )
            .expect("spool");
            let initial = spool.load_ordinary_draft().expect("draft");
            let draft = if refusal == "missing" {
                initial
            } else {
                stage_png(
                    &mut spool,
                    png_fixture(64, 48),
                    &initial.draft_id,
                    initial.revision,
                )
            };
            let before_draft = spool.load_ordinary_draft().expect("draft before");
            let before_blobs = blob_snapshot(directory.path());
            let result = match refusal {
                "revision" => replace_draft_screenshot_bytes(
                    &mut spool,
                    &draft.draft_id,
                    draft.revision + 1,
                    png_fixture(64, 48),
                ),
                "missing" => replace_draft_screenshot_bytes(
                    &mut spool,
                    &draft.draft_id,
                    draft.revision,
                    png_fixture(64, 48),
                ),
                "not_png" => replace_draft_screenshot_bytes(
                    &mut spool,
                    &draft.draft_id,
                    draft.revision,
                    b"not a PNG but long enough to pass the byte bound".to_vec(),
                ),
                "dimensions" => replace_draft_screenshot_bytes(
                    &mut spool,
                    &draft.draft_id,
                    draft.revision,
                    png_fixture(32, 48),
                ),
                "too_large" => {
                    let len = usize::try_from(MAX_SCREENSHOT_BYTES).expect("limit fits usize") + 1;
                    replace_draft_screenshot_bytes(
                        &mut spool,
                        &draft.draft_id,
                        draft.revision,
                        vec![0_u8; len],
                    )
                }
                "precommit" => {
                    spool.fail_next_attachment_precommit_for_test();
                    replace_draft_screenshot_bytes(
                        &mut spool,
                        &draft.draft_id,
                        draft.revision,
                        png_fixture(64, 48),
                    )
                }
                _ => unreachable!(),
            };
            let expected = match refusal {
                "revision" => CaptureError::DraftConflict,
                "missing" => CaptureError::UnreadableCapture,
                "precommit" => CaptureError::StorageUnavailable,
                _ => CaptureError::ScreenshotCaptureFailed,
            };
            assert_eq!(result, Err(expected), "{refusal}");
            assert_eq!(
                spool.load_ordinary_draft().expect("draft after"),
                before_draft,
                "{refusal}"
            );
            assert_eq!(blob_snapshot(directory.path()), before_blobs, "{refusal}");
            assert_eq!(
                fs::read_dir(
                    directory
                        .path()
                        .join("capture-attachments")
                        .join(".staging")
                )
                .expect("staging")
                .count(),
                0,
                "{refusal}"
            );
            if let Some(image) = before_draft.screenshot.as_ref() {
                assert!(
                    spool
                        .attachment_upload(&image.capture_id, image.attachment.clone())
                        .is_ok(),
                    "{refusal} keeps old holder readable"
                );
            }
        }
    }

    #[test]
    fn replacement_retries_cleanup_once_and_startup_removes_the_old_blob_next_time() {
        for cleanup_failures in [1_u8, 2_u8] {
            let directory = TempDir::new().expect("tempdir");
            let spool_path = directory.path().join("capture.sqlite3");
            let mut spool =
                Spool::open(&spool_path, TestKeyProvider::new([83; 32])).expect("spool");
            let initial = spool.load_ordinary_draft().expect("draft");
            let staged = stage_png(
                &mut spool,
                png_fixture(64, 48),
                &initial.draft_id,
                initial.revision,
            );
            let old_blob = single_blob_path(directory.path());
            let next_png = png_fixture_with_byte(64, 48, 0x44);
            spool.fail_attachment_cleanup_for_test(cleanup_failures);
            let replaced = replace_draft_screenshot_bytes(
                &mut spool,
                &staged.draft_id,
                staged.revision,
                next_png.clone(),
            )
            .expect("the new draft is returned whatever cleanup can do");
            assert_eq!(
                spool.load_ordinary_draft().expect("durable draft"),
                replaced
            );
            let new_image = replaced.screenshot.clone().expect("new screenshot");
            let mut upload = spool
                .attachment_upload(&new_image.capture_id, new_image.attachment.clone())
                .expect("new picture is durable");
            let mut restored = Vec::new();
            upload
                .reader
                .read_to_end(&mut restored)
                .expect("read new picture");
            assert_eq!(restored, next_png);
            if cleanup_failures == 1 {
                assert!(!old_blob.exists(), "the second cleanup attempt removes it");
            } else {
                assert!(old_blob.exists(), "left for the next startup");
                assert_eq!(
                    spool.load_ordinary_draft().expect("draft of record"),
                    replaced
                );
                drop(spool);
                let mut reopened = Spool::open(&spool_path, TestKeyProvider::new([83; 32]))
                    .expect("startup repair");
                assert!(!old_blob.exists(), "startup removes the acknowledged blob");
                assert_eq!(
                    reopened.load_ordinary_draft().expect("draft survives"),
                    replaced
                );
                let mut upload = reopened
                    .attachment_upload(&new_image.capture_id, new_image.attachment)
                    .expect("new holder survives startup");
                let mut restored = Vec::new();
                upload
                    .reader
                    .read_to_end(&mut restored)
                    .expect("read after startup");
                assert_eq!(restored, next_png);
            }
        }
    }
}
