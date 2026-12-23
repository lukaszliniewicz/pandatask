use super::*;
use crate::capture::{
    AttachmentDimensions, AttachmentRole, MAX_CAPTURE_BYTES, MAX_CAPTURE_TITLE_CHARS,
};
use sha2::{Digest, Sha256};
use std::io::Write;

const MAX_SOURCE_PNG_BYTES: u64 = 64 * 1024 * 1024;
const MAX_SOURCE_PIXELS: u64 = 128_000_000;
const MAX_COPY_PNG_BYTES: usize = 5 * 1024 * 1024;
const MAX_COPY_EDGE: u32 = 2048;
const MAX_COPY_PIXELS: u64 = 1_000_000;
// A flattened capture must fit one bounded recovery part, including its envelope.
const MAX_COPY_MEDIA_BYTES: u64 = 128 * 1024 * 1024 - 512 * 1024;
// Even empty annotations add a UUID-bearing label to the bounded text below.
const MAX_GROUP_CHILDREN: usize = MAX_CAPTURE_BYTES / 32;

impl<K: KeyProvider> Spool<K> {
    pub fn create_screenshot_upload_copy(&mut self, capture_id: &str) -> Result<CaptureReceipt> {
        validate_capture_id(capture_id)?;
        // Gather one consistent set of immutable envelopes and open authenticated
        // readers before staging anything. This transaction never writes originals.
        let transaction = self
            .connection
            .unchecked_transaction()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let stored = read_capture_by_id(&transaction, capture_id, &self.device_id)?
            .ok_or(CaptureError::CaptureNotFound)?;
        let has_pending: bool = transaction
            .query_row(
                "SELECT EXISTS(SELECT 1 FROM pending_annotation_intents
             WHERE parent_capture_id = ?1 AND consumed_at_ms IS NULL AND discarded_at_ms IS NULL)",
                [capture_id],
                |row| row.get(0),
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if has_pending {
            return Err(CaptureError::CaptureHasRelatedAnnotation);
        }
        let is_child: bool = transaction
            .query_row(
                "SELECT EXISTS(SELECT 1 FROM capture_relations WHERE child_capture_id = ?1)",
                [capture_id],
                |row| row.get(0),
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let root = decode_copy_source(&self.key, &stored)?;
        if is_child
            || root.parent_relation.is_some()
            || root
                .attachment_capture
                .as_ref()
                .is_none_or(|c| c.kind != CaptureEnvelopeKind::Screenshot)
        {
            return Err(CaptureError::UnreadableCapture);
        }
        let mut text = Zeroizing::new(format!(
            "Smaller upload copy of local screenshot {capture_id}. Original and original annotations retained."
        ));
        if !root.text.is_empty() {
            append_copy_text(&mut text, "\n\nOriginal screenshot text:\n", &root.text)?;
        }
        let mut audio = Vec::new();
        let mut screenshot = None;
        for descriptor in root.attachment_capture.as_ref().unwrap().attachments.iter() {
            match descriptor.role {
                AttachmentRole::Screenshot
                    if descriptor.media_type == "image/png" && screenshot.is_none() =>
                {
                    if descriptor.expected_size > MAX_SOURCE_PNG_BYTES {
                        return Err(CaptureError::CaptureTooLarge);
                    }
                    screenshot = Some((
                        descriptor.clone(),
                        copy_source_reader(
                            &transaction,
                            &self.attachment_root,
                            &self.key,
                            capture_id,
                            descriptor,
                        )?,
                    ));
                }
                AttachmentRole::Audio if descriptor.media_type.starts_with("audio/") => {
                    audio.push((
                        descriptor.clone(),
                        copy_source_reader(
                            &transaction,
                            &self.attachment_root,
                            &self.key,
                            capture_id,
                            descriptor,
                        )?,
                    ));
                }
                _ => return Err(CaptureError::UnreadableCapture),
            }
        }
        let children = {
            let mut statement = transaction.prepare(
                "SELECT r.relation_id, r.child_capture_id FROM capture_relations AS r
                 JOIN captures AS c ON c.capture_id = r.child_capture_id
                 WHERE r.parent_capture_id = ?1 AND r.kind = 'annotation' AND c.deleted_at_ms IS NULL
                 ORDER BY c.created_at_ms, c.capture_id LIMIT ?2",
            ).map_err(|_| CaptureError::StorageUnavailable)?;
            statement
                .query_map(
                    params![capture_id, (MAX_GROUP_CHILDREN + 1) as u32],
                    |row| Ok((row.get::<_, String>(0)?, row.get::<_, String>(1)?)),
                )
                .map_err(|_| CaptureError::StorageUnavailable)?
                .collect::<std::result::Result<Vec<_>, _>>()
                .map_err(|_| CaptureError::StorageUnavailable)?
        };
        if children.len() > MAX_GROUP_CHILDREN {
            return Err(CaptureError::CaptureTooLarge);
        }
        let mut merged_annotation_text = false;
        for (relation_id, child_id) in children {
            let stored = read_capture_by_id(&transaction, &child_id, &self.device_id)?
                .ok_or(CaptureError::UnreadableCapture)?;
            let child = decode_copy_source(&self.key, &stored)?;
            let expected_relation = CaptureRelationReference {
                relation_id,
                parent_capture_id: capture_id.to_owned(),
                kind: CaptureRelationKind::Annotation,
            };
            if child.parent_relation.as_ref() != Some(&expected_relation) {
                return Err(CaptureError::UnreadableCapture);
            }
            if !child.text.is_empty() {
                merged_annotation_text = true;
            }
            append_copy_text(
                &mut text,
                &format!("\n\nAnnotation {child_id} text:\n"),
                &child.text,
            )?;
            if let Some(attachments) = child.attachment_capture {
                for descriptor in attachments.attachments {
                    if descriptor.role != AttachmentRole::Audio
                        || !descriptor.media_type.starts_with("audio/")
                    {
                        return Err(CaptureError::UnreadableCapture);
                    }
                    let reader = copy_source_reader(
                        &transaction,
                        &self.attachment_root,
                        &self.key,
                        &child_id,
                        &descriptor,
                    )?;
                    audio.push((descriptor, reader));
                    if audio.len() >= crate::capture::MAX_CAPTURE_ATTACHMENTS {
                        return Err(CaptureError::CaptureTooLarge);
                    }
                }
            }
        }
        if audio.len() >= crate::capture::MAX_CAPTURE_ATTACHMENTS {
            return Err(CaptureError::CaptureTooLarge);
        }
        let (source_descriptor, mut source_reader) =
            screenshot.ok_or(CaptureError::UnreadableCapture)?;
        transaction
            .commit()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let mut encoded_source = Zeroizing::new(Vec::new());
        source_reader
            .by_ref()
            .take(MAX_SOURCE_PNG_BYTES + 1)
            .read_to_end(&mut encoded_source)
            .map_err(|_| CaptureError::UnreadableCapture)?;
        if encoded_source.len() as u64 != source_descriptor.expected_size
            || encoded_source.len() as u64 > MAX_SOURCE_PNG_BYTES
        {
            return Err(CaptureError::UnreadableCapture);
        }
        let (png, dimensions) =
            resize_upload_png(&encoded_source, source_descriptor.dimensions.as_ref())?;
        let media_bytes = audio
            .iter()
            .try_fold(png.len() as u64, |sum, (asset, _)| {
                sum.checked_add(asset.expected_size)
            })
            .ok_or(CaptureError::CaptureTooLarge)?;
        if media_bytes > MAX_COPY_MEDIA_BYTES {
            return Err(CaptureError::CaptureTooLarge);
        }
        let descriptor = AttachmentDescriptor {
            attachment_id: Uuid::now_v7().to_string(),
            role: AttachmentRole::Screenshot,
            media_type: "image/png".to_owned(),
            expected_size: png.len() as u64,
            sha256: hex_digest(&png),
            filename: Some(format!("upload-copy-{capture_id}.png")),
            dimensions: Some(dimensions),
            duration_ms: None,
        };
        let mut inputs: Vec<AttachmentInput<Box<dyn Read>>> = vec![AttachmentInput {
            descriptor,
            reader: Box::new(Cursor::new(png)),
        }];
        let kind = if audio.is_empty() {
            CaptureEnvelopeKind::Screenshot
        } else {
            CaptureEnvelopeKind::Mixed
        };
        let destination = if kind == CaptureEnvelopeKind::Mixed && root.destination.is_some() {
            return Err(CaptureError::UnreadableCapture);
        } else {
            root.destination
        };
        let title = copy_source_title(&root);
        let content_format = if merged_annotation_text {
            None
        } else {
            root.content_format
        };
        for (mut descriptor, reader) in audio {
            descriptor.attachment_id = Uuid::now_v7().to_string();
            inputs.push(AttachmentInput {
                descriptor,
                reader: Box::new(reader),
            });
        }
        match self.save_attachment_capture_inputs_with_policy(
            kind,
            Some(&text),
            title.as_deref(),
            destination,
            content_format,
            inputs,
            None,
            true,
        )? {
            AttachmentCaptureSaveOutcome::Committed(receipt)
            | AttachmentCaptureSaveOutcome::RepairPending(receipt) => Ok(receipt),
        }
    }
}

fn copy_source_title(root: &crate::capture::DecodedCapturePayload) -> Option<String> {
    if let Some(title) = root.title.as_ref() {
        return Some(title.clone());
    }
    root.destination?;
    let line = root
        .text
        .lines()
        .map(str::trim)
        .find(|line| !line.is_empty())?;
    let title: String = line
        .chars()
        .take(MAX_CAPTURE_TITLE_CHARS)
        .map(|character| {
            if character.is_control() || matches!(character, '\u{2028}' | '\u{2029}') {
                ' '
            } else {
                character
            }
        })
        .collect();
    let title = title.trim().to_owned();
    (!title.is_empty()).then_some(title)
}

fn decode_copy_source(
    key: &EncryptionKey,
    stored: &StoredCapture,
) -> Result<crate::capture::DecodedCapturePayload> {
    let plaintext = decrypt_bytes(
        key,
        &stored.receipt.capture_id,
        stored.payload_version,
        &stored.nonce,
        &stored.ciphertext,
    )?;
    crate::capture::decode_capture_payload_details(stored.payload_format, &plaintext)
}

fn append_copy_text(text: &mut String, label: &str, content: &str) -> Result<()> {
    if text
        .len()
        .checked_add(label.len())
        .and_then(|n| n.checked_add(content.len()))
        .is_none_or(|n| n > MAX_CAPTURE_BYTES)
    {
        return Err(CaptureError::CaptureTooLarge);
    }
    text.push_str(label);
    text.push_str(content);
    Ok(())
}

fn copy_source_reader(
    connection: &Connection,
    root: &Path,
    key: &EncryptionKey,
    capture_id: &str,
    descriptor: &AttachmentDescriptor,
) -> Result<AttachmentReader> {
    let (storage_name, expected_size, digest, state): (String, i64, String, String) = connection
        .query_row(
            "SELECT storage_name, expected_size, sha256, state FROM capture_attachments
         WHERE capture_id = ?1 AND attachment_id = ?2",
            params![capture_id, descriptor.attachment_id],
            |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?, row.get(3)?)),
        )
        .optional()
        .map_err(|_| CaptureError::StorageUnavailable)?
        .ok_or(CaptureError::UnreadableCapture)?;
    if u64::try_from(expected_size).ok() != Some(descriptor.expected_size)
        || digest != descriptor.sha256
        || !matches!(state.as_str(), "ready" | "acknowledged")
    {
        return Err(CaptureError::UnreadableCapture);
    }
    open_reader(root, key, capture_id, descriptor.clone(), &storage_name)
}

fn hex_digest(bytes: &[u8]) -> String {
    Sha256::digest(bytes)
        .iter()
        .map(|b| format!("{b:02x}"))
        .collect()
}

fn resize_upload_png(
    encoded: &[u8],
    declared: Option<&AttachmentDimensions>,
) -> Result<(Zeroizing<Vec<u8>>, AttachmentDimensions)> {
    if encoded.len() as u64 > MAX_SOURCE_PNG_BYTES {
        return Err(CaptureError::CaptureTooLarge);
    }
    let mut decoder = png::Decoder::new(Cursor::new(encoded));
    decoder.set_limits(png::Limits {
        bytes: MAX_SOURCE_PNG_BYTES as usize,
    });
    decoder.set_transformations(png::Transformations::EXPAND | png::Transformations::STRIP_16);
    let mut reader = decoder
        .read_info()
        .map_err(|_| CaptureError::UnreadableCapture)?;
    let info = reader.info();
    let (width, height) = (info.width, info.height);
    if width == 0
        || height == 0
        || width > 100_000
        || height > 100_000
        || u64::from(width) * u64::from(height) > MAX_SOURCE_PIXELS
    {
        return Err(CaptureError::CaptureTooLarge);
    }
    if info.interlaced
        || info.animation_control.is_some()
        || info.frame_control.is_some()
        || declared.is_some_and(|d| d.width != width || d.height != height)
    {
        return Err(CaptureError::UnreadableCapture);
    }
    let (color, depth) = reader.output_color_type();
    let channels = match color {
        png::ColorType::Grayscale => 1,
        png::ColorType::Rgb => 3,
        png::ColorType::GrayscaleAlpha => 2,
        png::ColorType::Rgba => 4,
        _ => return Err(CaptureError::UnreadableCapture),
    };
    if depth != png::BitDepth::Eight {
        return Err(CaptureError::UnreadableCapture);
    }
    let mut divisor = width
        .div_ceil(MAX_COPY_EDGE)
        .max(height.div_ceil(MAX_COPY_EDGE))
        .max(1);
    let (out_width, out_height) = loop {
        let (w, h) = ((width / divisor).max(1), (height / divisor).max(1));
        if u64::from(w) * u64::from(h) <= MAX_COPY_PIXELS {
            break (w, h);
        }
        divisor += 1;
    };
    let mut output = Zeroizing::new(vec![0; out_width as usize * out_height as usize * channels]);
    let mut next_output_y = 0;
    for source_y in 0..height {
        let row = reader
            .next_row()
            .map_err(|_| CaptureError::UnreadableCapture)?
            .ok_or(CaptureError::UnreadableCapture)?;
        if row.data().len() != width as usize * channels {
            return Err(CaptureError::UnreadableCapture);
        }
        if next_output_y < out_height
            && source_y
                == ((u64::from(next_output_y) * u64::from(height)) / u64::from(out_height)) as u32
        {
            for target_x in 0..out_width {
                let source_x =
                    ((u64::from(target_x) * u64::from(width)) / u64::from(out_width)) as usize;
                let offset =
                    (next_output_y as usize * out_width as usize + target_x as usize) * channels;
                output[offset..offset + channels]
                    .copy_from_slice(&row.data()[source_x * channels..(source_x + 1) * channels]);
            }
            next_output_y += 1;
        }
    }
    if reader
        .next_row()
        .map_err(|_| CaptureError::UnreadableCapture)?
        .is_some()
        || next_output_y != out_height
    {
        return Err(CaptureError::UnreadableCapture);
    }
    reader
        .finish()
        .map_err(|_| CaptureError::UnreadableCapture)?;
    let mut encoded_output = CappedPngWriter(Zeroizing::new(Vec::new()));
    {
        let mut encoder = png::Encoder::new(&mut encoded_output, out_width, out_height);
        encoder.set_color(color);
        encoder.set_depth(png::BitDepth::Eight);
        let mut writer = encoder
            .write_header()
            .map_err(|_| CaptureError::UnreadableCapture)?;
        writer
            .write_image_data(&output)
            .map_err(|_| CaptureError::CaptureTooLarge)?;
        writer.finish().map_err(|_| CaptureError::CaptureTooLarge)?;
    }
    Ok((
        encoded_output.0,
        AttachmentDimensions {
            width: out_width,
            height: out_height,
        },
    ))
}

struct CappedPngWriter(Zeroizing<Vec<u8>>);
impl Write for CappedPngWriter {
    fn write(&mut self, bytes: &[u8]) -> std::io::Result<usize> {
        if self
            .0
            .len()
            .checked_add(bytes.len())
            .is_none_or(|n| n > MAX_COPY_PNG_BYTES)
        {
            return Err(std::io::Error::other("bounded upload PNG"));
        }
        self.0.extend_from_slice(bytes);
        Ok(bytes.len())
    }
    fn flush(&mut self) -> std::io::Result<()> {
        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::{capture::CaptureDestinationKind, key_store::TestKeyProvider};
    use tempfile::TempDir;

    fn spool() -> (TempDir, Spool<TestKeyProvider>) {
        let directory = TempDir::new().unwrap();
        let spool = Spool::open(
            directory.path().join("capture.sqlite3"),
            TestKeyProvider::new([43; 32]),
        )
        .unwrap();
        (directory, spool)
    }

    fn png_bytes(width: u32, height: u32, noise: bool) -> Vec<u8> {
        let mut raw = vec![37; width as usize * height as usize * 3];
        if noise {
            let mut random = 0x1234_5678_u32;
            for byte in &mut raw {
                random ^= random << 13;
                random ^= random >> 17;
                random ^= random << 5;
                *byte = random as u8;
            }
        }
        let mut png = Vec::new();
        {
            let mut encoder = png::Encoder::new(&mut png, width, height);
            encoder.set_color(png::ColorType::Rgb);
            encoder.set_depth(png::BitDepth::Eight);
            encoder.set_compression(png::Compression::NoCompression);
            let mut writer = encoder.write_header().unwrap();
            writer.write_image_data(&raw).unwrap();
            writer.finish().unwrap();
        }
        png
    }

    fn descriptor(
        bytes: &[u8],
        screenshot: bool,
        dimensions: Option<AttachmentDimensions>,
    ) -> AttachmentDescriptor {
        AttachmentDescriptor {
            attachment_id: Uuid::now_v7().to_string(),
            role: if screenshot {
                AttachmentRole::Screenshot
            } else {
                AttachmentRole::Audio
            },
            media_type: if screenshot { "image/png" } else { "audio/wav" }.to_owned(),
            expected_size: bytes.len() as u64,
            sha256: hex_digest(bytes),
            filename: Some(
                if screenshot {
                    "original.png"
                } else {
                    "original.wav"
                }
                .to_owned(),
            ),
            dimensions,
            duration_ms: None,
        }
    }

    fn input(
        bytes: Vec<u8>,
        screenshot: bool,
        dimensions: Option<AttachmentDimensions>,
    ) -> AttachmentInput<Box<dyn Read>> {
        AttachmentInput {
            descriptor: descriptor(&bytes, screenshot, dimensions),
            reader: Box::new(Cursor::new(bytes)),
        }
    }

    fn root(
        spool: &mut Spool<TestKeyProvider>,
        png: Vec<u8>,
        text: Option<&str>,
    ) -> CaptureReceipt {
        spool
            .save_attachment_capture_inputs(
                CaptureEnvelopeKind::Screenshot,
                text,
                vec![input(png, true, None)],
            )
            .unwrap()
    }

    fn screenshot_with_metadata(
        spool: &mut Spool<TestKeyProvider>,
        png: Vec<u8>,
        text: &str,
        title: Option<&str>,
        destination: Option<CaptureDestinationKind>,
    ) -> CaptureReceipt {
        let draft = spool.load_ordinary_draft().expect("initialize draft");
        let draft = spool
            .update_ordinary_draft(
                &draft.draft_id,
                draft.revision,
                text,
                None,
                title.map(str::to_owned),
                destination,
                None,
            )
            .expect("stage metadata");
        let draft = spool
            .stage_screenshot_in_ordinary_draft(
                &draft.draft_id,
                draft.revision,
                input(png, true, None),
            )
            .expect("stage screenshot");
        spool
            .commit_ordinary_draft(&draft.draft_id, draft.revision)
            .expect("commit screenshot")
            .receipt
    }

    fn saved(outcome: AttachmentCaptureSaveOutcome) -> CaptureReceipt {
        match outcome {
            AttachmentCaptureSaveOutcome::Committed(r) => r,
            AttachmentCaptureSaveOutcome::RepairPending(_) => panic!("fixture publication"),
        }
    }

    fn bytes(
        spool: &Spool<TestKeyProvider>,
        capture_id: &str,
        descriptor: &AttachmentDescriptor,
    ) -> Vec<u8> {
        let mut reader = copy_source_reader(
            &spool.connection,
            &spool.attachment_root,
            &spool.key,
            capture_id,
            descriptor,
        )
        .unwrap();
        let mut result = Vec::new();
        reader.read_to_end(&mut result).unwrap();
        result
    }

    fn count(spool: &Spool<TestKeyProvider>) -> i64 {
        spool
            .connection
            .query_row("SELECT COUNT(*) FROM captures", [], |r| r.get(0))
            .unwrap()
    }

    fn ciphertext(spool: &Spool<TestKeyProvider>, capture_id: &str) -> (Vec<u8>, Vec<u8>) {
        spool
            .connection
            .query_row(
                "SELECT payload_nonce,payload_ciphertext FROM captures WHERE capture_id=?1",
                [capture_id],
                |r| Ok((r.get(0)?, r.get(1)?)),
            )
            .unwrap()
    }

    fn no_staging(spool: &Spool<TestKeyProvider>) {
        assert_eq!(
            fs::read_dir(spool.attachment_root.join(".staging"))
                .unwrap()
                .count(),
            0
        );
    }

    #[test]
    fn oversized_edge_copy_is_independent_unassigned_and_retains_accepted_original() {
        let (_directory, mut spool) = spool();
        let profile = spool
            .save_connection_profile("https://example.test/wp-json/pandatask/v1/", 17, "fixture")
            .unwrap();
        spool
            .select_connection_profile(Some(&profile.profile_id))
            .unwrap();
        let original_png = png_bytes(9000, 8, false);
        let original = root(
            &mut spool,
            original_png.clone(),
            Some("Original screenshot context"),
        );
        let original_capture = spool.get_capture(&original.capture_id).unwrap();
        let original_descriptor = original_capture
            .attachment_capture
            .unwrap()
            .attachments
            .remove(0);
        let before = ciphertext(&spool, &original.capture_id);
        spool
            .connection
            .execute(
                "UPDATE capture_attachments SET state='acknowledged' WHERE capture_id=?1",
                [&original.capture_id],
            )
            .unwrap();
        let copy = spool
            .create_screenshot_upload_copy(&original.capture_id)
            .unwrap();
        assert_ne!(copy.capture_id, original.capture_id);
        let capture = spool.get_capture(&copy.capture_id).unwrap();
        assert!(capture.text.starts_with(&format!("Smaller upload copy of local screenshot {}. Original and original annotations retained.", original.capture_id)));
        assert!(
            capture
                .text
                .contains("\n\nOriginal screenshot text:\nOriginal screenshot context")
        );
        let descriptor = &capture.attachment_capture.unwrap().attachments[0];
        assert_ne!(descriptor.attachment_id, original_descriptor.attachment_id);
        let dimensions = descriptor.dimensions.as_ref().unwrap();
        assert!(dimensions.width <= 2048 && dimensions.height <= 2048);
        assert!(u64::from(dimensions.width) * u64::from(dimensions.height) <= 1_000_000);
        let copy_png = bytes(&spool, &copy.capture_id, descriptor);
        assert!(copy_png.len() <= MAX_COPY_PNG_BYTES);
        assert_eq!(descriptor.sha256, hex_digest(&copy_png));
        assert_eq!(
            descriptor.filename.as_deref(),
            Some(format!("upload-copy-{}.png", original.capture_id).as_str())
        );
        assert_eq!(ciphertext(&spool, &original.capture_id), before);
        assert_eq!(
            bytes(&spool, &original.capture_id, &original_descriptor),
            original_png
        );
        let destinations = spool.capture_destinations(10).unwrap();
        let original_destination = destinations
            .iter()
            .find(|d| d.capture_id == original.capture_id)
            .unwrap();
        assert_eq!(
            original_destination.profile_id.as_deref(),
            Some(profile.profile_id.as_str())
        );
        let copy_destination = destinations
            .iter()
            .find(|d| d.capture_id == copy.capture_id)
            .unwrap();
        assert!(copy_destination.profile_id.is_none());
        assert_eq!(copy_destination.state, "protected_local");
        no_staging(&spool);
    }

    #[test]
    fn upload_copy_inherits_title_and_task_destination_without_inventing_metadata() {
        let (_directory, mut spool) = spool();
        let png = png_bytes(4000, 4, false);

        let titled_task = screenshot_with_metadata(
            &mut spool,
            png.clone(),
            "Task body",
            Some("Reading task"),
            Some(CaptureDestinationKind::Task),
        );
        let copy = spool
            .create_screenshot_upload_copy(&titled_task.capture_id)
            .unwrap();
        let capture = spool.get_capture(&copy.capture_id).unwrap();
        assert_eq!(capture.title.as_deref(), Some("Reading task"));
        assert_eq!(capture.destination, Some(CaptureDestinationKind::Task));

        let first_line = "é".repeat(MAX_CAPTURE_TITLE_CHARS + 9);
        let body = format!("\n   \n  {first_line}  \nSecond line is not the title");
        let untitled_task = screenshot_with_metadata(
            &mut spool,
            png.clone(),
            &body,
            None,
            Some(CaptureDestinationKind::Task),
        );
        let copy = spool
            .create_screenshot_upload_copy(&untitled_task.capture_id)
            .unwrap();
        let capture = spool.get_capture(&copy.capture_id).unwrap();
        let expected_title = "é".repeat(MAX_CAPTURE_TITLE_CHARS);
        assert_eq!(capture.title.as_deref(), Some(expected_title.as_str()));
        assert_eq!(capture.destination, Some(CaptureDestinationKind::Task));

        let titled_note = screenshot_with_metadata(
            &mut spool,
            png.clone(),
            "Note body",
            Some("Reading notes"),
            None,
        );
        let copy = spool
            .create_screenshot_upload_copy(&titled_note.capture_id)
            .unwrap();
        let capture = spool.get_capture(&copy.capture_id).unwrap();
        assert_eq!(capture.title.as_deref(), Some("Reading notes"));
        assert_eq!(capture.destination, None);

        let plain = root(&mut spool, png, None);
        let copy = spool
            .create_screenshot_upload_copy(&plain.capture_id)
            .unwrap();
        let capture = spool.get_capture(&copy.capture_id).unwrap();
        assert_eq!(capture.title, None);
        assert_eq!(capture.destination, None);
    }

    #[test]
    fn upload_copy_refuses_a_task_when_annotations_make_the_copy_mixed() {
        let (_directory, mut spool) = spool();
        let original = saved(
            spool
                .save_attachment_capture_inputs_with_policy(
                    CaptureEnvelopeKind::Screenshot,
                    Some("Root task body"),
                    Some("Root task title"),
                    Some(CaptureDestinationKind::Task),
                    None,
                    vec![
                        input(png_bytes(4000, 4, false), true, None),
                        input(b"root audio".to_vec(), false, None),
                    ],
                    None,
                    false,
                )
                .unwrap(),
        );
        let before = count(&spool);
        let payload = ciphertext(&spool, &original.capture_id);
        assert_eq!(
            spool
                .create_screenshot_upload_copy(&original.capture_id)
                .unwrap_err(),
            CaptureError::UnreadableCapture
        );
        assert_eq!(count(&spool), before);
        assert_eq!(ciphertext(&spool, &original.capture_id), payload);
        no_staging(&spool);
    }

    #[test]
    fn noise_over_five_mib_becomes_a_bounded_copy() {
        let (_directory, mut spool) = spool();
        let png = png_bytes(1800, 1100, true);
        assert!(png.len() > MAX_COPY_PNG_BYTES);
        let original = root(&mut spool, png.clone(), None);
        let copy = spool
            .create_screenshot_upload_copy(&original.capture_id)
            .unwrap();
        let descriptor = spool
            .get_capture(&copy.capture_id)
            .unwrap()
            .attachment_capture
            .unwrap()
            .attachments
            .remove(0);
        let copy_png = bytes(&spool, &copy.capture_id, &descriptor);
        assert!(copy_png.len() <= MAX_COPY_PNG_BYTES);
        let reader = png::Decoder::new(Cursor::new(copy_png))
            .read_info()
            .unwrap();
        assert!(
            u64::from(reader.info().width) * u64::from(reader.info().height) <= MAX_COPY_PIXELS
        );
        let original_descriptor = spool
            .get_capture(&original.capture_id)
            .unwrap()
            .attachment_capture
            .unwrap()
            .attachments
            .remove(0);
        assert_eq!(
            bytes(&spool, &original.capture_id, &original_descriptor),
            png
        );
    }

    fn group(spool: &mut Spool<TestKeyProvider>) -> (CaptureReceipt, Vec<u8>, Vec<u8>, String) {
        let root_audio = b"root audio original, streamed without decoding".to_vec();
        let child_audio = b"child audio original, streamed without decoding".to_vec();
        let parent = saved(
            spool
                .save_attachment_capture_inputs_with_outcome(
                    CaptureEnvelopeKind::Screenshot,
                    Some("root context"),
                    vec![
                        input(png_bytes(4000, 4, false), true, None),
                        input(root_audio.clone(), false, None),
                    ],
                    Some(AnnotationIntentSeed {
                        intent_id: Uuid::now_v7().to_string(),
                        mode: AnnotationIntentMode::Speak,
                        relation: None,
                    }),
                )
                .unwrap(),
        );
        let child = saved(
            spool
                .save_related_attachment_capture_with_outcome(
                    CaptureEnvelopeKind::Voice,
                    Some("spoken context"),
                    input(child_audio.clone(), false, None),
                    &parent.capture_id,
                )
                .unwrap(),
        );
        let relation = CaptureRelationReference {
            relation_id: Uuid::now_v7().to_string(),
            parent_capture_id: parent.capture_id.clone(),
            kind: CaptureRelationKind::Annotation,
        };
        let child_id = Uuid::now_v7().to_string();
        let envelope = encode_text_annotation_capture("written context", relation.clone()).unwrap();
        let transaction = spool.connection.transaction().unwrap();
        let timestamp = now_ms().unwrap();
        insert_new_capture(
            &transaction,
            &spool.key,
            &spool.device_id,
            &child_id,
            &format!("compass:{child_id}"),
            timestamp,
            &envelope,
        )
        .unwrap();
        insert_capture_relation(&transaction, &relation, &child_id, timestamp).unwrap();
        transaction.commit().unwrap();
        (parent, root_audio, child_audio, child.capture_id)
    }

    #[test]
    fn annotations_are_flattened_with_fresh_asset_ids_and_original_audio_bytes() {
        let (_directory, mut spool) = spool();
        let (parent, root_audio, child_audio, voice_id) = group(&mut spool);
        let old_ids: Vec<String> = [parent.capture_id.as_str(), voice_id.as_str()]
            .iter()
            .flat_map(|id| {
                spool
                    .get_capture(id)
                    .unwrap()
                    .attachment_capture
                    .unwrap()
                    .attachments
                    .into_iter()
                    .map(|a| a.attachment_id)
            })
            .collect();
        let before: Vec<_> = [parent.capture_id.as_str(), voice_id.as_str()]
            .iter()
            .map(|id| ciphertext(&spool, id))
            .collect();
        let copy = spool
            .create_screenshot_upload_copy(&parent.capture_id)
            .unwrap();
        let capture = spool.get_capture(&copy.capture_id).unwrap();
        assert!(capture.text.contains("root context"));
        assert!(
            capture
                .text
                .contains(&format!("Annotation {voice_id} text:\nspoken context"))
        );
        assert!(capture.text.contains("text:\nwritten context"));
        let attachments = capture.attachment_capture.unwrap();
        assert_eq!(attachments.kind, CaptureEnvelopeKind::Mixed);
        assert_eq!(attachments.attachments.len(), 3);
        for descriptor in &attachments.attachments {
            assert!(!old_ids.contains(&descriptor.attachment_id));
        }
        let audio: Vec<_> = attachments
            .attachments
            .iter()
            .filter(|a| a.role == AttachmentRole::Audio)
            .map(|a| bytes(&spool, &copy.capture_id, a))
            .collect();
        assert_eq!(audio, vec![root_audio, child_audio]);
        let related: i64 = spool.connection.query_row("SELECT COUNT(*) FROM capture_relations WHERE parent_capture_id=?1 OR child_capture_id=?1", [&copy.capture_id], |r| r.get(0)).unwrap();
        assert_eq!(related, 0);
        assert_eq!(
            [parent.capture_id.as_str(), voice_id.as_str()]
                .iter()
                .map(|id| ciphertext(&spool, id))
                .collect::<Vec<_>>(),
            before
        );
        assert_eq!(
            spool.create_screenshot_upload_copy(&voice_id).unwrap_err(),
            CaptureError::UnreadableCapture
        );
    }

    #[test]
    fn unfinished_annotation_and_bad_png_produce_no_copy() {
        let (_directory, mut spool) = spool();
        let pending = saved(
            spool
                .save_attachment_capture_with_annotation_intent(
                    CaptureEnvelopeKind::Screenshot,
                    None,
                    input(png_bytes(4000, 4, false), true, None),
                    Uuid::now_v7().to_string(),
                    AnnotationIntentMode::Write,
                )
                .unwrap(),
        );
        let before = count(&spool);
        assert_eq!(
            spool
                .create_screenshot_upload_copy(&pending.capture_id)
                .unwrap_err(),
            CaptureError::CaptureHasRelatedAnnotation
        );
        assert_eq!(count(&spool), before);
        let invalid = root(
            &mut spool,
            b"not a PNG despite the media label".to_vec(),
            None,
        );
        let before = count(&spool);
        assert_eq!(
            spool
                .create_screenshot_upload_copy(&invalid.capture_id)
                .unwrap_err(),
            CaptureError::UnreadableCapture
        );
        assert_eq!(count(&spool), before);
        no_staging(&spool);
    }

    #[test]
    fn audio_authentication_failure_cleans_new_staging_and_keeps_sources() {
        let (_directory, mut spool) = spool();
        let (parent, _, _, voice_id) = group(&mut spool);
        let storage_name: String = spool
            .connection
            .query_row(
                "SELECT storage_name FROM capture_attachments WHERE capture_id=?1",
                [&voice_id],
                |r| r.get(0),
            )
            .unwrap();
        let path = spool
            .attachment_root
            .join("blobs")
            .join(format!("{storage_name}.ccat"));
        let mut original_encrypted = fs::read(&path).unwrap();
        *original_encrypted.last_mut().unwrap() ^= 1;
        fs::write(&path, &original_encrypted).unwrap();
        let before = count(&spool);
        let parent_before = ciphertext(&spool, &parent.capture_id);
        let blobs_before = fs::read_dir(spool.attachment_root.join("blobs"))
            .unwrap()
            .count();
        assert!(
            spool
                .create_screenshot_upload_copy(&parent.capture_id)
                .is_err()
        );
        assert_eq!(count(&spool), before);
        assert_eq!(ciphertext(&spool, &parent.capture_id), parent_before);
        assert_eq!(fs::read(&path).unwrap(), original_encrypted);
        assert_eq!(
            fs::read_dir(spool.attachment_root.join("blobs"))
                .unwrap()
                .count(),
            blobs_before
        );
        no_staging(&spool);
    }

    #[test]
    fn first_commit_is_unassigned_even_when_publication_needs_restart_repair() {
        let (directory, mut spool) = spool();
        let profile = spool
            .save_connection_profile("https://example.test/wp-json/pandatask/v1/", 7, "fixture")
            .unwrap();
        spool
            .select_connection_profile(Some(&profile.profile_id))
            .unwrap();
        let original = root(&mut spool, png_bytes(4000, 4, false), None);
        spool.connection.execute_batch("CREATE TRIGGER stop_copy_publication BEFORE UPDATE OF state ON capture_attachments WHEN NEW.state='ready' BEGIN SELECT RAISE(ABORT,'fixture'); END;").unwrap();
        let receipt = spool
            .create_screenshot_upload_copy(&original.capture_id)
            .unwrap();
        assert_eq!(count(&spool), 2);
        let destination = spool
            .capture_destinations(10)
            .unwrap()
            .into_iter()
            .find(|d| d.capture_id != original.capture_id)
            .unwrap();
        assert!(destination.profile_id.is_none());
        assert_eq!(destination.state, "protected_local");
        assert_eq!(receipt.capture_id, destination.capture_id);
        assert_eq!(receipt.delivery_state, DeliveryState::Pending);
        spool
            .connection
            .execute_batch("DROP TRIGGER stop_copy_publication")
            .unwrap();
        drop(spool);
        let spool = Spool::open(
            directory.path().join("capture.sqlite3"),
            TestKeyProvider::new([43; 32]),
        )
        .unwrap();
        let descriptor = spool
            .get_capture(&destination.capture_id)
            .unwrap()
            .attachment_capture
            .unwrap()
            .attachments
            .remove(0);
        assert!(!bytes(&spool, &destination.capture_id, &descriptor).is_empty());
        no_staging(&spool);
    }

    #[test]
    fn sql_precommit_failure_cleans_copy_staging_and_preserves_original() {
        let (_directory, mut spool) = spool();
        let original_png = png_bytes(4000, 4, false);
        let original = root(&mut spool, original_png.clone(), Some("keep original"));
        let original_payload = ciphertext(&spool, &original.capture_id);
        let original_descriptor = spool
            .get_capture(&original.capture_id)
            .unwrap()
            .attachment_capture
            .unwrap()
            .attachments
            .remove(0);
        spool.connection.execute_batch("CREATE TRIGGER stop_copy_insert BEFORE INSERT ON captures BEGIN SELECT RAISE(ABORT,'fixture'); END;").unwrap();
        assert_eq!(
            spool
                .create_screenshot_upload_copy(&original.capture_id)
                .unwrap_err(),
            CaptureError::StorageUnavailable
        );
        assert_eq!(count(&spool), 1);
        assert_eq!(ciphertext(&spool, &original.capture_id), original_payload);
        assert_eq!(
            bytes(&spool, &original.capture_id, &original_descriptor),
            original_png
        );
        no_staging(&spool);
    }

    #[test]
    fn combined_attachment_limit_accepts_twenty_and_rejects_twenty_one_before_staging() {
        let (_directory, mut spool) = spool();
        let inputs = || {
            let mut inputs = vec![input(png_bytes(4, 4, false), true, None)];
            inputs.extend((0..19).map(|_| input(b"unchanged audio".to_vec(), false, None)));
            inputs
        };
        let original = spool
            .save_attachment_capture_inputs(CaptureEnvelopeKind::Screenshot, None, inputs())
            .unwrap();
        let copy = spool
            .create_screenshot_upload_copy(&original.capture_id)
            .unwrap();
        assert_eq!(
            spool
                .get_capture(&copy.capture_id)
                .unwrap()
                .attachment_capture
                .unwrap()
                .attachments
                .len(),
            20
        );

        let parent = saved(
            spool
                .save_attachment_capture_inputs_with_outcome(
                    CaptureEnvelopeKind::Screenshot,
                    None,
                    inputs(),
                    Some(AnnotationIntentSeed {
                        intent_id: Uuid::now_v7().to_string(),
                        mode: AnnotationIntentMode::Speak,
                        relation: None,
                    }),
                )
                .unwrap(),
        );
        saved(
            spool
                .save_related_attachment_capture_with_outcome(
                    CaptureEnvelopeKind::Voice,
                    Some("one more asset"),
                    input(b"annotation audio".to_vec(), false, None),
                    &parent.capture_id,
                )
                .unwrap(),
        );
        let before = count(&spool);
        let payload = ciphertext(&spool, &parent.capture_id);
        assert_eq!(
            spool
                .create_screenshot_upload_copy(&parent.capture_id)
                .unwrap_err(),
            CaptureError::CaptureTooLarge
        );
        assert_eq!(count(&spool), before);
        assert_eq!(ciphertext(&spool, &parent.capture_id), payload);
        no_staging(&spool);
    }

    #[test]
    fn combined_text_limit_includes_provenance_and_labels() {
        let (_directory, mut spool) = spool();
        let prefix_length = format!(
            "Smaller upload copy of local screenshot {}. Original and original annotations retained.\n\nOriginal screenshot text:\n",
            Uuid::now_v7()
        ).len();
        let exact_text = "x".repeat(MAX_CAPTURE_BYTES - prefix_length);
        let original = root(&mut spool, png_bytes(4, 4, false), Some(&exact_text));
        let copy = spool
            .create_screenshot_upload_copy(&original.capture_id)
            .unwrap();
        assert_eq!(
            spool.get_capture(&copy.capture_id).unwrap().text.len(),
            MAX_CAPTURE_BYTES
        );
        let over_text = format!("{exact_text}x");
        let over = root(&mut spool, png_bytes(4, 4, false), Some(&over_text));
        let before = count(&spool);
        let payload = ciphertext(&spool, &over.capture_id);
        assert_eq!(
            spool
                .create_screenshot_upload_copy(&over.capture_id)
                .unwrap_err(),
            CaptureError::CaptureTooLarge
        );
        assert_eq!(count(&spool), before);
        assert_eq!(ciphertext(&spool, &over.capture_id), payload);
        no_staging(&spool);
    }

    #[test]
    fn normalized_gray_sixteen_bit_png_is_supported_and_apng_is_rejected() {
        let mut encoded = Vec::new();
        {
            let mut encoder = png::Encoder::new(&mut encoded, 2, 1);
            encoder.set_color(png::ColorType::Grayscale);
            encoder.set_depth(png::BitDepth::Sixteen);
            let mut writer = encoder.write_header().unwrap();
            writer.write_image_data(&[0x12, 0x34, 0xab, 0xcd]).unwrap();
            writer.finish().unwrap();
        }
        let (copy, _) = resize_upload_png(&encoded, None).unwrap();
        let mut reader = png::Decoder::new(Cursor::new(&copy[..]))
            .read_info()
            .unwrap();
        assert_eq!(
            reader.output_color_type(),
            (png::ColorType::Grayscale, png::BitDepth::Eight)
        );
        assert_eq!(reader.next_row().unwrap().unwrap().data(), &[0x12, 0xab]);
        let mut animated = Vec::new();
        {
            let mut encoder = png::Encoder::new(&mut animated, 1, 1);
            encoder.set_color(png::ColorType::Rgba);
            encoder.set_animated(1, 0).unwrap();
            let mut writer = encoder.write_header().unwrap();
            writer.write_image_data(&[1, 2, 3, 255]).unwrap();
            writer.finish().unwrap();
        }
        assert_eq!(
            resize_upload_png(&animated, None).unwrap_err(),
            CaptureError::UnreadableCapture
        );
    }

    #[test]
    fn twenty_native_assets_fit_but_twenty_one_are_rejected() {
        let descriptors: Vec<_> = (0..20).map(|_| descriptor(b"audio", false, None)).collect();
        assert!(
            encode_attachment_capture(
                CaptureEnvelopeKind::Mixed,
                Some("twenty"),
                descriptors.clone()
            )
            .is_ok()
        );
        let mut twenty_one = descriptors;
        twenty_one.push(descriptor(b"audio", false, None));
        assert_eq!(
            encode_attachment_capture(CaptureEnvelopeKind::Mixed, Some("too many"), twenty_one)
                .unwrap_err(),
            CaptureError::UnreadableCapture
        );
    }

    #[test]
    fn upload_copy_keeps_markdown_only_when_no_annotation_text_is_merged() {
        let (_directory, mut spool) = spool();
        let png = png_bytes(4000, 4, false);
        let markdown_root = saved(
            spool
                .save_attachment_capture_inputs_with_policy(
                    CaptureEnvelopeKind::Screenshot,
                    Some("**Order** the chairs"),
                    None,
                    None,
                    Some(crate::capture::CaptureContentFormat::Markdown),
                    vec![input(png.clone(), true, None)],
                    None,
                    false,
                )
                .unwrap(),
        );
        let copy = spool
            .create_screenshot_upload_copy(&markdown_root.capture_id)
            .unwrap();
        let capture = spool.get_capture(&copy.capture_id).unwrap();
        assert_eq!(
            capture.content_format,
            Some(crate::capture::CaptureContentFormat::Markdown)
        );

        let annotated_root = saved(
            spool
                .save_attachment_capture_inputs_with_policy(
                    CaptureEnvelopeKind::Screenshot,
                    Some("**Order** the chairs"),
                    None,
                    None,
                    Some(crate::capture::CaptureContentFormat::Markdown),
                    vec![input(png, true, None)],
                    Some(AnnotationIntentSeed {
                        intent_id: Uuid::now_v7().to_string(),
                        mode: AnnotationIntentMode::Write,
                        relation: None,
                    }),
                    false,
                )
                .unwrap(),
        );
        spool
            .save_annotation_text(&annotated_root.capture_id, "plain annotation text")
            .unwrap();
        let copy = spool
            .create_screenshot_upload_copy(&annotated_root.capture_id)
            .unwrap();
        let capture = spool.get_capture(&copy.capture_id).unwrap();
        assert_eq!(capture.content_format, None);
        assert!(capture.text.contains("plain annotation text"));
    }
}
